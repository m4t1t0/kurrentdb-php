# kurrentdb-php

A **pure-PHP client for KurrentDB** (the renamed EventStoreDB) — built on
amphp's async HTTP/2 client, using **no PHP extensions, nothing to compile,
no custom binary**. Installable from any PHP 8.4/8.5 runtime with Composer.

> 🚧 **Early development.** The frozen contracts package is tagged
> [`contracts/v1.3.0`](https://github.com/m4t1t0/kurrentdb-php/releases); the amphp client
> is at [`v0.5.0`](https://github.com/m4t1t0/kurrentdb-php/releases) — the full frozen
> core plus every capability shipped so far (both subscription types, Basic auth,
> TLS, cluster discovery, liveness + end-state). See [Status](#status).

## Why

Two goals, set deliberately (see [ADR-0001](docs/adr/0001-pure-php-on-amphp-first.md)):

1. **Learning** — gRPC, HTTP/2, and protobuf are implemented in this repo's
   own PHP layer rather than wrapped, because wrapping the official client
   hides the internals this project exists to teach.
2. **Sharing** — there is no maintained, properly licensed gRPC client for
   plain PHP (the [research handoff](kurrentdb-php-client-handoff.md) enumerates
   the options and the gap). This repo fills it for everyone who can run
   `composer install`.

The full FrankenPHP/Go speed variant stays a deferred second implementation
behind the same interface (ADR-0001) — the expensive part was ruling it out
as the first step, not researching it.

## Status

| Package | Version (Packagist) | Surface | Notes |
|---|---|---|---|
| `m4t1t0/kurrentdb-contracts` | **v1.4.0** | frozen: `KurrentClientInterface`, value objects, `ExpectedStreamState`, typed exceptions — plus the post-freeze capability interfaces: catch-up (`CatchupSubscribable`), persistent groups (`PersistentSubscribable`, `PersistentSubscribableToAll`), maintenance (`PersistentSubscriptionsMaintenance`), lifecycle (`SubscriptionLifecycle`) | implementation-free; other transports may implement any subset |
| `m4t1t0/kurrentdb-client` | **v1.0.0** | the FULL frozen core — append, eager + lazy reads (`$all` incl.), delete, tombstone, version/position probes, server-side `$all` filters, `$>`-link pairing, rich-status typed exceptions — PLUS every capability: catch-up subscriptions with fell-behind resume (`CatchupSubscribable`), persistent groups with explicit ack/nack (stream- and `$all`-based; `PersistentSubscribable`, `PersistentSubscribableToAll`), maintenance (`PersistentSubscriptionsMaintenance`), `authorization: Basic` from the URI, TLS (`Tls`/`TlsVerifyCert`/`TlsCaFile`), gossip cluster discovery with `nodePreference` and the credential gate (ADR-0010), subscription liveness (`CallOptions::inactivityTimeoutSec`) + end-state (`SubscriptionLifecycle`), explicit `close()` lifecycle + per-client `connection-name` (ADR-0011) | validated against a real KurrentDB via the docker-compose harness |

The interface is **frozen** (ADR-0005): later additions are separate
capability interfaces (subscriptions, stream-metadata management) that any
implementation can opt into — the core never churns.

## Quick start

Use the packages from Packagist:

```sh
composer require m4t1t0/kurrentdb-client
```

```php
use Kurrent\Amphp\AmphpKurrentClient;

$client = new AmphpKurrentClient('kurrentdb://admin:changeit@localhost:2113?Tls=false');
$position = $client->append('orders-42', [
    \Kurrent\EventData::json('order-placed', ['orderId' => 42]),
], \Kurrent\ExpectedStreamState::NoStream);
```

### Development

The docker-compose harness runs a real KurrentDB (insecure mode) and the
test runner:

```sh
docker compose up -d --build        # kurrentdb + php (8.4 + composer)
docker compose exec php composer install
docker compose exec php vendor/bin/phpunit       # acceptance suite vs the real server
```

For contributing against local checkouts of the split packages, add this
repo as a Composer path repository:

```json
{
    "repositories": [{ "type": "path", "url": "path/to/kurrentdb-php/packages/*" }]
}
```

### Quickstart demo

A runnable end-to-end demo (append with expected state → read back → live
catch-up subscription → the `close()` lifecycle) lives in
[`examples/quickstart.php`](examples/quickstart.php):

```sh
git clone <this repo> && cd kurrentdb-php-client
docker compose up -d
docker compose exec php php examples/quickstart.php   # or: make quickstart
```

KURRENTDB_URI overrides the target server (default: the compose
`kurrentdb` host, insecure mode).

Lifecycle rule (ADR-0011): `close()` must not be called from *inside* a
subscription's consumption loop on the same fiber — use the
subscription's own `stop()` there; `close()` is for the "I'm done with
this client" moment (or from another fiber, as the demo shows).

### The consumer app

For the full end-user picture — EventSauce on KurrentDB through this
client, on FrankenPHP (PHP 8.5, worker mode) with a Symfony API and a
checkpointed projection consumer — see
[kurrentdb-demo-app](https://github.com/m4t1t0/kurrentdb-demo-app)
(v1.0.0). It consumes this client from Packagist and is the demo the
product spec's growth layers pointed at.

## Documentation map

| Read | For |
|---|---|
| [`docs/product-spec.md`](docs/product-spec.md) | product rules: identity, runtime floors, release scope, quality flow |
| [`docs/adr/`](docs/adr/) | the decision records (ADR-0001…0009): pure-PHP first, licenses, packaging, interface shape, the freeze, auth, persistent subscriptions, liveness/end-state |
| [`GLOSSARY.md`](GLOSSARY.md) | the project's language — what "revision", "expected state", "capability interface" mean here |
| [`docs/python-client-api-mapping.md`](docs/python-client-api-mapping.md) | the 1:1 mapping against the Python `kurrentdbclient` reference |
| [`kurrentdb-php-client-handoff.md`](kurrentdb-php-client-handoff.md) | research ground truth, incl. **§5.9 wire facts** (gRPC-over-HTTP2 gotchas verified on a live server) |
| [`CODING_STANDARDS.md`](CODING_STANDARDS.md) | the 19 repo rules the review gates enforce |
| [`spike/`](spike/) | the validation spike (wire-tap proxy, Go-client reference probe) — the stubs have landed; the wire facts survive in the handoff |

## Quality & process

- **Acceptance-test-first**: behavior tests exist before implementation and
  run against a real KurrentDB in Docker (16 tests / 57 assertions at
  contracts freeze).
- **Two review families** are run as skills in this repo:
  `/code-review` (Standards vs Spec axes) and `/adversarial-review`
  (hostile personas — Saboteur/New Hire/Security Auditor — executed by a
  second model, DeepSeek V4.1 Flash, to break the shared-weights self-review
  trap). Contracts 1.0.0 shipped after two rounds of each; the gate trail is
  recorded in [`docs/product-spec.md`](docs/product-spec.md) §Milestones.
- **Wire debugging is a discipline**: when anything fails opaquely, raw
  HTTP/2 bytes are captured through a TCP tap and byte-diffed against the
  official Go client ([`wire-debug` skill](.opencode/skills/wire-debug/SKILL.md)).

## License

MIT for the client code (ADR-0002). The protobuf stubs derived from the
official Go client's `protos` package keep their Apache-2.0 attribution
headers (that package is Apache-2.0 © Kurrent, Inc — verified). The Kurrent
server itself is separately licensed (Kurrent License v1) and doesn't
govern network clients.

## Links

- KurrentDB docs: https://docs.kurrent.io — clients doc: https://docs.kurrent.io/clients/
- This project's research lineage: the [handoff doc](kurrentdb-php-client-handoff.md)
