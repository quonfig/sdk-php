<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\AfterResponse;
use Quonfig\Internal\Clock;
use Quonfig\Internal\Envelope\Config;
use Quonfig\Internal\Envelope\ConfigType;
use Quonfig\Internal\Envelope\Provided;
use Quonfig\Internal\Envelope\Value;
use Quonfig\Internal\Envelope\ValueType;
use Quonfig\Internal\Evaluator\ContextSet;
use Quonfig\Internal\Evaluator\EvalMatch;
use Quonfig\Internal\GoFormat;

/**
 * What the read path reports (sdk-go telemetry.go): evaluation counters,
 * context shapes and example contexts, and the delivery failover counters.
 * Subclasses decide where a window lives and who sends it (plan D10):
 * InProcessTelemetry for the CLI and worker SAPIs, ApcuTelemetry (T2) for
 * PHP-FPM with APCu.
 *
 * @internal
 */
abstract class Telemetry
{
    public const MODE_NONE = 'none';
    public const MODE_SHAPES = 'shapes_only';
    public const MODE_EXAMPLES = 'periodic_example';

    public const SYNC_INTERVAL = 60.0;

    private const REDACTED_PREFIX = '*****';

    protected Window $window;

    private static int $instances = 0;

    private readonly int $instanceId;

    private bool $closeScheduled = false;

    /**
     * @param 'none'|'shapes_only'|'periodic_example' $contextMode
     */
    public function __construct(
        protected readonly Poster $poster,
        /** The POST URL: {telemetryUrl}/api/v1/telemetry/ */
        protected readonly string $url,
        protected readonly LoggerInterface $logger,
        protected readonly Clock $clock,
        private readonly bool $collectSummaries,
        private readonly string $contextMode,
        protected readonly float $interval = self::SYNC_INTERVAL,
    ) {
        $this->window = new Window();
        $this->instanceId = ++self::$instances;
    }

    /**
     * Close at the end of the SDK's post-response phase (AfterResponse):
     * after the response and after a due refresh, whose failover counters
     * this window then carries. A weak reference: the hook must not keep
     * a discarded client's telemetry alive (its destructor handles that).
     */
    protected function scheduleClose(): void
    {
        if ($this->closeScheduled) {
            return;
        }
        $this->closeScheduled = true;
        $weak = \WeakReference::create($this);
        AfterResponse::final('telemetry:' . $this->instanceId, static function () use ($weak): void {
            $weak->get()?->close();
        });
    }

    /** Whether evaluations should hand their context over at all. */
    public function wantsContexts(): bool
    {
        return $this->contextMode !== self::MODE_NONE;
    }

    /**
     * Record the evaluation context (before evaluation, as in sdk-go).
     * Shapes-only mode keeps only each value's type; example mode also
     * keeps a copy of the values that is safe to serialize.
     */
    public function recordContext(ContextSet $context): void
    {
        if ($this->contextMode === self::MODE_NONE || $context->contexts === [] || $this->disabled()) {
            return;
        }
        try {
            $this->doRecordContext($context);
        } catch (\Throwable $e) {
            // Telemetry never breaks a read.
            $this->logger->debug('[quonfig] Telemetry could not record a context: ' . $e->getMessage());
        }
    }

    private function doRecordContext(ContextSet $context): void
    {
        $this->window->recordShapes($context->contexts);
        if ($this->contextMode === self::MODE_EXAMPLES) {
            $copy = [];
            foreach ($context->contexts as $name => $props) {
                $values = [];
                foreach ($props as $k => $v) {
                    [$ok, $c] = self::contextValue($v, 0);
                    if ($ok) {
                        $values[$k] = $c;
                    }
                }
                $copy[$name] = $values;
            }
            $this->window->recordExample($copy, $this->clock->now());
        }
        $this->recorded();
    }

    /**
     * Count one matched evaluation. $resolved is the resolver's output
     * (null when it failed); a non-confidential ENV_VAR value reports its
     * resolved value. Confidential values and every secret report
     * "*****" + md5(stored string)[:5], the hash over the stored form (the
     * qf1 ciphertext for a secret), never a plaintext. Log levels are not
     * counted.
     */
    public function recordEvaluation(Config $config, EvalMatch $match, ?Value $resolved): void
    {
        if (!$this->collectSummaries || $config->type === ConfigType::LogLevel || $this->disabled()) {
            return;
        }
        try {
            $this->doRecordEvaluation($config, $match, $resolved);
        } catch (\Throwable $e) {
            $this->logger->debug('[quonfig] Telemetry could not record an evaluation: ' . $e->getMessage());
        }
    }

    private function doRecordEvaluation(Config $config, EvalMatch $match, ?Value $resolved): void
    {
        $stored = $match->value;
        $selected = $stored;
        if ($stored->type === ValueType::Provided && !$stored->confidential && $resolved !== null) {
            $selected = $resolved;
        }
        $reportable = null;
        if ($stored->confidential || $config->type === ConfigType::Secret) {
            $reportable = self::REDACTED_PREFIX . substr(md5(self::storedString($stored)), 0, 5);
        }
        $wire = $reportable !== null ? ['string' => $reportable] : self::selectedValue($selected);
        $reason = match (true) {
            $match->isWeighted => 3,
            $match->static => 1,
            default => 2,
        };
        $this->window->recordEvaluation(
            $config->id,
            $config->key,
            $config->type->value ?? '',
            $match->ruleIndex,
            $match->weightedValueIndex,
            $wire,
            $reportable ?? GoFormat::formatV($selected->value instanceof Provided ? self::storedString($selected) : $selected->value),
            $reason,
            (int) floor($this->clock->now() * 1000),
        );
        $this->recorded();
    }

    /** One delivery failover counter (Window::FAILOVER_COUNTERS). */
    public function recordFailover(string $counter): void
    {
        if ($this->disabled()) {
            return;
        }
        $this->window->recordFailover($counter, (int) floor($this->clock->now() * 1000));
        $this->recorded();
    }

    /** Send what is due now (the explicit flush). */
    abstract public function flush(): void;

    /** Final flush; later records are dropped. */
    abstract public function close(): void;

    /** Called after every record (window bookkeeping, a due send). */
    abstract protected function recorded(): void;

    abstract protected function disabled(): bool;

    /**
     * The payload of $events.
     *
     * @param list<array<string, mixed>> $events
     */
    protected static function payload(string $instanceHash, array $events): string
    {
        return json_encode(['instanceHash' => $instanceHash, 'events' => $events], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** A random UUID v4. */
    public static function newInstanceHash(): string
    {
        $b = random_bytes(16);
        $b[6] = \chr((\ord($b[6]) & 0x0F) | 0x40);
        $b[8] = \chr((\ord($b[8]) & 0x3F) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /**
     * The wire selectedValue (sdk-go marshalSelectedValue).
     *
     * @return array<string, mixed>
     */
    private static function selectedValue(Value $value): array
    {
        $v = $value->value;

        return match (true) {
            \is_bool($v) => ['bool' => $v],
            \is_int($v) => ['int' => $v],
            \is_float($v) => ['double' => $v],
            \is_string($v) => ['string' => $v],
            $value->type === ValueType::StringList && \is_array($v) => ['stringList' => array_values($v)],
            default => ['string' => $v instanceof Provided ? self::storedString($value) : GoFormat::formatV($v)],
        };
    }

    /** The stored value as a string (sdk-go Value.StringValue). */
    private static function storedString(Value $value): string
    {
        $v = $value->value;
        if ($v instanceof Provided) {
            return '{' . $v->source . ' ' . $v->lookup . '}';
        }

        return GoFormat::formatV($v);
    }

    /**
     * A copy of a context value that is safe to keep and serialize: scalars
     * and null as they are, arrays copied (to a depth of 32), a Stringable
     * as its string, a date as RFC 3339. Anything else is left out.
     *
     * @return array{bool, mixed} [keep, copy]
     */
    private static function contextValue(mixed $v, int $depth): array
    {
        if ($v === null || \is_scalar($v)) {
            if (\is_float($v) && !is_finite($v)) {
                return [false, null];
            }

            return [true, $v];
        }
        if (\is_array($v)) {
            if ($depth >= 32) {
                return [false, null];
            }
            $out = [];
            foreach ($v as $k => $e) {
                [$ok, $c] = self::contextValue($e, $depth + 1);
                if ($ok) {
                    $out[$k] = $c;
                }
            }

            return [true, array_is_list($v) ? array_values($out) : $out];
        }
        if ($v instanceof \DateTimeInterface) {
            return [true, $v->format(\DateTimeInterface::RFC3339_EXTENDED)];
        }
        if ($v instanceof \Stringable) {
            try {
                return [true, $v->__toString()];
            } catch (\Throwable) {
                return [false, null];
            }
        }

        return [false, null];
    }
}
