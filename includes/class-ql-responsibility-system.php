<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sistema Radicular de Responsabilidades do Quilombo Laboratório
 * 
 * Gerencia a distribuição não-hierárquica de responsabilidades entre pessoas e instâncias
 */
class QL_Responsibility_System {
    
    private static $instance = null;
    
    /**
     * 6 Responsabilidades básicas do modelo organizativo
     */
    const RESPONSIBILITIES = [
        'guia' => [
            'label' => 'Guia',
            'description' => 'Responsável por guiar os demais participantes em conteúdos, atividades e eventos',
            'tasks' => ['Didático-pedagógicas'],
            'actions' => ['Guiar', 'Criar trilhas', 'Mediar', 'Explicar', 'Planejar', 'Organizar'],
            'color' => '#3498db',
            'icon' => 'dashicons-welcome-learn-more'
        ],
        'orientacao' => [
            'label' => 'Orientação',
            'description' => 'Responsável por orientar e propor referências, metodologias e boas práticas',
            'tasks' => ['Teóricas', 'Metodológicas', 'Corretivas', 'Instrutivas'],
            'actions' => ['Assessorar', 'Supervisionar', 'Certificar', 'Corrigir', 'Revisar', 'Aconselhar'],
            'color' => '#9b59b6',
            'icon' => 'dashicons-book-alt'
        ],
        'operacao' => [
            'label' => 'Operação',
            'description' => 'Responsável por executar ações que envolvem transformação material',
            'tasks' => ['Técnicas', 'Práticas', 'Operacionais'],
            'actions' => ['Construir', 'Consertar', 'Limpar', 'Transportar', 'Cozinhar', 'Instalar'],
            'color' => '#e74c3c',
            'icon' => 'dashicons-admin-tools'
        ],
        'comunicacao' => [
            'label' => 'Comunicação',
            'description' => 'Responsável por comunicar e registrar informações entre pessoas e instâncias',
            'tasks' => ['Informacionais', 'Midiáticas', 'Artísticas', 'Jornalísticas'],
            'actions' => ['Captar', 'Editar', 'Escrever', 'Gravar', 'Postar', 'Divulgar', 'Produzir'],
            'color' => '#f39c12',
            'icon' => 'dashicons-megaphone'
        ],
        'documentacao' => [
            'label' => 'Documentação',
            'description' => 'Responsável por documentar ações, mudanças e patrimônio do projeto',
            'tasks' => ['Normativas', 'Técnicas', 'Metodológicas'],
            'actions' => ['Registrar', 'Auditar', 'Relatar', 'Verificar', 'Fiscalizar', 'Consultar'],
            'color' => '#27ae60',
            'icon' => 'dashicons-media-document'
        ],
        'gestao' => [
            'label' => 'Gestão',
            'description' => 'Responsável por gerir recursos disponíveis e necessários',
            'tasks' => ['Administrativas', 'Contábeis', 'Financeiras', 'Econômicas'],
            'actions' => ['Captar recursos', 'Administrar', 'Prestar contas', 'Analisar', 'Consultar'],
            'color' => '#34495e',
            'icon' => 'dashicons-chart-line'
        ]
    ];
    
    /** Quem pode assumir responsabilidades, e como cada tipo é gravado. Pessoas têm papéis; comunidades não assumem no âmbito do coletivo */
    const ASSIGNEES = ['circulo' => 'circle', 'nucleo' => 'nucleus', 'assembleia' => 'assembly'];
    
    /** Instâncias que não respondem mais por nada. Uma assembleia encerrada é 'completed' */
    const CLOSED = "('archived', 'deleted', 'completed')";
    
    /** O último dia do prazo ainda conta. Leva a data de hoje */
    const IN_FORCE = "r.status = 'active' AND r.assignee_type <> 'person' AND (r.expires_at IS NULL OR r.expires_at >= %s)";
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('ql_install_tables', [$this, 'create_responsibility_tables']);
        add_action('admin_post_ql_responsibility', [$this, 'handle_form']);
        add_action('wp_ajax_ql_create_consultation', [$this, 'ajax_create_consultation']);
        add_action('wp_ajax_ql_vote_consultation', [$this, 'ajax_vote_consultation']);
    }
    
    /**
     * Criar as tabelas de consultas e decisões. A das responsabilidades está em QL_Database
     */
    public function create_responsibility_tables() {
        global $wpdb;
        
        $charset_collate = $wpdb->get_charset_collate();
        
        // Tabela de consultas para decisões
        $consultations_table = $wpdb->prefix . 'ql_consultations';
        $sql2 = "CREATE TABLE $consultations_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            title varchar(255) NOT NULL,
            description text NOT NULL,
            created_by mediumint(9) NOT NULL,
            target_instances text NOT NULL COMMENT 'JSON array de instâncias que devem ser consultadas',
            action_proposed text NOT NULL COMMENT 'Descrição da ação proposta',
            consultation_type enum('decision', 'information', 'feedback') DEFAULT 'decision',
            start_date datetime DEFAULT CURRENT_TIMESTAMP,
            end_date datetime NULL,
            status enum('open', 'closed', 'approved', 'rejected') DEFAULT 'open',
            min_quorum int DEFAULT 50 COMMENT 'Percentual mínimo de participação',
            approval_threshold int DEFAULT 60 COMMENT 'Percentual mínimo para aprovação',
            metadata text COMMENT 'JSON com dados específicos da consulta',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY created_by (created_by),
            KEY status (status),
            KEY dates (start_date, end_date)
        ) $charset_collate;";
        
        // Tabela de votos nas consultas
        $consultation_votes_table = $wpdb->prefix . 'ql_consultation_votes';
        $sql3 = "CREATE TABLE $consultation_votes_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            consultation_id mediumint(9) NOT NULL,
            voter_id mediumint(9) NOT NULL,
            vote enum('approve', 'reject', 'abstain', 'needs_discussion') NOT NULL,
            comment text,
            vote_weight decimal(3,2) DEFAULT 1.00 COMMENT 'Peso do voto baseado no papel',
            voted_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY consultation_id (consultation_id),
            KEY voter_id (voter_id),
            UNIQUE KEY unique_vote (consultation_id, voter_id)
        ) $charset_collate;";
        
        // Tabela de decisões e consensos
        $decisions_table = $wpdb->prefix . 'ql_decisions';
        $sql4 = "CREATE TABLE $decisions_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            consultation_id mediumint(9) NULL,
            decision_type enum('consensus', 'consultation', 'autonomous', 'assembly') NOT NULL,
            title varchar(255) NOT NULL,
            description text NOT NULL,
            decided_by mediumint(9) NOT NULL,
            decision_result enum('approved', 'rejected', 'postponed') NOT NULL,
            implementation_status enum('pending', 'in_progress', 'completed', 'failed') DEFAULT 'pending',
            affected_instances text COMMENT 'JSON array de instâncias impactadas',
            implementation_deadline datetime NULL,
            decided_at datetime DEFAULT CURRENT_TIMESTAMP,
            metadata text COMMENT 'JSON com dados da decisão',
            PRIMARY KEY (id),
            KEY consultation_id (consultation_id),
            KEY decided_by (decided_by),
            KEY decision_type (decision_type),
            KEY implementation_status (implementation_status)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql2);
        dbDelta($sql3);
        dbDelta($sql4);
    }
    
    // ==================== Quem responde por quê ====================
    
    /**
     * As responsabilidades são de cada projeto. As do Projeto do Coletivo valem em todo o coletivo, e seu âmbito é 0.
     */
    public static function get_scope($project_id) {
        return $project_id && !QL_Public::is_collective_project($project_id) ? (int) $project_id : 0;
    }
    
    private static function in_scope($scope) {
        return $scope ? "(r.context_type = 'project' AND r.context_id = " . (int) $scope . ')' : "r.context_type = 'global'";
    }
    
    /**
     * Instâncias em uso que podem assumir responsabilidades: em um projeto, só as dele
     */
    public static function get_assignable_instances($scope = 0) {
        global $wpdb;
        return array_column($wpdb->get_results(
            "SELECT id, type, name, project_id FROM {$wpdb->prefix}ql_instances
             WHERE type IN ('" . implode("', '", array_keys(self::ASSIGNEES)) . "') AND status NOT IN " . self::CLOSED . "
             " . ($scope ? 'AND project_id = ' . (int) $scope : '') . " ORDER BY type, name"
        ), null, 'id');
    }
    
    /** As que podem ter decidido uma atribuição: inclusive as encerradas, menos as de trilhas que ainda não começaram */
    public static function get_assemblies() {
        global $wpdb;
        return array_column($wpdb->get_results(
            "SELECT id, type, name, status FROM {$wpdb->prefix}ql_instances
             WHERE type = 'assembleia' AND status NOT IN ('archived', 'deleted')
               AND NOT (status = 'scheduled' AND COALESCE(JSON_VALUE(metadata, '$.source'), '') = 'moodle_course') ORDER BY id DESC"
        ), null, 'id');
    }
    
    /** Em vigor, por ordem de atribuição. @param int|null $scope projeto, 0 para o coletivo ou null para todos */
    public static function get_active($scope = 0) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, i.name AS instance_name, i.type AS instance_type, i.project_id AS instance_project_id, a.name AS assembly_name
             FROM {$wpdb->prefix}ql_responsibilities r
             JOIN {$wpdb->prefix}ql_instances i ON i.id = r.assignee_id AND i.status NOT IN " . self::CLOSED . "
             LEFT JOIN {$wpdb->prefix}ql_instances a ON a.id = r.assembly_id
             WHERE " . self::IN_FORCE . ($scope === null ? '' : ' AND ' . self::in_scope($scope)) . "
             ORDER BY r.assigned_at, r.id",
            current_time('Y-m-d')
        ));
    }
    
    /** As que terminaram: por prazo, por decisão da instância, por transferência ou com a instância */
    public static function get_history($scope = 0, $limit = 50) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, COALESCE(i.name, u.display_name) AS instance_name, i.type AS instance_type
             FROM {$wpdb->prefix}ql_responsibilities r
             LEFT JOIN {$wpdb->prefix}ql_instances i ON i.id = r.assignee_id AND r.assignee_type <> 'person'
             LEFT JOIN {$wpdb->users} u ON u.ID = r.assignee_id AND r.assignee_type = 'person'
             WHERE " . self::in_scope($scope) . " AND (NOT (" . self::IN_FORCE . ") OR i.id IS NULL OR i.status IN " . self::CLOSED . ")
             ORDER BY COALESCE(r.ended_at, r.expires_at, r.assigned_at) DESC, r.id DESC LIMIT %d",
            current_time('Y-m-d'), $limit
        ));
    }
    
    // ==================== Ponto de partida: as pessoas que respondem até haver instância ====================
    
    /**
     * Única exceção à regra de que responsabilidades são de instâncias. No coletivo, a administração do site;
     * nos demais projetos, quem criou a trilha ou o projeto. Se não se sabe quem criou, ou se a pessoa saiu, a administração.
     * @return array user_id => objeto com user_id, name e email
     */
    public static function get_initial_people($project_id = 0) {
        global $wpdb;
        $scope = self::get_scope($project_id);
        $users = [];
        if ($scope) {
            $project = $wpdb->get_row($wpdb->prepare(
                "SELECT p.creator_id, p.owner_id, p.moodle_course_id FROM {$wpdb->prefix}ql_projects p WHERE p.id = %d", $scope
            ));
            // Nas trilhas do Moodle, owner_id é só a administração
            $creator_id = $project ? (int) ($project->creator_id ?: ($project->moodle_course_id ? 0 : $project->owner_id)) : 0;
            $user = $creator_id && !QL_User_Sync::is_inactive($creator_id) ? get_userdata($creator_id) : null;
            if ($user && (user_can($user, 'manage_options') || $wpdb->get_var($wpdb->prepare(
                "SELECT 1 FROM {$wpdb->prefix}ql_project_members WHERE project_id = %d AND user_id = %d LIMIT 1", $scope, $creator_id
            )))) {
                $users[] = $user;
            }
        }
        $people = [];
        foreach ($users ?: get_users(['role' => 'administrator', 'orderby' => 'display_name']) as $user) {
            if (!QL_User_Sync::is_inactive($user->ID)) {
                $people[$user->ID] = (object) ['user_id' => (int) $user->ID, 'name' => $user->display_name, 'email' => $user->user_email];
            }
        }
        return $people;
    }
    
    /**
     * Responsabilidades do projeto que nenhuma instância assumiu ainda, ou que ficaram sem instância:
     * seguem com quem responde inicialmente, para o projeto nunca ficar sem ninguém.
     */
    public static function get_initial_keys($project_id = 0) {
        $scope = self::get_scope($project_id);
        $taken = array_column(self::get_active($scope), 'responsibility_key');
        // Instância do projeto que já responde em todo o coletivo responde também nele
        foreach ($scope ? self::get_active() : [] as $item) {
            if ((int) $item->instance_project_id === $scope) {
                $taken[] = $item->responsibility_key;
            }
        }
        return array_values(array_diff(array_keys(self::RESPONSIBILITIES), $taken));
    }
    
    /** Responsabilidades que a pessoa ainda tem por ter criado o projeto ou, no coletivo, pela administração */
    public static function get_initial_of($user_id, $project_id = 0) {
        return isset(self::get_initial_people($project_id)[$user_id]) ? self::get_initial_keys($project_id) : [];
    }
    
    /**
     * Pessoas da instância e os papéis que exercem nela. As de um núcleo são também as dos círculos que o formam.
     * Valem os papéis globais e os do projeto do círculo.
     * @return array user_id => objeto com user_id, name, email e roles
     */
    public static function get_people($instance_id) {
        global $wpdb;
        $people = [];
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT m.user_id, u.display_name AS name, u.user_email AS email, r.role_key
             FROM {$wpdb->prefix}ql_instances i
             JOIN {$wpdb->prefix}ql_instances mi ON " . self::part_of('mi', 'i') . "
             JOIN {$wpdb->prefix}ql_instance_members m ON m.instance_id = mi.id AND m.status = 'active'
             JOIN {$wpdb->users} u ON u.ID = m.user_id
             LEFT JOIN {$wpdb->prefix}ql_user_organizational_roles r ON r.user_id = m.user_id AND " . self::role_applies('r', 'mi') . "
             WHERE i.id = %d AND i.status NOT IN " . self::CLOSED . " ORDER BY u.display_name",
            current_time('mysql'), $instance_id
        )) as $row) {
            if (QL_User_Sync::is_inactive($row->user_id)) {
                continue;
            }
            $people[$row->user_id] = $people[$row->user_id] ?? (object) [
                'user_id' => (int) $row->user_id, 'name' => $row->name, 'email' => $row->email, 'roles' => []
            ];
            if ($row->role_key) {
                $people[$row->user_id]->roles[] = $row->role_key;
            }
        }
        return $people;
    }
    
    /**
     * Responsabilidades que a pessoa exerce no projeto: as das instâncias dela em que tem o papel correspondente,
     * assumidas nele ou em todo o coletivo, e as iniciais. Sem projeto, as do coletivo.
     */
    public static function get_exercised($user_id, $project_id = 0) {
        global $wpdb;
        $scope = self::get_scope($project_id);
        $keys = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT r.responsibility_key
             FROM {$wpdb->prefix}ql_responsibilities r
             JOIN {$wpdb->prefix}ql_instances i ON i.id = r.assignee_id AND i.status NOT IN " . self::CLOSED . "
             JOIN {$wpdb->prefix}ql_instances mi ON " . self::part_of('mi', 'i') . "
             JOIN {$wpdb->prefix}ql_instance_members m ON m.instance_id = mi.id AND m.status = 'active' AND m.user_id = %d
             JOIN {$wpdb->prefix}ql_user_organizational_roles o ON o.user_id = m.user_id AND o.role_key = r.responsibility_key
                AND " . self::role_applies('o', 'mi') . "
             WHERE " . self::IN_FORCE . ' AND (' . self::in_scope(0) . ($scope ? ' OR ' . self::in_scope($scope) : '') . ')',
            $user_id, current_time('mysql'), current_time('Y-m-d')
        ));
        return array_values(array_unique(array_merge($keys, self::get_initial_of($user_id, $scope))));
    }
    
    public static function has_responsibility($user_id, $key, $project_id = 0) {
        return in_array($key, self::get_exercised($user_id, $project_id), true);
    }
    
    private static function part_of($part, $whole) {
        global $wpdb;
        return "{$part}.status NOT IN " . self::CLOSED . " AND ({$part}.id = {$whole}.id OR ({$whole}.type = 'nucleo' AND {$part}.type = 'circulo'
            AND ({$part}.parent_instance_id = {$whole}.id OR EXISTS (SELECT 1 FROM {$wpdb->prefix}ql_instance_relationships rel
                WHERE rel.parent_instance_id = {$whole}.id AND rel.child_instance_id = {$part}.id))))";
    }
    
    private static function role_applies($role, $instance) {
        return "{$role}.is_active = 1 AND ({$role}.expires_at IS NULL OR {$role}.expires_at > %s)
            AND ({$role}.context_type = 'global' OR ({$role}.context_type = 'project' AND {$role}.context_id = {$instance}.project_id))";
    }
    
    // ==================== Assumir, transferir e declinar ====================
    
    /** Que responsabilidades a pessoa pode atribuir: todas, a administração e quem exerce Gestão ou Documentação; as iniciais, quem as tem */
    public static function get_assignable_keys($user_id, $project_id = 0) {
        return user_can($user_id, 'manage_options') || array_intersect(['gestao', 'documentacao'], self::get_exercised($user_id, $project_id))
            ? array_keys(self::RESPONSIBILITIES)
            : self::get_initial_of($user_id, $project_id);
    }
    
    /** Transferir e declinar cabe também às pessoas da instância que têm o papel correspondente */
    public static function can_release($user_id, $responsibility) {
        if (in_array($responsibility->responsibility_key, self::get_assignable_keys($user_id, self::scope_of($responsibility)), true)) {
            return true;
        }
        $people = self::get_people($responsibility->assignee_id);
        return isset($people[$user_id]) && in_array($responsibility->responsibility_key, $people[$user_id]->roles, true);
    }
    
    private static function scope_of($responsibility) {
        return $responsibility->context_type === 'project' ? (int) $responsibility->context_id : 0;
    }
    
    /**
     * @param array $data project_id (vazio: todo o coletivo), expires_at (último dia, opcional), assembly_id e notes:
     *                    um dos dois diz de onde veio a decisão
     * @return int|WP_Error
     */
    public function assign($key, $instance_id, $data = []) {
        $scope = self::get_scope((int) ($data['project_id'] ?? 0));
        if (isset(self::RESPONSIBILITIES[$key]) && !in_array($key, self::get_assignable_keys(get_current_user_id(), $scope), true)) {
            return new WP_Error('insufficient_authority', __('Você não pode atribuir essa responsabilidade', 'quilombo-lab'));
        }
        return $this->insert($key, $instance_id, $data, $scope);
    }
    
    /**
     * Passar à instância, de uma vez, todas as que ainda estão com quem responde inicialmente
     * @return int|WP_Error quantas foram atribuídas
     */
    public function assign_all($instance_id, $data = []) {
        global $wpdb;
        $scope = self::get_scope((int) ($data['project_id'] ?? 0));
        $keys = array_intersect(self::get_initial_keys($scope), self::get_assignable_keys(get_current_user_id(), $scope));
        if (!$keys) {
            return new WP_Error('nothing_to_assign', __('Não há responsabilidades iniciais que você possa passar a uma instância', 'quilombo-lab'));
        }
        $ids = [];
        foreach ($keys as $key) {
            $id = $this->insert($key, $instance_id, $data, $scope);
            if (is_wp_error($id)) {
                // Todas ou nenhuma
                foreach ($ids as $done) {
                    $wpdb->delete($wpdb->prefix . 'ql_responsibilities', ['id' => $done]);
                }
                return $id;
            }
            $ids[] = $id;
        }
        return count($ids);
    }
    
    private function insert($key, $instance_id, $data, $scope) {
        global $wpdb;
        
        if (!isset(self::RESPONSIBILITIES[$key])) {
            return new WP_Error('invalid_responsibility', __('Escolha a responsabilidade', 'quilombo-lab'));
        }
        $instance = self::get_assignable_instances($scope)[$instance_id] ?? null;
        if (!$instance) {
            return new WP_Error('invalid_instance', $scope
                ? __('Escolha um círculo, um núcleo ou uma assembleia em uso neste projeto', 'quilombo-lab')
                : __('Responsabilidades são de círculos, núcleos e assembleias. Escolha uma instância em uso', 'quilombo-lab'));
        }
        foreach (self::get_active($scope) as $item) {
            if ((int) $item->assignee_id === (int) $instance_id && $item->responsibility_key === $key) {
                return new WP_Error('responsibility_exists', __('Essa instância já tem essa responsabilidade', 'quilombo-lab'));
            }
        }
        
        $until = trim((string) ($data['expires_at'] ?? ''));
        if ($until !== '') {
            $date = DateTime::createFromFormat('!Y-m-d', $until);
            if (!$date || $date->format('Y-m-d') !== $until || $until < current_time('Y-m-d')) {
                return new WP_Error('invalid_date', __('O prazo precisa ser uma data de hoje em diante', 'quilombo-lab'));
            }
        }
        $assembly_id = (int) ($data['assembly_id'] ?? 0);
        if ($assembly_id && !isset(self::get_assemblies()[$assembly_id])) {
            return new WP_Error('invalid_assembly', __('Assembleia não encontrada', 'quilombo-lab'));
        }
        $notes = sanitize_textarea_field($data['notes'] ?? '');
        if (!$assembly_id && $notes === '') {
            return new WP_Error('no_decision', __('Informe a assembleia que decidiu ou, se ela não está registrada, a data e a decisão nas observações', 'quilombo-lab'));
        }
        
        if (!$wpdb->insert($wpdb->prefix . 'ql_responsibilities', [
            'responsibility_key' => $key,
            'assignee_type' => self::ASSIGNEES[$instance->type],
            'assignee_id' => $instance_id,
            'context_type' => $scope ? 'project' : 'global',
            'context_id' => $scope ?: null,
            'assembly_id' => $assembly_id ?: null,
            'expires_at' => $until ?: null,
            'assigned_by' => get_current_user_id(),
            'assigned_at' => current_time('mysql'),
            'status' => 'active',
            'notes' => $notes
        ])) {
            return new WP_Error('db_error', __('Erro ao gravar a responsabilidade', 'quilombo-lab'));
        }
        
        $id = $wpdb->insert_id;
        do_action('ql_responsibility_assigned', $id, $key, self::ASSIGNEES[$instance->type], $instance_id);
        return $id;
    }
    
    /** @return object|WP_Error */
    private function get_to_release($id) {
        $responsibility = array_column(self::get_active(null), null, 'id')[$id] ?? null;
        if (!$responsibility) {
            return new WP_Error('responsibility_not_found', __('Essa responsabilidade não está mais em vigor', 'quilombo-lab'));
        }
        return self::can_release(get_current_user_id(), $responsibility)
            ? $responsibility
            : new WP_Error('cannot_transfer', __('Só quem exerce essa responsabilidade na instância, a Gestão, a Documentação ou a administração podem fazer isso', 'quilombo-lab'));
    }
    
    public function transfer($id, $instance_id, $data = []) {
        $current = $this->get_to_release($id);
        if (is_wp_error($current)) {
            return $current;
        }
        $new_id = $this->insert($current->responsibility_key, $instance_id, $data, self::scope_of($current));
        if (is_wp_error($new_id)) {
            return $new_id;
        }
        $this->end($id, 'transferred');
        do_action('ql_responsibility_transferred', $id, $new_id);
        return $new_id;
    }
    
    public function decline($id, $notes = '') {
        $current = $this->get_to_release($id);
        if (is_wp_error($current)) {
            return $current;
        }
        $notes = sanitize_textarea_field($notes);
        if ($notes === '') {
            return new WP_Error('no_reason', __('Informe o motivo nas observações', 'quilombo-lab'));
        }
        $this->end($id, 'declined', trim($current->notes . "\n" . $notes));
        do_action('ql_responsibility_declined', $id);
        return true;
    }
    
    private function end($id, $status, $notes = null) {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'ql_responsibilities', [
            'status' => $status, 'ended_at' => current_time('mysql'), 'ended_by' => get_current_user_id()
        ] + ($notes === null ? [] : ['notes' => $notes]), ['id' => $id]);
    }
    
    public function handle_form() {
        check_admin_referer('ql_responsibility');
        $data = wp_unslash($_POST);
        $op = sanitize_key($data['op'] ?? '');
        $id = (int) ($data['id'] ?? 0);
        $instance_id = (int) ($data['instance_id'] ?? 0);
        
        if ($op === 'assign') {
            $key = sanitize_key($data['responsibility_key'] ?? '');
            $result = $key === 'all' ? $this->assign_all($instance_id, $data) : $this->assign($key, $instance_id, $data);
        } elseif ($op === 'transfer') {
            $result = $this->transfer($id, $instance_id, $data);
        } else {
            $result = $this->decline($id, $data['notes'] ?? '');
        }
        
        $done = ['assign' => ($key ?? '') === 'all' ? __('Responsabilidades atribuídas.', 'quilombo-lab') : __('Responsabilidade atribuída.', 'quilombo-lab'), 'transfer' => __('Responsabilidade transferida.', 'quilombo-lab')];
        set_transient('ql_responsibility_' . get_current_user_id(), is_wp_error($result)
            ? ['error', $result->get_error_message()]
            : ['success', $done[$op] ?? __('A instância deixou a responsabilidade.', 'quilombo-lab')], 60);
        wp_safe_redirect(add_query_arg('projeto', (int) ($data['project_id'] ?? 0), admin_url('admin.php?page=quilombo-lab-responsibilities')));
        exit;
    }
    
    /**
     * Criar consulta para decisão
     */
    public function create_consultation($title, $description, $action_proposed, $target_instances, $consultation_type = 'decision', $options = []) {
        global $wpdb;
        
        $created_by = get_current_user_id();
        $consultations_table = $wpdb->prefix . 'ql_consultations';
        
        $data = [
            'title' => sanitize_text_field($title),
            'description' => sanitize_textarea_field($description),
            'created_by' => $created_by,
            'target_instances' => json_encode($target_instances),
            'action_proposed' => sanitize_textarea_field($action_proposed),
            'consultation_type' => $consultation_type,
            'end_date' => $options['end_date'] ?? null,
            'min_quorum' => intval($options['min_quorum'] ?? 50),
            'approval_threshold' => intval($options['approval_threshold'] ?? 60),
            'metadata' => json_encode($options['metadata'] ?? [])
        ];
        
        $result = $wpdb->insert($consultations_table, $data);
        
        if ($result === false) {
            return new WP_Error('db_error', 'Erro ao criar consulta');
        }
        
        $consultation_id = $wpdb->insert_id;
        
        // Criar post público automaticamente
        $this->create_consultation_post($consultation_id, $data);
        
        // Notificar instâncias envolvidas
        $this->notify_consultation_participants($consultation_id, $target_instances);
        
        // Disparar hook
        do_action('ql_consultation_created', $consultation_id, $target_instances);
        
        return $consultation_id;
    }
    
    /**
     * Votar em consulta
     */
    public function vote_consultation($consultation_id, $vote, $comment = '', $voter_id = null) {
        global $wpdb;
        
        // O formulário público usa os nomes à esquerda; a tabela, os da direita
        $form_votes = ['support' => 'approve', 'concern' => 'needs_discussion', 'block' => 'reject'];
        $vote = $form_votes[$vote] ?? $vote;
        if (!in_array($vote, ['approve', 'reject', 'abstain', 'needs_discussion'], true)) {
            return new WP_Error('invalid_vote', 'Tipo de voto inválido');
        }
        
        $voter_id = $voter_id ?: get_current_user_id();
        $votes_table = $wpdb->prefix . 'ql_consultation_votes';
        
        // Verificar se consulta existe e está aberta
        $consultations_table = $wpdb->prefix . 'ql_consultations';
        $consultation = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $consultations_table WHERE id = %d AND status = 'open'",
            $consultation_id
        ));
        
        if (!$consultation) {
            return new WP_Error('consultation_not_found', 'Consulta não encontrada ou não está aberta');
        }
        
        // Verificar se pessoa pode votar
        if (!$this->can_vote_consultation($voter_id, $consultation)) {
            return new WP_Error('cannot_vote', 'Não autorizado a votar nesta consulta');
        }
        
        // Calcular peso do voto baseado no papel
        $vote_weight = $this->calculate_vote_weight($voter_id, $consultation);
        
        // Inserir ou atualizar voto
        $vote_data = [
            'consultation_id' => $consultation_id,
            'voter_id' => $voter_id,
            'vote' => $vote,
            'comment' => sanitize_textarea_field($comment),
            'vote_weight' => $vote_weight
        ];
        
        $existing_vote = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $votes_table WHERE consultation_id = %d AND voter_id = %d",
            $consultation_id, $voter_id
        ));
        
        if ($existing_vote) {
            $result = $wpdb->update(
                $votes_table,
                $vote_data,
                ['id' => $existing_vote],
                ['%d', '%d', '%s', '%s', '%f'],
                ['%d']
            );
        } else {
            $result = $wpdb->insert($votes_table, $vote_data);
        }
        
        if ($result === false) {
            return new WP_Error('db_error', 'Erro ao registrar voto');
        }
        
        // Verificar se consulta deve ser finalizada
        $this->check_consultation_completion($consultation_id);
        
        // Disparar hook
        do_action('ql_consultation_vote_cast', $consultation_id, $voter_id, $vote);
        
        return true;
    }
    
    /**
     * Verificar se pode votar em consulta
     */
    private function can_vote_consultation($user_id, $consultation) {
        $target_instances = json_decode($consultation->target_instances, true);
        
        // Verificar se pertence às instâncias consultadas
        foreach ($target_instances as $instance) {
            if ($this->user_belongs_to_instance($user_id, $instance['type'], $instance['id'])) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Calcular peso do voto baseado no papel
     */
    private function calculate_vote_weight($user_id, $consultation) {
        // Por padrão, todos os votos têm peso 1.0
        // Pode ser ajustado baseado em responsabilidades específicas
        return 1.0;
    }
    
    /**
     * Verificar se usuário pertence à instância
     */
    private function user_belongs_to_instance($user_id, $instance_type, $instance_id) {
        if (!class_exists('QL_Instances')) {
            return false;
        }
        
        $instances = QL_Instances::get_instance();
        $members = $instances->get_instance_members($instance_id);
        
        foreach ($members as $member) {
            if ($member->user_id == $user_id) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Verificar se consulta deve ser finalizada
     */
    private function check_consultation_completion($consultation_id) {
        global $wpdb;
        
        $consultations_table = $wpdb->prefix . 'ql_consultations';
        $votes_table = $wpdb->prefix . 'ql_consultation_votes';
        
        $consultation = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $consultations_table WHERE id = %d",
            $consultation_id
        ));
        
        if (!$consultation || $consultation->status !== 'open') {
            return;
        }
        
        // Contar votos
        $vote_stats = $wpdb->get_row($wpdb->prepare(
            "SELECT 
                COUNT(*) as total_votes,
                SUM(CASE WHEN vote = 'approve' THEN vote_weight ELSE 0 END) as approve_weight,
                SUM(CASE WHEN vote = 'reject' THEN vote_weight ELSE 0 END) as reject_weight,
                SUM(vote_weight) as total_weight
             FROM $votes_table WHERE consultation_id = %d",
            $consultation_id
        ));
        
        // Calcular total de participantes elegíveis
        $target_instances = json_decode($consultation->target_instances, true);
        $total_eligible = $this->count_eligible_participants($target_instances);
        
        if ($total_eligible == 0) return;
        
        $participation_rate = ($vote_stats->total_votes / $total_eligible) * 100;
        $approval_rate = $vote_stats->total_weight > 0 ? 
            ($vote_stats->approve_weight / $vote_stats->total_weight) * 100 : 0;
        
        $new_status = 'open';
        
        // Verificar se atingiu quórum e prazo
        $deadline_passed = $consultation->end_date && strtotime($consultation->end_date) < time();
        
        if ($participation_rate >= $consultation->min_quorum || $deadline_passed) {
            if ($approval_rate >= $consultation->approval_threshold) {
                $new_status = 'approved';
            } else {
                $new_status = 'rejected';
            }
        }
        
        if ($new_status !== 'open') {
            $wpdb->update(
                $consultations_table,
                ['status' => $new_status],
                ['id' => $consultation_id],
                ['%s'],
                ['%d']
            );
            
            // Criar registro de decisão
            $consultation->status = $new_status;
            $this->create_decision_record($consultation);
            
            // Disparar hook
            do_action('ql_consultation_completed', $consultation_id, $new_status);
        }
    }
    
    /**
     * Contar participantes elegíveis
     */
    private function count_eligible_participants($target_instances) {
        $total = 0;
        
        if (!class_exists('QL_Instances')) {
            return $total;
        }
        
        $instances = QL_Instances::get_instance();
        
        foreach ($target_instances as $instance) {
            $members = $instances->get_instance_members($instance['id']);
            $total += count($members);
        }
        
        return $total;
    }
    
    /**
     * Criar registro de decisão
     */
    private function create_decision_record($consultation) {
        global $wpdb;
        
        $decisions_table = $wpdb->prefix . 'ql_decisions';
        
        $result = $consultation->status === 'approved' ? 'approved' : 'rejected';
        
        $data = [
            'consultation_id' => $consultation->id,
            'decision_type' => 'consultation',
            'title' => $consultation->title,
            'description' => $consultation->description,
            'decided_by' => $consultation->created_by,
            'decision_result' => $result,
            'affected_instances' => $consultation->target_instances,
            'metadata' => json_encode([
                'consultation_type' => $consultation->consultation_type,
                'action_proposed' => $consultation->action_proposed
            ])
        ];
        
        $wpdb->insert($decisions_table, $data);
        
        $decision_id = $wpdb->insert_id;
        
        // Disparar hook
        do_action('ql_decision_created', $decision_id, $result);
        
        return $decision_id;
    }
    
    /**
     * Notificar participantes da consulta
     */
    private function notify_consultation_participants($consultation_id, $target_instances) {
        // Implementar notificações por email, dashboard, etc.
        do_action('ql_notify_consultation_participants', $consultation_id, $target_instances);
    }
    
    /**
     * Obter definições de responsabilidades
     */
    public static function get_responsibility_definitions() {
        return self::RESPONSIBILITIES;
    }
    
    /**
     * AJAX - Criar consulta
     */
    public function ajax_create_consultation() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options') && !current_user_can('ql_manage_consultations')) {
            wp_send_json_error(['message' => 'Permissões insuficientes'], 403);
        }
        
        $title = sanitize_text_field($_POST['title']);
        $description = sanitize_textarea_field($_POST['description']);
        $action_proposed = sanitize_textarea_field($_POST['action_proposed']);
        $target_instances = json_decode(stripslashes($_POST['target_instances']), true);
        $consultation_type = sanitize_text_field($_POST['consultation_type'] ?? 'decision');
        
        $options = [];
        if (!empty($_POST['end_date'])) {
            $options['end_date'] = sanitize_text_field($_POST['end_date']);
        }
        if (!empty($_POST['min_quorum'])) {
            $options['min_quorum'] = intval($_POST['min_quorum']);
        }
        if (!empty($_POST['approval_threshold'])) {
            $options['approval_threshold'] = intval($_POST['approval_threshold']);
        }
        
        $result = $this->create_consultation($title, $description, $action_proposed, $target_instances, $consultation_type, $options);
        
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        } else {
            wp_send_json_success(['message' => 'Consulta criada com sucesso', 'consultation_id' => $result]);
        }
    }
    
    /**
     * AJAX - Votar em consulta
     */
    public function ajax_vote_consultation() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        $consultation_id = intval($_POST['consultation_id']);
        $vote = sanitize_text_field($_POST['vote']);
        $comment = sanitize_textarea_field($_POST['comment'] ?? '');
        
        $result = $this->vote_consultation($consultation_id, $vote, $comment);
        
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        } else {
            wp_send_json_success(['message' => 'Voto registrado com sucesso']);
        }
    }
    
    /**
     * Criar post público para consulta com formulário de votação
     */
    private function create_consultation_post($consultation_id, $consultation_data) {
        global $wpdb;
        
        // Obter dados completos da consulta
        $consultation = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_consultations WHERE id = %d",
            $consultation_id
        ));
        
        if (!$consultation) {
            return false;
        }
        
        // Determinar categoria do projeto ou usar categoria padrão
        $project_category = $this->get_project_category_for_consultation($consultation);
        
        // Título do post
        $post_title = sprintf('Consulta: %s', $consultation->title);
        
        // Conteúdo do post
        $post_content = $this->generate_consultation_post_content($consultation);
        
        // Criar o post
        $post_data = [
            'post_title' => $post_title,
            'post_content' => $post_content,
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_author' => $consultation->created_by,
            'post_category' => $project_category ? [$project_category] : [get_option('default_category')]
        ];
        
        $post_id = wp_insert_post($post_data);
        
        if ($post_id && !is_wp_error($post_id)) {
            // Criar formulário Ninja Forms se disponível
            $form_id = $this->create_consultation_voting_form($consultation_id, $post_id);
            
            // Atualizar consulta com IDs do post e formulário
            $wpdb->update(
                $wpdb->prefix . 'ql_consultations',
                [
                    'post_id' => $post_id,
                    'form_id' => $form_id
                ],
                ['id' => $consultation_id]
            );
            
            // Adicionar metadados ao post
            update_post_meta($post_id, 'ql_consultation_id', $consultation_id);
            update_post_meta($post_id, 'ql_consultation_type', 'consultation');
            update_post_meta($post_id, 'ql_voting_form_id', $form_id);
            
            return $post_id;
        }
        
        return false;
    }
    
    /**
     * Gerar conteúdo para o post da consulta
     */
    private function generate_consultation_post_content($consultation) {
        $content = '';
        
        // Informações básicas da consulta
        $content .= '<div class="ql-consultation-info">';
        $content .= '<h3>Informações da Consulta</h3>';
        $content .= '<p><strong>Tipo:</strong> ' . ucfirst($consultation->consultation_type) . '</p>';
        
        // Instâncias consultadas
        $target_instances = json_decode($consultation->target_instances, true);
        if (!empty($target_instances)) {
            $content .= '<p><strong>Instâncias Consultadas:</strong> ';
            $instance_names = [];
            foreach ($target_instances as $instance_id) {
                // Buscar nome da instância
                $instance = $this->get_instance_name($instance_id);
                if ($instance) {
                    $instance_names[] = $instance;
                }
            }
            $content .= implode(', ', $instance_names) . '</p>';
        }
        $content .= '</div>';
        
        // Descrição da consulta
        $content .= '<div class="ql-consultation-description">';
        $content .= '<h3>Descrição</h3>';
        $content .= '<p>' . nl2br(esc_html($consultation->description)) . '</p>';
        $content .= '</div>';
        
        // Ação proposta
        if (!empty($consultation->action_proposed)) {
            $content .= '<div class="ql-consultation-action">';
            $content .= '<h3>Ação Proposta</h3>';
            $content .= '<p>' . nl2br(esc_html($consultation->action_proposed)) . '</p>';
            $content .= '</div>';
        }
        
        // Instruções para votação
        $content .= '<div class="ql-voting-instructions">';
        $content .= '<h3>Como Participar</h3>';
        $content .= '<p>Esta consulta está aberta para participação da comunidade. Use o formulário abaixo para expressar sua posição:</p>';
        $content .= '<ul>';
        $content .= '<li><strong>👍 Apoio:</strong> Concordo com a proposta apresentada</li>';
        $content .= '<li><strong>🤔 Tenho Preocupações:</strong> Concordo com a direção mas tenho questões que gostaria de ver abordadas</li>';
        $content .= '<li><strong>✋ Bloqueio:</strong> Não posso apoiar esta proposta pelos motivos que vou explicar</li>';
        $content .= '</ul>';
        $content .= '<p><em>Lembre-se: no modelo de consenso, um bloqueio deve ser fundamentado e acompanhado de alternativas construtivas.</em></p>';
        $content .= '</div>';
        
        // Informações sobre prazos
        if ($consultation->end_date) {
            $content .= '<div class="ql-consultation-deadline">';
            $content .= '<h3>⏰ Prazo</h3>';
            $content .= '<p><strong>Esta consulta encerra em:</strong> ';
            $content .= date_i18n(get_option('date_format') . ' às ' . get_option('time_format'), strtotime($consultation->end_date));
            $content .= '</p>';
            $content .= '</div>';
        }
        
        return $content;
    }
    
    /**
     * Criar formulário Ninja Forms para votação na consulta
     */
    private function create_consultation_voting_form($consultation_id, $post_id) {
        // Verificar se Ninja Forms está disponível
        if (!function_exists('Ninja_Forms')) {
            return null;
        }
        
        try {
            // Criar formulário básico
            $form_data = [
                'title' => 'Votação - Consulta #' . $consultation_id,
                'settings' => [
                    'objectType' => 'Form',
                    'editActive' => '',
                    'title' => 'Votação - Consulta #' . $consultation_id,
                    'created_date' => date('m/d/Y'),
                    'modified_date' => date('m/d/Y'),
                    'show_title' => '0',
                    'clear_complete' => '1',
                    'hide_complete' => '1',
                    'logged_in' => '1'
                ]
            ];
            
            // Campos do formulário
            $fields = [
                [
                    'objectType' => 'Field',
                    'order' => 1,
                    'type' => 'radio',
                    'key' => 'vote_type',
                    'label' => 'Sua Posição',
                    'required' => '1',
                    'options' => [
                        ['label' => '👍 Apoio', 'value' => 'support', 'calc' => ''],
                        ['label' => '🤔 Tenho Preocupações', 'value' => 'concern', 'calc' => ''],
                        ['label' => '✋ Bloqueio', 'value' => 'block', 'calc' => '']
                    ]
                ],
                [
                    'objectType' => 'Field',
                    'order' => 2,
                    'type' => 'textarea',
                    'key' => 'comment',
                    'label' => 'Comentário',
                    'required' => '1',
                    'placeholder' => 'Explique sua posição, especialmente se você tem preocupações ou está bloqueando'
                ],
                [
                    'objectType' => 'Field',
                    'order' => 3,
                    'type' => 'hidden',
                    'key' => 'consultation_id',
                    'default' => $consultation_id
                ],
                [
                    'objectType' => 'Field',
                    'order' => 4,
                    'type' => 'submit',
                    'key' => 'submit',
                    'label' => 'Enviar Participação',
                    'processing_label' => 'Enviando...'
                ]
            ];
            
            // Ações do formulário
            $actions = [
                [
                    'objectType' => 'Action',
                    'type' => 'save',
                    'label' => 'Salvar Participação',
                    'active' => '1'
                ]
            ];
            
            // Usar API do Ninja Forms para criar o formulário
            $form_id = Ninja_Forms()->form()->save($form_data);
            
            if ($form_id) {
                // Adicionar campos
                foreach ($fields as $field_data) {
                    $field_data['parent_id'] = $form_id;
                    Ninja_Forms()->form($form_id)->field()->save($field_data);
                }
                
                // Adicionar ações
                foreach ($actions as $action_data) {
                    $action_data['parent_id'] = $form_id;
                    Ninja_Forms()->form($form_id)->action()->save($action_data);
                }
                
                // Hook para processar submissões de consultas
                add_action('ninja_forms_after_submission', [$this, 'process_consultation_voting_submission']);
                
                return $form_id;
            }
            
        } catch (Exception $e) {
            error_log('QL Consultations - Erro ao criar formulário: ' . $e->getMessage());
        }
        
        return null;
    }
    
    /**
     * Processar submissão do formulário de votação de consulta
     */
    public function process_consultation_voting_submission($form_data) {
        $form_settings = $form_data['settings'];
        $form_fields = $form_data['fields'];
        
        // Verificar se é um formulário de consulta
        $consultation_id = null;
        $vote_type = null;
        $comment = '';
        
        foreach ($form_fields as $field) {
            if ($field['key'] === 'consultation_id') {
                $consultation_id = intval($field['value']);
            } elseif ($field['key'] === 'vote_type') {
                $vote_type = sanitize_text_field($field['value']);
            } elseif ($field['key'] === 'comment') {
                $comment = sanitize_textarea_field($field['value']);
            }
        }
        
        if ($consultation_id && $vote_type) {
            $this->vote_consultation($consultation_id, $vote_type, $comment);
        }
    }
    
    /**
     * Auxiliares para criação de posts
     */
    private function get_project_category_for_consultation($consultation) {
        // Implementar lógica para determinar categoria baseada no contexto da consulta
        // Por enquanto, usar categoria padrão
        return get_option('default_category');
    }
    
    private function get_instance_name($instance_id) {
        global $wpdb;
        
        $instance = $wpdb->get_row($wpdb->prepare(
            "SELECT name FROM {$wpdb->prefix}ql_instances WHERE id = %d",
            $instance_id
        ));
        
        return $instance ? $instance->name : 'Instância #' . $instance_id;
    }
}