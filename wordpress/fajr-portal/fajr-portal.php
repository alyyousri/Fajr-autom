<?php
/**
 * Plugin Name:       Fajr Student Portal
 * Description:       ربط موقع فجر بـ Odoo و Moodle: فورم التسجيل، بوابة الطالب، ومدفوعات Stripe (WooCommerce و Fluent Forms).
 * Version:           1.17.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Fajr Center
 * Update URI:        https://github.com/alyyousri/Fajr-autom
 * Text Domain:       fajr-portal
 *
 * الإضافة بتجمع السنيبتات التلاتة (التسجيل، البوابة، المدفوعات) في مكان واحد، وبتتحدث لوحدها من إصدارات GitHub.
 * الإعدادات والأسرار زي ما هي في wp-config.php (FAJR_WEBHOOK_SECRET و FAJR_PORTAL_SECRET وغيرهم).
 *
 * ملفات includes/registration.php و portal.php و payments.php بتتنسخ وقت البناء (tools/build_plugin.py)
 * من wordpress/wpcode-snippet.php و portal-snippet.php و payments-snippet.php، فالتعديل بيكون هناك بس.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('FAJR_PORTAL_VERSION', '1.17.0');
define('FAJR_PORTAL_FILE', __FILE__);
define('FAJR_PORTAL_BASENAME', plugin_basename(__FILE__));

require_once __DIR__ . '/includes/updater.php';
// التقويم الأكاديمي: أسماء دواله مختلفة عن سنيبت التقويم القديم، فبيتحمل دايمًا (ولو السنيبت شغال بيسيب له الشورت كود)
require_once __DIR__ . '/includes/calendar.php';
// نتائج الطلاب بالكود: البحث بيروح من المتصفح لخدمة Fajr-autom، مش لسيرفر الموقع (1.17.0)
require_once __DIR__ . '/includes/results.php';

/**
 * السنيبتات القديمة لسه شغالة؟ (دالة مميزة من كل سنيبت). لو أي واحد شغال، الإضافة ماتحملش حاجة
 * عشان مايحصلش تعريف نفس الدوال مرتين، وبتظهر رسالة للأدمن.
 */
function fajr_plugin_active_snippets() {
    $markers = array(
        'fajr_send_to_webhook'  => 'التسجيل (Fluent Forms → Odoo)',
        'fajr_portal_shortcode' => 'بوابة الطالب',
        'fajr_pay_send_order'   => 'المدفوعات',
    );
    $active = array();
    foreach ($markers as $function => $label) {
        if (function_exists($function)) {
            $active[] = $label;
        }
    }
    return $active;
}

function fajr_plugin_modules() {
    return array('registration', 'portal', 'payments');
}

function fajr_plugin_boot() {
    $active = fajr_plugin_active_snippets();
    if ($active) {
        $GLOBALS['fajr_plugin_blocked_by'] = $active;
        return false;
    }
    foreach (fajr_plugin_modules() as $module) {
        require_once __DIR__ . '/includes/' . $module . '.php';
    }
    $GLOBALS['fajr_plugin_loaded'] = true;
    return true;
}
// بعد ما Code Snippets و WPCode يشغّلوا السنيبتات (بيشتغلوا بدري في plugins_loaded)
add_action('plugins_loaded', 'fajr_plugin_boot', 100);

/** الأسرار الناقصة في wp-config.php (الإضافة شغالة بس مش هتقدر تكلم الخدمة من غيرها) */
function fajr_plugin_missing_secrets() {
    $missing = array();
    foreach (array('FAJR_WEBHOOK_SECRET', 'FAJR_PORTAL_SECRET') as $name) {
        if (!defined($name) || constant($name) === '') {
            $missing[] = $name;
        }
    }
    return $missing;
}

function fajr_plugin_admin_notices() {
    if (!current_user_can('activate_plugins')) {
        return;
    }
    if (!empty($GLOBALS['fajr_plugin_blocked_by'])) {
        echo '<div class="notice notice-warning"><p><strong>Fajr Student Portal:</strong> '
            . 'الإضافة متوقفة لأن السنيبتات القديمة لسه شغالة: '
            . esc_html(implode('، ', $GLOBALS['fajr_plugin_blocked_by']))
            . '. اقفل السنيبتات دي من Code Snippets والإضافة هتشتغل مكانها تلقائيًا.</p></div>';
        return;
    }
    if (!empty($GLOBALS['fajr_plugin_loaded'])) {
        $missing = fajr_plugin_missing_secrets();
        if ($missing) {
            echo '<div class="notice notice-error"><p><strong>Fajr Student Portal:</strong> '
                . 'ناقص في wp-config.php: <code>' . implode('</code>, <code>', array_map('esc_html', $missing)) . '</code>. '
                . 'من غيرها التسجيل أو البوابة أو المدفوعات مش هتوصل للخدمة.</p></div>';
        }
    }
}
add_action('admin_notices', 'fajr_plugin_admin_notices');
