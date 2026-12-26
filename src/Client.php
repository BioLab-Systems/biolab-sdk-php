<?php

declare(strict_types=1);

namespace BioLabRun\Sdk;

use BioLabRun\Sdk\Exception\ApiException;
use BioLabRun\Sdk\Exception\BioLabException;
use BioLabRun\Sdk\Exception\ChecksumMismatchException;
use BioLabRun\Sdk\Exception\ConfigurationException;
use BioLabRun\Sdk\Exception\NetworkException;
use BioLabRun\Sdk\Exception\TimeoutException;

/**
 * A client for the BioLab.run public API.
 *
 * Records come back as associative arrays, field for field as the API sends
 * them (see the OpenAPI document at https://docs.biolab.run/development/sdks/).
 *
 * ```php
 * $biolab = new \BioLabRun\Sdk\Client();          // reads BIOLAB_API_KEY
 * foreach ($biolab->iterWorkspaces() as $ws) {
 *     echo $ws['slug'], "\n";
 * }
 * ```
 */
final class Client
{
    /** Address of the live API, biolab.run. The default. */
    public const LIVE_BASE_URL = 'https://api.biolab.run/v1';

    /** Address of the test API, test.biolab.run. */
    public const TEST_BASE_URL = 'https://test.biolab.run/api/public/v1';

    /** The API serves at most 16 MiB per ranged download. */
    public const MAX_RANGE_BYTES = 16 * 1024 * 1024;

    private const RETRY_STATUSES = [429, 500, 502, 503, 504];
    private const ALWAYS_RETRYABLE = ['GET', 'HEAD', 'PUT', 'DELETE'];
    private const MAX_BACKOFF = 8.0;

    /** The API address this client talks to, without a trailing slash. */
    public readonly string $baseUrl;

    // var_dump and print_r show private properties too, so __debugInfo leaves it out.
    private readonly string $apiKey;

    /** @var \Closure(float): void */
    private \Closure $sleep;

    /** @var \Closure(): float */
    private \Closure $random;

    /**
     * @param string|null $apiKey     An API key, `blr_…`. Read from BIOLAB_API_KEY
     *                                (BIOLAB_TEST_API_KEY with `test: true`) when left out.
     * @param bool        $test       Talk to test.biolab.run.
     * @param string|null $baseUrl    Overrides the address chosen by `$test`.
     * @param float       $timeout    Seconds each request may take, body included.
     * @param int         $maxRetries Retries after 429, 500, 502, 503 and 504; 0 turns them off.
     * @throws ConfigurationException when no key is given or found.
     */
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        bool $test = false,
        ?string $baseUrl = null,
        public readonly float $timeout = 60.0,
        public readonly int $maxRetries = 3,
    ) {
        $env = $test ? 'BIOLAB_TEST_API_KEY' : 'BIOLAB_API_KEY';
        $key = $apiKey ?? (getenv($env) ?: null);
        if ($key === null || $key === '') {
            throw new ConfigurationException("no API key: pass apiKey or set {$env}");
        }
        if ($maxRetries < 0) {
            throw new ConfigurationException('maxRetries cannot be negative');
        }
        $this->apiKey = $key;
        $this->baseUrl = rtrim($baseUrl ?? ($test ? self::TEST_BASE_URL : self::LIVE_BASE_URL), '/');
        $this->sleep = static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        $this->random = static fn (): float => mt_rand() / mt_getrandmax();
    }

    /** @return array<string, mixed> What var_dump shows: never the key, not even part of it. */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'timeout' => $this->timeout, 'maxRetries' => $this->maxRetries];
    }

    /**
     * Replaces the sleep between retries and the jitter source. For tests only.
     *
     * @internal
     * @param callable(float): void $sleep
     * @param (callable(): float)|null $random
     */
    public function setRetryClock(callable $sleep, ?callable $random = null): void
    {
        $this->sleep = \Closure::fromCallable($sleep);
        if ($random !== null) {
            $this->random = \Closure::fromCallable($random);
        }
    }

    /**
     * Check a webhook delivery and return its event. The same as {@see Webhooks::verify()}.
     *
     * @param array<string, string|list<string>> $headers
     * @return array<string, mixed>
     */
    public static function verifyWebhook(
        string $secret,
        array $headers,
        string $body,
        int $tolerance = Webhooks::DEFAULT_TOLERANCE,
        ?int $now = null,
    ): array {
        return Webhooks::verify($secret, $headers, $body, $tolerance, $now);
    }

    // ------------------------------------------------------------------ account

    /**
     * Which organisation and key this is.
     *
     * operationId: me
     *
     * @return array<string, mixed>
     */
    public function me(): array
    {
        return $this->getJson('/me');
    }

    // ------------------------------------------------------------------ workspaces

    /**
     * One page of workspaces. `$limit` is 1 to 100.
     *
     * operationId: listWorkspaces
     */
    public function listWorkspaces(?int $limit = null, ?string $after = null): Page
    {
        return $this->page($this->getJson('/workspaces', ['limit' => $limit, 'after' => $after]));
    }

    /**
     * Every workspace, fetching pages as needed.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterWorkspaces(?int $limit = null, ?string $after = null): \Generator
    {
        return $this->iterate(fn (?string $c): Page => $this->listWorkspaces($limit, $c), $after);
    }

    /**
     * One workspace by id.
     *
     * operationId: getWorkspace
     *
     * @return array<string, mixed>
     */
    public function getWorkspace(string $wsId): array
    {
        return $this->getJson('/workspaces/' . self::seg($wsId));
    }

    // ------------------------------------------------------------------ projects

    /**
     * One page of a workspace's projects.
     *
     * operationId: listProjects
     */
    public function listProjects(string $wsId, ?int $limit = null, ?string $after = null): Page
    {
        return $this->page($this->getJson('/workspaces/' . self::seg($wsId) . '/projects', ['limit' => $limit, 'after' => $after]));
    }

    /**
     * Every project of a workspace.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterProjects(string $wsId, ?int $limit = null, ?string $after = null): \Generator
    {
        return $this->iterate(fn (?string $c): Page => $this->listProjects($wsId, $limit, $c), $after);
    }

    /**
     * One project by id.
     *
     * operationId: getProject
     *
     * @return array<string, mixed>
     */
    public function getProject(string $wsId, string $prjId): array
    {
        return $this->getJson(self::projectPath($wsId, $prjId));
    }

    // ------------------------------------------------------------------ samples

    /**
     * One page of a project's samples.
     *
     * operationId: listSamples
     */
    public function listSamples(string $wsId, string $prjId, ?int $limit = null, ?string $after = null): Page
    {
        return $this->page($this->getJson(self::projectPath($wsId, $prjId) . '/samples', ['limit' => $limit, 'after' => $after]));
    }

    /**
     * Every sample of a project.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterSamples(string $wsId, string $prjId, ?int $limit = null, ?string $after = null): \Generator
    {
        return $this->iterate(fn (?string $c): Page => $this->listSamples($wsId, $prjId, $limit, $c), $after);
    }

    /**
     * Register an opaque sample accession (never a patient identifier).
     *
     * Repeating the same code returns the existing sample with `created`
     * false, so this is retried like a GET. `$analysis` is `Exome`, `Genome`
     * or `Re-annotation`.
     *
     * operationId: registerSample
     *
     * @return array{sample: array<string, mixed>, created: bool}
     */
    public function registerSample(
        string $wsId,
        string $prjId,
        string $code,
        ?string $analysis = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = ['code' => $code];
        if ($analysis !== null) {
            $body['analysis'] = $analysis;
        }
        return $this->request('POST', self::projectPath($wsId, $prjId) . '/samples', body: $body, idempotencyKey: $idempotencyKey, repeatSafe: true)->json();
    }

    /**
     * Find a sample by its exact accession.
     *
     * operationId: getSampleByCode
     *
     * @return array<string, mixed>
     */
    public function getSampleByCode(string $wsId, string $prjId, string $code): array
    {
        return $this->getJson(self::projectPath($wsId, $prjId) . '/samples/by-code', ['code' => $code]);
    }

    // ------------------------------------------------------------------ files

    /**
     * One page of a project's files in `$area` (`result` or `drive`).
     *
     * operationId: listFiles
     */
    public function listFiles(
        string $wsId,
        string $prjId,
        string $area,
        ?string $prefix = null,
        ?int $limit = null,
        ?string $after = null,
    ): Page {
        $query = ['area' => $area, 'prefix' => $prefix, 'limit' => $limit, 'after' => $after];
        return $this->page($this->getJson(self::projectPath($wsId, $prjId) . '/files', $query));
    }

    /**
     * Every file in a project's area.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterFiles(
        string $wsId,
        string $prjId,
        string $area,
        ?string $prefix = null,
        ?int $limit = null,
        ?string $after = null,
    ): \Generator {
        return $this->iterate(fn (?string $c): Page => $this->listFiles($wsId, $prjId, $area, $prefix, $limit, $c), $after);
    }

    /**
     * A file's size, generation and CRC32C.
     *
     * operationId: statFile
     *
     * @return array<string, mixed>
     */
    public function statFile(string $wsId, string $prjId, string $area, string $path): array
    {
        return $this->getJson(self::projectPath($wsId, $prjId) . '/files/stat', ['area' => $area, 'path' => $path]);
    }

    /**
     * A signed download link for one file. The link is a secret until it expires.
     *
     * operationId: linkFile
     *
     * @return array<string, mixed>
     */
    public function linkFile(string $wsId, string $prjId, string $area, string $path, ?int $expiresMinutes = null): array
    {
        $query = ['area' => $area, 'path' => $path, 'expiresMinutes' => $expiresMinutes];
        return $this->getJson(self::projectPath($wsId, $prjId) . '/files/link', $query);
    }

    /**
     * Bytes `$start` to `$end` inclusive of one generation of a file, at most 16 MiB.
     *
     * Use {@see downloadTo()} for a whole file.
     *
     * operationId: downloadFile
     */
    public function downloadFile(
        string $wsId,
        string $prjId,
        string $area,
        string $path,
        string $generation,
        int $start,
        int $end,
    ): string {
        if ($start < 0 || $end < $start) {
            throw new \InvalidArgumentException('the byte range must have 0 <= start <= end');
        }
        $wanted = $end - $start + 1;
        if ($wanted > self::MAX_RANGE_BYTES) {
            throw new \InvalidArgumentException('a byte range can be at most 16 MiB');
        }
        $resp = $this->request(
            'GET',
            self::projectPath($wsId, $prjId) . '/files/download',
            query: ['area' => $area, 'path' => $path, 'generation' => $generation],
            headers: ['Range' => "bytes={$start}-{$end}"],
        );
        // A 200 is the whole object; accept it only when it is exactly the range asked for.
        if ($resp->status !== 206 && !($resp->status === 200 && $start === 0 && strlen($resp->body) === $wanted)) {
            throw new BioLabException("expected a 206 partial answer, got {$resp->status}");
        }
        if (strlen($resp->body) > $wanted) {
            throw new BioLabException('the API sent more bytes than the range asked for');
        }
        return $resp->body;
    }

    /**
     * Download a whole file to a path or an open stream, and check its CRC32C.
     *
     * Every range is pinned to the generation statFile reported, so a file
     * replaced mid-download fails (412) rather than mixing versions. A path is
     * written as `<dest>.part` and renamed only once the checksum matches; a
     * stream is written as the bytes arrive.
     *
     * @param string|resource $dest
     * @return array<string, mixed> The file's metadata.
     * @throws ChecksumMismatchException when the CRC32C differs.
     */
    public function downloadTo(
        string $wsId,
        string $prjId,
        string $area,
        string $path,
        mixed $dest,
        int $chunkSize = self::MAX_RANGE_BYTES,
    ): array {
        if ($chunkSize < 1 || $chunkSize > self::MAX_RANGE_BYTES) {
            throw new \InvalidArgumentException('chunkSize must be between 1 byte and 16 MiB');
        }
        $info = $this->statFile($wsId, $prjId, $area, $path);
        if (!isset($info['generation'], $info['size'])) {
            throw new BioLabException("the API did not report the file's generation and size");
        }
        if (is_string($dest)) {
            $part = $dest . '.part';
            $fh = fopen($part, 'wb');
            if ($fh === false) {
                throw new BioLabException("cannot write {$part}");
            }
            try {
                $this->downloadInto($wsId, $prjId, $area, $path, $info, $fh, $chunkSize);
                fclose($fh);
                $fh = null;
                if (!rename($part, $dest)) {
                    throw new BioLabException("cannot rename {$part} to {$dest}");
                }
            } catch (\Throwable $e) {
                if (is_resource($fh)) {
                    fclose($fh);
                }
                // Only the partial file this call created is removed.
                @unlink($part);
                throw $e;
            }
        } elseif (is_resource($dest)) {
            $this->downloadInto($wsId, $prjId, $area, $path, $info, $dest, $chunkSize);
        } else {
            throw new \InvalidArgumentException('dest must be a path or a stream resource');
        }
        return $info;
    }

    /**
     * @param array<string, mixed> $info
     * @param resource $out
     */
    private function downloadInto(string $wsId, string $prjId, string $area, string $path, array $info, $out, int $chunkSize): void
    {
        $size = (int) $info['size'];
        $generation = (string) $info['generation'];
        $crc = hash_init('crc32c');
        $offset = 0;
        while ($offset < $size) {
            $end = min($offset + $chunkSize, $size) - 1;
            $data = $this->downloadFile($wsId, $prjId, $area, $path, $generation, $offset, $end);
            if ($data === '') {
                throw new BioLabException("the API sent no bytes at offset {$offset}");
            }
            hash_update($crc, $data);
            if (fwrite($out, $data) !== strlen($data)) {
                throw new BioLabException('could not write the downloaded bytes');
            }
            $offset += strlen($data);
        }
        $actual = hash_final($crc);
        if (!empty($info['crc32c']) && $actual !== strtolower((string) $info['crc32c'])) {
            throw new ChecksumMismatchException(strtolower((string) $info['crc32c']), $actual);
        }
    }

    // ------------------------------------------------------------------ uploads

    /** @return array<string, mixed> */
    private static function uploadBody(
        string $area,
        int $size,
        string $crc32c,
        string $sha256,
        ?string $path,
        ?string $code,
        ?string $name,
        ?string $transferId = null,
    ): array {
        $body = ['area' => $area, 'size' => $size, 'crc32c' => $crc32c, 'sha256' => $sha256];
        if ($area === 'drive') {
            if ($path === null || $path === '') {
                throw new \InvalidArgumentException('a drive upload needs path');
            }
            $body['path'] = $path;
        } elseif ($area === 'sample') {
            if ($code === null || $code === '' || $name === null || $name === '') {
                throw new \InvalidArgumentException('a sample upload needs code and name');
            }
            $body['code'] = $code;
            $body['name'] = $name;
        } else {
            throw new \InvalidArgumentException('area must be "drive" or "sample"');
        }
        if ($transferId !== null) {
            $body['transferId'] = $transferId;
        }
        return $body;
    }

    /**
     * Start, or recover, a resumable upload.
     *
     * A drive upload gives `$path`; a sample FASTQ gives `$code` and `$name`.
     * `$crc32c` and `$sha256` are lowercase hex of the whole file. The
     * answer's `sessionUrl` is a secret storage address: send the bytes there
     * yourself (that PUT is not in this SDK version) and never send the API
     * key to it.
     *
     * operationId: startUpload
     *
     * @return array<string, mixed> `state` is `uploading` or `complete`.
     */
    public function startUpload(
        string $wsId,
        string $prjId,
        string $area,
        int $size,
        string $crc32c,
        string $sha256,
        ?string $path = null,
        ?string $code = null,
        ?string $name = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = self::uploadBody($area, $size, $crc32c, $sha256, $path, $code, $name);
        return $this->request('POST', self::projectPath($wsId, $prjId) . '/uploads/start', body: $body, idempotencyKey: $idempotencyKey, repeatSafe: true)->json();
    }

    /**
     * Recover an upload's progress; carry on from the answer's `offset`.
     *
     * operationId: resumeUpload
     *
     * @return array<string, mixed>
     */
    public function resumeUpload(
        string $wsId,
        string $prjId,
        string $area,
        int $size,
        string $crc32c,
        string $sha256,
        string $transferId,
        ?string $path = null,
        ?string $code = null,
        ?string $name = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = self::uploadBody($area, $size, $crc32c, $sha256, $path, $code, $name, $transferId);
        return $this->request('POST', self::projectPath($wsId, $prjId) . '/uploads/resume', body: $body, idempotencyKey: $idempotencyKey, repeatSafe: true)->json();
    }

    /**
     * Confirm that every byte arrived; the API checks size and CRC32C.
     *
     * operationId: confirmUpload
     *
     * @return array<string, mixed>
     */
    public function confirmUpload(
        string $wsId,
        string $prjId,
        string $area,
        int $size,
        string $crc32c,
        string $sha256,
        string $transferId,
        ?string $path = null,
        ?string $code = null,
        ?string $name = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = self::uploadBody($area, $size, $crc32c, $sha256, $path, $code, $name, $transferId);
        return $this->request('POST', self::projectPath($wsId, $prjId) . '/uploads/confirm', body: $body, idempotencyKey: $idempotencyKey, repeatSafe: true)->json();
    }

    // ------------------------------------------------------------------ runs

    /**
     * One page of a project's pipeline runs, newest first.
     *
     * operationId: listRuns
     */
    public function listRuns(string $wsId, string $prjId, ?int $limit = null, ?string $after = null): Page
    {
        return $this->page($this->getJson(self::projectPath($wsId, $prjId) . '/runs', ['limit' => $limit, 'after' => $after]));
    }

    /**
     * Every run of a project, newest first.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterRuns(string $wsId, string $prjId, ?int $limit = null, ?string $after = null): \Generator
    {
        return $this->iterate(fn (?string $c): Page => $this->listRuns($wsId, $prjId, $limit, $c), $after);
    }

    /**
     * A pipeline run by its number, for example `R-0003`.
     *
     * operationId: getRun
     *
     * @return array<string, mixed>
     */
    public function getRun(string $ref): array
    {
        return $this->getJson('/runs/' . self::seg($ref));
    }

    // ------------------------------------------------------------------ events

    /**
     * One page of events, oldest first. Keep `last` to poll for newer ones.
     *
     * operationId: listEvents
     */
    public function listEvents(?int $limit = null, ?string $after = null, ?string $type = null): Page
    {
        $obj = $this->getJson('/events', ['limit' => $limit, 'after' => $after, 'type' => $type]);
        return new Page(array_values($obj['data'] ?? []), $obj['next'] ?? null, $obj['last'] ?? null);
    }

    /**
     * Every event after `$after`, oldest first.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterEvents(?int $limit = null, ?string $after = null, ?string $type = null): \Generator
    {
        return $this->iterate(fn (?string $c): Page => $this->listEvents($limit, $c, $type), $after);
    }

    // ------------------------------------------------------------------ webhooks

    /**
     * One page of webhook endpoints.
     *
     * operationId: listWebhooks
     */
    public function listWebhooks(?int $limit = null, ?string $after = null): Page
    {
        return $this->page($this->getJson('/webhooks', ['limit' => $limit, 'after' => $after]));
    }

    /**
     * Every webhook endpoint.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterWebhooks(?int $limit = null, ?string $after = null): \Generator
    {
        return $this->iterate(fn (?string $c): Page => $this->listWebhooks($limit, $c), $after);
    }

    /**
     * Add a webhook endpoint. Store `secret` now: the API shows it only once.
     *
     * operationId: createWebhook
     *
     * @param list<string> $events
     * @param array{workspaceIds?: list<string>, projects?: list<array{workspaceId?: string, projectId?: string}>}|null $links
     * @return array<string, mixed>
     */
    public function createWebhook(
        string $name,
        string $url,
        array $events,
        ?array $links = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = ['name' => $name, 'url' => $url, 'events' => array_values($events)];
        if ($links !== null) {
            $body['links'] = $links;
        }
        return $this->request('POST', '/webhooks', body: $body, idempotencyKey: $idempotencyKey)->json();
    }

    /**
     * One webhook endpoint by id.
     *
     * operationId: getWebhook
     *
     * @return array<string, mixed>
     */
    public function getWebhook(string $whkId): array
    {
        return $this->getJson('/webhooks/' . self::seg($whkId));
    }

    /**
     * Change a webhook endpoint; only the arguments given are sent.
     *
     * operationId: updateWebhook
     *
     * @param list<string>|null $events
     * @param array<string, mixed>|null $links
     * @return array<string, mixed>
     */
    public function updateWebhook(
        string $whkId,
        ?string $name = null,
        ?string $url = null,
        ?array $events = null,
        ?bool $enabled = null,
        ?array $links = null,
        ?string $idempotencyKey = null,
    ): array {
        $body = array_filter(
            ['name' => $name, 'url' => $url, 'events' => $events === null ? null : array_values($events), 'enabled' => $enabled, 'links' => $links],
            static fn ($v): bool => $v !== null,
        );
        return $this->request('PATCH', '/webhooks/' . self::seg($whkId), body: $body, idempotencyKey: $idempotencyKey)->json();
    }

    /**
     * Delete a webhook endpoint.
     *
     * operationId: deleteWebhook
     */
    public function deleteWebhook(string $whkId): void
    {
        $this->request('DELETE', '/webhooks/' . self::seg($whkId));
    }

    /**
     * Send a `webhook.test` event to the endpoint now.
     *
     * operationId: sendTestEvent
     *
     * @return array<string, mixed> The delivery.
     */
    public function sendTestEvent(string $whkId, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/webhooks/' . self::seg($whkId) . '/test', idempotencyKey: $idempotencyKey)->json();
    }

    /**
     * Make a new signing secret, shown this once in `secret`.
     *
     * operationId: rotateWebhookSecret
     *
     * @return array<string, mixed>
     */
    public function rotateWebhookSecret(string $whkId, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/webhooks/' . self::seg($whkId) . '/rotate-secret', idempotencyKey: $idempotencyKey)->json();
    }

    /**
     * One page of an endpoint's deliveries, newest first.
     *
     * operationId: listDeliveries
     */
    public function listDeliveries(string $whkId, ?int $limit = null, ?string $after = null): Page
    {
        return $this->page($this->getJson('/webhooks/' . self::seg($whkId) . '/deliveries', ['limit' => $limit, 'after' => $after]));
    }

    /**
     * Every delivery of an endpoint.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterDeliveries(string $whkId, ?int $limit = null, ?string $after = null): \Generator
    {
        return $this->iterate(fn (?string $c): Page => $this->listDeliveries($whkId, $limit, $c), $after);
    }

    /**
     * Deliver an event to the endpoint again.
     *
     * operationId: redeliver
     *
     * @return array<string, mixed> The delivery.
     */
    public function redeliver(string $whkId, string $evtId, ?string $idempotencyKey = null): array
    {
        $path = '/webhooks/' . self::seg($whkId) . '/deliveries/' . self::seg($evtId) . '/redeliver';
        return $this->request('POST', $path, idempotencyKey: $idempotencyKey)->json();
    }

    // ------------------------------------------------------------------ transport

    private static function seg(string $value): string
    {
        // rawurlencode encodes '/' and '?', so an id or run ref cannot change the route.
        return rawurlencode($value);
    }

    private static function projectPath(string $wsId, string $prjId): string
    {
        return '/workspaces/' . self::seg($wsId) . '/projects/' . self::seg($prjId);
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array<string, mixed>
     */
    private function getJson(string $path, array $query = []): array
    {
        return $this->request('GET', $path, query: $query)->json();
    }

    /** @param array<string, mixed> $obj */
    private function page(array $obj): Page
    {
        return new Page(array_values($obj['data'] ?? []), $obj['next'] ?? null);
    }

    /**
     * @param \Closure(?string): Page $fetch
     * @return \Generator<int, array<string, mixed>>
     */
    private function iterate(\Closure $fetch, ?string $after): \Generator
    {
        $cursor = $after;
        while (true) {
            $page = $fetch($cursor);
            yield from $page->data;
            if ($page->next === null || $page->next === '') {
                return;
            }
            if ($page->next === $cursor) {
                throw new BioLabException('the API returned the same page cursor twice');
            }
            $cursor = $page->next;
        }
    }

    /**
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     */
    private function request(
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        array $headers = [],
        ?string $idempotencyKey = null,
        bool $repeatSafe = false,
    ): Response {
        $url = $this->baseUrl . $path;
        $query = array_filter($query, static fn ($v): bool => $v !== null);
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $all = [
            'Accept' => 'application/json',
            'User-Agent' => 'biolab-sdk-php/' . Version::VERSION,
        ];
        $payload = null;
        if ($body !== null) {
            // An empty array would encode as [], and the API wants an object.
            $payload = json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $all['Content-Type'] = 'application/json';
        }
        if ($idempotencyKey !== null) {
            $all['Idempotency-Key'] = $idempotencyKey;
        }
        $all = array_merge($all, $headers);

        // A POST or PATCH is repeated only when the server cannot act twice:
        // the caller gave an idempotency key, or the API documents it as safe.
        $retryable = in_array($method, self::ALWAYS_RETRYABLE, true) || $idempotencyKey !== null || $repeatSafe;
        $attempt = 0;
        while (true) {
            $resp = $this->sendOnce($method, $url, $all, $payload, $path);
            if ($resp->status >= 200 && $resp->status < 300) {
                return $resp;
            }
            if ($retryable && in_array($resp->status, self::RETRY_STATUSES, true) && $attempt < $this->maxRetries) {
                ($this->sleep)($this->delay($attempt, $resp));
                $attempt++;
                continue;
            }
            throw self::error($resp);
        }
    }

    /** @param array<string, string> $headers */
    private function sendOnce(string $method, string $url, array $headers, ?string $payload, string $path): Response
    {
        $ch = curl_init();
        $received = [];
        // The key is added here, not passed in, so it never appears among the
        // arguments of a stack trace.
        $lines = ['Authorization: Bearer ' . $this->apiKey];
        foreach ($headers as $k => $v) {
            $lines[] = "{$k}: {$v}";
        }
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            // Redirects are never followed, so the key cannot reach another host.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => (int) round($this->timeout * 1000),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                } elseif (str_starts_with($line, 'HTTP/')) {
                    // A new status line (after a 100 Continue) starts a new header block.
                    $received = [];
                }
                return strlen($line);
            },
        ];
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        } elseif ($method === 'POST' || $method === 'PATCH') {
            $options[CURLOPT_POSTFIELDS] = '';
        }
        curl_setopt_array($ch, $options);
        $result = curl_exec($ch);
        if ($result === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            curl_close($ch);
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new TimeoutException("{$method} {$path}: no answer within {$this->timeout} s");
            }
            throw new NetworkException("{$method} {$path}: {$error}");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return new Response($status, $received, (string) $result);
    }

    private function delay(int $attempt, Response $resp): float
    {
        $given = $resp->headers['retry-after'] ?? null;
        if ($given !== null && $given !== '') {
            if (is_numeric($given)) {
                return max(0.0, (float) $given);
            }
            $when = strtotime($given);
            if ($when !== false) {
                return max(0.0, (float) ($when - time()));
            }
        }
        // Jitter keeps many clients that failed together from retrying in step.
        $cap = min(self::MAX_BACKOFF, 0.5 * (2 ** $attempt));
        return $cap * (0.5 + 0.5 * ($this->random)());
    }

    private static function error(Response $resp): ApiException
    {
        $info = [];
        $parsed = json_decode($resp->body, true);
        if (is_array($parsed) && isset($parsed['error']) && is_array($parsed['error'])) {
            $info = $parsed['error'];
        }
        return new ApiException(
            status: $resp->status,
            errorCode: (string) ($info['code'] ?? "http_{$resp->status}"),
            message: (string) ($info['message'] ?? "HTTP {$resp->status}"),
            field: isset($info['field']) ? (string) $info['field'] : null,
            requestId: isset($info['requestId']) ? (string) $info['requestId'] : ($resp->headers['x-request-id'] ?? null),
        );
    }
}
