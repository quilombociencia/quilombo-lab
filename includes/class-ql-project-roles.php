<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pessoas e papéis de um projeto, conforme o Modelo Organizativo.
 *
 * Os papéis se somam (Participante + outros) e valem só no projeto. O quadro aparece no painel e na página
 * do projeto. Administradores atribuem todos; Guias, os do próprio projeto que não exigem um administrador.
 * No Projeto do Coletivo, ligado à trilha do site (página inicial do Moodle), toda pessoa cadastrada é participante.
 * Os papéis globais são outra atribuição: valem nele também e, no Laboratório, em todos os projetos.
 */
class QL_Project_Roles {
    
    /** Tela Papéis, no menu Organização */
    const PAGE = 'quilombo-lab-roles';
    
    /** Endereço antigo do quadro, que ficava no menu do Laboratório */
    const OLD_PAGE = 'quilombo-lab-project-roles';
    
    /** Papéis que administram o projeto no Laboratório */
    const MANAGING_ROLES = ['guia', 'orientacao', 'documentacao', 'gestao'];
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('admin_menu', [$this, 'add_menu'], 20);
        add_action('admin_post_ql_save_project_roles', [$this, 'handle_save']);
        add_action('wp_ajax_ql_user_roles_form', [$this, 'ajax_user_form']);
        add_action('wp_ajax_ql_save_user_roles', [$this, 'ajax_save_user']);
        add_action('ql_organizational_role_assigned', [$this, 'on_global_role_changed'], 10, 3);
        add_action('ql_organizational_role_removed', [$this, 'on_global_role_changed'], 10, 3);
        add_action('ql_user_added_to_project', [$this, 'on_member_added'], 5, 3);
        add_action('ql_user_removed_from_project', [$this, 'on_member_removed'], 5, 2);
    }
    
    /**
     * Papéis que podem ser marcados. Participante é quem está no projeto.
     */
    public static function get_assignable_roles() {
        return array_diff_key(QL_Organizational_Roles::get_role_definitions(), ['participante' => 1]);
    }
    
    public static function can_manage($project_id, $user_id = null) {
        $user_id = $user_id ?? get_current_user_id();
        if (!$user_id || QL_User_Sync::is_inactive($user_id)) {
            return false;
        }
        return user_can($user_id, 'manage_options')
            || QL_Organizational_Roles::get_instance()->user_has_role($user_id, 'guia', 'project', $project_id)
            || in_array('guia', QL_Responsibility_System::get_initial_of($user_id, $project_id), true)
            || QL_Organizational_Roles::get_instance()->user_has_role($user_id, 'guia');
    }
    
    /**
     * Papéis que a pessoa atual pode dar ou retirar neste projeto
     */
    private function get_editable_roles($project_id) {
        if (!self::can_manage($project_id)) {
            return [];
        }
        $roles = self::get_assignable_roles();
        if (!current_user_can('manage_options')) {
            $roles = array_filter($roles, fn($role) => empty($role['requires_admin_permission']));
        }
        return array_keys($roles);
    }
    
    /**
     * Papéis ativos no projeto: [ID da pessoa => [papel => prazo ou null]]
     */
    private function get_active_roles($project_id) {
        global $wpdb;
        
        $active = [];
        $context = QL_Organizational_Roles::get_context_sql('project', $project_id);
        foreach ($wpdb->get_results(
            "SELECT user_id, role_key, expires_at FROM {$wpdb->prefix}ql_user_organizational_roles
             WHERE {$context} AND is_active = 1"
        ) as $row) {
            $active[(int) $row->user_id][$row->role_key] = $row->expires_at;
        }
        return $active;
    }
    
    /**
     * No Projeto do Coletivo, papéis globais das pessoas: [ID da pessoa => [papel => true]]
     */
    private function get_global_roles($project_id) {
        global $wpdb;
        
        $global = [];
        if (QL_Public::is_collective_project($project_id)) {
            foreach ($wpdb->get_results(
                "SELECT user_id, role_key FROM {$wpdb->prefix}ql_user_organizational_roles WHERE context_type = 'global' AND is_active = 1"
            ) as $row) {
                $global[(int) $row->user_id][$row->role_key] = true;
            }
        }
        return $global;
    }
    
    /**
     * Com o envio ao Moodle desligado, papéis que vieram de lá só mudam lá: retirados aqui, voltariam na próxima
     * sincronização. [ID da pessoa => [papel => true]]
     */
    private function get_moodle_locked($project_id) {
        global $wpdb;
        
        $locked = [];
        if (QL_Moodle_Push::is_enabled()) {
            return $locked;
        }
        $context = QL_Organizational_Roles::get_context_sql('project', $project_id);
        foreach ($wpdb->get_results(
            "SELECT user_id, role_key, metadata FROM {$wpdb->prefix}ql_user_organizational_roles WHERE {$context} AND is_active = 1"
        ) as $row) {
            $metadata = json_decode((string) $row->metadata, true) ?: [];
            if (!empty($metadata['synced']) || ($metadata['source'] ?? '') === 'moodle_import') {
                $locked[(int) $row->user_id][$row->role_key] = true;
            }
        }
        return $locked;
    }
    
    /**
     * A inscrição veio do Moodle e, com o envio desligado, só pode ser retirada lá
     */
    private static function is_enrolment_locked($member) {
        return $member->moodle_role !== null && !QL_Moodle_Push::is_enabled();
    }
    
    /**
     * Nomes dos papéis da pessoa no projeto, a começar por Participante
     */
    public static function get_role_labels($user_id, $project_id) {
        $organizational = QL_Organizational_Roles::get_instance();
        $keys = array_column($organizational->get_user_roles($user_id, 'project', $project_id), 'role_key');
        if (QL_Public::is_collective_project($project_id)) {
            $keys = array_merge($keys, array_column($organizational->get_user_roles($user_id, 'global'), 'role_key'));
        }
        return array_merge(
            [__('Participante', 'quilombo-lab')],
            array_column(array_intersect_key(self::get_assignable_roles(), array_flip($keys)), 'label')
        );
    }
    
    private function get_members($project_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT u.ID, u.display_name, pm.role, pm.moodle_role FROM {$wpdb->prefix}ql_project_members pm
             JOIN {$wpdb->users} u ON u.ID = pm.user_id
             WHERE pm.project_id = %d ORDER BY u.display_name",
            $project_id
        ));
    }
    
    /**
     * Permissão no quadro de tarefas, conforme os papéis da pessoa no projeto
     */
    public static function get_member_role($user_id, $project_id) {
        if (QL_Public::is_collective_project($project_id) && user_can($user_id, 'manage_options')) {
            return 'admin';
        }
        $organizational = QL_Organizational_Roles::get_instance();
        $roles = array_column(array_merge(
            $organizational->get_user_roles($user_id, 'project', $project_id),
            $organizational->get_user_roles($user_id, 'global')
        ), 'role_key');
        return array_intersect($roles, self::MANAGING_ROLES) ? 'manager' : 'member';
    }
    
    private function refresh_member_role($user_id, $project_id) {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}ql_project_members SET role = %s
             WHERE project_id = %d AND user_id = %d AND role NOT IN ('observer', 'viewer')",
            self::get_member_role($user_id, $project_id), $project_id, $user_id
        ));
    }
    
    /**
     * Os papéis globais valem em todos os projetos de que a pessoa participa
     */
    public function on_global_role_changed($user_id, $role_key, $context_type) {
        global $wpdb;
        if ($context_type === 'global') {
            foreach ($wpdb->get_col($wpdb->prepare("SELECT project_id FROM {$wpdb->prefix}ql_project_members WHERE user_id = %d", $user_id)) as $project_id) {
                $this->refresh_member_role($user_id, (int) $project_id);
            }
        }
    }
    
    /**
     * Outras telas do plugin ainda falam em gerente e membro: gerente é Guia
     */
    public function on_member_added($user_id, $project_id, $role = 'member') {
        $roles = QL_Organizational_Roles::get_instance();
        if (QL_Public::is_collective_project($project_id)) {
            // Toda pessoa cadastrada entra aqui sozinha: os papéis se dão no quadro ou na trilha do site
        } elseif ($role === 'manager' && self::get_member_role($user_id, $project_id) === 'member') {
            $roles->assign_role_to_user($user_id, 'guia', 'project', $project_id);
        } elseif ($role === 'member' && $roles->user_has_role($user_id, 'guia', 'project', $project_id)) {
            $roles->remove_role_from_user($user_id, 'guia', 'project', $project_id);
        }
        if (in_array($role, ['manager', 'member'], true)) {
            $this->refresh_member_role($user_id, $project_id);
        }
    }
    
    /**
     * Quem sai do projeto perde os papéis dele. A inscrição é suspensa no Moodle com os papéis que tinha.
     */
    public function on_member_removed($user_id, $project_id) {
        global $wpdb;
        if (QL_Public::is_collective_project($project_id)) {
            return; // toda pessoa cadastrada participa: ninguém sai do coletivo
        }
        $wpdb->update(
            $wpdb->prefix . 'ql_user_organizational_roles',
            ['is_active' => 0, 'metadata' => null],
            ['user_id' => $user_id, 'context_type' => 'project', 'context_id' => $project_id]
        );
        QL_Organizational_Roles::get_instance()->sync_user_capabilities($user_id);
    }
    
    // -------------------------------------------------------------------- Telas
    
    public static function get_admin_url($project_id) {
        return admin_url('admin.php?page=' . self::PAGE . '&aba=projetos&projeto=' . (int) $project_id);
    }
    
    public function add_menu() {
        // Fora do menu, só para os endereços antigos continuarem valendo
        $hook = add_submenu_page('', __('Pessoas e papéis', 'quilombo-lab'), '', 'read', self::OLD_PAGE, '__return_null');
        add_action('load-' . $hook, function () {
            $project_id = absint($_GET['projeto'] ?? 0);
            wp_safe_redirect($project_id ? self::get_admin_url($project_id) : admin_url('admin.php?page=' . self::PAGE . '&aba=projetos'));
            exit;
        });
    }
    
    /**
     * Projetos cujos papéis a pessoa atual pode alterar
     */
    public function get_manageable_projects() {
        global $wpdb;
        $projects = $wpdb->get_results("SELECT id, name, is_coletivo FROM {$wpdb->prefix}ql_projects ORDER BY is_coletivo DESC, name");
        return array_values(array_filter($projects, fn($project) => self::can_manage($project->id)));
    }
    
    /**
     * Quadro de um projeto, na tela Papéis
     */
    public function render_admin_page() {
        $projects = $this->get_manageable_projects();
        $selected = absint($_GET['projeto'] ?? 0) ?: (int) ($projects[0]->id ?? 0);
        
        if (!$projects || !in_array($selected, array_map(fn($project) => (int) $project->id, $projects), true)) {
            echo '<p>' . esc_html__('Você não é Guia de nenhum projeto.', 'quilombo-lab') . '</p>';
            return;
        }
        
        echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="aba" value="projetos"><label>'
            . esc_html__('Projeto', 'quilombo-lab') . ' <select name="projeto" onchange="this.form.submit()">';
        foreach ($projects as $project) {
            $label = $project->name . ($project->is_coletivo ? ' — ' . __('Projeto do Coletivo', 'quilombo-lab') : '');
            echo '<option value="' . (int) $project->id . '" ' . selected($selected, (int) $project->id, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label> <noscript><button class="button">OK</button></noscript></form>';
        echo $this->render_board($selected);
    }
    
    /**
     * Seção na página do projeto. Nomes só para quem entrou no site; visitantes veem quantas pessoas há em cada papel.
     */
    public function render_public_section($project_id) {
        $html = '<div class="ql-projeto-pessoas" id="ql-pessoas"><h3>' . esc_html__('Pessoas e papéis', 'quilombo-lab') . '</h3>';
        if (self::can_manage($project_id)) {
            return $html . $this->render_board($project_id) . '</div>';
        }
        
        $members = $this->get_members($project_id);
        $names = array_column($members, 'display_name', 'ID');
        $people = ['participante' => $names];
        foreach ([$this->get_active_roles($project_id), $this->get_global_roles($project_id)] as $active) {
            foreach (array_intersect_key($active, $names) as $user_id => $roles) {
                foreach (array_keys($roles) as $role) {
                    $people[$role][$user_id] = $names[$user_id];
                }
            }
        }
        
        $html .= '<ul>';
        foreach (QL_Organizational_Roles::get_role_definitions() as $key => $role) {
            $list = $people[$key] ?? [];
            $text = !$list ? '—' : (is_user_logged_in() ? implode(', ', $list) : (string) count($list));
            $html .= '<li><strong>' . esc_html($role['label']) . ':</strong> ' . esc_html($text) . '</li>';
        }
        return $html . '</ul></div>';
    }
    
    private function render_board($project_id) {
        $definitions = self::get_assignable_roles();
        $editable = $this->get_editable_roles($project_id);
        $active = $this->get_active_roles($project_id);
        $is_collective = QL_Public::is_collective_project($project_id);
        $global = $this->get_global_roles($project_id);
        $locked = $this->get_moodle_locked($project_id);
        
        ob_start();
        echo $this->take_notice();
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="ql_save_project_roles">
            <input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
            <?php wp_nonce_field('ql_project_roles_' . $project_id); ?>
            <div style="overflow-x:auto">
            <table class="widefat striped ql-papeis" style="margin-top:12px">
                <thead><tr>
                    <th scope="col"><?php _e('Pessoa', 'quilombo-lab'); ?></th>
                    <th scope="col"><?php _e('Participante', 'quilombo-lab'); ?></th>
                    <?php foreach ($definitions as $role): ?>
                        <th scope="col" title="<?php echo esc_attr($role['description']); ?>"><?php echo esc_html($role['label']); ?></th>
                    <?php endforeach; ?>
                    <?php if (!$is_collective): ?><th scope="col"><?php _e('Retirar', 'quilombo-lab'); ?></th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($this->get_members($project_id) as $member): $roles = $active[$member->ID] ?? []; ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($member->display_name); ?>
                            <input type="hidden" name="before[<?php echo (int) $member->ID; ?>]" value="<?php echo esc_attr(implode(',', array_keys($roles))); ?>"></th>
                        <td><input type="checkbox" checked disabled aria-label="<?php esc_attr_e('Participante', 'quilombo-lab'); ?>"></td>
                        <?php foreach ($definitions as $key => $role): ?>
                            <td><?php $this->render_role_field('', $member, $key, $role['label'], $roles, in_array($key, $editable, true), isset($locked[$member->ID][$key]), !empty($global[$member->ID][$key])); ?></td>
                        <?php endforeach; ?>
                        <?php if (!$is_collective): ?>
                            <td><input type="checkbox" name="remove[]" value="<?php echo (int) $member->ID; ?>" <?php disabled(self::is_enrolment_locked($member)); ?> aria-label="<?php echo esc_attr(sprintf(__('Retirar %s do projeto', 'quilombo-lab'), $member->display_name)); ?>"></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php if ($is_collective): ?>
                <p class="description"><?php _e('Projeto do Coletivo: toda pessoa cadastrada é participante. Os papéis marcados aqui são os da trilha do site (página inicial do Moodle) e valem só neste projeto. Os globais também valem aqui, e se alteram na aba Por pessoa ou no Moodle, em Atribuir papéis globais.', 'quilombo-lab'); ?></p>
            <?php else: ?>
                <p><label><?php _e('Adicionar pessoa pelo e-mail do cadastro', 'quilombo-lab'); ?> <input type="email" name="add_email"></label></p>
                <p class="description"><?php _e('Retirar uma pessoa suspende a inscrição dela na trilha, mantendo as notas.', 'quilombo-lab'); ?></p>
            <?php endif; ?>
            <p class="description"><?php _e('A data é o prazo do papel, opcional. Orientação, Documentação e Gestão são atribuídas por um administrador.', 'quilombo-lab'); ?></p>
            <?php echo self::get_push_note(); ?>
            <p><button type="submit" class="button button-primary"><?php _e('Salvar papéis', 'quilombo-lab'); ?></button></p>
        </form>
        <?php
        return ob_get_clean();
    }
    
    /**
     * Resultado da última gravação, mostrado uma vez
     */
    public function take_notice() {
        $key = 'ql_project_roles_' . get_current_user_id();
        $notice = get_transient($key);
        if (!$notice) {
            return '';
        }
        delete_transient($key);
        return '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
    }
    
    /**
     * O que acontece no Moodle com o que se muda aqui
     */
    public static function get_push_note() {
        return '<p class="description">' . (QL_Moodle_Push::is_enabled()
            ? esc_html__('O que você muda aqui vai também para o Moodle.', 'quilombo-lab')
            : esc_html__('O envio ao Moodle está desligado. Papéis dados aqui em um projeto valem só no WordPress. Os que vieram do Moodle (marcados "Do Moodle") e os globais só mudam no Moodle.', 'quilombo-lab')
        ) . '</p>';
    }
    
    /**
     * Um papel de uma pessoa: marcação, prazo e origem. $prefix é vazio no quadro e projects[ID] na janela da pessoa.
     */
    private function render_role_field($prefix, $member, $key, $label, $roles, $can, $is_locked, $is_global) {
        $name = fn($field) => esc_attr(($prefix ? $prefix . '[' . $field . ']' : $field) . '[' . (int) $member->ID . '][' . $key . ']');
        $has = array_key_exists($key, $roles);
        $until = $has && $roles[$key] ? $roles[$key] : '';
        $can = $can && !$is_locked;
        ?>
        <input type="checkbox" name="<?php echo $name('roles'); ?>" value="1" <?php checked($has); disabled(!$can); ?> aria-label="<?php echo esc_attr($member->display_name . ': ' . $label); ?>">
        <?php if ($can): ?>
            <input type="date" name="<?php echo $name('until'); ?>" value="<?php echo esc_attr(substr($until, 0, 10)); ?>" title="<?php esc_attr_e('Prazo (opcional)', 'quilombo-lab'); ?>" aria-label="<?php echo esc_attr(sprintf(__('Prazo de %s', 'quilombo-lab'), $label)); ?>" style="width:8.5em;font-size:11px">
        <?php elseif ($until): ?>
            <small><?php echo esc_html(mysql2date('d/m/Y', $until)); ?></small>
        <?php endif; ?>
        <?php if ($is_locked): ?>
            <small><?php _e('Do Moodle', 'quilombo-lab'); ?></small>
        <?php endif; ?>
        <?php if ($is_global): ?>
            <small><strong><?php _e('Tem como papel global', 'quilombo-lab'); ?></strong></small>
        <?php endif; ?>
        <?php
    }
    
    // --------------------------------------------------------- Papéis por pessoa
    
    /**
     * Pessoas que a pessoa atual pode ver na tela Papéis: administradores veem todas; Guias, as dos seus projetos.
     * [ID => ['user' => WP_User, 'global' => [papel], 'projects' => [[nome do projeto, papel]]]]
     */
    public function get_people() {
        global $wpdb;
        
        $projects = array_column($this->get_manageable_projects(), 'name', 'id');
        if (!$projects) {
            return [];
        }
        $ids = implode(',', array_map('intval', array_keys($projects)));
        
        $users = current_user_can('manage_options')
            ? get_users(['orderby' => 'display_name'])
            : get_users(['orderby' => 'display_name', 'include' => array_merge([0], $wpdb->get_col("SELECT DISTINCT user_id FROM {$wpdb->prefix}ql_project_members WHERE project_id IN ({$ids})"))]);
        
        $people = [];
        foreach ($users as $user) {
            $people[$user->ID] = ['user' => $user, 'global' => [], 'projects' => []];
        }
        $definitions = self::get_assignable_roles();
        foreach ($wpdb->get_results(
            "SELECT user_id, role_key, context_type, context_id FROM {$wpdb->prefix}ql_user_organizational_roles
             WHERE is_active = 1 AND (context_type = 'global' OR (context_type = 'project' AND context_id IN ({$ids}))) ORDER BY context_id, id"
        ) as $row) {
            if (!isset($people[$row->user_id], $definitions[$row->role_key])) {
                continue;
            }
            if ($row->context_type === 'global') {
                $people[$row->user_id]['global'][] = $row->role_key;
            } else {
                $people[$row->user_id]['projects'][] = [$projects[$row->context_id], $row->role_key];
            }
        }
        return $people;
    }
    
    /**
     * Quantas pessoas têm cada papel, no site ou em algum projeto
     */
    public static function count_people_by_role() {
        global $wpdb;
        
        $count = array_fill_keys(array_keys(QL_Organizational_Roles::get_role_definitions()), 0);
        foreach ($wpdb->get_results(
            "SELECT r.role_key, COUNT(DISTINCT r.user_id) AS people FROM {$wpdb->prefix}ql_user_organizational_roles r
             JOIN {$wpdb->users} u ON u.ID = r.user_id WHERE r.is_active = 1 GROUP BY r.role_key"
        ) as $row) {
            $count[$row->role_key] = (int) $row->people;
        }
        // Toda pessoa cadastrada é participante
        $count['participante'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
        return array_intersect_key($count, QL_Organizational_Roles::get_role_definitions());
    }
    
    /**
     * Pessoa pedida, se a atual puder ver os papéis dela; senão, encerra com erro
     */
    private function get_requested_person() {
        check_ajax_referer('ql_user_roles', 'nonce');
        $user_id = absint($_POST['user_id'] ?? 0);
        $person = $user_id ? ($this->get_people()[$user_id] ?? null) : null;
        if (!$person) {
            wp_send_json_error(['message' => __('Permissões insuficientes', 'quilombo-lab')], 403);
        }
        return $person['user'];
    }
    
    /**
     * Projetos que a pessoa atual administra, separados conforme a outra participa ou não: [[projeto, membro]], [projeto]
     */
    private function split_projects($user_id) {
        $joined = $others = [];
        foreach ($this->get_manageable_projects() as $project) {
            $member = array_values(array_filter($this->get_members($project->id), fn($member) => (int) $member->ID === (int) $user_id))[0] ?? null;
            if ($member) {
                $joined[] = [$project, $member];
            } elseif (!QL_Public::is_collective_project($project->id)) {
                $others[] = $project;
            }
        }
        return [$joined, $others];
    }
    
    public function ajax_user_form() {
        $user = $this->get_requested_person();
        wp_send_json_success(['title' => $user->display_name, 'html' => $this->render_user_form($user)]);
    }
    
    public function render_user_form($user) {
        $definitions = self::get_assignable_roles();
        [$joined, $others] = $this->split_projects($user->ID);
        $global = array_column(QL_Organizational_Roles::get_instance()->get_user_roles($user->ID, 'global'), 'role_key');
        $can_global = current_user_can('manage_options') && QL_Moodle_Push::is_enabled();
        
        ob_start();
        ?>
        <form class="ql-user-roles-form">
            <input type="hidden" name="user_id" value="<?php echo (int) $user->ID; ?>">
            <div style="overflow-x:auto"><table class="widefat striped">
                <thead><tr>
                    <th scope="col"><?php _e('Onde', 'quilombo-lab'); ?></th>
                    <?php foreach ($definitions as $role): ?>
                        <th scope="col" title="<?php echo esc_attr($role['description']); ?>"><?php echo esc_html($role['label']); ?></th>
                    <?php endforeach; ?>
                    <th scope="col"><?php _e('Retirar', 'quilombo-lab'); ?></th>
                </tr></thead>
                <tbody>
                    <tr>
                        <th scope="row"><?php _e('Site inteiro (papéis globais)', 'quilombo-lab'); ?></th>
                        <?php foreach ($definitions as $key => $role): ?>
                            <td><input type="checkbox" name="global[<?php echo esc_attr($key); ?>]" value="1" <?php checked(in_array($key, $global, true)); disabled(!$can_global); ?> aria-label="<?php echo esc_attr(sprintf(__('%s no site inteiro', 'quilombo-lab'), $role['label'])); ?>"></td>
                        <?php endforeach; ?>
                        <td><?php if ($can_global): ?><input type="hidden" name="global_before" value="<?php echo esc_attr(implode(',', $global)); ?>"><?php endif; ?></td>
                    </tr>
                    <?php foreach ($joined as [$project, $member]):
                        $prefix = 'projects[' . (int) $project->id . ']';
                        $roles = $this->get_active_roles($project->id)[$user->ID] ?? [];
                        $locked = $this->get_moodle_locked($project->id)[$user->ID] ?? [];
                        $editable = $this->get_editable_roles($project->id);
                        ?>
                        <tr>
                            <th scope="row"><?php echo esc_html($project->name); ?>
                                <input type="hidden" name="<?php echo $prefix; ?>[before][<?php echo (int) $user->ID; ?>]" value="<?php echo esc_attr(implode(',', array_keys($roles))); ?>"></th>
                            <?php foreach ($definitions as $key => $role): ?>
                                <td><?php $this->render_role_field($prefix, $member, $key, $role['label'], $roles, in_array($key, $editable, true), isset($locked[$key]), false); ?></td>
                            <?php endforeach; ?>
                            <td><?php if (!QL_Public::is_collective_project($project->id)): ?>
                                <input type="checkbox" name="<?php echo $prefix; ?>[remove][]" value="<?php echo (int) $user->ID; ?>" <?php disabled(self::is_enrolment_locked($member)); ?> aria-label="<?php echo esc_attr(sprintf(__('Retirar do projeto %s', 'quilombo-lab'), $project->name)); ?>">
                            <?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($others): ?>
                <p><label><?php _e('Incluir em outro projeto', 'quilombo-lab'); ?>
                    <select name="add_project">
                        <option value=""><?php _e('Nenhum', 'quilombo-lab'); ?></option>
                        <?php foreach ($others as $project): ?>
                            <option value="<?php echo (int) $project->id; ?>"><?php echo esc_html($project->name); ?></option>
                        <?php endforeach; ?>
                    </select></label></p>
            <?php endif; ?>
            <p class="description"><?php _e('A data é o prazo do papel, opcional. Orientação, Documentação e Gestão, e os papéis globais, são atribuídos por um administrador.', 'quilombo-lab'); ?></p>
            <?php echo self::get_push_note(); ?>
            <p><button type="submit" class="button button-primary"><?php _e('Salvar papéis', 'quilombo-lab'); ?></button>
                <span class="ql-user-roles-status" role="status"></span></p>
        </form>
        <?php
        return ob_get_clean();
    }
    
    public function ajax_save_user() {
        $user = $this->get_requested_person();
        set_transient('ql_project_roles_' . get_current_user_id(), $this->save_user($user, wp_unslash($_POST)), 60);
        wp_send_json_success();
    }
    
    /**
     * Gravar a janela de uma pessoa: papéis globais, papéis em cada projeto e inclusão em outro projeto
     */
    public function save_user($user, $data) {
        $messages = [];
        
        foreach ((array) ($data['projects'] ?? []) as $project_id => $project_data) {
            // Só os projetos que a pessoa atual administra, e só a pessoa da janela
            $project_id = absint($project_id);
            if (!self::can_manage($project_id) || !is_array($project_data)) {
                continue;
            }
            unset($project_data['add_email']);
            $project_data['before'] = array_intersect_key((array) ($project_data['before'] ?? []), [$user->ID => 1]);
            $messages[] = $this->save($project_id, $project_data);
        }
        
        if (isset($data['global_before']) && current_user_can('manage_options')) {
            $messages = array_merge($messages, $this->save_global_roles($user->ID, (string) $data['global_before'], (array) ($data['global'] ?? [])));
        }
        
        $add = absint($data['add_project'] ?? 0);
        if ($add && in_array($add, array_map(fn($project) => (int) $project->id, $this->split_projects($user->ID)[1]), true)) {
            if (QL_User_Sync::is_inactive($user->ID)) {
                $messages[] = __('A conta está inativa e não foi incluída no projeto.', 'quilombo-lab');
            } else {
                QL_User::get_instance()->add_user_to_project($user->ID, $add, 'member');
            }
        }
        
        $problems = array_diff(array_unique($messages), [__('Papéis salvos.', 'quilombo-lab')]);
        return $user->display_name . ': ' . ($problems ? implode(' ', $problems) : __('Papéis salvos.', 'quilombo-lab'));
    }
    
    private function save_global_roles($user_id, $before, $wanted) {
        $organizational = QL_Organizational_Roles::get_instance();
        $before = explode(',', $before);
        $error_key = 'ql_global_role_error_' . get_current_user_id();
        $errors = [];
        
        foreach (array_keys(self::get_assignable_roles()) as $key) {
            $want = !empty($wanted[$key]);
            if ($want === in_array($key, $before, true)) {
                continue;
            }
            $done = $want ? $organizational->assign_role_to_user($user_id, $key) : $organizational->remove_role_from_user($user_id, $key);
            if ($done !== true) {
                $errors[] = is_wp_error($done) ? $done->get_error_message() : (get_transient($error_key) ?: __('Alguns papéis não foram salvos.', 'quilombo-lab'));
            }
        }
        delete_transient($error_key);
        return $errors;
    }
    
    // ------------------------------------------------------------------ Gravação
    
    public function handle_save() {
        $project_id = absint($_POST['project_id'] ?? 0);
        if (!$project_id || !QL_Project::get_instance()->get_by_id($project_id) || !self::can_manage($project_id)) {
            wp_die(__('Permissões insuficientes', 'quilombo-lab'), 403);
        }
        check_admin_referer('ql_project_roles_' . $project_id);
        
        $message = $this->save($project_id, wp_unslash($_POST));
        set_transient('ql_project_roles_' . get_current_user_id(), $message, 60);
        wp_safe_redirect(wp_get_referer() ?: self::get_admin_url($project_id));
        exit;
    }
    
    /**
     * Aplicar o quadro. Só muda o que a pessoa alterou na tela e tem permissão de alterar.
     */
    public function save($project_id, $data) {
        global $wpdb;
        
        $organizational = QL_Organizational_Roles::get_instance();
        $editable = $this->get_editable_roles($project_id);
        $is_collective = QL_Public::is_collective_project($project_id);
        $active = $this->get_active_roles($project_id);
        $locked = $this->get_moodle_locked($project_id);
        $removed = $is_collective ? [] : array_map('absint', (array) ($data['remove'] ?? []));
        $table = $wpdb->prefix . 'ql_user_organizational_roles';
        
        $failed = false;
        foreach ($this->get_members($project_id) as $member) {
            $user_id = (int) $member->ID;
            if (!isset($data['before'][$user_id])) {
                continue;
            }
            
            if (in_array($user_id, $removed, true) && !self::is_enrolment_locked($member)) {
                // Quem tem um papel que exige administrador só é retirado por um administrador
                if (!array_diff(array_keys($active[$user_id] ?? []), $editable, ['participante'])) {
                    QL_User::get_instance()->remove_user_from_project($user_id, $project_id);
                }
                continue;
            }
            
            $before = explode(',', (string) $data['before'][$user_id]);
            $changed = false;
            foreach (array_diff($editable, array_keys($locked[$user_id] ?? [])) as $key) {
                $want = !empty($data['roles'][$user_id][$key]);
                if ($want !== in_array($key, $before, true)) {
                    $done = $want
                        ? $organizational->assign_role_to_user($user_id, $key, 'project', $project_id)
                        : $organizational->remove_role_from_user($user_id, $key, 'project', $project_id);
                    $changed = true;
                    $failed = $failed || $done === false || is_wp_error($done);
                }
                if ($want) {
                    $until = (string) ($data['until'][$user_id][$key] ?? '');
                    $until = preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? $until . ' 23:59:59' : null;
                    if ($until !== ($active[$user_id][$key] ?? null)) {
                        $wpdb->update($table, ['expires_at' => $until],
                            ['user_id' => $user_id, 'role_key' => $key, 'context_type' => 'project', 'context_id' => $project_id, 'is_active' => 1]);
                    }
                }
            }
            if ($changed) {
                $this->refresh_member_role($user_id, $project_id);
            }
        }
        
        $email = sanitize_email($data['add_email'] ?? '');
        if ($email && !$is_collective) {
            $user = get_user_by('email', $email);
            if (!$user || QL_User_Sync::is_inactive($user->ID)) {
                return __('Papéis salvos. Nenhuma conta ativa tem o e-mail informado.', 'quilombo-lab');
            }
            if (!in_array((int) $user->ID, array_map('intval', array_column($this->get_members($project_id), 'ID')), true)) {
                QL_User::get_instance()->add_user_to_project($user->ID, $project_id, 'member');
            }
        }
        if ($failed) {
            return __('Alguns papéis não foram salvos.', 'quilombo-lab');
        }
        return __('Papéis salvos.', 'quilombo-lab');
    }
}
