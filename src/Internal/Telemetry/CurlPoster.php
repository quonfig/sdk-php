<?php

declare(strict_types=1);

namespace Quonfig\Internal\Telemetry;

use Quonfig\Version;

/**
 * Telemetry POSTs over ext-curl: Basic auth `1:<sdkKey>`, the
 * X-Quonfig-SDK-Version header, a 5s connect deadline inside the overall
 * one, no redirects (the SDK key never goes to another host).
 *
 * @internal
 */
final class CurlPoster implements Poster
{
    public const CONNECT_TIMEOUT = 5.0;

    public function __construct(private readonly string $sdkKey) {}

    public function post(string $url, string $body, float $timeout): array
    {
        $ch = curl_init($url);
        $snippet = '';
        $retryAfter = '';
        $timeoutMs = max(1, (int) ceil($timeout * 1000));
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Quonfig-SDK-Version: ' . Version::sdkVersionHeader(),
                'Authorization: Basic ' . base64_encode('1:' . $this->sdkKey),
                'Expect:',
            ],
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, (int) (self::CONNECT_TIMEOUT * 1000)),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = trim(substr($line, 12));
                }

                return \strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$snippet): int {
                if (\strlen($snippet) < 1024) {
                    $snippet .= substr($chunk, 0, 1024 - \strlen($snippet));
                }

                return \strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        if ($ok === false || $status === 0) {
            return [0, '', $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network error: ' . ($error !== '' ? $error : 'no response')];
        }

        return [$status, $retryAfter, $snippet];
    }
}
