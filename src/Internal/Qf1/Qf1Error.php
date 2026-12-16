<?php

declare(strict_types=1);

namespace Quonfig\Internal\Qf1;

/**
 * A qf1 read failure: "qf1 <class>: <detail>" (qf1 spec 9.2). The text never
 * holds key material, any part of a keyset env value, the payload or the
 * plaintext.
 *
 * @internal
 */
final class Qf1Error extends \RuntimeException
{
    public const MALFORMED = 'malformed';
    public const UNSUPPORTED_VERSION = 'unsupported_version';
    public const INVALID_KEYSET_NAME = 'invalid_keyset_name';
    public const KEYSET_MISSING = 'keyset_missing';
    public const KEYSET_INVALID = 'keyset_invalid';
    public const KEY_NOT_HELD = 'key_not_held';
    public const INVALID_KEY_ENTRY = 'invalid_key_entry';
    public const INVALID_EPHEMERAL_KEY = 'invalid_ephemeral_key';
    public const DECRYPT_FAILED = 'decrypt_failed';
    public const UNSUPPORTED_PLATFORM = 'unsupported_platform';

    public function __construct(public readonly string $class, string $detail)
    {
        parent::__construct("qf1 {$class}: {$detail}");
    }
}
