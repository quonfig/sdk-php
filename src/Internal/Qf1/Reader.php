<?php

declare(strict_types=1);

namespace Quonfig\Internal\Qf1;

/**
 * The read side of qf1 secrets (project/plans/secrets-qf1-spec.md; port of
 * sdk-go internal/qf1/qf1.go): parse "qf1:<KEYSET>:<FP>:<payload>", find the
 * private key by (keyset, fingerprint) in the env var the keyset names, and
 * decrypt with X25519 (sodium), HKDF-SHA256 and AES-256-GCM (openssl).
 *
 * Parsed keysets are cached per env var, keyed on a SHA-256 of its value.
 * Plaintext is never cached.
 *
 * @internal
 */
final class Reader
{
    private const PRIVATE_PREFIX = 'qf1-priv-';
    private const KEY_LENGTH = 32;
    private const TAG_LENGTH = 16;
    private const KEYSET_NAME = '/^QUONFIG_KEYSET(?:_[A-Z0-9]+)*$/D';
    private const HKDF_INFO = 'quonfig.com/qf1/X25519';

    /** @var array<string, array{digest: string, keys: array<string, array{string, string}>}> */
    private array $cache = [];

    /**
     * @param \Closure(string): (string|false) $lookup env var name -> value, false when unset
     * @param \Closure(string): void|null      $warn   receives the one warning for skipped future-format entries
     */
    public function __construct(
        private readonly \Closure $lookup,
        private readonly ?\Closure $warn = null,
    ) {}

    /** @throws Qf1Error */
    public function decrypt(string $stored): string
    {
        [$keyset, $fp, $aad, $ephemeral, $sealed] = self::parse($stored);
        if (!\function_exists('sodium_crypto_scalarmult') || !\function_exists('openssl_decrypt')) {
            throw new Qf1Error(Qf1Error::UNSUPPORTED_PLATFORM, 'reading qf1 secrets needs the sodium and openssl PHP extensions');
        }
        $value = ($this->lookup)($keyset);
        if ($value === false) {
            throw new Qf1Error(Qf1Error::KEYSET_MISSING, \sprintf('value is encrypted to %1$s fingerprint %2$s; this runtime has no %1$s', self::displayKeysetName($keyset), $fp));
        }
        $keys = $this->keyset($keyset, $value);
        $shown = self::displayKeysetName($keyset);
        if (!isset($keys[$fp])) {
            $held = array_keys($keys);
            sort($held, SORT_STRING);

            throw new Qf1Error(Qf1Error::KEY_NOT_HELD, \sprintf('value is encrypted to %1$s fingerprint %2$s; this runtime holds %1$s fingerprints [%3$s]', $shown, $fp, implode(' ', $held)));
        }
        [$private, $public] = $keys[$fp];

        try {
            $shared = sodium_crypto_scalarmult($private, $ephemeral);
        } catch (\SodiumException) {
            // libsodium refuses an all-zero result (a small-order point).
            $shared = str_repeat("\0", self::KEY_LENGTH);
        }
        if (sodium_compare($shared, str_repeat("\0", self::KEY_LENGTH)) === 0) {
            throw new Qf1Error(Qf1Error::INVALID_EPHEMERAL_KEY, "X25519 shared secret for {$shown} fingerprint {$fp} is all zero");
        }
        $okm = hash_hkdf('sha256', $shared, 44, self::HKDF_INFO, $ephemeral . $public);
        $ciphertext = substr($sealed, 0, -self::TAG_LENGTH);
        $tag = substr($sealed, -self::TAG_LENGTH);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', substr($okm, 0, 32), OPENSSL_RAW_DATA, substr($okm, 32, 12), $tag, $aad);
        if ($plain === false) {
            throw new Qf1Error(Qf1Error::DECRYPT_FAILED, "authentication failed for {$shown} fingerprint {$fp}");
        }
        if (preg_match('//u', $plain) !== 1) {
            throw new Qf1Error(Qf1Error::DECRYPT_FAILED, "plaintext for {$shown} fingerprint {$fp} is not valid UTF-8");
        }

        return $plain;
    }

    /**
     * Spec 3.5, in order; the first failing step decides the class. Reads no
     * environment.
     *
     * @return array{string, string, string, string, string} keyset, fingerprint, aad, ephemeral key, ciphertext||tag
     *
     * @throws Qf1Error
     */
    private static function parse(string $v): array
    {
        if (!str_starts_with($v, 'qf1:')) {
            if (preg_match('/^qf[1-9][0-9]*:/', $v) === 1) {
                throw new Qf1Error(Qf1Error::UNSUPPORTED_VERSION, 'value uses an unsupported qf version; this SDK reads qf1 only');
            }

            throw new Qf1Error(Qf1Error::MALFORMED, 'value is not a qf1 string');
        }
        $fields = explode(':', $v);
        if (\count($fields) !== 4) {
            throw new Qf1Error(Qf1Error::MALFORMED, \sprintf('value has %d colon-separated fields, want 4', \count($fields)));
        }
        [, $keyset, $fp, $payloadText] = $fields;
        if (preg_match(self::KEYSET_NAME, $keyset) !== 1) {
            // Never echo the field: it could hold a pasted key or plaintext.
            throw new Qf1Error(Qf1Error::INVALID_KEYSET_NAME, \sprintf('keyset field is not a valid keyset name (%d bytes; names match ^QUONFIG_KEYSET(_[A-Z0-9]+)*$)', \strlen($keyset)));
        }
        if (preg_match('/^[0-9a-f]{8}$/D', $fp) !== 1) {
            throw new Qf1Error(Qf1Error::MALFORMED, 'fingerprint field is not 8 lowercase hex characters');
        }
        $payload = self::decodeBase64url($payloadText);
        if ($payload === null) {
            throw new Qf1Error(Qf1Error::MALFORMED, 'payload is not canonical unpadded base64url');
        }
        if (\strlen($payload) < self::KEY_LENGTH + self::TAG_LENGTH) {
            throw new Qf1Error(Qf1Error::MALFORMED, \sprintf('payload is %d bytes, want at least %d', \strlen($payload), self::KEY_LENGTH + self::TAG_LENGTH));
        }
        if ((\ord($payload[self::KEY_LENGTH - 1]) & 0x80) !== 0) {
            throw new Qf1Error(Qf1Error::MALFORMED, 'ephemeral key has its top bit set');
        }

        return [$keyset, $fp, "qf1:{$keyset}:{$fp}:", substr($payload, 0, self::KEY_LENGTH), substr($payload, self::KEY_LENGTH)];
    }

    /**
     * A VALID keyset name as shown in an error or warning (spec 9.2): names
     * are ASCII A-Z, 0-9 and _, so the only rule is the 64-character cap,
     * after which "..." follows. An invalid keyset field is never echoed at
     * all (see parse()). sdk-go displayKeysetName.
     */
    public static function displayKeysetName(string $name): string
    {
        return \strlen($name) > 64 ? substr($name, 0, 64) . '...' : $name;
    }

    /**
     * The parsed keyset (spec 6.2), cached on a digest of the env value.
     *
     * @return array<string, array{string, string}>
     *
     * @throws Qf1Error
     */
    private function keyset(string $name, string $value): array
    {
        $digest = hash('sha256', $value, true);
        if (isset($this->cache[$name]) && hash_equals($this->cache[$name]['digest'], $digest)) {
            return $this->cache[$name]['keys'];
        }
        $parsed = self::parseKeyset($name, $value);
        if ($parsed['skipped'] !== [] && $this->warn !== null) {
            $skipped = array_map(static fn(array $s): string => \sprintf('entry %d (%s)', $s['position'], $s['version']), $parsed['skipped']);
            ($this->warn)(\sprintf('qf1: %s %s %s; skipped', self::displayKeysetName($name), implode(', ', $skipped), \count($skipped) > 1 ? 'are a later key format' : 'is a later key format'));
        }
        $this->cache[$name] = ['digest' => $digest, 'keys' => $parsed['keys']];

        return $parsed['keys'];
    }

    /**
     * A keyset env value (spec 6.2): comma-separated private key entries,
     * each trimmed of space, tab, CR and LF. Every entry's format is checked
     * before any key is derived; a later format (qf2-priv-... and up) is
     * skipped, not an error. Errors name the keyset and an entry's position,
     * never key material. Returns fingerprint -> [private, public] and the
     * skipped entries.
     *
     * @return array{keys: array<string, array{string, string}>, skipped: list<array{position: int, version: string}>}
     *
     * @throws Qf1Error
     */
    public static function parseKeyset(string $name, string $value): array
    {
        $shown = self::displayKeysetName($name);
        $entries = [];
        foreach (explode(',', $value) as $piece) {
            $piece = trim($piece, " \t\r\n");
            if ($piece !== '') {
                $entries[] = $piece;
            }
        }
        if ($entries === []) {
            throw new Qf1Error(Qf1Error::KEYSET_MISSING, "value is encrypted to {$shown}; {$shown} is set but holds no keys");
        }
        $raws = [];
        $skipped = [];
        foreach ($entries as $i => $entry) {
            if (preg_match('/^(qf(?:[2-9]|[1-9][0-9]+))-priv-[A-Za-z0-9_-]+$/D', $entry, $m) === 1) {
                $skipped[] = ['position' => $i + 1, 'version' => $m[1]];
                continue;
            }
            try {
                $raws[] = self::parsePrivateKeyEntry($entry);
            } catch (Qf1Error) {
                throw new Qf1Error(Qf1Error::KEYSET_INVALID, \sprintf('%s entry %d is not a qf1 private key', $shown, $i + 1));
            }
        }
        $keys = [];
        foreach ($raws as $raw) {
            $public = sodium_crypto_scalarmult_base($raw);
            $fp = bin2hex(substr(hash('sha256', $public, true), 0, 4));
            if (isset($keys[$fp])) {
                if (hash_equals($keys[$fp][1], $public)) {
                    continue;
                }

                throw new Qf1Error(Qf1Error::KEYSET_INVALID, "{$shown} holds two different keys with fingerprint {$fp}");
            }
            $keys[$fp] = [$raw, $public];
        }

        return ['keys' => $keys, 'skipped' => $skipped];
    }

    /**
     * One private key entry, "qf1-priv-" + 43 characters of canonical
     * unpadded base64url (spec 4): the 32 raw key bytes.
     *
     * @throws Qf1Error invalid_key_entry; the message never quotes the entry
     */
    public static function parsePrivateKeyEntry(string $entry): string
    {
        $raw = str_starts_with($entry, self::PRIVATE_PREFIX) && \strlen($entry) === \strlen(self::PRIVATE_PREFIX) + 43
            ? self::decodeBase64url(substr($entry, \strlen(self::PRIVATE_PREFIX)))
            : null;
        if ($raw === null || \strlen($raw) !== self::KEY_LENGTH) {
            throw new Qf1Error(Qf1Error::INVALID_KEY_ENTRY, \sprintf('entry is not a qf1 private key (%d bytes; want qf1-priv- and 43 base64url characters)', \strlen($entry)));
        }

        return $raw;
    }

    /** Strict canonical unpadded base64url (spec 3.4). */
    private static function decodeBase64url(string $s): ?string
    {
        if ($s === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $s) !== 1 || \strlen($s) % 4 === 1) {
            return null;
        }
        $b = base64_decode(strtr($s, '-_', '+/'), true);
        if ($b === false || rtrim(strtr(base64_encode($b), '+/', '-_'), '=') !== $s) {
            return null;
        }

        return $b;
    }
}
