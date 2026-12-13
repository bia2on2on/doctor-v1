<?php
/**
 * D2 — a successful clinical create must be reported as success in the doctor
 * visit page, and a failing one must still be reported as an error.
 *
 * The shared clinical create routes answer 200 per docs/api/api-contract.md
 * (E8/E10/E12/E13 and E16 `/files`); the Doctor Portal and handwriting routes
 * answer 201. The page therefore accepts the 2xx range and keeps 4xx/5xx as errors.
 */
declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_UnitTestCase;

final class DoctorCreateActionStatusContractTest extends WP_UnitTestCase
{
    private int $clinic = 0;
    private int $clinician = 0;
    private int $patient = 0;
    private int $doctor = 0;
    private int $visit = 0;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        App::resetScope();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::settings()->set('clinical.require_chief_complaint', true);

        // A dedicated Clinic + Location, so the doctor's single active Location is
        // this one and nothing from the seeded installation narrows the scope.
        $this->clinic = $this->insertClinic();
        $location = $this->insertLocation($this->clinic);
        \ClinicCore\Settings\Settings::flushCache();

        $this->doctor = (int) wp_create_user('d2_doctor_' . bin2hex(random_bytes(3)), 'test-password-123', 'd2-doctor@test.local');
        get_userdata($this->doctor)->set_role('cpms_doctor');
        cpms_test_seed_membership($this->doctor, $this->clinic, 'cpms_doctor');

        $db = App::db();
        $now = $db->nowUtcSql();
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_clinicians', [
            'clinic_id' => $this->clinic, 'full_name' => 'D2 Doctor', 'is_active' => 1,
            'wp_user_id' => $this->doctor, 'created_at' => $now, 'updated_at' => $now,
        ]));
        $this->clinician = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id' => $this->clinic, 'mrn' => 'D2-' . bin2hex(random_bytes(4)),
            'first_name' => 'D2', 'last_name' => 'Patient', 'mobile' => '09' . random_int(1000000000, 9999999999),
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]));
        $this->patient = (int) $wpdb->insert_id;
        $date = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_visits', [
            'clinic_id' => $this->clinic, 'location_id' => $location, 'clinician_id' => $this->clinician,
            'patient_id' => $this->patient, 'source' => 'walk_in', 'status' => 'in_consultation',
            'visit_date' => $date, 'check_in_at' => $now, 'active' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]));
        $this->visit = (int) $wpdb->insert_id;
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        App::resetScope();
        parent::tearDown();
    }

    /** The note create route answers 200 — the status the page must treat as success. */
    public function testClinicalNoteCreateAnswersTheDocumentedStatus(): void
    {
        wp_set_current_user($this->doctor);
        $request = new WP_REST_Request('POST', '/clinic/v1/visits/' . $this->visit . '/notes');
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinic);
        $request->set_param('category', 'chief_complaint');
        $request->set_param('visibility', 'patient_visible');
        $request->set_param('content_text', 'D2 chief complaint');

        $response = rest_do_request($request);
        self::assertSame(200, $response->get_status(), 'E8 create answers the contract status, not 201');
    }

    /**
     * The page's success decision accepts the contract's 200 and the portal's 201,
     * and rejects 4xx/5xx. The predicate is read from the shipped page source so the
     * test stays tied to the file the browser runs.
     */
    public function testPageTreatsBothDocumentedSuccessStatusesAsSuccess(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/DoctorDashboardPage.php');

        self::assertStringContainsString('function created(resp)', $source, 'the page owns one success decision');
        self::assertMatchesRegularExpression(
            '/function created\(resp\) \{\s*return !!resp && resp\.status >= 200 && resp\.status < 300;\s*\}/',
            $source,
            'both 200 and 201 are success'
        );

        // Each create action now asks that one decision instead of demanding 201.
        self::assertStringNotContainsString("if (r.status !== 201) { notice(errMessage(r), 'error'); return; }", $source);

        // Reads keep their exact status expectations.
        self::assertStringContainsString("if (r.status !== 200) { throw new Error(errMessage(r)); }", $source);
    }

    private function insertOrganization(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_organizations', [
            'name'       => 'D2 org ' . bin2hex(random_bytes(3)),
            'slug'       => 'd2-org-' . bin2hex(random_bytes(4)),
            'status'     => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return (int) $wpdb->insert_id;
    }

    private function insertClinic(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_clinics', [
            'organization_id' => $this->insertOrganization(),
            'name'            => 'D2 Clinic',
            'slug'            => 'd2-clinic-' . bin2hex(random_bytes(4)),
            'timezone'        => 'Asia/Tehran',
            'created_at'      => $now,
            'updated_at'      => $now,
        ]));

        return (int) $wpdb->insert_id;
    }

    private function insertLocation(int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_locations', [
            'clinic_id'  => $clinicId,
            'name'       => 'D2 Location',
            'slug'       => 'd2-location-' . bin2hex(random_bytes(4)),
            'timezone'   => 'Asia/Tehran',
            'is_primary' => 1,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return (int) $wpdb->insert_id;
    }
}
