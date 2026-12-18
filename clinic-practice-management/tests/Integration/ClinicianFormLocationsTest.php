<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * FIX 2 — the old clinician form links the doctor to the ticked Locations.
 *
 * The form posts `location_ids[]`; the handler validates the ids against the
 * ACTIVE Locations of the trusted Clinic before the first write and replaces
 * `cpms_clinician_locations` through the membership primitives. Reception's
 * eligible-clinicians read (MembershipRepository::clinicians_at_location) is the
 * observable outcome: the doctor shows up only where the tick is.
 */
final class ClinicianFormLocationsTest extends WP_UnitTestCase
{
    private const NOTICE_KEY = 'cpms_clinic_notice';
    private const MSG_LOCATION_REQUIRED = 'حداقل یک مکان برای پزشک انتخاب کنید.';
    private const MSG_LOCATION_INVALID  = 'مکان انتخاب‌شده معتبر نیست.';

    private int $orgId = 0;
    private int $clinicId = 0;
    private int $otherClinicId = 0;
    private int $locA1 = 0;
    private int $locA2 = 0;
    private int $locInactive = 0;
    private int $locForeign = 0;
    private int $adminId = 0;

    /** @var callable|null */
    private $redirectEscape = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();

        $this->orgId          = $this->createOrganization();
        $this->clinicId       = $this->createClinic('A');
        $this->otherClinicId  = $this->createClinic('B');
        $this->locA1          = $this->createLocation($this->clinicId, 1, 1, 'A1');
        $this->locA2          = $this->createLocation($this->clinicId, 0, 1, 'A2');
        $this->locInactive    = $this->createLocation($this->clinicId, 0, 0, 'A3');
        $this->locForeign     = $this->createLocation($this->otherClinicId, 1, 1, 'B1');

        $this->adminId = self::factory()->user->create(['role' => 'administrator']);
        cpms_test_seed_membership($this->adminId, $this->clinicId, 'cpms_manager');
        wp_set_current_user($this->adminId);
        delete_transient(self::NOTICE_KEY);
    }

    protected function tearDown(): void
    {
        $this->removeRedirectEscape();
        $_POST = [];
        $_GET = [];
        $_REQUEST = [];
        delete_transient(self::NOTICE_KEY);
        wp_set_current_user(0);
        App::resetScope();
        parent::tearDown();
    }

    // ================= Create =================

    public function testCreateLinksTheTickedLocation(): void
    {
        $clinicianId = $this->createThroughForm([$this->locA1], $this->makeDoctorUser());

        self::assertSame([$this->locA1], $this->linkedLocations($clinicianId), 'the ticked Location is persisted as the doctor link');
        self::assertSame(1, $this->primaryLink($clinicianId), 'the single Location is marked primary for the profile');
        self::assertContains('Dr Form Locations', $this->eligibleNames($this->locA1), 'reception offers the doctor at the ticked Location');
        self::assertNotContains('Dr Form Locations', $this->eligibleNames($this->locA2), 'reception does not offer the doctor at the other Location');
    }

    public function testCreateLinksSeveralLocations(): void
    {
        $clinicianId = $this->createThroughForm([$this->locA1, $this->locA2], $this->makeDoctorUser());

        self::assertSame([$this->locA1, $this->locA2], $this->sortedLocations($clinicianId), 'both ticked Locations are persisted');
        self::assertContains('Dr Form Locations', $this->eligibleNames($this->locA1), 'reception offers the doctor at the first Location');
        self::assertContains('Dr Form Locations', $this->eligibleNames($this->locA2), 'reception offers the doctor at the second Location');
    }

    public function testCreateWithoutLinkedAccountStillRecordsLocations(): void
    {
        $clinicianId = $this->createThroughForm([$this->locA2]);

        self::assertSame([$this->locA2], $this->linkedLocations($clinicianId), 'a profile without a WordPress account keeps its Location link');
    }

    public function testCreateWithoutAnyTickIsRejected(): void
    {
        $notice = $this->createExpectingRejection([]);

        self::assertStringContainsString(self::MSG_LOCATION_REQUIRED, $notice, 'the operator sees the missing-Location message');
        self::assertSame(0, $this->clinicianCount(), 'no clinician row is written for a rejected form');
    }

    public function testCreateWithForeignLocationIsRejected(): void
    {
        $notice = $this->createExpectingRejection([$this->locForeign]);

        self::assertStringContainsString(self::MSG_LOCATION_INVALID, $notice, 'a Location of another Clinic is rejected');
        self::assertSame(0, $this->clinicianCount(), 'no clinician row is written for a rejected form');
    }

    public function testCreateWithInactiveLocationIsRejected(): void
    {
        $notice = $this->createExpectingRejection([$this->locInactive]);

        self::assertStringContainsString(self::MSG_LOCATION_INVALID, $notice, 'an inactive Location is rejected');
        self::assertSame(0, $this->clinicianCount(), 'no clinician row is written for a rejected form');
    }

    // ================= Edit =================

    public function testEditReplacesTheSetAndKeepsPreselection(): void
    {
        $doctorUserId = $this->makeDoctorUser();
        $clinicianId  = $this->createThroughForm([$this->locA1], $doctorUserId);

        $this->submitForm($clinicianId, [$this->locA1, $this->locA2], $doctorUserId);
        self::assertSame([$this->locA1, $this->locA2], $this->sortedLocations($clinicianId), 'the edit adds the second Location');

        $html = $this->renderEdit($clinicianId);
        self::assertMatchesRegularExpression(
            '/name="location_ids\[\]"\s+value="' . $this->locA1 . '"\s+checked/s',
            $html,
            'the edit form pre-ticks the first linked Location'
        );
        self::assertMatchesRegularExpression(
            '/name="location_ids\[\]"\s+value="' . $this->locA2 . '"\s+checked/s',
            $html,
            'the edit form pre-ticks the second linked Location'
        );

        $this->submitForm($clinicianId, [$this->locA2], $doctorUserId);
        self::assertSame([$this->locA2], $this->linkedLocations($clinicianId), 'saving replaces the set with the ticked Location');
        self::assertSame(1, $this->primaryLink($clinicianId), 'exactly one Location stays marked primary');
        self::assertSame($this->locA2, $this->primaryLocationId($clinicianId), 'the kept Location becomes the primary link');

        $htmlAfter = $this->renderEdit($clinicianId);
        self::assertDoesNotMatchRegularExpression(
            '/name="location_ids\[\]"\s+value="' . $this->locA1 . '"\s+checked/s',
            $htmlAfter,
            'the unticked Location is no longer pre-ticked'
        );
        self::assertNotContains('Dr Form Locations', $this->eligibleNames($this->locA1), 'reception stops offering the doctor at the removed Location');
        self::assertContains('Dr Form Locations', $this->eligibleNames($this->locA2), 'reception keeps offering the doctor at the kept Location');
    }

    /**
     * R1 — a Location-only edit must report success.
     *
     * The profile UPDATE stamps `updated_at` with the current UTC second, so a
     * save that lands inside the same second as the previous write changes ZERO
     * rows in `cpms_clinicians` (MySQL/MariaDB count CHANGED rows). The link set
     * in `cpms_clinician_locations` is replaced in that same boundary, so the
     * edit did write: reporting "به‌روزرسانی پزشک انجام نشد." after the commit is
     * false. The loop re-stamps the row and retries because the second may roll
     * over between the stamp and the UPDATE; at least one attempt therefore runs
     * against the zero-row profile UPDATE, and the assertion runs there.
     */
    public function testLocationOnlyEditReportsSuccessWhenTheProfileRowIsUnchanged(): void
    {
        $doctorUserId = $this->makeDoctorUser();
        $clinicianId  = $this->createThroughForm([$this->locA1], $doctorUserId);

        $exercised = 0;
        for ($attempt = 0; $attempt < 5 && $exercised === 0; $attempt++) {
            $stamp = App::db()->nowUtcSql();
            App::db()->update('cpms_clinicians', ['updated_at' => $stamp], ['id' => $clinicianId]);
            $target = $attempt % 2 === 0 ? [$this->locA1, $this->locA2] : [$this->locA2];

            $notice = $this->submitForm($clinicianId, $target, $doctorUserId);

            $after = (string) App::db()->fetchValue(
                'SELECT updated_at FROM ' . App::db()->table('cpms_clinicians') . ' WHERE id = %d',
                [$clinicianId]
            );
            if ($after !== $stamp) {
                // The second rolled over: the profile row WAS touched, so this
                // attempt does not reach the zero-row path. Try again.
                continue;
            }

            $exercised = 1;
            self::assertStringContainsString('پروفایل پزشک ذخیره شد.', $notice, 'a Location-only edit reports the success notice');
            self::assertStringNotContainsString('به‌روزرسانی پزشک انجام نشد.', $notice, 'the committed edit is not reported as a failure');
            $expected = $target;
            sort($expected);
            self::assertSame($expected, $this->sortedLocations($clinicianId), 'the link set really was replaced by the zero-row profile save');
        }

        self::assertSame(1, $exercised, 'one attempt ran with an unchanged profile row (zero affected rows)');
    }

    public function testEditWithForeignLocationWritesNothing(): void
    {
        $clinicianId = $this->createThroughForm([$this->locA1]);

        $notice = $this->submitExpectingRejection($clinicianId, [$this->locA2, $this->locForeign]);

        self::assertStringContainsString(self::MSG_LOCATION_INVALID, $notice, 'the foreign id rejects the whole save');
        self::assertSame([$this->locA1], $this->linkedLocations($clinicianId), 'the existing link set is untouched by a rejected save');
    }

    // ================= Helpers =================

    /**
     * @param list<int> $locationIds
     */
    private function createThroughForm(array $locationIds, int $wpUserId = 0): int
    {
        $before = $this->clinicianCount();
        $notice = $this->submitForm(0, $locationIds, $wpUserId);

        self::assertSame($before + 1, $this->clinicianCount(), 'the create form persisted one clinician row: ' . $notice);

        return (int) App::db()->fetchValue(
            'SELECT MAX(id) FROM ' . App::db()->table('cpms_clinicians') . ' WHERE clinic_id = %d',
            [$this->clinicId]
        );
    }

    /**
     * @param list<int> $locationIds
     */
    private function createExpectingRejection(array $locationIds): string
    {
        return $this->submitExpectingRejection(0, $locationIds);
    }

    /**
     * @param list<int> $locationIds
     */
    private function submitForm(int $clinicianId, array $locationIds, int $wpUserId = 0): string
    {
        $threw = false;
        $this->installRedirectEscape();
        try {
            $this->stagePost($clinicianId, $locationIds, $wpUserId);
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
    private function submitExpectingRejection(int $clinicianId, array $locationIds): string
    {
        return $this->submitForm($clinicianId, $locationIds);
    }

    /**
     * @param list<int> $locationIds
     */
    private function stagePost(int $clinicianId, array $locationIds, int $wpUserId = 0): void
    {
        $_POST = [
            'clinic_id'    => (string) $this->clinicId,
            'full_name'    => 'Dr Form Locations',
            'specialty'    => '',
            'room'         => '',
            'wp_user_id'   => (string) $wpUserId,
            'location_ids' => array_map(static fn (int $id): string => (string) $id, $locationIds),
        ];
        if ($clinicianId > 0) {
            $_POST['clinician_id'] = (string) $clinicianId;
        }
        $_REQUEST = $_POST;
        $_REQUEST['_wpnonce'] = wp_create_nonce('cpms_clinician_save');
        delete_transient(self::NOTICE_KEY);
    }

    private function renderEdit(int $clinicianId): string
    {
        wp_set_current_user($this->adminId);
        $_GET['clinician_id'] = $clinicianId;
        ob_start();
        ClinicianAdminPage::render();
        $html = (string) ob_get_clean();
        unset($_GET['clinician_id']);
        self::assertNotSame('', $html, 'the clinician page rendered under the trusted scope');

        return $html;
    }

    /**
     * @return list<int>
     */
    private function linkedLocations(int $clinicianId): array
    {
        return ( new MembershipRepository( App::db() ) )->clinician_location_ids( $clinicianId );
    }

    /**
     * @return list<int>
     */
    private function sortedLocations(int $clinicianId): array
    {
        $ids = $this->linkedLocations($clinicianId);
        sort($ids);

        return $ids;
    }

    private function primaryLink(int $clinicianId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinician_locations') . ' WHERE clinician_id = %d AND is_primary = 1',
            [$clinicianId]
        );
    }

    private function primaryLocationId(int $clinicianId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT location_id FROM ' . $wpdb->prefix . 'cpms_clinician_locations WHERE clinician_id = %d AND is_primary = 1 LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicianId
        ));
    }

    /**
     * @return list<string>
     */
    private function eligibleNames(int $locationId): array
    {
        $rows = ( new MembershipRepository( App::db() ) )->clinicians_at_location( $this->clinicId, $locationId );

        return array_map(static fn (array $row): string => (string) ($row['name'] ?? ''), $rows);
    }

    private function clinicianCount(): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinicians') . ' WHERE clinic_id = %d AND full_name = %s',
            [$this->clinicId, 'Dr Form Locations']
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

    private function makeDoctorUser(): int
    {
        $login  = 'fix2_doc_' . bin2hex(random_bytes(3));
        $userId = (int) wp_create_user($login, wp_generate_password(22), $login . '@fix2.test');
        self::assertGreaterThan(0, $userId, 'precondition: doctor wp user created');
        $user = get_userdata($userId);
        if ($user !== false) {
            $user->set_role('cpms_doctor');
        }
        self::assertGreaterThan(0, cpms_test_seed_membership($userId, $this->clinicId, 'cpms_doctor'));

        return $userId;
    }

    private function createOrganization(): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at)
             VALUES (%s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'FIX2 Org ' . $unique,
            'fix2-org-' . $unique,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: organization inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function createClinic(string $tag): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics
                 (organization_id, name, slug, timezone, created_at, updated_at)
             VALUES (%d, %s, %s, "UTC", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->orgId,
            'FIX2 Clinic ' . $tag . ' ' . $unique,
            'fix2-clinic-' . strtolower($tag) . '-' . $unique,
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
            'FIX2 Loc ' . $tag . ' ' . $unique,
            'fix2-loc-' . strtolower($tag) . '-' . $unique,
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
