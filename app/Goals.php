<?php
declare(strict_types=1);

/**
 * Goals: an event (optionally with one property = value) or reaching a page (path, * = wildcard).
 * Completions are computed from collected events, so a new goal also works on past data
 * (as far back as the raw-data retention).
 *
 * Revenue (premium, onsightor_has('revenue_goals')): a completion's revenue is the amount the event carries
 * (Analytics.goal() in the tracker, or the server API), in the website's reporting currency; an event without an
 * amount counts the goal's fixed value, if it has one. Amounts in other currencies are summed apart (see Stats).
 */
final class Goals
{
    private static array $cache = [];

    public static function all(int $siteId, bool $activeOnly = false): array
    {
        $st = Db::get()->prepare('SELECT * FROM goals WHERE website_id = ?' . ($activeOnly ? ' AND paused = 0' : '') . ' ORDER BY name COLLATE NOCASE');
        $st->execute([$siteId]);
        return $st->fetchAll();
    }

    public static function get(int $id, int $siteId): ?array
    {
        $k = "$siteId:$id";
        if (!array_key_exists($k, self::$cache)) {
            $st = Db::get()->prepare('SELECT * FROM goals WHERE id = ? AND website_id = ?');
            $st->execute([$id, $siteId]);
            self::$cache[$k] = $st->fetch() ?: null;
        }
        return self::$cache[$k];
    }

    /**
     * @param string $value fixed revenue per completion in major units ('' = none); ignored without revenue goals
     * @return string|null error message
     */
    public static function create(int $siteId, string $name, string $type, string $match, string $propKey = '', string $propValue = '', string $value = '', ?string $currency = null): ?string
    {
        if (!self::canAdd()) return self::limitMessage();
        if ($type === 'event' && !self::eventGoals()) return self::eventMessage();
        $v = self::clean($siteId, $name, $type, $match, $propKey, $propValue, $value, $currency);
        if (is_string($v)) return $v;
        Db::get()->prepare('INSERT INTO goals(website_id, name, type, match, prop_key, prop_value, value, created_at) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$siteId, $v['name'], $v['type'], $v['match'], $v['prop_key'], $v['prop_value'], $v['value'], time()]);
        self::$cache = [];
        return null;
    }

    /**
     * The free edition has three page goals (URL goals). Goals made before that limit existed keep counting:
     * only adding new ones is limited.
     */
    public static function canAdd(): bool
    {
        $l = onsightor_limit('goals');
        return $l === null || (int)Db::get()->query('SELECT COUNT(*) FROM goals')->fetchColumn() < $l;
    }

    /** Event goals (signups, purchases, any custom event) are premium; page goals are in every edition. */
    public static function eventGoals(): bool
    {
        return onsightor_has('revenue_goals');
    }

    public static function limitMessage(): string
    {
        return 'The free version has three page goals. Delete one to make another, or activate a Premium licence in Settings for as many as you like.';
    }

    public static function eventMessage(): string
    {
        return 'Event goals are part of Onsightor Premium. The free version counts page goals, such as /thank-you.';
    }

    /** Changes a goal. A changed rule rebuilds its daily summaries (agg_ok = 0). */
    public static function update(int $id, int $siteId, string $name, string $type, string $match, string $propKey = '', string $propValue = '', string $value = ''): ?string
    {
        $g = self::get($id, $siteId);
        if (!$g) return 'That goal no longer exists.';
        if ($type === 'event' && $g['type'] !== 'event' && !self::eventGoals()) return self::eventMessage();
        $v = self::clean($siteId, $name, $type, $match, $propKey, $propValue, $value, null);
        if (is_string($v)) return $v;
        if (!onsightor_has('revenue_goals')) $v['value'] = $g['value'] === null ? null : (int)$g['value'];   // kept as it was
        $rule = [$g['type'], $g['match'], $g['prop_key'], $g['prop_value'], $g['value'] === null ? null : (int)$g['value']]
            !== [$v['type'], $v['match'], $v['prop_key'], $v['prop_value'], $v['value']];
        Db::get()->prepare('UPDATE goals SET name = ?, type = ?, match = ?, prop_key = ?, prop_value = ?, value = ?' . ($rule ? ', agg_ok = 0' : '') . ' WHERE id = ? AND website_id = ?')
            ->execute([$v['name'], $v['type'], $v['match'], $v['prop_key'], $v['prop_value'], $v['value'], $id, $siteId]);
        if ($rule) (new Aggregator())->dropGoal($siteId, $id);
        self::$cache = [];
        return null;
    }

    /** A paused goal stays with its history but leaves the Overview, the Telegram summaries and the visits log. */
    public static function setPaused(int $id, int $siteId, bool $paused): void
    {
        Db::get()->prepare('UPDATE goals SET paused = ? WHERE id = ? AND website_id = ?')->execute([$paused ? 1 : 0, $id, $siteId]);
        self::$cache = [];
    }

    /** @return array|string cleaned fields, or an error message */
    private static function clean(int $siteId, string $name, string $type, string $match, string $propKey, string $propValue, string $value, ?string $currency): array|string
    {
        $name = trim($name); $match = trim($match); $propKey = trim($propKey); $propValue = trim($propValue);
        if ($name === '' || mb_strlen($name) > 80) return 'Give the goal a name (max 80 characters).';
        if (!in_array($type, ['event', 'page'], true)) return 'Choose a goal type.';
        if ($match === '' || mb_strlen($match) > 300) return $type === 'page' ? 'Enter a page path, e.g. /thank-you' : 'Enter the event name, e.g. signup';
        if ($type === 'page') {
            if ($match[0] !== '/' && $match[0] !== '*') $match = '/' . $match;
            $propKey = $propValue = '';
        }
        if ($propKey !== '' && !preg_match('~^[\w.\- ]{1,40}$~u', $propKey)) return 'Property names may only contain letters, digits, spaces, dots, dashes and underscores.';
        $minor = null;
        if (onsightor_has('revenue_goals')) {
            $site = Sites::byId($siteId);
            $cur = Money::siteCurrency($site ?? []);
            if ($cur === null && ($c = Money::validCurrency($currency))) {   // the first revenue goal sets the website's currency
                Sites::setCurrency($siteId, $c);
                $cur = $c;
            }
            if (trim($value) !== '') {
                $minor = Money::toMinor($value, $cur ?? 'USD');
                if ($minor === false) return 'Enter the value as an amount, e.g. 49.90 (0 to ' . number_format(Money::MAX) . ').';
                if ($cur === null) { Sites::setCurrency($siteId, 'USD'); }
            }
        }
        return ['name' => $name, 'type' => $type, 'match' => $match, 'prop_key' => $propKey !== '' ? $propKey : null,
            'prop_value' => $propKey !== '' ? $propValue : null, 'value' => $minor];
    }

    /** Completions in the last 7 days for a rule being typed (goal manager). */
    public static function previewCount(int $siteId, string $type, string $match, string $propKey = '', string $propValue = ''): ?int
    {
        $match = trim($match);
        if ($match === '' || !in_array($type, ['event', 'page'], true)) return null;
        if ($type === 'page' && $match[0] !== '/' && $match[0] !== '*') $match = '/' . $match;
        [$c, $p] = self::condition(['type' => $type, 'match' => $match, 'prop_key' => $type === 'event' ? trim($propKey) : '', 'prop_value' => trim($propValue)]);
        $st = Db::get()->prepare("SELECT COUNT(*) FROM events WHERE website_id = ? AND ts >= ? AND $c");
        $st->execute([$siteId, time() - 7 * 86400, ...$p]);
        return (int)$st->fetchColumn();
    }

    /**
     * SQL for one completion's revenue in the reporting currency: the event's own amount when it is in that currency,
     * 0 when it is in another one, else the goal's fixed value. Columns of the events table, unqualified.
     */
    public static function revenueExpr(array $g, ?string $cur): array
    {
        return ['(CASE WHEN revenue IS NULL THEN ? WHEN currency = ? THEN revenue ELSE 0 END)', [(int)($g['value'] ?? 0), (string)$cur]];
    }

    public static function delete(int $id, int $siteId): void
    {
        Db::get()->prepare('DELETE FROM goals WHERE id = ? AND website_id = ?')->execute([$id, $siteId]);
        (new Aggregator())->dropGoal($siteId, $id);
        unset(self::$cache["$siteId:$id"]);
    }

    /** Convert a path with * wildcards to an SQLite GLOB pattern (other GLOB characters are literal). */
    public static function glob(string $pattern): string
    {
        return preg_replace_callback('~[\[\]?]~', fn($m) => '[' . $m[0] . ']', $pattern);
    }

    /** SQL condition on the events table that matches completions of this goal. */
    public static function condition(array $g): array
    {
        if ($g['type'] === 'page') {
            return ["name = 'pageview' AND path GLOB ?", [self::glob($g['match'])]];
        }
        $sql = 'name = ?'; $p = [$g['match']];
        if (!empty($g['prop_key'])) {
            $sql .= ' AND CAST(json_extract(props, ?) AS TEXT) = ?';
            $p[] = '$."' . str_replace('"', '', $g['prop_key']) . '"';
            $p[] = (string)$g['prop_value'];
        }
        return [$sql, $p];
    }

    /** Same rule as condition(), evaluated in PHP for one event row (visits log badges). */
    public static function matches(array $g, array $e): bool
    {
        if ($g['type'] === 'page') {
            if ($e['name'] !== 'pageview') return false;
            $re = '~^' . str_replace('\\*', '.*', preg_quote($g['match'], '~')) . '$~u';
            return (bool)preg_match($re, (string)$e['path']);
        }
        if ($e['name'] !== $g['match']) return false;
        if (empty($g['prop_key'])) return true;
        $props = json_decode((string)($e['props'] ?? ''), true) ?: [];
        if (!array_key_exists($g['prop_key'], $props)) return false;
        $v = $props[$g['prop_key']];
        $v = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
        return $v === (string)$g['prop_value'];
    }

    public static function describe(array $g): string
    {
        if ($g['type'] === 'page') return 'Visits page ' . $g['match'];
        return 'Event “' . $g['match'] . '”' . (!empty($g['prop_key']) ? ' where ' . $g['prop_key'] . ' = ' . $g['prop_value'] : '');
    }
}
