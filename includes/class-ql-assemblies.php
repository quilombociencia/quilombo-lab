<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Assembleias: cada trilha da categoria Assembleia do Moodle é uma instância, com os inscritos como participantes.
 *
 * As datas da trilha definem o estado: convocada antes do início, ativa até o fim e, depois, encerrada.
 */
class QL_Assemblies {
    
    const TYPE = 'assembleia';
    const HOOK = 'ql_assembly_dates';
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        // Antes dos grupos e depois das inscrições
        add_action('ql_moodle_groups_sync', [$this, 'refresh'], 8, 0);
        add_action(self::HOOK, [$this, 'refresh'], 10, 0);
    }
    
    public static function get_status_labels() {
        return [
            'scheduled' => __('Convocada', 'quilombo-lab'),
            'active' => __('Em andamento', 'quilombo-lab'),
            'completed' => __('Encerrada', 'quilombo-lab')
        ];
    }
    
    /** Início e fim, para mostrar; vazio se não vem de uma trilha */
    public static function get_period($assembly) {
        $metadata = json_decode($assembly->metadata ?: '{}', true) ?: [];
        return empty($metadata['starts_at']) ? '' : sprintf(
            __('de %1$s a %2$s', 'quilombo-lab'),
            wp_date('d/m/Y H:i', $metadata['starts_at']), wp_date('d/m/Y H:i', $metadata['ends_at'])
        );
    }
    
    /**
     * Criar ou atualizar a assembleia de uma trilha. Se a trilha mudou de categoria, a assembleia é arquivada.
     */
    public function sync_from_course($project_id, $course, $trilha_type) {
        global $wpdb;
        $table = $wpdb->prefix . 'ql_instances';
        $is_assembly = $trilha_type === self::TYPE;
        $assembly = $this->find('$.moodle_course_id', $course['id']);
        if (!$assembly && !$is_assembly) {
            return;
        }
        
        $starts_at = (int) ($course['startdate'] ?? 0);
        $data = [
            'name' => sanitize_text_field(html_entity_decode($course['fullname'], ENT_QUOTES, 'UTF-8')),
            'description' => sanitize_textarea_field(html_entity_decode(wp_strip_all_tags($course['summary'] ?? ''), ENT_QUOTES, 'UTF-8')),
            'project_id' => (int) $project_id,
            'metadata' => wp_json_encode(array_merge($assembly ? (json_decode($assembly->metadata, true) ?: []) : [], [
                'source' => 'moodle_course',
                'moodle_course_id' => (int) $course['id'],
                'project_id' => (int) $project_id,
                'is_assembly' => $is_assembly,
                'starts_at' => $starts_at,
                // Sem data de fim, vale só no dia do início: a assembleia não pode ficar aberta para sempre
                'ends_at' => (int) ($course['enddate'] ?? 0) ?: ($starts_at ? self::end_of_day($starts_at) : 0)
            ]))
        ];
        
        if ($assembly) {
            $wpdb->update($table, $data, ['id' => $assembly->id]);
            $id = (int) $assembly->id;
        } else {
            $created = $wpdb->insert($table, $data + [
                'type' => self::TYPE,
                'slug' => 'assembleia-trilha-' . (int) $course['id'],
                'status' => 'scheduled',
                'creator_id' => 1, // Sistema
                'settings' => wp_json_encode(['source' => 'moodle'])
            ]);
            if (!$created) {
                error_log('Quilombo Lab: a assembleia da trilha ' . (int) $course['id'] . ' não foi criada: ' . $wpdb->last_error);
                return;
            }
            $id = (int) $wpdb->insert_id;
            do_action('ql_instance_created', $id, self::TYPE, $data);
        }
        $this->update_status(QL_Instances::get_instance()->get_instance_by_id($id));
    }
    
    private static function end_of_day($timestamp) {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(wp_timezone())->setTime(23, 59, 59)->getTimestamp();
    }
    
    private function find($path, $value) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_instances
             WHERE type = %s AND status <> 'deleted' AND JSON_VALUE(metadata, '$.source') = 'moodle_course' AND JSON_VALUE(metadata, %s) = %d
             ORDER BY id LIMIT 1",
            self::TYPE, $path, $value
        ));
    }
    
    /**
     * Igualar os participantes aos inscritos na trilha. Quem foi incluído à mão no WordPress fica,
     * e a lista de uma assembleia encerrada não muda mais: é o registro de quem participou.
     * @param bool $complete a lista de inscritos veio inteira
     */
    public function sync_members($project_id, $user_ids, $complete) {
        global $wpdb;
        $assembly = $this->find('$.project_id', $project_id);
        if (!$assembly || $assembly->status === 'archived') {
            return;
        }
        $instances = QL_Instances::get_instance();
        $current = array_column($instances->get_instance_members($assembly->id), null, 'user_id');
        if ($assembly->status === 'completed' && $current) {
            return;
        }
        $expected = array_fill_keys(array_map('intval', $user_ids), true);
        
        foreach (array_diff_key($expected, $current) as $user_id => $unused) {
            if ($instances->add_member_to_instance($assembly->id, $user_id, 'member') === true) {
                $wpdb->update($wpdb->prefix . 'ql_instance_members', ['metadata' => wp_json_encode(['source' => 'moodle'])],
                    ['instance_id' => $assembly->id, 'user_id' => $user_id]);
            }
        }
        if ($complete) {
            foreach (array_diff_key($current, $expected) as $user_id => $member) {
                if ((json_decode($member->metadata ?: '{}', true)['source'] ?? '') === 'moodle') {
                    $instances->remove_member_from_instance($assembly->id, $user_id);
                }
            }
        }
    }
    
    /** Abrir e encerrar nas datas. Roda no horário marcado e, por garantia, a cada 15 minutos */
    public function refresh() {
        global $wpdb;
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ql_instances
             WHERE type = %s AND status <> 'deleted' AND JSON_VALUE(metadata, '$.source') = 'moodle_course'", self::TYPE
        )) as $assembly) {
            $this->update_status($assembly);
        }
    }
    
    private function update_status($assembly) {
        global $wpdb;
        $metadata = json_decode($assembly->metadata, true) ?: [];
        $project_status = $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(status, '') FROM {$wpdb->prefix}ql_projects WHERE id = %d", $assembly->project_id
        ));
        
        if (empty($metadata['is_assembly']) || $project_status === null || $project_status === 'archived') {
            $status = 'archived';
        } elseif (!$metadata['starts_at'] || time() < $metadata['starts_at']) {
            $status = 'scheduled';
        } else {
            $status = time() <= $metadata['ends_at'] ? 'active' : 'completed';
        }
        // A próxima mudança, na hora certa
        wp_clear_scheduled_hook(self::HOOK, [(int) $assembly->id]);
        if ($status === 'scheduled' && $metadata['starts_at']) {
            wp_schedule_single_event($metadata['starts_at'], self::HOOK, [(int) $assembly->id]);
        } elseif ($status === 'active') {
            wp_schedule_single_event($metadata['ends_at'] + 1, self::HOOK, [(int) $assembly->id]);
        }
        if ($status === $assembly->status) {
            return;
        }
        $wpdb->update($wpdb->prefix . 'ql_instances', ['status' => $status], ['id' => $assembly->id]);
        
        // O coletivo entra no Modo Assembleia quando ela começa e sai quando termina
        if ($status === 'active' || $assembly->status === 'active') {
            QL_Governance_Modes::get_instance()->follow_assembly((int) $assembly->id, $status === 'active');
        }
    }
}
