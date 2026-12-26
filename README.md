# BioLab.run SDK for PHP

The PHP client for the [BioLab.run public API](https://docs.biolab.run/development/api/):
workspaces, projects, samples, project files and uploads, pipeline runs, events
and webhooks. Version 0.1.0. Needs PHP 8.1 or later with the `curl` and `json`
extensions; no other packages.

## Install

```sh
composer require biolabrun/sdk
```

## Example

```php
$biolab = new \BioLabRun\Sdk\Client();                       // reads BIOLAB_API_KEY
$page = $biolab->listWorkspaces(limit: 10);                  // one page: $page->data, $page->next
foreach ($biolab->iterRuns('ws_1', 'prj_1') as $run) { echo $run['ref'], ' ', $run['state'], "\n"; }
$event = \BioLabRun\Sdk\Webhooks::verify($secret, getallheaders(), file_get_contents('php://input'));
echo $event['type'], "\n";
```

## The client

- `new Client()` throws `ConfigurationException` at once when there is no
  key: pass `apiKey:`, or set `BIOLAB_API_KEY`. `test: true` selects
  `https://test.biolab.run/api/public/v1` and reads `BIOLAB_TEST_API_KEY`
  instead; `baseUrl:` overrides both. `timeout:` is in seconds (60 by
  default) and `maxRetries:` is 3 by default (0 turns retries off).
- There is one method per API operation (27), named as the operation
  (`listWorkspaces`, `getRun`, `registerSample`, …). Path parameters come
  first; query parameters and body fields are named arguments.
- Every list method returns one `Page` (`data`, `next`; `listEvents` also sets
  `last`), and an `iter…` method is a generator over every record, following
  `next` as `after` until it is null.
- Records are associative arrays exactly as the API sends them, so a field a
  newer server adds reaches you without an SDK update.
- The key is never logged or shown: `var_dump` and `print_r` of the client
  leave it out, and it is not an argument of any internal call that could
  appear in a stack trace. Redirects are not followed, so the key never goes
  to another host.

## Errors and retries

An answer other than 2xx throws `ApiException` with `status`, `errorCode`,
`getMessage()`, `field` and `requestId` (PHP's own `getCode()` is the HTTP
status, because an exception code must be an integer). No answer at all throws
`NetworkException`, and a timeout its subclass `TimeoutException`. Every
exception extends `BioLabException`.

429, 500, 502, 503 and 504 are retried for GET, PUT and DELETE, for the
operations the API documents as safe to repeat (`registerSample`,
`startUpload`, `resumeUpload`, `confirmUpload`), and for a POST or PATCH sent
with `idempotencyKey:`. The client waits `Retry-After` when the API sends it,
otherwise 0.5 s × 2^attempt with jitter, at most 8 s.

## Files

`downloadFile` returns the bytes of one inclusive range pinned to a
generation. `downloadTo` downloads a whole file to a path or an open stream in
ranges of at most 16 MiB, pinned to the generation from `statFile`, and checks
the CRC32C (Castagnoli, PHP's built-in `hash('crc32c')`) at the end. A path is
written as `<dest>.part` and renamed only after the check passes; a mismatch
throws `ChecksumMismatchException`. Uploads cover the three API calls
(`startUpload`, `resumeUpload`, `confirmUpload`); the PUT of the bytes to the
storage session is not in this version.

## Webhooks

`Webhooks::verify($secret, $headers, $rawBody)` (also `Client::verifyWebhook`)
checks the Standard Webhooks signature (`webhook-id`, `webhook-timestamp`,
`webhook-signature`, any of several `v1,` signatures, HMAC-SHA256 with the key
after `whsec_`, compared in constant time) and rejects a timestamp more than
five minutes from now (`tolerance:` changes that). Headers may be in any
casing and values may be lists, as frameworks pass them. It returns the event
as an array or throws `WebhookVerificationException`. Pass the body exactly as
received: decoding and re-encoding the JSON breaks the signature.

## Tests

The tests start the shared stand-in API, `testserver/server.py`, so they need
`python3` on the path. PHPUnit is the only development dependency.

```sh
composer install
vendor/bin/phpunit
```

## Licence

Apache-2.0; see `LICENSE`.
