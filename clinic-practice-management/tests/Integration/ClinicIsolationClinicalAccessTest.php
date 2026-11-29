<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Clinic isolation integration tests for clinical REST routes (G1-G6):
 *  - G1: Doctor Portal routes taking visit/page IDs (DoctorPortalController)
 *  - G2: Prescriptions create/finalize/read on another clinic's visit
 *  - G3: Recommendations and follow-ups on another clinic's visit
 *  - G4: Visit complete and reopen on another clinic's visit
 *  - G5: Handwriting page-add POST on another clinic's document/visit
 *  - G6: Patient-portal visit detail with another patient's or another clinic's visit ID
 */
final class ClinicIsolationClinicalAccessTest extends WP_UnitTestCase
{
    private const NS = '/clinic/v1';

    private int $organization_id = 0;

    private int $clinic_a = 0;

    private int $clinic_b = 0;

    private int $loc_a = 0;

    private int $loc_b = 0;

    private int $doctor_a = 0;

    private int $doctor_b = 0;

    private int $clinician_a = 0;

    private int $clinician_b = 0;

    /** @var list<int> */
    private array $created_user_ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
        PatientTwoProofTestHelper::reset();

        $this->organization_id = $this->createOrganization();
        $this->clinic_a        = $this->createClinic($this->organization_id, 'clinical-a');
        $this->clinic_b        = $this->createClinic($this->organization_id, 'clinical-b');
        $this->loc_a           = $this->insertLocation($this->clinic_a, 'loc-a');
        $this->loc_b           = $this->insertLocation($this->clinic_b, 'loc-b');

        $this->doctor_a    = $this->makeUser('iso_clin_doc_a', RolesAndCapabilities::ROLE_DOCTOR);
        $this->doctor_b    = $this->makeUser('iso_clin_doc_b', RolesAndCapabilities::ROLE_DOCTOR);
        $mem_a             = cpms_test_seed_membership($this->doctor_a, $this->clinic_a, RolesAndCapabilities::ROLE_DOCTOR);
        $mem_b             = cpms_test_seed_membership($this->doctor_b, $this->clinic_b, RolesAndCapabilities::ROLE_DOCTOR);
        self::assertGreaterThan(0, $mem_a);
        self::assertGreaterThan(0, $mem_b);

        $this->clinician_a = $this->insertClinician($this->clinic_a, $this->doctor_a, 'Doctor A');
        $this->clinician_b = $this->insertClinician($this->clinic_b, $this->doctor_b, 'Doctor B');
        App::membership_service()->assign_clinician_locations($this->clinician_a, [$this->loc_a], $this->loc_a);
        App::membership_service()->assign_clinician_locations($this->clinician_b, [$this->loc_b], $this->loc_b);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        PatientTwoProofTestHelper::reset();
        ScopeContext::clear();
        App::resetScope();
        \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        \ClinicCore\Settings\Settings::flushCache();
        $this->purgeOrganizationRows();
        foreach ($this->created_user_ids as $user_id) {
            if ($user_id > 0) {
                wp_delete_user($user_id);
            }
        }
        $this->created_user_ids = [];
        parent::tearDown();
    }

    // ================= G1: Doctor Portal visit & page routes =================

    public function testG1DoctorPortalVisitAndPageRoutesSucceedForClinicADoctor(): void
    {
        $patient_a   = $this->insertPatient($this->clinic_a, 'G1Own');
        $prior_visit = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'consultation_completed', 0);
        $visit_a     = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'in_consultation', 1);

        $history_marker = 'G1_HIST_OWN_' . bin2hex(random_bytes(5));
        $record_marker  = 'G1_REC_OWN_' . bin2hex(random_bytes(5));
        $page_marker    = 'G1_PAGE_OWN_' . bin2hex(random_bytes(5));

        $this->insertClinicalNote($this->clinic_a, $prior_visit, $patient_a, $this->clinician_a, $this->doctor_a, 'diagnosis', 'patient_visible', $history_marker);
        $this->insertClinicalNote($this->clinic_a, $visit_a, $patient_a, $this->clinician_a, $this->doctor_a, 'chief_complaint', 'patient_visible', $record_marker);
        $hw = $this->insertHandwritingDocAndPage($this->clinic_a, $visit_a, $patient_a, $this->clinician_a, $page_marker);

        $rec_res = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_a . '/record', $this->clinic_a, $this->loc_a, [], $this->doctor_a);
        self::assertSame(200, $rec_res->get_status(), 'positive control: Clinic A doctor reads Doctor Portal visit record');
        self::assertStringContainsString($record_marker, (string) wp_json_encode($rec_res->get_data()));

        $hist_res = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_a . '/medical-history', $this->clinic_a, $this->loc_a, [], $this->doctor_a);
        self::assertSame(200, $hist_res->get_status(), 'positive control: Clinic A doctor reads Doctor Portal medical history');
        self::assertStringContainsString($history_marker, (string) wp_json_encode($hist_res->get_data()));

        $page_res = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_a . '/handwriting/pages/' . $hw['page_id'], $this->clinic_a, $this->loc_a, [], $this->doctor_a);
        self::assertSame(200, $page_res->get_status(), 'positive control: Clinic A doctor reads Doctor Portal handwriting page');
        self::assertStringContainsString($page_marker, (string) wp_json_encode($page_res->get_data()));
    }

    public function testG1DoctorPortalVisitAndPageRoutesDenyClinicBDoctor(): void
    {
        $patient_a = $this->insertPatient($this->clinic_a, 'G1Foreign');
        $visit_a   = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'in_consultation', 1);
        $patient_b = $this->insertPatient($this->clinic_b, 'G1ClinicB');
        $visit_b   = $this->insertVisit($this->clinic_b, $this->loc_b, $this->clinician_b, $patient_b, 'in_consultation', 1);

        $record_marker = 'G1_REC_SECRET_' . bin2hex(random_bytes(5));
        $page_marker   = 'G1_PAGE_SECRET_' . bin2hex(random_bytes(5));
        $this->insertClinicalNote($this->clinic_a, $visit_a, $patient_a, $this->clinician_a, $this->doctor_a, 'chief_complaint', 'patient_visible', $record_marker);
        $hw = $this->insertHandwritingDocAndPage($this->clinic_a, $visit_a, $patient_a, $this->clinician_a, $page_marker);

        // FIXTURE-EXISTENCE assertions before calls.
        $visit_before = $this->visitState($visit_a);
        self::assertNotEmpty($visit_before);
        self::assertSame($this->clinic_a, (int) $visit_before['clinic_id']);
        $page_before = $this->handwritingPageState($hw['page_id']);
        self::assertNotEmpty($page_before);
        self::assertSame($hw['document_id'], (int) $page_before['document_id']);
        $notes_before = $this->countRowsForVisit('cpms_clinical_notes', $this->clinic_a, $visit_a);
        self::assertSame(1, $notes_before);

        // Denial class (a): Doctor B is allowed on these routes in Clinic B, and perm_workspace()
        // passes for Clinic B / Location B, then workspace_authorize_visit() and workspace_handwriting()
        // reject foreign visit/document clinic_id with 404 CLINIC_NOT_FOUND. If the clinic/ownership check
        // in workspace_authorize_visit() / workspace_handwriting() were removed, Doctor B would receive 200
        // and Clinic A markers would leak in the JSON body.
        $rec_denied = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_a . '/record', $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $rec_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($rec_denied->get_data()['code'] ?? ''));
        self::assertStringNotContainsString($record_marker, (string) wp_json_encode($rec_denied->get_data()));

        $hist_denied = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_a . '/medical-history', $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $hist_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($hist_denied->get_data()['code'] ?? ''));
        self::assertStringNotContainsString($record_marker, (string) wp_json_encode($hist_denied->get_data()));

        $page_denied = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_a . '/handwriting/pages/' . $hw['page_id'], $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $page_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($page_denied->get_data()['code'] ?? ''));
        self::assertStringNotContainsString($page_marker, (string) wp_json_encode($page_denied->get_data()));

        // Cross-object mismatch: Doctor B supplies own Clinic B visit_b with Clinic A page_id.
        $cross_page_denied = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_b . '/handwriting/pages/' . $hw['page_id'], $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $cross_page_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($cross_page_denied->get_data()['code'] ?? ''));
        self::assertStringNotContainsString($page_marker, (string) wp_json_encode($cross_page_denied->get_data()));

        // UNCHANGED-ROWS assertions (selected columns: cpms_visits id/clinic_id/location_id/clinician_id/patient_id/status/active/consultation_completed_at, cpms_handwriting_pages id/document_id/page_index/version/stroke_count, and note count).
        self::assertSame($visit_before, $this->visitState($visit_a));
        self::assertSame($page_before, $this->handwritingPageState($hw['page_id']));
        self::assertSame($notes_before, $this->countRowsForVisit('cpms_clinical_notes', $this->clinic_a, $visit_a));
    }

    // ================= G2: Prescriptions create / finalize / read =================

    public function testG2PrescriptionsCreateAndReadSucceedForClinicADoctor(): void
    {
        $patient_a = $this->insertPatient($this->clinic_a, 'G2Own');
        $visit_a   = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'in_consultation', 1);

        $drug_portal = 'AmoxicillinG2Portal_' . bin2hex(random_bytes(3));
        $rx_payload  = [
            'items' => [
                [
                    'generic_name'  => $drug_portal,
                    'dose'          => '500mg',
                    'frequency'     => 'q8h',
                    'form'          => 'capsule',
                    'route'         => 'oral',
                    'duration_days' => 7,
                ],
            ],
            'is_patient_visible' => true,
        ];

        $create_portal = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a . '/prescriptions', $this->clinic_a, $this->loc_a, $rx_payload, $this->doctor_a);
        self::assertSame(200, $create_portal->get_status(), 'positive control: Clinic A doctor creates draft prescription via Doctor Portal');
        $rx_portal_id = (int) ($create_portal->get_data()['data']['id'] ?? 0);
        self::assertGreaterThan(0, $rx_portal_id);

        $finalize_portal = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/prescriptions/' . $rx_portal_id . '/finalize', $this->clinic_a, $this->loc_a, [], $this->doctor_a);
        self::assertSame(200, $finalize_portal->get_status(), 'positive control: Clinic A doctor finalizes prescription via Doctor Portal');

        $print_res = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_a . '/prescriptions/' . $rx_portal_id . '/print', $this->clinic_a, $this->loc_a, [], $this->doctor_a);
        self::assertSame(200, $print_res->get_status(), 'positive control: Clinic A doctor prints finalized prescription');
        self::assertStringContainsString($drug_portal, (string) wp_json_encode($print_res->get_data()));

        $drug_shared = 'CefiximeG2Shared_' . bin2hex(random_bytes(3));
        $create_shared = $this->dispatchDoctor(
            'POST',
            self::NS . '/visits/' . $visit_a . '/prescriptions',
            $this->clinic_a,
            $this->loc_a,
            [
                'items' => [
                    [
                        'generic_name'  => $drug_shared,
                        'dose'          => '400mg',
                        'frequency'     => 'daily',
                        'form'          => 'tablet',
                        'route'         => 'oral',
                        'duration_days' => 5,
                    ],
                ],
                'is_patient_visible' => true,
            ],
            $this->doctor_a
        );
        self::assertSame(200, $create_shared->get_status(), 'positive control: Clinic A doctor creates prescription via /visits/{id}/prescriptions');

        $record_res = $this->dispatchDoctor('GET', self::NS . '/visits/' . $visit_a . '/record', $this->clinic_a, $this->loc_a, [], $this->doctor_a);
        self::assertSame(200, $record_res->get_status(), 'positive control: Clinic A doctor reads visit record containing prescriptions');
        $record_json = (string) wp_json_encode($record_res->get_data());
        self::assertStringContainsString($drug_portal, $record_json);
        self::assertStringContainsString($drug_shared, $record_json);
    }

    public function testG2PrescriptionsCreateAndReadDenyClinicBDoctor(): void
    {
        $patient_a  = $this->insertPatient($this->clinic_a, 'G2Foreign');
        $visit_a    = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'in_consultation', 1);
        $drug_fin   = 'AtorvastatinG2Secret_' . bin2hex(random_bytes(3));
        $drug_draft = 'MetforminG2Draft_' . bin2hex(random_bytes(3));
        $rx_fin     = $this->insertPrescription($this->clinic_a, $visit_a, $patient_a, $this->clinician_a, $drug_fin, 'finalized');
        $rx_draft   = $this->insertPrescription($this->clinic_a, $visit_a, $patient_a, $this->clinician_a, $drug_draft, 'draft');

        // FIXTURE-EXISTENCE assertions before calls.
        $fin_before   = $this->prescriptionState($rx_fin);
        $draft_before = $this->prescriptionState($rx_draft);
        self::assertSame($this->clinic_a, (int) $fin_before['clinic_id']);
        self::assertSame('finalized', (string) $fin_before['status']);
        self::assertSame($this->clinic_a, (int) $draft_before['clinic_id']);
        self::assertSame('draft', (string) $draft_before['status']);
        $rx_count_before = $this->countRowsForVisit('cpms_prescriptions', $this->clinic_a, $visit_a);
        self::assertSame(2, $rx_count_before);

        $valid_body = [
            'items' => [
                [
                    'generic_name'  => 'CrossClinicDrug',
                    'dose'          => '250mg',
                    'frequency'     => 'q12h',
                    'form'          => 'tablet',
                    'route'         => 'oral',
                    'duration_days' => 5,
                ],
            ],
            'is_patient_visible' => true,
        ];

        // Denial class (a): Doctor B has RX_CREATE/RX_READ in Clinic B, so role/capability gates pass;
        // workspace_authorize_visit(), workspace_authorize_prescription(), assertVisitInActiveClinic(), and
        // authorizeScoped() reject Clinic A's visit/prescription with 404 CLINIC_NOT_FOUND. If those clinic/ownership
        // checks were removed, Doctor B could insert/finalize prescriptions on Clinic A's visit or read $drug_fin.
        $portal_create = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a . '/prescriptions', $this->clinic_b, $this->loc_b, $valid_body, $this->doctor_b);
        self::assertSame(404, $portal_create->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($portal_create->get_data()['code'] ?? ''));

        $shared_create = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_a . '/prescriptions', $this->clinic_b, $this->loc_b, $valid_body, $this->doctor_b);
        self::assertSame(404, $shared_create->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($shared_create->get_data()['code'] ?? ''));

        $portal_fin = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/prescriptions/' . $rx_draft . '/finalize', $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $portal_fin->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($portal_fin->get_data()['code'] ?? ''));

        $shared_fin = $this->dispatchDoctor('POST', self::NS . '/prescriptions/' . $rx_draft . '/finalize', $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $shared_fin->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($shared_fin->get_data()['code'] ?? ''));

        $print_denied = $this->dispatchDoctor('GET', self::NS . '/doctor/portal/visits/' . $visit_a . '/prescriptions/' . $rx_fin . '/print', $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $print_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($print_denied->get_data()['code'] ?? ''));
        self::assertStringNotContainsString($drug_fin, (string) wp_json_encode($print_denied->get_data()));

        $record_denied = $this->dispatchDoctor('GET', self::NS . '/visits/' . $visit_a . '/record', $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $record_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($record_denied->get_data()['code'] ?? ''));
        self::assertStringNotContainsString($drug_fin, (string) wp_json_encode($record_denied->get_data()));

        // UNCHANGED-ROWS assertions (selected columns: id/clinic_id/visit_id/patient_id/clinician_id/status/finalized_at and visit rx count).
        self::assertSame($fin_before, $this->prescriptionState($rx_fin));
        self::assertSame($draft_before, $this->prescriptionState($rx_draft));
        self::assertSame($rx_count_before, $this->countRowsForVisit('cpms_prescriptions', $this->clinic_a, $visit_a));
    }

    // ================= G3: Recommendations & follow-ups =================

    public function testG3RecommendationsAndFollowUpsSucceedForClinicADoctor(): void
    {
        $patient_a = $this->insertPatient($this->clinic_a, 'G3Own');
        $visit_a   = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'in_consultation', 1);

        $rec_payload = [
            'items' => [
                [
                    'type'               => 'lifestyle',
                    'text'               => 'Hydration and light exercise',
                    'is_patient_visible' => true,
                ],
            ],
        ];
        $fu_payload = [
            'is_needed'     => true,
            'interval_days' => 14,
            'reason'        => 'Routine review',
        ];

        $portal_rec = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a . '/recommendations', $this->clinic_a, $this->loc_a, $rec_payload, $this->doctor_a);
        self::assertSame(200, $portal_rec->get_status(), 'positive control: Clinic A doctor adds recommendation via Doctor Portal');

        $shared_rec = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_a . '/recommendations', $this->clinic_a, $this->loc_a, $rec_payload, $this->doctor_a);
        self::assertSame(200, $shared_rec->get_status(), 'positive control: Clinic A doctor adds recommendation via /visits/{id}/recommendations');
        self::assertSame(2, $this->countRowsForVisit('cpms_recommendations', $this->clinic_a, $visit_a));

        $portal_fu = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a . '/follow-ups', $this->clinic_a, $this->loc_a, $fu_payload, $this->doctor_a);
        self::assertSame(200, $portal_fu->get_status(), 'positive control: Clinic A doctor adds follow-up via Doctor Portal');

        $shared_fu = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_a . '/follow-ups', $this->clinic_a, $this->loc_a, $fu_payload, $this->doctor_a);
        self::assertSame(200, $shared_fu->get_status(), 'positive control: Clinic A doctor adds follow-up via /visits/{id}/follow-ups');
        self::assertSame(2, $this->countRowsForVisit('cpms_follow_ups', $this->clinic_a, $visit_a));
    }

    public function testG3RecommendationsAndFollowUpsDenyClinicBDoctor(): void
    {
        $patient_a = $this->insertPatient($this->clinic_a, 'G3Foreign');
        $visit_a   = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'in_consultation', 1);

        // FIXTURE-EXISTENCE assertions before calls.
        $visit_before = $this->visitState($visit_a);
        self::assertSame($this->clinic_a, (int) $visit_before['clinic_id']);
        $rec_before = $this->countRowsForVisit('cpms_recommendations', $this->clinic_a, $visit_a);
        $fu_before  = $this->countRowsForVisit('cpms_follow_ups', $this->clinic_a, $visit_a);
        self::assertSame(0, $rec_before);
        self::assertSame(0, $fu_before);

        $rec_payload = [
            'items' => [
                [
                    'type'               => 'diet',
                    'text'               => 'Unauthorized recommendation',
                    'is_patient_visible' => true,
                ],
            ],
        ];
        $fu_payload = [
            'is_needed'     => true,
            'interval_days' => 7,
            'reason'        => 'Unauthorized follow-up',
        ];

        // Denial class (a): Doctor B holds REC_CREATE in Clinic B; workspace_authorize_visit() on the portal
        // routes and authorizeScoped() on the shared routes deny because Doctor B has no membership in Clinic A.
        // Removing those clinic checks would allow row inserts into Clinic A's visit.
        $p_rec = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a . '/recommendations', $this->clinic_b, $this->loc_b, $rec_payload, $this->doctor_b);
        self::assertSame(404, $p_rec->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($p_rec->get_data()['code'] ?? ''));

        $s_rec = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_a . '/recommendations', $this->clinic_b, $this->loc_b, $rec_payload, $this->doctor_b);
        self::assertSame(404, $s_rec->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($s_rec->get_data()['code'] ?? ''));

        $p_fu = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a . '/follow-ups', $this->clinic_b, $this->loc_b, $fu_payload, $this->doctor_b);
        self::assertSame(404, $p_fu->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($p_fu->get_data()['code'] ?? ''));

        $s_fu = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_a . '/follow-ups', $this->clinic_b, $this->loc_b, $fu_payload, $this->doctor_b);
        self::assertSame(404, $s_fu->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($s_fu->get_data()['code'] ?? ''));

        // UNCHANGED-ROWS assertions (selected columns: cpms_recommendations count, cpms_follow_ups count, and cpms_visits state).
        self::assertSame($rec_before, $this->countRowsForVisit('cpms_recommendations', $this->clinic_a, $visit_a));
        self::assertSame($fu_before, $this->countRowsForVisit('cpms_follow_ups', $this->clinic_a, $visit_a));
        self::assertSame($visit_before, $this->visitState($visit_a));
    }

    // ================= G4: Visit complete & reopen =================

    public function testG4VisitCompleteAndReopenSucceedForClinicADoctor(): void
    {
        $patient_a1 = $this->insertPatient($this->clinic_a, 'G4OwnOne');
        $patient_a2 = $this->insertPatient($this->clinic_a, 'G4OwnTwo');
        $visit_a1   = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a1, 'in_consultation', 1);
        $visit_a2   = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a2, 'in_consultation', 1);

        $this->insertClinicalNote($this->clinic_a, $visit_a1, $patient_a1, $this->clinician_a, $this->doctor_a, 'chief_complaint', 'patient_visible', 'Fever and cough');
        $this->insertClinicalNote($this->clinic_a, $visit_a2, $patient_a2, $this->clinician_a, $this->doctor_a, 'chief_complaint', 'patient_visible', 'Headache');

        $portal_complete = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a1 . '/complete', $this->clinic_a, $this->loc_a, [], $this->doctor_a);
        self::assertSame(200, $portal_complete->get_status(), 'positive control: Clinic A doctor completes visit via Doctor Portal');
        self::assertSame('consultation_completed', (string) $this->visitState($visit_a1)['status']);

        $shared_complete = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_a2 . '/complete', $this->clinic_a, $this->loc_a, [], $this->doctor_a);
        self::assertSame(200, $shared_complete->get_status(), 'positive control: Clinic A doctor completes visit via /visits/{id}/complete');
        self::assertSame('consultation_completed', (string) $this->visitState($visit_a2)['status']);

        $shared_reopen = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_a1 . '/reopen', $this->clinic_a, $this->loc_a, ['reason' => 'Add clinical detail'], $this->doctor_a);
        self::assertSame(200, $shared_reopen->get_status(), 'positive control: Clinic A doctor reopens visit via /visits/{id}/reopen');
        self::assertSame('in_consultation', (string) $this->visitState($visit_a1)['status']);
    }

    public function testG4VisitCompleteAndReopenDenyClinicBDoctor(): void
    {
        $patient_a1 = $this->insertPatient($this->clinic_a, 'G4Open');
        $patient_a2 = $this->insertPatient($this->clinic_a, 'G4Done');
        $visit_open = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a1, 'in_consultation', 1);
        $visit_done = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a2, 'consultation_completed', 1);
        $this->insertClinicalNote($this->clinic_a, $visit_open, $patient_a1, $this->clinician_a, $this->doctor_a, 'chief_complaint', 'patient_visible', 'Chest pain');

        // FIXTURE-EXISTENCE assertions before calls.
        $open_before = $this->visitState($visit_open);
        $done_before = $this->visitState($visit_done);
        self::assertSame($this->clinic_a, (int) $open_before['clinic_id']);
        self::assertSame('in_consultation', (string) $open_before['status']);
        self::assertSame($this->clinic_a, (int) $done_before['clinic_id']);
        self::assertSame('consultation_completed', (string) $done_before['status']);
        $hist_open_before = $this->countStatusHistoryForVisit($visit_open);
        $hist_done_before = $this->countStatusHistoryForVisit($visit_done);

        // Denial class (a): Doctor B holds CONSULT_COMPLETE and CONSULT_REOPEN in Clinic B;
        // workspace_authorize_visit() on Doctor Portal and authorizeScoped() on /visits/{id}/complete|reopen
        // reject with 404 CLINIC_NOT_FOUND because Clinic A's visits belong to another clinic/clinician.
        // Removing those checks would transition status and append status history rows.
        $p_complete = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_open . '/complete', $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $p_complete->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($p_complete->get_data()['code'] ?? ''));

        $s_complete = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_open . '/complete', $this->clinic_b, $this->loc_b, [], $this->doctor_b);
        self::assertSame(404, $s_complete->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($s_complete->get_data()['code'] ?? ''));

        $s_reopen = $this->dispatchDoctor('POST', self::NS . '/visits/' . $visit_done . '/reopen', $this->clinic_b, $this->loc_b, ['reason' => 'Cross-clinic attempt'], $this->doctor_b);
        self::assertSame(404, $s_reopen->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($s_reopen->get_data()['code'] ?? ''));

        // UNCHANGED-ROWS assertions (selected columns: id/clinic_id/location_id/clinician_id/patient_id/status/active/consultation_completed_at and cpms_visit_status_history count).
        self::assertSame($open_before, $this->visitState($visit_open));
        self::assertSame($done_before, $this->visitState($visit_done));
        self::assertSame($hist_open_before, $this->countStatusHistoryForVisit($visit_open));
        self::assertSame($hist_done_before, $this->countStatusHistoryForVisit($visit_done));
    }

    // ================= G5: Handwriting page-ADD POST =================

    public function testG5HandwritingPageAddSucceedsForClinicADoctor(): void
    {
        $patient_a = $this->insertPatient($this->clinic_a, 'G5Own');
        $visit_a   = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'in_consultation', 1);
        $hw        = $this->insertHandwritingDocAndPage($this->clinic_a, $visit_a, $patient_a, $this->clinician_a, 'G5OwnPage');

        $page_body = [
            'width'               => 1240,
            'height'              => 1754,
            'background_template' => 'lined',
        ];

        $shared_add = $this->dispatchDoctor('POST', self::NS . '/handwriting/documents/' . $hw['document_id'] . '/pages', $this->clinic_a, $this->loc_a, $page_body, $this->doctor_a);
        self::assertSame(201, $shared_add->get_status(), 'positive control: Clinic A doctor adds handwriting page via /handwriting/documents/{id}/pages');
        self::assertSame(2, $this->countHandwritingPagesForDocument($hw['document_id']));

        $portal_add = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a . '/handwriting/documents/' . $hw['document_id'] . '/pages', $this->clinic_a, $this->loc_a, $page_body, $this->doctor_a);
        self::assertSame(201, $portal_add->get_status(), 'positive control: Clinic A doctor adds handwriting page via Doctor Portal');
        self::assertSame(3, $this->countHandwritingPagesForDocument($hw['document_id']));
    }

    public function testG5HandwritingPageAddDeniesClinicBDoctor(): void
    {
        $patient_a = $this->insertPatient($this->clinic_a, 'G5Foreign');
        $visit_a   = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a, 'in_consultation', 1);
        $patient_b = $this->insertPatient($this->clinic_b, 'G5ClinicB');
        $visit_b   = $this->insertVisit($this->clinic_b, $this->loc_b, $this->clinician_b, $patient_b, 'in_consultation', 1);
        $hw        = $this->insertHandwritingDocAndPage($this->clinic_a, $visit_a, $patient_a, $this->clinician_a, 'G5ForeignPage');

        // FIXTURE-EXISTENCE assertions before calls.
        $doc_before = $this->handwritingDocumentState($hw['document_id']);
        self::assertNotEmpty($doc_before);
        self::assertSame($this->clinic_a, (int) $doc_before['clinic_id']);
        self::assertSame($visit_a, (int) $doc_before['visit_id']);
        self::assertSame(1, (int) $doc_before['page_count']);
        $pages_before = $this->countHandwritingPagesForDocument($hw['document_id']);
        self::assertSame(1, $pages_before);

        $page_body = [
            'width'               => 1240,
            'height'              => 1754,
            'background_template' => 'lined',
        ];

        // Denial class (a): Doctor B holds NOTE_CREATE in Clinic B; HandwritingService::authorizeClinicScoped()
        // ($objectClinicId !== $trustedClinicId) and DoctorPortalController::workspace_authorize_visit() /
        // workspace_handwriting() reject with 404 CLINIC_NOT_FOUND. Removing those checks would insert new pages
        // and increment page_count on Clinic A's document.
        $shared_denied = $this->dispatchDoctor('POST', self::NS . '/handwriting/documents/' . $hw['document_id'] . '/pages', $this->clinic_b, $this->loc_b, $page_body, $this->doctor_b);
        self::assertSame(404, $shared_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($shared_denied->get_data()['code'] ?? ''));

        $portal_denied = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_a . '/handwriting/documents/' . $hw['document_id'] . '/pages', $this->clinic_b, $this->loc_b, $page_body, $this->doctor_b);
        self::assertSame(404, $portal_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($portal_denied->get_data()['code'] ?? ''));

        $cross_visit_denied = $this->dispatchDoctor('POST', self::NS . '/doctor/portal/visits/' . $visit_b . '/handwriting/documents/' . $hw['document_id'] . '/pages', $this->clinic_b, $this->loc_b, $page_body, $this->doctor_b);
        self::assertSame(404, $cross_visit_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($cross_visit_denied->get_data()['code'] ?? ''));

        // UNCHANGED-ROWS assertions (selected columns: id/clinic_id/visit_id/patient_id/clinician_id/page_count and cpms_handwriting_pages count).
        self::assertSame($doc_before, $this->handwritingDocumentState($hw['document_id']));
        self::assertSame($pages_before, $this->countHandwritingPagesForDocument($hw['document_id']));
    }

    // ================= G6: Patient-portal visit detail =================

    public function testG6PatientVisitDetailSucceedsForOwnVisit(): void
    {
        $patient_user_a = $this->makeUser('iso_pat_a1', RolesAndCapabilities::ROLE_PATIENT);
        $patient_a1     = $this->insertPatient($this->clinic_a, 'G6OwnPat');
        $visit_a1       = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a1, 'consultation_completed', 0);
        $own_marker     = 'G6_OWN_NOTE_' . bin2hex(random_bytes(5));
        $this->insertClinicalNote($this->clinic_a, $visit_a1, $patient_a1, $this->clinician_a, $this->doctor_a, 'diagnosis', 'patient_visible', $own_marker);

        PatientTwoProofTestHelper::seed_patient_proof($patient_user_a, $this->clinic_a, $patient_a1, ['seed_session_scope' => true]);

        $own_res = $this->dispatchPatient('GET', self::NS . '/visits/' . $visit_a1, $patient_user_a);
        self::assertSame(200, $own_res->get_status(), 'positive control: verified patient reads own visit detail');
        self::assertStringContainsString($own_marker, (string) wp_json_encode($own_res->get_data()));
    }

    public function testG6PatientVisitDetailDeniesSameClinicOtherPatientAndOtherClinicVisit(): void
    {
        $patient_user_a = $this->makeUser('iso_pat_actor', RolesAndCapabilities::ROLE_PATIENT);
        $patient_a1     = $this->insertPatient($this->clinic_a, 'G6ActorPat');
        $patient_a2     = $this->insertPatient($this->clinic_a, 'G6OtherSameClinic');
        $patient_b      = $this->insertPatient($this->clinic_b, 'G6OtherClinic');

        $visit_a2 = $this->insertVisit($this->clinic_a, $this->loc_a, $this->clinician_a, $patient_a2, 'consultation_completed', 0);
        $visit_b  = $this->insertVisit($this->clinic_b, $this->loc_b, $this->clinician_b, $patient_b, 'consultation_completed', 0);

        $marker_a2 = 'G6_SAME_CLINIC_OTHER_PAT_' . bin2hex(random_bytes(5));
        $marker_b  = 'G6_OTHER_CLINIC_PAT_' . bin2hex(random_bytes(5));
        $note_a2   = $this->insertClinicalNote($this->clinic_a, $visit_a2, $patient_a2, $this->clinician_a, $this->doctor_a, 'diagnosis', 'patient_visible', $marker_a2);
        $note_b    = $this->insertClinicalNote($this->clinic_b, $visit_b, $patient_b, $this->clinician_b, $this->doctor_b, 'diagnosis', 'patient_visible', $marker_b);

        // FIXTURE-EXISTENCE assertions before calls.
        $visit_a2_before = $this->visitState($visit_a2);
        $visit_b_before  = $this->visitState($visit_b);
        self::assertSame($this->clinic_a, (int) $visit_a2_before['clinic_id']);
        self::assertSame($patient_a2, (int) $visit_a2_before['patient_id']);
        self::assertSame($this->clinic_b, (int) $visit_b_before['clinic_id']);
        self::assertSame($patient_b, (int) $visit_b_before['patient_id']);
        $note_a2_before = $this->noteState($note_a2);
        $note_b_before  = $this->noteState($note_b);
        self::assertSame($marker_a2, (string) $note_a2_before['content_text']);
        self::assertSame($marker_b, (string) $note_b_before['content_text']);

        PatientTwoProofTestHelper::seed_patient_proof($patient_user_a, $this->clinic_a, $patient_a1, ['seed_session_scope' => true]);

        // Denial class (a): patient_user_a holds ROLE_PATIENT and verified Clinic A LEVEL_FULL proof
        // (permission_callback passes); ClinicalService::patientVisitDetail() rejects mismatched
        // patient_id (same-clinic other patient) and mismatched clinic_id (other-clinic patient) with 404
        // CLINIC_NOT_FOUND. Removing that ownership/clinic check would return 200 with $marker_a2 / $marker_b.
        $same_clinic_denied = $this->dispatchPatient('GET', self::NS . '/visits/' . $visit_a2, $patient_user_a);
        self::assertSame(404, $same_clinic_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($same_clinic_denied->get_data()['code'] ?? ''));
        self::assertStringNotContainsString($marker_a2, (string) wp_json_encode($same_clinic_denied->get_data()));

        $other_clinic_denied = $this->dispatchPatient('GET', self::NS . '/visits/' . $visit_b, $patient_user_a);
        self::assertSame(404, $other_clinic_denied->get_status());
        self::assertSame('CLINIC_NOT_FOUND', (string) ($other_clinic_denied->get_data()['code'] ?? ''));
        self::assertStringNotContainsString($marker_b, (string) wp_json_encode($other_clinic_denied->get_data()));

        // UNCHANGED-ROWS assertions (selected columns: cpms_visits id/clinic_id/location_id/clinician_id/patient_id/status/active/consultation_completed_at and cpms_clinical_notes id/clinic_id/visit_id/content_text).
        self::assertSame($visit_a2_before, $this->visitState($visit_a2));
        self::assertSame($visit_b_before, $this->visitState($visit_b));
        self::assertSame($note_a2_before, $this->noteState($note_a2));
        self::assertSame($note_b_before, $this->noteState($note_b));
    }

    // ================= Dispatch & fixture helpers =================

    /**
     * @param array<string, mixed> $params
     */
    private function dispatchDoctor(string $method, string $route, int $clinic_id, int $location_id, array $params, int $actor_id): WP_REST_Response
    {
        ScopeContext::clear();
        App::resetScope();
        wp_set_current_user($actor_id);
        $request = new WP_REST_Request($method, $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $clinic_id);
        $request->set_header('X-CPMS-Location-Id', (string) $location_id);

        return rest_do_request($request);
    }

    private function dispatchPatient(string $method, string $route, int $patient_user_id): WP_REST_Response
    {
        ScopeContext::clear();
        App::resetScope();
        PatientTwoProofTestHelper::acting_as($patient_user_id);
        $request = new WP_REST_Request($method, $route);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));

        return rest_do_request($request);
    }

    private function createOrganization(): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'Isolation clinical ' . $unique,
            'isolation-clinical-' . $unique,
            'active',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function createClinic(int $organization_id, string $tag): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $organization_id,
            'Isolation ' . $tag,
            'isolation-' . $tag . '-' . $unique,
            'Asia/Tehran',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(1, $id);

        return $id;
    }

    private function insertLocation(int $clinic_id, string $tag): int
    {
        global $wpdb;
        $now  = App::db()->nowUtcSql();
        $slug = 'iso-' . strtolower($tag) . '-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at) VALUES (%d, %s, %s, %s, 1, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinic_id,
            'Location ' . $tag,
            $slug,
            'Asia/Tehran',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function makeUser(string $login_prefix, string $role): int
    {
        $unique  = $login_prefix . '_' . bin2hex(random_bytes(4));
        $user_id = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@isolation.test');
        self::assertGreaterThan(0, $user_id);
        $user = get_userdata($user_id);
        self::assertNotFalse($user);
        $user->set_role($role);
        $this->created_user_ids[] = $user_id;

        return $user_id;
    }

    private function insertClinician(int $clinic_id, int $wp_user_id, string $name): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinic_id,
            $name . ' ' . bin2hex(random_bytes(3)),
            $wp_user_id,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function insertPatient(int $clinic_id, string $tag): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        $mrn    = 'ISO-' . strtoupper($unique);
        $mobile = '0912' . (string) random_int(1000000, 9999999);
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_patients (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinic_id,
            $mrn,
            'Patient',
            $tag . $unique,
            $mobile,
            'active',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function insertVisit(int $clinic_id, int $location_id, int $clinician_id, int $patient_id, string $status, int $active): int
    {
        global $wpdb;
        $now          = App::db()->nowUtcSql();
        $completed_at = 'consultation_completed' === $status ? $now : null;
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_visits (clinic_id, location_id, clinician_id, patient_id, source, status, visit_date, check_in_at, consultation_started_at, consultation_completed_at, active, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %s, %s, %s, %s, %d, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinic_id,
            $location_id,
            $clinician_id,
            $patient_id,
            'walk_in',
            $status,
            gmdate('Y-m-d'),
            $now,
            $now,
            $completed_at,
            $active,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function insertClinicalNote(int $clinic_id, int $visit_id, int $patient_id, int $clinician_id, int $user_id, string $category, string $visibility, string $content): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinical_notes (clinic_id, visit_id, patient_id, clinician_id, category, visibility, content_text, version, created_by_wp_user_id, updated_by_wp_user_id, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %s, 1, %d, %d, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinic_id,
            $visit_id,
            $patient_id,
            $clinician_id,
            $category,
            $visibility,
            $content,
            $user_id,
            $user_id,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function insertPrescription(int $clinic_id, int $visit_id, int $patient_id, int $clinician_id, string $generic_name, string $status): int
    {
        global $wpdb;
        $now          = App::db()->nowUtcSql();
        $finalized_at = 'finalized' === $status ? $now : null;
        $number       = 'RX-ISO-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_prescriptions (clinic_id, prescription_number, visit_id, patient_id, clinician_id, status, is_patient_visible, finalized_at, created_at, updated_at) VALUES (%d, %s, %d, %d, %d, %s, 1, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinic_id,
            $number,
            $visit_id,
            $patient_id,
            $clinician_id,
            $status,
            $finalized_at,
            $now,
            $now
        ));
        $rx_id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $rx_id);

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_prescription_items (prescription_id, generic_name, strength, form, dose, frequency, route, duration_days, source, sort_order, created_at) VALUES (%d, %s, %s, %s, %s, %s, %s, 7, %s, 0, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $rx_id,
            $generic_name,
            '500mg',
            'tablet',
            '1 tablet',
            'daily',
            'oral',
            'manual',
            $now
        ));

        return $rx_id;
    }

    /**
     * @return array{document_id: int, page_id: int}
     */
    private function insertHandwritingDocAndPage(int $clinic_id, int $visit_id, int $patient_id, int $clinician_id, string $marker): array
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_handwriting_documents (clinic_id, visit_id, patient_id, clinician_id, title, page_count, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinic_id,
            $visit_id,
            $patient_id,
            $clinician_id,
            'Doc ' . $marker,
            $now,
            $now
        ));
        $document_id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $document_id);

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_handwriting_pages (document_id, page_index, width, height, stroke_data, stroke_count, background_template, client_revision, version, updated_at) VALUES (%d, 0, 1240, 1754, %s, 1, %s, 0, 1, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $document_id,
            base64_encode((string) wp_json_encode([['marker' => $marker]])),
            'lined',
            $now
        ));
        $page_id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $page_id);

        return ['document_id' => $document_id, 'page_id' => $page_id];
    }

    /**
     * @return array<string, mixed>
     */
    private function visitState(int $visit_id): array
    {
        return (array) App::db()->fetchRow(
            'SELECT id, clinic_id, location_id, clinician_id, patient_id, status, active, consultation_completed_at FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d',
            [$visit_id]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function noteState(int $note_id): array
    {
        return (array) App::db()->fetchRow(
            'SELECT id, clinic_id, visit_id, content_text FROM ' . App::db()->table('cpms_clinical_notes') . ' WHERE id = %d',
            [$note_id]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function prescriptionState(int $rx_id): array
    {
        return (array) App::db()->fetchRow(
            'SELECT id, clinic_id, visit_id, patient_id, clinician_id, status, finalized_at FROM ' . App::db()->table('cpms_prescriptions') . ' WHERE id = %d',
            [$rx_id]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function handwritingDocumentState(int $document_id): array
    {
        return (array) App::db()->fetchRow(
            'SELECT id, clinic_id, visit_id, patient_id, clinician_id, page_count FROM ' . App::db()->table('cpms_handwriting_documents') . ' WHERE id = %d',
            [$document_id]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function handwritingPageState(int $page_id): array
    {
        return (array) App::db()->fetchRow(
            'SELECT id, document_id, page_index, version, stroke_count FROM ' . App::db()->table('cpms_handwriting_pages') . ' WHERE id = %d',
            [$page_id]
        );
    }

    private function countRowsForVisit(string $table, int $clinic_id, int $visit_id): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table($table) . ' WHERE clinic_id = %d AND visit_id = %d',
            [$clinic_id, $visit_id]
        );
    }

    private function countStatusHistoryForVisit(int $visit_id): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_visit_status_history') . ' WHERE visit_id = %d',
            [$visit_id]
        );
    }

    private function countHandwritingPagesForDocument(int $document_id): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_handwriting_pages') . ' WHERE document_id = %d',
            [$document_id]
        );
    }

    private function purgeOrganizationRows(): void
    {
        if ($this->organization_id <= 0) {
            return;
        }
        global $wpdb;
        $org_id = (int) $this->organization_id;
        $wpdb->query('DELETE p FROM ' . $wpdb->prefix . 'cpms_handwriting_pages p INNER JOIN ' . $wpdb->prefix . 'cpms_handwriting_documents d ON d.id = p.document_id INNER JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = d.clinic_id WHERE c.organization_id = ' . $org_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE d FROM ' . $wpdb->prefix . 'cpms_handwriting_documents d INNER JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = d.clinic_id WHERE c.organization_id = ' . $org_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE i FROM ' . $wpdb->prefix . 'cpms_prescription_items i INNER JOIN ' . $wpdb->prefix . 'cpms_prescriptions r ON r.id = i.prescription_id INNER JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = r.clinic_id WHERE c.organization_id = ' . $org_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_prescriptions WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_recommendations WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_follow_ups WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinical_notes WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE h FROM ' . $wpdb->prefix . 'cpms_visit_status_history h INNER JOIN ' . $wpdb->prefix . 'cpms_visits v ON v.id = h.visit_id INNER JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = v.clinic_id WHERE c.organization_id = ' . $org_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_visits WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE cl FROM ' . $wpdb->prefix . 'cpms_clinician_locations cl INNER JOIN ' . $wpdb->prefix . 'cpms_clinicians cr ON cr.id = cl.clinician_id INNER JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = cr.clinic_id WHERE c.organization_id = ' . $org_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinicians WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinic_memberships WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if ($this->created_user_ids !== []) {
            $id_list = implode(',', array_map('intval', $this->created_user_ids));
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_patient_logins WHERE wp_user_id IN (' . $id_list . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_patient_user_links WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_patient_identity_links WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_patients WHERE clinic_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id . ')'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_patient_identities WHERE organization_id = ' . $org_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_organizations WHERE id = ' . $org_id); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }
}
