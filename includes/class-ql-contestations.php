<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Contestações: questionar uma ação que já foi tomada por uma pessoa ou instância.
 *
 * Do modelo organizativo: as pessoas podem contestar ações umas das outras no âmbito do projeto, e a contestação funciona
 * de modo semelhante à consulta. Etapas:
 *   open            quem responde pela ação tem um prazo para responder
 *   under_review    quem contestou aceita a resposta ou leva a questão à votação
 *   community_vote  as pessoas do projeto votam até o prazo ou até haver uma maioria clara
 *   resolved, expired
 * Sem resposta no prazo, vai à votação. Sem análise da resposta no prazo, a resposta vale como aceita.
 */
class QL_Contestations {
    
    /** Votos para decidir antes do prazo, e a maioria necessária (em %) */
    const MIN_VOTES = 5;
    const MAJORITY = 60;
    /** Votos sem maioria a partir dos quais a questão vai para mediação */
    const MEDIATION_VOTES = 10;
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('ql_install_tables', [$this, 'create_tables']);
    }
    
    /**
     * Criar tabelas do sistema de contestações
     */
    public function create_tables() {
        global $wpdb;
        
        $charset_collate = $wpdb->get_charset_collate();
        
        // Tabela principal de contestações
        $contestations_table = $wpdb->prefix . 'ql_contestations';
        $sql1 = "CREATE TABLE $contestations_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            target_type enum('responsibility_action', 'project_decision', 'instance_action', 'resource_allocation', 'role_assignment') NOT NULL,
            target_id mediumint(9) NOT NULL COMMENT 'ID do item sendo contestado',
            target_description text NOT NULL COMMENT 'Descrição do que está sendo contestado',
            contestation_type enum('procedure_violation', 'authority_exceeded', 'consensus_bypassed', 'transparency_lack', 'resource_misuse', 'conflict_interest', 'discrimination', 'other') NOT NULL,
            title varchar(255) NOT NULL,
            description text NOT NULL,
            evidence text COMMENT 'Links para evidências, documentos, etc.',
            author_id mediumint(9) NOT NULL,
            author_instance_id mediumint(9) NULL COMMENT 'Instância pela qual a pessoa está contestando',
            status enum('open', 'under_review', 'community_vote', 'resolved', 'dismissed', 'expired') DEFAULT 'open',
            urgency_level enum('low', 'medium', 'high', 'critical') DEFAULT 'medium',
            affected_instances text COMMENT 'JSON array de instâncias afetadas',
            required_authorities text COMMENT 'JSON array de autoridades que devem responder',
            deadline_response datetime NULL COMMENT 'Prazo para resposta inicial',
            deadline_resolution datetime NULL COMMENT 'Prazo para resolução final',
            post_id mediumint(9) NULL COMMENT 'ID do post criado para votação pública',
            form_id mediumint(9) NULL COMMENT 'ID do formulário Ninja Forms para votação',
            metadata text COMMENT 'JSON com metadados específicos da contestação',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY target_type_id (target_type, target_id),
            KEY author_id (author_id),
            KEY status (status),
            KEY urgency_level (urgency_level),
            KEY created_at (created_at)
        ) $charset_collate;";
        
        // Tabela de respostas às contestações
        $responses_table = $wpdb->prefix . 'ql_contestation_responses';
        $sql2 = "CREATE TABLE $responses_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            contestation_id mediumint(9) NOT NULL,
            responder_id mediumint(9) NOT NULL,
            responder_role varchar(100) NOT NULL COMMENT 'Papel/responsabilidade do responsável',
            response_type enum('explanation', 'justification', 'correction', 'acknowledgment', 'rebuttal') NOT NULL,
            content text NOT NULL,
            proposed_actions text COMMENT 'Ações propostas para resolução',
            evidence text COMMENT 'Links para evidências da resposta',
            is_satisfactory boolean DEFAULT FALSE COMMENT 'Se o contestador considera satisfatória',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY contestation_id (contestation_id),
            KEY responder_id (responder_id),
            KEY response_type (response_type)
        ) $charset_collate;";
        
        // Tabela de votos nas contestações
        $votes_table = $wpdb->prefix . 'ql_contestation_votes';
        $sql3 = "CREATE TABLE $votes_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            contestation_id mediumint(9) NOT NULL,
            voter_id mediumint(9) NOT NULL,
            vote_type enum('support_contestation', 'support_response', 'mediation_needed', 'insufficient_info') NOT NULL,
            comment text COMMENT 'Comentário opcional do voto',
            vote_weight decimal(3,2) DEFAULT 1.00 COMMENT 'Peso do voto baseado na instância/papel',
            instance_context mediumint(9) NULL COMMENT 'Instância pela qual está votando',
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY contestation_id (contestation_id),
            KEY voter_id (voter_id),
            KEY vote_type (vote_type),
            UNIQUE KEY unique_vote (contestation_id, voter_id, instance_context)
        ) $charset_collate;";
        
        // Tabela de decisões finais
        $decisions_table = $wpdb->prefix . 'ql_contestation_decisions';
        $sql4 = "CREATE TABLE $decisions_table (
            id mediumint(9) NOT NULL AUTO_INCREMENT,
            contestation_id mediumint(9) NOT NULL,
            decision_type enum('consensus', 'community_vote', 'mediation', 'authority_ruling', 'automatic') NOT NULL,
            result enum('contestation_upheld', 'contestation_dismissed', 'partial_resolution', 'mediation_required') NOT NULL,
            deciding_body varchar(255) NOT NULL COMMENT 'Quem decidiu (instância, assembleia, etc.)',
            rationale text NOT NULL COMMENT 'Justificativa da decisão',
            actions_required text COMMENT 'JSON com ações que devem ser tomadas',
            implementation_deadline datetime NULL,
            implemented boolean DEFAULT FALSE,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY contestation_id (contestation_id),
            KEY decision_type (decision_type),
            KEY result (result)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql1);
        dbDelta($sql2);
        dbDelta($sql3);
        dbDelta($sql4);
    }
    
    // ------------------------------------------------------------------- Rótulos
    
    public static function get_status_label($status) {
        $labels = [
            'open' => __('Aguardando resposta', 'quilombo-lab'),
            'under_review' => __('Resposta em análise', 'quilombo-lab'),
            'community_vote' => __('Em votação', 'quilombo-lab'),
            'resolved' => __('Resolvida', 'quilombo-lab'),
            'dismissed' => __('Improcedente', 'quilombo-lab'),
            'expired' => __('Encerrada sem decisão', 'quilombo-lab')
        ];
        return $labels[$status] ?? $status;
    }
    
    public static function get_reasons() {
        return [
            'consensus_bypassed' => __('A ação exigia consulta prévia ou contraria um consenso', 'quilombo-lab'),
            'procedure_violation' => __('Foi executada de maneira inadequada, imprudente ou negligente', 'quilombo-lab'),
            'authority_exceeded' => __('Foi além da responsabilidade de quem a executou', 'quilombo-lab'),
            'transparency_lack' => __('Faltou transparência ou o sigilo foi inadequado', 'quilombo-lab'),
            'resource_misuse' => __('Uso inadequado de recursos', 'quilombo-lab'),
            'conflict_interest' => __('Conflito de interesses', 'quilombo-lab'),
            'discrimination' => __('Injustiça ou discriminação', 'quilombo-lab'),
            'other' => __('Outro motivo', 'quilombo-lab')
        ];
    }
    
    public static function get_urgencies() {
        return [
            'low' => __('Baixa', 'quilombo-lab'),
            'medium' => __('Média', 'quilombo-lab'),
            'high' => __('Alta', 'quilombo-lab'),
            'critical' => __('Crítica', 'quilombo-lab')
        ];
    }
    
    public static function get_response_types() {
        return [
            'explanation' => __('Explicação', 'quilombo-lab'),
            'justification' => __('Justificativa', 'quilombo-lab'),
            'correction' => __('Correção', 'quilombo-lab'),
            'acknowledgment' => __('Reconhecimento', 'quilombo-lab'),
            'rebuttal' => __('Refutação', 'quilombo-lab')
        ];
    }
    
    public static function get_votes() {
        return [
            'support_contestation' => __('Apoio a contestação', 'quilombo-lab'),
            'support_response' => __('Apoio a ação contestada ou a resposta', 'quilombo-lab'),
            'mediation_needed' => __('É preciso mediação', 'quilombo-lab'),
            'insufficient_info' => __('Faltam informações para decidir', 'quilombo-lab')
        ];
    }
    
    public static function get_result_label($result) {
        $labels = [
            'contestation_upheld' => __('A contestação foi acolhida', 'quilombo-lab'),
            'contestation_dismissed' => __('A contestação não foi acolhida', 'quilombo-lab'),
            'partial_resolution' => __('Quem contestou aceitou a resposta', 'quilombo-lab'),
            'mediation_required' => __('Não houve maioria: é preciso mediação e uma nova resposta', 'quilombo-lab')
        ];
        return $labels[$result] ?? $result;
    }
    
    // ----------------------------------------------------------------- Consultas
    
    public static function get($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ql_contestations WHERE id = %d", $id));
    }
    
    /** As mais recentes que a pessoa atual pode ver, com as em andamento primeiro */
    public static function get_list($limit = 100) {
        global $wpdb;
        return array_values(array_filter($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_contestations ORDER BY status IN ('open', 'under_review', 'community_vote') DESC, id DESC LIMIT %d", $limit
        )), [self::class, 'can_view']));
    }
    
    public static function get_responses($id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT r.*, u.display_name AS name FROM {$wpdb->prefix}ql_contestation_responses r LEFT JOIN {$wpdb->users} u ON u.ID = r.responder_id
             WHERE r.contestation_id = %d ORDER BY r.id", $id
        ));
    }
    
    public static function get_decisions($id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ql_contestation_decisions WHERE contestation_id = %d ORDER BY id", $id));
    }
    
    private static function get_metadata($contestation) {
        return json_decode((string) $contestation->metadata, true) ?: [];
    }
    
    // --------------------------------------------------------- O que se contesta
    
    /**
     * Ações que a pessoa atual pode contestar: "tipo:número" => nome, por grupo. São as dos projetos e instâncias de que participa
     */
    public static function get_target_options() {
        global $wpdb;
        $decisions = $resources = $actions = $duties = [];
        foreach ($wpdb->get_results("SELECT id, name FROM {$wpdb->prefix}ql_projects WHERE status <> 'archived' ORDER BY is_coletivo DESC, name") as $project) {
            if (QL_Project::current_user_is_member($project->id)) {
                $decisions["project_decision:{$project->id}"] = $project->name;
                $resources["resource_allocation:{$project->id}"] = $project->name;
            }
        }
        foreach ($wpdb->get_results("SELECT id, name, type, project_id FROM {$wpdb->prefix}ql_instances WHERE status NOT IN ('archived', 'deleted') ORDER BY type, name") as $instance) {
            if (self::is_participant((int) $instance->project_id, (int) $instance->id)) {
                $actions["instance_action:{$instance->id}"] = QL_Instances::INSTANCE_TYPES[$instance->type]['label'] . ': ' . $instance->name;
            }
        }
        foreach (QL_Responsibility_System::get_active(null) as $item) {
            if (self::is_participant(self::get_duty_project($item), (int) $item->assignee_id)) {
                $duties["responsibility_action:{$item->id}"] = QL_Responsibility_System::RESPONSIBILITIES[$item->responsibility_key]['label'] . ': ' . $item->instance_name;
            }
        }
        return array_filter([
            __('Decisão de um projeto', 'quilombo-lab') => $decisions,
            __('Uso de recursos de um projeto', 'quilombo-lab') => $resources,
            __('Ação de uma instância', 'quilombo-lab') => $actions,
            __('Exercício de uma responsabilidade', 'quilombo-lab') => $duties
        ]);
    }
    
    /** A responsabilidade do coletivo diz respeito ao Projeto do Coletivo */
    private static function get_duty_project($item) {
        return $item->context_type === 'project' ? (int) $item->context_id : (int) (QL_Public::get_collective_project()['id'] ?? 0);
    }
    
    private static function is_participant($project_id, $instance_id = 0) {
        return ($project_id && QL_Project::current_user_is_member($project_id))
            || ($instance_id && isset(QL_Responsibility_System::get_people($instance_id)[get_current_user_id()]));
    }
    
    /** @return array project_id, instance_id e authorities: quem responde pela ação */
    private static function resolve_target($type, $id) {
        global $wpdb;
        $project_id = $instance_id = 0;
        $people = [];
        if ($type === 'responsibility_action') {
            $item = array_column(QL_Responsibility_System::get_active(null), null, 'id')[$id] ?? null;
            if ($item) {
                $project_id = self::get_duty_project($item);
                $instance_id = (int) $item->assignee_id;
                $members = QL_Responsibility_System::get_people($instance_id);
                $people = array_keys(array_filter($members, fn($person) => in_array($item->responsibility_key, $person->roles, true)) ?: $members);
            }
        } elseif ($type === 'instance_action') {
            $instance_id = $id;
            $project_id = (int) $wpdb->get_var($wpdb->prepare("SELECT project_id FROM {$wpdb->prefix}ql_instances WHERE id = %d", $id));
            // Em uma instância encerrada, responde quem participou dela
            $people = array_keys(QL_Responsibility_System::get_people($id)) ?: array_column(QL_Instances::get_instance()->get_instance_members($id), 'user_id');
        } else {
            $project_id = $id;
            $people = QL_Scope::get_people_with($type === 'resource_allocation' ? ['gestao'] : ['orientacao', 'documentacao', 'gestao'], $id);
        }
        $author = [get_current_user_id()];
        $people = array_diff(array_map('intval', $people), $author);
        // Sem mais ninguém que responda, a administração do site
        $people = $people ?: array_diff(array_map('intval', get_users(['role' => 'administrator', 'fields' => 'ID'])), $author);
        return ['project_id' => $project_id, 'instance_id' => $instance_id, 'authorities' => array_values(array_unique($people))];
    }
    
    // ------------------------------------------------------------------ Quem pode
    
    private static function get_authorities($contestation) {
        return array_map('intval', json_decode((string) $contestation->required_authorities, true) ?: []);
    }
    
    /** Projeto fechado: só quem participa dele, quem contestou e quem responde */
    public static function can_view($contestation) {
        return self::is_public($contestation) || self::is_involved($contestation);
    }
    
    public static function is_public($contestation) {
        $metadata = self::get_metadata($contestation);
        $project_id = (int) ($metadata['project_id'] ?? 0);
        return !empty($metadata['public']) && (!$project_id || QL_Participation::is_project_public($project_id));
    }
    
    public static function is_involved($contestation) {
        $user_id = get_current_user_id();
        $metadata = self::get_metadata($contestation);
        return $user_id && !QL_User_Sync::is_inactive($user_id) && ((int) $contestation->author_id === $user_id || current_user_can('manage_options')
            || in_array($user_id, self::get_authorities($contestation), true)
            || self::is_participant((int) ($metadata['project_id'] ?? 0), (int) ($metadata['instance_id'] ?? 0)));
    }
    
    /** Quem contesta não responde à própria contestação */
    public static function can_respond($contestation) {
        $user_id = get_current_user_id();
        return $user_id && in_array($contestation->status, ['open', 'under_review'], true) && (int) $contestation->author_id !== $user_id
            && !QL_User_Sync::is_inactive($user_id)
            && (in_array($user_id, self::get_authorities($contestation), true) || current_user_can('manage_options'));
    }
    
    public static function can_review($contestation) {
        return $contestation->status === 'under_review' && (int) $contestation->author_id === get_current_user_id() && self::has_new_response($contestation->id);
    }
    
    public static function can_vote($contestation) {
        return $contestation->status === 'community_vote' && self::is_involved($contestation);
    }
    
    /** Há resposta depois da última decisão? Depois de uma votação sem maioria, é preciso responder de novo */
    private static function has_new_response($id) {
        $responses = self::get_responses($id);
        $decisions = self::get_decisions($id);
        return $responses && (!$decisions || end($responses)->created_at > end($decisions)->created_at);
    }
    
    // ------------------------------------------------------------------- Etapas
    
    /**
     * @param array $data target ("tipo:número"), target_description, contestation_type, title, description, evidence, urgency_level e public
     * @return int|WP_Error
     */
    public static function create($data) {
        global $wpdb;
        
        $user_id = get_current_user_id();
        if (!$user_id || QL_User_Sync::is_inactive($user_id)) {
            return new WP_Error('unauthorized', __('Entre com a sua conta para contestar', 'quilombo-lab'));
        }
        $target = (string) ($data['target'] ?? '');
        if (!array_filter(self::get_target_options(), fn($options) => isset($options[$target]))) {
            return new WP_Error('invalid_target', __('Escolha uma ação de um projeto ou instância de que você participa', 'quilombo-lab'));
        }
        [$type, $target_id] = explode(':', $target);
        
        $title = mb_substr(sanitize_text_field($data['title'] ?? ''), 0, 200);
        $action = sanitize_textarea_field($data['target_description'] ?? '');
        $description = sanitize_textarea_field($data['description'] ?? '');
        if ($title === '' || $action === '' || $description === '') {
            return new WP_Error('missing_field', __('Preencha o título, a ação contestada e os motivos', 'quilombo-lab'));
        }
        if (!isset(self::get_reasons()[$data['contestation_type'] ?? ''])) {
            return new WP_Error('invalid_type', __('Escolha o tipo de motivo', 'quilombo-lab'));
        }
        $urgency = isset(self::get_urgencies()[$data['urgency_level'] ?? '']) ? $data['urgency_level'] : 'medium';
        $resolved = self::resolve_target($type, (int) $target_id);
        
        $row = [
            'target_type' => $type,
            'target_id' => (int) $target_id,
            'target_description' => $action,
            'contestation_type' => $data['contestation_type'],
            'title' => $title,
            'description' => $description,
            'evidence' => sanitize_textarea_field($data['evidence'] ?? ''),
            'author_id' => $user_id,
            'status' => 'open',
            'urgency_level' => $urgency,
            'affected_instances' => wp_json_encode(array_values(array_filter([$resolved['instance_id']]))),
            'required_authorities' => wp_json_encode($resolved['authorities']),
            'deadline_response' => self::get_deadline('response', $urgency),
            'deadline_resolution' => self::get_deadline('resolution', $urgency),
            'metadata' => wp_json_encode(['project_id' => $resolved['project_id'], 'instance_id' => $resolved['instance_id'], 'public' => !empty($data['public'])]),
            'created_at' => current_time('mysql'),
            'updated_at' => current_time('mysql')
        ];
        if (!$wpdb->insert($wpdb->prefix . 'ql_contestations', $row)) {
            return new WP_Error('db_error', __('Não foi possível gravar a contestação', 'quilombo-lab'));
        }
        
        $id = (int) $wpdb->insert_id;
        $contestation = self::get($id);
        if (self::is_public($contestation)) {
            $post_id = QL_Participation::create_post('contestation', $id, sprintf(__('Contestação: %s', 'quilombo-lab'), $title), [$action, $description], $user_id);
            if ($post_id) {
                $wpdb->update($wpdb->prefix . 'ql_contestations', ['post_id' => $post_id], ['id' => $id]);
            }
        }
        self::notify($contestation, 'open', $resolved['authorities'], __('Responda à contestação: %s', 'quilombo-lab'), $contestation->deadline_response);
        do_action('ql_contestation_created', $id, $row);
        return $id;
    }
    
    /** Prazos em horas, conforme a urgência */
    private static function get_deadline($kind, $urgency) {
        $hours = [
            'response' => ['low' => 72, 'medium' => 48, 'high' => 24, 'critical' => 12],
            'resolution' => ['low' => 336, 'medium' => 168, 'high' => 72, 'critical' => 24]
        ];
        return current_datetime()->modify('+' . ($hours[$kind][$urgency] ?? $hours[$kind]['medium']) . ' hours')->format('Y-m-d H:i:s');
    }
    
    /** @return true|WP_Error */
    public static function respond($id, $data) {
        global $wpdb;
        $contestation = self::get($id);
        if (!$contestation || !self::can_respond($contestation)) {
            return new WP_Error('unauthorized', __('Você não pode responder a esta contestação agora', 'quilombo-lab'));
        }
        $content = sanitize_textarea_field($data['content'] ?? '');
        if ($content === '') {
            return new WP_Error('missing_field', __('Escreva a resposta', 'quilombo-lab'));
        }
        if (!$wpdb->insert($wpdb->prefix . 'ql_contestation_responses', [
            'contestation_id' => $id,
            'responder_id' => get_current_user_id(),
            'responder_role' => in_array(get_current_user_id(), self::get_authorities($contestation), true)
                ? __('Responsável pela ação', 'quilombo-lab') : __('Administração', 'quilombo-lab'),
            'response_type' => isset(self::get_response_types()[$data['response_type'] ?? '']) ? $data['response_type'] : 'explanation',
            'content' => $content,
            'proposed_actions' => sanitize_textarea_field($data['proposed_actions'] ?? ''),
            'created_at' => current_time('mysql')
        ])) {
            return new WP_Error('db_error', __('Não foi possível gravar a resposta', 'quilombo-lab'));
        }
        $response_id = (int) $wpdb->insert_id;
        // Quem contestou tem um prazo inteiro para analisar
        self::update($id, ['status' => 'under_review', 'deadline_resolution' => self::get_deadline('resolution', $contestation->urgency_level)]);
        $contestation = self::get($id);
        self::notify($contestation, "response:$response_id", [$contestation->author_id],
            __('Sua contestação foi respondida. Aceite a resposta ou leve à votação: %s', 'quilombo-lab'), $contestation->deadline_resolution);
        do_action('ql_contestation_response_created', $id, $response_id);
        return true;
    }
    
    /** Quem contestou aceita a resposta ou leva a questão à votação */
    public static function review($id, $accept) {
        global $wpdb;
        $contestation = self::get($id);
        if (!$contestation || !self::can_review($contestation)) {
            return new WP_Error('unauthorized', __('Só quem contestou analisa a resposta, enquanto ela está em análise', 'quilombo-lab'));
        }
        if (!$accept) {
            self::open_vote($contestation);
            return true;
        }
        $responses = self::get_responses($id);
        $wpdb->update($wpdb->prefix . 'ql_contestation_responses', ['is_satisfactory' => 1], ['id' => end($responses)->id]);
        self::resolve($contestation, 'partial_resolution', 'consensus', wp_get_current_user()->display_name);
        return true;
    }
    
    private static function open_vote($contestation) {
        $id = (int) $contestation->id;
        $metadata = self::get_metadata($contestation);
        $metadata['vote_started_at'] = current_time('mysql');
        if (!self::update($id, [
            'status' => 'community_vote', 'metadata' => wp_json_encode($metadata),
            'deadline_resolution' => self::get_deadline('resolution', $contestation->urgency_level)
        ], $contestation->status)) {
            return;
        }
        $contestation = self::get($id);
        // Os mesmos que podem votar (ver is_involved)
        $people = array_merge([$contestation->author_id], self::get_authorities($contestation),
            empty($metadata['project_id']) ? [] : array_column(QL_Project::get_instance()->get_project_members($metadata['project_id']), 'user_id'),
            empty($metadata['instance_id']) ? [] : array_keys(QL_Responsibility_System::get_people($metadata['instance_id'])));
        self::notify($contestation, 'vote:' . strtotime($metadata['vote_started_at']), $people, __('Vote na contestação: %s', 'quilombo-lab'), $contestation->deadline_resolution);
    }
    
    /** @return true|WP_Error */
    public static function vote($id, $vote, $comment = '') {
        global $wpdb;
        $contestation = self::get($id);
        if (!$contestation || $contestation->status !== 'community_vote' || $contestation->deadline_resolution < current_time('mysql')) {
            return new WP_Error('closed', __('Esta contestação não está em votação', 'quilombo-lab'));
        }
        if (!self::can_vote($contestation)) {
            return new WP_Error('unauthorized', __('Só vota quem participa do projeto ou da instância', 'quilombo-lab'));
        }
        if (!isset(self::get_votes()[$vote])) {
            return new WP_Error('invalid_vote', __('Escolha a sua posição', 'quilombo-lab'));
        }
        // instance_context 0: um voto por pessoa. NULL escaparia da chave única
        if ($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}ql_contestation_votes (contestation_id, voter_id, vote_type, comment, vote_weight, instance_context, created_at)
             VALUES (%d, %d, %s, %s, 1, 0, %s)
             ON DUPLICATE KEY UPDATE vote_type = VALUES(vote_type), comment = VALUES(comment), created_at = VALUES(created_at)",
            $id, get_current_user_id(), $vote, sanitize_textarea_field($comment), current_time('mysql')
        )) === false) {
            return new WP_Error('db_error', __('Não foi possível registrar o voto', 'quilombo-lab'));
        }
        do_action('ql_contestation_vote_submitted', $id, get_current_user_id(), $vote);
        self::count_votes($contestation, false);
        return true;
    }
    
    /** Votos da votação atual: depois de uma mediação, a contagem recomeça */
    private static function votes_where($contestation) {
        global $wpdb;
        return $wpdb->prepare('contestation_id = %d AND created_at >= %s', $contestation->id, self::get_metadata($contestation)['vote_started_at'] ?? '1970-01-01');
    }
    
    /** @return array votos por posição */
    public static function get_results($contestation) {
        global $wpdb;
        $votes = array_fill_keys(array_keys(self::get_votes()), 0);
        foreach ($wpdb->get_results(
            "SELECT vote_type, COUNT(*) AS n FROM {$wpdb->prefix}ql_contestation_votes WHERE " . self::votes_where($contestation) . ' GROUP BY vote_type'
        ) as $row) {
            $votes[$row->vote_type] = (int) $row->n;
        }
        return $votes;
    }
    
    public static function get_vote_of($contestation, $user_id) {
        global $wpdb;
        return $user_id ? $wpdb->get_row(
            "SELECT * FROM {$wpdb->prefix}ql_contestation_votes WHERE " . self::votes_where($contestation) . ' AND voter_id = ' . (int) $user_id . ' ORDER BY id DESC LIMIT 1'
        ) : null;
    }
    
    public static function get_comments($contestation) {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT v.*, v.vote_type AS vote, u.display_name AS name
             FROM {$wpdb->prefix}ql_contestation_votes v LEFT JOIN {$wpdb->users} u ON u.ID = v.voter_id
             WHERE v." . self::votes_where($contestation) . " AND v.comment <> '' ORDER BY v.created_at"
        );
    }
    
    /** Decidir com maioria clara ou, no prazo, com os votos que houver */
    private static function count_votes($contestation, $deadline) {
        $votes = self::get_results($contestation);
        $total = array_sum($votes);
        if ($total < self::MIN_VOTES && !$deadline) {
            return;
        }
        if (!$total) {
            self::expire($contestation);
            return;
        }
        foreach (['support_contestation' => 'contestation_upheld', 'support_response' => 'contestation_dismissed'] as $vote => $result) {
            if ($votes[$vote] / $total * 100 >= self::MAJORITY) {
                self::resolve($contestation, $result, 'community_vote', __('Votação', 'quilombo-lab'));
                return;
            }
        }
        if ($deadline || $total >= self::MEDIATION_VOTES) {
            self::resolve($contestation, 'mediation_required', 'community_vote', __('Votação', 'quilombo-lab'));
        }
    }
    
    private static function resolve($contestation, $result, $decision_type, $deciding_body) {
        global $wpdb;
        $id = (int) $contestation->id;
        $changes = ['status' => 'resolved'];
        if ($result === 'mediation_required') {
            $changes = ['status' => 'under_review', 'deadline_resolution' => self::get_deadline('resolution', $contestation->urgency_level)];
        }
        // Só um processo decide
        if (!self::update($id, $changes, $contestation->status)) {
            return;
        }
        $wpdb->insert($wpdb->prefix . 'ql_contestation_decisions', [
            'contestation_id' => $id, 'decision_type' => $decision_type, 'result' => $result, 'deciding_body' => $deciding_body,
            'rationale' => self::get_result_label($result), 'created_at' => current_time('mysql')
        ]);
        $decision_id = (int) $wpdb->insert_id;
        self::notify(self::get($id), "decision:$decision_id", array_merge([$contestation->author_id], self::get_authorities($contestation)),
            self::get_result_label($result) . ': %s');
        do_action('ql_contestation_resolved', $id, $result, $decision_id);
    }
    
    private static function expire($contestation) {
        if (self::update($contestation->id, ['status' => 'expired'], $contestation->status)) {
            self::notify(self::get($contestation->id), 'expired', array_merge([$contestation->author_id], self::get_authorities($contestation)),
                __('Contestação encerrada sem decisão: %s', 'quilombo-lab'));
        }
    }
    
    /** @param string|null $from só se ainda estiver nesta etapa */
    private static function update($id, $changes, $from = null) {
        global $wpdb;
        return $wpdb->update($wpdb->prefix . 'ql_contestations', $changes + ['updated_at' => current_time('mysql')],
            ['id' => (int) $id] + ($from === null ? [] : ['status' => $from]));
    }
    
    private static function notify($contestation, $event, $people, $subject, $deadline = '') {
        $text = sprintf(__('Ação contestada: %s', 'quilombo-lab'), wp_html_excerpt($contestation->target_description, 600, '…'));
        if ($deadline) {
            $text .= "\n\n" . sprintf(__('Prazo: %s', 'quilombo-lab'), mysql2date('d/m/Y H:i', $deadline));
        }
        QL_Notifications::add('participation', "contestation:{$contestation->id}:$event", $people,
            sprintf($subject, $contestation->title), $text, QL_Participation::get_url('contestation', $contestation->id));
    }
    
    /** O que acontece quando cada prazo passa */
    public static function process_deadlines() {
        global $wpdb;
        $now = current_time('mysql');
        foreach ($wpdb->get_results("SELECT * FROM {$wpdb->prefix}ql_contestations WHERE status IN ('open', 'under_review', 'community_vote')") as $contestation) {
            if ($contestation->status === 'open') {
                if ($contestation->deadline_response && $contestation->deadline_response < $now) {
                    self::open_vote($contestation);
                }
            } elseif (!$contestation->deadline_resolution || $contestation->deadline_resolution >= $now) {
                continue;
            } elseif ($contestation->status === 'community_vote') {
                self::count_votes($contestation, true);
            } elseif (self::has_new_response($contestation->id)) {
                self::resolve($contestation, 'partial_resolution', 'automatic', __('Prazo de análise encerrado', 'quilombo-lab'));
            } else {
                self::expire($contestation);
            }
        }
    }
}
