<?php

declare(strict_types=1);

namespace Quonfig\Chaos;

/** The toxiproxy admin API, over ext-curl (sdk-ruby FailoverToxiproxy). */
final class Toxiproxy
{
    /** @var non-empty-string */
    private readonly string $base;

    public function __construct(string $base)
    {
        $base = rtrim($base, '/');
        if ($base === '') {
            throw new \InvalidArgumentException('toxiproxy admin URL is empty');
        }
        $this->base = $base;
    }

    public function ping(): bool
    {
        try {
            return $this->request('GET', '/version')[0] === 200;
        } catch (\RuntimeException) {
            return false;
        }
    }

    public function upsertProxy(string $name, string $listen, string $upstream): void
    {
        $this->request('DELETE', "/proxies/{$name}");
        $this->ok('POST', '/proxies', ['name' => $name, 'listen' => $listen, 'upstream' => $upstream, 'enabled' => true], "upsert_proxy {$name}");
    }

    public function setEnabled(string $proxy, bool $enabled): void
    {
        $this->ok('POST', "/proxies/{$proxy}", ['enabled' => $enabled], "set_enabled {$proxy}");
    }

    /** @param array<string, mixed> $toxic name, type, stream, attributes */
    public function addToxic(string $proxy, array $toxic): void
    {
        $this->ok('POST', "/proxies/{$proxy}/toxics", $toxic, "add_toxic {$proxy}");
    }

    public function removeToxic(string $proxy, string $name): void
    {
        $this->ok('DELETE', "/proxies/{$proxy}/toxics/{$name}", null, "remove_toxic {$proxy}/{$name}");
    }

    public function clearToxics(string $proxy): void
    {
        [$status, $body] = $this->request('GET', "/proxies/{$proxy}/toxics");
        if ($status !== 200) {
            return;
        }
        $list = json_decode($body, true);
        foreach (\is_array($list) ? $list : [] as $t) {
            if (\is_array($t) && \is_string($t['name'] ?? null)) {
                $this->request('DELETE', "/proxies/{$proxy}/toxics/{$t['name']}");
            }
        }
    }

    public function apply(InjectStep $step): void
    {
        $toxic = $step->toxic ?? [];
        match ($step->action) {
            'disable' => $this->setEnabled($step->proxy, false),
            'enable' => $this->setEnabled($step->proxy, true),
            'add_toxic' => $this->addToxic($step->proxy, $toxic),
            'remove_toxic' => $this->removeToxic($step->proxy, \is_string($toxic['name'] ?? null) ? $toxic['name'] : ''),
        };
    }

    /**
     * @param 'GET'|'POST'|'DELETE'     $method
     * @param array<string, mixed>|null $body
     */
    private function ok(string $method, string $path, ?array $body, string $what): void
    {
        [$status, $resp] = $this->request($method, $path, $body);
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException("toxiproxy {$what}: {$status} {$resp}");
        }
    }

    /**
     * @param 'GET'|'POST'|'DELETE'     $method
     * @param array<string, mixed>|null $body
     *
     * @return array{int, string}
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $resp = curl_exec($ch);
        if (!\is_string($resp)) {
            $err = curl_error($ch);

            throw new \RuntimeException("toxiproxy {$method} {$path}: {$err}");
        }

        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $resp];
    }
}
