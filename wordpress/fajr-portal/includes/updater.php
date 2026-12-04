<?php
/**
 * تحديث الإضافة تلقائيًا من إصدارات GitHub (Releases) للمستودع العام.
 *
 * ووردبريس (5.8+) بيسأل عن أي إضافة فيها "Update URI" بالفلتر update_plugins_{host}. بنقرأ آخر إصدار من
 * https://api.github.com/repos/alyyousri/Fajr-autom/releases/latest ولو رقمه أكبر من المتثبّت، ووردبريس
 * بيعرض "تحديث متاح" عادي (ولو التحديث التلقائي مفعّل للإضافة بيتحدث لوحده).
 * مابنقبلش أي ملف إلا لو من releases/download بتاع نفس المستودع. مفيش أي بيانات بتتبعت لـ GitHub.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('FAJR_PLUGIN_REPO')) {
    define('FAJR_PLUGIN_REPO', 'alyyousri/Fajr-autom');
}
define('FAJR_PLUGIN_RELEASE_CACHE', 'fajr_plugin_release');
define('FAJR_PLUGIN_ZIP_NAME', 'fajr-portal.zip');

/** رابط ملف الإصدار مقبول بس لو من إصدارات نفس المستودع */
function fajr_plugin_package_ok($url) {
    $prefix = 'https://github.com/' . FAJR_PLUGIN_REPO . '/releases/download/';
    return is_string($url) && strpos($url, $prefix) === 0 && substr($url, -4) === '.zip';
}

/** v1.2.0 → 1.2.0. أي حاجة مش رقم إصدار بترجع '' */
function fajr_plugin_clean_version($tag) {
    $tag = ltrim(trim((string) $tag), 'vV');
    return preg_match('/^\d+(\.\d+){0,3}$/', $tag) ? $tag : '';
}

/** بيحوّل رد GitHub لبيانات تحديث، أو null لو الإصدار ناقص أو مش موثوق */
function fajr_plugin_release_from_github($release) {
    if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease'])) {
        return null;
    }
    $version = fajr_plugin_clean_version(isset($release['tag_name']) ? $release['tag_name'] : '');
    if ($version === '') {
        return null;
    }
    $package = '';
    foreach ((isset($release['assets']) && is_array($release['assets'])) ? $release['assets'] : array() as $asset) {
        if (isset($asset['name'], $asset['browser_download_url']) && $asset['name'] === FAJR_PLUGIN_ZIP_NAME) {
            $package = $asset['browser_download_url'];
        }
    }
    if (!fajr_plugin_package_ok($package)) {
        return null;
    }
    return array(
        'version'   => $version,
        'package'   => $package,
        'url'       => isset($release['html_url']) ? (string) $release['html_url'] : 'https://github.com/' . FAJR_PLUGIN_REPO,
        'changelog' => isset($release['body']) ? (string) $release['body'] : '',
        'date'      => isset($release['published_at']) ? (string) $release['published_at'] : '',
    );
}

/** آخر إصدار (متخزن 6 ساعات، ولو GitHub مش متاح بنستنى ساعة قبل ما نسأل تاني) */
function fajr_plugin_latest_release($force = false) {
    $cached = $force ? false : get_site_transient(FAJR_PLUGIN_RELEASE_CACHE);
    if (is_array($cached)) {
        return empty($cached['version']) ? null : $cached;
    }
    $response = wp_remote_get('https://api.github.com/repos/' . FAJR_PLUGIN_REPO . '/releases/latest', array(
        'timeout' => 10,
        'headers' => array('Accept' => 'application/vnd.github+json', 'User-Agent' => 'fajr-portal-updater'),
    ));
    $release = null;
    if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
        $release = fajr_plugin_release_from_github(json_decode(wp_remote_retrieve_body($response), true));
    }
    set_site_transient(FAJR_PLUGIN_RELEASE_CACHE, $release ? $release : array('version' => ''),
        $release ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS);
    return $release;
}

/** فلتر ووردبريس لإضافات الـ Update URI اللي على github.com */
function fajr_plugin_update_check($update, $plugin_data, $plugin_file) {
    if ($plugin_file !== FAJR_PORTAL_BASENAME) {
        return $update;
    }
    $release = fajr_plugin_latest_release();
    if (!$release) {
        return $update;
    }
    return array(
        'id'           => 'https://github.com/' . FAJR_PLUGIN_REPO,
        'slug'         => dirname(FAJR_PORTAL_BASENAME),
        'version'      => $release['version'],
        'url'          => $release['url'],
        'package'      => $release['package'],
        'requires_php' => '7.4',
    );
}
add_filter('update_plugins_github.com', 'fajr_plugin_update_check', 10, 3);

/** نافذة "عرض التفاصيل": رقم الإصدار والتغييرات من وصف الإصدار في GitHub */
function fajr_plugin_info($result, $action, $args) {
    if ($action !== 'plugin_information' || !isset($args->slug) || $args->slug !== dirname(FAJR_PORTAL_BASENAME)) {
        return $result;
    }
    $release = fajr_plugin_latest_release();
    $changelog = $release ? $release['changelog'] : '';
    return (object) array(
        'name'          => 'Fajr Student Portal',
        'slug'          => dirname(FAJR_PORTAL_BASENAME),
        'version'       => $release ? $release['version'] : FAJR_PORTAL_VERSION,
        'author'        => 'Fajr Center',
        'homepage'      => 'https://github.com/' . FAJR_PLUGIN_REPO,
        'requires_php'  => '7.4',
        'last_updated'  => $release ? $release['date'] : '',
        'download_link' => $release ? $release['package'] : '',
        'sections'      => array(
            'changelog' => $changelog !== '' ? nl2br(esc_html($changelog)) : 'لا توجد ملاحظات لهذا الإصدار.',
        ),
    );
}
add_filter('plugins_api', 'fajr_plugin_info', 20, 3);

/** رابط "البحث عن تحديث الآن" في صف الإضافة */
function fajr_plugin_action_links($links) {
    $url = wp_nonce_url(admin_url('plugins.php?fajr_plugin_check=1'), 'fajr_plugin_check');
    $links[] = '<a href="' . esc_url($url) . '">البحث عن تحديث الآن</a>';
    return $links;
}
add_filter('plugin_action_links_' . FAJR_PORTAL_BASENAME, 'fajr_plugin_action_links');

function fajr_plugin_check_now() {
    if (empty($_GET['fajr_plugin_check']) || !current_user_can('update_plugins')) {
        return;
    }
    check_admin_referer('fajr_plugin_check');
    fajr_plugin_latest_release(true);
    delete_site_transient('update_plugins');
    wp_update_plugins();
    wp_safe_redirect(admin_url('plugins.php?fajr_plugin_checked=1'));
    exit;
}
add_action('admin_init', 'fajr_plugin_check_now');

function fajr_plugin_checked_notice() {
    if (empty($_GET['fajr_plugin_checked']) || !current_user_can('update_plugins')) {
        return;
    }
    $release = fajr_plugin_latest_release();
    if ($release && version_compare($release['version'], FAJR_PORTAL_VERSION, '>')) {
        $text = 'يوجد إصدار جديد ' . $release['version'] . '، اضغط "تحديث الآن" تحت الإضافة.';
    } else {
        $text = 'Fajr Student Portal محدّثة (الإصدار ' . FAJR_PORTAL_VERSION . ').';
    }
    echo '<div class="notice notice-info is-dismissible"><p>' . esc_html($text) . '</p></div>';
}
add_action('admin_notices', 'fajr_plugin_checked_notice');

/** بعد أي تحديث نمسح الكاش عشان مايفضلش يعرض نفس التحديث */
function fajr_plugin_after_upgrade($upgrader, $options) {
    if (isset($options['type']) && $options['type'] === 'plugin') {
        delete_site_transient(FAJR_PLUGIN_RELEASE_CACHE);
    }
}
add_action('upgrader_process_complete', 'fajr_plugin_after_upgrade', 10, 2);
