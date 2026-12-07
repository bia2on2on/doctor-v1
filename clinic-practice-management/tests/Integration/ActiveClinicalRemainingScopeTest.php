<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Clinical\ClinicalException;
use ClinicCore\Application\Handwriting\HandwritingException;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Visits\VisitException;
use WP_UnitTestCase;

final class ActiveClinicalRemainingScopeTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private int $organization = 0;
    private int $clinicA = 0;
    private int $clinicB = 0;
    private int $locationA = 0;
    private int $locationB = 0;
    private int $doctorA = 0;
    private int $doctorB = 0;
    private int $secretaryA = 0;
    private int $clinicianA = 0;
    private int $clinicianB = 0;
    private int $patientA = 0;
    private int $patientA2 = 0;
    private int $patientA3 = 0;
    private int $patientA4 = 0;
    private int $patientB = 0;
    private int $visitA = 0;
    private int $visitB = 0;
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        App::resetScope();
        \ClinicCore\Settings\Settings::flushCache();

        $this->organization = $this->insertOrganization();
        $this->clinicA = $this->insertClinic('scope-a');
        $this->clinicB = $this->insertClinic('scope-b');
        $this->locationA = $this->insertLocation($this->clinicA);
        $this->locationB = $this->insertLocation($this->clinicB);

        $this->doctorA = $this->makeUser('remaining_doc_a', RolesAndCapabilities::ROLE_DOCTOR);
        $this->doctorB = $this->makeUser('remaining_doc_b', RolesAndCapabilities::ROLE_DOCTOR);
        $this->secretaryA = $this->makeUser('remaining_sec_a', RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($this->doctorA, $this->clinicA, RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($this->doctorB, $this->clinicB, RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($this->secretaryA, $this->clinicA, RolesAndCapabilities::ROLE_SECRETARY);

        $this->clinicianA = $this->insertClinician($this->clinicA, $this->doctorA, 'Scope Doctor A');
        $this->clinicianB = $this->insertClinician($this->clinicB, $this->doctorB, 'Scope Doctor B');
        App::membership_service()->assign_clinician_locations($this->clinicianA, [$this->locationA], $this->locationA);
        App::membership_service()->assign_clinician_locations($this->clinicianB, [$this->locationB], $this->locationB);
        $this->patientA = $this->insertPatient($this->clinicA, 'A1');
        $this->patientA2 = $this->insertPatient($this->clinicA, 'A2');
        $this->patientA3 = $this->insertPatient($this->clinicA, 'A3');
        $this->patientA4 = $this->insertPatient($this->clinicA, 'A4');
        $this->patientB = $this->insertPatient($this->clinicB, 'B1');
        $this->visitA = $this->insertVisit($this->clinicA, $this->locationA, $this->clinicianA, $this->patientA, 'in_consultation');
        $this->visitB = $this->insertVisit($this->clinicB, $this->locationB, $this->clinicianB, $this->patientB, 'in_consultation');
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicA));
    }

    protected function tearDown(): void
    {
        App::replaceExplicitScope(null);
        App::resetScope();
        $this->purgeFixtures();
        parent::tearDown();
    }

    /** Reached guard: assert_note_visit_in_active_clinic after note lookup. Fails without: the B note snapshot and update commit. */
    public function testANoteCorrectionHasActiveClinicParityAndOwnClinicControl(): void
    {
        $noteA = $this->addNote($this->doctorA, $this->visitA, 'A note');
        $this->switchClinic($this->clinicB);
        $noteB = $this->addNote($this->doctorB, $this->visitB, 'B note');
        $this->switchClinic($this->clinicA);

        $corrected = App::clinicalService()->updateNote($this->doctorA, (int) $noteA['id'], [
            'content_text' => 'A note corrected',
            'change_reason' => 'Correction for control',
        ]);
        self::assertSame('A note corrected', $corrected['content_text']);

        $missing = $this->clinicalError(fn () => App::clinicalService()->updateNote($this->doctorB, $this->missingId('cpms_clinical_notes'), [
            'content_text' => 'B note corrected',
            'change_reason' => 'Correction for parity',
        ]));
        $before = App::db()->fetchRow('SELECT id, content_text, version, change_reason FROM ' . App::db()->table('cpms_clinical_notes') . ' WHERE id = %d', [(int) $noteB['id']]);
        $versionsBefore = $this->relatedRows('cpms_clinical_note_versions', (int) $noteB['id'], 'note_id');
        $foreign = $this->clinicalError(fn () => App::clinicalService()->updateNote($this->doctorB, (int) $noteB['id'], [
            'content_text' => 'B note corrected',
            'change_reason' => 'Correction for parity',
        ]));
        $this->assertClinicalParity($missing, $foreign);
        self::assertSame($before, App::db()->fetchRow('SELECT id, content_text, version, change_reason FROM ' . App::db()->table('cpms_clinical_notes') . ' WHERE id = %d', [(int) $noteB['id']]));
        self::assertSame($versionsBefore, $this->relatedRows('cpms_clinical_note_versions', (int) $noteB['id'], 'note_id'));
    }

    /** Reached guard: explicit Clinic comparison and candidate membership validation in prescriptionForPrint. Fails without: Clinic B print data is returned or an unauthorized attempt writes a print audit. */
    public function testBPrintUsesActiveClinicAndFailsClosedForAmbiguousScope(): void
    {
        $this->switchClinic($this->clinicB);
        $rx = App::clinicalService()->createPrescription($this->doctorB, $this->visitB, ['items' => [$this->validDrug()]]);
        $this->switchClinic($this->clinicA);

        $note = $this->addNote($this->doctorA, $this->visitA, 'Chief complaint', 'chief_complaint');
        self::assertSame('chief_complaint', $note['category']);
        $ownRx = App::clinicalService()->createPrescription($this->doctorA, $this->visitA, ['items' => [$this->validDrug()]]);
        $ownPrint = App::clinicalService()->prescriptionForPrint($this->doctorA, $this->visitA, (int) $ownRx['id']);
        self::assertSame((int) $ownRx['id'], (int) $ownPrint['prescription']['id']);

        $printedBefore = $this->actionCount('PRESCRIPTION_PRINTED');
        $missing = $this->clinicalError(fn () => App::clinicalService()->prescriptionForPrint($this->doctorB, $this->missingId('cpms_visits'), (int) $rx['id']));
        $foreign = $this->clinicalError(fn () => App::clinicalService()->prescriptionForPrint($this->doctorB, $this->visitB, (int) $rx['id']));
        $this->assertClinicalParity($missing, $foreign);
        self::assertSame($printedBefore, $this->actionCount('PRESCRIPTION_PRINTED'));

        App::replaceExplicitScope(null);
        $ownPrintWithoutScope = App::clinicalService()->prescriptionForPrint($this->doctorA, $this->visitA, (int) $ownRx['id']);
        self::assertSame((int) $ownRx['id'], (int) $ownPrintWithoutScope['prescription']['id']);
        $this->switchClinic($this->clinicA);
    }

    /** Reached guard: TrustedClinicEstablisher validates the visit Clinic against the multi-clinic member. Fails without: the member is blocked from printing A and B visits without an explicit selector. */
    public function testMultiClinicMemberPrintsBothClinicsWithoutExplicitScope(): void
    {
        cpms_test_seed_membership($this->doctorA, $this->clinicB, RolesAndCapabilities::ROLE_DOCTOR);
        $visitB = $this->insertVisit($this->clinicB, $this->locationB, $this->clinicianA, $this->patientB, 'in_consultation');

        $this->switchClinic($this->clinicA);
        $rxA = App::clinicalService()->createPrescription($this->doctorA, $this->visitA, ['items' => [$this->validDrug()]]);
        $this->switchClinic($this->clinicB);
        $rxB = App::clinicalService()->createPrescription($this->doctorA, $visitB, ['items' => [$this->validDrug()]]);
        App::replaceExplicitScope(null);

        $printA = App::clinicalService()->prescriptionForPrint($this->doctorA, $this->visitA, (int) $rxA['id']);
        $printB = App::clinicalService()->prescriptionForPrint($this->doctorA, $visitB, (int) $rxB['id']);
        self::assertSame((int) $rxA['id'], (int) $printA['prescription']['id']);
        self::assertSame((int) $rxB['id'], (int) $printB['prescription']['id']);
    }

    /** Reached guard: candidate membership validation rejects Clinic B before print authorization. Fails without: the absent-visit parity or the unchanged print-audit count. */
    public function testSingleClinicMemberGetsAbsentForOtherClinicWithoutScope(): void
    {
        $this->switchClinic($this->clinicB);
        $rxB = App::clinicalService()->createPrescription($this->doctorB, $this->visitB, ['items' => [$this->validDrug()]]);
        App::replaceExplicitScope(null);
        $printedBefore = $this->actionCount('PRESCRIPTION_PRINTED');

        $missing = $this->clinicalError(fn () => App::clinicalService()->prescriptionForPrint($this->doctorA, $this->missingId('cpms_visits'), (int) $rxB['id']));
        $foreign = $this->clinicalError(fn () => App::clinicalService()->prescriptionForPrint($this->doctorA, $this->visitB, (int) $rxB['id']));
        $this->assertClinicalParity($missing, $foreign);
        self::assertSame($printedBefore, $this->actionCount('PRESCRIPTION_PRINTED'));
    }

    /** Reached guard: explicit scope Clinic A is compared with the loaded Clinic B visit. Fails without: the foreign visit and missing visit return different responses or the print audit changes. */
    public function testExplicitClinicScopeHidesOtherClinicPrint(): void
    {
        $this->switchClinic($this->clinicB);
        $rxB = App::clinicalService()->createPrescription($this->doctorB, $this->visitB, ['items' => [$this->validDrug()]]);
        $this->switchClinic($this->clinicA);
        $printedBefore = $this->actionCount('PRESCRIPTION_PRINTED');

        $missing = $this->clinicalError(fn () => App::clinicalService()->prescriptionForPrint($this->doctorB, $this->missingId('cpms_visits'), (int) $rxB['id']));
        $foreign = $this->clinicalError(fn () => App::clinicalService()->prescriptionForPrint($this->doctorB, $this->visitB, (int) $rxB['id']));
        $this->assertClinicalParity($missing, $foreign);
        self::assertSame($printedBefore, $this->actionCount('PRESCRIPTION_PRINTED'));
    }

    /** Reached guard: require_visit_for_write with active-clinic check before license/validation. Fails without: foreign visit lookup or validation changes. */
    public function testCCompleteAndReopenMatchMissingVisitAndKeepOwnClinicControl(): void
    {
        $this->addNote($this->doctorA, $this->visitA, 'Chief complaint', 'chief_complaint');
        $completed = App::clinicalService()->completeConsultation($this->doctorA, $this->visitA);
        self::assertSame('consultation_completed', $completed['status']);
        $reopened = App::clinicalService()->reopenConsultation($this->doctorA, $this->visitA, 'Correct visit status');
        self::assertSame('in_consultation', $reopened['status']);

        $before = $this->visitSnapshot($this->visitB);
        $historyBefore = $this->relatedRows('cpms_visit_status_history', $this->visitB, 'visit_id');
        $auditBefore = $this->actionCount('CONSULTATION_COMPLETED') + $this->actionCount('CONSULTATION_REOPENED');
        $missingComplete = $this->clinicalError(fn () => App::clinicalService()->completeConsultation($this->doctorB, $this->missingId('cpms_visits')));
        $foreignComplete = $this->clinicalError(fn () => App::clinicalService()->completeConsultation($this->doctorB, $this->visitB));
        $this->assertClinicalParity($missingComplete, $foreignComplete);
        $missingReopen = $this->clinicalError(fn () => App::clinicalService()->reopenConsultation($this->doctorB, $this->missingId('cpms_visits'), ''));
        $foreignReopen = $this->clinicalError(fn () => App::clinicalService()->reopenConsultation($this->doctorB, $this->visitB, ''));
        $this->assertClinicalParity($missingReopen, $foreignReopen);
        self::assertSame($before, $this->visitSnapshot($this->visitB));
        self::assertSame($historyBefore, $this->relatedRows('cpms_visit_status_history', $this->visitB, 'visit_id'));
        self::assertSame($auditBefore, $this->actionCount('CONSULTATION_COMPLETED') + $this->actionCount('CONSULTATION_REOPENED'));
    }

    /** Reached guard: VisitService::guardAppointmentWithinExplicitScope, walkIn patient Clinic comparison, transition scope guard, and HandwritingService::authorizeClinicScoped. Fails without: foreign appointment, patient, Visit, or handwriting rows proceed. */
    public function testDReceptionQueueAndHandwritingUseAbsentObjectParity(): void
    {
        $this->setNowForCheckIn();
        try {
            $ownAppointment = $this->insertAppointment($this->clinicA, $this->locationA, $this->patientA2, $this->clinicianA);
            $checkIn = App::visitService()->checkIn($this->secretaryA, $this->patientA2, $ownAppointment);
            self::assertSame($ownAppointment, (int) $checkIn['appointment_id']);

            // Reached guard: guardAppointmentWithinExplicitScope after locked lookup. Fails without: the foreign appointment enters check-in processing.
            $foreignAppointment = $this->insertAppointment($this->clinicB, $this->locationB, $this->patientB, $this->clinicianB);
            $appointmentBefore = $this->appointmentSnapshot($foreignAppointment);
            $appointmentVisitsBefore = App::db()->fetchAll('SELECT id, status FROM ' . App::db()->table('cpms_visits') . ' WHERE appointment_id = %d ORDER BY id', [$foreignAppointment]);
            $checkInAuditBefore = $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT');
            $missingAppointment = $this->visitError(fn () => App::visitService()->checkIn($this->secretaryA, $this->patientA, $this->missingId('cpms_appointments')));
            $foreignAppointmentError = $this->visitError(fn () => App::visitService()->checkIn($this->secretaryA, $this->patientA, $foreignAppointment));
            $this->assertVisitParity($missingAppointment, $foreignAppointmentError);
            self::assertSame($appointmentBefore, $this->appointmentSnapshot($foreignAppointment));
            self::assertSame($appointmentVisitsBefore, App::db()->fetchAll('SELECT id, status FROM ' . App::db()->table('cpms_visits') . ' WHERE appointment_id = %d ORDER BY id', [$foreignAppointment]));
            self::assertSame($checkInAuditBefore, $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT'));

            $walkedIn = App::visitService()->walkIn($this->secretaryA, $this->patientA3, $this->clinicianA);
            self::assertSame('walk_in', $walkedIn['source']);
            // Reached guard: walkIn patient clinic comparison before license assertion. Fails without: the foreign patient receives a new Visit.
            $patientVisitsBefore = App::db()->fetchAll('SELECT id, status FROM ' . App::db()->table('cpms_visits') . ' WHERE patient_id = %d ORDER BY id', [$this->patientB]);
            $walkInAuditBefore = $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT');
            $missingPatient = $this->visitError(fn () => App::visitService()->walkIn($this->secretaryA, $this->missingId('cpms_patients'), $this->clinicianA));
            $foreignPatient = $this->visitError(fn () => App::visitService()->walkIn($this->secretaryA, $this->patientB, $this->clinicianA));
            $this->assertVisitParity($missingPatient, $foreignPatient);
            self::assertSame($patientVisitsBefore, App::db()->fetchAll('SELECT id, status FROM ' . App::db()->table('cpms_visits') . ' WHERE patient_id = %d ORDER BY id', [$this->patientB]));
            self::assertSame($walkInAuditBefore, $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT'));

            $queueVisit = App::visitService()->walkIn($this->secretaryA, $this->patientA4, $this->clinicianA);
            $queueVisitId = (int) $queueVisit['id'];
            $transition = App::visitService()->transition($this->doctorA, $queueVisitId, 'call');
            self::assertSame('called', $transition['status']);

            // Reached guard: guardVisitWithinExplicitScope before doctor ownership and transaction. Fails without: foreign queue transition and audit.
            $foreignVisitBefore = $this->visitSnapshot($this->visitB);
            $foreignHistoryBefore = $this->relatedRows('cpms_visit_status_history', $this->visitB, 'visit_id');
            $foreignAuditBefore = $this->actionCount('VISIT_CALL');
            $queueDenialBefore = $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT');
            $missingTransition = $this->visitError(fn () => App::visitService()->transition($this->doctorA, $this->missingId('cpms_visits'), 'call'));
            $foreignTransition = $this->visitError(fn () => App::visitService()->transition($this->doctorA, $this->visitB, 'call'));
            $this->assertVisitParity($missingTransition, $foreignTransition);
            self::assertSame($foreignVisitBefore, $this->visitSnapshot($this->visitB));
            self::assertSame($foreignHistoryBefore, $this->relatedRows('cpms_visit_status_history', $this->visitB, 'visit_id'));
            self::assertSame($foreignAuditBefore, $this->actionCount('VISIT_CALL'));
            self::assertSame($queueDenialBefore, $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT'));

            $this->switchClinic($this->clinicB);
            $foreignDoc = App::handwritingService()->createDocument($this->doctorB, $this->visitB, 'Foreign document', []);
            $this->switchClinic($this->clinicA);
            $ownDoc = App::handwritingService()->createDocument($this->doctorA, $this->visitA, 'Own document', []);
            self::assertGreaterThan(0, (int) $ownDoc['id']);

            // Reached guard: authorizeClinicScoped before document/page writes. Fails without: a foreign handwriting document or page is inserted.
            $docsBefore = $this->relatedRows('cpms_handwriting_documents', $this->visitB, 'visit_id');
            $handwritingAuditBefore = $this->actionCount('HW_DOC_CREATE');
            $handwritingDenialBefore = $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT');
            $missingDocument = $this->handwritingError(fn () => App::handwritingService()->createDocument($this->doctorA, $this->missingId('cpms_visits'), null, []));
            $foreignDocument = $this->handwritingError(fn () => App::handwritingService()->createDocument($this->doctorB, $this->visitB, null, []));
            $this->assertHandwritingParity($missingDocument, $foreignDocument);
            self::assertSame($docsBefore, $this->relatedRows('cpms_handwriting_documents', $this->visitB, 'visit_id'));
            self::assertSame($handwritingAuditBefore, $this->actionCount('HW_DOC_CREATE'));
            self::assertSame($handwritingDenialBefore, $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT'));

            $pagesBefore = $this->relatedRows('cpms_handwriting_pages', (int) $foreignDoc['id'], 'document_id');
            $pageCountBefore = App::db()->fetchValue('SELECT page_count FROM ' . App::db()->table('cpms_handwriting_documents') . ' WHERE id = %d', [(int) $foreignDoc['id']]);
            $pageAuditBefore = $this->actionCount('HW_PAGE_ADD');
            $pageDenialBefore = $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT');
            $missingAddPage = $this->handwritingError(fn () => App::handwritingService()->addPage($this->doctorA, $this->missingId('cpms_handwriting_documents'), ['width' => 100, 'height' => 100]));
            $foreignAddPage = $this->handwritingError(fn () => App::handwritingService()->addPage($this->doctorA, (int) $foreignDoc['id'], ['width' => 100, 'height' => 100]));
            $this->assertHandwritingParity($missingAddPage, $foreignAddPage);
            self::assertSame($pagesBefore, $this->relatedRows('cpms_handwriting_pages', (int) $foreignDoc['id'], 'document_id'));
            self::assertSame($pageCountBefore, App::db()->fetchValue('SELECT page_count FROM ' . App::db()->table('cpms_handwriting_documents') . ' WHERE id = %d', [(int) $foreignDoc['id']]));
            self::assertSame($pageAuditBefore, $this->actionCount('HW_PAGE_ADD'));
            self::assertSame($pageDenialBefore, $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT'));

            $pageB = (int) $foreignDoc['pages'][0]['id'];
            $pageReadDenialBefore = $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT');
            $missingPage = $this->handwritingError(fn () => App::handwritingService()->getPage($this->doctorA, $this->missingId('cpms_handwriting_pages')));
            $foreignPage = $this->handwritingError(fn () => App::handwritingService()->getPage($this->doctorA, $pageB));
            $this->assertHandwritingParity($missingPage, $foreignPage);
            self::assertSame($pageReadDenialBefore, $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT'));

            // Reached guard: authorizeClinicScoped before idempotency and page save. Fails without: foreign stroke data changes or receives a save audit.
            $pageStateBefore = App::db()->fetchRow('SELECT id, client_revision, version, stroke_data, stroke_count FROM ' . App::db()->table('cpms_handwriting_pages') . ' WHERE id = %d', [$pageB]);
            $saveAuditBefore = $this->actionCount('HW_PAGE_SAVE');
            $saveDenialBefore = $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT');
            $body = ['client_revision' => 1, 'stroke_data' => 'W10='];
            $missingSave = $this->handwritingError(fn () => App::handwritingService()->savePage($this->doctorA, $this->missingId('cpms_handwriting_pages'), $body, '00000000-0000-4000-8000-000000000001'));
            $foreignSave = $this->handwritingError(fn () => App::handwritingService()->savePage($this->doctorA, $pageB, $body, '00000000-0000-4000-8000-000000000002'));
            $this->assertHandwritingParity($missingSave, $foreignSave);
            self::assertSame($pageStateBefore, App::db()->fetchRow('SELECT id, client_revision, version, stroke_data, stroke_count FROM ' . App::db()->table('cpms_handwriting_pages') . ' WHERE id = %d', [$pageB]));
            self::assertSame($saveAuditBefore, $this->actionCount('HW_PAGE_SAVE'));
            self::assertSame($saveDenialBefore, $this->actionCount('FORBIDDEN_ACCESS_ATTEMPT'));
        } finally {
            \ClinicCore\Application\Visits\VisitService::setTestNowUtc(null);
        }
    }

    private function addNote(int $actor, int $visit, string $content, string $category = 'clinical_note'): array
    {
        return App::clinicalService()->addNote($actor, $visit, [
            'category' => $category,
            'visibility' => 'patient_visible',
            'content_text' => $content,
        ]);
    }

    private function clinicalError(callable $operation): ClinicalException
    {
        try {
            $operation();
        } catch (ClinicalException $error) {
            return $error;
        }
        self::fail('Expected clinical missing-object exception.');
    }

    private function visitError(callable $operation): VisitException
    {
        try {
            $operation();
        } catch (VisitException $error) {
            return $error;
        }
        self::fail('Expected visit missing-object exception.');
    }

    private function handwritingError(callable $operation): HandwritingException
    {
        try {
            $operation();
        } catch (HandwritingException $error) {
            return $error;
        }
        self::fail('Expected handwriting missing-object exception.');
    }

    private function assertClinicalParity(ClinicalException $missing, ClinicalException $foreign): void
    {
        self::assertSame(404, $missing->httpStatus);
        self::assertSame('CLINIC_NOT_FOUND', $missing->errorCode);
        self::assertSame($missing->httpStatus, $foreign->httpStatus);
        self::assertSame($missing->errorCode, $foreign->errorCode);
        self::assertSame($missing->getMessage(), $foreign->getMessage());
        self::assertSame($missing->data, $foreign->data);
    }

    private function assertVisitParity(VisitException $missing, VisitException $foreign): void
    {
        self::assertSame(404, $missing->httpStatus);
        self::assertSame('CLINIC_NOT_FOUND', $missing->errorCode);
        self::assertSame($missing->httpStatus, $foreign->httpStatus);
        self::assertSame($missing->errorCode, $foreign->errorCode);
        self::assertSame($missing->getMessage(), $foreign->getMessage());
        self::assertSame($missing->data, $foreign->data);
    }

    private function assertHandwritingParity(HandwritingException $missing, HandwritingException $foreign): void
    {
        self::assertSame(404, $missing->httpStatus);
        self::assertSame('CLINIC_NOT_FOUND', $missing->errorCode);
        self::assertSame($missing->httpStatus, $foreign->httpStatus);
        self::assertSame($missing->errorCode, $foreign->errorCode);
        self::assertSame($missing->getMessage(), $foreign->getMessage());
        self::assertSame($missing->data, $foreign->data);
    }

    private function insertOrganization(): int
    {
        global $wpdb;
        $key = bin2hex(random_bytes(4));
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_organizations', ['name' => 'Remaining ' . $key, 'slug' => 'remaining-' . $key, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        return (int) $wpdb->insert_id;
    }

    private function insertClinic(string $tag): int
    {
        global $wpdb;
        $key = bin2hex(random_bytes(4));
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_clinics', ['organization_id' => $this->organization, 'name' => $tag, 'slug' => $tag . '-' . $key, 'timezone' => 'Asia/Tehran', 'created_at' => $now, 'updated_at' => $now]);
        return (int) $wpdb->insert_id;
    }

    private function insertLocation(int $clinic): int
    {
        global $wpdb;
        $key = bin2hex(random_bytes(4));
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_locations', ['clinic_id' => $clinic, 'name' => 'Location ' . $key, 'slug' => 'location-' . $key, 'timezone' => 'Asia/Tehran', 'is_primary' => 1, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        return (int) $wpdb->insert_id;
    }

    private function makeUser(string $login, string $role): int
    {
        $suffix = bin2hex(random_bytes(4));
        $name = $login . $suffix;
        $id = (int) wp_create_user($name, 'pass-12345', $name . '@test.local');
        get_userdata($id)->set_role($role);
        $this->users[] = $id;
        return $id;
    }

    private function insertClinician(int $clinic, int $user, string $name): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_clinicians', ['clinic_id' => $clinic, 'full_name' => $name, 'wp_user_id' => $user, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        return (int) $wpdb->insert_id;
    }

    private function insertPatient(int $clinic, string $tag): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $key = bin2hex(random_bytes(4));
        $wpdb->insert($wpdb->prefix . 'cpms_patients', ['clinic_id' => $clinic, 'mrn' => 'MR-' . $tag . '-' . $key, 'first_name' => 'Test', 'last_name' => $key, 'mobile' => '0912' . (string) random_int(100000000, 999999999), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        return (int) $wpdb->insert_id;
    }

    private function insertVisit(int $clinic, int $location, int $clinician, int $patient, string $status): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->insert($wpdb->prefix . 'cpms_visits', ['clinic_id' => $clinic, 'location_id' => $location, 'clinician_id' => $clinician, 'patient_id' => $patient, 'source' => 'walk_in', 'status' => $status, 'visit_date' => gmdate('Y-m-d'), 'check_in_at' => $now, 'waiting_since' => $now, 'active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        return (int) $wpdb->insert_id;
    }

    private function insertAppointment(int $clinic, int $location, int $patient, int $clinician): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $local = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tehran'));
        $date = $local->format('Y-m-d');
        $time = '18:00:00';
        $end = (new \DateTimeImmutable($date . ' ' . $time, new \DateTimeZone('Asia/Tehran')))->add(new \DateInterval('PT20M'))->format('H:i:s');
        $wpdb->insert($wpdb->prefix . 'cpms_schedule_slots', ['clinic_id' => $clinic, 'location_id' => $location, 'clinician_id' => $clinician, 'slot_date' => $date, 'slot_time' => $time, 'duration_min' => 20, 'capacity' => 1, 'booked_count' => 0, 'held_count' => 0, 'is_open' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $slot = (int) $wpdb->insert_id;
        $wpdb->insert($wpdb->prefix . 'cpms_appointments', ['clinic_id' => $clinic, 'location_id' => $location, 'reference_code' => 'ACR-' . bin2hex(random_bytes(5)), 'patient_id' => $patient, 'clinician_id' => $clinician, 'slot_id' => $slot, 'slot_date' => $date, 'slot_time' => $time, 'duration_min' => 20, 'slot_end_time' => $end, 'status' => 'confirmed', 'is_walkin_express' => 0, 'confirmed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        return (int) $wpdb->insert_id;
    }

    private function setNowForCheckIn(): void
    {
        $today = new \DateTimeImmutable('today 08:00:00', new \DateTimeZone('Asia/Tehran'));
        \ClinicCore\Application\Visits\VisitService::setTestNowUtc($today->setTimezone(new \DateTimeZone('UTC')));
    }

    private function switchClinic(int $clinic): void
    {
        App::replaceExplicitScope(ClinicScope::forClinic($clinic));
    }

    private function missingId(string $table): int
    {
        return (int) App::db()->fetchValue('SELECT COALESCE(MAX(id), 0) + 10000 FROM ' . App::db()->table($table));
    }

    private function relatedRows(string $table, int $id, string $column): array
    {
        return App::db()->fetchAll('SELECT * FROM ' . App::db()->table($table) . ' WHERE ' . $column . ' = %d ORDER BY id', [$id]);
    }

    private function actionCount(string $action): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s', [$action]);
    }

    private function visitSnapshot(int $visit): ?array
    {
        return App::db()->fetchRow('SELECT id, clinic_id, location_id, patient_id, clinician_id, status, active FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visit]);
    }

    private function appointmentSnapshot(int $appointment): ?array
    {
        return App::db()->fetchRow('SELECT id, clinic_id, patient_id, clinician_id, status FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d', [$appointment]);
    }

    private function validDrug(): array
    {
        return ['generic_name' => 'Amoxicillin', 'brand_name' => null, 'strength' => '500mg', 'form' => 'capsule', 'dose' => '1 capsule', 'frequency' => 'twice daily', 'route' => 'oral', 'duration_days' => 7, 'instructions' => 'with food'];
    }

    private function purgeFixtures(): void
    {
        global $wpdb;
        if ($this->clinicA <= 0 || $this->clinicB <= 0) {
            return;
        }
        $a = $this->clinicA;
        $b = $this->clinicB;
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_clinical_note_versions WHERE note_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinical_notes WHERE clinic_id IN (%d, %d))', $a, $b));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_handwriting_pages WHERE document_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_handwriting_documents WHERE clinic_id IN (%d, %d))', $a, $b));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_prescription_items WHERE prescription_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_prescriptions WHERE clinic_id IN (%d, %d))', $a, $b));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_visit_status_history WHERE visit_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_visits WHERE clinic_id IN (%d, %d))', $a, $b));
        foreach (['cpms_audit_logs', 'cpms_clinical_notes', 'cpms_handwriting_documents', 'cpms_prescriptions'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE clinic_id IN (%d, %d)', $a, $b));
        }
        foreach (['cpms_appointments', 'cpms_schedule_slots'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE clinic_id IN (%d, %d)', $a, $b));
        }
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_clinician_locations WHERE clinician_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinicians WHERE clinic_id IN (%d, %d))', $a, $b));
        foreach (['cpms_visits', 'cpms_clinicians', 'cpms_patients', 'cpms_locations'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE clinic_id IN (%d, %d)', $a, $b));
        }
        foreach (['cpms_membership_capabilities', 'cpms_membership_locations'] as $table) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . $table . ' WHERE membership_id IN (SELECT id FROM ' . $wpdb->prefix . 'cpms_clinic_memberships WHERE clinic_id IN (%d, %d))', $a, $b));
        }
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_clinic_memberships WHERE clinic_id IN (%d, %d)', $a, $b));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id IN (%d, %d)', $a, $b));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->prefix . 'cpms_organizations WHERE id = %d', $this->organization));
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
        foreach ($this->users as $user) {
            wp_delete_user($user);
        }
    }
}
