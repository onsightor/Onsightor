<?php
/**
 * Server-side event API.
 *   POST /api.php
 *   Authorization: Bearer sk_...      (or header X-Api-Key: sk_...)
 *   Content-Type: application/json
 *   {"site_id":"...","event":"purchase","properties":{"value":49,"currency":"USD"},
 *    "url":"https://example.com/checkout","visitor":{"ip":"203.0.113.9","user_agent":"Mozilla/5.0 ..."},
 *    "event_id":"order-1234"}
 *
 * Conversions with revenue (Premium, revenue goals): add "revenue": 49.90, "currency": "USD" and "order_id": "A1001".
 * A repeated order_id for the same website is ignored. "visitor_id" (from Analytics.visitorId() in the browser) joins
 * the conversion to that visitor's latest visit; without it, the conversion counts with source "Server".
 * Requests that carry revenue must use HTTPS.
 */
declare(strict_types=1);
require __DIR__ . '/_boot.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');

function out(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, ['error' => 'POST required']);
if (!is_installed()) out(503, ['error' => 'not installed']);
$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > 32768) out(413, ['error' => 'payload too large (max 32 KB)']);

$raw = (string)file_get_contents('php://input', false, null, 0, 32769);
if (strlen($raw) > 32768) out(413, ['error' => 'payload too large (max 32 KB)']);
$d = json_decode($raw, true);
if (!is_array($d)) out(400, ['error' => 'invalid JSON']);

$site = Sites::bySiteId((string)($d['site_id'] ?? ''));
$key = '';
if (preg_match('~^Bearer\s+(\S+)$~i', $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), $m)) $key = $m[1];
$key = $key ?: (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
if (!$site || $key === '' || !hash_equals($site['api_key_hash'], hash('sha256', $key))) {
    usleep(200000);
    out(401, ['error' => 'invalid site_id or API key']);
}
if (!Db::rateLimit('api:' . $site['id'], 600, 60)) out(429, ['error' => 'rate limit: 600 requests per minute']);

$v = is_array($d['visitor'] ?? null) ? $d['visitor'] : [];
$hasMoney = isset($d['revenue']) || isset($d['order_id']);
$loopback = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if ($hasMoney && !Security::isHttps() && !$loopback) out(403, ['error' => 'HTTPS required for conversions with revenue']);
try {
    $status = (new Collector())->serverEvent(
        $site,
        (string)($d['event'] ?? ''),
        $d['properties'] ?? null,
        isset($d['url']) ? (string)$d['url'] : null,
        isset($v['ip']) ? (string)$v['ip'] : null,
        isset($v['user_agent']) ? (string)$v['user_agent'] : null,
        isset($d['event_id']) ? (string)$d['event_id'] : null,
        null,
        $d['revenue'] ?? null,
        $d['currency'] ?? null,
        $d['order_id'] ?? null,
        isset($d['visitor_id']) && is_string($d['visitor_id']) ? $d['visitor_id'] : null,
    );
} catch (Throwable $e) {
    app_log('api: ' . $e->getMessage());
    out(500, ['error' => 'internal error']);
}
if (str_starts_with($status, 'invalid')) out(422, ['error' => $status]);
out($status === 'duplicate' ? 200 : 202, ['status' => $status]);
