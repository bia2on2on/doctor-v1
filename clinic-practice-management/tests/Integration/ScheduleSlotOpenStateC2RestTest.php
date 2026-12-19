<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use DateTimeImmutable;
use DateTimeZone;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * C2 — the six REST routes in front of the C1 SlotOpenStateService.
 *
 * CONTRACT UNDER TEST
 *  1. Doctor portal: GET /doctor/portal/slots/day (date), POST
 *     /doctor/portal/slots/close and POST /doctor/portal/slots/reopen
 *     (slot_ids). Reception portal: the same three under
 *     /staff/portal/reception/slots/... with an explicit clinician_id.
 *  2. Each route requires BOTH the create and the cancel capability, and
 *     denies exactly like its neighbours (anonymous, missing nonce, patient,
 *     accountant, role without the portal).
 *  3. Clinic, Location and (doctor) clinician come from the trusted bound
 *     scope only. A clinician_id sent by the Doctor is ignored; the Reception
 *     clinician_id is validated against the eligible clinicians of the bound
 *     Location.
 *  4. Success is HTTP 200 in the neighbour envelope: the day is `date` +
 *     `slots` exactly as list_day() returns them; close/reopen answer the
 *     applied ids plus a `refused` list of {slot_id, code, message}. A
 *     refusal is an ANSWER, not an HTTP error.
 *  5. Persian messages are fixed per code (the Doctor and the Reception
 *     variant differ only for has_booking).
 *  6. Malformed input (more than 100 ids, a non-positive id, a bad date) is a
 *     generic 422 CLINIC_VALIDATION_FAILED and changes nothing.
 *  7. No patient name, mobile or national id in a response.
 *
 * FIXTURE RULES: dynamic Organization/Clinic/Location/Clinician ids, durable
 * memberships through the production primitive, an explicit weekly schedule
 * row per subject day (so list_day() reports the produced grid), and normal
 * cases at least two days ahead. Only the `past` case reads today's
 * Location-local clock.
 */
final class ScheduleSlotOpenStateC2RestTest extends WP_UnitTestCase
{
    /** Location/Clinic timezone used by the fixtures of this suite. */
    private const TZ = 'Asia/Tehran';

    private const REST_NS = 'clinic/v1';

    private const DOCTOR_DAY    = '/' . self::REST_NS . '/doctor/portal/slots/day';
    private const DOCTOR_CLOSE  = '/' . self::REST_NS . '/doctor/portal/slots/close';
    private const DOCTOR_REOPEN = '/' . self::REST_NS . '/doctor/portal/slots/reopen';

    private const STAFF_DAY    = '/' . self::REST_NS . '/staff/portal/reception/slots/day';
    private const STAFF_CLOSE  = '/' . self::REST_NS . '/staff/portal/reception/slots/close';
    private const STAFF_REOPEN = '/' . self::REST_NS . '/staff/portal/reception/slots/reopen';

    /** The ONLY keys one listed slot may carry. */
    private const SLOT_KEYS = [ 'id', 'time', 'duration_min', 'capacity', 'booked_count', 'held_count', 'is_open', 'state' ];

    /** The ONLY state codes the list may report. */
    private const STATES = [ 'free', 'booked', 'held', 'closed', 'past' ];

    /** The ONLY keys one refused entry may carry. */
    private const REFUSED_KEYS = [ 'slot_id', 'code', 'message' ];

    /** Fixed Persian messages of the Doctor portal. */
    private const MSG_DOCTOR = [
        'has_booking'     => 'این ساعت نوبت دارد؛ از منشی بخواهید اول لغو کند',
        'has_hold'        => 'این ساعت در حال رزرو است؛ چند دقیقه بعد دوباره تلاش کنید',
        'past'            => 'این ساعت گذشته است',
        'not_found'       => 'این ساعت پیدا نشد',
        'already_closed'  => 'این ساعت از قبل بسته است',
        'already_open'    => 'این ساعت از قبل باز است',
        'not_in_schedule' => 'این ساعت دیگر در برنامهٔ هفتگی نیست و باز نمی‌شود',
    ];

    /** Fixed Persian messages of the Reception portal (has_booking differs). */
    private const MSG_STAFF = [
        'has_booking'     => 'این ساعت نوبت دارد؛ ابتدا نوبت را لغو کنید',
        'has_hold'        => 'این ساعت در حال رزرو است؛ چند دقیقه بعد دوباره تلاش کنید',
        'past'            => 'این ساعت گذشته است',
        'not_found'       => 'این ساعت پیدا نشد',
        'already_closed'  => 'این ساعت از قبل بسته است',
        'already_open'    => 'این ساعت از قبل باز است',
        'not_in_schedule' => 'این ساعت دیگر در برنامهٔ هفتگی نیست و باز نمی‌شود',
    ];

    /** Organization ids created by the running test (purged in tearDown). */
    private array $organizations = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        App::migrations()->migrate();
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        $_GET     = [];
        $_POST    = [];
        $_REQUEST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        $this->purgeRows();
        parent::tearDown();
    }

    // ==================================================================
    // D1 — the Doctor day route answers the produced grid of the day.
    // ==================================================================

    public function testD1_DoctorDayAnswersDateAndStateCodedSlots(): void
    {
        $fx   = $this->stage('d1');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);

        wp_set_current_user($fx['doctor']);
        $res = $this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], $this->scopeHeaders($fx['clinic'], $fx['locA']));

        self::assertSame(200, $res->get_status(), 'D1: the day route answers 200, got ' . $res->get_status() . '/' . $this->errCode($res));
        $data = $this->payload($res);

        self::assertSame([ 'date', 'slots' ], array_keys($data), 'D1: the envelope carries the date and the slots and nothing else');
        self::assertSame($date, (string) $data['date'], 'D1: the answered date is the requested date');
        self::assertCount(4, $data['slots'], 'D1: the produced grid of the seeded day is listed');
        self::assertSame(array_values($ids), array_column($data['slots'], 'id'), 'D1: the listed ids are the rows of that day, ordered by start');

        foreach ($data['slots'] as $slot) {
            self::assertSame(self::SLOT_KEYS, array_keys($slot), 'D1: one slot carries the list_day keys only');
            self::assertContains($slot['state'], self::STATES, 'D1: the state is one of the five codes');
        }

        self::assertSame([ 'free', 'free', 'free', 'free' ], array_column($data['slots'], 'state'), 'D1: empty rows ahead of the clock are free');
        self::assertSame([ '10:00', '10:30', '11:00', '11:30' ], array_column($data['slots'], 'time'), 'D1: the listed starts are the produced starts');
    }

    // ==================================================================
    // D2 — the three routes deny exactly like their neighbours.
    // ==================================================================

    public function testD2_DoctorSlotRoutesDenyWithoutBothCapabilities(): void
    {
        $fx      = $this->stage('d2');
        $date    = $this->localDate('+2 days');
        $ids     = $this->seedDay($fx, $date);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);
        $slot    = (int) $ids['10:00'];

        $routes = [
            'day'    => [ 'GET', self::DOCTOR_DAY, [ 'date' => $date ] ],
            'close'  => [ 'POST', self::DOCTOR_CLOSE, [ 'slot_ids' => [ $slot ] ] ],
            'reopen' => [ 'POST', self::DOCTOR_REOPEN, [ 'slot_ids' => [ $slot ] ] ],
        ];

        foreach ($routes as $label => $spec) {
            [ $method, $route, $params ] = $spec;

            wp_set_current_user(0);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers), 'D2 anonymous ' . $label);

            wp_set_current_user($fx['doctor']);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers, false), 'D2 missing-nonce ' . $label);

            wp_set_current_user($fx['patient']);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers), 'D2 patient ' . $label);

            wp_set_current_user($fx['accountant']);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers), 'D2 accountant ' . $label);

            wp_set_current_user($fx['secretary']);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers), 'D2 secretary (no Doctor portal) ' . $label);
        }

        self::assertSame(1, (int) $this->slotRow($slot)['is_open'], 'D2: each denial is side-effect free');
    }

    public function testD2b_DoctorSlotRoutesNeedTheCancelCapabilityToo(): void
    {
        $fx      = $this->stage('d2b');
        $date    = $this->localDate('+2 days');
        $ids     = $this->seedDay($fx, $date);
        $slot    = (int) $ids['10:00'];
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        $membership = App::membership_service()->membership_for($fx['clinic'], $fx['doctor']);
        self::assertNotNull($membership, 'precondition: the doctor membership exists');
        $membershipId = (int) $membership['id'];

        wp_set_current_user($fx['doctor']);
        self::assertSame(
            200,
            $this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], $headers)->get_status(),
            'precondition: with both capabilities the day route answers'
        );

        App::membership_service()->set_capability($membershipId, RolesAndCapabilities::APPT_CANCEL, 'deny');

        $this->assertDenied($this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], $headers), 'D2b day without the cancel capability');
        $this->assertDenied($this->dispatch('POST', self::DOCTOR_CLOSE, [ 'slot_ids' => [ $slot ] ], $headers), 'D2b close without the cancel capability');
        $this->assertDenied($this->dispatch('POST', self::DOCTOR_REOPEN, [ 'slot_ids' => [ $slot ] ], $headers), 'D2b reopen without the cancel capability');
        self::assertSame(1, (int) $this->slotRow($slot)['is_open'], 'D2b: the denial is side-effect free');

        App::membership_service()->remove_capability($membershipId, RolesAndCapabilities::APPT_CANCEL);
    }

    // ==================================================================
    // D3 — scope and clinician identity come from the trusted context.
    // ==================================================================

    public function testD3_DoctorScopeAndClinicianComeFromTheTrustedContextOnly(): void
    {
        $fx   = $this->stage('d3');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);
        $slot = (int) $ids['10:00'];

        wp_set_current_user($fx['doctor']);

        $noLocation = $this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], [ 'X-CPMS-Clinic-Id' => (string) $fx['clinic'] ]);
        self::assertSame(400, $noLocation->get_status(), 'D3: the Doctor portal does not infer a sole Location');
        self::assertSame('CLINIC_SCOPE_REQUIRED', $this->errCode($noLocation), 'D3: missing Location is CLINIC_SCOPE_REQUIRED');

        $noClinic = $this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], [ 'X-CPMS-Location-Id' => (string) $fx['locA'] ]);
        self::assertSame(400, $noClinic->get_status(), 'D3: Location does not establish Clinic');
        self::assertSame('CLINIC_SCOPE_REQUIRED', $this->errCode($noClinic), 'D3: missing Clinic is CLINIC_SCOPE_REQUIRED');

        $foreignClinic = $this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], $this->scopeHeaders($fx['clinicF'], $fx['locF']));
        self::assertContains($foreignClinic->get_status(), [ 403, 404 ], 'D3: a Clinic the clinician does not hold is denied');

        // A clinician_id in the request is a selector the Doctor portal ignores.
        $withParam = $this->dispatch(
            'GET',
            self::DOCTOR_DAY,
            [
                'date'         => $date,
                'clinician_id' => $fx['clinician2'],
            ],
            $this->scopeHeaders($fx['clinic'], $fx['locA'])
        );
        self::assertSame(200, $withParam->get_status(), 'D3: the day route still answers, got ' . $withParam->get_status() . '/' . $this->errCode($withParam));
        self::assertSame(
            array_values($ids),
            array_column($this->payload($withParam)['slots'], 'id'),
            'D3: the answered rows are the ones of the server-derived clinician, not of the requested id'
        );

        $closeWithParam = $this->dispatch(
            'POST',
            self::DOCTOR_CLOSE,
            [
                'slot_ids'     => [ $slot ],
                'clinician_id' => $fx['clinician2'],
            ],
            $this->scopeHeaders($fx['clinic'], $fx['locA'])
        );
        self::assertSame(200, $closeWithParam->get_status(), 'D3: close with a foreign clinician_id still works on the own row');
        self::assertSame([ $slot ], $this->payload($closeWithParam)['closed'], 'D3: the own row is closed');
        self::assertSame(0, (int) $this->slotRow($slot)['is_open'], 'D3: the own row is durably closed');
    }

    // ==================================================================
    // D4 — closing a free row, and the list of the day reflecting it.
    // ==================================================================

    public function testD4_DoctorClosesFreeSlotAndListReflectsClosed(): void
    {
        $fx   = $this->stage('d4');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);
        $slot = (int) $ids['10:30'];
        $kept = (int) $ids['10:00'];

        wp_set_current_user($fx['doctor']);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);
        $res     = $this->dispatch('POST', self::DOCTOR_CLOSE, [ 'slot_ids' => [ $slot ] ], $headers);

        self::assertSame(200, $res->get_status(), 'D4: close answers 200, got ' . $res->get_status() . '/' . $this->errCode($res));
        $data = $this->payload($res);
        self::assertSame([ 'closed', 'refused' ], array_keys($data), 'D4: the envelope carries closed and refused only');
        self::assertSame([ $slot ], $data['closed'], 'D4: the applied id is answered');
        self::assertSame([], $data['refused'], 'D4: a free row is not refused');

        self::assertSame(0, (int) $this->slotRow($slot)['is_open'], 'D4: the durable is_open flag is 0');
        self::assertSame(1, (int) $this->slotRow($kept)['is_open'], 'D4: the other rows of the day are untouched');

        $list  = $this->payload($this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], $headers));
        $state = array_column($list['slots'], 'state', 'id');
        self::assertSame('closed', $state[ $slot ] ?? null, 'D4: the list reports the closed row');
        self::assertSame('free', $state[ $kept ] ?? null, 'D4: the list still reports its neighbour as free');
    }

    // ==================================================================
    // D5 — reopening the closed row restores it to the list.
    // ==================================================================

    public function testD5_DoctorReopensClosedSlotAndListReflectsFree(): void
    {
        $fx   = $this->stage('d5');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);
        $slot = (int) $ids['11:00'];

        wp_set_current_user($fx['doctor']);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        $closed = $this->dispatch('POST', self::DOCTOR_CLOSE, [ 'slot_ids' => [ $slot ] ], $headers);
        self::assertSame(200, $closed->get_status(), 'D5 precondition: the row is closed');
        self::assertSame([ $slot ], $this->payload($closed)['closed'], 'D5 precondition: the row is closed');

        $res = $this->dispatch('POST', self::DOCTOR_REOPEN, [ 'slot_ids' => [ $slot ] ], $headers);
        self::assertSame(200, $res->get_status(), 'D5: reopen answers 200, got ' . $res->get_status() . '/' . $this->errCode($res));
        $data = $this->payload($res);
        self::assertSame([ 'reopened', 'refused' ], array_keys($data), 'D5: the envelope carries reopened and refused only');
        self::assertSame([ $slot ], $data['reopened'], 'D5: the applied id is answered');
        self::assertSame([], $data['refused'], 'D5: a closed row inside the schedule is not refused');
        self::assertSame(1, (int) $this->slotRow($slot)['is_open'], 'D5: the durable is_open flag is 1 again');

        $list  = $this->payload($this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], $headers));
        $state = array_column($list['slots'], 'state', 'id');
        self::assertSame('free', $state[ $slot ] ?? null, 'D5: the list reports the row as free again');
    }

    // ==================================================================
    // D6 — each refusal is an answer (HTTP 200) with its own message.
    // ==================================================================

    public function testD6_DoctorRefusalsAreAnswersNotErrors(): void
    {
        $fx   = $this->stage('d6');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);

        $booked        = (int) $ids['10:00'];
        $held          = (int) $ids['10:30'];
        $alreadyClosed = (int) $ids['11:00'];
        $openRow       = (int) $ids['11:30'];

        $this->setSlotCounters($booked, 1, 0);
        $this->setSlotCounters($held, 0, 1);
        $this->closeRowDirectly($alreadyClosed);

        // A row behind the Location clock — the only case reading today's clock.
        $pastMoment = $this->localNow()->modify('-90 minutes');
        $past       = $this->insertSlot($fx['clinic'], $fx['locA'], $fx['clinician'], $pastMoment->format('Y-m-d'), $pastMoment->format('H:i:s'));

        wp_set_current_user($fx['doctor']);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        $cases = [
            'has_booking'    => [ self::DOCTOR_CLOSE, $booked ],
            'has_hold'       => [ self::DOCTOR_CLOSE, $held ],
            'past'           => [ self::DOCTOR_CLOSE, $past ],
            'not_found'      => [ self::DOCTOR_CLOSE, 999999999 ],
            'already_closed' => [ self::DOCTOR_CLOSE, $alreadyClosed ],
            'already_open'   => [ self::DOCTOR_REOPEN, $openRow ],
        ];

        foreach ($cases as $code => $case) {
            [ $route, $id ] = $case;
            $res = $this->dispatch('POST', $route, [ 'slot_ids' => [ $id ] ], $headers);

            self::assertSame(200, $res->get_status(), 'D6 ' . $code . ': a refusal is an answer, got ' . $res->get_status() . '/' . $this->errCode($res));
            $data = $this->payload($res);
            self::assertSame([], $data[ self::DOCTOR_CLOSE === $route ? 'closed' : 'reopened' ], 'D6 ' . $code . ': nothing is applied');
            self::assertCount(1, $data['refused'], 'D6 ' . $code . ': exactly one refusal');
            $entry = $data['refused'][0];
            self::assertSame(self::REFUSED_KEYS, array_keys($entry), 'D6 ' . $code . ': a refusal carries slot_id, code and message only');
            self::assertSame($id, (int) $entry['slot_id'], 'D6 ' . $code . ': the refused id is answered');
            self::assertSame($code, (string) $entry['code'], 'D6 ' . $code . ': the refusal code is answered');
            self::assertSame(self::MSG_DOCTOR[ $code ], (string) $entry['message'], 'D6 ' . $code . ': the Doctor message of that code is answered');
        }

        self::assertSame(1, (int) $this->slotRow($booked)['booked_count'], 'D6: the busy row keeps its booking');
        self::assertSame(1, (int) $this->slotRow($booked)['is_open'], 'D6: the busy row keeps its flag');
        self::assertSame(1, (int) $this->slotRow($held)['held_count'], 'D6: the held row keeps its hold');
        self::assertSame(0, (int) $this->slotRow($alreadyClosed)['is_open'], 'D6: the closed row stays closed');
        self::assertSame(1, (int) $this->slotRow($openRow)['is_open'], 'D6: the open row stays open');
        self::assertSame(1, (int) $this->slotRow($past)['is_open'], 'D6: the past row stays open');
    }

    // ==================================================================
    // D7 — one batch applies the free rows and refuses the busy ones.
    // ==================================================================

    public function testD7_DoctorMixedBatchAppliesOnlyTheFreeRows(): void
    {
        $fx   = $this->stage('d7');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);

        $free  = (int) $ids['10:00'];
        $busy  = (int) $ids['11:00'];
        $this->setSlotCounters($busy, 1, 0);

        wp_set_current_user($fx['doctor']);
        $res = $this->dispatch(
            'POST',
            self::DOCTOR_CLOSE,
            [ 'slot_ids' => [ $free, $busy ] ],
            $this->scopeHeaders($fx['clinic'], $fx['locA'])
        );

        self::assertSame(200, $res->get_status(), 'D7: a mixed batch answers 200');
        $data = $this->payload($res);
        self::assertSame([ $free ], $data['closed'], 'D7: only the free row is applied');
        self::assertCount(1, $data['refused'], 'D7: the busy row is refused');
        self::assertSame($busy, (int) $data['refused'][0]['slot_id'], 'D7: the refused id is the busy row');
        self::assertSame('has_booking', (string) $data['refused'][0]['code'], 'D7: the refusal code is has_booking');
        self::assertSame(0, (int) $this->slotRow($free)['is_open'], 'D7: the free row is durably closed');
        self::assertSame(1, (int) $this->slotRow($busy)['is_open'], 'D7: the busy row is untouched');
    }

    // ==================================================================
    // D8 — a row the weekly schedule no longer produces is not reopened.
    // ==================================================================

    public function testD8_DoctorReopenOutsideTheWeeklyScheduleIsRefused(): void
    {
        $fx   = $this->stage('d8');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);
        $slot = (int) $ids['11:30'];

        wp_set_current_user($fx['doctor']);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        $closed = $this->dispatch('POST', self::DOCTOR_CLOSE, [ 'slot_ids' => [ $slot ] ], $headers);
        self::assertSame([ $slot ], $this->payload($closed)['closed'], 'D8 precondition: the row is closed');

        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'DELETE FROM ' . $wpdb->prefix . 'cpms_schedule WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL
            $fx['clinic'],
            $fx['locA'],
            $fx['clinician']
        ));

        $res = $this->dispatch('POST', self::DOCTOR_REOPEN, [ 'slot_ids' => [ $slot ] ], $headers);
        self::assertSame(200, $res->get_status(), 'D8: the refusal is an answer');
        $data = $this->payload($res);
        self::assertSame([], $data['reopened'], 'D8: nothing is reopened');
        self::assertSame('not_in_schedule', (string) $data['refused'][0]['code'], 'D8: the code is not_in_schedule');
        self::assertSame(self::MSG_DOCTOR['not_in_schedule'], (string) $data['refused'][0]['message'], 'D8: the message of that code is answered');
        self::assertSame(0, (int) $this->slotRow($slot)['is_open'], 'D8: the row stays closed');
    }

    // ==================================================================
    // D9 — malformed input is a generic 422 and changes nothing.
    // ==================================================================

    public function testD9_DoctorMalformedInputIsGeneric422AndChangesNothing(): void
    {
        $fx   = $this->stage('d9');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);
        $slot = (int) $ids['10:00'];

        wp_set_current_user($fx['doctor']);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        $tooMany = range(1, 101);
        $cases   = [
            'more than 100 ids' => [ 'slot_ids' => $tooMany ],
            'a zero id'         => [ 'slot_ids' => [ 0 ] ],
            'a negative id'     => [ 'slot_ids' => [ -5 ] ],
            'a non-numeric id'  => [ 'slot_ids' => [ 'abc' ] ],
            'an empty list'     => [ 'slot_ids' => [] ],
        ];

        foreach ($cases as $label => $params) {
            foreach ([ self::DOCTOR_CLOSE, self::DOCTOR_REOPEN ] as $route) {
                $res = $this->dispatch('POST', $route, $params, $headers);
                self::assertSame(422, $res->get_status(), 'D9 ' . $label . ' on ' . $route . ': got ' . $res->get_status() . '/' . $this->errCode($res));
                self::assertSame('CLINIC_VALIDATION_FAILED', $this->errCode($res), 'D9 ' . $label . ': the generic code is answered');
                $message = $this->errMessage($res);
                self::assertNotSame('', $message, 'D9 ' . $label . ': a short Persian message is answered');
                self::assertStringNotContainsString('slot', strtolower($message), 'D9 ' . $label . ': the message leaks no internals');
            }
        }

        $badDate = $this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => '2026-02-31' ], $headers);
        self::assertSame(422, $badDate->get_status(), 'D9: a malformed date is 422, got ' . $badDate->get_status() . '/' . $this->errCode($badDate));
        self::assertSame('CLINIC_VALIDATION_FAILED', $this->errCode($badDate), 'D9: the generic code is answered for a bad date');

        self::assertSame(1, (int) $this->slotRow($slot)['is_open'], 'D9: nothing is closed by a rejected call');
        self::assertSame(0, $this->countClosedSlots($fx['clinic'], $fx['locA'], $date, $fx['clinician']), 'D9: the day holds no closed row after a rejected call');
    }

    // ==================================================================
    // D10 — no patient data in an answer, and no cross-clinician write.
    // ==================================================================

    public function testD10_DoctorAnswersCarryNoPatientDataAndStayInOwnClinician(): void
    {
        $fx   = $this->stage('d10');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);
        $slot = (int) $ids['10:00'];

        // A patient of the Clinic with a unique name, mobile and national id.
        $this->insertPatient($fx['clinic'], 'ZzNoPhiD10');

        // A row of ANOTHER clinician at the same Location and date.
        $other = $this->insertSlot($fx['clinic'], $fx['locA'], $fx['clinician2'], $date, '10:00:00');

        wp_set_current_user($fx['doctor']);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        $list = $this->payload($this->dispatch('GET', self::DOCTOR_DAY, [ 'date' => $date ], $headers));
        $json = (string) wp_json_encode($list);
        self::assertStringNotContainsString('ZzNoPhiD10', $json, 'D10: no patient name in the day answer');
        self::assertStringNotContainsString('0915', $json, 'D10: no mobile in the day answer');
        self::assertStringNotContainsString('national_id', $json, 'D10: no national id key in the day answer');
        self::assertNotContains($other, array_column($list['slots'], 'id'), 'D10: the day answer of a clinician does not list another clinician rows');

        $res  = $this->dispatch('POST', self::DOCTOR_CLOSE, [ 'slot_ids' => [ $slot, $other ] ], $headers);
        $data = $this->payload($res);
        self::assertSame([ $slot ], $data['closed'], 'D10: only the own clinician row is applied');
        self::assertSame('not_found', (string) $data['refused'][0]['code'], 'D10: another clinician row is not found in this tenant');
        self::assertSame(1, (int) $this->slotRow($other)['is_open'], 'D10: another clinician row is untouched');

        $closeJson = (string) wp_json_encode($data);
        self::assertStringNotContainsString('ZzNoPhiD10', $closeJson, 'D10: no patient name in the close answer');
        self::assertStringNotContainsString('0915', $closeJson, 'D10: no mobile in the close answer');
    }

    // ==================================================================
    // S1 — the Reception day route answers the produced grid.
    // ==================================================================

    public function testS1_ReceptionDayAnswersDateAndStateCodedSlots(): void
    {
        $fx   = $this->stage('s1');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);

        wp_set_current_user($fx['secretary']);
        $res = $this->dispatch(
            'GET',
            self::STAFF_DAY,
            [
                'clinician_id' => $fx['clinician'],
                'date'         => $date,
            ],
            $this->scopeHeaders($fx['clinic'], $fx['locA'])
        );

        self::assertSame(200, $res->get_status(), 'S1: the day route answers 200, got ' . $res->get_status() . '/' . $this->errCode($res));
        $data = $this->payload($res);
        self::assertSame([ 'date', 'slots' ], array_keys($data), 'S1: the envelope carries the date and the slots and nothing else');
        self::assertSame($date, (string) $data['date'], 'S1: the answered date is the requested date');
        self::assertSame(array_values($ids), array_column($data['slots'], 'id'), 'S1: the listed ids are the rows of that clinician day');

        foreach ($data['slots'] as $slot) {
            self::assertSame(self::SLOT_KEYS, array_keys($slot), 'S1: one slot carries the list_day keys only');
            self::assertContains($slot['state'], self::STATES, 'S1: the state is one of the five codes');
        }
    }

    // ==================================================================
    // S2 — denials, and the clinician_id validated exactly like the
    //      existing Reception slots route.
    // ==================================================================

    public function testS2_ReceptionSlotRoutesDenyAndValidateTheClinician(): void
    {
        $fx      = $this->stage('s2');
        $date    = $this->localDate('+2 days');
        $ids     = $this->seedDay($fx, $date);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);
        $slot    = (int) $ids['10:00'];

        $routes = [
            'day'    => [ 'GET', self::STAFF_DAY, [ 'clinician_id' => $fx['clinician'], 'date' => $date ] ],
            'close'  => [ 'POST', self::STAFF_CLOSE, [ 'clinician_id' => $fx['clinician'], 'slot_ids' => [ $slot ] ] ],
            'reopen' => [ 'POST', self::STAFF_REOPEN, [ 'clinician_id' => $fx['clinician'], 'slot_ids' => [ $slot ] ] ],
        ];

        foreach ($routes as $label => $spec) {
            [ $method, $route, $params ] = $spec;

            wp_set_current_user(0);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers), 'S2 anonymous ' . $label);

            wp_set_current_user($fx['secretary']);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers, false), 'S2 missing-nonce ' . $label);

            wp_set_current_user($fx['patient']);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers), 'S2 patient ' . $label);

            wp_set_current_user($fx['accountant']);
            $this->assertDenied($this->dispatch($method, $route, $params, $headers), 'S2 accountant ' . $label);
        }

        wp_set_current_user($fx['secretary']);

        $missing = $this->dispatch('GET', self::STAFF_DAY, [ 'date' => $date ], $headers);
        self::assertSame(400, $missing->get_status(), 'S2: a missing clinician_id is a 400 boundary failure, got ' . $missing->get_status() . '/' . $this->errCode($missing));

        $foreign = $this->dispatch(
            'GET',
            self::STAFF_DAY,
            [
                'clinician_id' => $fx['clinicianF'],
                'date'         => $date,
            ],
            $headers
        );
        self::assertSame(404, $foreign->get_status(), 'S2: a clinician of another Clinic is not found');
        self::assertSame('CLINIC_NOT_FOUND', $this->errCode($foreign), 'S2: the code matches the existing Reception slots route');

        self::assertSame(1, (int) $this->slotRow($slot)['is_open'], 'S2: each denial is side-effect free');
    }

    public function testS2b_ReceptionSlotRoutesNeedTheCancelCapabilityToo(): void
    {
        $fx      = $this->stage('s2b');
        $date    = $this->localDate('+2 days');
        $ids     = $this->seedDay($fx, $date);
        $slot    = (int) $ids['10:00'];
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        $membership = App::membership_service()->membership_for($fx['clinic'], $fx['secretary']);
        self::assertNotNull($membership, 'precondition: the secretary membership exists');
        $membershipId = (int) $membership['id'];

        wp_set_current_user($fx['secretary']);
        self::assertSame(
            200,
            $this->dispatch('GET', self::STAFF_DAY, [ 'clinician_id' => $fx['clinician'], 'date' => $date ], $headers)->get_status(),
            'precondition: with both capabilities the day route answers'
        );

        App::membership_service()->set_capability($membershipId, RolesAndCapabilities::APPT_CANCEL, 'deny');

        $this->assertDenied($this->dispatch('GET', self::STAFF_DAY, [ 'clinician_id' => $fx['clinician'], 'date' => $date ], $headers), 'S2b day without the cancel capability');
        $this->assertDenied(
            $this->dispatch('POST', self::STAFF_CLOSE, [ 'clinician_id' => $fx['clinician'], 'slot_ids' => [ $slot ] ], $headers),
            'S2b close without the cancel capability'
        );
        self::assertSame(1, (int) $this->slotRow($slot)['is_open'], 'S2b: the denial is side-effect free');

        App::membership_service()->remove_capability($membershipId, RolesAndCapabilities::APPT_CANCEL);
    }

    // ==================================================================
    // S3 — closing and reopening from Reception, with its own message.
    // ==================================================================

    public function testS3_ReceptionClosesAndReopensAndUsesItsOwnBookingMessage(): void
    {
        $fx   = $this->stage('s3');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);

        $free = (int) $ids['10:00'];
        $busy = (int) $ids['10:30'];
        $this->setSlotCounters($busy, 1, 0);

        wp_set_current_user($fx['secretary']);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        $closed = $this->dispatch(
            'POST',
            self::STAFF_CLOSE,
            [
                'clinician_id' => $fx['clinician'],
                'slot_ids'     => [ $free ],
            ],
            $headers
        );
        self::assertSame(200, $closed->get_status(), 'S3: close answers 200, got ' . $closed->get_status() . '/' . $this->errCode($closed));
        $data = $this->payload($closed);
        self::assertSame([ 'closed', 'refused' ], array_keys($data), 'S3: the envelope carries closed and refused only');
        self::assertSame([ $free ], $data['closed'], 'S3: the free row is applied');
        self::assertSame(0, (int) $this->slotRow($free)['is_open'], 'S3: the durable is_open flag is 0');

        $refused = $this->dispatch(
            'POST',
            self::STAFF_CLOSE,
            [
                'clinician_id' => $fx['clinician'],
                'slot_ids'     => [ $busy ],
            ],
            $headers
        );
        self::assertSame(200, $refused->get_status(), 'S3: a refusal is an answer');
        $refusedData = $this->payload($refused);
        self::assertSame(self::REFUSED_KEYS, array_keys($refusedData['refused'][0]), 'S3: a refusal carries slot_id, code and message only');
        self::assertSame('has_booking', (string) $refusedData['refused'][0]['code'], 'S3: the code is has_booking');
        self::assertSame(self::MSG_STAFF['has_booking'], (string) $refusedData['refused'][0]['message'], 'S3: the Reception message of has_booking is answered');

        $reopened = $this->dispatch(
            'POST',
            self::STAFF_REOPEN,
            [
                'clinician_id' => $fx['clinician'],
                'slot_ids'     => [ $free ],
            ],
            $headers
        );
        self::assertSame(200, $reopened->get_status(), 'S3: reopen answers 200');
        $reopenData = $this->payload($reopened);
        self::assertSame([ 'reopened', 'refused' ], array_keys($reopenData), 'S3: the envelope carries reopened and refused only');
        self::assertSame([ $free ], $reopenData['reopened'], 'S3: the closed row is reopened');
        self::assertSame(1, (int) $this->slotRow($free)['is_open'], 'S3: the durable is_open flag is 1 again');

        $list  = $this->payload($this->dispatch('GET', self::STAFF_DAY, [ 'clinician_id' => $fx['clinician'], 'date' => $date ], $headers));
        $state = array_column($list['slots'], 'state', 'id');
        self::assertSame('free', $state[ $free ] ?? null, 'S3: the day answer reports the reopened row as free');
        self::assertSame('booked', $state[ $busy ] ?? null, 'S3: the day answer reports the busy row as booked');
    }

    // ==================================================================
    // S4 — validation, tenant isolation and no patient data.
    // ==================================================================

    public function testS4_ReceptionValidationIsolationAndNoPatientData(): void
    {
        $fx   = $this->stage('s4');
        $date = $this->localDate('+2 days');
        $ids  = $this->seedDay($fx, $date);
        $slot = (int) $ids['10:00'];

        $this->insertPatient($fx['clinic'], 'ZzNoPhiS4');

        wp_set_current_user($fx['secretary']);
        $headers = $this->scopeHeaders($fx['clinic'], $fx['locA']);

        foreach ([ 'more than 100 ids' => range(1, 101), 'a zero id' => [ 0 ], 'a non-numeric id' => [ 'abc' ] ] as $label => $list ) {
            $res = $this->dispatch(
                'POST',
                self::STAFF_CLOSE,
                [
                    'clinician_id' => $fx['clinician'],
                    'slot_ids'     => $list,
                ],
                $headers
            );
            self::assertSame(422, $res->get_status(), 'S4 ' . $label . ': got ' . $res->get_status() . '/' . $this->errCode($res));
            self::assertSame('CLINIC_VALIDATION_FAILED', $this->errCode($res), 'S4 ' . $label . ': the generic code is answered');
        }

        $badDate = $this->dispatch('GET', self::STAFF_DAY, [ 'clinician_id' => $fx['clinician'], 'date' => '2026-02-31' ], $headers);
        self::assertSame(422, $badDate->get_status(), 'S4: a malformed date is 422');
        self::assertSame('CLINIC_VALIDATION_FAILED', $this->errCode($badDate), 'S4: the generic code is answered for a bad date');

        // The same id under ANOTHER clinician of the same Location is not found.
        $other = $this->insertSlot($fx['clinic'], $fx['locA'], $fx['clinician2'], $date, '10:00:00');
        $res   = $this->dispatch(
            'POST',
            self::STAFF_CLOSE,
            [
                'clinician_id' => $fx['clinician'],
                'slot_ids'     => [ $other ],
            ],
            $headers
        );
        self::assertSame(200, $res->get_status(), 'S4: the refusal is an answer');
        $data = $this->payload($res);
        self::assertSame([], $data['closed'], 'S4: another clinician row is not applied');
        self::assertSame('not_found', (string) $data['refused'][0]['code'], 'S4: another clinician row is not found in this tenant');
        self::assertSame(1, (int) $this->slotRow($other)['is_open'], 'S4: another clinician row is untouched');

        $json = (string) wp_json_encode($data);
        self::assertStringNotContainsString('ZzNoPhiS4', $json, 'S4: no patient name in the answer');
        self::assertStringNotContainsString('0915', $json, 'S4: no mobile in the answer');
        self::assertStringNotContainsString('national_id', $json, 'S4: no national id key in the answer');

        self::assertSame(1, (int) $this->slotRow($slot)['is_open'], 'S4: the free row of the day is untouched');
    }

    // ==================================================================
    // Fixtures
    // ==================================================================

    /**
     * One Organization, one trusted Clinic with two Locations, one foreign
     * Clinic, the Doctor + a second clinician of the same Clinic, a Secretary,
     * a patient and an accountant.
     *
     * @return array<string, int>
     */
    private function stage(string $tag): array
    {
        $org = $this->insertOrg('C2R Org ' . $tag);
        $this->organizations[] = $org;

        $clinic  = $this->insertClinic('C2R Clinic ' . $tag, $org);
        $clinicF = $this->insertClinic('C2R Foreign ' . $tag, $org);
        $locA    = $this->insertLocation($clinic, 'C2R A ' . $tag, 1);
        $locB    = $this->insertLocation($clinic, 'C2R B ' . $tag, 0);
        $locF    = $this->insertLocation($clinicF, 'C2R F ' . $tag, 1);

        $doctor     = $this->makeUser('c2r_' . $tag . '_doc', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician  = $this->insertClinician('Dr C2R ' . $tag, $clinic, $doctor);
        $this->seedMembership($doctor, $clinic, 'cpms_doctor');

        $doctor2     = $this->makeUser('c2r_' . $tag . '_doc2', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician2  = $this->insertClinician('Dr C2R Two ' . $tag, $clinic, $doctor2);
        $this->seedMembership($doctor2, $clinic, 'cpms_doctor');

        $doctorF     = $this->makeUser('c2r_' . $tag . '_docf', RolesAndCapabilities::ROLE_DOCTOR);
        $clinicianF  = $this->insertClinician('Dr C2R Foreign ' . $tag, $clinicF, $doctorF);
        $this->seedMembership($doctorF, $clinicF, 'cpms_doctor');

        $secretary = $this->makeUser('c2r_' . $tag . '_sec', RolesAndCapabilities::ROLE_SECRETARY);
        $this->seedMembership($secretary, $clinic, 'cpms_secretary');

        $patient    = $this->makeUser('c2r_' . $tag . '_pat', RolesAndCapabilities::ROLE_PATIENT);
        $accountant = $this->makeUser('c2r_' . $tag . '_acc', RolesAndCapabilities::ROLE_ACCOUNTANT);
        $this->seedMembership($accountant, $clinic, 'cpms_accountant');

        $memberships = App::membership_service();
        $memberships->assign_clinician_locations($clinician, [ $locA ], $locA);
        $memberships->assign_clinician_locations($clinician2, [ $locA ], $locA);
        $memberships->assign_clinician_locations($clinicianF, [ $locF ], $locF);
        App::resetScope();

        return [
            'org'        => $org,
            'clinic'     => $clinic,
            'clinicF'    => $clinicF,
            'locA'       => $locA,
            'locB'       => $locB,
            'locF'       => $locF,
            'doctor'     => $doctor,
            'clinician'  => $clinician,
            'clinician2' => $clinician2,
            'clinicianF' => $clinicianF,
            'secretary'  => $secretary,
            'patient'    => $patient,
            'accountant' => $accountant,
        ];
    }

    /**
     * One ACTIVE weekly shift 10:00–12:00 (30 min) on the weekday of $date and
     * the four rows that shift produces on that date.
     *
     * @param array<string, int> $fx
     * @return array<string, int> start "H:i" => slot id
     */
    private function seedDay(array $fx, string $date): array
    {
        $schedule = $this->insertScheduleRow($fx['clinic'], $fx['locA'], $fx['clinician'], self::iranianDow($date), '10:00:00', '12:00:00', 30);
        self::assertGreaterThan(0, $schedule, 'precondition: the weekly schedule row is stored');

        $ids = [];
        foreach ([ '10:00:00', '10:30:00', '11:00:00', '11:30:00' ] as $time) {
            $ids[ substr($time, 0, 5) ] = $this->insertSlot($fx['clinic'], $fx['locA'], $fx['clinician'], $date, $time);
        }

        return $ids;
    }

    private function localNow(): DateTimeImmutable
    {
        return ( new DateTimeImmutable('now', new DateTimeZone('UTC')) )->setTimezone(new DateTimeZone(self::TZ));
    }

    private function localDate(string $offset): string
    {
        return $this->localNow()->modify($offset)->format('Y-m-d');
    }

    /**
     * Gregorian date → Iranian weekday (0 = شنبه … 6 = جمعه), the same mapping
     * the schedule uses.
     */
    private static function iranianDow(string $ymd): int
    {
        $map = [ 0 => 1, 1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => 6, 6 => 0 ];
        $dow = (int) ( new DateTimeImmutable($ymd . ' 12:00:00', new DateTimeZone(self::TZ)) )->format('w');

        return $map[ $dow ];
    }

    /**
     * @return array<string, string>
     */
    private function scopeHeaders(int $clinic, ?int $location = null): array
    {
        $headers = [ 'X-CPMS-Clinic-Id' => (string) $clinic ];
        if ($location !== null) {
            $headers['X-CPMS-Location-Id'] = (string) $location;
        }

        return $headers;
    }

    /**
     * @param array<string, mixed>  $params
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $route, array $params = [], array $headers = [], bool $withNonce = true): WP_REST_Response
    {
        ScopeContext::clear();
        App::resetScope();
        $request = new WP_REST_Request($method, $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        if ($withNonce) {
            $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }
        foreach ($headers as $key => $value) {
            $request->set_header($key, $value);
        }

        return rest_do_request($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(WP_REST_Response $res): array
    {
        $body = $res->get_data();
        if (is_array($body) && isset($body['data']) && is_array($body['data'])) {
            return $body['data'];
        }

        return is_array($body) ? $body : [];
    }

    private function errCode(WP_REST_Response $res): string
    {
        $body = $res->get_data();
        if ($body instanceof \WP_Error) {
            return (string) $body->get_error_code();
        }

        return (string) ( is_array($body) ? ( $body['code'] ?? '' ) : '' );
    }

    private function errMessage(WP_REST_Response $res): string
    {
        $body = $res->get_data();
        if ($body instanceof \WP_Error) {
            return (string) $body->get_error_message();
        }

        return (string) ( is_array($body) ? ( $body['message'] ?? '' ) : '' );
    }

    private function assertDenied(WP_REST_Response $res, string $label): void
    {
        self::assertContains($res->get_status(), [ 401, 403 ], $label . ': denied — got ' . $res->get_status() . '/' . $this->errCode($res));
        self::assertNotSame('rest_no_route', $this->errCode($res), $label . ': the route must exist (a denial, not a missing route)');
    }

    private function seedMembership(int $userId, int $clinicId, string $roleKey): int
    {
        return (int) cpms_test_seed_membership($userId, $clinicId, $roleKey);
    }

    // ==================================================================
    // Fixtures — durable rows
    // ==================================================================

    private function insertOrg(string $name): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $name . ' ' . $unique,
            'c2r-org-' . $unique,
            'active',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: organization inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function insertClinic(string $name, int $orgId): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $orgId,
            $name . ' ' . $unique,
            'c2r-clinic-' . $unique,
            self::TZ,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: clinic inserted (' . $wpdb->last_error . ')');
        App::resetScope();

        return $id;
    }

    private function insertLocation(int $clinicId, string $name, int $primary): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at) VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $clinicId,
            $name . ' ' . $unique,
            'c2r-loc-' . $unique,
            self::TZ,
            $primary,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: location inserted (' . $wpdb->last_error . ')');

        return $id;
    }

    private function makeUser(string $login, string $role): int
    {
        $unique = $login . '_' . bin2hex(random_bytes(3));
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@c2r.test');
        self::assertGreaterThan(0, $userId, 'precondition: wp user ' . $login);
        $user = get_userdata($userId);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $userId;
    }

    private function insertClinician(string $name, int $clinicId, int $wpUserId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $clinicId,
            $name,
            $wpUserId,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: clinician row (' . $wpdb->last_error . ')');

        return $id;
    }

    private function insertPatient(int $clinicId, string $tag): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $ok  = $wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id'  => $clinicId,
            'mrn'        => 'MR-C2R-' . strtoupper($tag) . '-' . bin2hex(random_bytes(2)),
            'first_name' => 'C2R',
            'last_name'  => $tag,
            'mobile'     => '0915' . sprintf('%07d', random_int(1000000, 9999999)),
            'status'     => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($ok, 'precondition: patient row (' . $wpdb->last_error . ')');

        return (int) $wpdb->insert_id;
    }

    private function insertScheduleRow(int $clinicId, int $locationId, int $clinicianId, int $dayOfWeek, string $start, string $end, int $durationMin): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $result = $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule (clinic_id, location_id, clinician_id, day_of_week, start_time, end_time, appointment_duration_min, slot_capacity, is_active, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %d, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $clinicId,
            $locationId,
            $clinicianId,
            $dayOfWeek,
            $start,
            $end,
            $durationMin,
            1,
            $now,
            $now
        ));
        self::assertNotFalse($result, 'precondition: schedule row (' . $wpdb->last_error . ')');

        return (int) $wpdb->insert_id;
    }

    private function insertSlot(int $clinicId, int $locationId, int $clinicianId, string $date, string $time, int $booked = 0, int $held = 0, int $isOpen = 1): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count, is_open, generated_from, created_at, updated_at) VALUES (%d, %d, %d, %s, %s, 30, 1, %d, %d, %d, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL
            $clinicId,
            $locationId,
            $clinicianId,
            $date,
            $time,
            $booked,
            $held,
            $isOpen,
            'manual',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: slot row (' . $wpdb->last_error . ')');

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function slotRow(int $id): array
    {
        $row = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d',
            [ $id ]
        );

        return is_array($row) ? $row : [];
    }

    private function setSlotCounters(int $id, int $booked, int $held): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_schedule_slots SET booked_count = %d, held_count = %d WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL
            $booked,
            $held,
            $id
        ));
    }

    private function closeRowDirectly(int $id): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_schedule_slots SET is_open = 0 WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL
            $id
        ));
    }

    private function countClosedSlots(int $clinicId, int $locationId, string $date, int $clinicianId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_schedule_slots')
            . ' WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d AND slot_date = %s AND is_open = 0',
            [ $clinicId, $locationId, $clinicianId, $date ]
        );
    }

    /**
     * Delete the rows of THIS test's Organizations through the real schema.
     */
    private function purgeRows(): void
    {
        global $wpdb;
        foreach ($this->organizations as $orgId) {
            $org = (int) $orgId;
            if ($org <= 0) {
                continue;
            }
            $clinics = 'SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org;
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_settings WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_schedule_slots WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_schedule_exceptions WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_schedule WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_patients WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE t FROM ' . $wpdb->prefix . 'cpms_clinician_locations t JOIN ' . $wpdb->prefix . 'cpms_locations l ON l.id = t.location_id JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = l.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE mc FROM ' . $wpdb->prefix . 'cpms_membership_capabilities mc JOIN ' . $wpdb->prefix . 'cpms_clinic_memberships m ON m.id = mc.membership_id JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE m FROM ' . $wpdb->prefix . 'cpms_clinic_memberships m JOIN ' . $wpdb->prefix . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinicians WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id IN (' . $clinics . ')'); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_clinics WHERE organization_id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
            $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_organizations WHERE id = ' . $org); // phpcs:ignore WordPress.DB.PreparedSQL
        }
        $this->organizations = [];
    }
}
