<?php

declare(strict_types=1);

namespace BioLabRun\Sdk\Tests;

use BioLabRun\Sdk\Client;
use BioLabRun\Sdk\Exception\WebhookVerificationException;
use BioLabRun\Sdk\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhooksTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function cases(): iterable
    {
        $data = json_decode((string) file_get_contents(TestServer::sharedRoot() . '/testdata/webhooks.json'), true);
        foreach ($data['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function testSharedCase(array $case): void
    {
        $headers = [
            'Webhook-Id' => $case['id'],
            'webhook-timestamp' => (string) $case['timestamp'],
            'WEBHOOK-SIGNATURE' => $case['signature'],
        ];
        if ($case['valid']) {
            $event = Webhooks::verify($case['secret'], $headers, $case['body'], now: $case['now']);
            $this->assertSame(json_decode($case['body'], true), $event);
        } else {
            $this->expectException(WebhookVerificationException::class);
            Webhooks::verify($case['secret'], $headers, $case['body'], now: $case['now']);
        }
    }

    public function testMissingHeader(): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('missing webhook-signature header');
        Client::verifyWebhook('whsec_AAAA', ['webhook-id' => 'x', 'webhook-timestamp' => '1'], '{}', now: 1);
    }

    public function testListHeaderValues(): void
    {
        $case = iterator_to_array(self::cases())['valid'][0];
        $headers = ['webhook-id' => [$case['id']], 'webhook-timestamp' => [(string) $case['timestamp']], 'webhook-signature' => [$case['signature']]];
        $this->assertSame('evt_1', Webhooks::verify($case['secret'], $headers, $case['body'], now: $case['now'])['id']);
    }
}
