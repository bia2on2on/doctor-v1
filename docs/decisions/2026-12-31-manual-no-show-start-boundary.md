# Product Decision — Manual No-Show Start Boundary (R4 contract change)

> **Document type:** Authoritative Product Decision record (owner decision, recorded 2026-12-31).
> **Recorded:** 2026-12-31.
> **Mission:** CPMS-20261224-209.
> **Scope of this record:** the start-time boundary of the manual, staff-only T8 no-show transition.

---

## 1. Decision

1. **A manual no-show is refused while the appointment start instant is still ahead.** The
   instant is read from `cpms_appointments.slot_date` and `slot_time` in the timezone of
   the appointment's own Location (`cpms_locations.timezone`, IANA). The clinic-level
   timezone and the server's UTC date are not used for this boundary.
2. **From the start instant onward the existing behaviour continues.** The transition stays
   a manual staff action with a mandatory reason, the established role/capability, scope,
   license, state-machine and active-Visit guards, the `no_show_at` stamp and the
   `APPOINTMENT_NO_SHOW` audit row. No capacity counter is changed by this decision.
3. **Nothing automatic is added.** The R4 1.0 manual-only no-show contract remains: no
   sweep, job, grace period or scheduled transition is introduced by this change.
4. **The refusal is shown in the reception UI in clear Persian.** The service raises the
   established `CLINIC_POLICY_VIOLATION` (HTTP 409) with a Persian explanation; the
   reception template renders the REST `message` through its existing
   `errorMessageOf()` / `setStatus()` error path, and the no-show hint states the rule.

## 2. R4 contract change recorded here

The earlier R4 record described the manual no-show as a staff decision guarded by role,
reason, machine state, active Visit and audit, with **no start-time gate**. This decision
adds the Location-local start boundary as an additional guard on that same manual action.
It narrows when the action is available; it does not change what the action does.

## 3. Implementation anchors

- `clinic-practice-management/src/Application/Booking/BookingService.php` — `markNoShowByStaff()`,
  after `assertNoActiveVisit()`: `resolve_location_timezone_for_update()`,
  `BookingWindow::slotUtcInstant()` and the bounded `now()` decision clock.
- `clinic-practice-management/src/Rest/ReceptionPortalController.php` — `reception_appointment_no_show()`
  maps `BookingException` to the established error envelope.
- `clinic-practice-management/templates/staff-reception.php` — no-show hint and the
  `errorMessageOf(result.body, '')` / `setStatus()` failure path.
- `docs/state-machines/appointment.md` — T8, the diagram, §4 note and §5 errors table.

## 4. Tests and fixtures

Test-first evidence: `clinic-practice-management/tests/Integration/ManualNoShowStartBoundary209Test.php`
uses a fixed decision instant and fixed date strings. Existing tests and browser fixtures
whose no-show was on a future appointment were moved to past appointment times, or use a
bounded decision clock placed after their fixture start; their other assertions are kept.
The 207 B4 future-conversion assertion was replaced by a refusal assertion.
Tests do not depend on the wall-clock hour of the run.
