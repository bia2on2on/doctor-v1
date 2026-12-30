# Product Decision — Payment Correction Authorization (Secretary / Practice Manager / Clinic Manager / Building Manager)

> **Document type:** Authoritative Product Decision record (owner decisions, recorded 2026-12-26).
> **Recorded:** 2026-12-26.
> **Scope of this record:** three owner decisions on payment correction and finance visibility.
> Implementation anchors: `cpms_payment_correct` in the secretary and manager presets
> (`src/Auth/RolesAndCapabilities.php`), the role editor groups fix in CPMS-20261224-185
> (`src/Admin/RoleCapabilitiesPage.php`), and the per-doctor building finance consent
> (`BuildingFinanceConsentService`, default off).

---

## 1. Decisions

1. **Secretary and practice manager — correction on later days.** The secretary and the
   practice manager may correct a wrong payment on later days and may void a payment
   that did not happen. History is kept; deletion of the payment row is not part of
   the operation.
2. **Clinic manager — finance view with correction, no money movement actions.** The
   clinic manager and the single-doctor office manager see finance without doctor
   permission and may correct and void a payment. Collect, issue, checkout and refund
   stay out of reach for these roles.
3. **Medical-building manager — read-only with doctor permission.** A medical-building
   manager sees a doctor's accounts read-only, and only with that doctor's permission.
   The default is off, and the doctor may revoke the permission.
