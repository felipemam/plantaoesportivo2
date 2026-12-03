<?php
/**
 * Núcleo: instalação, sincronização, deduplicação e bloqueio editorial em múltiplas camadas.
 *
 * @package PlantaoIANewsroom
 */
if (!defined('ABSPATH')) {
    exit;
}

final class PIAN_Core {
    public const CRON_HOOK = 'pian_sync_sources';
    private const LOCK_OPTION = 'pian_sync_lock';
    public const MIN_CONTENT_CHARS = 250;

    public static function boot(): void {
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        add_action(self::CRON_HOOK, array(__CLASS__, 'cron_sync'));

        // Camada 1: Bloqueio de gravação de status publicado/agendado/privado sem revisão completa
        add_filter('wp_insert_post_data', array(__CLASS__, 'guard_post_status'), 99, 2);
        add_filter('rest_pre_insert_post', array(__CLASS__, 'guard_rest_publish'), 10, 2);
        add_action('transition_post_status', array(__CLASS__, 'guard_status_transition'), 10, 3);

        // Camada 2: Quarentena de Front-End (impede vazamento público de pautas incompletas)
        add_action('pre_get_posts', array(__CLASS__, 'exclude_unapproved_from_frontend'));
        add_action('template_redirect', array(__CLASS__, 'block_unapproved_singular_frontend'));
        add_filter('the_title', array(__CLASS__, 'sanitize_public_title'), 10, 2);

        if (is_admin()) {
            PIAN_Admin::boot();
            PIAN_Sources::boot();
            PIAN_Editor::boot();
        }
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'pian_items';
    }

    public static function cron_schedules(array $schedules): array {
        $schedules['pian_15_minutes'] = array(
            'interval' => 15 * MINUTE_IN_SECONDS,
            'display'  => 'A cada 15 minutos (Plantão IA)',
        );
        return $schedules;
    }

    public static function activate(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table   = self::table();
        $collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            item_hash char(64) NOT NULL,
            source_id varchar(36) NOT NULL,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY item_hash (item_hash),
            KEY source_id (source_id),
            KEY post_id (post_id)
        ) {$collate};";
        dbDelta($sql);

        add_option('pian_sources', array(), '', false);
        add_option('pian_logs', array(), '', false);
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'pian_15_minutes', self::CRON_HOOK);
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook(self::CRON_HOOK);
        delete_option(self::LOCK_OPTION);
    }

    public static function get_sources(): array {
        $sources = get_option('pian_sources', array());
        return is_array($sources) ? array_values($sources) : array();
    }

    public static function log(string $level, string $message): void {
        $entries = get_option('pian_logs', array());
        $entries = is_array($entries) ? $entries : array();
        array_unshift($entries, array(
            'date'    => current_time('mysql'),
            'level'   => in_array($level, array('info', 'error'), true) ? $level : 'info',
            'message' => sanitize_text_field($message),
        ));
        update_option('pian_logs', array_slice($entries, 0, 100), false);
    }

    public static function cron_sync(): void {
        self::sync_all();
    }

    /**
     * Remove prefixo residual "[Pauta]" caso exista em títulos antigos ou editados.
     */
    public static function strip_pauta_prefix(string $title): string {
        return trim((string) preg_replace('/^\s*\[Pauta\]\s*/iu', '', $title));
    }

    /**
     * Extrai texto puro real sem entidades HTML ou espaços invisíveis (&nbsp; / UTF-8 NBSP).
     */
    public static function clean_plain_text(string $html): string {
        $text = wp_strip_all_tags($html, true);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Cria até 30 novas pautas por execução, com trava entre cron e ações manuais.
     */
    public static function sync_all(): array {
        $summary = array(
            'sources' => 0,
            'created' => 0,
            'duplicates' => 0,
            'errors' => 0,
            'locked' => false,
        );

        $token = wp_generate_uuid4();
        $lock = array('token' => $token, 'at' => time());
        if (!add_option(self::LOCK_OPTION, $lock, '', false)) {
            $old = get_option(self::LOCK_OPTION, array());
            if (is_array($old) && (time() - (int) ($old['at'] ?? 0)) > 15 * MINUTE_IN_SECONDS) {
                delete_option(self::LOCK_OPTION);
            }
            if (!add_option(self::LOCK_OPTION, $lock, '', false)) {
                $summary['locked'] = true;
                return $summary;
            }
        }

        try {
            foreach (self::get_sources() as $source) {
                if (empty($source['active'])) {
                    continue;
                }
                $remaining = 30 - $summary['created'];
                if ($remaining <= 0) {
                    break;
                }
                ++$summary['sources'];
                $result = self::sync_source($source, $remaining);
                foreach (array('created', 'duplicates', 'errors') as $key) {
                    $summary[$key] += $result[$key];
                }
            }
            self::log('info', sprintf(
                'Sincronização: %d fontes, %d pautas, %d repetidas, %d erros.',
                $summary['sources'],
                $summary['created'],
                $summary['duplicates'],
                $summary['errors']
            ));
        } finally {
            $current = get_option(self::LOCK_OPTION, array());
            if (is_array($current) && ($current['token'] ?? '') === $token) {
                delete_option(self::LOCK_OPTION);
            }
        }

        return $summary;
    }

    public static function safe_feed_url(string $url): bool {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        return (bool) wp_http_validate_url($url);
    }

    public static function feed_cache_lifetime(): int {
        return 15 * MINUTE_IN_SECONDS;
    }

    private static function sync_source(array $source, int $remaining): array {
        $result = array('created' => 0, 'duplicates' => 0, 'errors' => 0);
        $url = (string) ($source['url'] ?? '');
        $name = (string) ($source['name'] ?? 'Fonte sem nome');
        if (!self::safe_feed_url($url)) {
            self::log('error', 'Fonte recusada por URL insegura: ' . $name);
            ++$result['errors'];
            return $result;
        }

        require_once ABSPATH . WPINC . '/feed.php';
        add_filter('wp_feed_cache_transient_lifetime', array(__CLASS__, 'feed_cache_lifetime'));
        try {
            $feed = fetch_feed($url);
        } finally {
            remove_filter('wp_feed_cache_transient_lifetime', array(__CLASS__, 'feed_cache_lifetime'));
        }

        if (is_wp_error($feed)) {
            self::log('error', 'Falha no RSS ' . $name . ': ' . $feed->get_error_message());
            ++$result['errors'];
            return $result;
        }

        $scan_limit = min(25, max(10, (int) ($source['limit'] ?? 5) * 3));
        $max_create = min(10, max(1, (int) ($source['limit'] ?? 5)), $remaining);
        $items = $feed->get_items(0, $scan_limit);

        foreach ($items as $item) {
            if ($result['created'] >= $max_create) {
                break;
            }
            $date = (int) $item->get_date('U');
            if ($date && $date < time() - 7 * DAY_IN_SECONDS) {
                continue;
            }

            $title = self::strip_pauta_prefix(sanitize_text_field((string) $item->get_title()));
            $title = wp_html_excerpt($title, 180, '');
            if ('' === $title) {
                continue;
            }

            $original = esc_url_raw((string) $item->get_permalink());
            $canonical = self::normalize_article_url($original);
            $guid = sanitize_text_field((string) $item->get_id());
            if ('' === $canonical && '' === $guid) {
                continue;
            }

            $hash = hash('sha256', '' !== $canonical ? $canonical : ($source['id'] . '|' . $guid));
            $raw_desc = (string) $item->get_description();
            $raw_content = (string) $item->get_content();
            $summary_source = strlen($raw_desc) >= 40 ? $raw_desc : $raw_content;
            $summary = wp_trim_words(
                self::clean_plain_text($summary_source),
                85,
                '…'
            );

            $outcome = self::create_pauta($source, $title, $canonical ? $original : '', $summary, $guid, $hash);
            if (isset($result[$outcome])) {
                ++$result[$outcome];
            }
        }
        return $result;
    }

    private static function normalize_article_url(string $url): string {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) $parts['host']);
        if (!in_array($scheme, array('http', 'https'), true) ||
            filter_var($host, FILTER_VALIDATE_IP) ||
            $host === 'localhost' ||
            str_ends_with($host, '.local') ||
            isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        $path = (string) ($parts['path'] ?? '/');
        $path = '/' === $path ? '/' : rtrim($path, '/');
        $query = array();
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        foreach (array_keys($query) as $key) {
            if (str_starts_with(strtolower((string) $key), 'utm_') ||
                in_array(strtolower((string) $key), array('fbclid', 'gclid', 'igshid', 'mc_cid', 'mc_eid'), true)) {
                unset($query[$key]);
            }
        }
        ksort($query);
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $normalized = 'https://' . $host . $port . $path;
        if ($query) {
            $normalized .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return esc_url_raw($normalized);
    }

    private static function resolve_default_author(): int {
        $current = get_current_user_id();
        if ($current > 0) {
            return $current;
        }
        $admins = get_users(array(
            'role__in' => array('editor', 'administrator'),
            'number'   => 1,
            'orderby'  => 'ID',
            'order'    => 'ASC',
            'fields'   => 'ID',
        ));
        return !empty($admins) ? (int) $admins[0] : 1;
    }

    private static function create_pauta(
        array $source,
        string $title,
        string $original,
        string $summary,
        string $guid,
        string $hash
    ): string {
        global $wpdb;
        $table = self::table();

        $reserved = $wpdb->insert(
            $table,
            array(
                'item_hash' => $hash,
                'source_id' => (string) $source['id'],
                'post_id' => 0,
                'created_at' => current_time('mysql', true),
            ),
            array('%s', '%s', '%d', '%s')
        );
        if (false === $reserved) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE item_hash = %s LIMIT 1",
                $hash
            ));
            if ($exists) {
                return 'duplicates';
            }
            self::log('error', 'Não foi possível reservar uma pauta na base de dados.');
            return 'errors';
        }

        $reservation_id = (int) $wpdb->insert_id;
        $category = (int) ($source['category'] ?? 0);
        $clean_title = self::strip_pauta_prefix($title);

        $post_args = array(
            'post_type'     => 'post',
            'post_status'   => 'draft',
            'post_title'    => $clean_title,
            'post_content'  => '',
            'post_excerpt'  => sanitize_textarea_field($summary),
            'post_author'   => self::resolve_default_author(),
            'post_category' => $category && term_exists($category, 'category') ? array($category) : array(),
        );

        $post_id = wp_insert_post($post_args, true);
        if (is_wp_error($post_id) || !$post_id) {
            $wpdb->delete($table, array('id' => $reservation_id), array('%d'));
            self::log('error', 'Falha ao criar rascunho para a fonte ' . $source['name']);
            return 'errors';
        }

        $meta = array(
            '_pian_item_hash'          => $hash,
            '_pian_source_id'          => (string) $source['id'],
            '_pian_source_name'        => (string) $source['name'],
            '_pian_source_url'         => $original,
            '_pian_source_summary'     => sanitize_textarea_field($summary),
            '_pian_original_guid'      => wp_html_excerpt($guid, 255, ''),
            '_pian_editorial_approved' => '0',
        );
        foreach ($meta as $key => $value) {
            update_post_meta($post_id, $key, $value);
        }
        $wpdb->update($table, array('post_id' => (int) $post_id), array('id' => $reservation_id), array('%d'), array('%d'));
        return 'created';
    }

    /**
     * Verifica se a pauta cumpre todos os requisitos para ir ao ar:
     * 1. Aprovação humana ativa (_pian_editorial_approved === '1')
     * 2. Título sem prefixo [Pauta] e com tamanho mínimo
     * 3. Conteúdo jornalístico desenvolvido (>= MIN_CONTENT_CHARS caracteres reais)
     */
    public static function ready_to_publish(int $post_id, string $title, string $content): bool {
        $clean_title = trim($title);
        $plain_content = self::clean_plain_text($content);
        $content_len = function_exists('mb_strlen') ? mb_strlen($plain_content, 'UTF-8') : strlen($plain_content);

        return get_post_meta($post_id, '_pian_editorial_approved', true) === '1'
            && $clean_title !== ''
            && !str_starts_with($clean_title, '[Pauta]')
            && $content_len >= self::MIN_CONTENT_CHARS;
    }

    /**
     * Impede publicação via Editor Clássico, Quick Edit, Bulk Edit, XML-RPC ou WP_Query.
     * Também remove automaticamente qualquer prefixo '[Pauta]' residual do título.
     */
    public static function guard_post_status(array $data, array $postarr): array {
        $post_id = (int) ($postarr['ID'] ?? 0);
        if (!$post_id || !get_post_meta($post_id, '_pian_source_id', true)) {
            return $data;
        }

        // Sempre limpa o prefixo [Pauta] do título salvo no banco
        if (!empty($data['post_title'])) {
            $data['post_title'] = self::strip_pauta_prefix((string) $data['post_title']);
        }

        $title = (string) ($data['post_title'] ?? '');
        $content = (string) ($data['post_content'] ?? '');

        // Se o conteúdo foi esvaziado após aprovação anterior, revoga a aprovação
        $plain_len = function_exists('mb_strlen')
            ? mb_strlen(self::clean_plain_text($content), 'UTF-8')
            : strlen(self::clean_plain_text($content));
        if ($plain_len < self::MIN_CONTENT_CHARS && get_post_meta($post_id, '_pian_editorial_approved', true) === '1') {
            update_post_meta($post_id, '_pian_editorial_approved', '0');
        }

        if (in_array($data['post_status'] ?? '', array('publish', 'future', 'private'), true) &&
            !self::ready_to_publish($post_id, $title, $content)) {
            $data['post_status'] = 'draft';
            self::log('info', 'Publicação bloqueada na pauta #' . $post_id . ' (conteúdo incompleto ou sem aprovação).');
        }
        return $data;
    }

    /**
     * Editor de blocos (Gutenberg / REST API): erro explícito se tentar publicar pauta incompleta.
     */
    public static function guard_rest_publish($prepared_post, $request) {
        if (is_wp_error($prepared_post)) {
            return $prepared_post;
        }
        $post_id = isset($prepared_post->ID) ? (int) $prepared_post->ID : (int) $request->get_param('id');
        if (!$post_id || !get_post_meta($post_id, '_pian_source_id', true)) {
            return $prepared_post;
        }

        if (isset($prepared_post->post_title) && is_string($prepared_post->post_title)) {
            $prepared_post->post_title = self::strip_pauta_prefix($prepared_post->post_title);
        }

        $target_status = $prepared_post->post_status ?? $request->get_param('status');
        if (!in_array($target_status, array('publish', 'future', 'private'), true)) {
            return $prepared_post;
        }

        $title = isset($prepared_post->post_title)
            ? (string) $prepared_post->post_title
            : (string) get_post_field('post_title', $post_id);
        $content = isset($prepared_post->post_content)
            ? (string) $prepared_post->post_content
            : (string) get_post_field('post_content', $post_id);

        if (!self::ready_to_publish($post_id, $title, $content)) {
            return new WP_Error(
                'pian_review_required',
                sprintf(
                    'Publicação bloqueada pelo Plantão IA: a matéria precisa ter pelo menos %d caracteres de texto jornalístico original e estar aprovada no painel lateral.',
                    self::MIN_CONTENT_CHARS
                ),
                array('status' => 403)
            );
        }
        return $prepared_post;
    }

    /**
     * Rede de segurança adicional caso algum plugin externo altere o status diretamente.
     */
    public static function guard_status_transition(string $new_status, string $old_status, WP_Post $post): void {
        if ($post->post_type !== 'post' || !in_array($new_status, array('publish', 'future', 'private'), true)) {
            return;
        }
        if (!get_post_meta($post->ID, '_pian_source_id', true)) {
            return;
        }
        if (!self::ready_to_publish($post->ID, (string) $post->post_title, (string) $post->post_content)) {
            wp_update_post(array(
                'ID'          => $post->ID,
                'post_status' => 'draft',
                'post_title'  => self::strip_pauta_prefix((string) $post->post_title),
            ));
        }
    }

    /**
     * Camada de Quarentena Front-End: exclui das listagens públicas qualquer pauta não aprovada.
     */
    public static function exclude_unapproved_from_frontend(WP_Query $query): void {
        if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST && current_user_can('edit_posts'))) {
            return;
        }
        $post_type = $query->get('post_type');
        if (!empty($post_type) && $post_type !== 'post' && (!is_array($post_type) || !in_array('post', $post_type, true))) {
            return;
        }
        $meta_query = (array) $query->get('meta_query');
        $meta_query[] = array(
            'relation' => 'OR',
            array(
                'key'     => '_pian_source_id',
                'compare' => 'NOT EXISTS',
            ),
            array(
                'key'     => '_pian_editorial_approved',
                'value'   => '1',
                'compare' => '=',
            ),
        );
        $query->set('meta_query', $meta_query);
    }

    /**
     * Bloqueia acesso público direto a URLs de pautas não aprovadas ou vazias.
     */
    public static function block_unapproved_singular_frontend(): void {
        if (is_admin() || !is_singular('post')) {
            return;
        }
        $post_id = get_queried_object_id();
        if (!$post_id || !get_post_meta($post_id, '_pian_source_id', true)) {
            return;
        }
        $post = get_post($post_id);
        if (!$post) {
            return;
        }
        if (!self::ready_to_publish($post_id, (string) $post->post_title, (string) $post->post_content)) {
            if (current_user_can('edit_post', $post_id)) {
                return; // Permite preview apenas para editores autenticados
            }
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();
        }
    }

    /**
     * Garante que o prefixo [Pauta] nunca apareça no site público, mesmo em posts antigos.
     */
    public static function sanitize_public_title(string $title, int $post_id = 0): string {
        if (!is_admin()) {
            return self::strip_pauta_prefix($title);
        }
        return $title;
    }
}
