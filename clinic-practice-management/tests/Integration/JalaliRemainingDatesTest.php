<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsUi;
use ClinicCore\Admin\PrescriptionPrintPage;
use ClinicCore\Application\System\QueueDiagnosis;
use ClinicCore\Application\System\SystemHealthService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

final class JalaliRemainingDatesTest extends WP_UnitTestCase
{
    private const FIXED_TIMESTAMP = 1774094400;

    private int $previous_user_id = 0;
    private string $previous_timezone = 'UTC';
    /** @var array<string, mixed> */
    private array $previous_get = [];
    /** @var array<string, mixed> */
    private array $previous_post = [];
    private ?string $license_keypair = null;
    private ?\Closure $license_public_key_filter = null;
    private ?\Closure $license_dev_mode_filter = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::resetScope();
        Settings::flushCache();
        $this->previous_user_id = get_current_user_id();
        $this->previous_timezone = date_default_timezone_get();
        $this->previous_get = $_GET;
        $this->previous_post = $_POST;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->license_public_key_filter !== null) {
                remove_filter(
                    'cpms_license_public_key',
                    $this->license_public_key_filter,
                    PHP_INT_MAX
                );
            }
            if ($this->license_dev_mode_filter !== null) {
                remove_filter(
                    'cpms_license_dev_mode',
                    $this->license_dev_mode_filter,
                    PHP_INT_MAX
                );
            }
            wp_set_current_user($this->previous_user_id);
            $_GET = $this->previous_get;
            $_POST = $this->previous_post;
            date_default_timezone_set($this->previous_timezone);
            App::resetScope();
            Settings::flushCache();
            if ($this->license_keypair !== null) {
                sodium_memzero($this->license_keypair);
                $this->license_keypair = null;
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_system_health_displays_license_expiry_in_jalali(): void
    {
        $this->install_expired_license_fixture();

        $health = App::system_health_service()->run();
        $license_detail = '';
        foreach ($health['checks'] as $check) {
            if ($check['key'] === 'license.state') {
                $license_detail = (string) $check['detail'];
                break;
            }
        }

        self::assertStringContainsString('مهلت/انقضا ۱۴۰۵/۰۱/۰۱', $license_detail);
        self::assertStringNotContainsString('2026-03-21', $license_detail);
    }

    public function test_queue_diagnosis_displays_scheduler_and_heartbeat_in_jalali(): void
    {
        $diagnosis = QueueDiagnosis::classify([
            'last_tick_at' => self::FIXED_TIMESTAMP,
            'heartbeat_source' => 'installation',
            'now' => self::FIXED_TIMESTAMP + 60,
            'stale_after_sec' => 300,
            'failed' => 0,
            'queued' => 0,
            'has_activity' => false,
            'schedule_scheduled' => true,
            'next_scheduled_at' => self::FIXED_TIMESTAMP + 3600,
            'wp_cron_disabled' => false,
        ]);

        self::assertSame(QueueDiagnosis::STATE_HEALTHY, $diagnosis['state']);
        self::assertStringContainsString('۱۴۰۵/۰۱/۰۱ ۱۲:۰۰ UTC', $diagnosis['detail']);
        self::assertStringContainsString('۱۴۰۵/۰۱/۰۱ ۱۳:۰۰ UTC', $diagnosis['detail']);
        self::assertStringNotContainsString('2026-03-21 12:00', $diagnosis['detail']);
        self::assertStringNotContainsString('2026-03-21 13:00', $diagnosis['detail']);
    }

    public function test_prescription_print_footer_displays_jalali_and_keeps_utc_value(): void
    {
        $fixture = $this->make_print_fixture();
        $print_data = App::clinicalService()->prescriptionForPrint(
            $fixture['doctor_id'],
            $fixture['visit_id'],
            $fixture['rx_id']
        );
        $printed_at_utc = (string) $print_data['printed_at_utc'];
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
            $printed_at_utc
        );

        // Fixed conversion anchor is also asserted in tests/js/presentation-regressions.spec.js:39.
        $fixed_display = CpmsUi::jalali_date_time('2026-03-21 12:00:00', 'UTC');
        self::assertSame('۱۴۰۵/۰۱/۰۱ ۱۲:۰۰', $fixed_display);
        self::assertStringNotContainsString('2026-03-21', $fixed_display);

        $previous_get = $_GET;
        $previous_user_id = get_current_user_id();
        $_GET['visit_id'] = (string) $fixture['visit_id'];
        $_GET['rx'] = (string) $fixture['rx_id'];
        wp_set_current_user($fixture['doctor_id']);
        self::assertTrue(current_user_can(RolesAndCapabilities::RX_READ));

        $render_started_minute = intdiv(time(), 60);
        $html = '';
        $buffer_level = ob_get_level();
        ob_start();
        try {
            PrescriptionPrintPage::render();
            $html = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
            $_GET = $previous_get;
            wp_set_current_user($previous_user_id);
        }

        $render_finished_minute = intdiv(time(), 60);
        $matched = preg_match(
            '/<div class="footer">\s*(.*?)<\/div>/s',
            $html,
            $footer_match
        );
        self::assertSame(1, $matched);
        $footer = (string) ($footer_match[1] ?? '');
        $footer_pattern = '/چاپ‌شده در ([۰-۹]{4}\/[۰-۹]{2}\/[۰-۹]{2} [۰-۹]{2}:[۰-۹]{2}) UTC/u';
        self::assertSame(1, preg_match($footer_pattern, $footer, $date_match));
        $printed_at_fa = (string) ($date_match[1] ?? '');
        $possible_print_times = [];
        for ($minute = $render_started_minute; $minute <= $render_finished_minute; ++$minute) {
            $possible_print_times[] = CpmsUi::jalali_date_time(
                gmdate('Y-m-d H:i:s', $minute * 60),
                'UTC'
            );
        }
        self::assertContains($printed_at_fa, $possible_print_times);
        self::assertSame(0, preg_match('/[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}/', $footer));
    }

    private function install_expired_license_fixture(): void
    {
        if (!LicenseSignature::available()) {
            $this->markTestSkipped('sodium is required for the signed fixture.');
        }

        $dev_filter = static fn (): bool => false;
        $this->license_dev_mode_filter = $dev_filter;
        add_filter('cpms_license_dev_mode', $dev_filter, PHP_INT_MAX);

        $keypair = sodium_crypto_sign_keypair();
        $this->license_keypair = $keypair;
        $public_key = base64_encode(sodium_crypto_sign_publickey($keypair));
        $filter = static fn (): string => $public_key;
        $this->license_public_key_filter = $filter;
        add_filter('cpms_license_public_key', $filter, PHP_INT_MAX);

        $payload = [
            'product' => 'cpms',
            'license_id' => 'jalali-remaining-test',
            'install_id' => App::licenseService()->installId(),
            'issued_at' => self::FIXED_TIMESTAMP - 86400,
            'expires_at' => self::FIXED_TIMESTAMP,
            'revoked' => false,
            'suspended' => false,
            'plan' => 'annual',
            'entitlements' => ['features' => ['updates' => false]],
        ];
        $canonical_json = LicenseSignature::canonicalJson($payload);
        $signature = base64_encode(
            sodium_crypto_sign_detached(
                $canonical_json,
                sodium_crypto_sign_secretkey($keypair)
            )
        );
        App::licenseService()->activateWithDocument(
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE),
            $signature
        );
    }

    /**
     * @return array{doctor_id:int,visit_id:int,rx_id:int}
     */
    private function make_print_fixture(): array
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $doctor_id = $this->make_user('jalali_remaining_doctor', 'cpms_doctor');
        $secretary_id = $this->make_user('jalali_remaining_secretary', 'cpms_secretary');
        cpms_test_seed_membership($doctor_id, 1, 'cpms_doctor');

        self::assertNotFalse($wpdb->insert(
            $wpdb->prefix . 'cpms_clinicians',
            [
                'clinic_id' => 1,
                'full_name' => 'Dr Jalali Print',
                'wp_user_id' => $doctor_id,
                'specialty' => 'طب داخلی',
                'is_active' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%d', '%s', '%d', '%s', '%s']
        ));
        $clinician_id = (int) $wpdb->insert_id;

        self::assertNotFalse($wpdb->insert(
            $wpdb->prefix . 'cpms_patients',
            [
                'clinic_id' => 1,
                'mrn' => 'MR-JALALI-REMAINING-1',
                'first_name' => 'شمسی',
                'last_name' => 'آزمایشی',
                'mobile' => '09125550123',
                'birth_date' => '1990-05-10',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        ));
        $patient_id = (int) $wpdb->insert_id;

        $visit = App::visitService()->walkIn($secretary_id, $patient_id, $clinician_id);
        $visit_id = (int) $visit['id'];
        App::visitService()->transition($doctor_id, $visit_id, 'call');
        App::visitService()->transition($doctor_id, $visit_id, 'start');
        $rx = App::clinicalService()->createPrescription($doctor_id, $visit_id, [
            'items' => [[
                'generic_name' => 'داروی آزمایشی',
                'dose' => '1',
                'frequency' => 'روزانه',
            ]],
        ]);

        return [
            'doctor_id' => $doctor_id,
            'visit_id' => $visit_id,
            'rx_id' => (int) $rx['id'],
        ];
    }

    private function make_user(string $login, string $role): int
    {
        $user_id = (int) wp_create_user($login, 'pass-12345', $login . '@test.local');
        $user = get_userdata($user_id);
        if ($user !== false) {
            $user->set_role($role);
        }

        return $user_id;
    }
}
