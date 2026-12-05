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

/**
 * A course's forum care settings: the repeated short replies detection, over the site defaults.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_forumcare\forms\course_settings_form;
use local_forumcare\local\helper;

$courseid = required_param('courseid', PARAM_INT);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/forumcare:managecoursesettings', $context);

$baseurl = new moodle_url('/local/forumcare/course_settings.php', ['courseid' => $courseid]);
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('coursesettings', 'local_forumcare'));
$PAGE->set_heading($course->fullname);
navigation_node::override_active_url($baseurl);

$form = new course_settings_form($baseurl, ['courseid' => $courseid]);

$current = ['courseid' => $courseid];
foreach (helper::COURSE_SHORTREPLY as $name) {
    $current[$name] = helper::get_course_shortreply_setting($courseid, $name);
}
$form->set_data($current);

if ($form->is_cancelled()) {
    redirect(new moodle_url('/course/view.php', ['id' => $courseid]));
} else if ($data = $form->get_data()) {
    $values = [];
    foreach (helper::COURSE_SHORTREPLY as $name) {
        $values[$name] = (int) ($data->$name ?? 0);
    }
    helper::set_course_shortreply_settings($courseid, $values);
    redirect($baseurl, get_string('coursesettingssaved', 'local_forumcare'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('coursesettings', 'local_forumcare'));
$form->display();
echo $OUTPUT->footer();
