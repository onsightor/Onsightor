<?php
/**
 * Visitors report, the tabs with their own page: New & returning, Times and Cohorts (Premium).
 * Devices, browsers, systems and screens are ordinary breakdowns (report.php).
 * @var string $tab @var array $report @var Range $range @var array $site
 */
$f = $range->from; $t = $range->to;
require __DIR__ . '/_toolbar.php';
$pc = fn(int|float $a, int|float $b): float => $b > 0 ? $a / $b * 100 : 0.0;
$pcTxt = fn(float $v): string => $v > 0 && $v < 1 ? '<1%' : number_format($v) . '%';
$recogOff = Db::setting('visitor_recognition', '1') === '0';
$list = function (string $title, string $col, array $rows, int|float $of): string {
    $max = $rows ? max($rows) : 0;
    $o = '<section class="card list"><header><h3>' . h($title) . '</h3><div class="cols"><span>' . h($col) . '</span></div></header>';
    if (!$of) return $o . '<p class="empty">No data for this period.</p></section>';
    $o .= '<ol>';
    foreach ($rows as $label => $n) {
        $share = $n / $of * 100;
        $o .= '<li><div class="row"><div class="bar" style="width:' . ($max ? round($n / $max * 100, 1) : 0) . '%"></div><span class="lbl">' . h($label)
            . '</span><span class="val">' . View::num($n) . ' <span class="sub">' . ($share > 0 && $share < 1 ? '&lt;1' : number_format($share)) . '%</span></span></div></li>';
    }
    return $o . '</ol></section>';
};
?>
<section class="card report">
  <?php require __DIR__ . '/_tabs.php'; ?>
  <?php if ($recogOff && $tab !== 'times'): ?>
  <p class="flash warn vx-note">“Recognise returning visitors” is off<?= !View::$shared && Users::isManager(Auth::currentUser()) ? ' in <a href="' . h(View::url(['p' => 'settings'])) . '">Settings</a>' : '' ?>, so a visitor is only recognised for one day: most visits count as new.</p>
  <?php endif; ?>

<?php if ($tab === 'returning'): /** @var array $nr @var array $nrPrev */
  $tot = $nr['visitors']; $newPc = $pc($nr['new'], $tot); ?>
  <?php if (!$tot): ?>
  <p class="empty pad">No data for this period.</p>
  <?php else: ?>
  <div class="vx-pad">
    <div class="nr-split">
      <?php foreach (['new' => 'New visitors', 'returning' => 'Returning visitors'] as $k => $label):
        $was = (int)$nrPrev[$k]; $d = $was > 0 ? ($nr[$k] - $was) / $was * 100 : null; ?>
      <div class="nr-side nr-<?= $k ?>">
        <span class="nr-n"><?= View::num($nr[$k]) ?></span>
        <span class="nr-l"><?= $label ?> <span class="sub"><?= $pcTxt($pc($nr[$k], $tot)) ?></span></span>
        <?php if ($nr[$k] && !View::$shared): $kind = $k === 'new' ? 'New' : 'Returning'; ?>
        <span class="nr-go"><a href="<?= h(View::addFilter('visitor', $kind, ['p' => 'visits', 'r' => null, 'tab' => null])) ?>">Their visits</a> · <a href="<?= h(View::addFilter('visitor', $kind, ['p' => 'report', 'r' => 'sources', 'tab' => 'sources'])) ?>">Where they came from</a></span>
        <?php endif; ?>
        <?php if ($d !== null && round($d) != 0): ?><span class="nr-d sub"><?= $d > 0 ? '↑' : '↓' ?> <?= number_format(abs($d)) ?>% on the period before</span><?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="nr-bar" role="img" aria-label="<?= h(number_format($newPc) . '% new, ' . number_format(100 - $newPc) . '% returning') ?>"><span style="width:<?= round($newPc, 1) ?>%"></span></div>
    <p class="sub">New visitors came once, for the first time. Returning visitors came back at least once in this period, recognised by an anonymous ID kept in their browser for 13 months.</p>
    <div class="tbl-wrap">
    <table class="tbl">
      <thead><tr><th>Visit</th><th class="r">Visits</th><th class="r">Pages per visit</th><th class="r">Bounce rate</th><th class="r">Time per visit</th></tr></thead>
      <tbody>
      <?php foreach (['new' => 'First visits', 'returning' => 'Return visits'] as $k => $label): $g = $nr['groups'][$k]; ?>
        <tr><td><?= $label ?></td><td class="r num"><?= View::num($g['visits']) ?></td><td class="r num"><?= View::fmtValue('pps', $g['pages_per_session']) ?></td>
          <td class="r num"><?= View::fmtValue('bounce_rate', $g['bounce_rate']) ?></td><td class="r num"><?= View::fmtValue('duration', $g['avg_duration']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
  <?php endif; ?>
</section>
<?php if ($tot): ?>
<div class="grid">
  <?= $list('How often visitors came', 'Visitors', ['1 visit' => $nr['freq']['1'], '2 visits' => $nr['freq']['2'], '3 or 4 visits' => $nr['freq']['3-4'],
      '5 to 9 visits' => $nr['freq']['5-9'], '10 visits or more' => $nr['freq']['10+']], $tot) ?>
  <?php $ret = $nr['gaps']['day'] + $nr['gaps']['week'] + $nr['gaps']['month'] + $nr['gaps']['older']; ?>
  <?= $list('Time since the previous visit', 'Visits', ['Less than a day' => $nr['gaps']['day'], '1 to 7 days' => $nr['gaps']['week'],
      '8 to 30 days' => $nr['gaps']['month'], 'More than 30 days' => $nr['gaps']['older']], $ret) ?>
</div>
<?php endif; ?>

<?php elseif ($tab === 'times'): /** @var int[][] $grid */
  $days = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
  $all = 0; $top = 0; $peak = null; $byHour = array_fill(0, 24, 0);
  foreach ($grid as $d => $hours) foreach ($hours as $hh => $n) { $all += $n; $byHour[$hh] += $n; if ($n > $top) { $top = $n; $peak = [$d, $hh]; } } ?>
  <?php if (!$all): ?>
  <p class="empty pad">No data for this period.</p>
  <?php else: ?>
  <div class="vx-pad">
    <p class="times-peak">Busiest hour: <strong><?= $days[$peak[0]] ?>, <?= sprintf('%02d:00–%02d:00', $peak[1], ($peak[1] + 1) % 24) ?></strong>
      <span class="sub">· Times are in the website’s time zone (<?= h($site['timezone']) ?>)</span></p>
    <div class="tbl-wrap">
    <table class="heat" aria-label="Visits by day and hour">
      <thead><tr><th></th><?php for ($hh = 0; $hh < 24; $hh++): ?><th scope="col"><?= $hh % 3 === 0 ? sprintf('%02d', $hh) : '' ?><span class="sr"><?= $hh ?>:00</span></th><?php endfor; ?><th class="r" scope="col">Visits</th></tr></thead>
      <tbody>
      <?php foreach ($days as $d => $dn): $rowSum = array_sum($grid[$d]); ?>
        <tr><th scope="row"><?= substr($dn, 0, 3) ?></th>
        <?php for ($hh = 0; $hh < 24; $hh++): $n = $grid[$d][$hh]; $a = $top ? $n / $top : 0; ?>
          <td style="--a:<?= round($a, 3) ?>" title="<?= h($dn . ' ' . sprintf('%02d:00', $hh) . ': ' . number_format($n) . ' visit' . ($n === 1 ? '' : 's')) ?>"><span class="sr"><?= $n ?></span></td>
        <?php endfor; ?>
          <td class="r num"><?= View::num($rowSum) ?> <span class="sub"><?= $pcTxt($pc($rowSum, $all)) ?></span></td></tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr><th scope="row" class="sub">All</th><?php $hmax = max($byHour); for ($hh = 0; $hh < 24; $hh++): ?><td class="heat-col"><span style="height:<?= $hmax ? round($byHour[$hh] / $hmax * 100) : 0 ?>%" title="<?= h(sprintf('%02d:00', $hh) . ': ' . number_format($byHour[$hh]) . ' visits') ?>"></span></td><?php endfor; ?><td></td></tr></tfoot>
    </table>
    </div>
  </div>
  <?php endif; ?>
</section>

<?php endif; ?>
