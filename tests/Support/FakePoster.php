<?php

declare(strict_types=1);

namespace Quonfig\Tests\Support;

use Quonfig\Internal\Telemetry\Poster;

/** A telemetry Poster that records each POST and answers from a script (the last answer repeats). */
final class FakePoster implements Poster
{
    /** @var list<array{url: string, body: string, timeout: float}> */
    public array $posts = [];

    /**
     * @param list<array{int, string, string}> $answers [status, Retry-After, body snippet]
     * @param float                            $delay   seconds each POST takes (a slow endpoint), capped at its timeout
     */
    public function __construct(public array $answers = [[200, '', '']], public float $delay = 0.0) {}

    public function post(string $url, string $body, float $timeout): array
    {
        if ($this->delay > 0) {
            usleep((int) (min($this->delay, $timeout) * 1_000_000));
        }
        $this->posts[] = ['url' => $url, 'body' => $body, 'timeout' => $timeout];
        $n = \count($this->posts) - 1;

        return $this->answers[min($n, \count($this->answers) - 1)];
    }

    /** @return list<array<string, mixed>> every event of every POST */
    public function events(): array
    {
        $out = [];
        foreach ($this->posts as $p) {
            $payload = json_decode($p['body'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($payload['events'] as $e) {
                $out[] = $e;
            }
        }

        return $out;
    }
}
