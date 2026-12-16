<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * A config is provided by an environment variable that is not set.
 */
final class MissingEnvVarError extends QuonfigException {}
