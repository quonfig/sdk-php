<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/** @internal */
enum ValueType: string
{
    case Bool = 'bool';
    case Int = 'int';
    case Double = 'double';
    case String = 'string';
    case Json = 'json';
    case StringList = 'string_list';
    case LogLevel = 'log_level';
    case WeightedValues = 'weighted_values';
    case Schema = 'schema';
    case Provided = 'provided';
    case Duration = 'duration';
}
