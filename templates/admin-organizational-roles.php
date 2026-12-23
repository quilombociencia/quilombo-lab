<?php
/**
 * Tela Papéis, no menu Organização: o modelo, as pessoas e o quadro de cada projeto
 * 
 * @package QuilomboLab
 * @since 1.2.0
 */

if (!defined('ABSPATH')) {
    exit;
}

$project_roles = QL_Project_Roles::get_instance();
$role_definitions = QL_Organizational_Roles::get_role_definitions();
$role_count = QL_Project_Roles::count_people_by_role();
$is_admin = current_user_can('manage_options');
$people = $project_roles->get_people(); // vazio para quem não administra nenhum projeto
$show_board = $people && ($_GET['aba'] ?? '') === 'projetos';
$page_url = admin_url('admin.php?page=' . QL_Project_Roles::PAGE);
$total_people = $role_count['participante'];
?>

<div class="wrap">
    <h1>
        <span class="dashicons dashicons-groups" style="color: #3498db;"></span>
        <?php _e('Papéis', 'quilombo-lab'); ?>
    </h1>
    
    <?php if ($people): ?>
        <nav class="nav-tab-wrapper">
            <a href="<?php echo esc_url($page_url); ?>" class="nav-tab <?php echo $show_board ? '' : 'nav-tab-active'; ?>"><?php _e('Por pessoa', 'quilombo-lab'); ?></a>
            <a href="<?php echo esc_url($page_url . '&aba=projetos'); ?>" class="nav-tab <?php echo $show_board ? 'nav-tab-active' : ''; ?>"><?php _e('Por projeto', 'quilombo-lab'); ?></a>
        </nav>
    <?php endif; ?>
    
    <?php if ($show_board): ?>
        <div style="margin-top:16px"><?php $project_roles->render_admin_page(); ?></div>
    <?php else: ?>
    <div class="ql-organizational-roles-admin">
        <?php if ($people): ?>
            <?php echo $project_roles->take_notice(); ?>
            
            <!-- Pessoas e seus papéis -->
            <div class="ql-users-roles">
                <h2><?php _e('Pessoas e seus papéis', 'quilombo-lab'); ?></h2>
                <?php echo QL_Project_Roles::get_push_note(); ?>
                
                <div class="ql-users-table-container">
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th scope="col"><?php _e('Pessoa', 'quilombo-lab'); ?></th>
                                <th scope="col"><?php _e('Papéis globais', 'quilombo-lab'); ?></th>
                                <th scope="col"><?php _e('Papéis nos projetos', 'quilombo-lab'); ?></th>
                                <th scope="col"><?php _e('Ações', 'quilombo-lab'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($people as $user_id => $person): ?>
                                <tr>
                                    <td>
                                        <div class="ql-user-info">
                                            <?php echo get_avatar($user_id, 32, '', '', ['class' => 'ql-user-avatar']); ?>
                                            <div>
                                                <strong><?php echo esc_html($person['user']->display_name); ?></strong>
                                                <?php if ($is_admin): ?><br><small><?php echo esc_html($person['user']->user_email); ?></small><?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="ql-user-roles">
                                            <?php if (!$person['global']): ?>
                                                <span class="ql-no-roles"><?php _e('Nenhum papel global', 'quilombo-lab'); ?></span>
                                            <?php endif; ?>
                                            <?php foreach ($person['global'] as $role_key): $role = $role_definitions[$role_key]; ?>
                                                <span class="ql-role-badge" style="background-color: <?php echo esc_attr($role['color']); ?>">
                                                    <span class="dashicons <?php echo esc_attr($role['icon']); ?>"></span>
                                                    <?php echo esc_html($role['label']); ?>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="ql-user-roles">
                                            <?php if (!$person['projects']): ?>
                                                <span class="ql-no-roles"><?php _e('Só participante', 'quilombo-lab'); ?></span>
                                            <?php endif; ?>
                                            <?php foreach ($person['projects'] as [$project_name, $role_key]): $role = $role_definitions[$role_key]; ?>
                                                <span class="ql-role-badge ql-specific-role" style="border-color: <?php echo esc_attr($role['color']); ?>">
                                                    <span class="dashicons <?php echo esc_attr($role['icon']); ?>"></span>
                                                    <?php echo esc_html($role['label']); ?>
                                                    <small>(<?php echo esc_html($project_name); ?>)</small>
                                                </span>
                                            <?php endforeach; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <button type="button" class="button button-small ql-manage-user-roles" data-user-id="<?php echo (int) $user_id; ?>">
                                            <?php _e('Gerenciar papéis', 'quilombo-lab'); ?>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
        
        <!-- Modelo organizativo -->
        <div class="ql-roles-overview">
            <h2><?php printf(__('Modelo organizativo: %d papéis', 'quilombo-lab'), count($role_definitions)); ?></h2>
            <div class="ql-roles-grid">
                <?php foreach ($role_definitions as $role_key => $role_data): ?>
                    <div class="ql-role-card" style="border-left: 4px solid <?php echo esc_attr($role_data['color']); ?>">
                        <div class="ql-role-header">
                            <span class="dashicons <?php echo esc_attr($role_data['icon']); ?>" style="color: <?php echo esc_attr($role_data['color']); ?>"></span>
                            <h3><?php echo esc_html($role_data['label']); ?></h3>
                            <?php if (isset($role_data['hierarchy_level'])): ?>
                                <span class="ql-hierarchy-badge"><?php printf(__('Nível %d', 'quilombo-lab'), $role_data['hierarchy_level']); ?></span>
                            <?php endif; ?>
                        </div>
                        
                        <p class="ql-role-description"><?php echo esc_html($role_data['description']); ?></p>
                        
                        <div class="ql-role-details">
                            <strong><?php _e('Tarefas:', 'quilombo-lab'); ?></strong> <?php echo esc_html(implode(', ', $role_data['tasks'])); ?><br>
                            <strong><?php _e('Ações:', 'quilombo-lab'); ?></strong> <?php echo esc_html(implode(', ', $role_data['actions'])); ?>
                        </div>
                        
                        <?php if (!empty($role_data['requires_admin_permission'])): ?>
                            <div class="ql-admin-required">
                                <span class="dashicons dashicons-lock"></span>
                                <?php _e('Atribuído por um administrador', 'quilombo-lab'); ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        
        <!-- Estatísticas -->
        <div class="ql-roles-statistics">
            <h2><?php _e('Quantas pessoas têm cada papel', 'quilombo-lab'); ?></h2>
            <p class="description"><?php _e('No site inteiro ou em algum projeto.', 'quilombo-lab'); ?></p>
            
            <div class="ql-stats-grid">
                <?php foreach ($role_definitions as $role_key => $role_data): ?>
                    <div class="ql-stat-card" style="border-top: 3px solid <?php echo esc_attr($role_data['color']); ?>">
                        <h3><?php echo esc_html($role_data['label']); ?></h3>
                        <div class="ql-stat-number"><?php echo (int) $role_count[$role_key]; ?></div>
                        <div class="ql-stat-percentage">
                            <?php printf(__('%s%% das pessoas', 'quilombo-lab'), number_format_i18n($total_people ? 100 * $role_count[$role_key] / $total_people : 0)); ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($people && !$show_board): ?>
<!-- Janela de papéis de uma pessoa -->
<div id="ql-user-roles-modal" class="ql-modal" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="ql-user-roles-title">
    <div class="ql-modal-content">
        <div class="ql-modal-header">
            <h2 id="ql-user-roles-title"></h2>
            <button type="button" class="ql-modal-close button-link" aria-label="<?php esc_attr_e('Fechar', 'quilombo-lab'); ?>">&times;</button>
        </div>
        <div class="ql-modal-body" id="ql-user-roles-content"></div>
    </div>
</div>
<?php endif; ?>

<style>
.ql-organizational-roles-admin {
    max-width: 1200px;
    margin: 20px 0;
}

.ql-roles-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 20px;
    margin: 20px 0;
}

.ql-role-card {
    background: #fff;
    border: 1px solid #ddd;
    border-radius: 8px;
    padding: 20px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.1);
}

.ql-role-header {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 15px;
}

.ql-role-header h3 {
    margin: 0;
    flex-grow: 1;
}

.ql-hierarchy-badge {
    background: #f0f0f0;
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 11px;
    font-weight: bold;
}

.ql-role-description {
    color: #666;
    margin-bottom: 15px;
    line-height: 1.4;
}

.ql-role-details {
    font-size: 14px;
    line-height: 1.6;
    margin-bottom: 15px;
}

.ql-admin-required {
    background: #fef2f2;
    color: #dc3545;
    padding: 8px 12px;
    border-radius: 4px;
    font-size: 13px;
    margin: 10px 0;
}

.ql-role-stats {
    background: #f8f9fa;
    padding: 10px;
    border-radius: 4px;
    text-align: center;
    color: #495057;
}

.ql-users-table-container {
    background: #fff;
    border: 1px solid #ddd;
    border-radius: 8px;
    overflow: hidden;
    margin: 20px 0;
}

.ql-user-info {
    display: flex;
    align-items: center;
    gap: 10px;
}

.ql-user-avatar {
    border-radius: 50%;
}

.ql-user-roles {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
}

.ql-role-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px 8px;
    border-radius: 12px;
    color: white;
    font-size: 12px;
    font-weight: 500;
}

.ql-specific-role {
    background: white;
    color: #333;
    border: 1px solid;
}

.ql-no-roles {
    color: #999;
    font-style: italic;
    font-size: 13px;
}

.ql-stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 15px;
    margin: 20px 0;
}

.ql-stat-card {
    background: #fff;
    padding: 20px;
    border-radius: 8px;
    text-align: center;
    border: 1px solid #ddd;
}

.ql-stat-number {
    font-size: 32px;
    font-weight: bold;
    color: #333;
    margin: 10px 0;
}

.ql-stat-percentage {
    color: #666;
    font-size: 14px;
}

.ql-modal {
    position: fixed;
    z-index: 100000;
    left: 0;
    top: 0;
    width: 100%;
    height: 100%;
    background: rgba(0,0,0,0.5);
}

.ql-modal-content {
    background: #fff;
    margin: 5% auto;
    padding: 0;
    border-radius: 8px;
    width: 90%;
    max-width: 1100px;
    max-height: 80vh;
    overflow: hidden;
}

.ql-modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 20px;
    border-bottom: 1px solid #ddd;
    background: #f8f9fa;
}

.ql-modal-close {
    font-size: 28px;
    font-weight: bold;
    cursor: pointer;
    color: #999;
}

.ql-modal-close:hover {
    color: #333;
}

.ql-modal-body {
    padding: 20px;
    max-height: 60vh;
    overflow-y: auto;
}

@media (max-width: 768px) {
    .ql-roles-grid {
        grid-template-columns: 1fr;
    }
    
    .ql-stats-grid {
        grid-template-columns: repeat(2, 1fr);
    }
}
</style>

<?php if ($people && !$show_board): ?>
<script>
jQuery(function($) {
    var nonce = <?php echo wp_json_encode(wp_create_nonce('ql_user_roles')); ?>;
    var failed = <?php echo wp_json_encode(__('Não foi possível concluir. Recarregue a página e tente de novo.', 'quilombo-lab')); ?>;
    var $modal = $('#ql-user-roles-modal'), $content = $('#ql-user-roles-content'), $title = $('#ql-user-roles-title');
    var opener = null;
    
    function close() {
        $modal.hide();
        if (opener) { opener.focus(); }
    }
    
    $('.ql-manage-user-roles').on('click', function() {
        opener = this;
        var userId = $(this).data('user-id');
        $title.text(<?php echo wp_json_encode(__('Carregando…', 'quilombo-lab')); ?>);
        $content.empty();
        $modal.data('user-id', userId).show();
        $modal.find('.ql-modal-close').trigger('focus');
        
        $.post(ajaxurl, {action: 'ql_user_roles_form', user_id: userId, nonce: nonce}).done(function(response) {
            if ($modal.data('user-id') !== userId) { return; }
            $title.text(response.data.title);
            $content.html(response.data.html);
        }).fail(function() {
            $title.text('');
            $content.text(failed);
        });
    });
    
    $content.on('submit', '.ql-user-roles-form', function(e) {
        e.preventDefault();
        var $form = $(this), $button = $form.find('[type=submit]').prop('disabled', true);
        $.post(ajaxurl, $form.serialize() + '&' + $.param({action: 'ql_save_user_roles', nonce: nonce})).done(function() {
            window.location.reload();
        }).fail(function() {
            $button.prop('disabled', false);
            $form.find('.ql-user-roles-status').text(failed);
        });
    });
    
    $modal.on('click', function(e) {
        if (e.target === this || $(e.target).is('.ql-modal-close')) { close(); }
    });
    $(document).on('keydown', function(e) {
        if (e.key === 'Escape' && $modal.is(':visible')) { close(); }
    });
});
</script>
<?php endif; ?>
