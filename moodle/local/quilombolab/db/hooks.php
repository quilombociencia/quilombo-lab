<?php
defined('MOODLE_INTERNAL') || die();

// Ganchos do Moodle 4.4 em diante. Antes disso, o formulário fica como é.
$callbacks = [
    [
        'hook' => \core_course\hook\after_form_definition::class,
        'callback' => \local_quilombolab\course_type::class . '::add_field',
    ],
    [
        'hook' => \core_course\hook\after_form_definition_after_data::class,
        'callback' => \local_quilombolab\course_type::class . '::apply',
    ],
    [
        'hook' => \core_course\hook\after_form_validation::class,
        'callback' => \local_quilombolab\course_type::class . '::validate',
    ],
];
