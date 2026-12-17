<?php

declare(strict_types=1);

namespace Quonfig\Internal;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\Evaluator\ContextSet;

/**
 * Dev-context injection, a port of sdk-go dev_context.go.
 *
 * `qfg login` writes ~/.quonfig/tokens.json (tokens-<domain-with-dashes>.json
 * for a non-production domain). When it holds a userEmail, the SDK adds
 * quonfig-user.email to the global context, so a developer can target
 * themselves. Production servers have no tokens file (and PHP-FPM pools
 * usually have no HOME), so there it is a no-op.
 *
 * @internal
 */
final class DevContext
{
    /**
     * Tokens files already warned about in this process, keyed by path,
     * mtime and size. Go warns once per process because its client is
     * built once; under PHP-FPM the constructor runs on every request.
     *
     * @var array<string, true>
     */
    private static array $warned = [];
    /**
     * Precedence: an explicit option wins, else QUONFIG_DEV_CONTEXT
     * ("true"/"false"), else on.
     */
    public static function enabled(?bool $option): bool
    {
        if ($option !== null) {
            return $option;
        }

        return match (getenv('QUONFIG_DEV_CONTEXT')) {
            'false' => false,
            default => true,
        };
    }

    /**
     * The tokens file name for the first API URL, as sdk-go
     * tokenFilenameForAPIURLs: strip a leading "app." or "primary.";
     * quonfig.com or an unusable URL means plain tokens.json.
     *
     * @param array<mixed> $apiUrls
     */
    public static function tokenFilename(array $apiUrls): string
    {
        $first = $apiUrls[0] ?? null;
        $host = \is_string($first) ? parse_url($first, PHP_URL_HOST) : null;
        if (!\is_string($host) || $host === '') {
            return 'tokens.json';
        }
        foreach (['app.', 'primary.'] as $prefix) {
            if (str_starts_with($host, $prefix)) {
                $host = substr($host, \strlen($prefix));
                break;
            }
        }

        return $host === 'quonfig.com' ? 'tokens.json' : 'tokens-' . str_replace('.', '-', $host) . '.json';
    }

    /**
     * The quonfig-user context, or null when there is no home directory,
     * no tokens file or no userEmail. An unreadable or unparseable file
     * logs one WARN and yields null, so the client still starts.
     *
     * @param array<mixed> $apiUrls
     */
    public static function load(array $apiUrls, LoggerInterface $logger): ?ContextSet
    {
        $home = self::home();
        if ($home === null) {
            return null;
        }
        $path = $home . \DIRECTORY_SEPARATOR . '.quonfig' . \DIRECTORY_SEPARATOR . self::tokenFilename($apiUrls);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            self::warnOnce($logger, $path, 'could not read tokens file; skipping injection', null);

            return null;
        }
        try {
            $parsed = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            self::warnOnce($logger, $path, 'could not parse tokens file; skipping injection', $e->getMessage());

            return null;
        }
        // As Go's json.Unmarshal into {UserEmail string}: a non-object, or
        // a userEmail that is not a string, is a parse failure.
        $email = $parsed instanceof \stdClass ? ($parsed->userEmail ?? null) : false;
        if ($email !== null && !\is_string($email)) {
            self::warnOnce($logger, $path, 'could not parse tokens file; skipping injection', 'expected an object with a string userEmail');

            return null;
        }
        if ($email === null || $email === '') {
            return null;
        }

        return ContextSet::from(['quonfig-user' => ['email' => $email]]);
    }

    private static function warnOnce(LoggerInterface $logger, string $path, string $what, ?string $err): void
    {
        clearstatcache(true, $path);
        $key = $path . "\0" . (@filemtime($path) ?: 0) . "\0" . (@filesize($path) ?: 0);
        if (isset(self::$warned[$key])) {
            return;
        }
        self::$warned[$key] = true;
        $context = ['path' => $path];
        if ($err !== null) {
            $context['err'] = $err;
        }
        $logger->warning('[quonfig] dev-context: ' . $what, $context);
    }

    private static function home(): ?string
    {
        foreach (['HOME', 'USERPROFILE'] as $var) {
            $v = getenv($var);
            if (\is_string($v) && $v !== '') {
                return $v;
            }
        }

        return null;
    }
}
