<?php
/**
 * Plugin Name: Azure Blob Media Offload (Reliable Queue)
 * Description: 將 WordPress 媒體檔案可靠地上傳到 Azure Blob Storage，支援多尺寸圖片、可選 WebP、可選 CDN / 自訂網域、前台 URL 重寫與完整成功後刪除本機檔案。
 * Version: 1.0.0
 * Author: Hans
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Azure_Blob_Media_Offload_Reliable_Queue {
    const OPTION_KEY = 'abmo_queue_settings';
    const META_SYNCED = '_abmo_queue_synced';
    const META_ERROR = '_abmo_queue_error';
    const META_HAS_WEBP = '_abmo_queue_has_webp';
    const META_LAST_SYNC = '_abmo_queue_last_sync';
    const META_PENDING = '_abmo_queue_pending';
    const META_PENDING_REASON = '_abmo_queue_pending_reason';
    const META_UPLOADED = '_abmo_queue_uploaded';
    const CRON_HOOK = 'abmo_queue_retry_event';
    const BATCH_SIZE = 10;

    public function __construct() {
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_notices', [$this, 'admin_notices']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_block_editor_patch']);

        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'plugin_action_links']);
        add_filter('cron_schedules', [$this, 'add_cron_schedule']);

        add_filter('big_image_size_threshold', [$this, 'filter_big_image_threshold'], 20, 4);
        add_filter('jpeg_quality', [$this, 'filter_jpeg_quality'], 20, 1);
        add_filter('wp_editor_set_quality', [$this, 'filter_editor_quality'], 20, 2);
        add_filter('sanitize_file_name', [$this, 'sanitize_file_name'], 20, 1);

        add_filter('wp_generate_attachment_metadata', [$this, 'offload_attachment'], 20, 3);
        add_filter('wp_update_attachment_metadata', [$this, 'offload_attachment_update'], 20, 2);

        add_filter('wp_get_attachment_url', [$this, 'filter_attachment_url'], 20, 2);
        add_filter('wp_get_attachment_image_src', [$this, 'filter_attachment_image_src'], 20, 4);
        add_filter('wp_calculate_image_srcset', [$this, 'filter_srcset'], 20, 5);
        add_filter('wp_get_attachment_image_attributes', [$this, 'filter_image_attributes'], 20, 3);
        add_filter('wp_prepare_attachment_for_js', [$this, 'filter_prepare_attachment_for_js'], 20, 3);
        add_filter('content_save_pre', [$this, 'filter_content_save_pre'], 20);
        add_filter('the_content', [$this, 'filter_the_content_output'], 20);
        add_filter('render_block', [$this, 'filter_render_block_output'], 20, 2);

        add_action(self::CRON_HOOK, [$this, 'retry_pending_offloads']);

        register_activation_hook(__FILE__, [__CLASS__, 'activate']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'deactivate']);
    }

    public static function activate() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'abmo_every_five_minutes', self::CRON_HOOK);
        }
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public function add_cron_schedule($schedules) {
        if (empty($schedules['abmo_every_five_minutes'])) {
            $schedules['abmo_every_five_minutes'] = [
                'interval' => 300,
                'display' => 'Every 5 Minutes (ABMO)',
            ];
        }
        return $schedules;
    }

    public function admin_menu() {
        add_options_page(
            'Azure Blob Media Offload',
            'Azure Blob Media',
            'manage_options',
            'azure-blob-media-offload-queue',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings() {
        register_setting(self::OPTION_KEY, self::OPTION_KEY, [$this, 'sanitize_settings']);

        add_settings_section(
            'abmo_queue_main',
            'Azure Blob 設定',
            function () {
                echo '<p>這個版本會先確認所有需要的檔案都成功上傳到 Azure，再視設定刪除本機檔案。若上傳失敗，會由 WP-Cron 自動重試。</p>';
            },
            self::OPTION_KEY
        );

        $fields = [
            'enabled' => '啟用 Azure Blob 上傳',
            'account_name' => 'Storage Account 名稱',
            'account_key' => 'Storage Account 金鑰（base64）',
            'container' => 'Container 名稱',
            'blob_domain' => 'Azure Blob 網域（不含 container）',
            'use_custom_domain' => '啟用自訂網域 / CDN',
            'custom_domain' => '自訂網域 / CDN 基底網址',
            'path_prefix' => 'Container 內路徑前綴（可留空）',
            'max_dimension' => '圖片長邊上限（px）',
            'jpeg_quality' => 'JPEG / WebP 品質（1-100）',
            'normalize_filenames' => '自動正規化上傳檔名',
            'enable_webp' => '產生並優先輸出 WebP',
            'enable_picture_webp' => '前台使用 <picture> 輸出 WebP',
            'frontend_sizes' => '前台預設 sizes 屬性',
            'delete_local_after_success' => '全部成功後刪除本機檔案',
        ];

        foreach ($fields as $key => $label) {
            add_settings_field(
                $key,
                $label,
                [$this, 'render_field'],
                self::OPTION_KEY,
                'abmo_queue_main',
                ['key' => $key, 'label' => $label]
            );
        }
    }

    public function sanitize_settings($input) {
        $blob_domain = isset($input['blob_domain']) ? trim((string) $input['blob_domain']) : '';
        $blob_domain = rtrim($blob_domain, '/');
        if ($blob_domain && !preg_match('#^https?://#i', $blob_domain)) {
            $blob_domain = 'https://' . $blob_domain;
        }

        $custom_domain = isset($input['custom_domain']) ? trim((string) $input['custom_domain']) : '';
        $custom_domain = rtrim($custom_domain, '/');
        if ($custom_domain && !preg_match('#^https?://#i', $custom_domain)) {
            $custom_domain = 'https://' . $custom_domain;
        }

        $frontend_sizes = isset($input['frontend_sizes']) ? trim((string) $input['frontend_sizes']) : '(max-width: 1024px) 100vw, 1024px';

        return [
            'enabled' => !empty($input['enabled']) ? 1 : 0,
            'account_name' => isset($input['account_name']) ? sanitize_text_field($input['account_name']) : '',
            'account_key' => isset($input['account_key']) ? trim((string) $input['account_key']) : '',
            'container' => isset($input['container']) ? sanitize_title($input['container']) : '',
            'blob_domain' => $blob_domain ? esc_url_raw($blob_domain) : '',
            'use_custom_domain' => !empty($input['use_custom_domain']) ? 1 : 0,
            'custom_domain' => $custom_domain ? esc_url_raw($custom_domain) : '',
            'path_prefix' => isset($input['path_prefix']) ? trim(sanitize_text_field($input['path_prefix']), '/') : '',
            'max_dimension' => isset($input['max_dimension']) ? max(0, min(6000, (int) $input['max_dimension'])) : 1920,
            'jpeg_quality' => isset($input['jpeg_quality']) ? max(30, min(95, (int) $input['jpeg_quality'])) : 78,
            'normalize_filenames' => !empty($input['normalize_filenames']) ? 1 : 0,
            'enable_webp' => !empty($input['enable_webp']) ? 1 : 0,
            'enable_picture_webp' => !empty($input['enable_picture_webp']) ? 1 : 0,
            'frontend_sizes' => sanitize_text_field($frontend_sizes),
            'delete_local_after_success' => !empty($input['delete_local_after_success']) ? 1 : 0,
        ];
    }

    public function render_field($args) {
        $settings = $this->get_settings();
        $key = $args['key'];
        $value = isset($settings[$key]) ? $settings[$key] : '';

        if (in_array($key, ['enabled', 'normalize_filenames', 'enable_webp', 'enable_picture_webp', 'delete_local_after_success', 'use_custom_domain'], true)) {
            printf(
                '<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label>',
                esc_attr(self::OPTION_KEY),
                esc_attr($key),
                checked(!empty($value), true, false),
                esc_html($args['label'])
            );
            if ($key === 'delete_local_after_success') {
                echo '<p class="description">建議啟用。只有在所有必要檔案都成功上傳後，才會刪除本機檔案。</p>';
            } elseif ($key === 'blob_domain') {
                echo '<p class="description">例如：<code>https://youraccount.blob.core.windows.net</code>，不要包含 container 名稱。</p>';
            } elseif ($key === 'custom_domain') {
                echo '<p class="description">可填 CDN 或自訂網域，例如：<code>https://cdn.example.com/media</code>。啟用後前台網址會優先使用這個基底網址。</p>';
            } elseif ($key === 'enable_picture_webp') {
                echo '<p class="description">啟用後，前台圖片會以 <code>&lt;picture&gt;</code> 輸出 WebP，未支援的瀏覽器仍會回退到原圖格式。</p>';
            }
            return;
        }

        $type = ($key === 'account_key') ? 'password' : (in_array($key, ['max_dimension', 'jpeg_quality'], true) ? 'number' : 'text');
        printf(
            '<input type="%1$s" class="regular-text" name="%2$s[%3$s]" value="%4$s" autocomplete="off">',
            esc_attr($type),
            esc_attr(self::OPTION_KEY),
            esc_attr($key),
            esc_attr($value)
        );

        if ($key === 'blob_domain') {
            echo '<p class="description">例如：<code>https://youraccount.blob.core.windows.net</code>，不要包含 container 名稱。</p>';
        } elseif ($key === 'custom_domain') {
            echo '<p class="description">例如：<code>https://cdn.example.com/media</code>。若已包含路徑，系統不會再自動補上 container。</p>';
        } elseif ($key === 'path_prefix') {
            echo '<p class="description">可留空。若填寫，實際 Blob 路徑會變成：container / 路徑前綴 / 年 / 月 / 檔名。</p>';
        } elseif ($key === 'frontend_sizes') {
            echo '<p class="description">例如：<code>(max-width: 1024px) 100vw, 1024px</code></p>';
        }
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1>Azure Blob 媒體上傳（可靠佇列）</h1>
            <form method="post" action="options.php">
                <?php
                settings_fields(self::OPTION_KEY);
                do_settings_sections(self::OPTION_KEY);
                submit_button();
                ?>
            </form>
        </div>
        <?php
    }

    public function admin_notices() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = $this->get_settings();
        if (!empty($settings['enabled']) && (empty($settings['account_name']) || empty($settings['account_key']) || empty($settings['container']) || empty($settings['blob_domain']))) {
            echo '<div class="notice notice-warning"><p>Azure Blob 媒體上傳已啟用，但必要設定尚未填寫完整。</p></div>';
        }
    }

    public function plugin_action_links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=azure-blob-media-offload-queue')) . '">Settings</a>');
        return $links;
    }

    public function enqueue_block_editor_patch() {
        if (!$this->is_enabled()) {
            return;
        }

        $upload = wp_get_upload_dir();
        $uploads_base = !empty($upload['baseurl']) ? rtrim($upload['baseurl'], '/') . '/' : '';
        $blob_base = trailingslashit($this->get_remote_base_url());

        $script = <<<'JS'
(function (wp) {
    if (!wp || !wp.data || !wp.data.subscribe) return;
    var uploadsBase = window.ABMO_UPLOADS_BASE || '';
    var blobBase = window.ABMO_BLOB_BASE || '';
    if (!uploadsBase || !blobBase) return;

    function replaceBase(url) {
        if (!url || typeof url !== 'string') return url;
        return url.indexOf(uploadsBase) === 0 ? blobBase + url.slice(uploadsBase.length) : url;
    }

    function patchAttributes(attrs) {
        if (!attrs || typeof attrs !== 'object') return attrs;
        var next = Object.assign({}, attrs);
        ['url', 'src', 'href'].forEach(function (key) {
            if (typeof next[key] === 'string') next[key] = replaceBase(next[key]);
        });
        if (Array.isArray(next.images)) {
            next.images = next.images.map(function (img) {
                if (!img || typeof img !== 'object') return img;
                var out = Object.assign({}, img);
                if (typeof out.url === 'string') out.url = replaceBase(out.url);
                if (typeof out.fullUrl === 'string') out.fullUrl = replaceBase(out.fullUrl);
                return out;
            });
        }
        return next;
    }

    var isPatching = false;

    function patchEditorDom() {
        var iframe = document.querySelector('iframe[name="editor-canvas"], iframe.edit-post-visual-editor__post-title-wrapper, iframe');
        var doc = iframe && iframe.contentDocument ? iframe.contentDocument : document;
        if (!doc) return;

        doc.querySelectorAll('img').forEach(function (img) {
            if (img.src && img.src.indexOf(uploadsBase) === 0) {
                img.src = replaceBase(img.src);
            }
            if (img.getAttribute('srcset')) {
                img.setAttribute('srcset', img.getAttribute('srcset').split(uploadsBase).join(blobBase));
            }
            if (img.dataset && img.dataset.url && img.dataset.url.indexOf(uploadsBase) === 0) {
                img.dataset.url = replaceBase(img.dataset.url);
            }
        });

        doc.querySelectorAll('a').forEach(function (a) {
            if (a.href && a.href.indexOf(uploadsBase) === 0) {
                a.href = replaceBase(a.href);
            }
        });
    }

    wp.data.subscribe(function () {
        if (isPatching) return;
        var select = wp.data.select('core/block-editor');
        var dispatch = wp.data.dispatch('core/block-editor');
        if (!select || !dispatch || !select.getBlocks) {
            patchEditorDom();
            return;
        }

        var blocks = select.getBlocks();
        if (!Array.isArray(blocks) || !blocks.length) {
            patchEditorDom();
            return;
        }

        function walk(block) {
            if (!block || !block.clientId) return;
            if (block.name !== 'core/image' && block.name !== 'core/gallery' && block.name !== 'core/cover' && block.name !== 'core/media-text') {
                if (Array.isArray(block.innerBlocks)) block.innerBlocks.forEach(walk);
                return;
            }
            var patched = patchAttributes(block.attributes || {});
            if (JSON.stringify(patched) !== JSON.stringify(block.attributes || {})) {
                isPatching = true;
                dispatch.updateBlockAttributes(block.clientId, patched);
                isPatching = false;
            }
            if (Array.isArray(block.innerBlocks)) block.innerBlocks.forEach(walk);
        }
        blocks.forEach(walk);
        patchEditorDom();
    });
})(window.wp);
JS;

        wp_register_script('abmo-queue-block-editor-patch', false, ['wp-data', 'wp-block-editor'], '1.0.0', true);
        wp_enqueue_script('abmo-queue-block-editor-patch');
        wp_add_inline_script('abmo-queue-block-editor-patch', 'window.ABMO_UPLOADS_BASE = ' . wp_json_encode($uploads_base) . '; window.ABMO_BLOB_BASE = ' . wp_json_encode($blob_base) . ';', 'before');
        wp_add_inline_script('abmo-queue-block-editor-patch', $script);
    }

    private function get_settings() {
        return wp_parse_args(
            get_option(self::OPTION_KEY, []),
            [
                'enabled' => 0,
                'account_name' => '',
                'account_key' => '',
                'container' => '',
                'blob_domain' => '',
                'use_custom_domain' => 0,
                'custom_domain' => '',
                'path_prefix' => '',
                'max_dimension' => 1920,
                'jpeg_quality' => 78,
                'normalize_filenames' => 1,
                'enable_webp' => 1,
                'enable_picture_webp' => 0,
                'frontend_sizes' => '(max-width: 1024px) 100vw, 1024px',
                'delete_local_after_success' => 1,
            ]
        );
    }

    private function is_enabled() {
        $s = $this->get_settings();
        return !empty($s['enabled']) && !empty($s['account_name']) && !empty($s['account_key']) && !empty($s['container']) && !empty($s['blob_domain']);
    }

    private function should_bypass() {
        if (is_admin()) {
            return true;
        }
        if ((defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || (defined('REST_REQUEST') && REST_REQUEST)) {
            return true;
        }
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
            return true;
        }
        if (function_exists('wp_doing_cron') && wp_doing_cron()) {
            return true;
        }
        return false;
    }

    public function sanitize_file_name($filename) {
        $settings = $this->get_settings();
        if (empty($settings['normalize_filenames'])) {
            return $filename;
        }
        $filename = remove_accents($filename);
        $parts = pathinfo($filename);
        $name = isset($parts['filename']) ? strtolower($parts['filename']) : 'file';
        $name = preg_replace('/[^a-z0-9._-]+/', '-', $name);
        $name = preg_replace('/-+/', '-', $name);
        $name = trim($name, '-.');
        if ($name === '') {
            $name = 'file';
        }
        $extension = isset($parts['extension']) ? strtolower($parts['extension']) : '';
        return $extension ? $name . '.' . $extension : $name;
    }

    public function filter_big_image_threshold($threshold, $imagesize = null, $file = null, $attachment_id = null) {
        $max = (int) $this->get_settings()['max_dimension'];
        return $max > 0 ? $max : $threshold;
    }

    public function filter_jpeg_quality($quality) {
        return (int) $this->get_settings()['jpeg_quality'];
    }

    public function filter_editor_quality($quality, $mime_type = '') {
        if (in_array($mime_type, ['image/jpeg', 'image/webp'], true)) {
            return (int) $this->get_settings()['jpeg_quality'];
        }
        return $quality;
    }

    public function offload_attachment($metadata, $attachment_id, $context = 'create') {
        if (!$this->is_enabled()) {
            return $metadata;
        }
        return $this->process_attachment_offload($attachment_id, $metadata);
    }

    public function offload_attachment_update($metadata, $attachment_id) {
        if (!$this->is_enabled()) {
            return $metadata;
        }
        return $this->process_attachment_offload($attachment_id, $metadata);
    }

    public function retry_pending_offloads() {
        if (!$this->is_enabled()) {
            return;
        }

        $query = new WP_Query([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'posts_per_page' => self::BATCH_SIZE,
            'meta_query' => [
                [
                    'key' => self::META_PENDING,
                    'value' => 1,
                ],
            ],
            'fields' => 'ids',
            'orderby' => 'date',
            'order' => 'ASC',
        ]);

        if (empty($query->posts)) {
            return;
        }

        foreach ($query->posts as $attachment_id) {
            $metadata = wp_get_attachment_metadata($attachment_id);
            if (empty($metadata)) {
                continue;
            }
            $this->process_attachment_offload((int) $attachment_id, $metadata);
        }
    }

    private function process_attachment_offload($attachment_id, $metadata) {
        $mime = get_post_mime_type($attachment_id);
        if (strpos((string) $mime, 'image/') !== 0) {
            return $metadata;
        }

        $upload = wp_get_upload_dir();
        if (empty($upload['basedir'])) {
            $this->mark_pending($attachment_id, 'Upload base directory not found.');
            update_post_meta($attachment_id, self::META_ERROR, 'Upload base directory not found.');
            return $metadata;
        }

        $relative_main = !empty($metadata['file']) ? $metadata['file'] : get_post_meta($attachment_id, '_wp_attached_file', true);
        if (!$relative_main) {
            $this->mark_pending($attachment_id, 'Attachment relative path not found.');
            update_post_meta($attachment_id, self::META_ERROR, 'Attachment relative path not found.');
            return $metadata;
        }

        $files = $this->collect_attachment_files($attachment_id, $metadata, $relative_main, $mime, $upload['basedir']);
        $required = [];
        foreach ($files as $f) {
            $required[] = $f['relative'];
            if (!empty($this->get_settings()['enable_webp'])) {
                $required[] = preg_replace('/\.[^.]+$/', '.webp', $f['relative']);
            }
        }

        $uploaded = [];
        $has_webp = false;
        $all_uploaded = true;

        foreach ($files as $file) {
            $blob_name = $this->blob_name_for_relative_path($file['relative']);

            if ($this->azure_blob_exists($blob_name)) {
                $uploaded[] = $file['relative'];
            } else {
                if (empty($file['path']) || !file_exists($file['path']) || !is_readable($file['path'])) {
                    $all_uploaded = false;
                    update_post_meta($attachment_id, self::META_ERROR, 'Local file missing: ' . $file['relative']);
                    continue;
                }

                $result = $this->azure_put_blob($blob_name, $file['path'], $file['mime']);
                if (is_wp_error($result)) {
                    $all_uploaded = false;
                    update_post_meta($attachment_id, self::META_ERROR, $result->get_error_message());
                } elseif ($this->azure_blob_exists($blob_name)) {
                    $uploaded[] = $file['relative'];
                } else {
                    $all_uploaded = false;
                    update_post_meta($attachment_id, self::META_ERROR, 'Blob verification failed: ' . $file['relative']);
                }
            }

            if (!empty($this->get_settings()['enable_webp'])) {
                $webp_relative = preg_replace('/\.[^.]+$/', '.webp', $file['relative']);
                if ($this->azure_blob_exists($this->blob_name_for_relative_path($webp_relative))) {
                    $uploaded[] = $webp_relative;
                    $has_webp = true;
                } elseif (!empty($file['path']) && file_exists($file['path']) && is_readable($file['path'])) {
                    $webp_result = $this->create_and_upload_webp($file['path'], $file['relative']);
                    if ($webp_result === true) {
                        $uploaded[] = $webp_relative;
                        $has_webp = true;
                    } else {
                        $all_uploaded = false;
                    }
                } else {
                    $all_uploaded = false;
                }
            }
        }

        $required = array_values(array_unique(array_filter($required)));
        $uploaded = array_values(array_unique(array_filter($uploaded)));
        update_post_meta($attachment_id, self::META_UPLOADED, $uploaded);

        $missing = array_values(array_diff($required, $uploaded));
        if (!empty($missing)) {
            $all_uploaded = false;
            $this->mark_pending($attachment_id, 'Missing offloaded files: ' . implode(', ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? ' ...' : ''));
            update_post_meta($attachment_id, self::META_ERROR, 'Pending offload. Missing files remain.');
        }

        if ($all_uploaded) {
            update_post_meta($attachment_id, self::META_SYNCED, 1);
            update_post_meta($attachment_id, self::META_LAST_SYNC, current_time('mysql'));
            if ($has_webp) {
                update_post_meta($attachment_id, self::META_HAS_WEBP, 1);
            } else {
                delete_post_meta($attachment_id, self::META_HAS_WEBP);
            }
            delete_post_meta($attachment_id, self::META_ERROR);
            $this->clear_pending($attachment_id);

            if (!empty($this->get_settings()['delete_local_after_success'])) {
                $this->delete_local_attachment_files($attachment_id, $metadata, $relative_main, $upload['basedir']);
            }
        }

        return $metadata;
    }

    private function collect_attachment_files($attachment_id, $metadata, $relative_main, $mime, $basedir) {
        $files = [];
        $files[] = [
            'relative' => ltrim($relative_main, '/'),
            'path' => $this->resolve_local_attachment_path($attachment_id, $relative_main, $relative_main, $basedir),
            'mime' => $mime ?: 'application/octet-stream',
        ];

        if (!empty($metadata['original_image'])) {
            $relative_original = trailingslashit(dirname($relative_main)) . $metadata['original_image'];
            $files[] = [
                'relative' => ltrim($relative_original, '/'),
                'path' => $this->resolve_local_attachment_path($attachment_id, $relative_original, $relative_main, $basedir),
                'mime' => $mime ?: 'application/octet-stream',
            ];
        }

        if (!empty($metadata['sizes']) && is_array($metadata['sizes'])) {
            $base_dir = trailingslashit(dirname($relative_main));
            foreach ($metadata['sizes'] as $info) {
                if (empty($info['file'])) {
                    continue;
                }
                $relative = $base_dir . ltrim($info['file'], '/');
                $files[] = [
                    'relative' => ltrim($relative, '/'),
                    'path' => $this->resolve_local_attachment_path($attachment_id, $relative, $relative_main, $basedir),
                    'mime' => !empty($info['mime-type']) ? $info['mime-type'] : ($mime ?: 'application/octet-stream'),
                ];
            }
        }

        $deduped = [];
        foreach ($files as $file) {
            $deduped[$file['relative']] = $file;
        }
        return array_values($deduped);
    }

    private function resolve_local_attachment_path($attachment_id, $relative, $relative_main, $basedir) {
        $relative = ltrim(str_replace('\\', '/', (string) $relative), '/');
        $relative_main = ltrim(str_replace('\\', '/', (string) $relative_main), '/');
        $basedir = rtrim(str_replace('\\', '/', (string) $basedir), '/');

        $candidates = [];

        $main_attached = get_attached_file($attachment_id, true);
        if (!empty($main_attached)) {
            $main_attached = preg_replace('#/+#', '/', str_replace('\\', '/', $main_attached));
            if ($relative === $relative_main) {
                $candidates[] = $main_attached;
            } else {
                $candidates[] = dirname($main_attached) . '/' . basename($relative);
            }
        }

        $candidates[] = $basedir . '/' . $relative;

        if ($relative !== $relative_main) {
            $relative_dir = trim(dirname($relative_main), './');
            if ($relative_dir !== '' && $relative_dir !== '.') {
                $candidates[] = $basedir . '/' . $relative_dir . '/' . basename($relative);
            }
        }

        $seen = [];
        foreach ($candidates as $candidate) {
            if (empty($candidate)) {
                continue;
            }
            $candidate = preg_replace('#/+#', '/', str_replace('\\', '/', $candidate));
            if (isset($seen[$candidate])) {
                continue;
            }
            $seen[$candidate] = true;
            if (file_exists($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        $keys = array_keys($seen);
        return !empty($keys) ? $keys[0] : '';
    }

    private function delete_local_attachment_files($attachment_id, $metadata, $relative_main, $basedir) {
        $files = $this->collect_attachment_files($attachment_id, $metadata, $relative_main, get_post_mime_type($attachment_id), $basedir);
        foreach ($files as $file) {
            if (!empty($file['path']) && file_exists($file['path']) && is_writable($file['path'])) {
                @unlink($file['path']);
            }
        }
    }

    private function mark_pending($attachment_id, $reason) {
        update_post_meta($attachment_id, self::META_PENDING, 1);
        update_post_meta($attachment_id, self::META_PENDING_REASON, wp_strip_all_tags((string) $reason));
    }

    private function clear_pending($attachment_id) {
        delete_post_meta($attachment_id, self::META_PENDING);
        delete_post_meta($attachment_id, self::META_PENDING_REASON);
    }

    private function create_and_upload_webp($local_path, $relative_path) {
        if (!function_exists('wp_get_image_editor')) {
            return false;
        }
        $editor = wp_get_image_editor($local_path);
        if (is_wp_error($editor)) {
            return false;
        }
        if (method_exists($editor, 'set_quality')) {
            $editor->set_quality((int) $this->get_settings()['jpeg_quality']);
        }
        $temp = wp_tempnam('abmo-webp');
        if (!$temp) {
            return false;
        }
        $saved = $editor->save($temp . '.webp', 'image/webp');
        if (is_wp_error($saved) || empty($saved['path']) || !file_exists($saved['path'])) {
            @unlink($temp);
            @unlink($temp . '.webp');
            return false;
        }
        $webp_relative = preg_replace('/\.[^.]+$/', '.webp', $relative_path);
        $result = $this->azure_put_blob($this->blob_name_for_relative_path($webp_relative), $saved['path'], 'image/webp');
        @unlink($saved['path']);
        @unlink($temp);
        @unlink($temp . '.webp');
        return !is_wp_error($result);
    }

    public function filter_attachment_url($url, $attachment_id) {
        if ($this->should_bypass()) {
            return $url;
        }
        if (!$this->is_enabled() || !get_post_meta($attachment_id, self::META_SYNCED, true)) {
            return $url;
        }
        $meta = wp_get_attachment_metadata($attachment_id);
        $relative = !empty($meta['file']) ? $meta['file'] : get_post_meta($attachment_id, '_wp_attached_file', true);
        if (!$relative) {
            return $url;
        }
        return $this->remote_url_for_relative_path($relative);
    }

    public function filter_attachment_image_src($image, $attachment_id, $size, $icon) {
        if ($this->should_bypass()) {
            return $image;
        }
        if (!$this->is_enabled() || !get_post_meta($attachment_id, self::META_SYNCED, true)) {
            return $image;
        }
        if (!is_array($image) || empty($image[0])) {
            return $image;
        }
        $relative = $this->relative_path_for_image_size($attachment_id, $size);
        if ($relative) {
            $image[0] = $this->remote_url_for_relative_path($relative);
        }
        return $image;
    }

    public function filter_srcset($sources, $size_array, $image_src, $image_meta, $attachment_id) {
        if ($this->should_bypass()) {
            return $sources;
        }
        if (!$this->is_enabled() || !get_post_meta($attachment_id, self::META_SYNCED, true)) {
            return $sources;
        }
        $relative_main = !empty($image_meta['file']) ? $image_meta['file'] : get_post_meta($attachment_id, '_wp_attached_file', true);
        if (!$relative_main || !is_array($sources)) {
            return $sources;
        }

        $base_dir = trailingslashit(dirname($relative_main));
        $use_webp = !empty($this->get_settings()['enable_webp']) && get_post_meta($attachment_id, self::META_HAS_WEBP, true);
        foreach ($sources as $width => $source) {
            $existing = !empty($source['url']) ? $source['url'] : (!empty($source['value']) ? $source['value'] : '');
            if (!$existing) {
                continue;
            }
            $filename = wp_basename(parse_url($existing, PHP_URL_PATH));
            $relative = $base_dir . $filename;
            if ($use_webp) {
                $relative = preg_replace('/\.[^.]+$/', '.webp', $relative);
            }
            $sources[$width]['url'] = $this->remote_url_for_relative_path($relative);
            if (isset($sources[$width]['value'])) {
                unset($sources[$width]['value']);
            }
        }
        return $sources;
    }

    public function filter_image_attributes($attr, $attachment, $size) {
        if ($this->should_bypass()) {
            return $attr;
        }
        if (!$this->is_enabled() || empty($attachment->ID) || !get_post_meta($attachment->ID, self::META_SYNCED, true)) {
            return $attr;
        }
        $settings = $this->get_settings();
        if (empty($attr['sizes']) && !empty($settings['frontend_sizes'])) {
            $attr['sizes'] = $settings['frontend_sizes'];
        }
        $use_webp = !empty($settings['enable_webp']) && empty($settings['enable_picture_webp']) && get_post_meta($attachment->ID, self::META_HAS_WEBP, true);
        if ($use_webp && !empty($attr['src'])) {
            $attr['src'] = preg_replace('/\.[^.]+$/', '.webp', $attr['src']);
        }
        if ($use_webp && !empty($attr['srcset'])) {
            $attr['srcset'] = preg_replace('/\.(png|jpe?g)(\s+[0-9]+w)/i', '.webp$2', $attr['srcset']);
        }
        $attr['loading'] = !empty($attr['loading']) ? $attr['loading'] : 'lazy';
        $attr['decoding'] = !empty($attr['decoding']) ? $attr['decoding'] : 'async';
        return $attr;
    }

    public function filter_prepare_attachment_for_js($response, $attachment, $meta) {
        if (!$this->is_enabled() || empty($response['id']) || !get_post_meta($response['id'], self::META_SYNCED, true)) {
            return $response;
        }
        $attachment_id = (int) $response['id'];
        $main_relative = !empty($meta['file']) ? $meta['file'] : get_post_meta($attachment_id, '_wp_attached_file', true);
        $use_webp = !empty($this->get_settings()['enable_webp']) && get_post_meta($attachment_id, self::META_HAS_WEBP, true);

        if (!empty($response['url']) && $main_relative) {
            $response['url'] = $this->preferred_remote_url_for_size($attachment_id, 'large');
        }
        if (!empty($response['sizes']) && is_array($response['sizes']) && $main_relative) {
            $base_dir = trailingslashit(dirname($main_relative));
            foreach ($response['sizes'] as $size_name => $size_data) {
                if (!empty($meta['sizes'][$size_name]['file'])) {
                    $relative = $base_dir . $meta['sizes'][$size_name]['file'];
                    if ($use_webp) {
                        $relative = preg_replace('/\.[^.]+$/', '.webp', $relative);
                    }
                    $response['sizes'][$size_name]['url'] = $this->remote_url_for_relative_path($relative);
                }
            }
        }
        if ($main_relative) {
            $full_relative = $use_webp ? preg_replace('/\.[^.]+$/', '.webp', $main_relative) : $main_relative;
            $response['sizes']['full'] = [
                'url' => $this->remote_url_for_relative_path($full_relative),
                'width' => !empty($meta['width']) ? (int) $meta['width'] : 0,
                'height' => !empty($meta['height']) ? (int) $meta['height'] : 0,
                'orientation' => (!empty($meta['width']) && !empty($meta['height']) && $meta['height'] > $meta['width']) ? 'portrait' : 'landscape',
            ];
        }
        return $response;
    }

    public function filter_content_save_pre($content) {
        if (!$this->is_enabled() || !is_string($content) || $content === '') {
            return $content;
        }
        $upload = wp_get_upload_dir();
        if (empty($upload['baseurl'])) {
            return $content;
        }
        $content = str_replace(rtrim($upload['baseurl'], '/') . '/', trailingslashit($this->get_remote_base_url()), $content);
        $content = $this->replace_main_src_with_large_variant($content);
        if (!empty($this->get_settings()['enable_webp'])) {
            $content = preg_replace('/\.(png|jpe?g)(?=(\?[^"\']*)?["\'])/i', '.webp', $content);
        }
        return $content;
    }


    public function filter_the_content_output($content) {
        if (!$this->is_enabled() || $this->should_bypass() || !is_string($content) || $content === '') {
            return $content;
        }
        return $this->rewrite_frontend_image_markup($content);
    }

    public function filter_render_block_output($block_content, $block) {
        if (!$this->is_enabled() || $this->should_bypass() || !is_string($block_content) || $block_content === '') {
            return $block_content;
        }
        return $this->rewrite_frontend_image_markup($block_content);
    }

    private function rewrite_frontend_image_markup($content) {
        if (!is_string($content) || $content === '') {
            return $content;
        }

        $upload = wp_get_upload_dir();
        $uploads_base = !empty($upload['baseurl']) ? trailingslashit($upload['baseurl']) : '';
        $remote_base = trailingslashit($this->get_remote_base_url());
        if ($uploads_base && $remote_base) {
            $content = str_replace($uploads_base, $remote_base, $content);
        }

        $content = preg_replace_callback(
            '/<img\b[^>]*class=["\'][^"\']*wp-image-(\d+)[^"\']*["\'][^>]*>/i',
            function ($matches) {
                $attachment_id = (int) $matches[1];
                if ($attachment_id <= 0) {
                    return $matches[0];
                }

                $html = $matches[0];
                $preferred_src = $this->preferred_remote_url_for_size($attachment_id, 'large');
                if (!$preferred_src) {
                    $preferred_src = wp_get_attachment_image_url($attachment_id, 'large');
                }
                if ($preferred_src) {
                    $html = preg_replace('/\ssrc=("|\')[^"\']*(\1)/i', ' src="' . esc_url_raw($preferred_src) . '"', $html, 1);
                }

                $srcset = wp_get_attachment_image_srcset($attachment_id, 'full');
                if ($srcset) {
                    $html = preg_replace('/\ssrcset=("|\')[^"\']*(\1)/i', '', $html, 1);
                    $html = preg_replace('/<img\b/i', '<img srcset="' . esc_attr($srcset) . '"', $html, 1);
                }

                $sizes = (string) $this->get_settings()['frontend_sizes'];
                if ($sizes !== '') {
                    if (stripos($html, ' sizes=') !== false) {
                        $html = preg_replace('/\ssizes=("|\')[^"\']*(\1)/i', ' sizes="' . esc_attr($sizes) . '"', $html, 1);
                    } else {
                        $html = preg_replace('/<img\b/i', '<img sizes="' . esc_attr($sizes) . '"', $html, 1);
                    }
                }

                if ($this->should_use_picture_webp($attachment_id)) {
                    return $this->wrap_img_with_picture_webp($html, $attachment_id);
                }

                return $html;
            },
            $content
        );

        return $content;
    }

    private function should_use_picture_webp($attachment_id) {
        $settings = $this->get_settings();
        return !empty($settings['enable_webp']) && !empty($settings['enable_picture_webp']) && get_post_meta($attachment_id, self::META_HAS_WEBP, true);
    }

    private function wrap_img_with_picture_webp($img_html, $attachment_id) {
        if (!is_string($img_html) || trim($img_html) === '') {
            return $img_html;
        }

        $webp_src = $this->preferred_remote_url_for_size_webp($attachment_id, 'large');
        $webp_srcset = $this->build_webp_srcset_for_attachment($attachment_id);
        $sizes = (string) $this->get_settings()['frontend_sizes'];

        if (!$webp_src && !$webp_srcset) {
            return $img_html;
        }

        if ($webp_src) {
            if (preg_match('/\ssrc=("|\')[^"\']*(\1)/i', $img_html)) {
                $img_html = preg_replace('/\ssrc=("|\')[^"\']*(\1)/i', ' src="' . esc_url_raw($this->preferred_remote_url_for_size_original($attachment_id, 'large')) . '"', $img_html, 1);
            }
        }

        $source_attrs = ' type="image/webp"';
        if ($webp_srcset) {
            $source_attrs .= ' srcset="' . esc_attr($webp_srcset) . '"';
        } elseif ($webp_src) {
            $source_attrs .= ' srcset="' . esc_attr($webp_src) . '"';
        }
        if ($sizes !== '') {
            $source_attrs .= ' sizes="' . esc_attr($sizes) . '"';
        }

        return '<picture><source' . $source_attrs . '>' . $img_html . '</picture>';
    }

    private function preferred_remote_url_for_size_original($attachment_id, $size) {
        $relative = $this->relative_path_for_image_size($attachment_id, $size);
        return $relative ? $this->remote_url_for_relative_path($relative) : '';
    }

    private function preferred_remote_url_for_size_webp($attachment_id, $size) {
        $relative = $this->relative_path_for_image_size($attachment_id, $size);
        if (!$relative) {
            return '';
        }
        $relative = preg_replace('/\.[^.]+$/', '.webp', $relative);
        return $this->remote_url_for_relative_path($relative);
    }

    private function build_webp_srcset_for_attachment($attachment_id) {
        $meta = wp_get_attachment_metadata($attachment_id);
        $relative_main = !empty($meta['file']) ? $meta['file'] : get_post_meta($attachment_id, '_wp_attached_file', true);
        if (!$relative_main) {
            return '';
        }

        $entries = [];
        $base_dir = trailingslashit(dirname($relative_main));

        if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
            foreach ($meta['sizes'] as $info) {
                if (empty($info['file']) || empty($info['width'])) {
                    continue;
                }
                $relative = $base_dir . preg_replace('/\.[^.]+$/', '.webp', $info['file']);
                $entries[] = $this->remote_url_for_relative_path($relative) . ' ' . (int) $info['width'] . 'w';
            }
        }

        if (!empty($meta['width'])) {
            $entries[] = $this->remote_url_for_relative_path(preg_replace('/\.[^.]+$/', '.webp', $relative_main)) . ' ' . (int) $meta['width'] . 'w';
        }

        $entries = array_values(array_unique($entries));
        return implode(', ', $entries);
    }

    private function replace_main_src_with_large_variant($content) {
        if (!is_string($content) || $content === '') {
            return $content;
        }
        return preg_replace_callback(
            '/<img\b[^>]*class=["\'][^"\']*wp-image-(\d+)[^"\']*["\'][^>]*src=["\']([^"\']+)["\'][^>]*>/i',
            function ($matches) {
                $attachment_id = (int) $matches[1];
                $preferred = $this->preferred_remote_url_for_size($attachment_id, 'large');
                if (!$preferred) {
                    return $matches[0];
                }
                return preg_replace('/src=(["\'])[^"\']+\1/i', 'src="' . esc_url_raw($preferred) . '"', $matches[0], 1);
            },
            $content
        );
    }

    private function preferred_remote_url_for_size($attachment_id, $size) {
        $relative = $this->relative_path_for_image_size($attachment_id, $size);
        if (!$relative) {
            return '';
        }
        $settings = $this->get_settings();
        $use_webp = !empty($settings['enable_webp']) && empty($settings['enable_picture_webp']) && get_post_meta($attachment_id, self::META_HAS_WEBP, true);
        if ($use_webp) {
            $relative = preg_replace('/\.[^.]+$/', '.webp', $relative);
        }
        return $this->remote_url_for_relative_path($relative);
    }

    private function relative_path_for_image_size($attachment_id, $size) {
        $meta = wp_get_attachment_metadata($attachment_id);
        $relative_main = !empty($meta['file']) ? $meta['file'] : get_post_meta($attachment_id, '_wp_attached_file', true);
        if (!$relative_main || empty($meta)) {
            return $relative_main;
        }
        if (is_array($size)) {
            return $relative_main;
        }
        if (is_string($size) && $size !== 'full' && !empty($meta['sizes'][$size]['file'])) {
            return trailingslashit(dirname($relative_main)) . $meta['sizes'][$size]['file'];
        }
        if (is_string($size) && in_array($size, ['large', 'full'], true) && !empty($meta['sizes']) && is_array($meta['sizes'])) {
            foreach (['2048x2048', 'post-thumbnail', 'large', 'medium_large', '1024x1024'] as $preferred) {
                if (!empty($meta['sizes'][$preferred]['file'])) {
                    return trailingslashit(dirname($relative_main)) . $meta['sizes'][$preferred]['file'];
                }
            }
            $best = null;
            $best_width = 0;
            foreach ($meta['sizes'] as $info) {
                $width = !empty($info['width']) ? (int) $info['width'] : 0;
                if ($width > $best_width && !empty($info['file'])) {
                    $best_width = $width;
                    $best = $info['file'];
                }
            }
            if ($best) {
                return trailingslashit(dirname($relative_main)) . $best;
            }
        }
        return $relative_main;
    }

    private function blob_name_for_relative_path($relative) {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        $prefix = trim((string) $this->get_settings()['path_prefix'], '/');
        return $prefix ? $prefix . '/' . $relative : $relative;
    }

    private function remote_url_for_relative_path($relative) {
        return trailingslashit($this->get_remote_base_url()) . ltrim(str_replace('\\', '/', $relative), '/');
    }

    private function get_remote_base_url() {
        $s = $this->get_settings();
        $container = trim((string) $s['container'], '/');
        $prefix = trim((string) $s['path_prefix'], '/');

        if (!empty($s['use_custom_domain']) && !empty($s['custom_domain'])) {
            $base = rtrim((string) $s['custom_domain'], '/');
            return $prefix ? $base . '/' . $prefix : $base;
        }

        $blob_domain = rtrim((string) $s['blob_domain'], '/');
        $base = $blob_domain . '/' . $container;
        return $prefix ? $base . '/' . $prefix : $base;
    }

    private function canonicalized_resource($account, $container, $blob_name) {
        $segments = explode('/', ltrim($blob_name, '/'));
        $encoded = array_map('rawurlencode', $segments);
        return '/' . $account . '/' . $container . '/' . implode('/', $encoded);
    }

    private function blob_url($account, $container, $blob_name) {
        $segments = explode('/', ltrim($blob_name, '/'));
        $encoded = array_map('rawurlencode', $segments);
        return sprintf('https://%s.blob.core.windows.net/%s/%s', $account, rawurlencode($container), implode('/', $encoded));
    }

    private function azure_blob_exists($blob_name) {
        $settings = $this->get_settings();
        $account = $settings['account_name'];
        $container = $settings['container'];
        $x_ms_date = gmdate('D, d M Y H:i:s') . ' GMT';
        $x_ms_version = '2021-12-02';
        $url = $this->blob_url($account, $container, $blob_name);
        $canonical_headers = "x-ms-date:{$x_ms_date}
x-ms-version:{$x_ms_version}
";
        $canonical_resource = $this->canonicalized_resource($account, $container, $blob_name);
        $string_to_sign = implode("
", [
            'HEAD', '', '', '', '', '', '', '', '', '', '', '',
            $canonical_headers . $canonical_resource,
        ]);
        $decoded_key = base64_decode($settings['account_key'], true);
        if ($decoded_key === false) {
            return false;
        }
        $signature = base64_encode(hash_hmac('sha256', $string_to_sign, $decoded_key, true));
        $authorization = 'SharedKey ' . $account . ':' . $signature;
        $response = wp_remote_request($url, [
            'method' => 'HEAD',
            'headers' => [
                'Authorization' => $authorization,
                'x-ms-date' => $x_ms_date,
                'x-ms-version' => $x_ms_version,
            ],
            'timeout' => 20,
        ]);
        if (is_wp_error($response)) {
            return false;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        return $code >= 200 && $code < 300;
    }

    private function azure_put_blob($blob_name, $local_path, $content_type) {
        $settings = $this->get_settings();
        $account = $settings['account_name'];
        $container = $settings['container'];
        $content = file_get_contents($local_path);
        if ($content === false) {
            return new WP_Error('abmo_read_failed', 'Failed to read local file.');
        }
        $content_length = strlen($content);
        $x_ms_date = gmdate('D, d M Y H:i:s') . ' GMT';
        $x_ms_version = '2021-12-02';
        $url = $this->blob_url($account, $container, $blob_name);
        $canonical_headers = "x-ms-blob-type:BlockBlob\nx-ms-date:{$x_ms_date}\nx-ms-version:{$x_ms_version}\n";
        $canonical_resource = $this->canonicalized_resource($account, $container, $blob_name);
        $string_to_sign = implode("\n", [
            'PUT', '', '', (string) $content_length, '', $content_type, '', '', '', '', '', '',
            $canonical_headers . $canonical_resource,
        ]);
        $decoded_key = base64_decode($settings['account_key'], true);
        if ($decoded_key === false) {
            return new WP_Error('abmo_bad_key', 'Azure account key is not valid base64.');
        }
        $signature = base64_encode(hash_hmac('sha256', $string_to_sign, $decoded_key, true));
        $authorization = 'SharedKey ' . $account . ':' . $signature;
        $response = wp_remote_request($url, [
            'method' => 'PUT',
            'headers' => [
                'Authorization' => $authorization,
                'x-ms-date' => $x_ms_date,
                'x-ms-version' => $x_ms_version,
                'x-ms-blob-type' => 'BlockBlob',
                'Content-Type' => $content_type,
                'Content-Length' => (string) $content_length,
            ],
            'body' => $content,
            'timeout' => 60,
        ]);
        if (is_wp_error($response)) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return new WP_Error('abmo_upload_failed', 'Azure upload failed with status ' . $code . ': ' . wp_remote_retrieve_body($response));
        }
        return true;
    }
}

new Azure_Blob_Media_Offload_Reliable_Queue();
