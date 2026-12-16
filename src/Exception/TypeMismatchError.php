<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * A config's value is not of the type the getter reads.
 */
final class TypeMismatchError extends QuonfigException {}
