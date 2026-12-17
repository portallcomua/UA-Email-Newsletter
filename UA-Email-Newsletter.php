<?php
/**
 * Plugin Name: UA Email Newsletter
 * Plugin URI: https://uaserver.pp.ua/
 * Update URI: https://github.com/portallcomua/UA-Email-Newsletter
 * Description: Email campaigns, reusable templates, recipient cleanup/import and batch sending for WordPress.
 * Version: 1.5.7
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * Text Domain: ua-email-newsletter
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class UAServer_UA_Email_Newsletter_143 {

    const NONCE   = 'ens_newsletter_nonce';
    const VERSION = '1.5.7';
    const OPT_TPL = 'ens_templates';
    const OPT_SETTINGS = 'ens_settings';

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'menu' ], 65 );
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'plugins_loaded', function() { load_plugin_textdomain('ua-email-newsletter', false, dirname(plugin_basename(__FILE__)) . '/languages'); } );
        add_action( 'wp_ajax_ens_extract', [ $this, 'ajax_extract' ] );
        add_action( 'wp_ajax_ens_save_report', [ $this, 'ajax_save_report' ] );
        add_action( 'wp_ajax_ens_get_reports', [ $this, 'ajax_get_reports' ] );
        add_action( 'wp_ajax_ens_send_batch', [ $this, 'ajax_send_batch' ] );
        add_action( 'wp_ajax_ens_save_template', [ $this, 'ajax_save_template' ] );
        add_action( 'wp_ajax_ens_delete_template', [ $this, 'ajax_delete_template' ] );
        add_action( 'wp_ajax_ens_get_template', [ $this, 'ajax_get_template' ] );
    }

    public function menu() {
        // Standalone plugin: never attaches itself to UA Project Manager.
        add_menu_page('UA Email Newsletter', 'UA Email Newsletter', 'manage_options', 'ens-newsletter', [ $this, 'render_page' ], 'dashicons-email-alt', 26);
    }

    /* ===================== НАЛАШТУВАННЯ ВІДПРАВНИКА ===================== */

    public function register_settings() {
        register_setting( 'ens_settings_group', self::OPT_SETTINGS, [ $this, 'sanitize_settings' ] );
    }

    public function sanitize_settings( $input ) {
        $input = is_array( $input ) ? $input : [];
        $email = isset( $input['from_email'] ) ? sanitize_email( $input['from_email'] ) : '';
        $name  = isset( $input['from_name'] ) ? sanitize_text_field( $input['from_name'] ) : '';
        return [
            'custom_from_enabled' => ! empty( $input['custom_from_enabled'] ) ? 1 : 0,
            'from_email'          => is_email( $email ) ? $email : '',
            'from_name'           => $name,
        ];
    }

    private function get_sender_headers() {
        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];
        $settings = get_option( self::OPT_SETTINGS, [] );
        if ( empty( $settings['custom_from_enabled'] ) ) {
            return $headers;
        }
        $email = sanitize_email( $settings['from_email'] ?? '' );
        if ( ! is_email( $email ) ) {
            return $headers;
        }
        $name = trim( str_replace( [ '<', '>', "\\r", "\\n" ], '', (string) ( $settings['from_name'] ?? '' ) ) );
        if ( $name !== '' ) {
            $headers[] = 'From: ' . $name . ' <' . $email . '>';
        } else {
            $headers[] = 'From: ' . $email;
        }
        return $headers;
    }

    /* ===================== ДОПОМІЖНЕ ===================== */

    private function extract_emails( $text ) {
        preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $m );
        $emails = array_map( 'strtolower', $m[0] );
        $emails = array_unique( array_filter( array_map( 'trim', $emails ) ) );
        return array_values( array_filter( $emails, 'is_email' ) );
    }

    private function can_manage() {
        return current_user_can('manage_options');
    }

    private function get_templates() {
        $templates = get_option(self::OPT_TPL, array());
        return is_array($templates) ? $templates : array();
    }

    private function save_templates( $list ) {
        update_option( self::OPT_TPL, $list, false );
    }

    /* ===================== AJAX: ВИТЯГ ===================== */

    public function ajax_extract() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! $this->can_manage() ) wp_send_json_error( [ 'message' => 'Немає доступу' ] );

        $raw = isset( $_POST['emails'] ) ? wp_unslash( $_POST['emails'] ) : '';
        preg_match_all( '/[A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,}/i', (string) $raw, $matches );
        $raw_count = count( $matches[0] ?? [] );
        $emails = $this->extract_emails( $raw );
        $duplicates = max( 0, $raw_count - count( $emails ) );

        wp_send_json_success( [
            'count'  => count( $emails ),
            'duplicates' => $duplicates,
            'emails' => $emails,
            'list'   => implode( "\n", $emails ),
        ] );
    }

    /* ===================== AJAX: ВІДПРАВКА БАТЧАМИ ===================== */

    public function ajax_send_batch() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( [ 'message' => 'Немає доступу' ] );

        $emails  = isset( $_POST['emails'] )  ? (array) json_decode( wp_unslash( $_POST['emails'] ), true ) : [];
        $subject = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
        $body    = isset( $_POST['body'] )    ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '';
        $offset  = isset( $_POST['offset'] )  ? (int) $_POST['offset'] : 0;
        $chunk   = isset( $_POST['chunk'] )   ? min( 25, max( 1, (int) $_POST['chunk'] ) ) : 5;

        $emails = array_values(array_unique(array_filter(array_map('strtolower', array_map('sanitize_email', $emails)), 'is_email')));
        if ( empty( $emails ) )    wp_send_json_error( [ 'message' => 'Порожній або некоректний список email' ] );
        if ( empty( $subject ) )   wp_send_json_error( [ 'message' => 'Немає теми' ] );
        if ( empty( $body ) )      wp_send_json_error( [ 'message' => 'Немає тексту' ] );

        $total = count( $emails );
        $slice = array_slice( $emails, $offset, $chunk );

        $items = [];
        $headers = $this->get_sender_headers();

        foreach ( $slice as $email ) {
            $ok = wp_mail( $email, $subject, $body, $headers );
            $items[] = [
                'email'   => $email,
                'ok'      => (bool) $ok,
                'message' => $ok ? 'OK' : 'wp_mail() повернув false',
            ];
        }

        $next = $offset + count( $slice );

        wp_send_json_success( [
            'items'   => $items,
            'offset'  => $next,
            'total'   => $total,
            'done'    => $next >= $total,
        ] );
    }

    /* ===================== ЗВІТИ РОЗСИЛОК ===================== */

    public function ajax_save_report() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! $this->can_manage() ) wp_send_json_error( [ 'message' => 'Немає доступу' ] );

        $emails = isset( $_POST['emails'] ) ? json_decode( wp_unslash( $_POST['emails'] ), true ) : [];
        $results = isset( $_POST['results'] ) ? json_decode( wp_unslash( $_POST['results'] ), true ) : [];
        $emails = is_array( $emails ) ? $emails : [];
        $results = is_array( $results ) ? $results : [];
        $clean_emails = $this->extract_emails( implode( "\\n", array_map( 'strval', $emails ) ) );
        $clean_results = [];
        foreach ( $results as $item ) {
            if ( ! is_array( $item ) ) continue;
            $email = sanitize_email( $item['email'] ?? '' );
            if ( ! is_email( $email ) ) continue;
            $clean_results[] = [
                'email' => strtolower( $email ),
                'ok' => ! empty( $item['ok'] ) ? 1 : 0,
                'message' => sanitize_text_field( $item['message'] ?? '' ),
            ];
        }
        $subject = sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) );
        $body = wp_kses_post( wp_unslash( $_POST['body'] ?? '' ) );
        $template = sanitize_text_field( wp_unslash( $_POST['template'] ?? '' ) );
        if ( ! $clean_emails || $subject === '' || trim( wp_strip_all_tags( $body ) ) === '' ) {
            wp_send_json_error( [ 'message' => 'Недостатньо даних для збереження звіту.' ] );
        }
        $reports = get_option( 'ens_reports', [] );
        if ( ! is_array( $reports ) ) $reports = [];
        array_unshift( $reports, [
            'id' => wp_generate_uuid4(),
            'name' => $template ?: 'Розсилка',
            'subject' => $subject,
            'body' => $body,
            'created' => current_time( 'mysql' ),
            'total' => count( $clean_emails ),
            'sent' => count( array_filter( $clean_results, static function( $item ) { return ! empty( $item['ok'] ); } ) ),
            'failed' => count( array_filter( $clean_results, static function( $item ) { return empty( $item['ok'] ); } ) ),
            'emails' => $clean_emails,
            'results' => $clean_results,
        ] );
        $reports = array_slice( $reports, 0, 100 );
        update_option( 'ens_reports', $reports, false );
        wp_send_json_success( [ 'reports' => $reports ] );
    }

    public function ajax_get_reports() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! $this->can_manage() ) wp_send_json_error( [ 'message' => 'Немає доступу' ] );
        $reports = get_option( 'ens_reports', [] );
        wp_send_json_success( [ 'reports' => is_array( $reports ) ? $reports : [] ] );
    }

    /* ===================== AJAX: ШАБЛОНИ ===================== */

    public function ajax_save_template() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( [ 'message' => 'Немає доступу' ] );

        $name    = isset( $_POST['name'] )    ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        $subject = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
        $body    = isset( $_POST['body'] )    ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '';

        if ( $name === '' ) wp_send_json_error( [ 'message' => 'Вкажіть назву шаблону' ] );

        $list = get_option(self::OPT_TPL, array());
        if (!is_array($list)) $list = array();
        // Якщо такий самий імені є — оновлюємо
        $found = false;
        foreach ( $list as &$t ) {
            if ( $t['name'] === $name ) {
                $t['subject'] = $subject;
                $t['body']    = $body;
                $t['updated'] = current_time( 'mysql' );
                $found = true;
                break;
            }
        }
        unset( $t );

        if ( ! $found ) {
            $list[] = [
                'name'    => $name,
                'subject' => $subject,
                'body'    => $body,
                'updated' => current_time( 'mysql' ),
            ];
        }

        $this->save_templates( $list );
        wp_send_json_success( [ 'templates' => $this->get_templates() ] );
    }

    public function ajax_delete_template() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( [ 'message' => 'Немає доступу' ] );

        $name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        $list = get_option(self::OPT_TPL, array());
        if (!is_array($list)) $list = array();
        foreach ($this->get_templates() as $template) {
            if (($template['name'] ?? '') === $name && ($template['source'] ?? '') === 'uapm') {
                wp_send_json_error(array('message' => 'Шаблон належить UA Project Manager. Видаліть або змініть його в розділі шаблонів Project Manager.'));
            }
        }
        $list = array_values(array_filter($list, function($template) use ($name) {
            return ($template['name'] ?? '') !== $name;
        }));
        $this->save_templates($list);
        wp_send_json_success(array('templates' => $this->get_templates()));
    }

    public function ajax_get_template() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( [ 'message' => 'Немає доступу' ] );

        $name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        foreach ( $this->get_templates() as $t ) {
            if ( $t['name'] === $name ) {
                wp_send_json_success( $t );
            }
        }
        wp_send_json_error( [ 'message' => 'Шаблон не знайдено' ] );
    }

    /* ===================== СТОРІНКА ===================== */

    public function render_page() {
        if ( ! $this->can_manage() ) wp_die( 'Немає доступу' );

        $templates = $this->get_templates();
        ?>
        <div class="wrap">
            <h1>📧 Розсилка Email <small style="font-size:13px;color:#666;">v<?php echo esc_html( self::VERSION ); ?></small></h1>

            <input type="hidden" id="ens-nonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>" />

            <div style="max-width:900px;">

                <!-- ============ ШАБЛОНИ ============ -->
                <div style="padding:12px;background:#f6f7f7;border:1px solid #c3c4c7;border-radius:4px;margin-bottom:16px;">
                    <h2 style="margin-top:0;">📁 Шаблони листів</h2>

                    <p>
                        <label><strong>Вибрати шаблон:</strong></label>
                        <select required id="ens-tpl-select" style="min-width:300px;">
                            <option value="">— оберіть шаблон —</option>
                            <?php foreach ( $templates as $t ) : ?>
                                <option value="<?php echo esc_attr( $t['name'] ); ?>">
                                    <?php echo esc_html( $t['name'] . ' (' . $t['updated'] . ')' ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span id="ens-tpl-msg" style="margin-left:10px;font-weight:600;"></span>
                    </p>

                    <p style="margin:6px 0 10px;color:#646970;">Вибір шаблону автоматично завантажує тему та текст листа.</p>
                    <p style="margin:0;">
                        <button type="button" id="ens-new-template" class="button button-primary">Створити шаблон</button>
                        <button type="button" id="ens-edit-template" class="button">Редагувати вибраний</button>
                        <button type="button" id="ens-delete-template" class="button">Видалити вибраний</button>
                    </p>
                    <div id="ens-template-editor" style="display:block;margin-top:14px;padding:14px;background:#fff;border:1px solid #c3c4c7;border-radius:4px;">
                        <h3 id="ens-template-editor-title" style="margin-top:0;">Новий шаблон</h3>
                        <p>
                            <label for="ens-template-name"><strong>Назва шаблону</strong></label><br>
                            <input type="text" id="ens-template-name" class="regular-text" style="width:100%;max-width:520px;" maxlength="120">
                        </p>
                        <p>
                            <label for="ens-subject"><strong>Тема листа</strong></label><br>
                            <input type="text" id="ens-subject" class="regular-text" style="width:100%;max-width:720px;">
                        </p>
                        <p><strong>Текст листа</strong></p>
                        <?php
                        wp_editor(
                            '',
                            'ens_body',
                            [
                                'textarea_name' => 'body',
                                'textarea_rows' => 15,
                                'media_buttons' => false,
                                'teeny'         => false,
                            ]
                        );
                        ?>
                        <p style="margin-bottom:0;">
                            <button type="button" id="ens-save-template" class="button button-primary">Зберегти шаблон</button>
                            <button type="button" id="ens-cancel-template" class="button">Скасувати</button>
                            <span id="ens-template-save-msg" style="margin-left:8px;font-weight:600;"></span>
                        </p>
                    </div>
                </div>

                <!-- ============ ОТРИМУВАЧІ ============ -->
                <h2>1. Отримувачі</h2>
                <p>
                    <label><strong>Список емейлів (по одному в рядку або через кому):</strong></label>
                    <textarea id="ens-emails" rows="10" style="width:100%;font-family:monospace;"
                        placeholder="user1@example.com&#10;user2@example.com"></textarea>
                </p>

                <p>
                    <label><strong>Файли (TXT / CSV / LOG / MD / HTML / XML / JSON) — можна вибрати декілька:</strong></label><br>
                    <input type="file" id="ens-file" accept=".txt,.csv,.log,.md,.html,.htm,.xml,.json" multiple />
                </p>

                <p>
                    <button type="button" id="ens-extract-btn" class="button button-primary">Видалити дублі</button> <span id="ens-duplicate-stats" style="margin-left:8px;font-weight:600;">Видалено 0 дублів</span> <span style="color:#646970;">Залишить лише унікальні email-адреси з поля та всіх завантажених файлів.</span>
                </p>

                <div id="ens-progress-wrap" style="display:none;margin:10px 0;max-width:600px;">
                    <div style="background:#e5e5e5;border-radius:4px;overflow:hidden;height:22px;">
                        <div id="ens-progress-bar" style="width:0%;height:100%;background:#2271b1;color:#fff;text-align:center;line-height:22px;font-size:12px;transition:width .15s;">0%</div>
                    </div>
                    <p id="ens-progress-text" style="margin:6px 0;color:#555;"></p>
                </div>

                <div id="ens-result-wrap" style="display:none;padding:12px;background:#f0f6fc;border:1px solid #2271b1;border-radius:4px;margin:10px 0;max-width:600px;">
                    <p style="margin:0 0 8px;">✅ Знайдено емейлів: <strong id="ens-result-count">0</strong></p>
                    <span style="color:#2271b1;font-weight:600;">Очищений список уже вставлено в поле отримувачів.</span>
                </div>

                <hr>

                <hr>

                <!-- ============ ВІДПРАВКА ============ -->
                <div style="padding:12px;background:#f6f7f7;border:1px solid #c3c4c7;border-radius:4px;margin:16px 0;">
                    <h2 style="margin-top:0;">Відправник листів</h2>
                    <?php $sender_settings = get_option( self::OPT_SETTINGS, [] ); ?>
                    <form method="post" action="options.php">
                        <?php settings_fields( 'ens_settings_group' ); ?>
                        <p><label><input type="checkbox" name="<?php echo esc_attr( self::OPT_SETTINGS ); ?>[custom_from_enabled]" value="1" <?php checked( ! empty( $sender_settings['custom_from_enabled'] ) ); ?>> Використовувати власного відправника</label></p>
                        <p class="description">За замовчуванням відправник визначається WordPress або SMTP. Увімкніть лише якщо SMTP-провайдер дозволяє цю адресу.</p>
                        <p><label for="ens-from-email"><strong>Email відправника</strong></label><br><input id="ens-from-email" type="email" class="regular-text" name="<?php echo esc_attr( self::OPT_SETTINGS ); ?>[from_email]" value="<?php echo esc_attr( $sender_settings['from_email'] ?? '' ); ?>" placeholder="name@example.com"></p>
                        <p><label for="ens-from-name"><strong>Ім’я відправника</strong></label><br><input id="ens-from-name" type="text" class="regular-text" name="<?php echo esc_attr( self::OPT_SETTINGS ); ?>[from_name]" value="<?php echo esc_attr( $sender_settings['from_name'] ?? '' ); ?>" placeholder="Назва сайту"></p>
                        <?php submit_button( 'Зберегти відправника', 'secondary', 'submit', false ); ?>
                    </form>
                </div>
                <h2>Розсилка</h2>
                <p>
                    <button type="button" id="ens-send-btn" class="button button-primary button-large">Розіслати</button>
                </p>

                <div id="ens-send-progress-wrap" style="display:none;margin:10px 0;max-width:600px;">
                    <div style="background:#e5e5e5;border-radius:4px;overflow:hidden;height:22px;">
                        <div id="ens-send-progress-bar" style="width:0%;height:100%;background:#46b450;color:#fff;text-align:center;line-height:22px;font-size:12px;transition:width .15s;">0%</div>
                    </div>
                    <p id="ens-send-progress-text" style="margin:6px 0;color:#555;"></p>
                </div>

                <div id="ens-report-wrap" style="display:none;margin-top:16px;">
                    <h2>📊 Звіт про розсилку</h2>
                    <p>
                        <strong>Всього:</strong> <span id="ens-r-total">0</span> |
                        <strong style="color:#46b450;">Прийнято поштовим сервером:</strong> <span id="ens-r-ok">0</span> |
                        <strong style="color:#dc3232;">Помилок:</strong> <span id="ens-r-fail">0</span>
                    </p>
                    <table class="widefat striped" id="ens-report-table">
                        <thead><tr><th style="width:35%;">Email</th><th style="width:20%;">Статус</th><th>Деталі</th></tr></thead>
                        <tbody></tbody>
                    </table>
                </div>

                <div id="ens-saved-reports" style="margin-top:28px;">
                    <h2>Історія розсилок</h2>
                    <table class="widefat striped" id="ens-saved-reports-table"><thead><tr><th>Назва</th><th>Дата</th><th>Отримувачі</th><th>Успішно</th><th>Помилки</th></tr></thead><tbody><tr><td colspan="5">Завантаження звітів…</td></tr></tbody></table>
                </div>

            </div>
        </div>

        <script>
        (function(){
            var nonce = document.getElementById('ens-nonce').value;
            var emailTa    = document.getElementById('ens-emails');
            var fileInp    = document.getElementById('ens-file');
            var subjectInp = document.getElementById('ens-subject');

            function getBody(){
                var ed = window.tinymce && tinymce.get('ens_body');
                if ( ed && !ed.isHidden() ) return ed.getContent();
                var ta = document.getElementById('ens_body');
                return ta ? ta.value : '';
            }
            function setBody(html){
                var ed = window.tinymce && tinymce.get('ens_body');
                if ( ed && !ed.isHidden() ) { ed.setContent(html); }
                var ta = document.getElementById('ens_body');
                if ( ta ) ta.value = html;
            }

            /* ---------- ВИТЯГ ЕМЕЙЛІВ ---------- */
            var extractBtn = document.getElementById('ens-extract-btn');
            var progWrap   = document.getElementById('ens-progress-wrap');
            var progBar    = document.getElementById('ens-progress-bar');
            var progText   = document.getElementById('ens-progress-text');
            var resWrap    = document.getElementById('ens-result-wrap');
            var resCount   = document.getElementById('ens-result-count');
            var extracted  = [];
            var duplicateStats = document.getElementById('ens-duplicate-stats');

            extractBtn.addEventListener('click', function(){
                resWrap.style.display = 'none';
                progWrap.style.display = 'block';
                progBar.style.width = '0%'; progBar.textContent = '0%';
                progText.textContent = 'Читання…';
                extractBtn.disabled = true;

                var text = emailTa.value;
                var files = fileInp.files ? Array.prototype.slice.call(fileInp.files) : [];

                var steps = [15,40,70,90];
                var si = 0, labels = ['Читання поля…','Аналіз тексту…','Пошук адрес…','Фільтрація…'];
                var timer = setInterval(function(){
                    if (si < steps.length) {
                        progBar.style.width = steps[si]+'%';
                        progBar.textContent = steps[si]+'%';
                        progText.textContent = labels[si];
                        si++;
                    }
                }, 100);

                function done(msg){
                    clearInterval(timer);
                    progBar.style.width='100%'; progBar.textContent='100%';
                    progText.textContent = msg;
                    extractBtn.disabled = false;
                }

                function send(txt){
                    var xhr = new XMLHttpRequest();
                    xhr.open('POST', ajaxurl, true);
                    xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
                    xhr.onload = function(){
                        var r; try { r = JSON.parse(xhr.responseText); } catch(e){ done('⚠️ Помилка відповіді'); return; }
                        if (!r.success) { done('⚠️ ' + ((r.data&&r.data.message)||'Помилка')); return; }
                        extracted = r.data.emails || [];
                        if (duplicateStats) duplicateStats.textContent = 'Видалено ' + (r.data.duplicates || 0) + ' дублів';
                        if (extracted.length) {
                            emailTa.value = extracted.join("\n");
                            if (fileInp) fileInp.value = '';
                        }
                        done(extracted.length ? 'Готово! Зайве видалено. Чистих адрес: ' + r.data.count : 'Email-адрес не знайдено. Перевірте текст або файл.');
                        resCount.textContent = r.data.count;
                        resWrap.style.display = 'block';
                    };
                    xhr.onerror = function(){ done('⚠️ Мережева помилка'); };
                    xhr.send('action=ens_extract&nonce='+encodeURIComponent(nonce)+'&emails='+encodeURIComponent(txt));
                }

                if (files.length) {
                    Promise.all(files.map(function(file) {
                        return new Promise(function(resolve, reject) {
                            var reader = new FileReader();
                            reader.onload = function(e) { resolve(String(e.target.result || '')); };
                            reader.onerror = function() { reject(new Error('Не вдалося прочитати файл: ' + file.name)); };
                            reader.readAsText(file);
                        });
                    })).then(function(contents) {
                        send(text + "\n" + contents.join("\n"));
                    }).catch(function(error) {
                        done('⚠️ ' + error.message);
                    });
                } else {
                    send(text);
                }
            });

            /* ---------- ШАБЛОНИ: СТВОРЕННЯ / РЕДАГУВАННЯ / ВИДАЛЕННЯ ---------- */
            var tplSelect = document.getElementById('ens-tpl-select');
            var tplMsg = document.getElementById('ens-tpl-msg') || {style:{},textContent:''};
            var tplEditor = document.getElementById('ens-template-editor');
            var tplName = document.getElementById('ens-template-name');
            var tplEditorTitle = document.getElementById('ens-template-editor-title');
            var tplSaveMsg = document.getElementById('ens-template-save-msg');
            var tplSaveBtn = document.getElementById('ens-save-template');
            var tplDeleteBtn = document.getElementById('ens-delete-template');
            var tplEditBtn = document.getElementById('ens-edit-template');
            var templateEditorLocked = true;

            function setTemplateEditorReadonly(readonly){
                templateEditorLocked = !!readonly;
                var ed = window.tinymce && tinymce.get('ens_body');
                if (ed && ed.mode && ed.mode.set) {
                    try { ed.mode.set(readonly ? 'readonly' : 'design'); } catch(e) {}
                }
                var body = document.getElementById('ens_body');
                if (body) body.readOnly = !!readonly;
                subjectInp.readOnly = !!readonly;
            }

            function showTemplateEditor(isNew){
                tplEditor.style.display = 'block';
                tplEditorTitle.textContent = isNew ? 'Створення нового шаблону' : 'Редагування шаблону';
                tplName.readOnly = !isNew;
                setTemplateEditorReadonly(false);
                tplSaveMsg.textContent = '';
            }

            function hideTemplateEditor(){
                tplEditor.style.display = 'block';
                tplName.readOnly = true;
                setTemplateEditorReadonly(true);
            }

            function refreshTplSelect(list, selectedName){
                tplSelect.innerHTML = '';
                var placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = '— оберіть шаблон —';
                tplSelect.appendChild(placeholder);
                list.forEach(function(t){
                    var name = String(t.name || '');
                    var option = document.createElement('option');
                    option.value = name;
                    option.textContent = name + (t.updated ? ' (' + t.updated + ')' : '');
                    tplSelect.appendChild(option);
                });
                tplSelect.value = selectedName || '';
            }

            function postTemplateAction(action, values, callback){
                var xhr = new XMLHttpRequest();
                xhr.open('POST', ajaxurl, true);
                xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
                xhr.onload = function(){
                    var response;
                    try { response = JSON.parse(xhr.responseText); }
                    catch(e){ callback({success:false,data:{message:'Некоректна відповідь сервера'}}); return; }
                    callback(response);
                };
                xhr.onerror = function(){ callback({success:false,data:{message:'Мережева помилка'}}); };
                var data = 'action=' + encodeURIComponent(action) + '&nonce=' + encodeURIComponent(nonce);
                Object.keys(values || {}).forEach(function(key){
                    data += '&' + encodeURIComponent(key) + '=' + encodeURIComponent(values[key]);
                });
                xhr.send(data);
            }

            function loadSelectedTemplate(callback){
                var name = tplSelect.value;
                if (!name) {
                    subjectInp.value = '';
                    setBody('');
                    if (callback) callback(null);
                    return;
                }
                postTemplateAction('ens_get_template', {name:name}, function(response){
                    if (!response.success) {
                        tplMsg.style.color = '#dc3232';
                        tplMsg.textContent = (response.data && response.data.message) || 'Не вдалося завантажити шаблон';
                        if (callback) callback(null);
                        return;
                    }
                    var template = response.data;
                    tplName.value = template.name || name;
                    subjectInp.value = template.subject || '';
                    setBody(template.body || '');
                    tplMsg.style.color = '#2271b1';
                    tplMsg.textContent = 'Вибрано шаблон: ' + (template.name || name);
                    if (callback) callback(template);
                });
            }

            tplSelect.addEventListener('change', function(){
                hideTemplateEditor();
                loadSelectedTemplate();
            });

            document.getElementById('ens-new-template').addEventListener('click', function(){
                tplSelect.value = '';
                tplName.value = '';
                subjectInp.value = '';
                setBody('');
                tplName.readOnly = false;
                showTemplateEditor(true);
                tplName.focus();
                tplMsg.textContent = 'Створіть шаблон і збережіть його.';
            });

            tplEditBtn.addEventListener('click', function(){
                if (!tplSelect.value) { alert('Спочатку виберіть шаблон для редагування.'); return; }
                loadSelectedTemplate(function(template){
                    if (!template) return;
                    tplName.value = template.name || '';
                    subjectInp.value = template.subject || '';
                    setBody(template.body || '');
                    showTemplateEditor(false);
                });
            });

            document.getElementById('ens-cancel-template').addEventListener('click', function(){
                hideTemplateEditor();
                loadSelectedTemplate();
            });

            tplSaveBtn.addEventListener('click', function(){
                var name = tplName.value.trim();
                var subject = subjectInp.value.trim();
                var body = getBody();
                if (!name) { alert('Вкажіть назву шаблону.'); tplName.focus(); return; }
                if (!subject) { alert('Вкажіть тему листа.'); subjectInp.focus(); return; }
                if (!body.trim()) { alert('Додайте текст листа.'); return; }

                tplSaveBtn.disabled = true;
                tplSaveMsg.style.color = '#555';
                tplSaveMsg.textContent = 'Збереження…';
                postTemplateAction('ens_save_template', {name:name,subject:subject,body:body}, function(response){
                    tplSaveBtn.disabled = false;
                    if (!response.success) {
                        tplSaveMsg.style.color = '#dc3232';
                        tplSaveMsg.textContent = (response.data && response.data.message) || 'Не вдалося зберегти шаблон';
                        return;
                    }
                    refreshTplSelect(response.data.templates || [], name);
                    hideTemplateEditor();
                    tplMsg.style.color = '#2271b1';
                    tplMsg.textContent = 'Шаблон «' + name + '» збережено.';
                });
            });

            tplDeleteBtn.addEventListener('click', function(){
                var name = tplSelect.value;
                if (!name) { alert('Спочатку виберіть шаблон для видалення.'); return; }
                if (!window.confirm('Видалити шаблон «' + name + '»?')) return;
                tplDeleteBtn.disabled = true;
                postTemplateAction('ens_delete_template', {name:name}, function(response){
                    tplDeleteBtn.disabled = false;
                    if (!response.success) {
                        tplMsg.style.color = '#dc3232';
                        tplMsg.textContent = (response.data && response.data.message) || 'Не вдалося видалити шаблон';
                        return;
                    }
                    refreshTplSelect(response.data.templates || [], '');
                    subjectInp.value = '';
                    setBody('');
                    hideTemplateEditor();
                    tplMsg.style.color = '#2271b1';
                    tplMsg.textContent = 'Шаблон видалено.';
                });
            });

            tplName.readOnly = true;
            setTemplateEditorReadonly(true);
            window.addEventListener('load', function(){
                setTemplateEditorReadonly(templateEditorLocked);
            });

            /* ---------- ВІДПРАВКА (AJAX + прогрес) ---------- */
            var sendBtn     = document.getElementById('ens-send-btn');
            var sendWrap    = document.getElementById('ens-send-progress-wrap');
            var sendBar     = document.getElementById('ens-send-progress-bar');
            var sendText    = document.getElementById('ens-send-progress-text');
            var reportWrap  = document.getElementById('ens-report-wrap');
            var rTotal      = document.getElementById('ens-r-total');
            var rOk         = document.getElementById('ens-r-ok');
            var rFail       = document.getElementById('ens-r-fail');
            var rBody       = document.querySelector('#ens-report-table tbody');
            var savedReportsBody = document.querySelector('#ens-saved-reports-table tbody');
            var sendResults = [];

            function postReport(action, values, callback){
                var xhr = new XMLHttpRequest();
                xhr.open('POST', ajaxurl, true);
                xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
                xhr.onload = function(){ var r; try { r=JSON.parse(xhr.responseText); } catch(e){ callback({success:false}); return; } callback(r); };
                xhr.onerror = function(){ callback({success:false}); };
                var payload='action='+encodeURIComponent(action)+'&nonce='+encodeURIComponent(nonce);
                Object.keys(values||{}).forEach(function(k){payload+='&'+encodeURIComponent(k)+'='+encodeURIComponent(values[k]);});
                xhr.send(payload);
            }
            function renderSavedReports(reports){
                if(!savedReportsBody)return;
                savedReportsBody.innerHTML='';
                if(!reports||!reports.length){savedReportsBody.innerHTML='<tr><td colspan="5">Збережених звітів поки немає.</td></tr>';return;}
                reports.forEach(function(report){
                    var tr=document.createElement('tr');
                    var title=document.createElement('button');title.type='button';title.className='button-link';title.textContent=report.name||'Розсилка';
                    var titleCell=document.createElement('td');titleCell.appendChild(title);
                    var date=document.createElement('td');date.textContent=report.created||'';
                    var total=document.createElement('td');total.textContent=report.total||0;
                    var sent=document.createElement('td');sent.textContent=report.sent||0;
                    var failed=document.createElement('td');failed.textContent=report.failed||0;
                    tr.appendChild(titleCell);tr.appendChild(date);tr.appendChild(total);tr.appendChild(sent);tr.appendChild(failed);
                    var details=document.createElement('tr');details.style.display='none';var cell=document.createElement('td');cell.colSpan=5;
                    var summary=document.createElement('p');summary.textContent='Тема: '+(report.subject||'')+' · Email: '+((report.emails||[]).length);
                    var list=document.createElement('textarea');list.readOnly=true;list.rows=6;list.style.width='100%';list.value=(report.results||[]).map(function(x){return x.email+' — '+(x.ok?'OK':'Помилка')+(x.message?' ('+x.message+')':'');}).join('\n');
                    var repeat=document.createElement('button');repeat.type='button';repeat.className='button button-primary';repeat.textContent='Повторити розсилку';
                    repeat.addEventListener('click',function(){emailTa.value=(report.emails||[]).join('\n');subjectInp.value=report.subject||'';setBody(report.body||'');tplSelect.value='';tplName.value=report.name||'Повторна розсилка';showTemplateEditor(false);setTemplateEditorReadonly(false);emailTa.scrollIntoView({behavior:'smooth',block:'center'});});
                    cell.appendChild(summary);cell.appendChild(list);cell.appendChild(document.createElement('br'));cell.appendChild(repeat);details.appendChild(cell);
                    title.addEventListener('click',function(){details.style.display=details.style.display==='none'?'':'none';});
                    savedReportsBody.appendChild(tr);savedReportsBody.appendChild(details);
                });
            }
            function saveCompletedReport(emails, subject, body, template){
                postReport('ens_save_report',{emails:JSON.stringify(emails),results:JSON.stringify(sendResults),subject:subject,body:body,template:template},function(r){
                    if(r.success)renderSavedReports(r.data.reports||[]);
                    else if(sendText)sendText.textContent += ' Звіт не збережено.';
                });
            }
            postReport('ens_get_reports',{},function(r){if(r.success)renderSavedReports(r.data.reports||[]);});
            sendBtn.addEventListener('click', function(){
                var raw = emailTa.value;
                var emails = raw.match(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/ig) || [];
                // дедублікація
                var seen = {}, list = [];
                emails.forEach(function(e){ e = e.toLowerCase(); if (!seen[e]) { seen[e]=1; list.push(e); } });

                var subject = subjectInp.value.trim();
                var body    = getBody();

                if (!list.length)  { alert('Немає отримувачів'); return; }
                if (!subject)      { alert('Вкажіть тему'); return; }
                if (!body.trim())  { alert('У вибраному шаблоні немає тексту листа'); return; }


                sendBtn.disabled = true;
                sendWrap.style.display = 'block';
                reportWrap.style.display = 'none';
                rBody.innerHTML = '';
                rTotal.textContent = list.length;
                rOk.textContent = '0';
                rFail.textContent = '0';
                sendBar.style.width = '0%'; sendBar.textContent = '0%';
                sendText.textContent = 'Початок…';

                var offset = 0, chunk = 25;
                var sent = 0, failed = 0;
                sendResults = [];

                function nextBatch(){
                    var xhr = new XMLHttpRequest();
                    xhr.open('POST', ajaxurl, true);
                    xhr.setRequestHeader('Content-Type','application/x-www-form-urlencoded');
                    xhr.onload = function(){
                        var r; try { r = JSON.parse(xhr.responseText); } catch(e){
                            sendText.textContent = '⚠️ Помилка відповіді на offset ' + offset;
                            sendBtn.disabled = false;
                            return;
                        }
                        if (!r.success) {
                            sendText.textContent = '⚠️ ' + ((r.data&&r.data.message)||'Помилка');
                            sendBtn.disabled = false;
                            return;
                        }
                        var d = r.data;
                        d.items.forEach(function(it){
                            if (it.ok) sent++; else failed++;
                            sendResults.push({email:it.email,ok:!!it.ok,message:it.message||''});
                            var tr = document.createElement('tr');
                            var st = it.ok ? '<span style="color:#46b450;">✅ Доставлено</span>'
                                           : '<span style="color:#dc3232;">❌ Помилка</span>';
                            tr.innerHTML = '<td>'+it.email.replace(/</g,'&lt;')+'</td><td>'+st+'</td><td>'+it.message+'</td>';
                            rBody.appendChild(tr);
                        });
                        rOk.textContent = sent;
                        rFail.textContent = failed;

                        offset = d.offset;
                        var pct = Math.round((offset / d.total) * 100);
                        sendBar.style.width = pct + '%';
                        sendBar.textContent = pct + '%';
                        sendText.textContent = 'Надіслано ' + offset + ' з ' + d.total + ' (OK: '+sent+', помилок: '+failed+')';

                        if (d.done) {
                            sendText.textContent = '✅ Готово! Доставлено: '+sent+', помилок: '+failed;
                            sendBtn.disabled = false;
                            reportWrap.style.display = 'block';
                            reportWrap.scrollIntoView({behavior:'smooth', block:'start'});
                            saveCompletedReport(list, subject, body, tplName.value || 'Розсилка');
                        } else {
                            setTimeout(nextBatch, 200);
                        }
                    };
                    xhr.onerror = function(){
                        sendText.textContent = '⚠️ Мережева помилка';
                        sendBtn.disabled = false;
                    };
                    var payload = 'action=ens_send_batch&nonce='+encodeURIComponent(nonce)+
                                  '&emails='+encodeURIComponent(JSON.stringify(list))+
                                  '&subject='+encodeURIComponent(subject)+
                                  '&body='+encodeURIComponent(body)+
                                  '&offset='+offset+
                                  '&chunk='+chunk;
                    xhr.send(payload);
                }

                nextBatch();
            });
        })();
        </script>
        <?php
    }
}


// GitHub Releases updater. Mirrors the proven UA Project Manager updater flow.
final class UAServer_UA_Email_Newsletter_Updater_143 {
    const REPO = 'portallcomua/UA-Email-Newsletter';
    const CACHE_KEY = 'ua_email_newsletter_release_154';
    const CACHE_TTL = 900;

    private static $cache = null;

    public static function init() {
        // Native Update URI support (WordPress 5.8+).
        add_filter('update_plugins_github.com', array(__CLASS__, 'github_update'), 10, 4);

        // Compatibility with older WordPress update flows and already-cached transients.
        add_filter('pre_set_site_transient_update_plugins', array(__CLASS__, 'inject_update'));
        add_filter('site_transient_update_plugins', array(__CLASS__, 'inject_update'), 20);

        add_filter('plugins_api', array(__CLASS__, 'plugin_info'), 20, 3);
        add_filter('upgrader_source_selection', array(__CLASS__, 'fix_dir'), 10, 4);
        add_action('upgrader_process_complete', array(__CLASS__, 'clear_cache'), 10, 2);
        add_action('load-plugins.php', array(__CLASS__, 'refresh_plugins_screen_update'), 1);
    }

    public static function refresh_plugins_screen_update() {
        if (!current_user_can('update_plugins')) return;
        if (!function_exists('wp_update_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }

        $transient = get_site_transient('update_plugins');
        $last_checked = is_object($transient) && !empty($transient->last_checked)
            ? (int) $transient->last_checked : 0;
        if ($last_checked && (time() - $last_checked) < 300) return;

        if (!is_object($transient)) $transient = new stdClass();
        $transient->last_checked = 0;
        set_site_transient('update_plugins', $transient);

        self::$cache = null;
        delete_transient(self::CACHE_KEY);
        delete_transient('ua_email_newsletter_latest_release');
        wp_update_plugins();
    }

    private static function local_plugin_file() {
        return plugin_basename(__FILE__);
    }

    private static function local_version($plugin_file = '') {
        $plugin_file = $plugin_file ?: self::local_plugin_file();
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        if (!empty($plugins[$plugin_file]['Version'])) {
            return (string) $plugins[$plugin_file]['Version'];
        }
        return '1.5.4';
    }

    private static function release($force = false) {
        if (!$force && is_array(self::$cache)) return self::$cache;

        if (!$force) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached) && !empty($cached['tag_name'])) {
                self::$cache = $cached;
                return $cached;
            }
        }

        $url = 'https://api.github.com/repos/' . self::REPO . '/releases/latest';
        $args = array(
            'timeout' => 20,
            'redirection' => 3,
            'headers' => array(
                'Accept' => 'application/vnd.github+json',
                'User-Agent' => 'UA-Email-Newsletter-WordPress-Updater/1.5.4',
                'X-GitHub-Api-Version' => '2022-11-28',
            ),
        );
        $response = wp_remote_get($url, $args);
        $data = array();

        if (!is_wp_error($response) && 200 === (int) wp_remote_retrieve_response_code($response)) {
            $decoded = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }

        // GitHub API can be rate-limited on shared hosting. Fall back to the
        // public latest-release page instead of silently hiding the WP update.
        if (empty($data['tag_name'])) {
            $page = wp_remote_get('https://github.com/' . self::REPO . '/releases/latest', array(
                'timeout' => 20,
                'redirection' => 5,
                'headers' => array(
                    'Accept' => 'text/html',
                    'User-Agent' => 'UA-Email-Newsletter-WordPress-Updater/1.5.4',
                ),
            ));
            if (!is_wp_error($page) && 200 === (int) wp_remote_retrieve_response_code($page)) {
                $html = (string) wp_remote_retrieve_body($page);
                $repo_q = preg_quote(self::REPO, '~');
                if (preg_match('~/' . $repo_q . '/releases/tag/([^"?#/<>]+)~i', $html, $match)) {
                    $tag = rawurldecode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'));
                    $version = ltrim($tag, 'vV');
                    if (preg_match('/^\\d+(?:\\.\\d+){1,3}(?:[-+][a-zA-Z0-9.-]+)?$/', $version)) {
                        $encoded_tag = rawurlencode($tag);
                        $data = array(
                            'tag_name' => $tag,
                            'html_url' => 'https://github.com/' . self::REPO . '/releases/tag/' . $encoded_tag,
                            'zipball_url' => 'https://github.com/' . self::REPO . '/archive/refs/tags/' . $encoded_tag . '.zip',
                            'assets' => array(array(
                                'name' => 'ua-email-newsletter.zip',
                                'browser_download_url' => 'https://github.com/' . self::REPO . '/releases/download/' . $encoded_tag . '/ua-email-newsletter.zip',
                            )),
                        );
                    }
                }
            }
        }

        if (empty($data['tag_name']) || !empty($data['draft']) || !empty($data['prerelease'])) {
            return array();
        }

        self::$cache = $data;
        set_transient(self::CACHE_KEY, $data, self::CACHE_TTL);
        return $data;
    }

    private static function release_version($release) {
        $version = isset($release['tag_name']) ? ltrim(sanitize_text_field($release['tag_name']), 'vV') : '';
        return preg_match('/^\\d+(?:\\.\\d+){1,3}(?:[-+][a-zA-Z0-9.-]+)?$/', $version) ? $version : '';
    }

    private static function zip_url($release) {
        if (!empty($release['assets']) && is_array($release['assets'])) {
            foreach (array('ua-email-newsletter.zip') as $wanted) {
                foreach ($release['assets'] as $asset) {
                    if (!empty($asset['name']) && strtolower($asset['name']) === $wanted && !empty($asset['browser_download_url'])) {
                        return esc_url_raw($asset['browser_download_url']);
                    }
                }
            }
        }
        return !empty($release['zipball_url']) ? esc_url_raw($release['zipball_url']) : '';
    }

    private static function build_update($plugin_file, $release) {
        $version = self::release_version($release);
        $package = self::zip_url($release);
        if (!$version || !$package) return false;

        return (object) array(
            'id' => 'https://github.com/' . self::REPO,
            'slug' => 'ua-email-newsletter',
            'plugin' => $plugin_file,
            'version' => $version,
            'new_version' => $version,
            'url' => !empty($release['html_url']) ? esc_url_raw($release['html_url']) : 'https://github.com/' . self::REPO . '/releases/latest',
            'package' => $package,
            'tested' => '6.9',
            'requires' => '6.0',
            'requires_php' => '7.4',
            'icons' => array(),
            'banners' => array(),
        );
    }

    public static function github_update($update, $plugin_data, $plugin_file, $locales = array()) {
        $uri = '';
        if (isset($plugin_data['UpdateURI'])) $uri = (string) $plugin_data['UpdateURI'];
        elseif (isset($plugin_data['Update URI'])) $uri = (string) $plugin_data['Update URI'];

        $host = strtolower((string) wp_parse_url($uri, PHP_URL_HOST));
        $path = trim((string) wp_parse_url($uri, PHP_URL_PATH), '/');
        if ($host !== 'github.com' || strcasecmp($path, self::REPO) !== 0) return $update;

        $release = self::release();
        $remote = self::release_version($release);
        $local = !empty($plugin_data['Version']) ? (string) $plugin_data['Version'] : '0.0.0';
        if (!$remote || !version_compare($remote, $local, '>')) return $update;

        return self::build_update($plugin_file, $release) ?: $update;
    }

    public static function inject_update($transient) {
        if (!is_object($transient) || empty($transient->checked) || !is_array($transient->checked)) return $transient;

        $plugin = self::local_plugin_file();
        if (!isset($transient->checked[$plugin])) return $transient;

        $release = self::release();
        $remote = self::release_version($release);
        $local = (string) $transient->checked[$plugin];
        if (!$remote || !version_compare($remote, $local, '>')) return $transient;

        $update = self::build_update($plugin, $release);
        if ($update) {
            if (!isset($transient->response) || !is_array($transient->response)) $transient->response = array();
            $transient->response[$plugin] = $update;
        }
        return $transient;
    }

    public static function plugin_info($result, $action, $args) {
        if ('plugin_information' !== $action || empty($args->slug) || 'ua-email-newsletter' !== sanitize_key($args->slug)) return $result;

        $release = self::release();
        $version = self::release_version($release);
        $package = self::zip_url($release);
        if (!$version || !$package) return $result;

        return (object) array(
            'name' => 'UA Email Newsletter',
            'slug' => 'ua-email-newsletter',
            'version' => $version,
            'author' => '<a href="https://uaserver.pp.ua/">UAServer</a>',
            'homepage' => !empty($release['html_url']) ? esc_url_raw($release['html_url']) : 'https://github.com/' . self::REPO,
            'download_link' => $package,
            'requires' => '6.0',
            'requires_php' => '7.4',
            'sections' => array(
                'description' => 'Email campaigns, templates, recipient cleanup/import and batch sending for WordPress.',
                'changelog' => !empty($release['body']) ? wp_kses_post($release['body']) : '',
            ),
        );
    }

    public static function fix_dir($source, $remote_source, $upgrader, $hook_extra) {
        $plugin_file = !empty($hook_extra['plugin']) ? (string) $hook_extra['plugin'] : '';
        if ($plugin_file !== self::local_plugin_file() && !file_exists(trailingslashit($source) . 'UA-Email-Newsletter.php')) {
            return $source;
        }

        $plugin_dir = dirname($plugin_file);
        if ($plugin_dir === '.' || $plugin_dir === '') $plugin_dir = 'ua-email-newsletter';
        $target = trailingslashit($remote_source) . trailingslashit(sanitize_file_name($plugin_dir));
        if (untrailingslashit($source) === untrailingslashit($target)) return $source;

        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->move($source, $target, true)) return $target;
        return $source;
    }

    public static function clear_cache($upgrader, $options) {
        if (!empty($options['action']) && $options['action'] === 'update' &&
            (!isset($options['type']) || $options['type'] === 'plugin')) {
            self::$cache = null;
            delete_transient(self::CACHE_KEY);
            delete_transient('ua_email_newsletter_latest_release');
            delete_site_transient('update_plugins');
        }
    }
}
add_action('plugins_loaded', array('UAServer_UA_Email_Newsletter_Updater_143', 'init'), 30);

new UAServer_UA_Email_Newsletter_143();
