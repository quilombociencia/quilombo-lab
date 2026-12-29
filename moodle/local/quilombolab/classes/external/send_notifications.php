<?php
namespace local_quilombolab\external;

use context_system;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/** Entrega os avisos do WordPress como notificações do Moodle, conforme as preferências de cada pessoa. */
class send_notifications extends external_api {

    private const TYPES = ['task', 'finance', 'participation'];

    public static function execute_parameters() {
        return new external_function_parameters([
            'messages' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Number of the notification in WordPress: the same one is never delivered twice'),
                'userid' => new external_value(PARAM_INT, 'User id'),
                'type' => new external_value(PARAM_ALPHA, 'task, finance or participation'),
                'subject' => new external_value(PARAM_TEXT, 'Subject'),
                'text' => new external_value(PARAM_RAW, 'Plain text'),
                'url' => new external_value(PARAM_URL, 'Where to act', VALUE_DEFAULT, ''),
            ])),
        ]);
    }

    public static function execute($messages) {
        ['messages' => $messages] = self::validate_parameters(self::execute_parameters(), ['messages' => $messages]);
        $context = context_system::instance();
        self::validate_context($context);
        require_capability('moodle/role:assign', $context);

        $results = [];
        foreach ($messages as $message) {
            $results[] = ['id' => $message['id'], 'status' => self::send($message)];
        }
        return $results;
    }

    /** sent, disabled (tipo desligado no site), nouser ou error. */
    private static function send(array $data): string {
        global $DB;

        $user = \core_user::get_user($data['userid']);
        if (!$user || $user->deleted || $user->suspended || isguestuser($user)) {
            return 'nouser';
        }
        if (!in_array($data['type'], self::TYPES, true)) {
            return 'error';
        }
        if (!empty(get_message_output_default_preferences()->{'local_quilombolab_' . $data['type'] . '_disable'})) {
            return 'disabled';
        }

        $customdata = ['qlid' => $data['id']];
        // Se a resposta anterior se perdeu, o WordPress pede de novo.
        if ($DB->record_exists_select('notifications', 'useridto = :userid AND component = :component AND '
                . $DB->sql_compare_text('customdata', 100) . ' = ' . $DB->sql_compare_text(':customdata', 100), [
            'userid' => $user->id, 'component' => 'local_quilombolab', 'customdata' => json_encode($customdata),
        ])) {
            return 'sent';
        }

        $text = clean_param($data['text'], PARAM_TEXT);
        $message = new \core\message\message();
        $message->component = 'local_quilombolab';
        $message->name = $data['type'];
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $data['subject'];
        $message->fullmessage = $text . ($data['url'] ? "\n\n" . $data['url'] : '');
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = text_to_html(s($text), false, false)
            . ($data['url'] ? \html_writer::tag('p', \html_writer::link($data['url'], get_string('openlab', 'local_quilombolab'))) : '');
        $message->smallmessage = $data['subject'];
        $message->notification = 1;
        $message->customdata = $customdata;
        $message->courseid = SITEID;
        if ($data['url']) {
            $message->contexturl = $data['url'];
            $message->contexturlname = get_string('openlab', 'local_quilombolab');
        }
        try {
            return message_send($message) ? 'sent' : 'error';
        } catch (\Throwable $e) {
            error_log('local_quilombolab: ' . $e->getMessage()); // phpcs:ignore
            return 'error';
        }
    }

    public static function execute_returns() {
        return new external_multiple_structure(new external_single_structure([
            'id' => new external_value(PARAM_INT, 'Number of the notification in WordPress'),
            'status' => new external_value(PARAM_ALPHA, 'sent, disabled, nouser or error'),
        ]));
    }
}
