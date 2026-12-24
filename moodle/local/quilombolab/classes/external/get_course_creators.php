<?php
namespace local_quilombolab\external;

use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Quem criou cada trilha, pelo registro de atividades do Moodle. Trilha sem esse registro fica fora da resposta.
 */
class get_course_creators extends external_api {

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

        if (!$courseids || !$DB->get_manager()->table_exists('logstore_standard_log')) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $events = $DB->get_recordset_sql(
            "SELECT id, eventname, objectid, userid, other
               FROM {logstore_standard_log}
              WHERE eventname IN (:created, :restored) AND userid > 0 AND objectid $insql
           ORDER BY id",
            $params + ['created' => '\core\event\course_created', 'restored' => '\core\event\course_restored']
        );
        $creators = [];
        foreach ($events as $event) {
            if (isset($creators[$event->objectid])) {
                continue;
            }
            // Restaurar só cria a trilha quando o destino é um curso novo (backup::TARGET_NEW_COURSE).
            if ($event->eventname === '\core\event\course_restored') {
                $other = json_decode((string) $event->other, true) ?: @unserialize((string) $event->other, ['allowed_classes' => false]);
                if ((int) ($other['target'] ?? 0) !== 2) {
                    continue;
                }
            }
            $creators[$event->objectid] = ['courseid' => (int) $event->objectid, 'userid' => (int) $event->userid];
        }
        $events->close();
        return array_values($creators);
    }

    public static function execute_returns() {
        return new external_multiple_structure(new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'userid' => new external_value(PARAM_INT, 'User id'),
        ]));
    }
}
