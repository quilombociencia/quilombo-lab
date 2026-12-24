<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Classe de integração com o Plugin Gestão Coletiva
 * Responsável por sincronizar dados e funcionalidades entre os dois plugins
 */
class QL_GC_Integration {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Hooks de integração com Gestão Coletiva
        add_action('init', [$this, 'setup_integration_hooks']);
        add_action('wp_loaded', [$this, 'verify_gc_compatibility']);
    }
    
    /**
     * Configurar hooks de integração
     */
    public function setup_integration_hooks() {
        if (!$this->is_gc_active()) {
            return;
        }
        
        // Tarefa com custo vira despesa prevista; efetivada, volta como custo real
        add_action('ql_task_created', [$this, 'sync_task_expense'], 10, 1);
        add_action('ql_task_updated', [$this, 'sync_task_expense'], 10, 3);
        add_action('ql_task_deleted', [$this, 'on_task_deleted'], 10, 2);
        add_filter('gc_lancamento_expira', [$this, 'keep_task_expense'], 10, 2);
        add_action('gc_lancamento_efetivado', [$this, 'on_gc_expense_confirmed'], 10, 2);
        
        // O projeto manda no fundo, nunca o contrário
        add_action('ql_project_created', [$this, 'sync_fund'], 10, 1);
        add_action('ql_project_updated', [$this, 'sync_fund'], 10, 1);
        add_action('ql_project_archived', [$this, 'sync_fund'], 10, 1);
        add_action('ql_project_activated', [$this, 'sync_fund'], 10, 1);
        add_action('ql_project_deactivated', [$this, 'sync_fund'], 10, 1);
        add_action('ql_project_deleted', [$this, 'archive_orphan_funds'], 10, 0);
        add_action('ql_project_marked_as_coletivo', [$this, 'sync_all_funds'], 10, 0);
        add_action('ql_moodle_groups_sync', [$this, 'sync_all_funds'], 20, 0);
    }
    
    /**
     * Verificar compatibilidade com Gestão Coletiva (opcional)
     */
    public function verify_gc_compatibility() {
        if (!is_admin()) {
            return;
        }
        
        if (!$this->is_gc_active()) {
            // GC não está ativo - QL funciona independentemente, apenas log para debug
            error_log('QL: Gestão Coletiva não está ativa. QL funcionando independentemente.');
            return;
        }
        
        // Verificar versão mínima - apenas log, não bloquear
        if (!$this->is_gc_compatible_version()) {
            error_log('QL: Gestão Coletiva versão incompatível detectada. Funcionalidades GC limitadas.');
            return;
        }
        
        // Verificar se tabelas existem - não é mais obrigatório
        if (!$this->verify_gc_tables()) {
            if (current_user_can('manage_options')) {
                add_action('admin_notices', [$this, 'gc_tables_optional_notice']);
            }
            // Continuar funcionando mesmo sem todas as tabelas
        }
    }
    
    /**
     * Verificar se Gestão Coletiva está ativo
     */
    private function is_gc_active() {
        return function_exists('gestao_coletiva_version') || class_exists('GestaoColetiva');
    }
    
    /**
     * Verificar versão compatível
     */
    private function is_gc_compatible_version() {
        if (function_exists('gestao_coletiva_version')) {
            return version_compare(gestao_coletiva_version(), '2.0.0', '>=');
        }
        
        // Verificar se é uma versão recente baseada na constante
        if (defined('GC_VERSION')) {
            return version_compare(GC_VERSION, '2.0.0', '>=');
        }
        
        return true; // Assumir compatibilidade se não conseguir verificar
    }
    
    /**
     * Verificar se tabelas do GC existem
     */
    private function verify_gc_tables() {
        global $wpdb;
        
        $required_tables = [
            $wpdb->prefix . 'gc_projetos',
            $wpdb->prefix . 'gc_lancamentos'
        ];
        
        foreach ($required_tables as $table) {
            if ($wpdb->get_var("SHOW TABLES LIKE '$table'") !== $table) {
                return false;
            }
        }
        
        return true;
    }
    
    /**
     * Quando lançamento é efetivado (despesa confirmada)
     */
    public function on_gc_expense_confirmed($lancamento_id, $lancamento_data) {
        try {
            if (($lancamento_data['tipo'] ?? '') === 'despesa') {
                $this->update_task_actual_cost($lancamento_id);
            }
            
        } catch (Exception $e) {
            error_log("Erro ao atualizar custo da tarefa: " . $e->getMessage());
        }
    }
    
    /**
     * O custo real da tarefa é a soma dos pagamentos efetivados
     */
    private function update_task_actual_cost($lancamento_id) {
        global $wpdb;
        
        $task_id = $wpdb->get_var($wpdb->prepare(
            "SELECT e.task_id FROM {$wpdb->prefix}gc_lancamentos l
             JOIN {$wpdb->prefix}ql_task_expenses e ON e.gc_lancamento_id IN (l.id, l.lancamento_pai_id)
             WHERE l.id = %d LIMIT 1",
            $lancamento_id
        ));
        if (!$task_id) {
            return;
        }
        
        $cost = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT SUM(valor) FROM {$wpdb->prefix}gc_lancamentos l
             WHERE l.estado IN ('efetivado', 'confirmado', 'aceito', 'retificado_comunidade') AND EXISTS (
                SELECT 1 FROM {$wpdb->prefix}ql_task_expenses e WHERE e.task_id = %d AND e.gc_lancamento_id IN (l.id, l.lancamento_pai_id)
             )",
            $task_id
        ));
        $wpdb->update($wpdb->prefix . 'ql_tasks', ['actual_cost' => $cost], ['id' => $task_id]);
    }
    
    /**
     * Notices administrativos
     */
    public function gc_not_active_notice() {
        echo '<div class="notice notice-error"><p>';
        echo __('Quilombo Laboratório requer o Plugin Gestão Coletiva ativo para funcionar corretamente.', 'quilombo-lab');
        echo '</p></div>';
    }
    
    public function gc_version_notice() {
        echo '<div class="notice notice-info"><p>';
        echo __('Para funcionalidades financeiras avançadas, instale o Plugin Gestão Coletiva versão 2.0.0 ou superior. O Quilombo Laboratório funciona independentemente.', 'quilombo-lab');
        echo '</p></div>';
    }
    
    public function gc_tables_notice() {
        echo '<div class="notice notice-error"><p>';
        echo __('Tabelas do Plugin Gestão Coletiva não encontradas. Verifique a instalação.', 'quilombo-lab');
        echo '</p></div>';
    }
    
    public function gc_tables_optional_notice() {
        echo '<div class="notice notice-info"><p>';
        echo __('Plugin Gestão Coletiva detectado mas algumas tabelas não foram encontradas. Funcionalidades de integração podem estar limitadas.', 'quilombo-lab');
        echo '</p></div>';
    }
    
    public function gc_optional_notice() {
        echo '<div class="notice notice-info"><p>';
        echo __('Quilombo Laboratório funcionando de forma independente. Para funcionalidades avançadas de gestão financeira, ative o Plugin Gestão Coletiva.', 'quilombo-lab');
        echo '</p></div>';
    }
    
    /**
     * Garantir o fundo do projeto e copiar para ele nome, estado e visibilidade.
     * O fundo do coletivo é o que a Gestão Coletiva já tem: só é ligado ao projeto.
     */
    public function sync_fund($ql_project_id) {
        global $wpdb;
        
        $table = $wpdb->prefix . 'gc_projetos';
        $project = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_projects WHERE id = %d",
            $ql_project_id
        ));
        if (!$project || !$this->can_link_funds()) {
            return false;
        }
        
        $collective_fund_id = (int) get_option('gc_projeto_padrao_id', 1);
        $is_collective = QL_Public::is_collective_project($project->id);
        
        // Deixou de ser o Projeto do Coletivo: o fundo do coletivo não é mais dele
        if (!$is_collective) {
            $wpdb->update($table, ['ql_project_id' => null], ['id' => $collective_fund_id, 'ql_project_id' => $project->id]);
        }
        
        // Fundo ligado por uma versão anterior, que só guardava a referência no projeto
        if ($project->gc_projeto_id && (int) $project->gc_projeto_id !== $collective_fund_id && !$this->get_gc_project_by_ql_id($project->id)) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET ql_project_id = %d WHERE id = %d AND ql_project_id IS NULL",
                $project->id, $project->gc_projeto_id
            ));
        }
        
        $fund = $this->get_gc_project_by_ql_id($project->id);
        if (!$fund && !$is_collective) {
            $fund = $this->restore_fund($project->id);
        }
        
        if ($is_collective) {
            $fund_id = $collective_fund_id;
            if (!$fund || (int) $fund->id !== $fund_id) {
                if ($fund) {
                    $this->release_fund($fund);
                }
                if (!$wpdb->update($table, ['ql_project_id' => $project->id], ['id' => $fund_id])) {
                    return false;
                }
            }
        } else {
            $data = [
                'nome' => $project->name,
                'descricao' => (string) $project->description,
                'status' => $this->map_ql_status_to_gc($project->status),
                'visibilidade' => $this->map_ql_visibility_to_gc($project->visibility)
            ];
            $now = current_time('mysql');
            
            if (!$fund) {
                $created = $wpdb->insert($table, $data + [
                    'slug' => $this->get_free_fund_slug($project->slug),
                    'ql_project_id' => $project->id,
                    'criador_id' => (int) $project->owner_id,
                    'data_inicio' => current_time('Y-m-d'),
                    'data_criacao' => $now,
                    'data_atualizacao' => $now
                ]);
                if (!$created) {
                    error_log("Quilombo Lab: fundo do projeto {$project->id} não foi criado: " . $wpdb->last_error);
                    return false;
                }
                $fund_id = (int) $wpdb->insert_id;
            } else {
                $fund_id = (int) $fund->id;
                if (array_diff_assoc($data, array_intersect_key((array) $fund, $data))) {
                    $wpdb->update($table, $data + ['data_atualizacao' => $now], ['id' => $fund_id]);
                }
            }
        }
        
        if ((int) $project->gc_projeto_id !== $fund_id) {
            $this->link_projects($project->id, $fund_id);
            do_action('ql_gc_project_synced', $project->id, $fund_id);
        }
        return $fund_id;
    }
    
    /**
     * Projetos criados antes da Gestão Coletiva, ou mudados sem aviso, também ficam em dia
     */
    public function sync_all_funds() {
        global $wpdb;
        
        if ($this->can_link_funds()) {
            // O coletivo primeiro: libera o fundo que ele deixa e assume o do coletivo
            foreach ($wpdb->get_col("SELECT id FROM {$wpdb->prefix}ql_projects ORDER BY is_coletivo DESC, id") as $project_id) {
                $this->sync_fund((int) $project_id);
            }
            $this->archive_orphan_funds();
        }
    }
    
    /**
     * Fundo de projeto excluído para de receber, com lançamentos e saldo mantidos.
     * O do coletivo só perde a ligação.
     */
    public function archive_orphan_funds() {
        global $wpdb;
        
        if (!$this->can_link_funds()) {
            return;
        }
        
        $funds = $wpdb->get_results(
            "SELECT f.* FROM {$wpdb->prefix}gc_projetos f
             LEFT JOIN {$wpdb->prefix}ql_projects p ON p.id = f.ql_project_id
             WHERE f.ql_project_id IS NOT NULL AND p.id IS NULL"
        );
        foreach ($funds as $fund) {
            $this->release_fund($fund);
        }
    }
    
    /**
     * Desligar o fundo do projeto e arquivá-lo, guardando de quem era
     */
    private function release_fund($fund) {
        global $wpdb;
        
        $data = ['ql_project_id' => null, 'data_atualizacao' => current_time('mysql')];
        if ((int) $fund->id !== (int) get_option('gc_projeto_padrao_id', 1)) {
            $config = json_decode((string) $fund->configuracoes_json, true) ?: [];
            $config['ql_projeto_anterior'] = (int) $fund->ql_project_id;
            $data += ['status' => 'arquivado', 'configuracoes_json' => wp_json_encode($config)];
        }
        $wpdb->update($wpdb->prefix . 'gc_projetos', $data, ['id' => $fund->id]);
    }
    
    /**
     * Devolver ao projeto o fundo que era dele antes de ele ser o do coletivo
     */
    private function restore_fund($ql_project_id) {
        global $wpdb;
        
        $table = $wpdb->prefix . 'gc_projetos';
        $loose = $wpdb->get_results("SELECT id, configuracoes_json FROM {$table} WHERE ql_project_id IS NULL AND configuracoes_json LIKE '%ql_projeto_anterior%'");
        foreach ($loose as $fund) {
            $config = json_decode($fund->configuracoes_json, true) ?: [];
            if ((int) ($config['ql_projeto_anterior'] ?? 0) === (int) $ql_project_id) {
                unset($config['ql_projeto_anterior']);
                $wpdb->update($table, [
                    'ql_project_id' => $ql_project_id,
                    'configuracoes_json' => $config ? wp_json_encode($config) : null
                ], ['id' => $fund->id]);
                return $this->get_gc_project_by_ql_id($ql_project_id);
            }
        }
        return null;
    }
    
    /**
     * Seção Gestão Coletiva da página do projeto: as telas públicas do fundo, uma por aba.
     * Só aparece com o plugin ativo, o fundo ligado ao projeto e visível para a pessoa.
     */
    public function render_public_section($project_id) {
        $tabs = [
            'painel' => [__('Painel', 'quilombo-lab'), 'gc_projeto_painel'],
            'lancamentos' => [__('Lançamentos', 'quilombo-lab'), 'gc_projeto_lancamentos'],
            'livro-caixa' => [__('Livro-caixa', 'quilombo-lab'), 'gc_projeto_livro_caixa']
        ];
        $tabs = array_filter($tabs, fn($tab) => shortcode_exists($tab[1]));
        
        if (!$tabs || !class_exists('GC_Permissao') || !$this->can_link_funds()) {
            return '';
        }
        $fund = $this->get_gc_project_by_ql_id($project_id);
        if (!$fund || !GC_Permissao::pode('ver', $fund->id)) {
            return '';
        }
        
        // Os formulários de período e de busca da Gestão Coletiva voltam para esta página sem a aba
        $asked = sanitize_key($_GET['gestao'] ?? '');
        if (!$asked && (isset($_GET['inicio']) || isset($_GET['fim']))) {
            $asked = 'livro-caixa';
        } elseif (!$asked && isset($_GET['numero'])) {
            $asked = 'lancamentos';
        }
        $current = isset($tabs[$asked]) ? $asked : array_key_first($tabs);
        $base = remove_query_arg(['gestao', 'inicio', 'fim', 'numero']);
        
        ob_start();
        ?>
        <section class="ql-projeto-gestao" id="gestao-coletiva">
            <h3><?php _e('Gestão Coletiva', 'quilombo-lab'); ?></h3>
            <nav class="ql-gestao-abas" aria-label="<?php esc_attr_e('Gestão Coletiva', 'quilombo-lab'); ?>">
                <?php foreach ($tabs as $key => [$label]): ?>
                    <a href="<?php echo esc_url(add_query_arg('gestao', $key, $base) . '#gestao-coletiva'); ?>" <?php echo $key === $current ? 'class="ativa" aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php echo do_shortcode(sprintf('[%s id="%d" cabecalho="nao"]', $tabs[$current][1], $fund->id)); ?>
        </section>
        <?php if ($asked): ?>
        <script>document.addEventListener('DOMContentLoaded', function() { document.getElementById('gestao-coletiva').scrollIntoView(); });</script>
        <?php endif; ?>
        <?php
        return ob_get_clean();
    }
    
    /**
     * As tabelas da Gestão Coletiva existem e já guardam o projeto do fundo
     */
    private function can_link_funds() {
        global $wpdb;
        return $this->verify_gc_tables()
            && (bool) $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}gc_projetos LIKE 'ql_project_id'");
    }
    
    private function get_free_fund_slug($slug) {
        global $wpdb;
        
        $base = substr(sanitize_title($slug), 0, 90);
        for ($i = 1, $free = $base; $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->prefix}gc_projetos WHERE slug = %s", $free)); ) {
            $free = $base . '-' . ++$i;
        }
        return $free;
    }
    
    private function get_gc_project_by_ql_id($ql_project_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}gc_projetos WHERE ql_project_id = %d",
            $ql_project_id
        ));
    }
    
    /**
     * Vincular projetos QL e GC
     */
    private function link_projects($ql_project_id, $gc_project_id) {
        global $wpdb;
        
        // Atualizar projeto QL com referência GC
        $wpdb->update(
            $wpdb->prefix . 'ql_projects',
            ['gc_projeto_id' => $gc_project_id],
            ['id' => $ql_project_id]
        );
    }
    
    /**
     * Mapear status QL para status GC
     */
    private function map_ql_status_to_gc($ql_status) {
        $mapping = [
            'active' => 'ativo',
            'on_hold' => 'pausado',
            'completed' => 'finalizado',
            'archived' => 'arquivado'
        ];
        
        // Em formação ou inativo: o fundo só recebe contribuições com o projeto ativo
        return $mapping[$ql_status] ?? 'rascunho';
    }
    
    /**
     * Mapear visibilidade QL para visibilidade GC
     */
    private function map_ql_visibility_to_gc($ql_visibility) {
        $mapping = [
            'public' => 'publico',
            'team' => 'listado',
            'private' => 'privado'
        ];
        
        return $mapping[$ql_visibility] ?? 'publico';
    }
    
    /**
     * Com a opção ligada, o custo da tarefa é um compromisso do projeto: vira despesa prevista no
     * fundo assim que a tarefa é criada, uma por parcela, e acompanha as mudanças.
     * Valem as regras da Gestão Coletiva: lança quem tem papel, e outra pessoa efetiva, com comprovante.
     * Se quem criou não puder lançar, a despesa nasce quando alguém que pode salvar a tarefa.
     *
     * @param array|null $changes O que acabou de ser salvo, e $old os valores anteriores; null se a tarefa é nova
     */
    public function sync_task_expense($task_id, $changes = null, $old = []) {
        global $wpdb;
        
        if (!class_exists('GC_Lancamento') || !QL_Config::should_auto_create_gc_expenses()) {
            return;
        }
        
        $task = $wpdb->get_row($wpdb->prepare(
            "SELECT t.*, f.id AS fund_id
             FROM {$wpdb->prefix}ql_tasks t
             JOIN {$wpdb->prefix}gc_projetos f ON f.ql_project_id = t.project_id
             WHERE t.id = %d",
            $task_id
        ));
        if (!$task) {
            return;
        }
        
        $this->sync_expenses($task, 'task', $changes, $old);
        $this->sync_expenses($this->get_labor_as_expense($task), 'labor', $changes, $old);
    }
    
    /**
     * O trabalho remunerado pelo projeto é outra despesa da mesma tarefa, com valor, datas e forma de
     * pagamento próprios. Voluntário ou pago por fora, não custa nada ao fundo
     */
    private function get_labor_as_expense($task) {
        $labor = clone $task;
        $labor->estimated_cost = $task->work_type === 'direct' ? $task->labor_cost : 0;
        foreach (['date', 'installments', 'interval', 'recurring', 'min', 'max'] as $field) {
            $labor->{"expense_$field"} = $task->{"labor_$field"};
        }
        return $labor;
    }
    
    /**
     * @param string $kind 'task' ou 'labor'. As mudanças do trabalho têm outros nomes de campo
     */
    private function sync_expenses($task, $kind, $changes, $old) {
        global $wpdb;
        
        $task->expense_kind = $kind;
        
        if ($task->expense_recurring && !method_exists('GC_Lancamento', 'estimativa')) {
            $this->log_expense($task->id, 'Despesa recorrente não lançada: requer a Gestão Coletiva 2.4.0');
            return;
        }
        
        $changed = function($field) use ($changes, $old, $kind) {
            $fields = [$field];
            if ($kind === 'labor') {
                $fields = $field === 'estimated_cost' ? ['labor_cost', 'work_type'] : [str_replace('expense_', 'labor_', $field)];
            }
            foreach ($fields as $name) {
                if (is_array($changes) && array_key_exists($name, $changes) && $changes[$name] != ($old[$name] ?? null)) {
                    return true;
                }
            }
            return false;
        };
        $new_values = $changed('estimated_cost') || $changed('expense_installments') || $changed('expense_recurring');
        $new_dates = $new_values || $changed('expense_date') || $changed('expense_interval')
            || (!$task->expense_date && $changed('due_date'));
        
        if ($task->estimated_cost <= 0 || !$task->expense_recurring) {
            $stopped = $this->stop_recurring_expense($task->id, $kind);
            if ($stopped) {
                $this->log_expense($task->id, 'Despesa recorrente cancelada na Gestão Coletiva. O que já foi pago fica');
            }
        }
        
        $expenses = $this->get_task_expenses($task->id, $kind);
        $forecast = array_filter($expenses, function($expense) {
            return $expense->estado === 'previsto';
        });
        // Efetivadas ou em contestação: já não são previsão, e a tarefa não mexe mais nelas
        $settled = array_filter($expenses, function($expense) {
            return !in_array($expense->estado, ['previsto', 'cancelado', 'expirado'], true);
        });
        
        if ($task->estimated_cost <= 0) {
            foreach ($forecast as $expense) {
                GC_Lancamento::atualizar_estado($expense->id, 'cancelado');
            }
            if ($forecast) {
                $this->log_expense($task->id, 'Despesa prevista cancelada: a tarefa ficou sem custo');
            }
            return;
        }
        
        if ($task->expense_recurring) {
            // Antes de cancelar qualquer parcela
            $estimate = GC_Lancamento::estimativa($task->estimated_cost, $task->expense_min, $task->expense_max);
            if (is_wp_error($estimate)) {
                $this->log_expense($task->id, 'Despesa recorrente não lançada nem atualizada: ' . $estimate->get_error_message());
                return;
            }
            foreach ($forecast as $expense) {
                GC_Lancamento::atualizar_estado($expense->id, 'cancelado');
            }
            $this->sync_recurring_expense($task, $estimate, $changed);
            return;
        }
        
        $root = reset($expenses);
        $root_id = $root ? ($root->lancamento_pai_id ?: $root->id) : null;
        $total = (int) $task->expense_installments;
        $plan = $this->plan_installments($task, $settled);
        if (!$plan) {
            // Tudo pago. Só avisa se a mudança deixou uma diferença sem parcela
            if ($new_values && !$forecast) {
                $this->log_expense($task->id, 'As parcelas já foram efetivadas. Para prever a diferença, aumente o número de parcelas');
            }
        }
        
        foreach ($forecast as $expense) {
            if (($new_dates || $changed('title')) && !GC_Lancamento::pode_editar($expense->id)) {
                $this->log_expense($task->id, 'Despesa prevista não atualizada: só quem a lançou ou administra o fundo pode mudar');
                return;
            }
        }
        
        $created = $updated = $cancelled = 0;
        foreach ($plan as $number => $installment) {
            $expense = $expenses[$number] ?? null;
            $position = $total > 1 ? ['parcela' => $number, 'parcelas' => $total] : ['parcela' => null, 'parcelas' => null];
            
            if ($expense && $expense->estado === 'previsto') {
                // Só o que mudou na tarefa: um valor corrigido na Gestão Coletiva não é desfeito
                $data = [];
                if ($new_values) {
                    $data['valor'] = $installment['value'];
                }
                if ($new_dates) {
                    $data['data_prevista'] = $installment['date'];
                }
                if ($changed('title')) {
                    $data['descricao_curta'] = $this->expense_description($task);
                }
                if ($changed('expense_installments')) {
                    $data += $position;
                }
                if (!$data) {
                    continue;
                }
                $result = GC_Lancamento::atualizar($expense->id, $data);
                $updated++;
            } elseif ($expense && $expense->estado === 'cancelado' && !$new_values) {
                // Cancelada na Gestão Coletiva: só volta se o custo ou as parcelas mudarem
                continue;
            } else {
                $result = GC_Lancamento::criar([
                    'projeto_id' => $task->fund_id,
                    'tipo' => 'despesa',
                    'valor' => $installment['value'],
                    'data_prevista' => $installment['date'],
                    'descricao_curta' => $this->expense_description($task),
                    'descricao_detalhada' => sprintf($kind === 'labor' ? 'Trabalho remunerado na tarefa #%d do Laboratório.' : 'Custo previsto da tarefa #%d do Laboratório.', $task->id),
                    // Ver ou cancelar as parcelas juntas, na Gestão Coletiva
                    'lancamento_pai_id' => $total > 1 ? $root_id : null
                ] + $position);
                if (!is_wp_error($result)) {
                    $wpdb->replace($wpdb->prefix . 'ql_task_expenses', [
                        'task_id' => $task->id,
                        'kind' => $kind,
                        'installment' => $number,
                        'gc_lancamento_id' => $result
                    ]);
                    $root_id = $root_id ?: $result;
                    $created++;
                }
            }
            
            if (is_wp_error($result)) {
                $this->log_expense($task->id, 'Despesa não lançada: ' . $result->get_error_message());
                return;
            }
        }
        
        // Parcelas que deixaram de existir
        foreach (array_diff_key($forecast, $plan) as $expense) {
            GC_Lancamento::atualizar_estado($expense->id, 'cancelado');
            $cancelled++;
        }
        
        if ($created || $updated || $cancelled) {
            $this->log_expense($task->id, sprintf(
                'Despesas previstas na Gestão Coletiva: %d lançadas, %d atualizadas, %d canceladas. Outra pessoa precisa efetivar, com comprovante',
                $created,
                $updated,
                $cancelled
            ));
        }
    }
    
    /**
     * Pagamento sem data para terminar: um lançamento recorrente, e a Gestão Coletiva cria os
     * seguintes. O custo da tarefa é o valor esperado de cada um, com mínimo e máximo se varia
     */
    private function sync_recurring_expense($task, $estimate, $changed) {
        global $wpdb;
        
        $new_values = $changed('estimated_cost') || $changed('expense_min') || $changed('expense_max') || $changed('expense_recurring');
        $new_date = $changed('expense_date') || (!$task->expense_date && $changed('due_date'));
        $date = $task->expense_date ?: $task->due_date;
        
        $links = $this->get_recurring_expenses($task->id, $task->expense_kind);
        $current = current(array_filter($links, function($link) {
            return $link->recorrencia_ativa && !in_array($link->estado, ['cancelado', 'expirado'], true);
        }));
        
        if ($current) {
            $expense = GC_Lancamento::obter($current->id);
            $started = GC_Lancamento::tem_serie($expense);
            $changes = $new_values || $new_date || $changed('title') || $changed('expense_interval');
            if (!$changes) {
                return;
            }
            if (!GC_Lancamento::eh_autor_ou_administra($expense)) {
                $this->log_expense($task->id, 'Despesa recorrente não atualizada: só quem a lançou ou administra o fundo pode mudar');
                return;
            }
            
            if ($expense->estado === 'previsto' && !$started) {
                $data = $estimate + ['descricao_curta' => $this->expense_description($task), 'recorrencia' => $task->expense_interval];
                if ($new_date) {
                    $data['data_prevista'] = $date;
                }
                $result = GC_Lancamento::atualizar($expense->id, $data);
                $this->log_expense($task->id, is_wp_error($result)
                    ? 'Despesa recorrente não atualizada: ' . $result->get_error_message()
                    : 'Despesa recorrente atualizada na Gestão Coletiva');
                return;
            }
            
            if (!$changed('expense_interval')) {
                if ($new_values || $changed('title')) {
                    $data = $estimate + ['descricao_curta' => $this->expense_description($task)];
                    GC_Lancamento::mudar_estimativa_da_serie($expense, $data);
                    foreach (GC_Lancamento::listar_serie_recorrencia($expense->id) as $payment) {
                        if ($payment->estado === 'previsto') {
                            GC_Lancamento::atualizar($payment->id, $data);
                        }
                    }
                    $this->log_expense($task->id, 'Despesa recorrente atualizada na Gestão Coletiva: vale para os próximos pagamentos');
                }
                if ($new_date) {
                    $this->log_expense($task->id, 'A data não mudou: a despesa recorrente já começou. Para outra data, cancele a recorrência na Gestão Coletiva e salve um custo novo');
                }
                return;
            }
            
            // Outro intervalo é outra série, que começa quando viria o próximo pagamento
            $date = $expense->data_proxima_recorrencia ?: $date;
            $this->stop_recurring_expense($task->id, $task->expense_kind);
        } elseif ($links && !$new_values && !$changed('expense_interval')) {
            // Cancelada na Gestão Coletiva: só volta se o custo ou o intervalo mudarem
            return;
        }
        
        $result = GC_Lancamento::criar([
            'projeto_id' => $task->fund_id,
            'tipo' => 'despesa',
            'valor' => $estimate['valor_previsto'],
            'valor_minimo' => $estimate['valor_minimo'],
            'valor_maximo' => $estimate['valor_maximo'],
            'recorrencia' => $task->expense_interval,
            'data_prevista' => $date,
            'descricao_curta' => $this->expense_description($task),
            'descricao_detalhada' => sprintf($task->expense_kind === 'labor' ? 'Trabalho remunerado na tarefa #%d do Laboratório.' : 'Custo recorrente da tarefa #%d do Laboratório.', $task->id)
        ]);
        if (is_wp_error($result)) {
            $this->log_expense($task->id, 'Despesa não lançada: ' . $result->get_error_message());
            return;
        }
        
        // As parcelas têm números a partir de 1; cada recorrência, um número abaixo da anterior
        $wpdb->insert($wpdb->prefix . 'ql_task_expenses', [
            'task_id' => $task->id,
            'kind' => $task->expense_kind,
            'installment' => $links ? min(array_keys($links)) - 1 : 0,
            'gc_lancamento_id' => $result
        ]);
        $this->log_expense($task->id, 'Despesa recorrente lançada na Gestão Coletiva; outra pessoa precisa efetivar cada pagamento, com comprovante');
    }
    
    /** Cancela a recorrência da tarefa e o que dela ainda está previsto */
    private function stop_recurring_expense($task_id, $kind) {
        $stopped = false;
        foreach ($this->get_recurring_expenses($task_id, $kind) as $link) {
            if ($link->recorrencia_ativa) {
                GC_Lancamento::cancelar_recorrencia($link->id);
                $stopped = true;
            }
            foreach (GC_Lancamento::listar_serie_recorrencia($link->id) as $payment) {
                if ($payment->estado === 'previsto') {
                    GC_Lancamento::atualizar_estado($payment->id, 'cancelado');
                    $stopped = true;
                }
            }
        }
        return $stopped;
    }
    
    /**
     * Parcelas a prever, por número: o custo total, menos o que já foi pago, dividido entre
     * as que faltam. Os centavos que sobram da divisão ficam nas primeiras
     */
    private function plan_installments($task, $settled) {
        $total = max(1, (int) $task->expense_installments);
        $cents = (int) round($task->estimated_cost * 100);
        foreach ($settled as $expense) {
            $cents -= (int) round($expense->valor * 100);
        }
        
        $open = array_values(array_diff(range(1, $total), array_keys($settled)));
        $open = array_slice($open, 0, max(0, $cents));
        if (!$open) {
            return [];
        }
        
        $first = $task->expense_date ?: ($task->due_date ?: current_time('Y-m-d'));
        $months = QL_Task::EXPENSE_INTERVALS[$task->expense_interval] ?? 1;
        
        $plan = [];
        foreach ($open as $position => $number) {
            $plan[$number] = [
                'value' => (intdiv($cents, count($open)) + ($position < $cents % count($open) ? 1 : 0)) / 100,
                'date' => $this->add_months($first, $months * ($number - 1))
            ];
        }
        return $plan;
    }
    
    /** Dia 31 de janeiro mais um mês é o último dia de fevereiro, não 3 de março */
    private function add_months($date, $months) {
        $start = new DateTime(substr($date, 0, 10));
        $target = (clone $start)->modify('first day of this month')->modify("+{$months} months");
        $day = min((int) $start->format('j'), (int) $target->format('t'));
        return $target->format('Y-m-') . sprintf('%02d', $day);
    }
    
    /** Pagamento único ou parcelas da tarefa, por número */
    private function get_task_expenses($task_id, $kind) {
        return array_filter($this->get_linked_expenses($task_id, $kind), function($number) {
            return $number > 0;
        }, ARRAY_FILTER_USE_KEY);
    }
    
    /** Primeiro lançamento de cada recorrência que a tarefa já teve */
    private function get_recurring_expenses($task_id, $kind) {
        return array_filter($this->get_linked_expenses($task_id, $kind), function($number) {
            return $number <= 0;
        }, ARRAY_FILTER_USE_KEY);
    }
    
    private function get_linked_expenses($task_id, $kind) {
        global $wpdb;
        
        $expenses = [];
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT e.installment, l.id, l.estado, l.valor, l.recorrencia_ativa, l.lancamento_pai_id
             FROM {$wpdb->prefix}ql_task_expenses e
             JOIN {$wpdb->prefix}gc_lancamentos l ON l.id = e.gc_lancamento_id
             WHERE e.task_id = %d AND e.kind = %s ORDER BY e.installment",
            $task_id, $kind
        )) as $expense) {
            $expenses[(int) $expense->installment] = $expense;
        }
        return $expenses;
    }
    
    /** A descrição da Gestão Coletiva aceita até 255 caracteres */
    private function expense_description($task) {
        return mb_substr(($task->expense_kind === 'labor' ? 'Trabalho: ' : 'Tarefa: ') . $task->title, 0, 255);
    }
    
    private function log_expense($task_id, $message) {
        QL_Task::get_instance()->add_activity($task_id, 'gc_expense', $message);
    }
    
    /**
     * Sem a tarefa não há o que pagar. O que já foi efetivado fica
     */
    public function on_task_deleted($task_id, $task) {
        global $wpdb;
        
        if (!class_exists('GC_Lancamento')) {
            return;
        }
        
        foreach (['task', 'labor'] as $kind) {
            $this->stop_recurring_expense($task_id, $kind);
            foreach ($this->get_task_expenses($task_id, $kind) as $expense) {
                if ($expense->estado === 'previsto') {
                    GC_Lancamento::atualizar_estado($expense->id, 'cancelado');
                }
            }
        }
        $wpdb->delete($wpdb->prefix . 'ql_task_expenses', ['task_id' => $task_id]);
    }
    
    /**
     * A despesa prevista de uma tarefa não expira: continua devida enquanto a tarefa existir
     */
    public function keep_task_expense($expires, $expense_id) {
        global $wpdb;
        
        return $expires && !$wpdb->get_var($wpdb->prepare(
            "SELECT t.id FROM {$wpdb->prefix}gc_lancamentos l
             JOIN {$wpdb->prefix}ql_task_expenses e ON e.gc_lancamento_id IN (l.id, l.lancamento_pai_id)
             JOIN {$wpdb->prefix}ql_tasks t ON t.id = e.task_id
             WHERE l.id = %d LIMIT 1",
            $expense_id
        ));
    }
}
