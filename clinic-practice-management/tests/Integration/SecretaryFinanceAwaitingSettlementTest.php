<?php
/**
 * D1 — the secretary finance tab «در انتظار تسویه» must list finished visits and
 * offer the issuing control only for a visit with no active invoice.
 *
 * The tab's data source is GET /clinic/v1/secretary/awaiting (QUEUE_READ, the same
 * authority and the same trusted Clinic/Location-day resolution as
 * /secretary/today). The live queue projection is asserted unchanged here, so the
 * fix did not widen queue[].
 */
declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class SecretaryFinanceAwaitingSettlementTest extends WP_UnitTestCase
{
    private const NS = 'clinic/v1';

    private const TIMEZONE = 'Asia/Tehran';

    private int $clinic = 0;

    private int $location = 0;

    private int $clinician = 0;

    private int $patient = 0;

    private int $secretary = 0;

    private string $date = '';

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $this->clinic = $this->insertClinic();
        $this->location = $this->insertLocation($this->clinic);
        $this->clinician = $this->insertClinician($this->clinic);
        $this->patient = $this->insertPatient($this->clinic);

        // A pinned instant, so the Location-local operational day is deterministic.
        $instant = new \DateTimeImmutable('2026-12-12 09:00:00', new \DateTimeZone('UTC'));
        VisitService::setTestNowUtc($instant);
        $this->date = $instant->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('Y-m-d');

        $this->secretary = $this->makeUser('d1_secretary', 'cpms_secretary');
        cpms_test_seed_membership($this->secretary, $this->clinic, 'cpms_secretary');
    }

    protected function tearDown(): void
    {
        VisitService::setTestNowUtc(null);
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        parent::tearDown();
    }

    /**
     * A finished visit with no invoice is listed with its issuing control; a visit
     * that carries an invoice is listed as settlement-only and not as issuable; the
     * live queue still carries neither of them.
     */
    public function testAwaitingTabListsFinishedVisitsAndDoesNotReofferInvoicedOnes(): void
    {
        $awaitingInvoice = $this->insertVisit($this->date, 'consultation_completed');
        $alreadyInvoiced = $this->insertVisit($this->date, 'awaiting_payment');
        $completedInvoiced = $this->insertVisit($this->date, 'consultation_completed');
        $stillWaiting = $this->insertVisit($this->date, 'waiting');

        $invoiceId = $this->insertInvoice($alreadyInvoiced);
        self::assertGreaterThan(0, $invoiceId, 'fixture: the invoiced visit carries an active invoice');
        $completedInvoiceId = $this->insertInvoice($completedInvoiced);
        self::assertGreaterThan(0, $completedInvoiceId, 'fixture: the finished visit carries an active invoice');
        // A voided invoice is not an active one — it must not hide the issuing control.
        $voidedInvoice = $this->insertInvoice($awaitingInvoice, 'voided');
        self::assertGreaterThan(0, $voidedInvoice);

        wp_set_current_user($this->secretary);
        $headers = ['X-CPMS-Clinic-Id' => (string) $this->clinic];

        $awaiting = $this->dispatch('GET', '/' . self::NS . '/secretary/awaiting', $headers);
        self::assertSame(200, $awaiting->get_status(), 'the finance tab data source answers — ' . $this->errorCode($awaiting));

        $byId = [];
        foreach ($this->visitsOf($awaiting) as $row) {
            $byId[(int) $row['id']] = $row;
        }

        self::assertArrayHasKey($awaitingInvoice, $byId, 'a finished visit is listed');
        self::assertFalse($byId[$awaitingInvoice]['has_invoice'], 'a voided invoice does not count as an active one');
        self::assertNull($byId[$awaitingInvoice]['invoice_id']);
        self::assertSame('consultation_completed', $byId[$awaitingInvoice]['status']);
        self::assertSame('D1 Patient', $byId[$awaitingInvoice]['patient_name']);
        self::assertSame('D1 Doctor', $byId[$awaitingInvoice]['clinician_name']);

        self::assertArrayHasKey($alreadyInvoiced, $byId, 'the invoiced visit stays on the settlement list');
        self::assertTrue($byId[$alreadyInvoiced]['has_invoice'], 'the invoiced visit is not offered a second issuance');
        self::assertSame($invoiceId, $byId[$alreadyInvoiced]['invoice_id']);
        self::assertSame('awaiting_payment', $byId[$alreadyInvoiced]['status']);

        self::assertArrayHasKey($completedInvoiced, $byId, 'a finished visit keeps its place once invoiced');
        self::assertTrue($byId[$completedInvoiced]['has_invoice'], 'the invoice decides, not the status');
        self::assertSame($completedInvoiceId, $byId[$completedInvoiced]['invoice_id']);

        self::assertArrayNotHasKey($stillWaiting, $byId, 'a live queue row is not a finance row');

        // The live queue projection this fix must not change.
        $today = $this->dispatch('GET', '/' . self::NS . '/secretary/today', $headers);
        self::assertSame(200, $today->get_status(), 'the live queue still answers — ' . $this->errorCode($today));
        $queueIds = array_map(
            static fn (array $visit): int => (int) $visit['id'],
            $this->visitsOf($today, 'queue')
        );
        self::assertSame([$stillWaiting], $queueIds, 'queue[] still carries exactly the live statuses');
    }

    /** The route is bound to the trusted Clinic of the request, not to the seeded one. */
    public function testAwaitingTabIsBoundToTheRequestClinic(): void
    {
        $otherClinic = $this->insertClinic();
        $this->insertVisit($this->date, 'consultation_completed');

        wp_set_current_user($this->secretary);
        $response = $this->dispatch('GET', '/' . self::NS . '/secretary/awaiting', ['X-CPMS-Clinic-Id' => (string) $otherClinic]);

        self::assertSame(
            403,
            $response->get_status(),
            'a Clinic the actor holds no membership in is refused — ' . $this->errorCode($response)
        );
        self::assertSame([], $this->visitsOf($response), 'no row of the other Clinic leaks into the answer');
    }

    /** An actor without cpms_queue_read is refused, exactly like the live queue route. */
    public function testAwaitingTabRequiresTheSameQueueAuthority(): void
    {
        $this->insertVisit($this->date, 'consultation_completed');
        // An accountant holds finance authority in this Clinic but not cpms_queue_read.
        $outsider = $this->makeUser('d1_accountant', 'cpms_accountant');
        cpms_test_seed_membership($outsider, $this->clinic, 'cpms_accountant');
        wp_set_current_user($outsider);

        $denied = $this->dispatch('GET', '/' . self::NS . '/secretary/awaiting', ['X-CPMS-Clinic-Id' => (string) $this->clinic]);
        self::assertSame(403, $denied->get_status(), 'queue authority is required — ' . $this->errorCode($denied));
    }

    // ================= Fixtures =================

    private function insertOrganization(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_organizations', [
            'name'       => 'D1 org ' . bin2hex(random_bytes(3)),
            'slug'       => 'd1-org-' . bin2hex(random_bytes(4)),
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
            'name'            => 'D1 Clinic',
            'slug'            => 'd1-clinic-' . bin2hex(random_bytes(4)),
            'timezone'        => self::TIMEZONE,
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
            'name'       => 'D1 Location',
            'slug'       => 'd1-location-' . bin2hex(random_bytes(4)),
            'timezone'   => self::TIMEZONE,
            'is_primary' => 1,
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return (int) $wpdb->insert_id;
    }

    private function insertClinician(int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_clinicians', [
            'clinic_id'  => $clinicId,
            'full_name'  => 'D1 Doctor',
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return (int) $wpdb->insert_id;
    }

    private function insertPatient(int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id'  => $clinicId,
            'mrn'        => 'D1-' . bin2hex(random_bytes(4)),
            'first_name' => 'D1',
            'last_name'  => 'Patient',
            'mobile'     => '09' . random_int(1000000000, 9999999999),
            'status'     => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return (int) $wpdb->insert_id;
    }

    private function insertVisit(string $date, string $status): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_visits', [
            'clinic_id'    => $this->clinic,
            'location_id'  => $this->location,
            'clinician_id' => $this->clinician,
            'patient_id'   => $this->patient,
            'source'       => 'walk_in',
            'status'       => $status,
            'visit_date'   => $date,
            'check_in_at'  => $now,
            'active'       => 1,
            'created_at'   => $now,
            'updated_at'   => $now,
        ]));

        return (int) $wpdb->insert_id;
    }

    private function insertInvoice(int $visitId, string $status = 'partial'): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'cpms_invoices', [
            'clinic_id'            => $this->clinic,
            'location_id'          => $this->location,
            'invoice_number'       => 'D1-' . bin2hex(random_bytes(4)),
            'patient_id'           => $this->patient,
            'visit_id'             => $visitId,
            'status'               => $status,
            'subtotal'             => '1000.00',
            'total'                => '1000.00',
            'currency'             => 'IRR',
            'paid_amount'          => '0.00',
            'balance'              => '1000.00',
            'issued_by_wp_user_id' => $this->secretary,
            'created_at'           => $now,
            'updated_at'           => $now,
        ]));

        return (int) $wpdb->insert_id;
    }

    private function makeUser(string $login, string $role): int
    {
        $id = (int) wp_create_user($login . '_' . bin2hex(random_bytes(3)), 'test-password-123', $login . '@test.local');
        self::assertGreaterThan(0, $id);
        get_userdata($id)->set_role($role);

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function visitsOf(WP_REST_Response $response, string $key = 'visits'): array
    {
        $data = $response->get_data();
        $payload = is_array($data) && array_key_exists('data', $data) ? $data['data'] : $data;
        if (!is_array($payload) || !isset($payload[$key]) || !is_array($payload[$key])) {
            return [];
        }

        return array_values($payload[$key]);
    }

    private function errorCode(WP_REST_Response $response): string
    {
        $data = $response->get_data();

        return (string) (is_array($data) ? ($data['code'] ?? '') : '');
    }

    /** @param array<string, string> $headers */
    private function dispatch(string $method, string $route, array $headers): WP_REST_Response
    {
        $request = new WP_REST_Request($method, $route);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }

        return rest_do_request($request);
    }
}
