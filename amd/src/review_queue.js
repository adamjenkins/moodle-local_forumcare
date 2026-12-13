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
 * Applies a decision in the review queue without reloading the page.
 *
 * Each decision button is a link to report.php (which still works without JavaScript). This module
 * catches the click, applies the decision through local_forumcare_moderate_report, then fetches the
 * page again and swaps in the fresh list, keeping open every group the moderator had open: only the
 * moderator closes a group.
 *
 * @module     local_forumcare/review_queue
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import Pending from 'core/pending';
import {add as addToast} from 'core/toast';
import {get_string as getString} from 'core/str';

const REGION = 'local-forumcare-reportlist';
const GROUP = 'details.local-forumcare-group';

/**
 * Keys of the groups that are open in a list.
 *
 * @param {HTMLElement} region
 * @returns {string[]}
 */
const openGroups = (region) => Array.from(region.querySelectorAll(GROUP + '[open]'))
    .map((group) => group.dataset.groupby + ':' + group.dataset.groupkey);

/**
 * Replace the list with a fresh copy from the server, keeping the open groups open.
 */
const refresh = async() => {
    const region = document.getElementById(REGION);
    const response = await fetch(window.location.href, {credentials: 'same-origin'});
    const fresh = new DOMParser().parseFromString(await response.text(), 'text/html').getElementById(REGION);
    if (!response.ok || !region || !fresh) {
        window.location.reload();
        return;
    }
    const open = openGroups(region);
    fresh.querySelectorAll(GROUP).forEach((group) => {
        group.open = open.includes(group.dataset.groupby + ':' + group.dataset.groupkey);
    });
    region.replaceWith(document.importNode(fresh, true));
};

/**
 * Apply the decision a clicked button stands for.
 *
 * @param {HTMLAnchorElement} link
 */
const decide = async(link) => {
    const params = new URL(link.href).searchParams;
    const reportid = parseInt(params.get('reportid'), 10);
    const action = params.get('moderate');

    if (link.dataset.confirmTitle) {
        try {
            await Notification.deleteCancelPromise(
                link.dataset.confirmTitle,
                link.dataset.confirmBody,
                link.dataset.confirmButton,
                {triggerElement: link}
            );
        } catch (e) {
            return; // Cancelled.
        }
    }

    const pending = new Pending('local_forumcare/review_queue:decide');
    const row = link.closest('tr');
    row?.querySelectorAll('a.btn').forEach((button) => button.classList.add('disabled'));
    try {
        await Ajax.call([{
            methodname: 'local_forumcare_moderate_report',
            args: {reportid, action},
        }])[0];
        addToast(await getString('actiondone', 'local_forumcare'));
    } catch (error) {
        // The plugin's own refusals (a protected user, a post already removed...) carry a readable message.
        Notification.addNotification({message: error.message, type: 'error'});
    }
    try {
        await refresh();
    } catch (error) {
        window.location.reload();
    }
    pending.resolve();
};

/**
 * Listen for decision buttons in the review queue.
 */
export const init = () => {
    // Capture phase: runs before the Remove button's own confirmation handler, which would navigate.
    window.addEventListener('click', (e) => {
        const link = e.target.closest(`#${REGION} a[href*="moderate="]`);
        if (!link || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) {
            return;
        }
        const params = new URL(link.href).searchParams;
        if (!params.get('reportid') || !params.get('moderate')) {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        if (!link.classList.contains('disabled')) {
            decide(link);
        }
    }, true);
};
