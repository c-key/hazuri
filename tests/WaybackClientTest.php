<?php
declare(strict_types=1);

namespace Tests;

use App\Domain\Port\ArchiveRateLimited;
use App\Infrastructure\Archive\WaybackClient;
use PHPUnit\Framework\TestCase;

final class WaybackClientTest extends TestCase
{
    private const URL = 'https://example.org/document';
    // Ephemeral fixture for the fake transport; never a configured account credential.
    private string $authorization;

    protected function setUp(): void
    {
        $this->authorization = sprintf('LOW %s:%s', bin2hex(random_bytes(8)), bin2hex(random_bytes(8)));
    }

    public function testLookupDoesNotSendCredentialsAndRequiresExactSnapshot(): void
    {
        $url = self::URL;
        $timestamp = '20261224000000';
        $client = new WaybackClient($this->authorization, static function ($endpoint, $body, $auth) use ($url, $timestamp): array {
            self::assertSame('https://archive.org/wayback/available?url=' . rawurlencode($url), $endpoint);
            self::assertNull($auth);
            self::assertNull($body);
            return [200, null, json_encode(['url' => $url, 'archived_snapshots' => ['closest' => [
                'available' => true, 'status' => '200', 'timestamp' => $timestamp,
                'url' => "http://web.archive.org/web/$timestamp/$url",
            ]]], JSON_THROW_ON_ERROR)];
        });
        self::assertSame($timestamp, $client->latestCapture($url));
    }

    public function testSubmissionIsSentOnceAndResultComesFromItsJob(): void
    {
        $requests = [];
        $responses = ['{"job_id":"spn-test"}', '{"status":"pending"}',
            '{"job_id":"spn-test","status":"success","original_url":"https://example.org/document","timestamp":"20261225000000"}'];
        $client = new WaybackClient($this->authorization, static function ($endpoint, $body, $auth) use (&$requests, &$responses): array {
            $requests[] = [$endpoint, $body, $auth];
            return [200, null, array_shift($responses)];
        }, wait: static fn () => null);
        self::assertSame('20261225000000', $client->capture(self::URL));
        self::assertSame([
            ['https://web.archive.org/save', http_build_query(['url' => self::URL]), $this->authorization],
            ['https://web.archive.org/save/status/spn-test', null, $this->authorization],
            ['https://web.archive.org/save/status/spn-test', null, $this->authorization],
        ], $requests);
    }

    public function testMismatchAndPollTimeoutAreNotConfirmed(): void
    {
        foreach ([
            '{"job_id":"other","status":"success","original_url":"https://example.org/document","timestamp":"20261225000000"}',
            '{"status":"success","original_url":"https://example.org/other","timestamp":"20261225000000"}',
            '{"status":"pending"}',
        ] as $status) {
            $responses = ['{"job_id":"spn-test"}', $status];
            $client = new WaybackClient($this->authorization, static function () use (&$responses): array {
                return [200, null, array_shift($responses)];
            }, pollLimit: 1, wait: static fn () => null);
            self::assertNull($client->capture(self::URL));
            self::assertSame([], $responses);
        }
    }

    public function testExplicitMissAndRateLimitAreDifferentOutcomes(): void
    {
        $empty = new WaybackClient($this->authorization, static fn () => [200, null, '{"url":"https://example.org/document","archived_snapshots":{}}']);
        self::assertNull($empty->latestCapture(self::URL));
        $limited = new WaybackClient($this->authorization, static fn () => [429, '600', '']);
        try {
            $limited->latestCapture(self::URL);
            self::fail('Expected rate limit');
        } catch (ArchiveRateLimited $e) {
            self::assertSame('600', $e->retryAfter);
        }
    }

    public function testRateLimitDuringPollingDoesNotSubmitAgain(): void
    {
        $requests = [];
        $client = new WaybackClient($this->authorization, static function (string $endpoint, ?string $body) use (&$requests): array {
            $requests[] = [$endpoint, $body !== null];
            return count($requests) === 1 ? [200, null, '{"job_id":"spn-test"}'] : [429, '900', ''];
        }, wait: static fn () => null);
        try {
            $client->capture(self::URL);
            self::fail('Expected polling rate limit');
        } catch (ArchiveRateLimited $e) {
            self::assertSame('900', $e->retryAfter);
        }
        self::assertSame([
            ['https://web.archive.org/save', true],
            ['https://web.archive.org/save/status/spn-test', false],
        ], $requests);
    }

    public function testTransportRejectsUnapprovedEndpointBeforeNetworkAccess(): void
    {
        $transport = new \App\Infrastructure\Archive\WaybackHttpTransport();
        $this->expectException(\InvalidArgumentException::class);
        $transport('https://example.org/save', 'url=' . rawurlencode(self::URL), $this->authorization);
    }

    public function testLookupRejectsDifferentBookmark(): void
    {
        $client = new WaybackClient($this->authorization, static fn () => [200, null,
            '{"url":"https://example.org/document","archived_snapshots":{"closest":{"available":true,"status":"200","timestamp":"20261224000000","url":"https://web.archive.org/web/20261224000000/https://example.org/other"}}}']);
        $this->expectException(\UnexpectedValueException::class);
        $client->latestCapture(self::URL);
    }
}
