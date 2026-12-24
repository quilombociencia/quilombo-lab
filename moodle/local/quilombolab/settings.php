<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_quilombolab', get_string('pluginname', 'local_quilombolab'));
    $settings->add(new admin_setting_configtext('local_quilombolab/noticeurl',
        get_string('noticeurl', 'local_quilombolab'), get_string('noticeurl_desc', 'local_quilombolab'), '', PARAM_URL, 80));
    $settings->add(new admin_setting_configpasswordunmask('local_quilombolab/noticesecret',
        get_string('noticesecret', 'local_quilombolab'), get_string('noticesecret_desc', 'local_quilombolab'), ''));
    $ADMIN->add('localplugins', $settings);
}
