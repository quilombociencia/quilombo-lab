<?php
/**
 * Documentação: o que fazer, formulário e cada registro. Recebe $view (list, form ou item), $item, $message e $user_id
 */

if (!defined('ABSPATH')) {
    exit;
}

$forms = QL_Documentation_Forms::get_labels();
$types = QL_Documentation_Forms::get_types();
$statuses = QL_Documentation::get_status_labels();
$badge = ['submitted' => 'open', 'changes' => 'under_review', 'approved' => 'approved', 'vetoed' => 'rejected'];
$describe = fn($item) => $forms[$item->form] . ' · ' . $types[$item->trail_type][0];
$show_status = function($item) use ($statuses, $badge) {
    printf('<span class="ql-part-status ql-part-status-%s">%s</span>', esc_attr($badge[$item->status] ?? 'draft'), esc_html($statuses[$item->status]));
};
$date = fn($utc) => $utc ? get_date_from_gmt($utc, 'd/m/Y H:i') : '—';
?>
<div class="wrap ql-part">
    <h1><?php _e('Documentação', 'quilombo-lab'); ?></h1>
    <hr class="wp-header-end">
    <?php if ($message['text']): ?>
    <p class="ql-part-message ql-part-<?php echo esc_attr($message['type']); ?>" role="<?php echo $message['type'] === 'error' ? 'alert' : 'status'; ?>"><?php echo esc_html($message['text']); ?></p>
    <?php endif; ?>
    <?php if ($view !== 'list'): ?>
    <p><a href="<?php echo esc_url(QL_Documentation::get_url()); ?>">← <?php _e('Documentação', 'quilombo-lab'); ?></a></p>
    <?php endif; ?>

<?php if ($view === 'form'):
    $answers = $message['draft'] ?: $item->answers; ?>
    <div class="ql-part-card">
        <h2><?php echo esc_html($describe($item) . ($item->form === QL_Documentation_Forms::SUBMISSION ? ': ' . $item->title : '')); ?></h2>
        <?php if ($item->id && $item->status === QL_Documentation::CHANGES): $last = end($item->history); ?>
        <p class="ql-part-note"><strong><?php _e('Ajustes pedidos:', 'quilombo-lab'); ?></strong><br><?php echo nl2br(esc_html($last['note'])); ?></p>
        <?php endif; ?>
        <p><?php _e('Os campos com * são obrigatórios para enviar. Você pode guardar o rascunho e continuar depois. Só você vê o rascunho.', 'quilombo-lab'); ?></p>
        <?php QL_Documentation::open_form('', $item->id);
        if (!$item->id): ?>
            <input type="hidden" name="form" value="<?php echo esc_attr($item->form); ?>">
            <input type="hidden" name="type" value="<?php echo esc_attr($item->trail_type); ?>">
            <input type="hidden" name="project_id" value="<?php echo (int) $item->project_id; ?>">
        <?php endif;
        foreach (QL_Documentation_Forms::get_sections($item->form, $item->trail_type) as $section => $fields): ?>
            <h3><?php echo esc_html($section); ?></h3>
            <?php foreach ($fields as $key => $field):
                $name = 'answers[' . $key . ']';
                $id = 'ql-doc-' . $key;
                $value = $answers[$key] ?? ($field['type'] === 'checklist' ? [] : '');
                $required = !empty($field['required']);
                $help = $field['help'] !== '' ? $id . '-ajuda' : '';
                $attributes = 'id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"' . ($required ? ' required' : '') . ($help ? ' aria-describedby="' . esc_attr($help) . '"' : '');
                if ($field['type'] === 'checklist'): ?>
            <fieldset <?php echo $help ? 'aria-describedby="' . esc_attr($help) . '"' : ''; ?>>
                <legend><?php echo esc_html($field['label']); ?></legend>
                <?php if ($help): ?><p class="description" id="<?php echo esc_attr($help); ?>"><?php echo esc_html($field['help']); ?></p><?php endif; ?>
                <?php foreach ($field['options'] as $option => $label): ?>
                <label class="ql-part-option"><input type="checkbox" name="<?php echo esc_attr($name); ?>[]" value="<?php echo esc_attr($option); ?>" <?php checked(in_array($option, (array) $value, true)); ?>> <span><?php echo esc_html($label); ?></span></label>
                <?php endforeach; ?>
            </fieldset>
                <?php continue; endif; ?>
            <div class="ql-part-field">
                <label for="<?php echo esc_attr($id); ?>"><strong><?php echo esc_html($field['label']) . ($required ? ' *' : ''); ?></strong></label>
                <?php if ($help): ?><p class="description" id="<?php echo esc_attr($help); ?>"><?php echo esc_html($field['help']); ?></p><?php endif; ?>
                <?php if ($field['type'] === 'select'): ?>
                <select <?php echo $attributes; ?>>
                    <option value=""><?php _e('Escolha', 'quilombo-lab'); ?></option>
                    <?php foreach ($field['options'] as $option => $label): ?>
                    <option value="<?php echo esc_attr($option); ?>" <?php selected($value, $option); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php elseif ($field['type'] === 'text'): ?>
                <input type="text" maxlength="<?php echo (int) QL_Documentation_Forms::TEXT_LENGTH; ?>" value="<?php echo esc_attr($value); ?>" <?php echo $attributes; ?>>
                <?php else: ?>
                <textarea rows="4" maxlength="<?php echo (int) QL_Documentation_Forms::TEXTAREA_LENGTH; ?>" <?php echo $attributes; ?>><?php echo "\n" . esc_textarea($value); ?></textarea>
                <?php endif; ?>
            </div>
            <?php endforeach;
        endforeach; ?>
            <p class="description"><?php _e('Depois de enviado, o formulário é lido por quem avalia e, se for aprovado, por quem participa do projeto.', 'quilombo-lab'); ?></p>
            <p class="ql-part-actions">
                <button class="button" name="op" value="draft" formnovalidate><?php _e('Guardar rascunho', 'quilombo-lab'); ?></button>
                <button class="button button-primary" name="op" value="send"><?php _e('Enviar para avaliação', 'quilombo-lab'); ?></button>
            </p>
        </form>
    </div>

<?php elseif ($view === 'item'): ?>
    <article class="ql-part-card">
        <h2><?php echo esc_html($item->title); ?></h2>
        <p><?php $show_status($item); ?> <span class="ql-part-meta"><?php echo esc_html($describe($item) . ' · ' . QL_Documentation::get_name($item->author_id)); ?></span></p>

        <?php if (QL_Documentation::is_pending($item)): ?>
        <div class="ql-part-note">
            <p><?php echo $item->form === QL_Documentation_Forms::REQUEST
                ? esc_html__('Aprovado, mas a trilha ainda não foi criada no Moodle ou o projeto ainda não chegou ao Laboratório.', 'quilombo-lab')
                : esc_html__('Aprovado, mas a trilha ainda não foi publicada no Moodle.', 'quilombo-lab');
            echo ' ' . (QL_Moodle_Push::is_enabled() ? esc_html__('O Laboratório tenta de novo a cada sincronização.', 'quilombo-lab') : esc_html__('O envio ao Moodle está desligado: a etapa fica à espera.', 'quilombo-lab')); ?></p>
            <?php if (QL_Documentation::is_reviewer($user_id)): QL_Documentation::open_form('finish', $item->id); ?>
                <p><button class="button"><?php _e('Tentar agora', 'quilombo-lab'); ?></button></p>
            </form>
            <?php endif; ?>
        </div>
        <?php elseif ($item->status === QL_Documentation::APPROVED && $item->project_id && QL_Project::current_user_can_view($item->project_id)): ?>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=quilombo-lab-project-boards&project_id=' . $item->project_id)); ?>"><?php _e('Abrir o projeto', 'quilombo-lab'); ?></a></p>
        <?php endif; ?>

        <?php foreach (QL_Documentation_Forms::get_sections($item->form, $item->trail_type) as $section => $fields): ?>
        <h3><?php echo esc_html($section); ?></h3>
        <dl class="ql-part-answers">
            <?php foreach ($fields as $key => $field):
                $value = $item->answers[$key] ?? ''; ?>
            <dt><?php echo esc_html($field['label']); ?></dt>
            <dd><?php if ($field['type'] === 'checklist'): ?>
                <ul>
                    <?php foreach ($field['options'] as $option => $label): $done = in_array($option, (array) $value, true); ?>
                    <li><?php echo '<strong>' . ($done ? esc_html__('Sim', 'quilombo-lab') : esc_html__('Não', 'quilombo-lab')) . '</strong> · ' . esc_html($label); ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php else:
                    $value = $field['type'] === 'select' ? ($field['options'][$value] ?? '') : $value;
                    echo $value === '' ? '<span class="ql-part-meta">' . esc_html__('Não informado', 'quilombo-lab') . '</span>' : nl2br(esc_html($value));
                endif; ?></dd>
            <?php endforeach; ?>
        </dl>
        <?php endforeach; ?>

        <?php if ($item->history): ?>
        <h3><?php _e('Histórico', 'quilombo-lab'); ?></h3>
        <ul>
            <?php foreach ($item->history as $event): ?>
            <li><?php echo esc_html(wp_date('d/m/Y H:i', $event['time']) . ' · ' . ($event['event'] === QL_Documentation::SUBMITTED ? __('Enviado', 'quilombo-lab') : $statuses[$event['event']]) . ' · ' . QL_Documentation::get_name($event['user']));
                echo $event['note'] !== '' ? '<br>' . nl2br(esc_html($event['note'])) : ''; ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <?php if (QL_Documentation::can_review($item, $user_id)):
            $decisions = [
                QL_Documentation::APPROVED => [__('Aprovar', 'quilombo-lab'), $item->form === QL_Documentation_Forms::REQUEST
                    ? __('A trilha é criada na Escola, ainda oculta, com quem pediu como guia.', 'quilombo-lab')
                    : __('A trilha fica visível na Escola e o projeto é publicado no Laboratório.', 'quilombo-lab')],
                QL_Documentation::CHANGES => [__('Devolver para ajustes', 'quilombo-lab'), __('Quem enviou pode mudar e enviar de novo.', 'quilombo-lab')],
                QL_Documentation::VETOED => [__('Vetar', 'quilombo-lab'), __('Encerra este formulário.', 'quilombo-lab')]
            ]; ?>
        <h3><?php _e('Sua avaliação', 'quilombo-lab'); ?></h3>
        <?php QL_Documentation::open_form('review', $item->id); ?>
            <fieldset>
                <legend><?php _e('Decisão', 'quilombo-lab'); ?></legend>
                <?php foreach ($decisions as $key => [$label, $help]): ?>
                <label class="ql-part-option"><input type="radio" name="decision" value="<?php echo esc_attr($key); ?>" required <?php checked($message['draft']['decision'] ?? '', $key); ?>>
                    <span><strong><?php echo esc_html($label); ?></strong><br><small><?php echo esc_html($help); ?></small></span></label>
                <?php endforeach; ?>
            </fieldset>
            <label><?php _e('Comentário (obrigatório para devolver ou vetar)', 'quilombo-lab'); ?>
                <textarea name="note" rows="4"><?php echo "\n" . esc_textarea($message['draft']['note'] ?? ''); ?></textarea></label>
            <p><button class="button button-primary"><?php _e('Registrar a avaliação', 'quilombo-lab'); ?></button></p>
        </form>
        <?php elseif ($item->status === QL_Documentation::SUBMITTED && $item->author_id === $user_id): ?>
        <p class="ql-part-note"><?php _e('À espera de avaliação. Você será avisado do resultado.', 'quilombo-lab'); ?></p>
        <?php endif; ?>

        <?php if ($item->author_id === $user_id && in_array($item->status, QL_Documentation::OPEN, true)): ?>
        <div class="ql-part-actions">
            <?php if (QL_Documentation::can_edit($item, $user_id)): ?>
            <p><a class="button button-primary" href="<?php echo esc_url(QL_Documentation::get_url(['editar' => $item->id])); ?>"><?php _e('Continuar a preencher', 'quilombo-lab'); ?></a></p>
            <?php endif; ?>
            <?php QL_Documentation::open_form('withdraw', $item->id); ?>
                <p><button class="button"><?php _e('Retirar', 'quilombo-lab'); ?></button></p>
            </form>
        </div>
        <?php endif; ?>
    </article>

<?php else:
    $is_reviewer = QL_Documentation::is_reviewer($user_id);
    $received = $is_reviewer ? QL_Documentation::get_received() : [];
    $mine = QL_Documentation::get_mine($user_id);
    $submittable = QL_Documentation::get_submittable($user_id);
    $table = function($items, $with_author) use ($describe, $show_status, $date) { ?>
        <table class="wp-list-table widefat striped">
            <thead><tr>
                <th scope="col"><?php _e('Trilha', 'quilombo-lab'); ?></th>
                <th scope="col"><?php _e('Formulário', 'quilombo-lab'); ?></th>
                <th scope="col"><?php _e('Situação', 'quilombo-lab'); ?></th>
                <?php if ($with_author): ?><th scope="col"><?php _e('Enviado por', 'quilombo-lab'); ?></th><?php endif; ?>
                <th scope="col"><?php _e('Última mudança', 'quilombo-lab'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($items as $row): ?>
                <tr>
                    <td><a href="<?php echo esc_url(QL_Documentation::get_url(['ver' => $row->id])); ?>"><strong><?php echo esc_html($row->title); ?></strong></a></td>
                    <td><?php echo esc_html($describe($row)); ?></td>
                    <td><?php $show_status($row); ?></td>
                    <?php if ($with_author): ?><td><?php echo esc_html(QL_Documentation::get_name($row->author_id)); ?></td><?php endif; ?>
                    <td><?php echo esc_html($date($row->updated_at)); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php };
    if ($is_reviewer):
        $waiting = array_filter($received, fn($row) => $row->status === QL_Documentation::SUBMITTED);
        $others = array_filter($received, fn($row) => $row->status !== QL_Documentation::SUBMITTED); ?>
    <h2><?php _e('Para avaliar', 'quilombo-lab'); ?></h2>
    <?php if ($waiting) { $table($waiting, true); } else { echo '<p>' . esc_html__('Nada à espera de avaliação.', 'quilombo-lab') . '</p>'; } ?>
    <?php endif; ?>

    <h2><?php _e('Pedir a criação de uma trilha', 'quilombo-lab'); ?></h2>
    <p><?php _e('Qualquer pessoa cadastrada pode propor. Orientação, Documentação ou Gestão do coletivo avaliam. Se for aprovada, a trilha é criada na Escola e você passa a ser guia dela.', 'quilombo-lab'); ?></p>
    <ul class="ql-part-choices">
        <?php foreach ($types as $type => [$label, $help]): ?>
        <li><a class="button" href="<?php echo esc_url(QL_Documentation::get_url(['novo' => QL_Documentation_Forms::REQUEST, 'tipo' => $type])); ?>"><?php echo esc_html(sprintf(__('Trilha de %s', 'quilombo-lab'), mb_strtolower($label))); ?></a>
            <span><?php echo esc_html($help); ?></span></li>
        <?php endforeach; ?>
    </ul>

    <h2><?php _e('Submeter uma trilha', 'quilombo-lab'); ?></h2>
    <p><?php _e('Com a trilha montada, quem a guia envia para avaliação. Se for aprovada, ela fica visível na Escola e o projeto é publicado no Laboratório.', 'quilombo-lab'); ?></p>
    <?php if ($submittable): ?>
    <ul class="ql-part-choices">
        <?php foreach ($submittable as $project): ?>
        <li><a class="button" href="<?php echo esc_url(QL_Documentation::get_url(['novo' => QL_Documentation_Forms::SUBMISSION, 'projeto' => $project->id])); ?>"><?php echo esc_html($project->name); ?></a>
            <span><?php echo esc_html($types[$project->type][0]); ?></span></li>
        <?php endforeach; ?>
    </ul>
    <?php else: ?>
    <p><?php _e('Você não guia nenhuma trilha à espera de submissão.', 'quilombo-lab'); ?></p>
    <?php endif; ?>

    <h2><?php _e('Seus formulários', 'quilombo-lab'); ?></h2>
    <?php if ($mine) { $table($mine, false); } else { echo '<p>' . esc_html__('Você ainda não preencheu nenhum.', 'quilombo-lab') . '</p>'; } ?>

    <?php if ($is_reviewer && $others): ?>
    <h2><?php _e('Já avaliados ou devolvidos', 'quilombo-lab'); ?></h2>
    <?php $table($others, true); ?>
    <?php endif; ?>
<?php endif; ?>
</div>
