<?php
defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_quilombolab_ensure_roles' => [
        'classname' => 'local_quilombolab\external\ensure_roles',
        'description' => 'Lists the Quilombo Lab roles and creates the missing ones. Existing roles are never changed.',
        'type' => 'write',
        'capabilities' => 'moodle/role:manage',
    ],
    'local_quilombolab_get_global_roles' => [
        'classname' => 'local_quilombolab\external\get_global_roles',
        'description' => 'Lists who has the Quilombo Lab roles in the whole site.',
        'type' => 'read',
        'capabilities' => 'moodle/role:assign',
    ],
];
