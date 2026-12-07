# Auth: Basic header from the connection URI, secret held only as a closure capture

## Status

Accepted 2026-12-01 (v0.3). Supersedes the v0.1 posture recorded in the
`ConnectionDetails` docblock ("credentials are parsed for *presence* and then
discarded").

## Context

The v0.1 parser tracked credential *presence* (`hasCredentials`) and threw the
value away — the anti-leak guarantee was built on absence. That made the
`kurrentdb://user:pass@…` form a placebo: every call authenticated as
anonymous while the caller believed credentials were configured (adversarial
review, Security Auditor).

Server-side enforcement is only observable against a TLS server: `--insecure`
disables auth entirely, and `--dev` (auth + default `admin`/`changeit`)
generates dev certificates and runs TLS-only on 2113 — **plaintext-with-auth
is not a server mode**. So the header ships now (unit-tested seam + tap-
verified on the wire), and the enforced acceptance test rides with the TLS
work package.

## Options considered

1. **Keep credentials parsed-for-presence only** (the v0.1 status quo) —
   REJECTED: the `kurrentdb://user:pass@…` form was a placebo that
   authenticated as anonymous while the caller believed credentials were
   configured (the Security Auditor's finding).
2. **Store the credential as a plain private property** with
   `__debugInfo`/`__serialize` guards — TRIED AND FAILED: `print_r`,
   `var_export` and `(array)` casts bypass those hooks and render private
   properties fully, leaking the trivially-reversible base64 (caught by
   the adversarial round; the redaction test had grepped only the
   plaintext and masked it).
3. **Store the credential ONLY as a variable captured by a private
   `\Closure`** (the closure that builds the header value) — CHOSEN: the
   one storage shape object renderings cannot expose (closures render
   opaque; `var_dump` redacted via `__debugInfo`; `json_encode` skips
   private props; `serialize`/unserialize rejected outright).
4. **Hold auth until the TLS work** — REJECTED: auth over plaintext is
   what the dev-mode harness needs, and the header is wire-verifiable
   regardless of the transport.

## Decisions

1. **Basic header on every gRPC call.** `authorization: Basic
   <base64(user:pass)>` from the URI's percent-decoded userinfo, set in the
   one `grpc()` send path. No credentials → no header (anonymous access stays
   explicit, never a default downgrade).
2. **Fail-fast guards at parse time**: a percent-decoded CRLF in either part
   is a header-injection vector → loud `KurrentException` at
   `ConnectionDetails::parse()`, before any transport exists.
3. **The secret is stored only as a variable captured by a private `\Closure`**
   (the closure that builds the header value). This is the one storage shape
   object renderings cannot expose: `print_r`, `var_export` and `(array)`
   casts render private properties but show closures as opaque `Closure`
   objects (no captured values); `var_dump` is redacted via `__debugInfo`;
   `json_encode` skips private properties; `serialize`/unserialization are
   REJECTED outright. A plain private property would have leaked the
   (trivially reversible) base64 through `print_r`/`var_export`/`(array)` —
   the redaction test now pins every rendering against BOTH the plaintext
   and the base64 form.
4. **`hasCredentials` stays a public field** even though it is derivable from
   the authorization closure: it is the caller-facing *presence* signal that
   never touches the secret.
5. **Rule-4 carve-out (value-object shape).** `ConnectionDetails` is a
   contracts-adjacent implementation VO; it carries one private property (the
   authorization closure) behind a hand-written accessor instead of the
   standard promoted-public shape. Justified by decision 3: a public property
   would leak; the leak guarantee outranks the uniform shape. Documented here
   so the deviation is a decision, not an accident.

## Consequences

- The enforced-credentials acceptance test (`AccessDeniedException` for wrong
  credentials against an auth-enforcing server) lands with the TLS package —
  tracked in the product spec's v0.3/TLS bullets and handoff §5.9.
- The TLS work adds properties to `ConnectionDetails` (TLS flags, CA file);
  the rendering guards and the closure-capture pattern apply to any future
  secret-bearing value (e.g. client certificates) the same way.
