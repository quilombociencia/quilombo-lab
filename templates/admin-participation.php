<?php
/**
 * Participação no painel: lista, criação e cada consulta ou contestação. Recebe $type, $id e $item
 */

if (!defined('ABSPATH')) {
    exit;
}

$is_consultation = $type === 'consultation';
$tabs = ['consultation' => __('Consultas', 'quilombo-lab'), 'contestation' => __('Contestações', 'quilombo-lab')];
?>
<div class="wrap ql-part" id="ql-participacao">
    <h1><?php _e('Participação', 'quilombo-lab'); ?></h1>
    <hr class="wp-header-end">
    <nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e('Participação', 'quilombo-lab'); ?>">
        <?php foreach ($tabs as $key => $label): ?>
        <a href="<?php echo esc_url(QL_Participation::get_list_url($key)); ?>" class="nav-tab <?php echo $key === $type ? 'nav-tab-active' : ''; ?>" <?php echo $key === $type ? 'aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
        <?php endforeach; ?>
    </nav>

<?php if ($item): ?>
    <p><a href="<?php echo esc_url(QL_Participation::get_list_url($type)); ?>">← <?php echo esc_html($tabs[$type]); ?></a></p>
    <article class="ql-part-card">
        <h2><?php echo esc_html($item->title); ?></h2>
        <?php echo $this->render($type, $item); ?>
        <?php if (!empty($item->post_id) && get_post_status($item->post_id) === 'publish'): ?>
        <p><a href="<?php echo esc_url(get_permalink($item->post_id)); ?>"><?php _e('Ver a página pública', 'quilombo-lab'); ?></a></p>
        <?php endif; ?>
    </article>
<?php else:
    QL_Participation::render_message();
    if ($id): ?>
    <p class="ql-part-message ql-part-error" role="alert"><?php _e('Não encontrada, ou você não tem acesso a ela.', 'quilombo-lab'); ?></p>
    <?php endif; ?>

    <p><?php echo $is_consultation
        ? esc_html__('Antes de uma ação que afeta outras pessoas, consulte as instâncias delas. A consulta fica aberta até o prazo e só encerra antes se todas as pessoas apoiarem.', 'quilombo-lab')
        : esc_html__('Conteste uma ação já tomada que não seguiu os consensos, o combinado ou as melhores práticas. Quem responde por ela tem um prazo para responder. Se a resposta não resolver, as pessoas do projeto votam.', 'quilombo-lab'); ?></p>

    <?php if ($is_consultation && QL_Consultations::can_create(get_current_user_id())):
        $draft = QL_Participation::get_draft('create_consultation');
        $instances = QL_Consultations::get_consultable_instances(); ?>
    <details class="ql-part-card" <?php echo $draft ? 'open' : ''; ?>>
        <summary><strong><?php _e('Nova consulta', 'quilombo-lab'); ?></strong></summary>
        <?php QL_Participation::open_form('create_consultation'); ?>
            <label><?php _e('Título', 'quilombo-lab'); ?> <input type="text" name="title" maxlength="200" required value="<?php echo esc_attr($draft['title'] ?? ''); ?>"></label>
            <label><?php _e('Explique a situação', 'quilombo-lab'); ?> <textarea name="description" rows="4" required><?php echo esc_textarea($draft['description'] ?? ''); ?></textarea></label>
            <label><?php _e('O que você propõe', 'quilombo-lab'); ?> <textarea name="action_proposed" rows="3" required><?php echo esc_textarea($draft['action_proposed'] ?? ''); ?></textarea></label>
            <fieldset>
                <legend><?php _e('Instâncias consultadas', 'quilombo-lab'); ?></legend>
                <?php foreach ($instances as $instance): ?>
                <label class="ql-part-option"><input type="checkbox" name="instances[]" value="<?php echo (int) $instance->id; ?>" <?php checked(in_array((string) $instance->id, (array) ($draft['instances'] ?? []), true)); ?>>
                    <span><?php echo esc_html((QL_Instances::INSTANCE_TYPES[$instance->type]['label'] ?? '') . ': ' . $instance->name); ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <div class="ql-part-row">
                <label><?php _e('Para', 'quilombo-lab'); ?>
                    <select name="consultation_type">
                        <?php foreach (QL_Consultations::get_types() as $key => $label): ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($draft['consultation_type'] ?? '', $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <label><?php _e('Aberta até', 'quilombo-lab'); ?> <input type="date" name="end_date" required min="<?php echo esc_attr(current_time('Y-m-d')); ?>" value="<?php echo esc_attr($draft['end_date'] ?? current_datetime()->modify('+7 days')->format('Y-m-d')); ?>"></label>
                <label><?php _e('Participação mínima (%)', 'quilombo-lab'); ?> <input type="number" name="min_quorum" min="1" max="100" value="<?php echo esc_attr($draft['min_quorum'] ?? 50); ?>"></label>
                <label><?php _e('Apoio mínimo (%)', 'quilombo-lab'); ?> <input type="number" name="approval_threshold" min="1" max="100" value="<?php echo esc_attr($draft['approval_threshold'] ?? 60); ?>"></label>
            </div>
            <p class="description"><?php _e('A consulta é publicada no blog, para qualquer pessoa ler. Se alguma instância é de um projeto fechado, ela aparece só aqui, para quem é consultado.', 'quilombo-lab'); ?></p>
            <p><button class="button button-primary"><?php _e('Criar consulta', 'quilombo-lab'); ?></button></p>
        </form>
    </details>
    <?php elseif (!$is_consultation && ($options = QL_Contestations::get_target_options())):
        $draft = QL_Participation::get_draft('create_contestation'); ?>
    <details class="ql-part-card" <?php echo $draft ? 'open' : ''; ?>>
        <summary><strong><?php _e('Nova contestação', 'quilombo-lab'); ?></strong></summary>
        <p class="description"><?php _e('Para contestar um lançamento financeiro, use as contestações da Gestão Coletiva.', 'quilombo-lab'); ?></p>
        <?php QL_Participation::open_form('create_contestation'); ?>
            <label><?php _e('Título', 'quilombo-lab'); ?> <input type="text" name="title" maxlength="200" required value="<?php echo esc_attr($draft['title'] ?? ''); ?>"></label>
            <label><?php _e('Ação de quem', 'quilombo-lab'); ?>
                <select name="target" required>
                    <option value=""><?php _e('Escolha', 'quilombo-lab'); ?></option>
                    <?php foreach ($options as $group => $targets): ?>
                    <optgroup label="<?php echo esc_attr($group); ?>">
                        <?php foreach ($targets as $key => $label): ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($draft['target'] ?? '', $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endforeach; ?>
                </select></label>
            <label><?php _e('O que foi feito', 'quilombo-lab'); ?> <textarea name="target_description" rows="2" required><?php echo esc_textarea($draft['target_description'] ?? ''); ?></textarea></label>
            <div class="ql-part-row">
                <label><?php _e('Tipo de motivo', 'quilombo-lab'); ?>
                    <select name="contestation_type" required>
                        <option value=""><?php _e('Escolha', 'quilombo-lab'); ?></option>
                        <?php foreach (QL_Contestations::get_reasons() as $key => $label): ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($draft['contestation_type'] ?? '', $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <label><?php _e('Urgência (define os prazos)', 'quilombo-lab'); ?>
                    <select name="urgency_level">
                        <?php foreach (QL_Contestations::get_urgencies() as $key => $label): ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($draft['urgency_level'] ?? 'medium', $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select></label>
            </div>
            <label><?php _e('Por que você contesta', 'quilombo-lab'); ?> <textarea name="description" rows="4" required><?php echo esc_textarea($draft['description'] ?? ''); ?></textarea></label>
            <label><?php _e('Evidências: endereços ou documentos (opcional)', 'quilombo-lab'); ?> <textarea name="evidence" rows="2"><?php echo esc_textarea($draft['evidence'] ?? ''); ?></textarea></label>
            <label class="ql-part-option"><input type="checkbox" name="public" value="1" <?php checked(!$draft || !empty($draft['public'])); ?>>
                <span><?php _e('Publicar no blog, com o seu nome, para qualquer pessoa ler. Contestações de projetos fechados nunca são publicadas.', 'quilombo-lab'); ?></span></label>
            <p><button class="button button-primary"><?php _e('Criar contestação', 'quilombo-lab'); ?></button></p>
        </form>
    </details>
    <?php endif; ?>

    <?php
    $items = $is_consultation ? QL_Consultations::get_list() : QL_Contestations::get_list();
    if (!$items): ?>
    <p><?php echo $is_consultation ? esc_html__('Ainda não há consultas.', 'quilombo-lab') : esc_html__('Ainda não há contestações.', 'quilombo-lab'); ?></p>
    <?php else: ?>
    <table class="wp-list-table widefat striped">
        <thead><tr>
            <th scope="col"><?php _e('Título', 'quilombo-lab'); ?></th>
            <th scope="col"><?php _e('Situação', 'quilombo-lab'); ?></th>
            <th scope="col"><?php _e('Prazo', 'quilombo-lab'); ?></th>
            <th scope="col"><?php _e('Para você', 'quilombo-lab'); ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($items as $row):
            $todo = '';
            if ($is_consultation) {
                $label = QL_Consultations::get_status_label($row->status);
                $deadline = $row->status === 'open' ? $row->end_date : '';
                if (QL_Consultations::can_vote($row, get_current_user_id())) {
                    $todo = QL_Consultations::get_vote_of($row->id, get_current_user_id()) ? __('Você já votou', 'quilombo-lab') : __('Votar', 'quilombo-lab');
                }
            } else {
                $label = QL_Contestations::get_status_label($row->status);
                $deadline = ['open' => $row->deadline_response, 'under_review' => $row->deadline_resolution, 'community_vote' => $row->deadline_resolution][$row->status] ?? '';
                if (QL_Contestations::can_vote($row)) {
                    $todo = QL_Contestations::get_vote_of($row, get_current_user_id()) ? __('Você já votou', 'quilombo-lab') : __('Votar', 'quilombo-lab');
                } elseif (QL_Contestations::can_review($row)) {
                    $todo = __('Analisar a resposta', 'quilombo-lab');
                } elseif ($row->status === 'open' && QL_Contestations::can_respond($row)) {
                    $todo = __('Responder', 'quilombo-lab');
                }
            } ?>
            <tr>
                <td><a href="<?php echo esc_url(QL_Participation::get_url($type, $row->id)); ?>"><strong><?php echo esc_html($row->title); ?></strong></a></td>
                <td><span class="ql-part-status ql-part-status-<?php echo esc_attr($row->status); ?>"><?php echo esc_html($label); ?></span></td>
                <td><?php echo $deadline ? esc_html(mysql2date('d/m/Y H:i', $deadline)) : '—'; ?></td>
                <td><?php echo $todo ? esc_html($todo) : '—'; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
<?php endif; ?>
</div>
