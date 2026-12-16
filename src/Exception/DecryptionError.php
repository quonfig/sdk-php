<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * A qf1 secret could not be decrypted with the keysets this process holds.
 */
final class DecryptionError extends QuonfigException {}
