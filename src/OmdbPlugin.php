<?php

/**
 * OMDb metadata provider plugin for Phlix.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb;

use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * OMDb metadata provider plugin for Phlix.
 *
 * Fetches metadata and ratings from the OMDb API for movies and TV series.
 * This is a PURE READ source: {@see getDetails()} fetches, shapes, and returns
 * data only — it performs no persistence. Ratings are emitted under the host
 * `metadata_ratings.source` ENUM values (`imdb`, `rt`); the host resolver
 * owns writing them and computing any aggregate.
 *
 * ## Features
 *
 * - IMDb ID resolution via title + year search
 * - Ratings emitted enum-safe: IMDb -> `imdb`, Rotten Tomatoes -> `rt`
 *   (Metascore has no valid ENUM member and is dropped)
 * - HTTP posture as registered: HTTPS only, and the BLOCKING cURL transport
 *   is the production arm — the async Workerman/http-client completes only
 *   under the Fiber/Revolt event loop, so every lookup on the host's Swoole
 *   loop (and on any other loop) rides the bounded blocking call. That
 *   stall is a ratified deviation, registered as Exception 10 ("OMDb plugin
 *   https lookups routed to blocking cURL") in the host's blocking-IO
 *   registry: phlix-server docs/dev/BLOCKING_IO_EXCEPTIONS.md
 * - Fixed-interval pacing (0.25s — not a setting) with response caching and
 *   daily/burst/auth cooldown families honouring Retry-After (see README for
 *   arm conditions)
 * - TLS verification toggle (advanced escape hatch — see use_ssl_verification
 *   below: off means the query-string API key is capturable in transit, and
 *   it is also a transport switch — every verify-off dispatch reroutes to the
 *   bounded blocking cURL arm on any event loop [S-omdb-010])
 * - onEnable is a cheap wire-only step: no network, no DB, never throws
 *
 * ## Configuration (plugin.json settings)
 *
 * - enabled: Enable the OMDb provider (boolean, default false)
 * - api_key: OMDb API key (string, secret) — get at https://www.omdbapi.com/apikey.aspx
 * - use_ssl_verification: Verify TLS certificates (boolean, default true) —
 *   turning it off sends the key in cleartext-query to any intercepting hop
 * - cache_ttl_seconds: Cache TTL in seconds (integer, default 86400; 0 disables caching)
 *
 * @package Phlix\Plugins\Metadata\Omdb
 * @since 0.1.0
 */
final class OmdbPlugin implements ConfigurableInterface, LifecycleInterface, MetadataSourceInterface
{
    // [S-omdb-007] The sanitize law lives in the shared FieldSanitizer trait
    // so the OmdbApi::search() parse boundary runs the SAME choke instead of
    // a second drifting copy; S-omdb-027 widens the pattern there.
    use FieldSanitizer;

    /**
     * Canonical source name used in the host priority map.
     */
    public const SOURCE_NAME = 'omdb';

    /**
     * Warning logged when a transport is built with TLS certificate
     * verification turned off. Deliberately free of setting key names and
     * credential material.
     */
    public const TLS_VERIFICATION_DISABLED_WARNING = 'OMDb TLS certificate verification is disabled: '
        . 'outbound requests and their credentials can be intercepted in transit';

    /**
     * [PG-196] Warning naming the settings whose stored type failed
     * translation. [phlix-omdb-014] A constant because the text now travels
     * two paths — the immediate configure() log when a real logger is
     * already wired, and the onEnable() replay when configure() ran against
     * a NullLogger — and the two must never drift apart. Key NAMES only:
     * a mistyped api_key value is still a secret, whatever shape it
     * arrived in.
     */
    private const REJECTED_KEYS_WARNING = 'OMDb ignored settings with the wrong value type and used '
        . 'the defaults instead; correct these settings in the OMDb plugin configuration';

    /**
     * [OMB-11] Registrable domains OMDb serves poster art from. A Poster
     * host must equal one of these or be a subdomain of one (dot-bounded,
     * so 'evilmedia-amazon.com' never matches). m.media-amazon.com is the
     * current CDN; images-na.ssl-images-amazon.com and ia.media-imdb.com
     * are the historical ones still present in long-lived cached bodies.
     * Should OMDb move its art elsewhere the failure mode is "no poster"
     * (identical to 'N/A'), never a foreign URL — extend this list then.
     *
     * @var list<non-empty-string>
     */
    private const POSTER_HOST_SUFFIXES = [
        'media-amazon.com',
        'ssl-images-amazon.com',
        'media-imdb.com',
    ];

    /**
     * Whether {@see $api} was constructed by {@see ensureApi()} (true) or
     * injected by the caller through the constructor (false). configure()
     * discards only self-built transports — injected clients are the
     * caller's property.
     */
    private bool $apiSelfBuilt = false;

    /**
     * [phlix-omdb-019] Minimum interval between operator-visible TLS opt-out
     * warnings. One warning per transport build used to mean a quiet log
     * while an insecure posture stayed active — the opposite of what an
     * escape hatch needs. The reminder now fires at most once per interval
     * across the whole lifetime of the posture (reads through ensureApi()
     * re-announce it), not per instance.
     */
    private const TLS_REMINDER_INTERVAL_SEC = 3600.0;

    /**
     * [phlix-omdb-017] Response cache + cooldown snapshot handed from a
     * discarded self-built transport to the one that replaces it; consumed
     * (and cleared) by the next ensureApi() build. [phlix-omdb-014] A
     * configure() that leaves the plugin without an API key drops it
     * immediately — ensureApi() can never prime a carry there is no key to
     * build a transport for, so holding it would pin a discarded transport's
     * whole validated cache in a "not configured" plugin.
     *
     * @var array{api_key: string, cache: array<string, array<string, mixed>>, cooldown_until: int}|null
     */
    private ?array $pendingCarry = null;

    /**
     * [phlix-omdb-014] [PG-196] rejected-key names latched by configure()
     * when the live logger was still a NullLogger (host order: configure
     * before onEnable); replayed once through the container logger by
     * onEnable() and cleared. Null when nothing is pending.
     *
     * @var list<string>|null
     */
    private ?array $pendingRejectedKeysWarning = null;

    /**
     * [phlix-omdb-019] Monotonic instant of the last TLS opt-out warning;
     * null when never warned. Rate-limits the reminder across transports —
     * the throttle guards the operator's log, not an instance's life.
     */
    private ?float $tlsWarnedAt = null;

    /**
     * @param OmdbSettings|null $settings             Initial settings (loaded from DB on enable)
     * @param LoggerInterface|null $logger            Optional PSR-3 logger
     * @param OmdbApi|null $api                       Pre-built API client (test seam)
     */
    public function __construct(
        private ?OmdbSettings $settings = null,
        private ?LoggerInterface $logger = null,
        private ?OmdbApi $api = null,
    ) {
        $this->settings ??= new OmdbSettings();
        $this->logger ??= new NullLogger();
    }

    /**
     * Configure the plugin from a settings array.
     *
     * @param array<string, mixed> $settings Key-value settings from plugins.settings_json
     * @return void
     */
    public function configure(array $settings): void
    {
        $this->settings = OmdbSettings::fromArray($settings);

        // [PG-196] Boundary drift is surfaced, not swallowed: every key whose
        // stored type failed translation landed on its fail-safe default and
        // is named here. Only key NAMES are logged — a mistyped api_key value
        // is still a secret, whatever shape it arrived in.
        //
        // [phlix-omdb-014] Lifecycle truth: the host configures BEFORE
        // onEnable() resolves the container logger, so the logger wired at
        // this moment is routinely still a NullLogger — a warning into it is
        // silence and the operator never learns which settings were ignored.
        // When that is the resolved logger, latch the names instead;
        // onEnable() replays them once through the logger that actually
        // reaches the host log. The latch always mirrors the LATEST
        // configure: a clean re-configure clears a stale drift report, and
        // once a real logger is wired the warning goes out immediately and
        // no latch is kept.
        if ($this->logger === null || $this->logger instanceof NullLogger) {
            $this->pendingRejectedKeysWarning = $this->settings->rejectedKeys === []
                ? null
                : $this->settings->rejectedKeys;
        } else {
            $this->pendingRejectedKeysWarning = null;
            if ($this->settings->rejectedKeys !== []) {
                $this->logger->warning(self::REJECTED_KEYS_WARNING, [
                    'keys' => $this->settings->rejectedKeys,
                ]);
            }
        }

        // [M-OMDB-06] + [phlix-omdb-017] Transport rebuild policy: a
        // configure() call discards the self-built transport ONLY when one of
        // the settings that transport actually serves changed — api key, TLS
        // posture, or cache TTL. Unrelated writes (an `enabled` flip, a
        // mistyped key corrected to the key already live, ...) keep the warm
        // client and its response cache + cooldown intact; the old law
        // discarded it on every configure call, silently re-opening quota
        // burn after every plugin save. When a real change lands, the
        // accumulated state is snapshotted (carryState) so the replacement
        // transport inherits it on next build — cache slots are key-free by
        // [phlix-omdb-016] and replay even across a rotation; the cooldown
        // carries only with the key that earned it. Constructor-injected
        // clients belong to the caller and survive untouched.
        if ($this->apiSelfBuilt === true && $this->api !== null) {
            $serves = $this->api->serves(
                $this->settings->apiKey,
                $this->settings->useSslVerification,
                $this->settings->cacheTtlSeconds
            );

            if ($serves === false) {
                $this->pendingCarry = $this->api->carryState();
                $this->api = null;
                $this->apiSelfBuilt = false;
            }
        }

        // [phlix-omdb-014] A carry snapshot exists to be primed into the NEXT
        // transport by ensureApi() — and ensureApi() returns null before it
        // can prime anything when no API key is configured. So a configure()
        // whose merged settings lack the key ('not configured' in either of
        // the two shapes [M-OMDB-19 law, PG-082] recognises: null or '')
        // must drop any staged carry immediately: it is the whole validated
        // cache of a discarded transport — megabytes of response body —
        // resident in a plugin that can never consume it, surviving until an
        // unrelated onDisable or process death. Same zero-residency law
        // onDisable() applies to the same material, enforced at the moment
        // the consumer becomes impossible instead of at the next teardown.
        if ($this->settings->apiKey === null || $this->settings->apiKey === '') {
            $this->pendingCarry = null;
        }
    }

    /**
     * Called by the loader once when the plugin is enabled — the cheap
     * "wire" step ONLY.
     *
     * A future boot activation (F1) calls onEnable across ~14 resident
     * workers, so this MUST be non-blocking and total-failure-free:
     *
     * - NO network I/O (no search(), no connectivity probe).
     * - NO database connection, NO migrations.
     * - NEVER throws on a missing API key.
     *
     * It only resolves a logger and runs the (network-free) transport wire-up
     * {@see ensureApi()} when a key is already present. ensureApi() is not a
     * connect step: constructing OmdbApi performs no I/O, and the first
     * request happens only when a method on the client is invoked. Reads run
     * through the same idempotent ensureApi() call. When this step BUILDS
     * the transport (a cold boot), it also pre-arms the daily-family
     * cold-start grace on it [S-omdb-028, omdb-042] — state-only, still no
     * I/O. An injected or already-live client is left alone: the grace
     * belongs to the process that has no prior run state.
     *
     * @param ContainerInterface $container Host PSR-11 container
     * @return void
     */
    public function onEnable(ContainerInterface $container): void
    {
        if ($this->logger instanceof NullLogger) {
            try {
                $logger = $container->get(LoggerInterface::class);
                $this->logger = $logger instanceof LoggerInterface ? $logger : new NullLogger();
            } catch (\Throwable) {
                $this->logger = new NullLogger();
            }
        }

        // [phlix-omdb-014] Replay the drift latched by a configure() that
        // ran against a NullLogger — the host log exists now, so the
        // operator's boundary-drift report reaches it. Names only, the same
        // law as the immediate path. The latch is consumed BEFORE logging
        // and unconditionally: onEnable is a one-shot loader step, so a
        // pending warning must never survive to be replayed a second time
        // (and if the container yielded only another NullLogger, the
        // replay is silence either way — holding the names would just
        // re-create the leak this step closes).
        if ($this->pendingRejectedKeysWarning !== null) {
            $pendingKeys = $this->pendingRejectedKeysWarning;
            $this->pendingRejectedKeysWarning = null;
            $this->logger?->warning(self::REJECTED_KEYS_WARNING, ['keys' => $pendingKeys]);
        }

        // Wire-only: construct the transport if a key is already present.
        // This performs NO network I/O — the OmdbApi constructor is inert.
        // [S-omdb-028, omdb-042] When this call BUILDS a transport (a cold
        // boot with a key), the fresh client carries no prior run state, so
        // it pre-arms the daily-family cold-start grace: a deploy that
        // erased an armed window no longer opens a request-by-request
        // re-burst against a spent key. Identity, not the apiSelfBuilt flag,
        // is the discriminator: an injected or already-live client is the
        // SAME object ensureApi() returns, and the grace belongs only to a
        // transport this enable step just constructed.
        $preExisting = $this->api;
        $api = $this->ensureApi();

        if ($api !== null && $api !== $preExisting) {
            $api->armColdStartGrace();
        }
    }

    /**
     * Idempotent transport wire-up: returns the existing client unchanged.
     * Called from {@see onEnable()} (when a key is already configured) and
     * again before every read (search/getDetails/getImages). Constructing
     * {@see OmdbApi} performs NO network I/O; the first request only happens
     * when a method on the returned client is invoked.
     *
     * @return OmdbApi|null The client, or null when no API key is configured
     */
    private function ensureApi(): ?OmdbApi
    {
        if ($this->api !== null) {
            // [phlix-omdb-019] Reuse path: while the opt-out posture stays
            // active, reads re-announce it on the reminder interval — but
            // only for self-built transports. The settings fingerprint
            // guarantees a self-built client carries the warned posture; an
            // injected client carries its own constructor posture, which the
            // opt-out setting can never reach without a rebuild (and
            // rebuilds apply only when apiSelfBuilt). Warning for an injected
            // client would attribute a posture the live transport does not
            // have — the OMB-4 build-path law was never an injected-client
            // event, and the reuse-path reminder must not become one.
            if ($this->apiSelfBuilt === true) {
                $this->maybeWarnTlsPosture();
            }

            return $this->api;
        }

        $settings = $this->settings ?? new OmdbSettings();
        $apiKey = $settings->apiKey;
        // [M-OMDB-19 law, PG-082] apiKey is declared ?string — a runtime
        // type probe is double-parsing the type system. null (never
        // configured) and '' (cleared) are the two un-configured shapes,
        // checked directly; anything else is a string by declaration.
        if ($apiKey === null || $apiKey === '') {
            return null;
        }

        $api = new OmdbApi(
            apiKey: $apiKey,
            useSslVerification: $settings->useSslVerification,
            cacheTtlSeconds: $settings->cacheTtlSeconds,
            logger: $this->logger ?? new NullLogger(),
        );

        // [phlix-omdb-017] A settings-driven rebuild inherits the discarded
        // client's warm state (OmdbApi::primeCarriedState owns the split
        // between key-free cache slots and the key-bound cooldown).
        if ($this->pendingCarry !== null) {
            $api->primeCarriedState($this->pendingCarry);
            $this->pendingCarry = null;
        }

        $this->api = $api;
        $this->apiSelfBuilt = true;

        // [OMB-4] + [phlix-omdb-019] The TLS opt-out is an advanced escape
        // hatch whose cost is the query-string credential travelling to any
        // intercepting hop. Surface it on the build path, throttled by the
        // reminder interval, so an operator sees the posture in the logs.
        // The text names no setting key and carries no context — nothing
        // secret-adjacent reaches the sink.
        $this->maybeWarnTlsPosture();

        return $this->api;
    }

    /**
     * [phlix-omdb-019] Throttled TLS opt-out reminder: while the active
     * settings turn certificate verification off, warn at most once per
     * TLS_REMINDER_INTERVAL_SEC — on the transport build AND on every later
     * read through ensureApi(). The throttle is deliberately tied to the
     * posture's lifetime, not any transport instance's: discard-and-rebuild
     * churn neither mutes nor spams the reminder.
     *
     * @return void
     */
    private function maybeWarnTlsPosture(): void
    {
        $settings = $this->settings ?? new OmdbSettings();
        if ($settings->useSslVerification !== false) {
            return;
        }

        $now = (hrtime(true) / 1_000_000_000.0);
        if (
            $this->tlsWarnedAt !== null
            && ($now - $this->tlsWarnedAt) < self::TLS_REMINDER_INTERVAL_SEC
        ) {
            return;
        }

        $this->tlsWarnedAt = $now;
        $this->logger?->warning(self::TLS_VERIFICATION_DISABLED_WARNING);
    }

    /**
     * Called by the loader once when the plugin is disabled.
     *
     * Clears the response cache and drops any staged carry snapshot.
     *
     * @return void
     */
    public function onDisable(): void
    {
        $this->api?->clearCache();

        // Zero-residency law (OmdbApi::clearCache): a disable must leave no
        // response material resident, and the next read must be free to
        // refetch. A carry staged by configure() is exactly such material —
        // the whole validated cache of a discarded transport. Dropping it
        // here closes the window where disable (or disable + re-enable)
        // between the discard and the next build would prime the snapshot
        // back in.
        $this->pendingCarry = null;
    }

    /**
     * Return the PSR-14 listener subscriptions this plugin wants.
     *
     * This plugin is invoked directly by MetadataManager via the
     * MetadataSourceInterface triad rather than through the event
     * dispatcher, so no subscriptions.
     *
     * @return array<class-string, string|callable> Always empty
     */
    public function subscribedEvents(): array
    {
        return [];
    }

    // -------------------------------------------------------------------------
    // MetadataSourceInterface — the first-class typed contract for metadata
    // providers. The host SourceRegistry registers this on plugin-enable.
    // -------------------------------------------------------------------------

    /**
     * Canonical source name for the host priority map.
     *
     * @return non-empty-string Always 'omdb'
     */
    public function sourceName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * Media types this source supports.
     *
     * @return list<non-empty-string> ['movie', 'series']
     */
    public function supportedMediaTypes(): array
    {
        return ['movie', 'series'];
    }

    /**
     * Search OMDb for items matching a free-text query.
     *
     * [phlix-omdb-002] Year-hint truth: OMDb documents its `y=` parameter as a
     * disambiguator for the single-title lookup only, so search results are
     * NOT guaranteed to be year-filtered. Every row handed back therefore
     * carries the upstream `year` (and `type`) as ADVISORY extras: the
     * canonical shared search-row contract documents {id, title, ...} with NO
     * extras allowance, so host consumers are not required to read them and a
     * consumer that binds only `id` breaks nothing. The README's "match the
     * returned year" instruction is satisfiable only while they cross this
     * boundary. [S-omdb-023, omdb-023] the API layer additionally ranks
     * Year-prefix matches ahead of a mismatched raw first row when the
     * options carry an int year, so a first-row binding lands on the hinted
     * year whenever page 1 carries one. Widening the canonical @return to
     * allow these extras (and year int-or-null) is an owner-gated
     * phlix-shared proposal, banked as a closeout report row.
     *
     * @param string $query Free-text query (e.g., a title parsed from a filename)
     * @param array<string, mixed> $options Optional hints; ONLY 'year' (int)
     *        is honored — OMDb search takes no language parameter, so a
     *        'language' hint is silently not forwarded
     * @return list<array{id: non-empty-string, title: string, year: string, type: string}>
     */
    public function search(string $query, array $options = []): array
    {
        $settings = $this->settings ?? new OmdbSettings();
        if ($settings->isConfigured() === false) {
            return [];
        }
        $api = $this->ensureApi();
        if ($api === null) {
            return [];
        }

        $year = null;
        if (isset($options['year']) && is_int($options['year'])) {
            $year = $options['year'];
        }

        $results = $api->search($query, $year);

        // [M-OMDB-19 minor] OmdbApi::search() is the parse boundary: rows
        // arrive typed (imdb_id is a guaranteed non-empty string; title, year
        // and type are guaranteed strings). Map directly — the old per-row
        // is_array/is_string re-validation double-parsed what the API layer
        // already proved.
        // [S-omdb-007] The guarantee now extends to CLEANLINESS: ids are
        // format-gated and row strings ride the shared FieldSanitizer choke
        // at that boundary, so what crosses here is sanitized once, upstream.
        // [phlix-omdb-002] year and type cross the boundary with the row;
        // dropping them made the documented year-filter contract unfulfillable.
        $items = [];
        foreach ($results as $result) {
            /** @var array{id: non-empty-string, title: string, year: string, type: string} $entry */
            $entry = [
                'id' => $result['imdb_id'],
                'title' => $result['title'],
                'year' => $result['year'],
                'type' => $result['type'],
            ];

            $items[] = $entry;
        }

        return $items;
    }

    /**
     * Fetch the full metadata record for an IMDb ID.
     *
     * This is a PURE READ: fetch, shape, return. It performs NO persistence
     * and ignores any `media_item_id` hint — the host resolver owns the
     * media_item_id and drives writing ratings/fields into the DB. Results are
     * intended to merge UNDER TMDB (gap-fill only).
     *
     * [S-omdb-001] The emitted key vocabulary is the host's canonical wire
     * surface — the keys FieldMappers::fromGeneric() reads (title, overview,
     * genres, year, runtime, official_rating, director, actors, poster_url,
     * external_ids) plus the `ratings` leg PluginSourceConsultation::
     * extractRatings() consumes — mirroring the anidb sibling. The payload
     * is BUILT BY OMISSION: a key is present only when it carries a usable
     * value; 'N/A' sentinels, junk shapes and unparseable numbers leave the
     * key ABSENT (never a '' placeholder), so the host's "missing !=
     * present-but-empty" contract survives the hop. OMDb-native extras
     * (Writer, Language, Country, Awards, Released, Type) have no consumer
     * on the generic path and are deliberately not emitted; a future step
     * that wants them must ride a documented advisory key the host safely
     * ignores.
     *
     * Ratings are emitted enum-safe for `metadata_ratings.source`
     * (allowed: imdb, tmdb, rt, aggregate): IMDb -> `imdb`,
     * Rotten Tomatoes -> `rt`. Metascore is DROPPED (no valid ENUM member),
     * and no plugin-local aggregate is computed.
     *
     * @param string $externalId IMDb ID from search() (e.g., "tt0120737")
     * @param array<string, mixed> $options Optional hints such as language
     * @return array<string, mixed> Detailed metadata, or [] when not found
     */
    public function getDetails(string $externalId, array $options = []): array
    {
        $settings = $this->settings ?? new OmdbSettings();
        if ($settings->isConfigured() === false) {
            return [];
        }
        $api = $this->ensureApi();
        if ($api === null) {
            return [];
        }

        $details = $api->getByImdbId($externalId);
        if ($details === null) {
            return [];
        }

        $ratings = OmdbApi::extractRatings($details);

        // Emit ratings ONLY under valid metadata_ratings.source ENUM values.
        // Metascore is intentionally omitted (no valid ENUM member) and no
        // aggregate is computed here — the host resolver owns aggregation.
        $ratingList = [];
        if ($ratings['imdb'] !== null) {
            $ratingList[] = ['source' => 'imdb', 'score' => $ratings['imdb']];
        }
        if ($ratings['rotten_tomatoes'] !== null) {
            $ratingList[] = ['source' => 'rt', 'score' => $ratings['rotten_tomatoes']];
        }

        // [S-omdb-001] Build the payload by omission: every canonical key is
        // added only when it carries a usable value, so an 'N/A' sentinel,
        // junk shape or unparseable number leaves the key ABSENT — never a
        // '' placeholder (the host's Builder treats present-but-empty as
        // data). Values keep textField()'s control-byte strip and byte cap.
        $out = [];

        // The canonical id leg: FieldMappers reads external_ids (a
        // stringMap), not a top-level imdb_id. The id is the fetch key we
        // were handed, so it is present whenever that key is non-empty.
        if ($externalId !== '') {
            $out['external_ids'] = ['imdb' => $externalId];
        }

        $title = self::textField($details, 'Title');
        if ($title !== '') {
            $out['title'] = $title;
        }

        // OMDb 'Plot' is the host's canonical synopsis key, overview.
        $plot = self::textField($details, 'Plot');
        if ($plot !== '') {
            $out['overview'] = $plot;
        }

        // genres/actors are list-typed on the host side (stringList /
        // actorNames drop non-array payloads entirely), so the comma-joined
        // OMDb strings are split and each member passes the same sentinel
        // gate as a whole value: 'Drama, N/A' yields ['Drama'].
        $genres = self::commaList(self::textField($details, 'Genre'));
        if ($genres !== []) {
            $out['genres'] = $genres;
        }

        $actors = self::commaList(self::textField($details, 'Actors'));
        if ($actors !== []) {
            $out['actors'] = $actors;
        }

        // year and runtime are int-typed on the host side. Only an honest
        // parse is coerced: a bare 4-digit year becomes its int, "148 min"
        // becomes 148; a series range like "2013–2020" (or "2013-") is NOT
        // a year and is omitted rather than coerced to its first digits.
        $year = trim(self::textField($details, 'Year'));
        if (preg_match('/^\d{4}$/', $year) === 1) {
            $out['year'] = (int) $year;
        }
        if (preg_match('/^\s*(\d+)(?:\s*min)?\s*$/', self::textField($details, 'Runtime'), $m) === 1) {
            $out['runtime'] = (int) $m[1];
        }

        // OMDb 'Rated' (MPAA) is the canonical official_rating.
        $rated = self::textField($details, 'Rated');
        if ($rated !== '') {
            $out['official_rating'] = $rated;
        }

        $director = self::textField($details, 'Director');
        if ($director !== '') {
            $out['director'] = $director;
        }

        $poster = self::posterUrl($details);
        if ($poster !== '') {
            $out['poster_url'] = $poster;
        }

        if ($ratingList !== []) {
            $out['ratings'] = $ratingList;
        }

        // OMDb extras with no consumer on the host's generic path —
        // Writer, Language, Country, Awards, Released, Type — are not
        // emitted (see the wire-surface note on getDetails()).
        return $out;
    }

    /**
     * Split a comma-joined OMDb string (Genre, Actors) into a clean list.
     *
     * Members are trimmed; blank members and whole-value 'N/A' members are
     * dropped (the same folded gate textField() applies to the whole
     * value); duplicates collapse keeping first occurrence. The input is
     * already control-stripped and byte-capped by textField().
     *
     * @return list<string>
     */
    private static function commaList(string $value): array
    {
        $out = [];
        foreach (explode(',', $value) as $member) {
            $member = trim($member);
            if ($member === '' || strcasecmp($member, 'N/A') === 0) {
                continue;
            }
            if (!in_array($member, $out, true)) {
                $out[] = $member;
            }
        }

        return $out;
    }

    /**
     * Sanitize a Poster URL for emission.
     *
     * Real OMDb serves art only over HTTPS from the Amazon/IMDb image CDN
     * (https://m.media-amazon.com/images/M/...@@._V1_SX300.jpg), and the
     * value flows onward to host persistence and eventually a browser/TV
     * image loader. The textField() sentinel gate plus a strict shape are
     * required; anything else maps to '' exactly like 'N/A' does:
     *
     *  - scheme: lowercase `https://` only — 'http://' (key-adjacent
     *    traffic downgrade), 'javascript:', 'file:', uppercase variants and
     *    every other shape are rejected (fail-closed against casing tricks);
     *  - authority: a bare lowercase DNS hostname and nothing else — every
     *    dot-separated label non-empty and alphanumeric-edged (no '..', no
     *    leading/trailing '-' in a label), no userinfo ('user:pass@',
     *    'cdn@evil'), no port, no IP literal, no trailing dot, and it must be
     *    followed by a '/' path, so '?', '#'
     *    and '\' can never re-split the authority in a lenient URL parser;
     *  - host: one of {@see POSTER_HOST_SUFFIXES} or a dot-bounded
     *    subdomain of one;
     *  - path: no whitespace, control bytes or backslashes ('@' is allowed
     *    here because canonical poster paths carry '@@').
     *
     * [OMB-11] Adjudication — host allowlist over a "host must validate"
     * comment: both are fail-closed, but only the allowlist keeps the
     * decision with the one component that knows where OMDb art lives.
     * The host resolver persists provider URLs generically and has no
     * per-provider host knowledge, so a comment would hand it a rule it
     * cannot enforce. The cost (a future OMDb CDN move drops posters to ''
     * until the suffix list is extended) is a missing image, never a
     * foreign one.
     *
     * @param array<string, mixed> $details
     */
    private static function posterUrl(array $details): string
    {
        $value = self::textField($details, 'Poster');

        $label = '[a-z0-9](?:[a-z0-9-]*[a-z0-9])?';
        $shape = '~^https://((?:' . $label . '\.)*' . $label . ')/[^\x00-\x20\x7f\\\\]*$~D';
        if (preg_match($shape, $value, $m) !== 1) {
            return '';
        }

        $host = $m[1];
        foreach (self::POSTER_HOST_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Fetch image URLs for an IMDb ID.
     *
     * OMDb only provides a single poster image, no backdrops or fanart.
     *
     * @param string $externalId The external id from search()
     * @return array<string, list<array{url: non-empty-string, width?: int, height?: int}>> Images keyed by type
     */
    public function getImages(string $externalId): array
    {
        $settings = $this->settings ?? new OmdbSettings();
        if ($settings->isConfigured() === false) {
            return [];
        }
        $api = $this->ensureApi();
        if ($api === null) {
            return [];
        }

        $details = $api->getByImdbId($externalId);
        if ($details === null) {
            return [];
        }

        // [M-OMDB-07 minor] [OMB-11] Same gate as getDetails(): only a
        // strict https Poster on an OMDb art CDN host yields an image;
        // sentinel/junk/scheme-shapeshifters/userinfo/port/foreign -> [].
        $poster = self::posterUrl($details);
        if ($poster === '') {
            return [];
        }

        return [
            'poster' => [
                ['url' => $poster],
            ],
        ];
    }

    /**
     * Get the current settings.
     *
     * @return OmdbSettings
     */
    public function getSettings(): OmdbSettings
    {
        return $this->settings ?? new OmdbSettings();
    }
}
