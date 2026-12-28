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
        'email'          => array('email', 'email_1'),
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
        // فورم 8 (طالب جديد أونلاين): الكورس اللي اختاره، بيظهر في إيميل الترحيب بدل موعد الاختبار
        'requested_course' => array('requested_course'),
        // رقم الجواز وتاريخ انتهائه (بيتملوا لوحدهم من صورة الجواز والطالب بيأكدهم، أو بيكتبهم)
        'passport_no'      => array('passport_no'),
        'passport_expiry'  => array('passport_expiry'),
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

/**
 * بيانات الفورم -> البيانات اللي بتتبعت للخدمة (نفسها في التسجيل وفي إعادة محاولة Odoo من الطابور).
 * null = مفيش نوع دراسة (مابيتبعتش).
 */
function fajr_registration_payload($formData) {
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
            return null;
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

    return $payload;
}

function fajr_send_to_webhook($entryId, $formData, $form) {

    // نشتغل بس على فورم القبول. أي فورم تاني بيتسجل في اللوج بس (رقمه، بدون أي بيانات)
    // عشان لو الرقم اتغير نلاحظ فورًا بدل ما السنيبت يسكت. (فورم 8 ليها fajr_entry_register_online)
    if (!in_array((int) $form->id, fajr_admission_form_ids(), true)) {
        if (!in_array((int) $form->id, fajr_entry_form_ids(), true)) {
            fajr_log('Ignored form id=' . (int) $form->id . ' (admission form ids: ' . implode(',', fajr_admission_form_ids()) . ')');
        }
        return;
    }
    fajr_send_registration($entryId, $formData, (int) $form->id);
}

/** إرسال تسجيل طالب للخدمة (Odoo + Moodle + إيميل الترحيب). $formData بصيغة فورم القبول */
function fajr_send_registration($entryId, $formData, $formId) {

    if (FAJR_WEBHOOK_SECRET === '') {
        fajr_log('FAJR_WEBHOOK_SECRET is empty - request NOT sent (the server would reject it with 403)');
        return;
    }
    // الهيدرز لازم تكون ASCII: سر فيه عربي أو مسافات مش هيطابق على السيرفر (403) حتى لو متطابق بالحرف
    if (!preg_match('/^[\x21-\x7E]+$/', FAJR_WEBHOOK_SECRET)) {
        fajr_log('FAJR_WEBHOOK_SECRET must contain only English letters, digits and symbols (no Arabic, no spaces) - request NOT sent');
        return;
    }

    $payload = fajr_registration_payload($formData);
    if ($payload === null) {
        return;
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
        // مهلة انتظار أو الخدمة واقعة: Odoo يتعاد من الطابور (Moodle والإيميل ممكن يكونوا اتعملوا أو لأ)
        fajr_odoo_queue_add($entryId, (int) $formId, 'no_response');
        return;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $body        = wp_remote_retrieve_body($response);

    if ($status_code >= 200 && $status_code < 300) {
        // status: success / exists / skipped (On-site) / partial (شوف warnings)
        fajr_log("OK ({$status_code}): {$body}");
        // fajr_create_wp_account (بعدها مباشرة) بياخد منه كود الطالب
        $result = json_decode($body, true);
        $GLOBALS['fajr_registration_results'][(int) $entryId] = $result;
        if (is_array($result) && (isset($result['status']) ? $result['status'] : '') !== 'skipped'
            && (empty($result['odoo']) || empty($result['odoo']['success']))) {
            fajr_odoo_queue_add($entryId, (int) $formId, 'odoo_failed');
        }
    } else {
        fajr_log("FAILED ({$status_code}): {$body}");
        if ($status_code >= 500) {
            fajr_odoo_queue_add($entryId, (int) $formId, 'no_response');
        }
    }
}


/**
 * بعد إرسال الفورم: حساب ووردبريس للطالب بإيميله لو مش موجود، ورابط تعيين كلمة المرور على الإيميل.
 * كود الطالب بيتحفظ على الحساب بس لو Odoo عمل الطالب دلوقتي (طالب جديد = كود خاص بيه أكيد). الطالب الموجود قبل كده
 * بيتربط أول ما يفتح البوابة، والبوابة بترفض لو الإيميل على أكتر من طالب.
 */
function fajr_create_wp_account($entryId, $formData, $form) {
    if (!in_array((int) $form->id, fajr_admission_form_ids(), true)) {
        return;
    }
    fajr_create_account_for($entryId, $formData);
}

/** حساب ووردبريس للطالب (بإيميله) + كوده لو Odoo عمله دلوقتي. $formData بصيغة فورم القبول */
function fajr_create_account_for($entryId, $formData) {
    if (!FAJR_CREATE_WP_ACCOUNTS) {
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


/* =====================================================================
 * فورم 8 (التسجيل في مستوى/كورس جديد): الزائر اللي قال "مش طالب قبل كده" بيتسجل زي فورم القبول بالظبط (2026-12-21):
 *   أونلاين: Odoo + Moodle + كورس تحديد المستوى + إيميل الترحيب (فيه الكورس اللي اختاره) + حساب ووردبريس.
 *   أونسايت (فرع NCR / HAY8 / DOK / MAD): Odoo في فرعه + إيميل الترحيب بالكود + حساب ووردبريس، من غير Moodle.
 * الخانات بنفس أسماء فورم القبول (datetime_1، input_radio، country-list_1، arabic_name، address_1، ...) عشان البيانات
 * توصل Odoo زي بعض. الطلاب القدام: زي ما هم.
 * ===================================================================== */
if (!defined('FAJR_ENTRY_REGISTER_ONLINE')) {
    define('FAJR_ENTRY_REGISTER_ONLINE', true);
}

function fajr_entry_form_ids() {
    $ids = defined('FAJR_ENTRY_FORM_IDS') ? FAJR_ENTRY_FORM_IDS : '8';
    return array_values(array_filter(array_map('intval', explode(',', (string) $ids))));
}

/** فورم 8 -> بيانات بصيغة فورم القبول لطالب جديد أونلاين، أو null (طالب قديم، أونسايت، أو ناقص) */
function fajr_entry_registration_data($formData) {
    $answer = isset($formData['qp_registered']) && is_scalar($formData['qp_registered'])
        ? strtolower(trim((string) $formData['qp_registered'])) : '';
    if ($answer !== 'no') {
        return null;
    }
    $site = fajr_entry_branch_code(fajr_get_field($formData, array('dropdown_1', 'branch')));
    if ($site === '') {
        return null;
    }
    $data = $formData;
    unset($data['dropdown'], $data['dropdown_1']); // dropdown هنا هو الكورس (في فورم القبول هو الفرع)
    $data['study_mode'] = $site === 'ONLINE' ? 'Online' : 'On-site';
    $data['branch'] = $site === 'ONLINE' ? '' : $site;
    $data['requested_course'] = fajr_get_field($formData, array('dropdown'));
    if (empty($data['email'])) {
        $data['email'] = fajr_get_field($formData, array('email_1'));
    }
    // الاسم: حقل Name (first/last) أو اسم كامل في خانة واحدة
    $first = fajr_get_field($formData, array('first_name', 'names.first_name'));
    $last = fajr_get_field($formData, array('last_name', 'names.last_name'));
    if ($first === '' && isset($formData['names']) && is_scalar($formData['names'])) {
        $first = sanitize_text_field((string) $formData['names']);
    }
    if ($last === '' && preg_match('/^(\S+)\s+(.+)$/u', $first, $m)) {
        $first = $m[1];
        $last = $m[2];
    }
    $data['first_name'] = $first;
    $data['last_name'] = $last;
    if ($first === '' || !is_email(sanitize_email($data['email']))) {
        return null;
    }
    return $data;
}

/** خانة الفرع في فورم 8 -> ONLINE / NCR / HAY8 / DOK / MAD أو '' (القيمة أو الاسم المكتوب) */
function fajr_entry_branch_code($value) {
    $v = strtolower(trim((string) $value));
    if ($v === '') {
        return '';
    }
    if (preg_match('/online|أون\s*لاين|اون\s*لاين/iu', $v)) {
        return 'ONLINE';
    }
    $codes = array('ncr' => 'NCR', 'hay8' => 'HAY8', 'dok' => 'DOK', 'mad' => 'MAD');
    if (isset($codes[$v])) {
        return $codes[$v];
    }
    foreach (array('/nasr|نصر/u' => 'NCR', '/hay|8th|eighth|thamen|الثامن/u' => 'HAY8', '/dok+i|الدقي/u' => 'DOK',
                   '/ma+d+i|المعادي/u' => 'MAD') as $pattern => $code) {
        if (preg_match($pattern, $v)) {
            return $code;
        }
    }
    return '';
}

/** بيانات أي إدخال بصيغة فورم القبول (للطابور والتسجيل اليدوي)، أو null لو مش تسجيل طالب جديد */
function fajr_registration_form_data($formId, $formData) {
    if (in_array((int) $formId, fajr_admission_form_ids(), true)) {
        return $formData;
    }
    if (in_array((int) $formId, fajr_entry_form_ids(), true)) {
        return fajr_entry_registration_data($formData);
    }
    return null;
}

function fajr_entry_register_online($entryId, $formData, $form) {
    if (!FAJR_ENTRY_REGISTER_ONLINE || !in_array((int) $form->id, fajr_entry_form_ids(), true)) {
        return;
    }
    if (function_exists('is_user_logged_in') && is_user_logged_in() && fajr_student_code_of(get_current_user_id()) !== '') {
        return; // طالب مسجل دخول بكوده
    }
    $data = fajr_entry_registration_data($formData);
    if ($data === null) {
        return;
    }
    fajr_log('Form ' . (int) $form->id . ' entry ' . (int) $entryId . ': new online student - registering like the admission form');
    fajr_send_registration($entryId, $data, (int) $form->id);
    fajr_create_account_for($entryId, $data);
}
add_action('fluentform_submission_inserted', 'fajr_entry_register_online', 25, 3);

/* =====================================================================
 * تعبئة البيانات من صورة الجواز (2026-12-22): أول ما الطالب يرفع صورة الجواز في فورم القبول أو فورم 8، الصفحة
 * بتبعتها (مصغّرة) لووردبريس، وووردبريس بيبعتها لخدمة القراءة المجانية (FAJR_OCR_URL)، ولو سطري الجواز اتقروا
 * وأرقام التحقق صح، الخانات الفاضية بتتملى (رقم الجواز، الانتهاء، الميلاد، الجنس، الاسم) والطالب بيراجعها ويصحح.
 * ولو ماتقريتش، مفيش حاجة بتتغير والطالب بيكتب زي الأول. الصورة مابتتحفظش في الخدمة.
 * ===================================================================== */
if (!defined('FAJR_OCR_URL')) {
    define('FAJR_OCR_URL', ''); // مثلاً http://127.0.0.1:8100 (الخدمة على سيرفر الموقع)؛ فارغ = الميزة معطلة
}
if (!defined('FAJR_PASSPORT_FIELD')) {
    define('FAJR_PASSPORT_FIELD', 'Passport_Copy');
}

function fajr_passport_form($form) {
    $id = is_object($form) && isset($form->id) ? (int) $form->id : (int) $form;
    return $id > 0 && in_array($id, array_merge(fajr_admission_form_ids(), fajr_entry_form_ids()), true);
}

$fajr_passport_mark = function ($form) {
    if (fajr_passport_form($form)) {
        $GLOBALS['fajr_passport_on_page'] = true;
    }
};
add_action('fluentform/before_form_render', $fajr_passport_mark, 10, 1);
add_action('fluentform_before_form_render', $fajr_passport_mark, 10, 1);

function fajr_passport_ajax() {
    check_ajax_referer('fajr_passport', 'nonce');
    if (FAJR_OCR_URL === '' || FAJR_WEBHOOK_SECRET === '') {
        wp_send_json(array('status' => 'off'));
    }
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $key = 'fajr_pp_' . md5($ip);
    $count = (int) get_transient($key);
    if ($count >= 10) {
        wp_send_json(array('status' => 'limit')); // 10 صور في الساعة لكل زائر
    }
    set_transient($key, $count + 1, HOUR_IN_SECONDS);
    $upload = isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : null;
    if ($upload && (int) $upload['error'] === UPLOAD_ERR_OK && is_uploaded_file($upload['tmp_name'])
        && (int) $upload['size'] > 0 && (int) $upload['size'] <= 9 * 1024 * 1024) {
        // الطريقة الحالية (1.15.4): الصورة ملف مرفوع، ويحولها الخادم إلى base64 لخدمة القراءة
        $data = base64_encode((string) file_get_contents($upload['tmp_name']));
        $name = sanitize_file_name((string) $upload['name']);
    } else {
        // صفحات حُفظت في الكاش قبل 1.15.4 ما زالت ترسل الصورة نصاً base64 في الحقل data
        $data = isset($_POST['data']) ? preg_replace('/^data:[^,]*,/', '', (string) wp_unslash($_POST['data'])) : '';
        $name = isset($_POST['name']) ? sanitize_file_name(wp_unslash($_POST['name'])) : 'passport.jpg';
    }
    $name = $name !== '' ? $name : 'passport.jpg';
    if ($data === '' || strlen($data) > 12 * 1024 * 1024 || base64_decode($data, true) === false) {
        wp_send_json(array('status' => 'unreadable'));
    }
    $response = wp_remote_post(rtrim(FAJR_OCR_URL, '/') . '/read', array(
        'timeout' => 45, // الخدمة على سيرفر الموقع لا تنام، والقراءة نحو 5 ثوانٍ؛ مهلة أقصر لا تحجز عمليات PHP (1.15.6)
        'headers' => array('Content-Type' => 'application/json', 'X-Webhook-Token' => FAJR_WEBHOOK_SECRET),
        'body' => wp_json_encode(array('data' => $data, 'name' => $name)),
        'data_format' => 'body',
    ));
    $result = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($result) || (isset($result['status']) ? $result['status'] : '') !== 'ok') {
        fajr_log('Passport read: ' . (is_wp_error($response) ? 'no answer' : (is_array($result) && isset($result['status']) ? $result['status'] : 'bad answer')));
        wp_send_json(array('status' => 'unreadable'));
    }
    $out = array('status' => 'ok');
    foreach (array('number', 'birth_date', 'expiry_date', 'sex', 'surname', 'given_names') as $field) {
        $out[$field] = isset($result[$field]) ? sanitize_text_field((string) $result[$field]) : '';
    }
    wp_send_json($out);
}
add_action('wp_ajax_fajr_passport_read', 'fajr_passport_ajax');
add_action('wp_ajax_nopriv_fajr_passport_read', 'fajr_passport_ajax');

/**
 * هل خدمة القراءة على سيرفر الموقع نفسه (1.15.5، 2026-12-26)؟ عندئذ لا يراها متصفح الطالب، ولا توقظها الصفحة
 * لأنها لا تنام. مثال wp-config: define('FAJR_OCR_URL', 'http://127.0.0.1:8100');
 */
function fajr_ocr_is_local() {
    $host = strtolower((string) parse_url((string) FAJR_OCR_URL, PHP_URL_HOST));
    return in_array($host, array('127.0.0.1', 'localhost', '::1', '[::1]'), true);
}

function fajr_passport_script() {
    if (empty($GLOBALS['fajr_passport_on_page']) || FAJR_OCR_URL === '') {
        return;
    }
    $config = array(
        'ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('fajr_passport'),
        'ocr' => fajr_ocr_is_local() ? '' : rtrim(FAJR_OCR_URL, '/'), 'field' => FAJR_PASSPORT_FIELD,
    );
    ?>
<script>
(function(){
var C=<?php echo wp_json_encode($config); ?>;
if(C.ocr){try{fetch(C.ocr+'/health',{mode:'no-cors'}).catch(function(){});}catch(e){}} // إيقاظ خدمة Render النائمة (لا يلزم للخدمة المحلية)
function q(form,name){return form.querySelector('[name="'+name+'"]');}
// Fluent Forms يستبدل حقل الملف بعد رفعه، فتُحفظ مجموعة الحقل عند الاختيار، ويُعاد البحث عنها في الاستمارة إن انفصلت عن الصفحة
function groupOf(input){return input.closest('.ff-el-group')||input.parentNode;}
function note(at,text,ok){var box=at.box;
 if(!document.contains(box)){var el=at.form.querySelector('[data-name="'+C.field+'"],[name="'+C.field+'"],[name="'+C.field+'[]"]');if(el)box=at.box=groupOf(el);}
 var n=box.querySelector('.fajr-pp-note');
 if(!n){n=document.createElement('div');n.className='fajr-pp-note';n.style.cssText='margin-top:6px;font-size:14px';box.appendChild(n);}
 n.style.color=ok===false?'#b32d2e':(ok?'#1e7d32':'#555');n.textContent=text;}
function mark(el){el.style.background='#fff8d6';el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));}
function setText(form,name,value){var el=q(form,name);if(el&&value&&!el.value){el.value=value;mark(el);return 1;}return 0;}
function setDate(form,name,iso){var el=q(form,name);if(!el||!iso||el.value)return 0;var p=iso.split('-');
 if(el._flatpickr){el._flatpickr.setDate(new Date(+p[0],p[1]-1,+p[2]),true);}else{el.value=iso;}
 mark(el._flatpickr&&el._flatpickr.altInput?el._flatpickr.altInput:el);return 1;}
function setSex(form,sex){if(!sex)return 0;var radios=form.querySelectorAll('input[type=radio][name="input_radio"]');
 for(var i=0;i<radios.length;i++){if(radios[i].checked)return 0;}
 for(i=0;i<radios.length;i++){if(radios[i].value.toLowerCase()===sex.toLowerCase()){radios[i].checked=true;mark(radios[i]);return 1;}}return 0;}
function shrink(file,done){
 // تُرسل الصورة ملفاً لا نصاً (1.15.4): ModSecurity في الخادم يرفض أي طلب نصي فوق 1 ميجا بالرد 413، ونص base64 أكبر من الملف بالثلث
 if(file.type==='application/pdf'){return done(file.size>8*1024*1024?null:file);}
 if(!/^image\//.test(file.type))return done(null);
 var img=new Image(),url=URL.createObjectURL(file);
 img.onload=function(){var s=Math.min(1,1600/Math.max(img.width,img.height)),c=document.createElement('canvas');
  c.width=Math.round(img.width*s);c.height=Math.round(img.height*s);c.getContext('2d').drawImage(img,0,0,c.width,c.height);
  URL.revokeObjectURL(url);c.toBlob(function(b){done(b);},'image/jpeg',0.92);};
 img.onerror=function(){done(null)};img.src=url;}
document.addEventListener('change',function(ev){
 var input=ev.target;if(!input||input.type!=='file'||(input.name||'').replace('[]','')!==C.field||!input.files||!input.files[0])return;
 var form=input.closest('form'),file=input.files[0];if(!form)return;
 var at={form:form,box:groupOf(input)};
 note(at,'Reading your passport… this can take up to a minute.');
 shrink(file,function(blob){
  if(!blob){note(at,'We could not read this file automatically. Please type your details below.',false);return;}
  var body=new FormData();body.append('action','fajr_passport_read');body.append('nonce',C.nonce);
  body.append('file',blob,file.type==='application/pdf'?'passport.pdf':'passport.jpg');
  fetch(C.ajax,{method:'POST',body:body,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(res){
   if(!res||res.status!=='ok'){note(at,'We could not read the passport automatically. Please type your details below.',false);return;}
   var n=setText(form,'passport_no',res.number)+setDate(form,'passport_expiry',res.expiry_date)+setDate(form,'datetime_1',res.birth_date)
    +setSex(form,res.sex)+setText(form,'names[first_name]',res.given_names)+setText(form,'names[last_name]',res.surname);
   note(at,n?'✔ We filled '+n+' field(s) from your passport (highlighted). Please check them and correct anything wrong.'
     :'✔ Passport read. Your details were already filled in: please check them.',true);
  }).catch(function(){note(at,'We could not read the passport automatically. Please type your details below.',false);});
 });
},true);
})();
</script>
    <?php
}
add_action('wp_footer', 'fajr_passport_script', 30);

/* =====================================================================
 * فورم القبول وفورم 8 (2026-12-23):
 *  - الاسم بالعربي (arabic_name): لو اتكتب لازم يكون بحروف عربية.
 *  - زرار "Take a photo" جنب رفع صورة الجواز (الكاميرا الخلفية) والصورة الشخصية (الأمامية، 1.15.2): بيفتح الكاميرا على طول، والاختيار من المعرض فاضل زي ما هو.
 *    الصورة بتتحط في خانة الرفع نفسها (Fluent Forms بيرفعها، وتعبئة البيانات من الجواز بتشتغل عادي).
 * ===================================================================== */
if (!defined('FAJR_CAMERA_FIELDS')) {
    define('FAJR_CAMERA_FIELDS', 'Passport_Copy:environment,personal_photo:user'); // خانة:كاميرا (environment = الخلفية، user = الأمامية)
}

/** هل النص فيه حروف عربية بس (ومسافات)؟ */
function fajr_is_arabic_name($value) {
    $value = trim((string) $value);
    return $value !== '' && (bool) preg_match('/^[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}\s\.\-]+$/u', $value)
        && (bool) preg_match('/[\x{0621}-\x{064A}]/u', $value);
}

$fajr_arabic_validate = function ($errors, $formData = array(), $form = null, $fields = array()) {
    $id = is_object($form) && isset($form->id) ? (int) $form->id : (int) $form;
    if (!in_array($id, array_merge(fajr_admission_form_ids(), fajr_entry_form_ids()), true)) {
        return $errors;
    }
    $value = isset($formData['arabic_name']) && is_scalar($formData['arabic_name']) ? trim((string) $formData['arabic_name']) : '';
    if ($value !== '' && !fajr_is_arabic_name($value)) {
        $errors = is_array($errors) ? $errors : array();
        $errors['arabic_name'] = array('fajr_arabic' => 'Please write your full name in Arabic letters (مثال: محمد أحمد).');
    }
    return $errors;
};
add_filter('fluentform/validation_errors', $fajr_arabic_validate, 13, 4);
add_filter('fluentform_validation_errors', $fajr_arabic_validate, 13, 4);

function fajr_camera_script() {
    if (empty($GLOBALS['fajr_passport_on_page'])) {
        return;
    }
    $fields = array();
    foreach (array_filter(array_map('trim', explode(',', (string) FAJR_CAMERA_FIELDS))) as $pair) {
        list($field, $facing) = array_pad(array_map('trim', explode(':', $pair, 2)), 2, 'environment');
        if (preg_match('/^[A-Za-z0-9_\-]+$/', $field)) {
            $fields[$field] = $facing === 'user' ? 'user' : 'environment';
        }
    }
    if (!$fields) {
        return;
    }
    ?>
<script>
(function(){
var F=<?php echo wp_json_encode($fields); ?>;
function base(n){return (n||'').replace('[]','');}
function add(input){
 var field=base(input.name);if(!F[field]||input.dataset.fajrCam)return;input.dataset.fajrCam='1';
 var group=input.closest('.ff-el-group')||input.parentNode;if(group.querySelector('.fajr-cam-btn'))return;
 var btn=document.createElement('button');btn.type='button';btn.className='fajr-cam-btn';btn.textContent='📷 Take a photo';
 btn.style.cssText='margin:8px 0 4px;padding:8px 14px;border:1px solid #16213e;border-radius:6px;background:#fff;color:#16213e;font-size:15px;cursor:pointer';
 var cam=document.createElement('input');cam.type='file';cam.accept='image/*';cam.setAttribute('capture',F[field]);cam.style.display='none';
 btn.addEventListener('click',function(){cam.value='';cam.click();});
 cam.addEventListener('change',function(){
  if(!cam.files||!cam.files[0])return;
  var target=(group.querySelector('input[type=file][name="'+field+'"],input[type=file][name="'+field+'[]"]'))||input;
  try{var dt=new DataTransfer();dt.items.add(cam.files[0]);target.files=dt.files;}catch(e){return;}
  target.dispatchEvent(new Event('change',{bubbles:true}));
 });
 var anchor=group.querySelector('.ff_file_upload_holder,.ff-el-input--content')||input;
 anchor.parentNode.insertBefore(btn,anchor.nextSibling);
 // خانة الكاميرا المخفية برّه الفورم: Fluent Forms بيجهّز كل input[type=file] جوه الفورم كخانة رفع بتاعته، ولو
 // لقى واحدة مالهاش إعدادات بيقع (max_file_count) ويوقف باقي الفورم كله، زي إظهار خانات On-site (1.15.1)
 document.body.appendChild(cam);
}
function scan(){var list=document.querySelectorAll('input[type=file]');for(var i=0;i<list.length;i++){add(list[i]);}}
scan();new MutationObserver(scan).observe(document.body,{childList:true,subtree:true});
})();
</script>
    <?php
}
add_action('wp_footer', 'fajr_camera_script', 31);

/* =====================================================================
 * تصغير الصور قبل رفعها (1.15.3، 2026-12-26)
 * يرفض خادم الموقع أي ملف أكبر من حد PHP للرفع (2 ميجا وقت كتابة هذا)، مع أن حد خانات Fluent Forms 10 ميجا،
 * فيصل الملف فارغاً وتظهر رسالة مضللة: "The personal_photo field is required". وصور كاميرا الهاتف 3 ميجا أو أكثر.
 * لذلك تُصغَّر الصورة في المتصفح قبل أن يرفعها Fluent Forms (أطول ضلع 2000 بكسل، JPEG)، حتى تصير دون الحد.
 * الحد يُقرأ من wp_max_upload_size()، فإن رُفع حد الخادم لاحقاً لم تُصغَّر إلا الصور التي تتجاوزه.
 * الملف الذي لا يمكن تصغيره (PDF كبير، أو صورة لا يفتحها المتصفح مثل HEIC) يُرفض برسالة واضحة بحجمه وبالحد.
 * ===================================================================== */
if (!defined('FAJR_SHRINK_FIELDS')) {
    define('FAJR_SHRINK_FIELDS', 'personal_photo,Passport_Copy');
}

function fajr_shrink_script() {
    if (empty($GLOBALS['fajr_passport_on_page'])) {
        return;
    }
    $fields = array_values(array_filter(array_map('trim', explode(',', (string) FAJR_SHRINK_FIELDS)), function ($field) {
        return (bool) preg_match('/^[A-Za-z0-9_\-]+$/', $field);
    }));
    if (!$fields) {
        return;
    }
    $limit = (int) wp_max_upload_size();
    $config = array('fields' => $fields, 'limit' => $limit > 0 ? $limit : 2 * 1024 * 1024);
    ?>
<script>
(function(){
var C=<?php echo wp_json_encode($config); ?>,target=Math.floor(C.limit*0.9),passing=false;
function mb(n){return (n/1048576).toFixed(1)+' MB';}
function say(input,text){var box=input.closest('.ff-el-group')||input.parentNode,n=box.querySelector('.fajr-size-note');
 if(!text){if(n)n.remove();return;}
 if(!n){n=document.createElement('div');n.className='fajr-size-note';n.style.cssText='margin-top:6px;font-size:14px;color:#b32d2e';box.appendChild(n);}
 n.textContent=text;}
function draw(img,side,quality,done){
 var s=Math.min(1,side/Math.max(img.width,img.height)),c=document.createElement('canvas');
 c.width=Math.max(1,Math.round(img.width*s));c.height=Math.max(1,Math.round(img.height*s));
 var x=c.getContext('2d');x.fillStyle='#fff';x.fillRect(0,0,c.width,c.height);x.drawImage(img,0,0,c.width,c.height);
 c.toBlob(function(b){done(b);},'image/jpeg',quality);}
function shrink(file,done){
 var img=new Image(),url=URL.createObjectURL(file),steps=[[2000,0.85],[1600,0.8],[1280,0.75]];
 img.onload=function(){var i=0;(function next(){draw(img,steps[i][0],steps[i][1],function(b){
   if(b&&b.size<=target){URL.revokeObjectURL(url);return done(b);}
   if(++i<steps.length)return next();URL.revokeObjectURL(url);done(null);});})();};
 img.onerror=function(){URL.revokeObjectURL(url);done(null);};img.src=url;}
function pass(input,file){try{var dt=new DataTransfer();dt.items.add(file);input.files=dt.files;}catch(e){return false;}
 passing=true;try{input.dispatchEvent(new Event('change',{bubbles:true}));}finally{passing=false;}return true;}
// على window وفي مرحلة الالتقاط: يسبق Fluent Forms وقارئ الجواز، فيصلهما الملف المصغَّر وحده
window.addEventListener('change',function(ev){
 var input=ev.target;if(passing||!input||input.type!=='file'||!input.files||!input.files[0])return;
 if(C.fields.indexOf((input.name||'').replace('[]',''))<0)return;
 var file=input.files[0];say(input,'');if(file.size<=C.limit)return;
 ev.stopImmediatePropagation();
 var tooBig='This file is '+mb(file.size)+'; the largest file we can receive is '+mb(C.limit)+'. Please choose a smaller file or take a photo with the button.';
 if(!/^image\//.test(file.type)||/gif$/.test(file.type)){input.value='';say(input,tooBig);return;}
 shrink(file,function(blob){
  if(!blob){input.value='';say(input,tooBig);return;}
  var name=(file.name||'photo').replace(/\.[^.]*$/,'')+'.jpg';
  if(!pass(input,new File([blob],name,{type:'image/jpeg',lastModified:Date.now()}))){input.value='';say(input,tooBig);}
 });
},true);
})();
</script>
    <?php
}
add_action('wp_footer', 'fajr_shrink_script', 29);

/* =====================================================================
 * Odoo sync: طابور إعادة إنشاء الطالب في Odoo (2026-12-21)
 * لو Odoo فشل وقت التسجيل (بطيء/واقع، أو رفض البيانات) الطالب بيتحط هنا، وكرون ووردبريس بيبعت بيانات الفورم
 * لـ /webhook/odoo لحد ما Odoo يعمله، والخدمة بتبعت للطالب كوده بالإيميل. محفوظ في option فبيفضل بعد أي restart.
 * ومنه كمان "استكمال التسجيلات القديمة": إدخالات فورم القبول من تاريخ معين بتتبعت كلها (الموجود في Odoo = existed).
 * تاب الإدارة: Fajr Portal → Odoo sync.
 * ===================================================================== */
if (!defined('FAJR_ODOO_RETRY_URL')) {
    define('FAJR_ODOO_RETRY_URL', rtrim(FAJR_WEBHOOK_URL, '/') . '/odoo');
}
define('FAJR_ODOO_QUEUE_OPTION', 'fajr_odoo_queue');
define('FAJR_ODOO_QUEUE_MAX_TRIES', 8);

function fajr_odoo_queue() {
    $queue = get_option(FAJR_ODOO_QUEUE_OPTION, array());
    return is_array($queue) ? $queue : array();
}

function fajr_odoo_queue_save($queue) {
    // الخلصانين: آخر 200 بس (للمراجعة)
    $done = array_keys(array_filter($queue, function ($item) { return $item['state'] === 'done'; }));
    if (count($done) > 200) {
        usort($done, function ($a, $b) use ($queue) { return $queue[$a]['updated'] - $queue[$b]['updated']; });
        foreach (array_slice($done, 0, count($done) - 200) as $id) {
            unset($queue[$id]);
        }
    }
    update_option(FAJR_ODOO_QUEUE_OPTION, $queue, false);
}

/**
 * $reason: odoo_failed / no_response (من التسجيل نفسه: الطالب ماخدش كوده، فبيتبعتله حتى لو Odoo طلع عامله)
 * أو backfill (استكمال قديم: الإيميل بيتبعت بس لو الطالب اتعمل دلوقتي).
 * أول محاولة بعد 90 دقيقة للتسجيل (الخدمة نفسها بتعيد 3 مرات كل 20 دقيقة)، وللاستكمال فورًا.
 */
function fajr_odoo_queue_add($entryId, $formId, $reason, $online_only = false) {
    $entryId = (int) $entryId;
    if ($entryId <= 0) {
        return false;
    }
    $queue = fajr_odoo_queue();
    if (isset($queue[$entryId]) && $queue[$entryId]['state'] !== 'done') {
        return false;
    }
    if (isset($queue[$entryId]) && $reason === 'backfill') {
        return false; // خلص قبل كده
    }
    $now = time();
    $queue[$entryId] = array(
        'form' => (int) $formId, 'reason' => $reason, 'state' => 'waiting', 'tries' => 0,
        'added' => $now, 'updated' => $now, 'next' => $reason === 'backfill' ? $now : $now + 90 * MINUTE_IN_SECONDS,
        'note' => '', 'code' => '', 'online_only' => (bool) $online_only,
    );
    fajr_odoo_queue_save($queue);
    fajr_odoo_queue_schedule();
    if ($reason !== 'backfill') {
        fajr_log('Odoo sync: entry ' . $entryId . ' queued (' . $reason . ')');
    }
    return true;
}

/** بيانات إدخال Fluent Forms من قاعدة البيانات (form_id, created_at, formData) أو null */
function fajr_odoo_entry($entryId) {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT id, form_id, response, created_at FROM {$wpdb->prefix}fluentform_submissions WHERE id = %d", (int) $entryId
    ));
    if (!$row) {
        return null;
    }
    $data = json_decode($row->response, true);
    return is_array($data) ? array('form' => (int) $row->form_id, 'created' => $row->created_at, 'data' => $data) : null;
}

/** الانتظار قبل المحاولة رقم $tries+1: ساعتين، 4، 8، 12، 24، 24، ... */
function fajr_odoo_backoff($tries) {
    $hours = array(2, 4, 8, 12, 24);
    return ($tries - 1 < count($hours) ? $hours[max(0, $tries - 1)] : 24) * HOUR_IN_SECONDS;
}

/** محاولة واحدة لإدخال واحد. بترجع العنصر بعد التحديث */
function fajr_odoo_queue_try($entryId, $item) {
    $now = time();
    $item['updated'] = $now;
    $entry = fajr_odoo_entry($entryId);
    if (!$entry) {
        $item['state'] = 'attention';
        $item['note'] = 'The form entry no longer exists in Fluent Forms.';
        return $item;
    }
    $data = fajr_registration_form_data($entry['form'], $entry['data']);
    if ($data === null) {
        $item['state'] = 'done';
        $item['note'] = 'Not a new-student registration (nothing to send).';
        return $item;
    }
    $payload = fajr_registration_payload($data);
    if ($payload === null) {
        $item['state'] = 'attention';
        $item['note'] = 'Study mode is missing in the form entry.';
        return $item;
    }
    if (!empty($item['online_only']) && preg_match('/site|حضور/iu', (string) $payload['study_mode'])) {
        $item['state'] = 'done';
        $item['note'] = 'On-site registration: not checked (on-site students before 2026-12-06 were entered by hand).';
        return $item;
    }
    $item['tries']++;
    $final = $item['tries'] >= FAJR_ODOO_QUEUE_MAX_TRIES;
    $payload['notify'] = 1;
    $payload['notify_existing'] = $item['reason'] === 'backfill' ? 0 : 1;
    $payload['final'] = $final ? 1 : 0;
    $response = wp_remote_post(FAJR_ODOO_RETRY_URL, array(
        'timeout' => 40,
        'headers' => array('Content-Type' => 'application/json', 'X-Webhook-Token' => FAJR_WEBHOOK_SECRET),
        'body' => wp_json_encode($payload),
        'data_format' => 'body',
    ));
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $result = $code ? json_decode(wp_remote_retrieve_body($response), true) : null;
    $status = is_array($result) && isset($result['status']) ? $result['status'] : '';

    if ($status === 'created' || $status === 'existed') {
        $odoo = isset($result['odoo']) && is_array($result['odoo']) ? $result['odoo'] : array();
        $student_code = isset($odoo['student_code']) ? sanitize_text_field((string) $odoo['student_code']) : '';
        $item['state'] = 'done';
        $item['code'] = $student_code;
        $item['note'] = ($status === 'created' ? 'Created in Odoo' : 'Already in Odoo')
            . (!empty($result['notified']) ? '; student code emailed' : '');
        // الكود على حساب ووردبريس (لو اتعمل دلوقتي، أو كان الطالب ده نفسه اللي فشل وقت التسجيل)
        if ($student_code !== '' && ($status === 'created' || $item['reason'] !== 'backfill')) {
            $user = get_user_by('email', sanitize_email($payload['email']));
            if ($user && fajr_student_code_of($user->ID) === '') {
                update_user_meta((int) $user->ID, FAJR_STUDENT_CODE_META, $student_code);
            }
        }
        if ($status === 'created' || $item['reason'] !== 'backfill') {
            fajr_log('Odoo sync: entry ' . (int) $entryId . ' ' . $status);
        }
        return $item;
    }
    if ($status === 'skipped') {
        $item['state'] = 'done';
        $item['note'] = 'On-site entry without a branch: handled by hand, as before.';
        return $item;
    }
    if ($status === 'pending') {
        $item['tries']--; // الخدمة لسه بتحاول بنفسها
        $item['next'] = $now + 30 * MINUTE_IN_SECONDS;
        return $item;
    }
    if ($status === 'possible_duplicate') {
        $item['state'] = 'attention';
        $item['code'] = isset($result['student_code']) ? sanitize_text_field((string) $result['student_code']) : '';
        $item['note'] = 'Not created: a student with the same name (and birth date) is already in Odoo under another email'
            . ($item['code'] !== '' ? ' (' . $item['code'] . ')' : '') . '. Check it is the same person.';
        return $item;
    }
    if ($status === 'failed' && empty($result['retryable'])) {
        $item['state'] = 'attention';
        $item['note'] = 'Odoo refused the data: ' . (isset($result['error']) ? sanitize_text_field((string) $result['error']) : '')
            . '. Fix the form entry (or create the student in Odoo by hand), then press Retry now.';
        return $item;
    }
    $item['note'] = $status === 'failed' ? 'Odoo was slow or unavailable.' : ('No answer from the service (HTTP ' . $code . ').');
    if ($final) {
        $item['state'] = 'attention';
        $item['note'] .= ' Stopped after ' . $item['tries'] . ' tries.';
    } else {
        $item['next'] = $now + fajr_odoo_backoff($item['tries']);
    }
    return $item;
}

/** الكرون: لحد $limit إدخال جاهز (الأقدم أولًا). بيرجع عدد اللي اتجربوا */
function fajr_odoo_queue_run($limit = 8, $only = 0) {
    if (FAJR_WEBHOOK_SECRET === '') {
        return 0;
    }
    if (get_transient('fajr_odoo_queue_lock')) {
        return 0; // كرون تاني شغال دلوقتي
    }
    set_transient('fajr_odoo_queue_lock', 1, 5 * MINUTE_IN_SECONDS);
    $queue = fajr_odoo_queue();
    $now = time();
    $due = array();
    foreach ($queue as $id => $item) {
        if ($only ? (int) $id === (int) $only && $item['state'] !== 'done'
                  : ($item['state'] === 'waiting' && $item['next'] <= $now)) {
            $due[$id] = $item['next'];
        }
    }
    asort($due);
    $done = 0;
    foreach (array_slice(array_keys($due), 0, $limit) as $id) {
        $item = $queue[$id];
        $item['state'] = 'waiting';
        $updated = fajr_odoo_queue_try($id, $item);
        $fresh = fajr_odoo_queue(); // ممكن يكون اتضاف حاجة وإحنا شغالين
        $fresh[$id] = $updated;
        fajr_odoo_queue_save($fresh);
        $done++;
    }
    delete_transient('fajr_odoo_queue_lock');
    return $done;
}

add_filter('cron_schedules', function ($schedules) {
    $schedules['fajr_10min'] = array('interval' => 10 * MINUTE_IN_SECONDS, 'display' => 'Every 10 minutes (Fajr)');
    return $schedules;
});

function fajr_odoo_queue_schedule() {
    if (function_exists('wp_next_scheduled') && !wp_next_scheduled('fajr_odoo_queue_cron')) {
        wp_schedule_event(time() + 60, 'fajr_10min', 'fajr_odoo_queue_cron');
    }
}
add_action('fajr_odoo_queue_cron', 'fajr_odoo_queue_run');
add_action('init', function () {
    foreach (fajr_odoo_queue() as $item) {
        if ($item['state'] === 'waiting') {
            fajr_odoo_queue_schedule();
            return;
        }
    }
    if (function_exists('wp_next_scheduled') && wp_next_scheduled('fajr_odoo_queue_cron')) {
        wp_clear_scheduled_hook('fajr_odoo_queue_cron'); // مفيش حاجة مستنية
    }
});

/** استكمال: إدخالات فورم القبول من تاريخ $since (Y-m-d) للطابور. بيرجع عدد اللي اتضافوا */
function fajr_odoo_backfill($since, $online_only = true) {
    global $wpdb;
    $ids = array_merge(fajr_admission_form_ids(), fajr_entry_form_ids());
    if (!$ids || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) {
        return 0;
    }
    $in = implode(',', array_map('intval', $ids));
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, form_id, response FROM {$wpdb->prefix}fluentform_submissions WHERE form_id IN ($in) AND created_at >= %s"
        . " AND status <> 'trashed' ORDER BY id", $since . ' 00:00:00'
    ));
    $added = 0;
    foreach ((array) $rows as $row) {
        if (in_array((int) $row->form_id, fajr_entry_form_ids(), true)) {
            // فورم 8: الطلاب الجداد الأونلاين بس
            $data = isset($row->response) ? json_decode($row->response, true) : null;
            if (!is_array($data) || fajr_entry_registration_data($data) === null) {
                continue;
            }
        }
        $added += fajr_odoo_queue_add((int) $row->id, (int) $row->form_id, 'backfill', $online_only) ? 1 : 0;
    }
    fajr_log('Odoo sync: backfill since ' . $since . ' queued ' . $added . ' entries');
    return $added;
}

function fajr_odoo_admin_action() {
    if (!current_user_can('edit_users') || !check_admin_referer('fajr_odoo_sync')) {
        wp_die('Not allowed.');
    }
    $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
    $id = isset($_POST['entry']) ? (int) $_POST['entry'] : 0;
    $message = '';
    if ($do === 'retry' && $id) {
        $queue = fajr_odoo_queue();
        if (isset($queue[$id])) {
            fajr_odoo_queue_run(1, $id);
            $queue = fajr_odoo_queue();
            $message = 'Entry #' . $id . ': ' . ($queue[$id]['state'] === 'done' ? 'done' : 'not yet') . '. ' . $queue[$id]['note'];
        }
    } elseif ($do === 'remove' && $id) {
        $queue = fajr_odoo_queue();
        unset($queue[$id]);
        fajr_odoo_queue_save($queue);
        $message = 'Entry #' . $id . ' removed from the list.';
    } elseif ($do === 'backfill') {
        $since = isset($_POST['since']) ? sanitize_text_field(wp_unslash($_POST['since'])) : '';
        $added = fajr_odoo_backfill($since, empty($_POST['onsite']));
        $message = $added . ' registration(s) since ' . $since . ' added. They are checked in the background, 8 every 10 minutes'
            . ' (or press "Process now").';
    } elseif ($do === 'register' && $id) {
        $entry = fajr_odoo_entry($id);
        $data = $entry ? fajr_registration_form_data($entry['form'], $entry['data']) : null;
        if (!$entry) {
            $message = 'Entry #' . $id . ' was not found.';
        } elseif ($data === null) {
            $message = 'Entry #' . $id . ' is not a new-student registration (admission form, or form ' . implode(',', fajr_entry_form_ids())
                . ' with "No" and an online branch).';
        } else {
            fajr_send_registration($id, $data, $entry['form']);
            fajr_create_account_for($id, $data);
            $result = isset($GLOBALS['fajr_registration_results'][$id]) ? $GLOBALS['fajr_registration_results'][$id] : null;
            $status = is_array($result) && isset($result['status']) ? $result['status'] : 'no answer';
            $code = is_array($result) && !empty($result['odoo']['student_code']) ? ' Student code: ' . $result['odoo']['student_code'] . '.' : '';
            $message = 'Entry #' . $id . ' sent as a new registration: ' . $status . '.' . $code
                . ($status === 'exists' ? ' (already had a Moodle account: an "already registered" email was sent)' : '');
        }
    } elseif ($do === 'run') {
        $count = fajr_odoo_queue_run(8);
        $message = $count . ' registration(s) checked.';
    }
    wp_safe_redirect(admin_url('admin.php?page=fajr-portal&tab=odoo&done=' . rawurlencode($message)));
    exit;
}
add_action('admin_post_fajr_odoo_sync', 'fajr_odoo_admin_action');

/** تاب Fajr Portal → Odoo sync */
function fajr_odoo_sync_admin_tab() {
    $queue = fajr_odoo_queue();
    $groups = array('attention' => array(), 'waiting' => array(), 'done' => array());
    foreach ($queue as $id => $item) {
        $groups[$item['state']][$id] = $item;
    }
    uasort($groups['done'], function ($a, $b) { return $b['updated'] - $a['updated']; });
    $form = function ($do, $label, $id = 0, $class = 'button', $extra = '') {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">'
            . '<input type="hidden" name="action" value="fajr_odoo_sync"><input type="hidden" name="do" value="' . esc_attr($do) . '">'
            . ($id ? '<input type="hidden" name="entry" value="' . (int) $id . '">' : '') . $extra
            . wp_nonce_field('fajr_odoo_sync', '_wpnonce', true, false)
            . '<button class="' . esc_attr($class) . '">' . esc_html($label) . '</button></form>';
        return $html;
    };
    $who = function ($id) {
        $entry = fajr_odoo_entry($id);
        if (!$entry) {
            return array('—', '—', '');
        }
        $data = fajr_registration_form_data($entry['form'], $entry['data']);
        $p = $data === null ? array() : (array) fajr_registration_payload($data);
        return array(
            esc_html(trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''))) . '<br><small>' . esc_html($p['email'] ?? '') . '</small>',
            esc_html($p['study_mode'] ?? ''),
            esc_html(substr((string) $entry['created'], 0, 16)),
        );
    };
    $reasons = array('odoo_failed' => 'Odoo failed at registration', 'no_response' => 'No answer at registration', 'backfill' => 'Old registration check');

    echo '<p>Registrations whose student was not created in Odoo. WordPress retries them in the background and, once the student '
        . 'is in Odoo, the student gets their code by email. Waiting: <b>' . count($groups['waiting']) . '</b> · Needs attention: <b>'
        . count($groups['attention']) . '</b></p>';

    $table = function ($title, $items, $actions) use ($who, $reasons, $form) {
        echo '<h2>' . esc_html($title) . ' (' . count($items) . ')</h2><table class="widefat striped"><thead><tr><th>Entry</th><th>Student</th>'
            . '<th>Mode</th><th>Registered</th><th>Why</th><th>Tries</th><th>Status</th><th></th></tr></thead><tbody>';
        if (!$items) {
            echo '<tr><td colspan="8">None.</td></tr>';
        }
        foreach ($items as $id => $item) {
            list($student, $mode, $created) = $who($id);
            $status = esc_html($item['note']);
            if ($item['state'] === 'waiting') {
                $status = ($status ? $status . '<br>' : '') . '<small>Next try: ' . esc_html(wp_date('Y-m-d H:i', $item['next'])) . '</small>';
            }
            if ($item['code'] !== '') {
                $status .= '<br><code>' . esc_html($item['code']) . '</code>';
            }
            echo '<tr><td>#' . (int) $id . '</td><td>' . $student . '</td><td>' . $mode . '</td><td>' . $created . '</td><td>'
                . esc_html(isset($reasons[$item['reason']]) ? $reasons[$item['reason']] : $item['reason']) . '</td><td>' . (int) $item['tries']
                . '</td><td>' . $status . '</td><td>'
                . ($actions ? $form('retry', 'Retry now', $id, 'button button-small') . ' ' . $form('remove', 'Remove', $id, 'button-link') : '')
                . '</td></tr>';
        }
        echo '</tbody></table>';
    };
    $table('Needs attention', $groups['attention'], true);
    $table('Waiting', $groups['waiting'], true);
    if ($groups['waiting']) {
        echo '<p>' . $form('run', 'Process now (8)', 0, 'button button-primary') . '</p>';
    }
    if (function_exists('fajr_pay_unrecorded_section')) {
        fajr_pay_unrecorded_section(); // الدفعات اللي ماتسجلتش (payments-snippet.php، 1.16.0)
    }

    echo '<h2>Check old registrations</h2><p>Sends every admission-form entry since the date to Odoo again. Students already in Odoo are '
        . 'left as they are; missing ones are created and get their code by email. A student whose email was changed in Odoo is not '
        . 'created twice (same name and birth date): it is listed under "Needs attention".</p><p>'
        . $form('backfill', 'Check registrations since this date', 0, 'button',
            '<input type="date" name="since" value="2026-11-08" required> '
            . '<label style="margin:0 10px"><input type="checkbox" name="onsite" value="1"> include on-site registrations</label> ')
        . '</p>';
    echo '<h2>Register a form entry</h2><p>Sends one form entry as a full new registration (Odoo, Moodle, placement course, welcome email, '
        . 'WordPress account), like the admission form. For an entry that came in before this was automatic, e.g. a new online student '
        . 'on form ' . esc_html(implode(',', fajr_entry_form_ids())) . '. Safe to repeat: an existing student is not created twice.</p><p>'
        . $form('register', 'Register this entry', 0, 'button', '<input type="number" name="entry" min="1" placeholder="Entry ID" required> ')
        . '</p>';
    $table('Done (latest)', array_slice($groups['done'], 0, 50, true), false);
}
