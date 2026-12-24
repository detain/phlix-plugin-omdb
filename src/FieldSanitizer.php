<?php

/**
 * Shared upstream-field sanitization choke for OMDb payloads.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\Omdb;

/**
 * The single sanitize law for every upstream string this plugin emits.
 *
 * [S-omdb-007, omdb-008] Hoisted out of OmdbPlugin so the search() parse
 * boundary (OmdbApi) and the getDetails() map (OmdbPlugin) share ONE choke
 * instead of two drifting copies: the detail path sanitized every field
 * while the search path handed hostile JSON straight to the host. This is
 * the "shared sanitize choke" S-omdb-027 widens next — it edits the pattern
 * HERE and both consumers move together. That is the point of the trait.
 */
trait FieldSanitizer
{
    /**
     * [phlix-omdb-011] Hard byte cap for every textField() output. Genuine
     * OMDb payloads are kilobytes at most (a full plot, a long awards
     * rollup); a hostile or proxied body pushing megabyte strings toward
     * host persistence/UI can only ever be junk, so the value is truncated
     * to this bound after control sanitisation. The API transport already
     * caps whole responses; this caps one decoded field even when the rest
     * of the envelope looked sane.
     */
    private const MAX_FIELD_BYTES = 16384;

    /**
     * [phlix-omdb-011] Bytes textField() strips from upstream values:
     * every C0 control except the newline family we keep (\t, \n, \r),
     * DEL (0x7F), and the C1 range (U+0080-U+009F) in its canonical UTF-8
     * encoding (\xC2\x80-\x9F). The two byte classes never collide with
     * well-formed multi-byte sequences — C0/DEL bytes are impossible inside
     * valid UTF-8 and \xC2[\x80-\x9F] matches only whole C1 characters — so
     * the pass is byte-level safe and tolerates already-malformed input
     * without corrupting it further.
     */
    private const CONTROL_BYTE_PATTERN = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\xC2[\x80-\x9F]/';

    /**
     * Sanitize one OMDb text field for emission.
     *
     * OMDb signals "no value" with the literal string 'N/A'; shape-junk
     * (array/int/bool/null from a proxied or hostile body) is equally
     * unusable. Only genuine, non-sentinel strings pass; everything else
     * maps to '' so the host resolver never persists 'N/A' as data.
     * The getImages() Poster gate uses the same sentinel idiom.
     *
     * [OMB-13] The sentinel match is trimmed and case-folded (' N/A',
     * 'n/a', "N/A\n" all count), but it is whole-value equality only: a
     * genuine string that merely contains 'n/a' ('Drama, N/A', 'N/A.')
     * passes through byte-identical, untrimmed.
     *
     * [phlix-omdb-011] Before the sentinel gate, every value is stripped of
     * C0/C1 control bytes and DEL (tab/newline/carriage-return kept — see
     * CONTROL_BYTE_PATTERN), so a smuggled control cannot shield an 'N/A'
     * from the gate and escape sequences never reach persistence or a UI.
     * After the gate the result is byte-capped at MAX_FIELD_BYTES; a cap
     * landing inside a multi-byte character drops the dangling fragment so
     * the emitted string is never broken UTF-8 (the host json_encodes it).
     *
     * [S-omdb-007] The detail-payload choke. The search-row boundary uses
     * rowField() — the same strip + cap primitives WITHOUT the sentinel
     * gate, because on that boundary the upstream sentinel is honest
     * display data, not a value about to be persisted (see rowField()).
     *
     * @param array<string, mixed> $details
     */
    private static function textField(array $details, string $key): string
    {
        $value = $details[$key] ?? '';
        if (!is_string($value)) {
            return '';
        }

        $stripped = self::stripControlBytes($value);
        if ($stripped === null) {
            // PCRE failure only happens on engine-level error; a field we
            // cannot sanitize is exactly the junk this gate exists to stop.
            return '';
        }

        if (strcasecmp(trim($stripped), 'N/A') === 0) {
            return '';
        }

        return self::capField($stripped);
    }

    /**
     * Sanitize one already-decoded search-row member for the shortlist.
     *
     * [S-omdb-007, omdb-008] The same primitives textField() composes —
     * control-byte strip + MAX_FIELD_BYTES byte cap — deliberately WITHOUT
     * the 'N/A' sentinel gate. On the search boundary year/type are honest
     * upstream display strings ('N/A' means "upstream does not know"; the
     * passthrough law is pinned by
     * OmdbApiTest::test_search_drops_rows_with_na_imdb_id_sentinel), unlike
     * the detail payload where a sentinel must never persist as data. The
     * row's usable-key decision is made by the imdbID format gate, not here.
     *
     * @param mixed $value Raw decoded row member of unknown shape.
     */
    private static function rowField(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $stripped = self::stripControlBytes($value);
        if ($stripped === null) {
            return '';
        }

        return self::capField($stripped);
    }

    /**
     * [phlix-omdb-011] Strip the control-byte classes from one string.
     * Returns null on PCRE engine failure — a value that cannot be
     * sanitized is exactly the junk the choke exists to stop.
     */
    private static function stripControlBytes(string $value): ?string
    {
        $stripped = preg_replace(self::CONTROL_BYTE_PATTERN, '', $value);

        return is_string($stripped) ? $stripped : null;
    }

    /**
     * [phlix-omdb-011] Truncate to MAX_FIELD_BYTES without splitting a
     * UTF-8 sequence. If the cut lands mid-character the whole dangling
     * fragment (lead byte + partial continuations, at most 4 bytes) is
     * dropped; input that was already malformed is left as the control
     * pass found it — the cap only guarantees the bound, not validity.
     */
    private static function capField(string $value): string
    {
        if (strlen($value) <= self::MAX_FIELD_BYTES) {
            return $value;
        }

        $cut = substr($value, 0, self::MAX_FIELD_BYTES);

        $trailing = 0;
        while ($trailing < 3 && (ord($cut[strlen($cut) - 1 - $trailing]) & 0xC0) === 0x80) {
            $trailing++;
        }

        $lead = ord($cut[strlen($cut) - 1 - $trailing]);
        if ($lead >= 0xC2 && $lead <= 0xF4) {
            // Valid lead byte: does it own as many continuations as it needs?
            $sequenceLength = match (true) {
                $lead >= 0xF0 => 4,
                $lead >= 0xE0 => 3,
                default => 2,
            };
            if ($trailing + 1 < $sequenceLength) {
                $cut = substr($cut, 0, strlen($cut) - ($trailing + 1));
            }
        }

        return $cut;
    }
}
