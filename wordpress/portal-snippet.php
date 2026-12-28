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
// موقع Moodle لطلاب الأونلاين (زر "Online classroom" وروابط الكورسات)
if (!defined('FAJR_MOODLE_URL')) {
    define('FAJR_MOODLE_URL', 'https://learn.fajr.com');
}
// رابط "طلب الخدمات" في البوابة. لو فاضي الزر بيظهر "Coming soon" ومش بيفتح حاجة
if (!defined('FAJR_SERVICES_URL')) {
    define('FAJR_SERVICES_URL', '');
}
// صور رمزية خاصة بيك (رابط الصورة من Media Library). لو فاضية بتتعرض صورة رمادية جاهزة حسب الجنس في Odoo
if (!defined('FAJR_PORTAL_AVATAR_MALE')) {
    define('FAJR_PORTAL_AVATAR_MALE', '');
}
if (!defined('FAJR_PORTAL_AVATAR_FEMALE')) {
    define('FAJR_PORTAL_AVATAR_FEMALE', '');
}
// الدرجة العظمى في Odoo (op.student.grade): لو اتحددت (مثلا 200) الدرجة بتظهر "155.5 / 200"، ولو 0 بتظهر الرقم بس
if (!defined('FAJR_PORTAL_GRADE_MAX')) {
    define('FAJR_PORTAL_GRADE_MAX', 0);
}
// اتجاه الصفحة: 'ltr' للنصوص الإنجليزية، و 'rtl' لو ترجمت النصوص في fajr_portal_text() للعربي
if (!defined('FAJR_PORTAL_DIR')) {
    define('FAJR_PORTAL_DIR', 'ltr');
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

// أكواد طلاب اتربطت بالحساب بكود تأكيد على إيميل الطالب (ولي أمر لأطفال بإيميلات تانية). بتتحفظ من رد الخدمة بس
if (!defined('FAJR_LINKED_CODES_META')) {
    define('FAJR_LINKED_CODES_META', 'fajr_linked_codes');
}
function fajr_linked_codes_of($user_id) {
    $codes = $user_id ? get_user_meta((int) $user_id, FAJR_LINKED_CODES_META, true) : array();
    return is_array($codes) ? array_values(array_filter(array_map('strval', $codes))) : array();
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
        'not_linked'   => 'We could not find a student record for this email address. This usually means your website account uses a different email from the one you registered with at Fajr. If you are a parent, add your child below with their student code (it is in the welcome email). Otherwise please contact us at info@fajr.com with your name and student code.',
        'add_student'  => '+ Add a student',
        'link_title'   => 'Add a student to your account',
        'link_help'    => 'Enter the student number: the digits at the end of the student code (for example 037699), or the full code. We will then confirm that this student is yours: with a 6-digit code sent to the student\'s email, or with a detail from the student\'s file at Fajr.',
        'link_code'    => 'Student number or code',
        'link_send'    => 'Continue',
        'no_access'    => 'I cannot open this email',
        'verify_mobile'     => 'Enter the mobile number registered for this student at Fajr.',
        'verify_birth_date' => 'Enter the student\'s date of birth as registered at Fajr (day/month/year).',
        'verify_passport'   => 'Enter the student\'s passport number as registered at Fajr.',
        'verify_label' => 'Your answer',
        'wrong_detail' => 'This does not match the student\'s file. Tries left: %d.',
        'approval_help' => 'We could not confirm this student automatically. Write the student\'s full name and send a request: our team will check it and add the student to your account.',
        'approval_name' => 'Student\'s full name',
        'approval_send' => 'Send request',
        'request_sent' => 'Your request was sent. We will email you when the student is added.',
        'request_pending' => 'You already have a request waiting for this student. Our team will review it soon.',
        'too_many_requests' => 'You have too many requests waiting. Please wait for our team to review them.',
        'otp_help'     => 'We sent a 6-digit code to %s. Enter it here (valid for 15 minutes). Not there? Check the Spam / Junk folder, or wait two minutes and ask for a new code.',
        'otp_label'    => 'Confirmation code',
        'otp_confirm'  => 'Confirm',
        'cancel'       => 'Cancel',
        'linked_ok'    => 'The student was added to your account.',
        'already'      => 'This student is already on your account.',
        'not_found'    => 'We could not find this student code. Check it and try again.',
        'no_email'     => 'This student has no email address with us. Please contact info@fajr.com.',
        'bad_name'     => 'Please write the student\'s full name.',
        'cooldown'     => 'A code was sent a moment ago. Please wait two minutes before asking again.',
        'wrong_code'   => 'The code is not correct. Tries left: %d.',
        'expired'      => 'The code has expired. Please ask for a new one.',
        'too_many'     => 'Too many wrong tries. Please ask for a new code.',
        'link_error'   => 'Something went wrong. Please try again later.',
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
        'grade'        => 'Grade',
        'result'       => 'Result',
        'pass'         => 'Passed',
        'fail'         => 'Not passed',
        'continuous'   => 'Continuing',
        'next_course'  => 'Can move to the next level',
        'welcome'      => 'Welcome back',
        'portal'       => 'Student portal',
        'enrolled'     => 'Courses registered',
        'online'       => 'Online courses',
        'latest'       => 'Latest result',
        'nothing_due'  => 'Nothing due',
        'all_paid'     => 'All invoices are paid',
        'credit'       => 'Credit on your account',
        'credit_note'  => 'Paid, not yet applied to an invoice',
        'no_upcoming'  => 'No upcoming fees.',
        'not_started'  => 'Not started',
        'help'         => 'Questions about your data? Contact us at info@fajr.com',
        'pay_fees'     => 'Pay fees',
        'pay_now'      => 'Pay now',
        'services'     => 'Service requests',
        'moodle'       => 'Online classroom',
        'moodle_open'  => 'Open in Moodle',
        'moodle_note'  => 'These links open Moodle (learn.fajr.com) already logged in. If Moodle asks for a password, use your Moodle password: it is separate from this website.',
        'soon'         => 'Coming soon',
        'classes'      => 'My classes',
        'no_classes'   => 'You have no current classes.',
        'room'         => 'Class',
        'teacher'      => 'Teacher',
        'ongoing'      => 'Ongoing',
        'starts'       => 'Starts',
        'ends'         => 'Ends',
        'studies_all'  => 'Study history',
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
function fajr_portal_token($secret, $email, $user_id, $ttl, $now = null, $code = '', $linked = array(), $admin = false, $quick = false) {
    $payload = array(
        'e' => strtolower(trim((string) $email)),
        'u' => (int) $user_id,
        'x' => (int) (($now === null ? time() : $now) + $ttl),
        'n' => fajr_portal_b64(random_bytes(9)),
    );
    if (trim((string) $code) !== '') {
        $payload['c'] = trim((string) $code);
    }
    $linked = array_values(array_unique(array_filter(array_map('trim', array_map('strval', (array) $linked)))));
    if ($linked) {
        $payload['l'] = array_slice($linked, 0, 20);
    }
    if ($admin) {
        $payload['a'] = 1; // مدير (صفحة الإضافة في لوحة التحكم): الخدمة بترفض طلبات الإدارة من غيرها
    }
    if ($quick) {
        $payload['q'] = 1; // الدفع السريع من غير تسجيل دخول: بيقدر يسأل عن كود طالب بس
    }
    $body = fajr_portal_b64(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $key = hash_hmac('sha256', 'fajr-portal-v1', $secret, true);
    return $body . '.' . fajr_portal_b64(hash_hmac('sha256', $body, $key, true));
}

/** الأكواد اللي الحساب يقدر يشوفها بجانب إيميله: المحفوظ + المربوطة بكود تأكيد */
/**
 * الأكواد اللي بتتبعت للخدمة مع التوكن = الأبناء اللي اتربطوا بكود تأكيد بس.
 * كود الحساب المحفوظ (fajr_student_code) مابيتبعتش: ده دايمًا طالب إيميله في Odoo هو إيميل الحساب، فبيظهر بالإيميل.
 * لو كان بيتبعت، الطالب كان بيفضل مربوط بالحساب حتى بعد ما الموظف يصلّح إيميله في Odoo (حصلت 2026-12-06).
 */
function fajr_portal_linked_for_token($user_id) {
    return fajr_linked_codes_of($user_id);
}

function fajr_portal_service_url($path) {
    return preg_replace('#/portal/me$#', '', FAJR_PORTAL_API_URL) . $path;
}

function fajr_portal_secret_ok() {
    if (FAJR_PORTAL_SECRET === '' || !preg_match('/^[A-Za-z0-9_\-]{32,}$/', FAJR_PORTAL_SECRET)) {
        fajr_portal_log('FAJR_PORTAL_SECRET is empty or not 32+ English letters/digits - portal disabled');
        return false;
    }
    return true;
}

/** طلب للخدمة بتوكن المستخدم. بيرجع array(HTTP code, JSON array) */
function fajr_portal_request(WP_User $user, $path, $body = null, $wanted = '') {
    $token = fajr_portal_token(FAJR_PORTAL_SECRET, $user->user_email, $user->ID, FAJR_PORTAL_TOKEN_TTL, null,
        $wanted !== '' ? $wanted : fajr_student_code_of($user->ID), fajr_portal_linked_for_token($user->ID));
    $args = array('timeout' => 15, 'headers' => array('X-Portal-Token' => $token, 'Accept' => 'application/json'));
    if ($body === null) {
        $response = wp_remote_get(fajr_portal_service_url($path), $args);
    } else {
        $args['headers']['Content-Type'] = 'application/json';
        $args['body'] = wp_json_encode($body);
        $response = wp_remote_post(fajr_portal_service_url($path), $args);
    }
    if (is_wp_error($response)) {
        fajr_portal_log('Request failed: ' . $response->get_error_message());
        return array(0, array('status' => 'error'));
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    $data = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($data) || !isset($data['status'])) {
        fajr_portal_log('Unexpected response (HTTP ' . $code . ')');
        return array($code, array('status' => 'error'));
    }
    if ($code === 403) {
        fajr_portal_log('FORBIDDEN (403): FAJR_PORTAL_SECRET differs from PORTAL_SECRET on the server, or the server clock is off');
    } elseif ($code >= 500) {
        fajr_portal_log('Server error (HTTP ' . $code . '): ' . $data['status']);
    }
    return array($code, $data);
}

/** طلب من صفحة الإدارة للخدمة (توكن عليه علامة المدير). لمستخدمي edit_users بس */
function fajr_portal_admin_call($path, $body) {
    $admin = wp_get_current_user();
    if (!current_user_can('edit_users') || !fajr_portal_secret_ok()) {
        return array(0, array('status' => 'error'));
    }
    $token = fajr_portal_token(FAJR_PORTAL_SECRET, $admin->user_email, $admin->ID, FAJR_PORTAL_TOKEN_TTL, null, '', array(), true);
    $response = wp_remote_post(fajr_portal_service_url($path), array('timeout' => 20, 'body' => wp_json_encode($body),
        'headers' => array('X-Portal-Token' => $token, 'Accept' => 'application/json', 'Content-Type' => 'application/json')));
    if (is_wp_error($response)) {
        fajr_portal_log('Admin request failed: ' . $response->get_error_message());
        return array(0, array('status' => 'error'));
    }
    $data = json_decode(wp_remote_retrieve_body($response), true);
    return array((int) wp_remote_retrieve_response_code($response), is_array($data) && isset($data['status']) ? $data : array('status' => 'error'));
}

/** حساب ووردبريس بالإيميل، ولو مش موجود بيتعمل ويوصله رابط تعيين كلمة المرور. بيرجع (user_id, اتعمل دلوقتي؟) */
function fajr_portal_account_for_email($email) {
    $user = get_user_by('email', $email);
    if ($user) {
        return array((int) $user->ID, false);
    }
    $login = sanitize_user($email, true);
    for ($i = 2; username_exists($login); $i++) {
        $login = sanitize_user($email, true) . '-' . $i;
    }
    $user_id = wp_insert_user(array('user_login' => $login, 'user_email' => $email, 'display_name' => $login,
        'user_pass' => wp_generate_password(32, true, true), 'role' => get_option('default_role', 'subscriber')));
    if (is_wp_error($user_id)) {
        fajr_portal_log('Admin: WordPress account NOT created (' . $user_id->get_error_code() . ')');
        return array(0, false);
    }
    wp_new_user_notification($user_id, null, 'user');
    return array((int) $user_id, true);
}

/** بيرجع array('status' => ..., ...) من الخدمة، أو status=error لو فيه مشكلة. $wanted = كود الطالب المطلوب عرضه */
function fajr_portal_fetch(WP_User $user, $wanted = '') {
    if (!fajr_portal_secret_ok()) {
        return array('status' => 'error');
    }
    list($http, $data) = fajr_portal_request($user, '/portal/me', null, $wanted);
    if ($data['status'] === 'ok') {
        fajr_portal_remember_students($user->ID, isset($data['students']) ? $data['students'] : array());
    }
    return $data;
}

/**
 * بعد كل رد: نحفظ قائمة الطلاب (للفورمات) وكود الطالب الأساسي. الأساسي بيتحفظ أول مرة، أو لو ماعادش ضمن القائمة.
 */
function fajr_portal_remember_students($user_id, $students) {
    $list = array();
    foreach ((array) $students as $st) {
        if (is_array($st) && !empty($st['code']) && is_string($st['code'])) {
            $list[] = array(
                'code'   => sanitize_text_field($st['code']),
                'name'   => isset($st['name']) && is_string($st['name']) ? sanitize_text_field($st['name']) : '',
                'gender' => isset($st['gender']) && is_string($st['gender']) ? sanitize_key($st['gender']) : '',
                // فرع الطالب الحالي في Odoo (الاختيار الأول في فورم الدفع)
                'branch' => isset($st['branch']) && is_string($st['branch']) ? strtoupper(sanitize_key($st['branch'])) : '',
            );
        }
    }
    update_user_meta($user_id, 'fajr_students', $list);
    update_user_meta($user_id, 'fajr_students_at', time());
    $codes = wp_list_pluck($list, 'code');
    $saved = fajr_student_code_of($user_id);
    if ($codes && ($saved === '' || !in_array($saved, $codes, true))) {
        update_user_meta($user_id, FAJR_STUDENT_CODE_META, $codes[0]);
    }
}

/** طلاب الحساب (كود/اسم) من الكاش، ولو قديم أكتر من ساعة أو فاضي بنحدّثه من الخدمة */
function fajr_portal_students_of(WP_User $user) {
    $list = get_user_meta($user->ID, 'fajr_students', true);
    $at = (int) get_user_meta($user->ID, 'fajr_students_at', true);
    if (!is_array($list) || !$list || time() - $at > HOUR_IN_SECONDS) {
        fajr_portal_fetch($user);
        $list = get_user_meta($user->ID, 'fajr_students', true);
    }
    return is_array($list) ? $list : array();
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

/** الألوان والتنسيق - كلها جوه .fjp عشان ماتأثرش على باقي الموقع. غيّر --fjp-accent للون الموقع */
function fajr_portal_css() {
    // ألوان الصفحة الرئيسية فقط: الكحلي والأحمر والفاتح (#EBECF2 / #FCFCFC) والأبيض، والدرجات الخفيفة مشتقة منهم
    return '<style>
.fjp{--fjp-navy:#252A51;--fjp-red:#BA343A;--fjp-light:#EBECF2;--fjp-bg:#FCFCFC;--fjp-card:#fff;
--fjp-muted:rgba(37,42,81,.68);--fjp-line:rgba(37,42,81,.12);--fjp-shadow:0 6px 24px rgba(37,42,81,.07);
color:var(--fjp-navy);background:var(--fjp-bg);border-radius:24px;padding:22px;max-width:1100px;margin:0 auto;
font-family:Tajawal,sans-serif;font-size:15px;line-height:1.55;box-sizing:border-box}
.fjp *{box-sizing:border-box}
.fjp a{color:inherit}
/* الترحيب */
.fjp-hero{display:flex;align-items:center;gap:18px;flex-wrap:wrap;background:var(--fjp-navy);color:#fff;border-radius:20px;
padding:24px 26px;margin-bottom:18px;border-bottom:4px solid var(--fjp-red);box-shadow:var(--fjp-shadow)}
.fjp-avatar{width:76px;height:76px;border-radius:50%;background:var(--fjp-light);border:3px solid #fff;overflow:hidden;flex:none}
.fjp-avatar img,.fjp-avatar svg{width:100%;height:100%;object-fit:cover;display:block}
.fjp-hero small{display:block;opacity:.8;font-size:13px}
.fjp-hero h2{margin:2px 0 8px;font-size:24px;line-height:1.25;color:#fff;font-weight:700}
.fjp-chip{display:inline-block;background:rgba(255,255,255,.14);border-radius:999px;padding:3px 12px;font-size:13px;
margin-block:2px;margin-inline-end:6px}
.fjp-chip b{font-weight:600;unicode-bidi:isolate;direction:ltr}
.fjp-actions{margin-inline-start:auto;display:flex;flex-wrap:wrap;gap:10px}
.fjp-pay{display:inline-flex;align-items:center;gap:8px;background:var(--fjp-red);color:#fff!important;
border:1px solid var(--fjp-red);border-radius:999px;padding:10px 22px;font-weight:700;font-size:15px;text-decoration:none;white-space:nowrap}
.fjp-pay svg{width:18px;height:18px;flex:none}
.fjp-pay:hover,.fjp-pay:focus{background:#fff;color:var(--fjp-red)!important}
.fjp-pay.is-alt{background:transparent;border-color:rgba(255,255,255,.6)}
.fjp-pay.is-alt:hover,.fjp-pay.is-alt:focus{background:rgba(255,255,255,.14);color:#fff!important}
.fjp-pay.is-soon{opacity:.8;cursor:default}
.fjp-pay small{font-size:11px;font-weight:600;background:rgba(255,255,255,.18);border-radius:999px;padding:1px 8px}
/* المربعات */
.fjp-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:18px}
.fjp-tile{background:var(--fjp-card);border:1px solid var(--fjp-line);border-radius:18px;padding:16px 18px;box-shadow:var(--fjp-shadow);
border-top:4px solid var(--fjp-navy)}
.fjp-tile span{display:block;color:var(--fjp-muted);font-size:13px}
.fjp-tile strong{display:block;font-size:24px;margin-top:4px;line-height:1.2;font-weight:700;color:var(--fjp-navy)}
.fjp-tile em{display:block;font-style:normal;font-size:13px;color:var(--fjp-muted);margin-top:2px}
.fjp-tile.is-bad{border-top-color:var(--fjp-red)} .fjp-tile.is-bad strong{color:var(--fjp-red)}
.fjp-tile-link{display:inline-block;margin-top:8px;color:var(--fjp-red)!important;font-weight:700;font-size:14px;text-decoration:none}
.fjp-tile-link:hover{text-decoration:underline}
.fjp-tile .fjp-tile-link span{display:inline;color:inherit;font-size:inherit}
/* كل قسم صندوق مستقل، ومحتواه بيتمرر جواه */
.fjp-sections{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,480px),1fr));grid-auto-flow:dense;gap:18px;align-items:stretch}
.fjp-card{background:var(--fjp-card);border:1px solid var(--fjp-line);border-radius:20px;padding:18px 20px 14px;margin-bottom:18px;
box-shadow:var(--fjp-shadow);min-width:0}
.fjp-sections .fjp-card{margin-bottom:0}
.fjp-card.is-wide{grid-column:1/-1}
.fjp-card h3{display:flex;align-items:center;gap:10px;margin:0 0 12px;font-size:18px;font-weight:700;color:var(--fjp-navy)}
.fjp-card h3::before{content:"";width:4px;height:20px;border-radius:4px;background:var(--fjp-red);flex:none}
.fjp-count{background:var(--fjp-light);color:var(--fjp-navy);border-radius:999px;padding:1px 10px;font-size:12px;font-weight:700}
.fjp-scroll{max-height:360px;overflow:auto;overscroll-behavior:contain;margin-inline:-6px;padding-inline:6px;
scrollbar-width:thin;scrollbar-color:var(--fjp-navy) var(--fjp-light)}
.fjp-scroll::-webkit-scrollbar{width:8px;height:8px}
.fjp-scroll::-webkit-scrollbar-track{background:var(--fjp-light);border-radius:8px}
.fjp-scroll::-webkit-scrollbar-thumb{background:var(--fjp-navy);border-radius:8px}
.fjp-empty{color:var(--fjp-muted);margin:0}
/* الجداول */
.fjp-table{width:100%;border-collapse:separate;border-spacing:0;font-size:14px;margin:0}
.fjp-table th{text-align:start;color:var(--fjp-navy);font-weight:700;font-size:12px;letter-spacing:.02em;padding:9px 12px;border:0;
background:var(--fjp-light);position:sticky;top:0;z-index:1}
.fjp-table th:first-child{border-start-start-radius:10px;border-end-start-radius:10px}
.fjp-table th:last-child{border-start-end-radius:10px;border-end-end-radius:10px}
.fjp-table td{padding:11px 12px;border-bottom:1px solid var(--fjp-line);vertical-align:top;background:none;color:var(--fjp-navy)}
.fjp-table tr:last-child td{border-bottom:0}
.fjp-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.fjp-table td,.fjp-class strong,.fjp-class dd,.fjp-tile em,.fjp-courses span{unicode-bidi:plaintext}
.fjp[dir=ltr] .fjp-table td,.fjp[dir=ltr] .fjp-class strong,.fjp[dir=ltr] .fjp-class dd,.fjp[dir=ltr] .fjp-tile em{text-align:left}
.fjp[dir=rtl] .fjp-table td,.fjp[dir=rtl] .fjp-class strong,.fjp[dir=rtl] .fjp-class dd,.fjp[dir=rtl] .fjp-tile em{text-align:right}
/* الحالات: كحلي = تمام، أحمر = محتاج انتباه، إطار = معلومة */
.fjp-badge{display:inline-block;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:700;white-space:nowrap;border:1px solid transparent}
.fjp-ok{background:var(--fjp-navy);color:#fff} .fjp-bad{background:var(--fjp-red);color:#fff}
.fjp-warn{background:#fff;color:var(--fjp-red);border-color:var(--fjp-red)} .fjp-info{background:var(--fjp-light);color:var(--fjp-navy)}
.fjp-note{display:block;color:var(--fjp-navy);font-size:12px;margin-top:3px;font-weight:600}
/* كورسات الأون لاين */
.fjp-courses{list-style:none;margin:0;padding:0;display:grid;gap:12px}
.fjp-courses li{margin:0}
.fjp-courses .fjp-row{display:flex;justify-content:space-between;gap:10px;font-size:14px;margin-bottom:6px}
.fjp-bar{height:8px;border-radius:999px;background:var(--fjp-light);overflow:hidden}
.fjp-bar i{display:block;height:100%;background:var(--fjp-red);border-radius:999px}
.fjp-total{margin:12px 0 0;text-align:end;font-size:14px}
/* حصصي */
.fjp-classes{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px}
.fjp-class{border:1px solid var(--fjp-line);border-inline-start:5px solid var(--fjp-red);border-radius:14px;padding:14px 16px;background:#fff}
.fjp-class-top{display:flex;justify-content:space-between;align-items:flex-start;gap:8px;margin-bottom:10px}
.fjp-class-top strong{font-size:17px;line-height:1.3}
.fjp-time{display:flex;align-items:baseline;gap:6px;font-size:22px;font-weight:700;color:var(--fjp-navy);margin-bottom:8px}
.fjp-time small{font-size:12px;font-weight:500;color:var(--fjp-muted)}
.fjp-class dl{display:grid;grid-template-columns:auto 1fr;gap:4px 12px;margin:0;font-size:14px}
.fjp-class dt{color:var(--fjp-muted);margin:0} .fjp-class dd{margin:0;font-weight:500}
/* رسائل */
.fjp-notice{background:var(--fjp-light);color:var(--fjp-navy);border-inline-start:4px solid var(--fjp-red);border-radius:12px;
padding:10px 14px;margin-bottom:16px;font-size:14px}
.fjp-msg{background:var(--fjp-card);border:1px solid var(--fjp-line);border-radius:20px;padding:30px;text-align:center;box-shadow:var(--fjp-shadow)}
.fjp-msg a{display:inline-block;margin-top:8px;background:var(--fjp-red);color:#fff!important;border:1px solid var(--fjp-red);
border-radius:999px;padding:8px 24px;font-weight:700;text-decoration:none}
.fjp-msg a:hover{background:#fff;color:var(--fjp-red)!important}
.fjp-help{text-align:center;color:var(--fjp-muted);font-size:13px;margin:16px 0 0}
/* كبسولات الطلاب وإضافة طالب */
.fjp-chips{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px}
.fjp-chip-link{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--fjp-line);background:#fff;color:var(--fjp-navy)!important;
border-radius:999px;padding:6px 16px;font-weight:700;font-size:14px;text-decoration:none;line-height:1.3}
.fjp-chip-link:hover{border-color:var(--fjp-navy)}
.fjp-chip-link.is-active{background:var(--fjp-navy);border-color:var(--fjp-navy);color:#fff!important}
.fjp-chip-link.is-add{border-style:dashed;border-color:var(--fjp-red);color:var(--fjp-red)!important;font-weight:600}
.fjp-link form{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin:10px 0 0}
.fjp-link label{display:flex;flex-direction:column;gap:4px;font-size:13px;color:var(--fjp-muted);flex:1 1 220px}
.fjp-link input[type=text]{border:1px solid var(--fjp-line);border-radius:10px;padding:9px 12px;font-size:15px;color:var(--fjp-navy);background:#fff}
.fjp-link input[type=text]:focus{outline:2px solid var(--fjp-navy);outline-offset:1px}
.fjp-btn{background:var(--fjp-red);color:#fff;border:1px solid var(--fjp-red);border-radius:999px;padding:10px 22px;font-weight:700;
cursor:pointer;font-family:inherit}
.fjp-btn:hover{background:#fff;color:var(--fjp-red)} .fjp-btn.is-ghost{background:#fff;color:var(--fjp-navy);border-color:var(--fjp-line)}
.fjp-btn.is-ghost:hover{border-color:var(--fjp-navy)}
.fjp-flash{border-radius:12px;padding:10px 14px;margin-bottom:14px;font-size:14px}
.fjp-flash.is-ok{background:var(--fjp-light);color:var(--fjp-navy);border-inline-start:4px solid var(--fjp-navy)}
.fjp-flash.is-bad{background:#fff;color:var(--fjp-red);border:1px solid var(--fjp-red)}
@media (max-width:640px){
.fjp{padding:12px;border-radius:0}
.fjp-hero{padding:18px} .fjp-avatar{width:60px;height:60px}
.fjp-actions{margin-inline-start:0;gap:8px}
.fjp-pay{padding:6px 16px;font-size:13px;font-weight:600;gap:6px;background:transparent;
border-color:rgba(255,255,255,.6)}
.fjp-pay:hover,.fjp-pay:focus{background:rgba(255,255,255,.14);color:#fff!important}
.fjp-scroll{max-height:320px}
.fjp-table thead{display:none}
.fjp-table tr{display:block;border-bottom:1px solid var(--fjp-line);padding:8px 0}
.fjp-table tr:last-child{border-bottom:0}
.fjp-table td{display:flex;justify-content:space-between;gap:12px;border:0;padding:4px 0}
.fjp[dir=ltr] .fjp-table td{text-align:right} .fjp[dir=rtl] .fjp-table td{text-align:left}
.fjp-table td::before{content:attr(data-label);color:var(--fjp-muted);font-size:12px;text-align:start;flex:none}
.fjp-tiles{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.fjp-tile{padding:12px 14px} .fjp-tile strong{font-size:20px}
}
</style>';
}

function fajr_portal_badge($text, $tone) {
    return '<span class="fjp-badge fjp-' . esc_attr($tone) . '">' . esc_html($text) . '</span>';
}

/** كارت فيه جدول. $rows: كل خلية HTML جاهز (اتعمله escape قبل كده) */
function fajr_portal_card_table($title_key, $empty_key, $header_keys, $rows, $id = '') {
    $out = '<section class="fjp-card"' . ($id ? ' id="' . esc_attr($id) . '"' : '') . '><h3>'
        . esc_html(fajr_portal_text($title_key));
    if (!empty($rows)) {
        $out .= ' <span class="fjp-count">' . count($rows) . '</span>';
    }
    $out .= '</h3>';
    if (empty($rows)) {
        return $out . '<p class="fjp-empty">' . esc_html(fajr_portal_text($empty_key)) . '</p></section>';
    }
    $out .= '<div class="fjp-scroll" tabindex="0"><table class="fjp-table"><thead><tr>';
    foreach ($header_keys as $key) {
        $out .= '<th>' . esc_html(fajr_portal_text($key)) . '</th>';
    }
    $out .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $out .= '<tr>';
        foreach (array_values($row) as $i => $cell) {
            $label = isset($header_keys[$i]) ? fajr_portal_text($header_keys[$i]) : '';
            $out .= '<td data-label="' . esc_attr($label) . '"><div class="fjp-cell">' . $cell . '</div></td>';
        }
        $out .= '</tr>';
    }
    return $out . '</tbody></table></div></section>';
}

function fajr_portal_wrap($inner) {
    $dir = FAJR_PORTAL_DIR === 'rtl' ? 'rtl' : 'ltr';
    return fajr_portal_css() . '<div class="fjp fajr-portal" dir="' . $dir . '">' . $inner . '</div>';
}

function fajr_portal_message($text, $link_html = '') {
    return fajr_portal_wrap('<div class="fjp-msg"><p>' . esc_html($text) . $link_html . '</p></div>');
}

function fajr_portal_shortcode() {
    // صفحة فيها بيانات شخصية: مانخليش إضافات الكاش تحفظها
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    if (!is_user_logged_in()) {
        return fajr_portal_message(fajr_portal_text('login') . ' ', '<a href="' . esc_url(wp_login_url(get_permalink()))
            . '">' . esc_html(fajr_portal_text('login_link')) . '</a>');
    }

    $user = wp_get_current_user();
    $wanted = isset($_GET['fajr_student']) ? sanitize_text_field(wp_unslash($_GET['fajr_student'])) : '';
    $data = fajr_portal_fetch($user, $wanted);
    $status = $data['status'];
    $panel = fajr_portal_link_panel($user, $status !== 'ok');
    if ($status === 'not_linked' || $status === 'ambiguous') {
        // ولي أمر إيميله مش لطالب: يقدر يضيف أطفاله بالكود
        return fajr_portal_wrap('<div class="fjp-msg"><p>' . esc_html(fajr_portal_text($status)) . '</p></div>' . $panel);
    }
    if ($status !== 'ok') {
        return fajr_portal_message(fajr_portal_text('error'));
    }
    return fajr_portal_wrap(fajr_portal_chips($data) . $panel . fajr_portal_dashboard($data));
}

/** كبسولات الطلاب: المختار مفعّل، والباقي لينكات تغيّر الطالب، و"+ Add a student" */
function fajr_portal_chips($data) {
    $students = (isset($data['students']) && is_array($data['students'])) ? $data['students'] : array();
    $active = isset($data['student']['code']) ? (string) $data['student']['code'] : '';
    $base = remove_query_arg(array('fajr_student', 'fajr_link'));
    $out = '<nav class="fjp-chips" aria-label="Students">';
    foreach ($students as $st) {
        $code = fajr_portal_val($st, 'code');
        $name = fajr_portal_val($st, 'name') !== '' ? fajr_portal_val($st, 'name') : $code;
        $out .= $code === $active
            ? '<span class="fjp-chip-link is-active" aria-current="true">' . esc_html($name) . '</span>'
            : '<a class="fjp-chip-link" href="' . esc_url(add_query_arg('fajr_student', rawurlencode($code), $base)) . '">' . esc_html($name) . '</a>';
    }
    $out .= '<a class="fjp-chip-link is-add" href="' . esc_url(add_query_arg('fajr_link', '1', $base)) . '#fjp-link">'
        . esc_html(fajr_portal_text('add_student')) . '</a></nav>';
    return $out;
}

/** لوحة إضافة طالب: خانة الكود، ثم خانة كود التأكيد. بتظهر لما تتطلب أو لو فيه تحدي/رسالة */
function fajr_portal_link_panel(WP_User $user, $force = false) {
    $flash = get_user_meta($user->ID, 'fajr_link_flash', true);
    delete_user_meta($user->ID, 'fajr_link_flash');
    $pending = get_user_meta($user->ID, 'fajr_link_challenge', true);
    if (is_array($pending) && (int) $pending['expires'] < time()) {
        delete_user_meta($user->ID, 'fajr_link_challenge');
        $pending = null;
    }
    $approval = get_user_meta($user->ID, 'fajr_link_approval', true);
    if (is_array($approval) && (int) $approval['expires'] < time()) {
        delete_user_meta($user->ID, 'fajr_link_approval');
        $approval = null;
    }
    $show = $force || !empty($_GET['fajr_link']) || is_array($pending) || is_array($approval) || is_array($flash);
    $out = '';
    if (is_array($flash) && !empty($flash['message'])) {
        $out .= '<div class="fjp-flash ' . ($flash['ok'] ? 'is-ok' : 'is-bad') . '">' . esc_html($flash['message']) . '</div>';
    }
    if (!$show) {
        return $out;
    }
    $nonce = wp_nonce_field('fajr_link', 'fajr_link_nonce', true, false);
    $cancel = '<button class="fjp-btn is-ghost" type="submit" name="fajr_link_action" value="cancel" formnovalidate>'
        . esc_html(fajr_portal_text('cancel')) . '</button>';
    $out .= '<section class="fjp-card fjp-link" id="fjp-link"><h3>' . esc_html(fajr_portal_text('link_title')) . '</h3>';
    if (is_array($approval)) {
        // مفيش طريقة تأكيد تلقائية: الاسم (مكتوب مش معروض) + طلب للإدارة
        $out .= '<p class="fjp-empty">' . esc_html(fajr_portal_text('approval_help')) . '</p>'
            . '<form method="post">' . $nonce . '<input type="hidden" name="fajr_link_action" value="request">'
            . '<label>' . esc_html(fajr_portal_text('approval_name')) . '<input type="text" name="fajr_name" maxlength="80" '
            . 'minlength="3" required></label>'
            . '<button class="fjp-btn" type="submit">' . esc_html(fajr_portal_text('approval_send')) . '</button>' . $cancel . '</form>';
    } elseif (is_array($pending) && isset($pending['method']) && $pending['method'] !== 'email') {
        // معلومة من ملف الطالب يكتبها (النظام مابيعرضهاش)
        $method = in_array($pending['method'], array('mobile', 'birth_date', 'passport'), true) ? $pending['method'] : 'passport';
        $out .= '<p class="fjp-empty">' . esc_html(fajr_portal_text('verify_' . $method)) . '</p>'
            . '<form method="post">' . $nonce . '<input type="hidden" name="fajr_link_action" value="confirm">'
            . '<label>' . esc_html(fajr_portal_text('verify_label')) . '<input type="text" name="fajr_otp" maxlength="40" '
            . 'autocomplete="off" required' . ($method === 'birth_date' ? ' placeholder="DD/MM/YYYY"' : '')
            . ($method === 'mobile' ? ' inputmode="tel"' : '') . '></label>'
            . '<button class="fjp-btn" type="submit">' . esc_html(fajr_portal_text('otp_confirm')) . '</button>' . $cancel . '</form>';
    } elseif (is_array($pending)) {
        $out .= '<p class="fjp-empty">' . esc_html(sprintf(fajr_portal_text('otp_help'), $pending['hint'])) . '</p>'
            . '<form method="post">' . $nonce . '<input type="hidden" name="fajr_link_action" value="confirm">'
            . '<label>' . esc_html(fajr_portal_text('otp_label')) . '<input type="text" name="fajr_otp" inputmode="numeric" '
            . 'autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required></label>'
            . '<button class="fjp-btn" type="submit">' . esc_html(fajr_portal_text('otp_confirm')) . '</button>' . $cancel
            . '<button class="fjp-btn is-ghost" type="submit" name="fajr_link_action" value="other" formnovalidate>'
            . esc_html(fajr_portal_text('no_access')) . '</button></form>';
    } else {
        $out .= '<p class="fjp-empty">' . esc_html(fajr_portal_text('link_help')) . '</p>'
            . '<form method="post">' . $nonce . '<input type="hidden" name="fajr_link_action" value="start">'
            . '<label>' . esc_html(fajr_portal_text('link_code')) . '<input type="text" name="fajr_code" maxlength="80" '
            . 'placeholder="037699" required></label>'
            . '<button class="fjp-btn" type="submit">' . esc_html(fajr_portal_text('link_send')) . '</button></form>';
    }
    return $out . '</section>';
}

/** رد /portal/link/start -> حالة الحساب (تحدي، أو طلب موافقة) + رسالة. بيرجع array(flash, go_to) */
function fajr_portal_link_started(WP_User $user, $data, $typed) {
    $status = is_array($data) && isset($data['status']) ? $data['status'] : '';
    if (($status === 'sent' || $status === 'verify') && !empty($data['challenge'])) {
        update_user_meta($user->ID, 'fajr_link_challenge', array(
            'challenge' => (string) $data['challenge'],
            'hint'      => sanitize_text_field(isset($data['email_hint']) ? $data['email_hint'] : ''),
            'method'    => $status === 'sent' ? 'email' : sanitize_key(isset($data['method']) ? $data['method'] : ''),
            'typed'     => $typed,
            'expires'   => time() + 15 * MINUTE_IN_SECONDS,
        ));
        return array(null, '');
    }
    if ($status === 'needs_approval' && !empty($data['code']) && is_string($data['code'])) {
        delete_user_meta($user->ID, 'fajr_link_challenge');
        update_user_meta($user->ID, 'fajr_link_approval', array(
            'code' => sanitize_text_field($data['code']), 'typed' => $typed, 'expires' => time() + 30 * MINUTE_IN_SECONDS,
        ));
        return array(null, '');
    }
    if ($status === 'already') {
        return array(array('ok' => true, 'message' => fajr_portal_text('already')), isset($data['code']) ? (string) $data['code'] : '');
    }
    $keys = array('not_found' => 'not_found', 'cooldown' => 'cooldown');
    return array(array('ok' => false, 'message' => fajr_portal_text(isset($keys[$status]) ? $keys[$status] : 'link_error')), '');
}

/** معالجة فورم إضافة طالب (قبل عرض الصفحة عشان نقدر نعمل redirect) */
function fajr_portal_handle_link_post() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['fajr_link_action']) || !is_user_logged_in()) {
        return;
    }
    if (!isset($_POST['fajr_link_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['fajr_link_nonce'])), 'fajr_link')) {
        return;
    }
    $user = wp_get_current_user();
    $action = sanitize_key(wp_unslash($_POST['fajr_link_action']));
    $flash = null;
    $go_to = '';
    if ($action === 'cancel') {
        delete_user_meta($user->ID, 'fajr_link_challenge');
        delete_user_meta($user->ID, 'fajr_link_approval');
    } elseif ($action === 'start' && fajr_portal_secret_ok()) {
        $code = sanitize_text_field(wp_unslash(isset($_POST['fajr_code']) ? $_POST['fajr_code'] : ''));
        list($http, $data) = fajr_portal_request($user, '/portal/link/start', array('code' => $code));
        list($flash, $go_to) = fajr_portal_link_started($user, $data, $code);
    } elseif ($action === 'other' && fajr_portal_secret_ok()) {
        // الإيميل المسجل مش متاح: نتأكد بمعلومة من ملف الطالب، أو موافقة الإدارة
        $pending = get_user_meta($user->ID, 'fajr_link_challenge', true);
        $code = is_array($pending) && isset($pending['typed']) ? (string) $pending['typed'] : '';
        if ($code === '') {
            $flash = array('ok' => false, 'message' => fajr_portal_text('expired'));
        } else {
            list($http, $data) = fajr_portal_request($user, '/portal/link/start', array('code' => $code, 'mode' => 'other'));
            list($flash, $go_to) = fajr_portal_link_started($user, $data, $code);
        }
    } elseif ($action === 'request') {
        $approval = get_user_meta($user->ID, 'fajr_link_approval', true);
        $name = trim(sanitize_text_field(wp_unslash(isset($_POST['fajr_name']) ? $_POST['fajr_name'] : '')));
        if (!is_array($approval)) {
            $flash = array('ok' => false, 'message' => fajr_portal_text('expired'));
        } elseif (function_exists('mb_strlen') ? mb_strlen($name) < 3 : strlen($name) < 3) {
            $flash = array('ok' => false, 'message' => fajr_portal_text('bad_name'));
        } else {
            $result = fajr_link_request_add($user, $approval['code'], $approval['typed'], $name);
            delete_user_meta($user->ID, 'fajr_link_approval');
            $flash = array('ok' => $result === 'sent', 'message' => fajr_portal_text(
                $result === 'sent' ? 'request_sent' : ($result === 'duplicate' ? 'request_pending' : 'too_many_requests')));
        }
    } elseif ($action === 'confirm' && fajr_portal_secret_ok()) {
        $pending = get_user_meta($user->ID, 'fajr_link_challenge', true);
        $answer = trim((string) wp_unslash(isset($_POST['fajr_otp']) ? $_POST['fajr_otp'] : ''));
        $answer = function_exists('mb_substr') ? mb_substr($answer, 0, 40) : substr($answer, 0, 40);
        if (!is_array($pending)) {
            $flash = array('ok' => false, 'message' => fajr_portal_text('expired'));
        } else {
            $is_email = !isset($pending['method']) || $pending['method'] === 'email';
            list($http, $data) = fajr_portal_request($user, '/portal/link/confirm', array('challenge' => $pending['challenge'], 'otp' => $answer));
            if ($data['status'] === 'linked' && !empty($data['code']) && is_string($data['code'])) {
                $codes = fajr_linked_codes_of($user->ID);
                $codes[] = sanitize_text_field($data['code']);
                update_user_meta($user->ID, FAJR_LINKED_CODES_META, array_slice(array_values(array_unique($codes)), -20));
                delete_user_meta($user->ID, 'fajr_link_challenge');
                delete_user_meta($user->ID, 'fajr_students_at'); // الفورمات تحدّث قائمة الطلاب
                $flash = array('ok' => true, 'message' => fajr_portal_text('linked_ok'));
                $go_to = sanitize_text_field($data['code']);
            } elseif ($data['status'] === 'wrong_code') {
                $flash = array('ok' => false, 'message' => sprintf(fajr_portal_text($is_email ? 'wrong_code' : 'wrong_detail'), (int) $data['tries_left']));
            } elseif ($data['status'] === 'too_many_tries' && !$is_email && !empty($pending['typed'])) {
                // 3 إجابات غلط: مفيش تأكيد تلقائي تاني لنفس الطالب، فطلب للإدارة
                delete_user_meta($user->ID, 'fajr_link_challenge');
                list($http, $data) = fajr_portal_request($user, '/portal/link/start', array('code' => $pending['typed'], 'mode' => 'other'));
                list($flash, $go_to) = fajr_portal_link_started($user, $data, $pending['typed']);
            } else {
                delete_user_meta($user->ID, 'fajr_link_challenge');
                $flash = array('ok' => false, 'message' => fajr_portal_text($data['status'] === 'too_many_tries' ? 'too_many' : 'expired'));
            }
        }
    }
    if ($flash) {
        update_user_meta($user->ID, 'fajr_link_flash', $flash);
    }
    $url = remove_query_arg(array('fajr_link', 'fajr_student'));
    wp_safe_redirect(($go_to !== '' ? add_query_arg('fajr_student', rawurlencode($go_to), $url) : $url) . '#fjp-link');
    exit;
}
add_action('template_redirect', 'fajr_portal_handle_link_post', 5);

/** محتوى البوابة من رد الخدمة. كل قسم = null معناه مصدره ماردش، فمابنعرضهوش */
function fajr_portal_dashboard($data) {
    $out = '';
    if (!empty($data['unavailable'])) {
        $out .= '<div class="fjp-notice">' . esc_html(fajr_portal_text('partial')) . '</div>';
    }
    $student = (!empty($data['student']) && is_array($data['student'])) ? $data['student'] : array();
    $enrollments = (isset($data['enrollments']) && is_array($data['enrollments'])) ? $data['enrollments'] : null;
    $results = (isset($data['results']) && is_array($data['results'])) ? $data['results'] : null;
    $invoices = (isset($data['invoices']) && is_array($data['invoices'])) ? $data['invoices'] : null;
    $upcoming = (isset($data['upcoming_fees']) && is_array($data['upcoming_fees'])) ? $data['upcoming_fees'] : null;
    $courses = (isset($data['moodle_courses']) && is_array($data['moodle_courses'])) ? $data['moodle_courses'] : null;

    // ===== الترحيب =====
    $user = wp_get_current_user();
    $name = fajr_portal_val($student, 'name') !== '' ? fajr_portal_val($student, 'name') : $user->display_name;
    $out .= '<header class="fjp-hero"><div class="fjp-avatar" aria-hidden="true">'
        . fajr_portal_avatar(fajr_portal_val($student, 'gender')) . '</div><div>'
        . '<small>' . esc_html(fajr_portal_text('welcome')) . '</small><h2>' . esc_html($name) . '</h2>';
    if (fajr_portal_val($student, 'code') !== '') {
        $out .= '<span class="fjp-chip">' . esc_html(fajr_portal_text('code')) . ': <b>'
            . esc_html(fajr_portal_val($student, 'code')) . '</b></span>';
    }
    // التصنيف (category) مابيظهرش للطالب (قرار صاحب المشروع 2026-12-14)
    $out .= '</div>';
    $out .= '<div class="fjp-actions">';
    $pay_url = fajr_portal_payment_url();
    if ($pay_url !== '') {
        $out .= '<a class="fjp-pay" href="' . esc_url($pay_url) . '"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" '
            . 'stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="2.5" y="5" width="19" height="14" rx="2.5"/>'
            . '<path d="M2.5 10h19M6.5 15h4"/></svg> '
            . esc_html(fajr_portal_text('pay_fees')) . '</a>';
    }
    if (fajr_portal_is_online($student, $courses)) {
        $out .= '<a class="fjp-pay is-alt" href="' . esc_url(fajr_portal_moodle_link(fajr_portal_val($student, 'code'))) . '" target="_blank" rel="noopener" title="'
            . esc_attr(fajr_portal_text('moodle_note')) . '"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" '
            . 'stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="12" rx="2"/>'
            . '<path d="M2 20h20M9 9l2 2 4-4"/></svg> ' . esc_html(fajr_portal_text('moodle')) . '</a>';
    }
    $out .= fajr_portal_services_button() . '</div></header>';

    // ===== المبالغ المستحقة (لكل عملة) =====
    $due_by_currency = array();
    foreach ((array) $invoices as $inv) {
        if (empty($inv['refund']) && isset($inv['due']) && is_numeric($inv['due']) && $inv['due'] > 0) {
            $currency = fajr_portal_val($inv, 'currency');
            $due_by_currency[$currency] = (isset($due_by_currency[$currency]) ? $due_by_currency[$currency] : 0) + $inv['due'];
        }
    }

    // ===== المربعات =====
    $tiles = array();
    if ($enrollments !== null) {
        $tiles[] = array('', fajr_portal_text('enrolled'), (string) count($enrollments), '');
    }
    if ($courses !== null && count($courses) > 0) {
        $tiles[] = array('', fajr_portal_text('online'), (string) count($courses), '');
    }
    if ($results !== null && count($results) > 0) {
        $last = $results[0];
        $grade = (isset($last['grade']) && is_numeric($last['grade'])) ? fajr_portal_grade($last['grade']) : '-';
        $state = fajr_portal_val($last, 'result');
        $tiles[] = array($state === 'fail' ? 'is-bad' : ($state === 'pass' ? 'is-ok' : ''), fajr_portal_text('latest'), $grade,
            fajr_portal_val($last, 'course'));
    }
    if ($invoices !== null) {
        if ($due_by_currency) {
            $parts = array();
            foreach ($due_by_currency as $currency => $amount) {
                $parts[] = fajr_portal_money($amount, $currency);
            }
            $tiles[] = array('is-bad', fajr_portal_text('total_due'), implode(' + ', $parts), '', fajr_portal_payment_url());
        } else {
            $tiles[] = array('is-ok', fajr_portal_text('total_due'), fajr_portal_text('nothing_due'), fajr_portal_text('all_paid'));
        }
    }
    // فلوس على الحساب لسه ماتسددتش بيها فاتورة (دفعة أو مرتجع)
    $credit = (isset($data['credit']) && is_array($data['credit'])) ? $data['credit'] : array();
    $credit_parts = array();
    foreach ($credit as $row) {
        if (isset($row['amount']) && is_numeric($row['amount']) && $row['amount'] > 0) {
            $credit_parts[] = fajr_portal_money($row['amount'], fajr_portal_val($row, 'currency'));
        }
    }
    if ($credit_parts) {
        $tiles[] = array('is-ok', fajr_portal_text('credit'), implode(' + ', $credit_parts), fajr_portal_text('credit_note'));
    }
    if ($tiles) {
        $out .= '<div class="fjp-tiles">';
        foreach ($tiles as $tile) {
            $link = !empty($tile[4]) ? '<a class="fjp-tile-link" href="' . esc_url($tile[4]) . '">'
                . esc_html(fajr_portal_text('pay_now')) . ' <span aria-hidden="true">&rarr;</span></a>' : '';
            $out .= '<div class="fjp-tile ' . esc_attr($tile[0]) . '"><span>' . esc_html($tile[1]) . '</span><strong class="fjp-num">'
                . esc_html($tile[2]) . '</strong>' . ($tile[3] !== '' ? '<em>' . esc_html($tile[3]) . '</em>' : '') . $link . '</div>';
        }
        $out .= '</div>';
    }

    // ===== الأقسام: كل قسم صندوق مستقل (حصصي بعرض الصفحة، والباقي عمودين على الشاشات الواسعة) =====
    $out .= '<div class="fjp-sections">';

    // ===== جدول الحصص: المجموعات الحالية والقادمة (بدل صفحة Classes) =====
    if ($enrollments !== null) {
        $today = function_exists('current_time') ? current_time('Y-m-d') : gmdate('Y-m-d');
        $active = array();
        foreach ($enrollments as $e) {
            // فصل حقيقي بس (مجموعة op.batch) لسه ماخلصش. تسجيلات الأونلاين من غير مجموعة ولا تواريخ (مستويات
            // متسجلة للطالب) بتظهر في "Study history" بس، مش كحصص جارية (حصلت 2026-12-15: 17 مستوى ظهروا Ongoing)
            $end = fajr_portal_val($e, 'end_date');
            $start = fajr_portal_val($e, 'start_date');
            if (fajr_portal_val($e, 'batch') === '') {
                continue;
            }
            if ($end !== '' ? $end >= $today : ($start !== '' && $start >= $today)) {
                $active[] = $e;
            }
        }
        usort($active, function ($a, $b) {
            return strcmp(fajr_portal_val($a, 'start_date'), fajr_portal_val($b, 'start_date'));
        });
        $out .= '<section class="fjp-card is-wide" id="fjp-classes"><h3>' . esc_html(fajr_portal_text('classes'));
        if ($active) {
            $out .= ' <span class="fjp-count">' . count($active) . '</span></h3><div class="fjp-scroll" tabindex="0"><div class="fjp-classes">';
            foreach ($active as $e) {
                $start = fajr_portal_val($e, 'start_date');
                $badge = ($start !== '' && $start > $today)
                    ? fajr_portal_badge(fajr_portal_text('starts') . ' ' . $start, 'info')
                    : fajr_portal_badge(fajr_portal_text('ongoing'), 'ok');
                $out .= '<article class="fjp-class"><div class="fjp-class-top"><strong>' . esc_html(fajr_portal_val($e, 'course'))
                    . '</strong>' . $badge . '</div>';
                if (fajr_portal_val($e, 'timing') !== '') {
                    $out .= '<div class="fjp-time"><small>' . esc_html(fajr_portal_text('timing')) . '</small><span class="fjp-num">'
                        . esc_html(fajr_portal_val($e, 'timing')) . '</span></div>';
                }
                $out .= '<dl>';
                foreach (array('classroom' => 'room', 'teacher' => 'teacher') as $field => $label) {
                    if (fajr_portal_val($e, $field) !== '') {
                        $out .= '<dt>' . esc_html(fajr_portal_text($label)) . '</dt><dd>' . esc_html(fajr_portal_val($e, $field)) . '</dd>';
                    }
                }
                $dates = trim($start . ' → ' . fajr_portal_val($e, 'end_date'), ' →');
                if ($dates !== '') {
                    $out .= '<dt>' . esc_html(fajr_portal_text('dates')) . '</dt><dd class="fjp-num">' . esc_html($dates) . '</dd>';
                }
                $out .= '</dl></article>';
            }
            $out .= '</div></div></section>';
        } else {
            $out .= '</h3><p class="fjp-empty">' . esc_html(fajr_portal_text('no_classes')) . '</p></section>';
        }
    }

    // ===== كورسات الأون لاين (Moodle) =====
    if ($courses !== null && count($courses) > 0) {
        $out .= '<section class="fjp-card" id="fjp-courses"><h3>' . esc_html(fajr_portal_text('courses'))
            . ' <span class="fjp-count">' . count($courses) . '</span></h3><div class="fjp-scroll" tabindex="0"><ul class="fjp-courses">';
        foreach ($courses as $course) {
            $progress = (isset($course['progress']) && is_numeric($course['progress'])) ? max(0, min(100, (int) $course['progress'])) : null;
            if (!empty($course['completed'])) {
                $right = fajr_portal_badge(fajr_portal_text('completed'), 'ok');
                $progress = 100;
            } elseif ($progress !== null) {
                $right = '<span class="fjp-num">' . $progress . '%</span>';
            } else {
                $right = '<span class="fjp-empty">' . esc_html(fajr_portal_text('not_started')) . '</span>';
            }
            $name = esc_html(fajr_portal_val($course, 'name'));
            if (isset($course['id']) && is_numeric($course['id']) && (int) $course['id'] > 0) {
                $name = '<a href="' . esc_url(fajr_portal_moodle_link(fajr_portal_val($student, 'code'), (int) $course['id'])) . '" target="_blank" '
                    . 'rel="noopener" title="' . esc_attr(fajr_portal_text('moodle_open')) . '">' . $name . '</a>';
            }
            $out .= '<li><div class="fjp-row"><span>' . $name . '</span>' . $right . '</div>'
                . '<div class="fjp-bar"><i style="width:' . (int) $progress . '%"></i></div></li>';
        }
        $out .= '</ul></div><p class="fjp-empty" style="margin:10px 0 0;font-size:13px">' . esc_html(fajr_portal_text('moodle_note'))
            . ' <a href="' . esc_url(rtrim(FAJR_MOODLE_URL, '/') . '/login/forgot_password.php') . '" target="_blank" rel="noopener">'
            . 'Forgot it?</a></p></section>';
    }

    // ===== الدراسة (كل التاريخ) =====
    if ($enrollments !== null) {
        $rows = array();
        foreach ($enrollments as $e) {
            $dates = trim(fajr_portal_val($e, 'start_date') . ' → ' . fajr_portal_val($e, 'end_date'), ' →');
            $rows[] = array(
                '<strong>' . esc_html(fajr_portal_val($e, 'course')) . '</strong>',
                esc_html(fajr_portal_val($e, 'batch')),
                '<span class="fjp-num">' . esc_html($dates) . '</span>',
                esc_html(fajr_portal_val($e, 'timing')),
                esc_html(fajr_portal_val($e, 'classroom')),
            );
        }
        $out .= str_replace('<section class="fjp-card"', '<section class="fjp-card is-wide"',
            fajr_portal_card_table('studies_all', 'no_studies', array('course', 'batch', 'dates', 'timing', 'room'), $rows, 'fjp-studies'));
    }

    // ===== النتائج =====
    if ($results !== null) {
        $tones = array('pass' => 'ok', 'fail' => 'bad', 'continuous' => 'warn');
        $rows = array();
        foreach ($results as $r) {
            $state = fajr_portal_val($r, 'result');
            $cell = isset($tones[$state]) ? fajr_portal_badge(fajr_portal_text($state), $tones[$state]) : '';
            if (!empty($r['next_course'])) {
                $cell .= '<span class="fjp-note">' . esc_html(fajr_portal_text('next_course')) . '</span>';
            }
            $rows[] = array(
                '<strong>' . esc_html(fajr_portal_val($r, 'course')) . '</strong>',
                '<span class="fjp-num">' . esc_html(fajr_portal_val($r, 'date')) . '</span>',
                '<span class="fjp-num">' . esc_html((isset($r['grade']) && is_numeric($r['grade'])) ? fajr_portal_grade($r['grade']) : '') . '</span>',
                $cell,
            );
        }
        $out .= fajr_portal_card_table('results', 'no_results', array('course', 'date', 'grade', 'result'), $rows, 'fjp-results');
    }

    // ===== الفواتير =====
    if ($invoices !== null) {
        $tones = array('paid' => 'ok', 'in_payment' => 'info', 'not_paid' => 'bad', 'refund' => 'info');
        $rows = array();
        foreach ($invoices as $inv) {
            $currency = fajr_portal_val($inv, 'currency');
            $state = !empty($inv['refund']) ? 'refund' : fajr_portal_val($inv, 'payment_state');
            $rows[] = array(
                '<span class="fjp-num">' . esc_html(fajr_portal_val($inv, 'number')) . '</span>',
                '<span class="fjp-num">' . esc_html(fajr_portal_val($inv, 'date')) . '</span>',
                '<span class="fjp-num">' . esc_html(fajr_portal_money(isset($inv['total']) ? $inv['total'] : null, $currency)) . '</span>',
                '<span class="fjp-num">' . esc_html(fajr_portal_money(isset($inv['due']) ? $inv['due'] : null, $currency)) . '</span>',
                isset($tones[$state]) ? fajr_portal_badge(fajr_portal_text($state), $tones[$state]) : esc_html($state),
            );
        }
        $out .= fajr_portal_card_table('invoices', 'no_invoices', array('number', 'date', 'total', 'due', 'state'), $rows, 'fjp-invoices');
    }

    // ===== مصروفات قادمة =====
    if ($upcoming !== null && count($upcoming) > 0) {
        $rows = array();
        foreach ($upcoming as $fee) {
            $when = fajr_portal_val($fee, 'due_date') !== '' ? fajr_portal_val($fee, 'due_date') : fajr_portal_val($fee, 'date');
            $rows[] = array(
                esc_html(fajr_portal_val($fee, 'item')),
                '<span class="fjp-num">' . esc_html(fajr_portal_money(isset($fee['amount']) ? $fee['amount'] : null, '')) . '</span>',
                '<span class="fjp-num">' . esc_html($when) . '</span>',
            );
        }
        $out .= fajr_portal_card_table('upcoming', 'no_upcoming', array('item', 'amount', 'due_date'), $rows, 'fjp-upcoming');
    }

    return $out . '</div><p class="fjp-help">' . esc_html(fajr_portal_text('help')) . '</p>';
}

/** صورة رمزية حسب الجنس: صورتك من FAJR_PORTAL_AVATAR_* لو موجودة، وإلا صورة ظلية كحلي (غير محدد = رسمة الولد) */
/** طالب أونلاين: عنده كورسات على Moodle، أو كوده في فرع الأونلاين (ONL) */
function fajr_portal_is_online($student, $courses) {
    if (is_array($courses) && count($courses) > 0) {
        return true;
    }
    return is_array($student) && isset($student['branch']) && strtoupper((string) $student['branch']) === 'ONL';
}

/**
 * رابط Moodle في البوابة: بيعدّي على الموقع الأول عشان يطلب رابط دخول لمرة واحدة (إضافة auth_userkey على Moodle)،
 * فالطالب يدخل حسابه على طول من غير كلمة مرور. لو الطلب فشل (الإضافة مش متركبة مثلا) بيفتح Moodle العادي.
 */
function fajr_portal_moodle_link($code, $course_id = 0) {
    return add_query_arg(array('fajr_moodle' => 1, 's' => rawurlencode((string) $code), 'course' => (int) $course_id,
        '_fjm' => wp_create_nonce('fajr_moodle')), home_url('/'));
}

function fajr_portal_moodle_plain($course_id = 0) {
    $base = rtrim(FAJR_MOODLE_URL, '/');
    return $course_id > 0 ? $base . '/course/view.php?id=' . (int) $course_id : $base . '/my/';
}

add_action('template_redirect', function () {
    if (empty($_GET['fajr_moodle'])) {
        return;
    }
    $course = isset($_GET['course']) ? (int) $_GET['course'] : 0;
    $code = isset($_GET['s']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['s']))) : '';
    $nonce = isset($_GET['_fjm']) ? sanitize_text_field(wp_unslash($_GET['_fjm'])) : '';
    $target = fajr_portal_moodle_plain($course);
    if (is_user_logged_in() && wp_verify_nonce($nonce, 'fajr_moodle') && fajr_portal_secret_ok()) {
        list($http, $data) = fajr_portal_request(wp_get_current_user(), '/portal/moodle/login',
            array('code' => $code, 'course_id' => $course), $code);
        $base = rtrim(FAJR_MOODLE_URL, '/') . '/';
        if ($data['status'] === 'ok' && isset($data['url']) && is_string($data['url']) && strpos($data['url'], $base) === 0) {
            $target = $data['url'];
        }
    }
    nocache_headers();
    wp_redirect($target); // موقع Moodle (برا الموقع): wp_safe_redirect كان هيرفضه
    exit;
}, 1);

/** زر "طلب الخدمات" (نفس أيقونة فيديو البوابة). بدون رابط: زر غير فعّال عليه "Coming soon" */
function fajr_portal_services_button() {
    $icon = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" '
        . 'stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg> ';
    $label = esc_html(fajr_portal_text('services'));
    $url = trim((string) FAJR_SERVICES_URL);
    if ($url === '') {
        return '<span class="fjp-pay is-alt is-soon" aria-disabled="true">' . $icon . $label
            . ' <small>' . esc_html(fajr_portal_text('soon')) . '</small></span>';
    }
    return '<a class="fjp-pay is-alt" href="' . esc_url($url) . '">' . $icon . $label . '</a>';
}

function fajr_portal_avatar($gender) {
    $url = $gender === 'female' ? FAJR_PORTAL_AVATAR_FEMALE : ($gender === 'male' ? FAJR_PORTAL_AVATAR_MALE : '');
    if ($url !== '') {
        return '<img src="' . esc_url($url) . '" alt="">';
    }
    // صورة ظلية بلون واحد (كحلي على فاتح): الولد بشعر قصير، والبنت بشعر لحد الكتف
    $svg = '<svg viewBox="0 0 80 80" xmlns="http://www.w3.org/2000/svg"><rect width="80" height="80" fill="#EBECF2"/>';
    if ($gender === 'female') {
        return $svg . '<path d="M40 10c-10.6 0-16.5 8.5-16.5 20 0 10.5-.4 19-4.5 27.5 5.6 3 12 3.2 16.5.8h9c4.5 2.4 10.9 2.2 16.5-.8-4.1-8.5-4.5-17-4.5-27.5C56.5 18.5 50.6 10 40 10z" fill="#252A51"/>'
            . '<path d="M35.5 47h9v10c11.5 2 24.5 7.5 26.5 23H9c2-15.5 15-21 26.5-23z" fill="#252A51"/></svg>';
    }
    return $svg . '<path d="M24 29.5c-.3-12.5 6.8-19.5 16-19.5s16.3 7 16 19.5c-.1 4.2-.8 7.9-2.2 11.2-2.6 6-7.6 10.3-13.8 10.3s-11.2-4.3-13.8-10.3C24.8 37.4 24.1 33.7 24 29.5z" fill="#252A51"/>'
        . '<path d="M32.5 45h15v7.5c12.5 1.8 25.5 6.8 27.5 27.5H5c2-20.7 15-25.7 27.5-27.5z" fill="#252A51"/></svg>';
}

function fajr_portal_grade($value) {
    $text = rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
    return FAJR_PORTAL_GRADE_MAX > 0 ? $text . ' / ' . (0 + FAJR_PORTAL_GRADE_MAX) : $text;
}


// =====================================================================
// كود الطالب في فورمات Fluent Forms
// =====================================================================
// حقل نصي اسمه (Name Attribute) = student_code في أي فورم:
// 1) عند العرض: الطالب اللي عامل دخول وكوده محفوظ بيلاقي الخانة مكتوب فيها كوده و Read only.
//    الزائر (أو الحساب اللي لسه ماتربطش) بيلاقيها فاضية ويكتب كوده بنفسه. ماتعلّمش Read only في محرر الفورم.
// 2) عند الإرسال: الكود المحفوظ بيتكتب فوق أي قيمة، فمحدش يقدر يبعت كود طالب تاني حتى لو عدّل الصفحة.
// 3) SmartCode {fajr_student_code}: لو محتاج الكود في حقل تاني أو في نص الإيميلات.
if (!defined('FAJR_STUDENT_CODE_FIELD')) {
    define('FAJR_STUDENT_CODE_FIELD', 'student_code');
}

function fajr_ff_current_code() {
    return is_user_logged_in() ? fajr_student_code_of(get_current_user_id()) : '';
}

// فورمات الدفع: لازم الطالب يكون عامل دخول وحسابه مربوط بكود طالب (أرقام الفورمات بفاصلة)
if (!defined('FAJR_FF_LOGIN_REQUIRED_FORM_IDS')) {
    define('FAJR_FF_LOGIN_REQUIRED_FORM_IDS', '4');
}

function fajr_ff_login_required($form) {
    $id = is_object($form) && isset($form->id) ? (int) $form->id : (int) $form;
    return in_array($id, array_map('intval', explode(',', (string) FAJR_FF_LOGIN_REQUIRED_FORM_IDS)), true);
}

/**
 * كود الطالب اللي عامل دخول، ولو حسابه لسه ماتربطش بنحاول نربطه دلوقتي بالإيميل (نفس اللي البوابة بتعمله في أول زيارة).
 * مرة واحدة بس في الطلب الواحد.
 */
function fajr_ff_code_linking_now() {
    static $tried = false;
    $code = fajr_ff_current_code();
    if ($code !== '' || $tried || !is_user_logged_in()) {
        return $code;
    }
    $tried = true;
    fajr_portal_fetch(wp_get_current_user()); // بيحفظ الكود على الحساب لو الطالب اتلقى
    return fajr_ff_current_code();
}

function fajr_ff_login_message() {
    $back = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : home_url('/');
    if (!is_user_logged_in()) {
        return 'Please log in to your student account before paying (Student Portal): ' . wp_login_url($back);
    }
    return 'Your account is not linked to a student record yet. Please contact us at info@fajr.com before paying.';
}

// قبل الدفع (Fluent Forms بيتحقق قبل ما يروح لـ Stripe): مفيش دخول أو حساب مش مربوط = مرفوض برسالة
$fajr_ff_validate = function ($errors, $formData = array(), $form = null, $fields = array()) {
    if (!fajr_ff_login_required($form) || fajr_qp_form($form)) {
        return $errors; // فورم فيه الدفع السريع: من غير دخول، الكود بيتأكد في $fajr_qp_validate
    }
    if (fajr_ff_code_linking_now() === '') {
        $errors = is_array($errors) ? $errors : array();
        $errors[FAJR_STUDENT_CODE_FIELD] = array('fajr_login' => fajr_ff_login_message());
    }
    return $errors;
};
add_filter('fluentform/validation_errors', $fajr_ff_validate, 10, 4);
add_filter('fluentform_validation_errors', $fajr_ff_validate, 10, 4);

// يظهر في قائمة الـ SmartCodes في محرر الفورم
$fajr_ff_smartcodes = function ($groups) {
    if (is_array($groups) && isset($groups[0]['shortcodes']) && is_array($groups[0]['shortcodes'])) {
        $groups[0]['shortcodes']['{fajr_student_code}'] = 'Fajr student code';
    }
    return $groups;
};
add_filter('fluentform/editor_shortcodes', $fajr_ff_smartcodes);
add_filter('fluentform_editor_shortcodes', $fajr_ff_smartcodes); // إصدارات Fluent Forms القديمة

$fajr_ff_value = function ($value = '', $form = null) {
    return fajr_ff_current_code();
};
add_filter('fluentform/editor_shortcode_callback_fajr_student_code', $fajr_ff_value, 10, 2);
add_filter('fluentform_editor_shortcode_callback_fajr_student_code', $fajr_ff_value, 10, 2);

// عند العرض: نملى الخانة ونقفلها للطالب اللي كوده محفوظ
$fajr_ff_render = function ($data, $form = null) {
    if (!is_array($data) || !isset($data['attributes']['name']) || $data['attributes']['name'] !== FAJR_STUDENT_CODE_FIELD) {
        return $data;
    }
    $code = fajr_ff_login_required($form) ? fajr_ff_code_linking_now() : fajr_ff_current_code();
    if ($code !== '') {
        $data['attributes']['value'] = $code;
        $data['attributes']['readonly'] = 'readonly';
    } elseif (fajr_ff_login_required($form)) {
        // فورم دفع: الخانة مقفولة وفيها التعليمات، والإرسال هيترفض برسالة واضحة
        $data['attributes']['value'] = '';
        $data['attributes']['readonly'] = 'readonly';
        $data['attributes']['placeholder'] = is_user_logged_in()
            ? 'Account not linked to a student - contact info@fajr.com' : 'Log in first (Student Portal)';
    } else {
        unset($data['attributes']['readonly']); // الزائر لازم يقدر يكتب
    }
    return $data;
};
add_filter('fluentform/rendering_field_data_input_text', $fajr_ff_render, 10, 2);
add_filter('fluentform_rendering_field_data_input_text', $fajr_ff_render, 10, 2);

// عند الإرسال: الكود المحفوظ هو اللي بيتسجل
$fajr_ff_enforce = function ($formData, $formId = null, $inputConfigs = null) {
    $code = fajr_ff_current_code();
    if ($code !== '' && is_array($formData) && array_key_exists(FAJR_STUDENT_CODE_FIELD, $formData)) {
        $formData[FAJR_STUDENT_CODE_FIELD] = $code;
    }
    return $formData;
};
add_filter('fluentform/insert_response_data', $fajr_ff_enforce, 10, 3);
add_filter('fluentform_insert_response_data', $fajr_ff_enforce, 10, 3);


// =====================================================================
// زر "Student Portal" والدخول
// =====================================================================
// - [fajr_portal_button]: زر بهوية الموقع لصفحة البوابة (حطه في الهيدر أو أي صفحة). أو اعمل زر/لينك عادي لصفحة البوابة.
// - اللي مش عامل دخول ويفتح صفحة البوابة بيروح على طول لشاشة تسجيل الدخول (فيها "Create an account")، وبعد الدخول بيرجع للبوابة.
// - الطالب (مش الموظفين) بعد تسجيل الدخول من wp-login بيروح للبوابة بدل صفحة البروفايل في لوحة التحكم.
// رابط صفحة البوابة بيتعرف لوحده (الصفحة اللي فيها [fajr_student_portal])، أو حدده بـ FAJR_PORTAL_PAGE_URL في wp-config.php.
add_shortcode('fajr_portal_button', 'fajr_portal_button_shortcode');

function fajr_portal_page_url() {
    if (defined('FAJR_PORTAL_PAGE_URL') && FAJR_PORTAL_PAGE_URL !== '') {
        return FAJR_PORTAL_PAGE_URL;
    }
    $page_id = (int) get_option('fajr_portal_page_id');
    if (!$page_id || get_post_status($page_id) !== 'publish') {
        global $wpdb;
        $like = '%' . $wpdb->esc_like('[fajr_student_portal') . '%';
        $page_id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_data'
             WHERE p.post_type = 'page' AND p.post_status = 'publish' AND (p.post_content LIKE %s OR m.meta_value LIKE %s)
             ORDER BY p.ID LIMIT 1", $like, $like));
        update_option('fajr_portal_page_id', $page_id, false);
    }
    return $page_id ? get_permalink($page_id) : home_url('/');
}

function fajr_portal_is_portal_page() {
    $id = get_queried_object_id();
    return $id && is_page() && $id === (int) url_to_postid(fajr_portal_page_url());
}

function fajr_portal_button_shortcode($atts = array()) {
    $atts = shortcode_atts(array('label' => 'Student Portal'), $atts, 'fajr_portal_button');
    return '<a class="fajr-portal-button" href="' . esc_url(fajr_portal_page_url()) . '" style="display:inline-block;'
        . 'background:#BA343A;color:#fff;border-radius:8px;padding:10px 22px;font-weight:700;line-height:1.2;'
        . 'text-decoration:none;font-family:Tajawal,sans-serif" onmouseover="this.style.background=\'#9c2131\'" '
        . 'onmouseout="this.style.background=\'#BA343A\'">' . esc_html($atts['label']) . '</a>';
}

// صفحات لازم الطالب يكون عامل دخول عشان يفتحها (الـ slug بتاعها، بفاصلة). صفحة الدفع: fajr.com/payment-form/
if (!defined('FAJR_LOGIN_REQUIRED_PAGES')) {
    define('FAJR_LOGIN_REQUIRED_PAGES', 'payment-form');
}

/** رابط صفحة الدفع: FAJR_PAYMENT_PAGE_URL لو متحدد، وإلا أول صفحة في FAJR_LOGIN_REQUIRED_PAGES */
function fajr_portal_payment_url() {
    if (defined('FAJR_PAYMENT_PAGE_URL') && FAJR_PAYMENT_PAGE_URL !== '') {
        return FAJR_PAYMENT_PAGE_URL;
    }
    $slugs = fajr_portal_login_required_slugs();
    return $slugs ? home_url('/' . $slugs[0] . '/') : '';
}

function fajr_portal_login_required_slugs() {
    return array_values(array_filter(array_map('trim', explode(',', (string) FAJR_LOGIN_REQUIRED_PAGES))));
}

// مش عامل دخول + صفحة البوابة أو صفحة الدفع -> شاشة تسجيل الدخول على طول، وبعد الدخول بيرجع لنفس الصفحة
add_action('template_redirect', function () {
    if (is_user_logged_in()) {
        return;
    }
    if (fajr_portal_is_portal_page()) {
        wp_safe_redirect(wp_login_url(fajr_portal_page_url()));
        exit;
    }
    $page = is_page() ? get_queried_object() : null;
    if ($page && isset($page->post_name) && in_array($page->post_name, fajr_portal_login_required_slugs(), true)
        && !fajr_qp_open_payment()) {
        wp_safe_redirect(wp_login_url(get_permalink($page)));
        exit;
    }
});

/**
 * روابط Fluent Forms المباشرة لفورم الدفع (Share > Landing Page: ?ff_landing=4، و ?fluent-form=4) بتفتح الفورم
 * من غير صفحة الدفع، فمابتطلبش تسجيل دخول، والطالب يملا الفورم ومايعرفش يدفع. أي رابط من دول بيتحول لصفحة الدفع
 * الرسمية (اللي بتطلب الدخول الأول، وبعده بيرجع لها). بيرجع الرابط اللي هيتحول له أو '' لو الطلب مش كده.
 */
function fajr_ff_direct_link_target() {
    $requested = 0;
    foreach (array('ff_landing', 'fluent-form') as $param) {
        if (isset($_GET[$param]) && is_scalar($_GET[$param])) {
            $requested = (int) $_GET[$param];
            break;
        }
    }
    if ($requested <= 0 || !fajr_ff_login_required($requested)) {
        return '';
    }
    $page = fajr_portal_payment_url();
    if ($page !== '') {
        return $page;
    }
    return is_user_logged_in() ? '' : wp_login_url(home_url('/'));
}
add_action('init', function () {
    $target = fajr_ff_direct_link_target();
    if ($target !== '') {
        wp_safe_redirect($target);
        exit;
    }
}, 0);

/** بيشيل أكواد من الحساب (المربوطة بكود تأكيد) ويمسح الكاش عشان البوابة تتحدث على طول */
function fajr_portal_unlink_codes($user_id, $codes, $reset = false) {
    $codes = array_map('strval', (array) $codes);
    $left = array_values(array_diff(fajr_linked_codes_of($user_id), $codes));
    update_user_meta($user_id, FAJR_LINKED_CODES_META, $left);
    if ($reset || in_array(fajr_student_code_of($user_id), $codes, true)) {
        delete_user_meta($user_id, FAJR_STUDENT_CODE_META);
    }
    delete_user_meta($user_id, 'fajr_students');
    delete_user_meta($user_id, 'fajr_students_at');
    return $left;
}
// =====================================================================
// طلبات الربط اللي محتاجة موافقة الإدارة + لوحة "Fajr Portal" في لوحة التحكم
// =====================================================================
if (!defined('FAJR_LINK_REQUESTS_EMAIL')) {
    define('FAJR_LINK_REQUESTS_EMAIL', ''); // فاضي = إيميل مدير الموقع (Settings > General)
}

function fajr_link_requests() {
    $all = get_option('fajr_link_requests', array());
    return is_array($all) ? $all : array();
}

/** طلب ربط جديد: 'sent' / 'duplicate' (نفس الطالب لسه مستني) / 'too_many' (3 طلبات مستنية للحساب) */
function fajr_link_request_add(WP_User $user, $code, $typed, $name) {
    $all = fajr_link_requests();
    $waiting = 0;
    foreach ($all as $req) {
        if ((int) $req['user_id'] === (int) $user->ID && $req['status'] === 'pending') {
            if ($req['code'] === $code) {
                return 'duplicate';
            }
            $waiting++;
        }
    }
    if ($waiting >= 3) {
        return 'too_many';
    }
    $id = substr(md5(uniqid('', true)), 0, 12);
    $all[$id] = array(
        'id' => $id, 'user_id' => (int) $user->ID, 'email' => (string) $user->user_email, 'code' => (string) $code,
        'typed' => (string) $typed, 'name' => (string) $name, 'created' => time(), 'status' => 'pending',
    );
    update_option('fajr_link_requests', array_slice($all, -300, null, true), false);
    $to = FAJR_LINK_REQUESTS_EMAIL !== '' ? FAJR_LINK_REQUESTS_EMAIL : get_option('admin_email');
    if ($to && function_exists('wp_mail')) {
        wp_mail($to, 'Student portal: a link request needs review',
            "A website account asked to add a student it could not confirm automatically.\n\n"
            . 'Review it: ' . admin_url('admin.php?page=fajr-portal') . "\n");
    }
    fajr_portal_log('Link request ' . $id . ' from WordPress user ' . (int) $user->ID . ' waiting for review');
    return 'sent';
}

/** موافقة أو رفض. الموافقة بتضيف الكود لأكواد الحساب، وصاحب الحساب بيوصله إيميل في الحالتين */
function fajr_link_request_decide($id, $approve, $admin_id) {
    $all = fajr_link_requests();
    if (!isset($all[$id]) || $all[$id]['status'] !== 'pending') {
        return false;
    }
    $req = $all[$id];
    $req['status'] = $approve ? 'approved' : 'rejected';
    $req['decided'] = time();
    $req['by'] = (int) $admin_id;
    $all[$id] = $req;
    update_option('fajr_link_requests', $all, false);
    if ($approve) {
        $codes = fajr_linked_codes_of($req['user_id']);
        $codes[] = $req['code'];
        update_user_meta($req['user_id'], FAJR_LINKED_CODES_META, array_slice(array_values(array_unique($codes)), -20));
        delete_user_meta($req['user_id'], 'fajr_students_at');
    }
    if (function_exists('wp_mail') && $req['email'] !== '') {
        wp_mail($req['email'], $approve ? 'Fajr Student Portal: student added' : 'Fajr Student Portal: request not approved',
            $approve
                ? "The student you asked for was added to your account. Open the Student Portal: " . fajr_portal_page_url() . "\n"
                : "We could not confirm the student you asked for. Please contact us at info@fajr.com.\n");
    }
    fajr_portal_log('Link request ' . $id . ($approve ? ' approved' : ' rejected') . ' by admin ' . (int) $admin_id);
    return true;
}

function fajr_portal_admin_menu() {
    $pending = 0;
    foreach (fajr_link_requests() as $req) {
        $pending += $req['status'] === 'pending' ? 1 : 0;
    }
    $badge = $pending ? ' <span class="awaiting-mod">' . (int) $pending . '</span>' : '';
    add_menu_page('Fajr Student Portal', 'Fajr Portal' . $badge, 'edit_users', 'fajr-portal', 'fajr_portal_admin_page',
        'dashicons-welcome-learn-more', 58);
}
add_action('admin_menu', 'fajr_portal_admin_menu');

function fajr_portal_admin_page() {
    if (!current_user_can('edit_users')) {
        return;
    }
    $tabs = array('requests' => 'Link requests', 'accounts' => 'Accounts');
    if (function_exists('fajr_odoo_sync_admin_tab')) {
        $tabs['odoo'] = 'Odoo sync';
    }
    if (function_exists('fajr_pcal_admin_tab')) {
        $tabs['calendar'] = 'Calendar';
    }
    if (function_exists('fajr_results_admin_tab')) {
        $tabs['results'] = 'Results';
    }
    $tab = isset($_GET['tab']) && is_string($_GET['tab']) && isset($tabs[$_GET['tab']]) ? $_GET['tab'] : 'requests';
    $base = admin_url('admin.php?page=fajr-portal');
    echo '<div class="wrap"><h1>Fajr Student Portal</h1>';
    if (!empty($_GET['done'])) {
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['done']))) . '</p></div>';
    }
    echo '<nav class="nav-tab-wrapper">';
    foreach ($tabs as $key => $label) {
        echo '<a class="nav-tab' . ($tab === $key ? ' nav-tab-active' : '') . '" href="'
            . esc_url($key === 'requests' ? $base : $base . '&tab=' . $key) . '">' . esc_html($label) . '</a>';
    }
    echo '</nav>';
    if ($tab === 'requests') {
        fajr_portal_admin_requests();
    } elseif ($tab === 'calendar') {
        fajr_pcal_admin_tab();
    } elseif ($tab === 'results') {
        fajr_results_admin_tab();
    } elseif ($tab === 'odoo') {
        fajr_odoo_sync_admin_tab();
    } else {
        fajr_portal_admin_accounts();
    }
    echo '</div>';
}

function fajr_portal_admin_requests() {
    $all = array_reverse(fajr_link_requests(), true);
    $pending = array_filter($all, function ($r) { return $r['status'] === 'pending'; });
    $done = array_slice(array_filter($all, function ($r) { return $r['status'] !== 'pending'; }), 0, 30, true);
    echo '<p>Requests from accounts that could not confirm a student automatically (no email and no details in Odoo, '
        . 'or 3 wrong answers). Check the student in Odoo (number and name) before approving.</p>';
    echo '<h2>Waiting (' . count($pending) . ')</h2><table class="widefat striped"><thead><tr><th>Date</th><th>Account</th>'
        . '<th>Student code</th><th>Number typed</th><th>Name typed</th><th></th></tr></thead><tbody>';
    if (!$pending) {
        echo '<tr><td colspan="6">No requests waiting.</td></tr>';
    }
    foreach ($pending as $req) {
        $form = function ($decision, $label, $class) use ($req) {
            return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">'
                . wp_nonce_field('fajr_portal_decide_' . $req['id'], '_wpnonce', true, false)
                . '<input type="hidden" name="action" value="fajr_portal_decide"><input type="hidden" name="id" value="' . esc_attr($req['id']) . '">'
                . '<input type="hidden" name="decision" value="' . esc_attr($decision) . '">'
                . '<button class="button ' . $class . '">' . esc_html($label) . '</button></form> ';
        };
        echo '<tr><td>' . esc_html(wp_date('Y-m-d H:i', $req['created'])) . '</td><td>' . esc_html($req['email']) . '</td>'
            . '<td><code>' . esc_html($req['code']) . '</code></td><td>' . esc_html($req['typed']) . '</td><td>' . esc_html($req['name']) . '</td>'
            . '<td>' . $form('approve', 'Approve', 'button-primary') . $form('reject', 'Reject', '') . '</td></tr>';
    }
    echo '</tbody></table><h2>Recent decisions</h2><table class="widefat striped"><thead><tr><th>Date</th><th>Account</th>'
        . '<th>Student code</th><th>Decision</th></tr></thead><tbody>';
    if (!$done) {
        echo '<tr><td colspan="4">-</td></tr>';
    }
    foreach ($done as $req) {
        echo '<tr><td>' . esc_html(wp_date('Y-m-d H:i', isset($req['decided']) ? $req['decided'] : $req['created'])) . '</td>'
            . '<td>' . esc_html($req['email']) . '</td><td><code>' . esc_html($req['code']) . '</code></td>'
            . '<td>' . esc_html(ucfirst($req['status'])) . '</td></tr>';
    }
    echo '</tbody></table>';
}

function fajr_portal_admin_accounts() {
    $q = isset($_GET['q']) ? trim(sanitize_text_field(wp_unslash($_GET['q']))) : '';
    echo '<form method="get" style="margin:16px 0"><input type="hidden" name="page" value="fajr-portal">'
        . '<input type="hidden" name="tab" value="accounts"><input type="search" name="q" value="' . esc_attr($q) . '" '
        . 'placeholder="Account email or student code" style="min-width:320px"> <button class="button">Search</button></form>';
    if ($q === '') {
        echo '<p>Search an account by email to see its students and remove a wrong link. Search a student code (or its number) '
            . 'to see its email in Odoo, link it to another account, or change its email in Odoo.</p>';
        return;
    }
    $users = array();
    if (is_email($q)) {
        $found = get_user_by('email', $q);
        if ($found) {
            $users[] = $found;
        }
    } else {
        $student = fajr_portal_admin_student_card($q);
        if ($student && $student['email'] !== '') {
            $by_email = get_user_by('email', $student['email']);
            if ($by_email) {
                $users[] = $by_email;
            }
        }
        $more = get_users(array('meta_query' => array('relation' => 'OR',
            array('key' => FAJR_LINKED_CODES_META, 'value' => $q, 'compare' => 'LIKE'),
            array('key' => FAJR_STUDENT_CODE_META, 'value' => $q, 'compare' => 'LIKE'),
            array('key' => 'fajr_students', 'value' => $q, 'compare' => 'LIKE')), 'number' => 20));
        $users = array_merge($users, $more);
        $seen = array();
        $users = array_values(array_filter($users, function ($u) use (&$seen) {
            if (isset($seen[$u->ID])) {
                return false;
            }
            return $seen[$u->ID] = true;
        }));
    }
    if (!$users) {
        echo '<p>No account on the website shows this student yet.</p>';
        return;
    }
    echo '<h2 style="margin-top:24px">Accounts that show it</h2>';
    foreach ($users as $user) {
        $linked = fajr_linked_codes_of($user->ID);
        $students = get_user_meta($user->ID, 'fajr_students', true);
        echo '<div class="card" style="max-width:780px"><h2>' . esc_html($user->user_email) . '</h2>'
            . '<p><b>Students shown last time:</b><br>';
        if (is_array($students) && $students) {
            foreach ($students as $st) {
                echo esc_html((isset($st['name']) && $st['name'] !== '' ? $st['name'] . ' - ' : '') . (isset($st['code']) ? $st['code'] : '')) . '<br>';
            }
        } else {
            echo '-';
        }
        echo '</p><p class="description">Students whose email in Odoo is this account\'s email always show: to remove one, correct '
            . 'the student\'s email in Odoo.</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field('fajr_portal_unlink_' . $user->ID, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="fajr_portal_unlink"><input type="hidden" name="user_id" value="' . (int) $user->ID . '">'
            . '<p><b>Added with a confirmation code or approval:</b><br>';
        if ($linked) {
            foreach ($linked as $code) {
                echo '<label><input type="checkbox" name="codes[]" value="' . esc_attr($code) . '"> Remove ' . esc_html($code) . '</label><br>';
            }
        } else {
            echo '-';
        }
        echo '</p><p><label><input type="checkbox" name="reset" value="1"> Forget the saved code (' . esc_html(fajr_student_code_of($user->ID) ?: '-')
            . ') and reload the students on the next visit</label></p><p><button class="button button-primary">Save</button></p></form></div>';
    }
}

/** بطاقة الطالب من Odoo (بحث بالكود في تبويب Accounts) + ربطه بإيميل حساب تاني + تعديل إيميله في Odoo. بترجع الطالب أو null */
function fajr_portal_admin_student_card($q) {
    list($http, $data) = fajr_portal_admin_call('/portal/admin/student', array('code' => $q));
    if ($data['status'] === 'not_found') {
        echo '<p>No student with this code in Odoo.</p>';
        return null;
    }
    if ($data['status'] === 'several' && !empty($data['students'])) {
        echo '<p>Several students end with this number. Pick one:</p><ul>';
        foreach ($data['students'] as $st) {
            echo '<li><a href="' . esc_url(admin_url('admin.php?page=fajr-portal&tab=accounts&q=' . rawurlencode($st['code']))) . '">'
                . esc_html($st['code']) . '</a> - ' . esc_html($st['name']) . '</li>';
        }
        echo '</ul>';
        return null;
    }
    if ($data['status'] !== 'ok' || empty($data['student']['code'])) {
        echo '<div class="notice notice-error"><p>Odoo could not be reached right now. Try again in a minute.</p></div>';
        return null;
    }
    $st = $data['student'];
    $code = (string) $st['code'];
    $hidden = '<input type="hidden" name="code" value="' . esc_attr($code) . '"><input type="hidden" name="name" value="' . esc_attr($st['name']) . '">';
    echo '<div class="card" style="max-width:780px"><h2>' . esc_html($st['name']) . ' <code>' . esc_html($code) . '</code></h2>'
        . '<p><b>Email in Odoo:</b> ' . ($st['email'] !== '' ? esc_html($st['email']) : '<i>none</i>') . '</p>'
        . '<h3>Link to another account (Odoo does not change)</h3>'
        . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field('fajr_portal_admin_link', '_wpnonce', true, false)
        . '<input type="hidden" name="action" value="fajr_portal_admin_link">' . $hidden
        . '<input type="email" name="email" required placeholder="account email" style="min-width:280px"> '
        . '<button class="button">Link</button><p class="description">The student shows in this account\'s portal. No account with '
        . 'this email: one is created and gets a link to set its password. The email is told which student was added.</p></form>'
        . '<h3>Change the email in Odoo</h3>'
        . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Change this student\\\'s email in Odoo?\')">'
        . wp_nonce_field('fajr_portal_admin_email', '_wpnonce', true, false)
        . '<input type="hidden" name="action" value="fajr_portal_admin_email">' . $hidden
        . '<input type="email" name="email" required placeholder="new email" style="min-width:280px"> '
        . '<button class="button button-primary">Change in Odoo</button><p class="description">The student then shows in the account '
        . 'of the new email, and no longer in the old one (unless linked there). Moodle is not changed. The new email gets a '
        . 'message with the student code.</p></form></div>';
    return $st;
}

function fajr_portal_admin_back($code, $message) {
    wp_safe_redirect(admin_url('admin.php?page=fajr-portal&tab=accounts&q=' . rawurlencode($code) . '&done=' . rawurlencode($message)));
    exit;
}

/** ربط الطالب بحساب إيميل تاني من غير ما Odoo يتغير */
function fajr_portal_admin_link() {
    if (!current_user_can('edit_users') || !check_admin_referer('fajr_portal_admin_link')) {
        wp_die('Not allowed');
    }
    $code = isset($_POST['code']) ? sanitize_text_field(wp_unslash($_POST['code'])) : '';
    $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
    $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
    if ($code === '' || !is_email($email)) {
        fajr_portal_admin_back($code, 'Please write a valid email.');
    }
    list($user_id, $created) = fajr_portal_account_for_email($email);
    if (!$user_id) {
        fajr_portal_admin_back($code, 'The account could not be created. See the debug log.');
    }
    $codes = fajr_linked_codes_of($user_id);
    $codes[] = $code;
    update_user_meta($user_id, FAJR_LINKED_CODES_META, array_slice(array_values(array_unique($codes)), -20));
    delete_user_meta($user_id, 'fajr_students_at');
    if (function_exists('wp_mail')) {
        wp_mail($email, 'Fajr Student Portal: student added',
            "The student " . ($name !== '' ? $name . ' ' : '') . "(" . $code . ") was added to your account on fajr.com.\n"
            . "Open the Student Portal: " . fajr_portal_page_url() . "\n"
            . ($created ? "You will receive another email to set the password of your account.\n" : '')
            . "Questions? Write to info@fajr.com\n");
    }
    fajr_portal_log('Admin ' . get_current_user_id() . ' linked a student to WordPress user ' . $user_id . ($created ? ' (new account)' : ''));
    fajr_portal_admin_back($code, 'Linked' . ($created ? ': a new account was created and emailed.' : ' and the account was emailed.'));
}
add_action('admin_post_fajr_portal_admin_link', 'fajr_portal_admin_link');

/** تعديل إيميل الطالب في Odoo (الخدمة بتبعت إشعار للإيميل الجديد). مالوش حساب على الموقع = بيتعمله */
function fajr_portal_admin_email() {
    if (!current_user_can('edit_users') || !check_admin_referer('fajr_portal_admin_email')) {
        wp_die('Not allowed');
    }
    $code = isset($_POST['code']) ? sanitize_text_field(wp_unslash($_POST['code'])) : '';
    $email = isset($_POST['email']) ? strtolower(sanitize_email(wp_unslash($_POST['email']))) : '';
    if ($code === '' || !is_email($email)) {
        fajr_portal_admin_back($code, 'Please write a valid email.');
    }
    list($http, $data) = fajr_portal_admin_call('/portal/admin/email', array('code' => $code, 'email' => $email));
    if ($data['status'] === 'unchanged') {
        fajr_portal_admin_back($code, 'This is already the email in Odoo.');
    }
    if ($data['status'] !== 'updated') {
        fajr_portal_admin_back($code, $data['status'] === 'not_found' ? 'The student was not found in Odoo.' : 'Odoo could not be updated right now. Nothing was changed.');
    }
    list($user_id, $created) = fajr_portal_account_for_email($email);
    fajr_portal_log('Admin ' . get_current_user_id() . ' changed a student email in Odoo' . ($created ? ' (new WordPress account ' . $user_id . ')' : ''));
    fajr_portal_admin_back($code, 'Email changed in Odoo' . (!empty($data['warnings']) ? ', but the notification email could not be sent.' : ' and the new email was told.')
        . ($created ? ' A website account was created for it.' : ''));
}
add_action('admin_post_fajr_portal_admin_email', 'fajr_portal_admin_email');

function fajr_portal_admin_decide() {
    $id = isset($_POST['id']) ? sanitize_key(wp_unslash($_POST['id'])) : '';
    if (!current_user_can('edit_users') || !check_admin_referer('fajr_portal_decide_' . $id)) {
        wp_die('Not allowed');
    }
    $approve = isset($_POST['decision']) && $_POST['decision'] === 'approve';
    $ok = fajr_link_request_decide($id, $approve, get_current_user_id());
    wp_safe_redirect(admin_url('admin.php?page=fajr-portal&done=' . rawurlencode($ok ? ($approve ? 'Approved: the student was added and the account was emailed.' : 'Rejected: the account was emailed.') : 'This request was already handled.')));
    exit;
}
add_action('admin_post_fajr_portal_decide', 'fajr_portal_admin_decide');

function fajr_portal_admin_unlink() {
    $user_id = isset($_POST['user_id']) ? (int) $_POST['user_id'] : 0;
    if (!current_user_can('edit_users') || !current_user_can('edit_user', $user_id) || !check_admin_referer('fajr_portal_unlink_' . $user_id)) {
        wp_die('Not allowed');
    }
    $codes = isset($_POST['codes']) ? array_map('sanitize_text_field', (array) wp_unslash($_POST['codes'])) : array();
    $reset = !empty($_POST['reset']);
    if ($codes || $reset) {
        fajr_portal_unlink_codes($user_id, $codes, $reset);
        fajr_portal_log('Admin removed ' . count($codes) . ' linked code(s) from WordPress user ' . $user_id . ($reset ? ' and reset its students' : ''));
    }
    $user = get_userdata($user_id);
    wp_safe_redirect(admin_url('admin.php?page=fajr-portal&tab=accounts&q=' . rawurlencode($user ? $user->user_email : '')
        . '&done=' . rawurlencode('Saved.')));
    exit;
}
add_action('admin_post_fajr_portal_unlink', 'fajr_portal_admin_unlink');

/** هل الطالب جاي لشاشة الدخول من صفحة الدفع؟ (عشان رسالة المساعدة تقول "سجّل دخولك عشان تدفع") */
function fajr_portal_login_is_for_payment() {
    $to = isset($_REQUEST['redirect_to']) ? (string) wp_unslash($_REQUEST['redirect_to']) : '';
    $path = trim((string) parse_url($to, PHP_URL_PATH), '/');
    return $path !== '' && in_array(basename($path), fajr_portal_login_required_slugs(), true);
}

function fajr_portal_login_is_for_portal() {
    $to = isset($_REQUEST['redirect_to']) ? (string) wp_unslash($_REQUEST['redirect_to']) : '';
    return $to !== '' && strpos($to, untrailingslashit(fajr_portal_page_url())) === 0;
}

// رسالة على شاشة الدخول لما الطالب جاي من البوابة
// رسائل مساعدة للطلاب على شاشات ووردبريس (الدخول، إنشاء حساب، بعد التسجيل، نسيت كلمة المرور، تعيين كلمة المرور)
function fajr_portal_help_box($title, $lines) {
    $out = '<div class="fajr-help" style="background:#fff;border-left:4px solid #BA343A;padding:12px 14px;margin-bottom:16px;'
        . 'box-shadow:0 1px 1px rgba(0,0,0,.04);font-size:13px;line-height:1.55"><strong style="color:#252A51;font-size:14px">'
        . esc_html($title) . '</strong><ul style="margin:6px 0 0 18px;padding:0;list-style:disc">';
    foreach ($lines as $line) {
        $out .= '<li style="margin:3px 0">' . $line . '</li>'; // كل سطر HTML جاهز ومتأمن قبل كده
    }
    return $out . '</ul></div>';
}

function fajr_portal_login_help($message) {
    $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : 'login';
    $checkemail = isset($_GET['checkemail']) ? sanitize_key(wp_unslash($_GET['checkemail'])) : '';
    $register = get_option('users_can_register')
        ? '<a href="' . esc_url(wp_registration_url()) . '"><strong>Create an account</strong></a>' : 'Create an account';
    $lost = '<a href="' . esc_url(wp_lostpassword_url(fajr_portal_page_url())) . '">Forgot your password?</a>';

    if ($checkemail === 'registered' || $checkemail === 'confirm') {
        return $message . fajr_portal_help_box('Check your email', array(
            'We sent you an email with a link to <strong>set your password</strong>.',
            'Not in your inbox? Look in the <strong>Spam / Junk</strong> folder, and wait a few minutes.',
            'The link works for a limited time. If it expired, use ' . $lost,
            'After setting your password, log in here and you will go straight to your Student Portal.',
        ));
    }
    if ($action === 'register') {
        return $message . fajr_portal_help_box('Creating your Student Portal account', array(
            'Use <strong>the same email address you registered with at Fajr</strong> (the one that received your welcome email). '
                . 'This is how we find your student record.',
            'Username: any name you like (English letters and numbers).',
            'You do not choose a password here: we email you a link to set it.',
            'Parents: use your own email. You can add each child later in the portal with their student code.',
            'Already have an account? <a href="' . esc_url(wp_login_url(fajr_portal_page_url())) . '">Log in</a>',
        ));
    }
    if ($action === 'lostpassword' || $action === 'retrievepassword') {
        return $message . fajr_portal_help_box('Forgot your password?', array(
            'Enter the email address of your <strong>website</strong> account. We will email you a link to choose a new password.',
            'Check the <strong>Spam / Junk</strong> folder if it does not arrive within a few minutes.',
            'Your Moodle (learn.fajr.com) password is separate: this changes the website password only.',
        ));
    }
    if ($action === 'rp' || $action === 'resetpass') {
        return $message . fajr_portal_help_box('Choose your password', array(
            'Pick a password you will remember (at least 8 characters). It is for this website only.',
            'Then log in with your email or username and this password.',
        ));
    }
    if ($action === 'login' && fajr_portal_login_is_for_payment()) {
        return $message . fajr_portal_help_box('Log in to pay your fees', array(
            'Payments are made from your Student Portal account, so each payment is recorded for the right student.',
            'Log in with the email address (or username) of your <strong>website</strong> account: '
                . 'you will come back to the payment page right away.',
            'This account is <strong>separate from your Moodle (learn.fajr.com) account</strong>.',
            'No account yet? ' . $register . ' with the email you registered with at Fajr (parents: your own email, '
                . 'then add your children in the portal).',
            $lost,
        ));
    }
    if ($action === 'login') {
        return $message . fajr_portal_help_box('Student Portal', array(
            'Log in with the email address (or username) of your <strong>website</strong> account.',
            'This account is <strong>separate from your Moodle (learn.fajr.com) account</strong>: '
                . 'your Moodle password does not work here.',
            'No account yet? ' . $register . ' with the email you registered with at Fajr.',
            $lost,
        ));
    }
    return $message;
}
add_filter('login_message', 'fajr_portal_login_help');

// ===== شكل صفحة الدخول على هوية المركز (wp-login.php: الدخول، إنشاء حساب، نسيت كلمة المرور) =====
if (!defined('FAJR_LOGIN_LOGO')) {
    define('FAJR_LOGIN_LOGO', 'https://fajr.com/wp-content/uploads/2026/08/Fajr-Center.webp');
}
if (!defined('FAJR_LOGIN_LOGO_WHITE')) {
    define('FAJR_LOGIN_LOGO_WHITE', 'https://fajr.com/wp-content/uploads/2026/08/Wide-WH-Fajr-Center-Logo.webp');
}
function fajr_login_css() {
    $logo = esc_url(FAJR_LOGIN_LOGO);
    $white = esc_url(FAJR_LOGIN_LOGO_WHITE);
    return '@import url("https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800&display=swap");
html{background:#EBECF2}
body.login{background-attachment:fixed!important;--fl-navy:#252A51;--fl-red:#BA343A;--fl-light:#EBECF2;background:linear-gradient(160deg,#FCFCFC 0,#EBECF2 100%);
font-family:Tajawal,-apple-system,"Segoe UI",sans-serif;color:var(--fl-navy);min-height:100vh}
body.login #login{width:400px;max-width:calc(100% - 32px);padding:6vh 0 40px}
body.login h1 a{background:url(' . $logo . ') center/contain no-repeat;width:220px;height:100px;margin:0 auto 18px}
body.login form{background:linear-gradient(var(--fl-red),var(--fl-red)) top/100% 5px no-repeat,#fff;border:1px solid rgba(37,42,81,.10);border-radius:22px;overflow:hidden;
box-shadow:0 14px 40px rgba(37,42,81,.10);padding:28px 26px 30px;margin-top:16px}
body.login label{color:var(--fl-navy);font-size:15px;font-weight:500}
body.login input[type=text],body.login input[type=email],body.login input[type=password]{border:1px solid rgba(37,42,81,.22);
border-radius:12px;min-height:46px;padding:6px 14px;font-size:16px;box-shadow:none;background:#FCFCFC}
body.login input[type=text]:focus,body.login input[type=email]:focus,body.login input[type=password]:focus{border-color:var(--fl-navy);
box-shadow:0 0 0 3px rgba(37,42,81,.15);outline:0;background:#fff}
body.login .button.wp-hide-pw{min-height:46px;color:var(--fl-navy)}
body.login .button-primary{background:var(--fl-red);border:0;border-radius:999px;min-height:44px;padding:0 28px;font-size:16px;
font-weight:700;box-shadow:0 6px 18px rgba(186,52,58,.28);text-shadow:none;transition:background .15s}
body.login .button-primary:hover,body.login .button-primary:focus{background:#9c2131;box-shadow:0 6px 18px rgba(186,52,58,.35)}
body.login input[type=checkbox]:checked::before{filter:hue-rotate(140deg)}
body.login input[type=checkbox]{border-radius:5px;border-color:rgba(37,42,81,.35)}
body.login #nav,body.login #backtoblog{text-align:center;margin:18px 0 0;padding:0}
body.login #nav a,body.login #backtoblog a,body.login .privacy-policy-link{color:var(--fl-navy);font-weight:500}
body.login #nav a:hover,body.login #backtoblog a:hover,body.login a:hover{color:var(--fl-red)}
body.login a{color:var(--fl-red)}
body.login .message,body.login .notice,body.login #login_error{border-radius:14px;border-left:5px solid var(--fl-navy);
box-shadow:0 6px 20px rgba(37,42,81,.06);color:var(--fl-navy)}
body.login #login_error,body.login .notice-error{border-left-color:var(--fl-red)}
body.login .fajr-help{border-radius:16px!important;border-left:5px solid var(--fl-red)!important;box-shadow:0 6px 20px rgba(37,42,81,.06)!important;
font-size:14px!important;padding:16px 18px!important}
body.login .fajr-help strong{color:var(--fl-navy)}
body.login .language-switcher{display:none}
body.login .fajr-login-side{display:none}
@media (max-width:600px){body.login h1 a{width:170px;height:78px}body.login #login{padding-top:4vh}}
@media (min-width:960px){
body.login{display:flex;justify-content:flex-end;padding-left:42%;box-sizing:border-box}
body.login .fajr-login-side{position:fixed;left:0;top:0;bottom:0;width:42%;box-sizing:border-box;padding:60px;display:flex;flex-direction:column;
justify-content:space-between;color:#fff;border-right:6px solid var(--fl-red);
background:radial-gradient(circle at 85% 90%,rgba(186,52,58,.55),transparent 45%),radial-gradient(circle at 10% 0,rgba(255,255,255,.08),transparent 40%),var(--fl-navy)}
body.login .fajr-login-side img{width:230px;height:auto}
body.login .fajr-login-side h2{font:800 52px/1.15 Tajawal,sans-serif;margin:0 0 18px;color:#fff}
body.login .fajr-login-side p{font:500 21px/1.6 Tajawal,sans-serif;margin:0;opacity:.85;max-width:440px}
body.login .fajr-login-side ul{list-style:none;margin:28px 0 0;padding:0;display:flex;flex-wrap:wrap;gap:10px}
body.login .fajr-login-side li{background:rgba(255,255,255,.12);border-radius:999px;padding:7px 16px;font:500 16px Tajawal,sans-serif}
body.login .fajr-login-side small{font:400 14px Tajawal,sans-serif;opacity:.6}
body.login #login{margin:auto;padding:6vh 0}
}';
}
// login_head (أولوية متأخرة) عشان التنسيق ييجي بعد login.min.css بتاع ووردبريس اللي بيصفّر الـ padding
add_action('login_head', function () {
    echo '<style id="fajr-login">' . fajr_login_css() . '</style>';
}, 99);
add_action('login_header', function () {
    echo '<aside class="fajr-login-side" aria-hidden="true"><img src="' . esc_url(FAJR_LOGIN_LOGO_WHITE) . '" alt="">'
        . '<div><h2>Student Portal</h2><p>Your classes, grades, invoices and payments: everything you need at Fajr, in one place.</p>'
        . '<ul><li>My classes</li><li>My results</li><li>My invoices</li><li>Pay fees</li><li>Service requests</li></ul></div>'
        . '<small>Fajr Center for Arabic Language · since 1995</small></aside>';
});
add_filter('login_headerurl', function () { return home_url('/'); });
add_filter('login_headertext', function () { return 'Fajr Center for Arabic Language'; });

// إيميل الحساب الجديد: بدل رسالة ووردبريس القصيرة، شرح واضح + رابط تعيين كلمة المرور + رابط البوابة
function fajr_portal_new_user_email($email, $user, $blogname = '') {
    if (!is_array($email) || !($user instanceof WP_User) || user_can($user, 'edit_posts')) {
        return $email;
    }
    $link = '';
    if (isset($email['message']) && preg_match('#https?://\S+action=rp\S*#', (string) $email['message'], $m)) {
        $link = rtrim($m[0], '>');
    }
    if ($link === '') {
        return $email; // شكل مش متوقع: نسيب رسالة ووردبريس زي ما هي
    }
    $email['subject'] = 'Your Fajr Student Portal account';
    $email['message'] = "Hello,\r\n\r\n"
        . "Your account on the Fajr website has been created.\r\n\r\n"
        . "Username: " . $user->user_login . "\r\n"
        . "Email: " . $user->user_email . "\r\n\r\n"
        . "1) Set your password (the link works for a limited time):\r\n" . $link . "\r\n\r\n"
        . "2) Then log in to your Student Portal to see your classes, results and invoices:\r\n" . fajr_portal_page_url() . "\r\n\r\n"
        . "Note: this website account is separate from your Moodle (learn.fajr.com) account.\r\n"
        . "Parents: add each child in the portal with \"+ Add a student\" and their student code.\r\n\r\n"
        . "Questions? Write to info@fajr.com\r\n\r\nFajr Center for Arabic Language";
    return $email;
}
add_filter('wp_new_user_notification_email', 'fajr_portal_new_user_email', 10, 3);

// الطالب بعد الدخول -> البوابة (الموظفين ومن ليهم صلاحيات تعديل مابيتأثروش)
add_filter('login_redirect', function ($redirect_to, $requested, $user) {
    if (!($user instanceof WP_User) || user_can($user, 'edit_posts')) {
        return $redirect_to;
    }
    $admin = admin_url();
    if ($requested === '' || strpos((string) $requested, $admin) === 0) {
        return fajr_portal_page_url();
    }
    return $redirect_to;
}, 20, 3);

/**
 * فورم الدفع اتعرض لحد مش عامل دخول (مثلًا الفورم محطوط في صفحة تانية، أو صفحة متخزنة في الكاش): بدل الفورم
 * بيظهر صندوق واضح "سجّل دخولك عشان تدفع"، فالطالب مايملاش الفورم ويفتكر إن فيه مشكلة.
 */
function fajr_ff_login_card() {
    $back = fajr_portal_payment_url() !== '' ? fajr_portal_payment_url() : home_url('/');
    $register = function_exists('wp_registration_url') ? wp_registration_url() : wp_login_url($back) . '&action=register';
    return '<div class="fajr-pay-login" style="max-width:560px;margin:24px auto;padding:28px 24px;background:#fff;'
        . 'border:1px solid rgba(37,42,81,.12);border-top:4px solid #BA343A;border-radius:20px;text-align:center;'
        . 'box-shadow:0 6px 24px rgba(37,42,81,.07);color:#252A51;font-family:Tajawal,sans-serif">'
        . '<h3 style="margin:0 0 8px;color:#252A51;font-size:22px">Log in to pay your fees</h3>'
        . '<p style="margin:0 0 18px;color:rgba(37,42,81,.75);font-size:15px;line-height:1.6">Payments are made from your '
        . 'Student Portal account, so each payment is recorded for the right student. After logging in you will come '
        . 'back to this page.</p>'
        . '<a href="' . esc_url(wp_login_url($back)) . '" style="display:inline-block;background:#BA343A;color:#fff;'
        . 'border-radius:999px;padding:11px 28px;font-weight:700;text-decoration:none;margin:4px">Log in</a>'
        . '<a href="' . esc_url($register) . '" style="display:inline-block;background:#fff;color:#252A51;'
        . 'border:1px solid #252A51;border-radius:999px;padding:10px 26px;font-weight:700;text-decoration:none;margin:4px">'
        . 'Create an account</a>'
        . '<p style="margin:16px 0 0;color:rgba(37,42,81,.7);font-size:13px">Use the same email you registered with at Fajr. '
        . 'Parents: your own email, then add your children in the Student Portal.</p></div>';
}
add_filter('do_shortcode_tag', function ($output, $tag, $attr = array()) {
    if ($tag !== 'fluentform' || is_user_logged_in() || !is_array($attr) || !isset($attr['id'])
        || !fajr_ff_login_required((int) $attr['id'])) {
        return $output;
    }
    if (fajr_qp_form((int) $attr['id'])) {
        // الدفع السريع: الفورم بيظهر، وفوقه تذكير إن الدخول بيظهّر الطلاب لوحدهم
        return '<div class="fajr-pay-login-hint" style="max-width:640px;margin:0 auto 18px;padding:12px 16px;background:#fff;'
            . 'border:1px solid rgba(37,42,81,.12);border-inline-start:4px solid #252A51;border-radius:14px;color:#252A51;'
            . 'font-family:Tajawal,sans-serif;font-size:15px">Have a Student Portal account? <a href="'
            . esc_url(wp_login_url(fajr_portal_payment_url() !== '' ? fajr_portal_payment_url() : home_url('/'))) . '" style="color:#BA343A;'
            . 'font-weight:700">Log in</a> and your students appear by themselves. Or pay below with the student code.</div>' . $output;
    }
    return fajr_ff_login_card();
}, 20, 3);

// تذكر رقم صفحة البوابة لما الشورت كود يتعرض (أسرع من البحث)
add_filter('do_shortcode_tag', function ($output, $tag) {
    if ($tag === 'fajr_student_portal' && is_page() && (int) get_option('fajr_portal_page_id') !== get_queried_object_id()) {
        update_option('fajr_portal_page_id', get_queried_object_id(), false);
    }
    return $output;
}, 10, 2);


// =====================================================================
// فورم الدفع لأكتر من طالب (ولي أمر): كبسولات "Pay for" + مبلغ لكل طالب
// =====================================================================
// في Fluent Forms (فورم الدفع):
//   - Checkbox اسمه pay_for، اختياراته قيمها 1..12 (العناوين بتتغير تلقائيًا لأسماء طلاب الحساب، والزيادة بتختفي)
//   - Custom Payment Amount لكل خانة: amount_1 .. amount_12، كل واحد يظهر بشرط إن pay_for فيه رقمه
// عند الإرسال بنحوّل الاختيارات لأكواد الطلاب ونحفظها في fajr_allocations، وسنيبت المدفوعات بيبعتها لـ Odoo كرصيد لكل طالب.
if (!defined('FAJR_FF_PAY_FOR_FIELD')) {
    define('FAJR_FF_PAY_FOR_FIELD', 'pay_for');
}
if (!defined('FAJR_FF_AMOUNT_PREFIX')) {
    define('FAJR_FF_AMOUNT_PREFIX', 'amount_');
}
if (!defined('FAJR_FF_MAX_SLOTS')) {
    define('FAJR_FF_MAX_SLOTS', 12); // أقصى عدد طلاب في دفعة واحدة (خانات amount_N / branch_N / qp_code_N في الفورم)، 1.16.1
}
//   - Dropdown لكل خانة: branch_1 .. branch_12 (الفرع اللي الدفعة رايحة له، إجباري)، يظهر بنفس شرط amount_N.
//     الاختيارات بتتملي تلقائيًا من القائمة دي (القيمة = كود الفرع اللي الخدمة بتفهمه)، فمش لازم تكتبها في الفورم.
if (!defined('FAJR_FF_BRANCH_PREFIX')) {
    define('FAJR_FF_BRANCH_PREFIX', 'branch_');
}
// أي حقل في الفورم Container Class بتاعه fajr-hidden مابيظهرش، وقيمته بتتبعت عادي
// (مثلًا خانة Email اللي إعدادات الدفع بتشترطها، بقيمة افتراضية {user.user_email})
function fajr_ff_hidden_css() {
    echo "<style id=\"fajr-hidden-fields\">.fajr-hidden{display:none!important}</style>\n";
}
add_action('wp_head', 'fajr_ff_hidden_css');

// خانة مخفية (Hidden Field) بالاسم ده في الفورم بتتملي وقت الإرسال بتفاصيل الدفعة: الكود - الفرع - المبلغ لكل طالب.
// تظهر في الإدخال، وتقدر تبعتها لـ Stripe من Payment Settings > Push Form Data to Stripe
if (!defined('FAJR_FF_DETAILS_FIELD')) {
    define('FAJR_FF_DETAILS_FIELD', 'payment_details');
}
function fajr_ff_branches() {
    return array('NCR' => 'Nasr City', 'HAY8' => 'Hay El Thamen (8th District)', 'DOK' => 'Dokki',
                 'MAD' => 'Maadi', 'ONL' => 'Online');
}

function fajr_ff_account_students() {
    return is_user_logged_in() ? fajr_portal_students_of(wp_get_current_user()) : array();
}

// كبسولات الطلاب: العنوان = اسم الطالب، والاختيارات اللي مالهاش طالب بتتشال
$fajr_ff_render_pay_for = function ($data, $form = null) {
    if (!is_array($data) || !isset($data['attributes']['name']) || $data['attributes']['name'] !== FAJR_FF_PAY_FOR_FIELD
        || !fajr_ff_login_required($form)) {
        return $data;
    }
    if (fajr_qp_mode($form)) {
        return fajr_ff_hide_field($data); // من غير دخول (أو حساب من غير طلاب): خانات الكود بدل الاختيار
    }
    $students = fajr_ff_account_students();
    if (!isset($data['settings']) || !is_array($data['settings'])) {
        $data['settings'] = array();
    }
    if (!is_user_logged_in()) {
        $data['settings']['help_message'] = 'Please log in to your Student Portal account first: your students will appear here.';
    } elseif (!$students) {
        $data['settings']['help_message'] = 'No student is linked to your account yet. Open the Student Portal and use "+ Add a student".';
    } else {
        $data['settings']['help_message'] = 'Tick each student you are paying for, then enter the amount for each. '
            . 'A child is missing? Add them in the Student Portal ("+ Add a student").';
    }
    if (isset($data['settings']['advanced_options']) && is_array($data['settings']['advanced_options'])) {
        $options = array();
        foreach ($data['settings']['advanced_options'] as $option) {
            $slot = isset($option['value']) ? (int) $option['value'] : 0;
            if ($slot >= 1 && isset($students[$slot - 1])) {
                $option['label'] = $students[$slot - 1]['name'] !== '' ? $students[$slot - 1]['name'] : $students[$slot - 1]['code'];
                $options[] = $option;
            }
        }
        $data['settings']['advanced_options'] = $options;
    }
    if (isset($data['options']) && is_array($data['options'])) { // شكل الإصدارات القديمة: value => label
        $options = array();
        foreach ($data['options'] as $value => $label) {
            $slot = (int) $value;
            if ($slot >= 1 && isset($students[$slot - 1])) {
                $options[$value] = $students[$slot - 1]['name'] !== '' ? $students[$slot - 1]['name'] : $students[$slot - 1]['code'];
            }
        }
        $data['options'] = $options;
    }
    return $data;
};
add_filter('fluentform/rendering_field_data_input_checkbox', $fajr_ff_render_pay_for, 10, 2);
add_filter('fluentform_rendering_field_data_input_checkbox', $fajr_ff_render_pay_for, 10, 2);

// عنوان خانة المبلغ: "Amount for <اسم الطالب>"
$fajr_ff_render_amount = function ($data, $form = null) {
    if (!is_array($data) || !isset($data['attributes']['name']) || !fajr_ff_login_required($form)) {
        return $data;
    }
    $name = (string) $data['attributes']['name'];
    if (strpos($name, FAJR_FF_AMOUNT_PREFIX) !== 0) {
        return $data;
    }
    $slot = (int) substr($name, strlen(FAJR_FF_AMOUNT_PREFIX));
    $students = fajr_ff_account_students();
    if ($slot >= 1 && isset($students[$slot - 1]) && isset($data['settings'])) {
        $who = $students[$slot - 1]['name'] !== '' ? $students[$slot - 1]['name'] : $students[$slot - 1]['code'];
        $data['settings']['label'] = 'Amount for ' . $who;
    }
    return $data;
};
add_filter('fluentform/rendering_field_data_custom_payment_component', $fajr_ff_render_amount, 10, 2);
add_filter('fluentform_rendering_field_data_custom_payment_component', $fajr_ff_render_amount, 10, 2);

// خانة الفرع: "Branch for <اسم الطالب>" والاختيارات من fajr_ff_branches()
$fajr_ff_render_branch = function ($data, $form = null) {
    if (!is_array($data) || !isset($data['attributes']['name']) || (!fajr_ff_login_required($form) && !fajr_qp_form($form))) {
        return $data;
    }
    $name = (string) $data['attributes']['name'];
    if (strpos($name, FAJR_FF_BRANCH_PREFIX) !== 0) {
        return $data;
    }
    if (!isset($data['settings']) || !is_array($data['settings'])) {
        $data['settings'] = array();
    }
    $slot = (int) substr($name, strlen(FAJR_FF_BRANCH_PREFIX));
    $students = fajr_ff_account_students();
    $branches = fajr_ff_branches();
    $current = '';
    if ($slot >= 1 && isset($students[$slot - 1])) {
        $who = $students[$slot - 1]['name'] !== '' ? $students[$slot - 1]['name'] : $students[$slot - 1]['code'];
        $data['settings']['label'] = 'Branch for ' . $who;
        $current = isset($students[$slot - 1]['branch']) ? (string) $students[$slot - 1]['branch'] : '';
    }
    if ($current !== '' && isset($branches[$current])) {
        // الفرع المسجل للطالب في Odoo هو الاختيار الأول، والدافع يقدر يغيّره
        $data['attributes']['value'] = $current;
        $data['settings']['help_message'] = 'Your branch on record: ' . $branches[$current]
            . '. Change it only if this payment is for another branch.';
    } elseif (fajr_qp_mode($form)) {
        $data['settings']['help_message'] = 'Filled in from the student code. Change it only if this payment is for another branch.';
    } else {
        $data['settings']['help_message'] = 'The branch this payment is for.';
    }
    $options = array();
    foreach (fajr_ff_branches() as $value => $label) {
        $options[] = array('label' => $label, 'value' => $value, 'calc_value' => '');
    }
    $data['settings']['advanced_options'] = $options;
    if (isset($data['options']) && is_array($data['options'])) { // شكل الإصدارات القديمة
        $data['options'] = fajr_ff_branches();
    }
    if (empty($data['settings']['placeholder'])) {
        $data['settings']['placeholder'] = '- Choose the branch -';
    }
    return $data;
};
add_filter('fluentform/rendering_field_data_select', $fajr_ff_render_branch, 10, 2);
add_filter('fluentform_rendering_field_data_select', $fajr_ff_render_branch, 10, 2);

/** الفرع المختار لخانة معينة (كود من fajr_ff_branches) أو '' */
function fajr_ff_branch_of($formData, $slot) {
    $raw = isset($formData[FAJR_FF_BRANCH_PREFIX . $slot]) ? $formData[FAJR_FF_BRANCH_PREFIX . $slot] : '';
    $raw = is_scalar($raw) ? strtoupper(trim((string) $raw)) : '';
    return array_key_exists($raw, fajr_ff_branches()) ? $raw : '';
}

/**
 * التوزيع من بيانات الفورم: array of array(student_code, amount, branch) أو رسالة خطأ (string).
 * لو الفورم مافيهوش pay_for (فورم لطالب واحد) بيرجع null.
 */
function fajr_ff_allocations($formData) {
    if (!is_array($formData) || !array_key_exists(FAJR_FF_PAY_FOR_FIELD, $formData)) {
        return null;
    }
    $students = fajr_ff_account_students();
    $slots = array_unique(array_map('intval', (array) $formData[FAJR_FF_PAY_FOR_FIELD]));
    // مبلغ لطالب مش مختار كان هيتدفع من غير ما يتسجل لحد: نرفضه (لو شروط ظهور الخانات في الفورم ناقصة)
    for ($slot = 1; $slot <= FAJR_FF_MAX_SLOTS; $slot++) {
        $raw = isset($formData[FAJR_FF_AMOUNT_PREFIX . $slot]) ? $formData[FAJR_FF_AMOUNT_PREFIX . $slot] : '';
        $raw = is_scalar($raw) ? str_replace(array(',', ' '), '', (string) $raw) : '';
        if (!in_array($slot, $slots, true) && is_numeric($raw) && (float) $raw > 0) {
            return 'You entered an amount for a student you did not select. Please select the student or clear the amount.';
        }
    }
    $allocations = array();
    foreach ($slots as $slot) {
        if ($slot < 1 || !isset($students[$slot - 1])) {
            return 'Please choose the student(s) you are paying for again.';
        }
        $raw = isset($formData[FAJR_FF_AMOUNT_PREFIX . $slot]) ? $formData[FAJR_FF_AMOUNT_PREFIX . $slot] : '';
        $raw = is_scalar($raw) ? str_replace(array(',', ' '), '', (string) $raw) : '';
        if (!is_numeric($raw) || (float) $raw <= 0) {
            return 'Please enter the amount for ' . ($students[$slot - 1]['name'] !== '' ? $students[$slot - 1]['name'] : $students[$slot - 1]['code']) . '.';
        }
        $branch = fajr_ff_branch_of($formData, $slot);
        if ($branch === '') {
            return 'Please choose the branch for ' . ($students[$slot - 1]['name'] !== '' ? $students[$slot - 1]['name'] : $students[$slot - 1]['code']) . '.';
        }
        $allocations[] = array('student_code' => $students[$slot - 1]['code'], 'amount' => round((float) $raw, 2),
                               'branch' => $branch);
    }
    return $allocations ? $allocations : 'Please choose at least one student to pay for.';
}

/** "كود - الفرع - المبلغ" لكل طالب، مفصولين بـ " | " (حد Stripe للقيمة الواحدة 500 حرف) */
function fajr_ff_details_text($allocations) {
    $branches = fajr_ff_branches();
    $parts = array();
    foreach ($allocations as $item) {
        $branch = isset($branches[$item['branch']]) ? $branches[$item['branch']] : $item['branch'];
        $parts[] = $item['student_code'] . ' - ' . $branch . ' - ' . $item['amount'];
    }
    $text = implode(' | ', $parts);
    return function_exists('mb_substr') ? mb_substr($text, 0, 500) : substr($text, 0, 500);
}

$fajr_ff_validate_pay_for = function ($errors, $formData = array(), $form = null, $fields = array()) {
    if (!fajr_ff_login_required($form) || !is_user_logged_in() || fajr_qp_mode($form)) {
        return $errors; // التحقق من الدخول في $fajr_ff_validate
    }
    $allocations = fajr_ff_allocations($formData);
    if (is_string($allocations)) {
        $errors = is_array($errors) ? $errors : array();
        $errors[FAJR_FF_PAY_FOR_FIELD] = array('fajr_pay_for' => $allocations);
    }
    return $errors;
};
add_filter('fluentform/validation_errors', $fajr_ff_validate_pay_for, 11, 4);
add_filter('fluentform_validation_errors', $fajr_ff_validate_pay_for, 11, 4);

// عند الحفظ: الأكواد الحقيقية للطلاب اللي اتدفع لهم (سنيبت المدفوعات بيقراها بعد ما الدفع يتم)
// ===== الدفع السريع من غير تسجيل دخول (فورم 9): الكود + الاسم مخفي للتأكيد، لحد 4 طلاب في دفعة واحدة =====
// فورمات الدفع اللي بتقبل الدفع السريع. بتشتغل بس لما الفورم فيه خانات qp_code_ فعلا، فلحد ما تتضاف لفورم 4
// يفضل زي ما هو (لازم دخول). فورم 4 بالخانات = فورم واحد: المسجل دخوله يختار طلابه، وغيره يكتب الكود
if (!defined('FAJR_QP_FORM_IDS')) {
    define('FAJR_QP_FORM_IDS', '4,9');
}
if (!defined('FAJR_QP_CODE_PREFIX')) {
    define('FAJR_QP_CODE_PREFIX', 'qp_code_'); // qp_code_1 .. qp_code_12، ومعاها amount_N و branch_N زي فورم 4
}
if (!defined('FAJR_QP_SLOTS')) {
    define('FAJR_QP_SLOTS', FAJR_FF_MAX_SLOTS);
}

function fajr_qp_form($form) {
    $id = is_object($form) && isset($form->id) ? (int) $form->id : (int) $form;
    if ($id <= 0 || !in_array($id, array_map('intval', array_filter(array_map('trim', explode(',', FAJR_QP_FORM_IDS)))), true)) {
        return false;
    }
    return fajr_qp_has_fields($id);
}

/** الفورم فيه خانة qp_code_1؟ (من جدول Fluent Forms، محفوظة 5 دقايق) */
function fajr_qp_has_fields($id) {
    static $known = array();
    if (isset($known[$id])) {
        return $known[$id];
    }
    $cached = get_transient('fajr_qp_fields_' . $id);
    if ($cached !== false) {
        return $known[$id] = ($cached === 'yes');
    }
    global $wpdb;
    $fields = $wpdb ? (string) $wpdb->get_var($wpdb->prepare("SELECT form_fields FROM {$wpdb->prefix}fluentform_forms WHERE id = %d", $id)) : '';
    $known[$id] = strpos($fields, '"' . FAJR_QP_CODE_PREFIX . '1"') !== false;
    set_transient('fajr_qp_fields_' . $id, $known[$id] ? 'yes' : 'no', 5 * MINUTE_IN_SECONDS);
    return $known[$id];
}

/** فورم الدفع ده للمسجل دخوله بطلابه (pay_for)؟ وإلا (فورم سريع) الدافع بيكتب الكود */
function fajr_ff_account_mode($form) {
    return fajr_ff_login_required($form) && is_user_logged_in() && fajr_ff_account_students();
}

function fajr_qp_mode($form) {
    return fajr_qp_form($form) && !fajr_ff_account_mode($form);
}

/** صفحة الدفع مفتوحة من غير دخول؟ (فورم الدفع الأساسي بقى فيه الدفع السريع) */
function fajr_qp_open_payment() {
    foreach (array_map('intval', explode(',', (string) FAJR_FF_LOGIN_REQUIRED_FORM_IDS)) as $id) {
        if ($id > 0 && fajr_qp_form($id)) {
            return true;
        }
    }
    return false;
}

function fajr_ff_hide_field($data) {
    if (!isset($data['settings']) || !is_array($data['settings'])) {
        $data['settings'] = array();
    }
    $data['settings']['container_class'] = trim((isset($data['settings']['container_class']) ? $data['settings']['container_class'] : '') . ' fajr-hidden');
    return $data;
}

// خانات الكود (qp_*) بتستخبى عن المسجل دخوله اللي طلابه ظاهرين في pay_for
$fajr_qp_render_fields = function ($data, $form = null) {
    if (is_array($data) && isset($data['attributes']['name']) && strpos((string) $data['attributes']['name'], 'qp_') === 0
        && fajr_qp_form($form) && fajr_ff_account_mode($form)) {
        return fajr_ff_hide_field($data);
    }
    return $data;
};
// خانة الإيميل في فورم الدفع مخفية (fajr-hidden) وبتتملا من حساب الطالب. الزائر مالوش حساب: لازم يشوفها ويكتبها،
// وإلا الفورم بيرفض الدفع بخطأ "This field is required" على خانة مش ظاهرة (الزرار يبان كأنه مابيشتغلش)
$fajr_qp_render_email = function ($data, $form = null) {
    if (is_array($data) && fajr_qp_mode($form) && isset($data['settings']['container_class'])
        && strpos((string) $data['settings']['container_class'], 'fajr-hidden') !== false) {
        $data['settings']['container_class'] = trim(str_replace('fajr-hidden', '', (string) $data['settings']['container_class']));
        $data['settings']['help_message'] = 'Your email: the payment receipt is sent here.';
    }
    return $data;
};
add_filter('fluentform/rendering_field_data_input_email', $fajr_qp_render_email, 15, 2);
add_filter('fluentform_rendering_field_data_input_email', $fajr_qp_render_email, 15, 2);

foreach (array('input_text', 'input_checkbox') as $fajr_qp_type) {
    add_filter('fluentform/rendering_field_data_' . $fajr_qp_type, $fajr_qp_render_fields, 15, 2);
    add_filter('fluentform_rendering_field_data_' . $fajr_qp_type, $fajr_qp_render_fields, 15, 2);
}

/** سؤال الخدمة عن كود: array(status, code, name (مخفي), branch). النتيجة بتتحفظ 10 دقايق */
function fajr_qp_lookup_code($typed) {
    $typed = trim(preg_replace('/\s+/u', ' ', (string) $typed));
    if (function_exists('mb_strlen') ? mb_strlen($typed) < 3 : strlen($typed) < 3) {
        return array('status' => 'not_found');
    }
    $key = 'fajr_qp_' . md5(strtolower($typed));
    $cached = get_transient($key);
    if (is_array($cached)) {
        return $cached;
    }
    if (!fajr_portal_secret_ok()) {
        return array('status' => 'error');
    }
    $token = fajr_portal_token(FAJR_PORTAL_SECRET, 'quickpay@fajr.com', 0, FAJR_PORTAL_TOKEN_TTL, null, '', array(), false, true);
    $response = wp_remote_post(fajr_portal_service_url('/portal/quick/lookup'), array('timeout' => 15,
        'body' => wp_json_encode(array('code' => $typed)),
        'headers' => array('X-Portal-Token' => $token, 'Accept' => 'application/json', 'Content-Type' => 'application/json')));
    $data = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($data) || !in_array(isset($data['status']) ? $data['status'] : '', array('ok', 'not_found', 'several'), true)) {
        fajr_portal_log('Quick pay lookup failed');
        return array('status' => 'error');
    }
    set_transient($key, $data, 10 * MINUTE_IN_SECONDS);
    return $data;
}

/** الزرار في المتصفح: الكود -> الاسم مخفي والفرع. محدود بـ 20 سؤال لكل IP كل 10 دقايق */
function fajr_qp_ajax_lookup() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $limit_key = 'fajr_qp_ip_' . md5($ip);
    $count = (int) get_transient($limit_key);
    if ($count >= 20) {
        wp_send_json(array('ok' => false, 'message' => 'Too many tries. Please wait a few minutes.'));
    }
    set_transient($limit_key, $count + 1, 10 * MINUTE_IN_SECONDS);
    $data = fajr_qp_lookup_code(isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '');
    if ($data['status'] === 'ok') {
        $branches = fajr_ff_branches();
        wp_send_json(array('ok' => true, 'code' => $data['code'], 'name' => $data['name'], 'branch' => $data['branch'],
            'branch_label' => isset($branches[$data['branch']]) ? $branches[$data['branch']] : ''));
    }
    wp_send_json(array('ok' => false, 'message' => $data['status'] === 'several' ? 'Several students have this number: please write the full student code.'
        : ($data['status'] === 'not_found' ? 'We could not find this student code. Please check it.' : 'We could not check the code right now. Please try again.')));
}
add_action('wp_ajax_fajr_qp_lookup', 'fajr_qp_ajax_lookup');
add_action('wp_ajax_nopriv_fajr_qp_lookup', 'fajr_qp_ajax_lookup');

/** التوزيع من فورم الدفع السريع: array(allocations) أو array(field => رسالة خطأ). null = الفورم القديم (خانة student بس) */
function fajr_qp_allocations($formData) {
    $has = false;
    for ($slot = 1; $slot <= FAJR_QP_SLOTS; $slot++) {
        $has = $has || array_key_exists(FAJR_QP_CODE_PREFIX . $slot, (array) $formData);
    }
    if (!$has) {
        return null;
    }
    $allocations = array();
    $errors = array();
    for ($slot = 1; $slot <= FAJR_QP_SLOTS; $slot++) {
        $typed = isset($formData[FAJR_QP_CODE_PREFIX . $slot]) && is_scalar($formData[FAJR_QP_CODE_PREFIX . $slot])
            ? trim((string) $formData[FAJR_QP_CODE_PREFIX . $slot]) : '';
        $raw = isset($formData[FAJR_FF_AMOUNT_PREFIX . $slot]) && is_scalar($formData[FAJR_FF_AMOUNT_PREFIX . $slot])
            ? str_replace(array(',', ' '), '', (string) $formData[FAJR_FF_AMOUNT_PREFIX . $slot]) : '';
        if ($typed === '' && ($raw === '' || (float) $raw == 0)) {
            continue;
        }
        if ($typed === '') {
            $errors[FAJR_QP_CODE_PREFIX . $slot] = 'Please write the student code for this amount.';
            continue;
        }
        $found = fajr_qp_lookup_code($typed);
        if ($found['status'] !== 'ok') {
            $errors[FAJR_QP_CODE_PREFIX . $slot] = $found['status'] === 'several' ? 'Several students have this number: please write the full student code.'
                : ($found['status'] === 'not_found' ? 'We could not find this student code. Please check it.' : 'We could not check the code right now. Please try again in a minute.');
            continue;
        }
        if (!is_numeric($raw) || (float) $raw <= 0) {
            $errors[FAJR_FF_AMOUNT_PREFIX . $slot] = 'Please enter the amount for ' . $found['code'] . '.';
            continue;
        }
        foreach ($allocations as $done) {
            if ($done['student_code'] === $found['code']) {
                $errors[FAJR_QP_CODE_PREFIX . $slot] = 'This student is already above. Put the whole amount on one line.';
                continue 2;
            }
        }
        $branch = fajr_ff_branch_of($formData, $slot);
        if ($branch === '') {
            $branch = array_key_exists((string) $found['branch'], fajr_ff_branches()) ? (string) $found['branch'] : '';
        }
        if ($branch === '') {
            $errors[FAJR_FF_BRANCH_PREFIX . $slot] = 'Please choose the branch for ' . $found['code'] . '.';
            continue;
        }
        $allocations[] = array('student_code' => $found['code'], 'amount' => round((float) $raw, 2), 'branch' => $branch);
    }
    if (!$errors && !$allocations) {
        $errors[FAJR_QP_CODE_PREFIX . '1'] = 'Please write the student code and the amount.';
    }
    return $errors ? array('errors' => $errors) : array('allocations' => $allocations);
}

$fajr_qp_validate = function ($errors, $formData = array(), $form = null, $fields = array()) {
    if (!fajr_qp_mode($form)) {
        return $errors;
    }
    $result = fajr_qp_allocations($formData);
    if (is_array($result) && isset($result['errors'])) {
        $errors = is_array($errors) ? $errors : array();
        foreach ($result['errors'] as $field => $message) {
            $errors[$field] = array('fajr_qp' => $message);
        }
    }
    return $errors;
};
add_filter('fluentform/validation_errors', $fajr_qp_validate, 12, 4);
add_filter('fluentform_validation_errors', $fajr_qp_validate, 12, 4);

// عند الحفظ: الأكواد الكاملة اللي اتأكدت (سنيبت المدفوعات بيبعتها للخدمة) + علامة الدفع السريع (إيصال لكل طالب)
$fajr_qp_store = function ($formData, $formId = null, $inputConfigs = null) {
    if (!fajr_qp_mode($formId)) {
        return $formData;
    }
    $result = fajr_qp_allocations($formData);
    if (is_array($result) && isset($result['allocations'])) {
        $formData['fajr_allocations'] = wp_json_encode($result['allocations']);
        $formData['fajr_channel'] = 'quick';
        $formData[FAJR_STUDENT_CODE_FIELD] = $result['allocations'][0]['student_code'];
        $formData[FAJR_FF_DETAILS_FIELD] = fajr_ff_details_text($result['allocations']);
    }
    return $formData;
};
add_filter('fluentform/insert_response_data', $fajr_qp_store, 20, 3);
add_filter('fluentform_insert_response_data', $fajr_qp_store, 20, 3);

// ===== فورم 8 (التسجيل في مستوى/كورس جديد): مسجل دخول = كوده، زائر = "طالب قبل كده؟" نعم: الكود + الاسم مخفي، لا: اسم وإيميل وفرع =====
if (!defined('FAJR_ENTRY_FORM_IDS')) {
    define('FAJR_ENTRY_FORM_IDS', '8');
}
if (!defined('FAJR_ENTRY_QUESTION_FIELD')) {
    define('FAJR_ENTRY_QUESTION_FIELD', 'qp_registered'); // Radio: yes / no
}
if (!defined('FAJR_ENTRY_NAME_FIELD')) {
    define('FAJR_ENTRY_NAME_FIELD', 'names');
}
if (!defined('FAJR_ENTRY_EMAIL_FIELD')) {
    define('FAJR_ENTRY_EMAIL_FIELD', 'email_1');
}

function fajr_entry_form($form) {
    $id = is_object($form) && isset($form->id) ? (int) $form->id : (int) $form;
    return $id > 0 && in_array($id, array_map('intval', array_filter(array_map('trim', explode(',', FAJR_ENTRY_FORM_IDS)))), true);
}

// المسجل دخوله وحسابه مربوط بكود: السؤال بيستخبى وإجابته "yes"، فشروط الظهور في الفورم بتعرض كوده وتخبي الاسم والإيميل
$fajr_entry_render_question = function ($data, $form = null) {
    if (is_array($data) && isset($data['attributes']['name']) && $data['attributes']['name'] === FAJR_ENTRY_QUESTION_FIELD
        && fajr_entry_form($form) && fajr_ff_current_code() !== '') {
        $data['attributes']['value'] = 'yes';
        $data = fajr_ff_hide_field($data);
    }
    return $data;
};
add_filter('fluentform/rendering_field_data_input_radio', $fajr_entry_render_question, 15, 2);
add_filter('fluentform_rendering_field_data_input_radio', $fajr_entry_render_question, 15, 2);

function fajr_entry_value($formData, $field, $sub = '') {
    $value = isset($formData[$field]) ? $formData[$field] : '';
    if ($sub !== '' && is_array($value)) {
        $value = isset($value[$sub]) ? $value[$sub] : '';
    } elseif (is_array($value)) {
        $value = implode(' ', array_filter(array_map('strval', $value)));
    }
    return is_scalar($value) ? trim((string) $value) : '';
}

/** التحقق: array(field => رسالة) + الكود الكامل لو اتأكد */
function fajr_entry_check($formData) {
    if (fajr_ff_current_code() !== '') {
        return array(array(), fajr_ff_current_code()); // كوده المحفوظ ($fajr_ff_enforce بيثبته)
    }
    $answer = strtolower(fajr_entry_value($formData, FAJR_ENTRY_QUESTION_FIELD));
    $typed = fajr_entry_value($formData, FAJR_STUDENT_CODE_FIELD);
    if ($answer === 'yes' || ($answer === '' && $typed !== '')) {
        if ($typed === '') {
            return array(array(FAJR_STUDENT_CODE_FIELD => 'Please write your student number.'), '');
        }
        $found = fajr_qp_lookup_code($typed);
        if ($found['status'] !== 'ok') {
            return array(array(FAJR_STUDENT_CODE_FIELD => $found['status'] === 'several' ? 'Several students have this number: please write the full student code.'
                : ($found['status'] === 'not_found' ? 'We could not find this student code. Please check it, or choose "No".' : 'We could not check the code right now. Please try again in a minute.')), '');
        }
        return array(array(), $found['code']);
    }
    if ($answer === 'no') {
        $errors = array();
        if (fajr_entry_value($formData, FAJR_ENTRY_NAME_FIELD, 'first_name') === '' && fajr_entry_value($formData, FAJR_ENTRY_NAME_FIELD) === '') {
            $errors[FAJR_ENTRY_NAME_FIELD] = 'Please write your full name.';
        }
        if (!is_email(fajr_entry_value($formData, FAJR_ENTRY_EMAIL_FIELD))) {
            $errors[FAJR_ENTRY_EMAIL_FIELD] = 'Please write your email.';
        }
        return array($errors, '');
    }
    if (array_key_exists(FAJR_ENTRY_QUESTION_FIELD, (array) $formData)) {
        return array(array(FAJR_ENTRY_QUESTION_FIELD => 'Please tell us whether you are already a Fajr student.'), '');
    }
    return array(array(), ''); // فورم من غير السؤال: زي ما هو
}

$fajr_entry_validate = function ($errors, $formData = array(), $form = null, $fields = array()) {
    if (!fajr_entry_form($form)) {
        return $errors;
    }
    list($found, $code) = fajr_entry_check($formData);
    if ($found) {
        $errors = is_array($errors) ? $errors : array();
        foreach ($found as $field => $message) {
            $errors[$field] = array('fajr_entry' => $message);
        }
    }
    return $errors;
};
add_filter('fluentform/validation_errors', $fajr_entry_validate, 12, 4);
add_filter('fluentform_validation_errors', $fajr_entry_validate, 12, 4);

// عند الحفظ: الكود الكامل (لو كتب المسلسل بس) بيتسجل في الإدخال
$fajr_entry_store = function ($formData, $formId = null, $inputConfigs = null) {
    if (!fajr_entry_form($formId) || fajr_ff_current_code() !== '') {
        return $formData;
    }
    list($found, $code) = fajr_entry_check($formData);
    if (!$found && $code !== '') {
        $formData[FAJR_STUDENT_CODE_FIELD] = $code;
    }
    return $formData;
};
add_filter('fluentform/insert_response_data', $fajr_entry_store, 20, 3);
add_filter('fluentform_insert_response_data', $fajr_entry_store, 20, 3);

// السكربت الصغير بيتحط بس في الصفحة اللي فيها فورم الدفع السريع
add_filter('do_shortcode_tag', function ($output, $tag, $attr = array()) {
    if ($tag === 'fluentform' && is_array($attr) && isset($attr['id'])
        && (fajr_qp_form((int) $attr['id']) || fajr_entry_form((int) $attr['id']))) {
        $GLOBALS['fajr_qp_on_page'] = true;
    }
    return $output;
}, 10, 3);
// نفس العلامة لما الفورم بيتعرض من غير شورت كود (ودجت Elementor بتاع Fluent Forms، زي صفحة فورم 8)
$fajr_qp_mark_form = function ($form) {
    $id = is_object($form) && isset($form->id) ? (int) $form->id : 0;
    if ($id && (fajr_qp_form($id) || fajr_entry_form($id))) {
        $GLOBALS['fajr_qp_on_page'] = true;
    }
};
add_action('fluentform/before_form_render', $fajr_qp_mark_form, 10, 1);
add_action('fluentform_before_form_render', $fajr_qp_mark_form, 10, 1);
add_action('wp_footer', function () {
    if (empty($GLOBALS['fajr_qp_on_page'])) {
        return;
    }
    $url = esc_url(admin_url('admin-ajax.php'));
    echo '<style>.fajr-qp-note{display:block;margin-top:6px;font-size:14px;font-weight:600}.fajr-qp-note.is-ok{color:#252A51}'
        . '.fajr-qp-note.is-bad{color:#BA343A}</style><script>(function(){var P=' . wp_json_encode(FAJR_QP_CODE_PREFIX) . ';'
        . 'function note(i){var n=i.parentNode.querySelector(".fajr-qp-note");if(!n){n=document.createElement("span");n.className="fajr-qp-note";i.parentNode.appendChild(n);}return n;}'
        . 'function check(i){var v=i.value.trim(),n=note(i);if(v.length<3){n.textContent="";return;}n.className="fajr-qp-note";n.textContent="Checking…";'
        . 'fetch("' . $url . '?action=fajr_qp_lookup&code="+encodeURIComponent(v),{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){'
        . 'if(!d.ok){n.className="fajr-qp-note is-bad";n.textContent="✖ "+d.message;return;}'
        . 'n.className="fajr-qp-note is-ok";n.textContent="✔ "+d.code+" · "+d.name+(d.branch_label?" · "+d.branch_label:"");'
        . 'var slot=i.name.slice(P.length),f=i.form,b=f&&f.querySelector("[name=\'branch_"+slot+"\']");'
        . 'if(b&&d.branch&&!b.dataset.fajrTouched){b.value=d.branch;b.dispatchEvent(new Event("change",{bubbles:true}));}'
        . '}).catch(function(){n.className="fajr-qp-note is-bad";n.textContent="✖ We could not check the code right now.";});}'
        . 'document.addEventListener("change",function(e){var t=e.target;if(!t||!t.name)return;'
        . 'if(t.name.indexOf(P)===0||(t.name===' . wp_json_encode(FAJR_STUDENT_CODE_FIELD) . '&&!t.readOnly))check(t);else if(t.name.indexOf("branch_")===0&&e.isTrusted)t.dataset.fajrTouched="1";},true);})();</script>';
}, 20);

$fajr_ff_store_allocations = function ($formData, $formId = null, $inputConfigs = null) {
    if (!fajr_ff_login_required($formId) || !is_user_logged_in() || fajr_qp_mode($formId)) {
        return $formData;
    }
    $allocations = fajr_ff_allocations($formData);
    if (is_array($allocations)) {
        $formData['fajr_allocations'] = wp_json_encode($allocations);
        $formData[FAJR_STUDENT_CODE_FIELD] = $allocations[0]['student_code'];
        $formData[FAJR_FF_DETAILS_FIELD] = fajr_ff_details_text($allocations);
    }
    return $formData;
};
add_filter('fluentform/insert_response_data', $fajr_ff_store_allocations, 20, 3);
add_filter('fluentform_insert_response_data', $fajr_ff_store_allocations, 20, 3);
