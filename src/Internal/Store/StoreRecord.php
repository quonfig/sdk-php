<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

use Quonfig\Internal\Envelope\ConfigEnvelope;

/**
 * What the shared snapshot store holds for one SDK key and set of delivery
 * URLs (plan section 1, "Snapshot store"): the snapshot, its per-leg ETags,
 * the generation watermark and the failure state every process on the host
 * shares.
 *
 * @internal
 */
final class StoreRecord
{
    public ?ConfigEnvelope $envelope = null;

    /** @var array<string, string> the last ETag per delivery URL, without userinfo */
    public array $etags = [];

    /** Highest generation installed so far (0 before any, or unversioned). */
    public int $generation = 0;

    /** When delivery last answered 200/304 (any successful fetch). */
    public ?float $fetchedAt = null;

    /** Same as fetchedAt; also set by installs. Exposed by lastSuccessfulRefresh(). */
    public ?float $lastSuccessfulRefresh = null;

    /** "primary", "secondary" or "" (no network install yet). */
    public string $resolvedFrom = '';

    /** 200s the generation guard accepted into this store. */
    public int $installCount = 0;

    /** Set by each `quonfig refresh` run; null in lazy mode. */
    public ?float $refresherHeartbeatAt = null;

    /** The interval (seconds) the refresher said it runs at. */
    public ?float $refresherInterval = null;

    /** When requests took refreshing back from a stale refresher (its WARN). */
    public ?float $refresherStaleWarnedAt = null;

    public ?FailureRecord $failure = null;

    /** When the last staleness WARN was logged. */
    public ?float $staleWarnedAt = null;

    /** When the ERROR for a store that cannot be written was last logged (FallbackStore). */
    public ?float $storeErrorLoggedAt = null;
}
