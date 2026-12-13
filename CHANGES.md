# Changes

## Unreleased

- **Decisions without a reload.** A decision in the review queue (Mark as
  OK, Hide, Remove, Suspend, Undo this judgment...) is applied in place: the
  list updates and every group you had open stays open, so working through
  one person's reports no longer closes their section after each decision.
  Without JavaScript the buttons work as before.

## v1.3.0

Repeated short replies detection, grouping in the review queue, an undoable
"Remove post" action, and "Undo this judgment".

- **Repeated short replies.** Forum care now flags a student who keeps
  replying with only a word or two. By default, 3 replies of fewer than
  3 words within 1 day raise a "Repeated short replies" flag in the review
  queue, showing the student, how many short replies there were, the period
  they span, and a link to each one. Short replies are counted across all the
  forums of the course that have forum care enabled, so spreading them over
  several forums does not avoid a flag. Quoted text and attachments are not
  counted, and replies of only emoji or punctuation are short. Japanese,
  Chinese, Thai and other languages written without spaces are measured in
  characters instead (fewer than 6 by default). Further short replies within
  the window are added to the same flag while it is pending, so a student is
  not flagged twice for the same period, and a single short reply never
  raises a flag. A reply is judged on its current text: edited into a longer
  answer, or deleted, it leaves a pending flag (which goes if too few replies
  remain). Only replies count (not a discussion's first post), and teachers
  and others who review reports are never flagged. Flags appear in the review
  queue only: nobody is notified and students never see them. A flag has the
  same actions as a report, applied to all of its replies and to its
  student: Mark as OK, Hide posts, Remove posts, and Suspend in this course
  or site-wide ("Mark as frivolous" does not apply). Flags never count
  towards the automatic hide and suspend thresholds.
- **Settings.** The five settings (on/off, word limit, character limit,
  number of replies, time window) are site-wide defaults in Site
  administration. Teachers can override them for their course on the new
  "Forum care settings" page in the course's navigation (new capability
  `local/forumcare:managecoursesettings`, given to editing teachers and
  managers). Course backups carry the course's values.
- **Group the review queue.** A new "Group by" control shows the reports
  grouped by reporter or by reportee: one collapsible section per person
  with their report count and most recent report, most reports first. The
  forum, reporter, reportee, report type and "Show all" filters still apply.
  Short-reply flags are grouped under "Automatic: short replies" and
  AutoReport's reports under "Automatic: AutoReport". Each moderator's last
  choice is remembered.
- **Hidden posts can be reviewed.** The review queue shows what a post
  hidden pending review said, with the whole post behind "Show the whole
  post", instead of the placeholder the forum shows. A flag's replies are
  marked "Hidden pending review" or "Removed by a moderator" and still show
  their text.
- **Remove post ("Removed by a moderator").** A new moderator action,
  one step up from hiding, takes a reported post out of the forum after
  confirmation (it also needs `mod/forum:deleteanypost`). A post nobody
  has replied to disappears completely; a post with replies is replaced by
  a "Removed by a moderator" placeholder so the replies still make sense.
  Either way it no longer counts as the student's post: post counts, rating
  grades and activity completion leave it out. Forum care keeps the post
  (text, author, times, attachments, ratings, tags) in its own table, so
  the removal can be undone. Every open report on it is closed as
  "Removed".
- **Undo this judgment.** Once a report is decided, its action buttons are
  replaced by the decision and one grey "Undo this judgment" button.
  Undoing a removal puts the post back where it was, with its original
  author, time and attachments, and it counts again.
- **Show all reports by this reporter / about this person.** Links under
  each name in the review queue list every report by or about that person.
- The report type filter has a new "Repeated short replies only" option;
  "AutoReport only" lists AutoReport's reports only.
- Privacy: flags are exported to the student they are about and deleted
  with that student's data; the remembered grouping is exported as a user
  preference. Removed posts are exported to their author, deleted with the
  author's data, and deleted with their forum or course. The ratings and
  discussion subscriptions kept with a removed post are stored per user, so
  each rater and subscriber gets them in an export and erasing their data
  removes them (undoing the removal does not bring them back); the
  moderator who had hidden the post and a private reply's recipient are
  covered too.
- **Separate groups.** A short-replies flag counts across the whole
  course, but a moderator limited to their own groups sees only the
  replies in their groups, with their count, and Hide posts and Remove
  posts act on those replies only. A flag with none of their replies is not
  listed for them.
- **Language strings.** "Removed by a moderator" is never stored in the
  post: the placeholder keeps no subject or text, as core does for an
  erased post, and the discussion page and discussion list show the
  language string in each viewer's language. A removed first post's
  discussion keeps a title in the site's language for breadcrumbs, the
  Moodle app and search. On Moodle 5.0 and 5.1 the removal's confirmation
  dialogue is titled "Confirm" (custom titles arrived in 5.2).
- The names in the review queue's reporter and reportee filters are
  escaped.
