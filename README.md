# phlix-plugin-omdb

[![tests](https://github.com/detain/phlix-plugin-omdb/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-omdb/actions/workflows/test.yml)

> OMDb metadata provider for [Phlix](https://github.com/detain/phlix-server) — IMDb and Rotten Tomatoes ratings for movies and TV.

Queries the [OMDb API](https://www.omdbapi.com/) to enrich Phlix media items with
IMDb ID and IMDb / Rotten Tomatoes ratings. Ratings are returned under the valid
`metadata_ratings.source` ENUM values (`imdb`, `rt`); OMDb's Metacritic rating is
read but deliberately dropped — the ENUM has no member for it. The host resolver
owns writing ratings and Phlix's rating aggregation.

## Features

- **IMDb ID resolution** — search by title (with an optional release-year hint) to resolve the canonical IMDb ID. OMDb paginates its search results and this plugin reads page 1 only, so the returned list is a first-page shortlist (~10-20 entries), not the complete match set — a common title can have many more matches upstream
- **Multi-source ratings** — captures IMDb and Rotten Tomatoes scores
- **Blocking-cURL posture on the production host (registered exception)** —
  HTTPS-only throughout. The async Workerman/http-client arm only completes
  on the Fiber/Revolt event loop; the Phlix host runs the Swoole adapter,
  where async TLS reads stall after the handshake, so every cache-miss
  lookup there takes a bounded blocking `curl_exec` instead. That is the
  ratified posture, not a fallback edge: the host registers it as
  **Exception 10 — "OMDb plugin https lookups routed to blocking cURL"** in
  `docs/dev/BLOCKING_IO_EXCEPTIONS.md` of [phlix-server](https://github.com/detain/phlix-server)
  (registered 2026-11-12, OMB-6; the register lives on server **master** —
  released phlix-server tags through v1.2.3 carry no such registry). The stall is bounded by the 10 s request
  timeout on a quota-paced enrichment call — a request that can never
  complete is the alternative being avoided
- **Rate limiting (pacing)** — fixed minimum spacing between calls (0.25s); the interval is not a setting. Spacing is **cooperative where the loop supports it and blocking otherwise**: where the host's `Workerman\Timer::sleep` exists the pacer yields to the event loop, and where it does not (older workerman generations, and any loop the plugin already reroutes to blocking cURL) the pacer falls back to a raw `usleep` that blocks the worker for up to 0.25s per call. Note the pacing is **per-instance and best-effort**: each client instance paces only its own dispatches, so N worker processes — and any script using the same key out-of-band — share one daily budget without coordination. Treat the 0.25s spacing as burst protection within a single instance, not quota enforcement across the key. A cross-instance host pacer (`SourceRateLimiter`, ~90s spacing for omdb) exists only in **unreleased** phlix-server code — no released server tag carries it (as of 2026-12-01), so until your host runs a belt-carrying release, this plugin's own cooldown is the only daily-budget guard. The same census found the consult chain itself is unreleased: released server tags through v1.2.3 never call this plugin at all — see the disclosure under [What it does](#what-it-does). The 10 s bound quoted throughout covers the **connect and transfer phases only and excludes DNS resolution**: `CURLOPT_CONNECTTIMEOUT` does not bound `getaddrinfo` on the cURL arm, and the async arm resolves synchronously inside the event loop — so a grey-holed resolver can stall a lookup past the advertised 10 s
- **Cooldown families** — when a quota or key-state refusal arrives, dispatch is suppressed for a while. Three envelope families arm the cooldown: **daily** (an error naming the day allowance — "daily limit" / "daily rate limit") cools until the next **UTC midnight**, the day-reset boundary; **burst** (per-minute wording — "rate limit" / "per minute") arms a bounded 300-second window, not the day reset; **auth** ("invalid api key" / "invalid apikey") arms a bounded 300-second window — the fix is a key rotation, which is also the escape hatch (a cooldown carries only under the key that earned it). Throttle-class statuses — 403 and everything from 429 up — arm from the status line alone, before any body is decoded: **Retry-After is honored when sane** (delta-seconds or HTTP-date, capped at one UTC day; unparseable or past-dated hints are discarded), and without a hint the arm is family-shaped — a **429 arms the next UTC midnight as an inference** (it is the only status that speaks of the allowance rolling over) and the log line says so ("cooldown armed without an over-limit envelope"), while a 403 or an upstream answer arms only the bounded 300-second window. Every arm announces a distinguishable warning (redacted URL, UTC expiry, duration); when the plugin goes silent, the operator's diagnostic hook is the suppression line itself — `OMDb request suppressed (key cooldown active)`, logged at info level once per suppressed cache-miss request
- **Response caching** — configurable in-memory cache TTL to reduce API calls (`0` disables the cache; capped at 30 days). The cache is bounded at **256 entries × 64 KiB serialized per entry** (≈16 MiB worst case) with least-recently-used eviction; an eligible response larger than the per-entry ceiling is returned to the caller but never stored. It is **per worker-instance and volatile**: each worker process holds its own copy, lost on restart or worker recycle — nothing is shared across processes, mirroring the per-instance pacing disclosure above. `0` is not "no in-memory state": with the cache disabled, `getByImdbId()` **keeps a 5-second duplicate-request memo** — a validated success envelope replays within 5 s so the host resolver's back-to-back reads of the same id (details, then images) don't burn the daily quota twice for a body fetched microseconds earlier
- **TLS verification toggle** — advanced escape hatch that disables certificate checking. OMDb authenticates with your key in the URL **query string**, so unverified TLS lets an intercepting hop harvest the API key. It is not only a trust decision: disabling verification also routes every lookup through the bounded blocking cURL transport, on the Fiber/Revolt loop included, because that is the arm whose size cap is enforced mid-stream rather than after the whole body is buffered — so turning it on for a debug proxy re-times the scan worker even where async would otherwise ride. Keep it on; use off only when debugging behind a proxy you control
- **Pure read** — `getDetails()` fetches and shapes data only; `onEnable()` does no network or DB I/O and never throws on a missing key

## Install

The plugin is unsigned by design — install via the Phlix admin UI:

1. Log in to your Phlix server as an admin user (`users.is_admin = 1`).
2. Browse to `/admin/plugins`.
3. Paste this URL into the **Install from URL** form and submit:

   ```
   https://raw.githubusercontent.com/detain/phlix-plugin-omdb/master/plugin.json
   ```

4. The server queues the install as an async job: the request returns `202` with a job
   id, whose state (`queued → running → done|failed`) you poll at
   `GET /api/v1/admin/plugins/jobs/{id}`. The worker then downloads the manifest,
   validates it, runs `composer install --no-dev --no-scripts --no-plugins` (plus
   `--no-interaction --no-progress --no-ansi` for quiet non-interactive output), and
   stores a row in the `plugins` table. The `--no-scripts` / `--no-plugins` flags are
   security load-bearing: they stop any post-install script or third-party composer
   plugin shipped inside the fetched package from executing arbitrary code as the
   server user. The plugin lands **disabled** by default.

   Note that installs track **master**, not the latest tagged release: the URL above
   always serves master's `plugin.json`. Published tags are listed on the
   [releases page](https://github.com/detain/phlix-plugin-omdb/releases); see the
   version disclosure at the top of [CHANGELOG.md](CHANGELOG.md) for what the current
   master release-prep entry means for a self-hosted install.

5. On the Plugins page, open the plugin's **Settings** dialog, enter your OMDb API key
   (get one at [OMDb API](https://www.omdbapi.com/apikey.aspx)), and Save.
6. In the same dialog, turn on the **Enable OMDb lookups** (`enabled`) setting — the
   *in-settings* switch. It is separate from the Plugins-list toggle in step 7 and
   defaults to off: while it is off the plugin performs no lookups at all, even with
   a valid API key saved.
7. Last, flip the plugin's **registration toggle in the Plugins list** — the host-side
   switch that makes the plugin active in the server. Configure first (steps 5–6),
   then register (this step): the list toggle controls registration, the `enabled`
   setting controls lookups, and both must be on. Doing only one leaves you with a
   registered-but-inert plugin (toggle on, setting off) or a
   configured-but-unregistered one (setting on, toggle off) — different failure surfaces, same
   silent zero-results symptom.

### Runtime dependencies (host-provided)

`workerman/workerman` and `workerman/http-client` are **host-provided at
runtime**: the Phlix server's worker already loads them, and the plugin
resolves those classes from the host autoloader. They are listed under
`require-dev` by design — not an oversight — so the host's pinned generations
stay authoritative; see the `[M-OMDB-13]` library-generation contract in
`src/OmdbApi.php` (tested against this repo's lock generation, run against the
host's). Do **not** move them to `require`: the sibling metadata plugins keep
them dev-only, and aligning the lock with the host generation is an
owner-gated change.

Consequence: because the install above runs `composer install --no-dev`, the
plugin's own vendor tree ships no HTTP client — that is expected inside a
Phlix host. A **standalone `--no-dev` copy of this package outside a Phlix
host cannot run**: the async transport it needs is supplied by the host, not
by its own install. For local development and tests, run a full
`composer install` (dev dependencies included) as shown in
[Running tests locally](#running-tests-locally).

**The async arm's Fiber coverage is dev-generation venue, not production
proof (as of 2026-12-24):** CI exercises the async transport's Fiber paths
against this repo's lock generation — `workerman/workerman ^4.0` (locked
v4.2.2) and `workerman/http-client ^1.0` (locked v1.0.11) — while the host
pins `workerman/workerman ~5.1` (locked v5.2.4) and `workerman/http-client
^3.1` (locked v3.1.4). The green async-arm tests therefore prove behavior on
a package generation the production host never loads: venue, not production
proof. They also do not decide shipped behavior — per Exception 10 (the
blocking-cURL posture under [Features](#features)), production traffic on
the Swoole host rides the bounded blocking cURL arm, where the Fiber paths
these tests cover never run. The larger alternative — a CI matrix leg that
installs the host's generations and exercises the async arm against them —
was considered and declined; this note is the recorded gap.

## Settings

`plugin.json` is the canonical source for these settings; each label and
description below is copied from it verbatim, so edit `plugin.json` first and
mirror the change here.

| Setting | Label | Type | Required | Secret | Tier | Default | Description |
|---------|-------|------|----------|--------|------|---------|-------------|
| `enabled` | Enable OMDb lookups | boolean | No | No | `standard` | `false` | Master on/off for OMDb enrichment. Optional; default off. |
| `api_key` | OMDb API key | string | **Yes** | Yes | `standard` | `null` | Your OMDb API key. The free tier allows 1,000 requests/day. |
| `use_ssl_verification` | Verify TLS certificate | boolean | No | No | `advanced` | `true` | Verify the TLS certificate presented by OMDb. Keep this on. Turning it off lets any intercepting hop read and tamper with the traffic — including your API key, which the plugin sends to OMDb in the URL query string and which could be stolen. Use off only when debugging behind a proxy you control. |
| `cache_ttl_seconds` | Cache TTL (seconds) | integer | No | No | `advanced` | `86400` | How long to cache OMDb responses; 0 disables the cache. Values above 2,592,000 (30 days) are lowered to 2,592,000, and negative values disable the cache. Optional; default 86400 (24 hours). |

### Where to get your OMDb API key

The `api_key` setting is required. Request a free key at
<https://www.omdbapi.com/apikey.aspx> — the free tier allows 1,000 requests/day.

## What it does

> **Released-tag disclosure (as of 2026-12-01):** the flow below is
> master-only. This plugin is consulted only by hosts carrying the
> **2026-07-21+ enrichment chain** (`PluginSourceConsultation`,
> `PluginMetadataEnricher`, `BackgroundEnrichmentSubscriber`); released
> phlix-server tags through v1.2.3 never call it — on those hosts the
> plugin installs, registers, passes its manifest check, then sits
> unconsulted. `phlix_min_server_version` therefore stays at the value the
> plugin functionally needs (1.2.0); raising it to the first
> chain-carrying server tag is conditional on that tag being cut.

When enabled, the plugin registers as a `MetadataSourceInterface` provider. When
the Phlix metadata manager requests details for a media item:

1. The plugin receives the search query (title + optional year hint)
2. It queries OMDb's search endpoint to find matching entries — the year is
   sent as `y=`, but OMDb only documents it as a disambiguator for the
   single-title (`t=`) lookup, so search results are not guaranteed to be
   year-filtered; every returned row carries its `year` (and `type`) alongside
   the `id` and `title`, so callers that need a strict filter match against it
3. It fetches full details including ratings for the selected IMDb ID
4. Ratings are returned as a `ratings` list using the `metadata_ratings.source`
   ENUM values (`imdb`, `rt`) for the host resolver to persist and aggregate

## Supported media types

- `movie`
- `series`

## Running tests locally

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse src --level=9
vendor/bin/phpcs src --standard=PSR12
vendor/bin/phpstan analyse -c phpstan-tests.neon
vendor/bin/phpcs --standard=phpcs-tests.xml
php scripts/security-audit-check.php
```

The `composer-audit` job in `.github/workflows/test.yml` runs
`php scripts/security-audit-check.php`, which audits the whole `composer.lock`
(`require` and `require-dev`) and fails the job on any security advisory that
has not been explicitly acknowledged in `composer.json`'s audit-ignore list
(see the script header for the policy).

## Data attribution and terms

OMDb data is provided by omdbapi.com under CC BY-NC 4.0.

Per the [OMDb terms of use](https://www.omdbapi.com/termsofuse.aspx), the
metadata this plugin fetches (IMDb IDs and IMDb / Rotten Tomatoes ratings) is
licensed [Creative Commons Attribution-NonCommercial 4.0 International
(CC BY-NC 4.0)](https://creativecommons.org/licenses/by-nc/4.0/):

- **Attribution** — OMDb-sourced content must carry the notice above.
- **Non-commercial** — CC BY-NC 4.0 permits only non-commercial use of OMDb
  data. Running a Phlix deployment that charges for access to, or otherwise
  commercially exploits, OMDb-sourced ratings is outside the license unless
  you have cleared separate commercial terms with OMDb. This plugin ships the
  disclosure; the commercial-use decision belongs to the operator.
- **Scope** — the CC BY-NC 4.0 term applies to the OMDb **data**, not to this
  repository's **code**, which remains MIT-licensed (see below).

## License

MIT — see [`LICENSE`](LICENSE) — for this plugin's code. OMDb data accessed
through it is provided by omdbapi.com under CC BY-NC 4.0 (non-commercial);
see [Data attribution and terms](#data-attribution-and-terms) above.
