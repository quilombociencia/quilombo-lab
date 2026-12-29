<?php
namespace local_quilombolab\external;

use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_quilombolab\repository;

/** Mudar a descrição da pasta de documentos. Se ela mudou no Moodle enquanto a pessoa escrevia, vale a do Moodle. */
class set_documents_intro extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'text' => new external_value(PARAM_RAW, 'New description, plain text'),
            'previous' => new external_value(PARAM_RAW, 'Description the person was looking at'),
        ]);
    }

    public static function execute($courseid, $text, $previous) {
        ['courseid' => $courseid, 'text' => $text, 'previous' => $previous] = self::validate_parameters(self::execute_parameters(),
            ['courseid' => $courseid, 'text' => $text, 'previous' => $previous]);
        $context = context_system::instance();
        self::validate_context($context);
        require_capability('moodle/course:manageactivities', $context);

        $course = get_course($courseid);
        $cm = repository::ensure($course);
        $changed = repository::get_intro($cm) === repository::clean_text($previous);
        if ($changed) {
            repository::set_intro($course, $cm, $text);
        }
        return ['changed' => $changed, 'intro' => repository::get_intro($cm)];
    }

    public static function execute_returns() {
        return new external_single_structure([
            'changed' => new external_value(PARAM_BOOL, 'False if the description had been changed in Moodle'),
            'intro' => new external_value(PARAM_RAW, 'Current description, plain text'),
        ]);
    }
}
