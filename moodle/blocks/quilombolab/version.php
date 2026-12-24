<?php
defined('MOODLE_INTERNAL') || die();

// Manter igual à versão de local_quilombolab: o instalador do WordPress roda uma vez por versão dele.
$plugin->component = 'block_quilombolab';
$plugin->version = 2026122411;
$plugin->requires = 2023042400; // Moodle 4.2.
$plugin->maturity = MATURITY_STABLE;
$plugin->release = '1.6.0';
$plugin->dependencies = ['local_quilombolab' => 2026122411];
