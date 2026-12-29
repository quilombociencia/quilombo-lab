<?php
/**
 * Uma contestação, no painel e na página pública. Recebe $item
 */

if (!defined('ABSPATH')) {
    exit;
}

$user_id = get_current_user_id();
$involved = QL_Contestations::is_involved($item);
$author = get_userdata($item->author_id);
$responses = QL_Contestations::get_responses($item->id);
$decisions = QL_Contestations::get_decisions($item->id);
$results = QL_Contestations::get_results($item);
$votes = QL_Contestations::get_votes();
$deadline = $item->status === 'open' ? $item->deadline_response : $item->deadline_resolution;
$is_running = in_array($item->status, ['open', 'under_review', 'community_vote'], true);
?>
<p><span class="ql-part-status ql-part-status-<?php echo esc_attr($item->status); ?>"><?php echo esc_html(QL_Contestations::get_status_label($item->status)); ?></span>
    <?php echo esc_html(sprintf(__('Urgência: %s', 'quilombo-lab'), mb_strtolower(QL_Contestations::get_urgencies()[$item->urgency_level] ?? ''))); ?></p>
<p class="ql-part-meta">
    <?php if ($author) echo esc_html(sprintf(__('Criada por %1$s em %2$s.', 'quilombo-lab'), $author->display_name, mysql2date('d/m/Y', $item->created_at))); ?>
    <?php if ($is_running && $deadline) echo esc_html(sprintf(__('Prazo desta etapa: %s.', 'quilombo-lab'), mysql2date('d/m/Y H:i', $deadline))); ?>
</p>
<h3><?php _e('Ação contestada', 'quilombo-lab'); ?></h3>
<div class="ql-part-text"><?php echo wpautop(esc_html($item->target_description)); ?></div>
<h3><?php _e('Motivos', 'quilombo-lab'); ?></h3>
<p><strong><?php echo esc_html(QL_Contestations::get_reasons()[$item->contestation_type] ?? ''); ?></strong></p>
<div class="ql-part-text"><?php echo wpautop(esc_html($item->description)); ?></div>
<?php if ($item->evidence): ?>
<h3><?php _e('Evidências', 'quilombo-lab'); ?></h3>
<div class="ql-part-text"><?php echo make_clickable(wpautop(esc_html($item->evidence))); ?></div>
<?php endif; ?>

<?php if ($responses): ?>
<h3><?php _e('Respostas', 'quilombo-lab'); ?></h3>
<?php foreach ($responses as $response): ?>
<blockquote>
    <strong><?php echo esc_html($response->name ?: __('Conta excluída', 'quilombo-lab')); ?></strong> · <?php echo esc_html($response->responder_role); ?>
    · <?php echo esc_html(QL_Contestations::get_response_types()[$response->response_type] ?? ''); ?> · <?php echo esc_html(mysql2date('d/m/Y H:i', $response->created_at)); ?>
    <?php echo wpautop(esc_html($response->content)); ?>
    <?php if ($response->proposed_actions): ?><p><strong><?php _e('O que será feito:', 'quilombo-lab'); ?></strong> <?php echo nl2br(esc_html($response->proposed_actions)); ?></p><?php endif; ?>
</blockquote>
<?php endforeach; endif; ?>

<?php foreach ($decisions as $decision): ?>
<p class="ql-part-note"><strong><?php echo esc_html(QL_Contestations::get_result_label($decision->result)); ?></strong>
    · <?php echo esc_html($decision->deciding_body); ?> · <?php echo esc_html(mysql2date('d/m/Y H:i', $decision->created_at)); ?></p>
<?php endforeach; ?>

<?php if ($item->status === 'community_vote' || array_sum($results)): ?>
<h3><?php _e('Votos', 'quilombo-lab'); ?></h3>
<?php QL_Participation::render_bars($votes, $results); ?>
<?php if ($item->status === 'community_vote'): ?>
<p><?php echo esc_html(sprintf(
    __('Decide a posição que tiver %1$d%% dos votos: antes do prazo, com ao menos %2$d votos; no prazo, com os que houver.', 'quilombo-lab'),
    QL_Contestations::MAJORITY, QL_Contestations::MIN_VOTES
)); ?></p>
<?php endif; endif; ?>

<?php
if (QL_Contestations::can_vote($item)) {
    QL_Participation::render_vote_form('vote_contestation', $item->id, $votes, [], QL_Contestations::get_vote_of($item, $user_id)->vote_type ?? '',
        __('Comentário (opcional)', 'quilombo-lab'));
} elseif ($item->status === 'community_vote') {
    QL_Participation::render_login(__('Vota quem participa do projeto ou da instância.', 'quilombo-lab'));
}

if (QL_Contestations::can_review($item)): ?>
<h3><?php _e('A resposta resolve a questão?', 'quilombo-lab'); ?></h3>
<p><?php _e('Se você não decidir até o prazo, a resposta vale como aceita.', 'quilombo-lab'); ?></p>
<div class="ql-part-actions">
    <?php QL_Participation::open_form('accept_response', $item->id); ?><button class="button button-primary wp-element-button"><?php _e('Aceitar a resposta', 'quilombo-lab'); ?></button></form>
    <?php QL_Participation::open_form('open_vote', $item->id); ?><button class="button wp-element-button"><?php _e('Não aceitar e levar à votação', 'quilombo-lab'); ?></button></form>
</div>
<?php endif;

if (QL_Contestations::can_respond($item)):
    $draft = QL_Participation::get_draft('respond_contestation', $item->id); ?>
<h3><?php _e('Responder', 'quilombo-lab'); ?></h3>
<?php QL_Participation::open_form('respond_contestation', $item->id); ?>
    <label><?php _e('Tipo de resposta', 'quilombo-lab'); ?>
        <select name="response_type">
            <?php foreach (QL_Contestations::get_response_types() as $key => $label): ?>
            <option value="<?php echo esc_attr($key); ?>" <?php selected($draft['response_type'] ?? '', $key); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select></label>
    <label><?php _e('Resposta', 'quilombo-lab'); ?> <textarea name="content" rows="4" required><?php echo esc_textarea($draft['content'] ?? ''); ?></textarea></label>
    <label><?php _e('O que será feito (opcional)', 'quilombo-lab'); ?> <textarea name="proposed_actions" rows="2"><?php echo esc_textarea($draft['proposed_actions'] ?? ''); ?></textarea></label>
    <p><button class="button button-primary wp-element-button"><?php _e('Enviar resposta', 'quilombo-lab'); ?></button></p>
</form>
<?php endif;

if ($involved) {
    QL_Participation::render_comments(QL_Contestations::get_comments($item), $votes);
}
