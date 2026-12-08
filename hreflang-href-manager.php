<?php
/**
 * Plugin Name: Hreflang & Href Manager
 * Description: Kelola hreflang untuk Artikel, Produk WooCommerce, Page, dan URL arsip/kategori melalui dashboard WordPress.
 * Version: 1.1.1
 * Author: Digital Marketing Adhigana Group
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: hreflang-href-manager
 */

if (!defined('ABSPATH')) {
    exit;
}

final class HHM_Hreflang_Href_Manager {
    const OPTION = 'hhm_hreflang_rules';
    const NONCE_ACTION = 'hhm_save_rules';
    const META_NONCE_ACTION = 'hhm_save_content_mapping';

    public function __construct() {
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_post_hhm_save_rules', [$this, 'save_rules']);
        add_action('add_meta_boxes', [$this, 'register_meta_boxes']);
        add_action('save_post', [$this, 'save_content_mapping'], 10, 2);
        add_action('wp_head', [$this, 'print_hreflang_tags'], 2);
    }

    public static function activate() {
        if (get_option(self::OPTION, null) === null) {
            $json = is_readable(__DIR__ . '/default-rules.json')
                ? file_get_contents(__DIR__ . '/default-rules.json')
                : '[]';
            $rules = json_decode($json, true);
            add_option(self::OPTION, is_array($rules) ? $rules : [], '', false);
        }
    }

    private function normalize_url($url) {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }
        return esc_url_raw($url, ['http', 'https']);
    }

    private function get_rules() {
        $rules = get_option(self::OPTION, []);
        return is_array($rules) ? $rules : [];
    }

    private function url_matches($a, $b) {
        $a = $this->normalize_url($a);
        $b = $this->normalize_url($b);
        if (!$a || !$b) {
            return false;
        }

        $a_host = strtolower((string) wp_parse_url($a, PHP_URL_HOST));
        $b_host = strtolower((string) wp_parse_url($b, PHP_URL_HOST));
        $a_path = (string) wp_parse_url($a, PHP_URL_PATH);
        $b_path = (string) wp_parse_url($b, PHP_URL_PATH);

        return $a_host === $b_host
            && untrailingslashit($a_path) === untrailingslashit($b_path);
    }

    public function admin_menu() {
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
     * Add mapping fields to WordPress Posts, Pages, and WooCommerce Products.
     */
    public function register_meta_boxes() {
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

    private function find_rule_for_url($url, $post_id = 0) {
        foreach ($this->get_rules() as $index => $rule) {
            if ($post_id && !empty($rule['object_id']) && (int) $rule['object_id'] === (int) $post_id) {
                return [$index, $rule];
            }

            foreach (['page', 'id', 'en', 'x_default'] as $field) {
                if (!empty($rule[$field]) && $this->url_matches($url, $rule[$field])) {
                    return [$index, $rule];
                }
            }
        }

        return [null, null];
    }

    public function render_content_meta_box($post) {
        $permalink = get_permalink($post);
        [$index, $rule] = $this->find_rule_for_url($permalink, $post->ID);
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
            <p><strong>Jenis konten:</strong>
                <?php
                $type = get_post_type_object(get_post_type($post));
                echo esc_html($type ? $type->labels->singular_name : get_post_type($post));
                ?>
            </p>
            <p><strong>URL halaman ini:</strong><br>
                <code><?php echo esc_html($permalink); ?></code>
            </p>
            <table class="form-table" role="presentation">
                <tr>
                    <th><label for="hhm_href_id">URL Bahasa Indonesia (hreflang="id")</label></th>
                    <td><input type="url" class="large-text" id="hhm_href_id" name="hhm_href_id" value="<?php echo esc_attr($id_url); ?>" placeholder="https://example.com/halaman/"></td>
                </tr>
                <tr>
                    <th><label for="hhm_href_en">URL Bahasa Inggris (hreflang="en")</label></th>
                    <td><input type="url" class="large-text" id="hhm_href_en" name="hhm_href_en" value="<?php echo esc_attr($en_url); ?>" placeholder="https://example.com/en/page/"></td>
                </tr>
                <tr>
                    <th><label for="hhm_href_default">URL Default (hreflang="x-default")</label></th>
                    <td><input type="url" class="large-text" id="hhm_href_default" name="hhm_href_default" value="<?php echo esc_attr($default_url); ?>" placeholder="Opsional"></td>
                </tr>
            </table>
        </div>
        <?php
    }

    public function save_content_mapping($post_id, $post) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if (!in_array(get_post_type($post_id), ['post', 'page', 'product'], true)) {
            return;
        }
        if (!isset($_POST['hhm_content_nonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['hhm_content_nonce'])), self::META_NONCE_ACTION)) {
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

        $rules = $this->get_rules();
        $existing_index = null;

        // Prefer the record already assigned to this object, then match its current/alternate URL.
        foreach ($rules as $i => $rule) {
            if (!empty($rule['object_id']) && (int) $rule['object_id'] === (int) $post_id) {
                $existing_index = $i;
                break;
            }
        }
        if ($existing_index === null) {
            foreach ($rules as $i => $rule) {
                foreach (['page', 'id', 'en', 'x_default'] as $field) {
                    if (!empty($rule[$field]) && $this->url_matches($permalink, $rule[$field])) {
                        $existing_index = $i;
                        break 2;
                    }
                }
            }
        }

        // If the mapping is cleared and disabled, remove the associated record.
        if (!$enabled && !$id_url && !$en_url && !$default_url) {
            if ($existing_index !== null) {
                unset($rules[$existing_index]);
                update_option(self::OPTION, array_values($rules), false);
            }
            return;
        }

        $record = [
            'page' => $permalink,
            'id' => $id_url,
            'en' => $en_url,
            'x_default' => $default_url,
            'enabled' => $enabled,
            'object_id' => (int) $post_id,
            'object_type' => get_post_type($post_id),
            'object_title' => get_the_title($post_id),
        ];

        if ($existing_index !== null) {
            $rules[$existing_index] = $record;
        } else {
            $rules[] = $record;
        }

        update_option(self::OPTION, array_values($rules), false);
    }

    public function save_rules() {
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

        // Remove duplicate source URLs; first valid row wins.
        $unique = [];
        $seen = [];
        foreach ($rules as $rule) {
            $key = strtolower(untrailingslashit($rule['page']));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $rule;
        }

        update_option(self::OPTION, $unique, false);
        wp_safe_redirect(add_query_arg(['page' => 'hhm-hreflang-manager', 'updated' => '1'], admin_url('admin.php')));
        exit;
    }

    private function get_current_url() {
        if (is_preview() || is_admin() || wp_doing_ajax()) {
            return '';
        }

        $scheme = is_ssl() ? 'https://' : 'http://';
        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';

        if (!$host) {
            return '';
        }

        return $this->normalize_url($scheme . $host . $uri);
    }

    public function print_hreflang_tags() {
        if (is_admin() || is_feed() || is_robots() || is_preview()) {
            return;
        }

        $current = $this->get_current_url();
        if (!$current) {
            return;
        }

        foreach ($this->get_rules() as $rule) {
            if (empty($rule['enabled']) || empty($rule['page'])) {
                continue;
            }

            $matches = false;
            foreach (['page', 'id', 'en', 'x_default'] as $field) {
                if (!empty($rule[$field]) && $this->url_matches($current, $rule[$field])) {
                    $matches = true;
                    break;
                }
            }

            if (!$matches) {
                continue;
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
            break;
        }
    }

    public function render_admin() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $rules = $this->get_rules();
        ?>
        <div class="wrap hhm-wrap">
            <h1>Hreflang Mapping</h1>
            <p>Kelola hreflang untuk Artikel, Produk, Page, serta URL arsip/kategori.</p>

            <?php if (isset($_GET['updated'])) : ?>
                <div class="notice notice-success is-dismissible"><p>Mapping hreflang berhasil disimpan.</p></div>
            <?php endif; ?>

            <div class="notice notice-info inline">
                <p><strong>Konten yang didukung:</strong> Artikel (Post), Page, dan Produk (WooCommerce). URL kategori, taxonomy, dan arsip tetap dikelola dari tabel di bawah.</p>
            </div>
            <div class="notice notice-warning inline">
                <p><strong>Periksa data awal:</strong> mapping diimpor dari daftar URL yang Anda berikan. Pastikan pasangan URL bahasa merupakan halaman yang setara, terutama beberapa URL produk.</p>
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
                            <?php foreach ($rules as $rule) : $this->render_row($rule); endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <p class="submit"><button type="submit" class="button button-primary button-large">Simpan perubahan</button></p>
            </form>

            <hr>
            <h2>Cara mengelola konten</h2>
            <ol>
                <li>Buka <strong>Posts → All Posts</strong>, <strong>Pages</strong>, atau <strong>Products → All Products</strong>.</li>
                <li>Edit konten yang ingin dipasangkan dengan terjemahannya.</li>
                <li>Di panel <strong>Hreflang &amp; Href Mapping</strong>, isi URL Indonesia, URL Inggris, dan opsional x-default.</li>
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

            const esc = value => String(value || '').replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');

            const reindex = () => body.querySelectorAll('tr').forEach((tr, i) => {
                const checkbox = tr.querySelector('input[type="checkbox"]');
                if (checkbox) checkbox.name = 'enabled[' + i + ']';
            });

            const rowHTML = () => `<tr>
                <td>
                    <input type="url" name="page[]" value="" placeholder="https://example.com/page/" required>
                    <span class="hhm-object-label">URL manual / arsip / kategori</span>
                    <input type="hidden" name="object_id[]" value="0">
                    <input type="hidden" name="object_type[]" value="">
                    <input type="hidden" name="object_title[]" value="">
                </td>
                <td><input type="url" name="href_id[]" value="" placeholder="https://example.com/halaman/"></td>
                <td><input type="url" name="href_en[]" value="" placeholder="https://example.com/en/page/"></td>
                <td><input type="url" name="href_default[]" value="" placeholder="Opsional"></td>
                <td style="text-align:center"><input type="checkbox" value="1" checked></td>
                <td><button type="button" class="button-link-delete hhm-remove">Hapus</button></td>
            </tr>`;

            add.addEventListener('click', () => {
                body.insertAdjacentHTML('beforeend', rowHTML());
                reindex();
            });

            body.addEventListener('click', event => {
                if (event.target.classList.contains('hhm-remove')) {
                    event.preventDefault();
                    event.target.closest('tr').remove();
                    reindex();
                }
            });

            reindex();
        })();
        </script>
        <?php
    }

    private function render_row($rule) {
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
        ];
        $source_label = $object_id
            ? (($type_labels[$object_type] ?? 'Konten') . ($object_title ? ' — ' . $object_title : '') . ' (#' . $object_id . ')')
            : 'URL manual / arsip / kategori';
        ?>
        <tr>
            <td>
                <input type="url" name="page[]" value="<?php echo $page; ?>" placeholder="https://example.com/page/" required>
                <span class="hhm-object-label"><?php echo esc_html($source_label); ?></span>
                <input type="hidden" name="object_id[]" value="<?php echo esc_attr($object_id); ?>">
                <input type="hidden" name="object_type[]" value="<?php echo esc_attr($object_type); ?>">
                <input type="hidden" name="object_title[]" value="<?php echo esc_attr($rule['object_title'] ?? ''); ?>">
            </td>
            <td><input type="url" name="href_id[]" value="<?php echo $id; ?>" placeholder="https://example.com/halaman/"></td>
            <td><input type="url" name="href_en[]" value="<?php echo $en; ?>" placeholder="https://example.com/en/page/"></td>
            <td><input type="url" name="href_default[]" value="<?php echo $default; ?>" placeholder="Opsional"></td>
            <td style="text-align:center"><input type="checkbox" name="enabled[]" value="1" <?php checked($enabled); ?>></td>
            <td><button type="button" class="button-link-delete hhm-remove">Hapus</button></td>
        </tr>
        <?php
    }
}

register_activation_hook(__FILE__, ['HHM_Hreflang_Href_Manager', 'activate']);
new HHM_Hreflang_Href_Manager();
