<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Onboarding\FacilitySetupService;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Frontend\ManagementPortalController;
use ClinicCore\Frontend\ManagementPortalShell;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * EPORTALFIX — the management portal must show the E refusal to an authorized
 * manager instead of the uniform permission/invalid-input answer.
 *
 * Contract under test:
 *  - A: an authorized Clinic Manager creating a shift that overlaps the same
 *    doctor's active shift at ANOTHER Location of the SAME Clinic is refused,
 *    no row is added, and the returned and displayed notice is exactly the E
 *    copy — with no other Location's name or id in it;
 *  - B: an actor without Clinic authority keeps the unchanged generic answer;
 *  - C: an unexpected (non-business) failure keeps the generic answer and does
 *    not echo the driver/exception text.
 *
 * Fixtures are dynamic and purged by Organization in tearDown.
 */
final class ManagementPortalScheduleRefusalTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const TZ = 'Asia/Tehran';

    /** The E refusal copy the doctor and reception surfaces already show. */
    private const OTHER_LOCATION_MESSAGE = 'این پزشک در این بازهٔ زمانی در مکان دیگری برنامه دارد.';

    /**
     * Package A — the same doctor at another Clinic gets its own fixed copy; it
     * names no Clinic, Location or count.
     */
    private const OTHER_CLINIC_MESSAGE = 'این پزشک در این بازهٔ زمانی در مطب دیگری برنامه دارد.';

    /** ManagementPortalService::failure() — unchanged for other refusals. */
    private const GENERIC_REFUSAL = 'عملیات انجام نشد؛ دسترسی لازم را ندارید یا داده‌های ارسالی معتبر نیستند و هیچ تغییری ثبت نشد.';

    /** @var list<int> */
    private array $orgs = [];

    private int $orgActor = 0;

    /** @var \Closure|null */
    private ?\Closure $fault = null;

    private bool $suppressionBeforeFault = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
        $this->orgActor = $this->makeUser('epf_orgmgr', 'subscriber');
    }

    protected function tearDown(): void
    {
        $this->removeFault();
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        App::settingsFactory()->reset();
        wp_set_current_user(0);
        $_GET = [];
        foreach ($this->orgs as $org) {
            $this->purgeOrganization($org);
        }
        $this->orgs = [];
        parent::tearDown();
    }

    // ==================================================================
    // A — the specific refusal for an authorized manager
    // ==================================================================

    public function testTheAuthorizedManagerSeesTheOtherLocationRefusal(): void
    {
        [$clinicId, $mgr, $locA, $locB, $clinicianId] = $this->seedClinicWithTwoLocations();
        $portal = App::management_portal_service();

        // The doctor already has an active shift at Location A on day 0.
        $first = $portal->create_schedule($mgr, $clinicId, $clinicianId, $locA, 0, '09:00', '12:00');
        self::assertTrue($first['ok'], (string) ($first['message'] ?? 'first schedule failed'));

        $rowsBefore = $this->scheduleRowCount($clinicId);

        // The same manager submits an overlapping shift at Location B of the
        // same Clinic: the E rule refuses it.
        $result = ManagementPortalController::dispatch(
            $mgr,
            'clinic_schedule_create',
            [
                'clinic_id'    => (string) $clinicId,
                'clinician_id' => (string) $clinicianId,
                'location_id'  => (string) $locB,
                'day_of_week'  => '0',
                'start_time'   => '10:00',
                'end_time'     => '11:00',
            ]
        );

        self::assertFalse($result['ok'], 'A: the overlapping shift at the other Location is refused');
        self::assertSame(self::OTHER_LOCATION_MESSAGE, (string) $result['message'], 'A: the manager sees the specific refusal copy');
        self::assertSame('denied', (string) ($result['notice'] ?? ''), 'A: the notice kind stays in the allowlist');
        self::assertNotSame(self::GENERIC_REFUSAL, (string) $result['message'], 'A: the generic answer is replaced for this refusal only');

        // No other Location identity in the answer.
        self::assertStringNotContainsString('اتاق ب', (string) $result['message'], 'A: the answer names no Location by label');
        self::assertStringNotContainsString((string) $locB, (string) $result['message'], 'A: the answer carries no Location id');
        self::assertStringNotContainsString('شعبه', (string) $result['message'], 'A: the answer carries no Location vocabulary');

        // Nothing was written.
        self::assertSame($rowsBefore, $this->scheduleRowCount($clinicId), 'A: no schedule row is added by the refused call');
        self::assertSame(0, $this->scheduleRowCountAt($clinicianId, $locB), 'A: the refused Location has no row');

        // The displayed notice is the same copy: persisted exactly as the
        // controller persists a result, then rendered by the portal shell.
        $html = $this->renderWithResult($mgr, $result, 'denied');
        self::assertSame(
            self::OTHER_LOCATION_MESSAGE,
            $this->noticeText($html, 'denied'),
            'A: the rendered notice is exactly the refusal copy'
        );
    }

    // ==================================================================
    // A2 — the same doctor at another Clinic of the Organization
    // ==================================================================

    public function testTheAuthorizedManagerSeesTheOtherClinicRefusal(): void
    {
        [$clinicId, $mgr, $locA, $locB, $clinicianId] = $this->seedClinicWithTwoLocations();
        $portal = App::management_portal_service();

        // The same doctor already holds an active shift in another Clinic of this
        // Organization on weekday 0.
        $otherClinicId = $this->seedOtherClinicShift($clinicId, $clinicianId, 0, '09:00:00', '12:00:00', 'درمانگاه دوم');

        $rowsBefore = $this->scheduleRowCount($clinicId);

        $result = ManagementPortalController::dispatch(
            $mgr,
            'clinic_schedule_create',
            [
                'clinic_id'    => (string) $clinicId,
                'clinician_id' => (string) $clinicianId,
                'location_id'  => (string) $locA,
                'day_of_week'  => '0',
                'start_time'   => '10:00',
                'end_time'     => '11:00',
            ]
        );

        self::assertFalse($result['ok'], 'A2: the shift that overlaps another Clinic is refused');
        self::assertSame(self::OTHER_CLINIC_MESSAGE, (string) $result['message'], 'A2: the manager sees the other-Clinic refusal copy');
        self::assertSame('denied', (string) ($result['notice'] ?? ''), 'A2: the notice kind stays in the allowlist');
        self::assertNotSame(self::GENERIC_REFUSAL, (string) $result['message'], 'A2: the generic answer is replaced for this refusal');
        self::assertNotSame(self::OTHER_LOCATION_MESSAGE, (string) $result['message'], 'A2: the two refusal copies stay apart');

        // The answer carries no identity of the other Clinic.
        self::assertStringNotContainsString('درمانگاه دوم', (string) $result['message'], 'A2: the answer names no Clinic by label');
        self::assertStringNotContainsString((string) $otherClinicId, (string) $result['message'], 'A2: the answer carries no Clinic id');

        // Nothing was written.
        self::assertSame($rowsBefore, $this->scheduleRowCount($clinicId), 'A2: no schedule row is added by the refused call');
        self::assertSame(0, $this->scheduleRowCountAt($clinicianId, $locA), 'A2: the refused Clinic has no row');

        // The displayed notice is the same copy.
        $html = $this->renderWithResult($mgr, $result, 'denied');
        self::assertSame(
            self::OTHER_CLINIC_MESSAGE,
            $this->noticeText($html, 'denied'),
            'A2: the rendered notice is exactly the other-Clinic refusal copy'
        );

        // The same fixture still answers the other-Location key with its own,
        // unchanged copy, so the two mappings stay apart.
        $firstLoc = $portal->create_schedule($mgr, $clinicId, $clinicianId, $locA, 3, '09:00', '12:00');
        self::assertTrue($firstLoc['ok'], (string) ($firstLoc['message'] ?? 'first schedule failed'));
        $locResult = ManagementPortalController::dispatch(
            $mgr,
            'clinic_schedule_create',
            [
                'clinic_id'    => (string) $clinicId,
                'clinician_id' => (string) $clinicianId,
                'location_id'  => (string) $locB,
                'day_of_week'  => '3',
                'start_time'   => '10:00',
                'end_time'     => '11:00',
            ]
        );
        self::assertFalse($locResult['ok'], 'A2: the other-Location overlap is refused as before');
        self::assertSame(self::OTHER_LOCATION_MESSAGE, (string) $locResult['message'], 'A2: the other-Location copy is unchanged');
    }

    // ==================================================================
    // B — authorization denial stays generic
    // ==================================================================

    public function testAnActorWithoutClinicAuthorityKeepsTheGenericAnswer(): void
    {
        [$clinicId, , $locA, , $clinicianId] = $this->seedClinicWithTwoLocations();
        $outsider = $this->makeUser('epf_outsider', 'subscriber');

        $result = ManagementPortalController::dispatch(
            $outsider,
            'clinic_schedule_create',
            [
                'clinic_id'    => (string) $clinicId,
                'clinician_id' => (string) $clinicianId,
                'location_id'  => (string) $locA,
                'day_of_week'  => '3',
                'start_time'   => '08:00',
                'end_time'     => '09:00',
            ]
        );

        self::assertFalse($result['ok'], 'B: the outsider is refused');
        self::assertSame(self::GENERIC_REFUSAL, (string) $result['message'], 'B: the refusal stays the uniform generic answer');
        self::assertNotSame(self::OTHER_LOCATION_MESSAGE, (string) $result['message'], 'B: the E copy is not shown to an unauthorized actor');
        self::assertSame('denied', (string) ($result['notice'] ?? ''), 'B: the notice kind is unchanged');
        self::assertSame(0, $this->scheduleRowCount($clinicId), 'B: the refused call writes nothing');
    }

    // ==================================================================
    // B2 — an overlap inside the SAME Location is not the E refusal
    // ==================================================================

    public function testAnOverlapInsideTheSameLocationKeepsTheGenericAnswer(): void
    {
        [$clinicId, $mgr, $locA, , $clinicianId] = $this->seedClinicWithTwoLocations();
        $portal = App::management_portal_service();

        $first = $portal->create_schedule($mgr, $clinicId, $clinicianId, $locA, 0, '09:00', '12:00');
        self::assertTrue($first['ok'], (string) ($first['message'] ?? 'first schedule failed'));

        $result = ManagementPortalController::dispatch(
            $mgr,
            'clinic_schedule_create',
            [
                'clinic_id'    => (string) $clinicId,
                'clinician_id' => (string) $clinicianId,
                'location_id'  => (string) $locA,
                'day_of_week'  => '0',
                'start_time'   => '10:00',
                'end_time'     => '11:00',
            ]
        );

        self::assertFalse($result['ok'], 'B2: the same-Location overlap is refused');
        self::assertSame(self::GENERIC_REFUSAL, (string) $result['message'], 'B2: only the other-Location refusal gets the specific copy');
        self::assertNotSame(self::OTHER_LOCATION_MESSAGE, (string) $result['message'], 'B2: the E copy is not reused for a different reason');
        self::assertSame(1, $this->scheduleRowCount($clinicId), 'B2: only the first row exists');
    }

    // ==================================================================
    // C — an unexpected failure keeps the generic answer and leaks nothing
    // ==================================================================

    public function testAnUnexpectedFailureDoesNotExposeItsExceptionText(): void
    {
        [$clinicId, $mgr, $locA, , $clinicianId] = $this->seedClinicWithTwoLocations();

        // The established injectable seam: the WordPress `query` filter, used by
        // BookingLocationLockFailureHonestyTest, makes one read class fail at the
        // driver. Nothing in the request is a business refusal.
        $this->installScheduleFault();

        try {
            $result = ManagementPortalController::dispatch(
                $mgr,
                'clinic_schedule_create',
                [
                    'clinic_id'    => (string) $clinicId,
                    'clinician_id' => (string) $clinicianId,
                    'location_id'  => (string) $locA,
                    'day_of_week'  => '2',
                    'start_time'   => '08:00',
                    'end_time'     => '09:00',
                ]
            );
        } finally {
            $this->removeFault();
        }

        $message = (string) $result['message'];
        self::assertFalse($result['ok'], 'C: the unexpected failure is answered as a failure');
        self::assertSame(self::GENERIC_REFUSAL, $message, 'C: the unexpected failure keeps the generic answer');
        self::assertNotSame(self::OTHER_LOCATION_MESSAGE, $message, 'C: a non-business failure is not mapped to the E copy');
        self::assertStringNotContainsString('cpms_fault_injection_no_such_column', $message, 'C: the driver text is not echoed');
        self::assertStringNotContainsString('Unknown column', $message, 'C: the SQL error text is not echoed');
        self::assertStringNotContainsString('SQLSTATE', $message, 'C: the SQL state is not echoed');
        self::assertStringNotContainsString('cpms_schedule', $message, 'C: no table name is echoed');
        self::assertSame(0, $this->scheduleRowCount($clinicId), 'C: the failed call writes nothing');
    }

    // ==================================================================
    // Fixtures
    // ==================================================================

    /** @return array{0:int,1:int,2:int,3:int,4:int} clinic, manager, Location A, Location B, clinician */
    private function seedClinicWithTwoLocations(): array
    {
        $portal = App::management_portal_service();
        $org    = $this->freshOrg('EPF');
        $mgr    = $this->makeUser('epf_mgr', 'subscriber');
        $login  = (string) get_userdata($mgr)->user_login;

        $start = $portal->start_facility_setup($this->orgActor, $org, 'general_clinic', 'multi_doctor', 'درمانگاه E');
        self::assertTrue($start['ok'], (string) ($start['message'] ?? 'start failed'));
        $plan = $portal->facility_plan($this->orgActor, $org);
        if (empty($plan['sites'])) {
            $portal->add_facility_site($this->orgActor, $org, 'ساختمان مرکزی', 'تهران');
            $plan = $portal->facility_plan($this->orgActor, $org);
        }
        self::assertNotEmpty($plan['sites'], 'precondition: the plan exposes its site');
        $site = (string) $plan['sites'][0]['key'];

        $created = $portal->add_facility_clinic($this->orgActor, $org, 'درمانگاه E', $site, self::TZ);
        self::assertTrue($created['ok'], (string) ($created['message'] ?? 'clinic create failed'));
        $plan      = $portal->facility_plan($this->orgActor, $org);
        $clinicKey = (string) $plan['clinics'][0]['key'];
        $clinicId  = (int) $plan['clinics'][0]['clinic_id'];

        $designated = $portal->designate_facility_manager_by_identifier($this->orgActor, $org, $clinicKey, $login);
        self::assertTrue($designated['ok'], (string) ($designated['message'] ?? 'designation failed'));

        $locA = $this->mgrCreatesLocation($mgr, $clinicId, 'اتاق آ');
        $locB = $this->mgrCreatesLocation($mgr, $clinicId, 'اتاق ب');

        $registered = $portal->register_clinician($mgr, $clinicId, 'دکتر الف', 'عمومی', 0, [ $locA ]);
        self::assertTrue($registered['ok'], (string) ($registered['message'] ?? 'clinician create failed'));
        $clinicianId = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_clinicians') . ' WHERE clinic_id = %d ORDER BY id DESC LIMIT 1',
            [ $clinicId ]
        );
        self::assertGreaterThan(0, $clinicianId, 'precondition: clinician persisted');

        return [ $clinicId, $mgr, $locA, $locB, $clinicianId ];
    }

    private function mgrCreatesLocation(int $mgr, int $clinicId, string $label): int
    {
        $created = App::management_portal_service()->create_location(
            $mgr,
            $clinicId,
            [
                'name'     => $label,
                'slug'     => 'epf-' . bin2hex(random_bytes(4)),
                'timezone' => self::TZ,
            ]
        );
        self::assertTrue($created['ok'], (string) ($created['message'] ?? 'location create failed'));
        $locationId = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_locations') . ' WHERE clinic_id = %d ORDER BY id DESC LIMIT 1',
            [ $clinicId ]
        );
        self::assertGreaterThan(0, $locationId, 'precondition: location persisted');

        return $locationId;
    }

    /**
     * A second Clinic of the seeded Clinic's Organization carrying an active
     * shift for the same doctor on one weekday. Rows are fixtures; the
     * Organization purge in tearDown removes them.
     */
    private function seedOtherClinicShift(int $clinicId, int $clinicianId, int $dayOfWeek, string $start, string $end, string $name): int
    {
        $db  = App::db();
        $now = $db->nowUtcSql();

        $org = (int) $db->fetchValue('SELECT organization_id FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [ $clinicId ]);
        self::assertGreaterThan(0, $org, 'precondition: the seeded Clinic belongs to an Organization');

        $db->insert('cpms_clinics', [
            'organization_id' => $org,
            'name'            => $name,
            'slug'            => 'epf-other-' . bin2hex(random_bytes(4)),
            'timezone'        => self::TZ,
            'status'          => 'active',
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $otherClinic = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $otherClinic, 'precondition: the second Clinic persists');

        $db->insert('cpms_locations', [
            'clinic_id'  => $otherClinic,
            'name'       => 'ساختمان دیگر',
            'slug'       => 'epf-other-loc-' . bin2hex(random_bytes(4)),
            'timezone'   => self::TZ,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $otherLocation = $db->wpdb_last_insert_id();
        self::assertGreaterThan(0, $otherLocation, 'precondition: the Location of the second Clinic persists');

        $db->insert('cpms_schedule', [
            'clinic_id'                => $otherClinic,
            'location_id'              => $otherLocation,
            'clinician_id'             => $clinicianId,
            'day_of_week'              => $dayOfWeek,
            'start_time'               => $start,
            'end_time'                 => $end,
            'appointment_duration_min' => 20,
            'slot_capacity'            => 1,
            'is_active'                => 1,
            'created_at'               => $now,
            'updated_at'               => $now,
        ]);

        return $otherClinic;
    }

    private function scheduleRowCount(int $clinicId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_schedule') . ' WHERE clinic_id = %d',
            [ $clinicId ]
        );
    }

    private function scheduleRowCountAt(int $clinicianId, int $locationId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_schedule')
            . ' WHERE clinician_id = %d AND location_id = %d',
            [ $clinicianId, $locationId ]
        );
    }

    /**
     * Persist the result exactly as the controller does (it stores an
     * allowlisted notice kind plus the server-side message) and render the
     * portal shell for the same actor.
     *
     * @param array{ok:bool,message:string,notice?:string} $result
     */
    private function renderWithResult(int $userId, array $result, string $notice): string
    {
        $persist = new \ReflectionMethod(ManagementPortalController::class, 'persist_form_state');
        $persist->setAccessible(true);
        $old_post = $_POST;
        $_POST    = [];
        try {
            $persist->invoke(null, $userId, 'clinic_schedule_create', [], $result, $notice);
        } finally {
            $_POST = $old_post;
        }

        return $this->renderPortal($userId, []);
    }

    /** @param array<string,mixed> $get */
    private function renderPortal(int $userId, array $get): string
    {
        ManagementPortalShell::ensure_portal_page();
        $_GET = $get;
        wp_set_current_user($userId);
        ob_start();
        include dirname(__DIR__, 2) . '/templates/management-portal-shell.php';
        $html = (string) ob_get_clean();
        wp_set_current_user(0);
        $_GET = [];

        return $html;
    }

    /** Text of the rendered notice box for one notice kind. */
    private function noticeText(string $html, string $kind): string
    {
        $pattern = '~data-cpms-notice-kind="' . preg_quote($kind, '~') . '"[^>]*>(.*?)</div>~s';
        if (preg_match($pattern, $html, $parts) !== 1) {
            self::fail('the portal rendered no notice box for kind ' . $kind);
        }

        return trim(html_entity_decode($parts[1], ENT_QUOTES, 'UTF-8'));
    }

    /**
     * The established seam: rewrite schedule reads so the driver fails. The
     * synthetic column name marks the driver text the answer must not carry.
     */
    private function installScheduleFault(): void
    {
        global $wpdb;
        self::assertNull($this->fault, 'fault injection must be installed once per test');

        $fault = static function (string $query): string {
            if (stripos($query, 'cpms_schedule') === false) {
                return $query;
            }

            return $query . ' AND cpms_fault_injection_no_such_column = 1';
        };

        $this->suppressionBeforeFault = (bool) $wpdb->suppress_errors(true);
        $this->fault                  = $fault;
        add_filter('query', $fault, 5);
    }

    private function removeFault(): void
    {
        if ($this->fault === null) {
            return;
        }
        global $wpdb;
        remove_filter('query', $this->fault, 5);
        $this->fault = null;
        $wpdb->suppress_errors($this->suppressionBeforeFault);
    }

    private function freshOrg(string $label): int
    {
        $org = $this->createOrganization($label);
        $this->orgManager($this->orgActor, $org);

        return $org;
    }

    private function createOrganization(string $label): int
    {
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        App::db()->insert('cpms_organizations', [
            'name'       => $label . ' ' . $unique,
            'slug'       => 'epf-org-' . $unique,
            'status'     => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = App::db()->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id, 'precondition: organization inserted');
        $this->orgs[] = $id;

        return $id;
    }

    private function orgManager(int $userId, int $organizationId): int
    {
        $now = App::db()->nowUtcSql();
        App::db()->insert('cpms_organization_memberships', [
            'organization_id'       => $organizationId,
            'wp_user_id'            => $userId,
            'role_key'              => 'organization_manager',
            'status'                => 'active',
            'created_by_wp_user_id' => $userId,
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);
        $id = App::db()->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id, 'precondition: organization membership');

        return $id;
    }

    private function makeUser(string $login, string $role): int
    {
        $unique = $login . '_' . bin2hex(random_bytes(3));
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@epf.test');
        self::assertGreaterThan(0, $userId, 'precondition: wp user ' . $login);
        $user = get_userdata($userId);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $userId;
    }

    private function purgeOrganization(int $org): void
    {
        global $wpdb;
        if ($org <= 0) {
            return;
        }
        $p       = $wpdb->prefix;
        $clinics = 'SELECT id FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . $org;
        $wpdb->query('DELETE t FROM ' . $p . 'cpms_schedule_slots t WHERE t.clinic_id IN (' . $clinics . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $p . 'cpms_schedule_exceptions t WHERE t.clinic_id IN (' . $clinics . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $p . 'cpms_schedule t WHERE t.clinic_id IN (' . $clinics . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $p . 'cpms_clinician_locations t JOIN ' . $p . 'cpms_locations l ON l.id = t.location_id JOIN ' . $p . 'cpms_clinics c ON c.id = l.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE mc FROM ' . $p . 'cpms_membership_capabilities mc JOIN ' . $p . 'cpms_clinic_memberships m ON m.id = mc.membership_id JOIN ' . $p . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE ml FROM ' . $p . 'cpms_membership_locations ml JOIN ' . $p . 'cpms_clinic_memberships m ON m.id = ml.membership_id JOIN ' . $p . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE m FROM ' . $p . 'cpms_clinic_memberships m JOIN ' . $p . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $p . 'cpms_clinicians t WHERE t.clinic_id IN (' . $clinics . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $p . 'cpms_settings t WHERE t.clinic_id IN (' . $clinics . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $p . 'cpms_locations t WHERE t.clinic_id IN (' . $clinics . ')'); // phpcs:ignore
        $wpdb->query('DELETE t FROM ' . $p . 'cpms_audit_logs t WHERE t.clinic_id IN (' . $clinics . ')'); // phpcs:ignore
        $wpdb->query('DELETE FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE c FROM ' . $p . 'cpms_organization_membership_capabilities c JOIN ' . $p . 'cpms_organization_memberships m ON m.id = c.membership_id WHERE m.organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE FROM ' . $p . 'cpms_organization_memberships WHERE organization_id = ' . $org); // phpcs:ignore
        $wpdb->query('DELETE FROM ' . $p . 'cpms_organizations WHERE id = ' . $org); // phpcs:ignore
        delete_option(FacilitySetupService::OPTION_PREFIX . $org);
    }
}
