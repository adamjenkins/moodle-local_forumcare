# Forum care (local_forumcare)

A Moodle local plugin that lets students report problematic posts in `mod_forum` forums, with configurable auto-moderation (hide posts, suspend users) and a teacher review queue.

## Features

- **"Report this post" / "Post reported" link** injected at the start of every forum post's action menu, to the left of Permalink, Edit and Reply so it is not mistaken for Reply (mod_forum has no native hook for this, so it's added client-side via a `core/modal_save_cancel` modal that opens with a flag icon and a notice that this is a report, not a reply). The link is omitted entirely on a user's own posts, and replaced with an unlinked "Post reported" label on posts they've already reported.
- **Configurable report reasons**, either site-wide defaults or overridden per course (e.g. "Offensive language", "Overuse of AI").
- **AutoReport** — a reason can carry a list of telltale strings (one per line, e.g. a swear word, or "As an AI" for an "Overuse of AI" reason) and an AutoReport switch (off by default). A scheduled task (every 15 minutes) hands the forum posts written since its last run to ad hoc tasks in blocks of 500 posts, at most 20 blocks (10,000 posts) per run, so each post is scanned once and switching AutoReport on late in a term works through the existing posts gradually instead of all at once. A post whose subject or text contains a string (case-insensitive, also inside longer words) gets one report under that reason with "AutoReport" as the reporter and the matched strings as the comment; it counts towards the hide/suspend thresholds like any other report. Posts are scanned once the forum editing time has passed, so the final text is checked. A reason holds at most 200 strings. Each automatic report, its event and any threshold action are saved together or not at all.
- **Repeated short replies** — flags a student who keeps replying with only a word or two. A reply is short when it has fewer words than the word limit (default 3) **and** fewer Japanese, Chinese, Thai or similar unspaced-script characters than the character limit (default 6); HTML, quoted text (`<blockquote>` and lines starting with `>`) and attachments are not counted, and a reply of only emoji or punctuation has no words. When a student's short replies across the course's forums (those with forum care enabled) reach the count (default 3, never fewer than 2) within the time window (default 1 day, ending at the newest reply), one "Repeated short replies" flag appears in the review queue, showing the student, the number of short replies and the period they span, with a link to every reply. While it is pending, further short replies within the window of its newest reply join the same flag; once it is marked OK, only new short replies count towards the next one. A reply is judged on its current text: it is checked when it is created and when it is edited, and a reply edited into a longer answer, or deleted, leaves a pending flag (a flag left with fewer replies than the count is removed). Only replies count (not a discussion's first post), and people who review reports in the course are never flagged. Flags are shown in the review queue only (no notifications; students never see them) and never count towards those thresholds. A flag's actions work on all of its replies and on its student: **Mark as OK** (closes it, and shows again the replies it hid that no other open report holds hidden), **Hide posts** (the flag stays open), **Remove posts** (each reply as under Remove post below; the flag keeps listing them, marked "Removed by a moderator", and **Undo this judgment** puts them all back), and **Suspend user in this course** / **site-wide**. "Mark as frivolous" does not apply to a flag. Under separate groups a flag still counts the student's short replies across the whole course, but each moderator without "Access all groups" sees only the replies in discussions of their own groups (and those open to all participants), with the count of those; Hide posts, Remove posts and its undo act on those replies only, while Mark as OK and the suspensions apply to the flag and the student as a whole. A flag none of whose replies a moderator can see is not listed for them. The five settings are site-wide defaults; teachers override them for their course on the course's **Forum care settings** page (`local/forumcare:managecoursesettings`).
- **Per-forum opt-in** — reporting is disabled by default for every forum; a teacher/manager enables it (and may override the site-wide thresholds) from a "Forum care" section embedded directly in the forum's own *Edit settings* page.
- **Site-wide master switch** in Site administration, independent of the per-forum opt-in.
- **Configurable thresholds**:
  - Auto-hide a post once it receives N open reports.
  - Auto-suspend a user's enrolment in a course once N **different** users have open reports against their posts in that course (the threshold counts distinct reporters, so one person reporting many of a user's posts cannot trigger it alone).
  - Optional admin-only auto-suspend of a user's account site-wide once N **different** users have open reports against their posts across the whole site.
  - Auto-block a user from submitting further reports once N of their past reports have been marked frivolous by a moderator. A blocked user sees no difference in the UI — their report is silently recorded but excluded from every threshold count.
  - Any per-forum threshold can be set to `0` to disable that specific protection for that forum only.
- **Moderators cannot be suspended**: site admins, holders of `local/forumcare:suspendsitewide`, and anyone with `local/forumcare:reviewreports` or `moodle/course:update` in the course are never suspended, by the automatic thresholds or by the manual suspend actions. A site-wide suspension locks the whole account, so it also spares anyone who reviews reports or can edit **any** course, and anyone with a role at system or category level.
- Only posts the reporter can actually see (groups, private replies, deleted posts) can be reported.
- In the review queue a hidden post shows what it said (an excerpt, and the whole post behind "Show the whole post"), not the placeholder the forum shows.
- A hidden post stays hidden if its author edits it: the placeholder is put back and the edited text becomes the content "Mark as OK" restores.
- **Teacher review queue** (`/local/forumcare/report.php`), filterable by forum/reporter/reportee and by report type (all, AutoReport only, reports by people only, or repeated short replies only), and groupable by reporter or reportee ("Group by": one collapsible section per person with their report count and most recent report date, most reports first; short-reply flags are grouped under "Automatic: short replies" and AutoReport's reports under "Automatic: AutoReport"; each moderator's last choice is remembered as a user preference), showing pending reports and reports reviewed in the last 7 days by default (a "Show all reports" button lists the rest), with a "Reported" date/time column and the post title, forum name, and reporter/reportee names linking to the post, forum, and profile pages respectively. Reportable columns are independently sortable.
- **Colour-coded moderator actions**: Mark as OK (green), Suspend in course / Suspend site-wide / Remove post (red), Mark as frivolous / Hide post (yellow). Once a report is decided, the buttons are replaced by the decision ("Decision: Removed", "Decision: OK"...) and one grey **Undo this judgment** button, which puts the report back to pending (and, for a removal, restores the post). Undoing a suspension reopens the report but does not lift the suspension.
- **Show all reports by this reporter / about this person** — links under every reporter's and reportee's name in the queue, and at the top of each person's group, list every report by or about that person (all dates).
- **Remove post** ("Removed by a moderator") — one step up from hiding, after confirmation, for moderators who also hold `mod/forum:deleteanypost` in the forum. The post is taken out of the forum and kept in forum care's own table (`local_forumcare_removed`: the post row, its discussion row if it was the first post, ratings, tags, any hidden-post backup, and its files in this plugin's file areas). A post nobody has replied to is deleted with core's own forum functions (a discussion's first post takes the discussion with it). A post with replies stays in the thread as a placeholder reading "Removed by a moderator" so the replies keep their place: the row is marked deleted (core then offers no reply, rating, edit or export on it) and moved from its author to the guest user, and its subject, text, attachments, ratings and tags are cleared, as core clears a post erased at its author's request. The wording is never stored with the post: core shows its own language strings for a deleted post and forum care relabels them with its own "Removed by a moderator" string in each viewer's language. Only a removed first post's discussion keeps a title in the database (breadcrumbs, the app and search need one), taken from the language pack in the site's language and relabelled in the viewer's language on the discussion list. Either way it no longer counts as the student's post: post counts, rating grades (regraded) and activity completion (recalculated) leave it out. Every open report on the post is closed as "Removed"; the queue still shows the moderator what was removed and who wrote it. Other reports on the post can then only be closed again: hiding or suspending through them is refused. The capability is checked in the forum the post is in at the time, so a discussion moved to another forum follows that forum's permissions. **Undo this judgment** restores the post under its original id, with its author, times, text, attachments, ratings, tags and hidden state, reopens the reports the removal closed, and the post counts again. The stored copy is deleted with its forum or course, by a course reset that deletes forum posts, or when its author's data is erased.
- Hidden-post placeholders are styled as Bootstrap info notices, with distinct wording for automatic (threshold-triggered) vs manual (teacher-clicked "Hide post") hides.
- Full GDPR privacy provider (`core_privacy`).

## Requirements

- Moodle 5.0 (`2025041400`) or later. Tested against Moodle 5.0, 5.1, 5.2 and 5.3 (see `.github/workflows/ci.yml`).
- `mod_forum` (bundled with Moodle core).

## Installation

1. Copy (or git clone) this plugin into `local/forumcare` in your Moodle codebase.
2. Visit *Site administration → Notifications* to run the database install/upgrade.
3. Configure thresholds and the site-wide switch at *Site administration → Plugins → Local plugins → Forum care*.
4. Add at least one report reason at *Site administration → Plugins → Local plugins → Forum care → Report reasons* (or per-course, see below).
5. For each forum you want to enable reporting on: open the forum's *Edit settings* page and expand the **Forum care** section to enable it (and optionally override thresholds for that forum).

## Configuring report reasons per course

By default, every course offers the site-wide default reasons. A teacher or manager can override this for a single course from the **Forum care report reasons** link in that course's navigation: enable "Override the site-wide default report reasons for this course" and add the course's own list.

A reason that has reports filed under it cannot be deleted (doing so would drop those reports from the review queue); disable it instead to stop it being offered for new reports while keeping the existing reports reviewable.

## Capabilities

| Capability | Context | Default roles |
|---|---|---|
| `local/forumcare:report` | Module | Student, Teacher, Editing teacher, Manager |
| `local/forumcare:reviewreports` | Course | Teacher, Editing teacher, Manager |
| `local/forumcare:managereasons` | System | Manager |
| `local/forumcare:managecoursereasons` | Course | Editing teacher, Manager |
| `local/forumcare:suspendsitewide` | System | Manager |

## Privacy

This plugin stores personal data (who reported what, and why) and implements the full `core_privacy` API, including `core_userlist_provider`. Since report rows are shared between the reporter, the reportee, and the reviewer, deleting a user's data anonymises that user's own identifying fields on the row (and blanks a reporter's free-text comment) rather than deleting the row outright, since other users still need it as moderation history.

Hidden posts keep a backup of their original content (so it can be restored when unhidden). This backup is covered by the privacy API too: a subject-access export returns the author their original hidden content and the reports filed against their posts (reason, status and outcome, without the reporter's identity or comment), tells a moderator which posts they hid, erasure anonymises the moderator id and deletes the backups of the erased user's own posts, and the backup is removed when the forum or course is deleted. Uninstalling the plugin restores every still-hidden post's original content before its tables are dropped.

A removed post kept for undoing is its author's data: a subject-access export returns it to the author (subject, text, time, files) and tells the moderator which posts they removed; erasing the author deletes it (the post can then no longer be restored, and any placeholder stays anonymous), erasing the moderator anonymises their id, and it is deleted with its forum or course. Other people's data kept with it has fields and tables of its own: the ratings it had (`local_forumcare_rmrating`), the subscriptions to its discussion if it was a first post (`local_forumcare_rmsub`), the moderator who had hidden it, and a private reply's recipient. Each of them is found and exported for that user (a recipient also gets the post, as core exports private replies to them); erasing a rater or subscriber deletes their row, so undoing the removal does not bring it back, and erasing the moderator who hid it anonymises the id. Ratings and subscriptions of accounts deleted since are not put back either. Uninstalling the plugin restores removed posts to their forums first.

A repeated short replies flag is about one student's own replies: it is exported to that student (with the ids of the replies in it) and deleted, with its list of replies, when that student's data is erased. Each moderator's "Group by" choice is a user preference, exported with their data and removed on uninstall.

## Backup and restore

A forum's backup carries its forum care settings, and a course backup carries the course's repeated short replies settings. With user data (including the recycle bin's automatic backups), it also carries the original content of its hidden posts, so a restored hidden post stays hidden and its original is kept rather than lost. Reports are never backed up, because they identify the users involved, so a restored hidden post has no report in the review queue to mark OK; its original is returned to its author in a privacy export and written back into the post if the plugin is uninstalled.

## Known limitations

- A removed post's placeholder reads "Removed by a moderator" on the discussion page, and a discussion headed by one has that name on the discussion list (relabelled in the browser by `local_forumcare/removed_posts` with the language string, as mod_forum renders deleted posts with its own text); where no page JavaScript runs (the Moodle app, notification emails, RSS) core's "This forum post has been removed" shows instead, and the discussion's title in the site's language. Events already logged (for example the original "post created") still name the author. Removed posts are not included in course backups; a removed reply whose discussion has since been deleted cannot be restored.
- AutoReport scans each post once. Posts edited after their scan, posts in forums that turn on forum care later, and strings added to a reason later are not checked against posts already scanned.
- Short-reply detection looks back one time window from each new reply, so replies written shortly before the feature was installed can count towards a flag; older ones never do. Replies in forums without forum care enabled never count.
- A reviewed short-replies flag is left as it was reviewed when one of its replies is edited or deleted.
- Manually undoing a review (the "Undo review" action) resets the report back to `pending` but does **not** reverse any side effect already taken, e.g. an enrolment suspension — only the report's own status/outcome.

## Development

- Code style: Moodle coding standard (`local_codechecker` / `moodle-plugin-ci phpcs`).
- JavaScript: `amd/src/report.js` is ES6 source; after editing it, run `grunt amd` from the root of a **Moodle 5.2** (`MOODLE_502_STABLE`) checkout to regenerate `amd/build/report.min.js` and its sourcemap. Each branch's toolchain minifies differently, and CI's stale-build check runs on 5.2 only.
- Tests: `tests/` contains PHPUnit coverage for threshold enforcement, report submission and visibility checks, moderation actions, course reason overrides, edits to hidden posts, the upgrade repair of hidden posts, backup/restore, uninstall, the privacy provider, short-reply word counting and flag windows, and review-queue grouping; and Behat coverage (`tests/behat/`) of the report link, its position, the report dialog and own-post handling, short-reply flags and their settings, and grouping.
- CI: see `.github/workflows/ci.yml`, which runs the full `moodle-plugin-ci` suite (phplint, phpcs, phpdoc, validate, savepoints, mustache, grunt, phpunit, behat) against Moodle 5.0, 5.1, 5.2 and 5.3 (`MOODLE_503_STABLE`), on PostgreSQL and MariaDB.

## License

GPL v3 or later. See <http://www.gnu.org/copyleft/gpl.html>.
