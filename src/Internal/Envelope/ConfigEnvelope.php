<?php

declare(strict_types=1);

namespace Quonfig\Internal\Envelope;

use Psr\Log\LoggerInterface;

/**
 * A config snapshot: every config of one workspace and environment, keyed
 * by config key, plus its meta. Decoded like sdk-go decodeEnvelope().
 *
 * @internal
 */
final class ConfigEnvelope
{
    public readonly ConfigIndex $configs;

    /** @param array<string, Config>|ConfigIndex $configs */
    public function __construct(
        array|ConfigIndex $configs,
        public readonly Meta $meta,
    ) {
        $this->configs = $configs instanceof ConfigIndex ? $configs : new ConfigIndex($configs);
    }

    /**
     * Decode a delivery payload. An entry that fails to decode is skipped
     * with a WARN naming its key (never its value), and the rest installs;
     * if every entry fails, the payload is rejected (qfg-9dxb.6). A payload
     * without meta.version is not an envelope at all (qfg-9dxb.3).
     *
     * @throws InvalidEnvelope
     */
    public static function fromJson(string $json, LoggerInterface $logger): self
    {
        try {
            $raw = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidEnvelope('not a config envelope: body is not JSON');
        }
        if (!$raw instanceof \stdClass) {
            throw new InvalidEnvelope('not a config envelope: body is not a JSON object');
        }
        $meta = self::decodeMeta(property_exists($raw, 'meta') ? $raw->meta : null);
        $entries = property_exists($raw, 'configs') ? $raw->configs : null;
        if ($entries === null) {
            $entries = [];
        }
        if (!\is_array($entries)) {
            throw new InvalidEnvelope('not a config envelope: configs is not an array');
        }

        $configs = [];
        $firstError = null;
        foreach ($entries as $entry) {
            try {
                $cfg = Config::decode($entry);
            } catch (InvalidEnvelope $e) {
                $firstError ??= $e;
                $key = $entry instanceof \stdClass && property_exists($entry, 'key') && \is_string($entry->key) ? $entry->key : '';
                $valueType = $entry instanceof \stdClass && property_exists($entry, 'valueType') && \is_string($entry->valueType) ? $entry->valueType : '';
                $logger->warning(\sprintf(
                    '[quonfig] skipping config "%s" (valueType %s, version %s) that failed to decode; other configs are unaffected',
                    $key,
                    $valueType,
                    $meta->version,
                ));
                continue;
            }
            $configs[$cfg->key] = $cfg;
        }
        if ($configs === [] && $firstError !== null) {
            throw new InvalidEnvelope('not a config envelope: no config entry decoded', 0, $firstError);
        }

        $envelope = new self($configs, $meta);
        $envelope->validate();

        return $envelope;
    }

    /**
     * Reject anything that is not a real envelope (an error body from a
     * proxy, a maintenance page, `{}`): it would wipe every key on an
     * established client.
     *
     * @throws InvalidEnvelope
     */
    public function validate(): void
    {
        if ($this->meta->version === '') {
            throw new InvalidEnvelope('not a config envelope: missing meta.version');
        }
    }

    /** @throws InvalidEnvelope */
    private static function decodeMeta(mixed $raw): Meta
    {
        if ($raw === null) {
            return new Meta('', '', '', 0);
        }
        if (!$raw instanceof \stdClass) {
            throw new InvalidEnvelope('not a config envelope: meta is not an object');
        }
        $generation = property_exists($raw, 'generation') ? $raw->generation : 0;

        return new Meta(
            Value::stringField($raw, 'version'),
            Value::stringField($raw, 'environment'),
            Value::stringField($raw, 'workspaceId'),
            \is_int($generation) ? $generation : 0,
        );
    }
}
