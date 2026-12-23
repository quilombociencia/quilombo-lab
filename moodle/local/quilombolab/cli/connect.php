<?php
/**
 * Chamado pelo WordPress no mesmo servidor. Lê o token atual da variável de ambiente QL_MOODLE_TOKEN
 * e escreve o resultado em uma linha que começa com QLJSON.
 */
define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../config.php');

\core\session\manager::set_user(get_admin());
$result = \local_quilombolab\setup::connect((string) getenv('QL_MOODLE_TOKEN'));
echo "\nQLJSON" . json_encode($result) . "\n";
