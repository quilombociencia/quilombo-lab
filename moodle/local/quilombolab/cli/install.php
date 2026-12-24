<?php
/**
 * Registra ou atualiza no Moodle somente este complemento e o bloco Minhas tarefas, com $CFG->dbtype mysqli ou mariadb.
 *
 * O atualizador geral do Moodle recusa servidores MariaDB configurados como mysqli. Essa exigência é para atualizar
 * o Moodle; este complemento não cria tabelas e funciona nos dois casos. As demais exigências continuam valendo.
 * Sai com código 3, sem alterar nada, se houver outra atualização pendente.
 *
 * Uso, com o usuário do servidor web: php local/quilombolab/cli/install.php
 */
if (function_exists('opcache_reset') && !isset($_SERVER['REMOTE_ADDR'])) {
    opcache_reset();
}
define('CLI_SCRIPT', true);
define('CACHE_DISABLE_ALL', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->libdir . '/upgradelib.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/environmentlib.php');

if (!moodle_needs_upgrading(false)) {
    cli_writeln('local_quilombolab: nada a fazer.');
    exit(0);
}
if (!empty($CFG->upgraderunning) && $CFG->upgraderunning > time()) {
    cli_error('Já há uma atualização do Moodle em andamento.');
}

// Só este complemento e o bloco dele podem estar pendentes.
$version = $release = null;
require($CFG->dirroot . '/version.php');
$pending = (float) $version === (float) $CFG->version ? [] : ['Moodle'];
foreach (core_plugin_manager::instance()->get_plugins() as $plugins) {
    foreach ($plugins as $plugin) {
        if (!in_array($plugin->component, ['local_quilombolab', 'block_quilombolab'], true) && in_array($plugin->get_status(), [
            core_plugin_manager::PLUGIN_STATUS_NEW,
            core_plugin_manager::PLUGIN_STATUS_UPGRADE,
            core_plugin_manager::PLUGIN_STATUS_DOWNGRADE,
            core_plugin_manager::PLUGIN_STATUS_DELETE,
        ], true)) {
            $pending[] = $plugin->component;
        }
    }
}
if ($pending) {
    cli_error('Outra atualização pendente: ' . implode(', ', $pending), 3);
}

[, $results] = check_moodle_environment(normalize_version($release), ENV_SELECT_RELEASE);
$results = array_filter((array) $results, fn($result) => !$result->getStatus() && $result->getLevel() !== 'optional'
    && $result->getFeedbackStr() !== 'environmentmariadbwrongdbtype');
$errors = environment_get_errors($results);
if ($errors) {
    cli_error(implode("\n", array_map(fn($error) => strip_tags($error[0] . ': ' . $error[1]), $errors)));
}

// A atualização limpa o cache. Se o servidor não puder recriar as pastas, o Moodle inteiro para: conferir antes.
$probe = $CFG->dataroot . '/quilombolab-' . random_string(12);
umask($CFG->umaskpermissions);
$created = @mkdir($probe, $CFG->directorypermissions);
if ($created) {
    rmdir($probe);
} else {
    cli_error(sprintf(
        'Nada foi instalado: este servidor não consegue criar pastas em %s com $CFG->directorypermissions = %05o. '
        . 'Alguns servidores proíbem o primeiro dígito 2; nesse caso, use 0777 no config.php do Moodle.',
        $CFG->dataroot,
        $CFG->directorypermissions
    ));
}

$CFG->target_release = $release;
upgrade_noncore(true);
