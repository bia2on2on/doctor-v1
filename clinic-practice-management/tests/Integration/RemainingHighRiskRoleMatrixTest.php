<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Remaining high-risk read and write REST role cells for staff and custom roles.
 * Existing feature tests cover successful flows; these cells pin the role gate.
 */
final class RemainingHighRiskRoleMatrixTest extends WP_UnitTestCase
{
    private const DENIAL = [
        'code' => 'CLINIC_PERMISSION_DENIED',
        'message' => 'دسترسی ندارید',
        'data' => ['status' => 403],
    ];
    /** @var array<string,int> */
    private array $actors = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        wp_set_current_user(0);
        add_role('cpms_rhm_no_caps', 'Role matrix no capabilities', ['read' => true]);
        $this->actors['secretary'] = $this->makeMember(
            RolesAndCapabilities::ROLE_SECRETARY,
            RolesAndCapabilities::ROLE_SECRETARY
        );
        $this->actors['doctor'] = $this->makeMember(
            RolesAndCapabilities::ROLE_DOCTOR,
            RolesAndCapabilities::ROLE_DOCTOR
        );
        $this->actors['accountant'] = $this->makeMember(
            RolesAndCapabilities::ROLE_ACCOUNTANT,
            RolesAndCapabilities::ROLE_ACCOUNTANT
        );
        $this->actors['manager'] = $this->makeMember(
            RolesAndCapabilities::ROLE_MANAGER,
            RolesAndCapabilities::ROLE_MANAGER
        );
        $this->actors['custom'] = $this->makeMember('cpms_rhm_no_caps', 'cpms_rhm_no_caps');
        $this->actors['subscriber'] = $this->makeMember('subscriber', 'subscriber');
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        App::resetScope();
        remove_role('cpms_rhm_no_caps');
        parent::tearDown();
    }

    private function makeMember(string $wpRole, string $membershipRole): int
    {
        $id = (int) self::factory()->user->create(['role' => $wpRole]);
        cpms_test_seed_membership($id, 1, $membershipRole);
        return $id;
    }

    /** @param array<string,mixed> $body */
    private function request(string $method, string $route, string $actor, array $body = []): WP_REST_Response
    {
        wp_set_current_user($this->actors[$actor]);
        $request = new WP_REST_Request($method, $route);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', '1');
        if ($body !== []) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);
        return $response;
    }

    private function assertUniformDenied(WP_REST_Response $response, string $label): void
    {
        self::assertSame(403, $response->get_status(), $label . ' status');
        self::assertSame(wp_json_encode(self::DENIAL), wp_json_encode($response->get_data()), $label . ' body');
    }

    private function denyPatientRead(string $actor): void
    {
        $response = $this->request('GET', '/clinic/v1/patients/987654321', $actor);
        $this->assertUniformDenied($response, 'patient read ' . $actor);
    }

    private function denyExportList(string $actor): void
    {
        $response = $this->request('GET', '/clinic/v1/reports/exports', $actor);
        $this->assertUniformDenied($response, 'export list ' . $actor);
    }

    private function denyHandwritingCreate(string $actor): void
    {
        $table = App::db()->table('cpms_handwriting_documents');
        $before = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . $table);
        $this->assertUniformDenied(
            $this->request('POST', '/clinic/v1/handwriting/documents', $actor, ['visit_id' => 1, 'pages' => []]),
            'handwriting create ' . $actor
        );
        $after = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . $table);
        self::assertSame($before, $after, $actor . ' denial leaves handwriting rows unchanged');
    }

    /**
     * Reached guard: RestBase::permCap() requires PATIENT_READ.
     * Fails without: removing the route capability check exposes a patient lookup to an unauthorized accountant.
     */
    public function testPatientReadDeniedForAccountant(): void
    {
        $this->denyPatientRead('accountant');
    }

    /**
     * Reached guard: RestBase::permCap() requires PATIENT_READ.
     * Fails without: removing the route capability check exposes a patient lookup to a role with no CPMS capability.
     */
    public function testPatientReadDeniedForCustomRole(): void
    {
        $this->denyPatientRead('custom');
    }

    /**
     * Reached guard: RestBase::permCap() requires PATIENT_READ.
     * Fails without: removing the route capability check exposes a patient lookup to a subscriber.
     */
    public function testPatientReadDeniedForSubscriber(): void
    {
        $this->denyPatientRead('subscriber');
    }

    /**
     * Reached guard: ReportsController::permScopedOrGlobal() requires REPORT_READ and EXPORT.
     * Fails without: removing EXPORT enforcement lets a manager enumerate report exports.
     */
    public function testExportListDeniedForManager(): void
    {
        $this->denyExportList('manager');
    }

    /**
     * Reached guard: ReportsController::permScopedOrGlobal() requires REPORT_READ and EXPORT.
     * Fails without: removing EXPORT enforcement lets a doctor enumerate report exports.
     */
    public function testExportListDeniedForDoctor(): void
    {
        $this->denyExportList('doctor');
    }

    /**
     * Reached guard: ReportsController::permScopedOrGlobal() requires REPORT_READ and EXPORT.
     * Fails without: removing the route capability gate lets a secretary enumerate report exports.
     */
    public function testExportListDeniedForSecretary(): void
    {
        $this->denyExportList('secretary');
    }

    /**
     * Reached guard: ReportsController::permScopedOrGlobal() requires REPORT_READ and EXPORT.
     * Fails without: removing the route capability gate lets a role with no CPMS capability enumerate report exports.
     */
    public function testExportListDeniedForCustomRole(): void
    {
        $this->denyExportList('custom');
    }

    /**
     * Reached guard: RestBase::permCap() requires NOTE_CREATE.
     * Fails without: removing NOTE_CREATE enforcement lets an accountant create a handwriting document.
     */
    public function testHandwritingCreateDeniedForAccountant(): void
    {
        $this->denyHandwritingCreate('accountant');
    }

    /**
     * Reached guard: RestBase::permCap() requires NOTE_CREATE.
     * Fails without: removing NOTE_CREATE enforcement lets a manager create a handwriting document.
     */
    public function testHandwritingCreateDeniedForManager(): void
    {
        $this->denyHandwritingCreate('manager');
    }

    /**
     * Reached guard: RestBase::permCap() requires NOTE_CREATE.
     * Fails without: removing NOTE_CREATE enforcement lets a secretary create a handwriting document.
     */
    public function testHandwritingCreateDeniedForSecretary(): void
    {
        $this->denyHandwritingCreate('secretary');
    }

    /**
     * Reached guard: RestBase::permCap() requires NOTE_CREATE.
     * Fails without: removing NOTE_CREATE enforcement lets a role with no CPMS
     * capability create a handwriting document.
     */
    public function testHandwritingCreateDeniedForCustomRole(): void
    {
        $this->denyHandwritingCreate('custom');
    }

    /**
     * Reached guard: RestBase::permCap() requires NOTE_CREATE.
     * Fails without: removing NOTE_CREATE enforcement lets a subscriber create a handwriting document.
     */
    public function testHandwritingCreateDeniedForSubscriber(): void
    {
        $this->denyHandwritingCreate('subscriber');
    }
}
