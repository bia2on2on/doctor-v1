<?php
/**
 * D3 — the report print route must serve a printable HTML document, not a
 * JSON-encoded string.
 *
 * WordPress runs a REST response body through wp_json_encode() unless the route
 * takes over `rest_pre_serve_request` (WP 7.1.3
 * wp-includes/rest-api/class-wp-rest-server.php: the `$served` filter runs before
 * `$result = wp_json_encode(...)`). The route's own listener is therefore driven
 * here directly: it is the unit that decides what the browser receives, and
 * invoking unrelated listeners on that hook would send headers in a test process.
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

    private const PRINT_TYPE = 'avg_waiting';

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

    /** The route returns the document and takes over the serve step with it. */
    public function testPrintRouteServesTheDocumentThroughTheServeStep(): void
    {
        wp_set_current_user($this->doctor);
        $before = $this->listeners();
        $response = $this->dispatch('/' . self::NS . '/reports/' . self::PRINT_TYPE . '/print');

        self::assertSame(200, $response->get_status(), 'the authorized print route answers — ' . $this->errorCode($response));
        $document = (string) $response->get_data();
        self::assertStringStartsWith('<!DOCTYPE html>', $document, 'the response carries the document');
        self::assertStringContainsString('watermark', $document, 'the printable surface is intact');
        self::assertStringContainsString('dir="rtl"', $document, 'the document keeps its RTL direction');
        self::assertSame('text/html; charset=UTF-8', $response->get_headers()['Content-Type'] ?? null);

        $added = array_diff_key($this->listeners(), $before);
        self::assertCount(1, $added, 'the route registers exactly one serve listener');
        $key      = (string) array_key_first($added);
        $listener = $added[$key];
        self::assertSame(PHP_INT_MAX, $listener['priority'], 'the listener runs last, after the headers are sent');
        self::assertSame(4, $listener['accepted_args']);

        $level = ob_get_level();
        ob_start();
        try {
            $served = (bool) call_user_func($listener['callable'], false, $response, $this->request(), rest_get_server());
        } finally {
            $echoed = (string) ob_get_contents();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        self::assertTrue($served, 'the listener reports the request as served, so the encoder is skipped');
        self::assertSame($document, $echoed, 'the browser receives the document itself');
        self::assertStringNotContainsString('\\u003C', $echoed, 'no JSON-escaped markup');
        self::assertArrayNotHasKey($key, $this->listeners(), 'the listener detaches itself after answering');
    }

    /** A later response is not written by the listener that already answered. */
    public function testServeListenerIsOneShot(): void
    {
        wp_set_current_user($this->doctor);
        $before = $this->listeners();
        $response = $this->dispatch('/' . self::NS . '/reports/' . self::PRINT_TYPE . '/print');
        $added = array_diff_key($this->listeners(), $before);
        self::assertCount(1, $added, 'the route registered its listener');
        $listener = reset($added);

        call_user_func($listener['callable'], false, $response, $this->request(), rest_get_server());

        // Serving the same response again must not write the document a second time.
        $level = ob_get_level();
        ob_start();
        try {
            apply_filters('rest_pre_serve_request', false, $response, $this->request(), rest_get_server());
        } finally {
            $replayed = (string) ob_get_contents();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        self::assertStringNotContainsString('<!DOCTYPE html>', $replayed, 'the one-shot listener does not answer twice');
    }

    /** The same guards as before: no nonce, no capability, no document. */
    public function testPrintRouteKeepsItsCapabilityAndNonceChecks(): void
    {
        wp_set_current_user($this->doctor);
        $before = $this->listeners();
        $noNonce = $this->dispatch('/' . self::NS . '/reports/' . self::PRINT_TYPE . '/print', false);
        self::assertSame(403, $noNonce->get_status(), 'the nonce is required — ' . $this->errorCode($noNonce));
        self::assertStringNotContainsString('<!DOCTYPE html>', (string) wp_json_encode($noNonce->get_data()), 'no document without a nonce');
        self::assertSame($before, $this->listeners(), 'a refused request registers no serve listener');

        wp_set_current_user($this->outsider);
        $denied = $this->dispatch('/' . self::NS . '/reports/' . self::PRINT_TYPE . '/print');
        self::assertSame(403, $denied->get_status(), 'report authority is required — ' . $this->errorCode($denied));
        self::assertStringNotContainsString('<!DOCTYPE html>', (string) wp_json_encode($denied->get_data()), 'no document without authority');
    }

    /** The read-only type stays unreachable on print, as its contract requires. */
    public function testReadOnlyReportTypeStaysUnprintable(): void
    {
        wp_set_current_user($this->doctor);
        $before = $this->listeners();
        $response = $this->dispatch('/' . self::NS . '/reports/walk_ins_recorded/print');

        self::assertSame(404, $response->get_status(), 'a read-only type is not printable — ' . $this->errorCode($response));
        self::assertStringNotContainsString('<!DOCTYPE html>', (string) wp_json_encode($response->get_data()));
        self::assertSame($before, $this->listeners(), 'the refused type registers no serve listener');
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

    private function request(): WP_REST_Request
    {
        $request = new WP_REST_Request('GET', '/' . self::NS . '/reports/' . self::PRINT_TYPE . '/print');
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));

        return $request;
    }

    /**
     * Callbacks currently on the serve hook, keyed as WordPress keys them.
     *
     * @return array<string, array{priority: int, accepted_args: int, callable: callable}>
     */
    private function listeners(): array
    {
        global $wp_filter;
        $out = [];
        $hook = $wp_filter['rest_pre_serve_request'] ?? null;
        if (!is_object($hook) || !isset($hook->callbacks) || !is_array($hook->callbacks)) {
            return $out;
        }
        foreach ($hook->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $key => $callback) {
                $out[(string) $key] = [
                    'priority'      => (int) $priority,
                    'accepted_args' => (int) ($callback['accepted_args'] ?? 1),
                    'callable'      => $callback['function'],
                ];
            }
        }

        return $out;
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
