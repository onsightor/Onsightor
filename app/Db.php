<?php
declare(strict_types=1);

final class Db
{
    private static ?PDO $pdo = null;
    public const SCHEMA_VERSION = 13;

    public static function connect(string $path, bool $readOnly = false): PDO
    {
        $opts = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        if ($readOnly) $opts[PDO::SQLITE_ATTR_OPEN_FLAGS] = PDO::SQLITE_OPEN_READONLY;
        $pdo = new PDO('sqlite:' . $path, null, null, $opts);
        if ($readOnly) {   // the demo: the database itself refuses every write
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA query_only = ON');
            return $pdo;
        }
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA temp_store = MEMORY');
        return $pdo;
    }

    public static function get(): PDO
    {
        if (self::$pdo === null) {
            // Demo web requests open the database read-only; the seeder and live generator (CLI) may write.
            $ro = is_demo() && PHP_SAPI !== 'cli';
            self::$pdo = self::connect(config('db_path'), $ro);
            // Apply pending migrations automatically (e.g. right after an update was installed).
            if (!$ro && (int)self::$pdo->query('PRAGMA user_version')->fetchColumn() < self::SCHEMA_VERSION) self::migrate(self::$pdo);
        }
        return self::$pdo;
    }

    public static function set(PDO $pdo): void { self::$pdo = $pdo; self::$settingsCache = []; }

    /** Close the connection (before a restore replaces the database file). */
    public static function close(): void
    {
        if (self::$pdo !== null) { try { self::$pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)'); } catch (Throwable) {} }
        self::$pdo = null;
        self::$settingsCache = [];
    }

    /** Apply schema / migrations. Safe to run repeatedly. */
    public static function migrate(PDO $pdo): void
    {
        $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($v < 1) {
            $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));
            $pdo->exec('PRAGMA user_version = 1');
        }
        if ($v < 2) {   // v1.2: two-factor sign-in, last sign-in
            $cols = array_column($pdo->query('PRAGMA table_info(admin_users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach (['totp_secret TEXT', 'totp_last INTEGER NOT NULL DEFAULT 0', 'recovery_codes TEXT', 'last_login_at INTEGER'] as $def) {
                if (!in_array(strtok($def, ' '), $cols, true)) $pdo->exec('ALTER TABLE admin_users ADD COLUMN ' . $def);
            }
            $pdo->exec('PRAGMA user_version = 2');
        }
        if ($v < 3) {   // v1.3: Google Search Console keywords
            $cols = array_column($pdo->query('PRAGMA table_info(websites)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach (['gsc_property TEXT', 'gsc_synced_at INTEGER', 'gsc_error TEXT', 'gsc_synced_until TEXT'] as $def) {
                if (!in_array(strtok($def, ' '), $cols, true)) $pdo->exec('ALTER TABLE websites ADD COLUMN ' . $def);
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS gsc_rows (
                id INTEGER PRIMARY KEY,
                website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
                day TEXT NOT NULL,              -- YYYY-MM-DD (Search Console reports in Pacific time)
                query TEXT NOT NULL,
                page TEXT NOT NULL,             -- path, like events.path
                country TEXT,                   -- ISO alpha-2
                device TEXT,                    -- desktop | mobile | tablet
                clicks INTEGER NOT NULL,
                impressions INTEGER NOT NULL,
                pos_sum REAL NOT NULL           -- position × impressions (for weighted averages)
            )");
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_gsc_site_day ON gsc_rows(website_id, day)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_gsc_site_query ON gsc_rows(website_id, query)');
            // Daily totals straight from Google (include anonymised queries, so they are higher than the sum of rows)
            $pdo->exec("CREATE TABLE IF NOT EXISTS gsc_daily (
                website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
                day TEXT NOT NULL,
                clicks INTEGER NOT NULL,
                impressions INTEGER NOT NULL,
                pos_sum REAL NOT NULL,
                PRIMARY KEY (website_id, day)
            )");
            $pdo->exec('PRAGMA user_version = 3');
        }
        if ($v < 4) {   // v1.4: goals, chart notes, alerts
            $pdo->exec("CREATE TABLE IF NOT EXISTS goals (
                id INTEGER PRIMARY KEY,
                website_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
                name TEXT NOT NULL,
                type TEXT NOT NULL,             -- event | page
                match TEXT NOT NULL,            -- event name, or page path (* = wildcard)
                prop_key TEXT, prop_value TEXT, -- optional property condition for event goals
                created_at INTEGER NOT NULL
            )");
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_goals_site ON goals(website_id)');
            $pdo->exec("CREATE TABLE IF NOT EXISTS annotations (
                id INTEGER PRIMARY KEY,
                website_id INTEGER,             -- NULL = shown on every website
                day TEXT NOT NULL,              -- YYYY-MM-DD
                text TEXT NOT NULL,
                created_at INTEGER NOT NULL
            )");
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_annotations_day ON annotations(day)');
            $cols = array_column($pdo->query('PRAGMA table_info(websites)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach (['alert_hours INTEGER', 'alert_sent_at INTEGER'] as $def) {
                if (!in_array(strtok($def, ' '), $cols, true)) $pdo->exec('ALTER TABLE websites ADD COLUMN ' . $def);
            }
            $pdo->exec('PRAGMA user_version = 4');
        }
        if ($v < 5) {   // v1.5.1: visit-level OS/city/screen, daily summaries
            $cols = array_column($pdo->query('PRAGMA table_info(sessions)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach (['os TEXT', 'city TEXT', 'screen_w INTEGER'] as $def) {
                if (!in_array(strtok($def, ' '), $cols, true)) $pdo->exec('ALTER TABLE sessions ADD COLUMN ' . $def);
            }
            // Back-fill from each visit's first pageview
            $pdo->exec("UPDATE sessions SET
                os = (SELECT e.os FROM events e WHERE e.session_id = sessions.session_id AND e.os IS NOT NULL ORDER BY e.ts LIMIT 1),
                city = (SELECT e.city FROM events e WHERE e.session_id = sessions.session_id AND e.city IS NOT NULL ORDER BY e.ts LIMIT 1),
                screen_w = (SELECT e.screen_w FROM events e WHERE e.session_id = sessions.session_id AND e.screen_w IS NOT NULL ORDER BY e.ts LIMIT 1)
                WHERE os IS NULL");
            $wcols = array_column($pdo->query('PRAGMA table_info(websites)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach (['agg_tz TEXT', 'agg_from TEXT', 'agg_to TEXT', 'favicon TEXT', 'favicon_at INTEGER'] as $def) {
                if (!in_array(strtok($def, ' '), $wcols, true)) $pdo->exec('ALTER TABLE websites ADD COLUMN ' . $def);
            }
            $gcols = array_column($pdo->query('PRAGMA table_info(goals)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            if (!in_array('agg_ok', $gcols, true)) $pdo->exec('ALTER TABLE goals ADD COLUMN agg_ok INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('CREATE TABLE IF NOT EXISTS agg_totals (
                website_id INTEGER NOT NULL, day TEXT NOT NULL,
                visitors INTEGER NOT NULL, pageviews INTEGER NOT NULL, sessions INTEGER NOT NULL, bounces INTEGER NOT NULL,
                pv_sum INTEGER NOT NULL, duration_sum INTEGER NOT NULL, s25 INTEGER NOT NULL, s50 INTEGER NOT NULL, s75 INTEGER NOT NULL, s100 INTEGER NOT NULL,
                PRIMARY KEY (website_id, day))');
            $pdo->exec('CREATE TABLE IF NOT EXISTS agg_dims (
                website_id INTEGER NOT NULL, day TEXT NOT NULL, dim TEXT NOT NULL, label TEXT,
                sessions INTEGER NOT NULL DEFAULT 0, visitors INTEGER NOT NULL DEFAULT 0, actions INTEGER NOT NULL DEFAULT 0,
                bounces INTEGER NOT NULL DEFAULT 0, duration_sum INTEGER NOT NULL DEFAULT 0, pv_sum INTEGER NOT NULL DEFAULT 0,
                pageviews INTEGER NOT NULL DEFAULT 0, unique_pv INTEGER NOT NULL DEFAULT 0, scroll_sum INTEGER NOT NULL DEFAULT 0,
                engaged_sum INTEGER NOT NULL DEFAULT 0, events INTEGER NOT NULL DEFAULT 0)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_agg_dims ON agg_dims(website_id, dim, day)');
            $pdo->exec('CREATE TABLE IF NOT EXISTS agg_goals (
                website_id INTEGER NOT NULL, day TEXT NOT NULL, goal_id INTEGER NOT NULL,
                completions INTEGER NOT NULL, conversions INTEGER NOT NULL, visitors INTEGER NOT NULL,
                PRIMARY KEY (website_id, goal_id, day))');
            $pdo->exec('CREATE TABLE IF NOT EXISTS agg_goal_dims (
                website_id INTEGER NOT NULL, day TEXT NOT NULL, goal_id INTEGER NOT NULL, dim TEXT NOT NULL, label TEXT, conversions INTEGER NOT NULL)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_agg_goal_dims ON agg_goal_dims(website_id, goal_id, dim, day)');
            $pdo->exec('PRAGMA user_version = 5');
        }
        if ($v < 6) {   // v1.5.3: cached icons of referring sites
            $pdo->exec('CREATE TABLE IF NOT EXISTS icon_cache (domain TEXT PRIMARY KEY, file TEXT, fetched_at INTEGER NOT NULL)');
            $pdo->exec('PRAGMA user_version = 6');
        }
        if ($v < 7) {   // v1.8.0: session recordings
            $pdo->exec('CREATE TABLE IF NOT EXISTS recordings (
                id INTEGER PRIMARY KEY, rid TEXT NOT NULL UNIQUE, website_id INTEGER NOT NULL, session_id TEXT, visitor_id TEXT NOT NULL,
                pv_id TEXT, path TEXT, started_at INTEGER NOT NULL, last_at INTEGER NOT NULL, first_ts INTEGER, last_ts INTEGER,
                duration INTEGER NOT NULL DEFAULT 0, bytes INTEGER NOT NULL DEFAULT 0, events INTEGER NOT NULL DEFAULT 0, file TEXT NOT NULL)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_rec_session ON recordings(session_id)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_rec_site ON recordings(website_id, started_at)');
            $wcols = array_column($pdo->query('PRAGMA table_info(websites)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach (['rec_enabled INTEGER NOT NULL DEFAULT 0', 'rec_sample INTEGER NOT NULL DEFAULT 10', 'rec_pages TEXT', 'rec_max_min INTEGER NOT NULL DEFAULT 10'] as $def) {
                if (!in_array(strtok($def, ' '), $wcols, true)) $pdo->exec('ALTER TABLE websites ADD COLUMN ' . $def);
            }
            $pdo->exec('PRAGMA user_version = 7');
        }
        if ($v < 8) {   // v1.8.2: how each visit arrived (referrer diagnostics)
            $scols = array_column($pdo->query('PRAGMA table_info(sessions)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            if (!in_array('ref_kind', $scols, true)) $pdo->exec('ALTER TABLE sessions ADD COLUMN ref_kind TEXT');
            $pdo->exec('PRAGMA user_version = 8');
        }
        if ($v < 9) {   // v1.9.57: site search terms; email reports
            $ecols = array_column($pdo->query('PRAGMA table_info(events)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            if (!in_array('search_term', $ecols, true)) $pdo->exec('ALTER TABLE events ADD COLUMN search_term TEXT');
            if (!in_array('search_results', $ecols, true)) $pdo->exec('ALTER TABLE events ADD COLUMN search_results INTEGER');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_ev_search ON events(website_id, ts) WHERE search_term IS NOT NULL');
            $wcols = array_column($pdo->query('PRAGMA table_info(websites)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            if (!in_array('search_params', $wcols, true)) $pdo->exec('ALTER TABLE websites ADD COLUMN search_params TEXT');
            $pdo->exec('PRAGMA user_version = 9');
        }
        if ($v < 10) {   // Premium licence (one row): see Licence
            $pdo->exec('CREATE TABLE IF NOT EXISTS licence (
                id            INTEGER PRIMARY KEY CHECK (id = 1),
                licence_key   TEXT NOT NULL,
                payload       TEXT NOT NULL,      -- signed JSON: plan, max_sites, max_users, domains, expires_at, features
                signature     TEXT NOT NULL,      -- Ed25519 signature of payload, base64
                activated_at  INTEGER NOT NULL,
                last_check_at INTEGER             -- last update check that sent the licence key
            )');
            $pdo->exec('PRAGMA user_version = 10');
        }
        if ($v < 11) {   // More users: roles, websites per viewer, invites, audit log (see Users)
            $cols = array_column($pdo->query('PRAGMA table_info(admin_users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
            foreach (["role TEXT NOT NULL DEFAULT 'viewer'", 'name TEXT', 'disabled_at INTEGER'] as $def) {
                if (!in_array(strtok($def, ' '), $cols, true)) $pdo->exec('ALTER TABLE admin_users ADD COLUMN ' . $def);
            }
            // The account the installer made is the owner; any other existing account keeps full access as an admin.
            $pdo->exec("UPDATE admin_users SET role = CASE WHEN id = (SELECT MIN(id) FROM admin_users) THEN 'owner' ELSE 'admin' END");
            $pdo->exec('CREATE TABLE IF NOT EXISTS user_sites (
                user_id INTEGER NOT NULL REFERENCES admin_users(id) ON DELETE CASCADE,
                site_id INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
                PRIMARY KEY (user_id, site_id)
            )');
            $pdo->exec('CREATE TABLE IF NOT EXISTS invites (
                id          INTEGER PRIMARY KEY,
                label       TEXT NOT NULL DEFAULT \'\',   -- who it is for, as the inviter wrote it
                role        TEXT NOT NULL,                -- admin | viewer
                site_ids    TEXT,                         -- JSON list, viewers only
                token_hash  TEXT NOT NULL UNIQUE,         -- sha256 of the link token
                created_by  INTEGER NOT NULL,
                created_at  INTEGER NOT NULL,
                expires_at  INTEGER NOT NULL,
                used_at     INTEGER
            )');
            $pdo->exec('CREATE TABLE IF NOT EXISTS audit_log (
                id INTEGER PRIMARY KEY, user_id INTEGER, username TEXT, action TEXT NOT NULL, target TEXT, created_at INTEGER NOT NULL
            )');
            $pdo->exec('PRAGMA user_version = 11');
        }
        if ($v < 12) {   // Shared links: a read-only dashboard for one website (see ShareLinks)
            $pdo->exec('CREATE TABLE IF NOT EXISTS share_links (
                id             INTEGER PRIMARY KEY,
                site_id        INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
                token_hash     TEXT NOT NULL UNIQUE,   -- sha256 of a 32-byte random token
                label          TEXT,                   -- e.g. "Client: Acme"
                reports        TEXT NOT NULL,          -- JSON list: overview, pages, sources, locations, devices, goals
                max_range_days INTEGER NOT NULL DEFAULT 365,
                password_hash  TEXT,                   -- password_hash(), optional
                expires_at     INTEGER,                -- Unix seconds; NULL = no end date
                created_by     INTEGER NOT NULL,
                created_at     INTEGER NOT NULL,
                views          INTEGER NOT NULL DEFAULT 0,
                last_viewed_at INTEGER,
                revoked_at     INTEGER
            )');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_share_site ON share_links(site_id)');
            $pdo->exec('PRAGMA user_version = 12');
        }
        if ($v < 13) {   // Revenue goals (see Money, Goals) and funnels (see Funnels)
            $cols = fn(string $t) => array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), 'name');
            $add = function (string $t, array $defs) use ($pdo, $cols) {
                $have = $cols($t);
                foreach ($defs as $def) if (!in_array(strtok($def, ' '), $have, true)) $pdo->exec("ALTER TABLE $t ADD COLUMN $def");
            };
            // A conversion's money: minor units (cents) with its currency; order_id makes a repeated order count once.
            $add('events', ['revenue INTEGER', 'currency TEXT', 'order_id TEXT']);
            $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_events_order ON events(website_id, order_id) WHERE order_id IS NOT NULL');
            $add('goals', ['value INTEGER', 'paused INTEGER NOT NULL DEFAULT 0']);   // value: fixed revenue per completion, minor units
            $add('websites', ['currency TEXT']);                                      // reporting currency, set with the first revenue goal
            $add('agg_goals', ['revenue INTEGER NOT NULL DEFAULT 0']);
            $add('agg_goal_dims', ['revenue INTEGER NOT NULL DEFAULT 0']);
            $pdo->exec('UPDATE goals SET agg_ok = 0');   // summaries gain revenue and the devices breakdown: rebuild them
            $pdo->exec("CREATE TABLE IF NOT EXISTS funnels (
                id           INTEGER PRIMARY KEY,
                website_id   INTEGER NOT NULL REFERENCES websites(id) ON DELETE CASCADE,
                name         TEXT NOT NULL,
                count_by     TEXT NOT NULL DEFAULT 'visit',   -- visit only for now
                window_hours INTEGER NOT NULL DEFAULT 24,     -- for a later count_by = visitor
                version      INTEGER NOT NULL DEFAULT 1,      -- bumped when the steps change
                built_from   TEXT,                            -- days built into funnel_daily (site's local dates)
                built_to     TEXT,
                target_from  TEXT,                            -- the back-fill goes back to this day (90 days)
                built_tz     TEXT,                            -- time zone the days were built in
                created_at   INTEGER NOT NULL
            )");
            $pdo->exec('CREATE INDEX IF NOT EXISTS ix_funnels_site ON funnels(website_id)');
            $pdo->exec("CREATE TABLE IF NOT EXISTS funnel_steps (
                funnel_id   INTEGER NOT NULL REFERENCES funnels(id) ON DELETE CASCADE,
                position    INTEGER NOT NULL,                 -- 1..10
                name        TEXT NOT NULL,
                type        TEXT NOT NULL,                    -- url | event | goal
                match_type  TEXT,                             -- exact | starts_with | contains (url)
                match_value TEXT NOT NULL,                    -- path, event name, or goal id
                PRIMARY KEY (funnel_id, position)
            )");
            $pdo->exec("CREATE TABLE IF NOT EXISTS funnel_daily (
                funnel_id INTEGER NOT NULL,
                version   INTEGER NOT NULL,
                day       TEXT NOT NULL,
                segment   TEXT NOT NULL DEFAULT '',           -- '' or e.g. 'source:Google'
                step      INTEGER NOT NULL,
                reached   INTEGER NOT NULL,
                secs_sum  INTEGER NOT NULL DEFAULT 0,         -- time to the next step, for the visits that made it
                secs_n    INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (funnel_id, version, day, segment, step)
            )");
            $pdo->exec('PRAGMA user_version = 13');
        }
        // Future migrations: if ($v < 14) { ...; PRAGMA user_version = 14 }
    }

    private static array $settingsCache = [];

    public static function setting(string $key, ?string $default = null): ?string
    {
        $cache = &self::$settingsCache;
        if (!array_key_exists($key, $cache)) {
            $st = self::get()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
            $st->execute([$key]);
            $val = $st->fetchColumn();
            $cache[$key] = $val === false ? null : (string)$val;
        }
        return $cache[$key] ?? $default;
    }

    public static function setSetting(string $key, string $value): void
    {
        self::get()->prepare('INSERT INTO settings(setting_key, setting_value) VALUES(?, ?)
            ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value')
            ->execute([$key, $value]);
        self::$settingsCache[$key] = $value;
    }

    /** Fixed-window rate limiter. Returns true when the request is allowed. */
    public static function rateLimit(string $key, int $max, int $window): bool
    {
        $win = intdiv(time(), $window);
        $pdo = self::get();
        $pdo->prepare('INSERT INTO rate_limits(k, win, n) VALUES(?, ?, 1)
            ON CONFLICT(k) DO UPDATE SET n = CASE WHEN win = excluded.win THEN n + 1 ELSE 1 END, win = excluded.win')
            ->execute([$key, $win]);
        $st = $pdo->prepare('SELECT n FROM rate_limits WHERE k = ?');
        $st->execute([$key]);
        return (int)$st->fetchColumn() <= $max;
    }
}
