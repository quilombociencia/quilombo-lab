<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Permissões por escopo: o que cada papel permite dentro de um projeto.
 *
 * Nada é gravado na conta. No WordPress uma permissão gravada vale no site inteiro;
 * aqui ela é respondida a cada pergunta, para um projeto.
 */
class QL_Scope {
    
    /** Papéis que permitem cada ação no fundo do projeto */
    const ACTIONS = [
        'lancar_despesa' => ['orientacao', 'documentacao', 'gestao'],
        'efetivar' => ['gestao'],
        'administrar' => ['orientacao', 'documentacao', 'gestao']
    ];
    
    public static function init() {
        add_filter('gc_permissao_no_fundo', [__CLASS__, 'answer_for_fund'], 10, 4);
        add_filter('gc_fundos_da_pessoa', [__CLASS__, 'list_funds'], 10, 2);
    }
    
    public static function can($user_id, $action, $project_id) {
        if (!$user_id || !$project_id || QL_User_Sync::is_inactive($user_id)) {
            return false;
        }
        if (user_can($user_id, 'manage_options')) {
            return true;
        }
        
        $roles = self::get_roles($user_id, $project_id);
        if ($action === 'ver') {
            return (bool) $roles || self::is_member($user_id, $project_id);
        }
        return (bool) array_intersect($roles, self::ACTIONS[$action] ?? []);
    }
    
    /**
     * Papéis que a pessoa exerce no projeto: os atribuídos nele e os que exerce por
     * participar de um círculo ou núcleo responsável por ele.
     * Papel global vale no Projeto do Coletivo, e nos demais só por essa instância.
     */
    public static function get_roles($user_id, $project_id) {
        global $wpdb;
        
        [$context_type, $context_id] = QL_Organizational_Roles::normalize_context('project', $project_id);
        $now = current_time('mysql');
        $roles = "{$wpdb->prefix}ql_user_organizational_roles";
        
        $assigned = $wpdb->get_col($wpdb->prepare(
            "SELECT role_key FROM {$roles}
             WHERE user_id = %d AND is_active = 1 AND (expires_at IS NULL OR expires_at > %s)
             AND context_type = %s AND COALESCE(context_id, 0) = %d",
            $user_id, $now, $context_type, (int) $context_id
        ));
        
        $through_instances = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT resp.responsibility_key
             FROM {$wpdb->prefix}ql_responsibilities resp
             JOIN {$wpdb->prefix}ql_instances i ON i.id = resp.assignee_id AND i.status <> 'archived'
             JOIN {$wpdb->prefix}ql_instance_members m ON m.instance_id = i.id AND m.user_id = %d AND m.status = 'active'
             JOIN {$roles} r ON r.user_id = m.user_id AND r.role_key = resp.responsibility_key
                AND r.is_active = 1 AND (r.expires_at IS NULL OR r.expires_at > %s)
                AND (r.context_type = 'global' OR (r.context_type = 'project' AND r.context_id = i.project_id))
             WHERE resp.status = 'active'
             AND ((resp.assignee_type = 'circle' AND i.type = 'circulo') OR (resp.assignee_type = 'nucleus' AND i.type = 'nucleo'))
             AND (resp.context_type = 'global' OR (resp.context_type = 'project' AND resp.context_id = %d))",
            $user_id, $now, $project_id
        ));
        
        return array_values(array_unique(array_merge($assigned, $through_instances)));
    }
    
    private static function is_member($user_id, $project_id) {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}ql_project_members WHERE project_id = %d AND user_id = %d LIMIT 1",
            $project_id, $user_id
        ));
    }
    
    /**
     * Resposta à Gestão Coletiva. Fundo sem projeto no Lab continua com a lista dele.
     */
    public static function answer_for_fund($answer, $action, $fund, $user_id) {
        return empty($fund->ql_project_id) ? $answer : self::can($user_id, $action, (int) $fund->ql_project_id);
    }
    
    public static function list_funds($ids, $user_id) {
        global $wpdb;
        
        $linked = $wpdb->get_results("SELECT id, ql_project_id FROM {$wpdb->prefix}gc_projetos WHERE ql_project_id IS NOT NULL");
        $ids = array_diff(array_map('intval', $ids), array_map('intval', array_column($linked, 'id')));
        foreach ($linked as $fund) {
            if (self::can($user_id, 'ver', (int) $fund->ql_project_id)) {
                $ids[] = (int) $fund->id;
            }
        }
        return array_values($ids);
    }
}

QL_Scope::init();
