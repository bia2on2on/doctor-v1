<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/** OTP request and verify response-object flows using the recording SMS seam. */
final class PatientLoginOtpRouteTest extends WP_UnitTestCase
{
    private RecordingSmsProvider $recorder;
    private string $mobile = '';
    private ?string $originalRemoteAddr = null;
    private ?string $originalLoggedInCookie = null;
    private int $originalCurrentUserId = 0;
    private ?\ClinicCore\Application\Scope\ClinicScope $originalExplicitScope = null;
    private mixed $originalSmsProvider = null;
    private mixed $originalSmsTemplates = null;
    /** @var array<string, \ClinicCore\Infrastructure\Sms\SmsProviderInterface> */
    private array $originalProviders = [];
    /** @var array<string, true> */
    private array $originalRateLimitKeys = [];
    private int $patientFixtureId = 0;
    private int $patientFixtureUserId = 0;
    private string $ipPrefix = '';
    private int $ipSequence = 40;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalExplicitScope = ScopeContext::tryGet();
        App::migrations()->migrate();
        $this->snapshotRateLimitKeys();
        App::resetScope();
        ScopeContext::clear();
        Settings::flushCache();
        $this->originalRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->originalLoggedInCookie = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
        $this->originalCurrentUserId = get_current_user_id();
        $this->ipPrefix = '198.18.' . random_int(0, 1) . '.';
        $this->originalSmsProvider = App::settings()->get('sms.provider');
        $this->originalSmsTemplates = App::settings()->get('sms.templates');
        $registry = App::providers();
        $providerProperty = new \ReflectionProperty($registry, 'providers');
        $this->originalProviders = $providerProperty->getValue($registry);
        $this->mobile = '09' . sprintf('%09d', random_int(0, 999999999));
        $this->recorder = new RecordingSmsProvider();
        $registry->register($this->recorder);
        App::settings()->set('sms.provider', RecordingSmsProvider::ID);
        App::settings()->set('sms.templates', []);
        Settings::flushCache();
        $GLOBALS['wp_rest_server'] = null;
    }

    protected function tearDown(): void
    {
        try {
            App::settings()->set('sms.provider', $this->originalSmsProvider);
            App::settings()->set('sms.templates', $this->originalSmsTemplates);
            $providerProperty = new \ReflectionProperty(App::providers(), 'providers');
            $providerProperty->setValue(App::providers(), $this->originalProviders);
            Settings::flushCache();
            $GLOBALS['wp_rest_server'] = null;
            if ($this->originalRemoteAddr === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $this->originalRemoteAddr;
            }
            PatientTwoProofTestHelper::reset();
            if ($this->originalLoggedInCookie === null) {
                unset($_COOKIE[LOGGED_IN_COOKIE]);
            } else {
                $_COOKIE[LOGGED_IN_COOKIE] = $this->originalLoggedInCookie;
            }
            wp_set_current_user($this->originalCurrentUserId);
            App::resetScope();
            ScopeContext::clear();
            if ($this->originalExplicitScope !== null) {
                ScopeContext::set($this->originalExplicitScope);
            }
            $this->purgePatientFixture();
            $this->removeRateLimitRowsAddedByTest();
        } finally {
            parent::tearDown();
        }
    }

    public function testOtpRouteRequestThenVerifySucceedsWithRecordedCode(): void
    {
        $code = $this->requestCode();
        $response = $this->verifyCode($code);
        $data = $response->get_data();
        self::assertSame(200, $response->get_status(), $this->statusMessage($response));
        self::assertFalse((bool) ($data['data']['session_issued'] ?? true), $this->statusMessage($response));
        self::assertSame(1, count($this->recorder->textSends), 'request route delivered one recorded text');
    }

    public function testOtpRouteSuccessfulVerifyRejectsSecondUse(): void
    {
        $code = $this->requestCode();
        $first = $this->verifyCode($code);
        self::assertSame(200, $first->get_status(), $this->statusMessage($first));
        $second = $this->verifyCode($code);
        self::assertSame(400, $second->get_status(), $this->statusMessage($second));
        self::assertSame('CLINIC_OTP_INVALID', (string) ($second->get_data()['code'] ?? ''), $this->statusMessage($second));
    }

    public function testOtpRouteWrongCodesReachAttemptLimitAndRefuseRecordedCode(): void
    {
        $code = $this->requestCode();
        $maxAttempts = (int) App::settings()->get('otp.max_attempts');
        self::assertGreaterThan(0, $maxAttempts, 'fixture: configured OTP attempt limit is positive');
        for ($attempt = 1; $attempt <= $maxAttempts; ++$attempt) {
            $wrongCode = $code === '000000' ? '999999' : '000000';
            $response = $this->verifyCode($wrongCode);
            $expectedCode = $attempt === $maxAttempts ? 'CLINIC_OTP_LOCKED' : 'CLINIC_OTP_INVALID';
            self::assertSame($attempt === $maxAttempts ? 429 : 400, $response->get_status(), $this->statusMessage($response));
            self::assertSame($expectedCode, (string) ($response->get_data()['code'] ?? ''), $this->statusMessage($response));
        }
        $locked = $this->verifyCode($code);
        self::assertSame(429, $locked->get_status(), $this->statusMessage($locked));
        self::assertSame('CLINIC_OTP_LOCKED', (string) ($locked->get_data()['code'] ?? ''), $this->statusMessage($locked));
    }

    public function testOtpRouteImmediateResendReturnsConfiguredCooldown(): void
    {
        $firstCode = $this->requestCode();
        self::assertNotSame('', $firstCode, 'positive control: first request yields a recorded OTP');
        $response = $this->requestCodeResponse();
        self::assertSame(429, $response->get_status(), $this->statusMessage($response));
        self::assertSame('CLINIC_OTP_COOLDOWN', (string) ($response->get_data()['code'] ?? ''), $this->statusMessage($response));
    }

    public function testOtpRouteExpiredRecordedCodeIsRefused(): void
    {
        $code = $this->requestCode();
        global $wpdb;
        $expiredAt = gmdate('Y-m-d H:i:s', time() - 30) . '.000';
        $changed = $wpdb->update(
            $wpdb->prefix . 'cpms_otp_tokens',
            ['expires_at' => $expiredAt],
            ['mobile' => $this->mobile, 'purpose' => 'login']
        );
        self::assertGreaterThan(0, $changed, 'fixture: issued OTP timestamp was updated to the past');
        self::assertGreaterThan(strtotime($expiredAt), time(), 'fixture: current time is beyond the stored expiry timestamp');
        $response = $this->verifyCode($code);
        self::assertSame(400, $response->get_status(), $this->statusMessage($response));
        self::assertSame('CLINIC_OTP_EXPIRED', (string) ($response->get_data()['code'] ?? ''), $this->statusMessage($response));
    }

    public function testOtpVerifyDoesNotProvideRecordAccessWithoutBindingProof(): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $nationalId = PatientTwoProofTestHelper::next_valid_national_id();
        $tag = bin2hex(random_bytes(5));
        $wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id' => 1,
            'mrn' => 'OTP-' . strtoupper($tag),
            'first_name' => 'OTP',
            'last_name' => 'Fixture',
            'mobile' => $this->mobile,
            'national_id' => $nationalId,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->patientFixtureId = (int) $wpdb->insert_id;
        $this->patientFixtureUserId = (int) self::factory()->user->create(['role' => 'cpms_patient']);
        self::assertGreaterThan(0, $this->patientFixtureId, 'fixture: patient row exists');
        self::assertGreaterThan(0, $this->patientFixtureUserId, 'fixture: patient user exists');

        $proof = PatientTwoProofTestHelper::seed_patient_proof(
            $this->patientFixtureUserId,
            1,
            $this->patientFixtureId,
            ['mobile' => $this->mobile, 'full_identity' => true, 'set_current_user' => false]
        );
        $manager = \WP_Session_Tokens::get_instance($this->patientFixtureUserId);
        $session = $manager->get((string) $proof['token']);
        self::assertIsArray($session, 'fixture: live patient session exists');
        unset($session[PatientSessionProofStore::KEY_BINDING_PROOFS]);
        $manager->update((string) $proof['token'], $session);
        PatientTwoProofTestHelper::acting_as($this->patientFixtureUserId);

        $code = $this->requestCode();
        $verified = $this->verifyCode($code);
        self::assertSame(200, $verified->get_status(), $this->statusMessage($verified));
        self::assertTrue((bool) ($verified->get_data()['data']['session_issued'] ?? false), $this->statusMessage($verified));

        $withoutBinding = $this->patientMe();
        self::assertSame(403, $withoutBinding->get_status(), $this->statusMessage($withoutBinding));
        self::assertSame('CLINIC_PATIENT_PROOF_FAILED', (string) ($withoutBinding->get_data()['code'] ?? ''), $this->statusMessage($withoutBinding));

        PatientTwoProofTestHelper::seed_patient_proof(
            $this->patientFixtureUserId,
            1,
            $this->patientFixtureId,
            ['mobile' => $this->mobile, 'full_identity' => true, 'set_current_user' => true]
        );
        $withBothProofs = $this->patientMe();
        self::assertSame(200, $withBothProofs->get_status(), $this->statusMessage($withBothProofs));
        self::assertSame($this->patientFixtureId, (int) ($withBothProofs->get_data()['data']['id'] ?? 0), $this->statusMessage($withBothProofs));
    }

    public function testOtpRoutesIgnoreNationalIdQueryAndDoNotEchoIt(): void
    {
        $nationalId = PatientTwoProofTestHelper::next_valid_national_id();
        $requestResponse = $this->requestCodeResponse(['national_id' => $nationalId]);
        self::assertSame(200, $requestResponse->get_status(), $this->statusMessage($requestResponse));
        self::assertStringNotContainsString($nationalId, (string) wp_json_encode($requestResponse->get_data()));
        $code = $this->recordedCode();
        $verifyResponse = $this->verifyCode($code, ['national_id' => $nationalId]);
        self::assertSame(200, $verifyResponse->get_status(), $this->statusMessage($verifyResponse));
        self::assertStringNotContainsString($nationalId, (string) wp_json_encode($verifyResponse->get_data()));
        $routes = rest_get_server()->get_routes();
        self::assertArrayNotHasKey('national_id', $routes['/clinic/v1/otp/request'][0]['args'] ?? []);
        self::assertArrayNotHasKey('national_id', $routes['/clinic/v1/otp/verify'][0]['args'] ?? []);
    }

    public function testGuestLoginClinicSelectionAndVerify(): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertSame(1, (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_clinics'));
        ob_start();
        \ClinicCore\Frontend\PatientOtpLogin::render();
        $singleMarkup = (string) ob_get_clean();
        self::assertStringNotContainsString('data-role="patient-otp-clinic"', $singleMarkup);
        $org = (int) $wpdb->get_var('SELECT organization_id FROM ' . $wpdb->prefix . 'cpms_clinics LIMIT 1');
        self::assertGreaterThan(0, $org);
        $tag = bin2hex(random_bytes(5));
        rest_get_server();
        $clinic = 0;
        $bufferLevel = ob_get_level();
        $wpdb->query('SAVEPOINT pr104_login_fixture');
        try {
            $inserted = $wpdb->insert($wpdb->prefix . 'cpms_clinics', [
                'organization_id' => $org,
                'name' => 'Login ' . $tag,
                'slug' => 'login-' . $tag,
                'timezone' => 'Asia/Tehran',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $clinic = (int) $wpdb->insert_id;
            self::assertSame(1, $inserted);
            App::settingsFactory()->forClinic($clinic)->set('public.listing_opt_in', true);
            ob_start();
            \ClinicCore\Frontend\PatientOtpLogin::render();
            $multiMarkup = (string) ob_get_clean();
            self::assertStringContainsString('data-role="patient-otp-clinic"', $multiMarkup);
            self::assertStringContainsString('مطب خود را انتخاب کنید', $multiMarkup);
            self::assertStringContainsString('Login ' . $tag, $multiMarkup);
            App::settingsFactory()->forClinic($clinic)->set('sms.provider', RecordingSmsProvider::ID);
            Settings::flushCache();
            App::resetScope();
            ScopeContext::clear();
            \ClinicCore\Application\Scope\SystemClinicResolver::flush();

            $missing = $this->requestCodeResponse();
            self::assertSame(400, $missing->get_status());
            self::assertSame('CLINIC_SCOPE_REQUIRED', (string) ($missing->get_data()['code'] ?? ''));
            $bad = $this->requestCodeResponse(['clinic_id' => 2147483647]);
            self::assertSame(404, $bad->get_status());
            App::settingsFactory()->forClinic($clinic)->set('public.listing_opt_in', false);
            Settings::flushCache();
            $private = $this->requestCodeResponse(['clinic_id' => $clinic]);
            self::assertSame(404, $private->get_status());
            App::settingsFactory()->forClinic($clinic)->set('public.listing_opt_in', true);
            Settings::flushCache();
            $ok = $this->requestCodeResponse(['clinic_id' => $clinic]);
            self::assertSame(200, $ok->get_status(), $this->statusMessage($ok));
            self::assertSame($clinic, (int) $wpdb->get_var($wpdb->prepare(
                'SELECT clinic_id FROM ' . $wpdb->prefix . 'cpms_otp_tokens WHERE mobile = %s ORDER BY id DESC LIMIT 1',
                $this->mobile
            )));
            $verified = $this->verifyCode($this->recordedCode());
            self::assertSame(200, $verified->get_status(), $this->statusMessage($verified));
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            if ($clinic > 0) {
                $wpdb->delete($wpdb->prefix . 'cpms_otp_tokens', ['clinic_id' => $clinic]);
                $wpdb->delete($wpdb->prefix . 'cpms_settings', ['clinic_id' => $clinic]);
                $wpdb->delete($wpdb->prefix . 'cpms_clinics', ['id' => $clinic]);
            }
            $wpdb->query('ROLLBACK TO SAVEPOINT pr104_login_fixture');
            $wpdb->query('RELEASE SAVEPOINT pr104_login_fixture');
            Settings::flushCache();
            App::resetScope();
            ScopeContext::clear();
            \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        }
    }

    private function requestCode(): string
    {
        $response = $this->requestCodeResponse();
        self::assertSame(200, $response->get_status(), $this->statusMessage($response));
        return $this->recordedCode();
    }

    /** @param array<string, mixed> $query */
    private function requestCodeResponse(array $query = []): WP_REST_Response
    {
        return $this->dispatch('/clinic/v1/otp/request', [
            'mobile' => $this->mobile,
            'purpose' => 'login',
        ], $query);
    }

    /** @param array<string, mixed> $query */
    private function verifyCode(string $code, array $query = []): WP_REST_Response
    {
        return $this->dispatch('/clinic/v1/otp/verify', [
            'mobile' => $this->mobile,
            'code' => $code,
            'purpose' => 'login',
        ], $query);
    }

    /** @param array<string, mixed> $params @param array<string, mixed> $query */
    private function dispatch(string $route, array $params, array $query = []): WP_REST_Response
    {
        $_SERVER['REMOTE_ADDR'] = $this->ipPrefix . $this->ipSequence++;
        $request = new WP_REST_Request('POST', $route);
        $request->set_query_params($query);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }
        return rest_do_request($request);
    }

    private function recordedCode(): string
    {
        self::assertNotEmpty($this->recorder->textSends, 'fixture: recording SMS provider captured a request');
        $message = (string) $this->recorder->textSends[0]['message'];
        self::assertSame(1, preg_match('/(?<![0-9])([0-9]{6})(?![0-9])/', $message, $matches), 'recorded text contains a six-digit OTP');
        return $matches[1];
    }

    private function patientMe(): WP_REST_Response
    {
        PatientTwoProofTestHelper::acting_as($this->patientFixtureUserId);
        $request = new WP_REST_Request('GET', '/clinic/v1/patient/me');
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', '1');
        return rest_do_request($request);
    }

    private function purgePatientFixture(): void
    {
        if ($this->patientFixtureId > 0 && $this->patientFixtureUserId > 0) {
            global $wpdb;
            $identityId = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT identity_id FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d',
                $this->patientFixtureId
            ));
            $wpdb->delete($wpdb->prefix . 'cpms_patient_identity_links', ['wp_user_id' => $this->patientFixtureUserId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patient_user_links', ['wp_user_id' => $this->patientFixtureUserId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patient_logins', ['wp_user_id' => $this->patientFixtureUserId]);
            $wpdb->delete($wpdb->prefix . 'cpms_patients', ['id' => $this->patientFixtureId]);
            if ($identityId > 0) {
                $wpdb->delete($wpdb->prefix . 'cpms_patient_identities', ['id' => $identityId]);
            }
            wp_delete_user($this->patientFixtureUserId);
        }
    }

    private function snapshotRateLimitKeys(): void
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            'SELECT window_key, window_id FROM ' . $wpdb->prefix . 'cpms_rate_limits',
            ARRAY_A
        );
        foreach ($rows as $row) {
            $this->originalRateLimitKeys[(string) $row['window_key'] . ':' . (int) $row['window_id']] = true;
        }
    }

    private function removeRateLimitRowsAddedByTest(): void
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            'SELECT window_key, window_id FROM ' . $wpdb->prefix . 'cpms_rate_limits',
            ARRAY_A
        );
        foreach ($rows as $row) {
            $key = (string) $row['window_key'] . ':' . (int) $row['window_id'];
            if (!isset($this->originalRateLimitKeys[$key])) {
                $wpdb->delete($wpdb->prefix . 'cpms_rate_limits', [
                    'window_key' => (string) $row['window_key'],
                    'window_id' => (int) $row['window_id'],
                ]);
            }
        }
    }

    private function statusMessage(WP_REST_Response $response): string
    {
        $data = $response->get_data();
        return sprintf('OTP route response actual_status=%d actual_code=%s',
            $response->get_status(), is_array($data) ? (string) ($data['code'] ?? 'none') : 'none');
    }
}
