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

/**
 * Teacher review queue for forum post reports.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_forumcare\local\helper;
use local_forumcare\output\report_table;

$courseid = required_param('courseid', PARAM_INT);
$forumid = optional_param('forumid', 0, PARAM_INT);
$reporterid = optional_param('reporterid', 0, PARAM_INT);
$reporteeid = optional_param('reporteeid', 0, PARAM_INT);
$showall = optional_param('showall', 0, PARAM_BOOL);
$source = optional_param('source', report_table::SOURCE_ALL, PARAM_ALPHA);
if (!in_array($source, report_table::SOURCES, true)) {
    $source = report_table::SOURCE_ALL;
}

// The queue's current filters, carried through paging, sorting, the toggle and moderation actions.
$filterparams = array_filter(['forumid' => $forumid, 'reporterid' => $reporterid, 'reporteeid' => $reporteeid]);
if ($source !== report_table::SOURCE_ALL) {
    $filterparams['source'] = $source;
}

// Group by: a value in the URL becomes the moderator's remembered choice; otherwise the last one is used.
$groupby = optional_param('groupby', '', PARAM_ALPHA);
$groupspage = optional_param('gpage', 0, PARAM_INT);
if ($groupspage > 0) {
    $filterparams['gpage'] = $groupspage;
}

$moderate = optional_param('moderate', '', PARAM_ALPHANUMEXT);
$reportid = optional_param('reportid', 0, PARAM_INT);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/forumcare:reviewreports', $context);

if (in_array($groupby, report_table::GROUPBYS, true)) {
    set_user_preference(report_table::GROUPBY_PREFERENCE, $groupby);
} else {
    $groupby = get_user_preferences(report_table::GROUPBY_PREFERENCE, report_table::GROUPBY_NONE);
    if (!in_array($groupby, report_table::GROUPBYS, true)) {
        $groupby = report_table::GROUPBY_NONE;
    }
}

$baseurl = new moodle_url('/local/forumcare/report.php', ['courseid' => $courseid]);
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('reviewreports', 'local_forumcare'));
$PAGE->set_heading($course->fullname);

if ($moderate !== '' && $reportid) {
    require_sesskey();
    $returnurl = new moodle_url($baseurl, $filterparams + ($showall ? ['showall' => 1] : []));

    if ($moderate === 'suspend_site') {
        require_capability('local/forumcare:suspendsitewide', context_system::instance());
    }

    if (in_array($moderate, helper::VALID_MODERATION_ACTIONS, true)) {
        $report = $DB->get_record('local_forumcare_report', ['id' => $reportid], '*', MUST_EXIST);
        if ((int) $report->courseid === $courseid) {
            helper::require_can_moderate_report_group($report, (int) $USER->id);
            try {
                helper::apply_moderation($reportid, $moderate, $USER->id);
            } catch (moodle_exception $e) {
                $shown = [
                    'errorcannotsuspendprivileged',
                    'errorcannotsuspendsitewideprivileged',
                    'errorinvalidflagaction',
                    'errorcannotremovepost',
                    'errorpostremoved',
                    'errorcannotrestorepost',
                ];
                if (!in_array($e->errorcode, $shown, true)) {
                    throw $e;
                }
                redirect($returnurl, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
            }
        }
    }

    redirect($returnurl, get_string('actiondone', 'local_forumcare'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reviewreports', 'local_forumcare'));

// Filters.
$forums = $DB->get_records('forum', ['course' => $courseid], 'name ASC', 'id, name');
$forumoptions = [0 => get_string('allforums', 'local_forumcare')];
foreach ($forums as $forum) {
    $forumoptions[$forum->id] = format_string($forum->name);
}

// Only list reporters and reportees from reports this moderator may see under separate groups.
[$groupsql1, $groupparams1] = helper::get_group_restriction_sql($courseid, (int) $USER->id, 'r.forumid', 'd.groupid');
[$groupsql2, $groupparams2] = helper::get_group_restriction_sql($courseid, (int) $USER->id, 'r.forumid', 'd.groupid');
$namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
$userssql = "SELECT DISTINCT u.id, {$namefields}
               FROM {user} u
              WHERE u.id IN (
                  SELECT r.reporterid FROM {local_forumcare_report} r
                  LEFT JOIN {forum_discussions} d ON d.id = r.discussionid
                  WHERE r.courseid = :courseid1 AND {$groupsql1}
                  UNION
                  SELECT " . report_table::REPORTEE_SQL . " FROM {local_forumcare_report} r
                  LEFT JOIN {forum_posts} p ON p.id = r.postid
                  LEFT JOIN {local_forumcare_removed} rm ON rm.postid = r.postid
                  LEFT JOIN {forum_discussions} d ON d.id = r.discussionid
                  WHERE r.courseid = :courseid2 AND {$groupsql2}
              )";
$relevantusers = $DB->get_records_sql(
    $userssql,
    ['courseid1' => $courseid, 'courseid2' => $courseid] + $groupparams1 + $groupparams2
);
$useroptions = [0 => get_string('allusers', 'local_forumcare')];
foreach ($relevantusers as $u) {
    // The select prints option labels as HTML: escape the names.
    $useroptions[$u->id] = s(fullname($u));
}

echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $baseurl->out(false),
    'class' => 'mb-3 d-flex flex-wrap gap-2',
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
if ($showall) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'showall', 'value' => 1]);
}

echo html_writer::start_tag('div');
echo html_writer::tag('label', get_string('filterforum', 'local_forumcare'), ['class' => 'me-1']);
echo html_writer::select($forumoptions, 'forumid', $forumid, false);
echo html_writer::end_tag('div');

echo html_writer::start_tag('div');
echo html_writer::tag('label', get_string('filterreporter', 'local_forumcare'), ['class' => 'me-1']);
echo html_writer::select($useroptions, 'reporterid', $reporterid, false);
echo html_writer::end_tag('div');

echo html_writer::start_tag('div');
echo html_writer::tag('label', get_string('filterreportee', 'local_forumcare'), ['class' => 'me-1']);
echo html_writer::select($useroptions, 'reporteeid', $reporteeid, false);
echo html_writer::end_tag('div');

$sourceoptions = [
    report_table::SOURCE_ALL => get_string('filtersource:all', 'local_forumcare'),
    report_table::SOURCE_AUTO => get_string('filtersource:auto', 'local_forumcare'),
    report_table::SOURCE_HUMAN => get_string('filtersource:human', 'local_forumcare'),
    report_table::SOURCE_SHORTREPLIES => get_string('filtersource:shortreplies', 'local_forumcare'),
];
echo html_writer::start_tag('div');
echo html_writer::tag('label', get_string('filtersource', 'local_forumcare'), ['class' => 'me-1', 'for' => 'menusource']);
echo html_writer::select($sourceoptions, 'source', $source, false);
echo html_writer::end_tag('div');

$groupbyoptions = [];
foreach (report_table::GROUPBYS as $option) {
    $groupbyoptions[$option] = get_string('groupby:' . $option, 'local_forumcare');
}
echo html_writer::start_tag('div');
echo html_writer::tag('label', get_string('groupby', 'local_forumcare'), ['class' => 'me-1', 'for' => 'menugroupby']);
echo html_writer::select($groupbyoptions, 'groupby', $groupby, false);
echo html_writer::end_tag('div');

echo html_writer::tag('button', get_string('applyfilter', 'local_forumcare'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');

// Toggle between the default view (pending + recently reviewed) and every report.
$toggleurl = new moodle_url($baseurl, $filterparams + ($showall ? [] : ['showall' => 1]));
echo html_writer::start_div('mb-3 d-flex align-items-center gap-2');
echo html_writer::link(
    $toggleurl,
    get_string($showall ? 'showrecent' : 'showall', 'local_forumcare'),
    ['class' => 'btn btn-secondary']
);
if (!$showall) {
    echo html_writer::span(get_string('showingrecent', 'local_forumcare'), 'text-muted');
}
echo html_writer::end_div();

// The list is one region, so local_forumcare/review_queue can apply a decision and swap in a fresh copy
// without reloading the page or closing the groups that are open.
echo html_writer::start_div('', ['id' => 'local-forumcare-reportlist']);
$viewparams = $filterparams + ($showall ? ['showall' => 1] : []);
if ($groupby === report_table::GROUPBY_NONE) {
    $table = new report_table('local-forumcare-reports', $courseid, $forumid, $reporterid, $reporteeid, (bool) $showall, $source);
    $table->define_baseurl(new moodle_url($baseurl, $viewparams));
    $table->set_return_params($viewparams);
    $table->out(25, false);
} else {
    // One collapsible section per reporter or reportee, most reports first, each holding the
    // same table limited to that person. Reporter names are shown only where the table shows them.
    $groupsperpage = 20;
    $lister = new report_table('local-forumcare-groups', $courseid, $forumid, $reporterid, $reporteeid, (bool) $showall, $source);
    [$groups, $totalgroups] = $lister->get_groups($groupby, $groupspage * $groupsperpage, $groupsperpage);

    $userids = array_filter(array_map(fn($group) => (int) $group->groupkey, $groups), fn($id) => $id > 0);
    $groupnamefields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
    $users = $userids ? $DB->get_records_list('user', 'id', $userids, '', 'id, ' . $groupnamefields) : [];

    if (!$groups) {
        echo $OUTPUT->notification(get_string('nothingtodisplay'), \core\output\notification::NOTIFY_INFO, false);
    }
    foreach ($groups as $group) {
        $key = (int) $group->groupkey;
        $showalllink = '';
        if ($groupby === report_table::GROUPBY_REPORTER && $key === \local_forumcare\local\autoreport::REPORTER_ID) {
            $name = get_string('groupautomatic', 'local_forumcare');
            $slug = 'auto';
        } else if ($groupby === report_table::GROUPBY_REPORTER && $key === \local_forumcare\local\shortreplies::GROUP_KEY) {
            $name = get_string('groupshortreplies', 'local_forumcare');
            $slug = 'shortreplies';
        } else if ($groupby === report_table::GROUPBY_REPORTEE && ($key === 0 || $key === (int) $CFG->siteguest)) {
            // Removed posts are no longer attributed to anyone.
            $name = get_string('removedauthor', 'local_forumcare');
            $slug = 'removed';
        } else if (isset($users[$key])) {
            $name = fullname($users[$key]);
            $slug = (string) $key;
            $showalllink = $groupby === report_table::GROUPBY_REPORTER
                ? report_table::show_all_link($courseid, 'reporterid', $key, 'showallbyreporter')
                : report_table::show_all_link($courseid, 'reporteeid', $key, 'showallaboutperson');
        } else {
            // A reporter anonymised by a privacy request, or an account that no longer exists.
            $name = get_string('unknownuser');
            $slug = 'unknown' . ($key < 0 ? 'n' . abs($key) : $key);
        }
        $count = (int) $group->reports;
        $summary = html_writer::span(s($name), 'fw-bold me-2')
            . html_writer::span(
                get_string($count === 1 ? 'groupreportcountone' : 'groupreportcount', 'local_forumcare', $count),
                'badge text-bg-secondary me-2'
            )
            . html_writer::span(
                s(get_string('grouplatest', 'local_forumcare', userdate(
                    $group->latest,
                    get_string('strftimedatetimeshort', 'core_langconfig')
                ))),
                'text-muted small'
            );

        echo html_writer::start_tag('details', [
            'class' => 'local-forumcare-group card mb-2',
            'data-groupby' => $groupby,
            'data-groupkey' => $key,
        ]);
        echo html_writer::tag('summary', $summary, ['class' => 'card-header']);
        echo html_writer::start_div('card-body');
        echo $showalllink;
        $table = new report_table(
            'local-forumcare-reports-' . $groupby . '-' . $slug,
            $courseid,
            $forumid,
            $reporterid,
            $reporteeid,
            (bool) $showall,
            $source
        );
        $table->set_group($groupby, $key);
        $table->define_baseurl(new moodle_url($baseurl, $viewparams));
        $table->set_return_params($viewparams);
        $table->out(25, false);
        echo html_writer::end_div();
        echo html_writer::end_tag('details');
    }

    $pagingurl = new moodle_url($baseurl, array_diff_key($viewparams, ['gpage' => 0]));
    echo $OUTPUT->paging_bar($totalgroups, $groupspage, $groupsperpage, $pagingurl, 'gpage');
}

echo html_writer::end_div();
$PAGE->requires->js_call_amd('local_forumcare/review_queue', 'init');

echo $OUTPUT->footer();
