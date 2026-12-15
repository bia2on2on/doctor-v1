<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * Clinic selector rules for patient create (R1/R2): the request selector is
 * re-verified against the actor's active membership and scoped PATIENT_CREATE
 * capability per call; a single membership binds automatically, a foreign
 * selector is refused, and no patient row is written per refusal.
 */
final class PatientCreateClinicChoiceTest extends WP_UnitTestCase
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
        wp_set_current_user(0);
        App::resetScope();
        parent::tearDown();
    }

    /**
     * A selector naming a clinic without an active membership is refused and
     * nothing is persisted.
     */
    public function testForeignClinicIdIsRefusedAndNothingIsCreated(): void
    {
        $clinicA = $this->createClinic('pcca-a');
        $clinicB = $this->createClinic('pcca-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $secretaryId = $this->makeSecretary('pcca_sec_a', [$clinicA]);
        wp_set_current_user($secretaryId);

        $result = PatientAdminPage::createPatient([
            'first_name' => 'کنترل',
            'last_name' => 'خارجی',
            'mobile' => '09121112341',
            'national_id' => '1234567891',
            'birth_date' => '1990-05-10',
            'gender' => 'female',
            'clinic_id' => $clinicB,
        ], $secretaryId);

        self::assertNotSame('', $result['error'], 'foreign selector must be refused');
        self::assertSame(0, $result['id']);
        self::assertSame(0, $this->patientCountInClinic($clinicA), 'own clinic must stay empty');
        self::assertSame(0, $this->patientCountInClinic($clinicB), 'other clinic must stay empty');
    }

    /**
     * Two memberships and no selector: refused, nothing is persisted.
     */
    public function testTwoMembershipsWithoutClinicIdAreRefusedAndNothingIsCreated(): void
    {
        $clinicA = $this->createClinic('pcca-multi-a');
        $clinicB = $this->createClinic('pcca-multi-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $secretaryId = $this->makeSecretary('pcca_sec_multi', [$clinicA, $clinicB]);
        wp_set_current_user($secretaryId);

        $result = PatientAdminPage::createPatient([
            'first_name' => 'کنترل',
            'last_name' => 'انتخابی',
            'mobile' => '09121112342',
            'national_id' => '0012345679',
            'birth_date' => '1990-05-10',
            'gender' => 'female',
        ], $secretaryId);

        self::assertNotSame('', $result['error'], 'missing selector must be refused');
        self::assertSame(0, $result['id']);
        self::assertSame(0, $this->patientCountInClinic($clinicA), 'own clinic A must stay empty');
        self::assertSame(0, $this->patientCountInClinic($clinicB), 'own clinic B must stay empty');
    }

    /**
     * Two memberships and a selector for one of them: created in that clinic.
     */
    public function testClinicIdOfOwnClinicIsAccepted(): void
    {
        $clinicA = $this->createClinic('pcca-own-a');
        $clinicB = $this->createClinic('pcca-own-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $secretaryId = $this->makeSecretary('pcca_sec_own', [$clinicA, $clinicB]);
        wp_set_current_user($secretaryId);

        $result = PatientAdminPage::createPatient([
            'first_name' => 'کنترل',
            'last_name' => 'خودی',
            'mobile' => '09121112343',
            'national_id' => '1234567891',
            'birth_date' => '1990-05-10',
            'gender' => 'female',
            'clinic_id' => $clinicB,
        ], $secretaryId);

        self::assertSame('', $result['error'], $result['error']);
        self::assertGreaterThan(0, $result['id']);
        self::assertSame($clinicB, $this->clinicIdOfPatient((int) $result['id']), 'patient must belong to the selected clinic');
        self::assertSame(0, $this->patientCountInClinic($clinicA), 'unselected clinic must stay empty');
    }

    /**
     * One membership and no selector: bound to that clinic automatically.
     */
    public function testSingleMembershipWithoutClinicIdIsAccepted(): void
    {
        $this->createClinic('pcca-single-a');
        $clinicB = $this->createClinic('pcca-single-b');
        self::assertSame(2, $this->clinicCount(), 'precondition: two clinics exist');

        $secretaryId = $this->makeSecretary('pcca_sec_single', [$clinicB]);
        wp_set_current_user($secretaryId);

        $result = PatientAdminPage::createPatient([
            'first_name' => 'کنترل',
            'last_name' => 'تنها',
            'mobile' => '09121112344',
            'national_id' => '0012345679',
            'birth_date' => '1990-05-10',
            'gender' => 'female',
        ], $secretaryId);

        self::assertSame('', $result['error'], $result['error']);
        self::assertGreaterThan(0, $result['id']);
        self::assertSame($clinicB, $this->clinicIdOfPatient((int) $result['id']), 'patient must belong to the single membership clinic');
    }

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
                'PCCA ' . $slug,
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

    /**
     * @param list<int> $clinicIds
     */
    private function makeSecretary(string $login, array $clinicIds): int
    {
        $userId = (int) wp_create_user($login, 'StrongPass123', $login . '@test.local');
        self::assertGreaterThan(0, $userId, "user {$login} must be created");
        wp_update_user(['ID' => $userId, 'role' => RolesAndCapabilities::ROLE_SECRETARY]);
        foreach ($clinicIds as $clinicId) {
            cpms_test_seed_membership($userId, $clinicId, RolesAndCapabilities::ROLE_SECRETARY);
        }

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
