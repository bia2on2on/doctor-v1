<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SecretaryQueuePage;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

/**
 * QUEUE-CLINIC-CHOOSE-3 — secretary queue page in a multi-clinic install.
 *
 * With two clinics the page resolves an explicit clinic for the actor: a single
 * active membership binds automatically, several memberships show a plain-link
 * chooser and no clinic data, and a selector naming a foreign clinic is
 * refused with no data shown. The existing capability refusal (wp_die 403) must
 * still run first. A single-clinic install must render as before.
 *
 * MARKER (single-clinic output only): '<h1 class="cpms-q-title">' from render().
 */
final class SecretaryQueueClinicChoiceTest extends WP_UnitTestCase
{
    private const MARKER = '<h1 class="cpms-q-title">';

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        $this->isolateClinics();
        App::resetScope();
        $_GET = [];
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        App::resetScope();
        wp_set_current_user(0);
        parent::tearDown();
    }

    /**
     * C1 — two clinics, secretary memberships in both clinics, no selector.
     *
     * Reached guard: render() resolves the clinic first; with several memberships
     * the plain-link chooser is rendered and no clinician or patient data from
     * clinic appears. No exception escapes.
     */
    public function testTwoClinicsShowChooserWithoutQueueData(): void
    {
        $clinicA = $this->createClinic('qcc3-a', 'QCC3 A Hosp');
        $clinicB = $this->createClinic('qcc3-b', 'QCC3 B Hosp');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $nameA = 'QCC3 Clinician Alpha';
        $nameB = 'QCC3 Clinician Bravo';
        $this->insertClinician($clinicA, $nameA);
        $this->insertClinician($clinicB, $nameB);
        $this->insertPatient($clinicA);

        $secretaryId = $this->makeStaff('qcc3_sec_two', $clinicA, true);
        cpms_test_seed_membership($secretaryId, $clinicB, RolesAndCapabilities::ROLE_SECRETARY);
        wp_set_current_user($secretaryId);
        self::assertTrue(current_user_can(RolesAndCapabilities::QUEUE_READ), 'precondition: queue-read capability');

        $thrown = null;
        $html   = null;
        try {
            $html = $this->renderPage();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        self::assertNull($thrown, 'chooser path must not leak ScopeRequiredException: ' . ($thrown ? $thrown->getMessage() : ''));
        self::assertIsString($html);
        self::assertStringContainsString('data-cpms-clinic-scope="required"', $html, 'the chooser marker must be shown');
        self::assertStringContainsString('clinic_id=' . $clinicA, $html, 'chooser must link to clinic A');
        self::assertStringContainsString('clinic_id=' . $clinicB, $html, 'chooser must link to clinic B');
        self::assertStringContainsString('QCC3 A Hosp', $html, 'chooser label of clinic A is shown');
        self::assertStringContainsString('QCC3 B Hosp', $html, 'chooser label of clinic B is shown');
        self::assertStringNotContainsString(self::MARKER, $html, 'the queue markup must not be rendered');
        self::assertStringNotContainsString($nameA, $html, 'clinician of clinic A must not be rendered');
        self::assertStringNotContainsString($nameB, $html, 'clinician of clinic B must not be rendered');
        self::assertStringNotContainsString('QCC3 Patient', $html, 'patient name must not be rendered');
        self::assertStringNotContainsString('MR-QCC3-A', $html, 'patient MRN must not be rendered');
        self::assertStringNotContainsString('wp-die-message', $html);
    }

    /**
     * C1b — two clinics, secretary membership in clinic A only.
     *
     * Reached guard: render() binds the unique active membership automatically;
     * the page renders clinic A only.
     */
    public function testSingleMembershipAutoBindsAndRendersOwnClinic(): void
    {
        $clinicA = $this->createClinic('qcc3-auto-a');
        $clinicB = $this->createClinic('qcc3-auto-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $nameA = 'QCC3 Clinician Alpha Auto';
        $nameB = 'QCC3 Clinician Bravo Auto';
        $this->insertClinician($clinicA, $nameA);
        $this->insertClinician($clinicB, $nameB);

        $secretaryId = $this->makeStaff('qcc3_sec_auto', $clinicA, true);
        wp_set_current_user($secretaryId);
        self::assertTrue(current_user_can(RolesAndCapabilities::QUEUE_READ), 'precondition: queue-read capability');

        $html = $this->renderPage();

        self::assertStringContainsString(self::MARKER, $html, 'single membership must render the queue page');
        self::assertStringContainsString($nameA, $html, 'clinician of the own clinic must be rendered');
        self::assertStringNotContainsString($nameB, $html, 'clinician of the other clinic must not be rendered');
        self::assertStringNotContainsString('data-cpms-clinic-scope=', $html, 'no refusal or chooser marker must be shown');
    }

    /**
     * C1c — two clinics, secretary membership in clinic A only, selector for B.
     *
     * Reached guard: render() refuses the foreign selector before reading clinic
     * data; neither clinician appears.
     */
    public function testForeignClinicIdIsRefusedWithoutQueueData(): void
    {
        $clinicA = $this->createClinic('qcc3-foreign-a');
        $clinicB = $this->createClinic('qcc3-foreign-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $nameA = 'QCC3 Clinician Alpha Foreign';
        $nameB = 'QCC3 Clinician Bravo Foreign';
        $this->insertClinician($clinicA, $nameA);
        $this->insertClinician($clinicB, $nameB);

        $secretaryId = $this->makeStaff('qcc3_sec_foreign', $clinicA, true);
        wp_set_current_user($secretaryId);
        $_GET['clinic_id'] = (string) $clinicB;

        $thrown = null;
        $html   = null;
        try {
            $html = $this->renderPage();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        self::assertNull($thrown, 'refusal path must not leak ScopeRequiredException: ' . ($thrown ? $thrown->getMessage() : ''));
        self::assertIsString($html);
        self::assertStringContainsString('data-cpms-clinic-scope="denied"', $html, 'the refusal marker must be shown');
        self::assertStringNotContainsString(self::MARKER, $html, 'the queue markup must not be rendered');
        self::assertStringNotContainsString($nameA, $html, 'clinician of the own clinic must not be rendered');
        self::assertStringNotContainsString($nameB, $html, 'clinician of the other clinic must not be rendered');
    }

    /**
     * C1d — two clinics, secretary membership in clinic A only, selector for A.
     *
     * Reached guard: render() verifies the selector for this actor; the queue of
     * clinic A renders.
     */
    public function testOwnClinicIdRendersTheOwnQueue(): void
    {
        $clinicA = $this->createClinic('qcc3-own-a');
        $clinicB = $this->createClinic('qcc3-own-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $nameA = 'QCC3 Clinician Alpha Own';
        $nameB = 'QCC3 Clinician Bravo Own';
        $this->insertClinician($clinicA, $nameA);
        $this->insertClinician($clinicB, $nameB);

        $secretaryId = $this->makeStaff('qcc3_sec_own', $clinicA, true);
        wp_set_current_user($secretaryId);
        $_GET['clinic_id'] = (string) $clinicA;

        $html = $this->renderPage();

        self::assertStringContainsString(self::MARKER, $html, 'own selector must render the queue page');
        self::assertStringContainsString($nameA, $html, 'clinician of the own clinic must be rendered');
        self::assertStringNotContainsString($nameB, $html, 'clinician of the other clinic must not be rendered');
        self::assertStringNotContainsString('data-cpms-clinic-scope=', $html, 'no refusal or chooser marker must be shown');
    }

    /**
     * C2 — two clinics, manager membership on clinic A, WITHOUT the queue-read capability.
     *
     * Reached guard: the capability check at the top of render(), which runs before the
     * App::scope() call; the existing behaviour is wp_die('دسترسی ندارید', 403).
     * Fails without: the capability check still being first (a notice would then appear
     * instead of the refusal), or a page that swallows the refusal.
     */
    public function testUserWithoutQueueCapabilityGetsExistingRefusalNotNotice(): void
    {
        $clinicA = $this->createClinic('qcc3-noqueue-a');
        $this->createClinic('qcc3-noqueue-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: exactly two clinics exist');

        $managerId = $this->makeStaff('qcc3_mgr_noqueue', $clinicA, false);
        wp_set_current_user($managerId);
        self::assertFalse(current_user_can(RolesAndCapabilities::QUEUE_READ), 'precondition: no queue-read capability');

        $refusal = null;
        try {
            $this->renderPage();
        } catch (\WPDieException $e) {
            $refusal = $e;
        }

        self::assertNotNull($refusal, 'the existing capability refusal (wp_die) must still run');
        self::assertStringContainsString('دسترسی ندارید', $refusal->getMessage(), 'the refusal text must be the existing one');
    }

    /**
     * C3 — exactly one clinic: the page renders as before.
     *
     * Reached guard: SystemClinicResolver::resolve() returns the single clinic, so
     * activeClinicians() does not throw and the normal queue markup is printed.
     * Fails without: the single-clinic path being unchanged (MARKER missing, or the
     * notice shown for a single-clinic install).
     */
    public function testSingleClinicRendersQueuePageWithoutNotice(): void
    {
        $clinicA = $this->createClinic('qcc3-single');
        self::assertSame(1, $this->clinicCount(), 'precondition: exactly one clinic exists');
        $name = 'QCC3 Clinician Single';
        $this->insertClinician($clinicA, $name);

        $secretaryId = $this->makeStaff('qcc3_sec_single', $clinicA, true);
        wp_set_current_user($secretaryId);

        $html = $this->renderPage();

        self::assertStringContainsString(self::MARKER, $html, 'single-clinic install must render the queue page');
        self::assertStringContainsString($name, $html, 'active clinician list must still be rendered');
        self::assertStringNotContainsString('data-cpms-clinic-scope=', $html, 'no refusal or chooser marker must be shown');
    }

    private function renderPage(): string
    {
        ob_start();
        try {
            SecretaryQueuePage::render();
        } finally {
            $out = (string) ob_get_clean();
        }

        return $out;
    }

    /**
     * The canonical queue reader is cpms_secretary: the scoped QUEUE_READ check
     * honors the membership role preset only, not a WordPress-global grant.
     * A manager without QUEUE_READ stays on the plain 403 refusal path.
     */
    private function makeStaff(string $login, int $clinicId, bool $withQueueRead): int
    {
        $userId = (int) wp_create_user($login, 'StrongPass123', $login . '@test.local');
        self::assertGreaterThan(0, $userId, "user {$login} must be created");
        if ($withQueueRead) {
            wp_update_user(['ID' => $userId, 'role' => RolesAndCapabilities::ROLE_SECRETARY]);
            cpms_test_seed_membership($userId, $clinicId, RolesAndCapabilities::ROLE_SECRETARY);
        } else {
            wp_update_user(['ID' => $userId, 'role' => RolesAndCapabilities::ROLE_MANAGER]);
            cpms_test_seed_membership($userId, $clinicId, RolesAndCapabilities::ROLE_MANAGER);
        }

        return $userId;
    }

    /**
     * Start each cell with an empty clinic table, because SystemClinicResolver counts each
     * clinic row. The deletion is DML inside this test's transaction; it is assumed to be
     * rolled back in tearDown(). Foreign key checks are switched off for this session only,
     * the same way BackupZeroClinicAndEnumerationFailureTest clears clinics.
     */
    private function isolateClinics(): void
    {
        global $wpdb;

        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
        $wpdb->query('DELETE FROM ' . App::db()->table('cpms_clinics')); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');

        self::assertSame(0, $this->clinicCount(), 'precondition: no clinic rows left by other tests');
    }

    private function clinicCount(): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinics'));
    }

    private function createClinic(string $slugPrefix, ?string $label = null): int
    {
        global $wpdb;

        $organizationId = (int) $wpdb->get_var(
            'SELECT id FROM ' . $wpdb->prefix . 'cpms_organizations ORDER BY id ASC LIMIT 1' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        self::assertGreaterThan(0, $organizationId, 'an active organization fixture must exist');

        $slug = $slugPrefix . '-' . bin2hex(random_bytes(4));
        $now  = App::db()->nowUtcSql();
        $label = $label ?? ('QCC3 ' . $slug);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $organizationId,
                $label,
                $slug,
                'UTC',
                $now,
                $now
            )
        );

        $clinicId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $clinicId, 'dynamic Clinic fixture must be persisted');

        return $clinicId;
    }

    private function insertClinician(int $clinicId, string $name): void
    {
        global $wpdb;

        $now = App::db()->nowUtcSql();
        $wpdb->insert(
            $wpdb->prefix . 'cpms_clinicians',
            ['clinic_id' => $clinicId, 'full_name' => $name, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]
        );
        self::assertGreaterThan(0, (int) $wpdb->insert_id, 'clinician fixture must be persisted');
    }

    private function insertPatient(int $clinicId): void
    {
        global $wpdb;

        $now = App::db()->nowUtcSql();
        $wpdb->insert(
            $wpdb->prefix . 'cpms_patients',
            [
                'clinic_id'  => $clinicId,
                'mrn'        => 'MR-QCC3-A',
                'first_name' => 'QCC3',
                'last_name'  => 'Patient',
                'mobile'     => '09121234567',
                'status'     => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
        self::assertGreaterThan(0, (int) $wpdb->insert_id, 'patient fixture must be persisted');
    }
}
