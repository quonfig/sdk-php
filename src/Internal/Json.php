<?php

declare(strict_types=1);

namespace Quonfig\Internal;

/**
 * JSON decoding that keeps {} and [] distinct (plan D8.d): objects become
 * assoc arrays, except an object whose keys would read as a list (an empty
 * object, or keys "0", "1", ... in order, which PHP turns into ints), which
 * stays a `\stdClass`. An integer outside int64 is a float, as in sdk-go
 * (float64) and sdk-node (number).
 *
 * @internal
 */
final class Json
{
    private function __construct() {}

    /** @throws \JsonException */
    public static function decode(string $json): mixed
    {
        return self::normalize(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
    }

    /** Convert a json_decode(..., false) tree to the SDK's form. */
    public static function normalize(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            // (array) rather than get_object_vars(): the cast turns numeric
            // keys into ints, so the result is typed array<mixed>.
            $vars = (array) $value;
            foreach ($vars as $k => $v) {
                $vars[$k] = self::normalize($v);
            }

            return array_is_list($vars) ? (object) $vars : $vars;
        }
        if (\is_array($value)) {
            return array_map(self::normalize(...), $value);
        }

        return $value;
    }
}
