<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Classe para integração com Moodle - Sincronização de Trilhas
 */
class QL_Moodle_Integration {
    
    private static $instance = null;
    
    // Configurações da API Moodle
    private $moodle_url;
    private $moodle_token;
    private $api_endpoint;
    
    // Mapeamento de cursos -> projetos
    const TIPOS_TRILHA_MOODLE = [
        'trilha-aprendizagem' => 'aprendizagem',
        'trilha-pesquisa' => 'pesquisa',
        'trilha-criacao' => 'criacao',
        'learning' => 'aprendizagem',
        'research' => 'pesquisa',
        'creation' => 'criacao'
    ];
    
    /** A categoria da trilha em processamento não pôde ser lida no Moodle */
    private $category_unknown = false;
    
    /** A categoria da trilha diz o tipo dela, em vez de ele ser o padrão */
    private $category_states_type = false;
    
    /** Quadro inicial de cada tipo de trilha */
    const BOARD_TEMPLATES = [
        'aprendizagem' => [
            'name' => 'Trilha de Aprendizagem',
            'columns' => [
                ['name' => 'Planejamento', 'color' => '#e74c3c'],
                ['name' => 'Estudando', 'color' => '#f39c12'],
                ['name' => 'Praticando', 'color' => '#3498db'],
                ['name' => 'Revisão', 'color' => '#9b59b6'],
                ['name' => 'Concluído', 'color' => '#27ae60']
            ]
        ],
        'pesquisa' => [
            'name' => 'Metodologia de Pesquisa',
            'columns' => [
                ['name' => 'Questão de Pesquisa', 'color' => '#9b59b6'],
                ['name' => 'Coleta de Dados', 'color' => '#e67e22'],
                ['name' => 'Análise', 'color' => '#2980b9'],
                ['name' => 'Validação', 'color' => '#16a085'],
                ['name' => 'Publicação', 'color' => '#27ae60']
            ]
        ],
        'criacao' => [
            'name' => 'Desenvolvimento de Projeto',
            'columns' => [
                ['name' => 'Problema', 'color' => '#e74c3c'],
                ['name' => 'Ideação', 'color' => '#f1c40f'],
                ['name' => 'Planejamento', 'color' => '#e67e22'],
                ['name' => 'Desenvolvimento', 'color' => '#3498db'],
                ['name' => 'Avaliação', 'color' => '#9b59b6'],
                ['name' => 'Concluída', 'color' => '#27ae60']
            ]
        ],
        'assembleia' => [
            'name' => 'Assembleia',
            'columns' => [
                ['name' => 'Proposta', 'color' => '#9b59b6'],
                ['name' => 'Convocação', 'color' => '#e67e22'],
                ['name' => 'Pauta', 'color' => '#3498db'],
                ['name' => 'Deliberação', 'color' => '#e74c3c'],
                ['name' => 'Encaminhamentos', 'color' => '#16a085'],
                ['name' => 'Concluída', 'color' => '#27ae60']
            ]
        ]
    ];
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('init', [$this, 'init']);
        add_action('wp_ajax_ql_sync_moodle_courses', [$this, 'ajax_sync_courses']);
        add_action('wp_ajax_ql_test_moodle_connection', [$this, 'ajax_test_connection']);
        add_action('wp_ajax_ql_sync_all_project_members', [$this, 'ajax_sync_all_project_members']);
        add_action('wp_ajax_ql_get_all_groups', [$this, 'ajax_get_all_groups']);
        add_action('wp_ajax_ql_get_all_groupings', [$this, 'ajax_get_all_groupings']);
        add_action('wp_ajax_ql_detect_moodle_roles', [$this, 'ajax_detect_moodle_roles']);
        add_action('wp_ajax_ql_import_course_roles', [$this, 'ajax_import_course_roles']);
        add_action('wp_ajax_ql_import_all_course_roles', [$this, 'ajax_import_all_course_roles']);
        add_action('wp_ajax_ql_update_active_roles', [$this, 'ajax_update_active_roles']);
        
        // Cron job para sincronização automática
        add_action('ql_moodle_sync', [$this, 'scheduled_sync']);
        
        // Grupos das trilhas viram círculos dos projetos: verificação frequente e leve
        add_filter('cron_schedules', [$this, 'add_cron_schedules']);
        add_action('ql_moodle_groups_sync', [$this, 'sync_enrolments'], 5);
        add_action('ql_moodle_groups_sync', [$this, 'sync_instances_from_moodle']);
        
        // Hook para sincronização automática de instâncias quando configurações são atualizadas
        add_action('ql_moodle_settings_updated', [$this, 'sync_instances_from_moodle']);
        
        // Hook para sincronização de membros com delay
        add_action('ql_sync_project_members_delayed', [$this, 'sync_project_members_delayed_handler'], 10, 2);
        
        // Hook para quando configurações do Moodle são atualizadas
        add_action('update_option_quilombo_laboratorio_settings', [$this, 'on_settings_updated'], 10, 2);
        
        // Hooks desabilitados - círculos/núcleos são importados do Moodle, não criados pelo plugin
        // add_action('ql_circle_created', [$this, 'on_circle_created'], 10, 2);
        // add_action('ql_nucleus_created', [$this, 'on_nucleus_created'], 10, 2);
        
        // Alteração no WordPress: antecipar a sincronização com o Moodle
        add_action('ql_moodle_sync_now', [$this, 'sync_enrolments']);
        add_action('ql_organizational_role_assigned', [$this, 'on_organizational_role_changed'], 10, 3);
        add_action('ql_organizational_role_removed', [$this, 'on_organizational_role_changed'], 10, 3);
    }
    
    public function init() {
        // Carregar configurações
        $this->load_settings();
        
        // Registrar cron job se não existir
        if (!wp_next_scheduled('ql_moodle_sync')) {
            wp_schedule_event(time(), 'daily', 'ql_moodle_sync');
        }
        
        if (!wp_next_scheduled('ql_moodle_groups_sync')) {
            wp_schedule_event(time(), 'ql_quinze_minutos', 'ql_moodle_groups_sync');
        }
        
        // Detectar papéis no Moodle se ainda não foi feito
        // No máximo uma tentativa por dia, e nunca na carga de uma página pública
        if ((is_admin() || wp_doing_cron()) && empty(get_option('ql_moodle_roles_config', [])) && !get_transient('ql_moodle_roles_checked')) {
            set_transient('ql_moodle_roles_checked', 1, DAY_IN_SECONDS);
            $this->detect_moodle_organizational_roles();
        }
        
        // Adicionar menu admin se necessário
        add_action('admin_menu', [$this, 'add_admin_menu'], 20);
    }
    
    public function add_cron_schedules($schedules) {
        $schedules['ql_quinze_minutos'] = [
            'interval' => 15 * MINUTE_IN_SECONDS,
            'display' => 'A cada 15 minutos'
        ];
        return $schedules;
    }
    
    /**
     * Carregar configurações do Moodle
     */
    private function load_settings() {
        $moodle_settings = QL_Config::get_moodle_settings();
        
        $this->moodle_url = rtrim($moodle_settings['url'] ?: '', '/');
        $this->moodle_token = $moodle_settings['token'] ?: '';
        
        if (!empty($this->moodle_url)) {
            $this->api_endpoint = $this->moodle_url . '/webservice/rest/server.php';
        } else {
            $this->api_endpoint = '';
            error_log('QL Moodle Integration: URL do Moodle não configurada');
        }
    }
    
    /**
     * Adicionar submenu para Moodle
     */
    public function add_admin_menu() {
        if (current_user_can('manage_options')) {
            add_submenu_page(
                'quilombo-lab',
                __('Integração Moodle', 'quilombo-lab'),
                __('🎓 Moodle', 'quilombo-lab'),
                'manage_options',
                'quilombo-lab-moodle',
                [$this, 'moodle_admin_page']
            );
        }
    }
    
    /**
     * Página administrativa do Moodle
     */
    public function moodle_admin_page() {
        $connection_status = $this->test_connection();
        
        ?>
        <div class="wrap">
            <h1><?php _e('Integração com Moodle', 'quilombo-lab'); ?></h1>
            
            <div class="ql-moodle-status">
                <h2><?php _e('Status da Conexão', 'quilombo-lab'); ?></h2>
                
                <?php if ($connection_status['success']): ?>
                    <div class="notice notice-success">
                        <p>✅ <strong><?php _e('Conectado ao Moodle', 'quilombo-lab'); ?></strong></p>
                        <p><?php printf(__('Site: %s', 'quilombo-lab'), esc_url($this->moodle_url)); ?></p>
                        <p><?php printf(__('Versão: %s', 'quilombo-lab'), esc_html($connection_status['data']['sitename'] ?? 'N/A')); ?></p>
                    </div>
                <?php else: ?>
                    <div class="notice notice-error">
                        <p>❌ <strong><?php _e('Erro na conexão com Moodle', 'quilombo-lab'); ?></strong></p>
                        <p><?php echo esc_html($connection_status['message']); ?></p>
                        <p>
                            <a href="<?php echo admin_url('admin.php?page=quilombo-lab-settings'); ?>" class="button">
                                <?php _e('Verificar Configurações', 'quilombo-lab'); ?>
                            </a>
                        </p>
                    </div>
                <?php endif; ?>
            </div>
            
            <?php if ($connection_status['success']): ?>
                <div class="ql-moodle-actions">
                    <h2><?php _e('Sincronização de Trilhas', 'quilombo-lab'); ?></h2>
                    
                    <div class="ql-sync-actions">
                        <button id="ql-test-connection" class="button">
                            <?php _e('🔄 Testar Conexão', 'quilombo-lab'); ?>
                        </button>
                        
                        <button id="ql-sync-courses" class="button button-primary">
                            <?php _e('📥 Sincronizar Cursos/Trilhas', 'quilombo-lab'); ?>
                        </button>
                        
                        <button id="ql-sync-all-members" class="button button-secondary">
                            <?php _e('👥 Sincronizar Todos os Membros', 'quilombo-lab'); ?>
                        </button>
                        
                        <button id="ql-view-courses" class="button">
                            <?php _e('👀 Ver Cursos Disponíveis', 'quilombo-lab'); ?>
                        </button>
                    </div>
                    
                    <div id="ql-sync-results" style="margin-top: 20px;"></div>
                </div>
                
                <div class="ql-moodle-courses">
                    <h2><?php _e('Cursos Mapeados', 'quilombo-lab'); ?></h2>
                    <?php $this->display_mapped_courses(); ?>
                </div>
                
                <?php QL_Moodle_Installer::get_instance()->render(); ?>
                <?php QL_Moodle_Push::get_instance()->render_settings(); ?>
            <?php endif; ?>
        </div>
        
        <style>
        .ql-sync-actions {
            margin: 20px 0;
        }
        
        .ql-sync-actions .button {
            margin-right: 10px;
        }
        
        .ql-moodle-courses table {
            margin-top: 15px;
        }
        
        .ql-course-actions {
            white-space: nowrap;
        }
        
        #ql-sync-results {
            background: #f1f1f1;
            border-left: 4px solid #0073aa;
            padding: 15px;
            display: none;
        }
        
        #ql-sync-results.success {
            border-left-color: #00a32a;
            background: #f0fff4;
        }
        
        #ql-sync-results.error {
            border-left-color: #d63638;
            background: #ffeaed;
        }
        </style>
        
        <script>
        jQuery(document).ready(function($) {
            $('#ql-test-connection').on('click', function() {
                var $btn = $(this);
                var $results = $('#ql-sync-results');
                
                $btn.prop('disabled', true).text('Testando...');
                $results.removeClass('success error').show().html('Testando conexão com Moodle...');
                
                $.post(ajaxurl, {
                    action: 'ql_test_moodle_connection',
                    nonce: '<?php echo wp_create_nonce('ql_admin_nonce'); ?>'
                }, function(response) {
                    if (response.success) {
                        $results.addClass('success').html('<strong>✅ Conectado!</strong><br>' + response.data.message);
                    } else {
                        $results.addClass('error').html('<strong>❌ Erro:</strong> ' + response.data);
                    }
                }).always(function() {
                    $btn.prop('disabled', false).text('🔄 Testar Conexão');
                });
            });
            
            $('#ql-sync-courses').on('click', function() {
                var $btn = $(this);
                var $results = $('#ql-sync-results');
                
                if (!confirm('Deseja sincronizar os cursos do Moodle? Isso pode criar novos projetos no Laboratório.')) {
                    return;
                }
                
                $btn.prop('disabled', true).text('Sincronizando...');
                $results.removeClass('success error').show().html('Buscando cursos do Moodle e criando projetos...');
                
                $.post(ajaxurl, {
                    action: 'ql_sync_moodle_courses',
                    nonce: '<?php echo wp_create_nonce('ql_admin_nonce'); ?>'
                }, function(response) {
                    if (response.success) {
                        $results.addClass('success').html('<strong>✅ Sincronização completa!</strong><br>' + response.data.message);
                        // Recarregar página após sucesso para mostrar novos projetos
                        setTimeout(function() {
                            location.reload();
                        }, 2000);
                    } else {
                        $results.addClass('error').html('<strong>❌ Erro na sincronização:</strong> ' + response.data);
                    }
                }).always(function() {
                    $btn.prop('disabled', false).text('📥 Sincronizar Cursos/Trilhas');
                });
            });
            
            $('#ql-sync-all-members').on('click', function() {
                var $btn = $(this);
                var $results = $('#ql-sync-results');
                
                if (!confirm('Deseja sincronizar os membros de todos os projetos Moodle? Isso pode levar alguns minutos.')) {
                    return;
                }
                
                $btn.prop('disabled', true).text('Sincronizando membros...');
                $results.removeClass('success error').show().html('Buscando participantes dos cursos Moodle e sincronizando membros dos projetos...');
                
                $.post(ajaxurl, {
                    action: 'ql_sync_all_project_members',
                    nonce: '<?php echo wp_create_nonce('ql_admin_nonce'); ?>'
                }, function(response) {
                    if (response.success) {
                        $results.addClass('success').html('<strong>✅ Sincronização de membros completa!</strong><br>' + response.data.message);
                    } else {
                        $results.addClass('error').html('<strong>❌ Erro na sincronização de membros:</strong> ' + response.data);
                    }
                }).always(function() {
                    $btn.prop('disabled', false).text('👥 Sincronizar Todos os Membros');
                });
            });
        });
        </script>
        <?php
    }
    
    /**
     * Exibir cursos mapeados
     */
    private function display_mapped_courses() {
        global $wpdb;
        
        $mapped_courses = $wpdb->get_results(
            "SELECT mm.*, p.name as project_name, p.status as project_status, p.settings as project_settings
             FROM {$wpdb->prefix}ql_moodle_mappings mm 
             LEFT JOIN {$wpdb->prefix}ql_projects p ON mm.ql_project_id = p.id 
             ORDER BY mm.is_collective DESC, mm.course_name ASC"
        );
        
        if (empty($mapped_courses)) {
            echo '<p><em>' . __('Nenhum curso foi sincronizado ainda.', 'quilombo-lab') . '</em></p>';
            return;
        }
        
        ?>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th><?php _e('Curso Moodle', 'quilombo-lab'); ?></th>
                    <th><?php _e('Projeto Laboratório', 'quilombo-lab'); ?></th>
                    <th><?php _e('Tipo', 'quilombo-lab'); ?></th>
                    <th><?php _e('Status', 'quilombo-lab'); ?></th>
                    <th><?php _e('Última Sync', 'quilombo-lab'); ?></th>
                    <th><?php _e('Ações', 'quilombo-lab'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($mapped_courses as $course): 
                    $project_settings = json_decode($course->project_settings, true);
                    $is_virtual = isset($project_settings['is_virtual_course']) && $project_settings['is_virtual_course'];
                    $limited_access = isset($project_settings['limited_access']) && $project_settings['limited_access'];
                ?>
                    <tr<?php echo $course->is_collective ? ' class="ql-collective-course"' : ''; ?>>
                        <td>
                            <strong><?php echo esc_html($course->course_name); ?></strong>
                            <?php if ($course->is_collective): ?>
                                <span class="ql-collective-badge">🏛️ PROJETO COLETIVO</span>
                            <?php endif; ?>
                            <?php if ($limited_access): ?>
                                <span class="ql-limited-access-badge">⚠️ ACESSO LIMITADO</span>
                            <?php endif; ?>
                            <br><small>ID: <?php echo $course->moodle_course_id; ?></small>
                        </td>
                        <td>
                            <?php if ($course->project_name): ?>
                                <a href="<?php echo admin_url('admin.php?page=quilombo-lab-project-boards&project_id=' . $course->ql_project_id); ?>">
                                    <?php echo esc_html($course->project_name); ?>
                                </a>
                            <?php else: ?>
                                <em><?php _e('Projeto não encontrado', 'quilombo-lab'); ?></em>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="ql-trilha-tipo ql-tipo-<?php echo esc_attr($course->trilha_type); ?>">
                                <?php echo esc_html(ucfirst($course->trilha_type)); ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($course->project_status): ?>
                                <span class="ql-status-badge ql-status-<?php echo esc_attr($course->project_status); ?>">
                                    <?php echo esc_html(ql_translate_project_status($course->project_status)); ?>
                                </span>
                            <?php else: ?>
                                <span class="ql-status-badge ql-status-error">Erro</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php echo date_i18n('d/m/Y H:i', strtotime($course->last_sync)); ?>
                        </td>
                        <td class="ql-course-actions">
                            <button class="button button-small ql-resync-course" data-course-id="<?php echo $course->moodle_course_id; ?>">
                                🔄 Re-sync
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        
        <style>
        .ql-trilha-tipo {
            padding: 3px 8px;
            border-radius: 10px;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
        }
        
        .ql-tipo-aprendizagem { background: #e3f2fd; color: #1976d2; }
        .ql-tipo-pesquisa { background: #f3e5f5; color: #7b1fa2; }
        .ql-tipo-criacao { background: #fff3e0; color: #f57c00; }
        
        .ql-collective-course {
            background-color: #f8fff8 !important;
            border-left: 4px solid #27ae60;
        }
        
        .ql-collective-badge {
            background: #27ae60;
            color: white;
            padding: 2px 6px;
            border-radius: 12px;
            font-size: 10px;
            font-weight: bold;
            margin-left: 8px;
            display: inline-block;
        }
        
        .ql-limited-access-badge {
            background: #f39c12;
            color: white;
            padding: 2px 6px;
            border-radius: 12px;
            font-size: 10px;
            font-weight: bold;
            margin-left: 4px;
            display: inline-block;
        }
        </style>
        <?php
    }
    
    /**
     * Testar conexão com Moodle via AJAX
     */
    public function ajax_test_connection() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce') || !current_user_can('manage_options')) {
            wp_die('Acesso negado');
        }
        
        $result = $this->test_connection();
        
        if ($result['success']) {
            wp_send_json_success([
                'message' => 'Conexão estabelecida com sucesso! Site: ' . ($result['data']['sitename'] ?? 'Moodle')
            ]);
        } else {
            wp_send_json_error($result['message']);
        }
    }
    
    /**
     * Sincronizar cursos via AJAX
     */
    public function ajax_sync_courses() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce') || !current_user_can('manage_options')) {
            wp_die('Acesso negado');
        }
        
        try {
            $result = $this->sync_courses_from_moodle();
            
            if ($result['success']) {
                wp_send_json_success([
                    'message' => sprintf(
                        'Sincronizados %d cursos. %d projetos criados, %d atualizados.',
                        $result['courses_processed'],
                        $result['projects_created'],
                        $result['projects_updated']
                    )
                ]);
            } else {
                wp_send_json_error($result['message']);
            }
            
        } catch (Exception $e) {
            wp_send_json_error('Erro na sincronização: ' . $e->getMessage());
        }
    }
    
    /**
     * Verificar se o Moodle está configurado
     */
    public function is_moodle_configured() {
        return !empty($this->moodle_url) && !empty($this->moodle_token);
    }

    /**
     * Fazer requisição à API do Moodle (método auxiliar)
     * Recebe parâmetros completos incluindo wsfunction e wstoken
     */
    private function make_request($params) {
        if (empty($this->api_endpoint)) {
            throw new Exception('Endpoint da API Moodle não configurado');
        }

        $response = wp_remote_post($this->api_endpoint, [
            'body' => $params,
            'timeout' => 30,
            'headers' => [
                'User-Agent' => 'Quilombo-Laboratorio-Plugin/1.0'
            ]
        ]);

        if (is_wp_error($response)) {
            throw new Exception('Erro na requisição: ' . $response->get_error_message());
        }

        $http_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($http_code !== 200) {
            throw new Exception('HTTP Error ' . $http_code);
        }

        $data = json_decode($body, true);

        // Verificar se houve erro da API Moodle
        if (isset($data['exception']) || isset($data['errorcode'])) {
            $error_msg = $data['message'] ?? $data['exception'] ?? 'Erro desconhecido da API Moodle';
            throw new Exception('Erro da API Moodle: ' . $error_msg);
        }

        return $data;
    }

    /**
     * Testar conexão com Moodle
     */
    public function test_connection() {
        if (!$this->is_moodle_configured()) {
            return [
                'success' => false,
                'message' => 'URL do Moodle ou token não configurados. Verifique as configurações do plugin.'
            ];
        }
        
        try {
            $response = $this->call_moodle_api('core_webservice_get_site_info');
            
            if ($response && isset($response['sitename'])) {
                return [
                    'success' => true,
                    'site_name' => $response['sitename'],
                    'version' => $response['release'] ?? '',
                    'data' => $response,
                    'message' => 'Conexão estabelecida com sucesso'
                ];
            } else {
                return [
                    'success' => false,
                    'message' => 'Resposta inválida do Moodle. Verifique o token de API.'
                ];
            }
            
        } catch (Exception $e) {
            $error_message = $e->getMessage();
            
            // Se é erro HTTP 500, tentar diagnóstico e correção automática
            if (strpos($error_message, 'HTTP Error 500') !== false || strpos($error_message, 'Erro interno do servidor Moodle') !== false) {
                $diagnostic = $this->diagnose_moodle_issue();
                return [
                    'success' => false,
                    'message' => 'Erro no servidor Moodle: ' . $error_message . '\n\nDiagnóstico: ' . $diagnostic['message'],
                    'diagnostic' => $diagnostic
                ];
            }
            
            return [
                'success' => false,
                'message' => 'Erro ao conectar: ' . $error_message
            ];
        }
    }
    
    /**
     * Diagnosticar problemas comuns do Moodle
     */
    private function diagnose_moodle_issue() {
        $moodle_path = str_replace('/webservice/rest/server.php', '', $this->api_endpoint);
        $moodle_path = str_replace('http://localhost', '/var/www/html', $moodle_path);
        
        $issues = [];
        $solutions = [];
        
        // Verificar se existe diretório de cache
        $cache_path = $moodle_path . '/cache/classes';
        if (!is_dir($cache_path)) {
            $issues[] = 'Diretório de cache não existe';
            $solutions[] = 'Criar diretório de cache';
        } else {
            // Verificar se cache está vazio ou corrompido
            $cache_files = glob($cache_path . '/*.php');
            if (empty($cache_files)) {
                $issues[] = 'Cache vazio ou corrompido';
                $solutions[] = 'Regenerar cache do Moodle';
            }
        }
        
        // Verificar arquivo de configuração
        $config_path = $moodle_path . '/config.php';
        if (!file_exists($config_path)) {
            $issues[] = 'Arquivo config.php não encontrado';
        } else {
            $config_content = file_get_contents($config_path);
            if (strpos($config_content, '$CFG->debug') !== false) {
                $solutions[] = 'Modo debug ativado - verificar logs para mais detalhes';
            }
        }
        
        // Verificar logs de erro recentes
        $error_log = '/var/log/apache2/error.log';
        if (file_exists($error_log)) {
            $recent_errors = shell_exec("tail -50 $error_log | grep -i moodle | grep 'Fatal error\\|PHP Error' | tail -3");
            if (!empty($recent_errors)) {
                $issues[] = 'Erros PHP detectados nos logs';
                $solutions[] = 'Verificar logs: ' . trim($recent_errors);
            }
        }
        
        if (empty($issues)) {
            $issues[] = 'Problema não identificado automaticamente';
            $solutions[] = 'Verifique manualmente os logs do Moodle e configurações do servidor web';
        }
        
        return [
            'issues' => $issues,
            'solutions' => $solutions,
            'message' => implode('. ', $issues) . '. Soluções: ' . implode('; ', $solutions)
        ];
    }
    
    /**
     * Sincronizar cursos do Moodle
     */
    public function sync_courses_from_moodle() {
        return $this->with_courses_lock(60, function() {
            return $this->sync_courses_unlocked();
        }) ?: ['success' => false, 'message' => 'Já há uma sincronização de trilhas em andamento'];
    }
    
    /**
     * Criar ou atualizar o projeto de uma trilha. Lança exceção se ela não puder ser lida.
     * @return array|null null se outra sincronização de trilhas não terminou no tempo de espera
     */
    public function sync_course($course_id, $wait = 0) {
        return $this->with_courses_lock($wait, function() use ($course_id) {
            $this->ensure_mappings_table();
            $this->ensure_meta_table();
            $courses = $this->call_moodle_api('core_course_get_courses', ['options[ids][0]' => (int) $course_id]);
            if (!isset($courses[0]['id']) || (int) $courses[0]['id'] !== (int) $course_id) {
                throw new Exception('Trilha não encontrada no Moodle');
            }
            $result = $this->process_moodle_course($this->add_course_images($courses)[0]);
            // O fundo na Gestão Coletiva acompanha o nome e a situação do projeto
            QL_GC_Integration::get_instance()->sync_fund($result['project_id']);
            return $result;
        });
    }
    
    /**
     * Duas sincronizações ao mesmo tempo criariam dois projetos para a mesma trilha
     */
    private function with_courses_lock($wait, $callback) {
        global $wpdb;
        $lock = $wpdb->prefix . 'ql_moodle_courses';
        if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $wait))) {
            return null;
        }
        try {
            return $callback();
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
    
    private function sync_courses_unlocked() {
        error_log('QL Moodle Sync: Iniciando sincronização');
        
        // Garantir que as tabelas estão criadas
        $this->ensure_mappings_table();
        $this->ensure_meta_table();
        
        $connection_test = $this->test_connection();
        if (!$connection_test['success']) {
            error_log('QL Moodle Sync: Falha na conexão: ' . $connection_test['message']);
            throw new Exception('Não foi possível conectar ao Moodle: ' . $connection_test['message']);
        }
        
        error_log('QL Moodle Sync: Conexão estabelecida, buscando cursos');
        
        // Buscar todos os cursos
        $courses = $this->get_moodle_courses();
        
        error_log('QL Moodle Sync: Encontrados ' . count($courses) . ' cursos');
        
        if (empty($courses)) {
            error_log('QL Moodle Sync: Nenhum curso encontrado - verificar permissões do usuário API');
            throw new Exception('Nenhum curso encontrado no Moodle - verificar permissões do usuário da API');
        }
        
        $stats = [
            'courses_processed' => 0,
            'projects_created' => 0,
            'projects_updated' => 0,
            'errors' => []
        ];
        
        foreach ($courses as $course) {
            try {
                // Verificar se é um curso virtual (criado quando não temos acesso ao real)
                $is_virtual = isset($course['_is_virtual_site_course']);
                
                if ($is_virtual) {
                    error_log("QL Moodle Sync: Processando curso virtual do site principal (acesso limitado)");
                }
                
                $result = $this->process_moodle_course($course);
                
                if ($result['created']) {
                    $stats['projects_created']++;
                } else {
                    $stats['projects_updated']++;
                }
                
                $stats['courses_processed']++;
                
                // Log especial para projeto coletivo
                if (isset($result['is_collective']) && $result['is_collective']) {
                    error_log("QL Moodle Sync: Projeto coletivo criado/atualizado - ID: {$result['project_id']}");
                }
                
            } catch (Exception $e) {
                $stats['errors'][] = "Curso {$course['fullname']}: " . $e->getMessage();
                error_log("QL Moodle Sync: Erro ao processar curso {$course['id']}: " . $e->getMessage());
            }
        }
        
        // Verificar se conseguimos identificar/criar trilha coletiva
        $collective_project = $this->get_collective_project();
        if (!$collective_project) {
            // Tentar identificar por padrões alternativos
            $collective_course = $this->identify_collective_trail_by_pattern($courses);
            if (!$collective_course) {
                // Criar trilha coletiva manualmente
                error_log("QL Moodle Sync: Trilha coletiva não encontrada, criando manualmente...");
                $this->create_manual_collective_trail();
            }
        }
        
        // Log de resultado
        error_log("QL Moodle Sync: Processados {$stats['courses_processed']} cursos. Criados: {$stats['projects_created']}, Atualizados: {$stats['projects_updated']}, Erros: " . count($stats['errors']));
        
        return [
            'success' => true,
            'courses_processed' => $stats['courses_processed'],
            'projects_created' => $stats['projects_created'],
            'projects_updated' => $stats['projects_updated'],
            'errors' => $stats['errors']
        ];
    }
    
    /**
     * Obter todos os cursos do Moodle (incluindo curso do site)
     * Método público para uso na interface administrativa
     */
    public function get_cursos_moodle() {
        try {
            $courses = $this->call_moodle_api('core_course_get_courses');
            
            if (!$courses || !is_array($courses)) {
                return [];
            }
            
            // Incluir todos os cursos (incluindo o curso do site ID 1)
            return $courses;
            
        } catch (Exception $e) {
            error_log('Quilombo Laboratório: Erro ao buscar cursos do Moodle: ' . $e->getMessage());
            return [];
        }
    }
    
    /**
     * Obter cursos do Moodle (método interno)
     */
    private function get_moodle_courses() {
        $courses = $this->call_moodle_api('core_course_get_courses');
        
        if (!$courses || !is_array($courses)) {
            throw new Exception('Erro ao buscar cursos do Moodle');
        }
        
        $courses = $this->add_course_images($courses);
        
        // Verificar se conseguimos acessar o curso principal (ID 1)
        $site_course_accessible = $this->check_site_course_access();
        
        if (!$site_course_accessible) {
            // Se não consegue acessar o curso principal, filtrar apenas os acessíveis
            $courses = array_filter($courses, function($course) {
                return $course['id'] != 1;
            });
            
            // Criar entrada manual para o curso principal baseada nas informações do site
            $site_course = $this->create_site_course_entry();
            if ($site_course) {
                array_unshift($courses, $site_course);
            }
            
            return $courses;
        }
        
        // Se tem acesso ao curso principal, retornar todos os cursos
        return $courses;
    }
    
    /**
     * core_course_get_courses não informa a imagem da trilha: buscar em outra função.
     * Se a busca falhar, 'overviewfiles' fica ausente e a imagem atual do projeto é mantida.
     */
    private function add_course_images($courses) {
        try {
            $response = $this->call_moodle_api('core_course_get_courses_by_field', [
                'field' => 'ids',
                'value' => implode(',', array_column($courses, 'id'))
            ]);
        } catch (Exception $e) {
            error_log('QL Moodle: Não foi possível buscar as imagens das trilhas: ' . $e->getMessage());
            return $courses;
        }
        
        $files = array_column($response['courses'] ?? [], 'overviewfiles', 'id');
        foreach ($courses as &$course) {
            if (isset($files[$course['id']])) {
                $course['overviewfiles'] = $files[$course['id']];
            }
        }
        
        return $courses;
    }
    
    /**
     * Processar um curso específico do Moodle
     */
    private function process_moodle_course($course) {
        error_log("QL Moodle: Processando curso ID {$course['id']}: {$course['fullname']}");
        
        // Log para verificar se summary está sendo recebido
        $summary = $course['summary'] ?? '';
        $summary_preview = strlen($summary) > 100 ? substr($summary, 0, 100) . '...' : $summary;
        error_log("QL Moodle: Descrição do curso (summary): " . ($summary ? "'{$summary_preview}'" : 'VAZIA'));
        
        // Determinar tipo de trilha baseado no nome/categoria
        $this->category_unknown = false;
        $this->category_states_type = false;
        $trilha_type = $this->detect_trilha_type($course);
        
        // Verificar se é o projeto coletivo (apenas um por vez)
        $trilha_coletivo_id = get_option('quilombo_laboratorio_trilha_coletivo', 1);
        $is_collective_course = ($course['id'] == $trilha_coletivo_id);
        
        // Log da detecção
        if ($is_collective_course) {
            error_log("QL Moodle: Curso {$course['id']} identificado como trilha coletiva (projeto único do coletivo)");
            
            // Garantir que apenas este seja coletivo - remover outros
            $this->ensure_single_collective_project($course['id']);
        }
        
        // Verificar se já existe projeto mapeado
        $existing_mapping = $this->get_course_mapping($course['id']);
        
        // O Moodle não informou a categoria: a trilha continua com o tipo que tinha
        if ($this->category_unknown && !empty($existing_mapping->trilha_type)) {
            $trilha_type = $existing_mapping->trilha_type;
        } elseif ($existing_mapping && $existing_mapping->trilha_type !== $trilha_type && $this->keeps_guessed_type($course, $existing_mapping)) {
            $trilha_type = $existing_mapping->trilha_type;
        }
        
        if ($existing_mapping) {
            error_log("QL Moodle: Curso {$course['id']} já mapeado para projeto {$existing_mapping->ql_project_id}");
            
            // Verificar se o projeto ainda existe
            global $wpdb;
            $project_exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}ql_projects WHERE id = %d",
                $existing_mapping->ql_project_id
            ));
            
            if ($project_exists) {
                QL_Deleted_Courses::get_instance()->forget($project_exists);
                // Atualizar projeto existente
                $project_id = $this->update_project_from_course($course, $trilha_type, $existing_mapping->ql_project_id);
                $this->update_course_mapping($course['id'], $course, $project_id, $trilha_type);
                QL_Assemblies::get_instance()->sync_from_course($project_id, $course, $trilha_type);
                
                return ['created' => false, 'project_id' => $project_id];
            } else {
                error_log("QL Moodle: Projeto {$existing_mapping->ql_project_id} não existe mais, removendo mapeamento e criando novo");
                // Projeto foi deletado, remover mapeamento e criar novo
                $wpdb->delete($wpdb->prefix . 'ql_moodle_mappings', ['moodle_course_id' => $course['id']]);
                $existing_mapping = null;
            }
        }
        
        if (!$existing_mapping) {
            error_log("QL Moodle: Criando novo projeto para curso {$course['id']}: {$course['fullname']}");
            
            // Criar novo projeto
            $project_id = $this->create_project_from_course($course, $trilha_type, $is_collective_course);
            
            if ($project_id) {
                error_log("QL Moodle: Projeto criado com ID {$project_id}");
                $this->create_course_mapping($course['id'], $course, $project_id, $trilha_type, $is_collective_course);
                
                // Se é trilha coletiva, configurar adequadamente
                if ($is_collective_course) {
                    $this->configure_as_collective_trail($project_id, $course);
                }
                QL_Assemblies::get_instance()->sync_from_course($project_id, $course, $trilha_type);
                
                return ['created' => true, 'project_id' => $project_id, 'is_collective' => $is_collective_course];
            } else {
                error_log("QL Moodle: Falha ao criar projeto para curso {$course['id']}");
                throw new Exception("Falha ao criar projeto para curso {$course['fullname']}");
            }
        }
    }
    
    /**
     * Garantir que apenas um projeto coletivo exista
     */
    private function ensure_single_collective_project($new_collective_course_id) {
        global $wpdb;
        
        // Remover marcação de coletivo de todos os outros mapeamentos
        $wpdb->update(
            $wpdb->prefix . 'ql_moodle_mappings',
            ['is_collective' => 0],
            ['is_collective' => 1],
            ['%d'],
            ['%d']
        );
        
        // Remover marcação de coletivo de todos os projetos
        $wpdb->query("
            UPDATE {$wpdb->prefix}ql_projects 
            SET settings = JSON_REMOVE(settings, '$.is_collective_project')
            WHERE JSON_EXTRACT(settings, '$.is_collective_project') = true
        ");
        
        error_log("QL Moodle: Removidas marcações de coletivo anteriores, preparando para novo coletivo: curso {$new_collective_course_id}");
        
        // Marcar novo mapeamento como coletivo
        $wpdb->update(
            $wpdb->prefix . 'ql_moodle_mappings',
            ['is_collective' => 1],
            ['moodle_course_id' => $new_collective_course_id],
            ['%d'],
            ['%d']
        );
        
        // Buscar e marcar projeto correspondente como coletivo
        $project_id = $wpdb->get_var($wpdb->prepare(
            "SELECT ql_project_id FROM {$wpdb->prefix}ql_moodle_mappings WHERE moodle_course_id = %d",
            $new_collective_course_id
        ));
        
        if ($project_id) {
            // Buscar settings atuais do projeto
            $current_settings = $wpdb->get_var($wpdb->prepare(
                "SELECT settings FROM {$wpdb->prefix}ql_projects WHERE id = %d",
                $project_id
            ));
            
            $settings = json_decode($current_settings, true) ?: [];
            $settings['is_collective_project'] = true;
            
            $wpdb->update(
                $wpdb->prefix . 'ql_projects',
                ['settings' => json_encode($settings)],
                ['id' => $project_id],
                ['%s'],
                ['%d']
            );
            
            QL_Project::get_instance()->mark_as_coletivo($project_id);
            error_log("QL Moodle: Projeto {$project_id} marcado como coletivo único");
        }
    }
    
    /**
     * Detectar tipo de trilha baseado no curso
     */
    private function detect_trilha_type($course) {
        error_log("QL Moodle Debug: Detectando tipo para curso {$course['id']}: {$course['fullname']} (categoria: {$course['categoryid']})");
        
        // Verificar se é a trilha do site principal (sempre tipo Criação)
        $trilha_coletivo_id = get_option('quilombo_laboratorio_trilha_coletivo', 1);
        if ($course['id'] == 1 || $course['id'] == $trilha_coletivo_id) {
            error_log("QL Moodle Debug: Trilha do site identificada - tipo: criacao");
            return 'criacao';
        }
        
        // Primeiro verificar se existe informação de categoria
        $category_type = $this->detect_type_by_category($course);
        error_log("QL Moodle Debug: Tipo por categoria: {$category_type}");
        
        if ($category_type !== 'aprendizagem' || $this->category_states_type) {
            return $category_type;
        }
        
        return $this->guess_type_by_name($course);
    }
    
    /**
     * O tipo já foi deduzido pelo nome da trilha, quando isso valia mais que a categoria Aprendizagem? Então ele fica,
     * para o quadro não mudar sozinho, até a trilha mudar de categoria
     */
    private function keeps_guessed_type($course, $mapping) {
        global $wpdb;
        $category_id = (int) ($course['categoryid'] ?? 0);
        $settings = json_decode((string) $wpdb->get_var($wpdb->prepare(
            "SELECT settings FROM {$wpdb->prefix}ql_projects WHERE id = %d", $mapping->ql_project_id
        )), true) ?: [];
        return (int) ($settings['moodle_category_id'] ?? $category_id) === $category_id
            && $this->guess_type_by_name($course) === $mapping->trilha_type
            && ($category_id === 1 || $this->detect_type_by_category($course) === 'aprendizagem');
    }
    
    /** Só quando a categoria não diz o tipo */
    private function guess_type_by_name($course) {
        // Buscar por palavras-chave no nome
        $name = strtolower($course['fullname'] . ' ' . $course['shortname']);
        
        if (preg_match('/pesquisa|research|investigação/', $name)) {
            error_log("QL Moodle Debug: Tipo detectado por nome: pesquisa");
            return 'pesquisa';
        }
        
        if (preg_match('/criação|creation|design|arte|música/', $name)) {
            error_log("QL Moodle Debug: Tipo detectado por nome: criacao");
            return 'criacao';
        }
        
        // Padrão é aprendizagem
        return 'aprendizagem';
    }
    
    /**
     * Detectar tipo da trilha baseado na categoria do curso Moodle
     */
    private function detect_type_by_category($course) {
        error_log("QL Moodle Debug: --- INICIANDO DETECÇÃO POR CATEGORIA ---");
        
        // Usar apenas categoryid da API (campo sempre presente)
        $category_id = $course['categoryid'] ?? null;
        error_log("QL Moodle Debug: Campo categoryid: " . ($course['categoryid'] ?? 'NULL'));
        error_log("QL Moodle Debug: ID da categoria final: " . ($category_id ?? 'NULL'));
        
        // Se não tem category ID, usar detecção por nome
        if (!$category_id) {
            error_log("QL Moodle Debug: Categoria não disponível - retornando 'aprendizagem'");
            return 'aprendizagem';
        }
        
        
        try {
            error_log("QL Moodle Debug: Buscando informações da categoria {$category_id}...");
            
            // Buscar informações da categoria
            $category_info = $this->get_course_category($category_id);
            error_log("QL Moodle Debug: Informações da categoria retornadas: " . ($category_info ? json_encode($category_info, JSON_UNESCAPED_UNICODE) : 'NULL'));
            
            if (!$category_info) {
                error_log("QL Moodle Debug: Nenhuma informação da categoria encontrada - retornando 'aprendizagem'");
                return 'aprendizagem';
            }
            
            // Obter o caminho completo da categoria (incluindo pais)
            error_log("QL Moodle Debug: Obtendo caminho completo da categoria...");
            $category_path = $this->get_category_path($category_info);
            error_log("QL Moodle Debug: Caminho da categoria: " . json_encode($category_path, JSON_UNESCAPED_UNICODE));
            
            // A categoria Assembleia vale em qualquer nível, mesmo dentro de outra
            foreach ($category_path as $cat) {
                if (strpos(strtolower(remove_accents($cat['name'])), 'assembleia') !== false) {
                    $this->category_states_type = true;
                    return QL_Assemblies::TYPE;
                }
            }
            
            // Primeiro, verificar se alguma categoria no caminho indica o tipo específico
            error_log("QL Moodle Debug: Analisando caminho para tipo específico...");
            $detected_type = $this->analyze_category_path_for_type($category_path);
            error_log("QL Moodle Debug: Tipo detectado na análise do caminho: " . ($detected_type ?? 'NULL'));
            
            if ($detected_type !== null) {
                $this->category_states_type = true;
                error_log("QL Moodle Debug: Tipo específico encontrado no caminho: {$detected_type}");
                return $detected_type;
            }
            
            // Verificar se há "Quilombo" na hierarquia
            error_log("QL Moodle Debug: Verificando se há 'Quilombo' na hierarquia...");
            $has_quilombo_parent = false;
            foreach ($category_path as $cat) {
                if (stripos($cat['name'], 'quilombo') !== false) {
                    $has_quilombo_parent = true;
                    error_log("QL Moodle Debug: Encontrado 'Quilombo' na categoria: {$cat['name']}");
                    break;
                }
            }
            error_log("QL Moodle Debug: Tem Quilombo na hierarquia: " . ($has_quilombo_parent ? 'SIM' : 'NÃO'));
            
            // Se tem Quilombo na hierarquia, aplicar regras específicas
            if ($has_quilombo_parent) {
                error_log("QL Moodle Debug: Aplicando detecção para subcategorias do Quilombo...");
                $quilombo_type = $this->detect_quilombo_subcategory_type($category_path);
                error_log("QL Moodle Debug: Tipo detectado nas subcategorias do Quilombo: {$quilombo_type}");
                return $quilombo_type;
            }
            
            // Se não tem Quilombo na hierarquia, ainda verificar padrões de nomes
            // para casos onde as subcategorias foram criadas diretamente
            error_log("QL Moodle Debug: Aplicando detecção por nomes das categorias...");
            $name_type = $this->detect_type_by_category_names($category_path);
            error_log("QL Moodle Debug: Tipo detectado por nomes: {$name_type}");
            return $name_type;
            
        } catch (Exception $e) {
            error_log("QL Moodle Debug: ERRO na detecção por categoria: " . $e->getMessage());
            error_log("QL Moodle Debug: Stack trace: " . $e->getTraceAsString());
            return 'aprendizagem';
        }
    }
    
    /**
     * Analisar caminho da categoria para identificar tipo específico
     */
    private function analyze_category_path_for_type($category_path) {
        foreach ($category_path as $cat) {
            $cat_name = mb_strtolower($cat['name']);
            error_log("QL Moodle Debug: Analisando nome da categoria: {$cat_name}");
            
            // Verificar padrões mais específicos primeiro
            if (preg_match('/trilhas?\s+de\s+pesquisa|pesquisa\s+e\s+desenvolvimento|research\s+track/i', $cat_name)) {
                error_log("QL Moodle Debug: Padrão específico detectado: pesquisa");
                return 'pesquisa';
            }
            
            if (preg_match('/trilhas?\s+de\s+criação|criação\s+e\s+arte|creation\s+track|design\s+thinking/i', $cat_name)) {
                error_log("QL Moodle Debug: Padrão específico detectado: criacao");
                return 'criacao';
            }
            
            if (preg_match('/trilhas?\s+de\s+aprendizagem|aprendizagem\s+online|learning\s+track/i', $cat_name)) {
                error_log("QL Moodle Debug: Padrão específico detectado: aprendizagem");
                return 'aprendizagem';
            }
            
            // Padrões mais gerais
            if (strpos($cat_name, 'pesquisa') !== false || strpos($cat_name, 'research') !== false) {
                error_log("QL Moodle Debug: Padrão geral detectado: pesquisa");
                return 'pesquisa';
            }
            
            if (strpos($cat_name, 'criação') !== false || strpos($cat_name, 'criacao') !== false || 
                strpos($cat_name, 'creation') !== false || strpos($cat_name, 'arte') !== false ||
                strpos($cat_name, 'design') !== false) {
                error_log("QL Moodle Debug: Padrão geral detectado: criacao");
                return 'criacao';
            }
            
            if (strpos($cat_name, 'aprendizagem') !== false || strpos($cat_name, 'learning') !== false) {
                error_log("QL Moodle Debug: Padrão geral detectado: aprendizagem");
                return 'aprendizagem';
            }
        }
        
        error_log("QL Moodle Debug: Nenhum tipo específico detectado no caminho");
        return null; // Nenhum tipo específico detectado
    }
    
    /**
     * Detectar tipo dentro da hierarquia Quilombo
     */
    private function detect_quilombo_subcategory_type($category_path) {
        // Verificar subcategorias específicas dentro de Quilombo
        foreach ($category_path as $cat) {
            $cat_name = strtolower($cat['name']);
            
            // Trilhas de Pesquisa
            if (strpos($cat_name, 'pesquisa') !== false || 
                strpos($cat_name, 'research') !== false) {
                return 'pesquisa';
            }
            
            // Trilhas de Criação
            if (strpos($cat_name, 'criação') !== false || 
                strpos($cat_name, 'criacao') !== false ||
                strpos($cat_name, 'creation') !== false) {
                return 'criacao';
            }
            
            // Trilhas de Aprendizagem (explícitas)
            if (strpos($cat_name, 'aprendizagem') !== false || 
                strpos($cat_name, 'learning') !== false) {
                return 'aprendizagem';
            }
        }
        
        // Se está em Quilombo mas não tem subcategoria específica, é aprendizagem
        return 'aprendizagem';
    }
    
    /**
     * Detectar tipo baseado apenas nos nomes das categorias
     */
    private function detect_type_by_category_names($category_path) {
        foreach ($category_path as $cat) {
            $cat_name = strtolower($cat['name']);
            
            // Palavras-chave para pesquisa
            $research_keywords = ['pesquisa', 'research', 'investigação', 'ciência', 'científico', 'estudo', 'análise'];
            foreach ($research_keywords as $keyword) {
                if (strpos($cat_name, $keyword) !== false) {
                    return 'pesquisa';
                }
            }
            
            // Palavras-chave para criação
            $creation_keywords = ['criação', 'criacao', 'creation', 'arte', 'design', 'criativo', 'inovação', 'prototipagem'];
            foreach ($creation_keywords as $keyword) {
                if (strpos($cat_name, $keyword) !== false) {
                    return 'criacao';
                }
            }
            
            // Palavras-chave para aprendizagem
            $learning_keywords = ['aprendizagem', 'learning', 'ensino', 'educação', 'formação', 'curso', 'aula'];
            foreach ($learning_keywords as $keyword) {
                if (strpos($cat_name, $keyword) !== false) {
                    return 'aprendizagem';
                }
            }
        }
        
        // Padrão continua sendo aprendizagem
        return 'aprendizagem';
    }
    
    /**
     * Buscar informações de uma categoria específica
     */
    private function get_course_category($category_id) {
        try {
            // Tentar primeiro via API Moodle
            $response = $this->call_moodle_api('core_course_get_categories', [
                'criteria' => [
                    [
                        'key' => 'id',
                        'value' => $category_id
                    ]
                ]
            ]);
            
            if (!empty($response)) {
                error_log("QL Moodle Debug: Categoria obtida via API: " . json_encode($response[0], JSON_UNESCAPED_UNICODE));
                return $response[0];
            }
            
        } catch (Exception $e) {
            error_log("QL Moodle Debug: Erro ao buscar categoria via API {$category_id}: " . $e->getMessage());
        }
        
        // Fallback 1: buscar diretamente no banco do Moodle
        error_log("QL Moodle Debug: Tentando fallback para banco de dados...");
        $db_result = $this->get_course_category_from_db($category_id);
        if ($db_result) {
            return $db_result;
        }
        
        $this->category_unknown = true;
        
        // Fallback 2: usar método de detecção simplificado baseado em IDs conhecidos
        error_log("QL Moodle Debug: Tentando fallback de detecção por IDs conhecidos...");
        return $this->get_category_by_known_patterns($category_id);
    }
    
    /**
     * Buscar categoria diretamente do banco do Moodle como fallback
     */
    private function get_course_category_from_db($category_id) {
        try {
            // Tentar obter configurações do Moodle das configurações do plugin
            $moodle_settings = QL_Config::get_moodle_settings();
            
            // Se não temos configurações de banco, tentar extrair do URL da API
            $db_config = $this->extract_moodle_db_config($moodle_settings);
            
            if (!$db_config) {
                error_log("QL Moodle: Não foi possível obter configurações do banco Moodle");
                return null;
            }
            
            $mysqli = new mysqli(
                $db_config['host'], 
                $db_config['user'], 
                $db_config['pass'], 
                $db_config['name'], 
                $db_config['port']
            );
            
            if ($mysqli->connect_error) {
                error_log("QL Moodle: Erro ao conectar ao banco Moodle: " . $mysqli->connect_error);
                return null;
            }
            
            $mysqli->set_charset('utf8mb4');
            
            // Buscar categoria usando o prefixo correto
            $query = "SELECT id, name, parent, description FROM {$db_config['prefix']}course_categories WHERE id = ?";
            $stmt = $mysqli->prepare($query);
            
            if (!$stmt) {
                error_log("QL Moodle: Erro ao preparar query: " . $mysqli->error);
                $mysqli->close();
                return null;
            }
            
            $stmt->bind_param('i', $category_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($row = $result->fetch_assoc()) {
                $category = [
                    'id' => (int)$row['id'],
                    'name' => $row['name'],
                    'parent' => (int)$row['parent'],
                    'description' => $row['description'] ?? ''
                ];
                
                $stmt->close();
                $mysqli->close();
                return $category;
            }
            
            $stmt->close();
            $mysqli->close();
            error_log("QL Moodle: Categoria {$category_id} não encontrada no banco");
            return null;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao buscar categoria no banco: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Buscar grupos do Moodle (de todos os cursos)
     */
    public function get_all_groups() {
        if (!$this->is_moodle_configured()) {
            throw new Exception('Moodle não configurado');
        }

        try {
            // Primeiro, obter todos os cursos
            $courses = $this->get_moodle_courses();
            $all_groups = [];

            foreach ($courses as $course) {
                $course_id = is_array($course) ? ($course['id'] ?? null) : ($course->id ?? null);
                if (!$course_id) continue;

                try {
                    $groups = $this->get_course_groups($course_id);
                    if (!empty($groups) && is_array($groups)) {
                        foreach ($groups as $group) {
                            // Adicionar course_id ao grupo para referência
                            if (is_array($group)) {
                                $group['courseid'] = $course_id;
                            }
                            $all_groups[] = $group;
                        }
                    }
                } catch (Exception $e) {
                    // Log mas continua com outros cursos
                    error_log('QL Moodle: Erro ao buscar grupos do curso ' . $course_id . ': ' . $e->getMessage());
                }
            }

            return $all_groups;

        } catch (Exception $e) {
            error_log('QL Moodle: Erro ao buscar grupos: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Buscar agrupamentos do Moodle (de todos os cursos)
     */
    public function get_all_groupings() {
        if (!$this->is_moodle_configured()) {
            throw new Exception('Moodle não configurado');
        }

        try {
            // Primeiro, obter todos os cursos
            $courses = $this->get_moodle_courses();
            $all_groupings = [];

            foreach ($courses as $course) {
                $course_id = is_array($course) ? ($course['id'] ?? null) : ($course->id ?? null);
                if (!$course_id) continue;

                try {
                    $groupings = $this->get_course_groupings($course_id);
                    if (!empty($groupings) && is_array($groupings)) {
                        foreach ($groupings as $grouping) {
                            // Adicionar course_id ao agrupamento para referência
                            if (is_array($grouping)) {
                                $grouping['courseid'] = $course_id;
                            }
                            $all_groupings[] = $grouping;
                        }
                    }
                } catch (Exception $e) {
                    // Log mas continua com outros cursos
                    error_log('QL Moodle: Erro ao buscar agrupamentos do curso ' . $course_id . ': ' . $e->getMessage());
                }
            }

            return $all_groupings;

        } catch (Exception $e) {
            error_log('QL Moodle: Erro ao buscar agrupamentos: ' . $e->getMessage());
            throw $e;
        }
    }
    
    /**
     * Buscar grupos de um curso específico
     */
    public function get_course_groups($course_id) {
        if (!$this->is_moodle_configured()) {
            throw new Exception('Moodle não configurado');
        }
        
        try {
            $params = [
                'wsfunction' => 'core_group_get_course_groups',
                'courseid' => $course_id,
                'moodlewsrestformat' => 'json',
                'wstoken' => $this->moodle_token
            ];
            
            $response = $this->make_request($params);
            
            // Lista vazia significa que não há grupos, e isso arquiva círculos: só aceitar uma lista de verdade
            if (!is_array($response)) {
                throw new Exception('Resposta inválida do Moodle ao listar os grupos');
            }
            
            return $response;
            
        } catch (Exception $e) {
            error_log('QL Moodle: Erro ao buscar grupos do curso: ' . $e->getMessage());
            throw $e;
        }
    }
    
    /**
     * Buscar agrupamentos de um curso específico
     */
    public function get_course_groupings($course_id) {
        if (!$this->is_moodle_configured()) {
            throw new Exception('Moodle não configurado');
        }
        
        try {
            $params = [
                'wsfunction' => 'core_group_get_course_groupings',
                'courseid' => $course_id,
                'moodlewsrestformat' => 'json',
                'wstoken' => $this->moodle_token
            ];
            
            $response = $this->make_request($params);
            
            return $response ?: [];
            
        } catch (Exception $e) {
            error_log('QL Moodle: Erro ao buscar agrupamentos do curso: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Buscar os participantes de um grupo (id, nome, e-mail).
     * Lança exceção em caso de falha: quem chama não pode confundir erro com grupo vazio.
     */
    public function get_group_users($course_id, $group_id) {
        $users = $this->call_moodle_api('core_enrol_get_enrolled_users', [
            'courseid' => (int) $course_id,
            'options[0][name]' => 'groupid',
            'options[0][value]' => (int) $group_id
        ]);
        
        if (!is_array($users)) {
            throw new Exception('Resposta inválida ao buscar participantes do grupo ' . $group_id);
        }
        
        return $users;
    }

    /**
     * AJAX - Buscar todos os grupos
     */
    public function ajax_get_all_groups() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissões insuficientes'], 403);
        }
        
        try {
            $groups = $this->get_all_groups();
            wp_send_json_success(['groups' => $groups]);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }
    
    /**
     * AJAX - Buscar todos os agrupamentos
     */
    public function ajax_get_all_groupings() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permissões insuficientes'], 403);
        }
        
        try {
            $groupings = $this->get_all_groupings();
            wp_send_json_success(['groupings' => $groupings]);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    /**
     * Extrair configurações do banco Moodle a partir das configurações da API
     */
    private function extract_moodle_db_config($moodle_settings) {
        // Primeiro verificar se há configurações manuais do banco nas configurações do plugin
        if (!empty($moodle_settings['db_host']) && !empty($moodle_settings['db_name'])) {
            error_log("QL Moodle Debug: Usando configurações manuais do banco");
            return [
                'host' => $moodle_settings['db_host'],
                'user' => $moodle_settings['db_user'] ?? 'root',
                'pass' => $moodle_settings['db_pass'] ?? '',
                'name' => $moodle_settings['db_name'],
                'port' => $moodle_settings['db_port'] ?? 3306,
                'prefix' => $moodle_settings['db_prefix'] ?? 'mdl_'
            ];
        }
        
        // Tentar obter do arquivo de configuração do Moodle
        $config_paths = [
            ABSPATH . '../escola/config.php',  // Desenvolvimento local
            ABSPATH . '../moodle/config.php',  // Possível produção
            '/var/www/moodle/config.php',      // Padrão produção
            '/opt/moodle/config.php',          // Alternativa produção
        ];
        
        error_log("QL Moodle Debug: Tentando localizar config do Moodle. ABSPATH: " . ABSPATH);
        
        foreach ($config_paths as $config_path) {
            error_log("QL Moodle Debug: Verificando caminho: " . $config_path . " - Existe: " . (file_exists($config_path) ? 'SIM' : 'NÃO'));
            if (file_exists($config_path)) {
                $config = $this->load_moodle_config($config_path);
                if ($config) {
                    error_log("QL Moodle Debug: Config carregado com sucesso de: " . $config_path);
                    return $config;
                }
            }
        }
        
        // Fallback: tentar derivar configurações do URL da API
        if (!empty($moodle_settings['url'])) {
            $parsed_url = parse_url($moodle_settings['url']);
            $host = $parsed_url['host'] ?? 'localhost';
            
            error_log("QL Moodle Debug: Usando fallback para host: " . $host);
            error_log("QL Moodle Debug: URL completa do Moodle: " . $moodle_settings['url']);
            
            // Configurações padrão baseadas no host
            $default_configs = [
                'localhost' => [
                    'host' => 'localhost',
                    'user' => 'quilombo',
                    'pass' => '#Palmares@2025',
                    'name' => 'moodle_escola',
                    'port' => 3306,
                    'prefix' => 'mdl_'
                ],
                'quilombociencia.org' => [
                    'host' => 'localhost',
                    'user' => 'quilombo_moodle',
                    'pass' => $this->get_production_db_password(),
                    'name' => 'quilombo_moodle',
                    'port' => 3306,
                    'prefix' => 'mdl_'
                ]
            ];
            
            if (isset($default_configs[$host])) {
                error_log("QL Moodle Debug: Usando config padrão para host: " . $host);
                return $default_configs[$host];
            } else {
                error_log("QL Moodle Debug: Host '{$host}' não encontrado nos configs padrão");
            }
        } else {
            error_log("QL Moodle Debug: URL do Moodle não configurada");
        }
        
        error_log("QL Moodle: Não foi possível determinar configurações do banco Moodle");
        return null;
    }
    
    /**
     * Carregar configurações do arquivo config.php do Moodle
     */
    private function load_moodle_config($config_path) {
        try {
            // Capturar configurações em escopo isolado
            $get_config = function() use ($config_path) {
                $CFG = new stdClass();
                include $config_path;
                return $CFG;
            };
            
            $CFG = $get_config();
            
            if ($CFG && isset($CFG->dbname, $CFG->dbuser, $CFG->dbpass)) {
                return [
                    'host' => $CFG->dbhost ?? 'localhost',
                    'user' => $CFG->dbuser,
                    'pass' => $CFG->dbpass,
                    'name' => $CFG->dbname,
                    'port' => $CFG->dboptions['dbport'] ?? 3306,
                    'prefix' => $CFG->prefix ?? 'mdl_'
                ];
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao carregar config do Moodle: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Obter senha do banco de produção (implementar conforme necessário)
     */
    private function get_production_db_password() {
        // Em produção, isso deveria vir de variáveis de ambiente ou arquivo seguro
        // Por ora, retornar null para forçar o carregamento do arquivo de config
        return null;
    }
    
    /**
     * Fallback para detecção por padrões conhecidos de IDs
     */
    private function get_category_by_known_patterns($category_id) {
        error_log("QL Moodle Debug: Verificando padrões conhecidos para categoria ID: {$category_id}");
        
        // Mapear IDs conhecidos baseados no diagnóstico e estrutura esperada
        // Estes IDs podem ser configurados ou aprendidos dinamicamente
        $known_categories = $this->get_known_category_mappings();
        
        if (isset($known_categories[$category_id])) {
            $category_info = $known_categories[$category_id];
            error_log("QL Moodle Debug: Categoria encontrada em padrões conhecidos: " . json_encode($category_info, JSON_UNESCAPED_UNICODE));
            return $category_info;
        }
        
        error_log("QL Moodle Debug: Nenhum padrão conhecido encontrado para categoria {$category_id}");
        return null;
    }
    
    /**
     * Obter mapeamentos conhecidos de categorias
     */
    private function get_known_category_mappings() {
        // Primeiro tentar obter de configurações salvas
        $saved_mappings = get_option('ql_moodle_category_mappings', []);
        
        // Mesclar com padrões baseados na estrutura observada do site
        $default_mappings = [
            // Baseado no diagnóstico: curso ID 2 tem categoryid 15, curso ID 3 tem categoryid 13
            // Assumir que estas podem ser subcategorias de tipos específicos
            15 => ['id' => 15, 'name' => 'Trilhas de Pesquisa', 'parent' => 0],
            13 => ['id' => 13, 'name' => 'Trilhas de Criação', 'parent' => 0],
        ];
        
        return array_merge($default_mappings, $saved_mappings);
    }
    
    /**
     * Obter caminho completo da categoria (incluindo pais)
     */
    private function get_category_path($category) {
        $path = [$category];
        
        // Se tem parent, buscar recursivamente
        if (isset($category['parent']) && $category['parent'] > 0) {
            try {
                $parent = $this->get_course_category($category['parent']);
                if ($parent) {
                    $parent_path = $this->get_category_path($parent);
                    $path = array_merge($parent_path, $path);
                }
            } catch (Exception $e) {
                error_log("QL Moodle: Erro ao buscar categoria pai: " . $e->getMessage());
            }
        }
        
        return $path;
    }
    
    /**
     * Criar projeto no Laboratório baseado no curso Moodle
     */
    private function create_project_from_course($course, $trilha_type, $is_site_course = false) {
        global $wpdb;
        
        // Nome do projeto - se for curso principal, usar nome especial
        $is_virtual = isset($course['_is_virtual_site_course']);
        $project_name = $is_site_course ? 'Projeto do Coletivo - ' . $course['fullname'] : $course['fullname'];
        $project_slug = QL_Project::get_instance()->generate_unique_slug($is_site_course ? 'projeto-coletivo' : $course['shortname']);
        
        // Adicionar indicação se é curso virtual (acesso limitado)
        if ($is_virtual && $is_site_course) {
            $project_name = 'Projeto do Coletivo - ' . $course['fullname'] . ' (Acesso Limitado)';
        }
        
        // Criar projeto QL independente (GC opcional)
        $project_data = [
            'name' => $project_name,
            'slug' => $project_slug,
            'description' => $course['summary'] ?? '',
            'status' => 'active',
            'visibility' => 'public', // Cursos Moodle são tipicamente públicos
            'owner_id' => 1, // Admin por padrão
            'gc_projeto_id' => null, // QL independente - GC pode vincular depois se necessário
            'moodle_course_id' => $course['id'],
            'start_date' => !empty($course['startdate']) ? date('Y-m-d', $course['startdate']) : null,
            'end_date' => !empty($course['enddate']) ? date('Y-m-d', $course['enddate']) : null,
            'priority' => $is_site_course ? 'high' : 'normal',
            'color' => $is_site_course ? '#27ae60' : $this->get_trilha_color($trilha_type),
            'featured_image_id' => $this->get_project_featured_image($course, $is_site_course),
            'settings' => json_encode([
                'trilha_type' => $trilha_type,
                'moodle_course_id' => $course['id'],
                'moodle_category_id' => (int) ($course['categoryid'] ?? 0),
                'auto_sync' => true,
                'is_collective_project' => $is_site_course,
                'is_virtual_course' => $is_virtual,
                'limited_access' => $is_virtual
            ]),
            'created_at' => current_time('mysql'),
            'created_at' => current_time('mysql')
        ];
        
        $result = $wpdb->insert($wpdb->prefix . 'ql_projects', $project_data);
        
        if ($result === false) {
            throw new Exception('Erro ao criar projeto QL: ' . $wpdb->last_error);
        }
        
        $project_id = $wpdb->insert_id;
        
        // Criar quadro padrão baseado no template do tipo de trilha
        $this->create_default_board_for_trilha($project_id, $trilha_type);
        
        // Sincronizar membros do curso Moodle para o projeto
        $this->sync_project_members_on_creation($project_id, $course['id']);
        
        // Disparar hook para notificar criação do projeto (para integração opcional com GC)
        if (function_exists('do_action')) {
            do_action('ql_project_created', $project_id, $project_data, $course, $trilha_type);
        }
        
        return $project_id;
    }
    
    
    /**
     * Atualizar projeto existente
     */
    private function update_project_from_course($course, $trilha_type, $project_id) {
        global $wpdb;
        
        // Verificar se o tipo de trilha mudou
        $current_project = $wpdb->get_row($wpdb->prepare(
            "SELECT settings, featured_image_id FROM {$wpdb->prefix}ql_projects WHERE id = %d",
            $project_id
        ));
        
        $current_settings = $current_project && $current_project->settings ? 
            json_decode($current_project->settings, true) : [];
        $current_trilha_type = $current_settings['trilha_type'] ?? 'aprendizagem';
        
        $update_data = [
            'name' => $course['fullname'],
            'description' => $course['summary'] ?? '',
            'start_date' => !empty($course['startdate']) ? date('Y-m-d', $course['startdate']) : null,
            'end_date' => !empty($course['enddate']) ? date('Y-m-d', $course['enddate']) : null,
            'color' => $this->get_trilha_color($trilha_type),
            'settings' => json_encode(array_merge($current_settings, [
                'trilha_type' => $trilha_type,
                'moodle_course_id' => $course['id'],
                'moodle_category_id' => (int) ($course['categoryid'] ?? 0),
                'auto_sync' => true
            ])),
            'updated_at' => current_time('mysql'),
            'featured_image_id' => $this->get_updated_project_image($course, (int) ($current_project->featured_image_id ?? 0))
        ];
        
        $result = $wpdb->update(
            $wpdb->prefix . 'ql_projects',
            $update_data,
            ['id' => $project_id],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d'],
            ['%d']
        );
        
        if ($result === false) {
            throw new Exception('Erro ao atualizar projeto: ' . $wpdb->last_error);
        }
        
        // Se o tipo de trilha mudou, atualizar os quadros
        if ($current_trilha_type !== $trilha_type) {
            error_log("QL Moodle: Tipo de trilha mudou de '{$current_trilha_type}' para '{$trilha_type}' no projeto {$project_id}");
            $this->update_boards_for_trilha_type_change($project_id, $trilha_type, $current_trilha_type);
        }
        
        // Verificação especial para quadros de criação com template antigo
        if ($trilha_type === 'criacao') {
            $this->check_and_update_creation_boards_with_old_template($project_id);
        }
        
        QL_Public::get_instance()->sync_public_post_on_update($project_id);
        
        return $project_id;
    }
    
    /**
     * Criar quadro padrão baseado no tipo de trilha
     */
    private function create_default_board_for_trilha($project_id, $trilha_type) {
        global $wpdb;
        
        $template = self::BOARD_TEMPLATES[$trilha_type] ?? self::BOARD_TEMPLATES['aprendizagem'];
        
        // Criar quadro
        $board_data = [
            'project_id' => $project_id,
            'name' => $template['name'],
            'description' => 'Quadro criado automaticamente pela sincronização com Moodle',
            'board_type' => 'kanban',
            'is_default' => true,
            'settings' => json_encode(['auto_created' => true, 'trilha_type' => $trilha_type]),
            'created_at' => current_time('mysql')
        ];
        
        $wpdb->insert($wpdb->prefix . 'ql_boards', $board_data);
        $board_id = $wpdb->insert_id;
        
        // Criar colunas
        foreach ($template['columns'] as $index => $column) {
            $column_data = [
                'board_id' => $board_id,
                'name' => $column['name'],
                'position' => $index,
                'color' => $column['color'],
                'created_at' => current_time('mysql')
            ];
            
            $wpdb->insert($wpdb->prefix . 'ql_columns', $column_data);
        }
        
        return $board_id;
    }
    
    /**
     * Atualizar quadros quando o tipo de trilha muda
     */
    private function update_boards_for_trilha_type_change($project_id, $new_trilha_type, $old_trilha_type) {
        global $wpdb;
        
        error_log("QL Moodle: Atualizando quadros do projeto {$project_id} para novo tipo de trilha: {$new_trilha_type}");
        
        // Buscar quadros auto-criados do projeto
        $auto_boards = $wpdb->get_results($wpdb->prepare(
            "SELECT id, settings FROM {$wpdb->prefix}ql_boards 
             WHERE project_id = %d AND settings LIKE %s",
            $project_id,
            '%auto_created%'
        ));
        
        foreach ($auto_boards as $board) {
            $settings = json_decode($board->settings, true) ?? [];
            
            // Só atualizar quadros que foram criados automaticamente
            if (isset($settings['auto_created']) && $settings['auto_created']) {
                $this->update_board_for_new_trilha_type($board->id, $new_trilha_type);
            }
        }
        
        // Se não há quadros auto-criados, criar um novo baseado no novo tipo
        if (empty($auto_boards)) {
            error_log("QL Moodle: Nenhum quadro auto-criado encontrado, criando novo quadro para tipo {$new_trilha_type}");
            $this->create_default_board_for_trilha($project_id, $new_trilha_type);
        }
    }
    
    /**
     * Atualizar um quadro específico para o novo tipo de trilha
     */
    private function update_board_for_new_trilha_type($board_id, $trilha_type) {
        global $wpdb;
        
        error_log("QL Moodle: Atualizando quadro {$board_id} para tipo de trilha: {$trilha_type}");
        
        $template = self::BOARD_TEMPLATES[$trilha_type] ?? self::BOARD_TEMPLATES['aprendizagem'];
        
        // Atualizar nome do quadro
        $wpdb->update(
            $wpdb->prefix . 'ql_boards',
            [
                'name' => $template['name'],
                'settings' => json_encode(['auto_created' => true, 'trilha_type' => $trilha_type]),
                'created_at' => current_time('mysql')
            ],
            ['id' => $board_id],
            ['%s', '%s', '%s'],
            ['%d']
        );
        
        // Buscar colunas existentes
        $existing_columns = $wpdb->get_results($wpdb->prepare(
            "SELECT id, name FROM {$wpdb->prefix}ql_columns WHERE board_id = %d ORDER BY position",
            $board_id
        ));
        
        // Verificar se há tarefas nas colunas
        $has_tasks = false;
        foreach ($existing_columns as $col) {
            $task_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}ql_tasks WHERE column_id = %d",
                $col->id
            ));
            if ($task_count > 0) {
                $has_tasks = true;
                break;
            }
        }
        
        if (!$has_tasks) {
            // Se não há tarefas, recriar colunas do zero
            error_log("QL Moodle: Quadro {$board_id} sem tarefas, recriando colunas");
            
            // Deletar colunas existentes
            $wpdb->delete($wpdb->prefix . 'ql_columns', ['board_id' => $board_id]);
            
            // Criar novas colunas
            foreach ($template['columns'] as $index => $column) {
                $column_data = [
                    'board_id' => $board_id,
                    'name' => $column['name'],
                    'position' => $index,
                    'color' => $column['color'],
                    'created_at' => current_time('mysql')
                ];
                
                $wpdb->insert($wpdb->prefix . 'ql_columns', $column_data);
            }
        } else {
            // Se há tarefas, apenas renomear colunas que fazem sentido
            error_log("QL Moodle: Quadro {$board_id} com tarefas existentes, preservando estrutura");
            
            // Mapear colunas similares entre tipos
            $this->map_existing_columns_to_new_type($board_id, $existing_columns, $template['columns']);
        }
    }
    
    /**
     * Mapear colunas existentes para o novo tipo sem perder tarefas
     */
    private function map_existing_columns_to_new_type($board_id, $existing_columns, $new_columns) {
        global $wpdb;
        
        // Mapeamentos de colunas similares entre tipos
        $column_mappings = [
            'planejamento' => ['questão de pesquisa', 'ideação'],
            'estudando' => ['coleta de dados', 'prototipagem'],
            'praticando' => ['análise', 'desenvolvimento'],
            'revisão' => ['validação', 'teste'],
            'concluído' => ['publicação', 'finalização']
        ];
        
        foreach ($existing_columns as $index => $existing_col) {
            if (isset($new_columns[$index])) {
                $new_col = $new_columns[$index];
                
                // Atualizar nome e cor da coluna
                $wpdb->update(
                    $wpdb->prefix . 'ql_columns',
                    [
                        'name' => $new_col['name'],
                        'color' => $new_col['color']
                    ],
                    ['id' => $existing_col->id],
                    ['%s', '%s'],
                    ['%d']
                );
                
                error_log("QL Moodle: Coluna '{$existing_col->name}' renomeada para '{$new_col['name']}'");
            }
        }
        
        // Se há mais colunas no novo template, criar as faltantes
        if (count($new_columns) > count($existing_columns)) {
            for ($i = count($existing_columns); $i < count($new_columns); $i++) {
                $column = $new_columns[$i];
                $column_data = [
                    'board_id' => $board_id,
                    'name' => $column['name'],
                    'position' => $i,
                    'color' => $column['color'],
                    'created_at' => current_time('mysql')
                ];
                
                $wpdb->insert($wpdb->prefix . 'ql_columns', $column_data);
                error_log("QL Moodle: Nova coluna '{$column['name']}' adicionada");
            }
        }
    }
    
    /**
     * Criar mapeamento curso -> projeto
     */
    private function create_course_mapping($course_id, $course, $project_id, $trilha_type, $is_collective = false) {
        global $wpdb;
        
        $this->ensure_mappings_table();
        
        // Verificar se é trilha coletiva configurada
        $trilha_coletivo_id = get_option('quilombo_laboratorio_trilha_coletivo', 1);
        $is_collective_final = $is_collective || ($course_id == 1) || ($course_id == $trilha_coletivo_id);
        
        $mapping_data = [
            'moodle_course_id' => $course_id,
            'course_name' => $course['fullname'],
            'course_shortname' => $course['shortname'],
            'ql_project_id' => $project_id,
            'trilha_type' => $trilha_type,
            'is_collective' => $is_collective_final ? 1 : 0,
            'last_sync' => current_time('mysql')
        ];
        
        $result = $wpdb->insert($wpdb->prefix . 'ql_moodle_mappings', $mapping_data);
        
        if ($result === false) {
            error_log("QL Moodle: Erro ao criar mapeamento: " . $wpdb->last_error);
        } else {
            error_log("QL Moodle: Mapeamento criado - Curso {$course_id} → Projeto {$project_id} (Coletivo: " . ($is_collective_final ? 'Sim' : 'Não') . ")");
        }
    }
    
    /**
     * Atualizar mapeamento existente
     */
    private function update_course_mapping($course_id, $course, $project_id, $trilha_type) {
        global $wpdb;
        
        // Verificar se é trilha coletiva configurada
        $trilha_coletivo_id = get_option('quilombo_laboratorio_trilha_coletivo', 1);
        $is_collective = ($course_id == 1) || ($course_id == $trilha_coletivo_id);
        
        $result = $wpdb->update(
            $wpdb->prefix . 'ql_moodle_mappings',
            [
                'course_name' => $course['fullname'],
                'course_shortname' => $course['shortname'],
                'trilha_type' => $trilha_type,
                'is_collective' => $is_collective ? 1 : 0,
                'last_sync' => current_time('mysql')
            ],
            ['moodle_course_id' => $course_id],
            ['%s', '%s', '%s', '%d', '%s'],
            ['%d']
        );
        
        if ($result === false) {
            error_log("QL Moodle: Erro ao atualizar mapeamento: " . $wpdb->last_error);
        } else {
            error_log("QL Moodle: Mapeamento atualizado - Curso {$course_id} (Coletivo: " . ($is_collective ? 'Sim' : 'Não') . ")");
        }
    }
    
    /**
     * Obter mapeamento existente
     */
    private function get_course_mapping($course_id) {
        global $wpdb;
        
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_moodle_mappings WHERE moodle_course_id = %d",
            $course_id
        ));
    }
    
    /**
     * Garantir que tabela de mapeamentos existe
     */
    private function ensure_mappings_table() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_moodle_mappings';
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            moodle_course_id bigint(20) NOT NULL,
            course_name varchar(255) NOT NULL,
            course_shortname varchar(100) NOT NULL,
            ql_project_id bigint(20) NOT NULL,
            trilha_type varchar(50) DEFAULT 'aprendizagem',
            is_collective tinyint(1) DEFAULT 0,
            last_sync datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY moodle_course_id (moodle_course_id),
            KEY ql_project_id (ql_project_id),
            KEY trilha_type (trilha_type),
            KEY is_collective (is_collective)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
        
        // Verificar se a coluna is_collective existe, caso contrário adicionar
        $this->ensure_is_collective_column();
    }
    
    /**
     * Garantir que a coluna is_collective existe na tabela de mapeamentos
     */
    private function ensure_is_collective_column() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_moodle_mappings';
        
        // Verificar se a coluna exists
        $column_exists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS 
             WHERE TABLE_SCHEMA = %s 
             AND TABLE_NAME = %s 
             AND COLUMN_NAME = 'is_collective'",
            DB_NAME,
            $table_name
        ));
        
        // Se a coluna não existe, adicionar
        if (!$column_exists) {
            $wpdb->query("ALTER TABLE $table_name ADD COLUMN is_collective tinyint(1) DEFAULT 0");
            $wpdb->query("ALTER TABLE $table_name ADD KEY is_collective (is_collective)");
            error_log("QL Moodle Integration: Coluna is_collective adicionada à tabela de mapeamentos");
        }
    }
    
    /**
     * Verificar se um curso é coletivo
     */
    private function is_collective_course($course_id) {
        global $wpdb;
        
        $trilha_coletivo_id = get_option('quilombo_laboratorio_trilha_coletivo', 1);
        if ($course_id == $trilha_coletivo_id || $course_id == 1) {
            return true;
        }
        
        // Verificar no mapeamento
        $is_collective = $wpdb->get_var($wpdb->prepare(
            "SELECT is_collective FROM {$wpdb->prefix}ql_moodle_mappings WHERE moodle_course_id = %d",
            $course_id
        ));
        
        return $is_collective == 1;
    }
    
    /**
     * Sincronizar todos os usuários SAML2 para o projeto coletivo
     */
    private function sync_all_saml_users_to_collective_project($project_id) {
        $all_users = get_users(['number' => -1]);
        $synced_count = 0;
        $errors = [];
        
        foreach ($all_users as $user) {
            try {
                // Determinar role baseado no papel do WordPress
                $ql_role = QL_Project_Roles::get_member_role($user->ID, $project_id);
                
                // Adicionar membro ao projeto
                $result = $this->add_project_member($project_id, $user->ID, $ql_role);
                
                if ($result !== false) {
                    $synced_count++;
                }
            } catch (Exception $e) {
                $error_msg = "Erro ao sincronizar usuário WordPress {$user->user_email}: " . $e->getMessage();
                $errors[] = $error_msg;
                error_log("QL Moodle: " . $error_msg);
            }
        }
        
        return [
            'synced_count' => $synced_count,
            'total_participants' => count($all_users),
            'errors' => $errors
        ];
    }
    
    
    /**
     * Buscar os inscritos ativos de um curso, com seus papéis.
     * Lança exceção em caso de falha: quem chama não pode confundir erro com curso vazio.
     */
    public function get_course_participants($course_id) {
        $response = $this->call_moodle_api('core_enrol_get_enrolled_users', [
            'courseid' => (int) $course_id,
            'options[0][name]' => 'onlyactive',
            'options[0][value]' => 1,
            'options[1][name]' => 'userfields',
            'options[1][value]' => 'id,username,firstname,lastname,email,roles'
        ]);
        
        if (!is_array($response)) {
            throw new Exception('Resposta inválida ao buscar inscritos do curso ' . $course_id);
        }
        
        $participants = [];
        foreach ($response as $user) {
            // Conta de visitante do Moodle, presente na página inicial
            if (($user['username'] ?? '') === 'guest') {
                continue;
            }
            
            $participants[] = [
                'moodle_user_id' => (int) $user['id'],
                'username' => $user['username'] ?? '',
                'firstname' => $user['firstname'] ?? '',
                'lastname' => $user['lastname'] ?? '',
                'email' => $user['email'] ?? '',
                'roles' => array_map(fn($role) => QL_Moodle_Roles::canonical_role([
                    'roleid' => (int) $role['roleid'],
                    'shortname' => $role['shortname'] ?? '',
                    'name' => $role['name'] ?? ''
                ]), $user['roles'] ?? [])
            ];
        }
        
        return $participants;
    }
    
    /**
     * Buscar pessoas do Moodle pelo e-mail. Lança exceção em caso de falha.
     */
    public function get_users_by_email($email) {
        return $this->get_users_by_field('email', $email);
    }
    
    private function get_users_by_field($field, $value) {
        $users = $this->call_moodle_api('core_user_get_users_by_field', [
            'field' => $field,
            'values[0]' => $value
        ]);
        
        if (!is_array($users)) {
            throw new Exception('Resposta inválida ao buscar usuário no Moodle');
        }
        
        return $users;
    }
    
    /**
     * Buscar uma pessoa do Moodle pelo ID; null se não existir. Lança exceção em caso de falha.
     */
    public function get_user_by_moodle_id($moodle_user_id) {
        return $this->get_users_by_field('id', (int) $moodle_user_id)[0] ?? null;
    }
    
    public function is_moodle_username_taken($username) {
        return (bool) $this->get_users_by_field('username', $username);
    }
    
    /**
     * Funções liberadas no serviço do Moodle. Lança exceção em caso de falha.
     */
    public function get_available_functions() {
        $info = $this->call_moodle_api('core_webservice_get_site_info');
        return array_column($info['functions'] ?? [], 'name');
    }
    
    /**
     * Escrever no Moodle. Usar somente por QL_Moodle_Push, que respeita a configuração de envio.
     */
    public function write_to_moodle($function, $params) {
        return $this->call_moodle_api($function, $params);
    }
    
    /**
     * Buscar todas as pessoas do Moodle. Lança exceção em caso de falha.
     */
    public function get_all_users() {
        $response = $this->call_moodle_api('core_user_get_users', [
            'criteria[0][key]' => 'email',
            'criteria[0][value]' => '%'
        ]);
        
        if (!isset($response['users']) || !is_array($response['users'])) {
            throw new Exception('Resposta inválida ao buscar usuários no Moodle');
        }
        
        return $response['users'];
    }
    
    /**
     * Sincronizar, nos dois sentidos, membros e papéis de um projeto com os inscritos na trilha do Moodle.
     *
     * moodle_role guarda o último papel sincronizado: comparado com os dois lados, mostra qual deles mudou.
     * Se os dois mudaram, vale o Moodle.
     */
    public function sync_project_members($project_id, $course_id) {
        $push = QL_Moodle_Push::get_instance();
        $participants = $this->get_course_participants($course_id);
        $is_collective = $this->is_collective_course($course_id);
        
        if (empty($participants) && $is_collective) {
            return $this->sync_all_saml_users_to_collective_project($project_id);
        }
        
        $result = [
            'synced_count' => 0,
            'removed_count' => 0,
            'total_participants' => count($participants),
            'without_account' => 0,
            'errors' => []
        ];
        
        $enrolled = [];
        $complete = !empty($participants);
        $enrolled_moodle_ids = array_column($participants, 'moodle_user_id');
        $can_enrol = $course_id > 1; // na trilha do site, toda pessoa cadastrada participa sem inscrição
        
        $push->learn_role_ids($participants);
        if ($can_enrol) {
            $participants = $push->process_enrolment_suspensions($participants, $course_id);
        }
        
        foreach ($participants as $participant) {
            $user_id = $this->find_wp_user_by_moodle($participant['moodle_user_id'], $participant['email']);
            
            if (!$user_id) {
                // Entra no projeto quando tiver conta ativa no WordPress
                $result['without_account']++;
                // Sem e-mail não dá para saber quem é: não concluir que alguém saiu
                $complete = $complete && $participant['email'] !== '';
                continue;
            }
            $enrolled[$user_id] = $participant;
        }
        
        if ($complete) {
            $result['removed_count'] = $this->remove_unenrolled_members($project_id, array_keys($enrolled));
        }
        if ($can_enrol) {
            $enrolled += $this->enrol_new_members($project_id, $course_id, $enrolled_moodle_ids);
        }
        QL_Assemblies::get_instance()->sync_members($project_id, array_keys($enrolled), $complete);
        
        // Papel global e papel na trilha do site são atribuições diferentes no Moodle, e aqui também
        if ($is_collective) {
            $this->copy_global_roles($enrolled);
        }
        $result['roles'] = $this->sync_participant_roles($course_id, $project_id, $enrolled, $complete);
        
        // A permissão no projeto vem dos papéis organizativos
        foreach (array_keys($enrolled) as $user_id) {
            if ($this->sync_project_member($project_id, $user_id, QL_Project_Roles::get_member_role($user_id, $project_id)) === false) {
                $result['errors'][] = "Não foi possível salvar o membro {$user_id} no projeto {$project_id}";
            } else {
                $result['synced_count']++;
            }
        }
        
        return $result;
    }
    
    /**
     * As atribuições globais do Moodle determinam os papéis globais do WordPress, que valem também no
     * Projeto do Coletivo. Sem resposta do Moodle, nada muda.
     */
    private function copy_global_roles($people) {
        $push = QL_Moodle_Push::get_instance();
        try {
            $rows = $this->call_moodle_api('local_quilombolab_get_global_roles');
            if (!is_array($rows)) {
                throw new Exception('Resposta inválida do Moodle');
            }
        } catch (Exception $e) {
            $push->add_note(__('Os papéis globais não foram lidos: conclua a instalação no Moodle', 'quilombo-lab'));
            return;
        }
        
        $push->learn_role_ids([['roles' => $rows]]);
        $user_ids = [];
        foreach ($people as $user_id => $person) {
            $user_ids[(int) $person['moodle_user_id']] = (int) $user_id;
        }
        
        $roles = [];
        foreach ($rows as $row) {
            $user_id = $user_ids[(int) $row['userid']] ?? 0;
            $role_key = $this->get_ql_role_from_moodle_shortname($row['shortname']);
            if ($user_id && $role_key && $role_key !== 'participante') {
                $roles[$user_id][$role_key] = [
                    'moodle_role_id' => (int) $row['roleid'],
                    'moodle_role_name' => $row['shortname'],
                    'moodle_user_id' => (int) $row['userid']
                ];
            }
        }
        
        QL_Organizational_Roles::get_instance()->copy_global_roles($roles);
        QL_Moodle_Roles::get_instance()->sync_all();
    }
    
    /**
     * Retirar do projeto quem estava na trilha e não está mais inscrito.
     * Ficam o dono do projeto e quem ainda não foi inscrito.
     */
    private function remove_unenrolled_members($project_id, $enrolled_ids) {
        global $wpdb;
        
        $members = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.id, pm.user_id
             FROM {$wpdb->prefix}ql_project_members pm
             JOIN {$wpdb->prefix}ql_projects p ON p.id = pm.project_id
             WHERE pm.project_id = %d AND pm.moodle_role IS NOT NULL AND pm.user_id <> COALESCE(p.owner_id, 0)",
            $project_id
        ));
        
        $removed = 0;
        foreach ($members as $member) {
            if (!in_array((int) $member->user_id, $enrolled_ids, true)) {
                $removed += (int) $wpdb->delete($wpdb->prefix . 'ql_project_members', ['id' => $member->id], ['%d']);
            }
        }
        
        return $removed;
    }
    
    /**
     * Inscrever na trilha quem foi adicionado ao projeto no WordPress.
     * Devolve os novos inscritos, por ID de usuário, para receberem os demais papéis.
     */
    private function enrol_new_members($project_id, $course_id, $enrolled_moodle_ids) {
        global $wpdb;
        
        $push = QL_Moodle_Push::get_instance();
        $new = [];
        $members = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.id, pm.user_id, pm.role
             FROM {$wpdb->prefix}ql_project_members pm
             JOIN {$wpdb->prefix}ql_projects p ON p.id = pm.project_id
             WHERE pm.project_id = %d AND pm.moodle_role IS NULL AND pm.user_id <> COALESCE(p.owner_id, 0)",
            $project_id
        ));
        
        foreach ($members as $member) {
            $user = get_userdata($member->user_id);
            if (!$user || in_array($member->role, ['observer', 'viewer'], true) || QL_User_Sync::is_inactive($user->ID)) {
                continue;
            }
            
            $moodle_user_id = $push->get_moodle_user_id($user->ID);
            if (!$moodle_user_id) {
                $push->add_note(sprintf(__('%s está em um projeto, mas não tem vínculo com o Moodle', 'quilombo-lab'), $user->display_name));
                continue;
            }
            
            if (!in_array($moodle_user_id, $enrolled_moodle_ids, true) && $push->enrol($user, $moodle_user_id, $course_id)) {
                $new[$user->ID] = [
                    'moodle_user_id' => $moodle_user_id,
                    'email' => $user->user_email,
                    'roles' => [['roleid' => $push->get_role_id('student'), 'shortname' => 'student', 'name' => '']]
                ];
            }
        }
        
        return $new;
    }
    
    /**
     * Encontrar usuário WordPress por ID Moodle ou email
     */
    private function find_wp_user_by_moodle($moodle_user_id, $email) {
        global $wpdb;
        
        // Primeiro tentar pelo mapeamento existente
        $wp_user_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT wp_user_id FROM {$wpdb->prefix}ql_user_mappings WHERE moodle_user_id = %d",
            $moodle_user_id
        ));
        
        if ($wp_user_id && get_userdata($wp_user_id)) {
            return QL_User_Sync::is_inactive($wp_user_id) ? false : $wp_user_id;
        }
        
        $user = $email !== '' ? get_user_by('email', $email) : false;
        $status = 'saml_auto_mapped';
        
        if (!$user) {
            $users = get_users(['meta_key' => 'moodle_user_id', 'meta_value' => $moodle_user_id, 'number' => 1]);
            $user = $users[0] ?? null;
            $status = 'meta_discovered';
        }
        
        if (!$user || QL_User_Sync::is_inactive($user->ID)) {
            return false;
        }
        
        QL_User_Sync::get_instance()->link_user($user, $moodle_user_id, $status);
        
        return (int) $user->ID;
    }
    
    
    
    /**
     * Incluir no projeto quem está na trilha
     */
    private function add_project_member($project_id, $user_id, $role) {
        return $this->sync_project_member($project_id, $user_id, $role);
    }
    
    /**
     * Guardar a permissão da pessoa no projeto.
     * moodle_role é a última permissão sincronizada: se for diferente de role, alguém a alterou à mão.
     */
    private function sync_project_member($project_id, $user_id, $role) {
        global $wpdb;
        
        $table = $wpdb->prefix . 'ql_project_members';
        $member = $wpdb->get_row($wpdb->prepare(
            "SELECT id, role, moodle_role FROM {$table} WHERE project_id = %d AND user_id = %d",
            $project_id, $user_id
        ));
        
        if (!$member) {
            return $wpdb->insert($table, [
                'project_id' => $project_id,
                'user_id' => $user_id,
                'role' => $role,
                'moodle_role' => $role,
                'joined_at' => current_time('mysql')
            ]);
        }
        
        $by_hand = $member->moodle_role === null
            ? in_array($member->role, ['observer', 'viewer'], true)
            : $member->role !== $member->moodle_role && $member->moodle_role === $role;
        
        return $wpdb->update($table, $by_hand ? ['moodle_role' => $role] : ['role' => $role, 'moodle_role' => $role], ['id' => $member->id]);
    }
    
    /**
     * Sincronizar membros na criação do projeto (com delay para permitir indexação)
     */
    private function sync_project_members_on_creation($project_id, $course_id) {
        // Executar sincronização com delay para permitir que o projeto seja completamente criado
        wp_schedule_single_event(time() + 30, 'ql_sync_project_members_delayed', [$project_id, $course_id]);
        
        // Também tentar sincronização imediata (pode falhar se API não estiver pronta)
        try {
            $result = $this->sync_project_members($project_id, $course_id);
            if ($result && $result['synced_count'] > 0) {
                error_log("QL Moodle: Sincronização imediata bem-sucedida - {$result['synced_count']} membros adicionados ao projeto {$project_id}");
            }
        } catch (Exception $e) {
            error_log("QL Moodle: Sincronização imediata falhou - será reprocessada: " . $e->getMessage());
        }
    }
    
    /**
     * AJAX: Sincronizar membros de todos os projetos Moodle
     */
    public function ajax_sync_all_project_members() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce') || !current_user_can('manage_options')) {
            wp_send_json_error('Permissão negada');
        }
        
        try {
            $result = $this->sync_all_project_members();
            
            if ($result['success']) {
                wp_send_json_success([
                    'message' => sprintf(
                        'Projetos: %d. Inscritos: %d. Retirados: %d. Sem conta no WordPress: %d. Papéis importados: %d. Papéis à espera de aprovação: %d. Erros: %d.',
                        $result['projects_processed'],
                        $result['total_members_synced'],
                        $result['total_removed'],
                        $result['without_account'],
                        $result['roles_imported'],
                        $result['roles_pending'],
                        count($result['errors'])
                    )
                ]);
            } else {
                wp_send_json_error($result['message']);
            }
            
        } catch (Exception $e) {
            wp_send_json_error('Erro na sincronização de membros: ' . $e->getMessage());
        }
    }
    
    /**
     * Sincronizar membros de todos os projetos Moodle existentes (botão do painel)
     */
    public function sync_all_project_members() {
        $result = $this->sync_enrolments();
        
        // Após a sincronização, atualizar quadros de criação existentes
        if ($result['success']) {
            $this->update_existing_creation_boards();
        }
        
        return $result;
    }
    
    /**
     * Sincronizar as inscrições e os papéis das trilhas com os projetos
     * @param int[] $course_ids vazio para todas. As rotinas agendadas passam ''
     * @param int $wait segundos a esperar por outra sincronização em andamento
     */
    public function sync_enrolments($course_ids = [], $wait = 0) {
        global $wpdb;
        
        // Duas sincronizações ao mesmo tempo poderiam repetir envios
        if (!$wpdb->get_var($wpdb->prepare("SELECT GET_LOCK('ql_moodle_enrolments', %d)", $wait))) {
            return ['success' => false, 'busy' => true, 'message' => 'Já há uma sincronização em andamento'];
        }
        
        $course_ids = array_filter(array_map('intval', (array) $course_ids));
        $push = QL_Moodle_Push::get_instance();
        $push->start_report();
        
        try {
            return $this->sync_enrolments_unlocked($course_ids);
        } finally {
            // O relatório é o de todas as trilhas
            if (!$course_ids) {
                $push->save_report('enrolments');
            }
            $wpdb->query("SELECT RELEASE_LOCK('ql_moodle_enrolments')");
        }
    }
    
    private function sync_enrolments_unlocked($course_ids) {
        global $wpdb;
        
        // Buscar todos os projetos que têm curso Moodle associado
        $moodle_projects = $wpdb->get_results("
            SELECT p.id as project_id, p.name as project_name, p.moodle_course_id 
            FROM {$wpdb->prefix}ql_projects p 
            WHERE p.moodle_course_id IS NOT NULL AND p.moodle_course_id > 0 AND " . QL_Deleted_Courses::sql_exists('p.') . "
            " . ($course_ids ? 'AND p.moodle_course_id IN (' . implode(',', $course_ids) . ')' : '') . "
            ORDER BY p.id
        ");
        
        if (empty($moodle_projects)) {
            return [
                'success' => false,
                'message' => 'Nenhum projeto Moodle encontrado para sincronizar'
            ];
        }
        
        $stats = [
            'success' => true,
            'projects_processed' => 0,
            'total_members_synced' => 0,
            'total_removed' => 0,
            'without_account' => 0,
            'roles_imported' => 0,
            'roles_pending' => 0,
            'errors' => []
        ];
        
        foreach ($moodle_projects as $project) {
            try {
                $result = $this->sync_project_members($project->project_id, $project->moodle_course_id);
                
                $stats['projects_processed']++;
                $stats['total_members_synced'] += $result['synced_count'];
                $stats['total_removed'] += $result['removed_count'] ?? 0;
                $stats['without_account'] += $result['without_account'] ?? 0;
                $stats['roles_imported'] += $result['roles']['imported'] ?? 0;
                $stats['roles_pending'] += $result['roles']['pending'] ?? 0;
                $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            } catch (Exception $e) {
                $stats['errors'][] = "Erro no projeto {$project->project_name}: " . $e->getMessage();
            }
        }
        
        $this->sync_creators();
        
        // Cada projeto com trilha tem uma categoria de posts, em que os inscritos são autores
        QL_Project_Authors::get_instance()->ensure_categories();
        
        // A rotina roda a cada 15 minutos: registrar os problemas só quando mudarem
        if (!$course_ids && $stats['errors'] !== get_option('ql_moodle_enrolment_errors', [])) {
            update_option('ql_moodle_enrolment_errors', $stats['errors'], false);
            foreach ($stats['errors'] as $error) {
                error_log('QL Moodle: ' . $error);
            }
        }
        
        return $stats;
    }
    
    /**
     * Guardar quem criou cada trilha: responde inicialmente pelo projeto. Pergunta só pelas que faltam, e tenta de novo
     * na próxima vez se a pessoa ainda não tem conta aqui. Na trilha do coletivo, quem responde é a administração.
     */
    private function sync_creators() {
        global $wpdb;
        $projects = $wpdb->get_results(
            "SELECT moodle_course_id, id FROM {$wpdb->prefix}ql_projects
             WHERE moodle_course_id > 1 AND is_coletivo = 0 AND creator_id IS NULL AND " . QL_Deleted_Courses::sql_exists(), OBJECT_K
        );
        if (!$projects) {
            return;
        }
        $params = [];
        foreach (array_keys($projects) as $index => $course_id) {
            $params["courseids[{$index}]"] = (int) $course_id;
        }
        try {
            $rows = $this->call_moodle_api('local_quilombolab_get_course_creators', $params);
        } catch (Exception $e) {
            return; // Complemento antigo no Moodle: até lá, responde a administração
        }
        foreach (is_array($rows) ? $rows : [] as $row) {
            $user_id = isset($row['courseid'], $row['userid'], $projects[$row['courseid']]) ? $wpdb->get_var($wpdb->prepare(
                "SELECT wp_user_id FROM {$wpdb->prefix}ql_user_mappings WHERE moodle_user_id = %d", $row['userid']
            )) : 0;
            if ($user_id) {
                $wpdb->update($wpdb->prefix . 'ql_projects', ['creator_id' => (int) $user_id], ['id' => $projects[$row['courseid']]->id]);
            }
        }
    }
    
    /**
     * Atividades acompanhadas de uma trilha, com quem concluiu cada uma. Lança exceção se não puderem ser lidas.
     * @return array|null null se o Moodle não respondeu sobre esta trilha
     */
    public function get_course_activities($course_id) {
        foreach ((array) $this->call_moodle_api('local_quilombolab_get_activities', ['courseids[0]' => (int) $course_id]) as $course) {
            if ((int) ($course['courseid'] ?? 0) === (int) $course_id && isset($course['activities'])) {
                return $course['activities'];
            }
        }
        return null;
    }
    
    /**
     * Das trilhas informadas, as que não existem mais no Moodle
     * @return bool[] trilha => a exclusão está no registro do Moodle
     */
    public function get_deleted_courses($course_ids) {
        $params = [];
        foreach (array_values($course_ids) as $index => $course_id) {
            $params["courseids[{$index}]"] = (int) $course_id;
        }
        $rows = $this->call_moodle_api('local_quilombolab_get_deleted_courses', $params);
        $deleted = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (isset($row['courseid'], $row['logged'])) {
                $deleted[(int) $row['courseid']] = (bool) $row['logged'];
            }
        }
        return $deleted;
    }
    
    /**
     * Atualizar quadros de projetos de criação existentes para usar as novas etapas
     */
    private function update_existing_creation_boards() {
        global $wpdb;
        
        error_log("QL Moodle: [FORCE UPDATE] Iniciando verificação de quadros de criação");
        
        // Buscar quadros que precisam ser atualizados - busca mais ampla
        $creation_boards = $wpdb->get_results("
            SELECT DISTINCT b.id as board_id, b.name as board_name, p.name as project_name, b.settings
            FROM {$wpdb->prefix}ql_boards b
            JOIN {$wpdb->prefix}ql_projects p ON b.project_id = p.id
            WHERE (b.settings LIKE '%trilha_criacao%' OR 
                   b.name LIKE '%Processo Criativo%' OR
                   b.name LIKE '%criação%' OR 
                   b.name LIKE '%criativo%' OR
                   b.name LIKE '%creation%')
        ");
        
        error_log("QL Moodle: [FORCE UPDATE] Query executada, encontrados " . count($creation_boards) . " quadros");
        
        if (empty($creation_boards)) {
            error_log("QL Moodle: [FORCE UPDATE] Nenhum quadro de criação encontrado");
            
            // Debug: mostrar todos os quadros para investigação
            $all_boards = $wpdb->get_results("SELECT id, name, settings FROM {$wpdb->prefix}ql_boards LIMIT 10");
            foreach ($all_boards as $board) {
                error_log("QL Moodle: [DEBUG] Quadro encontrado: {$board->name} (settings: {$board->settings})");
            }
            return;
        }
        
        $updated_count = 0;
        $skipped_count = 0;
        
        foreach ($creation_boards as $board) {
            error_log("QL Moodle: [FORCE UPDATE] Verificando quadro: {$board->board_name} (ID: {$board->board_id})");
            
            // Verificar colunas atuais com mais detalhes
            $current_columns = $wpdb->get_results($wpdb->prepare(
                "SELECT name, position FROM {$wpdb->prefix}ql_columns WHERE board_id = %d ORDER BY position",
                $board->board_id
            ));
            
            $column_names = array_map(function($col) { return $col->name; }, $current_columns);
            error_log("QL Moodle: [FORCE UPDATE] Colunas atuais: " . implode(', ', $column_names));
            
            $first_three_columns = array_slice($column_names, 0, 3);
            
            // Verificar se já está correto
            if (count($first_three_columns) >= 3 && 
                $first_three_columns[0] === 'Problema' && 
                $first_three_columns[1] === 'Ideação' && 
                $first_three_columns[2] === 'Planejamento') {
                error_log("QL Moodle: [FORCE UPDATE] Quadro {$board->board_name} já está correto, pulando");
                $skipped_count++;
                continue;
            }
            
            error_log("QL Moodle: [FORCE UPDATE] Quadro {$board->board_name} precisa ser atualizado");
            error_log("QL Moodle: [FORCE UPDATE] Colunas atuais: " . implode(' > ', $first_three_columns));
            error_log("QL Moodle: [FORCE UPDATE] Esperadas: Problema > Ideação > Planejamento");
            
            try {
                // Forçar atualização para tipo de trilha de criação
                error_log("QL Moodle: [FORCE UPDATE] Chamando update_board_for_new_trilha_type para board {$board->board_id}");
                $this->update_board_for_new_trilha_type($board->board_id, 'criacao');
                
                // Atualizar settings do quadro
                $settings_result = $wpdb->update(
                    $wpdb->prefix . 'ql_boards',
                    ['settings' => json_encode(['auto_created' => true, 'trilha_type' => 'criacao'])],
                    ['id' => $board->board_id]
                );
                
                error_log("QL Moodle: [FORCE UPDATE] Settings atualizados (linhas afetadas: $settings_result)");
                
                // Verificar se funcionou
                $new_columns = $wpdb->get_results($wpdb->prepare(
                    "SELECT name FROM {$wpdb->prefix}ql_columns WHERE board_id = %d ORDER BY position LIMIT 3",
                    $board->board_id
                ));
                
                $new_column_names = array_map(function($col) { return $col->name; }, $new_columns);
                error_log("QL Moodle: [FORCE UPDATE] Colunas após atualização: " . implode(', ', $new_column_names));
                
                $updated_count++;
                error_log("QL Moodle: [FORCE UPDATE] Quadro {$board->board_name} atualizado com sucesso");
                
            } catch (Exception $e) {
                error_log("QL Moodle: [FORCE UPDATE] Erro ao atualizar quadro {$board->board_name}: " . $e->getMessage());
            }
        }
        
        error_log("QL Moodle: [FORCE UPDATE] Atualização concluída - $updated_count atualizados, $skipped_count pulados");
    }
    
    /**
     * Verificar e atualizar quadros de criação que ainda usam template antigo
     */
    private function check_and_update_creation_boards_with_old_template($project_id) {
        global $wpdb;
        
        error_log("QL Moodle: Verificando quadros de criação no projeto $project_id para template antigo");
        
        // Buscar quadros de criação neste projeto
        $boards = $wpdb->get_results($wpdb->prepare(
            "SELECT id, name FROM {$wpdb->prefix}ql_boards WHERE project_id = %d",
            $project_id
        ));
        
        foreach ($boards as $board) {
            // Verificar se o quadro tem as primeiras colunas do template antigo
            $columns = $wpdb->get_results($wpdb->prepare(
                "SELECT name FROM {$wpdb->prefix}ql_columns WHERE board_id = %d ORDER BY position LIMIT 3",
                $board->id
            ));
            
            if (count($columns) >= 2) {
                $first_two = array_map(function($col) { return $col->name; }, array_slice($columns, 0, 2));
                
                // Se tem "Ideação" e "Prototipagem" nas primeiras posições, é template antigo
                if (in_array('Ideação', $first_two) && in_array('Prototipagem', $first_two)) {
                    error_log("QL Moodle: Quadro {$board->name} (ID: {$board->id}) tem template antigo, atualizando");
                    
                    // Forçar atualização para o novo template
                    $this->update_board_for_new_trilha_type($board->id, 'criacao');
                    
                    error_log("QL Moodle: Quadro {$board->name} atualizado para novo template de criação");
                }
            }
        }
    }
    
    /**
     * Handler para sincronização de membros com delay
     */
    public function sync_project_members_delayed_handler($project_id, $course_id) {
        try {
            $result = $this->sync_project_members($project_id, $course_id);
            if ($result) {
                error_log("QL Moodle: Sincronização delayed concluída - Projeto {$project_id}: {$result['synced_count']} membros de {$result['total_participants']} participantes");
            }
        } catch (Exception $e) {
            error_log("QL Moodle: Erro na sincronização delayed do projeto {$project_id}: " . $e->getMessage());
        }
    }

    /**
     * Pasta de documentos de cada trilha e os arquivos dela
     * @param bool $create criar as pastas que faltam
     * @return array courseid, status (ok, missing ou error), error, url, shared e files de cada trilha
     */
    public function get_documents($course_ids, $create) {
        return (array) $this->call_moodle_api('local_quilombolab_get_documents', ['courseids' => array_values($course_ids), 'create' => (int) $create]);
    }

    /**
     * Entregar avisos como notificações do Moodle
     * @param array $messages id, userid (do Moodle), type, subject, text e url
     * @return array id e status de cada um
     */
    public function send_notifications($messages) {
        return $this->call_moodle_api('local_quilombolab_send_notifications', ['messages' => $messages]);
    }

    /**
     * Chamar API do Moodle
     */
    private function call_moodle_api($function, $params = []) {
        if (empty($this->moodle_url) || empty($this->moodle_token)) {
            throw new Exception('Configurações do Moodle não encontradas');
        }
        
        $post_data = [
            'wstoken' => $this->moodle_token,
            'wsfunction' => $function,
            'moodlewsrestformat' => 'json'
        ];
        
        // Adicionar parâmetros específicos
        foreach ($params as $key => $value) {
            $post_data[$key] = $value;
        }
        
        $response = wp_remote_post($this->api_endpoint, [
            'body' => $post_data,
            'timeout' => 30,
            'headers' => [
                'User-Agent' => 'Quilombo-Laboratorio-Plugin/1.0',
                // O Moodle não precisa avisar das mudanças que nós mesmos fazemos
                'X-Quilombo-Lab' => '1'
            ]
        ]);
        
        if (is_wp_error($response)) {
            $error_msg = 'Erro na requisição: ' . $response->get_error_message();
            error_log('QL Moodle API: ' . $error_msg);
            throw new Exception($error_msg);
        }
        
        $http_code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        
        if ($http_code !== 200) {
            // Tratamento específico para erro 500
            if ($http_code === 500) {
                $error_msg = 'Erro interno do servidor Moodle (HTTP 500). ';
                $error_msg .= 'Possíveis causas: cache corrompido, problemas de configuração ou dependências faltando. ';
                $error_msg .= 'Verifique os logs do Moodle e tente regenerar o cache.';
                
                // Incluir parte da resposta se houver
                if (!empty($body) && strpos($body, 'Fatal error') !== false) {
                    $error_msg .= ' Erro PHP detectado: ' . substr($body, 0, 200);
                }
                
                throw new Exception($error_msg);
            }
            
            throw new Exception('HTTP Error ' . $http_code . ': ' . substr($body, 0, 200));
        }
        
        $data = json_decode($body, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('QL Moodle API: Erro JSON: ' . json_last_error_msg());
            throw new Exception('Resposta inválida do Moodle: ' . substr($body, 0, 200));
        }
        
        if (isset($data['exception'])) {
            $error_msg = 'Erro da API Moodle: ' . $data['message'];
            error_log('QL Moodle API: ' . $function . ' - ' . $error_msg);
            throw new Exception($error_msg);
        }
        
        return $data;
    }
    
    /**
     * Obter cor da trilha por tipo
     */
    private function get_trilha_color($type) {
        $colors = [
            'aprendizagem' => '#3498db',
            'pesquisa' => '#9b59b6',
            'criacao' => '#e67e22',
            'assembleia' => '#f39c12'
        ];
        
        return $colors[$type] ?? $colors['aprendizagem'];
    }
    
    /**
     * Sincronização agendada
     */
    public function scheduled_sync() {
        if (empty($this->moodle_url) || empty($this->moodle_token)) {
            error_log('QL Moodle Sync: Configurações não encontradas, pulando sincronização automática');
            return;
        }
        
        try {
            // Sincronização de cursos/trilhas
            $result = $this->sync_courses_from_moodle();
            error_log('QL Moodle Sync: Sincronização de cursos executada com sucesso');
            
            // Sincronizar instâncias (grupos/agrupamentos)
            $this->sync_instances_from_moodle();
            error_log('QL Moodle Sync: Sincronização de instâncias executada');
            
            // Atualizar configuração de papéis ativos
            $this->update_active_roles_configuration();
            error_log('QL Moodle Sync: Configuração de papéis atualizada');
            
            // Inscrições e papéis de todas as trilhas
            $enrolments = $this->sync_enrolments();
            error_log(sprintf(
                'QL Moodle Sync: Inscrições sincronizadas - %d inscritos, %d erros',
                $enrolments['total_members_synced'] ?? 0,
                count($enrolments['errors'] ?? [])
            ));
            
            error_log('QL Moodle Sync: Sincronização automática completa executada com sucesso');
        } catch (Exception $e) {
            error_log('QL Moodle Sync: Erro na sincronização automática: ' . $e->getMessage());
        }
    }
    
    /**
     * Sincronizar instâncias (grupos/agrupamentos) do Moodle
     */
    public function sync_instances_from_moodle() {
        if (!class_exists('QL_Instances')) {
            error_log('QL Moodle: Classe QL_Instances não disponível');
            return;
        }
        
        try {
            $instances = QL_Instances::get_instance();
            $result = $instances->import_from_moodle_groups();
            
            if (is_wp_error($result)) {
                error_log('QL Moodle: Erro ao sincronizar instâncias: ' . $result->get_error_message());
                return;
            }
            
            if ($result['created'] || $result['archived'] || $result['members_added'] || $result['members_removed']) {
                error_log(sprintf(
                    'QL Moodle: Grupos sincronizados - %d círculos criados, %d arquivados, %d membros adicionados, %d removidos',
                    $result['created'],
                    $result['archived'],
                    $result['members_added'],
                    $result['members_removed']
                ));
            }
            
            // A rotina roda a cada 15 minutos: registrar os problemas só quando mudarem
            if ($result['errors'] !== get_option('ql_moodle_groups_errors', [])) {
                update_option('ql_moodle_groups_errors', $result['errors'], false);
                foreach ($result['errors'] as $error) {
                    error_log('QL Moodle: ' . $error);
                }
            }
            
        } catch (Exception $e) {
            error_log('QL Moodle: Erro na sincronização de instâncias: ' . $e->getMessage());
        }
    }
    
    /**
     * Hook quando configurações são atualizadas
     */
    public function on_settings_updated($old_value, $new_value) {
        // Recarregar configurações quando mudarem
        $this->load_settings();
        
        // Se URL ou token mudaram, limpar cache se houver
        if (($old_value['moodle_url'] ?? '') !== ($new_value['moodle_url'] ?? '') ||
            ($old_value['moodle_token'] ?? '') !== ($new_value['moodle_token'] ?? '')) {
            // Limpar qualquer cache relacionado
            delete_transient('ql_moodle_connection_test');
        }
    }
    
    
    /**
     * Configurar projeto como trilha do coletivo
     */
    private function configure_as_collective_trail($project_id, $course) {
        // Marcar no banco como projeto coletivo
        global $wpdb;
        $wpdb->update(
            $wpdb->prefix . 'ql_projects',
            [
                'settings' => json_encode([
                    'trilha_type' => 'aprendizagem',
                    'moodle_course_id' => $course['id'],
                    'auto_sync' => true,
                    'is_collective_project' => true,
                    'is_site_course' => true
                ])
            ],
            ['id' => $project_id],
            ['%s'],
            ['%d']
        );
        
        // Adicionar meta especial para identificação rápida
        $this->ensure_meta_table();
        $wpdb->replace(
            $wpdb->prefix . 'ql_project_meta',
            [
                'project_id' => $project_id,
                'meta_key' => 'is_collective_project',
                'meta_value' => '1'
            ]
        );
        
        $wpdb->replace(
            $wpdb->prefix . 'ql_project_meta',
            [
                'project_id' => $project_id,
                'meta_key' => 'moodle_site_course',
                'meta_value' => $course['id']
            ]
        );
        
        // Disparar hook para integração opcional com GC
        if (function_exists('do_action')) {
            do_action('ql_collective_project_configured', $project_id, $course);
        }
    }
    
    /**
     * Garantir que tabela de metadados existe
     */
    private function ensure_meta_table() {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_project_meta';
        $charset_collate = $wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS $table_name (
            meta_id bigint(20) NOT NULL AUTO_INCREMENT,
            project_id bigint(20) NOT NULL,
            meta_key varchar(255) NOT NULL,
            meta_value longtext,
            PRIMARY KEY (meta_id),
            KEY project_id (project_id),
            KEY meta_key (meta_key),
            UNIQUE KEY project_meta (project_id, meta_key)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * Obter o projeto coletivo (projeto correspondente ao site principal do Moodle)
     */
    public static function get_collective_project() {
        global $wpdb;
        
        $coletivo = QL_Project::get_instance()->get_coletivo();
        if ($coletivo) {
            return $coletivo;
        }
        
        // Buscar projeto marcado como coletivo
        $project = $wpdb->get_row("
            SELECT p.* 
            FROM {$wpdb->prefix}ql_projects p
            LEFT JOIN {$wpdb->prefix}ql_project_meta pm ON p.id = pm.project_id
            WHERE pm.meta_key = 'is_collective_project' AND pm.meta_value = '1'
            LIMIT 1
        ");
        
        if (!$project) {
            // Buscar pelo curso do site (ID 1) como fallback
            $mapping = $wpdb->get_row("
                SELECT mm.*, p.*
                FROM {$wpdb->prefix}ql_moodle_mappings mm
                LEFT JOIN {$wpdb->prefix}ql_projects p ON mm.ql_project_id = p.id
                WHERE mm.moodle_course_id = 1
                LIMIT 1
            ");
            
            if ($mapping) {
                $project = $mapping;
            }
        }
        
        return $project;
    }
    
    /**
     * Verificar se um projeto é o projeto coletivo
     */
    public static function is_collective_project($project_id) {
        global $wpdb;
        
        $count = $wpdb->get_var($wpdb->prepare("
            SELECT COUNT(*) 
            FROM {$wpdb->prefix}ql_project_meta 
            WHERE project_id = %d AND meta_key = 'is_collective_project' AND meta_value = '1'
        ", $project_id));
        
        return $count > 0;
    }
    
    /**
     * Verificar se conseguimos acessar o curso principal do site
     */
    private function check_site_course_access() {
        try {
            // Primeiro tentar core_course_get_courses_by_field (mais específico)
            $response = $this->call_moodle_api('core_course_get_courses_by_field', [
                'field' => 'id',
                'value' => 1
            ]);
            
            return !empty($response['courses']);
            
        } catch (Exception $e) {
            error_log('QL Moodle: Tentativa core_course_get_courses_by_field falhou: ' . $e->getMessage());
            
            // Fallback: tentar core_course_get_courses e verificar se ID 1 está na lista
            try {
                $all_courses = $this->call_moodle_api('core_course_get_courses');
                
                foreach ($all_courses as $course) {
                    if ($course['id'] == 1) {
                        return true;
                    }
                }
                
                return false;
                
            } catch (Exception $e2) {
                error_log('QL Moodle: Fallback core_course_get_courses também falhou: ' . $e2->getMessage());
                
                // Se der erro de permissão ou contexto, o curso não é acessível
                if (strpos($e2->getMessage(), 'contexto') !== false || 
                    strpos($e2->getMessage(), 'permission') !== false ||
                    strpos($e2->getMessage(), 'configurado') !== false) {
                    return false;
                }
                
                // Outros erros podem ser temporários, assumir que é acessível
                return true;
            }
        }
    }
    
    /**
     * Criar entrada manual para o curso principal quando não é diretamente acessível
     */
    private function create_site_course_entry() {
        try {
            // Obter informações básicas do site via API de informações gerais
            $site_info = $this->call_moodle_api('core_webservice_get_site_info');
            
            if (!$site_info || !isset($site_info['sitename'])) {
                return null;
            }
            
            // Criar curso "virtual" baseado nas informações do site
            return [
                'id' => 1,
                'fullname' => $site_info['sitename'],
                'shortname' => 'site',
                'summary' => 'Curso principal do site - ' . ($site_info['sitename'] ?? 'Quilombo Ciência'),
                'summaryformat' => 1,
                'startdate' => time(),
                'enddate' => 0,
                'visible' => 1,
                'categoryid' => 0,
                'format' => 'site',
                'showgrades' => false,
                'newsitems' => 0,
                'numsections' => 0,
                'lang' => $site_info['lang'] ?? 'pt_br',
                'theme' => $site_info['theme'] ?? '',
                'enablecompletion' => false,
                'completionnotify' => false,
                'groupmode' => 0,
                'groupmodeforce' => 0,
                'filters' => [],
                'courseformatoptions' => [],
                '_is_virtual_site_course' => true // Flag para identificar como curso virtual
            ];
            
        } catch (Exception $e) {
            error_log("QL Moodle Integration: Erro ao criar entrada do curso do site: " . $e->getMessage());
            
            // Fallback com dados mínimos
            return [
                'id' => 1,
                'fullname' => 'Quilombo Ciência - Site Principal',
                'shortname' => 'site',
                'summary' => 'Projeto principal do coletivo Quilombo Ciência',
                'summaryformat' => 1,
                'startdate' => time(),
                'enddate' => 0,
                'visible' => 1,
                'categoryid' => 0,
                'format' => 'site',
                '_is_virtual_site_course' => true
            ];
        }
    }
    
    /**
     * Identificar trilha coletiva por características alternativas
     * Usado quando não conseguimos acessar diretamente o curso ID 1
     */
    public static function identify_collective_trail_by_pattern($courses) {
        if (empty($courses) || !is_array($courses)) {
            return null;
        }
        
        // Padrões para identificar trilha coletiva
        $collective_patterns = [
            // Por nome/título
            'site principal',
            'quilombo ciência',
            'coletivo',
            'home',
            'principal',
            'main',
            // Por shortname
            'site',
            'home',
            'main',
            'qc',
            'quilombo'
        ];
        
        foreach ($courses as $course) {
            $name_lower = strtolower($course['fullname'] ?? '');
            $short_lower = strtolower($course['shortname'] ?? '');
            
            // Verificar padrões no nome completo
            foreach ($collective_patterns as $pattern) {
                if (strpos($name_lower, $pattern) !== false || 
                    strpos($short_lower, $pattern) !== false) {
                    
                    error_log("QL Moodle Integration: Trilha coletiva identificada por padrão '{$pattern}': {$course['fullname']}");
                    return $course;
                }
            }
            
            // Verificar se é curso de categoria especial (ID 0 ou 1 normalmente indica site)
            if (isset($course['categoryid']) && $course['categoryid'] <= 1) {
                error_log("QL Moodle Integration: Trilha coletiva identificada por categoria: {$course['fullname']}");
                return $course;
            }
        }
        
        return null;
    }
    
    /**
     * Criar trilha coletiva manualmente quando não encontrada automaticamente
     */
    public static function create_manual_collective_trail() {
        try {
            // Verificar se já existe uma trilha coletiva
            $existing = QL_Moodle_Integration::get_collective_project();
            if ($existing) {
                return $existing->id;
            }
            
            // Obter informações básicas do site
            $integration = QL_Moodle_Integration::get_instance();
            $site_info = null;
            
            try {
                $site_info = $integration->call_moodle_api('core_webservice_get_site_info');
            } catch (Exception $e) {
                error_log("QL Moodle Integration: Erro ao obter info do site: " . $e->getMessage());
            }
            
            // Dados para trilha coletiva manual (sem dependência do GC)
            $project_data = [
                'name' => $site_info['sitename'] ?? 'Projeto do Coletivo - Quilombo Ciência',
                'slug' => 'projeto-coletivo-manual',
                'description' => 'Projeto principal do coletivo criado manualmente (trilha Moodle não acessível)',
                'status' => 'active',
                'visibility' => 'public',
                'owner_id' => 1,
                'priority' => 'high',
                'color' => '#27ae60',
                'settings' => json_encode([
                    'trilha_type' => 'aprendizagem',
                    'is_collective_project' => true,
                    'manual_creation' => true
                ]),
                'created_at' => current_time('mysql'),
                'created_at' => current_time('mysql')
            ];
            
            // Criar projeto diretamente no QL
            global $wpdb;
            $result = $wpdb->insert($wpdb->prefix . 'ql_projects', $project_data);
            
            if ($result !== false) {
                $project_id = $wpdb->insert_id;
                error_log("QL Moodle Integration: Projeto coletivo manual criado - ID: {$project_id}");
                
                // Disparar hook para integração opcional com GC
                if (function_exists('do_action')) {
                    do_action('ql_project_created', $project_id, $project_data, null, 'aprendizagem');
                }
                
                return $project_id;
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("QL Moodle Integration: Erro ao criar projeto coletivo manual: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Criar grupo no Moodle correspondente a um círculo
     * Conforme modelo organizativo: Círculo = Grupo no Moodle
     */
    public function create_moodle_group_for_circle($circle_id, $course_id) {
        if (empty($this->api_endpoint) || empty($this->moodle_token)) {
            return new WP_Error('moodle_config', 'Configuração do Moodle incompleta');
        }
        
        // Obter dados do círculo
        $instances_manager = QL_Instances::get_instance();
        $circle = $instances_manager->get_instance_by_id($circle_id);
        
        if (!$circle || $circle->type !== 'circulo') {
            return new WP_Error('invalid_circle', 'Círculo não encontrado');
        }
        
        try {
            // Verificar se grupo já existe
            $existing_group = $this->get_moodle_group_by_name($course_id, $circle->name);
            if ($existing_group) {
                error_log("QL Moodle: Grupo já existe no Moodle para círculo {$circle_id}");
                return $existing_group['id'];
            }
            
            // Criar grupo no Moodle
            $group_data = [
                'courseid' => $course_id,
                'name' => $circle->name,
                'description' => $circle->description ?: 'Círculo criado via QuilomboLab',
                'descriptionformat' => 1
            ];
            
            $response = $this->call_moodle_api('core_group_create_groups', [
                'groups' => [$group_data]
            ]);
            
            if (!empty($response) && is_array($response)) {
                $group_id = $response[0]['id'];
                error_log("QL Moodle: Grupo criado no Moodle - ID: {$group_id} para círculo: {$circle_id}");
                
                // Armazenar mapping circle -> group
                $this->store_circle_group_mapping($circle_id, $course_id, $group_id);
                
                // Sincronizar membros do círculo para o grupo
                $this->sync_circle_members_to_group($circle_id, $group_id);
                
                return $group_id;
            }
            
            return new WP_Error('group_creation_failed', 'Falha ao criar grupo no Moodle');
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao criar grupo para círculo {$circle_id}: " . $e->getMessage());
            return new WP_Error('api_error', $e->getMessage());
        }
    }
    
    /**
     * Criar agrupamento no Moodle correspondente a um núcleo
     * Conforme modelo organizativo: Núcleo = Agrupamento no Moodle
     */
    public function create_moodle_grouping_for_nucleus($nucleus_id, $course_id) {
        if (empty($this->api_endpoint) || empty($this->moodle_token)) {
            return new WP_Error('moodle_config', 'Configuração do Moodle incompleta');
        }
        
        // Obter dados do núcleo
        $instances_manager = QL_Instances::get_instance();
        $nucleus = $instances_manager->get_instance_by_id($nucleus_id);
        
        if (!$nucleus || $nucleus->type !== 'nucleo') {
            return new WP_Error('invalid_nucleus', 'Núcleo não encontrado');
        }
        
        try {
            // Verificar se agrupamento já existe
            $existing_grouping = $this->get_moodle_grouping_by_name($course_id, $nucleus->name);
            if ($existing_grouping) {
                error_log("QL Moodle: Agrupamento já existe no Moodle para núcleo {$nucleus_id}");
                return $existing_grouping['id'];
            }
            
            // Criar agrupamento no Moodle
            $grouping_data = [
                'courseid' => $course_id,
                'name' => $nucleus->name,
                'description' => $nucleus->description ?: 'Núcleo criado via QuilomboLab',
                'descriptionformat' => 1
            ];
            
            $response = $this->call_moodle_api('core_group_create_groupings', [
                'groupings' => [$grouping_data]
            ]);
            
            if (!empty($response) && is_array($response)) {
                $grouping_id = $response[0]['id'];
                error_log("QL Moodle: Agrupamento criado no Moodle - ID: {$grouping_id} para núcleo: {$nucleus_id}");
                
                // Armazenar mapping nucleus -> grouping
                $this->store_nucleus_grouping_mapping($nucleus_id, $course_id, $grouping_id);
                
                // Adicionar grupos dos círculos filhos ao agrupamento
                $this->sync_nucleus_circles_to_grouping($nucleus_id, $course_id, $grouping_id);
                
                return $grouping_id;
            }
            
            return new WP_Error('grouping_creation_failed', 'Falha ao criar agrupamento no Moodle');
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao criar agrupamento para núcleo {$nucleus_id}: " . $e->getMessage());
            return new WP_Error('api_error', $e->getMessage());
        }
    }
    
    /**
     * Verificar se grupo existe no Moodle pelo nome
     */
    private function get_moodle_group_by_name($course_id, $name) {
        try {
            $groups = $this->call_moodle_api('core_group_get_course_groups', [
                'courseid' => $course_id
            ]);
            
            foreach ($groups as $group) {
                if ($group['name'] === $name) {
                    return $group;
                }
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao buscar grupo por nome: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Verificar se agrupamento existe no Moodle pelo nome
     */
    private function get_moodle_grouping_by_name($course_id, $name) {
        try {
            $groupings = $this->call_moodle_api('core_group_get_course_groupings', [
                'courseid' => $course_id
            ]);
            
            foreach ($groupings as $grouping) {
                if ($grouping['name'] === $name) {
                    return $grouping;
                }
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao buscar agrupamento por nome: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Sincronizar membros do círculo para grupo do Moodle
     */
    private function sync_circle_members_to_group($circle_id, $group_id) {
        try {
            $instances_manager = QL_Instances::get_instance();
            $members = $instances_manager->get_instance_members($circle_id);
            
            foreach ($members as $member) {
                // Buscar usuário no Moodle pelo email
                $moodle_user = $this->get_moodle_user_by_email($member->user_email);
                
                if ($moodle_user) {
                    // Adicionar usuário ao grupo
                    $this->add_user_to_moodle_group($moodle_user['id'], $group_id);
                }
            }
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao sincronizar membros do círculo {$circle_id}: " . $e->getMessage());
        }
    }
    
    /**
     * Sincronizar círculos filhos de um núcleo para agrupamento
     */
    private function sync_nucleus_circles_to_grouping($nucleus_id, $course_id, $grouping_id) {
        try {
            // Buscar círculos filhos do núcleo diretamente no banco
            $child_circles = $this->get_nucleus_child_circles($nucleus_id);
            
            foreach ($child_circles as $circle) {
                // Verificar se há grupo correspondente no Moodle para este círculo
                $group_mapping = $this->get_circle_group_mapping($circle->id, $course_id);
                
                if ($group_mapping) {
                    // Adicionar grupo ao agrupamento
                    $this->add_group_to_grouping($group_mapping['moodle_object_id'], $grouping_id);
                } else {
                    // Criar grupo se não existir
                    $group_id = $this->create_moodle_group_for_circle($circle->id, $course_id);
                    if (!is_wp_error($group_id)) {
                        $this->add_group_to_grouping($group_id, $grouping_id);
                    }
                }
            }
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao sincronizar círculos do núcleo {$nucleus_id}: " . $e->getMessage());
        }
    }
    
    /**
     * Obter círculos filhos de um núcleo
     */
    private function get_nucleus_child_circles($nucleus_id) {
        global $wpdb;
        
        $relationships_table = $wpdb->prefix . 'ql_instance_relationships';
        $instances_table = $wpdb->prefix . 'ql_instances';
        
        return $wpdb->get_results($wpdb->prepare(
            "SELECT i.* FROM $instances_table i 
             JOIN $relationships_table r ON i.id = r.child_instance_id 
             WHERE r.parent_instance_id = %d 
             AND i.type = 'circulo' 
             AND i.status IN ('active', 'forming')",
            $nucleus_id
        ));
    }
    
    /**
     * Buscar usuário no Moodle pelo email
     */
    private function get_moodle_user_by_email($email) {
        try {
            $response = $this->call_moodle_api('core_user_get_users', [
                'criteria' => [
                    [
                        'key' => 'email',
                        'value' => $email
                    ]
                ]
            ]);
            
            if (!empty($response['users'])) {
                return $response['users'][0];
            }
            
            return null;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao buscar usuário por email {$email}: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * Adicionar usuário a grupo no Moodle
     */
    private function add_user_to_moodle_group($user_id, $group_id) {
        try {
            return $this->call_moodle_api('core_group_add_group_members', [
                'members' => [
                    [
                        'groupid' => $group_id,
                        'userid' => $user_id
                    ]
                ]
            ]);
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao adicionar usuário {$user_id} ao grupo {$group_id}: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Adicionar grupo a agrupamento no Moodle
     */
    private function add_group_to_grouping($group_id, $grouping_id) {
        try {
            return $this->call_moodle_api('core_group_assign_grouping', [
                'assignments' => [
                    [
                        'groupingid' => $grouping_id,
                        'groupid' => $group_id
                    ]
                ]
            ]);
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao adicionar grupo {$group_id} ao agrupamento {$grouping_id}: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Armazenar mapping círculo -> grupo
     */
    private function store_circle_group_mapping($circle_id, $course_id, $group_id) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_moodle_instance_mappings';
        
        return $wpdb->replace(
            $table_name,
            [
                'ql_instance_id' => $circle_id,
                'ql_instance_type' => 'circulo',
                'moodle_course_id' => $course_id,
                'moodle_object_id' => $group_id,
                'moodle_object_type' => 'group',
                'created_at' => current_time('mysql')
            ],
            ['%d', '%s', '%d', '%d', '%s', '%s']
        );
    }
    
    /**
     * Armazenar mapping núcleo -> agrupamento
     */
    private function store_nucleus_grouping_mapping($nucleus_id, $course_id, $grouping_id) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_moodle_instance_mappings';
        
        return $wpdb->replace(
            $table_name,
            [
                'ql_instance_id' => $nucleus_id,
                'ql_instance_type' => 'nucleo',
                'moodle_course_id' => $course_id,
                'moodle_object_id' => $grouping_id,
                'moodle_object_type' => 'grouping',
                'created_at' => current_time('mysql')
            ],
            ['%d', '%s', '%d', '%d', '%s', '%s']
        );
    }
    
    /**
     * Obter mapping círculo -> grupo
     */
    private function get_circle_group_mapping($circle_id, $course_id) {
        global $wpdb;
        
        $table_name = $wpdb->prefix . 'ql_moodle_instance_mappings';
        
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table_name 
             WHERE ql_instance_id = %d 
             AND ql_instance_type = 'circulo' 
             AND moodle_course_id = %d 
             AND moodle_object_type = 'group'",
            $circle_id, $course_id
        ), ARRAY_A);
    }
    
    /**
     * AJAX - Criar grupo no Moodle para círculo
     */
    public function ajax_create_group_for_circle() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_die('Permissões insuficientes');
        }
        
        $circle_id = intval($_POST['circle_id'] ?? 0);
        $course_id = intval($_POST['course_id'] ?? 0);
        
        if (!$circle_id || !$course_id) {
            wp_send_json_error('IDs inválidos');
        }
        
        $result = $this->create_moodle_group_for_circle($circle_id, $course_id);
        
        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success([
                'message' => 'Grupo criado no Moodle com sucesso',
                'group_id' => $result
            ]);
        }
    }
    
    /**
     * AJAX - Criar agrupamento no Moodle para núcleo
     */
    public function ajax_create_grouping_for_nucleus() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_die('Permissões insuficientes');
        }
        
        $nucleus_id = intval($_POST['nucleus_id'] ?? 0);
        $course_id = intval($_POST['course_id'] ?? 0);
        
        if (!$nucleus_id || !$course_id) {
            wp_send_json_error('IDs inválidos');
        }
        
        $result = $this->create_moodle_grouping_for_nucleus($nucleus_id, $course_id);
        
        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success([
                'message' => 'Agrupamento criado no Moodle com sucesso',
                'grouping_id' => $result
            ]);
        }
    }
    
    /**
     * Hook handler: quando um círculo é criado, criar grupo correspondente no Moodle
     */
    public function on_circle_created($circle_id, $data) {
        // Só executar se houver projeto associado (trilha no Moodle)
        if (empty($data['project_id'])) {
            return;
        }
        
        // Buscar curso Moodle correspondente ao projeto
        global $wpdb;
        $course_mapping = $wpdb->get_row($wpdb->prepare(
            "SELECT moodle_course_id FROM {$wpdb->prefix}ql_projects 
             WHERE id = %d AND moodle_course_id IS NOT NULL",
            $data['project_id']
        ));
        
        if (!$course_mapping) {
            error_log("QL Moodle: Curso não encontrado para projeto {$data['project_id']}");
            return;
        }
        
        // Criar grupo no Moodle
        $result = $this->create_moodle_group_for_circle($circle_id, $course_mapping->moodle_course_id);
        
        if (is_wp_error($result)) {
            error_log("QL Moodle: Erro ao criar grupo para círculo {$circle_id}: " . $result->get_error_message());
        } else {
            error_log("QL Moodle: Grupo criado automaticamente para círculo {$circle_id} - Group ID: {$result}");
        }
    }
    
    /**
     * Hook handler: quando um núcleo é criado, criar agrupamento correspondente no Moodle
     */
    public function on_nucleus_created($nucleus_id, $data) {
        // Buscar círculos filhos que tenham projetos com trilhas Moodle
        $child_circles = $this->get_nucleus_child_circles($nucleus_id);
        
        if (empty($child_circles)) {
            error_log("QL Moodle: Núcleo {$nucleus_id} não possui círculos filhos");
            return;
        }
        
        // Obter cursos Moodle dos círculos filhos
        $course_ids = [];
        foreach ($child_circles as $circle) {
            global $wpdb;
            $course_mapping = $wpdb->get_row($wpdb->prepare(
                "SELECT DISTINCT p.moodle_course_id 
                 FROM {$wpdb->prefix}ql_projects p
                 WHERE p.moodle_course_id IS NOT NULL AND p.id IN (
                     SELECT project_id FROM {$wpdb->prefix}ql_instances 
                     WHERE id = %d AND project_id IS NOT NULL
                 )",
                $circle->id
            ));
            
            if ($course_mapping) {
                $course_ids[] = $course_mapping->moodle_course_id;
            }
        }
        
        // Criar agrupamentos nos cursos encontrados
        foreach (array_unique($course_ids) as $course_id) {
            $result = $this->create_moodle_grouping_for_nucleus($nucleus_id, $course_id);
            
            if (is_wp_error($result)) {
                error_log("QL Moodle: Erro ao criar agrupamento para núcleo {$nucleus_id}: " . $result->get_error_message());
            } else {
                error_log("QL Moodle: Agrupamento criado automaticamente para núcleo {$nucleus_id} - Grouping ID: {$result}");
            }
        }
    }
    
    /**
     * Mapeamento dos papéis QL para papéis Moodle
     * Conforme modelo organizativo
     */
    const ROLE_MAPPING_QL_TO_MOODLE = [
        'participante' => 'student', // Estudante (padrão Moodle)
        'guia' => 'editingteacher', // Professor (padrão Moodle): administra a trilha
        'orientacao' => 'orientacao', // Papel customizado
        'operacao' => 'operacao', // Papel customizado
        'comunicacao' => 'comunicacao', // Papel customizado
        'documentacao' => 'documentacao', // Papel customizado
        'gestao' => 'gestao' // Papel customizado
    ];
    
    /** Papéis do Moodle que também correspondem a um papel QL, só na importação */
    const EXTRA_MOODLE_ROLES = [
        'teacher' => 'guia' // Professor sem edição
    ];
    
    /** Importação em andamento: não devolver ao Moodle o que veio dele */
    private $importing_roles = false;
    
    /**
     * Detectar quais papéis organizativos existem no Moodle.
     * O Moodle não tem função para listar papéis: eles são conhecidos pelas inscrições.
     */
    public function detect_moodle_organizational_roles() {
        if (empty($this->api_endpoint) || empty($this->moodle_token)) {
            return new WP_Error('moodle_config', 'Configuração do Moodle incompleta');
        }
        
        $result = $this->update_active_roles_configuration();
        
        return is_wp_error($result) ? $result : $this->get_roles_configuration();
    }
    
    /**
     * Obter configuração atual dos papéis detectados
     */
    public function get_roles_configuration() {
        return get_option('ql_moodle_roles_config', []);
    }
    
    /**
     * Verificar se um papel QL está disponível no Moodle
     */
    public function is_role_available_in_moodle($ql_role_key) {
        $config = $this->get_roles_configuration();
        return isset($config[$ql_role_key]) && $config[$ql_role_key]['exists_in_moodle'];
    }
    
    /**
     * Papel de projeto dado ou retirado no WordPress: antecipar a sincronização
     */
    public function on_organizational_role_changed($user_id, $role_key, $context_type) {
        if ($context_type === 'project' && !$this->importing_roles) {
            QL_Moodle_Push::get_instance()->sync_soon();
        }
    }
    
    /**
     * AJAX - Detectar papéis organizativos no Moodle
     */
    public function ajax_detect_moodle_roles() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_die('Permissões insuficientes');
        }
        
        $result = $this->detect_moodle_organizational_roles();
        
        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success([
                'message' => 'Papéis detectados com sucesso',
                'roles_config' => $result
            ]);
        }
    }
    
    /**
     * Sincronizar membros e papéis de um projeto específico
     */
    public function import_course_roles_to_project($course_id, $project_id) {
        try {
            $result = $this->sync_project_members($project_id, $course_id);
        } catch (Exception $e) {
            return new WP_Error('api_error', $e->getMessage());
        }
        
        return ($result['roles'] ?? ['imported' => 0, 'skipped' => 0, 'errors' => 0])
            + ['total_users' => $result['total_participants']];
    }
    
    /**
     * Sincronizar, nos dois sentidos, os papéis organizativos do projeto com os da trilha.
     * $participants: dados do Moodle por ID de usuário WordPress.
     * $complete: a lista tem todos os inscritos, e papéis que não estão nela podem ser retirados.
     *
     * 'synced' nos metadados diz se o papel já existia nos dois lados: é o que separa
     * "dado no WordPress" de "retirado no Moodle", e "retirado no WordPress" de "dado no Moodle".
     */
    private function sync_participant_roles($course_id, $project_id, $participants, $complete) {
        global $wpdb;
        
        $result = ['imported' => 0, 'skipped' => 0, 'pending' => 0, 'removed' => 0, 'errors' => 0];
        $push = QL_Moodle_Push::get_instance();
        $can_push = QL_Moodle_Push::is_enabled();
        $organizational_roles = QL_Organizational_Roles::get_instance();
        $definitions = QL_Organizational_Roles::get_role_definitions();
        
        $rows = [];
        $context = QL_Organizational_Roles::get_context_sql('project', $project_id);
        foreach ($wpdb->get_results(
            "SELECT user_id, role_key, is_active, metadata FROM {$wpdb->prefix}ql_user_organizational_roles WHERE {$context}"
        ) as $row) {
            $metadata = json_decode((string) $row->metadata, true) ?: [];
            $row->synced = !empty($metadata['synced']) || ($row->is_active && ($metadata['source'] ?? '') === 'moodle_import');
            $rows[(int) $row->user_id][$row->role_key] = $row;
        }
        
        $this->importing_roles = true;
        
        try {
            foreach ($participants as $user_id => $participant) {
                $in_moodle = [];
                foreach ($participant['roles'] as $role) {
                    $ql_role = $this->get_ql_role_from_moodle_shortname($role['shortname']);
                    if ($ql_role) {
                        $in_moodle[$ql_role] = $in_moodle[$ql_role] ?? $role;
                    } else {
                        $result['skipped']++;
                    }
                }
                
                $user = get_userdata($user_id);
                
                foreach ($in_moodle as $ql_role => $role) {
                    $row = $rows[$user_id][$ql_role] ?? null;
                    
                    if ($row && $row->is_active) {
                        if (!$row->synced) {
                            $this->mark_role_synced($user_id, $ql_role, $project_id, true);
                        }
                        continue;
                    }
                    
                    // Retirado no WordPress: retirar também na trilha
                    if ($row && $row->synced && $can_push) {
                        $shortnames = array_keys(array_filter(
                            array_flip(self::ROLE_MAPPING_QL_TO_MOODLE) + self::EXTRA_MOODLE_ROLES,
                            fn($mapped) => $mapped === $ql_role
                        ));
                        // Quem deixa de ser guia continua na trilha como estudante. Na do site não há inscrição a manter
                        $add = $ql_role === 'guia' && $course_id > 1 ? ['student'] : [];
                        $roles = $push->change_roles($user, $participant, $course_id, $add, $shortnames);
                        if ($roles !== false) {
                            $participant['roles'] = $roles;
                            $this->mark_role_synced($user_id, $ql_role, $project_id, false);
                        }
                        continue;
                    }
                    
                    // Papéis sensíveis só entram quando um administrador faz a sincronização
                    if (!empty($definitions[$ql_role]['requires_admin_permission']) && !current_user_can('manage_options')) {
                        $result['pending']++;
                        $push->add_note(sprintf(
                            __('%1$s tem o papel %2$s %3$s. Para aprovar, um administrador deve usar "Sincronizar Todos os Membros"', 'quilombo-lab'),
                            $user->display_name, $definitions[$ql_role]['label'], QL_Moodle_Push::get_place($course_id)
                        ));
                        continue;
                    }
                    
                    $imported = $organizational_roles->import_role_from_moodle($user_id, $ql_role, 'project', $project_id, [
                        'moodle_course_id' => (int) $course_id,
                        'moodle_role_id' => $role['roleid'],
                        'moodle_role_name' => $role['name'] ?: $role['shortname'],
                        'moodle_user_id' => $participant['moodle_user_id']
                    ]);
                    
                    if (is_wp_error($imported)) {
                        error_log("QL Moodle Import: Erro ao atribuir papel {$ql_role} ao usuário {$user_id}: " . $imported->get_error_message());
                        $result['errors']++;
                    } else {
                        $this->mark_role_synced($user_id, $ql_role, $project_id, true);
                        $result['imported']++;
                    }
                }
                
                // Dado no WordPress e ainda não existe na trilha
                foreach ($rows[$user_id] ?? [] as $ql_role => $row) {
                    if (!$row->is_active || $row->synced || isset($in_moodle[$ql_role])
                        || !isset(self::ROLE_MAPPING_QL_TO_MOODLE[$ql_role])) {
                        continue;
                    }
                    $roles = $push->change_roles($user, $participant, $course_id, [self::ROLE_MAPPING_QL_TO_MOODLE[$ql_role]], []);
                    if ($roles !== false) {
                        $participant['roles'] = $roles;
                        $this->mark_role_synced($user_id, $ql_role, $project_id, true);
                    }
                }
                
                $participants[$user_id]['in_moodle'] = $in_moodle;
                
            }
            
            // Existia nos dois lados e a pessoa não tem mais na trilha
            foreach ($complete ? $rows : [] as $user_id => $user_rows) {
                foreach ($user_rows as $ql_role => $row) {
                    if ($row->synced && !isset($participants[$user_id]['in_moodle'][$ql_role])) {
                        if ($row->is_active) {
                            $organizational_roles->remove_role_from_user($user_id, $ql_role, 'project', $project_id);
                            $result['removed']++;
                        }
                        $this->mark_role_synced($user_id, $ql_role, $project_id, false);
                    }
                }
            }
        } finally {
            $this->importing_roles = false;
        }
        
        return $result;
    }
    
    private function mark_role_synced($user_id, $role_key, $project_id, $synced) {
        global $wpdb;
        
        $table = $wpdb->prefix . 'ql_user_organizational_roles';
        $where = ['user_id' => $user_id, 'role_key' => $role_key, 'context_type' => 'project', 'context_id' => $project_id];
        $metadata = json_decode((string) $wpdb->get_var($wpdb->prepare(
            "SELECT metadata FROM {$table} WHERE user_id = %d AND role_key = %s AND " . QL_Organizational_Roles::get_context_sql('project', $project_id),
            $user_id, $role_key
        )), true) ?: [];
        
        $wpdb->update($table, ['metadata' => wp_json_encode(['synced' => $synced] + $metadata)], $where);
    }
    
    /**
     * Mapear papel do Moodle (shortname) para papel QL
     */
    private function get_ql_role_from_moodle_shortname($moodle_shortname) {
        // Inverter o mapeamento QL -> Moodle para encontrar QL <- Moodle
        $mapping = array_flip(self::ROLE_MAPPING_QL_TO_MOODLE) + self::EXTRA_MOODLE_ROLES;
        
        return isset($mapping[$moodle_shortname]) ? $mapping[$moodle_shortname] : null;
    }
    
    /**
     * Importar papéis de todos os cursos para seus projetos correspondentes
     */
    public function import_all_course_roles() {
        global $wpdb;
        
        // Buscar todos os projetos que têm cursos Moodle mapeados
        $project_mappings = $wpdb->get_results("
            SELECT id AS project_id, moodle_course_id 
            FROM {$wpdb->prefix}ql_projects
            WHERE moodle_course_id IS NOT NULL
        ");
        
        if (empty($project_mappings)) {
            return new WP_Error('no_mappings', 'Nenhum mapeamento projeto-curso encontrado');
        }
        
        $total_imported = 0;
        $total_skipped = 0;
        $total_errors = 0;
        $projects_processed = 0;
        
        foreach ($project_mappings as $mapping) {
            $result = $this->import_course_roles_to_project(
                $mapping->moodle_course_id,
                $mapping->project_id
            );
            
            if (is_wp_error($result)) {
                error_log("QL Moodle Import: Erro no projeto {$mapping->project_id}: " . $result->get_error_message());
                $total_errors++;
                continue;
            }
            
            $total_imported += $result['imported'];
            $total_skipped += $result['skipped'];
            $total_errors += $result['errors'];
            $projects_processed++;
            
            error_log("QL Moodle Import: Projeto {$mapping->project_id} - {$result['imported']} importados, {$result['skipped']} pulados, {$result['errors']} erros");
        }
        
        return [
            'total_imported' => $total_imported,
            'total_skipped' => $total_skipped,
            'total_errors' => $total_errors,
            'projects_processed' => $projects_processed
        ];
    }
    
    /**
     * Verificar e atualizar configuração de papéis ativos
     * Detecta quais papéis estão realmente sendo usados no Moodle
     */
    public function update_active_roles_configuration() {
        global $wpdb;
        
        // Buscar cursos que têm projetos mapeados
        $mapped_courses = $wpdb->get_col("
            SELECT DISTINCT moodle_course_id 
            FROM {$wpdb->prefix}ql_projects
            WHERE moodle_course_id IS NOT NULL AND moodle_course_id > 0
        ");
        
        if (empty($mapped_courses)) {
            return new WP_Error('no_courses', 'Nenhum curso mapeado encontrado');
        }
        
        $role_ids = [];
        $usage = [];
        $failed = 0;
        
        foreach ($mapped_courses as $course_id) {
            try {
                foreach ($this->get_course_participants($course_id) as $participant) {
                    foreach ($participant['roles'] as $role) {
                        $role_ids[$role['shortname']] = $role['roleid'];
                        $usage[$role['shortname']][] = (int) $course_id;
                    }
                }
            } catch (Exception $e) {
                $failed++;
                error_log("QL Moodle Roles: Erro ao buscar papéis do curso {$course_id}: " . $e->getMessage());
            }
        }
        
        if ($failed === count($mapped_courses)) {
            return new WP_Error('api_error', 'Não foi possível buscar os papéis no Moodle');
        }
        
        $previous = $this->get_roles_configuration();
        $roles_config = [];
        
        foreach (self::ROLE_MAPPING_QL_TO_MOODLE as $ql_role => $shortname) {
            // Um papel já visto continua existindo, mesmo sem ninguém com ele agora
            $role_id = $role_ids[$shortname] ?? ($previous[$ql_role]['moodle_role_id'] ?? null);
            $courses = $usage[$shortname] ?? [];
            
            $roles_config[$ql_role] = [
                'exists_in_moodle' => $role_id !== null,
                'moodle_shortname' => $shortname,
                'moodle_role_id' => $role_id,
                'fallback_to_wp' => $role_id === null,
                'actively_used' => !empty($courses),
                'usage_count' => count($courses),
                'courses_with_role' => array_values(array_unique($courses))
            ];
        }
        
        update_option('ql_moodle_roles_config', $roles_config);
        
        return $roles_config;
    }
    
    /**
     * AJAX - Importar papéis do Moodle para projeto específico
     */
    public function ajax_import_course_roles() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_die('Permissões insuficientes');
        }
        
        $course_id = intval($_POST['course_id'] ?? 0);
        $project_id = intval($_POST['project_id'] ?? 0);
        
        if (!$course_id || !$project_id) {
            wp_send_json_error('IDs inválidos');
        }
        
        $result = $this->import_course_roles_to_project($course_id, $project_id);
        
        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success([
                'message' => 'Papéis importados com sucesso',
                'imported' => $result['imported'],
                'skipped' => $result['skipped'],
                'errors' => $result['errors'],
                'total_users' => $result['total_users']
            ]);
        }
    }
    
    /**
     * AJAX - Importar papéis de todos os cursos
     */
    public function ajax_import_all_course_roles() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_die('Permissões insuficientes');
        }
        
        $result = $this->import_all_course_roles();
        
        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success([
                'message' => 'Importação completa realizada',
                'total_imported' => $result['total_imported'],
                'total_skipped' => $result['total_skipped'], 
                'total_errors' => $result['total_errors'],
                'projects_processed' => $result['projects_processed']
            ]);
        }
    }
    
    /**
     * AJAX - Atualizar configuração de papéis ativos
     */
    public function ajax_update_active_roles() {
        if (!wp_verify_nonce($_POST['nonce'], 'ql_admin_nonce')) {
            wp_die('Nonce inválido');
        }
        
        if (!current_user_can('manage_options')) {
            wp_die('Permissões insuficientes');
        }
        
        $result = $this->update_active_roles_configuration();
        
        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            wp_send_json_success([
                'message' => 'Configuração de papéis atualizada',
                'active_roles' => $result
            ]);
        }
    }
    
    /**
     * Obter imagem em destaque para o projeto baseado no curso Moodle
     */
    private function get_project_featured_image($course, $is_site_course = false) {
        // A imagem da própria trilha vem primeiro; sem ela, o logo do site
        return $this->import_course_image($course) ?: ($this->get_moodle_site_logo() ?: null);
    }
    
    /**
     * Imagem de um projeto já existente, acompanhando trocas feitas no Moodle
     */
    private function get_updated_project_image($course, $current_image_id) {
        $has_current = $current_image_id && wp_attachment_is_image($current_image_id);
        
        // Moodle não informou as imagens: manter a atual
        if (!isset($course['overviewfiles'])) {
            return $current_image_id ?: null;
        }
        
        $image_id = $this->import_course_image($course);
        if ($image_id) {
            return $image_id;
        }
        
        // A trilha tem imagem mas não foi possível baixar, ou a atual não veio da trilha: manter
        $came_from_course = (int) get_post_meta($current_image_id, '_ql_moodle_course_id', true) === (int) $course['id'];
        if ($has_current && (!empty($course['overviewfiles']) || !$came_from_course)) {
            return $current_image_id;
        }
        
        return $this->get_moodle_site_logo() ?: null;
    }
    
    /**
     * Obter logo do site Moodle e importar para WordPress
     */
    private function get_moodle_site_logo() {
        // Verificar se já foi baixado anteriormente
        $cached_logo_id = get_transient('ql_moodle_site_logo_id');
        if ($cached_logo_id && wp_get_attachment_url($cached_logo_id)) {
            return $cached_logo_id;
        }
        
        try {
            // Tentar baixar via API primeiro
            $logo_id = $this->download_moodle_logo_via_api();
            
            if (!$logo_id) {
                // Fallback: acesso direto à moodledata
                $logo_id = $this->download_moodle_logo_direct();
            }
            
            if (!$logo_id) {
                // Último fallback: usar logo do WordPress
                return $this->get_wordpress_site_logo_id();
            }
            
            // Cache por 24 horas
            set_transient('ql_moodle_site_logo_id', $logo_id, DAY_IN_SECONDS);
            
            error_log("QL Moodle: Logo do site sincronizado com sucesso (ID: $logo_id)");
            return $logo_id;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao sincronizar logo do site: " . $e->getMessage());
            return $this->get_wordpress_site_logo_id();
        }
    }
    
    /**
     * Importar a imagem da trilha para o WordPress, reaproveitando a que já foi importada
     */
    private function import_course_image($course) {
        foreach ($course['overviewfiles'] ?? [] as $file) {
            if (empty($file['fileurl']) || !$this->is_image_url($file['fileurl'])) {
                continue;
            }
            
            // Muda quando a imagem é trocada no Moodle
            $key = md5($file['fileurl'] . '|' . ($file['timemodified'] ?? '') . '|' . ($file['filesize'] ?? ''));
            
            $existing = get_posts([
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'meta_key' => '_ql_moodle_image_key',
                'meta_value' => $key,
                'numberposts' => 1,
                'fields' => 'ids'
            ]);
            if ($existing && file_exists((string) get_attached_file($existing[0]))) {
                return $existing[0];
            }
            
            $image_id = $this->download_and_import_image($file['fileurl'], 'trilha-' . $course['id']);
            if ($image_id) {
                update_post_meta($image_id, '_ql_moodle_image_key', $key);
                update_post_meta($image_id, '_ql_moodle_course_id', (int) $course['id']);
                update_post_meta($image_id, '_wp_attachment_image_alt', sanitize_text_field($course['fullname'] ?? ''));
                return $image_id;
            }
        }
        
        return false;
    }
    
    /**
     * Baixar logo do Moodle via API
     */
    private function download_moodle_logo_via_api() {
        try {
            // Obter configurações de logo via API
            $site_info = $this->call_moodle_api('core_webservice_get_site_info');
            
            if (!$site_info || !isset($site_info['sitename'])) {
                throw new Exception('Não foi possível obter informações do site Moodle');
            }
            
            // Tentar construir URL do logo
            $logo_urls = [
                $this->moodle_url . '/pluginfile.php/1/core_admin/logo/0x300/logo.png',
                $this->moodle_url . '/pluginfile.php/1/core_admin/logocompact/300x300/logocompact.png'
            ];
            
            foreach ($logo_urls as $logo_url) {
                $attachment_id = $this->download_and_import_image($logo_url, 'moodle-site-logo');
                if ($attachment_id) {
                    return $attachment_id;
                }
            }
            
            return false;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro no download via API: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Baixar logo do Moodle via acesso direto à moodledata
     */
    private function download_moodle_logo_direct() {
        try {
            // Obter configurações de moodledata
            $moodle_settings = QL_Config::get_moodle_settings();
            $moodledata_path = $moodle_settings['dataroot'] ?? '/var/www/moodledata';
            
            if (!is_dir($moodledata_path)) {
                throw new Exception('Diretório moodledata não encontrado: ' . $moodledata_path);
            }
            
            // Buscar logos na localcache
            $logo_patterns = [
                $moodledata_path . '/localcache/core_admin/*/logo*/*/*',
                $moodledata_path . '/localcache/core_admin/*/logocompact*/*/*'
            ];
            
            foreach ($logo_patterns as $pattern) {
                $logo_files = glob($pattern);
                
                foreach ($logo_files as $logo_file) {
                    if (is_file($logo_file) && $this->is_valid_image($logo_file)) {
                        $attachment_id = $this->import_local_file_to_media($logo_file, 'moodle-site-logo');
                        if ($attachment_id) {
                            return $attachment_id;
                        }
                    }
                }
            }
            
            return false;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro no acesso direto à moodledata: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Baixar e importar imagem para WordPress Media Library
     */
    private function download_and_import_image($url, $filename_base) {
        try {
            // O token só vai na requisição: nunca no banco nem no log
            $request_url = $url;
            if (strpos($url, 'pluginfile.php') !== false && !empty($this->moodle_token)) {
                $request_url .= (strpos($url, '?') !== false ? '&' : '?') . 'token=' . $this->moodle_token;
            }
            
            // Download da imagem
            $response = wp_remote_get($request_url, [
                'timeout' => 30,
                'headers' => [
                    'User-Agent' => 'Quilombo Lab WordPress Plugin'
                ]
            ]);
            
            if (is_wp_error($response)) {
                throw new Exception('Erro no download: ' . $response->get_error_message());
            }
            
            $response_code = wp_remote_retrieve_response_code($response);
            if ($response_code !== 200) {
                throw new Exception("Código de resposta HTTP: $response_code");
            }
            
            $image_data = wp_remote_retrieve_body($response);
            if (empty($image_data)) {
                throw new Exception('Dados da imagem vazios');
            }
            
            // Validar tipo de arquivo
            $content_type = strtolower(trim(strtok((string) wp_remote_retrieve_header($response, 'content-type'), ';')));
            if (!$this->is_valid_image_type($content_type)) {
                throw new Exception('Tipo de arquivo inválido: ' . $content_type);
            }
            
            // Determinar extensão
            $extension = $this->get_extension_from_content_type($content_type);
            $filename = $filename_base . '.' . $extension;
            
            // Usar WordPress para salvar o arquivo
            require_once(ABSPATH . 'wp-admin/includes/file.php');
            require_once(ABSPATH . 'wp-admin/includes/media.php');
            require_once(ABSPATH . 'wp-admin/includes/image.php');
            
            // Criar arquivo temporário
            $temp_file = wp_tempnam($filename);
            file_put_contents($temp_file, $image_data);
            
            // Preparar dados do arquivo
            $file_array = [
                'name' => $filename,
                'tmp_name' => $temp_file,
                'size' => strlen($image_data)
            ];
            
            // Importar para Media Library
            $attachment_id = media_handle_sideload($file_array, 0, 'Imagem do Moodle: ' . $filename_base);
            
            if (is_wp_error($attachment_id)) {
                @unlink($temp_file);
                throw new Exception('Erro ao importar: ' . $attachment_id->get_error_message());
            }
            
            // Limpar arquivo temporário
            @unlink($temp_file);
            
            // Adicionar meta para rastrear origem
            add_post_meta($attachment_id, '_ql_moodle_image', true);
            add_post_meta($attachment_id, '_ql_moodle_source_url', $url);
            add_post_meta($attachment_id, '_ql_moodle_imported_at', current_time('mysql'));
            
            return $attachment_id;
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao importar imagem de $url: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Importar arquivo local para Media Library
     */
    private function import_local_file_to_media($file_path, $filename_base) {
        try {
            if (!is_file($file_path) || !is_readable($file_path)) {
                throw new Exception('Arquivo não encontrado ou não legível: ' . $file_path);
            }
            
            $file_info = pathinfo($file_path);
            $extension = strtolower($file_info['extension'] ?? '');
            
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
                throw new Exception('Extensão de arquivo inválida: ' . $extension);
            }
            
            // SOLUÇÃO TEMPORÁRIA: Por questões de permissão, vamos verificar se já existe 
            // uma imagem similar no WordPress e usar como fallback
            
            // Buscar por imagens existentes com nome similar
            $existing_images = get_posts([
                'post_type' => 'attachment',
                'meta_query' => [
                    [
                        'key' => '_wp_attachment_image_alt',
                        'value' => 'logo',
                        'compare' => 'LIKE'
                    ]
                ],
                'post_status' => 'inherit',
                'numberposts' => 5
            ]);
            
            // Se encontrar imagens existentes, usar a primeira como substituta temporária
            if (!empty($existing_images)) {
                $substitute_image = $existing_images[0];
                
                // Marcar como imagem do Moodle (temporariamente)
                add_post_meta($substitute_image->ID, '_ql_moodle_image_substitute', true);
                add_post_meta($substitute_image->ID, '_ql_moodle_source_file_intended', $file_path);
                add_post_meta($substitute_image->ID, '_ql_moodle_imported_at', current_time('mysql'));
                
                error_log("QL Moodle: Usando imagem substituta (ID: {$substitute_image->ID}) devido a problemas de permissão. Arquivo pretendido: $file_path");
                
                return $substitute_image->ID;
            }
            
            throw new Exception('Sem permissões para upload e nenhuma imagem substituta encontrada');
            
        } catch (Exception $e) {
            error_log("QL Moodle: Erro ao importar arquivo local $file_path: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Verificar se arquivo é uma imagem válida
     */
    private function is_valid_image($file_path) {
        $mime_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $file_mime = mime_content_type($file_path);
        return in_array($file_mime, $mime_types);
    }
    
    /**
     * Verificar se URL é de imagem
     */
    private function is_image_url($url) {
        $extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $path = (string) parse_url($url, PHP_URL_PATH);
        
        // Moodle com slasharguments desligado: pluginfile.php?file=/18/course/overviewfiles/0/imagem.png
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (!empty($query['file']) && is_string($query['file'])) {
            $path = $query['file'];
        }
        
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($extension, $extensions);
    }
    
    /**
     * Verificar se content-type é de imagem válida
     */
    private function is_valid_image_type($content_type) {
        $valid_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        return in_array($content_type, $valid_types);
    }
    
    /**
     * Obter extensão baseada no content-type
     */
    private function get_extension_from_content_type($content_type) {
        $map = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp'
        ];
        return $map[$content_type] ?? 'jpg';
    }
    
    /**
     * Obter ID do logo do site WordPress (fallback)
     */
    private function get_wordpress_site_logo_id() {
        // Tentar custom logo primeiro
        $custom_logo_id = get_theme_mod('custom_logo');
        if ($custom_logo_id) {
            return $custom_logo_id;
        }
        
        // Tentar site icon
        $site_icon_id = get_option('site_icon');
        if ($site_icon_id) {
            return $site_icon_id;
        }
        
        return null;
    }
    
}
