// Onsightor benchmark kit: load test for the tracking endpoint (c.php).
// Test installs only, with 'benchmark' => true in config/config.php (it lifts the per-address rate limit).
//
//   k6 run -e BASE=https://stats.example.com -e SITE=TRACKINGID bench/k6-collect.js
//   k6 run -e BASE=... -e SITE=... -e TEST=steady -e RATE=150 bench/k6-collect.js
//   k6 run -e BASE=... -e SITE=... -e TEST=spike  -e RATE=150 bench/k6-collect.js
//
// BASE  the address of the test install (the folder that holds c.php)
// SITE  the tracking ID that bench/generate.php printed (website "Benchmark site", bench.example.com)
// P95   stop the ramp when the slowest 5% take longer than this many ms (default 500; add your ping time if the server is far away)
// TEST  ramp (default): +STEP requests per second every STEPSEC seconds (default 25 every 120 s) up to MAX (500), to find the limit
//       steady: RATE requests per second for MINUTES (default 10);  spike: RATE for 2 minutes, then 3 x RATE for 30 seconds
//
// One "visit" here is one request: 80% pageviews, 15% engagement pings, 5% custom events, like real traffic.
// A request counts as saved only when Onsightor answers X-PA-Status: ok (the endpoint always answers 204).

import http from 'k6/http';
import { check } from 'k6';
import { Counter, Rate } from 'k6/metrics';

const BASE = (__ENV.BASE || '').replace(/\/+$/, '');
const SITE = __ENV.SITE || '';
if (!BASE || !SITE) throw new Error('Set BASE and SITE, for example: -e BASE=https://stats.example.com -e SITE=AbCdEf123456');
const TEST = __ENV.TEST || 'ramp';
const RATE = parseInt(__ENV.RATE || '100', 10);
const STEP = parseInt(__ENV.STEP || '25', 10);
const MAX = parseInt(__ENV.MAX || '500', 10);
const STEPSEC = parseInt(__ENV.STEPSEC || '120', 10);   // seconds per ramp step
const MINUTES = parseInt(__ENV.MINUTES || '10', 10);   // length of the steady test
const P95 = parseInt(__ENV.P95 || '500', 10);          // slowest 5% limit in ms; raise it when the server is far away (ping time counts too)

const saved = new Rate('saved');               // share of requests Onsightor saved (X-PA-Status: ok)
const notSaved = new Counter('not_saved');     // requests answered with anything else (rate_limited, error…)

function stages() {
  if (TEST === 'steady') return [{ target: RATE, duration: '30s' }, { target: RATE, duration: MINUTES + 'm' }];
  if (TEST === 'spike') return [{ target: RATE, duration: '30s' }, { target: RATE, duration: '2m' }, { target: RATE * 3, duration: '5s' }, { target: RATE * 3, duration: '30s' }, { target: RATE, duration: '5s' }, { target: RATE, duration: '1m' }];
  const s = [];
  for (let r = STEP; r <= MAX; r += STEP) { s.push({ target: r, duration: '10s' }); s.push({ target: r, duration: (STEPSEC - 10) + 's' }); }
  return s;
}

export const options = {
  discardResponseBodies: true,
  scenarios: {
    collect: { executor: 'ramping-arrival-rate', startRate: 1, timeUnit: '1s', stages: stages(), preAllocatedVUs: 50, maxVUs: 2000 },
  },
  thresholds: {
    // A ramp step "passes" while at least 99% of requests are saved and 95% answer within half a second.
    saved: [{ threshold: 'rate>0.99', abortOnFail: TEST === 'ramp', delayAbortEval: '30s' }],
    http_req_duration: [{ threshold: 'p(95)<' + P95, abortOnFail: TEST === 'ramp', delayAbortEval: '30s' }],
  },
  summaryTrendStats: ['avg', 'p(50)', 'p(95)', 'p(99)', 'max'],
};

const UAS = [
  'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
  'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
  'Mozilla/5.0 (Linux; Android 14; SM-S918B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
  'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
  'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
];
const REFS = ['', '', '', 'https://www.google.com/', 'https://www.google.com/', 'https://www.bing.com/', 'https://chatgpt.com/', 'https://l.facebook.com/', 'https://www.reddit.com/'];
const HOST = 'https://bench.example.com';

function hex(n) { let s = ''; for (let i = 0; i < n; i++) s += '0123456789abcdef'[Math.floor(Math.random() * 16)]; return s; }
function one(a) { return a[Math.floor(Math.random() * a.length)]; }
function page() { const r = Math.random(); return r < 0.3 ? '/' : r < 0.5 ? '/pricing' : '/blog/post-' + (1 + Math.floor(Math.random() * 600)); }

// Each virtual user keeps a browser ID and its last pageview, so pings and events refer to real pageviews.
let vid = null, ua = null, lastPv = null;

export default function () {
  if (!vid || Math.random() < 0.3) { vid = hex(24); ua = one(UAS); lastPv = null; }   // a new visitor now and then
  const r = Math.random();
  let body;
  if (r < 0.15 && lastPv) {
    body = { t: 'ping', pv: lastPv, e: 5 + Math.floor(Math.random() * 120), sd: one([25, 50, 75, 100]) };
  } else if (r < 0.20) {
    body = { t: 'ev', id: hex(20), n: one(['signup', 'newsletter_subscribed', 'Outbound Link']), p: { url: 'https://example.org/' }, u: HOST + page() };
  } else {
    const inside = lastPv !== null;                 // later pages of a visit come from the site itself
    lastPv = hex(20);
    body = { t: 'pv', id: lastPv, u: HOST + page(), r: inside ? HOST + '/' : one(REFS), ti: 'Benchmark page', w: one([390, 412, 1366, 1536, 1920]) };
  }
  body.s = SITE;
  body.v = vid;
  const res = http.post(BASE + '/c.php', JSON.stringify(body), { headers: { 'Content-Type': 'text/plain;charset=UTF-8', 'Origin': HOST, 'User-Agent': ua }, tags: { kind: body.t } });
  const ok = res.status === 204 && res.headers['X-Pa-Status'] === 'ok';
  saved.add(ok);
  if (!ok) notSaved.add(1, { status: String(res.headers['X-Pa-Status'] || res.status) });
  check(res, { 'answered 204': (x) => x.status === 204 });
}
