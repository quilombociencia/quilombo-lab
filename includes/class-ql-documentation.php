<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tarefas de documentação: formulários que alguém preenche, alguém avalia e que ficam registrados no projeto.
 *
 * Pedido de criação: qualquer pessoa cadastrada propõe uma trilha. Aprovado, a trilha é criada no Moodle, oculta, com quem
 * pediu como guia, e o projeto nasce ainda não publicado.
 * Submissão: a guia entrega a trilha montada. Aprovada, a trilha fica visível na Escola e o projeto, no Laboratório.
 *
 * Avaliam as pessoas com os papéis Orientação, Documentação ou Gestão no coletivo. Cada avaliação e cada trilha a submeter
 * é também uma tarefa no quadro.
 */
class QL_Documentation {
    
    const PAGE = 'quilombo-lab-documentacao';
    const ACTION = 'ql_documentation';
    
    const DRAFT = 'draft';
    const SUBMITTED = 'submitted';
    const CHANGES = 'changes';
    const APPROVED = 'approved';
    const VETOED = 'vetoed';
    const WITHDRAWN = 'withdrawn';
    
    /** Ainda não terminou: não se abre outro no lugar */
    const OPEN = [self::DRAFT, self::SUBMITTED, self::CHANGES];
    
    const REVIEWERS = ['orientacao', 'documentacao', 'gestao'];
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('admin_post_' . self::ACTION, [$this, 'handle_form']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        // Antes de quem publica a página e cria o fundo
        add_action('ql_project_created', [$this, 'prepare_project'], 1, 3);
        // Trilhas aprovadas que o Moodle não pôde criar ou publicar na hora
        add_action('ql_moodle_groups_sync', [$this, 'finish_pending'], 16);
    }
    
    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'ql_documentation';
    }
    
    public static function get_url($args = []) {
        return add_query_arg(['page' => self::PAGE] + $args, admin_url('admin.php'));
    }
    
    public static function get_status_labels() {
        return [
            self::DRAFT => __('Rascunho', 'quilombo-lab'),
            self::SUBMITTED => __('Em avaliação', 'quilombo-lab'),
            self::CHANGES => __('Devolvido para ajustes', 'quilombo-lab'),
            self::APPROVED => __('Aprovado', 'quilombo-lab'),
            self::VETOED => __('Vetado', 'quilombo-lab'),
            self::WITHDRAWN => __('Retirado', 'quilombo-lab')
        ];
    }
    
    // -------------------------------------------------------------------- Consulta
    
    private static function prepare($row) {
        if ($row) {
            foreach (['id', 'project_id', 'course_id', 'author_id', 'task_id', 'author_task_id'] as $field) {
                $row->$field = (int) $row->$field;
            }
            $row->answers = json_decode((string) $row->answers, true) ?: [];
            $row->history = json_decode((string) $row->history, true) ?: [];
        }
        return $row;
    }
    
    public static function get($id) {
        global $wpdb;
        return self::prepare($wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id)));
    }
    
    private static function find($where, ...$values) {
        global $wpdb;
        $sql = 'SELECT * FROM ' . self::table() . " WHERE $where ORDER BY updated_at DESC, id DESC LIMIT 200";
        return array_map([self::class, 'prepare'], $wpdb->get_results($values ? $wpdb->prepare($sql, ...$values) : $sql));
    }
    
    public static function get_mine($user_id) {
        return self::find('author_id = %d', $user_id);
    }
    
    /** Tudo o que já foi enviado, para quem avalia */
    public static function get_received() {
        return self::find('submitted_at IS NOT NULL');
    }
    
    /** O pedido que deu origem ao projeto */
    public static function get_request_of($project_id) {
        return self::find('project_id = %d AND form = %s AND status = %s', $project_id, QL_Documentation_Forms::REQUEST, self::APPROVED)[0] ?? null;
    }
    
    // ------------------------------------------------------------------- Quem pode
    
    private static function get_collective_id() {
        return (int) (QL_Public::get_collective_project()['id'] ?? 0);
    }
    
    /** Orientação, Documentação e Gestão do coletivo. Sem ninguém nesses papéis, a administração do site */
    public static function get_reviewers() {
        $collective = self::get_collective_id();
        $people = $collective ? QL_Scope::get_people_with(self::REVIEWERS, $collective) : [];
        return $people ?: array_values(array_filter(
            array_map('intval', get_users(['role' => 'administrator', 'fields' => 'ID'])), fn($id) => !QL_User_Sync::is_inactive($id)
        ));
    }
    
    public static function is_reviewer($user_id) {
        return $user_id && !QL_User_Sync::is_inactive($user_id)
            && (user_can($user_id, 'manage_options') || in_array((int) $user_id, self::get_reviewers(), true));
    }
    
    /** Ninguém avalia o que fez, a não ser que não haja mais ninguém para avaliar */
    public static function can_review($item, $user_id) {
        return $item->status === self::SUBMITTED && self::is_reviewer($user_id)
            && ($item->author_id !== (int) $user_id || !array_diff(self::get_reviewers(), [(int) $user_id]));
    }
    
    public static function can_edit($item, $user_id) {
        return $item->author_id === (int) $user_id && in_array($item->status, [self::DRAFT, self::CHANGES], true);
    }
    
    /** Rascunho é só de quem escreve. Depois de aprovado, também de quem participa do projeto */
    public static function can_view($item, $user_id) {
        return $item->author_id === (int) $user_id
            || ($item->submitted_at && self::is_reviewer($user_id))
            || ($item->status === self::APPROVED && $item->project_id && QL_Project::get_instance()->user_has_access($item->project_id, $user_id));
    }
    
    /**
     * Projetos que a pessoa guia e cuja trilha ela pode submeter agora
     * @return array número do projeto => objeto com id, name, type e course_id
     */
    public static function get_submittable($user_id) {
        global $wpdb;
        if (!$user_id || QL_User_Sync::is_inactive($user_id)) {
            return [];
        }
        $projects = [];
        foreach ($wpdb->get_results(
            "SELECT id, name, settings, moodle_course_id FROM {$wpdb->prefix}ql_projects
             WHERE moodle_course_id > 1 AND is_coletivo = 0 AND status <> 'archived' AND " . QL_Deleted_Courses::sql_exists() . ' ORDER BY name'
        ) as $row) {
            $type = (json_decode((string) $row->settings, true) ?: [])['trilha_type'] ?? '';
            if (isset(QL_Documentation_Forms::get_types()[$type]) && in_array('guia', QL_Scope::get_roles($user_id, $row->id), true)) {
                $projects[(int) $row->id] = (object) ['id' => (int) $row->id, 'name' => $row->name, 'type' => $type, 'course_id' => (int) $row->moodle_course_id];
            }
        }
        // Uma submissão por vez, e uma trilha aprovada não precisa de outra
        return $projects ? array_diff_key($projects, array_flip($wpdb->get_col($wpdb->prepare(
            'SELECT DISTINCT project_id FROM ' . self::table() . ' WHERE form = %s AND status IN (%s, %s, %s, %s)',
            QL_Documentation_Forms::SUBMISSION, self::APPROVED, ...self::OPEN
        )))) : [];
    }
    
    // --------------------------------------------------------------------- Mudanças
    
    private static function add_event($item, $event, $note = '') {
        $item->history[] = ['time' => time(), 'user' => get_current_user_id(), 'event' => $event, 'note' => $note];
        return wp_json_encode($item->history);
    }
    
    /** Mudar a situação só se ela ainda é a que a pessoa viu. @return bool */
    private static function change($item, $values) {
        global $wpdb;
        $set = [];
        foreach ($values + ['updated_at' => current_time('mysql', true)] as $field => $value) {
            $set[] = $wpdb->prepare("$field = %s", $value);
        }
        $where = $wpdb->prepare(' WHERE id = %d AND status = %s', $item->id, $item->status);
        // Valores iguais aos que já estavam não contam como mudança para o banco
        return $wpdb->query('UPDATE ' . self::table() . ' SET ' . implode(', ', $set) . $where)
            || $wpdb->get_var('SELECT 1 FROM ' . self::table() . $where);
    }
    
    private static function stale() {
        return new WP_Error('stale', __('A situação mudou enquanto você escrevia. Confira e tente de novo.', 'quilombo-lab'));
    }
    
    /**
     * Guardar o rascunho ou enviar
     * @param array $data id ou, em um novo, form e type ou project_id; e as respostas
     * @return int|WP_Error número do formulário
     */
    public function save($data, $send) {
        global $wpdb;
        $user_id = get_current_user_id();
        if (!$user_id || QL_User_Sync::is_inactive($user_id)) {
            return new WP_Error('forbidden', __('Entre com a sua conta para continuar.', 'quilombo-lab'));
        }
        
        $item = !empty($data['id']) ? self::get((int) $data['id']) : null;
        if (!empty($data['id'])) {
            if (!$item || !self::can_edit($item, $user_id)) {
                return new WP_Error('forbidden', __('Este formulário não pode mais ser mudado.', 'quilombo-lab'));
            }
        } else {
            $item = self::start($data, $user_id);
            if (is_wp_error($item)) {
                return $item;
            }
        }
        
        $answers = QL_Documentation_Forms::read($item->form, $item->trail_type, (array) ($data['answers'] ?? []));
        $missing = $send ? QL_Documentation_Forms::get_missing($item->form, $item->trail_type, $answers) : [];
        $title = $item->form === QL_Documentation_Forms::REQUEST ? ($answers['titulo'] ?: __('Trilha sem nome', 'quilombo-lab')) : $item->title;
        
        // Com algo faltando, o que foi escrito fica no rascunho
        $values = ['title' => $title, 'answers' => wp_json_encode($answers)];
        if (!$item->id) {
            $now = current_time('mysql', true);
            $inserted = $wpdb->insert(self::table(), $values + [
                'request_key' => wp_generate_uuid4(), 'form' => $item->form, 'trail_type' => $item->trail_type, 'author_id' => $user_id,
                'project_id' => $item->project_id, 'course_id' => $item->course_id, 'status' => self::DRAFT, 'history' => '[]',
                'created_at' => $now, 'updated_at' => $now
            ]);
            if (!$inserted) {
                return new WP_Error('db_error', __('Não foi possível guardar o formulário.', 'quilombo-lab'));
            }
            $item = self::get($wpdb->insert_id);
        } elseif (!self::change($item, $values)) {
            return self::stale();
        }
        
        if ($missing) {
            return new WP_Error('missing', sprintf(__('Guardado como rascunho. Para enviar, falta preencher: %s.', 'quilombo-lab'), implode('; ', $missing)), $item->id);
        }
        if ($send) {
            $item = self::get($item->id);
            if (!self::change($item, ['status' => self::SUBMITTED, 'submitted_at' => current_time('mysql', true), 'history' => self::add_event($item, self::SUBMITTED)])) {
                return self::stale();
            }
            $this->on_submitted(self::get($item->id));
        }
        return $item->id;
    }
    
    private static function start($data, $user_id) {
        $form = (string) ($data['form'] ?? '');
        $item = (object) ['id' => 0, 'form' => $form, 'trail_type' => (string) ($data['type'] ?? ''), 'title' => '', 'project_id' => null, 'course_id' => null];
        if ($form === QL_Documentation_Forms::SUBMISSION) {
            $project = self::get_submittable($user_id)[(int) ($data['project_id'] ?? 0)] ?? null;
            if (!$project) {
                return new WP_Error('forbidden', __('Só quem guia a trilha pode submetê-la, uma vez de cada vez.', 'quilombo-lab'));
            }
            $item->trail_type = $project->type;
            $item->title = $project->name;
            $item->project_id = $project->id;
            $item->course_id = $project->course_id;
        } elseif ($form !== QL_Documentation_Forms::REQUEST || !isset(QL_Documentation_Forms::get_types()[$item->trail_type])) {
            return new WP_Error('invalid', __('Formulário inválido.', 'quilombo-lab'));
        }
        return $item;
    }
    
    private function on_submitted($item) {
        $is_request = $item->form === QL_Documentation_Forms::REQUEST;
        if (!$is_request) {
            self::finish_task($this->find_author_task($item));
        }
        $task_id = self::add_task(self::get_collective_id(), $is_request
            ? sprintf(__('Avaliar o pedido da trilha: %s', 'quilombo-lab'), $item->title)
            : sprintf(__('Avaliar a submissão da trilha: %s', 'quilombo-lab'), $item->title), $item);
        self::change($item, ['task_id' => $task_id]);
        
        QL_Notifications::add('task', "documentation:{$item->id}:submitted:" . count($item->history), array_diff(self::get_reviewers(), [$item->author_id]) ?: self::get_reviewers(),
            $is_request ? sprintf(__('Pedido de trilha para avaliar: %s', 'quilombo-lab'), $item->title) : sprintf(__('Trilha para avaliar: %s', 'quilombo-lab'), $item->title),
            sprintf(__('Tipo: %1$s. Enviado por %2$s.', 'quilombo-lab'), QL_Documentation_Forms::get_types()[$item->trail_type][0], self::get_name($item->author_id)),
            self::get_url(['ver' => $item->id]));
    }
    
    /** @return true|WP_Error */
    public function withdraw($id) {
        $item = self::get($id);
        if (!$item || $item->author_id !== get_current_user_id() || !in_array($item->status, self::OPEN, true)) {
            return new WP_Error('forbidden', __('Este formulário não pode mais ser retirado.', 'quilombo-lab'));
        }
        if (!self::change($item, ['status' => self::WITHDRAWN, 'history' => self::add_event($item, self::WITHDRAWN)])) {
            return self::stale();
        }
        self::finish_task($item->task_id);
        return true;
    }
    
    /**
     * Aprovar, devolver ou vetar
     * @return string|WP_Error mensagem para a pessoa
     */
    public function review($id, $decision, $note) {
        $item = self::get($id);
        if (!$item || !self::can_review($item, get_current_user_id())) {
            return new WP_Error('forbidden', __('Você não pode avaliar este formulário agora.', 'quilombo-lab'));
        }
        if (!in_array($decision, [self::APPROVED, self::CHANGES, self::VETOED], true)) {
            return new WP_Error('invalid', __('Escolha uma decisão.', 'quilombo-lab'));
        }
        $note = mb_substr(trim(sanitize_textarea_field($note)), 0, QL_Documentation_Forms::TEXTAREA_LENGTH);
        if ($note === '' && $decision !== self::APPROVED) {
            return new WP_Error('missing_note', __('Explique o motivo a quem enviou.', 'quilombo-lab'));
        }
        if (!self::change($item, ['status' => $decision, 'history' => self::add_event($item, $decision, $note)])) {
            return self::stale();
        }
        self::finish_task($item->task_id);
        
        $item = self::get($id);
        $pending = $decision === self::APPROVED ? $this->finish($item) : null;
        $subjects = [
            self::APPROVED => __('Aprovado: %s', 'quilombo-lab'),
            self::CHANGES => __('Ajuste e envie de novo: %s', 'quilombo-lab'),
            self::VETOED => __('Vetado: %s', 'quilombo-lab')
        ];
        QL_Notifications::add('task', "documentation:{$item->id}:$decision:" . count($item->history), array_diff([$item->author_id], [get_current_user_id()]),
            sprintf($subjects[$decision], $item->title),
            QL_Documentation_Forms::get_labels()[$item->form] . ($note !== '' ? "\n" . sprintf(__('Avaliação: %s', 'quilombo-lab'), $note) : ''),
            self::get_url(['ver' => $item->id]));
        
        if (is_wp_error($pending)) {
            return sprintf(__('Aprovado, mas falta uma etapa no Moodle. %s. O Laboratório tenta de novo a cada sincronização.', 'quilombo-lab'), rtrim($pending->get_error_message(), '. '));
        }
        return $decision === self::APPROVED
            ? ($item->form === QL_Documentation_Forms::REQUEST ? __('Aprovado. A trilha foi criada, ainda oculta, e quem pediu é guia dela.', 'quilombo-lab') : __('Aprovado. A trilha está publicada.', 'quilombo-lab'))
            : __('Avaliação enviada.', 'quilombo-lab');
    }
    
    // ------------------------------------------------------------- Depois de aprovado
    
    /** Aprovado, e o Moodle ainda não fez a parte dele */
    public static function is_pending($item) {
        return $item->status === self::APPROVED && !$item->finished_at;
    }
    
    /** @return true|WP_Error */
    public function finish($item) {
        return $item->form === QL_Documentation_Forms::REQUEST ? $this->create_trail($item) : $this->publish_trail($item);
    }
    
    /** @return true|WP_Error */
    private function create_trail($item) {
        $course_id = $item->course_id;
        if (!$course_id) {
            $course_id = QL_Moodle_Push::get_instance()->create_trail(
                $item->request_key, $item->trail_type, $item->title, (string) ($item->answers['apresentacao'] ?? ''), $item->author_id
            );
            if (is_wp_error($course_id)) {
                return $course_id;
            }
            // Antes do projeto: é por este número que prepare_project() o reconhece
            self::change($item, ['course_id' => $course_id]);
        }
        try {
            $synced = QL_Moodle_Integration::get_instance()->sync_course($course_id, 30);
        } catch (Exception $e) {
            return new WP_Error('sync_failed', $e->getMessage());
        }
        if (empty($synced['project_id'])) {
            return new WP_Error('sync_running', __('A trilha foi criada, e o projeto será criado na próxima sincronização.', 'quilombo-lab'));
        }
        QL_Moodle_Push::get_instance()->sync_soon();
        
        $project_id = (int) $synced['project_id'];
        $task_id = $item->author_task_id ?: self::add_task($project_id, sprintf(__('Montar a trilha e submetê-la: %s', 'quilombo-lab'), $item->title), $item, $item->author_id);
        self::change($item, ['project_id' => $project_id, 'author_task_id' => $task_id, 'finished_at' => current_time('mysql', true)]);
        return true;
    }
    
    /** @return true|WP_Error */
    private function publish_trail($item) {
        $published = QL_Moodle_Push::get_instance()->publish_trail($item->course_id, $item->title);
        if (is_wp_error($published)) {
            return $published;
        }
        $project = QL_Project::get_instance()->get_by_id($item->project_id);
        if ($project && in_array($project['status'], ['initial', 'forming'], true)) {
            QL_Project::get_instance()->activate_project($item->project_id);
        }
        QL_Moodle_Push::get_instance()->sync_soon();
        self::change($item, ['finished_at' => current_time('mysql', true)]);
        return true;
    }
    
    /** O projeto de uma trilha pedida aqui nasce sem publicar, e responde por ele quem pediu */
    public function prepare_project($project_id, $data = [], $course = null) {
        global $wpdb;
        // Se a resposta do Moodle se perdeu, o pedido ainda não sabe o número da trilha, mas ela traz a chave do pedido
        $key = preg_replace('/^quilombolab_/', '', (string) ($course['idnumber'] ?? ''), 1, $found);
        $author_id = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT d.author_id FROM ' . self::table() . " d JOIN {$wpdb->prefix}ql_projects p ON p.moodle_course_id = d.course_id OR d.request_key = %s
             WHERE p.id = %d AND d.form = %s AND d.status = %s LIMIT 1", $found ? $key : '-', $project_id, QL_Documentation_Forms::REQUEST, self::APPROVED
        ));
        if ($author_id) {
            $wpdb->update($wpdb->prefix . 'ql_projects', ['status' => 'initial', 'creator_id' => $author_id], ['id' => $project_id]);
        }
    }
    
    public function finish_pending() {
        if (!QL_Moodle_Push::is_enabled()) {
            return;
        }
        foreach (self::find('status = %s AND finished_at IS NULL', self::APPROVED) as $item) {
            $this->finish($item);
        }
    }
    
    // ---------------------------------------------------------------------- Tarefas
    
    /** A tarefa é do sistema: qualquer pessoa que avalie pode concluí-la. @return int */
    private static function as_system($callback) {
        $user_id = get_current_user_id();
        wp_set_current_user(0);
        try {
            return $callback();
        } finally {
            wp_set_current_user($user_id);
        }
    }
    
    private static function add_task($project_id, $title, $item, $user_id = 0) {
        global $wpdb;
        $board_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}ql_boards WHERE project_id = %d ORDER BY is_default DESC, id LIMIT 1", $project_id
        ));
        $column_id = $board_id ? QL_Task::get_instance()->get_first_column($board_id) : 0;
        if (!$column_id) {
            return 0;
        }
        $task_id = self::as_system(fn() => QL_Task::get_instance()->create([
            'title' => $title,
            'description' => '<a href="' . esc_url(self::get_url($user_id ? [] : ['ver' => $item->id])) . '">' . esc_html__('Abrir em Documentação', 'quilombo-lab') . '</a>',
            'project_id' => $project_id, 'board_id' => $board_id, 'column_id' => $column_id
        ] + ($user_id ? ['assigned_user_id' => $user_id] : [])));
        return is_wp_error($task_id) ? 0 : (int) $task_id;
    }
    
    private static function finish_task($task_id) {
        $task = $task_id ? QL_Task::get_instance()->get_by_id($task_id) : null;
        if (!$task || in_array($task['status'], ['completed', 'closed', 'cancelled'], true)) {
            return;
        }
        self::as_system(fn() => QL_Task::get_instance()->set_status_and_column($task_id, (int) $task['board_id'], 'completed'));
    }
    
    private function find_author_task($item) {
        $request = self::get_request_of($item->project_id);
        return $request ? $request->author_task_id : 0;
    }
    
    // ------------------------------------------------------------------------ Telas
    
    public static function get_name($user_id) {
        $user = get_userdata($user_id);
        return $user ? $user->display_name : __('Conta excluída', 'quilombo-lab');
    }
    
    public function enqueue() {
        if (($_GET['page'] ?? '') === self::PAGE) {
            wp_enqueue_style('ql-participation', QL_PLUGIN_URL . 'assets/css/participation.css', [], QL_PLUGIN_VERSION);
        }
    }
    
    public function handle_form() {
        check_admin_referer(self::ACTION);
        $data = wp_unslash($_POST);
        $id = (int) ($data['id'] ?? 0);
        $back = self::get_url($id ? ['ver' => $id] : []);
        $draft = [];
        switch ((string) ($data['op'] ?? '')) {
            case 'draft':
            case 'send':
                $result = $this->save($data, $data['op'] === 'send');
                $saved = is_wp_error($result) ? (int) $result->get_error_data() : $result;
                if (is_wp_error($result)) {
                    $back = $saved ? self::get_url(['editar' => $saved]) : (wp_get_referer() ?: $back);
                    // Não foi guardado: o que a pessoa escreveu volta ao formulário
                    $draft = $saved ? [] : (array) ($data['answers'] ?? []);
                } else {
                    $back = self::get_url($data['op'] === 'send' ? ['ver' => $saved] : ['editar' => $saved]);
                    $result = $data['op'] === 'send' ? __('Enviado para avaliação.', 'quilombo-lab') : __('Rascunho guardado.', 'quilombo-lab');
                }
                break;
            case 'review':
                $result = $this->review($id, (string) ($data['decision'] ?? ''), (string) ($data['note'] ?? ''));
                $draft = is_wp_error($result) ? ['note' => (string) ($data['note'] ?? ''), 'decision' => (string) ($data['decision'] ?? '')] : [];
                break;
            case 'withdraw':
                $result = $this->withdraw($id);
                $result = is_wp_error($result) ? $result : __('Retirado.', 'quilombo-lab');
                break;
            case 'finish':
                $item = self::get($id);
                $result = $item && self::is_pending($item) && self::is_reviewer(get_current_user_id()) ? $this->finish($item)
                    : new WP_Error('forbidden', __('Não há etapa pendente.', 'quilombo-lab'));
                $result = is_wp_error($result) ? $result : __('Etapa concluída no Moodle.', 'quilombo-lab');
                break;
            default:
                $result = new WP_Error('invalid', __('Pedido inválido', 'quilombo-lab'));
        }
        set_transient(self::ACTION . '_' . get_current_user_id(), [
            'type' => is_wp_error($result) ? 'error' : 'success', 'text' => is_wp_error($result) ? $result->get_error_message() : $result, 'draft' => $draft
        ], 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect($back);
        exit;
    }
    
    public static function open_form($op, $id = 0) {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ql-part-form">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <?php if ($op): ?><input type="hidden" name="op" value="<?php echo esc_attr($op); ?>"><?php endif; ?>
            <input type="hidden" name="id" value="<?php echo (int) $id; ?>">
            <?php wp_nonce_field(self::ACTION, '_wpnonce', true); ?>
        <?php
    }
    
    /** Respostas iniciais de uma submissão: o que o pedido aprovado já dizia nos mesmos campos */
    private static function get_first_answers($item) {
        $request = $item->form === QL_Documentation_Forms::SUBMISSION ? self::get_request_of($item->project_id) : null;
        return $request ? array_intersect_key($request->answers, array_flip(['conteudos', 'avaliacao', 'metodologia', 'etica', 'continuidade'])) : [];
    }
    
    /** Na página do projeto no painel: os formulários aprovados dele */
    public static function render_project_links($project_id) {
        $items = array_filter(self::find('project_id = %d AND status = %s', $project_id, self::APPROVED), fn($item) => self::can_view($item, get_current_user_id()));
        if ($items) {
            echo '<h2>' . esc_html__('Documentação da trilha', 'quilombo-lab') . '</h2><ul>';
            foreach ($items as $item) {
                printf('<li><a href="%s">%s</a></li>', esc_url(self::get_url(['ver' => $item->id])), esc_html(QL_Documentation_Forms::get_labels()[$item->form]));
            }
            echo '</ul>';
        }
    }
    
    public function render_page() {
        $user_id = get_current_user_id();
        $key = self::ACTION . '_' . $user_id;
        $message = get_transient($key) ?: ['type' => '', 'text' => '', 'draft' => []];
        delete_transient($key);
        
        $view = 'list';
        $item = null;
        if (isset($_GET['ver']) || isset($_GET['editar'])) {
            $item = self::get((int) ($_GET['ver'] ?? $_GET['editar']));
            if ($item && isset($_GET['editar']) && self::can_edit($item, $user_id)) {
                $view = 'form';
            } elseif ($item && self::can_view($item, $user_id)) {
                $view = 'item';
            } else {
                $message = ['type' => 'error', 'text' => __('Não encontrado, ou você não tem acesso a ele.', 'quilombo-lab'), 'draft' => []];
            }
        } elseif (isset($_GET['novo'])) {
            $item = self::start(['form' => sanitize_key($_GET['novo']), 'type' => sanitize_key($_GET['tipo'] ?? ''), 'project_id' => (int) ($_GET['projeto'] ?? 0)], $user_id);
            if (is_wp_error($item)) {
                $message = ['type' => 'error', 'text' => $item->get_error_message(), 'draft' => []];
            } else {
                $view = 'form';
                $item->answers = self::get_first_answers($item);
            }
        }
        include QL_PLUGIN_PATH . 'templates/admin-documentation.php';
    }
}
