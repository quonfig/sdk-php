<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/**
 * A scenario the harness cannot honour (an unknown expectation key, a
 * malformed not_applicable, an inject shape it cannot apply). Fails the
 * run, never a warning (ITD chaos README, Timeline rule 4).
 */
final class InvalidExpectation extends \RuntimeException {}
