<?php

declare(strict_types=1);

namespace Quonfig\Internal;

/**
 * The "no default was passed" marker of the typed getters, so an explicit
 * null default still counts as a default.
 *
 * @internal
 */
final class NoDefault {}
