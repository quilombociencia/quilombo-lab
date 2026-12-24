<?php
/**
 * Responsabilidades: quais instâncias respondem por quê, no coletivo e em cada projeto, e quem responde até haver instância
 */

if (!defined('ABSPATH')) {
    exit;
}

$user_id = get_current_user_id();
$definitions = QL_Responsibility_System::RESPONSIBILITIES;

// Âmbito: 0 é o coletivo (Projeto do Coletivo). Sem escolha, quem não administra começa pelo projeto que criou
$projects = [];
$first = 0;
foreach ($GLOBALS['wpdb']->get_results("SELECT id, name FROM {$GLOBALS['wpdb']->prefix}ql_projects WHERE is_coletivo = 0 AND status <> 'archived' ORDER BY name") as $project) {
    if (QL_Project::current_user_can_view($project->id)) {
        $projects[(int) $project->id] = $project->name;
        if (!$first && !current_user_can('manage_options') && QL_Responsibility_System::get_initial_of($user_id, $project->id)) {
            $first = (int) $project->id;
        }
    }
}
$scope = isset($_GET['projeto']) ? QL_Responsibility_System::get_scope((int) $_GET['projeto']) : $first;
$scope = isset($projects[$scope]) ? $scope : 0;

$initial_people = QL_Responsibility_System::get_initial_people($scope);
$initial_keys = QL_Responsibility_System::get_initial_keys($scope);
$assignable = QL_Responsibility_System::get_assignable_keys($user_id, $scope);
$instances = QL_Responsibility_System::get_assignable_instances($scope);
$assemblies = QL_Responsibility_System::get_assemblies();
$types = QL_Instances::INSTANCE_TYPES;

$by_key = [];
$people = [];
// No projeto aparecem também as instâncias que respondem em todo o coletivo
foreach (array_merge(QL_Responsibility_System::get_active($scope), $scope ? QL_Responsibility_System::get_active() : []) as $item) {
    $by_key[$item->responsibility_key][] = $item;
    $people[$item->assignee_id] = $people[$item->assignee_id] ?? QL_Responsibility_System::get_people($item->assignee_id);
}

$instance_select = function($except = []) use ($instances, $types) {
    ?>
    <label><?php _e('Instância', 'quilombo-lab'); ?>
        <select name="instance_id" required>
            <option value=""><?php _e('Escolha', 'quilombo-lab'); ?></option>
            <?php foreach ($instances as $instance): if (in_array($instance->id, $except)) continue; ?>
            <option value="<?php echo (int) $instance->id; ?>"><?php echo esc_html($types[$instance->type]['label'] . ': ' . $instance->name); ?></option>
            <?php endforeach; ?>
        </select></label>
    <?php
};
$decision_fields = function() use ($assemblies) {
    ?>
    <label><?php _e('Decidida na assembleia', 'quilombo-lab'); ?>
        <select name="assembly_id">
            <option value=""><?php _e('Não registrada no sistema', 'quilombo-lab'); ?></option>
            <?php foreach ($assemblies as $assembly): ?>
            <option value="<?php echo (int) $assembly->id; ?>"><?php echo esc_html($assembly->name); ?></option>
            <?php endforeach; ?>
        </select></label>
    <label><?php _e('Até (vazio: tempo indeterminado)', 'quilombo-lab'); ?>
        <input type="date" name="expires_at" min="<?php echo esc_attr(current_time('Y-m-d')); ?>"></label>
    <label class="ql-resp-wide"><?php _e('Observações (obrigatórias se a assembleia não está registrada)', 'quilombo-lab'); ?>
        <textarea name="notes" rows="2"></textarea></label>
    <?php
};
$form_start = function($op, $id = 0) use ($scope) {
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ql-resp-form">
        <input type="hidden" name="action" value="ql_responsibility">
        <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>">
        <input type="hidden" name="id" value="<?php echo (int) $id; ?>">
        <input type="hidden" name="project_id" value="<?php echo (int) $scope; ?>">
        <?php wp_nonce_field('ql_responsibility');
};
$ways = [
    'transferred' => __('Transferida', 'quilombo-lab'),
    'declined' => __('Declinada', 'quilombo-lab'),
    'ended' => __('Encerrada', 'quilombo-lab'),
    'active' => __('Fim do prazo ou da instância', 'quilombo-lab')
];
$message = get_transient('ql_responsibility_' . $user_id);
delete_transient('ql_responsibility_' . $user_id);
?>
<div class="wrap ql-resp">
    <h1><?php _e('Gerenciamento de Responsabilidades', 'quilombo-lab'); ?></h1>
    <?php if ($message): ?>
    <div class="notice notice-<?php echo esc_attr($message[0]); ?>"><p><?php echo esc_html($message[1]); ?></p></div>
    <?php endif; ?>
    <p><?php _e('Responsabilidades são de instâncias (círculos, núcleos e assembleias). Dentro da instância, elas se dividem pelos papéis: exerce a responsabilidade quem participa da instância e tem o papel de mesmo nome.', 'quilombo-lab'); ?></p>
    <p><?php _e('Até uma instância assumir, cada responsabilidade fica com quem criou a trilha ou o projeto e, no coletivo, com a administração do site.', 'quilombo-lab'); ?></p>

    <form method="get" class="ql-resp-form">
        <input type="hidden" name="page" value="quilombo-lab-responsibilities">
        <label><?php _e('Responsabilidades de', 'quilombo-lab'); ?>
            <select name="projeto" onchange="this.form.submit()">
                <option value="0"><?php _e('Coletivo (valem em todos os projetos)', 'quilombo-lab'); ?></option>
                <?php foreach ($projects as $id => $name): ?>
                <option value="<?php echo (int) $id; ?>" <?php selected($scope, $id); ?>><?php echo esc_html(sprintf(__('Projeto: %s', 'quilombo-lab'), $name)); ?></option>
                <?php endforeach; ?>
            </select></label>
        <noscript><button class="button"><?php _e('Ver', 'quilombo-lab'); ?></button></noscript>
    </form>

    <?php if ($initial_keys): ?>
    <div class="notice notice-info inline"><p><?php
        echo esc_html(sprintf(__('Respondem inicialmente: %1$s. Ainda estão com essas pessoas: %2$s.', 'quilombo-lab'),
            implode(', ', array_column($initial_people, 'name')) ?: '—',
            implode(', ', array_map(function($key) use ($definitions) { return $definitions[$key]['label']; }, $initial_keys))));
        if (!$instances) {
            echo ' ' . esc_html($scope
                ? __('Quando o projeto tiver a primeira instância, elas poderão ser passadas a ela, uma a uma ou todas de uma vez. Os círculos vêm dos grupos da trilha no Moodle.', 'quilombo-lab')
                : __('Quando houver a primeira instância, elas poderão ser passadas a ela, uma a uma ou todas de uma vez.', 'quilombo-lab'));
        }
    ?></p></div>
    <?php endif; ?>

    <?php if ($assignable && $instances): $to_pass = array_intersect($initial_keys, $assignable); ?>
    <details class="ql-resp-card" <?php if ($to_pass) echo 'open'; ?>>
        <summary><strong><?php _e('Atribuir responsabilidades a uma instância', 'quilombo-lab'); ?></strong></summary>
        <?php $form_start('assign'); ?>
            <label><?php _e('Responsabilidade', 'quilombo-lab'); ?>
                <select name="responsibility_key" required>
                    <option value=""><?php _e('Escolha', 'quilombo-lab'); ?></option>
                    <?php if (count($to_pass) > 1): ?>
                    <option value="all"><?php echo esc_html(sprintf(__('Todas as que ainda não têm instância (%d)', 'quilombo-lab'), count($to_pass))); ?></option>
                    <?php endif; ?>
                    <?php foreach (array_intersect_key($definitions, array_flip($assignable)) as $key => $definition): ?>
                    <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($definition['label']); ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php $instance_select(); $decision_fields(); ?>
            <p class="ql-resp-wide description"><?php _e('Antes, confira se alguém da instância tem o papel de mesmo nome: ao passar a responsabilidade, quem a exercia inicialmente deixa de exercê-la.', 'quilombo-lab'); ?></p>
            <button class="button button-primary"><?php _e('Atribuir', 'quilombo-lab'); ?></button>
        </form>
    </details>
    <?php endif; ?>

    <div class="ql-resp-grid">
    <?php foreach ($definitions as $key => $definition): $holders = $by_key[$key] ?? []; ?>
        <section class="ql-resp-card" style="border-left:4px solid <?php echo esc_attr($definition['color']); ?>">
            <h2><span class="dashicons <?php echo esc_attr($definition['icon']); ?>"></span> <?php echo esc_html($definition['label']); ?></h2>
            <p><?php echo esc_html($definition['description']); ?></p>
            <details>
                <summary><?php _e('Tarefas e ações', 'quilombo-lab'); ?></summary>
                <p><?php echo esc_html(implode(', ', $definition['tasks'])); ?></p>
                <p><?php echo esc_html(implode(', ', $definition['actions'])); ?></p>
            </details>

            <?php if (in_array($key, $initial_keys, true)): ?>
            <p class="ql-resp-holder"><strong><?php echo esc_html(implode(', ', array_column($initial_people, 'name')) ?: '—'); ?></strong><br>
                <?php _e('Inicialmente, até uma instância assumir.', 'quilombo-lab'); ?></p>
            <?php endif; ?>
            <?php foreach ($holders as $item):
                $exercising = array_filter($people[$item->assignee_id], function($person) use ($key) {
                    return in_array($key, $person->roles, true);
                });
            ?>
            <div class="ql-resp-holder">
                <p><strong><?php echo esc_html($types[$item->instance_type]['label'] . ': ' . $item->instance_name); ?></strong><?php if ($scope && $item->context_type === 'global') echo ' ' . esc_html__('(em todo o coletivo)', 'quilombo-lab'); ?><br>
                    <?php printf(esc_html__('Desde %s', 'quilombo-lab'), esc_html(mysql2date('d/m/Y', $item->assigned_at)));
                    echo ', ' . esc_html($item->expires_at ? sprintf(__('até %s', 'quilombo-lab'), mysql2date('d/m/Y', $item->expires_at)) : __('por tempo indeterminado', 'quilombo-lab'));
                    if ($item->assembly_name) echo '. ' . esc_html(sprintf(__('Decidida em: %s', 'quilombo-lab'), $item->assembly_name)); ?></p>
                <?php if ($item->notes): ?><p><?php echo nl2br(esc_html($item->notes)); ?></p><?php endif; ?>
                <p><?php if ($exercising) {
                    echo esc_html(__('Quem exerce:', 'quilombo-lab') . ' ' . implode(', ', array_column($exercising, 'name')));
                } else {
                    echo '<span class="ql-resp-none">' . esc_html(sprintf(__('Ninguém dessa instância tem o papel de %s, então a responsabilidade não está sendo exercida.', 'quilombo-lab'), $definition['label'])) . '</span>';
                } ?></p>
                <?php if (($scope && $item->context_type === 'global') === false && QL_Responsibility_System::can_release($user_id, $item)): ?>
                <details>
                    <summary><?php _e('Transferir ou declinar', 'quilombo-lab'); ?></summary>
                    <?php $form_start('transfer', $item->id); $instance_select([$item->assignee_id]); $decision_fields(); ?>
                        <button class="button"><?php _e('Transferir', 'quilombo-lab'); ?></button>
                    </form>
                    <?php $form_start('decline', $item->id); ?>
                        <label class="ql-resp-wide"><?php _e('Motivo para deixar a responsabilidade', 'quilombo-lab'); ?> <textarea name="notes" rows="2" required></textarea></label>
                        <button class="button"><?php _e('Declinar', 'quilombo-lab'); ?></button>
                    </form>
                </details>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    </div>

    <?php if ($history = QL_Responsibility_System::get_history($scope)): ?>
    <h2><?php _e('Histórico', 'quilombo-lab'); ?></h2>
    <div style="overflow-x:auto">
    <table class="wp-list-table widefat striped">
        <thead><tr><th><?php _e('Responsabilidade', 'quilombo-lab'); ?></th><th><?php _e('Com quem esteve', 'quilombo-lab'); ?></th><th><?php _e('De', 'quilombo-lab'); ?></th><th><?php _e('Até', 'quilombo-lab'); ?></th><th><?php _e('Como terminou', 'quilombo-lab'); ?></th><th><?php _e('Observações', 'quilombo-lab'); ?></th></tr></thead>
        <tbody>
        <?php foreach ($history as $item): $end = $item->ended_at ?: $item->expires_at; ?>
        <tr><td><?php echo esc_html($definitions[$item->responsibility_key]['label'] ?? $item->responsibility_key); ?></td>
            <td><?php echo esc_html($item->instance_name ?: '—'); ?></td>
            <td><?php echo esc_html(mysql2date('d/m/Y', $item->assigned_at)); ?></td>
            <td><?php echo esc_html($end ? mysql2date('d/m/Y', $end) : '—'); ?></td>
            <td><?php echo esc_html($ways[$item->status] ?? $item->status); ?></td>
            <td><?php echo nl2br(esc_html($item->notes)); ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>
<style>
.ql-resp-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 380px), 1fr)); gap: 16px; margin: 16px 0; align-items: start; }
.ql-resp-card { background: #fff; border: 1px solid #c3c4c7; border-radius: 6px; padding: 14px 18px; }
.ql-resp-card h2 { margin: 0 0 8px; }
.ql-resp summary { cursor: pointer; }
.ql-resp-holder { border-top: 1px solid #dcdcde; margin-top: 12px; }
.ql-resp .notice.inline { margin: 12px 0; }
.ql-resp-none { color: #8a4b00; }
.ql-resp-form { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin: 12px 0; }
.ql-resp-form label { display: flex; flex-direction: column; gap: 4px; }
.ql-resp-form select { max-width: 100%; }
.ql-resp-wide { flex: 1 1 100%; }
</style>
