<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * A4 — a failed profile UPDATE must not be reported as a saved profile.
 *
 * The clinician form saves the profile row and then replaces the Location
 * link set in the same boundary. When the profile UPDATE fails silently
 * (wpdb returns false, no exception) the repository reports zero rows, the
 * link replacement still runs, and the success notice appears although the
 * profile fields were not written.
 *
 * The fault is injected through the `query` filter: a statement that starts
 * with UPDATE and addresses the clinician table is turned into a broken
 * statement, so only that statement fails. The handler must then show the
 * failure notice and keep both the profile row and the link set as they were.
 */
final class ClinicianProfileUpdateSoftFailureTest extends WP_UnitTestCase
{
    private const NOTICE_KEY = 'cpms_clinic_notice';
    private const DOCTOR_NAME = 'Dr Soft Failure';
    private const SUCCESS_NOTICE = 'پروفایل پزشک ذخیره شد.';
    private const FAILURE_PREFIX = 'خطا';

    private int $orgId = 0;
    private int $clinicId = 0;
    private int $locA1 = 0;
    private int $locA2 = 0;
    private int $adminId = 0;

    /** @var callable|null */
    private $redirectEscape = null;

    /** @var callable|null */
    private $updateFault = null;

    private bool $previousSuppression = false;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();

        $this->orgId    = $this->createOrganization();
        $this->clinicId = $this->createClinic();
        $this->locA1    = $this->createLocation($this->clinicId, 1, 1, 'A1');
        $this->locA2    = $this->createLocation($this->clinicId, 0, 1, 'A2');

        $this->adminId = self::factory()->user->create(['role' => 'administrator']);
        cpms_test_seed_membership($this->adminId, $this->clinicId, 'cpms_manager');
        wp_set_current_user($this->adminId);
        delete_transient(self::NOTICE_KEY);
    }

    protected function tearDown(): void
    {
        $this->restoreUpdateStatements();
        $this->removeRedirectEscape();
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        delete_transient(self::NOTICE_KEY);
        wp_set_current_user(0);
        App::resetScope();
        parent::tearDown();
    }

    public function testProfileUpdateFailureKeepsTheProfileAndShowsTheErrorNotice(): void
    {
        $clinicianId = $this->createThroughForm([$this->locA1, $this->locA2]);

        $roomBefore  = $this->storedRoom($clinicianId);
        $linksBefore = $this->sortedLocations($clinicianId);
        self::assertSame([$this->locA1, $this->locA2], $linksBefore, 'precondition: both Locations are linked before the save');

        $this->failProfileUpdates();

        $notice = '';
        try {
            $notice = $this->submitForm($clinicianId, [$this->locA2], 'اتاق ۹');
        } finally {
            $this->restoreUpdateStatements();
        }

        self::assertStringStartsWith(self::FAILURE_PREFIX, $notice, 'the operator sees the failure notice when the profile UPDATE fails: ' . $notice);
        self::assertStringNotContainsString(self::SUCCESS_NOTICE, $notice, 'a failed profile UPDATE is not reported as a saved profile');
        self::assertSame($roomBefore, $this->storedRoom($clinicianId), 'the stored room keeps its value after the failed save');
        self::assertSame($linksBefore, $this->sortedLocations($clinicianId), 'the stored Location id set keeps its value after the failed save');
    }

    // ================= Helpers =================

    /**
     * @param list<int> $locationIds
     */
    private function createThroughForm(array $locationIds): int
    {
        $before = $this->clinicianCount();
        $notice = $this->submitForm(0, $locationIds, '');
        self::assertSame($before + 1, $this->clinicianCount(), 'precondition: the create form persisted one clinician row: ' . $notice);

        return (int) App::db()->fetchValue(
            'SELECT MAX(id) FROM ' . App::db()->table('cpms_clinicians') . ' WHERE clinic_id = %d',
            [$this->clinicId]
        );
    }

    /**
     * @param list<int> $locationIds
     */
    private function submitForm(int $clinicianId, array $locationIds, string $room): string
    {
        $threw = false;
        $this->installRedirectEscape();
        try {
            $this->stagePost($clinicianId, $locationIds, $room);
            ClinicianAdminPage::saveClinician();
        } catch (P3S6RedirectExitSimulatedException $e) {
            $threw = true;
        } finally {
            $this->removeRedirectEscape();
        }
        self::assertTrue($threw, 'the handler ends in its normal redirect');

        return (string) get_transient(self::NOTICE_KEY);
    }

    /**
     * @param list<int> $locationIds
     */
    private function stagePost(int $clinicianId, array $locationIds, string $room): void
    {
        $_POST = [
            'clinic_id'    => (string) $this->clinicId,
            'full_name'    => self::DOCTOR_NAME,
            'specialty'    => '',
            'room'         => $room,
            'wp_user_id'   => '0',
            'location_ids' => array_map(static fn (int $id): string => (string) $id, $locationIds),
        ];
        if ($clinicianId > 0) {
            $_POST['clinician_id'] = (string) $clinicianId;
        }
        $_REQUEST = $_POST;
        $_REQUEST['_wpnonce'] = wp_create_nonce('cpms_clinician_save');
        delete_transient(self::NOTICE_KEY);
    }

    /**
     * Turn the clinician-table UPDATE into a broken statement.
     */
    private function failProfileUpdates(): void
    {
        global $wpdb;

        self::assertNull($this->updateFault, 'the fault must not be installed twice');
        $table = preg_quote($wpdb->prefix . 'cpms_clinicians', '/');

        $fault = static function ($query) use ($table) {
            $sql = (string) $query;
            if (preg_match('/\A\s*UPDATE\s+`?' . $table . '`?(?![A-Za-z0-9_])/i', $sql) === 1) {
                return (string) preg_replace('/\A(\s*)UPDATE/i', '$1UPDATEX', $sql, 1);
            }

            return $query;
        };

        $this->previousSuppression = (bool) $wpdb->suppress_errors(true);
        add_filter('query', $fault, 5);
        $this->updateFault = $fault;
    }

    private function restoreUpdateStatements(): void
    {
        if ($this->updateFault === null) {
            return;
        }

        remove_filter('query', $this->updateFault, 5);
        $this->updateFault = null;

        global $wpdb;
        $wpdb->suppress_errors($this->previousSuppression);
    }

    private function storedRoom(int $clinicianId): string
    {
        return (string) App::db()->fetchValue(
            'SELECT room FROM ' . App::db()->table('cpms_clinicians') . ' WHERE id = %d',
            [$clinicianId]
        );
    }

    /**
     * @return list<int>
     */
    private function sortedLocations(int $clinicianId): array
    {
        $ids = ( new MembershipRepository( App::db() ) )->clinician_location_ids( $clinicianId );
        sort($ids);

        return $ids;
    }

    private function clinicianCount(): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinicians') . ' WHERE clinic_id = %d AND full_name = %s',
            [$this->clinicId, self::DOCTOR_NAME]
        );
    }

    private function installRedirectEscape(): void
    {
        $escape = static function (string $url): string {
            throw new P3S6RedirectExitSimulatedException('wp_redirect intercepted (exit simulated): ' . $url);
        };
        add_filter('wp_redirect', $escape, 1);
        $this->redirectEscape = $escape;
    }

    private function removeRedirectEscape(): void
    {
        if ($this->redirectEscape !== null) {
            remove_filter('wp_redirect', $this->redirectEscape, 1);
            $this->redirectEscape = null;
        }
    }

    private function createOrganization(): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at)
             VALUES (%s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'A4 Org ' . $unique,
            'a4-org-' . $unique,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: organization inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function createClinic(): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics
                 (organization_id, name, slug, timezone, created_at, updated_at)
             VALUES (%d, %s, %s, "UTC", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->orgId,
            'A4 Clinic ' . $unique,
            'a4-clinic-' . $unique,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(1, $id, 'precondition: clinic id is dynamic');

        return $id;
    }

    private function createLocation(int $clinicId, int $isPrimary, int $isActive, string $tag): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations
                 (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
             VALUES (%d, %s, %s, "UTC", %d, %d, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicId,
            'A4 Loc ' . $tag . ' ' . $unique,
            'a4-loc-' . strtolower($tag) . '-' . $unique,
            $isPrimary,
            $isActive,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: location inserted (' . $wpdb->last_error . ')');

        return $id;
    }
}
