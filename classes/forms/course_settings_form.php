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

namespace local_forumcare\forms;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

use local_forumcare\local\shortreplies;

/**
 * A course's repeated short replies settings, pre-filled with the effective values.
 *
 * Custom data: 'courseid'.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_settings_form extends \moodleform {
    /**
     * Form definition.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('header', 'shortrepliesheader', get_string('settings:shortreplies', 'local_forumcare'));
        $mform->setExpanded('shortrepliesheader');

        $defaults = (object) [
            'enabled' => get_config('local_forumcare', 'shortreply_enabled') ? get_string('yes') : get_string('no'),
            'words' => (int) get_config('local_forumcare', 'shortreply_words'),
            'chars' => (int) get_config('local_forumcare', 'shortreply_chars'),
            'count' => (int) get_config('local_forumcare', 'shortreply_count'),
            'window' => format_time((int) get_config('local_forumcare', 'shortreply_window')),
        ];
        $mform->addElement(
            'static',
            'shortrepliesintro',
            '',
            s(get_string('coursesettings_desc', 'local_forumcare')) . '<br>'
                . s(get_string('coursesettings_sitedefaults', 'local_forumcare', $defaults))
        );

        $mform->addElement('advcheckbox', 'shortreply_enabled', get_string('settings:shortreplyenabled', 'local_forumcare'));
        $mform->addHelpButton('shortreply_enabled', 'settings:shortreplyenabled', 'local_forumcare');

        foreach (['words', 'chars', 'count'] as $name) {
            $mform->addElement('text', 'shortreply_' . $name, get_string('settings:shortreply' . $name, 'local_forumcare'));
            $mform->setType('shortreply_' . $name, PARAM_INT);
            $mform->addRule('shortreply_' . $name, null, 'required', null, 'client');
            $mform->addHelpButton('shortreply_' . $name, 'settings:shortreply' . $name, 'local_forumcare');
        }

        $mform->addElement(
            'duration',
            'shortreply_window',
            get_string('settings:shortreplywindow', 'local_forumcare'),
            ['optional' => false, 'defaultunit' => DAYSECS]
        );
        $mform->addHelpButton('shortreply_window', 'settings:shortreplywindow', 'local_forumcare');

        $this->add_action_buttons();
    }

    /**
     * Check the numbers: at least one word or character, at least two replies, a window.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        foreach (['words', 'chars'] as $name) {
            if ((int) ($data['shortreply_' . $name] ?? 0) < 1) {
                $errors['shortreply_' . $name] = get_string('errorshortreplyminone', 'local_forumcare');
            }
        }
        if ((int) ($data['shortreply_count'] ?? 0) < shortreplies::MIN_COUNT) {
            $errors['shortreply_count'] = get_string('errorshortreplycount', 'local_forumcare', shortreplies::MIN_COUNT);
        }
        if ((int) ($data['shortreply_window'] ?? 0) < 1) {
            $errors['shortreply_window'] = get_string('errorshortreplywindow', 'local_forumcare');
        }
        return $errors;
    }
}
