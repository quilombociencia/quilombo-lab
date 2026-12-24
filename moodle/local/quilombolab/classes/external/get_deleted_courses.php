<?php
namespace local_quilombolab\external;

use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Das trilhas perguntadas, as que não existem mais, e se a exclusão está no registro de atividades do Moodle.
 */
class get_deleted_courses extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([
            'courseids' => new external_multiple_structure(new external_value(PARAM_INT, 'Course id')),
        ]);
    }

    public static function execute($courseids) {
        global $DB;

        ['courseids' => $courseids] = self::validate_parameters(self::execute_parameters(), ['courseids' => $courseids]);
        $context = context_system::instance();
        self::validate_context($context);
        require_capability('moodle/role:assign', $context);

        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids);
        $missing = array_diff(array_unique($courseids), $DB->get_fieldset_select('course', 'id', "id $insql", $params));
        if (!$missing) {
            return [];
        }

        $logged = [];
        if ($DB->get_manager()->table_exists('logstore_standard_log')) {
            [$insql, $params] = $DB->get_in_or_equal($missing, SQL_PARAMS_NAMED);
            $logged = $DB->get_fieldset_select('logstore_standard_log', 'objectid', "eventname = :deleted AND objectid $insql",
                $params + ['deleted' => '\core\event\course_deleted']);
        }
        return array_values(array_map(fn($id) => ['courseid' => (int) $id, 'logged' => in_array($id, $logged)], $missing));
    }

    public static function execute_returns() {
        return new external_multiple_structure(new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'logged' => new external_value(PARAM_BOOL, 'The deletion is in the standard log'),
        ]));
    }
}
