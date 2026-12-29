<?php
/**
 * Uma consulta, no painel e na página pública. Recebe $item
 */

if (!defined('ABSPATH')) {
    exit;
}

$user_id = get_current_user_id();
$results = QL_Consultations::get_results($item);
$votes = QL_Consultations::get_votes();
$mine = QL_Consultations::get_vote_of($item->id, $user_id);
$involved = QL_Consultations::is_involved($item);
$author = get_userdata($item->created_by);
$names = array_filter(array_map(function($id) {
    $instance = QL_Instances::get_instance()->get_instance_by_id($id);
    return $instance ? (QL_Instances::INSTANCE_TYPES[$instance->type]['label'] ?? '') . ': ' . $instance->name : '';
}, QL_Consultations::get_targets($item)));
?>
<p><span class="ql-part-status ql-part-status-<?php echo esc_attr($item->status); ?>"><?php echo esc_html(QL_Consultations::get_status_label($item->status)); ?></span>
    <?php echo esc_html(QL_Consultations::get_types()[$item->consultation_type] ?? ''); ?></p>
<p class="ql-part-meta">
    <?php if ($author) echo esc_html(sprintf(__('Criada por %1$s em %2$s.', 'quilombo-lab'), $author->display_name, mysql2date('d/m/Y', $item->created_at))); ?>
    <?php if ($item->end_date) echo esc_html(sprintf($item->status === 'open' ? __('Aberta até %s.', 'quilombo-lab') : __('O prazo era %s.', 'quilombo-lab'), mysql2date('d/m/Y H:i', $item->end_date))); ?>
    <?php if ($names) echo esc_html(sprintf(__('Instâncias consultadas — %s.', 'quilombo-lab'), implode('; ', $names))); ?>
</p>
<div class="ql-part-text"><?php echo wpautop(esc_html($item->description)); ?></div>
<?php if ($item->action_proposed): ?>
<h3><?php _e('Proposta', 'quilombo-lab'); ?></h3>
<div class="ql-part-text"><?php echo wpautop(esc_html($item->action_proposed)); ?></div>
<?php endif; ?>

<h3><?php echo $item->status === 'open' ? esc_html__('Votos até agora', 'quilombo-lab') : esc_html__('Resultado', 'quilombo-lab'); ?></h3>
<?php QL_Participation::render_bars($votes, $results['votes']); ?>
<p><?php
if ($item->status !== 'open') {
    echo esc_html(QL_Consultations::explain($item, $item->status, $results));
} else {
    echo esc_html(sprintf(__('Votaram %1$d de %2$d pessoas.', 'quilombo-lab'), $results['total'], $results['eligible']));
    if ($item->consultation_type === 'decision') {
        echo ' ' . esc_html(sprintf(
            __('Para ser aprovada, a proposta precisa da participação de %1$d%% das pessoas, do apoio de %2$d%% das posições e de nenhum bloqueio.', 'quilombo-lab'),
            $item->min_quorum, $item->approval_threshold
        ));
    }
}
?></p>

<?php
if (QL_Consultations::can_vote($item, $user_id)) {
    QL_Participation::render_vote_form('vote_consultation', $item->id, $votes, QL_Consultations::get_vote_help(), $mine->vote ?? '',
        __('Comentário (obrigatório para preocupações e bloqueios)', 'quilombo-lab'));
} elseif ($item->status === 'open') {
    QL_Participation::render_login(__('Vota quem participa das instâncias consultadas.', 'quilombo-lab'));
    if ($user_id) {
        echo '<p class="ql-part-note">' . esc_html__('Vota quem participa das instâncias consultadas. Você não participa delas.', 'quilombo-lab') . '</p>';
    }
}
if ($involved) {
    QL_Participation::render_comments(QL_Consultations::get_comments($item->id), $votes);
}
