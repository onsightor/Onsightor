<?php
/**
 * Onsightor benchmark kit: times each part of the Overview page for one website and period, twice.
 *   php bench/profile.php WEBSITE_NUMBER [7d|30d|12m]       (WEBSITE_NUMBER: the id shown by the generator, e.g. 2)
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit("Run this from the command line.\n");
require dirname(__DIR__) . '/app/bootstrap.php';
$id = (int)($argv[1] ?? 0);
$site = Sites::byId($id) ?? exit("Usage: php bench/profile.php WEBSITE_NUMBER [7d|30d|12m]\n");
$rg = (string)($argv[2] ?? '12m');
$range = Range::fromRequest($rg, null, null, $site['timezone']);
[$pf, $pt] = $range->previous();
$s = Db::get()->query('SELECT agg_from, agg_to, agg_tz FROM websites WHERE id = ' . $id)->fetch();
printf("%s, %s: %s to %s (summaries %s to %s, %s)\n", $site['name'], $rg, gmdate('Y-m-d H:i', $range->from), gmdate('Y-m-d H:i', $range->to - 1),
    $s['agg_from'] ?? '-', $s['agg_to'] ?? '-', $s['agg_tz'] ?? '-');
$parts = [
    'kpis' => fn($st) => $st->kpis($range->from, $range->to),
    'kpis previous' => fn($st) => $st->kpis($pf, $pt),
    'live' => fn($st) => $st->liveVisitors(),
    'chart' => fn($st) => $st->timeseries($range->buckets()),
];
foreach (['countries', 'pages', 'sources', 'channels', 'ai', 'devices', 'browsers', 'os', 'entry', 'referrers', 'events', 'sitesearch', 'campaigns'] as $r) {
    $parts[$r] = fn($st) => $st->report($r, $range->from, $range->to, $r === 'countries' ? 250 : 10);
}
foreach ([1, 2] as $round) {
    $st = new Stats($id, null, []);
    $total = 0.0;
    echo "\nRound $round\n";
    foreach ($parts as $name => $fn) {
        $a = microtime(true);
        $fn($st);
        $ms = (microtime(true) - $a) * 1000;
        $total += $ms;
        printf("  %-16s %8.1f ms\n", $name, $ms);
    }
    printf("  %-16s %8.1f ms\n", 'TOTAL', $total);
}
