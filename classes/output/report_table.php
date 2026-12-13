<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_forumcare\output;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/tablelib.php');

/**
 * Filterable table of forum post reports for the teacher review page.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_table extends \table_sql {
    /** @var int */
    protected $courseid;

    /** @var bool Whether the current user can suspend a user site-wide. */
    protected $cansuspendsitewide;

    /** @var bool[] Forum id => whether the current user may remove posts there. */
    protected $canremove = [];

    /** @var int How long reviewed reports stay in the default view, in seconds. */
    const RECENT_PERIOD = WEEKSECS;

    /** @var string Report type filter: every report. */
    const SOURCE_ALL = 'all';

    /** @var string Report type filter: AutoReport's reports only. */
    const SOURCE_AUTO = 'auto';

    /** @var string Report type filter: reports filed by people only. */
    const SOURCE_HUMAN = 'human';

    /** @var string Report type filter: repeated short replies flags only. */
    const SOURCE_SHORTREPLIES = 'shortreplies';

    /** @var string[] The valid report type filters. */
    const SOURCES = [self::SOURCE_ALL, self::SOURCE_AUTO, self::SOURCE_HUMAN, self::SOURCE_SHORTREPLIES];

    /** @var string Group by: no grouping, one table. */
    const GROUPBY_NONE = 'none';

    /** @var string Group by: the person (or AutoReport) who filed the report. */
    const GROUPBY_REPORTER = 'reporter';

    /** @var string Group by: the author of the reported post. */
    const GROUPBY_REPORTEE = 'reportee';

    /** @var string[] The valid groupings. */
    const GROUPBYS = [self::GROUPBY_NONE, self::GROUPBY_REPORTER, self::GROUPBY_REPORTEE];

    /** @var string The user preference holding each moderator's last grouping. */
    const GROUPBY_PREFERENCE = 'local_forumcare_groupby';

    /** @var array The query filters given to the constructor, for rebuilding the SQL. */
    protected $filters = [];

    /** @var array|null [groupby, key] when the table lists one group of the grouped view. */
    protected $group = null;

    /** @var array Flag id => the posts listed on that flag, loaded with each page. */
    protected $flagposts = [];

    /** @var array Queue filters added to the moderation action links, so the teacher comes back to the same view. */
    protected $returnparams = [];

    /** @var string SQL for the author of a report's post: kept with the copy of a removed post. */
    const REPORTEE_SQL = 'COALESCE(rm.userid, p.userid)';

    /** @var array Cache of forumid => cmid, to avoid repeated lookups per row. */
    protected $cmidcache = [];

    /**
     * Constructor.
     *
     * @param string $uniqueid
     * @param int $courseid
     * @param int $forumid 0 for all forums in the course.
     * @param int $reporterid 0 for all reporters.
     * @param int $reporteeid 0 for all reportees.
     * @param bool $showall false to list only pending reports and those reviewed within RECENT_PERIOD.
     * @param string $source One of self::SOURCES: every report, AutoReport only, or people only.
     */
    public function __construct(
        string $uniqueid,
        int $courseid,
        int $forumid,
        int $reporterid,
        int $reporteeid,
        bool $showall = false,
        string $source = self::SOURCE_ALL
    ) {
        parent::__construct($uniqueid);

        $this->courseid = $courseid;
        $this->cansuspendsitewide = has_capability(
            'local/forumcare:suspendsitewide',
            \context_system::instance()
        );

        $columns = ['timecreated', 'post', 'forum', 'reporter', 'reportee', 'reason', 'reportcount', 'status', 'actions'];
        $headers = [
            get_string('timereported', 'local_forumcare'),
            get_string('post', 'local_forumcare'),
            get_string('forum', 'local_forumcare'),
            get_string('reporter', 'local_forumcare'),
            get_string('reportee', 'local_forumcare'),
            get_string('reason', 'local_forumcare'),
            get_string('reportcount', 'local_forumcare'),
            get_string('status', 'local_forumcare'),
            get_string('actions', 'local_forumcare'),
        ];
        $this->define_columns($columns);
        $this->define_headers($headers);
        $this->collapsible(false);
        $this->sortable(true);

        // Actions is the one column with no sensible sort order at all.
        $this->no_sorting('actions');

        $this->filters = [$courseid, $forumid, $reporterid, $reporteeid, $showall, $source];
        [$fields, $from, $where, $params] = $this->build_query(...$this->filters);
        $this->set_sql($fields, $from, $where, $params);
    }

    /**
     * Limit the table to one group of the grouped view.
     *
     * @param string $groupby self::GROUPBY_REPORTER or self::GROUPBY_REPORTEE.
     * @param int $key The group's key from get_groups(): a user id, an automatic reporter's key, or 0.
     * @return void
     */
    public function set_group(string $groupby, int $key): void {
        if (!in_array($groupby, [self::GROUPBY_REPORTER, self::GROUPBY_REPORTEE], true)) {
            throw new \coding_exception('Invalid forumcare grouping: ' . $groupby);
        }
        $this->group = [$groupby, $key];
        [$fields, $from, $where, $params] = $this->build_query(...$this->filters);
        $this->set_sql($fields, $from, $where, $params);
    }

    /**
     * The SQL expression a grouping groups by.
     *
     * @param string $groupby
     * @return string
     */
    protected static function group_expression(string $groupby): string {
        if ($groupby === self::GROUPBY_REPORTEE) {
            return self::REPORTEE_SQL;
        }
        // Short-reply flags have no human reporter: they form their own group, apart from AutoReport.
        return "CASE WHEN r.type = '" . \local_forumcare\local\shortreplies::TYPE . "' THEN "
            . \local_forumcare\local\shortreplies::GROUP_KEY . ' ELSE r.reporterid END';
    }

    /**
     * The groups of the grouped view under the current filters, most reports first.
     *
     * Ties go to the group with the most recent report. The key is a user id; in the
     * reporter grouping, AutoReport has autoreport::REPORTER_ID, short-reply flags have
     * shortreplies::GROUP_KEY and reports whose reporter was erased by a privacy request have 0.
     *
     * @param string $groupby self::GROUPBY_REPORTER or self::GROUPBY_REPORTEE.
     * @param int $limitfrom
     * @param int $limitnum
     * @return array [list of objects (groupkey, reports, latest), total number of groups]
     */
    public function get_groups(string $groupby, int $limitfrom = 0, int $limitnum = 0): array {
        global $DB;

        if (!in_array($groupby, [self::GROUPBY_REPORTER, self::GROUPBY_REPORTEE], true)) {
            throw new \coding_exception('Invalid forumcare grouping: ' . $groupby);
        }
        [, $from, $where, $params] = $this->build_query(...$this->filters);
        $key = self::group_expression($groupby);
        $groups = $DB->get_records_sql(
            "SELECT $key AS groupkey, COUNT(r.id) AS reports, MAX(r.timecreated) AS latest
               FROM $from
              WHERE $where
           GROUP BY $key
           ORDER BY COUNT(r.id) DESC, MAX(r.timecreated) DESC, $key",
            $params,
            $limitfrom,
            $limitnum
        );
        $total = (int) $DB->count_records_sql("SELECT COUNT(DISTINCT $key) FROM $from WHERE $where", $params);
        return [array_values($groups), $total];
    }

    /**
     * Run the query, then load the posts of the flags on this page in one go.
     *
     * @param int $pagesize
     * @param bool $useinitialsbar
     * @return void
     */
    public function query_db($pagesize, $useinitialsbar = true) {
        parent::query_db($pagesize, $useinitialsbar);
        $flagids = [];
        foreach ($this->rawdata as $row) {
            if (($row->type ?? '') === \local_forumcare\local\shortreplies::TYPE) {
                $flagids[] = (int) $row->id;
            }
        }
        $this->flagposts = \local_forumcare\local\shortreplies::get_flag_posts($flagids, (int) $GLOBALS['USER']->id);
    }

    /**
     * Set the queue filters (forumid, reporterid, reporteeid, source, showall) that the
     * moderation action links carry, so report.php can redirect back to the same view.
     *
     * @param array $params
     * @return void
     */
    public function set_return_params(array $params): void {
        $this->returnparams = $params;
    }

    /**
     * Map each sortable column to the real SQL expression(s) to order by.
     * None of these columns are single plain SQL columns (composite names,
     * aliases, or a correlated subquery), so the default sort mechanism
     * (which just uses the column name verbatim) can't be used - this
     * overrides it with an explicit, correct mapping instead.
     *
     * @return string
     */
    public function get_sql_sort() {
        $columnexpressions = [
            'timecreated' => ['r.timecreated'],
            'post' => ['p.subject'],
            'forum' => ['f.name'],
            'reporter' => ['reporter.lastname', 'reporter.firstname'],
            'reportee' => ['reportee.lastname', 'reportee.firstname'],
            'reason' => ['rs.name'],
            'reportcount' => ['reportcount'],
            'status' => ['r.status'],
        ];

        $sortcolumns = $this->get_sort_columns();
        $parts = [];

        foreach ($sortcolumns as $column => $order) {
            if (empty($columnexpressions[$column])) {
                continue;
            }
            $dir = $order == SORT_ASC ? 'ASC' : 'DESC';
            foreach ($columnexpressions[$column] as $expression) {
                $parts[] = "$expression $dir";
            }
        }

        if (isset($sortcolumns['post'])) {
            // Post title ties are broken by newest first, regardless of the
            // direction chosen for the title itself.
            $parts[] = 'r.timecreated DESC';
        }

        if (empty($parts)) {
            return 'r.timecreated DESC';
        }

        return implode(', ', $parts);
    }

    /**
     * Build the base SQL for the report list.
     *
     * @param int $courseid
     * @param int $forumid
     * @param int $reporterid
     * @param int $reporteeid
     * @param bool $showall
     * @param string $source One of self::SOURCES.
     * @return array [fields, from, where, params]
     */
    protected function build_query(
        int $courseid,
        int $forumid,
        int $reporterid,
        int $reporteeid,
        bool $showall,
        string $source = self::SOURCE_ALL
    ): array {
        global $USER;

        $reporterfields = \core_user\fields::for_name()->get_sql('reporter', false, 'reporter', '', false)->selects;
        $reporteefields = \core_user\fields::for_name()->get_sql('reportee', false, 'reportee', '', false)->selects;
        $fields = 'r.id, r.postid, r.discussionid, r.forumid, r.courseid, r.reporterid, r.reasonid, r.comment,
                   r.status, r.outcome, r.timecreated, r.type, ' . self::REPORTEE_SQL . ' AS reporteeid,
                   p.subject, p.message, p.deleted AS postdeleted, rm.id AS removedid, rm.subject AS removedsubject,
                   rm.message AS removedmessage, rm.messageformat AS removedformat,
                   h.originalmessage AS hiddenmessage, h.originalmessageformat AS hiddenformat,
                   f.name AS forumname, rs.name AS reasonname,
                   ' . $reporterfields . ', ' . $reporteefields . ',
                   (SELECT COUNT(*) FROM {local_forumcare_report} r2
                     WHERE r2.postid = r.postid AND r2.status = \'pending\' AND r2.type = \'post\') AS reportcount';
        $from = '{local_forumcare_report} r
            LEFT JOIN {forum_posts} p ON p.id = r.postid
            LEFT JOIN {local_forumcare_removed} rm ON rm.postid = r.postid
            LEFT JOIN {local_forumcare_hidden} h ON h.postid = r.postid
                 JOIN {forum} f ON f.id = r.forumid
            LEFT JOIN {local_forumcare_reason} rs ON rs.id = r.reasonid
            LEFT JOIN {user} reporter ON reporter.id = r.reporterid
            LEFT JOIN {user} reportee ON reportee.id = ' . self::REPORTEE_SQL . '
            LEFT JOIN {forum_discussions} d ON d.id = r.discussionid';

        // Under separate groups, a moderator without accessallgroups sees only their groups' reports,
        // and a short-replies flag (which spans the course) only while one of its replies is in their groups.
        [$reportgroupsql, $groupparams] = \local_forumcare\local\helper::get_group_restriction_sql(
            $courseid,
            (int) $USER->id,
            'r.forumid',
            'd.groupid'
        );
        [$flaggroupsql, $flaggroupparams] = \local_forumcare\local\helper::get_group_restriction_sql(
            $courseid,
            (int) $USER->id,
            'fd.forum',
            'fd.groupid'
        );
        if ($reportgroupsql === '1 = 1') {
            $groupsql = '1 = 1';
        } else {
            $groupsql = "((r.type <> :grpflagtype AND $reportgroupsql)
                OR (r.type = :grpflagtype2 AND EXISTS (
                    SELECT 1
                      FROM {local_forumcare_flagpost} ffp
                 LEFT JOIN {forum_posts} fpp ON fpp.id = ffp.postid
                 LEFT JOIN {local_forumcare_removed} frm ON frm.postid = ffp.postid
                      JOIN {forum_discussions} fd ON fd.id = COALESCE(frm.discussionid, fpp.discussion)
                     WHERE ffp.reportid = r.id AND $flaggroupsql)))";
            $groupparams += $flaggroupparams + [
                'grpflagtype' => \local_forumcare\local\shortreplies::TYPE,
                'grpflagtype2' => \local_forumcare\local\shortreplies::TYPE,
            ];
        }
        $where = ['r.courseid = :courseid', $groupsql];
        $params = ['courseid' => $courseid] + $groupparams;

        if ($forumid) {
            $where[] = 'r.forumid = :forumid';
            $params['forumid'] = $forumid;
        }
        if ($reporterid) {
            $where[] = 'r.reporterid = :reporterid';
            $params['reporterid'] = $reporterid;
        }
        if ($reporteeid) {
            $where[] = self::REPORTEE_SQL . ' = :reporteeid';
            $params['reporteeid'] = $reporteeid;
        }
        if ($source === self::SOURCE_AUTO) {
            $where[] = 'r.reporterid = :autoreporter AND r.type = :posttype';
            $params['autoreporter'] = \local_forumcare\local\autoreport::REPORTER_ID;
            $params['posttype'] = \local_forumcare\local\shortreplies::TYPE_POST;
        } else if ($source === self::SOURCE_HUMAN) {
            $where[] = 'r.reporterid <> :autoreporter';
            $params['autoreporter'] = \local_forumcare\local\autoreport::REPORTER_ID;
        } else if ($source === self::SOURCE_SHORTREPLIES) {
            $where[] = 'r.type = :flagtype';
            $params['flagtype'] = \local_forumcare\local\shortreplies::TYPE;
        }
        if ($this->group !== null) {
            $where[] = self::group_expression($this->group[0]) . ' = :groupkey';
            $params['groupkey'] = $this->group[1];
        }
        if (!$showall) {
            // Pending reports always show; closed ones only while recently reviewed.
            $where[] = "(r.status = 'pending' OR COALESCE(r.timereviewed, r.timecreated) >= :recentsince)";
            $params['recentsince'] = time() - self::RECENT_PERIOD;
        }

        return [$fields, $from, implode(' AND ', $where), $params];
    }

    /**
     * Render the date and time the report was made.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_timecreated(\stdClass $row): string {
        return userdate($row->timecreated, get_string('strftimedatetimeshort', 'core_langconfig'));
    }

    /**
     * Render the post column: subject links to the post itself, with an
     * excerpt of the (real, unredacted) content underneath.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_post(\stdClass $row): string {
        if (($row->type ?? '') === \local_forumcare\local\shortreplies::TYPE) {
            return $this->flag_posts_html($row);
        }
        if (!empty($row->removedid)) {
            // Removed by a moderator: the moderator still sees what was removed, kept by forum care.
            return \html_writer::span(get_string('postremovedsubject', 'local_forumcare'), 'badge bg-secondary')
                . '<br>' . format_string((string) $row->removedsubject)
                . $this->content_html((string) $row->removedmessage, (int) $row->removedformat, $row, false);
        }
        if (($row->outcome ?? null) === 'removed' || self::post_is_gone($row)) {
            // Deleted outright: nothing of it is shown or linked.
            return \html_writer::span(get_string('postremovedsubject', 'local_forumcare'), 'text-muted');
        }

        $posturl = new \moodle_url('/mod/forum/discuss.php', ['d' => $row->discussionid], 'p' . $row->postid);
        $subject = \html_writer::link($posturl, format_string($row->subject));

        if ($row->postdeleted) {
            return $subject . '<br><small class="text-muted">' . s(get_string('outcome:deleted', 'local_forumcare'))
                . '</small>';
        }
        if (($row->hiddenmessage ?? null) !== null) {
            // Hidden pending review: the forum shows the placeholder, so the reviewer reads the original here.
            return \html_writer::span(get_string('posthiddenbadge', 'local_forumcare'), 'badge bg-warning text-dark')
                . '<br>' . $subject
                . $this->content_html((string) $row->hiddenmessage, (int) $row->hiddenformat, $row, true);
        }
        return $subject . $this->content_html((string) $row->message, (int) FORMAT_HTML, $row, true, false);
    }

    /**
     * A post's text for the reviewer: a short excerpt, and the whole post behind "Show the whole post".
     *
     * @param string $message The post's text as stored.
     * @param int $format Its format.
     * @param \stdClass $row The report row.
     * @param bool $forumfiles Whether its embedded files are still in the forum's file area.
     * @param bool $full Whether to offer the whole post (not needed where the forum shows it).
     * @return string
     */
    protected function content_html(string $message, int $format, \stdClass $row, bool $forumfiles, bool $full = true): string {
        // Shorten while still HTML, then decode entities (&nbsp;, &amp;) so s() does not show them literally.
        $excerpt = html_entity_decode(shorten_text(strip_tags($message), 100), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = '<br><small class="text-muted">' . s($excerpt) . '</small>';
        if (!$full) {
            return $html;
        }
        $cmid = $this->get_forum_cmid((int) $row->forumid, (int) $row->courseid);
        $context = $cmid ? \context_module::instance($cmid) : \context_course::instance((int) $row->courseid);
        if ($forumfiles && $cmid) {
            $message = file_rewrite_pluginfile_urls($message, 'pluginfile.php', $context->id, 'mod_forum', 'post', $row->postid);
        } else {
            // Files kept by forum care are not served: drop references to them.
            $message = preg_replace('/<img[^>]*@@PLUGINFILE@@[^>]*>/i', '', $message);
        }
        $text = format_text($message, $format, ['context' => $context]);
        return \html_writer::tag(
            'details',
            \html_writer::tag('summary', get_string('showwholepost', 'local_forumcare'), ['class' => 'small'])
                . \html_writer::div($text, 'border rounded p-2 mt-1 local-forumcare-fullpost'),
            ['class' => 'mt-1']
        );
    }

    /**
     * The posts of a short-replies flag, each linked, with its text and time.
     *
     * @param \stdClass $row
     * @return string
     */
    protected function flag_posts_html(\stdClass $row): string {
        $items = [];
        foreach ($this->flag_posts($row) as $post) {
            $badge = '';
            if ($post->removed) {
                $badge = \html_writer::span(get_string('postremovedsubject', 'local_forumcare'), 'badge bg-secondary') . ' ';
            } else if ($post->hidden) {
                $badge = \html_writer::span(get_string('posthiddenbadge', 'local_forumcare'), 'badge bg-warning text-dark') . ' ';
            }
            if ($post->deleted) {
                $text = get_string('outcome:deleted', 'local_forumcare');
            } else {
                $text = \local_forumcare\local\shortreplies::plain_text($post->message);
                $text = $text === '' ? get_string('flagpostempty', 'local_forumcare') : shorten_text($text, 60);
            }
            $time = userdate($post->created, get_string('strftimedatetimeshort', 'core_langconfig'));
            // A removed post is no longer in the forum: nothing to link to.
            $label = $post->removed
                ? s($text)
                : \html_writer::link(
                    new \moodle_url('/mod/forum/discuss.php', ['d' => $post->discussion], 'p' . $post->id),
                    s($text)
                );
            $items[] = \html_writer::tag('li', $badge . $label . ' <small class="text-muted">' . s($time) . '</small>');
        }
        return \html_writer::tag('ul', implode('', $items), ['class' => 'list-unstyled mb-0 local-forumcare-flagposts']);
    }

    /**
     * The posts of a short-replies flag row.
     *
     * @param \stdClass $row
     * @return \stdClass[]
     */
    protected function flag_posts(\stdClass $row): array {
        $flagid = (int) $row->id;
        if (!isset($this->flagposts[$flagid])) {
            $this->flagposts[$flagid] = \local_forumcare\local\shortreplies::get_flag_posts(
                [$flagid],
                (int) $GLOBALS['USER']->id
            )[$flagid];
        }
        return $this->flagposts[$flagid];
    }

    /**
     * Whether the current user may remove every one of the given posts.
     *
     * @param \stdClass[] $posts Posts from shortreplies::get_flag_posts().
     * @return bool
     */
    protected function can_remove_all(array $posts): bool {
        foreach ($posts as $post) {
            if (!$this->can_remove_in_forum($post->forumid)) {
                return false;
            }
        }
        return (bool) $posts;
    }

    /**
     * Render the forum column, linking the name to the forum itself.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_forum(\stdClass $row): string {
        $cmid = $this->get_forum_cmid($row->forumid, $row->courseid);
        if (!$cmid) {
            return format_string($row->forumname);
        }

        $forumurl = new \moodle_url('/mod/forum/view.php', ['id' => $cmid]);
        return \html_writer::link($forumurl, format_string($row->forumname));
    }

    /**
     * Render the reporter column, linking the name to their profile.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_reporter(\stdClass $row): string {
        if (($row->type ?? '') === \local_forumcare\local\shortreplies::TYPE) {
            return \html_writer::span(get_string('groupshortreplies', 'local_forumcare'), 'badge bg-info');
        }
        if ((int) $row->reporterid === \local_forumcare\local\autoreport::REPORTER_ID) {
            return \html_writer::span(get_string('autoreportreporter', 'local_forumcare'), 'badge bg-info');
        }
        if (empty($row->reporterid) || $row->reporterfirstname === null) {
            // Anonymised by a privacy deletion, or the account is gone.
            return get_string('unknownuser');
        }
        $name = fullname(username_load_fields_from_object((object) [], $row, 'reporter'));
        $profileurl = new \moodle_url('/user/profile.php', ['id' => $row->reporterid, 'course' => $row->courseid]);
        return \html_writer::link($profileurl, s($name))
            . self::show_all_link((int) $row->courseid, 'reporterid', (int) $row->reporterid, 'showallbyreporter');
    }

    /**
     * A small link under a name to every report by, or about, that person.
     *
     * @param int $courseid
     * @param string $param reporterid or reporteeid.
     * @param int $userid
     * @param string $langkey
     * @return string
     */
    public static function show_all_link(int $courseid, string $param, int $userid, string $langkey): string {
        $url = new \moodle_url('/local/forumcare/report.php', [
            'courseid' => $courseid,
            $param => $userid,
            'showall' => 1,
            'groupby' => self::GROUPBY_NONE,
        ]);
        return \html_writer::div(
            \html_writer::link($url, get_string($langkey, 'local_forumcare')),
            'small local-forumcare-showall'
        );
    }

    /**
     * Render the reportee column, linking the name to their profile.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_reportee(\stdClass $row): string {
        global $CFG;
        if (empty($row->reporteeid) || (int) $row->reporteeid === (int) $CFG->siteguest || $row->reporteefirstname === null) {
            // The post was removed: it is no longer attributed to anyone.
            return get_string('removedauthor', 'local_forumcare');
        }
        $name = fullname(username_load_fields_from_object((object) [], $row, 'reportee'));
        $profileurl = new \moodle_url('/user/profile.php', ['id' => $row->reporteeid, 'course' => $row->courseid]);
        return \html_writer::link($profileurl, s($name))
            . self::show_all_link((int) $row->courseid, 'reporteeid', (int) $row->reporteeid, 'showallaboutperson');
    }

    /**
     * Resolve and cache the course module id for a forum.
     *
     * @param int $forumid
     * @param int $courseid
     * @return int|null
     */
    protected function get_forum_cmid(int $forumid, int $courseid): ?int {
        if (!array_key_exists($forumid, $this->cmidcache)) {
            $cm = get_coursemodule_from_instance('forum', $forumid, $courseid, false, IGNORE_MISSING);
            $this->cmidcache[$forumid] = $cm ? (int) $cm->id : null;
        }
        return $this->cmidcache[$forumid];
    }

    /**
     * Render the reason column.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_reason(\stdClass $row): string {
        if (($row->type ?? '') === \local_forumcare\local\shortreplies::TYPE) {
            $posts = $this->flag_posts($row);
            $format = get_string('strftimedatetimeshort', 'core_langconfig');
            $first = reset($posts);
            $last = end($posts);
            $detail = s(get_string('flagshortrepliesdetail', 'local_forumcare', (object) [
                'count' => count($posts),
                'from' => $first ? userdate($first->created, $format) : '',
                'to' => $last ? userdate($last->created, $format) : '',
            ]));
            return \html_writer::span(get_string('flagtype:shortreplies', 'local_forumcare'), 'badge bg-warning text-dark')
                . '<br><small class="text-muted">' . $detail . '</small>';
        }
        $text = format_string((string) $row->reasonname);
        if (!empty($row->comment)) {
            $text .= '<br><small class="text-muted">' . s($row->comment) . '</small>';
        }
        return $text;
    }

    /**
     * Render the report count column (total open reports against this post).
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_reportcount(\stdClass $row): string {
        if (($row->type ?? '') === \local_forumcare\local\shortreplies::TYPE) {
            // A flag is not a report against its first post.
            return '';
        }
        return (string) $row->reportcount;
    }

    /**
     * Render the status column.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_status(\stdClass $row): string {
        if ($row->status === 'pending') {
            return get_string('status:pending', 'local_forumcare');
        }
        if ($row->status === 'ignored') {
            return get_string('status:ignored', 'local_forumcare');
        }
        $outcome = $row->outcome ? get_string('outcome:' . $row->outcome, 'local_forumcare') : '';
        return get_string('status:reviewed', 'local_forumcare') . ($outcome ? " ($outcome)" : '');
    }

    /** @var string[] Bootstrap button colour class per moderator action. */
    const ACTION_BUTTON_CLASSES = [
        'ok' => 'btn-success',
        'suspend_course' => 'btn-danger',
        'suspend_site' => 'btn-danger',
        'frivolous' => 'btn-warning',
        'hide' => 'btn-warning',
        'remove' => 'btn-danger',
        'undo' => 'btn-secondary',
    ];

    /**
     * Render the moderator action buttons: full action set while pending; once
     * decided, the decision and one grey "Undo this judgment"; nothing for ignored reports.
     *
     * @param \stdClass $row
     * @return string
     */
    public function col_actions(\stdClass $row): string {
        if ($row->status === 'reviewed') {
            return $this->decision_html($row);
        }

        if ($row->status !== 'pending') {
            return '';
        }

        if (($row->type ?? '') === \local_forumcare\local\shortreplies::TYPE) {
            return $this->flag_actions_html($row);
        }

        $actions = ['ok' => 'action:markok'];
        if (self::post_is_gone($row) || !empty($row->removedid)) {
            // The post no longer exists, or forum care has removed it: the report can only be closed.
            $actions['frivolous'] = 'action:markfrivolous';
            return implode(' ', array_map(fn($a) => $this->action_button($row, $a, $actions[$a]), array_keys($actions)));
        }
        if (!$this->is_post_hidden($row->postid)) {
            $actions['hide'] = 'action:hidepost';
        }
        if ($this->can_remove_in_forum((int) $row->forumid)) {
            $actions['remove'] = 'action:removepost';
        }
        // Moderators and site admins cannot be suspended (helper::apply_moderation
        // refuses), so do not offer buttons that can only fail.
        if (!\local_forumcare\local\helper::is_protected_from_suspension((int) $row->reporteeid, (int) $row->courseid)) {
            $actions['suspend_course'] = 'action:suspendcourse';
            if (
                $this->cansuspendsitewide
                    && !\local_forumcare\local\helper::is_protected_from_sitewide_suspension((int) $row->reporteeid)
            ) {
                $actions['suspend_site'] = 'action:suspendsite';
            }
        }
        $actions['frivolous'] = 'action:markfrivolous';

        $buttons = [];
        foreach ($actions as $action => $langkey) {
            $buttons[] = $this->action_button($row, $action, $langkey);
        }

        return implode(' ', $buttons);
    }

    /**
     * The actions on a pending short-replies flag: they work on all of its posts and on its student.
     *
     * @param \stdClass $row
     * @return string
     */
    protected function flag_actions_html(\stdClass $row): string {
        $live = array_filter($this->flag_posts($row), fn($post) => !$post->removed && !$post->deleted);
        $actions = ['ok' => 'action:markok'];
        if (array_filter($live, fn($post) => !$post->hidden)) {
            $actions['hide'] = 'action:hideposts';
        }
        if ($this->can_remove_all($live)) {
            $actions['remove'] = 'action:removeposts';
        }
        $userid = (int) $row->reporteeid;
        if ($userid && !\local_forumcare\local\helper::is_protected_from_suspension($userid, (int) $row->courseid)) {
            $actions['suspend_course'] = 'action:suspendcourse';
            if (
                $this->cansuspendsitewide
                    && !\local_forumcare\local\helper::is_protected_from_sitewide_suspension($userid)
            ) {
                $actions['suspend_site'] = 'action:suspendsite';
            }
        }
        $buttons = [];
        foreach ($actions as $action => $langkey) {
            $buttons[] = $this->action_button($row, $action, $langkey);
        }
        return implode(' ', $buttons);
    }

    /**
     * A reviewed report's decision, with the one button that undoes it.
     *
     * Undoing a removal restores the post, so it is offered only to moderators who may
     * remove posts in the forum, and only while forum care still holds the post.
     *
     * @param \stdClass $row
     * @return string
     */
    protected function decision_html(\stdClass $row): string {
        $outcome = $row->outcome ?? null;
        $decision = $outcome
            ? get_string('outcome:' . $outcome, 'local_forumcare')
            : get_string('status:reviewed', 'local_forumcare');
        $html = \html_writer::div(
            get_string('decision', 'local_forumcare', $decision),
            'fw-bold mb-1 local-forumcare-decision'
        );
        if ($outcome === 'removed' && ($row->type ?? '') === \local_forumcare\local\shortreplies::TYPE) {
            // Undoing puts the flag's removed posts back.
            $removed = array_filter($this->flag_posts($row), fn($post) => $post->removed);
            if ($removed && !$this->can_remove_all($removed)) {
                return $html;
            }
        } else if ($outcome === 'removed' && (empty($row->removedid) || !$this->can_remove_in_forum((int) $row->forumid))) {
            return $html;
        }
        return $html . $this->action_button($row, 'undo', 'action:undo');
    }

    /**
     * Whether a row's post no longer exists (deleted outright, so the post join found nothing).
     *
     * @param \stdClass $row
     * @return bool
     */
    protected static function post_is_gone(\stdClass $row): bool {
        return property_exists($row, 'postdeleted') && $row->postdeleted === null;
    }

    /**
     * Whether the current user may remove posts in a forum (cached per forum for the page).
     *
     * @param int $forumid
     * @return bool
     */
    protected function can_remove_in_forum(int $forumid): bool {
        global $USER;
        if (!array_key_exists($forumid, $this->canremove)) {
            $this->canremove[$forumid] = \local_forumcare\local\helper::can_remove_post_in_forum($forumid, (int) $USER->id);
        }
        return $this->canremove[$forumid];
    }

    /**
     * A moderation action as a button-styled link. Removing a post asks for confirmation first.
     *
     * @param \stdClass $row
     * @param string $action
     * @param string $langkey
     * @return string
     */
    protected function action_button(\stdClass $row, string $action, string $langkey): string {
        $url = new \moodle_url('/local/forumcare/report.php', $this->returnparams);
        $url->params([
            'courseid' => $row->courseid,
            'reportid' => $row->id,
            'moderate' => $action,
            'sesskey' => sesskey(),
        ]);
        $colourclass = self::ACTION_BUTTON_CLASSES[$action] ?? 'btn-outline-secondary';
        $attributes = ['class' => 'btn btn-sm ' . $colourclass . ' me-1 mb-1'];

        if ($action === 'remove') {
            global $OUTPUT;
            // The dialogue body is HTML: a lang string only, no user data.
            $flag = ($row->type ?? '') === \local_forumcare\local\shortreplies::TYPE;
            $confirm = new \confirm_action(
                get_string($flag ? 'removepostsconfirm' : 'removepostconfirm', 'local_forumcare'),
                null,
                get_string($flag ? 'action:removeposts' : 'action:removepost', 'local_forumcare'),
                null,
                get_string($flag ? 'removepoststitle' : 'removeposttitle', 'local_forumcare'),
                'delete'
            );
            // The same dialogue for local_forumcare/review_queue, which applies the decision without a reload.
            $attributes['data-confirm-title'] = get_string($flag ? 'removepoststitle' : 'removeposttitle', 'local_forumcare');
            $attributes['data-confirm-body'] = get_string($flag ? 'removepostsconfirm' : 'removepostconfirm', 'local_forumcare');
            $attributes['data-confirm-button'] = get_string($flag ? 'action:removeposts' : 'action:removepost', 'local_forumcare');
            return $OUTPUT->action_link($url, get_string($langkey, 'local_forumcare'), $confirm, $attributes);
        }
        return \html_writer::link($url, get_string($langkey, 'local_forumcare'), $attributes);
    }

    /**
     * Whether a post is currently hidden pending review.
     *
     * @param int $postid
     * @return bool
     */
    protected function is_post_hidden(int $postid): bool {
        global $DB;
        return $DB->record_exists('local_forumcare_hidden', ['postid' => $postid]);
    }
}
