<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Envio de alterações do WordPress para o Moodle: usuários, inscrições e papéis das trilhas.
 *
 * Toda escrita no Moodle passa por send(). Com o envio desligado (padrão), nada é escrito:
 * o que seria enviado aparece na página do Moodle, para conferência antes de ligar.
 */
class QL_Moodle_Push {
    
    const ENABLED_OPTION = 'ql_moodle_push_enabled';
    const AUTH_OPTION = 'ql_moodle_push_auth';
    const ROLE_IDS_OPTION = 'ql_moodle_role_ids';
    const QUEUE_OPTION = 'ql_moodle_push_queue';
    const REPORT_OPTION = 'ql_moodle_push_report';
    
    /** Funções que o serviço do Moodle precisa liberar para o envio */
    const REQUIRED_FUNCTIONS = [
        'core_user_create_users', 'core_user_update_users',
        'enrol_manual_enrol_users', 'core_role_assign_roles', 'core_role_unassign_roles',
        'local_quilombolab_set_documents_intro', 'local_quilombolab_create_course', 'core_course_update_courses'
    ];
    
    /** Função do complemento do Moodle (pasta moodle/ do plugin) que cria os papéis da lista */
    const ROLES_FUNCTION = 'local_quilombolab_ensure_roles';
    
    private static $instance = null;
    
    /** Pendências encontradas na sincronização em andamento */
    private $report = [];
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('ql_user_added_to_project', [$this, 'on_member_added'], 10, 2);
        add_action('ql_user_removed_from_project', [$this, 'on_member_removed'], 10, 2);
        add_action('admin_post_ql_save_moodle_push', [$this, 'save_settings']);
        add_action('admin_post_ql_create_moodle_roles', [$this, 'handle_create_roles']);
    }
    
    public static function is_enabled() {
        return (bool) get_option(self::ENABLED_OPTION, 0);
    }
    
    /**
     * Escrever no Moodle. Devolve a resposta (true quando vazia) ou false se não foi enviado.
     */
    private function send($function, $params, $description) {
        if (!self::is_enabled()) {
            $this->report[] = $description;
            return false;
        }
        
        try {
            $response = QL_Moodle_Integration::get_instance()->write_to_moodle($function, $params);
            
            // core_user_update_users informa falhas como avisos
            if (!empty($response['warnings'])) {
                throw new Exception($response['warnings'][0]['message'] ?? 'aviso do Moodle');
            }
        } catch (Exception $e) {
            $this->report[] = $description . ' — ' . sprintf(__('falhou: %s', 'quilombo-lab'), $e->getMessage());
            $this->log($function, $params, 'falhou: ' . $e->getMessage());
            return false;
        }
        
        $this->log($function, $params, 'enviado');
        return $response ?: true;
    }
    
    /**
     * Escrever agora, a pedido de alguém que espera a resposta
     * @return array|true|WP_Error
     */
    private function send_now($function, $params, $description) {
        if (!self::is_enabled()) {
            return new WP_Error('moodle_push_disabled', __('O envio ao Moodle está desligado.', 'quilombo-lab'));
        }
        $response = $this->send($function, $params, $description);
        return $response === false ? new WP_Error('moodle_refused', (string) array_pop($this->report)) : $response;
    }
    
    // ------------------------------------------------------------------ Trilhas
    
    /**
     * Mudar a descrição da pasta de documentos. $previous é a que a pessoa estava vendo: se mudou no Moodle, vale a de lá
     * @return array|WP_Error changed e intro
     */
    public function set_documents_intro($course_id, $text, $previous) {
        return $this->send_now('local_quilombolab_set_documents_intro', ['courseid' => (int) $course_id, 'text' => $text, 'previous' => $previous],
            __('Mudar a descrição da pasta de documentos', 'quilombo-lab'));
    }
    
    /**
     * Criar a trilha de um pedido aprovado, oculta e com a pessoa como guia. Repetir com a mesma chave devolve a mesma trilha
     * @return int|WP_Error
     */
    public function create_trail($key, $type, $name, $summary, $user_id) {
        if (!self::is_enabled()) {
            return new WP_Error('moodle_push_disabled', __('O envio ao Moodle está desligado.', 'quilombo-lab'));
        }
        $moodle_id = $this->get_moodle_user_id($user_id);
        if (!$moodle_id) {
            return new WP_Error('moodle_user_missing', __('Quem pediu ainda não está ligado a uma conta do Moodle.', 'quilombo-lab'));
        }
        $response = $this->send_now('local_quilombolab_create_course',
            ['request' => $key, 'type' => $type, 'name' => $name, 'summary' => $summary, 'userid' => $moodle_id],
            sprintf(__('Criar a trilha %s', 'quilombo-lab'), $name));
        if (is_wp_error($response)) {
            return $response;
        }
        return (int) ($response['courseid'] ?? 0) ?: new WP_Error('moodle_refused', __('O Moodle não informou a trilha criada.', 'quilombo-lab'));
    }
    
    /** Deixar a trilha visível na Escola */
    public function publish_trail($course_id, $name) {
        return $this->send_now('core_course_update_courses', ['courses' => [['id' => (int) $course_id, 'visible' => 1]]],
            sprintf(__('Publicar a trilha %s', 'quilombo-lab'), $name));
    }
    
    /**
     * Registro de tudo o que é escrito no Moodle, só com os IDs (sem dados pessoais)
     */
    private function log($function, $params, $result) {
        $ids = [];
        array_walk_recursive($params, function($value, $key) use (&$ids) {
            if (in_array($key, ['id', 'userid', 'courseid', 'instanceid', 'roleid', 'suspend', 'suspended'], true)) {
                $ids[] = "{$key}={$value}";
            }
        });
        error_log("QL Moodle Push: {$function} (" . implode(', ', $ids) . ") {$result}");
    }
    
    /**
     * Registrar uma pendência que depende de alguém
     */
    public function add_note($text) {
        $this->report[] = $text;
    }
    
    public function start_report() {
        $this->report = [];
    }
    
    /**
     * Guardar as pendências de uma parte da sincronização ('users' ou 'enrolments')
     */
    public function save_report($part) {
        $saved = get_option(self::REPORT_OPTION, []);
        $report = array_values(array_unique($this->report));
        if (($saved[$part] ?? null) !== $report) {
            $saved[$part] = $report;
            update_option(self::REPORT_OPTION, $saved, false);
        }
        $this->report = [];
    }
    
    private function name($user) {
        return $user ? $user->display_name : __('usuário excluído', 'quilombo-lab');
    }
    
    // ---------------------------------------------------------------- Usuários
    
    /**
     * Criar a pessoa no Moodle. Devolve o ID ou false.
     */
    public function create_user($user, $username) {
        $auth = get_option(self::AUTH_OPTION, 'manual') ?: 'manual';
        $data = [
            'username' => $username,
            'firstname' => $user->first_name,
            'lastname' => $user->last_name,
            'email' => $user->user_email,
            'auth' => $auth
        ];
        if ($auth === 'manual') {
            // O próprio Moodle cria a senha e a envia por e-mail
            $data['createpassword'] = 1;
        }
        
        $response = $this->send('core_user_create_users', ['users' => [$data]],
            sprintf(__('Criar %s no Moodle', 'quilombo-lab'), $this->name($user)));
        
        return is_array($response) ? (int) ($response[0]['id'] ?? 0) : false;
    }
    
    /**
     * Atualizar nome, sobrenome ou e-mail
     */
    public function update_user($user, $moodle_user_id, $fields) {
        return (bool) $this->send('core_user_update_users', ['users' => [['id' => (int) $moodle_user_id] + $fields]],
            sprintf(__('Atualizar os dados de %s no Moodle', 'quilombo-lab'), $this->name($user)));
    }
    
    /**
     * Conta excluída no WordPress: suspender no Moodle, na próxima sincronização
     */
    public function queue_account_suspension($user, $moodle_user_id) {
        if (self::is_enabled()) {
            $this->queue('account:' . (int) $moodle_user_id, ['name' => $this->name($user)]);
        }
    }
    
    public function process_account_suspensions() {
        foreach ($this->get_queue() as $key => $item) {
            if (strpos($key, 'account:') !== 0) {
                continue;
            }
            $sent = $this->send('core_user_update_users', ['users' => [['id' => (int) substr($key, 8), 'suspended' => 1]]],
                sprintf(__('Suspender a conta de %s no Moodle', 'quilombo-lab'), $item['name']));
            if ($sent) {
                $this->unqueue($key);
            }
        }
    }
    
    /**
     * A conta foi excluída no WordPress e ainda não foi suspensa no Moodle?
     */
    public function is_account_queued($moodle_user_id) {
        return isset($this->get_queue()['account:' . (int) $moodle_user_id]);
    }
    
    // ---------------------------------------------------- Inscrições e papéis
    
    /**
     * Inscrever na trilha quem foi adicionado ao projeto
     */
    public function enrol($user, $moodle_user_id, $course_id) {
        $role_id = $this->get_role_id('student');
        
        return $role_id && $this->send('enrol_manual_enrol_users', ['enrolments' => [[
            'roleid' => $role_id,
            'userid' => (int) $moodle_user_id,
            'courseid' => (int) $course_id,
            'suspend' => 0
        ]]], sprintf(__('Inscrever %1$s na trilha %2$d', 'quilombo-lab'), $this->name($user), $course_id));
    }
    
    /**
     * Dar ou retirar um papel no Moodle inteiro, na hora
     */
    public function change_global_role($user_id, $role_key, $give) {
        $user = get_userdata($user_id);
        $moodle_id = $this->get_moodle_user_id($user_id);
        $shortname = QL_Moodle_Integration::ROLE_MAPPING_QL_TO_MOODLE[$role_key] ?? '';
        $how = ' ' . __('Os papéis globais são os do Moodle: altere-os lá, em Atribuir papéis globais.', 'quilombo-lab');
        
        if (!self::is_enabled()) {
            return new WP_Error('moodle_push_disabled', __('Nada mudou: o envio ao Moodle está desligado.', 'quilombo-lab') . $how);
        }
        if (!$user || !$moodle_id || !$shortname) {
            return new WP_Error('moodle_user_missing', __('Nada mudou: esta pessoa ainda não está ligada a uma conta do Moodle.', 'quilombo-lab'));
        }
        
        $role_id = $this->get_role_id($shortname);
        $current = $give ? [] : [['roleid' => $role_id, 'shortname' => $shortname, 'name' => '']];
        $done = $role_id && $this->change_roles(
            $user, ['moodle_user_id' => $moodle_id, 'roles' => $current], 0, $give ? [$shortname] : [], $give ? [] : [$shortname]
        ) !== false;
        
        return $done ? true : new WP_Error('moodle_refused', __('Nada mudou no papel global.', 'quilombo-lab') . ' ' . end($this->report));
    }
    
    /**
     * Trocar papéis da pessoa na trilha. Devolve a nova lista de papéis ou false.
     * $roles: papéis atuais, no formato de get_course_participants().
     */
    public function change_roles($user, $participant, $course_id, $add, $remove) {
        $roles = array_column($participant['roles'], null, 'shortname');
        $add = array_values(array_diff($add, array_keys($roles)));
        $remove = array_values(array_intersect($remove, array_keys($roles)));
        
        $assign = [];
        foreach ($add as $shortname) {
            $role_id = $this->get_role_id($shortname);
            if (!$role_id) {
                return false;
            }
            $assign[] = $this->role_params($role_id, $participant, $course_id);
            $roles[$shortname] = ['roleid' => $role_id, 'shortname' => $shortname, 'name' => ''];
        }
        
        // Atribuir antes de retirar: a pessoa nunca fica sem papel no meio do caminho
        if ($assign && !$this->send('core_role_assign_roles', ['assignments' => $assign],
            sprintf(__('Dar a %1$s o papel %2$s %3$s', 'quilombo-lab'), $this->name($user), implode(', ', $add), self::get_place($course_id)))) {
            return false;
        }
        
        $unassign = [];
        foreach ($remove as $shortname) {
            $unassign[] = $this->role_params($roles[$shortname]['roleid'], $participant, $course_id);
            unset($roles[$shortname]);
        }
        if ($unassign && !$this->send('core_role_unassign_roles', ['unassignments' => $unassign],
            sprintf(__('Retirar de %1$s o papel %2$s %3$s', 'quilombo-lab'), $this->name($user), implode(', ', $remove), self::get_place($course_id)))) {
            return false;
        }
        
        return array_values($roles);
    }
    
    /**
     * Onde o papel vale, para as mensagens
     */
    public static function get_place($course_id) {
        if (!$course_id) {
            return __('no Moodle inteiro', 'quilombo-lab');
        }
        return (int) $course_id === 1 ? __('na trilha do site', 'quilombo-lab') : sprintf(__('na trilha %d', 'quilombo-lab'), $course_id);
    }
    
    private function role_params($role_id, $participant, $course_id) {
        return [
            'roleid' => (int) $role_id,
            'userid' => (int) $participant['moodle_user_id'],
            'contextlevel' => $course_id ? 'course' : 'system',
            'instanceid' => (int) $course_id
        ];
    }
    
    public function on_member_added($user_id, $project_id) {
        $course_id = $this->get_course_id($project_id);
        if ($course_id) {
            $this->unqueue("enrolment:{$course_id}:{$this->get_moodle_user_id($user_id)}");
            $this->sync_soon();
        }
    }
    
    /**
     * Retirado do projeto no WordPress: suspender a inscrição, mantendo notas e histórico
     */
    public function on_member_removed($user_id, $project_id) {
        $course_id = $this->get_course_id($project_id);
        $moodle_user_id = $this->get_moodle_user_id($user_id);
        
        if (self::is_enabled() && $course_id && $moodle_user_id) {
            $this->queue("enrolment:{$course_id}:{$moodle_user_id}", ['name' => $this->name(get_userdata($user_id))]);
            $this->sync_soon();
        }
    }
    
    /**
     * Suspender as inscrições na fila. Devolve os inscritos que continuam valendo para o projeto.
     */
    public function process_enrolment_suspensions($participants, $course_id) {
        $by_id = array_column($participants, null, 'moodle_user_id');
        $prefix = 'enrolment:' . (int) $course_id . ':';
        
        foreach ($this->get_queue() as $key => $item) {
            if (strpos($key, $prefix) !== 0) {
                continue;
            }
            
            $moodle_user_id = (int) substr($key, strlen($prefix));
            if (!isset($by_id[$moodle_user_id])) {
                // Já não está inscrito. Suspender agora criaria uma inscrição nova.
                $this->unqueue($key);
                continue;
            }
            
            if (!empty($item['sent'])) {
                // Suspensão aceita, mas a pessoa continua ativa por outro método de inscrição
                $this->add_note(sprintf(
                    __('%1$s continua na trilha %2$d por uma inscrição que não é manual: retire no Moodle', 'quilombo-lab'),
                    $item['name'], $course_id
                ));
                $this->unqueue($key);
                continue;
            }
            
            $role_id = $by_id[$moodle_user_id]['roles'][0]['roleid'] ?? $this->get_role_id('student');
            if ($role_id && $this->send('enrol_manual_enrol_users', ['enrolments' => [[
                'roleid' => (int) $role_id,
                'userid' => $moodle_user_id,
                'courseid' => (int) $course_id,
                'suspend' => 1
            ]]], sprintf(__('Suspender a inscrição de %1$s na trilha %2$d', 'quilombo-lab'), $item['name'], $course_id))) {
                $this->queue($key, ['sent' => 1] + $item);
            }
            
            unset($by_id[$moodle_user_id]);
        }
        
        return array_values($by_id);
    }
    
    /**
     * ID numérico de um papel do Moodle, aprendido pelas inscrições ou informado na página do Moodle
     */
    public function get_role_id($shortname) {
        $id = (int) (get_option(self::ROLE_IDS_OPTION, [])[$shortname] ?? 0);
        if (!$id) {
            $this->add_note(sprintf(__('O papel "%s" ainda não existe no Moodle ou não tem o ID informado: veja "Papéis no Moodle" abaixo', 'quilombo-lab'), $shortname));
        }
        return $id ?: null;
    }
    
    public function learn_role_ids($participants) {
        $known = $ids = get_option(self::ROLE_IDS_OPTION, []);
        foreach ($participants as $participant) {
            foreach ($participant['roles'] as $role) {
                if (in_array($role['shortname'], $this->get_known_shortnames(), true)) {
                    $ids[$role['shortname']] = (int) $role['roleid'];
                }
            }
        }
        if ($ids !== $known) {
            update_option(self::ROLE_IDS_OPTION, $ids);
        }
    }
    
    /**
     * Curso do projeto; 0 para a página inicial do Moodle, que não aceita inscrições
     */
    private function get_course_id($project_id) {
        global $wpdb;
        $course_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT moodle_course_id FROM {$wpdb->prefix}ql_projects WHERE id = %d AND COALESCE(settings, '') NOT LIKE %s",
            $project_id, '%"' . QL_Deleted_Courses::MARK . '"%'
        ));
        return $course_id > 1 ? $course_id : 0;
    }
    
    public function get_moodle_user_id($user_id) {
        $mapping = QL_User_Sync::get_instance()->get_user_mapping($user_id);
        return $mapping ? (int) $mapping->moodle_user_id : 0;
    }
    
    /**
     * Antecipar a sincronização, sem atrasar a página de quem fez a alteração
     */
    public function sync_soon() {
        if (self::is_enabled() && !wp_next_scheduled('ql_moodle_sync_now')) {
            wp_schedule_single_event(time(), 'ql_moodle_sync_now');
        }
    }
    
    // -------------------------------------------------------------------- Fila
    
    private function get_queue() {
        return get_option(self::QUEUE_OPTION, []);
    }
    
    private function queue($key, $item) {
        update_option(self::QUEUE_OPTION, [$key => $item] + $this->get_queue(), false);
    }
    
    private function unqueue($key) {
        $queue = $this->get_queue();
        if (isset($queue[$key])) {
            unset($queue[$key]);
            update_option(self::QUEUE_OPTION, $queue, false);
        }
    }
    
    // ------------------------------------------------------------ Configuração
    
    private function get_known_shortnames() {
        return array_values(QL_Moodle_Integration::ROLE_MAPPING_QL_TO_MOODLE);
    }
    
    public function save_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(__('Permissões insuficientes', 'quilombo-lab'), 403);
        }
        check_admin_referer('ql_save_moodle_push');
        
        $ids = get_option(self::ROLE_IDS_OPTION, []);
        foreach ($this->get_known_shortnames() as $shortname) {
            $id = absint($_POST['role_ids'][$shortname] ?? 0);
            if ($id) {
                $ids[$shortname] = $id;
            } else {
                unset($ids[$shortname]);
            }
        }
        update_option(self::ROLE_IDS_OPTION, $ids);
        QL_Moodle_Roles::save_bases((array) ($_POST['role_bases'] ?? []));
        update_option(self::AUTH_OPTION, sanitize_key($_POST['auth'] ?? 'manual') ?: 'manual');
        
        $enable = !empty($_POST['enabled']);
        $missing = $enable ? $this->get_missing_functions() : [];
        update_option(self::ENABLED_OPTION, $enable && !$missing ? 1 : 0);
        $this->sync_soon();
        
        wp_safe_redirect(add_query_arg(
            ['page' => 'quilombo-lab-moodle', 'ql_push' => $missing ? 'missing' : 'saved'],
            admin_url('admin.php')
        ));
        exit;
    }
    
    /**
     * Criar no Moodle os papéis da lista que faltam e guardar os IDs. Papéis existentes não são alterados.
     * Devolve os papéis criados, ou false.
     */
    public function create_roles() {
        $response = $this->send(self::ROLES_FUNCTION, ['create' => 1], __('Criar no Moodle os papéis que faltam', 'quilombo-lab'));
        if (!is_array($response)) {
            return false;
        }
        
        $known = $this->get_known_shortnames();
        $ids = get_option(self::ROLE_IDS_OPTION, []);
        $created = [];
        foreach ($response as $role) {
            if (in_array($role['shortname'] ?? '', $known, true) && !empty($role['id'])) {
                $ids[$role['shortname']] = (int) $role['id'];
                if (!empty($role['created'])) {
                    $created[] = $role['shortname'];
                }
            }
        }
        update_option(self::ROLE_IDS_OPTION, $ids);
        return $created;
    }
    
    public function handle_create_roles() {
        if (!current_user_can('manage_options')) {
            wp_die(__('Permissões insuficientes', 'quilombo-lab'), 403);
        }
        check_admin_referer('ql_create_moodle_roles');
        
        $this->start_report();
        $created = $this->create_roles();
        set_transient('ql_moodle_roles_notice', $created === false
            ? implode(' ', $this->report)
            : ($created ? sprintf(__('Papéis criados no Moodle: %s.', 'quilombo-lab'), implode(', ', $created)) : __('Todos os papéis já existiam no Moodle.', 'quilombo-lab')), 60);
        $this->sync_soon();
        
        wp_safe_redirect(admin_url('admin.php?page=quilombo-lab-moodle'));
        exit;
    }
    
    /**
     * Botão que cria os papéis, com o que falta para usá-lo
     */
    private function render_roles_button($ids) {
        $missing = array_diff($this->get_known_shortnames(), array_keys(array_filter($ids)));
        $notice = get_transient('ql_moodle_roles_notice');
        delete_transient('ql_moodle_roles_notice');
        try {
            $available = in_array(self::ROLES_FUNCTION, QL_Moodle_Integration::get_instance()->get_available_functions(), true);
        } catch (Exception $e) {
            $available = false;
        }
        ?>
        <h3><?php _e('Papéis no Moodle', 'quilombo-lab'); ?></h3>
        <?php if ($notice): ?><div class="notice notice-info inline"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
        <p><?php echo $missing
            ? esc_html(sprintf(__('Sem ID conhecido: %s.', 'quilombo-lab'), implode(', ', $missing)))
            : esc_html__('Os 7 papéis da lista estão ligados aos do Moodle.', 'quilombo-lab'); ?></p>
        <?php if ($missing && !$available): ?>
            <p class="description"><?php _e('Para o plugin criá-los, conclua antes a instalação no Moodle, acima.', 'quilombo-lab'); ?></p>
        <?php elseif ($available): ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ql_create_moodle_roles">
                <?php wp_nonce_field('ql_create_moodle_roles'); ?>
                <button class="button" <?php disabled(!self::is_enabled()); ?>><?php $missing ? _e('Criar no Moodle os papéis que faltam', 'quilombo-lab') : _e('Conferir os papéis no Moodle', 'quilombo-lab'); ?></button>
                <span class="description"><?php _e('Só acrescenta os da lista e permite que valham no Moodle inteiro. Precisa do envio ligado.', 'quilombo-lab'); ?></span>
            </form>
        <?php endif; ?>
        <?php
    }
    
    /**
     * Funções necessárias que o serviço do Moodle não libera
     */
    public function get_missing_functions() {
        try {
            $available = QL_Moodle_Integration::get_instance()->get_available_functions();
        } catch (Exception $e) {
            return self::REQUIRED_FUNCTIONS;
        }
        return array_values(array_diff(self::REQUIRED_FUNCTIONS, $available));
    }
    
    public function render_settings() {
        $enabled = self::is_enabled();
        $missing = $this->get_missing_functions();
        $ids = get_option(self::ROLE_IDS_OPTION, []);
        $saved = get_option(self::REPORT_OPTION, []);
        $report = array_merge($saved['users'] ?? [], $saved['enrolments'] ?? []);
        ?>
        <div class="ql-moodle-push">
            <h2><?php _e('Envio de alterações ao Moodle', 'quilombo-lab'); ?></h2>
            <p><?php _e('O que muda no Moodle sempre vem para o WordPress. Com o envio ligado, usuários, inscrições e papéis alterados no WordPress também vão para o Moodle, e cada trilha recebe a pasta de documentos do projeto. Se os dois lados mudarem, vale o Moodle.', 'quilombo-lab'); ?></p>
            
            <?php if (($_GET['ql_push'] ?? '') === 'saved'): ?>
                <div class="notice notice-success"><p><?php _e('Configurações salvas.', 'quilombo-lab'); ?></p></div>
            <?php endif; ?>
            
            <?php if ($missing): ?>
                <div class="notice notice-warning">
                    <p><?php _e('Para ligar o envio, conclua a instalação no Moodle, acima. Funções que faltam no serviço:', 'quilombo-lab'); ?>
                    <code><?php echo esc_html(implode(', ', $missing)); ?></code></p>
                </div>
            <?php endif; ?>
            
            <h3><?php echo $enabled ? esc_html__('Pendências', 'quilombo-lab') : esc_html__('O que será enviado quando o envio for ligado', 'quilombo-lab'); ?></h3>
            <?php if ($report): ?>
                <ul class="ul-disc">
                    <?php foreach ($report as $line): ?>
                        <li><?php echo esc_html($line); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p><?php _e('Nada, segundo a última sincronização.', 'quilombo-lab'); ?></p>
            <?php endif; ?>
            
            <?php $this->render_roles_button($ids); ?>
            
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ql_save_moodle_push">
                <?php wp_nonce_field('ql_save_moodle_push'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><?php _e('Envio', 'quilombo-lab'); ?></th>
                        <td><label><input type="checkbox" name="enabled" value="1" <?php checked($enabled); ?> <?php disabled($missing && !$enabled); ?>>
                            <?php _e('Enviar ao Moodle as alterações feitas no WordPress', 'quilombo-lab'); ?></label></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ql-push-auth"><?php _e('Autenticação das novas contas', 'quilombo-lab'); ?></label></th>
                        <td><input type="text" id="ql-push-auth" name="auth" value="<?php echo esc_attr(get_option(self::AUTH_OPTION, 'manual')); ?>">
                            <p class="description"><?php _e('Nome do método no Moodle. Com "manual", o Moodle envia a senha por e-mail à pessoa.', 'quilombo-lab'); ?></p></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php _e('IDs dos papéis no Moodle', 'quilombo-lab'); ?></th>
                        <td>
                            <?php foreach ($this->get_known_shortnames() as $shortname): ?>
                                <label style="display:inline-block;margin:0 16px 8px 0">
                                    <code><?php echo esc_html($shortname); ?></code>
                                    <input type="number" min="0" class="small-text" name="role_ids[<?php echo esc_attr($shortname); ?>]" value="<?php echo esc_attr($ids[$shortname] ?? ''); ?>">
                                </label>
                            <?php endforeach; ?>
                            <p class="description"><?php _e('Preenchidos sozinhos quando alguém tem o papel em uma trilha. Para os demais, veja o número roleid no endereço da página de definição do papel, no Moodle.', 'quilombo-lab'); ?></p>
                        </td>
                    </tr>
                    <?php QL_Moodle_Roles::render_settings_row(); ?>
                </table>
                <?php submit_button(__('Salvar', 'quilombo-lab')); ?>
            </form>
        </div>
        <?php
    }
}
