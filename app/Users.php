<?php
declare(strict_types=1);

/**
 * The free edition has one account, the owner, who sees every website and every setting.
 * Team members and roles are part of Onsightor Premium.
 */
final class Users
{
    public static function isOwner(?array $u): bool { return $u !== null; }
    public static function isManager(?array $u): bool { return $u !== null; }
    public static function canEdit(): bool { return !is_demo(); }
    /** null = every website. */
    public static function allowedSiteIds(?array $u): ?array { return null; }
    public static function audit(?array $u, string $what, string $detail = ''): void {}
    public static function purgeAudit(): int { return 0; }
}
