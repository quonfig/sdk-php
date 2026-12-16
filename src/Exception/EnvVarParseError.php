<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * A stored or ENV_VAR-provided value does not parse as the config's type.
 */
final class EnvVarParseError extends QuonfigException {}
