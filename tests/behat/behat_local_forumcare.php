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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../lib/behat/behat_base.php');

/**
 * Behat steps for local_forumcare.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_forumcare extends behat_base {
    /**
     * Resolve `I am on the "<course shortname>" "local_forumcare > Review queue" page`
     * and `... "local_forumcare > Course settings" page`.
     *
     * @param string $type Page type.
     * @param string $identifier The course shortname.
     * @return moodle_url
     */
    protected function resolve_page_instance_url(string $type, string $identifier): moodle_url {
        switch (strtolower($type)) {
            case 'review queue':
                $courseid = $this->get_course_id($identifier);
                return new moodle_url('/local/forumcare/report.php', ['courseid' => $courseid]);
            case 'course settings':
                $courseid = $this->get_course_id($identifier);
                return new moodle_url('/local/forumcare/course_settings.php', ['courseid' => $courseid]);
            default:
                throw new Exception('Unrecognised local_forumcare page type "' . $type . '."');
        }
    }
}
