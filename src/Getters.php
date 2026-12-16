<?php

declare(strict_types=1);

namespace Quonfig;

use Quonfig\Internal\Engine;
use Quonfig\Internal\Envelope\ValueType;
use Quonfig\Internal\Evaluator\ContextSet;
use Quonfig\Internal\NoDefault;

/**
 * The read API of Client and BoundClient.
 *
 * Each typed getter returns a value of its type, or "no value": a missing
 * key, a flag with no matching rule, a value of another type (no string
 * coercion: a stored "false" is a string, never a bool), a malformed stored
 * or ENV_VAR value, an unset ENV_VAR or a decryption failure. "No value"
 * returns $default when one is passed (null counts). Without one, the
 * client's onNoDefault option decides: "error" (the default) throws
 * Exception\MissingDefaultError for a missing key and the failure's own class
 * otherwise (TypeMismatchError, EnvVarParseError, MissingEnvVarError, DecryptionError);
 * "warn" and "ignore" return null.
 *
 * $context is a per-call context, e.g. ['user' => ['key' => 'u1']]. It is
 * layered over the client's globalContext and any withContext() context, a
 * named context replacing the one of the same name.
 *
 * @internal used by Client and BoundClient only
 */
trait Getters
{
    abstract private function engine(): Engine;

    abstract private function boundContext(): ContextSet;

    /** @param array<string, array<string, mixed>>|null $context */
    public function getString(string $key, ?array $context = null, string|null|NoDefault $default = new NoDefault()): ?string
    {
        return self::stringOrNull($this->engine()->read($key, $this->boundContext(), $context, $default, ValueType::String));
    }

    /** @param array<string, array<string, mixed>>|null $context */
    public function getInt(string $key, ?array $context = null, int|null|NoDefault $default = new NoDefault()): ?int
    {
        return self::intOrNull($this->engine()->read($key, $this->boundContext(), $context, $default, ValueType::Int));
    }

    /** @param array<string, array<string, mixed>>|null $context */
    public function getFloat(string $key, ?array $context = null, float|int|null|NoDefault $default = new NoDefault()): ?float
    {
        $value = $this->engine()->read($key, $this->boundContext(), $context, $default, ValueType::Double);

        // An int default is accepted for a float read.
        return \is_int($value) ? (float) $value : self::floatOrNull($value);
    }

    /** @param array<string, array<string, mixed>>|null $context */
    public function getBool(string $key, ?array $context = null, bool|null|NoDefault $default = new NoDefault()): ?bool
    {
        return self::boolOrNull($this->engine()->read($key, $this->boundContext(), $context, $default, ValueType::Bool));
    }

    /**
     * @param array<string, array<string, mixed>>|null $context
     *
     * @param array<mixed>|null|NoDefault $default
     *
     * @return array<mixed>|null a list of strings, or the default
     */
    public function getStringList(string $key, ?array $context = null, array|null|NoDefault $default = new NoDefault()): ?array
    {
        $value = $this->engine()->read($key, $this->boundContext(), $context, $default, ValueType::StringList);
        if ($value === null || \is_array($value)) {
            return $value;
        }

        throw self::wrongType($value);
    }

    /**
     * A duration config, in milliseconds.
     *
     * @param array<string, array<string, mixed>>|null $context
     */
    public function getDuration(string $key, ?array $context = null, int|null|NoDefault $default = new NoDefault()): ?int
    {
        return self::intOrNull($this->engine()->read($key, $this->boundContext(), $context, $default, ValueType::Duration));
    }

    /**
     * A json config's value. Objects are assoc arrays, except an object
     * that would read as a list (an empty object, or keys "0", "1", ... in
     * order), which is a `\stdClass`, so objects and arrays stay distinct.
     *
     * @param array<string, array<string, mixed>>|null $context
     */
    public function getJson(string $key, ?array $context = null, mixed $default = new NoDefault()): mixed
    {
        return $this->engine()->read($key, $this->boundContext(), $context, $default, ValueType::Json);
    }

    /**
     * Whether a bool flag is on. Never throws: a missing key, no matching
     * rule, a non-bool value or any resolution error is false, with one WARN
     * per key (none for a missing key under onNoDefault "ignore").
     *
     * @param array<string, array<string, mixed>>|null $context
     */
    public function isEnabled(string $key, ?array $context = null): bool
    {
        return $this->engine()->isEnabled($key, $this->boundContext(), $context);
    }

    /**
     * Evaluate a config of any type: its value in stored form (a duration is
     * its ISO text) and why it was chosen. Never throws.
     *
     * @param array<string, array<string, mixed>>|null $context
     */
    public function evaluateDetails(string $key, ?array $context = null): EvaluationDetails
    {
        return $this->engine()->evaluateDetails($key, $this->boundContext(), $context);
    }

    /**
     * Whether a message at $desiredLevel (TRACE, DEBUG, INFO, WARN, ERROR or
     * FATAL, any case) should be logged. Pass exactly one of:
     *
     *   - configKey: a log level config's full key, such as "log-level.my-app";
     *   - loggerPath: a logger name, such as "MyApp::Auth" or a class name,
     *     read against the config named by the loggerKey client option. The
     *     path, passed through verbatim, is the key of the
     *     "quonfig-sdk-logging" context, so one log level config can target
     *     loggers with its rules.
     *
     *     $quonfig->shouldLog(configKey: 'log-level.my-app', desiredLevel: 'debug');
     *     $quonfig->shouldLog(loggerPath: 'MyApp::Auth', desiredLevel: 'debug');
     *
     * True when the config is missing or is not a level, so logging stays
     * on. Never throws on a lookup; misuse (both or neither of configKey and
     * loggerPath, no desiredLevel, loggerPath without loggerKey) throws.
     *
     * @param array<string, array<string, mixed>>|null $context
     *
     * @throws \InvalidArgumentException both or neither of configKey and loggerPath, or no desiredLevel
     * @throws \LogicException           loggerPath on a client with no loggerKey option
     */
    public function shouldLog(?string $configKey = null, ?string $desiredLevel = null, ?array $context = null, ?string $loggerPath = null): bool
    {
        if ($desiredLevel === null) {
            throw new \InvalidArgumentException('shouldLog() needs desiredLevel, such as shouldLog(configKey: "log-level.my-app", desiredLevel: "debug")');
        }
        if (($configKey === null) === ($loggerPath === null)) {
            throw new \InvalidArgumentException('shouldLog() takes exactly one of configKey or loggerPath');
        }
        if ($loggerPath !== null) {
            return $this->engine()->shouldLogPath($loggerPath, $desiredLevel, $this->boundContext(), $context);
        }

        return $this->engine()->shouldLog((string) $configKey, $desiredLevel, $this->boundContext(), $context);
    }

    /**
     * A request-scoped view of this client with $context layered over its
     * context. Do not keep it on a long-lived object.
     *
     * @param array<string, array<string, mixed>> $context
     */
    public function withContext(array $context): BoundClient
    {
        return new BoundClient(fn(): Engine => $this->engine(), $this->boundContext()->mergedWith(ContextSet::from($context)));
    }

    /**
     * Every config key in the snapshot.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return $this->engine()->keys();
    }

    // The engine returns the converted value or the caller's default, both
    // of the getter's type; these checks make that explicit.

    private static function stringOrNull(mixed $v): ?string
    {
        return $v === null || \is_string($v) ? $v : throw self::wrongType($v);
    }

    private static function intOrNull(mixed $v): ?int
    {
        return $v === null || \is_int($v) ? $v : throw self::wrongType($v);
    }

    private static function floatOrNull(mixed $v): ?float
    {
        return $v === null || \is_float($v) ? $v : throw self::wrongType($v);
    }

    private static function boolOrNull(mixed $v): ?bool
    {
        return $v === null || \is_bool($v) ? $v : throw self::wrongType($v);
    }

    private static function wrongType(mixed $v): \LogicException
    {
        return new \LogicException('Quonfig SDK bug: a typed read produced ' . get_debug_type($v));
    }
}
