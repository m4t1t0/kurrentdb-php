# Contracts split from day one, in a single repo

We publish two Composer packages from one solo repo via subtree-split tags:
`m4t1t0/kurrentdb-contracts` (interface, value objects, typed exceptions)
and `m4t1t0/kurrentdb-client` (the amphp implementation). This deviates
from the standard "one package now, extract later" step: we anticipate the
FrankenPHP implementation and userland mocks needing to depend on a tiny,
implementation-free artifact, and wanted the dependency boundary to exist
before the interface freezes.

## Options considered

1. **Single package now, extract the contracts later** — REJECTED: the
   extraction would move the interface into a new artifact after it had
   dependents, i.e. freeze first, churn later — exactly the break the
   contracts package exists to prevent.
2. **Two separate repos from day one** — REJECTED: splits the solo
   workflow and desynchronizes changes that must land in both packages at
   once.
3. **One monorepo, two Composer packages via subtree-split tags** —
   CHOSEN.

## Decision

Consequences: every interface-affecting change now carries per-package version
tagging overhead, and the two packages must stay version-aligned (client
declares its required contracts package explicitly).
