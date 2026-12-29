<?php
namespace local_quilombolab;

/**
 * Avisa o WordPress de que uma trilha foi criada, alterada ou excluída, ou de que mudaram nela atividades, inscrições, papéis ou grupos.
 *
 * O aviso leva só os números das trilhas, assinados: nenhum dado de pessoas. O WordPress então consulta o Moodle.
 * Sai um aviso por requisição, ao final dela, sem depender do cron. Se falhar, a sincronização periódica resolve.
 */
class notifier {

    /** O que mudou na trilha. Cada nível inclui os anteriores. */
    private const ACTIVITIES = 0;
    private const PEOPLE = 1;
    private const COURSE = 2;
    /** A trilha não existe mais: o que mudou nela antes, ao ser esvaziada, não importa. */
    private const DELETED = 3;

    /** @var array trilhas desta requisição => o que mudou */
    private static $courses = [];

    public static function observe(\core\event\base $event): void {
        // Mudança feita pelo próprio WordPress: ele já sabe.
        if (defined('WS_SERVER') && WS_SERVER && !empty($_SERVER['HTTP_X_QUILOMBO_LAB'])) {
            return;
        }

        $courseid = (int) $event->courseid;
        if (in_array($event->eventname, ['\core\event\role_assigned', '\core\event\role_unassigned'], true)) {
            if ((int) $event->contextlevel === CONTEXT_SYSTEM) {
                $courseid = SITEID; // Papel global: é do coletivo, cuja trilha é a página inicial.
            } else if ((int) $event->contextlevel !== CONTEXT_COURSE) {
                return;
            }
        }
        if (!$courseid || !get_config('local_quilombolab', 'noticeurl')) {
            return;
        }

        if (!self::$courses) {
            \core_shutdown_manager::register_function([self::class, 'flush']);
        }
        $level = self::PEOPLE;
        if ($event->eventname === '\core\event\course_deleted') {
            $level = self::DELETED;
        } else if (strpos($event->eventname, '\core\event\course_module_') === 0 || $event->eventname === '\mod_folder\event\folder_updated') {
            $level = self::ACTIVITIES;
        } else if (strpos($event->eventname, '\core\event\course_') === 0) {
            $level = self::COURSE;
        }
        self::$courses[$courseid] = max($level, self::$courses[$courseid] ?? 0);
    }

    public static function flush(): void {
        $courses = self::$courses;
        self::$courses = [];
        if ($courses) {
            $code = self::send([
                'courses' => array_keys(array_filter($courses, fn($level) => $level && $level !== self::DELETED)),
                'changed' => array_keys($courses, self::COURSE, true),
                'activities' => array_keys($courses, self::ACTIVITIES, true),
                'deleted' => array_keys($courses, self::DELETED, true),
            ]);
            if ($code !== 200 && $code !== 202) {
                error_log("local_quilombolab: o WordPress não recebeu o aviso (HTTP $code)"); // phpcs:ignore
            }
        }
    }

    /** Guardar endereço e chave e testar. Devolve o código HTTP da resposta: 200 é sucesso, 0 é sem resposta. */
    public static function configure(string $url, string $secret): int {
        set_config('noticeurl', $url, 'local_quilombolab');
        set_config('noticesecret', $secret, 'local_quilombolab');
        return $url === '' ? 0 : self::send(['test' => true]);
    }

    private static function send(array $data): int {
        $url = (string) get_config('local_quilombolab', 'noticeurl');
        return self::post($url, $data, empty($data['test']) ? 3 : 15)[0];
    }

    /** Pedido assinado ao WordPress. Devolve o código HTTP (0 é sem resposta) e o corpo. */
    public static function post(string $url, array $data, int $timeout): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $secret = (string) get_config('local_quilombolab', 'noticesecret');
        if ($url === '' || $secret === '') {
            return [0, ''];
        }
        $body = json_encode($data + ['time' => time()]);
        // O endereço é definido só pela administração e pode ser deste mesmo servidor, que o Moodle bloqueia por padrão.
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader(['Content-Type: application/json', 'X-Quilombo-Signature: ' . hash_hmac('sha256', $body, $secret)]);
        $response = $curl->post($url, $body, [
            'CURLOPT_CONNECTTIMEOUT' => 2,
            'CURLOPT_TIMEOUT' => $timeout,
            'CURLOPT_FOLLOWLOCATION' => 0,
        ]);
        return [(int) ($curl->get_info()['http_code'] ?? 0), (string) $response];
    }
}
