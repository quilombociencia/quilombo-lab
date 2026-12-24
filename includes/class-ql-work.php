<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Trabalho nas tarefas: ações, subtarefas e horas.
 *
 * Do modelo organizativo: uma tarefa é uma ação, ou uma lista de ações em sequência ou não, com um objetivo.
 * Tarefas e subtarefas são atribuídas a pessoas ou instâncias; ações não são atribuídas, quem as faz registra.
 *
 * As horas de cada pessoa são registros: o cronômetro soma os trechos entre iniciar e pausar, e parar
 * conclui o registro com as ações realizadas. Também dá para lançar as horas depois, sem cronômetro.
 */
class QL_Work {
    
    const NONCE = 'ql_work';
    
    /** Um registro não passa de um dia: mais que isso é cronômetro esquecido */
    const MAX_SECONDS = 86400;
    
    /** Cronômetro ligado há mais tempo que isso merece um aviso */
    const LONG_SECONDS = 36000;
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('wp_ajax_ql_work', [$this, 'ajax']);
        add_action('wp_ajax_ql_task_people', [$this, 'ajax_people']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue'], 20);
    }
    
    public static function get_work_types() {
        return [
            'voluntary' => __('Voluntário', 'quilombo-lab'),
            'indirect' => __('Remunerado indiretamente', 'quilombo-lab'),
            'direct' => __('Remunerado diretamente pelo projeto', 'quilombo-lab')
        ];
    }
    
    public static function get_type_label($type) {
        return self::get_work_types()[$type] ?? __('Não informado', 'quilombo-lab');
    }
    
    public static function get_status_label($status) {
        $labels = [
            'open' => __('Aberta', 'quilombo-lab'),
            'in_progress' => __('Em progresso', 'quilombo-lab'),
            'review' => __('Em revisão', 'quilombo-lab'),
            'completed' => __('Concluída', 'quilombo-lab'),
            'closed' => __('Fechada', 'quilombo-lab')
        ];
        return $labels[$status] ?? $status;
    }
    
    // ==================== Tempo ====================
    
    /** 5400 => 1h30 */
    public static function format_time($seconds) {
        $minutes = (int) round(max(0, $seconds) / 60);
        return sprintf('%dh%02d', intdiv($minutes, 60), $minutes % 60);
    }
    
    /**
     * Aceita 1:30, 1h30, 1h, 45min, 1,5 e 1.5 (horas)
     *
     * @return int|WP_Error Segundos
     */
    public static function parse_time($text) {
        $text = strtolower(preg_replace('/\s+/', '', (string) $text));
        if (preg_match('/^(\d{1,3})(?::|h)(\d{1,2})?(?:min|m)?$/', $text, $m)) {
            $minutes = (int) ($m[2] ?? 0);
            $seconds = $minutes < 60 ? $m[1] * 3600 + $minutes * 60 : 0;
        } elseif (preg_match('/^(\d{1,4})(?:min|m)$/', $text, $m)) {
            $seconds = $m[1] * 60;
        } elseif (preg_match('/^\d{1,3}(?:[.,]\d{1,2})?$/', $text)) {
            $seconds = (int) round((float) str_replace(',', '.', $text) * 3600);
        } else {
            $seconds = 0;
        }
        
        if ($seconds < 60 || $seconds > self::MAX_SECONDS) {
            return new WP_Error('invalid_time', __('Informe o tempo em horas, entre 1 minuto e 24 horas. Exemplos: 1:30, 1h30, 45min ou 1,5', 'quilombo-lab'));
        }
        return (int) $seconds;
    }
    
    /** Tempo do registro agora, com o trecho em andamento */
    public static function get_elapsed($entry) {
        $running = $entry->status === 'running' ? time() - strtotime($entry->resumed_at . ' UTC') : 0;
        return (int) $entry->seconds + max(0, $running);
    }
    
    // ==================== Quem pode ====================
    
    /** Projetos de que a pessoa participa; quem administra vê todos */
    public static function get_projects() {
        global $wpdb;
        
        $projects = current_user_can('manage_options') || current_user_can('ql_manage_all_projects')
            ? $wpdb->get_results("SELECT * FROM {$wpdb->prefix}ql_projects ORDER BY is_coletivo DESC, name")
            : QL_Project::get_instance()->get_user_projects();
        
        $list = [];
        foreach ($projects as $project) {
            if (QL_Project::current_user_is_member($project->id)) {
                $list[(int) $project->id] = $project;
            }
        }
        return $list;
    }
    
    /** Cuida das horas do projeto: corrige registros de outras pessoas */
    public static function can_manage($project_id) {
        return QL_Project_Roles::can_manage($project_id)
            || (QL_Project::current_user_is_member($project_id)
                && QL_Organizational_Roles::get_instance()->user_has_role(get_current_user_id(), 'gestao', 'project', $project_id));
    }
    
    private function get_task($task_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT t.*, p.name AS project_name, p.status AS project_status, parent.title AS parent_title,
                    u.display_name AS assigned_user_name, i.name AS assigned_instance_name, c.name AS column_name
             FROM {$wpdb->prefix}ql_tasks t
             LEFT JOIN {$wpdb->prefix}ql_projects p ON p.id = t.project_id
             LEFT JOIN {$wpdb->prefix}ql_tasks parent ON parent.id = t.parent_task_id
             LEFT JOIN {$wpdb->prefix}ql_columns c ON c.id = t.column_id
             LEFT JOIN {$wpdb->prefix}ql_instances i ON i.id = t.assigned_instance_id
             LEFT JOIN {$wpdb->users} u ON u.ID = t.assigned_user_id
             WHERE t.id = %d",
            $task_id
        ));
    }
    
    /** @return object|WP_Error A tarefa, se a pessoa participa do projeto e ele não está encerrado */
    private function get_task_to_work($task_id) {
        $task = $this->get_task($task_id);
        if (!$task || !QL_Project::current_user_is_member($task->project_id)) {
            return new WP_Error('no_access', __('Só quem participa do projeto trabalha nesta tarefa', 'quilombo-lab'));
        }
        if (in_array($task->project_status, ['completed', 'archived'], true)) {
            return new WP_Error('project_closed', __('Este projeto está encerrado', 'quilombo-lab'));
        }
        return $task;
    }
    
    // ==================== Cronômetro ====================
    
    public static function get_open_entry($task_id, $user_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_time_entries WHERE open_key = %s",
            "$task_id-$user_id"
        ));
    }
    
    /** Cronômetros da pessoa, ligados e pausados */
    public static function get_open_entries($user_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT e.*, t.title AS task_title, p.name AS project_name
             FROM {$wpdb->prefix}ql_time_entries e
             JOIN {$wpdb->prefix}ql_tasks t ON t.id = e.task_id
             LEFT JOIN {$wpdb->prefix}ql_projects p ON p.id = e.project_id
             WHERE e.user_id = %d AND e.status <> 'done' ORDER BY e.status = 'running' DESC, e.updated_at DESC",
            $user_id
        ));
    }
    
    /**
     * Iniciar, ou continuar de onde pausou. Uma pessoa faz uma tarefa por vez: as outras são pausadas
     */
    public function start($task_id) {
        global $wpdb;
        
        $task = $this->get_task_to_work($task_id);
        if (is_wp_error($task)) {
            return $task;
        }
        if (in_array($task->status, ['completed', 'closed'], true)) {
            return new WP_Error('task_done', __('A tarefa está concluída. Reabra-a para continuar, ou lance as horas diretamente', 'quilombo-lab'));
        }
        
        $table = $wpdb->prefix . 'ql_time_entries';
        $user_id = get_current_user_id();
        $entry = self::get_open_entry($task->id, $user_id);
        if ($entry && $entry->status === 'running') {
            return true;
        }
        
        $this->pause_all($user_id);
        $now = gmdate('Y-m-d H:i:s');
        if ($entry) {
            $wpdb->update($table, ['status' => 'running', 'resumed_at' => $now, 'updated_at' => current_time('mysql')], ['id' => $entry->id, 'status' => 'paused']);
            return true;
        }
        
        // open_key é única: dois cliques seguidos não abrem dois cronômetros
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $table (task_id, project_id, user_id, work_date, started_at, resumed_at, seconds, status, source, work_type, open_key, created_at, updated_at)
             VALUES (%d, %d, %d, %s, %s, %s, 0, 'running', 'timer', %s, %s, %s, %s)",
            $task->id, $task->project_id, $user_id, current_time('Y-m-d'), current_time('mysql'), $now,
            (string) $task->work_type, "{$task->id}-$user_id", current_time('mysql'), current_time('mysql')
        ));
        return self::get_open_entry($task->id, $user_id) ? true : new WP_Error('db_error', __('Não foi possível iniciar', 'quilombo-lab'));
    }
    
    public function pause($task_id) {
        return $this->pause_all(get_current_user_id(), $task_id);
    }
    
    private function pause_all($user_id, $task_id = 0) {
        global $wpdb;
        
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}ql_time_entries
             SET seconds = seconds + GREATEST(0, TIMESTAMPDIFF(SECOND, resumed_at, %s)), resumed_at = NULL, status = 'paused', updated_at = %s
             WHERE user_id = %d AND status = 'running' AND (%d = 0 OR task_id = %d)",
            gmdate('Y-m-d H:i:s'), current_time('mysql'), $user_id, $task_id, $task_id
        ));
        return true;
    }
    
    /**
     * Parar: o que o cronômetro contou vira um registro de horas
     *
     * @param array $data time (vazio usa o contado), description, actions, work_type
     */
    public function finish($task_id, $data) {
        global $wpdb;
        
        $user_id = get_current_user_id();
        $this->pause($task_id);
        $entry = self::get_open_entry($task_id, $user_id);
        $task = $this->get_task($task_id);
        if (!$entry || !$task) {
            return new WP_Error('no_timer', __('Não há cronômetro aberto nesta tarefa', 'quilombo-lab'));
        }
        
        $time = trim((string) ($data['time'] ?? ''));
        // O campo vem preenchido com o tempo contado: sem mudança, valem os segundos exatos
        if ($time === '' || $time === self::format_time($entry->seconds)) {
            $seconds = max(60, (int) $entry->seconds);
            if ($seconds > self::MAX_SECONDS) {
                return new WP_Error('too_long', __('O cronômetro passou de 24 horas. Informe o tempo que você trabalhou', 'quilombo-lab'));
            }
        } else {
            $seconds = self::parse_time($time);
            if (is_wp_error($seconds)) {
                return $seconds;
            }
        }
        
        $description = $this->describe($task_id, $data);
        if (is_wp_error($description)) {
            return $description;
        }
        
        $updated = $wpdb->update($wpdb->prefix . 'ql_time_entries', [
            'seconds' => $seconds,
            'status' => 'done',
            'open_key' => null,
            'ended_at' => current_time('mysql'),
            'description' => $description,
            'work_type' => $this->get_entry_type($data, $task),
            'updated_at' => current_time('mysql')
        ], ['id' => $entry->id, 'status' => 'paused']);
        if (!$updated) {
            return new WP_Error('db_error', __('Não foi possível registrar as horas', 'quilombo-lab'));
        }
        
        $this->complete_actions($task_id, $data['actions'] ?? [], $entry->id);
        $this->after_change($task_id, sprintf('%s registradas pelo cronômetro', self::format_time($seconds)));
        return true;
    }
    
    /** Descartar o que o cronômetro contou */
    public function discard($task_id) {
        global $wpdb;
        return $wpdb->delete($wpdb->prefix . 'ql_time_entries', ['open_key' => $task_id . '-' . get_current_user_id()])
            ? true
            : new WP_Error('no_timer', __('Não há cronômetro aberto nesta tarefa', 'quilombo-lab'));
    }
    
    // ==================== Lançamento direto ====================
    
    /**
     * @param array $data time, work_date, description, actions, work_type
     */
    public function add_entry($task_id, $data) {
        global $wpdb;
        
        $task = $this->get_task_to_work($task_id);
        if (is_wp_error($task)) {
            return $task;
        }
        $fields = $this->read_entry($data, $task);
        if (is_wp_error($fields)) {
            return $fields;
        }
        
        $now = current_time('mysql');
        $inserted = $wpdb->insert($wpdb->prefix . 'ql_time_entries', $fields + [
            'task_id' => $task->id,
            'project_id' => $task->project_id,
            'user_id' => get_current_user_id(),
            'status' => 'done',
            'source' => 'manual',
            'created_at' => $now,
            'updated_at' => $now
        ]);
        if (!$inserted) {
            return new WP_Error('db_error', __('Não foi possível registrar as horas', 'quilombo-lab'));
        }
        
        $this->complete_actions($task->id, $data['actions'] ?? [], $wpdb->insert_id);
        $this->after_change($task->id, sprintf('%s lançadas diretamente', self::format_time($fields['seconds'])));
        return true;
    }
    
    private function get_done_entry($entry_id) {
        global $wpdb;
        $entry = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_time_entries WHERE id = %d AND status = 'done'", $entry_id
        ));
        return $entry && self::can_edit_entry($entry) ? $entry : new WP_Error('no_access', __('Só quem registrou ou cuida do projeto pode mudar estas horas', 'quilombo-lab'));
    }
    
    public static function can_edit_entry($entry) {
        return QL_Project::current_user_is_member($entry->project_id)
            && ((int) $entry->user_id === get_current_user_id() || self::can_manage($entry->project_id));
    }
    
    public function update_entry($entry_id, $data) {
        global $wpdb;
        
        $entry = $this->get_done_entry($entry_id);
        if (is_wp_error($entry)) {
            return $entry;
        }
        $fields = $this->read_entry($data, $entry);
        if (is_wp_error($fields)) {
            return $fields;
        }
        if (trim((string) $data['time']) === self::format_time($entry->seconds)) {
            unset($fields['seconds']);
        }
        $wpdb->update($wpdb->prefix . 'ql_time_entries', $fields + ['updated_at' => current_time('mysql')], ['id' => $entry->id]);
        $this->after_change($entry->task_id, sprintf('Registro de %s alterado para %s', self::format_time($entry->seconds), self::format_time($fields['seconds'] ?? $entry->seconds)));
        return true;
    }
    
    public function delete_entry($entry_id) {
        global $wpdb;
        
        $entry = $this->get_done_entry($entry_id);
        if (is_wp_error($entry)) {
            return $entry;
        }
        $wpdb->delete($wpdb->prefix . 'ql_time_entries', ['id' => $entry->id]);
        $wpdb->update($wpdb->prefix . 'ql_task_actions', ['time_entry_id' => null], ['time_entry_id' => $entry->id]);
        $this->after_change($entry->task_id, sprintf('Registro de %s excluído', self::format_time($entry->seconds)));
        return true;
    }
    
    private function read_entry($data, $context) {
        $seconds = self::parse_time($data['time'] ?? '');
        if (is_wp_error($seconds)) {
            return $seconds;
        }
        
        $date = DateTime::createFromFormat('!Y-m-d', (string) ($data['work_date'] ?? ''));
        if (!$date || $date->format('Y-m-d') !== $data['work_date'] || $data['work_date'] > current_time('Y-m-d')) {
            return new WP_Error('invalid_date', __('Informe o dia em que o trabalho foi feito, até hoje', 'quilombo-lab'));
        }
        
        $description = $this->describe($context->task_id ?? $context->id, $data);
        if (is_wp_error($description)) {
            return $description;
        }
        return [
            'seconds' => $seconds,
            'work_date' => $data['work_date'],
            'description' => $description,
            'work_type' => $this->get_entry_type($data, $context)
        ];
    }
    
    /** Horas de uma mesma tarefa podem ser voluntárias para uma pessoa e remuneradas para outra */
    private function get_entry_type($data, $context) {
        $type = $data['work_type'] ?? '';
        return isset(self::get_work_types()[$type]) ? $type : (string) $context->work_type;
    }
    
    /** O que foi feito: o texto escrito, ou os nomes das ações marcadas */
    private function describe($task_id, $data) {
        global $wpdb;
        
        $text = sanitize_textarea_field($data['description'] ?? '');
        $ids = array_filter(array_map('intval', (array) ($data['actions'] ?? [])));
        if ($text === '' && $ids) {
            $titles = $wpdb->get_col($wpdb->prepare(
                "SELECT title FROM {$wpdb->prefix}ql_task_actions WHERE task_id = %d AND id IN (" . implode(',', $ids) . ') ORDER BY position, id',
                $task_id
            ));
            $text = implode('; ', $titles);
        }
        return $text !== '' ? $text : new WP_Error('no_description', __('Descreva as ações realizadas', 'quilombo-lab'));
    }
    
    /** Horas efetivas da tarefa, para o quadro e os relatórios */
    private function after_change($task_id, $message) {
        global $wpdb;
        
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}ql_tasks SET actual_hours = ROUND((
                SELECT COALESCE(SUM(seconds), 0) FROM {$wpdb->prefix}ql_time_entries WHERE task_id = %d AND status = 'done'
             ) / 3600, 2) WHERE id = %d",
            $task_id, $task_id
        ));
        QL_Task::get_instance()->add_activity($task_id, 'work', $message);
    }
    
    /** Há trabalho registrado, ou em andamento, na tarefa? */
    public static function has_entries($task_id) {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}ql_time_entries WHERE task_id = %d LIMIT 1", $task_id));
    }
    
    // ==================== Ações ====================
    
    public static function get_actions($task_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, u.display_name AS done_by_name FROM {$wpdb->prefix}ql_task_actions a
             LEFT JOIN {$wpdb->users} u ON u.ID = a.done_by
             WHERE a.task_id = %d ORDER BY a.position, a.id",
            $task_id
        ));
    }
    
    public function add_action_item($task_id, $title) {
        global $wpdb;
        
        $task = $this->get_task_to_work($task_id);
        if (is_wp_error($task)) {
            return $task;
        }
        $title = mb_substr(sanitize_text_field($title), 0, 255);
        if ($title === '') {
            return new WP_Error('no_title', __('Descreva a ação', 'quilombo-lab'));
        }
        $wpdb->insert($wpdb->prefix . 'ql_task_actions', [
            'task_id' => $task->id,
            'title' => $title,
            'position' => 1 + (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(position) FROM {$wpdb->prefix}ql_task_actions WHERE task_id = %d", $task->id)),
            'created_by' => get_current_user_id(),
            'created_at' => current_time('mysql')
        ]);
        return true;
    }
    
    /** Em sequência, uma ação só é feita depois das anteriores e só é desfeita antes das seguintes */
    public function set_action_done($task_id, $action_id, $done, $entry_id = null) {
        global $wpdb;
        
        $task = $this->get_task_to_work($task_id);
        if (is_wp_error($task)) {
            return $task;
        }
        
        $found = false;
        foreach (self::get_actions($task->id) as $action) {
            if ((int) $action->id === (int) $action_id) {
                $found = true;
                if ($done) {
                    break;
                }
            } elseif ($task->actions_sequential && ($done ? !$action->done : ($found && $action->done))) {
                return new WP_Error('sequence', sprintf(
                    $done ? __('As ações são em sequência: falta "%s"', 'quilombo-lab') : __('As ações são em sequência: "%s" já foi feita', 'quilombo-lab'),
                    $action->title
                ));
            }
        }
        if (!$found) {
            return new WP_Error('not_found', __('Ação não encontrada', 'quilombo-lab'));
        }
        
        $wpdb->update($wpdb->prefix . 'ql_task_actions', [
            'done' => $done ? 1 : 0,
            'done_by' => $done ? get_current_user_id() : null,
            'done_at' => $done ? current_time('mysql') : null,
            'time_entry_id' => $done ? $entry_id : null
        ], ['id' => (int) $action_id]);
        return true;
    }
    
    /** As ações marcadas ao registrar as horas ficam feitas, na ordem da lista */
    private function complete_actions($task_id, $ids, $entry_id) {
        $ids = array_map('intval', (array) $ids);
        foreach (self::get_actions($task_id) as $action) {
            if (!$action->done && in_array((int) $action->id, $ids, true)) {
                $this->set_action_done($task_id, $action->id, true, $entry_id);
            }
        }
    }
    
    public function delete_action($task_id, $action_id) {
        global $wpdb;
        $task = $this->get_task_to_work($task_id);
        if (is_wp_error($task)) {
            return $task;
        }
        $wpdb->delete($wpdb->prefix . 'ql_task_actions', ['id' => (int) $action_id, 'task_id' => $task->id]);
        return true;
    }
    
    // ==================== Consultas para as páginas ====================
    
    /**
     * Tarefas com o tempo estimado e o efetivo. Nas que têm subtarefas, total_* soma as delas
     *
     * @param array $filters projects (obrigatório), state (open|done), assignee, type, search, parent, limit
     */
    public static function get_tasks($filters) {
        global $wpdb;
        
        $where = [self::in('t.project_id', $filters['projects'])];
        if (($filters['state'] ?? '') === 'open') {
            $where[] = "t.status NOT IN ('completed', 'closed')";
        } elseif (($filters['state'] ?? '') === 'done') {
            $where[] = "t.status IN ('completed', 'closed')";
        }
        if (!empty($filters['assignee'])) {
            $user_id = (int) $filters['assignee'];
            $where[] = "(t.assigned_user_id = $user_id OR t.assigned_instance_id IN (
                SELECT instance_id FROM {$wpdb->prefix}ql_instance_members WHERE user_id = $user_id AND status = 'active'))";
        }
        if (isset(self::get_work_types()[$filters['type'] ?? ''])) {
            $where[] = $wpdb->prepare('t.work_type = %s', $filters['type']);
        }
        if (($filters['search'] ?? '') !== '') {
            $where[] = $wpdb->prepare('t.title LIKE %s', '%' . $wpdb->esc_like($filters['search']) . '%');
        }
        if (!empty($filters['parent'])) {
            $where[] = 't.parent_task_id = ' . (int) $filters['parent'];
        }
        
        $limit = (int) ($filters['limit'] ?? 300);
        return $wpdb->get_results(
            "SELECT t.*, p.name AS project_name, parent.title AS parent_title, u.display_name AS assigned_user_name, i.name AS assigned_instance_name,
                    t.estimated_hours + COALESCE(s.estimated, 0) AS total_estimated,
                    t.actual_hours + COALESCE(s.actual, 0) AS total_actual,
                    COALESCE(s.quantity, 0) AS subtasks, COALESCE(s.finished, 0) AS subtasks_done
             FROM {$wpdb->prefix}ql_tasks t
             LEFT JOIN {$wpdb->prefix}ql_projects p ON p.id = t.project_id
             LEFT JOIN {$wpdb->prefix}ql_tasks parent ON parent.id = t.parent_task_id
             LEFT JOIN {$wpdb->users} u ON u.ID = t.assigned_user_id
             LEFT JOIN {$wpdb->prefix}ql_instances i ON i.id = t.assigned_instance_id
             LEFT JOIN (
                SELECT parent_task_id, COUNT(*) AS quantity, SUM(status IN ('completed', 'closed')) AS finished,
                       SUM(estimated_hours) AS estimated, SUM(actual_hours) AS actual
                FROM {$wpdb->prefix}ql_tasks WHERE parent_task_id IS NOT NULL GROUP BY parent_task_id
             ) s ON s.parent_task_id = t.id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY COALESCE(t.parent_task_id, t.id) DESC, t.parent_task_id IS NOT NULL, t.position, t.id
             LIMIT $limit"
        );
    }
    
    /**
     * @param array $filters projects, from, to, user, task, limit
     */
    public static function get_entries($filters) {
        global $wpdb;
        $limit = (int) ($filters['limit'] ?? 2000);
        return $wpdb->get_results(
            "SELECT e.*, t.title AS task_title, p.name AS project_name, u.display_name AS user_name
             FROM {$wpdb->prefix}ql_time_entries e
             LEFT JOIN {$wpdb->prefix}ql_tasks t ON t.id = e.task_id
             LEFT JOIN {$wpdb->prefix}ql_projects p ON p.id = e.project_id
             LEFT JOIN {$wpdb->users} u ON u.ID = e.user_id
             WHERE " . self::entries_where($filters) . " ORDER BY e.work_date DESC, e.id DESC LIMIT $limit"
        );
    }
    
    /** Segundos por pessoa, projeto ou tarefa, divididos por tipo de trabalho: [id => [voluntary, indirect, direct, '' , total, name]] */
    public static function get_totals($group, $filters) {
        global $wpdb;
        
        $groups = [
            'user' => ['e.user_id', 'u.display_name'],
            'project' => ['e.project_id', 'p.name'],
            'task' => ['e.task_id', 't.title']
        ];
        [$id, $name] = $groups[$group];
        $totals = [];
        foreach ($wpdb->get_results(
            "SELECT $id AS id, MAX($name) AS name, e.work_type, SUM(e.seconds) AS seconds
             FROM {$wpdb->prefix}ql_time_entries e
             LEFT JOIN {$wpdb->prefix}ql_tasks t ON t.id = e.task_id
             LEFT JOIN {$wpdb->prefix}ql_projects p ON p.id = e.project_id
             LEFT JOIN {$wpdb->users} u ON u.ID = e.user_id
             WHERE " . self::entries_where($filters) . " GROUP BY $id, e.work_type"
        ) as $row) {
            $totals[$row->id] = $totals[$row->id] ?? ['name' => (string) $row->name, 'voluntary' => 0, 'indirect' => 0, 'direct' => 0, '' => 0, 'total' => 0];
            $totals[$row->id][$row->work_type] += (int) $row->seconds;
            $totals[$row->id]['total'] += (int) $row->seconds;
        }
        uasort($totals, function($a, $b) {
            return $b['total'] <=> $a['total'];
        });
        return $totals;
    }
    
    private static function entries_where($filters) {
        global $wpdb;
        
        $where = ["e.status = 'done'", self::in('e.project_id', $filters['projects'])];
        if (!empty($filters['from'])) {
            $where[] = $wpdb->prepare('e.work_date >= %s', $filters['from']);
        }
        if (!empty($filters['to'])) {
            $where[] = $wpdb->prepare('e.work_date <= %s', $filters['to']);
        }
        foreach (['user' => 'user_id', 'task' => 'task_id'] as $filter => $column) {
            if (!empty($filters[$filter])) {
                $where[] = "e.$column = " . (int) $filters[$filter];
            }
        }
        return implode(' AND ', $where);
    }
    
    private static function in($column, $ids) {
        return $column . ' IN (' . implode(',', array_map('intval', (array) $ids) ?: [0]) . ')';
    }
    
    /**
     * Custo do trabalho remunerado de um projeto na Gestão Coletiva: [task_id => [previsto, pago]]
     */
    public static function get_labor_costs($project_id) {
        global $wpdb;
        
        if (!class_exists('GC_Lancamento')) {
            return [];
        }
        $costs = [];
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT e.task_id, SUM(IF(l.estado = 'previsto', l.valor, 0)) AS forecast,
                    SUM(IF(l.estado IN ('efetivado', 'confirmado', 'aceito', 'retificado_comunidade'), l.valor, 0)) AS paid
             FROM {$wpdb->prefix}ql_task_expenses e
             JOIN {$wpdb->prefix}ql_tasks t ON t.id = e.task_id
             JOIN {$wpdb->prefix}gc_lancamentos l ON l.id = e.gc_lancamento_id OR (l.lancamento_pai_id = e.gc_lancamento_id AND l.recorrencia <> 'unica')
             WHERE e.kind = 'labor' AND t.project_id = %d GROUP BY e.task_id",
            $project_id
        )) as $row) {
            $costs[(int) $row->task_id] = [(float) $row->forecast, (float) $row->paid];
        }
        return $costs;
    }
    
    /** Lançamentos da tarefa na Gestão Coletiva, das despesas e do trabalho, com as ocorrências das recorrentes */
    public static function get_expenses($task_id) {
        global $wpdb;
        if (!class_exists('GC_Lancamento')) {
            return [];
        }
        return $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT l.* FROM {$wpdb->prefix}ql_task_expenses e
             JOIN {$wpdb->prefix}gc_lancamentos l ON l.id = e.gc_lancamento_id OR (l.lancamento_pai_id = e.gc_lancamento_id AND l.recorrencia <> 'unica')
             WHERE e.task_id = %d ORDER BY l.data_criacao, l.id",
            $task_id
        ));
    }
    
    /** Primeira coluna do quadro do projeto, onde entram as tarefas criadas fora do quadro */
    public static function get_entry_column($project_id) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT c.id FROM {$wpdb->prefix}ql_boards b JOIN {$wpdb->prefix}ql_columns c ON c.board_id = b.id
             WHERE b.project_id = %d AND COALESCE(b.status, '') <> 'archived' ORDER BY b.id, c.position, c.id LIMIT 1",
            $project_id
        ));
    }
    
    /** Pessoas e instâncias do projeto a que uma tarefa pode ser atribuída */
    public static function get_assignees($project_id) {
        global $wpdb;
        
        $people = [];
        foreach (QL_Project::get_instance()->get_project_members($project_id) as $member) {
            $people['u:' . $member['user_id']] = $member['display_name'];
        }
        $instances = [];
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT id, name FROM {$wpdb->prefix}ql_instances
             WHERE (project_id = %d OR project_id IS NULL) AND status NOT IN ('archived', 'deleted') ORDER BY name",
            $project_id
        )) as $instance) {
            $instances['i:' . $instance->id] = $instance->name;
        }
        return ['people' => $people, 'instances' => $instances];
    }
    
    /**
     * "u:12" ou "i:5", do formulário, para as colunas da tarefa. Quem já está atribuído pode continuar,
     * mesmo que tenha saído do projeto
     */
    public static function read_assignee($value, $project_id, $task = null) {
        $value = (string) $value;
        $current = $task ? self::get_assignee_value((object) $task) : '';
        if ($value !== '' && $value !== $current) {
            $options = self::get_assignees($project_id);
            if (!isset($options['people'][$value]) && !isset($options['instances'][$value])) {
                throw new Exception(__('A tarefa só pode ser atribuída a pessoas e instâncias do projeto', 'quilombo-lab'));
            }
        }
        [$type, $id] = array_pad(explode(':', $value), 2, null);
        return [
            'assigned_user_id' => $type === 'u' ? (int) $id : null,
            'assigned_instance_id' => $type === 'i' ? (int) $id : null
        ];
    }
    
    public static function get_assignee_value($task) {
        return !empty($task->assigned_user_id) ? 'u:' . $task->assigned_user_id
            : (!empty($task->assigned_instance_id) ? 'i:' . $task->assigned_instance_id : '');
    }
    
    // ==================== Pedidos do navegador ====================
    
    public function ajax_people() {
        check_ajax_referer('ql_admin_nonce', 'nonce');
        
        $project_id = !empty($_POST['task_id'])
            ? QL_Project::resolve_project_id('task', intval($_POST['task_id']))
            : QL_Project::resolve_project_id('column', intval($_POST['column_id'] ?? 0));
        if (!QL_Project::current_user_is_member($project_id)) {
            wp_send_json_error(__('Sem acesso a este projeto', 'quilombo-lab'));
        }
        wp_send_json_success(self::get_assignees($project_id));
    }
    
    public function ajax() {
        check_ajax_referer(self::NONCE, 'nonce');
        
        $data = wp_unslash($_POST);
        $task_id = intval($data['task_id'] ?? 0);
        $task = $this->get_task($task_id);
        if (!$task || !QL_Project::current_user_is_member($task->project_id)) {
            wp_send_json_error(__('Só quem participa do projeto vê o trabalho desta tarefa', 'quilombo-lab'));
        }
        
        $result = $this->run((string) ($data['op'] ?? ''), $task, $data);
        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        }
        wp_send_json_success(['html' => $this->render_panel($task_id, ($data['op'] ?? '') === 'stop')]);
    }
    
    private function run($op, $task, $data) {
        $tasks = QL_Task::get_instance();
        switch ($op) {
            case 'view':
                return true;
            case 'start':
                return $this->start($task->id);
            case 'pause':
            case 'stop':
                return $this->pause($task->id);
            case 'finish':
                return $this->finish($task->id, $data);
            case 'discard':
                return $this->discard($task->id);
            case 'add_entry':
                return $this->add_entry($task->id, $data);
            case 'update_entry':
                return $this->update_entry(intval($data['entry_id'] ?? 0), $data);
            case 'delete_entry':
                return $this->delete_entry(intval($data['entry_id'] ?? 0));
            case 'add_action':
                return $this->add_action_item($task->id, $data['title'] ?? '');
            case 'toggle_action':
                return $this->set_action_done($task->id, intval($data['action_id'] ?? 0), !empty($data['done']));
            case 'delete_action':
                return $this->delete_action($task->id, intval($data['action_id'] ?? 0));
        }
        
        // Daqui em diante muda a própria tarefa
        $allowed = $this->get_task_to_work($task->id);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        switch ($op) {
            case 'sequential':
                return $tasks->update($task->id, ['actions_sequential' => !empty($data['on'])]);
            case 'take':
                return $tasks->update($task->id, ['assigned_user_id' => get_current_user_id(), 'assigned_instance_id' => null]);
            case 'release':
                return (int) $task->assigned_user_id === get_current_user_id()
                    ? $tasks->update($task->id, ['assigned_user_id' => null])
                    : new WP_Error('not_yours', __('A tarefa não está com você', 'quilombo-lab'));
            case 'adjust_cost':
                return $tasks->adjust_labor_cost($task->id);
            case 'add_subtask':
                if (!current_user_can('edit_posts')) {
                    return new WP_Error('no_access', __('Você não tem permissão para criar tarefas', 'quilombo-lab'));
                }
                try {
                    $assignee = self::read_assignee($data['assignee'] ?? '', $task->project_id);
                } catch (Exception $e) {
                    return new WP_Error('invalid_assignee', $e->getMessage());
                }
                $hours = 0;
                if (trim((string) ($data['time'] ?? '')) !== '') {
                    $hours = self::parse_hours($data['time']);
                    if (is_wp_error($hours)) {
                        return $hours;
                    }
                }
                $id = $tasks->create_subtask($task->id, $assignee + ['title' => $data['title'] ?? '', 'estimated_hours' => $hours]);
                return is_wp_error($id) ? $id : true;
        }
        return new WP_Error('invalid_op', __('Pedido inválido', 'quilombo-lab'));
    }
    
    /** Estimativas passam de um dia: 40, 40h, 1:30 ou 1,5 */
    private static function parse_hours($text) {
        $number = str_replace(',', '.', trim(rtrim(strtolower(trim((string) $text)), 'h')));
        if (is_numeric($number) && $number >= 0 && $number < 100000) {
            return round((float) $number, 2);
        }
        $seconds = self::parse_time($text);
        return is_wp_error($seconds) ? $seconds : round($seconds / 3600, 2);
    }
    
    // ==================== Na tela ====================
    
    public function enqueue($hook) {
        $page = (string) ($_GET['page'] ?? '');
        $is_collaboration = in_array($page, ['gc-colaboracao', 'gc-tarefas', 'gc-horas'], true);
        if (!$is_collaboration && strpos($hook, 'quilombo-lab') === false) {
            return;
        }
        
        if ($is_collaboration) {
            // O formulário da tarefa, sem o resto do quadro
            wp_enqueue_script('quilombo-lab-task-form', QL_PLUGIN_URL . 'assets/js/final-working-modals.js', ['jquery'], QL_PLUGIN_VERSION, true);
            wp_localize_script('quilombo-lab-task-form', 'ql_admin', [
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('ql_admin_nonce'),
                'gc_expenses_off' => QL_Config::should_auto_create_gc_expenses() ? '' : '1'
            ]);
        }
        wp_enqueue_style('quilombo-lab-work', QL_PLUGIN_URL . 'assets/css/work.css', [], QL_PLUGIN_VERSION);
        wp_enqueue_script('quilombo-lab-work', QL_PLUGIN_URL . 'assets/js/work.js', ['jquery'], QL_PLUGIN_VERSION, true);
        wp_localize_script('quilombo-lab-work', 'ql_work', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE)
        ]);
    }
    
    /** Tempo que continua contando na tela */
    public static function render_clock($entry) {
        $elapsed = self::get_elapsed($entry);
        return sprintf(
            '<span class="ql-work-clock%s" data-seconds="%d" role="timer">%s</span>',
            $entry->status === 'running' ? ' is-running' : '',
            $elapsed,
            esc_html(sprintf('%d:%02d:%02d', intdiv($elapsed, 3600), intdiv($elapsed, 60) % 60, $elapsed % 60))
        );
    }
    
    public static function render_type_select($selected) {
        $html = '<select name="work_type">';
        if (!isset(self::get_work_types()[$selected])) {
            $html .= '<option value="">' . esc_html__('Não informado', 'quilombo-lab') . '</option>';
        }
        foreach (self::get_work_types() as $type => $label) {
            $html .= '<option value="' . $type . '"' . selected($selected, $type, false) . '>' . esc_html($label) . '</option>';
        }
        return $html . '</select>';
    }
    
    /** Corrigir ou excluir um registro */
    public static function render_entry_form($entry) {
        ob_start();
        ?>
        <details>
            <summary><?php _e('Corrigir', 'quilombo-lab'); ?></summary>
            <form class="ql-work-form" data-work="update_entry">
                <input type="hidden" name="entry_id" value="<?php echo (int) $entry->id; ?>">
                <label><?php _e('Dia', 'quilombo-lab'); ?> <input type="date" name="work_date" value="<?php echo esc_attr($entry->work_date); ?>" max="<?php echo current_time('Y-m-d'); ?>" required></label>
                <label><?php _e('Tempo trabalhado', 'quilombo-lab'); ?> <input type="text" name="time" size="7" value="<?php echo esc_attr(self::format_time($entry->seconds)); ?>" required></label>
                <label><?php _e('Este trabalho foi', 'quilombo-lab'); ?> <?php echo self::render_type_select($entry->work_type); ?></label>
                <label class="ql-work-wide"><?php _e('Descrição das ações realizadas', 'quilombo-lab'); ?> <textarea name="description" rows="2" required><?php echo esc_textarea($entry->description); ?></textarea></label>
                <p class="ql-work-wide"><button class="button button-primary"><?php _e('Salvar', 'quilombo-lab'); ?></button>
                    <button type="button" class="button-link ql-work-danger" data-work="delete_entry" data-entry-id="<?php echo (int) $entry->id; ?>" data-confirm="<?php esc_attr_e('Excluir este registro de horas?', 'quilombo-lab'); ?>"><?php _e('Excluir', 'quilombo-lab'); ?></button></p>
            </form>
        </details>
        <?php
        return ob_get_clean();
    }
    
    /**
     * Ações, subtarefas e horas de uma tarefa. A mesma parte aparece no quadro e na Gestão Coletiva
     */
    public function render_panel($task_id, $finishing = false) {
        $task = $this->get_task($task_id);
        if (!$task || !QL_Project::current_user_is_member($task->project_id)) {
            return '';
        }
        
        $rows = self::get_tasks(['projects' => [$task->project_id], 'parent' => $task->id]);
        $can_work = !is_wp_error($this->get_task_to_work($task_id));
        $view = [
            'task' => $task,
            'can_work' => $can_work,
            'can_edit' => $can_work && (current_user_can('edit_posts') || (int) $task->creator_id === get_current_user_id()),
            'is_done' => in_array($task->status, ['completed', 'closed'], true),
            'actions' => self::get_actions($task->id),
            'subtasks' => $rows,
            'open' => self::get_open_entry($task->id, get_current_user_id()),
            'entries' => self::get_entries(['projects' => [$task->project_id], 'task' => $task->id, 'limit' => 30]),
            'estimated' => $task->estimated_hours + array_sum(array_column($rows, 'estimated_hours')),
            'actual' => $task->actual_hours + array_sum(array_column($rows, 'actual_hours')),
            'finishing' => $finishing
        ];
        
        ob_start();
        extract($view);
        include QL_PLUGIN_PATH . 'templates/task-work-panel.php';
        return ob_get_clean();
    }
}
