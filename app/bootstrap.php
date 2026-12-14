<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '1.0.41');
// Which package this is: 'full' (this private source), or 'free' / 'premium' (written by deploy/make-free.php).
define('APP_BUILD', 'free');

// Never show PHP errors to visitors; they go to storage/logs/php-errors.log
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
ini_set('expose_php', '0');

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('PHP 8.2 or newer is required.');
}

function config(?string $key = null, mixed $default = null): mixed
{
    static $cfg = null;
    if ($cfg === null) {
        $file = APP_ROOT . '/config/config.php';
        $cfg = is_file($file) ? require $file : [];
    }
    return $key === null ? $cfg : ($cfg[$key] ?? $default);
}

/**
 * Folder for backups, logs, sign-in sessions, recordings, favicons and update backups. Usually storage/ inside the
 * app; the installer moves it (with the database) outside the website when the app folder is reachable from the web.
 */
function storage_dir(string $sub = ''): string
{
    $d = rtrim((string)config('storage_dir', APP_ROOT . '/storage'), '/');
    return $sub === '' ? $d : $d . '/' . ltrim($sub, '/');
}

if (PHP_SAPI !== 'cli') ini_set('error_log', storage_dir('logs/php-errors.log'));
if (PHP_SAPI !== 'cli' && bench_on()) {
    register_shutdown_function(function () {
        $status = '-';
        foreach (headers_list() as $h) if (stripos($h, 'X-PA-Status:') === 0) $status = trim(substr($h, 12));
        $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) . (isset($_GET['p']) ? '?p=' . preg_replace('~[^a-z0-9_-]~i', '', (string)$_GET['p']) : '')
            . (isset($_GET['site']) ? '&site=' . (int)$_GET['site'] : '')
            . (isset($_GET['r']) ? '&r=' . preg_replace('~[^a-z0-9_-]~i', '', (string)$_GET['r']) : '') . (isset($_GET['range']) ? '&range=' . preg_replace('~[^a-z0-9_-]~i', '', (string)$_GET['range']) : '');
        $ms = (microtime(true) - (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000;
        $db = ['ms' => 0, 'n' => 0, 'slow_ms' => 0, 'slow' => ''];
        if (class_exists('Stats', false) && property_exists('Stats', 'bench')) $db = Stats::$bench + $db;
        $line = sprintf("%s\t%s\t%d\t%s\t%.1f\t%.2f\t%.1f\t%d\t%.1f\t%s\n", gmdate('c'), $page, http_response_code() ?: 200, $status, $ms,
            memory_get_peak_usage() / 1048576, $db['ms'], $db['n'], $db['slow_ms'], str_replace("\t", ' ', $db['slow']));
        $dir = storage_dir('logs');
        if (!is_dir($dir)) @mkdir($dir, 0750, true);
        @file_put_contents($dir . '/bench.log', $line, FILE_APPEND | LOCK_EX);
    });
}

/** Product name shown in the dashboard (config 'app_name'). */
function app_name(): string { return (string)config('app_name', 'Onsightor'); }

/** Public demo: anyone can look, nobody can change anything (config 'demo' => true). */
function is_demo(): bool { return (bool)config('demo', false); }

/** The public demo's start page (no query string) is the one page of this app that search engines may index. */
function demo_indexable(): bool
{
    if (!is_demo() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || (string)($_SERVER['QUERY_STRING'] ?? '') !== '') return false;
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    return (bool)preg_match('~/(index\.php)?$~', $path);
}

/** The free edition: fixed in this build, never read from settings. */
function edition(): string { return 'free'; }

/** Premium is unlocked (a private copy or a valid licence). Feature code asks onsightor_has() instead. */
function has_premium(): bool { return edition() !== 'free' || is_demo(); }   // the public demo shows Premium, read-only

/** May this install use a premium feature? One of Licence::FEATURES, e.g. onsightor_has('funnels'). */
function onsightor_has(string $feature): bool { return Licence::has($feature); }

/** How many websites ('sites'), accounts ('users'), shared links ('shared_links') or goals ('goals') this install may have; null = no limit. */
function onsightor_limit(string $what): ?int { return Licence::limit($what); }

/**
 * The yellow "Premium" label for a premium feature: shown while the feature is locked, and always in the public demo,
 * where every feature is unlocked for show and visitors should still see which parts are Premium.
 */
function premium_label(string $feature, bool $space = true): string
{
    return !onsightor_has($feature) || is_demo() ? ($space ? ' ' : '') . '<span class="prem-badge">Premium</span>' : '';
}

function is_installed(): bool
{
    return is_file(APP_ROOT . '/config/installed.lock') && is_file(APP_ROOT . '/config/config.php');
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Benchmark mode: 'benchmark' => true in config/config.php, for a spare test install only.
 * It lifts the tracking rate limit (load tests come from one address) and writes one line per web request to
 * storage/logs/bench.log: time, page, HTTP status, tracking result, milliseconds, peak memory in MB.
 */
function bench_on(): bool
{
    return (bool)config('benchmark', false);
}

function app_log(string $msg): void
{
    if (!is_dir(storage_dir('logs'))) @mkdir(storage_dir('logs'), 0750, true);
    @file_put_contents(storage_dir('logs/app.log'), gmdate('c') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}

require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Licence.php';
require_once __DIR__ . '/Geo/Mmdb.php';
require_once __DIR__ . '/Geo/Geo.php';
require_once __DIR__ . '/Tracking/UserAgent.php';
require_once __DIR__ . '/Tracking/Sources.php';
require_once __DIR__ . '/Tracking/MetaNet.php';
require_once __DIR__ . '/Tracking/Request.php';
require_once __DIR__ . '/Tracking/Collector.php';
require_once __DIR__ . '/Analytics/Range.php';
require_once __DIR__ . '/Analytics/Stats.php';
require_once __DIR__ . '/Analytics/SearchStats.php';
require_once __DIR__ . '/Analytics/Aggregator.php';
require_once __DIR__ . '/Favicons.php';
require_once __DIR__ . '/Recordings.php';
require_once __DIR__ . '/Gsc.php';
require_once __DIR__ . '/Ping.php';
require_once __DIR__ . '/Cloudflare.php';
require_once __DIR__ . '/Relay.php';
require_once __DIR__ . '/ReadKeys.php';
require_once __DIR__ . '/UpdateCheck.php';
require_once __DIR__ . '/Announcements.php';
require_once __DIR__ . '/ServerGuide.php';
require_once __DIR__ . '/Goals.php';
require_once __DIR__ . '/Annotations.php';
require_once __DIR__ . '/GeoUpdate.php';
require_once __DIR__ . '/Alerts.php';
require_once __DIR__ . '/Totp.php';
require_once __DIR__ . '/Security.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Users.php';
require_once __DIR__ . '/ShareLinks.php';
require_once __DIR__ . '/Money.php';
require_once __DIR__ . '/Updater.php';
require_once __DIR__ . '/Sites.php';
require_once __DIR__ . '/Maintenance.php';
require_once __DIR__ . '/Backup/Http.php';
require_once __DIR__ . '/Backup/Archive.php';
require_once __DIR__ . '/Backup/Dropbox.php';
require_once __DIR__ . '/Backup/S3.php';
require_once __DIR__ . '/Backup/Ftp.php';
require_once __DIR__ . '/Backup/CloudBackup.php';
require_once __DIR__ . '/Backup/Restore.php';
require_once __DIR__ . '/View.php';

set_exception_handler(function (Throwable $e) {
    app_log(get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) http_response_code(500);
    echo PHP_SAPI === 'cli' ? $e . "\n" : 'An internal error occurred. Details were written to storage/logs/app.log.';
});
