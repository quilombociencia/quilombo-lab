<?php
namespace local_quilombolab\external;

use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_quilombolab\course_type;

/**
 * Criar a trilha de um pedido aprovado no Laboratório: oculta, na categoria do tipo e com quem pediu como guia.
 *
 * O número de identificação do curso guarda o pedido. Repetir a chamada devolve a mesma trilha.
 */
class create_course extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([
            'request' => new external_value(PARAM_ALPHANUMEXT, 'Unique key of the request'),
            'type' => new external_value(PARAM_ALPHA, 'aprendizagem, pesquisa or criacao'),
            'name' => new external_value(PARAM_RAW, 'Course full name'),
            'summary' => new external_value(PARAM_RAW, 'Course summary, plain text'),
            'userid' => new external_value(PARAM_INT, 'User who guides the course'),
        ]);
    }

    public static function execute($request, $type, $name, $summary, $userid) {
        global $CFG, $DB;
        $params = self::validate_parameters(self::execute_parameters(),
            ['request' => $request, 'type' => $type, 'name' => $name, 'summary' => $summary, 'userid' => $userid]);
        $params['name'] = clean_param($params['name'], PARAM_TEXT);
        $context = context_system::instance();
        self::validate_context($context);
        require_capability('moodle/course:create', $context);
        require_capability('moodle/role:assign', $context);
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/enrollib.php');

        $user = $DB->get_record('user', ['id' => $params['userid'], 'deleted' => 0, 'suspended' => 0]);
        $roleid = ensure_roles::get_ids()['editingteacher'] ?? 0;
        $categoryid = course_type::get_categories()[$params['type']] ?? 0;
        if ($params['request'] === '' || trim($params['name']) === '' || !$user || isguestuser($user) || !$roleid || !$categoryid) {
            throw new \invalid_parameter_exception('request, name, userid or type');
        }

        $idnumber = 'quilombolab_' . $params['request'];
        $lock = \core\lock\lock_config::get_lock_factory('local_quilombolab')->get_lock('course_' . $params['request'], 15);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            $course = $DB->get_record('course', ['idnumber' => $idnumber]);
            $created = !$course;
            $course = $course ?: \create_course(self::get_settings($params, $idnumber, $categoryid));
            self::enrol($course, $user->id, $roleid);
        } finally {
            $lock->release();
        }
        return ['courseid' => (int) $course->id, 'created' => $created];
    }

    /** As configurações padrão do Moodle para trilhas novas, como nos pedidos aprovados pelo próprio Moodle. */
    private static function get_settings(array $params, string $idnumber, int $categoryid): \stdClass {
        global $DB;
        $defaults = get_config('moodlecourse');
        $data = (object) [
            'fullname' => \core_text::substr(trim($params['name']), 0, 254),
            'idnumber' => $idnumber,
            'category' => $categoryid,
            'summary' => text_to_html(s($params['summary']), false, false),
            'summaryformat' => FORMAT_HTML,
            'visible' => 0,
            'startdate' => usergetmidnight(time()),
        ];
        foreach (['format', 'newsitems', 'showgrades', 'showreports', 'maxbytes', 'groupmode', 'groupmodeforce', 'lang', 'enablecompletion', 'numsections'] as $setting) {
            if (isset($defaults->$setting)) {
                $data->$setting = $defaults->$setting;
            }
        }
        $short = \core_text::substr($data->fullname, 0, 90);
        for ($data->shortname = $short, $i = 2; $DB->record_exists('course', ['shortname' => $data->shortname]); $i++) {
            $data->shortname = "$short ($i)";
        }
        return $data;
    }

    /** Guia da trilha. Quem já é não muda. */
    private static function enrol(\stdClass $course, int $userid, int $roleid): void {
        global $DB;
        $plugin = enrol_get_plugin('manual');
        if (!$plugin) {
            throw new \moodle_exception('manualpluginnotinstalled', 'enrol_manual');
        }
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', IGNORE_MULTIPLE);
        if (!$instance) {
            $instance = $DB->get_record('enrol', ['id' => $plugin->add_default_instance($course)], '*', MUST_EXIST);
        }
        if ($instance->status != ENROL_INSTANCE_ENABLED) {
            $plugin->update_status($instance, ENROL_INSTANCE_ENABLED);
        }
        $plugin->enrol_user($instance, $userid, $roleid, 0, 0, ENROL_USER_ACTIVE);
    }

    public static function execute_returns() {
        return new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'created' => new external_value(PARAM_BOOL, 'False if the course of this request already existed'),
        ]);
    }
}
