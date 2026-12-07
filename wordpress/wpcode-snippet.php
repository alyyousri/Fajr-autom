<?php
/**
 * WPCode Snippet: إرسال بيانات فورم القبول (Fluent Forms) إلى Flask Webhook بتاع Fajr-autom
 * (Odoo + Moodle + Email)
 *
 * أونلاين: Odoo + Moodle + إيميل. أونسايت: Odoo بس في الفرع اللي الطالب اختاره (حقل branch) + إيميل بالكود.
 * السنيبت بيبعت كل الطلبات والسيرفر هو اللي بيقرر.
 *
 * حساب ووردبريس: كل طالب بيسجل في الفورم بيتعمل له حساب ووردبريس بإيميله (لو مش موجود)، ووردبريس بيبعتله
 * رابط يحط منه كلمة المرور (ده كمان بيثبت إن الإيميل بتاعه). لو Odoo عمل له طالب جديد دلوقتي، كود الطالب
 * بيتحفظ على الحساب، والبوابة والمدفوعات بتعرفه بيه. الطلاب القدام بيسجلوا في ووردبريس بنفسهم، والكود بيتحفظ
 * أول ما يفتحوا البوابة.
 *
 * نوع الـ Snippet في WPCode: PHP Snippet
 * استبدل السنيبت القديم بالكامل بهذا (ماتسيبش نسختين شغالين مع بعض).
 */

// ===== إعدادات أساسية - عدّل هنا بس =====
if (!defined('FAJR_WEBHOOK_URL')) {
    define('FAJR_WEBHOOK_URL', 'https://fajr-autom.onrender.com/webhook');
}
// إلزامي: نفس قيمة WEBHOOK_SECRET اللي في Render بالظبط.
// لازم تكون حروف إنجليزية وأرقام فقط (بدون عربي ولا مسافات ولا علامات تنصيص)، طويلة وعشوائية (32 حرف أو أكتر)
// لأنها بتتبعت في هيدر HTTP، والعربي مش هيطابق على السيرفر أبدًا.
if (!defined('FAJR_WEBHOOK_SECRET')) {
    define('FAJR_WEBHOOK_SECRET', '');
}
// Form ID بتاع فورم القبول (Fluent Forms > All Forms > الـ Shortcode: [fluentform id="X"])
// أكتر من فورم (مثلا نسخة الأون سايت): اكتب الأرقام بفاصلة، زي '5,9'
if (!defined('FAJR_LEVEL_TEST_FORM_ID')) {
    define('FAJR_LEVEL_TEST_FORM_ID', 5);
}
// إنشاء حساب ووردبريس تلقائي لكل طالب بيسجل في الفورم (false لإيقافه)
if (!defined('FAJR_CREATE_WP_ACCOUNTS')) {
    define('FAJR_CREATE_WP_ACCOUNTS', true);
}
if (!defined('FAJR_STUDENT_CODE_META')) {
    define('FAJR_STUDENT_CODE_META', 'fajr_student_code');
}

add_action('fluentform_submission_inserted', 'fajr_send_to_webhook', 20, 3);
add_action('fluentform_submission_inserted', 'fajr_create_wp_account', 30, 3);

/** أرقام فورمات القبول */
function fajr_admission_form_ids() {
    return array_values(array_filter(array_map('intval', explode(',', (string) FAJR_LEVEL_TEST_FORM_ID))));
}

if (!function_exists('fajr_student_code_of')) {
    function fajr_student_code_of($user_id) {
        return $user_id ? trim((string) get_user_meta((int) $user_id, FAJR_STUDENT_CODE_META, true)) : '';
    }
}

function fajr_log($message) {
    error_log('[Fajr Webhook] ' . $message);
}

function fajr_mask_email($email) {
    $parts = explode('@', (string) $email);
    return count($parts) === 2 ? substr($parts[0], 0, 2) . '***@' . $parts[1] : '***';
}

/**
 * Mapping: اسم الحقل اللي السيرفر محتاجه => أسماء ممكنة للحقل في الفورم (Fluent Forms)
 * الاسم الأول = الأساسي. الاسم بنقطة (names.first_name) معناه حقل جوه مجموعة.
 * لو اسم أي حقل في الفورم مختلف، ضيفه في القائمة بتاعته.
 */
function fajr_field_map() {
    return array(
        'first_name'     => array('first_name', 'names.first_name'),
        'last_name'      => array('last_name', 'names.last_name'),
        'arabic_name'    => array('arabic_name'),
        'mobile'         => array('mobile', 'phone'),
        'email'          => array('email'),
        // Date of birth في فورم القبول: Name Attribute = datetime_1
        'birth_date'     => array('birth_date', 'date_of_birth', 'datetime_1'),
        // اسم حقل الجنس في فورم القبول (Name Attribute في Fluent Forms) هو input_radio
        'gender'         => array('gender', 'input_radio'),
        // Study Mode في فورم القبول: Name Attribute = input_radio_1 (Online / On-site)
        'study_mode'     => array('study_mode', 'studyMode', 'study_type', 'input_radio_1'),
        // الفرع للأونسايت: Preferred Branch (Dropdown بالقيم NCR / HAY8 / DOK / MAD)، Name Attribute = dropdown
        'branch'         => array('branch', 'onsite_branch', 'dropdown'),
        // "Are you currently in Egypt...?" (للأونسايت): لو مش في مصر مفيش فرع، والطالب بيتسجل على مدينة نصر
        'in_egypt'       => array('in_egypt', 'input_radio_2'),
        // Nationality (Country list): كود الدولة زي EG
        'nationality'    => array('nationality', 'country-list_1'),
        // موعد اختبار تحديد المستوى اللي الطالب اختاره من الكالندر (اختياري)
        // كالندر الحجز (Fluent Booking) في الفورم: Name Attribute = fcal_booking
        'placement_slot' => array('placement_slot', 'placement_date', 'exam_date', 'fcal_booking'),
    );
}

/** يجيب قيمة حقل من بيانات الفورم، ويجرب كل الأسماء الممكنة بالترتيب */
function fajr_get_field($data, $candidates) {
    foreach ($candidates as $path) {
        $value = $data;
        foreach (explode('.', $path) as $part) {
            if (is_array($value) && array_key_exists($part, $value)) {
                $value = $value[$part];
            } else {
                $value = null;
                break;
            }
        }
        if (is_array($value)) {
            $value = implode(' ', array_filter($value, 'is_scalar'));
        }
        if (is_scalar($value) && trim((string) $value) !== '') {
            return sanitize_text_field((string) $value);
        }
    }
    return '';
}

/**
 * احتياطي: لو حقل نوع الدراسة اسمه مش في القائمة، ندور على أي حقل قيمته بالظبط Online أو On-site.
 * بيرجع array(اسم الحقل، القيمة) أو array(null, '').
 */
function fajr_detect_study_mode($data) {
    foreach ($data as $key => $value) {
        if (!is_string($value)) {
            continue;
        }
        $normalized = strtolower(preg_replace('/[\s\-_]+/', '', trim($value)));
        if ($normalized === 'online' || $normalized === 'onsite') {
            return array($key, $value);
        }
    }
    return array(null, '');
}

/**
 * احتياطي: لو حقل الجنس اسمه مش في القائمة، ندور على أي حقل قيمته بالظبط Male أو Female (أو ذكر / أنثى).
 * بيشيل الحروف الخفية (زي علامة RTL) قبل المقارنة. بيرجع array(اسم الحقل، القيمة) أو array(null, '').
 */
function fajr_detect_gender($data) {
    $known = array('male', 'female', 'ذكر', 'أنثى', 'انثى', 'أنثي');
    foreach ($data as $key => $value) {
        if (!is_string($value)) {
            continue;
        }
        $clean = preg_replace('/[\p{Cf}\s\-_]+/u', '', trim($value));
        if (is_string($clean) && in_array(strtolower($clean), $known, true)) {
            return array($key, $value);
        }
    }
    return array(null, '');
}

// ملفات فورم القبول اللي بتتحفظ على الطالب في Odoo: Name Attribute => اسم المرفق
if (!defined('FAJR_ATTACHMENT_FIELDS')) {
    define('FAJR_ATTACHMENT_FIELDS', 'personal_photo:Personal photo,Passport_Copy:Passport copy');
}
if (!defined('FAJR_ATTACHMENT_MAX_BYTES')) {
    define('FAJR_ATTACHMENT_MAX_BYTES', 8 * 1024 * 1024);
}

/**
 * ملفات الفورم (رابط في الموقع) -> array of array(name, data base64). بنقرأ الملف من مجلد الرفع على السيرفر نفسه
 * (مش بنحمّله من رابط)، وأي ملف أكبر من الحد أو برّه مجلد الرفع بيتساب ويتسجل في اللوج.
 */
function fajr_registration_attachments($formData) {
    $files = array();
    $uploads = function_exists('wp_upload_dir') ? wp_upload_dir() : array();
    $baseurl = isset($uploads['baseurl']) ? preg_replace('#^https?:#', '', $uploads['baseurl']) : '';
    $basedir = isset($uploads['basedir']) ? $uploads['basedir'] : '';
    foreach (explode(',', (string) FAJR_ATTACHMENT_FIELDS) as $pair) {
        list($field, $label) = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');
        if ($field === '' || empty($formData[$field])) {
            continue;
        }
        $urls = is_array($formData[$field]) ? $formData[$field] : array($formData[$field]);
        foreach (array_slice(array_values(array_filter($urls, 'is_string')), 0, 2) as $i => $url) {
            $path = preg_replace('#^https?:#', '', $url);
            if ($baseurl === '' || strpos($path, $baseurl . '/') !== 0) {
                fajr_log("Attachment {$field} skipped: not in the uploads folder");
                continue;
            }
            $file = realpath($basedir . substr($path, strlen($baseurl)));
            if (!$file || strpos($file, realpath($basedir)) !== 0 || !is_file($file)) {
                fajr_log("Attachment {$field} skipped: file not found");
                continue;
            }
            if (filesize($file) > FAJR_ATTACHMENT_MAX_BYTES) {
                fajr_log("Attachment {$field} skipped: larger than " . round(FAJR_ATTACHMENT_MAX_BYTES / 1048576) . ' MB');
                continue;
            }
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $files[] = array(
                'name' => ($label !== '' ? $label : $field) . ($i ? ' ' . ($i + 1) : '') . ($ext !== '' ? '.' . $ext : ''),
                'data' => base64_encode((string) file_get_contents($file)),
            );
        }
    }
    return $files;
}

function fajr_send_to_webhook($entryId, $formData, $form) {

    // نشتغل بس على فورم القبول. أي فورم تاني بيتسجل في اللوج بس (رقمه، بدون أي بيانات)
    // عشان لو الرقم اتغير نلاحظ فورًا بدل ما السنيبت يسكت.
    if (!in_array((int) $form->id, fajr_admission_form_ids(), true)) {
        fajr_log('Ignored form id=' . (int) $form->id . ' (admission form ids: ' . implode(',', fajr_admission_form_ids()) . ')');
        return;
    }

    if (FAJR_WEBHOOK_SECRET === '') {
        fajr_log('FAJR_WEBHOOK_SECRET is empty - request NOT sent (the server would reject it with 403)');
        return;
    }
    // الهيدرز لازم تكون ASCII: سر فيه عربي أو مسافات مش هيطابق على السيرفر (403) حتى لو متطابق بالحرف
    if (!preg_match('/^[\x21-\x7E]+$/', FAJR_WEBHOOK_SECRET)) {
        fajr_log('FAJR_WEBHOOK_SECRET must contain only English letters, digits and symbols (no Arabic, no spaces) - request NOT sent');
        return;
    }

    // ===== بناء الـ payload من الفورم =====
    $payload = array();
    foreach (fajr_field_map() as $target => $candidates) {
        $payload[$target] = fajr_get_field($formData, $candidates);
    }
    $payload['email'] = sanitize_email($payload['email']);

    // نوع الدراسة: لازم يوصل للسيرفر (Online / On-site)
    if ($payload['study_mode'] === '') {
        list($detected_key, $detected_value) = fajr_detect_study_mode($formData);
        if ($detected_key !== null) {
            $payload['study_mode'] = sanitize_text_field($detected_value);
            fajr_log("study_mode found in field '{$detected_key}' (not in the mapping). Add '{$detected_key}' to fajr_field_map() to silence this notice.");
        } else {
            fajr_log('study_mode NOT FOUND - request NOT sent. Fields received: ' . implode(', ', array_keys($formData)));
            return;
        }
    }

    // الجنس إلزامي في Odoo. لو اسم الحقل مش في الـ mapping ندور عليه بقيمته (Male / Female)
    if ($payload['gender'] === '') {
        list($gender_key, $gender_value) = fajr_detect_gender($formData);
        if ($gender_key !== null) {
            $payload['gender'] = sanitize_text_field($gender_value);
            fajr_log("gender found in field '{$gender_key}' (not in the mapping). Add '{$gender_key}' to fajr_field_map() to silence this notice.");
        }
    }

    // العنوان (للأونسايت): حقل Address في Fluent Forms اسمه address_1
    $address = isset($formData['address_1']) && is_array($formData['address_1']) ? $formData['address_1'] : array();
    $payload['address'] = array();
    foreach (array('address_line_1' => 'street', 'address_line_2' => 'street2', 'city' => 'city', 'state' => 'state', 'zip' => 'zip') as $from => $to) {
        if (isset($address[$from]) && is_scalar($address[$from]) && trim((string) $address[$from]) !== '') {
            $payload['address'][$to] = sanitize_text_field((string) $address[$from]);
        }
    }
    // الصورة الشخصية وصورة الجواز (للأونسايت): بتتبعت كملفات وبتتحفظ مرفقات على الطالب في Odoo
    $payload['attachments'] = fajr_registration_attachments($formData);

    // أي حقل أساسي ملقيناهوش في الفورم: بنسجل أسماؤهم + أسماء كل حقول الفورم (بدون قيم)
    // عشان نعرف الاسم الصحيح ونضيفه في fajr_field_map()
    $missing = array();
    foreach (array('first_name', 'last_name', 'email', 'mobile', 'birth_date', 'gender', 'study_mode') as $target) {
        if ($payload[$target] === '') {
            $missing[] = $target;
        }
    }
    if ($missing) {
        fajr_log('No value found for: ' . implode(', ', $missing) . ' | Field names in the form data: ' . implode(', ', array_keys($formData)));
    }

    // لوج بدون بيانات شخصية: أسماء الحقول اللي اتبعتت + إيميل مخفي جزئيًا
    fajr_log('Sending: fields=' . implode(',', array_keys(array_filter($payload))) . ' email=' . fajr_mask_email($payload['email'])
        . ' files=' . count($payload['attachments']));

    // ===== الإرسال =====
    $response = wp_remote_post(FAJR_WEBHOOK_URL, array(
        'timeout'     => 40, // ثواني - السيرفر بيكلم Odoo و Moodle و Brevo، وممكن معاه ملفات
        'headers'     => array(
            'Content-Type'    => 'application/json',
            'X-Webhook-Token' => FAJR_WEBHOOK_SECRET,
        ),
        'body'        => wp_json_encode($payload),
        'data_format' => 'body',
    ));

    // ===== نتيجة الطلب =====
    if (is_wp_error($response)) {
        fajr_log('ERROR: ' . $response->get_error_message());
        return;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $body        = wp_remote_retrieve_body($response);

    if ($status_code >= 200 && $status_code < 300) {
        // status: success / exists / skipped (On-site) / partial (شوف warnings)
        fajr_log("OK ({$status_code}): {$body}");
        // fajr_create_wp_account (بعدها مباشرة) بياخد منه كود الطالب
        $GLOBALS['fajr_registration_results'][(int) $entryId] = json_decode($body, true);
    } else {
        fajr_log("FAILED ({$status_code}): {$body}");
    }
}


/**
 * بعد إرسال الفورم: حساب ووردبريس للطالب بإيميله لو مش موجود، ورابط تعيين كلمة المرور على الإيميل.
 * كود الطالب بيتحفظ على الحساب بس لو Odoo عمل الطالب دلوقتي (طالب جديد = كود خاص بيه أكيد). الطالب الموجود قبل كده
 * بيتربط أول ما يفتح البوابة، والبوابة بترفض لو الإيميل على أكتر من طالب.
 */
function fajr_create_wp_account($entryId, $formData, $form) {
    if (!FAJR_CREATE_WP_ACCOUNTS || !in_array((int) $form->id, fajr_admission_form_ids(), true)) {
        return;
    }
    $map   = fajr_field_map();
    $email = sanitize_email(fajr_get_field($formData, $map['email']));
    if (!is_email($email)) {
        return;
    }
    $user = get_user_by('email', $email);
    if ($user) {
        $user_id = (int) $user->ID; // عنده حساب: مابنبعتش حاجة
    } else {
        $login = sanitize_user($email, true);
        for ($i = 2; username_exists($login); $i++) {
            $login = sanitize_user($email, true) . '-' . $i;
        }
        $first = fajr_get_field($formData, $map['first_name']);
        $last  = fajr_get_field($formData, $map['last_name']);
        $user_id = wp_insert_user(array(
            'user_login'   => $login,
            'user_email'   => $email,
            'user_pass'    => wp_generate_password(32, true, true), // مؤقتة ومحدش يعرفها: الطالب بيحط كلمته من الرابط
            'first_name'   => $first,
            'last_name'    => $last,
            'display_name' => trim($first . ' ' . $last) !== '' ? trim($first . ' ' . $last) : $login,
            'role'         => get_option('default_role', 'subscriber'),
        ));
        if (is_wp_error($user_id)) {
            fajr_log('WordPress account NOT created for ' . fajr_mask_email($email) . ': ' . $user_id->get_error_code());
            return;
        }
        wp_new_user_notification($user_id, null, 'user'); // رابط تعيين كلمة المرور
        fajr_log('WordPress account created for ' . fajr_mask_email($email) . ' (user ' . (int) $user_id . ')');
    }

    $result = isset($GLOBALS['fajr_registration_results'][(int) $entryId]) ? $GLOBALS['fajr_registration_results'][(int) $entryId] : null;
    $odoo   = (is_array($result) && isset($result['odoo']) && is_array($result['odoo'])) ? $result['odoo'] : array();
    $code   = (!empty($odoo['success']) && empty($odoo['already_existed']) && !empty($odoo['student_code']))
        ? sanitize_text_field((string) $odoo['student_code']) : '';
    if ($code !== '' && fajr_student_code_of($user_id) === '') {
        update_user_meta($user_id, FAJR_STUDENT_CODE_META, $code);
        fajr_log('Student code saved on WordPress user ' . (int) $user_id);
    }
}
