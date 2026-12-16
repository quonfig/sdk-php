<?php

declare(strict_types=1);

namespace Quonfig\Internal\Delivery;

use Psr\Log\LoggerInterface;
use Quonfig\Internal\Envelope\ConfigEnvelope;
use Quonfig\Internal\Envelope\InvalidEnvelope;
use Quonfig\Version;

/**
 * The hedged config fetch over ext-curl (curl_multi), a port of sdk-go
 * runtime_transport.go FetchConfigsHedged/fetchLegAt:
 *
 *   - GET {url}/api/v2/configs with Basic auth `1:<sdkKey>`,
 *     X-Quonfig-SDK-Version php-<semver>, and the leg's own If-None-Match.
 *   - The primary fires first. A primary that fails fires the secondary at
 *     once; one still pending after the hedge delay (2s) fires it in
 *     parallel. Each leg aborts at the hedge abort (6s) or the deadline.
 *   - A 200 body is capped at 16 MiB (a larger one is a failed leg, with
 *     one WARN per episode per leg) and must decode and validate as an
 *     envelope; only then is its ETag reported.
 *   - Errors carry the status or the curl error and the URL without its
 *     userinfo, never the response body.
 *
 * Redirects are not followed: a 3xx is a failed leg, so the SDK key is never
 * sent to another host.
 *
 * @internal
 */
final class CurlTransport implements Transport
{
    public const MAX_BODY_BYTES = 16 * 1024 * 1024;

    /** @var array<string, true> legs (by redacted URL) in an oversized-body episode */
    private array $oversized = [];

    public function __construct(
        private readonly string $sdkKey,
        private readonly LoggerInterface $logger,
        private readonly int $maxBodyBytes = self::MAX_BODY_BYTES,
    ) {}

    public function fetch(array $urls, array $etags, float $hedgeDelay, float $hedgeAbort, ?float $deadline, \Closure $onLeg): void
    {
        if ($urls === []) {
            return;
        }
        $mh = curl_multi_init();
        /** @var array<int, CurlLeg> $pending */
        $pending = [];
        $hedgeAt = microtime(true) + $hedgeDelay;
        $secondaryDone = \count($urls) < 2;

        $fire = function (int $i) use ($mh, $urls, $etags, $hedgeAbort, $deadline, &$pending, $onLeg): void {
            $abort = $hedgeAbort;
            if ($deadline !== null) {
                $abort = min($abort, $deadline - microtime(true));
            }
            if ($abort <= 0.0) {
                // The deadline already passed: the leg ends on it unfired.
                $onLeg(new LegResult($i, $urls[$i], 0, error: 'fetching configs from ' . Urls::redact($urls[$i]) . ': timed out', timedOut: true));

                return;
            }
            $leg = $this->open($i, $urls[$i], $etags[$i] ?? null, (int) max(1, ceil($abort * 1000)));
            curl_multi_add_handle($mh, $leg->handle);
            $pending[spl_object_id($leg->handle)] = $leg;
        };

        $fire(0);
        if ($pending === [] && !$secondaryDone) {
            // The primary never fired (deadline already passed): as a failure.
            $secondaryDone = true;
            $fire(1);
        }
        try {
            while ($pending !== [] || !$secondaryDone) {
                do {
                    $status = curl_multi_exec($mh, $running);
                } while ($status === CURLM_CALL_MULTI_PERFORM);

                while (($info = curl_multi_info_read($mh)) !== false) {
                    $handle = $info['handle'];
                    $leg = $handle instanceof \CurlHandle ? ($pending[spl_object_id($handle)] ?? null) : null;
                    if ($leg === null) {
                        continue;
                    }
                    unset($pending[spl_object_id($leg->handle)]);
                    curl_multi_remove_handle($mh, $leg->handle);
                    $result = $this->finish($leg, $urls[$leg->index], \is_int($info['result']) ? $info['result'] : -1);
                    $onLeg($result);
                    if ($leg->index === 0 && !$secondaryDone) {
                        // A fast failure hedges now; a fast success never does.
                        $secondaryDone = true;
                        if (!$result->ok()) {
                            $fire(1);
                        }
                    }
                }
                if (!$secondaryDone && microtime(true) >= $hedgeAt) {
                    $secondaryDone = true;
                    $fire(1);
                    continue;
                }
                if ($pending === []) {
                    break;
                }
                $wait = 0.05;
                if (!$secondaryDone) {
                    $wait = max(0.0, min($wait, $hedgeAt - microtime(true)));
                }
                if (curl_multi_select($mh, $wait) === -1) {
                    usleep(1000);
                }
            }
        } finally {
            foreach ($pending as $leg) {
                curl_multi_remove_handle($mh, $leg->handle);
            }
            curl_multi_close($mh);
        }
    }

    private function open(int $index, string $url, ?string $etag, int $timeoutMs): CurlLeg
    {
        $ch = curl_init();
        $leg = new CurlLeg($index, $ch);
        $headers = [
            'Authorization: Basic ' . base64_encode('1:' . $this->sdkKey),
            'X-Quonfig-SDK-Version: ' . Version::sdkVersionHeader(),
            'Accept: application/json',
        ];
        if ($etag !== null && $etag !== '') {
            $headers[] = 'If-None-Match: ' . $etag;
        }
        $max = $this->maxBodyBytes;
        curl_setopt_array($ch, [
            // Userinfo never goes on the wire: the SDK key is the credential.
            CURLOPT_URL => rtrim(Urls::redact($url), '/') . '/api/v2/configs',
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $ch, string $line) use ($leg, $max): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $leg->etag = null;
                } elseif (preg_match('/^etag:\s*(.*?)\s*$/i', $line, $m) === 1 && $m[1] !== '') {
                    $leg->etag = $m[1];
                } elseif (preg_match('/^content-length:\s*(\d+)/i', $line, $m) === 1
                    && (int) $m[1] > $max && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200) {
                    $leg->oversized = true;

                    return -1;
                }

                return \strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $ch, string $data) use ($leg, $max): int {
                if (curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
                    return \strlen($data); // a non-200 body is discarded, never echoed
                }
                if (\strlen($leg->body) + \strlen($data) > $max) {
                    $leg->oversized = true;

                    return 0;
                }
                $leg->body .= $data;

                return \strlen($data);
            },
        ]);
        // CURLOPT_PROTOCOLS_STR (curl 7.85+, PHP 8.3+); read through
        // constant() so 8.2 (no such constant) still analyses and runs.
        $protocolsStr = \defined('CURLOPT_PROTOCOLS_STR') ? \constant('CURLOPT_PROTOCOLS_STR') : null;
        if (\is_int($protocolsStr)) {
            curl_setopt($ch, $protocolsStr, 'http,https');
        } else {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }

        return $leg;
    }

    private function finish(CurlLeg $leg, string $url, int $curlCode): LegResult
    {
        $i = $leg->index;
        $safe = Urls::redact($url);
        $status = (int) curl_getinfo($leg->handle, CURLINFO_RESPONSE_CODE);

        if ($leg->oversized) {
            $msg = '[quonfig] config response body exceeds the maximum size; treating the fetch as failed';
            $context = ['url' => $safe, 'maxBytes' => $this->maxBodyBytes];
            if (isset($this->oversized[$safe])) {
                $this->logger->debug($msg, $context);
            } else {
                $this->oversized[$safe] = true;
                $this->logger->warning("{$msg} ({$safe}, max {$this->maxBodyBytes} bytes)", $context);
            }

            return new LegResult($i, $url, $status, error: "config response from {$safe} exceeds {$this->maxBodyBytes} bytes");
        }
        if ($curlCode !== CURLE_OK) {
            $timedOut = $curlCode === CURLE_OPERATION_TIMEDOUT;
            $cause = $timedOut ? 'timed out' : Urls::scrub(curl_error($leg->handle) !== '' ? curl_error($leg->handle) : curl_strerror($curlCode) ?? 'curl error ' . $curlCode, $url);

            return new LegResult($i, $url, $status, error: "fetching configs from {$safe}: {$cause}", timedOut: $timedOut);
        }
        if ($status === 304) {
            return new LegResult($i, $url, 304, notModified: true);
        }
        if ($status !== 200) {
            return new LegResult($i, $url, $status, error: "unexpected status {$status} from {$safe}");
        }
        try {
            $envelope = ConfigEnvelope::fromJson($leg->body, $this->logger);
        } catch (InvalidEnvelope $e) {
            return new LegResult($i, $url, $status, error: "invalid response from {$safe}: {$e->getMessage()}");
        }
        unset($this->oversized[$safe]);

        return new LegResult($i, $url, 200, envelope: $envelope, etag: $leg->etag);
    }
}
