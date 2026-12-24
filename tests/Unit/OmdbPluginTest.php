<?php

/**
 * Unit tests for OmdbPlugin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb\Tests;

use Phlix\Plugins\Metadata\Omdb\OmdbApi;
use Phlix\Plugins\Metadata\Omdb\OmdbPlugin;
use Phlix\Plugins\Metadata\Omdb\OmdbSettings;
use Phlix\Plugins\Metadata\Omdb\Tests\Support\OmdbCapturingLogger;
use Phlix\Shared\Plugin\ConfigurableInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class OmdbPluginTest extends TestCase
{
    public function test_subscribed_events_is_empty(): void
    {
        $plugin = new OmdbPlugin();

        $this->assertSame([], $plugin->subscribedEvents());
    }

    public function test_source_name_returns_omdb(): void
    {
        $plugin = new OmdbPlugin();

        $this->assertSame('omdb', $plugin->sourceName());
    }

    public function test_supported_media_types_returns_movie_and_series(): void
    {
        $plugin = new OmdbPlugin();

        $this->assertSame(['movie', 'series'], $plugin->supportedMediaTypes());
    }

    public function test_settings_defaults(): void
    {
        $plugin = new OmdbPlugin();
        $settings = $plugin->getSettings();

        $this->assertFalse($settings->enabled);
        $this->assertNull($settings->apiKey);
        $this->assertTrue($settings->useSslVerification);
        $this->assertSame(86400, $settings->cacheTtlSeconds);
    }

    public function test_isConfigured_returns_false_when_disabled(): void
    {
        $settings = new OmdbSettings(enabled: false, apiKey: 'test_key');
        $plugin = new OmdbPlugin(settings: $settings);

        $this->assertFalse($settings->isConfigured());
    }

    public function test_isConfigured_returns_false_when_no_api_key(): void
    {
        $settings = new OmdbSettings(enabled: true, apiKey: null);
        $plugin = new OmdbPlugin(settings: $settings);

        $this->assertFalse($settings->isConfigured());
    }

    public function test_isConfigured_returns_true_when_enabled_with_api_key(): void
    {
        $settings = new OmdbSettings(enabled: true, apiKey: 'test_key');
        $plugin = new OmdbPlugin(settings: $settings);

        $this->assertTrue($settings->isConfigured());
    }

    public function test_search_returns_empty_when_not_configured(): void
    {
        $plugin = new OmdbPlugin();

        $results = $plugin->search('Inception', []);

        $this->assertSame([], $results);
    }

    public function test_getDetails_returns_empty_when_not_configured(): void
    {
        $plugin = new OmdbPlugin();

        $result = $plugin->getDetails('tt1375666', []);

        $this->assertSame([], $result);
    }

    public function test_getImages_returns_empty_when_not_configured(): void
    {
        $plugin = new OmdbPlugin();

        $result = $plugin->getImages('tt1375666');

        $this->assertSame([], $result);
    }

    public function test_implements_configurable_interface(): void
    {
        $plugin = new OmdbPlugin();

        $this->assertInstanceOf(ConfigurableInterface::class, $plugin);
    }

    public function test_configure_updates_settings(): void
    {
        $plugin = new OmdbPlugin();
        $this->assertFalse($plugin->getSettings()->enabled);

        $plugin->configure([
            'enabled' => true,
            'api_key' => 'my_secret_key',
            'use_ssl_verification' => false,
            'cache_ttl_seconds' => 3600,
        ]);

        $settings = $plugin->getSettings();
        $this->assertTrue($settings->enabled);
        $this->assertSame('my_secret_key', $settings->apiKey);
        $this->assertFalse($settings->useSslVerification);
        $this->assertSame(3600, $settings->cacheTtlSeconds);
    }

    // -------------------------------------------------------------------------
    // onEnable is a cheap, non-blocking wire-only step (F1 boot safety).
    // -------------------------------------------------------------------------

    /**
     * Consequence: onEnable NEVER throws when the API key is missing — a
     * boot activation across ~14 workers must not hang or throw.
     */
    public function test_onEnable_does_not_throw_when_api_key_missing(): void
    {
        $plugin = new OmdbPlugin();

        $plugin->onEnable($this->makeContainer());

        // [OMB-15] Reaching this line proves no throw; the observable
        // contract is that no transport was wired without a key.
        $this->assertNull($this->apiOf($plugin), 'onEnable must not wire a transport without an API key');
    }

    /**
     * Consequence: with a key configured, onEnable runs the wire step and
     * the plugin holds a self-built transport afterwards.
     */
    public function test_onEnable_wires_the_transport_when_api_key_present(): void
    {
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'));
        $this->assertNull($this->apiOf($plugin));

        $plugin->onEnable($this->makeContainer());

        $this->assertInstanceOf(OmdbApi::class, $this->apiOf($plugin));
    }

    /**
     * Consequence: onEnable performs ZERO HTTP requests (no connectivity
     * probe, no search()) even when fully configured.
     */
    public function test_onEnable_performs_zero_http(): void
    {
        $calls = 0;
        $fetcher = static function (string $url) use (&$calls): array {
            $calls++;
            return ['Response' => 'True', 'Search' => []];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);

        $plugin->onEnable($this->makeContainer());

        $this->assertSame(0, $calls, 'onEnable must perform zero HTTP requests');
    }

    /**
     * [S-omdb-028, omdb-042] A cold boot (onEnable builds the transport)
     * pre-arms the daily-family grace on the client it just constructed:
     * state-only, the zero-HTTP law above stays green, and the first lookup
     * through the plugin is suppressed instead of burning a possibly-spent
     * key.
     */
    public function test_onEnable_arms_cold_start_grace_on_the_built_transport(): void
    {
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'));

        $plugin->onEnable($this->makeContainer());

        $api = $this->apiOf($plugin);
        $this->assertInstanceOf(OmdbApi::class, $api);
        $this->assertTrue(
            $api->isOverLimitCoolingDown(),
            'the transport built by a cold onEnable must carry the grace arm',
        );
    }

    /**
     * [S-omdb-028, omdb-042] The grace belongs to a transport this enable
     * step built. A caller-injected client is its caller's property — it may
     * already be warm or already armed — and onEnable must not pre-arm it.
     */
    public function test_onEnable_does_not_grace_an_injected_client(): void
    {
        $api = new OmdbApi('key', true, 0);
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);

        $plugin->onEnable($this->makeContainer());

        $this->assertSame($api, $this->apiOf($plugin));
        $this->assertFalse(
            $api->isOverLimitCoolingDown(),
            'an injected transport must not be armed by the enable step',
        );
    }

    // -------------------------------------------------------------------------
    // getDetails is a PURE READ with enum-safe rating sources (F2 gap-fill).
    // -------------------------------------------------------------------------

    /**
     * Consequence: getDetails emits ratings ONLY under valid
     * metadata_ratings.source ENUM values (imdb, rt). A metacritic/metascore
     * source or a plugin-local 'omdb'/'aggregate' source is NEVER emitted.
     */
    public function test_getDetails_emits_only_enum_safe_rating_sources(): void
    {
        $plugin = $this->makeConfiguredPluginWithDetails([
            'Response' => 'True',
            'Title' => 'Inception',
            'imdbRating' => '8.8',
            'Ratings' => [
                ['Source' => 'Internet Movie Database', 'Value' => '8.8/10'],
                ['Source' => 'Rotten Tomatoes', 'Value' => '87%'],
                ['Source' => 'Metacritic', 'Value' => '74/100'],
            ],
        ]);

        $result = $plugin->getDetails('tt1375666');

        $this->assertArrayHasKey('ratings', $result);
        $this->assertIsArray($result['ratings']);
        $sources = array_column($result['ratings'], 'source');

        $this->assertContains('imdb', $sources);
        $this->assertContains('rt', $sources);
        $this->assertNotContains('metacritic', $sources);
        $this->assertNotContains('metascore', $sources);
        $this->assertNotContains('omdb', $sources);
        $this->assertNotContains('aggregate', $sources);
        $ratings = $result['ratings'] ?? null;
        if (!is_array($ratings)) {
            $this->fail('getDetails must expose a ratings list');
        }
        $this->assertCount(2, $ratings);
    }

    /**
     * Consequence: Metascore is dropped entirely — it appears neither as a
     * rating source nor as a top-level 'metascore' field. With no enum-safe
     * rating left, the [S-omdb-001] built-by-omission law leaves the whole
     * 'ratings' key ABSENT (an empty list carries nothing for the host's
     * extractRatings() loop).
     */
    public function test_getDetails_drops_metascore(): void
    {
        $plugin = $this->makeConfiguredPluginWithDetails([
            'Response' => 'True',
            'Title' => 'Inception',
            'Ratings' => [
                ['Source' => 'Metacritic', 'Value' => '74/100'],
            ],
        ]);

        $result = $plugin->getDetails('tt1375666');

        $this->assertArrayNotHasKey('metascore', $result);
        $this->assertArrayNotHasKey('ratings', $result);
    }

    /**
     * Consequence: getDetails is a pure read — the media_item_id hint is
     * ignored and does not change the output (no persistence path).
     */
    public function test_getDetails_ignores_media_item_id(): void
    {
        $details = [
            'Response' => 'True',
            'Title' => 'Inception',
            'imdbRating' => '8.8',
            'Ratings' => [],
        ];

        $withoutId = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');
        $withId = $this->makeConfiguredPluginWithDetails($details)
            ->getDetails('tt1375666', ['media_item_id' => 'some-uuid']);

        $this->assertSame($withoutId, $withId);
    }

    /**
     * Consequence: the plugin no longer depends on any persistence collaborator
     * (RatingIngester / DB Connection) — ingestion is host-driven (F2).
     */
    public function test_constructor_has_no_persistence_dependency(): void
    {
        $ctor = (new \ReflectionClass(OmdbPlugin::class))->getConstructor();
        $this->assertNotNull($ctor);

        $names = array_map(
            static fn(\ReflectionParameter $p): string => $p->getName(),
            $ctor->getParameters()
        );

        $this->assertNotContains('ingester', $names);
        $this->assertContains('settings', $names);
        $this->assertContains('api', $names);
    }

    // -------------------------------------------------------------------------
    // search() returns structured results when configured
    // -------------------------------------------------------------------------

    /**
     * Consequence: search() returns properly structured results with id,
     * title, year and type.
     */
    public function test_search_returns_formatted_results(): void
    {
        $plugin = $this->makeConfiguredPluginWithSearch([
            ['imdb_id' => 'tt1375666', 'title' => 'Inception', 'year' => '2010', 'type' => 'movie'],
            ['imdb_id' => 'tt0816692', 'title' => 'Interstellar', 'year' => '2014', 'type' => 'movie'],
        ]);

        $results = $plugin->search('Inception');

        $this->assertCount(2, $results);
        $this->assertSame('tt1375666', $results[0]['id']);
        $this->assertSame('Inception', $results[0]['title']);
        $this->assertSame('2010', $results[0]['year']);
        $this->assertSame('movie', $results[0]['type']);
    }

    /**
     * [phlix-omdb-002] Pin the boundary key-set. The README (and the API
     * layer's year-hint docblock) instruct callers to strict-filter on the
     * returned `year`; that instruction is only true while every row
     * MetadataSourceInterface callers receive carries id + title + year +
     * type. Exact-shape assertions make silent re-dropping of those keys
     * impossible to reintroduce unnoticed. The 'N/A' row is deliberate:
     * year/type are upstream strings passed through verbatim (unlike
     * getDetails(), the search boundary does not sentinel-sanitize).
     */
    public function test_search_boundary_rows_carry_id_title_year_type(): void
    {
        $plugin = $this->makeConfiguredPluginWithSearch([
            ['imdb_id' => 'tt1375666', 'title' => 'Inception', 'year' => '2010', 'type' => 'movie'],
            ['imdb_id' => 'tt0957970', 'title' => 'Inception: IMAX', 'year' => 'N/A', 'type' => 'movie'],
        ]);

        $results = $plugin->search('Inception');

        $this->assertSame([
            ['id' => 'tt1375666', 'title' => 'Inception', 'year' => '2010', 'type' => 'movie'],
            ['id' => 'tt0957970', 'title' => 'Inception: IMAX', 'year' => 'N/A', 'type' => 'movie'],
        ], $results);
    }

    /**
     * Consequence: search() passes year hint to the API when provided.
     */
    public function test_search_passes_year_hint_to_api(): void
    {
        $capturedUrl = null;
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$capturedUrl): array {
            $capturedUrl = $url;
            return ['Response' => 'True', 'Search' => []];
        });
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);

        $plugin->search('Inception', ['year' => 2010]);

        $this->assertNotNull($capturedUrl);
        $this->assertStringContainsString('y=2010', $capturedUrl);
    }

    /**
     * [S-omdb-023, omdb-023] End-to-end through the plugin boundary: the
     * host consult forwards options['year'] and binds $hits[0] without any
     * year comparison of its own, so when the upstream page-1 leader carries
     * a contradicting year, the rows the plugin hands back must already be
     * ranked — $results[0]['id'] is the hinted-year tt id, and the
     * contradicting row stays in the list, demoted.
     */
    public function test_search_options_year_rank_the_matching_row_first_for_the_host_binding(): void
    {
        $plugin = $this->makeConfiguredPluginWithSearch([
            ['imdb_id' => 'tt0957970', 'title' => 'Inception', 'year' => '2015', 'type' => 'movie'],
            ['imdb_id' => 'tt1375666', 'title' => 'Inception', 'year' => '2010', 'type' => 'movie'],
        ]);

        $results = $plugin->search('Inception', ['year' => 2010]);

        $this->assertSame('tt1375666', $results[0]['id'], '$hits[0] must land the hinted year');
        $this->assertCount(2, $results, 'a defense ranks, never filters');
        $this->assertSame('tt0957970', $results[1]['id']);
    }

    /**
     * Consequence: search() returns empty when API returns no results.
     */
    public function test_search_returns_empty_when_no_results(): void
    {
        $plugin = $this->makeConfiguredPluginWithSearch([]);

        $results = $plugin->search('NonexistentTitleXYZ123');

        $this->assertSame([], $results);
    }

    // -------------------------------------------------------------------------
    // getDetails() returns full metadata with ratings when configured
    // -------------------------------------------------------------------------

    /**
     * Consequence: [S-omdb-001] a full movie envelope maps onto the host's
     * canonical wire surface — FieldMappers::fromGeneric() keys plus the
     * ratings leg — with genres/actors as split lists, year/runtime as ints,
     * Rated as official_rating, the IMDb id inside external_ids, and NO
     * non-canonical key emitted at all.
     */
    public function test_getDetails_returns_complete_metadata(): void
    {
        $plugin = $this->makeConfiguredPluginWithDetails(self::fullEnvelope());

        $result = $plugin->getDetails('tt1375666');

        $this->assertSame(['imdb' => 'tt1375666'], $result['external_ids']);
        $this->assertSame('Inception', $result['title']);
        $this->assertSame(
            'A thief who steals corporate secrets through dream-sharing technology.',
            $result['overview']
        );
        $this->assertSame(['Action', 'Adventure', 'Sci-Fi'], $result['genres']);
        $this->assertSame(2010, $result['year']);
        $this->assertSame(148, $result['runtime']);
        $this->assertSame('PG-13', $result['official_rating']);
        $this->assertSame('Christopher Nolan', $result['director']);
        $this->assertSame(
            ['Leonardo DiCaprio', 'Joseph Gordon-Levitt', 'Elliot Page'],
            $result['actors']
        );
        $this->assertSame('https://m.media-amazon.com/images/M/poster.jpg', $result['poster_url']);
        $ratings = $result['ratings'] ?? null;
        if (!is_array($ratings)) {
            $this->fail('getDetails must expose a ratings list');
        }
        $this->assertCount(2, $ratings);

        // Keys the host's generic mapper never reads are not emitted: the
        // old plugin-local vocabulary is gone, not merely empty.
        foreach (
            [
                'source', 'imdb_id', 'rated', 'released', 'genre', 'plot',
                'writer', 'language', 'country', 'awards', 'type',
            ] as $legacy
        ) {
            $this->assertArrayNotHasKey($legacy, $result, "non-canonical key '$legacy' must not be emitted");
        }
    }

    /**
     * A complete, all-values-present OMDb movie body (the reference envelope
     * for wire-surface pins).
     *
     * @return array<string, mixed>
     */
    private static function fullEnvelope(): array
    {
        return [
            'Response' => 'True',
            'Title' => 'Inception',
            'Year' => '2010',
            'Rated' => 'PG-13',
            'Released' => '16 Jul 2010',
            'Runtime' => '148 min',
            'Genre' => 'Action, Adventure, Sci-Fi',
            'Director' => 'Christopher Nolan',
            'Writer' => 'Christopher Nolan',
            'Actors' => 'Leonardo DiCaprio, Joseph Gordon-Levitt, Elliot Page',
            'Plot' => 'A thief who steals corporate secrets through dream-sharing technology.',
            'Language' => 'English, Japanese, French',
            'Country' => 'United States, United Kingdom',
            'Awards' => 'Won 4 Oscars. 157 wins & 220 nominations total.',
            'Poster' => 'https://m.media-amazon.com/images/M/poster.jpg',
            'Type' => 'movie',
            'imdbRating' => '8.8',
            'Ratings' => [
                ['Source' => 'Internet Movie Database', 'Value' => '8.8/10'],
                ['Source' => 'Rotten Tomatoes', 'Value' => '87%'],
            ],
        ];
    }

    /**
     * [S-omdb-001] Host-shape pin: the emitted key vocabulary is the
     * plugin->host wire surface, so EVERY key getDetails() emits on a
     * full-value envelope must be consumed by the host — the fixture below
     * mirrors FieldMappers::fromGeneric()'s read-set (verified against
     * phlix-server src/Media/Metadata/Resolution/FieldMappers.php) plus the
     * 'ratings' leg, which PluginSourceConsultation::extractRatings() reads
     * (fromGeneric itself ignores it). An emitted key outside this fixture
     * is a wire-surface invention the host would silently drop.
     */
    public function test_getDetails_emits_only_host_consumed_keys(): void
    {
        $hostConsumed = [
            'title', 'overview', 'genres', 'year', 'runtime', 'official_rating',
            'director', 'actors', 'poster_url', 'external_ids', 'ratings',
        ];

        $result = $this->makeConfiguredPluginWithDetails(self::fullEnvelope())->getDetails('tt1375666');

        $emitted = array_keys($result);
        sort($emitted);
        sort($hostConsumed);
        $this->assertSame(
            $hostConsumed,
            $emitted,
            'every emitted key must be host-consumed and every host-consumed key must be present on a full envelope'
        );
    }

    /**
     * [S-omdb-001] A TV series envelope carries a year RANGE ("2013–2020")
     * that is not a year: it is honestly omitted, never coerced to its
     * leading digits.
     */
    public function test_getDetails_omits_series_year_range_instead_of_coercing(): void
    {
        foreach (["2013\u{2013}2020", '2013-', '2013-2020', '2013'] as $range) {
            $details = ['Response' => 'True', 'Title' => 'Arrested Development', 'Year' => $range];

            $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

            if ($range === '2013') {
                $this->assertSame(2013, $result['year'], 'a bare 4-digit year still maps');
                continue;
            }
            $this->assertArrayNotHasKey('year', $result, "year range '$range' must be omitted, not coerced");
            $this->assertSame('Arrested Development', $result['title']);
        }
    }

    /**
     * [S-omdb-002] omdb-022: 'series' is an advertised media type, and a
     * real TV body differs in shape from the movie reference envelope:
     * Year is a range ("2013–2020"), Released and Runtime are 'N/A',
     * Director is 'N/A', and the body carries totalSeasons. This pins
     * exactly what the S-omdb-001 map survives for a series: the emitted
     * wire surface is the host-consumed vocabulary minus year/runtime/
     * director — each shape-dead key ABSENT, never '' — and TV-only
     * members never cross the boundary.
     */
    public function test_getDetails_maps_a_real_tv_series_envelope(): void
    {
        $plugin = $this->makeConfiguredPluginWithDetails(self::tvSeriesEnvelope());

        $result = $plugin->getDetails('tt0367279');

        $this->assertSame(['imdb' => 'tt0367279'], $result['external_ids']);
        $this->assertSame('Arrested Development', $result['title']);
        $this->assertSame(
            'Level-headed son Michael Bluth takes over family affairs after his father is imprisoned.',
            $result['overview']
        );
        $this->assertSame(['Comedy'], $result['genres']);
        $this->assertSame(
            ['Jason Bateman', 'Michael Cera', 'Portia de Rossi'],
            $result['actors']
        );
        $this->assertSame('TV-14', $result['official_rating']);
        $this->assertSame('https://m.media-amazon.com/images/M/tv_poster.jpg', $result['poster_url']);
        $this->assertSame(
            [
                ['source' => 'imdb', 'score' => 8.7],
                ['source' => 'rt', 'score' => 9.1],
            ],
            $result['ratings']
        );

        // Shape-dead on a series body: the range year, the N/A runtime and
        // the N/A director leave their canonical keys absent (built by
        // omission) — not '', not a coerced 2013.
        $this->assertArrayNotHasKey('year', $result);
        $this->assertArrayNotHasKey('runtime', $result);
        $this->assertArrayNotHasKey('director', $result);

        // TV-only members and plugin-local keys never cross the boundary.
        foreach (['totalSeasons', 'Season', 'Type', 'Released', 'Writer', 'Metascore', 'imdbVotes'] as $foreign) {
            $this->assertArrayNotHasKey($foreign, $result);
        }

        // Exact wire surface for a series: the same host-consumed
        // vocabulary as the movie envelope minus the three shape-dead keys.
        $emitted = array_keys($result);
        sort($emitted);
        $this->assertSame(
            ['actors', 'external_ids', 'genres', 'official_rating', 'overview', 'poster_url', 'ratings', 'title'],
            $emitted
        );
    }

    /**
     * A real OMDb TV-series body (Arrested Development, tt0367279): the
     * series-shaped counterpart of fullEnvelope().
     *
     * @return array<string, mixed>
     */
    private static function tvSeriesEnvelope(): array
    {
        return [
            'Response' => 'True',
            'Title' => 'Arrested Development',
            'Year' => "2013\u{2013}2020",
            'Rated' => 'TV-14',
            'Released' => 'N/A',
            'Runtime' => 'N/A',
            'Genre' => 'Comedy',
            'Director' => 'N/A',
            'Writer' => 'Mitchell Hurwitz',
            'Actors' => 'Jason Bateman, Michael Cera, Portia de Rossi',
            'Plot' => 'Level-headed son Michael Bluth takes over family affairs after his father is imprisoned.',
            'Language' => 'English',
            'Country' => 'United States',
            'Awards' => 'Nominated for 6 Primetime Emmys.',
            'Poster' => 'https://m.media-amazon.com/images/M/tv_poster.jpg',
            'Type' => 'series',
            'totalSeasons' => '5',
            'imdbRating' => '8.7',
            'imdbVotes' => '156,000',
            'Metascore' => 'N/A',
            'Ratings' => [
                ['Source' => 'Internet Movie Database', 'Value' => '8.7/10'],
                ['Source' => 'Rotten Tomatoes', 'Value' => '91%'],
            ],
        ];
    }

    /**
     * [S-omdb-002] omdb-022: the episode-id stance, made explicit and
     * pinned. supportedMediaTypes() advertises ['movie','series'] only,
     * and getDetails() deliberately has NO Type gate: OMDb serves a
     * well-formed body for an episode tt id too, and the map treats it
     * like any other body — the episode's OWN title, air year and runtime
     * are emitted as if it were a work-level record, while the
     * episode-only members (Series, Season, Episode) never cross the
     * boundary. Id routing is the host resolver's contract: the host
     * consults this source for media items, which are movies and series,
     * so the absence of a gate is a stance, not an oversight. This pin
     * makes any future Type gate a visible decision, not silent drift.
     */
    public function test_getDetails_maps_episode_bodies_with_no_type_gate(): void
    {
        $plugin = $this->makeConfiguredPluginWithDetails(self::episodeEnvelope());

        $result = $plugin->getDetails('tt0959621');

        $this->assertSame(['imdb' => 'tt0959621'], $result['external_ids']);
        $this->assertSame('Seven Thirty-Seven', $result['title']);
        $this->assertSame(2008, $result['year'], 'an episode air year is a bare 4-digit year and maps');
        $this->assertSame(47, $result['runtime']);
        $this->assertSame('TV-MA', $result['official_rating']);
        $this->assertSame(
            [['source' => 'imdb', 'score' => 9.4]],
            $result['ratings'],
            'a real episode body carries imdbRating only — no Ratings array, so no rt leg'
        );

        // Episode-only members are not part of the wire surface.
        foreach (['Series', 'Season', 'Episode', 'Type', 'totalSeasons'] as $foreign) {
            $this->assertArrayNotHasKey($foreign, $result);
        }
    }

    /**
     * An episode-shaped OMDb body (Breaking Bad S02E01 in form, an
     * episode tt id like tt0959621): what an episode response looks
     * like on the wire — no Ratings array, and the episode-only
     * Series/Season/Episode members. Values are shaped for the map,
     * not transcribed from a live body, and are internally consistent:
     * the bare Year is the year the Released date falls in, and the
     * Director is a placeholder, not a credited filmmaker.
     *
     * @return array<string, mixed>
     */
    private static function episodeEnvelope(): array
    {
        return [
            'Response' => 'True',
            'Title' => 'Seven Thirty-Seven',
            'Year' => '2008',
            'Rated' => 'TV-MA',
            'Released' => '05 Mar 2008',
            'Runtime' => '47 min',
            'Genre' => 'Crime, Drama, Thriller',
            'Director' => 'Jane Doe',
            'Writer' => 'Vince Gilligan',
            'Actors' => 'Bryan Cranston, Anna Gunn, Aaron Paul',
            'Plot' => "Disgruntled over his father's diagnosis, Walt decides to take action.",
            'Language' => 'English',
            'Country' => 'United States',
            'Awards' => 'N/A',
            'Series' => 'Breaking Bad',
            'Season' => '2',
            'Episode' => '1',
            'Type' => 'episode',
            'imdbRating' => '9.4',
            'imdbVotes' => '3,900',
        ];
    }

    // -------------------------------------------------------------------------
    // getImages() returns poster URLs when available
    // -------------------------------------------------------------------------

    /**
     * Consequence: getImages() returns poster image when available.
     */
    public function test_getImages_returns_poster(): void
    {
        $details = [
            'Response' => 'True',
            'Title' => 'Inception',
            'Poster' => 'https://m.media-amazon.com/images/M/inception.jpg',
        ];
        $plugin = $this->makeConfiguredPluginWithPoster($details);

        $result = $plugin->getImages('tt1375666');

        $this->assertArrayHasKey('poster', $result);
        $this->assertCount(1, $result['poster']);
        $this->assertSame('https://m.media-amazon.com/images/M/inception.jpg', $result['poster'][0]['url']);
    }

    /**
     * Consequence: getImages() returns empty when poster is N/A.
     */
    public function test_getImages_returns_empty_when_poster_na(): void
    {
        $details = [
            'Response' => 'True',
            'Title' => 'Inception',
            'Poster' => 'N/A',
        ];
        $plugin = $this->makeConfiguredPluginWithPoster($details);

        $result = $plugin->getImages('tt1375666');

        $this->assertSame([], $result);
    }

    /**
     * Consequence: getImages() returns empty when poster is empty string.
     */
    public function test_getImages_returns_empty_when_poster_empty(): void
    {
        $details = [
            'Response' => 'True',
            'Title' => 'Inception',
            'Poster' => '',
        ];
        $plugin = $this->makeConfiguredPluginWithPoster($details);

        $result = $plugin->getImages('tt1375666');

        $this->assertSame([], $result);
    }

    /**
     * Consequence: getImages() returns empty when poster key is missing.
     */
    public function test_getImages_returns_empty_when_poster_missing(): void
    {
        $details = [
            'Response' => 'True',
            'Title' => 'Inception',
        ];
        $plugin = $this->makeConfiguredPluginWithPoster($details);

        $result = $plugin->getImages('tt1375666');

        $this->assertSame([], $result);
    }

    // -------------------------------------------------------------------------
    // onDisable() clears the API cache
    // -------------------------------------------------------------------------

    /**
     * Consequence: onDisable() empties the API client's response cache.
     *
     * [OMB-15] Populated-then-empty: a cached read is proven first (second
     * read served without a fetch, one cache entry held), then onDisable
     * must leave the cache empty and the next read must refetch.
     */
    public function test_onDisable_clears_api_cache(): void
    {
        $fetches = 0;
        $api = new OmdbApi('key', true, 3600, null, static function (string $url) use (&$fetches): array {
            $fetches++;

            return ['Response' => 'True', 'Title' => 'Inception', 'imdbRating' => '8.8'];
        });
        (new \ReflectionProperty(OmdbApi::class, 'timerSleep'))
            ->setValue($api, static function (float $seconds): void {
            });
        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);

        $firstRead = $plugin->getDetails('tt1375666');
        $this->assertSame('Inception', $firstRead['title']);
        $secondRead = $plugin->getDetails('tt1375666');
        $this->assertSame('Inception', $secondRead['title']);
        $this->assertSame(1, $fetches, 'second read must be a cache hit');
        $cachedEntries = $cache->getValue($api);
        if (!is_array($cachedEntries)) {
            $this->fail('the cache seam must hold an array of entries');
        }
        $this->assertCount(1, $cachedEntries, 'cache must be populated before onDisable');

        $plugin->onDisable();

        $this->assertSame([], $cache->getValue($api), 'onDisable must empty the response cache');
        $this->assertSame('Inception', $plugin->getDetails('tt1375666')['title']);
        $this->assertSame(2, $fetches, 'first read after onDisable must refetch');
    }

    /**
     * [S-omdb-11 r1 / OMB-15 extended] Zero residency covers the STAGED CARRY:
     * configure() snapshots a discarded transport's whole validated cache into
     * pendingCarry, so a disable landing inside that window must drop it too —
     * otherwise the next build after a re-enable primes the smuggled material
     * back in, violating the law OmdbApi::clearCache() states (a disable must
     * leave zero response material resident and the next read free to refetch).
     * Pins the full sequence: warm read fills the real cache slot for the id
     * (so a surviving carry WOULD serve the post-disable read from cache),
     * key change stages the carry, onDisable clears it, the replacement client
     * starts empty and refetches upstream.
     */
    public function test_onDisable_drops_a_staged_carry_so_the_next_build_refetches(): void
    {
        $fetches = 0;
        $counter = static function (string $url) use (&$fetches): array {
            $fetches++;

            return ['Response' => 'True', 'Title' => 'Inception'];
        };
        $noSleep = static function (float $seconds): void {
        };

        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'first_key'));
        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $warm = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $warm);

        (new \ReflectionProperty(OmdbApi::class, 'jsonFetcher'))->setValue($warm, $counter);
        (new \ReflectionProperty(OmdbApi::class, 'timerSleep'))->setValue($warm, $noSleep);
        $this->assertSame('Inception', $plugin->getDetails('tt1375666')['title'] ?? null);
        $this->assertSame(1, $fetches);
        $this->assertNotSame(
            [],
            (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($warm),
            'the warm read must leave a live cache entry for the carry to smuggle'
        );

        // Key change: the warm transport is discarded and its snapshot staged.
        $plugin->configure(['enabled' => true, 'api_key' => 'second_key']);
        $carry = new \ReflectionProperty(OmdbPlugin::class, 'pendingCarry');
        $this->assertIsArray($carry->getValue($plugin), 'the discard must stage the carry snapshot');

        // Disable inside the carry window must leave nothing resident.
        $plugin->onDisable();
        $this->assertNull($carry->getValue($plugin), 'onDisable must drop a staged carry');

        // The next build starts empty and refetches instead of replaying.
        $replacement = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $replacement);
        $this->assertSame(
            [],
            (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($replacement),
            'the post-disable build must not inherit the discarded cache'
        );
        (new \ReflectionProperty(OmdbApi::class, 'jsonFetcher'))->setValue($replacement, $counter);
        (new \ReflectionProperty(OmdbApi::class, 'timerSleep'))->setValue($replacement, $noSleep);

        $this->assertSame('Inception', $plugin->getDetails('tt1375666')['title'] ?? null);
        $this->assertSame(2, $fetches, 'the post-disable read must refetch upstream, never serve smuggled material');
    }

    /**
     * [phlix-omdb-014] Zero residency extended to the configure path: a
     * staged carry is response material only while a key exists to consume
     * it. Warm a real cache body, stage the snapshot with a key change, then
     * configure merged settings WITHOUT the key — ensureApi() can never
     * prime it there, so the snapshot (up to megabytes of validated bodies)
     * must be dropped at that moment, not held in a "not configured" plugin
     * until an unrelated teardown.
     */
    public function test_configure_without_api_key_drops_a_staged_carry(): void
    {
        $fetches = 0;
        $counter = static function (string $url) use (&$fetches): array {
            $fetches++;

            return ['Response' => 'True', 'Title' => 'Inception'];
        };
        $noSleep = static function (float $seconds): void {
        };

        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'first_key'));
        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $warm = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $warm);

        (new \ReflectionProperty(OmdbApi::class, 'jsonFetcher'))->setValue($warm, $counter);
        (new \ReflectionProperty(OmdbApi::class, 'timerSleep'))->setValue($warm, $noSleep);
        $this->assertSame('Inception', $plugin->getDetails('tt1375666')['title'] ?? null);
        $this->assertSame(1, $fetches);

        // Key change: the warm transport is discarded and its snapshot —
        // carrying the live cache body — is staged.
        $plugin->configure(['enabled' => true, 'api_key' => 'second_key']);
        $carry = new \ReflectionProperty(OmdbPlugin::class, 'pendingCarry');
        $staged = $carry->getValue($plugin);
        if (!is_array($staged)) {
            $this->fail('the discard must stage the carry snapshot');
        }
        $this->assertNotSame(
            [],
            $staged['cache'],
            'the staged snapshot must actually hold a response body for the clear to prove anything'
        );

        // Merged settings without the key: the plugin is "not configured"
        // and no transport will ever prime this carry — drop it now.
        $plugin->configure(['enabled' => true]);
        $this->assertNull(
            $carry->getValue($plugin),
            'configure() without an API key must drop a staged carry immediately'
        );

        // The empty-string shape counts the same way (PG-082: null and ''
        // are the two un-configured shapes). A transport has to exist again
        // before a discard can stage anything: the clear above left the
        // plugin without one, so re-wire, stage afresh, then clear by ''.
        $plugin->configure(['enabled' => true, 'api_key' => 'third_key']);
        $rewired = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $rewired);
        $plugin->configure(['enabled' => true, 'api_key' => 'fourth_key']);
        $this->assertIsArray(
            $carry->getValue($plugin),
            'a key change after a re-wire must stage the carry again'
        );

        $plugin->configure(['enabled' => true, 'api_key' => '']);
        $this->assertNull(
            $carry->getValue($plugin),
            'a cleared (empty-string) key must drop a staged carry too'
        );
    }

    // -------------------------------------------------------------------------
    // onEnable logger resolution
    // -------------------------------------------------------------------------

    /**
     * Consequence: onEnable resolves logger from container when available.
     */
    public function test_onEnable_resolves_logger_from_container(): void
    {
        $logger = new OmdbCapturingLogger();
        $plugin = new OmdbPlugin(
            new OmdbSettings(enabled: true, apiKey: 'key', useSslVerification: false),
        );

        $plugin->onEnable($this->makeContainer($logger));

        // [OMB-15] The container's logger is the one the plugin now holds,
        // and onEnable's own wire step already logs through it. [S-omdb-028]
        // The cold-boot build also pre-arms the grace, whose announcement is
        // the second record — the TLS warning keeps its first position.
        $this->assertSame($logger, (new \ReflectionProperty(OmdbPlugin::class, 'logger'))->getValue($plugin));
        $this->assertSame(
            \Psr\Log\LogLevel::WARNING,
            $logger->records[0][0] ?? null,
        );
        $this->assertSame(
            OmdbPlugin::TLS_VERIFICATION_DISABLED_WARNING,
            $logger->records[0][1] ?? null,
            'the TLS opt-out warning must reach the container-resolved logger',
        );
        $this->assertSame([], $logger->records[0][2] ?? null);
        $this->assertCount(2, $logger->records, 'the TLS warning is followed by the cold-start grace arm');
        $this->assertStringContainsString('cold start', (string) $logger->records[1][1]);
    }

    /**
     * Consequence: onEnable handles missing logger gracefully.
     */
    public function test_onEnable_handles_missing_logger(): void
    {
        $container = new class implements ContainerInterface {
            /** @var list<string> */
            public array $requested = [];

            public function get(string $id): mixed
            {
                $this->requested[] = $id;

                throw new class ('not found') extends \RuntimeException implements NotFoundExceptionInterface {
                };
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'));

        $plugin->onEnable($container);

        // [OMB-15] The lookup was attempted, its failure was swallowed into
        // a NullLogger, and the wire step still ran.
        $this->assertSame([LoggerInterface::class], $container->requested);
        $this->assertInstanceOf(
            NullLogger::class,
            (new \ReflectionProperty(OmdbPlugin::class, 'logger'))->getValue($plugin),
        );
        $this->assertInstanceOf(OmdbApi::class, $this->apiOf($plugin));
    }

    /**
     * Consequence: a container entry that is not a PSR-3 logger is not
     * adopted; the plugin falls back to a NullLogger.
     */
    public function test_onEnable_rejects_a_non_logger_container_entry(): void
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new \stdClass();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };
        $plugin = new OmdbPlugin();

        $plugin->onEnable($container);

        $this->assertInstanceOf(
            NullLogger::class,
            (new \ReflectionProperty(OmdbPlugin::class, 'logger'))->getValue($plugin),
        );
    }

    /**
     * Build a configured plugin whose OMDb transport returns canned details
     * without any network access.
     *
     * @param array<string, mixed> $details Canned OMDb getByImdbId response
     */
    private function makeConfiguredPluginWithDetails(array $details): OmdbPlugin
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $details);

        return new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);
    }

    /**
     * Build a configured plugin whose OMDb transport returns canned search results
     * without any network access.
     *
     * @param list<array{imdb_id: string, title: string, year: string, type: string}> $searchResults
     */
    private function makeConfiguredPluginWithSearch(array $searchResults): OmdbPlugin
    {
        $api = new OmdbApi('key', true, 0, null, fn(string $url): array => [
            'Response' => 'True',
            'Search' => array_map(
                static fn(array $r) => [
                    'imdbID' => $r['imdb_id'],
                    'Title' => $r['title'],
                    'Year' => $r['year'],
                    'Type' => $r['type'],
                ],
                $searchResults
            ),
        ]);

        return new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);
    }

    /**
     * Build a configured plugin whose OMDb transport returns canned images
     * without any network access.
     *
     * @param array<string, mixed> $details Canned OMDb getByImdbId response with poster
     */
    private function makeConfiguredPluginWithPoster(array $details): OmdbPlugin
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $details);

        return new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);
    }

    /**
     * The plugin's current transport (null until wired).
     */
    private function apiOf(OmdbPlugin $plugin): ?OmdbApi
    {
        $api = (new \ReflectionProperty(OmdbPlugin::class, 'api'))->getValue($plugin);
        $this->assertTrue($api === null || $api instanceof OmdbApi);

        return $api;
    }

    /**
     * Fake host container serving LoggerInterface (a NullLogger unless the
     * caller supplies one, e.g. an OmdbCapturingLogger).
     */
    private function makeContainer(?LoggerInterface $logger = null): ContainerInterface
    {
        return new class ($logger ?? new NullLogger()) implements ContainerInterface {
            public function __construct(private readonly LoggerInterface $logger)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === LoggerInterface::class) {
                    return $this->logger;
                }

                throw new class ('not found') extends \RuntimeException implements NotFoundExceptionInterface {
                };
            }

            public function has(string $id): bool
            {
                return $id === LoggerInterface::class;
            }
        };
    }

    // -------------------------------------------------------------------------
    // ensureApi() returns null when API key is empty string
    // -------------------------------------------------------------------------

    /**
     * Consequence: ensureApi() returns null when apiKey is an empty string.
     * This exercises the !is_string($apiKey) || $apiKey === '' branch.
     */
    public function test_ensure_api_returns_null_when_api_key_is_empty_string(): void
    {
        $settings = new OmdbSettings(enabled: true, apiKey: '');
        $plugin = new OmdbPlugin($settings);

        // Use reflection to call the private ensureApi method
        $method = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $method->setAccessible(true);
        $api = $method->invoke($plugin);

        $this->assertNull($api);
    }

    /**
     * Consequence: ensureApi() returns pre-built API when available.
     * This exercises the $this->api !== null early return path.
     */
    public function test_ensure_api_returns_prebuilt_api(): void
    {
        $prebuiltApi = new OmdbApi('test_key');
        $settings = new OmdbSettings(enabled: true, apiKey: 'different_key');
        $plugin = new OmdbPlugin($settings, null, $prebuiltApi);

        $method = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $method->setAccessible(true);
        $api = $method->invoke($plugin);

        $this->assertSame($prebuiltApi, $api);
    }

    /**
     * Consequence: ensureApi() returns null when apiKey is null.
     * This exercises the null apiKey path.
     */
    public function test_ensure_api_returns_null_when_api_key_is_null(): void
    {
        $settings = new OmdbSettings(enabled: true, apiKey: null);
        $plugin = new OmdbPlugin($settings);

        $method = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $method->setAccessible(true);
        $api = $method->invoke($plugin);

        $this->assertNull($api);
    }

    /**
     * Consequence: ensureApi() creates a new OmdbApi when no prebuilt API exists
     * and settings have a valid apiKey.
     * This exercises lines 139-146 where new OmdbApi() is called.
     */
    public function test_ensure_api_creates_new_api_when_no_prebuilt(): void
    {
        $settings = new OmdbSettings(enabled: true, apiKey: 'test_key');
        $plugin = new OmdbPlugin($settings);

        // Verify no prebuilt API
        $reflection = new \ReflectionClass($plugin);
        $apiProperty = $reflection->getProperty('api');
        $apiProperty->setAccessible(true);
        $this->assertNull($apiProperty->getValue($plugin));

        // Call ensureApi via reflection
        $method = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $method->setAccessible(true);
        $api = $method->invoke($plugin);

        // Verify a new API was created and stored
        $this->assertNotNull($api);
        $this->assertInstanceOf(OmdbApi::class, $api);
        $this->assertSame($api, $apiProperty->getValue($plugin));
    }

    /**
     * Consequence: search() returns empty when api is prebuilt but settings not configured.
     * This tests the full path when ensureApi returns null due to unconfigured settings.
     */
    public function test_search_returns_empty_when_settings_not_configured(): void
    {
        $settings = new OmdbSettings(enabled: false, apiKey: 'key');
        $plugin = new OmdbPlugin($settings);

        $results = $plugin->search('Inception');

        $this->assertSame([], $results);
    }

    /**
     * Consequence: getDetails() returns empty when settings not configured.
     */
    public function test_getDetails_returns_empty_when_settings_disabled(): void
    {
        $settings = new OmdbSettings(enabled: false, apiKey: 'key');
        $plugin = new OmdbPlugin($settings);

        $result = $plugin->getDetails('tt1375666');

        $this->assertSame([], $result);
    }

    /**
     * Consequence: getImages() returns empty when settings not configured.
     */
    public function test_getImages_returns_empty_when_settings_disabled(): void
    {
        $settings = new OmdbSettings(enabled: false, apiKey: 'key');
        $plugin = new OmdbPlugin($settings);

        $result = $plugin->getImages('tt1375666');

        $this->assertSame([], $result);
    }

    /**
     * Test getSettings returns the same settings object that was passed to constructor.
     */
    public function test_getSettings_returns_constructor_settings(): void
    {
        $settings = new OmdbSettings(enabled: true, apiKey: 'test_key', useSslVerification: false, cacheTtlSeconds: 7200);
        $plugin = new OmdbPlugin($settings);

        $retrievedSettings = $plugin->getSettings();

        $this->assertSame($settings, $retrievedSettings);
        $this->assertSame('test_key', $retrievedSettings->apiKey);
        $this->assertFalse($retrievedSettings->useSslVerification);
        $this->assertSame(7200, $retrievedSettings->cacheTtlSeconds);
    }

    /**
     * Test getSettings returns new OmdbSettings when none was passed and settings was never configured.
     */
    public function test_getSettings_returns_default_when_no_settings(): void
    {
        $plugin = new OmdbPlugin();

        $settings = $plugin->getSettings();

        $this->assertInstanceOf(OmdbSettings::class, $settings);
        $this->assertFalse($settings->enabled);
        $this->assertNull($settings->apiKey);
    }

    /**
     * Test that onDisable does not throw when api is null.
     */
    public function test_onDisable_does_not_throw_when_api_is_null(): void
    {
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'));

        // onDisable must not throw even though api was never created, and
        // must not build a transport just to clear it.
        $plugin->onDisable();

        $this->assertNull($this->apiOf($plugin));
    }

    /**
     * Test that onEnable does not overwrite an existing logger.
     */
    public function test_onEnable_does_not_overwrite_existing_logger(): void
    {
        $customLogger = new class extends \Psr\Log\AbstractLogger {
            /** @param string|\Stringable $message */
            public function log($level, $message, array $context = []): void
            {
            }
        };

        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), $customLogger);

        $loggerProperty = new \ReflectionProperty(OmdbPlugin::class, 'logger');
        $this->assertSame($customLogger, $loggerProperty->getValue($plugin));

        $plugin->onEnable($this->makeContainer(new OmdbCapturingLogger()));

        $loggerAfter = $loggerProperty->getValue($plugin);

        // The existing custom logger should NOT be overwritten by NullLogger from container
        $this->assertSame($customLogger, $loggerAfter, 'Existing logger should not be overwritten');
    }

    /**
     * Test that getDetails returns empty array when api returns null for getByImdbId.
     */
    public function test_getDetails_returns_empty_when_api_returns_null(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): ?array => null);
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);

        $result = $plugin->getDetails('tt1375666');

        $this->assertSame([], $result);
    }

    /**
     * Test that getImages returns empty when api returns null for getByImdbId.
     */
    public function test_getImages_returns_empty_when_api_returns_null(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): ?array => null);
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);

        $result = $plugin->getImages('tt1375666');

        $this->assertSame([], $result);
    }

    /**
     * Test that search handles the case where api returns null.
     */
    public function test_search_returns_empty_when_api_returns_null(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): ?array => null);
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);

        $result = $plugin->search('Inception');

        $this->assertSame([], $result);
    }

    // -------------------------------------------------------------------------
    // Field hygiene [M-OMDB-05/M-OMDB-09]: OMDb's 'N/A' sentinel and foreign
    // JSON shapes must never be emitted as metadata values.
    // -------------------------------------------------------------------------

    /**
     * Consequence: [S-omdb-001] every mapped field carrying OMDb's literal
     * 'N/A' ("no value") sentinel is OMITTED — the host resolver must never
     * persist the string 'N/A' as data, and the built-by-omission wire law
     * forbids a '' placeholder in its place (the host's Builder reads a
     * present-but-empty string as a real value). Only the keys this envelope
     * genuinely carries survive: external_ids (the fetch id) and nothing else.
     */
    public function test_getDetails_omits_na_sentinel_fields(): void
    {
        $sentinelFields = [
            'Title', 'Year', 'Rated', 'Released', 'Runtime', 'Genre', 'Director',
            'Writer', 'Actors', 'Plot', 'Language', 'Country', 'Awards', 'Poster', 'Type',
        ];
        $details = ['Response' => 'True', 'imdbRating' => 'N/A', 'Ratings' => []];
        foreach ($sentinelFields as $field) {
            $details[$field] = 'N/A';
        }

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $emitted = [
            'title', 'year', 'official_rating', 'runtime', 'genres', 'director',
            'actors', 'overview', 'poster_url', 'ratings',
        ];
        foreach ($emitted as $key) {
            $this->assertArrayNotHasKey($key, $result, "sentinel field must leave '$key' absent, never ''");
        }
        $this->assertSame(['external_ids'], array_keys($result));
    }

    /**
     * Consequence: a field whose JSON shape is not a string (array/int/bool/
     * null — hostile or proxied payload shapes) is OMITTED like a sentinel;
     * genuine strings pass through byte-identical under the new canonical
     * keys.
     */
    public function test_getDetails_omits_non_string_field_shapes(): void
    {
        $details = [
            'Response' => 'True',
            'Title' => 'Inception',
            'Year' => 2010,
            'Rated' => true,
            'Released' => null,
            'Runtime' => ['148 min'],
            'Genre' => 42,
            'Director' => ['Christopher Nolan'],
            'Writer' => 1.5,
            'Actors' => false,
            'Plot' => ['p'],
            'Language' => [],
            'Country' => [],
            'Awards' => 'Won 4 Oscars.',
            'Poster' => ['https://m.media-amazon.com/images/M/poster.jpg'],
            'Type' => 'series',
            'imdbRating' => 'N/A',
            'Ratings' => [],
        ];

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $this->assertSame('Inception', $result['title']);
        $junkKeys = [
            'year', 'official_rating', 'runtime', 'genres', 'director',
            'actors', 'overview', 'poster_url',
        ];
        foreach ($junkKeys as $key) {
            $this->assertArrayNotHasKey($key, $result, "non-string OMDb field must leave '$key' absent ($key)");
        }
        // Extras with no host consumer stay unemitted whatever their shape.
        foreach (['writer', 'language', 'country', 'awards', 'released', 'type'] as $legacy) {
            $this->assertArrayNotHasKey($legacy, $result);
        }
    }

    /**
     * [OMB-13] Consequence: the 'N/A' sentinel is recognised after trim and
     * case-fold — padded or re-cased variants from a proxy/cache layer must
     * not leak into host persistence as literal data. Under [S-omdb-001] a
     * recognised sentinel leaves its canonical key ABSENT (no '' placeholder).
     */
    public function test_getDetails_omits_trimmed_and_case_folded_na_variants(): void
    {
        $variants = [
            'Title' => ' N/A',
            'Year' => 'N/A ',
            'Rated' => 'n/a',
            'Released' => 'N/a',
            'Runtime' => "\tn/A\n",
            'Genre' => " N/A\r\n",
            'Director' => "\x00n/a\x0B",
            'Writer' => 'n/A',
            'Actors' => '  N/A  ',
            'Plot' => "N/A\n",
            'Language' => ' n/a ',
            'Country' => 'N/A',
            'Awards' => "\nN/A",
            'Poster' => ' n/a ',
            'Type' => 'N/A ',
        ];
        $details = ['Response' => 'True', 'imdbRating' => 'N/A', 'Ratings' => []] + $variants;

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $emitted = [
            'title', 'year', 'official_rating', 'runtime', 'genres', 'director',
            'actors', 'overview', 'poster_url', 'ratings',
        ];
        foreach ($emitted as $key) {
            $this->assertArrayNotHasKey($key, $result, "folded 'N/A' variant must leave '$key' absent");
        }
    }

    /**
     * [OMB-13] Consequence: the sentinel gate is whole-value folded
     * equality only — a genuine string that merely CONTAINS 'n/a' (or is
     * padded around a longer value) passes through byte-identical,
     * untrimmed, never dropped. A comma-list member that is itself a whole
     * sentinel is dropped from the list ('Drama, N/A' yields ['Drama']).
     */
    public function test_getDetails_keeps_genuine_strings_containing_na_substring(): void
    {
        $details = [
            'Response' => 'True',
            'Title' => 'N/A.',
            'Year' => 'n/a 2010',
            'Rated' => 'NA',
            'Released' => 'N /A',
            'Runtime' => ' 148 min ',
            'Genre' => 'Drama, N/A',
            'Director' => 'Christopher Nolan (n/a)',
            'Writer' => 'N/AN/A',
            'Actors' => 'Leonardo DiCaprio, n/a',
            'Plot' => 'A thief whose n/a status is in question.',
            'Language' => 'English',
            'Country' => '/N/A',
            'Awards' => 'N/A N/A',
            'Type' => 'movie',
            'imdbRating' => 'N/A',
            'Ratings' => [],
        ];

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $this->assertSame('N/A.', $result['title']);
        // 'n/a 2010' is not a bare 4-digit year: kept-honest means OMITTED,
        // the sentinel itself never reaches the int gate as data.
        $this->assertArrayNotHasKey('year', $result);
        $this->assertSame('NA', $result['official_rating']);
        // The padded runtime still parses honestly to its int minutes.
        $this->assertSame(148, $result['runtime']);
        $this->assertSame(['Drama'], $result['genres']);
        $this->assertSame('Christopher Nolan (n/a)', $result['director']);
        $this->assertSame(['Leonardo DiCaprio'], $result['actors']);
        $this->assertSame('A thief whose n/a status is in question.', $result['overview']);
    }

    /**
     * [OMB-13] Consequence: getImages() shares the folded sentinel gate —
     * a re-cased or padded 'N/A' Poster yields no image.
     */
    public function test_getImages_returns_empty_for_case_folded_na_poster(): void
    {
        foreach (['n/a', ' N/A ', "N/a\n"] as $poster) {
            $details = ['Response' => 'True', 'Title' => 'Inception', 'Poster' => $poster];

            $this->assertSame([], $this->makeConfiguredPluginWithDetails($details)->getImages('tt1375666'));
        }
    }

    /**
     * [phlix-omdb-011] Consequence: C0/C1 control bytes and DEL are stripped
     * from every emitted field while the newline family (tab, LF, CR) is
     * kept. The strip runs BEFORE the sentinel gate, so a control-smuggled
     * 'N/A' variant ("\x1Bn/a", "N/A\x7F") collapses to the sentinel and its
     * canonical key is OMITTED instead of reaching host persistence with
     * escape sequences shielding the sentinel.
     */
    public function test_text_field_strips_control_bytes_but_keeps_tab_and_newline(): void
    {
        $details = [
            'Response' => 'True',
            'imdbRating' => 'N/A',
            'Ratings' => [],
            'Title' => "In\x1B[31mception\x00",
            'Genre' => "Dra\x07ma\x7F",
            'Director' => "Chris\xC2\x85Nolan",
            'Plot' => "Line1\nLine2\tTabbed\rReturn",
            'Country' => "\x1Bn/a",
            'Rated' => "N/A\x7F",
        ];

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $this->assertSame('In[31mception', $result['title']);
        $this->assertSame(['Drama'], $result['genres']);
        $this->assertSame('ChrisNolan', $result['director']);
        $this->assertSame("Line1\nLine2\tTabbed\rReturn", $result['overview']);
        // Control-shielded sentinels collapse to the sentinel: the key is
        // omitted outright, not emitted as ''.
        $this->assertArrayNotHasKey('official_rating', $result);
    }

    /**
     * [S-omdb-027, omdb-032] Consequence: the choke widens from C0/C1/DEL
     * bytes to the Unicode format controls (Cf) — the invisible characters
     * a byte-level filter cannot reach. Per-class dataset: every named class
     * (zero-width marks, bidi embeds/overrides, word joiner and invisible
     * separators, bidi isolates, BOM) is stripped from an emitted field.
     */
    public function test_text_field_strips_unicode_format_controls_per_class(): void
    {
        $controls = [
            'ZWSP U+200B' => "\u{200B}",
            'ZWNJ U+200C' => "\u{200C}",
            'ZWJ U+200D' => "\u{200D}",
            'LRM U+200E' => "\u{200E}",
            'RLM U+200F' => "\u{200F}",
            'LRE U+202A' => "\u{202A}",
            'RLE U+202B' => "\u{202B}",
            'PDF U+202C' => "\u{202C}",
            'LRO U+202D' => "\u{202D}",
            'RLO U+202E' => "\u{202E}",
            'WJ U+2060' => "\u{2060}",
            'InvisibleSep U+2061' => "\u{2061}",
            'InvisibleSep U+2064' => "\u{2064}",
            'LRI U+2066' => "\u{2066}",
            'RLI U+2067' => "\u{2067}",
            'FSI U+2068' => "\u{2068}",
            'PDI U+2069' => "\u{2069}",
            'deprecated U+206A' => "\u{206A}",
            'deprecated U+206F' => "\u{206F}",
            'BOM U+FEFF' => "\u{FEFF}",
        ];

        foreach ($controls as $label => $control) {
            $details = [
                'Response' => 'True',
                'imdbRating' => 'N/A',
                'Ratings' => [],
                'Title' => "In{$control}ception{$control}",
                'Plot' => "a{$control}b",
            ];

            $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

            $this->assertSame('Inception', $result['title'], "{$label} must be stripped from the title");
            $this->assertSame('ab', $result['overview'], "{$label} must be stripped from the overview");
        }
    }

    /**
     * [S-omdb-027, omdb-032] Ordering: the Cf strip runs BEFORE the 'N/A'
     * sentinel gate (same law phlix-omdb-011 pinned for the byte classes) —
     * a sentinel shielded by zero-width characters or a BOM collapses to
     * the sentinel and its canonical key is OMITTED, never persisted with
     * invisible characters wrapping 'N/A'.
     */
    public function test_text_field_strips_unicode_controls_before_the_sentinel_gate(): void
    {
        foreach (
            [
                'BOM-wrapped' => "\u{FEFF}N/A",
                'ZWJ-smuggled' => "N\u{200D}/A",
                'RLO-shielded' => "\u{202E}n/a\u{202C}",
                'zero-width padded' => "\u{200B}\u{200B}N/A\u{2060}",
            ] as $label => $rated
        ) {
            $details = [
                'Response' => 'True',
                'imdbRating' => 'N/A',
                'Ratings' => [],
                'Title' => 'Inception',
                'Rated' => $rated,
            ];

            $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

            $this->assertArrayNotHasKey('official_rating', $result, "{$label} sentinel must collapse to the gate");
        }
    }

    /**
     * [S-omdb-027, omdb-032] Ordering: the Cf strip runs BEFORE the
     * MAX_FIELD_BYTES cap, so invisible characters never consume cap budget
     * and cannot push real content out of the emitted window — a field of
     * 100 ZWSPs (300 invisible bytes) followed by exactly 16384 'a' bytes
     * emerges as the full 16384-byte run, not a 300-byte-short one.
     */
    public function test_text_field_strips_unicode_controls_before_the_byte_cap(): void
    {
        $details = [
            'Response' => 'True',
            'imdbRating' => 'N/A',
            'Ratings' => [],
            'Title' => 'Inception',
            'Plot' => str_repeat("\u{200B}", 100) . str_repeat('a', 16384),
        ];

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $plot = $result['overview'] ?? null;
        $this->assertIsString($plot);
        $this->assertSame(16384, strlen($plot), 'cap budget must be spent on real bytes, not stripped Cf');
        $this->assertSame(str_repeat('a', 16384), $plot);
    }

    /**
     * [S-omdb-027, omdb-032] Negative fixture: the widening is surgical.
     * Legitimate non-ASCII copy — CJK, accented Latin titles, RTL (Arabic
     * and Hebrew) content — and the near-miss code points that sit beside
     * the Cf classes the choke strips (U+2065 gap, hair space, en dash,
     * line/paragraph separators, NBSP, soft hyphen) survive byte-identical.
     */
    public function test_text_field_preserves_legitimate_nonascii_copy(): void
    {
        $cjk = "\u{6F22}\u{5B57}\u{5371}\u{96AA}\u{3000}\u{308C}";
        $accented = "Am\u{00E9}lie \u{00C9}t\u{00E9} r\u{00F4}\u{00EA} \u{0100}aba\u{012B}";
        $arabic = "\u{0627}\u{0644}\u{0639}\u{062C}\u{0648}\u{0632}\u{064A}";
        $hebrew = "\u{05E9}\u{05DC}\u{05D5}\u{05DD} \u{05E2}\u{05DC}\u{05D1}\u{05D9}";
        $nearMisses = "x\u{2065}y\u{200A}z\u{2013}\u{2028}\u{2029}\u{00A0}\u{00AD}w";

        $details = [
            'Response' => 'True',
            'imdbRating' => 'N/A',
            'Ratings' => [],
            'Title' => $accented,
            'Plot' => $cjk . "\n" . $arabic . "\n" . $hebrew . "\n" . $nearMisses,
            'Director' => $cjk,
        ];

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $this->assertSame($accented, $result['title'], 'accented Latin copy must survive untouched');
        $this->assertSame($cjk, $result['director'], 'CJK copy must survive untouched');
        $this->assertSame($details['Plot'], $result['overview'], 'RTL and near-miss code points must survive untouched');
        $this->assertNotFalse(json_encode($result), 'emitted payload must stay json-encodable');
    }

    /**
     * [phlix-omdb-011] Consequence: a hostile 3 MiB value emerges bounded to
     * the documented MAX_FIELD_BYTES cap (a megabyte-scale string can never
     * reach host persistence or a UI through textField()).
     */
    public function test_text_field_caps_megabyte_values_to_the_documented_bound(): void
    {
        $details = [
            'Response' => 'True',
            'imdbRating' => 'N/A',
            'Ratings' => [],
            'Title' => 'Inception',
            'Plot' => str_repeat('a', 3 * 1024 * 1024),
        ];

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $plot = $result['overview'] ?? null;
        if (!is_string($plot)) {
            $this->fail('getDetails must expose an overview string');
        }
        $this->assertSame(16384, strlen($plot));
        $this->assertSame('Inception', $result['title']);
    }

    /**
     * [phlix-omdb-011] Consequence: the byte cap never splits a multi-byte
     * UTF-8 character — a cap landing mid-sequence drops the dangling
     * fragment so the emitted string stays valid UTF-8 (the host
     * json_encodes these fields, and json_encode rejects malformed input).
     */
    public function test_text_field_cap_never_splits_a_multibyte_character(): void
    {
        $character = "\u{6F22}"; // 3-byte UTF-8 sequence
        $this->assertSame(3, strlen($character));

        $details = [
            'Response' => 'True',
            'Title' => 'Inception',
            'imdbRating' => 'N/A',
            'Ratings' => [],
            'Plot' => str_repeat($character, 6000), // 18000 bytes; cap cuts mid-char
        ];

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        // 16384 = 5461 full characters + 1 dangling lead byte -> dropped.
        $this->assertSame(str_repeat($character, 5461), $result['overview']);
        $this->assertSame(16383, strlen($result['overview']));
        $this->assertNotFalse(json_encode($result['overview']), 'capped field must stay valid UTF-8');
    }

    /**
     * [phlix-omdb-011] Consequence: the cap is purely a bound — a genuine
     * multi-kilobyte field below MAX_FIELD_BYTES passes through byte-
     * identical, untouched.
     */
    public function test_text_field_leaves_values_below_the_cap_byte_identical(): void
    {
        $director = str_repeat('Won an award. ', 1170); // 16380 bytes, under the 16384 cap

        $details = [
            'Response' => 'True',
            'Title' => 'Inception',
            'imdbRating' => 'N/A',
            'Ratings' => [],
            'Director' => $director,
        ];

        $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');

        $this->assertSame($director, $result['director']);
    }

    // -------------------------------------------------------------------------
    // W-min75-omdb minors: configure() transport law, poster scheme gate
    // -------------------------------------------------------------------------

    /**
     * [M-OMDB-06 minor] A rotated api_key must reach the wire: configure()
     * discards the self-built transport so the next read rebuilds it from
     * the fresh settings (previously ensureApi() kept serving the client
     * built with the old key forever).
     */
    public function test_configure_rebuilds_the_self_built_transport_for_a_rotated_key(): void
    {
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'first_key'));
        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $ensure->setAccessible(true);
        $apiKey = new \ReflectionProperty(OmdbApi::class, 'apiKey');
        $apiKey->setAccessible(true);

        $first = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $first);

        $plugin->configure(['enabled' => true, 'api_key' => 'second_key']);

        $second = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $second);
        $this->assertNotSame($first, $second, 'configure() must discard the self-built client');
        $this->assertSame('first_key', $apiKey->getValue($first));
        $this->assertSame('second_key', $apiKey->getValue($second));
    }

    /**
     * [M-OMDB-06 minor] Counterpart law: a constructor-injected client is
     * the caller's property — configure() must never null it out (the test
     * seam and any host-injected transport rely on this).
     */
    public function test_configure_keeps_a_constructor_injected_transport(): void
    {
        $prebuilt = new OmdbApi('injected_key');
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $prebuilt);

        $plugin->configure(['enabled' => true, 'api_key' => 'other_key']);

        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $ensure->setAccessible(true);
        $this->assertSame($prebuilt, $ensure->invoke($plugin));
    }

    /**
     * [M-OMDB-07 minor] Poster values that are not strict-lowercase https
     * URLs (plaintext http:, other schemes, uppercase scheme variants,
     * malformed slashes) are dropped: getDetails omits poster_url entirely
     * ([S-omdb-001] absent, never '') and getImages returns []. A tampered
     * or transparently-proxied body must never ship
     * a fetchable non-TLS art URL into host persistence.
     */
    public function test_poster_values_outside_strict_https_are_dropped(): void
    {
        $bad = [
            'http://example.com/poster.jpg',
            'HTTP://EXAMPLE.COM/POSTER.JPG',
            'HTTPS://EXAMPLE.COM/POSTER.JPG',
            'javascript:alert(1)',
            'file:///etc/passwd',
            ' //example.com/poster.jpg',
            'https:/example.com/poster.jpg',
            // allowlisted host, so each row is rejected by the scheme law alone
            'http://m.media-amazon.com/images/M/x.jpg',
            'HTTPS://m.media-amazon.com/images/M/x.jpg',
            'Https://m.media-amazon.com/images/M/x.jpg',
        ];
        foreach ($bad as $poster) {
            $details = ['Response' => 'True', 'Title' => 'Inception', 'Poster' => $poster];

            $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');
            $this->assertArrayNotHasKey(
                'poster_url',
                $result,
                'non-https Poster must leave poster_url absent: ' . $poster
            );

            $images = $this->makeConfiguredPluginWithPoster($details)->getImages('tt1375666');
            $this->assertSame([], $images, 'non-https Poster must yield no images: ' . $poster);
        }
    }

    /**
     * [OMB-11] Poster host tightening: https alone is not enough. A body
     * that is proxied, tampered or simply foreign can carry an https URL
     * whose authority smuggles credentials (userinfo), an explicit port,
     * or a host OMDb never serves art from — every such value would flow
     * into host persistence and a client image loader. Each row must leave
     * poster_url absent in getDetails() and yield [] in getImages().
     */
    public function test_poster_userinfo_port_and_foreign_host_rows_are_dropped(): void
    {
        $bad = [
            // userinfo smuggling (credential leak / host-confusion shapes)
            'https://user:pass@m.media-amazon.com/images/M/x.jpg',
            'https://m.media-amazon.com@evil.example/images/M/x.jpg',
            'https://m.media-amazon.com:443@evil.example/x.jpg',
            'https://m.media-amazon.com\\@evil.example/x.jpg',
            'https://@m.media-amazon.com/images/M/x.jpg',
            // explicit port (canonical OMDb art never carries one)
            'https://m.media-amazon.com:8443/images/M/x.jpg',
            'https://m.media-amazon.com:443/images/M/x.jpg',
            // foreign hosts, including lookalike suffix/prefix tricks
            'https://example.com/poster.jpg',
            'https://evil.example/images/M/x.jpg',
            'https://evilmedia-amazon.com/images/M/x.jpg',
            'https://media-amazon.com.evil.example/images/M/x.jpg',
            'https://m.media-amazon.com.evil.example/x.jpg',
            'https://127.0.0.1/x.jpg',
            'https://[::1]/x.jpg',
            // authority/path delimiter shapes a lenient parser reads differently
            'https://m.media-amazon.com\\images\\M\\x.jpg',
            'https://m.media-amazon.com?u=https://evil.example/x.jpg',
            'https://m.media-amazon.com#@evil.example/x.jpg',
            'https://M.MEDIA-AMAZON.COM/images/M/x.jpg',
            'https://m.media-amazon.com./images/M/x.jpg',
            // malformed DNS labels (empty label, hyphen-edged label)
            'https://m..media-amazon.com/x.jpg',
            'https://a-.media-amazon.com/x.jpg',
        ];
        foreach ($bad as $poster) {
            $details = ['Response' => 'True', 'Title' => 'Inception', 'Poster' => $poster];

            $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');
            $this->assertArrayNotHasKey(
                'poster_url',
                $result,
                'untrusted Poster must leave poster_url absent: ' . $poster
            );

            $images = $this->makeConfiguredPluginWithPoster($details)->getImages('tt1375666');
            $this->assertSame([], $images, 'untrusted Poster must yield no images: ' . $poster);
        }
    }

    /**
     * [OMB-11] Counterpart law: the allowlist must not reject legitimate
     * art. Current OMDb posters live on m.media-amazon.com and carry '@@'
     * inside the PATH (not the authority); historical bodies used the
     * ssl-images-amazon.com and media-imdb.com CDNs. All pass verbatim.
     */
    public function test_poster_on_omdb_art_cdn_hosts_passes_verbatim(): void
    {
        $good = [
            'https://m.media-amazon.com/images/M/MV5BMjAxMzY3NjcxNF5BMl5BanBnXkFtZTcwNTI5OTM0Mw@@._V1_SX300.jpg',
            'https://images-na.ssl-images-amazon.com/images/M/MV5BMTM0MjUzNjkwMl5BMl5BanBnXkFtZTcw@@._V1_SX300.jpg',
            'https://ia.media-imdb.com/images/M/MV5BMTM0MjUzNjkwMl5BMl5BanBnXkFtZTcwNjY0OTk1Mw@@._V1_SX300.jpg',
            'https://media-amazon.com/images/M/x.jpg',
        ];
        foreach ($good as $poster) {
            $details = ['Response' => 'True', 'Title' => 'Inception', 'Poster' => $poster];

            $result = $this->makeConfiguredPluginWithDetails($details)->getDetails('tt1375666');
            $this->assertSame($poster, $result['poster_url'], 'OMDb CDN Poster must pass verbatim: ' . $poster);

            $images = $this->makeConfiguredPluginWithPoster($details)->getImages('tt1375666');
            $this->assertSame(
                ['poster' => [['url' => $poster]]],
                $images,
                'OMDb CDN Poster must yield the image: ' . $poster
            );
        }
    }

    /**
     * Read a source file for the tripwire tests: an unreadable file must
     * fail loudly here, not degrade into an empty string that later
     * string assertions would misattribute to the tripwire itself.
     */
    private static function readSource(string $path): string
    {
        $src = file_get_contents($path);
        if (!is_string($src)) {
            self::fail('tripwire source file must be readable: ' . $path);
        }

        return $src;
    }

    /**
     * [M-OMDB-17 minor] OmdbPlugin lives in namespace
     * Phlix\Plugins\Metadata\Omdb — `use` lines importing its own
     * namespace's classes (OmdbApi, OmdbSettings) are redundant noise and
     * must not return.
     */
    public function test_omdb_plugin_carries_no_same_namespace_imports(): void
    {
        $src = self::readSource(__DIR__ . '/../../src/OmdbPlugin.php');
        $this->assertStringNotContainsString('use Phlix\\Plugins\\Metadata\\Omdb\\', $src);
    }

    // -------------------------------------------------------------------------
    // W-min76-omdb minors: action pinning, parse-don't-revalidate law
    // -------------------------------------------------------------------------

    /**
     * [M-OMDB-13 minor] Estate CI hygiene: every `uses:` reference in
     * .github/workflows must be pinned to a full 40-hex commit SHA — tags
     * and major floats (@v6, @v1) are rewritten upstream and silently
     * change what runs on our runners. The sibling phlix-plugin-example
     * pins in exactly this shape.
     */
    public function test_github_workflows_pin_every_action_to_a_full_sha(): void
    {
        $files = glob(__DIR__ . '/../../.github/workflows/*.yml');
        $this->assertIsArray($files);
        $this->assertNotEmpty($files, 'the workflows directory must exist');

        $checked = 0;
        foreach ($files as $file) {
            $lines = file($file);
            if ($lines === false) {
                $this->fail('workflow file must be readable: ' . $file);
            }
            foreach ($lines as $lineNo => $line) {
                if (preg_match('/^\s*-?\s*uses:\s*(\S+)/', $line, $m) !== 1) {
                    continue;
                }
                $checked++;
                $this->assertMatchesRegularExpression(
                    '/@[0-9a-f]{40}$/',
                    $m[1],
                    sprintf('%s:%d floats an action ref — pin it to a full SHA', basename($file), $lineNo + 1)
                );
            }
        }
        $this->assertGreaterThan(0, $checked, 'the tripwire must actually observe uses: lines');
    }

    /**
     * [M-OMDB-19 minor] OmdbApi::search() is the parse boundary: its return
     * is typed list<array{imdb_id: non-empty string, title: string, ...}>.
     * The plugin must map rows directly — re-validating is_array()/
     * is_string() over already-parsed rows is double validation and must
     * not creep back. is_array( in the plugin source is the canary.
     */
    public function test_plugin_does_not_revalidate_rows_the_api_layer_already_parsed(): void
    {
        $src = self::readSource(__DIR__ . '/../../src/OmdbPlugin.php');
        $this->assertStringNotContainsString('is_array(', $src);
    }

    /**
     * [PG-196] configure() surfaces boundary drift: mistyped settings_json
     * keys land on their fail-safe default AND name themselves in one
     * warning. Key NAMES only — a mistyped api_key value is still a secret.
     */
    public function test_configure_logs_rejected_setting_keys_without_their_values(): void
    {
        $logger = new OmdbCapturingLogger();
        $plugin = new OmdbPlugin(logger: $logger);

        $plugin->configure(['enabled' => true, 'api_key' => 'k', 'cache_ttl_seconds' => 'not-a-number']);

        $this->assertCount(1, $logger->records);
        [, $message, $context] = $logger->records[0];
        $this->assertSame('OMDb ignored settings with the wrong value type and used the defaults instead; correct these settings in the OMDb plugin configuration', $message);
        $this->assertSame(['cache_ttl_seconds'], $context['keys']);
        $this->assertStringNotContainsString('not-a-number', serialize($context));
    }

    public function test_configure_with_clean_settings_logs_no_drift_warning(): void
    {
        $logger = new OmdbCapturingLogger();
        $plugin = new OmdbPlugin(logger: $logger);

        $plugin->configure(['enabled' => true, 'api_key' => 'k', 'cache_ttl_seconds' => '3600']);

        $this->assertSame([], $logger->records);
        $this->assertSame(3600, $plugin->getSettings()->cacheTtlSeconds);
    }

    /**
     * [phlix-omdb-014] Lifecycle truth: the host order is configure() BEFORE
     * onEnable(), so the drift warning fires while the plugin still holds a
     * NullLogger — into the void. The names must latch and onEnable() must
     * replay them once through the container logger, with the same text and
     * the same names-only context the immediate path uses.
     */
    public function test_configure_then_enable_replays_the_rejected_keys_warning(): void
    {
        $containerLogger = new OmdbCapturingLogger();
        $plugin = new OmdbPlugin();

        // NullLogger at configure time: nothing reaches any sink yet, but
        // the names are latched rather than swallowed.
        $plugin->configure(['enabled' => true, 'api_key' => 'k', 'cache_ttl_seconds' => 'not-a-number']);
        $latch = new \ReflectionProperty(OmdbPlugin::class, 'pendingRejectedKeysWarning');
        $this->assertSame(['cache_ttl_seconds'], $latch->getValue($plugin));

        $plugin->onEnable($this->makeContainer($containerLogger));

        // [S-omdb-028] The cold-boot transport build adds the grace arm as a
        // second record; the replayed drift warning keeps the first position.
        $this->assertCount(2, $containerLogger->records);
        [$level, $message, $context] = $containerLogger->records[0];
        $this->assertSame(\Psr\Log\LogLevel::WARNING, $level);
        $this->assertSame('OMDb ignored settings with the wrong value type and used the defaults instead; correct these settings in the OMDb plugin configuration', $message);
        $this->assertSame(['cache_ttl_seconds'], $context['keys']);
        $this->assertStringNotContainsString('not-a-number', serialize($containerLogger->records));

        // The latch is consumed by the replay: onEnable is one-shot and a
        // re-run must never double-report the same drift. The grace must not
        // double-fire either: the transport is already live, so onEnable's
        // second pass builds nothing and adds nothing.
        $this->assertNull($latch->getValue($plugin), 'the replay must clear the latch');
        $plugin->onEnable($this->makeContainer($containerLogger));
        $this->assertCount(2, $containerLogger->records, 'a consumed latch must not replay twice, and a warm transport must not re-grace');
    }

    /**
     * [phlix-omdb-014] The latch always mirrors the LATEST configure: a
     * clean re-configure (no rejected keys) clears a pending drift report,
     * so onEnable never replays a warning about settings the operator has
     * since fixed.
     */
    public function test_clean_reconfigure_clears_a_pending_drift_latch(): void
    {
        $containerLogger = new OmdbCapturingLogger();
        $plugin = new OmdbPlugin();

        $plugin->configure(['enabled' => true, 'api_key' => 'k', 'cache_ttl_seconds' => 'not-a-number']);
        $latch = new \ReflectionProperty(OmdbPlugin::class, 'pendingRejectedKeysWarning');
        $this->assertSame(['cache_ttl_seconds'], $latch->getValue($plugin));

        $plugin->configure(['enabled' => true, 'api_key' => 'k', 'cache_ttl_seconds' => 3600]);
        $this->assertNull($latch->getValue($plugin), 'a clean configure must clear a stale drift latch');

        $plugin->onEnable($this->makeContainer($containerLogger));

        // TLS verification stays on, so onEnable's own wire step stays silent
        // about posture: a cleared latch must produce no drift record at all.
        // [S-omdb-028] The only record is the cold-boot grace arm — the
        // transport build's quota guard, not a settings report.
        $this->assertCount(1, $containerLogger->records);
        $this->assertStringContainsString('cold start', (string) $containerLogger->records[0][1]);
        $this->assertStringNotContainsString('wrong value type', serialize($containerLogger->records));
    }

    /**
     * [phlix-omdb-014] With a real logger already wired, configure() warns
     * immediately and keeps no latch — the replay path must not double-log
     * what the operator already received.
     */
    public function test_configure_with_a_real_logger_warns_immediately_without_latching(): void
    {
        $logger = new OmdbCapturingLogger();
        $plugin = new OmdbPlugin(logger: $logger);

        $plugin->configure(['enabled' => true, 'api_key' => 'k', 'cache_ttl_seconds' => 'not-a-number']);

        $this->assertCount(1, $logger->records);
        $this->assertNull(
            (new \ReflectionProperty(OmdbPlugin::class, 'pendingRejectedKeysWarning'))->getValue($plugin),
            'an immediate warning must not also latch'
        );

        $plugin->onEnable($this->makeContainer(new OmdbCapturingLogger()));

        // [S-omdb-028] The cold-boot build adds the grace arm as a second
        // record; what must NOT appear is a second drift warning.
        $this->assertCount(2, $logger->records, 'onEnable must not replay an already-delivered warning');
        $this->assertStringNotContainsString('wrong value type', (string) $logger->records[1][1]);
        $this->assertStringContainsString('cold start', (string) $logger->records[1][1]);
    }

    // -------------------------------------------------------------------------
    // [OMB-4] TLS-verification opt-out is surfaced as a warning.
    // -------------------------------------------------------------------------

    /**
     * Consequence: building the transport with TLS verification off logs
     * exactly one warning through the injected logger — fixed text, no
     * context, no setting key name and no credential material.
     */
    public function test_ensure_api_warns_once_when_tls_verification_disabled(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{mixed, string, array<array-key, mixed>}> */
            public array $records = [];

            /** @param string|\Stringable $message */
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
        $plugin = new OmdbPlugin(
            new OmdbSettings(enabled: true, apiKey: 'tls_secret_key', useSslVerification: false),
            $logger,
        );

        $method = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $first = $method->invoke($plugin);
        $second = $method->invoke($plugin);

        $this->assertInstanceOf(OmdbApi::class, $first);
        $this->assertSame($first, $second);
        $this->assertSame([[
            \Psr\Log\LogLevel::WARNING,
            'OMDb TLS certificate verification is disabled: '
                . 'outbound requests and their credentials can be intercepted in transit',
            [],
        ]], $logger->records);
        $this->assertSame(OmdbPlugin::TLS_VERIFICATION_DISABLED_WARNING, $logger->records[0][1]);
        $this->assertStringNotContainsString('tls_secret_key', serialize($logger->records));
        $this->assertStringNotContainsString('api_key', serialize($logger->records));
        $this->assertStringNotContainsString('use_ssl_verification', serialize($logger->records));
    }

    /**
     * Consequence: the default (verification on) posture logs nothing.
     */
    public function test_ensure_api_does_not_warn_when_tls_verification_enabled(): void
    {
        $logger = new OmdbCapturingLogger();
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'k'), $logger);

        $method = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $this->assertInstanceOf(OmdbApi::class, $method->invoke($plugin));
        $this->assertSame([], $logger->records);
    }

    /**
     * [phlix-omdb-017] Policy: configure() rebuilds a self-built transport only
     * when a transport fingerprint (API key, TLS posture, cache TTL) actually
     * changed. A save that merely touches unrelated keys keeps the SAME client
     * alive — with its response cache. The old law discarded it on every
     * configure call, silently re-opening quota burn after every plugin save.
     */
    public function test_configure_keeps_the_self_built_transport_when_fingerprint_unchanged(): void
    {
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'));
        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $warm = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $warm);

        $seed = [
            'slot-a' => ['Response' => 'True', 'Title' => 'Inception', '_cached_at' => 1.0],
        ];
        (new \ReflectionProperty(OmdbApi::class, 'cache'))->setValue($warm, $seed);

        $plugin->configure(['enabled' => false, 'api_key' => 'key']);

        $again = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $again);
        $this->assertSame($warm, $again);
        $this->assertSame($seed, (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($again));
    }

    /**
     * [phlix-omdb-017] Rebuild split: cache slots are key-free identity
     * ([phlix-omdb-016]) so they replay across a rotated key; the cooldown was
     * EARNED by the old key's quota and must die with it — a repaired key gets
     * a fresh dispatch, never a borrowed timeout.
     */
    public function test_configure_rotating_the_key_carries_the_cache_but_not_the_cooldown(): void
    {
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'first_key'));
        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $warm = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $warm);

        $seed = [
            'slot-a' => ['Response' => 'True', 'Title' => 'Inception', '_cached_at' => 1.0],
        ];
        (new \ReflectionProperty(OmdbApi::class, 'cache'))->setValue($warm, $seed);
        (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->setValue($warm, time() + 7200);

        $plugin->configure(['enabled' => true, 'api_key' => 'second_key']);

        $replacement = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $replacement);
        $this->assertNotSame($warm, $replacement);
        $this->assertSame($seed, (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($replacement));
        $this->assertSame(0, (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($replacement));
    }

    /**
     * [phlix-omdb-017] A TTL-only change still rebuilds (the new staleness law
     * must bind), but the same key earned the cooldown, so it carries onto the
     * replacement transport.
     */
    public function test_configure_changing_only_the_ttl_carries_cache_and_cooldown(): void
    {
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'first_key'));
        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $warm = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $warm);

        $seed = [
            'slot-a' => ['Response' => 'True', 'Title' => 'Inception', '_cached_at' => 1.0],
        ];
        $cooldown = time() + 7200;
        (new \ReflectionProperty(OmdbApi::class, 'cache'))->setValue($warm, $seed);
        (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->setValue($warm, $cooldown);

        $plugin->configure(['enabled' => true, 'api_key' => 'first_key', 'cache_ttl_seconds' => 60]);

        $replacement = $ensure->invoke($plugin);
        $this->assertInstanceOf(OmdbApi::class, $replacement);
        $this->assertNotSame($warm, $replacement);
        $this->assertSame($seed, (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($replacement));
        $this->assertSame(
            $cooldown,
            (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($replacement)
        );
    }

    /**
     * [phlix-omdb-019] The TLS opt-out is no longer a once-per-transport-build
     * notice: while the posture stays active it re-announces itself on the
     * reminder interval — and the throttle keeps back-to-back reads silent.
     */
    public function test_tls_warning_reminds_again_after_the_interval(): void
    {
        $logger = new OmdbCapturingLogger();
        $plugin = new OmdbPlugin(
            new OmdbSettings(enabled: true, apiKey: 'key', useSslVerification: false),
            $logger
        );
        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');
        $interval = (new \ReflectionClass(OmdbPlugin::class))->getConstant('TLS_REMINDER_INTERVAL_SEC');
        $this->assertIsFloat($interval);

        $ensure->invoke($plugin);
        $this->assertCount(1, $logger->records);

        $ensure->invoke($plugin);
        $this->assertCount(1, $logger->records);

        $rewind = new \ReflectionProperty(OmdbPlugin::class, 'tlsWarnedAt');
        $rewind->setValue($plugin, (hrtime(true) / 1_000_000_000.0) - $interval - 10.0);

        $ensure->invoke($plugin);
        $this->assertCount(2, $logger->records);
        $this->assertSame(\Psr\Log\LogLevel::WARNING, $logger->records[1][0] ?? null);
        $this->assertSame(OmdbPlugin::TLS_VERIFICATION_DISABLED_WARNING, $logger->records[1][1] ?? null);
    }

    /**
     * [S-omdb-11 r1 / OMB-4 law preserved] The reuse-path reminder describes
     * the SETTINGS posture, which only self-built transports are guaranteed to
     * carry: an injected client holds its own constructor posture and the
     * opt-out setting can never reach it without a rebuild (rebuilds apply
     * only when apiSelfBuilt). Reads through an injected client therefore stay
     * silent no matter what the settings say — the OMB-4 warning was strictly
     * a build-path event pre-change and must not become an injected-client
     * one. The interval rewind proves the silence comes from the self-built
     * guard, not from the reminder throttle.
     */
    public function test_tls_reminder_never_fires_for_an_injected_client(): void
    {
        $logger = new OmdbCapturingLogger();
        $injected = new OmdbApi('key', true, 3600, $logger);
        $plugin = new OmdbPlugin(
            new OmdbSettings(enabled: true, apiKey: 'key', useSslVerification: false),
            $logger,
            $injected,
        );
        $ensure = new \ReflectionMethod(OmdbPlugin::class, 'ensureApi');

        $ensure->invoke($plugin);
        $ensure->invoke($plugin);
        $rewind = new \ReflectionProperty(OmdbPlugin::class, 'tlsWarnedAt');
        $rewind->setValue($plugin, (hrtime(true) / 1_000_000_000.0) - 7200.0);
        $ensure->invoke($plugin);
        $this->assertSame($injected, $ensure->invoke($plugin), 'the injected client must stay the active transport');

        $this->assertSame(
            [],
            $logger->records,
            'settings posture must never be attributed to an injected transport'
        );
    }

    /**
     * [phlix-omdb-028] End-to-end quota shield: with cache_ttl_seconds=0 the
     * response cache admits nothing, so getDetails + getImages of the same id
     * must still cost exactly ONE upstream fetch — the dedup window owns the
     * job the cache cannot.
     */
    public function test_get_details_and_get_images_dedupe_to_one_upstream_fetch_at_ttl_zero(): void
    {
        $calls = 0;
        $fetcher = static function (string $url) use (&$calls): array {
            $calls++;

            return [
                'Response' => 'True',
                'Title' => 'Inception',
                'Poster' => 'https://m.media-amazon.com/x.jpg',
            ];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);
        $plugin = new OmdbPlugin(new OmdbSettings(enabled: true, apiKey: 'key'), null, $api);

        $details = $plugin->getDetails('tt1375666');
        $images = $plugin->getImages('tt1375666');

        $this->assertSame('Inception', $details['title'] ?? null);

        $poster = $images['poster'] ?? null;
        $this->assertIsArray($poster);
        $row = $poster[0] ?? null;
        $this->assertIsArray($row);
        $this->assertSame('https://m.media-amazon.com/x.jpg', $row['url'] ?? null);

        $this->assertSame(1, $calls, 'ttl=0 must not double-burn quota between getDetails and getImages');
    }
}
