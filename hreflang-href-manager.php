<?php
/**
 * Plugin Name: Hreflang & Href Manager
 * Description: Kelola hreflang untuk Artikel, Produk WooCommerce, Page, Elementor Template, dan URL arsip/kategori melalui dashboard WordPress.
 * Version: 1.2.3
 * Author: Digital Marketing Adhigana Group
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: hreflang-href-manager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class HHM_Hreflang_Href_Manager
{
    const OPTION = 'hhm_hreflang_rules';
    const DEFAULTS_HASH_OPTION = 'hhm_default_rules_hash';
    const NONCE_ACTION = 'hhm_save_rules';
    const META_NONCE_ACTION = 'hhm_save_content_mapping';

    public function __construct()
    {
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_post_hhm_save_rules', [$this, 'save_rules']);

        // Post, Page, WooCommerce Product, and Elementor Template editor.
        add_action('add_meta_boxes', [$this, 'register_meta_boxes']);
        add_action('save_post', [$this, 'save_content_mapping'], 10, 2);

        // WooCommerce Product Category edit screen.
        add_action('product_cat_edit_form_fields', [$this, 'render_product_cat_fields'], 10, 2);
        add_action('edited_product_cat', [$this, 'save_product_cat_mapping'], 10, 2);

        add_action('wp_head', [$this, 'print_hreflang_tags'], 2);

        // Re-sync default-rules.json into the database whenever the file changes.
        add_action('admin_init', [__CLASS__, 'sync_default_rules']);
    }

    public static function activate()
    {
        if (get_option(self::OPTION, null) === null) {
            add_option(self::OPTION, self::load_default_rules(), '', false);
        }

        self::sync_default_rules();
    }

    private static function load_default_rules()
    {
        $file = __DIR__ . '/default-rules.json';
        $json = is_readable($file) ? file_get_contents($file) : '[]';
        $rules = json_decode((string) $json, true);

        return is_array($rules) ? $rules : [];
    }

    /**
     * Merge default-rules.json into the stored rules when the file has changed.
     * The JSON is only a set of defaults:
     * - Missing URLs are added (marked source=default) and appear in the editors.
     * - A row still holding untouched default values is refreshed from the file.
     * - Rows edited in the Hreflang Manager table or in a Post/Page/Product/Category
     *   editor are never overwritten.
     */
    public static function sync_default_rules()
    {
        $file = __DIR__ . '/default-rules.json';

        if (!is_readable($file)) {
            return;
        }

        $hash = md5_file($file);

        if (!$hash || get_option(self::DEFAULTS_HASH_OPTION) === $hash) {
            return;
        }

        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];

        $key = static function ($url) {
            return strtolower(untrailingslashit(preg_replace('#^https?://#i', '', trim((string) $url))));
        };

        $index_by_page = [];
        $linked_pages = [];

        foreach ($stored as $i => $rule) {
            if (empty($rule['page'])) {
                continue;
            }

            $k = $key($rule['page']);

            if (!empty($rule['object_id'])) {
                $linked_pages[$k] = true;
            } elseif (!isset($index_by_page[$k])) {
                $index_by_page[$k] = $i;
            }
        }

        foreach (self::load_default_rules() as $default) {
            if (empty($default['page'])) {
                continue;
            }

            $k = $key($default['page']);
            $default['source'] = 'default';

            if (isset($linked_pages[$k])) {
                continue; // Managed from an editor screen.
            }

            if (!isset($index_by_page[$k])) {
                $stored[] = $default;
                $index_by_page[$k] = count($stored) - 1;
                continue;
            }

            $row = $stored[$index_by_page[$k]];

            // Untouched default: tagged by a previous sync, or imported by v1.1.x (no object_id key).
            $is_default = ($row['source'] ?? '') === 'default' || !array_key_exists('object_id', $row);

            if ($is_default) {
                $stored[$index_by_page[$k]] = $default;
            }
        }

        update_option(self::OPTION, array_values($stored), false);
        update_option(self::DEFAULTS_HASH_OPTION, $hash, false);
    }

    private function normalize_url($url)
    {
        $url = trim((string) $url);

        if ($url === '') {
            return '';
        }

        return esc_url_raw($url, ['http', 'https']);
    }

    private function get_rules()
    {
        $rules = get_option(self::OPTION, []);

        return is_array($rules) ? $rules : [];
    }

    /**
     * Compare URL by host and path, ignoring scheme, query string, and trailing slash.
     */
    private function url_matches($a, $b)
    {
        $a = $this->normalize_url($a);
        $b = $this->normalize_url($b);

        if (!$a || !$b) {
            return false;
        }

        $a_host = strtolower((string) wp_parse_url($a, PHP_URL_HOST));
        $b_host = strtolower((string) wp_parse_url($b, PHP_URL_HOST));
        $a_path = (string) wp_parse_url($a, PHP_URL_PATH);
        $b_path = (string) wp_parse_url($b, PHP_URL_PATH);

        return $a_host !== ''
            && $a_host === $b_host
            && untrailingslashit($a_path) === untrailingslashit($b_path);
    }

    public function admin_menu()
    {
        add_menu_page(
            'Hreflang & Href Manager',
            'Hreflang Manager',
            'manage_options',
            'hhm-hreflang-manager',
            [$this, 'render_admin'],
            'dashicons-admin-links',
            81
        );
    }

    /**
     * Add mapping fields to Posts, Pages, WooCommerce Products, and Elementor Templates.
     */
    public function register_meta_boxes()
    {
        $screens = ['post', 'page', 'product', 'elementor_library'];

        foreach ($screens as $screen) {
            add_meta_box(
                'hhm-hreflang-box',
                'Href Mapping',
                [$this, 'render_content_meta_box'],
                $screen,
                'normal',
                'default'
            );
        }
    }

    /**
     * Find the mapping for a URL / object, in priority order:
     *   1. Rule linked to this exact object (saved from the Post/Page/Product/Category editor).
     *   2. Rule whose source URL ("page") is this URL.
     *   3. Rule that lists this URL as one of its id / en / x-default alternates.
     * The object type check prevents a Product Category term ID from colliding
     * with a Post, Page, Product, or Elementor Template ID.
     *
     * With $enabled_only, disabled URL-matched rules are skipped (used on the frontend).
     * A disabled object-linked rule is still returned so "unchecked" means "no tags".
     */
    private function find_rule_for_url($url, $object_id = 0, $object_type = '', $enabled_only = false)
    {
        $rules = $this->get_rules();

        if ($object_id) {
            foreach ($rules as $index => $rule) {
                if (empty($rule['object_id']) || (int) $rule['object_id'] !== (int) $object_id) {
                    continue;
                }

                $stored_type = isset($rule['object_type']) ? (string) $rule['object_type'] : '';

                if ($object_type === '' || $stored_type === $object_type) {
                    return [$index, $rule];
                }

                // Existing pre-1.2.0 content records may not have object_type.
                if ($stored_type === '' && $object_type !== 'taxonomy') {
                    return [$index, $rule];
                }
            }
        }

        if (!$url) {
            return [null, null];
        }

        $passes = [['page'], ['id', 'en', 'x_default']];

        foreach ($passes as $fields) {
            foreach ($rules as $index => $rule) {
                if ($enabled_only && empty($rule['enabled'])) {
                    continue;
                }

                $stored_type = isset($rule['object_type']) ? (string) $rule['object_type'] : '';

                if ($object_type === 'taxonomy' && $stored_type !== '' && $stored_type !== 'taxonomy') {
                    continue;
                }

                if ($object_type !== '' && $object_type !== 'taxonomy' && $stored_type === 'taxonomy') {
                    continue;
                }

                foreach ($fields as $field) {
                    if (!empty($rule[$field]) && $this->url_matches($url, $rule[$field])) {
                        return [$index, $rule];
                    }
                }
            }
        }

        return [null, null];
    }

    /**
     * Whether any rule other than $skip_index lists $url (as source or alternate).
     */
    private function other_rule_covers_url(array $rules, $url, $skip_index)
    {
        foreach ($rules as $i => $rule) {
            if ($skip_index !== null && $i === $skip_index) {
                continue;
            }

            foreach (['page', 'id', 'en', 'x_default'] as $field) {
                if (!empty($rule[$field]) && $this->url_matches($url, $rule[$field])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Store a mapping saved from a Post/Page/Product/Category editor.
     * Unlinked rows (JSON defaults / manual rows) with the same source URL are removed,
     * so the editor's values are the only ones that apply to this URL.
     */
    private function store_object_record(array $rules, $existing_index, array $record)
    {
        if ($existing_index !== null) {
            $rules[$existing_index] = $record;
        } else {
            $rules[] = $record;
            $existing_index = count($rules) - 1;
        }

        foreach ($rules as $i => $rule) {
            if (
                $i !== $existing_index
                && empty($rule['object_id'])
                && !empty($rule['page'])
                && $this->url_matches($rule['page'], $record['page'])
            ) {
                unset($rules[$i]);
            }
        }

        update_option(self::OPTION, array_values($rules), false);
        $this->purge_cache($record);
    }

    /**
     * Ask LiteSpeed Cache (if active) to drop cached copies of the affected URLs.
     */
    private function purge_cache(array $record)
    {
        $home_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));

        foreach (['page', 'id', 'en', 'x_default'] as $field) {
            if (empty($record[$field])) {
                continue;
            }

            if (strtolower((string) wp_parse_url($record[$field], PHP_URL_HOST)) === $home_host) {
                do_action('litespeed_purge_url', $record[$field]);
            }
        }
    }

    public function render_content_meta_box($post)
    {
        $permalink = get_permalink($post);
        [$index, $rule] = $this->find_rule_for_url($permalink, $post->ID, $post->post_type);
        $rule = is_array($rule) ? $rule : [];

        wp_nonce_field(self::META_NONCE_ACTION, 'hhm_content_nonce');

        $enabled = array_key_exists('enabled', $rule) ? !empty($rule['enabled']) : false;
        $id_url = $rule['id'] ?? '';
        $en_url = $rule['en'] ?? '';
        $default_url = $rule['x_default'] ?? '';
        ?>
        <div class="hhm-meta-box">
            <p>
                <label>
                    <input type="checkbox" name="hhm_enabled" value="1" <?php checked($enabled); ?>>
                    Aktifkan hreflang untuk konten ini
                </label>
            </p>
            <p>
                <strong>Jenis konten:</strong>
                <?php
                $type = get_post_type_object(get_post_type($post));
                echo esc_html($type ? $type->labels->singular_name : get_post_type($post));
                ?>
            </p>
            <p>
                <strong>URL halaman ini:</strong><br>
                <code><?php echo esc_html($permalink); ?></code>
            </p>
            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="hhm_href_id">URL Bahasa Indonesia (hreflang="id")</label></th>
                    <td>
                        <input type="url" class="large-text" id="hhm_href_id" name="hhm_href_id"
                               value="<?php echo esc_attr($id_url); ?>"
                               placeholder="https://dexindo.com/halaman/">
                    </td>
                </tr>
                <tr>
                    <th><label for="hhm_href_en">URL Bahasa Inggris (hreflang="en")</label></th>
                    <td>
                        <input type="url" class="large-text" id="hhm_href_en" name="hhm_href_en"
                               value="<?php echo esc_attr($en_url); ?>"
                               placeholder="https://dexindo.com/en/page/">
                    </td>
                </tr>
                <tr>
                    <th><label for="hhm_href_default">URL Default (hreflang="x-default")</label></th>
                    <td>
                        <input type="url" class="large-text" id="hhm_href_default" name="hhm_href_default"
                               value="<?php echo esc_attr($default_url); ?>"
                               placeholder="Opsional">
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    public function save_content_mapping($post_id, $post)
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $supported_types = ['post', 'page', 'product', 'elementor_library'];

        if (!in_array(get_post_type($post_id), $supported_types, true)) {
            return;
        }

        if (
            !isset($_POST['hhm_content_nonce'])
            || !wp_verify_nonce(
                sanitize_text_field(wp_unslash($_POST['hhm_content_nonce'])),
                self::META_NONCE_ACTION
            )
        ) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        $permalink = $this->normalize_url(get_permalink($post_id));

        if (!$permalink) {
            return;
        }

        $id_url = $this->normalize_url(isset($_POST['hhm_href_id']) ? wp_unslash($_POST['hhm_href_id']) : '');
        $en_url = $this->normalize_url(isset($_POST['hhm_href_en']) ? wp_unslash($_POST['hhm_href_en']) : '');
        $default_url = $this->normalize_url(isset($_POST['hhm_href_default']) ? wp_unslash($_POST['hhm_href_default']) : '');
        $enabled = isset($_POST['hhm_enabled']);
        $object_type = get_post_type($post_id);

        $rules = $this->get_rules();
        $existing_index = null;

        // Prefer the record already assigned to this object.
        foreach ($rules as $i => $rule) {
            if (
                !empty($rule['object_id'])
                && (int) $rule['object_id'] === (int) $post_id
                && (($rule['object_type'] ?? '') === $object_type || empty($rule['object_type']))
            ) {
                $existing_index = $i;
                break;
            }
        }

        if (!$enabled && !$id_url && !$en_url && !$default_url) {
            // Nothing entered: drop the editor record. If a default/manual row still covers
            // this URL, keep a disabled record instead so "no hreflang" is respected.
            if (!$this->other_rule_covers_url($rules, $permalink, $existing_index)) {
                if ($existing_index !== null) {
                    unset($rules[$existing_index]);
                    update_option(self::OPTION, array_values($rules), false);
                }
                return;
            }
        }

        $record = [
            'page' => $permalink,
            'id' => $id_url,
            'en' => $en_url,
            'x_default' => $default_url,
            'enabled' => $enabled,
            'object_id' => (int) $post_id,
            'object_type' => $object_type,
            'object_title' => get_the_title($post_id),
        ];

        $this->store_object_record($rules, $existing_index, $record);
    }

    /**
     * Render mapping fields on WooCommerce Products > Categories > Edit.
     */
    public function render_product_cat_fields($term, $taxonomy)
    {
        $permalink = get_term_link($term, 'product_cat');

        if (is_wp_error($permalink)) {
            $permalink = '';
        }

        [$index, $rule] = $this->find_rule_for_url($permalink, $term->term_id, 'taxonomy');
        $rule = is_array($rule) ? $rule : [];

        $enabled = !empty($rule['enabled']);
        $id_url = $rule['id'] ?? '';
        $en_url = $rule['en'] ?? '';
        $default_url = $rule['x_default'] ?? '';
        ?>
        <tr class="form-field">
            <th scope="row"><label>Hreflang Mapping</label></th>
            <td>
                <?php wp_nonce_field(self::META_NONCE_ACTION, 'hhm_product_cat_nonce'); ?>
                <label>
                    <input type="checkbox" name="hhm_enabled" value="1" <?php checked($enabled); ?>>
                    Aktifkan hreflang untuk kategori ini
                </label>
                <p class="description">Atur pasangan URL bahasa untuk kategori produk ini.</p>
            </td>
        </tr>
        <tr class="form-field">
            <th scope="row"><label>URL Kategori</label></th>
            <td><code><?php echo esc_html($permalink); ?></code></td>
        </tr>
        <tr class="form-field">
            <th scope="row"><label for="hhm_href_id">URL Bahasa Indonesia (hreflang="id")</label></th>
            <td>
                <input type="url" class="large-text" id="hhm_href_id" name="hhm_href_id"
                       value="<?php echo esc_attr($id_url); ?>"
                       placeholder="https://dexindo.com/kategori/">
            </td>
        </tr>
        <tr class="form-field">
            <th scope="row"><label for="hhm_href_en">URL Bahasa Inggris (hreflang="en")</label></th>
            <td>
                <input type="url" class="large-text" id="hhm_href_en" name="hhm_href_en"
                       value="<?php echo esc_attr($en_url); ?>"
                       placeholder="https://dexindo.com/en/category/">
            </td>
        </tr>
        <tr class="form-field">
            <th scope="row"><label for="hhm_href_default">URL Default (hreflang="x-default")</label></th>
            <td>
                <input type="url" class="large-text" id="hhm_href_default" name="hhm_href_default"
                       value="<?php echo esc_attr($default_url); ?>"
                       placeholder="Opsional">
            </td>
        </tr>
        <?php
    }

    /**
     * Save mapping from WooCommerce Product Category edit screen.
     */
    public function save_product_cat_mapping($term_id, $tt_id)
    {
        if (
            !isset($_POST['hhm_product_cat_nonce'])
            || !wp_verify_nonce(
                sanitize_text_field(wp_unslash($_POST['hhm_product_cat_nonce'])),
                self::META_NONCE_ACTION
            )
        ) {
            return;
        }

        if (!current_user_can('edit_term', $term_id)) {
            return;
        }

        $term = get_term($term_id, 'product_cat');

        if (!$term || is_wp_error($term)) {
            return;
        }

        $term_link = get_term_link($term, 'product_cat');

        if (is_wp_error($term_link)) {
            return;
        }

        $permalink = $this->normalize_url($term_link);

        if (!$permalink) {
            return;
        }

        $id_url = $this->normalize_url(isset($_POST['hhm_href_id']) ? wp_unslash($_POST['hhm_href_id']) : '');
        $en_url = $this->normalize_url(isset($_POST['hhm_href_en']) ? wp_unslash($_POST['hhm_href_en']) : '');
        $default_url = $this->normalize_url(isset($_POST['hhm_href_default']) ? wp_unslash($_POST['hhm_href_default']) : '');
        $enabled = isset($_POST['hhm_enabled']);

        $rules = $this->get_rules();
        $existing_index = null;

        // Prefer the existing mapping for this exact taxonomy term.
        foreach ($rules as $i => $rule) {
            if (
                !empty($rule['object_id'])
                && (int) $rule['object_id'] === (int) $term_id
                && ($rule['object_type'] ?? '') === 'taxonomy'
            ) {
                $existing_index = $i;
                break;
            }
        }

        if (!$enabled && !$id_url && !$en_url && !$default_url) {
            // Nothing entered: drop the editor record. If a default/manual row still covers
            // this URL, keep a disabled record instead so "no hreflang" is respected.
            if (!$this->other_rule_covers_url($rules, $permalink, $existing_index)) {
                if ($existing_index !== null) {
                    unset($rules[$existing_index]);
                    update_option(self::OPTION, array_values($rules), false);
                }
                return;
            }
        }

        $record = [
            'page' => $permalink,
            'id' => $id_url,
            'en' => $en_url,
            'x_default' => $default_url,
            'enabled' => $enabled,
            'object_id' => (int) $term_id,
            'object_type' => 'taxonomy',
            'object_title' => $term->name,
        ];

        $this->store_object_record($rules, $existing_index, $record);
    }

    public function save_rules()
    {
        if (!current_user_can('manage_options')) {
            wp_die('Anda tidak memiliki izin untuk melakukan tindakan ini.');
        }

        check_admin_referer(self::NONCE_ACTION);

        $pages = isset($_POST['page']) ? (array) wp_unslash($_POST['page']) : [];
        $ids = isset($_POST['href_id']) ? (array) wp_unslash($_POST['href_id']) : [];
        $ens = isset($_POST['href_en']) ? (array) wp_unslash($_POST['href_en']) : [];
        $defaults = isset($_POST['href_default']) ? (array) wp_unslash($_POST['href_default']) : [];
        $enabled = isset($_POST['enabled']) ? (array) wp_unslash($_POST['enabled']) : [];
        $object_ids = isset($_POST['object_id']) ? (array) wp_unslash($_POST['object_id']) : [];
        $object_types = isset($_POST['object_type']) ? (array) wp_unslash($_POST['object_type']) : [];
        $object_titles = isset($_POST['object_title']) ? (array) wp_unslash($_POST['object_title']) : [];

        $rules = [];

        foreach ($pages as $key => $page) {
            $page = $this->normalize_url($page);

            if (!$page) {
                continue;
            }

            $rules[] = [
                'page' => $page,
                'id' => $this->normalize_url($ids[$key] ?? ''),
                'en' => $this->normalize_url($ens[$key] ?? ''),
                'x_default' => $this->normalize_url($defaults[$key] ?? ''),
                'enabled' => isset($enabled[$key]) && $enabled[$key] === '1',
                'object_id' => absint($object_ids[$key] ?? 0),
                'object_type' => sanitize_key($object_types[$key] ?? ''),
                'object_title' => sanitize_text_field($object_titles[$key] ?? ''),
            ];
        }

        // Remove duplicate source URLs. A row linked to a Post/Page/Product/Category
        // always beats an unlinked row; otherwise the first row wins.
        $key_of = static function ($url) {
            return strtolower(untrailingslashit(preg_replace('#^https?://#i', '', (string) $url)));
        };

        $linked = [];

        foreach ($rules as $rule) {
            if ($rule['object_id']) {
                $linked[$key_of($rule['page'])] = true;
            }
        }

        $unique = [];
        $seen = [];

        foreach ($rules as $rule) {
            $key = $key_of($rule['page']);

            if (isset($seen[$key]) || (!$rule['object_id'] && isset($linked[$key]))) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $rule;
        }

        update_option(self::OPTION, $unique, false);

        wp_safe_redirect(
            add_query_arg(
                ['page' => 'hhm-hreflang-manager', 'updated' => '1'],
                admin_url('admin.php')
            )
        );
        exit;
    }

    private function get_current_url()
    {
        if (is_preview() || is_admin() || wp_doing_ajax()) {
            return '';
        }

        $scheme = is_ssl() ? 'https://' : 'http://';
        $host = isset($_SERVER['HTTP_HOST'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST']))
            : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';

        if (!$host) {
            return '';
        }

        return $this->normalize_url($scheme . $host . $uri);
    }

    public function print_hreflang_tags()
    {
        if (is_admin() || is_feed() || is_robots() || is_preview()) {
            return;
        }

        $current = $this->get_current_url();

        if (!$current) {
            return;
        }

        // Editor-linked mapping for the queried Post/Page/Product/Category wins over URL rules.
        $object_id = 0;
        $object_type = '';
        $queried = get_queried_object();

        if ($queried instanceof WP_Term && $queried->taxonomy === 'product_cat') {
            $object_id = (int) $queried->term_id;
            $object_type = 'taxonomy';
        } elseif ($queried instanceof WP_Post && is_singular()) {
            $object_id = (int) $queried->ID;
            $object_type = $queried->post_type;
        }

        [, $rule] = $this->find_rule_for_url($current, $object_id, $object_type, true);

        if (!is_array($rule) || empty($rule['enabled'])) {
            return;
        }

        foreach (['id' => 'id', 'en' => 'en', 'x_default' => 'x-default'] as $field => $language) {
            if (empty($rule[$field])) {
                continue;
            }

            $href = $this->normalize_url($rule[$field]);

            if (!$href) {
                continue;
            }

            printf(
                "<link rel=\"alternate\" hreflang=\"%s\" href=\"%s\" />\n",
                esc_attr($language),
                esc_url($href)
            );
        }
    }

    public function render_admin()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $rules = $this->get_rules();
        ?>
        <div class="wrap hhm-wrap">
            <h1>Hreflang Mapping</h1>
            <p>Kelola hreflang untuk Artikel, Produk, Page, Elementor Template, serta URL arsip/kategori.</p>

            <?php if (isset($_GET['updated'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Mapping hreflang berhasil disimpan.</p></div>
            <?php endif; ?>

            <div class="notice notice-info inline">
                <p><strong>Konten yang didukung:</strong> Artikel (Post), Page, Produk (WooCommerce), Elementor Template, dan Product Category. URL kategori/taxonomy lain serta arsip dapat dikelola dari tabel di bawah.</p>
            </div>
            <div class="notice notice-warning inline">
                <p><strong>Periksa pasangan URL:</strong> Pastikan URL bahasa Indonesia dan Inggris mengarah ke halaman yang setara.</p>
            </div>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="hhm_save_rules">
                <?php wp_nonce_field(self::NONCE_ACTION); ?>

                <div class="hhm-toolbar">
                    <button type="button" class="button" id="hhm-add-row">+ Tambah mapping URL</button>
                    <span class="description"><?php echo esc_html(count($rules)); ?> mapping tersimpan</span>
                </div>

                <div class="hhm-table-wrap">
                    <table class="widefat striped" id="hhm-table">
                        <thead>
                            <tr>
                                <th style="width:25%">URL halaman / konten</th>
                                <th style="width:23%">Href Indonesia (id)</th>
                                <th style="width:23%">Href English (en)</th>
                                <th style="width:20%">Href x-default</th>
                                <th style="width:5%">Aktif</th>
                                <th style="width:4%"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rules as $rule) : ?>
                                <?php $this->render_row($rule); ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <p class="submit"><button type="submit" class="button button-primary button-large">Simpan perubahan</button></p>
            </form>

            <hr>
            <h2>Cara mengelola konten</h2>
            <ol>
                <li>Buka Posts, Pages, Products, atau Templates, lalu edit konten yang ingin dipasangkan.</li>
                <li>Untuk kategori produk, buka <strong>Products → Categories → Edit</strong>.</li>
                <li>Isi URL Indonesia, URL Inggris, dan opsional x-default pada panel Href Mapping.</li>
                <li>Centang aktifkan hreflang, lalu Update/Publish.</li>
            </ol>
            <p><strong>Catatan SEO:</strong> Jika Yoast SEO, Rank Math, Polylang, WPML, atau plugin lain sudah mengeluarkan hreflang, nonaktifkan output yang bertabrakan agar tidak ada tag duplikat. Plugin ini tidak mengubah canonical URL.</p>
        </div>

        <style>
            .hhm-toolbar{display:flex;gap:14px;align-items:center;margin:16px 0}
            .hhm-table-wrap{overflow-x:auto}
            #hhm-table input[type=url]{width:100%;min-width:145px}
            #hhm-table td{vertical-align:middle}
            .hhm-object-label{display:block;color:#646970;margin-top:5px;font-size:12px}
            .hhm-meta-box code{overflow-wrap:anywhere}
            @media(max-width:900px){#hhm-table{min-width:1050px}}
        </style>

        <script>
        (function(){
            const body = document.querySelector('#hhm-table tbody');
            const add = document.querySelector('#hhm-add-row');
            if (!body || !add) return;

            const reindex = () => body.querySelectorAll('tr').forEach((tr, i) => {
                const checkbox = tr.querySelector('input[type="checkbox"]');
                if (checkbox) checkbox.name = 'enabled[' + i + ']';
            });

            const rowHTML = () => `<tr>
                <td>
                    <input type="url" name="page[]" value="" placeholder="https://dexindo.com/page/" required>
                    <span class="hhm-object-label">URL manual / arsip / kategori</span>
                    <input type="hidden" name="object_id[]" value="0">
                    <input type="hidden" name="object_type[]" value="">
                    <input type="hidden" name="object_title[]" value="">
                </td>
                <td><input type="url" name="href_id[]" value="" placeholder="https://dexindo.com/halaman/"></td>
                <td><input type="url" name="href_en[]" value="" placeholder="https://dexindo.com/en/page/"></td>
                <td><input type="url" name="href_default[]" value="" placeholder="Opsional"></td>
                <td style="text-align:center"><input type="checkbox" value="1" checked></td>
                <td><button type="button" class="button-link-delete hhm-remove">Hapus</button></td>
            </tr>`;

            add.addEventListener('click', () => {
                body.insertAdjacentHTML('beforeend', rowHTML());
                reindex();
            });

            body.addEventListener('click', event => {
                const target = event.target;
                if (target && target.classList.contains('hhm-remove')) {
                    event.preventDefault();
                    const row = target.closest('tr');
                    if (row) row.remove();
                    reindex();
                }
            });

            reindex();
        })();
        </script>
        <?php
    }

    private function render_row($rule)
    {
        $page = esc_attr($rule['page'] ?? '');
        $id = esc_attr($rule['id'] ?? '');
        $en = esc_attr($rule['en'] ?? '');
        $default = esc_attr($rule['x_default'] ?? '');
        $enabled = !empty($rule['enabled']);
        $object_id = absint($rule['object_id'] ?? 0);
        $object_type = sanitize_key($rule['object_type'] ?? '');
        $object_title = esc_html($rule['object_title'] ?? '');

        $type_labels = [
            'post' => 'Artikel',
            'page' => 'Page',
            'product' => 'Produk',
            'elementor_library' => 'Elementor Template',
            'taxonomy' => 'Product Category',
        ];

        $source_label = $object_id
            ? (($type_labels[$object_type] ?? 'Konten') . ($object_title ? ' — ' . $object_title : '') . ' (#' . $object_id . ')')
            : 'URL manual / arsip / kategori';
        ?>
        <tr>
            <td>
                <input type="url" name="page[]" value="<?php echo $page; ?>" placeholder="https://dexindo.com/page/" required>
                <span class="hhm-object-label"><?php echo esc_html($source_label); ?></span>
                <input type="hidden" name="object_id[]" value="<?php echo esc_attr($object_id); ?>">
                <input type="hidden" name="object_type[]" value="<?php echo esc_attr($object_type); ?>">
                <input type="hidden" name="object_title[]" value="<?php echo esc_attr($rule['object_title'] ?? ''); ?>">
            </td>
            <td><input type="url" name="href_id[]" value="<?php echo $id; ?>" placeholder="https://dexindo.com/halaman/"></td>
            <td><input type="url" name="href_en[]" value="<?php echo $en; ?>" placeholder="https://dexindo.com/en/page/"></td>
            <td><input type="url" name="href_default[]" value="<?php echo $default; ?>" placeholder="Opsional"></td>
            <td style="text-align:center"><input type="checkbox" name="enabled[]" value="1" <?php checked($enabled); ?>></td>
            <td><button type="button" class="button-link-delete hhm-remove">Hapus</button></td>
        </tr>
        <?php
    }
}

register_activation_hook(__FILE__, ['HHM_Hreflang_Href_Manager', 'activate']);
new HHM_Hreflang_Href_Manager();
