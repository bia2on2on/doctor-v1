<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Clinical\ClinicalException;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

final class ClinicActiveScopeWriteTest extends WP_UnitTestCase
{
    private int $clinicA = 0;
    private int $clinicB = 0;
    private int $doctorBoth = 0;
    private int $doctorA = 0;
    private int $clinicianA = 0;
    private int $clinicianB = 0;
    private int $patientA = 0;
    private int $patientB = 0;
    private int $visitA = 0;
    private int $visitB = 0;
    private int $visitMissing = 0;
    private int $organizationId = 0;
    private array $fixtureUsers = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        $this->organizationId = $this->insertOrganization();
        $this->clinicA = $this->insertClinic($this->organizationId, 'scope-a');
        $this->clinicB = $this->insertClinic($this->organizationId, 'scope-b');
        $locA = $this->insertLocation($this->clinicA);
        $locB = $this->insertLocation($this->clinicB);

        $this->doctorBoth = $this->makeUser('scope_both', RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($this->doctorBoth, $this->clinicA, 'cpms_doctor');
        cpms_test_seed_membership($this->doctorBoth, $this->clinicB, 'cpms_doctor');
        $this->doctorA = $this->makeUser('scope_only_a', RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($this->doctorA, $this->clinicA, 'cpms_doctor');
        $forbidden = $this->makeUser('scope_forbidden', RolesAndCapabilities::ROLE_ACCOUNTANT);
        cpms_test_seed_membership($forbidden, $this->clinicA, RolesAndCapabilities::ROLE_ACCOUNTANT);
        $this->fixtureUsers = [$this->doctorBoth, $this->doctorA, $forbidden];

        $this->clinicianA = $this->insertClinician($this->clinicA, $this->doctorA, 'Scope Doctor A Only');
        $this->clinicianB = $this->insertClinician($this->clinicB, $this->doctorBoth, 'Scope Doctor B');
        $this->fixtures = compact('forbidden', 'locA', 'locB');

        $this->patientA = $this->insertPatient($this->clinicA, 'scope-a');
        $this->patientB = $this->insertPatient($this->clinicB, 'scope-b');
        $this->visitA = $this->insertVisit($this->clinicA, $locA, $this->clinicianA, $this->patientA);
        $this->visitB = $this->insertVisit($this->clinicB, $locB, $this->clinicianB, $this->patientB);
        $this->visitMissing = $this->nextMissingVisitId();
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicA));
    }

    protected function tearDown(): void
    {
        App::replaceExplicitScope(null);
        App::resetScope();
        $this->purgeFixtures();
        parent::tearDown();
    }

    /** Reached guard: active clinic check after Visit lookup. Fails without: T2 inserts the B recommendation. */
    public function testT2RecommendationFromForeignVisitMatchesMissingVisit(): void
    {
        $missing = $this->exceptionFor(fn () => App::clinicalService()->addRecommendations($this->doctorBoth, $this->visitMissing, ['items' => [['type' => 'rest', 'text' => 'rest']]]));
        $foreign = $this->exceptionFor(fn () => App::clinicalService()->addRecommendations($this->doctorBoth, $this->visitB, ['items' => [['type' => 'rest', 'text' => 'rest']]]));
        $this->assertMissingParity($missing, $foreign);
        self::assertNull($this->rowForVisit('cpms_recommendations', $this->visitB));
    }

    /** Reached guard: active clinic check after Visit lookup. Fails without: T3 inserts the B follow-up. */
    public function testT3FollowUpFromForeignVisitMatchesMissingVisit(): void
    {
        $missing = $this->exceptionFor(fn () => App::clinicalService()->addFollowUp($this->doctorBoth, $this->visitMissing, ['is_needed' => true, 'suggested_date' => '2026-12-20']));
        $foreign = $this->exceptionFor(fn () => App::clinicalService()->addFollowUp($this->doctorBoth, $this->visitB, ['is_needed' => true, 'suggested_date' => '2026-12-20']));
        $this->assertMissingParity($missing, $foreign);
        self::assertNull($this->rowForVisit('cpms_follow_ups', $this->visitB));
    }

    /** Reached guard: active clinic check before clinician ownership. Fails without: T4 inserts the B prescription. */
    public function testT4PrescriptionFromForeignVisitMatchesMissingVisit(): void
    {
        $missing = $this->exceptionFor(fn () => App::clinicalService()->createPrescription($this->doctorBoth, $this->visitMissing, ['items' => [$this->validDrug()]]));
        $foreign = $this->exceptionFor(fn () => App::clinicalService()->createPrescription($this->doctorBoth, $this->visitB, ['items' => [$this->validDrug()]]));
        $this->assertMissingParity($missing, $foreign);
        self::assertNull($this->rowForVisit('cpms_prescriptions', $this->visitB));
    }

    /** Reached guard: active clinic check. Fails without: this is a same-clinic control. */
    public function testSameClinicWritesSucceedInEachLane(): void
    {
        $recommendations = App::clinicalService()->addRecommendations($this->doctorA, $this->visitA, ['items' => [['type' => 'rest', 'text' => 'rest']]]);
        $followUp = App::clinicalService()->addFollowUp($this->doctorA, $this->visitA, ['is_needed' => true, 'suggested_date' => '2026-12-20']);
        $prescription = App::clinicalService()->createPrescription($this->doctorA, $this->visitA, ['items' => [$this->validDrug()]]);
        self::assertGreaterThan(0, (int) $recommendations['recommendations'][0]['id']);
        self::assertGreaterThan(0, (int) $followUp['id']);
        self::assertGreaterThan(0, (int) $prescription['id']);
    }

    /** Reached guard: active clinic check before ownership and capability checks. Fails without: a cross-clinic denial is absent. */
    public function testClinicAOnlyDoctorGetsMissingVisitParityForForeignVisit(): void
    {
        $ops = [
            fn (int $visit): mixed => App::clinicalService()->addRecommendations($this->doctorA, $visit, ['items' => [['type' => 'rest', 'text' => 'rest']]]),
            fn (int $visit): mixed => App::clinicalService()->addFollowUp($this->doctorA, $visit, ['is_needed' => true, 'suggested_date' => '2026-12-20']),
            fn (int $visit): mixed => App::clinicalService()->createPrescription($this->doctorA, $visit, ['items' => [$this->validDrug()]]),
        ];
        foreach ($ops as $op) {
            $this->assertMissingParity($this->exceptionFor(fn () => $op($this->visitMissing)), $this->exceptionFor(fn () => $op($this->visitB)));
        }
    }

    /** Reached guard: role gate. Fails without: forbidden user may proceed past role enforcement. */
    public function testForbiddenRoleRemainsPermissionDenied(): void
    {
        $actor = (int) $this->fixtures['forbidden'];
        $ops = [
            fn (): mixed => App::clinicalService()->addRecommendations($actor, $this->visitA, ['items' => [['type' => 'rest', 'text' => 'rest']]]),
            fn (): mixed => App::clinicalService()->addFollowUp($actor, $this->visitA, ['is_needed' => true, 'suggested_date' => '2026-12-20']),
            fn (): mixed => App::clinicalService()->createPrescription($actor, $this->visitA, ['items' => [$this->validDrug()]]),
        ];
        foreach ($ops as $op) {
            $error = $this->exceptionFor($op);
            self::assertInstanceOf(ClinicalException::class, $error);
            self::assertSame(403, $error->httpStatus);
            self::assertSame('CLINIC_PERMISSION_DENIED', $error->errorCode);
        }
    }

    private function exceptionFor(callable $operation): ?ClinicalException
    {
        try {
            $operation();
        } catch (ClinicalException $error) {
            return $error;
        }
        return null;
    }

    private function assertMissingParity(?ClinicalException $missing, ?ClinicalException $foreign): void
    {
        self::assertInstanceOf(ClinicalException::class, $missing);
        self::assertInstanceOf(ClinicalException::class, $foreign);
        self::assertSame(404, $missing->httpStatus);
        self::assertSame($missing->httpStatus, $foreign->httpStatus);
        self::assertSame($missing->errorCode, $foreign->errorCode);
        self::assertSame($missing->getMessage(), $foreign->getMessage());
        self::assertSame($missing->data, $foreign->data);
    }

    private function insertOrganization(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $key = bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_organizations', ['name' => 'Scope ' . $key, 'slug' => 'scope-' . $key, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function insertClinic(int $org, string $tag): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $slug = $tag . '-' . bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_clinics', ['organization_id' => $org, 'name' => $tag, 'slug' => $slug, 'timezone' => 'Asia/Tehran', 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(1, $id);
        return $id;
    }

    private function insertLocation(int $clinic): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $slug = 'loc-' . bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_locations', ['clinic_id' => $clinic, 'name' => $slug, 'slug' => $slug, 'timezone' => 'Asia/Tehran', 'is_primary' => 1, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function makeUser(string $login, string $role): int
    {
        $suffix = bin2hex(random_bytes(4));
        $id = wp_create_user($login . $suffix, 'pass-12345', $login . $suffix . '@test.local');
        self::assertIsInt($id);
        get_userdata($id)->set_role($role);
        return (int) $id;
    }

    private function insertClinician(int $clinic, int $user, string $name): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_clinicians', ['clinic_id' => $clinic, 'full_name' => $name, 'wp_user_id' => $user, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function insertPatient(int $clinic, string $tag): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $key = bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_patients', ['clinic_id' => $clinic, 'mrn' => 'MR-' . $tag . '-' . $key, 'first_name' => 'Test', 'last_name' => $key, 'mobile' => '0912' . (string) random_int(100000000, 999999999), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function insertVisit(int $clinic, int $location, int $clinician, int $patient): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_visits', ['clinic_id' => $clinic, 'location_id' => $location, 'clinician_id' => $clinician, 'patient_id' => $patient, 'source' => 'walk_in', 'status' => 'in_consultation', 'visit_date' => gmdate('Y-m-d'), 'check_in_at' => $now, 'waiting_since' => $now, 'active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        return $id;
    }

    private function nextMissingVisitId(): int
    {
        $id = (int) App::db()->fetchValue('SELECT COALESCE(MAX(id), 0) + 10000 FROM ' . App::db()->table('cpms_visits'));
        while (App::db()->fetchRow('SELECT id FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$id]) !== null) {
            ++$id;
        }
        return $id;
    }

    private function rowForVisit(string $table, int $visit): ?array
    {
        return App::db()->fetchRow('SELECT id FROM ' . App::db()->table($table) . ' WHERE visit_id = %d LIMIT 1', [$visit]);
    }

    private function purgeFixtures(): void
    {
        global $wpdb;
        $a = $this->clinicA;
        $b = $this->clinicB;
        if ($a <= 0 || $b <= 0) {
            return;
        }
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_prescription_items WHERE prescription_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_prescriptions WHERE clinic_id IN (%d, %d))', $a, $b));
        foreach (['cpms_recommendations', 'cpms_follow_ups', 'cpms_audit_logs'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE clinic_id IN (%d, %d)', $a, $b));
        }
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_visit_status_history WHERE visit_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_visits WHERE clinic_id IN (%d, %d))', $a, $b));
        foreach (['cpms_visits', 'cpms_prescriptions', 'cpms_clinicians', 'cpms_patients', 'cpms_locations'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE clinic_id IN (%d, %d)', $a, $b));
        }
        foreach (['cpms_membership_capabilities', 'cpms_membership_locations'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE membership_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinic_memberships WHERE clinic_id IN (%d, %d))', $a, $b));
        }
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_clinic_memberships WHERE clinic_id IN (%d, %d)', $a, $b));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id IN (%d, %d)', $a, $b));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_organizations WHERE id = %d', $this->organizationId));
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
        foreach ($this->fixtureUsers as $userId) {
            wp_delete_user($userId);
        }
    }

    private function validDrug(): array
    {
        return ['generic_name' => 'Amoxicillin', 'brand_name' => null, 'strength' => '500mg', 'form' => 'capsule', 'dose' => '1 capsule', 'frequency' => 'twice daily', 'route' => 'oral', 'duration_days' => 7, 'instructions' => 'with food'];
    }
}
