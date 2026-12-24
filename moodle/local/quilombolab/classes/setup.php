<?php
namespace local_quilombolab;

use context_system;
use core_external\util;

/**
 * Prepara o Moodle para o WordPress: serviços web, serviço externo com as funções necessárias e token.
 * Pode ser repetido: só acrescenta o que falta.
 */
class setup {

    const SERVICE = 'quilombolab';

    /** Funções usadas pelo Quilombo Lab. */
    const FUNCTIONS = [
        'core_webservice_get_site_info',
        'core_course_get_categories',
        'core_course_get_courses',
        'core_course_get_courses_by_field',
        'core_calendar_get_calendar_events',
        'core_enrol_get_enrolled_users',
        'core_group_get_course_groups',
        'core_group_get_course_groupings',
        'core_group_create_groups',
        'core_group_create_groupings',
        'core_group_assign_grouping',
        'core_group_add_group_members',
        'core_user_get_users',
        'core_user_get_users_by_field',
        'core_user_create_users',
        'core_user_update_users',
        'core_role_assign_roles',
        'core_role_unassign_roles',
        'enrol_manual_enrol_users',
        'local_quilombolab_ensure_roles',
        'local_quilombolab_get_global_roles',
        'local_quilombolab_get_course_creators',
    ];

    /** Ligar os serviços web e o protocolo REST. */
    public static function enable_webservices(): void {
        set_config('enablewebservices', 1);
        $protocols = array_filter(explode(',', (string) get_config('core', 'webserviceprotocols')));
        if (!in_array('rest', $protocols, true)) {
            $protocols[] = 'rest';
            set_config('webserviceprotocols', implode(',', $protocols));
        }
    }

    /** Serviço próprio do Quilombo Lab, restrito a usuários autorizados. */
    public static function get_own_service(): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/webservice/lib.php');

        $service = $DB->get_record('external_services', ['shortname' => self::SERVICE]);
        if (!$service) {
            $id = (new \webservice())->add_external_service((object) [
                'name' => 'Quilombo Lab',
                'shortname' => self::SERVICE,
                'enabled' => 1,
                'restrictedusers' => 1,
                'requiredcapability' => '',
                'downloadfiles' => 1,
                'uploadfiles' => 0,
            ]);
            $service = $DB->get_record('external_services', ['id' => $id], '*', MUST_EXIST);
        }
        return $service;
    }

    /** Acrescentar ao serviço as funções que faltam. Devolve as acrescentadas. */
    public static function add_functions(\stdClass $service): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/webservice/lib.php');

        $webservice = new \webservice();
        $added = [];
        foreach (self::FUNCTIONS as $function) {
            if (!$DB->record_exists('external_services_functions', ['externalserviceid' => $service->id, 'functionname' => $function])) {
                $webservice->add_external_function_to_service($function, $service->id);
                $added[] = $function;
            }
        }
        return $added;
    }

    /** Instalação pelo painel do Moodle, sem o WordPress: deixa o serviço próprio pronto. */
    public static function install(): void {
        self::enable_webservices();
        self::add_functions(self::get_own_service());
    }

    /**
     * Configuração pedida pelo WordPress. Se o token dele já é de um serviço personalizado, completa esse serviço.
     * Senão, usa o serviço próprio e devolve um token da administração, limitado às funções acima.
     */
    public static function connect(string $token): array {
        global $CFG, $DB;

        self::enable_webservices();

        $current = $token === '' ? false : $DB->get_record('external_tokens', ['token' => $token, 'tokentype' => EXTERNAL_TOKEN_PERMANENT]);
        $expired = $current && $current->validuntil && $current->validuntil < time();
        $service = $current && !$expired ? $DB->get_record('external_services', ['id' => $current->externalserviceid, 'enabled' => 1]) : false;
        $newtoken = '';

        // Serviços do próprio Moodle ou de outros complementos não são alterados.
        if (!$service || !empty($service->component)) {
            $service = self::get_own_service();
            $newtoken = self::get_token($service);
        }

        return [
            'wwwroot' => $CFG->wwwroot,
            'service' => $service->name,
            'added' => self::add_functions($service),
            'token' => $newtoken,
        ];
    }

    private static function get_token(\stdClass $service): string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/webservice/lib.php');

        $admin = get_admin();
        if (!$DB->record_exists('external_services_users', ['externalserviceid' => $service->id, 'userid' => $admin->id])) {
            (new \webservice())->add_ws_authorised_user((object) ['externalserviceid' => $service->id, 'userid' => $admin->id]);
        }

        $tokens = $DB->get_records('external_tokens', [
            'externalserviceid' => $service->id, 'userid' => $admin->id, 'tokentype' => EXTERNAL_TOKEN_PERMANENT, 'validuntil' => 0,
        ], 'id DESC', '*', 0, 1);
        return $tokens
            ? reset($tokens)->token
            : util::generate_token(EXTERNAL_TOKEN_PERMANENT, $service, $admin->id, context_system::instance(), 0, '', 'Quilombo Lab');
    }
}
