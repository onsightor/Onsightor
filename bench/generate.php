<?php
/**
 * Onsightor benchmark kit: fills a SPARE test install with realistic fake history, so dashboard speed can be measured
 * at 100 thousand, 1 million or 10 million pageviews. Never run it on an install with real data.
 *
 *   php bench/generate.php --i-am-sure --pageviews=1000000 [--days=365] [--skip-summaries]
 *
 * It adds a website named "Benchmark site" (bench.example.com) and prints its tracking ID for the k6 load test.
 * Run it again to add another, separate benchmark website.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit("Run this from the command line.\n");
$opt = getopt('', ['i-am-sure', 'pageviews:', 'days:', 'skip-summaries', 'seed:']);
if (!isset($opt['i-am-sure'])) exit("Test installs only. Usage: php bench/generate.php --i-am-sure --pageviews=1000000 [--days=365] [--skip-summaries]\n");
require dirname(__DIR__) . '/app/bootstrap.php';
if (!is_installed()) exit("Install Onsightor first (open install.php in a browser).\n");

$target = max(1000, (int)($opt['pageviews'] ?? 100000));
$days = max(7, min(1095, (int)($opt['days'] ?? 365)));
mt_srand((int)($opt['seed'] ?? 20261212));
@set_time_limit(0);
ini_set('memory_limit', '512M');
$db = Db::get();
$t0 = microtime(true);

// ---------------------------------------------------------------- the benchmark website
[$siteDbId] = Sites::create('Benchmark site', 'bench.example.com', 'UTC');
$site = Sites::byId($siteDbId);
$host = 'bench.example.com';

// ---------------------------------------------------------------- what visits look like
// pages: a few popular ones and a long tail (Zipf-like weights)
$pages = ['/' => 'Home', '/pricing' => 'Pricing', '/blog/' => 'Blog', '/about' => 'About', '/contact' => 'Contact', '/docs' => 'Docs'];
for ($i = 1; $i <= 600; $i++) $pages['/blog/post-' . $i] = 'Blog post ' . $i;
for ($i = 1; $i <= 150; $i++) $pages['/tools/tool-' . $i] = 'Tool ' . $i;
$pageKeys = array_keys($pages);
$pageW = [];
foreach ($pageKeys as $i => $p) $pageW[$p] = max(1, (int)round(100000 / (($i + 1) ** 1.05)));

// sources: [weight, channel, source, referrer_domain, utm_source, utm_medium, utm_campaign, ref_kind]
$sources = [
    [30, 'direct', null, null, null, null, null, 'none'],
    [34, 'search', 'Google', 'google.com', null, null, null, 'ext'],
    [4, 'search', 'Bing', 'bing.com', null, null, null, 'ext'],
    [2, 'search', 'DuckDuckGo', 'duckduckgo.com', null, null, null, 'ext'],
    [4, 'ai', 'ChatGPT', 'chatgpt.com', null, null, null, 'ext'],
    [2, 'ai', 'Perplexity', 'perplexity.ai', null, null, null, 'ext'],
    [5, 'social', 'Facebook', 'l.facebook.com', null, null, null, 'ext'],
    [2, 'social', 'X', 't.co', null, null, null, 'ext'],
    [3, 'social', 'Reddit', 'reddit.com', null, null, null, 'ext'],
    [3, 'referral', 'someblog.net', 'someblog.net', null, null, null, 'ext'],
    [1, 'referral', 'news.ycombinator.com', 'news.ycombinator.com', null, null, null, 'ext'],
    [3, 'email', 'newsletter', null, 'newsletter', 'email', 'monthly', 'none'],
    [3, 'paid', 'Facebook', 'l.facebook.com', 'facebook', 'cpc', 'spring-sale', 'ext'],
];
$srcW = array_column($sources, 0);
$countries = ['US' => 20, 'MA' => 12, 'FR' => 10, 'GB' => 7, 'DE' => 6, 'IN' => 6, 'CA' => 4, 'DZ' => 4, 'SA' => 4, 'EG' => 4, 'ES' => 3,
    'AE' => 3, 'BR' => 3, 'IT' => 3, 'NL' => 2, 'TN' => 2, 'BE' => 2, 'AU' => 2, 'TR' => 2, 'MX' => 2, 'JP' => 1, 'PL' => 1, 'SE' => 1, 'CH' => 1];
// [weight, device, browser, os, screen width]
$clients = [[30, 'desktop', 'Chrome', 'Windows', 1536], [6, 'desktop', 'Edge', 'Windows', 1920], [5, 'desktop', 'Firefox', 'Windows', 1366],
    [9, 'desktop', 'Safari', 'macOS', 1440], [4, 'desktop', 'Chrome', 'macOS', 1512], [22, 'mobile', 'Chrome', 'Android', 412],
    [20, 'mobile', 'Safari', 'iOS', 390], [2, 'tablet', 'Safari', 'iPadOS', 820], [2, 'mobile', 'Samsung Internet', 'Android', 384]];
$cliW = array_column($clients, 0);
$eventNames = ['signup', 'newsletter_subscribed', 'Outbound Link', 'File Download'];

/** Weighted pick from a list of weights; returns the key. Uses a precomputed cumulative table for speed. */
function table(array $weights): array { $c = []; $s = 0; foreach ($weights as $k => $w) { $s += $w; $c[] = [$s, $k]; } return [$c, $s]; }
function pick(array $t) { [$c, $s] = $t; $r = mt_rand(1, $s); $lo = 0; $hi = count($c) - 1; while ($lo < $hi) { $m = ($lo + $hi) >> 1; if ($c[$m][0] < $r) $lo = $m + 1; else $hi = $m; } return $c[$lo][1]; }
$pageT = table($pageW); $srcT = table($srcW); $ctyT = table($countries); $cliT = table($cliW);
$hourT = table([2, 1, 1, 1, 1, 2, 3, 5, 7, 8, 8, 8, 7, 7, 8, 8, 8, 7, 7, 7, 6, 5, 4, 3]);
$depthW = [1 => 45, 2 => 20, 3 => 13, 4 => 9, 5 => 7, 6 => 6];   // ≈ 2.3 pageviews per visit
$depthT = table($depthW);

// visits per day: growth over the period, weekday/weekend rhythm, some noise
$avgDepth = array_sum(array_map(fn($k, $w) => $k * $w, array_keys($depthW), $depthW)) / array_sum($depthW);
$now = time();
$today = gmmktime(0, 0, 0, (int)gmdate('n', $now), (int)gmdate('j', $now), (int)gmdate('Y', $now));
$dayW = [];
for ($d = $days; $d >= 0; $d--) {
    $dow = (int)gmdate('N', $today - $d * 86400);
    $w = (1 + ($days - $d) / $days) * ($dow >= 6 ? 0.7 : 1.0) * (0.85 + mt_rand(0, 30) / 100);
    if ($d === 0) $w *= max(0.05, ($now - $today) / 86400);
    $dayW[$d] = $w;
}
$sumW = array_sum($dayW);
$visitsTotal = (int)round($target / $avgDepth);

// ---------------------------------------------------------------- fast inserts: indexes off, rebuilt at the end
$idx = $db->query("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name IN ('events','sessions') AND sql IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
foreach ($idx as $i) $db->exec('DROP INDEX IF EXISTS "' . $i['name'] . '"');
$db->exec('PRAGMA synchronous = OFF');

$insEv = $db->prepare('INSERT INTO events(website_id, event_id, visitor_id, session_id, name, ts, hostname, path, title, referrer_domain, channel, source,
    utm_source, utm_medium, utm_campaign, country, device, browser, os, screen_w, scroll, engaged, props) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$insSe = $db->prepare('INSERT INTO sessions(website_id, session_id, visitor_id, started_at, last_activity, entry_path, exit_path, pageviews, events, duration,
    channel, source, referrer_domain, utm_campaign, country, device, browser, os, screen_w, ref_kind) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');

$pv = 0; $evc = 0; $vis = 0; $batch = 0;
$db->exec('BEGIN');
foreach ($dayW as $d => $w) {
    $n = (int)round($visitsTotal * $w / $sumW);
    $dayStart = $today - $d * 86400;
    $limit = $d === 0 ? max(60, $now - $dayStart - 60) : 86399;
    for ($v = 0; $v < $n; $v++) {
        $t = $dayStart + (int)pick($hourT) * 3600 + mt_rand(0, 3599);
        if ($t - $dayStart > $limit) $t = $dayStart + mt_rand(0, $limit);
        $src = $sources[pick($srcT)];
        $cl = $clients[pick($cliT)];
        $cc = pick($ctyT);
        $visitor = bin2hex(random_bytes(12));
        $sid = bin2hex(random_bytes(10));
        $depth = (int)pick($depthT);
        $start = $t; $entry = null; $exit = null; $dur = 0; $nev = 0;
        for ($i = 0; $i < $depth; $i++) {
            $path = pick($pageT);
            $entry ??= $path; $exit = $path;
            $eng = mt_rand(3, 240);
            $first = $i === 0;
            $insEv->execute([$siteDbId, bin2hex(random_bytes(10)), $visitor, $sid, 'pageview', $t, $host, $path, $pages[$path],
                $first ? $src[3] : null, $src[1], $src[2], $first ? $src[4] : null, $first ? $src[5] : null, $first ? $src[6] : null,
                $cc, $cl[1], $cl[2], $cl[3], $cl[4], [25, 50, 75, 100][mt_rand(0, 3)], $eng, null]);
            $pv++; $batch++;
            if (mt_rand(1, 100) <= 6) {
                $insEv->execute([$siteDbId, bin2hex(random_bytes(10)), $visitor, $sid, $eventNames[mt_rand(0, 3)], $t + 5, $host, $path, $pages[$path],
                    null, $src[1], $src[2], null, null, null, $cc, $cl[1], $cl[2], $cl[3], null, 0, 0, '{"url":"https://example.org/"}']);
                $evc++; $nev++; $batch++;
            }
            $dur += $eng;
            $t += $eng + mt_rand(2, 30);
        }
        $insSe->execute([$siteDbId, $sid, $visitor, $start, $t, $entry, $exit, $depth, $nev, $dur, $src[1], $src[2], $src[3], $src[6],
            $cc, $cl[1], $cl[2], $cl[3], $cl[4], $src[7]]);
        $vis++; $batch++;
        if ($batch >= 200000) {
            $db->exec('COMMIT'); $db->exec('BEGIN'); $batch = 0;
            printf("\r%s pageviews (%d%%)   ", number_format($pv), min(100, (int)($pv * 100 / $target)));
        }
    }
}
$db->exec('COMMIT');
$db->prepare('UPDATE websites SET last_event_at = ? WHERE id = ?')->execute([$now, $siteDbId]);
printf("\rInserted %s pageviews, %s events, %s visits in %.0f s\n", number_format($pv), number_format($evc), number_format($vis), microtime(true) - $t0);

echo "Rebuilding indexes…\n";
$t1 = microtime(true);
foreach ($idx as $i) $db->exec($i['sql']);
$db->exec('ANALYZE');
$db->exec('PRAGMA synchronous = NORMAL');
printf("Indexes rebuilt in %.0f s\n", microtime(true) - $t1);

if (!isset($opt['skip-summaries'])) {
    echo "Building daily summaries (what the hourly cron job does)…\n";
    $t2 = microtime(true);
    $days = (new Aggregator())->catchUp($siteDbId, 3600.0);
    printf("%d days summarised in %.0f s\n", $days, microtime(true) - $t2);
}
$db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
$size = @filesize((string)config('db_path'));
printf("\nDone in %.0f s. Database: %s MB.\nBenchmark website: \"Benchmark site\" (bench.example.com), tracking ID: %s\n",
    microtime(true) - $t0, $size ? number_format($size / 1048576, 1) : '?', $site['site_id']);
