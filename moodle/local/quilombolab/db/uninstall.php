<?php
defined('MOODLE_INTERNAL') || die();

/** Retira só o serviço criado por este complemento. Os papéis ficam: podem estar em uso. */
function xmldb_local_quilombolab_uninstall() {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/webservice/lib.php');

    $service = $DB->get_record('external_services', ['shortname' => \local_quilombolab\setup::SERVICE]);
    if ($service) {
        (new webservice())->delete_service($service->id);
    }
    return true;
}
