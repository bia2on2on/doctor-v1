<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;

/**
 * Client regression for Phase 8 Slice 3 patient chooser send gate.
 *
 * Covers A-E deterministically on the JS source (no WP, no DB):
 *  A. 0 links + stale session patient id: B1 must NOT send patient_id
 *  B. 1 link + stale session patient id: B1 must NOT send patient_id
 *  C. N links + stale non-member id: storage cleared, B1 not sent until valid selection
 *  D. N links + valid current option: B1 contains exactly that patient_id
 *  E. successful B2: patient-selection session key removed
 *
 * The JS is the source of truth for these; the test asserts the source
 * contains the required gate, validation against current DOM options,
 * and storage-lifetime rules. The browser harness (pilot-slice3-chooser.py)
 * proves the same on a real Chromium + WordPress.
 */
final class PublicBookingJsSendGateTest extends TestCase
{
    private string $js;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 3) . '/assets/js/cpms-public-booking.js';
        self::assertFileExists($path, 'public booking JS must exist');
        $this->js = (string) file_get_contents($path);
        self::assertNotSame('', $this->js);
    }

    public function testUsesSessionStorageNotLocalStorageForPatientSelection(): void
    {
        // Storage lifetime: keep sessionStorage, not localStorage for patient chooser.
        // JS uses PATIENT_STORAGE_KEY = 'cpms-patient-selection:' + clinic_id and sessionStorage with that key.
        self::assertStringContainsString("PATIENT_STORAGE_KEY = 'cpms-patient-selection:'", $this->js, 'patient selection key must be sessionStorage with clinic suffix');
        self::assertStringContainsString("sessionStorage.getItem(PATIENT_STORAGE_KEY", $this->js, 'patient selection must read from sessionStorage via PATIENT_STORAGE_KEY');
        self::assertStringContainsString("sessionStorage.setItem(PATIENT_STORAGE_KEY", $this->js, 'patient selection must write to sessionStorage via PATIENT_STORAGE_KEY');
        self::assertStringContainsString("sessionStorage.removeItem(PATIENT_STORAGE_KEY", $this->js, 'patient selection must clear via sessionStorage via PATIENT_STORAGE_KEY');
        // No localStorage for patient selection (booking-selection is unrelated and lives in sessionStorage).
        $localPatient = substr_count($this->js, "localStorage.getItem('cpms-patient-selection:");
        self::assertSame(0, $localPatient, 'must not use localStorage for patient selection (sessionStorage only)');
        $localSet = substr_count($this->js, "localStorage.setItem('cpms-patient-selection:");
        self::assertSame(0, $localSet, 'must not use localStorage for patient selection');
        $localRemove = substr_count($this->js, "localStorage.removeItem('cpms-patient-selection:");
        self::assertSame(0, $localRemove, 'must not use localStorage for patient selection');
        $localKey = substr_count($this->js, "localStorage.getItem(PATIENT_STORAGE_KEY");
        self::assertSame(0, $localKey, 'must not use localStorage for patient selection key');
    }

    public function testGateExistsAndUsesCurrentDomOptionsAsAuthority(): void
    {
        // Required rule: patient_id may be sent ONLY IF N>1 chooser exists, has options, and id is among current rendered options.
        self::assertStringContainsString('function getPatientIdForB1', $this->js, 'send gate function must exist');
        self::assertStringContainsString('function isPatientOptionValid', $this->js, 'option-validation helper must exist');
        self::assertStringContainsString('function clearStoredPatientId', $this->js, 'clear helper must exist');
        self::assertStringContainsString('function getValidatedStoredPatientId', $this->js, 'validated read must exist');
        // Gate must check chooser presence and options length, and validate against current DOM.
        self::assertStringContainsString('!patientChooser || patientOptions.length === 0', $this->js, 'gate must handle 0/1 case (no chooser)');
        self::assertStringContainsString('isPatientOptionValid', $this->js, 'gate must validate against current options');
        // beginHold must use the gate, not direct stored/selected.
        self::assertStringContainsString('var pidToSend = getPatientIdForB1()', $this->js, 'beginHold must use the gated getter');
        // Do not trust storage as authority: no direct body.patient_id from getStoredPatientId without validation.
        self::assertStringNotContainsString("body.patient_id = getStoredPatientId()", $this->js, 'must not trust storage directly');
        self::assertStringNotContainsString("body.patient_id = selectedPatientId", $this->js, 'must not trust selected directly without gate');
    }

    public function testZeroAndOneLinkNoChooserClearsStaleAndSendsNothing(): void
    {
        // A & B: 0 links or 1 link => no chooser, no patient_id sent, stale cleared.
        // The JS init and getPatientIdForB1 must clear when no chooser.
        self::assertStringContainsString("if (!patientChooser || patientOptions.length === 0) {", $this->js, 'must handle no-chooser case');
        // Check that init clears stale when no chooser.
        self::assertStringContainsString("// 0 or 1 linked: no chooser — clear any stale", $this->js, 'init must clear stale for 0/1');
        // Gate must return 0 for no chooser.
        self::assertStringContainsString("return 0;", $this->js, 'gate must return 0 when no chooser');
    }

    public function testNLinksInvalidStaleIsCleared(): void
    {
        // C: N links + stale non-member id => storage cleared, B1 not sent until valid selection.
        self::assertStringContainsString('clearStoredPatientId()', $this->js, 'must clear stale');
        // getValidatedStoredPatientId must clear if not valid.
        self::assertStringContainsString("if (!isPatientOptionValid(pid)) {\n\t\t\t\tclearStoredPatientId();", $this->js, 'validated read must clear invalid');
        // setPatientSelection must not store invalid.
        self::assertStringContainsString("if (!isPatientOptionValid(nid)) {", $this->js, 'setPatientSelection must validate');
    }

    public function testNLinksValidCurrentOptionIsSent(): void
    {
        // D: N links + valid current option => B1 contains exactly that patient_id.
        // The gate must return valid cand/stored/dom when among options.
        self::assertStringContainsString("if (cand > 0 && isPatientOptionValid(cand)) {\n\t\t\t\treturn cand;", $this->js, 'must send valid selected');
        self::assertStringContainsString("if (stored > 0) {", $this->js, 'must handle stored valid');
        self::assertStringContainsString("if (isPatientOptionValid(domPid)) {", $this->js, 'must handle DOM valid');
    }

    public function testSuccessfulB2ClearsPatientSelection(): void
    {
        // E: successful B2 => patient-selection session key removed.
        // Confirm hold success must clear both booking-selection and patient-selection.
        // Find the confirmHold success block.
        self::assertStringContainsString("clearStoredSelection();\n\t\t\t\t\tclearStoredPatientId();", $this->js, 'B2 success must clear patient selection alongside booking selection');
    }

    public function testDoesNotClearUnrelatedBookingSelectionPrematurely(): void
    {
        // Do not clear the unrelated booking-selection state prematurely if still needed.
        // booking-selection is SELECT_KEY = 'cpms-public-booking:selection:v1' and is cleared only in specific flows.
        // Ensure we don't have a blanket clear of SELECT_KEY in the patient-chooser init.
        $afterChooserInit = strpos($this->js, '// Initialization: handle storage lifetime');
        $beforePanel = strpos($this->js, 'function panelState', $afterChooserInit ?: 0);
        $segment = substr($this->js, (int) $afterChooserInit, (int) $beforePanel - (int) $afterChooserInit);
        self::assertStringNotContainsString("clearStoredSelection()", $segment, 'patient init must not clear booking selection prematurely');
        self::assertStringNotContainsString("SELECT_KEY", $segment, 'patient init must not touch booking selection');
    }

    public function testLocationChoiceIsRequiredForMultipleAndBoundToQuoteAndHold(): void
    {
        self::assertStringContainsString('function collectLocations', $this->js, 'A1 must build the choice set from persisted slot Location metadata.');
        self::assertStringContainsString('availableLocations.length === 1', $this->js, 'A single available Location must be selected automatically.');
        self::assertStringContainsString('availableLocations.length > 1', $this->js, 'Multiple Locations must remain unselected until the visitor chooses.');
        self::assertStringContainsString('function renderLocationOptions', $this->js, 'The UI must present an explicit accessible selector for multiple Locations.');
        self::assertStringContainsString('payload.location_id = selectedLocationId', $this->js, 'A4 must send the selected Location only as a selector.');
        self::assertStringContainsString('body.location_id = toInt(selection.location_id)', $this->js, 'B1 must preserve the selected Location selector.');
        self::assertStringContainsString('location-picker', $this->js, 'Location selection must bind to the server-rendered picker.');
    }

    public function testNearbyAlternativesKeepTheirPersistedLocationId(): void
    {
        self::assertStringContainsString("node.setAttribute('data-location-id', String(entryLocationId))", $this->js, 'A nearby slot must carry the server-provided Location id into the A4 selector.');
        self::assertStringContainsString("location_id: toInt(slotButton.getAttribute('data-location-id'))", $this->js, 'A nearby alternative must quote against its own rendered Location.');
        self::assertStringContainsString('entryLocationId !== selectedLocationId', $this->js, 'Nearby alternatives from another Location must remain hidden.');
    }
    public function testOtpCodeStepRequiresAffirmativeProviderAcceptance(): void
    {
        self::assertStringContainsString('result.body.data.sms_sent === true', $this->js);
    }

    /**
     * Extracts the source segment of the prepareClinicSession function.
     */
    private function prepareClinicSegment(): string
    {
        $start = strpos($this->js, 'function prepareClinicSession');
        $end   = strpos($this->js, "\n\t\tfunction resetOtpStepUi", $start === false ? 0 : $start);
        self::assertNotFalse($start, 'prepareClinicSession must exist');
        self::assertNotFalse($end, 'prepareClinicSession must be followed by resetOtpStepUi');
        $segment = substr($this->js, (int) $start, $end === false ? null : (int) $end - (int) $start);
        self::assertNotSame('', $segment);

        return $segment;
    }

    public function testDifferQuotePathCallsPrepareOnceAndContinuesHold(): void
    {
        // Quote-success gate (applyVerdict): clinics differ -> prepare once, then
        // syncClinicSessionState, then beginHold exactly once; failure -> uniform message.
        self::assertStringContainsString('function prepareClinicSession(', $this->js, 'prepare helper must exist');
        self::assertStringContainsString('if (prepareClinicInFlight) {', $this->js, 'prepare must be limited to one in-flight call per action');
        self::assertStringContainsString('prepareClinicSession(lastSelection, function () {', $this->js, 'quote-success gate must route a differing session Clinic through prepare');
        self::assertStringContainsString('prepareClinicSession(selection, function () {', $this->js, 'beginHold gate must route a differing session Clinic through prepare');
        self::assertStringContainsString('beginHold(lastSelection);', $this->js, 'quote gate must continue the original action after prepare');
        self::assertStringContainsString('beginHold(selection);', $this->js, 'beginHold gate must continue the original action after prepare');
        self::assertStringContainsString('var maybePromise = syncClinicSessionState();', $this->prepareClinicSegment(), 'prepare must synchronise clinic session state after success');
        self::assertStringContainsString('if (currentSessionMatchesClinic()) {', $this->prepareClinicSegment(), 'after success the original action must only run when clinics match again');
        self::assertStringContainsString('onFailed();', $this->prepareClinicSegment(), 'mismatch after success must fall into the failure branch');
    }

    public function testPrepareFailureShowsUniformPersianMessageAndStops(): void
    {
        // Failure: the exact uniform Persian message reaches the same OTP prompt area,
        // the selection is kept (no clearStoredSelection in either failure callback),
        // and no second prepare call is made on the same user action.
        self::assertStringContainsString('آماده‌سازی مطب انتخاب‌شده انجام نشد. لطفاً دوباره با کد پیامکی وارد شوید.', $this->js, 'the uniform Persian prepare message must be shown');
        self::assertStringContainsString('promptClinicOtp(PREPARE_CLINIC_FAILED_MESSAGE);', $this->js, 'prepare failure must surface in the OTP prompt area');
        self::assertSame(2, substr_count($this->js, 'promptClinicOtp(PREPARE_CLINIC_FAILED_MESSAGE);'), 'both mismatch gates must pass the same message to the OTP prompt');
        $quoteGate  = substr($this->js, (int) strpos($this->js, 'prepareClinicSession(lastSelection'), 400);
        $beginGate  = substr($this->js, (int) strpos($this->js, 'prepareClinicSession(selection'), 400);
        self::assertStringNotContainsString('clearStoredSelection()', $quoteGate, 'quote-gate failure keeps the selection');
        self::assertStringNotContainsString('clearStoredSelection()', $beginGate, 'beginHold-gate failure keeps the selection');
        self::assertStringContainsString('if (prepareClinicInFlight) {', $this->js, 'the in-flight guard stops a second prepare on the same action');
        self::assertSame(4, substr_count($this->js, 'prepareClinicSession('), 'prepare appears as the definition, at each of the two mismatch gates, and after identity success');
    }

    public function testEqualClinicsDoNotCallPrepare(): void
    {
        // Equal clinics: the original behaviour — straight into beginHold, no prepare.
        self::assertMatchesRegularExpression(
            '#if \(currentSessionMatchesClinic\(\)\) \{\s*//[^\n]*\n\s*beginHold\(lastSelection\);#',
            $this->js,
            'quote-success gate must keep the direct beginHold branch for the same clinic'
        );
        self::assertMatchesRegularExpression(
            '#if \(!currentSessionMatchesClinic\(\)\) \{\s*prepareClinicSession\(selection,#',
            $this->js,
            'beginHold must only prepare when the session clinic differs'
        );
    }

    public function testPrepareBodyHoldsOnlyTheFiveSelectionFields(): void
    {
        $segment = $this->prepareClinicSegment();
        $bodyStart = strpos($segment, 'var body = {');
        $bodyEnd   = strpos($segment, '};', (int) $bodyStart);
        self::assertNotFalse($bodyStart, 'prepare builds a body literal');
        self::assertNotFalse($bodyEnd, 'prepare body literal closes');
        $bodyLiteral = substr($segment, (int) $bodyStart, (int) $bodyEnd - (int) $bodyStart);
        self::assertStringContainsString('clinician_id: toInt(selection.clinician_id),', $bodyLiteral, 'prepare body carries the clinician');
        self::assertStringContainsString('slot_date: selection.slot_date,', $bodyLiteral, 'prepare body carries the date');
        self::assertStringContainsString('slot_time: selection.slot_time', $bodyLiteral, 'prepare body carries the time');
        self::assertStringContainsString('body.slot_id = toInt(selection.slot_id);', $segment, 'prepare body carries the slot id');
        self::assertStringContainsString('body.location_id = toInt(selection.location_id);', $segment, 'prepare body carries the location id');
        self::assertStringNotContainsString('clinic_id', $bodyLiteral, 'prepare body must not carry a clinic id');
        self::assertStringNotContainsString('patient_id', $bodyLiteral, 'prepare body must not carry a patient id');
        self::assertStringNotContainsString('mobile', $bodyLiteral, 'prepare body must not carry a mobile');
        self::assertStringNotContainsString('national_id', $bodyLiteral, 'prepare body must not carry a national id');
        self::assertStringNotContainsString('first_name', $bodyLiteral, 'prepare body must not carry a first name');
        self::assertStringNotContainsString('last_name', $bodyLiteral, 'prepare body must not carry a last name');
        self::assertStringNotContainsString('X-CPMS-Clinic-Id', $segment, 'prepare must not select a clinic');
        self::assertStringContainsString("'X-WP-Nonce': config.nonce", $segment, 'prepare must send the nonce from config');
        self::assertStringContainsString("credentials: 'same-origin'", $segment, 'prepare rides the same session as B1');
        self::assertStringContainsString('prepare_clinic_path', $this->js, 'the publish path prepare_clinic_path must be used');
    }

    public function testClinicSessionGatePreventsCrossClinicHoldAndResetsStateOnClinicSwitch(): void
    {
        self::assertStringContainsString('function sessionMatchesClinic(', $this->js, 'pure clinic-session matcher must exist');
        self::assertStringContainsString('if (!currentSessionMatchesClinic()) {', $this->js, 'beginHold must gate on session clinic match');
        self::assertStringContainsString("code === 'CLINIC_SCOPE_REQUIRED' && hasOtpPaths", $this->js, 'B1/B2 CLINIC_SCOPE_REQUIRED must fall back to OTP prompt');
        self::assertStringContainsString('function syncClinicSessionState()', $this->js, 'discovery mode must synchronize chooser and OTP state per clinic');
    }
}
