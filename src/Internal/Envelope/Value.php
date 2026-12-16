<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

use Quonfig\Internal\GoStrconv;
use Quonfig\Internal\Json;

/**
 * The universal value wrapper, decoded like sdk-go's Value.UnmarshalJSON
 * (config.go). The PHP type of $value depends on $type:
 *   bool -> bool, int -> int, double -> float, string/log_level/duration ->
 *   string, json -> any JSON value ({} kept as stdClass), string_list ->
 *   list<string>, weighted_values -> WeightedValues, provided -> Provided,
 *   anything else -> the normalized JSON.
 * A stored int or double that does not parse keeps its raw text and sets
 * $malformed, so the typed getters can report it (qfg-zvyy).
 *
 * @internal
 */
final class Value
{
    public function __construct(
        /** null for a type this SDK does not know; $typeName has the wire name */
        public readonly ?ValueType $type,
        public readonly string $typeName,
        public readonly mixed $value,
        public readonly bool $confidential = false,
        public readonly bool $malformed = false,
    ) {}

    public static function of(ValueType $type, mixed $value, bool $confidential = false): self
    {
        return new self($type, $type->value, $value, $confidential);
    }

    /**
     * @param mixed $raw a json_decode(..., false) node
     *
     * @throws InvalidEnvelope
     */
    public static function decode(mixed $raw): self
    {
        if (!$raw instanceof \stdClass) {
            throw new InvalidEnvelope('value is not an object');
        }
        $typeName = property_exists($raw, 'type') && \is_string($raw->type) ? $raw->type : '';
        $type = ValueType::tryFrom($typeName);
        $confidential = property_exists($raw, 'confidential') && $raw->confidential === true;
        $v = property_exists($raw, 'value') ? $raw->value : null;
        if ($v === null) {
            return new self($type, $typeName, null, $confidential);
        }

        $malformed = false;
        switch ($type) {
            case ValueType::Bool:
                if (!\is_bool($v)) {
                    throw new InvalidEnvelope('bool value is not a boolean');
                }
                break;
            case ValueType::Int:
                if (\is_string($v)) {
                    // A JSON string, or a number too large for int64 that
                    // JSON_BIGINT_AS_STRING kept as its digits.
                    $parsed = GoStrconv::parseInt($v);
                    if ($parsed === null) {
                        $malformed = true;
                    } else {
                        $v = $parsed;
                    }
                } elseif (\is_float($v)) {
                    // Go reads the number as json.Number; "3.0" or "1e3" is
                    // not an int64, so it is malformed, never truncated.
                    $malformed = true;
                } elseif (!\is_int($v)) {
                    throw new InvalidEnvelope('int value is not a number');
                }
                break;
            case ValueType::Double:
                if (\is_int($v)) {
                    $v = (float) $v;
                } elseif (\is_string($v)) {
                    $parsed = GoStrconv::parseFloat($v);
                    if ($parsed === null) {
                        $malformed = true;
                    } else {
                        $v = $parsed;
                    }
                } elseif (!\is_float($v)) {
                    throw new InvalidEnvelope('double value is not a number');
                }
                break;
            case ValueType::String:
            case ValueType::LogLevel:
            case ValueType::Duration:
                if (!\is_string($v)) {
                    throw new InvalidEnvelope("{$typeName} value is not a string");
                }
                break;
            case ValueType::Json:
                if (\is_string($v)) {
                    throw new InvalidEnvelope('json value must not be a string (legacy stringified form); decode to native JSON');
                }
                $v = Json::normalize($v);
                break;
            case ValueType::Provided:
                if (!$v instanceof \stdClass) {
                    throw new InvalidEnvelope('provided value is not an object');
                }
                $v = new Provided(self::stringField($v, 'source'), self::stringField($v, 'lookup'));
                break;
            case ValueType::StringList:
                if (!\is_array($v)) {
                    throw new InvalidEnvelope('string_list value is not an array');
                }
                foreach ($v as $item) {
                    if (!\is_string($item)) {
                        throw new InvalidEnvelope('string_list value holds a non-string');
                    }
                }
                break;
            case ValueType::WeightedValues:
                $v = self::decodeWeighted($v);
                break;
            default:
                $v = Json::normalize($v);
        }

        return new self($type, $typeName, $v, $confidential, $malformed);
    }

    /** @throws InvalidEnvelope */
    private static function decodeWeighted(mixed $v): WeightedValues
    {
        if (!$v instanceof \stdClass) {
            throw new InvalidEnvelope('weighted_values value is not an object');
        }
        $entries = [];
        $list = property_exists($v, 'weightedValues') ? $v->weightedValues : [];
        if (!\is_array($list)) {
            throw new InvalidEnvelope('weightedValues is not an array');
        }
        foreach ($list as $entry) {
            if (!$entry instanceof \stdClass) {
                throw new InvalidEnvelope('weighted value entry is not an object');
            }
            $weight = property_exists($entry, 'weight') ? $entry->weight : 0;
            if (!\is_int($weight)) {
                throw new InvalidEnvelope('weight is not an integer');
            }
            $entries[] = new WeightedEntry($weight, self::decode(property_exists($entry, 'value') ? $entry->value : new \stdClass()));
        }

        return new WeightedValues($entries, self::stringField($v, 'hashByPropertyName'));
    }

    /** @throws InvalidEnvelope */
    public static function stringField(\stdClass $o, string $name): string
    {
        if (!property_exists($o, $name) || $o->{$name} === null) {
            return '';
        }
        if (!\is_string($o->{$name})) {
            throw new InvalidEnvelope("{$name} is not a string");
        }

        return $o->{$name};
    }
}
