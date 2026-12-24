<?php

/**
 * OMDb API HTTP client.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb;

use Psr\Log\LoggerInterface;
use Workerman\Http\Client;
use Workerman\Http\Response;
use Workerman\Timer;
use Workerman\Worker;

/**
 * HTTP client for the OMDb API.
 *
 * Provides search, title lookup, and handles rate limiting, daily-limit
 * cooldown, caching, SSL verification toggling, and async/non-blocking
 * patterns.
 *
 * ## Quota / cooldown posture (free tier: 1,000 requests/day)
 *
 * OMDb signals trouble in two shapes: a `{"Response":"False","Error":...}`
 * envelope (delivered as HTTP 200 or 403 — the vendored transport surfaces
 * both identically) and throttle-class statuses (403, >=429) whose body may
 * be a plain HTML rate-limit wall. {@see httpGetJson()} classifies both
 * apart from a plain "title not found" and splits the negative vocabulary
 * into cooldown families, each armed with its own duration
 * [phlix-omdb-007, phlix-omdb-009]: a DAILY breach ("over its daily limit")
 * cools the key until the next UTC midnight — the reset boundary; a BURST
 * breach (per-minute "rate limit" wording) arms a short bounded window
 * instead of stranding a key that is only minutes from being usable again;
 * an AUTH rejection ("invalid api key") arms a short suppression window and
 * logs a distinguishable redacted warning — it used to flow as a silent
 * null, the one cooldown-shaped failure with zero log output. Unknown
 * markers keep flowing to the callers unchanged. Every arming path — the
 * three envelope families and the transport-side throttle status — funnels
 * through the single helper {@see armCooldown()}, so the store and the
 * announcement shape can never drift between paths [S-omdb-02 convergence].
 * That helper MERGES with max() (a late-landing arm can never shorten a
 * live window) and re-anchors a monotonic deadline captured at arm time;
 * the gate reads the monotonic side, so an NTP step in either direction
 * can neither early-release a spent key nor over-extend its suppression
 * [S-omdb-006, omdb-009/010/037]. Further cache-miss lookups
 * short-circuit while any window is active, so one dead key cannot turn
 * into a retry-storm against a wall.
 * The cooldown is process-local by design — the plugin owns no cross-worker
 * store. The known follow-up is now SCOPED [omdb-042]: persistence would
 * carry BOTH halves of that state — the warm response cache and the armed
 * cooldown windows — across a restart. Until it lands, a cold process
 * pre-arms the daily family for one bounded grace window
 * ({@see armColdStartGrace()}, handed once by {@see OmdbPlugin::onEnable()})
 * so a restart cannot rediscover a spent key request by request. The intended
 * belt is the host-side `SourceRateLimiter` in phlix-server (which paces
 * omdb dispatch at ~90s), but NO released phlix-server tag carries it as of
 * the census date {@see self::MIN_SERVER_BELT_CENSUS_DATE} (measured
 * against v1.0.0 and v1.2.0-v1.2.3: all predate its addition) — on any
 * installed release, this cooldown is the ONLY quota guard: braces today,
 * belt only when a belt-carrying server ships. The same census measured a
 * second, bigger fact: the consult chain that is this plugin's whole
 * purpose — the 2026-07-21+ enrichment chain (`PluginSourceConsultation`,
 * `PluginMetadataEnricher`, `BackgroundEnrichmentSubscriber`; server
 * commits aa16e46f/2498dbd5) — is master-only, so released server tags
 * through v1.2.3 never call this plugin at all (it installs, registers and
 * passes its manifest check, then sits unconsulted). `phlix_min_server_version`
 * therefore stays at the value the plugin functionally needs and may only
 * be raised to the first server tag that actually ships the belt and the
 * chain. [phlix-omdb-008, phlix-omdb-003, phlix-omdb-047]
 *
 * ## Dependency posture (host-provided runtime)
 *
 * `workerman/workerman` and `workerman/http-client` are host-provided at
 * runtime: inside a Phlix deployment the host worker already loads them and
 * this class resolves them from the host autoloader. The composer manifest
 * lists both under `require-dev` by design — see [M-OMDB-13] on
 * {@see self::getHttpClient()} for the tested-vs-run generation contract —
 * and they must NOT move to `require` (sibling plugins keep them dev-only;
 * lock alignment is owner-gated). Consequence: a standalone
 * `composer install --no-dev` copy of this package outside a Phlix host
 * cannot run, because its HTTP transport is supplied by the host, not by
 * its own vendor tree.
 */
final class OmdbApi
{
    // [S-omdb-007, omdb-008] The search() parse boundary runs the SAME
    // sanitize choke as the OmdbPlugin detail map — control-byte strip +
    // MAX_FIELD_BYTES byte cap — so hostile JSON can no longer reach host
    // persistence/UI/log through the search path unsanitized.
    use FieldSanitizer;

    /**
     * Date the "no released phlix-server tag carries the SourceRateLimiter
     * belt or the 2026-07-21+ enrichment chain" census was measured against
     * the server's tag list (v1.0.0 and v1.2.0-v1.2.3; verified with
     * `git merge-base --is-ancestor` on the belt and chain commits). This
     * is a stale-able measurement, not a law: the first belt/chain-carrying
     * tag flips plugin.json's phlix_min_server_version, the class docblock
     * and the README disclosure row together. The self-skipping staleness
     * guard (tests/Unit/OmdbServerBeltCensusTest.php) trips a loud RE-VERIFY
     * skip when this date passes its shelf life, so the census is re-run
     * rather than trusted past its expiry. [phlix-omdb-047]
     */
    public const MIN_SERVER_BELT_CENSUS_DATE = '2026-12-01';

    /**
     * OMDb API host — the single origin this client ever dials. Pinned as
     * the TLS `peer_name` so certificate-name verification is explicit on
     * every http-client generation ([PG-193], see {@see tlsContext()}).
     */
    private const API_HOST = 'www.omdbapi.com';

    /**
     * OMDb API base URL. HTTPS only — never plaintext http.
     */
    private const API_BASE = 'https://' . self::API_HOST;

    /**
     * Plugin identity version — MUST track plugin.json "version" (pinned by
     * test_user_agent_version_tracks_plugin_manifest, the estate's
     * manifest-sync discipline [S-omdb-012]).
     */
    public const PLUGIN_VERSION = '0.4.0';

    /**
     * Canonical User-Agent for the blocking cURL arm ([S-omdb-012], estate
     * precedent: the musicbrainz sibling states its identity). An anonymous
     * request is both a courtesy hole against OMDb's API terms and a debug
     * blind spot in their edge logs; the string is ASSEMBLED from
     * {@see self::PLUGIN_VERSION} so it cannot freeze at a stale version
     * while the manifest moves on.
     */
    public const USER_AGENT = 'PhlixOmdbPlugin/' . self::PLUGIN_VERSION
        . ' (https://github.com/detain/phlix-plugin-omdb)';

    /**
     * [S-omdb-012] Hard cap on a captured Retry-After header value, applied
     * at header-parse time: a hostile or buggy edge cache can stream an
     * arbitrarily long hint, and the raw string rides the transport result
     * (and cooldown context) downstream. A real hint is one short number or
     * HTTP-date; 128 chars is generous headroom.
     */
    private const MAX_RETRY_AFTER_CHARS = 128;

    /**
     * HTTP request timeout in seconds.
     */
    private const HTTP_TIMEOUT_SEC = 10;

    /**
     * [OMB-12] Cap on a response body — enforced at DIFFERENT strength by
     * the two transports [phlix-omdb-010]. On the cURL arm it is HARD: the
     * progress and write callbacks abort the transfer mid-stream the moment
     * the cap is crossed, so the process never buffers more than the cap
     * plus one chunk. On the async arm it is ADVISORY: the vendored
     * http-client accumulates the whole body into its receive buffer before
     * the success callback ever runs (its constructor surface offers no
     * size option), so the declared-Content-Length check and the
     * body-length backstop reject an oversize payload only AFTER the memory
     * is already held — and a lying-low or absent header evades the pre-read
     * check entirely. That is tolerable against a certificate-verified
     * upstream and unacceptable against an attacker-controlled stream, so
     * verify-off dispatches refuse the async arm outright and ride the
     * hard-capped cURL transport ({@see self::requiresBlockingCurl()}). A
     * real OMDb envelope is a few KB (a full-plot title ~2 KB); 4 MiB is
     * generous headroom while still bounding what a hostile/misbehaving
     * upstream or proxy can make the worker buffer and json_decode.
     */
    private const MAX_RESPONSE_BYTES = 4 * 1024 * 1024;

    /**
     * Class name the Fiber-driven (Revolt) event adapter carries in
     * {@see \Workerman\Worker}::$eventLoopClass. This is the ONLY loop whose
     * sleep yields to the event loop itself, so it is the only one under
     * which the {@see waitForResponse()} spin can ever observe an async
     * completion. Compared as a STRING so this file never loads — or
     * requires — the class or ext-swoole [M-OMDB-13, phlix-omdb-001].
     */
    private const FIBER_EVENT_LOOP_CLASS = 'Workerman\\Events\\Fiber';

    /**
     * Minimum interval between API requests in seconds (rate protection).
     */
    private const RATE_LIMIT_INTERVAL_SEC = 0.25;

    /**
     * Mask written in place of the apikey value on every log/exception surface.
     */
    public const MASKED_APIKEY = '***';

    /**
     * Keys below this byte length are too common inside ordinary log prose
     * for the bare-literal second redaction pass to scrub everywhere: a 1-2
     * char key as a plain search term shreds the whole message instead of
     * masking the key. Such short keys are masked only where they stand as a
     * whole token (no word character adjacent on either side); realistic
     * keys (OMDb issues far longer) always take the full literal scrub.
     * [phlix-omdb-023]
     */
    private const MIN_LITERAL_REDACT_KEY_LENGTH = 3;

    /**
     * [phlix-omdb-007] Lower-cased substrings of the envelope Error field
     * that mean "this key has spent its DAILY request allowance" — the
     * family that cools down until the next UTC midnight. Checked before the
     * burst family so the compound wording "daily rate limit" (a day reset)
     * is never stolen by the bare 'rate limit' substring.
     *
     * @var list<string>
     */
    private const DAILY_LIMIT_ERROR_MARKERS = ['daily limit', 'daily rate limit'];

    /**
     * [phlix-omdb-007] Lower-cased substrings of the envelope Error field
     * that mean "this key hit a per-minute BURST ceiling" — the wording OMDb
     * has shipped as bare "rate limit" / "per minute" text. It used to share
     * one marker list with the daily family and cool down until midnight for
     * a breach that resets in minutes; now it arms {@see BURST_COOLDOWN_SEC}.
     *
     * @var list<string>
     */
    private const BURST_LIMIT_ERROR_MARKERS = ['rate limit', 'per minute'];

    /**
     * [phlix-omdb-009] Lower-cased substrings of the envelope Error field
     * that mean "this key itself is rejected" — an auth-state failure. It
     * used to flow as a permanently silent null (no warning, no cooldown,
     * indistinguishable in the log stream from every other failure); now it
     * arms {@see AUTH_COOLDOWN_SEC} and announces once through the redacted
     * warning sink. Key ROTATION stays the immediate escape hatch: the
     * cooldown carries only under the same key ({@see primeCarriedState()}).
     *
     * @var list<string>
     */
    private const AUTH_ERROR_MARKERS = ['invalid api key', 'invalid apikey'];

    /** Cooldown-family tags — the envelope classifier's answer vocabulary. */
    private const LIMIT_FAMILY_DAILY = 'daily';
    private const LIMIT_FAMILY_BURST = 'burst';
    private const LIMIT_FAMILY_AUTH = 'auth';

    /**
     * [S-omdb-005] Transport-side status-family tags — the arm-shape
     * vocabulary of {@see throttleStatusFamily()}. The class membership is
     * unchanged from [phlix-omdb-003] (403 and everything from 429 up); what
     * the split adds is the FALLBACK each member arms when no Retry-After
     * hint rides along: only the 429 family keeps the day-reset arm, because
     * only a 429 says "your allowance rolled" — a 403 or a 5xx does not.
     */
    private const STATUS_FAMILY_403 = 'status-403';
    private const STATUS_FAMILY_429 = 'status-429';
    private const STATUS_FAMILY_5XX = 'status-5xx';

    /**
     * [phlix-omdb-007] Duration of the per-minute burst cooldown in seconds.
     * The upstream ceiling rolls over on the minute; five minutes covers the
     * window generously while staying a fraction of the 15-minute bound the
     * behaviour is pinned under (never the whole UTC day).
     */
    private const BURST_COOLDOWN_SEC = 300;

    /**
     * [phlix-omdb-009] Duration of the invalid-key suppression window in
     * seconds. A rejected key needs an operator fix, not a retry — but a
     * day-long silence for a key-state failure is the wrong shape, and the
     * fix usually lands well before the day rolls over. The window stops
     * the retry storm; the [M-OMDB-11 r2] repaired-key law survives it via
     * the key-rotation carry exemption and the expiry path.
     */
    private const AUTH_COOLDOWN_SEC = 300;

    /**
     * [S-omdb-005] Bounded fallback arm for a throttle-class status that
     * carries no Retry-After hint and does not speak of the day allowance —
     * 403 and the upstream (5xx) bucket. Only 429 and the daily envelope
     * family say "the allowance rolled over", and only those may arm until
     * UTC midnight; a key-state refusal or an edge-cache hiccup cooling the
     * key for the rest of the day is the wrong shape. Same 300-second idiom
     * as {@see BURST_COOLDOWN_SEC} and {@see AUTH_COOLDOWN_SEC}.
     */
    private const STATUS_COOLDOWN_SEC = 300;

    /**
     * [S-omdb-005] Consecutive transport failures (connect/TLS/DNS class —
     * the error arms, never a status refusal) that arm the failure cooldown.
     * One or two dropped round trips are ordinary network weather; a run of
     * three means the endpoint is unreachable and every further dispatch is
     * a wasted worker tick, so the retry storm is bounded at the third.
     */
    private const TRANSPORT_FAILURE_THRESHOLD = 3;

    /**
     * [S-omdb-005] Short bounded cooldown armed by
     * {@see TRANSPORT_FAILURE_THRESHOLD} consecutive transport failures. A
     * connectivity outage is not a quota event, so the window is a minute —
     * long enough to stop a tight retry loop cold, short enough that a route
     * healing inside the minute is not penalised past its healing.
     */
    private const TRANSPORT_FAILURE_COOLDOWN_SEC = 60;

    /**
     * [S-omdb-028, omdb-042] Length of the cold-start grace window armed by
     * {@see armColdStartGrace()}. The cooldown store is process-local, so a
     * deploy erases any armed window and the boot burst rediscovers a spent
     * key request by request. One minute bounds that rediscovery at the cost
     * of one short delay for a healthy key — the same bounded-window idiom
     * as {@see TRANSPORT_FAILURE_COOLDOWN_SEC}: long enough to cover the
     * burst in which the first evidence could not otherwise arrive, short
     * enough that a live key is barely penalised.
     */
    private const COLD_START_GRACE_SEC = 60;

    /**
     * Lower-cased substrings of the envelope Error field that mean "this
     * URL's title simply is not in the database" (OMDb has shipped the
     * 'Movie not found!' / 'Series not found.' / 'Episode not found.'
     * family). The only negative whose truth belongs to the queried URL
     * rather than the key or the day, so it may be replayed from cache.
     *
     * @var list<string>
     */
    private const NOT_FOUND_ERROR_MARKERS = ['not found'];

    /** Seconds in a UTC day; OMDb daily limits roll over at UTC midnight. */
    private const UTC_DAY_SECONDS = 86400;

    /**
     * [phlix-omdb-006] Hard ceiling on the number of replay-cache entries a
     * single long-lived worker may retain. Uncapped, every cacheable envelope
     * this process ever saw stayed resident for the life of the process. The
     * admission path evicts least-recently-used entries past this count.
     * Sized generously for a hot enrichment day: 256 x 64 KiB = 16 MiB
     * worst-case at the per-entry ceiling below, typically far less with
     * real OMDb envelopes.
     */
    private const MAX_CACHE_ENTRIES = 256;

    /**
     * [phlix-omdb-006] Per-entry admission ceiling in serialized bytes. The
     * transport already refuses >4 MiB bodies; this bounds what the cache
     * RETAINS: an eligible envelope larger than the ceiling (a stitched or
     * hostile upstream payload) is refused admission — returned to the caller,
     * never stored. Admission refusal keeps memory bounded without altering
     * any caller-visible shape. [phlix-omdb-007] The [phlix-omdb-028] dedupe
     * ledger holds the same law per memo slot. [phlix-omdb-041] Where the
     * transport knows the raw body length, admission pre-rejects on it before
     * serialize(); the serialized-size check stays the borderline arbiter.
     */
    private const MAX_CACHE_ENTRY_BYTES = 64 * 1024;

    /**
     * [phlix-omdb-028] Quota dedupe window for getByImdbId() in monotonic
     * seconds — active exactly when the replay cache is DISABLED
     * (cache_ttl_seconds = 0). It is not a cache at all but a quota stand-in
     * for the operator who chose zero freshness: once the cache is live it
     * answers back-to-back reads itself, and expiry is ITS law — a memo must
     * never outlive an expired slot and suppress the required refetch. The
     * host resolver's enrichment pass reads the SAME id twice back to back
     * (getDetails then getImages), and with the cache disabled each read used
     * to burn a fresh daily request for an identical body fetched
     * microseconds earlier. Five seconds comfortably covers the inter-call
     * gap and stays far below any freshness expectation. Only VALIDATED
     * success envelopes are memoized: a rejected fetch (bad key, over limit,
     * transport failure, junk shape) must never shadow the next attempt — the
     * [M-OMDB-11 r2] repaired-key law outranks the quota saving.
     */
    private const DEDUP_WINDOW_SEC = 5.0;

    /**
     * [phlix-omdb-028] Ceiling on dedupe slots; the same sight-driven prune
     * idiom as the replay cache, sized small because a call sequence only
     * ever touches a handful of ids. [phlix-omdb-007] Each slot also holds
     * the replay cache's per-entry byte cap (the law in rememberDedup()), so
     * worst-case memo residency is 32 x 64 KiB = 2 MiB — not 32 x the 4 MiB
     * transport body cap.
     */
    private const MAX_DEDUP_ENTRIES = 32;

    /**
     * In-memory response cache: request slot identity
     * ({@see cacheKeyFor()} — path + params minus the apikey) => decoded JSON
     * array plus the private '_cached_at' monotonic stamp. Entry count is
     * capped at MAX_CACHE_ENTRIES with least-recently-used eviction; entries
     * are swept when read past their TTL and when pruned at write.
     * [phlix-omdb-005/006/016/021]
     *
     * @var array<string, array<string, mixed>>
     */
    private array $cache = [];

    /**
     * [phlix-omdb-028] Short-window dedupe ledger for getByImdbId(): a
     * validated success envelope (never a rejection) stamped with the
     * monotonic clock at admission. Keyed by the id itself — the id is
     * already canonicalized by the format gate ahead of any lookup, so no
     * URL-slot hashing is needed here.
     *
     * @var array<string, array{at: float, data: array<string, mixed>}>
     */
    private array $dedup = [];

    /**
     * [phlix-omdb-011] Per-key single-flight registry for getByImdbId():
     * while a dispatch for an id is in flight, the id maps to the shared
     * handle its leader publishes the outcome on — an ArrayObject of
     * {done: bool, data: array<string, mixed>|null}. A slot exists ONLY
     * while pending: the finally block in getByImdbId() sets data, flips
     * done and retires the slot in one synchronous block, so an entry
     * resident between awaits always means "a dispatch is in progress —
     * join it, do not burn quota on a duplicate". Keyed by the id itself,
     * canonicalized by the format gate, same law as the [phlix-omdb-028]
     * memo.
     *
     * @var array<string, \ArrayObject<string, bool|array<string, mixed>|null>>
     */
    private array $inflight = [];

    /**
     * Monotonic seconds reading ({@see clock()} — hrtime based, not a Unix
     * wall-clock timestamp): the pacer word, holding the EARLIEST instant
     * the next HTTP dispatch may leave this instance — the reserved slot
     * horizon, not the last dispatch time ([phlix-omdb-004]
     * reserve-before-yield, see {@see enforceRateLimit()}). Only ever
     * compared against clock() values.
     */
    private float $lastRequestTimestamp = 0.0;

    /**
     * Unix (UTC) timestamp until which HTTP dispatch is suppressed after an
     * over-limit response; 0 when never armed. Process-local by design — see
     * the class docblock's daily-limit posture. This is the stored calendar
     * target (the daily family's arm is inherently UTC midnight); the gate's
     * release decision rides the monotonic side below [S-omdb-006, omdb-037].
     */
    private int $overLimitCooldownUntil = 0;

    /**
     * [S-omdb-006, omdb-037] The same suppression window expressed in the
     * monotonic ({@see clock()} — hrtime based) domain: the announced
     * remaining captured at arm time, so an NTP step in either direction
     * can neither early-release a spent key into a 429 storm nor
     * over-extend the suppression past its announced window — hrtime is
     * immune to wall-clock steps. Written ONLY by
     * {@see anchorMonotonicDeadline()} (the arm/carry merge re-anchor);
     * 0.0 when never armed. Only ever compared against clock() values.
     */
    private float $overLimitCooldownMonoUntil = 0.0;

    /**
     * [S-omdb-005] Consecutive transport failures since the last response
     * that actually arrived (see {@see noteTransportFailure()}); reset on
     * every arriving response and on arming the failure cooldown.
     * Process-local, like the cooldown store itself.
     */
    private int $consecutiveTransportFailures = 0;

    /**
     * Sleep function for the rate-limit delay ({@see enforceRateLimit()})
     * and both wait spins that yield through this one choke: the transport
     * wait {@see waitForResponse()} and the [phlix-omdb-011] single-flight
     * join {@see awaitInflight()}.
     *
     * @var \Closure(float): void
     */
    private \Closure $timerSleep;

    /**
     * Generation probe behind the async-arm admission
     * ([phlix-omdb-036], {@see requiresBlockingCurl()}): whether the
     * host-provided `Workerman\Timer` carries the cooperative `sleep()` the
     * wait spin yields through. Defaults to the same reflection the
     * {@see $timerSleep} seam selects on at call time, lifted into a seam so
     * both directions of the law are assertable on this repo's single lock
     * generation — v4, where the method does not exist. Without it every
     * Fiber-loop test in the suite would silently ride the cURL arm instead
     * of the async arm it claims to cover.
     *
     * Deliberately NOT consulted by the sleep call itself: a test that
     * declares a v5 host must never make src call a method the lock does not
     * have, so the closure behind {@see $timerSleep} keeps its own literal
     * `method_exists` guard.
     *
     * @var \Closure(): bool
     * @internal Tests only.
     */
    private \Closure $cooperativeSleepAvailable;

    /**
     * Shared HTTP client instance.
     */
    private ?Client $httpClient = null;

    /**
     * Test seam: when set, replaces the network call with a caller-supplied
     * decoder. Signature: `function(string $url): ?array`. Left null in
     * production so the real non-blocking Workerman client is used.
     *
     * @var (\Closure(string): (array<string, mixed>|null))|null
     * @internal Tests only.
     */
    private ?\Closure $jsonFetcher = null;

    /**
     * Blocking-cURL transport seam for the [PG-194] event-loop TLS fallback.
     * Returns the raw response body plus a transport error string (empty on
     * success), and — since [S-omdb-02] — the HTTP status code and any
     * Retry-After hint the transport carried, so the status law is applicable
     * on this arm at all ([phlix-omdb-003/004]):
     * `function(string $url): array{body: string, error: string, status?: int,
     * retry_after?: ?string}`.
     * The optional keys keep pre-[S-omdb-02] seams working: the real
     * performCurlRequest always carries both, while an absent status reads as
     * 0 = unknown and skips transport-side classification. Tests override the
     * seam so the reroute law is assertable without ever touching the network.
     *
     * @var \Closure(string): array{body: string, error: string, status?: int, retry_after?: ?string}
     */
    private \Closure $curlTransport;

    /**
     * Monotonic-seconds seam behind the {@see waitForResponse()} and
     * {@see awaitInflight()} deadlines. Defaults to the same hrtime source
     * the rate limiter uses; tests substitute a fast-forwarding clock so
     * both time bounds are assertable deterministically without an
     * 11-second wall [phlix-omdb-018] — the join-deadline test rides this
     * same seam for exactly that reason.
     *
     * @var \Closure(): float
     * @internal Tests only.
     */
    private \Closure $waitClock;

    /**
     * [S-omdb-006, omdb-037] Monotonic-seconds seam behind the cooldown
     * gate and its arm-time anchoring ({@see isOverLimitCoolingDown()},
     * {@see armCooldown()}, {@see primeCarriedState()}). Defaults to the
     * same hrtime source the response cache uses; tests substitute a
     * fast-forwarding clock so both NTP-step directions (early release,
     * over-extension) are assertable deterministically without waiting a
     * real window out.
     *
     * @var \Closure(): float
     * @internal Tests only.
     */
    private \Closure $cooldownClock;

    /**
     * @param string $apiKey OMDb API key
     * @param bool $useSslVerification Whether to verify TLS certificates
     * @param int $cacheTtlSeconds Cache TTL in seconds (0 = disabled)
     * @param LoggerInterface|null $logger Optional PSR-3 logger
     * @param (\Closure(string): (array<string, mixed>|null))|null $jsonFetcher Test seam replacing the network call
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly bool $useSslVerification = true,
        private readonly int $cacheTtlSeconds = 86400,
        private readonly ?LoggerInterface $logger = null,
        ?\Closure $jsonFetcher = null,
    ) {
        $this->jsonFetcher = $jsonFetcher;
        $this->waitClock = fn(): float => $this->clock();
        $this->cooldownClock = fn(): float => $this->clock();
        $this->curlTransport = function (string $url): array {
            return $this->performCurlRequest($url);
        };
        $this->timerSleep = static function (float $seconds): void {
            // [M-OMDB-13] Select on the METHOD, not the class: workerman v4
            // (this repo's lock generation) ships Timer without sleep(), so
            // class_exists used to green-light a call to a nonexistent
            // method — fatal the moment the seam ran un-neutralized. v5
            // hosts get the cooperative sleep; anything older falls back.
            if (method_exists(Timer::class, 'sleep')) {
                Timer::sleep($seconds);
            } else {
                usleep((int) round($seconds * 1_000_000));
            }
        };
        // [phlix-omdb-036] The same reflection, lifted so the admission can
        // state it. This is the literal check, not a copy of the closure
        // above: on the lock generation it answers false, which is why the
        // Fiber-admitted async arm is only assertable against a declared v5
        // host (see the seam property docblock).
        $this->cooperativeSleepAvailable = static fn(): bool => method_exists(Timer::class, 'sleep');
    }

    /**
     * Get the current monotonic time in seconds.
     *
     * @return float
     */
    private function clock(): float
    {
        return (hrtime(true) / 1_000_000_000.0);
    }

    /**
     * Search OMDb by title, with an optional year hint.
     *
     * [PG-083] Year-hint truth: the `y=` parameter is sent alongside `s=`,
     * but OMDb documents `y` as a disambiguator for the `t=` single-title
     * lookup — whether the search arm honors it at all is not contractual
     * (and this plugin's quota-bound tests cannot probe the live API).
     * Treat the year as a hint: results are NOT guaranteed to be
     * year-filtered, so callers needing a strict filter must match the
     * returned `year` field themselves.
     *
     * [S-omdb-023, omdb-023] Year-match defense on top of that truth: when
     * a hint is present, rows whose `year` PREFIX-matches it are ranked
     * ahead of the raw first row — a STABLE partition: the shortlist stays
     * the same set, the order inside each group is untouched, and a
     * non-matching row is never dropped, it only falls behind every match.
     * The host consultation binds the FIRST returned row and performs no
     * year comparison of its own, so a common-title collision whose page-1
     * leader carries the wrong year used to persist the wrong imdb id;
     * after the ranking, $hits[0] takes a wrong id only when page 1 carries
     * no year-prefixed row at all. Strict filtering stays the caller's own
     * job — the ranking is a defense, not a filter.
     *
     * [phlix-omdb-026] Page-1-only truth: OMDb paginates `s=` responses and
     * this call builds no page parameter, so the list returned is the FIRST
     * PAGE only (typically 10-20 entries) — a common title can have hundreds
     * of upstream matches and the remainder are never seen here. The result
     * is a first-page shortlist, not a complete result set. Accepting a page
     * hint through this interface is a behavior extension deliberately
     * deferred (it changes the public signature); until then callers needing
     * deeper pages cannot get them through this class.
     *
     * [S-omdb-007] The parse boundary is now a full choke, not a type
     * filter: rows proceed only on a validated success envelope
     * (`Response === 'True'`, mirroring getByImdbId's law — a junk body
     * carrying a Search list answers empty and announces itself instead of
     * flowing rows); imdbID is format-gated to the same `^tt\d{7,10}$`
     * getByImdbId() demands (so every surfaced id round-trips, and a
     * missing/non-string/sentinel/junk key all drop cleanly with no error);
     * and Title/Year/Type pass the shared FieldSanitizer control-byte strip
     * + byte cap before they cross to the host.
     *
     * @param string $title Title to search for
     * @param int|null $year Optional release year, sent as a hint (see above)
     * @return list<array{imdb_id: non-empty-string, title: string, year: string, type: string}>
     */
    public function search(string $title, ?int $year = null): array
    {
        $params = ['s' => $title, 'apikey' => $this->apiKey];
        if ($year !== null) {
            $params['y'] = (string) $year;
        }

        $url = self::API_BASE . '/?' . http_build_query($params);
        $data = $this->httpGetJson($url);

        if ($data === null) {
            return [];
        }

        // [S-omdb-007, omdb-030] Validated-success law, mirroring
        // getByImdbId(): only the literal 'True' proves the envelope means
        // what it says. The old gate short-circuited just the 'False'
        // string, so a Response-less or junk-Response body carrying a
        // Search list still answered with rows — the asymmetry was law
        // drift between two endpoints of the same API. A refusal
        // announces itself: the silent [] used to be indistinguishable
        // from "no matches" in the log stream.
        if (($data['Response'] ?? null) !== 'True') {
            $this->logger?->warning(
                'OMDb search answered with an unvalidated response envelope; the result was discarded',
                ['url' => $this->redactSecrets($url)]
            );

            return [];
        }

        $results = $data['Search'] ?? null;
        if (is_array($results) === false) {
            return [];
        }

        $items = [];
        foreach ($results as $result) {
            if (is_array($result) === false) {
                continue;
            }

            // [S-omdb-007, omdb-031/044] imdbID carries getByImdbId's own
            // format law: 'tt' + 7-10 digits. One gate subsumes the old
            // ''/'N/A' sentinel check and the never-fed imdbID-key-ABSENT
            // variant: a missing, non-string, sentinel or junk id can never
            // round-trip through getByImdbId(), so the row drops quietly —
            // a shape decision, not an error.
            $imdbId = $result['imdbID'] ?? null;
            if (is_string($imdbId) === false || preg_match('/^tt\d{7,10}$/', $imdbId) !== 1) {
                continue;
            }

            // [S-omdb-007, omdb-008] Title/Year/Type ride the shared
            // FieldSanitizer choke (control-byte strip + MAX_FIELD_BYTES
            // byte cap, no sentinel gate — an upstream 'N/A' year/type is
            // honest passthrough display data, pinned by
            // test_search_drops_rows_with_na_imdb_id_sentinel). The old
            // copy was is_string-only: ESC/ANSI/C1 sequences and megabyte
            // strings reached host persistence, logs and TV UIs through
            // this boundary alone.
            $items[] = [
                'imdb_id' => $imdbId,
                'title'   => self::rowField($result['Title'] ?? null),
                'year'    => self::rowField($result['Year'] ?? null),
                'type'    => self::rowField($result['Type'] ?? null),
            ];
        }

        // [S-omdb-023, omdb-023] Year-match defense: with an int hint the
        // shortlist is STABLY partitioned so rows whose `year` PREFIX-matches
        // the hint lead the list (a series-range year like "2010–2015"
        // counts — the prefix is what the hint can honestly arbiter). The
        // host consult binds $hits[0] and compares no year of its own, so a
        // wrong-year page-1 leader used to pin the wrong tt id; after the
        // partition $hits[0] carries the hinted year whenever page 1 holds
        // one. Nothing is dropped and nothing inside a group moves: a
        // non-matching row only falls behind every match. Without a hint the
        // list is returned exactly as parsed.
        if ($year !== null) {
            $hint = (string) $year;
            $yearMatches = [];
            $yearOthers = [];
            foreach ($items as $item) {
                if (str_starts_with($item['year'], $hint) === true) {
                    $yearMatches[] = $item;
                } else {
                    $yearOthers[] = $item;
                }
            }

            $items = array_merge($yearMatches, $yearOthers);
        }

        return $items;
    }

    /**
     * Fetch full details for an IMDb ID.
     *
     * [phlix-omdb-011] One upstream dispatch per id at a time: a call whose
     * id already has a dispatch in flight joins it (awaits the shared
     * outcome) instead of sending a duplicate request.
     *
     * @param string $imdbId IMDb ID — must match `^tt\d{7,10}$` (e.g.,
     *                       "tt0120737"); non-conforming strings return
     *                       null without dispatching
     * @return array<string, mixed>|null Details array or null on failure
     */
    public function getByImdbId(string $imdbId): ?array
    {
        // [M-OMDB-08 minor] Format gate ahead of dispatch: an OMDb id is
        // 'tt' + 7-10 digits. Junk (a raw title, a short stub, an
        // over-long random run) can never return a record — it only burns
        // daily quota on an error envelope. Fail taxonomy: null, matching
        // every other rejection in this method.
        if (preg_match('/^tt\d{7,10}$/', $imdbId) !== 1) {
            return null;
        }

        // [phlix-omdb-028] One upstream fetch per (id, call sequence): a
        // validated body memoized moments ago answers the second reader of
        // the same id (getDetails then getImages) WITHOUT dispatch. The memo
        // stands in for a DISABLED replay cache and is never a second expiry
        // clock: while the cache is live (ttl > 0) it owns the freshness
        // decision itself — an expired slot MUST refetch, and the cache
        // already shields back-to-back reads at every practical TTL.
        // Rejections are never memoized (see the DEDUP_WINDOW_SEC law), so
        // this can never shadow a repaired key.
        if ($this->cacheTtlSeconds === 0) {
            $memo = $this->dedup[$imdbId] ?? null;
            if ($memo !== null && ($memo['at'] + self::DEDUP_WINDOW_SEC) > $this->clock()) {
                return $memo['data'];
            }
        }

        // [phlix-omdb-011] Single-flight per cache key: a dispatch for this
        // id already in flight answers this caller too. The joiner costs
        // zero quota and zero pacer slots — N coroutines bursting one id
        // elect exactly one leader dispatch. The registry slot exists ONLY
        // while pending (the leader's finally block below publishes the
        // outcome and retires the slot in one synchronous block), so a
        // resident slot can never mislead a later caller into waiting on a
        // finished or dead dispatch, and a REJECTED outcome is shared but
        // never memoized — the [phlix-omdb-028] rejection law stands.
        $handle = $this->inflight[$imdbId] ?? null;
        if ($handle !== null) {
            return $this->awaitInflight($handle);
        }

        /** @var \ArrayObject<string, bool|array<string, mixed>|null> $handle */
        $handle = new \ArrayObject(['done' => false, 'data' => null]);
        $this->inflight[$imdbId] = $handle;

        /** @var array<string, mixed>|null $result */
        $result = null;
        try {
            $params = ['i' => $imdbId, 'apikey' => $this->apiKey, 'plot' => 'full'];
            $url = self::API_BASE . '/?' . http_build_query($params);

            $data = $this->httpGetJson($url);
            if ($data === null) {
                return null;
            }

            // [M-OMDB-07] Only a validated success envelope is a record: the
            // Response member must literally be 'True' and Title must be a real
            // non-empty string. Bodies missing Response entirely (or carrying
            // junk) are rejected to null instead of leaking to the host resolver
            // as metadata; the old gate only rejected the 'False' string.
            if (($data['Response'] ?? '') !== 'True') {
                return null;
            }

            $title = $data['Title'] ?? null;
            if (is_string($title) === false || $title === '') {
                return null;
            }

            // [phlix-omdb-028] Validated success: memoize for the dedupe window
            // (ttl=0 only — same gate as the read path above).
            if ($this->cacheTtlSeconds === 0) {
                $this->rememberDedup($imdbId, $data, $this->clock());
            }

            $result = $data;

            return $result;
        } finally {
            // Publish-then-retire, no await between the writes: a joiner
            // that observes done=true always observes the final data too,
            // and a joiner that observes the slot after this block finds no
            // registry entry at all. On a leader exception the published
            // outcome is null (the joiner's answer to a dead dispatch),
            // while the exception itself propagates only to the leader.
            $handle['data'] = $result;
            $handle['done'] = true;
            unset($this->inflight[$imdbId]);
        }
    }

    /**
     * [phlix-omdb-011] Join an in-flight dispatch: spin on the shared
     * handle through the {@see $timerSleep} seam — the same tick choke
     * {@see waitForResponse()} yields on — until the leader's finally block
     * publishes the outcome. Bounded by the same wall as the transport wait
     * (HTTP_TIMEOUT_SEC + 1 s): a leader that never publishes (a wedged host
     * seam) answers this caller with null instead of hanging it. The leader
     * outcome is shared verbatim — success or rejection — and this path
     * dispatches nothing.
     *
     * @param \ArrayObject<string, bool|array<string, mixed>|null> $handle
     * @return array<string, mixed>|null
     */
    private function awaitInflight(\ArrayObject $handle): ?array
    {
        $deadline = ($this->waitClock)() + self::HTTP_TIMEOUT_SEC + 1.0;

        while ($handle['done'] !== true && ($this->waitClock)() < $deadline) {
            ($this->timerSleep)(0.01); // 10ms tick through the seam
        }

        $data = $handle['data'];

        return is_array($data) ? $data : null;
    }

    /**
     * Extract ratings from an OMDb details response.
     *
     * @param array<string, mixed> $details OMDb details response
     * @return array{imdb: float|null, rotten_tomatoes: float|null, metascore: float|null}
     */
    public static function extractRatings(array $details): array
    {
        $imdb = null;
        $rottenTomatoes = null;
        $metascore = null;

        // Extract IMDb rating.
        $imdbRating = $details['imdbRating'] ?? null;
        if (is_string($imdbRating) && $imdbRating !== 'N/A' && is_numeric($imdbRating)) {
            $imdb = self::boundScore((float) $imdbRating);
        }

        // Extract ratings from the Ratings array.
        // [phlix-omdb-022] First-valid-wins: the first row for a source that
        // parses to a real score settles it; later rows for the same source
        // (junk values, out-of-range parse results, or a duplicate good row
        // from a proxied/stitched body) never clobber the settled score.
        $ratings = ($details['Ratings'] ?? null);
        if (is_array($ratings)) {
            foreach ($ratings as $rating) {
                if (is_array($rating) === false) {
                    continue;
                }

                $source = (is_string($rating['Source'] ?? null) ? $rating['Source'] : '');
                $value = (is_string($rating['Value'] ?? null) ? $rating['Value'] : '');

                if ($source === 'Rotten Tomatoes' && $rottenTomatoes === null) {
                    // RT returns "95%" format; 'N/A'/junk parse to null and
                    // leave the slot open for a later valid row.
                    $rottenTomatoes = self::parsePercentage($value);
                } elseif ($source === 'Metacritic' && $metascore === null) {
                    // Metascore returns "72/100" format.
                    $metascore = self::parseFraction($value);
                }
            }
        }

        return [
            'imdb' => $imdb,
            'rotten_tomatoes' => $rottenTomatoes,
            'metascore' => $metascore,
        ];
    }

    /**
     * Range-bound a normalised score: anything outside 0..10 (or non-finite) is dropped.
     */
    private static function boundScore(float $score): ?float
    {
        if (is_finite($score) === false || $score < 0.0 || $score > 10.0) {
            return null;
        }

        return $score;
    }

    /**
     * Parse a percentage string like "95%" to a 0-10 float.
     */
    private static function parsePercentage(string $value): ?float
    {
        if (preg_match('/^(\d+(?:\.\d+)?)\s*%$/', $value, $matches) === 1) {
            $num = (float) $matches[1];
            // OMDb returns 0-100, normalize to 0-10
            return self::boundScore(round($num / 10.0, 1));
        }

        return null;
    }

    /**
     * Parse a fraction string like "72/100" to a 0-10 float.
     */
    private static function parseFraction(string $value): ?float
    {
        if (preg_match('/^(\d+(?:\.\d+)?)\s*\/\s*100$/', $value, $matches) === 1) {
            $num = (float) $matches[1];
            // OMDb returns 0-100, normalize to 0-10
            return self::boundScore(round($num / 10.0, 1));
        }

        return null;
    }

    /**
     * Mask the apikey wherever it appears in a string — instance-aware.
     *
     * OMDb authenticates with a query-string key, so any URL (or exception
     * message embedding one) must pass through here before it can reach a
     * log or exception surface. Two passes, two shapes [PG-197]:
     *
     * 1. The named-parameter pattern: the masked run stops at the first
     *    delimiter a percent-encoded value can never contain ('&',
     *    whitespace, a quote, or the '#' fragment start) so surrounding
     *    diagnostics stay readable; '=' deliberately stays inside the run
     *    because a copied URL could carry it. This pass scrubs ANY key in
     *    that parameter shape — including a rotated-away key still embedded
     *    in an old URL surfaced by the transport.
     * 2. The literal value of this instance's key, wherever it appears bare
     *    (a future transport diagnostic echoing the key without its
     *    parameter name would otherwise slip past pass 1). Skipped for an
     *    empty key, which as a search term would shred every message. A key
     *    shorter than MIN_LITERAL_REDACT_KEY_LENGTH is equally too common to
     *    scrub literally: it is masked only at whole-token boundaries, so a
     *    1-2 char key leaves the message intact except where the key stands
     *    alone as a token ([phlix-omdb-023]).
     */
    private function redactSecrets(string $text): string
    {
        $masked = (string) preg_replace('/apikey=[^&\s"\'#]+/i', 'apikey=' . self::MASKED_APIKEY, $text);

        if ($this->apiKey === '') {
            return $masked;
        }

        if (strlen($this->apiKey) >= self::MIN_LITERAL_REDACT_KEY_LENGTH) {
            return str_replace($this->apiKey, self::MASKED_APIKEY, $masked);
        }

        $boundaryPattern = '/(?<!\w)' . preg_quote($this->apiKey, '/') . '(?!\w)/';

        return (string) preg_replace($boundaryPattern, self::MASKED_APIKEY, $masked);
    }

    /**
     * Perform a GET request and decode the JSON body.
     *
     * Applies the cooldown gate, rate limiting, in-memory cache, and optional
     * SSL verification. Cooldown-family envelopes (daily, burst, auth) are
     * surfaced as a distinguishable warning + null (never a stale cached
     * not-found); other
     * negative envelopes flow through to the callers unchanged, and only the
     * per-title not-found family is cached ([M-OMDB-11 r2]: key-state and
     * request-state failures bypass the replay cache — see
     * {@see isCacheableEnvelope()}).
     *
     * @param string $url Absolute OMDb API URL
     * @return array<string, mixed>|null Decoded JSON or null on failure.
     *         Cache bookkeeping ('_cached_at') never reaches a caller: it is
     *         stamped on the stored copy only, and any upstream-supplied copy
     *         is stripped at admission ([phlix-omdb-021]) — miss-path and
     *         hit-path returns have identical shape.
     */
    private function httpGetJson(string $url): ?array
    {
        $cacheKey = $this->cacheKeyFor($url);
        if ($this->cacheTtlSeconds > 0 && isset($this->cache[$cacheKey])) {
            $cached = $this->cache[$cacheKey];
            if (($cached['_cached_at'] ?? 0) > ($this->clock() - $this->cacheTtlSeconds)) {
                // [phlix-omdb-006] LRU touch: a hit re-inserts the entry so
                // insertion order tracks recency, and the count ceiling evicts
                // from the opposite (least-recently-used) end.
                unset($this->cache[$cacheKey]);
                $this->cache[$cacheKey] = $cached;
                unset($cached['_cached_at']);
                /** @var array<string, mixed> $cached */
                return $cached;
            }

            // [phlix-omdb-006] An expired entry is unset where it is consulted.
            // It used to be merely bypassed: if the refetch then produced
            // anything the admission law rejects (transport null, over-limit,
            // non-cacheable envelope), the dead body stayed resident with no
            // further sweep guaranteed.
            unset($this->cache[$cacheKey]);
        }

        // Cache hits above cost zero quota; misses during ANY cooldown window
        // (daily, burst, auth, transport throttle, or transport-failure) must
        // not burn the key again before its window expires. [S-omdb-006,
        // omdb-037] The gate rides the single predicate (monotonic authority,
        // see {@see isOverLimitCoolingDown()}) instead of the old raw
        // wall-clock comparison, so one comparison law governs every reader.
        if ($this->isOverLimitCoolingDown() === true) {
            $this->logger?->info('OMDb request suppressed (key cooldown active)', [
                'url' => $this->redactSecrets($url),
            ]);

            return null;
        }

        $this->enforceRateLimit();

        if ($this->jsonFetcher !== null) {
            /** @var array<string, mixed>|null $response */
            $response = ($this->jsonFetcher)($url);

            return $this->admitResponse($response, $url, $cacheKey);
        }

        // [PG-194, phlix-omdb-001] Event-loop transport law: the async arm
        // only delivers while the running loop pumps during the wait spin.
        // Under the Swoole adapter TLS reads stall after the handshake, and
        // on every non-Fiber loop the sleep never yields to it at all — so
        // an https cache miss would burn the full timeout and die. Reroute
        // to the bounded blocking cURL transport instead of letting it
        // false-timeout. [phlix-omdb-010] The same gate also reroutes every
        // verify-off dispatch: an unverified stream is attacker-writable,
        // and only the cURL arm's cap is hard, so such bytes never reach the
        // async buffer. [phlix-omdb-036] And it reroutes a Fiber-labelled
        // loop whose workerman generation has no Timer::sleep, where the
        // spin would busy-block instead of yielding. The three arms are the
        // whole contract; see {@see requiresBlockingCurl()} for why that
        // makes this a superset of the host's EventLoopTls helper, not a
        // mirror of it.
        if ($this->requiresBlockingCurl($url) === true) {
            $curlRawLength = null;
            $response = $this->httpGetJsonCurl($url, $curlRawLength);

            return $this->admitResponse($response, $url, $cacheKey, $curlRawLength);
        }

        /**
         * [S-omdb-006, omdb-010] `abandoned` is declared bool (not the
         * literal's false) because the wait backstop in this same function
         * flips it to true AFTER these closures are built — the callbacks
         * read it through the by-reference capture, and the shape is the
         * contract of that shared word.
         *
         * @var array{
         *     response: array<string, mixed>|null,
         *     error: \Throwable|null,
         *     done: bool,
         *     raw_length: int|null,
         *     reached: bool,
         *     abandoned: bool
         * } $state
         */
        $state = [
            'response' => null,
            'error' => null,
            'done' => false,
            'raw_length' => null,
            'reached' => false,
            'abandoned' => false,
        ];
        $client = $this->getHttpClient();

        $client->request($url, [
            // Redirect kill-out: the key-bearing request must never be
            // re-dispatched to a Location target (an http:// downgrade or a
            // foreign host would leak the apikey). max=0 makes the vendored
            // client's guardMax() refuse the first hop through the error
            // arm; the 3xx guard below backstops any generation that does
            // not honor the key (the cURL arm carries the symmetric law
            // since [S-omdb-02]: FOLLOWLOCATION=false plus its own 3xx
            // status refusal).
            'allow_redirects' => ['max' => 0],
            'success' => function (Response $response) use (&$state, $url, $cacheKey): void {
                $status = $response->getStatusCode();
                // [S-omdb-005] A response arrived — ANY status proves the
                // route is alive, so the consecutive-failure run breaks here.
                $state['reached'] = true;
                $this->consecutiveTransportFailures = 0;
                if ($status >= 300 && $status < 400) {
                    $state['error'] = new \RuntimeException('OMDb redirect refused (HTTP ' . $status . ')');
                    $state['done'] = true;

                    return;
                }

                // [phlix-omdb-003] Throttle-class statuses (403, >=429) arm
                // the cooldown from the response code itself, before any
                // body handling: OMDb rate limits answer in HTML, and that
                // used to die in the decode sink as a near-silent null
                // feeding a 0.25 s retry storm.
                $family = self::throttleStatusFamily($status);
                if ($family !== null) {
                    $this->armThrottleCooldown($url, $status, $family, $response->getHeaderLine('Retry-After'));
                    $state['done'] = true;

                    return;
                }

                // [OMB-12] Refuse an oversize body: declared length first
                // (before buffering), then the actual length as a backstop.
                $declared = $response->getHeaderLine('Content-Length');
                if ($declared !== '' && ctype_digit($declared) && (int) $declared > self::MAX_RESPONSE_BYTES) {
                    $state['error'] = new \RuntimeException('OMDb response exceeds size cap');
                    $state['done'] = true;

                    return;
                }

                $body = $response->getBody();
                $contents = $body->getContents();
                if (strlen($contents) > self::MAX_RESPONSE_BYTES) {
                    $state['error'] = new \RuntimeException('OMDb response exceeds size cap');
                    $state['done'] = true;

                    return;
                }

                // [phlix-omdb-041] The raw byte length rides to admission
                // alongside the decoded envelope: the size check there
                // pre-rejects on it before paying serialize().
                $state['raw_length'] = strlen($contents);
                // [phlix-omdb-020] Anomalies-must-announce [PG-195]: an empty
                // 2xx body used to fall through to a silent null (zero log,
                // indistinguishable in the field from every other failure).
                // Announce once, URL redacted at the sink like every other
                // path; the caller-visible shape (null) is unchanged.
                if ($contents === '') {
                    $this->logger?->warning('OMDb returned an empty response body', [
                        'url' => $this->redactSecrets($url),
                        'status' => $status,
                    ]);
                }
                if ($contents !== '') {
                    try {
                        /** @var mixed $decoded */
                        $decoded = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
                    } catch (\JsonException $e) {
                        // [M-OMDB-12] A 200 with a non-JSON body (e.g. a
                        // Cloudflare challenge page from a transparent proxy)
                        // must never escape into client internals — route it
                        // through the error sink (message carries no URL).
                        $state['error'] = $e;
                        $state['done'] = true;

                        return;
                    }

                    if (is_array($decoded) === false) {
                        // Scalar JSON documents decode fine but are not an
                        // envelope; same sink. Body text is not echoed.
                        $state['error'] = new \RuntimeException('OMDb response body is not a JSON object');
                        $state['done'] = true;

                        return;
                    }

                    /** @var array<string, mixed> $decoded */
                    if ($state['abandoned'] === true) {
                        // [S-omdb-006, omdb-010] Late body: the caller was
                        // already abandoned at the wait deadline and holds a
                        // null, so this answer must not be dropped — route it
                        // through the normal admission choke instead of the
                        // now-unread $state. A cacheable envelope lands in
                        // the replay cache (the cache-only win: the host's
                        // next lookup costs zero quota rather than paying the
                        // same request twice), and an over-limit envelope
                        // arms its cooldown family — late arms still land,
                        // and the max() merge [omdb-009] keeps them from
                        // shortening any longer live window. Nothing awaits
                        // $state any more, so done=true here is bookkeeping.
                        $this->admitResponse($decoded, $url, $cacheKey, strlen($contents));
                        $state['done'] = true;

                        return;
                    }

                    $state['response'] = $decoded;
                }
                $state['done'] = true;
            },
            'error' => function (\Throwable $e) use (&$state): void {
                $state['error'] = $e;
                $state['done'] = true;
            },
        ]);

        $this->waitForResponse($state);

        // [PG-195] The backstop was the only silent failure class: a wedged
        // transport (no callback ever fires) resolved to null with zero log
        // output. A stalled transport must announce itself like every other
        // one does — URL redacted at the sink, same as the error arm below.
        if ($state['done'] === false) {
            // [S-omdb-006, omdb-010] Mark the abandonment BEFORE any later
            // work in this branch: the callbacks stay bound to this $state
            // by reference, and the transport keeps running — a response
            // may still arrive on a caller that has already been answered
            // null. The flag is what lets the success closure tell "late"
            // from "live" when it finally fires.
            $state['abandoned'] = true;

            $this->logger?->warning('OMDb request timed out: the HTTP transport never responded, '
                . 'so the lookup returned no result; '
                . 'check outbound network access to omdbapi.com', [
                'url' => $this->redactSecrets($url),
                'backstop_sec' => self::HTTP_TIMEOUT_SEC + 1,
            ]);

            // [S-omdb-005] A transport that never answers is the same storm
            // class as a connect refusal: count it.
            $this->noteTransportFailure($url);

            return null;
        }

        if ($state['error'] !== null) {
            $error = $state['error'];
            $errorMessage = $error instanceof \Throwable ? $error->getMessage() : 'Unknown error';
            // Both values below can carry the key-bearing request URL (the URL
            // itself, or an exception message that embeds it) — redact at the
            // sink so the secret never reaches a log stream. Review omdb__srphp C1.
            $this->logger?->warning('OMDb HTTP error', [
                'url' => $this->redactSecrets($url),
                'error' => $this->redactSecrets($errorMessage),
            ]);

            // [S-omdb-005] An error with no response ever arriving is the
            // connect/TLS/DNS class the failure counter counts; a local
            // refusal (oversize/non-JSON) rode a live route — the success
            // callback already reset the run. The redirect-cap refusal is
            // the one live-route shape that never touches that callback:
            // max=0 makes the vendored client's guardMax() throw AFTER the
            // 3xx response arrived, and Client.php routes the throw
            // straight to this arm (see the redirect kill-out above), so
            // the message is the only signal here that the route spoke.
            if ($state['reached'] === false) {
                if (self::isRedirectCapRefusal($errorMessage) === true) {
                    // The 3xx did answer: alive route, so break the run
                    // exactly as the success callback would have.
                    $this->consecutiveTransportFailures = 0;
                } else {
                    $this->noteTransportFailure($url);
                }
            }

            return null;
        }

        /** @var array<string, mixed>|null $response */
        $response = $state['response'];
        /** @var int|null $rawLength */
        $rawLength = $state['raw_length'];

        return $this->admitResponse($response, $url, $cacheKey, $rawLength);
    }

    /**
     * Admit a decoded response to the caller (and the cache) — or reject it.
     *
     * The single choke point both transports (test seam and Workerman client)
     * funnel through: a cooldown-family envelope is never cached (a day-stale
     * "not found" lie is the failure mode this prevents) and never returned
     * verbatim; it arms its family's cooldown and presents as null, matching
     * the client's existing silent-null failure taxonomy while the warning
     * log keeps it distinguishable from a real not-found. Unknown markers and
     * the per-title not-found family flow through exactly as before — the
     * split only redirects the three named families [phlix-omdb-007/009].
     * What may reach the cache at all is the envelope-eligibility law in
     * {@see isCacheableEnvelope()}, bounded by the entry-count and
     * entry-size ceilings documented at their constants ([phlix-omdb-006]).
     *
     * @param array<string, mixed>|null $response Decoded JSON body or null
     * @param string $url Request URL, for the log surface
     * @param string $cacheKey Cache slot for this URL
     * @param int|null $rawLength Raw body bytes where the transport has them
     *                            ([phlix-omdb-041]); null when a seam hands
     *                            over a pre-decoded array
     * @return array<string, mixed>|null The response, or null when rejected
     */
    private function admitResponse(?array $response, string $url, string $cacheKey, ?int $rawLength = null): ?array
    {
        if ($response === null) {
            return null;
        }

        // [phlix-omdb-021] Strip any upstream-supplied cache stamp BEFORE any
        // admission decision: '_cached_at' is private storage bookkeeping, so a
        // fresh response must never carry it — an upstream (or transparent
        // proxy) injecting the key would hand the caller a shape the replay
        // hit-path never produces. With the strip here, the stamp written below
        // is the only one the stored copy ever holds, and the value a hostile
        // body supplied can neither leak outward nor steer eviction inward.
        unset($response['_cached_at']);

        $family = self::classifyLimitFamily($response);
        if ($family !== null) {
            $this->armEnvelopeCooldown($family, $url);

            return null;
        }

        if ($this->cacheTtlSeconds > 0 && self::isCacheableEnvelope($response)) {
            // [M-OMDB-09/15/11 minors] Cache-bookkeeping law: the '_cached_at'
            // stamp lives ONLY on the stored copy — the caller receives the
            // envelope exactly as decoded, so fresh-miss and replay-hit
            // returns have identical shape (the miss path used to leak the
            // stamp). Expired entries are evicted at write time (entries
            // merely bypassed on read used to leak until process death;
            // the read path now sweeps them at sight too — [phlix-omdb-006]).
            $now = $this->clock();
            $deadline = $now - $this->cacheTtlSeconds;
            foreach ($this->cache as $key => $entry) {
                if (($entry['_cached_at'] ?? 0) <= $deadline) {
                    unset($this->cache[$key]);
                }
            }

            $stamped = $response;
            $stamped['_cached_at'] = $now;

            // [phlix-omdb-006] Byte-size ceiling: refusal of admission, never
            // refusal of the response — oversized envelopes flow to the
            // caller and simply do not occupy the cache. [phlix-omdb-041] The
            // raw body length (carried in from the transport) pre-rejects a
            // body already past the ceiling before serialize() pays the
            // O(body) tax just to confirm the refusal; the serialized-size
            // check stays the borderline arbiter (and is the only check on
            // the seam, where no raw bytes exist, $rawLength === null).
            if (
                ($rawLength === null || $rawLength <= self::MAX_CACHE_ENTRY_BYTES)
                && strlen(serialize($stamped)) <= self::MAX_CACHE_ENTRY_BYTES
            ) {
                // Re-insert at the recency end even when the slot somehow
                // still exists (a write is a use, same touch law as a hit).
                unset($this->cache[$cacheKey]);
                $this->cache[$cacheKey] = $stamped;

                // [phlix-omdb-006] Entry-count ceiling: evict from the
                // least-recently-used end until back under the cap.
                while (count($this->cache) > self::MAX_CACHE_ENTRIES) {
                    $oldest = array_key_first($this->cache);
                    if ($oldest === null) {
                        break;
                    }

                    unset($this->cache[$oldest]);
                }
            }
        }

        return $response;
    }

    /**
     * [phlix-omdb-016] Cache-slot identity: the request's STABLE half —
     * path plus query parameters minus the apikey, order-normalized.
     *
     * The apikey rides the query string, so the old md5(url) hashed it: every
     * key rotation re-keyed the whole cache and cold-started it, even though
     * OMDb returns the same body for the same request under any valid key. The
     * key stays in the outbound URL (where it belongs) and out of the slot
     * identity (where it never belonged). This client dials exactly one origin
     * ({@see API_HOST}), so path + params uniquely identify a request.
     *
     * @param string $url Absolute OMDb API URL
     */
    private function cacheKeyFor(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        $segments = (is_string($query) && $query !== '') ? explode('&', $query) : [];
        $stable = [];
        foreach ($segments as $segment) {
            $name = explode('=', $segment, 2)[0];
            if (strcasecmp(rawurldecode($name), 'apikey') === 0) {
                continue;
            }

            $stable[] = $segment;
        }

        sort($stable);

        return md5((is_string($path) ? $path : '') . '?' . implode('&', $stable));
    }

    /**
     * Whether a decoded envelope may enter the replay cache.
     *
     * [phlix-omdb-005] Default-deny law: admission requires POSITIVE proof of
     * what the envelope means — only `Response: 'True'` payloads, and within
     * `Response: 'False'` only the per-title "not found" family. A body
     * missing the Response key, or carrying a junk (missing-family,
     * non-string) value for it, proves nothing, so it never enters the cache.
     * The old law defaulted every non-'False' shape to cacheable, storing
     * unprovable bodies as if they were URL-stable truth.
     *
     * Only URL-stable truth survives a replay. Success payloads keep the
     * long-TTL design; among negatives (over-limit ones never reach here)
     * only the per-title "not found" family is cacheable — its answer
     * describes the queried title, so replay amortizes quota (deliberate
     * design, pinned by
     * test_not_found_envelope_stays_silent_and_does_not_arm_cooldown).
     *
     * [M-OMDB-11 r2] Every other `Response:'False'` shape is key-state or
     * request-state failure wearing a URL-shaped payload: an 'Invalid API
     * key.' envelope admitted at the success TTL replays the 401 lie for a
     * full day and silently shadows the repaired key. The taxonomy is
     * cache-allowlisted, so unknown and future error strings land on the
     * safe side (never cached) instead of inheriting a day of immunity.
     *
     * @param array<string, mixed> $data Decoded JSON envelope
     */
    private static function isCacheableEnvelope(array $data): bool
    {
        $response = $data['Response'] ?? null;

        if (is_string($response) === false) {
            return false;
        }

        if ($response === 'True') {
            return true;
        }

        if ($response !== 'False') {
            return false;
        }

        $error = $data['Error'] ?? null;

        if (is_string($error) === false) {
            return false;
        }

        $needle = strtolower($error);

        foreach (self::NOT_FOUND_ERROR_MARKERS as $marker) {
            if (str_contains($needle, $marker) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * [phlix-omdb-007/009] Envelope-side split of the old single-marker
     * cooldown law: classify a `Response:'False'` envelope into the cooldown
     * family its Error text names (daily / burst / auth), or null when it
     * proves no throttle — unknown markers then flow to the callers exactly
     * as they did before this step (unchanged-behavior law).
     *
     * The daily family is checked BEFORE the burst family so the compound
     * wording "daily rate limit" — a day reset — is never stolen by the bare
     * 'rate limit' substring; auth is disjoint from both and ordered between
     * them for readability only.
     *
     * @param array<string, mixed> $data Decoded JSON envelope
     */
    private static function classifyLimitFamily(array $data): ?string
    {
        if (($data['Response'] ?? '') !== 'False') {
            return null;
        }

        $error = $data['Error'] ?? null;

        if (is_string($error) === false) {
            return null;
        }

        $needle = strtolower($error);

        foreach (self::DAILY_LIMIT_ERROR_MARKERS as $marker) {
            if (str_contains($needle, $marker) === true) {
                return self::LIMIT_FAMILY_DAILY;
            }
        }

        foreach (self::AUTH_ERROR_MARKERS as $marker) {
            if (str_contains($needle, $marker) === true) {
                return self::LIMIT_FAMILY_AUTH;
            }
        }

        foreach (self::BURST_LIMIT_ERROR_MARKERS as $marker) {
            if (str_contains($needle, $marker) === true) {
                return self::LIMIT_FAMILY_BURST;
            }
        }

        return null;
    }

    /**
     * Arm the family's cooldown and emit its distinguishable announcement —
     * every envelope-side breach lands here from {@see admitResponse()}, and
     * every arming lands at the single store/announcement helper below
     * [S-omdb-02 convergence].
     */
    private function armEnvelopeCooldown(string $family, string $url): void
    {
        $now = $this->utcNow();

        if ($family === self::LIMIT_FAMILY_DAILY) {
            $this->armCooldown(
                self::nextUtcMidnight($now),
                'OMDb API key is over its daily limit; cooldown armed until the UTC day rolls over',
                $url,
            );

            return;
        }

        if ($family === self::LIMIT_FAMILY_AUTH) {
            $this->armCooldown(
                $now + self::AUTH_COOLDOWN_SEC,
                'OMDb rejected the API key (invalid key); short suppression window armed — fix or rotate the key',
                $url,
            );

            return;
        }

        $this->armCooldown(
            $now + self::BURST_COOLDOWN_SEC,
            'OMDb API key hit its per-minute rate limit; short bounded cooldown armed, not the day reset',
            $url,
        );
    }

    /**
     * [S-omdb-02 law] THE single cooldown-arming helper: every path that
     * suppresses dispatch — the three envelope families here, the
     * transport-side throttle status via {@see armThrottleCooldown()} and
     * the consecutive-transport-failure arm via
     * {@see noteTransportFailure()} —
     * stores through exactly this max() merge and announces through exactly
     * this sink, so the state lives on one property and no arming path is
     * ever silent (redacted URL, UTC instant, and duration always ride the
     * warning).
     *
     * [S-omdb-006, omdb-009] Write discipline: the store merges
     * max(existing, new) — a late-landing arm (the omdb-010 abandonment
     * path makes that shape reachable: a stale backstop-side arm arriving
     * after a longer family armed) must never shorten a live window. The
     * reset rules are unchanged: the window still expires on its own at
     * the rollover, and clearCache() never touched this store.
     *
     * [S-omdb-006, omdb-037] The merge also re-anchors the monotonic
     * deadline from the MERGED remaining, so the gate's clock domain
     * (hrtime — immune to NTP steps) tracks exactly what was announced.
     *
     * @param string $message      Family-specific distinguishable warning
     * @param string $url          Request URL, redacted at the sink
     * @param array<string, mixed> $context Additional (secret-free) context
     */
    private function armCooldown(int $until, string $message, string $url, array $context = []): void
    {
        $this->overLimitCooldownUntil = max($this->overLimitCooldownUntil, $until);

        $remaining = $this->overLimitCooldownUntil - $this->utcNow();
        $this->overLimitCooldownMonoUntil = max(
            $this->overLimitCooldownMonoUntil,
            ($this->cooldownClock)() + max(0, $remaining)
        );

        $this->logger?->warning($message, $context + [
            'url' => $this->redactSecrets($url),
            'cooldown_until_utc' => gmdate('Y-m-d H:i:s', $this->overLimitCooldownUntil),
            'cooldown_seconds' => $remaining,
        ]);
    }

    /**
     * Next UTC-midnight epoch instant after $now — the day-reset boundary
     * shared by the daily envelope family and the no-hint 429 fallback
     * (one computation, both arming paths [S-omdb-02 convergence]).
     * [S-omdb-005] reserved: the ONLY no-hint arm that reaches midnight is
     * the one whose signal actually speaks of the day allowance.
     */
    private static function nextUtcMidnight(int $now): int
    {
        return intdiv($now + self::UTC_DAY_SECONDS, self::UTC_DAY_SECONDS) * self::UTC_DAY_SECONDS;
    }

    /**
     * Transport-side throttle class: the statuses OMDb (or its edge cache)
     * uses to say "back off" — 403 and everything from 429 up
     * ([phlix-omdb-003]). Classified from the response code alone, so a
     * non-JSON rate-limit wall is handled without ever decoding it.
     *
     * [S-omdb-005] The class now carries its family: 403 (key-state
     * refusal), 429 (the rate-limit answer that speaks of the rolling
     * allowance) and the upstream bucket for everything else the old >=429
     * law covered. Membership is byte-identical to [phlix-omdb-003] — the
     * split decides only the no-hint FALLBACK arm and the log wording, never
     * which statuses arm at all. null means the status is not throttle class
     * and must keep flowing the ordinary admission laws.
     */
    private static function throttleStatusFamily(int $status): ?string
    {
        if ($status === 403) {
            return self::STATUS_FAMILY_403;
        }

        if ($status === 429) {
            return self::STATUS_FAMILY_429;
        }

        if ($status >= 429) {
            // 500/502/503/504 and the rare edge-cache codes between 429 and
            // 500 (e.g. 451): everything the old >=429 arm covered beyond
            // plain 429 keeps arming; nothing below 429 joins.
            return self::STATUS_FAMILY_5XX;
        }

        return null;
    }

    /**
     * Arm the key cooldown from a throttle status, honouring Retry-After
     * (delta-seconds or HTTP-date) within the daily bound on EVERY family —
     * the hint is parsed for all throttle statuses, not only 429
     * [S-omdb-005]. Without a hint the arm is family-shaped: only 429 keeps
     * the next-UTC-midnight arm the daily-envelope breach uses (it is the
     * only status that speaks of the allowance rolling over); 403 and the
     * upstream bucket arm the bounded {@see STATUS_COOLDOWN_SEC} window —
     * the AUTH_COOLDOWN_SEC idiom — so a refusal or an edge hiccup never
     * strands the key for the rest of the day. Each family announces through
     * its own distinguishable wording. The arming itself funnels through the
     * single helper [S-omdb-02 convergence]; the status path keeps only its
     * own arithmetic (hint or family fallback) and context (code + family +
     * hint seconds). Logs either way — the suppression is never silent
     * ([phlix-omdb-003]).
     */
    private function armThrottleCooldown(string $url, int $status, string $family, ?string $retryAfter): void
    {
        $now = $this->utcNow();
        $seconds = self::parseRetryAfterSeconds($retryAfter, $now);

        if ($seconds !== null) {
            $until = $now + min($seconds, self::UTC_DAY_SECONDS);
        } elseif ($family === self::STATUS_FAMILY_429) {
            $until = self::nextUtcMidnight($now);
        } else {
            $until = $now + self::STATUS_COOLDOWN_SEC;
        }

        $context = ['status' => $status, 'family' => $family];
        if ($seconds !== null) {
            $context['retry_after_seconds'] = min($seconds, self::UTC_DAY_SECONDS);
        }

        $this->armCooldown($until, self::throttleCooldownMessage($family, $status), $url, $context);
    }

    /**
     * [S-omdb-005] Family-distinguishable wording for the status-side arm.
     * The 429 line keeps its [phlix-omdb-003] text (it is the day-reset
     * shape); 403 and the upstream bucket name the bounded window
     * explicitly — "not the day reset" is the burst family's established
     * wording for exactly that distinction — so a log reader can tell the
     * three arms apart without decoding the status number.
     */
    private static function throttleCooldownMessage(string $family, int $status): string
    {
        if ($family === self::STATUS_FAMILY_429) {
            return 'OMDb throttled the API key (HTTP 429); '
                . 'cooldown armed without an over-limit envelope';
        }

        if ($family === self::STATUS_FAMILY_403) {
            return 'OMDb refused the API key (HTTP 403); '
                . 'short bounded cooldown armed, not the day reset';
        }

        return 'OMDb upstream answered HTTP ' . $status . '; '
            . 'short bounded cooldown armed, not the day reset';
    }

    /**
     * [S-omdb-005] Count one consecutive transport failure — the connect/
     * TLS/DNS class only: the cURL error arm when no response code came
     * back at all, the async error callback when no response ever arrived,
     * and the never-responded backstop. A live-route refusal on either arm
     * — an oversize body, or the guardMax redirect cap the vendored client
     * delivers through the error callback without the success callback ever
     * running — breaks the run instead: the route answered, and the counter
     * is not about answered routes. One or two
     * dropped round trips are network weather and keep their old shape (one
     * warning, null to the caller, no cooldown); the third in a row says the
     * endpoint is unreachable and every further dispatch is a wasted worker
     * tick, so a short bounded {@see TRANSPORT_FAILURE_COOLDOWN_SEC} window
     * arms through the same single helper [S-omdb-02 convergence]. The run
     * resets on the arm (a still-broken endpoint re-arms once per window,
     * never compounds) and on every arriving response — a 4xx or a 5xx
     * proves the route itself is alive.
     */
    private function noteTransportFailure(string $url): void
    {
        $this->consecutiveTransportFailures++;

        if ($this->consecutiveTransportFailures < self::TRANSPORT_FAILURE_THRESHOLD) {
            return;
        }

        $this->consecutiveTransportFailures = 0;

        $this->armCooldown(
            $this->utcNow() + self::TRANSPORT_FAILURE_COOLDOWN_SEC,
            'OMDb transport unreachable (' . self::TRANSPORT_FAILURE_THRESHOLD
                . ' consecutive connect/TLS/DNS failures); short bounded cooldown armed',
            $url,
        );
    }

    /**
     * [S-omdb-028, omdb-042] Cold-start grace: with no prior run info, a
     * fresh process pre-arms the daily family for {@see COLD_START_GRACE_SEC}
     * instead of rediscovering a possibly-spent key request by request — the
     * restart half of the scoped follow-up named in the class docblock. The
     * arm funnels through the single helper [S-omdb-02 convergence], so the
     * max() merge law holds: a carried live window is never shortened and
     * the announcement is never silent. When the grace expires the first
     * real dispatch carries the evidence: a throttle answer arms the true
     * day reset through the ordinary family machinery, a success proves the
     * key live and nothing further is suppressed.
     *
     * The only caller is {@see OmdbPlugin::onEnable()}, on the transport
     * that step builds — an injected client is its caller's property and a
     * warm transport was graced (or armed) before.
     */
    public function armColdStartGrace(): void
    {
        $this->armCooldown(
            $this->utcNow() + self::COLD_START_GRACE_SEC,
            'OMDb cold start without prior run state; daily family pre-armed '
                . 'for a short bounded grace window, not the day reset',
            self::API_BASE . '/?cold_start=grace',
        );
    }

    /**
     * [S-omdb-005] Recognise the guardMax redirect-cap refusal on the async
     * arm. max=0 makes the vendored client throw from inside its own success
     * handler (Request.php guardMax), and Client.php catches that throw and
     * calls the error callback directly — so this shape reaches the error
     * arm with `reached === false` even though a 3xx response DID arrive.
     * The thrown message is the only signal available at the sink, and it
     * is stable text from the vendored client (the repo's own fake models
     * the same shape). A refusal by message prefix is deliberately narrow:
     * connect/TLS/DNS errors never carry it, and any other error text keeps
     * flowing the counted class.
     */
    private static function isRedirectCapRefusal(string $errorMessage): bool
    {
        return str_starts_with($errorMessage, 'Too many redirects');
    }

    /**
     * Retry-After header value -> whole seconds, or null when the hint is
     * absent, unparseable, or a past-dated HTTP-date (a negative delta arms
     * the daily fallback instead of pretending a skewed server means "now").
     */
    private static function parseRetryAfterSeconds(?string $header, int $now): ?int
    {
        if ($header === null || $header === '') {
            return null;
        }

        if (ctype_digit($header) === true) {
            return (int) $header;
        }

        $timestamp = strtotime($header);
        if ($timestamp === false) {
            return null;
        }

        $delta = $timestamp - $now;

        return $delta >= 0 ? $delta : null;
    }

    /**
     * Wall-clock seconds since the epoch, UTC-epoch based (time()).
     *
     * The cooldown boundary is a calendar instant (UTC midnight), so it must
     * use the wall clock; the response cache deliberately keeps using the
     * monotonic {@see clock()} because it never crosses process meaning.
     */
    private function utcNow(): int
    {
        return time();
    }

    /**
     * Whether a key cooldown (daily, burst, auth, transport throttle, or
     * transport-failure — all armed through {@see armCooldown()}) is
     * currently suppressing dispatch.
     *
     * [S-omdb-006, omdb-037] The authority is the monotonic deadline
     * captured at arm time, not the wall comparison the gate used to run:
     * the midnight wall target is KEPT (it is the calendar announcement and
     * the arm's meaning), but comparing it against time() let an NTP step
     * forward release a spent key into a 429 storm and a step backward
     * strand it past its announced window. hrtime moves with real elapsed
     * time only, so neither step can open the gate early nor hold it shut
     * past the remaining that was announced at the arm.
     */
    public function isOverLimitCoolingDown(): bool
    {
        return $this->overLimitCooldownMonoUntil > ($this->cooldownClock)();
    }

    /**
     * Get or create the shared HTTP client.
     *
     * [M-OMDB-13] Library-generation contract: this plugin is TESTED against
     * the lock generation (workerman/workerman ^4.0 + http-client ^1.0) but
     * RUNS inside the host worker (workerman 5.x + http-client ^3.x). Only
     * the surface common to both generations is used: `Client::request($url,
     * $options)` with 'success'/'error' callbacks and a stream body on the
     * Response — anything generation-specific (Timer::sleep above, protocol
     * classes, option keys beyond timeout/context) is forbidden in src/,
     * with one sanctioned exception: the [phlix-omdb-012] connect_timeout
     * constructor key (see {@see httpClientOptions()} for why it earns its
     * way past this law).
     * Aligning require-dev with the host generation would re-resolve the
     * whole pinned lock (S440 audit-gate churn) — owner-gated, deliberately
     * not done in a fix lane; the seam tests pin this file's neutrality.
     *
     * [PG-194, phlix-omdb-001] The contract has a LOOP half, not just a
     * class surface: even where the API matches, async https only completes
     * while the running event loop actually pumps during the wait spin. On
     * the Swoole adapter TLS reads stall after the handshake, and on every
     * loop other than the Fiber-driven one the sleep never yields to it at
     * all (see {@see requiresBlockingCurl()}), so correctness outside that
     * one loop rides the bounded blocking cURL seam — ext-curl is declared
     * in composer.json because this arm is no longer optional on the live
     * host.
     *
     * [PG-193] TLS posture rides the constructor-level `context` key, which
     * both generations read for every https connection: lock v1
     * ConnectionPool::create() REPLACES its default (verify-off) context
     * wholesale when `context` is non-empty; host v3 array_merge()s at the
     * top level, so a provided `ssl` block likewise replaces its defaults
     * (including the peer_name v3 pre-sets). Either way the context must be
     * a COMPLETE ssl block — which is exactly what {@see tlsContext()}
     * carries. The historical `verify_ssl` constructor key is read by
     * neither generation and is retired here as the dead knob it always was.
     */
    private function getHttpClient(): Client
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }

        $this->httpClient = new Client($this->httpClientOptions());

        return $this->httpClient;
    }

    /**
     * Constructor options for the shared HTTP client.
     *
     * Generation-neutral per [M-OMDB-13] above: `timeout` and `context` are
     * the keys both vendored and host http-client generations honor.
     * Pinned in full by tests — a key or shape drift here reddens before it
     * can silently turn TLS verification back off.
     *
     * [phlix-omdb-012, NET-002] `connect_timeout` is the one exception to
     * that neutrality, admitted deliberately: the vendored pool defaults it
     * to 30 s (workerman/http-client ConnectionPool.php:47, lock gen
     * v1.0.11), so a TCP-stalled connect keeps its pool socket for three
     * times the advertised budget even though {@see waitForResponse()} has
     * already abandoned the caller at HTTP_TIMEOUT_SEC + 1 s — repeats then
     * queue behind sockets nobody is waiting for any more. 10 s restores
     * parity with the cURL arm's CURLOPT_CONNECTTIMEOUT. Host-generation
     * (~3.1) semantics are unverifiable offline, disclosed: worst case that
     * generation ignores the key and the 30 s window stands, which is the
     * status quo ante and never a longer stall.
     *
     * Known window, deliberately left open: when the rebuild policy in
     * OmdbPlugin::configure() ([M-OMDB-06] + [phlix-omdb-017]) discards a
     * self-built transport, the next build replaces the Client and the old
     * ConnectionPool goes with it UNDRAINED — sockets still connecting or
     * in flight ride out their own timeouts instead of being drained
     * first. The cure is owned by the S-omdb-013 seat; this step's
     * acceptance keeps the behavior a documented known window, and this
     * paragraph is that documentation.
     *
     * @return array<string, mixed>
     */
    private function httpClientOptions(): array
    {
        return [
            'timeout' => self::HTTP_TIMEOUT_SEC,
            'connect_timeout' => self::HTTP_TIMEOUT_SEC,
            'context' => $this->tlsContext(),
        ];
    }

    /**
     * Explicit TLS stream context — verification is never library-defaulted.
     *
     * Both http-client generations construct https connections with
     * verify_peer=false + verify_peer_name=false (+ allow_self_signed on
     * the host generation). Leaving that default in place would send the
     * apikey query parameter to any intercepting hop presenting any
     * certificate — so this seam ALWAYS passes a complete `ssl` block,
     * mirroring the host's Hub HttpClient::tlsContext() posture [PG-193].
     *
     * Verify-on (default): full chain + name validation against the system
     * trust store, with SNI/peer_name stated explicitly for the single
     * constant host this client ever dials (not relying on either
     * generation's merge/replace timing to set it).
     * Verify-off: the operator's explicit plugin-setting opt-out — the
     * deliberately insecure arm, documented at the settings surface as
     * leaking the key in cleartext-query to any intercepting hop.
     *
     * [S-omdb-012] The verify-on arm carries a protocol floor
     * (min_proto_version TLS 1.2) so a chain-valid handshake can never be
     * negotiated down to a legacy protocol; the opt-out arm stays the
     * documented all-or-nothing escape hatch, untouched by the floor.
     *
     * @return array{ssl: array<string, bool|string|int>}
     */
    private function tlsContext(): array
    {
        if ($this->useSslVerification === false) {
            return ['ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]];
        }

        return ['ssl' => [
            'peer_name' => self::API_HOST,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'min_proto_version' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ]];
    }

    /**
     * Whether the current dispatch must take the blocking cURL transport.
     *
     * THE WIDENED CONTRACT — what this predicate is now, and what it
     * replaces. An https dispatch reroutes to the bounded blocking cURL arm
     * when ANY of three independent arms holds:
     *
     * 1. the event loop is not the Fiber/Revolt adapter ([phlix-omdb-001]);
     * 2. certificate verification is off ([phlix-omdb-010]);
     * 3. the loaded workerman generation has no cooperative `Timer::sleep`
     *    at all ([phlix-omdb-036], the seam
     *    {@see $cooperativeSleepAvailable}).
     *
     * This supersedes the Swoole-only law this predicate was born with, and
     * it is NOT a string-compare mirror of the host's
     * `Phlix\Common\Http\EventLoopTls::requiresBlockingCurl()`: that server
     * helper asks only `https && $eventLoopClass === Swoole`
     * (phlix-server src/Common/Http/EventLoopTls.php), while this one is a
     * strict superset — every loop the server helper admits except the
     * Fiber-driven one (arm 1), plus the Fiber loop itself under two further
     * conditions the server class never inspects. The plugin cannot import a
     * server class, so the old "restates the same comparison" framing was
     * never literally true; asserting the mirror is what let the shipped
     * predicate drift past the registry wording. The host registry row
     * (phlix-server docs/dev/BLOCKING_IO_EXCEPTIONS.md, Exception 10,
     * registered 2026-11-12 Swoole-only) is stale against all three arms and
     * needs an addendum row; that is a server-repo edit, out of reach for a
     * plugin lane, so it is reported for closeout collection instead.
     *
     * Why each arm blocks:
     *
     * [phlix-omdb-001] The async arm is only structurally able to complete
     * when the wait spin inside {@see waitForResponse()} yields to the very
     * loop that delivers the response. The vendored host loop contract
     * (workerman v5 Timer::sleep) switches on
     * {@see \Workerman\Worker}::$eventLoopClass: only the Fiber/Revolt
     * adapter resumes the tick cooperatively while pumping its own stream
     * watchers; the Swoole adapter sleeps but its TLS reads stall after the
     * handshake (the estate event-loop TLS law, [PG-194], and production
     * pins Swoole at phlix-server start.php); every other value — empty (a
     * bare test bench), plain Select, Ev, Event, Swow — falls through to a
     * raw usleep that never pumps at all. On any of those, an https cache
     * miss used to select
     * the async arm, burn HTTP_TIMEOUT_SEC plus the +1 s backstop inside a
     * spin no callback could ever interrupt, and die null. So the async arm
     * is admitted on exactly one loop class — and only with the other two
     * arms clear; every other https dispatch reroutes to the bounded
     * blocking cURL transport. Detection of the loop stays a
     * plain string check of $eventLoopClass — the class is never loaded and
     * ext-swoole is never required here [M-OMDB-13]. Blocking the worker is
     * the registered, measured posture: a bounded ≤HTTP_TIMEOUT_SEC stall
     * on a low-frequency, quota-paced enrichment call (paced by this
     * plugin's own cooldown; the host-side ~90s SourceRateLimiter spacing
     * is belt code not present in any released server tag — see the class
     * header [phlix-omdb-008]) beats a request that can never complete.
     *
     * [phlix-omdb-010] Arm 2 is the SSL posture, not the loop: when
     * {@see tlsContext()} is in the verify-off opt-out, any intercepting hop
     * controls the bytes this client receives, and the async arm's size cap
     * ({@see MAX_RESPONSE_BYTES}) is only advisory — it fires after the
     * vendored client has already buffered the whole body. A hostile stream
     * could therefore inflate worker memory without bound before the
     * post-buffer rejection lands. The cURL arm enforces the same cap
     * mid-stream, so verify-off https dispatches reroute to it on EVERY loop
     * class, Fiber included: an attacker-controlled stream never meets the
     * async buffer. That is why turning verification off is not merely a
     * trust decision — it re-times the worker even on the one loop the async
     * arm would otherwise ride.
     *
     * [phlix-omdb-036] Arm 3 is the sleep legality, and it is INDEPENDENT of
     * arm 1: the loop class names the adapter, not the package generation.
     * A host running workerman 4's class set while $eventLoopClass says
     * Fiber passes arm 1, then every waitForResponse tick falls through the
     * {@see $timerSleep} seam to raw usleep — up to HTTP_TIMEOUT_SEC + 1 s of
     * worker-blocking busy-wait behind a loop that never pumps, which is the
     * exact 001/018 failure mode reached through the other door. Blocking is
     * the right answer there too, and it is the honest one: the async arm
     * cannot deliver on that pairing.
     */
    private function requiresBlockingCurl(string $url): bool
    {
        if (stripos($url, 'https://') !== 0) {
            return false;
        }

        // [phlix-omdb-010] Verify-off refusal arm: with certificate
        // verification disabled the upstream bytes are attacker-writable,
        // and only the cURL transport caps them as a hard bound — take it
        // regardless of the loop class.
        if ($this->useSslVerification === false) {
            return true;
        }

        // [phlix-omdb-036] Sleep-legality arm: a Fiber-labelled loop on a
        // package set without Timer::sleep would busy-block the wait spin, so
        // the async arm is admitted only where the tick can actually yield.
        if (($this->cooperativeSleepAvailable)() === false) {
            return true;
        }

        // A leading backslash (`\Workerman\Events\Fiber`) names the same
        // class; normalise it so the loop check cannot be silently bypassed.
        return ltrim((string) Worker::$eventLoopClass, '\\') !== self::FIBER_EVENT_LOOP_CLASS;
    }

    /**
     * Blocking cURL GET, decoded through the same status law and envelope law
     * as the async arm — the [PG-194] fallback transport. [S-omdb-02] made
     * that docblock claim true rather than aspirational ([phlix-omdb-004]):
     * 3xx is refused here exactly as it is on the async arm, throttle-class
     * statuses arm the cooldown from the code alone ([phlix-omdb-003]), and
     * the remaining statuses flow into the identical admission rules. Other
     * failures reach the identical redacted 'OMDb HTTP error' sink.
     *
     * @param int|null $rawLength Out: raw body bytes as received, for the
     *                            [phlix-omdb-041] admission pre-reject; left
     *                            null when no body ever arrived
     * @return array<string, mixed>|null Decoded envelope or null on failure
     */
    private function httpGetJsonCurl(string $url, ?int &$rawLength = null): ?array
    {
        /** @var array{body: string, error: string, status?: int, retry_after?: ?string} $result */
        $result = ($this->curlTransport)($url);

        if ($result['error'] !== '') {
            // cURL error text can embed the request URL — redact at the sink.
            $this->logger?->warning('OMDb HTTP error', [
                'url' => $this->redactSecrets($url),
                'error' => $this->redactSecrets($result['error']),
            ]);

            // [S-omdb-005] Count only the connect class: a transport error
            // with NO response code at all means nothing ever answered. An
            // error that carries a status (the oversize abort — libcurl
            // reads RESPONSE_CODE before the write-callback abort lands)
            // rode a live route, and the async arm treats that same event
            // as one; the both-arms-symmetric law says break the run here
            // instead of counting it.
            if (($result['status'] ?? 0) === 0) {
                $this->noteTransportFailure($url);
            } else {
                $this->consecutiveTransportFailures = 0;
            }

            return null;
        }

        // [S-omdb-005] A response arrived: any status — 4xx/5xx included —
        // proves the route is alive, so the failure run breaks here.
        $this->consecutiveTransportFailures = 0;

        // [phlix-omdb-041] The body is in hand: its byte length rides out to
        // the admission check, which pre-rejects on it before serialize().
        $rawLength = strlen($result['body']);

        // [S-omdb-02] The transport carries its own status now; a legacy
        // seam without the key reads as 0 = unknown and skips the two
        // status-class rejections below (they cannot fire without a code).
        $status = $result['status'] ?? 0;
        $retryAfter = $result['retry_after'] ?? null;

        if ($status >= 300 && $status < 400) {
            // [phlix-omdb-004] The async arm's redirect kill-out applies on
            // this transport too: a 3xx body — even a perfectly valid JSON
            // envelope — is refused, never admitted, and never cached.
            $this->logger?->warning('OMDb HTTP error', [
                'url' => $this->redactSecrets($url),
                'error' => 'OMDb redirect refused (HTTP ' . $status . ')',
            ]);

            return null;
        }

        $family = self::throttleStatusFamily($status);
        if ($family !== null) {
            // [phlix-omdb-003] Classified before size/empty/decode handling:
            // a rate-limit HTML wall arms the cooldown and announces; it is
            // NOT a JSON failure and must not be treated (or logged) as one.
            $this->armThrottleCooldown($url, $status, $family, $retryAfter);

            return null;
        }

        if (strlen($result['body']) > self::MAX_RESPONSE_BYTES) {
            $this->logger?->warning('OMDb HTTP error', [
                'url' => $this->redactSecrets($url),
                'error' => 'OMDb response exceeds size cap',
            ]);

            return null;
        }

        if ($result['body'] === '') {
            // [phlix-omdb-020] The async arm's silent null had a twin here
            // (the old comment even declared the silence intentional). Same
            // one-shot redacted announcement on this transport; [S-omdb-02]
            // finalized the result shape to {body, error, status?,
            // retry_after?}, so a transport that reports a code logs it
            // exactly like the async arm does, while a legacy status-less
            // seam announces without one. Caller-visible shape (null) is
            // unchanged.
            $context = ['url' => $this->redactSecrets($url)];
            if ($status > 0) {
                $context['status'] = $status;
            }

            $this->logger?->warning('OMDb returned an empty response body', $context);

            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($result['body'], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger?->warning('OMDb HTTP error', [
                'url' => $this->redactSecrets($url),
                'error' => $this->redactSecrets($e->getMessage()),
            ]);

            return null;
        }

        if (is_array($decoded) === false) {
            $this->logger?->warning('OMDb HTTP error', [
                'url' => $this->redactSecrets($url),
                'error' => 'OMDb response body is not a JSON object',
            ]);

            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * The real blocking round trip behind {@see $curlTransport}.
     *
     * Bounded and HTTPS-only: CURLOPT_TIMEOUT/CONNECTTIMEOUT carry the same
     * bound the async client was configured with, PROTOCOLS/REDIR_PROTOCOLS
     * keep a redirect from walking the key-bearing request down to plain
     * http, and the TLS pins answer the same operator toggle the stream
     * context does ([PG-193]) — the opt-out arm stays explicit, never a
     * library default.
     *
     * [S-omdb-02] The result carries the transport's own status code and any
     * Retry-After hint ([phlix-omdb-003/004]) so the caller can classify
     * without parsing (or trusting) the body; both are captured before the
     * handle closes, and every return path keeps the full shape.
     * [S-omdb-012] The hint is substr-capped at header-parse time, and the
     * scalar options (identity, timeouts, protocol + TLS pins) moved to the
     * pure {@see curlOptions()} seam so the guard test asserts them by value.
     *
     * [omdb-040] Reusable-handle posture, accepted-and-noted: a fresh
     * handle per dispatch is deliberate. Serial curl_reset reuse is not
     * trivially clean here — the progress/write/header callbacks bind
     * per-call by-reference state, so every reuse would have to rebind all
     * three (or risk a stale $buffer/$retryAfter leaking across requests),
     * and a handle left half-reconfigured after an abort is a worse failure
     * class than the syscall it saves on a quota-paced call.
     *
     * @return array{body: string, error: string, status: int, retry_after: ?string}
     */
    private function performCurlRequest(string $url): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['body' => '', 'error' => 'cURL init failed', 'status' => 0, 'retry_after' => null];
        }

        // [OMB-12] Bound the download without buffering past the cap: the
        // progress callback aborts on a declared/received total over the cap
        // (header check), and the write callback aborts mid-stream.
        $buffer = '';
        $cap = self::MAX_RESPONSE_BYTES;
        // [phlix-omdb-003] The rate-limit hint is a transport header, so it
        // is captured header-side, case-insensitively, last value winning;
        // the raw string is kept and parsed (bounded) by the classifier.
        $retryAfter = null;
        // [S-omdb-012] Only the stateful callbacks stay inline — they bind
        // per-call by-reference state and cannot be pure; every scalar pin
        // rides in from curlOptions().
        curl_setopt_array($handle, [
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function ($h, int $dlTotal, int $dlNow) use ($cap): int {
                return ($dlTotal > $cap || $dlNow > $cap) ? 1 : 0;
            },
            CURLOPT_WRITEFUNCTION => static function ($h, string $chunk) use (&$buffer, $cap): int {
                if (strlen($buffer) + strlen($chunk) > $cap) {
                    return 0; // short write aborts the transfer
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => static function ($h, string $header) use (&$retryAfter): int {
                if (preg_match('/^retry-after:[ \t]*(.*?)[ \t\r\n]*$/i', $header, $matches) === 1) {
                    // [S-omdb-012] Cap the hint where it is parsed: a
                    // hostile edge cache can stream an arbitrarily long
                    // value, and the raw string rides the result downstream.
                    $retryAfter = substr($matches[1], 0, self::MAX_RETRY_AFTER_CHARS);
                }

                return strlen($header);
            },
        ] + $this->curlOptions());

        $raw = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        // [phlix-omdb-004] Read the code before close: a completed transfer
        // carries it even when the body handling later refuses the answer.
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        if ($errno !== 0 || $raw === false) {
            return [
                'body' => '',
                'error' => $errno === CURLE_WRITE_ERROR || $errno === CURLE_ABORTED_BY_CALLBACK
                    ? 'OMDb response exceeds size cap'
                    : ($error !== '' ? $error : 'cURL transport error (errno ' . $errno . ')'),
                'status' => $status,
                'retry_after' => $retryAfter,
            ];
        }

        return ['body' => $buffer, 'error' => '', 'status' => $status, 'retry_after' => $retryAfter];
    }

    /**
     * Scalar options for the blocking cURL arm — the pure half of
     * {@see performCurlRequest()}'s setopt payload [S-omdb-012].
     *
     * Extracted so the guard test asserts every value by reflection instead
     * of counting source strings: changing HTTP_TIMEOUT_SEC, the protocol
     * pins or the TLS posture now reddens the value guard directly. The
     * stateful callbacks cannot live here — they bind per-call
     * by-reference state — and stay inline in the caller.
     *
     * The TLS floor is two-sided: the stream-context arm pins
     * min_proto_version TLS 1.2 in {@see tlsContext()} and this arm answers
     * with CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2 (a minimum, not a
     * cap — libcurl reads it as "TLS 1.2 or greater"), so no dispatch
     * negotiates down to a legacy protocol regardless of the verify
     * toggle. CURLOPT_USERAGENT states the plugin identity from the version
     * constants, the estate posture the musicbrainz sibling set [S-omdb-012].
     *
     * @return array<int, mixed>
     */
    private function curlOptions(): array
    {
        return [
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT_SEC,
            CURLOPT_CONNECTTIMEOUT => self::HTTP_TIMEOUT_SEC,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => $this->useSslVerification,
            CURLOPT_SSL_VERIFYHOST => $this->useSslVerification ? 2 : 0,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
        ];
    }

    /**
     * Enforce the 0.25s dispatch floor with reserve-before-yield pacing.
     *
     * [phlix-omdb-004] The slot is reserved and published SYNCHRONOUSLY,
     * before any await: slot = max(last, now) is this dispatch's earliest
     * instant, the horizon next = slot + interval is written to
     * {@see $lastRequestTimestamp} first, and only then does the coroutine
     * yield to sleep-to-slot. The old pacer slept first and stamped the
     * clock after, so two fibers entering before either slept both computed
     * the same wait and dispatched together — the floor held only for
     * strictly sequential callers. With reservation ahead of the yield,
     * every concurrent entrant sees the horizon it must wait behind, and
     * dispatch instants stay at least RATE_LIMIT_INTERVAL_SEC apart, while
     * a caller arriving after the horizon has passed (elapsed >= interval)
     * dispatches immediately. The field is a single float word: one
     * assignment, no await between the read and the publish, so it needs
     * no in-generator flag.
     *
     * [phlix-omdb-025] Best-effort, per-instance pacing — NOT quota
     * protection: the 0.25s floor is measured against THIS object's pacer
     * word ({@see self::$lastRequestTimestamp}) alone. Other worker
     * processes, sibling client instances, and any out-of-band script using
     * the same API key run uncoordinated — N workers multiply the effective
     * call rate, while OMDb's daily allowance is one shared budget across
     * every client of the key. A cross-worker shared budget is a host-side
     * concern (deferred); what this pacing does buy is protection against a
     * single instance bursting itself, and the key cooldown
     * ({@see armEnvelopeCooldown()}) is the reactive backstop that catches
     * the overshoot this cannot prevent.
     *
     * [phlix-omdb-011] Window honesty for concurrent same-key misses: the
     * single-flight registry sits AHEAD of this pacer in getByImdbId(), so
     * N coroutines bursting one id elect one leader dispatch and cost ONE
     * reserved slot here, not N. The floor therefore spaces per-key
     * dispatch leaders, not per-caller requests; distinct ids still fan
     * out and each takes its own reserved slot through this method.
     */
    private function enforceRateLimit(): void
    {
        // Reserve-before-yield [phlix-omdb-004]: the horizon publish below
        // runs with no await in its path, so it is synchronous with entry —
        // a second entrant can never observe the pre-reservation word.
        $now = $this->clock();
        $slot = max($this->lastRequestTimestamp, $now);
        $this->lastRequestTimestamp = $slot + self::RATE_LIMIT_INTERVAL_SEC;

        $sleep = $slot - $now;
        if ($sleep > 0.0) {
            ($this->timerSleep)($sleep);
        }
    }

    /**
     * Wait for an async HTTP response.
     *
     * Every tick goes through the shared {@see $timerSleep} seam — the one
     * sleep choke the host controls (cooperative Timer::sleep on v5) and
     * tests neutralize. A raw usleep here bypassed that choke and blocked
     * the worker instead of yielding.
     *
     * [phlix-omdb-018] The bound is honest wall time: the deadline is
     * derived once from the monotonic {@see $waitClock} (hrtime) and
     * re-checked every tick, so a loop that delivers its sleep late can no
     * longer stretch the block far past the advertised HTTP_TIMEOUT_SEC +
     * 1 s — the old per-tick `+= 0.01` counter only bounded the number of
     * spins, not the time they took. Tests neutralize the tick seam and
     * still drain instantly because they substitute a matching $waitClock;
     * un-neutralized, the exit is within one tick of the real deadline the
     * transport itself was configured with.
     *
     * @param array<string, mixed> $state Shared state array
     */
    private function waitForResponse(array &$state): void
    {
        $deadline = ($this->waitClock)() + self::HTTP_TIMEOUT_SEC + 1.0;

        while ($state['done'] === false && ($this->waitClock)() < $deadline) {
            ($this->timerSleep)(0.01); // 10ms tick through the seam
        }
    }

    /**
     * Clear the response cache.
     *
     * Also drops the [phlix-omdb-028] dedupe ledger: a disable (and every
     * carry-free reset) must leave zero response material resident, and the
     * next read must be free to refetch. The [phlix-omdb-011] single-flight
     * registry goes with it: a reset may not strand new callers behind an
     * in-flight leader (joiners already spinning hold the handle by
     * reference and still receive its outcome).
     *
     * @return void
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->dedup = [];
        $this->inflight = [];
    }

    /**
     * [phlix-omdb-028] Store a validated lookup under the dedupe window,
     * pruning expired slots on sight and holding the entry ceiling. Inserted
     * last so the count eviction (oldest-first) never drops the fresh entry.
     * [phlix-omdb-007] The replay cache's per-entry byte cap is the law here
     * too: an envelope serializing past {@see self::MAX_CACHE_ENTRY_BYTES}
     * is never memoized — it still reaches the caller, the slot simply stays
     * free — so worst-case residency is 32 x 64 KiB = 2 MiB, not 32 x the
     * 4 MiB transport body cap.
     *
     * @param array<string, mixed> $data Validated success envelope
     */
    private function rememberDedup(string $imdbId, array $data, float $now): void
    {
        foreach ($this->dedup as $seen => $entry) {
            if (($entry['at'] + self::DEDUP_WINDOW_SEC) <= $now) {
                unset($this->dedup[$seen]);
            }
        }

        // [phlix-omdb-007] Byte-cap law: the prune above ran regardless —
        // expired slots die on sight — but the write is skipped when the
        // envelope is larger than the ceiling a memo slot may retain.
        if (strlen(serialize($data)) > self::MAX_CACHE_ENTRY_BYTES) {
            return;
        }

        if (count($this->dedup) >= self::MAX_DEDUP_ENTRIES) {
            $oldest = array_key_first($this->dedup);
            if ($oldest !== null) {
                unset($this->dedup[$oldest]);
            }
        }

        $this->dedup[$imdbId] = ['at' => $now, 'data' => $data];
    }

    /**
     * [phlix-omdb-017] Transport fingerprint law: does THIS client serve
     * exactly these settings? OmdbPlugin::configure() asks before discarding
     * a self-built transport, so an unrelated settings write (an `enabled`
     * flip, a description edit) no longer throws away the warm cache.
     *
     * @param string|null $apiKey             Key the next transport would be built with
     * @param bool        $useSslVerification TLS posture the next transport would carry
     * @param int         $cacheTtlSeconds    Cache TTL the next transport would honor
     * @return bool True when rebuilding would produce an identical transport
     */
    public function serves(?string $apiKey, bool $useSslVerification, int $cacheTtlSeconds): bool
    {
        return $this->apiKey === $apiKey
            && $this->useSslVerification === $useSslVerification
            && $this->cacheTtlSeconds === $cacheTtlSeconds;
    }

    /**
     * [phlix-omdb-017] Snapshot the accumulated transport state so a
     * settings-driven rebuild can hand it to the fresh client through
     * {@see primeCarriedState()} instead of losing it. The apikey travels
     * only as the cooldown's ownership tag — cache slots are key-free by
     * [phlix-omdb-016], so they replay under a rotated key.
     *
     * [phlix-omdb-026] Provenance: the ONLY caller of this seam is
     * {@see OmdbPlugin::configure()} (grep-verified: plugin and tests only,
     * no host wiring) — the rebuild hand-off's private contract, not public
     * API. The payload bypasses the response-path admission law because
     * every entry was admitted through it already; a foreign caller would
     * hand primeCarriedState material that never passed that law.
     *
     * @internal
     * @return array{api_key: string, cache: array<string, array<string, mixed>>, cooldown_until: int}
     */
    public function carryState(): array
    {
        return [
            'api_key' => $this->apiKey,
            'cache' => $this->cache,
            'cooldown_until' => $this->overLimitCooldownUntil,
        ];
    }

    /**
     * [phlix-omdb-017] Prime a freshly built transport with carried state.
     *
     * Split by ownership: the response cache replays across a key rotation
     * (slots exclude the apikey by [phlix-omdb-016] — the whole point of that
     * step), but the daily-limit cooldown belongs to the key that earned it.
     * Rotating the key IS the operator's escape hatch from a spent quota, so
     * the cooldown carries only when the key did not change. Live entries
     * win slot collisions; the count ceiling is re-applied to the merge.
     *
     * [phlix-omdb-038] The carry is a point-in-time snapshot: {@see
     * carryState()} freezes the old client's state at discard time, so a
     * late arm or admit landing on the orphaned instance afterwards (an
     * in-flight request dispatched before the settings write) does not
     * carry. Bounded and rare — the cost is one re-dispatch against a
     * now-throttled key or a missed replay hit, never corruption, since
     * state objects are per-instance.
     *
     * [phlix-omdb-026] Provenance: the ONLY caller of this seam is
     * {@see OmdbPlugin::ensureApi()} completing the hand-off started by
     * {@see OmdbPlugin::configure()} (grep-verified: plugin and tests only,
     * no host wiring) — the rebuild hand-off's private contract, not public
     * API. The merge trusts its payload because carryState() is its only
     * intended producer; a foreign caller would inject material that never
     * passed the response-path admission law.
     *
     * @internal
     * @param array{api_key: string, cache: array<string, array<string, mixed>>, cooldown_until: int} $carry
     */
    public function primeCarriedState(array $carry): void
    {
        // [phlix-omdb-025] Live-wins law, matching the docblock: PHP `+`
        // keeps the LEFT operand's value on a key collision, so $this->cache
        // goes first — the fresh client's own entries (however few at the
        // one call site today) beat carried slots, never the reverse.
        $this->cache = $this->cache + $carry['cache'];
        if (count($this->cache) > self::MAX_CACHE_ENTRIES) {
            /** @var array<string, array<string, mixed>> $sliced */
            $sliced = array_slice($this->cache, -self::MAX_CACHE_ENTRIES, null, true);
            $this->cache = $sliced;
        }

        if ($carry['api_key'] === $this->apiKey) {
            $this->overLimitCooldownUntil = max($this->overLimitCooldownUntil, $carry['cooldown_until']);

            // [S-omdb-006, omdb-037] Re-anchor the monotonic gate from the
            // merged calendar target: the hand-off is same-process, so the
            // wall remaining is the true remaining, and the fresh
            // instance's gate must read the same domain every arm anchors.
            $this->overLimitCooldownMonoUntil = max(
                $this->overLimitCooldownMonoUntil,
                ($this->cooldownClock)() + max(0, $this->overLimitCooldownUntil - $this->utcNow())
            );
        }
    }
}
