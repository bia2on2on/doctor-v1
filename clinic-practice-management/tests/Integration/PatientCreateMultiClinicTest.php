<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * Patient create through the browser form entry point.
 *
 * PatientAdminPage::createPatient() is the PHP method behind the submitted
 * add-patient form. Cell one installs one clinic. Cell two installs two clinics
 * and grants the secretary a membership in a single one of them; expected
 * behaviour: the patient is stored in the secretary clinic, not in the other
 * one, and no ScopeRequiredException escapes the entry point.
 */
final class PatientCreateMultiClinicTest extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        $this->resetClinics();
        App::resetScope();
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        App::resetScope();
        wp_set_current_user(0);
        parent::tearDown();
    }

    public function testSingleClinicSecretaryCreatesPatientInThatClinic(): void
    {
        $clinicId = $this->createClinic('pcmt-single');
        self::assertSame(1, $this->clinicCount(), 'precondition: one clinic exists');

        $secretaryId = $this->makeSecretary('pcmt_sec_single', $clinicId);
        wp_set_current_user($secretaryId);

        $result = PatientAdminPage::createPatient([
            'first_name' => 'کنترل',
            'last_name' => 'هارنس',
            'mobile' => '09121112223',
            'national_id' => '1234567891',
            'birth_date' => '1990-05-10',
            'gender' => 'female',
        ], $secretaryId);

        self::assertSame('', $result['error'], 'single-clinic install: patient create must succeed');
        self::assertGreaterThan(0, $result['id']);
        self::assertSame($clinicId, $this->clinicIdOfPatient((int) $result['id']), 'patient must belong to the single clinic');
    }

    public function testTwoClinicsSecretaryCreatesPatientInOwnClinic(): void
    {
        $clinicA = $this->createClinic('pcmt-a');
        $clinicB = $this->createClinic('pcmt-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $secretaryId = $this->makeSecretary('pcmt_sec_two', $clinicA);
        wp_set_current_user($secretaryId);

        $result = PatientAdminPage::createPatient([
            'first_name' => 'کنترل',
            'last_name' => 'شعبه',
            'mobile' => '09121112224',
            'national_id' => '0012345679',
            'birth_date' => '1990-05-10',
            'gender' => 'female',
        ], $secretaryId);

        self::assertSame('', $result['error'], 'two-clinic install: patient create must succeed in the membership clinic');
        self::assertGreaterThan(0, $result['id']);
        self::assertSame($clinicA, $this->clinicIdOfPatient((int) $result['id']), 'patient must belong to the secretary clinic');
        self::assertSame(0, $this->patientCountInClinic($clinicB), 'no patient row may exist in the other clinic');
    }

    /**
     * Remove clinic rows so each cell starts from an empty clinic table; the
     * resolver counts clinic rows. Deletion is DML inside the test transaction,
     * the same way the queue clinic choice test clears clinics.
     */
    private function resetClinics(): void
    {
        global $wpdb;

        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
        $wpdb->query('DELETE FROM ' . App::db()->table('cpms_clinics')); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');

        self::assertSame(0, $this->clinicCount(), 'precondition: clinic table reset');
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
        self::assertGreaterThan(0, $organizationId, 'an organization fixture must exist');

        $slug = $slugPrefix . '-' . bin2hex(random_bytes(4));
        $now  = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $organizationId,
                'PCMT ' . $slug,
                $slug,
                'UTC',
                $now,
                $now
            )
        );

        $clinicId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $clinicId, 'clinic fixture must be persisted');

        return $clinicId;
    }

    private function makeSecretary(string $login, int $clinicId): int
    {
        $userId = (int) wp_create_user($login, 'StrongPass123', $login . '@test.local');
        self::assertGreaterThan(0, $userId, "user {$login} must be created");
        wp_update_user(['ID' => $userId, 'role' => RolesAndCapabilities::ROLE_SECRETARY]);
        cpms_test_seed_membership($userId, $clinicId, RolesAndCapabilities::ROLE_SECRETARY);

        return $userId;
    }

    private function clinicIdOfPatient(int $patientId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT clinic_id FROM ' . App::db()->table('cpms_patients') . ' WHERE id = %d',
            [$patientId]
        );
    }

    private function patientCountInClinic(int $clinicId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_patients') . ' WHERE clinic_id = %d',
            [$clinicId]
        );
    }
}
