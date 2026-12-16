<?php

declare(strict_types=1);

namespace Quonfig\Internal\Delivery;

use Quonfig\Internal\Store\StoreRecord;

/**
 * One fetch cycle, summarized for the init loop and the refresh path.
 *
 * @internal
 */
final class CycleOutcome
{
    /** @var list<LegResult> */
    public array $legs = [];

    /** A 200 the guard accepted. */
    public bool $installed = false;

    /** Any leg answered 200 (installed or not) or 304. */
    public bool $succeeded = false;

    public function __construct(public StoreRecord $record) {}

    /** Every configured leg answered auth-class (401/403/404/410): init fails fast. */
    public function allAuth(int $legCount): bool
    {
        $auth = 0;
        foreach ($this->legs as $leg) {
            if (!$leg->ok() && self::isAuthClass($leg->status)) {
                ++$auth;
            }
        }

        return $this->legs !== [] && $auth === $legCount;
    }

    /** Auth-failure rule R2: no leg succeeded and the primary answered auth-class. */
    public function primaryAuth(): bool
    {
        if ($this->succeeded) {
            return false;
        }
        foreach ($this->legs as $leg) {
            if ($leg->index === 0) {
                return !$leg->ok() && self::isAuthClass($leg->status);
            }
        }

        return false;
    }

    /** The primary's auth-class status, else any leg's. */
    public function authStatus(): int
    {
        $status = 0;
        foreach ($this->legs as $leg) {
            if (!$leg->ok() && self::isAuthClass($leg->status) && ($leg->index === 0 || $status === 0)) {
                $status = $leg->status;
            }
        }

        return $status;
    }

    /** Every leg that fired ended on a deadline: nothing answered. */
    public function hung(): bool
    {
        if ($this->legs === []) {
            return false;
        }
        foreach ($this->legs as $leg) {
            if ($leg->ok() || !$leg->timedOut) {
                return false;
            }
        }

        return true;
    }

    /** "primary=<host>: <cause>; secondary=<host>: <cause>", no userinfo, no body. */
    public function legSummary(): string
    {
        $legs = $this->legs;
        usort($legs, static fn(LegResult $a, LegResult $b): int => $a->index <=> $b->index);
        $parts = [];
        foreach ($legs as $leg) {
            $parts[] = ($leg->index === 0 ? 'primary' : 'secondary') . '=' . Urls::host($leg->url) . ': ' . self::cause($leg);
        }

        return implode('; ', $parts);
    }

    public function lastError(): ?string
    {
        $error = null;
        foreach ($this->legs as $leg) {
            $error = $leg->error ?? $error;
        }

        return $error;
    }

    private static function cause(LegResult $leg): string
    {
        if ($leg->ok()) {
            return 'ok';
        }
        if ($leg->timedOut) {
            return 'timed out';
        }
        if ($leg->status !== 0 && $leg->status !== 200) {
            return 'HTTP ' . $leg->status;
        }
        $msg = (string) $leg->error;
        $at = strrpos($msg, ': ');

        return $at === false ? $msg : substr($msg, $at + 2);
    }

    public static function isAuthClass(int $status): bool
    {
        return \in_array($status, [401, 403, 404, 410], true);
    }
}
