<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/** A scenario file the chaos YAML reader cannot read; fails the run. */
final class YamlError extends \RuntimeException {}
