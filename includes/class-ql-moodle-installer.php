<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Instala o complemento em um Moodle do mesmo servidor e prepara serviço, funções e token.
 *
 * Roda uma vez por versão do complemento, logo depois que o plugin é ativado ou atualizado, e pode ser
 * repetido na página do Moodle. Se faltar permissão, informa o que fazer e não deixa nada pela metade.
 */
class QL_Moodle_Installer {
    
    const COMPONENT = 'local_quilombolab';
    const BLOCK = 'block_quilombolab';
    const PATH_OPTION = 'ql_moodle_path';
    const STATE_OPTION = 'ql_moodle_installer';
    const HOOK = 'ql_moodle_install';
    
    private static $instance = null;
    
    private $steps = [];
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('init', [$this, 'maybe_schedule'], 30);
        add_action(self::HOOK, [$this, 'run']);
        add_action('admin_post_ql_moodle_install', [$this, 'handle_request']);
        add_action('admin_notices', [$this, 'render_notice']);
    }
    
    private static function get_source($component = self::COMPONENT) {
        return QL_PLUGIN_PATH . ($component === self::BLOCK ? 'moodle/blocks/quilombolab' : 'moodle/local/quilombolab');
    }
    
    /**
     * Versão do complemento em uma pasta, ou 0 se não for ele
     */
    private static function get_version($dir, $component = self::COMPONENT) {
        $code = is_readable($dir . '/version.php') ? (string) file_get_contents($dir . '/version.php') : '';
        return strpos($code, "'" . $component . "'") !== false && preg_match('/\$plugin->version\s*=\s*(\d+)/', $code, $match)
            ? (int) $match[1] : 0;
    }
    
    /**
     * Uma tentativa automática por versão do complemento, em segundo plano
     */
    public function maybe_schedule() {
        $version = self::get_version(self::get_source());
        $state = get_option(self::STATE_OPTION, []);
        if ($version && ($state['version'] ?? 0) !== $version) {
            update_option(self::STATE_OPTION, ['version' => $version, 'status' => 'scheduled', 'steps' => []]);
            wp_schedule_single_event(time(), self::HOOK);
        }
    }
    
    // ---------------------------------------------------------- Localizar o Moodle
    
    private static function is_moodle($dir) {
        return is_file($dir . '/version.php') && is_file($dir . '/config.php') && is_file($dir . '/lib/moodlelib.php') && is_dir($dir . '/local');
    }
    
    /**
     * Endereço escrito no config.php do Moodle, sem executá-lo
     */
    private static function get_wwwroot($dir) {
        $code = (string) @file_get_contents($dir . '/config.php');
        return preg_match('/^\s*\$CFG->wwwroot\s*=\s*[\'"]([^\'"]+)[\'"]/m', $code, $match) ? rtrim($match[1], '/') : '';
    }
    
    /**
     * Pasta do Moodle: a informada, ou a única encontrada junto ao WordPress que tenha o endereço configurado
     */
    public function find_moodle() {
        $path = (string) get_option(self::PATH_OPTION, '');
        if ($path !== '') {
            return self::is_moodle($path) ? $path : null;
        }
        
        $root = untrailingslashit(ABSPATH);
        $candidates = array_merge([$root, dirname($root)], glob($root . '/*', GLOB_ONLYDIR) ?: [], glob(dirname($root) . '/*', GLOB_ONLYDIR) ?: []);
        $found = array_values(array_unique(array_filter(array_map('realpath', array_filter($candidates, [self::class, 'is_moodle'])))));
        
        $url = rtrim((string) (get_option('ql_integration_settings', [])['moodle_url'] ?? ''), '/');
        if ($url !== '') {
            $without_scheme = fn($address) => preg_replace('#^https?://#', '', $address);
            $found = array_values(array_filter($found, fn($dir) => $without_scheme(self::get_wwwroot($dir)) === $without_scheme($url)));
        }
        return count($found) === 1 ? $found[0] : null;
    }
    
    // ------------------------------------------------------------------ Instalação
    
    public function run() {
        global $wpdb;
        
        if (!$wpdb->get_var("SELECT GET_LOCK('ql_moodle_install', 0)")) {
            return;
        }
        
        $this->steps = [];
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        try {
            $this->install();
            $status = 'done';
        } catch (Exception $e) {
            $this->steps[] = [false, $e->getMessage()];
            $status = 'failed';
        } finally {
            $wpdb->query("SELECT RELEASE_LOCK('ql_moodle_install')");
        }
        
        update_option(self::STATE_OPTION, [
            'version' => self::get_version(self::get_source()),
            'status' => $status,
            'steps' => $this->steps
        ]);
        return $status === 'done';
    }
    
    private function install() {
        $moodle = $this->find_moodle();
        if (!$moodle) {
            throw new Exception(__('Não encontrei a pasta do Moodle neste servidor. Informe-a abaixo.', 'quilombo-lab'));
        }
        $this->steps[] = [true, sprintf(__('Moodle encontrado em %s', 'quilombo-lab'), $moodle)];
        
        $php = $this->find_php();
        $target = $moodle . '/local/quilombolab';
        $version = self::get_version(self::get_source());
        
        if (self::get_version($target) < $version) {
            $this->copy_files($target);
            $this->steps[] = [true, __('Complemento salvo na pasta local/ do Moodle', 'quilombo-lab')];
        } else {
            $this->steps[] = [true, __('O complemento já está na pasta local/ do Moodle', 'quilombo-lab')];
        }
        
        // O bloco é um extra: sem permissão na pasta dele, o resto continua funcionando
        $block = $moodle . '/blocks/quilombolab';
        try {
            if (self::get_version($block, self::BLOCK) < self::get_version(self::get_source(self::BLOCK), self::BLOCK)) {
                $this->copy_files($block, self::BLOCK);
            }
            $this->steps[] = [true, __('Bloco "Minhas tarefas" salvo na pasta blocks/ do Moodle', 'quilombo-lab')];
        } catch (Exception $e) {
            $this->steps[] = [false, __('O bloco "Minhas tarefas" do Painel não foi instalado; o resto funciona sem ele.', 'quilombo-lab') . ' ' . $e->getMessage()];
        }
        
        // Serve também quando o painel do Moodle recusa atualizações por usar MariaDB com $CFG->dbtype mysqli
        $script = $target . '/cli/install.php';
        $finish = sprintf(
            __('Conclua a atualização em Administração do site, no Moodle, ou rode no servidor, com o usuário do servidor web: php %s. Depois tente de novo aqui.', 'quilombo-lab'),
            $script
        );
        if (!$php) {
            throw new Exception(__('Este servidor não permite executar o PHP pela linha de comando.', 'quilombo-lab') . ' ' . $finish);
        }
        
        [$code, $output] = $this->execute([$php, '-d', 'max_input_vars=5000', $script], $moodle);
        if ($code === 3) {
            throw new Exception(__('O Moodle já tinha outra atualização pendente, que não executei. Conclua-a em Administração do site e tente de novo aqui.', 'quilombo-lab') . ' ' . $this->tail($output));
        }
        if ($code !== 0) {
            throw new Exception(__('A instalação no Moodle não terminou:', 'quilombo-lab') . ' ' . $this->tail($output) . ' ' . $finish);
        }
        $this->steps[] = [true, __('Complemento instalado no Moodle', 'quilombo-lab')];
        
        $settings = get_option('ql_integration_settings', []);
        $settings = is_array($settings) ? $settings : [];
        [$code, $output] = $this->execute([$php, $target . '/cli/connect.php'], $moodle, [
            'QL_MOODLE_TOKEN' => (string) ($settings['moodle_token'] ?? ''),
            'QL_NOTICE_URL' => QL_Moodle_Notices::get_url(),
            'QL_NOTICE_SECRET' => QL_Moodle_Notices::get_secret()
        ]);
        $result = preg_match('/^QLJSON(\{.*\})$/m', $output, $match) ? json_decode($match[1], true) : null;
        if ($code !== 0 || !is_array($result)) {
            // A resposta pode ter o token: não mostrar quando houver
            throw new Exception(__('Não foi possível preparar o serviço no Moodle.', 'quilombo-lab') . ($match ? '' : ' ' . $this->tail($output)));
        }
        
        $this->steps[] = [true, sprintf(
            __('Serviço "%1$s" com todas as funções necessárias (%2$d acrescentadas)', 'quilombo-lab'),
            sanitize_text_field($result['service']), count($result['added'])
        )];
        
        $categories = array_map('sanitize_text_field', $result['categories'] ?? []);
        $this->steps[] = [true, $categories
            ? sprintf(__('Categorias criadas no Moodle: %s', 'quilombo-lab'), implode(', ', $categories))
            : __('As categorias Aprendizagem, Pesquisa, Criação e Assembleia já existem no Moodle', 'quilombo-lab')];
        
        $notice = (int) ($result['notice'] ?? 0);
        $this->steps[] = $notice === 200
            ? [true, __('Avisos imediatos do Moodle funcionando', 'quilombo-lab')]
            : [false, sprintf(__('O Moodle não conseguiu avisar o WordPress (resposta %d). A sincronização continua a cada 15 minutos.', 'quilombo-lab'), $notice)];
        
        if (!empty($result['token'])) {
            $settings['moodle_token'] = sanitize_text_field($result['token']);
            $settings['moodle_url'] = ($settings['moodle_url'] ?? '') ?: esc_url_raw($result['wwwroot']);
            update_option('ql_integration_settings', $settings);
            $this->steps[] = [true, __('Endereço e token do Moodle salvos no WordPress', 'quilombo-lab')];
        }
    }
    
    /**
     * Copiar para uma pasta temporária e só então trocar, para nunca deixar arquivos pela metade
     */
    private function copy_files($target, $component = self::COMPONENT) {
        $local = dirname($target);
        if (file_exists($target) && !self::get_version($target, $component)) {
            throw new Exception(sprintf(__('Já existe outra coisa em %s. Não alterei nada.', 'quilombo-lab'), $target));
        }
        if (!is_writable($local) || (is_dir($target) && !is_writable($target))) {
            $user = function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
            throw new Exception(sprintf(
                __('O servidor web%1$s não pode gravar em %2$s. Dê essa permissão e tente de novo, ou copie para lá a pasta %3$s.', 'quilombo-lab'),
                $user ? " ({$user})" : '', $local, self::get_source($component)
            ));
        }
        
        $suffix = wp_generate_password(8, false);
        $new = $local . '/.quilombolab-novo-' . $suffix;
        $old = $local . '/.quilombolab-antigo-' . $suffix;
        $failure = new Exception(sprintf(__('Não foi possível copiar o complemento para %s.', 'quilombo-lab'), $local));
        
        if (!$this->copy_tree(self::get_source($component), $new)) {
            $this->delete_tree($new);
            throw $failure;
        }
        if (is_dir($target) && !rename($target, $old)) {
            $this->delete_tree($new);
            throw $failure;
        }
        if (!rename($new, $target)) {
            if (is_dir($old)) {
                rename($old, $target);
            }
            $this->delete_tree($new);
            throw $failure;
        }
        $this->delete_tree($old);
    }
    
    private function copy_tree($from, $to) {
        if (!mkdir($to, 0755)) {
            return false;
        }
        foreach (array_diff(scandir($from), ['.', '..']) as $name) {
            $done = is_dir("$from/$name") ? $this->copy_tree("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
            if (!$done) {
                return false;
            }
        }
        return true;
    }
    
    private function delete_tree($dir) {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
            is_dir("$dir/$name") && !is_link("$dir/$name") ? $this->delete_tree("$dir/$name") : unlink("$dir/$name");
        }
        rmdir($dir);
    }
    
    // ------------------------------------------------------------ Linha de comando
    
    private function find_php() {
        if (!function_exists('proc_open')) {
            return null;
        }
        foreach ([PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, PHP_BINDIR . '/php'] as $php) {
            if (@is_executable($php)) {
                return $php;
            }
        }
        return null;
    }
    
    /**
     * Executar sem passar pelo shell. Devolve [código de saída, texto].
     */
    private function execute($command, $dir, $env = []) {
        // Alguns servidores web bloqueiam a compilação de expressões regulares; sem ela o resultado é o mesmo
        array_splice($command, 1, 0, ['-d', 'pcre.jit=0']);
        
        $output = tmpfile();
        $process = proc_open($command, [['file', '/dev/null', 'r'], $output, $output], $pipes, $dir, $env + getenv());
        if (!is_resource($process)) {
            return [-1, ''];
        }
        
        $limit = time() + 10 * MINUTE_IN_SECONDS;
        while (($status = proc_get_status($process))['running']) {
            if (time() > $limit) {
                proc_terminate($process);
                proc_close($process);
                return [-1, 'timeout'];
            }
            usleep(200000);
        }
        proc_close($process);
        rewind($output);
        return [$status['exitcode'], (string) stream_get_contents($output)];
    }
    
    private function tail($output) {
        return mb_substr(trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($output))), -300);
    }
    
    // ----------------------------------------------------------------------- Telas
    
    public function handle_request() {
        if (!current_user_can('manage_options')) {
            wp_die(__('Permissões insuficientes', 'quilombo-lab'), 403);
        }
        check_admin_referer('ql_moodle_install');
        
        $path = untrailingslashit(sanitize_text_field(wp_unslash($_POST['moodle_path'] ?? '')));
        update_option(self::PATH_OPTION, $path === '' ? '' : (realpath($path) ?: $path));
        $this->run();
        
        wp_safe_redirect(admin_url('admin.php?page=quilombo-lab-moodle#ql-moodle-installer'));
        exit;
    }
    
    public function render_notice() {
        $state = get_option(self::STATE_OPTION, []);
        if (($state['status'] ?? '') === 'failed' && current_user_can('manage_options') && ($_GET['page'] ?? '') !== 'quilombo-lab-moodle') {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Quilombo Lab: falta concluir a instalação no Moodle.', 'quilombo-lab')
                . ' <a href="' . esc_url(admin_url('admin.php?page=quilombo-lab-moodle#ql-moodle-installer')) . '">' . esc_html__('Ver o que falta', 'quilombo-lab') . '</a></p></div>';
        }
    }
    
    public function render() {
        $state = get_option(self::STATE_OPTION, []);
        ?>
        <div id="ql-moodle-installer">
            <h2><?php _e('Instalação no Moodle', 'quilombo-lab'); ?></h2>
            <p><?php _e('O plugin salva um complemento no Moodle deste servidor e prepara o serviço, as funções e o token.', 'quilombo-lab'); ?></p>
            <?php if (($state['status'] ?? '') === 'scheduled'): ?>
                <p><?php _e('A instalação foi agendada e começa em instantes.', 'quilombo-lab'); ?></p>
            <?php endif; ?>
            <ul>
                <?php foreach ($state['steps'] ?? [] as [$ok, $text]): ?>
                    <li><?php echo ($ok ? '✅ ' : '⚠️ ') . esc_html($text); ?></li>
                <?php endforeach; ?>
            </ul>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ql_moodle_install">
                <?php wp_nonce_field('ql_moodle_install'); ?>
                <label><?php _e('Pasta do Moodle', 'quilombo-lab'); ?>
                    <input type="text" class="regular-text" name="moodle_path" value="<?php echo esc_attr(get_option(self::PATH_OPTION, '')); ?>" placeholder="<?php echo esc_attr($this->find_moodle() ?: '/var/www/html/moodle'); ?>"></label>
                <button class="button"><?php echo ($state['status'] ?? '') === 'done' ? esc_html__('Verificar de novo', 'quilombo-lab') : esc_html__('Instalar no Moodle', 'quilombo-lab'); ?></button>
            </form>
            <?php QL_Moodle_Notices::get_instance()->render(); ?>
            <?php QL_Notifications::get_instance()->render(); ?>
            <?php QL_Documents::render_status(); ?>
        </div>
        <?php
    }
}
