<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * Base class for every exception the Quonfig SDK throws, so callers can catch
 * all SDK errors with one class.
 */
class QuonfigException extends \RuntimeException {}
