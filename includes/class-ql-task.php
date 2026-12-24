<?php
/**
 * Classe para gestão de tarefas
 */

if (!defined('ABSPATH')) {
    exit;
}

class QL_Task {
    
    const MAX_INSTALLMENTS = 60;
    
    /** Intervalo entre as parcelas da despesa, em meses */
    const EXPENSE_INTERVALS = ['mensal' => 1, 'trimestral' => 3, 'anual' => 12];
    
    private static $instance = null;
    private $table_name;
    
    // Status das tarefas
    const STATUS_OPEN = 'open';
    const STATUS_CLOSED = 'closed';
    const STATUS_COMPLETED = 'completed';
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_REVIEW = 'review';
    
    // Prioridades
    const PRIORITY_LOW = 1;
    const PRIORITY_NORMAL = 2;
    const PRIORITY_HIGH = 3;
    const PRIORITY_URGENT = 4;
    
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
     * Construtor
     */
    private function __construct() {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'ql_tasks';
    }
    
    /**
     * Criar tarefa
     */
    public function create($data) {
        global $wpdb;
        
        // Validar dados obrigatórios
        if (empty($data['title']) || empty($data['column_id'])) {
            return new WP_Error('missing_data', 'Título e ID da coluna são obrigatórios');
        }
        
        // Verificar limite de tarefas na coluna
        if (class_exists('QL_Column')) {
            $column_model = QL_Column::get_instance();
            if (!$column_model->check_task_limit($data['column_id'])) {
                return new WP_Error('column_limit', 'Limite de tarefas na coluna atingido');
            }
        }
        
        // Se posição não foi especificada, usar próxima disponível
        if (!isset($data['position'])) {
            $data['position'] = $this->get_next_position($data['column_id']);
        }
        
        // Versão mínima usando apenas campos essenciais
        $task_data = [
            'title' => sanitize_text_field($data['title']),
            'description' => !empty($data['description']) ? wp_kses_post($data['description']) : '',
            'column_id' => intval($data['column_id']),
            'creator_id' => get_current_user_id()
        ];
        
        foreach (['board_id', 'project_id', 'position', 'parent_task_id'] as $field) {
            if (isset($data[$field])) {
                $task_data[$field] = intval($data[$field]);
            }
        }
        
        // Campos vazios ficam com o padrão definido na tabela
        foreach ($this->with_labor_cost($this->prepare_fields($data)) as $field => $value) {
            if ($value !== null && $value !== '') {
                $task_data[$field] = $value;
            }
        }
        
        $result = $wpdb->insert($this->table_name, $task_data);
        
        if ($result === false) {
            return new WP_Error('db_error', 'Erro ao criar tarefa: ' . $wpdb->last_error);
        }
        
        $task_id = $wpdb->insert_id;
        
        // Hook para extensibilidade
        do_action('ql_task_created', $task_id, $task_data);
        
        return $task_id;
    }
    
    /**
     * Pago por hora, o trabalho custa o valor da hora vezes as horas estimadas. Por hora não há recorrência
     * sem data para terminar: o total depende das horas
     */
    private function with_labor_cost($fields, $current = []) {
        $task = $fields + $current;
        if (($task['labor_basis'] ?? 'fixed') !== 'hour') {
            return $fields;
        }
        foreach (['labor_basis', 'hourly_rate', 'estimated_hours'] as $field) {
            if (array_key_exists($field, $fields) && $fields[$field] != ($current[$field] ?? null)) {
                $fields['labor_cost'] = round((float) ($task['hourly_rate'] ?? 0) * (float) ($task['estimated_hours'] ?? 0), 2);
                $fields['labor_recurring'] = 0;
                return $fields;
            }
        }
        // O valor calculado, ou ajustado às horas efetivas, não vem do formulário
        unset($fields['labor_cost']);
        return $fields;
    }
    
    /**
     * Trocar a previsão pelo valor das horas efetivas
     */
    public function adjust_labor_cost($task_id) {
        $task = $this->get_by_id($task_id);
        if (!$task || $task['work_type'] !== 'direct' || $task['labor_basis'] !== 'hour' || $task['actual_hours'] <= 0) {
            return new WP_Error('not_hourly', 'A tarefa não é remunerada por hora ou não tem horas registradas');
        }
        return $this->update($task_id, ['labor_cost' => round($task['hourly_rate'] * $task['actual_hours'], 2)], true);
    }
    
    /**
     * Validar os campos editáveis e traduzir os nomes usados nos formulários para as colunas da tabela.
     * Só devolve os campos presentes em $data; null limpa o campo.
     */
    private function prepare_fields($data) {
        $aliases = [
            'assignee_id' => 'assigned_user_id',
            'time_estimated' => 'estimated_hours',
            'score' => 'story_points'
        ];
        foreach ($aliases as $alias => $column) {
            if (array_key_exists($alias, $data) && !array_key_exists($column, $data)) {
                $data[$column] = $data[$alias];
            }
        }
        
        $sanitizers = [
            'title' => 'sanitize_text_field',
            'description' => 'wp_kses_post',
            'status' => 'sanitize_key',
            'priority' => 'sanitize_key',
            'assigned_user_id' => 'absint',
            'owner_id' => 'absint',
            'start_date' => 'sanitize_text_field',
            'due_date' => 'sanitize_text_field',
            'estimated_hours' => 'floatval',
            'actual_hours' => 'floatval',
            'story_points' => 'intval',
            'estimated_cost' => 'floatval',
            'actual_cost' => 'floatval',
            'expense_date' => 'sanitize_text_field',
            'expense_installments' => function($value) {
                return max(1, min(self::MAX_INSTALLMENTS, intval($value)));
            },
            'expense_interval' => function($value) {
                return isset(self::EXPENSE_INTERVALS[$value]) ? $value : 'mensal';
            },
            'expense_recurring' => function($value) {
                return $value ? 1 : 0;
            },
            'expense_min' => function($value) {
                return is_numeric($value) && $value > 0 ? round((float) $value, 2) : null;
            },
            'expense_max' => function($value) {
                return is_numeric($value) && $value > 0 ? round((float) $value, 2) : null;
            },
            'assigned_instance_id' => 'absint',
            'actions_sequential' => function($value) {
                return $value ? 1 : 0;
            },
            'work_type' => function($value) {
                return isset(QL_Work::get_work_types()[$value]) ? $value : '';
            },
            'work_payer' => 'sanitize_text_field',
            'labor_basis' => function($value) {
                return $value === 'hour' ? 'hour' : 'fixed';
            },
            'color' => 'sanitize_hex_color',
            'color_id' => 'sanitize_key',
            'tags' => 'sanitize_text_field',
            'reference' => 'sanitize_text_field'
        ];
        // O trabalho remunerado se paga do mesmo jeito que as despesas da tarefa
        foreach (['date', 'installments', 'interval', 'recurring', 'min', 'max'] as $field) {
            $sanitizers["labor_$field"] = $sanitizers["expense_$field"];
        }
        $sanitizers['labor_cost'] = $sanitizers['hourly_rate'] = function($value) {
            return is_numeric($value) && $value > 0 ? round((float) $value, 2) : 0;
        };
        $nullable = ['assigned_user_id', 'assigned_instance_id', 'owner_id', 'start_date', 'due_date', 'expense_date', 'labor_date', 'color'];
        
        $fields = [];
        foreach ($sanitizers as $field => $sanitizer) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            if (in_array($field, $nullable, true) && empty($data[$field])) {
                $fields[$field] = null;
            } elseif ($data[$field] !== null) {
                $fields[$field] = $sanitizer($data[$field]);
            }
        }
        
        return $fields;
    }
    
    /**
     * Gerar número único para tarefa
     */
    private function generate_task_number() {
        return 'QL-' . strtoupper(wp_generate_password(6, false, false));
    }
    
    /**
     * Obter próxima posição disponível
     */
    private function get_next_position($column_id) {
        global $wpdb;
        
        $max_position = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(position) FROM {$this->table_name} WHERE column_id = %d",
            $column_id
        ));
        
        return ($max_position !== null) ? $max_position + 1 : 0;
    }
    
    /**
     * Obter tarefa por ID completa com subtarefas e atividades
     */
    public function get_by_id($task_id) {
        global $wpdb;
        
        $task = $wpdb->get_row($wpdb->prepare(
            "SELECT t.*, 
                    u1.display_name as creator_name,
                    u1.user_email as creator_email,
                    u2.display_name as assigned_user_name,
                    u2.user_email as assigned_user_email,
                    c.name as column_name,
                    c.color as column_color,
                    b.name as board_name,
                    p.name as project_name,
                    i.name as assigned_instance_name,
                    parent.title as parent_title
             FROM {$this->table_name} t
             LEFT JOIN {$wpdb->users} u1 ON t.creator_id = u1.ID
             LEFT JOIN {$wpdb->users} u2 ON t.assigned_user_id = u2.ID
             LEFT JOIN {$wpdb->prefix}ql_columns c ON t.column_id = c.id
             LEFT JOIN {$wpdb->prefix}ql_boards b ON t.board_id = b.id
             LEFT JOIN {$wpdb->prefix}ql_projects p ON t.project_id = p.id
             LEFT JOIN {$wpdb->prefix}ql_instances i ON t.assigned_instance_id = i.id
             LEFT JOIN {$this->table_name} parent ON t.parent_task_id = parent.id
             WHERE t.id = %d",
            $task_id
        ), ARRAY_A);
        
        if (!$task) {
            return null;
        }
        
        // Nome usado pelos formulários de tarefa
        $task['assignee_id'] = $task['assigned_user_id'];
        
        $task['subtasks'] = $this->get_subtasks($task_id);
        
        // Adicionar atividades recentes
        $task['activities'] = $this->get_task_activities($task_id, 10);
        
        // Adicionar anexos
        $task['attachments'] = $this->get_task_attachments($task_id);
        
        return $task;
    }
    
    /**
     * Obter subtarefas de uma tarefa
     */
    public function get_subtasks($parent_task_id) {
        global $wpdb;
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT t.*, 
                    u1.display_name as creator_name,
                    u2.display_name as assigned_user_name,
                    c.name as column_name,
                    c.color as column_color
             FROM {$this->table_name} t
             LEFT JOIN {$wpdb->users} u1 ON t.creator_id = u1.ID
             LEFT JOIN {$wpdb->users} u2 ON t.assigned_user_id = u2.ID
             LEFT JOIN {$wpdb->prefix}ql_columns c ON t.column_id = c.id
             WHERE t.parent_task_id = %d
             ORDER BY t.position ASC, t.created_at ASC",
            $parent_task_id
        ), ARRAY_A);
    }
    
    /**
     * Obter atividades de uma tarefa
     */
    public function get_task_activities($task_id, $limit = 20) {
        global $wpdb;
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, u.display_name as user_name, u.user_email
             FROM {$wpdb->prefix}ql_task_activities a
             LEFT JOIN {$wpdb->users} u ON a.user_id = u.ID
             WHERE a.task_id = %d
             ORDER BY a.created_at DESC
             LIMIT %d",
            $task_id, $limit
        ), ARRAY_A);
    }
    
    /**
     * Obter anexos de uma tarefa
     */
    public function get_task_attachments($task_id) {
        global $wpdb;
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT a.*, u.display_name as uploader_name
             FROM {$wpdb->prefix}ql_attachments a
             LEFT JOIN {$wpdb->users} u ON a.user_id = u.ID
             WHERE a.task_id = %d
             ORDER BY a.created_at DESC",
            $task_id
        ), ARRAY_A);
    }
    
    /**
     * Uma subtarefa é uma tarefa dentro de outra, no mesmo quadro, e não se divide de novo:
     * o que ela tem são ações
     */
    public function create_subtask($parent_task_id, $data) {
        $parent = $this->get_by_id($parent_task_id);
        if (!$parent) {
            return new WP_Error('task_not_found', 'Tarefa não encontrada');
        }
        if ($parent['parent_task_id']) {
            return new WP_Error('nested_subtask', 'Uma subtarefa não tem subtarefas. Divida-a em ações');
        }
        
        // Começa no início do quadro, mesmo que a tarefa já tenha andado
        $column_id = $this->get_first_column($parent['board_id']) ?: $parent['column_id'];
        return $this->create(array_intersect_key($data, array_flip(['title', 'description', 'assigned_user_id', 'assigned_instance_id', 'estimated_hours', 'due_date', 'priority'])) + [
            'parent_task_id' => $parent['id'],
            'column_id' => $column_id,
            'board_id' => $parent['board_id'],
            'project_id' => $parent['project_id'],
            'work_type' => $parent['work_type'] === 'direct' ? '' : $parent['work_type']
        ]);
    }
    
    public function get_first_column($board_id) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}ql_columns WHERE board_id = %d ORDER BY position, id LIMIT 1", $board_id
        ));
    }
    
    /**
     * Atualizar tarefa
     */
    public function update($task_id, $data, $keep_labor_cost = false) {
        global $wpdb;
        
        // Verificar se tarefa existe
        $existing_task = $this->get_by_id($task_id);
        if (!$existing_task) {
            return new WP_Error('task_not_found', 'Tarefa não encontrada');
        }
        
        // Verificar permissões
        if (!current_user_can('edit_posts') && $existing_task['creator_id'] != get_current_user_id()) {
            return new WP_Error('insufficient_permissions', 'Sem permissão para editar esta tarefa');
        }
        
        $update_data = $this->prepare_fields($data);
        if (!$keep_labor_cost) {
            $update_data = $this->with_labor_cost($update_data, $existing_task);
        }
        $old_values = array_intersect_key($existing_task, $update_data);
        
        if (empty($update_data)) {
            return new WP_Error('no_data', 'Nenhum dado para atualizar');
        }
        
        $update_data['updated_at'] = current_time('mysql');
        
        $result = $wpdb->update(
            $this->table_name,
            $update_data,
            ['id' => $task_id],
            null,
            ['%d']
        );
        
        if ($result === false) {
            return new WP_Error('db_error', 'Erro ao atualizar tarefa: ' . $wpdb->last_error);
        }
        
        // Registrar atividades das mudanças
        foreach ($update_data as $field => $new_value) {
            if ($field === 'updated_at') continue;
            
            $old_value = $old_values[$field] ?? null;
            if ($old_value != $new_value) {
                $this->add_activity($task_id, 'field_change', "Campo '$field' alterado", [
                    'field' => $field,
                    'old_value' => $old_value,
                    'new_value' => $new_value
                ]);
            }
        }
        
        // Hook para extensibilidade
        do_action('ql_task_updated', $task_id, $update_data, $old_values);
        
        return true;
    }
    
    /**
     * Adicionar atividade à tarefa
     */
    public function add_activity($task_id, $activity_type, $content, $metadata = []) {
        global $wpdb;
        
        $activity_data = [
            'task_id' => intval($task_id),
            'user_id' => get_current_user_id(),
            'activity_type' => sanitize_text_field($activity_type),
            'content' => sanitize_text_field($content),
            'metadata' => json_encode($metadata),
            'created_at' => current_time('mysql')
        ];
        
        return $wpdb->insert(
            $wpdb->prefix . 'ql_task_activities',
            $activity_data
        );
    }
    
    /**
     * Adicionar comentário à tarefa
     */
    public function add_comment($task_id, $comment, $is_private = false) {
        return $this->add_activity($task_id, 'comment', $comment, [
            'is_private' => $is_private
        ]);
    }
    
    /**
     * Estado que a coluna representa. As colunas têm nomes livres: valem os nomes dos modelos e, sem
     * eles, a ordem. A primeira é o que está por começar; a última conclui, se nenhuma se chama "Concluída"
     */
    private function status_for_column($column) {
        global $wpdb;
        
        $matches = function($pattern, $name) {
            return (bool) preg_match('/^\s*(' . $pattern . ')\s*$/iu', (string) $name);
        };
        $done = 'conclu[ií]d[oa]s?';
        
        if ($matches($done, $column->name)) {
            return self::STATUS_COMPLETED;
        }
        if ($matches('backlog|(a|para) fazer', $column->name)) {
            return self::STATUS_OPEN;
        }
        
        $names = $wpdb->get_results($wpdb->prepare(
            "SELECT id, name FROM {$wpdb->prefix}ql_columns WHERE board_id = %d ORDER BY position ASC, id ASC",
            $column->board_id
        ));
        if ($names[0]->id == $column->id) {
            return self::STATUS_OPEN;
        }
        $has_done = array_filter($names, function($other) use ($matches, $done) {
            return $matches($done, $other->name);
        });
        if (!$has_done && end($names)->id == $column->id) {
            return self::STATUS_COMPLETED;
        }
        
        return $matches('(em )?revis[ãa]o|avalia[çc][ãa]o|valida[çc][ãa]o', $column->name)
            ? self::STATUS_REVIEW
            : self::STATUS_IN_PROGRESS;
    }
    
    /**
     * Mudar de coluna muda o estado. Reordenar na mesma coluna mantém o que foi escolhido no formulário,
     * e uma tarefa fechada continua fechada ao chegar à coluna de conclusão
     */
    private function match_status_to_column($task_id, $old_data, $column) {
        if ($old_data['column_id'] == $column->id) {
            return;
        }
        
        $status = $this->status_for_column($column);
        if ($status === $old_data['status'] || ($status === self::STATUS_COMPLETED && $old_data['status'] === self::STATUS_CLOSED)) {
            return;
        }
        $this->update($task_id, ['status' => $status]);
    }
    
    /**
     * Mudar o estado e levar a tarefa à primeira coluna que o representa, se houver
     */
    public function set_status_and_column($task_id, $board_id, $status) {
        global $wpdb;
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_columns WHERE board_id = %d ORDER BY position, id", $board_id
        )) as $column) {
            if ($this->status_for_column($column) === $status) {
                $this->move_to_column($task_id, $column->id);
                break;
            }
        }
        // Já estava na coluna, ou nenhuma representa o estado
        if ($this->get_by_id($task_id)['status'] !== $status) {
            $this->update($task_id, ['status' => $status]);
        }
    }
    
    /**
     * Mover tarefa para outra coluna
     */
    public function move_to_column($task_id, $column_id, $position = null) {
        global $wpdb;
        
        // Verificar se coluna existe
        $column = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_columns WHERE id = %d",
            $column_id
        ));
        
        if (!$column) {
            return new WP_Error('column_not_found', 'Coluna não encontrada');
        }
        
        // Se posição não especificada, usar final da coluna
        if ($position === null) {
            $position = $this->get_next_position($column_id);
        }
        
        $old_data = $this->get_by_id($task_id);
        
        $result = $wpdb->update(
            $this->table_name,
            [
                'column_id' => $column_id,
                'position' => $position,
                'updated_at' => current_time('mysql')
            ],
            ['id' => $task_id],
            ['%d', '%d', '%s'],
            ['%d']
        );
        
        if ($result !== false) {
            // Registrar atividade
            $this->add_activity($task_id, 'moved', "Tarefa movida para coluna '{$column->name}'", [
                'old_column_id' => $old_data['column_id'],
                'new_column_id' => $column_id,
                'old_column_name' => $old_data['column_name'],
                'new_column_name' => $column->name
            ]);
            
            do_action('ql_task_moved', $task_id, $column_id, $old_data['column_id']);
            
            $this->match_status_to_column($task_id, $old_data, $column);
        }
        
        return $result !== false;
    }
    
    /**
     * Excluir tarefa
     */
    public function delete($task_id) {
        global $wpdb;
        
        $task = $this->get_by_id($task_id);
        if (!$task) {
            return new WP_Error('task_not_found', 'Tarefa não encontrada');
        }
        
        // Verificar permissões
        if (!current_user_can('delete_posts') && $task['creator_id'] != get_current_user_id()) {
            return new WP_Error('insufficient_permissions', 'Sem permissão para excluir esta tarefa');
        }
        
        // As horas são o registro do trabalho das pessoas
        if (QL_Work::has_entries($task_id)) {
            return new WP_Error('has_hours', 'A tarefa tem horas registradas e não pode ser excluída. Mude o estado para Fechada');
        }
        
        // As subtarefas continuam, como tarefas
        $wpdb->update($this->table_name, ['parent_task_id' => null], ['parent_task_id' => $task_id]);
        
        foreach (['ql_attachments', 'ql_task_activities', 'ql_task_actions'] as $table) {
            $wpdb->delete($wpdb->prefix . $table, ['task_id' => $task_id], ['%d']);
        }
        
        $result = $wpdb->delete($this->table_name, ['id' => $task_id], ['%d']);
        
        if ($result !== false) {
            do_action('ql_task_deleted', $task_id, $task);
        }
        
        return $result !== false;
    }
    
    /**
     * Obter tarefas por coluna
     */
    public function get_by_column($column_id) {
        global $wpdb;
        
        $tasks = $wpdb->get_results($wpdb->prepare(
            "SELECT t.*, 
                    u1.display_name as creator_name,
                    COALESCE(u2.display_name, i.name) as assigned_user_name,
                    parent.title as parent_title,
                    (SELECT COUNT(*) FROM {$this->table_name} s WHERE s.parent_task_id = t.id) as subtask_count,
                    (SELECT COUNT(*) FROM {$this->table_name} s WHERE s.parent_task_id = t.id AND s.status IN ('completed', 'closed')) as subtasks_done,
                    ml.done as moodle_done, ml.total as moodle_total
             FROM {$this->table_name} t
             LEFT JOIN {$wpdb->prefix}ql_moodle_tasks ml ON ml.task_id = t.id
             LEFT JOIN {$wpdb->users} u1 ON t.creator_id = u1.ID
             LEFT JOIN {$wpdb->users} u2 ON t.assigned_user_id = u2.ID
             LEFT JOIN {$wpdb->prefix}ql_instances i ON t.assigned_instance_id = i.id
             LEFT JOIN {$this->table_name} parent ON t.parent_task_id = parent.id
             WHERE t.column_id = %d
             ORDER BY t.position ASC, t.created_at DESC",
            $column_id
        ), ARRAY_A);
        
        return $tasks ?: [];
    }

    /**
     * Obter tarefas de um quadro
     */
    public function get_by_board($board_id) {
        return $this->get_tasks_where('t.board_id = %d', [$board_id], 't.column_id ASC, t.position ASC');
    }
    
    /**
     * Obter tarefas atribuídas a um usuário
     */
    public function get_user_tasks($user_id) {
        return $this->get_tasks_where('t.assigned_user_id = %d', [$user_id], 't.due_date IS NULL, t.due_date ASC');
    }
    
    /**
     * Buscar tarefas por título ou descrição.
     * Não filtra por acesso: quem chama deve verificar o project_id de cada resultado.
     */
    public function search($search_term) {
        global $wpdb;
        $like = '%' . $wpdb->esc_like($search_term) . '%';
        
        return $this->get_tasks_where('(t.title LIKE %s OR t.description LIKE %s)', [$like, $like], 't.updated_at DESC');
    }
    
    private function get_tasks_where($where, $params, $order) {
        global $wpdb;
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT t.*, 
                    u1.display_name as creator_name,
                    u2.display_name as assigned_user_name
             FROM {$this->table_name} t
             LEFT JOIN {$wpdb->users} u1 ON t.creator_id = u1.ID
             LEFT JOIN {$wpdb->users} u2 ON t.assigned_user_id = u2.ID
             WHERE {$where}
             ORDER BY {$order}",
            $params
        ), ARRAY_A) ?: [];
    }
    
    /**
     * Excluir as tarefas de um quadro, com seus anexos, ações e atividades. As horas registradas ficam
     */
    public function delete_by_board($board_id) {
        global $wpdb;
        
        foreach (['ql_attachments', 'ql_task_activities', 'ql_task_actions'] as $table) {
            $wpdb->query($wpdb->prepare(
                "DELETE x FROM {$wpdb->prefix}{$table} x
                 JOIN {$this->table_name} t ON t.id = x.task_id
                 WHERE t.board_id = %d",
                $board_id
            ));
        }
        
        return $wpdb->delete($this->table_name, ['board_id' => $board_id], ['%d']) !== false;
    }
}
