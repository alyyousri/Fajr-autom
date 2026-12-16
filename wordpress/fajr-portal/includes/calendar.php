<?php
/**
 * Fajr – Academic calendar (part of the Fajr Student Portal plugin).
 *
 * [fajr_calendar]                      the calendar page (month + list views)
 * [fajr_upcoming count="4" ...]        upcoming dates block (home page)
 * 'fajr_course_dates' filter           feeds [fajr_course_dates program="..."] on the course posts
 *
 * The dates are edited from the admin page: Fajr Portal → Calendar (saved in the option 'fajr_calendar').
 * Until they are saved once, the defaults below are used (the dates of the old "Academic calendar" snippet).
 *
 * The old snippet used the names fajr_calendar_data(), fajr_cal_*(); this file uses fajr_pcal_*() so both can be
 * loaded together. While the snippet is still active it keeps the shortcodes, and this module only shows the admin
 * tab (with an "import from the snippet" button). Turn the snippet off and the plugin takes over on the next page.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('FAJR_PCAL_OPTION', 'fajr_calendar');

/** The dates of the old snippet: used until the calendar is saved from the admin page. */
function fajr_pcal_defaults() {
    return array(
        // number, start, end, activity day ('' = not set yet, 'none' = no activity day), Thursday class days
        'cycles'   => array(
            array(381, '2026-12-06', '2026-12-28', '2026-12-24', array()),
            array(382, '2027-01-02', '2027-01-26', '2027-01-21', array()),
            array(383, '2027-01-31', '2027-02-24', 'none', array()),
            array(384, '2027-03-15', '2027-04-07', '', array('2027-03-18')),
            array(385, '2027-04-12', '2027-05-05', '2027-04-29', array('2027-04-15')),
            array(386, '2027-05-10', '2027-06-09', '2027-06-03', array('2027-05-13')),
            array(387, '2027-06-15', '2027-07-11', '2027-07-01', array()),
            array(388, '2027-07-17', '2027-08-10', '2027-08-05', array()),
            array(389, '2027-08-15', '2027-09-08', '2027-09-02', array()),
            array(390, '2027-09-13', '2027-10-09', '2027-09-30', array()),
            array(391, '2027-10-12', '2027-11-08', '2027-10-28', array()),
            array(392, '2027-11-13', '2027-12-05', '2027-12-02', array()),
            array(393, '2027-12-12', '2028-01-05', '2027-12-30', array()),
        ),
        // title, start, end
        'breaks'   => array(
            array('Ramadan & Eid Al-Fitr break', '2027-02-25', '2027-03-12'),
            array('Eid Al-Adha break', '2027-05-15', '2027-05-19'),
        ),
        // slug (matches [fajr_course_dates program=...]), title, levels, periods, details page path
        'programs' => array(
            array('sibawih-1', 'Sibawih I (Summer Intensive)', '1 level', array(array('2027-07-17', '2027-07-28')), '/sibawih-1-intensive-summer/'),
            array('sibawih-2', 'Sibawih II (Summer Intensive)', '2 levels', array(array('2027-07-31', '2027-08-11'), array('2027-08-14', '2027-08-25')), '/sibawih-2-intensive-summer/'),
            array('ibn-aqeel-1', 'Ibn Aqeel I (Summer Intensive)', '3 levels', array(array('2027-07-17', '2027-07-28'), array('2027-07-31', '2027-08-11'), array('2027-08-14', '2027-08-25')), '/ibn-aqeel-1-intensive-summer/'),
            array('ibn-aqeel-2', 'Ibn Aqeel II (Summer Intensive)', '4 levels', array(array('2027-07-17', '2027-07-28'), array('2027-07-31', '2027-08-11'), array('2027-08-14', '2027-08-25'), array('2027-08-28', '2027-09-08')), '/ibn-aqeel-2-intensive-summer/'),
            array('ibn-hisham', 'Ibn Hisham (Winter Intensive)', '2 levels', array(array('2027-12-18', '2027-12-29'), array('2028-01-01', '2028-01-12')), '/ibn-hisham-intensive-winter/'),
            array('ibn-hisham-1', 'Ibn Hisham I (Winter Intensive)', '1 level', array(array('2028-01-01', '2028-01-12')), '/ibn-hisham-intensive-winter/'),
        ),
        // title, start, end, details page path, short note
        'events'   => array(),
        'links'    => array(
            'cycle'    => '/classical-arabic-foss-ha-adults/',
            'activity' => '',
        ),
    );
}

/** The calendar as saved from the admin page (or the defaults). */
function fajr_pcal_data() {
    $saved = get_option(FAJR_PCAL_OPTION);
    if (!is_array($saved) || !isset($saved['cycles'])) {
        return fajr_pcal_defaults();
    }
    return array_merge(fajr_pcal_defaults(), $saved);
}

/** The old snippet is still active? (it defines fajr_calendar_data) */
function fajr_pcal_snippet_active() {
    return function_exists('fajr_calendar_data');
}

/** Visual identity of each type: label, colour, icon. */
function fajr_pcal_types() {
    return array(
        'cycle'     => array('Regular Courses', '#16213e', '📘'),
        'intensive' => array('Intensive Courses', '#c8162d', '⚡'),
        'event'     => array('Events & Trips', '#7b3fa0', '🚌'),
        'activity'  => array('Activity Days', '#c99a2e', '★'),
        'break'     => array('Holidays', '#8a94a6', '🌙'),
        'workday'   => array('Thursday Classes', '#0f8b8d', '🕘'),
    );
}

/** Human date range, e.g. "July 17 – 28, 2027" or "December 18, 2027 – January 12, 2028". */
function fajr_pcal_range($start, $end) {
    $s = strtotime($start);
    $e = strtotime($end);
    if (date('Y', $s) !== date('Y', $e)) {
        return date('F j, Y', $s) . ' – ' . date('F j, Y', $e);
    }
    if (date('m', $s) !== date('m', $e)) {
        return date('F j', $s) . ' – ' . date('F j, Y', $e);
    }
    if ($start === $end) {
        return date('F j, Y', $s);
    }
    return date('F j', $s) . ' – ' . date('j, Y', $e);
}

/** A details path ("/page/") or a full URL → URL; '' stays ''. */
function fajr_pcal_url($path) {
    if (!$path) {
        return '';
    }
    return preg_match('#^https?://#i', $path) ? $path : home_url($path);
}

function fajr_pcal_course_dates($dates, $program) {
    foreach (fajr_pcal_data()['programs'] as $p) {
        if ($p[0] === $program && $p[3]) {
            $periods = $p[3];
            $last = end($periods);
            return fajr_pcal_range($periods[0][0], $last[1]);
        }
    }
    return $dates;
}

/** Flat event list for the front end. */
function fajr_pcal_events() {
    $d = fajr_pcal_data();
    $links = $d['links'];
    $out = array();
    foreach ($d['cycles'] as $c) {
        $out[] = array('t' => 'cycle', 'title' => 'Level Cycle ' . $c[0], 's' => $c[1], 'e' => $c[2],
            'note' => 'Regular Fus-ha classes: a new level starts.', 'url' => fajr_pcal_url($links['cycle']));
        if ($c[3] && $c[3] !== 'none') {
            $out[] = array('t' => 'activity', 'title' => 'Activity Day', 's' => $c[3], 'e' => $c[3],
                'note' => 'Cultural activity for students of cycle ' . $c[0] . '.', 'url' => fajr_pcal_url($links['activity']));
        }
        foreach ($c[4] as $w) {
            $out[] = array('t' => 'workday', 'title' => 'Classes on Thursday', 's' => $w, 'e' => $w,
                'note' => 'Thursday is a regular class day this week (cycle ' . $c[0] . ').', 'url' => '');
        }
    }
    foreach ($d['breaks'] as $b) {
        $out[] = array('t' => 'break', 'title' => $b[0], 's' => $b[1], 'e' => $b[2], 'note' => 'The center is closed; no classes.', 'url' => '');
    }
    foreach ($d['programs'] as $p) {
        $periods = $p[3];
        if (!$periods) {
            continue;
        }
        $last = end($periods);
        $parts = array();
        foreach ($periods as $i => $pr) {
            $parts[] = 'Level ' . ($i + 1) . ': ' . fajr_pcal_range($pr[0], $pr[1]);
        }
        $out[] = array('t' => 'intensive', 'title' => $p[1], 's' => $periods[0][0], 'e' => $last[1],
            'short' => preg_replace('/\s*\(.*$/', '', $p[1]),
            'note' => $p[2] . (count($parts) > 1 ? ' · ' . implode(' · ', $parts) : ''), 'url' => fajr_pcal_url($p[4]));
    }
    foreach ($d['events'] as $ev) {
        $out[] = array('t' => 'event', 'title' => $ev[0], 's' => $ev[1], 'e' => $ev[2], 'note' => isset($ev[4]) ? $ev[4] : '',
            'url' => fajr_pcal_url($ev[3]));
    }
    usort($out, function ($a, $b) { return strcmp($a['s'], $b['s']); });
    return $out;
}

/** Shared CSS variables and chip styles (printed once). */
function fajr_pcal_base_css() {
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;
    $css = '.fajr-cal,.fajr-up{';
    foreach (fajr_pcal_types() as $k => $t) {
        $css .= '--c-' . $k . ':' . $t[1] . ';';
    }
    $css .= '}';
    foreach (fajr_pcal_types() as $k => $t) {
        $css .= '.ft-' . $k . '{--c:var(--c-' . $k . ')}';
    }
    return '<style>' . $css . '</style>';
}

function fajr_pcal_shortcode() {
    $types = fajr_pcal_types();
    $list = fajr_pcal_events();
    if (!$list) {
        return '<p class="fajr-cal-empty">The calendar will be published soon.</p>';
    }
    $events = wp_json_encode($list);
    $tjson = wp_json_encode($types);
    ob_start();
    echo fajr_pcal_base_css();
    ?>
<div class="fajr-cal" id="fajr-cal">
	<div class="fc-top">
		<div class="fc-filters" role="group" aria-label="Filter by type">
			<?php foreach ($types as $k => $t) : ?>
			<button type="button" class="fc-chip on ft-<?php echo esc_attr($k); ?>" data-t="<?php echo esc_attr($k); ?>" aria-pressed="true"><span class="fc-ic"><?php echo esc_html($t[2]); ?></span><?php echo esc_html($t[0]); ?></button>
			<?php endforeach; ?>
		</div>
		<div class="fc-views" role="tablist">
			<button type="button" class="fc-view on" data-v="month">Month</button>
			<button type="button" class="fc-view" data-v="list">List</button>
		</div>
	</div>
	<div class="fc-month">
		<div class="fc-nav">
			<button type="button" class="fc-prev" aria-label="Previous month">‹</button>
			<h3 class="fc-title"></h3>
			<button type="button" class="fc-next" aria-label="Next month">›</button>
		</div>
		<div class="fc-grid"></div>
		<div class="fc-day-detail" hidden></div>
	</div>
	<div class="fc-list" hidden></div>
</div>
<style>
.fajr-cal{color:#1d2433;max-width:1180px;margin:0 auto}
.fajr-cal *{box-sizing:border-box}
.fc-top{display:flex;flex-wrap:wrap;gap:12px;justify-content:space-between;align-items:center;margin-bottom:18px}
.fc-filters{display:flex;flex-wrap:wrap;gap:8px}
.fc-chip{border:2px solid var(--c);background:#fff;color:var(--c);border-radius:999px;padding:6px 14px 6px 10px;font-size:14px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:7px;line-height:1.2;transition:.15s}
.fc-chip.on{background:var(--c);color:#fff}
.fc-chip:not(.on){opacity:.6}
.fc-ic{font-size:14px;line-height:1}
.fc-views{display:flex;background:#eef0f4;border-radius:999px;padding:3px}
.fc-view{border:0;background:transparent;border-radius:999px;padding:7px 16px;font-size:14px;cursor:pointer;color:#3a4256}
.fc-view.on{background:#16213e;color:#fff}
.fc-nav{display:flex;align-items:center;justify-content:space-between;margin-bottom:10px}
.fc-title{margin:0;font-size:22px;color:#16213e}
.fc-prev,.fc-next{width:40px;height:40px;border-radius:50%;border:1px solid #d9dce3;background:#fff;font-size:22px;cursor:pointer;color:#16213e}
.fc-prev:disabled,.fc-next:disabled{opacity:.3;cursor:default}
.fc-grid{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));border:1px solid #e3e5ea;border-radius:14px;overflow:hidden;background:#e3e5ea;gap:1px}
.fc-dow{background:#16213e;color:#fff;text-align:center;font-size:13px;font-weight:600;padding:9px 2px}
.fc-cell{background:#fff;min-height:112px;padding:6px;cursor:pointer}
.fc-cell.out{background:#fafbfc;color:#b3b9c5}
.fc-cell.out .fc-ev{opacity:.55}
.fc-cell.today .fc-n{background:#c8162d;color:#fff}
.fc-cell.sel{outline:2px solid #16213e;outline-offset:-2px}
.fc-n{display:inline-flex;width:26px;height:26px;border-radius:50%;align-items:center;justify-content:center;font-size:13px;font-weight:600}
a.fc-ev,span.fc-ev{display:block;font-size:11.5px;line-height:1.3;border-radius:5px;padding:2px 6px;margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#fff;background:var(--c);text-decoration:none}
a.fc-ev:hover{filter:brightness(1.15);color:#fff}
.fc-ev.ft-break{background:repeating-linear-gradient(135deg,var(--c) 0 6px,#9aa3b4 6px 12px)}
.fc-ev.ft-workday{background:#fff;color:var(--c);border:1.5px dashed var(--c)}
.fc-ev.ft-activity{border-left:4px solid #8a6a17}
.fc-ev.ft-intensive{font-weight:700}
.fc-more{font-size:11px;color:#6b7385;margin-top:3px}
.fc-day-detail{margin-top:14px;background:#f7f5f0;border-radius:14px;padding:16px 18px}
.fc-day-detail h4{margin:0 0 6px;color:#16213e;font-size:17px}
.fc-item{display:flex;gap:12px;align-items:flex-start;padding:12px 4px;border-top:1px solid #e6e2d8;text-decoration:none;color:inherit;border-radius:8px}
.fc-item:first-of-type{border-top:0}
a.fc-item:hover{background:rgba(22,33,62,.05)}
.fc-badge{flex:0 0 34px;height:34px;border-radius:9px;background:var(--c);color:#fff;display:flex;align-items:center;justify-content:center;font-size:16px}
.fc-item b{display:block;color:#1d2433;font-size:15px}
.fc-item small{display:block;color:#5d6578;font-size:13.5px;margin-top:2px}
.fc-go{margin-left:auto;align-self:center;color:var(--c);font-weight:700;font-size:13px;white-space:nowrap}
.fc-list h4{margin:22px 0 8px;color:#16213e;font-size:18px;border-bottom:2px solid #c99a2e;padding-bottom:6px}
.fc-empty{color:#6b7385;padding:16px 0}
@media (max-width:767px){
.fc-cell{min-height:60px;padding:3px}
a.fc-ev,span.fc-ev{font-size:0;height:6px;padding:0;border-radius:3px;margin-top:3px;border:0;pointer-events:none}
.fc-more{display:none}
.fc-n{width:22px;height:22px;font-size:12px}
.fc-dow{font-size:11px;padding:7px 0}
.fc-title{font-size:18px}
.fc-top{flex-direction:column;align-items:stretch}
.fc-views{align-self:flex-start}
.fc-chip{font-size:13px;padding:5px 11px 5px 8px}
}
</style>
<script>
(function(){
var EV=<?php echo $events; ?>,TY=<?php echo $tjson; ?>;
var root=document.getElementById('fajr-cal');if(!root)return;
var MON=['January','February','March','April','May','June','July','August','September','October','November','December'];
var DOW=['Sat','Sun','Mon','Tue','Wed','Thu','Fri'];
var on={};Object.keys(TY).forEach(function(k){on[k]=1});
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function iso(d){return d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2)+'-'+('0'+d.getDate()).slice(-2)}
function parse(s){var p=s.split('-');return new Date(+p[0],p[1]-1,+p[2])}
function fmt(s){var d=parse(s);return MON[d.getMonth()].slice(0,3)+' '+d.getDate()+', '+d.getFullYear()}
function rng(e){return e.s===e.e?fmt(e.s):fmt(e.s)+' – '+fmt(e.e)}
var first=parse(EV[0].s),last=parse(EV.reduce(function(m,e){return e.e>m?e.e:m},EV[0].e));
var minM=new Date(first.getFullYear(),first.getMonth(),1),maxM=new Date(last.getFullYear(),last.getMonth(),1);
var now=new Date();var cur=new Date(now.getFullYear(),now.getMonth(),1);if(cur<minM)cur=minM;if(cur>maxM)cur=maxM;
var todayIso=iso(now),selIso=null;
var order={break:0,event:1,activity:2,workday:3,intensive:4,cycle:5};
function evOn(d){return EV.filter(function(e){return on[e.t]&&e.s<=d&&e.e>=d}).sort(function(a,b){return order[a.t]-order[b.t]})}
function chip(e){var t=TY[e.t],lab=esc(t[2]+' '+(e.short||e.title));return e.url?'<a class="fc-ev ft-'+e.t+'" href="'+esc(e.url)+'" title="'+esc(e.title)+'">'+lab+'</a>':'<span class="fc-ev ft-'+e.t+'" title="'+esc(e.title)+'">'+lab+'</span>'}
function item(e){var t=TY[e.t],inner='<span class="fc-badge">'+t[2]+'</span><div><b>'+esc(e.title)+'</b><small>'+rng(e)+' · '+esc(t[0])+'</small>'+(e.note?'<small>'+esc(e.note)+'</small>':'')+'</div>';
 return e.url?'<a class="fc-item ft-'+e.t+'" href="'+esc(e.url)+'">'+inner+'<span class="fc-go">Details →</span></a>':'<div class="fc-item ft-'+e.t+'">'+inner+'</div>'}
function month(){
 var y=cur.getFullYear(),m=cur.getMonth();
 root.querySelector('.fc-title').textContent=MON[m]+' '+y;
 root.querySelector('.fc-prev').disabled=cur<=minM;root.querySelector('.fc-next').disabled=cur>=maxM;
 var start=new Date(y,m,1);start.setDate(1-((start.getDay()+1)%7));
 var h=DOW.map(function(d){return '<div class="fc-dow">'+d+'</div>'}).join('');
 for(var i=0;i<42;i++){var d=new Date(start);d.setDate(start.getDate()+i);if(i>=35&&d.getMonth()!==m)break;
  var di=iso(d),evs=evOn(di);
  h+='<div class="fc-cell'+(d.getMonth()!==m?' out':'')+(di===todayIso?' today':'')+(di===selIso?' sel':'')+'" data-d="'+di+'" tabindex="0"><span class="fc-n">'+d.getDate()+'</span>'+evs.slice(0,4).map(chip).join('')+(evs.length>4?'<div class="fc-more">+'+(evs.length-4)+' more</div>':'')+'</div>';}
 root.querySelector('.fc-grid').innerHTML=h;
}
function detail(di){selIso=di;month();var box=root.querySelector('.fc-day-detail'),evs=evOn(di);box.hidden=false;
 box.innerHTML='<h4>'+fmt(di)+'</h4>'+(evs.length?evs.map(item).join(''):'<div class="fc-empty">No events on this day.</div>');}
function list(){var g={},keys=[];EV.forEach(function(e){if(!on[e.t]||e.e<todayIso)return;var d=parse(e.s<todayIso?todayIso:e.s),k=MON[d.getMonth()]+' '+d.getFullYear();if(!g[k]){g[k]=[];keys.push(k)}g[k].push(e)});
 root.querySelector('.fc-list').innerHTML=keys.length?keys.map(function(k){return '<h4>'+k+'</h4>'+g[k].map(item).join('')}).join(''):'<div class="fc-empty">No upcoming events.</div>';}
root.addEventListener('click',function(ev){
 if(ev.target.closest('a'))return;
 var t=ev.target.closest('button,.fc-cell');if(!t)return;
 if(t.classList.contains('fc-chip')){t.classList.toggle('on');var o=t.classList.contains('on');t.setAttribute('aria-pressed',o);on[t.dataset.t]=o?1:0;month();list();if(selIso)detail(selIso);}
 else if(t.classList.contains('fc-view')){root.querySelectorAll('.fc-view').forEach(function(b){b.classList.toggle('on',b===t)});var v=t.dataset.v;root.querySelector('.fc-month').hidden=v!=='month';root.querySelector('.fc-list').hidden=v!=='list';}
 else if(t.classList.contains('fc-prev')){cur=new Date(cur.getFullYear(),cur.getMonth()-1,1);month()}
 else if(t.classList.contains('fc-next')){cur=new Date(cur.getFullYear(),cur.getMonth()+1,1);month()}
 else if(t.classList.contains('fc-cell')){detail(t.dataset.d)}
});
root.addEventListener('keydown',function(ev){if(ev.key==='Enter'&&ev.target.classList&&ev.target.classList.contains('fc-cell'))detail(ev.target.dataset.d)});
month();list();
})();
</script>
    <?php
    return ob_get_clean();
}

function fajr_pcal_upcoming_shortcode($atts) {
    $a = shortcode_atts(array('count' => 4, 'types' => 'cycle,intensive,event,activity', 'calendar' => '/calendar/'), $atts, 'fajr_upcoming');
    $want = array_map('trim', explode(',', $a['types']));
    $types = fajr_pcal_types();
    $today = current_time('Y-m-d');
    $list = array();
    foreach (fajr_pcal_events() as $e) {
        if (in_array($e['t'], $want, true) && $e['s'] >= $today) {
            $list[] = $e;
        }
        if (count($list) >= (int) $a['count']) {
            break;
        }
    }
    ob_start();
    echo fajr_pcal_base_css();
    ?>
<div class="fajr-up">
	<div class="fu-grid">
	<?php foreach ($list as $e) :
        $t = $types[$e['t']];
        $s = strtotime($e['s']);
        $tag = $e['url'] ? 'a' : 'div';
        ?>
		<<?php echo $tag; ?> class="fu-card ft-<?php echo esc_attr($e['t']); ?>"<?php echo $e['url'] ? ' href="' . esc_url($e['url']) . '"' : ''; ?>>
			<span class="fu-date"><b><?php echo esc_html(date('j', $s)); ?></b><?php echo esc_html(date('M Y', $s)); ?></span>
			<span class="fu-body">
				<span class="fu-type"><?php echo esc_html($t[2] . ' ' . $t[0]); ?></span>
				<strong><?php echo esc_html($e['title']); ?></strong>
				<small><?php echo esc_html($e['s'] === $e['e'] ? date('l, F j', $s) : fajr_pcal_range($e['s'], $e['e'])); ?></small>
			</span>
		</<?php echo $tag; ?>>
	<?php endforeach; ?>
	</div>
	<div class="fu-more"><a href="<?php echo esc_url(fajr_pcal_url($a['calendar'])); ?>">View full calendar →</a></div>
</div>
<style>
.fajr-up{max-width:1180px;margin:0 auto}
.fu-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px}
.fu-card{display:flex;gap:14px;align-items:stretch;background:#fff;border-radius:16px;padding:14px;box-shadow:0 6px 22px rgba(22,33,62,.08);border-top:4px solid var(--c);text-decoration:none;color:#1d2433;transition:transform .15s,box-shadow .15s}
a.fu-card:hover{transform:translateY(-3px);box-shadow:0 10px 28px rgba(22,33,62,.14);color:#1d2433}
.fu-date{flex:0 0 64px;border-radius:12px;background:var(--c);color:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center;font-size:12px;line-height:1.2;text-align:center}
.fu-date b{font-size:26px;line-height:1}
.fu-body{display:flex;flex-direction:column;gap:3px;min-width:0}
.fu-type{font-size:12px;font-weight:700;color:var(--c);text-transform:uppercase;letter-spacing:.3px}
.fu-body strong{font-size:16px;line-height:1.3}
.fu-body small{font-size:13px;color:#5d6578}
.fu-more{text-align:center;margin-top:18px}
.fu-more a{display:inline-block;background:#16213e;color:#fff;border-radius:999px;padding:10px 22px;font-weight:600;text-decoration:none}
.fu-more a:hover{background:#c8162d;color:#fff}
</style>
    <?php
    return ob_get_clean();
}

/** Front end: registered only when the old snippet is off (it registers the same shortcodes). */
function fajr_pcal_register() {
    if (fajr_pcal_snippet_active()) {
        return;
    }
    add_shortcode('fajr_calendar', 'fajr_pcal_shortcode');
    add_shortcode('fajr_upcoming', 'fajr_pcal_upcoming_shortcode');
    add_filter('fajr_course_dates', 'fajr_pcal_course_dates', 10, 2);
}
add_action('init', 'fajr_pcal_register', 20);

/* ------------------------------------------------------------------ admin: Fajr Portal → Calendar */

/** A valid YYYY-MM-DD date, or ''. */
function fajr_pcal_date($value) {
    $value = trim((string) $value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return '';
    }
    return $value;
}

/** A details path ("/page/") or a full https URL; anything else → ''. */
function fajr_pcal_clean_path($value) {
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $value)) {
        return esc_url_raw($value);
    }
    $value = '/' . ltrim($value, '/');
    return preg_match('#^/[A-Za-z0-9\-._~/%?=&\#]*$#', $value) ? $value : '';
}

/** A list of dates typed as "2027-03-18, 2027-03-25" (or one per line). */
function fajr_pcal_date_list($value) {
    $out = array();
    foreach (preg_split('/[\s,;]+/', (string) $value) as $part) {
        $date = fajr_pcal_date($part);
        if ($date) {
            $out[] = $date;
        }
    }
    $out = array_values(array_unique($out));
    sort($out);
    return $out;
}

/**
 * The posted form → calendar data. Rows with no title / no valid start are dropped; an end before the start is
 * rejected (the row is kept out and reported).
 */
function fajr_pcal_from_post($post) {
    $errors = array();
    $rows = function ($key) use ($post) {
        return isset($post[$key]) && is_array($post[$key]) ? array_values($post[$key]) : array();
    };
    $text = function ($row, $key) {
        return isset($row[$key]) ? sanitize_text_field(wp_unslash($row[$key])) : '';
    };
    $span = function ($start, $end, $label) use (&$errors) {
        if (!$start) {
            $errors[] = $label . ': the start date is missing or not valid.';
            return null;
        }
        $end = $end ?: $start;
        if ($end < $start) {
            $errors[] = $label . ': the end date is before the start date.';
            return null;
        }
        return array($start, $end);
    };
    $data = array('cycles' => array(), 'breaks' => array(), 'programs' => array(), 'events' => array());

    foreach ($rows('events') as $row) {
        $title = $text($row, 'title');
        if ($title === '') {
            continue;
        }
        $dates = $span(fajr_pcal_date($text($row, 's')), fajr_pcal_date($text($row, 'e')), 'Event "' . $title . '"');
        if ($dates) {
            $data['events'][] = array($title, $dates[0], $dates[1], fajr_pcal_clean_path($text($row, 'url')),
                isset($row['note']) ? sanitize_textarea_field(wp_unslash($row['note'])) : '');
        }
    }
    foreach ($rows('cycles') as $row) {
        $number = (int) $text($row, 'n');
        if ($number <= 0) {
            continue;
        }
        $dates = $span(fajr_pcal_date($text($row, 's')), fajr_pcal_date($text($row, 'e')), 'Cycle ' . $number);
        if (!$dates) {
            continue;
        }
        $activity = '';
        if (!empty($row['none'])) {
            $activity = 'none';
        } elseif ($day = fajr_pcal_date($text($row, 'a'))) {
            $activity = $day;
        }
        $data['cycles'][] = array($number, $dates[0], $dates[1], $activity,
            fajr_pcal_date_list(isset($row['w']) ? wp_unslash($row['w']) : ''));
    }
    foreach ($rows('breaks') as $row) {
        $title = $text($row, 'title');
        if ($title === '') {
            continue;
        }
        $dates = $span(fajr_pcal_date($text($row, 's')), fajr_pcal_date($text($row, 'e')), 'Holiday "' . $title . '"');
        if ($dates) {
            $data['breaks'][] = array($title, $dates[0], $dates[1]);
        }
    }
    foreach ($rows('programs') as $row) {
        $title = $text($row, 'title');
        $slug = sanitize_title($text($row, 'slug'));
        if ($title === '' && $slug === '') {
            continue;
        }
        if ($title === '' || $slug === '') {
            $errors[] = 'Intensive course "' . ($title ?: $slug) . '": both the title and the code (slug) are needed.';
            continue;
        }
        $periods = array();
        $ok = true;
        $lines = preg_split('/\r\n|\r|\n/', isset($row['p']) ? (string) wp_unslash($row['p']) : '');
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = preg_split('/\s*(?:→|->|–|—|\bto\b|\s)\s*/u', trim($line), -1, PREG_SPLIT_NO_EMPTY);
            $dates = $span(fajr_pcal_date(isset($parts[0]) ? $parts[0] : ''), fajr_pcal_date(isset($parts[1]) ? $parts[1] : ''),
                'Intensive course "' . $title . '", level ' . (count($periods) + 1));
            if (!$dates) {
                $ok = false;
                break;
            }
            $periods[] = $dates;
        }
        if (!$ok) {
            continue;
        }
        if (!$periods) {
            $errors[] = 'Intensive course "' . $title . '": add at least one level with its dates.';
            continue;
        }
        usort($periods, function ($a, $b) { return strcmp($a[0], $b[0]); });
        $data['programs'][] = array($slug, $title, $text($row, 'levels'), $periods, fajr_pcal_clean_path($text($row, 'url')));
    }
    $links = isset($post['links']) && is_array($post['links']) ? $post['links'] : array();
    $data['links'] = array(
        'cycle'    => fajr_pcal_clean_path(isset($links['cycle']) ? wp_unslash($links['cycle']) : ''),
        'activity' => fajr_pcal_clean_path(isset($links['activity']) ? wp_unslash($links['activity']) : ''),
    );

    $by_start = function ($i) {
        return function ($a, $b) use ($i) { return strcmp($a[$i], $b[$i]); };
    };
    usort($data['events'], $by_start(1));
    usort($data['cycles'], $by_start(1));
    usort($data['breaks'], $by_start(1));
    return array($data, $errors);
}

function fajr_pcal_save() {
    if (!current_user_can('edit_users') || !check_admin_referer('fajr_pcal_save')) {
        wp_die('Not allowed.');
    }
    $back = admin_url('admin.php?page=fajr-portal&tab=calendar');
    if (!empty($_POST['import']) && fajr_pcal_snippet_active()) {
        $data = fajr_calendar_data();
        $data = array_merge(array('cycles' => array(), 'breaks' => array(), 'programs' => array(), 'events' => array(),
            'links' => array('cycle' => '', 'activity' => '')), is_array($data) ? $data : array());
        update_option(FAJR_PCAL_OPTION, $data, true);
        wp_safe_redirect($back . '&done=' . rawurlencode('The dates were copied from the snippet. You can now turn the snippet off.'));
        exit;
    }
    list($data, $errors) = fajr_pcal_from_post($_POST);
    update_option(FAJR_PCAL_OPTION, $data, true);
    $message = 'Calendar saved.';
    if ($errors) {
        $message .= ' These rows were not saved: ' . implode(' ', $errors);
    }
    wp_safe_redirect($back . '&done=' . rawurlencode($message));
    exit;
}
add_action('admin_post_fajr_pcal_save', 'fajr_pcal_save');

/** The Calendar tab of the Fajr Portal admin page. */
function fajr_pcal_admin_tab() {
    $d = fajr_pcal_data();
    $today = current_time('Y-m-d');
    $input = function ($name, $value, $type = 'text', $extra = '') {
        return '<input type="' . $type . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" ' . $extra . '>';
    };
    if (fajr_pcal_snippet_active()) {
        echo '<div class="notice notice-warning inline"><p><strong>The old "Academic calendar" snippet is still active</strong>, '
            . 'so the website still shows the dates written in the snippet, not the ones below. '
            . '1) Press "Copy the dates from the snippet". 2) Turn the snippet off in WPCode / Code Snippets. '
            . 'The calendar then comes from here, with the same shortcodes.</p>'
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="fajr_pcal_save"><input type="hidden" name="import" value="1">';
        wp_nonce_field('fajr_pcal_save');
        echo '<p><button class="button button-primary">Copy the dates from the snippet</button></p></form></div>';
    }
    $past = function ($end) use ($today) { return $end && $end < $today ? ' class="fajr-pcal-past"' : ''; };

    echo '<p>Edit the dates, then press <strong>Save calendar</strong> at the bottom. Shortcodes: <code>[fajr_calendar]</code> '
        . '(calendar page), <code>[fajr_upcoming]</code> (upcoming dates), <code>[fajr_course_dates program="code"]</code> (course posts). '
        . 'Details pages are paths like <code>/trip-to-alexandria/</code>. Past rows are greyed.</p>';
    echo '<p class="fajr-pcal-jump"><a href="#fajr-pcal-events">Events &amp; trips</a> · <a href="#fajr-pcal-cycles">Level cycles</a> · '
        . '<a href="#fajr-pcal-breaks">Holidays</a> · <a href="#fajr-pcal-programs">Intensive courses</a> · <a href="#fajr-pcal-links">Pages</a></p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="fajr-pcal-form">'
        . '<input type="hidden" name="action" value="fajr_pcal_save">';
    wp_nonce_field('fajr_pcal_save');

    // Events & trips
    $row = function ($i, $ev) use ($input) {
        return '<tr><td>' . $input("events[$i][title]", $ev[0], 'text', 'class="regular-text" placeholder="Trip to Alexandria"') . '</td>'
            . '<td>' . $input("events[$i][s]", $ev[1], 'date') . '</td><td>' . $input("events[$i][e]", $ev[2], 'date') . '</td>'
            . '<td>' . $input("events[$i][url]", $ev[3], 'text', 'placeholder="/trip-to-alexandria/"') . '</td>'
            . '<td><textarea name="events[' . $i . '][note]" rows="1" placeholder="Day trip for summer students.">' . esc_textarea($ev[4]) . '</textarea></td>'
            . '<td><button type="button" class="button-link fajr-pcal-del" aria-label="Delete">✕</button></td></tr>';
    };
    echo '<h2 id="fajr-pcal-events">Events &amp; trips (' . count($d['events']) . ')</h2>'
        . '<table class="widefat striped fajr-pcal" data-key="events"><thead><tr><th>Title</th><th>Start</th><th>End (same day: leave empty)</th>'
        . '<th>Details page</th><th>Short note</th><th></th></tr></thead><tbody>';
    foreach ($d['events'] as $i => $ev) {
        echo str_replace('<tr>', '<tr' . $past($ev[2]) . '>', $row($i, array_pad($ev, 5, '')));
    }
    echo '</tbody></table><script type="text/template" class="fajr-pcal-tpl" data-for="events">'
        . $row('__i__', array('', '', '', '', '')) . '</script>'
        . '<p><button type="button" class="button fajr-pcal-add" data-for="events">+ Add event</button></p>';

    // Level cycles
    $row = function ($i, $c) use ($input) {
        return '<tr><td>' . $input("cycles[$i][n]", $c[0], 'number', 'min="1" style="width:80px"') . '</td>'
            . '<td>' . $input("cycles[$i][s]", $c[1], 'date') . '</td><td>' . $input("cycles[$i][e]", $c[2], 'date') . '</td>'
            . '<td>' . $input("cycles[$i][a]", $c[3] === 'none' ? '' : $c[3], 'date')
            . ' <label><input type="checkbox" name="cycles[' . $i . '][none]" value="1"' . ($c[3] === 'none' ? ' checked' : '') . '> none</label></td>'
            . '<td>' . $input("cycles[$i][w]", implode(', ', $c[4]), 'text', 'placeholder="e.g. 2027-03-18, 2027-03-25"') . '</td>'
            . '<td><button type="button" class="button-link fajr-pcal-del" aria-label="Delete">✕</button></td></tr>';
    };
    echo '<h2 id="fajr-pcal-cycles">Level cycles (' . count($d['cycles']) . ')</h2>'
        . '<table class="widefat striped fajr-pcal" data-key="cycles"><thead><tr><th>Cycle no.</th><th>Start</th><th>End</th>'
        . '<th>Activity day (empty = not set yet)</th><th>Thursday class days</th><th></th></tr></thead><tbody>';
    foreach ($d['cycles'] as $i => $c) {
        echo str_replace('<tr>', '<tr' . $past($c[2]) . '>', $row($i, $c));
    }
    $next = $d['cycles'] ? (int) end($d['cycles'])[0] + 1 : '';
    echo '</tbody></table><script type="text/template" class="fajr-pcal-tpl" data-for="cycles">'
        . $row('__i__', array($next, '', '', '', array())) . '</script>'
        . '<p><button type="button" class="button fajr-pcal-add" data-for="cycles">+ Add cycle</button></p>';

    // Holidays
    $row = function ($i, $b) use ($input) {
        return '<tr><td>' . $input("breaks[$i][title]", $b[0], 'text', 'class="regular-text" placeholder="Eid Al-Adha break"') . '</td>'
            . '<td>' . $input("breaks[$i][s]", $b[1], 'date') . '</td><td>' . $input("breaks[$i][e]", $b[2], 'date') . '</td>'
            . '<td><button type="button" class="button-link fajr-pcal-del" aria-label="Delete">✕</button></td></tr>';
    };
    echo '<h2 id="fajr-pcal-breaks">Holidays (' . count($d['breaks']) . ')</h2>'
        . '<table class="widefat striped fajr-pcal" data-key="breaks"><thead><tr><th>Title</th><th>Start</th><th>End</th><th></th></tr></thead><tbody>';
    foreach ($d['breaks'] as $i => $b) {
        echo str_replace('<tr>', '<tr' . $past($b[2]) . '>', $row($i, $b));
    }
    echo '</tbody></table><script type="text/template" class="fajr-pcal-tpl" data-for="breaks">'
        . $row('__i__', array('', '', '')) . '</script>'
        . '<p><button type="button" class="button fajr-pcal-add" data-for="breaks">+ Add holiday</button></p>';

    // Intensive courses
    $row = function ($i, $p) use ($input) {
        $lines = array();
        foreach ($p[3] as $pr) {
            $lines[] = $pr[0] . ' ' . $pr[1];
        }
        return '<tr><td>' . $input("programs[$i][slug]", $p[0], 'text', 'placeholder="sibawih-1" style="width:130px"') . '</td>'
            . '<td>' . $input("programs[$i][title]", $p[1], 'text', 'class="regular-text" placeholder="Sibawih I (Summer Intensive)"') . '</td>'
            . '<td>' . $input("programs[$i][levels]", $p[2], 'text', 'placeholder="2 levels" style="width:90px"') . '</td>'
            . '<td><textarea name="programs[' . $i . '][p]" rows="' . max(2, count($lines)) . '" cols="24" placeholder="2027-07-17 2027-07-28">'
            . esc_textarea(implode("\n", $lines)) . '</textarea></td>'
            . '<td>' . $input("programs[$i][url]", $p[4], 'text', 'placeholder="/sibawih-1-intensive-summer/"') . '</td>'
            . '<td><button type="button" class="button-link fajr-pcal-del" aria-label="Delete">✕</button></td></tr>';
    };
    echo '<h2 id="fajr-pcal-programs">Intensive courses (' . count($d['programs']) . ')</h2>'
        . '<p class="description">The code must match <code>[fajr_course_dates program="code"]</code> on the course post. '
        . 'Levels: one line per level, start and end date (e.g. <code>2027-07-17 2027-07-28</code>).</p>'
        . '<table class="widefat striped fajr-pcal" data-key="programs"><thead><tr><th>Code</th><th>Title</th><th>Levels</th>'
        . '<th>Level dates</th><th>Details page</th><th></th></tr></thead><tbody>';
    foreach ($d['programs'] as $i => $p) {
        $end = $p[3] ? end($p[3])[1] : '';
        echo str_replace('<tr>', '<tr' . $past($end) . '>', $row($i, $p));
    }
    echo '</tbody></table><script type="text/template" class="fajr-pcal-tpl" data-for="programs">'
        . $row('__i__', array('', '', '', array(), '')) . '</script>'
        . '<p><button type="button" class="button fajr-pcal-add" data-for="programs">+ Add intensive course</button></p>';

    // Pages
    echo '<h2 id="fajr-pcal-links">Details pages</h2><table class="form-table"><tr><th>Level cycles</th><td>'
        . $input('links[cycle]', $d['links']['cycle'], 'text', 'class="regular-text"') . '</td></tr>'
        . '<tr><th>Activity days</th><td>' . $input('links[activity]', $d['links']['activity'], 'text', 'class="regular-text"')
        . '<p class="description">Empty = activity days are not clickable.</p></td></tr></table>';

    echo '<p class="submit fajr-pcal-submit"><button class="button button-primary button-large">Save calendar</button></p></form>';
    ?>
<style>
.fajr-pcal input[type=text],.fajr-pcal textarea{width:100%}
.fajr-pcal td{vertical-align:top}
.fajr-pcal tr.fajr-pcal-past td{opacity:.55}
.fajr-pcal-del{color:#b32d2e;font-size:16px;cursor:pointer}
.fajr-pcal-submit{position:sticky;bottom:0;background:#f0f0f1;padding:12px 0;margin:0}
.fajr-pcal-jump a{text-decoration:none}
</style>
<script>
(function(){
var form=document.getElementById('fajr-pcal-form');if(!form)return;var n=1000;
form.addEventListener('click',function(e){
 var del=e.target.closest('.fajr-pcal-del');
 if(del){e.preventDefault();var tr=del.closest('tr');if(confirm('Delete this row? (it is removed when you save)'))tr.parentNode.removeChild(tr);return;}
 var add=e.target.closest('.fajr-pcal-add');
 if(add){e.preventDefault();var key=add.dataset.for,tpl=form.querySelector('.fajr-pcal-tpl[data-for="'+key+'"]');
  var body=form.querySelector('table[data-key="'+key+'"] tbody');body.insertAdjacentHTML('beforeend',tpl.innerHTML.replace(/__i__/g,String(n++)));
  var first=body.lastElementChild.querySelector('input,textarea');if(first)first.focus();}
});
var dirty=false;form.addEventListener('input',function(){dirty=true});form.addEventListener('submit',function(){dirty=false});
window.addEventListener('beforeunload',function(e){if(dirty){e.preventDefault();e.returnValue='';}});
})();
</script>
    <?php
}
