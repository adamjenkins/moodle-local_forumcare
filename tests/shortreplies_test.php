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

/**
 * Tests for repeated short replies detection.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_forumcare\local\shortreplies
 */
final class shortreplies_test extends \advanced_testcase {
    /** @var \stdClass */
    private $course;

    /** @var \stdClass */
    private $forum;

    /** @var \stdClass */
    private $student;

    /** @var \stdClass */
    private $discussion;

    /** @var int A fixed "now" for the window tests. */
    private $now;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->now = time();
        $this->course = $this->getDataGenerator()->create_course(['summary' => '']);
        $this->forum = $this->getDataGenerator()->create_module('forum', ['course' => $this->course->id]);
        helper::set_forum_enabled((int) $this->forum->id, true);
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->discussion = $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $this->course->id,
            'forum' => $this->forum->id,
            'userid' => $teacher->id,
            'message' => 'What did you think of this week\'s reading?',
        ]);
    }

    /**
     * Write a reply (no event fires: the generator writes the row directly).
     *
     * @param string $message
     * @param int $ago Seconds before $this->now.
     * @param \stdClass|null $user Default the student.
     * @param \stdClass|null $discussion Default the discussion made in setUp().
     * @return \stdClass The post.
     */
    private function reply(string $message, int $ago = 0, ?\stdClass $user = null, ?\stdClass $discussion = null): \stdClass {
        $discussion = $discussion ?? $this->discussion;
        return $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_post([
            'discussion' => $discussion->id,
            'parent' => $discussion->firstpost,
            'userid' => ($user ?? $this->student)->id,
            'message' => $message,
            'created' => $this->now - $ago,
        ]);
    }

    /**
     * Write a reply and run the check on it, as the post_created observer does.
     *
     * @param string $message
     * @param int $ago
     * @param \stdClass|null $user
     * @param \stdClass|null $discussion
     * @return int|null The flag id the reply is in.
     */
    private function reply_and_check(string $message, int $ago = 0, ?\stdClass $user = null, ?\stdClass $discussion = null): ?int {
        return shortreplies::check_post((int) $this->reply($message, $ago, $user, $discussion)->id);
    }

    /**
     * A new forum in the course, with forum care on or off, and a discussion in it.
     *
     * @param bool $forumcare
     * @param \stdClass|null $course Default the course made in setUp().
     * @return \stdClass The discussion (with forum).
     */
    private function other_forum_discussion(bool $forumcare = true, ?\stdClass $course = null): \stdClass {
        $course = $course ?? $this->course;
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
        helper::set_forum_enabled((int) $forum->id, $forumcare);
        return $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $course->id,
            'forum' => $forum->id,
            'userid' => get_admin()->id,
        ]);
    }

    /**
     * Change a reply's text, as an edit does, and run the check the post_updated observer runs.
     *
     * @param int $postid
     * @param string $message
     * @return int|null
     */
    private function edit_and_check(int $postid, string $message): ?int {
        global $DB;
        $DB->set_field('forum_posts', 'message', $message, ['id' => $postid]);
        return shortreplies::check_post($postid);
    }

    /**
     * The short-replies flags in the course.
     *
     * @return \stdClass[]
     */
    private function flags(): array {
        global $DB;
        return array_values($DB->get_records('local_forumcare_report', ['type' => shortreplies::TYPE], 'id'));
    }

    /**
     * Number of posts listed on a flag.
     *
     * @param int $flagid
     * @return int
     */
    private function flag_post_count(int $flagid): int {
        global $DB;
        return $DB->count_records('local_forumcare_flagpost', ['reportid' => $flagid]);
    }

    /**
     * Provider for test_measure.
     *
     * @return array
     */
    public static function measure_provider(): array {
        return [
            'English, two words' => ['I agree', 2, 0],
            'English, three words' => ['I agree completely', 3, 0],
            'apostrophes and hyphens stay one word' => ["Don't over-think", 2, 0],
            'HTML tags separate words' => ['<p>Yes</p><p>indeed</p>', 2, 0],
            'HTML entities, a no-break space separates words' => ['<p>Good&nbsp;point&amp;thanks</p>', 2, 0],
            'quoted text is left out' => [
                '<blockquote><p>A long quoted paragraph from someone else</p></blockquote><p>Agreed</p>',
                1,
                0,
            ],
            'nested quotes are left out' => [
                '<blockquote>Outer <blockquote>inner quote here</blockquote> more outer</blockquote>Same',
                1,
                0,
            ],
            'plain-text quoted lines are left out' => [">You said this and that\nTrue", 1, 0],
            'emoji only' => ['👍👍 🎉', 0, 0],
            'punctuation only' => ['!!! ... ?', 0, 0],
            'emoji after a word' => ['Nice 👍', 1, 0],
            'empty' => ['<p></p>', 0, 0],
            'Japanese, short' => ['ありがとう', 0, 5],
            'Japanese with punctuation' => ['はい。', 0, 2],
            'Japanese, long' => ['とても勉強になりました。ありがとうございます。', 0, 21],
            'Japanese punctuation only' => ['。。、、。。。', 0, 0],
            'Katakana long vowel mark' => ['コーヒー', 0, 4],
            'Chinese' => ['我同意', 0, 3],
            'Thai, combining vowel marks are not letters' => ['ขอบคุณ', 0, 5],
            'Korean is spaced, counted as words' => ['정말 좋아요', 2, 0],
            'mixed English and Japanese' => ['OK ありがとうございます', 1, 10],
        ];
    }

    /**
     * Word and character counts of replies in several languages and formats.
     *
     * @dataProvider measure_provider
     * @param string $message
     * @param int $words
     * @param int $chars
     */
    public function test_measure(string $message, int $words, int $chars): void {
        $this->assertSame(['words' => $words, 'chars' => $chars], shortreplies::measure($message));
    }

    /**
     * A reply is short only when it is below both thresholds.
     */
    public function test_is_short(): void {
        $this->assertTrue(shortreplies::is_short('I agree', 3, 6));
        $this->assertFalse(shortreplies::is_short('I agree completely', 3, 6));
        $this->assertTrue(shortreplies::is_short('👍', 3, 6));
        $this->assertTrue(shortreplies::is_short('ありがとう', 3, 6));
        $this->assertFalse(shortreplies::is_short('ありがとうござい', 3, 6));
        $this->assertFalse(shortreplies::is_short('OK ありがとうございます', 3, 6));
    }

    /**
     * Exactly the threshold number of short replies in the window raises one flag on all of them.
     */
    public function test_flag_at_threshold(): void {
        $this->assertNull($this->reply_and_check('Yes', 3600));
        $this->assertNull($this->reply_and_check('Me too', 1800));
        $flagid = $this->reply_and_check('👍');
        $this->assertNotNull($flagid);

        $flags = $this->flags();
        $this->assertCount(1, $flags);
        $flag = $flags[0];
        $this->assertSame($flagid, (int) $flag->id);
        $this->assertSame('pending', $flag->status);
        $this->assertEquals(shortreplies::REPORTER_ID, $flag->reporterid);
        $this->assertEquals(0, $flag->reasonid);
        $this->assertEquals($this->forum->id, $flag->forumid);
        $this->assertSame(3, $this->flag_post_count($flagid));
        // Anchored on the oldest of the short replies.
        $posts = shortreplies::get_flag_posts([$flagid])[$flagid];
        $this->assertEquals($posts[0]->id, $flag->postid);
    }

    /**
     * One short reply fewer than the threshold raises nothing.
     */
    public function test_no_flag_below_threshold(): void {
        $this->assertNull($this->reply_and_check('Yes', 600));
        $this->assertNull($this->reply_and_check('Agreed'));
        $this->assertCount(0, $this->flags());
    }

    /**
     * Long replies, and the discussion's first post, do not count.
     */
    public function test_long_replies_do_not_count(): void {
        $this->reply_and_check('Yes', 600);
        $this->reply_and_check('I think the second chapter makes a better argument than the first.', 300);
        $this->reply_and_check('OK');
        $this->assertCount(0, $this->flags());
    }

    /**
     * A reply exactly one window before the newest one is inside the window; one second earlier is outside.
     */
    public function test_window_edge(): void {
        // Outside: one second older than the window.
        $this->reply_and_check('Yes', DAYSECS + 1);
        $this->reply_and_check('OK', 60);
        $this->assertNull($this->reply_and_check('Sure'));
        $this->assertCount(0, $this->flags());

        // Exactly at the window's start: counts.
        $this->reply_and_check('Fine', DAYSECS);
        $this->assertCount(0, $this->flags(), 'Checking an older reply looks back from that reply only');
        $this->assertNotNull($this->reply_and_check('Cool'));
        $flags = $this->flags();
        $this->assertCount(1, $flags);
        // OK, Sure, Fine and Cool: the reply from DAYSECS + 1 ago is not in it.
        $this->assertSame(4, $this->flag_post_count((int) $flags[0]->id));
    }

    /**
     * Replies spread over more than the window, but never the threshold within one window, raise nothing.
     */
    public function test_replies_spanning_the_window(): void {
        $this->reply_and_check('Yes', 2 * DAYSECS);
        $this->reply_and_check('OK', DAYSECS + 10);
        $this->reply_and_check('Sure', 10);
        $this->assertCount(0, $this->flags());
    }

    /**
     * Further short replies while the flag is pending join it; no second flag is raised.
     */
    public function test_no_duplicate_flag(): void {
        $this->reply_and_check('Yes', 300);
        $this->reply_and_check('OK', 200);
        $flagid = $this->reply_and_check('Sure', 100);
        $this->assertSame($flagid, $this->reply_and_check('Fine'));
        $this->assertCount(1, $this->flags());
        $this->assertSame(4, $this->flag_post_count($flagid));

        // Checking a post again (an edit) does not list it twice.
        $this->assertSame($flagid, shortreplies::check_post((int) shortreplies::get_flag_posts([$flagid])[$flagid][0]->id));
        $this->assertSame(4, $this->flag_post_count($flagid));
    }

    /**
     * After a flag is marked OK, the next ones need a fresh set of short replies.
     */
    public function test_after_review_counts_afresh(): void {
        $admin = get_admin();
        $this->reply_and_check('Yes', 300);
        $this->reply_and_check('OK', 200);
        $flagid = $this->reply_and_check('Sure', 100);
        helper::apply_moderation($flagid, 'ok', (int) $admin->id);

        $this->assertNull($this->reply_and_check('Fine', 50));
        $this->assertNull($this->reply_and_check('Cool', 20));
        $this->assertCount(1, $this->flags());
        $second = $this->reply_and_check('Nice');
        $this->assertNotNull($second);
        $this->assertNotSame($flagid, $second);
        $this->assertSame(3, $this->flag_post_count($second));
    }

    /**
     * Each student counts separately.
     */
    public function test_counts_per_student(): void {
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->reply_and_check('Yes', 200);
        $this->reply_and_check('OK', 100, $other);
        $this->reply_and_check('Sure', 50);
        $this->reply_and_check('Fine', 10, $other);
        $this->assertCount(0, $this->flags());
    }

    /**
     * Short replies count across the course's forums, so spreading them over forums does not avoid a flag.
     * A forum with forum care off and another course's forums do not count.
     */
    public function test_counts_across_the_course_forums(): void {
        global $DB;
        $second = $this->other_forum_discussion();
        $off = $this->other_forum_discussion(false);
        $othercourse = $this->getDataGenerator()->create_course(['summary' => '']);
        $this->getDataGenerator()->enrol_user($this->student->id, $othercourse->id, 'student');
        $elsewhere = $this->other_forum_discussion(true, $othercourse);

        $this->assertNull($this->reply_and_check('Yes', 500));
        $this->assertNull($this->reply_and_check('OK', 400, null, $off));
        $this->assertNull($this->reply_and_check('Sure', 300, null, $elsewhere));
        $this->assertNull($this->reply_and_check('Fine', 200, null, $second));
        $this->assertCount(0, $this->flags());

        $flagid = $this->reply_and_check('Cool', 100, null, $second);
        $this->assertNotNull($flagid);
        $posts = shortreplies::get_flag_posts([$flagid])[$flagid];
        $this->assertSame(['Yes', 'Fine', 'Cool'], array_map(fn($post) => $post->message, $posts));
        // The flag sits in the forum of its oldest reply.
        $flag = $DB->get_record('local_forumcare_report', ['id' => $flagid]);
        $this->assertEquals($this->forum->id, $flag->forumid);
        $this->assertEquals($this->course->id, $flag->courseid);

        // A further short reply in either forum joins the same pending flag.
        $this->assertSame($flagid, $this->reply_and_check('Nice', 50));
        $this->assertSame($flagid, $this->reply_and_check('Great', 10, null, $second));
        $this->assertCount(1, $this->flags());
        $this->assertSame(5, $this->flag_post_count($flagid));
    }

    /**
     * One short reply never raises a flag, even with the count set to 1 (or 0).
     */
    public function test_single_short_reply_never_flags(): void {
        set_config('shortreply_count', 1, 'local_forumcare');
        $this->assertNull($this->reply_and_check('Yes'));
        set_config('shortreply_count', 0, 'local_forumcare');
        $this->assertNull($this->reply_and_check('OK', 3 * DAYSECS));
        $this->assertCount(0, $this->flags());
        $this->assertSame(2, shortreplies::get_settings((int) $this->course->id)->count);
    }

    /**
     * A reply is judged on its current text: edited to a short one it joins, edited to a long one it leaves.
     */
    public function test_edited_reply_judged_on_current_text(): void {
        global $DB;
        $this->reply_and_check('Yes', 300);
        $this->reply_and_check('OK', 200);
        $long = $this->reply('I think the second chapter makes a better argument than the first.', 100);
        $this->assertNull(shortreplies::check_post((int) $long->id));
        $this->assertCount(0, $this->flags());

        // Edited down to one word: it now completes the flag.
        $flagid = $this->edit_and_check((int) $long->id, 'Agreed');
        $this->assertNotNull($flagid);
        $this->assertSame(3, $this->flag_post_count($flagid));

        // A fourth short reply joins; then the oldest is edited into a real answer.
        $this->reply_and_check('Same', 50);
        $oldest = shortreplies::get_flag_posts([$flagid])[$flagid][0];
        $this->assertNull($this->edit_and_check((int) $oldest->id, 'Because the author compares both cases in detail.'));
        $this->assertSame(3, $this->flag_post_count($flagid));
        // The flag moves to its oldest remaining reply.
        $remaining = shortreplies::get_flag_posts([$flagid])[$flagid];
        $this->assertEquals($remaining[0]->id, $DB->get_field('local_forumcare_report', 'postid', ['id' => $flagid]));

        // Below the count, the pending flag goes.
        $this->assertNull($this->edit_and_check((int) $remaining[0]->id, 'Yes, and the evidence in chapter two backs it up.'));
        $this->assertCount(0, $this->flags());
        $this->assertSame(0, $DB->count_records('local_forumcare_flagpost'));
    }

    /**
     * A reviewed flag is left as the teacher saw it when one of its replies is edited.
     */
    public function test_edit_leaves_reviewed_flag_alone(): void {
        $this->reply_and_check('Yes', 300);
        $this->reply_and_check('OK', 200);
        $flagid = $this->reply_and_check('Sure', 100);
        helper::apply_moderation($flagid, 'ok', (int) get_admin()->id);
        $first = shortreplies::get_flag_posts([$flagid])[$flagid][0];
        $this->edit_and_check((int) $first->id, 'A much longer and more thoughtful reply than before.');
        $this->assertSame(3, $this->flag_post_count($flagid));
    }

    /**
     * A deleted reply leaves its pending flag (the post_deleted observer).
     */
    public function test_deleted_reply_leaves_flag(): void {
        global $DB;
        $this->reply_and_check('Yes', 300);
        $this->reply_and_check('OK', 200);
        $flagid = $this->reply_and_check('Sure', 100);
        $last = shortreplies::get_flag_posts([$flagid])[$flagid][2];
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        $DB->delete_records('forum_posts', ['id' => $last->id]);
        \mod_forum\event\post_deleted::create([
            'context' => \context_module::instance($cm->id),
            'objectid' => $last->id,
            'other' => [
                'discussionid' => $this->discussion->id,
                'forumid' => $this->forum->id,
                'forumtype' => 'general',
            ],
        ])->trigger();
        $this->assertCount(0, $this->flags());
        $this->assertSame(0, $DB->count_records('local_forumcare_flagpost'));
    }

    /**
     * No flags where forum care is off, where detection is off, or for moderators.
     */
    public function test_not_flagged_when_off_or_moderator(): void {
        helper::set_forum_enabled((int) $this->forum->id, false);
        foreach (['Yes', 'OK', 'Sure'] as $i => $text) {
            $this->reply_and_check($text, 100 - $i);
        }
        $this->assertCount(0, $this->flags());

        helper::set_forum_enabled((int) $this->forum->id, true);
        set_config('shortreply_enabled', 0, 'local_forumcare');
        $this->reply_and_check('Fine');
        $this->assertCount(0, $this->flags());

        // Off for this course only.
        set_config('shortreply_enabled', 1, 'local_forumcare');
        helper::set_course_shortreply_settings((int) $this->course->id, ['shortreply_enabled' => 0]);
        $this->reply_and_check('Cool');
        $this->assertCount(0, $this->flags());
        helper::set_course_shortreply_settings((int) $this->course->id, ['shortreply_enabled' => 1]);

        // Teachers (non-editing ones included) are never counted.
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        foreach (['Yes', 'OK', 'Sure'] as $i => $text) {
            $this->reply_and_check($text, 50 - $i, $teacher);
        }
        $this->assertCount(0, $this->flags());
    }

    /**
     * Site-wide thresholds apply, and a course's override wins over them in that course only.
     */
    public function test_thresholds_and_course_override(): void {
        set_config('shortreply_count', 2, 'local_forumcare');
        $this->reply_and_check('Yes', 100);
        $this->assertNotNull($this->reply_and_check('OK'));

        $course2 = $this->getDataGenerator()->create_course(['summary' => '']);
        $this->getDataGenerator()->enrol_user($this->student->id, $course2->id, 'student');
        // Override: five words is still short, and four replies are needed.
        helper::set_course_shortreply_settings((int) $course2->id, ['shortreply_words' => 6, 'shortreply_count' => 4]);
        $discussion = $this->other_forum_discussion(true, $course2);
        $this->reply_and_check('I like it a lot', 300, null, $discussion);
        $this->reply_and_check('This is very good', 200, null, $discussion);
        $this->assertNull($this->reply_and_check('Same as you said', 100, null, $discussion));
        $this->assertNotNull($this->reply_and_check('I agree with that', 0, null, $discussion));
        $this->assertCount(2, $this->flags());

        // The first course still uses the site default.
        $this->assertSame(3, shortreplies::get_settings((int) $this->course->id)->words);
        $this->assertSame(6, shortreplies::get_settings((int) $course2->id)->words);
    }

    /**
     * Editing teachers and managers may change a course's settings; non-editing teachers and students may not.
     */
    public function test_course_settings_capability(): void {
        $context = \context_course::instance($this->course->id);
        $gen = $this->getDataGenerator();
        $cases = ['editingteacher' => true, 'manager' => true, 'teacher' => false, 'student' => false];
        foreach ($cases as $role => $expected) {
            $user = $gen->create_and_enrol($this->course, $role);
            $this->assertSame(
                $expected,
                has_capability('local/forumcare:managecoursesettings', $context, $user),
                $role
            );
        }
    }

    /**
     * A course value equal to the site default is stored as NULL and follows the default.
     */
    public function test_course_override_equal_to_default_follows_default(): void {
        global $DB;
        helper::set_course_shortreply_settings((int) $this->course->id, ['shortreply_count' => 3, 'shortreply_words' => 5]);
        $row = $DB->get_record('local_forumcare_course', ['courseid' => $this->course->id]);
        $this->assertNull($row->shortreply_count);
        $this->assertEquals(5, $row->shortreply_words);
        $this->assertEquals(0, $row->override_reasons);
        set_config('shortreply_count', 4, 'local_forumcare');
        $this->assertSame(4, helper::get_course_shortreply_setting((int) $this->course->id, 'shortreply_count'));
        $this->assertSame(5, helper::get_course_shortreply_setting((int) $this->course->id, 'shortreply_words'));

        // Saving the reasons switch keeps the short-reply overrides.
        helper::set_course_override_reasons((int) $this->course->id, true);
        $this->assertSame(5, helper::get_course_shortreply_setting((int) $this->course->id, 'shortreply_words'));
    }

    /**
     * The post_created observer runs the check.
     */
    public function test_post_created_event_runs_check(): void {
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        foreach (['Yes', 'OK', 'Sure'] as $i => $text) {
            $post = $this->reply($text, 10 - $i);
            \mod_forum\event\post_created::create([
                'context' => \context_module::instance($cm->id),
                'objectid' => $post->id,
                'other' => [
                    'discussionid' => $this->discussion->id,
                    'forumid' => $this->forum->id,
                    'forumtype' => 'general',
                ],
            ])->trigger();
        }
        $this->assertCount(1, $this->flags());
    }

    /**
     * Flags never count as reports: no auto-hide, no suspension, and AutoReport still scans the post.
     */
    public function test_flags_are_not_reports(): void {
        global $DB;
        set_config('threshold_hide', 1, 'local_forumcare');
        set_config('threshold_suspend', 1, 'local_forumcare');
        $this->reply_and_check('Yes', 300);
        $this->reply_and_check('OK', 200);
        $flagid = $this->reply_and_check('Sure', 100);
        $flag = $this->flags()[0];

        $this->assertSame(0, helper::count_open_reports_for_post((int) $flag->postid));
        $this->assertSame(0, helper::count_open_reports_against_user_in_course((int) $this->student->id, (int) $this->course->id));
        $this->assertSame(0, helper::count_open_reports_against_user_sitewide((int) $this->student->id));

        // The flag's first post contains an AutoReport string: it is still reported.
        $DB->set_field('forum_posts', 'message', 'spam', ['id' => $flag->postid]);
        $this->getDataGenerator()->get_plugin_generator('local_forumcare')->create_reason([
            'name' => 'Spam',
            'autoreport' => 1,
            'autoreportstrings' => 'spam',
        ]);
        $this->assertSame(1, \local_forumcare\local\autoreport::scan_range((int) $flag->postid - 1, (int) $flag->postid));
        $this->assertTrue($DB->record_exists('local_forumcare_report', ['postid' => $flag->postid, 'type' => 'post']));
        $this->assertNotNull($flagid);
    }

    /**
     * A flag with three short replies and an ordinary report on its first post.
     *
     * @return array [flag id, ordinary report id, the flag's post ids]
     */
    private function flag_and_report(): array {
        global $DB;
        $this->reply_and_check('Yes', 300);
        $this->reply_and_check('OK', 200);
        $flagid = $this->reply_and_check('Sure', 100);
        $flag = $DB->get_record('local_forumcare_report', ['id' => $flagid]);
        $reason = $this->getDataGenerator()->get_plugin_generator('local_forumcare')->create_reason(['name' => 'Rude']);
        $reporter = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $reportid = $DB->insert_record('local_forumcare_report', (object) [
            'postid' => $flag->postid, 'discussionid' => $flag->discussionid, 'forumid' => $flag->forumid,
            'courseid' => $flag->courseid, 'reporterid' => $reporter->id, 'reasonid' => $reason->id,
            'status' => 'pending', 'timecreated' => time(),
        ]);
        $postids = array_map(fn($post) => $post->id, shortreplies::get_flag_posts([$flagid])[$flagid]);
        return [$flagid, $reportid, $postids];
    }

    /**
     * "Mark as OK" closes only the flag; "Undo this judgment" reopens it; "frivolous" is not for flags.
     */
    public function test_flag_moderation(): void {
        global $DB;
        $admin = get_admin();
        [$flagid, $reportid] = $this->flag_and_report();

        try {
            helper::apply_moderation($flagid, 'frivolous', (int) $admin->id);
            $this->fail('frivolous was accepted on a flag');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorinvalidflagaction', $e->errorcode);
        }

        helper::apply_moderation($flagid, 'ok', (int) $admin->id);
        $this->assertSame('reviewed', $DB->get_field('local_forumcare_report', 'status', ['id' => $flagid]));
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $reportid]));

        helper::apply_moderation($flagid, 'undo', (int) $admin->id);
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $flagid]));

        // Marking the ordinary report OK leaves the flag alone.
        helper::apply_moderation($reportid, 'ok', (int) $admin->id);
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $flagid]));
    }

    /**
     * "Hide posts" hides every post on the flag and leaves it open; "Mark as OK" shows them again,
     * except one another open report still holds hidden.
     */
    public function test_flag_hide_posts(): void {
        global $DB;
        $admin = get_admin();
        [$flagid, $reportid, $postids] = $this->flag_and_report();

        helper::apply_moderation($flagid, 'hide', (int) $admin->id);
        foreach ($postids as $postid) {
            $this->assertTrue($DB->record_exists('local_forumcare_hidden', ['postid' => $postid]));
        }
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $flagid]));
        // The reviewer still reads what the posts said.
        $posts = shortreplies::get_flag_posts([$flagid])[$flagid];
        $this->assertSame(['Yes', 'OK', 'Sure'], array_map(fn($post) => $post->message, $posts));
        $this->assertTrue($posts[0]->hidden);

        helper::apply_moderation($flagid, 'ok', (int) $admin->id);
        $anchor = $DB->get_field('local_forumcare_report', 'postid', ['id' => $reportid]);
        foreach ($postids as $postid) {
            $this->assertSame(
                $postid == $anchor,
                $DB->record_exists('local_forumcare_hidden', ['postid' => $postid]),
                "post $postid"
            );
        }
    }

    /**
     * "Remove posts" removes every post on the flag and closes it, keeping the posts listed;
     * undoing puts them all back and reopens the flag.
     */
    public function test_flag_remove_posts_and_undo(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $admin = get_admin();
        [$flagid, $reportid, $postids] = $this->flag_and_report();
        $this->assertEquals(3, forum_count_user_posts($this->forum->id, $this->student->id)->postcount);

        helper::apply_moderation($flagid, 'remove', (int) $admin->id);
        $this->assertSame('removed', $DB->get_field('local_forumcare_report', 'outcome', ['id' => $flagid]));
        foreach ($postids as $postid) {
            $this->assertTrue(\local_forumcare\local\removal::is_removed($postid));
            $this->assertFalse($DB->record_exists('forum_posts', ['id' => $postid]));
        }
        $this->assertEquals(0, forum_count_user_posts($this->forum->id, $this->student->id)->postcount);
        // The ordinary report on one of them is closed with it.
        $this->assertSame('removed', $DB->get_field('local_forumcare_report', 'outcome', ['id' => $reportid]));
        // The flag still lists its posts, from forum care's copies, and survives an orphan sweep.
        shortreplies::sweep_orphans();
        $posts = shortreplies::get_flag_posts([$flagid])[$flagid];
        $this->assertSame(['Yes', 'OK', 'Sure'], array_map(fn($post) => $post->message, $posts));
        $this->assertTrue($posts[0]->removed);
        $this->assertEquals($this->student->id, $posts[0]->userid);

        // Other actions wait for the undo.
        try {
            helper::apply_moderation($flagid, 'ok', (int) $admin->id);
            $this->fail('A flag whose posts were removed was marked OK');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorpostremoved', $e->errorcode);
        }

        helper::apply_moderation($flagid, 'undo', (int) $admin->id);
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $flagid]));
        foreach ($postids as $postid) {
            $this->assertFalse(\local_forumcare\local\removal::is_removed($postid));
            $this->assertEquals($this->student->id, $DB->get_field('forum_posts', 'userid', ['id' => $postid]));
        }
        $this->assertEquals(3, forum_count_user_posts($this->forum->id, $this->student->id)->postcount);
        $this->assertSame(3, $this->flag_post_count($flagid));
        $this->assertSame('pending', $DB->get_field('local_forumcare_report', 'status', ['id' => $reportid]));
    }

    /**
     * "Suspend" on a flag suspends its student and closes it; staff are not offered it.
     */
    public function test_flag_suspend(): void {
        global $DB;
        $admin = get_admin();
        [$flagid] = $this->flag_and_report();

        helper::apply_moderation($flagid, 'suspend_course', (int) $admin->id);
        $this->assertSame('suspendedcourse', $DB->get_field('local_forumcare_report', 'outcome', ['id' => $flagid]));
        $this->assertTrue($DB->record_exists_sql(
            "SELECT 1 FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid = :userid AND e.courseid = :courseid AND ue.status = :suspended",
            ['userid' => $this->student->id, 'courseid' => $this->course->id, 'suspended' => ENROL_USER_SUSPENDED]
        ));
    }

    /**
     * The flag's row offers the full set of actions, and its posts show when they are hidden or removed.
     */
    public function test_flag_buttons_and_badges(): void {
        $admin = get_admin();
        [$flagid, , $postids] = $this->flag_and_report();
        $this->setAdminUser();
        $row = function () use ($flagid) {
            $table = new \local_forumcare\output\report_table(
                't' . random_string(6),
                (int) $this->course->id,
                0,
                0,
                0,
                true,
                \local_forumcare\output\report_table::SOURCE_ALL
            );
            $table->define_baseurl(new \moodle_url('/local/forumcare/report.php', ['courseid' => $this->course->id]));
            $table->setup();
            $table->query_db(100, false);
            return [$table->rawdata[$flagid], $table];
        };

        [$r, $table] = $row();
        $actions = $table->col_actions($r);
        foreach (['ok', 'hide', 'remove', 'suspend_course', 'suspend_site'] as $action) {
            $this->assertStringContainsString("moderate=$action", $actions);
        }
        $this->assertStringContainsString('Remove posts', $actions);
        $this->assertStringContainsString('Hide posts', $actions);
        $this->assertStringNotContainsString('moderate=frivolous', $actions);

        helper::apply_moderation($flagid, 'hide', (int) $admin->id);
        [$r, $table] = $row();
        $this->assertSame(3, substr_count($table->col_post($r), get_string('posthiddenbadge', 'local_forumcare')));
        $this->assertStringContainsString('>Yes<', $table->col_post($r));
        $this->assertStringNotContainsString('moderate=hide', $table->col_actions($r));

        helper::apply_moderation($flagid, 'remove', (int) $admin->id);
        [$r, $table] = $row();
        $post = $table->col_post($r);
        $this->assertSame(3, substr_count($post, get_string('postremovedsubject', 'local_forumcare')));
        $this->assertStringNotContainsString('discuss.php', $post);
        $actions = $table->col_actions($r);
        $this->assertStringContainsString('Decision: Removed', $actions);
        $this->assertStringContainsString('moderate=undo', $actions);
    }

    /**
     * Deleting the forum removes its flags and their post lists.
     */
    public function test_forum_deletion_removes_flags(): void {
        global $DB;
        $this->reply_and_check('Yes', 300);
        $this->reply_and_check('OK', 200);
        $this->reply_and_check('Sure', 100);
        $this->assertSame(3, $DB->count_records('local_forumcare_flagpost'));
        $cm = get_coursemodule_from_instance('forum', $this->forum->id);
        // The course_delete_module() function is deprecated from 5.2; cmactions::delete() does not exist before it.
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            \core_courseformat\formatactions::cm($cm->course)->delete($cm->id);
        } else {
            course_delete_module($cm->id);
        }
        $this->assertSame(0, $DB->count_records('local_forumcare_report', ['type' => shortreplies::TYPE]));
        $this->assertSame(0, $DB->count_records('local_forumcare_flagpost'));
    }
}
