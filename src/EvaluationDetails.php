<?php

declare(strict_types=1);

namespace Quonfig;

/**
 * The result of evaluateDetails(): the value in its stored form and why it
 * was chosen (OpenFeature-style reason and error code).
 */
final class EvaluationDetails
{
    /** @param array<string, mixed> $flagMetadata */
    public function __construct(
        public readonly mixed $value,
        /** STATIC, TARGETING_MATCH, SPLIT, DEFAULT or ERROR */
        public readonly string $reason,
        /** null, or FLAG_NOT_FOUND, PARSE_ERROR, TYPE_MISMATCH, GENERAL, PROVIDER_NOT_READY */
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly ?string $variant = null,
        public readonly array $flagMetadata = [],
    ) {}
}
