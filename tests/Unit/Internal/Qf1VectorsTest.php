<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Quonfig\Internal\Qf1\Qf1Error;
use Quonfig\Internal\Qf1\Reader;
use Quonfig\Tests\Support\Itd;

/**
 * The qf1 reader against the shared known-answer vectors, ITD
 * tests/secrets/qf1-vectors.json (TEST KEYS ONLY, every key derived from a
 * public label). A port of sdk-go internal/qf1/qf1_test.go. Nothing
 * key-shaped is committed here: the vectors are read from the sibling
 * integration-test-data checkout, and every lookup is a closure over the
 * case's own env map, never the machine's QUONFIG_KEYSET* variables.
 */
#[RequiresPhpExtension('sodium')]
#[RequiresPhpExtension('openssl')]
final class Qf1VectorsTest extends TestCase
{
    /** @var array<string, mixed>|null */
    private static ?array $vectors = null;

    /** @return array<string, mixed> */
    private static function vectors(): array
    {
        if (self::$vectors === null) {
            $raw = file_get_contents(Itd::path('tests/secrets/qf1-vectors.json'));
            self::assertIsString($raw);
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::$vectors = $decoded;
        }

        return self::$vectors;
    }

    /** @return list<array<string, mixed>> */
    private static function cases(string $section): array
    {
        $cases = self::vectors()[$section] ?? null;
        self::assertIsArray($cases);
        self::assertNotEmpty($cases, "no {$section} vectors");

        return array_values($cases);
    }

    /**
     * @param array<string, string> $env
     * @param list<string>          $asked
     */
    private static function reader(array $env, array &$asked = []): Reader
    {
        return new Reader(static function (string $name) use ($env, &$asked): string|false {
            $asked[] = $name;

            return $env[$name] ?? false;
        });
    }

    private static function hex(string $hex): string
    {
        $b = hex2bin($hex);
        self::assertIsString($b);

        return $b;
    }

    public function testRfc7748X25519(): void
    {
        $r = self::vectors()['rfcChecks']['rfc7748_6_1'];
        self::assertSame($r['alicePublicHex'], bin2hex(sodium_crypto_scalarmult_base(self::hex($r['alicePrivateHex']))));
        self::assertSame($r['bobPublicHex'], bin2hex(sodium_crypto_scalarmult_base(self::hex($r['bobPrivateHex']))));
        self::assertSame($r['sharedSecretHex'], bin2hex(sodium_crypto_scalarmult(self::hex($r['alicePrivateHex']), self::hex($r['bobPublicHex']))));
    }

    public function testRfc5869Hkdf(): void
    {
        $r = self::vectors()['rfcChecks']['rfc5869_A_1'];
        self::assertSame($r['okmHex'], bin2hex(hash_hkdf('sha256', self::hex($r['ikmHex']), $r['length'], self::hex($r['infoHex']), self::hex($r['saltHex']))));
    }

    public function testConstants(): void
    {
        $c = self::vectors()['constants'];
        self::assertSame('quonfig.com/qf1/X25519', $c['hkdfInfoAscii']);
        self::assertSame(bin2hex($c['hkdfInfoAscii']), $c['hkdfInfoHex']);
        self::assertSame(44, $c['okmLength']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function positive(): iterable
    {
        foreach (self::cases('positive') as $c) {
            yield $c['name'] => [$c];
        }
    }

    /** @param array<string, mixed> $c */
    #[DataProvider('positive')]
    public function testPositiveDerivationAndDecrypt(array $c): void
    {
        // The derivation steps the reader uses (spec 8), step by step.
        $eph = self::hex($c['ephemeralPublicKeyHex']);
        $pubR = self::hex($c['recipientPublicKeyHex']);
        $shared = sodium_crypto_scalarmult(self::hex($c['ephemeralPrivateKeyHex']), $pubR);
        self::assertSame($c['sharedSecretHex'], bin2hex($shared));
        self::assertSame($c['hkdfSaltHex'], bin2hex($eph . $pubR));
        self::assertSame($c['prkHex'], hash_hmac('sha256', $shared, $eph . $pubR));
        self::assertSame($c['okmHex'], bin2hex(hash_hkdf('sha256', $shared, 44, 'quonfig.com/qf1/X25519', $eph . $pubR)));
        self::assertSame($c['aadAscii'], "qf1:{$c['keyset']}:{$c['fingerprint']}:");

        $plain = self::reader(self::vectors()['positiveEnv'])->decrypt($c['ciphertext']);
        self::assertSame($c['plaintext'], $plain);
        self::assertSame($c['plaintextHex'], bin2hex($plain));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function decryptOnly(): iterable
    {
        foreach (self::cases('decryptOnly') as $c) {
            yield $c['name'] => [$c];
        }
    }

    /** @param array<string, mixed> $c */
    #[DataProvider('decryptOnly')]
    public function testDecryptOnly(array $c): void
    {
        $plain = self::reader($c['env'])->decrypt($c['ciphertext']);
        self::assertSame($c['plaintext'], $plain);
        self::assertSame($c['plaintextHex'], bin2hex($plain));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function negative(): iterable
    {
        foreach (self::cases('negative') as $c) {
            yield $c['name'] => [$c];
        }
    }

    /** @param array<string, mixed> $c */
    #[DataProvider('negative')]
    public function testNegative(array $c): void
    {
        $asked = [];
        try {
            $got = self::reader($c['env'], $asked)->decrypt($c['ciphertext']);
            self::fail("decrypted to {$got}, want {$c['expectedError']}");
        } catch (Qf1Error $e) {
            self::assertSame($c['expectedError'], $e->class, $e->getMessage());
            self::assertStringStartsWith("qf1 {$c['expectedError']}: ", $e->getMessage());
        }
        // Parse failures read no env var; every other class reads only the
        // one the header names.
        if (\in_array($c['expectedError'], [Qf1Error::MALFORMED, Qf1Error::UNSUPPORTED_VERSION, Qf1Error::INVALID_KEYSET_NAME], true)) {
            self::assertSame([], $asked);
        } else {
            $keyset = explode(':', $c['ciphertext'])[1];
            self::assertSame([], array_values(array_diff($asked, [$keyset])), 'env vars read');
        }
        $forbidden = self::secretFragments($c['env']);
        if ($c['expectedError'] === Qf1Error::INVALID_KEYSET_NAME) {
            // An invalid keyset field is never echoed, in any form.
            $field = trim(explode(':', $c['ciphertext'])[1] ?? '');
            $forbidden[] = $field;
        }
        self::assertNoLeak($e, $forbidden, $c['ciphertext']);
    }

    /** Every keysets[] env value derives the vector's public keys and fingerprints. */
    public function testVectorKeysets(): void
    {
        $keysets = self::vectors()['keysets'];
        self::assertNotEmpty($keysets, 'no keysets in vectors');
        foreach ($keysets as $ks) {
            $parsed = Reader::parseKeyset($ks['name'], $ks['envValue']);
            $want = [];
            foreach ($ks['keys'] as $k) {
                $want[] = $k['fingerprint'];
                self::assertArrayHasKey($k['fingerprint'], $parsed['keys'], "{$ks['name']}: fingerprint {$k['fingerprint']} not derived");
                self::assertSame($k['publicKeyHex'], bin2hex($parsed['keys'][$k['fingerprint']][1]), "{$ks['name']} {$k['label']} public key");
                self::assertSame($k['privateKeyHex'], bin2hex(Reader::parsePrivateKeyEntry($k['privateKeyEntry'])), "{$ks['name']} {$k['label']} private key");
            }
            sort($want);
            $got = array_map('strval', array_keys($parsed['keys']));
            sort($got);
            self::assertSame($want, $got, "{$ks['name']} fingerprints");
            self::assertSame([], $parsed['skipped']);
        }
    }

    /**
     * A keyset field that is not a valid name is never echoed (it could be a
     * pasted private key or plaintext); the error gives only its length.
     */
    public function testInvalidKeysetNameIsNotQuoted(): void
    {
        $ct = self::cases('positive')[0]['ciphertext'];
        $payload = substr($ct, (int) strrpos($ct, ':') + 1);
        foreach (['SENTINELsecretpastedhere', "QUONFIG_KEYSET_SENTINEL\n", 'HOME', str_repeat('S', 100)] as $name) {
            try {
                self::reader([])->decrypt("qf1:{$name}:b3f48931:{$payload}");
                self::fail("accepted keyset {$name}");
            } catch (Qf1Error $e) {
                self::assertSame(Qf1Error::INVALID_KEYSET_NAME, $e->class);
                self::assertStringContainsString(\strlen($name) . ' bytes', $e->getMessage());
                self::assertNoLeak($e, ['SENTINEL', 'HOME', 'SSSS', trim($name)]);
            }
        }
    }

    /**
     * Spec 9.2: a valid keyset name longer than 64 characters is echoed only
     * as its first 64 characters and "...", in every class that names it.
     */
    public function testValidKeysetNameTruncatedTo64(): void
    {
        $c = self::cases('positive')[0];
        $long = 'QUONFIG_KEYSET_' . str_repeat('A', 49) . '_TAILMARKER';
        self::assertGreaterThan(64, \strlen($long));
        $value = str_replace(":{$c['keyset']}:", ":{$long}:", $c['ciphertext']);
        $checks = [
            Qf1Error::KEYSET_MISSING => [],
            Qf1Error::KEYSET_INVALID => [$long => 'not-a-key'],
            Qf1Error::KEY_NOT_HELD => [$long => self::vectors()['positiveEnv']['QUONFIG_KEYSET']],
        ];
        foreach ($checks as $want => $env) {
            try {
                self::reader($env)->decrypt($value);
                self::fail("decrypted, want {$want}");
            } catch (Qf1Error $e) {
                self::assertSame($want, $e->class, $e->getMessage());
                self::assertStringContainsString(substr($long, 0, 64) . '...', $e->getMessage());
                self::assertNoLeak($e, ['TAILMARKER', substr($long, 0, 65)]);
            }
        }
        // An empty env value is keyset_missing from parseKeyset's own message.
        try {
            self::reader([$long => ' , '])->decrypt($value);
            self::fail('decrypted with an empty keyset');
        } catch (Qf1Error $e) {
            self::assertSame(Qf1Error::KEYSET_MISSING, $e->class);
            self::assertNoLeak($e, ['TAILMARKER', substr($long, 0, 65)]);
        }
    }

    public function testSkippedEntryWarningTruncatesTheKeysetName(): void
    {
        $c = array_values(array_filter(self::cases('keyEntryCases'), static fn(array $c): bool => $c['name'] === 'env-future-entry-skipped'))[0];
        $p = array_values(array_filter(self::cases('positive'), static fn(array $p): bool => $p['keyset'] === 'QUONFIG_KEYSET_TEST'))[0];
        $long = 'QUONFIG_KEYSET_' . str_repeat('A', 49) . '_TAILMARKER';
        $warnings = [];
        $reader = new Reader(
            static fn(string $name): string|false => $name === $long ? $c['input'] : false,
            static function (string $msg) use (&$warnings): void {
                $warnings[] = $msg;
            },
        );
        try {
            // The fingerprint is held but the AAD names the long keyset, so
            // authentication fails; the warning is written before that.
            $reader->decrypt(str_replace(':QUONFIG_KEYSET_TEST:', ":{$long}:", $p['ciphertext']));
        } catch (Qf1Error $e) {
            self::assertNoLeak($e, ['TAILMARKER', substr($long, 0, 65)]);
        }
        self::assertCount(1, $warnings);
        self::assertStringContainsString(substr($long, 0, 64) . '...', $warnings[0]);
        self::assertStringNotContainsString('TAILMARKER', $warnings[0]);
    }

    public function testDisplayKeysetName(): void
    {
        self::assertSame('QUONFIG_KEYSET_PROD', Reader::displayKeysetName('QUONFIG_KEYSET_PROD'));
        $exactly64 = 'QUONFIG_KEYSET_' . str_repeat('C', 49);
        self::assertSame($exactly64, Reader::displayKeysetName($exactly64));
        $long = 'QUONFIG_KEYSET_' . str_repeat('B', 80);
        self::assertSame(substr($long, 0, 64) . '...', Reader::displayKeysetName($long));
    }

    public function testMustRejectCount(): void
    {
        $must = array_filter(self::cases('negative'), static fn(array $c): bool => $c['mustReject'] === true);
        self::assertGreaterThanOrEqual(30, \count($must));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function privateKeyEntries(): iterable
    {
        foreach (self::cases('keyEntryCases') as $c) {
            if ($c['kind'] === 'privateKeyEntry') {
                yield $c['name'] => [$c];
            }
        }
    }

    /** @param array<string, mixed> $c */
    #[DataProvider('privateKeyEntries')]
    public function testPrivateKeyEntry(array $c): void
    {
        if (isset($c['expectedError'])) {
            try {
                Reader::parsePrivateKeyEntry($c['input']);
                self::fail("accepted, want {$c['expectedError']}");
            } catch (Qf1Error $e) {
                self::assertSame($c['expectedError'], $e->class);
                self::assertStringNotContainsString(substr($c['input'], 9), $e->getMessage());
            }

            return;
        }
        self::assertSame($c['expectedHex'], bin2hex(Reader::parsePrivateKeyEntry($c['input'])));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function envValues(): iterable
    {
        foreach (self::cases('keyEntryCases') as $c) {
            if ($c['kind'] === 'envValue') {
                yield $c['name'] => [$c];
            }
        }
    }

    /** @param array<string, mixed> $c */
    #[DataProvider('envValues')]
    public function testKeysetEnvValue(array $c): void
    {
        if (isset($c['expectedError'])) {
            try {
                Reader::parseKeyset($c['keyset'], $c['input']);
                self::fail("accepted, want {$c['expectedError']}");
            } catch (Qf1Error $e) {
                self::assertSame($c['expectedError'], $e->class, $e->getMessage());
                self::assertStringContainsString($c['keyset'], $e->getMessage());
                self::assertNoLeak($e, self::secretFragments([$c['keyset'] => $c['input']]));
            }

            return;
        }
        $parsed = Reader::parseKeyset($c['keyset'], $c['input']);
        $want = $c['expectedFingerprints'];
        sort($want);
        $got = array_keys($parsed['keys']);
        sort($got);
        self::assertSame($want, $got);
        self::assertSame($c['expectedSkipped'] ?? [], $parsed['skipped']);
    }

    public function testReaderKeyEntryCaseCoverage(): void
    {
        $kinds = array_count_values(array_map(static fn(array $c): string => $c['kind'], self::cases('keyEntryCases')));
        self::assertGreaterThanOrEqual(15, ($kinds['privateKeyEntry'] ?? 0) + ($kinds['envValue'] ?? 0));
        // A reader never parses public key entries (spec 4, 6.2); writers own them.
        self::assertSame([], array_values(array_diff(array_keys($kinds), ['privateKeyEntry', 'envValue', 'publicKeyEntry'])));
    }

    public function testSkippedFutureEntriesWarnOncePerParse(): void
    {
        $c = array_values(array_filter(self::cases('keyEntryCases'), static fn(array $c): bool => $c['name'] === 'env-future-entry-skipped'))[0];
        $p = array_values(array_filter(self::cases('positive'), static fn(array $p): bool => $p['keyset'] === 'QUONFIG_KEYSET_TEST'))[0];
        $warnings = [];
        $reader = new Reader(
            static fn(string $name): string|false => $name === 'QUONFIG_KEYSET_TEST' ? $c['input'] : false,
            static function (string $msg) use (&$warnings): void {
                $warnings[] = $msg;
            },
        );
        self::assertSame($p['plaintext'], $reader->decrypt($p['ciphertext']));
        self::assertSame($p['plaintext'], $reader->decrypt($p['ciphertext']));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('QUONFIG_KEYSET_TEST', $warnings[0]);
        self::assertStringNotContainsString('WWLsaeTo', $warnings[0]);
    }

    public function testCacheFollowsTheEnvValue(): void
    {
        $p = array_values(array_filter(self::cases('positive'), static fn(array $p): bool => $p['keyset'] === 'QUONFIG_KEYSET_TEST'))[0];
        $env = ['QUONFIG_KEYSET_TEST' => self::vectors()['positiveEnv']['QUONFIG_KEYSET_TEST']];
        $reader = new Reader(static function (string $name) use (&$env): string|false {
            return $env[$name] ?? false;
        });
        self::assertSame($p['plaintext'], $reader->decrypt($p['ciphertext']));
        // Rotated to another keyset's key: the cached key must not be used.
        $env['QUONFIG_KEYSET_TEST'] = self::vectors()['positiveEnv']['QUONFIG_KEYSET'];
        try {
            $reader->decrypt($p['ciphertext']);
            self::fail('decrypted with a stale cached key');
        } catch (Qf1Error $e) {
            self::assertSame(Qf1Error::KEY_NOT_HELD, $e->class);
        }
        unset($env['QUONFIG_KEYSET_TEST']);
        try {
            $reader->decrypt($p['ciphertext']);
            self::fail('decrypted with an unset keyset');
        } catch (Qf1Error $e) {
            self::assertSame(Qf1Error::KEYSET_MISSING, $e->class);
        }
    }

    /**
     * Every 12-character window of each private entry body in $env and in the
     * vector keysets, and the hex of each private key.
     *
     * @param array<string, string> $env
     *
     * @return list<string>
     */
    private static function secretFragments(array $env): array
    {
        $bodies = [];
        foreach ($env as $value) {
            foreach (explode(',', $value) as $piece) {
                $piece = trim($piece, " \t\r\n");
                if (str_starts_with($piece, 'qf1-priv-') && \strlen($piece) >= 21) {
                    $bodies[] = substr($piece, 9);
                }
            }
        }
        $out = [];
        foreach (self::vectors()['keysets'] as $ks) {
            foreach ($ks['keys'] as $k) {
                $bodies[] = substr($k['privateKeyEntry'], 9);
                $out[] = $k['privateKeyHex'];
            }
        }
        foreach ($bodies as $body) {
            for ($i = 0; $i + 12 <= \strlen($body); ++$i) {
                $out[] = substr($body, $i, 12);
            }
        }

        return $out;
    }

    /** @param list<string> $forbidden */
    private static function assertNoLeak(\Throwable $e, array $forbidden, ?string $ciphertext = null): void
    {
        if ($ciphertext !== null) {
            $idx = strrpos($ciphertext, ':');
            if ($idx !== false && \strlen($ciphertext) - $idx > 20) {
                $forbidden[] = substr($ciphertext, $idx + 1, 20);
            }
        }
        foreach ($forbidden as $f) {
            if ($f !== '' && str_contains($e->getMessage(), $f)) {
                self::fail("error text leaks {$f}: {$e->getMessage()}");
            }
        }
        self::assertTrue(true);
    }
}
