<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Participação: as telas das consultas e contestações, no painel e nas páginas públicas.
 *
 * Cada consulta ou contestação pública tem um post no blog. O post guarda só o texto; o estado, os votos e os
 * formulários são montados a cada visita, conforme o que a pessoa pode fazer.
 */
class QL_Participation {
    
    const PAGE = 'quilombo-lab-consultations';
    const ACTION = 'ql_participation';
    
    /** Dado do post => tipo */
    const POST_META = ['consultation' => 'ql_consultation_id', 'contestation' => 'ql_contestation_id'];
    
    private static $instance = null;
    
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('admin_post_' . self::ACTION, [$this, 'handle_form']);
        add_filter('the_content', [$this, 'filter_content'], 20);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_public']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin']);
    }
    
    // --------------------------------------------------------------------- Apoio
    
    public static function is_project_public($project_id) {
        $project = QL_Project::get_instance()->get_by_id($project_id);
        return $project && $project['visibility'] === 'public' && !in_array($project['status'], QL_Public::UNPUBLISHED_STATUSES, true);
    }
    
    /** "2027-01-31" => fim desse dia, ou vazio se não é uma data de hoje em diante */
    public static function read_date($text) {
        $date = DateTime::createFromFormat('!Y-m-d', (string) $text);
        return $date && $date->format('Y-m-d') === $text && $text >= current_time('Y-m-d') ? $text . ' 23:59:59' : '';
    }
    
    /** Aviso não chega de madrugada */
    public static function is_daytime() {
        $hour = (int) current_time('G');
        return $hour >= 8 && $hour < 22;
    }
    
    /** No painel, que pede login antes de mostrar o que a pessoa pode fazer */
    public static function get_url($type, $id) {
        return admin_url('admin.php?page=' . self::PAGE . '&' . ($type === 'consultation' ? 'consulta' : 'contestacao') . '=' . (int) $id);
    }
    
    public static function get_list_url($type) {
        return admin_url('admin.php?page=' . self::PAGE . ($type === 'contestation' ? '&aba=contestacoes' : ''));
    }
    
    /** O post do blog. Guarda só os textos, para buscas, resumos e feeds */
    public static function create_post($type, $id, $title, $texts, $author_id) {
        $post_id = wp_insert_post(wp_slash([
            'post_title' => $title,
            'post_content' => implode("\n\n", array_map(fn($text) => '<!-- wp:paragraph --><p>' . nl2br(esc_html($text)) . '</p><!-- /wp:paragraph -->', $texts)),
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_author' => $author_id,
            'post_category' => [(int) get_option('default_category')],
            'meta_input' => [self::POST_META[$type] => $id]
        ]));
        return is_wp_error($post_id) ? 0 : (int) $post_id;
    }
    
    private static function get_item($type, $id) {
        return $type === 'consultation' ? QL_Consultations::get($id) : QL_Contestations::get($id);
    }
    
    private static function can_view($type, $item) {
        return $type === 'consultation' ? QL_Consultations::can_view($item) : QL_Contestations::can_view($item);
    }
    
    /** @return array [tipo, consulta ou contestação] do post, ou null */
    public static function get_item_of_post($post_id) {
        foreach (self::POST_META as $type => $key) {
            $id = (int) get_post_meta($post_id, $key, true);
            $item = $id ? self::get_item($type, $id) : null;
            if ($item) {
                return [$type, $item];
            }
        }
        return null;
    }
    
    public static function is_participation_page() {
        return is_singular('post') && self::get_item_of_post(get_queried_object_id()) !== null;
    }
    
    public function process_deadlines() {
        QL_Consultations::process_deadlines();
        QL_Contestations::process_deadlines();
    }
    
    // -------------------------------------------------------------------- Pedidos
    
    public function handle_form() {
        check_admin_referer(self::ACTION);
        $data = wp_unslash($_POST);
        $id = (int) ($data['id'] ?? 0);
        $op = sanitize_key($data['op'] ?? '');
        $back = wp_get_referer() ?: admin_url('admin.php?page=' . self::PAGE);
        $done = __('Voto registrado. Você pode mudá-lo enquanto a votação estiver aberta.', 'quilombo-lab');
        
        switch ($op) {
            case 'create_consultation':
                $result = QL_Consultations::create($data);
                $back = is_wp_error($result) ? $back : self::get_url('consultation', $result);
                $done = __('Consulta criada. As pessoas das instâncias consultadas serão avisadas.', 'quilombo-lab');
                break;
            case 'vote_consultation':
                $result = QL_Consultations::vote($id, (string) ($data['vote'] ?? ''), $data['comment'] ?? '');
                break;
            case 'create_contestation':
                $result = QL_Contestations::create($data);
                $back = is_wp_error($result) ? $back : self::get_url('contestation', $result);
                $done = __('Contestação criada. Quem responde pela ação será avisado.', 'quilombo-lab');
                break;
            case 'respond_contestation':
                $result = QL_Contestations::respond($id, $data);
                $done = __('Resposta enviada a quem contestou.', 'quilombo-lab');
                break;
            case 'accept_response':
            case 'open_vote':
                $result = QL_Contestations::review($id, $op === 'accept_response');
                $done = $op === 'open_vote' ? __('A contestação está em votação.', 'quilombo-lab') : __('Resposta aceita. A contestação foi resolvida.', 'quilombo-lab');
                break;
            case 'vote_contestation':
                $result = QL_Contestations::vote($id, (string) ($data['vote'] ?? ''), $data['comment'] ?? '');
                break;
            default:
                $result = new WP_Error('invalid_op', __('Pedido inválido', 'quilombo-lab'));
        }
        
        // Com erro, o que foi escrito volta ao formulário
        set_transient(self::ACTION . '_' . get_current_user_id(), is_wp_error($result)
            ? ['type' => 'error', 'text' => $result->get_error_message(), 'form' => "$op:$id", 'data' => array_diff_key($data, array_flip(['_wpnonce', '_wp_http_referer', 'action']))]
            : ['type' => 'success', 'text' => $done], 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(remove_query_arg('ql_ok', $back) . '#ql-participacao');
        exit;
    }
    
    /** O resultado do último envio, uma vez */
    private static function get_message() {
        static $message = null;
        if ($message === null) {
            $key = self::ACTION . '_' . get_current_user_id();
            $message = (get_current_user_id() ? get_transient($key) : []) ?: [];
            if ($message) {
                delete_transient($key);
            }
        }
        return $message;
    }
    
    public static function render_message() {
        $message = self::get_message();
        if ($message) {
            printf('<p class="ql-part-message ql-part-%s" role="%s">%s</p>', esc_attr($message['type']), $message['type'] === 'error' ? 'alert' : 'status', esc_html($message['text']));
        }
    }
    
    /** O que a pessoa tinha escrito neste formulário, se o envio falhou */
    public static function get_draft($op, $id = 0) {
        $message = self::get_message();
        return ($message['form'] ?? '') === "$op:$id" ? $message['data'] : [];
    }
    
    public static function open_form($op, $id = 0) {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ql-part-form">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>">
            <input type="hidden" name="id" value="<?php echo (int) $id; ?>">
            <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce(self::ACTION)); ?>">
            <?php wp_referer_field(); ?>
        <?php
    }
    
    // ----------------------------------------------------------------------- Telas
    
    public function enqueue_public() {
        if (self::is_participation_page()) {
            wp_enqueue_style('ql-participation', QL_PLUGIN_URL . 'assets/css/participation.css', [], QL_PLUGIN_VERSION);
        }
    }
    
    public function enqueue_admin($hook) {
        if (($_GET['page'] ?? '') === self::PAGE) {
            wp_enqueue_style('ql-participation', QL_PLUGIN_URL . 'assets/css/participation.css', [], QL_PLUGIN_VERSION);
        }
    }
    
    /** Na página do post, o texto guardado dá lugar à situação de agora */
    public function filter_content($content) {
        $found = get_the_ID() && !post_password_required() ? self::get_item_of_post(get_the_ID()) : null;
        if (!$found) {
            return $content;
        }
        [$type, $item] = $found;
        // O projeto pode ter deixado de ser público depois da publicação. Vale também para resumos, feeds e a API
        if (!self::can_view($type, $item)) {
            return '<p>' . esc_html__('Este conteúdo é só para quem participa do projeto.', 'quilombo-lab') . '</p>';
        }
        if (is_admin() || is_feed() || !is_singular('post') || get_the_ID() !== get_queried_object_id() || doing_filter('get_the_excerpt')) {
            return $content;
        }
        return '<div id="ql-participacao" class="ql-part">' . $this->render($type, $item) . '</div>';
    }
    
    public function render($type, $item) {
        ob_start();
        self::render_message();
        include QL_PLUGIN_PATH . 'templates/participation-' . $type . '.php';
        return ob_get_clean();
    }
    
    public function render_admin_page() {
        $type = isset($_GET['contestacao']) || ($_GET['aba'] ?? '') === 'contestacoes' ? 'contestation' : 'consultation';
        $id = (int) ($_GET[$type === 'consultation' ? 'consulta' : 'contestacao'] ?? 0);
        $item = $id ? self::get_item($type, $id) : null;
        if ($item && !self::can_view($type, $item)) {
            $item = null;
        }
        include QL_PLUGIN_PATH . 'templates/admin-participation.php';
    }
    
    /** Votar pede uma conta. Depois de entrar, a pessoa volta à página */
    public static function render_login($text) {
        if (!is_user_logged_in()) {
            printf('<p class="ql-part-note">%s <a href="%s">%s</a></p>', esc_html($text), esc_url(wp_login_url(get_permalink())), esc_html__('Entrar', 'quilombo-lab'));
        }
    }
    
    /** @param array $votes posição => número de votos */
    public static function render_bars($labels, $votes) {
        $total = array_sum($votes);
        echo '<ul class="ql-part-bars">';
        foreach ($labels as $key => $label) {
            $percent = $total ? round($votes[$key] / $total * 100) : 0;
            printf(
                '<li><span>%s</span><span class="ql-part-bar" aria-hidden="true"><i class="ql-part-%s" style="width:%d%%"></i></span><strong>%d</strong></li>',
                esc_html($label), esc_attr($key), $percent, $votes[$key]
            );
        }
        echo '</ul>';
    }
    
    /** Posição e comentário */
    public static function render_vote_form($op, $id, $labels, $help, $current, $comment_help) {
        $draft = self::get_draft($op, $id);
        $selected = $draft['vote'] ?? $current;
        self::open_form($op, $id);
        ?>
            <fieldset>
                <legend><?php echo $current ? esc_html__('Sua posição (você já votou e pode mudar)', 'quilombo-lab') : esc_html__('Sua posição', 'quilombo-lab'); ?></legend>
                <?php foreach ($labels as $key => $label): ?>
                <label class="ql-part-option"><input type="radio" name="vote" value="<?php echo esc_attr($key); ?>" required <?php checked($selected, $key); ?>>
                    <span><strong><?php echo esc_html($label); ?></strong><?php if (isset($help[$key])): ?><br><small><?php echo esc_html($help[$key]); ?></small><?php endif; ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <label><?php echo esc_html($comment_help); ?>
                <textarea name="comment" rows="3"><?php echo esc_textarea($draft['comment'] ?? ''); ?></textarea></label>
            <p><button class="button button-primary wp-element-button"><?php echo $current ? esc_html__('Mudar o voto', 'quilombo-lab') : esc_html__('Votar', 'quilombo-lab'); ?></button></p>
        </form>
        <?php
    }
    
    public static function render_comments($comments, $labels) {
        if (!$comments) {
            return;
        }
        ?>
        <details class="ql-part-comments">
            <summary><?php echo esc_html(sprintf(__('Comentários (%d)', 'quilombo-lab'), count($comments))); ?></summary>
            <p><small><?php _e('Só quem participa vê os nomes e os comentários.', 'quilombo-lab'); ?></small></p>
            <?php foreach ($comments as $comment): ?>
            <blockquote><strong><?php echo esc_html($comment->name ?: __('Conta excluída', 'quilombo-lab')); ?></strong> · <?php echo esc_html($labels[$comment->vote] ?? ''); ?><br>
                <?php echo nl2br(esc_html($comment->comment)); ?></blockquote>
            <?php endforeach; ?>
        </details>
        <?php
    }
}
