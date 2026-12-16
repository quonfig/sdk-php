<?php

declare(strict_types=1);

namespace Quonfig;

use Psr\Log\LoggerInterface;
use Quonfig\Exception\InvalidEnvironment;
use Quonfig\Exception\MissingEnvironment;
use Quonfig\Exception\QuonfigException;
use Quonfig\Internal\Datadir\WorkspaceLoader;
use Quonfig\Internal\Engine;
use Quonfig\Internal\ErrorLogLogger;
use Quonfig\Internal\Evaluator\ContextSet;

/**
 * The Quonfig client.
 *
 *     $quonfig = new Quonfig\Client(['dataDir' => '/app/quonfig', 'environment' => 'production']);
 *     if ($quonfig->featureIsOn('new-checkout', ['user' => ['key' => $userId]])) { ... }
 *
 * Options:
 *   - dataDir (env QUONFIG_DIR): a workspace directory (`qfg pull --dir`).
 *     Evaluates entirely in process, with no network.
 *   - environment (env QUONFIG_ENVIRONMENT): the workspace environment to
 *     evaluate. Required in datadir mode; the option wins over the env var.
 *   - globalContext: a context applied to every evaluation.
 *   - onNoDefault: "error" (default), "warn" or "ignore"; see Getters.
 *   - logger: a PSR-3 logger. Default: error_log() for WARNING and above.
 *   - loggerKey: the log level config shouldLogPath() reads, such as
 *     "log-level.my-app".
 *   - sdkKey (env QUONFIG_BACKEND_SDK_KEY), telemetry (bool): accepted for
 *     delivery mode and telemetry, which later releases add.
 *
 * This build supports datadir mode only; delivery mode (fetching config
 * from api-delivery with an SDK key) lands in a later release.
 */
final class Client
{
    use Getters;

    private const OPTIONS = ['sdkKey', 'dataDir', 'environment', 'globalContext', 'logger', 'loggerKey', 'onNoDefault', 'telemetry'];

    private readonly Engine $engine;

    /**
     * @param array<string, mixed> $options
     *
     * @throws MissingEnvironment       datadir mode with no environment
     * @throws InvalidEnvironment       an environment the workspace does not declare
     * @throws QuonfigException         a workspace with no loadable config
     * @throws \InvalidArgumentException an unknown or mistyped option
     */
    public function __construct(array $options = [])
    {
        $unknown = array_diff(array_keys($options), self::OPTIONS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('unknown Quonfig option(s): ' . implode(', ', $unknown) . '; known options: ' . implode(', ', self::OPTIONS));
        }

        $logger = $options['logger'] ?? new ErrorLogLogger();
        if (!$logger instanceof LoggerInterface) {
            throw new \InvalidArgumentException('logger must implement Psr\Log\LoggerInterface');
        }
        $onNoDefault = $options['onNoDefault'] ?? 'error';
        if (!\in_array($onNoDefault, ['error', 'warn', 'ignore'], true)) {
            throw new \InvalidArgumentException('onNoDefault must be "error", "warn" or "ignore"');
        }
        $globalContext = $options['globalContext'] ?? [];
        if (!\is_array($globalContext)) {
            throw new \InvalidArgumentException('globalContext must be an array of named contexts');
        }
        $loggerKey = $options['loggerKey'] ?? null;
        if ($loggerKey !== null && (!\is_string($loggerKey) || $loggerKey === '')) {
            throw new \InvalidArgumentException('loggerKey must be a non-empty string, such as "log-level.my-app"');
        }
        if (isset($options['telemetry']) && !\is_bool($options['telemetry'])) {
            throw new \InvalidArgumentException('telemetry must be a bool');
        }

        $dataDir = self::stringOption($options, 'dataDir', 'QUONFIG_DIR');
        $environment = self::stringOption($options, 'environment', 'QUONFIG_ENVIRONMENT');
        if ($dataDir === null) {
            throw new QuonfigException('no dataDir: this build of the Quonfig PHP SDK evaluates a workspace directory only (set the dataDir option or QUONFIG_DIR); delivery mode lands in a later release');
        }

        $this->engine = new Engine(
            WorkspaceLoader::load($dataDir, $environment, $logger),
            ContextSet::from($globalContext),
            $onNoDefault,
            $logger,
            $loggerKey,
        );
    }

    /**
     * The option, else the env var, else null; an empty string is unset.
     *
     * @param array<string, mixed> $options
     */
    private static function stringOption(array $options, string $name, string $env): ?string
    {
        $value = $options[$name] ?? null;
        if ($value !== null && !\is_string($value)) {
            throw new \InvalidArgumentException("{$name} must be a string");
        }
        if ($value === null || $value === '') {
            $fromEnv = getenv($env);
            $value = \is_string($fromEnv) ? $fromEnv : null;
        }

        return $value === '' ? null : $value;
    }

    private function engine(): Engine
    {
        return $this->engine;
    }

    private function boundContext(): ContextSet
    {
        return ContextSet::empty();
    }
}
