<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_quilombolab_upgrade($oldversion) {
    if ($oldversion < 2026122802) {
        \local_quilombolab\repository::replace_old_intro();
        upgrade_plugin_savepoint(true, 2026122802, 'local', 'quilombolab');
    }
    if ($oldversion < 2026122803) {
        \local_quilombolab\profile::show_roles();
        upgrade_plugin_savepoint(true, 2026122803, 'local', 'quilombolab');
    }
    return true;
}
