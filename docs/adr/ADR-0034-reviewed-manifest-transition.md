# 0034 — Reviewed companion manifest transition

Status: accepted for the manager finance-read and ten portal/booking routes.

The compatibility check compares the manager template for equality. In task 051 the manifest-first PR failed this comparison; production-first failed it in 049. A mixed diff previously failed isolation.

The exception compares two committed snapshots. Only the manifest, production subtree and documentation may differ. A changed role must be the addition of finance read to the practice manager. A route must be registered, unclaimed and in the reviewed core-persona mapping. The existing generator supplies the canonical encoding and derived migration count. The resulting bytes must match; both compatibility and demo-coverage gates must pass. The exception does not authorize schema pin, table inventory, ownership, journey, teardown or companion code changes. Missing comparison evidence means refusal.

The matcher does not establish authorization correctness or whether a journey exercises a particular route. Those remain review and runtime-test responsibilities. A new migration or different role transition needs separate design, not an expanded manifest field whitelist.
