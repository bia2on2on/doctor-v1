<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\LocationAdminPage;
use ClinicCore\Admin\StaffManagementPage;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

/**
 * Role matrix for clinic location and staff administration write boundaries.
 * The denied cells compare stored state before and after the attempted write.
 */
final class AdminWriteRoleMatrixTest extends WP_UnitTestCase
{
    private int $clinicId = 1;
    /** @var array<string,int> */
    private array $actors = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        add_filter('cpms_license_dev_mode', '__return_true');
        wp_set_current_user(0);
        add_role('cpms_matrix_empty', 'Matrix no-capability', ['read' => true]);
        $this->actors['anonymous'] = 0;
        $this->actors['administrator'] = $this->makeMember('administrator', RolesAndCapabilities::ROLE_MANAGER);
        $this->actors['secretary'] = $this->makeMember(
            RolesAndCapabilities::ROLE_SECRETARY,
            RolesAndCapabilities::ROLE_SECRETARY
        );
        $this->actors['doctor'] = $this->makeMember(
            RolesAndCapabilities::ROLE_DOCTOR,
            RolesAndCapabilities::ROLE_DOCTOR
        );
        $this->actors['accountant'] = $this->makeMember(
            RolesAndCapabilities::ROLE_ACCOUNTANT,
            RolesAndCapabilities::ROLE_ACCOUNTANT
        );
        $this->actors['manager'] = $this->makeMember(
            RolesAndCapabilities::ROLE_MANAGER,
            RolesAndCapabilities::ROLE_MANAGER
        );
        $this->actors['custom'] = $this->makeMember('cpms_matrix_empty', 'cpms_matrix_empty');
        $this->actors['subscriber'] = $this->makeMember('subscriber', 'subscriber');
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        App::resetScope();
        remove_filter('cpms_license_dev_mode', '__return_true');
        remove_role('cpms_matrix_empty');
        parent::tearDown();
    }

    private function makeMember(string $wpRole, string $membershipRole): int
    {
        $id = (int) self::factory()->user->create(['role' => $wpRole]);
        cpms_test_seed_membership($id, $this->clinicId, $membershipRole);
        return $id;
    }

    /** @return list<array<string,mixed>> */
    private function locationRows(): array
    {
        global $wpdb;
        $table = App::db()->table('cpms_locations');
        $sql = "SELECT * FROM `{$table}` ORDER BY id"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results($sql, ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    private function attemptLocation(string $actor): void
    {
        $userId = $this->actors[$actor];
        wp_set_current_user($userId);
        $before = $this->locationRows();
        $token = strtolower($actor) . '_' . bin2hex(random_bytes(3));
        $result = LocationAdminPage::upsertLocation([
            'mode' => 'create',
            'clinic_id' => $this->clinicId,
            'name' => 'Matrix location ' . $token,
            'slug' => 'matrix-' . $token,
            'timezone' => 'Europe/Amsterdam',
        ], $userId);
        $after = $this->locationRows();
        if (in_array($actor, ['administrator', 'manager'], true)) {
            self::assertSame('', $result['error'], $actor . ' scoped CONFIG write should be accepted');
            self::assertCount(count($before) + 1, $after, 'accepted write inserts one location');
            self::assertGreaterThan(0, $result['location_id']);
            self::assertSame('Matrix location ' . $token, (string) $after[count($after) - 1]['name']);
        } else {
            self::assertNotSame('', $result['error'], $actor . ' write should be denied');
            self::assertSame($before, $after, $actor . ' denial leaves stored location rows unchanged');
        }
    }

    private function attemptStaffCreate(string $actor): void
    {
        $userId = $this->actors[$actor];
        wp_set_current_user($userId);
        $login = 'b1_' . strtolower($actor) . '_' . bin2hex(random_bytes(3));
        $before = get_user_by('login', $login);
        self::assertFalse($before);
        $result = StaffManagementPage::upsertUser([
            'mode' => 'create',
            'clinic_id' => $this->clinicId,
            'username' => $login,
            'display_name' => 'Matrix Staff Target',
            'email' => $login . '@test.local',
            'role' => RolesAndCapabilities::ROLE_SECRETARY,
            'password' => 'SafePass12345',
        ], $userId);
        $created = get_user_by('login', $login);
        if (in_array($actor, ['administrator', 'manager'], true)) {
            self::assertSame('', $result['error'], $actor . ' scoped staff write should be accepted');
            self::assertNotFalse($created, 'accepted staff write creates its target');
            self::assertGreaterThan(0, (int) $result['user_id']);
            self::assertNotNull(App::membership_service()->membership_for($this->clinicId, (int) $result['user_id']));
        } else {
            self::assertNotSame('', $result['error'], $actor . ' staff write should be denied');
            self::assertFalse($created, $actor . ' denial creates no target account');
        }
    }

    /**
     * Reached guard: LocationAdminPage::authorize_location_write() checks scoped CONFIG.
     * Fails without: removing that scoped authorization permits a denied actor to insert a location.
     */
    public function testLocationWriteAnonymous(): void
    {
        $this->attemptLocation('anonymous');
    }

    /**
     * Reached guard: LocationAdminPage::authorize_location_write() checks scoped CONFIG.
     * Fails without: removing that scoped authorization permits a denied actor to insert a location.
     */
    public function testLocationWriteAdministrator(): void
    {
        $this->attemptLocation('administrator');
    }

    /**
     * Reached guard: LocationAdminPage::authorize_location_write() checks scoped CONFIG.
     * Fails without: removing that scoped authorization permits a denied actor to insert a location.
     */
    public function testLocationWriteSecretary(): void
    {
        $this->attemptLocation('secretary');
    }

    /**
     * Reached guard: LocationAdminPage::authorize_location_write() checks scoped CONFIG.
     * Fails without: removing that scoped authorization permits a denied actor to insert a location.
     */
    public function testLocationWriteDoctor(): void
    {
        $this->attemptLocation('doctor');
    }

    /**
     * Reached guard: LocationAdminPage::authorize_location_write() checks scoped CONFIG.
     * Fails without: removing that scoped authorization permits a denied actor to insert a location.
     */
    public function testLocationWriteAccountant(): void
    {
        $this->attemptLocation('accountant');
    }

    /**
     * Reached guard: LocationAdminPage::authorize_location_write() checks scoped CONFIG.
     * Fails without: removing that scoped authorization permits a denied actor to insert a location.
     */
    public function testLocationWriteManager(): void
    {
        $this->attemptLocation('manager');
    }

    /**
     * Reached guard: LocationAdminPage::authorize_location_write() checks scoped CONFIG.
     * Fails without: removing that scoped authorization permits a denied actor to insert a location.
     */
    public function testLocationWriteCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptLocation('custom');
    }

    /**
     * Reached guard: LocationAdminPage::authorize_location_write() checks scoped CONFIG.
     * Fails without: removing that scoped authorization permits a denied actor to insert a location.
     */
    public function testLocationWriteSubscriber(): void
    {
        $this->attemptLocation('subscriber');
    }

    /**
     * Reached guard: StaffManagementPage::authorize_staff_write() checks clinic-scoped staff authority.
     * Fails without: removing the scoped gate lets a denied actor create a WordPress staff account.
     */
    public function testStaffWriteAnonymous(): void
    {
        $this->attemptStaffCreate('anonymous');
    }

    /**
     * Reached guard: StaffManagementPage::authorize_staff_write() checks clinic-scoped staff authority.
     * Fails without: removing the scoped gate lets a denied actor create a WordPress staff account.
     */
    public function testStaffWriteAdministrator(): void
    {
        $this->attemptStaffCreate('administrator');
    }

    /**
     * Reached guard: StaffManagementPage::authorize_staff_write() checks clinic-scoped staff authority.
     * Fails without: removing the scoped gate lets a denied actor create a WordPress staff account.
     */
    public function testStaffWriteSecretary(): void
    {
        $this->attemptStaffCreate('secretary');
    }

    /**
     * Reached guard: StaffManagementPage::authorize_staff_write() checks clinic-scoped staff authority.
     * Fails without: removing the scoped gate lets a denied actor create a WordPress staff account.
     */
    public function testStaffWriteDoctor(): void
    {
        $this->attemptStaffCreate('doctor');
    }

    /**
     * Reached guard: StaffManagementPage::authorize_staff_write() checks clinic-scoped staff authority.
     * Fails without: removing the scoped gate lets a denied actor create a WordPress staff account.
     */
    public function testStaffWriteAccountant(): void
    {
        $this->attemptStaffCreate('accountant');
    }

    /**
     * Reached guard: StaffManagementPage::authorize_staff_write() checks clinic-scoped staff authority.
     * Fails without: removing the scoped gate lets a denied actor create a WordPress staff account.
     */
    public function testStaffWriteManager(): void
    {
        $this->attemptStaffCreate('manager');
    }

    /**
     * Reached guard: StaffManagementPage::authorize_staff_write() checks clinic-scoped staff authority.
     * Fails without: removing the scoped gate lets a denied actor create a WordPress staff account.
     */
    public function testStaffWriteCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptStaffCreate('custom');
    }

    /**
     * Reached guard: StaffManagementPage::authorize_staff_write() checks clinic-scoped staff authority.
     * Fails without: removing the scoped gate lets a denied actor create a WordPress staff account.
     */
    public function testStaffWriteSubscriber(): void
    {
        $this->attemptStaffCreate('subscriber');
    }
}
