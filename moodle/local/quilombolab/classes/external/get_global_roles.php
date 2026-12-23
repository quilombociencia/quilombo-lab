<?php
namespace local_quilombolab\external;

use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Quem tem papéis da lista no Moodle inteiro (contexto do sistema): são os papéis do coletivo.
 */
class get_global_roles extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([]);
    }

    public static function execute() {
        global $DB;

        $context = context_system::instance();
        self::validate_context($context);
        require_capability('moodle/role:assign', $context);

        $ids = ensure_roles::get_ids();
        if (!$ids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values($ids), SQL_PARAMS_NAMED);
        $records = $DB->get_records_sql(
            "SELECT MIN(ra.id) AS id, ra.userid, ra.roleid
               FROM {role_assignments} ra
              WHERE ra.contextid = :contextid AND ra.roleid $insql
           GROUP BY ra.userid, ra.roleid",
            $params + ['contextid' => $context->id]
        );
        return array_values(array_map(fn($record) => [
            'userid' => (int) $record->userid,
            'roleid' => (int) $record->roleid,
            'shortname' => array_search((int) $record->roleid, $ids, true),
        ], $records));
    }

    public static function execute_returns() {
        return new external_multiple_structure(new external_single_structure([
            'userid' => new external_value(PARAM_INT, 'User id'),
            'roleid' => new external_value(PARAM_INT, 'Role id'),
            'shortname' => new external_value(PARAM_ALPHANUMEXT, 'Role short name'),
        ]));
    }
}
