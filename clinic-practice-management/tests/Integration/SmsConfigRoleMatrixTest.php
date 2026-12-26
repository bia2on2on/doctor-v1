<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SmsSettingsPage;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Infrastructure\Sms\Providers\LogSmsProvider;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * SMS configuration role matrix, release criterion 3.
 */
final class SmsConfigRoleMatrixTest extends WP_UnitTestCase
{
    use RealTableMigrations;
    use \ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;

    private const CUSTOM_ROLE = 'cpms_role_matrix_outsider';
    private const SECRET = 'SYNTHETIC-ROLE-MATRIX-SECRET-CRET';

    private int $clinicId = 0;
    private int $ipSequence = 40;
    private string $ipPrefix = '';
    private RecordingSmsProvider $recorder;
    /** @var array<string, int> */
    private array $roleUsers = [];
    private mixed $originalSmsProvider = null;
    private mixed $originalSmsTemplates = null;
    private mixed $originalSmsAuth = null;
    /** @var array<string, \ClinicCore\Infrastructure\Sms\SmsProviderInterface> */
    private array $originalProviders = [];
    private ?string $originalRemoteAddr = null;
    private ?string $originalLoggedInCookie = null;
    private int $originalCurrentUserId = 0;
    /** @var array<string, mixed> */
    private array $originalGet = [];
    /** @var array<string, mixed> */
    private array $originalPost = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->originalLoggedInCookie = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
        $this->originalCurrentUserId = get_current_user_id();
        $this->originalGet = $_GET;
        $this->originalPost = $_POST;
        $this->ipPrefix = '198.19.' . random_int(2, 9) . '.';

        $this->withRealTables(function (): void {
            $this->iv1_boot();
            $this->clinicId = $this->iv1_clinic($this->iv1_org('sms-role-matrix'));
        });
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        RolesAndCapabilities::register();
        $this->installRoleMatrixLicense();

        $settings = App::settingsFactory()->forClinic($this->clinicId);
        $this->originalSmsProvider = $settings->get('sms.provider');
        $this->originalSmsTemplates = $settings->get('sms.templates');
        $this->originalSmsAuth = $settings->get('sms.auth');
        $registry = App::providers();
        $providerProperty = new \ReflectionProperty($registry, 'providers');
        $this->originalProviders = $providerProperty->getValue($registry);
        $this->recorder = new RecordingSmsProvider();
        $registry->register($this->recorder);
        $settings->set('sms.provider', RecordingSmsProvider::ID);
        $settings->set('sms.templates', []);
        Settings::flushCache();

        $this->roleUsers = [
            'anonymous' => 0,
            'patient' => $this->makeRoleUser(RolesAndCapabilities::ROLE_PATIENT, ''),
            'administrator' => $this->makeRoleUser('administrator', RolesAndCapabilities::ROLE_MANAGER),
            'secretary' => $this->makeRoleUser(RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_SECRETARY),
            'doctor' => $this->makeRoleUser(RolesAndCapabilities::ROLE_DOCTOR, RolesAndCapabilities::ROLE_DOCTOR),
            'accountant' => $this->makeRoleUser(RolesAndCapabilities::ROLE_ACCOUNTANT, RolesAndCapabilities::ROLE_ACCOUNTANT),
            'manager' => $this->makeRoleUser(RolesAndCapabilities::ROLE_MANAGER, RolesAndCapabilities::ROLE_MANAGER),
            'custom' => $this->makeRoleUser(self::CUSTOM_ROLE, ''),
            'subscriber' => $this->makeRoleUser('subscriber', ''),
        ];
        PatientTwoProofTestHelper::acting_as(0);
        $GLOBALS['wp_rest_server'] = null;
    }

    protected function tearDown(): void
    {
        $settings = App::settingsFactory()->forClinic($this->clinicId);
        $settings->set('sms.provider', $this->originalSmsProvider);
        $settings->set('sms.templates', $this->originalSmsTemplates);
        $settings->set('sms.auth', $this->originalSmsAuth);
        $providerProperty = new \ReflectionProperty(App::providers(), 'providers');
        $providerProperty->setValue(App::providers(), $this->originalProviders);
        Settings::flushCache();
        remove_all_filters('cpms_license_public_key');
        PatientTwoProofTestHelper::reset();
        if ($this->originalRemoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->originalRemoteAddr;
        }
        if ($this->originalLoggedInCookie === null) {
            unset($_COOKIE[LOGGED_IN_COOKIE]);
        } else {
            $_COOKIE[LOGGED_IN_COOKIE] = $this->originalLoggedInCookie;
        }
        $_GET = $this->originalGet;
        $_POST = $this->originalPost;
        wp_set_current_user($this->originalCurrentUserId);
        App::resetScope();
        ScopeContext::clear();
        $GLOBALS['wp_rest_server'] = null;
        parent::tearDown();
    }

    /**
     * Reached guard: SmsSettingsPage::render checks cpms_sms_config before page output.
     * Fails without: the observed capability gate and 403 wp_die call.
     */
    public function testSmsSettingsPageRoleMatrix(): void
    {
        foreach ($this->roleUsers as $role => $userId) {
            PatientTwoProofTestHelper::acting_as($userId);
            $_GET['clinic_id'] = (string) $this->clinicId;
            $result = $this->renderSmsSettings();
            if (in_array($role, ['administrator', 'manager'], true)) {
                self::assertFalse($result['died'], $role . ' page render');
                self::assertStringContainsString('cpms-sms-wrap', $result['html'], $role . ' page output');
            } else {
                self::assertTrue($result['died'], $role . ' page denial');
                self::assertSame(403, $result['code'], $role . ' page denial response code');
                // CPMS-20261224-065 (combined tree) — behaviour-change expectation
                // updated, no method deleted and no assertion removed.
                // OLD: the whole message was the bare string 'دسترسی ندارید'.
                // NEW: CPMS-20261224-059 replaced the bare wp_die text on this screen with
                // the shared RefusalNotice explanation (src/Admin/RefusalNotice.php), so the
                // message is now an HTML notice that still carries the same refusal phrase.
                // The check below still proves the same three facts as before — the render
                // died, the response code is 403 and no page HTML was produced — and it also
                // proves the refusal names its reason, which the old literal did not.
                self::assertStringContainsString('دسترسی ندارید', (string) $result['message'], $role . ' page message');
                self::assertStringContainsString('شما به تنظیمات پیامک دسترسی ندارید', (string) $result['message'], $role . ' page message reason');
                self::assertSame('', $result['html'], $role . ' denied page output');
            }
        }
    }

    /**
     * Reached guard: RestBase::requireCap gates SmsController::status.
     * Fails without: the SMS_CONFIG permission callback and clinic-scoped authorization.
     */
    public function testSmsStatusRoleMatrix(): void
    {
        foreach ($this->roleUsers as $role => $userId) {
            PatientTwoProofTestHelper::acting_as($userId);
            $response = $this->dispatchStaff('GET', '/clinic/v1/sms/status', []);
            $this->assertRoleDenialOrSuccess($role, $response);
            if (in_array($role, ['administrator', 'manager'], true)) {
                $data = $response->get_data();
                self::assertIsArray($data);
                self::assertSame(RecordingSmsProvider::ID, (string) ($data['data']['provider'] ?? ''), $role . ' provider status');
            }
        }
    }

    /**
     * Reached guard: RestBase::requireCap gates SmsController::saveSettings.
     * Fails without: the SMS_CONFIG permission callback and atomic settings write.
     */
    public function testSmsSaveRoleMatrixAndDeniedMutation(): void
    {
        $settings = App::settingsFactory()->forClinic($this->clinicId);
        foreach ($this->roleUsers as $role => $userId) {
            $baseline = 'baseline-' . $role;
            $settings->set('sms.sender', $baseline);
            Settings::flushCache();
            PatientTwoProofTestHelper::acting_as($userId);
            $response = $this->dispatchStaff('POST', '/clinic/v1/sms/settings', [
                'provider' => 'log',
                'sender' => 'saved-' . $role,
            ]);
            $this->assertRoleDenialOrSuccess($role, $response);
            $stored = (string) $settings->get('sms.sender', '');
            if (in_array($role, ['administrator', 'manager'], true)) {
                self::assertSame('saved-' . $role, $stored, $role . ' saved sender');
            } else {
                self::assertSame($baseline, $stored, $role . ' denied sender mutation');
            }
        }
    }

    /**
     * Reached guard: RestBase::requireCap gates SmsController::testSend.
     * Fails without: the SMS_CONFIG permission callback and provider dispatch.
     */
    public function testSmsTestSendRoleMatrix(): void
    {
        foreach ($this->roleUsers as $role => $userId) {
            PatientTwoProofTestHelper::acting_as($userId);
            $before = count($this->recorder->textSends);
            $response = $this->dispatchStaff('POST', '/clinic/v1/sms/test-send', [
                'mobile' => '0912' . sprintf('%07d', $this->ipSequence),
                'message' => 'Role matrix test message',
            ]);
            $this->assertRoleDenialOrSuccess($role, $response);
            if (in_array($role, ['administrator', 'manager'], true)) {
                self::assertSame($before + 1, count($this->recorder->textSends), $role . ' test SMS dispatch');
                $data = $response->get_data();
                self::assertIsArray($data);
                self::assertSame('SENT', (string) ($data['data']['status'] ?? ''), $role . ' test SMS status');
            } else {
                self::assertSame($before, count($this->recorder->textSends), $role . ' denied SMS dispatch');
            }
        }
    }

    /**
     * Reached guard: SmsService::status masks credentials and SmsSettingsPage::render projects no secret.
     * Fails without: the sealed-field mask and static page projection.
     */
    public function testSavedSecretIsAbsentFromStatusAndPage(): void
    {
        $settings = App::settingsFactory()->forClinic($this->clinicId);
        $settings->set('sms.auth', [
            'method' => 'api_key',
            'fields' => [
                'api_key' => [
                    'sealed' => App::vault()->encrypt(self::SECRET),
                    'last4' => 'CRET',
                ],
            ],
        ]);
        Settings::flushCache();
        PatientTwoProofTestHelper::acting_as($this->roleUsers['manager']);
        $response = $this->dispatchStaff('GET', '/clinic/v1/sms/status', []);
        self::assertSame(200, $response->get_status(), 'secret status response');
        $json = (string) wp_json_encode($response->get_data(), JSON_UNESCAPED_UNICODE);
        self::assertFalse(str_contains($json, self::SECRET), 'status secret privacy');
        self::assertStringContainsString('••••••••CRET', $json, 'masked credential marker');
        $_GET['clinic_id'] = (string) $this->clinicId;
        $page = $this->renderSmsSettings();
        self::assertFalse($page['died'], 'secret page render');
        self::assertStringContainsString('cpms-sms-wrap', $page['html'], 'secret page marker');
        self::assertFalse(str_contains($page['html'], self::SECRET), 'page secret privacy');
    }

    /**
     * Reached guard: LogSmsProvider::sendText returns a provider reference and logs length only.
     * Fails without: the length-only operational log and reference-only response.
     */
    public function testLogSmsProviderResponseOmitsOtpAndBody(): void
    {
        $highWater = (int) App::db()->fetchValue(
            'SELECT COALESCE(MAX(id), 0) FROM ' . App::db()->table('cpms_operational_logs')
        );
        $otp = '482915';
        $body = 'Role matrix body RIVER-SECRET';
        $provider = new LogSmsProvider(App::op());
        $result = $provider->sendText([], '09121234567', $body);
        self::assertIsArray($result);
        self::assertArrayHasKey('provider_ref', $result);
        $json = (string) wp_json_encode($result, JSON_UNESCAPED_UNICODE);
        self::assertFalse(str_contains($json, $otp), 'provider response OTP privacy');
        self::assertFalse(str_contains($json, $body), 'provider response body privacy');
        $row = App::db()->fetchRow(
            'SELECT message, context_json FROM ' . App::db()->table('cpms_operational_logs') .
            ' WHERE id > %d AND message = %s ORDER BY id DESC LIMIT 1',
            [$highWater, 'SMS_LOG_SENT']
        );
        self::assertIsArray($row);
        $context = json_decode((string) $row['context_json'], true);
        self::assertIsArray($context);
        self::assertArrayNotHasKey('to', $context);
        self::assertArrayNotHasKey('message', $context);
        self::assertSame(mb_strlen($body), $context['message_length'] ?? null, 'logged body length');
        $serialized = (string) $row['context_json'];
        self::assertFalse(str_contains($serialized, $otp), 'provider log OTP privacy');
        self::assertFalse(str_contains($serialized, $body), 'provider log body privacy');
        self::assertFalse(str_contains($serialized, '09121234567'), 'provider log recipient privacy');
    }

    private function makeRoleUser(string $role, string $membershipRole): int
    {
        if ($role === self::CUSTOM_ROLE && get_role($role) === null) {
            add_role($role, 'Role matrix outsider', ['read' => true]);
        }
        $userId = self::factory()->user->create(['role' => $role]);
        self::assertGreaterThan(0, $userId, 'role user fixture');
        if ($membershipRole !== '') {
            self::assertGreaterThan(0, cpms_test_seed_membership($userId, $this->clinicId, $membershipRole), 'staff membership fixture');
        }

        return $userId;
    }

    private function installRoleMatrixLicense(): void
    {
        self::assertTrue(LicenseSignature::available(), 'sodium extension required for license fixture');
        $pair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        remove_all_filters('cpms_license_public_key');
        add_filter('cpms_license_public_key', static fn(): string => $public);
        $expiresAt = time() + 86400;
        $payload = [
            'product' => 'cpms',
            'license_id' => 'role-matrix-test',
            'install_id' => App::licenseService()->installId(),
            'issued_at' => $expiresAt - 365 * 86400,
            'expires_at' => $expiresAt,
            'revoked' => false,
            'suspended' => false,
            'entitlements' => ['features' => ['handwriting' => true]],
        ];
        $signature = base64_encode(sodium_crypto_sign_detached(
            LicenseSignature::canonicalJson($payload),
            sodium_crypto_sign_secretkey($pair)
        ));
        App::licenseService()->activateWithDocument(LicenseSignature::canonicalJson($payload), $signature);
    }

    /** @param array<string, mixed> $body */
    private function dispatchStaff(string $method, string $route, array $body = []): WP_REST_Response
    {
        $_SERVER['REMOTE_ADDR'] = $this->ipPrefix . $this->ipSequence++;
        $request = new WP_REST_Request($method, $route);
        if ($method === 'GET') {
            $request->set_query_params($body);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);

        return rest_do_request($request);
    }

    private function assertRoleDenialOrSuccess(string $role, WP_REST_Response $response): void
    {
        if (in_array($role, ['administrator', 'manager'], true)) {
            self::assertSame(200, $response->get_status(), $role . ' allowed status');
            return;
        }
        if ($role === 'anonymous') {
            self::assertSame(403, $response->get_status(), $role . ' denial status');
            $data = $response->get_data();
            self::assertIsArray($data);
            self::assertSame('CLINIC_PERMISSION_DENIED', (string) ($data['code'] ?? ''), $role . ' denial code');
            self::assertSame('دسترسی ندارید', (string) ($data['message'] ?? ''), $role . ' denial message');
            return;
        }
        self::assertSame(403, $response->get_status(), $role . ' denial status');
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame('CLINIC_PERMISSION_DENIED', (string) ($data['code'] ?? ''), $role . ' denial code');
        self::assertSame('دسترسی ندارید', (string) ($data['message'] ?? ''), $role . ' denial message');
    }

    /** @return array{died: bool, code: int, message: string, redirect: string, html: string} */
    private function renderSmsSettings(): array
    {
        ob_start();
        try {
            $result = $this->terminate(static fn() => SmsSettingsPage::render());
            $result['html'] = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return $result;
    }

    /** @param callable(): void $handler @return array{died: bool, code: int, message: string, redirect: string} */
    private function terminate(callable $handler): array
    {
        $died = false;
        $code = 0;
        $message = '';
        $redirect = '';
        $die = static function ($msg, $title, $args) use (&$died, &$code, &$message): void {
            $died = true;
            $code = is_array($args) ? (int) ($args['response'] ?? 0) : 0;
            $message = is_string($msg) ? $msg : '';
            throw new \RuntimeException('ROLE_MATRIX_DIE');
        };
        $jump = static function ($location) use (&$redirect): void {
            $redirect = (string) $location;
            throw new \RuntimeException('ROLE_MATRIX_REDIRECT');
        };
        $dieHandler = static fn() => $die;
        add_filter('wp_die_handler', $dieHandler);
        add_filter('wp_redirect', $jump);
        try {
            $handler();
        } catch (\RuntimeException $error) {
            if (!in_array($error->getMessage(), ['ROLE_MATRIX_DIE', 'ROLE_MATRIX_REDIRECT'], true)) {
                throw $error;
            }
        } finally {
            remove_filter('wp_die_handler', $dieHandler);
            remove_filter('wp_redirect', $jump);
        }

        return ['died' => $died, 'code' => $code, 'message' => $message, 'redirect' => $redirect];
    }
}
