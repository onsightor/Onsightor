<?php
declare(strict_types=1);

/**
 * Google Search Console keywords (free Google API), pure PHP — no Google library needed.
 *
 * Auth: a Google Cloud *service account*. Its JSON key is stored in config/gsc-service-account.json
 * (private folder, never touched by updates). Add the service account's e-mail as a user
 * (Restricted is enough) on each Search Console property.
 *
 * Sync: first run back-fills up to 16 months, afterwards the last 5 days are re-fetched on every run
 * (Google finalises data with ~2–3 days delay). Data stays in SQLite, so history is kept beyond Google's limit.
 */
final class Gsc
{
    public const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const API = 'https://www.googleapis.com/webmasters/v3';
    public const KEY_FILE = '/config/gsc-service-account.json';
    private const ROW_LIMIT = 25000;

    /** @var callable|null fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string} — injectable for tests */
    public static $transport = null;

    public static function keyPath(): string { return APP_ROOT . self::KEY_FILE; }

    public static function credentials(): ?array
    {
        $f = self::keyPath();
        if (!is_file($f)) return null;
        $j = json_decode((string)file_get_contents($f), true);
        return is_array($j) && !empty($j['client_email']) && !empty($j['private_key']) ? $j : null;
    }

    /** The public demo shows made-up keywords without a key (and never syncs). */
    public static function configured(): bool { return is_demo() || self::credentials() !== null; }

    /** Validate and store an uploaded service-account key. Throws with a readable message. */
    public static function saveKey(string $json): string
    {
        $j = json_decode($json, true);
        if (!is_array($j) || ($j['type'] ?? '') !== 'service_account') throw new RuntimeException('This is not a Google service-account JSON key (expected "type": "service_account").');
        foreach (['client_email', 'private_key', 'token_uri'] as $k) if (empty($j[$k])) throw new RuntimeException("The key file is missing \"$k\".");
        if (!openssl_pkey_get_private($j['private_key'])) throw new RuntimeException('The private key in this file cannot be read.');
        if (!preg_match('~^https://oauth2\.googleapis\.com/~', $j['token_uri'])) throw new RuntimeException('Unexpected token_uri in the key file.');
        $keep = array_intersect_key($j, array_flip(['type', 'project_id', 'private_key_id', 'private_key', 'client_email', 'client_id', 'token_uri']));
        if (file_put_contents(self::keyPath(), json_encode($keep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException('Cannot write to config/ — check folder permissions.');
        }
        @chmod(self::keyPath(), 0600);
        Db::setSetting('gsc_token', '');
        return $j['client_email'];
    }

    public static function removeKey(): void
    {
        @unlink(self::keyPath());
        Db::setSetting('gsc_token', '');
    }

    public static function b64url(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

    /** Signed JWT assertion (RS256) for the OAuth token exchange. */
    public static function assertion(array $cred, int $now): string
    {
        $head = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $cred['private_key_id'] ?? null]));
        $claims = self::b64url(json_encode(['iss' => $cred['client_email'], 'scope' => self::SCOPE, 'aud' => $cred['token_uri'],
            'iat' => $now, 'exp' => $now + 3600]));
        $sig = '';
        if (!openssl_sign($head . '.' . $claims, $sig, $cred['private_key'], OPENSSL_ALGO_SHA256)) throw new RuntimeException('Could not sign the Google token request.');
        return $head . '.' . $claims . '.' . self::b64url($sig);
    }

    private static function http(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if (self::$transport) return (self::$transport)($method, $url, $headers, $body);
        if (!function_exists('curl_init')) throw new RuntimeException('The PHP curl extension is needed to talk to Google.');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new RuntimeException('Could not reach Google: ' . $err);
        return [$code, (string)$res];
    }

    private static function googleError(int $code, string $body): string
    {
        $j = json_decode($body, true);
        $msg = $j['error']['message'] ?? ($j['error_description'] ?? ($j['error'] ?? substr($body, 0, 200)));
        if (is_array($msg)) $msg = json_encode($msg);
        if ($code === 403) $msg .= ' — add the service-account e-mail as a user of this property in Search Console, and enable the "Google Search Console API" in your Google Cloud project.';
        return "Google answered $code: $msg";
    }

    public static function token(): string
    {
        $cached = json_decode((string)Db::setting('gsc_token', ''), true);
        if (is_array($cached) && ($cached['exp'] ?? 0) > time() + 120) return $cached['token'];
        $cred = self::credentials() ?? throw new RuntimeException('Search Console is not connected (no service-account key).');
        [$code, $body] = self::http('POST', $cred['token_uri'], ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => self::assertion($cred, time())]));
        $j = json_decode($body, true);
        if ($code !== 200 || empty($j['access_token'])) throw new RuntimeException(self::googleError($code, $body));
        Db::setSetting('gsc_token', json_encode(['token' => $j['access_token'], 'exp' => time() + (int)($j['expires_in'] ?? 3600)]));
        return $j['access_token'];
    }

    private static function api(string $method, string $path, ?array $payload = null): array
    {
        $headers = ['Authorization: Bearer ' . self::token(), 'Accept: application/json'];
        if ($payload !== null) $headers[] = 'Content-Type: application/json';
        [$code, $body] = self::http($method, self::API . $path, $headers, $payload !== null ? json_encode($payload) : null);
        if ($code !== 200) throw new RuntimeException(self::googleError($code, $body));
        return json_decode($body, true) ?: [];
    }

    /** Properties the service account can read. @return array<int,array{siteUrl:string,permissionLevel:string}> */
    public static function properties(): array
    {
        $r = self::api('GET', '/sites');
        $out = array_values(array_filter($r['siteEntry'] ?? [], fn($s) => ($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser'));
        usort($out, fn($a, $b) => strcmp($a['siteUrl'], $b['siteUrl']));
        return $out;
    }

    /** Best matching property for a domain: domain property first, then https://(www.)domain/ */
    public static function guessProperty(string $domain, array $props): ?string
    {
        $urls = array_column($props, 'siteUrl');
        foreach (['sc-domain:' . $domain, 'https://' . $domain . '/', 'https://www.' . $domain . '/', 'http://' . $domain . '/', 'http://www.' . $domain . '/'] as $c) {
            if (in_array($c, $urls, true)) return $c;
        }
        return null;
    }

    public static function query(string $property, string $from, string $to, array $dimensions, int $startRow = 0): array
    {
        return self::api('POST', '/sites/' . rawurlencode($property) . '/searchAnalytics/query', [
            'startDate' => $from, 'endDate' => $to, 'dimensions' => $dimensions, 'type' => 'web',
            'rowLimit' => self::ROW_LIMIT, 'startRow' => $startRow, 'dataState' => 'all',
        ])['rows'] ?? [];
    }

    private static function pathOf(string $url): string
    {
        $p = parse_url($url, PHP_URL_PATH) ?: '/';
        return Collector::buildPath($p, [], '');
    }

    /**
     * Sync one website. Returns number of keyword rows stored.
     * $maxDays limits the first back-fill (Google keeps ~16 months).
     */
    public static function syncSite(array $site, int $maxDays = 480, ?int $now = null): int
    {
        $prop = (string)($site['gsc_property'] ?? '');
        if ($prop === '') return 0;
        $now ??= time();
        $tz = new DateTimeZone('America/Los_Angeles');               // Search Console days are Pacific time
        $today = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
        $end = $today->modify('-1 day');
        $start = !empty($site['gsc_synced_until'])
            ? min((new DateTimeImmutable($site['gsc_synced_until'], $tz))->modify('-4 days'), $end)   // re-fetch recent days
            : $today->modify('-' . $maxDays . ' days');
        $alpha3 = require APP_ROOT . '/app/Geo/alpha3.php';
        $db = Db::get();
        $total = 0;
        try {
            for ($chunkStart = $start; $chunkStart <= $end; $chunkStart = $chunkStart->modify('+7 days')) {
                $chunkEnd = min($chunkStart->modify('+6 days'), $end);
                $a = $chunkStart->format('Y-m-d'); $b = $chunkEnd->format('Y-m-d');
                $daily = self::query($prop, $a, $b, ['date']);
                $rows = [];
                for ($start2 = 0; ; $start2 += self::ROW_LIMIT) {
                    $page = self::query($prop, $a, $b, ['date', 'query', 'page', 'country', 'device'], $start2);
                    array_push($rows, ...$page);
                    if (count($page) < self::ROW_LIMIT || $start2 > 2_000_000) break;
                }
                $db->exec('BEGIN IMMEDIATE');
                $db->prepare('DELETE FROM gsc_rows WHERE website_id = ? AND day >= ? AND day <= ?')->execute([$site['id'], $a, $b]);
                $db->prepare('DELETE FROM gsc_daily WHERE website_id = ? AND day >= ? AND day <= ?')->execute([$site['id'], $a, $b]);
                $insD = $db->prepare('INSERT OR REPLACE INTO gsc_daily(website_id, day, clicks, impressions, pos_sum) VALUES(?,?,?,?,?)');
                foreach ($daily as $r) {
                    $insD->execute([$site['id'], $r['keys'][0], (int)$r['clicks'], (int)$r['impressions'], (float)$r['position'] * (int)$r['impressions']]);
                }
                $ins = $db->prepare('INSERT INTO gsc_rows(website_id, day, query, page, country, device, clicks, impressions, pos_sum) VALUES(?,?,?,?,?,?,?,?,?)');
                foreach ($rows as $r) {
                    [$day, $q, $url, $c3, $dev] = $r['keys'] + [null, null, null, null, null];
                    $ins->execute([$site['id'], $day, mb_substr((string)$q, 0, 300), self::pathOf((string)$url),
                        $alpha3[strtolower((string)$c3)] ?? null, $dev ? strtolower((string)$dev) : null,
                        (int)$r['clicks'], (int)$r['impressions'], (float)$r['position'] * (int)$r['impressions']]);
                }
                $db->exec('COMMIT');
                $total += count($rows);
                $db->prepare('UPDATE websites SET gsc_synced_until = ? WHERE id = ?')->execute([$b, $site['id']]);
            }
            $db->prepare('UPDATE websites SET gsc_synced_at = ?, gsc_error = NULL WHERE id = ?')->execute([$now, $site['id']]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->exec('ROLLBACK');
            $db->prepare('UPDATE websites SET gsc_synced_at = ?, gsc_error = ? WHERE id = ?')->execute([$now, mb_substr($e->getMessage(), 0, 500), $site['id']]);
            app_log('GSC sync ' . $site['domain'] . ': ' . $e->getMessage());
            throw $e;
        }
        return $total;
    }

    /** Sync every website that has a property. Never throws; returns log lines. */
    public static function syncAll(): array
    {
        if (is_demo() || !self::configured()) return [];
        $log = [];
        foreach (Sites::all() as $s) {
            if (empty($s['gsc_property'])) continue;
            try { $log[] = 'GSC ' . $s['domain'] . ': ' . self::syncSite($s) . ' rows'; }
            catch (Throwable $e) { $log[] = 'GSC ' . $s['domain'] . ' failed: ' . $e->getMessage(); }
        }
        return $log;
    }

    public static function dueLazy(array $site): bool
    {
        return !is_demo() && self::configured() && !empty($site['gsc_property']) && (int)($site['gsc_synced_at'] ?? 0) < time() - 6 * 3600;
    }
}
