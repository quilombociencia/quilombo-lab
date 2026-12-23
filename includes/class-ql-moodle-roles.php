<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Papéis do Moodle na lista de papéis do WordPress.
 *
 * Cada um recebe as permissões do papel do WordPress mais parecido. No Moodle o papel vale em um curso;
 * no WordPress, no site inteiro: por isso a equivalência é sempre a mais restrita, e nunca Administrador.
 * Quem os determina é o Moodle: são as atribuições globais feitas nele, que também são os papéis do coletivo.
 * Os papéis de um projeto valem só nele e não aparecem aqui. Participante é toda pessoa cadastrada.
 * O caminho contrário não existe: nenhum papel do WordPress é criado no Moodle.
 */
class QL_Moodle_Roles {
    
    const PREFIX = 'moodle_';
    const BASES_OPTION = 'ql_moodle_role_bases';
    const APPLIED_OPTION = 'ql_moodle_roles_applied';
    
    /** Papel do Moodle => papel do WordPress com as mesmas permissões, conforme o Modelo Organizativo */
    const DEFAULT_BASES = [
        'editingteacher' => 'author', // Guia
        'orientacao' => 'author',
        'operacao' => 'author',
        'comunicacao' => 'author',
        'documentacao' => 'author',
        'gestao' => 'author',
        'student' => 'subscriber'     // Participante
    ];
    
    /** Nomes técnicos que um Moodle já configurado pode usar para os papéis do Modelo Organizativo */
    const ALIASES = [
        'teacher' => 'orientacao',
        'operator' => 'operacao',
        'communicator' => 'comunicacao',
        'documenting' => 'documentacao',
        'manager' => 'gestao'
    ];
    
    private static $instance = null;
    
    /** Alteração feita pelo próprio plugin */
    private $updating = false;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Depois que os papéis de origem recebem as permissões do plugin
        add_action('init', [$this, 'register_roles'], 100);
        
        add_action('admin_notices', [$this, 'render_error']);
        add_action('set_user_role', [$this, 'on_wp_role_set'], 20, 3);
        add_action('ql_organizational_role_assigned', [$this, 'on_collective_role_changed'], 10, 3);
        add_action('ql_organizational_role_removed', [$this, 'on_collective_role_changed'], 10, 3);
    }
    
    /**
     * Só os 7 papéis do Modelo Organizativo
     */
    public static function get_shortnames() {
        return array_keys(self::DEFAULT_BASES);
    }
    
    /**
     * Papel com o nome técnico da lista. "manager" só é Gestão quando se chama Gestão no Moodle:
     * o Gerente comum fica de fora. O mesmo vale para os demais.
     */
    public static function canonical_role($role) {
        $shortname = self::ALIASES[$role['shortname']] ?? '';
        $known = get_option(QL_Moodle_Push::ROLE_IDS_OPTION, [])[$shortname] ?? 0;
        
        if ($shortname && $shortname === strtolower(remove_accents(trim($role['name'])))
            && (!$known || (int) $known === (int) $role['roleid'])) {
            $role['shortname'] = $shortname;
        }
        return $role;
    }
    
    /**
     * Papéis do WordPress que podem servir de equivalente
     */
    public static function get_allowed_bases() {
        return ['editor', 'author', 'contributor', 'subscriber'];
    }
    
    /**
     * Papel equivalente do WordPress. Papéis próprios do Moodle começam como Assinante.
     */
    public static function get_base($shortname) {
        $base = get_option(self::BASES_OPTION, [])[$shortname] ?? (self::DEFAULT_BASES[$shortname] ?? 'subscriber');
        return in_array($base, self::get_allowed_bases(), true) ? $base : 'subscriber';
    }
    
    /**
     * Trocar "moodle_..." pelo papel equivalente; os demais papéis não mudam
     */
    public static function to_wp_role($role) {
        return strpos($role, self::PREFIX) === 0 ? self::get_base(substr($role, strlen(self::PREFIX))) : $role;
    }
    
    public static function get_label($shortname) {
        $definitions = QL_Organizational_Roles::get_role_definitions();
        $key = array_search($shortname, QL_Moodle_Integration::ROLE_MAPPING_QL_TO_MOODLE, true);
        return 'Moodle: ' . ($definitions[$key]['label'] ?? $shortname);
    }
    
    /**
     * Criar ou atualizar os papéis, só quando algo mudou
     */
    public function register_roles() {
        $applied = get_option(self::APPLIED_OPTION, []);
        $current = $applied;
        
        foreach (self::get_shortnames() as $shortname) {
            $base = get_role(self::get_base($shortname));
            if (!$base) {
                continue;
            }
            
            $role = self::PREFIX . $shortname;
            $label = self::get_label($shortname);
            $signature = md5(wp_json_encode([$label, $base->capabilities]));
            
            if (get_role($role) && ($applied[$role] ?? '') === $signature) {
                continue;
            }
            
            // As pessoas mantêm o papel: a ligação é pelo nome interno
            remove_role($role);
            add_role($role, $label, $base->capabilities);
            $current[$role] = $signature;
        }
        
        // Papéis de fora da lista
        foreach (array_diff_key($current, array_flip(array_map(fn($shortname) => self::PREFIX . $shortname, self::get_shortnames()))) as $role => $signature) {
            remove_role($role);
            unset($current[$role]);
        }
        
        if ($current !== $applied) {
            update_option(self::APPLIED_OPTION, $current);
        }
    }
    
    /**
     * Papéis do coletivo entre os papéis do WordPress: ['moodle_editingteacher' => 'guia', ...]
     */
    private static function get_collective_map() {
        $map = [];
        foreach (QL_Moodle_Integration::ROLE_MAPPING_QL_TO_MOODLE as $key => $shortname) {
            if ($key !== 'participante') {
                $map[self::PREFIX . $shortname] = $key;
            }
        }
        return $map;
    }
    
    /**
     * Função escolhida em Usuários: dar ou retirar o papel global no Moodle. Se ele não aceitar, nada muda.
     *
     * O WordPress troca todos os papéis pelo escolhido, mesmo quando só o nome foi editado. A tela mostra
     * o primeiro papel da pessoa: se ele não mudou, os demais são mantidos.
     */
    public function on_wp_role_set($user_id, $role, $old_roles) {
        if ($this->updating) {
            return;
        }
        
        $map = self::get_collective_map();
        $organizational = QL_Organizational_Roles::get_instance();
        $old_roles = array_values((array) $old_roles);
        
        if (current_user_can('promote_users') && $role !== ($old_roles[0] ?? '') && $role !== 'administrator') {
            if (isset($map[$role]) && !$organizational->user_has_role($user_id, $map[$role])
                && is_wp_error($organizational->assign_role_to_user($user_id, $map[$role]))) {
                $this->restore_roles($user_id, $old_roles);
                return;
            }
            foreach (array_intersect_key($map, array_flip($old_roles)) as $wp_role => $key) {
                if ($wp_role !== $role) {
                    $organizational->remove_role_from_user($user_id, $key);
                }
            }
        }
        $this->sync_wp_roles($user_id);
    }
    
    private function restore_roles($user_id, $roles) {
        $user = get_userdata($user_id);
        $this->updating = true;
        $user->set_role(array_shift($roles) ?: 'subscriber');
        array_map([$user, 'add_role'], $roles);
        $this->updating = false;
    }
    
    public function render_error() {
        $key = 'ql_global_role_error_' . get_current_user_id();
        $message = get_transient($key);
        if ($message) {
            delete_transient($key);
            echo '<div class="notice notice-error is-dismissible"><p>Quilombo Lab: ' . esc_html($message) . '</p></div>';
        }
    }
    
    public function on_collective_role_changed($user_id, $role_key, $context_type) {
        if ($context_type === 'global') {
            $this->sync_wp_roles($user_id);
        }
    }
    
    /**
     * Deixar os papéis do WordPress iguais aos do coletivo. Administradores não mudam.
     * $all: retirar também os que nunca vieram do Moodle; só depois de lê-lo.
     */
    private function sync_wp_roles($user_id, $all = false) {
        global $wpdb;
        
        $user = get_userdata($user_id);
        if (!$user || $this->updating || in_array('administrator', $user->roles, true)) {
            return;
        }
        
        $known = array_column($wpdb->get_results($wpdb->prepare(
            "SELECT role_key, MAX(is_active) AS is_active FROM {$wpdb->prefix}ql_user_organizational_roles
             WHERE user_id = %d AND context_type = 'global' GROUP BY role_key",
            $user_id
        )), 'is_active', 'role_key');
        
        $this->updating = true;
        try {
            foreach (self::get_collective_map() as $wp_role => $key) {
                $has = in_array($wp_role, $user->roles, true);
                if (!$has && !empty($known[$key]) && get_role($wp_role)) {
                    $user->add_role($wp_role);
                } elseif ($has && empty($known[$key]) && ($all || isset($known[$key]))) {
                    $user->remove_role($wp_role);
                    if (!$user->roles) {
                        $user->add_role('subscriber');
                    }
                }
            }
        } finally {
            $this->updating = false;
        }
    }
    
    /**
     * Rotina, depois de ler o Moodle: conferir todas as pessoas que têm algum papel do coletivo
     */
    public function sync_all() {
        global $wpdb;
        
        $this->register_roles();
        $keys = self::get_collective_map();
        $user_ids = array_merge(
            get_users(['fields' => 'ID', 'role__in' => array_keys($keys)]),
            $wpdb->get_col("SELECT DISTINCT user_id FROM {$wpdb->prefix}ql_user_organizational_roles WHERE context_type = 'global' AND role_key <> 'participante'")
        );
        foreach (array_unique(array_map('intval', $user_ids)) as $user_id) {
            $this->sync_wp_roles($user_id, true);
        }
    }
    
    public static function save_bases($posted) {
        $bases = [];
        foreach (self::get_shortnames() as $shortname) {
            $base = sanitize_key($posted[$shortname] ?? '');
            if (in_array($base, self::get_allowed_bases(), true)) {
                $bases[$shortname] = $base;
            }
        }
        update_option(self::BASES_OPTION, $bases);
    }
    
    /**
     * Linha do formulário na página do Moodle
     */
    public static function render_settings_row() {
        $names = wp_roles()->get_names();
        ?>
        <tr>
            <th scope="row"><?php _e('Papéis do Moodle no WordPress', 'quilombo-lab'); ?></th>
            <td>
                <?php foreach (self::get_shortnames() as $shortname): ?>
                    <label style="display:block;margin-bottom:8px">
                        <span style="display:inline-block;min-width:240px"><?php echo esc_html(self::get_label($shortname)); ?></span>
                        <select name="role_bases[<?php echo esc_attr($shortname); ?>]">
                            <?php foreach (self::get_allowed_bases() as $base): ?>
                                <option value="<?php echo esc_attr($base); ?>" <?php selected(self::get_base($shortname), $base); ?>><?php echo esc_html(translate_user_role($names[$base] ?? $base)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endforeach; ?>
                <p class="description"><?php _e('Permissões que cada papel do Moodle tem no WordPress, no site inteiro. A atribuição global no Moodle determina quem os tem, aqui e no Projeto do Coletivo. Dar um deles em Usuários é atribuí-lo no Moodle. Nenhum papel do WordPress é criado no Moodle.', 'quilombo-lab'); ?></p>
            </td>
        </tr>
        <?php
    }
}
