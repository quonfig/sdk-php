<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/** @internal */
enum ConfigType: string
{
    case FeatureFlag = 'feature_flag';
    case Config = 'config';
    case Segment = 'segment';
    case LogLevel = 'log_level';
    case Schema = 'schema';
    /** A qf1 secret: its values are ciphertext, decrypted on read. */
    case Secret = 'secret';
}
