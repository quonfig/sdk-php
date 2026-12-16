<?php

declare(strict_types=1);

namespace Quonfig\Internal;

use Quonfig\Exception\DecryptionError;
use Quonfig\Exception\EnvVarParseError;
use Quonfig\Exception\MissingEnvVarError;
use Quonfig\Exception\TypeMismatchError;
use Quonfig\Internal\Envelope\Config;
use Quonfig\Internal\Envelope\ConfigType;
use Quonfig\Internal\Envelope\Provided;
use Quonfig\Internal\Envelope\Value;
use Quonfig\Internal\Envelope\ValueType;
use Quonfig\Internal\Qf1\Qf1Error;
use Quonfig\Internal\Qf1\Reader;

/**
 * Turns a matched value into the value a read returns: decrypts a secret,
 * and reads an ENV_VAR-provided value.
 * A port of sdk-go runtime_resolver.go. Error messages name the config and
 * the variable, never a value.
 *
 * @internal
 */
final class Resolver
{
    public function __construct(private readonly Reader $secrets) {}

    /**
     * @throws MissingEnvVarError
     * @throws EnvVarParseError
     * @throws DecryptionError
     */
    public function resolve(Value $value, Config $config): Value
    {
        if ($config->type === ConfigType::Secret) {
            return $this->resolveSecret($value, $config->key);
        }
        if ($value->type === ValueType::Provided && $value->value instanceof Provided && $value->value->source === 'ENV_VAR') {
            return self::resolveProvided($value->value, $config);
        }
        // A malformed stored number passes through (Value::$malformed): the
        // typed reads reject it, evaluateDetails reports it as stored.
        return $value;
    }

    /** @throws DecryptionError */
    private function resolveSecret(Value $value, string $key): Value
    {
        if ($value->type !== ValueType::String || !\is_string($value->value)) {
            throw new DecryptionError(\sprintf('config "%s": secret value is not a qf1 string', $key));
        }
        try {
            $plain = $this->secrets->decrypt($value->value);
        } catch (Qf1Error $e) {
            throw new DecryptionError(\sprintf('config "%s": %s', $key, $e->getMessage()), 0, $e);
        }

        return Value::of(ValueType::String, $plain, true);
    }

    /**
     * @throws MissingEnvVarError
     * @throws EnvVarParseError
     */
    private static function resolveProvided(Provided $provided, Config $config): Value
    {
        $raw = getenv($provided->lookup);
        if ($raw === false) {
            throw new MissingEnvVarError(\sprintf('environment variable "%s" not set for config "%s"', $provided->lookup, $config->key));
        }
        $type = $config->valueType ?? ValueType::String;
        $coerced = self::coerce($raw, $type);
        if ($coerced === null) {
            // Never echo the variable's value: env vars carry secrets.
            throw new EnvVarParseError(\sprintf('environment variable "%s" cannot be converted to %s for config "%s"', $provided->lookup, $type->value, $config->key));
        }

        return Value::of(match ($type) {
            ValueType::Int, ValueType::Double, ValueType::Bool, ValueType::StringList, ValueType::Json, ValueType::Duration => $type,
            default => ValueType::String,
        }, $coerced[0]);
    }

    /**
     * The env var as $type (sdk-go coerceValue), or null when it does not
     * parse.
     *
     * @return array{mixed}|null
     */
    private static function coerce(string $raw, ValueType $type): ?array
    {
        switch ($type) {
            case ValueType::Int:
                $i = GoStrconv::parseInt($raw);

                return $i === null ? null : [$i];
            case ValueType::Double:
                $f = GoStrconv::parseFloat($raw);

                return $f === null ? null : [$f];
            case ValueType::Bool:
                $b = GoStrconv::parseBool($raw);

                return $b === null ? null : [$b];
            case ValueType::StringList:
                // Comma-separated, each item trimmed; empty is an empty list.
                return [$raw === '' ? [] : array_map(trim(...), explode(',', $raw))];
            case ValueType::Json:
                try {
                    return [Json::decode($raw)];
                } catch (\JsonException) {
                    return null;
                }
            case ValueType::Duration:
                // Validated here so a malformed variable fails at resolution;
                // the getter parses the ISO string.
                try {
                    Duration::parseMillis($raw);
                } catch (\InvalidArgumentException) {
                    return null;
                }

                return [$raw];
            default:
                return [$raw];
        }
    }

    /**
     * A resolved value as the type a typed getter reads (sdk-go
     * typed_read.go): no string coercion, int -> float allowed, float ->
     * int only when whole and within +/-(2^53-1).
     *
     * @throws TypeMismatchError
     * @throws EnvVarParseError
     */
    public static function convert(string $key, Value $v, ValueType $want): mixed
    {
        $mismatch = static fn(): TypeMismatchError => new TypeMismatchError(\sprintf('config "%s" has type %s, expected %s', $key, $v->typeName, $want->value));

        switch ($want) {
            case ValueType::String:
                if (($v->type === ValueType::String || $v->type === ValueType::LogLevel) && \is_string($v->value)) {
                    return $v->value;
                }

                throw $mismatch();
            case ValueType::Bool:
                if ($v->type === ValueType::Bool && \is_bool($v->value)) {
                    return $v->value;
                }

                throw $mismatch();
            case ValueType::Int:
                if ($v->type === ValueType::Int && \is_int($v->value)) {
                    return $v->value;
                }
                if ($v->type === ValueType::Double && \is_float($v->value)) {
                    $f = $v->value;
                    if (is_finite($f) && $f === floor($f) && abs($f) <= 9007199254740991.0) {
                        return (int) $f;
                    }
                }

                throw $mismatch();
            case ValueType::Double:
                if ($v->type === ValueType::Double && \is_float($v->value)) {
                    return $v->value;
                }
                if ($v->type === ValueType::Int && \is_int($v->value)) {
                    return (float) $v->value;
                }

                throw $mismatch();
            case ValueType::StringList:
                if ($v->type === ValueType::StringList && \is_array($v->value)) {
                    return $v->value;
                }

                throw $mismatch();
            case ValueType::Json:
                if ($v->type === ValueType::Json) {
                    return $v->value;
                }

                throw $mismatch();
            case ValueType::Duration:
                if ($v->type !== ValueType::Duration || !\is_string($v->value)) {
                    throw $mismatch();
                }
                try {
                    return Duration::parseMillis($v->value);
                } catch (\InvalidArgumentException $e) {
                    throw new EnvVarParseError(\sprintf('config "%s": %s', $key, $e->getMessage()));
                }
            default:
                throw $mismatch();
        }
    }
}
