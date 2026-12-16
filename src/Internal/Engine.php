<?php

declare(strict_types=1);

namespace Quonfig\Internal;

use Psr\Log\LoggerInterface;
use Quonfig\EvaluationDetails;
use Quonfig\Exception\DecryptionError;
use Quonfig\Exception\EnvVarParseError;
use Quonfig\Exception\MissingDefaultError;
use Quonfig\Exception\MissingEnvVarError;
use Quonfig\Exception\QuonfigException;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Envelope\ConfigType;
use Quonfig\Internal\Envelope\Value;
use Quonfig\Internal\Envelope\ValueType;
use Quonfig\Internal\Evaluator\ContextSet;
use Quonfig\Internal\Evaluator\EvalMatch;
use Quonfig\Internal\Evaluator\Evaluator;
use Quonfig\Internal\Qf1\Reader;
use Quonfig\Internal\Telemetry\Telemetry;

/**
 * The read path shared by Client and BoundClient: evaluate, resolve and
 * convert one key, then apply the caller's default or the onNoDefault
 * policy (the typed-getter contract, qfg-zvyy, as in sdk-node).
 *
 * "No value" is a missing key, a flag with no matching rule, a value of
 * another type, a malformed stored or ENV_VAR value, an unset ENV_VAR or a
 * decryption failure. It returns the caller's default when one is passed.
 * Without one, onNoDefault decides: "error" throws (MissingDefaultError for a
 * missing key, else the failure's own class), "warn" and "ignore" return
 * null. Every failure but a missing key logs one WARN per key; it names the
 * key, never the value.
 *
 * @internal
 */
final class Engine
{
    private readonly Evaluator $evaluator;

    private readonly Resolver $resolver;

    /** @var array<string, true> keys already warned about */
    private array $warned = [];

    /** @var array<string, true> keys already warned about a missing hash property */
    private array $hashWarned = [];

    /**
     * The named context shouldLog(loggerPath: ...) puts the logger path in, as
     * {key: <path>}. api-telemetry's example-context capture depends on this
     * name (sdk-go logger.go QuonfigSDKLoggingContextName); never rename it.
     */
    public const SDK_LOGGING_CONTEXT = 'quonfig-sdk-logging';

    private const LOG_LEVEL_ORDER = ['TRACE' => 0, 'DEBUG' => 1, 'INFO' => 2, 'WARN' => 3, 'ERROR' => 4, 'FATAL' => 5];

    private readonly ConfigEnvelope $envelope;

    /** False on a client with no config yet (onInitFailure "continue"). */
    public readonly bool $ready;

    /**
     * @param ConfigEnvelope|null      $envelope null: no config yet; reads answer as an empty store
     * @param 'error'|'warn'|'ignore' $onNoDefault
     */
    public function __construct(
        ?ConfigEnvelope $envelope,
        public readonly ContextSet $globalContext,
        private readonly string $onNoDefault,
        private readonly LoggerInterface $logger,
        private readonly ?string $loggerKey = null,
        private readonly ?Telemetry $telemetry = null,
    ) {
        $this->ready = $envelope !== null;
        $this->envelope = $envelope ?? new ConfigEnvelope([], new Envelope\Meta('', '', '', 0));
        $this->evaluator = new Evaluator($this->envelope->configs);
        // Static closures: no Engine <-> Resolver cycle, so a snapshot is
        // freed as soon as its client is, without waiting for the GC.
        $logger = $this->logger;
        $this->resolver = new Resolver(new Reader(
            static fn(string $name): string|false => getenv($name),
            static fn(string $msg) => $logger->warning('[quonfig] ' . $msg),
        ));
    }

    /**
     * One typed read.
     *
     * @param array<mixed>|null $context per-call context
     *
     * @throws QuonfigException under onNoDefault "error" with no default (a
     *                          bad per-call context or an unexpected error is
     *                          wrapped in a plain QuonfigException)
     */
    public function read(string $key, ContextSet $bound, ?array $context, mixed $default, ValueType $want): mixed
    {
        $hasDefault = !$default instanceof NoDefault;
        try {
            $value = $this->resolveForRead($key, $this->contextFor($bound, $context));
            if ($value === null) {
                return $this->noValue($key, $hasDefault ? $default : null, $hasDefault);
            }
            if ($value->malformed) {
                throw self::malformed($key, $value);
            }

            return Resolver::convert($key, $value, $want);
        } catch (MissingDefaultError $e) {
            throw $e;
        } catch (\Throwable $e) {
            // A Quonfig read failure, or anything unexpected (a bad per-call
            // context, a bug): never escapes when a default was passed.
            $failure = $e instanceof QuonfigException ? $e : new QuonfigException($e->getMessage(), 0, $e);
            $this->warnOnce($key, $failure->getMessage(), $hasDefault
                ? "returning the caller's default"
                : ($this->onNoDefault === 'error' ? 'no default was passed, so the read throws (onNoDefault "error")' : 'no default was passed, returning null'));
            if ($hasDefault) {
                return $default;
            }
            if ($this->onNoDefault === 'error') {
                throw $failure;
            }

            return null;
        }
    }

    /**
     * isEnabled: a bool flag's value. Never throws; anything else is
     * false (and logs once per key, except a missing key under "ignore").
     *
     * @param array<mixed>|null $context
     */
    public function isEnabled(string $key, ContextSet $bound, ?array $context): bool
    {
        try {
            $value = $this->resolveForRead($key, $this->contextFor($bound, $context));
            if ($value === null) {
                if ($this->onNoDefault !== 'ignore') {
                    $this->warnOnce($key, "no value found for key \"{$key}\"", 'returning false');
                }

                return false;
            }
            if ($value->malformed) {
                throw self::malformed($key, $value);
            }

            return Resolver::convert($key, $value, ValueType::Bool) === true;
        } catch (\Throwable $e) {
            $this->warnOnce($key, $e->getMessage(), 'returning false');

            return false;
        }
    }

    /**
     * The value in its stored form (no type check or conversion), with the
     * reason it was chosen. Never throws.
     *
     * @param array<mixed>|null $context
     */
    public function evaluateDetails(string $key, ContextSet $bound, ?array $context): EvaluationDetails
    {
        if (!$this->ready) {
            return new EvaluationDetails(null, 'ERROR', 'PROVIDER_NOT_READY', "no value found for key \"{$key}\": the client has no config yet (onInitFailure continue)");
        }
        try {
            $config = $this->envelope->configs->get($key);
            if ($config === null) {
                return new EvaluationDetails(null, 'ERROR', 'FLAG_NOT_FOUND', "no value found for key \"{$key}\"");
            }
            $evalContext = $this->contextFor($bound, $context);
            $this->telemetry?->recordContext($evalContext);
            $match = $this->match($key, $evalContext);
            if ($match === null) {
                return new EvaluationDetails(null, 'DEFAULT');
            }
            // The stored form: a malformed stored number is reported as
            // stored, as in sdk-node and sdk-go (only typed reads check it).
            $value = $this->resolveRecorded($match, $config);
        } catch (EnvVarParseError $e) {
            return new EvaluationDetails(null, 'ERROR', 'PARSE_ERROR', $e->getMessage());
        } catch (\Throwable $e) {
            return new EvaluationDetails(null, 'ERROR', 'GENERAL', $e->getMessage());
        }
        $reason = match (true) {
            $match->isWeighted => 'SPLIT',
            $match->static => 'STATIC',
            default => 'TARGETING_MATCH',
        };

        return new EvaluationDetails($value->value instanceof Envelope\WeightedValues ? null : $value->value, $reason);
    }

    /**
     * Whether a message at $desiredLevel should be logged under the log
     * level config $configKey (sdk-go ShouldLog): the desired level is at or
     * above the configured one. True when there is no level to compare: a
     * missing key, no match, a non-string value or any error. Levels are
     * case-insensitive; an unknown one orders below TRACE. Never throws and
     * never logs.
     *
     * @param array<mixed>|null $context
     */
    public function shouldLog(string $configKey, string $desiredLevel, ContextSet $bound, ?array $context): bool
    {
        try {
            $value = $this->resolveForRead($configKey, $this->contextFor($bound, $context));
            if ($value === null || $value->malformed) {
                return true;
            }
            $configured = Resolver::convert($configKey, $value, ValueType::String);
        } catch (\Throwable) {
            return true;
        }

        return self::levelOrder($desiredLevel) >= self::levelOrder(\is_string($configured) ? $configured : '');
    }

    /**
     * shouldLog() on the loggerKey config, with $loggerPath (verbatim) as
     * the key of the quonfig-sdk-logging named context, layered over every
     * other context (sdk-go ShouldLogPath).
     *
     * @param array<mixed>|null $context
     *
     * @throws \LogicException when the client has no loggerKey
     */
    public function shouldLogPath(string $loggerPath, string $desiredLevel, ContextSet $bound, ?array $context): bool
    {
        if ($this->loggerKey === null) {
            throw new \LogicException('shouldLog(loggerPath: ...) needs the loggerKey client option (e.g. "log-level.my-app"); set it, or call shouldLog(configKey: ...) directly');
        }
        $context ??= [];
        $context[self::SDK_LOGGING_CONTEXT] = ['key' => $loggerPath];

        return $this->shouldLog($this->loggerKey, $desiredLevel, $bound, $context);
    }

    private static function levelOrder(string $level): int
    {
        return self::LOG_LEVEL_ORDER[strtoupper($level)] ?? -1;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return $this->envelope->configs->keys();
    }

    /** @param array<mixed>|null $context */
    private function contextFor(ContextSet $bound, ?array $context): ContextSet
    {
        $merged = $this->globalContext->mergedWith($bound);

        return $context === null ? $merged : $merged->mergedWith(ContextSet::from($context));
    }

    /**
     * The resolved value of $key, or null for a missing key or no match.
     *
     * The one evaluation point shared by read() (every typed getter),
     * isEnabled() and shouldLog(). Telemetry hooks here,
     * not in read(), so log-level checks and their quonfig-sdk-logging
     * context are reported too (sdk-go ShouldLog reads through
     * GetStringValue): the context before evaluation, the evaluation once
     * it matched (sdk-go quonfig.go lookup).
     *
     * @throws MissingEnvVarError
     * @throws EnvVarParseError
     * @throws DecryptionError
     */
    private function resolveForRead(string $key, ContextSet $context): ?Value
    {
        $config = $this->envelope->configs->get($key);
        if ($config === null) {
            return null;
        }
        $this->telemetry?->recordContext($context);
        $match = $this->match($key, $context);
        if ($match === null) {
            return null;
        }

        return $this->resolveRecorded($match, $config);
    }

    /**
     * Resolve a match and count the evaluation, also when resolving fails
     * (as sdk-go does: the counter then reports the stored value).
     *
     * @throws MissingEnvVarError
     * @throws EnvVarParseError
     * @throws DecryptionError
     */
    private function resolveRecorded(EvalMatch $match, Envelope\Config $config): Value
    {
        if ($this->telemetry === null) {
            return $this->resolver->resolve($match->value, $config);
        }
        try {
            $resolved = $this->resolver->resolve($match->value, $config);
        } catch (\Throwable $e) {
            $this->telemetry->recordEvaluation($config, $match, null);

            throw $e;
        }
        $this->telemetry->recordEvaluation($config, $match, $resolved);

        return $resolved;
    }

    private function match(string $key, ContextSet $context): ?EvalMatch
    {
        $config = $this->envelope->configs->get($key) ?? throw new \LogicException("config {$key} vanished");
        $match = $this->evaluator->evaluate($config, $context);
        if ($match?->missingHashProperty !== null && $config->type !== ConfigType::LogLevel && !isset($this->hashWarned[$key])) {
            $this->hashWarned[$key] = true;
            $this->logger->warning(\sprintf(
                '[quonfig] weighted value of "%s" hashes by "%s", which is missing from context; hashing an empty value instead',
                $key,
                $match->missingHashProperty,
            ));
        }

        return $match;
    }

    private static function malformed(string $key, Value $value): EnvVarParseError
    {
        return new EnvVarParseError(\sprintf('config "%s" has a malformed %s value', $key, $value->typeName));
    }

    /** A missing key or no match: the default, else the onNoDefault policy. */
    private function noValue(string $key, mixed $default, bool $hasDefault): mixed
    {
        if ($hasDefault) {
            return $default;
        }

        return match ($this->onNoDefault) {
            'error' => throw new MissingDefaultError("No value found for key \"{$key}\" and no default was passed"),
            'warn' => $this->warnNoValue($key),
            default => null,
        };
    }

    private function warnNoValue(string $key): null
    {
        $this->logger->warning("[quonfig] read of \"{$key}\" returned no value: no value found for key \"{$key}\"; no default was passed, returning null");

        return null;
    }

    private function warnOnce(string $key, string $reason, string $outcome): void
    {
        if (isset($this->warned[$key])) {
            return;
        }
        $this->warned[$key] = true;
        $this->logger->warning("[quonfig] read of \"{$key}\" returned no value: {$reason}; {$outcome}");
    }
}
