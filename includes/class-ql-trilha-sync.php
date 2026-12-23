<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Classe para sincronização de trilhas Moodle → categorias WordPress
 */
class QL_Trilha_Sync {
    
    private static $instance = null;
    
    // Mapeamento de tipos de trilha
    const TIPOS_TRILHA = [
        'aprendizagem' => 'learning',
        'pesquisa' => 'research', 
        'criacao' => 'creation'
    ];
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('init', [$this, 'init']);
    }
    
    public function init() {
        // Registrar custom post types se necessário
        $this->register_custom_taxonomy();
        
        // O Laboratório é a origem dos projetos: criar projetos a partir dos fundos
        // da Gestão Coletiva duplicaria os que já existem aqui
        if (wp_next_scheduled('ql_trilha_auto_sync')) {
            wp_clear_scheduled_hook('ql_trilha_auto_sync');
        }
        
        // Hook para carregar CSS das páginas de projeto
        add_action('wp_head', [$this, 'maybe_load_project_styles']);
        
        // Hooks para excluir páginas auto-geradas dos menus
        add_filter('wp_get_nav_menu_items', [$this, 'exclude_projeto_pages_from_nav'], 10, 3);
        add_filter('get_pages', [$this, 'exclude_projeto_pages_from_page_lists'], 10, 2);
        add_action('pre_get_posts', [$this, 'exclude_projeto_pages_from_queries']);
    }
    
    /**
     * Registrar taxonomia personalizada para trilhas
     */
    private function register_custom_taxonomy() {
        // TAXONOMIAS DESABILITADAS: Conforme modelo organizativo
        // Trilhas são sincronizadas via Moodle → Projetos, não precisam aparecer no menu WordPress
        // Páginas e categorias são criadas automaticamente para projetos quando publicados
        
        // Manter taxonomias registradas para funcionalidade interna, mas sem interface admin
        register_taxonomy('trilha_tipo', ['page', 'post'], [
            'labels' => [
                'name' => 'Tipos de Trilha',
                'singular_name' => 'Tipo de Trilha',
                'menu_name' => 'Tipos de Trilha'
            ],
            'hierarchical' => true,
            'public' => false, // Removido da interface pública
            'show_ui' => false, // Removido do admin
            'show_admin_column' => false, // Removido das colunas
            'show_in_menu' => false, // Não aparecer no menu
            'rewrite' => ['slug' => 'tipo-trilha']
        ]);
        
        // Taxonomia para trilhas específicas
        register_taxonomy('trilha', ['page', 'post'], [
            'labels' => [
                'name' => 'Trilhas',
                'singular_name' => 'Trilha',
                'menu_name' => 'Trilhas'
            ],
            'hierarchical' => true,
            'public' => false, // Removido da interface pública
            'show_ui' => false, // Removido do admin
            'show_admin_column' => false, // Removido das colunas
            'show_in_menu' => false, // Não aparecer no menu
            'rewrite' => ['slug' => 'trilha']
        ]);
    }
    
    /**
     * Excluir páginas auto-geradas de projetos das consultas do frontend
     * APENAS para listagens, NÃO para acesso direto às páginas
     */
    public function exclude_projeto_pages_from_queries($query) {
        // Só aplicar no frontend e em consultas principais
        if (is_admin() || !$query->is_main_query()) {
            return;
        }
        
        // NÃO aplicar quando está acessando uma página específica
        if ($query->is_page() && !empty($query->get('pagename'))) {
            return;
        }
        
        // NÃO aplicar quando está acessando por page_id
        if ($query->is_page() && !empty($query->get('page_id'))) {
            return;
        }
        
        // Só aplicar em consultas de listagem (home, archive, etc)
        if (!$query->is_home() && !$query->is_front_page() && !$query->is_archive()) {
            return;
        }
        
        // Obter IDs das páginas auto-geradas
        $auto_generated_pages = get_posts([
            'post_type' => 'page',
            'meta_key' => '_ql_auto_generated_page',
            'meta_value' => true,
            'fields' => 'ids',
            'posts_per_page' => -1
        ]);
        
        if (!empty($auto_generated_pages)) {
            // Excluir essas páginas da consulta de listagem
            $exclude = $query->get('post__not_in') ?: [];
            $exclude = array_merge($exclude, $auto_generated_pages);
            $query->set('post__not_in', $exclude);
        }
    }
    
    /**
     * Excluir páginas auto-geradas das listas de páginas
     */
    public function exclude_projeto_pages_from_page_lists($pages, $args) {
        // Se não há páginas ou argumentos específicos, retornar sem modificação
        if (empty($pages) || !is_array($pages)) {
            return $pages;
        }
        
        // Obter IDs das páginas auto-geradas
        $auto_generated_pages = get_posts([
            'post_type' => 'page',
            'meta_key' => '_ql_auto_generated_page',
            'meta_value' => true,
            'fields' => 'ids',
            'posts_per_page' => -1
        ]);
        
        if (empty($auto_generated_pages)) {
            return $pages;
        }
        
        // Filtrar páginas auto-geradas da lista
        $filtered_pages = [];
        foreach ($pages as $page) {
            if (!in_array($page->ID, $auto_generated_pages)) {
                $filtered_pages[] = $page;
            }
        }
        
        return $filtered_pages;
    }
    
    /**
     * Excluir páginas auto-geradas dos menus de navegação
     */
    public function exclude_projeto_pages_from_nav($items, $menu, $args) {
        // Se não há itens, retornar sem modificação
        if (empty($items) || !is_array($items)) {
            return $items;
        }
        
        // Obter IDs das páginas auto-geradas
        $auto_generated_pages = get_posts([
            'post_type' => 'page',
            'meta_key' => '_ql_auto_generated_page',
            'meta_value' => true,
            'fields' => 'ids',
            'posts_per_page' => -1
        ]);
        
        if (empty($auto_generated_pages)) {
            return $items;
        }
        
        // Filtrar itens do menu que correspondem a páginas auto-geradas
        $filtered_items = [];
        foreach ($items as $item) {
            // Verificar se o item do menu corresponde a uma página auto-gerada
            if ($item->type === 'post_type' && $item->object === 'page') {
                if (!in_array($item->object_id, $auto_generated_pages)) {
                    $filtered_items[] = $item;
                }
            } else {
                $filtered_items[] = $item;
            }
        }
        
        return $filtered_items;
    }
    
    /**
     * Carregar estilos CSS para páginas de projeto se necessário
     */
    public function maybe_load_project_styles() {
        if (is_page()) {
            global $post;
            $is_projeto_page = get_post_meta($post->ID, 'ql_is_projeto_page', true);
            
            if ($is_projeto_page) {
                // Carregar template para obter os estilos
                require_once plugin_dir_path(dirname(__FILE__)) . 'templates/projeto-page-template.php';
                QL_Project_Page_Template::print_project_page_styles();
            }
        }
    }
}