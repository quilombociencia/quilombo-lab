<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * O que o Moodle mostra do Lab, só para consulta: a página "Projeto" de cada trilha e o bloco "Minhas tarefas" do Painel.
 *
 * O complemento do Moodle pede os dados a cada visita, com a mesma assinatura dos avisos, e não os guarda.
 * Cada pessoa vê lá o que já pode ver aqui: o Moodle informa quem é, e as permissões são as deste site.
 */
class QL_Moodle_Page {
    
    const ROUTE = '/course-project';
    const TASKS_ROUTE = '/my-tasks';
    
    /** Tarefas mostradas por coluna: as demais ficam no Lab */
    const MAX_TASKS = 30;
    
    /** Tarefas no bloco do Painel */
    const MAX_MY_TASKS = 10;
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('rest_api_init', [$this, 'register_route']);
    }
    
    public function register_route() {
        foreach ([self::ROUTE => 'handle', self::TASKS_ROUTE => 'handle_tasks'] as $route => $method) {
            register_rest_route('quilombo-lab/v1', $route, [
                'methods' => 'POST',
                'callback' => [$this, $method],
                'permission_callback' => [QL_Moodle_Notices::get_instance(), 'check_signature']
            ]);
        }
    }
    
    public function handle($request) {
        $data = $request->get_json_params();
        // Um aviso assinado não serve para pedir dados
        if (($data['action'] ?? '') !== 'project') {
            return new WP_Error('ql_invalid_action', __('Pedido inválido', 'quilombo-lab'), ['status' => 400]);
        }
        nocache_headers();
        return $this->get_data((int) ($data['course'] ?? 0), (int) ($data['user'] ?? 0));
    }
    
    public function handle_tasks($request) {
        $data = $request->get_json_params();
        if (($data['action'] ?? '') !== 'tasks') {
            return new WP_Error('ql_invalid_action', __('Pedido inválido', 'quilombo-lab'), ['status' => 400]);
        }
        nocache_headers();
        return $this->get_my_tasks((int) ($data['user'] ?? 0));
    }
    
    /** Agir como a pessoa do Moodle. Sem conta ligada, ou com a conta inativa, é um visitante: 0 */
    private function become($moodle_user_id) {
        global $wpdb;
        $user_id = $moodle_user_id > 0 ? (int) $wpdb->get_var($wpdb->prepare(
            "SELECT wp_user_id FROM {$wpdb->prefix}ql_user_mappings WHERE moodle_user_id = %d", $moodle_user_id
        )) : 0;
        if ($user_id && (!get_userdata($user_id) || QL_User_Sync::is_inactive($user_id))) {
            $user_id = 0;
        }
        wp_set_current_user($user_id);
        return $user_id;
    }
    
    /**
     * Tarefas abertas atribuídas à pessoa e atividades que ela ainda não concluiu, nos projetos em andamento que pode ver
     */
    public function get_my_tasks($moodle_user_id) {
        global $wpdb;
        $user_id = $this->become($moodle_user_id);
        if (!$user_id) {
            return ['linked' => false, 'tasks' => [], 'more' => 0, 'url' => ''];
        }
        
        $today = current_time('Y-m-d');
        $can_view = [];
        $tasks = [];
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.title, t.due_date, t.project_id, c.board_id, p.name AS project_name, p.moodle_course_id, ml.url AS activity_url
             FROM {$wpdb->prefix}ql_tasks t
             JOIN {$wpdb->prefix}ql_projects p ON p.id = t.project_id
             LEFT JOIN {$wpdb->prefix}ql_columns c ON c.id = t.column_id
             LEFT JOIN {$wpdb->prefix}ql_moodle_tasks ml ON ml.task_id = t.id
             WHERE ((t.assigned_user_id = %d AND t.status <> 'completed') OR " . QL_Moodle_Tasks::pending_sql() . ")
                AND t.status NOT IN ('cancelled', 'closed') AND p.status NOT IN ('archived', 'completed', 'cancelled')
             ORDER BY t.due_date IS NULL, t.due_date, t.id", $user_id, $user_id
        )) as $task) {
            $can_view[$task->project_id] ??= QL_Project::current_user_can_view($task->project_id);
            if (!$can_view[$task->project_id]) {
                continue;
            }
            $due = $task->due_date ? substr($task->due_date, 0, 10) : '';
            $tasks[] = [
                'title' => $task->title,
                'project' => $task->project_name,
                'course' => (int) $task->moodle_course_id,
                'activity' => (bool) $task->activity_url,
                'url' => $task->activity_url ?: ($task->board_id ? admin_url('admin.php?page=quilombo-lab-kanban&board_id=' . $task->board_id) : ''),
                'due' => $due ? mysql2date('d/m/Y', $due) : '',
                'late' => $due && $due < $today
            ];
        }
        return [
            'linked' => true,
            'tasks' => array_slice($tasks, 0, self::MAX_MY_TASKS),
            'more' => max(0, count($tasks) - self::MAX_MY_TASKS),
            'url' => admin_url('admin.php?page=quilombo-lab')
        ];
    }
    
    /**
     * O projeto da trilha, como a pessoa do Moodle o vê. status: ok, none (sem projeto) ou restricted (sem acesso)
     */
    public function get_data($course_id, $moodle_user_id) {
        global $wpdb;
        $project = $course_id > 0 ? $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_projects WHERE moodle_course_id = %d ORDER BY id LIMIT 1", $course_id
        )) : null;
        if (!$project) {
            return ['status' => 'none'];
        }
        
        $user_id = $this->become($moodle_user_id);
        
        $published = $project->visibility === 'public' && !in_array($project->status, QL_Public::UNPUBLISHED_STATUSES, true);
        if (!$published && !QL_Project::current_user_can_view($project->id)) {
            return ['status' => 'restricted'];
        }
        $is_member = QL_Project::current_user_is_member($project->id);
        
        $boards = $this->get_boards($project->id, $user_id, $is_member);
        $tasks = array_sum(array_column($boards, 'total'));
        $done = array_sum(array_column($boards, 'done'));
        return [
            'status' => 'ok',
            'name' => $project->name,
            'url' => $published ? QL_Public::get_project_url($project->id, $project->slug) : '',
            'linked' => $user_id > 0,
            'documentationurl' => $user_id > 0 ? QL_Documentation::get_url() : '',
            'tasks' => $tasks,
            'done' => $done,
            'boards' => $boards,
            'instances' => $this->get_instances($project->id, $user_id),
            'finance' => $this->get_finance($project->id)
        ];
    }
    
    private function get_boards($project_id, $user_id, $is_member) {
        global $wpdb;
        $pending = $user_id ? array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT p.task_id FROM {$wpdb->prefix}ql_moodle_task_progress p JOIN {$wpdb->prefix}ql_tasks t ON t.id = p.task_id
             WHERE p.user_id = %d AND p.completed = 0 AND t.project_id = %d", $user_id, $project_id
        ))) : [];
        $links = array_column($wpdb->get_results($wpdb->prepare(
            "SELECT task_id, url FROM {$wpdb->prefix}ql_moodle_tasks WHERE project_id = %d AND task_id > 0", $project_id
        )), 'url', 'task_id');
        $today = current_time('Y-m-d');
        
        $boards = [];
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, name FROM {$wpdb->prefix}ql_boards WHERE project_id = %d AND COALESCE(status, 'active') = 'active' ORDER BY is_default DESC, id", $project_id
        ));
        foreach ($rows as $row) {
            $board = [
                'name' => $row->name,
                // O quadro completo é do painel, que pede login
                'url' => $is_member ? admin_url('admin.php?page=quilombo-lab-kanban&board_id=' . $row->id) : '',
                'total' => 0, 'done' => 0, 'columns' => []
            ];
            foreach (QL_Column::get_instance()->get_by_board($row->id) as $column) {
                $tasks = [];
                foreach ($column['tasks'] as $task) {
                    $done = in_array($task['status'], ['completed', 'closed'], true);
                    $board['total']++;
                    $board['done'] += (int) $done;
                    $due = $task['due_date'] ? substr($task['due_date'], 0, 10) : '';
                    $tasks[] = [
                        'title' => $task['title'],
                        'done' => $done,
                        'due' => $due && !$done ? mysql2date('d/m/Y', $due) : '',
                        'late' => $due && !$done && $due < $today,
                        // Como na página pública, os nomes são só de quem participa
                        'assignee' => $is_member ? (string) $task['assigned_user_name'] : '',
                        'mine' => !$done && $user_id && ((int) $task['assigned_user_id'] === $user_id || in_array((int) $task['id'], $pending, true)),
                        'progress' => (int) $task['moodle_total'] ? QL_Moodle_Tasks::progress_text($task['moodle_done'], $task['moodle_total']) : '',
                        'url' => $links[$task['id']] ?? ''
                    ];
                }
                // Com muitas tarefas, as da pessoa e as abertas vêm antes
                if (count($tasks) > self::MAX_TASKS) {
                    usort($tasks, fn($a, $b) => [$b['mine'], $a['done']] <=> [$a['mine'], $b['done']]);
                }
                $board['columns'][] = [
                    'name' => $column['name'],
                    'color' => $column['color'],
                    'count' => count($tasks),
                    'more' => max(0, count($tasks) - self::MAX_TASKS),
                    'tasks' => array_slice($tasks, 0, self::MAX_TASKS)
                ];
            }
            $boards[] = $board;
        }
        return $boards;
    }
    
    /** Círculos, núcleos e assembleias do projeto */
    private function get_instances($project_id, $user_id) {
        global $wpdb;
        $instances = [];
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT id, type, name, status, metadata FROM {$wpdb->prefix}ql_instances
             WHERE project_id = %d AND type IN ('circulo', 'nucleo', 'assembleia') AND status NOT IN ('archived', 'deleted')
             ORDER BY FIELD(type, 'assembleia', 'nucleo', 'circulo'), name", $project_id
        )) as $instance) {
            // As pessoas de um núcleo são também as dos círculos que o formam
            $people = $instance->type === 'nucleo'
                ? array_map('intval', array_keys(QL_Responsibility_System::get_people($instance->id)))
                : array_map('intval', array_column(QL_Instances::get_instance()->get_instance_members($instance->id), 'user_id'));
            $is_assembly = $instance->type === QL_Assemblies::TYPE;
            $instances[] = [
                'type' => QL_Instances::INSTANCE_TYPES[$instance->type]['label'],
                'name' => $instance->name,
                'state' => $is_assembly ? (QL_Assemblies::get_status_labels()[$instance->status] ?? '') : '',
                'period' => $is_assembly ? QL_Assemblies::get_period($instance) : '',
                'people' => count($people),
                'mine' => $user_id && in_array($user_id, $people, true)
            ];
        }
        return $instances;
    }
    
    /** Totais do fundo na Gestão Coletiva, ou null se ela não está ativa ou a pessoa não pode vê-lo */
    private function get_finance($project_id) {
        global $wpdb;
        if (!class_exists('GC_Permissao') || !method_exists('GC_Projeto', 'get_financial_summary')) {
            return null;
        }
        $fund = $wpdb->get_row($wpdb->prepare("SELECT id, slug FROM {$wpdb->prefix}gc_projetos WHERE ql_project_id = %d", $project_id));
        if (!$fund || !GC_Permissao::pode('ver', $fund->id)) {
            return null;
        }
        $summary = GC_Projeto::get_financial_summary($fund->id);
        $money = fn($value) => ($value < 0 ? '-' : '') . 'R$ ' . number_format(abs((float) $value), 2, ',', '.');
        return [
            'income' => $money($summary->total_receitas),
            'expenses' => $money($summary->total_despesas),
            'balance' => $money($summary->saldo_atual),
            'planned' => (int) $summary->lancamentos_pendentes,
            'url' => home_url('/projeto/' . $fund->slug . '/lancamentos/')
        ];
    }
}
