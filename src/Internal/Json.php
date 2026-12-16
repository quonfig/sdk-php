<?php

declare(strict_types=1);

namespace Quonfig\Internal;

/**
 * JSON decoding that keeps {} and [] distinct (plan D8.d): objects become
 * assoc arrays, except an empty object, which is `new \stdClass()`. An
 * integer outside int64 stays the string of its digits instead of a lossy
 * float.
 *
 * @internal
 */
final class Json
{
    private function __construct() {}

    /** @throws \JsonException */
    public static function decode(string $json): mixed
    {
        return self::normalize(json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING));
    }

    /** Convert a json_decode(..., false) tree to the SDK's form. */
    public static function normalize(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $vars = get_object_vars($value);
            if ($vars === []) {
                return new \stdClass();
            }
            foreach ($vars as $k => $v) {
                $vars[$k] = self::normalize($v);
            }

            return $vars;
        }
        if (\is_array($value)) {
            return array_map(self::normalize(...), $value);
        }

        return $value;
    }
}
