<?php
/**
 * Ações, subtarefas e horas de uma tarefa. Variáveis vêm de QL_Work::render_panel()
 */

if (!defined('ABSPATH')) {
    exit;
}

$hours = function($value) {
    return QL_Work::format_time($value * 3600);
};
$pending = array_filter($actions, function($action) {
    return !$action->done;
});
$is_mine = (int) $task->assigned_user_id === get_current_user_id();
$percent = $estimated > 0 ? min(100, round($actual / $estimated * 100)) : 0;
$by_hours = $task->hourly_rate * $task->actual_hours;

// Campos iguais ao parar o cronômetro e ao lançar diretamente
$record_fields = function($time) use ($pending, $task) {
    ?>
    <label><?php _e('Tempo trabalhado', 'quilombo-lab'); ?>
        <input type="text" name="time" value="<?php echo esc_attr($time); ?>" placeholder="1:30" size="7" required></label>
    <label><?php _e('Este trabalho foi', 'quilombo-lab'); ?> <?php echo QL_Work::render_type_select($task->work_type); ?></label>
    <?php if ($pending): ?>
    <fieldset class="ql-work-wide">
        <legend><?php _e('Ações concluídas', 'quilombo-lab'); ?></legend>
        <?php foreach ($pending as $action): ?>
        <label class="ql-work-check"><input type="checkbox" name="actions[]" value="<?php echo (int) $action->id; ?>"> <?php echo esc_html($action->title); ?></label>
        <?php endforeach; ?>
    </fieldset>
    <?php endif; ?>
    <label class="ql-work-wide"><?php echo $pending ? esc_html__('Descrição das ações realizadas (opcional se marcou alguma acima)', 'quilombo-lab') : esc_html__('Descrição das ações realizadas', 'quilombo-lab'); ?>
        <textarea name="description" rows="2" <?php if (!$pending) echo 'required'; ?>></textarea></label>
    <?php
};
?>
<div class="ql-work" data-task-id="<?php echo (int) $task->id; ?>">
    <div class="ql-work-message" role="alert" hidden></div>
    
    <?php do_action('ql_task_panel_start', $task); ?>
    
    <section>
        <h3><?php _e('Tempo', 'quilombo-lab'); ?></h3>
        <p class="ql-work-numbers">
            <span><?php _e('Estimado', 'quilombo-lab'); ?> <strong><?php echo $estimated > 0 ? $hours($estimated) : '—'; ?></strong></span>
            <span><?php _e('Efetivo', 'quilombo-lab'); ?> <strong><?php echo $hours($actual); ?></strong></span>
            <?php if ($estimated > 0): ?>
            <span class="<?php echo $actual > $estimated ? 'is-over' : ''; ?>"><?php echo $actual > $estimated
                ? sprintf(__('%s além do estimado', 'quilombo-lab'), $hours($actual - $estimated))
                : sprintf(__('%s restantes', 'quilombo-lab'), $hours($estimated - $actual)); ?></span>
            <?php endif; ?>
            <?php if ($subtasks): ?><small><?php _e('com as subtarefas', 'quilombo-lab'); ?></small><?php endif; ?>
        </p>
        <?php if ($estimated > 0): ?>
        <div class="ql-work-bar <?php echo $actual > $estimated ? 'is-over' : ''; ?>"><i style="width:<?php echo $percent; ?>%"></i></div>
        <?php endif; ?>
        
        <?php if ($open): ?>
        <div class="ql-work-timer">
            <?php echo QL_Work::render_clock($open); ?>
            <?php if (!$finishing): ?>
                <?php if ($open->status === 'running'): ?>
                <button type="button" class="button" data-work="pause"><?php _e('⏸ Pausar', 'quilombo-lab'); ?></button>
                <?php elseif ($can_work && !$is_done): ?>
                <button type="button" class="button button-primary" data-work="start"><?php _e('▶ Continuar', 'quilombo-lab'); ?></button>
                <?php endif; ?>
                <button type="button" class="button" data-work="stop"><?php _e('⏹ Parar e registrar', 'quilombo-lab'); ?></button>
            <?php endif; ?>
            <?php if (QL_Work::get_elapsed($open) > QL_Work::LONG_SECONDS): ?>
            <p class="ql-work-note"><?php _e('O cronômetro passou de 10 horas. Se ficou ligado sem querer, corrija o tempo ao registrar.', 'quilombo-lab'); ?></p>
            <?php endif; ?>
        </div>
        <?php if ($finishing): ?>
        <form class="ql-work-form" data-work="finish">
            <?php $record_fields(QL_Work::format_time(max(60, $open->seconds))); ?>
            <p class="ql-work-wide">
                <button class="button button-primary"><?php _e('Registrar horas', 'quilombo-lab'); ?></button>
                <?php if ($can_work && !$is_done): ?><button type="button" class="button" data-work="start"><?php _e('Voltar a contar', 'quilombo-lab'); ?></button><?php endif; ?>
                <button type="button" class="button-link ql-work-danger" data-work="discard" data-confirm="<?php esc_attr_e('Descartar o tempo contado, sem registrar?', 'quilombo-lab'); ?>"><?php _e('Descartar', 'quilombo-lab'); ?></button>
            </p>
        </form>
        <?php endif; ?>
        <?php elseif ($can_work && !$is_done): ?>
        <p><button type="button" class="button button-primary" data-work="start"><?php _e('▶ Iniciar', 'quilombo-lab'); ?></button>
            <span class="ql-work-note"><?php _e('Se outra tarefa sua estiver contando, ela é pausada.', 'quilombo-lab'); ?></span></p>
        <?php endif; ?>
        
        <?php if ($can_work): ?>
        <details>
            <summary><?php _e('Lançar horas diretamente', 'quilombo-lab'); ?></summary>
            <form class="ql-work-form" data-work="add_entry">
                <label><?php _e('Dia', 'quilombo-lab'); ?> <input type="date" name="work_date" value="<?php echo current_time('Y-m-d'); ?>" max="<?php echo current_time('Y-m-d'); ?>" required></label>
                <?php $record_fields(''); ?>
                <p class="ql-work-wide"><button class="button button-primary"><?php _e('Lançar horas', 'quilombo-lab'); ?></button></p>
            </form>
        </details>
        <?php endif; ?>
        
        <?php if ($task->work_type === 'direct' && $task->labor_basis === 'hour' && $task->actual_hours > 0 && abs($by_hours - $task->labor_cost) >= 0.01): ?>
        <p class="ql-work-note">
            <?php printf(
                esc_html__('Remuneração prevista: %1$s. Pelas horas efetivas desta tarefa: %2$s.', 'quilombo-lab'),
                esc_html('R$ ' . number_format($task->labor_cost, 2, ',', '.')),
                esc_html('R$ ' . number_format($by_hours, 2, ',', '.'))
            ); ?>
            <?php if ($can_edit): ?><button type="button" class="button button-small" data-work="adjust_cost"><?php _e('Ajustar a previsão às horas efetivas', 'quilombo-lab'); ?></button><?php endif; ?>
        </p>
        <?php endif; ?>
    </section>
    
    <section>
        <h3><?php _e('Ações', 'quilombo-lab'); ?> <?php if ($actions): ?><small><?php printf(__('%1$d de %2$d feitas', 'quilombo-lab'), count($actions) - count($pending), count($actions)); ?></small><?php endif; ?></h3>
        <?php if ($actions): ?>
        <<?php echo $task->actions_sequential ? 'ol' : 'ul'; ?> class="ql-work-actions">
            <?php foreach ($actions as $action): ?>
            <li>
                <label class="ql-work-check"><input type="checkbox" data-work="toggle_action" data-action-id="<?php echo (int) $action->id; ?>" <?php checked($action->done); disabled(!$can_work); ?>>
                    <span class="<?php echo $action->done ? 'is-done' : ''; ?>"><?php echo esc_html($action->title); ?></span></label>
                <?php if ($action->done): ?><small><?php echo esc_html($action->done_by_name . ', ' . mysql2date('d/m/Y', $action->done_at)); ?></small>
                <?php elseif ($can_work): ?><button type="button" class="button-link ql-work-danger" data-work="delete_action" data-action-id="<?php echo (int) $action->id; ?>" aria-label="<?php echo esc_attr(sprintf(__('Excluir a ação %s', 'quilombo-lab'), $action->title)); ?>">×</button><?php endif; ?>
            </li>
            <?php endforeach; ?>
        </<?php echo $task->actions_sequential ? 'ol' : 'ul'; ?>>
        <?php else: ?>
        <p class="ql-work-note"><?php _e('Divida a tarefa nas ações necessárias. Ações não são atribuídas: quem faz, marca.', 'quilombo-lab'); ?></p>
        <?php endif; ?>
        <?php if ($can_work): ?>
        <form class="ql-work-line" data-work="add_action">
            <input type="text" name="title" maxlength="255" placeholder="<?php esc_attr_e('Nova ação', 'quilombo-lab'); ?>" aria-label="<?php esc_attr_e('Nova ação', 'quilombo-lab'); ?>" required>
            <button class="button"><?php _e('Acrescentar', 'quilombo-lab'); ?></button>
        </form>
        <?php endif; ?>
        <?php if ($can_edit): ?>
        <label class="ql-work-check"><input type="checkbox" data-work="sequential" <?php checked($task->actions_sequential); ?>> <?php _e('As ações são feitas em sequência', 'quilombo-lab'); ?></label>
        <?php endif; ?>
    </section>
    
    <?php if (!$task->parent_task_id): ?>
    <section>
        <h3><?php _e('Subtarefas', 'quilombo-lab'); ?></h3>
        <?php if ($subtasks): ?>
        <table class="ql-work-table">
            <thead><tr><th><?php _e('Subtarefa', 'quilombo-lab'); ?></th><th><?php _e('Com quem está', 'quilombo-lab'); ?></th><th><?php _e('Estado', 'quilombo-lab'); ?></th><th class="is-number"><?php _e('Estimado', 'quilombo-lab'); ?></th><th class="is-number"><?php _e('Efetivo', 'quilombo-lab'); ?></th></tr></thead>
            <tbody>
            <?php foreach ($subtasks as $subtask): ?>
            <tr>
                <td><button type="button" class="button-link ql-task-edit-btn" data-task-id="<?php echo (int) $subtask->id; ?>"><?php echo esc_html($subtask->title); ?></button></td>
                <td><?php echo esc_html($subtask->assigned_user_name ?: ($subtask->assigned_instance_name ?: '—')); ?></td>
                <td><?php echo esc_html(QL_Work::get_status_label($subtask->status)); ?></td>
                <td class="is-number"><?php echo $subtask->estimated_hours > 0 ? $hours($subtask->estimated_hours) : '—'; ?></td>
                <td class="is-number"><?php echo $hours($subtask->actual_hours); ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <p class="ql-work-note"><?php _e('Uma subtarefa é uma tarefa dentro desta, com responsável, prazo, horas e custos próprios.', 'quilombo-lab'); ?></p>
        <?php endif; ?>
        <?php if ($can_work && current_user_can('edit_posts')): $assignees = QL_Work::get_assignees($task->project_id); ?>
        <form class="ql-work-line" data-work="add_subtask">
            <input type="text" name="title" maxlength="255" placeholder="<?php esc_attr_e('Nova subtarefa', 'quilombo-lab'); ?>" aria-label="<?php esc_attr_e('Nova subtarefa', 'quilombo-lab'); ?>" required>
            <select name="assignee" aria-label="<?php esc_attr_e('Com quem está', 'quilombo-lab'); ?>">
                <option value=""><?php _e('Sem responsável', 'quilombo-lab'); ?></option>
                <?php foreach (['people' => __('Pessoas', 'quilombo-lab'), 'instances' => __('Instâncias', 'quilombo-lab')] as $group => $label): if ($assignees[$group]): ?>
                <optgroup label="<?php echo esc_attr($label); ?>"><?php foreach ($assignees[$group] as $value => $name): ?><option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($name); ?></option><?php endforeach; ?></optgroup>
                <?php endif; endforeach; ?>
            </select>
            <input type="text" name="time" size="8" placeholder="<?php esc_attr_e('Horas', 'quilombo-lab'); ?>" aria-label="<?php esc_attr_e('Horas estimadas', 'quilombo-lab'); ?>">
            <button class="button"><?php _e('Acrescentar', 'quilombo-lab'); ?></button>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    
    <section>
        <h3><?php _e('Horas registradas', 'quilombo-lab'); ?></h3>
        <?php if (!$entries): ?>
        <p class="ql-work-note"><?php _e('Nenhuma hora registrada nesta tarefa.', 'quilombo-lab'); ?></p>
        <?php endif; ?>
        <?php foreach ($entries as $entry): ?>
        <div class="ql-work-entry">
            <p><strong><?php echo esc_html(QL_Work::format_time($entry->seconds)); ?></strong>
                <?php echo esc_html(mysql2date('d/m/Y', $entry->work_date) . ', ' . ($entry->user_name ?: __('Conta removida', 'quilombo-lab'))); ?>
                <small><?php echo esc_html(QL_Work::get_type_label($entry->work_type)); ?></small></p>
            <p><?php echo nl2br(esc_html($entry->description)); ?></p>
            <?php if (QL_Work::can_edit_entry($entry)): ?>
            <?php echo QL_Work::render_entry_form($entry); ?>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php if (count($entries) === 30): ?><p class="ql-work-note"><?php _e('Mostrando os 30 registros mais recentes. Os outros estão em Gestão Coletiva, Colaboração, Horas.', 'quilombo-lab'); ?></p><?php endif; ?>
    </section>
    
    <?php if ($can_edit && !$is_done): ?>
    <p>
        <?php if ($is_mine): ?>
        <button type="button" class="button" data-work="release"><?php _e('Deixar esta tarefa', 'quilombo-lab'); ?></button>
        <?php else: ?>
        <button type="button" class="button" data-work="take" <?php if ($task->assigned_user_id): ?>data-confirm="<?php echo esc_attr(sprintf(__('A tarefa está com %s. Assumir no lugar?', 'quilombo-lab'), $task->assigned_user_name)); ?>"<?php endif; ?>><?php _e('Assumir esta tarefa', 'quilombo-lab'); ?></button>
        <?php endif; ?>
    </p>
    <?php endif; ?>
    
    <?php do_action('ql_task_panel_end', $task, $can_work); ?>
</div>
