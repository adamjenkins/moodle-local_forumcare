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
 * Upgrade steps for local_forumcare.
 *
 * @package    local_forumcare
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade function for local_forumcare.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_forumcare_upgrade($oldversion) {
    global $CFG, $DB;

    require_once($CFG->dirroot . '/local/forumcare/db/upgradelib.php');

    $dbman = $DB->get_manager();

    if ($oldversion < 2026062501) {
        $table = new xmldb_table('local_forumcare_forum');

        $field = new xmldb_field('threshold_hide', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'enabled');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('threshold_suspend', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'threshold_hide');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('threshold_frivolous', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'threshold_suspend');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026062501, 'local', 'forumcare');
    }

    if ($oldversion < 2026062502) {
        $table = new xmldb_table('local_forumcare_reason');
        $field = new xmldb_field('courseid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'name');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('courseid', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        if (!$dbman->table_exists('local_forumcare_course')) {
            $table = new xmldb_table('local_forumcare_course');
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('override_reasons', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('courseid', XMLDB_INDEX_UNIQUE, ['courseid']);
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026062502, 'local', 'forumcare');
    }

    if ($oldversion < 2026062503) {
        // Event observers (db/events.php) and course backup/restore support
        // were added; there is no data to migrate.
        upgrade_plugin_savepoint(true, 2026062503, 'local', 'forumcare');
    }

    if ($oldversion < 2026100401) {
        // Store the placeholder written over each hidden post, so an edit that
        // keeps it is recognised whatever language it was written in.
        $table = new xmldb_table('local_forumcare_hidden');
        $field = new xmldb_field('placeholder', XMLDB_TYPE_TEXT, null, null, null, null, null, 'timehidden');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // A hidden post's live message is the placeholder (an edit re-writes it),
        // so back-fill the column from the post itself.
        $rs = $DB->get_recordset_sql(
            "SELECT h.id, p.message
               FROM {local_forumcare_hidden} h
               JOIN {forum_posts} p ON p.id = h.postid
              WHERE h.placeholder IS NULL"
        );
        foreach ($rs as $row) {
            $DB->set_field('local_forumcare_hidden', 'placeholder', $row->message, ['id' => $row->id]);
        }
        $rs->close();

        upgrade_plugin_savepoint(true, 2026100401, 'local', 'forumcare');
    }

    if ($oldversion < 2026101200) {
        // The 2026100401 back-fill recorded an author's edit as the placeholder on posts edited
        // while hidden under 1.1.3 or earlier (which then showed again): re-hide those posts.
        local_forumcare_repair_hidden_placeholders();

        upgrade_plugin_savepoint(true, 2026101200, 'local', 'forumcare');
    }

    if ($oldversion < 2026110300) {
        // AutoReport: a per-reason switch (off by default) and its telltale strings.
        $table = new xmldb_table('local_forumcare_reason');
        $field = new xmldb_field('autoreport', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'timecreated');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('autoreportstrings', XMLDB_TYPE_TEXT, null, null, null, null, null, 'autoreport');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026110300, 'local', 'forumcare');
    }

    if ($oldversion < 2026111000) {
        // A privacy erasure anonymises reporterid to 0, so a unique (postid, reporterid)
        // index failed when a second reporter of the same post was erased. Make it
        // non-unique; submit_report still refuses a second report from the same user.
        $table = new xmldb_table('local_forumcare_report');
        $uniqueindex = new xmldb_index('postid-reporterid', XMLDB_INDEX_UNIQUE, ['postid', 'reporterid']);
        if ($dbman->index_exists($table, $uniqueindex)) {
            $dbman->drop_index($table, $uniqueindex);
        }
        $index = new xmldb_index('postid-reporterid', XMLDB_INDEX_NOTUNIQUE, ['postid', 'reporterid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_plugin_savepoint(true, 2026111000, 'local', 'forumcare');
    }

    if ($oldversion < 2026120500) {
        // Repeated short replies: a report type (existing rows are reports against a post),
        // the flag's posts, per-course overrides and the site defaults.
        // Each change checks first, so the step can be re-run after a part-way failure.
        $table = new xmldb_table('local_forumcare_report');
        $field = new xmldb_field('type', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'post', 'timecreated');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('type', XMLDB_INDEX_NOTUNIQUE, ['type']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        $table = new xmldb_table('local_forumcare_flagpost');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('reportid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('postid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('reportid', XMLDB_KEY_FOREIGN, ['reportid'], 'local_forumcare_report', ['id']);
        $table->add_index('postid', XMLDB_INDEX_UNIQUE, ['postid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $lengths = [
            'shortreply_enabled' => '1',
            'shortreply_words' => '10',
            'shortreply_chars' => '10',
            'shortreply_count' => '10',
            'shortreply_window' => '10',
        ];
        $table = new xmldb_table('local_forumcare_course');
        $previous = 'timemodified';
        foreach ($lengths as $name => $length) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, $length, null, null, null, null, $previous);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
            $previous = $name;
        }
        // Development builds of this feature kept the overrides per forum; they never shipped.
        $table = new xmldb_table('local_forumcare_forum');
        foreach (array_keys($lengths) as $name) {
            $field = new xmldb_field($name);
            if ($dbman->field_exists($table, $field)) {
                $dbman->drop_field($table, $field);
            }
        }

        local_forumcare_apply_shortreply_defaults();

        upgrade_plugin_savepoint(true, 2026120500, 'local', 'forumcare');
    }

    if ($oldversion < 2026121300) {
        // Removed posts are kept in forum care's own table, so a removal can be undone.
        $table = new xmldb_table('local_forumcare_removed');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('postid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('discussionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('forumid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('subject', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('message', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('messageformat', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('created', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('placeholder', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('postdata', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('discussiondata', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('ratingsdata', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('tagsdata', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('hiddendata', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('reportids', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('removedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeremoved', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('postid', XMLDB_INDEX_UNIQUE, ['postid']);
        $table->add_index('forumid', XMLDB_INDEX_NOTUNIQUE, ['forumid']);
        $table->add_index('courseid', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
        $table->add_index('discussionid', XMLDB_INDEX_NOTUNIQUE, ['discussionid']);
        $table->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026121300, 'local', 'forumcare');
    }

    if ($oldversion < 2026121400) {
        // Other users' data in a removed post (raters, subscribers, the moderator who hid it, a private
        // reply's recipient) moves out of the JSON into its own fields and tables, for the privacy API.
        $removed = new xmldb_table('local_forumcare_removed');
        foreach (['hiddenby', 'privatereplyto'] as $name) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            if (!$dbman->field_exists($removed, $field)) {
                $dbman->add_field($removed, $field);
            }
        }

        $table = new xmldb_table('local_forumcare_rmrating');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('removedid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('scaleid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('rating', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('removedid', XMLDB_KEY_FOREIGN, ['removedid'], 'local_forumcare_removed', ['id']);
        $table->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_forumcare_rmsub');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('removedid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('preference', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('removedid', XMLDB_KEY_FOREIGN, ['removedid'], 'local_forumcare_removed', ['id']);
        $table->add_index('userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $ratingsdata = new xmldb_field('ratingsdata');
        if ($dbman->field_exists($removed, $ratingsdata)) {
            $rows = $DB->get_recordset('local_forumcare_removed');
            foreach ($rows as $row) {
                local_forumcare_upgrade_split_removed_json($row);
            }
            $rows->close();
            $dbman->drop_field($removed, $ratingsdata);
        }

        upgrade_plugin_savepoint(true, 2026121400, 'local', 'forumcare');
    }

    return true;
}
