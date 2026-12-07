# MIT for our code; Apache-2.0 NOTICE attached only to generated stubs

Our client code ships under MIT. The protobuf stubs are generated from the
official Go client's `protos` package (repo LICENSE verified 2026-11-07 to be
Apache-2.0, © Kurrent, Inc), and those generated files keep Apache-2.0 headers
plus NOTICE attribution; the obligations therefore stay with the derived files
instead of spreading to the whole package.

## Options considered

1. **Apache-2.0 throughout** — REJECTED: spreads the attribution
   obligations to the whole package for code that is ours; the obligation
   belongs to the derived files only.
2. **A source-available Kurrent-license-style scheme** — REJECTED:
   restricts the exact audience this project exists to serve.
3. **MIT for our code; Apache-2.0 headers + NOTICE only on the generated
   stubs** — CHOSEN.

## Decision

Consequences: MIT is reputational-hard to reverse, so re-licensing a future
adult package will require explicit coordination; contributors assign under the
package license unless stated otherwise.
