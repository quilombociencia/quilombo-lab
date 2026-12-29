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
            post_id bigint(20) NULL,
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
}
