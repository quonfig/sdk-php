<?php

declare(strict_types=1);

namespace Quonfig\Tests\Unit\Internal;

use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Quonfig\Internal\Delivery\CurlTransport;
use Quonfig\Internal\Delivery\LegResult;
use Quonfig\Tests\Support\CapturingLogger;
use Quonfig\Tests\Support\HttpStub;

/** The hedged curl fetch against local `php -S` legs (sdk-go runtime_transport.go). */
final class CurlTransportTest extends TestCase
{
    private const ENVELOPE = '{"meta":{"version":"v9","environment":"production","generation":9},"configs":[{"id":"1","key":"k","type":"config","valueType":"string","sendToClientSdk":false,"default":{"rules":[{"criteria":[{"operator":"ALWAYS_TRUE"}],"value":{"type":"string","value":"x"}}]}}]}';

    /** @var list<HttpStub> */
    private array $stubs = [];

    private CapturingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new CapturingLogger();
    }

    protected function tearDown(): void
    {
        foreach ($this->stubs as $s) {
            $s->stop();
        }
    }

    /** @param list<array<string, mixed>> $responses */
    private function stub(array $responses): HttpStub
    {
        $s = HttpStub::start($responses);
        $this->stubs[] = $s;

        return $s;
    }

    /**
     * @param list<string>  $urls
     * @param list<?string> $etags
     *
     * @return array{list<LegResult>, list<float>} results and their arrival times (s since start)
     */
    private function fetch(array $urls, array $etags = [], float $hedgeDelay = 2.0, float $hedgeAbort = 6.0, ?float $deadline = null, int $maxBody = CurlTransport::MAX_BODY_BYTES): array
    {
        $t = new CurlTransport('sdk-key-123', $this->logger, $maxBody);
        $results = [];
        $times = [];
        $start = microtime(true);
        $t->fetch($urls, $etags + array_fill(0, \count($urls), null), $hedgeDelay, $hedgeAbort, $deadline, static function (LegResult $r) use (&$results, &$times, $start): void {
            $results[] = $r;
            $times[] = microtime(true) - $start;
        });

        return [$results, $times];
    }

    public function testRequestShapeAndA200(): void
    {
        $s = $this->stub([['status' => 200, 'body' => self::ENVELOPE, 'etag' => '"e9"']]);

        [$results] = $this->fetch([$s->url()]);

        self::assertCount(1, $results);
        self::assertTrue($results[0]->ok());
        self::assertSame(9, $results[0]->envelope?->meta->generation);
        self::assertSame('"e9"', $results[0]->etag);
        $req = $s->requests()[0];
        self::assertSame('GET', $req['method']);
        self::assertSame('/api/v2/configs', $req['uri']);
        self::assertSame('Basic ' . base64_encode('1:sdk-key-123'), $req['headers']['authorization']);
        self::assertSame('php-' . \Quonfig\Version::VERSION, $req['headers']['x-quonfig-sdk-version']);
        self::assertSame('application/json', $req['headers']['accept']);
        self::assertArrayNotHasKey('if-none-match', $req['headers']);
    }

    public function testIfNoneMatchGetsA304(): void
    {
        $s = $this->stub([['status' => 200, 'body' => self::ENVELOPE, 'etag' => '"e9"']]);

        [$results] = $this->fetch([$s->url()], ['"e9"']);

        self::assertTrue($results[0]->notModified);
        self::assertSame(304, $results[0]->status);
        self::assertSame('"e9"', $s->requests()[0]['headers']['if-none-match']);
    }

    public function testAFastHealthyPrimaryNeverHedges(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::ENVELOPE]]);
        $s = $this->stub([['status' => 200, 'body' => self::ENVELOPE]]);

        [$results] = $this->fetch([$p->url(), $s->url()], hedgeDelay: 0.3);
        usleep(400_000);

        self::assertCount(1, $results);
        self::assertSame([], $s->requests(), 'the secondary is a cold standby');
    }

    public function testAFailingPrimaryHedgesAtOnce(): void
    {
        $p = $this->stub([['status' => 503, 'body' => 'upstream exploded: body-marker']]);
        $s = $this->stub([['status' => 200, 'body' => self::ENVELOPE]]);

        [$results, $times] = $this->fetch([$p->url(), $s->url()], hedgeDelay: 2.0);

        self::assertCount(2, $results);
        self::assertSame(503, $results[0]->status);
        self::assertStringNotContainsString('body-marker', (string) $results[0]->error);
        self::assertSame(1, $results[1]->index);
        self::assertTrue($results[1]->ok());
        self::assertLessThan(1.0, $times[1], 'no wait for the hedge delay');
    }

    public function testASlowPrimaryHedgesInParallelAfterTheDelay(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::ENVELOPE, 'delayMs' => 1500]]);
        $s = $this->stub([['status' => 200, 'body' => self::ENVELOPE]]);

        [$results, $times] = $this->fetch([$p->url(), $s->url()], hedgeDelay: 0.3);

        self::assertCount(2, $results, 'the primary is not cancelled');
        self::assertSame(1, $results[0]->index, 'the secondary answers first');
        self::assertGreaterThan(0.25, $times[0]);
        self::assertLessThan(1.2, $times[0]);
        self::assertSame(0, $results[1]->index);
        self::assertTrue($results[1]->ok());
    }

    public function testEachLegAbortsAtTheHedgeAbort(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::ENVELOPE, 'delayMs' => 3000]]);

        [$results, $times] = $this->fetch([$p->url()], hedgeAbort: 0.4);

        self::assertTrue($results[0]->timedOut);
        self::assertStringContainsString('timed out', (string) $results[0]->error);
        self::assertLessThan(1.5, $times[0]);
    }

    public function testTheDeadlineCutsALeg(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::ENVELOPE, 'delayMs' => 3000]]);

        [$results, $times] = $this->fetch([$p->url()], deadline: microtime(true) + 0.3);

        self::assertTrue($results[0]->timedOut);
        self::assertLessThan(1.2, $times[0]);
    }

    public function testABodyOverTheCapIsAFailedLegWithOneWarn(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::ENVELOPE, 'etag' => '"big"']]);

        [$results] = $this->fetch([$p->url()], maxBody: 64);
        [$again] = $this->fetch([$p->url()], maxBody: 64);

        self::assertFalse($results[0]->ok());
        self::assertNull($results[0]->etag);
        self::assertNull($results[0]->envelope);
        self::assertStringContainsString('exceeds 64 bytes', (string) $results[0]->error);
        self::assertFalse($again[0]->ok());
    }

    public function testOneWarnPerOversizedEpisode(): void
    {
        $p = $this->stub([['status' => 200, 'body' => self::ENVELOPE]]);
        $t = new CurlTransport('k', $this->logger, 64);
        $noop = static function (LegResult $r): void {};
        $t->fetch([$p->url()], [null], 2.0, 6.0, null, $noop);
        $t->fetch([$p->url()], [null], 2.0, 6.0, null, $noop);

        $warns = array_filter($this->logger->records, static fn(array $r): bool => $r['level'] === LogLevel::WARNING);
        self::assertCount(1, $warns);
    }

    public function testA200ThatIsNotAnEnvelopeIsAFailedLeg(): void
    {
        $p = $this->stub([['status' => 200, 'body' => '<html>maintenance</html>', 'etag' => '"junk"']]);

        [$results] = $this->fetch([$p->url()]);

        self::assertFalse($results[0]->ok());
        self::assertNull($results[0]->etag, 'a junk 200 never pins its ETag');
        self::assertStringNotContainsString('maintenance', (string) $results[0]->error);
    }

    public function testUserinfoNeverReachesTheWireOrTheError(): void
    {
        $p = $this->stub([['status' => 503]]);
        $url = str_replace('http://', 'http://qfguser:qfgsecret@', $p->url());

        [$results] = $this->fetch([$url, 'http://qfguser:qfgsecret@127.0.0.1:1']);

        self::assertSame('Basic ' . base64_encode('1:sdk-key-123'), $p->requests()[0]['headers']['authorization']);
        foreach ($results as $r) {
            self::assertStringNotContainsString('qfgsecret', (string) $r->error);
            self::assertStringNotContainsString('qfguser', (string) $r->error);
        }
        self::assertCount(2, $results);
        self::assertSame(0, $results[1]->status, 'refused connection: no status');
    }
}
