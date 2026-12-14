<?php
declare(strict_types=1);

/**
 * The free edition has no licence: every premium feature is off and the free limits apply.
 * Onsightor Premium is a separate package; nothing in the free edition unlocks it.
 */
final class Licence
{
    /** Premium features, named on the "part of Onsightor Premium" pages. */
    public const FEATURES = [
        'recordings'     => ['Session recordings', 'Watch real visits played back like a video: clicks, scrolling and page changes. Everything visitors type is hidden in their browser before anything is sent.'],
        'team'           => ['More users', 'Invite team members with their own sign-in and a role: admins who manage settings, and viewers who see only the websites you choose.'],
        'shared_links'   => ['Shared links', 'Give a client or partner a read-only dashboard for one website, with a password and an end date if you like.'],
        'revenue_goals'  => ['Revenue goals', 'As many goals as you like, event goals, and purchases with their value: see which sources, campaigns and pages bring in revenue.'],
        'funnels'        => ['Funnels', 'Follow visitors through a set of steps, such as pricing, signup and purchase, and see where they drop off.'],
        'cohorts'        => ['Cohorts', 'Group visitors by the week they first came and see how many come back in the weeks after: the clearest view of whether your site keeps its audience.'],
    ];

    /** Limits: [free, premium]. */
    public const LIMITS = ['sites' => [5, 25], 'users' => [1, 5], 'shared_links' => [1, null], 'goals' => [3, null]];

    public static function active(): bool { return false; }
    public static function has(string $feature): bool { return false; }
    public static function limit(string $what): ?int { return self::LIMITS[$what][0] ?? 0; }
    public static function key(): string { return ''; }
}
