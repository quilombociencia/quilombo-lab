<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Avisos imediatos do Moodle: uma trilha mudou, e só ela é sincronizada, sem esperar a rotina de 15 minutos.
 *
 * O aviso traz só os números das trilhas, com assinatura. Os dados vêm sempre da consulta ao Moodle.
 */
class QL_Moodle_Notices {
    
    const SECRET_OPTION = 'ql_moodle_notice_secret';
    const PENDING_OPTION = 'ql_moodle_notice_pending';
    const LAST_OPTION = 'ql_moodle_notice_last';
    const HOOK = 'ql_moodle_notices';
    const ROUTE = '/moodle-notice';
    const MAX_AGE = 300;
    
    /** O que mudou na trilha. Cada nível inclui os anteriores */
    const ACTIVITIES = 0;
    const PEOPLE = 1;
    const COURSE = 2;
    /** A trilha foi excluída: só resta arquivar o projeto */
    const DELETED = 3;
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('rest_api_init', [$this, 'register_route']);
        add_action(self::HOOK, [$this, 'process']);
    }
    
    /** Funciona com qualquer estrutura de links permanentes */
    public static function get_url() {
        return home_url('/?rest_route=/quilombo-lab/v1' . self::ROUTE);
    }
    
    public static function get_secret() {
        $secret = (string) get_option(self::SECRET_OPTION, '');
        if ($secret === '') {
            $secret = wp_generate_password(48, false);
            update_option(self::SECRET_OPTION, $secret, false);
        }
        return $secret;
    }
    
    public function register_route() {
        register_rest_route('quilombo-lab/v1', self::ROUTE, [
            'methods' => 'POST',
            'callback' => [$this, 'handle'],
            'permission_callback' => [$this, 'check_signature']
        ]);
    }
    
    public function check_signature($request) {
        $secret = (string) get_option(self::SECRET_OPTION, '');
        $time = (int) ($request->get_json_params()['time'] ?? 0);
        return $secret !== ''
            && hash_equals(hash_hmac('sha256', $request->get_body(), $secret), (string) $request->get_header('X-Quilombo-Signature'))
            && abs(time() - $time) <= self::MAX_AGE;
    }
    
    /**
     * Responder logo, para não atrasar quem está usando o Moodle, e só então sincronizar
     */
    public function handle($request) {
        $data = $request->get_json_params();
        if (!empty($data['test'])) {
            return ['ok' => true];
        }
        if (!$this->receive($data['courses'] ?? [], $data['changed'] ?? [], $data['activities'] ?? [], $data['deleted'] ?? [])) {
            return ['ok' => true, 'ignored' => true];
        }
        
        $this->finish_response(['ok' => true]);
        $this->process();
        exit;
    }
    
    /**
     * Guardar as trilhas avisadas: as que têm projeto aqui e as que foram criadas ou alteradas. Devolve quantas são.
     * @param array $courses trilhas em que mudaram inscrições, papéis ou grupos
     * @param array $changed trilhas criadas ou alteradas no Moodle
     * @param array $activities trilhas em que só mudaram atividades ou conclusões
     * @param array $deleted trilhas excluídas
     */
    public function receive($courses, $changed = [], $activities = [], $deleted = []) {
        global $wpdb;
        $clean = function($ids) {
            return array_filter(array_map('intval', array_filter((array) $ids, 'is_scalar')), function($id) { return $id > 0; });
        };
        $known = $wpdb->get_col("SELECT moodle_course_id FROM {$wpdb->prefix}ql_projects WHERE moodle_course_id > 0");
        $known = array_map('intval', $known);
        $courses = array_fill_keys(array_intersect($clean($deleted), $known), self::DELETED)
            + array_fill_keys($clean($changed), self::COURSE)
            + array_fill_keys(array_intersect($clean($courses), $known), self::PEOPLE)
            + array_fill_keys(array_intersect($clean($activities), $known), self::ACTIVITIES);
        if ($courses) {
            $this->change_pending($courses);
            // Se este processo for interrompido, a rotina agendada termina
            if (!wp_next_scheduled(self::HOOK)) {
                wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::HOOK);
            }
        }
        return count($courses);
    }
    
    /**
     * Sincronizar as trilhas pendentes. Um processo por vez: os avisos que chegam no meio ficam para a próxima volta dele.
     */
    public function process() {
        global $wpdb;
        $lock = $wpdb->prefix . self::HOOK;
        
        // Ao soltar a trava, conferir de novo: um aviso pode ter chegado entre a última leitura e a saída
        while ($this->read_pending()) {
            if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
                return;
            }
            $done = true;
            try {
                while ($done && ($courses = $this->change_pending(null))) {
                    $done = $this->sync($courses);
                    if (!$done) {
                        $this->change_pending($courses);
                    }
                }
            } finally {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
            if (!$done) {
                return; // Outra sincronização demorada em andamento: fica para a rotina agendada
            }
        }
        wp_clear_scheduled_hook(self::HOOK);
    }
    
    private function sync($courses) {
        $moodle = QL_Moodle_Integration::get_instance();
        $errors = [];
        $all = array_keys($courses);
        $deleted = array_keys($courses, self::DELETED, true);
        if ($deleted) {
            try {
                QL_Deleted_Courses::get_instance()->check($deleted);
            } catch (Exception $e) {
                $errors[] = sprintf(__('Trilha excluída no Moodle: %s', 'quilombo-lab'), $e->getMessage());
            }
            $courses = array_diff_key($courses, array_flip($deleted));
        }
        foreach (array_keys($courses, self::COURSE, true) as $course_id) {
            try {
                if (!$moodle->sync_course($course_id, 60)) {
                    return false;
                }
            } catch (Exception $e) {
                $errors[] = sprintf(__('Trilha %1$d: %2$s', 'quilombo-lab'), $course_id, $e->getMessage());
            }
        }
        // Sem mudança nas pessoas, basta ler as atividades
        $people = array_keys(array_filter($courses));
        if ($people) {
            $result = $moodle->sync_enrolments($people, 60);
            if (!empty($result['busy'])) {
                return false;
            }
            $errors = array_merge($errors, $result['errors'] ?? []);
        }
        foreach ($people as $course_id) {
            $groups = QL_Instances::get_instance()->import_from_moodle_groups($course_id, 60);
            if (!is_wp_error($groups)) {
                $errors = array_merge($errors, $groups['errors']);
            } elseif ($groups->get_error_code() === 'sync_running') {
                return false;
            } elseif ($groups->get_error_code() !== 'no_project') {
                $errors[] = $groups->get_error_message();
            }
        }
        // Sem trilhas, a lista vazia significaria todas
        $activities = $courses ? QL_Moodle_Tasks::get_instance()->sync(array_keys($courses), 60) : [];
        if ($activities === null) {
            return false;
        }
        $documents = $courses ? QL_Documents::get_instance()->sync(array_keys($courses), 60) : [];
        if ($documents === null) {
            return false;
        }
        $errors = array_merge($errors, $activities, $documents);
        update_option(self::LAST_OPTION, ['time' => time(), 'courses' => $all, 'errors' => $errors], false);
        return true;
    }
    
    // ------------------------------------------------------------------- Pendentes
    
    private function read_pending() {
        // Outro processo pode ter mudado a opção: ler do banco
        wp_cache_delete(self::PENDING_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        return array_map('intval', (array) get_option(self::PENDING_OPTION, []));
    }
    
    /** Acrescentar trilhas ou, com null, retirar todas. Devolve as que estavam antes. */
    private function change_pending($courses) {
        global $wpdb;
        $lock = $wpdb->prefix . self::PENDING_OPTION;
        $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock));
        $before = $this->read_pending();
        $pending = $courses === null ? [] : $before;
        foreach ((array) $courses as $course_id => $level) {
            $pending[$course_id] = max($level, $pending[$course_id] ?? 0);
        }
        update_option(self::PENDING_OPTION, $pending, false);
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        return $before;
    }
    
    private function finish_response($data) {
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $body = wp_json_encode($data);
        while (ob_get_level()) {
            ob_end_clean();
        }
        status_header(202);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($body));
        header('Connection: close');
        echo $body;
        flush();
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }
    
    // ------------------------------------------------------------------------ Tela
    
    public function render() {
        $last = get_option(self::LAST_OPTION, []);
        ?>
        <h3><?php _e('Avisos imediatos', 'quilombo-lab'); ?></h3>
        <p><?php _e('Quando uma trilha é criada, alterada ou excluída no Moodle, ou quando mudam nela atividades, conclusões, inscrições, papéis ou grupos, ele avisa o WordPress, que sincroniza a trilha na hora. A verificação a cada 15 minutos continua, para o caso de um aviso se perder.', 'quilombo-lab'); ?></p>
        <p><?php echo esc_html($last
            ? sprintf(__('Último aviso atendido em %1$s. Trilhas do Moodle: %2$s.', 'quilombo-lab'), wp_date('d/m/Y H:i:s', $last['time']), implode(', ', $last['courses']))
            : __('Nenhum aviso recebido ainda.', 'quilombo-lab')); ?></p>
        <?php QL_Deleted_Courses::get_instance()->render(); ?>
        <?php foreach (array_unique(array_merge($last['errors'] ?? [], get_option(QL_Moodle_Tasks::ERRORS_OPTION, []))) as $error): ?><p>⚠️ <?php echo esc_html($error); ?></p><?php endforeach; ?>
        <details>
            <summary><?php _e('Moodle em outro servidor', 'quilombo-lab'); ?></summary>
            <p><?php _e('Copie para o Moodle, em Administração do site > Plugins > Plugins locais > Quilombo Lab:', 'quilombo-lab'); ?></p>
            <p><label><?php _e('Endereço', 'quilombo-lab'); ?> <input type="text" class="large-text" readonly value="<?php echo esc_attr(self::get_url()); ?>"></label></p>
            <p><label><?php _e('Chave (não divulgue)', 'quilombo-lab'); ?> <input type="text" class="large-text" readonly value="<?php echo esc_attr(self::get_secret()); ?>"></label></p>
        </details>
        <?php
    }
}
