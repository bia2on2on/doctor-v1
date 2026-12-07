<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use WP_REST_Request;
use WP_REST_Response;
use WP_Session_Tokens;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * Patient login role matrix, release criteria 2.
 */
final class PatientLoginRoleMatrixTest extends WP_UnitTestCase
{
    use RealTableMigrations;
    use \ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;

    private const CUSTOM_ROLE = 'cpms_role_matrix_outsider';

    private int $clinicId = 0;
    private int $patientId = 0;
    private int $patientUserId = 0;
    private string $mobile = '';
    private string $nationalId = '';
    private int $accountId = 0;
    private int $ipSequence = 10;
    private string $ipPrefix = '';
    private RecordingSmsProvider $recorder;
    private mixed $originalSmsProvider = null;
    private mixed $originalSmsTemplates = null;
    private mixed $originalPublicListing = null;
    /** @var array<string, int> */
    private array $roleUsers = [];
    /** @var array<string, \ClinicCore\Infrastructure\Sms\SmsProviderInterface> */
    private array $originalProviders = [];
    /** @var array<string, true> */
    private array $originalRateLimitKeys = [];
    private ?string $originalRemoteAddr = null;
    private ?string $originalLoggedInCookie = null;
    private int $originalCurrentUserId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->originalLoggedInCookie = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
        $this->originalCurrentUserId = get_current_user_id();
        $this->ipPrefix = '198.18.' . random_int(2, 9) . '.';

        $this->withRealTables(function (): void {
            $this->iv1_boot();
            $this->clinicId = $this->iv1_clinic($this->iv1_org('patient-role-matrix'));
        });
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        Settings::flushCache();
        RolesAndCapabilities::register();

        $settings = App::settingsFactory()->forClinic($this->clinicId);
        $this->originalSmsProvider = $settings->get('sms.provider');
        $this->originalSmsTemplates = $settings->get('sms.templates');
        $this->originalPublicListing = $settings->get('public.listing_opt_in');
        $this->snapshotRateLimitKeys();

        $registry = App::providers();
        $providerProperty = new \ReflectionProperty($registry, 'providers');
        $this->originalProviders = $providerProperty->getValue($registry);
        $this->recorder = new RecordingSmsProvider();
        $registry->register($this->recorder);
        $settings->set('sms.provider', RecordingSmsProvider::ID);
        $settings->set('sms.templates', []);
        $settings->set('public.listing_opt_in', true);
        Settings::flushCache();

        $fixture = $this->createPatientFixture('primary');
        $this->patientId = $fixture['patient_id'];
        $this->patientUserId = $fixture['user_id'];
        $this->mobile = $fixture['mobile'];
        $this->nationalId = $fixture['national_id'];
        $this->accountId = $fixture['account_id'];

        $this->roleUsers = [
            'anonymous' => 0,
            'patient' => $this->patientUserId,
            'administrator' => $this->makeRoleUser('administrator', 'administrator'),
            'secretary' => $this->makeRoleUser(RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_SECRETARY),
            'doctor' => $this->makeRoleUser(RolesAndCapabilities::ROLE_DOCTOR, RolesAndCapabilities::ROLE_DOCTOR),
            'accountant' => $this->makeRoleUser(RolesAndCapabilities::ROLE_ACCOUNTANT, RolesAndCapabilities::ROLE_ACCOUNTANT),
            'manager' => $this->makeRoleUser(RolesAndCapabilities::ROLE_MANAGER, RolesAndCapabilities::ROLE_MANAGER),
            'custom' => $this->makeRoleUser(self::CUSTOM_ROLE, self::CUSTOM_ROLE),
            'subscriber' => $this->makeRoleUser('subscriber', 'subscriber'),
        ];
        PatientTwoProofTestHelper::acting_as(0);
        $GLOBALS['wp_rest_server'] = null;
    }

    protected function tearDown(): void
    {
        $settings = App::settingsFactory()->forClinic($this->clinicId);
        $settings->set('sms.provider', $this->originalSmsProvider);
        $settings->set('sms.templates', $this->originalSmsTemplates);
        $settings->set('public.listing_opt_in', $this->originalPublicListing);
        $providerProperty = new \ReflectionProperty(App::providers(), 'providers');
        $providerProperty->setValue(App::providers(), $this->originalProviders);
        Settings::flushCache();
        $this->removeRateLimitRowsAddedByTest();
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
        wp_set_current_user($this->originalCurrentUserId);
        App::resetScope();
        ScopeContext::clear();
        $GLOBALS['wp_rest_server'] = null;
        parent::tearDown();
    }

    /**
     * Reached guard: OtpController::requestCode delegates to OtpService::request.
     * Fails without: the public OTP request route and challenge issuance.
     */
    public function testOtpRequestRoleMatrix(): void
    {
        foreach ($this->roleUsers as $role => $userId) {
            PatientTwoProofTestHelper::acting_as($userId);
            $mobile = $this->nextMobile();
            $response = $this->dispatchOtp('/clinic/v1/otp/request', [
                'mobile' => $mobile,
                'purpose' => 'login',
            ]);
            self::assertSame(200, $response->get_status(), $role . ' OTP request status');
            $data = $response->get_data();
            self::assertIsArray($data);
            self::assertTrue((bool) ($data['data']['sms_sent'] ?? false), $role . ' OTP delivery flag');
            $code = $this->recordedCode();
            $json = (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE);
            self::assertFalse(str_contains($json, $code), $role . ' OTP response privacy');
            self::assertNull($this->loginAccountRowByMobile($mobile), $role . ' request adds no account row');
        }
    }

    /**
     * Reached guard: OtpService::verify issues a pure-patient session after consumption.
     * Fails without: the pure-patient account check and staff-capability separation.
     */
    public function testPatientVerifyIssuesSessionWithoutStaffCapability(): void
    {
        $code = $this->requestCode($this->mobile);
        $response = $this->dispatchOtp('/clinic/v1/otp/verify', [
            'mobile' => $this->mobile,
            'code' => $code,
            'purpose' => 'login',
        ]);
        self::assertSame(200, $response->get_status(), 'patient OTP verify status');
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertTrue((bool) ($data['data']['session_issued'] ?? false), 'patient session flag');
        self::assertSame($this->patientUserId, (int) ($data['data']['user_id'] ?? 0), 'session user');
        $json = (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE);
        self::assertFalse(str_contains($json, $code), 'verify response privacy');
        $user = get_userdata($this->patientUserId);
        self::assertNotFalse($user);
        self::assertContains(RolesAndCapabilities::ROLE_PATIENT, $user->roles, 'patient role retained');
        foreach (RolesAndCapabilities::ALL_CAPS as $capability) {
            self::assertFalse($user->has_cap($capability), 'patient staff capability check');
        }
    }

    /**
     * Reached guard: OtpService::verify rejects a mismatched code before session issuance.
     * Fails without: the hash comparison and failed-attempt path.
     */
    public function testWrongOtpIsRejectedWithoutSessionOrAccountRow(): void
    {
        $code = $this->requestCode($this->mobile);
        $wrong = $code === '000000' ? '999999' : '000000';
        $response = $this->dispatchOtp('/clinic/v1/otp/verify', [
            'mobile' => $this->mobile,
            'code' => $wrong,
            'purpose' => 'login',
        ]);
        self::assertSame(400, $response->get_status(), 'wrong OTP status');
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame('CLINIC_OTP_INVALID', (string) ($data['code'] ?? ''), 'wrong OTP code');
        self::assertSame([], WP_Session_Tokens::get_instance($this->patientUserId)->get_all(), 'wrong OTP session state');
        $row = $this->loginAccountRowByUser($this->patientUserId);
        self::assertIsArray($row);
        self::assertSame($this->accountId, (int) $row['id'], 'account row identity');
        self::assertSame(PatientLoginRepository::STATE_PENDING, (string) $row['state'], 'account row state');
    }

    /**
     * Reached guard: OtpService::verify rejects a consumed token.
     * Fails without: the single-use consumed_at check.
     */
    public function testSecondOtpVerificationIsRejected(): void
    {
        $code = $this->requestCode($this->mobile);
        $first = $this->dispatchOtp('/clinic/v1/otp/verify', [
            'mobile' => $this->mobile,
            'code' => $code,
            'purpose' => 'login',
        ]);
        self::assertSame(200, $first->get_status(), 'first OTP verify status');
        $second = $this->dispatchOtp('/clinic/v1/otp/verify', [
            'mobile' => $this->mobile,
            'code' => $code,
            'purpose' => 'login',
        ]);
        self::assertSame(400, $second->get_status(), 'second OTP verify status');
        $data = $second->get_data();
        self::assertIsArray($data);
        self::assertSame('CLINIC_OTP_INVALID', (string) ($data['code'] ?? ''), 'second OTP code');
        $json = (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE);
        self::assertFalse(str_contains($json, $code), 'second verify response privacy');
    }

    /**
     * Reached guard: OtpController::requestCode and OtpController::verifyCode ignore national_id.
     * Fails without: the observed mobile-only OTP route contract.
     */
    public function testOtpNationalIdParityObserved(): void
    {
        $other = $this->createPatientFixture('nid-parity');
        $unknownNid = PatientTwoProofTestHelper::next_valid_national_id();
        self::assertNotSame($this->nationalId, $unknownNid, 'NID fixture differs');
        $knownCode = $this->requestCode($this->mobile, ['national_id' => $this->nationalId]);
        PatientTwoProofTestHelper::acting_as(0);
        $unknownCode = $this->requestCode($other['mobile'], ['national_id' => $unknownNid]);
        $knownVerify = $this->dispatchOtp('/clinic/v1/otp/verify', [
            'mobile' => $this->mobile,
            'code' => $knownCode,
            'purpose' => 'login',
        ], ['national_id' => $this->nationalId]);
        PatientTwoProofTestHelper::acting_as(0);
        $unknownVerify = $this->dispatchOtp('/clinic/v1/otp/verify', [
            'mobile' => $other['mobile'],
            'code' => $unknownCode,
            'purpose' => 'login',
        ], ['national_id' => $unknownNid]);
        self::assertSame(200, $knownVerify->get_status(), 'known NID verify status');
        self::assertSame(200, $unknownVerify->get_status(), 'unknown NID verify status');
        $knownData = $knownVerify->get_data();
        $unknownData = $unknownVerify->get_data();
        self::assertIsArray($knownData);
        self::assertIsArray($unknownData);
        self::assertSame(array_keys($knownData['data'] ?? []), array_keys($unknownData['data'] ?? []), 'NID response shape');
        $routes = rest_get_server()->get_routes();
        self::assertArrayNotHasKey('national_id', $routes['/clinic/v1/otp/request'][0]['args'] ?? [], 'request route NID argument');
        self::assertArrayNotHasKey('national_id', $routes['/clinic/v1/otp/verify'][0]['args'] ?? [], 'verify route NID argument');
    }

    /**
     * Reached guard: OtpService::verify registers failed attempts and locks the challenge.
     * Fails without: the attempt counter and lockout branch.
     */
    public function testRepeatedWrongOtpAttemptsReachThrottle(): void
    {
        $code = $this->requestCode($this->mobile);
        $maxAttempts = (int) App::settingsFactory()->forClinic($this->clinicId)->get('otp.max_attempts');
        self::assertGreaterThan(0, $maxAttempts, 'positive attempt limit');
        $wrong = $code === '000000' ? '999999' : '000000';
        for ($attempt = 1; $attempt <= $maxAttempts; ++$attempt) {
            $response = $this->dispatchOtp('/clinic/v1/otp/verify', [
                'mobile' => $this->mobile,
                'code' => $wrong,
                'purpose' => 'login',
            ]);
            $last = $attempt === $maxAttempts;
            self::assertSame($last ? 429 : 400, $response->get_status(), 'attempt status');
            $data = $response->get_data();
            self::assertIsArray($data);
            self::assertSame($last ? 'CLINIC_OTP_LOCKED' : 'CLINIC_OTP_INVALID', (string) ($data['code'] ?? ''), 'attempt code');
        }
        $locked = $this->dispatchOtp('/clinic/v1/otp/verify', [
            'mobile' => $this->mobile,
            'code' => $code,
            'purpose' => 'login',
        ]);
        self::assertSame(429, $locked->get_status(), 'locked correct-code status');
        self::assertSame([], WP_Session_Tokens::get_instance($this->patientUserId)->get_all(), 'locked session state');
    }

    /**
     * Reached guard: PatientController::me resolves the active two-proof binding.
     * Fails without: the active patient binding and session proof checks.
     */
    public function testPatientReadsOwnData(): void
    {
        $proof = PatientTwoProofTestHelper::seed_patient_proof(
            $this->patientUserId,
            $this->clinicId,
            $this->patientId,
            ['mobile' => $this->mobile, 'full_identity' => true, 'set_current_user' => true]
        );
        self::assertNotEmpty($proof['token'], 'patient session token');
        $response = $this->dispatchJson('GET', '/clinic/v1/patient/me', []);
        self::assertSame(200, $response->get_status(), 'own patient data status');
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame($this->patientId, (int) ($data['data']['id'] ?? 0), 'own patient id');
    }

    /**
     * Reached guard: PatientAccess::authorize_request resolves link_id ownership.
     * Fails without: the observed link selector proof-failure envelope.
     */
    public function testPatientForeignLinkParityObserved(): void
    {
        $other = $this->createPatientFixture('foreign-link');
        PatientTwoProofTestHelper::seed_patient_proof(
            $this->patientUserId,
            $this->clinicId,
            $this->patientId,
            ['mobile' => $this->mobile, 'full_identity' => true, 'set_current_user' => true]
        );
        $otherProof = PatientTwoProofTestHelper::seed_patient_proof(
            $other['user_id'],
            $this->clinicId,
            $other['patient_id'],
            ['mobile' => $other['mobile'], 'full_identity' => true, 'set_current_user' => true]
        );
        PatientTwoProofTestHelper::acting_as($this->patientUserId);
        $foreign = $this->dispatchJson('GET', '/clinic/v1/patient/me', ['link_id' => $otherProof['binding_id']]);
        $absent = $this->dispatchJson('GET', '/clinic/v1/patient/me', ['link_id' => 2147483647]);
        self::assertSame(403, $foreign->get_status(), 'foreign link observed status');
        self::assertSame(403, $absent->get_status(), 'absent link observed status');
        $foreignData = $foreign->get_data();
        $absentData = $absent->get_data();
        self::assertIsArray($foreignData);
        self::assertIsArray($absentData);
        self::assertSame((string) ($foreignData['code'] ?? ''), (string) ($absentData['code'] ?? ''), 'link code parity');
        self::assertSame((string) ($foreignData['message'] ?? ''), (string) ($absentData['message'] ?? ''), 'link message parity');
        self::assertSame(array_keys($foreignData), array_keys($absentData), 'link response shape');
    }

    /**
     * Reached guard: RestBase::requireCap rejects the patient on a staff route.
     * Fails without: the staff capability permission callback.
     */
    public function testPatientStaffEndpointUsesUniformDenial(): void
    {
        PatientTwoProofTestHelper::seed_patient_proof(
            $this->patientUserId,
            $this->clinicId,
            $this->patientId,
            ['mobile' => $this->mobile, 'full_identity' => true, 'set_current_user' => true]
        );
        $response = $this->dispatchJson('GET', '/clinic/v1/patients/' . $this->patientId, [], $this->clinicId);
        self::assertSame(403, $response->get_status(), 'staff endpoint status');
        $data = $response->get_data();
        self::assertIsArray($data);
        self::assertSame('CLINIC_PERMISSION_DENIED', (string) ($data['code'] ?? ''), 'staff endpoint code');
        self::assertSame('دسترسی ندارید', (string) ($data['message'] ?? ''), 'staff endpoint message');
    }

    /**
     * Reached guard: PatientController::link_record promotes the OTP mobile proof with NID.
     * Fails without: the two-factor binding promotion and exact login-row transitions.
     */
    public function testPatientLoginRowsFollowExpectedPaths(): void
    {
        $repo = new PatientLoginRepository(App::db());
        $before = $repo->find_account_by_user_id($this->patientUserId);
        self::assertIsArray($before);
        self::assertSame($this->accountId, (int) $before['id'], 'initial account row');
        self::assertSame(PatientLoginRepository::STATE_PENDING, (string) $before['state'], 'initial account state');
        self::assertNull($repo->find_binding($this->patientUserId, $this->clinicId, $this->patientId, false), 'initial binding row');

        $code = $this->requestCode($this->mobile);
        $afterRequest = $repo->find_account_by_user_id($this->patientUserId);
        self::assertIsArray($afterRequest);
        self::assertSame($this->accountId, (int) $afterRequest['id'], 'request keeps account row');
        self::assertSame(PatientLoginRepository::STATE_PENDING, (string) $afterRequest['state'], 'request keeps pending state');
        self::assertNull($repo->find_binding($this->patientUserId, $this->clinicId, $this->patientId, false), 'request adds no binding row');

        $sessionToken = '';
        $capture = static function (string $cookie, int $expire, int $expiration, int $userId, string $scheme, string $token) use (&$sessionToken): void {
            if ($sessionToken === '' && $token !== '') {
                $sessionToken = $token;
            }
        };
        add_action('set_logged_in_cookie', $capture, 10, 6);
        try {
            $verified = $this->dispatchOtp('/clinic/v1/otp/verify', [
                'mobile' => $this->mobile,
                'code' => $code,
                'purpose' => 'login',
            ]);
        } finally {
            remove_action('set_logged_in_cookie', $capture, 10);
        }
        self::assertSame(200, $verified->get_status(), 'OTP verify status');
        self::assertNotSame('', $sessionToken, 'issued session token');
        $afterVerify = $repo->find_account_by_user_id($this->patientUserId);
        self::assertIsArray($afterVerify);
        self::assertSame($this->accountId, (int) $afterVerify['id'], 'verify keeps account row');
        self::assertSame(PatientLoginRepository::STATE_PENDING, (string) $afterVerify['state'], 'verify keeps pending state');
        self::assertNull($repo->find_binding($this->patientUserId, $this->clinicId, $this->patientId, false), 'verify adds no binding row');

        $linked = $this->withSessionToken($this->patientUserId, $sessionToken, function (): WP_REST_Response {
            return $this->dispatchJson('POST', '/clinic/v1/patient/link-record', [
                'clinic_id' => $this->clinicId,
                'national_id' => $this->nationalId,
            ]);
        });
        self::assertSame(200, $linked->get_status(), 'link-record status');
        $account = $repo->find_account_by_user_id($this->patientUserId);
        self::assertIsArray($account);
        self::assertSame($this->accountId, (int) $account['id'], 'linked account row identity');
        self::assertSame(PatientLoginRepository::STATE_ACTIVE, (string) $account['state'], 'linked account state');
        $binding = $repo->find_binding($this->patientUserId, $this->clinicId, $this->patientId, true);
        self::assertIsArray($binding);
        self::assertSame($this->clinicId, (int) $binding['clinic_id'], 'binding clinic');
        self::assertSame($this->patientId, (int) $binding['patient_id'], 'binding patient');
        self::assertSame(PatientLoginRepository::METHOD_TWO_FACTOR, (string) $binding['verification_method'], 'binding method');
    }

    /** @return array{user_id: int, patient_id: int, mobile: string, national_id: string, account_id: int} */
    private function createPatientFixture(string $tag): array
    {
        $userId = self::factory()->user->create(['role' => RolesAndCapabilities::ROLE_PATIENT]);
        self::assertGreaterThan(0, $userId, 'patient user fixture');
        $mobile = $this->nextMobile();
        $nationalId = PatientTwoProofTestHelper::next_valid_national_id();
        $now = App::db()->nowUtcSql();
        $inserted = App::db()->insert('cpms_patients', [
            'clinic_id' => $this->clinicId,
            'mrn' => 'ROLE-' . strtoupper(bin2hex(random_bytes(6))),
            'first_name' => 'Role',
            'last_name' => $tag,
            'mobile' => $mobile,
            'national_id' => $nationalId,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertTrue($inserted, 'patient row fixture');
        $patientId = (int) App::db()->wpdb_last_insert_id();
        self::assertGreaterThan(0, $patientId, 'patient row id');
        $repo = new PatientLoginRepository(App::db());
        $accountId = $repo->insert_pending_account($userId, $mobile);
        self::assertGreaterThan(0, $accountId, 'pending account fixture');

        return [
            'user_id' => $userId,
            'patient_id' => $patientId,
            'mobile' => $mobile,
            'national_id' => $nationalId,
            'account_id' => $accountId,
        ];
    }

    private function makeRoleUser(string $role, string $membershipRole): int
    {
        if ($role === self::CUSTOM_ROLE && get_role($role) === null) {
            add_role($role, 'Role matrix outsider', ['read' => true]);
        }
        $userId = self::factory()->user->create(['role' => $role]);
        self::assertGreaterThan(0, $userId, 'role user fixture');
        if (in_array($membershipRole, [
            RolesAndCapabilities::ROLE_SECRETARY,
            RolesAndCapabilities::ROLE_DOCTOR,
            RolesAndCapabilities::ROLE_ACCOUNTANT,
            RolesAndCapabilities::ROLE_MANAGER,
        ], true)) {
            self::assertGreaterThan(0, cpms_test_seed_membership($userId, $this->clinicId, $membershipRole), 'staff membership fixture');
        }
        if ($role === 'administrator') {
            self::assertGreaterThan(0, cpms_test_seed_membership($userId, $this->clinicId, RolesAndCapabilities::ROLE_MANAGER), 'administrator membership fixture');
        }

        return $userId;
    }

    private function nextMobile(): string
    {
        return '09' . sprintf('%09d', random_int(0, 999999999));
    }

    /** @param array<string, mixed> $query */
    private function requestCode(string $mobile, array $query = []): string
    {
        $response = $this->dispatchOtp('/clinic/v1/otp/request', [
            'mobile' => $mobile,
            'purpose' => 'login',
        ], $query);
        self::assertSame(200, $response->get_status(), 'OTP request status');
        $data = $response->get_data();
        self::assertIsArray($data);
        $code = $this->recordedCode();
        $json = (string) wp_json_encode($data, JSON_UNESCAPED_UNICODE);
        self::assertFalse(str_contains($json, $code), 'OTP request response privacy');

        return $code;
    }

    private function recordedCode(): string
    {
        self::assertNotEmpty($this->recorder->textSends, 'recording provider fixture');
        $message = (string) $this->recorder->textSends[count($this->recorder->textSends) - 1]['message'];
        self::assertSame(1, preg_match('/(?<![0-9])([0-9]{6})(?![0-9])/', $message, $matches), 'recorded OTP shape');
        self::assertIsArray($matches);

        return (string) $matches[1];
    }

    /** @param array<string, mixed> $body @param array<string, mixed> $query */
    private function dispatchOtp(string $route, array $body, array $query = []): WP_REST_Response
    {
        $_SERVER['REMOTE_ADDR'] = $this->ipPrefix . $this->ipSequence++;
        $request = new WP_REST_Request('POST', $route);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode($body));
        $request->set_query_params($query);

        return rest_do_request($request);
    }

    /** @param array<string, mixed> $params */
    private function dispatchJson(string $method, string $route, array $params = [], ?int $clinicId = null): WP_REST_Response
    {
        $_SERVER['REMOTE_ADDR'] = $this->ipPrefix . $this->ipSequence++;
        $request = new WP_REST_Request($method, $route);
        if ($method === 'GET') {
            $request->set_query_params($params);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($params));
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        if ($clinicId !== null) {
            $request->set_header('X-CPMS-Clinic-Id', (string) $clinicId);
        }

        return rest_do_request($request);
    }

    /** @template T @param callable(): T $callback */
    private function withSessionToken(int $userId, string $sessionToken, callable $callback): mixed
    {
        $previousCookie = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
        PatientTwoProofTestHelper::acting_as($userId);
        $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie(
            $userId,
            time() + PatientSessionProofStore::SESSION_TTL_SECONDS,
            'logged_in',
            $sessionToken
        );
        App::patient_session_scope()->set_in_process_session_token($userId, $sessionToken);
        try {
            return $callback();
        } finally {
            if ($previousCookie === null) {
                unset($_COOKIE[LOGGED_IN_COOKIE]);
            } else {
                $_COOKIE[LOGGED_IN_COOKIE] = $previousCookie;
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function loginAccountRowByUser(int $userId): ?array
    {
        return App::db()->fetchRow(
            'SELECT id, kind, wp_user_id, mobile, state FROM ' . App::db()->table('cpms_patient_logins') .
            ' WHERE kind = %s AND wp_user_id = %d LIMIT 1',
            [PatientLoginRepository::KIND_ACCOUNT, $userId]
        );
    }

    private function loginAccountRowByMobile(string $mobile): ?array
    {
        return App::db()->fetchRow(
            'SELECT id, kind, wp_user_id, mobile, state FROM ' . App::db()->table('cpms_patient_logins') .
            ' WHERE kind = %s AND mobile = %s LIMIT 1',
            [PatientLoginRepository::KIND_ACCOUNT, $mobile]
        );
    }

    private function snapshotRateLimitKeys(): void
    {
        $rows = App::db()->fetchAll(
            'SELECT window_key, window_id FROM ' . App::db()->table('cpms_rate_limits')
        );
        foreach ($rows as $row) {
            $this->originalRateLimitKeys[(string) $row['window_key'] . ':' . (int) $row['window_id']] = true;
        }
    }

    private function removeRateLimitRowsAddedByTest(): void
    {
        $rows = App::db()->fetchAll(
            'SELECT window_key, window_id FROM ' . App::db()->table('cpms_rate_limits')
        );
        foreach ($rows as $row) {
            $key = (string) $row['window_key'] . ':' . (int) $row['window_id'];
            if (!isset($this->originalRateLimitKeys[$key])) {
                App::db()->delete('cpms_rate_limits', [
                    'window_key' => (string) $row['window_key'],
                    'window_id' => (int) $row['window_id'],
                ]);
            }
        }
    }
}
