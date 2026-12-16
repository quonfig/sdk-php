<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

/**
 * One config, flag, segment, log level or secret, filtered to one
 * environment (sdk-go ConfigResponse).
 *
 * @internal
 */
final class Config
{
    /**
     * @param list<Rule>      $defaultRules
     * @param list<Rule>|null $environmentRules null when the config has no row for the environment
     */
    public function __construct(
        public readonly string $id,
        public readonly string $key,
        public readonly ?ConfigType $type,
        public readonly ?ValueType $valueType,
        public readonly bool $sendToClientSdk,
        public readonly array $defaultRules,
        public readonly ?array $environmentRules,
    ) {}

    /**
     * A delivery entry: its environment row is `environment` (already
     * filtered by api-delivery).
     *
     * @throws InvalidEnvelope
     */
    public static function decode(mixed $raw): self
    {
        if (!$raw instanceof \stdClass) {
            throw new InvalidEnvelope('config entry is not an object');
        }
        $envRules = null;
        if (property_exists($raw, 'environment') && $raw->environment !== null) {
            if (!$raw->environment instanceof \stdClass) {
                throw new InvalidEnvelope('environment is not an object');
            }
            $envRules = self::decodeRules($raw->environment);
        }

        return self::build($raw, $envRules, null);
    }

    /**
     * A workspace document (datadir): `environments` holds a row per
     * environment and $environment picks one. A document loaded from
     * secrets/ is a secret whatever its type field says.
     *
     * @throws InvalidEnvelope
     */
    public static function decodeWorkspaceDocument(mixed $raw, string $environment, bool $isSecret): self
    {
        if (!$raw instanceof \stdClass) {
            throw new InvalidEnvelope('document is not an object');
        }
        $envRules = null;
        $envs = property_exists($raw, 'environments') ? $raw->environments : null;
        if ($envs !== null) {
            if (!\is_array($envs)) {
                throw new InvalidEnvelope('environments is not an array');
            }
            foreach ($envs as $env) {
                if (!$env instanceof \stdClass) {
                    throw new InvalidEnvelope('environment is not an object');
                }
                if (Value::stringField($env, 'id') === $environment) {
                    $envRules = self::decodeRules($env);
                    break;
                }
            }
        }

        return self::build($raw, $envRules, $isSecret ? ConfigType::Secret : null);
    }

    /**
     * The environment ids a workspace document declares.
     *
     * @return list<string>
     */
    public static function environmentIds(mixed $raw): array
    {
        $ids = [];
        if ($raw instanceof \stdClass && property_exists($raw, 'environments') && \is_array($raw->environments)) {
            foreach ($raw->environments as $env) {
                if ($env instanceof \stdClass && property_exists($env, 'id') && \is_string($env->id)) {
                    $ids[] = $env->id;
                }
            }
        }

        return $ids;
    }

    /**
     * @param list<Rule>|null $envRules
     *
     * @throws InvalidEnvelope
     */
    private static function build(\stdClass $raw, ?array $envRules, ?ConfigType $forceType): self
    {
        $key = Value::stringField($raw, 'key');
        if ($key === '') {
            // Not a Quonfig config at all (e.g. a JSON Schema document).
            throw new InvalidEnvelope('config has an empty key');
        }
        $type = $forceType ?? ConfigType::tryFrom(Value::stringField($raw, 'type'));
        $default = property_exists($raw, 'default') ? $raw->default : null;
        if ($default !== null && !$default instanceof \stdClass) {
            throw new InvalidEnvelope('default is not an object');
        }
        $send = property_exists($raw, 'sendToClientSdk') && $raw->sendToClientSdk === true;

        return new self(
            Value::stringField($raw, 'id'),
            $key,
            $type,
            ValueType::tryFrom(Value::stringField($raw, 'valueType')),
            // Feature flags always go to client SDKs (sdk-go effectiveSendToClientSdk).
            $type === ConfigType::FeatureFlag ? true : $send,
            $default === null ? [] : self::decodeRules($default),
            $envRules,
        );
    }

    /**
     * @return list<Rule>
     *
     * @throws InvalidEnvelope
     */
    private static function decodeRules(\stdClass $ruleSet): array
    {
        $rules = property_exists($ruleSet, 'rules') ? $ruleSet->rules : [];
        if ($rules === null) {
            return [];
        }
        if (!\is_array($rules)) {
            throw new InvalidEnvelope('rules is not an array');
        }
        $out = [];
        foreach ($rules as $rule) {
            if (!$rule instanceof \stdClass) {
                throw new InvalidEnvelope('rule is not an object');
            }
            $criteria = [];
            $rawCriteria = property_exists($rule, 'criteria') ? $rule->criteria : [];
            if (!\is_array($rawCriteria ?? [])) {
                throw new InvalidEnvelope('criteria is not an array');
            }
            foreach ($rawCriteria ?? [] as $c) {
                if (!$c instanceof \stdClass) {
                    throw new InvalidEnvelope('criterion is not an object');
                }
                $toMatch = property_exists($c, 'valueToMatch') && $c->valueToMatch !== null ? Value::decode($c->valueToMatch) : null;
                $criteria[] = new Criterion(Value::stringField($c, 'propertyName'), Value::stringField($c, 'operator'), $toMatch);
            }
            $out[] = new Rule($criteria, Value::decode(property_exists($rule, 'value') ? $rule->value : new \stdClass()));
        }

        return $out;
    }
}
