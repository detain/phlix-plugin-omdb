<?php

/**
 * Synchronous-failure stand-in for the Workerman HTTP client.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb\Tests\Support;

use Workerman\Http\Client;

/**
 * Drives OmdbApi's real-HTTP paths without a network.
 *
 * The constructor deliberately skips the parent connection pool (unit tests
 * have no event loop). By default request() invokes the error callback
 * inline, mirroring the connection-error shape httpGetJson() handles. The
 * optional message template may embed the requested URL via the {url} token
 * to model a client exception that leaks the key-bearing URL into its own
 * message.
 *
 * `withBody()` models the SUCCESS arm instead: the response callback fires
 * inline with a real Workerman\Http\Response carrying the canned body and
 * the given status (default 200; an optional Retry-After header rides
 * along), exercising the decode-and-admit path no seam previously covered.
 * The status expression is the transport-side classification pin
 * ([phlix-omdb-003/004], [S-omdb-02]); default 200 keeps every pre-existing
 * pin byte-valid.
 */
final class OmdbFakeHttpClient extends Client
{
    /**
     * The URL the API asked to request, for request-path assertions.
     */
    public ?string $lastUrl = null;

    private ?string $successBody = null;

    private int $successStatus = 200;

    private ?string $successRetryAfter = null;

    /**
     * The options array the API passed to the last request().
     *
     * @var array<string, mixed>
     */
    public array $lastOptions = [];

    /**
     * Every URL this fake "put on the wire" — the first hop plus any
     * redirect target a following generation would have dialed.
     *
     * @var list<string>
     */
    public array $wireUrls = [];

    private ?int $redirectStatus = null;

    private ?string $redirectLocation = null;

    private bool $honorsRedirectCap = true;

    /**
     * A fake whose request() fires NO callback ever — the transport accepted
     * the call but the response never arrives.
     */
    private bool $neverCompletes = false;

    /**
     * [S-omdb-006, omdb-010] Late-response fake: request() records the
     * options and fires nothing; deliverSuccess() fires the recorded
     * success callback when the test says the transport finally answered —
     * after the caller has already abandoned at the wait deadline.
     */
    private bool $deferred = false;

    /**
     * The options of the deferred dispatch, kept so the callbacks can fire
     * late exactly like a live loop would deliver them.
     *
     * @var array<string, mixed>|null
     */
    private ?array $deferredOptions = null;

    public function __construct(private readonly ?string $messageTemplate = null)
    {
    }

    /**
     * Success-arm fake: every request completes inline with this body,
     * delivered under $status (optionally carrying a Retry-After header).
     * Defaults to 200 so pre-existing success pins stay byte-valid.
     */
    public static function withBody(string $body, int $status = 200, ?string $retryAfter = null): self
    {
        $fake = new self();
        $fake->successBody = $body;
        $fake->successStatus = $status;
        $fake->successRetryAfter = $retryAfter;

        return $fake;
    }

    /**
     * Redirect fake: the origin answers `$status` with a Location header.
     * When `$honorsCap` is true it models a generation that obeys
     * allow_redirects.max (refuses via the error arm); when false it models
     * a generation that ignores the key — it follows the redirect on the
     * wire (recorded in $wireUrls) and delivers the 3xx to success.
     */
    public static function redirectingTo(string $location, int $status = 302, bool $honorsCap = true): self
    {
        $fake = new self();
        $fake->redirectStatus = $status;
        $fake->redirectLocation = $location;
        $fake->honorsRedirectCap = $honorsCap;

        return $fake;
    }

    /**
     * Silent-void fake: dispatch is accepted, nothing ever calls back.
     */
    public static function neverCompletes(): self
    {
        $fake = new self();
        $fake->neverCompletes = true;

        return $fake;
    }

    /**
     * [S-omdb-006, omdb-010] Late-response fake: dispatch is accepted and
     * the options are kept, but no callback fires until the test calls
     * {@see deliverSuccess()} — the shape of a response arriving after
     * waitForResponse() abandoned the caller.
     */
    public static function deferring(): self
    {
        $fake = new self();
        $fake->deferred = true;

        return $fake;
    }

    /**
     * [S-omdb-006, omdb-010] Fire the recorded success callback late, with
     * this body/status — the abandoned-then-answered transport.
     */
    public function deliverSuccess(string $body, int $status = 200): void
    {
        $success = $this->deferredOptions['success'] ?? null;
        if (is_callable($success) === false) {
            throw new \LogicException('deliverSuccess() before a deferred request() recorded its options');
        }

        $success(new \Workerman\Http\Response($status, [], $body));
    }

    /**
     * @param string               $url
     * @param array<string, mixed> $options
     *
     * @return void
     */
    public function request($url, $options = [])
    {
        $this->lastUrl = (string) $url;
        $this->lastOptions = $options;
        $this->wireUrls[] = (string) $url;

        if ($this->redirectStatus !== null) {
            $redirects = $options['allow_redirects'] ?? null;
            $max = is_array($redirects) ? ($redirects['max'] ?? 5) : 5;
            if ($this->honorsRedirectCap === true && $max < 1) {
                $error = $options['error'] ?? null;
                if (is_callable($error)) {
                    $error(new \RuntimeException('Too many redirects. will not follow more than 0 redirects'));
                }

                return;
            }

            if ($this->honorsRedirectCap === false) {
                $success = $options['success'] ?? null;
                if (is_callable($success)) {
                    // A generation ignoring the key would follow the Location.
                    $success(new \Workerman\Http\Response($this->redirectStatus, ['Location' => (string) $this->redirectLocation], ''));
                }
            }

            return;
        }

        if ($this->neverCompletes === true) {
            return;
        }

        // [S-omdb-006, omdb-010] Deferring arm: keep the callbacks for a
        // late deliverSuccess() and answer nothing now — the caller's wait
        // spin runs out exactly as it does against neverCompletes(), and
        // the response lands afterwards.
        if ($this->deferred === true) {
            $this->deferredOptions = $options;

            return;
        }

        if ($this->successBody !== null) {
            $success = $options['success'] ?? null;
            if (is_callable($success)) {
                $headers = $this->successRetryAfter !== null
                    ? ['Retry-After' => $this->successRetryAfter]
                    : [];
                $success(new \Workerman\Http\Response($this->successStatus, $headers, $this->successBody));
            }

            return;
        }

        $template = $this->messageTemplate ?? 'Connection refused';
        $message = str_replace('{url}', (string) $url, $template);

        $error = $options['error'] ?? null;
        if (is_callable($error)) {
            $error(new \RuntimeException($message));
        }
    }
}
