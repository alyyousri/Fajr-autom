<?php
/**
 * WPCode Snippet: تسجيل مدفوعات WooCommerce (Stripe) في Odoo
 *
 * - بيضيف خانة "كود الطالب" إلزامية في صفحة الدفع (Checkout الكلاسيكي). الطالب اللي عامل دخول وكوده محفوظ على حسابه
 *   (من البوابة أو من فورم التسجيل) مابيكتبوش: الكود المحفوظ هو اللي بيتسجل بيه دايمًا.
 * - بعد نجاح الدفع بـ Stripe بيبعت الطلب لخدمة Fajr-autom (/payments/webhook) من السيرفر،
 *   والخدمة بتعمل في Odoo فاتورة + دفعة **مسودة** على الطالب بالكود، والمحاسب بيراجعها ويرحّلها.
 * - كل كتاب بيتسجل بالـ SKU بتاعه في WooCommerce = كود المنتج (Internal Reference) في Odoo.
 * - النتيجة بتظهر كملاحظة على الطلب. لو Odoo مش متاح بيعيد المحاولة كل 15 دقيقة (5 مرات).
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
    define('FAJR_PAYMENTS_MAX_TRIES', 5);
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
        $order->add_order_note('NOT recorded in Odoo (' . $message . '): record this payment by hand.');
        $order->save();
        fajr_pay_log('Order ' . $order_id . ' needs manual recording: ' . $message);
        return;
    }
    // 0 / 403 / 5xx: نعيد بعد شوية
    $tries = (int) $order->get_meta('_fajr_odoo_tries') + 1;
    $order->update_meta_data('_fajr_odoo_tries', $tries);
    if ($tries < FAJR_PAYMENTS_MAX_TRIES) {
        wp_schedule_single_event(time() + 15 * MINUTE_IN_SECONDS, 'fajr_pay_retry', array($order_id));
        $order->add_order_note('Odoo not reached (HTTP ' . $code . '), retry ' . $tries . '/' . FAJR_PAYMENTS_MAX_TRIES . ' in 15 min.');
    } else {
        $order->update_meta_data('_fajr_odoo_status', 'manual');
        $order->add_order_note('NOT recorded in Odoo after ' . $tries . ' tries (HTTP ' . $code . '): record this payment by hand.');
    }
    if ($code === 403) {
        fajr_pay_log('FORBIDDEN (403): FAJR_WEBHOOK_SECRET differs from WEBHOOK_SECRET on the server');
    }
    $order->save();
}
