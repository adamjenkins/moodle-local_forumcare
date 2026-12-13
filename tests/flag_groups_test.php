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
 * Short-reply flags under separate groups: a flag spans the course, and each moderator sees and acts
 * on the replies in their own groups only.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_forumcare\local\shortreplies::get_flag_posts
 * @covers     \local_forumcare\local\helper::apply_moderation
 * @covers     \local_forumcare\output\report_table
 */
final class flag_groups_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $forum;

    /** @var \stdClass */
    private $groupa;

    /** @var \stdClass */
    private $groupb;

    /** @var \stdClass Non-editing teacher in group A only. */
    private $tutor;

    /** @var \stdClass Editing teacher (accessallgroups). */
    private $teacher;

    /** @var \stdClass Student in groups A and B. */
    private $student;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['summary' => '']);
        $this->forum = $gen->create_module('forum', ['course' => $this->course->id, 'groupmode' => SEPARATEGROUPS]);
        helper::set_forum_enabled((int) $this->forum->id, true);
        $this->groupa = $gen->create_group(['courseid' => $this->course->id]);
        $this->groupb = $gen->create_group(['courseid' => $this->course->id]);
        $this->tutor = $gen->create_and_enrol($this->course, 'teacher');
        $gen->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->tutor->id]);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $this->groupa->id, 'userid' => $this->student->id]);
        $gen->create_group_member(['groupid' => $this->groupb->id, 'userid' => $this->student->id]);
    }

    /**
     * A short reply by the student in a new discussion of the given group, checked as the observer does.
     *
     * @param int $groupid
     * @param string $message
     * @param int $ago Seconds ago.
     * @return int|null The flag id.
     */
    private function short_reply(int $groupid, string $message, int $ago): ?int {
        $forumgen = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        $discussion = $forumgen->create_discussion([
            'course' => $this->course->id,
            'forum' => $this->forum->id,
            'userid' => $this->teacher->id,
            'groupid' => $groupid,
        ]);
        $post = $forumgen->create_post([
            'discussion' => $discussion->id,
            'parent' => $discussion->firstpost,
            'userid' => $this->student->id,
            'message' => $message,
            'created' => time() - $ago,
        ]);
        return shortreplies::check_post((int) $post->id);
    }

    /**
     * The flag's row in the review queue as the given user sees it, or null when it is not listed.
     *
     * @param int $flagid
     * @param \stdClass $user
     * @return array|null [row, table]
     */
    private function queue_row(int $flagid, \stdClass $user): ?array {
        $this->setUser($user);
        $table = new report_table('t' . random_string(6), (int) $this->course->id, 0, 0, 0, true, report_table::SOURCE_ALL);
        $table->define_baseurl(new \moodle_url('/local/forumcare/report.php', ['courseid' => $this->course->id]));
        $table->setup();
        $table->query_db(100, false);
        return isset($table->rawdata[$flagid]) ? [$table->rawdata[$flagid], $table] : null;
    }

    /**
     * A group A tutor sees the flag with the replies in group A and "all participants" only, and the
     * count of those; a teacher who can see all groups sees all three.
     */
    public function test_tutor_sees_only_their_groups_replies(): void {
        $this->short_reply($this->groupa->id, 'Yes', 300);
        $this->short_reply($this->groupb->id, 'Fine', 200);
        $flagid = $this->short_reply(-1, 'Sure', 100);
        $this->assertNotNull($flagid);

        [$row, $table] = $this->queue_row($flagid, $this->tutor);
        $post = $table->col_post($row);
        $this->assertStringContainsString('>Yes<', $post);
        $this->assertStringContainsString('>Sure<', $post);
        $this->assertStringNotContainsString('Fine', $post);
        $this->assertStringContainsString('2 short replies', $table->col_reason($row));

        [$row, $table] = $this->queue_row($flagid, $this->teacher);
        $this->assertStringContainsString('Fine', $table->col_post($row));
        $this->assertStringContainsString('3 short replies', $table->col_reason($row));
    }

    /**
     * The tutor's "Hide posts" and "Remove posts" act on the replies in their groups only.
     */
    public function test_tutor_acts_on_their_groups_replies_only(): void {
        global $DB;
        $this->short_reply($this->groupa->id, 'Yes', 300);
        $this->short_reply($this->groupb->id, 'Fine', 200);
        $flagid = $this->short_reply($this->groupa->id, 'Sure', 100);
        $posts = shortreplies::get_flag_posts([$flagid])[$flagid];
        $inb = (int) $DB->get_field_sql(
            'SELECT p.id FROM {forum_posts} p JOIN {forum_discussions} d ON d.id = p.discussion
              WHERE p.userid = :userid AND d.groupid = :groupid',
            ['userid' => $this->student->id, 'groupid' => $this->groupb->id]
        );

        helper::apply_moderation($flagid, 'hide', (int) $this->tutor->id);
        foreach ($posts as $post) {
            $this->assertSame(
                $post->id != $inb,
                $DB->record_exists('local_forumcare_hidden', ['postid' => $post->id]),
                "post {$post->id}"
            );
        }

        helper::apply_moderation($flagid, 'remove', (int) $this->tutor->id);
        foreach ($posts as $post) {
            $this->assertSame($post->id != $inb, \local_forumcare\local\removal::is_removed($post->id), "post {$post->id}");
        }
        $this->assertTrue($DB->record_exists('forum_posts', ['id' => $inb, 'deleted' => 0]));
    }

    /**
     * A flag whose replies are all in another group is not listed for the tutor, who cannot act on it.
     */
    public function test_flag_in_another_group_is_not_the_tutors(): void {
        $this->short_reply($this->groupb->id, 'Yes', 300);
        $this->short_reply($this->groupb->id, 'Fine', 200);
        $flagid = $this->short_reply($this->groupb->id, 'Sure', 100);

        $this->assertNull($this->queue_row($flagid, $this->tutor));
        $flag = $GLOBALS['DB']->get_record('local_forumcare_report', ['id' => $flagid]);
        $this->assertFalse(helper::can_moderate_report_group($flag, (int) $this->tutor->id));
        $this->assertNotNull($this->queue_row($flagid, $this->teacher));
    }
}
