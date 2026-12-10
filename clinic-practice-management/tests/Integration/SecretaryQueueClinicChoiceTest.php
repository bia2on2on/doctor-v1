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
 * With two clinics and no explicit clinic, App::scope() throws ScopeRequiredException.
 * The page must catch it locally and show a clinic-choice notice instead, without
 * rendering queue rows, clinician names or patient data. The existing capability
 * refusal (wp_die 403) must still run first. A single-clinic install must render as before.
 *
 * MARKER (single-clinic output only): '<h1 class="cpms-q-title">' from render().
 */
final class SecretaryQueueClinicChoiceTest extends WP_UnitTestCase
{
    private const MARKER = '<h1 class="cpms-q-title">';

    private const CHOICE_MESSAGE = 'در این نصب بیش از یک مطب وجود دارد. برای دیدن صف، ابتدا باید مطب مشخص شود.';

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        $this->isolateClinics();
        App::resetScope();
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        App::resetScope();
        wp_set_current_user(0);
        parent::tearDown();
    }

    /**
     * C1 — two clinics, manager membership on clinic A, queue-read capability.
     *
     * Reached guard: render() → activeClinicians() → App::scope() → SystemClinicResolver::resolve()
     * throws ScopeRequiredException because the install has two clinics.
     * Fails without: the try/catch in render(); the exception would escape and the
     * page would show no notice (and the queue markup would be missing).
     */
    public function testTwoClinicsShowChoiceNoticeWithoutQueueData(): void
    {
        $clinicA = $this->createClinic('qcc3-a');
        $clinicB = $this->createClinic('qcc3-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: exactly two clinics exist');

        $nameA = 'QCC3 Clinician Alpha';
        $nameB = 'QCC3 Clinician Bravo';
        $this->insertClinician($clinicA, $nameA);
        $this->insertClinician($clinicB, $nameB);
        $this->insertPatient($clinicA);

        $managerId = $this->makeManager('qcc3_manager_a', $clinicA, true);
        wp_set_current_user($managerId);
        self::assertTrue(current_user_can(RolesAndCapabilities::QUEUE_READ), 'precondition: queue-read capability');

        $thrown = null;
        $html   = null;
        try {
            $html = $this->renderPage();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        self::assertNull($thrown, 'two clinics must not leak ScopeRequiredException: ' . ($thrown ? $thrown->getMessage() : ''));
        self::assertIsString($html);
        self::assertStringContainsString(self::CHOICE_MESSAGE, $html, 'the clinic-choice notice must be shown');
        self::assertStringNotContainsString(self::MARKER, $html, 'the queue markup must not be rendered');
        self::assertStringNotContainsString($nameA, $html, 'clinician of clinic A must not be rendered');
        self::assertStringNotContainsString($nameB, $html, 'clinician of clinic B must not be rendered');
        self::assertStringNotContainsString('QCC3 Patient', $html, 'patient name must not be rendered');
        self::assertStringNotContainsString('MR-QCC3-A', $html, 'patient MRN must not be rendered');
        self::assertStringNotContainsString('wp-die-message', $html);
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

        $managerId = $this->makeManager('qcc3_manager_noqueue', $clinicA, false);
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
        self::assertStringNotContainsString(self::CHOICE_MESSAGE, $refusal->getMessage(), 'the clinic-choice notice must be absent');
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

        $managerId = $this->makeManager('qcc3_manager_single', $clinicA, true);
        wp_set_current_user($managerId);

        $html = $this->renderPage();

        self::assertStringContainsString(self::MARKER, $html, 'single-clinic install must render the queue page');
        self::assertStringContainsString($name, $html, 'active clinician list must still be rendered');
        self::assertStringNotContainsString(self::CHOICE_MESSAGE, $html, 'the clinic-choice notice must be absent');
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

    private function makeManager(string $login, int $clinicId, bool $grantQueueRead): int
    {
        $userId = (int) wp_create_user($login, 'StrongPass123', $login . '@test.local');
        self::assertGreaterThan(0, $userId, "user {$login} must be created");
        wp_update_user(['ID' => $userId, 'role' => RolesAndCapabilities::ROLE_MANAGER]);
        cpms_test_seed_membership($userId, $clinicId, RolesAndCapabilities::ROLE_MANAGER);

        if ($grantQueueRead) {
            // The manager role does not carry the queue-read capability by default.
            $user = new \WP_User($userId);
            $user->add_cap(RolesAndCapabilities::QUEUE_READ);
        }

        return $userId;
    }

    /**
     * Start each cell with an empty clinic table, because SystemClinicResolver counts every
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

    private function createClinic(string $slugPrefix): int
    {
        global $wpdb;

        $organizationId = (int) $wpdb->get_var(
            'SELECT id FROM ' . $wpdb->prefix . 'cpms_organizations ORDER BY id ASC LIMIT 1' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        self::assertGreaterThan(0, $organizationId, 'an active organization fixture must exist');

        $slug = $slugPrefix . '-' . bin2hex(random_bytes(4));
        $now  = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $organizationId,
                'QCC3 ' . $slug,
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
