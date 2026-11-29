---
description: "Diagnose a hard bug or performance regression with the diagnosing-bugs skill (Phase-1 feedback loop first, typed exception contracts, wire-debug as the loop builder)"
agent: general
---
Use the diagnosing-bugs skill on the bug I describe. Build a tight, red-capable feedback loop first (Phase 1 — for gRPC wire failures use the wire-debug skill's tap + Go-client differential loop; for behavior bugs prefer a failing contract test in tests/contracts per the acceptance-test-first skill). Reproduce and minimise before any hypothesis; show me 3–5 ranked falsifiable hypotheses before instrumenting; tag every debug artifact with a unique [DEBUG-…] prefix and remove it in cleanup. Land the regression test at the contract-suite seam when one exists, and record the confirmed hypothesis in the commit message.
