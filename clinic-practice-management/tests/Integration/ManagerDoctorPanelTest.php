<?php
/**
 * One account for a doctor who manages their own practice.
 *
 * A user with an ACTIVE cpms_manager membership in a Clinic and an active
 * clinician profile linked to the same user may work as doctor in that Clinic:
 * doctor panel, own visits, own patients. Manager rights stay. Refusals are
 * pinned next to each new right.
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsAdminMenu;
use ClinicCore\Admin\DoctorDashboardPage;
use ClinicCore\Application\Clinical\ClinicalException;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Frontend\StaffPortalShell;
use ClinicCore\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class ManagerDoctorPanelTest extends WP_UnitTestCase
{
    private const REST_NS = 'clinic/v1';
    private const FIXED_UTC = '2026-03-14 10:00:00';
    private const FIXED_UTC_DATE = '2026-03-14';
    private const TZ_TEHRAN = 'Asia/Tehran';

    private $filterCb = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        App::migrations()->migrate();

        // Deterministic clock seam for the operational day (proven Slice 1 pattern).
        $fixed = new \DateTimeImmutable(self::FIXED_UTC, new \DateTimeZone('UTC'));
        VisitService::setTestNowUtc($fixed);
        $this->filterCb = static function () use ($fixed): \DateTimeImmutable {
            return $fixed;
        };
        add_filter('cpms_visit_now_utc', $this->filterCb);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        $_GET = []; $_POST = []; $_REQUEST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        VisitService::setTestNowUtc(null);
        if ($this->filterCb !== null) {
            remove_filter('cpms_visit_now_utc', $this->filterCb);
            $this->filterCb = null;
        }
        parent::tearDown();
    }

    // ============ 1. The panel and own visits ============

    public function testManagerDoctorReachesDoctorPortalAndRunsOwnVisit(): void
    {
        $fx = $this->stage('run');
        wp_set_current_user($fx['user']);
        $h = $this->scopeHeaders($fx['clinic']);

        foreach (StaffPortalShell::DOCTOR_MODULE_CAPS as $cap) {
            self::assertTrue($this->may($fx['user'], $fx['clinic'], $cap), 'portal module needs ' . $cap);
        }

        $own   = $this->visit($fx, $fx['clinician'], 'own');
        $other = $this->visit($fx, $fx['otherClinician'], 'other');

        foreach (['/clinic/v1/secretary/today', '/clinic/v1/doctor/portal/today'] as $route) {
            $today = $this->dispatch('GET', $route, [], $this->scopeHeaders($fx['clinic'], $fx['location']));
            self::assertSame(200, $today->get_status(), $route . ': ' . $this->errCode($today));
            self::assertSame([$own], array_map(static fn (array $v): int => (int) $v['id'], $this->payload($today)['queue']), 'own queue only ' . $route);
        }

        foreach (['call' => 'called', 'start' => 'in_consultation'] as $event => $status) {
            $res = $this->dispatch('POST', '/clinic/v1/visits/' . $own . '/' . $event, [], $h);
            self::assertSame(200, $res->get_status(), $event . ': ' . $this->errCode($res));
            self::assertSame($status, $this->findVisit($own)['status']);
        }

        $record = $this->dispatch('GET', '/clinic/v1/visits/' . $own . '/record', [], $h);
        self::assertSame(200, $record->get_status(), 'record: ' . $this->errCode($record));
        $note = $this->dispatch('POST', '/clinic/v1/visits/' . $own . '/notes', ['category' => 'chief_complaint', 'visibility' => 'patient_visible', 'content_text' => 'headache'], $h);
        self::assertContains($note->get_status(), [200, 201], 'note: ' . $this->errCode($note));
        $rx = $this->dispatch('POST', '/clinic/v1/visits/' . $own . '/prescriptions', ['items' => [['generic_name' => 'Drug A', 'form' => 'tablet', 'dose' => '1', 'frequency' => '1', 'route' => 'oral']]], $h);
        self::assertContains($rx->get_status(), [200, 201], 'rx: ' . $this->errCode($rx));
        $done = $this->dispatch('POST', '/clinic/v1/visits/' . $own . '/complete', [], $h);
        self::assertSame(200, $done->get_status(), 'complete: ' . $this->errCode($done));

        ScopeContext::set(ClinicScope::forClinic($fx['clinic']));
        $history = App::visitService()->history($fx['user'], $own);
        self::assertSame(['doctor'], array_values(array_unique(array_column($history, 'actor_role'))), 'history records the doctor actor');

        // Another doctor's visit: queue actions, completion and prescription are refused.
        foreach (['call', 'start', 'skip'] as $event) {
            $res = $this->dispatch('POST', '/clinic/v1/visits/' . $other . '/' . $event, ['reason' => 'x'], $h);
            self::assertSame(403, $res->get_status(), 'other ' . $event . ': ' . $this->errCode($res));
        }
        $rxOther = $this->dispatch('POST', '/clinic/v1/visits/' . $other . '/prescriptions', ['items' => [['generic_name' => 'Drug A', 'form' => 'tablet', 'dose' => '1', 'frequency' => '1', 'route' => 'oral']]], $h);
        self::assertSame(404, $rxOther->get_status(), 'same non-enumerating refusal a doctor gets');
        self::assertSame('waiting', $this->findVisit($other)['status']);
    }

    public function testManagerDoctorWorkspaceIsBoundToOwnVisit(): void
    {
        $fx = $this->stage('ws');
        wp_set_current_user($fx['user']);
        $h = $this->scopeHeaders($fx['clinic'], $fx['location']);
        $own   = $this->visit($fx, $fx['clinician'], 'own');
        $other = $this->visit($fx, $fx['otherClinician'], 'other');

        $ok = $this->dispatch('GET', '/clinic/v1/doctor/portal/visits/' . $own . '/record', [], $h);
        self::assertSame(200, $ok->get_status(), 'workspace record: ' . $this->errCode($ok));
        $no = $this->dispatch('GET', '/clinic/v1/doctor/portal/visits/' . $other . '/record', [], $h);
        self::assertSame(404, $no->get_status(), 'other doctor workspace: ' . $this->errCode($no));
    }

    public function testManagerRightsAndRoleKeyStay(): void
    {
        $fx = $this->stage('keep');
        foreach (RolesAndCapabilities::MANAGER_CAPS as $cap) {
            self::assertTrue($this->may($fx['user'], $fx['clinic'], $cap), $cap);
        }
        self::assertSame('cpms_manager', App::db()->fetchValue('SELECT role_key FROM ' . App::db()->table('cpms_clinic_memberships') . ' WHERE clinic_id = %d AND wp_user_id = %d', [$fx['clinic'], $fx['user']]));
        foreach (RolesAndCapabilities::ALL_CAPS as $cap) {
            $expected = in_array($cap, RolesAndCapabilities::MANAGER_CAPS, true) || in_array($cap, RolesAndCapabilities::DOCTOR_CAPS, true);
            self::assertSame($expected, $this->may($fx['user'], $fx['clinic'], $cap), 'union of manager and doctor presets: ' . $cap);
        }
    }

    public function testExplicitDenyStillWins(): void
    {
        $fx = $this->stage('deny');
        $this->override($fx, RolesAndCapabilities::QUEUE_CALL, 'deny');
        wp_set_current_user($fx['user']);
        $own = $this->visit($fx, $fx['clinician'], 'own');
        $res = $this->dispatch('POST', '/clinic/v1/visits/' . $own . '/call', [], $this->scopeHeaders($fx['clinic']));
        self::assertSame(403, $res->get_status());
    }

    public function testExplicitManagerGrantKeepsItsClinicWideScope(): void
    {
        $fx = $this->stage('grant');
        $this->override($fx, RolesAndCapabilities::QUEUE_READ, 'grant');
        $this->visit($fx, $fx['clinician'], 'own');
        $this->visit($fx, $fx['otherClinician'], 'other');
        wp_set_current_user($fx['user']);
        $today = $this->dispatch('GET', '/clinic/v1/secretary/today', [], $this->scopeHeaders($fx['clinic']));
        self::assertSame(200, $today->get_status(), 'today: ' . $this->errCode($today));
        self::assertCount(1, $this->payload($today)['queue'], 'a manager who practises reads their own queue, also with a grant');

        $this->override($fx, RolesAndCapabilities::PAYMENT_VOID, 'grant');
        self::assertTrue(App::authorization_service()->can_with_ownership($fx['user'], $fx['clinic'], RolesAndCapabilities::PAYMENT_VOID, false));
    }

    public function testDoctorDerivedFinanceRightIsOwnershipBound(): void
    {
        $fx = $this->stage('fin');
        $auth = App::authorization_service();
        foreach ([RolesAndCapabilities::PAYMENT_VOID, RolesAndCapabilities::PAYMENT_REFUND] as $cap) {
            self::assertTrue($auth->can_with_ownership($fx['user'], $fx['clinic'], $cap, true), 'own ' . $cap);
            self::assertFalse($auth->can_with_ownership($fx['user'], $fx['clinic'], $cap, false), 'other ' . $cap);
        }
    }

    public function testManagerDoctorCannotHandDoctorRightsToOthers(): void
    {
        $fx = $this->stage('deleg');
        $delegable = App::custom_role_management_service()->delegable_capabilities($fx['user'], $fx['clinic']);
        $extra = array_values(array_diff($delegable, RolesAndCapabilities::MANAGER_CAPS));
        self::assertSame([], $extra, 'delegation stays at the manager preset');
    }

    public function testWpAdminDoctorPageForManagerDoctorAndPlainManager(): void
    {
        $fx = $this->stage('admin');
        ScopeContext::set(ClinicScope::forClinic($fx['clinic']));
        wp_set_current_user($fx['user']);
        ob_start();
        DoctorDashboardPage::render();
        self::assertStringContainsString('cpms-doctor', (string) ob_get_clean());

        $plain = $this->makeUser('md_plain_admin', 'cpms_manager');
        cpms_test_seed_membership($plain, $fx['clinic'], 'cpms_manager');
        wp_set_current_user($plain);
        $this->expectException(\WPDieException::class);
        DoctorDashboardPage::render();
    }

    public function testPricingAndMessagingUseTheDoctorClass(): void
    {
        $fx = $this->stage('class');
        ScopeContext::set(ClinicScope::forClinic($fx['clinic']));
        wp_set_current_user($fx['user']);
        $pricing = App::visit_pricing_service()->context($fx['user']);
        self::assertSame($fx['clinician'], $pricing['clinician_id'], 'own tariff');
        self::assertArrayNotHasKey('clinicians', $pricing, 'no staff clinician list');
        self::assertSame('doctor', App::staff_messaging_service()->context($fx['user'])['actor_class']);
    }

    public function testPricingAndMessagingKeepEarlierManagerGrants(): void
    {
        $fx = $this->stage('classg');
        foreach ([RolesAndCapabilities::INVOICE_READ, RolesAndCapabilities::INVOICE_CREATE, RolesAndCapabilities::QUEUE_CHECKIN] as $cap) {
            $this->override($fx, $cap, 'grant');
        }
        ScopeContext::set(ClinicScope::forClinic($fx['clinic']));
        wp_set_current_user($fx['user']);
        self::assertSame('receptionist', App::staff_messaging_service()->context($fx['user'])['actor_class']);
        $this->insertLocationAssignment($fx);
        self::assertArrayHasKey('clinicians', App::visit_pricing_service()->context($fx['user']), 'staff pricing scope stays');
    }

    public function testWpAdminMenuListsDoctorPageOnlyForManagerDoctor(): void
    {
        $fx = $this->stage('menu');
        ScopeContext::set(ClinicScope::forClinic($fx['clinic']));
        wp_set_current_user($fx['user']);
        self::assertArrayHasKey('cpms-doctor', CpmsAdminMenu::accessible_sections()['operations'] ?? []);
        self::assertArrayNotHasKey('cpms-queue', CpmsAdminMenu::accessible_sections()['operations'] ?? [], 'only the doctor page is added');

        $plain = $this->makeUser('md_plain_menu', 'cpms_manager');
        cpms_test_seed_membership($plain, $fx['clinic'], 'cpms_manager');
        wp_set_current_user($plain);
        self::assertArrayNotHasKey('cpms-doctor', CpmsAdminMenu::accessible_sections()['operations'] ?? []);
    }

    // ============ 3-5. No new right for anyone else ============

    /** @dataProvider refusedActors */
    public function testNoNewRight(string $case): void
    {
        $fx = $this->stage('no', $case);
        $clinic = 'other_clinic' === $case || 'manager_here_secretary_there' === $case ? $fx['clinicB'] : $fx['clinic'];
        $baseline = match ($case) {
            'secretary_with_profile'  => RolesAndCapabilities::SECRETARY_CAPS,
            'accountant_with_profile' => RolesAndCapabilities::ACCOUNTANT_CAPS,
            'plain_manager', 'inactive_profile' => RolesAndCapabilities::MANAGER_CAPS,
            'manager_here_secretary_there' => RolesAndCapabilities::SECRETARY_CAPS,
            default => [],
        };
        foreach (RolesAndCapabilities::ALL_CAPS as $cap) {
            self::assertSame(in_array($cap, $baseline, true), $this->may($fx['user'], $clinic, $cap), $case . ' ' . $cap);
        }

        $patient = $this->insertPatient($clinic, 'no');
        $visit = $this->insertVisit($patient, $fx['clinician'], $clinic, 'other_clinic' === $case || 'manager_here_secretary_there' === $case ? $fx['locationB'] : $fx['location'], 'waiting');
        wp_set_current_user($fx['user']);
        $h = $this->scopeHeaders($clinic);
        $call = $this->dispatch('POST', '/clinic/v1/visits/' . $visit . '/call', [], $h);
        self::assertContains($call->get_status(), [401, 403, 404], $case . ' call');
        self::assertSame('waiting', $this->findVisit($visit)['status']);
        try {
            ScopeContext::set(ClinicScope::forClinic($clinic));
            App::clinicalService()->addNote($fx['user'], $visit, ['category' => 'chief_complaint', 'content_text' => 'x']);
            self::fail($case . ' wrote a clinical note');
        } catch (ClinicalException $e) {
            self::assertContains($e->httpStatus, [403, 404], $case);
        }
    }

    /** @return array<string, array{0: string}> */
    public static function refusedActors(): array
    {
        $out = [];
        foreach (['plain_manager', 'inactive_profile', 'revoked_membership', 'other_clinic', 'manager_here_secretary_there', 'patient_account', 'secretary_with_profile', 'accountant_with_profile', 'custom_role_with_profile'] as $case) {
            $out[$case] = [$case];
        }
        return $out;
    }

    // ================= fixtures =================

    /** @return array<string, int> */
    private function stage(string $tag, string $case = ''): array
    {
        $org = $this->insertOrg('MD ' . $tag);
        $clinic = $this->insertClinicInOrg('MD Clinic ' . $tag, $org, self::TZ_TEHRAN);
        $location = $this->insertLocation($clinic, 'MD Loc', self::TZ_TEHRAN, 1);
        $clinicB = $this->insertClinicInOrg('MD Clinic B ' . $tag, $org, self::TZ_TEHRAN);
        $locationB = $this->insertLocation($clinicB, 'MD Loc B', self::TZ_TEHRAN, 1);

        $role = match ($case) {
            'patient_account'         => 'cpms_patient',
            'secretary_with_profile'  => 'cpms_secretary',
            'accountant_with_profile' => 'cpms_accountant',
            'custom_role_with_profile' => 'md_custom_empty',
            default                   => 'cpms_manager',
        };
        $user = $this->makeUser('md_' . $tag, 'subscriber');
        if ('cpms_patient' !== $role) {
            cpms_test_seed_membership($user, $clinic, $role);
        }
        if ('manager_here_secretary_there' === $case) {
            cpms_test_seed_membership($user, $clinicB, 'cpms_secretary');
        }
        if ('revoked_membership' === $case) {
            App::db()->query('UPDATE ' . App::db()->table('cpms_clinic_memberships') . " SET status = 'suspended' WHERE wp_user_id = %d", [$user]);
        }
        $clinician = 'plain_manager' === $case
            ? $this->insertClinician('Dr Unlinked', $clinic, 1, 0)
            : $this->insertClinician('Dr Manager', $clinic, 'inactive_profile' === $case ? 0 : 1, $user);

        $otherDoctor = $this->makeUser('md_other_' . $tag, 'subscriber');
        cpms_test_seed_membership($otherDoctor, $clinic, 'cpms_doctor');
        $otherClinician = $this->insertClinician('Dr Other', $clinic, 1, $otherDoctor);

        return compact('clinic', 'location', 'clinicB', 'locationB', 'user', 'clinician', 'otherClinician');
    }

    private function insertLocationAssignment(array $fx): void
    {
        App::db()->query('INSERT INTO ' . App::db()->table('cpms_clinician_locations') . ' (clinician_id, location_id, created_at) VALUES (%d, %d, %s)', [$fx['otherClinician'], $fx['location'], App::db()->nowUtcSql()]);
    }

    private function visit(array $fx, int $clinician, string $tag): int
    {
        return $this->insertVisit($this->insertPatient($fx['clinic'], $tag), $clinician, $fx['clinic'], $fx['location'], 'waiting');
    }

    private function may(int $user, int $clinic, string $cap): bool
    {
        return App::authorization_service()->can($user, $clinic, $cap);
    }

    private function override(array $fx, string $cap, string $effect): void
    {
        $id = (int) App::db()->fetchValue('SELECT id FROM ' . App::db()->table('cpms_clinic_memberships') . ' WHERE clinic_id = %d AND wp_user_id = %d', [$fx['clinic'], $fx['user']]);
        $now = App::db()->nowUtcSql();
        App::db()->query('INSERT INTO ' . App::db()->table('cpms_membership_capabilities') . ' (membership_id, capability, effect, created_at) VALUES (%d, %s, %s, %s)', [$id, $cap, $effect, $now]);
    }

    // ================= helpers (proven Slice 1 / RestQueue patterns) =================

    /**
     * @return array<string, string>
     */
    private function scopeHeaders(int $clinic, ?int $location = null): array
    {
        $headers = ['X-CPMS-Clinic-Id' => (string) $clinic];
        if ($location !== null) {
            $headers['X-CPMS-Location-Id'] = (string) $location;
        }
        return $headers;
    }

    private function dispatch(string $method, string $route, array $params = [], array $headers = [], bool $withNonce = true): WP_REST_Response
    {
        $r = new WP_REST_Request($method, $route);
        foreach ($params as $k => $v) {
            $r->set_param($k, $v);
        }
        if ($withNonce) {
            $r->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }
        foreach ($headers as $k => $v) {
            $r->set_header($k, $v);
        }
        return rest_do_request($r);
    }

    private function payload(WP_REST_Response $res): array
    {
        $b = $res->get_data();
        if (is_array($b) && isset($b['data']) && is_array($b['data'])) {
            return $b['data'];
        }
        return is_array($b) ? $b : [];
    }

    private function errCode(WP_REST_Response $res): string
    {
        $b = $res->get_data();
        if ($b instanceof \WP_Error) {
            return (string) $b->get_error_code();
        }
        return (string) (is_array($b) ? ($b['code'] ?? '') : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function findVisit(int $visitId): array
    {
        $row = App::db()->fetchRow('SELECT * FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]);
        self::assertIsArray($row, 'visit row must exist');
        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function notifRows(string $template): array
    {
        global $wpdb;
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM ' . $wpdb->prefix . 'cpms_notifications WHERE template = %s ORDER BY id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $template
            ),
            ARRAY_A
        );
    }

    private function makeUser(string $login, string $role): int
    {
        $u = $login . '_' . bin2hex(random_bytes(3));
        $id = (int) wp_create_user($u, 'pass-not-used-123', $u . '@test.local');
        self::assertGreaterThan(0, $id);
        $user = get_userdata($id);
        self::assertNotFalse($user);
        $user->set_role($role);
        return $id;
    }

    private function insertOrg(string $name): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)', $name, 'org-' . bin2hex(random_bytes(3)), 'active', $now, $now));
        return (int) $wpdb->insert_id;
    }

    private function insertClinicInOrg(string $name, int $orgId, string $tz): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', $orgId, $name, 'cl-' . bin2hex(random_bytes(3)), $tz, $now, $now));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        App::resetScope();
        return $id;
    }

    private function insertLocation(int $clinicId, string $name, string $tz, int $primary): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at) VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', $clinicId, $name, 'loc-' . bin2hex(random_bytes(3)), $tz, $primary, $now, $now));
        return (int) $wpdb->insert_id;
    }

    private function insertClinician(string $name, int $clinicId, int $active, int $wpUserId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, %d, %d, %s, %s)', $clinicId, $name, $wpUserId, $active, $now, $now));
        return (int) $wpdb->insert_id;
    }

    private function insertPatient(int $clinicId, string $tag): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $mrn = 'MR-QA-' . strtoupper($tag) . '-' . bin2hex(random_bytes(2));
        $mobile = '0912' . sprintf('%07d', random_int(1000000, 9999999));
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_patients (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s)', $clinicId, $mrn, 'Test', 'Patient ' . substr($mrn, -4), $mobile, 'active', $now, $now));
        return (int) $wpdb->insert_id;
    }

    private function insertVisit(int $patientId, int $clinicianId, int $clinicId, int $locId, string $status): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $active = 'skipped' === $status ? 0 : 1;
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_visits (clinic_id, location_id, clinician_id, patient_id, source, status, visit_date, check_in_at, waiting_since, active, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %s, %s, %s, %d, %s, %s)', $clinicId, $locId, $clinicianId, $patientId, 'walk_in', $status, self::FIXED_UTC_DATE, self::FIXED_UTC_DATE . ' 10:00:00', self::FIXED_UTC_DATE . ' 10:00:00', $active, $now, $now));
        return (int) $wpdb->insert_id;
    }
}
