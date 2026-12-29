# Logivelle PHP

Send structured events to [Logivelle](https://github.com/pokertour/Logivelle) from server-side PHP 8.2+ with cURL and mbstring. No framework or background service is required. Laravel 13 users can install [Logivelle Laravel](https://github.com/pokertour/Logivelle-Laravel) instead. Use one sender per event to avoid duplicates.

[![Packagist](https://img.shields.io/packagist/v/logivelle/php)](https://packagist.org/packages/logivelle/php)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)

## Install from Packagist

Run this in your PHP project root. For Laravel 13, install only `logivelle/laravel`.

```sh
composer require logivelle/php
```

In Logivelle, create API-enabled streams under **Streams and settings**. Store one key per destination in your secret manager. Stream aliases are local names. The key determines the receiving stream.

```php
require 'vendor/autoload.php';

use Logivelle\Sdk\Client;

$logs = new Client(
    url: (string) getenv('LOGIVELLE_URL'),
    streams: [
        'app' => (string) getenv('LOGIVELLE_KEY_APP'),
        'security' => (string) getenv('LOGIVELLE_KEY_SECURITY'),
        'schedule' => (string) getenv('LOGIVELLE_KEY_SCHEDULE'),
    ],
    environment: 'production',
    mask: ['email', 'phone'],
);

$id = bin2hex(random_bytes(16));
$logs->send('Checkout started', requestId: $id, tags: ['route' => 'checkout']);
$logs->send('Login failed', 'warning', 'security', ['reason' => 'bad_password'], $id);
$logs->send('Backup completed', stream: 'schedule');
try {
    // Your application code
} catch (Throwable $e) {
    $logs->capture($e, requestId: $id);
    throw $e;
}
```

**Use as many streams as you need.** The example aliases are optional. For a standard billing stream, create the destination in Logivelle, store its own key on the server and add `'billing' => (string) getenv('LOGIVELLE_KEY_BILLING')` to the streams array. Send `$logs->send('Invoice paid', stream: 'billing')` and verify the receipt in billing. Repeat for each destination. Choose aliases in trusted server code and configure signing per stream where required.

Use an HTTPS origin without a path. Only 127.0.0.1 permits plain HTTP for local tests. Requests are synchronous with a 1500 ms default cURL timeout, no redirects and no inline retries. Use a worker if latency is critical. HTTP 201 returns `sent` even if a server rule subsequently excludes the event. Other results include `configuration`, `invalid`, `http_401` or another HTTP code, `retry`, `queued`, `full` and `failed`. Missing destinations never fall back to another stream.

## Signing and mTLS

Replace each plain key with an array as needed.

```php
'security' => ['key' => getenv('LOGIVELLE_KEY_SECURITY'), 'mode' => 'hybrid', 'dir' => '/run/secrets/logivelle/security'],
```

| Mode | Files in the private directory |
| --- | --- |
| standard | None |
| signed | ed.pem |
| strict | ed.pem, client.crt, client.key |
| hybrid | ed.pem, ml.pem |
| hybrid_strict | ed.pem, ml.pem, client.crt, client.key |

Signing requires Linux, proc_open, a trusted openssl CLI on PATH and unencrypted PEM keys readable only by the sender. Hybrid mode requires OpenSSL 3.5+ on both ends. Generate a fresh pair in a **new** private directory, once per sender identity. Keep clocks synchronized.

```sh
umask 077
dir=/run/secrets/logivelle/security
mkdir -m 700 "$dir" && openssl genpkey -algorithm ED25519 -out "$dir/ed.pem" && openssl genpkey -algorithm ML-DSA-65 -out "$dir/ml.pem"
php -r 'require "vendor/autoload.php"; print_r(Logivelle\Sdk\Signer::publicKeys($argv[1], true));' "$dir"
```

Provision persistent keys in production. Register only the printed public keys in the corresponding stream. For signed-only use, omit ML generation and pass false. For strict modes configure the client certificate at the trusted TLS proxy and in Logivelle. Both hybrid signatures authenticate the same event. HTTPS provides transport confidentiality.

## Buffer and privacy

Set the optional constructor argument `buffer` to an absolute, private directory (0700) outside the web root on a persistent local volume with PDO SQLite. Run `$logs->flush(20)` every minute with identical settings. Returns sent, dropped and pending counts. Only transport failures, HTTP 408, 429 and 5xx are retried. The first retry is due immediately, then backoff grows from 30 seconds to one hour. Replays use fresh signatures. A changed URL, alias or key leaves old entries undelivered. Entries expire after 24 hours on push or flush. Capacity is 1000 events of up to 64 KiB each. Delivery may duplicate after an ambiguous response.

The buffer contains plaintext redacted events. Protect the volume. The SDK masks common secret fields recursively and some inline credentials, omits object contents and sends exception class, file basename and line without a stack trace. Free text can still contain personal data. Never pass secrets, cookies or full request bodies. Use allowlisted context and configure Logivelle privacy rules. Message length is limited to 4000 characters. Context and tags are limited to six levels and 100 entries per array.

## Test

Run `composer install` and `composer test`. Use `TEST_SIGNING=1 composer test` with OpenSSL 3.5+ and sodium for signature verification. Tests start a disposable loopback HTTP receiver.

## License

The original code and documentation are available under the [MIT License](LICENSE). Keep the copyright and permission notice with copies or substantial portions of the software. Third-party components retain their own licenses. See the [Logivelle name and logo policy](https://github.com/pokertour/Logivelle/blob/main/TRADEMARKS.md).

## Batches and deployments (0.1.3)

Call `$client->prepare('Order saved', context: ['order' => 42])` for each event. Discard null results. Pass only those masked JSON strings to `$client->sendPrepared('app', $events)`. Never supply untrusted JSON directly. Limit each request to 50 events and 512 KiB including the wrapper. A batch has one destination and one HTTP result. Transient failures use the optional local buffer per event. A full buffer can accept only part of a batch. Use the third argument false when another queue owns retries.

After successful deployment call `$client->deployment('git-abc123', 'app')` once. This synchronous call returns a status and uses the configured environment. All endpoints use the selected stream's authentication and sign the actual endpoint path.
