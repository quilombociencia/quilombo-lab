<?php
namespace local_quilombolab\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/** As tarefas abertas de quem está usando o Moodle, prontas para mostrar no Painel. */
class get_my_tasks extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    public static function execute(): array {
        global $PAGE, $USER;

        self::validate_context(\context_user::instance($USER->id));
        if (isguestuser()) {
            throw new \moodle_exception('noguest');
        }
        // A espera pelo WordPress não pode segurar as outras páginas da mesma pessoa.
        \core\session\manager::write_close();
        $data = \local_quilombolab\project::get_tasks((int) $USER->id);
        return ['html' => $PAGE->get_renderer('core')->render_from_template('local_quilombolab/tasks', $data)];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['html' => new external_value(PARAM_RAW, 'Tarefas em HTML')]);
    }
}
