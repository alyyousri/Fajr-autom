<?php
/**
 * WPCode Snippet: تسجيل مدفوعات WooCommerce و Fluent Forms (Stripe) في Odoo
 *
 * Fluent Forms (فورم دفع المصروفات، رقم 4): بعد ما الدفعة تبقى Paid بتتبعت للخدمة، ولكل طالب الفرع اللي اختاره الدافع.
 * الخدمة بتعمل قيود مسودة زي المحاسب: Stripe -> وسيط للتحويلات -> حساب الفرع -> حساب الطالب في الفرع.
 * رسوم الدفع الأونلاين مابتتسجلش (Stripe بيخصمها). النتيجة في سجل الإدخال.
 *
 * - بيضيف خانة "كود الطالب" إلزامية في صفحة الدفع (Checkout الكلاسيكي). الطالب اللي عامل دخول وكوده محفوظ على حسابه
 *   (من البوابة أو من فورم التسجيل) مابيكتبوش: الكود المحفوظ هو اللي بيتسجل بيه دايمًا.
 * - بعد نجاح الدفع بـ Stripe بيبعت الطلب لخدمة Fajr-autom (/payments/webhook) من السيرفر،
 *   والخدمة بتعمل في Odoo فاتورة + دفعة **مسودة** على الطالب بالكود، والمحاسب بيراجعها ويرحّلها.
 * - كل كتاب بيتسجل بالـ SKU بتاعه في WooCommerce = كود المنتج (Internal Reference) في Odoo.
 * - النتيجة بتظهر كملاحظة على الطلب. لو Odoo مش متاح بيعيد المحاولة على مدى حوالي 16 ساعة (7 مرات).
 * - الدفعات اللي ماتسجلتش بتظهر في تاب Fajr Portal → Odoo sync بزرار "Send again".
 *
 * نوع الـ Snippet في WPCode: PHP Snippet. بيستخدم FAJR_WEBHOOK_SECRET (نفس سر سنيبت التسجيل).
 * ملحوظة: صفحة الدفع لازم تكون الـ Checkout الكلاسيكي (شورت كود [woocommerce_checkout]) عشان الخانة تظهر.
 */

if (!defined('FAJR_PAYMENTS_URL')) {
    define('FAJR_PAYMENTS_URL', 'https://fajr-autom.onrender.com/payments/webhook');
}
if (!defined('FAJR_WEBHOOK_SECRET')) {
    define('FAJR_WEBHOOK_SECRET', ''); // الأفضل يتعرف في wp-config.php
}
if (!defined('FAJR_PAYMENTS_MAX_TRIES')) {
    // Odoo بيقف بالليل ساعات (سيرفر الشركة المتعاونة، 2026-12-23)، فالمحاولات بتتباعد لحد ما تغطي الليل كله:
    // بعد 15 دقيقة، 30 دقيقة، ساعة، ساعتين، 4، 8 = حوالي 16 ساعة قبل ما الدفعة تتعلّم "تسجيل يدوي"
    define('FAJR_PAYMENTS_MAX_TRIES', 7);
}

/** الانتظار قبل المحاولة رقم $tries+1 (بالثواني): 15 دقيقة وبيتضاعف لحد 8 ساعات */
function fajr_pay_retry_delay($tries) {
    return (int) min(8 * HOUR_IN_SECONDS, 15 * MINUTE_IN_SECONDS * pow(2, max(0, (int) $tries - 1)));
}

function fajr_pay_retry_label($seconds) {
    return $seconds >= HOUR_IN_SECONDS ? round($seconds / HOUR_IN_SECONDS) . ' h' : round($seconds / MINUTE_IN_SECONDS) . ' min';
}

if (!defined('FAJR_STUDENT_CODE_META')) {
    define('FAJR_STUDENT_CODE_META', 'fajr_student_code');
}
if (!function_exists('fajr_student_code_of')) {
    function fajr_student_code_of($user_id) {
        return $user_id ? trim((string) get_user_meta((int) $user_id, FAJR_STUDENT_CODE_META, true)) : '';
    }
}

function fajr_pay_log($message) {
    error_log('[Fajr Payments] ' . $message);
}

// ===== خانة كود الطالب في صفحة الدفع =====
add_action('woocommerce_after_order_notes', function ($checkout) {
    $saved = fajr_student_code_of(get_current_user_id());
    if ($saved !== '') {
        echo '<p class="fajr-student-code"><strong>Student code / كود الطالب:</strong> ' . esc_html($saved) . '</p>';
        return;
    }
    woocommerce_form_field('fajr_student_code', array(
        'type'        => 'text',
        'required'    => true,
        'label'       => 'Student code / كود الطالب',
        'placeholder' => 'FM-2005-NCR-001634',
    ), $checkout->get_value('fajr_student_code'));
});

function fajr_pay_clean_code($raw) {
    return trim(preg_replace('/\s+/u', ' ', sanitize_text_field(wp_unslash((string) $raw))));
}

add_action('woocommerce_checkout_process', function () {
    if (fajr_student_code_of(get_current_user_id()) !== '') {
        return;
    }
    $code = fajr_pay_clean_code(isset($_POST['fajr_student_code']) ? $_POST['fajr_student_code'] : '');
    if ($code === '' || mb_strlen($code) < 3 || mb_strlen($code) > 60) {
        wc_add_notice('Please enter your student code. / من فضلك اكتب كود الطالب.', 'error');
    }
});

add_action('woocommerce_checkout_create_order', function ($order) {
    $saved = fajr_student_code_of(get_current_user_id());
    if ($saved !== '') {
        $order->update_meta_data('_fajr_student_code', $saved);
    } elseif (isset($_POST['fajr_student_code'])) {
        $order->update_meta_data('_fajr_student_code', fajr_pay_clean_code($_POST['fajr_student_code']));
    }
});

// ===== بعد نجاح الدفع =====
add_action('woocommerce_payment_complete', 'fajr_pay_send_order', 20);
add_action('fajr_pay_retry', 'fajr_pay_send_order');

/** محتوى الطلب بالشكل اللي الخدمة مستنياه */
function fajr_pay_payload(WC_Order $order) {
    $lines = array();
    foreach ($order->get_items() as $item) {
        $qty = max(1, (float) $item->get_quantity());
        $product = $item->get_product();
        $lines[] = array(
            'code'       => $product ? (string) $product->get_sku() : '',
            'name'       => $item->get_name(),
            'quantity'   => $qty,
            // السعر بعد الخصم وشامل الضريبة، عشان مجموع السطور = المبلغ المدفوع
            'unit_price' => round(((float) $item->get_total() + (float) $item->get_total_tax()) / $qty, 2),
        );
    }
    $shipping = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
    if ($shipping > 0) {
        $lines[] = array('code' => '', 'name' => 'Shipping', 'quantity' => 1, 'unit_price' => round($shipping, 2));
    }
    foreach ($order->get_fees() as $fee) {
        $lines[] = array('code' => '', 'name' => $fee->get_name(), 'quantity' => 1,
                         'unit_price' => round((float) $fee->get_total() + (float) $fee->get_total_tax(), 2));
    }
    $paid = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
    return array(
        'source'       => 'woocommerce',
        'kind'         => 'books',
        'order_id'     => (string) $order->get_id(),
        'student_code' => (string) $order->get_meta('_fajr_student_code'),
        'currency'     => $order->get_currency(),
        'total'        => (float) $order->get_total(),
        'paid_at'      => $paid ? $paid->date('Y-m-d') : gmdate('Y-m-d'),
        'gateway_ref'  => (string) $order->get_transaction_id(),
        'lines'        => $lines,
    );
}

function fajr_pay_send_order($order_id) {
    $order = wc_get_order($order_id);
    if (!$order || $order->get_meta('_fajr_odoo_status') === 'done') {
        return;
    }
    if (strpos((string) $order->get_payment_method(), 'stripe') !== 0) {
        return; // Stripe بس (طرق الدفع التانية بتتسجل يدويًا)
    }
    if (FAJR_WEBHOOK_SECRET === '') {
        fajr_pay_log('FAJR_WEBHOOK_SECRET is empty - order ' . $order_id . ' not sent to Odoo');
        return;
    }
    $response = wp_remote_post(FAJR_PAYMENTS_URL, array(
        'timeout' => 30,
        'headers' => array('Content-Type' => 'application/json', 'X-Webhook-Token' => FAJR_WEBHOOK_SECRET),
        'body'    => wp_json_encode(fajr_pay_payload($order)),
    ));
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $data = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    $message = (is_array($data) && isset($data['message'])) ? sanitize_text_field($data['message']) : '';

    if ($code === 200) {
        $order->update_meta_data('_fajr_odoo_status', 'done');
        $order->add_order_note('Recorded in Odoo as a draft (invoice ' . (int) $data['invoice_id'] . ', payment '
            . (int) $data['payment_id'] . ') for the accountant to review.'
            . (!empty($data['warnings']) ? ' Check: ' . sanitize_text_field(implode('; ', (array) $data['warnings'])) : ''));
        $order->save();
        return;
    }
    if ($code === 400 || $code === 422) {
        // مش هينفع يتسجل تلقائي (كود طالب غلط، ...): مابنعيدش، والمحاسب يسجله يدويًا
        $order->update_meta_data('_fajr_odoo_status', 'manual');
        $order->update_meta_data('_fajr_odoo_note', $message);
        $order->add_order_note('NOT recorded in Odoo (' . $message . '): record this payment by hand.');
        $order->save();
        fajr_pay_log('Order ' . $order_id . ' needs manual recording: ' . $message);
        return;
    }
    // 0 / 403 / 5xx: نعيد بعد شوية
    $tries = (int) $order->get_meta('_fajr_odoo_tries') + 1;
    $order->update_meta_data('_fajr_odoo_tries', $tries);
    if ($tries < FAJR_PAYMENTS_MAX_TRIES) {
        $delay = fajr_pay_retry_delay($tries);
        wp_schedule_single_event(time() + $delay, 'fajr_pay_retry', array($order_id));
        $order->add_order_note('Odoo not reached (HTTP ' . $code . '), retry ' . $tries . '/' . FAJR_PAYMENTS_MAX_TRIES . ' in ' . fajr_pay_retry_label($delay) . '.');
    } else {
        $order->update_meta_data('_fajr_odoo_status', 'manual');
        $order->update_meta_data('_fajr_odoo_note', 'Odoo not reached after ' . $tries . ' tries (HTTP ' . $code . ')');
        $order->add_order_note('NOT recorded in Odoo after ' . $tries . ' tries (HTTP ' . $code . '): record this payment by hand.');
    }
    if ($code === 403) {
        fajr_pay_log('FORBIDDEN (403): FAJR_WEBHOOK_SECRET differs from WEBHOOK_SECRET on the server');
    }
    $order->save();
}


// =====================================================================
// Fluent Forms: فورم دفع المصروفات
// =====================================================================
// أرقام فورمات الدفع (بفاصلة) وأسماء الحقول (Name Attribute في Fluent Forms)
if (!defined('FAJR_FF_PAYMENT_FORM_IDS')) {
    define('FAJR_FF_PAYMENT_FORM_IDS', '4,9'); // 4 = للحسابات (بعد الدخول)، 9 = الطالب بيكتب كوده بنفسه
}
if (!defined('FAJR_FF_FEES_FIELD')) {
    define('FAJR_FF_FEES_FIELD', 'custom-payment-amount');      // Studying Fees
}
if (!defined('FAJR_FF_ONLINE_FEE_FIELD')) {
    define('FAJR_FF_ONLINE_FEE_FIELD', 'custom-payment-amount_1'); // Online Payment Fees (2.5%)
}
if (!defined('FAJR_FF_COURSE_FIELD')) {
    define('FAJR_FF_COURSE_FIELD', 'input_text');               // Your Course
}
if (!defined('FAJR_STUDENT_CODE_FIELD')) {
    define('FAJR_STUDENT_CODE_FIELD', 'student_code');          // Student ID
}

function fajr_ff_payment_form_ids() {
    return array_values(array_filter(array_map('intval', explode(',', (string) FAJR_FF_PAYMENT_FORM_IDS))));
}

// Fluent Forms Pro بيشغّل الحدث ده لما حالة الدفع تتغير (من Stripe)؛ بنبعت بس لما تبقى paid
$fajr_ff_paid = function ($new_status, $submission = null) {
    if ($new_status !== 'paid') {
        return;
    }
    $id = is_object($submission) && isset($submission->id) ? (int) $submission->id
        : (is_array($submission) && isset($submission['id']) ? (int) $submission['id'] : (int) $submission);
    if ($id > 0) {
        fajr_ff_send_payment($id);
    }
};
add_action('fluentform/after_payment_status_change', $fajr_ff_paid, 20, 2);
add_action('fluentform_after_payment_status_change', $fajr_ff_paid, 20, 2); // الإصدارات القديمة
add_action('fajr_ff_pay_retry', 'fajr_ff_send_payment');

function fajr_ff_submission($id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}fluentform_submissions WHERE id = %d", $id));
}

/** رقم عملية Stripe (لو جدول المعاملات موجود) */
function fajr_ff_charge_id($id) {
    global $wpdb;
    $table = $wpdb->prefix . 'fluentform_transactions';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
        return '';
    }
    return (string) $wpdb->get_var($wpdb->prepare(
        "SELECT charge_id FROM {$table} WHERE submission_id = %d ORDER BY id DESC LIMIT 1", $id));
}

function fajr_ff_amount($raw) {
    $raw = is_scalar($raw) ? str_replace(array(',', ' '), '', (string) $raw) : '';
    return is_numeric($raw) ? round((float) $raw, 2) : 0.0;
}

/** فورم لطالب واحد: الفرع من خانة branch_1 أو branch (لو موجودة) */
function fajr_ff_single_branch($data) {
    foreach (array('branch_1', 'branch') as $field) {
        if (isset($data[$field]) && is_scalar($data[$field]) && preg_match('/^[A-Za-z0-9]{2,10}$/', trim((string) $data[$field]))) {
            return strtoupper(trim((string) $data[$field]));
        }
    }
    return '';
}

/**
 * محتوى الدفعة بالشكل اللي الخدمة مستنياه (kind=credit): لكل طالب المبلغ والفرع اللي اختاره الدافع.
 * فورم لأكتر من طالب: fajr_allocations (اتحفظت وقت الإرسال من الطلاب المربوطين بالحساب).
 * فورم لطالب واحد: كود student_code ومبلغ المصروفات.
 */
function fajr_ff_payload($submission) {
    $data   = json_decode((string) $submission->response, true);
    $data   = is_array($data) ? $data : array();
    $course = isset($data[FAJR_FF_COURSE_FIELD]) && is_scalar($data[FAJR_FF_COURSE_FIELD])
        ? sanitize_text_field((string) $data[FAJR_FF_COURSE_FIELD]) : '';
    $online = fajr_ff_amount(isset($data[FAJR_FF_ONLINE_FEE_FIELD]) ? $data[FAJR_FF_ONLINE_FEE_FIELD] : '');
    $total  = round(((float) $submission->payment_total) / 100, 2); // Fluent Forms بيخزن المبلغ بالسنت

    $allocations = array();
    $stored = isset($data['fajr_allocations']) && is_string($data['fajr_allocations']) ? json_decode($data['fajr_allocations'], true) : null;
    if (is_array($stored)) {
        foreach ($stored as $item) {
            if (is_array($item) && !empty($item['student_code']) && isset($item['amount'])) {
                $branch = isset($item['branch']) && is_scalar($item['branch']) ? strtoupper(sanitize_text_field((string) $item['branch'])) : '';
                $allocations[] = array('student_code' => fajr_pay_clean_code($item['student_code']),
                                       'amount' => round((float) $item['amount'], 2), 'note' => $course,
                                       'branch' => preg_match('/^[A-Z0-9]{2,10}$/', $branch) ? $branch : '');
            }
        }
    }
    if (!$allocations) {
        $fees = fajr_ff_amount(isset($data[FAJR_FF_FEES_FIELD]) ? $data[FAJR_FF_FEES_FIELD] : '');
        // خانة الكود: student_code (فورم 4) أو student (فورم 9، "Student ID")
        $typed = '';
        foreach (array(FAJR_STUDENT_CODE_FIELD, 'student') as $field) {
            if ($typed === '' && isset($data[$field]) && is_scalar($data[$field])) {
                $typed = (string) $data[$field];
            }
        }
        $allocations[] = array(
            'student_code' => fajr_pay_clean_code($typed),
            'amount'       => $fees > 0 ? $fees : round($total - $online, 2),
            'note'         => $course,
            'branch'       => fajr_ff_single_branch($data),
        );
    }
    return array(
        'source'      => 'fluentforms',
        'kind'        => 'credit',
        'order_id'    => (string) (int) $submission->id,
        'currency'    => strtoupper((string) $submission->currency),
        'total'       => $total,
        'paid_at'     => function_exists('current_time') ? current_time('Y-m-d') : gmdate('Y-m-d'),
        'gateway_ref' => fajr_ff_charge_id((int) $submission->id),
        'fee'         => $online,
        'allocations' => $allocations,
        // الدفع السريع (فورم 9 من غير تسجيل دخول): الخدمة بتبعت إيصال لإيميل كل طالب في Odoo
        'channel'     => (isset($data['fajr_channel']) && $data['fajr_channel'] === 'quick') ? 'quick' : '',
    );
}

/** سطر في سجل الإدخال في Fluent Forms (Entries > الإدخال > Logs) */
function fajr_ff_entry_log($submission, $status, $title, $description) {
    $log = array(
        'parent_source_id' => (int) $submission->form_id,
        'source_type'      => 'submission_item',
        'source_id'        => (int) $submission->id,
        'component'        => 'Fajr Odoo',
        'status'           => $status,
        'title'            => $title,
        'description'      => $description,
    );
    do_action('fluentform/log_data', $log);
    do_action('ff_log_data', $log); // الإصدارات القديمة
}

/** بيرجع array(HTTP code, JSON data) */
function fajr_pay_post($payload) {
    $response = wp_remote_post(FAJR_PAYMENTS_URL, array(
        'timeout' => 30,
        'headers' => array('Content-Type' => 'application/json', 'X-Webhook-Token' => FAJR_WEBHOOK_SECRET),
        'body'    => wp_json_encode($payload),
    ));
    if (is_wp_error($response)) {
        return array(0, null);
    }
    return array((int) wp_remote_retrieve_response_code($response), json_decode(wp_remote_retrieve_body($response), true));
}

function fajr_ff_send_payment($submission_id) {
    $submission_id = (int) $submission_id;
    $state_key = 'fajr_ff_odoo_' . $submission_id;
    if (in_array(get_option($state_key), array('done', 'manual'), true)) {
        return;
    }
    $submission = fajr_ff_submission($submission_id);
    if (!$submission || !in_array((int) $submission->form_id, fajr_ff_payment_form_ids(), true)) {
        return;
    }
    if ((string) $submission->payment_status !== 'paid' || strpos((string) $submission->payment_method, 'stripe') !== 0) {
        return; // Stripe المدفوع بس
    }
    if (FAJR_WEBHOOK_SECRET === '') {
        fajr_pay_log('FAJR_WEBHOOK_SECRET is empty - entry ' . $submission_id . ' not sent to Odoo');
        return;
    }

    list($code, $data) = fajr_pay_post(fajr_ff_payload($submission));
    $message = (is_array($data) && isset($data['message'])) ? sanitize_text_field($data['message']) : '';

    if ($code === 200) {
        update_option($state_key, 'done', false);
        $ids = isset($data['move_ids']) ? (array) $data['move_ids'] : (isset($data['payment_ids']) ? (array) $data['payment_ids'] : array($data['payment_id']));
        fajr_ff_entry_log($submission, 'success', 'Recorded in Odoo',
            'Draft journal entries ' . implode(', ', array_map('intval', $ids))
            . ' (Stripe to transfers account, then to each chosen branch and the student account), for the accountant to review.'
            . (!empty($data['warnings']) ? ' Check: ' . sanitize_text_field(implode('; ', (array) $data['warnings'])) : ''));
        return;
    }
    if ($code === 400 || $code === 422) {
        update_option($state_key, 'manual', false);
        update_option('fajr_ff_odoo_note_' . $submission_id, $message, false);
        fajr_ff_entry_log($submission, 'failed', 'NOT recorded in Odoo', $message . ': record this payment by hand.');
        fajr_pay_log('Entry ' . $submission_id . ' needs manual recording: ' . $message);
        return;
    }
    $tries_key = 'fajr_ff_odoo_tries_' . $submission_id;
    $tries = (int) get_option($tries_key) + 1;
    update_option($tries_key, $tries, false);
    if ($tries < FAJR_PAYMENTS_MAX_TRIES) {
        $delay = fajr_pay_retry_delay($tries);
        wp_schedule_single_event(time() + $delay, 'fajr_ff_pay_retry', array($submission_id));
        fajr_ff_entry_log($submission, 'info', 'Odoo not reached', 'HTTP ' . $code . ', retry ' . $tries . '/' . FAJR_PAYMENTS_MAX_TRIES . ' in ' . fajr_pay_retry_label($delay) . '.');
    } else {
        update_option($state_key, 'manual', false);
        update_option('fajr_ff_odoo_note_' . $submission_id, 'Odoo not reached after ' . $tries . ' tries (HTTP ' . $code . ')', false);
        fajr_ff_entry_log($submission, 'failed', 'NOT recorded in Odoo', 'After ' . $tries . ' tries (HTTP ' . $code . '): record this payment by hand.');
    }
    if ($code === 403) {
        fajr_pay_log('FORBIDDEN (403): FAJR_WEBHOOK_SECRET differs from WEBHOOK_SECRET on the server');
    }
}


// =====================================================================
// الدفعات اللي ماتسجلتش في Odoo (تاب Fajr Portal → Odoo sync، 1.16.0)
// كل دفعة Stripe مدفوعة (فورم المصروفات أو WooCommerce) من تاريخ معين ولسه مش "done": اترفضت (كود طالب غلط، ...)،
// أو المحاولات خلصت، أو لسه بتتعاد، أو ماتبعتتش خالص (الحدث ماوصلش). زرار "Send again" بيبعتها تاني فورًا.
// =====================================================================
if (!defined('FAJR_PAY_LIST_DAYS')) {
    define('FAJR_PAY_LIST_DAYS', 60); // الافتراضي: آخر 60 يوم
}

if (!defined('FAJR_PAY_LIST_FROM')) {
    // قبل كده الدفعات كانت بتتسجل باليد، فمابتظهرش (عشان "Send again" مايكررهاش في Odoo)
    define('FAJR_PAY_LIST_FROM', '2026-12-05');
}

function fajr_pay_list_since($raw) {
    $raw = is_string($raw) ? trim($raw) : '';
    $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? $raw : gmdate('Y-m-d', time() - FAJR_PAY_LIST_DAYS * 86400);
    return max($since, FAJR_PAY_LIST_FROM);
}

/** حالة دفعة مش مسجلة: array(status, why) */
function fajr_pay_unrecorded_status($state, $tries, $note) {
    if ($state === 'manual') {
        return array('not recorded', $note !== '' ? $note : 'Rejected or Odoo not reached');
    }
    if ($tries > 0) {
        return array('retrying', 'Odoo not reached, try ' . $tries . '/' . FAJR_PAYMENTS_MAX_TRIES);
    }
    return array('not sent', 'Never sent to Odoo');
}

/** الدفعات المدفوعة بـ Stripe من تاريخ $since اللي لسه ماتسجلتش في Odoo (الأحدث الأول) */
function fajr_pay_unrecorded($since) {
    global $wpdb;
    $since = fajr_pay_list_since($since);
    $items = array();
    $forms = fajr_ff_payment_form_ids();
    if ($forms && isset($wpdb)) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}fluentform_submissions WHERE form_id IN (" . implode(',', array_map('intval', $forms)) . ")"
            . " AND payment_status = 'paid' AND payment_method LIKE %s AND created_at >= %s ORDER BY id DESC LIMIT 500",
            'stripe%', $since . ' 00:00:00'));
        foreach ((array) $rows as $row) {
            $id = (int) $row->id;
            $state = get_option('fajr_ff_odoo_' . $id);
            if ($state === 'done') {
                continue;
            }
            $payload = fajr_ff_payload($row);
            list($status, $why) = fajr_pay_unrecorded_status($state, (int) get_option('fajr_ff_odoo_tries_' . $id), (string) get_option('fajr_ff_odoo_note_' . $id, ''));
            $items[] = array(
                'source' => 'ff', 'id' => $id, 'form' => (int) $row->form_id, 'date' => substr((string) $row->created_at, 0, 16),
                'codes' => array_values(array_filter(array_map(function ($a) { return $a['student_code']; }, $payload['allocations']))),
                'amount' => $payload['total'], 'currency' => $payload['currency'], 'status' => $status, 'why' => $why,
            );
        }
    }
    if (function_exists('wc_get_orders')) {
        $orders = wc_get_orders(array('limit' => 200, 'status' => array('processing', 'completed'), 'date_paid' => '>=' . $since,
                                      'orderby' => 'date', 'order' => 'DESC'));
        foreach ((array) $orders as $order) {
            if (strpos((string) $order->get_payment_method(), 'stripe') !== 0 || $order->get_meta('_fajr_odoo_status') === 'done') {
                continue;
            }
            list($status, $why) = fajr_pay_unrecorded_status((string) $order->get_meta('_fajr_odoo_status'),
                (int) $order->get_meta('_fajr_odoo_tries'), (string) $order->get_meta('_fajr_odoo_note'));
            $paid = $order->get_date_paid();
            $items[] = array(
                'source' => 'wc', 'id' => (int) $order->get_id(), 'form' => 0, 'date' => $paid ? $paid->date('Y-m-d H:i') : '',
                'codes' => array_filter(array((string) $order->get_meta('_fajr_student_code'))),
                'amount' => (float) $order->get_total(), 'currency' => (string) $order->get_currency(), 'status' => $status, 'why' => $why,
            );
        }
    }
    return $items;
}

/** يبعت دفعة لـ Odoo تاني من الأول (المحاولات بتتصفّر) وبيرجع رسالة بالنتيجة */
function fajr_pay_resend($source, $id) {
    $id = (int) $id;
    if ($source === 'ff') {
        foreach (array('fajr_ff_odoo_', 'fajr_ff_odoo_tries_', 'fajr_ff_odoo_note_') as $key) {
            delete_option($key . $id);
        }
        fajr_ff_send_payment($id);
        $state = get_option('fajr_ff_odoo_' . $id);
        $note = (string) get_option('fajr_ff_odoo_note_' . $id, '');
        $label = 'Payment entry #' . $id;
    } elseif ($source === 'wc' && function_exists('wc_get_order') && ($order = wc_get_order($id))) {
        foreach (array('_fajr_odoo_status', '_fajr_odoo_tries', '_fajr_odoo_note') as $key) {
            $order->delete_meta_data($key);
        }
        $order->save();
        fajr_pay_send_order($id);
        $order = wc_get_order($id);
        $state = (string) $order->get_meta('_fajr_odoo_status');
        $note = (string) $order->get_meta('_fajr_odoo_note');
        $label = 'Order #' . $id;
    } else {
        return 'Payment not found.';
    }
    if ($state === 'done') {
        return $label . ': recorded in Odoo as a draft for the accountant.';
    }
    if ($state === 'manual') {
        return $label . ': NOT recorded (' . $note . '). Fix it (e.g. the student code in the entry) and send again, or record it by hand.';
    }
    return $label . ': Odoo not reached, it will be retried automatically.';
}

function fajr_pay_resend_action() {
    if (!current_user_can('edit_users') || !check_admin_referer('fajr_pay_resend')) {
        wp_die('Not allowed.');
    }
    $source = isset($_POST['source']) ? sanitize_key(wp_unslash($_POST['source'])) : '';
    $message = fajr_pay_resend($source, isset($_POST['payment']) ? (int) $_POST['payment'] : 0);
    $since = isset($_POST['pay_since']) ? fajr_pay_list_since(sanitize_text_field(wp_unslash($_POST['pay_since']))) : '';
    wp_safe_redirect(admin_url('admin.php?page=fajr-portal&tab=odoo' . ($since ? '&pay_since=' . $since : '') . '&done=' . rawurlencode($message)));
    exit;
}
add_action('admin_post_fajr_pay_resend', 'fajr_pay_resend_action');

/** جدول الدفعات اللي ماتسجلتش (جوه تاب Odoo sync) */
function fajr_pay_unrecorded_section() {
    $since = fajr_pay_list_since(isset($_GET['pay_since']) ? sanitize_text_field(wp_unslash($_GET['pay_since'])) : '');
    $items = fajr_pay_unrecorded($since);
    echo '<h2>Payments not recorded in Odoo (' . count($items) . ')</h2>'
        . '<p>Stripe payments (fees form ' . esc_html(implode(',', fajr_ff_payment_form_ids())) . ' and shop orders) since the date that are not '
        . 'in Odoo yet (from ' . esc_html(FAJR_PAY_LIST_FROM) . ', when automatic recording started). "Send again" sends one to Odoo now; '
        . 'a payment already in Odoo is not recorded twice. A payment rejected for a wrong student code: correct the code in the entry first.</p>'
        . '<form method="get" style="margin-bottom:8px"><input type="hidden" name="page" value="fajr-portal"><input type="hidden" name="tab" value="odoo">'
        . '<label>Since <input type="date" name="pay_since" value="' . esc_attr($since) . '"></label> <button class="button">Show</button></form>'
        . '<table class="widefat striped"><thead><tr><th>Payment</th><th>Paid</th><th>Student code</th><th>Amount</th><th>Status</th><th></th></tr></thead><tbody>';
    if (!$items) {
        echo '<tr><td colspan="6">None: every payment since ' . esc_html($since) . ' is in Odoo.</td></tr>';
    }
    foreach ($items as $item) {
        $link = $item['source'] === 'ff'
            ? admin_url('admin.php?page=fluent_forms&route=entries&form_id=' . $item['form'] . '#/entries/' . $item['id'])
            : admin_url('post.php?post=' . $item['id'] . '&action=edit');
        echo '<tr><td><a href="' . esc_url($link) . '">' . ($item['source'] === 'ff' ? 'Entry #' : 'Order #') . (int) $item['id'] . '</a></td>'
            . '<td>' . esc_html($item['date']) . '</td><td>' . esc_html($item['codes'] ? implode(', ', $item['codes']) : '—') . '</td>'
            . '<td>' . esc_html(number_format((float) $item['amount'], 2) . ' ' . $item['currency']) . '</td>'
            . '<td><b>' . esc_html($item['status']) . '</b><br><small>' . esc_html($item['why']) . '</small></td><td>'
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">'
            . '<input type="hidden" name="action" value="fajr_pay_resend"><input type="hidden" name="source" value="' . esc_attr($item['source']) . '">'
            . '<input type="hidden" name="payment" value="' . (int) $item['id'] . '"><input type="hidden" name="pay_since" value="' . esc_attr($since) . '">'
            . wp_nonce_field('fajr_pay_resend', '_wpnonce', true, false) . '<button class="button button-small">Send again</button></form></td></tr>';
    }
    echo '</tbody></table>';
}
