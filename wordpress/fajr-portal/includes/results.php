<?php
/**
 * Fajr – student results by code without loading the server (part of the Fajr Student Portal plugin, 1.17.0).
 *
 * The results table stays where it is (wpDataTables, table FAJR_RESULTS_TABLE_ID). WordPress sends a copy of it to
 * the Fajr-autom service, and the results page only holds a search box: the visitor's browser asks the service
 * directly (fajr-autom.onrender.com/results/lookup?code=...), so a search runs no PHP on this server and the page itself
 * can be cached. That is what brought the sites down after the 28 Dec announcement: every search was a full PHP request.
 *
 * [fajr_results]   the search box (put it on a page; the page has no nonce, so page caching is safe)
 *
 * The copy is sent again by itself within 10 minutes of any change to the table, and with "Publish now" in
 * Fajr Portal → Results. After a restart the service asks for it at /wp-json/fajr/v1/results-export (with the webhook
 * secret). Columns hidden in wpDataTables, and its wdt_* columns, are not sent, except the code columns.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('FAJR_RESULTS_TABLE_ID')) {
    define('FAJR_RESULTS_TABLE_ID', 33);
}
if (!defined('FAJR_RESULTS_CODE_COLUMNS')) {
    // the columns (their titles in wpDataTables) the visitor's code is matched against: full code, or the number alone
    define('FAJR_RESULTS_CODE_COLUMNS', 'كود الطالب,رقم الطالب');
}
define('FAJR_RESULTS_STATE', 'fajr_results_state');

function fajr_results_service_url($path) {
    if (defined('FAJR_RESULTS_SERVICE_URL')) {
        return rtrim(FAJR_RESULTS_SERVICE_URL, '/') . $path;
    }
    if (function_exists('fajr_portal_service_url')) {
        return fajr_portal_service_url($path);
    }
    return 'https://fajr-autom.onrender.com' . $path;
}

function fajr_results_secret() {
    return defined('FAJR_WEBHOOK_SECRET') ? (string) FAJR_WEBHOOK_SECRET : '';
}

function fajr_results_code_columns() {
    return array_values(array_filter(array_map('trim', explode(',', (string) FAJR_RESULTS_CODE_COLUMNS))));
}

/** A copy of the wpDataTables table: array(title, columns, code_columns, rows), or a string with the problem. */
function fajr_results_snapshot() {
    global $wpdb;
    $id = (int) FAJR_RESULTS_TABLE_ID;
    $table = $wpdb->get_row($wpdb->prepare("SELECT title, mysql_table_name FROM {$wpdb->prefix}wpdatatables WHERE id = %d", $id));
    if (!$table) {
        return 'wpDataTables table ' . $id . ' was not found.';
    }
    $source = (string) $table->mysql_table_name;
    if (!preg_match('/^[A-Za-z0-9_]+$/', $source)) {
        return 'Table ' . $id . ' is not a table stored in the database (manual or imported table).';
    }
    $cols = $wpdb->get_results($wpdb->prepare(
        "SELECT orig_header, display_header, visible FROM {$wpdb->prefix}wpdatatables_columns WHERE table_id = %d ORDER BY pos", $id));
    $codes = fajr_results_code_columns();
    $keep = array();
    foreach ((array) $cols as $col) {
        $orig = (string) $col->orig_header;
        $title = trim((string) $col->display_header) !== '' ? trim((string) $col->display_header) : $orig;
        $is_code = in_array($title, $codes, true);
        if (!preg_match('/^[A-Za-z0-9_]+$/', $orig) || (!$is_code && (strpos($orig, 'wdt_') === 0 || (string) $col->visible === '0'))) {
            continue;
        }
        $keep[$orig] = $title;
    }
    if (!array_intersect($keep, $codes)) {
        return 'None of the code columns (' . implode(', ', $codes) . ') is in table ' . $id . '.';
    }
    $select = implode(', ', array_map(function ($c) { return '`' . $c . '`'; }, array_keys($keep)));
    $rows = $wpdb->get_results("SELECT {$select} FROM `{$source}`", ARRAY_N);
    if (!is_array($rows)) {
        return 'Table ' . $id . ' could not be read.';
    }
    return array('title' => (string) $table->title, 'columns' => array_values($keep), 'code_columns' => $codes, 'rows' => $rows);
}

/** Sends the copy to the service. Returns array(ok, message). */
function fajr_results_publish($force = false) {
    $snapshot = fajr_results_snapshot();
    if (is_string($snapshot)) {
        return array(false, $snapshot);
    }
    if (fajr_results_secret() === '') {
        return array(false, 'FAJR_WEBHOOK_SECRET is not set in wp-config.php.');
    }
    $body = wp_json_encode($snapshot);
    $hash = md5($body);
    $state = get_option(FAJR_RESULTS_STATE, array());
    $state = is_array($state) ? $state : array();
    if (!$force && isset($state['hash']) && $state['hash'] === $hash && time() - (int) ($state['sent'] ?? 0) < 6 * HOUR_IN_SECONDS) {
        return array(true, 'No change since the last copy.');
    }
    $response = wp_remote_post(fajr_results_service_url('/results/publish'), array(
        'timeout' => 45,
        'headers' => array('Content-Type' => 'application/json', 'X-Webhook-Token' => fajr_results_secret()),
        'body'    => $body,
    ));
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $data = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    if ($code !== 200 || !is_array($data)) {
        $why = is_array($data) && isset($data['message']) ? $data['message'] : ($code ? 'HTTP ' . $code : 'no answer');
        update_option(FAJR_RESULTS_STATE, array_merge($state, array('error' => $why, 'tried' => time())), false);
        return array(false, 'The results service did not take the copy (' . $why . ').');
    }
    update_option(FAJR_RESULTS_STATE, array('hash' => $hash, 'sent' => time(), 'rows' => count($snapshot['rows']),
                                             'codes' => (int) ($data['codes'] ?? 0)), false);
    return array(true, count($snapshot['rows']) . ' result rows sent (' . (int) ($data['codes'] ?? 0) . ' student codes).');
}

// every 10 minutes: send again only if the table changed (or once every 6 hours)
add_filter('cron_schedules', function ($schedules) {
    $schedules['fajr_10min'] = array('interval' => 10 * MINUTE_IN_SECONDS, 'display' => 'Every 10 minutes (Fajr)');
    return $schedules;
});
add_action('init', function () {
    if (!wp_next_scheduled('fajr_results_cron')) {
        wp_schedule_event(time() + 120, 'fajr_10min', 'fajr_results_cron');
    }
});
add_action('fajr_results_cron', function () {
    fajr_results_publish(false);
});

// the service asks for the copy after a restart
add_action('rest_api_init', function () {
    register_rest_route('fajr/v1', '/results-export', array(
        'methods'             => 'GET',
        'permission_callback' => function ($request) {
            $secret = fajr_results_secret();
            return $secret !== '' && hash_equals($secret, (string) $request->get_header('x-webhook-token'));
        },
        'callback'            => function () {
            $snapshot = fajr_results_snapshot();
            return is_string($snapshot) ? new WP_Error('fajr_results', $snapshot, array('status' => 404)) : $snapshot;
        },
    ));
});

/** [fajr_results]: the search box. Static: the search goes from the browser to the service. */
function fajr_results_shortcode($atts = array()) {
    $atts = shortcode_atts(array('title' => 'Student results', 'placeholder' => 'Student code / كود الطالب'), $atts, 'fajr_results');
    $url = fajr_results_service_url('/results/lookup');
    ob_start();
    ?>
<div class="fajr-results" dir="auto">
<style>
.fajr-results{max-width:760px;margin:0 auto;font-family:Tajawal,sans-serif}
.fajr-results form{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0}
.fajr-results input{flex:1;min-width:200px;padding:10px 12px;border:1px solid #c9ccd8;border-radius:8px;font-size:16px}
.fajr-results button{padding:10px 20px;border:0;border-radius:8px;background:#252A51;color:#fff;font-size:16px;cursor:pointer}
.fajr-results button[disabled]{opacity:.6}
.fajr-results .fr-msg{margin:10px 0;color:#BA343A}
.fajr-results .fr-card{border:1px solid #e1e3ea;border-radius:10px;padding:12px 16px;margin:12px 0;background:#fff}
.fajr-results table{width:100%;border-collapse:collapse}
.fajr-results th,.fajr-results td{padding:7px 8px;border-bottom:1px solid #eef0f4;text-align:start;vertical-align:top}
.fajr-results th{width:40%;color:#555;font-weight:600}
</style>
<h3><?php echo esc_html($atts['title']); ?></h3>
<form class="fr-form">
  <input name="code" autocomplete="off" required placeholder="<?php echo esc_attr($atts['placeholder']); ?>">
  <button type="submit">Show / عرض</button>
</form>
<div class="fr-msg" aria-live="polite"></div>
<div class="fr-out"></div>
<script>
(function(){
var root=document.currentScript.parentNode,form=root.querySelector('.fr-form'),msg=root.querySelector('.fr-msg'),out=root.querySelector('.fr-out');
var URL=<?php echo wp_json_encode($url); ?>;
var TEXT={not_found:'No result for this code. Please check it. / لا توجد نتيجة لهذا الكود، تأكد منه.',
 several:'Several students have this number: please write the full student code. / الرقم لأكثر من طالب، اكتب الكود كاملًا.',
 too_many:'Too many searches. Please wait a few minutes. / محاولات كثيرة، انتظر بضع دقائق.',
 unavailable:'Results are not available right now. Please try again shortly. / النتائج غير متاحة الآن، حاول بعد قليل.'};
function esc(s){var d=document.createElement('div');d.textContent=s==null?'':String(s);return d.innerHTML;}
form.addEventListener('submit',function(e){
 e.preventDefault();var code=form.code.value.trim();if(!code)return;
 var btn=form.querySelector('button');btn.disabled=true;msg.textContent='…';out.innerHTML='';
 fetch(URL+'?code='+encodeURIComponent(code),{credentials:'omit'}).then(function(r){return r.json();}).then(function(d){
  if(d.status!=='ok'){msg.textContent=TEXT[d.status]||TEXT.unavailable;return;}
  msg.textContent='';
  out.innerHTML=d.rows.map(function(row){
   return '<div class="fr-card"><table>'+d.columns.map(function(c,i){return row[i]===''?'':'<tr><th>'+esc(c)+'</th><td>'+esc(row[i])+'</td></tr>';}).join('')+'</table></div>';
  }).join('');
 }).catch(function(){msg.textContent=TEXT.unavailable;}).then(function(){btn.disabled=false;});
});
})();
</script>
</div>
    <?php
    return ob_get_clean();
}
add_shortcode('fajr_results', 'fajr_results_shortcode');

/** Fajr Portal → Results */
function fajr_results_admin_tab() {
    $state = get_option(FAJR_RESULTS_STATE, array());
    $state = is_array($state) ? $state : array();
    echo '<p>Results are searched by code on a page with the shortcode <code>[fajr_results]</code>. The search goes from the '
        . 'visitor\'s browser to the results service, not to this server, so many visitors at once do not load the site. '
        . 'The service holds a copy of wpDataTables table <b>' . (int) FAJR_RESULTS_TABLE_ID . '</b> (codes matched in: '
        . esc_html(implode(', ', fajr_results_code_columns())) . '). The copy is sent again within 10 minutes of any change; '
        . 'press "Publish now" right after entering new results.</p>';
    echo '<table class="widefat striped" style="max-width:700px"><tbody>'
        . '<tr><th>Last copy sent</th><td>' . (!empty($state['sent']) ? esc_html(wp_date('Y-m-d H:i', (int) $state['sent'])) : '—') . '</td></tr>'
        . '<tr><th>Rows / student codes</th><td>' . (int) ($state['rows'] ?? 0) . ' / ' . (int) ($state['codes'] ?? 0) . '</td></tr>'
        . (!empty($state['error']) ? '<tr><th>Last problem</th><td>' . esc_html($state['error']) . ' ('
            . esc_html(wp_date('Y-m-d H:i', (int) ($state['tried'] ?? 0))) . ')</td></tr>' : '')
        . '</tbody></table>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:12px">'
        . '<input type="hidden" name="action" value="fajr_results_publish">' . wp_nonce_field('fajr_results_publish', '_wpnonce', true, false)
        . '<button class="button button-primary">Publish now</button></form>';
}

add_action('admin_post_fajr_results_publish', function () {
    if (!current_user_can('edit_users') || !check_admin_referer('fajr_results_publish')) {
        wp_die('Not allowed.');
    }
    list($ok, $message) = fajr_results_publish(true);
    wp_safe_redirect(admin_url('admin.php?page=fajr-portal&tab=results&done=' . rawurlencode(($ok ? '' : 'Not sent: ') . $message)));
    exit;
});
