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

namespace local_forumcare;

use local_forumcare\local\helper;
use local_forumcare\local\shortreplies;
use local_forumcare\output\report_table;

/**
 * Tests for the review queue's grouping by reporter and reportee, and the short-replies type filter.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_forumcare\output\report_table
 */
final class report_grouping_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $forum;

    /** @var \stdClass */
    private $discussion;

    /** @var \stdClass[] Users by label. */
    private $users = [];

    /** @var \stdClass */
    private $reason;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course(['summary' => '']);
        $this->forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        helper::set_forum_enabled((int) $this->forum->id, true);
        foreach (['alice', 'bob', 'carol', 'dan'] as $label) {
            $this->users[$label] = $this->getDataGenerator()->create_and_enrol($this->course, 'student', [
                'firstname' => ucfirst($label),
                'lastname' => 'Tester',
            ]);
        }
        $this->discussion = $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id,
            'forum' => $this->forum->id,
            'userid' => get_admin()->id,
        ]);
        $this->reason = $this->getDataGenerator()->get_plugin_generator('local_forumcare')->create_reason(['name' => 'Rude']);
    }

    /**
     * A reply by a user.
     *
     * @param string $author Label.
     * @param string $message
     * @param int $ago
     * @return \stdClass
     */
    private function reply(
        string $author,
        string $message = 'A perfectly ordinary reply with enough words.',
        int $ago = 0
    ): \stdClass {
        return $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_post([
            'discussion' => $this->discussion->id,
            'parent' => $this->discussion->firstpost,
            'userid' => $this->users[$author]->id,
            'message' => $message,
            'created' => time() - $ago,
        ]);
    }

    /**
     * File a report by a person.
     *
     * @param string $reporter Label.
     * @param \stdClass $post
     * @param int $ago
     * @return int
     */
    private function report(string $reporter, \stdClass $post, int $ago = 0): int {
        global $DB;
        return (int) $DB->insert_record('local_forumcare_report', (object) [
            'postid' => $post->id,
            'discussionid' => $post->discussion,
            'forumid' => $this->forum->id,
            'courseid' => $this->course->id,
            'reporterid' => $this->users[$reporter]->id,
            'reasonid' => $this->reason->id,
            'status' => 'pending',
            'timecreated' => time() - $ago,
        ]);
    }

    /**
     * A table over the whole course with the given type filter.
     *
     * @param string $source
     * @return report_table
     */
    private function table(string $source = report_table::SOURCE_ALL): report_table {
        $table = new report_table('t-' . $source . '-' . random_string(), (int) $this->course->id, 0, 0, 0, true, $source);
        $table->define_baseurl(new \moodle_url('/local/forumcare/report.php', ['courseid' => $this->course->id]));
        return $table;
    }

    /**
     * The ids a table lists.
     *
     * @param report_table $table
     * @return int[]
     */
    private function listed(report_table $table): array {
        $table->setup();
        $table->query_db(100, false);
        $ids = array_map('intval', array_keys($table->rawdata));
        sort($ids);
        return $ids;
    }

    /**
     * A short-replies flag on dan.
     *
     * @return int
     */
    private function flag_dan(): int {
        $flagid = null;
        foreach (['Yes', 'OK', 'Sure'] as $i => $text) {
            $flagid = shortreplies::check_post((int) $this->reply('dan', $text, 30 - $i)->id);
        }
        $this->assertNotNull($flagid);
        return $flagid;
    }

    /**
     * Grouping by reportee: one group per post author, most reports first, ties to the most recent.
     */
    public function test_groups_by_reportee(): void {
        $alicepost = $this->reply('alice');
        $bobpost = $this->reply('bob');
        $this->report('bob', $alicepost, 300);
        $this->report('carol', $alicepost, 200);
        $this->report('alice', $bobpost, 100);
        $flagid = $this->flag_dan();

        [$groups, $total] = $this->table()->get_groups(report_table::GROUPBY_REPORTEE);
        $this->assertSame(3, $total);
        $this->assertSame(
            [(int) $this->users['alice']->id, (int) $this->users['dan']->id, (int) $this->users['bob']->id],
            array_map(fn($g) => (int) $g->groupkey, $groups)
        );
        $this->assertSame([2, 1, 1], array_map(fn($g) => (int) $g->reports, $groups));

        // The group's table lists only that reportee's reports.
        $table = $this->table();
        $table->set_group(report_table::GROUPBY_REPORTEE, (int) $this->users['dan']->id);
        $this->assertSame([$flagid], $this->listed($table));
    }

    /**
     * Grouping by reporter: AutoReport and short-reply flags each have their own automatic group.
     */
    public function test_groups_by_reporter_with_automatic(): void {
        global $DB;
        $alicepost = $this->reply('alice');
        $bobpost = $this->reply('bob');
        $r1 = $this->report('carol', $alicepost, 300);
        $r2 = $this->report('carol', $bobpost, 200);
        $this->report('bob', $alicepost, 100);
        $flagid = $this->flag_dan();
        // An AutoReport report.
        $autoid = (int) $DB->insert_record('local_forumcare_report', (object) [
            'postid' => $bobpost->id, 'discussionid' => $bobpost->discussion, 'forumid' => $this->forum->id,
            'courseid' => $this->course->id, 'reporterid' => \local_forumcare\local\autoreport::REPORTER_ID,
            'reasonid' => $this->reason->id, 'status' => 'pending', 'timecreated' => time() - 50,
        ]);

        [$groups, $total] = $this->table()->get_groups(report_table::GROUPBY_REPORTER);
        $keys = array_map(fn($g) => (int) $g->groupkey, $groups);
        // Carol has 2; then one each, most recent first: the flag (now), AutoReport (50 s ago), bob (100 s ago).
        $this->assertSame(4, $total);
        $this->assertSame(
            [
                (int) $this->users['carol']->id,
                shortreplies::GROUP_KEY,
                \local_forumcare\local\autoreport::REPORTER_ID,
                (int) $this->users['bob']->id,
            ],
            $keys
        );
        $this->assertSame([2, 1, 1, 1], array_map(fn($g) => (int) $g->reports, $groups));

        $table = $this->table();
        $table->set_group(report_table::GROUPBY_REPORTER, \local_forumcare\local\autoreport::REPORTER_ID);
        $this->assertSame([$autoid], $this->listed($table));

        $table = $this->table();
        $table->set_group(report_table::GROUPBY_REPORTER, shortreplies::GROUP_KEY);
        $this->assertSame([$flagid], $this->listed($table));

        $table = $this->table();
        $table->set_group(report_table::GROUPBY_REPORTER, (int) $this->users['carol']->id);
        $this->assertSame([$r1, $r2], $this->listed($table));
    }

    /**
     * Grouping keeps the queue's filters: the type filter narrows the groups too.
     */
    public function test_groups_respect_filters(): void {
        $alicepost = $this->reply('alice');
        $this->report('bob', $alicepost);
        $flagid = $this->flag_dan();

        [$groups, $total] = $this->table(report_table::SOURCE_SHORTREPLIES)->get_groups(report_table::GROUPBY_REPORTEE);
        $this->assertSame(1, $total);
        $this->assertSame((int) $this->users['dan']->id, (int) $groups[0]->groupkey);
        $this->assertSame([$flagid], $this->listed($this->table(report_table::SOURCE_SHORTREPLIES)));
        // The "AutoReport only" filter does not include short-replies flags; "by people" neither.
        $this->assertSame([], $this->listed($this->table(report_table::SOURCE_AUTO)));
        $this->assertNotContains($flagid, $this->listed($this->table(report_table::SOURCE_HUMAN)));
    }

    /**
     * Grouping is limited by separate groups the same way as the ungrouped table.
     */
    public function test_groups_respect_separate_groups(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $forum = $gen->create_module('forum', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        helper::set_forum_enabled((int) $forum->id, true);
        $groupa = $gen->create_group(['courseid' => $this->course->id]);
        $groupb = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $groupb->id, 'userid' => $this->users['alice']->id]);
        $discussion = $gen->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id,
            'forum' => $forum->id,
            'userid' => $this->users['alice']->id,
            'groupid' => $groupb->id,
        ]);
        $DB->insert_record('local_forumcare_report', (object) [
            'postid' => $discussion->firstpost, 'discussionid' => $discussion->id, 'forumid' => $forum->id,
            'courseid' => $this->course->id, 'reporterid' => $this->users['bob']->id,
            'reasonid' => $this->reason->id, 'status' => 'pending', 'timecreated' => time(),
        ]);

        // The admin sees the group B report; a non-editing teacher of group A does not.
        [, $total] = $this->table()->get_groups(report_table::GROUPBY_REPORTER);
        $this->assertSame(1, $total);

        $tutor = $gen->create_and_enrol($this->course, 'teacher');
        $gen->create_group_member(['groupid' => $groupa->id, 'userid' => $tutor->id]);
        $this->setUser($tutor);
        [$groups, $total] = $this->table()->get_groups(report_table::GROUPBY_REPORTER);
        $this->assertSame(0, $total);
        $this->assertSame([], $groups);
    }

    /**
     * A flag row renders its type label, its posts as links, and only "Mark as OK".
     */
    public function test_flag_row_rendering(): void {
        $flagid = $this->flag_dan();
        $table = $this->table();
        $table->setup();
        $table->query_db(100, false);
        $row = $table->rawdata[$flagid];

        $post = $table->col_post($row);
        $this->assertSame(3, substr_count($post, 'mod/forum/discuss.php'));
        $this->assertStringContainsString('>Yes<', $post);
        $this->assertStringContainsString(get_string('flagtype:shortreplies', 'local_forumcare'), $table->col_reason($row));
        // The count and the period the replies span.
        $posts = shortreplies::get_flag_posts([$flagid])[$flagid];
        $format = get_string('strftimedatetimeshort', 'core_langconfig');
        $this->assertStringContainsString(
            s(get_string('flagshortrepliesdetail', 'local_forumcare', (object) [
                'count' => 3,
                'from' => userdate($posts[0]->created, $format),
                'to' => userdate($posts[2]->created, $format),
            ])),
            $table->col_reason($row)
        );
        $this->assertStringContainsString('3 short replies', $table->col_reason($row));
        $this->assertSame('', $table->col_reportcount($row));
        $actions = $table->col_actions($row);
        $this->assertStringContainsString('moderate=ok', $actions);
        // A flag offers the actions of a report, on all of its replies; not "frivolous".
        $this->assertStringContainsString('moderate=hide', $actions);
        $this->assertStringContainsString('moderate=suspend_course', $actions);
        $this->assertStringNotContainsString('moderate=frivolous', $actions);
        $this->assertStringContainsString('Automatic: short replies', $table->col_reporter($row));
    }

    /**
     * An invalid grouping is refused.
     */
    public function test_invalid_grouping(): void {
        $this->expectException(\coding_exception::class);
        $this->table()->get_groups('nonsense');
    }
}
