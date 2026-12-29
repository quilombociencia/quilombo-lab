<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Documentos dos projetos. Ficam no Moodle, em uma atividade Pasta de cada trilha, e aparecem nas páginas do projeto.
 *
 * Aqui guarda-se só a lista. Quem abre um documento passa por este site, que confere o acesso ao projeto e encaminha para
 * o Moodle com um endereço assinado, válido por poucos minutos: não é preciso ter conta nem estar inscrito lá.
 */
class QL_Documents {
    
    const META = 'moodle_documents';
    const QUERY = 'ql_documento';
    const ERRORS_OPTION = 'ql_documents_errors';
    const LINK_LIFE = 300;
    const BATCH = 20;
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('ql_moodle_groups_sync', [$this, 'sync'], 14);
        add_action('template_redirect', [$this, 'open'], 1);
    }
    
    // -------------------------------------------------------------- Sincronização
    
    /**
     * Criar as pastas que faltam e trazer a lista dos arquivos
     * @param int[] $course_ids vazio para todas as trilhas. A rotina agendada passa ''
     * @param int $wait segundos a esperar por outra sincronização
     * @return string[]|null problemas encontrados, ou null se outra sincronização não terminou a tempo
     */
    public function sync($course_ids = [], $wait = 0) {
        global $wpdb;
        $course_ids = array_filter(array_map('intval', (array) $course_ids));
        $lock = $wpdb->prefix . self::META;
        if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $wait))) {
            return null;
        }
        $errors = [];
        try {
            $projects = [];
            foreach ($wpdb->get_results(
                "SELECT id, name, moodle_course_id FROM {$wpdb->prefix}ql_projects WHERE moodle_course_id > 0 AND " . QL_Deleted_Courses::sql_exists()
                . ($course_ids ? ' AND moodle_course_id IN (' . implode(',', $course_ids) . ')' : '') . ' ORDER BY id'
            ) as $project) {
                $projects[(int) $project->moodle_course_id][] = $project;
            }
            foreach (array_chunk(array_keys($projects), self::BATCH) as $batch) {
                foreach (QL_Moodle_Integration::get_instance()->get_documents($batch, QL_Moodle_Push::is_enabled()) as $folder) {
                    foreach ($projects[(int) ($folder['courseid'] ?? 0)] ?? [] as $project) {
                        $error = $this->save($project, $folder);
                        if ($error) {
                            $errors[] = $error;
                        }
                    }
                }
            }
        } catch (Exception $e) {
            $errors[] = sprintf(__('Documentos dos projetos: %s', 'quilombo-lab'), $e->getMessage());
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if (!$course_ids) {
            update_option(self::ERRORS_OPTION, $errors, false);
        }
        return $errors;
    }
    
    /** @return string problema, ou vazio */
    private function save($project, $folder) {
        global $wpdb;
        if ($folder['status'] === 'error') {
            // A lista anterior continua valendo: o Moodle confere cada arquivo ao abrir
            return sprintf(__('Documentos de %1$s: %2$s', 'quilombo-lab'), $project->name, $folder['error']);
        }
        $files = [];
        foreach ($folder['files'] as $file) {
            $files[(int) $file['id']] = [
                'path' => trim((string) $file['path'], '/'),
                'name' => (string) $file['name'],
                'size' => (int) $file['size'],
                'modified' => (int) $file['modified']
            ];
        }
        $value = wp_json_encode(['url' => esc_url_raw($folder['url']), 'shared' => !empty($folder['shared']), 'files' => $files]);
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}ql_project_meta (project_id, meta_key, meta_value) VALUES (%d, %s, %s) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
            $project->id, self::META, $value
        ));
        return $folder['status'] === 'missing'
            ? sprintf(__('A trilha de %s ainda não tem a pasta de documentos: ela é criada quando o envio ao Moodle está ligado', 'quilombo-lab'), $project->name) : '';
    }
    
    /** @return array url (vazia sem pasta), shared e files: número => path, name, size e modified */
    public static function get($project_id) {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT m.meta_value FROM {$wpdb->prefix}ql_project_meta m JOIN {$wpdb->prefix}ql_projects p ON p.id = m.project_id
             WHERE m.project_id = %d AND m.meta_key = %s AND " . QL_Deleted_Courses::sql_exists('p.'), $project_id, self::META
        ));
        return (json_decode((string) $value, true) ?: []) + ['url' => '', 'shared' => false, 'files' => []];
    }
    
    // --------------------------------------------------------------------- Acesso
    
    /** Quem pode ver a página do projeto pode abrir os documentos dele */
    public static function can_view($project_id) {
        return QL_Participation::is_project_public($project_id) || QL_Project::current_user_can_view($project_id);
    }
    
    public static function get_url($project_id, $file_id) {
        return home_url('/?' . self::QUERY . '=' . (int) $project_id . '-' . (int) $file_id);
    }
    
    /** Conferir o acesso e encaminhar para o arquivo, no Moodle */
    public function open() {
        if (!isset($_GET[self::QUERY])) {
            return;
        }
        nocache_headers();
        $valid = is_string($_GET[self::QUERY]) && preg_match('/^(\d{1,18})-(\d{1,18})$/', $_GET[self::QUERY], $match);
        [$project_id, $file_id] = $valid ? [(int) $match[1], (int) $match[2]] : [0, 0];
        
        // Sem acesso, a resposta é a mesma de um documento que não existe
        if ($project_id && !self::can_view($project_id)) {
            if (!is_user_logged_in()) {
                auth_redirect();
            }
            $project_id = 0;
        }
        $url = $project_id && isset(self::get($project_id)['files'][$file_id]) ? self::get_signed_url($file_id) : '';
        if (!$url) {
            wp_die(esc_html__('Este documento não existe mais, ou você não tem acesso a ele.', 'quilombo-lab'), '', ['response' => 404, 'back_link' => true]);
        }
        header('Referrer-Policy: no-referrer');
        wp_redirect($url);
        exit;
    }
    
    private static function get_signed_url($file_id) {
        $moodle = rtrim((string) QL_Config::get('integration', 'moodle_url', ''), '/');
        $expires = time() + self::LINK_LIFE;
        return $moodle ? $moodle . '/local/quilombolab/document.php?' . http_build_query([
            'id' => $file_id, 'expires' => $expires,
            'signature' => hash_hmac('sha256', "document|$file_id|$expires", QL_Moodle_Notices::get_secret())
        ]) : '';
    }
    
    // ---------------------------------------------------------------------- Telas
    
    /** Documentos do projeto, na página pública e no painel */
    public static function render_section($project_id) {
        if (!self::can_view($project_id)) {
            return '';
        }
        $folder = self::get($project_id);
        $is_member = QL_Project::current_user_is_member($project_id);
        // Para quem só visita, uma lista vazia não diz nada
        if (!$folder['files'] && !($is_member && $folder['url'])) {
            return '';
        }
        
        $by_path = [];
        foreach ($folder['files'] as $id => $file) {
            $by_path[$file['path']][$id] = $file;
        }
        uksort($by_path, 'strnatcasecmp');
        wp_enqueue_style('ql-documents', QL_PLUGIN_URL . 'assets/css/documents.css', [], QL_PLUGIN_VERSION);
        
        ob_start();
        ?>
        <section class="ql-documentos" id="ql-documentos">
            <h3><?php _e('Documentos', 'quilombo-lab'); ?></h3>
            <?php foreach ($by_path as $path => $files):
                uasort($files, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
                $list = function() use ($files, $project_id) { ?>
                    <ul>
                        <?php foreach ($files as $id => $file): ?>
                        <li><a href="<?php echo esc_url(self::get_url($project_id, $id)); ?>" target="_blank" rel="noopener nofollow"><?php echo esc_html($file['name']); ?></a>
                            <small><?php echo esc_html(size_format($file['size'], $file['size'] >= MB_IN_BYTES ? 1 : 0) . ' · ' . wp_date('d/m/Y', $file['modified'])); ?></small></li>
                        <?php endforeach; ?>
                    </ul>
                <?php };
                if ((string) $path === ''):
                    $list();
                else: ?>
                    <details <?php echo count($by_path) <= 5 ? 'open' : ''; ?>>
                        <summary><?php echo esc_html(str_replace('/', ' › ', $path)); ?> <small>(<?php echo count($files); ?>)</small></summary>
                        <?php $list(); ?>
                    </details>
                <?php endif;
            endforeach; ?>
            <?php if ($is_member && $folder['url']): ?>
                <p><?php
                if (!$folder['shared']) {
                    esc_html_e('A pasta de documentos está oculta ou restrita na trilha. Por isso, os arquivos não aparecem aqui.', 'quilombo-lab');
                } elseif (!$folder['files']) {
                    esc_html_e('Ainda não há documentos.', 'quilombo-lab');
                } ?>
                <a href="<?php echo esc_url($folder['url']); ?>"><?php _e('Abrir a pasta na trilha', 'quilombo-lab'); ?></a></p>
            <?php endif; ?>
        </section>
        <?php
        return ob_get_clean();
    }
    
    /** Na página do Moodle: o que não deu certo na última sincronização */
    public static function render_status() {
        $errors = (array) get_option(self::ERRORS_OPTION, []);
        ?>
        <div id="ql-documents-status">
            <h3><?php _e('Documentos dos projetos', 'quilombo-lab'); ?></h3>
            <p><?php _e('Cada trilha tem uma atividade Pasta com os documentos do projeto. Os arquivos aparecem na página do projeto: se ele é público, qualquer pessoa pode abri-los. Guias e o papel Documentação mudam os arquivos pelo Moodle.', 'quilombo-lab'); ?></p>
            <?php foreach ($errors as $error): ?>
                <p>⚠️ <?php echo esc_html($error); ?></p>
            <?php endforeach; ?>
        </div>
        <?php
    }
}
