<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Classe para funcionalidades públicas do Quilombo Laboratório
 */
class QL_Public {
    
    /** Situações em que o projeto não tem página pública */
    const UNPUBLISHED_STATUSES = ['initial', 'forming', 'inactive', 'archived'];
    
    /** Aumentar quando o formato dos endereços ou das páginas mudar */
    const PAGES_VERSION = 2;
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('init', [$this, 'init']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
        add_filter('the_content', [$this, 'filter_project_content']);
        add_filter('body_class', [$this, 'add_board_body_class']);
        add_action('template_redirect', [$this, 'handle_project_redirects'], 1);
        add_action('template_redirect', [$this, 'send_missing_board_status'], 1);
        add_action('wp', [$this, 'disable_wp_involve'], 1);
        add_filter('post_thumbnail_html', [$this, 'hide_theme_thumbnail'], 10, 2);
        
        // Hooks para sincronização com posts públicos
        add_action('ql_project_created', [$this, 'sync_public_post_on_create'], 10, 2);
        add_action('ql_project_updated', [$this, 'sync_public_post_on_update'], 10, 2);
        add_action('ql_project_archived', [$this, 'sync_public_post_on_archive'], 10, 1);
        add_action('ql_project_deleted', [$this, 'remove_public_post'], 10, 1);
        add_action('init', [$this, 'maybe_update_pages'], 99);
    }
    
    public function init() {
        // Registrar custom post types públicos se necessário
        $this->register_public_post_types();
        
        // Os projetos usam o endereço do próprio post type (lab/projeto/...); aqui só o quadro
        add_rewrite_rule(
            '^(?:index\.php/)?lab/quadro/([0-9]+)/?$',
            'index.php?pagename=laboratorio&ql_board_id=$matches[1]',
            'top'
        );

        // Adicionar query vars
        add_filter('query_vars', function($vars) {
            $vars[] = 'ql_board_id';
            return $vars;
        });
    }
    
    /**
     * Registrar post types públicos
     */
    private function register_public_post_types() {
        // Post type para projetos públicos
        register_post_type('ql_public_project', [
            'label' => __('Projetos Públicos', 'quilombo-lab'),
            'public' => true,
            'show_ui' => false, // Não mostrar no admin (gerenciado pelo plugin)
            'show_in_nav_menus' => true,
            'query_var' => true,
            'rewrite' => ['slug' => 'lab/projeto', 'with_front' => false, 'feeds' => false],
            'capability_type' => 'post',
            'has_archive' => false,
            'hierarchical' => false,
            'menu_position' => null,
            'supports' => ['title', 'editor', 'thumbnail', 'excerpt'],
            'labels' => [
                'name' => __('Projetos Públicos', 'quilombo-lab'),
                'singular_name' => __('Projeto Público', 'quilombo-lab')
            ]
        ]);
    }
    
    /**
     * Enfileirar scripts e estilos públicos
     */
    public function enqueue_scripts() {
        if (!$this->should_load_assets()) {
            return;
        }

        // CSS público
        wp_enqueue_style(
            'ql-public-css',
            QL_PLUGIN_URL . 'assets/css/public.css',
            [],
            QL_PLUGIN_VERSION
        );
        
        // JavaScript público
        wp_enqueue_script(
            'ql-public-js',
            QL_PLUGIN_URL . 'assets/js/public.js',
            ['jquery'],
            QL_PLUGIN_VERSION,
            true
        );
        
        // Localizar script com dados AJAX
        wp_localize_script('ql-public-js', 'ql_public', [
            'rest_url' => home_url('/wp-json/quilombo-lab/v1/'),
            'rest_nonce' => wp_create_nonce('wp_rest'),
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('ql_public_nonce'),
            'current_project' => null,
            'current_board' => null,
            'project_base_url' => self::get_project_url_pattern(),
            'auto_refresh' => false,
            'strings' => [
                'loading' => __('Carregando...', 'quilombo-lab'),
                'error' => __('Erro ao carregar dados', 'quilombo-lab'),
                'no_projects' => __('Nenhum projeto encontrado', 'quilombo-lab')
            ]
        ]);
        
        // Enfileirar Font Awesome para ícones
        $cdn_settings = QL_Config::get_cdn_settings();
        wp_enqueue_style(
            'font-awesome',
            $cdn_settings['fontawesome'],
            [],
            '6.0.0'
        );
    }
    
    /**
     * Verificar se assets públicos devem ser carregados
     */
    private function should_load_assets() {
        if (is_singular('ql_public_project') || self::is_board_page()) {
            return true;
        }

        // Carregar se o post atual contém shortcodes QL
        global $post;
        if ($post && is_a($post, 'WP_Post')) {
            $ql_shortcodes = ['ql_dashboard', 'ql_projetos', 'ql_projeto', 'ql_board', 'ql_meus_projetos', 'ql_estatisticas'];
            foreach ($ql_shortcodes as $shortcode) {
                if (has_shortcode($post->post_content, $shortcode)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Identificar a página do quadro, para o CSS alinhar o título do tema
     */
    public function add_board_body_class($classes) {
        if (self::is_board_page()) {
            $classes[] = 'ql-board-page';
        }
        return $classes;
    }

    /**
     * Filtrar conteúdo de projetos
     */
    public function filter_project_content($content) {
        global $post;
        
        // Só processar em páginas específicas
        if (!is_singular() || !$post) {
            return $content;
        }
        
        if (self::is_board_page()) {
            return $this->render_board_public_page(intval(get_query_var('ql_board_id')));
        }
        
        return $content;
    }
    
    /**
     * A página do projeto já mostra a imagem no conteúdo: evitar que o tema a repita
     */
    public function hide_theme_thumbnail($html, $post_id) {
        if (is_singular('ql_public_project') && (int) $post_id === get_queried_object_id()) {
            return '';
        }
        return $html;
    }
    
    /**
     * A página atual é do Laboratório? Projeto, quadro ou página com conteúdo do plugin. Artigos do blog não contam
     */
    private static function is_lab_page() {
        if (is_singular('ql_public_project') || self::is_board_page() || QL_Participation::is_participation_page()) {
            return true;
        }
        
        $page = is_page() ? get_queried_object() : null;
        return $page instanceof WP_Post
            && (strpos($page->post_content, '[ql_') !== false || get_post_meta($page->ID, '_ql_project_id', true));
    }
    
    /**
     * Nas páginas do Laboratório, desligar o WP Involve: reações, compartilhamento, áudio e registro de visitas.
     * Só o aviso de cookies fica
     */
    public function disable_wp_involve() {
        if (!defined('WP_INVOLVE_PLUGIN_DIR_PATH') || !self::is_lab_page()) {
            return;
        }
        
        global $wp_filter;
        $dir = trailingslashit(wp_normalize_path(realpath(WP_INVOLVE_PLUGIN_DIR_PATH)));
        
        foreach (['wp', 'wp_enqueue_scripts', 'wp_head', 'the_content', 'wp_footer'] as $hook) {
            if (empty($wp_filter[$hook])) {
                continue;
            }
            foreach ($wp_filter[$hook]->callbacks as $priority => $callbacks) {
                foreach ($callbacks as $callback) {
                    $file = self::get_callback_file($callback['function']);
                    if (strpos($file, $dir) === 0 && basename($file) !== 'gdpr-banner.php') {
                        remove_filter($hook, $callback['function'], $priority);
                    }
                }
            }
        }
    }
    
    /**
     * Arquivo onde uma função de gancho foi escrita
     */
    private static function get_callback_file($callback) {
        try {
            if (is_string($callback) && strpos($callback, '::') !== false) {
                $callback = explode('::', $callback, 2);
            }
            $reflection = is_array($callback)
                ? new ReflectionMethod($callback[0], $callback[1])
                : (is_object($callback) && !$callback instanceof Closure
                    ? new ReflectionMethod($callback, '__invoke')
                    : new ReflectionFunction($callback));
            return wp_normalize_path((string) $reflection->getFileName());
        } catch (ReflectionException $e) {
            return '';
        }
    }
    
    /**
     * A página atual é a de um quadro, exista ele ou não?
     */
    private static function is_board_page() {
        return get_query_var('ql_board_id') !== '';
    }
    
    /**
     * Quadro inexistente ou não público: responder 404. A página ainda mostra a mensagem
     */
    public function send_missing_board_status() {
        if (self::is_board_page() && !$this->get_public_board(intval(get_query_var('ql_board_id')))) {
            status_header(404);
            nocache_headers();
        }
    }
    
    /**
     * Quadro de projeto público e publicado, ou null
     */
    private function get_public_board($board_id) {
        global $wpdb;

        $board = $wpdb->get_row($wpdb->prepare(
            "SELECT b.*, p.name as project_name, p.slug as project_slug, p.status as project_status
             FROM {$wpdb->prefix}ql_boards b
             JOIN {$wpdb->prefix}ql_projects p ON b.project_id = p.id
             WHERE b.id = %d AND p.visibility = 'public'",
            $board_id
        ), ARRAY_A);
        
        return $board && !in_array($board['project_status'], self::UNPUBLISHED_STATUSES, true) ? $board : null;
    }
    
    /**
     * Renderizar página pública do quadro
     */
    private function render_board_public_page($board_id) {
        if (!class_exists('QL_Board')) {
            return '<p class="ql-error">' . __('Funcionalidade não disponível', 'quilombo-lab') . '</p>';
        }

        $board = $this->get_public_board($board_id);
        if (!$board) {
            return '<p class="ql-error">' . __('Quadro não encontrado ou não é público', 'quilombo-lab') . '</p>';
        }

        ob_start();
        ?>
        <div class="ql-public-kanban">
            <div class="ql-public-board-header">
                <nav class="ql-breadcrumb">
                    <a href="<?php echo esc_url(self::get_project_url($board['project_id'], $board['project_slug'])); ?>">
                        <?php echo esc_html($board['project_name']); ?>
                    </a>
                    <span class="separator">›</span>
                    <span class="current"><?php echo esc_html($board['name']); ?></span>
                </nav>

                <h1 class="ql-public-board-title"><?php echo esc_html($board['name']); ?></h1>

                <?php if ($board['description']): ?>
                    <div class="ql-public-board-description">
                        <?php echo wp_kses_post($board['description']); ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="ql-public-kanban-board" id="ql-public-kanban">
                <?php echo $this->render_kanban_columns($board['id'], QL_Project::current_user_can_view($board['project_id'])); ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }
    
    /**
     * Renderizar colunas Kanban
     */
    private function render_kanban_columns($board_id, $can_open_tasks = false) {
        if (!class_exists('QL_Column')) {
            return '<p class="ql-error">' . __('Funcionalidade não disponível', 'quilombo-lab') . '</p>';
        }
        
        $column_model = QL_Column::get_instance();
        $columns = $column_model->get_by_board($board_id);
        
        if (empty($columns)) {
            return '<p class="ql-empty">' . __('Nenhuma coluna configurada', 'quilombo-lab') . '</p>';
        }
        
        ob_start();
        
        foreach ($columns as $column) {
            ?>
            <div class="ql-public-kanban-column" data-column-id="<?php echo $column['id']; ?>">
                <div class="ql-public-column-header" style="background-color: <?php echo esc_attr($column['color']); ?>;">
                    <h3 class="ql-public-column-title">
                        <?php echo esc_html($column['name']); ?>
                    </h3>
                    <span class="ql-public-column-count"><?php echo count($column['tasks']); ?></span>
                </div>

                <div class="ql-public-tasks-list" role="region" tabindex="0" aria-label="<?php echo esc_attr($column['name']); ?>">
                    <?php foreach ($column['tasks'] as $task): ?>
                        <div class="ql-public-task"<?php if ($can_open_tasks): // mesma regra da API que preenche o detalhe ?> data-task-id="<?php echo esc_attr($task['id']); ?>" role="button" tabindex="0"<?php endif; ?>>
                            <div class="ql-public-task-title"><?php echo esc_html($task['title']); ?></div>

                            <?php if ($task['description']): ?>
                                <div class="ql-public-task-description">
                                    <?php echo wp_trim_words(strip_tags($task['description']), 20); ?>
                                </div>
                            <?php endif; ?>

                            <div class="ql-public-task-meta">
                                <div class="ql-public-task-priority priority-<?php echo esc_attr(self::get_priority_level($task['priority'])); ?>">
                                    <?php echo esc_html(self::get_priority_label($task['priority'])); ?>
                                </div>

                                <?php if (!empty($task['assigned_user_name'])): ?>
                                    <div class="ql-public-task-assignee">
                                        <span class="ql-public-task-avatar">
                                            <?php echo esc_html(mb_substr($task['assigned_user_name'], 0, 1)); ?>
                                        </span>
                                        <span class="ql-assignee-name"><?php echo esc_html($task['assigned_user_name']); ?></span>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($task['moodle_total'])): ?>
                                    <div>🎓 <?php echo esc_html(QL_Moodle_Tasks::progress_text($task['moodle_done'], $task['moodle_total'])); ?></div>
                                <?php endif; ?>

                                <?php if (!empty($task['due_date'])): ?>
                                    <div class="ql-public-task-due-date <?php echo (strtotime($task['due_date']) < time()) ? 'overdue' : ''; ?>">
                                        <i class="fas fa-calendar"></i>
                                        <?php echo date_i18n('d/m', strtotime($task['due_date'])); ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php
        }
        
        return ob_get_clean();
    }
    
    /**
     * Obter label da prioridade
     */
    public static function get_priority_label($priority) {
        $labels = [
            1 => __('Baixa', 'quilombo-lab'),
            2 => __('Normal', 'quilombo-lab'),
            3 => __('Alta', 'quilombo-lab'),
            4 => __('Urgente', 'quilombo-lab')
        ];
        
        return $labels[self::get_priority_level($priority)];
    }
    
    /**
     * Nível da prioridade, de 1 a 4. O banco guarda texto (low, normal, high, urgent); números também são aceitos
     */
    public static function get_priority_level($priority) {
        $levels = ['low' => 1, 'normal' => 2, 'high' => 3, 'urgent' => 4];
        $level = is_numeric($priority) ? (int) $priority : ($levels[$priority] ?? 2);
        
        return $level >= 1 && $level <= 4 ? $level : 2;
    }
    
    /**
     * Endereço da página do projeto. Sem página pública, o laboratório mostra o projeto a quem tem acesso.
     */
    public static function get_project_url($project_id, $slug) {
        $post = self::find_public_post($project_id, 'publish');
        if ($post) {
            return get_permalink($post);
        }
        
        $lab = get_page_by_path('laboratorio');
        return add_query_arg('projeto', $slug, $lab ? get_permalink($lab) : home_url('/'));
    }
    
    /**
     * Modelo de endereço para o JavaScript, com %slug% no lugar do projeto
     */
    private static function get_project_url_pattern() {
        global $wp_rewrite;
        
        $structure = $wp_rewrite->get_extra_permastruct('ql_public_project');
        return $structure
            ? home_url(user_trailingslashit(str_replace('%ql_public_project%', '%slug%', $structure)))
            : home_url('/?ql_public_project=%slug%');
    }
    
    /**
     * Post público de um projeto
     */
    private static function find_public_post($project_id, $status = ['publish', 'draft', 'trash']) {
        $posts = get_posts([
            'post_type' => 'ql_public_project',
            'meta_key' => '_ql_project_id',
            'meta_value' => $project_id,
            'post_status' => $status,
            'numberposts' => 1,
            'orderby' => 'ID',
            'order' => 'ASC'
        ]);
        
        return $posts ? $posts[0] : null;
    }
    
    /**
     * Endereços antigos (/lab/?projeto=slug e /lab/projeto/slug) levam à página do projeto
     */
    public function handle_project_redirects() {
        if (!is_404()) {
            return;
        }
        
        $path = (string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (preg_match('#/lab/projeto/([^/]+)/?$#', $path, $matches)) {
            $slug = rawurldecode($matches[1]);
        } elseif (!empty($_GET['projeto']) && is_string($_GET['projeto'])) {
            $slug = wp_unslash($_GET['projeto']);
        } else {
            return;
        }
        
        global $wpdb;
        $project = $wpdb->get_row($wpdb->prepare(
            "SELECT id, slug FROM {$wpdb->prefix}ql_projects WHERE slug = %s AND visibility = 'public'",
            sanitize_title($slug)
        ));
        
        if ($project && ($post = self::find_public_post($project->id, 'publish'))) {
            wp_safe_redirect(get_permalink($post), 301);
            exit;
        }
    }
    
    /**
     * Depois de uma atualização: renovar os endereços e refazer as páginas dos projetos
     */
    public function maybe_update_pages() {
        if ((int) get_option('ql_public_pages_version') >= self::PAGES_VERSION) {
            return;
        }
        
        update_option('ql_public_pages_version', self::PAGES_VERSION);
        flush_rewrite_rules(false);
        $this->sync_all_public_projects();
    }
    
    /**
     * Sincronizar criação de post público quando projeto é criado
     */
    public function sync_public_post_on_create($project_id, $project_data = null) {
        $this->sync_public_post_on_update($project_id);
    }
    
    /**
     * Publicar, atualizar ou recolher a página do projeto conforme a situação atual
     */
    public function sync_public_post_on_update($project_id, $changed_data = null) {
        global $wpdb;
        
        // $changed_data traz só os campos alterados: ler sempre o projeto completo
        $project = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_projects WHERE id = %d",
            $project_id
        ), ARRAY_A);
        
        if (!$project) {
            return;
        }
        
        if ($project['visibility'] === 'public' && !in_array($project['status'], self::UNPUBLISHED_STATUSES, true)) {
            $this->create_or_update_public_post($project_id, $project);
        } else {
            // Reversível: a página vira rascunho em vez de ser apagada
            $this->sync_public_post_on_archive($project_id);
        }
    }
    
    /**
     * Recolher a página do projeto
     */
    public function sync_public_post_on_archive($project_id) {
        $posts = get_posts([
            'post_type' => 'ql_public_project',
            'meta_key' => '_ql_project_id',
            'meta_value' => $project_id,
            'post_status' => 'publish',
            'numberposts' => -1
        ]);
        
        foreach ($posts as $post) {
            wp_update_post(['ID' => $post->ID, 'post_status' => 'draft']);
        }
    }
    
    /**
     * Criar ou atualizar post público
     */
    private function create_or_update_public_post($project_id, $project_data) {
        $existing_post = self::find_public_post($project_id);
        $post_id = $existing_post ? $existing_post->ID : null;
        
        // Dados do post
        $post_data = [
            'post_title' => $project_data['name'],
            'post_content' => $this->generate_project_content($project_data),
            'post_excerpt' => wp_trim_words(strip_tags($project_data['description'] ?? ''), 30),
            'post_status' => 'publish',
            'post_type' => 'ql_public_project',
            'post_name' => $project_data['slug']
        ];
        
        if ($post_id) {
            // Atualizar post existente
            $post_data['ID'] = $post_id;
            wp_update_post($post_data);
        } else {
            // Criar novo post
            $post_id = wp_insert_post($post_data);
        }
        
        if ($post_id && !is_wp_error($post_id)) {
            if (!empty($project_data['featured_image_id']) && wp_attachment_is_image($project_data['featured_image_id'])) {
                set_post_thumbnail($post_id, $project_data['featured_image_id']);
            } else {
                delete_post_thumbnail($post_id);
            }
            
            // Adicionar meta dados
            update_post_meta($post_id, '_ql_project_id', $project_id);
            update_post_meta($post_id, '_ql_project_status', $project_data['status']);
            update_post_meta($post_id, '_ql_project_owner', $project_data['owner_id']);
            update_post_meta($post_id, '_ql_project_created', $project_data['created_at']);
            
            if (!empty($project_data['start_date'])) {
                update_post_meta($post_id, '_ql_project_start_date', $project_data['start_date']);
            }
            
            if (!empty($project_data['moodle_course_id'])) {
                update_post_meta($post_id, '_ql_moodle_course_id', $project_data['moodle_course_id']);
            }
        }
        
        return $post_id;
    }
    
    /**
     * Apagar a página de um projeto excluído
     */
    public function remove_public_post($project_id) {
        while ($post = self::find_public_post($project_id)) {
            if (!wp_delete_post($post->ID, true)) {
                break;
            }
        }
    }
    
    /**
     * Gerar conteúdo do post do projeto
     */
    private function generate_project_content($project_data) {
        // Título, imagem, descrição e quadro vêm do shortcode, sempre com os dados atuais
        return sprintf('[ql_projeto id="%d"]', $project_data['id']);
    }
    
    /**
     * Sincronizar todos os projetos públicos existentes
     */
    public function sync_all_public_projects() {
        global $wpdb;
        
        $project_ids = $wpdb->get_col("SELECT id FROM {$wpdb->prefix}ql_projects WHERE visibility = 'public'");
        
        $synced = 0;
        foreach ($project_ids as $project_id) {
            $this->sync_public_post_on_update($project_id);
            $synced++;
        }
        
        return $synced;
    }
    
    /**
     * Verificar se um projeto é o projeto do coletivo
     */
    public static function is_collective_project($project_id) {
        $project = self::get_collective_project();
        return $project && (int) $project['id'] === (int) $project_id;
    }
    
    /**
     * Projeto do Coletivo: is_coletivo é a única definição
     */
    public static function get_collective_project() {
        $project = QL_Project::get_instance()->get_coletivo();
        return $project ? (array) $project : null;
    }
}