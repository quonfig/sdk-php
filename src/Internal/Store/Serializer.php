<?php

declare(strict_types=1);

namespace Quonfig\Internal\Store;

use Quonfig\Internal\Envelope;

/**
 * serialize()/unserialize() of a StoreRecord, restricted to the SDK's own
 * classes so a tampered store file cannot instantiate anything else. The
 * stored form is the pre-indexed envelope (key => Config), so no index is
 * built per request.
 *
 * @internal
 */
final class Serializer
{
    private const ALLOWED = [
        StoreRecord::class,
        FailureRecord::class,
        Envelope\ConfigEnvelope::class,
        Envelope\Config::class,
        Envelope\ConfigIndex::class,
        Envelope\ConfigType::class,
        Envelope\Criterion::class,
        Envelope\Meta::class,
        Envelope\Provided::class,
        Envelope\Rule::class,
        Envelope\Value::class,
        Envelope\ValueType::class,
        Envelope\WeightedEntry::class,
        Envelope\WeightedValues::class,
        \stdClass::class,
    ];

    /**
     * Bumped when the record shape changes, so an old store reads as empty.
     * v2: StoreRecord::$staleWarnedAt removed.
     */
    private const FORMAT = "quonfig-store-v2\n";

    private function __construct() {}

    public static function encode(StoreRecord $record): string
    {
        return self::FORMAT . serialize($record);
    }

    public static function decode(string $data): ?StoreRecord
    {
        if (!str_starts_with($data, self::FORMAT)) {
            return null;
        }
        try {
            $value = @unserialize(substr($data, \strlen(self::FORMAT)), ['allowed_classes' => self::ALLOWED]);
        } catch (\Throwable) {
            return null;
        }

        return $value instanceof StoreRecord ? $value : null;
    }
}
