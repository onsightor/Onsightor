# Onsightor benchmark kit

Tools to measure Onsightor on your own server: how many visits it saves per second, how fast the dashboard is with
100 thousand, 1 million or 10 million pageviews, and how much memory each request uses.

**Use a spare test install only, never one with real data.** The generator adds a fake website with lots of fake
history, and benchmark mode lifts the protection against floods of visits.

## 1. Prepare a test install

1. Install Onsightor 1.0.33 or later on the server you want to test, in its own
   folder and address, for example `https://bench.yourdomain.com`. Use a new install, not your real one.
2. The `bench` folder comes with Onsightor 1.0.33 and later, next to `app` and `public`.
3. In `config/config.php`, add this line inside the list, and save:

   ```php
   'benchmark' => true,
   ```

   Onsightor then writes one line per request to `storage/logs/bench.log` (time, page, result, milliseconds, memory),
   and stops limiting visits per address (all test visits come from your computer's one address).
4. If the address goes through Cloudflare, turn the proxy off (grey cloud) for this test address, so you measure
   your server and not Cloudflare.

## 2. Fill it with fake history

On the server, in the Onsightor folder (SSH, or CloudPanel's terminal):

```sh
php bench/generate.php --i-am-sure --pageviews=100000
php bench/generate.php --i-am-sure --pageviews=1000000
php bench/generate.php --i-am-sure --pageviews=10000000
```

Each run adds a website "Benchmark site" (bench.example.com) with 12 months of realistic visits, then prints its
**tracking ID**. Note the times it prints. Approximate disk space: 45 MB per 100 thousand pageviews, about 4.5 GB for
10 million. Make sure the disk has room before the 10 million run. Options: `--days=90` for a shorter history,
`--skip-summaries` to leave the daily summaries for the cron job (slower first dashboard loads).

## 3. Dashboard speed

1. Clear the log: `php bench/summary.php --clear`
2. Open the dashboard, choose "Benchmark site", and open, in this order:
   - Overview: last 7 days, last 30 days, last 12 months
   - Pages, Sources and Countries for the last 30 days
   - One filtered view, for example one page plus one country
   Open each twice (first load, then the same page again).
3. Run `php bench/summary.php`. It shows, per page: number of loads, typical (p50) and slow (p95) time in
   milliseconds, and memory in MB.

Repeat for each website size (100 thousand, 1 million, 10 million).

## 4. Tracking load test (k6)

Install k6 on **your own computer** (not the server): https://grafana.com/docs/k6/latest/set-up/install-k6/

```sh
# 1. find the limit: +25 requests per second every 2 minutes, stops by itself when it is reached
k6 run --no-usage-report -e BASE=https://bench.yourdomain.com -e SITE=TRACKINGID bench/k6-collect.js

# 2. hold 80% of that limit for 10 minutes (here: limit 200, so 160)
k6 run --no-usage-report -e BASE=https://bench.yourdomain.com -e SITE=TRACKINGID -e TEST=steady -e RATE=160 bench/k6-collect.js

# 3. a short burst at 3 times that rate
k6 run --no-usage-report -e BASE=https://bench.yourdomain.com -e SITE=TRACKINGID -e TEST=spike -e RATE=160 bench/k6-collect.js
```

`BASE` is the address of the test install (the folder that contains `c.php`); `SITE` is the tracking ID printed by
the generator. In k6's summary, look at:

- `saved`: the share of requests Onsightor really saved. It must stay above 99%.
- `http_req_duration`: p(95) is the time 95% of requests stayed under.
- `http_reqs`: requests per second.

The ramp test stops on its own once fewer than 99% are saved or p(95) goes above 500 ms: the last rate it held is
the limit. During each test, watch the server's CPU and RAM (CloudPanel's graphs, or `htop` over SSH) and take a
screenshot at the busiest moment. `php bench/summary.php` on the server shows the same requests from Onsightor's side.

## 5. When you are done

Set `'benchmark' => true` back to false (or remove the line), or delete the test install.
