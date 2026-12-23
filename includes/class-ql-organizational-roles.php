<?php
/**
 * Sistema de Papéis Organizativos do Quilombo Laboratório
 * 
 * Implementa os 6 papéis básicos do modelo organizativo:
 * - Participante (base)
 * - Guia (didático-pedagógico)
 * - Orientação (especialista)
 * - Operação (técnico-prático)
 * - Comunicação (informacional/midiático)
 * - Documentação (normativo/auditoria)
 * - Gestão (recursos/administrativo)
 * 
 * @package QuilomboLab
 * @since 1.2.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class QL_Organizational_Roles {
    
    /** As mudanças em andamento vêm do Moodle: não devolvê-las a ele */
    private $copying_from_moodle = false;
    
    private static $instance = null;
    
    /**
     * Definição dos papéis organizativos conforme modelo
     */
    const ORGANIZATIONAL_ROLES = [
        'participante' => [
            'label' => 'Participante',
            'description' => 'Pessoa inscrita que pode participar de trilhas e projetos',
            'capabilities' => [
                'ql_participate_trilhas',
                'ql_create_tasks_initial',
                'ql_comment_blog',
                'ql_view_collective_boards'
            ],
            'tasks' => ['Participação ativa', 'Aprendizagem colaborativa'],
            'actions' => ['Participar', 'Aprender', 'Contribuir', 'Interagir'],
            'color' => '#95a5a6',
            'icon' => 'dashicons-groups',
            'is_base' => true
        ],
        
        'guia' => [
            'label' => 'Guia',
            'description' => 'Responsável por guiar participantes em conteúdos, atividades e eventos',
            'capabilities' => [
                'ql_create_trilhas',
                'ql_manage_inscricoes',
                'ql_manage_circulos',
                'ql_admin_projeto_page',
                'ql_activate_projects',
                'ql_set_trilha_modality'
            ],
            'tasks' => ['Didático-pedagógicas'],
            'actions' => ['Guiar', 'Criar trilhas', 'Mediar', 'Explicar', 'Planejar', 'Organizar'],
            'color' => '#3498db',
            'icon' => 'dashicons-welcome-learn-more',
            'hierarchy_level' => 2
        ],
        
        'orientacao' => [
            'label' => 'Orientação',
            'description' => 'Especialista que orienta com conhecimento teórico/prático reconhecido',
            'capabilities' => [
                'ql_approve_trilhas',
                'ql_evaluate_activities', 
                'ql_assign_grades',
                'ql_manage_references',
                'ql_supervise_projects'
            ],
            'tasks' => ['Teóricas', 'Metodológicas', 'Corretivas', 'Instrutivas'],
            'actions' => ['Assessorar', 'Supervisionar', 'Certificar', 'Corrigir', 'Revisar', 'Aconselhar'],
            'color' => '#9b59b6',
            'icon' => 'dashicons-awards',
            'hierarchy_level' => 3,
            'requires_admin_permission' => true
        ],
        
        'operacao' => [
            'label' => 'Operação',
            'description' => 'Especialista técnico-prático para transformações materiais',
            'capabilities' => [
                'ql_execute_technical_tasks',
                'ql_manage_resources',
                'ql_handle_operations',
                'ql_technical_support'
            ],
            'tasks' => ['Técnicas', 'Práticas', 'Operacionais'],
            'actions' => ['Construir', 'Consertar', 'Instalar', 'Executar', 'Operar', 'Manter'],
            'color' => '#e67e22',
            'icon' => 'dashicons-admin-tools',
            'hierarchy_level' => 2
        ],
        
        'comunicacao' => [
            'label' => 'Comunicação',
            'description' => 'Responsável por comunicar e processar informações em todas as mídias',
            'capabilities' => [
                'ql_manage_communications',
                'ql_publish_content',
                'ql_edit_media',
                'ql_manage_blog_posts',
                'ql_public_relations'
            ],
            'tasks' => ['Informacionais', 'Midiáticas', 'Artísticas', 'Jornalísticas'],
            'actions' => ['Captar', 'Editar', 'Escrever', 'Gravar', 'Postar', 'Divulgar', 'Produzir'],
            'color' => '#1abc9c',
            'icon' => 'dashicons-megaphone',
            'hierarchy_level' => 2
        ],
        
        'documentacao' => [
            'label' => 'Documentação',
            'description' => 'Responsável por documentar ações e manter aspectos normativos',
            'capabilities' => [
                'ql_document_processes',
                'ql_audit_activities',
                'ql_manage_consultations',
                'ql_maintain_records',
                'ql_verify_compliance'
            ],
            'tasks' => ['Normativas', 'Técnicas', 'Metodológicas'],
            'actions' => ['Registrar', 'Auditar', 'Relatar', 'Verificar', 'Fiscalizar', 'Consultar'],
            'color' => '#34495e',
            'icon' => 'dashicons-media-document',
            'hierarchy_level' => 3,
            'requires_admin_permission' => true
        ],
        
        'gestao' => [
            'label' => 'Gestão',
            'description' => 'Responsável por gerir recursos e decisões administrativas/financeiras',
            'capabilities' => [
                'ql_manage_resources',
                'ql_financial_operations',
                'ql_make_launches_gc',
                'ql_effectuate_launches_gc',
                'ql_manage_bank_operations',
                'ql_administrative_decisions'
            ],
            'tasks' => ['Administrativas', 'Contábeis', 'Financeiras', 'Econômicas'],
            'actions' => ['Administrar', 'Pagar', 'Receber', 'Lançar', 'Analisar', 'Prestar contas'],
            'color' => '#e74c3c',
            'icon' => 'dashicons-businessman',
            'hierarchy_level' => 3,
            'requires_admin_permission' => true
        ]
    ];
    
    /**
     * Singleton pattern
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Constructor
     */
    private function __construct() {
        add_action('init', [$this, 'init']);
        add_action('ql_install_tables', [$this, 'maybe_create_roles_table']);
        add_action('ql_install_tables', [$this, 'retire_collective_roles'], 20);
        // Comentado: menu movido para QL_Admin sob menu Organização
        // add_action('admin_menu', [$this, 'add_admin_menu']);
        
        // Hooks para atribuição de papéis
        add_action('ql_assign_organizational_role', [$this, 'assign_role_to_user'], 10, 4);
        add_action('ql_remove_organizational_role', [$this, 'remove_role_from_user'], 10, 3);
        
        // AJAX handlers
        add_action('wp_ajax_ql_assign_role', [$this, 'ajax_assign_role']);
        add_action('wp_ajax_ql_remove_role', [$this, 'ajax_remove_role']);
        add_action('wp_ajax_ql_get_user_roles', [$this, 'ajax_get_user_roles']);
        
        // Hooks de usuário
        add_action('user_register', [$this, 'on_user_register']);
        add_action('profile_update', [$this, 'sync_user_capabilities']);
        
        // Antes de sincronizar com o Moodle
        add_action('ql_moodle_groups_sync', [$this, 'expire_roles'], 3);
    }
    
    /**
     * Inicialização
     */
    public function init() {
        // Registrar capabilities personalizadas
        $this->register_organizational_capabilities();
    }
    
    /**
     * Registrar capabilities organizativas no WordPress
     */
    public function register_organizational_capabilities() {
        $admin_role = get_role('administrator');
        if (!$admin_role) return;
        
        // Coletar todas as capabilities únicas
        $all_caps = [];
        foreach (self::ORGANIZATIONAL_ROLES as $role_data) {
            $all_caps = array_merge($all_caps, $role_data['capabilities']);
        }
        $all_caps = array_unique($all_caps);
        
        // Adicionar todas as capabilities para administradores
        foreach ($all_caps as $cap) {
            $admin_role->add_cap($cap);
        }
        
        // Capabilities básicas para usuários registrados
        $subscriber_role = get_role('subscriber');
        if ($subscriber_role) {
            foreach (self::ORGANIZATIONAL_ROLES['participante']['capabilities'] as $cap) {
                $subscriber_role->add_cap($cap);
            }
        }
    }
    
    /**
     * Criar tabela para relacionamentos de papéis organizativos
     */
    public function maybe_create_roles_table() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_user_organizational_roles';
        
        if ($wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name) {
            return; // Tabela já existe
        }
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            user_id bigint(20) NOT NULL,
            role_key varchar(50) NOT NULL,
            context_type varchar(50) NOT NULL DEFAULT 'global',
            context_id bigint(20) NULL,
            assigned_by bigint(20) NULL,
            assigned_at timestamp DEFAULT CURRENT_TIMESTAMP,
            expires_at timestamp NULL,
            is_active tinyint(1) DEFAULT 1,
            metadata longtext,
            PRIMARY KEY (id),
            UNIQUE KEY user_role_context (user_id, role_key, context_type, context_id),
            KEY user_id (user_id),
            KEY role_key (role_key),
            KEY context (context_type, context_id)
        ) $charset_collate;";
        
        dbDelta($sql);
        
        // Log da criação
        error_log("QL Organizational Roles: Tabela $table_name criada");
    }
    
    /**
     * O Moodle inteiro é a trilha do coletivo: a atribuição global feita nele determina os papéis globais do
     * WordPress e os do Projeto do Coletivo. Aqui há um só registro, que é cópia do Moodle.
     */
    public static function normalize_context($context_type, $context_id) {
        if ($context_type === 'global' || ($context_type === 'project' && QL_Public::is_collective_project($context_id))) {
            return ['global', null];
        }
        return [$context_type, $context_id === null ? null : (int) $context_id];
    }
    
    /**
     * Na atualização: papéis antes guardados no Projeto do Coletivo deixam de valer. Valem os globais do Moodle.
     */
    public function retire_collective_roles() {
        global $wpdb;
        $wpdb->query("UPDATE {$wpdb->prefix}ql_user_organizational_roles SET is_active = 0
            WHERE context_type = 'project' AND context_id IN (SELECT id FROM {$wpdb->prefix}ql_projects WHERE is_coletivo = 1)");
    }
    
    /**
     * Papel global dado ou retirado no WordPress: vale só se o Moodle aceitar. Participante não é atribuído.
     */
    private function apply_in_moodle($user_id, $role_key, $context_type, $give) {
        if ($context_type !== 'global' || $role_key === 'participante' || $this->copying_from_moodle) {
            return true;
        }
        $result = QL_Moodle_Push::get_instance()->change_global_role($user_id, $role_key, $give);
        if (is_wp_error($result)) {
            set_transient('ql_global_role_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS);
        }
        return $result;
    }
    
    /**
     * Deixar os papéis globais iguais às atribuições do Moodle inteiro.
     *
     * $in_moodle: [ID do usuário WordPress => [papel => dados do papel no Moodle]], com todas as pessoas que têm papel.
     */
    public function copy_global_roles($in_moodle) {
        global $wpdb;
        
        $result = ['imported' => 0, 'removed' => 0];
        $active = [];
        foreach ($wpdb->get_results(
            "SELECT user_id, role_key FROM {$wpdb->prefix}ql_user_organizational_roles
             WHERE context_type = 'global' AND role_key <> 'participante' AND is_active = 1"
        ) as $row) {
            $active[(int) $row->user_id][$row->role_key] = true;
        }
        
        $this->copying_from_moodle = true;
        try {
            foreach ($in_moodle as $user_id => $roles) {
                foreach (array_diff_key($roles, $active[$user_id] ?? []) as $role_key => $info) {
                    if (!is_wp_error($this->import_role_from_moodle($user_id, $role_key, 'global', null, $info))) {
                        $result['imported']++;
                    }
                }
            }
            foreach ($active as $user_id => $roles) {
                foreach (array_diff_key($roles, $in_moodle[$user_id] ?? []) as $role_key => $unused) {
                    $this->remove_role_from_user($user_id, $role_key);
                    $result['removed']++;
                }
            }
        } finally {
            $this->copying_from_moodle = false;
        }
        return $result;
    }
    
    /**
     * Condição SQL de um contexto já normalizado
     */
    public static function get_context_sql($context_type, $context_id) {
        global $wpdb;
        return $context_id === null
            ? $wpdb->prepare('context_type = %s AND context_id IS NULL', $context_type)
            : $wpdb->prepare('context_type = %s AND context_id = %d', $context_type, $context_id);
    }
    
    /**
     * Atribuir papel organizativo a usuário
     */
    public function assign_role_to_user($user_id, $role_key, $context_type = 'global', $context_id = null) {
        global $wpdb;
        
        // Validar papel
        if (!isset(self::ORGANIZATIONAL_ROLES[$role_key])) {
            return new WP_Error('invalid_role', 'Papel organizativo inválido');
        }
        
        $role_data = self::ORGANIZATIONAL_ROLES[$role_key];
        
        // Verificar permissões se necessário
        if (!$this->copying_from_moodle && !empty($role_data['requires_admin_permission'])) {
            if (!current_user_can('manage_options')) {
                return new WP_Error('insufficient_permissions', 'Permissões insuficientes para atribuir este papel');
            }
        }
        
        [$context_type, $context_id] = self::normalize_context($context_type, $context_id);
        
        $in_moodle = $this->apply_in_moodle($user_id, $role_key, $context_type, true);
        if (is_wp_error($in_moodle)) {
            return $in_moodle;
        }
        
        // Inserir/atualizar relacionamento
        $table_name = $wpdb->prefix . 'ql_user_organizational_roles';
        if ($context_id === null) {
            // A chave única não considera iguais as linhas sem contexto
            $wpdb->delete($table_name, ['user_id' => $user_id, 'role_key' => $role_key, 'context_type' => $context_type, 'context_id' => null]);
        }
        
        $result = $wpdb->replace(
            $table_name,
            [
                'user_id' => $user_id,
                'role_key' => $role_key,
                'context_type' => $context_type,
                'context_id' => $context_id,
                'assigned_by' => get_current_user_id(),
                'is_active' => 1
            ],
            ['%d', '%s', '%s', '%d', '%d', '%d']
        );
        
        if ($result === false) {
            return new WP_Error('db_error', 'Erro ao salvar papel no banco');
        }
        
        // Aplicar capabilities ao usuário
        $this->sync_user_capabilities($user_id);
        
        // Disparar hook
        do_action('ql_organizational_role_assigned', $user_id, $role_key, $context_type, $context_id);
        
        return true;
    }
    
    /**
     * Remover papel organizativo de usuário
     */
    public function remove_role_from_user($user_id, $role_key, $context_type = 'global', $context_id = null) {
        global $wpdb;
        
        [$context_type, $context_id] = self::normalize_context($context_type, $context_id);
        $table_name = $wpdb->prefix . 'ql_user_organizational_roles';
        
        if (is_wp_error($this->apply_in_moodle($user_id, $role_key, $context_type, false))) {
            return false;
        }
        
        // Marcar como inativo ao invés de deletar (auditoria)
        $result = $wpdb->update(
            $table_name,
            ['is_active' => 0],
            [
                'user_id' => $user_id,
                'role_key' => $role_key,
                'context_type' => $context_type,
                'context_id' => $context_id
            ],
            ['%d'],
            ['%d', '%s', '%s', '%d']
        );
        
        // Remover capabilities (recalcular baseado nos papéis restantes)
        $this->sync_user_capabilities($user_id);
        
        // Disparar hook
        do_action('ql_organizational_role_removed', $user_id, $role_key, $context_type, $context_id);
        
        return $result !== false;
    }
    
    /**
     * Sincronizar capabilities de um usuário baseado em seus papéis ativos
     */
    public function sync_user_capabilities($user_id) {
        global $wpdb;
        
        $user = get_user_by('id', $user_id);
        if (!$user) return;
        
        // O papel em um projeto vale só nele. No site valem os papéis globais, que são os do coletivo.
        $active_roles = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT role_key FROM {$wpdb->prefix}ql_user_organizational_roles 
             WHERE user_id = %d AND is_active = 1 AND context_type = 'global'",
            $user_id
        ));
        
        // Capabilities básicas de participante para todos os usuários cadastrados
        $active_roles[] = 'participante';
        
        $granted = [];
        foreach (self::ORGANIZATIONAL_ROLES as $role_key => $role_data) {
            if (in_array($role_key, $active_roles, true)) {
                $granted = array_merge($granted, $role_data['capabilities']);
            }
        }
        
        // Gravar só as diferenças, sempre no mesmo objeto: outro WP_User sobrescreveria estas mudanças
        foreach (self::ORGANIZATIONAL_ROLES as $role_data) {
            foreach ($role_data['capabilities'] as $cap) {
                if (in_array($cap, $granted, true)) {
                    if (empty($user->caps[$cap])) {
                        $user->add_cap($cap);
                    }
                } elseif (isset($user->caps[$cap])) {
                    $user->remove_cap($cap);
                }
            }
        }
    }
    
    /**
     * Rotina: retirar os papéis com prazo vencido e acertar as permissões no site
     */
    public function expire_roles() {
        global $wpdb;
        
        $table = $wpdb->prefix . 'ql_user_organizational_roles';
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT user_id, role_key, context_type, context_id FROM {$table} WHERE is_active = 1 AND expires_at < %s",
            current_time('mysql')
        )) as $row) {
            $this->remove_role_from_user($row->user_id, $row->role_key, $row->context_type, $row->context_id);
        }
        
        foreach ($wpdb->get_col("SELECT DISTINCT user_id FROM {$table}") as $user_id) {
            $this->sync_user_capabilities($user_id);
        }
    }
    
    
    /**
     * Hook quando usuário se registra - atribuir papel de participante
     */
    public function on_user_register($user_id) {
        // Todo novo usuário começa como participante
        $this->assign_role_to_user($user_id, 'participante', 'global', null);
        
        // Se for o primeiro usuário, torná-lo gestor do coletivo
        $user_count = count_users();
        if ($user_count['total_users'] <= 1) {
            $this->assign_role_to_user($user_id, 'gestao', 'coletivo', 1);
            $this->assign_role_to_user($user_id, 'guia', 'coletivo', 1);
        }
    }
    
    /**
     * Obter papéis organizativos de um usuário
     */
    public function get_user_roles($user_id, $context_type = null, $context_id = null) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_user_organizational_roles';
        if ($context_type) {
            [$context_type, $context_id] = self::normalize_context($context_type, $context_id);
        }
        $where_conditions = ["user_id = %d", "is_active = 1"];
        $where_values = [$user_id];
        
        if ($context_type) {
            $where_conditions[] = "context_type = %s";
            $where_values[] = $context_type;
        }
        
        if ($context_id) {
            $where_conditions[] = "context_id = %d";
            $where_values[] = $context_id;
        }
        
        $where_clause = implode(' AND ', $where_conditions);
        
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT role_key, context_type, context_id, assigned_at 
             FROM $table_name 
             WHERE $where_clause 
             ORDER BY assigned_at DESC",
            $where_values
        ));
        
        return $results;
    }
    
    /**
     * Verificar se usuário tem papel específico
     */
    public function user_has_role($user_id, $role_key, $context_type = 'global', $context_id = null) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_user_organizational_roles';
        
        [$context_type, $context_id] = self::normalize_context($context_type, $context_id);
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name 
             WHERE user_id = %d AND role_key = %s AND context_type = %s 
             AND (context_id = %d OR context_id IS NULL) AND is_active = 1",
            $user_id, $role_key, $context_type, $context_id
        ));
        
        return $count > 0;
    }
    
    /**
     * Obter usuários com papel específico
     */
    public function get_users_with_role($role_key, $context_type = 'global', $context_id = null) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_user_organizational_roles';
        
        $query = "
            SELECT u.*, r.assigned_at, r.context_type, r.context_id
            FROM {$wpdb->users} u
            INNER JOIN $table_name r ON u.ID = r.user_id
            WHERE r.role_key = %s AND r.context_type = %s AND r.is_active = 1
        ";
        
        $values = [$role_key, $context_type];
        
        if ($context_id) {
            $query .= " AND r.context_id = %d";
            $values[] = $context_id;
        }
        
        $query .= " ORDER BY r.assigned_at DESC";
        
        return $wpdb->get_results($wpdb->prepare($query, $values));
    }
    
    /**
     * Adicionar menu administrativo
     */
    public function add_admin_menu() {
        add_submenu_page(
            'quilombo-lab',
            'Papéis Organizativos',
            'Papéis Organizativos',
            'manage_options',
            'ql-organizational-roles',
            [$this, 'admin_page']
        );
    }
    
    /**
     * Página administrativa
     */
    public function admin_page() {
        if (isset($_POST['assign_role']) && current_user_can('manage_options') && wp_verify_nonce($_POST['_wpnonce'], 'ql_assign_role')) {
            $user_id = intval($_POST['user_id']);
            $role_key = sanitize_text_field($_POST['role_key']);
            $context_type = sanitize_text_field($_POST['context_type']);
            $context_id = !empty($_POST['context_id']) ? intval($_POST['context_id']) : null;
            
            $result = $this->assign_role_to_user($user_id, $role_key, $context_type, $context_id);
            
            if (is_wp_error($result)) {
                echo '<div class="notice notice-error"><p>Erro: ' . $result->get_error_message() . '</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>Papel atribuído com sucesso!</p></div>';
            }
        }
        
        include QL_PLUGIN_PATH . 'templates/admin-organizational-roles.php';
    }
    
    /**
     * AJAX - Atribuir papel
     */
    public function ajax_assign_role() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissões insuficientes'], 403);
        }
        
        $user_id = intval($_POST['user_id']);
        $role_key = sanitize_text_field($_POST['role_key']);
        $context_type = sanitize_text_field($_POST['context_type']);
        $context_id = !empty($_POST['context_id']) ? intval($_POST['context_id']) : null;
        
        $result = $this->assign_role_to_user($user_id, $role_key, $context_type, $context_id);
        
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        } else {
            wp_send_json_success(['message' => 'Papel atribuído com sucesso']);
        }
    }
    
    /**
     * AJAX - Remover papel
     */
    public function ajax_remove_role() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissões insuficientes'], 403);
        }
        
        $user_id = intval($_POST['user_id']);
        $role_key = sanitize_text_field($_POST['role_key']);
        $context_type = sanitize_text_field($_POST['context_type']);
        $context_id = !empty($_POST['context_id']) ? intval($_POST['context_id']) : null;
        
        $result = $this->remove_role_from_user($user_id, $role_key, $context_type, $context_id);
        
        if ($result) {
            wp_send_json_success(['message' => 'Papel removido com sucesso']);
        } else {
            wp_send_json_error(['message' => 'Erro ao remover papel']);
        }
    }
    
    /**
     * AJAX - Obter papéis do usuário
     */
    public function ajax_get_user_roles() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (intval($_POST['user_id'] ?? 0) !== get_current_user_id() && !current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissões insuficientes'], 403);
        }
        
        $user_id = intval($_POST['user_id']);
        $roles = $this->get_user_roles($user_id);
        
        wp_send_json_success(['roles' => $roles]);
    }
    
    /**
     * Obter definições de papéis
     */
    public static function get_role_definitions() {
        return self::ORGANIZATIONAL_ROLES;
    }
    
    /**
     * Obter papéis hierárquicos de um usuário
     */
    public function get_user_hierarchy($user_id) {
        $user_roles = $this->get_user_roles($user_id);
        
        $hierarchy = [];
        foreach ($user_roles as $role_assignment) {
            $role_key = $role_assignment->role_key;
            $role_data = self::ORGANIZATIONAL_ROLES[$role_key];
            
            $hierarchy[] = [
                'role_key' => $role_key,
                'label' => $role_data['label'],
                'level' => $role_data['hierarchy_level'] ?? 1,
                'context' => $role_assignment->context_type,
                'context_id' => $role_assignment->context_id
            ];
        }
        
        // Ordenar por nível hierárquico (maior = mais poder)
        usort($hierarchy, function($a, $b) {
            return $b['level'] - $a['level'];
        });
        
        return $hierarchy;
    }
    
    /**
     * Verificar se usuário pode atribuir papel a outro usuário
     */
    public function can_assign_role($assigner_id, $target_role_key, $context_type = 'global') {
        // Administradores podem tudo
        if (user_can($assigner_id, 'manage_options')) {
            return true;
        }
        
        // Verificar hierarquia
        $assigner_hierarchy = $this->get_user_hierarchy($assigner_id);
        if (empty($assigner_hierarchy)) {
            return false;
        }
        
        $target_role_level = self::ORGANIZATIONAL_ROLES[$target_role_key]['hierarchy_level'] ?? 1;
        $max_assigner_level = $assigner_hierarchy[0]['level'];
        
        // Só pode atribuir papéis de nível inferior
        return $max_assigner_level > $target_role_level;
    }
    
    /**
     * Verificar se integração com Moodle está ativa para papéis
     */
    public function is_moodle_integration_active() {
        $moodle_config = get_option('ql_moodle_roles_config', []);
        return !empty($moodle_config);
    }
    
    /**
     * Verificar se papel está disponível no Moodle
     */
    public function is_role_available_in_moodle($role_key) {
        $moodle_config = get_option('ql_moodle_roles_config', []);
        return isset($moodle_config[$role_key]) && $moodle_config[$role_key]['exists_in_moodle'];
    }
    
    /**
     * Obter status de integração de um papel
     */
    public function get_role_integration_status($role_key) {
        if (!$this->is_moodle_integration_active()) {
            return 'wordpress_only';
        }
        
        if ($this->is_role_available_in_moodle($role_key)) {
            return 'moodle_sync';
        }
        
        return 'wordpress_fallback';
    }
    
    /**
     * Atribuir papel com consideração à integração Moodle
     */
    public function assign_role_with_integration($user_id, $role_key, $context_type = 'global', $context_id = null) {
        $status = $this->get_role_integration_status($role_key);
        
        // Para papéis que devem ser gerenciados pelo Moodle, não permitir atribuição direta no QL
        // (com o envio ligado, o papel dado aqui vai para a trilha)
        if ($status === 'moodle_sync' && $context_type === 'project' && !QL_Moodle_Push::is_enabled()) {
            return new WP_Error('moodle_managed', 
                "O papel '{$role_key}' é gerenciado pelo Moodle. Use a trilha do Moodle para atribuir este papel.");
        }
        
        // Atribuir papel no sistema QL (WordPress)
        $result = $this->assign_role_to_user($user_id, $role_key, $context_type, $context_id);
        
        if (is_wp_error($result)) {
            return $result;
        }
        
        switch ($status) {
            case 'moodle_sync':
                error_log("QL Roles: Papel '{$role_key}' gerenciado pelo Moodle (não deveria ser atribuído diretamente)");
                break;
                
            case 'wordpress_fallback':
                error_log("QL Roles: Papel '{$role_key}' não existe no Moodle, usando apenas permissões WordPress");
                break;
                
            case 'wordpress_only':
                error_log("QL Roles: Integração Moodle não ativa, usando apenas permissões WordPress");
                break;
        }
        
        return $result;
    }
    
    /**
     * Verificar se papel pode ser atribuído diretamente no QL
     */
    public function can_assign_role_directly($role_key, $context_type = 'global') {
        // Papéis globais sempre podem ser atribuídos diretamente
        if ($context_type === 'global') {
            return true;
        }
        
        // Para contexto de projeto, verificar se é gerenciado pelo Moodle
        $status = $this->get_role_integration_status($role_key);
        
        return $status !== 'moodle_sync' || QL_Moodle_Push::is_enabled();
    }
    
    /**
     * Obter fonte de autoridade para um papel
     */
    public function get_role_authority_source($role_key, $context_type = 'global') {
        if ($context_type === 'global') {
            return 'wordpress';
        }
        
        $status = $this->get_role_integration_status($role_key);
        
        switch ($status) {
            case 'moodle_sync':
                return 'moodle';
            case 'wordpress_fallback':
            case 'wordpress_only':
                return 'wordpress';
            default:
                return 'unknown';
        }
    }
    
    /**
     * Importar papel do Moodle (usado pela integração)
     */
    public function import_role_from_moodle($user_id, $role_key, $context_type, $context_id, $source_info = []) {
        // Este método é usado pela integração Moodle para importar papéis
        $result = $this->assign_role_to_user($user_id, $role_key, $context_type, $context_id);
        
        if (!is_wp_error($result)) {
            // Adicionar metadados sobre a origem Moodle
            global $wpdb;
            [$context_type, $context_id] = self::normalize_context($context_type, $context_id);
            $table_name = $wpdb->prefix . 'ql_user_organizational_roles';
            
            $metadata = json_encode([
                'source' => 'moodle_import',
                'imported_at' => current_time('mysql'),
                'moodle_info' => $source_info
            ]);
            
            $wpdb->update(
                $table_name,
                ['metadata' => $metadata],
                [
                    'user_id' => $user_id,
                    'role_key' => $role_key,
                    'context_type' => $context_type,
                    'context_id' => $context_id
                ],
                ['%s'],
                ['%d', '%s', '%s', '%d']
            );
            
            error_log("QL Roles: Papel '{$role_key}' importado do Moodle para usuário {$user_id}");
        }
        
        return $result;
    }
    
    /**
     * Obter configuração de papéis para interface administrativa
     */
    public function get_roles_config_for_admin() {
        $roles_config = [];
        $moodle_config = get_option('ql_moodle_roles_config', []);
        $integration_active = $this->is_moodle_integration_active();
        
        foreach (self::ORGANIZATIONAL_ROLES as $role_key => $role_data) {
            $roles_config[$role_key] = [
                'role_data' => $role_data,
                'integration_active' => $integration_active,
                'status' => $this->get_role_integration_status($role_key),
                'moodle_info' => $moodle_config[$role_key] ?? null
            ];
        }
        
        return $roles_config;
    }
}