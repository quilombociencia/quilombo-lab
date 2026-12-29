<?php
defined('MOODLE_INTERNAL') || die();

// Avisos enviados pelo WordPress. Cada pessoa escolhe como receber cada tipo nas preferências de notificação do Moodle.
$messageproviders = array_fill_keys(['task', 'finance', 'participation'], [
    'defaults' => [
        'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
    ],
]);
