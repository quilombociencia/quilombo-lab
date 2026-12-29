<?php
namespace local_quilombolab;

use core_user\output\myprofile\category;
use core_user\output\myprofile\node;
use core_user\output\myprofile\tree;
use local_quilombolab\external\ensure_roles;

/** Papéis do Modelo Organizativo nos perfis do Moodle. */
class profile {

    /**
     * Deixar os papéis aparecerem nos perfis e nas listas de participantes.
     *
     * O Moodle só mostra os papéis de profileroles e, deles, os que a pessoa do perfil pode ver. Cada papel é tratado
     * uma única vez: se a administração o esconder depois, ele continua escondido.
     */
    public static function show_roles(): void {
        global $CFG, $DB;
        $ids = array_filter(ensure_roles::get_ids());
        $done = array_filter(explode(',', (string) get_config('local_quilombolab', 'shownroles')));
        $new = array_diff($ids, $done);
        if (!$new) {
            return;
        }

        $shown = array_filter(array_map('trim', explode(',', (string) $CFG->profileroles)));
        set_config('profileroles', implode(',', array_unique(array_merge($shown, $new))));

        // Quem só tem papel do coletivo não tem o de estudante: nesse caso vale o papel de todo usuário.
        $viewers = array_unique(array_filter(array_merge(array_values($ids), [(int) $CFG->defaultuserroleid, (int) $CFG->defaultfrontpageroleid])));
        foreach ($viewers as $viewer) {
            // Um papel novo também precisa ver os que já existiam.
            foreach (in_array($viewer, $new) ? $ids : $new as $id) {
                if (!$DB->record_exists('role_allow_view', ['roleid' => $viewer, 'allowview' => $id])) {
                    core_role_set_view_allowed($viewer, $id);
                }
            }
        }
        set_config('shownroles', implode(',', array_unique(array_merge($done, $new))), 'local_quilombolab');
    }

    /** No perfil completo, que no Moodle não mostra papéis. No perfil de cada trilha, ele mesmo mostra. */
    public static function add_to(tree $tree, \stdClass $user, bool $iscurrentuser): void {
        global $CFG, $DB;
        $ids = array_intersect(ensure_roles::get_ids(), array_map('trim', explode(',', (string) $CFG->profileroles)));
        if (!$ids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_values($ids), SQL_PARAMS_NAMED);
        $found = $DB->get_records_sql(
            "SELECT DISTINCT " . $DB->sql_concat('c.id', "'-'", 'r.id') . " AS k, c.contextlevel, c.instanceid, r.id, r.name, r.shortname, r.sortorder
               FROM {role_assignments} ra
               JOIN {role} r ON r.id = ra.roleid
               JOIN {context} c ON c.id = ra.contextid
              WHERE ra.userid = :userid AND ra.roleid $insql AND c.contextlevel IN (:system, :course)
           ORDER BY r.sortorder",
            $params + ['userid' => $user->id, 'system' => CONTEXT_SYSTEM, 'course' => CONTEXT_COURSE]
        );
        // A página inicial é a trilha do coletivo.
        $collective = $courses = [];
        foreach ($found as $role) {
            if ((int) $role->contextlevel === CONTEXT_SYSTEM || (int) $role->instanceid === (int) SITEID) {
                $collective[$role->id] = role_get_name($role, \context_system::instance());
            } else {
                $courses[$role->instanceid][$role->id] = $role;
            }
        }

        $nodes = [];
        if ($collective) {
            $nodes[] = new node('quilombolab_roles', 'collectiveroles', get_string('collectiveroles', 'local_quilombolab'), null, null,
                s(implode(', ', $collective)));
        }
        $items = $courses ? self::list_courses($user, $iscurrentuser, $courses) : [];
        if ($items) {
            $nodes[] = new node('quilombolab_roles', 'courseroles', get_string('courseroles', 'local_quilombolab'), null, null,
                \html_writer::alist($items));
        }
        if ($nodes) {
            $tree->add_category(new category('quilombolab_roles', get_string('organizationalroles', 'local_quilombolab'), 'contact'));
            array_map([$tree, 'add_node'], $nodes);
        }
    }

    /** As mesmas trilhas que o Moodle lista neste perfil. */
    private static function list_courses(\stdClass $user, bool $iscurrentuser, array $roles): array {
        global $CFG;
        $hidden = has_capability('moodle/user:viewhiddendetails', \context_system::instance()) ? [] : explode(',', (string) $CFG->hiddenuserfields);
        if (!$iscurrentuser && in_array('mycourses', $hidden, true)) {
            return [];
        }
        $items = [];
        foreach (enrol_get_all_users_courses($user->id, true) as $course) {
            $context = \context_course::instance($course->id);
            if (!isset($roles[$course->id]) || (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context))) {
                continue;
            }
            $names = array_map(fn($role) => role_get_name($role, $context), $roles[$course->id]);
            $url = new \moodle_url('/user/view.php', ['id' => $user->id, 'course' => $course->id]);
            $items[] = \html_writer::link($url, $context->get_context_name(false)) . ': ' . s(implode(', ', $names));
        }
        return $items;
    }
}
