<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Application\Patients\PatientCsvExportService;
use ClinicCore\Application\Patients\PatientCsvImportService;
use ClinicCore\Application\Patients\PatientCsvParser;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Time\PersianDigits;
use RuntimeException;
use WP_UnitTestCase;

final class PatientCsvExportTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private int $secretary_id = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        App::resetScope();
        $this->secretary_id = $this->makeUser(RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($this->secretary_id, 1, RolesAndCapabilities::ROLE_SECRETARY);
        wp_set_current_user($this->secretary_id);
        ScopeContext::set(ClinicScope::forClinic(1));
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        App::resetScope();
        parent::tearDown();
    }

    public function testExportStreamsCurrentClinicRowsWithSampleHeaderAndParserRoundTrip(): void
    {
        $clinic_one = $this->createClinic();
        $clinic_two = $this->createClinic();
        cpms_test_seed_membership($this->secretary_id, $clinic_one, RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($this->secretary_id, $clinic_two, RolesAndCapabilities::ROLE_SECRETARY);
        ScopeContext::set(ClinicScope::forClinic($clinic_one));

        $formula_row = [
            'first_name' => '=SUM(1)',
            'last_name' => 'نام, "نمونه"',
            'national_id' => '0000000140',
            'mobile' => '09120000011',
        ];
        $normal_row = [
            'first_name' => 'آوا',
            'last_name' => 'نمونه',
            'national_id' => '0000000061',
            'mobile' => '09120000012',
        ];
        $outside_row = [
            'first_name' => 'OUTSIDE-CLINIC-MARKER',
            'last_name' => 'نمونه',
            'national_id' => '0000000302',
            'mobile' => '09120000013',
        ];

        App::patientService()->create($formula_row, $this->secretary_id);
        App::patientService()->create($normal_row, $this->secretary_id);
        ScopeContext::set(ClinicScope::forClinic($clinic_two));
        App::patientService()->create($outside_row, $this->secretary_id);
        ScopeContext::set(ClinicScope::forClinic($clinic_one));

        $old_post = $_POST;
        $_POST['clinic_id'] = $clinic_two;
        $logs_before = $this->opLogCount();
        ob_start();
        try {
            $count = PatientCsvExportService::from_app()->stream();
            $csv = (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $_POST = $old_post;
        }

        self::assertSame(2, $count);
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $sample_header = str_getcsv(
            rtrim(explode("\n", substr(PatientCsvImportService::sample_csv(), 3), 2)[0], "\r"),
            ',',
            '"',
            ''
        );
        $export_lines = explode("\n", substr($csv, 3));
        $export_header = str_getcsv(rtrim($export_lines[0], "\r"), ',', '"', '');
        $expected_header = ['نام', 'نام خانوادگی', 'کد ملی', 'شماره تماس'];
        self::assertSame($expected_header, $sample_header);
        self::assertSame($expected_header, $export_header);
        self::assertCount(4, $export_header);
        foreach (array_slice($export_lines, 1, 2) as $line) {
            self::assertCount(4, str_getcsv(rtrim($line, "\r"), ',', '"', ''));
        }
        self::assertStringNotContainsString('OUTSIDE-CLINIC-MARKER', $csv);
        self::assertStringContainsString("'=SUM(1)", $csv);

        $parsed = (new PatientCsvParser())->parse($csv);
        self::assertSame(2, $parsed['data_rows']);
        // D4: the exporter writes the neutralised cell («'=SUM(1)») and the
        // importer unwinds exactly that apostrophe, so the round trip keeps the
        // patient's own value instead of storing the exporter's marker.
        self::assertSame('=SUM(1)', $parsed['rows'][0]['first_name']);
        self::assertSame($formula_row['first_name'], $parsed['rows'][0]['first_name']);
        self::assertSame($formula_row['last_name'], $parsed['rows'][0]['last_name']);
        self::assertSame($formula_row['national_id'], $parsed['rows'][0]['national_id']);
        self::assertSame($formula_row['mobile'], $parsed['rows'][0]['mobile']);
        self::assertSame($normal_row, [
            'first_name' => $parsed['rows'][1]['first_name'],
            'last_name' => $parsed['rows'][1]['last_name'],
            'national_id' => $parsed['rows'][1]['national_id'],
            'mobile' => $parsed['rows'][1]['mobile'],
        ]);
        self::assertSame($logs_before + 1, $this->opLogCount());
        $log = App::db()->fetchRow(
            'SELECT message, context_json FROM ' . App::db()->table('cpms_operational_logs')
                . ' WHERE message = %s ORDER BY id DESC LIMIT 1',
            ['Patient CSV export completed']
        );
        self::assertIsArray($log);
        self::assertSame(['count' => 2], json_decode((string) $log['context_json'], true));
    }

    public function testResponseHeadersUsePrivateCsvAttachmentWithoutPatientData(): void
    {
        $headers = PatientCsvExportService::response_headers();

        self::assertSame('text/csv; charset=utf-8', $headers['Content-Type']);
        self::assertSame('attachment; filename="patient-list.csv"', $headers['Content-Disposition']);
        self::assertSame('private, max-age=0, no-cache', $headers['Cache-Control']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
    }

    public function testExportUsesPatientPageReadRefusalAndRequiresNonce(): void
    {
        $accountant_id = $this->makeUser(RolesAndCapabilities::ROLE_ACCOUNTANT);
        wp_set_current_user($accountant_id);
        $page_refusal = $this->captureWpDie(static fn () => PatientAdminPage::render());
        $export_refusal = $this->captureWpDie(static fn () => PatientAdminPage::handle_export());
        self::assertNotNull($page_refusal);
        self::assertNotNull($export_refusal);
        self::assertSame($page_refusal['message'], $export_refusal['message']);

        wp_set_current_user($this->secretary_id);
        $old_post = $_POST;
        $old_request = $_REQUEST;
        $_POST = ['action' => 'cpms_patient_csv_export'];
        $_REQUEST = $_POST;
        try {
            $missing_nonce = $this->captureWpDie(static fn () => PatientAdminPage::handle_export());
        } finally {
            $_POST = $old_post;
            $_REQUEST = $old_request;
        }
        self::assertNotNull($missing_nonce);
    }

    public function testPatientPageOffersExportAndShowsResolvedClinicWithoutNotice(): void
    {
        wp_set_current_user($this->secretary_id);
        $old_method = $_SERVER['REQUEST_METHOD'] ?? null;
        $old_post = $_POST;
        $old_request = $_REQUEST;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $_REQUEST = [];
        try {
            ob_start();
            try {
                PatientAdminPage::render();
                $scoped_html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            self::assertStringContainsString('cpms_patient_csv_export', $scoped_html);
            self::assertStringContainsString('دریافت خروجی CSV بیماران', $scoped_html);
            self::assertStringContainsString('name="_wpnonce"', $scoped_html);
            $max_rows_fa = PersianDigits::format_int(PatientCsvParser::MAX_ROWS);
            self::assertStringContainsString(
                sprintf(
                    'اگر تعداد بیماران از %1$s بیشتر است، برای واردکردن دوباره، فایل را به چند فایل با حداکثر %1$s ردیف تقسیم کنید.',
                    $max_rows_fa
                ),
                $scoped_html
            );

            $this->createClinic();
            App::resetScope();
            ob_start();
            try {
                PatientAdminPage::render();
                $missing_scope_html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            // R1(c): two clinics exist but the secretary holds exactly one
            // active membership, so the clinic binds automatically and no
            // scope-missing notice may render; the resolved clinic rides in
            // the hidden field (R2).
            self::assertStringNotContainsString('notice-warning', $missing_scope_html);
            self::assertStringNotContainsString('برای دریافت خروجی بیماران، مطب مشخصی در دسترس نیست', $missing_scope_html);
            self::assertStringContainsString('جستجوی بیمار', $missing_scope_html);
            self::assertStringContainsString('cpms_patient_csv_export', $missing_scope_html);
            self::assertStringContainsString('دریافت خروجی CSV بیماران', $missing_scope_html);
            self::assertStringContainsString('name="clinic_id" value="1"', $missing_scope_html);
        } finally {
            if ($old_method === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $old_method;
            }
            $_POST = $old_post;
            $_REQUEST = $old_request;
        }
    }

    private function makeUser(string $role): int
    {
        $login = 'patient_csv_export_' . bin2hex(random_bytes(5));
        $user_id = wp_create_user($login, 'pass-12345', $login . '@test.local');
        if (is_wp_error($user_id)) {
            self::fail($user_id->get_error_message());
        }
        $id = (int) $user_id;
        $user = get_userdata($id);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $id;
    }

    private function createClinic(): int
    {
        $db = App::db();
        $organization_id = (int) $db->fetchValue(
            'SELECT organization_id FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d',
            [1]
        );
        self::assertGreaterThan(0, $organization_id);
        $ok = $db->insert('cpms_clinics', [
            'organization_id' => $organization_id,
            'name' => 'CSV export scope fixture',
            'slug' => 'csv-export-scope-' . bin2hex(random_bytes(6)),
            'timezone' => 'UTC',
            'created_at' => $db->nowUtcSql(),
            'updated_at' => $db->nowUtcSql(),
        ]);
        self::assertTrue($ok);

        return $db->wpdb_last_insert_id();
    }

    private function opLogCount(): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_operational_logs')
        );
    }

    /** @return array{message:string,args:array<string,mixed>}|null */
    private function captureWpDie(callable $callback): ?array
    {
        $captured = [];
        $handler = static function () use (&$captured): callable {
            return static function ($message, $title = '', $args = []) use (&$captured): void {
                $captured[] = [
                    'message' => is_string($message) ? $message : '',
                    'args' => is_array($args) ? $args : [],
                ];
                throw new RuntimeException('CPMS_TEST_WP_DIE');
            };
        };
        add_filter('wp_die_handler', $handler, PHP_INT_MAX);
        try {
            $callback();
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'CPMS_TEST_WP_DIE') {
                throw $exception;
            }
        } finally {
            remove_filter('wp_die_handler', $handler, PHP_INT_MAX);
        }

        return $captured[0] ?? null;
    }
}
