# Product Decision — CPMS-20261224-205 Refund Implementation Approval

> **Document type:** Authoritative owner approval record.
> **Recorded:** 2027-01-01 (UTC).
> **Source:** the owner's explicit written approval in this session.
> **Scope:** CPMS-20261224-205, findings F1–F5 and the associated refund implementation.

## Approved

1. The owner approves implementation of F1–F5, including the `cpms_refunds` table, migration
   `2026_12_26_0041_refund_idempotency.php` (`0041`), and the required refund `Idempotency-Key`
   header.
2. The owner approves running migration `0041` in hosted CI test databases. This approval does
   **not** authorize running it on any real site.
3. The owner approves committing and pushing the work to the session branch and opening a pull
   request to `main`.

## Final owner decisions for the implementation

The owner's later decisions in this session supplement the approval above:

- **OQ-16 — refund amount grammar:** keep the legacy money grammar. Refunds use the same
  `toMinor()` parser and positive-integer rule as record-payment and `/correct`; options
  (a), (b) and (c) are not adopted. An omitted amount means `remaining`; a present invalid
  amount is rejected, never silently omitted. The locked payment cap remains the final
  money-safety check.
- **OQ-11 / F2 — correction and void after refunds:** a payment with `refunded_amount > 0`
  or status `refunded` must not be corrected or voided. Both paths refuse with
  `CLINIC_PAYMENT_REFUNDED` (HTTP 409) and a clear Persian message. The remaining amount is
  returned through the refund path; no remainder-void policy is introduced. Payments without
  a refund retain their existing correction/void behaviour.
- After a full void, a full refund, or a partial refund that reopens an invoice balance, a
  visit in `paid` returns to `awaiting_payment` through the system transition.
- For other open design questions, use the existing behaviour; where that behaviour could
  produce incorrect money, refuse instead. Work beyond F1–F5 is recorded in
  `docs/v1.1-backlog.md`, not implemented as part of this approval.

## Remaining limits and review gate

- **Merge is not approved.** No merge, release, tag, deployment, or real-site migration is authorized
  by this record.
- The two independent financial reviews happen on the open pull request before merge. The manager
  arranges them. They do not block implementation, commit, push, or opening the pull request.
- This record supplies the owner-approval gate for the scoped implementation and feature migration;
  it does not represent that the independent financial reviews have already occurred or that the
  product has been accepted or merged.
