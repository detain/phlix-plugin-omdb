<?php

/**
 * Dev-only stub of the metadata source interface.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 *
 * @internal Tests only — never autoloaded into production.
 */

declare(strict_types=1);

namespace Phlix\Shared\Metadata;

/**
 * Dev-only stub of the host server's MetadataSourceInterface contract.
 *
 * The METHOD SIGNATURES are the belt's only lockstep promise, but the
 * CONTRACT LAWS below are part of what a contributor pattern-matches on:
 * this is the file an offline IDE and phpstan see. They are ported from the
 * canonical interface in `detain/phlix-shared`; the prose may be trimmed,
 * the law may not be dropped.
 *
 * ## Non-blocking mandate (MUST NOT block / retry synchronously)
 *
 * Implementations must be **non-blocking** in a resident-memory (Workerman)
 * host: any network I/O these methods perform has to be async/cooperative
 * (coroutine + an async HTTP client, or a runtime hook). Do not `sleep()`,
 * issue blocking socket reads, or run a synchronous retry loop on the
 * worker thread — a stall there freezes every connection that worker holds.
 * This plugin's waiver of the mandate is a ratified deviation registered
 * host-side as Exception 10 ("OMDb plugin https lookups routed to blocking
 * cURL"); the waiver's rule text is the host register's, in phlix-server
 * `docs/dev/BLOCKING_IO_EXCEPTIONS.md`, and is deliberately not restated
 * here — read it there before changing the transport.
 *
 * @internal Tests only — never autoloaded into production.
 */
interface MetadataSourceInterface
{
    /**
     * @return non-empty-string
     */
    public function sourceName(): string;

    /**
     * @return list<non-empty-string>
     */
    public function supportedMediaTypes(): array;

    /**
     * @param string              $query   Free-text query
     * @param array<string,mixed> $options Optional hints such as `year`/`language`; unknown keys MUST be ignored.
     * @return list<array{id: non-empty-string, title: string, overview?: string, poster_path?: string}>
     */
    public function search(string $query, array $options = []): array;


    /**
     * Return an empty array when the id is unknown or the lookup fails —
     * never a partially null-filled map (absent keys signal "this source
     * has no value").
     *
     * @param string              $externalId External id from search()
     * @param array<string,mixed> $options    Optional hints such as `language`; unknown keys MUST be ignored.
     * @return array<string, mixed> Detailed metadata, or [] when not found
     */
    public function getDetails(string $externalId, array $options = []): array;


    /**
     * @param string $externalId The external id from search()
     * @return array<string, list<array{url: non-empty-string, width?: int, height?: int}>> Images keyed by type
     */
    public function getImages(string $externalId): array;
}
