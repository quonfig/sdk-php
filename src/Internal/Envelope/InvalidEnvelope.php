<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/**
 * A payload that is not a config envelope, or a config entry that does not
 * decode. Messages never quote a config value.
 *
 * @internal
 */
final class InvalidEnvelope extends \RuntimeException {}
