# kurrentdb-client

Pure-PHP gRPC client for [KurrentDB](https://www.kurrent.io/) (formerly
EventStoreDB) built on amphp's async HTTP/2 — no C extensions, no `ext-grpc`,
just `composer install` on plain PHP 8.4+.

```sh
composer require m4t1t0/kurrentdb-client
```

```php
use Kurrent\Amphp\AmphpKurrentClient;

$client = new AmphpKurrentClient('kurrentdb://admin:changeit@localhost:2113?Tls=false');

$commit = $client->append('orders-42', [
    \Kurrent\EventData::json('order-placed', ['orderId' => 42]),
], \Kurrent\ExpectedStreamState::NoStream);

// every call is BLOCKING — the shipped API surface, no facade needed
foreach ($client->subscribeToStream('orders-42') as $event) {
    // historical replay, then live events…
}
$client->close(); // stops live subscriptions, then the transport
```

**This package** is the amphp implementation of
[`m4t1t0/kurrentdb-contracts`](https://github.com/m4t1t0/kurrentdb-contracts)
(the frozen interface + value objects + typed exceptions). It includes the
generated protobuf stubs (`src/Kurrent/Db/Generated`, Apache-2.0 per
ADR-0002) — the MIT/NOTICE attribution covers them.

**Full documentation, ADRs, examples, and the development repo** live in the
monorepo: [m4t1t0/kurrentdb-php](https://github.com/m4t1t0/kurrentdb-php)
(see its README and `examples/quickstart.php`).

Status: **v1.0.0 on Packagist** (pairs with contracts v1.4.0).
