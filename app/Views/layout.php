<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<?php if (demo_indexable()): ?>
<meta name="robots" content="index, follow">
<meta name="description" content="Try Onsightor's live demo: self-hosted, cookie-free website analytics with visits, sources including AI assistants, pages, countries, goals and live visitors. Made-up data, nothing to install.">
<link rel="canonical" href="<?= h(rtrim((string)config('app_url', ''), '/') . '/') ?>">
<title>Live demo · Onsightor website analytics</title>
<?php else: ?>
<meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
<title><?= h($title ?? app_name()) ?> · <?= h(app_name()) ?></title>
<?php endif; ?>
<link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Crect width='16' height='16' rx='4' fill='%232E3AC2'/%3E%3Cpath d='M4 11V8M8 11V5M12 11V7' stroke='white' stroke-width='2' stroke-linecap='round'/%3E%3C/svg%3E">
</head>
<?php $flash = View::flash(); ?>
<?php if (!empty($bare)): ?>
<body class="bare">
<main class="bare-main"><?= $content ?></main>
</body>
<?php elseif (!empty($shared)): /* a shared link: one website, read-only, no menus (public/share.php) */ ?>
<body class="shared">
<header class="mast">
  <div class="mast-row">
    <span class="logo" aria-hidden="true"></span>
    <?php if ($site): ?><span class="sw-name solo"><?= View::siteIcon($site, 26) ?> <?= h($site['name']) ?></span><?php endif; ?>
    <span class="shared-tag">Shared report<?= !empty($shareLabel) ? ' · ' . h($shareLabel) : '' ?></span>
  </div>
  <?php if (!empty($shareNav) && count($shareNav) > 1): ?>
  <nav class="sections" aria-label="Reports">
    <?php foreach ($shareNav as $k => [$label, $href]): $on = $k === ($shareOn ?? ''); ?>
      <a href="<?= h($href) ?>" class="<?= $on ? 'on' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
</header>
<main class="main" id="main">
  <?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>
  <?= $content ?>
  <?php if (in_array($page ?? '', ['overview', 'report:locations'], true)) echo Geo::credit(); ?>
</main>
<footer class="shared-foot">Analytics by <a href="https://onsightor.com" target="_blank" rel="noopener">Onsightor</a>: website analytics on your own server, without cookies.</footer>
<div class="tip" id="tip" hidden></div>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
<?php else: ?>
<body>
<?php
  $short = ['pages' => 'Pages', 'visitors' => 'Visitors', 'sources' => 'Sources', 'campaigns' => 'Campaigns', 'locations' => 'Places', 'devices' => 'Devices', 'events' => 'Events', 'goals' => 'Goals', 'search' => 'Keywords'];
  $keep = isset($range) ? $range->query() + ['f' => $filters ?? []] : [];
  $isManage = in_array($page, ['websites', 'website', 'settings', 'backups', 'security', 'updates', 'users'], true);
  $mgr = is_demo() || Users::isManager(Auth::currentUser());
?>
<?php if (is_demo()): ?>
<div class="demo-bar" role="note">
  <span><strong>Live demo</strong> with made-up data. Look around freely: changes are switched off.</span>
  <a href="<?= h((string)config('demo_cta_url', '/')) ?>"><?= h((string)config('demo_cta_text', 'Get ' . app_name())) ?></a>
</div>
<?php endif; ?>
<header class="mast">
  <div class="mast-row">
    <a class="mark" href="<?= View::url(['p' => count($sites ?? []) > 1 ? 'sites' : 'overview']) ?>" aria-label="<?= h(app_name()) ?> home"><span class="logo" aria-hidden="true"></span></a>
    <?php if (!empty($sites) && $site): ?>
    <?php
      $swQ = ['p' => str_starts_with($page, 'report:') ? 'report' : (in_array($page, ['overview', 'realtime', 'visits'], true) ? $page : 'overview')];
      if (str_starts_with($page, 'report:')) $swQ['r'] = substr($page, 7);
      if (isset($range)) $swQ += $range->query();
    ?>
    <details class="switch pop" data-switch>
      <summary aria-label="Website: <?= h($site['name']) ?>. Change website">
        <?= View::siteIcon($site, 26) ?><span class="sw-name"><?= h($site['name']) ?></span><span class="sw-chev" aria-hidden="true"></span>
      </summary>
      <ul class="sw-list" aria-label="Websites">
        <?php foreach ($sites as $s): $cur = (int)$s['id'] === (int)$site['id']; ?>
          <li><a href="<?= h(View::url(['site' => (int)$s['id']] + $swQ)) ?>" class="<?= $cur ? 'on' : '' ?>" <?= $cur ? 'aria-current="true"' : '' ?>>
            <?= View::siteIcon($s, 18) ?><span class="sw-txt"><span class="sw-n"><?= h($s['name']) ?></span><span class="sw-d"><?= h($s['domain']) ?></span></span>
          </a></li>
        <?php endforeach; ?>
        <?php if (count($sites) > 1): ?><li class="sw-all"><a href="<?= h(View::url(['p' => 'sites'])) ?>">All websites</a></li><?php endif; ?>
      </ul>
    </details>
    <?php else: ?><span class="sw-name solo"><?= h(app_name()) ?></span><?php endif; ?>
    <nav class="mast-tools" aria-label="Account">
      <?php if (count($sites ?? []) > 1): ?><a href="<?= View::url(['p' => 'sites']) ?>" class="<?= $page === 'sites' ? 'on' : '' ?>" <?= $page === 'sites' ? 'aria-current="page"' : '' ?>>All websites</a><?php endif; ?>
      <?php if (!is_demo()): ?>
      <?php $upd = $mgr ? UpdateCheck::available() : null; $notes = $mgr ? Announcements::current() : []; $unreadN = count(array_filter($notes, fn($a) => $a['unread']));
      if ($upd || $notes): $back = 'index.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''); ?>
      <details class="more pop bell-pop"<?= $unreadN ? ' data-unread="1"' : '' ?>>
        <summary class="bell" aria-label="Notifications<?= $upd || $unreadN ? ' (new)' : '' ?>" title="Notifications">
          <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15z"/><path d="M10 20.5a2 2 0 0 0 4 0"/></svg><?php if ($upd || $unreadN): ?><span class="bell-dot"></span><?php endif; ?></summary>
        <div class="more-list notif-list">
          <?php if ($upd): ?>
          <a class="notif notif-update" href="<?= View::url(['p' => 'updates']) ?>"><span><span class="notif-kind">Update</span><strong>Onsightor <?= h($upd['version']) ?> is available</strong><span class="notif-body">Install it in one click on the Updates page.</span></span></a>
          <?php endif; ?>
          <?php foreach ($notes as $a): ?>
          <div class="notif notif-<?= h($a['kind']) ?><?= $a['unread'] ? ' is-unread' : '' ?>">
            <span class="notif-kind"><?= h(Announcements::KINDS[$a['kind']]) ?><?= $a['date'] !== '' ? ' · ' . h(date('j M Y', (int)strtotime($a['date']))) : '' ?></span>
            <strong><?= h($a['title']) ?></strong>
            <?php if ($a['body'] !== ''): ?><span class="notif-body"><?= nl2br(h($a['body'])) ?></span><?php endif; ?>
            <span class="notif-acts">
              <?php if ($a['link'] !== ''): ?><a href="<?= h($a['link']) ?>" target="_blank" rel="noopener noreferrer">Read more</a><?php endif; ?>
              <form method="post" action="index.php?p=notices"><?= Auth::csrfField() ?><input type="hidden" name="action" value="dismiss"><input type="hidden" name="id" value="<?= (int)$a['id'] ?>"><input type="hidden" name="back" value="<?= h($back) ?>"><button type="submit">Dismiss</button></form>
            </span>
          </div>
          <?php endforeach; ?>
          <?php if ($unreadN): ?>
          <form method="post" action="index.php?p=notices" class="notif-read"><?= Auth::csrfField() ?><input type="hidden" name="action" value="read"><input type="hidden" name="back" value="<?= h($back) ?>"><button type="submit">Mark all as read</button></form>
          <?php endif; ?>
        </div>
      </details>
      <?php endif; ?>
      <?php endif; /* no notifications in the demo */ ?>
      <details class="more pop">
        <summary class="<?= $isManage ? 'on' : '' ?>">Manage</summary>
        <div class="more-list">
          <?php if ($mgr): ?>
          <a href="<?= View::url(['p' => 'websites']) ?>" <?= in_array($page, ['websites', 'website'], true) ? 'aria-current="page"' : '' ?>>Websites &amp; tracking code</a>
          <a href="<?= onsightor_has('team') ? View::url(['p' => 'users']) : View::url(['p' => 'premium', 'f' => 'team']) ?>" <?= $page === 'users' ? 'aria-current="page"' : '' ?>>Users<?= premium_label('team') ?></a>
          <a href="<?= View::url(['p' => 'settings']) ?>" <?= $page === 'settings' ? 'aria-current="page"' : '' ?>>Settings</a>
          <a href="<?= View::url(['p' => 'backups']) ?>" <?= $page === 'backups' ? 'aria-current="page"' : '' ?>>Backups</a>
          <a href="<?= View::url(['p' => 'security']) ?>" <?= $page === 'security' ? 'aria-current="page"' : '' ?>>Security</a>
          <a href="<?= View::url(['p' => 'updates']) ?>" <?= $page === 'updates' ? 'aria-current="page"' : '' ?>>Updates <span class="ver">v<?= APP_VERSION ?></span></a>
          <?php else: ?>
          <a href="<?= View::url(['p' => 'security']) ?>" <?= $page === 'security' ? 'aria-current="page"' : '' ?>>Password &amp; two-factor</a>
          <?php endif; ?>
          <?php if (edition() !== 'full'): ?><a href="https://onsightor.com/docs" target="_blank" rel="noopener" title="No support is offered: the guides are the only help">Guides (the only help)</a><?php endif; ?>
          <?php if (!is_demo()): ?><form method="post" action="index.php?p=logout"><?= Auth::csrfField() ?><button type="submit">Sign out</button></form><?php endif; ?>
        </div>
      </details>
    </nav>
  </div>
  <?php if (!empty($sites) && $site): ?>
  <nav class="sections" aria-label="Reports">
    <a href="<?= h(View::url(['p' => 'overview'] + $keep)) ?>" class="<?= $page === 'overview' ? 'on' : '' ?>" <?= $page === 'overview' ? 'aria-current="page"' : '' ?>>Overview</a>
    <a href="<?= View::url(['p' => 'realtime']) ?>" class="<?= $page === 'realtime' ? 'on' : '' ?>" <?= $page === 'realtime' ? 'aria-current="page"' : '' ?>>Live</a>
    <a href="<?= h(View::url(['p' => 'visits'] + $keep)) ?>" class="<?= in_array($page, ['visits', 'visitor'], true) ? 'on' : '' ?>" <?= $page === 'visits' ? 'aria-current="page"' : '' ?>>Visits</a>
    <span class="sec-gap" aria-hidden="true"></span>
    <?php if (defined('REPORTS')) foreach (REPORTS as $rk => [$rl]): if ($rk === 'devices') continue; /* part of Visitors */ $on = $page === 'report:' . $rk; ?>
      <a href="<?= h(View::url(['p' => 'report', 'r' => $rk] + $keep)) ?>" class="<?= $on ? 'on' : '' ?>" <?= $on ? 'aria-current="page"' : '' ?>><?= h($short[$rk] ?? $rl) ?></a>
      <?php if ($rk === 'goals'): $on = $page === 'funnels'; ?>
      <a href="<?= h(onsightor_has('funnels') ? View::url(['p' => 'funnels'] + $keep) : View::url(['p' => 'premium', 'f' => 'funnels'] + $keep)) ?>" class="<?= $on ? 'on' : '' ?>" <?= $on ? 'aria-current="page"' : '' ?>>Funnels<?= premium_label('funnels') ?></a>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
</header>
<main class="main" id="main">
  <?php if ($flash): ?><div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div><?php endif; ?>
  <?= $content ?>
  <?php if (in_array($page ?? '', ['overview', 'realtime', 'report:locations'], true)) echo Geo::credit(); ?>
</main>
<div class="tip" id="tip" hidden></div>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
<?php endif; ?>
</html>
