<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * No value was found for a key and no default was passed (onNoDefault "error").
 */
final class MissingDefaultError extends QuonfigException {}
