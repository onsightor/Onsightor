<?php
/**
 * @var array $site @var Range $range @var Stats $st @var array $filters @var array $goals @var ?array $goal
 * @var array $summaries goal id => [cur, prev] @var array $gseries @var array $evNames @var array $pagePaths
 * @var array $other other currencies for $goal: code => minor units
 */
$f = $range->from; $t = $range->to;
$rev = onsightor_has('revenue_goals');            // revenue, values and currencies are premium
$cur = Money::siteCurrency($site);
$edit = Users::canEdit();
$money = fn(int $m) => Money::format($m, $cur ?? 'USD');
$hasRevenue = $rev && array_filter($summaries, fn($s) => $s[0]['revenue'] > 0 || $s[1]['revenue'] > 0);
// One form for a new goal and for changing one: $g = null for a new goal.
$evOk = Goals::eventGoals();
$goalForm = function (?array $g) use ($rev, $cur, $evNames, $pagePaths, $evOk) {
    $id = $g ? (int)$g['id'] : 0;
    $type = $g['type'] ?? ($evOk ? 'event' : 'page');
    $evAllowed = $evOk || $type === 'event';   // a goal that is already an event goal stays one
    ob_start(); ?>
    <?= Auth::csrfField() ?><input type="hidden" name="action" value="<?= $g ? 'goal_edit' : 'goal_add' ?>"><?php if ($g): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>
    <div class="row">
      <label>Name<input name="name" maxlength="80" placeholder="Newsletter signup" required value="<?= h((string)($g['name'] ?? '')) ?>"></label>
      <label>Completed when
        <select name="type" data-goal-type><option value="event"<?= $type === 'event' ? ' selected' : '' ?><?= $evAllowed ? '' : ' disabled' ?>>an event happens<?= $evAllowed ? '' : ' (Premium)' ?></option><option value="page"<?= $type === 'page' ? ' selected' : '' ?>>a page is visited</option></select></label>
      <label>Event name / page path<input name="match" maxlength="300" required list="evNames" data-goal-match value="<?= h((string)($g['match'] ?? '')) ?>"></label>
    </div>
    <div class="row" data-goal-ev>
      <label>Only when property (optional)<input name="prop_key" maxlength="40" placeholder="plan" value="<?= h((string)($g['prop_key'] ?? '')) ?>"></label>
      <label>equals<input name="prop_value" maxlength="200" placeholder="pro" value="<?= h((string)($g['prop_value'] ?? '')) ?>"></label>
    </div>
    <?php if ($rev): ?>
    <div class="row">
      <label>Value per completion <span class="sub">(optional, <?= h($cur ?? 'currency below') ?>)</span>
        <input name="value" inputmode="decimal" maxlength="12" placeholder="49.90" value="<?= $g && $g['value'] !== null ? h(rtrim(rtrim(number_format((int)$g['value'] / 10 ** Money::decimals($cur ?? 'USD'), Money::decimals($cur ?? 'USD'), '.', ''), '0'), '.')) : '' ?>"></label>
      <?php if ($cur === null && !$g): ?>
      <label>Currency of this website
        <select name="currency"><?php foreach (Money::COMMON as $c): ?><option<?= $c === 'USD' ? ' selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></label>
      <?php endif; ?>
    </div>
    <p class="sub">Purchases sent with an amount (<code>Analytics.goal()</code> or the server API) count that amount; the value above is used when an event has none, for example a page goal.</p>
    <?php endif; ?>
    <p class="sub" data-goal-preview aria-live="polite"></p>
    <?php return (string)ob_get_clean();
};
require __DIR__ . '/_toolbar.php';
?>
<section class="card">
  <?php $canAdd = Goals::canAdd(); ?>
  <header class="card-h"><h3>Goals</h3><?php if ($edit && $canAdd): ?><button class="btn sm" data-toggle-el="goalForm">+ New goal</button><?php endif; ?></header>
  <?php if ($edit && !$canAdd): ?><p class="sub pad"><?= h(Goals::limitMessage()) ?> <a href="<?= h(View::url(['p' => 'premium', 'f' => 'revenue_goals'])) ?>">See Premium</a></p><?php endif; ?>
  <?php if ($edit && $canAdd): ?><form method="post" action="<?= h(View::here()) ?>" class="form pad goal-form" id="goalForm" data-preview="<?= h(View::url(['p' => 'goal_preview', 'site' => (int)$site['id']])) ?>" <?= $goals ? 'hidden' : '' ?>>
    <?= $goalForm(null) ?>
    <datalist id="evNames"><?php foreach ($evNames as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
    <datalist id="pagePaths"><?php foreach ($pagePaths as $n): ?><option value="<?= h($n) ?>"><?php endforeach; ?></datalist>
    <p class="sub">Page paths: <code>/thank-you</code> exact, <code>/blog/*</code> any page under /blog/. Goals use data already collected, so they show past conversions too.</p>
    <button class="btn primary" type="submit">Create goal</button>
  </form><?php endif; ?>
  <?php if (!$goals): ?>
    <p class="empty pad">No goals yet. Examples: event <code>newsletter_subscribed</code>, event <code>File Download</code>, page <code>/thank-you</code>.</p>
  <?php else: ?>
  <div class="tbl-wrap"><table class="tbl big">
    <thead><tr><th>Goal</th><th class="r">Conversions</th><th class="r">Conv. rate</th><th class="r">Completions</th><?php if ($hasRevenue): ?><th class="r">Revenue<?= premium_label('revenue_goals') ?></th><?php else: ?><th class="r">Visitors</th><?php endif; ?><th></th></tr></thead>
    <tbody>
    <?php foreach ($goals as $g): [$c, $p] = $summaries[$g['id']]; $on = $goal && (int)$goal['id'] === (int)$g['id']; ?>
      <tr class="<?= $on ? 'sel' : '' ?><?= $g['paused'] ? ' paused' : '' ?>">
        <td><a href="<?= h(View::here(['goal' => $g['id']])) ?>"><strong><?= h($g['name']) ?></strong></a><?= $g['paused'] ? ' <span class="tag">Paused</span>' : '' ?><br>
          <span class="sub"><?= h(Goals::describe($g)) ?><?= $rev && $g['value'] !== null ? ' · value ' . h($money((int)$g['value'])) : '' ?></span></td>
        <td class="r num"><?= View::num($c['conversions']) ?> <?= View::change($c['conversions'], $p['conversions']) ?></td>
        <td class="r num"><?= number_format($c['rate'], $c['rate'] < 10 ? 2 : 1) ?>% <?= View::change($c['rate'], $p['rate']) ?></td>
        <td class="r num"><?= View::num($c['completions']) ?></td>
        <?php if ($hasRevenue): ?><td class="r num"><?= h(Money::short($c['revenue'], $cur ?? 'USD')) ?> <?= View::change($c['revenue'], $p['revenue']) ?></td>
        <?php else: ?><td class="r num"><?= View::num($c['visitors']) ?></td><?php endif; ?>
        <td class="r goal-acts">
          <a class="btn sm" href="<?= h(View::addFilter('goal', (string)$g['id'], ['p' => 'overview', 'r' => null, 'tab' => null, 'goal' => null])) ?>" title="Show the whole dashboard for visits that converted">Filter dashboard</a>
<?php if ($edit): ?>
          <details class="user-edit"><summary class="btn sm">Change</summary>
            <form method="post" action="<?= h(View::here()) ?>" class="form goal-form" data-preview="<?= h(View::url(['p' => 'goal_preview', 'site' => (int)$site['id']])) ?>">
              <?= $goalForm($g) ?>
              <button class="btn primary sm" type="submit">Save</button>
            </form>
          </details>
          <form method="post" action="<?= h(View::here()) ?>" class="inline"><?= Auth::csrfField() ?>
            <input type="hidden" name="action" value="<?= $g['paused'] ? 'goal_resume' : 'goal_pause' ?>"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
            <button class="btn sm" type="submit" title="<?= $g['paused'] ? 'Show it again on the Overview and in summaries' : 'Keep its history, hide it from the Overview, the visits log and the summaries' ?>"><?= $g['paused'] ? 'Resume' : 'Pause' ?></button></form>
          <form method="post" action="<?= h(View::here()) ?>" class="inline" data-confirm="Delete the goal “<?= h($g['name']) ?>”? Collected events are kept."><?= Auth::csrfField() ?>
            <input type="hidden" name="action" value="goal_delete"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="btn sm" type="submit" title="Delete goal">✕</button></form>
<?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <p class="sub pad">Conversion rate = visits with at least one completion ÷ all visits (with the active filters).<?php if (!$rev && !View::$shared): ?> Revenue per goal, average order value and server-side purchases come with <a href="<?= h(View::url(['p' => 'premium', 'f' => 'revenue_goals'])) ?>">Premium</a>.<?php endif; ?></p>
  <?php endif; ?>
</section>

<?php if ($goal): [$c, $p] = $summaries[$goal['id']]; $showRev = $rev && ($c['revenue'] > 0 || $p['revenue'] > 0 || $goal['value'] !== null || $other); ?>
<h2 class="section-h">🎯 <?= h($goal['name']) ?></h2>
<section class="kpis four compact" aria-label="Key figures" tabindex="0">
  <div class="kpi"><span class="k-l">Conversions</span><span class="k-v"><?= View::num($c['conversions']) ?></span><?= View::change($c['conversions'], $p['conversions']) ?></div>
  <div class="kpi"><span class="k-l">Conversion rate</span><span class="k-v"><?= number_format($c['rate'], 2) ?>%</span><?= View::change($c['rate'], $p['rate']) ?></div>
  <?php if ($showRev): ?>
  <div class="kpi"><span class="k-l">Revenue</span><span class="k-v"><?= h(Money::short($c['revenue'], $cur ?? 'USD')) ?></span><?= View::change($c['revenue'], $p['revenue']) ?></div>
  <div class="kpi"><span class="k-l">Average order value</span><span class="k-v"><?= h($money($c['aov'])) ?></span><?= View::change($c['aov'], $p['aov']) ?></div>
  <?php else: ?>
  <div class="kpi"><span class="k-l">Completions</span><span class="k-v"><?= View::num($c['completions']) ?></span><?= View::change($c['completions'], $p['completions']) ?></div>
  <div class="kpi"><span class="k-l">Converting visitors</span><span class="k-v"><?= View::num($c['visitors']) ?></span><?= View::change($c['visitors'], $p['visitors']) ?></div>
  <?php endif; ?>
</section>
<?php if ($showRev && $other): ?>
  <p class="sub other-cur">Also, in other currencies (not added to the total): <?= h(implode(' · ', array_map(fn($k, $v) => Money::format($v, $k), array_keys($other), $other))) ?></p>
<?php endif; ?>
<section class="card chart-card">
  <div class="legend"><span class="sw vi"></span>Conversions <span class="sw pv"></span>Visits</div>
  <?= View::chart($gseries, ['Conversions', 'Visits'], $chartNotes ?? []) ?>
</section>
<?php if ($showRev):
  $d = 10 ** Money::decimals($cur ?? 'USD');
  $rseries = array_map(fn($r) => ['label' => $r['label'], 'visitors' => round($r['revenue'] / $d, 2), 'pageviews' => 0], $gseries); ?>
<section class="card chart-card">
  <div class="legend"><span class="sw vi"></span>Revenue per <?= count($gseries) > 0 && ($range->to - $range->from) <= 2 * 86400 ? 'hour' : 'day' ?> (<?= h($cur ?? 'USD') ?>)</div>
  <?= View::chart($rseries, ['Revenue (' . ($cur ?? 'USD') . ')', '']) ?>
</section>
<?php endif;
$gcols = $showRev ? ['revenue' => 'Revenue', 'conversions' => 'Conv.', 'rate' => 'Rate'] : ['conversions' => 'Conv.', 'sessions' => 'Visits', 'rate' => 'Rate'];
$withRate = function (array $rows) { foreach ($rows as &$r) $r['rate'] = $r['sessions'] ? round($r['conversions'] / $r['sessions'] * 100, 1) : '—'; return $rows; };
$bd = fn(string $dim) => $withRate($st->goalBreakdown($goal, $dim, $f, $t, 10, $showRev));
$cardOpt = ['empty' => 'No conversions in this period.'];
?>
<div class="grid">
  <?= View::card($showRev ? 'Revenue by channel' : 'Converting channels', 'channels', $bd('channels'), $gcols, $cardOpt) ?>
  <?= View::card($showRev ? 'Revenue by source' : 'Converting sources', 'sources', $bd('sources'), $gcols, $cardOpt) ?>
  <?= View::card($showRev ? 'Revenue by landing page' : 'Converting landing pages', 'entry', $bd('entry'), $gcols, $cardOpt) ?>
  <?= View::card($showRev ? 'Revenue by campaign' : 'Converting campaigns', 'campaigns', $bd('campaigns'), $gcols, $cardOpt) ?>
  <?= View::card($showRev ? 'Revenue by country' : 'Converting countries', 'countries', $bd('countries'), $gcols, $cardOpt) ?>
  <?= View::card($showRev ? 'Revenue by device' : 'Converting devices', 'devices', $bd('devices'), $gcols, $cardOpt) ?>
  <?= View::card('AI assistants', 'ai', $bd('ai'), $gcols, ['empty' => 'No conversions from AI assistants in this period.']) ?>
</div>
<p class="sub">Rate = conversions ÷ visits from that source / page / country.<?= $showRev ? ' "Server" = purchases your server reported without a visitor ID.' : '' ?> Click a row to filter the whole report by it.</p>
<?php endif; ?>
