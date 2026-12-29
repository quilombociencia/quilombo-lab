<?php
namespace local_quilombolab\external;

use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_quilombolab\repository;

/** Pasta de documentos de cada trilha e a lista dos arquivos dela. Cria a pasta que faltar, se pedido. */
class get_documents extends external_api {

    public static function execute_parameters() {
        return new external_function_parameters([
            'courseids' => new external_multiple_structure(new external_value(PARAM_INT, 'Course id')),
            'create' => new external_value(PARAM_BOOL, 'Create the folder where it is missing', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute($courseids, $create = false) {
        global $DB;
        ['courseids' => $courseids, 'create' => $create] = self::validate_parameters(self::execute_parameters(),
            ['courseids' => $courseids, 'create' => $create]);
        $context = context_system::instance();
        self::validate_context($context);
        require_capability('moodle/role:assign', $context);
        if ($create) {
            require_capability('moodle/course:manageactivities', $context);
        }

        $result = [];
        foreach (array_unique($courseids) as $courseid) {
            // Trilha que não existe mais fica fora da resposta.
            if ($course = $DB->get_record('course', ['id' => $courseid])) {
                $result[] = ['courseid' => (int) $course->id] + self::describe($course, $create);
            }
        }
        return $result;
    }

    private static function describe(\stdClass $course, bool $create): array {
        $empty = ['status' => 'missing', 'error' => '', 'url' => '', 'intro' => '', 'shared' => false, 'files' => []];
        try {
            $cm = $create ? repository::ensure($course) : repository::find($course);
        } catch (\Throwable $e) {
            // O problema de uma trilha não impede as outras.
            return ['status' => 'error', 'error' => $e->getMessage()] + $empty;
        }
        if (!$cm) {
            return $empty;
        }
        $shared = repository::is_shared($cm);
        return [
            'status' => 'ok',
            'error' => '',
            'url' => (new \moodle_url('/mod/folder/view.php', ['id' => $cm->id]))->out(false),
            'intro' => repository::get_intro($cm),
            'shared' => $shared,
            'files' => $shared ? array_map(fn($file) => [
                'id' => (int) $file->get_id(),
                'path' => $file->get_filepath(),
                'name' => $file->get_filename(),
                'size' => (int) $file->get_filesize(),
                'modified' => (int) $file->get_timemodified(),
            ], repository::get_files($cm)) : [],
        ];
    }

    public static function execute_returns() {
        return new external_multiple_structure(new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'status' => new external_value(PARAM_ALPHA, 'ok, missing or error'),
            'error' => new external_value(PARAM_RAW, 'What went wrong'),
            'url' => new external_value(PARAM_URL, 'Address of the folder'),
            'intro' => new external_value(PARAM_RAW, 'Description of the folder, plain text'),
            'shared' => new external_value(PARAM_BOOL, 'Whether every participant can see the folder'),
            'files' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'File id'),
                'path' => new external_value(PARAM_RAW, 'Folder inside the repository'),
                'name' => new external_value(PARAM_RAW, 'File name'),
                'size' => new external_value(PARAM_INT, 'Bytes'),
                'modified' => new external_value(PARAM_INT, 'Last change'),
            ])),
        ]));
    }
}
