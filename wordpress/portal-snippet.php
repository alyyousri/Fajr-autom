<?php
/**
 * WPCode Snippet: بوابة الطالب (المرحلة 1 - عرض فقط)
 *
 * الشورت كود [fajr_student_portal] بيعرض للطالب اللي عامل تسجيل دخول بياناته من Odoo وكورساته من Moodle.
 * ووردبريس مافيهوش أي بيانات دخول لـ Odoo أو Moodle: بيبعت لخدمة Fajr-autom (من السيرفر، مش من المتصفح)
 * توكن موقّع قصير العمر فيه إيميل المستخدم الحالي، والخدمة هي اللي بتجيب البيانات.
 *
 * نوع الـ Snippet في WPCode: PHP Snippet (سنيبت منفصل عن سنيبت الـ webhook).
 */

// ===== إعدادات أساسية =====
if (!defined('FAJR_PORTAL_API_URL')) {
    define('FAJR_PORTAL_API_URL', 'https://fajr-autom.onrender.com/portal/me');
}
// إلزامي: نفس قيمة PORTAL_SECRET على السيرفر (مختلفة عن FAJR_WEBHOOK_SECRET).
// حروف إنجليزية وأرقام فقط، 32 حرف أو أكتر. الأفضل تتعرف في wp-config.php مش هنا.
if (!defined('FAJR_PORTAL_SECRET')) {
    define('FAJR_PORTAL_SECRET', '');
}
// مدة صلاحية التوكن بالثواني (السيرفر بيرفض أي توكن أطول من 300 ثانية)
if (!defined('FAJR_PORTAL_TOKEN_TTL')) {
    define('FAJR_PORTAL_TOKEN_TTL', 120);
}

add_shortcode('fajr_student_portal', 'fajr_portal_shortcode');

function fajr_portal_log($message) {
    error_log('[Fajr Portal] ' . $message);
}

/** النصوص الظاهرة للطالب - عدّلها أو ترجمها هنا */
function fajr_portal_text($key) {
    $texts = array(
        'login'        => 'Please log in to see your student portal.',
        'login_link'   => 'Log in',
        'not_linked'   => 'We could not find a student record for your email address yet. If you have registered, please contact us at info@fajr.com.',
        'ambiguous'    => 'Your email address is linked to more than one student record. Please contact us at info@fajr.com so we can fix it.',
        'error'        => 'The student portal is not available right now. Please try again later.',
        'partial'      => 'Some information could not be loaded right now and may be missing.',
        'profile'      => 'My details',
        'name'         => 'Name',
        'code'         => 'Student code',
        'group'        => 'Group',
        'courses'      => 'My courses',
        'no_courses'   => 'You are not enrolled in any online course yet.',
        'progress'     => 'Progress',
        'completed'    => 'Completed',
    );
    return isset($texts[$key]) ? $texts[$key] : $key;
}

function fajr_portal_b64($raw) {
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/**
 * نفس خوارزمية portal_tokens.py:
 *   body = base64url(json)   signature = base64url(HMAC-SHA256(body, HMAC-SHA256("fajr-portal-v1", secret)))
 */
function fajr_portal_token($secret, $email, $user_id, $ttl, $now = null) {
    $payload = array(
        'e' => strtolower(trim((string) $email)),
        'u' => (int) $user_id,
        'x' => (int) (($now === null ? time() : $now) + $ttl),
        'n' => fajr_portal_b64(random_bytes(9)),
    );
    $body = fajr_portal_b64(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $key = hash_hmac('sha256', 'fajr-portal-v1', $secret, true);
    return $body . '.' . fajr_portal_b64(hash_hmac('sha256', $body, $key, true));
}

/** بيرجع array('status' => ..., ...) من الخدمة، أو status=error لو فيه مشكلة */
function fajr_portal_fetch(WP_User $user) {
    $secret = FAJR_PORTAL_SECRET;
    if ($secret === '' || !preg_match('/^[A-Za-z0-9_\-]{32,}$/', $secret)) {
        fajr_portal_log('FAJR_PORTAL_SECRET is empty or not 32+ English letters/digits - portal disabled');
        return array('status' => 'error');
    }
    $token = fajr_portal_token($secret, $user->user_email, $user->ID, FAJR_PORTAL_TOKEN_TTL);
    $response = wp_remote_get(FAJR_PORTAL_API_URL, array(
        'timeout' => 15,
        'headers' => array('X-Portal-Token' => $token, 'Accept' => 'application/json'),
    ));
    if (is_wp_error($response)) {
        fajr_portal_log('Request failed: ' . $response->get_error_message());
        return array('status' => 'error');
    }
    $code = wp_remote_retrieve_response_code($response);
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($data) || !isset($data['status'])) {
        fajr_portal_log('Unexpected response (HTTP ' . $code . ')');
        return array('status' => 'error');
    }
    if ($code === 403) {
        fajr_portal_log('FORBIDDEN (403): FAJR_PORTAL_SECRET differs from PORTAL_SECRET on the server, or the server clock is off');
    } elseif ($code >= 500) {
        fajr_portal_log('Server error (HTTP ' . $code . '): ' . $data['status']);
    }
    return $data;
}

function fajr_portal_shortcode() {
    // صفحة فيها بيانات شخصية: مانخليش إضافات الكاش تحفظها
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    if (!is_user_logged_in()) {
        return '<div class="fajr-portal"><p>' . esc_html(fajr_portal_text('login')) . ' <a href="'
            . esc_url(wp_login_url(get_permalink())) . '">' . esc_html(fajr_portal_text('login_link')) . '</a></p></div>';
    }

    $data = fajr_portal_fetch(wp_get_current_user());
    $status = $data['status'];
    if ($status === 'not_linked' || $status === 'ambiguous') {
        return '<div class="fajr-portal"><p>' . esc_html(fajr_portal_text($status)) . '</p></div>';
    }
    if ($status !== 'ok') {
        return '<div class="fajr-portal"><p>' . esc_html(fajr_portal_text('error')) . '</p></div>';
    }

    $out = '<div class="fajr-portal">';
    if (!empty($data['unavailable'])) {
        $out .= '<p class="fajr-portal-notice">' . esc_html(fajr_portal_text('partial')) . '</p>';
    }

    if (!empty($data['student']) && is_array($data['student'])) {
        $student = $data['student'];
        $out .= '<h3>' . esc_html(fajr_portal_text('profile')) . '</h3><table class="fajr-portal-profile">';
        foreach (array('name', 'code', 'category') as $field) {
            if (!empty($student[$field])) {
                $label = $field === 'category' ? 'group' : $field;
                $out .= '<tr><th>' . esc_html(fajr_portal_text($label)) . '</th><td>' . esc_html($student[$field]) . '</td></tr>';
            }
        }
        $out .= '</table>';
    }

    // courses = null معناه Moodle ماردش (مش "مفيش كورسات")
    if (isset($data['courses']) && is_array($data['courses'])) {
        $out .= '<h3>' . esc_html(fajr_portal_text('courses')) . '</h3>';
        if (empty($data['courses'])) {
            $out .= '<p>' . esc_html(fajr_portal_text('no_courses')) . '</p>';
        } else {
            $out .= '<ul class="fajr-portal-courses">';
            foreach ($data['courses'] as $course) {
                $line = esc_html(isset($course['name']) ? $course['name'] : '');
                if (!empty($course['completed'])) {
                    $line .= ' - ' . esc_html(fajr_portal_text('completed'));
                } elseif (isset($course['progress']) && is_numeric($course['progress'])) {
                    $line .= ' - ' . esc_html(fajr_portal_text('progress')) . ': ' . (int) $course['progress'] . '%';
                }
                $out .= '<li>' . $line . '</li>';
            }
            $out .= '</ul>';
        }
    }
    return $out . '</div>';
}
