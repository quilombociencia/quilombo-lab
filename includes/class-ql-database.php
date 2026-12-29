<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Classe para gerenciamento do banco de dados do Quilombo Laboratório
 * Integrada com o Plugin Gestão Coletiva
 */
class QL_Database {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // A migração é disparada por Quilombo_Laboratorio::check_database_integrity()
    }
    
    /**
     * Definição única das tabelas centrais do plugin.
     *
     * Toda mudança de esquema deve ser feita aqui, junto com o aumento de QL_DB_VERSION.
     * As colunas são lidas pelo dbDelta: uma por linha, sem comentários nem chaves estrangeiras.
     */
    private static function get_schema() {
        return [
            'ql_responsibilities' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                responsibility_key varchar(50) NOT NULL,
                assignee_type varchar(20) NOT NULL,
                assignee_id bigint(20) NOT NULL,
                context_type varchar(20) NOT NULL DEFAULT 'global',
                context_id bigint(20) NULL,
                assembly_id bigint(20) NULL,
                expires_at date NULL,
                assigned_by bigint(20) NOT NULL,
                assigned_at datetime DEFAULT CURRENT_TIMESTAMP,
                status varchar(20) DEFAULT 'active',
                ended_at datetime NULL,
                ended_by bigint(20) NULL,
                notes text,
                PRIMARY KEY  (id),
                KEY assignee (assignee_type, assignee_id),
                KEY context (context_type, context_id),
                KEY responsibility (responsibility_key),
                KEY status (status)",
            
            'ql_projects' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                gc_projeto_id bigint(20) NULL,
                name varchar(255) NOT NULL,
                slug varchar(255) NOT NULL,
                description longtext,
                status varchar(50) DEFAULT 'active',
                visibility varchar(50) DEFAULT 'public',
                owner_id bigint(20) DEFAULT 1,
                creator_id bigint(20) NULL,
                start_date date NULL,
                end_date date NULL,
                estimated_hours int(11) DEFAULT 0,
                actual_hours int(11) DEFAULT 0,
                progress_percentage int(11) DEFAULT 0,
                priority varchar(50) DEFAULT 'normal',
                color varchar(7) DEFAULT '#3498db',
                settings longtext,
                moodle_course_id bigint(20) NULL,
                featured_image_id bigint(20) NULL,
                project_type varchar(50) DEFAULT 'creation',
                activation_ready tinyint(1) DEFAULT 0,
                circle_complete tinyint(1) DEFAULT 0,
                is_coletivo tinyint(1) DEFAULT 0,
                wordpress_page_id bigint(20) NULL,
                metadata longtext,
                created_at timestamp DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY slug (slug),
                KEY status (status),
                KEY owner_id (owner_id),
                KEY gc_projeto_id (gc_projeto_id),
                KEY moodle_course_id (moodle_course_id)",
            
            'ql_moodle_mappings' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                moodle_course_id bigint(20) NOT NULL,
                course_name varchar(255) NOT NULL,
                course_shortname varchar(100) NOT NULL,
                ql_project_id bigint(20) NOT NULL,
                trilha_type varchar(50) DEFAULT 'aprendizagem',
                is_collective tinyint(1) DEFAULT 0,
                last_sync datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY moodle_course_id (moodle_course_id)",
            
            // Círculos e núcleos <-> grupos e agrupamentos do Moodle
            'ql_moodle_instance_mappings' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                ql_instance_id bigint(20) NOT NULL,
                ql_instance_type varchar(50) NOT NULL,
                moodle_course_id bigint(20) NOT NULL,
                moodle_object_id bigint(20) NOT NULL,
                moodle_object_type varchar(50) NOT NULL,
                created_at timestamp DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY mapping_unique (ql_instance_id,ql_instance_type,moodle_course_id,moodle_object_type)",
            
            'ql_boards' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                project_id bigint(20) NOT NULL,
                user_id bigint(20) NULL,
                name varchar(255) NOT NULL,
                description longtext,
                board_type varchar(50) DEFAULT 'kanban',
                is_default tinyint(1) DEFAULT 0,
                status varchar(50) DEFAULT 'active',
                settings longtext,
                created_at timestamp DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY project_id (project_id)",
            
            'ql_columns' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                board_id bigint(20) NOT NULL,
                name varchar(255) NOT NULL,
                description text,
                position int(11) DEFAULT 0,
                task_limit int(11) DEFAULT 0,
                color varchar(7) DEFAULT '#3498db',
                hide_in_dashboard tinyint(1) DEFAULT 0,
                created_at timestamp DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY board_id (board_id)",
            
            'ql_tasks' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                project_id bigint(20) NULL,
                board_id bigint(20) NULL,
                column_id bigint(20) NOT NULL,
                title varchar(255) NOT NULL,
                description longtext,
                task_number varchar(50) NULL,
                reference varchar(100) NULL,
                creator_id bigint(20) NULL,
                owner_id bigint(20) NULL,
                assigned_user_id bigint(20) NULL,
                position int(11) DEFAULT 0,
                priority varchar(50) DEFAULT 'normal',
                start_date date NULL,
                due_date date NULL,
                status varchar(50) DEFAULT 'open',
                estimated_hours decimal(8,2) DEFAULT 0,
                actual_hours decimal(8,2) DEFAULT 0,
                story_points int(11) DEFAULT 0,
                estimated_cost decimal(10,2) DEFAULT 0,
                actual_cost decimal(10,2) DEFAULT 0,
                gc_lancamento_id bigint(20) NULL,
                expense_date date NULL,
                expense_installments int(11) DEFAULT 1,
                expense_interval varchar(20) DEFAULT 'mensal',
                expense_recurring tinyint(1) DEFAULT 0,
                expense_min decimal(10,2) NULL,
                expense_max decimal(10,2) NULL,
                parent_task_id bigint(20) NULL,
                assigned_instance_id bigint(20) NULL,
                actions_sequential tinyint(1) DEFAULT 0,
                work_type varchar(20) DEFAULT '',
                work_payer varchar(255) NULL,
                labor_basis varchar(10) DEFAULT 'fixed',
                hourly_rate decimal(10,2) NULL,
                labor_cost decimal(10,2) DEFAULT 0,
                labor_date date NULL,
                labor_installments int(11) DEFAULT 1,
                labor_interval varchar(20) DEFAULT 'mensal',
                labor_recurring tinyint(1) DEFAULT 0,
                labor_min decimal(10,2) NULL,
                labor_max decimal(10,2) NULL,
                color varchar(7) NULL,
                color_id varchar(20) NULL,
                tags text,
                created_at timestamp DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY column_id (column_id),
                KEY project_id (project_id),
                KEY board_id (board_id),
                KEY assigned_user_id (assigned_user_id),
                KEY parent_task_id (parent_task_id),
                KEY due_date (due_date)",
            
            // done e quem fez: ações não são atribuídas a ninguém
            'ql_task_actions' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                task_id bigint(20) NOT NULL,
                title varchar(255) NOT NULL,
                position int(11) DEFAULT 0,
                done tinyint(1) DEFAULT 0,
                done_by bigint(20) NULL,
                done_at datetime NULL,
                time_entry_id bigint(20) NULL,
                created_by bigint(20) NULL,
                created_at datetime NULL,
                PRIMARY KEY  (id),
                KEY task_id (task_id)",
            
            // resumed_at em UTC; open_key (tarefa-pessoa) só enquanto o cronômetro está aberto
            'ql_time_entries' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                task_id bigint(20) NOT NULL,
                project_id bigint(20) NOT NULL,
                user_id bigint(20) NOT NULL,
                work_date date NOT NULL,
                started_at datetime NULL,
                resumed_at datetime NULL,
                ended_at datetime NULL,
                seconds int(11) NOT NULL DEFAULT 0,
                status varchar(10) NOT NULL DEFAULT 'done',
                source varchar(10) NOT NULL DEFAULT 'manual',
                work_type varchar(20) NOT NULL DEFAULT '',
                description text,
                open_key varchar(45) NULL,
                created_at datetime NULL,
                updated_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY open_key (open_key),
                KEY task_id (task_id),
                KEY user_date (user_id,work_date),
                KEY project_date (project_id,work_date)",
            
            // kind: 'task' para as despesas da tarefa, 'labor' para o trabalho remunerado
            'ql_task_expenses' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                task_id bigint(20) NOT NULL,
                kind varchar(10) NOT NULL DEFAULT 'task',
                installment int(11) NOT NULL DEFAULT 1,
                gc_lancamento_id bigint(20) NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY task_kind_installment (task_id,kind,installment),
                KEY gc_lancamento_id (gc_lancamento_id)",
            
            'ql_task_activities' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                task_id bigint(20) NOT NULL,
                user_id bigint(20) NOT NULL,
                activity_type varchar(50) DEFAULT 'comment',
                content text,
                metadata longtext,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY task_id (task_id),
                KEY user_id (user_id)",
            
            'ql_attachments' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                task_id bigint(20) NOT NULL,
                user_id bigint(20) NULL,
                filename varchar(255) NOT NULL,
                filepath varchar(500) NOT NULL,
                filesize bigint(20) DEFAULT 0,
                created_at timestamp DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY task_id (task_id)",
            
            // Quem sai do projeto tem a linha excluída: existir aqui significa ser membro
            // moodle_role: papel dado pela inscrição na trilha; NULL para quem entrou de outra forma
            'ql_project_members' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                project_id bigint(20) NOT NULL,
                user_id bigint(20) NOT NULL,
                role varchar(50) DEFAULT 'member',
                moodle_role varchar(50) NULL,
                permissions longtext,
                joined_at timestamp DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY project_user (project_id,user_id),
                KEY user_id (user_id)",
            
            'ql_project_meta' => "meta_id bigint(20) NOT NULL AUTO_INCREMENT,
                project_id bigint(20) NOT NULL,
                meta_key varchar(255) NOT NULL,
                meta_value longtext,
                PRIMARY KEY  (meta_id),
                UNIQUE KEY project_meta (project_id,meta_key)",
            
            'ql_trilha_mappings' => "gc_projeto_id bigint(20) NOT NULL,
                trilha_term_id bigint(20) DEFAULT 0,
                wp_category_id bigint(20) DEFAULT 0,
                wp_page_id bigint(20) DEFAULT 0,
                ql_project_id bigint(20) DEFAULT 0,
                data_sync datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (gc_projeto_id)",
            
            'ql_user_mappings' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                wp_user_id bigint(20) NOT NULL,
                moodle_user_id bigint(20) NULL,
                gc_user_id bigint(20) NULL,
                email varchar(255) NOT NULL,
                sync_status varchar(50) DEFAULT 'active',
                last_sync datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY wp_user_id (wp_user_id),
                UNIQUE KEY email (email),
                KEY moodle_user_id (moodle_user_id),
                KEY sync_status (sync_status)",
            
            // Atividades do Moodle que são tarefas. fields: o que veio do Moodle na última vez. task_id 0: a tarefa foi excluída aqui
            'ql_moodle_tasks' => "cmid bigint(20) NOT NULL,
                task_id bigint(20) NOT NULL DEFAULT 0,
                project_id bigint(20) NOT NULL,
                type_name varchar(100) NOT NULL DEFAULT '',
                section varchar(255) NOT NULL DEFAULT '',
                url text,
                total int(11) NOT NULL DEFAULT 0,
                done int(11) NOT NULL DEFAULT 0,
                state varchar(20) NOT NULL DEFAULT 'open',
                fields longtext,
                PRIMARY KEY  (cmid),
                KEY task_id (task_id),
                KEY project_id (project_id)",
            
            // completed: data da conclusão no Moodle; 0 se pendente
            'ql_moodle_task_progress' => "task_id bigint(20) NOT NULL,
                user_id bigint(20) NOT NULL,
                completed bigint(20) NOT NULL DEFAULT 0,
                PRIMARY KEY  (task_id,user_id),
                KEY user_id (user_id)",
            
            // Fila e registro dos avisos. Datas em UTC. status: pending, sent, skipped ou failed
            'ql_notifications' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                type varchar(20) NOT NULL,
                event_key varchar(120) NOT NULL,
                user_id bigint(20) NOT NULL,
                subject varchar(255) NOT NULL,
                message text NOT NULL,
                url varchar(500) NOT NULL DEFAULT '',
                status varchar(20) NOT NULL DEFAULT 'pending',
                channel varchar(20) NULL,
                created_at datetime NOT NULL,
                sent_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY event_user (event_key,user_id),
                KEY status (status,created_at)",
            
            'ql_documentation' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                request_key char(36) NOT NULL,
                form varchar(30) NOT NULL,
                trail_type varchar(20) NOT NULL,
                title varchar(255) NOT NULL,
                author_id bigint(20) NOT NULL,
                project_id bigint(20) NULL,
                course_id bigint(20) NULL,
                status varchar(20) NOT NULL DEFAULT 'draft',
                answers longtext NOT NULL,
                history longtext NOT NULL,
                task_id bigint(20) NULL,
                author_task_id bigint(20) NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                submitted_at datetime NULL,
                finished_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY request_key (request_key),
                KEY author_id (author_id),
                KEY project_id (project_id),
                KEY course_id (course_id),
                KEY status (status)",
            
            'ql_project_templates' => "id bigint(20) NOT NULL AUTO_INCREMENT,
                name varchar(255) NOT NULL,
                description text,
                template_type varchar(50) DEFAULT 'custom',
                template_data longtext,
                is_active tinyint(1) DEFAULT 1,
                created_by bigint(20) NULL,
                created_at datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY template_type (template_type)",
        ];
    }
    
    /**
     * Criar ou completar as tabelas e ajustar os dados existentes.
     * Não remove nenhuma tabela nem coluna.
     *
     * @throws Exception se alguma coluna esperada não existir ao final
     */
    public static function migrate() {
        global $wpdb;
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        $charset_collate = $wpdb->get_charset_collate();
        
        foreach (self::get_schema() as $table => $definition) {
            dbDelta("CREATE TABLE {$wpdb->prefix}{$table} (\n{$definition}\n) {$charset_collate};");
        }
        
        $missing = self::get_missing_columns();
        if ($missing) {
            throw new Exception('Colunas ausentes após a migração: ' . implode(', ', $missing));
        }
        
        // A chave antiga não deixava a tarefa ter despesas e trabalho remunerado ao mesmo tempo
        if ($wpdb->get_results("SHOW INDEX FROM {$wpdb->prefix}ql_task_expenses WHERE Key_name = 'task_installment'")) {
            $wpdb->query("ALTER TABLE {$wpdb->prefix}ql_task_expenses DROP INDEX task_installment");
        }
        
        self::backfill_data();
        self::normalize_contestation_votes();
        self::insert_default_templates();
    }
    
    /**
     * Comparar o esquema definido com o banco real
     */
    public static function get_missing_columns() {
        global $wpdb;
        
        $missing = [];
        foreach (self::get_schema() as $table => $definition) {
            $existing = $wpdb->get_col($wpdb->prepare(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
                $wpdb->prefix . $table
            ));
            
            foreach (explode("\n", $definition) as $line) {
                $column = strtok(trim($line), ' ');
                if (in_array($column, ['PRIMARY', 'UNIQUE', 'KEY'], true)) {
                    continue;
                }
                if (!in_array($column, $existing, true)) {
                    $missing[] = "{$table}.{$column}";
                }
            }
        }
        
        return $missing;
    }
    
    /**
     * Preencher as colunas novas a partir dos dados que já existiam
     */
    private static function backfill_data() {
        global $wpdb;
        $p = $wpdb->prefix;
        
        $wpdb->query(
            "UPDATE {$p}ql_tasks t
             JOIN {$p}ql_columns c ON c.id = t.column_id
             JOIN {$p}ql_boards b ON b.id = c.board_id
             SET t.board_id = b.id, t.project_id = b.project_id, t.updated_at = t.updated_at
             WHERE t.board_id IS NULL OR t.project_id IS NULL"
        );
        
        // A despesa ficava na própria tarefa, quando era uma só
        $wpdb->query(
            "INSERT IGNORE INTO {$p}ql_task_expenses (task_id, kind, installment, gc_lancamento_id)
             SELECT id, 'task', 1, gc_lancamento_id FROM {$p}ql_tasks WHERE gc_lancamento_id > 0"
        );
        
        $wpdb->query("UPDATE {$p}ql_projects SET status = 'active' WHERE (status IS NULL OR status = '') AND gc_projeto_id IS NOT NULL");
        
        // Responsabilidades são de instâncias. As de pessoas, e as de projeto anteriores à 1.6.0, ficam no histórico
        $old = version_compare(get_option('ql_database_version', '0.0.0'), '1.6.0', '<') ? " OR context_type <> 'global'" : '';
        $wpdb->query($wpdb->prepare(
            "UPDATE {$p}ql_responsibilities SET status = 'ended', ended_at = %s, notes = TRIM(CONCAT(COALESCE(notes, ''), ' ', %s))
             WHERE status = 'active' AND (assignee_type = 'person'{$old})",
            current_time('mysql'), 'Encerrada na atualização: responsabilidades passaram a ser só de instâncias.'
        ));
        
        // O projeto coletivo já era marcado no mapeamento do Moodle
        if (!$wpdb->get_var("SELECT COUNT(*) FROM {$p}ql_projects WHERE is_coletivo = 1")) {
            $wpdb->query(
                "UPDATE {$p}ql_projects p
                 JOIN {$p}ql_moodle_mappings m ON m.ql_project_id = p.id AND m.is_collective = 1
                 SET p.is_coletivo = 1, p.updated_at = p.updated_at"
            );
        }
    }
    
    /**
     * Votos gravados com instance_context NULL escapavam da chave única.
     * Fica o voto mais recente de cada pessoa; os excedentes são guardados em uma opção.
     */
    private static function normalize_contestation_votes() {
        global $wpdb;
        $table = $wpdb->prefix . 'ql_contestation_votes';
        
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return;
        }
        
        $duplicates = $wpdb->get_results(
            "SELECT DISTINCT old.* FROM {$table} old
             JOIN {$table} recent ON recent.contestation_id = old.contestation_id
                AND recent.voter_id = old.voter_id
                AND COALESCE(recent.instance_context, 0) = COALESCE(old.instance_context, 0)
                AND recent.id > old.id",
            ARRAY_A
        );
        
        if ($duplicates) {
            $archived = get_option('ql_votos_duplicados_arquivados', []);
            $archive = array_merge($archived, $duplicates);
            update_option('ql_votos_duplicados_arquivados', $archive, false);
            if (count(get_option('ql_votos_duplicados_arquivados', [])) !== count($archive)) {
                throw new Exception('Não foi possível arquivar os votos duplicados');
            }
            
            $ids = implode(',', array_map('intval', array_column($duplicates, 'id')));
            $wpdb->query("DELETE FROM {$table} WHERE id IN ({$ids})");
            error_log('QL: ' . count($duplicates) . ' voto(s) duplicado(s) arquivado(s) em ql_votos_duplicados_arquivados');
        }
        
        $wpdb->query("UPDATE {$table} SET instance_context = 0 WHERE instance_context IS NULL");
    }
    
    /**
     * Inserir os templates padrão que ainda não existirem
     */
    private static function insert_default_templates() {
        global $wpdb;
        
        // Templates padrão por tipo de trilha
        $templates = [
            [
                'name' => 'Trilha de Aprendizagem Padrão',
                'description' => 'Template padrão para trilhas de aprendizagem',
                'template_type' => 'trilha_aprendizagem',
                'template_data' => json_encode([
                    'boards' => [
                        ['name' => 'Kanban Principal', 'type' => 'kanban', 'is_default' => true]
                    ],
                    'columns' => [
                        ['name' => 'Planejamento', 'position' => 1, 'color' => '#e74c3c'],
                        ['name' => 'Em Desenvolvimento', 'position' => 2, 'color' => '#f39c12'],
                        ['name' => 'Revisão', 'position' => 3, 'color' => '#3498db'],
                        ['name' => 'Concluído', 'position' => 4, 'color' => '#27ae60']
                    ],
                    'default_tasks' => [
                        ['title' => 'Definir objetivos de aprendizagem', 'column' => 1],
                        ['title' => 'Preparar materiais didáticos', 'column' => 1],
                        ['title' => 'Configurar ambiente de aprendizagem', 'column' => 1]
                    ]
                ]),
                'created_by' => QL_Config::get_default_admin_id()
            ],
            [
                'name' => 'Trilha de Pesquisa Padrão',
                'description' => 'Template padrão para trilhas de pesquisa',
                'template_type' => 'trilha_pesquisa',
                'template_data' => json_encode([
                    'boards' => [
                        ['name' => 'Metodologia Científica', 'type' => 'kanban', 'is_default' => true]
                    ],
                    'columns' => [
                        ['name' => 'Questão de Pesquisa', 'position' => 1, 'color' => '#9b59b6'],
                        ['name' => 'Coleta de Dados', 'position' => 2, 'color' => '#e67e22'],
                        ['name' => 'Análise', 'position' => 3, 'color' => '#2980b9'],
                        ['name' => 'Validação', 'position' => 4, 'color' => '#16a085'],
                        ['name' => 'Publicação', 'position' => 5, 'color' => '#27ae60']
                    ],
                    'default_tasks' => [
                        ['title' => 'Definir problema de pesquisa', 'column' => 1],
                        ['title' => 'Revisão bibliográfica', 'column' => 1],
                        ['title' => 'Elaborar metodologia', 'column' => 1]
                    ]
                ]),
                'created_by' => QL_Config::get_default_admin_id()
            ],
            [
                'name' => 'Trilha de Criação Padrão',
                'description' => 'Template padrão para trilhas de criação',
                'template_type' => 'trilha_criacao',
                'template_data' => json_encode([
                    'boards' => [
                        ['name' => 'Desenvolvimento de Projeto', 'type' => 'kanban', 'is_default' => true]
                    ],
                    'columns' => [
                        ['name' => 'Problema', 'position' => 1, 'color' => '#e74c3c'],
                        ['name' => 'Ideação', 'position' => 2, 'color' => '#f1c40f'],
                        ['name' => 'Planejamento', 'position' => 3, 'color' => '#e67e22'],
                        ['name' => 'Desenvolvimento', 'position' => 4, 'color' => '#3498db'],
                        ['name' => 'Avaliação', 'position' => 5, 'color' => '#9b59b6'],
                        ['name' => 'Concluída', 'position' => 6, 'color' => '#27ae60']
                    ],
                    'default_tasks' => [
                        ['title' => 'Identificar o problema central', 'column' => 1],
                        ['title' => 'Definir o contexto e stakeholders', 'column' => 1],
                        ['title' => 'Documentar requisitos iniciais', 'column' => 1]
                    ]
                ]),
                'created_by' => QL_Config::get_default_admin_id()
            ]
        ];
        
        foreach ($templates as $template) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}ql_project_templates WHERE template_type = %s",
                $template['template_type']
            ));
            
            if (!$exists) {
                $wpdb->insert($wpdb->prefix . 'ql_project_templates', $template);
            }
        }
    }
    
    /**
     * Limpeza de logs antigos
     */
    public static function cleanup_old_logs() {
        global $wpdb;
        
        // Remover atividades antigas (mais de 1 ano)
        $wpdb->query($wpdb->prepare("
            DELETE FROM {$wpdb->prefix}ql_task_activities 
            WHERE activity_type = 'system' 
            AND created_at < %s
        ", date('Y-m-d H:i:s', strtotime('-1 year'))));
        
        error_log('Quilombo Laboratório: Limpeza de dados executada');
    }
}
