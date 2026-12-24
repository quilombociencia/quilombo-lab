<?php
/**
 * Chamado pelo WordPress no mesmo servidor. Lê das variáveis de ambiente o token atual (QL_MOODLE_TOKEN) e o endereço
 * e a chave dos avisos (QL_NOTICE_URL e QL_NOTICE_SECRET), e escreve o resultado em uma linha que começa com QLJSON.
 */
define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../config.php');

\core\session\manager::set_user(get_admin());
$result = \local_quilombolab\setup::connect((string) getenv('QL_MOODLE_TOKEN'));
$result['notice'] = \local_quilombolab\notifier::configure((string) getenv('QL_NOTICE_URL'), (string) getenv('QL_NOTICE_SECRET'));
echo "\nQLJSON" . json_encode($result) . "\n";
