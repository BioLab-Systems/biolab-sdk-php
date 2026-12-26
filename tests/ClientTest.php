<?php

declare(strict_types=1);

namespace BioLabRun\Sdk\Tests;

use BioLabRun\Sdk\Client;
use BioLabRun\Sdk\Exception\ApiException;
use BioLabRun\Sdk\Exception\BioLabException;
use BioLabRun\Sdk\Exception\ConfigurationException;
use BioLabRun\Sdk\Exception\NetworkException;
use BioLabRun\Sdk\Exception\TimeoutException;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private Client $client;
    /** @var list<float> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        $base = TestServer::start();
        TestServer::control('/__control/reset');
        $this->client = new Client(TestServer::KEY, baseUrl: $base . '/v1', timeout: 10);
        $this->sleeps = [];
        $this->client->setRetryClock(function (float $s): void {
            $this->sleeps[] = $s;
        });
    }

    /** @return array<string, mixed> */
    private static function last(): array
    {
        $log = TestServer::log();
        return $log[count($log) - 1];
    }

    public function testMeSendsKeyAndUserAgent(): void
    {
        $me = $this->client->me();
        $this->assertSame('testlab', $me['organisation']['slug']);
        $this->assertSame(['read', 'webhooks'], $me['key']['scopes']);
        $entry = self::last();
        $this->assertSame('/v1/me', $entry['path']);
        $this->assertSame('Bearer blr_test_key', $entry['authorization']);
        $this->assertSame('biolab-sdk-php/0.1.0', $entry['userAgent']);
    }

    public function testListFirstPage(): void
    {
        $page = $this->client->listWorkspaces(limit: 1);
        $this->assertSame(['ws_1'], array_column($page->data, 'id'));
        $this->assertSame('p2', $page->next);
        $this->assertSame(2, $page->data[0]['sampleCount']);
        $this->assertSame(['limit' => '1'], self::last()['query']);
    }

    public function testIteratorFollowsNext(): void
    {
        $runs = iterator_to_array($this->client->iterRuns('ws_1', 'prj_1'), false);
        $this->assertSame(['R-0001', 'R-0002'], array_column($runs, 'ref'));
        $this->assertSame([[], ['after' => 'p2']], array_column(TestServer::log(), 'query'));
        $this->assertSame(['ws_1', 'ws_2'], array_column(iterator_to_array($this->client->iterWorkspaces(), false), 'id'));
        $this->assertCount(2, iterator_to_array($this->client->iterSamples('ws_1', 'prj_1'), false));
        $this->assertCount(2, iterator_to_array($this->client->iterFiles('ws_1', 'prj_1', 'result'), false));
        $this->assertCount(2, iterator_to_array($this->client->iterDeliveries('whk_1'), false));
        $this->assertCount(2, iterator_to_array($this->client->iterProjects('ws_1'), false));
        $this->assertCount(1, iterator_to_array($this->client->iterWebhooks(), false));
    }

    public function testEventsHaveLast(): void
    {
        $page = $this->client->listEvents(type: 'run.finished');
        $this->assertSame('evt_1', $page->last);
        $this->assertSame('p2', $page->next);
        $this->assertSame(['evt_1', 'evt_2'], array_column(iterator_to_array($this->client->iterEvents(), false), 'id'));
    }

    public function testPathParameterIsUrlEncoded(): void
    {
        $run = $this->client->getRun('R 1/2?x');
        $this->assertSame('/v1/runs/R%201%2F2%3Fx', self::last()['path']);
        $this->assertSame('R%201%2F2%3Fx', $run['ref']);
    }

    public function testQueryParameters(): void
    {
        $f = $this->client->statFile('ws_1', 'prj_1', 'result', 'out/a b&c.txt');
        $this->assertSame('out/a b&c.txt', $f['path']);
        $this->assertSame(['area' => 'result', 'path' => 'out/a b&c.txt'], self::last()['query']);
        $this->assertSame('S-0009', $this->client->getSampleByCode('ws_1', 'prj_1', 'S-0009')['code']);
        $link = $this->client->linkFile('ws_1', 'prj_1', 'result', 'x', expiresMinutes: 5);
        $this->assertSame('5', self::last()['query']['expiresMinutes']);
        $this->assertSame('https://storage.example.com/signed', $link['url']);
    }

    public function testPostBody(): void
    {
        $reg = $this->client->registerSample('ws_1', 'prj_1', 'LAB-42', analysis: 'Exome');
        $this->assertTrue($reg['created']);
        $this->assertSame('LAB-42', $reg['sample']['code']);
        $entry = self::last();
        $this->assertSame('POST', $entry['method']);
        $this->assertSame('/v1/workspaces/ws_1/projects/prj_1/samples', $entry['path']);
        $this->assertSame(['code' => 'LAB-42', 'analysis' => 'Exome'], $entry['body']);
    }

    public function testNotFound(): void
    {
        try {
            $this->client->getWorkspace('ws_missing');
            $this->fail('expected an ApiException');
        } catch (ApiException $e) {
            $this->assertSame(404, $e->status);
            $this->assertSame('not_found', $e->errorCode);
            $this->assertSame('req_test', $e->requestId);
            $this->assertSame('No such record.', $e->getMessage());
        }
    }

    public function testWrongKey(): void
    {
        $client = new Client('blr_wrong_secret', baseUrl: TestServer::start() . '/v1');
        try {
            $client->me();
            $this->fail('expected an ApiException');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->status);
            $this->assertSame('unauthorized', $e->errorCode);
            $this->assertStringNotContainsString('blr_wrong_secret', (string) $e);
        }
        $this->assertStringNotContainsString('blr_wrong_secret', print_r($client, true));
        ob_start();
        var_dump($client);
        $this->assertStringNotContainsString('blr_wrong_secret', (string) ob_get_clean());
    }

    public function testRetriesThenSucceeds(): void
    {
        TestServer::control('/__control/fail?status=429&count=2');
        $this->assertSame('org_1', $this->client->me()['organisation']['id']);
        $this->assertCount(3, TestServer::log());
        $this->assertSame([0.0, 0.0], $this->sleeps); // Retry-After: 0
    }

    public function testRetries5xx(): void
    {
        TestServer::control('/__control/fail?status=503&count=3');
        $this->assertSame('prj_1', $this->client->getProject('ws_1', 'prj_1')['id']);
        $this->assertCount(4, TestServer::log());
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        TestServer::control('/__control/fail?status=500&count=4');
        try {
            $this->client->me();
            $this->fail('expected an ApiException');
        } catch (ApiException $e) {
            $this->assertSame(500, $e->status);
        }
        $this->assertCount(4, TestServer::log());
    }

    public function testNoRetriesWhenOff(): void
    {
        $client = new Client(TestServer::KEY, baseUrl: TestServer::start() . '/v1', maxRetries: 0);
        TestServer::control('/__control/fail?status=429&count=2');
        try {
            $client->me();
            $this->fail('expected an ApiException');
        } catch (ApiException $e) {
            $this->assertSame(429, $e->status);
            $this->assertSame('rate_limited', $e->errorCode);
        }
        $this->assertCount(1, TestServer::log());
    }

    public function testPostWithoutKeyIsNotRetried(): void
    {
        TestServer::control('/__control/fail?status=503&count=1');
        try {
            $this->client->createWebhook('LIMS', 'https://example.com/hook', ['run.finished']);
            $this->fail('expected an ApiException');
        } catch (ApiException) {
        }
        $this->assertCount(1, TestServer::log());
    }

    public function testPostWithIdempotencyKeyIsRetried(): void
    {
        TestServer::control('/__control/fail?status=503&count=1');
        $whk = $this->client->createWebhook('LIMS', 'https://example.com/hook', ['run.finished'], links: ['workspaceIds' => ['ws_1']], idempotencyKey: 'idem-1');
        $this->assertStringStartsWith('whsec_', $whk['secret']);
        $log = TestServer::log();
        $this->assertCount(2, $log);
        $this->assertSame('idem-1', $log[1]['idempotencyKey']);
        $this->assertSame(['workspaceIds' => ['ws_1']], $log[1]['body']['links']);
    }

    public function testSafePostIsRetried(): void
    {
        TestServer::control('/__control/fail?status=429&count=1');
        $state = $this->client->startUpload('ws_1', 'prj_1', area: 'drive', size: 5, crc32c: '9a71bb4c', sha256: str_repeat('0', 64), path: 'in/a.txt');
        $this->assertSame('uploading', $state['state']);
        $this->assertSame(0, $state['offset']);
        $this->assertCount(2, TestServer::log());
    }

    public function testUploadOperations(): void
    {
        $common = ['area' => 'sample', 'size' => 5, 'crc32c' => '9a71bb4c', 'sha256' => str_repeat('0', 64), 'code' => 'S-0001', 'name' => 'S-0001_R1.fastq.gz'];
        $resumed = $this->client->resumeUpload('ws_1', 'prj_1', ...$common, transferId: 'trf_9');
        $this->assertSame('trf_9', $resumed['transferId']);
        $this->assertSame(2, $resumed['offset']);
        $done = $this->client->confirmUpload('ws_1', 'prj_1', ...$common, transferId: 'trf_9');
        $this->assertSame('complete', $done['state']);
        $this->assertTrue($done['ready']);
        $body = self::last()['body'];
        $this->assertSame('trf_9', $body['transferId']);
        $this->assertSame('S-0001_R1.fastq.gz', $body['name']);
        $this->expectException(\InvalidArgumentException::class);
        $this->client->startUpload('ws_1', 'prj_1', area: 'drive', size: 1, crc32c: '00000000', sha256: str_repeat('0', 64));
    }

    public function testWebhookOperations(): void
    {
        $this->assertSame(['state' => 'healthy'], $this->client->getWebhook('whk_1')['health']);
        $updated = $this->client->updateWebhook('whk_1', name: 'New', enabled: false);
        $this->assertSame('New', $updated['name']);
        $this->assertSame(['name' => 'New', 'enabled' => false], self::last()['body']);
        $this->client->deleteWebhook('whk_1');
        $this->assertSame('DELETE', self::last()['method']);
        $this->assertSame('evt_test', $this->client->sendTestEvent('whk_1')['eventId']);
        $this->assertStringStartsWith('whsec_B', $this->client->rotateWebhookSecret('whk_1')['secret']);
        $this->assertSame('evt_7', $this->client->redeliver('whk_1', 'evt_7')['eventId']);
        $this->assertSame('/v1/webhooks/whk_1/deliveries/evt_7/redeliver', self::last()['path']);
    }

    public function testDownloadRange(): void
    {
        $data = $this->client->downloadFile('ws_1', 'prj_1', 'result', 'out/file1.txt', '1700000000000000', 1, 3);
        $this->assertSame('ell', $data);
        $entry = self::last();
        $this->assertSame('bytes=1-3', $entry['range']);
        $this->assertSame('1700000000000000', $entry['query']['generation']);
    }

    public function testDownloadWholeFile(): void
    {
        $dir = sys_get_temp_dir() . '/biolab-php-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $dest = $dir . '/file1.txt';
            $info = $this->client->downloadTo('ws_1', 'prj_1', 'result', 'out/file1.txt', $dest, chunkSize: 2);
            $this->assertSame('hello', file_get_contents($dest));
            $this->assertSame(['file1.txt'], array_values(array_diff(scandir($dir), ['.', '..'])));
            $this->assertSame('9a71bb4c', $info['crc32c']);
            $ranges = array_values(array_filter(array_column(TestServer::log(), 'range')));
            $this->assertSame(['bytes=0-1', 'bytes=2-3', 'bytes=4-4'], $ranges);
            unlink($dest);
        } finally {
            rmdir($dir);
        }
        $stream = fopen('php://memory', 'w+b');
        $this->client->downloadTo('ws_1', 'prj_1', 'result', 'out/file1.txt', $stream);
        rewind($stream);
        $this->assertSame('hello', stream_get_contents($stream));
    }

    public function testNetworkError(): void
    {
        $client = new Client(TestServer::KEY, baseUrl: 'http://127.0.0.1:1/v1', timeout: 5);
        $this->expectException(NetworkException::class);
        $client->me();
    }

    public function testTimeoutIsItsOwnError(): void
    {
        // A socket that accepts the connection and never answers.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($server, false), strrpos((string) stream_socket_get_name($server, false), ':') + 1);
        try {
            $client = new Client(TestServer::KEY, baseUrl: "http://127.0.0.1:{$port}/v1", timeout: 0.3);
            $this->expectException(TimeoutException::class);
            $client->me();
        } finally {
            fclose($server);
        }
    }

    public function testKeyFromEnvironment(): void
    {
        putenv('BIOLAB_API_KEY=blr_env');
        try {
            $this->assertSame(Client::LIVE_BASE_URL, (new Client())->baseUrl);
        } finally {
            putenv('BIOLAB_API_KEY');
        }
    }

    public function testMissingKeyFailsAtConstruction(): void
    {
        putenv('BIOLAB_API_KEY');
        putenv('BIOLAB_TEST_API_KEY');
        foreach ([false, true] as $test) {
            try {
                new Client(test: $test);
                $this->fail('expected a ConfigurationException');
            } catch (ConfigurationException $e) {
                $this->assertInstanceOf(BioLabException::class, $e);
            }
        }
    }

    public function testBaseUrls(): void
    {
        $this->assertSame('https://api.biolab.run/v1', (new Client('blr_x'))->baseUrl);
        $this->assertSame('https://test.biolab.run/api/public/v1', (new Client('blr_x', test: true))->baseUrl);
        $this->assertSame('http://h/v1', (new Client('blr_x', baseUrl: 'http://h/v1/'))->baseUrl);
    }

    public function testBackoffWithoutRetryAfter(): void
    {
        $client = new Client('blr_x');
        $client->setRetryClock(static function (float $s): void {
        }, static fn (): float => 1.0);
        // The stand-in always sends Retry-After, so the backoff is checked directly.
        $delay = new \ReflectionMethod($client, 'delay');
        $resp = new \BioLabRun\Sdk\Response(503, [], '');
        $this->assertSame([0.5, 1.0, 2.0, 4.0, 8.0, 8.0], array_map(static fn (int $a): float => $delay->invoke($client, $a, $resp), range(0, 5)));
        $this->assertSame(3.0, $delay->invoke($client, 0, new \BioLabRun\Sdk\Response(429, ['retry-after' => '3'], '')));
    }
}
