<?php
/**
 * WPCode Snippet: بوابة الطالب (المرحلة 1 - عرض فقط)
 *
 * الشورت كود [fajr_student_portal] بيعرض للطالب اللي عامل تسجيل دخول: بياناته ودراسته ونتايجه وفواتيره من Odoo،
 * وكورساته الأون لاين من Moodle.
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

// كود الطالب المحفوظ على حساب ووردبريس. بيتحفظ من رد الخدمة بس (أول دخول للبوابة، أو عند التسجيل في الفورم)،
// والطالب مايقدرش يغيّره. من بعدها البوابة والمدفوعات بتعرف الطالب بالكود ده.
if (!defined('FAJR_STUDENT_CODE_META')) {
    define('FAJR_STUDENT_CODE_META', 'fajr_student_code');
}
if (!function_exists('fajr_student_code_of')) {
    function fajr_student_code_of($user_id) {
        return $user_id ? trim((string) get_user_meta((int) $user_id, FAJR_STUDENT_CODE_META, true)) : '';
    }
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
        'studies'      => 'My studies',
        'no_studies'   => 'No course registrations yet.',
        'course'       => 'Course',
        'batch'        => 'Group',
        'dates'        => 'Dates',
        'timing'       => 'Time',
        'invoices'     => 'My invoices',
        'no_invoices'  => 'No invoices.',
        'number'       => 'Invoice',
        'date'         => 'Date',
        'total'        => 'Total',
        'due'          => 'Still due',
        'state'        => 'Status',
        'paid'         => 'Paid',
        'in_payment'   => 'Payment in progress',
        'not_paid'     => 'Not paid',
        'refund'       => 'Refund',
        'total_due'    => 'Total still due',
        'upcoming'     => 'Upcoming fees',
        'item'         => 'Item',
        'amount'       => 'Amount',
        'due_date'     => 'Due date',
        'courses'      => 'My online courses',
        'no_courses'   => 'You are not enrolled in any online course yet.',
        'progress'     => 'Progress',
        'completed'    => 'Completed',
        'results'      => 'My results',
        'no_results'   => 'No results yet.',
        'grade'        => 'Grade (%)',
        'result'       => 'Result',
        'pass'         => 'Passed',
        'fail'         => 'Not passed',
        'continuous'   => 'Continuing',
        'next_course'  => 'Can move to the next level',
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
function fajr_portal_token($secret, $email, $user_id, $ttl, $now = null, $code = '') {
    $payload = array(
        'e' => strtolower(trim((string) $email)),
        'u' => (int) $user_id,
        'x' => (int) (($now === null ? time() : $now) + $ttl),
        'n' => fajr_portal_b64(random_bytes(9)),
    );
    if (trim((string) $code) !== '') {
        $payload['c'] = trim((string) $code);
    }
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
    $saved_code = fajr_student_code_of($user->ID);
    $token = fajr_portal_token($secret, $user->user_email, $user->ID, FAJR_PORTAL_TOKEN_TTL, null, $saved_code);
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
    // أول دخول: الخدمة لقت الطالب بالإيميل، فنحفظ كوده على الحساب (ولو الكود اتغير في Odoo بنحدّثه)
    if ($data['status'] === 'ok' && !empty($data['student']['code']) && is_string($data['student']['code'])) {
        $found = sanitize_text_field($data['student']['code']);
        if ($found !== $saved_code) {
            update_user_meta($user->ID, FAJR_STUDENT_CODE_META, $found);
        }
    }
    if ($code === 403) {
        fajr_portal_log('FORBIDDEN (403): FAJR_PORTAL_SECRET differs from PORTAL_SECRET on the server, or the server clock is off');
    } elseif ($code >= 500) {
        fajr_portal_log('Server error (HTTP ' . $code . '): ' . $data['status']);
    }
    return $data;
}

function fajr_portal_val($row, $key) {
    return (is_array($row) && isset($row[$key]) && is_scalar($row[$key])) ? (string) $row[$key] : '';
}

function fajr_portal_money($amount, $currency) {
    if ($amount === null || !is_numeric($amount)) {
        return '';
    }
    return trim(number_format((float) $amount, 2) . ' ' . $currency);
}

/** جدول بعنوان؛ كل القيم بتتعمل لها escape هنا */
function fajr_portal_table($title_key, $empty_key, $header_keys, $rows) {
    $out = '<h3>' . esc_html(fajr_portal_text($title_key)) . '</h3>';
    if (empty($rows)) {
        return $out . '<p>' . esc_html(fajr_portal_text($empty_key)) . '</p>';
    }
    $out .= '<table class="fajr-portal-' . esc_attr($title_key) . '"><thead><tr>';
    foreach ($header_keys as $key) {
        $out .= '<th>' . esc_html(fajr_portal_text($key)) . '</th>';
    }
    $out .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $out .= '<tr>';
        foreach ($row as $cell) {
            $out .= '<td>' . esc_html($cell) . '</td>';
        }
        $out .= '</tr>';
    }
    return $out . '</tbody></table>';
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
        $rows = array();
        foreach (array('name' => 'name', 'code' => 'code', 'category' => 'group') as $field => $label) {
            if (!empty($student[$field])) {
                $rows[] = array(fajr_portal_text($label), $student[$field]);
            }
        }
        $out .= '<h3>' . esc_html(fajr_portal_text('profile')) . '</h3><table class="fajr-portal-profile">';
        foreach ($rows as $row) {
            $out .= '<tr><th>' . esc_html($row[0]) . '</th><td>' . esc_html($row[1]) . '</td></tr>';
        }
        $out .= '</table>';
    }

    // كل قسم = null معناه مصدره ماردش (مش "مفيش بيانات")، فمابنعرضش عنوانه أصلًا
    if (isset($data['enrollments']) && is_array($data['enrollments'])) {
        $rows = array();
        foreach ($data['enrollments'] as $e) {
            $dates = trim(fajr_portal_val($e, 'start_date') . ' - ' . fajr_portal_val($e, 'end_date'), ' -');
            $rows[] = array(fajr_portal_val($e, 'course'), fajr_portal_val($e, 'batch'), $dates, fajr_portal_val($e, 'timing'));
        }
        $out .= fajr_portal_table('studies', 'no_studies', array('course', 'batch', 'dates', 'timing'), $rows);
    }

    if (isset($data['results']) && is_array($data['results'])) {
        $rows = array();
        foreach ($data['results'] as $r) {
            $result = fajr_portal_val($r, 'result');
            if ($result !== '') {
                $result = fajr_portal_text($result);
                if (!empty($r['next_course'])) {
                    $result .= ' - ' . fajr_portal_text('next_course');
                }
            }
            $grade = (isset($r['grade']) && is_numeric($r['grade'])) ? rtrim(rtrim(number_format((float) $r['grade'], 2), '0'), '.') . '%' : '';
            $rows[] = array(fajr_portal_val($r, 'course'), fajr_portal_val($r, 'date'), $grade, $result);
        }
        $out .= fajr_portal_table('results', 'no_results', array('course', 'date', 'grade', 'result'), $rows);
    }

    if (isset($data['invoices']) && is_array($data['invoices'])) {
        $rows = array();
        $due_by_currency = array();
        foreach ($data['invoices'] as $inv) {
            $currency = fajr_portal_val($inv, 'currency');
            $state = !empty($inv['refund']) ? 'refund' : fajr_portal_val($inv, 'payment_state');
            $rows[] = array(
                fajr_portal_val($inv, 'number'),
                fajr_portal_val($inv, 'date'),
                fajr_portal_money(isset($inv['total']) ? $inv['total'] : null, $currency),
                fajr_portal_money(isset($inv['due']) ? $inv['due'] : null, $currency),
                $state !== '' ? fajr_portal_text($state) : '',
            );
            if (empty($inv['refund']) && isset($inv['due']) && is_numeric($inv['due']) && $inv['due'] > 0) {
                $due_by_currency[$currency] = (isset($due_by_currency[$currency]) ? $due_by_currency[$currency] : 0) + $inv['due'];
            }
        }
        $out .= fajr_portal_table('invoices', 'no_invoices', array('number', 'date', 'total', 'due', 'state'), $rows);
        foreach ($due_by_currency as $currency => $amount) {
            $out .= '<p class="fajr-portal-total"><strong>' . esc_html(fajr_portal_text('total_due')) . ':</strong> '
                . esc_html(fajr_portal_money($amount, $currency)) . '</p>';
        }
    }

    if (!empty($data['upcoming_fees']) && is_array($data['upcoming_fees'])) {
        $rows = array();
        foreach ($data['upcoming_fees'] as $fee) {
            $rows[] = array(
                fajr_portal_val($fee, 'item'),
                fajr_portal_money(isset($fee['amount']) ? $fee['amount'] : null, ''),
                fajr_portal_val($fee, 'due_date') !== '' ? fajr_portal_val($fee, 'due_date') : fajr_portal_val($fee, 'date'),
            );
        }
        $out .= fajr_portal_table('upcoming', 'no_invoices', array('item', 'amount', 'due_date'), $rows);
    }

    // طلاب الأون سايت غالبًا مالهمش حساب Moodle: مابنعرضش القسم لو فاضي
    if (!empty($data['moodle_courses']) && is_array($data['moodle_courses'])) {
        $out .= '<h3>' . esc_html(fajr_portal_text('courses')) . '</h3><ul class="fajr-portal-courses">';
        foreach ($data['moodle_courses'] as $course) {
            $line = esc_html(fajr_portal_val($course, 'name'));
            if (!empty($course['completed'])) {
                $line .= ' - ' . esc_html(fajr_portal_text('completed'));
            } elseif (isset($course['progress']) && is_numeric($course['progress'])) {
                $line .= ' - ' . esc_html(fajr_portal_text('progress')) . ': ' . (int) $course['progress'] . '%';
            }
            $out .= '<li>' . $line . '</li>';
        }
        $out .= '</ul>';
    }
    return $out . '</div>';
}
