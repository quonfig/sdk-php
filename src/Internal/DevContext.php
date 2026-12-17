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
            $logger->warning('[quonfig] dev-context: could not read tokens file; skipping injection', ['path' => $path]);

            return null;
        }
        try {
            $parsed = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $logger->warning('[quonfig] dev-context: could not parse tokens file; skipping injection', ['path' => $path, 'err' => $e->getMessage()]);

            return null;
        }
        $email = \is_array($parsed) ? ($parsed['userEmail'] ?? null) : null;
        if (!\is_string($email) || $email === '') {
            return null;
        }

        return ContextSet::from(['quonfig-user' => ['email' => $email]]);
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
