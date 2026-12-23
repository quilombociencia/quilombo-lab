<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Quem está inscrito na trilha é autor na categoria de posts do projeto (Modelo Organizativo).
 *
 * Cada projeto com trilha tem uma categoria. A permissão de autor não é dada à conta: outras telas e plugins usam
 * edit_posts e publish_posts para liberar funções de gestão. Ela vale só no editor de posts, e nos posts da própria
 * pessoa que estão na categoria. Autores do site e do coletivo já publicam em todas e não são afetados.
 */
class QL_Project_Authors {
    
    const PROJECT_META = '_ql_project_id';
    const NAME_META = '_ql_category_name';
    const CAPS = ['edit_posts', 'publish_posts', 'edit_published_posts', 'delete_posts', 'delete_published_posts', 'upload_files'];
    
    /** Permissões sobre um post específico */
    const POST_CAPS = ['edit_post', 'delete_post', 'publish_post', 'read_post', 'edit_post_meta', 'add_post_meta', 'delete_post_meta'];
    
    const AJAX_ACTIONS = [
        'heartbeat', 'query-attachments', 'get-attachment', 'save-attachment', 'save-attachment-compat', 'send-attachment-to-editor',
        'upload-attachment', 'image-editor', 'imgedit-preview', 'crop-image', 'get-post-thumbnail-html', 'set-post-thumbnail',
        'sample-permalink', 'wp-remove-post-lock', 'wp-link-ajax', 'ajax-tag-search', 'get-tagcloud', 'parse-embed', 'parse-media-shortcode',
        'inline-save'
    ];
    
    private static $instance = null;
    
    /** Categorias por pessoa, nesta requisição */
    private $categories = [];
    
    /** Rotas REST em andamento: a última é a atual */
    private $routes = [];
    
    private $fixing_terms = false;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_filter('user_has_cap', [$this, 'grant_caps'], 20, 4);
        add_filter('rest_request_before_callbacks', [$this, 'enter_route'], 1, 3);
        add_filter('rest_request_after_callbacks', [$this, 'leave_route'], 999);
        add_filter('rest_category_query', [$this, 'limit_category_list']);
        add_action('set_object_terms', [$this, 'keep_in_project_category'], 10, 6);
        add_action('save_post_post', [$this, 'prepare_new_post'], 10, 2);
        add_action('admin_menu', [$this, 'show_menu']);
        add_action('ql_user_added_to_project', [$this, 'flush'], 99);
        add_action('ql_user_removed_from_project', [$this, 'flush'], 99);
    }
    
    public function flush() {
        $this->categories = [];
    }
    
    // ------------------------------------------------------------------ Categorias
    
    /**
     * Categoria de um projeto, ou 0
     */
    public static function get_project_category($project_id) {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT tt.term_id FROM {$wpdb->termmeta} tm
             JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'category'
             WHERE tm.meta_key = %s AND tm.meta_value = %s ORDER BY tt.term_id LIMIT 1",
            self::PROJECT_META, $project_id
        ));
    }
    
    /**
     * Rotina: criar as categorias que faltam e acompanhar o nome do projeto, se ninguém o trocou na categoria
     */
    public function ensure_categories() {
        global $wpdb;
        
        foreach ($wpdb->get_results(
            "SELECT id, name, slug, gc_projeto_id FROM {$wpdb->prefix}ql_projects
             WHERE moodle_course_id > 1 AND is_coletivo = 0 AND status <> 'archived'"
        ) as $project) {
            $category_id = self::get_project_category($project->id);
            
            if (!$category_id) {
                $category_id = $this->create_category($project);
                if ($category_id) {
                    update_term_meta($category_id, self::PROJECT_META, $project->id);
                    update_term_meta($category_id, self::NAME_META, get_term($category_id)->name);
                }
                continue;
            }
            
            $name = get_term($category_id)->name;
            $expected = sanitize_term_field('name', $project->name, $category_id, 'category', 'db');
            if ($name !== $expected && $name === get_term_meta($category_id, self::NAME_META, true)
                && !is_wp_error(wp_update_term($category_id, 'category', ['name' => $project->name]))) {
                update_term_meta($category_id, self::NAME_META, get_term($category_id)->name);
            }
        }
        $this->flush();
    }
    
    private function create_category($project) {
        global $wpdb;
        
        // Categoria que o plugin já tinha criado para o fundo da Gestão Coletiva deste projeto
        if ($project->gc_projeto_id) {
            $mapped = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT wp_category_id FROM {$wpdb->prefix}ql_trilha_mappings WHERE gc_projeto_id = %d", $project->gc_projeto_id
            ));
            if ($mapped && $mapped !== (int) get_option('default_category') && term_exists($mapped, 'category')
                && !get_term_meta($mapped, self::PROJECT_META, true)) {
                return $mapped;
            }
        }
        
        // Uma categoria de mesmo nome pode ser de outro assunto: não usá-la, para não dar autoria nela
        foreach ([$project->slug, 'projeto-' . $project->id . '-' . $project->slug] as $slug) {
            if (!get_term_by('slug', $slug, 'category')) {
                $created = wp_insert_term($project->name, 'category', ['slug' => $slug]);
                if (!is_wp_error($created)) {
                    return (int) $created['term_id'];
                }
            }
        }
        error_log("QL: não foi possível criar a categoria do projeto {$project->id}");
        return 0;
    }
    
    /**
     * Categorias em que a pessoa é autora por estar inscrita na trilha: [ID do projeto => ID da categoria]
     */
    public function get_user_categories($user_id) {
        global $wpdb;
        
        if (!isset($this->categories[$user_id])) {
            // moodle_role só é preenchido quando a inscrição está ativa no Moodle
            $this->categories[$user_id] = !$user_id || QL_User_Sync::is_inactive($user_id) ? [] : array_map('intval', array_column($wpdb->get_results($wpdb->prepare(
                "SELECT p.id, MIN(tt.term_id) AS category_id
                 FROM {$wpdb->prefix}ql_project_members pm
                 JOIN {$wpdb->prefix}ql_projects p ON p.id = pm.project_id
                 JOIN {$wpdb->termmeta} tm ON tm.meta_key = %s AND tm.meta_value = p.id
                 JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id AND tt.taxonomy = 'category'
                 WHERE pm.user_id = %d AND pm.moodle_role IS NOT NULL AND pm.role NOT IN ('observer', 'viewer')
                 AND p.moodle_course_id > 1 AND p.is_coletivo = 0 AND p.status <> 'archived'
                 GROUP BY p.id, p.name ORDER BY p.name",
                self::PROJECT_META, $user_id
            )), 'category_id', 'id'));
        }
        return $this->categories[$user_id];
    }
    
    /**
     * Categorias de quem só publica por estar em um projeto. Quem já escreve posts no site não tem limite.
     */
    private function get_limited_categories($user) {
        return $user && $user->ID && empty($user->allcaps['edit_posts']) ? $this->get_user_categories($user->ID) : [];
    }
    
    // ------------------------------------------------------------------ Permissões
    
    public function grant_caps($allcaps, $caps, $args, $user) {
        $needed = array_intersect($caps, self::CAPS);
        if (!$needed || !empty($allcaps['edit_posts'])) {
            return $allcaps;
        }
        $categories = $this->get_limited_categories($user);
        if (!$categories) {
            return $allcaps;
        }
        
        if (in_array($args[0], self::POST_CAPS, true)) {
            $allowed = $this->owns_project_post($args[2] ?? 0, $user->ID, $categories);
        } elseif ($args[0] === 'assign_term') {
            $term = get_term($args[2] ?? 0);
            $allowed = $term instanceof WP_Term && $this->is_post_editor()
                && ($term->taxonomy === 'post_tag' || in_array($term->term_id, $categories, true));
        } else {
            $allowed = $this->is_post_editor();
        }
        
        return $allowed ? array_merge($allcaps, array_fill_keys($needed, true)) : $allcaps;
    }
    
    private function owns_project_post($post, $user_id, $categories) {
        $post = get_post($post);
        if ($post && $post->post_type === 'revision') {
            $post = get_post($post->post_parent);
        }
        if (!$post || (int) $post->post_author !== (int) $user_id) {
            return false;
        }
        if ($post->post_type === 'attachment') {
            return $this->is_post_editor();
        }
        return $post->post_type === 'post'
            && ($post->post_status === 'auto-draft' || array_intersect(wp_get_post_categories($post->ID), $categories));
    }
    
    /**
     * A requisição é do editor de posts? Páginas e outros tipos de conteúdo não contam.
     */
    private function is_post_editor() {
        global $pagenow;
        
        if ($this->routes) {
            [$method, $route] = end($this->routes);
            $write = 'wp/v2/(posts|media|tags|block-renderer)';
            $read = 'wp/v2/(categories|types|taxonomies|statuses|themes|users|search|block-types|block-patterns|blocks|global-styles|templates|template-parts)'
                . '|wp-block-editor/v1|oembed/1\.0';
            $pattern = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) ? "{$write}|{$read}" : $write;
            return (bool) preg_match("#^/({$pattern})(/|$)#i", $route);
        }
        if (!is_admin()) {
            return false;
        }
        if (wp_doing_ajax()) {
            return in_array($_REQUEST['action'] ?? '', self::AJAX_ACTIONS, true);
        }
        if ($pagenow === 'async-upload.php') {
            return true;
        }
        if (in_array($pagenow, ['edit.php', 'post-new.php'], true)) {
            return ($_REQUEST['post_type'] ?? 'post') === 'post';
        }
        if ($pagenow === 'post.php') {
            return in_array(get_post_type(absint($_REQUEST['post'] ?? $_REQUEST['post_ID'] ?? 0)), ['post', 'attachment'], true);
        }
        return false;
    }
    
    public function enter_route($response, $handler, $request) {
        $this->routes[] = [$request->get_method(), $request->get_route()];
        return $response;
    }
    
    public function leave_route($response) {
        array_pop($this->routes);
        return $response;
    }
    
    // ------------------------------------------------------------------ Categoria do post
    
    /**
     * Post novo já começa na categoria do projeto
     */
    public function prepare_new_post($post_id, $post) {
        if ($post->post_status === 'auto-draft') {
            $user = wp_get_current_user();
            $project_id = absint($_GET['ql_projeto'] ?? 0);
            $limited = $this->is_post_editor() ? $this->get_limited_categories($user) : [];
            $category_id = $limited
                ? ($limited[$project_id] ?? reset($limited))
                : ($project_id && !empty($user->allcaps['publish_posts']) ? self::get_project_category($project_id) : 0);
            if ($category_id) {
                wp_set_post_categories($post_id, [$category_id]);
            }
        }
    }
    
    /**
     * Qualquer que seja a tela, o post de quem só publica no projeto fica na categoria dele.
     * Categorias que alguém da edição acrescentou são mantidas.
     */
    public function keep_in_project_category($post_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids) {
        if ($taxonomy !== 'category' || $this->fixing_terms || get_post_type($post_id) !== 'post' || !$this->is_post_editor()) {
            return;
        }
        $categories = $this->get_limited_categories(wp_get_current_user());
        if (!$categories) {
            return;
        }
        
        $current = wp_get_post_categories($post_id);
        $before = array_map(
            fn($tt_id) => (int) (get_term_by('term_taxonomy_id', $tt_id, 'category')->term_id ?? 0),
            array_diff($old_tt_ids, [(int) get_option('default_category')])
        );
        $allowed = array_intersect($current, $categories) ?: (array_intersect($before, $categories) ?: [reset($categories)]);
        $final = array_values(array_unique(array_merge($allowed, array_intersect($current, $before))));
        
        if (array_diff($current, $final) || array_diff($final, $current)) {
            $this->fixing_terms = true;
            wp_set_post_categories($post_id, $final);
            $this->fixing_terms = false;
        }
    }
    
    /**
     * No editor, mostrar só as categorias em que a pessoa pode publicar
     */
    public function limit_category_list($args) {
        $categories = $this->get_limited_categories(wp_get_current_user());
        if ($categories) {
            $args['include'] = array_values(empty($args['include']) ? $categories : (array_intersect((array) $args['include'], $categories) ?: [0]));
        }
        return $args;
    }
    
    // ------------------------------------------------------------------ Telas
    
    /**
     * Fora do editor a pessoa não tem edit_posts, e o menu Posts não apareceria
     */
    public function show_menu() {
        global $menu;
        if (current_user_can('edit_posts') || !$this->get_limited_categories(wp_get_current_user())) {
            return;
        }
        foreach ($menu as $position => $item) {
            if ($item[2] === 'edit.php') {
                $menu[$position][1] = 'read';
            }
        }
    }
    
    /**
     * Publicações na página do projeto
     */
    public function render_public_section($project_id) {
        $category_id = self::get_project_category($project_id);
        if (!$category_id) {
            return '';
        }
        
        $posts = get_posts(['category' => $category_id, 'numberposts' => 5]);
        $user = wp_get_current_user();
        $can_write = isset($this->get_user_categories($user->ID)[$project_id]) || !empty($user->allcaps['publish_posts']);
        if (!$posts && !$can_write) {
            return '';
        }
        
        $html = '<div class="ql-projeto-publicacoes" id="ql-publicacoes"><h3>' . esc_html__('Publicações', 'quilombo-lab') . '</h3>';
        if ($posts) {
            $html .= '<ul>';
            foreach ($posts as $post) {
                $html .= '<li><a href="' . esc_url(get_permalink($post)) . '">' . esc_html(get_the_title($post)) . '</a></li>';
            }
            $html .= '</ul><p><a href="' . esc_url(get_category_link($category_id)) . '">' . esc_html__('Ver todas', 'quilombo-lab') . '</a></p>';
        }
        if ($can_write) {
            $html .= '<p><a class="button wp-element-button" href="' . esc_url(admin_url('post-new.php?ql_projeto=' . (int) $project_id)) . '">'
                . esc_html__('Escrever uma publicação', 'quilombo-lab') . '</a></p>';
        }
        return $html . '</div>';
    }
}
