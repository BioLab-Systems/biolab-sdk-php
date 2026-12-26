<?php

declare(strict_types=1);

namespace BioLabRun\Sdk;

use BioLabRun\Sdk\Exception\WebhookVerificationException;

/**
 * Checking the signatures BioLab.run puts on webhook deliveries.
 *
 * The portal signs as Standard Webhooks describes: HMAC-SHA256 over
 * `<webhook-id>.<webhook-timestamp>.<raw body>` with the bytes after `whsec_`,
 * sent as one or more `v1,<base64>` in `webhook-signature`.
 */
final class Webhooks
{
    public const DEFAULT_TOLERANCE = 300;

    /**
     * Check a webhook delivery and return its event.
     *
     * `$body` must be the raw request body exactly as received (for example
     * `file_get_contents('php://input')`): decoding and re-encoding JSON
     * changes the bytes and breaks the signature.
     *
     * @param array<string, string|list<string>> $headers Request headers in any casing.
     * @param int|null $now Unix seconds standing in for the clock, for tests.
     * @return array<string, mixed> The event.
     * @throws WebhookVerificationException when a header is missing, the timestamp is
     *         more than `$tolerance` seconds from now, no `v1` signature matches,
     *         or the body is not a JSON object.
     */
    public static function verify(
        string $secret,
        array $headers,
        string $body,
        int $tolerance = self::DEFAULT_TOLERANCE,
        ?int $now = null,
    ): array {
        $msgId = self::header($headers, 'webhook-id');
        $stamp = trim(self::header($headers, 'webhook-timestamp'));
        $signatures = self::header($headers, 'webhook-signature');

        if (preg_match('/^-?[0-9]+$/', $stamp) !== 1) {
            throw new WebhookVerificationException('webhook-timestamp is not a whole number of seconds');
        }
        $current = $now ?? time();
        // A window on both sides limits replays of an old delivery and refuses
        // one stamped in the future by a wrong clock.
        if (abs($current - (int) $stamp) > $tolerance) {
            throw new WebhookVerificationException('webhook-timestamp is outside the allowed tolerance');
        }

        $encoded = str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret;
        $key = base64_decode($encoded, true);
        if ($key === false) {
            throw new WebhookVerificationException('the webhook secret is not valid base64');
        }
        // Sign the header text as sent, not a re-formatted number, as the sender did.
        $expected = base64_encode(hash_hmac('sha256', $msgId . '.' . $stamp . '.' . $body, $key, true));

        $matched = false;
        foreach (preg_split('/\s+/', trim($signatures)) ?: [] as $part) {
            [$version, $value] = array_pad(explode(',', $part, 2), 2, '');
            if ($version !== 'v1' || $value === '') {
                continue;
            }
            // Check every candidate rather than stopping early, so the time taken
            // says nothing about which one matched.
            if (hash_equals($expected, $value)) {
                $matched = true;
            }
        }
        if (!$matched) {
            throw new WebhookVerificationException('no webhook signature matches');
        }

        try {
            // Decode as objects first: an empty JSON object and an empty list both
            // become [] as arrays, and only an object is an event.
            $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new WebhookVerificationException('the webhook body is not JSON');
        }
        if (!$decoded instanceof \stdClass) {
            throw new WebhookVerificationException('the webhook body is not a JSON object');
        }
        $event = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        return $event;
    }

    /** @param array<string, string|list<string>> $headers */
    private static function header(array $headers, string $name): string
    {
        // Frameworks hand headers over in every casing, and some as lists.
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                return is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
            }
        }
        throw new WebhookVerificationException("missing {$name} header");
    }
}
