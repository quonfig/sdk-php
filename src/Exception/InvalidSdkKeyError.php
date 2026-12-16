<?php

declare(strict_types=1);

namespace Quonfig\Exception;

/**
 * The client has nothing to load config from: no SDK key (the sdkKey option
 * or QUONFIG_BACKEND_SDK_KEY) and no workspace directory (the datadir
 * option or QUONFIG_DIR). Thrown by the Client constructor.
 */
final class InvalidSdkKeyError extends QuonfigException {}
