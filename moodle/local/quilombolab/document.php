<?php
// Entrega um documento do projeto a quem veio do Laboratório, com o endereço assinado e válido por poucos minutos.
// Quem pode ver foi conferido no WordPress. Aqui confere-se de novo só se a pasta continua à vista na trilha.
define('NO_MOODLE_COOKIES', true);
require('../../config.php');
require_once($CFG->libdir . '/filelib.php');

$id = required_param('id', PARAM_INT);
$expires = required_param('expires', PARAM_INT);
$signature = required_param('signature', PARAM_ALPHANUM);

$file = \local_quilombolab\repository::check_signature($id, $expires, $signature)
    ? \local_quilombolab\repository::get_shared_file($id) : null;
if (!$file) {
    send_header_404();
    $PAGE->set_context(context_system::instance());
    $PAGE->set_url('/local/quilombolab/document.php');
    $PAGE->set_pagelayout('embedded');
    echo $OUTPUT->header(), $OUTPUT->notification(get_string('document_expired', 'local_quilombolab'), 'warning', false), $OUTPUT->footer();
    die;
}

// No navegador, só o que não executa nada neste endereço.
$inline = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'");
send_stored_file($file, 0, 0, !in_array($file->get_mimetype(), $inline, true), ['cacheability' => 'private']);
