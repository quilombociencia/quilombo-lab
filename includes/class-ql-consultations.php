<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Consultas: quem responde por uma ação pergunta às instâncias afetadas antes de executá-la.
 *
 * Do modelo organizativo: qualquer pessoa ou instância responsável por uma tarefa pode criar uma consulta, que inclui um
 * post no blog com um formulário de votação. Vota quem participa das instâncias consultadas, com um voto por pessoa.
 *
 * A consulta fica aberta até o prazo, para dar tempo ao diálogo. Só encerra antes se todas as pessoas apoiarem.
 */
class QL_Consultations {
    
    /** Voto => nome mostrado */
    public static function get_votes() {
        return [
            'approve' => __('👍 Apoio', 'quilombo-lab'),
            'needs_discussion' => __('🤔 Tenho preocupações', 'quilombo-lab'),
            'reject' => __('✋ Bloqueio', 'quilombo-lab'),
            'abstain' => __('Abstenção', 'quilombo-lab')
        ];
    }
    
    public static function get_vote_help() {
        return [
            'approve' => __('Concordo com a proposta.', 'quilombo-lab'),
            'needs_discussion' => __('Concordo com a direção, mas há questões a resolver.', 'quilombo-lab'),
            'reject' => __('Não posso apoiar esta proposta. Explico o motivo e proponho uma alternativa.', 'quilombo-lab'),
            'abstain' => __('Participo, sem tomar posição.', 'quilombo-lab')
        ];
    }
    
    public static function get_types() {
        return [
            'decision' => __('Decisão', 'quilombo-lab'),
            'feedback' => __('Opinião, sem decisão', 'quilombo-lab')
        ];
    }
    
    public static function get_status_label($status) {
        $labels = [
            'open' => __('Aberta', 'quilombo-lab'),
            'approved' => __('Aprovada', 'quilombo-lab'),
            'rejected' => __('Não aprovada', 'quilombo-lab'),
            'closed' => __('Encerrada sem decisão', 'quilombo-lab')
        ];
        return $labels[$status] ?? $status;
    }
    
    public static function get($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ql_consultations WHERE id = %d", $id));
    }
    
    /** As mais recentes que a pessoa atual pode ver, com as abertas primeiro */
    public static function get_list($limit = 100) {
        global $wpdb;
        return array_values(array_filter($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_consultations ORDER BY status = 'open' DESC, id DESC LIMIT %d", $limit
        )), [self::class, 'can_view']));
    }
    
    // ------------------------------------------------------------------ Quem pode
    
    /** Instâncias que podem ser consultadas */
    public static function get_consultable_instances() {
        global $wpdb;
        return array_column($wpdb->get_results(
            "SELECT id, type, name, project_id FROM {$wpdb->prefix}ql_instances WHERE status NOT IN " . QL_Responsibility_System::CLOSED . ' ORDER BY type, name'
        ), null, 'id');
    }
    
    /**
     * Quem participa de um círculo, núcleo, assembleia ou coletivo, ou tem um papel organizativo.
     * A Comunidade Mundial e o papel de participante não bastam: toda pessoa cadastrada no site os tem.
     */
    public static function can_create($user_id) {
        global $wpdb;
        if (!$user_id || QL_User_Sync::is_inactive($user_id)) {
            return false;
        }
        return user_can($user_id, 'manage_options') || user_can($user_id, 'ql_manage_consultations') || (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}ql_instance_members m JOIN {$wpdb->prefix}ql_instances i ON i.id = m.instance_id
             WHERE m.user_id = %d AND m.status = 'active' AND i.type IN ('circulo', 'nucleo', 'assembleia', 'coletivo') AND i.status NOT IN " . QL_Responsibility_System::CLOSED . "
             UNION SELECT 1 FROM {$wpdb->prefix}ql_user_organizational_roles WHERE user_id = %d AND role_key <> 'participante' AND is_active = 1 AND (expires_at IS NULL OR expires_at > %s) LIMIT 1",
            $user_id, $user_id, current_time('mysql')
        ));
    }
    
    /** Números das instâncias consultadas. Consultas antigas guardavam [{type, id}] */
    public static function get_targets($consultation) {
        return array_values(array_filter(array_map(function($target) {
            return (int) (is_array($target) ? ($target['id'] ?? 0) : $target);
        }, json_decode((string) $consultation->target_instances, true) ?: [])));
    }
    
    /** Quem pode votar. Quem está em duas instâncias consultadas conta uma vez */
    public static function get_eligible($consultation) {
        $people = [];
        foreach (self::get_targets($consultation) as $instance_id) {
            $people += array_fill_keys(array_map('intval', array_keys(QL_Responsibility_System::get_people($instance_id))), true);
        }
        return array_keys($people);
    }
    
    public static function can_vote($consultation, $user_id) {
        return $consultation->status === 'open' && !self::is_overdue($consultation) && in_array((int) $user_id, self::get_eligible($consultation), true);
    }
    
    /** Pública só se nenhuma instância consultada é de um projeto fechado */
    public static function is_public($consultation) {
        global $wpdb;
        foreach (self::get_targets($consultation) as $instance_id) {
            $project_id = (int) $wpdb->get_var($wpdb->prepare("SELECT project_id FROM {$wpdb->prefix}ql_instances WHERE id = %d", $instance_id));
            if ($project_id && !QL_Participation::is_project_public($project_id)) {
                return false;
            }
        }
        return true;
    }
    
    public static function can_view($consultation) {
        return self::is_public($consultation) || self::is_involved($consultation);
    }
    
    /** Quem consulta e quem é consultado leem os comentários; os demais, só os totais */
    public static function is_involved($consultation) {
        $user_id = get_current_user_id();
        return $user_id && ((int) $consultation->created_by === $user_id || current_user_can('manage_options')
            || in_array($user_id, self::get_eligible($consultation), true));
    }
    
    // --------------------------------------------------------------- Criar e votar
    
    /**
     * @param array $data title, description, action_proposed, instances, consultation_type, end_date, min_quorum e approval_threshold
     * @return int|WP_Error
     */
    public static function create($data) {
        global $wpdb;
        
        if (!self::can_create(get_current_user_id())) {
            return new WP_Error('unauthorized', __('Para criar uma consulta, é preciso participar de um círculo, núcleo ou assembleia, ou ter um papel organizativo', 'quilombo-lab'));
        }
        $title = mb_substr(sanitize_text_field($data['title'] ?? ''), 0, 200);
        $description = sanitize_textarea_field($data['description'] ?? '');
        $action = sanitize_textarea_field($data['action_proposed'] ?? '');
        if ($title === '' || $description === '' || $action === '') {
            return new WP_Error('missing_field', __('Preencha o título, a explicação e a proposta', 'quilombo-lab'));
        }
        $instances = array_values(array_intersect(array_map('intval', (array) ($data['instances'] ?? [])), array_keys(self::get_consultable_instances())));
        if (!$instances) {
            return new WP_Error('no_instances', __('Escolha ao menos uma instância para consultar', 'quilombo-lab'));
        }
        $end_date = QL_Participation::read_date($data['end_date'] ?? '');
        if (!$end_date) {
            return new WP_Error('invalid_date', __('O prazo precisa ser uma data de hoje em diante', 'quilombo-lab'));
        }
        $percent = fn($value, $default) => is_numeric($value ?? null) ? max(1, min(100, (int) $value)) : $default;
        
        $row = [
            'title' => $title,
            'description' => $description,
            'action_proposed' => $action,
            'created_by' => get_current_user_id(),
            'target_instances' => wp_json_encode($instances),
            'consultation_type' => isset(self::get_types()[$data['consultation_type'] ?? '']) ? $data['consultation_type'] : 'decision',
            'start_date' => current_time('mysql'),
            'end_date' => $end_date,
            'status' => 'open',
            'min_quorum' => $percent($data['min_quorum'] ?? null, 50),
            'approval_threshold' => $percent($data['approval_threshold'] ?? null, 60),
            'metadata' => '{}',
            'created_at' => current_time('mysql')
        ];
        if (!self::get_eligible((object) $row)) {
            return new WP_Error('nobody', __('Ninguém participa das instâncias escolhidas', 'quilombo-lab'));
        }
        if (!$wpdb->insert($wpdb->prefix . 'ql_consultations', $row)) {
            return new WP_Error('db_error', __('Não foi possível gravar a consulta', 'quilombo-lab'));
        }
        
        $id = (int) $wpdb->insert_id;
        $consultation = self::get($id);
        if (self::is_public($consultation)) {
            $post_id = QL_Participation::create_post('consultation', $id, sprintf(__('Consulta: %s', 'quilombo-lab'), $title), [$description, $action], $row['created_by']);
            if ($post_id) {
                $wpdb->update($wpdb->prefix . 'ql_consultations', ['post_id' => $post_id], ['id' => $id]);
            }
        }
        
        QL_Notifications::add('participation', "consultation:$id:open", array_diff(self::get_eligible($consultation), [(int) $row['created_by']]),
            sprintf(__('Responda à consulta: %s', 'quilombo-lab'), $title), self::describe($consultation), QL_Participation::get_url('consultation', $id));
        do_action('ql_consultation_created', $id, $instances);
        return $id;
    }
    
    /** @return true|WP_Error */
    public static function vote($id, $vote, $comment = '') {
        global $wpdb;
        
        $user_id = get_current_user_id();
        $consultation = self::get($id);
        if (!$consultation || $consultation->status !== 'open' || self::is_overdue($consultation)) {
            return new WP_Error('closed', __('Esta consulta não está aberta', 'quilombo-lab'));
        }
        if (!self::can_vote($consultation, $user_id)) {
            return new WP_Error('unauthorized', __('Só vota quem participa das instâncias consultadas', 'quilombo-lab'));
        }
        if (!isset(self::get_votes()[$vote])) {
            return new WP_Error('invalid_vote', __('Escolha a sua posição', 'quilombo-lab'));
        }
        $comment = sanitize_textarea_field($comment);
        if ($comment === '' && in_array($vote, ['reject', 'needs_discussion'], true)) {
            return new WP_Error('no_comment', __('Explique as suas preocupações ou o motivo do bloqueio', 'quilombo-lab'));
        }
        
        if ($wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}ql_consultation_votes (consultation_id, voter_id, vote, comment, vote_weight, voted_at) VALUES (%d, %d, %s, %s, 1, %s)
             ON DUPLICATE KEY UPDATE vote = VALUES(vote), comment = VALUES(comment), voted_at = VALUES(voted_at)",
            $id, $user_id, $vote, $comment, current_time('mysql')
        )) === false) {
            return new WP_Error('db_error', __('Não foi possível registrar o voto', 'quilombo-lab'));
        }
        do_action('ql_consultation_vote_cast', $id, $user_id, $vote);
        self::maybe_close($consultation);
        return true;
    }
    
    public static function get_vote_of($id, $user_id) {
        global $wpdb;
        return $user_id ? $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_consultation_votes WHERE consultation_id = %d AND voter_id = %d", $id, $user_id
        )) : null;
    }
    
    public static function get_comments($id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT v.*, u.display_name AS name FROM {$wpdb->prefix}ql_consultation_votes v LEFT JOIN {$wpdb->users} u ON u.ID = v.voter_id
             WHERE v.consultation_id = %d AND v.comment <> '' ORDER BY v.voted_at", $id
        ));
    }
    
    // ------------------------------------------------------------------ Resultado
    
    /** @return array votos por posição, mais total, eligible, participation e approval (em %) */
    public static function get_results($consultation) {
        global $wpdb;
        $votes = array_fill_keys(array_keys(self::get_votes()), 0);
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT vote, COUNT(*) AS n FROM {$wpdb->prefix}ql_consultation_votes WHERE consultation_id = %d GROUP BY vote", $consultation->id
        )) as $row) {
            $votes[$row->vote] = (int) $row->n;
        }
        $total = array_sum($votes);
        $positions = $total - $votes['abstain'];
        // Encerrada, vale quem podia votar naquele momento
        $eligible = json_decode((string) $consultation->metadata, true)['eligible'] ?? count(self::get_eligible($consultation));
        $eligible = max((int) $eligible, $total);
        return [
            'votes' => $votes, 'total' => $total, 'eligible' => $eligible,
            'participation' => $eligible ? $total / $eligible * 100 : 0,
            'approval' => $positions ? $votes['approve'] / $positions * 100 : 0
        ];
    }
    
    private static function is_overdue($consultation) {
        return $consultation->end_date && $consultation->end_date < current_time('mysql');
    }
    
    /** Encerrar no prazo, ou antes se todas as pessoas apoiaram. As antigas, sem prazo, encerram ao atingir o quórum */
    public static function maybe_close($consultation) {
        $results = self::get_results($consultation);
        $everyone = $results['total'] && $results['total'] >= $results['eligible'] && $results['votes']['approve'] === $results['total'];
        $quorum = !$consultation->end_date && $results['total'] && $results['participation'] >= $consultation->min_quorum;
        if ($consultation->status === 'open' && (self::is_overdue($consultation) || $everyone || $quorum)) {
            self::close($consultation, $results);
        }
    }
    
    /** Sem quórum não há decisão, e um bloqueio impede a aprovação */
    public static function decide($consultation, $results) {
        if ($consultation->consultation_type !== 'decision' || !$results['total'] || $results['participation'] < $consultation->min_quorum
            || $results['total'] === $results['votes']['abstain']) {
            return 'closed';
        }
        return !$results['votes']['reject'] && $results['approval'] >= $consultation->approval_threshold ? 'approved' : 'rejected';
    }
    
    private static function close($consultation, $results) {
        global $wpdb;
        $id = (int) $consultation->id;
        $status = self::decide($consultation, $results);
        $metadata = (json_decode((string) $consultation->metadata, true) ?: []) + ['eligible' => $results['eligible'], 'closed_at' => current_time('mysql')];
        // Só um processo encerra
        if (!$wpdb->update($wpdb->prefix . 'ql_consultations', ['status' => $status, 'metadata' => wp_json_encode($metadata)], ['id' => $id, 'status' => 'open'])) {
            return;
        }
        
        if ($status !== 'closed') {
            $wpdb->insert($wpdb->prefix . 'ql_decisions', [
                'consultation_id' => $id,
                'decision_type' => 'consultation',
                'title' => $consultation->title,
                'description' => $consultation->description,
                'decided_by' => $consultation->created_by,
                'decision_result' => $status,
                'affected_instances' => $consultation->target_instances,
                'decided_at' => current_time('mysql'),
                'metadata' => wp_json_encode(['consultation_type' => $consultation->consultation_type, 'action_proposed' => $consultation->action_proposed])
            ]);
            do_action('ql_decision_created', (int) $wpdb->insert_id, $status);
        }
        QL_Notifications::add('participation', "consultation:$id:result", array_merge(self::get_eligible($consultation), [(int) $consultation->created_by]),
            sprintf(__('Resultado da consulta "%1$s": %2$s', 'quilombo-lab'), $consultation->title, mb_strtolower(self::get_status_label($status))),
            self::explain($consultation, $status, $results), QL_Participation::get_url('consultation', $id));
        do_action('ql_consultation_completed', $id, $status);
    }
    
    /** O resultado em uma frase */
    public static function explain($consultation, $status, $results) {
        $votes = sprintf(__('Votaram %1$d de %2$d pessoas.', 'quilombo-lab'), $results['total'], $results['eligible']);
        if ($status === 'approved') {
            $reason = sprintf(__('Apoio de %d%%, sem bloqueios.', 'quilombo-lab'), round($results['approval']));
        } elseif ($status === 'rejected') {
            $reason = $results['votes']['reject']
                ? sprintf(_n('Houve %d bloqueio.', 'Houve %d bloqueios.', $results['votes']['reject'], 'quilombo-lab'), $results['votes']['reject'])
                : sprintf(__('Apoio de %1$d%%, abaixo dos %2$d%% necessários.', 'quilombo-lab'), floor($results['approval']), $consultation->approval_threshold);
        } elseif ($consultation->consultation_type !== 'decision') {
            $reason = __('A consulta era para reunir opiniões.', 'quilombo-lab');
        } else {
            $reason = $results['total'] && $results['participation'] >= $consultation->min_quorum
                ? __('Só houve abstenções.', 'quilombo-lab')
                : sprintf(__('Não houve o quórum de %d%%.', 'quilombo-lab'), $consultation->min_quorum);
        }
        return $votes . ' ' . $reason;
    }
    
    private static function describe($consultation) {
        return wp_html_excerpt($consultation->description, 600, '…') . "\n\n"
            . sprintf(__('Proposta: %s', 'quilombo-lab'), wp_html_excerpt($consultation->action_proposed, 600, '…')) . "\n\n"
            . sprintf(__('Prazo: %s', 'quilombo-lab'), mysql2date('d/m/Y H:i', $consultation->end_date));
    }
    
    /** Encerrar as vencidas e, na véspera, lembrar quem ainda não votou */
    public static function process_deadlines() {
        global $wpdb;
        $tomorrow = current_datetime()->modify('+1 day')->format('Y-m-d H:i:s');
        $yesterday = current_datetime()->modify('-1 day')->format('Y-m-d H:i:s');
        foreach ($wpdb->get_results("SELECT * FROM {$wpdb->prefix}ql_consultations WHERE status = 'open'") as $consultation) {
            if (self::is_overdue($consultation)) {
                self::maybe_close($consultation);
            } elseif ($consultation->end_date && $consultation->end_date <= $tomorrow && $consultation->created_at <= $yesterday && QL_Participation::is_daytime()) {
                $voted = array_map('intval', $wpdb->get_col($wpdb->prepare(
                    "SELECT voter_id FROM {$wpdb->prefix}ql_consultation_votes WHERE consultation_id = %d", $consultation->id
                )));
                QL_Notifications::add('participation', "consultation:{$consultation->id}:reminder", array_diff(self::get_eligible($consultation), $voted),
                    sprintf(__('A consulta termina em menos de 24 horas: %s', 'quilombo-lab'), $consultation->title),
                    self::describe($consultation), QL_Participation::get_url('consultation', $consultation->id));
            }
        }
    }
}
