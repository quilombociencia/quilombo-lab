<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Avisos do Laboratório: tarefas, finanças e participação.
 *
 * Quem entrega é o Moodle, como notificação dele, e cada pessoa escolhe lá como receber cada tipo. Os avisos entram em uma
 * fila e saem em segundo plano; se o Moodle não responder, saem depois. Quem não tem conta ligada ao Moodle recebe por e-mail.
 *
 * Parte dos avisos nasce de um acontecimento (uma tarefa atribuída); a outra, de uma verificação periódica do que está
 * à espera de alguém (um lançamento a efetivar). O event_key impede que o mesmo aviso chegue duas vezes à mesma pessoa.
 */
class QL_Notifications {
    
    const HOOK = 'ql_notifications_send';
    const SCAN_HOOK = 'ql_notifications_scan';
    const ERROR_OPTION = 'ql_notifications_error';
    const NONCE = 'ql_notification_test';
    
    /** Por quanto tempo insistir na entrega */
    const KEEP_TRYING = 3 * DAY_IN_SECONDS;
    
    /** Avisos do mesmo tipo, de uma vez, para a mesma pessoa: acima disso viram um só */
    const MAX_SEPARATE = 3;
    
    const BATCH = 10;
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('init', [$this, 'schedule'], 30);
        add_action(self::HOOK, [$this, 'deliver']);
        add_action(self::SCAN_HOOK, [$this, 'run']);
        add_action('admin_post_ql_notification_test', [$this, 'handle_test']);
        
        add_action('ql_task_created', [$this, 'on_task_created'], 10, 2);
        add_action('ql_task_updated', [$this, 'on_task_updated'], 10, 3);
        add_action('ql_send_assembly_notification', [$this, 'on_assembly_convocation'], 10, 2);
    }
    
    public static function get_types() {
        return [
            'task' => __('Tarefas', 'quilombo-lab'),
            'finance' => __('Finanças', 'quilombo-lab'),
            'participation' => __('Participação', 'quilombo-lab')
        ];
    }
    
    public function schedule() {
        if (!wp_next_scheduled(self::SCAN_HOOK)) {
            wp_schedule_event(time() + MINUTE_IN_SECONDS, 'ql_quinze_minutos', self::SCAN_HOOK);
        }
    }
    
    public static function is_enabled() {
        return (bool) QL_Config::get('general', 'enable_notifications', true);
    }
    
    private static function wants($user_id) {
        $preferences = get_user_meta($user_id, 'ql_user_preferences', true);
        return !is_array($preferences) || !empty($preferences['notifications_enabled'] ?? true);
    }
    
    // ----------------------------------------------------------------------- Fila
    
    /**
     * Avisar cada pessoa uma única vez sobre este acontecimento
     *
     * @param string $type task, finance ou participation
     * @param string $key identifica o acontecimento
     * @param int[] $user_ids
     * @param string $subject o que fazer, em uma linha
     */
    public static function add($type, $key, $user_ids, $subject, $text, $url = '') {
        global $wpdb;
        if (!self::is_enabled()) {
            return 0;
        }
        
        $added = 0;
        foreach (array_unique(array_filter(array_map('intval', $user_ids))) as $user_id) {
            if (!get_userdata($user_id) || QL_User_Sync::is_inactive($user_id) || !self::wants($user_id)) {
                continue;
            }
            $added += (int) $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->prefix}ql_notifications (type, event_key, user_id, subject, message, url, status, created_at)
                 VALUES (%s, %s, %d, %s, %s, %s, 'pending', %s)",
                $type, mb_substr($key, 0, 120), $user_id, mb_substr(preg_replace('/\s+/u', ' ', $subject), 0, 250), $text, $url, current_time('mysql', true)
            ));
        }
        if ($added && !wp_next_scheduled(self::HOOK)) {
            wp_schedule_single_event(time(), self::HOOK);
        }
        return $added;
    }
    
    /** A cada 15 minutos: prazos, o que está à espera de alguém e o que ainda não saiu */
    public function run() {
        global $wpdb;
        foreach ([[QL_Participation::get_instance(), 'process_deadlines'], [$this, 'scan'], [$this, 'deliver']] as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                error_log('Quilombo Lab, avisos: ' . $e->getMessage());
            }
        }
        // O registro serve para não repetir avisos: um ano basta
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}ql_notifications WHERE status <> 'pending' AND created_at < %s", gmdate('Y-m-d H:i:s', time() - YEAR_IN_SECONDS)
        ));
    }
    
    /** Entregar a fila. Um processo por vez */
    public function deliver() {
        global $wpdb;
        $table = $wpdb->prefix . 'ql_notifications';
        $lock = $table . '_deliver';
        if (!self::is_enabled() || !$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            return;
        }
        
        try {
            $wpdb->query($wpdb->prepare(
                "UPDATE $table SET status = 'failed' WHERE status = 'pending' AND created_at < %s", gmdate('Y-m-d H:i:s', time() - self::KEEP_TRYING)
            ));
            $rows = $wpdb->get_results(
                "SELECT n.*, MAX(m.moodle_user_id) AS moodle_user_id FROM $table n
                 LEFT JOIN {$wpdb->prefix}ql_user_mappings m ON m.wp_user_id = n.user_id AND m.moodle_user_id > 0
                 WHERE n.status = 'pending' GROUP BY n.id ORDER BY n.id LIMIT 500"
            );
            
            $moodle = [];
            foreach (self::group($rows) as $message) {
                if ($message['moodle_user_id']) {
                    $moodle[] = $message;
                } else {
                    $this->finish($message['ids'], $this->send_email($message) ? 'sent' : null, 'email');
                }
            }
            foreach (array_chunk($moodle, self::BATCH) as $batch) {
                if (!$this->send_to_moodle($batch)) {
                    break; // O Moodle não respondeu: os demais esperam a próxima vez
                }
            }
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
    
    /** Um por aviso; muitos do mesmo tipo para a mesma pessoa saem juntos */
    private static function group($rows) {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row->user_id . $row->type][] = $row;
        }
        $messages = [];
        foreach ($groups as $group) {
            $first = $group[0];
            $common = ['user_id' => (int) $first->user_id, 'moodle_user_id' => (int) $first->moodle_user_id, 'type' => $first->type];
            if (count($group) <= self::MAX_SEPARATE) {
                foreach ($group as $row) {
                    $messages[] = $common + ['id' => (int) $row->id, 'ids' => [(int) $row->id], 'subject' => $row->subject, 'text' => $row->message, 'url' => $row->url];
                }
                continue;
            }
            $lines = array_map(fn($row) => '- ' . $row->subject . ($row->url ? "\n  " . $row->url : ''), $group);
            $messages[] = $common + [
                // O último: se a entrega se repetir com avisos novos no grupo, o Moodle não a toma pela anterior
                'id' => (int) end($group)->id,
                'ids' => array_map('intval', array_column($group, 'id')),
                'subject' => sprintf(__('%1$d avisos de %2$s no Laboratório', 'quilombo-lab'), count($group), mb_strtolower(self::get_types()[$first->type])),
                'text' => implode("\n\n", $lines),
                'url' => admin_url('admin.php?page=' . ['task' => 'quilombo-lab', 'finance' => 'gestao-coletiva', 'participation' => QL_Participation::PAGE][$first->type])
            ];
        }
        return $messages;
    }
    
    /** @return bool o Moodle respondeu */
    private function send_to_moodle($batch) {
        $by_id = array_column($batch, null, 'id');
        try {
            $results = QL_Moodle_Integration::get_instance()->send_notifications(array_map(fn($message) => [
                'id' => $message['id'], 'userid' => $message['moodle_user_id'], 'type' => $message['type'],
                'subject' => $message['subject'], 'text' => $message['text'], 'url' => $message['url']
            ], $batch));
        } catch (Exception $e) {
            update_option(self::ERROR_OPTION, ['time' => time(), 'message' => $e->getMessage()], false);
            return false;
        }
        
        $errors = 0;
        foreach ((array) $results as $result) {
            $message = $by_id[$result['id'] ?? 0] ?? null;
            if (!$message) {
                continue;
            }
            // disabled: tipo desligado pela administração do Moodle. nouser: conta suspensa ou excluída lá
            $status = ['sent' => 'sent', 'disabled' => 'skipped', 'nouser' => 'skipped'][$result['status'] ?? ''] ?? null;
            $errors += (int) ($status === null);
            $this->finish($message['ids'], $status, 'moodle');
        }
        if ($errors) {
            update_option(self::ERROR_OPTION, ['time' => time(), 'message' => sprintf(__('O Moodle não conseguiu entregar %d avisos', 'quilombo-lab'), $errors)], false);
        } else {
            delete_option(self::ERROR_OPTION);
        }
        return true;
    }
    
    private function send_email($message) {
        $user = get_userdata($message['user_id']);
        return $user && is_email($user->user_email) && wp_mail(
            $user->user_email, $message['subject'], $message['text'] . ($message['url'] ? "\n\n" . $message['url'] : '')
        );
    }
    
    /** Sem resultado, continua na fila */
    private function finish($ids, $status, $channel) {
        global $wpdb;
        if ($status) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}ql_notifications SET status = %s, channel = %s, sent_at = %s WHERE id IN (" . implode(',', array_map('intval', $ids)) . ')',
                $status, $channel, current_time('mysql', true)
            ));
        }
    }
    
    // -------------------------------------------------------------------- Tarefas
    
    public function on_task_created($task_id, $data) {
        $this->task_assigned((int) $task_id, $data, []);
    }
    
    public function on_task_updated($task_id, $data, $old) {
        $this->task_assigned((int) $task_id, $data, $old);
    }
    
    /** Quem atribuiu não é avisado. Das atividades do Moodle, ele mesmo avisa */
    private function task_assigned($task_id, $data, $old) {
        global $wpdb;
        $people = [];
        if (!empty($data['assigned_user_id']) && (int) $data['assigned_user_id'] !== (int) ($old['assigned_user_id'] ?? 0)) {
            $people = [(int) $data['assigned_user_id']];
        } elseif (!empty($data['assigned_instance_id']) && (int) $data['assigned_instance_id'] !== (int) ($old['assigned_instance_id'] ?? 0)) {
            $people = array_keys(QL_Responsibility_System::get_people((int) $data['assigned_instance_id']));
        }
        $people = array_diff($people, [get_current_user_id()]);
        $task = $people ? self::get_tasks($wpdb->prepare('t.id = %d', $task_id))[0] ?? null : null;
        if (!$task) {
            return;
        }
        $subject = $task->assigned_user_id
            ? sprintf(__('Tarefa para você: %s', 'quilombo-lab'), $task->title)
            : sprintf(__('Tarefa para %1$s: %2$s', 'quilombo-lab'), $task->instance_name, $task->title);
        self::add('task', "task:$task_id:assigned:" . current_time('Ymd'), $people, $subject, self::describe_task($task), self::task_url($task));
    }
    
    private static function get_tasks($where) {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT t.id, t.title, t.due_date, t.assigned_user_id, t.assigned_instance_id, p.name AS project_name, c.board_id, i.name AS instance_name
             FROM {$wpdb->prefix}ql_tasks t
             JOIN {$wpdb->prefix}ql_projects p ON p.id = t.project_id
             LEFT JOIN {$wpdb->prefix}ql_columns c ON c.id = t.column_id
             LEFT JOIN {$wpdb->prefix}ql_instances i ON i.id = t.assigned_instance_id
             WHERE $where AND t.status NOT IN ('completed', 'closed', 'cancelled') AND p.status NOT IN ('archived', 'completed', 'cancelled')
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}ql_moodle_tasks ml WHERE ml.task_id = t.id)"
        );
    }
    
    private static function describe_task($task) {
        $lines = [sprintf(__('Projeto: %s', 'quilombo-lab'), $task->project_name)];
        if ($task->due_date) {
            $lines[] = sprintf(__('Prazo: %s', 'quilombo-lab'), mysql2date('d/m/Y', $task->due_date));
        }
        return implode("\n", $lines);
    }
    
    private static function task_url($task) {
        return admin_url($task->board_id ? 'admin.php?page=quilombo-lab-kanban&board_id=' . (int) $task->board_id : 'admin.php?page=quilombo-lab');
    }
    
    // ------------------------------------------------- O que está à espera de alguém
    
    public function scan() {
        // Aviso não chega de madrugada
        $hour = (int) current_time('G');
        if (!self::is_enabled() || $hour < 8 || $hour >= 22) {
            return;
        }
        $this->scan_tasks();
        $this->scan_assemblies();
        if (class_exists('GC_Lancamento') && class_exists('GC_Contestacao') && class_exists('GC_Permissao')) {
            $this->scan_entries();
            $this->scan_finance_contestations();
        }
    }
    
    private function scan_tasks() {
        global $wpdb;
        $today = current_time('Y-m-d');
        $tomorrow = current_datetime()->modify('+1 day')->format('Y-m-d');
        $due = $wpdb->prepare(
            '(t.assigned_user_id > 0 OR t.assigned_instance_id > 0) AND t.due_date IS NOT NULL AND DATE(t.due_date) BETWEEN %s AND %s', $today, $tomorrow
        );
        foreach (self::get_tasks($due) as $task) {
            $day = substr($task->due_date, 0, 10);
            self::add('task', "task:{$task->id}:due:$day",
                $task->assigned_user_id ? [$task->assigned_user_id] : array_keys(QL_Responsibility_System::get_people($task->assigned_instance_id)),
                sprintf($day === $today ? __('O prazo termina hoje: %s', 'quilombo-lab') : __('O prazo termina amanhã: %s', 'quilombo-lab'), $task->title),
                self::describe_task($task), self::task_url($task));
        }
    }
    
    /** Convocação e véspera das assembleias que vêm de trilhas do Moodle */
    private function scan_assemblies() {
        global $wpdb;
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_instances WHERE type = %s AND status = 'scheduled' AND JSON_VALUE(metadata, '$.starts_at') > %d",
            QL_Assemblies::TYPE, time()
        )) as $assembly) {
            $starts_at = (int) json_decode($assembly->metadata, true)['starts_at'];
            $people = array_column(QL_Instances::get_instance()->get_instance_members($assembly->id), 'user_id');
            $text = sprintf(__('Período: %s', 'quilombo-lab'), QL_Assemblies::get_period($assembly));
            $url = admin_url('admin.php?page=quilombo-lab-instances');
            // Se a data mudar, vale avisar de novo. Na véspera, um aviso só
            $kind = $starts_at - time() <= DAY_IN_SECONDS ? 'eve' : 'called';
            self::add('participation', "assembly:{$assembly->id}:$kind:$starts_at", $people, sprintf(
                $kind === 'eve' ? __('A assembleia começa em menos de 24 horas: %s', 'quilombo-lab') : __('Assembleia convocada: %s', 'quilombo-lab'), $assembly->name
            ), $text, $url);
        }
    }
    
    /** Assembleia convocada por aqui */
    public function on_assembly_convocation($user_id, $data) {
        $lines = array_filter([
            empty($data['scheduled_date']) ? '' : sprintf(__('Data: %s', 'quilombo-lab'), mysql2date('d/m/Y', $data['scheduled_date']) . ' ' . ($data['scheduled_time'] ?? '')),
            empty($data['location']) ? '' : sprintf(__('Local: %s', 'quilombo-lab'), $data['location']),
            empty($data['agenda']) ? '' : sprintf(__('Pauta: %s', 'quilombo-lab'), $data['agenda'])
        ]);
        self::add('participation', 'assembly:' . (int) $data['assembly_id'] . ':called', [$user_id],
            sprintf(__('Assembleia convocada: %s', 'quilombo-lab'), $data['assembly_name']), implode("\n", $lines), admin_url('admin.php?page=quilombo-lab-instances'));
    }
    
    // ------------------------------------------------------------------- Finanças
    
    /**
     * Quem cuida disso no fundo pelos papéis que tem. A administração do site só entra quando não há mais ninguém
     * @param string $action efetivar ou administrar
     */
    private static function get_fund_people($action, $fund_id, $except = []) {
        static $cache = [];
        if (!isset($cache["$action-$fund_id"])) {
            $fund = GC_Projeto::get_by_id($fund_id);
            $project_id = (int) ($fund->ql_project_id ?? 0);
            $people = [];
            if ($project_id) {
                $people = QL_Scope::get_people_with(QL_Scope::ACTIONS[$action], $project_id);
            } elseif ($fund) {
                foreach (GC_Projeto::get_members($fund_id) as $member) {
                    if (in_array($member->role, GC_Permissao::PAPEIS[$action], true)) {
                        $people[] = (int) $member->usuario_id;
                    }
                }
            }
            $cache["$action-$fund_id"] = $fund ? $people : null;
        }
        $people = $cache["$action-$fund_id"];
        if ($people === null) {
            return [];
        }
        return array_diff($people, $except) ?: array_diff(array_map('intval', get_users(['role' => 'administrator', 'fields' => 'ID'])), $except);
    }
    
    private static function describe_entry($entry) {
        return sprintf(
            __("Lançamento %1\$s: %2\$s\nValor: R$ %3\$s\nFundo: %4\$s", 'quilombo-lab'),
            $entry->numero_unico, $entry->descricao_curta, number_format((float) $entry->valor, 2, ',', '.'), $entry->fundo
        );
    }
    
    /** Lançamentos previstos cujo dia chegou: a despesa espera o comprovante de quem lançou e, depois, a efetivação por outra pessoa */
    private function scan_entries() {
        global $wpdb;
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT l.*, f.nome AS fundo FROM {$wpdb->prefix}gc_lancamentos l JOIN {$wpdb->prefix}gc_projetos f ON f.id = l.projeto_id
             WHERE l.estado = 'previsto' AND l.data_criacao < %s ORDER BY l.id LIMIT 500",
            current_datetime()->modify('+1 day')->format('Y-m-d 00:00:00')
        )) as $entry) {
            $url = admin_url('admin.php?page=gc-lancamentos&action=ver&id=' . (int) $entry->id);
            if (GC_Lancamento::falta_comprovante($entry)) {
                self::add('finance', "entry:{$entry->id}:receipt", [$entry->autor_id],
                    sprintf(__('Anexe o comprovante: %s', 'quilombo-lab'), $entry->descricao_curta), self::describe_entry($entry), $url);
                continue;
            }
            $editors = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT usuario_id FROM {$wpdb->prefix}gc_historico_edicoes WHERE lancamento_id = %d AND campo_alterado IN ('valor', 'tipo')", $entry->id
            ));
            self::add('finance', "entry:{$entry->id}:confirm",
                self::get_fund_people('efetivar', (int) $entry->projeto_id, array_map('intval', array_merge([$entry->autor_id], $editors))),
                sprintf($entry->tipo === 'receita' ? __('Confira e efetive a receita: %s', 'quilombo-lab') : __('Confira e efetive a despesa: %s', 'quilombo-lab'), $entry->descricao_curta),
                self::describe_entry($entry), $url);
        }
    }
    
    /** Contestações de lançamentos: cada etapa espera uma pessoa diferente */
    private function scan_finance_contestations() {
        global $wpdb;
        foreach ($wpdb->get_results(
            "SELECT c.id AS contestation_id, c.autor_id AS contestation_author, c.estado AS stage, l.*, f.nome AS fundo, f.ql_project_id
             FROM {$wpdb->prefix}gc_contestacoes c
             JOIN {$wpdb->prefix}gc_lancamentos l ON l.id = c.lancamento_id
             JOIN {$wpdb->prefix}gc_projetos f ON f.id = l.projeto_id
             WHERE c.estado IN ('pendente', 'respondida', 'em_disputa', 'votacao_aberta') ORDER BY c.id LIMIT 500"
        ) as $item) {
            $author = (int) $item->contestation_author;
            $managers = fn($except) => self::get_fund_people('administrar', (int) $item->projeto_id, $except);
            switch ($item->stage) {
                case 'pendente':
                    $people = array_merge($managers([$author]), $item->tipo === 'despesa' && (int) $item->autor_id !== $author ? [$item->autor_id] : []);
                    $subject = __('Responda à contestação do lançamento: %s', 'quilombo-lab');
                    break;
                case 'respondida':
                    $people = [$author];
                    $subject = __('Sua contestação foi respondida. Aceite ou conteste a resposta: %s', 'quilombo-lab');
                    break;
                case 'em_disputa':
                    $people = $managers([]);
                    $subject = __('Publique a disputa para votação: %s', 'quilombo-lab');
                    break;
                default:
                    $people = $item->ql_project_id
                        ? array_column(QL_Project::get_instance()->get_project_members((int) $item->ql_project_id), 'user_id')
                        : array_column(GC_Projeto::get_members((int) $item->projeto_id), 'usuario_id');
                    $subject = __('Vote na disputa sobre o lançamento: %s', 'quilombo-lab');
            }
            self::add('finance', "finance-contestation:{$item->contestation_id}:{$item->stage}", $people, sprintf($subject, $item->descricao_curta),
                self::describe_entry($item), admin_url('admin.php?page=gc-contestacoes&lancamento_id=' . (int) $item->id));
        }
    }
    
    // ----------------------------------------------------------------------- Telas
    
    public static function get_moodle_preferences_url() {
        $url = rtrim((string) QL_Config::get('integration', 'moodle_url', ''), '/');
        return $url ? $url . '/message/notificationpreferences.php' : '';
    }
    
    /** Na página do Moodle: como anda a entrega, e um teste */
    public function render() {
        global $wpdb;
        $counts = array_map('intval', array_column($wpdb->get_results($wpdb->prepare(
            "SELECT status, COUNT(*) AS n FROM {$wpdb->prefix}ql_notifications WHERE created_at > %s GROUP BY status", gmdate('Y-m-d H:i:s', time() - WEEK_IN_SECONDS)
        )), 'n', 'status'));
        $error = get_option(self::ERROR_OPTION, []);
        ?>
        <div id="ql-notifications">
            <h3><?php _e('Avisos do Laboratório pelo Moodle', 'quilombo-lab'); ?></h3>
            <p><?php _e('Tarefas atribuídas, prazos, lançamentos a efetivar, contestações, consultas e assembleias chegam como notificações do Moodle. Cada pessoa escolhe lá como receber cada tipo. Quem não tem conta ligada ao Moodle recebe por e-mail.', 'quilombo-lab'); ?></p>
            <?php if (!self::is_enabled()): ?>
                <p>⚠️ <?php _e('Os avisos estão desligados nas configurações gerais do Laboratório.', 'quilombo-lab'); ?></p>
            <?php endif; ?>
            <p><?php echo esc_html(sprintf(
                __('Últimos 7 dias: %1$d entregues, %2$d na fila, %3$d sem entrega.', 'quilombo-lab'),
                $counts['sent'] ?? 0, $counts['pending'] ?? 0, ($counts['failed'] ?? 0) + ($counts['skipped'] ?? 0)
            )); ?></p>
            <?php if ($error): ?>
                <p>⚠️ <?php echo esc_html(wp_date('d/m/Y H:i', $error['time']) . ': ' . $error['message']); ?></p>
            <?php endif; ?>
            <?php if (isset($_GET['ql_teste'])): ?>
                <p><strong><?php echo $_GET['ql_teste'] === 'sent'
                    ? esc_html__('Aviso de teste entregue. Confira o sino no Moodle ou o seu e-mail.', 'quilombo-lab')
                    : esc_html__('O aviso de teste não foi entregue. Veja se os avisos estão ligados nas configurações e no seu perfil.', 'quilombo-lab'); ?></strong></p>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ql_notification_test">
                <?php wp_nonce_field(self::NONCE); ?>
                <button class="button"><?php _e('Enviar um aviso de teste para mim', 'quilombo-lab'); ?></button>
            </form>
        </div>
        <?php
    }
    
    public function handle_test() {
        global $wpdb;
        if (!current_user_can('manage_options')) {
            wp_die(__('Permissões insuficientes', 'quilombo-lab'), 403);
        }
        check_admin_referer(self::NONCE);
        $key = 'test:' . wp_generate_uuid4();
        self::add('participation', $key, [get_current_user_id()], __('Aviso de teste do Laboratório', 'quilombo-lab'),
            __('Se você recebeu esta mensagem, os avisos do Laboratório estão funcionando.', 'quilombo-lab'), admin_url('admin.php?page=quilombo-lab'));
        $this->deliver();
        $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}ql_notifications WHERE event_key = %s", $key));
        wp_safe_redirect(admin_url('admin.php?page=quilombo-lab-moodle&ql_teste=' . ($status === 'sent' ? 'sent' : 'no') . '#ql-notifications'));
        exit;
    }
}
