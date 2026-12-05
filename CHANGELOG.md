# Changelog — CPMS (Clinic Practice Management System)

تمام تغییرات مهم پروژه در این فایل ثبت می‌شود. قالب: [Keep a Changelog](https://keepachangelog.com/)؛ نسخه‌بندی: [SemVer](https://semver.org/).

## [Unreleased] — CPMS Classic admin UX & operations hardening (2026-10-26, Draft)

### Changed (remediation pass 5)
- **Database compatibility gate widened (gate list only):** `DatabaseCompatibilityGate` now accepts MySQL 8.x, MariaDB 10.11.x, MariaDB 11.4.x, and MariaDB 11.8.x while keeping fail-closed refusal for older/newer/unrecognised engines.
- **CI `WPCS (changed code)` is reproducible again.** The step resolved PHP_CodeSniffer freshly on every run and silently moved to the 4.x major; identical diffs went from clean to 168 findings without a code change. `phpcsstandards/php_codesniffer:^3.13` is now pinned next to `wp-coding-standards/wpcs:^3.1` (major pinned, patch free). No sniff was disabled, no path excluded and the added-line filter is unchanged — this restores the reviewed standard rather than relaxing it. Evidence: `docs/drift-register.md` §۸-۱-۲.
- **`App::system_health_service()`** — the per-Clinic health accessor added in this pass is snake_case per the WordPress standard, with every call site updated. Its previous name was published only on this branch.
- **Restored two main contracts this pass had broken:** the recurring `cpms_jobs_tick` minute event is registered from `App::boot()` again (the write stays conditional on the event being absent, and the throttled `admin_init` observability path is unchanged), and `cpms-organization-managers`/`cpms-organization-manager-bootstrap` are out of the `CpmsAssets` allowlist again. See `docs/drift-register.md` §۱۱.

### Fixed (remediation pass 2)
- **D — one database-engine gate instead of two.** `src/Infrastructure/Db/DatabaseCompatibilityGate.php` is now the single authority for the accepted server set (`MySQL 8.x`, `MariaDB 10.11.x`, `MariaDB 11.4.13`) and for engine detection from `VERSION()`/`@@version_comment` evidence. Migration `0027` and `SystemHealthService` both delegate to it, so the health verdict and the fail-closed activation gate can no longer disagree (a duplicated regular expression was removed from the migration). The accepted set is unchanged: no version was added or widened.
- **D — health never reports an unverified MariaDB as merely "warning".** A parseable-but-unaccepted version is `FAIL` (`mariadb:unverified`), unreadable evidence is `FAIL` (`mariadb:unknown_version`), and the earlier MariaDB exemption in host classification was removed — unknown evidence now lands in `issues` and yields `HOST_UNSUPPORTED`. Rows keep their key/label/status/detail shape and `group_checks()` maps them 1:1 (a failing row can no longer be rendered as "optional configuration").
- **C — private storage roots are initialized, not discovered.** `PrivateStorageInitializer` creates and re-reads the files/backups roots and their guard files at installation level (no Clinic scope, independent of the legacy in-webroot directory), always `0750`, never overwriting existing guards, never falling back silently. `App::activate()` forces the initialization and `ensureMigrated()` uses a cheap state check; `admin_post_cpms_storage_init` (capability + nonce) drives the same code path on demand, and the health guide now points at that real control instead of describing an absent button. Failures are logged as `CPMS_PRIVATE_STORAGE_INIT_FAILED`.
- **E — queue-schedule repair is bounded, logged and honest.** `CronScheduleRepair::repair()` returns one of `scheduled|present|failed|unsupported`; auto-repair runs only on `admin_init`, never on public/front-end requests, starts its throttle window only for the two good outcomes, and logs the actual repair (`CPMS_CRON_SCHEDULE_REPAIRED`). A persistent failure is retried by the next admin request instead of being cached for an hour.
- **F — the last two Organization Manager screens receive scoped assets.** `cpms-organization-managers` and `cpms-organization-manager-bootstrap` were registered management screens missing from `CpmsAssets::PAGES`.

### Changed (remediation pass 2)
- `App::system_health_service()` (renamed from the camelCase accessor, pre-existing call sites updated) and `App::updateService()` memoize **per Clinic** (`installation` / `clinic:{id}`) instead of a single process-wide instance, so a request that legitimately switches Clinic scope can never read the previous Clinic's settings, license gateway or health rows. Covered by `ServiceScopeMemoizationTest`.
- `docs/settings-reference.md` describes the new outside-DocumentRoot default for `files.storage_path`, the rejection rule and the documented remedy.


### Added
- **D — database-engine awareness in System Health.** `SystemHealthService` now derives the engine from the server's own `VERSION()` evidence (`database_engine()`, `database_version_number()`, `database_version_label()`) and judges MySQL and MariaDB on their own terms. MySQL keeps the declared `8.0` floor; MariaDB is no longer described as MySQL 8 and is evaluated against the versions this repository actually executes: `11.4.13` (per-PR integration lane) and the documented `10.11` compatibility series (`mariadb-10.11-compat.yml`, tested patch `10.11.19`). A MariaDB release outside that set is reported as unverified (no support claim, and the fail-closed migration gate is named), an older series is a failure, and unreadable evidence never passes. The `5.5.5-` client compatibility prefix is no longer mistaken for the server version. Row shape, `detail` lead identifiers (`mysql:`/`mariadb:`) and the public `/clinic/v1/health` key set are unchanged.
- **E — installation-level queue heartbeat and honest Queue/WP-Cron diagnosis.** The authoritative "last tick" now lives in `InstallationSettings` (`cpms_jobs_last_tick_at`, `autoload=no`) instead of only per-Clinic `cpms_settings`, because system workers have no ambient Clinic scope. The previous per-Clinic heartbeat is still written as a best-effort compatibility value and is still read as a fallback, so existing data, the interrupted-setup analysis and single-Clinic behaviour are untouched. `QueueDiagnosis` (pure, unit-tested) separates fresh install / missing schedule / stale execution / failed jobs / healthy traffic-driven WP-Cron; a healthy WP-Cron is never labelled a critical failure, and the dependency on site traffic without an external scheduler is stated explicitly.
- **E — authorized, nonce-protected manual cron repair.** `admin_post_cpms_cron_repair` (capability `cpms_config` + nonce) re-creates the missing `cpms_jobs_tick` event, is idempotent, never runs a Job, never runs a queue tick per admin request, and never edits `wp-config.php`, host cron or hosting configuration. Host limitations (WP-Cron unavailable, schedule refused) are reported instead of being claimed as repaired.
- **G — grouped health presentation.** `SystemHealthService::group_checks()` splits rows into genuine blockers, actionable warnings, optional configuration and healthy checks; `SystemPage` renders the four groups with counts and Persian guidance and drops no row, so a failing check can never be hidden behind a green summary.
- **A — custom-role and finance delegation navigation.** `cpms-finance-delegation` is registered under the `read`-gated custom-role parent instead of the `cpms_config`-gated dashboard, so Clinic-local managers can reach a page they are already authorized for. This is a visibility change only: `read` is the same gate the page and its service already enforced, and every read/write still passes trusted-Clinic establishment + `AuthorizationService`.
- **A — scoped assets on every CPMS management screen.** `CpmsAssets::PAGES` now also covers `cpms-custom-roles`, `cpms-finance-delegation`, `cpms-facility-setup` and `cpms-shortcodes`, which previously rendered forms and tables without the scoped admin CSS/JS.
- **B — explicit Clinic context on the SMS settings page.** The page now establishes the Clinic explicitly (selector + `AdminClinicSelector::establish()`), hides the configuration when no Clinic is selected/authorized, and sends `X-CPMS-Clinic-Id` on every REST call so multi-Clinic installs can never silently read or write another Clinic's SMS configuration.

### Changed
- **B — settings surfaces are labelled by ownership.** The settings page states which values are installation-wide and which are Clinic-local, and the installation-wide block is readable on a multi-Clinic install without selecting a Clinic.
- **E — health rows no longer depend on an ambient ClinicScope.** `SystemHealthService` accepts `?Settings`; `App::clinicSettingsOrNull()` is the sanctioned scope-free accessor, and Clinic-local rows are reported as "not read without an explicit Clinic" instead of inferring one.

### Fixed
- **C — narrow-viewport overflow on CPMS admin screens.** Scoped (`body.cpms-admin`) rules wrap long diagnostic `<pre>` content, health/wrap cells, Clinic selectors, form controls and cards at 320–480px without `overflow: hidden` and without touching non-CPMS admin pages.

## [Unreleased] — Business access: frontend Management Portal, Clinic Manager and facility verticals (2026-10-20, Draft)

### Added
- **Clinic Manager verticals** in the dedicated frontend Management Portal: staff enrollment (link an existing account by e-mail/login or provision a plain Subscriber — the only WordPress role that path can assign), membership activation/suspension, explicit Location scope assignment (ACTIVE Locations of the same Clinic only), explicit capability GRANT/DENY/clear bounded by the actor's own authority, clinician registration (optional link to an ACTIVE member, 1:1 account link) and weekly schedule creation through the published `ScheduleService` contract.
- **Facility-aware onboarding in the frontend**: the existing `FacilitySetupService` (same service the wp-admin wizard uses) is now reachable from the portal for Organization Managers — plan start over all 12 facility types, hospital outpatient-only acknowledgment (enforced before any Clinic is created), sites, held Clinics, rooms, explicit Clinic-manager designation, consolidated review and atomic activation. No wp-admin gate was lowered; Clinic-scoped facility steps still require an explicit Clinic membership + `cpms_config`.
- `App::facility_setup_service()` accessor (single shared instance of the published service).
- `docs/operations/2026-10-20-mariadb-11.8-activation-diagnosis.md` — evidence-based diagnosis of the MariaDB 11.8 activation abort (migration 0027 engine gate) with a reproducible isolated-installer test; **11.8 execution NOT RUN**.

### Changed
- Portal staff rows now expose membership id, Location scope, overrides and the delegation vocabulary they may grant.

### Security
- No new authority source. Enrollment/role/scope/capability writes are Clinic-scoped and re-authorized inside the domain services; DENY still outranks GRANT and presets; a suspended membership remains a durable deny; a foreign membership/Location identifier is only a selector and never grants access; a WordPress Administrator alone still gains nothing.
- **D6 — audit atomicity on the Management Portal and wp-admin staff surface:** every mandatory-audited mutation in `ManagementPortalService` (Location create/update/activation, built-in and custom role assignment, staff enrollment, membership suspension/reactivation, Location scope, capability GRANT/DENY/clear, clinician registration, schedule creation) and in `StaffManagementPage` (user create/update, attach, deactivate/activate, password-reset initiation) now runs its business write and its `AuditLogger::log()` call inside one `CpmsDb::transactional()` boundary using the existing SAVEPOINT nesting. A failed audit INSERT rolls the whole mutation back (including a freshly provisioned WordPress subscriber or role-parking meta) and the boundary returns a failure response — no committed mutation without its hash-chained audit row, no false success. Authorization, DENY > GRANT, lifecycle and scope rules are unchanged. **Tests (Integration, real-MySQL fault injection):** `ManagementPortalAuditAtomicityTest`, `StaffManagementAuditAtomicityTest`.
- **D5 — OTP plain-text delivery without secret persistence:** `SmsService::dispatchMessage()` now re-renders the real OTP text transiently in memory for immediate plain-text provider sends (the stored `cpms_sms_messages` row stays masked with `***` and `vars_json` stays NULL); a re-drive that no longer holds the live code fails closed with the explicit `CLINIC_SMS_OTP_NO_RETRY` classification instead of sending the masked text as if delivered. No reversible plaintext storage is introduced; template mode, hashing/rate-limit/expiry/replay controls are untouched. **Tests (Integration, recording provider):** `SmsOtpDispatchTest`.
- **D6 — audit atomicity extended to the remaining wp-admin and domain-service mutation surfaces (independent security re-audit remediation):** clinician create/update/status writes (including the separately committed WordPress account in `ClinicianAdminPage::maybeCreateDoctorAccount()`), the global role-capability matrix and template reset in `RoleCapabilitiesPage`, `Settings::set()`, patient self/staff profile writes and patient creation, and all schedule/exception mutations in `ScheduleService` now run the business write and its mandatory audit inside one `CpmsDb::transactional()`/SAVEPOINT boundary. Role-capability rollback additionally rebuilds the in-memory `WP_Roles`/option/user capability caches after a rolled-back audit, so effective permissions can never outlive a rolled-back durable change (multi-role requests are all-or-nothing). Audit rows carry the explicit trusted Clinic id wherever the mutation is Clinic-scoped; global role events remain correctly system-scoped. **P2 — OTP classification:** a failed inline OTP send is now always classified `FAILED` with `CLINIC_SMS_OTP_NO_RETRY`, never `RETRYING`/retry-enqueued, because OTP is never queued; non-OTP retryable behavior is unchanged. **Tests (real-MySQL fault injection):** `RoleCapabilityAuditAtomicityTest` (durable + effective permission/cache rollback, multi-role partial failure, retry), `SettingsAuditAtomicityTest`, and extended `SmsOtpDispatchTest`.

- **D6 — full audit-atomicity closure on the four clinical/booking services (independent re-audit remediation, second pass):** every mandatory-audited mutation in `BookingService` (hold, confirm, patient/staff reschedule, staff create, no-show, patient/staff cancel), `ClinicalService` (note create/update, prescription create/finalize/void, recommendations, follow-ups, consultation complete/reopen), `HandwritingService` (document create, page add, page save) and `MedicalFileService` (upload, soft delete) now shares one `CpmsDb::transactional()`/SAVEPOINT boundary with its audit event. A failed audit INSERT (real MySQL 1054 in tests) rolls every business row back; denial audits, idempotency/concurrency/slot/lifecycle semantics and post-commit SMS/notification side effects are deliberately unchanged. `OtpService` gains the same guarantee: the challenge row + `OTP_REQUEST` audit, and the single-use consume + identity provisioning + `OTP_VERIFY_OK`/`LOGIN_SUCCESS` audits, each commit/roll back together (the auth cookie stays post-commit); SMS delivery-result audits remain post-commit by design because SMS is an external side effect. Role-cap rollback cache restore in `RoleCapabilitiesPage` now uses narrow invalidation of only the two mutated option rows plus `alloptions`/`notoptions` instead of a global `wp_cache_flush()`, so unrelated persistent-object-cache entries (Redis/Memcached) survive a rolled-back request. **Tests (new real-MySQL 1054 fault suites, asserting rollback, zero partial audits, no false success, SAVEPOINT-depth restoration, trusted-Clinic attribution, pre-mutation authorization and successful authorized retry):** `BookingAuditAtomicityTest`, `ClinicalAuditAtomicityTest`, `HandwritingAuditAtomicityTest`, `MedicalFileAuditAtomicityTest`, `OtpAuditAtomicityTest`, plus a narrow-invalidation regression in `RoleCapabilityAuditAtomicityTest`.
- **CI — PHP 8.5 lane and latest-WordPress-on-8.5 runtime evidence (no matrix explosion):** the per-PR Unit matrix now runs PHP `8.1`–`8.5` (8.5.0 released 2025-11-20 per php.net; 8.1 retained despite upstream EOL because the plugin floor stays `>=8.1`). The scheduled `wp-compat.yml` workflow adds a WordPress 7.1 (latest official patch, resolved from wordpress.org) on PHP 8.5 + MySQL 8 build/install/migrate/probe lane; WP 6.9+ officially fully supports PHP 8.5 (make.wordpress.org, beta label retired 2026-05). The full PHPUnit integration suite stays on PHP 8.2/PHPUnit 9.6 because the WP test library still depends on PHPUnit 9-only APIs — a documented test-toolchain limit, not a plugin runtime limit; PHP 8.5 plugin test coverage comes from the Unit matrix and the scheduled real-WP runtime probe. MariaDB 11.4 + MySQL 8 lanes are unchanged; MariaDB 11.8 remains unsupported.

## [Unreleased] — Business access: dedicated frontend Management Portal (2026-10-20, Draft)

### Added
- Dedicated **Management Portal** (`cpms-management-portal`): a plugin-owned published Page rendered by a plugin-owned standalone template with a frontend request boundary (`src/Frontend/ManagementPortalShell.php`, `src/Frontend/ManagementPortalController.php`, `src/Application/Management/ManagementPortalService.php`, `templates/management-portal-shell.php`). Forms post to the portal's own URL (nonce + Post/Redirect/Get) and sign-in uses WordPress core authentication (`wp_signon`); no `admin-post.php` action, no rewrite framework, no second credential store, and no link to the WordPress admin back office.
- Organization Manager workflows: Organization overview (Clinics, lifecycle status, active Location count, Clinic-manager designations), Clinic creation, Clinic profile update, Clinic suspend/reactivate, explicit Clinic-manager designation, Organization-manager grant/revoke — each capability resolved separately with Organization membership DENY > GRANT > preset.
- Clinic Manager workflows: Clinic profile/settings, Location list/create/activate, staff membership listing and role assignment (built-in CPMS membership roles plus delegable Clinic-local custom roles), clinician directory, and reports/finance links gated by their own capabilities. Role assignment changes only the durable membership `role_key`; WordPress roles are neither read nor assignable.
- `MembershipRepository::list_for_clinic()` — durable, Clinic-scoped membership listing for the portal.
- `tests/Integration/ManagementPortalTest.php` — Subscriber-based Organization and Clinic manager journeys, explicit DENY, suspended Organization membership, forged/cross-Clinic/cross-Organization identifiers, Administrator-alone denial, and source assertions that the portal never targets the admin back office.
- `docs/decisions/2026-10-20-business-access-architecture-frontend-portals.md` and `docs/security/business-access-decoupling-audit.md`.

### Changed (attempted, then reverted on evidence)
- An initial Phase 1 decoupling batch changed `RestBase::requireCap()`, `ClinicalService`/`ReportService`/`ExportService` capability checks, `DoctorPortalShell::isDoctorUser()` and the Staff Portal doctor/reception/reports eligibility gates to prefer Clinic-scoped authority over WordPress-global capabilities/roles. Exact-head Integration then reported **16 failures + 3 errors** in existing security-contract suites (e.g. `ClinicalFilesScopedAuthorizationTest` expected `CLINIC_NOT_FOUND` and received `CLINIC_PERMISSION_DENIED`; `PatientAdminTest::testRestSearchRequiresPatientRead`, `ReportsAuthzTest`, `ReportsExportClinicAuthorizationTest`, `Phase14StaffPortalReports*`, `ExportClinicIsolationTest`, `RestTrustedClinicContextTest`, `Phase1BPrescriptionConcurrencyTest`, `Phase2JobScopeRedFoundationTest`). Those changes were **reverted to the base contracts** rather than weakening the tests; the decoupling remains an explicit, documented gap (audit §2.3) and is not claimed as delivered.

### Security
- The delivered portal adds no authority of its own: Organization authority stays Organization-scoped (never clinical/financial/PHI), Clinic authority stays `AuthorizationService`-scoped (ACTIVE membership + DENY > GRANT > preset + object ownership), browser identifiers are selectors only, and a WordPress Administrator alone gains nothing. Precedence, tenant hierarchy, explicit selection, hash-chained audit and licence/suspension policies are untouched. No schema/migration change.

## [Unreleased] — Adaptive facility-type onboarding slice (2026-10-18, Draft)

### Added
- `FacilityTypeCatalog::type_profile()` — adaptive Persian presentation profiles (`unit`/`clinician`/`clinicians`/`name_label`/`guidance`) for all 12 approved facility types; the wizard's clinic, doctors and review steps render these labels RTL and the flow summary shows a per-type honest operational guidance line (`data-cpms-facility-guidance`) that states no clinical/regulatory requirement. Presentation/configuration only: no authorization, no tenant semantics. Empty/unknown ids fall back to the generic legacy profile (previous wording, no guidance line), so installations without a facility selection are untouched.
- Hospital outpatient-only enforcement in-flow: the `hospital_network` health step renders the inpatient/HIS disclosure plus an explicit acknowledgment checkbox persisted Clinic-scoped (`setup.outpatient_only_ack`); `CpmsSetupWizard::save_health()` and `step_is_complete('health')` require it for that flow only and leave the informational health step of every other flow unchanged. (Corrective batch 3: the acknowledgment must be freshly affirmed on the current submission — a stored flag is never a substitute — and is reset on any type/structure change and on progress restart; rejected submissions never destroy stored history.)
- Medical-building provisioning handoff on the review step (`data-cpms-building-handoff`): explicit Organization Manager route («سازمان‌ها → مدیریت سازمان و درمانگاه‌ها») for creating independent Clinics; the wizard configures only the explicitly-scoped authorized Clinic and finish stays fail-closed — no tenant scope is created or guessed.
- `setup.facility_structure` — the whitelisted structure override is now persisted Clinic-scoped beside `setup.facility_type`, so every authorized manager of the same Clinic resumes the identical adaptive flow; per-admin user-meta remains the display preference. GET stays strictly read-only.
- `tests/Integration/FacilityAdaptiveFlowEvolutionTest.php` — 16 DB-backed integration tests: all 12 catalogue profiles with guidance and no inpatient/multi-Clinic claims; adaptive RTL labels/inputs/guidance rendering (dental `min="2"`, doctor-practice `min="1"`) with GET-writes-nothing; multi-provider validation rejecting a single-provider count without writes; hospital outpatient-only disclosure + required explicit acknowledgment (refused without it, resumed checked after it); legacy informational health step preserved; cross-admin continuation via real rendered HTML (checked radio, flow summary, disclosures) with explicit membership + fresh ScopeContext and zero user-meta writes; denied post-bootstrap wizard writes for a membership-less administrator plus zero-inference `TrustedClinicEstablisher` proof; same-flow and cross-flow non-destructive evolution after completion (tenant snapshots + completion marker preserved); exact `missing_required_steps` after cross-flow evolution (`['سلامت سیستم']` → `[]` after the real acknowledgment); invalid-input rollback preserving previously stored non-empty configuration; `manage_options` + nonce authorization on the pre-bootstrap selection; explicitly-optional users step; medical-building fail-closed finish with the provisioning handoff. Plus extended profile/optional-users contracts in `tests/Unit/Onboarding/FacilityTypeCatalogTest.php`.

### Changed
- Safe configuration evolution in `CpmsSetupWizard::save_facility()`: the selection stays revisitable at any time — cross-flow evolution after completion is **ALLOWED and non-destructive** (the sanctioned acceptance journey `admin.multi.facility_resumes`; an earlier same-PR draft that refused it was corrected), and every evolution write is limited to Clinic-scoped presentation/config keys plus the acting admin's user-meta — tenant rows are never touched and the completion marker is never silently deleted.
- Cross-admin resumability: `selected_facility_type()` now falls back to the persisted Clinic-scoped `setup.facility_type` (mirroring `setup.facility_structure`), so a second authorized admin with no user-meta resumes the checked radio, flow summary and hospital/medical-building disclosures in the rendered HTML; GET remains strictly write-free and no first/default Clinic inference is introduced.
- Contradictory required-users semantics fixed by making the reception/finance (`users`) step **explicitly optional in every flow** (it links to the staff screen and verifies no real staff row, so it can never be an unenforceable "required" gate): removed from `flow_required_step_ids('multi_doctor_clinic')`, labelled «کارکنان پذیرش و مالی (اختیاری)», and rendered with `data-cpms-users-step-optional`. The dedicated doctor-practice flow and its optional secretary are preserved.
- The doctors-step intended-count input `min` now matches the server-side validation (2 for multi-provider flows, 1 for the doctor-practice flow).

- Corrective batch 3 — hospital outpatient safety: `FacilityTypeCatalog::structure_is_compatible()`/`structure_incompatibility_message()` define one type/structure compatibility policy (the `hospital_network` structure is reserved for the `hospital` type; a `hospital` accepts only `hospital_network` or the type default). `save_facility()` and the pre-bootstrap `save_facility_selection()` refuse incompatible combinations with zero writes, the picker disables incompatible options server-rendered (`data-cpms-structure-policy` + inline JS; the server stays authoritative without JS), and `resolve_flow()` ignores incompatible stored overrides as defense in depth — even hand-crafted user-meta can never drop the hospital disclosure/health step/acknowledgment.
- Corrective batch 3 — fresh-acknowledgment semantics: `save_health()` validates the affirmative `outpatient_only_ack=1` on the **current** POST; the stored flag resets on any successful (type, structure) change and via the new public `CpmsSetupWizard::reset_progress()` (used by the explicit restart: step → welcome, completion flag → false, ack → false). Rejected submissions never destroy stored values; clinical/financial/tenant history untouched.
- Corrective batch 3 — truthful completion state: `current_flow_is_complete()` is the single invariant behind the header banner, `step_is_complete('finish')` and the finish card (`data-cpms-finish-ready`, `data-cpms-stale-completion`) — the historical `setup.completed` flag is preserved in storage but completion is displayed only when the CURRENT flow supports provisioning and every CURRENT required step is verifiably complete. The `hospital_network` flow is multi-provider: displayed `min="2"`, validation ≥2, and step completion uses `max(stored intended, flow minimum)` when a facility selection exists (legacy unselected installs unchanged).
- Corrective batch 3 — defense-in-depth authorization: public `save_facility()`/`save_doctors()`/`save_health()` enforce the same Clinic-local CONFIG gate as every other wizard write, before any flow inspection or payload processing; the pre-bootstrap entry point intentionally remains `manage_options` + nonce only.
- Corrective batch 3 — tests: `FacilityAdaptiveFlowEvolutionTest` 16 → 20 DB-backed methods (hospital override refusals/positive controls/disabled-option UI/pre-bootstrap refusal; fresh-ack lifecycle with tenant snapshots; truthful completion across doctor_practice → general_clinic → hospital → medical_building; public-save auth denials) plus `testStructureCompatibilityPolicyProtectsHospitalOutpatientScope` in the unit catalog contract. Two pre-existing setups that hand-crafted now-incompatible combinations were corrected and disclosed (`other`+`medical_building`); no test skipped, weakened or removed.

### Security
- Facility-type selection remains presentation/configuration only: invalid type or structure input is rejected with zero partial state; no facility save writes tenant rows; medical-building completion stays fail-closed behind Organization Manager provisioning (no tenant-scope guessing); hospital never implies inpatient/HIS support; Organization → Clinic → Location boundaries unchanged. Incompatible type/structure combinations (notably any hospital downgrade that would skip the outpatient-only acknowledgment) are refused by server validation, picker UI and flow resolution alike.

## [Unreleased] — Post-onboarding Clinic & Location management slice (2026-10-18)

### Added
- Migration `2026_10_18_0029_clinic_lifecycle.php`: `cpms_clinics.status` (`active`/`suspended`, NOT NULL DEFAULT `active`), `status_updated_at`, `status_updated_by_wp_user_id`, index `idx_clinic_org_status`. Idempotent, forward-only, no data destruction.
- `OrganizationClinicProvisioningService::update_clinic_profile()`, `set_clinic_status()`, `clinics_for_organization()` — Organization-scoped Clinic settings update and lifecycle, row-locked, transactional, hash-chain audited, idempotent.
- `ClinicCore\Admin\ClinicManagementPage` — native Classic RTL Persian admin screen (*سازمان‌ها → مدیریت درمانگاه‌ها*) with explicit Organization/Clinic selectors, nonce protection and safe Persian notices.
- `tests/Integration/ClinicLifecycleManagementTest.php` — 27 DB-backed tests (negative permissions, cross-tenant isolation, per-capability DENY independence, lifecycle idempotency, historical continuity, audit atomicity, facility catalogue, and the suspension boundaries: public availability/quote advertisement, new hold with zero capacity side effects, hold confirmation, patient **and** staff reschedule, staff-created appointment, patient self-enrollment).
- Suspension enforcement for **new demand** in `BookingService`: `hold()` (locked, before capacity is claimed), `confirm()` (locked, before the Slot lock), `rescheduleAs()` — the single shared implementation behind both `reschedule()` (patient) and `rescheduleByStaff()` (staff) — for the **destination** Clinic, and `createByStaff()` (before the transaction). Plus `PatientService::enroll_current_patient()` (`clinic.status='active'` inside the locked query, 404 parity), `SlotsGenerateHandler` (`cl.status='active'` join), `OtpController::requestCode()` (409 `CLINIC_SUSPENDED` for booking-selection purposes only) and `PublicBookingShortcode::findClinic()` (a suspended Clinic is not advertised).
- `docs/post-onboarding-clinic-location-management.md` — slice contract, enforcement matrix, unsupported transitions and tracked gaps.

### Changed
- `TrustedClinicEstablisher` deliberately does **not** gate on `cpms_clinics.status`: a suspended Clinic keeps read/continuity scope so existing clinical records, medical files, treatment completion, existing appointments, finance settlement/refunds, reports, export, backup and recovery stay available. Suspension is enforced operation-by-operation at the new-demand boundaries listed above. (An earlier blanket `clinic_suspended` scope block was reverted as it broke continuity.)
- Clinic administration now resolves a **per-operation** Organization capability (`DENY > GRANT > Organization-Manager preset`): `cpms_org_clinic_create` (provisioning), `cpms_org_clinic_update` (Clinic settings) and `cpms_org_clinic_lifecycle` (`active` ⇄ `suspended`); management reads are the union of the three and authorization precedes tenant-input validation.
- Lock order is uniform across every booking transaction: Clinic row (`FOR UPDATE`) first, then Slot rows in ascending id order (`rescheduleAs()` takes the old appointment lock before the Clinic), so a suspension racing `hold()`/`confirm()`/`rescheduleAs()` cannot form an ABBA deadlock cycle.
- A `CLINIC_SUSPENDED` denial is **side-effect-free**: `confirm()`'s compensation handler released the pre-existing Hold and its claimed capacity for *any* `Throwable`; it now does so only for non-suspension failures. The Hold stays `active` with its capacity, no appointment is created, and only the Idempotency key is freed so the patient can retry after reactivation.
- Schema-head pins updated in `MigrationTest`, `MariaDb1011CompatibilityTest`, `CustomRoleDisplayNameMigrationTest`, `CustomRoleMigrationSafetyTest`, `FinanceAuthorizationPolicyRegressionTest`, `Phase2SchemaTest`; `CustomRoleArchivalMigrationTest` rollback helper now steps 0029 → 0028 → 0027.

### Security
- Independent-review corrections (2026-10-18, second pass): `PatientEnrollmentRepository::destination_clinics()` filters `c.status = 'active'`, so a suspended Clinic is never published by `PatientEnrollmentOptions::for_user()` (server-side rejection in `enroll_current_patient()` stays the authority); `ClinicManagementPage`'s Organization selector is the union of the three capabilities (`management_organizations()`) with per-capability control visibility (`can()`), so `DENY(create)` no longer removes the screen from a manager holding `GRANT(update)`/`GRANT(lifecycle)`; `createByStaff()` re-checks the lifecycle status under the Clinic row lock **inside** its transaction before any Slot lock; `ReceptionPortalController::reception_slots()` advertises no slot for a suspended Clinic; and `enroll_current_patient()` now locks **Organization → Clinic** (matching the management lifecycle writes) instead of the inverse Clinic-driven joined lock, revalidating Organization status, Clinic status and the Clinic→Organization relationship under those locks.
- Three independent Organization capabilities (`cpms_org_clinic_create` / `cpms_org_clinic_update` / `cpms_org_clinic_lifecycle`), each resolved `DENY > GRANT > Organization-Manager preset` with per-capability DENY independence; an explicit DENY on one does not silently widen or narrow the others. Authorization is evaluated **before** tenant-supplied input validation, so a denied actor learns nothing about the target row. No WP Administrator bypass, no first-row auto-selection, no cross-Clinic PHI.
- Suspension preserves medical, financial, audit and backup history and all existing appointments; it refuses only *new* demand. Hash-chained audit events: `CLINIC_PROFILE_UPDATED`, `CLINIC_DEACTIVATED`, `CLINIC_REACTIVATED`.
- Public/advertisement surfaces fail closed without leaking the reason: availability returns HTTP 200 with `days = []`, quote returns `available=false`/`capacity_left=0`, the public shortcode does not advertise a suspended Clinic, and booking-selection OTP returns 409 `CLINIC_SUSPENDED` while selection-less purposes (login, mobile verification) keep working.

### Not delivered (tracked)
- Two-process lifecycle race test (suspend racing hold/confirm across two real connections); real-browser cross-Clinic patient enrollment and Administrator bootstrap coverage; facility-type transitions and inpatient/HIS.
- **Scoped follow-up (not done in this PR):** canonical Clinic profile validation + `ClinicRepository` reuse — Clinic create / settings-update / lifecycle still validate and persist through three separate paths in `OrganizationClinicProvisioningService` (with `ClinicProfileService` a fourth). Consolidating them is a refactor with its own characterization tests and is deliberately **not** bundled into this security change.
- Tests were not executed locally (no PHP interpreter in the agent workspace); CI is the execution evidence.

## [Unreleased] — ثبت پذیرش/بستن رسمی C9 با تصمیم صریح مالک (فقط مستندات — 2026-09-11)

**وضعیت: ‏C9 = CLOSED.** پیاده‌سازیِ محدودشدهٔ C9 از طریق **PR #23 — MERGED** در
چک‌پوینت **`7146d5b`** به `main` یکپارچه شد و سپس **مالک به‌طور صریح پذیرش/بستن رسمیِ
دامنهٔ محدودشدهٔ C9 را تصویب کرد** (2026-09-11، **پس از** ادغام). این ورودی فقط
مستندات است: هیچ کد محصول، تست، workflow، تنظیم WPCS/PHPStan، schema یا migrationای
تغییر نکرد.

### شواهد یکپارچه‌سازی (راستی‌آزمایی‌شدهٔ مستقل از GitHub/`origin/main`)

- ‏`origin/main` = **`7146d5bb4167d2ac333000188d404c2aa977b817`** (چک‌پوینت ادغام‌شدهٔ جاری).
- ‏**PR #23 = MERGED** در 2026-09-11T19:35:54Z؛ head تصویب‌شده = `c92737bb0a30fbdf13d804a8dcdffa522fd556ae`؛
  merge commit = `7146d5bb…`؛ **والدین دقیقاً** `0fd5c2790e33a3d233a0b6ecb5c997b85fa5db54`
  (mainِ پیش‌از‌ادغام) + `c92737bb…` (headِ PR #23) — راستی‌آزمایی‌شده هم با `git cat-file -p`
  و هم با `parents` از GitHub API.
- ‏**PR #21 و PR #22 هر دو MERGED** (به‌ترتیب `b19930fe` و `0fd5c27`) — فقط مستندات.
- ‏**هر ۴ گیت پس‌از‌ادغام روی همان SHA `7146d5b` موفق** بودند: CI **`34639699703`** ·
  Real WordPress Acceptance **`34639699751`** · Pilot/Staging Readiness Gate **`34639699635`** ·
  Closure Gate **`34639699639`** — همه `status: completed` + `conclusion: success`؛ مجموعاً
  **۱۹ check run روی `7146d5b`، همه success** و هیچ check معلقی وجود ندارد.

### مرزِ دقیقِ این پذیرش/بسته‌شدن — فقط کارِ محدودشدهٔ ادغام‌شده از طریق PR #23

1. دو یافتهٔ A/Lowِ i18n که **خودِ C7** معرفی کرده بود؛
2. ترمیم در **مرز ارائه/‏REST**؛
3. **حفظِ** `code`/status/`data`ِ پایدار و ماشین‌خوان و رفتارِ پیش‌فرضِ فارسی؛
4. **پذیرشِ قاعدهٔ رو‌به‌جلوی لایه‌بندیِ بومی‌سازی** (`project-current-state.md` §I‑1).

### Notes — صریحاً ادعا **نمی‌شود**

- رفعِ **همهٔ** بدهیِ تاریخیِ i18n.
- فراهم‌شدنِ پشتیبانیِ کاملِ انگلیسی یا کامل‌شدنِ جهانی‌سازی (globalization).
- translation‑ready بودنِ **همهٔ** رشته‌های wp‑admin.
- رفعِ بدهیِ تاریخیِ i18n در Domain/Application (۱۳ نقطهٔ Domain و ۱۹ نقطهٔ Application
  دست‌نخورده و **بدهیِ تحمّل‌شده** باقی می‌مانند — تحمّل، نه الگو).
- **بسته‌شدنِ Phase 2** — ‏Owner Roadmap Phase 2 همچنان **IN PROGRESS** است.
- ارتقای تکنیکِ **تطبیقِ دقیقِ پیامِ منبع** (‏exact‑source‑message match) به معماریِ
  ترجیحیِ بلندمدت: این تکنیک یک سازگاریِ **گذرا و محدودشده** است و با این بسته‌شدن
  به الگو تبدیل نمی‌شود.
- ‏**C10 شروع نشده و مجاز نیست.** عملکرد: **شواهد benchmark واقعی اما محدودِ Staging موجود
  است** — گامِ قابل‌اجرای `ab` (‏p50/p95/p99 + RPS + error rate) در job ‏`staging-gate` از
  ‏`.github/workflows/pilot-gate.yml` و نتایجِ اجراشده در `report-pilot-gate.md` §8. اما آن
  محیط **محیط مرجع/تجاریِ کانونی نیست** و همان گزارش **صریحاً ادعا نکرد** اهدافِ مصوب آنجا
  پاس شده‌اند (§8: «اهداف مصوب (هیچ‌کدام پاس‌شده اعلام نمی‌شوند)»؛ داوری Quality Gate عملکرد
  به بنچمارکِ سرور مرجع موکول است — Runbook §12.3، ‏BLOCKED_BY_ENVIRONMENT). پس **عملکردِ
  محیط مرجع/تجاری در برابر آستانه‌های NFR همچنان اندازه‌گیری‌نشده/اعتبارسنجی‌نشده است**، و
  همچنین هدفِ سربارِ صفحات عمومی (‏p95 < 100ms)، اندازه‌گیریِ تعداد کوئری/‏N+1، حافظه، و بارِ
  معنادارِ چندکلینیکی. **هیچ عددِ Staging اثباتِ عملکردِ Production نیست.**
- ‏**Phase 3 آغاز نشده.** ‏**Migration `0021` نه ساخته و نه تصویب شد** (آخرین migration = `0020`).
- ‏**PR #13 دست‌نخورده** باقی ماند (OPEN + DRAFT تاریخی).

### Changed (فقط مستندات)

- ‏`docs/phase-reports/phase2-state.md` — ثبتِ بسته‌شدن رسمی C9، چک‌پوینت `7146d5b`،
  گیت‌های پس‌از‌ادغام همان SHA، و سبزیِ تأییدشدهٔ Integration روی head `c92737b`.
- ‏`docs/project-current-state.md` — چک‌پوینت یکپارچه، جدول وضعیت ادغام (ردیف‌های PR #23/#22)،
  و رکورد پذیرش رسمی C9 در §K.
- ‏`docs/handoff/phase2-c6-to-next-agent.md`، ‏`docs/governance/project-phase-taxonomy.md`،
  ‏`docs/README.md`، ‏`docs/roadmap/roadmap.md`، ‏`CHANGELOG.md` — هم‌ترازی تداوم.

## [Unreleased] — 2026-09-12 — اصلاحاتِ مستنداتیِ پس از بازبینیِ مستقلِ معماریِ طراحیِ Tenant Context (حکمِ مالک: `B`؛ فقط مستندات)

**زمینه:** بازبینیِ **فقط‌خواندنیِ** Draft PR #26 و سندِ کانونیِ
`docs/architecture/phase2-tenant-context-remediation-design.md` توسط ایجنت، سپس **تصمیمِ صریحِ مالک:**
**`B — NEEDS SMALL DOCUMENTATION CORRECTIONS BEFORE ACCEPTANCE`** (بدونِ merge). این ورودی **فقط
مستندات** است: **هیچ کد محصول، تست، workflow/CI، schema یا migration‌ای تغییر نکرد/ساخته نشد/اجرا نشد**
و **هیچ شمارهٔ migration آینده‌ای رزرو نشد** (آخرین migration = `0020`).

### C-1 (must-fix) — تصحیحِ گزارهٔ نادرستِ §۵-D-2 دربارهٔ credentialِ SMS

- جملهٔ «Secret/API key هرگز در `cpms_settings` ذخیره نمی‌شود (فقط wp-config/env)» **با کدِ جاری و با
  ‏`ADR-0025:44-45` در تضاد بود** و حذف/جایگزین شد. **واقعیتِ راستی‌آزمایی‌شده با بازرسیِ کد:**
  credentialِ پنلِ SMS **per-Clinic** در کلیدِ **`sms.auth`** از `cpms_settings` ذخیره می‌شود، به‌صورتِ
  **sealed** ‏(AES-256-GCM: `{v, nonce, tag, data}` + `last4`) — نوشتن `SmsService.php:348`، خواندن
  ‏`:646-660`، رمزگشایی **فقط در لحظهٔ call به provider** ‏`:667+`؛ ‏`CredentialVault.php:7-15`.
- **‏`plaintext` هرگز** در settings/HTML/log/REST/audit نیست (کپیِ audit با `[redacted:credentials]` —
  ‏`Settings.php:145-147`, `:239-243`) ⇒ قاعدهٔ درست «**plaintext ممنوع**» است، نه «ذخیره در settings ممنوع».
- **کلیدِ Vault سطحِ نصب است** (`CPMS_SECRET_KEY` یا Saltهای نصب) ⇒ **رمزنگاری به‌خودیِ خود ایزولاسیونِ
  Clinic را enforce نمی‌کند**؛ اپلیکیشن **باید پیش از بازیابی/رمزگشایی، Clinicِ درست را اعتبارسنجی و
  resolve کند**. دامنهٔ ایزولاسیونِ per-Clinic صریح شد: `sms.provider` · قالب/‏`template_id` ·
  `sms.sender`/پارامترها · `sms.advanced` · **و `sms.auth` (sealed credential)**. **تضمینِ رمزنگاری بیش از
  حدِ واقعی بیان نشد.**

### C-2..C-9 — سایر اصلاحاتِ مستنداتی (همه با راستی‌آزماییِ مجددِ شاهد)

- **C-2:** اصلاحِ ترتیبِ شمارهٔ ردیف‌های جدولِ §۱ (ردیفِ ۱۴ پیش از ۱۳ آمده بود).
- **C-3:** تکمیلِ §۱ ردیف ۴ — `ScopeContext` در production در **سه** مسیر ست می‌شود: Job/Export، REST
  Trusted context، و **صفحاتِ wp-admin** با `App::replaceExplicitScope`
  ‏(`ClinicianAdminPage.php:413/456/491/509`؛ `App.php:884`).
- **C-4:** ثبتِ **سابقهٔ کاریِ موجود** به‌عنوانِ ردیفِ ۱۵ §۱ — ‏`report.export` امروز `clinic_id` را در
  ‏`payload_json` persist می‌کند، **fail-closed** اعتبارسنجی می‌کند (`clinic_id ≤ 0` ⇒
  ‏`CLINIC_SCOPE_REQUIRED`)، scope را bind و در **`finally`** restore می‌کند
  ‏(`ExportService.php:74-80`, `:112-126`, `:393-404`, `:410-422`) ⇒ انتخابِ مکانیزمِ contextِ per-job
  ‏**greenfield نیست**.
- **C-5:** تصحیحِ طبقهٔ `appt.reminder` در §۲-A-2 از **T** به **W** — رفتارِ جاری **جاروی سراسریِ بدونِ
  predicate کلینیک** با انتسابِ per-row است (`ApptReminderHandler.php:46-58`)؛ **هیچ shardingِ
  per-Clinic‌ای وجود ندارد و ادعا نشد**؛ همچنین تصریح شد **T-per-Clinic برای یادآوری‌ها کافی نیست**
  (چند Location با timezone متفاوت ⇒ C-1/C-2).
- **C-6:** ثبتِ **منبعِ سومِ timezone** = کلیدِ `setup.clinic.timezone` و **قطعِ اتصالِ راستی‌آزمایی‌شده**:
  ویزارد آن را می‌نویسد (`CpmsSetupWizard.php:269`, `:585-600`) ولی `clinicTimezone()` **فقط**
  ‏`cpms_clinics.timezone` را می‌خواند (`Settings.php:282-289`) و **هیچ مسیرِ production‌ای** پس از seedِ
  ‏`0001:736` آن ستون را نمی‌نویسد ⇒ **انتخابِ timezone در ویزارد امروز در runtime مؤثر نیست**
  (‏«مؤثر» خوانده نشد).
- **C-7:** افزودنِ **C-9/C-10** به §۴ — ‏`slots.generate` تاریخ/افق را با `gmdate('Y-m-d')` یعنی **UTC**
  محاسبه می‌کند (`SlotsGenerateHandler.php:29-30`) و `visits.no_show` cutoffِ **UTC** را با مقادیرِ
  **محلیِ** `slot_date/slot_time` مقایسه می‌کند (`VisitService.php:485-491`؛
  ‏`VisitRepository.php:330-342`) ⇒ هر دو **صریحاً در دامنهٔ remediationِ timezone** هستند
  (پیامدها به‌عنوانِ **استنتاج** ثبت شد، نه مشاهدهٔ اجراشده؛ **بدونِ تعمیمِ فراتر از شاهد**).
- **C-8:** افزودنِ **E-7** — تنها ایندکسِ `cpms_operational_logs` یعنی `idx_oplog_level (level, created_at)`
  ‏(`0001:709`) به‌دلیلِ **قاعدهٔ leftmost-prefix** الگوی دسترسیِ retentionِ امروز
  (`DELETE ... WHERE created_at < %s` — `OpLogCleanupHandler.php:27-33`) را **پوشش نمی‌دهد** و آن حذف
  **بی‌کران (بدونِ `LIMIT`)** است. راه‌حل‌های ممکن (chunked delete، ایندکسِ leading بر `created_at`)
  **فقط جهتِ طراحی** ثبت شد — **بدونِ ایندکسِ speculative و بدونِ پیاده‌سازی**.
- **C-9:** تعیینِ **منبعِ حقیقتِ registryِ Jobها = `App::dispatcher()`/`RECURRING_JOBS`**
  ‏(`App.php:1002+`, `:1045-1065`؛ **۱۵ نوعِ ثبت‌شده**، ۱۳ نوع زمان‌بندی‌شده + دو نوعِ رویدادمحور) و
  ثبتِ این‌که `background-jobs.md` §۲ **drift دارد و منبعِ حقیقتِ runtime نیست** — **بدونِ بازنویسیِ
  تاریخچه** (یادداشتِ drift در همان سند + `drift-register.md` §۹-B).

### §A-3 جدید — طبقه‌بندیِ T/S/W برای ۱۵ نوعِ واقعی (مدلِ طراحیِ مصوب، نه پیاده‌سازی)

- جدولِ کامل با **تفکیکِ اجباریِ** «رفتارِ جاریِ runtime (راستی‌آزمایی‌شده)» از «طبقهٔ هدف»، به‌همراهِ
  وابستگیِ جاری به Settings، دسترسیِ tenant-sensitive، لزومِ `clinic_id` روی Job و مجاز بودنِ `NULL`.
- طبقهٔ هدفِ `backup.run` و `license.refresh` = **S ولی ⚠️ مشروط به §۸-۱**؛ ‏`cleanup.oplog` = **S**
  (پس از §۸-۲)؛ ‏`sms.send` و `report.export` = **T**؛ بقیه = **W** یا **S** مطابقِ جدول.
- **‏`NULL` هرگز به‌طور خودکار «system» نیست** — معنا فقط از **طبقهٔ ثبت‌شدهٔ همان نوع** می‌آید؛
  **‏`clinic_id = 0` و Clinic مصنوعی ممنوع** (بدون تغییر).

### §۸ — وضعیتِ بازبینی‌شدهٔ شش سوالِ پیش از هر migration آینده (تصمیماتِ مالک)

- **۸-۱ 🟢 APPROVED DIRECTION (در سطحِ اصل):** انتزاعِ اختصاصیِ اپلیکیشن/repository روی **WordPress
  Options API** برای پیکربندیِ اسکالرِ **اثبات‌شده سطحِ نصب**، با ترجیحِ **`autoload=no`** برای مواردِ
  غیرِ hot-path/حساس (سابقهٔ بومیِ راستی‌آزمایی‌شده: `cpms_otp_pepper` با `add_option(..., '', 'no')` —
  ‏`OtpService.php:521-527`). ⛔ **انتقالِ فله‌ای بر پایهٔ اشتراکِ prefix ممنوع** — semanticِ هر کلید
  جداگانه راستی‌آزمایی می‌شود. ⛔ وضعیتِ **ساخت‌یافتهٔ** license در جدول‌های اختصاصیِ سطحِ نصب
  ‏(`cpms_license_install`/`cpms_license_state` — Migration `0008`) **جابه‌جا نمی‌شود**. ⏳ **فهرستِ دقیقِ
  کلیدها نهایی نشد.**
- **۸-۲ ✅ RESOLVED:** ‏`retention.oplog_days` = **نصب‌گسترده** — مبنای دوگانه: رفتارِ قابلِ اجرایِ امروز
  (یک `DELETE` سن‌محورِ کلِ جدول، بدونِ بُعد tenant) + شاهدِ **تاریخیِ** محصول
  ‏(`settings-reference.md:5` v1.5؛ `agent-guide.md:658` — پیش‌فرضِ ۹۰ روز «مصوبِ کارفرما»).
  ⚠️ **مرزِ ضدِتعمیم:** این حکم **فقط** دربارهٔ همین کلید است؛ سایرِ کلیدهای retention/purge
  ‏(`notif.archive_days`، `hw.version_keep`/`hw.version_max_age_days`، `retention.audit_years`/`record_years`،
  ثابت‌های `Idempotency::cleanup(90)`/`RateLimiter::cleanup(2*86400)`) **از آن استنتاج نمی‌شوند** و
  نیازمندِ راستی‌آزمایی/تصمیمِ **جداگانه**‌اند. retentionِ per-Clinic در آینده ⇒ **بازطراحیِ
  tenant-awareِ صریح**.
- **۸-۳ 🟢 APPROVED DESIGN MODEL:** ‏T/S/W + جدولِ §A-3 (‏۱۵ نوعِ واقعی). **ثبتِ اجرایی در registryِ کد
  انجام نشده** و طبقهٔ `backup.run`/`license.refresh` **مشروط** است.
- **۸-۴ ⛔ schema/migration NOT AUTHORIZED:** فقط جهتِ بازبینی‌شده ثبت شد (لزومِ انتساب برای رویدادهای
  tenant-scoped؛ ‏`clinic_id BIGINT UNSIGNED NULL` به‌عنوانِ **کاندید**؛ **بدونِ `location_id`** مگر نیازِ
  query/semanticِ اثبات‌شده؛ فقدانِ ایندکسِ مناسب برای queryِ فقط-`created_at`). **استراتژیِ دقیقِ
  FK/ایندکس/backfill/cutoff نهایی و کانونی نشد** — از جمله راهبردِ **«NULLِ دو-دوره‌ای» فقط یک گزینهٔ
  در حالِ بررسی است، نه تصمیمِ نهایی**.
- **۸-۵ ⏳ OPEN — NOT MEASURED:** کدِ مخزن نمی‌تواند جمعیتِ واقعیِ صفِ production را ثابت کند و **هیچ
  عددی ثبت نشد**. نمونهٔ پرس‌وجوی اندازه‌گیری با **abstractionِ DBِ پروژه** (`$db->table('cpms_jobs')`)
  نوشته شد، چون **prefixِ وردپرس محیط‌محور است** و `wp_` ثابت در سندِ معماریِ عالم‌گیر ثبت نمی‌شود.
- **۸-۶ ✅ RESOLVED برای انواعِ جاریِ Job:** ‏`location_id` روی نوبت/ویزیت **snapshotِ زمانِ ساخت** است و
  **مسیرِ تغییرِ معمولی ندارد**؛ **reschedule ردیفِ نوبتِ جدید می‌سازد**؛ ‏`cpms_locations` **هیچ
  نویسندهٔ production‌ای ندارد** ⇒ جهتِ مصوب: اشتقاقِ Location از **آبجکتِ مرجعِ authoritative در زمانِ
  اجرا**. ⚠️ اگر semanticsِ آینده اجازهٔ تغییرِ Location بدهد ⇒ **بازنگریِ صریحِ قرارداد** (نه تغییرِ
  خاموشِ retry). ⏳ **زنجیرهٔ اشتقاقِ Location برای آبجکت‌های بدونِ `location_id`**
  ‏(`cpms_follow_ups`، `cpms_notifications`، `cpms_sms_messages`) **باز مانده است**.

### تست‌ها (فقط مشخصات — هیچ تستی نوشته/اجرا نشد)

- ‏**RT-1..RT-12 حفظ** و با شاهد تدقیق شدند: RT-2 (تفکیکِ «تاریخ/زمانِ محلی» از «quiet hours» + fixtureِ
  ردیفِ واقعیِ Location دوم، چون **هیچ مسیرِ محصولی برای ساختِ آن وجود ندارد**) · RT-3 (سنجشِ **هویتِ
  credential/پیکربندی**، نه فقط provider ID — چون کلیدِ Vault سطحِ نصب است) · RT-4 (cron/CLI بدونِ کاربرِ
  WP؛ ثبتِ رفتارِ **جاری** = افتادنِ **کلِ tick** و هدف = fail-closedِ per-job) · RT-6 (پوششِ **همهٔ**
  کش‌های سطحِ process: ‏`Settings::$cache`، `App::$settings/$dispatcher/$smsService` و **registry/providerهای
  SMS**) · RT-7 (همان Clinic در retry + Locationِ authoritative + assertِ تغییرناپذیریِ snapshot) ·
  RT-8 (**بدونِ side-effectِ جزئی** پیش از reject) · RT-9 (افزودنِ `slots.generate` و `visits.no_show`) ·
  RT-10 (**evidence-driven**؛ بدونِ تکرارِ literal-normalizationِ Migration `0020`) · RT-11 (تفکیکِ «سمتِ
  نوشتنِ امروز» از «enforceِ خوانندهٔ آینده» که **موکول به وجودِ خواننده** است) · RT-12 (روی **۱۵ نوعِ
  واقعی** + قراردادِ سازگاریِ `T ⇒ غیرتهیِ معتبر / S,W ⇒ NULL`).
- **‏RT-13 و RT-14 افزوده شدند:** ‏RT-13 = پیکربندیِ سطحِ نصب **بدونِ contextِ Clinic** حل شود و **هیچ**
  ‏`clinic_id = 0`/Clinic مصنوعی ساخته نشود؛ RT-14 = **ایزولاسیونِ شکستِ per-job درونِ یک tick**.
  ‏**RT-15 اضافه نشد** (الزامِ سراسریِ خانوادهٔ retention بدونِ شاهدِ semanticِ جداگانه).
- **‏`۱۲ تستِ RED` به `۱۴ تستِ RED ‏(RT-1..RT-14)` به‌روز شد** — هیچ تستِ موجودی
  skip/weaken/quarantine/حذف نشد.

### Drift records (کوچک و شاهددار — `docs/drift-register.md` بخش ۹ جدید)

- **۹-A:** تناقضِ داخلیِ `settings-reference.md` — سطرِ `:12` («Secret/API Key در این جدول ذخیره
  نمی‌شود») در برابرِ **همان سند** `:56` و §Secrets `:106` و `ADR-0025:44-45` (ذخیرهٔ sealed در
  ‏`cpms_settings.sms.auth`). 🕒 DEFERRED — خودِ `settings-reference.md` **دست‌نخورده** ماند.
- **۹-B:** جدولِ §۲ `background-jobs.md` در برابرِ registry واقعیِ runtime — نام‌های ثبت‌نشده
  ‏(`appt.expire_pending`، `ocr.recognize`، `cleanup.holds`، `audit.chain_verify`، `temp.cleanup`)،
  نام‌های ناهمسان (`no_show.detect` ↔ `visits.no_show`؛ `cleanup.idempotency` ↔ `cleanup.idem`)، انواعِ
  ثبت‌شدهٔ غایب (`cleanup.oplog`، `cleanup.rate_limits`، `sms.send`)، و تفاوتِ «فرکانس/افقِ» ثبت‌شده با
  رفتارِ واقعی (`scheduleRecurringJobs()` در هر tick با payloadِ تهی؛ افق از `booking.max_future_days` =
  ‏**۶۰** روز). 🕒 DEFERRED — **بدونِ بازنویسیِ جدولِ تاریخی** (فقط یادداشتِ drift).
- **۹-C:** docblockِ کهنهٔ `ClinicianRepository.php:17` («همه کوئری‌ها clinic_id=1») در برابرِ کوئری‌های
  parameterizedِ واقعی (`:30/39/41`, `:76/80`). 🕒 DEFERRED — **هیچ فایلِ PHP‌ای تغییر نکرد**.
- **صریح‌سازی:** هیچ‌یک از این سه مورد **نقصِ امنیتیِ جاری یا نشتِ cross-clinic ثبت نمی‌کند**؛ به‌طورِ
  خاص **`cpms_operational_logs` هیچ خواننده/UI/APIِ production‌ای ندارد** ⇒ **ادعای نشتی ثبت نشد**.

### تصحیحِ شماره‌گذاریِ migration (بدونِ رزرو)

- هر عبارتِ **رزروکنندهٔ شمارهٔ migration آینده** در سندِ طراحی و در اشاره‌های کانونیِ
  ‏(`docs/README.md`، `background-jobs.md` §۵، `phase2-state.md`، `project-current-state.md`) به
  **«پیش از هر migration آینده»** تبدیل شد. **‏`0021` وجود ندارد، تصویب نشده و رزرو نشده است**؛
  **شماره و محتوای migration بعدی فقط هنگامِ تصویبِ اولین برشِ پیاده‌سازیِ migration‌دار تعیین می‌شود**،
  و **هیچ الزامی وجود ندارد که اولین PRِ پیاده‌سازی migration داشته باشد**.

### Changed (فقط مستندات)

- ‏`docs/architecture/phase2-tenant-context-remediation-design.md` — C-1..C-9 · §A-3 جدید · §۳-B-1 به‌روز ·
  §۴ (جدولِ سه منبعِ timezone + C-9/C-10) · §۵-D-2 بازنویسی‌شده · §۶ (E-6/E-7) · §۷ (یادداشت‌های
  provenance/‏`0020`/payloadِ تهی) · §۸ بازنویسی‌شده · §۹ ‏(RT-1..RT-14) · §۱۰ · §۱۱ (ردیفِ Provenance جدید).
- ‏`docs/architecture/background-jobs.md` — یادداشتِ driftِ §۲ + بازنویسیِ اشارهٔ §۵ (منبعِ حقیقتِ registry).
- ‏`docs/drift-register.md` — بخش ۹ جدید (‏۹-A/۹-B/۹-C).
- ‏`docs/README.md`، `docs/phase-reports/phase2-state.md`، `docs/project-current-state.md` — هم‌ترازیِ
  اشاره‌های کانونی (بدونِ رزروِ شمارهٔ migration؛ ‏۱۴ تستِ RED؛ §A-3).
- ‏`docs/agent-guide.md` — ورودیِ الحاقیِ §۱۰ (append-only؛ بدونِ بازنویسیِ ورودی‌های پیشین).
- ‏`CHANGELOG.md` — همین ورودی.

### صریحاً ادعا **نمی‌شود**

- پیاده‌سازیِ هر بخشی از این طراحی (contextِ per-job، registryِ طبقه‌ها، فروشگاهِ تنظیماتِ سطحِ نصب،
  انتسابِ لاگ، timezoneِ Location) — وضعیتِ اجرا = **NOT IMPLEMENTED**.
- نوشتن/اجرای هر تست (‏RT-1..RT-14 فقط مشخصات‌اند)؛ هیچ تستِ موجودی تضعیف/حذف نشد.
- وجودِ هر migration، تغییرِ schema، یا رزروِ شمارهٔ migration آینده.
- **نشتِ cross-clinicِ `operational_logs`** یا نشتِ Health UI (هیچ مسیرِ خواندنِ production‌ای اثبات نشد).
- هر ادعای NFR/بار/مقیاس‌پذیری/آمادگیِ تجاری؛ **بستنِ Phase 2**؛ شروع/پاس‌شدنِ **Phase 2 End Gate**؛
  شروعِ **Phase 3** یا **Phase 17**.
- تبدیلِ توصیهٔ ایجنت به تصمیمِ مالک: مواردِ 🟢/✅ §۸ **فقط** بازتابِ تصمیماتِ صریحِ مالک (2026-09-12) است
  و مواردِ ⏳ همچنان **OPEN**‌اند.
- **C10 = CLOSED** با همان دامنهٔ محدودشدهٔ پیشین (بازبینیِ شواهد) — بدون تغییر. **Phase 2 = IN PROGRESS.**
- ‏**PR #26 همچنان DRAFT است** (Ready/merge نشد) و **PR #13 دست‌نخورده** (OPEN + DRAFT).


## [Unreleased] — 2026-09-12 — بستن رسمی C10 + الزام دائمی توپولوژی‌های استقرار (فقط مستندات)

- **C10 CLOSED** با تصمیم صریح مالک (دامنهٔ محدودشدهٔ بازبینی شواهد؛ بدون ادعای NFR/بار/مقیاس‌پذیری؛
  Phase 2 همچنان IN PROGRESS؛ Phase 3 / Phase 17 NOT STARTED). هم‌ترازی در `c10-performance-evidence.md`،
  `phase2-state.md`، `project-current-state.md`، `project-phase-taxonomy.md`، `roadmap.md`، `docs/README.md`.
- **ADR-0031 §۸ / AD-17** — الزام دائمی محصول «یک هسته، سه توپولوژی استقرار» (مطب تک‌پزشک؛ کلینیک چندپزشک
  با یک/چند Location؛ سازمان چندکلینیکی) ثبت شد. **بدون هیچ تغییر کد/تست/workflow/schema/migration** (migration
  ‏0021 ایجاد نشده).

## [Unreleased] — 2026-09-12 — آشتی‌دهیِ «۵۴» تاریخی با وضعیتِ جاریِ runtime (فقط مستندات)

- **`۵۴` = سرشماریِ تاریخیِ Phase 0** (۵۴ hardcode در ۲۳ فایل؛ به‌همراهِ ۳ Default-Parameter = ۵۷ در
  ۲۶ فایل) و **بدون بازنویسی** در گزارش‌های تاریخی حفظ شد. **وضعیتِ راستی‌آزمایی‌شدهٔ جاری (2026-09-12):**
  نقضِ tenant-default در runtime فعال = **`۰`** · hardcode‌های Tenant Tripwire = **`۰`** ·
  allowlist = **`[]`** · suspects = **۱** (موردِ sanction‌شدهٔ `SystemClinicResolver.php:52`) ·
  هر ۳ Default-Parameter تاریخی **حذف شده‌اند** · `DEFAULT 1` سطحِ schema از هر ۳ جدول با Migration
  ‏`0016` برداشته شد. **ادعای «۵۴ نقصِ جاری» نشده و نمی‌شود.**
- **§D‑1 جدید در `docs/project-current-state.md`** (جدولِ کاملِ شاهدِ قابلِ اجرا + عبارتِ کانونیِ مجازِ
  گزارش‌دهی) · یک یادداشتِ «وضعیتِ جاری» در `docs/architecture/phase0.5-target-model.md` §الف‑۶
  (بدون دست‌کاریِ اعداد/جداول/فرمان‌های تاریخی) · تصریحِ یک‌خطی روی قاعدهٔ AD-13 در
  `docs/agent-guide.md` · یادداشتِ «pinned به SHA تاریخی» روی جملهٔ `6e5d48c` در §D (مسیرِ trustedِ
  REST پس از C7 وجود دارد).
- **ثبتِ یک پاکسازیِ کوچکِ آینده — انجام نشد:** docblockِ
  ‏`clinic-practice-management/src/Infrastructure/Repository/ClinicianRepository.php:17` هنوز می‌گوید
  «همه کوئری‌ها clinic_id=1 (V1 تک-کلینیک — ADR-0003)». **راستی‌آزماییِ مستقل: کهنه است** — کلاس
  ‏`int $clinic_id` صریح می‌گیرد (`listAll():30`، `create():76`) و هیچ literalِ tenant ندارد. چون این
  تسک **فقط‌مستندات** است، **هیچ فایل PHP‌ای تغییر نکرد**؛ این قلم به‌عنوان cleanupِ **فقط‑کامنتیِ**
  آینده (بدون تغییر رفتار/تست/اثرِ tripwire) ثبت شد.
- **بدون هیچ تغییر کد/تست/workflow/schema/migration** — Migration `0021` ساخته نشد (آخرین = `0020`).

## [Unreleased] — 2026-09-12 — طراحی ترمیم Tenant Context فاز ۲ (APPROVED DESIGN DIRECTION — NOT YET IMPLEMENTED؛ فقط مستندات)

- سند کانونی جدید **`docs/architecture/phase2-tenant-context-remediation-design.md`** — جهت طراحیِ
  **تأییدشده ولی پیاده‌سازی‌نشده** برای: **(A)** Tenant Context صریح/اعتبارسنجی‌شده/ایزوله برای Jobهای
  پس‌زمینه (بدون وابستگی به WP کاربرِ جاری یا REST context؛ برقراری توسط Dispatcher؛ پاک‌سازی در
  `finally`؛ حفظ scope در retry؛ fail-closed برای scope مخدوش/ناقص و نوعِ ناشناخته؛ ممنوعیت حدسِ
  مالکیت tenant) · **(B)** طبقه‌بندی صریح و توجیه‌شدهٔ Jobهای system-wide با **بازماندنِ عمدیِ**
  `backup.run` / `license.refresh` / `cleanup.oplog` و **ممنوعیت مطلقِ** `clinic_id = 0` و Clinic
  مصنوعی/سنتتیک · **(C)** منبع حقیقتِ timezone عملیاتی = **Location** (یک Clinic با چند Location و
  timezone متفاوت؛ Clinic timezone هرگز override نمی‌کند؛ `Asia/Tehran` فقط مقدار سازگاریِ کنترل‌شده و
  هرگز پوشانندهٔ نبودِ scope نیست) · **(D)** رزولوشن پیکربندی SMS per-Clinic مستقل از کاربر/context/
  ترتیب اجرا، از طریق انتزاعِ تمیزِ سطح اپلیکیشن (`SettingsFactory`/`SmsConfigResolver` یا معادل) ·
  **(E)** انتساب tenant در لاگ عملیاتی (**ستون `clinic_id` به‌تنهایی authorization نیست**؛ هر
  خوانندهٔ آینده باید مستقل scope را enforce کند؛ **هیچ نشتیِ اثبات‌نشده‌ای ادعا نشد** — امروز هیچ
  خواننده/UI/API‌ای برای `cpms_operational_logs` وجود ندارد) · **(F)** قواعد backfill/migration برای
  Jobهای legacy (فقط provenance قطعی؛ «تعداد یک Clinic» کافی نیست؛ موارد مبهمِ pending/processing
  fail-closed؛ بدون Clinic ID حدسی؛ idempotent و recoverable).
- **۶ سوالِ بازِ «پیش از Migration `0021`»** صریحاً OPEN/UNSOLVED ثبت شدند *(🔴 تاریخی — اکنون هیچ شمارهٔ migration آینده‌ای رزرو نیست و وضعیتِ این شش سوال بر پایهٔ تصمیماتِ مالک 2026-09-12 در ورودیِ «اصلاحاتِ مستنداتیِ پس از بازبینیِ مستقلِ معماری» به‌روز شد)* (مدل تنظیمات سطح نصب برای
  backup/license؛ semanticsِ retentionِ `cleanup.oplog`؛ فهرست نهاییِ واقعاً system-wide؛ جزئیات
  schema/ایندکس `operational_logs`؛ اندازه‌گیری واقعیِ گذار Job/schemaِ legacy؛ پایداریِ Locationِ
  مشتق‌شده در retry). **Migration `0021` ساخته/تصویب نشد** — آخرین migration = `0020`.
- **مشخصاتِ ۱۲ تستِ RED ‏(RT-1..RT-12)** فقط **ثبت** شد — **هیچ تستی نوشته/اجرا نشد** و همهٔ تست‌های
  موجود بدون تغییر حفظ می‌شوند. **Phase 2 End Gate شروع/تعریف/پاس نشد**؛ Phase 3 / Phase 17 همچنان
  **NOT STARTED**؛ **Phase 2 = IN PROGRESS**.
- **بدون هیچ تغییر کد محصول/تست/workflow/schema/migration/tag/release/version-bump** — فقط مستندات +
  لینک‌های کانونی (`docs/README.md`، `docs/architecture/background-jobs.md`،
  `docs/phase-reports/phase2-state.md`، `docs/project-current-state.md`).

## [Unreleased] — C10 (Performance review) — بستهٔ شواهد عملکرد فاز ۲ (فقط مستندات)

**وضعیت: C10 = CLOSED — پذیرش/بستن رسمی با تصمیم صریح مالک در 2026-09-12** (بستهٔ شواهد یکپارچه در
`origin/main` = `bdb135e9`، PR #25 MERGED؛ ۴ گیت پس‌از‌ادغام success). دامنهٔ بستن فقط بازبینی محدودشدهٔ
شواهد عملکرد است — **نه** انطباق NFR جاری، **نه** عملکرد بار پس از Multi-Clinic، **نه** مقیاس‌پذیری،
**نه** آمادگی تجاری، **نه** Phase 17، **نه** بستن Phase 2؛ اعداد تاریخی تاریخی می‌مانند و اقلام
NOT MEASURED / NOT RETRIEVED بدون تغییر. *(سابقه 2026-09-11: واجد شرایط فنی؛ بستن رسمی مالک PENDING.)* این ورودی فقط مستندات است؛ **بدون هیچ تغییر کد محصول/تست/workflow/schema/migration.**

### Added (docs)
- سند جدید اختصاصی **`docs/phase-reports/c10-performance-evidence.md`** — بستهٔ شواهد عملکردِ داخلیِ LEVEL-2 فاز ۲، محدود به فوندیشن Multi-Clinic: مرزِ صریح با Owner Phase 17 (Performance — NOT STARTED)؛ ثبت شواهد اجراشدهٔ واقعی اما محدودِ Staging (اهداف `performance-baseline.md`؛ نتایج تاریخی `report-pilot-gate.md` §8 — **مقدم بر تغییرات Multi-Clinic ‏C4..C7؛ اثبات وجود/اجرای ابزار، نه عملکرد کد جاری**؛ گام `ab` در job `staging-gate` از `pilot-gate.yml`؛ گیت‌های Pilot/Staging سبز روی کد جاری — جدیدترین روی `bd2634a`، run ‏`34651627290` — **فقط اجرای موفق استپ؛ اعداد جاری قابل بازیابی نیستند و موفقیت workflow ≠ پاس‌شدن آستانه‌های latency**)؛ فهرست صریح NOT MEASURED (عملکرد محیط مرجع/NFR، سربار صفحات عمومی p95<100ms، شمارش کوئری/N+1، حافظه، بار معنادار چندکلینیکی) به‌عنوان شواهد آینده (عمدتاً Phase 17 / اعتبارسنجی انتشار) — **نه بلوکر C10**؛ خلاصهٔ بازبینی static محدود فاز ۲ (**هیچ نقص عملکردی VERIFIED نیازمند remediation نیافت**؛ بازرسی کد ≠ عملکرد اندازه‌گیری‌شده؛ عدم وجود سراسری N+1 ادعا نمی‌شود)؛ ریسک‌های ثبت‌شدهٔ مبتنی بر شواهد (مشاهدهٔ گذرای Deadlock روی `_transient_cpms_migrate_lock` در c=100 → Backlog؛ کلیدهای کش آینده tenant-aware)؛ و حکم برچسب تاریخی «End Gate (۲۶بندی)» — **هیچ فهرست کانونیِ تعریف‌شدهٔ ۲۶بندی در مخزن جاری یا تاریخچهٔ ردیابی‌شدهٔ بازرسی‌شدهٔ Git یافت نشد**؛ بازسازی ۲۶ بند انجام نمی‌شود؛ منشأ عدد به‌عنوان provenance ثبت نمی‌شود.
- به‌روزرسانیِ حداقلی پیوستار (بدون بازنویسی تاریخچه): `phase2-state.md` (§C10 جدید + Queue + چک‌پوینت جاری `bd2634a` و گیت‌های پس‌از‌ادغام آن)، `project-current-state.md` (بولت وضعیت C10)، `project-phase-taxonomy.md` (T4/crosswalk/بولت وضعیت)، `roadmap.md` (ردیف Phase 2).

### Notes
- **بدون Migration** (`0001..0020` ثابت؛ `0021` ساخته/تصویب نشد). **Phase 3 / Phase 17 / End Gate فاز ۲ شروع نشدند.** **Phase 2 = IN PROGRESS.** **PR #13 دست‌نخورده.**
- هیچ بهینه‌سازی عملکردی پیاده نشد؛ هیچ ابزار benchmark افزوده نشد؛ هیچ load test جدیدی اجرا نشد؛ **هیچ آستانهٔ NFR پاس‌شده اعلام نشد** — شواهد Staging اثبات عملکرد Production نیست.

## [Unreleased] — C9 (i18n) — پیاده‌سازی محدودشده: translation-ready شدن دو پیام انسانیِ معرفی‌شده توسط C7 در مرز REST

**وضعیتِ جاری: ادغام‌شده در `main` و C9 = CLOSED (ورودیِ بالای همین فایل را ببینید).**
**وضعیتِ تاریخیِ زمانِ تحویل (حفظ‌شده، بازنویسی‌نشده):** در لحظهٔ تحویل، پیاده‌سازیِ
محدودشدهٔ C9 کامل بود و حداکثر وضعیتِ مجازِ پیش‌از‌ادغام
«پیاده‌سازیِ محدودشده کامل / READY FOR ARCHITECT MERGE REVIEW» بود و **C9 بسته نبود**؛
بستن رسمی به‌عنوان یک تصمیمِ تداومیِ **پس‌از‌ادغام** — فقط بر پایهٔ SHA واقعیِ
ادغام‌شده در `main` + سبزیِ گیت‌های پس‌از‌ادغامِ همان SHA — محفوظ گذاشته شده بود.
آن شرایط سپساً برآورده و مستقل راستی‌آزمایی شد و مالک رسماً پذیرفت/بست.
تحویل: **PR #23** (base = `0fd5c27`) — **اکنون MERGED** در `7146d5b`.

### دامنهٔ محدودشده (دقیقاً دو یافته — هر دو A, Low)

هر دو رشتهٔ انسانی توسط **خودِ C7** معرفی شده‌اند (نه بدهی قدیمی):

| # | یافته | کامیت معرفی‌کننده | بستهٔ کاری | کد | HTTP | data |
|---|---|---|---|---|---|---|
| ۱ | `ScheduleService::requireClinicianForTrustedClinic()` — ‏`src/Application/Booking/ScheduleService.php:389` | `04a7a79ecff11ccc00a80b9fb68a1cc2d1167cf4` | C7‑S5 (PR #20) | `CLINIC_SCOPE_REQUIRED` | 400 | `[]` |
| ۲ | `FinanceService::requireTrustedClinicId()` — ‏`src/Application/Finance/FinanceService.php:1111` | `c4cf90240413f4fdf72682b5071b36da89fb37a5` | C7‑S3 (PR #20) | `CLINIC_SCOPE_REQUIRED` | 400 | `[]` |

اثبات provenance: ‏`git log -S'<literal>'` برای هر دو **دقیقاً یک کامیت** برمی‌گرداند
(رشته یک‌بار اضافه و هرگز تغییر نکرده) و `git blame` همان SHA را تأیید می‌کند. برای
مورد ۲، نسخهٔ پیش از C7 ‏(`explicitTrustedClinicId(): ?int`) فقط `null` برمی‌گرداند و
**هیچ پیام انسانی نداشت**. سه محلِ دیگرِ `CLINIC_SCOPE_REQUIRED` در `src/`
(‏`ExportService:398` ← `f2c0ca6`/C6، ‏`SystemClinicResolver:44` ← `1f8b36d`/P2‑B،
‏`TrustedClinicEstablisher:63` ← `f88fcdc`/C6) **پیش از C7** هستند و عمداً دست نخوردند.

### Changed

- **`src/Rest/ScheduleController.php`** — در همان مرز موجودِ `wrap()`: فقط واریانتِ
  واجدِ شرایط (`errorCode === 'CLINIC_SCOPE_REQUIRED'`) با msgid **literal** و دامنهٔ
  `cpms` translation‑ready شد. در این مرز تنها منبعِ آن کد همان گارد C7‑S5 است، پس خودِ
  کد برای تشخیص کافی است.
- **`src/Rest/FinanceController.php`** — در همان مرز موجودِ `staff()` (شاخهٔ
  `FinanceException`): فقط واریانتِ واجدِ شرایط، با **کدِ پایدار + تطبیقِ بایت‌دقیقِ خودِ
  پیامِ منبع** (`errorCode === 'CLINIC_SCOPE_REQUIRED' && $message === '<همان literalِ C7>'`).
  این شرط **ضروری** است: `FinanceService::trustedClinicId()` (مسیر `listServices`/`summary`)
  همان کد را از `SystemClinicResolver` با پیامِ **پویا** (شاملِ تعداد Clinicها) و
  `data['clinic_count']` باز‌نگاشت می‌کند و باید دست‌نخورده عبور کند. از **شکلِ `data`
  به‌عنوان شناسه استفاده نشد**: ‏`[]` مقدارِ پیش‌فرضِ سازندهٔ `FinanceException` است، هیچ
  قراردادِ معناییِ مستندی ندارد (‏ADR‑0019 و `error-codes.md` هیچ معناشناسی‌ای برای `data`
  تعریف نکرده‌اند)، و یک `ScopeRequiredException` با همین کد و `data` خالی از قبل در
  `TrustedClinicEstablisher` موجود است. تطبیقِ پیام **fail-safe** است: اگر literalِ سرویس
  عوض شود شرط برقرار نمی‌شود و پیامِ واقعیِ سرویس دست‌نخورده عبور می‌کند و assertionِ
  ضدِّواگراییِ A2 واگرایی را قرمز می‌کند. این **یک تکنیکِ گذرا و محدودشده** است، نه
  معماریِ مطلوبِ بلندمدت. شاخهٔ `VisitException` بدون تغییر است.

هیچ فایل Domain یا Application تغییر نکرد؛ هیچ `phpcs:ignore` اضافه نشد؛ هیچ migration
یا تغییر schema؛ هیچ ابزار/workflow جدید CI؛ هیچ تغییری در پیکربندی WPCS.

### Added (tests)

- **`tests/Integration/C9RestMessageI18nTest.php`** (۶ تست) — فقط رفتارِ بیرونیِ قابل
  مشاهده (پاکت REST: ‏`code`/`message`/`data`/HTTP + اثرِ سمت DB). هیچ تستی اجرا شدنِ
  gettext داخل `ScheduleService`/`FinanceService` را assert نمی‌کند.
  - **A — پیش‌فرض:** ‏`code` = `CLINIC_SCOPE_REQUIRED`، ‏`400`، ‏`data` دقیقاً
    `{status: 400}`، و `message` فارسیِ decode‌شده بایت‌به‌بایت برابر خروجی جاری
    (۱۰۲ بایت برای Schedule؛ ۱۵۶ بایت با **ZWNJ/U+200C** برای Finance) و برابر
    `getMessage()` همان استثنای سرویس واقعی.
  - **B — ترجمه:** با فیلتر core ‏`gettext_cpms` در مرز REST، فقط `message` عوض می‌شود؛
    ‏`code`/`status`/`data` یکسان می‌مانند.
  - **C — تفکیک‌کنندهٔ منفی:** واریانتِ resolver با `data['clinic_count']` و پیام پویا
    دست‌نخورده عبور می‌کند و literal/ترجمهٔ C7 جای آن نمی‌نشیند (نگهبانِ نگاشتِ
    صرفاً code‑keyed).
  - **D — امنیت:** پاکت ۴۰۴ غیرافشایِ `CLINIC_NOT_FOUND` («پزشک یافت نشد») برای پزشکِ
    Clinic خارجی بایت‌به‌بایت حفظ می‌شود و هیچ ردیفی درج نمی‌گردد (fail‑closed).

**زنجیرهٔ RED→GREEN (شواهد اجرایی = GitHub Actions؛ PHP در sandbox روی PATH نبود):**
دقیقاً همان دستورِ Integration ‏(`php vendor/bin/phpunit --no-configuration
--bootstrap tests/integration-bootstrap.php tests/Integration`). روی کامیتِ فقط‑تست
`81d4e8d` (run `34630765255`) نتیجه **`Tests: 674, Assertions: 4571, Failures: 2`** بود —
و آن دو شکست **دقیقاً** دو تستِ «translation‑readiness» (بخش B) بودند؛ چهار تست دیگر
(A/C/D) سبز. یعنی RED واقعی و محدود به همان شکافِ مورد نظر بود، بدون تضعیف fixture و
بدون تغییر رفتارِ امنیتیِ مورد انتظار.

### معماری رو‌به‌جلو (قاعدهٔ دائمی)

- **Domain** هیچ وابستگیِ مستقیمِ جدیدی به i18n/ارائهٔ WordPress **نمی‌گیرد**؛ کدِ جدیدِ
  Domain نباید `__()` یا معادلِ آن را صدا بزند.
- **کدِ کسب‌وکاری/سرویسیِ Application** به‌صورت الگوی پیش‌فرض **coupling مستقیمِ جدیدی**
  با i18n/ارائهٔ WordPress اضافه نمی‌کند.
- **بومی‌سازیِ متنِ انسانی در مرزهای ارائه/adapter** انجام می‌شود (REST controllerها،
  wp‑admin) — همان الگوی مستقر `RestClinicContext::toError()` (از C6) و
  `ClinicianAdminPage` (از C7‑S4).
- **`code`/HTTP status/دادهٔ ساخت‌یافتهٔ ماشین‌خوان معتبر (authoritative) می‌مانند** و
  برای کلاینت‌ها تغییر نکردند؛ هیچ تغییرِ قرارداد API لازم نشد
  (`api-contract.md` §۰ و `ADR-0019` بایت‌های `message` را پین نکرده‌اند؛ `NFR-UI-4`
  «i18n‑ready با fa پیش‌فرض» را می‌خواهد).

### بدهیِ تاریخیِ تحمّل‌شده (عمداً اصلاح نشد)

- ‏**۱۳** فراخوان مستقیم `__()` در Domain، محصور در **۲ فایل از ۴۲ فایل**:
  ‏`Domain/Membership/MembershipException.php` (۷) و
  ‏`Domain/Patients/PatientIdentityException.php` (۶) — introduced در C4/C5.
- ‏**۱۹** فراخوان مستقیم `__()` در Application، محصور در **۲ فایل**:
  ‏`Application/Membership/MembershipService.php` (۱۳) و
  ‏`Application/Patients/PatientIdentityService.php` (۶).

این‌ها **بدهیِ تاریخیِ تحمّل‌شده** هستند، نه سابقهٔ قابلِ توسعه. پاکسازیِ انبوه در دامنهٔ
C9 نیست و انجام نشد.

### نکتهٔ معماری — تکرارِ literal یک تکنیکِ **گذارای** محدودشده است، نه معماریِ مطلوب

msgidهای literalِ افزوده‌شده در دو controller، کپیِ بایت‌به‌بایتِ همان رشتهٔ منبعِ سرویس
هستند. این **یک تکنیکِ سازگاریِ گذرا (transitional) و عمداً محدودشده** برای همین دو
پیامِ معرفی‌شده توسط C7 است و دلیلِ آن یک محدودیتِ ابزارِ موجود است: قاعدهٔ
`WordPress.WP.I18n.NonSingularStringLiteralText` در WPCS (که روی خطوطِ add‌شده نسبت به
baseline گیت می‌شود) msgidِ غیر‑literal — شامل `__($e->getMessage(), 'cpms')` و حتی
constant — را **ERROR** می‌گیرد. برای پاس ماندنِ همان گیتِ موجود **بدون** هیچ
`phpcs:ignore` و بدون تضعیف WPCS، msgid literal انتخاب شد.

**این تکرار به‌عنوان معماریِ مطلوبِ بلندمدت مستند نمی‌شود.** معماری بلندمدت همان چهار
بندِ «معماری رو‌به‌جلو» بالاست. همگراییِ بعدی (consolidation) می‌تواند این تکرارِ گذرا
را جایگزین کند — اما **فقط** وقتی با شواهدِ گسترده‌تر توجیه شود، نه برای حذفِ دو literal.
به‌همین دلیل در این بسته هیچ abstraction/شناسهٔ جدیدی ساخته نشد: مرزِ REST از قبل
اطلاعاتِ کافی برای تشخیصِ امنِ هر دو واریانت داشت (هویتِ ایستای controller + کد +
خالی‌بودنِ `data`)، پس ساختِ نگاشتِ عمومیِ خطا یا چارچوبِ `message_key` نامتناسب بود.

واگراییِ سرویس/کنترلر با یک assertionِ **رفتارِ بیرونی** قفل شده است: تست‌های بخش A
برابریِ `message` پاکت REST با `getMessage()` استثنایِ سرویسِ واقعی را می‌سنجند (نه
مقایسهٔ دو literalِ منبع).

### بدهیِ محدودشدهٔ به‌تعویق‌افتاده (ثبت‌شده، اصلاح‌نشده)

- **مرز wp‑admin برنامهٔ هفتگی:** ‏`src/Admin/ClinicianAdminPage.php:436` و `:494`
  همان پیامِ سرویسِ Schedule را به‌صورت خام (`'خطا: ' . $e->getMessage()`) رندر
  می‌کنند. این **در دامنهٔ اعلام‌شدهٔ C9 (دو پیام REST) نیست** و همچنان تأیید شد که
  موجود است ⇒ به‌عنوان بدهیِ محدودشدهٔ به‌تعویق‌افتاده ثبت می‌شود، نه اصلاح.
- ‏**هیچ ابزارِ گارْدِ جدیدی ساخته نشد** (بدون scanner جدیدِ allowlistِ i18nِ Domain و
  بدون workflow/step جدیدِ CI). قاعدهٔ معماری به‌جای ابزار، **مستند/بازبینی‌محور** است؛
  WPCS هم دست نخورد (sniff ‏`WordPress.WP.I18n` فقط «چگونگیِ» فراخوانی `__()` را
  می‌سنجد و اساساً نمی‌تواند قاعدهٔ لایه‌ای یا «literalِ پیچیده‌نشده» را بیان کند).

### Notes — صریحاً ادعا **نمی‌شود**

- همهٔ بدهیِ i18n برطرف نشده است (فقط دو موردِ واجدِ شرایط).
- پشتیبانیِ کاملِ انگلیسی یا آمادگیِ جهانی‌سازی (globalization) فراهم نشده؛ هیچ کاتالوگ
  ‏`.po`/`.mo`/`.pot` و هیچ `load_plugin_textdomain()` افزوده نشد. افزونه همچنان
  کاتالوگِ `cpms` بارگذاری نمی‌کند ⇒ خروجی پیش‌فرض همان متنِ فارسیِ منبع است
  (بایت‌به‌بایت).
- ‏**C10 شروع نشده** و عملکرد همچنان **اندازه‌گیری‌نشده** است.
- ‏**Phase 2ِ Owner Roadmap بسته نشده** است.
- ‏**(تاریخی — زمانِ تحویلِ این بسته:) ‏C9 بسته (CLOSED) نشده بود؛ حداکثر وضعیتِ مجازِ
  پیش‌از‌ادغام = «پیاده‌سازیِ محدودشده کامل / READY FOR ARCHITECT MERGE REVIEW».**
  سپساً — پس از ادغامِ PR #23 در `7146d5b` و سبزیِ گیت‌های پس‌از‌ادغامِ همان SHA —
  مالک رسماً پذیرفت/بست و **C9 = CLOSED** شد (ورودیِ بالای همین فایل). آن بسته‌شدن
  هیچ‌یک از مواردِ «ادعا نمی‌شود» بالا را تغییر نمی‌دهد.
- **بدون Migration** (`0001..0020` ثابت؛ `0021` نه ساخته و نه تصویب شده). **Phase 3 آغاز نشده.**



## [Unreleased] — ثبت پذیرش رسمی C7 + بسته‌شدن مستنداتی C8 (فقط مستندات — 2026-09-11)

ورودی فقط‌مستندات؛ **بدون هیچ تغییر کد محصول/تست/workflow/schema/migration.**

### Added (docs)
- **پذیرش/بستن رسمی C7 با تصمیم صریح مالک در 2026-09-11** در مستندات کانونی تداوم ثبت شد
  (`project-current-state.md`، `phase2-state.md`، `c7-0-census.md` §۱۱-۱، handoff، taxonomy، roadmap).
  دامنهٔ پذیرش = فقط دامنهٔ تعریف‌شده/تکمیل‌شدهٔ C7: نه ادعای کامل‌بودن مطلق ایزولاسیون tenant در کل
  محصول، نه تأیید آمادگی تجاری؛ اقلام به‌تعویق‌افتاده (S2/S3، Jobs/SMS/timezone، UX چندکلینیکی
  wp-admin) به‌تعویق‌افتاده می‌مانند مگر با تصویب جداگانه؛ هیچ migration یا فاز بعدی تصویب نمی‌شود.
- **C8 به‌عنوان بستهٔ شواهد/مستنداتِ فوندیشن Location فاز ۲ بسته شد (بدون هیچ پیاده‌سازی)** —
  شواهد بازبینی‌شده هیچ شکاف پیاده‌سازی تأییدشده‌ای در invariantهای Location فاز ۲ نیافت؛ مرز کامل
  و فهرست صریحِ غیرمجازها در `docs/phase-reports/phase2-state.md` §C8. جغرافیای ایران ⇒ Owner
  Phase 4؛ مجوزدهی scoped نهایی ⇒ Owner Phase 3. مصرف عملیاتی `locations.timezone` توسط
  runtimeهای فعلی/legacy = مرز ثبت‌شده/قلم آشتی‌دهیِ به‌تعویق‌افتاده.
- هم‌ترازی چک‌پوینت با `b19930fe` (PR #21 MERGED 2026-09-11T14:27:14Z — sync فقط‌مستندات) +
  گیت‌های پس‌از‌ادغام: CI `34610213715` · Real-WP `34610213751` · Pilot/Staging `34610213717` ·
  Closure `34610213674` — همه success.

### Notes
- **بدون Migration** (`0001..0020` ثابت؛ `0021` نه تأیید شده و نه ساخته شده). **Phase 3 آغاز نشده.**
- C9 (i18n audit) و C10 (Performance review) با این ورودی **مجاز به اجرا نشده‌اند**؛ عملکرد
  **اندازه‌گیری‌نشده** است مگر شواهد benchmark واقعی موجود شود.

## [Unreleased] — ترمیم C7 (ایزولاسیون مالکیت شیء بین‌کلینیکی) — یکپارچه‌شده با PR #20

ترمیم C7 بر پایهٔ سرشماری شواهد C7-0
([`docs/phase-reports/c7-0-census.md`](docs/phase-reports/c7-0-census.md)) پیاده‌سازی شد و در
**PR #20 (MERGED ۲۰۲۶-۰۹-۱۱T13:09:16Z)** در چک‌پوینت `a385d868` به `main` یکپارچه شد
(والدین merge: `4871f84` = mainِ پیش‌از‌ادغام + `6b438238` = head نهایی؛ merge توسط
`app/arena-ai-coding-agent` — **تأیید مالک در مخزن مستند نیست**). این ورودی سابقهٔ C6 و
اصلاحیهٔ مالی پس از آن را بازنویسی نمی‌کند.

### Fixed
- **ایزولاسیون object-ID در ۷ عملیات مالی مبتنی بر شناسه** (ثبت پرداخت، اصلاح فاکتور، ابطال/استرداد پرداخت، خواندن فاکتور/رسید/فاکتورِ ویزیت): ردیفِ انتخاب‌شدهٔ کلاینت/مهاجم دیگر منبع اعتماد tenant نیست؛ `clinic_id` آن فقط با زمینهٔ کلینیک معتبرِ مستقل مقایسه می‌شود. شیء خارجی ⇒ `CLINIC_NOT_FOUND` 404 هم‌پاکت با «یافت‌نشد» (بدون شمارش).
- **الزام زمینهٔ کلینیک معتبر (fail-closed)** در همان ۷ عملیات: نبود Scope ⇒ `CLINIC_SCOPE_REQUIRED` 400؛ بدون هیچ fallback به Clinic ID 1.
- **مالکیت ویزیت در صدور فاکتور** و **مالکیت تعرفهٔ اقلام فاکتور**؛ **مالکیت تعرفه در update/deactivate** (بدون موفقیت بی‌صدای no-op).
- **برنامهٔ هفتگی:** ایزولاسیون update/delete/deleteException + مالکیت پزشک در create و createException (کلینیک ردیف هرگز از ردیف پزشک مشتق نمی‌شود).
- **مرز wp-admin (`ClinicianAdminPage`):** برقراری زمینهٔ کلینیک معتبر از سازوکار تأییدشدهٔ عضویت؛ بدون عضویت یا عضویت مبهم ⇒ انکار (nonce/capability جایگزین عضویت نیست). UX انتخاب چندکلینیکی ساخته نشد.

### Added
- تست‌های Integration مشخصه‌نگاری/رگرسیون C7 (`C7FinanceObjectIdIsolationTest`، `C7ScheduleObjectIdIsolationTest`، `C7PreIntegrationBoundaryTest`) — هیچ‌کدام تضعیف/skip/quarantine نشدند و هیچ assertion حذف نشد؛ تغییرات بعدیِ آزمون‌ها فقط افزودنی/تقویتی یا اصلاح harness/import بود (`5b9b79d`، `db9bd37`، `513df94`).
- برقراری Scope معتبر صریح در probeهای synthetic ابزار Pilot (`bin/pilot-smoke.php`) و دو workflow (`closure-gate.yml`، `real-wp-acceptance.yml`) — بدون حذف/تضعیف هیچ assertion یا گیت.

### Notes
- **بدون Migration؛ بدون تغییر schema** (شمارش `0001..0020` ثابت؛ `0021` نه تأیید شده و نه ساخته شده).
- **Phase 3 آغاز نشده است** (بدون `AuthorizationService`؛ بدون سیاست Location/RBAC).
- موارد به‌تعویق‌افتاده **تصویب نشده‌اند**: S2 (زمینهٔ tenant در اجرای Job — سؤال باز، نیازمند ADR)، S3 (شماره‌گذاری نسخه — سؤال باز دامنه‌ای)، Jobs/SMS/timezone، UX چندکلینیکی wp-admin.
- شواهد پیش‌از‌ادغام (head `6b438238`): CI `34598981613` · Real-WP `34598981627` + `34598978084` · Pilot `34598978102` · Closure `34598978147`. گیت‌های پس‌از‌ادغام روی `a385d868`: CI `34602712029` · Real-WP `34602711983` · Pilot `34602711956` · Closure `34602711962` — همه success.
- در لحظهٔ ادغام، **بستن رسمی C7** (پذیرش مالک) در مخزن مستند نبود — این ورودی فقط واقعیتِ ادغام و دامنهٔ تکمیل‌شده را ثبت می‌کرد. **پذیرش رسمی C7 سپساً با تصمیم صریح مالک در 2026-09-11 ارائه و در ورودی بالاتر همین فایل + مستندات کانونی ثبت شد.**

## [Unreleased] — اصلاحیهٔ پس از بستنِ C6 (ایزولاسیون مالی بر اساس کلینیک)

ثبت تاریخی: **C6 رسماً بسته شده بود**؛ سپس یک نقص دامنهٔ کلینیک در مسیرهای مالی
کشف شد. این ورودی، سابقهٔ بستنِ C6 را بازنویسی نمی‌کند — نقص واقعاً پس از بستن
پیدا شد و همین‌طور ثبت می‌شود. یکپارچه‌شده در main از طریق **PR #17 (MERGED
۲۰۲۶-۰۹-۱۰)** در چک‌پوینت `248ca10`.

### Fixed
- **هفت مسیر اجرایی مالی که به Clinic ID 1 سنجاق شده بودند** (نقص محصولیِ
  از پیش‌موجود، منشأ F6 `ef59e0cb`): `ServiceRepository::all`،
  `PaymentRepository::{revenueSummary, forRange, nextPaymentNumber}`،
  `InvoiceRepository::{openInvoices, nextInvoiceNumber}`، `FinanceService::lockClinic`.
  اصلاح با قرارداد صریح `int $clinicId` مورد اعتماد؛ خواندن‌ها از
  `trustedClinicId()` با شکست بسته (`CLINIC_SCOPE_REQUIRED` 400) و بدون هیچ
  بازگشت به کلینیک ۱. اثر پیشین: نشت تعرفه/درآمد/پرداخت/فاکتور بین کلینیک‌ها
  (شامل نام بیمار و MRN)، شماره‌گذاری اشتباه INV/PAY، و قفل ردیف در دامنهٔ نادرست.
- **نقاط کور آشکارساز Tenant Tripwire** (نقص ابزار تست): عدم تشخیص لیترال tenant
  در پارامترهای bind‑شده و سه نقص سرکوب (`select_first_clinic` shadowing،
  بلعیدن شناسهٔ qualified، معافیت هم‌خطی). `bin/tenant-tripwire.py` سخت‌گیرانه شد
  (۵۹ self‑test، tenant‑aware، allowlist خالی). اسکن فعلی: **۰ هاردکد**
  (+۱ مورد مشکوکِ مشروع تحت بررسی: `SystemClinicResolver`، AD‑04).

### Added
- `tests/Integration/FinanceClinicIsolationTest.php` — ایزولاسیون مالی با
  کلینیک غیر ۱ و همزیستی دو کلینیک، عدم عبور نام/MRN، شماره‌گذاری INV/PAY
  به‌ازای هر کلینیک، مسیرهای شکست بسته، و ایمنی INSERT (خرابکاری عمدی ⇒ rollback
  و `insert_id == 0`). تست هدف قفل، SQL واقعی قفل ردیف شماره‌گذاری را می‌بیند.

### Notes
- بدون Migration (شمارش بدون تغییر؛ `0021` نه تأیید شده و نه ساخته شده).
- **C7 آغاز نشده است.** مجوزدهی مبتنی بر Location دست‌نخورده است.
- PR رقیب **#18** حاوی همین اصلاحیه، در ۲۰۲۶-۰۹-۱۱ **بدون merge بسته شد**
  (superseded توسط #17)؛ شاخهٔ آن حذف نشده و به‌عنوان سابقه نگهداری می‌شود.

## [1.0.2] — 2026-09-07 (Hotfix نصب واقعی — بازتولیدشده روی WordPress واقعی در CI)

سه نقص گزارش‌شدهٔ نصب روی WordPress واقعی روی main بازتولید شد (گیت جدید «Real WordPress Acceptance»: ZIP رسمی `bin/build-release.sh` → WordPress 6.7.2 تمیز → نصب/فعال‌سازی → تأیید مستقیم DB → مرورگر واقعی Chromium → بررسی لاگ — با ماتریس دو prefix `wp_`/`clinic_`).

### Fixed
- **D2 — شمارش جداول در «CPMS (فنی و لاگ)» همیشه 0 بود:** `SettingsAdmin::tableCount()` الگوی `LIKE 'cpms_%'` بدون `$wpdb->prefix` داشت درحالی‌که جداول واقعی `{prefix}cpms_*` هستند. اصلاح به الگوی prefix-aware (همان الگوی `SystemHealthService`). اثبات E2E: شمارش UI == شمارش مستقیم DB (۴۱ جدول) روی هر دو prefix.
- **D1 — «CPMS (سیستم)»/Health با Critical Error می‌مرد:** `SystemPage::render()` خواندن وضعیت مجوز/Health/«فهرست بکاپ» را بدون guard صدا می‌زد؛ شکست IO مخزن بکاپ (مثل میزبانِ با wp-content غیرقابل‌نوشتن → `BackupException`) کل صفحهٔ وضعیت را Fatal می‌کرد. حالا هر بخش مستقلاً guard می‌شود و خطایش درون‌صفحه‌ای نمایش داده می‌شود — صفحهٔ وضعیت هرگز Fatal نمی‌شود. تست رگرسیون: `SystemAdminPagesTest::testSystemPageSurvivesUnwritableBackupStore` (بازتولید دقیق همان کلاس شکست).
- **REST داشبوردها روی Permalink ساده 404 می‌خورد (کشف با گیت مرورگر):** هلپرهای JS پنج صفحهٔ مدیریتی، `path` حاوی query را مستقیم به `rest_url()` می‌چسباندند؛ با Permalink ساده (`index.php?rest_route=…`) کوئری دوم با `?` اضافه می‌شد و route قفل نمی‌شد (`rest_no_route`: polling صف، اعلان‌ها، خلاصهٔ مالی، جستجوی بیمار و…). فیکس مرکزی: `apiUrl()` در هر پنج صفحه — وقتی `rest_url` خود `?` دارد، کوئری path با `&` ضمیمه می‌شود.

### Docs/CI
- Workflow جدید `real-wp-acceptance.yml` + `bin/rwp-acceptance.py`: نصب واقعی از ZIP رسمی، دو prefix (`wp_`/`clinic_`)، مرورگر واقعی (System/Health/Technical/منوهای Doctor/Secretary/Administrator فنی P-3)، هم‌سان‌سازی شمارش جداول UI↔DB، پروب Migration خراب (fail-loud + عدم ثبت)، بررسی لاگ PHP/WP/Apache/مرورگر، اسکرین‌شات/لاگ به‌عنوان Artifact، و انتشار Evidence به‌صورت Commit Comment.

### Verified (گزارش بازتولید قبل از فیکس)
- D1: STILL_PRESENT/PARTIAL → `wp-die-message` (critical error) روی هر دو prefix.
- D2: STILL_PRESENT → `UI=0 / DB=41` روی هر دو prefix.
- D3: FIXED (F1-2) → پروب migration خراب: `RuntimeException` + عدم ثبت version (تأیید مجدد روی main).

## [1.0.1] — 2026-09-07 (Remediation Part 1 — ممیزی مستقل 6e42519)

### Added
- **مدیریت دسترسی نقش‌ها (ADR-0030):** صفحه «CPMS (دسترسی‌ها)» در ابزارها — ماتریس Role × Capability فارسی با گروه‌بندی و نشانگر Cap حساس (P-11)؛ ذخیره از مسیر Override عمدی با Audit `ROLE_PERMISSION_CHANGED`/`ROLE_PERMISSION_RESET`؛ دکمه «بازگشت به پیش‌فرض». Self-healing به Override احترام می‌گذارد (Least Privilege برای خارج از فهرست برقرار است).
- **Console بیمار «نوبت‌های من»:** مقصد فارسی بیمار بعد از OTP (نوبت‌های پیش‌رو + تاریخچه با جلالی)؛ فقط داده خودش (Ownership)؛ login_redirect + مخفی‌شدن Admin Bar + هدایت GETهای wp-admin — فقط برای «بیمار خالص».
- **مدیریت پزشکان و برنامه هفتگی (ADR-0031):** صفحه «پزشکان و برنامه» در ابزارها — ثبت/ویرایش/غیرفعال‌سازی پزشک + پیوند ۱:۱ به کاربر وردپرس + ویرایش ۷ روز برنامه هفتگی + استثناهای تعطیلی/مرخصی/بستن (همه از مسیر ScheduleService با Audit + بازتولید Slot). راه‌اندازی مطب دیگر به دست‌کاری DB نیاز ندارد.
- **چاپ نسخه (ADR-0031):** دکمه «🖨️ چاپ» کنار هر نسخه در داشبورد پزشک — نمای چاپی فارسی/RTL (سربرگ مطب، بیمار/MRN/سن، تاریخ جلالی، شکایت اصلی، جدول اقلام، جای امضا) با واترمارک «پیش‌نویس/ابطال‌شده»؛ مجوز `cpms_rx_read` + مالکیت ویزیت + Audit `PRESCRIPTION_PRINTED`.
- تست‌های Integration جدید: `DoctorQueueScopeTest` (۳)، `RoleCapabilitiesOverrideTest` (۵)، `PatientPortalTest` (۳)، `ClinicianRepositoryTest` (۳)، `PrescriptionPrintTest` (۵).

### Fixed
- **باگ واقعی پنهان در `voidPrescription` (کشف توسط تست جدید Part 2):** متغیر `$reason` به closure تراکنش منتقل نمی‌شد — هر «ابطال نسخه» در تولید با خطا شکست می‌خورد (هیچ تست قبلی این مسیر را پوشش نمی‌داد). اکنون رفع + تست ابطال/چاپ.

### Security
- **Scope صف برای پزشک (ممیزی P8):** پزشکِ متصل در `/queue`، `rt/queue` و آمار داشبورد فقط ویزیت‌های خودش را می‌بیند (صف + فید Real-time + ETag + آمار)؛ پزشک بدون اتصال = هیچ؛ منشی بدون تغییر. مطابق Master Context §8 — «بدون دید ضمنی داده پزشک دیگر».

### Changed
- منوی «CPMS (فنی)» به «CPMS (فنی و لاگ)» تغییر نام یافت (تمایز از «CPMS (سیستم)» — ممیزی P10).

### Docs
- ADR-0030، permission-matrix v1.5، user-guide (بخش دسترسی‌ها + بیمار)، گزارش `report-remediation-part1.md`، لاگ agent-guide.

## [1.0.0] — 2026-09-06 (Release Candidate — Pilot/Staging Gate)

### نسخه ۱.۰ — فازهای F1 تا F9 + Pilot/Staging Readiness Gate

**هسته و معماری (F1)**
- معماری لایه‌ای (Domain/Application/Infrastructure/Rest/Bootstrap)، Migration framework ایمن و idempotent (schema تا `2026_09_07_0007`)، نقش‌ها و Capabilityها (`cpms_patient/secretary/doctor` + Administrator فنی P-3)، Settings (sealed)، Audit با Hash Chain، JobQueue (Single Worker + Row Lock — ADR-0016)، CI (Unit PHP 8.1–8.4 + Integration WP 6.7.2/MySQL 8).

**احراز هویت و پیامک (F2/F2.5)**
- OTP + Session بیمار، Patient Links، Provider-Agnostic SMS (ADR-0025: Log/Generic-API)، مسیر تست امن provider=log.

**نوبت‌دهی (F3)**
- Schedule/Slot (تقویم شمسی)، Booking API (hold→confirm با Idempotency)، Availability عمومی، REST envelope استاندارد + کدهای خطای `CLINIC_*` (ADR-0019).

**مراجعه و صف (F4)**
- Check-in/Walk-in، Queue State Machine، Real-time داشبورد منشی.

**بالینی (F5)**
- Notes/نسخه/توصیه/پیگیری، فایلهای پزشکی (storage خارج webroot + `.htaccess` deny)، جستجو، داشبورد پزشک، دست‌خط (F7: Canvas/Offline-Sync/Conflict).

**مالی (F6)**
- Invoice/Payment/Adjustment/Void/Refund/Receipt + تعرفه‌ها + داشبورد مالی منشی (ADR-0026: نقش‌های پویا آماده Scope).

**اعلان و گزارش (F8)**
- Notification Layer + Templates شمسی، ۱۲ گزارش + Export async (Watermark/Audit).

**Hardening (F9)**
- Security Review کامل T-01..T-24 (رفع root cause سه حفره واقعی)، Idempotency Replay/In-flight، گارد مالکیت ویزیت، UNIQUE wp_user_id با Preflight، پاک‌سازی Jobهای مرده، TP-16 (ارتقا/Restore)، Accessibility.

**Pilot/Staging Readiness Gate (2026-09-06)**
- ابزار Gate: `bin/build-release.sh` (artifact تمیز whitelist-only)، `bin/pilot-{seed,smoke,responsive}`، workflow `.github/workflows/pilot-gate.yml` (fresh install → upgrade → smokes → benchmark → security → audit → backup → restore drill).
- گزارش کامل: `docs/phase-reports/report-pilot-gate.md`.

### Fixed
- **Background Jobs (باگ واقعی تولید — FR-5.5/J-4):** `bin/cpms jobs tick` (entrypoint مستند system-cron) جاب‌های دوره‌ای را دوباره زمان‌بندی نمی‌کرد → در استقرار system-cron، recurringها (no-show/یادآوریها/dispatch/cleanupها) بعد از اولین اجرا برای همیشه می‌ایستادند. ریشه‌یابی: واگرایی مسیر WP-Cron و CLI. فیکس: مسیر واحد `App::runTick()` (heartbeat + re-schedule idempotent + tick) + regression test `JobQueueTest::testRunTickReschedulesAndProcessesRecurringJobs` + همگام‌سازی docs (background-jobs.md J-4، ADR-0016).

### Security
- هیچ تغییر امنیتی جدید نسبت به F9؛ Gate حملات/پروبهای فایل محافظت‌شده را روی Apache واقعی verify کرد (403 از `.htaccess` افزونه).

## [Unreleased]
- **Phase 8 Slice 2 (OTP → Hold → Confirm) — تصمیم‌های مالک:** احراز موبایل با OTP روی مسیرهای موجود A2/A3 و ادامهٔ Hold→Confirm فقط پس از ورود (جریان ناشناس هرگز ظرفیت مصرف نمی‌کند؛ فقط Selection حفظ می‌شود). Clinicِ Challenge فقط از دادهٔ persisted مشتق و روی `cpms_otp_tokens.clinic_id` مُهر می‌شود (Migration `2026_09_20_0021` — ستون NULL مجاز/FK/بدون Backfill؛ A3 از Challenge Clinic می‌خواند، نه از بدنهٔ کلاینت). ~~بازاستفادهٔ هویت قطعی `{mobile}@otp.cpms.local`~~ **منسوخ — تصمیم مالک ۲۰۲۶-۱۱-۰۹ (OD-A):** هیچ حساب/Patient ساخته/یابیده/لینک نمی‌شود؛ OTP فقط possession را اثبات می‌کند؛ موبایلِ مشترک هرگز مبنای ownership/access نیست (`docs/adr/ADR-0006-otp.md`، یادداشت OD-A ۲۰۲۶-۱۱-۰۹؛ `docs/decisions/2026-09-20-phase8-slice2-owner-decisions.md`). B2 برای بیمارِ «جدید» در hold.clinic_id نام/نام‌خانوادگی الزامی می‌کند؛ بیمارِ موجود نام‌های ارسالی را نادیده می‌گیرد. جزئیات: `docs/decisions/2026-09-20-phase8-slice2-owner-decisions.md`.
- Backlog V1.5: OCR، 2FA، Merge UI، ClamAV/Encryption (R-06).
- مشاهده فرعی Gate: قفل رقابتی `_transient_cpms_migrate_lock` زیر بار c=100 چند notice deadlock گذرا تولید می‌کند (بدون اثر عملکردی) → بهبود در Backlog.
