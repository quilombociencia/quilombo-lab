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
    'local_quilombolab_get_course_creators' => [
        'classname' => 'local_quilombolab\external\get_course_creators',
        'description' => 'Tells who created each course, from the standard log.',
        'type' => 'read',
        'capabilities' => 'moodle/role:assign',
    ],
    'local_quilombolab_get_activities' => [
        'classname' => 'local_quilombolab\external\get_activities',
        'description' => 'Lists the activities with completion tracking of each course, and who completed them.',
        'type' => 'read',
        'capabilities' => 'moodle/role:assign',
    ],
    'local_quilombolab_get_deleted_courses' => [
        'classname' => 'local_quilombolab\external\get_deleted_courses',
        'description' => 'Tells which of the given courses no longer exist, and whether the deletion was logged.',
        'type' => 'read',
        'capabilities' => 'moodle/role:assign',
    ],
    'local_quilombolab_send_notifications' => [
        'classname' => 'local_quilombolab\external\send_notifications',
        'description' => 'Delivers Quilombo Lab notices as Moodle notifications, following the preferences of each user.',
        'type' => 'write',
        'capabilities' => 'moodle/role:assign',
    ],
    'local_quilombolab_get_documents' => [
        'classname' => 'local_quilombolab\external\get_documents',
        'description' => 'Lists the project documents of each course, kept in a Folder activity, and creates the folder where it is missing.',
        'type' => 'write',
        'capabilities' => 'moodle/role:assign, moodle/course:manageactivities',
    ],
    'local_quilombolab_set_documents_intro' => [
        'classname' => 'local_quilombolab\external\set_documents_intro',
        'description' => 'Changes the description of the documents folder, unless it was changed in Moodle meanwhile.',
        'type' => 'write',
        'capabilities' => 'moodle/course:manageactivities',
    ],
    'local_quilombolab_create_course' => [
        'classname' => 'local_quilombolab\external\create_course',
        'description' => 'Creates the hidden course of an approved Quilombo Lab request, guided by who asked for it.',
        'type' => 'write',
        'capabilities' => 'moodle/course:create, moodle/role:assign',
    ],
    'local_quilombolab_get_my_tasks' => [
        'classname' => 'local_quilombolab\external\get_my_tasks',
        'description' => 'Shows the open tasks of the current user in all Quilombo Lab projects.',
        'type' => 'read',
        'ajax' => true,
    ],
];
