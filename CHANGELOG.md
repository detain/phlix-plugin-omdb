# Changelog — phlix-plugin-omdb

All notable changes to this plugin are documented here. The format follows
Keep a Changelog; versions follow SemVer.

## [Unreleased]

Nothing has landed since the 0.4.0 cut (`6f47223`) that is not recorded in
the section below — the post-cut legs S-omdb-02/04/06/13 and the `f768a1b`
venue cure are all folded into [0.4.0].

## [0.4.0] — prepared 2026-12-03, not yet tagged

`plugin.json` declares version **0.4.0** (release cut `6f47223`). The newest
published git tag is `v0.3.0`; **0.4.0 is not tagged yet** — the owner's
tag/push ritual applies, and until then this section names the prepared
release rather than a shipped one. Entries below are the changelog bank
folds (verbatim, sorted filename order) followed by the wave-summary rows
naming each landed step S-omdb-01..S-omdb-24 and the release itself.

- transport-side status classification on both arms [phlix-omdb-003, phlix-omdb-004] — the blocking cURL arm now reads the HTTP status (and Retry-After header) off the transport itself: a 3xx is refused with the same "OMDb redirect refused (HTTP N)" envelope law as the async arm (body never admitted, nothing cached), and throttle-class codes (403, >= 429) arm the key cooldown from the status alone without needing the over-limit JSON marker, honoring a Retry-After delta-seconds or HTTP-date hint clamped to the daily bound and falling back to the UTC-midnight arm. A rate-limit HTML wall is now announced and suppressed instead of decoding into a silent null and retry-storming at the pacing floor; empty-curl-body warnings carry the status when the transport provides one. OmdbFakeHttpClient gained an arbitrary-status success arm (default 200, all existing pins unchanged) for both-arm testing.

- redactSecrets: minimum-length guard on the bare-literal key pass [phlix-omdb-023] — a configured key of 1-2 bytes was masked at every substring occurrence, shredding whole log lines; short keys are now masked only at whole-token boundaries (message stays intact except where the key stands alone as a token) while realistic keys (>= 3 bytes; OMDb issues far longer) keep the full literal scrub.

- CI: tests/ now under strict static gates. `phpstan-tests.neon` analyses
  tests/ at level 9 with zero ignoreErrors; the 101 latent errors the loose
  posture hid are cured honestly (narrowed fetcher-closure returns, guarded
  reflection reads, string-parsing helpers replacing silent `(string)` casts).
  `phpcs-tests.xml` enforces PSR12 over tests/ excluding only the
  census-justified PSR1.Methods.CamelCapsMethodName snake_case family
  (216 seats, house test-naming convention). `composer test` /
  `composer phpstan-tests` / `composer phpcs-tests` entry points added;
  both gates run in CI in the phpunit job ahead of the untouched
  composer-audit job.

- prose tidy-batch [phlix-omdb-038] — api_key setting label is now "OMDb API key" (estate casing; siblings use "Last.fm API key"/"OpenSubtitles API key"); the enabled description no longer restates the toggle ("Turns OMDb rating lookups on or off" -> "Master on/off for OMDb enrichment", the sibling template); getByImdbId docblock "non-conforming strings fail to null" rephrased to the idiomatic "return null". README settings table mirrored verbatim per the plugin.json-copy law; no behavior change.

- release 0.4.0: plugin.json version bumped 0.3.0 -> 0.4.0. phlix_min_server_version is DELIBERATELY HELD at 1.2.0 per the S-omdb-18/S-omdb-24 release note — it may only move when phlix-server tags a release that actually ships SourceRateLimiter; until then the plugin's own cooldown is the only daily-budget guard and README/OmdbApi keep the belt-is-unreleased wording.
- 0.4.0 (review wave S-omdb-01..S-omdb-24): async transport law — Fiber-only dispatch with an honest hrtime wait bound [S-omdb-01]; transport retention policy, throttled TLS reminder, ttl=0 dedupe [S-omdb-11]; empty 200 response bodies announced with a redacted warning [S-omdb-07].
- 0.4.0: cache & stamp hygiene — default-deny cache admission, LRU ceilings, apikey-free slot identity [S-omdb-05]; stale-stamp expiry idiom plus depth-guard vectors on both transports [S-omdb-12].
- 0.4.0: data shaping — year/type carried through the search boundary [S-omdb-08]; control bytes sanitized and textField capped, first-valid ratings, N/A id search filter [S-omdb-09]; redactSecrets minimum-length guard on the bare-literal key pass [S-omdb-10].
- 0.4.0: dependencies & guards — detain/phlix-shared pin widened to cover the estate 0.58/0.59 generations [S-omdb-14]; dev-stub signature-parity guard for shared contracts [S-omdb-15]; strict phpstan+phpcs gates over tests/ [S-omdb-16]; manifest parity guard binding plugin.json, OmdbSettings and README [S-omdb-17].
- 0.4.0: documentation truth pass — min_server_version honesty (belt is unreleased host code) [S-omdb-18]; quickstart names the enabled toggle as a second switch [S-omdb-19]; registered HTTP posture lead with Exception 10 cross-reference [S-omdb-20]; per-instance pacing and page-1-only search disclosed [S-omdb-21]; label casing, enabled-description template and return-null phrasing [S-omdb-22]; host-provided workerman/http-client runtime disclosed [S-omdb-24].
- 0.4.0: transport hardening — status-side 3xx refusal and throttle-class cooldown arming on both arms (detail fold above) [S-omdb-02]; cooldown differentiation splitting rate-limit markers into daily (UTC-midnight reset) versus per-minute burst (bounded short suppression) families, plus an auth-failure marker family making an invalid-key envelope announce a redacted warning and a short cooldown instead of the permanently-silent null [S-omdb-04]; the response size cap's true bounds stated per transport (cURL mid-stream hard versus async post-buffer advisory) and the async arm refused outright when TLS verification is off, so a MITM can never feed the advisory-capped buffer [S-omdb-06].
- 0.4.0: test & attribution legs — OmdbCapturingLogger keeps the PSR-3 level on every record so warning-versus-info announcements are pinned by level, not message shape [S-omdb-03]; TLS-verify=ON rejection pinned with a behavioral localhost-TLS round-trip against the self-signed fixture replacing source-string regex pins as the sole evidence (the leg's fixture argv later rides an explicit `$_SERVER` seam — level-9 maybe-undefined cure on the PHP 8.5 CI venue, `f768a1b`) [S-omdb-13]; OMDb data attribution and the CC BY-NC 4.0 non-commercial notice added to README, separating MIT code licensing from data terms [S-omdb-23].

