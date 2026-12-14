<?php
declare(strict_types=1);

/**
 * Shared links: a read-only dashboard for one website that opens without an account (public/share.php), for a
 * client, a partner or a public stats page. The owner or an admin picks which reports it shows and can add a
 * password and an end date. Only a hash of the link's token is stored, so the link is shown once, when it is made
 * or regenerated; a leaked database never exposes working links.
 *
 * Never on a shared link: the Visits log, visitor profiles, live visitors, recordings, Search Console keywords,
 * chart notes, and anything that changes something.
 * Free installs can have one shared link (onsightor_limit('shared_links')); premium has no limit. Over the limit
 * (after a licence ends) the oldest links keep working and the others show "This link is paused".
 */
final class ShareLinks
{
    /** Reports a link can show: key => [label, page, report key]. */
    public const REPORTS = [
        'overview'  => ['Overview', 'overview', null],
        'pages'     => ['Pages', 'report', 'pages'],
        'sources'   => ['Sources', 'report', 'sources'],
        'locations' => ['Countries', 'report', 'locations'],
        'devices'   => ['Devices', 'report', 'devices'],
        'goals'     => ['Goals', 'report', 'goals'],
    ];
    public const PASSWORD_TRIES = 5;   // a minute, per link
    public const CACHE_SECONDS = 300;

    public static function forSite(int $siteId): array
    {
        $st = Db::get()->prepare('SELECT * FROM share_links WHERE site_id = ? AND revoked_at IS NULL ORDER BY id');
        $st->execute([$siteId]);
        return $st->fetchAll();
    }

    public static function get(int $id): ?array
    {
        $st = Db::get()->prepare('SELECT * FROM share_links WHERE id = ? AND revoked_at IS NULL');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    public static function count(): int
    {
        return (int)Db::get()->query('SELECT COUNT(*) FROM share_links WHERE revoked_at IS NULL')->fetchColumn();
    }

    public static function canAdd(): bool
    {
        $l = onsightor_limit('shared_links');
        return $l === null || self::count() < $l;
    }

    public static function limitMessage(): string
    {
        return 'The free version has one shared link. Revoke it to make another, or activate a Premium licence in Settings for as many as you like.';
    }

    /** True when the link is over the limit: it still exists but shows "This link is paused". */
    public static function isPaused(array $link): bool
    {
        $l = onsightor_limit('shared_links');
        if ($l === null) return false;
        $st = Db::get()->prepare('SELECT COUNT(*) FROM share_links WHERE revoked_at IS NULL AND id < ?');
        $st->execute([(int)$link['id']]);
        return (int)$st->fetchColumn() >= $l;
    }

    /** The reports a link shows, in menu order. */
    public static function reports(array $link): array
    {
        $r = json_decode((string)$link['reports'], true);
        return array_values(array_filter(array_keys(self::REPORTS), fn($k) => is_array($r) && in_array($k, $r, true)));
    }

    /**
     * Makes a link and returns its URL (shown once).
     * @param string[] $reports keys of REPORTS
     */
    public static function create(array $me, int $siteId, string $label, array $reports, string $password, ?int $expiresAt): string
    {
        if (!Users::isManager($me)) throw new RuntimeException('Only the owner and admins can share reports.');
        if (!Sites::byId($siteId)) throw new RuntimeException('Unknown website.');
        if (!self::canAdd()) throw new RuntimeException(self::limitMessage());
        $reports = self::cleanReports($reports);
        self::checkPassword($password);
        if ($expiresAt !== null && $expiresAt <= time()) throw new RuntimeException('Choose an end date in the future.');
        $token = self::newToken();
        Db::get()->prepare('INSERT INTO share_links(site_id, token_hash, label, reports, password_hash, expires_at, created_by, created_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$siteId, hash('sha256', $token), mb_substr(trim($label), 0, 80), json_encode($reports),
                $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : null, $expiresAt, (int)$me['id'], time()]);
        Users::audit($me, 'share_create', self::describe(Sites::byId($siteId), $label));
        return self::url($token);
    }

    /** Changes what a link shows. An empty $password keeps the current one unless $removePassword. */
    public static function update(array $me, int $id, string $label, array $reports, string $password, bool $removePassword, ?int $expiresAt): void
    {
        $link = self::get($id);
        if (!$link || !Users::isManager($me)) throw new RuntimeException('That shared link no longer exists.');
        $reports = self::cleanReports($reports);
        $hash = $link['password_hash'];
        if ($removePassword) $hash = null;
        elseif ($password !== '') { self::checkPassword($password); $hash = password_hash($password, PASSWORD_DEFAULT); }
        Db::get()->prepare('UPDATE share_links SET label = ?, reports = ?, password_hash = ?, expires_at = ? WHERE id = ?')
            ->execute([mb_substr(trim($label), 0, 80), json_encode($reports), $hash, $expiresAt, $id]);
        self::clearCache($id);
        Users::audit($me, 'share_update', self::describe(Sites::byId((int)$link['site_id']), $label));
    }

    /** A new address for the link; the old one stops working at once. Returns the new URL (shown once). */
    public static function regenerate(array $me, int $id): string
    {
        $link = self::get($id);
        if (!$link || !Users::isManager($me)) throw new RuntimeException('That shared link no longer exists.');
        $token = self::newToken();
        Db::get()->prepare('UPDATE share_links SET token_hash = ? WHERE id = ?')->execute([hash('sha256', $token), $id]);
        self::clearCache($id);
        Users::audit($me, 'share_regenerate', self::describe(Sites::byId((int)$link['site_id']), (string)$link['label']));
        return self::url($token);
    }

    public static function revoke(array $me, int $id): void
    {
        $link = self::get($id);
        if (!$link || !Users::isManager($me)) return;
        Db::get()->prepare('UPDATE share_links SET revoked_at = ? WHERE id = ?')->execute([time(), $id]);
        self::clearCache($id);
        Users::audit($me, 'share_revoke', self::describe(Sites::byId((int)$link['site_id']), (string)$link['label']));
    }

    /** The link for a token, revoked ones excluded. */
    public static function byToken(string $token): ?array
    {
        if (!preg_match('~^[A-Za-z0-9_-]{40,60}$~', $token)) return null;
        $st = Db::get()->prepare('SELECT * FROM share_links WHERE token_hash = ? AND revoked_at IS NULL');
        $st->execute([hash('sha256', $token)]);
        return $st->fetch() ?: null;
    }

    public static function url(string $token): string
    {
        return rtrim((string)config('app_url', ''), '/') . '/share.php?t=' . $token;
    }

    public static function countView(int $id): void
    {
        if (is_demo()) return;   // the demo's database is read-only
        Db::get()->prepare('UPDATE share_links SET views = views + 1, last_viewed_at = ? WHERE id = ?')->execute([time(), $id]);
    }

    // ---- password: a signed cookie per link, valid while the password and the address stay the same

    public static function cookieName(array $link): string { return 'osl_' . (int)$link['id']; }

    public static function cookieValue(array $link): string
    {
        return hash_hmac('sha256', 'share|' . $link['id'] . '|' . $link['password_hash'] . '|' . $link['token_hash'], (string)config('secret', ''));
    }

    public static function unlocked(array $link): bool
    {
        if ($link['password_hash'] === null) return true;
        $c = $_COOKIE[self::cookieName($link)] ?? '';
        return is_string($c) && hash_equals(self::cookieValue($link), $c);
    }

    /** Checks a password typed on the link's page; null when it is right, otherwise the message to show. */
    public static function tryPassword(array $link, string $password): ?string
    {
        if (!Db::rateLimit('sharepw:' . (int)$link['id'], self::PASSWORD_TRIES, 60)) return 'Too many tries. Wait a minute, then try again.';
        return password_verify($password, (string)$link['password_hash']) ? null : 'That password is not right.';
    }

    // ---- report cache: a busy public link doesn't query SQLite on every view

    private static function cacheDir(): string { return storage_dir('cache/share'); }

    public static function cacheGet(int $id, string $key): ?string
    {
        $f = self::cacheDir() . '/' . $id . '-' . $key . '.html';
        return is_file($f) && filemtime($f) > time() - self::CACHE_SECONDS ? (string)file_get_contents($f) : null;
    }

    public static function cachePut(int $id, string $key, string $html): void
    {
        $d = self::cacheDir();
        if (!is_dir($d)) @mkdir($d, 0750, true);
        @file_put_contents($d . '/' . $id . '-' . $key . '.html', $html, LOCK_EX);
    }

    public static function clearCache(?int $id = null): int
    {
        $n = 0;
        foreach (glob(self::cacheDir() . '/' . ($id === null ? '*' : $id . '-*') . '.html') ?: [] as $f) {
            if ($id !== null || filemtime($f) < time() - self::CACHE_SECONDS) $n += (int)@unlink($f);
        }
        return $n;
    }

    private static function cleanReports(array $reports): array
    {
        $r = array_values(array_filter(array_keys(self::REPORTS), fn($k) => in_array($k, $reports, true)));
        if (!$r) throw new RuntimeException('Choose at least one report to share.');
        return $r;
    }

    private static function checkPassword(string $p): void
    {
        if ($p !== '' && strlen($p) < 6) throw new RuntimeException('Use a password of at least 6 characters, or none.');
    }

    private static function newToken(): string { return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='); }

    private static function describe(?array $site, string $label): string
    {
        return ($site['name'] ?? 'a website') . (trim($label) !== '' ? ' (' . trim($label) . ')' : '');
    }
}
