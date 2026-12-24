<?php

/**
 * Unit tests for OmdbApi.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb\Tests;

use Phlix\Plugins\Metadata\Omdb\OmdbApi;
use Phlix\Plugins\Metadata\Omdb\OmdbPlugin;
use Phlix\Plugins\Metadata\Omdb\Tests\Support\OmdbCapturingLogger;
use Phlix\Plugins\Metadata\Omdb\Tests\Support\OmdbFakeHttpClient;
use PHPUnit\Framework\TestCase;

final class OmdbApiTest extends TestCase
{
    /**
     * Canary secret. Every redaction assertion checks this exact substring is
     * absent from log surfaces; tests never embed a real-looking key elsewhere.
     */
    private const CANARY_KEY = 'canary-omdb-key-9f3a7c';

    /**
     * [S-omdb-021] UTC day length — the calendar quantum of the day-reset
     * cooldown, mirroring the private src constant so the midnight-exactness
     * asserts can recompute the expected instant from a captured base.
     */
    private const UTC_DAY_SECONDS = 86400;

    public function test_extract_ratings_parses_imdb_rating(): void
    {
        $details = [
            'imdbRating' => '8.8',
            'Ratings' => [],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertSame(8.8, $ratings['imdb']);
        $this->assertNull($ratings['rotten_tomatoes']);
        $this->assertNull($ratings['metascore']);
    }

    public function test_extract_ratings_parses_rotten_tomatoes_percentage(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => '97%'],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertSame(9.7, $ratings['rotten_tomatoes']);
    }

    public function test_extract_ratings_parses_metascore_fraction(): void
    {
        $details = [
            'imdbRating' => '8.5',
            'Ratings' => [
                ['Source' => 'Metacritic', 'Value' => '72/100'],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertSame(7.2, $ratings['metascore']);
    }

    public function test_extract_ratings_handles_all_sources(): void
    {
        $details = [
            'imdbRating' => '8.5',
            'Ratings' => [
                ['Source' => 'Internet Movie Database', 'Value' => '8.5/10'],
                ['Source' => 'Rotten Tomatoes', 'Value' => '91%'],
                ['Source' => 'Metacritic', 'Value' => '64/100'],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertSame(8.5, $ratings['imdb']);
        $this->assertSame(9.1, $ratings['rotten_tomatoes']);
        $this->assertSame(6.4, $ratings['metascore']);
    }

    public function test_extract_ratings_handles_missing_ratings(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['imdb']);
        $this->assertNull($ratings['rotten_tomatoes']);
        $this->assertNull($ratings['metascore']);
    }

    public function test_extract_ratings_handles_na_values(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => 'N/A'],
                ['Source' => 'Metacritic', 'Value' => 'N/A'],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['imdb']);
        $this->assertNull($ratings['rotten_tomatoes']);
        $this->assertNull($ratings['metascore']);
    }

    public function test_extract_ratings_handles_missing_keys(): void
    {
        $details = [];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['imdb']);
        $this->assertNull($ratings['rotten_tomatoes']);
        $this->assertNull($ratings['metascore']);
    }

    public function test_extract_ratings_rounds_to_one_decimal(): void
    {
        $details = [
            'imdbRating' => '8.8',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => '92%'],
                ['Source' => 'Metacritic', 'Value' => '64/100'],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertEqualsWithDelta(8.8, $ratings['imdb'], 0.01);
        $this->assertEqualsWithDelta(9.2, $ratings['rotten_tomatoes'], 0.01);
        $this->assertEqualsWithDelta(6.4, $ratings['metascore'], 0.01);
    }

    /**
     * [phlix-omdb-022] Consequence: first-valid-wins — duplicate source rows
     * keep the FIRST valid score; a later row (good or junk) can never
     * clobber the settled value.
     */
    public function test_extract_ratings_duplicate_source_rows_keep_the_first_valid_score(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => '95%'],
                ['Source' => 'Rotten Tomatoes', 'Value' => '10%'],
                ['Source' => 'Metacritic', 'Value' => '72/100'],
                ['Source' => 'Metacritic', 'Value' => '20/100'],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertSame(9.5, $ratings['rotten_tomatoes']);
        $this->assertSame(7.2, $ratings['metascore']);
    }

    /**
     * [phlix-omdb-022] Consequence: a junk row neither clobbers an earlier
     * valid score (the old unconditional overwrite turned '95%' + 'junk'
     * into null) nor blocks a later valid one ('N/A' first still yields the
     * second row's score).
     */
    public function test_extract_ratings_junk_rows_cannot_clobber_or_prevent_a_valid_score(): void
    {
        $after = OmdbApi::extractRatings([
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => '95%'],
                ['Source' => 'Rotten Tomatoes', 'Value' => 'junk'],
                ['Source' => 'Metacritic', 'Value' => '72/100'],
                ['Source' => 'Metacritic', 'Value' => 'N/A'],
            ],
        ]);
        $this->assertSame(9.5, $after['rotten_tomatoes'], 'junk row must not clobber the earlier good RT score');
        $this->assertSame(7.2, $after['metascore'], 'N/A row must not clobber the earlier good Metacritic score');

        $before = OmdbApi::extractRatings([
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => 'N/A'],
                ['Source' => 'Rotten Tomatoes', 'Value' => '88%'],
                ['Source' => 'Metacritic', 'Value' => 'garbage'],
                ['Source' => 'Metacritic', 'Value' => '50/100'],
            ],
        ]);
        $this->assertSame(
            8.8,
            $before['rotten_tomatoes'],
            'junk first row must not lock out the later valid RT score'
        );
        $this->assertSame(
            5.0,
            $before['metascore'],
            'garbage first row must not lock out the later valid Metacritic score'
        );
    }

    /**
     * Consequence: the OMDb endpoint is HTTPS, never plaintext http.
     */
    public function test_api_base_is_https(): void
    {
        $base = (new \ReflectionClass(OmdbApi::class))->getConstant('API_BASE');

        $this->assertIsString($base);
        $this->assertStringStartsWith('https://', $base);
    }

    /**
     * Consequence: the default transport is the non-blocking Workerman
     * cooperative-wait HTTP client — not curl/file_get_contents.
     */
    public function test_default_transport_is_workerman_http_client(): void
    {
        $api = new OmdbApi('key');

        $method = new \ReflectionMethod(OmdbApi::class, 'getHttpClient');
        $method->setAccessible(true);
        $client = $method->invoke($api);

        $this->assertInstanceOf(\Workerman\Http\Client::class, $client);
    }

    /**
     * Consequence: the injected fetcher seam is honoured (no network),
     * proving the transport is a replaceable, non-blocking indirection.
     */
    public function test_json_fetcher_seam_bypasses_network(): void
    {
        $data = ['Response' => 'True', 'Title' => 'Inception', 'imdbRating' => '8.8'];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->getByImdbId('tt1375666');

        $this->assertNotNull($result);
        $this->assertSame('Inception', $result['Title']);
    }

    public function test_search_returns_empty_array_on_null_response(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): ?array => null);

        $result = $api->search('Inception');

        $this->assertSame([], $result);
    }

    public function test_search_returns_empty_array_on_false_response(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => ['Response' => 'False']);

        $result = $api->search('Inception');

        $this->assertSame([], $result);
    }

    public function test_search_returns_empty_array_when_search_key_missing(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => ['Response' => 'True']);

        $result = $api->search('Inception');

        $this->assertSame([], $result);
    }

    public function test_search_returns_empty_array_when_results_not_array(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => ['Response' => 'True', 'Search' => 'not an array']);

        $result = $api->search('Inception');

        $this->assertSame([], $result);
    }

    public function test_search_returns_formatted_results(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                ['imdbID' => 'tt1375666', 'Title' => 'Inception', 'Year' => '2010', 'Type' => 'movie'],
                ['imdbID' => 'tt0816692', 'Title' => 'Interstellar', 'Year' => '2014', 'Type' => 'movie'],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertCount(2, $result);
        $this->assertSame('tt1375666', $result[0]['imdb_id']);
        $this->assertSame('Inception', $result[0]['title']);
        $this->assertSame('2010', $result[0]['year']);
        $this->assertSame('movie', $result[0]['type']);
    }

    public function test_search_skips_results_with_empty_imdb_id(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                ['imdbID' => '', 'Title' => 'Inception', 'Year' => '2010', 'Type' => 'movie'],
                ['imdbID' => 'tt0816692', 'Title' => 'Interstellar', 'Year' => '2014', 'Type' => 'movie'],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertCount(1, $result);
        $this->assertSame('tt0816692', $result[0]['imdb_id']);
    }

    /**
     * [phlix-omdb-024] Consequence: the 'N/A' imdbID sentinel (OMDb's "no id"
     * marker, folded case/whitespace like textField()'s sentinel) is dropped
     * alongside '' — such a row can never round-trip through getByImdbId().
     * Year/type carrying 'N/A' stay verbatim passthrough (that asymmetry is
     * pinned by the boundary key-set test); only the unusable KEY rows go.
     */
    public function test_search_drops_rows_with_na_imdb_id_sentinel(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                ['imdbID' => 'N/A', 'Title' => 'Orphan Row', 'Year' => '2020', 'Type' => 'movie'],
                ['imdbID' => ' n/a ', 'Title' => 'Folded Orphan', 'Year' => '2021', 'Type' => 'movie'],
                ['imdbID' => 'tt1375666', 'Title' => 'Inception', 'Year' => 'N/A', 'Type' => 'movie'],
                ['imdbID' => 'tt0957970', 'Title' => 'Inception: IMAX', 'Year' => '2010', 'Type' => 'N/A'],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertCount(2, $result);
        $this->assertSame('tt1375666', $result[0]['imdb_id']);
        $this->assertSame('N/A', $result[0]['year'], 'year stays verbatim passthrough');
        $this->assertSame('tt0957970', $result[1]['imdb_id']);
        $this->assertSame('N/A', $result[1]['type'], 'type stays verbatim passthrough');
    }

    public function test_search_handles_year_parameter(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                ['imdbID' => 'tt1375666', 'Title' => 'Inception', 'Year' => '2010', 'Type' => 'movie'],
            ],
        ];
        $capturedUrl = null;
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$capturedUrl, $data): array {
            $capturedUrl = $url;
            return $data;
        });

        $api->search('Inception', 2010);

        $this->assertNotNull($capturedUrl);
        $this->assertStringContainsString('y=2010', $capturedUrl);
    }

    public function test_search_skips_non_array_results(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                'not an array',
                ['imdbID' => 'tt1375666', 'Title' => 'Inception', 'Year' => '2010', 'Type' => 'movie'],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertCount(1, $result);
        $this->assertSame('tt1375666', $result[0]['imdb_id']);
    }

    /**
     * [S-omdb-007, omdb-008] The search() parse boundary now runs the
     * shared FieldSanitizer choke: row Title/Year/Type lose every C0/DEL/C1
     * control byte (the kept newline family \t \n \r survives byte-
     * identical) before they cross to the host. The old copy was
     * is_string-only, so ESC/ANSI/C1 sequences reached host persistence,
     * logs and TV UIs through the search path alone.
     */
    public function test_search_rows_pass_the_control_byte_strip_choke(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                [
                    'imdbID' => 'tt1375666',
                    'Title' => "In\x1b[31mception\x00\xC2\x8B",
                    'Year' => "20\x7F10\x1F",
                    'Type' => "movi\x08e",
                ],
                [
                    // The kept newline family must survive untouched.
                    'imdbID' => 'tt0816692',
                    'Title' => "Two\nLines\tTabbed\rReturn",
                    'Year' => '2014',
                    'Type' => 'movie',
                ],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertCount(2, $result);
        $this->assertSame('In[31mception', $result[0]['title']);
        $this->assertSame('2010', $result[0]['year']);
        $this->assertSame('movie', $result[0]['type']);
        $this->assertSame("Two\nLines\tTabbed\rReturn", $result[1]['title']);
    }

    /**
     * [S-omdb-007, omdb-008] The same choke's MAX_FIELD_BYTES byte cap
     * applies to search rows: a hostile 3 MiB Title emerges bounded to the
     * documented bound (never megabytes of junk toward host persistence/UI),
     * and a cap landing mid-character drops the dangling fragment so the
     * emitted string stays valid UTF-8 — the boundary shares the detail
     * path's capField law verbatim, pinned here on the search arm.
     */
    public function test_search_rows_are_byte_capped_at_the_documented_bound(): void
    {
        $character = "\u{6F22}"; // 3-byte UTF-8 sequence
        $data = [
            'Response' => 'True',
            'Search' => [
                [
                    'imdbID' => 'tt1375666',
                    'Title' => str_repeat('a', 3 * 1024 * 1024),
                    'Year' => '2010',
                    'Type' => 'movie',
                ],
                [
                    'imdbID' => 'tt0816692',
                    'Title' => str_repeat($character, 6000), // 18000 bytes; cap cuts mid-char
                    'Year' => '2014',
                    'Type' => 'movie',
                ],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertCount(2, $result);
        $this->assertSame(16384, strlen($result[0]['title']));
        // 16384 = 5461 full characters + 1 dangling lead byte -> dropped.
        $this->assertSame(str_repeat($character, 5461), $result[1]['title']);
        $this->assertNotFalse(json_encode($result[1]['title']), 'capped row title must stay valid UTF-8');
    }

    /**
     * [S-omdb-007, omdb-030] Validated-success law at the search boundary:
     * rows proceed ONLY on the literal `Response === 'True'`, mirroring
     * getByImdbId's gate. A body with no Response member, or a junk one,
     * carrying a well-formed Search list answers the empty shortlist AND
     * announces itself through a warning (the silent [] used to be
     * indistinguishable from "no matches" in the log stream).
     *
     * @param array<string, mixed> $body Unvalidated canned envelope
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unvalidatedSearchEnvelopeProvider')]
    public function test_search_proceeds_only_on_validated_true_response(array $body): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger, static fn(string $url): array => $body);

        $result = $api->search('Inception');

        $this->assertSame([], $result, 'an unvalidated envelope never yields rows');
        $this->assertCount(1, $logger->records, 'the refusal announces itself');
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('unvalidated response envelope', $message);
        // C1 custody: the warning carries the URL only in redacted shape.
        $this->assertStringNotContainsString(self::CANARY_KEY, (string) json_encode($context));
        $this->assertStringContainsString('apikey=' . OmdbApi::MASKED_APIKEY, self::contextString($context, 'url'));
    }

    /**
     * @return array<string, array{body: array<string, mixed>}>
     */
    public static function unvalidatedSearchEnvelopeProvider(): array
    {
        $rows = [['imdbID' => 'tt1375666', 'Title' => 'Inception', 'Year' => '2010', 'Type' => 'movie']];

        return [
            'Response key absent' => ['body' => ['Search' => $rows]],
            'Response junk string' => ['body' => ['Response' => 'garbage', 'Search' => $rows]],
            'Response true lowercase' => ['body' => ['Response' => 'true', 'Search' => $rows]],
            'Response not a string' => ['body' => ['Response' => 1, 'Search' => $rows]],
        ];
    }

    /**
     * [S-omdb-007, omdb-031] imdbID carries getByImdbId's own format law
     * (`^tt\d{7,10}$`) at the boundary: every surfaced id round-trips
     * through the detail lookup, so a junk id can never flow to the host
     * and fail there as an unexplained null. The 7-digit and 10-digit
     * bounds stay admissible (same window as getByImdbId).
     */
    public function test_search_gates_imdb_ids_to_the_tt_shape(): void
    {
        $row = static fn(string $id): array => ['imdbID' => $id, 'Title' => 'X', 'Year' => '2010', 'Type' => 'movie'];
        $data = [
            'Response' => 'True',
            'Search' => [
                $row('tt1375666'),      // 7 digits — admissible
                $row('tt1375666666'),   // 10 digits — admissible
                $row('tt137566'),       // 6 digits — below the bound
                $row('tt13756666666'),  // 11 digits — above the bound
                $row('nm1375666'),      // wrong prefix
                $row('ttabcd123'),      // non-digit run
                $row(''),               // empty
                $row('N/A'),            // the folded sentinel still drops
                ['imdbID' => 1375666, 'Title' => 'X', 'Year' => '2010', 'Type' => 'movie'], // non-string
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertSame(['tt1375666', 'tt1375666666'], array_column($result, 'imdb_id'));
    }

    /**
     * [S-omdb-007, omdb-044] The imdbID-key-ABSENT row variant OMDb really
     * emits (untitled entries) was never fed: the shape gate must drop such
     * a row cleanly — no error, no warning, the rest of the shortlist
     * intact — so a future refactor to direct ['imdbID'] access cannot
     * fatal on real upstream rows with zero test red.
     */
    public function test_search_drops_a_row_without_the_imdb_id_key_without_error(): void
    {
        $logger = new OmdbCapturingLogger();
        $data = [
            'Response' => 'True',
            'Search' => [
                ['Title' => 'Orphan Row', 'Year' => '2020', 'Type' => 'movie'],
                ['imdbID' => 'tt1375666', 'Title' => 'Inception', 'Year' => '2010', 'Type' => 'movie'],
            ],
        ];
        $api = new OmdbApi('key', true, 0, $logger, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertCount(1, $result);
        $this->assertSame('tt1375666', $result[0]['imdb_id']);
        $this->assertSame([], $logger->records, 'a key-absent row is a shape decision, not an error');
    }

    /**
     * [S-omdb-007, omdb-021] URL-shape pin on both arms: the search query
     * is exactly {s, apikey} plus the optional y hint — page, type and
     * full NEVER enter it. The page-1-only law was documented in two
     * places and pinned nowhere; smuggling a page parameter would silently
     * change what "first-page shortlist" means. The details arm's
     * plot=full must not leak into the search URL either.
     */
    public function test_search_url_carries_only_the_s_apikey_and_optional_y_parameters(): void
    {
        $captured = [];
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$captured): array {
            $captured[] = $url;

            return ['Response' => 'True', 'Search' => []];
        });

        $api->search('Inception');
        $api->search('Inception', 2010);

        $this->assertCount(2, $captured);
        $this->assertSame('https://www.omdbapi.com/?s=Inception&apikey=key', $captured[0]);

        $absentYearQuery = [];
        parse_str((string) parse_url($captured[0], PHP_URL_QUERY), $absentYearQuery);
        $hintedYearQuery = [];
        parse_str((string) parse_url($captured[1], PHP_URL_QUERY), $hintedYearQuery);

        $this->assertSame(['s', 'apikey'], array_keys($absentYearQuery));
        $this->assertSame(['s', 'apikey', 'y'], array_keys($hintedYearQuery));
        $this->assertSame('2010', $hintedYearQuery['y']);
        foreach (['page', 'type', 'full', 'plot'] as $smuggled) {
            $this->assertArrayNotHasKey($smuggled, $absentYearQuery, "search must never send {$smuggled}");
            $this->assertArrayNotHasKey($smuggled, $hintedYearQuery, "search must never send {$smuggled}");
        }
    }

    /**
     * [S-omdb-007, omdb-021] The real wire carries members the fixtures
     * never represented: envelope-level totalResults and per-row Poster.
     * Both are ignored without corrupting the shortlist — every emitted row
     * keeps exactly the four pinned keys, whatever the upstream row shape.
     */
    public function test_search_ignores_total_results_and_poster_shaped_wire_members(): void
    {
        $data = [
            'Response' => 'True',
            'totalResults' => '142',
            'Search' => [
                [
                    'imdbID' => 'tt1375666',
                    'Title' => 'Inception',
                    'Year' => '2010',
                    'Type' => 'movie',
                    'Poster' => 'https://m.media-amazon.com/images/M/MV5BMjAxMzY3NjcxXkEyXkFqcGdeQXVyNjU0OTQ0OTY@._V1_SX300.jpg',
                ],
                [
                    'imdbID' => 'tt0816692',
                    'Title' => 'Interstellar',
                    'Year' => '2014',
                    'Type' => 'movie',
                    'Poster' => 'N/A',
                ],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');

        $this->assertSame([
            ['imdb_id' => 'tt1375666', 'title' => 'Inception', 'year' => '2010', 'type' => 'movie'],
            ['imdb_id' => 'tt0816692', 'title' => 'Interstellar', 'year' => '2014', 'type' => 'movie'],
        ], $result);
    }

    /**
     * [S-omdb-023, omdb-023] Year-match defense, stated as the host's own
     * binding: PluginSourceConsultation forwards options['year'] and takes
     * $hits[0] with no year comparison of its own. A common-title collision
     * whose page-1 LEADER carries the wrong year used to pin that wrong tt
     * id (and its ratings) onto the media item. With an int hint the
     * shortlist is partitioned so a Year-prefix match leads — the first
     * element of the returned list IS the hinted-year row whenever page 1
     * carries one.
     */
    public function test_search_year_hint_ranks_a_prefix_matching_row_ahead_of_the_raw_first_row(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                // The page-1 leader is the WRONG title for the hint.
                ['imdbID' => 'tt0957970', 'Title' => 'Inception', 'Year' => '2015', 'Type' => 'movie'],
                ['imdbID' => 'tt1375666', 'Title' => 'Inception', 'Year' => '2010', 'Type' => 'movie'],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $hits = $api->search('Inception', 2010);

        $this->assertCount(2, $hits, 'the ranking is a defense, never a filter');
        $this->assertSame('tt1375666', $hits[0]['imdb_id'], '$hits[0] must land the hinted year');
        $this->assertSame('tt0957970', $hits[1]['imdb_id'], 'the contradicting row survives, demoted');
    }

    /**
     * [S-omdb-023] The partition is STABLE: the shortlist keeps exactly the
     * same rows and the relative order inside each group is untouched — a
     * hint may only move matching rows ahead of contradicting ones, never
     * reorder within a group and never drop a row.
     */
    public function test_search_year_ranking_is_a_stable_partition_that_drops_nothing(): void
    {
        $rows = [
            ['imdbID' => 'tt0000001', 'Title' => 'Alpha', 'Year' => '2014', 'Type' => 'movie'],
            ['imdbID' => 'tt0000002', 'Title' => 'Bravo', 'Year' => '2010', 'Type' => 'movie'],
            ['imdbID' => 'tt0000003', 'Title' => 'Charlie', 'Year' => '2010', 'Type' => 'movie'],
            ['imdbID' => 'tt0000004', 'Title' => 'Delta', 'Year' => 'N/A', 'Type' => 'movie'],
        ];
        $data = ['Response' => 'True', 'Search' => $rows];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $hits = $api->search('whatever', 2010);

        $this->assertSame(
            ['tt0000002', 'tt0000003', 'tt0000001', 'tt0000004'],
            array_column($hits, 'imdb_id'),
            'matches lead in their own order; non-matches follow in theirs'
        );
        $this->assertSame(
            ['tt0000001', 'tt0000002', 'tt0000003', 'tt0000004'],
            array_column($api->search('whatever'), 'imdb_id'),
            'without a hint the parsed order is returned untouched'
        );
    }

    /**
     * [S-omdb-023] A PREFIX match, not an equality match: OMDb ships a
     * series row's Year as a range ("2010–2015"), and that row is the
     * hinted-year row of a series search — equality would demote the one
     * candidate the hint actually names.
     */
    public function test_search_year_prefix_match_covers_a_series_range_year(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                ['imdbID' => 'tt1111111', 'Title' => 'The Office', 'Year' => '2009', 'Type' => 'movie'],
                ['imdbID' => 'tt2222222', 'Title' => 'The Office', 'Year' => '2010–2015', 'Type' => 'series'],
            ],
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $hits = $api->search('The Office', 2010);

        $this->assertSame('tt2222222', $hits[0]['imdb_id']);
    }

    /**
     * [S-omdb-023, omdb-050] Honesty tripwire on the row-shape contract:
     * the shared/dev-stub canonical search row documents {id, title, ...}
     * with NO extras allowance, so the docblock may not claim "the interface
     * shape allows the extra keys" — the extras are advisory and host
     * consumers are not required to read them. Re-wording back to the false
     * permission claim reddens this.
     */
    public function test_search_row_shape_docblock_states_the_extras_as_advisory_not_a_permission(): void
    {
        $doc = (new \ReflectionMethod(OmdbPlugin::class, 'search'))->getDocComment();
        $this->assertIsString($doc, 'OmdbPlugin::search must keep a docblock');
        $this->assertStringNotContainsString(
            'the interface shape allows',
            $doc,
            'the canonical contract carries no extras allowance — the old claim was false to it'
        );
        $this->assertStringContainsString('ADVISORY', $doc, 'the extras must be named advisory');
        $this->assertStringContainsString(
            'not required to read them',
            $doc,
            'the docblock must state that host consumers are not required to read the extras'
        );
    }

    public function test_get_by_imdb_id_returns_null_on_null_response(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): ?array => null);

        $result = $api->getByImdbId('tt1375666');

        $this->assertNull($result);
    }

    public function test_get_by_imdb_id_returns_null_on_false_response(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => ['Response' => 'False']);

        $result = $api->getByImdbId('tt1375666');

        $this->assertNull($result);
    }

    /**
     * Consequence [M-OMDB-07]: a body WITHOUT the Response member is not a
     * validated success envelope. The old gate only rejected the literal
     * 'False' string and returned everything else raw — proxy error JSON and
     * other shape-junk flowed to the host resolver as if it were a record.
     */
    public function test_get_by_imdb_id_returns_null_when_response_member_missing(): void
    {
        $body = ['Title' => 'Inception', 'Year' => '2010'];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $body);

        $this->assertNull($api->getByImdbId('tt1375666'));
    }

    public function test_get_by_imdb_id_returns_null_when_response_member_is_junk(): void
    {
        $body = ['Response' => 'OK', 'Title' => 'Inception'];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $body);

        $this->assertNull($api->getByImdbId('tt1375666'));
    }

    public function test_get_by_imdb_id_returns_null_when_title_missing(): void
    {
        $body = ['Response' => 'True', 'Year' => '2010'];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $body);

        $this->assertNull($api->getByImdbId('tt1375666'));
    }

    public function test_get_by_imdb_id_returns_null_when_title_is_empty(): void
    {
        $body = ['Response' => 'True', 'Title' => ''];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $body);

        $this->assertNull($api->getByImdbId('tt1375666'));
    }

    public function test_get_by_imdb_id_returns_null_when_title_is_not_a_string(): void
    {
        $body = ['Response' => 'True', 'Title' => ['Inception']];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $body);

        $this->assertNull($api->getByImdbId('tt1375666'));
    }

    public function test_get_by_imdb_id_returns_full_details(): void
    {
        $data = [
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
            'Poster' => 'https://example.com/poster.jpg',
            'Type' => 'movie',
            'imdbRating' => '8.8',
        ];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $result = $api->getByImdbId('tt1375666');

        $this->assertNotNull($result);
        $this->assertSame('Inception', $result['Title']);
        $this->assertSame('2010', $result['Year']);
        $this->assertSame('PG-13', $result['Rated']);
        $this->assertSame('148 min', $result['Runtime']);
        $this->assertSame('movie', $result['Type']);
    }

    public function test_clear_cache_clears_internal_cache(): void
    {
        $data = ['Response' => 'True', 'Title' => 'Inception', 'imdbRating' => '8.8'];
        $api = new OmdbApi('key', true, 3600, null, static fn(string $url): array => $data);

        // First call populates cache
        $api->getByImdbId('tt1375666');

        // Verify cache is populated by checking it returns cached data
        // We need to test clearCache works - use reflection to check cache state
        $reflection = new \ReflectionClass($api);
        $cacheProperty = $reflection->getProperty('cache');
        $cacheProperty->setAccessible(true);

        // Cache should have entries after getByImdbId
        $cacheBefore = $cacheProperty->getValue($api);
        $this->assertNotEmpty($cacheBefore);

        // Clear the cache
        $api->clearCache();

        // Cache should be empty after clear
        $cacheAfter = $cacheProperty->getValue($api);
        $this->assertSame([], $cacheAfter);
    }

    public function test_parse_percentage_handles_decimal_percentages(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => '92.5%'],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        // 92.5% / 10 = 9.25, which rounds to 9.3
        $this->assertEqualsWithDelta(9.3, $ratings['rotten_tomatoes'], 0.01);
    }

    public function test_parse_fraction_handles_decimal_fractions(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Metacritic', 'Value' => '85.5/100'],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        // 85.5 / 10 = 8.55, which rounds to 8.6
        $this->assertEqualsWithDelta(8.6, $ratings['metascore'], 0.01);
    }

    /**
     * Test parsePercentage returns null for invalid format (no percent sign).
     * This exercises the return null path in parsePercentage.
     */
    public function test_parse_percentage_returns_null_for_invalid_format(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => '95'], // Missing %
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['rotten_tomatoes']);
    }

    /**
     * Test parsePercentage returns null for malformed format.
     */
    public function test_parse_percentage_returns_null_for_malformed_value(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Rotten Tomatoes', 'Value' => '%95'], // Wrong order
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['rotten_tomatoes']);
    }

    /**
     * Test parseFraction returns null for invalid format (no /100).
     */
    public function test_parse_fraction_returns_null_for_invalid_format(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Metacritic', 'Value' => '72'], // Missing /100
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['metascore']);
    }

    /**
     * Test parseFraction returns null for malformed fraction.
     */
    public function test_parse_fraction_returns_null_for_malformed_value(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [
                ['Source' => 'Metacritic', 'Value' => '100/72'], // Reversed
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['metascore']);
    }

    /**
     * [PG-193] The default posture must hand the transport a COMPLETE,
     * verifying ssl context. Both http-client generations default https
     * conns to verify_peer=false, so asserting the constructed option
     * array — not merely that a Client builds — is what keeps TLS on.
     * Pinned with assertSame on the whole ssl block: any missing, extra,
     * or reordered key reddens this before it can silently opt out.
     *
     * [phlix-omdb-012] The same pin carries connect_timeout: the vendored
     * pool defaults it to 30s (ConnectionPool.php:47 at lock gen), so the
     * async arm must state 10 explicitly for parity with the cURL arm's
     * CURLOPT_CONNECTTIMEOUT — a stalled connect may not outlive the
     * advertised budget while holding a pool socket. [S-omdb-012] The
     * verify-on block also carries the TLS 1.2 protocol floor: a valid
     * chain must not buy a downgrade to a legacy protocol.
     */
    public function test_http_client_options_verify_tls_by_default(): void
    {
        $api = new OmdbApi('key');

        $method = new \ReflectionMethod(OmdbApi::class, 'httpClientOptions');
        $method->setAccessible(true);
        $options = $method->invoke($api);
        if (!is_array($options)) {
            $this->fail('httpClientOptions() seam must return an array');
        }

        $this->assertSame(
            ['timeout', 'connect_timeout', 'context'],
            array_keys($options),
            'only the generation-neutral keys may be sent, plus sanctioned connect_timeout',
        );
        $this->assertSame(
            10,
            $options['connect_timeout'],
            'the async arm must not ride the vendor 30s connect default',
        );
        $this->assertSame(
            ['ssl' => [
                'peer_name' => 'www.omdbapi.com',
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'min_proto_version' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            ]],
            $options['context'],
        );
    }

    /**
     * [PG-193] The opt-out arm must be explicit, not the library default:
     * a complete insecure ssl block (mirroring the host Hub client's
     * documented opt-out), with the dead `verify_ssl` key retired —
     * neither vendored (v1) nor host (v3) generation ever read it.
     */
    public function test_http_client_options_ssl_opt_out_is_explicit_insecure_block(): void
    {
        $api = new OmdbApi('key', false, 0); // useSslVerification = false

        $method = new \ReflectionMethod(OmdbApi::class, 'httpClientOptions');
        $method->setAccessible(true);
        $options = $method->invoke($api);
        if (!is_array($options)) {
            $this->fail('httpClientOptions() seam must return an array');
        }

        $this->assertArrayNotHasKey('verify_ssl', $options);
        $this->assertSame(
            ['ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true,
            ]],
            $options['context'],
        );
    }

    /**
     * OMB-1: a 302 to a plaintext http:// target must never reach the wire.
     * The request carries allow_redirects.max=0, so a cap-honoring
     * generation refuses the first hop (error arm, null result) and only
     * the original https URL was ever dialed.
     */
    public function test_async_redirect_to_http_never_goes_on_the_wire(): void
    {
        $api = new OmdbApi('key', true, 0);
        $fake = OmdbFakeHttpClient::redirectingTo('http://evil.example/steal');
        $this->injectClient($api, $fake);

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt0111161'));

        $this->assertNull($result);
        $this->assertSame(['max' => 0], $fake->lastOptions['allow_redirects']);
        $this->assertCount(1, $fake->wireUrls);
        $this->assertStringStartsWith('https://www.omdbapi.com/', $fake->wireUrls[0]);
    }

    /**
     * OMB-1 backstop: a generation that ignores allow_redirects and hands
     * back the 3xx must still resolve to null, not be decoded as an envelope.
     */
    public function test_async_3xx_response_is_refused_when_generation_ignores_cap(): void
    {
        $api = new OmdbApi('key', true, 0);
        $this->injectClient($api, OmdbFakeHttpClient::redirectingTo('http://evil.example/', 302, false));

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt0111161'));

        $this->assertNull($result);
    }

    /**
     * Both arms must still hand a live Client to the caller — the options
     * above are consumed at construction, so this keeps the wiring honest
     * end-to-end for each verification posture.
     */
    public function test_get_http_client_constructs_under_both_ssl_postures(): void
    {
        foreach ([true, false] as $verify) {
            $api = new OmdbApi('key', $verify, 0);

            $method = new \ReflectionMethod(OmdbApi::class, 'getHttpClient');
            $method->setAccessible(true);
            $client = $method->invoke($api);

            $this->assertInstanceOf(\Workerman\Http\Client::class, $client);
            $this->assertNotSame($api, $client);
        }
    }

    /**
     * Test getHttpClient returns cached client on subsequent calls.
     */
    public function test_get_http_client_returns_same_instance(): void
    {
        $api = new OmdbApi('key');

        $method = new \ReflectionMethod(OmdbApi::class, 'getHttpClient');
        $method->setAccessible(true);
        $client1 = $method->invoke($api);
        $client2 = $method->invoke($api);

        $this->assertSame($client1, $client2);
    }

    /**
     * Test that extractRatings handles Ratings with non-array elements.
     * This exercises the !is_array($rating) continue path.
     */
    public function test_extract_ratings_skips_non_array_rating_entries(): void
    {
        $details = [
            'imdbRating' => '8.5',
            'Ratings' => [
                'not an array',
                ['Source' => 'Rotten Tomatoes', 'Value' => '91%'],
                123,
                null,
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertSame(8.5, $ratings['imdb']);
        $this->assertSame(9.1, $ratings['rotten_tomatoes']);
    }

    /**
     * Test extractRatings handles non-string source/value in ratings.
     */
    public function test_extract_ratings_handles_non_string_rating_values(): void
    {
        $details = [
            'imdbRating' => '8.5',
            'Ratings' => [
                ['Source' => 123, 'Value' => 456],
                ['Source' => null, 'Value' => null],
            ],
        ];

        $ratings = OmdbApi::extractRatings($details);

        // Should not crash and should return nulls for missing valid ratings
        $this->assertSame(8.5, $ratings['imdb']);
        $this->assertNull($ratings['rotten_tomatoes']);
        $this->assertNull($ratings['metascore']);
    }

    /**
     * Test extractRatings handles imdbRating that is non-numeric string.
     */
    public function test_extract_ratings_handles_non_numeric_imdb_rating(): void
    {
        $details = [
            'imdbRating' => 'N/A',
            'Ratings' => [],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['imdb']);
    }

    /**
     * Test extractRatings handles numeric but non-string imdbRating.
     */
    public function test_extract_ratings_handles_numeric_imdb_rating(): void
    {
        $details = [
            'imdbRating' => 8.8, // Numeric instead of string
            'Ratings' => [],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['imdb']); // Should be null because it's not a string
    }

    /**
     * Test that clock() returns a float value representing time in seconds.
     */
    public function test_clock_returns_float_seconds(): void
    {
        $api = new OmdbApi('key', true, 0);

        $method = new \ReflectionMethod(OmdbApi::class, 'clock');
        $method->setAccessible(true);
        $time = $method->invoke($api);

        $this->assertIsFloat($time);
        $this->assertGreaterThan(0, $time);
    }

    /**
     * The client layer does not gate an empty API key: OmdbApi dispatches
     * with whatever key it was constructed with, so a search built on ''
     * still returns the fetched rows. The empty-key guard is the plugin's
     * contract — OmdbPlugin::ensureApi() returns null for both null and ''
     * — and it is pinned as a negative by
     * OmdbPluginTest::test_ensure_api_returns_null_when_api_key_is_empty_string.
     */
    public function test_client_layer_does_not_gate_empty_key_its_the_plugin_contract(): void
    {
        $data = [
            'Response' => 'True',
            'Search' => [
                ['imdbID' => 'tt1375666', 'Title' => 'Inception', 'Year' => '2010', 'Type' => 'movie'],
            ],
        ];
        $api = new OmdbApi('', true, 0, null, static fn(string $url): array => $data);

        $result = $api->search('Inception');
        $this->assertCount(1, $result);
    }

    /**
     * Test that getHttpClient reuses the same client instance.
     */
    public function test_http_client_is_reused(): void
    {
        $api = new OmdbApi('key');

        $method = new \ReflectionMethod(OmdbApi::class, 'getHttpClient');
        $method->setAccessible(true);

        $client1 = $method->invoke($api);
        $client2 = $method->invoke($api);

        $this->assertSame($client1, $client2);
    }

    /**
     * Test httpGetJson handles error response from jsonFetcher.
     * The error path sets $state['error'] and returns null.
     */
    public function test_http_get_json_returns_null_on_json_fetcher_error(): void
    {
        $api = new OmdbApi('key', true, 0, null, static function (string $url): ?array {
            // Return null to simulate an error
            return null;
        });

        $method = new \ReflectionMethod(OmdbApi::class, 'httpGetJson');
        $method->setAccessible(true);
        $result = $method->invoke($api, 'https://example.com/test');

        $this->assertNull($result);
    }

    /**
     * Test that getHttpClient returns different clients for different API instances.
     */
    public function test_different_api_instances_have_different_http_clients(): void
    {
        $api1 = new OmdbApi('key1');
        $api2 = new OmdbApi('key2');

        $method = new \ReflectionMethod(OmdbApi::class, 'getHttpClient');
        $method->setAccessible(true);

        $client1 = $method->invoke($api1);
        $client2 = $method->invoke($api2);

        $this->assertNotSame($client1, $client2);
    }

    /**
     * Test that httpGetJson caches responses when cacheTtlSeconds > 0.
     * We verify this by checking the cache property after a call.
     */
    public function test_http_get_json_caches_responses(): void
    {
        $data = ['Response' => 'True', 'Title' => 'Inception', 'imdbRating' => '8.8'];
        $api = new OmdbApi('key', true, 3600, null, static fn(string $url): array => $data);

        // Make two calls to the same URL
        $api->getByImdbId('tt1375666');
        $api->getByImdbId('tt1375666');

        // Check cache via reflection
        $reflection = new \ReflectionClass($api);
        $cacheProperty = $reflection->getProperty('cache');
        $cacheProperty->setAccessible(true);
        $cache = $cacheProperty->getValue($api);

        // Should have cached the response (2 entries for search and getByImdbId, or 1 entry with same key)
        $this->assertNotEmpty($cache);
    }

    /**
     * Test that httpGetJson does NOT cache when cacheTtlSeconds is 0.
     */
    public function test_http_get_json_does_not_cache_when_ttl_zero(): void
    {
        $data = ['Response' => 'True', 'Title' => 'Inception', 'imdbRating' => '8.8'];
        $api = new OmdbApi('key', true, 0, null, static fn(string $url): array => $data);

        $api->getByImdbId('tt1375666');

        $reflection = new \ReflectionClass($api);
        $cacheProperty = $reflection->getProperty('cache');
        $cacheProperty->setAccessible(true);
        $cache = $cacheProperty->getValue($api);

        // With cacheTtlSeconds=0, nothing should be cached
        $this->assertEmpty($cache);
    }

    /**
     * [phlix-omdb-005] Default-deny law: a body that never states what it
     * is (no Response member) proves nothing and must not enter the replay
     * cache — the old law defaulted every non-'False' shape to cacheable,
     * storing unprovable bodies as if they were URL-stable truth.
     * [S-omdb-007] The strict-success gate now refuses this shape at the
     * search() boundary too (omdb-030: the old asymmetry let a Response-less
     * body carrying a Search list answer with rows), so the caller-visible
     * shape moved with the admission law: empty shortlist, loud warning.
     */
    public function test_body_without_response_key_is_never_cached(): void
    {
        $searchBody = ['Search' => [['imdbID' => 'tt1375666', 'Title' => 'Inception']]];
        $api = new OmdbApi('key', true, 3600, null, static fn (string $url): array => $searchBody);

        $items = $api->search('Inception');

        $this->assertSame([], $items, 'a Response-less body never yields search rows');

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $this->assertSame([], $cache->getValue($api), 'a Response-less search body must not be cached');

        $details = new OmdbApi(
            'key',
            true,
            3600,
            null,
            static fn (string $url): array => ['Title' => 'Inception']
        );
        $this->assertNull($details->getByImdbId('tt1375666'));
        $this->assertSame([], $cache->getValue($details), 'a Response-less details body must not be cached');
    }

    /**
     * [phlix-omdb-006] Sweep-at-sight: an expired entry used to be merely
     * bypassed — when the refetch then produced nothing the admission law
     * stores (here a transport null), the dead body stayed resident for the
     * life of the process. The read path now unsets it where it is consulted.
     */
    public function test_expired_cache_entry_is_unset_on_the_read_path(): void
    {
        $calls = 0;
        $api = new OmdbApi('key', true, 3600, null, static function (string $url) use (&$calls): ?array {
            $calls++;

            return $calls === 1 ? ['Response' => 'True', 'Title' => 'Inception'] : null;
        });
        $this->neutralizeRateLimitSleep($api);

        $this->assertNotNull($api->getByImdbId('tt1375666'));

        $clock = new \ReflectionMethod(OmdbApi::class, 'clock');
        $clock->setAccessible(true);
        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);

        $entries = $cache->getValue($api);
        if (!is_array($entries)) {
            $this->fail('the cache seam must hold an array of entries');
        }
        $key = array_key_first($entries);
        $this->assertIsString($key, 'the first call must have populated the cache');
        $entry = $entries[$key];
        if (!is_array($entry)) {
            $this->fail('each cached entry must be an array');
        }
        $now = $clock->invoke($api);
        if (!is_float($now)) {
            $this->fail('clock() seam must return a float');
        }
        $entry['_cached_at'] = $now - 3610.0;
        $entries[$key] = $entry;
        $cache->setValue($api, $entries);

        $this->assertNull($api->getByImdbId('tt1375666'), 'the failed refetch must present as null');
        $this->assertSame(2, $calls);
        $this->assertSame([], $cache->getValue($api), 'the expired slot must be swept at the read, not bypassed');
    }

    /**
     * [phlix-omdb-016] The apikey rode the cache-key hash, so every key
     * rotation re-keyed (and cold-started) the whole cache even though OMDb
     * answers the same body for the same request under any valid key. Slot
     * identity is now the stable half of the request: path + params minus
     * apikey, order-normalized.
     */
    public function test_rotated_apikey_resolves_to_the_same_cache_slot(): void
    {
        $base = (new \ReflectionClass(OmdbApi::class))->getConstant('API_BASE');
        if (!is_string($base)) {
            $this->fail('API_BASE seam must be a string');
        }

        $calls = 0;
        $api = new OmdbApi('brand-new-key', true, 3600, null, static function (string $url) use (&$calls): array {
            $calls++;

            return ['Response' => 'True', 'Title' => 'Fresh'];
        });

        $keyFor = new \ReflectionMethod(OmdbApi::class, 'cacheKeyFor');
        $keyFor->setAccessible(true);

        $urlFor = static fn (string $key): string => $base . '/?'
            . http_build_query(['i' => 'tt1375666', 'apikey' => $key, 'plot' => 'full']);

        $oldSlot = $keyFor->invoke($api, $urlFor('rotated-out-key'));
        $newSlot = $keyFor->invoke($api, $urlFor('brand-new-key'));
        if (!is_string($oldSlot) || !is_string($newSlot)) {
            $this->fail('cacheKeyFor() seam must return a string slot');
        }
        $this->assertSame($oldSlot, $newSlot, 'the apikey value must not steer slot identity');

        $shuffled = $keyFor->invoke(
            $api,
            $base . '/?' . http_build_query(['plot' => 'full', 'apikey' => 'x', 'i' => 'tt1375666'])
        );
        if (!is_string($shuffled)) {
            $this->fail('cacheKeyFor() seam must return a string slot');
        }
        $this->assertSame($newSlot, $shuffled, 'parameter order must not steer slot identity');

        $otherId = $keyFor->invoke(
            $api,
            $base . '/?' . http_build_query(['i' => 'tt0816692', 'apikey' => 'brand-new-key', 'plot' => 'full'])
        );
        if (!is_string($otherId)) {
            $this->fail('cacheKeyFor() seam must return a string slot');
        }
        $this->assertNotSame($newSlot, $otherId, 'a different title must keep its own slot');

        $otherPlot = $keyFor->invoke(
            $api,
            $base . '/?' . http_build_query(['i' => 'tt1375666', 'apikey' => 'brand-new-key'])
        );
        if (!is_string($otherPlot)) {
            $this->fail('cacheKeyFor() seam must return a string slot');
        }
        $this->assertNotSame($newSlot, $otherPlot, 'plot must still differentiate slots');

        // Behavior end: the entry stored under the retired key replays for
        // the instance holding the new key (one process after a rotation).
        $clock = new \ReflectionMethod(OmdbApi::class, 'clock');
        $clock->setAccessible(true);
        $now = $clock->invoke($api);
        if (!is_float($now)) {
            $this->fail('clock() seam must return a float');
        }
        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $cache->setValue($api, [$oldSlot => ['Response' => 'True', 'Title' => 'Inception', '_cached_at' => $now]]);

        $record = $api->getByImdbId('tt1375666');

        $this->assertIsArray($record);
        $this->assertSame('Inception', $record['Title']);
        $this->assertSame(0, $calls, 'a rotated key must replay the entry the previous key stored');
    }

    /**
     * [phlix-omdb-021] '_cached_at' is private storage bookkeeping. A hostile
     * (or transparent-proxy-mutated) body carrying the key used to travel
     * outward to the caller on the miss path, and a far-future injected stamp
     * pinned the replay entry as forever fresh. The strip runs before any
     * admission decision; the stamp on the stored copy is always this
     * client's own clock.
     */
    public function test_injected_cached_at_stamp_is_stripped_on_admission(): void
    {
        $hostile = ['Response' => 'True', 'Title' => 'Inception', '_cached_at' => 9999999999.0];
        $api = new OmdbApi('key', true, 3600, null, static fn (string $url): array => $hostile);

        $fresh = $api->getByImdbId('tt1375666');

        $this->assertIsArray($fresh);
        $this->assertArrayNotHasKey('_cached_at', $fresh, 'the miss path must never carry an upstream stamp outward');
        $this->assertSame(['Response' => 'True', 'Title' => 'Inception'], $fresh);

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $entries = $cache->getValue($api);
        if (!is_array($entries)) {
            $this->fail('the cache seam must hold an array of entries');
        }
        $entry = $entries[array_key_first($entries)] ?? null;
        if (!is_array($entry)) {
            $this->fail('the first call must have populated a single entry');
        }
        $stamp = $entry['_cached_at'] ?? null;
        if (!is_float($stamp)) {
            $this->fail('the stored copy must carry the client-owned float stamp');
        }
        $this->assertLessThan(9999999999.0, $stamp, 'an injected stamp must not survive into storage');

        $replay = $api->getByImdbId('tt1375666');
        $this->assertSame($fresh, $replay, 'miss-path and hit-path returns must have identical shape');

        $bare = new OmdbApi('key', true, 0, null, static fn (string $url): array => $hostile);
        $direct = $bare->getByImdbId('tt1375666');
        $this->assertIsArray($direct);
        $this->assertArrayNotHasKey('_cached_at', $direct, 'the ttl-zero path is stripped too');
    }

    /**
     * [phlix-omdb-006] Entry-count ceiling: the replay cache used to grow
     * one slot per distinct URL for the life of the resident worker — an
     * unbounded memory claim on a plugin that answers arbitrary queries.
     * Insertion order is recency (hits touch), and the ceiling evicts from
     * the least-recently-used end.
     */
    public function test_count_ceiling_evicts_least_recently_used_cache_entry(): void
    {
        $max = (new \ReflectionClass(OmdbApi::class))->getConstant('MAX_CACHE_ENTRIES');
        if (!is_int($max) || $max < 2) {
            $this->fail('MAX_CACHE_ENTRIES seam must be an int >= 2');
        }

        $calls = 0;
        $api = new OmdbApi('key', true, 3600, null, static function (string $url) use (&$calls): array {
            $calls++;

            return ['Response' => 'True', 'Title' => 'Film'];
        });
        $this->neutralizeRateLimitSleep($api);

        $ids = [];
        for ($n = 0; $n < $max; $n++) {
            $ids[] = 'tt' . str_pad((string) (1000000 + $n), 7, '0', STR_PAD_LEFT);
            $this->assertIsArray($api->getByImdbId($ids[$n]));
        }

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $entries = $cache->getValue($api);
        if (!is_array($entries)) {
            $this->fail('the cache seam must hold an array of entries');
        }
        $this->assertCount($max, $entries, 'filling exactly to the ceiling must evict nothing');

        // Touch the oldest slot (a hit is a use: it moves to the recency
        // end), then push one entry past the ceiling.
        $this->assertIsArray($api->getByImdbId($ids[0]));
        $overflow = 'tt' . str_pad((string) (1000000 + $max), 7, '0', STR_PAD_LEFT);
        $this->assertIsArray($api->getByImdbId($overflow));
        $this->assertSame($max + 1, $calls);

        $entries = $cache->getValue($api);
        if (!is_array($entries)) {
            $this->fail('the cache seam must hold an array of entries');
        }
        $this->assertCount($max, $entries, 'the count ceiling must hold after the overflow insert');

        // Behaviorally: the touched entry, the last insert, and the overflow
        // replay; only the true least-recently-used entry was evicted.
        $before = $calls;
        $this->assertIsArray($api->getByImdbId($ids[0]));
        $this->assertIsArray($api->getByImdbId($ids[$max - 1]));
        $this->assertIsArray($api->getByImdbId($overflow));
        $this->assertSame($before, $calls, 'surviving slots must replay without dispatch');

        $this->assertIsArray($api->getByImdbId($ids[1]));
        $this->assertSame($before + 1, $calls, 'the least-recently-used slot must have been evicted');
    }

    /**
     * [phlix-omdb-006] Byte-size ceiling: admission refusal, never response
     * refusal — an oversized envelope flows to the caller untouched and
     * simply does not occupy the replay cache.
     */
    public function test_oversized_envelope_is_refused_admission_but_still_returned(): void
    {
        $cap = (new \ReflectionClass(OmdbApi::class))->getConstant('MAX_CACHE_ENTRY_BYTES');
        if (!is_int($cap) || $cap < 1024) {
            $this->fail('MAX_CACHE_ENTRY_BYTES seam must be an int >= 1024');
        }

        $big = str_repeat('x', $cap + 1024);
        $api = new OmdbApi('key', true, 3600, null, static fn (string $url): array => [
            'Response' => 'True',
            'Title' => 'Inception',
            'Plot' => $big,
        ]);

        $result = $api->getByImdbId('tt1375666');

        $this->assertIsArray($result);
        $this->assertSame($big, $result['Plot'], 'oversized bodies must still reach the caller');

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $this->assertSame([], $cache->getValue($api), 'the oversized entry must be refused admission');
    }

    /**
     * [phlix-omdb-025] Live-wins collision law, pinned: the docblock says
     * "Live entries win slot collisions" and the merge must match it. A
     * same-key, different-body collision between the carried map and the
     * fresh client's own cache keeps the LIVE body. (Today the one call
     * site primes an empty client, so no collision exists — this pins the
     * direction the documented law states, so a future warm-prime cannot
     * silently resurrect the old carry-wins inversion.)
     */
    public function test_primeCarriedState_collision_keeps_the_live_entry(): void
    {
        $inert = static fn (string $url): array => ['Response' => 'True', 'Title' => 'Unused'];

        // The discarded generation: one slot that collides (different body)
        // and one the fresh client has never seen.
        $old = new OmdbApi('key', true, 3600, null, $inert);
        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $cache->setValue($old, [
            'shared-key' => ['Response' => 'True', 'Title' => 'Carried body', '_cached_at' => 1.0],
            'carried-only-key' => ['Response' => 'True', 'Title' => 'Carried only', '_cached_at' => 1.0],
        ]);
        $carry = $old->carryState();

        // The fresh generation, primed with its own entry at the same key.
        $live = new OmdbApi('key', true, 3600, null, $inert);
        $cache->setValue($live, [
            'shared-key' => ['Response' => 'True', 'Title' => 'Live body', '_cached_at' => 2.0],
        ]);

        $live->primeCarriedState($carry);

        $entries = $cache->getValue($live);
        if (!is_array($entries)) {
            $this->fail('the cache seam must hold an array of entries');
        }

        $shared = $entries['shared-key'] ?? null;
        $this->assertIsArray($shared);
        $this->assertSame(
            'Live body',
            $shared['Title'] ?? null,
            'live entries must win a same-key collision with the carried map'
        );
        $this->assertArrayHasKey('carried-only-key', $entries, 'non-colliding carried slots must still merge in');
    }

    /**
     * [phlix-omdb-026] + [phlix-omdb-038] Seam-discipline tripwire: the
     * carry pair is the rebuild hand-off's private contract — @internal
     * with a provenance note naming its only caller — and primeCarriedState
     * documents the point-in-time snapshot window (a late arm/admit on the
     * orphaned old generation does not carry). Re-widening either docblock
     * into unmarked public API reddens this.
     */
    public function test_carry_seam_is_internal_with_provenance_and_window_docs(): void
    {
        foreach (['carryState', 'primeCarriedState'] as $method) {
            $doc = (new \ReflectionMethod(OmdbApi::class, $method))->getDocComment();
            $this->assertIsString($doc, $method . ' must keep a docblock');
            $this->assertStringContainsString('@internal', $doc, $method . ' is an internal seam, not public API');
            $this->assertStringContainsString('OmdbPlugin::', $doc, $method . ' provenance must name its caller');
        }

        $doc = (new \ReflectionMethod(OmdbApi::class, 'primeCarriedState'))->getDocComment();
        $this->assertIsString($doc);
        $this->assertStringContainsString('point-in-time snapshot', $doc, 'the snapshot window must stay documented');
    }

    /**
     * Test that getByImdbId passes 'plot' => 'full' parameter.
     */
    public function test_get_by_imdb_id_requests_full_plot(): void
    {
        $capturedUrl = null;
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$capturedUrl): array {
            $capturedUrl = $url;
            return ['Response' => 'True', 'Title' => 'Inception'];
        });

        $api->getByImdbId('tt1375666');

        $this->assertNotNull($capturedUrl);
        $this->assertStringContainsString('plot=full', $capturedUrl);
    }

    /**
     * Test that search constructs correct URL with api key.
     */
    public function test_search_includes_api_key_in_url(): void
    {
        $capturedUrl = null;
        $api = new OmdbApi('my_test_key', true, 0, null, static function (string $url) use (&$capturedUrl): array {
            $capturedUrl = $url;
            return ['Response' => 'True', 'Search' => []];
        });

        $api->search('Inception');

        $this->assertNotNull($capturedUrl);
        $this->assertStringContainsString('apikey=my_test_key', $capturedUrl);
    }

    /**
     * Test that search uses correct endpoint.
     */
    public function test_search_uses_correct_endpoint(): void
    {
        $capturedUrl = null;
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$capturedUrl): array {
            $capturedUrl = $url;
            return ['Response' => 'True', 'Search' => []];
        });

        $api->search('Inception');

        $this->assertNotNull($capturedUrl);
        $this->assertStringStartsWith('https://www.omdbapi.com/?', $capturedUrl);
    }

    /**
     * Test that getByImdbId uses correct endpoint.
     */
    public function test_get_by_imdb_id_uses_correct_endpoint(): void
    {
        $capturedUrl = null;
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$capturedUrl): array {
            $capturedUrl = $url;
            return ['Response' => 'True', 'Title' => 'Inception'];
        });

        $api->getByImdbId('tt1375666');

        $this->assertNotNull($capturedUrl);
        $this->assertStringStartsWith('https://www.omdbapi.com/?', $capturedUrl);
        $this->assertStringContainsString('i=tt1375666', $capturedUrl);
    }

    /**
     * Test that HTTP_TIMEOUT_SEC constant is set correctly.
     */
    public function test_http_timeout_is_10_seconds(): void
    {
        $reflection = new \ReflectionClass(OmdbApi::class);
        $constant = $reflection->getConstant('HTTP_TIMEOUT_SEC');

        $this->assertSame(10, $constant);
    }

    /**
     * Test that RATE_LIMIT_INTERVAL_SEC constant is set correctly.
     */
    public function test_rate_limit_interval_is_025_seconds(): void
    {
        $reflection = new \ReflectionClass(OmdbApi::class);
        $constant = $reflection->getConstant('RATE_LIMIT_INTERVAL_SEC');

        $this->assertSame(0.25, $constant);
    }

    /**
     * Test extractRatings handles empty Ratings array.
     */
    public function test_extract_ratings_with_empty_ratings_array(): void
    {
        $details = [
            'imdbRating' => '7.5',
            'Ratings' => [],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertSame(7.5, $ratings['imdb']);
        $this->assertNull($ratings['rotten_tomatoes']);
        $this->assertNull($ratings['metascore']);
    }

    /**
     * Test extractRatings handles null imdbRating.
     */
    public function test_extract_ratings_handles_null_imdb_rating(): void
    {
        $details = [
            'imdbRating' => null,
            'Ratings' => [],
        ];

        $ratings = OmdbApi::extractRatings($details);

        $this->assertNull($ratings['imdb']);
    }

    /**
     * Test that clock() returns increasing values on subsequent calls.
     */
    public function test_clock_returns_increasing_values(): void
    {
        $api = new OmdbApi('key', true, 0);

        $method = new \ReflectionMethod(OmdbApi::class, 'clock');
        $method->setAccessible(true);

        $time1 = $method->invoke($api);
        usleep(1000); // 1ms
        $time2 = $method->invoke($api);

        $this->assertGreaterThan($time1, $time2);
    }

    /**
     * Test that rate limiting is enforced by verifying lastRequestTimestamp updates.
     * We can't easily test the sleep path without actual timing, but we can verify
     * the rate limiting logic is in place by checking the property changes.
     */
    public function test_enforce_rate_limit_updates_timestamp(): void
    {
        $api = new OmdbApi('key', true, 0);

        $reflection = new \ReflectionClass($api);
        $timestampProperty = $reflection->getProperty('lastRequestTimestamp');
        $timestampProperty->setAccessible(true);

        $initialTimestamp = $timestampProperty->getValue($api);

        $method = new \ReflectionMethod(OmdbApi::class, 'enforceRateLimit');
        $method->setAccessible(true);
        $method->invoke($api);

        $newTimestamp = $timestampProperty->getValue($api);

        $this->assertGreaterThanOrEqual($initialTimestamp, $newTimestamp);
    }

    /**
     * Test that httpGetJson returns cached response on cache hit.
     * This exercises the cache retrieval path when cache is warm.
     */
    public function test_http_get_json_returns_cached_response_on_cache_hit(): void
    {
        $callCount = 0;
        $data = ['Response' => 'True', 'Title' => 'Inception', 'imdbRating' => '8.8'];

        $api = new OmdbApi('key', true, 3600, null, static function (string $url) use (&$callCount, $data): array {
            $callCount++;
            return $data;
        });

        // First call - populates cache
        $api->getByImdbId('tt1375666');
        $this->assertSame(1, $callCount);

        // Second call - should hit cache and not call jsonFetcher again
        $api->getByImdbId('tt1375666');
        $this->assertSame(1, $callCount, 'Second call should use cached response');
    }

    /**
     * Test that cache is NOT used when cache entry is expired.
     * This exercises the cache TTL expiration path.
     *
     * [phlix-omdb-034] The expiry is reached through the stale-`_cached_at`
     * injection idiom already used by the eviction test — rewriting the
     * stored stamp beyond the TTL window on the same monotonic clock the
     * class itself reads — instead of a 1.2 s wall-clock usleep. Same law
     * pinned, deterministically, without burning suite time.
     */
    public function test_http_get_json_does_not_use_expired_cache(): void
    {
        $callCount = 0;
        $data = ['Response' => 'True', 'Title' => 'Inception', 'imdbRating' => '8.8'];

        // Production-shaped TTL; staleness is injected, not waited out.
        $api = new OmdbApi('key', true, 3600, null, static function (string $url) use (&$callCount, $data): array {
            $callCount++;
            return $data;
        });
        // Both dispatches land in one tick now, so the rate-limit seam must
        // be the no-op the double-dispatch tests already use.
        $this->neutralizeRateLimitSleep($api);

        // First call - populates cache
        $api->getByImdbId('tt1375666');
        $this->assertSame(1, $callCount);

        // Retire the entry by stamp: older than the TTL window on the
        // class's own clock (idiom from
        // test_expired_entries_are_pruned_when_a_new_response_is_cached).
        $clock = new \ReflectionMethod(OmdbApi::class, 'clock');
        $clock->setAccessible(true);
        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $entries = $cache->getValue($api);
        if (!is_array($entries)) {
            $this->fail('the cache seam must hold an array of entries');
        }
        $key = array_key_first($entries);
        $this->assertIsString($key, 'the first call must have populated the cache');
        $entry = $entries[$key];
        if (!is_array($entry)) {
            $this->fail('each cached entry must be an array');
        }
        $now = $clock->invoke($api);
        if (!is_float($now)) {
            $this->fail('clock() seam must return a float');
        }
        $entry['_cached_at'] = $now - 3610.0;
        $entries[$key] = $entry;
        $cache->setValue($api, $entries);

        // Second call - cache should be expired, jsonFetcher called again
        $api->getByImdbId('tt1375666');
        $this->assertSame(2, $callCount, 'Expired cache should trigger new request');
    }

    /**
     * [M-OMDB-12] A 200 whose body is not JSON (Cloudflare challenge HTML on
     * a transparent proxy) must route to the redacted error sink — the
     * JSON_THROW_ON_ERROR decode previously let JsonException escape into
     * whatever client internals invoked the plugin.
     */
    public function test_non_json_success_body_routes_to_error_sink_instead_of_throwing(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $challenge = '<html><head>Attention Required! | Cloudflare</head></html>';
        $this->injectClient($api, OmdbFakeHttpClient::withBody($challenge));

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertNull($result);
        $this->assertCount(1, $logger->records);
        [, $message, $context] = $logger->records[0];
        $this->assertSame('OMDb HTTP error', $message);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));
    }

    /**
     * [M-OMDB-12] Well-formed JSON that is not an object (scalar document)
     * must also route to the error sink instead of TypeError-ing through
     * the admitResponse ?array parameter.
     */
    public function test_scalar_json_success_body_routes_to_error_sink(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->injectClient($api, OmdbFakeHttpClient::withBody('42'));

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertNull($result);
        $this->assertSame('OMDb HTTP error', $logger->records[0][1]);
    }

    /**
     * [phlix-omdb-035] Depth-guard pin, async transport: a plausible success
     * envelope whose document nests 17 levels must be refused by the
     * json_decode depth cap (16) — measured: 15 total levels decode, 16 and
     * deeper throw — and routed through the redacted 'OMDb HTTP error' sink,
     * never admitted, key never leaked into the log context. The 15-level
     * control of the identical envelope shape proves the refusal is the
     * depth guard and not the body's shape.
     */
    public function test_depth_guard_refuses_17_level_json_on_the_async_arm(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->injectClient($api, OmdbFakeHttpClient::withBody($this->nestedJsonBody(17)));

        $refused = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));
        $this->assertNull($refused, 'the 17-level vector must not be admitted');
        $this->assertCount(1, $logger->records);
        [, $message, $context] = $logger->records[0];
        $this->assertSame('OMDb HTTP error', $message);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));

        $calmLogger = new OmdbCapturingLogger();
        $calm = new OmdbApi(self::CANARY_KEY, true, 0, $calmLogger);
        $this->injectClient($calm, OmdbFakeHttpClient::withBody($this->nestedJsonBody(15)));

        $result = $this->dispatchOnFiberLoop($calm, fn(): ?array => $calm->getByImdbId('tt1375666'));
        $this->assertIsArray($result, 'the 15-level control must decode and admit');
        $this->assertSame('Inception', $result['Title']);
        $this->assertCount(0, $calmLogger->records, 'a legal-depth document must not reach the sink');
    }

    /**
     * [phlix-omdb-035] Depth-guard pin, blocking cURL transport (the
     * PG-194 Swoole reroute): the same 17-level vector must be refused by
     * the identical cap on this arm — the two decodes are separate sites,
     * so each needs its own conviction — reaching the same redacted sink.
     */
    public function test_depth_guard_refuses_17_level_json_on_the_curl_arm(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);

        $body = $this->nestedJsonBody(17);
        $curlUrl = null;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$curlUrl, $body): array {
            $curlUrl = $url;

            return ['body' => $body, 'error' => ''];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'), 'the 17-level vector must not be admitted');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertNotNull($curlUrl, 'the cURL arm must have been the transport that ran');
        $this->assertCount(1, $logger->records);
        [, $message, $context] = $logger->records[0];
        $this->assertSame('OMDb HTTP error', $message);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));

        $calmBody = $this->nestedJsonBody(15);
        $calmLogger = new OmdbCapturingLogger();
        $calm = new OmdbApi(self::CANARY_KEY, true, 0, $calmLogger);
        $seam->setValue($calm, static fn(string $url): array => ['body' => $calmBody, 'error' => '']);

        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $result = $calm->getByImdbId('tt1375666');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertIsArray($result, 'the 15-level control must decode and admit');
        $this->assertSame('Inception', $result['Title']);
        $this->assertCount(0, $calmLogger->records, 'a legal-depth document must not reach the sink');
    }

    /**
     * Coverage gap (review omdb__srphp): the SUCCESS arm of the real-HTTP
     * transport had never been exercised — a valid JSON envelope must decode,
     * admit, and reach the caller. (Green before and after the cure; it pins
     * the arm the M-12 tests contrast against.)
     */
    public function test_valid_json_success_body_admits_the_record(): void
    {
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception', 'Year' => '2010']);
        $this->assertIsString($body);
        $api = new OmdbApi('key', true, 0);
        $this->injectClient($api, OmdbFakeHttpClient::withBody($body));

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertIsArray($result);
        $this->assertSame('Inception', $result['Title']);
    }

    /**
     * [OMB-12] An oversize async body is refused through the error sink and
     * never decoded or admitted.
     */
    public function test_oversize_async_body_is_refused(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi('key', true, 0, $logger);
        $big = '{"Response":"True","Title":"' . str_repeat('A', 4 * 1024 * 1024 + 1) . '"}';
        $this->injectClient($api, OmdbFakeHttpClient::withBody($big));

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertNull($result);
        $this->assertSame('OMDb HTTP error', $logger->records[0][1]);
    }

    /**
     * [OMB-12] A realistic multi-KB envelope is far below the cap.
     */
    public function test_realistic_large_async_body_still_admitted(): void
    {
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception', 'Plot' => str_repeat('p', 200000)]);
        $this->assertIsString($body);
        $api = new OmdbApi('key', true, 0);
        $this->injectClient($api, OmdbFakeHttpClient::withBody($body));

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertIsArray($result);
    }

    /**
     * [OMB-12] The cURL arm applies the same cap to the transport result.
     */
    public function test_oversize_curl_body_is_refused(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi('key', true, 0, $logger);
        $this->injectClient($api, new OmdbFakeHttpClient());
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setValue($api, static fn(string $url): array => [
            'body' => '{"Response":"True","Title":"' . str_repeat('A', 4 * 1024 * 1024 + 1) . '"}',
            'error' => '',
        ]);

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $result = $api->getByImdbId('tt1375666');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertNull($result);
        $this->assertSame('OMDb HTTP error', $logger->records[0][1]);
    }

    /**
     * Drive the real-HTTP transport with a preconfigured fake client.
     */
    /**
     * Parse a log-context value destined for a string assertion: a shape
     * change must fail the test loudly, not ride a silent (string) cast.
     *
     * @param array<array-key, mixed> $context
     */
    private static function contextString(array $context, string $key): string
    {
        $value = $context[$key] ?? null;
        if (!is_string($value)) {
            self::fail(sprintf('log context key "%s" must be a string, got %s', $key, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * Read a source file for the tripwire tests: an unreadable file must
     * fail loudly here, not degrade into an empty string that later
     * substr_count assertions would misattribute to the tripwire itself.
     */
    private static function readSource(string $path): string
    {
        $src = file_get_contents($path);
        if (!is_string($src)) {
            self::fail('tripwire source file must be readable: ' . $path);
        }

        return $src;
    }

    private function injectClient(OmdbApi $api, OmdbFakeHttpClient $client): void
    {
        $property = new \ReflectionProperty(OmdbApi::class, 'httpClient');
        $property->setAccessible(true);
        $property->setValue($api, $client);
    }

    /**
     * [phlix-omdb-001] Fiber-only async law: a dispatch made under an empty
     * or plain-Select loop is rerouted to the bounded cURL transport, so the
     * async-arm tests must run under the one loop the transport law admits.
     * The loop is named by class string and never loaded, per [M-OMDB-13].
     *
     * [phlix-omdb-036] Naming the loop is only half the admission: the async
     * arm additionally needs a workerman generation whose Timer can sleep
     * cooperatively, and this repo's LOCK generation (v4) ships no
     * `Timer::sleep` at all — so a bare Fiber-loop dispatch here is honestly
     * a cURL dispatch. A test that means to cover the async arm therefore
     * hands over its instance and declares the v5 host it models; the
     * sleepless pairing is covered on its own by
     * test_fiber_loop_without_cooperative_sleep_reroutes_to_blocking_curl.
     *
     * @template T
     * @param \Closure(): T $dispatch
     * @return T
     */
    private function dispatchOnFiberLoop(OmdbApi $api, \Closure $dispatch)
    {
        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Fiber';
        $this->declareCooperativeSleep($api, true);

        try {
            return $dispatch();
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }
    }

    /**
     * [phlix-omdb-036] Declare which workerman generation the instance is
     * running on. The probe behind the third reroute arm is a reflection
     * seam for exactly this: one lock generation cannot exercise both sides
     * of a generation-dependent law, and leaving the reflection live would
     * pin every async-arm test to the v4 answer.
     */
    private function declareCooperativeSleep(OmdbApi $api, bool $available): void
    {
        $probe = new \ReflectionProperty(OmdbApi::class, 'cooperativeSleepAvailable');
        $probe->setAccessible(true);
        $probe->setValue($api, static fn(): bool => $available);
    }

    /**
     * [phlix-omdb-018] The wait loop now bounds itself by the monotonic
     * $waitClock instead of a nominal tick count, so a test that neutralizes
     * $timerSleep must substitute a matching clock. This pair advances the
     * fake clock by one tick-duration per sleep, draining the deadline
     * instantly while still counting every tick the loop takes.
     */
    private function fakeDrainingWait(OmdbApi $api, int &$ticks = 0): void
    {
        $ticks = 0;
        $now = 0.0;

        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $sleep->setValue($api, function (float $seconds) use (&$ticks, &$now): void {
            $ticks++;
            $now += 0.01;
        });

        $clock = new \ReflectionProperty(OmdbApi::class, 'waitClock');
        $clock->setAccessible(true);
        $clock->setValue($api, function () use (&$now): float {
            return $now;
        });
    }

    /**
     * [M-OMDB-08] The poll loop must route every tick through the shared
     * $timerSleep seam — the single choke the host (and tests) control —
     * never a raw usleep that bypasses cooperative scheduling. A never-
     * completing transport returns bounded-fast with null once the seam is
     * neutralized (test venue: vendored workerman v4 has no Timer::sleep,
     * so the DEFAULT seam would fatal in the loop — see M-13 gate below).
     * [phlix-omdb-018] The loop now bounds itself by the monotonic clock,
     * so the neutralized seam is paired with a matching fake clock, and
     * [phlix-omdb-001] the dispatch rides the async arm under the Fiber loop.
     */
    public function test_wait_for_response_ticks_route_through_the_timer_sleep_seam(): void
    {
        $api = new OmdbApi('key', true, 0);
        $ticks = 0;
        $this->fakeDrainingWait($api, $ticks);
        $this->injectClient($api, OmdbFakeHttpClient::neverCompletes());

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertNull($result, 'A transport that never calls back must resolve to null');
        $this->assertGreaterThan(0, $ticks, 'waitForResponse must sleep via the shared seam');
    }

    /**
     * [M-OMDB-13 gate] The default sleep seam must survive the VENDORED dev
     * generation (workerman v4 Timer has no sleep() — the previous
     * class_exists check said "yes" and called a nonexistent method, a fatal
     * waiting for any caller that enters the seam without neutralizing it).
     * CI and local suites both run the lock generation, so invoking the
     * constructed default closure with 0.0 must complete without Error.
     */
    public function test_default_timer_seam_survives_generations_without_timer_sleep(): void
    {
        $api = new OmdbApi('key', true, 0);
        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $seam = $sleep->getValue($api);
        $this->assertInstanceOf(\Closure::class, $seam);

        $seam(0.0);
    }

    /**
     * [M-OMDB-13 gate] Source tripwire: the only sleep vectors allowed in
     * OmdbApi are (1) the seam's method_exists-guarded Timer::sleep arm and
     * (2) its usleep fallback — no raw usleep may reappear in a poll loop,
     * and the v4-generation call must stay behind the METHOD guard.
     */
    public function test_sleep_vectors_stay_behind_the_generation_guards(): void
    {
        $src = self::readSource(__DIR__ . '/../../src/OmdbApi.php');

        $this->assertSame(
            1,
            substr_count($src, 'usleep('),
            'usleep may appear only as the seam fallback'
        );
        $this->assertSame(1, substr_count($src, 'Timer::sleep('), 'exactly one guarded Timer::sleep arm');
        $this->assertMatchesRegularExpression(
            '/method_exists\(Timer::class,\s*\'sleep\'\)\) \{/',
            $src,
            'the Timer::sleep arm must be guarded by method_exists, not class_exists'
        );
    }

    /**
     * Test that getHttpClient creates client with default timeout.
     */
    public function test_get_http_client_has_default_timeout(): void
    {
        $api = new OmdbApi('key', true, 0);

        $method = new \ReflectionMethod(OmdbApi::class, 'getHttpClient');
        $method->setAccessible(true);
        $client = $method->invoke($api);

        $this->assertInstanceOf(\Workerman\Http\Client::class, $client);
    }

    /**
     * Test that API_BASE constant is correct.
     */
    public function test_api_base_url_is_correct(): void
    {
        $reflection = new \ReflectionClass(OmdbApi::class);
        $base = $reflection->getConstant('API_BASE');

        $this->assertSame('https://www.omdbapi.com', $base);
    }

    /**
     * C1 (review omdb__srphp): a search failure must never log the apikey value.
     *
     * The error sink lives on the real HTTP path of httpGetJson(); a fake
     * client synchronously fails the request so the sink is reached without
     * touching the network.
     */
    public function test_search_failure_logs_url_without_apikey_value(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->injectFailingClient($api);

        $results = $this->dispatchOnFiberLoop($api, fn(): array => $api->search('Inception'));

        $this->assertSame([], $results);
        $this->assertCount(1, $logger->records);
        [, $message, $context] = $logger->records[0];
        $this->assertSame('OMDb HTTP error', $message);
        $this->assertStringNotContainsString(self::CANARY_KEY, self::contextString($context, 'url'));
        $this->assertStringContainsString('apikey=' . OmdbApi::MASKED_APIKEY, self::contextString($context, 'url'));
        // Diagnostics must survive redaction: host + path + other params stay.
        $this->assertStringContainsString('https://www.omdbapi.com/?s=Inception', self::contextString($context, 'url'));
    }

    /**
     * C1 (review omdb__srphp): the detail lookup shares the same sink and the
     * same leak vector (key-bearing URL built in getByImdbId()).
     */
    public function test_get_by_imdb_id_failure_logs_url_without_apikey_value(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->injectFailingClient($api);

        $details = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt0120737'));

        $this->assertNull($details);
        $this->assertCount(1, $logger->records);
        [, , $context] = $logger->records[0];
        $this->assertStringNotContainsString(self::CANARY_KEY, self::contextString($context, 'url'));
        $this->assertStringContainsString('apikey=' . OmdbApi::MASKED_APIKEY, self::contextString($context, 'url'));
        $this->assertStringContainsString('i=tt0120737', self::contextString($context, 'url'));
        $this->assertStringContainsString('plot=full', self::contextString($context, 'url'));
    }

    /**
     * C1 belt: an exception message that embeds the key-bearing URL must also
     * reach the log context scrubbed, not verbatim.
     */
    public function test_error_message_embedding_the_url_is_scrubbed_in_log_context(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->injectFailingClient($api, 'Request to {url} timed out after 10 seconds');

        $this->dispatchOnFiberLoop($api, fn(): array => $api->search('Batman'));

        $this->assertCount(1, $logger->records);
        [, , $context] = $logger->records[0];
        $error = self::contextString($context, 'error');
        $this->assertStringNotContainsString(self::CANARY_KEY, $error);
        $this->assertStringContainsString('timed out after 10 seconds', $error);
    }

    /**
     * Redaction is masking, not deletion: a trailing parameter survives.
     */
    public function test_redaction_masks_key_and_preserves_trailing_parameters(): void
    {
        // [PG-197 rotation] redactSecrets is instance-aware now (the literal
        // key pass needs the key); invoke on an instance whose key is NOT the
        // one embedded here, pinning that pass 1 (the named-parameter pattern)
        // scrubs any key, this instance's or not.
        $api = new OmdbApi('other-instance-key');
        $redact = new \ReflectionMethod(OmdbApi::class, 'redactSecrets');
        $redact->setAccessible(true);
        /** @var string $masked */
        $masked = $redact->invoke($api, 'https://x.test/?a=1&apikey=SECRET&plot=full');

        $this->assertSame('https://x.test/?a=1&apikey=' . OmdbApi::MASKED_APIKEY . '&plot=full', $masked);
    }

    /**
     * Boundary law: prose around an end-of-string key survives, the mask is
     * case-insensitive, and a '#' fragment cannot smuggle a key past it.
     */
    public function test_redaction_boundaries_and_cases(): void
    {
        $api = new OmdbApi('abc123');
        $redact = new \ReflectionMethod(OmdbApi::class, 'redactSecrets');
        $redact->setAccessible(true);
        $mask = 'apikey=' . OmdbApi::MASKED_APIKEY;

        $this->assertSame('boom apikey=*** now', $redact->invoke($api, 'boom apikey=abc123 now'));
        $this->assertSame($mask, $redact->invoke($api, 'APIKEY=abc123'));
        $fragmentUrl = 'https://x.test/?apikey=abc#frag';
        $this->assertSame('https://x.test/?' . $mask . '#frag', $redact->invoke($api, $fragmentUrl));
        $this->assertSame('no keys here', $redact->invoke($api, 'no keys here'));
    }

    /**
     * [phlix-omdb-023] Min-length guard on the literal pass: a 2-char key is
     * too common inside ordinary prose to scrub everywhere — masking every
     * substring occurrence would shred the whole message. Short keys are
     * masked only at whole-token boundaries; the message stays intact except
     * where the key stands alone as a token (documented posture).
     */
    public function test_short_key_redaction_masks_only_whole_token_occurrences(): void
    {
        $api = new OmdbApi('q7', true, 0);
        $redact = new \ReflectionMethod(OmdbApi::class, 'redactSecrets');
        $redact->setAccessible(true);
        /** @var string $masked */
        $masked = $redact->invoke($api, 'failed on q7 retry, shard xq7z and 1q70 kept intact, ending q7!');
        $expected = 'failed on ' . OmdbApi::MASKED_APIKEY . ' retry,'
            . ' shard xq7z and 1q70 kept intact, ending ' . OmdbApi::MASKED_APIKEY . '!';

        $this->assertSame($expected, $masked);
    }

    /**
     * [phlix-omdb-023] The 1-char edge of the same posture: ordinary words
     * that merely contain the key survive; only the bare token is masked.
     */
    public function test_one_char_key_redaction_leaves_message_intact_except_bare_token(): void
    {
        $api = new OmdbApi('x', true, 0);
        $redact = new \ReflectionMethod(OmdbApi::class, 'redactSecrets');
        $redact->setAccessible(true);
        /** @var string $masked */
        $masked = $redact->invoke($api, 'exit code for xml was x');

        $this->assertSame('exit code for xml was ' . OmdbApi::MASKED_APIKEY, $masked);
    }

    /**
     * [phlix-omdb-023] Other half of the posture: realistic keys keep the
     * FULL literal scrub even when glued inside surrounding text — the guard
     * must not weaken masking for any key of sane length.
     */
    public function test_realistic_key_redaction_keeps_full_literal_scrub(): void
    {
        $api = new OmdbApi(self::CANARY_KEY, true, 0);
        $redact = new \ReflectionMethod(OmdbApi::class, 'redactSecrets');
        $redact->setAccessible(true);
        /** @var string $masked */
        $masked = $redact->invoke($api, 'curl: leak{' . self::CANARY_KEY . '}end');

        $this->assertStringNotContainsString(self::CANARY_KEY, $masked);
        $this->assertSame('curl: leak{' . OmdbApi::MASKED_APIKEY . '}end', $masked);
    }

    /**
     * The request itself keeps the real key — redaction applies to log
     * surfaces only (pins test_search_includes_api_key_in_url's law).
     */
    public function test_request_url_still_carries_the_real_api_key(): void
    {
        $client = new OmdbFakeHttpClient();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, new OmdbCapturingLogger());
        $property = new \ReflectionProperty(OmdbApi::class, 'httpClient');
        $property->setAccessible(true);
        $property->setValue($api, $client);

        $this->dispatchOnFiberLoop($api, fn(): array => $api->search('Batman'));

        $this->assertNotNull($client->lastUrl);
        $this->assertStringContainsString('apikey=' . self::CANARY_KEY, $client->lastUrl);
    }

    /**
     * M2 (review omdb__secaudit): OMDb's over-limit envelope — delivered as
     * HTTP 200 or 403 with this JSON body, which the transport surfaces
     * identically — must NOT masquerade as a plain "title not found": it
     * raises a distinguishable warning and presents as null to the caller.
     */
    public function test_over_limit_envelope_logs_distinguishable_warning_and_returns_null(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'API key is over its daily limit.',
        ]);

        $details = $api->getByImdbId('tt1375666');

        $this->assertNull($details);
        $this->assertCount(1, $logger->records);
        [, $message, $context] = $logger->records[0];
        $this->assertStringContainsString('over its daily limit', $message);
        $this->assertArrayHasKey('cooldown_seconds', $context);
        // C1 custody law applies to every sink, including the new one.
        $this->assertStringNotContainsString(self::CANARY_KEY, (string) json_encode($context));
    }

    /**
     * The alternate historical OMDb wording ("rate limit") classifies the
     * same way, and the search entry point arms the cooldown too.
     */
    public function test_over_limit_search_path_returns_empty_and_arms_cooldown(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'API rate limit exceeded.',
        ]);

        $this->assertSame([], $api->search('Inception'));
        $this->assertTrue($api->isOverLimitCoolingDown());
    }

    /**
     * Retry-storm prevention: once the key is over its limit, no further
     * request leaves the client today — every later miss short-circuits.
     */
    public function test_over_limit_cooldown_suppresses_further_requests(): void
    {
        $calls = 0;
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                return ['Response' => 'False', 'Error' => 'API key is over its daily limit.'];
            }

            return ['Response' => 'True', 'Title' => 'Never Served'];
        });

        $this->assertNull($api->getByImdbId('tt1375666'));
        $this->assertNull($api->getByImdbId('tt0816692'));
        $this->assertSame([], $api->search('Inception'));

        $this->assertSame(1, $calls, 'Cooldown must not fire a spent key again');
    }

    /**
     * The cooldown gates dispatch only: warm cache entries cost zero quota
     * and must keep being served while the key rests.
     */
    public function test_over_limit_cooldown_still_serves_cache_hits(): void
    {
        $inception = ['Response' => 'True', 'Title' => 'Inception'];
        $calls = 0;
        $api = new OmdbApi('key', true, 3600, null, static function (string $url) use (&$calls, $inception): array {
            $calls++;
            if (str_contains($url, 'i=tt1375666') === true) {
                return $inception;
            }

            return ['Response' => 'False', 'Error' => 'API key is over its daily limit.'];
        });
        $this->neutralizeRateLimitSleep($api);

        $first = $api->getByImdbId('tt1375666');
        $this->assertNotNull($first);
        $this->assertNull($api->getByImdbId('tt0816692'));
        $this->assertTrue($api->isOverLimitCoolingDown());

        $cached = $api->getByImdbId('tt1375666');

        $this->assertNotNull($cached);
        $this->assertSame('Inception', $cached['Title']);
        $this->assertSame(2, $calls);
    }

    /**
     * A limit error must never be cached: a day-TTL "not found" lie would
     * outlive the quota reset and re-mask the breach.
     */
    public function test_over_limit_envelope_is_never_cached(): void
    {
        $api = new OmdbApi('key', true, 3600, null, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'API key is over its daily limit.',
        ]);

        $api->getByImdbId('tt1375666');

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);

        $this->assertSame([], $cache->getValue($api));
    }

    /**
     * [S-omdb-028, omdb-042] Cold start with no prior run state pre-arms the
     * daily family for a short bounded grace: the first post-boot lookups are
     * suppressed (zero dispatches, so a spent key cannot be rediscovered
     * request by request), the arm announces through the single sink with the
     * established "not the day reset" wording, and the window is the bounded
     * grace — never the midnight arm.
     */
    public function test_cold_start_grace_prearms_the_daily_family_without_dispatch(): void
    {
        $logger = new OmdbCapturingLogger();
        $calls = 0;
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger, static function (string $url) use (&$calls): array {
            $calls++;

            return ['Response' => 'True', 'Title' => 'Never Served'];
        });

        $api->armColdStartGrace();

        $this->assertTrue($api->isOverLimitCoolingDown(), 'the grace must close the gate');
        $this->assertNull($api->getByImdbId('tt1375666'));
        $this->assertSame([], $api->search('Inception'));
        $this->assertSame(0, $calls, 'the grace window must burn zero quota');

        // One warning from the arm, then one info line per suppressed
        // lookup — the gate announces every refusal it makes.
        $this->assertCount(3, $logger->records);
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame(\Psr\Log\LogLevel::WARNING, $level);
        $this->assertStringContainsString('cold start', $message);
        $this->assertStringContainsString('not the day reset', $message);
        $this->assertGreaterThan(0, $context['cooldown_seconds']);
        $this->assertLessThanOrEqual(60, $context['cooldown_seconds'], 'the grace is bounded, not the day');
        $this->assertStringNotContainsString(self::CANARY_KEY, (string) json_encode($context));
    }

    /**
     * [S-omdb-028, omdb-042] The grace is bounded: once its monotonic window
     * elapses the gate releases, the first real dispatch carries the
     * evidence, and a throttle answer re-arms the TRUE day reset through the
     * ordinary family machinery. Expired evidence releases the gate again —
     * the pre-arm strands a healthy key for one minute, not a day.
     */
    public function test_cold_start_grace_expires_and_first_evidence_arms_the_real_window(): void
    {
        $mono = 1000.0;
        $api = new OmdbApi('key', true, 0, null, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'API key is over its daily limit.',
        ]);

        $clock = new \ReflectionProperty(OmdbApi::class, 'cooldownClock');
        $clock->setAccessible(true);
        $clock->setValue($api, static function () use (&$mono): float {
            return $mono;
        });

        $api->armColdStartGrace();
        $this->assertTrue($api->isOverLimitCoolingDown());

        $mono += 61.0;
        $this->assertFalse($api->isOverLimitCoolingDown(), 'the bounded grace must expire on its own');

        // First real dispatch: the spent key answers with the daily envelope
        // and the ordinary machinery arms the day reset.
        $this->assertNull($api->getByImdbId('tt1375666'));
        $this->assertTrue($api->isOverLimitCoolingDown(), 'the 429-class evidence re-arms');

        $store = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $store->setAccessible(true);
        $wall = $store->getValue($api);
        $this->assertIsInt($wall);
        $this->assertGreaterThan(time() + 60, $wall, 'the evidence arm is the day window, not the grace');

        $mono += 86_401.0;
        $this->assertFalse($api->isOverLimitCoolingDown(), 'the day window releases at its rollover');
    }

    /**
     * [S-omdb-028, omdb-042] The grace funnels through the single arm helper,
     * so the [S-omdb-006] max() merge law holds against it: a live window
     * (e.g. one carried by primeCarriedState) is never shortened by a
     * cold-start pre-arm.
     */
    public function test_cold_start_grace_never_shortens_a_live_window(): void
    {
        $api = new OmdbApi('key', true, 0);

        $arm = new \ReflectionMethod(OmdbApi::class, 'armCooldown');
        $arm->setAccessible(true);
        $longUntil = time() + 3600;
        $arm->invoke($api, $longUntil, 'arm under test', 'https://www.omdbapi.com/?i=tt1&apikey=x');

        $api->armColdStartGrace();

        $store = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $store->setAccessible(true);
        $this->assertSame($longUntil, $store->getValue($api), 'the grace merge keeps the longer live window');
    }

    /**
     * [M-OMDB-11 r2] A bad-key envelope is key-state failure wearing a
     * URL-shaped payload: cached at the success TTL it replays the 401 lie
     * for a full day and shadows the repaired key (review omdb__secaudit
     * M11 overturn: 91b69be's choke covered only the two over-limit
     * markers, leaving the claim's second named harm — the bad key —
     * sitting in the replay cache). Never-cached, same idiom as the
     * over-limit pin above.
     */
    public function test_bad_key_envelope_is_never_cached(): void
    {
        $api = new OmdbApi('key', true, 3600, null, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'Invalid API key.',
        ]);

        $this->assertNull($api->getByImdbId('tt1375666'));

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);

        $this->assertSame([], $cache->getValue($api));
    }

    /**
     * [M-OMDB-11 r2] The harm made visible end to end: plant a bad key,
     * fetch, then fetch again after the key works — the recovery lookup
     * must reach upstream fresh, not replay the cached error for the rest
     * of the TTL. Red on the old law (call 2 hit the day-TTL bad-key entry).
     *
     * [phlix-omdb-009] The invalid-key envelope now also arms a SHORT
     * suppression window, so the exercise reads the full new lifecycle: the
     * window is armed (bounded, never the day), it suppresses the immediate
     * retry, and once it expires the repaired key reaches upstream — the
     * error envelope itself is still never cached. Key ROTATION remains the
     * instant escape hatch (primeCarriedState drops the window across a
     * rotation), which is why the window may never be day-length.
     */
    public function test_repaired_key_is_not_shadowed_by_a_cached_error_envelope(): void
    {
        $calls = 0;
        $api = new OmdbApi('key', true, 3600, null, static function (string $url) use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                return ['Response' => 'False', 'Error' => 'Invalid API key.'];
            }

            return ['Response' => 'True', 'Title' => 'Inception'];
        });
        $this->neutralizeRateLimitSleep($api);

        $rejected = $api->getByImdbId('tt1375666');
        $this->assertNull($rejected);

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $this->assertSame([], $cache->getValue($api), 'the error envelope must never enter the replay cache');

        $until = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $until->setAccessible(true);
        $armed = $until->getValue($api);
        $this->assertIsInt($armed);
        $this->assertGreaterThan(time(), $armed, 'the auth family arms its short suppression window');
        $this->assertLessThanOrEqual(time() + 900, $armed, 'the window is bounded, never the day reset');

        $this->assertNull($api->getByImdbId('tt1375666'));
        $this->assertSame(1, $calls, 'the armed window suppresses the immediate retry');

        // [S-omdb-006] Expiry rides the monotonic authority, not a wall rewrite.
        $this->expireCooldownWindow($api);

        $recovered = $api->getByImdbId('tt1375666');

        $this->assertNotNull($recovered, 'A repaired key must not be shadowed by a cached error envelope');
        $this->assertSame('Inception', $recovered['Title']);
        $this->assertSame(2, $calls, 'after the window expires the recovery lookup reaches upstream fresh');
    }

    /**
     * [M-OMDB-11 r2] The taxonomy lands on the safe side for every False
     * shape outside the two named families: an Error-less envelope, a
     * non-string Error, and request-state failures are key/request truth,
     * not URL truth — none may enter the replay cache.
     *
     * [phlix-omdb-005] The default-deny rewrite widens the same law to the
     * positive side: shapes that prove nothing at all (no Response member)
     * or sit outside the admitted vocabulary (junk/non-string Response,
     * lowercase 'true') join the never-cached roster.
     */
    public function test_unknown_negative_envelope_shapes_are_never_cached(): void
    {
        $envelopes = [
            ['Response' => 'False'],
            ['Response' => 'False', 'Error' => null],
            ['Response' => 'False', 'Error' => "Request was missing the 'ID' argument."],
            [],
            ['Title' => 'Inception'],
            ['Response' => 'true'],
            ['Response' => 'Yes'],
            ['Response' => 'Maybe'],
            ['Response' => 1],
            ['Response' => true],
            ['Response' => 'False', 'Error' => 404],
        ];

        foreach ($envelopes as $envelope) {
            $api = new OmdbApi('key', true, 3600, null, static fn (string $url): array => $envelope);

            $this->assertNull($api->getByImdbId('tt1375666'));

            $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
            $cache->setAccessible(true);

            $this->assertSame([], $cache->getValue($api), 'Envelope ' . json_encode($envelope) . ' must not be cached');
        }
    }

    /**
     * Complement pin: a plain not-found keeps its old silent behavior — no
     * warning, no cooldown — and remains the ONLY cached negative: its
     * truth belongs to the queried URL, not to the key or the day, so
     * caching it amortizes quota for repeated lookups of the same missing
     * title (deliberate design, review omdb__secaudit M11 r1).
     */
    public function test_not_found_envelope_stays_silent_and_does_not_arm_cooldown(): void
    {
        $logger = new OmdbCapturingLogger();
        $calls = 0;
        $api = new OmdbApi('key', true, 3600, $logger, static function (string $url) use (&$calls): array {
            $calls++;

            return ['Response' => 'False', 'Error' => 'Title not found.'];
        });

        $this->assertNull($api->getByImdbId('tt0000000'));
        $this->assertFalse($api->isOverLimitCoolingDown());
        $this->assertSame([], $logger->records);

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $this->assertNotEmpty($cache->getValue($api));

        $this->assertNull($api->getByImdbId('tt0000000'));
        $this->assertSame(1, $calls, 'The not-found exception must still be served from cache');
    }

    /**
     * Suppressed dispatch is logged, not swallowed — the caller-visible null
     * stays explainable in the log stream.
     */
    public function test_suppressed_request_is_logged_not_silent(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'API key is over its daily limit.',
        ]);

        $api->getByImdbId('tt1375666');
        $api->getByImdbId('tt0816692');

        $this->assertCount(2, $logger->records);
        $this->assertStringContainsString('suppressed', $logger->records[1][1]);
        $this->assertStringNotContainsString(self::CANARY_KEY, (string) json_encode($logger->records));
    }

    /**
     * The breach resets the day boundary, so the cooldown must expire at the
     * next UTC midnight exactly (whole-day aligned epoch instant, in future).
     */
    public function test_cooldown_expires_at_next_utc_midnight(): void
    {
        $api = new OmdbApi('key', true, 0, null, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'API key is over its daily limit.',
        ]);

        // [omdb-046] Capture the base BEFORE the arm: the expected midnight
        // is recomputed from it below, so no live-clock comparison can
        // straddle the UTC boundary second.
        $base = time();
        $api->getByImdbId('tt1375666');

        $until = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $until->setAccessible(true);
        /** @var int $value */
        $value = $until->getValue($api);

        $this->assertSame(
            intdiv($base + self::UTC_DAY_SECONDS, self::UTC_DAY_SECONDS) * self::UTC_DAY_SECONDS,
            $value,
            'the cooldown expires at the next UTC midnight exactly'
        );
    }

    /**
     * After the rollover the client dispatches again (a fresh day, fresh
     * allowance): expiry of the cooldown resumes normal request flow.
     */
    public function test_cooldown_expiry_resumes_requests(): void
    {
        $calls = 0;
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                return ['Response' => 'False', 'Error' => 'API key is over its daily limit.'];
            }

            return ['Response' => 'True', 'Title' => 'Inception'];
        });
        $this->neutralizeRateLimitSleep($api);

        $this->assertNull($api->getByImdbId('tt1375666'));
        $this->assertTrue($api->isOverLimitCoolingDown());

        // [S-omdb-006] The rollover is modelled as elapsed monotonic time:
        // the gate's release authority is the arm-time anchor, so the
        // expiry seam stands in for the clock crossing it.
        $this->expireCooldownWindow($api);

        $result = $api->getByImdbId('tt1375666');

        $this->assertNotNull($result);
        $this->assertSame(2, $calls);
    }

    /**
     * [phlix-omdb-007] The per-minute burst family: the bare "rate limit"
     * wording used to share one marker list with the daily family and cool
     * the key down until UTC midnight — stranding a key that resets in
     * minutes. It now arms a SHORT bounded cooldown (never the day): pinned
     * at most 15 minutes out, at the family's own ~BURST_COOLDOWN_SEC arm,
     * with one distinguishable warning on the way.
     */
    public function test_burst_marker_arms_short_cooldown_not_midnight(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi('key', true, 0, $logger, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'API rate limit exceeded.',
        ]);

        $this->assertNull($api->getByImdbId('tt1375666'));
        $this->assertTrue($api->isOverLimitCoolingDown(), 'the burst family still arms the cooldown gate');

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);
        $this->assertGreaterThan(time(), $until);
        $this->assertLessThanOrEqual(time() + 900, $until, 'a burst arm must never reach the day reset');

        $this->assertCount(1, $logger->records);
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('per-minute rate limit', $message, 'burst wording is distinguishable from the daily breach');
        $this->assertStringNotContainsString('over its daily limit', $message);
        $seconds = $context['cooldown_seconds'] ?? null;
        $this->assertIsInt($seconds);
        $this->assertGreaterThanOrEqual(295, $seconds);
        $this->assertLessThanOrEqual(900, $seconds);
    }

    /**
     * [phlix-omdb-007] Family-ordering conviction: the compound "daily rate
     * limit" wording names the DAY reset, so the daily family must claim it
     * before the burst family's bare 'rate limit' substring can steal it —
     * midnight-aligned arm, daily warning message.
     */
    public function test_daily_rate_limit_wording_stays_in_the_daily_family(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi('key', true, 0, $logger, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'You have hit your daily rate limit.',
        ]);

        // [omdb-046] $base before the arm; midnight recomputed from it.
        $base = time();

        $this->assertNull($api->getByImdbId('tt1375666'));

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);
        $this->assertSame(
            intdiv($base + self::UTC_DAY_SECONDS, self::UTC_DAY_SECONDS) * self::UTC_DAY_SECONDS,
            $until,
            'the daily family cools until the UTC day rolls over'
        );

        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('over its daily limit', $logger->records[0][1]);
    }

    /**
     * [phlix-omdb-009] The invalid-key envelope used to be the permanently
     * silent null: no warning, no cooldown, indistinguishable in the log
     * stream. It now yields EXACTLY ONE warning record (level=warning via
     * the capturing logger) naming the auth family, and arms a short
     * suppression window — bounded well inside the day, so the operator fix
     * (or the key rotation, which drops the window outright) is never
     * shadowed for hours.
     */
    public function test_invalid_key_envelope_logs_one_warning_and_arms_short_window(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => 'Invalid API key.',
        ]);

        $this->assertNull($api->getByImdbId('tt1375666'));
        $this->assertTrue($api->isOverLimitCoolingDown(), 'the auth family arms its suppression window');

        $this->assertCount(1, $logger->records, 'exactly one announcement for the invalid-key envelope');
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('rejected the API key', $message, 'auth wording is distinguishable from the throttle families');
        $this->assertStringNotContainsString('over its daily limit', $message);
        $seconds = $context['cooldown_seconds'] ?? null;
        $this->assertIsInt($seconds);
        $this->assertGreaterThanOrEqual(295, $seconds);
        $this->assertLessThanOrEqual(900, $seconds, 'the suppression window is short, never the day');
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context), 'C1 custody law applies to the new sink too');
    }

    /**
     * [phlix-omdb-007] The split must not widen the arming surface: an Error
     * outside all three families keeps the pre-step behavior verbatim —
     * flows to the caller (null through the False gate), arms nothing, and
     * stays silent.
     */
    public function test_unknown_marker_flows_unchanged_and_arms_no_cooldown(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi('key', true, 0, $logger, static fn (string $url): array => [
            'Response' => 'False',
            'Error' => "Request was missing the 'ID' argument.",
        ]);

        $this->assertNull($api->getByImdbId('tt1375666'));
        $this->assertFalse($api->isOverLimitCoolingDown(), 'an unknown marker must never arm a cooldown');
        $this->assertSame([], $logger->records, 'an unknown marker keeps the old silent flow');
    }

    /**
     * [S-omdb-02 law] Convergence tripwire: every cooldown arming (the three
     * envelope families and the transport throttle status) stores through
     * the single helper — the property may be assigned in exactly two places
     * in src: armCooldown() and the state-carry merge in
     * primeCarriedState(). A second arming store re-splitting the paths
     * reddens this before the families can drift apart again.
     */
    public function test_cooldown_store_is_written_by_a_single_arming_helper(): void
    {
        $src = self::readSource(__DIR__ . '/../../src/OmdbApi.php');

        $this->assertSame(
            2,
            substr_count($src, 'this->overLimitCooldownUntil ='),
            'armCooldown() and the carry merge are the only writers of the cooldown store'
        );
        // [S-omdb-006, omdb-037] The monotonic side of the same window obeys
        // the identical single-writer law: one anchor at each arm/merge.
        $this->assertSame(
            2,
            substr_count($src, 'this->overLimitCooldownMonoUntil ='),
            'armCooldown() and the carry merge are the only writers of the monotonic cooldown deadline'
        );
    }

    /**
     * [S-omdb-006, omdb-009] Arm-write discipline, shorten direction: a
     * late-landing burst arm (the omdb-010 abandonment shape makes this
     * reachable — a stale callback arming after a longer family armed) must
     * never overwrite a live daily window. Arm daily to the next UTC
     * midnight, then arm burst 300s: the store keeps the midnight target
     * and the gate stays closed near midnight.
     */
    public function test_late_short_arm_never_shortens_a_live_daily_window(): void
    {
        $api = new OmdbApi('key', true, 0);

        $arm = new \ReflectionMethod(OmdbApi::class, 'armCooldown');
        $arm->setAccessible(true);
        $store = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $store->setAccessible(true);

        $base = time();
        $midnight = intdiv($base + self::UTC_DAY_SECONDS, self::UTC_DAY_SECONDS) * self::UTC_DAY_SECONDS;

        // [omdb-046] discipline: the comparison only means "shorter" while
        // the day has more than a burst window left in it.
        if ($midnight - $base < 600) {
            $this->markTestSkipped('within 10 minutes of the UTC rollover; the midnight arm is not the longer window');
        }

        $arm->invoke($api, $midnight, 'daily arm under test', 'https://www.omdbapi.com/?i=tt1&apikey=x');
        $arm->invoke($api, time() + 300, 'late burst arm under test', 'https://www.omdbapi.com/?i=tt1&apikey=x');

        $this->assertSame($midnight, $store->getValue($api), 'the max() merge keeps the longer midnight target');
        $this->assertTrue($api->isOverLimitCoolingDown(), 'the gate is still closed near midnight');
    }

    /**
     * [S-omdb-006, omdb-009] The extend direction of the same law: a late
     * LONG arm landing after a short one extends the window (max is a
     * merge, not a clamp to the first writer), and the monotonic anchor
     * re-anchors to the merged remaining.
     */
    public function test_late_long_arm_extends_the_live_window(): void
    {
        $api = new OmdbApi('key', true, 0);

        $arm = new \ReflectionMethod(OmdbApi::class, 'armCooldown');
        $arm->setAccessible(true);
        $store = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $store->setAccessible(true);
        $mono = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownMonoUntil');
        $mono->setAccessible(true);

        $arm->invoke($api, time() + 300, 'short arm under test', 'https://www.omdbapi.com/?i=tt1&apikey=x');
        $shortMono = $mono->getValue($api);
        $this->assertIsFloat($shortMono);

        $base = time();
        $midnight = intdiv($base + self::UTC_DAY_SECONDS, self::UTC_DAY_SECONDS) * self::UTC_DAY_SECONDS;

        // [omdb-046] discipline: the extend direction only holds while the
        // midnight target is further out than the short arm already stored.
        if ($midnight - $base < 600) {
            $this->markTestSkipped('within 10 minutes of the UTC rollover; the midnight arm is not the longer window');
        }

        $arm->invoke($api, $midnight, 'long arm under test', 'https://www.omdbapi.com/?i=tt1&apikey=x');

        $this->assertSame($midnight, $store->getValue($api), 'the longer arm wins the merge');
        $mergedMono = $mono->getValue($api);
        $this->assertIsFloat($mergedMono);
        $this->assertGreaterThan(
            $shortMono,
            $mergedMono,
            'the monotonic anchor re-anchors to the merged remaining'
        );
        $this->assertTrue($api->isOverLimitCoolingDown());
    }

    /**
     * [S-omdb-006, omdb-037] NTP step forward (the early-release hole): the
     * old gate compared the wall target against time(), so a step past the
     * midnight target opened the gate while the announced window had not
     * elapsed. The gate now reads the monotonic anchor only — a wall target
     * pushed into the past (what a forward step does to that comparison)
     * must NOT release it.
     */
    public function test_wall_clock_step_forward_cannot_early_release_the_gate(): void
    {
        $api = new OmdbApi('key', true, 0);

        $clock = new \ReflectionProperty(OmdbApi::class, 'cooldownClock');
        $clock->setAccessible(true);
        $clock->setValue($api, static fn(): float => 1000.0);

        $arm = new \ReflectionMethod(OmdbApi::class, 'armCooldown');
        $arm->setAccessible(true);
        $arm->invoke($api, time() + 3600, 'arm under test', 'https://www.omdbapi.com/?i=tt1&apikey=x');

        $this->assertTrue($api->isOverLimitCoolingDown(), 'the arm closes the gate');

        $store = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $store->setAccessible(true);
        $store->setValue($api, time() - 10);

        $this->assertTrue(
            $api->isOverLimitCoolingDown(),
            'a wall target left behind by an NTP step never opens the monotonic gate'
        );
    }

    /**
     * [S-omdb-006, omdb-037] NTP step backward (the over-extension hole):
     * the old gate held a spent key shut when the wall stepped back, since
     * the target looked further out than the announced window. Once the
     * monotonic anchor has elapsed, the gate releases even while the wall
     * target still lies far ahead.
     */
    public function test_announced_window_elapsing_releases_the_gate_despite_a_future_wall_target(): void
    {
        $api = new OmdbApi('key', true, 0);

        $clock = new \ReflectionProperty(OmdbApi::class, 'cooldownClock');
        $clock->setAccessible(true);
        $now = 1000.0;
        $clock->setValue($api, function () use (&$now): float {
            return $now;
        });

        $arm = new \ReflectionMethod(OmdbApi::class, 'armCooldown');
        $arm->setAccessible(true);
        $arm->invoke($api, time() + 3600, 'arm under test', 'https://www.omdbapi.com/?i=tt1&apikey=x');

        $store = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $store->setAccessible(true);
        $wall = $store->getValue($api);
        $this->assertIsInt($wall);
        $this->assertGreaterThan(time(), $wall, 'the wall target stays in the future');

        $now += 3700.0;

        $this->assertFalse(
            $api->isOverLimitCoolingDown(),
            'the elapsed monotonic window releases the gate — no over-extension'
        );
    }

    /**
     * [S-omdb-006, omdb-010] The late body is admitted, not dropped: after
     * the wait deadline abandons the caller (null returned), a success
     * callback landing later routes through the normal admission choke —
     * the cache-only win. The caller still holds its null; the next lookup
     * replays from cache instead of paying the same quota twice.
     */
    public function test_late_body_after_abandonment_lands_in_the_replay_cache(): void
    {
        $api = new OmdbApi('key', true, 86400);
        $this->neutralizeRateLimitSleep($api);
        $this->fakeDrainingWait($api);

        $client = OmdbFakeHttpClient::deferring();
        $this->injectClient($api, $client);

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertNull($result, 'the abandoned caller still gets null');

        $client->deliverSuccess('{"Response":"True","Title":"Inception"}');

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        /** @var array<string, array<string, mixed>> $entries */
        $entries = $cache->getValue($api);
        $this->assertCount(1, $entries, 'the late body was admitted to the replay cache');
        $entry = reset($entries);
        $this->assertSame('Inception', $entry['Title'] ?? null, 'the late body rode the normal admission law');
    }

    /**
     * [S-omdb-006, omdb-010/009] Late arms still land: an over-limit
     * envelope arriving after the caller was abandoned arms its family
     * through the same admission choke (and the max() merge keeps it from
     * shortening any longer live window).
     */
    public function test_late_over_limit_body_after_abandonment_arms_the_cooldown(): void
    {
        $api = new OmdbApi('key', true, 86400);
        $this->neutralizeRateLimitSleep($api);
        $this->fakeDrainingWait($api);

        $client = OmdbFakeHttpClient::deferring();
        $this->injectClient($api, $client);

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));
        $this->assertNull($result);
        $this->assertFalse($api->isOverLimitCoolingDown(), 'nothing armed before the late body lands');

        $client->deliverSuccess('{"Response":"False","Error":"API rate limit exceeded."}');

        $this->assertTrue($api->isOverLimitCoolingDown(), 'the late burst arm lands through the admission choke');
    }

    /**
     * [S-omdb-006] The abandonment is marked on the shared state before the
     * backstop answers, so the success closure can tell late from live —
     * source tripwire for the flag pair (set at the backstop, read at the
     * admission branch).
     */
    public function test_abandonment_flag_is_written_at_the_backstop_and_read_at_admission(): void
    {
        $src = self::readSource(__DIR__ . '/../../src/OmdbApi.php');

        $this->assertMatchesRegularExpression(
            '/\$state\[\'abandoned\'\] = true;/',
            $src,
            'the backstop marks the abandonment'
        );
        $this->assertMatchesRegularExpression(
            '/if \(\$state\[\'abandoned\'\] === true\) \{/',
            $src,
            'the success closure routes late bodies through the admission branch'
        );
    }

    /**
     * Replace the rate-limit sleep with a no-op so tests dispatching twice in
     * one tick do not depend on the host-provided Timer::sleep().
     */
    private function neutralizeRateLimitSleep(OmdbApi $api): void
    {
        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $sleep->setValue($api, static function (float $seconds): void {
        });
    }

    /**
     * [S-omdb-006, omdb-037] Expire the cooldown window the way the gate
     * now measures it: substitute a cooldown clock far past the arm-time
     * anchor. The wall store is deliberately left untouched — under the
     * dual-clock law the monotonic side is the release authority, so an
     * expiry test that only rewrote the wall target would no longer
     * express "the announced window elapsed".
     */
    private function expireCooldownWindow(OmdbApi $api): void
    {
        $clock = new \ReflectionProperty(OmdbApi::class, 'cooldownClock');
        $clock->setAccessible(true);
        $clock->setValue($api, static fn(): float => 1e15);
    }

    /**
     * [phlix-omdb-035] A success-shaped OMDb envelope whose whole document
     * nests exactly $totalLevels deep (the envelope object is level 1).
     * Legal against the decoder's depth-16 cap at 15, convicted at 16 and
     * deeper — the boundary the transport depth-guard pins assert.
     */
    private function nestedJsonBody(int $totalLevels): string
    {
        $nest = str_repeat('[', $totalLevels - 1) . '1' . str_repeat(']', $totalLevels - 1);
        $body = '{"Response":"True","Title":"Inception","deep":' . $nest . '}';
        // Sanity: the vector is well-formed JSON that merely nests too deep.
        $this->assertIsArray(json_decode($body, true, 512));

        return $body;
    }

    /**
     * Drive the real-HTTP error path by injecting a synchronously failing client.
     */
    private function injectFailingClient(OmdbApi $api, ?string $messageTemplate = null): void
    {
        $client = new OmdbFakeHttpClient($messageTemplate);
        $property = new \ReflectionProperty(OmdbApi::class, 'httpClient');
        $property->setAccessible(true);
        $property->setValue($api, $client);
    }

    // -------------------------------------------------------------------------
    // W-min75-omdb minors: format gate, return-shape uniformity, eviction
    // -------------------------------------------------------------------------

    /**
     * [M-OMDB-08 minor] Junk ids must never burn quota: the format gate
     * rejects anything not `tt` + 7-10 digits before dispatch, failing with
     * the client's null taxonomy. Genuine 7- and 8-digit ids pass through.
     */
    public function test_malformed_imdb_ids_are_rejected_before_dispatch(): void
    {
        $calls = 0;
        $data = ['Response' => 'True', 'Title' => 'Inception'];
        $api = new OmdbApi('key', true, 0, null, static function (string $url) use (&$calls, $data): array {
            $calls++;

            return $data;
        });
        $this->neutralizeRateLimitSleep($api);

        $junk = ['', 'Inception', 'tt123456', 'ttabcdefgh', 'ttx1234567', 'x' . str_repeat('9', 40), 'tt12345678901'];
        foreach ($junk as $id) {
            $this->assertNull($api->getByImdbId($id), 'junk id must fail to null: ' . $id);
        }
        $this->assertSame(0, $calls, 'the format gate must reject before the transport');

        $this->assertNotNull($api->getByImdbId('tt1234567'));
        $this->assertNotNull($api->getByImdbId('tt1375666'));
        $this->assertSame(2, $calls, 'valid 7- and 8-digit ids must dispatch');
    }

    /**
     * [M-OMDB-09/15 minor] The cache stamp must stay inside the cache: a
     * fresh miss-path return has the same shape as its replayed hit (no
     * '_cached_at' visible to callers) while the stored copy keeps it.
     */
    public function test_fresh_return_matches_its_cache_replay_and_hides_the_stamp(): void
    {
        $data = ['Response' => 'True', 'Title' => 'Inception', 'imdbRating' => '8.8'];
        $api = new OmdbApi('key', true, 3600, null, static fn(string $url): array => $data);

        $fresh = $api->getByImdbId('tt1375666');
        $replay = $api->getByImdbId('tt1375666');

        $this->assertIsArray($fresh);
        $this->assertFalse(array_key_exists('_cached_at', $fresh), 'miss-path returns must not leak the cache stamp');
        $this->assertSame($data, $fresh, 'a cacheable response must reach the caller exactly as decoded');
        $this->assertSame($fresh, $replay, 'miss path and hit path must return the same shape');

        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);
        $entries = $cache->getValue($api);
        if (!is_array($entries)) {
            $this->fail('the cache seam must hold an array of entries');
        }
        $entryKey = array_key_first($entries);
        if ($entryKey === null) {
            $this->fail('the cache seam must hold at least one entry');
        }
        $entry = $entries[$entryKey] ?? null;
        $this->assertIsArray($entry);
        $this->assertArrayHasKey('_cached_at', $entry, 'the stored copy must carry the stamp');
    }

    /**
     * [M-OMDB-11 minor] An expired entry bypassed on read must be evicted
     * when the next cacheable response is stored — previously bypassed
     * entries were never freed for the life of the process.
     */
    public function test_expired_entries_are_pruned_when_a_new_response_is_cached(): void
    {
        $data = ['Response' => 'True', 'Title' => 'Inception'];
        $api = new OmdbApi('key', true, 3600, null, static fn(string $url): array => $data);

        $clock = new \ReflectionMethod(OmdbApi::class, 'clock');
        $clock->setAccessible(true);
        $cache = new \ReflectionProperty(OmdbApi::class, 'cache');
        $cache->setAccessible(true);

        // Plant an entry whose stamp is older than the TTL window — on the
        // same monotonic clock the class itself reads, so the expiry is
        // deterministic regardless of machine uptime.
        $now = $clock->invoke($api);
        if (!is_float($now)) {
            $this->fail('clock() seam must return a float');
        }
        $cache->setValue($api, ['stale-key' => ['Response' => 'True', '_cached_at' => $now - 3610.0]]);

        $this->assertNotNull($api->getByImdbId('tt1375666'));

        $entries = $cache->getValue($api);
        if (!is_array($entries)) {
            $this->fail('the cache seam must hold an array of entries');
        }
        $this->assertArrayNotHasKey('stale-key', $entries, 'expired entries must be evicted on cache write');
        $this->assertNotEmpty($entries, 'the fresh response must still be cached');
    }

    /**
     * [M-OMDB-17 minor] Dead use statement: NullLogger is never referenced
     * in OmdbApi (the logger is a nullable property used via ?->). The
     * import must not return.
     */
    public function test_omdb_api_stays_free_of_the_unused_null_logger_import(): void
    {
        $src = self::readSource(__DIR__ . '/../../src/OmdbApi.php');
        $this->assertStringNotContainsString('use Psr\Log\NullLogger;', $src);
    }

    // -------------------------------------------------------------------------
    // W06 wave [PG-194/PG-195/PG-197]: event-loop TLS law, backstop warning,
    // instance-aware redaction
    // -------------------------------------------------------------------------

    /**
     * [PG-194] Event-loop TLS law: under the Swoole adapter the vendored/host
     * async http-client's TLS reads stall after the handshake, so an https
     * dispatch must take the bounded blocking-curl transport INSTEAD of the
     * async client — the shape every server-side HTTP client already honors.
     */
    public function test_swoole_loop_reroutes_https_dispatch_to_the_blocking_curl_transport(): void
    {
        $api = new OmdbApi('key', true, 0);
        $client = new OmdbFakeHttpClient();
        $this->injectClient($api, $client);

        $curlUrl = null;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$curlUrl): array {
            $curlUrl = $url;

            return ['body' => '{"Response":"True","Title":"Inception"}', 'error' => ''];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $result = $api->getByImdbId('tt1375666');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertIsArray($result);
        $this->assertSame('Inception', $result['Title']);
        $this->assertNotNull($curlUrl, 'the blocking transport must have run');
        $this->assertStringContainsString('i=tt1375666', (string) $curlUrl);
        $this->assertNull($client->lastUrl, 'the async transport must stay untouched under Swoole');
    }

    /**
     * [PG-194] A leading-backslash FQCN names the same Swoole adapter and must
     * still take the blocking transport (OMB-5).
     */
    public function test_leading_backslash_swoole_loop_class_still_reroutes_to_curl(): void
    {
        $api = new OmdbApi('key', true, 0);
        $client = OmdbFakeHttpClient::withBody('{}');
        $this->injectClient($api, $client);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $curlUrl = null;
        $seam->setValue($api, static function (string $url) use (&$curlUrl): array {
            $curlUrl = $url;

            return ['body' => '{"Response":"True","Title":"Inception"}', 'error' => ''];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = '\\Workerman\\Events\\Swoole';
        try {
            $result = $api->getByImdbId('tt1375666');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertIsArray($result);
        $this->assertNotNull($curlUrl, 'leading-backslash class must still reroute');
        $this->assertNull($client->lastUrl);
    }

    /**
     * [phlix-omdb-001] The async arm can only complete when the running event
     * loop pumps the wait spin; an empty (or any non-Fiber) event-loop class
     * must therefore reroute the https dispatch to the bounded blocking cURL
     * transport instead of stranding it behind callbacks that never fire.
     */
    public function test_empty_event_loop_reroutes_https_dispatch_to_the_blocking_curl_transport(): void
    {
        $api = new OmdbApi('key', true, 0);
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception']);
        $this->assertIsString($body);
        $client = OmdbFakeHttpClient::withBody($body);
        $this->injectClient($api, $client);

        $curlUrl = null;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$curlUrl, $body): array {
            $curlUrl = $url;

            return ['body' => $body, 'error' => ''];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = '';
        try {
            $result = $api->getByImdbId('tt1375666');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertIsArray($result);
        $this->assertSame('Inception', $result['Title']);
        $this->assertNotNull($curlUrl, 'an empty event loop must take the bounded cURL arm');
        $this->assertNull($client->lastUrl, 'the async client must never dial behind a non-pumping loop');
    }

    /**
     * [phlix-omdb-010] The SSL posture is a transport gate, not just a TLS
     * context toggle: with verification OFF the response stream is
     * attacker-writable, and the async arm's size cap is only advisory — it
     * fires after the vendored client has already buffered the whole body.
     * A MITM could inflate worker memory without bound before the rejection
     * lands. Only the cURL arm caps mid-stream, so a verify-off dispatch
     * must take cURL on EVERY loop class — even the Fiber loop that is
     * otherwise admitted to the async arm by [phlix-omdb-001].
     */
    public function test_verify_off_dispatch_reroutes_to_curl_even_under_the_fiber_loop(): void
    {
        $api = new OmdbApi('key', false, 0);
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception']);
        $this->assertIsString($body);
        $client = OmdbFakeHttpClient::withBody($body);
        $this->injectClient($api, $client);

        $curlUrl = null;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$curlUrl, $body): array {
            $curlUrl = $url;

            return ['body' => $body, 'error' => ''];
        });

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertIsArray($result);
        $this->assertSame('Inception', $result['Title']);
        $this->assertNotNull($curlUrl, 'a verify-off stream must take the hard-capped cURL arm');
        $this->assertStringContainsString('i=tt1375666', (string) $curlUrl);
        $this->assertNull($client->lastUrl, 'attacker-writable bytes must never reach the async buffer');
    }

    /**
     * [PG-194] The curl arm fallback is BOUNDED and HTTPS-only, and its TLS
     * posture follows the same operator toggle as the async context
     * ([PG-193]) instead of silently re-opening the hole.
     *
     * [S-omdb-012] This was a substr_count tripwire over the source text —
     * it counted occurrences of option strings and proved nothing about
     * their values: changing HTTP_TIMEOUT_SEC, or hardcoding an option off,
     * could leave every assertion green. The scalar options now live in the
     * pure curlOptions() seam and are asserted BY VALUE via reflection, so
     * any drift in a value (not just in a string) reddens this guard. The
     * VERIFY toggle's reach is additionally pinned behaviorally in both
     * directions by
     * test_real_curl_transport_with_verification_on_refuses_the_self_signed_fixture
     * ([phlix-omdb-032]); this value guard is the first line, that is the
     * defense in depth.
     */
    public function test_curl_fallback_pins_https_only_bounded_verification_honoring_options(): void
    {
        $method = new \ReflectionMethod(OmdbApi::class, 'curlOptions');
        $method->setAccessible(true);

        $on = $method->invoke(new OmdbApi('key', true, 0));
        if (!is_array($on)) {
            $this->fail('curlOptions() seam must return an array');
        }

        $this->assertSame(
            [
                CURLOPT_TIMEOUT,
                CURLOPT_CONNECTTIMEOUT,
                CURLOPT_FOLLOWLOCATION,
                CURLOPT_PROTOCOLS,
                CURLOPT_REDIR_PROTOCOLS,
                CURLOPT_SSL_VERIFYPEER,
                CURLOPT_SSL_VERIFYHOST,
                CURLOPT_USERAGENT,
                CURLOPT_SSLVERSION,
            ],
            array_keys($on),
            'the curl arm must carry exactly the bounded/HTTPS-only/TLS/identity option set',
        );
        // [S-omdb-012] literal 10, not the constant: a drift of
        // HTTP_TIMEOUT_SEC must redden this guard, which is the whole point
        // of value-asserting instead of text-counting.
        $this->assertSame(10, $on[CURLOPT_TIMEOUT]);
        $this->assertSame(10, $on[CURLOPT_CONNECTTIMEOUT]);
        $this->assertFalse($on[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(CURLPROTO_HTTPS, $on[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTPS, $on[CURLOPT_REDIR_PROTOCOLS]);
        $this->assertTrue($on[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $on[CURLOPT_SSL_VERIFYHOST]);
        // [S-omdb-012] stated identity + TLS floor, the two new pins.
        $this->assertSame(OmdbApi::USER_AGENT, $on[CURLOPT_USERAGENT]);
        $this->assertSame(CURL_SSLVERSION_TLSv1_2, $on[CURLOPT_SSLVERSION]);

        $off = $method->invoke(new OmdbApi('key', false, 0));
        if (!is_array($off)) {
            $this->fail('curlOptions() seam must return an array');
        }

        $this->assertFalse($off[CURLOPT_SSL_VERIFYPEER], 'the operator opt-out must reach the curl arm');
        $this->assertSame(0, $off[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame(
            CURL_SSLVERSION_TLSv1_2,
            $off[CURLOPT_SSLVERSION],
            'the TLS floor is not part of the opt-out: even verify-off must not negotiate a legacy protocol',
        );

        $src = self::readSource(__DIR__ . '/../../src/OmdbApi.php');
        $this->assertMatchesRegularExpression('/Worker::\$eventLoopClass/', $src);
    }

    /**
     * [S-omdb-012] The User-Agent is assembled from the version constants
     * and must track the plugin.json manifest — the estate's manifest-sync
     * discipline (musicbrainz precedent): the identity can never freeze at
     * a stale version while the manifest moves on.
     */
    public function test_user_agent_version_tracks_plugin_manifest(): void
    {
        $manifest = json_decode((string) file_get_contents(__DIR__ . '/../../plugin.json'), true);
        if (!is_array($manifest)) {
            $this->fail('plugin.json must be valid JSON');
        }

        $version = $manifest['version'] ?? '';
        $this->assertIsString($version, 'plugin.json version must be a string');
        $this->assertNotSame('', $version);

        $this->assertSame(
            $version,
            OmdbApi::PLUGIN_VERSION,
            'PLUGIN_VERSION must track the plugin.json version',
        );
        $this->assertStringContainsString(
            '/' . $version . ' ',
            OmdbApi::USER_AGENT,
            'the canonical UA must self-identify with the manifest version',
        );
    }

    /**
     * [S-omdb-012] The Retry-After capture is substr-capped at header-parse
     * time: a hostile edge cache streaming a 300-character hint can never
     * ride an unbounded string through the transport result and the
     * cooldown context downstream.
     */
    public function test_retry_after_capture_is_capped_at_header_parse_time(): void
    {
        $r = $this->realCurlRoundTrip('throttle-429-longhint');

        $this->assertSame(429, $r['status']);
        $this->assertNotNull($r['retry_after'], 'the hint must still be captured');
        $this->assertSame(128, strlen((string) $r['retry_after']), 'the raw hint is capped to 128 chars');
        $this->assertSame(str_repeat('7', 128), $r['retry_after'], 'the cap keeps the leading bytes');
    }

    /**
     * [PG-195] The poll backstop was the only silent failure class: a wedged
     * transport (callbacks never fire) resolved to null with zero log output.
     * The backstop exit now warns, URL redacted like every other sink.
     * [phlix-omdb-018] The paired seams in fakeDrainingWait() drain the new
     * monotonic deadline instantly; [phlix-omdb-001] the wedged dispatch
     * rides the async arm under the Fiber loop.
     */
    public function test_backstop_timeout_warns_with_redacted_url(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);

        $this->fakeDrainingWait($api);
        $this->injectClient($api, OmdbFakeHttpClient::neverCompletes());

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt0120737'));

        $this->assertNull($result);

        $this->assertCount(1, $logger->records);
        [, $message, $context] = $logger->records[0];
        $this->assertSame('OMDb request timed out: the HTTP transport never responded, so the lookup returned no result; check outbound network access to omdbapi.com', $message);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));
        $this->assertStringContainsString('apikey=' . OmdbApi::MASKED_APIKEY, self::contextString($context, 'url'));
    }

    /**
     * [PG-197] Redaction is instance-aware: a transport diagnostic echoing the
     * bare key value (without the apikey parameter name the pattern mask
     * requires) is scrubbed by the literal-value second pass.
     */
    public function test_bare_key_value_in_a_diagnostic_is_masked_by_the_literal_pass(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->injectFailingClient($api, 'transport diagnostic leaked ' . self::CANARY_KEY . ' without a parameter name');

        $this->dispatchOnFiberLoop($api, fn(): array => $api->search('Batman'));

        $this->assertCount(1, $logger->records);
        [, , $context] = $logger->records[0];
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));
        $this->assertStringContainsString(OmdbApi::MASKED_APIKEY, self::contextString($context, 'error'));
        $this->assertStringContainsString('without a parameter name', self::contextString($context, 'error'));
    }

    /**
     * [OMB-3] imdbRating outside 0..10 is dropped to null.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('outOfRangeImdbProvider')]
    public function test_imdb_rating_out_of_range_is_null(string $raw): void
    {
        $this->assertNull(OmdbApi::extractRatings(['imdbRating' => $raw])['imdb']);
    }

    /** @return array<string, array{string}> */
    public static function outOfRangeImdbProvider(): array
    {
        return ['above' => ['10.5'], 'huge' => ['99999'], 'negative' => ['-1'], 'exp' => ['1e3']];
    }

    public function test_imdb_rating_bounds_are_inclusive(): void
    {
        $this->assertSame(0.0, OmdbApi::extractRatings(['imdbRating' => '0'])['imdb']);
        $this->assertSame(10.0, OmdbApi::extractRatings(['imdbRating' => '10.0'])['imdb']);
    }

    public function test_rotten_tomatoes_out_of_range_is_null(): void
    {
        $r = OmdbApi::extractRatings(['Ratings' => [['Source' => 'Rotten Tomatoes', 'Value' => '250%']]]);
        $this->assertNull($r['rotten_tomatoes']);
        $r = OmdbApi::extractRatings(['Ratings' => [['Source' => 'Rotten Tomatoes', 'Value' => '100%']]]);
        $this->assertSame(10.0, $r['rotten_tomatoes']);
    }

    public function test_metascore_out_of_range_is_null(): void
    {
        $r = OmdbApi::extractRatings(['Ratings' => [['Source' => 'Metacritic', 'Value' => '500/100']]]);
        $this->assertNull($r['metascore']);
        $r = OmdbApi::extractRatings(['Ratings' => [['Source' => 'Metacritic', 'Value' => '100/100']]]);
        $this->assertSame(10.0, $r['metascore']);
    }
    /**
     * [OMDB-S4] Drive the REAL performCurlRequest (XFERINFO + WRITE callbacks)
     * against a one-shot local TLS server instead of the curlTransport seam.
     *
     * [phlix-omdb-032] The TLS posture is a parameter, not a constant: the
     * legacy legs keep driving the verifier-OFF object (the fixture's cert is
     * self-signed, so only that posture completes the handshake), while the
     * verifier-ON leg below asserts exactly the opposite outcome.
     *
     * @param bool $useSslVerification TLS posture the constructed object carries
     *
     * @return array{body: string, error: string, status: int, retry_after: ?string}
     */
    private function realCurlRoundTrip(string $mode, bool $useSslVerification = false): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $this->assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            $this->fail('csr generation must succeed for the TLS fixture');
        }
        $crt = openssl_csr_sign($csr, null, $key, 1);
        $this->assertNotFalse($crt);
        openssl_x509_export($crt, $certPem);
        openssl_pkey_export($key, $keyPem);
        $pem = tempnam(sys_get_temp_dir(), 'omdbtls');
        file_put_contents($pem, $certPem . $keyPem);

        $proc = proc_open(
            [PHP_BINARY, __DIR__ . '/Support/OmdbTlsFixtureServer.php', $pem, $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($proc);
        try {
            $port = (int) trim((string) fgets($pipes[1]));
            $this->assertGreaterThan(0, $port, 'fixture server must report its port');

            $api = new OmdbApi('key', $useSslVerification, 0);
            $m = new \ReflectionMethod(OmdbApi::class, 'performCurlRequest');
            $m->setAccessible(true);

            /** @var array{body: string, error: string, status: int, retry_after: ?string} $r */
            $r = $m->invoke($api, 'https://127.0.0.1:' . $port . '/?i=tt1');

            return $r;
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_terminate($proc);
            proc_close($proc);
            @unlink($pem);
        }
    }

    public function test_real_curl_transport_returns_a_small_body(): void
    {
        $r = $this->realCurlRoundTrip('ok');
        $this->assertSame('', $r['error']);
        $this->assertSame('{"Response":"True","Title":"Inception"}', $r['body']);
        // [S-omdb-02] The transport reports the status now; a plain 200 with
        // no Retry-After header reads as 200 / null.
        $this->assertSame(200, $r['status']);
        $this->assertNull($r['retry_after']);
    }

    public function test_real_curl_transport_aborts_on_declared_oversize_via_xferinfo(): void
    {
        $r = $this->realCurlRoundTrip('declared-oversize');
        $this->assertSame('', $r['body']);
        $this->assertSame('OMDb response exceeds size cap', $r['error']);
    }

    public function test_real_curl_transport_aborts_undeclared_oversize_via_write_callback(): void
    {
        $r = $this->realCurlRoundTrip('chunked-oversize');
        $this->assertSame('', $r['body']);
        $this->assertSame('OMDb response exceeds size cap', $r['error']);
    }

    /**
     * [phlix-omdb-020] The async arm's empty-body path used to resolve to a
     * silent null — zero log output on a 2xx that carries no JSON at all,
     * breaking the repo's own [PG-195] anomalies-must-announce law. It now
     * logs exactly one warning per empty-body response, URL redacted like
     * every other sink; the caller-visible shape (null) is unchanged.
     */
    public function test_empty_body_announces_one_redacted_warning_on_the_async_arm(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->injectClient($api, OmdbFakeHttpClient::withBody(''));

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));
        $this->assertNull($result, 'the empty body must still resolve to null');

        $this->assertCount(1, $logger->records, 'exactly one warning per empty-body response');
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertSame('OMDb returned an empty response body', $message);
        $this->assertSame(200, $context['status']);
        $this->assertStringContainsString('apikey=' . OmdbApi::MASKED_APIKEY, self::contextString($context, 'url'));
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));
    }

    /**
     * [phlix-omdb-020] The blocking cURL arm (the [PG-194] Swoole reroute)
     * had the identical silent null — its comment even declared the silence
     * intentional. It announces once per empty-body response through the
     * same redacted sink. [S-omdb-02] finalized the result shape to
     * {body, error, status?, retry_after?}: a transport that reports a code
     * logs it exactly like the async arm (symmetry), while a legacy
     * status-less seam still announces — without a 'status' key. Both
     * directions pinned on purpose.
     */
    public function test_empty_body_announces_one_redacted_warning_on_the_curl_arm(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => ['body' => '', 'error' => '', 'status' => 204]);

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'), 'the empty body must still resolve to null');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertCount(1, $logger->records, 'exactly one warning per empty-body response');
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertSame('OMDb returned an empty response body', $message);
        $this->assertStringContainsString('apikey=' . OmdbApi::MASKED_APIKEY, self::contextString($context, 'url'));
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));
        $this->assertSame(204, $context['status'], 'a status-carrying seam logs the code, async-arm style');

        // Backward-compat direction: a legacy seam closure without the key
        // keeps announcing, with no status fabricated into the context.
        $legacyLogger = new OmdbCapturingLogger();
        $legacyApi = new OmdbApi(self::CANARY_KEY, true, 0, $legacyLogger);
        $seam->setValue($legacyApi, static fn(string $url): array => ['body' => '', 'error' => '']);
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($legacyApi->getByImdbId('tt1375666'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertCount(1, $legacyLogger->records);
        $legacyContext = $legacyLogger->records[0][2];
        $this->assertSame('OMDb returned an empty response body', $legacyLogger->records[0][1]);
        $this->assertArrayNotHasKey('status', $legacyContext, 'no status may be invented for a status-less seam');
    }

    // ---------------------------------------------------------------
    // [phlix-omdb-001/018] Fiber-only async law + honest wait bound (S-omdb-01)
    // ---------------------------------------------------------------

    /**
     * [phlix-omdb-001] The reroute law is Fiber-only, not Swoole-only: the
     * plain Select loop is a usleep-style loop that never pumps the wait
     * spin, so an https dispatch under it must reroute to the bounded cURL
     * arm exactly like the empty loop does. Convicts the old Swoole-only law.
     */
    public function test_plain_select_loop_reroutes_https_dispatch_to_the_blocking_curl_transport(): void
    {
        $api = new OmdbApi('key', true, 0);
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception']);
        $this->assertIsString($body);
        $client = OmdbFakeHttpClient::withBody($body);
        $this->injectClient($api, $client);

        $curlUrl = null;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$curlUrl, $body): array {
            $curlUrl = $url;

            return ['body' => $body, 'error' => ''];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Select';
        try {
            $result = $api->getByImdbId('tt1375666');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertIsArray($result);
        $this->assertSame('Inception', $result['Title']);
        $this->assertNotNull($curlUrl, 'the plain Select loop must take the bounded cURL arm');
        $this->assertNull($client->lastUrl, 'the async client must never dial behind a non-pumping loop');
    }

    /**
     * [phlix-omdb-001] The one admitted loop: under the Fiber (Revolt-backed)
     * event loop the async transport stays on the wire and the blocking cURL
     * seam must never run — the law is Fiber-only in both directions.
     */
    public function test_fiber_loop_takes_the_async_transport_and_never_curl(): void
    {
        $api = new OmdbApi('key', true, 0);
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception']);
        $this->assertIsString($body);
        $this->injectClient($api, OmdbFakeHttpClient::withBody($body));

        $curlCalled = false;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$curlCalled): array {
            $curlCalled = true;

            return ['body' => '', 'error' => 'must not run'];
        });

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertIsArray($result);
        $this->assertSame('Inception', $result['Title']);
        $this->assertFalse($curlCalled, 'curl must not run under the Fiber loop the async arm completes on');
    }

    /**
     * [phlix-omdb-036] Reflection pair for the sleep-legality arm: the SAME
     * Fiber loop and the SAME verify-on posture take opposite transports on
     * opposite workerman generations. Declaring the sleep unavailable (the
     * mismatched install the finding describes — a Fiber-labelled loop whose
     * Timer has no sleep()) must reroute to the bounded cURL arm, because
     * every wait tick would fall through the seam to raw usleep and never
     * pump; declaring it available must keep the async arm. The pair is what
     * proves arm 3 is INDEPENDENT of arm 1: the loop class string alone no
     * longer admits anything.
     */
    public function test_sleep_legality_arm_gates_the_fiber_loop_in_both_directions(): void
    {
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception']);
        $this->assertIsString($body);
        $transport = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $transport->setAccessible(true);
        $original = \Workerman\Worker::$eventLoopClass;

        // Leg 1: Fiber loop, no cooperative sleep -> the blocking cURL arm.
        $sleepless = new OmdbApi('key', true, 0);
        $sleeplessClient = OmdbFakeHttpClient::withBody($body);
        $this->injectClient($sleepless, $sleeplessClient);
        $curlUrl = null;
        $transport->setValue($sleepless, static function (string $url) use (&$curlUrl, $body): array {
            $curlUrl = $url;

            return ['body' => $body, 'error' => ''];
        });

        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Fiber';
        $this->declareCooperativeSleep($sleepless, false);
        try {
            $slept = $sleepless->getByImdbId('tt1375666');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertIsArray($slept);
        $this->assertNotNull(
            $curlUrl,
            'a Fiber-labelled loop whose Timer cannot sleep must take the bounded cURL arm'
        );
        $this->assertNull(
            $sleeplessClient->lastUrl,
            'the async client must never dial behind a wait that cannot yield'
        );

        // Leg 2: the same loop with a cooperative sleep -> async arm, cURL untouched.
        $yielding = new OmdbApi('key', true, 0);
        $yieldingClient = OmdbFakeHttpClient::withBody($body);
        $this->injectClient($yielding, $yieldingClient);
        $curlRan = false;
        $transport->setValue($yielding, static function (string $url) use (&$curlRan): array {
            $curlRan = true;

            return ['body' => '', 'error' => 'must not run'];
        });

        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Fiber';
        $this->declareCooperativeSleep($yielding, true);
        try {
            $async = $yielding->getByImdbId('tt0111161');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertIsArray($async);
        $this->assertFalse($curlRan, 'with a cooperative sleep the Fiber loop keeps the async arm');
        $this->assertNotNull($yieldingClient->lastUrl, 'the async client must dial once the tick can yield');
    }

    /**
     * [phlix-omdb-036] The probe seam defaults to the real reflection, never
     * to a permissive constant: on this repo's LOCK generation (workerman v4,
     * whose Timer has no sleep) a fresh instance must report the cooperative
     * sleep as unavailable. That is the honest baseline the tests above
     * override — if the default ever flipped to true, every Fiber-loop test
     * would be asserting an async arm this package set cannot run.
     */
    public function test_cooperative_sleep_probe_defaults_to_the_loaded_generation(): void
    {
        $api = new OmdbApi('key', true, 0);

        $probe = new \ReflectionProperty(OmdbApi::class, 'cooperativeSleepAvailable');
        $probe->setAccessible(true);
        $default = $probe->getValue($api);
        $this->assertInstanceOf(\Closure::class, $default);
        $observed = $default();
        $this->assertIsBool($observed);

        $this->assertSame(
            method_exists(\Workerman\Timer::class, 'sleep'),
            $observed,
            'the probe must mirror the loaded workerman generation, not a fixed answer'
        );
        $this->assertFalse(
            $observed,
            'this repo locks workerman v4, whose Timer carries no sleep() — the arm must be live here'
        );
    }

    /**
     * [phlix-omdb-014] The widened contract has to be stated where a
     * contributor reads it, and the false mirror claim has to stay dead. The
     * shipped predicate is a strict SUPERSET of the host helper
     * `EventLoopTls::requiresBlockingCurl()` (which asks only https and
     * Swoole), not a restatement of it, and the README must say turning
     * verification off changes the transport and not only the trust — the
     * host registry row (server docs/BLOCKING_IO_EXCEPTIONS.md, Exception 10)
     * still carries the stale Swoole-only mirror wording and can only be
     * fixed by a server lane, so this pin is what keeps the plugin honest.
     */
    public function test_widened_reroute_contract_is_documented_and_the_mirror_claim_is_dead(): void
    {
        $src = self::readSource(__DIR__ . '/../../src/OmdbApi.php');
        $readme = self::readSource(__DIR__ . '/../../README.md');

        $this->assertStringContainsString('THE WIDENED CONTRACT', $src, 'the predicate must state its own contract');
        $this->assertStringContainsString(
            'NOT a string-compare mirror',
            $src,
            'the mirror claim is corrected in the negative'
        );
        $this->assertStringContainsString('strict superset', $src, 'the relation to the host helper must be named');
        $this->assertStringContainsString(
            'EventLoopTls::requiresBlockingCurl()',
            $src,
            'the superseded host helper must be cited'
        );
        $this->assertStringContainsString(
            'Select, Ev, Event, Swow',
            $src,
            'the other non-pumping loops must stay costed'
        );
        $this->assertStringNotContainsString(
            'is a string-compare mirror',
            $src,
            'the false mirror claim must not return'
        );
        $this->assertStringContainsString(
            'disabling verification also routes every lookup through the bounded blocking cURL transport',
            $readme,
            'the README TLS bullet must disclose the transport consequence [phlix-omdb-059]'
        );
    }

    /**
     * [phlix-omdb-001] The comparison is normalization-tolerant: a leading
     * backslash on the Fiber class name still names the admitted loop and
     * keeps the dispatch on the async arm.
     */
    public function test_leading_backslash_fiber_loop_still_takes_the_async_transport(): void
    {
        $api = new OmdbApi('key', true, 0);
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception']);
        $this->assertIsString($body);
        $client = OmdbFakeHttpClient::withBody($body);
        $this->injectClient($api, $client);

        $curlCalled = false;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$curlCalled): array {
            $curlCalled = true;

            return ['body' => '', 'error' => 'must not run'];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = '\\Workerman\\Events\\Fiber';
        $this->declareCooperativeSleep($api, true);
        try {
            $result = $api->getByImdbId('tt1375666');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertIsArray($result);
        $this->assertFalse($curlCalled, 'normalized Fiber class name must stay on the async arm');
        $this->assertNotNull($client->lastUrl, 'the async client must have dialed the request');
    }

    /**
     * [phlix-omdb-018] The wait bound is wall-clock honest: when every tick
     * arrives late, the deadline is enforced by the monotonic clock, not by
     * a nominal 0.01s-per-tick count. With a fake clock advancing 2.75s per
     * tick, the 11s deadline must trip within a handful of ticks — the old
     * counter-based loop would still grind through ~1,100 of them.
     */
    public function test_wait_loop_stops_at_the_deadline_regardless_of_tick_slowness(): void
    {
        $api = new OmdbApi('key', true, 0);
        $ticks = 0;
        $now = 0.0;

        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $sleep->setValue($api, function (float $seconds) use (&$ticks, &$now): void {
            $ticks++;
            $now += 2.75;
        });

        $clock = new \ReflectionProperty(OmdbApi::class, 'waitClock');
        $clock->setAccessible(true);
        $clock->setValue($api, function () use (&$now): float {
            return $now;
        });

        $this->injectClient($api, OmdbFakeHttpClient::neverCompletes());

        $result = $this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666'));

        $this->assertNull($result);
        $this->assertLessThanOrEqual(5, $ticks, 'the deadline must stop the loop on clock, not tick count');
    }

    /**
     * [phlix-omdb-018] The production default of the wait clock is a real
     * monotonic float-seconds source: successive reads never go backwards.
     * (Pins the wiring, not hrtime itself — the seam must exist and resolve
     * to a Closure returning non-decreasing floats.)
     */
    public function test_default_wait_clock_is_a_monotonic_float(): void
    {
        $api = new OmdbApi('key', true, 0);
        $clock = new \ReflectionProperty(OmdbApi::class, 'waitClock');
        $clock->setAccessible(true);
        $seam = $clock->getValue($api);
        $this->assertInstanceOf(\Closure::class, $seam);

        $first = $seam();
        $second = $seam();

        $this->assertIsFloat($first);
        $this->assertIsFloat($second);
        $this->assertGreaterThanOrEqual($first, $second);
    }

    /**
     * [phlix-omdb-028] The dedup memo makes one id cost one upstream dispatch
     * inside its window — the stand-in for a disabled replay cache, so a
     * ttl=0 client cannot double-burn quota on back-to-back reads.
     */
    public function test_dedup_makes_two_lookups_cost_one_upstream_fetch(): void
    {
        $calls = 0;
        $fetcher = static function (string $url) use (&$calls): array {
            $calls++;

            return ['Response' => 'True', 'Title' => 'Inception'];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);
        $this->neutralizeRateLimitSleep($api);

        $first = $api->getByImdbId('tt1375666');
        $second = $api->getByImdbId('tt1375666');

        $this->assertIsArray($first);
        $this->assertSame($first, $second);
        $this->assertSame(1, $calls);

        $dedup = (new \ReflectionProperty(OmdbApi::class, 'dedup'))->getValue($api);
        $this->assertIsArray($dedup);
        $this->assertCount(1, $dedup);

        $entry = $dedup['tt1375666'] ?? null;
        $this->assertIsArray($entry);
        $data = $entry['data'] ?? null;
        $this->assertIsArray($data);
        $this->assertSame('Inception', $data['Title']);

        $this->assertSame([], (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($api));
    }

    /**
     * [phlix-omdb-028] The memo is a window, not a permanent cache: once the
     * stamp is older than the window, the id dispatches again.
     */
    public function test_dedup_window_expiry_forces_a_refetch(): void
    {
        $calls = 0;
        $fetcher = static function (string $url) use (&$calls): array {
            $calls++;

            return ['Response' => 'True', 'Title' => 'Inception'];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);
        $this->neutralizeRateLimitSleep($api);

        $first = $api->getByImdbId('tt1375666');
        $this->assertIsArray($first);
        $this->assertSame(1, $calls);

        $now = (new \ReflectionMethod(OmdbApi::class, 'clock'))->invoke($api);
        $this->assertIsFloat($now);
        (new \ReflectionProperty(OmdbApi::class, 'dedup'))->setValue($api, [
            'tt1375666' => [
                'at' => $now - 1000.0,
                'data' => ['Response' => 'True', 'Title' => 'Inception'],
            ],
        ]);

        $refetch = $api->getByImdbId('tt1375666');
        $this->assertIsArray($refetch);
        $this->assertSame(2, $calls);
    }

    /**
     * [phlix-omdb-028] Only validated successes are memoized. A rejected
     * lookup (Response False to null) must never shield the next call — the
     * repaired-key path [M-OMDB-11] reaches upstream once the [phlix-omdb-009]
     * auth window has expired (the window's expiry path, not the memo, is
     * what gates the refetch now; the window is armed exactly because the
     * rejection itself remains memo-free).
     */
    public function test_dedup_never_memoizes_a_rejected_lookup(): void
    {
        $calls = 0;
        $fetcher = static function (string $url) use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                return ['Response' => 'False', 'Error' => 'Invalid API key.'];
            }

            return ['Response' => 'True', 'Title' => 'Inception'];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);
        $this->neutralizeRateLimitSleep($api);

        $rejected = $api->getByImdbId('tt1375666');
        $this->assertNull($rejected);

        $dedupAfterRejection = (new \ReflectionProperty(OmdbApi::class, 'dedup'))->getValue($api);
        $this->assertIsArray($dedupAfterRejection);
        $this->assertCount(0, $dedupAfterRejection, 'a rejection must never occupy a memo slot');

        $until = new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil');
        $until->setAccessible(true);
        $this->assertGreaterThan(time(), $until->getValue($api), 'the auth family armed its short window');
        // [S-omdb-006] Expiry rides the monotonic authority, not a wall rewrite.
        $this->expireCooldownWindow($api);

        $second = $api->getByImdbId('tt1375666');
        $this->assertIsArray($second);
        $this->assertSame('Inception', $second['Title']);
        $this->assertSame(2, $calls);

        $dedup = (new \ReflectionProperty(OmdbApi::class, 'dedup'))->getValue($api);
        $this->assertIsArray($dedup);
        $this->assertCount(1, $dedup);
        $entry = $dedup['tt1375666'] ?? null;
        $this->assertIsArray($entry);
        $data = $entry['data'] ?? null;
        $this->assertIsArray($data);
        $this->assertSame('Inception', $data['Title']);
    }

    /**
     * [phlix-omdb-007] The dedupe ledger holds the replay cache's per-entry
     * byte cap: an envelope serializing past MAX_CACHE_ENTRY_BYTES is never
     * memoized. The response law is untouched — the body still reaches the
     * caller — and the next read of the same id simply redispatches, which is
     * the quota cost the cap accepts in exchange for bounded residency
     * (32 x 64 KiB, not 32 x the 4 MiB transport body cap). The cap is read
     * from the class by reflection and the fixture sized from it, so the law
     * is pinned without a live 4 MiB body.
     */
    public function test_dedup_memo_skips_an_envelope_past_the_byte_cap(): void
    {
        $cap = (new \ReflectionClass(OmdbApi::class))->getConstant('MAX_CACHE_ENTRY_BYTES');
        if (!is_int($cap) || $cap < 1024) {
            $this->fail('MAX_CACHE_ENTRY_BYTES seam must be an int >= 1024');
        }

        $big = str_repeat('x', $cap + 1024);
        $calls = 0;
        $fetcher = static function (string $url) use (&$calls, $big): array {
            $calls++;

            return ['Response' => 'True', 'Title' => 'Inception', 'Plot' => $big];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);
        $this->neutralizeRateLimitSleep($api);

        $first = $api->getByImdbId('tt1375666');
        $this->assertIsArray($first);
        $this->assertSame($big, $first['Plot'], 'the oversized body must still reach the caller');

        $dedup = (new \ReflectionProperty(OmdbApi::class, 'dedup'))->getValue($api);
        $this->assertIsArray($dedup);
        $this->assertCount(0, $dedup, 'an envelope past the byte cap must never occupy a memo slot');

        $second = $api->getByImdbId('tt1375666');
        $this->assertIsArray($second);
        $this->assertSame(2, $calls, 'with no memo the second read must redispatch');

        // Control: a within-cap envelope memoizes exactly as before, so the
        // refusal is the byte cap and not the shape of the body.
        $smallCalls = 0;
        $small = new OmdbApi('key', true, 0, null, static function (string $url) use (&$smallCalls): array {
            $smallCalls++;

            return ['Response' => 'True', 'Title' => 'Inception'];
        });
        $this->neutralizeRateLimitSleep($small);

        $this->assertIsArray($small->getByImdbId('tt1375666'));
        $this->assertIsArray($small->getByImdbId('tt1375666'));
        $this->assertSame(1, $smallCalls, 'a within-cap envelope must still be memoized');
        $smallDedup = (new \ReflectionProperty(OmdbApi::class, 'dedup'))->getValue($small);
        $this->assertIsArray($smallDedup);
        $this->assertCount(1, $smallDedup);
    }

    /**
     * [phlix-omdb-041] Admission pre-rejects on the RAW body length before
     * serialize() is ever paid: this fixture's JSON is over the ceiling while
     * its serialized form is comfortably under it (every `"` escapes to two
     * bytes on the wire, one in the memo), so only the raw check can refuse
     * it. The entry is denied the cache and still returned to the caller.
     */
    public function test_admission_pre_rejects_an_oversized_raw_body_before_serialize(): void
    {
        $cap = (new \ReflectionClass(OmdbApi::class))->getConstant('MAX_CACHE_ENTRY_BYTES');
        if (!is_int($cap) || $cap < 1024) {
            $this->fail('MAX_CACHE_ENTRY_BYTES seam must be an int >= 1024');
        }

        $payload = str_repeat('"', intdiv($cap, 2) + 512);
        $body = json_encode(['Response' => 'True', 'Title' => 'Inception', 'Plot' => $payload]);
        $this->assertIsString($body);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true);
        $this->assertIsArray($decoded);
        if (strlen($body) <= $cap || strlen(serialize($decoded)) > $cap) {
            $this->fail('fixture must be raw-oversized with a within-cap serialized form');
        }

        // Verify-off routes the dispatch to the hard-capped cURL arm on every
        // loop class ([phlix-omdb-010]), which is the arm that carries the raw
        // byte length into admission.
        $api = new OmdbApi('key', false, 3600);
        $this->neutralizeRateLimitSleep($api);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => ['body' => $body, 'error' => '']);

        $result = $api->getByImdbId('tt1375666');
        $this->assertIsArray($result);
        $this->assertSame($payload, $result['Plot'], 'a pre-rejected body must still reach the caller');

        $cache = (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($api);
        $this->assertIsArray($cache);
        $this->assertCount(0, $cache, 'a raw body past the ceiling must be refused admission');
    }

    /**
     * [phlix-omdb-041] The serialized-size check STAYS as the borderline
     * arbiter: this envelope's raw JSON sits under the ceiling while its
     * serialized form sits over it (a flat list of one-char strings costs
     * four bytes per element on the wire and nine in the memo), so the raw
     * pre-reject passes and the serialize check must be the one that refuses.
     */
    public function test_admission_keeps_the_serialized_check_as_the_borderline_arbiter(): void
    {
        $cap = (new \ReflectionClass(OmdbApi::class))->getConstant('MAX_CACHE_ENTRY_BYTES');
        if (!is_int($cap) || $cap < 1024) {
            $this->fail('MAX_CACHE_ENTRY_BYTES seam must be an int >= 1024');
        }

        $body = json_encode([
            'Response' => 'True',
            'Title' => 'Inception',
            'Bits' => array_fill(0, 10000, 'x'),
        ]);
        $this->assertIsString($body);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body, true);
        $this->assertIsArray($decoded);
        if (strlen($body) > $cap || strlen(serialize($decoded)) <= $cap) {
            $this->fail('fixture must be raw-within-cap with an oversized serialized form');
        }

        $api = new OmdbApi('key', false, 3600);
        $this->neutralizeRateLimitSleep($api);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => ['body' => $body, 'error' => '']);

        $result = $api->getByImdbId('tt1375666');
        $this->assertIsArray($result);
        $this->assertSame('Inception', $result['Title']);

        $cache = (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($api);
        $this->assertIsArray($cache);
        $this->assertCount(0, $cache, 'a serialized form past the ceiling must still be refused');
    }

    // ---------------------------------------------------------------
    // [phlix-omdb-003/004] Transport-side status classification, both
    // arms (S-omdb-02): the cURL arm refuses 3xx, both arms arm the key
    // cooldown from >=429/403 codes alone (Retry-After honoured within the
    // daily bound), and neutral statuses keep flowing the envelope laws.
    // ---------------------------------------------------------------

    /**
     * [phlix-omdb-004] The async arm's redirect kill-out must apply on the
     * blocking cURL arm too: a 302 carrying a perfectly valid JSON envelope
     * is refused, announced through the redacted HTTP-error sink, cached
     * nothing, and re-dispatched on the next call (no poisoned slot).
     */
    public function test_curl_arm_refuses_a_302_with_a_valid_json_body_and_caches_nothing(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);
        $this->neutralizeRateLimitSleep($api);

        $calls = 0;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$calls): array {
            $calls++;

            return ['body' => '{"Response":"True","Title":"Inception"}', 'error' => '', 'status' => 302];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'), 'a refused redirect resolves to null');
            $this->assertNull($api->getByImdbId('tt1375666'), 'the refusal must not be cached as anything');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertSame(2, $calls, 'nothing may be cached for a refused 3xx — the second call redispatches');
        $cache = (new \ReflectionProperty(OmdbApi::class, 'cache'))->getValue($api);
        $this->assertIsArray($cache);
        $this->assertCount(0, $cache);

        $this->assertCount(2, $logger->records);
        foreach ($logger->records as $record) {
            [$level, $message, $context] = $record;
            $this->assertSame('warning', $level);
            $this->assertSame('OMDb HTTP error', $message);
            $this->assertStringContainsString('OMDb redirect refused (HTTP 302)', self::contextString($context, 'error'));
            $this->assertStringContainsString('apikey=' . OmdbApi::MASKED_APIKEY, self::contextString($context, 'url'));
            $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));
        }
    }

    /**
     * [phlix-omdb-003] A rate-limit HTML wall (no JSON marker anywhere) used
     * to land as a silent decode failure; the cURL arm now classifies 429 by
     * code alone: cooldown armed on the daily fallback (the arm [S-omdb-005]
     * reserves for 429 and the daily envelope family), exactly one warning,
     * null to the caller.
     */
    public function test_curl_arm_arms_the_cooldown_from_a_429_html_body_without_any_marker(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => ['body' => '<html>rate limited</html>', 'error' => '', 'status' => 429]);

        // [omdb-046] $base before the arm; midnight recomputed from it.
        $base = time();

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertTrue($api->isOverLimitCoolingDown(), 'a transport-side 429 arms the cooldown with no JSON marker');

        $this->assertCount(1, $logger->records, 'exactly one announcement, not a silent null and not a JsonException sink');
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('OMDb throttled the API key (HTTP 429)', $message);
        $this->assertSame(429, $context['status']);
        $this->assertArrayNotHasKey('retry_after_seconds', $context, 'no header means the daily fallback arm');
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);
        $this->assertSame(
            intdiv($base + self::UTC_DAY_SECONDS, self::UTC_DAY_SECONDS) * self::UTC_DAY_SECONDS,
            $until,
            'the fallback arm expires at the next UTC midnight exactly'
        );
    }

    /**
     * [phlix-omdb-003] Retry-After delta-seconds are honoured within the
     * daily bound: a 30s hint arms now+~30s, not the whole day. (503 — also
     * >=429 territory — rides the same classification.)
     */
    public function test_curl_arm_honors_a_retry_after_delta_seconds_hint(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => [
            'body' => '',
            'error' => '',
            'status' => 503,
            'retry_after' => '30',
        ]);

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);
        // Bounded, not midnight-aligned: the delta arm is [28,32]s out.
        $this->assertGreaterThanOrEqual(time() + 28, $until);
        $this->assertLessThanOrEqual(time() + 32, $until);

        $this->assertCount(1, $logger->records);
        $this->assertSame(30, $logger->records[0][2]['retry_after_seconds']);
    }

    /**
     * [phlix-omdb-003] A silly Retry-After can never strand the key past one
     * full UTC day: 999999999 clamps to the daily bound.
     */
    public function test_curl_arm_clamps_an_absurd_retry_after_to_the_daily_bound(): void
    {
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, null);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => [
            'body' => '',
            'error' => '',
            'status' => 429,
            'retry_after' => '999999999',
        ]);

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);
        $this->assertGreaterThanOrEqual(time() + 86398, $until);
        $this->assertLessThanOrEqual(time() + 86401, $until);
    }

    /**
     * [phlix-omdb-003] HTTP-date Retry-After values parse too: the delta to
     * the stamped future instant arms, within the usual one-tick slack.
     */
    public function test_curl_arm_parses_an_http_date_retry_after(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);
        $deadline = time() + 45;

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => [
            'body' => '',
            'error' => '',
            'status' => 429,
            'retry_after' => gmdate('D, d M Y H:i:s', $deadline) . ' GMT',
        ]);

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);
        $this->assertGreaterThanOrEqual($deadline - 2, $until);
        $this->assertLessThanOrEqual($deadline + 2, $until);
        $this->assertCount(1, $logger->records);
        $recorded = $logger->records[0][2]['retry_after_seconds'];
        $this->assertIsInt($recorded);
        $this->assertGreaterThanOrEqual(43, $recorded);
        $this->assertLessThanOrEqual(47, $recorded);
    }

    /**
     * [phlix-omdb-003] The async arm joins the classification: a 429 whose
     * body is an HTML wall arms the cooldown from the code (Retry-After
     * honoured), announces once, and the cooldown gate suppresses the very
     * next call before any wire dispatch.
     */
    public function test_async_arm_arms_the_cooldown_from_a_429_status_alone(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);
        $client = OmdbFakeHttpClient::withBody('<html>daily quota, slow down</html>', 429, '45');
        $this->injectClient($api, $client);
        $this->neutralizeRateLimitSleep($api);

        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));
        $this->assertTrue($api->isOverLimitCoolingDown(), 'status alone arms the async arm too');

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);
        $this->assertGreaterThanOrEqual(time() + 43, $until);
        $this->assertLessThanOrEqual(time() + 47, $until);

        // Second call: suppressed by the cooldown gate — nothing reaches the client.
        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));
        $this->assertCount(1, $client->wireUrls, 'the cooldown suppresses the retry storm at the gate');

        $this->assertCount(2, $logger->records);
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('OMDb throttled the API key (HTTP 429)', $message);
        $this->assertSame(429, $context['status']);
        $this->assertSame(45, $context['retry_after_seconds']);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));
        $this->assertSame('info', $logger->records[1][0]);
        $this->assertStringContainsString('suppressed', $logger->records[1][1]);
    }

    /**
     * [S-omdb-005] 403 joins the throttle class (key-state refusals in
     * OMDb's shape) but NOT the day-reset arm: async arm, no header, the
     * bounded 300 s window the auth/burst idiom uses, single redacted
     * warning with the 403 family wording. (Supersedes the
     * [phlix-omdb-003] midnight fallback for this family — a refusal says
     * nothing about the day allowance.)
     */
    public function test_async_arm_arms_the_bounded_window_from_a_403_status(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);
        $this->injectClient($api, OmdbFakeHttpClient::withBody('<html>Forbidden</html>', 403));

        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));
        $this->assertTrue($api->isOverLimitCoolingDown());

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);
        $this->assertGreaterThanOrEqual(time() + 298, $until, 'a no-hint 403 arms the bounded window, not midnight');
        $this->assertLessThanOrEqual(time() + 302, $until);

        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('OMDb refused the API key (HTTP 403)', $logger->records[0][1]);
        $this->assertSame(403, $logger->records[0][2]['status']);
        $this->assertSame('status-403', $logger->records[0][2]['family']);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($logger->records));
    }

    /**
     * [S-omdb-005] The per-family fallback dataset on the blocking arm:
     * every no-hint throttle status arms ITS family window — 429 the day
     * reset (midnight-aligned, the [phlix-omdb-003] arm it keeps), 403 and
     * the upstream bucket the bounded 300 s (the AUTH_COOLDOWN_SEC idiom) —
     * with family-distinguishable wording, exactly one warning, and the
     * family tag riding the log context. 451 rides the bucket: the >=429
     * membership law stays byte-identical, only the fallback arm splits.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('throttleFallbackFamilyProvider')]
    public function test_curl_arm_arms_the_family_fallback_per_status(int $status, bool $dayArm, string $wording): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => [
            'body' => '<html>edge wall</html>',
            'error' => '',
            'status' => $status,
        ]);

        // [omdb-046] $base before the arm: the dayArm row's expected
        // midnight is recomputed from it — no live-clock GT comparison that
        // can straddle the UTC boundary second.
        $base = time();

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);

        if ($dayArm === true) {
            $this->assertSame(
                intdiv($base + self::UTC_DAY_SECONDS, self::UTC_DAY_SECONDS) * self::UTC_DAY_SECONDS,
                $until,
                'only 429 keeps the next-UTC-midnight fallback'
            );
        } else {
            $this->assertGreaterThan(time(), $until, 'every throttle family arms a live window');
            $this->assertGreaterThanOrEqual(time() + 298, $until, 'the bounded fallback is the 300 s window');
            $this->assertLessThanOrEqual(time() + 302, $until);
        }

        $this->assertCount(1, $logger->records, 'exactly one family warning per breach');
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString($wording, $message);
        $this->assertSame($status, $context['status']);
        $this->assertArrayHasKey('family', $context, 'the family tag rides the log');
        $this->assertArrayNotHasKey('retry_after_seconds', $context, 'no hint means the family fallback');
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));
    }

    /** @return array<string, array{int, bool, string}> */
    public static function throttleFallbackFamilyProvider(): array
    {
        return [
            '403 refusal' => [403, false, 'OMDb refused the API key (HTTP 403)'],
            '429 rate limit' => [429, true, 'OMDb throttled the API key (HTTP 429)'],
            '500 server error' => [500, false, 'OMDb upstream answered HTTP 500'],
            '502 bad gateway' => [502, false, 'OMDb upstream answered HTTP 502'],
            '503 unavailable' => [503, false, 'OMDb upstream answered HTTP 503'],
            '504 gateway timeout' => [504, false, 'OMDb upstream answered HTTP 504'],
            '451 edge code rides the bucket' => [451, false, 'OMDb upstream answered HTTP 451'],
        ];
    }

    /**
     * [omdb-045] The three Retry-After reject arms, pinned through the seam.
     * A past HTTP-date and a garbage value parse to null and fall through to
     * the 429 day-reset arm — the exact next-UTC-midnight instant, recomputed
     * from a captured base per the [omdb-046] discipline. The literal '0' is
     * NOT a reject: it parses as a real hint and arms "until now" — a
     * zero-length window that releases the gate on the spot (subtle, and
     * until now unpinned by any test).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('retryAfterRejectArmProvider')]
    public function test_curl_arm_pins_the_retry_after_reject_arms(string $retryAfter, bool $armsMidnight): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => [
            'body' => '<html>edge wall</html>',
            'error' => '',
            'status' => 429,
            'retry_after' => $retryAfter,
        ]);

        $base = time();
        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertIsInt($until);

        $this->assertCount(1, $logger->records, 'exactly one family warning per breach');
        [$level, $message, $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertStringContainsString('OMDb throttled the API key (HTTP 429)', $message);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($context));

        if ($armsMidnight === true) {
            $this->assertSame(
                intdiv($base + self::UTC_DAY_SECONDS, self::UTC_DAY_SECONDS) * self::UTC_DAY_SECONDS,
                $until,
                'a rejected hint falls through to the 429 next-UTC-midnight arm'
            );
            $this->assertArrayNotHasKey('retry_after_seconds', $context, 'a rejected hint never rides the log');
            $this->assertTrue($api->isOverLimitCoolingDown(), 'the day arm keeps the gate shut');
        } else {
            // '0' arms $until = the arm's own instant: pinned between the
            // captured base and the assert-time clock, so the window is
            // exactly zero and the gate is already open.
            $this->assertGreaterThanOrEqual($base, $until, 'the zero hint arms at the dispatch instant');
            $this->assertLessThanOrEqual(time(), $until, "the '0' hint arms until-now, never into the future");
            $this->assertFalse($api->isOverLimitCoolingDown(), "the '0' hint releases the cooldown immediately");
            $this->assertSame(0, $context['retry_after_seconds'], 'the parsed zero hint rides the log');
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function retryAfterRejectArmProvider(): array
    {
        return [
            'past HTTP-date falls to midnight' => [gmdate('D, d M Y H:i:s', time() - 120) . ' GMT', true],
            "literal '0' arms until-now" => ['0', false],
            'garbage falls to midnight' => ['not-a-date', true],
        ];
    }

    /**
     * [S-omdb-005] The hint is parsed for ALL 5xx, not only 429: a 500
     * carrying Retry-After: 20 arms now+~20 (the hint beats the family
     * fallback) with the upstream wording and the hint seconds riding the
     * context exactly as they do on 429.
     */
    public function test_curl_arm_honors_a_retry_after_hint_on_a_500(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static fn(string $url): array => [
            'body' => '',
            'error' => '',
            'status' => 500,
            'retry_after' => '20',
        ]);

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertGreaterThanOrEqual(time() + 18, $until, 'the hint beats the bounded family fallback');
        $this->assertLessThanOrEqual(time() + 22, $until);

        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('OMDb upstream answered HTTP 500', $logger->records[0][1]);
        $this->assertSame(20, $logger->records[0][2]['retry_after_seconds']);
        $this->assertSame('status-5xx', $logger->records[0][2]['family']);
    }

    /**
     * [S-omdb-005] The third consecutive transport failure (connect/TLS/DNS
     * class — the error arm, never a status refusal) arms a short bounded
     * cooldown through the same single store, and the very next dispatch is
     * suppressed at the gate before the transport is dialed. The first two
     * failures keep their old shape: one warning, null, no cooldown.
     */
    public function test_three_consecutive_transport_failures_arm_a_short_cooldown(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->neutralizeRateLimitSleep($api);

        $calls = 0;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$calls): array {
            $calls++;

            return ['body' => '', 'error' => 'connect to www.omdbapi.com:443 failed', 'status' => 0];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt1375666'));
            $this->assertFalse($api->isOverLimitCoolingDown(), 'one failure is network weather, not a cooldown');
            $this->assertNull($api->getByImdbId('tt1375666'));
            $this->assertFalse($api->isOverLimitCoolingDown(), 'two still ride the old warning-and-null path');
            $this->assertNull($api->getByImdbId('tt1375666'));
            $this->assertTrue($api->isOverLimitCoolingDown(), 'the third arms the failure cooldown');
            $this->assertNull($api->getByImdbId('tt1375666'), 'the fourth is suppressed at the gate');
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertSame(3, $calls, 'the cooldown stops the retry storm before the transport');

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertGreaterThanOrEqual(time() + 58, $until, 'the failure window is short and bounded');
        $this->assertLessThanOrEqual(time() + 62, $until);

        // Three error warnings, then the cooldown warning, then the suppression info.
        $this->assertCount(5, $logger->records);
        $this->assertSame('OMDb HTTP error', $logger->records[0][1]);
        $this->assertSame('warning', $logger->records[3][0]);
        $this->assertStringContainsString('transport unreachable', $logger->records[3][1]);
        $this->assertStringContainsString('short bounded cooldown armed', $logger->records[3][1]);
        $this->assertArrayHasKey('cooldown_seconds', $logger->records[3][2]);
        $this->assertSame('info', $logger->records[4][0]);
        $this->assertStringContainsString('suppressed', $logger->records[4][1]);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($logger->records));
    }

    /**
     * [S-omdb-005] The counter counts CONSECUTIVE failures: two failures, an
     * arriving response (any status — a 404 proves the route is alive), then
     * two more failures never reach the threshold: no cooldown ever arms and
     * every dispatch still reaches the transport.
     */
    public function test_an_arriving_response_resets_the_transport_failure_run(): void
    {
        $api = new OmdbApi(self::CANARY_KEY, true, 0, null);
        $this->neutralizeRateLimitSleep($api);

        $script = ['fail', 'fail', 'answer', 'fail', 'fail'];
        $calls = 0;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$calls, $script): array {
            $mode = $script[$calls++];

            return $mode === 'fail'
                ? ['body' => '', 'error' => 'SSL connect error', 'status' => 0]
                : ['body' => '{"Response":"False","Error":"Movie not found."}', 'error' => '', 'status' => 404];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            for ($i = 0; $i < 5; $i++) {
                $this->assertNull($api->getByImdbId('tt1375666'));
                $this->assertFalse(
                    $api->isOverLimitCoolingDown(),
                    'the broken run stays under the threshold (dispatch ' . ($i + 1) . ')',
                );
            }
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertSame(5, $calls, 'nothing was ever suppressed — the run never reached the threshold');
    }

    /**
     * [S-omdb-005] The async arm counts the same class: its error callback
     * (the shape a connect/TLS/DNS failure takes) arms the short cooldown on
     * the third consecutive failure, and the gate suppresses the fourth
     * before the wire.
     */
    public function test_async_arm_counts_consecutive_transport_failures(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 0, $logger);
        $this->neutralizeRateLimitSleep($api);
        $client = new OmdbFakeHttpClient();
        $this->injectClient($api, $client);

        for ($i = 0; $i < 3; $i++) {
            $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));
        }

        $this->assertTrue(
            $api->isOverLimitCoolingDown(),
            'three inline connection-refused errors arm the failure cooldown',
        );

        $until = (new \ReflectionProperty(OmdbApi::class, 'overLimitCooldownUntil'))->getValue($api);
        $this->assertGreaterThanOrEqual(time() + 58, $until);
        $this->assertLessThanOrEqual(time() + 62, $until);

        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));
        $this->assertCount(3, $client->wireUrls, 'the fourth never reaches the wire');

        $this->assertCount(5, $logger->records);
        $this->assertStringContainsString('transport unreachable', $logger->records[3][1]);
        $this->assertSame('info', $logger->records[4][0]);
        $this->assertStringNotContainsString(self::CANARY_KEY, serialize($logger->records));
    }

    /**
     * [S-omdb-005 fix r1] The redirect-cap refusal is a LIVE-route event on
     * the async arm even though it arrives through the error callback: the
     * vendored client's guardMax() throws after the 3xx answered, so the
     * run must break there exactly as it does on the sync arm. Two connect
     * errors, a redirect refusal, two more connect errors never reach the
     * threshold — without the reset the third error would arm a cooldown
     * announced as an unreachable endpoint.
     */
    public function test_async_redirect_cap_refusal_breaks_the_transport_failure_run(): void
    {
        $api = new OmdbApi(self::CANARY_KEY, true, 0, null);
        $this->neutralizeRateLimitSleep($api);

        $refused = new OmdbFakeHttpClient();
        $redirected = OmdbFakeHttpClient::redirectingTo('http://evil.example/steal');

        $this->injectClient($api, $refused);
        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));
        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));

        $this->injectClient($api, $redirected);
        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));
        $this->assertFalse($api->isOverLimitCoolingDown(), 'the guardMax refusal is not a connect failure');

        $this->injectClient($api, $refused);
        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));
        $this->assertNull($this->dispatchOnFiberLoop($api, fn(): ?array => $api->getByImdbId('tt1375666')));

        $this->assertFalse(
            $api->isOverLimitCoolingDown(),
            'the run restarted at the refusal — two after it stay under the threshold',
        );
    }

    /**
     * [S-omdb-005 fix r1] The sync arm counts the connect class only: an
     * oversize abort carries a response status (the route answered), so it
     * breaks the run like its async twin instead of counting toward the
     * cooldown. Three oversize aborts alone never arm, and they reset a
     * pending run of two connect failures.
     */
    public function test_sync_oversize_abort_breaks_the_transport_failure_run(): void
    {
        $api = new OmdbApi(self::CANARY_KEY, true, 0, null);
        $this->neutralizeRateLimitSleep($api);

        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);

        $script = ['fail', 'fail', 'oversize', 'oversize', 'oversize', 'fail', 'fail'];
        $calls = 0;
        $seam->setValue($api, static function (string $url) use (&$calls, $script): array {
            switch ($script[$calls++]) {
                case 'oversize':
                    return ['body' => '', 'error' => 'OMDb response exceeds size cap', 'status' => 200];

                default:
                    return ['body' => '', 'error' => 'connect to www.omdbapi.com:443 failed', 'status' => 0];
            }
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            foreach ($script as $i => $mode) {
                $this->assertNull($api->getByImdbId('tt1375666'));
                $this->assertFalse(
                    $api->isOverLimitCoolingDown(),
                    'a live-route refusal (' . $mode . ') never counts: dispatch ' . ($i + 1),
                );
            }
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertSame(count($script), $calls, 'nothing was ever suppressed at the gate');
    }

    /**
     * No over-blocking: a 404 carrying a per-title not-found envelope keeps
     * flowing the pre-existing admission law on this transport — null to
     * the caller (shielded from False envelopes exactly like the async arm),
     * silently cached as the negative it is, no cooldown, no announcement,
     * and the replay is served from cache. 4xx in the throttle class
     * (403/>=429) arms; plain not-founds must not.
     */
    public function test_curl_arm_still_admits_a_404_not_found_envelope(): void
    {
        $logger = new OmdbCapturingLogger();
        $api = new OmdbApi(self::CANARY_KEY, true, 3600, $logger);
        $this->neutralizeRateLimitSleep($api);

        $calls = 0;
        $seam = new \ReflectionProperty(OmdbApi::class, 'curlTransport');
        $seam->setAccessible(true);
        $seam->setValue($api, static function (string $url) use (&$calls): array {
            $calls++;

            return [
                'body' => '{"Response":"False","Error":"Title not found."}',
                'error' => '',
                'status' => 404,
            ];
        });

        $original = \Workerman\Worker::$eventLoopClass;
        \Workerman\Worker::$eventLoopClass = 'Workerman\\Events\\Swoole';
        try {
            $this->assertNull($api->getByImdbId('tt0000000'));
            $this->assertNull($api->getByImdbId('tt0000000'));
        } finally {
            \Workerman\Worker::$eventLoopClass = $original;
        }

        $this->assertFalse($api->isOverLimitCoolingDown(), 'a not-found must never arm the cooldown');
        $this->assertSame(1, $calls, 'the per-title negative still caches — the replay is served from cache');
        $this->assertCount(0, $logger->records, 'and still stays silent');
    }

    /**
     * The real transport (not the seam) reports code + Retry-After: an HTTPS
     * 429 with a lower-case retry-after header surfaces through
     * performCurlRequest's own CURLINFO/HEADERFUNCTION capture.
     */
    public function test_real_curl_transport_captures_status_and_retry_after(): void
    {
        $r = $this->realCurlRoundTrip('throttle-429');
        $this->assertSame('', $r['error']);
        $this->assertSame(429, $r['status']);
        $this->assertSame('30', $r['retry_after']);
        $this->assertStringContainsString('Too Many Requests', $r['body']);
    }

    /**
     * And a real 302: FOLLOWLOCATION stays off, so the transport reports the
     * redirect code AND body verbatim — the classifier is the refusing
     * layer, never the fetcher (pinned in the seam tests above).
     */
    public function test_real_curl_transport_captures_a_redirect_status_without_following(): void
    {
        $r = $this->realCurlRoundTrip('redirect-302');
        $this->assertSame('', $r['error']);
        $this->assertSame(302, $r['status']);
        $this->assertStringContainsString('"Title":"Inception"', $r['body']);
    }

    /**
     * [phlix-omdb-032] TLS-verify=ON behavioral leg: the verifier-ON object
     * driven through the REAL cURL arm must be REFUSED at the handshake by
     * the self-signed fixture. The toggle's reach into performCurlRequest's
     * option array is what this pins — the value guard on curlOptions()
     * above (test_curl_fallback_pins_https_only_bounded_verification_honoring_options,
     * [S-omdb-012]) states the wiring, but it is no longer the sole
     * evidence: a wiring regression that hardcodes the
     * verification options off (or otherwise drops the toggle from the
     * cURL arm) lets this handshake complete and reddens this test while
     * every verifier-OFF leg stays green.
     *
     * Each round trip spawns its own fixture + fresh self-signed cert, so
     * the off-posture control below proves the rejection is the VERIFIER's
     * doing — a dead fixture could not satisfy both halves.
     */
    public function test_real_curl_transport_with_verification_on_refuses_the_self_signed_fixture(): void
    {
        $rejected = $this->realCurlRoundTrip('ok', true);

        $this->assertSame('', $rejected['body'], 'a refused handshake must never deliver body bytes');
        $this->assertNotSame('', $rejected['error'], 'the verifier-ON posture must surface the handshake refusal');
        $this->assertMatchesRegularExpression(
            '/certificate/i',
            $rejected['error'],
            'the refusal must be the TLS verification verdict (self-signed certificate), not a transport accident'
        );
        $this->assertSame(0, $rejected['status'], 'no HTTP status exists for a handshake that never completed');
        $this->assertNull($rejected['retry_after']);

        $accepted = $this->realCurlRoundTrip('ok', false);
        $this->assertSame('', $accepted['error'], 'control: the same fixture answers the verifier-OFF object');
        $this->assertSame(200, $accepted['status']);
        $this->assertSame('{"Response":"True","Title":"Inception"}', $accepted['body']);
    }

    // -------------------------------------------------------------------------
    // [phlix-omdb-004] atomic: reserve-before-yield pacer + real sleep coverage
    // -------------------------------------------------------------------------

    /**
     * [phlix-omdb-004] The pacer reserves the slot and publishes the horizon
     * BEFORE yielding. With a scripted horizon (the previous dispatch's slot
     * 0.15 s ahead of now — elapsed 0.1 s < interval) the capturing
     * $timerSleep seam must see first a sleep of ~= interval minus elapsed,
     * then — re-entered at the same instant, behind the freshly published
     * horizon — a second sleep a full interval longer. Once the scripted
     * word is in the past (elapsed >= interval) the seam must not be driven
     * again. The captures are the evidence: deleting the seam call reddens
     * this, and a stamp-after-sleep pacer reddens the second capture.
     */
    public function test_pacer_sleeps_to_the_reserved_slot_and_skips_past_horizons(): void
    {
        $api = new OmdbApi('key', true, 0);

        /** @var array<int, float> $slept */
        $slept = [];
        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $sleep->setValue($api, static function (float $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });

        $word = new \ReflectionProperty(OmdbApi::class, 'lastRequestTimestamp');
        $word->setAccessible(true);

        $clock = new \ReflectionMethod(OmdbApi::class, 'clock');
        $clock->setAccessible(true);

        $pacer = new \ReflectionMethod(OmdbApi::class, 'enforceRateLimit');
        $pacer->setAccessible(true);

        $now = $clock->invoke($api);
        if (!is_float($now)) {
            $this->fail('clock() seam must return a float');
        }
        $word->setValue($api, $now + 0.15);

        $pacer->invoke($api);
        $this->assertCount(1, $slept, 'a caller inside the reserved horizon must sleep');
        $this->assertEqualsWithDelta(0.15, $slept[0], 0.01, 'first sleep ~= interval minus elapsed');

        $pacer->invoke($api);
        $this->assertCount(2, $slept, 'an entrant behind the published horizon must sleep too');
        $this->assertEqualsWithDelta(0.40, $slept[1], 0.02, 'the second reserve stacks a full interval');

        $this->assertGreaterThan(
            $now + 0.64,
            $word->getValue($api),
            'each entry moves the horizon synchronously, before any sleep'
        );

        $late = $clock->invoke($api);
        if (!is_float($late)) {
            $this->fail('clock() seam must return a float');
        }
        $word->setValue($api, $late - 1.0);
        $pacer->invoke($api);
        $this->assertCount(2, $slept, 'past the horizon (elapsed >= interval) there must be no sleep');
    }

    /**
     * [phlix-omdb-004] Interleaved dispatch through the jsonFetcher seam: a
     * second httpGetJson enters the pacer while the first is still in
     * flight — the shape two concurrent fibers produce — and must not
     * dispatch before the first call's reserved slot has passed. The seam
     * stamps its own entry instant; the DEFAULT $timerSleep (real usleep on
     * the v4 lock generation, never neutralized here) does the waiting, so
     * the recorded gap is honest wall time. The 0.01 s slack covers the
     * microsecond drift between the pacer's clock() read and the fetcher's
     * entry stamp — the constant itself is pinned at exactly 0.25 by
     * test_rate_limit_interval_is_025_seconds.
     */
    public function test_interleaved_dispatches_stay_the_floor_apart(): void
    {
        /** @var array<int, float> $dispatched */
        $dispatched = [];

        /** @var (\Closure(): void)|null $reentry */
        $reentry = null;

        $fetcher = function (string $url) use (&$dispatched, &$reentry): array {
            $dispatched[] = hrtime(true) / 1_000_000_000.0;
            if (count($dispatched) === 1 && $reentry !== null) {
                $reentry();
            }

            return ['Response' => 'True', 'Title' => 'Inception'];
        };

        $api = new OmdbApi('key', true, 0, null, $fetcher);
        $reentry = static function () use ($api): void {
            $api->getByImdbId('tt0111161');
        };

        $this->assertIsArray($api->getByImdbId('tt1375666'));

        $this->assertCount(2, $dispatched, 'both dispatches must have left');
        $gap = $dispatched[1] - $dispatched[0];
        $this->assertGreaterThanOrEqual(0.24, $gap, 'the interleaved dispatch must wait out the reserved slot');
    }

    // -------------------------------------------------------------------------
    // [phlix-omdb-011] single-flight per cache key (S-omdb-008)
    // -------------------------------------------------------------------------

    /**
     * [phlix-omdb-011] Drive a set of fibers round-robin to completion and
     * return their results keyed in start order. A fiber that suspends —
     * the scripted in-flight yield behind the transport seam, or a waiter
     * tick through $timerSleep — is resumed on the next pass. The guard
     * bounds the drive so a wedged single-flight spin reddens the test
     * instead of hanging the suite.
     *
     * @param array<int, \Fiber<mixed, mixed, mixed, mixed>> $fibers
     * @return array<int, mixed>
     */
    private function driveSingleFlightFibers(array $fibers): array
    {
        foreach ($fibers as $fiber) {
            if ($fiber->isStarted() === false) {
                $fiber->start();
            }
        }

        $returns = [];
        $guard = 0;
        while (count($returns) < count($fibers)) {
            foreach ($fibers as $i => $fiber) {
                if (array_key_exists($i, $returns)) {
                    continue;
                }

                if ($fiber->isTerminated()) {
                    $returns[$i] = $fiber->getReturn();
                    continue;
                }

                // A fiber that terminates DURING this resume is collected
                // on the next outer pass — no second isTerminated() check
                // here (the type state narrowed by the check above would
                // make it look dead code to the analyzer).
                $fiber->resume();
            }

            if (++$guard > 10000) {
                $this->fail('fiber drive loop wedged — a single-flight waiter never woke');
            }
        }

        return $returns;
    }

    /**
     * [phlix-omdb-011] A concurrent-miss burst on ONE id dispatches
     * upstream exactly once: the leader suspends inside the transport seam
     * (the shape a real in-flight await produces), two sibling fibers
     * enter behind it and must join the in-flight slot rather than burn
     * quota on duplicates. The dispatch count is the evidence — assert 1,
     * not 3 — and every joiner receives the leader's validated outcome.
     * The registry slot retires with the publish.
     */
    public function test_concurrent_misses_on_one_id_dispatch_upstream_exactly_once(): void
    {
        $calls = 0;
        $fetcher = static function (string $url) use (&$calls): array {
            $calls++;
            \Fiber::suspend(); // script the in-flight window

            return ['Response' => 'True', 'Title' => 'Inception'];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);

        // Waiter ticks yield through the shared sleep seam, exactly as the
        // cooperative Timer::sleep does on a v5 host.
        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $sleep->setValue($api, static function (float $seconds): void {
            \Fiber::suspend();
        });

        $fibers = [];
        for ($n = 0; $n < 3; $n++) {
            $fibers[] = new \Fiber(static fn(): ?array => $api->getByImdbId('tt1375666'));
        }

        $returns = $this->driveSingleFlightFibers($fibers);

        $this->assertSame(1, $calls, 'a concurrent-miss burst on one id must dispatch upstream exactly once');

        $first = $returns[0];
        if (!is_array($first)) {
            $this->fail('the leader must return the validated envelope');
        }
        $this->assertSame('Inception', $first['Title']);
        foreach ($returns as $joined) {
            $this->assertSame($first, $joined, 'every joiner must receive the leader outcome verbatim');
        }

        $inflight = (new \ReflectionProperty(OmdbApi::class, 'inflight'))->getValue($api);
        $this->assertIsArray($inflight);
        $this->assertCount(0, $inflight, 'the single-flight slot must retire when the leader publishes');
    }

    /**
     * [phlix-omdb-011] Distinct ids still fan out: single-flight is per
     * key, so two concurrent misses on two ids produce two upstream
     * dispatches — each id its own leader, each leader its own pacer slot.
     */
    public function test_concurrent_misses_on_distinct_ids_still_fan_out(): void
    {
        $calls = 0;
        /** @var array<int, string> $seen */
        $seen = [];
        $fetcher = static function (string $url) use (&$calls, &$seen): array {
            $calls++;
            $seen[] = $url;
            \Fiber::suspend(); // script the in-flight window

            return ['Response' => 'True', 'Title' => 'Movie ' . $calls];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);

        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $sleep->setValue($api, static function (float $seconds): void {
            \Fiber::suspend();
        });

        $fibers = [
            new \Fiber(static fn(): ?array => $api->getByImdbId('tt1375666')),
            new \Fiber(static fn(): ?array => $api->getByImdbId('tt0111161')),
        ];

        $returns = $this->driveSingleFlightFibers($fibers);

        $this->assertSame(2, $calls, 'distinct ids must each dispatch, not join one slot');
        $this->assertCount(2, $seen);
        $this->assertNotSame($seen[0], $seen[1], 'the two leaders must carry different query urls');

        $first = $returns[0];
        $second = $returns[1];
        if (!is_array($first) || !is_array($second)) {
            $this->fail('both leaders must return their validated envelopes');
        }
        $this->assertSame('Movie 1', $first['Title']);
        $this->assertSame('Movie 2', $second['Title']);
    }

    /**
     * [phlix-omdb-011] A REJECTED leader outcome is shared with joiners
     * (they get null, one dispatch for the whole burst) but never occupies
     * a memo slot, and the registry slot retires on the rejection too — a
     * later call must be free to refetch, same [phlix-omdb-028] repaired-
     * key law that outranks the quota saving.
     */
    public function test_single_flight_shares_a_rejected_outcome_and_retires_the_slot(): void
    {
        $calls = 0;
        $fetcher = static function (string $url) use (&$calls): array {
            $calls++;
            \Fiber::suspend(); // script the in-flight window

            return ['Response' => 'False'];
        };
        $api = new OmdbApi('key', true, 0, null, $fetcher);

        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $sleep->setValue($api, static function (float $seconds): void {
            \Fiber::suspend();
        });

        $fibers = [];
        for ($n = 0; $n < 2; $n++) {
            $fibers[] = new \Fiber(static fn(): ?array => $api->getByImdbId('tt1375666'));
        }

        $returns = $this->driveSingleFlightFibers($fibers);

        $this->assertSame(1, $calls, 'the rejection burst must still cost exactly one dispatch');
        $this->assertNull($returns[0], 'a rejected leader answers itself with null');
        $this->assertNull($returns[1], 'a joiner must receive the rejected outcome, not hang or refetch');

        $inflight = (new \ReflectionProperty(OmdbApi::class, 'inflight'))->getValue($api);
        $this->assertIsArray($inflight);
        $this->assertCount(0, $inflight, 'a rejection must retire the slot, never strand a dead one');

        $dedup = (new \ReflectionProperty(OmdbApi::class, 'dedup'))->getValue($api);
        $this->assertIsArray($dedup);
        $this->assertCount(0, $dedup, 'a rejected lookup must never occupy a memo slot');

        // And the next call is free to refetch through the same registry.
        $refetch = new \Fiber(static fn(): ?array => $api->getByImdbId('tt1375666'));
        $this->driveSingleFlightFibers([$refetch]);
        $this->assertSame(2, $calls, 'a rejection must not shield the next attempt');
    }

    /**
     * [phlix-omdb-011] The join spin is bounded by the same wall as the
     * transport wait: with a scripted leader that never publishes, the
     * waiter must give up at the deadline and answer null instead of
     * hanging. The fake wait clock advances with each neutralized tick, so
     * the bound drains deterministically without an 11-second wall.
     */
    public function test_single_flight_waiter_gives_up_at_the_deadline(): void
    {
        $api = new OmdbApi('key', true, 0);

        $handle = new \ArrayObject(['done' => false, 'data' => null]);
        $inflight = new \ReflectionProperty(OmdbApi::class, 'inflight');
        $inflight->setAccessible(true);
        $inflight->setValue($api, ['tt1375666' => $handle]);

        $now = 0.0;
        $sleep = new \ReflectionProperty(OmdbApi::class, 'timerSleep');
        $sleep->setAccessible(true);
        $sleep->setValue($api, static function (float $seconds) use (&$now): void {
            $now += $seconds;
        });

        $clock = new \ReflectionProperty(OmdbApi::class, 'waitClock');
        $clock->setAccessible(true);
        // A regular closure, not an arrow fn: the fake clock must read
        // $now BY REFERENCE so each sleep tick actually advances it —
        // `fn(): float => $now` binds by value and wedges the spin.
        $clock->setValue($api, function () use (&$now): float {
            return $now;
        });

        $result = $api->getByImdbId('tt1375666');

        $this->assertNull($result, 'a waiter must not hang on a leader that never publishes');
        $this->assertGreaterThanOrEqual(10.0, $now, 'the join must have burned the advertised wait bound');
    }
}
