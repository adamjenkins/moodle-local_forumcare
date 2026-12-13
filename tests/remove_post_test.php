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
 * Tests for the "Remove post" moderation action and undoing it.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_forumcare\local\helper::apply_moderation
 * @covers     \local_forumcare\local\removal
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
     * The decision column of a report, as the given user sees it in the review queue.
     *
     * @param int $reportid
     * @param \stdClass $user
     * @return array [row, report_table]
     */
    private function queue_row(int $reportid, \stdClass $user): array {
        $this->setUser($user);
        $table = new report_table('t' . random_string(6), (int) $this->course->id, 0, 0, 0, true, report_table::SOURCE_ALL);
        $table->define_baseurl(new \moodle_url('/local/forumcare/report.php', ['courseid' => $this->course->id]));
        $table->setup();
        $table->query_db(100, false);
        $this->assertArrayHasKey($reportid, $table->rawdata);
        return [$table->rawdata[$reportid], $table];
    }

    /**
     * A removed post that has replies stays as an anonymous placeholder that does not count as
     * the student's post; undoing the removal puts back the post, its author, its file, its
     * hidden state and the reports, and it counts again.
     */
    public function test_remove_post_with_replies_leaves_placeholder_and_undo_restores_it(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $post = $this->post($this->student, 0, 'You are all idiots.');
        $reply = $this->post($this->other, (int) $post->id, 'That is not kind.');
        $original = $DB->get_record('forum_posts', ['id' => $post->id]);
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $context = \context_module::instance($cm->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_forum', 'filearea' => 'attachment',
            'itemid' => $post->id, 'filepath' => '/', 'filename' => 'rant.txt',
        ], 'More of the same.');
        $this->assertSame(COMPLETION_COMPLETE, $this->completion_state($this->student));
        $this->assertSame(1, (int) forum_count_user_posts($this->forum->id, $this->student->id)->postcount);

        $first = $this->report($post, $this->other);
        $second = $this->report($post, $this->teacher);
        // Removing a post that is already hidden keeps its original text.
        helper::apply_moderation($first, 'hide', (int) $this->teacher->id);
        $hiddenmessage = $DB->get_field('forum_posts', 'message', ['id' => $post->id]);

        helper::apply_moderation($first, 'remove', (int) $this->teacher->id);

        $row = $DB->get_record('forum_posts', ['id' => $post->id]);
        $this->assertNotFalse($row, 'The placeholder stays for the reply');
        $this->assertEquals(1, $row->deleted);
        $this->assertEquals($CFG->siteguest, $row->userid);
        $this->assertStringNotContainsString('idiots', $row->message . $row->subject);
        // Emptied as core empties an erased post: the wording comes from language strings when shown.
        $this->assertSame('', $row->subject);
        $this->assertSame('', $row->message);
        $this->assertSame('', $row->attachment);
        $this->assertFalse($DB->record_exists('local_forumcare_hidden', ['postid' => $post->id]));
        $this->assertTrue(get_file_storage()->is_area_empty($context->id, 'mod_forum', 'attachment', $post->id));
        $this->assertEquals($post->id, $DB->get_field('forum_posts', 'parent', ['id' => $reply->id]));
        // The placeholder does not count as the student's post: post count, completion.
        $this->assertSame(0, $DB->count_records('forum_posts', ['userid' => $this->student->id]));
        $this->assertSame(0, (int) forum_count_user_posts($this->forum->id, $this->student->id)->postcount);
        $this->assertSame(COMPLETION_INCOMPLETE, $this->completion_state($this->student));
        // The post is kept by forum care, with its original text and file.
        $removed = $DB->get_record('local_forumcare_removed', ['postid' => $post->id], '*', MUST_EXIST);
        $this->assertEquals($this->student->id, $removed->userid);
        $this->assertSame('You are all idiots.', $removed->message);
        $this->assertEquals(1, $removed->placeholder);
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'local_forumcare', 'removedattachment', $removed->id, 'id', false);
        $this->assertCount(1, $files);
        foreach ([$first, $second] as $reportid) {
            $report = $DB->get_record('local_forumcare_report', ['id' => $reportid]);
            $this->assertSame('reviewed', $report->status);
            $this->assertSame('removed', $report->outcome);
            $this->assertEquals($this->teacher->id, $report->reviewedby);
        }
        // Nothing else can be decided until the removal is undone.
        try {
            helper::apply_moderation($first, 'ok', (int) $this->teacher->id);
            $this->fail('A removed post\'s report was marked OK');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorpostremoved', $e->errorcode);
        }

        helper::apply_moderation($second, 'undo', (int) $this->teacher->id);

        $restored = $DB->get_record('forum_posts', ['id' => $post->id]);
        foreach (['userid', 'subject', 'created', 'modified', 'parent', 'discussion', 'attachment', 'deleted'] as $field) {
            $this->assertEquals($original->$field, $restored->$field, $field);
        }
        // It was hidden pending review when removed, so it comes back hidden, with its original kept.
        $this->assertSame($hiddenmessage, $restored->message);
        $hiddenoriginal = $DB->get_field('local_forumcare_hidden', 'originalmessage', ['postid' => $post->id]);
        $this->assertSame('You are all idiots.', $hiddenoriginal);
        $this->assertCount(1, get_file_storage()->get_area_files($context->id, 'mod_forum', 'attachment', $post->id, 'id', false));
        $this->assertTrue(get_file_storage()->is_area_empty($context->id, 'local_forumcare', 'removedattachment', $removed->id));
        $this->assertFalse($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));
        $this->assertSame(1, (int) forum_count_user_posts($this->forum->id, $this->student->id)->postcount);
        $this->assertSame(COMPLETION_COMPLETE, $this->completion_state($this->student));
        foreach ([$first, $second] as $reportid) {
            $report = $DB->get_record('local_forumcare_report', ['id' => $reportid]);
            $this->assertSame('pending', $report->status);
            $this->assertNull($report->outcome);
        }

        // Undoing twice changes nothing and loses nothing.
        helper::apply_moderation($second, 'undo', (int) $this->teacher->id);
        $this->assertEquals($restored, $DB->get_record('forum_posts', ['id' => $post->id]));
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $first]));
    }

    /**
     * A removed post with no replies leaves the forum; the queue still shows the teacher what was
     * removed and who wrote it, with the decision and one "Undo this judgment" button.
     */
    public function test_remove_post_without_replies_deletes_it_and_undo_restores_it(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Spam spam spam.');
        $original = $DB->get_record('forum_posts', ['id' => $post->id]);
        $reportid = $this->report($post, $this->other);

        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);

        $this->assertFalse($DB->record_exists('forum_posts', ['id' => $post->id]));
        $this->assertTrue($DB->record_exists('forum_discussions', ['id' => $this->discussion->id]));
        $this->assertEquals(0, $DB->get_field('local_forumcare_removed', 'placeholder', ['postid' => $post->id]));

        [$row, $table] = $this->queue_row($reportid, $this->teacher);
        $this->assertStringContainsString('Removed by a moderator', $table->col_post($row));
        $this->assertStringContainsString('Spam spam spam.', $table->col_post($row));
        $this->assertStringContainsString('Sam Writer', $table->col_reportee($row));
        $actions = $table->col_actions($row);
        $this->assertStringContainsString('Decision: Removed', $actions);
        $this->assertStringContainsString('Undo this judgment', $actions);
        $this->assertStringContainsString('btn-secondary', $actions);
        $this->assertStringNotContainsString('btn-danger', $actions);
        $this->assertStringNotContainsString('btn-success', $actions);
        $this->assertSame(1, substr_count($actions, 'moderate='));

        helper::apply_moderation($reportid, 'undo', (int) $this->teacher->id);

        $restored = $DB->get_record('forum_posts', ['id' => $post->id]);
        $this->assertEquals($original, $restored);
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $reportid]));
    }

    /**
     * A discussion's first post: without replies the discussion goes, with replies it is headed by
     * the placeholder; undoing either brings back the discussion as it was, under the same ids.
     */
    public function test_remove_and_restore_first_post(): void {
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
        $lonelyrow = $DB->get_record('forum_discussions', ['id' => $lonely->id]);
        $lonelypost = $DB->get_record('forum_posts', ['id' => $lonely->firstpost]);

        $first = $this->report($lonelypost, $this->other);
        $second = $this->report($DB->get_record('forum_posts', ['id' => $answered->firstpost]), $this->other);
        helper::apply_moderation($first, 'remove', (int) $this->teacher->id);
        helper::apply_moderation($second, 'remove', (int) $this->teacher->id);

        $this->assertFalse($DB->record_exists('forum_discussions', ['id' => $lonely->id]));
        $discussion = $DB->get_record('forum_discussions', ['id' => $answered->id]);
        $this->assertSame(get_string('postremovedsubject', 'local_forumcare'), $discussion->name);
        $this->assertEquals($CFG->siteguest, $discussion->userid);
        $this->assertSame(0, $DB->count_records('forum_discussions', ['userid' => $this->student->id]));

        helper::apply_moderation($first, 'undo', (int) $this->teacher->id);
        helper::apply_moderation($second, 'undo', (int) $this->teacher->id);

        $this->assertEquals($lonelyrow, $DB->get_record('forum_discussions', ['id' => $lonely->id]));
        $this->assertEquals($lonelypost, $DB->get_record('forum_posts', ['id' => $lonely->firstpost]));
        $discussion = $DB->get_record('forum_discussions', ['id' => $answered->id]);
        $this->assertSame('Another rude title', $discussion->name);
        $this->assertEquals($this->student->id, $discussion->userid);
    }

    /**
     * Ratings of a removed post stop counting towards the author's grade and count again once it is restored.
     */
    public function test_ratings_leave_the_grade_and_come_back(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->dirroot . '/rating/lib.php');
        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id, 'assessed' => RATING_AGGREGATE_SUM, 'scale' => 10,
        ]);
        helper::set_forum_enabled((int) $forum->id, true);
        $discussion = $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id, 'forum' => $forum->id, 'userid' => $this->student->id, 'name' => 'Rated',
        ]);
        $cm = get_coursemodule_from_instance('forum', $forum->id);
        $DB->insert_record('rating', (object) [
            'contextid' => \context_module::instance($cm->id)->id, 'component' => 'mod_forum', 'ratingarea' => 'post',
            'itemid' => $discussion->firstpost, 'scaleid' => 10, 'rating' => 7, 'userid' => $this->teacher->id,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $forumrow = $DB->get_record('forum', ['id' => $forum->id]);
        $forumrow->cmidnumber = $cm->idnumber;
        forum_update_grades($forumrow, $this->student->id);
        $grade = fn() => grade_get_grades($this->course->id, 'mod', 'forum', $forum->id, $this->student->id)
            ->items[0]->grades[$this->student->id]->grade;
        $this->assertEquals(7, $grade());

        $reportid = $this->report($DB->get_record('forum_posts', ['id' => $discussion->firstpost]), $this->other);
        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);
        $this->assertEmpty($grade());

        helper::apply_moderation($reportid, 'undo', (int) $this->teacher->id);
        $this->assertEquals(7, $grade());
        $this->assertSame(1, $DB->count_records('rating', ['itemid' => $discussion->firstpost, 'component' => 'mod_forum']));
    }

    /**
     * Replies written under the placeholder after the removal stay when the post is restored.
     */
    public function test_replies_to_the_placeholder_stay(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Rude.');
        $this->post($this->other, (int) $post->id, 'Hmm.');
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);
        // A later reply in the thread, under the placeholder.
        $later = $this->post($this->teacher, (int) $post->id, 'Please keep it civil.');

        helper::apply_moderation($reportid, 'undo', (int) $this->teacher->id);

        $this->assertEquals($post->id, $DB->get_field('forum_posts', 'parent', ['id' => $later->id]));
        $this->assertSame(2, $DB->count_records('forum_posts', ['parent' => $post->id]));
        $this->assertEquals($this->student->id, $DB->get_field('forum_posts', 'userid', ['id' => $post->id]));
    }

    /**
     * A removed reply whose discussion is deleted since cannot be restored: the error says so and nothing is lost.
     */
    public function test_restore_refused_when_discussion_deleted(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $post = $this->post($this->student, 0, 'Rude.');
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        forum_delete_discussion(
            $DB->get_record('forum_discussions', ['id' => $this->discussion->id]),
            false,
            $this->course,
            $cm,
            $DB->get_record('forum', ['id' => $this->forum->id])
        );

        try {
            helper::apply_moderation($reportid, 'undo', (int) $this->teacher->id);
            $this->fail('A reply was restored into a deleted discussion');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorcannotrestorepost', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));
        $this->assertSame('removed', $DB->get_field('local_forumcare_report', 'outcome', ['id' => $reportid]));
    }

    /**
     * Deleting the forum deletes forum care's copy of the removed post, and its files.
     */
    public function test_deleting_the_forum_deletes_the_copy(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Rude.');
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $context = \context_module::instance($cm->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_forum', 'filearea' => 'attachment',
            'itemid' => $post->id, 'filepath' => '/', 'filename' => 'rant.txt',
        ], 'More.');
        helper::apply_moderation($this->report($post, $this->other), 'remove', (int) $this->teacher->id);
        $this->assertTrue($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));

        // The course_delete_module() function is deprecated from 5.2; cmactions::delete() does not exist before it.
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            \core_courseformat\formatactions::cm($cm->course)->delete($cm->id);
        } else {
            course_delete_module($cm->id);
        }

        $this->assertFalse($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));
        $this->assertSame(0, $DB->count_records('files', ['component' => 'local_forumcare', 'contextid' => $context->id]));
    }

    /**
     * Deleting the course deletes forum care's copy of the removed post.
     */
    public function test_deleting_the_course_deletes_the_copy(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Rude.');
        helper::apply_moderation($this->report($post, $this->other), 'remove', (int) $this->teacher->id);

        delete_course($this->course->id, false);

        $this->assertFalse($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));
    }

    /**
     * A course reset that deletes forum posts deletes the copy; one that does not keeps the copy and its report.
     */
    public function test_course_reset(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $post = $this->post($this->student, 0, 'Rude.');
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);

        reset_course_userdata((object) ['id' => $this->course->id, 'reset_completion' => 1]);
        $this->assertTrue($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));
        $this->assertTrue($DB->record_exists('local_forumcare_report', ['id' => $reportid]));

        reset_course_userdata((object) ['id' => $this->course->id, 'reset_forum_all' => 1]);
        $this->assertFalse($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));
    }

    /**
     * Only moderators who may delete any post in the forum can remove or restore; the buttons are not offered to others.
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

        [$row, $table] = $this->queue_row($reportid, $this->teacher);
        $this->assertStringNotContainsString('moderate=remove', $table->col_actions($row));
        [$row, $table] = $this->queue_row($reportid, get_admin());
        $this->assertStringContainsString('moderate=remove', $table->col_actions($row));

        // Removed by the admin: the teacher sees the decision but cannot undo it.
        $admin = get_admin();
        helper::apply_moderation($reportid, 'remove', (int) $admin->id);
        [$row, $table] = $this->queue_row($reportid, $this->teacher);
        $this->assertStringContainsString('Decision: Removed', $table->col_actions($row));
        $this->assertStringNotContainsString('moderate=undo', $table->col_actions($row));
        try {
            helper::apply_moderation($reportid, 'undo', (int) $this->teacher->id);
            $this->fail('A teacher without mod/forum:deleteanypost restored a post');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorcannotremovepost', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('forum_posts', ['id' => $post->id]));
    }

    /**
     * Privacy: the author gets their removed post in an export, an erasure deletes it, and the
     * reporter still finds their report.
     */
    public function test_privacy_removed_post(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Spam.');
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $context = \context_module::instance($cm->id);

        $contexts = array_map('intval', privacy\provider::get_contexts_for_userid((int) $this->other->id)->get_contextids());
        $this->assertContains((int) $context->id, $contexts);
        $contexts = array_map('intval', privacy\provider::get_contexts_for_userid((int) $this->student->id)->get_contextids());
        $this->assertContains((int) $context->id, $contexts);
        $userlist = new \core_privacy\local\request\userlist($context, 'local_forumcare');
        privacy\provider::get_users_in_context($userlist);
        $this->assertContains((int) $this->student->id, array_map('intval', $userlist->get_userids()));
        $this->assertContains((int) $this->teacher->id, array_map('intval', $userlist->get_userids()));

        $approved = new \core_privacy\local\request\approved_contextlist($this->student, 'local_forumcare', [$context->id]);
        privacy\provider::export_user_data($approved);
        $data = \core_privacy\local\request\writer::with_context($context)->get_data(['Forum care']);
        $this->assertCount(1, $data->removedposts);
        $this->assertSame('Spam.', $data->removedposts[0]['message']);
        $this->assertSame('author', $data->removedposts[0]['role']);
        // The report against the post is still the student's, as reportee.
        $this->assertSame('reportee', $data->reports[0]['role']);

        privacy\provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));
        $this->assertTrue($DB->record_exists('local_forumcare_report', ['id' => $reportid]));
    }

    /**
     * Privacy: deleting all data in the forum's context deletes the removed posts kept there.
     */
    public function test_privacy_delete_context_deletes_removed_posts(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Spam.');
        helper::apply_moderation($this->report($post, $this->other), 'remove', (int) $this->teacher->id);
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);

        privacy\provider::delete_data_for_all_users_in_context(\context_module::instance($cm->id));

        $this->assertFalse($DB->record_exists('local_forumcare_removed', ['postid' => $post->id]));
    }

    /**
     * The reporter and reportee columns link to every report by, or about, that person, and the
     * reportee filter and grouping find the author of a removed post.
     */
    public function test_show_all_links_and_removed_author(): void {
        $post = $this->post($this->student, 0, 'Rude.');
        $this->post($this->other, (int) $post->id, 'Hmm.');
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);

        [$row, $table] = $this->queue_row($reportid, $this->teacher);
        $reporter = $table->col_reporter($row);
        $this->assertStringContainsString('Show all reports by this reporter', $reporter);
        $this->assertStringContainsString('reporterid=' . $this->other->id, $reporter);
        $reportee = $table->col_reportee($row);
        $this->assertStringContainsString('Show all reports about this person', $reportee);
        $this->assertStringContainsString('reporteeid=' . $this->student->id, $reportee);

        $filtered = new report_table('tf', (int) $this->course->id, 0, 0, (int) $this->student->id, true);
        $filtered->define_baseurl(new \moodle_url('/local/forumcare/report.php', ['courseid' => $this->course->id]));
        $filtered->setup();
        $filtered->query_db(100, false);
        $this->assertArrayHasKey($reportid, $filtered->rawdata);

        [$groups] = $filtered->get_groups(report_table::GROUPBY_REPORTEE);
        $this->assertEquals($this->student->id, $groups[0]->groupkey);
    }

    /**
     * Other decisions get the same treatment: the decision and one grey "Undo this judgment".
     */
    public function test_decision_replaces_the_action_buttons(): void {
        $post = $this->post($this->student, 0, 'Fine, really.');
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'ok', (int) $this->teacher->id);

        [$row, $table] = $this->queue_row($reportid, $this->teacher);
        $actions = $table->col_actions($row);
        $this->assertStringContainsString('Decision: OK', $actions);
        $this->assertStringContainsString('Undo this judgment', $actions);
        $this->assertSame(1, substr_count($actions, 'moderate='));

        helper::apply_moderation($reportid, 'undo', (int) $this->teacher->id);
        $post2 = $this->post($this->student, 0, 'Rude.');
        $suspended = $this->report($post2, $this->other);
        helper::apply_moderation($suspended, 'suspend_course', (int) $this->teacher->id);
        [$row, $table] = $this->queue_row($suspended, $this->teacher);
        $this->assertStringContainsString('Decision: Suspended in this course', $table->col_actions($row));
    }

    /**
     * A post hidden pending review still shows the reviewer what it said, in full, not the placeholder.
     */
    public function test_hidden_post_content_shown_to_reviewer(): void {
        $long = '<p>You are all wrong about the reading and I will not explain why, because explaining things to '
            . 'people like you is a waste of my afternoon. Final words: lemon kettle.</p>';
        $post = $this->post($this->student, 0, $long);
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'hide', (int) $this->teacher->id);

        [$row, $table] = $this->queue_row($reportid, $this->teacher);
        $html = $table->col_post($row);
        $this->assertStringContainsString('You are all wrong about the reading', $html);
        // The whole post, not only the excerpt.
        $this->assertStringContainsString('lemon kettle', $html);
        $this->assertStringNotContainsString(get_string(helper::HIDDEN_PLACEHOLDER_MANUAL_LANGKEY, 'local_forumcare'), $html);
    }

    /**
     * A report reopened after its post was removed only closes again: no hiding or suspending the placeholder,
     * which would write the placeholder over the post when it is restored, or suspend the guest account.
     */
    public function test_no_post_actions_on_a_removed_post(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Rude words.');
        $this->post($this->other, (int) $post->id, 'That was rude.');
        $earlier = $this->report($post, $this->other);
        helper::apply_moderation($earlier, 'ok', (int) $this->teacher->id);
        $later = $this->report($post, $this->teacher);
        helper::apply_moderation($later, 'remove', (int) $this->teacher->id);

        // The earlier decision can still be undone: that only reopens it.
        helper::apply_moderation($earlier, 'undo', (int) $this->teacher->id);
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $earlier]));
        [$row, $table] = $this->queue_row($earlier, $this->teacher);
        $actions = $table->col_actions($row);
        $this->assertStringNotContainsString('moderate=hide', $actions);
        $this->assertStringNotContainsString('moderate=suspend', $actions);

        foreach (['hide', 'suspend_course', 'suspend_site', 'remove'] as $action) {
            try {
                helper::apply_moderation($earlier, $action, (int) get_admin()->id);
                $this->fail("$action was applied to a removed post");
            } catch (\moodle_exception $e) {
                $this->assertSame('errorpostremoved', $e->errorcode);
            }
        }
        $this->assertFalse($DB->record_exists('local_forumcare_hidden', ['postid' => $post->id]));
        $this->assertSame(0, (int) $DB->get_field('user', 'suspended', ['id' => $GLOBALS['CFG']->siteguest]));

        // Restoring brings back the real text, and closing the reopened report leaves it there.
        helper::apply_moderation($later, 'undo', (int) $this->teacher->id);
        helper::apply_moderation($earlier, 'ok', (int) $this->teacher->id);
        $this->assertSame('Rude words.', $DB->get_field('forum_posts', 'message', ['id' => $post->id]));
    }

    /**
     * Removing is checked against the forum the post is in now, not the one it was reported in.
     */
    public function test_remove_checks_the_forum_the_post_is_in_now(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Rude.');
        $reportid = $this->report($post, $this->other);
        // The discussion is moved to a forum where teachers may not delete posts.
        $other = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        $DB->set_field('forum_discussions', 'forum', $other->id, ['id' => $this->discussion->id]);
        $cm = get_coursemodule_from_instance('forum', $other->id);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/forum:deleteanypost', CAP_PROHIBIT, $roleid, \context_module::instance($cm->id), true);
        accesslib_clear_all_caches_for_unit_testing();

        try {
            helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);
            $this->fail('The post was removed from a forum where the teacher may not delete posts');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorcannotremovepost', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('forum_posts', ['id' => $post->id, 'deleted' => 0]));
    }

    /**
     * The discussion page and the discussion list get the removed posts' ids as a JSON data block, the same
     * size of script call however many there are, and the label is left to the language pack.
     */
    public function test_relabel_data_block(): void {
        global $DB;
        $post = $this->post($this->student, 0, 'Rude.');
        $this->post($this->other, (int) $post->id, 'Hm.');
        helper::apply_moderation($this->report($post, $this->other), 'remove', (int) $this->teacher->id);
        $first = $this->report($DB->get_record('forum_posts', ['id' => $this->discussion->firstpost]), $this->other);
        helper::apply_moderation($first, 'remove', (int) $this->teacher->id);
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $this->setUser($this->other);

        $data = function (string $pagetype, array $params) use ($cm): ?array {
            $page = new \moodle_page();
            $page->set_cm($cm);
            $page->set_pagetype($pagetype);
            $script = $pagetype === 'mod-forum-view' ? 'view' : 'discuss';
            $page->set_url(new \moodle_url('/mod/forum/' . $script . '.php', $params));
            $GLOBALS['PAGE'] = $page;
            $hook = new \core\hook\output\before_footer_html_generation($page->get_renderer('core'));
            \local_forumcare\local\hook_callbacks::before_footer($hook);
            $pattern = '~<script type="application/json" id="local-forumcare-removed">(.*?)</script>~';
            if (!preg_match($pattern, $hook->get_output(), $m)) {
                return null;
            }
            return json_decode($m[1], true);
        };

        $discuss = $data('mod-forum-discuss', ['d' => $this->discussion->id]);
        $this->assertNotNull($discuss, 'No data block on the discussion page');
        $this->assertEqualsCanonicalizing([(int) $post->id, (int) $this->discussion->firstpost], $discuss['posts']);
        $this->assertStringNotContainsString('Removed by a moderator', json_encode($discuss));
        $view = $data('mod-forum-view', ['id' => $cm->id]);
        $this->assertSame([(int) $this->discussion->id], $view['discussions']);
        $this->assertSame([], $view['posts']);
    }

    /**
     * Privacy: a rater's rating kept with a removed post is theirs. It is in their export, and after their
     * data is erased, undoing the removal does not bring it back.
     */
    public function test_privacy_rater_of_removed_post(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/rating/lib.php');
        $forum = $this->getDataGenerator()->create_module('forum', [
            'course' => $this->course->id, 'assessed' => RATING_AGGREGATE_SUM, 'scale' => 10,
        ]);
        helper::set_forum_enabled((int) $forum->id, true);
        $discussion = $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id, 'forum' => $forum->id, 'userid' => $this->teacher->id, 'name' => 'Rated',
        ]);
        $post = $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_post([
            'discussion' => $discussion->id, 'parent' => $discussion->firstpost, 'userid' => $this->student->id,
            'message' => 'Spam.',
        ]);
        $cm = get_coursemodule_from_instance('forum', $forum->id);
        $context = \context_module::instance($cm->id);
        $rater = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $DB->insert_record('rating', (object) [
            'contextid' => $context->id, 'component' => 'mod_forum', 'ratingarea' => 'post',
            'itemid' => $post->id, 'scaleid' => 10, 'rating' => 3, 'userid' => $rater->id,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $reportid = $this->report($post, $this->other);
        helper::apply_moderation($reportid, 'remove', (int) $this->teacher->id);

        // The rater is found, and gets their rating in an export.
        $contexts = array_map('intval', privacy\provider::get_contexts_for_userid((int) $rater->id)->get_contextids());
        $this->assertContains((int) $context->id, $contexts);
        $userlist = new \core_privacy\local\request\userlist($context, 'local_forumcare');
        privacy\provider::get_users_in_context($userlist);
        $this->assertContains((int) $rater->id, array_map('intval', $userlist->get_userids()));
        $approved = new \core_privacy\local\request\approved_contextlist($rater, 'local_forumcare', [$context->id]);
        privacy\provider::export_user_data($approved);
        $data = \core_privacy\local\request\writer::with_context($context)->get_data(['Forum care']);
        $this->assertSame(3, $data->removedposts[0]['yourrating']);
        $this->assertArrayNotHasKey('message', $data->removedposts[0]);

        // Erased: the rating does not come back with the post.
        privacy\provider::delete_data_for_user($approved);
        helper::apply_moderation($reportid, 'undo', (int) $this->teacher->id);
        $this->assertTrue($DB->record_exists('forum_posts', ['id' => $post->id, 'userid' => $this->student->id]));
        $this->assertFalse($DB->record_exists('rating', ['itemid' => $post->id, 'component' => 'mod_forum']));
    }
}
