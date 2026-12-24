<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Atividades das trilhas do Moodle como tarefas dos projetos.
 *
 * Cada atividade com acompanhamento de conclusão é uma tarefa no quadro do projeto, com o andamento de quem está na trilha.
 * O conteúdo e a conclusão vêm do Moodle; horas, custos, responsáveis e ações são daqui. O que for alterado aqui fica,
 * até que o mesmo dado mude no Moodle.
 */
class QL_Moodle_Tasks {
    
    const ERRORS_OPTION = 'ql_moodle_tasks_errors';
    const CLOSED_PROJECTS = ['completed', 'archived', 'cancelled'];
    /** Ordem dos estados de uma tarefa, para só avançar */
    const RANK = ['open' => 0, 'in_progress' => 1, 'review' => 2, 'completed' => 3, 'closed' => 4];
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Depois das inscrições: quem acabou de entrar já tem conta ligada
        add_action('ql_moodle_groups_sync', [$this, 'sync'], 12);
        add_action('ql_task_deleted', [$this, 'on_task_deleted']);
        add_action('deleted_user', [$this, 'on_user_deleted']);
        add_action('ql_task_panel_start', [$this, 'render_panel']);
    }
    
    private static function table($name = 'ql_moodle_tasks') {
        global $wpdb;
        return $wpdb->prefix . $name;
    }
    
    public static function is_enabled($project) {
        $settings = json_decode($project->settings ?: '{}', true) ?: [];
        return ($settings['moodle_tasks'] ?? 1) && !in_array($project->status, self::CLOSED_PROJECTS, true);
    }
    
    /**
     * Trazer as atividades das trilhas
     * @param int[] $course_ids vazio para todas. A rotina agendada passa ''
     * @param int $wait segundos a esperar por outra sincronização
     * @return string[]|null problemas encontrados, ou null se outra sincronização não terminou a tempo
     */
    public function sync($course_ids = [], $wait = 0) {
        global $wpdb;
        $course_ids = array_filter(array_map('intval', (array) $course_ids));
        $lock = self::table();
        if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $wait))) {
            return null;
        }
        
        // As tarefas são criadas pelo sistema, seja quem for que iniciou a sincronização
        $user_id = get_current_user_id();
        wp_set_current_user(0);
        $errors = [];
        try {
            $projects = $wpdb->get_results(
                "SELECT id, name, status, settings, moodle_course_id FROM {$wpdb->prefix}ql_projects WHERE moodle_course_id > 0 AND " . QL_Deleted_Courses::sql_exists()
                . ($course_ids ? ' AND moodle_course_id IN (' . implode(',', $course_ids) . ')' : '') . ' ORDER BY id'
            );
            foreach ($projects as $project) {
                if (!self::is_enabled($project)) {
                    continue;
                }
                try {
                    $activities = QL_Moodle_Integration::get_instance()->get_course_activities($project->moodle_course_id);
                    if ($activities !== null) {
                        $errors = array_merge($errors, $this->sync_project($project, $activities));
                    }
                } catch (Exception $e) {
                    $errors[] = sprintf(__('Atividades de %1$s: %2$s', 'quilombo-lab'), $project->name, $e->getMessage());
                }
            }
        } finally {
            wp_set_current_user($user_id);
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if (!$course_ids) {
            update_option(self::ERRORS_OPTION, $errors, false);
        }
        return $errors;
    }
    
    private function sync_project($project, $activities) {
        global $wpdb;
        $board_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}ql_boards WHERE project_id = %d ORDER BY is_default DESC, id LIMIT 1", $project->id
        ));
        if (!$board_id) {
            return [];
        }
        $links = $wpdb->get_results($wpdb->prepare(
            'SELECT cmid, l.*, t.id AS existing_id, t.status AS task_status, t.board_id AS task_board_id FROM ' . self::table() . " l
             LEFT JOIN {$wpdb->prefix}ql_tasks t ON t.id = l.task_id WHERE l.project_id = %d", $project->id
        ), OBJECT_K);
        $users = $this->get_wp_users($activities);
        $errors = [];
        
        foreach ($activities as $activity) {
            $link = $links[$activity['cmid']] ?? null;
            unset($links[$activity['cmid']]);
            // Tarefa excluída aqui não volta; atividade oculta no Moodle espera ser mostrada
            if (($link && !$link->existing_id) || !$activity['visible']) {
                continue;
            }
            $total = count($activity['users']);
            $done = count(array_filter(array_column($activity['users'], 'completed')));
            $state = $total && $done >= $total ? 'completed' : ($done ? 'in_progress' : 'open');
            $fields = [
                'title' => mb_substr(sanitize_text_field($activity['name']), 0, 255),
                'description' => sanitize_textarea_field($activity['description']),
                'start_date' => $activity['opens'] ? wp_date('Y-m-d', $activity['opens']) : '',
                'due_date' => $activity['due'] ? wp_date('Y-m-d', $activity['due']) : ''
            ];
            $data = [
                'type_name' => sanitize_text_field($activity['typename']),
                'section' => sanitize_text_field($activity['section']),
                'url' => esc_url_raw($activity['url']),
                'total' => $total,
                'done' => $done,
                'state' => $state,
                'fields' => wp_json_encode($fields)
            ];
            
            if (!$link) {
                $link = $this->create_task($project, $board_id, $activity, $fields, $data);
                if (is_wp_error($link)) {
                    $errors[] = sprintf(__('%1$s, atividade "%2$s": %3$s', 'quilombo-lab'), $project->name, $fields['title'], $link->get_error_message());
                    continue;
                }
            } else {
                $this->update_task($link, $fields);
                // Quem entra depois na trilha não reabre a tarefa; só uma conclusão desfeita reabre
                if (self::RANK[$state] < self::RANK[$link->state] && $done >= $link->done) {
                    $data['state'] = $link->state;
                }
                $wpdb->update(self::table(), $data, ['cmid' => $activity['cmid']]);
            }
            $this->save_progress($link->task_id, $activity['users'], $users);
            $this->move_task($link, $data['state']);
        }
        
        foreach ($links as $link) {
            $this->unlink_task($link);
        }
        return $errors;
    }
    
    private function create_task($project, $board_id, $activity, $fields, $data) {
        global $wpdb;
        $tasks = QL_Task::get_instance();
        $task_id = $tasks->create($fields + [
            'column_id' => $tasks->get_first_column($board_id),
            'board_id' => $board_id,
            'project_id' => $project->id
        ]);
        if (is_wp_error($task_id)) {
            return $task_id;
        }
        $wpdb->replace(self::table(), $data + ['cmid' => $activity['cmid'], 'task_id' => $task_id, 'project_id' => $project->id]);
        return (object) ['task_id' => $task_id, 'task_status' => 'open', 'task_board_id' => $board_id, 'state' => 'open'];
    }
    
    /** Levar para a tarefa só o que mudou no Moodle desde a última vez */
    private function update_task($link, $fields) {
        $changed = array_diff_assoc($fields, json_decode($link->fields, true) ?: []);
        if ($changed) {
            QL_Task::get_instance()->update($link->task_id, $changed);
        }
    }
    
    /**
     * Acompanhar o andamento no quadro sem desfazer o que foi movido à mão: avança se a tarefa está atrás
     * e, se uma conclusão foi desfeita, volta só se ela está onde a sincronização a deixou
     */
    private function move_task($link, $state) {
        if ($state === $link->state) {
            return;
        }
        $status = $link->task_status;
        $advance = self::RANK[$state] > (self::RANK[$status] ?? 0);
        $return = self::RANK[$state] < self::RANK[$link->state] && $status === $link->state;
        if ($advance || $return) {
            QL_Task::get_instance()->set_status_and_column($link->task_id, $link->task_board_id, $state);
        }
    }
    
    /**
     * A atividade foi excluída no Moodle ou deixou de ter acompanhamento. Se ninguém usou a tarefa, ela sai do quadro;
     * senão, continua como tarefa comum.
     */
    private function unlink_task($link) {
        global $wpdb;
        if (!$link->existing_id) {
            return;
        }
        $wpdb->delete(self::table(), ['cmid' => $link->cmid]);
        $wpdb->delete(self::table('ql_moodle_task_progress'), ['task_id' => $link->task_id]);
        
        $p = $wpdb->prefix;
        $used = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$p}ql_tasks t WHERE t.id = %d AND (
                t.assigned_user_id > 0 OR t.assigned_instance_id > 0 OR t.estimated_hours > 0 OR t.estimated_cost > 0 OR t.labor_cost > 0
                OR EXISTS (SELECT 1 FROM {$p}ql_tasks s WHERE s.parent_task_id = t.id)
                OR EXISTS (SELECT 1 FROM {$p}ql_task_actions a WHERE a.task_id = t.id)
                OR EXISTS (SELECT 1 FROM {$p}ql_attachments f WHERE f.task_id = t.id)
                OR EXISTS (SELECT 1 FROM {$p}ql_task_activities c WHERE c.task_id = t.id AND c.user_id > 0))", $link->task_id
        ));
        if ($used || QL_Work::has_entries($link->task_id)) {
            QL_Task::get_instance()->add_activity($link->task_id, 'moodle', __('A atividade não é mais acompanhada no Moodle. A tarefa continua só aqui', 'quilombo-lab'));
        } else {
            QL_Task::get_instance()->delete($link->task_id);
        }
    }
    
    /** @return int[] id no Moodle => id no WordPress, de todas as pessoas nas atividades */
    private function get_wp_users($activities) {
        global $wpdb;
        $ids = [];
        foreach ($activities as $activity) {
            $ids += array_flip(array_map('intval', array_column($activity['users'], 'userid')));
        }
        return $ids ? array_map('intval', array_column($wpdb->get_results(
            "SELECT moodle_user_id, wp_user_id FROM {$wpdb->prefix}ql_user_mappings WHERE moodle_user_id IN (" . implode(',', array_keys($ids)) . ')'
        ), 'wp_user_id', 'moodle_user_id')) : [];
    }
    
    private function save_progress($task_id, $people, $users) {
        global $wpdb;
        $table = self::table('ql_moodle_task_progress');
        $before = array_map('intval', array_column($wpdb->get_results($wpdb->prepare(
            "SELECT user_id, completed FROM $table WHERE task_id = %d", $task_id
        )), 'completed', 'user_id'));
        $now = [];
        foreach ($people as $person) {
            if (isset($users[$person['userid']])) {
                $now[$users[$person['userid']]] = (int) $person['completed'];
            }
        }
        foreach (array_diff_assoc($now, $before) as $user_id => $completed) {
            $wpdb->replace($table, ['task_id' => $task_id, 'user_id' => $user_id, 'completed' => $completed]);
        }
        foreach (array_diff_key($before, $now) as $user_id => $unused) {
            $wpdb->delete($table, ['task_id' => $task_id, 'user_id' => $user_id]);
        }
    }
    
    /** O vínculo fica, sem a tarefa, para que a atividade não volte ao quadro */
    public function on_task_deleted($task_id) {
        global $wpdb;
        $wpdb->update(self::table(), ['task_id' => 0], ['task_id' => $task_id]);
        $wpdb->delete(self::table('ql_moodle_task_progress'), ['task_id' => $task_id]);
    }
    
    public function on_user_deleted($user_id) {
        global $wpdb;
        $wpdb->delete(self::table('ql_moodle_task_progress'), ['user_id' => $user_id]);
    }
    
    /** Condição para as atividades que a pessoa ainda não concluiu. Leva o id dela */
    public static function pending_sql($task = 't') {
        return "EXISTS (SELECT 1 FROM " . self::table('ql_moodle_task_progress') . " mp WHERE mp.task_id = {$task}.id AND mp.user_id = %d AND mp.completed = 0)";
    }
    
    public static function progress_text($done, $total) {
        return sprintf(__('%1$d de %2$d concluíram', 'quilombo-lab'), $done, $total);
    }
    
    /** Na tarefa: a atividade, o andamento e a situação da pessoa. Os nomes são de quem cuida do projeto */
    public function render_panel($task) {
        global $wpdb;
        $link = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE task_id = %d', $task->id));
        if (!$link) {
            return;
        }
        $people = array_column($wpdb->get_results($wpdb->prepare(
            'SELECT p.user_id, p.completed, u.display_name FROM ' . self::table('ql_moodle_task_progress') . " p
             JOIN {$wpdb->users} u ON u.ID = p.user_id WHERE p.task_id = %d ORDER BY u.display_name", $task->id
        )), null, 'user_id');
        $mine = $people[get_current_user_id()] ?? null;
        $sees_names = QL_Work::can_manage($task->project_id);
        foreach (['guia', 'orientacao'] as $role) {
            $sees_names = $sees_names || QL_Organizational_Roles::get_instance()->user_has_role(get_current_user_id(), $role, 'project', $task->project_id);
        }
        ?>
        <section>
            <h3><?php _e('Atividade da trilha', 'quilombo-lab'); ?> <small><?php echo esc_html(implode(' · ', array_filter([$link->type_name, $link->section]))); ?></small></h3>
            <p><?php echo esc_html($link->total ? self::progress_text($link->done, $link->total) : __('Nenhum estudante inscrito com acesso a esta atividade. O Moodle não conta as respostas de quem guia a trilha, que são só uma prévia.', 'quilombo-lab')); ?></p>
            <?php if ($link->total): ?>
            <div class="ql-work-bar"><i style="width:<?php echo (int) round($link->done / $link->total * 100); ?>%"></i></div>
            <?php endif; ?>
            <?php if ($mine): ?>
            <p><strong><?php echo esc_html($mine->completed
                ? sprintf(__('Você concluiu em %s', 'quilombo-lab'), wp_date('d/m/Y', $mine->completed))
                : __('Você ainda não concluiu', 'quilombo-lab')); ?></strong></p>
            <?php endif; ?>
            <p><a class="button" href="<?php echo esc_url($link->url); ?>" target="_blank" rel="noopener"><?php _e('Abrir no Moodle', 'quilombo-lab'); ?></a></p>
            <?php if ($sees_names && $people): ?>
            <details>
                <summary><?php _e('Quem concluiu', 'quilombo-lab'); ?></summary>
                <ul>
                    <?php foreach ($people as $person): ?>
                    <li><?php echo esc_html($person->display_name . ': ' . ($person->completed ? wp_date('d/m/Y', $person->completed) : __('pendente', 'quilombo-lab'))); ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($link->total > count($people)): ?>
                <p class="ql-work-note"><?php echo esc_html(sprintf(__('Sem conta ligada no WordPress: %d', 'quilombo-lab'), $link->total - count($people))); ?></p>
                <?php endif; ?>
            </details>
            <?php endif; ?>
            <p class="ql-work-note"><?php _e('A conclusão é registrada no Moodle. As horas e as ações abaixo são deste projeto.', 'quilombo-lab'); ?></p>
        </section>
        <?php
    }
}
