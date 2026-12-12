<?php
/**
 * D3 — the report print route must serve a printable HTML document, not a
 * JSON-encoded string.
 *
 * WordPress runs a REST response body through wp_json_encode() unless the route
 * serves itself through `rest_pre_serve_request` (WP 7.1.3
 * wp-includes/rest-api/class-wp-rest-server.php: the `$served` filter runs before
 * the encode). This test drives that exact step, so it fails on a route that only
 * returns the document as response data.
 */
declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class ReportsPrintHtmlDocumentTest extends WP_UnitTestCase
{
    private const NS = 'clinic/v1';

    private int $clinic = 0;

    private int $doctor = 0;

    private int $outsider = 0;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $db = App::db();
        $this->clinic = (int) $db->fetchValue('SELECT id FROM ' . $db->table('cpms_clinics') . ' ORDER BY id ASC LIMIT 1');
        self::assertGreaterThan(0, $this->clinic, 'fixture: seeded Clinic');

        $this->doctor = (int) wp_create_user('d3_doctor_' . bin2hex(random_bytes(3)), 'test-password-123', 'd3-doctor@test.local');
        get_userdata($this->doctor)->set_role('cpms_doctor');
        cpms_test_seed_membership($this->doctor, $this->clinic, 'cpms_doctor');

        $this->outsider = (int) wp_create_user('d3_outsider_' . bin2hex(random_bytes(3)), 'test-password-123', 'd3-outsider@test.local');
        get_userdata($this->outsider)->set_role('subscriber');
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        parent::tearDown();
    }

    /**
     * The route returns the document, and the serve step writes that document to
     * the browser instead of its JSON encoding.
     */
    public function testPrintRouteServesTheDocumentThroughTheServeStep(): void
    {
        wp_set_current_user($this->doctor);
        $response = $this->dispatch('/' . self::NS . '/reports/avg_waiting/print');

        self::assertSame(200, $response->get_status(), 'the authorized print route answers — ' . $this->errorCode($response));
        $document = (string) $response->get_data();
        self::assertStringStartsWith('<!DOCTYPE html>', $document, 'the response carries the document');
        self::assertStringContainsString('watermark', $document, 'the printable surface is intact');
        self::assertStringContainsString('dir="rtl"', $document, 'the document keeps its RTL direction');
        self::assertSame('text/html; charset=UTF-8', $response->get_headers()['Content-Type'] ?? null);

        // Driven as the server drives it: serve the response, then encode the
        // result only when the filter did not take it over.
        $served = false;
        $level  = ob_get_level();
        ob_start();
        try {
            $result = $this->serveFilter($response, $served);
        } finally {
            $echoed = (string) ob_get_contents();
            $this->unwindBuffers($level);
        }

        self::assertTrue($served, 'the route takes over the serve step');
        self::assertSame($document, $echoed, 'the browser receives the document itself');
        self::assertStringNotContainsString('\u003C', $echoed, 'no JSON-escaped markup');
        self::assertStringStartsWith('"', (string) wp_json_encode($result), 'the old path would have handed the document to the encoder');
    }

    /** The listener answers one serve only; a later response is written normally. */
    public function testServeListenerDetachesAfterItsResponse(): void
    {
        wp_set_current_user($this->doctor);
        $response = $this->dispatch('/' . self::NS . '/reports/avg_waiting/print');

        $level = ob_get_level();
        ob_start();
        try {
            $this->serveFilter($response, $served);
        } finally {
            $first_output = (string) ob_get_contents();
            $this->unwindBuffers($level);
        }
        self::assertTrue($served);
        self::assertStringStartsWith('<!DOCTYPE html>', $first_output);

        $level = ob_get_level();
        ob_start();
        try {
            $second = $this->serveFilter($response, $second_served);
        } finally {
            $second_output = (string) ob_get_contents();
            $this->unwindBuffers($level);
        }
        self::assertFalse($second_served, 'the listener is gone after its own response');
        self::assertSame('', $second_output, 'nothing else is written by it');
        self::assertFalse($second, 'the later response is handed back untouched');
    }

    /** The same guards as before: no nonce, no capability, no document. */
    public function testPrintRouteKeepsItsCapabilityAndNonceChecks(): void
    {
        wp_set_current_user($this->doctor);
        $noNonce = $this->dispatch('/' . self::NS . '/reports/avg_waiting/print', false);
        self::assertSame(403, $noNonce->get_status(), 'the nonce is required — ' . $this->errorCode($noNonce));
        self::assertStringNotContainsString('<!DOCTYPE html>', (string) wp_json_encode($noNonce->get_data()), 'no document without a nonce');

        wp_set_current_user($this->outsider);
        $denied = $this->dispatch('/' . self::NS . '/reports/avg_waiting/print');
        self::assertSame(403, $denied->get_status(), 'report authority is required — ' . $this->errorCode($denied));
        self::assertStringNotContainsString('<!DOCTYPE html>', (string) wp_json_encode($denied->get_data()), 'no document without authority');
    }

    /** The read-only type stays unreachable on print, as its contract requires. */
    public function testReadOnlyReportTypeStaysUnprintable(): void
    {
        wp_set_current_user($this->doctor);
        $response = $this->dispatch('/' . self::NS . '/reports/walk_ins_recorded/print');

        self::assertSame(404, $response->get_status(), 'a read-only type is not printable — ' . $this->errorCode($response));
        self::assertStringNotContainsString('<!DOCTYPE html>', (string) wp_json_encode($response->get_data()));
    }

    private function dispatch(string $route, bool $withNonce = true): WP_REST_Response
    {
        $request = new WP_REST_Request('GET', $route);
        if ($withNonce) {
            $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinic);

        return rest_do_request($request);
    }

    /**
     * The exact filter step WP_REST_Server::serve_request() performs before it
     * would JSON-encode the body.
     *
     * @return mixed the value WordPress would encode when nobody served it
     */
    private function serveFilter(WP_REST_Response $response, ?bool &$served)
    {
        $request = new WP_REST_Request('GET', '/' . self::NS . '/reports/avg_waiting/print');
        $filter  = apply_filters('rest_pre_serve_request', false, $response, $request, rest_get_server());
        $served  = true === $filter;

        return $filter;
    }

    /** Remove only the buffers this test opened, leaving a caller's own buffer in place. */
    private function unwindBuffers(int $level): void
    {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }

    private function errorCode(WP_REST_Response $response): string
    {
        $data = $response->get_data();
        if (is_array($data) && isset($data['code'])) {
            return (string) $data['code'];
        }

        return is_string($data) ? substr($data, 0, 120) : '';
    }
}
