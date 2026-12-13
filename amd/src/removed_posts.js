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
 * Label the placeholders of posts removed by a moderator "Removed by a moderator".
 *
 * A removed post that has replies stays in the discussion as a deleted post, which
 * mod_forum renders with its own "This forum post has been removed" text. Forum care
 * replaces that text on the posts it removed; any other deleted post keeps core's text.
 *
 * @module     local_forumcare/removed_posts
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Relabel the given posts.
 *
 * @param {number[]} postids Ids of the removed posts' placeholders on this page.
 * @param {string} label The text to show, already in the viewer's language.
 */
export const init = (postids, label) => {
    postids.forEach((postid) => {
        const id = parseInt(postid, 10);
        document.querySelectorAll(`[data-post-id="${id}"][data-content="forum-post"], article#p${id}`).forEach((post) => {
            const subject = post.querySelector('[data-region-content="forum-post-core-subject"]');
            if (subject) {
                subject.textContent = label;
            }
            const content = post.querySelector(`#post-content-${id}`);
            if (content) {
                content.textContent = label;
            }
        });
    });
};
