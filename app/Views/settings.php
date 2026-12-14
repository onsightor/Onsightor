<?php /** @var int $dbSize @var int $events @var ?string $geo @var array $backups */ ?>
<div class="top"><h1>Settings</h1></div>
<nav class="settings-nav" aria-label="Settings sections">
  <a href="#data">Data &amp; privacy</a><?php if (onsightor_has('recordings')): ?><a href="#recordings">Recordings<?= premium_label('recordings') ?></a><?php else: ?><a href="<?= View::url(['p' => 'premium', 'f' => 'recordings']) ?>">Recordings <span class="prem-badge">Premium</span></a><?php endif; ?><a href="#geoip">GeoIP</a><a href="#telegram">Telegram alerts</a><a href="#gsc">Search Console</a><a href="#system">System &amp; backups</a><a href="<?= View::url(['p' => 'backups']) ?>">Cloud backups &amp; restore</a>
  <a href="<?= View::url(['p' => 'security']) ?>">Password &amp; 2FA</a>
</nav>


<form method="post" action="index.php?p=settings" class="card pad form" id="data">
  <h2>Data &amp; privacy</h2>
  <?= Auth::csrfField() ?><input type="hidden" name="action" value="general">
  <div class="row">
    <label>Keep raw data for (days)<input type="number" name="retention_days" min="30" max="3650" value="<?= h(Db::setting('retention_days', '730')) ?>"></label>
    <label class="check"><input type="checkbox" name="visitor_recognition" value="1" <?= Db::setting('visitor_recognition', '1') !== '0' ? 'checked' : '' ?>>
      Recognise returning visitors <span class="sub">— an anonymous random ID kept 13 months in each site's own browser storage (no IP, never shared between sites). Off = visitors are recognised for one day only.</span></label>
    <label>Backups to keep<input type="number" name="backups_keep" min="1" max="60" value="<?= h(Db::setting('backups_keep', '7')) ?>"></label>
  </div>
  <label>Excluded IP addresses <span class="sub">(one per line; ranges like 203.0.113.0/24 work). Hits from these are dropped before anything is stored.</span>
    <textarea name="excluded_ips" rows="3" placeholder="203.0.113.7"><?= h(Db::setting('excluded_ips', '')) ?></textarea></label>
  <?php if (!is_demo()): ?><p class="sub">Your current IP as seen by this server: <code><?= h($_SERVER['REMOTE_ADDR'] ?? '') ?></code></p><?php endif; ?>
  <label class="check"><input type="checkbox" name="lazy_backup" <?= Db::setting('lazy_backup', '1') === '1' ? 'checked' : '' ?>> Make the daily backup when the dashboard opens if cron is not set up</label>
  <?php if (UpdateCheck::supported()): ?><label class="check"><input type="checkbox" name="update_check" value="1" <?= Db::setting('update_check', '1') === '1' ? 'checked' : '' ?>> Check for updates once a day <span class="sub">— asks onsightor.com for the newest version number, sending only the version installed here and the licence key if any, and shows a bell when an update is ready.</span></label><?php endif; ?>
  <?php if (Ping::enabled()): ?><p class="sub">Install report: twice a day this install sends onsightor.com <code><?= h(json_encode(array_merge(Ping::payload(), ['k' => Ping::payload()['k'] !== '' ? '(your licence key)' : '']), JSON_UNESCAPED_SLASHES)) ?></code>: a random ID, the version, the edition, this dashboard's domain, the number of websites, the premium features switched on and the licence key if any. Never visitor data.</p><?php endif; ?>
  <button class="btn primary" type="submit">Save</button>
</form>




<section class="card pad" id="geoip">
  <h2>GeoIP (countries &amp; cities)</h2>
  <?php $gm = GeoUpdate::mode(); $gerr = (string)Db::setting('geoip_error', ''); ?>
  <form method="post" action="index.php?p=settings" class="form">
    <?= Auth::csrfField() ?><input type="hidden" name="action" value="geoip_mode">
    <label class="check"><input type="radio" name="geoip_auto" value="off" <?= $gm === 'off' ? 'checked' : '' ?>> Off — I manage the .mmdb file in <code>database/geo/</code> myself</label>
    <label class="check"><input type="radio" name="geoip_auto" value="country" <?= $gm === 'country' ? 'checked' : '' ?>> Update automatically every month — <strong>countries</strong> (small, ~8 MB)</label>
    <label class="check"><input type="radio" name="geoip_auto" value="city" <?= $gm === 'city' ? 'checked' : '' ?>> Update automatically every month — <strong>countries + cities</strong> (~130 MB on disk)</label>
    <div class="btns"><button class="btn primary" type="submit">Save</button>
      <?php if ($gm !== 'off'): ?><button class="btn" type="submit" name="update_now" value="1">Save and update now</button><?php endif; ?></div>
  </form>
  <p class="sub">
    <?= $geo ? 'In use: ' . h(basename($geo)) . ' (' . h(date('j M Y', (int)filemtime($geo))) . ')' : 'No GeoIP file yet.' ?>
    <?= ($m = Db::setting('geoip_month')) ? ' · last automatic update: ' . h($m) : '' ?>
  </p>
  <?php if ($gerr): ?><div class="flash err">Last update failed: <?= h($gerr) ?></div><?php endif; ?>
  <p class="sub">Free data from <a href="https://db-ip.com" target="_blank" rel="noopener">IP Geolocation by DB-IP</a> (CC BY 4.0), downloaded when a new month is published: by the cron job, or in the background after you open the dashboard. New installs get countries + cities by default; the zip ships with the country file so countries work from the first visit.</p>
</section>

<section class="card pad" id="telegram">
  <h2>Telegram alerts &amp; summaries</h2>
  <?php $lastCron = (int)Db::setting('last_cron_at', '0'); ?>
  <?php if ($lastCron < time() - 7200): ?>
    <div class="flash warn">The cron job <?= $lastCron ? 'last ran ' . h(View::ago($lastCron)) : 'has never run' ?>. Alerts need it to run <strong>every hour</strong>:
      <code class="wrap">17 * * * * php <?= is_demo() ? '/path/to/onsightor' : h(APP_ROOT) ?>/cron/cron.php >/dev/null 2>&1</code></div>
  <?php endif; ?>
  <?php if (Alerts::configured()): ?>
    <p class="status ok">Connected — messages go to chat <code><?= h((string)Db::setting('tg_chat')) ?></code></p>
    <form method="post" action="index.php?p=settings" class="form">
      <?= Auth::csrfField() ?><input type="hidden" name="action" value="tg_prefs">
      <div class="row">
        <label>Alert when a website gets no data for (hours)<input type="number" name="alert_hours" min="0" max="720" value="<?= h(Db::setting('alert_hours', '24')) ?>"><span class="sub">0 = no alerts. Each website can override this on its page.</span></label>
      </div>
      <label class="check"><input type="checkbox" name="weekly_summary" value="1" <?= Db::setting('weekly_summary', '1') === '1' ? 'checked' : '' ?>> Send a weekly summary every Monday at 08:00 (<?= h((string)config('timezone')) ?>)</label>
      <label class="check"><input type="checkbox" name="monthly_summary" value="1" <?= Db::setting('monthly_summary', '0') === '1' ? 'checked' : '' ?>> Send a monthly summary on the 1st of each month at 08:00</label>
      <span class="sub">Summaries show visitors, visits, pageviews and bounce rate with the change against the period before, plus top sources, pages, countries, site searches, AI assistants, goals and Google clicks.</span>
      <div class="btns"><button class="btn primary" type="submit">Save</button></div>
    </form>
    <div class="btns">
      <form method="post" action="index.php?p=settings" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="tg_test"><button class="btn" type="submit">Send test message</button></form>
      <form method="post" action="index.php?p=settings" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="tg_weekly"><button class="btn" type="submit">Send weekly summary now</button></form>
      <form method="post" action="index.php?p=settings" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="tg_monthly"><button class="btn" type="submit">Send monthly summary now</button></form>
      <form method="post" action="index.php?p=settings" class="inline" data-confirm="Disconnect Telegram?"><?= Auth::csrfField() ?><input type="hidden" name="action" value="tg_remove"><button class="btn" type="submit">Disconnect</button></form>
    </div>
  <?php else: ?>
    <p>Get a Telegram message when a website stops sending data (tracking code removed, site down…) and a short summary every Monday.</p>
    <ol class="help">
      <li>In Telegram, open <strong>@BotFather</strong> → send <code>/newbot</code> → choose a name → copy the <strong>token</strong> it gives you.</li>
      <li>Open your new bot (the link BotFather shows) and press <strong>Start</strong> (or send it any message).</li>
      <li>Paste the token here and click Connect — your chat is detected automatically.</li>
    </ol>
    <form method="post" action="index.php?p=settings" class="form-inline">
      <?= Auth::csrfField() ?><input type="hidden" name="action" value="tg_connect">
      <input name="token" placeholder="123456789:AA…" size="46" required autocomplete="off">
      <button class="btn primary" type="submit">Connect</button>
    </form>
  <?php endif; ?>
</section>


<?php if (true): ?>
<section class="card pad" id="gsc">
  <h2>Google Search Console</h2>
  <?php $cred = Gsc::credentials(); ?>
  <?php if ($cred): ?>
    <p class="status ok">Connected as <code><?= h($cred['client_email']) ?></code></p>
    <table class="tbl kv">
      <?php foreach ($sites as $w): ?>
        <tr><th><?= h($w['name']) ?></th><td>
          <?php if (empty($w['gsc_property'])): ?><span class="sub">No property — <a href="<?= View::url(['p' => 'website', 'id' => $w['id']]) ?>#gsc">choose one</a></span>
          <?php else: ?><code><?= h($w['gsc_property']) ?></code>
            <?php if ($w['gsc_error']): ?><br><span class="status warn"><?= h($w['gsc_error']) ?></span>
            <?php elseif ($w['gsc_synced_at']): ?><span class="sub"> · synced <?= h(View::ago((int)$w['gsc_synced_at'])) ?>, data up to <?= h((string)$w['gsc_synced_until']) ?></span>
            <?php else: ?><span class="sub"> · not synced yet</span><?php endif; ?>
          <?php endif; ?></td></tr>
      <?php endforeach; ?>
    </table>
    <div class="btns">
      <form method="post" action="index.php?p=settings" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="gsc_sync"><button class="btn primary" type="submit">Sync now</button></form>
      <form method="post" action="index.php?p=settings" class="inline" data-confirm="Disconnect Search Console? Imported data is kept."><?= Auth::csrfField() ?><input type="hidden" name="action" value="gsc_remove"><button class="btn" type="submit">Disconnect</button></form>
    </div>
    <p class="sub">The hourly cron job refreshes keywords every 6 hours. The first sync imports up to 16 months and can take a minute.</p>
  <?php else: ?>
    <p>Import the keywords people search on Google before landing on your sites. Free, read-only, about 5 minutes to set up:</p>
    <ol class="help">
      <li>Open <strong>console.cloud.google.com</strong> → create a project (any name, e.g. "Analytics").</li>
      <li><em>APIs &amp; Services → Library</em> → search <strong>Google Search Console API</strong> → <em>Enable</em>.</li>
      <li><em>IAM &amp; Admin → Service Accounts → Create service account</em> (any name, no roles needed) → open it → <em>Keys → Add key → Create new key → JSON</em>. A .json file downloads.</li>
      <li>In <strong>search.google.com/search-console</strong>, for each property: <em>Settings → Users and permissions → Add user</em> → paste the service account's e-mail (shown in the .json as <code>client_email</code>) → permission <em>Restricted</em>.</li>
      <li>Upload the .json file here:</li>
    </ol>
    <form method="post" action="index.php?p=settings" enctype="multipart/form-data" class="form">
      <?= Auth::csrfField() ?><input type="hidden" name="action" value="gsc_key">
      <div class="row">
        <label>Service-account key (.json)<input type="file" name="key" accept=".json,application/json" required></label>
        <label>Your password<input type="password" name="password" autocomplete="current-password" required></label>
      </div>
      <button class="btn primary" type="submit">Connect</button>
      <p class="sub">The key is stored in <code>config/</code> (never web-accessible, never touched by updates) and only has read access to Search Console.</p>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="card pad" id="system">
  <h2>System &amp; backups</h2>
  <table class="tbl kv">
    <tr><th>Version</th><td><?= APP_VERSION ?><?php if (!is_demo()): ?> · PHP <?= PHP_VERSION ?> · SQLite <?= h(Db::get()->query('SELECT sqlite_version()')->fetchColumn()) ?><?php endif; ?></td></tr>
    <tr><th>Database</th><td><?= number_format($dbSize / 1048576, 1) ?> MB · <?= number_format($events) ?> events</td></tr>
    <tr><th>GeoIP</th><td><?= $geo ? h(basename($geo)) . ' (' . h(date('j M Y', (int)filemtime($geo))) . ')' : 'No GeoIP file — see <a href="#geoip">GeoIP</a> above.' ?></td></tr>
    <tr><th>Proxy / real IP</th><td><code><?= h((string)config('trusted_proxy', 'none')) ?></code> <span class="sub">(change <code>trusted_proxy</code> in config/config.php: none, cloudflare, xff, x-real-ip)</span></td></tr>
    <tr><th>Last maintenance</th><td><?= ($lm = (int)Db::setting('last_maintenance', '0')) ? h(date('j M Y H:i', $lm)) : 'never' ?> <span class="sub">(retention cleanup, salt removal, backup)</span></td></tr>
    <tr><th>Backups</th><td><?php if (!$backups): ?>none yet<?php else: ?><?php foreach ($backups as $b): ?><span class="mono"><?= h(basename($b)) ?></span> (<?= number_format(filesize($b) / 1048576, 1) ?> MB)<br><?php endforeach; ?><span class="sub">in storage/backups/ — download them over SFTP.</span><?php endif; ?></td></tr>
    <tr><th>Cloud backups</th><td><?php $cbs = CloudBackup::status(); ?><?= !empty($cbs['last_ok']) ? 'Last sent ' . h(View::ago((int)$cbs['last_ok'])) . '. ' : (CloudBackup::ready() ? '' : 'Not set up. ') ?><a href="<?= View::url(['p' => 'backups']) ?>">Automatic backups to Dropbox, S3 or FTP, and restore</a></td></tr>
  </table>
  <div class="btns">
    <form method="post" action="index.php?p=settings" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="backup"><button class="btn" type="submit">Back up now</button></form>
    <form method="post" action="index.php?p=settings" class="inline"><?= Auth::csrfField() ?><input type="hidden" name="action" value="maintenance"><button class="btn" type="submit">Run maintenance now</button></form>
  </div>
</section>

