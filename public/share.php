<?php
// A shared link: a read-only dashboard for one website, without an account (see app/ShareLinks.php).
// share.php?t=TOKEN shows the link's first report; p=overview | p=report&r=… pick another one it shares.
declare(strict_types=1);
require __DIR__ . '/_boot.php';

if (!is_installed()) { http_response_code(404); exit; }
// The public demo opens its example link (made-up data) read-only: no password form, nothing posted.
if (is_demo() && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { http_response_code(404); exit; }
Security::sendPageHeaders();
header('Referrer-Policy: no-referrer');   // the token is in the address: never send it to other sites
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');
date_default_timezone_set((string)config('timezone', 'UTC'));

$token = (string)($_GET['t'] ?? '');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$stop = function (int $code, string $title, string $msg): never {
    http_response_code($code);
    View::render('share_gate', ['bare' => true, 'title' => $title, 'heading' => $title, 'msg' => $msg]);
    exit;
};

$link = ShareLinks::byToken($token);
$site = $link ? Sites::byId((int)$link['site_id']) : null;
if (!$link || !$site) $stop(404, 'Link not found', 'This link doesn\'t work. It may have been revoked or replaced by a new one. Ask the person who sent it for the current link.');
if ($link['expires_at'] !== null && (int)$link['expires_at'] <= time()) $stop(410, 'Link ended', 'This shared report has ended. Ask the person who sent it if you need it again.');
if (ShareLinks::isPaused($link)) $stop(403, 'Link paused', 'This link is paused. Ask the person who sent it.');

// ---------------------------------------------------------------- password
if (!ShareLinks::unlocked($link)) {
    $error = null;
    if ($isPost) {
        $error = ShareLinks::tryPassword($link, (string)($_POST['password'] ?? ''));
        if ($error === null) {
            setcookie(ShareLinks::cookieName($link), ShareLinks::cookieValue($link), ['expires' => time() + 30 * 86400, 'path' => '/',
                'secure' => Security::isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
            header('Location: share.php?t=' . rawurlencode($token), true, 303);
            exit;
        }
    }
    View::render('share_gate', ['bare' => true, 'title' => 'Password', 'heading' => $site['name'], 'password' => true, 'error' => $error, 'token' => $token]);
    exit;
}
if ($isPost) { header('Location: share.php?t=' . rawurlencode($token), true, 303); exit; }

$p = (string)($_GET['p'] ?? '');
// Icons used by the reports: this website's own icon and the generic source / browser icons.
if ($p === 'favicon') {
    if ((int)($_GET['id'] ?? 0) !== (int)$site['id']) { http_response_code(404); exit; }
    Favicons::serve($site);
}
if ($p === 'ricon') {
    $d = strtolower(trim((string)($_GET['d'] ?? '')));
    if (!preg_match('~^([a-z0-9-]{1,63}\.)+[a-z][a-z0-9-]{1,62}$~', $d) || strlen($d) > 253) { http_response_code(404); exit; }
    Favicons::serveRef($d);
}
if ($p === 'uaicon') {
    $k = Favicons::productKey((string)($_GET['k'] ?? ''));
    if (!$k) { http_response_code(404); exit; }
    Favicons::serveRef($k, true, (string)$_GET['k']);
}

// ---------------------------------------------------------------- which report
$allowed = ShareLinks::reports($link);
View::$base = 'share.php';
View::$keep = ['t' => $token];
View::$shared = true;
View::$shareReports = $allowed;
View::$currency = Money::siteCurrency($site);
$nav = [];
foreach ($allowed as $k) {
    [$label, $page, $r] = ShareLinks::REPORTS[$k];
    $nav[$k] = [$label, View::url(['p' => $page, 'r' => $r])];
}
if ($p === '') { header('Location: ' . $nav[$allowed[0]][1], true, 302); exit; }
$key = $p === 'overview' ? 'overview' : ($p === 'report' ? (string)($_GET['r'] ?? '') : '');
if (!in_array($key, $allowed, true)) {
    http_response_code(404);
    View::render('share_gate', ['shared' => true, 'site' => $site, 'title' => 'Not shared', 'heading' => 'Not part of this shared link',
        'msg' => 'This report isn\'t shared on this link.', 'back' => $nav[$allowed[0]][1], 'shareNav' => $nav, 'shareLabel' => (string)$link['label']]);
    exit;
}

ShareLinks::countView((int)$link['id']);
// Same page for 5 minutes: a busy public link doesn't query SQLite on every view.
$q = $_GET;
unset($q['t']);
ksort($q);
$cacheKey = sha1(json_encode($q) . '|' . $link['reports'] . '|' . $link['token_hash'] . '|' . date('Y-m-d'));
if (($html = ShareLinks::cacheGet((int)$link['id'], $cacheKey)) !== null) { echo $html; exit; }
ob_start();

$tz = new DateTimeZone($site['timezone']);
$range = Range::fromRequest((string)($_GET['range'] ?? '30d'), $_GET['from'] ?? null, $_GET['to'] ?? null, $site['timezone']);
$maxDays = max(1, (int)$link['max_range_days']);
if ($range->to - $range->from > ($maxDays + 2) * 86400) {   // longer than the link allows: its last $maxDays days
    $end = (new DateTimeImmutable('@' . ($range->to - 1)))->setTimezone($tz);
    $range = Range::fromRequest('custom', $end->modify('-' . ($maxDays - 1) . ' days')->format('Y-m-d'), $end->format('Y-m-d'), $site['timezone']);
}
$filters = Stats::cleanFilters($_GET['f'] ?? []);
$st = new Stats((int)$site['id'], null, $filters);
[$pf, $pt] = $range->previous();
$vars = [
    'site' => $site, 'sites' => [$site], 'range' => $range, 'filters' => $filters, 'st' => $st,
    'kpi' => $st->kpis($range->from, $range->to), 'prev' => $st->kpis($pf, $pt), 'live' => 0,
    'series' => $st->timeseries($range->buckets()), 'noteList' => [], 'chartNotes' => [],
    'shared' => true, 'shareNav' => $nav, 'shareOn' => $key, 'shareLabel' => (string)$link['label'],
];
View::$ctx = ['p' => $p] + $range->query() + ['f' => $filters];

if ($key === 'overview') {
    View::render('overview', $vars + ['title' => $site['name'], 'page' => 'overview', 'heading' => 'Overview']);
} else {
    $r = $key;
    $report = View::REPORTS[$r];
    $tab = (string)($_GET['tab'] ?? '');
    if (!isset($report[1][$tab])) $tab = array_key_first($report[1]);
    $search = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
    View::$ctx += ['r' => $r, 'tab' => $tab, 'q' => $search];
    foreach (['sort' => '~^[a-z_]{1,20}$~', 'dir' => '~^(asc|desc)$~', 'pg' => '~^\d{1,6}$~', 'n' => '~^\d{1,3}$~'] as $k => $re) {
        if (isset($_GET[$k]) && is_string($_GET[$k]) && preg_match($re, $_GET[$k])) View::$ctx[$k] = $_GET[$k];
    }
    if ($r === 'goals') {
        $goals = Goals::all((int)$site['id'], true);
        $goal = isset($_GET['goal']) ? Goals::get((int)$_GET['goal'], (int)$site['id']) : ($goals[0] ?? null);
        if ($goal) View::$ctx['goal'] = (int)$goal['id'];
        $summaries = [];
        foreach ($goals as $g) $summaries[$g['id']] = [$st->goalSummary($g, $range->from, $range->to), $st->goalSummary($g, $pf, $pt)];
        View::render('goals', $vars + ['title' => 'Goals · ' . $site['name'], 'page' => 'report:goals', 'heading' => 'Goals',
            'goals' => $goals, 'goal' => $goal, 'summaries' => $summaries, 'evNames' => [], 'pagePaths' => [], 'other' => [],
            'gseries' => $goal ? $st->goalSeries($goal, $range->buckets()) : [], 'r' => $r, 'tab' => $tab]);
    } else {
        View::render('report', $vars + ['title' => $report[0] . ' · ' . $site['name'], 'page' => 'report:' . $r,
            'heading' => $report[0], 'r' => $r, 'tab' => $tab, 'report' => $report, 'search' => $search]);
    }
}
$html = (string)ob_get_clean();
ShareLinks::cachePut((int)$link['id'], $cacheKey, $html);
echo $html;
