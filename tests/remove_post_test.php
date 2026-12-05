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
use local_forumcare\output\report_table;

/**
 * Tests for the "Remove post" moderation action.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_forumcare\local\helper::apply_moderation
 */
final class remove_post_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $forum;

    /** @var \stdClass */
    private $discussion;

    /** @var \stdClass */
    private $student;

    /** @var \stdClass */
    private $other;

    /** @var \stdClass */
    private $teacher;

    /** @var \stdClass */
    private $reason;

    protected function setUp(): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['summary' => '', 'enablecompletion' => 1]);
        $this->forum = $gen->create_module('forum', [
            'course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionreplies' => 1,
        ]);
        helper::set_forum_enabled((int) $this->forum->id, true);
        $this->student = $gen->create_and_enrol($this->course, 'student', ['firstname' => 'Sam', 'lastname' => 'Writer']);
        $this->other = $gen->create_and_enrol($this->course, 'student');
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->discussion = $gen->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id,
            'forum' => $this->forum->id,
            'userid' => $this->teacher->id,
            'name' => 'Week 1',
            'message' => 'What did you think of the reading?',
        ]);
        $this->reason = $gen->get_plugin_generator('local_forumcare')->create_reason(['name' => 'Rude']);
    }

    /**
     * A post.
     *
     * @param \stdClass $user
     * @param int $parent The parent post id; 0 for the discussion's first post.
     * @param string $message
     * @return \stdClass
     */
    private function post(\stdClass $user, int $parent, string $message): \stdClass {
        return $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_post([
            'discussion' => $this->discussion->id,
            'parent' => $parent ?: $this->discussion->firstpost,
            'userid' => $user->id,
            'subject' => 'Re: Week 1',
            'message' => $message,
        ]);
    }

    /**
     * A pending report on a post.
     *
     * @param \stdClass $post
     * @param \stdClass $reporter
     * @return int
     */
    private function report(\stdClass $post, \stdClass $reporter): int {
        return (int) $this->getDataGenerator()->get_plugin_generator('local_forumcare')->create_report([
            'postid' => $post->id,
            'reporterid' => $reporter->id,
            'reasonid' => $this->reason->id,
        ])->id;
    }

    /**
     * The forum's completion state for a user, recalculated.
     *
     * @param \stdClass $user
     * @return int
     */
    private function completion_state(\stdClass $user): int {
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $completion = new \completion_info($this->course);
        $completion->update_state($cm, COMPLETION_UNKNOWN, $user->id);
        return (int) $completion->get_data($cm, false, $user->id)->completionstate;
    }

    /**
     * A removed post that has replies stays as an anonymous placeholder: no content, no author,
     * no attachments, and it no longer counts as the student's post.
     */
    public function test_remove_post_with_replies_leaves_anonymous_placeholder(): void {
        global $CFG, $DB;
        $post = $this->post($this->student, 0, 'You are all idiots.');
        $reply = $this->post($this->other, (int) $post->id, 'That is not kind.');
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $context = \context_module::instance($cm->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_forum', 'filearea' => 'attachment',
            'itemid' => $post->id, 'filepath' => '/', 'filename' => 'rant.txt',
        ], 'More of the same.');
        $this->assertSame(COMPLETION_COMPLETE, $this->completion_state($this->student));

        $first = $this->report($post, $this->other);
        $second = $this->report($post, $this->teacher);
        helper::apply_moderation($first, 'hide', (int) $this->teacher->id);
        $this->assertTrue($DB->record_exists('local_forumcare_hidden', ['postid' => $post->id]));

        helper::apply_moderation($first, 'remove', (int) $this->teacher->id);

        $row = $DB->get_record('forum_posts', ['id' => $post->id]);
        $this->assertNotFalse($row, 'The placeholder stays for the reply');
        $this->assertEquals(1, $row->deleted);
        $this->assertEquals($CFG->siteguest, $row->userid);
        $this->assertStringNotContainsString('idiots', $row->message . $row->subject);
        $this->assertSame(get_string('postremovedsubject', 'local_forumcare'), $row->subject);
        $this->assertSame('', $row->attachment);
        $this->assertFalse($DB->record_exists('local_forumcare_hidden', ['postid' => $post->id]));
        $this->assertTrue(get_file_storage()->is_area_empty($context->id, 'mod_forum', 'attachment', $post->id));
        // The reply is untouched and still under it.
        $this->assertEquals($post->id, $DB->get_field('forum_posts', 'parent', ['id' => $reply->id]));
        // Nothing in the forum is the student's any more, so the reply no longer completes the activity.
        $this->assertSame(0, $DB->count_records('forum_posts', ['userid' => $this->student->id]));
        $this->assertSame(COMPLETION_INCOMPLETE, $this->completion_state($this->student));

        foreach ([$first, $second] as $reportid) {
            $report = $DB->get_record('local_forumcare_report', ['id' => $reportid]);
            $this->assertSame('reviewed', $report->status);
            $this->assertSame('removed', $report->outcome);
            $this->assertEquals($this->teacher->id, $report->reviewedby);
        }

        // Removal is final.
        try {
            helper::apply_moderation($first, 'undo', (int) $this->teacher->id);
            $this->fail('A removed post\'s report was reopened');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorpostremoved', $e->errorcode);
        }
    }

    /**
     * A removed post with no replies is deleted outright; its report stays in the queue, unattributed.
     */
    public function test_remove_post_without_replies_deletes_it(): void {
        global $DB;
        $this->setUser($this->teacher);
        $post = $this->post($this->student, 0, 'Spam spam spam.');
        $reportid = $this->report($post, $this->other);

        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);

        $this->assertFalse($DB->record_exists('forum_posts', ['id' => $post->id]));
        $this->assertTrue($DB->record_exists('forum_discussions', ['id' => $this->discussion->id]));

        $table = new report_table('t-removed', (int) $this->course->id, 0, 0, 0, true, report_table::SOURCE_ALL);
        $table->define_baseurl(new \moodle_url('/local/forumcare/report.php', ['courseid' => $this->course->id]));
        $table->setup();
        $table->query_db(100, false);
        $this->assertArrayHasKey($reportid, $table->rawdata);
        $row = $table->rawdata[$reportid];
        $this->assertStringContainsString(get_string('postremovedsubject', 'local_forumcare'), $table->col_post($row));
        $this->assertStringNotContainsString('Spam', $table->col_post($row));
        $this->assertSame(get_string('removedauthor', 'local_forumcare'), $table->col_reportee($row));
        $this->assertStringNotContainsString('Sam', $table->col_reportee($row));
        $this->assertSame('', $table->col_actions($row));
    }

    /**
     * A discussion's first post: without replies the discussion goes; with replies its name and author are anonymised.
     */
    public function test_remove_first_post(): void {
        global $CFG, $DB;
        $gen = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        $lonely = $gen->create_discussion([
            'course' => $this->course->id, 'forum' => $this->forum->id, 'userid' => $this->student->id,
            'name' => 'Rude title',
        ]);
        $answered = $gen->create_discussion([
            'course' => $this->course->id, 'forum' => $this->forum->id, 'userid' => $this->student->id,
            'name' => 'Another rude title',
        ]);
        $gen->create_post([
            'discussion' => $answered->id, 'parent' => $answered->firstpost, 'userid' => $this->other->id,
        ]);

        $first = $this->report($DB->get_record('forum_posts', ['id' => $lonely->firstpost]), $this->other);
        $second = $this->report($DB->get_record('forum_posts', ['id' => $answered->firstpost]), $this->other);
        helper::apply_moderation($first, 'remove', (int) $this->teacher->id);
        helper::apply_moderation($second, 'remove', (int) $this->teacher->id);

        $this->assertFalse($DB->record_exists('forum_discussions', ['id' => $lonely->id]));
        $discussion = $DB->get_record('forum_discussions', ['id' => $answered->id]);
        $this->assertSame(get_string('postremovedsubject', 'local_forumcare'), $discussion->name);
        $this->assertEquals($CFG->siteguest, $discussion->userid);
    }

    /**
     * Only moderators who may delete any post in the forum can remove; the button is not offered to others.
     */
    public function test_remove_needs_delete_any_post(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Rude.');
        $reportid = $this->report($post, $this->other);
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/forum:deleteanypost', CAP_PROHIBIT, $roleid, \context_module::instance($cm->id), true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse(helper::can_remove_post_in_forum((int) $this->forum->id, (int) $this->teacher->id));

        try {
            helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);
            $this->fail('A teacher without mod/forum:deleteanypost removed a post');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorcannotremovepost', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('forum_posts', ['id' => $post->id, 'deleted' => 0]));

        $this->setUser($this->teacher);
        $table = new report_table('t-cap', (int) $this->course->id, 0, 0, 0, true, report_table::SOURCE_ALL);
        $table->define_baseurl(new \moodle_url('/local/forumcare/report.php', ['courseid' => $this->course->id]));
        $table->setup();
        $table->query_db(100, false);
        $this->assertStringNotContainsString('moderate=remove', $table->col_actions($table->rawdata[$reportid]));

        $this->setAdminUser();
        $table = new report_table('t-cap2', (int) $this->course->id, 0, 0, 0, true, report_table::SOURCE_ALL);
        $table->define_baseurl(new \moodle_url('/local/forumcare/report.php', ['courseid' => $this->course->id]));
        $table->setup();
        $table->query_db(100, false);
        $this->assertStringContainsString('moderate=remove', $table->col_actions($table->rawdata[$reportid]));
    }

    /**
     * The reporter of a deleted post's report still finds that report in a privacy request.
     */
    public function test_privacy_reporter_keeps_report_of_deleted_post(): void {
        $post = $this->post($this->student, 0, 'Spam.');
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);

        $contexts = privacy\provider::get_contexts_for_userid((int) $this->other->id)->get_contextids();
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $this->assertContains((int) \context_module::instance($cm->id)->id, array_map('intval', $contexts));
        // The author has nothing left here.
        $this->assertSame([], privacy\provider::get_contexts_for_userid((int) $this->student->id)->get_contextids());
    }
}
