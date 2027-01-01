<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Tests\Integration\Fixtures\Phase2MultiLocationTemporalFixture;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * CPMS-20261224-209 — recorded owner decision: a manual no-show is refused
 * while the appointment start instant in the Location timezone is still ahead.
 *
 * The decision instant is fixed through set_decision_clock_for_tests() and the
 * fixture dates are fixed strings, so these observations do not depend on the
 * wall-clock hour of the run. The REST assertions cover the Persian message
 * that templates/staff-reception.php renders through errorMessageOf().
 */
final class ManualNoShowStartBoundary209Test extends WP_UnitTestCase
{
    use Phase2MultiLocationTemporalFixture;

    /** 15:30 Asia/Tehran; 08:00 America/New_York on the same day. */
    private const CLOCK = '2030-06-01 12:00:00';

    private const REFUSAL_TEXT = 'زمان شروع نوبت فرا نرسیده است';

    private int $secretaryId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMultiLocationTemporalFixture();
        App::resetScope();
        App::replaceExplicitScope(ClinicScope::forClinic(self::FX_T_CLINIC_ID));
        App::bookingService()->set_decision_clock_for_tests(
            static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::CLOCK, new \DateTimeZone('UTC'))
        );

        $this->secretaryId = $this->makeUser('ns209_sec');
        self::assertGreaterThan(
            0,
            cpms_test_seed_membership($this->secretaryId, self::FX_T_CLINIC_ID, 'cpms_secretary'),
            'fixture: secretary membership'
        );
        wp_set_current_user($this->secretaryId);
    }

    protected function tearDown(): void
    {
        App::bookingService()->set_decision_clock_for_tests(null);
        $this->purgeMultiLocationTemporalFixture();
        ScopeContext::clear();
        App::resetScope();
        parent::tearDown();
    }

    /** A future start is refused through the REST surface that the reception UI reads. */
    public function testManualNoShowBeforeStartIsRefusedWithPersianUiMessage(): void
    {
        $appointmentId = $this->seedAppointment(self::FX_T_LOC_A_ID, '2030-06-01', '16:00:00');

        $response = $this->dispatchNoShow($appointmentId, 'عدم مراجعه بیمار', self::FX_T_LOC_A_ID);

        self::assertSame(409, $response->get_status(), 'the start boundary must refuse HTTP 409');
        $body = (array) $response->get_data();
        self::assertSame('CLINIC_POLICY_VIOLATION', (string) ($body['code'] ?? ''), 'the established policy code');
        self::assertStringContainsString(self::REFUSAL_TEXT, (string) ($body['message'] ?? ''), 'the UI message is Persian and clear');
        self::assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', (string) ($body['message'] ?? ''), 'the UI message is Persian');

        $row = $this->appointmentRow($appointmentId);
        self::assertSame('confirmed', (string) $row['status'], 'the refusal leaves the status untouched');
        self::assertNull($row['no_show_at'], 'the refusal writes no no-show timestamp');
        self::assertSame(0, $this->auditCount($appointmentId), 'the refusal writes no audit row');
    }

    /**
     * Location C (America/New_York) 11:00 local is 15:00 UTC: future for the
     * pinned clock, but already past if the date/time were read as UTC or as
     * the Clinic timezone (Asia/Tehran). The Location timezone is authoritative.
     */
    public function testStartBoundaryIsReadInTheLocationTimezone(): void
    {
        $appointmentId = $this->seedAppointment(self::FX_T_LOC_C_ID, '2030-06-01', '11:00:00');

        $refusal = null;
        try {
            App::bookingService()->markNoShowByStaff($this->secretaryId, $appointmentId, 'عدم مراجعه بیمار');
        } catch (BookingException $e) {
            $refusal = $e;
        }

        self::assertInstanceOf(BookingException::class, $refusal, 'the Location-local future start must be refused');
        self::assertSame('CLINIC_POLICY_VIOLATION', $refusal->errorCode);
        self::assertSame(409, $refusal->httpStatus);
        self::assertStringContainsString(self::REFUSAL_TEXT, $refusal->getMessage());

        $row = $this->appointmentRow($appointmentId);
        self::assertSame('confirmed', (string) $row['status']);
        self::assertNull($row['no_show_at']);
        self::assertSame(0, $this->auditCount($appointmentId));
    }

    /** A start that has passed still commits as the manual staff decision with a reason. */
    public function testManualNoShowAfterStartStillCommitsWithReasonAndAudit(): void
    {
        $appointmentId = $this->seedAppointment(self::FX_T_LOC_A_ID, '2030-06-01', '15:00:00');
        $reason        = 'عدم حضور در ساعت مقرر';

        $response = $this->dispatchNoShow($appointmentId, $reason, self::FX_T_LOC_A_ID);

        self::assertSame(200, $response->get_status(), 'a due appointment still accepts the manual action');
        $row = $this->appointmentRow($appointmentId);
        self::assertSame('no_show', (string) $row['status']);
        self::assertNotNull($row['no_show_at'], 'the manual action stamps no_show_at');
        self::assertSame(1, $this->auditCount($appointmentId), 'the manual action is audited');
        $audit = App::db()->fetchRow(
            'SELECT actor_wp_user_id, actor_role, meta_json FROM ' . App::db()->table('cpms_audit_logs')
            . ' WHERE action = %s AND resource_id = %d ORDER BY id DESC LIMIT 1',
            ['APPOINTMENT_NO_SHOW', $appointmentId]
        );
        self::assertIsArray($audit);
        self::assertSame($this->secretaryId, (int) $audit['actor_wp_user_id'], 'the staff actor is recorded');
        self::assertStringContainsString($reason, (string) $audit['meta_json'], 'the reason is recorded');
    }

    /** The start instant itself is eligible: the guard refuses only while the start is ahead. */
    public function testManualNoShowOnTheStartBoundaryStillCommits(): void
    {
        $appointmentId = $this->seedAppointment(self::FX_T_LOC_A_ID, '2030-06-01', '15:30:00');

        $response = $this->dispatchNoShow($appointmentId, 'عدم حضور در ساعت مقرر', self::FX_T_LOC_A_ID);

        self::assertSame(200, $response->get_status(), 'a start equal to the decision instant is due');
        $row = $this->appointmentRow($appointmentId);
        self::assertSame('no_show', (string) $row['status']);
        self::assertNotNull($row['no_show_at']);
        self::assertSame(1, $this->auditCount($appointmentId));
    }

    private function seedAppointment(int $locationId, string $date, string $time): int
    {
        $slotId = $this->fxTInsertSlot($locationId, $date, $time);

        return $this->fxTInsertAppointment($locationId, $date, $time, 'confirmed', $slotId);
    }

    private function makeUser(string $login): int
    {
        $unique = $login . '_' . bin2hex(random_bytes(3));
        $id     = (int) wp_create_user($unique, 'pass-not-used-123', $unique . '@test.local');
        self::assertGreaterThan(0, $id, 'fixture: user');

        return $id;
    }

    private function dispatchNoShow(int $appointmentId, string $reason, int $locationId): WP_REST_Response
    {
        ScopeContext::clear();
        App::resetScope();
        $request = new WP_REST_Request('POST', '/clinic/v1/staff/portal/reception/appointments/' . $appointmentId . '/no-show');
        $request->set_param('reason', $reason);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) self::FX_T_CLINIC_ID);
        $request->set_header('X-CPMS-Location-Id', (string) $locationId);

        return rest_do_request($request);
    }

    /** @return array<string, mixed> */
    private function appointmentRow(int $appointmentId): array
    {
        $row = App::db()->fetchRow(
            'SELECT status, no_show_at FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d',
            [$appointmentId]
        );
        self::assertIsArray($row, 'fixture: appointment must exist');

        return $row;
    }

    private function auditCount(int $appointmentId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs')
            . ' WHERE action = %s AND resource_id = %d',
            ['APPOINTMENT_NO_SHOW', $appointmentId]
        );
    }
}
