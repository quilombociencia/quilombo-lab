<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Usuários compartilhados com o Moodle, nos dois sentidos.
 *
 * Conta criada no WordPress é ligada à pessoa do Moodle com o mesmo e-mail, nome e sobrenome.
 * Se não houver ninguém com o e-mail, a pessoa é criada no Moodle (com o envio ligado, em QL_Moodle_Push).
 * Enquanto não houver vínculo, a conta fica inativa: não entra no site.
 *
 * Nome, sobrenome e e-mail passam de um lado para o outro; se os dois mudarem, vale o Moodle.
 * Dados de administradores do WordPress não são sincronizados.
 */
class QL_User_Sync {
    
    /** Motivo da inatividade; ausente em contas ativas */
    const INACTIVE_META = 'ql_user_inactive';
    
    /** Conta criada por quem pode criar usuários: pode ser criada também no Moodle */
    const CREATE_META = 'ql_moodle_create';
    
    /** Últimos dados sincronizados: comparados com os dois lados, mostram qual deles mudou */
    const PROFILE_META = 'ql_moodle_profile';
    
    /** Campo do Moodle => campo do WordPress */
    const PROFILE_FIELDS = ['firstname' => 'first_name', 'lastname' => 'last_name', 'email' => 'user_email'];
    
    private static $instance = null;
    
    /** Alteração vinda do Moodle em andamento */
    private $syncing = false;
    
    /** Conta sendo criada agora */
    private $registering = false;
    
    /** Conta em criação a partir do Moodle (SAML ou importação) */
    private $creating_from_moodle = false;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('init', [$this, 'init']);
        add_action('ql_install_tables', [$this, 'ensure_user_mapping_table']);
        add_action('user_register', [$this, 'on_user_register'], 10, 1);
        add_action('profile_update', [$this, 'on_user_update'], 10, 1);
        add_action('delete_user', [$this, 'on_user_delete'], 10, 1);
        add_action('wp_ajax_ql_sync_all_users', [$this, 'ajax_sync_all_users']);
        add_action('wp_ajax_ql_force_user_sync', [$this, 'ajax_force_user_sync']);
        add_action('wp_ajax_ql_import_moodle_users', [$this, 'ajax_import_moodle_users']);
        
        // Hooks para login/logout unificado
        add_action('wp_login', [$this, 'on_user_login'], 10, 2);
        add_action('wp_logout', [$this, 'on_user_logout']);
        
        // Contas inativas não entram (depois de todas as formas de autenticação, inclusive SAML)
        add_filter('authenticate', [$this, 'block_inactive_user'], 1000);
        add_filter('allow_password_reset', [$this, 'deny_if_inactive'], 10, 2);
        add_filter('wp_is_application_passwords_available_for_user', [$this, 'deny_if_inactive'], 10, 2);
        
        // Integração com WP SAML Auth
        add_filter('wp_saml_auth_insert_user', [$this, 'filter_saml_user_creation'], 10, 1);
        add_action('wp_saml_auth_new_user_authenticated', [$this, 'on_saml_user_authenticated'], 10, 1);
        add_action('wp_saml_auth_existing_user_authenticated', [$this, 'on_saml_user_authenticated'], 10, 1);
        
        // Lista de usuários do painel
        add_filter('manage_users_columns', [$this, 'add_users_column']);
        add_filter('manage_users_custom_column', [$this, 'render_users_column'], 10, 3);
        add_filter('user_row_actions', [$this, 'add_row_action'], 10, 2);
        add_action('admin_post_ql_link_user', [$this, 'handle_row_action']);
        
        // Junto com as inscrições, a cada 15 minutos, e antes delas
        add_action('ql_moodle_groups_sync', [$this, 'scheduled_user_sync'], 4);
        add_action('ql_moodle_sync_now', [$this, 'scheduled_user_sync'], 4);
    }
    
    public function init() {
        // Rotina de versões anteriores
        if (wp_next_scheduled('ql_user_sync_cron')) {
            wp_clear_scheduled_hook('ql_user_sync_cron');
        }
    }
    
    /**
     * Criar/verificar tabela de mapeamento de usuários
     */
    public function ensure_user_mapping_table() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_user_mappings';
        
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            wp_user_id bigint(20) NOT NULL,
            moodle_user_id bigint(20) NULL,
            gc_user_id bigint(20) NULL,
            email varchar(255) NOT NULL,
            sync_status varchar(50) DEFAULT 'active',
            last_sync datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY wp_user_id (wp_user_id),
            UNIQUE KEY email (email),
            KEY moodle_user_id (moodle_user_id),
            KEY sync_status (sync_status)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * Conta criada no WordPress: ligar ao Moodle ou deixar inativa
     */
    public function on_user_register($user_id) {
        if ($this->creating_from_moodle) {
            return;
        }
        
        // Cadastro aberto ao público não cria pessoas no Moodle sem que um administrador confirme
        if (current_user_can('create_users')) {
            update_user_meta($user_id, self::CREATE_META, 1);
        }
        
        $user = get_userdata($user_id);
        if ($user) {
            $this->registering = true;
            try {
                $this->verify_user($user, true);
            } finally {
                $this->registering = false;
            }
        }
    }
    
    /**
     * Conta editada: tentar o vínculo de novo, ou enviar os dados alterados
     */
    public function on_user_update($user_id) {
        if ($this->syncing || $this->creating_from_moodle) {
            return;
        }
        
        $user = get_userdata($user_id);
        $mapping = $this->get_user_mapping($user_id);
        
        if (!$mapping || !$mapping->moodle_user_id) {
            if (self::is_inactive($user_id)) {
                $this->verify_user($user, true);
            }
            return;
        }
        
        if (QL_Moodle_Push::is_enabled() && $this->profile_changed($user)) {
            QL_Moodle_Push::get_instance()->sync_soon();
        }
    }
    
    /**
     * Conta excluída: retirar vínculo, papéis e participações
     */
    public function on_user_delete($user_id) {
        global $wpdb;
        
        // No Moodle a conta é suspensa: notas e histórico são mantidos
        $mapping = $this->get_user_mapping($user_id);
        if ($mapping && $mapping->moodle_user_id && !user_can($user_id, 'manage_options')) {
            QL_Moodle_Push::get_instance()->queue_account_suspension(get_userdata($user_id), $mapping->moodle_user_id);
            QL_Moodle_Push::get_instance()->sync_soon();
        }
        
        $circles = $wpdb->get_col($wpdb->prepare(
            "SELECT instance_id FROM {$wpdb->prefix}ql_instance_members WHERE user_id = %d AND status = 'active'",
            $user_id
        ));
        foreach ($circles as $circle_id) {
            QL_Instances::get_instance()->remove_member_from_instance($circle_id, $user_id);
        }
        
        $wpdb->delete($wpdb->prefix . 'ql_project_members', ['user_id' => $user_id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'ql_user_organizational_roles', ['user_id' => $user_id], ['%d']);
        $wpdb->delete($wpdb->prefix . 'ql_user_mappings', ['wp_user_id' => $user_id], ['%d']);
    }
    
    /**
     * A conta está inativa?
     */
    public static function is_inactive($user_id) {
        return (string) get_user_meta($user_id, self::INACTIVE_META, true) !== '';
    }
    
    /**
     * Procurar a pessoa no Moodle e ligar a conta a ela.
     * $deactivate: sem correspondente, deixar a conta inativa (nunca a de um administrador).
     * Devolve 'vinculado' ou o motivo de não ter sido ligada.
     */
    public function verify_user($user, $deactivate = false) {
        try {
            $moodle_users = QL_Moodle_Integration::get_instance()->get_users_by_email($user->user_email);
            $status = $this->match_user($user, $moodle_users);
            if ($status === 'sem_correspondente' && get_user_meta($user->ID, self::CREATE_META, true)) {
                $status = $this->create_in_moodle($user);
            }
        } catch (Exception $e) {
            error_log("QL User Sync: Não foi possível verificar o usuário {$user->ID} no Moodle: " . $e->getMessage());
            $status = 'nao_verificado';
        }
        
        if ($status === 'vinculado') {
            delete_user_meta($user->ID, self::INACTIVE_META);
        } elseif ($deactivate && !user_can($user, 'manage_options')) {
            // Falha do Moodle não muda o motivo já conhecido
            if ($status !== 'nao_verificado' || !self::is_inactive($user->ID)) {
                update_user_meta($user->ID, self::INACTIVE_META, $status);
            }
            WP_Session_Tokens::get_instance($user->ID)->destroy_all();
        }
        
        return $status;
    }
    
    /**
     * Criar no Moodle a pessoa que só existe no WordPress
     */
    private function create_in_moodle($user) {
        if (trim($user->first_name) === '' || trim($user->last_name) === '') {
            return 'sem_nome';
        }
        
        // O Moodle só aceita letras minúsculas, números e . _ - @
        $base = preg_replace('/[^a-z0-9._@-]/', '', strtolower(remove_accents($user->user_login))) ?: 'usuario' . $user->ID;
        $username = $base;
        for ($i = 2; QL_Moodle_Push::is_enabled() && QL_Moodle_Integration::get_instance()->is_moodle_username_taken($username); $i++) {
            $username = $base . $i;
        }
        
        $moodle_user_id = QL_Moodle_Push::get_instance()->create_user($user, $username);
        if (!$moodle_user_id) {
            return QL_Moodle_Push::is_enabled() ? 'falha_ao_criar' : 'sem_correspondente';
        }
        
        update_user_meta($user->ID, self::PROFILE_META, $this->get_wp_profile($user));
        return $this->link_user($user, $moodle_user_id, 'created_in_moodle') ? 'vinculado' : 'falha_ao_criar';
    }
    
    private function get_wp_profile($user) {
        return array_map(fn($field) => (string) $user->$field, self::PROFILE_FIELDS);
    }
    
    /**
     * Os dados da conta mudaram no WordPress desde a última sincronização?
     */
    private function profile_changed($user) {
        $base = get_user_meta($user->ID, self::PROFILE_META, true);
        return is_array($base) && $this->get_wp_profile($user) !== $base;
    }
    
    /**
     * Acertar nome, sobrenome, e-mail e situação de uma conta ligada ao Moodle
     */
    private function sync_profile($user, $moodle_user) {
        if (user_can($user, 'manage_options')) {
            return;
        }
        
        if (!empty($moodle_user['suspended'])) {
            if (!self::is_inactive($user->ID)) {
                update_user_meta($user->ID, self::INACTIVE_META, 'suspenso');
                WP_Session_Tokens::get_instance($user->ID)->destroy_all();
            }
            return;
        }
        if (get_user_meta($user->ID, self::INACTIVE_META, true) === 'suspenso') {
            delete_user_meta($user->ID, self::INACTIVE_META);
        }
        
        $saved = get_user_meta($user->ID, self::PROFILE_META, true);
        $base = is_array($saved) ? $saved : [];
        $wp = $this->get_wp_profile($user);
        $to_wp = $to_moodle = [];
        
        foreach (self::PROFILE_FIELDS as $moodle_field => $wp_field) {
            $value = trim(preg_replace('/\s+/u', ' ', (string) ($moodle_user[$moodle_field] ?? '')));
            if ($value === '') {
                continue; // não informado pelo Moodle
            }
            
            if ($wp[$moodle_field] === $value || ($moodle_field === 'email' && strcasecmp($wp['email'], $value) === 0)) {
                $base[$moodle_field] = $wp[$moodle_field];
            } elseif (isset($base[$moodle_field]) && strcasecmp($base[$moodle_field], $value) === 0 && trim($wp[$moodle_field]) !== '') {
                $to_moodle[$moodle_field] = $wp[$moodle_field]; // só o WordPress mudou
            } elseif ($moodle_field !== 'email' || (is_email($value) && !email_exists($value))) {
                $to_wp[$wp_field] = $value;
                $base[$moodle_field] = $value;
            }
        }
        
        if ($to_wp) {
            if (isset($to_wp['first_name']) || isset($to_wp['last_name'])) {
                // Acompanhar o nome exibido, se for o nome completo
                if ($user->display_name === trim($wp['firstname'] . ' ' . $wp['lastname'])) {
                    $to_wp['display_name'] = trim(($to_wp['first_name'] ?? $wp['firstname']) . ' ' . ($to_wp['last_name'] ?? $wp['lastname']));
                }
            }
            
            $this->syncing = true;
            try {
                $updated = wp_update_user(['ID' => $user->ID] + $to_wp);
            } finally {
                $this->syncing = false;
            }
            if (is_wp_error($updated)) {
                error_log("QL User Sync: Erro ao atualizar o usuário {$user->ID}: " . $updated->get_error_message());
                return;
            }
            if (isset($to_wp['user_email'])) {
                $this->link_user(get_userdata($user->ID), $moodle_user['id'], 'synced');
            }
        }
        
        if ($to_moodle && QL_Moodle_Push::get_instance()->update_user($user, $moodle_user['id'], $to_moodle)) {
            $base = $to_moodle + $base;
            $this->link_user(get_userdata($user->ID), $moodle_user['id'], 'synced');
        }
        
        if ($base !== $saved) {
            update_user_meta($user->ID, self::PROFILE_META, $base);
        }
    }
    
    /**
     * Comparar a conta com as pessoas do Moodle e gravar o vínculo quando e-mail, nome e sobrenome forem iguais.
     * Nome ou sobrenome vazio no WordPress não impede: é copiado do Moodle.
     */
    private function match_user($user, $moodle_users) {
        $status = 'sem_correspondente';
        
        foreach ($moodle_users as $moodle_user) {
            if ($this->normalize($moodle_user['email'] ?? '') !== $this->normalize($user->user_email)) {
                continue;
            }
            
            if (!$this->is_valid_moodle_user($moodle_user)) {
                $status = 'suspenso';
                continue;
            }
            
            $names = ['first_name' => $moodle_user['firstname'] ?? '', 'last_name' => $moodle_user['lastname'] ?? ''];
            $empty = array_filter($names, fn($field) => trim($user->$field) === '', ARRAY_FILTER_USE_KEY);
            $different = array_filter(
                array_diff_key($names, $empty),
                fn($name, $field) => $this->normalize($name) !== $this->normalize($user->$field),
                ARRAY_FILTER_USE_BOTH
            );
            if ($different || ($empty && !$this->can_match_by_email($user))) {
                $status = 'nome_diferente';
                continue;
            }
            
            if (!$this->link_user($user, $moodle_user['id'], 'synced')) {
                return 'ja_vinculado_a_outra_conta';
            }
            $this->fill_names($user, array_filter($empty, fn($name) => trim($name) !== ''));
            return 'vinculado';
        }
        
        return $status;
    }
    
    /**
     * Sem nome no WordPress, basta o e-mail para as contas que já estavam ativas e as criadas pela administração.
     * Em cadastro aberto ao público não: qualquer pessoa poderia informar o e-mail de outra.
     */
    private function can_match_by_email($user) {
        return get_user_meta($user->ID, self::CREATE_META, true)
            || (!$this->registering && !self::is_inactive($user->ID));
    }
    
    /**
     * Copiar do Moodle o nome ou o sobrenome que falta no WordPress
     */
    private function fill_names($user, $names) {
        if (!$names) {
            return;
        }
        
        // O nome exibido acompanha se ainda era o nome de usuário
        if ($user->display_name === $user->user_login || trim($user->display_name) === '') {
            $names['display_name'] = trim(($names['first_name'] ?? $user->first_name) . ' ' . ($names['last_name'] ?? $user->last_name));
        }
        
        $was_syncing = $this->syncing;
        $this->syncing = true;
        try {
            $updated = wp_update_user(['ID' => $user->ID] + $names);
        } finally {
            $this->syncing = $was_syncing;
        }
        if (is_wp_error($updated)) {
            error_log("QL User Sync: Erro ao copiar o nome do usuário {$user->ID}: " . $updated->get_error_message());
        }
    }
    
    /**
     * Pessoa em situação regular no Moodle (não é visitante, suspensa nem pendente de confirmação)
     */
    private function is_valid_moodle_user($moodle_user) {
        return !empty($moodle_user['email'])
            && ($moodle_user['username'] ?? '') !== 'guest'
            && empty($moodle_user['suspended'])
            && ($moodle_user['confirmed'] ?? true);
    }
    
    /**
     * Ignorar maiúsculas, acentos e espaços repetidos
     */
    private function normalize($text) {
        return strtolower(remove_accents(trim(preg_replace('/\s+/u', ' ', (string) $text))));
    }
    
    /**
     * Gravar o vínculo entre a conta e a pessoa do Moodle, preservando vínculos com outros sistemas.
     * Devolve false se a pessoa já estiver ligada a outra conta existente.
     */
    public function link_user($user, $moodle_user_id, $status) {
        global $wpdb;
        
        $table = $wpdb->prefix . 'ql_user_mappings';
        
        $others = $wpdb->get_results($wpdb->prepare(
            "SELECT id, wp_user_id, moodle_user_id FROM {$table} WHERE wp_user_id <> %d AND (moodle_user_id = %d OR email = %s)",
            $user->ID, $moodle_user_id, $user->user_email
        ));
        foreach ($others as $other) {
            $owner = get_userdata($other->wp_user_id);
            if (!$owner) {
                // Sobra de uma conta excluída
                $wpdb->delete($table, ['id' => $other->id], ['%d']);
            } elseif ((int) $other->moodle_user_id === (int) $moodle_user_id) {
                return false;
            } else {
                // O e-mail era daquela conta e passou para esta
                $wpdb->update($table, ['email' => $owner->user_email], ['id' => $other->id]);
            }
        }
        
        $mapping = [
            'moodle_user_id' => (int) $moodle_user_id,
            'email' => $user->user_email,
            'sync_status' => $status,
            'last_sync' => current_time('mysql')
        ];
        
        if ($this->get_user_mapping($user->ID)) {
            $result = $wpdb->update($table, $mapping, ['wp_user_id' => $user->ID]);
        } else {
            $result = $wpdb->insert($table, $mapping + [
                'wp_user_id' => $user->ID,
                'created_at' => current_time('mysql')
            ]);
        }
        
        update_user_meta($user->ID, 'moodle_user_id', (int) $moodle_user_id);
        
        return $result !== false;
    }
    
    /**
     * Obter mapeamento de usuário
     */
    public function get_user_mapping($wp_user_id) {
        global $wpdb;
        
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_user_mappings WHERE wp_user_id = %d",
            $wp_user_id
        ));
    }
    
    /**
     * Verificar todas as contas.
     * As que já existiam e não têm correspondente são só informadas, para não bloquear ninguém de surpresa.
     */
    public function sync_all_users() {
        $by_email = [];
        foreach (QL_Moodle_Integration::get_instance()->get_all_users() as $moodle_user) {
            $by_email[$this->normalize($moodle_user['email'] ?? '')][] = $moodle_user;
        }
        
        $results = ['total' => 0, 'linked' => 0, 'inactive' => 0, 'unmatched' => []];
        
        foreach (get_users(['number' => -1]) as $user) {
            $results['total']++;
            $status = $this->match_user($user, $by_email[$this->normalize($user->user_email)] ?? []);
            
            if ($status === 'vinculado') {
                delete_user_meta($user->ID, self::INACTIVE_META);
                $results['linked']++;
            } elseif (self::is_inactive($user->ID)) {
                update_user_meta($user->ID, self::INACTIVE_META, $status);
                $results['inactive']++;
            } else {
                $results['unmatched'][] = $user->user_login . ' (' . self::get_status_label($status) . ')';
            }
        }
        
        return $results;
    }
    
    /**
     * Criar no WordPress as contas das pessoas do Moodle que ainda não têm
     */
    public function import_users_from_moodle() {
        $moodle_users = array_filter(QL_Moodle_Integration::get_instance()->get_all_users(), [$this, 'is_valid_moodle_user']);
        $result = ['imported' => 0, 'skipped' => 0, 'total_moodle_users' => count($moodle_users)];
        
        foreach ($moodle_users as $moodle_user) {
            $user = get_user_by('email', $moodle_user['email']);
            
            if (QL_Moodle_Push::get_instance()->is_account_queued($moodle_user['id'])) {
                continue; // excluída no WordPress, a caminho de ser suspensa no Moodle
            }
            
            if ($user) {
                $this->match_user($user, [$moodle_user]) === 'vinculado' && delete_user_meta($user->ID, self::INACTIVE_META);
                $result['skipped']++;
                continue;
            }
            
            $username = $this->generate_unique_wp_username($moodle_user['username']);
            
            $this->creating_from_moodle = true;
            try {
                $user_id = wp_insert_user([
                    'user_login' => $username,
                    'user_pass' => wp_generate_password(24, true),
                    'user_email' => $moodle_user['email'],
                    'first_name' => $moodle_user['firstname'] ?? '',
                    'last_name' => $moodle_user['lastname'] ?? '',
                    'display_name' => trim(($moodle_user['firstname'] ?? '') . ' ' . ($moodle_user['lastname'] ?? '')) ?: $username,
                    'role' => 'subscriber' // Papel padrão para participantes
                ]);
            } finally {
                $this->creating_from_moodle = false;
            }
            
            if (is_wp_error($user_id)) {
                error_log("QL User Import: Erro ao criar a conta da pessoa {$moodle_user['id']} do Moodle: " . $user_id->get_error_message());
                continue;
            }
            
            update_user_meta($user_id, 'imported_from_moodle', true);
            update_user_meta($user_id, 'moodle_import_date', current_time('mysql'));
            $this->link_user(get_userdata($user_id), $moodle_user['id'], 'imported_from_moodle');
            $result['imported']++;
        }
        
        return $result;
    }
    
    /**
     * Gerar username único no WordPress
     */
    private function generate_unique_wp_username($base_username) {
        $username = sanitize_user($base_username);
        $counter = 1;
        
        while (username_exists($username)) {
            $username = sanitize_user($base_username . $counter);
            $counter++;
        }
        
        return $username;
    }
    
    /**
     * Impedir a entrada de contas inativas
     */
    public function block_inactive_user($user) {
        if ($user instanceof WP_User && self::is_inactive($user->ID) && !user_can($user, 'manage_options')) {
            return new WP_Error(
                'ql_user_inactive',
                __('Esta conta está inativa, porque ainda não está ligada a uma conta ativa do Moodle. Entre com a sua conta do Moodle ou fale com a administração.', 'quilombo-lab')
            );
        }
        
        return $user;
    }
    
    /**
     * Sem recuperação de senha nem senhas de aplicativo para contas inativas
     */
    public function deny_if_inactive($allowed, $user) {
        $user_id = $user instanceof WP_User ? $user->ID : (int) $user;
        return self::is_inactive($user_id) ? false : $allowed;
    }
    
    /**
     * Login unificado - sincronizar sessão
     */
    public function on_user_login($user_login, $user) {
        do_action('ql_user_unified_login', $user);
    }
    
    /**
     * Logout unificado
     */
    public function on_user_logout() {
        do_action('ql_user_unified_logout');
    }
    
    /**
     * Rotina: acertar as contas ligadas ao Moodle e tentar de novo as que ainda não têm vínculo
     */
    public function scheduled_user_sync() {
        global $wpdb;
        
        if (!$wpdb->get_var("SELECT GET_LOCK('ql_moodle_users', 0)")) {
            return;
        }
        
        $push = QL_Moodle_Push::get_instance();
        $push->start_report();
        
        try {
            $push->process_account_suspensions();
            
            $moodle_users = array_column(QL_Moodle_Integration::get_instance()->get_all_users(), null, 'id');
            $links = $wpdb->get_results("SELECT wp_user_id, moodle_user_id FROM {$wpdb->prefix}ql_user_mappings WHERE moodle_user_id > 0");
            
            foreach ($links as $link) {
                $user = get_userdata($link->wp_user_id);
                if ($user && isset($moodle_users[$link->moodle_user_id])) {
                    $this->sync_profile($user, $moodle_users[$link->moodle_user_id]);
                }
            }
            
            $linked = array_column($links, 'wp_user_id');
            foreach (get_users(['meta_key' => self::INACTIVE_META, 'meta_compare' => 'EXISTS']) as $user) {
                if (!in_array((string) $user->ID, $linked, true)) {
                    $this->verify_user($user, true);
                }
            }
        } catch (Exception $e) {
            error_log('QL User Sync: ' . $e->getMessage());
            $push->add_note(__('Não foi possível consultar os usuários do Moodle', 'quilombo-lab'));
        } finally {
            $push->save_report('users');
            $wpdb->query("SELECT RELEASE_LOCK('ql_moodle_users')");
        }
    }
    
    /**
     * AJAX: Verificar todas as contas
     */
    public function ajax_sync_all_users() {
        check_ajax_referer('ql_admin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão insuficiente');
        }
        
        try {
            $results = $this->sync_all_users();
        } catch (Exception $e) {
            wp_send_json_error('Não foi possível consultar o Moodle: ' . $e->getMessage());
        }
        
        wp_send_json_success($results);
    }
    
    /**
     * AJAX: Verificar uma conta específica
     */
    public function ajax_force_user_sync() {
        check_ajax_referer('ql_admin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão insuficiente');
        }
        
        $user = get_userdata(intval($_POST['user_id'] ?? 0));
        if (!$user) {
            wp_send_json_error('Usuário não encontrado');
        }
        
        // Um administrador pediu: se a pessoa não existir no Moodle, pode ser criada
        update_user_meta($user->ID, self::CREATE_META, 1);
        $status = $this->verify_user($user, self::is_inactive($user->ID));
        wp_send_json_success(['status' => $status, 'message' => self::get_status_label($status)]);
    }
    
    /**
     * AJAX: Importar usuários do Moodle
     */
    public function ajax_import_moodle_users() {
        check_ajax_referer('ql_admin_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Permissão insuficiente');
        }
        
        try {
            $result = $this->import_users_from_moodle();
        } catch (Exception $e) {
            wp_send_json_error('Erro na importação: ' . $e->getMessage());
        }
        
        wp_send_json_success([
            'message' => sprintf(
                'Importação concluída! %d usuários importados, %d existentes ignorados. Total de usuários ativos no Moodle: %d',
                $result['imported'],
                $result['skipped'],
                $result['total_moodle_users']
            ),
            'data' => $result
        ]);
    }
    
    /**
     * Conta criada pelo SAML: completar nome e sobrenome com os dados do Moodle
     */
    public function filter_saml_user_creation($user_data) {
        $this->creating_from_moodle = true;
        
        $moodle_user = $this->find_moodle_user($user_data['user_email'] ?? '');
        if ($moodle_user) {
            $names = [
                'first_name' => $moodle_user['firstname'] ?? '',
                'last_name' => $moodle_user['lastname'] ?? '',
                'display_name' => trim(($moodle_user['firstname'] ?? '') . ' ' . ($moodle_user['lastname'] ?? ''))
            ];
            foreach ($names as $field => $value) {
                if (empty($user_data[$field]) && $value !== '') {
                    $user_data[$field] = $value;
                }
            }
        }
        
        return $user_data;
    }
    
    /**
     * Entrada pelo SAML: o login confirma a identidade, então a conta fica ativa e ligada ao Moodle
     */
    public function on_saml_user_authenticated($user) {
        $this->creating_from_moodle = false;
        delete_user_meta($user->ID, self::INACTIVE_META);
        
        $mapping = $this->get_user_mapping($user->ID);
        if ($mapping && $mapping->moodle_user_id) {
            return;
        }
        
        $moodle_user = $this->find_moodle_user($user->user_email);
        if ($moodle_user) {
            $this->link_user($user, $moodle_user['id'], 'saml_authenticated');
        }
    }
    
    /**
     * Buscar a pessoa pelo e-mail; null se não existir ou se o Moodle não responder (não pode impedir o login)
     */
    private function find_moodle_user($email) {
        if ($email === '') {
            return null;
        }
        
        try {
            foreach (QL_Moodle_Integration::get_instance()->get_users_by_email($email) as $moodle_user) {
                if ($this->is_valid_moodle_user($moodle_user)) {
                    return $moodle_user;
                }
            }
        } catch (Exception $e) {
            error_log('QL User Sync: Erro ao consultar o Moodle no login SAML: ' . $e->getMessage());
        }
        
        return null;
    }
    
    /**
     * Texto da situação de uma conta
     */
    public static function get_status_label($status) {
        $labels = [
            'vinculado' => __('vinculado ao Moodle', 'quilombo-lab'),
            'sem_correspondente' => __('sem correspondente no Moodle', 'quilombo-lab'),
            'suspenso' => __('conta suspensa ou não confirmada no Moodle', 'quilombo-lab'),
            'sem_nome' => __('preencha nome e sobrenome para criar no Moodle', 'quilombo-lab'),
            'falha_ao_criar' => __('não foi possível criar no Moodle; nova tentativa em 15 minutos', 'quilombo-lab'),
            'nome_diferente' => __('e-mail existe no Moodle, mas o nome ou o sobrenome é diferente', 'quilombo-lab'),
            'ja_vinculado_a_outra_conta' => __('pessoa do Moodle já vinculada a outra conta', 'quilombo-lab'),
            'nao_verificado' => __('aguardando resposta do Moodle', 'quilombo-lab')
        ];
        
        return $labels[$status] ?? $status;
    }
    
    /**
     * Ação "Ligar ao Moodle" para contas sem vínculo
     */
    public function add_row_action($actions, $user) {
        $mapping = $this->get_user_mapping($user->ID);
        if (current_user_can('manage_options') && (!$mapping || !$mapping->moodle_user_id)) {
            $url = wp_nonce_url(admin_url('admin-post.php?action=ql_link_user&user_id=' . $user->ID), 'ql_link_user_' . $user->ID);
            $actions['ql_moodle'] = '<a href="' . esc_url($url) . '">' . esc_html__('Ligar ao Moodle', 'quilombo-lab') . '</a>';
        }
        return $actions;
    }
    
    public function handle_row_action() {
        $user = get_userdata(absint($_GET['user_id'] ?? 0));
        if (!$user || !current_user_can('manage_options')) {
            wp_die(__('Permissões insuficientes', 'quilombo-lab'), 403);
        }
        check_admin_referer('ql_link_user_' . $user->ID);
        
        update_user_meta($user->ID, self::CREATE_META, 1);
        $this->verify_user($user, self::is_inactive($user->ID));
        
        wp_safe_redirect(admin_url('users.php'));
        exit;
    }
    
    /**
     * Coluna "Moodle" na lista de usuários
     */
    public function add_users_column($columns) {
        $columns['ql_moodle'] = __('Moodle', 'quilombo-lab');
        return $columns;
    }
    
    public function render_users_column($output, $column, $user_id) {
        if ($column !== 'ql_moodle') {
            return $output;
        }
        
        if (self::is_inactive($user_id)) {
            $reason = self::get_status_label(get_user_meta($user_id, self::INACTIVE_META, true));
            return '<strong>' . esc_html__('Inativo', 'quilombo-lab') . '</strong>: ' . esc_html($reason);
        }
        
        $mapping = $this->get_user_mapping($user_id);
        return $mapping && $mapping->moodle_user_id
            ? esc_html__('Vinculado', 'quilombo-lab')
            : esc_html__('Sem vínculo', 'quilombo-lab');
    }
}
