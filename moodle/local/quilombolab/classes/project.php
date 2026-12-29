<?php
namespace local_quilombolab;

/**
 * O projeto da trilha e as tarefas da pessoa, pedidos ao WordPress a cada visita. Nada fica guardado no Moodle.
 */
class project {

    /** O endereço é o dos avisos, com outro final: não há mais nada a configurar. */
    private static function get_url(string $route): string {
        $url = (string) get_config('local_quilombolab', 'noticeurl');
        return strpos($url, '/moodle-notice') === false ? '' : str_replace('/moodle-notice', $route, $url);
    }

    public static function is_available(): bool {
        return self::get_url('') !== '' && (string) get_config('local_quilombolab', 'noticesecret') !== '';
    }

    /**
     * Dados prontos para o modelo da página. status: ok, none (sem projeto), restricted (sem acesso) ou error.
     * As permissões são conferidas no WordPress, para a pessoa indicada.
     */
    public static function get(int $courseid, int $userid): array {
        $error = ['status' => 'error'];
        if (!self::is_available()) {
            return $error;
        }
        [$code, $body] = notifier::post(self::get_url('/course-project'), ['action' => 'project', 'course' => $courseid, 'user' => $userid], 10);
        $data = $code === 200 ? json_decode($body, true) : null;
        if (!is_array($data) || !in_array($data['status'] ?? '', ['ok', 'none', 'restricted'], true)) {
            error_log("local_quilombolab: o WordPress não informou o projeto da trilha $courseid (HTTP $code)"); // phpcs:ignore
            return $error;
        }
        return $data['status'] === 'ok' ? self::prepare($data) : ['status' => $data['status']];
    }

    /** Tarefas abertas da pessoa em todos os projetos, prontas para o modelo do bloco. */
    public static function get_tasks(int $userid): array {
        if (!self::is_available()) {
            return ['ok' => false];
        }
        [$code, $body] = notifier::post(self::get_url('/my-tasks'), ['action' => 'tasks', 'user' => $userid], 10);
        $data = $code === 200 ? json_decode($body, true) : null;
        if (!is_array($data) || !is_array($data['tasks'] ?? null)) {
            error_log("local_quilombolab: o WordPress não informou as tarefas (HTTP $code)"); // phpcs:ignore
            return ['ok' => false];
        }
        foreach ($data['tasks'] as &$task) {
            $task['url'] = self::clean_url($task['url'] ?? '');
            $task['projecturl'] = self::get_page_url((int) ($task['course'] ?? 0));
        }
        unset($task);
        return [
            'ok' => true,
            'linked' => !empty($data['linked']),
            'hastasks' => !empty($data['tasks']),
            'tasks' => $data['tasks'],
            'more' => (int) ($data['more'] ?? 0),
            'url' => self::clean_url($data['url'] ?? ''),
        ];
    }

    /** Página do projeto na trilha, se a pessoa pode entrar nela. */
    private static function get_page_url(int $courseid): string {
        global $DB;
        $course = $courseid ? $DB->get_record('course', ['id' => $courseid]) : false;
        return $course && ($courseid == SITEID || can_access_course($course))
            ? (new \moodle_url('/local/quilombolab/project.php', ['id' => $courseid]))->out(false) : '';
    }

    /** O modelo escapa os textos; endereços e cores são conferidos aqui. */
    private static function prepare(array $data): array {
        $data['url'] = self::clean_url($data['url'] ?? '');
        $data['documentationurl'] = self::clean_url($data['documentationurl'] ?? '');
        $data['percent'] = empty($data['tasks']) ? 0 : (int) round($data['done'] / $data['tasks'] * 100);
        $data['hastasks'] = !empty($data['tasks']);
        foreach ($data['boards'] as &$board) {
            $board['url'] = self::clean_url($board['url'] ?? '');
            foreach ($board['columns'] as &$column) {
                $column['color'] = preg_match('/^#[0-9a-f]{3,8}$/i', (string) $column['color']) ? $column['color'] : '#6c757d';
                foreach ($column['tasks'] as &$task) {
                    $task['url'] = self::clean_url($task['url'] ?? '');
                }
                unset($task);
            }
            unset($column);
        }
        unset($board);
        $data['hasinstances'] = !empty($data['instances']);
        if (!empty($data['finance'])) {
            $data['finance']['url'] = self::clean_url($data['finance']['url'] ?? '');
        }
        return $data;
    }

    private static function clean_url($url): string {
        $url = clean_param((string) $url, PARAM_URL);
        return preg_match('#^https?://#i', $url) ? $url : '';
    }
}
