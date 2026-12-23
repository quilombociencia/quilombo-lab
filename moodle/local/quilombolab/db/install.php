<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_quilombolab_install() {
    \local_quilombolab\setup::install();
    return true;
}
