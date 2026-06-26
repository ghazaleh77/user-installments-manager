<?php
/*
Plugin Name: مدیریت اقساط کاربران + زرین‌پال
Plugin URI: https://github.com/blindmagnet/user-installments-manager
Description: افزونه مدیریت اقساط با درگاه زرین‌پال
Version: 1.1.0
Author: Ghazale
Author URI: https://github.com/blindmagnet
Text Domain: user-installments
*/

if (!defined('ABSPATH')) exit;

define('UIM_VERSION', '1.1.0');
define('UIM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('UIM_PLUGIN_URL', plugin_dir_url(__FILE__));
define('UIM_DB_VERSION', '1.1.0');

// 🔹 بارگذاری اطلاعات درگاه از تنظیمات وردپرس (نه هاردکد)
// این مقادیر را از پنل مدیریت → اقساط → تنظیمات وارد کنید
add_action('init', function() {
    $uim_settings = get_option('uim_gateway_settings', []);
    define('ZARINPAL_MERCHANT', !empty($uim_settings['zarinpal_merchant']) ? $uim_settings['zarinpal_merchant'] : '');
    define('ZARINPAL_SANDBOX',  !empty($uim_settings['zarinpal_sandbox']));
    define('KAVENEGAR_API_KEY', !empty($uim_settings['kavenegar_api_key'])  ? $uim_settings['kavenegar_api_key']  : '');
    define('KAVENEGAR_SENDER',  !empty($uim_settings['kavenegar_sender'])   ? $uim_settings['kavenegar_sender']   : '');
}, 1);

class User_Installments_Manager {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        add_action('plugins_loaded', array($this, 'init'));
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));
        add_action('admin_init', array($this, 'check_database_version'));
        
        // 🔔 تنظیم Cron برای یادآوری روزانه
        add_action('uim_daily_reminder', array($this, 'send_daily_reminders'));
        
        if (!wp_next_scheduled('uim_daily_reminder')) {
            wp_schedule_event(strtotime('08:00:00'), 'daily', 'uim_daily_reminder');
        }
    }
    
    // ========================================
    // 🗑️ غیرفعال‌سازی افزونه
    // ========================================
    public function deactivate() {
        // حذف Cron Job
        $timestamp = wp_next_scheduled('uim_daily_reminder');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'uim_daily_reminder');
        }
        wp_clear_scheduled_hook('uim_daily_reminder');
        
        error_log('UIM: Cron job removed on deactivation');
    }

    // ========================================
    // 📅 تبدیل تاریخ میلادی به شمسی
    // ========================================
    private function gregorian_to_jalali($g_date) {
        if (empty($g_date)) return '';
        
        $timestamp = strtotime($g_date);
        if (!$timestamp) return $g_date;
        
        if (function_exists('parsidate')) {
            return parsidate('Y/m/d', $timestamp, 'eng');
        }
        
        if (function_exists('jdate')) {
            return jdate('Y/m/d', $timestamp);
        }
        
        return $this->gregorian_to_jalali_manual($g_date);
    }

    private function gregorian_to_jalali_manual($g_date) {
        list($g_y, $g_m, $g_d) = explode('-', $g_date);
        
        $g_days_in_month = array(31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31);
        $j_days_in_month = array(31, 31, 31, 31, 31, 31, 30, 30, 30, 30, 30, 29);
        
        $gy = (int)$g_y - 1600;
        $gm = (int)$g_m - 1;
        $gd = (int)$g_d - 1;
        
        $g_day_no = 365 * $gy + floor(($gy + 3) / 4) - floor(($gy + 99) / 100) + floor(($gy + 399) / 400);
        
        for ($i = 0; $i < $gm; ++$i) {
            $g_day_no += $g_days_in_month[$i];
        }
        
        if ($gm > 1 && (($gy % 4 == 0 && $gy % 100 != 0) || ($gy % 400 == 0))) {
            $g_day_no++;
        }
        
        $g_day_no += $gd;
        $j_day_no = $g_day_no - 79;
        $j_np = floor($j_day_no / 12053);
        $j_day_no %= 12053;
        $jy = 979 + 33 * $j_np + 4 * floor($j_day_no / 1461);
        $j_day_no %= 1461;
        
        if ($j_day_no >= 366) {
            $jy += floor(($j_day_no - 1) / 365);
            $j_day_no = ($j_day_no - 1) % 365;
        }
        
        $j_month = 0;
        while ($j_month < 11 && $j_day_no >= $j_days_in_month[$j_month]) {
            $j_day_no -= $j_days_in_month[$j_month];
            $j_month++;
        }
        
        $jm = $j_month + 1;
        $jd = $j_day_no + 1;
        
        return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
    }

    // ========================================
    // 🔧 چک کردن ورژن دیتابیس
    // ========================================
    public function check_database_version() {
        $installed_version = get_option('uim_db_version', '0');
        
        if (version_compare($installed_version, UIM_DB_VERSION, '<')) {
            $this->activate();
        }
    }
    
    // ========================================
    // 🚀 راه‌اندازی افزونه
    // ========================================
    public function init() {
        add_filter('manage_users_columns', array($this, 'add_installments_column'));
        add_filter('manage_users_custom_column', array($this, 'installments_column_content'), 10, 3);
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        
        // AJAX handlers
        add_action('wp_ajax_add_installment', array($this, 'ajax_add_installment'));
        add_action('wp_ajax_delete_installment', array($this, 'ajax_delete_installment'));
        add_action('wp_ajax_mark_as_paid', array($this, 'ajax_mark_as_paid'));
        
        // شورت‌کد
        add_shortcode('user_installments', array($this, 'user_installments_shortcode'));
        
        // 💳 پرداخت زرین‌پال
        add_action('init', array($this, 'handle_payment_callback'));
    }
    
    // ========================================
    // 📦 فعال‌سازی افزونه
    // ========================================
    public function activate() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table_name = $wpdb->prefix . 'user_installments';
        
        $sql = "CREATE TABLE $table_name (
            id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id bigint(20) UNSIGNED NOT NULL,
            title varchar(255) NOT NULL,
            amount decimal(15,2) NOT NULL DEFAULT '0.00',
            due_date date NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            payment_info text,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            paid_at datetime DEFAULT NULL,
            zarinpal_authority varchar(100) DEFAULT NULL,
            zarinpal_ref_id varchar(100) DEFAULT NULL,
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY status (status),
            KEY due_date (due_date)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
        
        update_option('uim_db_version', UIM_DB_VERSION);
        $this->create_default_assets();
        
        // 📱 بارگذاری SDK کاوه‌نگار
        $this->load_kavenegar_sdk();
        
        error_log('UIM: Plugin activated successfully');
    }
    
    // ========================================
    // 📱 بارگذاری SDK کاوه‌نگار
    // ========================================
    private function load_kavenegar_sdk() {
        // روش 1: اگر با Composer نصب کردی
        if (file_exists(UIM_PLUGIN_DIR . 'vendor/autoload.php')) {
            require_once UIM_PLUGIN_DIR . 'vendor/autoload.php';
            error_log('UIM: Kavenegar SDK loaded via Composer');
            return true;
        }
        
        // روش 2: بارگذاری دستی تمام فایل‌های ضروری
        $base_path = UIM_PLUGIN_DIR . 'kavenegar/src/';
        
        $required_files = array(
            $base_path . 'Enums/General.php',
            $base_path . 'Enums/ApiLogs.php',
            $base_path . 'Exceptions/BaseRuntimeException.php',
            $base_path . 'Exceptions/ApiException.php',
            $base_path . 'Exceptions/HttpException.php',
            $base_path . 'KavenegarApi.php'
        );
        
        $all_files_exist = true;
        foreach ($required_files as $file) {
            if (!file_exists($file)) {
                error_log("UIM: Missing file: $file");
                $all_files_exist = false;
            }
        }
        
        if (!$all_files_exist) {
            error_log('UIM: Kavenegar SDK files incomplete - SMS will be disabled');
            error_log('UIM: Please copy the entire "src" folder from kavenegar-php-master to: ' . UIM_PLUGIN_DIR . 'kavenegar/src/');
            return false;
        }
        
        // بارگذاری فایل‌ها به ترتیب
        foreach ($required_files as $file) {
            require_once $file;
        }
        
        error_log('UIM: Kavenegar SDK loaded manually from kavenegar/src/');
        return true;
    }
    
    // ========================================
    // 🎨 بارگذاری اسکریپت‌ها
    // ========================================
    public function enqueue_admin_scripts($hook) {
        $should_load = false;
        
        if (isset($_GET['page']) && $_GET['page'] === 'manage-user-installments') {
            $should_load = true;
        }
        
        if (isset($_GET['user_id']) && is_numeric($_GET['user_id'])) {
            $should_load = true;
        }
        
        if (!$should_load) return;
        
        wp_enqueue_script('jquery');
        
        wp_enqueue_script(
            'jb-date-input',
            'https://unpkg.com/jb-date-input@5.9.0/dist/jb-date-input.umd.js',
            array(),
            '5.9.0',
            false
        );
        
        $css_file = UIM_PLUGIN_DIR . 'assets/admin.css';
        if (file_exists($css_file)) {
            wp_enqueue_style(
                'uim-admin-style',
                UIM_PLUGIN_URL . 'assets/admin.css',
                array(),
                filemtime($css_file)
            );
        }
        
        $js_file = UIM_PLUGIN_DIR . 'assets/admin.js';
        if (file_exists($js_file)) {
            wp_enqueue_script(
                'uim-admin-script',
                UIM_PLUGIN_URL . 'assets/admin.js',
                array('jquery', 'jb-date-input'),
                filemtime($js_file),
                true
            );
        }
        
        wp_localize_script('uim-admin-script', 'uimAjax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('uim_nonce'),
            'user_id' => isset($_GET['user_id']) ? intval($_GET['user_id']) : 0
        ));
    }

    // ========================================
    // 📊 ستون اقساط در لیست کاربران
    // ========================================
    public function add_installments_column($columns) {
        $columns['installments'] = 'اقساط';
        return $columns;
    }
    
    public function installments_column_content($value, $column_name, $user_id) {
        if ('installments' === $column_name) {
            $url = admin_url('admin.php?page=manage-user-installments&user_id=' . $user_id);
            return '<a href="' . esc_url($url) . '" class="button button-small">مدیریت اقساط</a>';
        }
        return $value;
    }
    
    // ========================================
    // 🗂️ منوی مدیریت
    // ========================================
    public function add_admin_menu() {
        add_submenu_page(
            null,
            'مدیریت اقساط کاربر',
            'مدیریت اقساط کاربر',
            'manage_options',
            'manage-user-installments',
            array($this, 'manage_installments_page')
        );
        
        // 🔔 منوی تنظیمات
        add_options_page(
            'تنظیمات یادآوری اقساط',
            'یادآوری اقساط',
            'manage_options',
            'uim-settings',
            array($this, 'settings_page')
        );
    }
    
    // ========================================
    // ⚙️ صفحه تنظیمات
    // ========================================
    public function settings_page() {
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی غیرمجاز');
        }
        
        // ذخیره تنظیمات
        if (isset($_POST['uim_save_settings']) && check_admin_referer('uim_settings_nonce')) {
            $reminder_time = sanitize_text_field($_POST['reminder_time']);
            update_option('uim_reminder_time', $reminder_time);
            
            // ریست کردن Cron با زمان جدید
            wp_clear_scheduled_hook('uim_daily_reminder');
            wp_schedule_event(strtotime($reminder_time), 'daily', 'uim_daily_reminder');

            // ذخیره تنظیمات درگاه
            $gateway_settings = [
                'zarinpal_merchant' => sanitize_text_field($_POST['zarinpal_merchant'] ?? ''),
                'zarinpal_sandbox'  => !empty($_POST['zarinpal_sandbox']),
                'kavenegar_api_key' => sanitize_text_field($_POST['kavenegar_api_key'] ?? ''),
                'kavenegar_sender'  => sanitize_text_field($_POST['kavenegar_sender'] ?? ''),
            ];
            update_option('uim_gateway_settings', $gateway_settings);
            
            echo '<div class="notice notice-success"><p>✅ تنظیمات با موفقیت ذخیره شد.</p></div>';
        }
        
        $reminder_time   = get_option('uim_reminder_time', '08:00:00');
        $gateway_settings = get_option('uim_gateway_settings', []);
        
        ?>
        <div class="wrap" style="direction: rtl;">
            <h1>⚙️ تنظیمات یادآوری اقساط</h1>
            
            <form method="post" style="margin-top: 20px;">
                <?php wp_nonce_field('uim_settings_nonce'); ?>
                
                <table class="form-table">
                    <tr>
                        <th colspan="2"><h3 style="margin:0; color:#23282d;">⚙️ تنظیمات درگاه پرداخت (زرین‌پال)</h3></th>
                    </tr>
                    <tr>
                        <th><label for="zarinpal_merchant">Merchant ID زرین‌پال:</label></th>
                        <td>
                            <input type="text" id="zarinpal_merchant" name="zarinpal_merchant"
                                   value="<?php echo esc_attr($gateway_settings['zarinpal_merchant'] ?? ''); ?>"
                                   class="regular-text" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx">
                            <p class="description">کد merchant را از پنل زرین‌پال دریافت کنید.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="zarinpal_sandbox">حالت آزمایشی (Sandbox):</label></th>
                        <td>
                            <input type="checkbox" id="zarinpal_sandbox" name="zarinpal_sandbox" value="1"
                                   <?php checked(!empty($gateway_settings['zarinpal_sandbox'])); ?>>
                            <label for="zarinpal_sandbox">فعال کردن محیط تست</label>
                        </td>
                    </tr>
                    <tr>
                        <th colspan="2"><h3 style="margin:0; color:#23282d;">📱 تنظیمات پیامک (کاوه‌نگار)</h3></th>
                    </tr>
                    <tr>
                        <th><label for="kavenegar_api_key">API Key کاوه‌نگار:</label></th>
                        <td>
                            <input type="password" id="kavenegar_api_key" name="kavenegar_api_key"
                                   value="<?php echo esc_attr($gateway_settings['kavenegar_api_key'] ?? ''); ?>"
                                   class="regular-text">
                            <p class="description">کلید API را از پنل کاوه‌نگار دریافت کنید.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="kavenegar_sender">شماره فرستنده:</label></th>
                        <td>
                            <input type="text" id="kavenegar_sender" name="kavenegar_sender"
                                   value="<?php echo esc_attr($gateway_settings['kavenegar_sender'] ?? ''); ?>"
                                   class="regular-text" placeholder="1000219112">
                        </td>
                    </tr>
                    <tr>
                        <th colspan="2"><h3 style="margin:0; color:#23282d;">⏰ تنظیمات یادآوری</h3></th>
                    </tr>
                    <tr>
                        <th><label>ساعت ارسال یادآوری روزانه:</label></th>
                        <td>
                            <input type="time" name="reminder_time" value="<?php echo esc_attr($reminder_time); ?>" required style="padding: 5px; font-size: 14px;">
                            <p class="description">هر روز در این ساعت، ایمیل و پیامک یادآوری برای اقساط فردا ارسال می‌شود.</p>
                        </td>
                    </tr>
                </table>
                
                <p class="submit">
                    <button type="submit" name="uim_save_settings" class="button button-primary">
                        💾 ذخیره تنظیمات
                    </button>
                </p>
            </form>
            
            <hr style="margin: 30px 0;">
            
            <h2>📊 لاگ اطلاعیه‌ها (100 مورد آخر)</h2>
            <p>تمام ایمیل‌ها و پیامک‌های ارسال شده در اینجا نمایش داده می‌شود:</p>
            
            <?php
            $logs = get_option('uim_notification_logs', array());
            
            // دکمه تست لاگ
            if (isset($_POST['uim_test_log']) && check_admin_referer('uim_test_log')) {
                $test_logs = array(
                    array(
                        'timestamp' => current_time('mysql'),
                        'email' => 'test@example.com',
                        'mobile' => '09123456789',
                        'type' => 'reminder',
                        'title' => 'قسط تستی',
                        'status' => 'email_success'
                    ),
                    array(
                        'timestamp' => current_time('mysql'),
                        'email' => 'test@example.com',
                        'mobile' => '09123456789',
                        'type' => 'reminder',
                        'title' => 'قسط تستی',
                        'status' => 'sms_success'
                    )
                );
                
                foreach ($test_logs as $log) {
                    $logs[] = $log;
                }
                
                update_option('uim_notification_logs', $logs);
                echo '<div class="notice notice-success"><p>✅ دو لاگ تستی اضافه شد. صفحه را رفرش کنید.</p></div>';
            }
            
            if (empty($logs)) {
                echo '<div class="notice notice-info"><p>هنوز لاگی ثبت نشده است.</p>';
                echo '<form method="post" style="margin-top: 10px;">';
                wp_nonce_field('uim_test_log');
                echo '<button type="submit" name="uim_test_log" class="button button-primary">🧪 اضافه کردن لاگ تستی</button>';
                echo '</form>';
                echo '</div>';
            } else {
                // معکوس کردن برای نمایش جدیدترین‌ها
                $logs = array_reverse($logs);
                
                echo '<table class="wp-list-table widefat fixed striped" style="margin-top: 15px;">';
                echo '<thead><tr>';
                echo '<th style="width: 140px;">تاریخ/ساعت</th>';
                echo '<th>ایمیل</th>';
                echo '<th style="width: 120px;">موبایل</th>';
                echo '<th style="width: 100px;">نوع</th>';
                echo '<th>عنوان</th>';
                echo '<th style="width: 150px;">وضعیت</th>';
                echo '</tr></thead>';
                echo '<tbody>';
                
                foreach ($logs as $log) {
                    $status_colors = array(
                        'started' => '#999',
                        'email_success' => '#4caf50',
                        'email_failed' => '#f44336',
                        'sms_success' => '#2196F3',
                        'sms_failed' => '#f44336',
                        'sms_skipped_no_mobile' => '#ff9800'
                    );
                    
                    $status_texts = array(
                        'started' => 'شروع',
                        'email_success' => '✅ ایمیل موفق',
                        'email_failed' => '❌ ایمیل ناموفق',
                        'sms_success' => '✅ پیامک موفق',
                        'sms_failed' => '❌ پیامک ناموفق',
                        'sms_skipped_no_mobile' => '⚠️ بدون موبایل'
                    );
                    
                    $type_texts = array(
                        'new' => '🆕 قسط جدید',
                        'paid' => '💳 پرداخت',
                        'reminder' => '⏰ یادآوری'
                    );
                    
                    $color = isset($status_colors[$log['status']]) ? $status_colors[$log['status']] : '#666';
                    $status_text = isset($status_texts[$log['status']]) ? $status_texts[$log['status']] : $log['status'];
                    $type_text = isset($type_texts[$log['type']]) ? $type_texts[$log['type']] : $log['type'];
                    
                    // تبدیل تاریخ به شمسی
                    $jalali_time = $this->gregorian_to_jalali(date('Y-m-d', strtotime($log['timestamp']))) . ' ' . date('H:i', strtotime($log['timestamp']));
                    
                    echo '<tr>';
                    echo '<td style="direction: ltr; text-align: left; font-size: 11px;">' . esc_html($jalali_time) . '</td>';
                    echo '<td>' . esc_html($log['email']) . '</td>';
                    echo '<td style="direction: ltr;">' . esc_html($log['mobile']) . '</td>';
                    echo '<td>' . $type_text . '</td>';
                    echo '<td>' . esc_html($log['title']) . '</td>';
                    echo '<td style="color: ' . $color . '; font-weight: bold;">' . $status_text . '</td>';
                    echo '</tr>';
                }
                
                echo '</tbody></table>';
                
                // دکمه پاک کردن لاگ‌ها
                echo '<form method="post" style="margin-top: 15px;" onsubmit="return confirm(\'آیا مطمئن هستید؟\')">';
                wp_nonce_field('uim_clear_logs');
                echo '<button type="submit" name="uim_clear_logs" class="button">🗑️ پاک کردن تمام لاگ‌ها</button>';
                echo '</form>';
                
                if (isset($_POST['uim_clear_logs']) && check_admin_referer('uim_clear_logs')) {
                    delete_option('uim_notification_logs');
                    echo '<div class="notice notice-success" style="margin-top: 15px;"><p>✅ لاگ‌ها پاک شدند. صفحه را رفرش کنید.</p></div>';
                }
            }
            ?>
            
            <hr style="margin: 30px 0;">
            
            <h2>🔍 بررسی وضعیت فایل‌های SDK</h2>
            <p>برای اطمینان از نصب صحیح SDK، روی دکمه زیر کلیک کنید:</p>
            <form method="post">
                <?php wp_nonce_field('uim_check_sdk'); ?>
                <p>
                    <button type="submit" name="uim_check_sdk" class="button">
                        🔍 بررسی فایل‌های SDK
                    </button>
                </p>
            </form>
            
            <?php
            if (isset($_POST['uim_check_sdk']) && check_admin_referer('uim_check_sdk')) {
                $base_path = UIM_PLUGIN_DIR . 'kavenegar/src/';
                
                $required_files = array(
                    'Enums/General.php',
                    'Enums/ApiLogs.php',
                    'Exceptions/BaseRuntimeException.php',
                    'Exceptions/ApiException.php',
                    'Exceptions/HttpException.php',
                    'KavenegarApi.php'
                );
                
                echo '<div style="background: #fff; border: 1px solid #ccc; padding: 15px; border-radius: 5px; margin-top: 15px;">';
                echo '<h3>📁 بررسی ساختار فایل‌ها:</h3>';
                echo '<p><strong>مسیر پایه:</strong> <code>' . esc_html($base_path) . '</code></p>';
                echo '<ul style="font-family: monospace;">';
                
                $all_exist = true;
                foreach ($required_files as $file) {
                    $full_path = $base_path . $file;
                    if (file_exists($full_path)) {
                        echo '<li style="color: green;">✅ <strong>' . esc_html($file) . '</strong></li>';
                    } else {
                        echo '<li style="color: red;">❌ <strong>' . esc_html($file) . '</strong> - یافت نشد!</li>';
                        $all_exist = false;
                    }
                }
                
                echo '</ul>';
                
                if ($all_exist) {
                    echo '<p style="color: green; font-weight: bold;">✅ تمام فایل‌ها موجود هستند!</p>';
                    
                    // تست بارگذاری
                    echo '<h3>🔧 تست بارگذاری SDK:</h3>';
                    $load_result = $this->load_kavenegar_sdk();
                    
                    if ($load_result && class_exists('Kavenegar\KavenegarApi')) {
                        echo '<p style="color: green;">✅ SDK با موفقیت بارگذاری شد!</p>';
                        echo '<p style="color: green;">✅ کلاس <code>Kavenegar\KavenegarApi</code> در دسترس است.</p>';
                    } else {
                        echo '<p style="color: red;">❌ SDK بارگذاری نشد یا کلاس یافت نشد!</p>';
                    }
                } else {
                    echo '<p style="color: red; font-weight: bold;">❌ برخی فایل‌ها گم هستند!</p>';
                    echo '<p><strong>راهنما:</strong></p>';
                    echo '<ol>';
                    echo '<li>پوشه <code>kavenegar-php-master</code> که دانلود کردید را باز کنید</li>';
                    echo '<li>پوشه <code>src</code> را کپی کنید</li>';
                    echo '<li>آن را در این مسیر قرار دهید: <code>' . esc_html(UIM_PLUGIN_DIR) . 'kavenegar/src/</code></li>';
                    echo '</ol>';
                }
                
                echo '</div>';
            }
            ?>
            
            <hr style="margin: 30px 0;">
            
            <h2>📱 وضعیت پیامک کاوه‌نگار</h2>
            <table class="widefat" style="margin-top: 10px; max-width: 600px;">
                <tr>
                    <th style="padding: 10px; background: #f0f0f1;">API Key</th>
                    <td style="padding: 10px;">
                        <?php
                        $k = $gateway_settings['kavenegar_api_key'] ?? '';
                        echo $k ? '<code>' . esc_html(substr($k, 0, 8) . '...' . substr($k, -6)) . '</code>' : '<em style="color:#999;">تنظیم نشده</em>';
                        ?>
                    </td>
                </tr>
                <tr>
                    <th style="padding: 10px; background: #f0f0f1;">شماره ارسال کننده</th>
                    <td style="padding: 10px;">
                        <?php
                        $s = $gateway_settings['kavenegar_sender'] ?? '';
                        echo $s ? '<code>' . esc_html($s) . '</code>' : '<em style="color:#999;">تنظیم نشده</em>';
                        ?>
                    </td>
                </tr>
                <tr>
                    <th style="padding: 10px; background: #f0f0f1;">وضعیت SDK</th>
                    <td style="padding: 10px;">
                        <?php
                        $this->load_kavenegar_sdk();
                        if (class_exists('Kavenegar\KavenegarApi')) {
                            echo '<span style="color: green; font-weight: bold;">✅ نصب شده</span>';
                        } else {
                            echo '<span style="color: red; font-weight: bold;">❌ نصب نشده</span>';
                            echo '<p class="description" style="margin-top: 10px;">برای نصب SDK:<br><code>composer require kavenegar/php</code><br>یا دانلود دستی از: <a href="https://github.com/KaveNegar/kavenegar-php" target="_blank">GitHub</a></p>';
                        }
                        ?>
                    </td>
                </tr>
            </table>
            
            <hr style="margin: 30px 0;">
            
            <h2>📊 وضعیت Cron Job</h2>
            <table class="widefat" style="margin-top: 10px; max-width: 600px;">
                <tr>
                    <th style="padding: 10px; background: #f0f0f1;">نام وظیفه</th>
                    <td style="padding: 10px;"><code>uim_daily_reminder</code></td>
                </tr>
                <tr>
                    <th style="padding: 10px; background: #f0f0f1;">وضعیت</th>
                    <td style="padding: 10px;">
                        <?php if (wp_next_scheduled('uim_daily_reminder')): ?>
                            <span style="color: green; font-weight: bold;">✅ فعال</span>
                        <?php else: ?>
                            <span style="color: red; font-weight: bold;">❌ غیرفعال</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th style="padding: 10px; background: #f0f0f1;">اجرای بعدی</th>
                    <td style="padding: 10px;">
                        <?php 
                        $next_run = wp_next_scheduled('uim_daily_reminder');
                        if ($next_run) {
                            $jalali = $this->gregorian_to_jalali(date('Y-m-d', $next_run));
                            echo '<strong>' . $jalali . '</strong> ساعت ' . date('H:i', $next_run);
                        } else {
                            echo 'زمان‌بندی نشده';
                        }
                        ?>
                    </td>
                </tr>
            </table>
            
            <hr style="margin: 30px 0;">
            
            <h2>🧪 تست ارسال یادآوری</h2>
            <p>برای تست سیستم، می‌توانید یک ایمیل یادآوری تستی ارسال کنید:</p>
            <form method="post">
                <?php wp_nonce_field('uim_test_reminder'); ?>
                <p>
                    <button type="submit" name="uim_test_reminder" class="button button-secondary">
                        📧 ارسال ایمیل تستی به مدیر
                    </button>
                </p>
            </form>
            
            <?php
            if (isset($_POST['uim_test_reminder']) && check_admin_referer('uim_test_reminder')) {
                $admin = wp_get_current_user();
                $this->send_notification(
                    $admin->user_email,
                    'قسط تستی',
                    1000000,
                    date('Y-m-d', strtotime('+1 day')),
                    'reminder',
                    null // بدون پیامک
                );
                echo '<div class="notice notice-success"><p>✅ ایمیل تستی به ' . esc_html($admin->user_email) . ' ارسال شد.</p></div>';
            }
            ?>
            
            <hr style="margin: 30px 0;">
            
            <h2>📱 تست ارسال پیامک</h2>
            <p><strong style="color: #d63638;">⚠️ توجه:</strong> این عملیات یک پیامک واقعی ارسال می‌کند و از اعتبار شما کم می‌شود!</p>
            <form method="post" onsubmit="return confirm('آیا مطمئن هستید؟ این عملیات یک پیامک واقعی ارسال می‌کند.');">
                <?php wp_nonce_field('uim_test_sms'); ?>
                <table class="form-table">
                    <tr>
                        <th><label>شماره موبایل:</label></th>
                        <td>
                            <input type="text" name="test_mobile" placeholder="09123456789" pattern="09[0-9]{9}" required style="width: 200px; padding: 5px;">
                            <p class="description">شماره موبایل برای دریافت پیامک تستی</p>
                        </td>
                    </tr>
                </table>
                <p>
                    <button type="submit" name="uim_test_sms" class="button button-secondary" style="background: #ff9800; border-color: #ff9800; color: white;">
                        📱 ارسال پیامک تستی
                    </button>
                </p>
            </form>
            
            <?php
            if (isset($_POST['uim_test_sms']) && check_admin_referer('uim_test_sms')) {
                $test_mobile = sanitize_text_field($_POST['test_mobile']);
                $test_message = "یادآوری تستی: یک روز تا سررسید قسط شما!\nقسط تستی\nمبلغ: 1,000,000 تومان\nتاریخ: 1404/08/10\nپُر روزی باشید.";
                
                echo '<div class="notice notice-info"><p><strong>⏳ در حال ارسال پیامک...</strong></p></div>';
                
                // فعال کردن error catching
                ob_start();
                $result = $this->send_sms($test_mobile, $test_message, 'reminder');
                $output = ob_get_clean();
                
                if ($result) {
                    echo '<div class="notice notice-success"><p>✅ پیامک تستی به ' . esc_html($test_mobile) . ' ارسال شد.</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>❌ خطا در ارسال پیامک.</p></div>';
                    
                    // نمایش آخرین لاگ‌ها
                    $log_file = WP_CONTENT_DIR . '/debug.log';
                    if (file_exists($log_file)) {
                        $log_content = file($log_file);
                        $last_logs = array_slice($log_content, -30); // 30 خط آخر
                        
                        echo '<div style="background: #000; color: #0f0; padding: 15px; border-radius: 5px; font-family: monospace; font-size: 12px; max-height: 400px; overflow-y: auto; direction: ltr; text-align: left;">';
                        echo '<strong style="color: #fff;">📋 آخرین لاگ‌های debug.log:</strong><br><br>';
                        
                        foreach ($last_logs as $line) {
                            if (stripos($line, 'UIM:') !== false || stripos($line, 'Kavenegar') !== false) {
                                echo '<span style="color: #ff0;">' . esc_html($line) . '</span><br>';
                            } else {
                                echo esc_html($line) . '<br>';
                            }
                        }
                        
                        echo '</div>';
                    } else {
                        echo '<div class="notice notice-warning"><p>⚠️ فایل debug.log یافت نشد. لطفاً در wp-config.php این کدها را اضافه کنید:</p>';
                        echo '<pre>define(\'WP_DEBUG\', true);<br>define(\'WP_DEBUG_LOG\', true);</pre></div>';
                    }
                }
            }
            ?>
            
            <hr style="margin: 30px 0;">
            
            <h2>⚡ تست کامل سیستم یادآوری</h2>
            <p><strong>این دکمه تمام فرآیند یادآوری روزانه را اجرا می‌کند:</strong></p>
            <ul>
                <li>✅ اقساطی که فردا سررسید دارند را پیدا می‌کند</li>
                <li>✅ برای تمام کاربران ایمیل یادآوری ارسال می‌کند</li>
                <li>✅ برای کاربرانی که موبایل دارند، پیامک هم ارسال می‌شود</li>
                <li>✅ لاگ کامل در <code>wp-content/debug.log</code> ثبت می‌شود</li>
            </ul>
            <form method="post" onsubmit="return confirm('آیا مطمئن هستید؟ این عملیات ممکن است چندین ایمیل و پیامک ارسال کند و از اعتبار شما کم شود.');">
                <?php wp_nonce_field('uim_run_cron'); ?>
                <p>
                    <button type="submit" name="uim_run_cron" class="button button-primary" style="background: #d63638; border-color: #d63638;">
                        🚀 اجرای فوری Cron Job (ارسال یادآوری واقعی)
                    </button>
                </p>
            </form>
            
            <?php
            if (isset($_POST['uim_run_cron']) && check_admin_referer('uim_run_cron')) {
                echo '<div class="notice notice-info" style="border-left-color: #2196F3;"><p><strong>⏳ در حال اجرا...</strong></p></div>';
                
                // اجرای Cron
                ob_start();
                do_action('uim_daily_reminder');
                $output = ob_get_clean();
                
                // نمایش نتیجه
                global $wpdb;
                $tomorrow = date('Y-m-d', strtotime('+1 day'));
                $count = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}user_installments WHERE status = 'pending' AND due_date = %s",
                    $tomorrow
                ));
                
                echo '<div class="notice notice-success"><p>';
                echo '<strong>✅ اجرا تکمیل شد!</strong><br>';
                echo '📊 تعداد اقساط پیدا شده برای فردا: <strong>' . intval($count) . '</strong><br>';
                echo '📧 ایمیل‌ها و پیامک‌ها ارسال شدند (لاگ‌ها را در debug.log چک کنید)<br>';
                echo '🕐 تاریخ فردا: <strong>' . $this->gregorian_to_jalali($tomorrow) . '</strong> (میلادی: ' . $tomorrow . ')';
                echo '</p></div>';
            }
            ?>
        </div>
        <?php
    }
    
    public function manage_installments_page() {
        if (!current_user_can('manage_options')) {
            wp_die('دسترسی غیرمجاز');
        }
        
        $user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
        
        if (!$user_id) {
            echo '<div class="wrap"><h1>کاربر معتبر نیست</h1></div>';
            return;
        }
        
        $user = get_userdata($user_id);
        if (!$user) {
            echo '<div class="wrap"><h1>کاربر یافت نشد</h1></div>';
            return;
        }
        
        global $wpdb;
        $table_name = $wpdb->prefix . 'user_installments';
        
        $installments = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table_name WHERE user_id = %d ORDER BY due_date ASC",
            $user_id
        ));
        
        $this->inline_admin_template($user, $user_id, $installments);
    }
    
    // ========================================
    // 🎨 تمپلیت صفحه مدیریت
    // ========================================
    private function inline_admin_template($user, $user_id, $installments) {
    ?>
    <div class="wrap" id="uim-admin-page" style="direction: rtl; text-align: right;">
        <h1>مدیریت اقساط - <?php echo esc_html($user->display_name); ?> (ID: <?php echo $user_id; ?>)</h1>
        
        <div class="uim-form-container" style="background: #fff; padding: 20px; margin: 20px 0; border: 1px solid #ccc; border-radius: 4px;">
            <h2>افزودن قسط جدید</h2>
            
            <div id="uim-message" style="display: none; padding: 10px; margin: 10px 0; border-radius: 4px;"></div>
            
            <form id="add-installment-form">
                <input type="hidden" name="user_id" value="<?php echo esc_attr($user_id); ?>">
                
                <table class="form-table">
                    <tr>
                        <th><label>عنوان قسط <span style="color: red;">*</span></label></th>
                        <td><input type="text" name="title" class="regular-text" required placeholder="مثال: قسط اول"></td>
                    </tr>
                    <tr>
                        <th><label>مبلغ (تومان) <span style="color: red;">*</span></label></th>
                        <td><input type="number" name="amount" class="regular-text" step="1" min="1" required placeholder="مثال: 1000000"></td>
                    </tr>
                    <tr>
                        <th><label>تاریخ سررسید <span style="color: red;">*</span></label></th>
                        <td>
                            <jb-date-input 
                                name="due_date" 
                                input-type="JALALI"
                                value-type="GREGORIAN"
                                placeholder="تاریخ سررسید را انتخاب کنید"
                                required
                                style="width: 300px; height: 40px; font-family: inherit; direction: rtl;"
                            ></jb-date-input>
                            
                            <div id="selected-date-display" style="display: none; margin-top: 12px; padding: 12px 15px; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); border-radius: 8px; color: white; font-size: 15px; font-weight: bold; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                                <span class="dashicons dashicons-calendar-alt" style="float: right; margin-left: 8px; font-size: 20px;"></span>
                                <div style="padding-right: 30px;">
                                    <div style="font-size: 13px; opacity: 0.9; margin-bottom: 4px;">تاریخ انتخابی شما:</div>
                                    <div id="jalali-date-text" style="font-size: 18px; letter-spacing: 1px;"></div>
                                </div>
                            </div>
                            
                            <p class="description" style="margin-top: 8px;">تقویم جلالی - خروجی به فرمت میلادی تبدیل می‌شود</p>
                        </td>
                    </tr>
                </table>
                
                <p class="submit">
                    <button type="submit" class="button button-primary" id="submit-installment">
                        <span class="dashicons dashicons-plus-alt" style="margin-top: 3px;"></span> افزودن قسط
                    </button>
                </p>
            </form>
        </div>
        
        <div class="uim-installments-list">
            <h2>لیست اقساط (<?php echo count($installments); ?> مورد)</h2>
            
            <?php if (empty($installments)): ?>
                <div class="notice notice-info" style="margin: 20px 0;">
                    <p>هیچ قسطی برای این کاربر ثبت نشده است.</p>
                </div>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped" style="margin-top: 20px;">
                    <thead>
                        <tr>
                            <th style="width: 50px;">ردیف</th>
                            <th>عنوان</th>
                            <th style="width: 120px;">مبلغ</th>
                            <th style="width: 140px;">تاریخ سررسید</th>
                            <th style="width: 140px;">وضعیت</th>
                            <th>اطلاعات پرداخت</th>
                            <th style="width: 200px;">عملیات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($installments as $index => $installment): ?>
                            <tr data-id="<?php echo esc_attr($installment->id); ?>">
                                <td><?php echo $index + 1; ?></td>
                                <td><strong><?php echo esc_html($installment->title); ?></strong></td>
                                <td><?php echo number_format($installment->amount, 0); ?> تومان</td>
                                <td>
                                    <?php 
                                    $jalali_date = $this->gregorian_to_jalali($installment->due_date);
                                    echo '<strong style="color: #2271b1;">' . esc_html($jalali_date) . '</strong>';
                                    ?>
                                    <br>
                                    <small style="color: #999; font-size: 11px;">میلادی: <?php echo esc_html($installment->due_date); ?></small>
                                </td>
                                <td>
                                    <?php if ($installment->status === 'paid'): ?>
                                        <span style="color: green; font-weight: bold;">✓ پرداخت شده</span>
                                        <?php if ($installment->paid_at): ?>
                                            <br>
                                            <small style="color: #666;">
                                                <?php 
                                                $paid_date = date('Y-m-d', strtotime($installment->paid_at));
                                                $paid_time = date('H:i', strtotime($installment->paid_at));
                                                $paid_jalali = $this->gregorian_to_jalali($paid_date);
                                                echo esc_html($paid_jalali) . ' - ' . esc_html($paid_time);
                                                ?>
                                            </small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="color: orange; font-weight: bold;">● در انتظار پرداخت</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($installment->payment_info): ?>
                                        <div style="font-size: 12px; color: #666; max-width: 200px; word-wrap: break-word;">
                                            <?php echo nl2br(esc_html($installment->payment_info)); ?>
                                        </div>
                                    <?php else: ?>
                                        <span style="color: #999;">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($installment->status !== 'paid'): ?>
                                        <button class="button mark-paid" data-id="<?php echo esc_attr($installment->id); ?>" title="ثبت پرداخت دستی">
                                            <span class="dashicons dashicons-yes"></span> پرداخت شده
                                        </button>
                                    <?php endif; ?>
                                    <button class="button delete-installment" data-id="<?php echo esc_attr($installment->id); ?>" style="color: #a00;" title="حذف قسط">
                                        <span class="dashicons dashicons-trash"></span>
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
    
    <div id="payment-info-modal" style="display:none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.7); z-index: 999999; direction: rtl;">
        <div style="position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); background: white; padding: 30px; border-radius: 5px; min-width: 400px; box-shadow: 0 5px 15px rgba(0,0,0,0.3);">
            <h3 style="margin-top: 0;">اطلاعات پرداخت</h3>
            <p style="color: #666;">اطلاعات پرداخت را وارد کنید (کد پیگیری، تاریخ، روش پرداخت و ...)</p>
            <textarea id="payment-info-text" rows="4" style="width:100%; padding: 10px; border: 1px solid #ddd; border-radius: 3px; font-family: inherit;" placeholder="مثال: کد پیگیری: 123456789&#10;پرداخت نقدی&#10;تاریخ: 1404/07/25"></textarea>
            <p style="margin-top: 15px; margin-bottom: 0;">
                <button id="save-payment-info" class="button button-primary">
                    <span class="dashicons dashicons-saved"></span> ذخیره
                </button>
                <button id="cancel-payment-info" class="button">انصراف</button>
            </p>
        </div>
    </div>
    
    <style>
        .dashicons { vertical-align: middle; margin-top: -2px; }
        #uim-message.success { background: #d4edda; border: 1px solid #c3e6cb; color: #155724; }
        #uim-message.error { background: #f8d7da; border: 1px solid #f5c6cb; color: #721c24; }
    </style>
    <?php
    }

    // ========================================
    // ➕ AJAX: افزودن قسط
    // ========================================
    public function ajax_add_installment() {
        error_log('=== UIM: ajax_add_installment START ===');
        
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'uim_nonce')) {
            wp_send_json_error(array('message' => 'نامعتبر است'));
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'دسترسی غیرمجاز'));
            return;
        }

        $user_id = isset($_POST['user_id']) ? intval($_POST['user_id']) : 0;
        $title = isset($_POST['title']) ? sanitize_text_field($_POST['title']) : '';
        $amount = isset($_POST['amount']) ? floatval($_POST['amount']) : 0;
        $due_date = isset($_POST['due_date']) ? sanitize_text_field($_POST['due_date']) : '';

        if (!$user_id || empty($title) || $amount <= 0 || empty($due_date)) {
            wp_send_json_error(array('message' => 'اطلاعات ناقص است'));
            return;
        }

        $formatted_date = date('Y-m-d', strtotime($due_date));
        
        if (!$formatted_date || $formatted_date === '1970-01-01') {
            wp_send_json_error(array('message' => 'فرمت تاریخ نامعتبر است'));
            return;
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'user_installments';

        $result = $wpdb->insert(
            $table_name,
            array(
                'user_id' => $user_id,
                'title' => $title,
                'amount' => $amount,
                'due_date' => $formatted_date,
                'status' => 'pending',
                'created_at' => current_time('mysql')
            ),
            array('%d', '%s', '%f', '%s', '%s', '%s')
        );

        if ($result === false) {
            wp_send_json_error(array('message' => 'خطا در ذخیره‌سازی: ' . $wpdb->last_error));
            return;
        }

        error_log('UIM: Insert successful, ID: ' . $wpdb->insert_id);
        
        wp_send_json_success(array(
            'message' => 'قسط با موفقیت اضافه شد',
            'id' => $wpdb->insert_id
        ));
    }
    
    // ========================================
    // 🗑️ AJAX: حذف قسط
    // ========================================
    public function ajax_delete_installment() {
        check_ajax_referer('uim_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('دسترسی غیرمجاز');
        }
        
        $id = intval($_POST['id']);
        
        global $wpdb;
        $result = $wpdb->delete(
            $wpdb->prefix . 'user_installments',
            array('id' => $id),
            array('%d')
        );
        
        if ($result) {
            wp_send_json_success('قسط حذف شد');
        } else {
            wp_send_json_error('خطا در حذف قسط');
        }
    }
    
    // ========================================
    // ✅ AJAX: علامت‌گذاری پرداخت شده
    // ========================================
    public function ajax_mark_as_paid() {
        check_ajax_referer('uim_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('دسترسی غیرمجاز');
        }
        
        $id = intval($_POST['id']);
        $payment_info = sanitize_textarea_field($_POST['payment_info']);
        
        global $wpdb;
        $installment = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}user_installments WHERE id = %d",
            $id
        ));
        
        if (!$installment) {
            wp_send_json_error('قسط یافت نشد');
            return;
        }
        
        $result = $wpdb->update(
            $wpdb->prefix . 'user_installments',
            array(
                'status' => 'paid',
                'payment_info' => $payment_info,
                'paid_at' => current_time('mysql')
            ),
            array('id' => $id),
            array('%s', '%s', '%s'),
            array('%d')
        );
        
        if ($result !== false) {
            // دریافت اطلاعات کاربر
            $user = get_userdata($installment->user_id);
            
            if ($user && $user->user_email) {
                // دریافت شماره موبایل
                $mobile = get_user_meta($installment->user_id, 'mobile', true);
                if (empty($mobile)) {
                    $mobile = get_user_meta($installment->user_id, 'billing_phone', true);
                }
                if (empty($mobile)) {
                    $mobile = get_user_meta($installment->user_id, 'phone', true);
                }
                
                // ارسال ایمیل + پیامک
                $this->send_notification(
                    $user->user_email, 
                    $installment->title, 
                    $installment->amount, 
                    $installment->due_date, 
                    'paid',
                    $mobile  // 📱 اضافه شد
                );
            }
            
            wp_send_json_success('قسط به عنوان پرداخت شده علامت زده شد');
        } else {
            wp_send_json_error('خطا در بروزرسانی');
        }
    }

    // ========================================
    // 🌐 شورت‌کد نمایش اقساط برای کاربران
    // ========================================
    public function user_installments_shortcode($atts) {
        if (!is_user_logged_in()) {
            return '<div style="background: #f8d7da; border: 1px solid #f5c6cb; color: #721c24; padding: 15px; border-radius: 5px; text-align: center; direction: rtl;">
                        ⚠️ برای مشاهده اقساط باید وارد شوید.
                    </div>';
        }

        $user_id = get_current_user_id();

        global $wpdb;
        $table_name = $wpdb->prefix . 'user_installments';
        
        $installments = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table_name WHERE user_id = %d ORDER BY due_date ASC",
            $user_id
        ));

        ob_start();
        $this->inline_user_template($installments, $user_id);
        return ob_get_clean();
    }
    
    // ========================================
    // 🎨 تمپلیت نمایش اقساط کاربر
    // ========================================
    private function inline_user_template($installments, $user_id) {
        ?>
        <div class="uim-user-installments" style="margin: 20px 0; direction: rtl;">
            <h2 style="margin-bottom: 20px;">اقساط من</h2>
            
            <?php if (empty($installments)): ?>
                <div style="background: #e7f3ff; border: 1px solid #2196F3; padding: 20px; border-radius: 4px; text-align: center;">
                    <p style="margin: 0; color: #1976D2;">هیچ قسطی برای شما ثبت نشده است.</p>
                </div>
            <?php else: ?>
                <div style="overflow-x: auto;">
                    <table style="width: 100%; border-collapse: collapse; margin-top: 20px; background: white; box-shadow: 0 2px 4px rgba(0,0,0,0.1);">
                        <thead>
                            <tr style="background: linear-gradient(to bottom, #f5f5f5, #e9e9e9);">
                                <th style="padding: 15px 12px; text-align: right; border: 1px solid #ddd; font-weight: bold;">ردیف</th>
                                <th style="padding: 15px 12px; text-align: right; border: 1px solid #ddd; font-weight: bold;">عنوان</th>
                                <th style="padding: 15px 12px; text-align: right; border: 1px solid #ddd; font-weight: bold;">مبلغ</th>
                                <th style="padding: 15px 12px; text-align: right; border: 1px solid #ddd; font-weight: bold;">تاریخ سررسید</th>
                                <th style="padding: 15px 12px; text-align: center; border: 1px solid #ddd; font-weight: bold;">وضعیت</th>
                                <th style="padding: 15px 12px; text-align: center; border: 1px solid #ddd; font-weight: bold;">پرداخت</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($installments as $index => $installment): ?>
                                <tr style="<?php echo $index % 2 == 0 ? 'background: #f9f9f9;' : ''; ?>">
                                    <td style="padding: 12px; text-align: right; border: 1px solid #ddd;"><?php echo $index + 1; ?></td>
                                    <td style="padding: 12px; text-align: right; border: 1px solid #ddd;"><strong><?php echo esc_html($installment->title); ?></strong></td>
                                    <td style="padding: 12px; text-align: right; border: 1px solid #ddd; direction: ltr; text-align: left;"><?php echo number_format($installment->amount, 0); ?> تومان</td>
                                    <td style="padding: 12px; text-align: right; border: 1px solid #ddd;">
                                        <?php 
                                        $jalali_date = $this->gregorian_to_jalali($installment->due_date);
                                        echo '<strong style="color: #2271b1;">' . esc_html($jalali_date) . '</strong>';
                                        ?>
                                        <br>
                                        <small style="color: #999;">میلادی: <?php echo esc_html($installment->due_date); ?></small>
                                    </td>
                                    <td style="padding: 12px; text-align: center; border: 1px solid #ddd;">
                                        <?php if ($installment->status === 'paid'): ?>
                                            <span style="background: #4caf50; color: white; padding: 5px 15px; border-radius: 15px; font-size: 13px; font-weight: bold; display: inline-block;">
                                                ✓ پرداخت شده
                                            </span>
                                        <?php else: ?>
                                            <span style="background: #ff9800; color: white; padding: 5px 15px; border-radius: 15px; font-size: 13px; font-weight: bold; display: inline-block;">
                                                ● در انتظار پرداخت
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding: 12px; text-align: center; border: 1px solid #ddd;">
                                        <?php if ($installment->status !== 'paid'): ?>
                                            <a href="<?php echo esc_url(add_query_arg(array(
                                                'uim_payment' => 'init',
                                                'installment_id' => $installment->id
                                            ), home_url())); ?>" 
                                            style="background: linear-gradient(to bottom, #2196F3, #1976D2); color: white; padding: 10px 20px; text-decoration: none; border-radius: 4px; display: inline-block; font-weight: bold; transition: all 0.3s;"
                                            onmouseover="this.style.background='linear-gradient(to bottom, #1976D2, #0d47a1)'"
                                            onmouseout="this.style.background='linear-gradient(to bottom, #2196F3, #1976D2)'">
                                                💳 پرداخت آنلاین
                                            </a>
                                        <?php else: ?>
                                            <span style="color: #4caf50; font-weight: bold;">✓ تکمیل شده</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php
                $total_amount = 0;
                $paid_amount = 0;
                $pending_count = 0;
                
                foreach ($installments as $inst) {
                    $total_amount += $inst->amount;
                    if ($inst->status === 'paid') {
                        $paid_amount += $inst->amount;
                    } else {
                        $pending_count++;
                    }
                }
                $remaining = $total_amount - $paid_amount;
                ?>

                <div style="margin-top: 30px; display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px;">
                    <div style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; padding: 20px; border-radius: 10px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                        <div style="font-size: 14px; opacity: 0.9; margin-bottom: 5px;">کل اقساط</div>
                        <div style="font-size: 24px; font-weight: bold;"><?php echo count($installments); ?> قسط</div>
                    </div>
                    
                    <div style="background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); color: white; padding: 20px; border-radius: 10px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                        <div style="font-size: 14px; opacity: 0.9; margin-bottom: 5px;">مجموع مبلغ</div>
                        <div style="font-size: 20px; font-weight: bold; direction: ltr;"><?php echo number_format($total_amount, 0); ?> تومان</div>
                    </div>
                    
                    <div style="background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%); color: white; padding: 20px; border-radius: 10px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                        <div style="font-size: 14px; opacity: 0.9; margin-bottom: 5px;">پرداخت شده</div>
                        <div style="font-size: 20px; font-weight: bold; direction: ltr;"><?php echo number_format($paid_amount, 0); ?> تومان</div>
                    </div>
                    
                    <div style="background: linear-gradient(135deg, #fa709a 0%, #fee140 100%); color: white; padding: 20px; border-radius: 10px; text-align: center; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">
                        <div style="font-size: 14px; opacity: 0.9; margin-bottom: 5px;">باقیمانده</div>
                        <div style="font-size: 20px; font-weight: bold; direction: ltr;"><?php echo number_format($remaining, 0); ?> تومان</div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
    
    // ========================================
    // 💳 پردازش پرداخت زرین‌پال
    // ========================================
    public function handle_payment_callback() {
        // ✅ شروع پرداخت
        if (isset($_GET['uim_payment']) && $_GET['uim_payment'] === 'init' && isset($_GET['installment_id'])) {
            $this->init_zarinpal_payment(intval($_GET['installment_id']));
        }
        
        // ✅ بازگشت از زرین‌پال
        if (isset($_GET['Authority']) && isset($_GET['Status'])) {
            $this->verify_zarinpal_payment();
        }
    }

    // ========================================
    // 🚀 درخواست پرداخت از زرین‌پال
    // ========================================
    private function init_zarinpal_payment($installment_id) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'user_installments';
        
        $installment = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table_name WHERE id = %d",
            $installment_id
        ));
        
        if (!$installment || $installment->status === 'paid') {
            wp_die('قسط یافت نشد یا قبلاً پرداخت شده است.');
        }
        
        $user = get_userdata($installment->user_id);
        if (!$user) {
            wp_die('کاربر یافت نشد.');
        }
        
        // تبدیل مبلغ تومان به ریال (x10)
        $amount_rial = $installment->amount * 10;
        
        // URL بازگشت
        $callback_url = add_query_arg(array(
            'uim_callback' => '1',
            'installment_id' => $installment_id
        ), home_url());
        
        // 📡 درخواست به API زرین‌پال
        $api_url = ZARINPAL_SANDBOX ? 
            'https://sandbox.zarinpal.com/pg/v4/payment/request.json' : 
            'https://api.zarinpal.com/pg/v4/payment/request.json';
        
        $data = array(
            'merchant_id' => ZARINPAL_MERCHANT,
            'amount' => $amount_rial,
            'callback_url' => $callback_url,
            'description' => 'پرداخت قسط: ' . $installment->title,
            'metadata' => array(
                'email' => $user->user_email,
                'mobile' => get_user_meta($user->ID, 'mobile', true)
            )
        );
        
        $response = wp_remote_post($api_url, array(
            'headers' => array('Content-Type' => 'application/json'),
            'body' => json_encode($data),
            'timeout' => 30
        ));
        
        if (is_wp_error($response)) {
            wp_die('خطا در اتصال به درگاه پرداخت: ' . $response->get_error_message());
        }
        
        $result = json_decode(wp_remote_retrieve_body($response), true);
        
        error_log('ZarinPal Request: ' . print_r($result, true));
        
        if (isset($result['data']['code']) && $result['data']['code'] == 100) {
            $authority = $result['data']['authority'];
            
            // ذخیره Authority در دیتابیس
            $wpdb->update(
                $table_name,
                array('zarinpal_authority' => $authority),
                array('id' => $installment_id),
                array('%s'),
                array('%d')
            );
            
            // هدایت به درگاه زرین‌پال
            $payment_url = ZARINPAL_SANDBOX ?
                'https://sandbox.zarinpal.com/pg/StartPay/' . $authority :
                'https://www.zarinpal.com/pg/StartPay/' . $authority;
            
            wp_redirect($payment_url);
            exit;
        } else {
            $error_msg = isset($result['errors']['message']) ? $result['errors']['message'] : 'خطای نامشخص';
            wp_die('خطا در ایجاد درخواست پرداخت: ' . $error_msg);
        }
    }
    
    // ========================================
    // ✅ تایید پرداخت زرین‌پال
    // ========================================
    private function verify_zarinpal_payment() {
        $authority = sanitize_text_field($_GET['Authority']);
        $status = sanitize_text_field($_GET['Status']);
        
        if ($status !== 'OK') {
            wp_redirect(add_query_arg('payment', 'failed', home_url()));
            exit;
        }
        
        global $wpdb;
        $table_name = $wpdb->prefix . 'user_installments';
        
        $installment = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table_name WHERE zarinpal_authority = %s",
            $authority
        ));
        
        if (!$installment) {
            wp_die('اطلاعات پرداخت یافت نشد.');
        }
        
        // تبدیل تومان به ریال
        $amount_rial = $installment->amount * 10;
        
        // 📡 تایید پرداخت
        $api_url = ZARINPAL_SANDBOX ?
            'https://sandbox.zarinpal.com/pg/v4/payment/verify.json' :
            'https://api.zarinpal.com/pg/v4/payment/verify.json';
        
        $data = array(
            'merchant_id' => ZARINPAL_MERCHANT,
            'authority' => $authority,
            'amount' => $amount_rial
        );
        
        $response = wp_remote_post($api_url, array(
            'headers' => array('Content-Type' => 'application/json'),
            'body' => json_encode($data),
            'timeout' => 30
        ));
        
        if (is_wp_error($response)) {
            wp_die('خطا در تایید پرداخت: ' . $response->get_error_message());
        }
        
        $result = json_decode(wp_remote_retrieve_body($response), true);
        
        error_log('ZarinPal Verify: ' . print_r($result, true));
        
        if (isset($result['data']['code']) && ($result['data']['code'] == 100 || $result['data']['code'] == 101)) {
            $ref_id = $result['data']['ref_id'];
            
            // ثبت پرداخت موفق
            $wpdb->update(
                $table_name,
                array(
                    'status' => 'paid',
                    'zarinpal_ref_id' => $ref_id,
                    'payment_info' => 'پرداخت آنلاین زرین‌پال - کد پیگیری: ' . $ref_id,
                    'paid_at' => current_time('mysql')
                ),
                array('id' => $installment->id),
                array('%s', '%s', '%s', '%s'),
                array('%d')
            );
            
            // 📱 ارسال اطلاعیه (ایمیل + پیامک)
            $user = get_userdata($installment->user_id);
            if ($user && $user->user_email) {
                // دریافت شماره موبایل
                $mobile = get_user_meta($installment->user_id, 'mobile', true);
                if (empty($mobile)) {
                    $mobile = get_user_meta($installment->user_id, 'billing_phone', true);
                }
                if (empty($mobile)) {
                    $mobile = get_user_meta($installment->user_id, 'phone', true);
                }
                
                // ارسال ایمیل + پیامک
                $this->send_notification(
                    $user->user_email, 
                    $installment->title, 
                    $installment->amount, 
                    $installment->due_date, 
                    'paid',
                    $mobile  // 📱 اضافه شد
                );
            }
            
            wp_redirect(add_query_arg(array(
                'payment' => 'success',
                'ref_id' => $ref_id
            ), home_url()));
            exit;
        } else {
            wp_redirect(add_query_arg('payment', 'failed', home_url()));
            exit;
        }
    }
    
    // ========================================
    // 📧 ارسال اطلاعیه
    // ========================================
    private function send_notification($email, $title, $amount, $due_date, $type, $mobile = null) {
        // محاسبه تاریخ شمسی
        $jalali_date = $this->gregorian_to_jalali($due_date);
        
        error_log("UIM: send_notification called - Type: $type, Email: $email, Mobile: " . ($mobile ?: 'EMPTY'));
        
        // ✉️ ایمیل
        if ($type === 'new') {
            $subject = '🔔 قسط جدید ثبت شد';
            $message = "سلام،\n\n";
            $message .= "قسط جدیدی با مشخصات زیر برای شما ثبت شد:\n\n";
            $message .= "📝 عنوان: $title\n";
            $message .= "💰 مبلغ: " . number_format($amount, 0) . " تومان\n";
            $message .= "📅 تاریخ سررسید: $jalali_date\n\n";
            $message .= "لطفاً برای پرداخت به پنل کاربری خود مراجعه کنید.\n";
            
            $sms_text = "قسط جدید: $title\nمبلغ: " . number_format($amount, 0) . " تومان\nسررسید: $jalali_date\nبرای پرداخت به پنل مراجعه کنید.";
            
        } elseif ($type === 'paid') {
            $subject = '✅ پرداخت قسط موفق بود';
            $message = "سلام،\n\n";
            $message .= "پرداخت قسط با مشخصات زیر با موفقیت انجام شد:\n\n";
            $message .= "📝 عنوان: $title\n";
            $message .= "💰 مبلغ: " . number_format($amount, 0) . " تومان\n";
            $message .= "✓ وضعیت: پرداخت شده\n\n";
            $message .= "با تشکر از همکاری شما.\n";
            
            $sms_text = "پرداخت موفق\n$title\nمبلغ: " . number_format($amount, 0) . " تومان\nبا تشکر از شما.";
            
        } elseif ($type === 'reminder') {
            $subject = '⏰ یادآوری: یک روز تا سررسید قسط شما باقی مانده';
            $message = "سلام،\n\n";
            $message .= "یک روز تا تاریخ سررسید قسط شما باقی مانده است.\n\n";
            $message .= "📝 عنوان: $title\n";
            $message .= "💰 مبلغ: " . number_format($amount, 0) . " تومان\n";
            $message .= "📅 تاریخ سررسید: $jalali_date\n\n";
            $message .= "🔗 برای پرداخت آنلاین به پنل کاربری خود مراجعه کنید:\n";
            $message .= home_url() . "\n\n";
            $message .= "پُر رُزی باشید. 🌸\n";
            
            $sms_text = "یادآوری: یک روز تا سررسید قسط شما!\n$title\nمبلغ: " . number_format($amount, 0) . " تومان\nتاریخ: $jalali_date\nپُر رُزی باشید.";
        }
        
        // ارسال ایمیل
        $email_sent = wp_mail($email, $subject, $message);
        error_log("UIM: Email sent to $email - Result: " . ($email_sent ? 'SUCCESS' : 'FAILED') . " - Type: $type - Title: $title");
        
        // 📱 ارسال پیامک
        if ($mobile && !empty($mobile)) {
            error_log("UIM: Attempting SMS to $mobile");
            $sms_result = $this->send_sms($mobile, $sms_text, $type);
            error_log("UIM: SMS result: " . ($sms_result ? 'SUCCESS' : 'FAILED'));
        } else {
            error_log("UIM: SMS not sent - Mobile number is empty for email: $email");
        }
    }
    
    // ========================================
    // 📱 ارسال پیامک با کاوه‌نگار
    // ========================================
    private function send_sms($mobile, $message, $type = 'reminder') {
        // بارگذاری SDK
        if (!$this->load_kavenegar_sdk()) {
            error_log('UIM: Cannot send SMS - SDK not loaded');
            return false;
        }
        
        // چک کردن وجود کلاس
        if (!class_exists('Kavenegar\KavenegarApi')) {
            error_log('UIM: Kavenegar\KavenegarApi class not found');
            return false;
        }
        
        try {
            // تمیز کردن شماره موبایل
            $mobile = $this->normalize_mobile($mobile);
            
            if (!$mobile) {
                error_log('UIM: Invalid mobile number format');
                return false;
            }
            
            // ایجاد نمونه API
            $api = new \Kavenegar\KavenegarApi(KAVENEGAR_API_KEY);
            
            // لاگ شروع ارسال
            error_log("UIM: Attempting to send SMS to $mobile");
            error_log("UIM: Sender: " . KAVENEGAR_SENDER);
            error_log("UIM: Message length: " . mb_strlen($message, 'UTF-8') . " chars");
            
            // ارسال پیامک ساده
            $result = $api->Send(
                KAVENEGAR_SENDER,  // شماره فرستنده
                $mobile,            // شماره گیرنده
                $message            // متن پیام
            );
            
            if ($result && is_array($result) && count($result) > 0) {
                $messageid = isset($result[0]->messageid) ? $result[0]->messageid : 'N/A';
                $status = isset($result[0]->status) ? $result[0]->status : 'N/A';
                $statustext = isset($result[0]->statustext) ? $result[0]->statustext : 'N/A';
                
                error_log("UIM: SMS sent successfully");
                error_log("UIM: MessageID: $messageid");
                error_log("UIM: Status: $status ($statustext)");
                error_log("UIM: Recipient: $mobile");
                
                return true;
            } else {
                error_log('UIM: SMS API returned empty or invalid result');
                return false;
            }
            
        } catch (\Kavenegar\Exceptions\ApiException $e) {
            error_log('UIM: Kavenegar API Error: ' . $e->errorMessage());
            error_log('UIM: Error Code: ' . $e->getCode());
            return false;
        } catch (\Kavenegar\Exceptions\HttpException $e) {
            error_log('UIM: Kavenegar HTTP Error: ' . $e->errorMessage());
            error_log('UIM: Error Code: ' . $e->getCode());
            return false;
        } catch (\Exception $e) {
            error_log('UIM: General SMS Error: ' . $e->getMessage());
            error_log('UIM: Error Code: ' . $e->getCode());
            return false;
        }
        
        return false;
    }
    
    // ========================================
    // 📱 نرمال‌سازی شماره موبایل
    // ========================================
    private function normalize_mobile($mobile) {
        // حذف فاصله‌ها و کاراکترهای اضافی
        $mobile = preg_replace('/[^0-9]/', '', $mobile);
        
        // اگر با 98 شروع میشه
        if (substr($mobile, 0, 2) === '98') {
            return '0' . substr($mobile, 2);
        }
        
        // اگر با +98 شروع میشه
        if (substr($mobile, 0, 3) === '+98') {
            return '0' . substr($mobile, 3);
        }
        
        // اگر با 0 شروع میشه و 11 رقمه
        if (substr($mobile, 0, 1) === '0' && strlen($mobile) === 11) {
            return $mobile;
        }
        
        // اگر 10 رقمه و با 9 شروع میشه
        if (substr($mobile, 0, 1) === '9' && strlen($mobile) === 10) {
            return '0' . $mobile;
        }
        
        return false;
    }

    // ========================================
    // 🔔 ارسال یادآوری‌های روزانه
    // ========================================
    public function send_daily_reminders() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'user_installments';
        
        // تاریخ فردا
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        
        error_log("UIM: Daily reminder check started - Tomorrow: $tomorrow");
        
        // پیدا کردن اقساط پرداخت نشده که فردا سررسید دارند
        $installments = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $table_name 
             WHERE status = 'pending' 
             AND due_date = %s",
            $tomorrow
        ));
        
        if (empty($installments)) {
            error_log("UIM: No installments due tomorrow");
            return;
        }
        
        error_log("UIM: Found " . count($installments) . " installments due tomorrow");
        
        foreach ($installments as $installment) {
            $user = get_userdata($installment->user_id);
            
            if (!$user || !$user->user_email) {
                error_log("UIM: User not found or no email - User ID: " . $installment->user_id);
                continue;
            }
            
            // دریافت شماره موبایل از متا
            $mobile = get_user_meta($installment->user_id, 'mobile', true);
            
            // اگر موبایل وجود نداشت، از فیلدهای دیگر استفاده کن
            if (empty($mobile)) {
                $mobile = get_user_meta($installment->user_id, 'billing_phone', true); // WooCommerce
            }
            if (empty($mobile)) {
                $mobile = get_user_meta($installment->user_id, 'phone', true);
            }
            
            // ارسال ایمیل و پیامک
            $this->send_notification(
                $user->user_email,
                $installment->title,
                $installment->amount,
                $installment->due_date,
                'reminder',
                $mobile
            );
            
            error_log("UIM: Reminder sent to " . $user->user_email . " (Mobile: " . ($mobile ?: 'N/A') . ") for installment #" . $installment->id);
        }
        
        error_log("UIM: Daily reminder check completed");
    }

    // ========================================
    // 📁 ساخت فایل‌های پیش‌فرض
    // ========================================
    private function create_default_assets() {
        if (!file_exists(UIM_PLUGIN_DIR . 'assets')) {
            mkdir(UIM_PLUGIN_DIR . 'assets', 0755, true);
        }
        
        // فایل JS (بدون datepicker - فقط jb-date-input)
        $js_content = file_get_contents(UIM_PLUGIN_DIR . 'assets/admin.js');
        if ($js_content === false || empty($js_content)) {
            $js_content = 'jQuery(document).ready(function($) {
    console.log("🚀 UIM Admin.js loaded");

    function gregorianToJalali(g_y, g_m, g_d) {
        var g_days_in_month = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        var j_days_in_month = [31, 31, 31, 31, 31, 31, 30, 30, 30, 30, 30, 29];
        
        g_y = parseInt(g_y);
        g_m = parseInt(g_m);
        g_d = parseInt(g_d);
        
        var gy = g_y - 1600;
        var gm = g_m - 1;
        var gd = g_d - 1;
        
        var g_day_no = 365 * gy + Math.floor((gy + 3) / 4) - Math.floor((gy + 99) / 100) + Math.floor((gy + 399) / 400);
        
        for (var i = 0; i < gm; ++i)
            g_day_no += g_days_in_month[i];
        if (gm > 1 && ((gy % 4 == 0 && gy % 100 != 0) || (gy % 400 == 0)))
            g_day_no++;
        g_day_no += gd;
        
        var j_day_no = g_day_no - 79;
        var j_np = Math.floor(j_day_no / 12053);
        j_day_no %= 12053;
        
        var jy = 979 + 33 * j_np + 4 * Math.floor(j_day_no / 1461);
        j_day_no %= 1461;
        
        if (j_day_no >= 366) {
            jy += Math.floor((j_day_no - 1) / 365);
            j_day_no = (j_day_no - 1) % 365;
        }
        
        var j = 0;
        for (var i = 0; i < 11 && j_day_no >= j_days_in_month[i]; ++i) {
            j_day_no -= j_days_in_month[i];
            j++;
        }
        var jm = j + 1;
        var jd = j_day_no + 1;
        
        return [jy, jm, jd];
    }

    function formatJalaliDate(jy, jm, jd) {
        return jy + "/" + String(jm).padStart(2, "0") + "/" + String(jd).padStart(2, "0");
    }

    function setupDateInput() {
        const dateInput = document.querySelector("jb-date-input[name=\'due_date\']");
        const displayDiv = document.getElementById("selected-date-display");
        
        if (dateInput && displayDiv) {
            function updateDateDisplay() {
                const value = dateInput.value;
                if (value) {
                    try {
                        const date = new Date(value);
                        const g_y = date.getFullYear();
                        const g_m = date.getMonth() + 1;
                        const g_d = date.getDate();
                        const [j_y, j_m, j_d] = gregorianToJalali(g_y, g_m, g_d);
                        const jalaliDate = formatJalaliDate(j_y, j_m, j_d);
                        
                        $("#jalali-date-text").text(jalaliDate);
                        displayDiv.style.display = "block";
                    } catch (e) {
                        console.error("Error converting date:", e);
                    }
                } else {
                    displayDiv.style.display = "none";
                }
            }

            dateInput.addEventListener("change", updateDateDisplay);
            dateInput.addEventListener("input", updateDateDisplay);
            
            if (dateInput.value) {
                updateDateDisplay();
            }
        }
    }

    setTimeout(setupDateInput, 100);

    $("#add-installment-form").on("submit", function(e) {
        e.preventDefault();
        
        const dateInput = document.querySelector("jb-date-input[name=\'due_date\']");
        const dueDate = dateInput ? dateInput.value : "";

        if (!dueDate) {
            alert("لطفاً تاریخ سررسید را انتخاب کنید");
            return;
        }

        var formData = new FormData(this);
        formData.append("action", "add_installment");
        formData.append("nonce", uimAjax.nonce);
        formData.append("due_date", dueDate);

        const submitBtn = $("#submit-installment");
        const originalText = submitBtn.html();
        submitBtn.html("<span class=\'dashicons dashicons-update dashicons-spin\'></span> در حال ارسال...").prop("disabled", true);

        $.ajax({
            url: uimAjax.ajax_url,
            type: "POST",
            data: formData,
            processData: false,
            contentType: false,
            success: function(response) {
                if (response.success) {
                    $("#uim-message")
                        .removeClass("error")
                        .addClass("success")
                        .html("✓ " + response.data.message)
                        .show();

                    document.getElementById("add-installment-form").reset();
                    if (dateInput) {
                        dateInput.value = "";
                        document.getElementById("selected-date-display").style.display = "none";
                    }

                    setTimeout(() => location.reload(), 1500);
                } else {
                    $("#uim-message")
                        .removeClass("success")
                        .addClass("error")
                        .html("✗ خطا: " + response.data)
                        .show();
                }
            },
            error: function(xhr, status, error) {
                $("#uim-message")
                    .removeClass("success")
                    .addClass("error")
                    .html("✗ خطای ارتباط با سرور")
                    .show();
            },
            complete: function() {
                submitBtn.html(originalText).prop("disabled", false);
            }
        });
    });

    $(".delete-installment").on("click", function(e) {
        e.preventDefault();
        if (!confirm("آیا از حذف این قسط اطمینان دارید؟")) return;
        
        var id = $(this).data("id");
        var $row = $(this).closest("tr");
        
        $.ajax({
            url: uimAjax.ajax_url,
            type: "POST",
            data: {
                action: "delete_installment",
                nonce: uimAjax.nonce,
                id: id
            },
            success: function(response) {
                if (response.success) {
                    $row.fadeOut(300, function() {
                        $(this).remove();
                    });
                } else {
                    alert("خطا: " + response.data);
                }
            }
        });
    });

    var currentInstallmentId = null;
    
    $(".mark-paid").on("click", function() {
        currentInstallmentId = $(this).data("id");
        $("#payment-info-modal").fadeIn();
        $("#payment-info-text").focus();
    });
    
    $("#cancel-payment-info").on("click", function() {
        $("#payment-info-modal").fadeOut();
        $("#payment-info-text").val("");
    });
    
    $("#save-payment-info").on("click", function() {
        var paymentInfo = $("#payment-info-text").val();
        
        $.ajax({
            url: uimAjax.ajax_url,
            type: "POST",
            data: {
                action: "mark_as_paid",
                nonce: uimAjax.nonce,
                id: currentInstallmentId,
                payment_info: paymentInfo
            },
            success: function(response) {
                if (response.success) {
                    alert("✓ " + response.data);
                    location.reload();
                } else {
                    alert("✗ خطا: " + response.data);
                }
            }
        });
        
        $("#payment-info-modal").fadeOut();
    });
});';
            
            file_put_contents(UIM_PLUGIN_DIR . 'assets/admin.js', $js_content);
        }
        
        // فایل CSS
        $css_content = '#uim-admin-page {
    direction: rtl;
    text-align: right;
}

.uim-form-container {
    background: #fff;
    padding: 20px;
    margin: 20px 0;
    border: 1px solid #ccc;
    border-radius: 4px;
    box-shadow: 0 2px 4px rgba(0,0,0,0.05);
}

.uim-installments-list {
    margin-top: 30px;
}

#uim-message {
    padding: 12px 15px;
    margin: 15px 0;
    border-radius: 4px;
    font-weight: bold;
}

#uim-message.success {
    background: #d4edda;
    border: 1px solid #c3e6cb;
    color: #155724;
}

#uim-message.error {
    background: #f8d7da;
    border: 1px solid #f5c6cb;
    color: #721c24;
}

.dashicons {
    vertical-align: middle;
    margin-top: -2px;
}

.dashicons-spin {
    animation: rotation 1s infinite linear;
}

@keyframes rotation {
    from { transform: rotate(0deg); }
    to { transform: rotate(359deg); }
}

.delete-installment {
    color: #a00;
}

.delete-installment:hover {
    color: #dc3232;
}

#payment-info-modal {
    font-family: inherit;
}

.wp-list-table tbody tr:hover {
    background: #f0f8ff;
}';
        
        file_put_contents(UIM_PLUGIN_DIR . 'assets/admin.css', $css_content);
        
        error_log('UIM: Default assets created');
    }
}

// شروع افزونه
User_Installments_Manager::get_instance();