<?php
/**
 * Plugin Name: Quilombo Laboratório de Projetos
 * Plugin URI: https://quilombociencia.org
 * Description: Sistema completo de gestão de projetos integrado ao Plugin Gestão Coletiva. Gestão de projetos nativa do WordPress baseada em trilhas do Moodle.
 * Version: 1.18.1
 * Author: Quilombo Ciência
 * Author URI: https://quilombociencia.org
 * License: GPL v3 or later
 * Requires at least: 5.0
 * Tested up to: 6.6
 * Requires PHP: 7.4
 * Text Domain: quilombo-lab
 * Domain Path: /languages
 */

// Impedir acesso direto
if (!defined('ABSPATH')) {
    exit;
}

// Definir constantes do plugin
define('QL_PLUGIN_FILE', __FILE__);
define('QL_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('QL_PLUGIN_URL', plugin_dir_url(__FILE__));
define('QL_PLUGIN_VERSION', '1.18.1'); // manter igual a Version no cabeçalho
define('QL_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('QL_DB_VERSION', '1.10.0');

/**
 * Classe principal do plugin
 */
class QuilomboLaboratorio {
    
    private static $instance = null;
    
    /**
     * Singleton pattern
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Construtor
     */
    private function __construct() {
        add_action('plugins_loaded', [$this, 'init']);
        register_activation_hook(__FILE__, [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);
        
        // Verificar integridade do banco na inicialização
        add_action('init', [$this, 'check_database_integrity'], 1);
        add_action('admin_init', [$this, 'admin_init']);
        
        // Hooks de atualização
        add_action('upgrader_process_complete', [$this, 'on_plugin_update'], 10, 2);
        
        // Admin notices
        add_action('admin_notices', [$this, 'admin_notices']);
    }
    
    /**
     * Carregar textdomain com fallback para inglês
     */
    private function setup_textdomain() {
        // Obter o locale atual
        $locale = get_locale();
        $domain = 'quilombo-lab';
        $mofile = $domain . '-' . $locale . '.mo';
        $path = dirname(QL_PLUGIN_BASENAME) . '/languages/' . $mofile;
        
        // Tentar carregar o idioma específico primeiro
        $loaded = load_plugin_textdomain($domain, false, dirname(QL_PLUGIN_BASENAME) . '/languages');
        
        // Se não conseguiu carregar e o locale não é inglês, tentar carregar inglês como fallback
        if (!$loaded && $locale !== 'en_US') {
            $en_mofile = $domain . '-en_US.mo';
            $en_path = WP_PLUGIN_DIR . '/' . dirname(QL_PLUGIN_BASENAME) . '/languages/' . $en_mofile;
            
            if (file_exists($en_path)) {
                load_textdomain($domain, $en_path);
                error_log("QL: Fallback para inglês aplicado - locale original: $locale");
            }
        }
    }

    /**
     * Inicializar plugin
     */
    public function init() {
        // Verificar dependências
        if (!$this->check_dependencies()) {
            return;
        }
        
        // Carregar arquivos principais
        $this->load_includes();
        
        // Inicializar componentes
        $this->init_components();
        
        // Hooks WordPress
        $this->setup_hooks();
        
        // Carregar idiomas com fallback para inglês
        $this->setup_textdomain();
    }
    
    /**
     * Verificar dependências
     */
    private function check_dependencies() {
        // Verificar versão PHP primeiro
        if (version_compare(PHP_VERSION, '7.4', '<')) {
            add_action('admin_notices', function() {
                echo '<div class="notice notice-error"><p>';
                echo __('Quilombo Laboratório requer PHP 7.4 ou superior. Versão atual: ' . PHP_VERSION, 'quilombo-lab');
                echo '</p></div>';
            });
            return false;
        }
        
        // Verificar se Plugin Gestão Coletiva está ativo (totalmente opcional)
        if (!function_exists('gestao_coletiva_version') && !class_exists('GestaoColetiva') && !class_exists('GC_Projeto')) {
            // Mostrar aviso apenas para administradores e apenas no painel admin
            if (current_user_can('manage_options') && is_admin()) {
                add_action('admin_notices', function() {
                    echo '<div class="notice notice-info is-dismissible"><p>';
                    echo __('Quilombo Laboratório funcionando de forma independente. Para funcionalidades avançadas de gestão financeira, ative o Plugin Gestão Coletiva.', 'quilombo-lab');
                    echo '</p></div>';
                });
            }
            // Plugin funciona completamente sem GC
        }
        
        return true;
    }
    
    /**
     * Carregar arquivos de classes
     */
    private function load_includes() {
        // Core classes - carregar apenas os que existem
        $core_files = [
            'class-ql-config.php',           // Sistema de configurações centralizadas
            'class-ql-settings.php',         // Interface de configurações
            'class-ql-status.php',
            'class-ql-database.php',
            'class-ql-project.php',
            'class-ql-gc-integration.php',
            'class-ql-responsibility-system.php',  // Sistema radicular de responsabilidades
            'class-ql-decision-authority.php'      // Distribuição de poderes de decisão
        ];
        
        foreach ($core_files as $file) {
            $file_path = QL_PLUGIN_PATH . 'includes/' . $file;
            if (file_exists($file_path)) {
                require_once $file_path;
            } else {
                error_log("Quilombo Laboratório: Arquivo não encontrado: {$file}");
            }
        }
        
        // Outros arquivos opcionais - carregar apenas se existirem
        $optional_files = [
            'class-ql-board.php',
            'class-ql-task.php',
            'class-ql-work.php',                 // Ações, subtarefas e horas das tarefas
            'class-ql-column.php',
            'class-ql-user.php',
            'class-ql-timeline.php',
            'class-ql-calendar.php',
            'class-ql-reports.php',
            'class-ql-moodle-integration.php',
            'class-ql-assemblies.php',
            'class-ql-moodle-tasks.php',
            'class-ql-documents.php',
            'class-ql-documentation-forms.php',
            'class-ql-documentation.php',        // Pedidos e submissões de trilhas
            'class-ql-moodle-notices.php',
            'class-ql-deleted-courses.php',
            'class-ql-moodle-page.php',
            'class-ql-moodle-installer.php',
            'class-ql-moodle-push.php',
            'class-ql-moodle-roles.php',
            'class-ql-moodle-profile.php',
            'class-ql-project-roles.php',
            'class-ql-project-authors.php',
            'class-ql-scope.php',
            'class-ql-team-formation.php',
            'class-ql-user-sync.php',
            'class-ql-unified-permissions.php',
            // 'class-ql-sso.php' DESATIVADO: ajax_sso_login entregava sessão a visitantes sem
            // autenticação. Não reativar sem segredo compartilhado/assinatura entre os sistemas.
            'class-ql-admin.php',
            'class-ql-suite.php',
            'class-ql-api.php',
            'class-ql-ajax.php',
            'class-ql-public.php',
            'class-ql-shortcodes.php',
            'class-ql-trilha-sync.php',
            'class-ql-organizational-roles.php', // Novo sistema de papéis organizativos
            'class-ql-instances.php',            // Novo sistema de instâncias organizacionais
            'class-ql-consultations.php',        // Consultas às instâncias
            'class-ql-contestations.php',        // Sistema de contestações
            'class-ql-participation.php',        // Telas das consultas e contestações
            'class-ql-notifications.php',        // Avisos, entregues pelo Moodle
            'class-ql-governance-modes.php',     // Sistema de modos de governança
            'class-ql-territories.php'           // Sistema de territorialização e georreferenciamento
        ];
        
        foreach ($optional_files as $file) {
            $file_path = QL_PLUGIN_PATH . 'includes/' . $file;
            if (file_exists($file_path)) {
                require_once $file_path;
            }
        }
        
        // Incluir página de teste para diagnóstico (remover em produção)
        // if (file_exists(QL_PLUGIN_PATH . 'teste-admin-page.php')) {
        //     require_once QL_PLUGIN_PATH . 'teste-admin-page.php';
        // }
        
        // Fix para sincronização em produção - corrige páginas/categorias faltantes
        if (file_exists(QL_PLUGIN_PATH . 'fix-project-sync-production.php')) {
            require_once QL_PLUGIN_PATH . 'fix-project-sync-production.php';
        }
        
        // Ferramenta administrativa de ressincronização
        if (is_admin() && file_exists(QL_PLUGIN_PATH . 'admin-resync-projects.php')) {
            require_once QL_PLUGIN_PATH . 'admin-resync-projects.php';
        }
        
        // Sincronização hierárquica Moodle → WordPress
        if (file_exists(QL_PLUGIN_PATH . 'moodle-hierarchy-sync.php')) {
            require_once QL_PLUGIN_PATH . 'moodle-hierarchy-sync.php';
        }
        
        // Incluir página de teste do sistema Kanban (comentado para evitar conflitos no frontend)
        // if (file_exists(QL_PLUGIN_PATH . 'admin-test-page.php')) {
        //     require_once QL_PLUGIN_PATH . 'admin-test-page.php';
        // }
    }
    
    /**
     * Inicializar componentes
     */
    private function init_components() {
        // Sistema de configurações - sempre necessário primeiro
        if (class_exists('QL_Config')) {
            QL_Config::get_instance();
        }
        
        // Interface de configurações - apenas para admin
        if (is_admin() && class_exists('QL_Settings')) {
            QL_Settings::get_instance();
        }
        
        // Database setup - sempre necessário
        if (class_exists('QL_Database')) {
            QL_Database::get_instance();
        }
        
        // Sistema de responsabilidades - core do modelo organizativo
        if (class_exists('QL_Responsibility_System')) {
            QL_Responsibility_System::get_instance();
        }
        
        // Sistema de autoridade de decisões - core do modelo organizativo
        if (class_exists('QL_Decision_Authority')) {
            QL_Decision_Authority::get_instance();
        }
        
        // Integração GC - sempre necessário
        if (class_exists('QL_GC_Integration')) {
            QL_GC_Integration::get_instance();
        }
        
        // Admin interface - apenas se existir
        if (is_admin() && class_exists('QL_Admin')) {
            QL_Admin::get_instance();
        }
        
        if (is_admin() && class_exists('QL_Suite')) {
            QL_Suite::get_instance();
        }
        
        // AJAX handlers - apenas se existir
        if (class_exists('QL_Ajax')) {
            QL_Ajax::get_instance();
        }
        
        // REST API - apenas se existir
        if (class_exists('QL_API')) {
            QL_API::get_instance();
        }
        
        // Public interface - apenas se existir
        if (class_exists('QL_Public')) {
            QL_Public::get_instance();
        }
        
        // Shortcodes - apenas se existir
        if (class_exists('QL_Shortcodes')) {
            QL_Shortcodes::get_instance();
        }
        
        // Outras integrações - apenas se existirem
        if (class_exists('QL_Moodle_Integration')) {
            QL_Moodle_Integration::get_instance();
        }
        
        // Instalação do complemento no Moodle
        if (class_exists('QL_Documents')) {
            QL_Documents::get_instance();
            QL_Documentation::get_instance();
        }
        if (class_exists('QL_Moodle_Tasks')) {
            QL_Moodle_Tasks::get_instance();
        }
        if (class_exists('QL_Assemblies')) {
            QL_Assemblies::get_instance();
        }
        if (class_exists('QL_Moodle_Notices')) {
            QL_Moodle_Notices::get_instance();
            QL_Deleted_Courses::get_instance();
        }
        if (class_exists('QL_Moodle_Page')) {
            QL_Moodle_Page::get_instance();
        }
        if (class_exists('QL_Moodle_Installer')) {
            QL_Moodle_Installer::get_instance();
        }
        
        // Papéis do Moodle na lista do WordPress
        if (class_exists('QL_Moodle_Roles')) {
            QL_Moodle_Roles::get_instance();
        }
        if (class_exists('QL_Moodle_Profile')) {
            QL_Moodle_Profile::get_instance();
        }
        if (class_exists('QL_Project_Roles')) {
            QL_Project_Roles::get_instance();
        }
        if (class_exists('QL_Project_Authors')) {
            QL_Project_Authors::get_instance();
        }
        
        // Envio de alterações ao Moodle
        if (class_exists('QL_Moodle_Push')) {
            QL_Moodle_Push::get_instance();
        }
        
        // Formação de equipes - apenas se existir
        if (class_exists('QL_Team_Formation')) {
            QL_Team_Formation::get_instance();
        }
        
        // Sincronização de usuários - sempre importante
        if (class_exists('QL_User_Sync')) {
            QL_User_Sync::get_instance();
        }
        
        // Sistema de permissões unificado - sempre importante
        if (class_exists('QL_Unified_Permissions')) {
            QL_Unified_Permissions::get_instance();
        }
        
        // Sistema SSO - sempre importante
        if (class_exists('QL_SSO')) {
            QL_SSO::get_instance();
        }
        
        // Sincronização de trilhas - sempre importante
        if (class_exists('QL_Trilha_Sync')) {
            QL_Trilha_Sync::get_instance();
        }
        
        // Reports - apenas se existir
        if (class_exists('QL_Reports')) {
            QL_Reports::get_instance();
        }
        
        // Calendar - apenas se existir
        if (class_exists('QL_Calendar')) {
            QL_Calendar::get_instance();
        }
        
        // Sistema de papéis organizativos - sempre importante
        if (class_exists('QL_Organizational_Roles')) {
            QL_Organizational_Roles::get_instance();
        }
        
        // Sistema de instâncias organizacionais - sempre importante  
        if (class_exists('QL_Instances')) {
            QL_Instances::get_instance();
        }
        
        // Sistema de contestações - extensão do sistema de responsabilidades
        if (class_exists('QL_Contestations')) {
            QL_Contestations::get_instance();
        }
        if (class_exists('QL_Participation')) {
            QL_Participation::get_instance();
        }
        if (class_exists('QL_Notifications')) {
            QL_Notifications::get_instance();
        }
        
        // Sistema de modos de governança - visualização e controle organizacional
        if (class_exists('QL_Governance_Modes')) {
            QL_Governance_Modes::get_instance();
        }
        
        // Sistema de territorialização e georreferenciamento - PRIORIDADE 0
        if (class_exists('QL_Territories')) {
            QL_Territories::get_instance();
        }
        if (class_exists('QL_Work')) {
            QL_Work::get_instance();
        }
    }
    
    /**
     * Setup hooks WordPress
     */
    private function setup_hooks() {
        // Assets (public assets loaded by QL_Public::enqueue_scripts)
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        
        // REST API
        add_action('rest_api_init', [$this, 'register_api_routes']);
        
        // Cron jobs
        add_action('ql_daily_cleanup', [$this, 'daily_cleanup']);
        if (!wp_next_scheduled('ql_daily_cleanup')) {
            wp_schedule_event(time(), 'daily', 'ql_daily_cleanup');
        }
    }
    
    /**
     * Enqueue assets administrativos
     */
    public function enqueue_admin_assets($hook) {
        // Só nas páginas do plugin
        $is_ql_page = strpos($hook, 'quilombo-lab') !== false;
        if (!$is_ql_page && strpos($hook, '_page_ql-') === false) {
            return;
        }
        
        wp_enqueue_style(
            'quilombo-lab-admin',
            QL_PLUGIN_URL . 'assets/css/admin.css',
            [],
            QL_PLUGIN_VERSION
        );
        
        wp_enqueue_style(
            'quilombo-lab-task-modals',
            QL_PLUGIN_URL . 'assets/css/task-modals.css',
            ['quilombo-lab-admin'],
            QL_PLUGIN_VERSION
        );
        
        // CSS de correção para problemas críticos
        wp_enqueue_style(
            'quilombo-lab-fix',
            QL_PLUGIN_URL . 'assets/css/kanban-fix.css',
            ['quilombo-lab-admin'],
            QL_PLUGIN_VERSION
        );
        
        // Garantir que jQuery e jQuery UI estão carregados PRIMEIRO
        wp_enqueue_script('jquery');
        wp_enqueue_script('jquery-ui-core');
        wp_enqueue_script('jquery-ui-widget');
        wp_enqueue_script('jquery-ui-mouse');
        wp_enqueue_script('jquery-ui-sortable');
        wp_enqueue_script('jquery-ui-draggable');
        wp_enqueue_script('jquery-ui-droppable');
        
        // Scripts principais reativados para funcionalidade completa
        wp_enqueue_script(
            'quilombo-lab-kanban',
            QL_PLUGIN_URL . 'assets/js/kanban.js',
            ['jquery', 'jquery-ui-core', 'jquery-ui-widget', 'jquery-ui-mouse', 'jquery-ui-sortable', 'jquery-ui-draggable', 'jquery-ui-droppable'],
            QL_PLUGIN_VERSION,
            true
        );
        
        wp_enqueue_script(
            'quilombo-lab-admin',
            QL_PLUGIN_URL . 'assets/js/admin.js',
            ['jquery', 'quilombo-lab-kanban'],
            QL_PLUGIN_VERSION,
            true
        );
        
        // MODAIS FINAIS: Sistema completo com integração backend
        wp_enqueue_script(
            'quilombo-lab-final-modals',
            QL_PLUGIN_URL . 'assets/js/final-working-modals.js',
            ['jquery', 'quilombo-lab-kanban', 'quilombo-lab-admin'],
            QL_PLUGIN_VERSION,
            true
        );
        
        // Grafo de governança - apenas na página de instâncias
        if (strpos($hook, 'quilombo-lab-instances') !== false) {
            wp_enqueue_style(
                'quilombo-lab-governance-graph',
                QL_PLUGIN_URL . 'assets/css/governance-graph.css',
                ['quilombo-lab-admin'],
                QL_PLUGIN_VERSION
            );
            
            wp_enqueue_script(
                'vis-network',
                QL_PLUGIN_URL . 'assets/vendor/vis-network/vis-network.min.js',
                [],
                '9.1.6',
                true
            );
            
            wp_enqueue_script(
                'quilombo-lab-governance-graph',
                QL_PLUGIN_URL . 'assets/js/governance-graph.js',
                ['jquery', 'vis-network', 'quilombo-lab-admin'],
                QL_PLUGIN_VERSION,
                true
            );
        }
        
        // Obter board_id padrão das configurações
        $board_id = 1; // Valor padrão
        if (class_exists('QL_Config')) {
            $config = QL_Config::get_instance();
            $board_id = $config->get('default_board_id', 1);
        }
        
        // Localizar variáveis para múltiplos scripts
        $localize_data = [
            'ajax_url' => admin_url('admin-ajax.php'),
            'rest_url' => rest_url('quilombo-lab/v1/'),
            'nonce' => wp_create_nonce('ql_admin_nonce'),
            'rest_nonce' => wp_create_nonce('wp_rest'),
            'board_id' => $board_id,
            'default_board_id' => $board_id,
            'strings' => [
                'confirm_delete' => __('Tem certeza que deseja excluir?', 'quilombo-lab'),
                'task_moved' => __('Tarefa movida com sucesso!', 'quilombo-lab'),
                'error_moving' => __('Erro ao mover tarefa.', 'quilombo-lab'),
            ]
        ];
        
        // Localizar para todos os scripts que precisam
        // O formulário da tarefa avisa quando o custo não vai para a Gestão Coletiva
        $localize_data['gc_expenses_off'] = class_exists('GC_Lancamento') && !QL_Config::should_auto_create_gc_expenses() ? '1' : '';
        
        wp_localize_script('quilombo-lab-kanban', 'ql_admin', $localize_data);
        wp_localize_script('quilombo-lab-admin', 'ql_admin', $localize_data);
        wp_localize_script('quilombo-lab-final-modals', 'ql_admin', $localize_data);
        
        // Incluir modais em páginas do plugin via hook
        if ($is_ql_page) {
            add_action('admin_footer', [$this, 'include_admin_modals']);
        }
        
        // CORREÇÃO CRÍTICA: Usar output buffering para garantir execução
        add_action('admin_head', [$this, 'include_critical_js_fix']);
        add_action('admin_footer', [$this, 'include_critical_js_fix']);
        add_action('wp_footer', [$this, 'include_critical_js_fix']);
        
        // CORREÇÃO DIRETA: Executar imediatamente se estivermos numa página do plugin
        if (isset($_GET['page']) && strpos($_GET['page'], 'quilombo-lab') !== false) {
            add_action('admin_init', function() {
                ob_start();
                ?>
                <script>
                console.log('🚨 CORREÇÃO DIRETA EXECUTADA - admin_init');
                window.ql_admin = {
                    ajax_url: '<?php echo admin_url('admin-ajax.php'); ?>',
                    nonce: '<?php echo wp_create_nonce('ql_admin_nonce'); ?>'
                };
                </script>
                <?php
                $script = ob_get_clean();
                echo $script;
            });
        }
    }
    
    /**
     * Incluir modais nas páginas administrativas
     */
    public function include_admin_modals() {
        // Verificar se já foram incluídos para evitar duplicação
        static $modals_included = false;
        
        if ($modals_included) {
            return;
        }
        
        $modals_included = true;
        
        // Incluir templates de modais
        if (file_exists(QL_PLUGIN_PATH . 'templates/task-modals.php')) {
            include_once QL_PLUGIN_PATH . 'templates/task-modals.php';
        }
    }
    
    /**
     * Incluir JavaScript crítico inline para correção de problemas
     */
    public function include_critical_js_fix() {
        // Só executar em páginas do Kanban
        if (!isset($_GET['page']) || strpos($_GET['page'], 'quilombo-lab') === false) {
            return;
        }
        
        ?>
        <script type="text/javascript">
        console.log('🔧 CORREÇÃO CRÍTICA INLINE CARREGADA - SUCESSO!');
        
        // Garantir que ql_admin está disponível IMEDIATAMENTE
        window.ql_admin = {
            ajax_url: '<?php echo admin_url('admin-ajax.php'); ?>',
            nonce: '<?php echo wp_create_nonce('ql_admin_nonce'); ?>',
            board_id: <?php echo get_option('ql_default_board_id', 1); ?>
        };
        console.log('✅ window.ql_admin FORÇADO:', window.ql_admin);
        
        // Sobrescrever função de fechamento IMEDIATAMENTE
        window.closeTaskModal = function() {
            console.log('🗙 Fechando modal (INLINE FIX)...');
            if (typeof jQuery !== 'undefined') {
                jQuery('#ql-task-creation-modal, #ql-task-view-modal').remove();
            }
        };
        console.log('✅ closeTaskModal REDEFINIDA');
        
        // Aguardar jQuery e aplicar eventos
        if (typeof jQuery !== 'undefined') {
            jQuery(document).ready(function($) {
                console.log('🔧 jQuery PRONTO - aplicando eventos...');
                
                // Evento ESC
                $(document).off('keydown.qlfix').on('keydown.qlfix', function(e) {
                    if (e.keyCode === 27 && $('.ql-task-creation-modal, .ql-task-view-modal, #ql-task-creation-modal, #ql-task-view-modal').length > 0) {
                        console.log('🔑 ESC DETECTADO - fechando modal');
                        window.closeTaskModal();
                    }
                });
                
                // Evento click fora
                $(document).off('click.qlfix').on('click.qlfix', '#ql-task-creation-modal, #ql-task-view-modal', function(e) {
                    if (e.target === this) {
                        console.log('🖱️ CLICK FORA - fechando modal');
                        window.closeTaskModal();
                    }
                });
                
                console.log('✅ EVENTOS APLICADOS COM SUCESSO!');
            });
        } else {
            console.log('⚠️ jQuery não disponível ainda');
        }
        </script>
        <?php
    }
    
    /**
     * Registrar rotas da API
     */
    public function register_api_routes() {
        if (class_exists('QL_API')) {
            QL_API::register_api_routes();
        }
    }
    
    /**
     * Limpeza diária
     */
    public function daily_cleanup() {
        // Limpar logs antigos
        if (class_exists('QL_Database')) {
            QL_Database::cleanup_old_logs();
        }
        
        // Atualizar estatísticas (método será implementado futuramente)
        // if (class_exists('QL_Reports')) {
        //     QL_Reports::update_daily_stats();
        // }
        
        error_log('Quilombo Laboratório: Limpeza diária executada');
    }
    
    /**
     * Verificar integridade do banco
     */
    public function check_database_integrity() {
        $installed_version = get_option('ql_database_version', '0.0.0');
        
        $needs_update = version_compare($installed_version, QL_DB_VERSION, '<') || (is_admin() && !$this->tables_exist());
        
        // Depois de uma falha, esperar antes de tentar de novo (ver install_or_update_database)
        if ($needs_update && !get_transient('ql_database_error')) {
            $this->install_or_update_database();
        }
        
        if (is_admin() && current_user_can('administrator')) {
            $this->ensure_admin_capabilities();
        }
    }
    
    /**
     * Garantir que administradores tenham todas as capabilities necessárias
     */
    private function ensure_admin_capabilities() {
        $user = wp_get_current_user();
        
        if ($user && in_array('administrator', $user->roles)) {
            $required_caps = [
                'manage_laboratory',
                'manage_projects', 
                'view_all_projects',
                'edit_projects',
                'delete_projects',
                'manage_boards',
                'manage_tasks',
                'view_reports'
            ];
            
            $added = false;
            foreach ($required_caps as $cap) {
                if (!current_user_can($cap)) {
                    $user->add_cap($cap);
                    $added = true;
                }
            }
            
            if ($added) {
                error_log("QL: Capabilities adicionadas automaticamente para usuário " . $user->user_login);
            }
        }
    }
    
    /**
     * Verificar se tabelas principais existem
     */
    private function tables_exist() {
        global $wpdb;
        
        $required_tables = [
            $wpdb->prefix . 'ql_projects',
            $wpdb->prefix . 'ql_boards',
            $wpdb->prefix . 'ql_moodle_mappings'
        ];
        
        foreach ($required_tables as $table) {
            if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
                return false;
            }
        }
        
        return true;
    }
    
    /**
     * Instalar ou atualizar banco de dados
     */
    private function install_or_update_database() {
        try {
            // Incluir classe de database se não existir
            if (!class_exists('QL_Database')) {
                require_once QL_PLUGIN_PATH . 'includes/class-ql-database.php';
            }
            
            QL_Database::migrate();
            
            // Cada módulo cria aqui as próprias tabelas, só na instalação ou atualização
            do_action('ql_install_tables');
            
            $installed_version = get_option('ql_database_version', '0.0.0');
            if ($installed_version === '0.0.0') {
                $this->setup_initial_data();
            }
            
            update_option('ql_database_version', QL_DB_VERSION);
            set_transient('ql_database_updated', true, 60);
            
            error_log('QL: Banco atualizado para versão ' . QL_DB_VERSION);
            
        } catch (Exception $e) {
            set_transient('ql_database_error', $e->getMessage(), 300);
            error_log('QL: Erro ao atualizar banco - ' . $e->getMessage());
        }
    }
    
    /**
     * Configurar dados iniciais - SEM CRIAÇÃO AUTOMÁTICA DE PROJETOS
     */
    private function setup_initial_data() {
        global $wpdb;
        
        // Garantir que as classes necessárias estão carregadas
        if (!class_exists('QL_Config')) {
            require_once QL_PLUGIN_PATH . 'includes/class-ql-config.php';
        }
        
        // Configurar trilha ID 1 como trilha do coletivo (para quando a sincronização acontecer)
        if (!get_option('quilombo_laboratorio_trilha_coletivo')) {
            update_option('quilombo_laboratorio_trilha_coletivo', 1);
            error_log('QL: Auto-detecção - Trilha ID 1 (Site Principal) configurada como trilha do coletivo');
        }
        
        // NOVA ABORDAGEM: Não criar projetos automaticamente
        // O primeiro projeto será criado via sincronização Moodle e terá ID 1
        // Apenas inicializar configurações básicas sem projeto
        
        $current_settings = get_option('quilombo_laboratorio_settings', []);
        if (!isset($current_settings['projeto_coletivo_id'])) {
            // Configurar para 0 até a primeira sincronização definir o projeto coletivo
            $current_settings['projeto_coletivo_id'] = 0;
            update_option('quilombo_laboratorio_settings', $current_settings);
            error_log('QL: Configurações inicializadas - aguardando sincronização Moodle para definir projeto coletivo');
        }
    }
    
    /**
     * Inicialização do admin
     */
    public function admin_init() {
        // Verificar se precisa executar sincronização inicial
        if (get_option('ql_needs_initial_sync', false)) {
            $this->trigger_initial_sync();
            delete_option('ql_needs_initial_sync');
        }
    }
    
    /**
     * Disparar sincronização inicial
     */
    private function trigger_initial_sync() {
        if (class_exists('QL_Moodle_Integration')) {
            try {
                $integration = QL_Moodle_Integration::get_instance();
                $integration->sync_courses_from_moodle();
                set_transient('ql_initial_sync_success', true, 300);
            } catch (Exception $e) {
                error_log('QL: Erro na sincronização inicial: ' . $e->getMessage());
            }
        }
    }
    
    /**
     * Avisos administrativos
     */
    public function admin_notices() {
        if (get_transient('ql_database_updated')) {
            echo '<div class="notice notice-success is-dismissible">';
            echo '<p><strong>Quilombo Laboratório:</strong> Banco de dados atualizado com sucesso!</p>';
            echo '</div>';
            delete_transient('ql_database_updated');
        }
        
        if (get_transient('ql_initial_sync_success')) {
            echo '<div class="notice notice-success is-dismissible">';
            echo '<p><strong>Quilombo Laboratório:</strong> Sincronização inicial com Moodle concluída!</p>';
            echo '</div>';
            delete_transient('ql_initial_sync_success');
        }
        
        if ($error = get_transient('ql_database_error')) {
            echo '<div class="notice notice-error">';
            echo '<p><strong>Quilombo Laboratório:</strong> Erro no banco: ' . esc_html($error) . '</p>';
            echo '</div>';
            delete_transient('ql_database_error');
        }
    }
    
    /**
     * Hook de atualização do plugin
     */
    public function on_plugin_update($upgrader_object, $options) {
        if (isset($options['plugins'])) {
            foreach ($options['plugins'] as $plugin) {
                if (strpos($plugin, 'quilombo-lab') !== false) {
                    $this->install_or_update_database();
                    update_option('ql_needs_initial_sync', true);
                    break;
                }
            }
        }
    }
    
    /**
     * Ativação do plugin
     */
    public function activate() {
        // Na ativação o hook plugins_loaded já passou: carregar os módulos para que criem suas tabelas
        if (!class_exists('QL_Database')) {
            $this->load_includes();
            $this->init_components();
        }
        
        // Instalar/atualizar banco
        $this->install_or_update_database();
        
        // Criar páginas padrão se necessário
        $this->create_default_pages();
        
        // Configurar permissões
        $this->setup_capabilities();
        
        // Agendar sincronização inicial
        update_option('ql_needs_initial_sync', true);
        
        // Instalar ou conferir o complemento do Moodle, em segundo plano
        delete_option('ql_moodle_installer');
        
        // Forçar ressincronização de páginas/categorias dos projetos QL
        delete_option('ql_projects_pages_synced');
        
        // Forçar ressincronização da hierarquia Moodle
        delete_option('ql_moodle_hierarchy_synced');
        
        // Flush rewrite rules
        flush_rewrite_rules();
        
        error_log('Quilombo Laboratório: Plugin ativado com sucesso');
    }
    
    /**
     * Desativação do plugin
     */
    public function deactivate() {
        // Remover cron jobs
        wp_clear_scheduled_hook('ql_daily_cleanup');
        wp_clear_scheduled_hook('ql_moodle_groups_sync');
        wp_clear_scheduled_hook('ql_moodle_notices');
        wp_unschedule_hook('ql_assembly_dates');
        wp_clear_scheduled_hook('ql_notifications_scan');
        wp_clear_scheduled_hook('ql_notifications_send');
        
        // Flush rewrite rules
        flush_rewrite_rules();
        
        error_log('Quilombo Laboratório: Plugin desativado');
    }
    
    /**
     * Criar páginas padrão
     */
    private function create_default_pages() {
        // Página do laboratório principal
        $laboratorio_page = get_page_by_path('laboratorio');
        if (!$laboratorio_page) {
            wp_insert_post([
                'post_title' => 'Laboratório de Projetos',
                'post_name' => 'laboratorio',
                'post_content' => '[ql_dashboard]',
                'post_status' => 'publish',
                'post_type' => 'page',
                'comment_status' => 'closed',
                'ping_status' => 'closed'
            ]);
        }
    }
    
    /**
     * Configurar permissões
     */
    private function setup_capabilities() {
        $admin_role = get_role('administrator');
        $editor_role = get_role('editor');
        $author_role = get_role('author');
        
        // Lista completa de capabilities necessárias
        $all_capabilities = [
            'manage_laboratory',
            'manage_projects', 
            'view_all_projects',
            'edit_projects',
            'delete_projects',
            'manage_boards',
            'manage_tasks',
            'view_reports',
            'ql_manage_all_projects',
            'ql_manage_settings',
            'ql_view_reports',
            'ql_manage_users'
        ];
        
        // Capabilities para administradores (todas)
        if ($admin_role) {
            foreach ($all_capabilities as $cap) {
                $admin_role->add_cap($cap);
            }
        }
        
        // Capabilities para editores
        if ($editor_role) {
            $editor_caps = [
                'manage_projects',
                'view_all_projects',
                'edit_projects',
                'manage_boards',
                'manage_tasks',
                'view_reports',
                'ql_manage_projects',
                'ql_view_reports'
            ];
            foreach ($editor_caps as $cap) {
                $editor_role->add_cap($cap);
            }
        }
        
        // Capabilities para autores
        if ($author_role) {
            $author_caps = [
                'view_all_projects',
                'manage_tasks',
                'ql_create_tasks',
                'ql_edit_own_tasks'
            ];
            foreach ($author_caps as $cap) {
                $author_role->add_cap($cap);
            }
        }
    }
}

// Inicializar plugin
QuilomboLaboratorio::get_instance();

// Funções utilitárias globais
function ql_get_project($project_id) {
    if (class_exists('QL_Project')) {
        return QL_Project::get_instance()->get_by_id($project_id);
    }
    return null;
}

function ql_get_current_user_projects() {
    if (class_exists('QL_Project')) {
        return QL_Project::get_instance()->get_user_projects(get_current_user_id());
    }
    return [];
}

function ql_create_task($project_id, $task_data) {
    if (class_exists('QL_Task')) {
        return QL_Task::get_instance()->create(array_merge($task_data, ['project_id' => $project_id]));
    }
    return null;
}

function ql_get_project_board($project_id) {
    if (class_exists('QL_Board')) {
        return QL_Board::get_instance()->get_by_project($project_id);
    }
    return null;
}

/**
 * Traduzir status de projeto para exibição
 */
function ql_translate_project_status($status) {
    $translations = [
        'active' => 'Ativo',
        'on_hold' => 'Pausado',
        'completed' => 'Finalizado',
        'archived' => 'Arquivado',
        'cancelled' => 'Cancelado',
        'planning' => 'Planejamento',
        'draft' => 'Rascunho',
        'ativo' => 'Ativo',
        'pausado' => 'Pausado',
        'finalizado' => 'Finalizado',
        'arquivado' => 'Arquivado',
        'rascunho' => 'Rascunho'
    ];
    
    return $translations[$status] ?? ucfirst($status);
}