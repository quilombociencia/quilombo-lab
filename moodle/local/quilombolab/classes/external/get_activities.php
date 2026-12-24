<?php
namespace local_quilombolab\external;

use context_system;
use core_availability\info_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Atividades das trilhas com acompanhamento de conclusão, e quem já concluiu cada uma.
 *
 * Só conta quem o Moodle acompanha na trilha (estudantes com inscrição ativa) e tem acesso à atividade.
 * Trilha que não existe mais fica fora da resposta; sem atividades acompanhadas, vem com a lista vazia.
 */
class get_activities extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([
            'courseids' => new external_multiple_structure(new external_value(PARAM_INT, 'Course id')),
        ]);
    }

    public static function execute($courseids) {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');

        ['courseids' => $courseids] = self::validate_parameters(self::execute_parameters(), ['courseids' => $courseids]);
        $context = context_system::instance();
        self::validate_context($context);
        require_capability('moodle/role:assign', $context);

        $result = [];
        foreach (array_unique($courseids) as $courseid) {
            if ($course = $DB->get_record('course', ['id' => $courseid])) {
                $result[] = ['courseid' => (int) $course->id, 'activities' => self::get_course_activities($course)];
            }
        }
        return $result;
    }

    private static function get_course_activities(\stdClass $course): array {
        global $DB;

        $completion = new \completion_info($course);
        if (!$completion->is_enabled()) {
            return [];
        }
        $modinfo = get_fast_modinfo($course);
        $cms = array_filter($modinfo->get_cms(), fn($cm) => $cm->completion != COMPLETION_TRACKING_NONE && !$cm->deletioninprogress);
        if (!$cms) {
            return [];
        }

        $tracked = $completion->get_tracked_users();
        $done = [];
        [$insql, $params] = $DB->get_in_or_equal(array_keys($cms), SQL_PARAMS_NAMED);
        $records = $DB->get_recordset_select('course_modules_completion', "coursemoduleid $insql", $params, '',
            'id, coursemoduleid, userid, completionstate, timemodified');
        foreach ($records as $record) {
            if (in_array((int) $record->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true)) {
                $done[$record->coursemoduleid][$record->userid] = (int) $record->timemodified;
            }
        }
        $records->close();

        $activities = [];
        // Na ordem em que aparecem na trilha.
        foreach ($modinfo->get_sections() as $cmids) {
            foreach ($cmids as $cmid) {
                if (!isset($cms[$cmid])) {
                    continue;
                }
                $cm = $cms[$cmid];
                $dates = (array) $cm->customdata;
                $users = (new info_module($cm))->filter_user_list($tracked);
                $activities[] = [
                    'cmid' => (int) $cm->id,
                    'name' => html_entity_decode(format_string($cm->name, true, ['context' => $cm->context]), ENT_QUOTES, 'UTF-8'),
                    'type' => $cm->modname,
                    'typename' => (string) $cm->modfullname,
                    'section' => html_entity_decode((string) get_section_name($course, $cm->get_section_info()), ENT_QUOTES, 'UTF-8'),
                    'description' => self::get_description($cm),
                    'url' => $cm->url ? $cm->url->out(false) : (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
                    'visible' => (bool) $cm->visible,
                    'opens' => self::first_date($dates, ['allowsubmissionsfromdate', 'timeopen', 'timeavailablefrom', 'submissionstart']),
                    'due' => self::first_date($dates, ['duedate', 'timeclose', 'deadline', 'timeavailableto', 'submissionend', 'cutoffdate'])
                        ?: (int) $cm->completionexpected,
                    'users' => array_values(array_map(fn($user) => [
                        'userid' => (int) $user->id,
                        'completed' => $done[$cm->id][$user->id] ?? 0,
                    ], $users)),
                ];
            }
        }
        return $activities;
    }

    private static function first_date(array $dates, array $keys): int {
        foreach ($keys as $key) {
            if (!empty($dates[$key]) && is_numeric($dates[$key])) {
                return (int) $dates[$key];
            }
        }
        return 0;
    }

    private static function get_description(\cm_info $cm): string {
        global $DB;
        if (!plugin_supports('mod', $cm->modname, FEATURE_MOD_INTRO, true)) {
            return '';
        }
        $intro = (string) $DB->get_field($cm->modname, 'intro', ['id' => $cm->instance]);
        // Sem formatação nem arquivos: os endereços deles só valem dentro do Moodle.
        $text = strip_tags(preg_replace('~<br\b[^>]*>|</(p|div|li|tr|h[1-6]|blockquote)>~i', "\n", $intro));
        $text = preg_replace(['/[ \t\x{00A0}]+/u', '/ *\n\s*/'], [' ', "\n"], html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
        return \core_text::substr(trim($text), 0, 2000);
    }

    public static function execute_returns() {
        return new external_multiple_structure(new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'activities' => new external_multiple_structure(new external_single_structure([
                'cmid' => new external_value(PARAM_INT, 'Course module id'),
                'name' => new external_value(PARAM_RAW, 'Name'),
                'type' => new external_value(PARAM_PLUGIN, 'Module'),
                'typename' => new external_value(PARAM_RAW, 'Localised module name'),
                'section' => new external_value(PARAM_RAW, 'Section name'),
                'description' => new external_value(PARAM_RAW, 'Description, as plain text'),
                'url' => new external_value(PARAM_URL, 'Address'),
                'visible' => new external_value(PARAM_BOOL, 'Whether participants can see it'),
                'opens' => new external_value(PARAM_INT, 'Opening time, 0 if none'),
                'due' => new external_value(PARAM_INT, 'Due time, 0 if none'),
                'users' => new external_multiple_structure(new external_single_structure([
                    'userid' => new external_value(PARAM_INT, 'User id'),
                    'completed' => new external_value(PARAM_INT, 'Completion time, 0 if not completed'),
                ])),
            ])),
        ]));
    }
}
