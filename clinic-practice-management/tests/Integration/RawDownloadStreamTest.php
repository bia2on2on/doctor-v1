<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * FIX 1 — both protected stream routes deliver the stored bytes unchanged.
 *
 * The assertions run against the captured HTTP body of
 * WP_REST_Server::serve_request() (the path a browser takes), not only against
 * WP_REST_Response::get_data(), so a body that core JSON-encodes after the
 * headers were sent is visible here.
 *
 * Why each test owns a fresh REST server (CI form, one process, all classes):
 * WP_REST_Server::dispatch() pushes the request on a stack and pops it only on
 * its normal return path (wp-includes/rest-api/class-wp-rest-server.php, the
 * three array_pop() calls). A route callback that throws leaves that entry
 * behind, and serve_request() then returns false on its first guard
 * ("Refuse to start a fresh top-level REST cycle while another dispatch is
 * already in flight") without echoing anything. Earlier classes in the same
 * PHP process do exactly that — a callback exception is caught by the test —
 * so a serve routed through the shared `$wp_rest_server` produced an EMPTY
 * body here and this class failed as a whole while every other class passed.
 * setUp() therefore installs a fresh Spy_REST_Server (the WordPress test-library
 * convention, WP_Test_REST_Controller_TestCase) and re-fires `rest_api_init`,
 * so the body measured below is the body of THIS request only.
 */
final class RawDownloadStreamTest extends WP_UnitTestCase
{
    private const SHARED_STREAM = '/clinic/v1/files/%d/stream';
    private const PORTAL_STREAM = '/clinic/v1/doctor/portal/visits/%d/files/%d/stream';

    private string $storagePath;
    private int $clinicId = 1;
    private int $locationId = 0;
    private int $doctorUserId = 0;
    private int $patientId = 0;
    private int $visitId = 0;

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    /** @var object|null Server that was global before setUp() (restored in tearDown()). */
    private $previousRestServer = null;

    protected function setUp(): void
    {
        parent::setUp();

        // A fresh REST server for this test: no dispatch stack, no headers and no
        // leftover filters from earlier classes in the same PHP process (see the
        // class docblock). Re-firing rest_api_init registers the plugin routes on
        // this instance — register_rest_route() writes to the global server.
        global $wp_rest_server;
        $this->previousRestServer = $wp_rest_server ?? null;
        $wp_rest_server           = new \Spy_REST_Server();
        do_action('rest_api_init', $wp_rest_server);

        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $this->storagePath = sys_get_temp_dir() . '/cpms-rawdl-test-' . bin2hex(random_bytes(4));
        App::settings()->set('files.storage_path', $this->storagePath);
        App::settings()->set('files.max_upload_bytes', 10485760);

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                 (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
             VALUES (1, %s, "Raw", "Dl", %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'MR-RAW-DL-' . bin2hex(random_bytes(3)),
            '0912777' . random_int(1000, 9999),
            $now,
            $now
        ));
        $this->patientId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->patientId, 'fixture: patient row persisted');

        $this->doctorUserId = (int) wp_create_user('rawdl_doctor_' . bin2hex(random_bytes(3)), 'pass-12345', 'rawdl_' . bin2hex(random_bytes(3)) . '@test.local');
        $doctor = get_userdata($this->doctorUserId);
        if ($doctor !== false) {
            $doctor->set_role('cpms_doctor');
        }
        cpms_test_seed_membership($this->doctorUserId, $this->clinicId, 'cpms_doctor');

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                 (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
             VALUES (1, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'Dr RawDownload ' . $this->doctorUserId,
            $this->doctorUserId,
            $now,
            $now
        ));
        $clinicianId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $clinicianId, 'fixture: clinician row persisted');

        $this->locationId = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->clinicId
        ));
        self::assertGreaterThan(0, $this->locationId, 'fixture: primary Location of Clinic 1 exists');

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_visits
                 (clinic_id, location_id, clinician_id, patient_id, source, status, visit_date, check_in_at, created_at, updated_at)
             VALUES (1, %d, %d, %d, "walk_in", "in_consultation", %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->locationId,
            $clinicianId,
            $this->patientId,
            gmdate('Y-m-d'),
            $now,
            $now,
            $now
        ));
        $this->visitId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $this->visitId, 'fixture: visit row persisted');

        $this->serverBackup = [
            'server' => $_SERVER,
            'get'    => $_GET,
            'post'   => $_POST,
            'files'  => $_FILES,
        ];
    }

    protected function tearDown(): void
    {
        global $wp_rest_server;
        $wp_rest_server = $this->previousRestServer;

        $_SERVER = (array) ($this->serverBackup['server'] ?? []);
        $_GET    = (array) ($this->serverBackup['get'] ?? []);
        $_POST   = (array) ($this->serverBackup['post'] ?? []);
        $_FILES  = (array) ($this->serverBackup['files'] ?? []);
        wp_set_current_user(0);

        if ($this->storagePath !== '' && is_dir($this->storagePath)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storagePath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->storagePath);
        }

        parent::tearDown();
    }

    // ================= The two stream routes =================

    public function testSharedStreamBodyIsTheStoredFile(): void
    {
        $fileId = $this->uploadFile('rawdl-shared.pdf', $this->binaryContent(), null);
        $stored = $this->storedBytes($fileId);

        $result   = $this->serveStream(sprintf(self::SHARED_STREAM, $fileId));
        $body     = $result['body'];
        $response = $result['response'];

        self::assertSame(200, $response->get_status());
        self::assertSame(strlen($stored), strlen($body), 'served body length equals the stored file length');
        self::assertSame(hash('sha256', $stored), hash('sha256', $body), 'served body sha256 equals the stored file sha256');
        self::assertSame((string) strlen($stored), (string) ($response->get_headers()['Content-Length'] ?? ''), 'Content-Length matches the served body length');
        self::assertSame('%PDF', substr($body, 0, 4), 'the body starts with the stored file signature, not with a JSON quote');
        self::assertStringNotContainsString('\\u00', $body, 'the body carries no JSON escape sequence');
    }

    public function testPortalStreamBodyIsTheStoredFile(): void
    {
        $fileId = $this->uploadFile('rawdl-portal.pdf', $this->binaryContent(), $this->visitId, 'doctor_private');
        $stored = $this->storedBytes($fileId);

        $result   = $this->serveStream(sprintf(self::PORTAL_STREAM, $this->visitId, $fileId));
        $body     = $result['body'];
        $response = $result['response'];

        self::assertSame(200, $response->get_status());
        self::assertSame(strlen($stored), strlen($body), 'portal body length equals the stored file length');
        self::assertSame(hash('sha256', $stored), hash('sha256', $body), 'portal body sha256 equals the stored file sha256');
        self::assertSame((string) strlen($stored), (string) ($response->get_headers()['Content-Length'] ?? ''), 'portal Content-Length matches the served body length');
    }

    public function testErrorResponseKeepsTheNormalJsonPath(): void
    {
        $missing = 2147483647;

        $result   = $this->serveStream(sprintf(self::SHARED_STREAM, $missing));
        $body     = $result['body'];
        $response = $result['response'];
        self::assertSame(404, $response->get_status());
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded, 'a denied download keeps the REST JSON body');
        self::assertSame('CLINIC_NOT_FOUND', $decoded['code'] ?? null);
        self::assertStringContainsString(
            'application/json',
            (string) ($result['server']->sent_headers['Content-Type'] ?? ''),
            'a denied download keeps the JSON content type'
        );

        $portalResult   = $this->serveStream(sprintf(self::PORTAL_STREAM, $this->visitId, $missing));
        $portalResponse = $portalResult['response'];
        self::assertSame(404, $portalResponse->get_status());
        $portalDecoded = json_decode($portalResult['body'], true);
        self::assertIsArray($portalDecoded, 'a denied portal download keeps the REST JSON body');
        self::assertSame('CLINIC_NOT_FOUND', $portalDecoded['code'] ?? null);
    }

    public function testSecondRequestInTheSameProcessIsUnaffected(): void
    {
        $fileId = $this->uploadFile('rawdl-repeat.pdf', $this->binaryContent(), null);
        $stored = $this->storedBytes($fileId);
        $filtersBefore = has_filter('rest_pre_serve_request');

        $first = $this->serveStream(sprintf(self::SHARED_STREAM, $fileId));
        self::assertSame(200, $first['response']->get_status());
        self::assertSame(hash('sha256', $stored), hash('sha256', $first['body']), 'first serve delivers the stored bytes');
        self::assertSame($filtersBefore, has_filter('rest_pre_serve_request'), 'the one-shot filter removed itself during the first serve');

        // A later JSON response in the same PHP process keeps the normal path.
        $error = $this->serveStream(sprintf(self::SHARED_STREAM, 2147483647));
        self::assertSame(404, $error['response']->get_status());
        self::assertIsArray(json_decode($error['body'], true), 'the later JSON response is not swallowed by a leftover filter');

        // A second stream still delivers the stored bytes.
        $second = $this->serveStream(sprintf(self::SHARED_STREAM, $fileId));
        self::assertSame(200, $second['response']->get_status());
        self::assertSame(strlen($stored), strlen($second['body']), 'second serve body length equals the stored file length');
        self::assertSame(hash('sha256', $stored), hash('sha256', $second['body']), 'second serve delivers the stored bytes');
    }

    // ================= The CI failure mode =================

    /**
     * A server left mid-dispatch refuses a new serve; the stream route is immune.
     *
     * This is the exact shape of the CI failure: another class's route callback
     * threw out of WP_REST_Server::dispatch(), core never popped the request it
     * had pushed, and every later serve_request() on that instance returned false
     * with an empty body. The guard is core's, so it is asserted here directly
     * (on a throw-away instance — the shared server is never poisoned by this
     * test), and the stream route is asserted to deliver through its own server.
     */
    public function testServeIsUnaffectedByAStaleDispatchOnAnotherServer(): void
    {
        $poisoned = new \WP_REST_Server();
        $thrower  = static function ( $result ) {
            // A callback that throws leaves dispatching_requests unbalanced in core.
            throw new \RuntimeException('callback exploded mid-dispatch');
        };
        add_filter('rest_pre_dispatch', $thrower, 10, 1);
        try {
            $poisoned->dispatch(new \WP_REST_Request('GET', '/clinic/v1/health'));
        } catch (\RuntimeException $e) {
            // expected: the exception escapes dispatch() exactly as in the failing class
        } finally {
            remove_filter('rest_pre_dispatch', $thrower, 10);
        }

        ob_start();
        $refused = $poisoned->serve_request(sprintf(self::SHARED_STREAM, 2147483647));
        $refusedBody = (string) ob_get_clean();
        self::assertFalse($refused, 'a server with a request still in flight refuses to serve (core guard)');
        self::assertSame('', $refusedBody, 'the refused serve echoes nothing — the empty body the CI run saw');

        // The real route, on the server this test owns, still delivers the bytes.
        $fileId = $this->uploadFile('rawdl-stale-dispatch.pdf', $this->binaryContent(), null);
        $stored = $this->storedBytes($fileId);
        $result = $this->serveStream(sprintf(self::SHARED_STREAM, $fileId));

        self::assertSame(200, $result['response']->get_status());
        self::assertSame(hash('sha256', $stored), hash('sha256', $result['body']), 'the stream body is unaffected by another server mid-dispatch');
    }

    // ================= Helpers =================

    /**
     * Real HTTP-shaped dispatch: the body core echoes through serve_request().
     *
     * @return array{body: string, response: WP_REST_Response, server: object}
     */
    private function serveStream(string $route): array
    {
        wp_set_current_user($this->doctorUserId);

        $_GET     = [];
        $_POST    = [];
        $_FILES   = [];
        $_SERVER['REQUEST_METHOD']          = 'GET';
        $_SERVER['HTTP_X_WP_NONCE']         = wp_create_nonce('wp_rest');
        $_SERVER['HTTP_X_CPMS_CLINIC_ID']   = (string) $this->clinicId;
        $_SERVER['HTTP_X_CPMS_LOCATION_ID'] = (string) $this->locationId;

        $captured = null;
        $capture  = static function ($result) use (&$captured) {
            if ($result instanceof WP_REST_Response) {
                $captured = $result;
            }

            return $result;
        };
        add_filter('rest_post_dispatch', $capture);

        // Spy_REST_Server::serve_request() captures the echoed body into
        // ->sent_body (its ob_start/ob_get_clean pair); read that capture and
        // fall back to the local buffer when a plain WP_REST_Server answers.
        $server = rest_get_server();
        ob_start();
        $served = $server->serve_request($route);
        $localBuffer = (string) ob_get_clean();
        $body = property_exists($server, 'sent_body') ? (string) $server->sent_body : $localBuffer;
        // serve_request() returns false when it refuses to start a cycle (another
        // dispatch still in flight): nothing is dispatched and nothing is echoed.
        self::assertNotFalse($served, 'serve_request() started a REST cycle for this request');
        self::assertNotSame('', $body, 'the request produced a body');
        remove_filter('rest_post_dispatch', $capture);
        self::assertInstanceOf(WP_REST_Response::class, $captured, 'serve_request dispatched through the REST server');

        return ['body' => $body, 'response' => $captured, 'server' => $server];
    }

    private function uploadFile(string $name, string $content, ?int $visitId, string $visibility = 'patient_visible'): int
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cpms_rawdl_');
        self::assertIsString($tmp);
        file_put_contents($tmp, $content);

        $row = App::medicalFileService()->upload(
            $this->doctorUserId,
            [
                'name'     => $name,
                'tmp_name' => $tmp,
                'size'     => (int) filesize($tmp),
                'error'    => 0,
                'type'     => 'application/octet-stream',
            ],
            $this->patientId,
            $visitId,
            'other',
            $visibility
        );
        unlink($tmp);
        self::assertGreaterThan(0, (int) $row['id'], 'fixture: upload persisted a file row');

        return (int) $row['id'];
    }

    private function storedBytes(int $fileId): string
    {
        global $wpdb;
        $relative = (string) $wpdb->get_var($wpdb->prepare(
            'SELECT storage_path FROM ' . $wpdb->prefix . 'cpms_medical_attachments WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $fileId
        ));
        self::assertNotSame('', $relative, 'fixture: the stored file row carries a storage path');
        $bytes = (string) file_get_contents($this->storagePath . '/' . $relative);
        self::assertGreaterThan(0, strlen($bytes), 'fixture: the stored file has bytes on disk');

        return $bytes;
    }

    /**
     * Stored-file shaped content: a real PDF signature, bytes above 127 and a
     * quote character (the three things the JSON path rewrote).
     */
    private function binaryContent(): string
    {
        return "%PDF-1.4\n"
            . "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            . "\x00\x01\x02\x7f\x80\xfe\xff" . '"quoted"' . "\\backslash\\"
            . "\xc3\xa9\xe2\x9c\x93"
            . str_repeat("\x80\x81\"\xff", 32)
            . "\n%%EOF\n";
    }
}
