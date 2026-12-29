<?php
namespace local_quilombolab;

use context_module;

/**
 * Repositório de documentos do projeto: uma atividade Pasta em cada trilha, cujos arquivos aparecem na página do projeto
 * no Laboratório.
 *
 * A pasta é reconhecida pelo número de identificação da atividade ou, se alguém o apagar, pela que foi criada aqui.
 * Nome, descrição e lugar na trilha podem ser mudados à vontade. Uma pasta excluída é criada de novo, vazia.
 */
class repository {

    const IDNUMBER = 'quilombolab_documentos';

    /** A pasta da trilha, ou null. */
    public static function find(\stdClass $course): ?\cm_info {
        $folders = get_fast_modinfo($course)->get_instances_of('folder');
        $folders = array_filter($folders, fn($cm) => !$cm->deletioninprogress);
        $marked = array_filter($folders, fn($cm) => $cm->idnumber === self::IDNUMBER);
        if (!$marked) {
            $cmid = (int) get_config('local_quilombolab', "folder_{$course->id}");
            $marked = array_filter($folders, fn($cm) => (int) $cm->id === $cmid);
        }
        // Uma pasta restaurada da lixeira pode conviver com a que foi criada no lugar dela: vale a que tem arquivos.
        foreach ($marked as $cm) {
            if (self::get_files($cm)) {
                return $cm;
            }
        }
        return $marked ? reset($marked) : null;
    }

    /** A pasta da trilha, criada se faltar. */
    public static function ensure(\stdClass $course): \cm_info {
        $lock = \core\lock\lock_config::get_lock_factory('local_quilombolab')->get_lock("folder_{$course->id}", 15);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            $cm = self::find($course) ?? self::create($course);
            self::allow_documentation($cm);
            return $cm;
        } finally {
            $lock->release();
        }
    }

    private static function create(\stdClass $course): \cm_info {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');

        // Na página inicial, só aparece o que está na seção 1.
        [$module] = can_add_moduleinfo($course, 'folder', $course->id == SITEID ? 1 : 0);
        $lang = $course->lang ?: $CFG->lang;
        $string = fn($name) => get_string_manager()->get_string($name, 'local_quilombolab', null, $lang);
        $info = add_moduleinfo((object) [
            'modulename' => 'folder',
            'module' => $module->id,
            'name' => $string('documents'),
            'introeditor' => ['text' => $string('documents_intro'), 'format' => FORMAT_HTML, 'itemid' => IGNORE_FILE_MERGE],
            'showdescription' => 1,
            'cmidnumber' => self::IDNUMBER,
            'section' => $course->id == SITEID ? 1 : 0,
            'visible' => 1,
            'files' => 0,
            'display' => 0,
            'showexpanded' => 1,
            'showdownloadfolder' => 1,
            'forcedownload' => 1,
            // Sem acompanhamento de conclusão: não é uma tarefa.
            'completion' => COMPLETION_TRACKING_NONE,
        ], $course);
        set_config("folder_{$course->id}", $info->coursemodule, 'local_quilombolab');
        return get_fast_modinfo($DB->get_record('course', ['id' => $course->id], '*', MUST_EXIST))->get_cm($info->coursemodule);
    }

    /** O papel Documentação cuida dos arquivos desta pasta. Vale só nela, e uma permissão já definida ali não muda. */
    private static function allow_documentation(\cm_info $cm): void {
        global $DB;
        $roleid = external\ensure_roles::get_ids()['documentacao'] ?? 0;
        $context = context_module::instance($cm->id);
        $capability = 'mod/folder:managefiles';
        if ($roleid && !$DB->record_exists('role_capabilities', ['roleid' => $roleid, 'contextid' => $context->id, 'capability' => $capability])) {
            assign_capability($capability, CAP_ALLOW, $roleid, $context->id);
        }
    }

    /** Todos da trilha podem ver? Pasta oculta ou com restrição de acesso não aparece no Laboratório. */
    public static function is_shared(\cm_info $cm): bool {
        $section = $cm->get_section_info();
        return $cm->get_course()->visible && $cm->visible && !$cm->availability && $section->visible && !$section->availability;
    }

    /** Descrição da pasta, em texto simples. */
    public static function get_intro(\cm_info $cm): string {
        global $DB;
        $folder = $DB->get_record('folder', ['id' => $cm->instance], 'intro, introformat', MUST_EXIST);
        $html = format_text($folder->intro, $folder->introformat, ['context' => context_module::instance($cm->id), 'filter' => false]);
        // A conversão do Moodle põe títulos e negritos em maiúsculas.
        $html = preg_replace(['#<(/?)h[1-6]\b[^>]*>#i', '#</?(strong|b)\b[^>]*>#i'], ['<$1p>', ''], $html);
        return self::clean_text(html_to_text($html, 0, false));
    }

    public static function clean_text(string $text): string {
        $text = preg_replace('/[^\S\n]+/u', ' ', str_replace(["\r\n", "\r"], "\n", $text));
        return trim(preg_replace('/ ?\n ?/', "\n", preg_replace('/\n{3,}/', "\n\n", $text)));
    }

    /** Trocar a descrição. A formatação que ela tinha no Moodle dá lugar ao texto simples. */
    public static function set_intro(\stdClass $course, \cm_info $cm, string $text): void {
        global $DB;
        $text = self::clean_text($text);
        $paragraphs = $text === '' ? [] : explode("\n\n", $text);
        $DB->update_record('folder', (object) [
            'id' => $cm->instance,
            'intro' => implode('', array_map(fn($paragraph) => '<p>' . str_replace("\n", '<br>', s($paragraph)) . '</p>', $paragraphs)),
            'introformat' => FORMAT_HTML,
            'timemodified' => time(),
        ]);
        \core\event\course_module_updated::create_from_cm($cm, context_module::instance($cm->id))->trigger();
        rebuild_course_cache($course->id, true);
    }

    /** Até a versão 1.9.0, a descrição padrão era longa. Quem já a mudou fica com a sua. */
    public static function replace_old_intro(): void {
        global $DB;
        $old = [
            'Repositório de documentos do projeto.' => 'Repositório de documentos do projeto. Os arquivos desta pasta aparecem na página do projeto no Laboratório: se o projeto é público, qualquer pessoa pode abri-los. Se esta pasta for ocultada ou tiver restrição de acesso, eles deixam de aparecer lá.',
            'Document repository of the project.' => 'Document repository of the project. The files in this folder appear on the project page in the Laboratory: if the project is public, anyone can open them. If this folder is hidden or has restricted access, they no longer appear there.',
        ];
        $folders = $DB->get_records_sql(
            "SELECT cm.id, cm.course, f.id AS folderid, f.intro
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'folder'
               JOIN {folder} f ON f.id = cm.instance"
        );
        foreach ($folders as $folder) {
            $new = array_search(trim(strip_tags($folder->intro)), $old, true);
            if ($new !== false) {
                $DB->set_field('folder', 'intro', "<p>$new</p>", ['id' => $folder->folderid]);
                rebuild_course_cache($folder->course, true);
            }
        }
    }

    /** @return \stored_file[] */
    public static function get_files(\cm_info $cm): array {
        return array_values(get_file_storage()->get_area_files(
            context_module::instance($cm->id)->id, 'mod_folder', 'content', 0, 'filepath, filename', false
        ));
    }

    /** Assinatura do endereço de um arquivo, feita pelo WordPress depois de conferir quem pede. */
    public static function check_signature(int $fileid, int $expires, string $signature): bool {
        $secret = (string) get_config('local_quilombolab', 'noticesecret');
        return $secret !== '' && $expires >= time() && $expires <= time() + HOURSECS
            && hash_equals(hash_hmac('sha256', "document|$fileid|$expires", $secret), $signature);
    }

    /** O arquivo, se é de uma pasta de documentos que aparece no Laboratório agora. */
    public static function get_shared_file(int $fileid): ?\stored_file {
        global $DB;
        $file = get_file_storage()->get_file_by_id($fileid);
        if (!$file || $file->is_directory() || $file->get_component() !== 'mod_folder' || $file->get_filearea() !== 'content') {
            return null;
        }
        $context = \context::instance_by_id($file->get_contextid(), IGNORE_MISSING);
        $courseid = $context instanceof context_module ? $DB->get_field('course_modules', 'course', ['id' => $context->instanceid]) : 0;
        $course = $courseid ? $DB->get_record('course', ['id' => $courseid]) : false;
        $cm = $course ? self::find($course) : null;
        return $cm && $cm->id == $context->instanceid && self::is_shared($cm) ? $file : null;
    }
}
