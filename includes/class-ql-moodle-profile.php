<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Resumo dos papéis da pessoa em cada projeto, no perfil do WordPress.
 * A atribuição é feita no quadro de cada projeto (QL_Project_Roles).
 */
class QL_Moodle_Profile {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('show_user_profile', [$this, 'render']);
        add_action('edit_user_profile', [$this, 'render']);
    }
    
    public function render($user) {
        global $wpdb;
        
        $projects = $wpdb->get_results($wpdb->prepare(
            "SELECT p.id, p.name FROM {$wpdb->prefix}ql_projects p
             JOIN {$wpdb->prefix}ql_project_members pm ON pm.project_id = p.id
             WHERE pm.user_id = %d ORDER BY p.is_coletivo DESC, p.name",
            $user->ID
        ));
        $definitions = QL_Project_Roles::get_assignable_roles();
        ?>
        <h2 id="ql-moodle"><?php _e('Papéis nos projetos', 'quilombo-lab'); ?></h2>
        <ul>
            <?php foreach ($projects as $project):
                $keys = array_column(QL_Organizational_Roles::get_instance()->get_user_roles($user->ID, 'project', $project->id), 'role_key');
                if (QL_Public::is_collective_project($project->id)) {
                    $keys = array_merge($keys, array_column(QL_Organizational_Roles::get_instance()->get_user_roles($user->ID, 'global'), 'role_key'));
                }
                $labels = array_merge([__('Participante', 'quilombo-lab')], array_column(array_intersect_key($definitions, array_flip($keys)), 'label'));
                ?>
                <li><strong><?php echo esc_html($project->name); ?>:</strong> <?php echo esc_html(implode(', ', $labels)); ?>
                    <?php if (QL_Project_Roles::can_manage($project->id)): ?>
                        <a href="<?php echo esc_url(QL_Project_Roles::get_admin_url($project->id)); ?>"><?php _e('Alterar', 'quilombo-lab'); ?></a>
                    <?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
        <?php
    }
}
