<?php
/**
 * Onsightor benchmark kit: sums up storage/logs/bench.log (written when 'benchmark' => true).
 *   php bench/summary.php            all requests in the log
 *   php bench/summary.php --clear    then empty the log, ready for the next test
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit("Run this from the command line.\n");
require dirname(__DIR__) . '/app/bootstrap.php';
$file = storage_dir('logs/bench.log');
if (!is_file($file) || !filesize($file)) exit("No benchmark log yet. Set 'benchmark' => true in config/config.php and run a test.\n");

$rows = [];
$fh = fopen($file, 'rb');
while (($l = fgets($fh)) !== false) {
    $p = explode("\t", rtrim($l, "\n"));
    if (count($p) < 6) continue;
    $page = $p[1] === 'c.php' ? 'c.php (tracking)' : $p[1];
    $rows[$page]['ms'][] = (float)$p[4];
    $rows[$page]['mb'][] = (float)$p[5];
    $rows[$page]['st'][$p[3]] = ($rows[$page]['st'][$p[3]] ?? 0) + 1;
    $rows[$page]['t'][] = $p[0];
    $rows[$page]['db'][] = (float)($p[6] ?? 0);
    $rows[$page]['q'][] = (int)($p[7] ?? 0);
    if ((float)($p[8] ?? 0) > ($rows[$page]['slow_ms'] ?? 0)) { $rows[$page]['slow_ms'] = (float)$p[8]; $rows[$page]['slow'] = (string)($p[9] ?? ''); }
}
fclose($fh);

$pct = function (array $a, float $q): float { sort($a); return $a[(int)min(count($a) - 1, floor($q * (count($a) - 1)))]; };
printf("%-44s %8s %9s %9s %9s %9s %9s %9s %7s  %s\n", 'Page', 'Requests', 'p50 ms', 'p95 ms', 'max ms', 'avg MB', 'max MB', 'db p50', 'queries', 'Results');
foreach ($rows as $page => $r) {
    $n = count($r['ms']);
    $st = $r['st']; unset($st['-']);
    $res = implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($st), $st));
    printf("%-44s %8d %9.1f %9.1f %9.1f %9.2f %9.2f %9.1f %7d  %s\n", mb_substr($page, 0, 44), $n, $pct($r['ms'], .5), $pct($r['ms'], .95), max($r['ms']),
        array_sum($r['mb']) / $n, max($r['mb']), $pct($r['db'], .5), max($r['q']), $res);
    if (!empty($r['slow_ms']) && $r['slow_ms'] >= 50) printf("%-44s slowest query %.0f ms: %s\n", '', $r['slow_ms'], $r['slow']);
    if ($page === 'c.php (tracking)' && $n > 1) {
        $secs = max(1, strtotime(end($r['t'])) - strtotime($r['t'][0]));
        printf("%-44s %8.1f requests per second on average over %d s\n", '', $n / $secs, $secs);
    }
}
if (in_array('--clear', $argv, true)) { file_put_contents($file, ''); echo "\nLog cleared.\n"; }
