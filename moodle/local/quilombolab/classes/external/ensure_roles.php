<?php
namespace local_quilombolab\external;

use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Papéis do Modelo Organizativo no Moodle.
 *
 * A lista é fixa: só cria os papéis que faltam. Nos que já existem, a única mudança possível é passarem a poder
 * ser atribuídos no Moodle inteiro, para valerem como papéis do coletivo. Nome e permissões não mudam.
 */
class ensure_roles extends external_api {

    /** Papéis que já fazem parte do Moodle: Participante e Guia. */
    const STANDARD = ['student', 'editingteacher'];

    /** Papéis criados: nome curto => nome, descrição, papel de origem das permissões e quem pode atribuir. */
    const ROLES = [
        'orientacao' => ['Orientação', 'Orienta com conhecimento teórico ou prático reconhecido.', 'teacher', ['manager']],
        'operacao' => ['Operação', 'Executa ações técnicas e práticas.', 'student', ['manager', 'editingteacher']],
        'comunicacao' => ['Comunicação', 'Comunica e processa informações em todas as mídias.', 'student', ['manager', 'editingteacher']],
        'documentacao' => ['Documentação', 'Documenta ações e cuida dos aspectos normativos.', 'student', ['manager']],
        'gestao' => ['Gestão', 'Gere os recursos do projeto.', 'student', ['manager']],
    ];

    /** Nomes curtos que este Moodle já pode usar para os mesmos papéis. */
    const ALIASES = [
        'orientacao' => 'teacher',
        'operacao' => 'operator',
        'comunicacao' => 'communicator',
        'documentacao' => 'documenting',
        'gestao' => 'manager',
    ];

    /**
     * IDs dos papéis da lista que existem: nome curto da lista => id.
     * Outro nome curto só vale se o papel tiver o nome da lista: o Gerente comum não é Gestão.
     */
    public static function get_ids(): array {
        global $DB;

        $roles = [];
        foreach ($DB->get_records('role', null, '', 'id, shortname, name') as $role) {
            $roles[$role->shortname] = $role;
        }
        $simplify = fn($name) => strtolower(\core_text::specialtoascii(trim($name)));
        $ids = [];
        foreach (self::get_shortnames() as $shortname) {
            $alias = $roles[self::ALIASES[$shortname] ?? ''] ?? null;
            if (isset($roles[$shortname])) {
                $ids[$shortname] = (int) $roles[$shortname]->id;
            } else if ($alias && $simplify($alias->name) === $shortname) {
                $ids[$shortname] = (int) $alias->id;
            }
        }
        return $ids;
    }

    public static function get_shortnames(): array {
        return array_merge(self::STANDARD, array_keys(self::ROLES));
    }

    public static function execute_parameters() {
        return new external_function_parameters([
            'create' => new external_value(PARAM_BOOL, 'Create the missing roles', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute($create = false) {
        global $DB;

        ['create' => $create] = self::validate_parameters(self::execute_parameters(), ['create' => $create]);
        $context = context_system::instance();
        self::validate_context($context);
        require_capability('moodle/role:manage', $context);

        // Quem pode atribuir e ver, pelos nomes do próprio Moodle.
        $all = $DB->get_records_menu('role', null, '', 'shortname, id');
        $ids = self::get_ids();
        $created = [];

        if ($create) {
            $transaction = $DB->start_delegated_transaction();
            foreach (self::ROLES as $shortname => [$name, $description, $archetype, $assigners]) {
                if (isset($ids[$shortname])) {
                    continue;
                }
                $id = create_role($name, $shortname, $description, $archetype);
                set_role_contextlevels($id, [CONTEXT_SYSTEM, CONTEXT_COURSE]);
                reset_role_capabilities($id);
                foreach ($assigners as $assigner) {
                    if (isset($all[$assigner])) {
                        core_role_set_assign_allowed($all[$assigner], $id);
                    }
                }
                // Aparecer na lista de participantes.
                foreach (['manager', 'editingteacher', 'teacher', 'student'] as $viewer) {
                    if (isset($all[$viewer])) {
                        core_role_set_view_allowed($all[$viewer], $id);
                    }
                }
                $created[$shortname] = $id;
            }
            // Participante não precisa: no coletivo, é toda pessoa cadastrada.
            foreach (array_diff(self::get_shortnames(), ['student'], array_keys($created)) as $shortname) {
                $level = ['roleid' => $ids[$shortname] ?? 0, 'contextlevel' => CONTEXT_SYSTEM];
                if ($level['roleid'] && !$DB->record_exists('role_context_levels', $level)) {
                    $DB->insert_record('role_context_levels', (object) $level);
                }
            }
            \local_quilombolab\profile::show_roles();
            $transaction->allow_commit();
        }

        $result = [];
        foreach (self::get_shortnames() as $shortname) {
            $result[] = [
                'shortname' => $shortname,
                'id' => (int) ($created[$shortname] ?? $ids[$shortname] ?? 0),
                'created' => isset($created[$shortname]),
            ];
        }
        return $result;
    }

    public static function execute_returns() {
        return new external_multiple_structure(new external_single_structure([
            'shortname' => new external_value(PARAM_ALPHANUMEXT, 'Role short name'),
            'id' => new external_value(PARAM_INT, 'Role id, 0 if it does not exist'),
            'created' => new external_value(PARAM_BOOL, 'Created by this call'),
        ]));
    }
}
