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
 * Label what forum care removed "Removed by a moderator", in the viewer's language.
 *
 * A removed post that has replies stays in the discussion as a deleted post, which
 * mod_forum renders with its own "This forum post has been removed" text. Forum care
 * replaces that text on the posts it removed, and on the discussion list the name of a
 * discussion headed by one; any other deleted post keeps core's text. The ids come from
 * the page's JSON data block (#local-forumcare-removed), the label from the language pack.
 *
 * @module     local_forumcare/removed_posts
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';

/**
 * Relabel the removed posts and discussions listed in the page's data block.
 *
 * @returns {Promise<void>}
 */
export const init = async() => {
    const data = document.getElementById('local-forumcare-removed');
    if (!data) {
        return;
    }
    const {posts = [], discussions = []} = JSON.parse(data.textContent);
    const label = await getString('postremovedsubject', 'local_forumcare');

    posts.forEach((postid) => {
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

    discussions.forEach((discussionid) => {
        const id = parseInt(discussionid, 10);
        document.querySelectorAll(`[data-region="discussion-list-item"][data-discussionid="${id}"] th.topic a`).forEach((link) => {
            link.textContent = label;
            link.setAttribute('title', label);
            link.setAttribute('aria-label', label);
        });
    });
};
