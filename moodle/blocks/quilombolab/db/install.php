<?php
defined('MOODLE_INTERNAL') || die();

/** Pôr o bloco no Painel padrão. Quem já personalizou o próprio Painel pode acrescentá-lo por lá. */
function xmldb_block_quilombolab_install() {
    global $DB;

    $default = $DB->get_record('my_pages', ['userid' => null, 'name' => '__default', 'private' => 1]);
    if (!$default || $DB->record_exists('block_instances', ['blockname' => 'quilombolab'])) {
        return true;
    }
    $page = new moodle_page();
    $page->set_context(context_system::instance());
    $page->blocks->add_region('content');
    $page->blocks->add_block('quilombolab', 'content', 0, false, 'my-index', $default->id);
    return true;
}
