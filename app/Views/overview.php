<?php
/** @var array $site @var Range $range @var Stats $st @var array $kpi @var array $series @var array $filters */
$f = $range->from; $t = $range->to;
// On a shared link, "See all" only for the reports the link shares.
$more = fn(string $r, string $tab) => !View::$shared && $r === 'devices' ? View::here(['p' => 'report', 'r' => 'visitors', 'tab' => $tab]) : (View::$shared && !in_array($r, View::$shareReports, true) ? '' : View::here(['p' => 'report', 'r' => $r, 'tab' => $tab]));
$own = !View::$shared;   // hints for the website's owner
$L = 8;   // same number of rows in every card, so cards side by side line up
$noData = $kpi['pageviews'] === 0 && $kpi['visitors'] === 0;
$countries = $st->report('countries', $f, $t, 250);
require __DIR__ . '/_toolbar.php';
?>
<?php if ($noData && !$site['last_event_at']): ?>
  <div class="flash warn">No data received yet for <?= h($site['domain']) ?>.<?php if (Users::canEdit()): ?> <a href="<?= View::url(['p' => 'website', 'id' => $site['id']]) ?>">Get the tracking code</a>.<?php endif; ?></div>
<?php endif; ?>

<?php require __DIR__ . '/_kpis.php'; ?>
<?php if (!$filters && $own): ?><p class="sub hint">Tip: click any row below to filter the whole dashboard by it.</p><?php endif; ?>

<?php
// Cards in order of importance; optional ones are skipped and the rest are paired automatically.
$cards = [];
$cards[] = View::card('Top pages', 'pages', $st->report('pages', $f, $t, $L), ['visitors' => 'Visitors', 'pageviews' => 'Views'], ['more' => $more('pages', 'pages')]);
$cards[] = View::card('Sources', 'sources', $st->report('sources', $f, $t, $L), ['sessions' => 'Visits', 'bounce_rate' => 'Bounce'], ['more' => $more('sources', 'sources')]);

$goalsO = Goals::all((int)$site['id'], true);
if ($goalsO) {
    $gRows = [];
    foreach ($goalsO as $g) { $gs = $st->goalSummary($g, $f, $t); $gRows[] = ['label' => $g['name'], 'id' => $g['id'], 'conversions' => $gs['conversions'], 'rate' => $gs['rate'], 'revenue' => $gs['revenue']]; }
    usort($gRows, fn($a, $b) => $b['conversions'] <=> $a['conversions']);
    // Revenue column once a goal brought in money in this period (Premium revenue goals).
    $gRev = onsightor_has('revenue_goals') && array_sum(array_column($gRows, 'revenue')) > 0;
    View::$currency = Money::siteCurrency($site);
    $cards[] = View::card($gRev ? 'Goals · revenue ' . Money::short(array_sum(array_column($gRows, 'revenue')), View::$currency ?? 'USD') : 'Goals', '_none', array_slice($gRows, 0, $L),
        $gRev ? ['conversions' => 'Conv.', 'revenue' => 'Revenue'] : ['conversions' => 'Conv.', 'rate' => 'Rate'], ['more' => $more('goals', 'goals'),
        'fmt' => fn($r) => $more('goals', 'goals') === '' ? '🎯 ' . h($r['label']) : '<a href="' . h(View::here(['p' => 'report', 'r' => 'goals', 'goal' => $r['id']])) . '">🎯 ' . h($r['label']) . '</a>']);
}
if (!View::$shared && !empty($site['gsc_property'])) {
    $ssO = new SearchStats((int)$site['id'], new DateTimeZone($site['timezone']), $filters);
    $cards[] = View::card('Search keywords (Google)', 'queries', $ssO->report('queries', $f, $t, $L), ['clicks' => 'Clicks', 'position' => 'Position'],
        ['more' => $more('search', 'queries'), 'empty' => $ssO->hasData() ? 'No search clicks in this period.' : 'Not synced yet — Settings → Search Console → Sync now.']);
}
$cards[] = View::card('Channels', 'channels', $st->report('channels', $f, $t, $L), ['sessions' => 'Visits', 'bounce_rate' => 'Bounce'], ['more' => $more('sources', 'channels')]);
$cards[] = View::card('AI assistants', 'ai', $st->report('ai', $f, $t, $L), ['sessions' => 'Visits', 'visitors' => 'Visitors'], ['more' => $more('sources', 'ai'), 'empty' => 'No visits from ChatGPT, Gemini, Perplexity or other AI assistants in this period.']);
foreach (array_chunk($cards, 2) as $pair) echo '<div class="grid">' . implode('', $pair) . '</div>';
?>

<div class="grid map-grid">
  <section class="card pad-s map-card">
    <header class="card-h"><h3>Visitors by country</h3><?php if ($more('locations', 'countries') !== ''): ?><a class="more inline" href="<?= h($more('locations', 'countries')) ?>">Locations report</a><?php endif; ?></header>
    <?= View::worldMap($countries) ?>
  </section>
  <?= View::card('Countries', 'countries', array_slice($countries, 0, 10), ['visitors' => 'Visitors', 'sessions' => 'Visits'], ['more' => $more('locations', 'countries')]) ?>
</div>

<div class="grid three">
  <?= View::card('Devices', 'devices', $st->report('devices', $f, $t, 5), ['visitors' => 'Visitors'], ['more' => $more('devices', 'devices')]) ?>
  <?= View::card('Browsers', 'browsers', $st->report('browsers', $f, $t, 5), ['visitors' => 'Visitors'], ['more' => $more('devices', 'browsers')]) ?>
  <?= View::card('Operating systems', 'os', $st->report('os', $f, $t, 5), ['visitors' => 'Visitors'], ['more' => $more('devices', 'os')]) ?>
</div>

<?php
$cards = [
    View::card('Landing pages', 'entry', $st->report('entry', $f, $t, $L), ['sessions' => 'Entries', 'bounce_rate' => 'Bounce'], ['more' => $more('pages', 'entry')]),
    View::card('Referring sites', 'referrers', $st->report('referrers', $f, $t, $L), ['sessions' => 'Visits', 'bounce_rate' => 'Bounce'], ['more' => $more('sources', 'referrers')]),
    View::card('Custom events', 'events', $st->report('events', $f, $t, $L), ['events' => 'Events', 'visitors' => 'Visitors', 'conv' => 'Conv.'], ['more' => $more('events', 'events'), 'empty' => $own ? 'No events yet. Use Analytics.track("name") on your site.' : 'No events in this period.']),
    ...(($ssRows = $st->report('sitesearch', $f, $t, $L)) ? [View::card('Site search', 'sitesearch', $ssRows, ['pageviews' => 'Searches', 'visitors' => 'Visitors'], ['more' => $more('sitesearch', 'sitesearch')])] : []),
    View::card('UTM campaigns', 'campaigns', $st->report('campaigns', $f, $t, $L), ['sessions' => 'Visits', 'visitors' => 'Visitors'], ['more' => $more('campaigns', 'campaigns'), 'empty' => $own ? 'No campaign traffic. Add ?utm_campaign=… to your links.' : 'No campaign traffic in this period.']),
];
foreach (array_chunk($cards, 2) as $pair) echo '<div class="grid">' . implode('', $pair) . '</div>';
?>
<?php if ($own): ?><p class="sub">More in the reports: exit pages, page titles and scroll depth (Pages), cities (Locations), screen sizes (Devices), downloads and 404s (Events).</p><?php endif; ?>
