<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Laboratório, Gestão Coletiva e Envolvimento como uma suíte, com o menu Organização no centro.
 *
 * Cada plugin continua registrando o próprio menu e funciona sozinho. O arranjo é feito só na hora de desenhar o
 * menu, depois que o WordPress conferiu os acessos: endereços, permissões e nomes de tela não mudam.
 */
class QL_Suite {
    
    const CENTER = 'quilombo-lab-organizacao';
    
    /** Página que representa, no menu, as que não aparecem nele */
    const HIDDEN_PAGES = [
        'quilombo-lab-project-boards' => 'quilombo-lab-projetos',
        'quilombo-lab-kanban' => 'quilombo-lab-projetos',
        'ql-settings-general' => 'quilombo-lab-settings',
        'ql-settings-integrations' => 'quilombo-lab-settings',
        'ql-settings-system' => 'quilombo-lab-settings',
        'ql-settings-advanced' => 'quilombo-lab-settings',
        'ql-resync-projects' => 'quilombo-lab-settings'
    ];
    
    /** Telas de cada aplicativo que a pessoa pode abrir: [menu => [página => rótulo]] */
    private $pages = [];
    
    private $current_app = '';
    private $current_page = '';
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_filter('parent_file', [$this, 'arrange_menu'], 99);
        add_filter('submenu_file', [$this, 'get_current_item'], 99);
        add_action('all_admin_notices', [$this, 'render_tabs'], 1);
    }
    
    public static function get_apps() {
        return [
            'quilombo-lab' => [
                'label' => __('📋 Laboratório', 'quilombo-lab'),
                'description' => __('Projetos, quadros, tarefas e a ligação com o Moodle.', 'quilombo-lab')
            ],
            'gestao-coletiva' => [
                'label' => __('🏛️ Gestão Coletiva', 'quilombo-lab'),
                'description' => __('Finanças, recursos compartilhados e colaboração: fundos, tarefas e horas de trabalho.', 'quilombo-lab')
            ],
            'wp-involve-settings' => [
                'label' => __('👍 Envolvimento', 'quilombo-lab'),
                'description' => __('Reações, compartilhamento, áudio e métricas das publicações.', 'quilombo-lab')
            ]
        ];
    }
    
    /**
     * Levar os três menus para Organização. Roda imediatamente antes de o menu ser desenhado.
     */
    public function arrange_menu($parent_file) {
        global $menu, $submenu, $plugin_page, $typenow;
        
        $positions = array_column((array) $menu, 2);
        if (!in_array(self::CENTER, $positions, true)) {
            return $parent_file;
        }
        
        $page = self::HIDDEN_PAGES[$plugin_page ?? ''] ?? (string) $plugin_page;
        // O WordPress não cria este item sozinho, porque o menu já nasce com os territórios
        $items = [[__('🏠 Painel', 'quilombo-lab'), 'read', self::CENTER, __('Organização', 'quilombo-lab')]];
        foreach ($submenu[self::CENTER] ?? [] as $item) {
            // Os territórios já têm a página deles neste menu
            if (!in_array($item[2], [self::CENTER, 'edit.php?post_type=ql_territory'], true)) {
                $items[] = $item;
            }
        }
        
        foreach (self::get_apps() as $app => $data) {
            $position = array_search($app, array_map(fn($item) => $item[2], $menu), true);
            if ($position === false) {
                continue; // plugin desativado ou sem acesso
            }
            
            $this->pages[$app] = $this->get_app_pages($app, $submenu[$app] ?? []);
            $capability = $menu[$position][1];
            $items[] = [$data['label'], $capability, $this->get_app_url($app), $data['label']];
            if (isset($this->pages[$app][$page])) {
                $this->current_app = $app;
            }
            unset($menu[$position], $submenu[$app]);
        }
        $submenu[self::CENTER] = $items;
        
        if ($this->current_app) {
            $this->current_page = $page;
            return self::CENTER;
        }
        return $typenow === 'ql_territory' ? self::CENTER : $parent_file;
    }
    
    /**
     * Item marcado no menu
     */
    public function get_current_item($submenu_file) {
        global $typenow;
        if ($this->current_app) {
            return $this->get_app_url($this->current_app);
        }
        return $typenow === 'ql_territory' ? 'quilombo-lab-territories' : $submenu_file;
    }
    
    private function get_app_pages($app, $items) {
        $pages = [];
        foreach ($items as $item) {
            if (current_user_can($item[1])) {
                // Os traços desenhavam uma árvore no menu lateral
                $pages[$item[2]] = trim(preg_replace('/^[├└─\s]+/u', '', wp_strip_all_tags($item[0])));
            }
        }
        if (!$pages) {
            $pages[$app] = __('Painel', 'quilombo-lab');
        }
        if ($app === 'wp-involve-settings') {
            if (isset($pages[$app])) {
                $pages[$app] = __('Geral', 'quilombo-lab');
            }
            if (isset($pages['wp-involve-dashboard'])) {
                $pages = ['wp-involve-dashboard' => $pages['wp-involve-dashboard']] + $pages;
            }
        }
        return $pages;
    }
    
    private function get_app_url($app) {
        return 'admin.php?page=' . array_key_first($this->pages[$app]);
    }
    
    /**
     * Telas do aplicativo aberto, em abas
     */
    public function render_tabs() {
        if (!$this->current_app || count($this->pages[$this->current_app]) < 2) {
            return;
        }
        $label = self::get_apps()[$this->current_app]['label'];
        $pages = $this->pages[$this->current_app];
        
        $sections = $this->get_sections($this->current_app);
        if ($sections) {
            $tabs = [];
            foreach ($sections as $section) {
                $first = array_key_first($section['pages']);
                $tabs[$first] = $section['label'];
                if (isset($section['pages'][$this->current_page])) {
                    $current = $first;
                    $pages = $section['pages'];
                }
            }
            $this->render_tab_row($tabs, $current ?? '', $label, 'nav-tab-wrapper wp-clearfix');
            $label = $tabs[$current ?? ''] ?? $label;
        }
        if (!$sections || count($pages) > 1) {
            $this->render_tab_row($pages, $this->current_page, $label, $sections ? 'ql-suite-pages' : 'nav-tab-wrapper wp-clearfix');
        }
    }
    
    private function render_tab_row($tabs, $current, $label, $class) {
        $is_main = $class !== 'ql-suite-pages';
        echo '<nav class="' . $class . '" style="margin:' . ($is_main ? '12px 20px 0 2px' : '10px 20px 0 2px;display:flex;flex-wrap:wrap;gap:6px') . '" aria-label="' . esc_attr($label) . '">';
        foreach ($tabs as $page => $title) {
            $style = $is_main ? ['nav-tab', ' nav-tab-active'] : ['button', ' button-primary'];
            echo '<a class="' . $style[0] . ($page === $current ? $style[1] . '" aria-current="' . ($page === $this->current_page ? 'page' : 'true') : '') . '" href="'
                . esc_url(admin_url('admin.php?page=' . $page)) . '">' . esc_html($title) . '</a>';
        }
        echo '</nav>';
    }
    
    /**
     * Um aplicativo com muitas telas pode dividi-las em seções: [['label' => ..., 'pages' => [endereços]]].
     * As telas que não estão em nenhuma ficam na primeira.
     */
    private function get_sections($app) {
        $sections = apply_filters('ql_suite_sections', [])[$app] ?? [];
        if (!$sections) {
            return [];
        }
        $rest = $this->pages[$app];
        foreach ($sections as $i => $section) {
            $sections[$i]['pages'] = array_intersect_key($this->pages[$app], array_flip($section['pages']));
            $rest = array_diff_key($rest, $sections[$i]['pages']);
            // A tela inicial da seção tem o nome dela no menu da Gestão Coletiva sozinha
            foreach (array_keys($sections[$i]['pages'], $section['label'], true) as $home) {
                $sections[$i]['pages'][$home] = __('🏠 Painel', 'quilombo-lab');
            }
        }
        $sections[0]['pages'] = $rest + $sections[0]['pages'];
        return array_values(array_filter($sections, fn($section) => (bool) $section['pages']));
    }
    
    /**
     * Aplicativos da suíte, no painel da Organização
     */
    public function render_apps() {
        if (!$this->pages) {
            return;
        }
        echo '<h2>' . esc_html__('Aplicativos', 'quilombo-lab') . '</h2><div class="ql-dashboard-grid">';
        foreach (array_intersect_key(self::get_apps(), $this->pages) as $app => $data) {
            echo '<div class="ql-dashboard-card"><div class="ql-card-header"><h3>' . esc_html($data['label']) . '</h3></div>'
                . '<div class="ql-card-content"><p>' . esc_html($data['description']) . '</p><p>';
            $sections = $this->get_sections($app);
            $links = $sections ? [] : $this->pages[$app];
            foreach ($sections as $section) {
                $links[array_key_first($section['pages'])] = $section['label'];
            }
            foreach ($links as $page => $title) {
                echo '<a class="button" style="margin:0 6px 6px 0" href="' . esc_url(admin_url('admin.php?page=' . $page)) . '">'
                    . esc_html($title) . '</a>';
            }
            echo '</p></div></div>';
        }
        echo '</div>';
    }
}
