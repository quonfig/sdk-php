<?php

declare(strict_types=1);

namespace Quonfig\Internal\Delivery;

/**
 * URL redaction for errors and logs: never echo userinfo (ITD
 * message_excludes; sdk-go redactURL).
 *
 * @internal
 */
final class Urls
{
    private function __construct() {}

    /** $url without user[:pass]@. */
    public static function redact(string $url): string
    {
        return (string) preg_replace('~^([a-z][a-z0-9+.-]*://)[^/?#]*@~i', '$1', $url);
    }

    /** host[:port] of $url, without userinfo. */
    public static function host(string $url): string
    {
        $parts = parse_url(self::redact($url));
        if (!\is_array($parts) || !isset($parts['host'])) {
            return self::redact($url);
        }

        return $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** Remove any userinfo of $url that appears verbatim in $text. */
    public static function scrub(string $text, string $url): string
    {
        $parts = parse_url($url);
        if (\is_array($parts)) {
            foreach (['user', 'pass'] as $k) {
                if (isset($parts[$k]) && $parts[$k] !== '') {
                    $text = str_replace([$parts[$k], rawurldecode($parts[$k])], '***', $text);
                }
            }
        }

        return $text;
    }
}
