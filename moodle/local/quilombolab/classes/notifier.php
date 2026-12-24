<?php
namespace local_quilombolab;

/**
 * Avisa o WordPress de que uma trilha foi criada ou alterada, ou de que mudaram nela inscrições, papéis ou grupos.
 *
 * O aviso leva só os números das trilhas, assinados: nenhum dado de pessoas. O WordPress então consulta o Moodle.
 * Sai um aviso por requisição, ao final dela, sem depender do cron. Se falhar, a sincronização periódica resolve.
 */
class notifier {

    /** @var array trilhas desta requisição => se a própria trilha foi criada ou alterada */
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
        self::$courses[$courseid] = !empty(self::$courses[$courseid]) || strpos($event->eventname, '\core\event\course_') === 0;
    }

    public static function flush(): void {
        $courses = array_keys(self::$courses);
        $changed = array_keys(array_filter(self::$courses));
        self::$courses = [];
        if ($courses) {
            $code = self::send(['courses' => $courses, 'changed' => $changed]);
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
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $url = (string) get_config('local_quilombolab', 'noticeurl');
        $secret = (string) get_config('local_quilombolab', 'noticesecret');
        if ($url === '' || $secret === '') {
            return 0;
        }
        $body = json_encode($data + ['time' => time()]);
        // O endereço é definido só pela administração e pode ser deste mesmo servidor, que o Moodle bloqueia por padrão.
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader(['Content-Type: application/json', 'X-Quilombo-Signature: ' . hash_hmac('sha256', $body, $secret)]);
        $curl->post($url, $body, [
            'CURLOPT_CONNECTTIMEOUT' => 2,
            'CURLOPT_TIMEOUT' => empty($data['test']) ? 3 : 15,
            'CURLOPT_FOLLOWLOCATION' => 0,
        ]);
        return (int) ($curl->get_info()['http_code'] ?? 0);
    }
}
