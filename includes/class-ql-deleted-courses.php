<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Trilha excluída no Moodle: o projeto é arquivado, com tarefas, horas, pessoas e finanças guardadas para consulta.
 *
 * O Moodle precisa confirmar que a trilha não existe mais, e a exclusão precisa ter sido avisada por ele ou estar no
 * registro dele: um endereço trocado ou uma resposta incompleta não arquiva nada. Cada projeto é tratado uma vez só;
 * depois disso, não depende mais do Moodle e quem administra pode reativá-lo.
 */
class QL_Deleted_Courses {
    
    /** Nas configurações do projeto: quando se soube que a trilha foi excluída */
    const MARK = 'moodle_course_deleted_at';
    const UNCONFIRMED_OPTION = 'ql_moodle_unconfirmed_deletions';
    /** Estes já terminaram: ficam como estão */
    const CLOSED = ['archived', 'completed', 'cancelled'];
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Antes das inscrições, dos grupos e das atividades, que não têm mais o que ler
        add_action('ql_moodle_groups_sync', [$this, 'check_all'], 2, 0);
    }
    
    /** Condição SQL: a trilha do projeto não foi excluída */
    public static function sql_exists($alias = '') {
        return "COALESCE({$alias}settings, '') NOT LIKE '%\"" . self::MARK . "\"%'";
    }
    
    public static function is_deleted($project) {
        return !empty((json_decode($project->settings ?: '{}', true) ?: [])[self::MARK]);
    }
    
    /** Rotina de 15 minutos, para o caso de um aviso se perder */
    public function check_all() {
        try {
            $this->check();
        } catch (Exception $e) {
            // Moodle fora do ar ou complemento antigo: nada muda
        }
    }
    
    /**
     * Arquivar os projetos cujas trilhas foram excluídas. Lança exceção se o Moodle não responder.
     * @param int[] $noticed trilhas que o Moodle avisou que excluiu; vazio para conferir todas
     */
    public function check($noticed = []) {
        global $wpdb;
        $noticed = array_map('intval', $noticed);
        // A página inicial do Moodle, do Projeto do Coletivo, não pode ser excluída
        $projects = $wpdb->get_results(
            "SELECT moodle_course_id, id, name, status FROM {$wpdb->prefix}ql_projects
             WHERE moodle_course_id > 1 AND is_coletivo = 0 AND " . self::sql_exists()
            . ($noticed ? ' AND moodle_course_id IN (' . implode(',', $noticed) . ')' : '')
        );
        $by_course = [];
        foreach ($projects as $project) {
            $by_course[(int) $project->moodle_course_id][] = $project;
        }
        $deleted = $by_course ? QL_Moodle_Integration::get_instance()->get_deleted_courses(array_keys($by_course)) : [];
        
        $unconfirmed = [];
        foreach ($deleted as $course_id => $logged) {
            foreach ($by_course[$course_id] ?? [] as $project) {
                if ($logged || in_array($course_id, $noticed, true) || in_array($project->status, self::CLOSED, true)) {
                    $this->archive($project);
                } else {
                    $unconfirmed[] = $project->name;
                }
            }
        }
        if (!$noticed) {
            update_option(self::UNCONFIRMED_OPTION, $unconfirmed, false);
        }
    }
    
    private function archive($project) {
        global $wpdb;
        if (!in_array($project->status, self::CLOSED, true)) {
            $result = QL_Project::get_instance()->update($project->id, ['status' => 'archived']);
            if (is_wp_error($result)) {
                throw new Exception($result->get_error_message());
            }
        }
        // Só depois de arquivar: se algo falhar no caminho, a próxima vez termina
        $settings = json_decode((string) $wpdb->get_var($wpdb->prepare(
            "SELECT settings FROM {$wpdb->prefix}ql_projects WHERE id = %d", $project->id
        )), true) ?: [];
        $settings[self::MARK] = current_time('mysql');
        $wpdb->update($wpdb->prefix . 'ql_projects', ['settings' => wp_json_encode($settings)], ['id' => $project->id]);
        // A assembleia dessa trilha deixa de valer agora, e o coletivo sai do Modo Assembleia
        QL_Assemblies::get_instance()->refresh();
    }
    
    /** A trilha voltou a existir (o Moodle foi restaurado de uma cópia): a sincronização recomeça */
    public function forget($project_id) {
        global $wpdb;
        $settings = json_decode((string) $wpdb->get_var($wpdb->prepare(
            "SELECT settings FROM {$wpdb->prefix}ql_projects WHERE id = %d", $project_id
        )), true) ?: [];
        if (isset($settings[self::MARK])) {
            unset($settings[self::MARK]);
            $wpdb->update($wpdb->prefix . 'ql_projects', ['settings' => wp_json_encode($settings)], ['id' => $project_id]);
        }
    }
    
    public function render() {
        global $wpdb;
        foreach ((array) get_option(self::UNCONFIRMED_OPTION, []) as $name): ?>
            <p>⚠️ <?php echo esc_html(sprintf(__('A trilha do projeto "%s" não existe neste Moodle, mas não há registro da exclusão. O projeto não foi alterado: se a trilha foi mesmo excluída, arquive-o.', 'quilombo-lab'), $name)); ?></p>
        <?php endforeach;
        $names = $wpdb->get_col("SELECT name FROM {$wpdb->prefix}ql_projects WHERE status = 'archived' AND NOT (" . self::sql_exists() . ') ORDER BY name');
        if ($names): ?>
            <p><?php echo esc_html(sprintf(__('Projetos arquivados cuja trilha foi excluída no Moodle: %s.', 'quilombo-lab'), implode(', ', $names))); ?></p>
        <?php endif;
    }
}
