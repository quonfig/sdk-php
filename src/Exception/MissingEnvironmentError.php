<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * Datadir mode needs an environment (the environment option or QUONFIG_ENVIRONMENT) and none was given.
 */
final class MissingEnvironmentError extends QuonfigException {}
