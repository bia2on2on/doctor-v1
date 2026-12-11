<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsAdminMenu;
use ClinicCore\Admin\PatientCsvImportPage;
use ClinicCore\Application\Licensing\DemoLimits;
use ClinicCore\Application\Patients\PatientCsvImportService;
use ClinicCore\Application\Patients\PatientCsvImportStagingStore;
use ClinicCore\Application\Patients\PatientCsvParseException;
use ClinicCore\Application\Patients\PatientCsvParser;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Settings\Settings;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;
use WP_UnitTestCase;

final class PatientCsvImportTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private int $secretaryId = 0;
    private int $nationalIdCounter = 120000000;
    private int $mobileCounter = 100;
    private string $stageRoot = '';
    private PatientCsvImportStagingStore $store;
    private PatientRepository $repository;
    private PatientCsvImportService $importer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        Settings::flushCache();
        App::resetScope();
        $this->secretaryId = $this->makeUser(RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($this->secretaryId, 1, RolesAndCapabilities::ROLE_SECRETARY);
        wp_set_current_user($this->secretaryId);
        App::resetScope();
        \ClinicCore\Application\Scope\ScopeContext::set(ClinicScope::forClinic(1));

        $this->stageRoot = sys_get_temp_dir() . '/cpms-patient-import-' . bin2hex(random_bytes(8));
        $this->store = new PatientCsvImportStagingStore($this->stageRoot);
        $db = App::db();
        $this->repository = new PatientRepository($db);
        $this->importer = new PatientCsvImportService(
            App::patientService(),
            $this->repository,
            $this->store,
            $db,
            new DemoLimits($db),
            App::op()
        );
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        App::resetScope();
        $paths = glob($this->stageRoot . '/*');
        foreach (is_array($paths) ? $paths : [] as $path) {
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }
        if (is_dir($this->stageRoot)) {
            @rmdir($this->stageRoot);
        }
        parent::tearDown();
    }

    public function testPreviewLeavesPatientRowsUntouchedAndCommitWritesAuditEvents(): void
    {
        $before = $this->patientCount();
        $rows = [
            $this->validRow('آوا', $this->uniqueNationalId(), $this->uniqueMobile()),
            $this->validRow('رها', $this->uniqueNationalId(), $this->uniqueMobile()),
        ];
        $preview = $this->importer->preview($this->csvFor($rows), $this->secretaryId);

        self::assertSame($before, $this->patientCount());
        self::assertSame(2, $preview['counts']['total']);
        self::assertSame(2, $preview['counts']['ok']);
        self::assertSame(0, $preview['counts']['rejected']);

        $report = $this->importer->commit($preview['token'], $this->secretaryId);
        self::assertNotNull($report);
        self::assertSame(2, $report['created_count']);
        self::assertSame(0, $report['rejected_count']);
        self::assertSame($before + 2, $this->patientCount());
        foreach ($rows as $row) {
            $patient = $this->repository->findByMobile(1, $row['mobile']);
            self::assertNotNull($patient);
            $audit_sql = 'SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs')
                . ' WHERE action = %s AND resource_id = %d';
            $auditCount = (int) App::db()->fetchValue(
                $audit_sql,
                ['PATIENT_CREATED', (int) $patient['id']]
            );
            self::assertGreaterThanOrEqual(1, $auditCount);
        }
        self::assertNull($this->store->pending($this->secretaryId, 1));

        $log_sql = 'SELECT message, context_json FROM '
            . App::db()->table('cpms_operational_logs')
            . ' WHERE message = %s ORDER BY id DESC LIMIT 1';
        $log = App::db()->fetchRow($log_sql, ['Patient CSV import completed']);
        self::assertIsArray($log);
        $logText = (string) $log['message'] . ' ' . (string) $log['context_json'];
        foreach ($rows as $row) {
            self::assertStringNotContainsString($row['first_name'], $logText);
            self::assertStringNotContainsString($row['national_id'], $logText);
            self::assertStringNotContainsString($row['mobile'], $logText);
        }
    }

    public function testPaddedNationalIdIsMarkedCorrectedThroughFinalReport(): void
    {
        $row = $this->validRow('آوا', '000000061', $this->uniqueMobile());
        $preview = $this->importer->preview($this->csvFor([$row]), $this->secretaryId);

        self::assertSame('corrected', $preview['preview_rows'][0]['status']);
        self::assertSame('0000000061', $preview['preview_rows'][0]['national_id']);
        $report = $this->importer->commit($preview['token'], $this->secretaryId);

        self::assertNotNull($report);
        self::assertSame(1, $report['created_count']);
        self::assertStringContainsString('اصلاح شد', $report['rows'][0]['reason']);
    }

    public function testExistingNationalIdIsRejectedAndStoredPatientRemainsUnchanged(): void
    {
        $national_id = $this->uniqueNationalId();
        $existing = App::patientService()->create([
            'first_name' => 'بیمار',
            'last_name' => 'پیشین',
            'national_id' => $national_id,
            'mobile' => $this->uniqueMobile(),
        ], $this->secretaryId);
        $before = $this->repository->find((int) $existing['id']);
        $row = $this->validRow('نام تازه', $national_id, $this->uniqueMobile());
        $preview = $this->importer->preview($this->csvFor([$row]), $this->secretaryId);

        self::assertSame(0, $preview['counts']['ok']);
        self::assertSame(1, $preview['counts']['duplicates']);
        $report = $this->importer->commit($preview['token'], $this->secretaryId);

        self::assertNotNull($report);
        self::assertSame(0, $report['created_count']);
        self::assertSame(1, $report['rejected_count']);
        self::assertStringContainsString('کد ملی', $report['rows'][0]['reason']);
        self::assertSame($before, $this->repository->find((int) $existing['id']));
    }

    public function testSecondFileOccurrencesOfNationalIdAndMobileAreRejected(): void
    {
        $national_id = $this->uniqueNationalId();
        $secondNationalId = $this->uniqueNationalId();
        $mobile = $this->uniqueMobile();
        $rows = [
            $this->validRow('آوا', $national_id, $mobile),
            $this->validRow('رها', $national_id, $this->uniqueMobile()),
            $this->validRow('مانی', $secondNationalId, $mobile),
        ];
        $preview = $this->importer->preview($this->csvFor($rows), $this->secretaryId);

        self::assertSame(1, $preview['counts']['ok']);
        self::assertSame(2, $preview['counts']['rejected']);
        self::assertSame(2, $preview['counts']['duplicates']);
        self::assertStringContainsString(
            'کد ملی در فایل تکراری',
            $preview['preview_rows'][1]['reason']
        );
        self::assertStringContainsString(
            'شماره تماس در فایل تکراری',
            $preview['preview_rows'][2]['reason']
        );

        $report = $this->importer->commit($preview['token'], $this->secretaryId);
        self::assertNotNull($report);
        self::assertSame(1, $report['created_count']);
        self::assertSame(2, $report['rejected_count']);
    }

    public function testExistingMobileInvalidChecksumAndMissingMobileAreRejected(): void
    {
        $existingMobile = $this->uniqueMobile();
        App::patientService()->create([
            'first_name' => 'موبایل',
            'last_name' => 'موجود',
            'mobile' => $existingMobile,
        ], $this->secretaryId);
        $rows = [
            $this->validRow('ردیف', $this->uniqueNationalId(), $existingMobile),
            $this->validRow('کد', '0000000141', $this->uniqueMobile()),
            $this->validRow('موبایل', $this->uniqueNationalId(), ''),
        ];
        $preview = $this->importer->preview($this->csvFor($rows), $this->secretaryId);

        self::assertSame(0, $preview['counts']['ok']);
        self::assertSame(3, $preview['counts']['rejected']);
        self::assertSame(1, $preview['counts']['duplicates']);
        self::assertStringContainsString('شماره تماس از قبل', $preview['preview_rows'][0]['reason']);
        self::assertStringContainsString('کد ملی معتبر نیست', $preview['preview_rows'][1]['reason']);
        self::assertStringContainsString(
            'شماره تماس الزامی است',
            $preview['preview_rows'][2]['reason']
        );

        $report = $this->importer->commit($preview['token'], $this->secretaryId);
        self::assertNotNull($report);
        self::assertSame(3, $report['rejected_count']);
        self::assertStringContainsString('شماره تماس', $report['rows'][0]['reason']);
        self::assertStringContainsString('کد ملی معتبر نیست', $report['rows'][1]['reason']);
        self::assertStringContainsString('شماره تماس الزامی است', $report['rows'][2]['reason']);
    }

    public function testMissingMobileHeaderIsRefusedWithMobileGuidance(): void
    {
        $before = $this->patientCount();

        try {
            $this->importer->preview(
                "first_name,last_name,national_id\r\nآوا,نمونه,0000000140\r\n",
                $this->secretaryId
            );
            self::fail('A CSV without a mobile header must be refused.');
        } catch (PatientCsvParseException $exception) {
            self::assertSame('header_required', $exception->error_code);
            self::assertStringContainsString('شماره تماس', $exception->getMessage());
        }

        self::assertSame($before, $this->patientCount());
    }

    public function testCsvNamedPhpScriptIsRefusedBeforeStaging(): void
    {
        $upload = ['name' => 'patient-script.csv', 'contents' => "<?php echo 'blocked';"];
        self::assertSame('csv', strtolower((string) pathinfo($upload['name'], PATHINFO_EXTENSION)));
        try {
            $this->importer->preview($upload['contents'], $this->secretaryId);
            self::fail('PHP source does not satisfy the CSV header structure.');
        } catch (PatientCsvParseException $exception) {
            self::assertSame('header_required', $exception->error_code);
            self::assertStringContainsString(
                'ستون‌های نام، نام خانوادگی و شماره تماس الزامی هستند',
                $exception->getMessage()
            );
        }
        self::assertNull($this->store->pending($this->secretaryId, 1));
        self::assertSame([], glob($this->stageRoot . '/*'));
    }

    public function testOneServiceFailureDoesNotPreventTheNextRow(): void
    {
        $firstMobile = $this->uniqueMobile();
        $rows = [
            $this->validRow('آوا', $this->uniqueNationalId(), $firstMobile),
            $this->validRow('رها', $this->uniqueNationalId(), $this->uniqueMobile()),
        ];
        $preview = $this->importer->preview($this->csvFor($rows), $this->secretaryId);
        App::patientService()->create([
            'first_name' => 'تداخل',
            'last_name' => 'هم‌زمان',
            'mobile' => $firstMobile,
        ], $this->secretaryId);

        $report = $this->importer->commit($preview['token'], $this->secretaryId);

        self::assertNotNull($report);
        self::assertSame(1, $report['created_count']);
        self::assertSame(1, $report['rejected_count']);
        self::assertSame(1, $report['duplicate_count']);
        self::assertStringContainsString('شماره تماس', $report['rows'][0]['reason']);
        self::assertSame('created', $report['rows'][1]['status']);
    }

    public function testMiddleServiceRefusalDoesNotPreventFirstAndThirdRows(): void
    {
        $rows = [
            $this->validRow('آوا', $this->uniqueNationalId(), $this->uniqueMobile()),
            $this->validRow('رها', $this->uniqueNationalId(), $this->uniqueMobile()),
            $this->validRow('مانی', $this->uniqueNationalId(), $this->uniqueMobile()),
        ];
        $preview = $this->importer->preview($this->csvFor($rows), $this->secretaryId);
        App::patientService()->create([
            'first_name' => 'تداخل',
            'last_name' => 'هم‌زمان',
            'mobile' => $rows[1]['mobile'],
        ], $this->secretaryId);
        $beforeCommit = $this->patientCount();

        $report = $this->importer->commit($preview['token'], $this->secretaryId);

        self::assertNotNull($report);
        self::assertSame(2, $report['created_count']);
        self::assertSame(1, $report['rejected_count']);
        self::assertSame(1, $report['duplicate_count']);
        self::assertSame(['created', 'rejected', 'created'], array_column($report['rows'], 'status'));
        self::assertSame($beforeCommit + 2, $this->patientCount());
        self::assertNotNull($this->repository->findByMobile(1, $rows[0]['mobile']));
        self::assertNotNull($this->repository->findByMobile(1, $rows[2]['mobile']));
        self::assertStringContainsString('شماره تماس', $report['rows'][1]['reason']);
    }

    public function testTokenIsBoundToUserAndSingleUse(): void
    {
        $row = $this->validRow('نمونه', $this->uniqueNationalId(), $this->uniqueMobile());
        $preview = $this->importer->preview($this->csvFor([$row]), $this->secretaryId);
        $otherSecretary = $this->makeUser(RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($otherSecretary, 1, RolesAndCapabilities::ROLE_SECRETARY);
        $before = $this->patientCount();

        self::assertNull($this->importer->commit($preview['token'], $otherSecretary));
        self::assertSame($before, $this->patientCount());
        $report = $this->importer->commit($preview['token'], $this->secretaryId);
        self::assertNotNull($report);
        self::assertSame(1, $report['created_count']);
        self::assertNull($this->importer->commit($preview['token'], $this->secretaryId));
        self::assertSame($before + 1, $this->patientCount());
    }

    public function testConsumedCommitTokenShowsConsumedOrExpiredNotice(): void
    {
        $row = $this->validRow('ثبت‌شده', $this->uniqueNationalId(), $this->uniqueMobile());
        $preview = $this->importer->preview($this->csvFor([$row]), $this->secretaryId);
        $firstReport = $this->importer->commit($preview['token'], $this->secretaryId);
        self::assertNotNull($firstReport);
        self::assertSame(1, $firstReport['created_count']);
        $count_after_first_commit = $this->patientCount();

        $oldPost = $_POST;
        $oldRequest = $_REQUEST;
        $buffer_level = ob_get_level();
        $_POST = [
            '_wpnonce' => wp_create_nonce(PatientCsvImportPage::COMMIT_NONCE_ACTION),
            'token' => $preview['token'],
        ];
        $_REQUEST = $_POST;
        ob_start();
        try {
            PatientCsvImportPage::handle_commit();
            $html = (string) ob_get_clean();
        } finally {
            $_POST = $oldPost;
            $_REQUEST = $oldRequest;
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
        }

        self::assertStringContainsString(
            'این درون‌ریزی قبلاً انجام یا منقضی شده است.',
            $html
        );
        self::assertSame($count_after_first_commit, $this->patientCount());
    }

    public function testCancelDeletesStageAndExpiredCommitIsRefused(): void
    {
        $row = $this->validRow('لغو', $this->uniqueNationalId(), $this->uniqueMobile());
        $preview = $this->importer->preview($this->csvFor([$row]), $this->secretaryId);
        self::assertTrue($this->importer->cancel($preview['token'], $this->secretaryId));
        self::assertNull($this->store->pending($this->secretaryId, 1));

        $payload = [
            'preview_rows' => [],
            'ready_rows' => [],
            'initial_rejections' => [],
            'counts' => ['total' => 0, 'ok' => 0, 'rejected' => 0, 'duplicates' => 0],
            'ignored_headers' => [],
            'demo_warning' => '',
        ];
        $expiredToken = bin2hex(random_bytes(32));
        $this->store->save($this->secretaryId, 1, $expiredToken, $payload, time() - 10);
        self::assertNull($this->importer->commit($expiredToken, $this->secretaryId));
        self::assertNull($this->store->pending($this->secretaryId, 1));

        $cleanupToken = bin2hex(random_bytes(32));
        $this->store->save($this->secretaryId, 1, $cleanupToken, $payload, time() - 10);
        self::assertGreaterThanOrEqual(1, $this->importer->cleanup_expired());
        self::assertNull($this->store->pending($this->secretaryId, 1));
    }

    public function testPatientCreateCapabilityGuardsPreviewAndCommit(): void
    {
        $row = $this->validRow('مجوز', $this->uniqueNationalId(), $this->uniqueMobile());
        $preview = $this->importer->preview($this->csvFor([$row]), $this->secretaryId);
        $without_create = $this->makeUser('subscriber');
        self::assertFalse(user_can($without_create, RolesAndCapabilities::PATIENT_CREATE));
        foreach ([
            fn () => $this->importer->preview('', $without_create),
            fn () => $this->importer->commit($preview['token'], $without_create),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('A user without patient-create access must be refused.');
            } catch (BookingException $exception) {
                self::assertSame('CLINIC_PERMISSION_DENIED', $exception->errorCode);
            }
        }
        self::assertNotNull($this->store->pending($this->secretaryId, 1));
    }

    public function testAdminHandlersRequireCapabilityAndNonce(): void
    {
        $row = $this->validRow('کنترل', $this->uniqueNationalId(), $this->uniqueMobile());
        $preview = $this->importer->preview($this->csvFor([$row]), $this->secretaryId);
        $before = $this->patientCount();
        $oldPost = $_POST;
        $oldRequest = $_REQUEST;
        $oldFiles = $_FILES;

        try {
            $withoutCreate = $this->makeUser('subscriber');
            wp_set_current_user($withoutCreate);
            $_POST = ['action' => PatientCsvImportPage::PREVIEW_NONCE_ACTION];
            $_REQUEST = $_POST;
            $_FILES = [];
            self::assertNotNull($this->captureWpDie(static fn () => PatientCsvImportPage::handle_preview()));

            $_POST = ['action' => PatientCsvImportPage::COMMIT_NONCE_ACTION, 'token' => $preview['token']];
            $_REQUEST = $_POST;
            self::assertNotNull($this->captureWpDie(static fn () => PatientCsvImportPage::handle_commit()));
            self::assertSame($before, $this->patientCount());

            wp_set_current_user($this->secretaryId);
            $_POST = ['action' => PatientCsvImportPage::PREVIEW_NONCE_ACTION];
            $_REQUEST = $_POST;
            self::assertNotNull($this->captureWpDie(static fn () => PatientCsvImportPage::handle_preview()));

            $_POST = ['action' => PatientCsvImportPage::COMMIT_NONCE_ACTION, 'token' => $preview['token']];
            $_REQUEST = $_POST;
            self::assertNotNull($this->captureWpDie(static fn () => PatientCsvImportPage::handle_commit()));
            self::assertNotNull($this->store->pending($this->secretaryId, 1));
            self::assertSame($before, $this->patientCount());
        } finally {
            $_POST = $oldPost;
            $_REQUEST = $oldRequest;
            $_FILES = $oldFiles;
        }
    }

    public function testMenuUsesPatientCreateCapability(): void
    {
        $oldSubmenu = $GLOBALS['submenu'] ?? null;
        try {
            wp_set_current_user($this->secretaryId);
            $GLOBALS['submenu'] = [];
            PatientCsvImportPage::menu();
            $row = null;
            foreach ($GLOBALS['submenu'][CpmsAdminMenu::parent_slug()] ?? [] as $candidate) {
                if (is_array($candidate) && ($candidate[2] ?? '') === PatientCsvImportPage::PAGE_SLUG) {
                    $row = $candidate;
                    break;
                }
            }
            self::assertNotNull($row);
            self::assertSame(RolesAndCapabilities::PATIENT_CREATE, $row[1]);
            self::assertSame(
                RolesAndCapabilities::PATIENT_CREATE,
                CpmsAdminMenu::PAGES[PatientCsvImportPage::PAGE_SLUG][2]
            );
            self::assertContains(PatientCsvImportPage::PAGE_SLUG, CpmsAdminMenu::visible_slugs());
        } finally {
            if ($oldSubmenu === null) {
                unset($GLOBALS['submenu']);
            } else {
                $GLOBALS['submenu'] = $oldSubmenu;
            }
        }
    }

    public function testScopeMissingShowsPersianNoticeWithoutCreatingPatients(): void
    {
        $otherClinic = $this->createClinic();
        $before = $this->patientCount();
        App::resetScope();
        $buffer_level = ob_get_level();
        ob_start();
        try {
            PatientCsvImportPage::render();
            $html = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $buffer_level) {
                ob_end_clean();
            }
            App::db()->query(
                'DELETE FROM ' . App::db()->table('cpms_clinics') . ' WHERE id = %d',
                [$otherClinic]
            );
            App::resetScope();
        }

        self::assertStringContainsString('مدیر سامانه باید یک مطب را انتخاب کند', $html);
        self::assertStringContainsString('تا آن زمان امکان اجرا نیست', $html);
        self::assertStringContainsString('CSV UTF-8', $html);
        self::assertStringContainsString('جداکنندهٔ ویرگول یا نقطه‌ویرگول پذیرفته می‌شود', $html);
        self::assertStringContainsString('ردیف نخست عنوان ستون‌هاست', $html);
        self::assertStringContainsString('پروندهٔ نمونهٔ CSV', $html);
        self::assertStringContainsString(PersianDigits::format_int(PatientCsvParser::MAX_BYTES), $html);
        self::assertStringContainsString(PersianDigits::format_int(PatientCsvParser::MAX_ROWS), $html);
        self::assertSame($before, $this->patientCount());
    }

    public function testDemoCapWarningAndPerRowRefusal(): void
    {
        $db = App::db();
        $db->query('DELETE FROM ' . $db->table('cpms_license_state'));
        $db->update('cpms_license_install', [
            'activation_window_started_at' => $db->nowUtcSql(),
            'activation_window_type' => 'fresh',
        ], ['id' => 1]);
        $limits = new DemoLimits($db);
        self::assertTrue($limits->isDemo());
        $currentCount = $this->patientCount();
        self::assertLessThanOrEqual(DemoLimits::PATIENT_CAP - 1, $currentCount);
        while ($this->patientCount() < DemoLimits::PATIENT_CAP - 1) {
            App::patientService()->create([
                'first_name' => 'آزمایش',
                'last_name' => 'ظرفیت',
                'mobile' => $this->uniqueMobile(),
            ], $this->secretaryId);
        }

        $rows = [
            $this->validRow('ردیف نخست', $this->uniqueNationalId(), $this->uniqueMobile()),
            $this->validRow('ردیف دوم', $this->uniqueNationalId(), $this->uniqueMobile()),
        ];
        $preview = $this->importer->preview($this->csvFor($rows), $this->secretaryId);
        self::assertNotSame('', $preview['demo_warning']);
        $cap_text = PersianDigits::format_int(DemoLimits::PATIENT_CAP);
        $remaining_capacity = max(0, DemoLimits::PATIENT_CAP - $this->patientCount());
        $remaining_phrase = 'ظرفیت باقی‌مانده ' . PersianDigits::format_int($remaining_capacity) . ' نفر است';
        self::assertStringContainsString($cap_text, $preview['demo_warning']);
        self::assertStringContainsString($remaining_phrase, $preview['demo_warning']);
        ob_start();
        PatientCsvImportPage::render_preview_result($preview);
        $previewHtml = (string) ob_get_clean();
        self::assertStringContainsString($cap_text, $previewHtml);
        self::assertStringContainsString($remaining_phrase, $previewHtml);

        $report = $this->importer->commit($preview['token'], $this->secretaryId);
        self::assertNotNull($report);
        self::assertSame(1, $report['created_count']);
        self::assertSame(1, $report['demo_cap_count']);
        self::assertSame(1, $report['rejected_count']);
        self::assertStringContainsString('سقف نسخهٔ نمایشی', $report['rows'][1]['reason']);
    }

    public function testPostCommitReportTransientIsBoundToClinic(): void
    {
        $clinicOneKey = 'cpms_patient_csv_report_' . $this->secretaryId . '_1';
        $report = [
            'created_count' => 1,
            'rejected_count' => 0,
            'duplicate_count' => 0,
            'demo_cap_count' => 0,
            'rows' => [
                [
                    'row_number' => 2,
                    'name' => 'Clinic one report marker',
                    'status' => 'created',
                    'reason' => 'ثبت شد.',
                ],
            ],
        ];
        set_transient($clinicOneKey, $report, 120);
        $buffer_level = ob_get_level();

        try {
            \ClinicCore\Application\Scope\ScopeContext::set(ClinicScope::forClinic(2));
            ob_start();
            try {
                PatientCsvImportPage::render();
                $clinicTwoHtml = (string) ob_get_clean();
            } finally {
                while (ob_get_level() > $buffer_level) {
                    ob_end_clean();
                }
            }
            self::assertStringNotContainsString('Clinic one report marker', $clinicTwoHtml);
            self::assertStringNotContainsString('گزارش نهایی درون‌ریزی بیماران', $clinicTwoHtml);
            self::assertSame($report, get_transient($clinicOneKey));

            \ClinicCore\Application\Scope\ScopeContext::set(ClinicScope::forClinic(1));
            ob_start();
            try {
                PatientCsvImportPage::render();
                $clinicOneHtml = (string) ob_get_clean();
            } finally {
                while (ob_get_level() > $buffer_level) {
                    ob_end_clean();
                }
            }
            self::assertStringContainsString('Clinic one report marker', $clinicOneHtml);
            self::assertFalse(get_transient($clinicOneKey));
        } finally {
            delete_transient($clinicOneKey);
            App::resetScope();
            \ClinicCore\Application\Scope\ScopeContext::set(ClinicScope::forClinic(1));
        }
    }

    public function testPreviewAndFinalReportEscapeSubmittedName(): void
    {
        $row = $this->validRow('<script>alert(1)</script>', $this->uniqueNationalId(), $this->uniqueMobile());
        $preview = $this->importer->preview($this->csvFor([$row]), $this->secretaryId);

        ob_start();
        PatientCsvImportPage::render_preview_result($preview);
        $previewHtml = (string) ob_get_clean();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $previewHtml);
        self::assertStringNotContainsString('<script>', $previewHtml);

        $report = $this->importer->commit($preview['token'], $this->secretaryId);
        self::assertNotNull($report);
        ob_start();
        PatientCsvImportPage::render_commit_report($report);
        $reportHtml = (string) ob_get_clean();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $reportHtml);
        self::assertStringNotContainsString('<script>', $reportHtml);
    }

    private function makeUser(string $role): int
    {
        $login = 'csv_' . bin2hex(random_bytes(6));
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

    /** @return array{first_name:string,last_name:string,national_id:string,mobile:string} */
    private function validRow(string $first_name, string $national_id, string $mobile): array
    {
        return [
            'first_name' => $first_name,
            'last_name' => 'نمونه',
            'national_id' => $national_id,
            'mobile' => $mobile,
        ];
    }

    /** @param list<array{first_name:string,last_name:string,national_id:string,mobile:string}> $rows */
    private function csvFor(array $rows): string
    {
        $lines = ['first_name,last_name,national_id,mobile'];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map([$this, 'csvCell'], [
                $row['first_name'],
                $row['last_name'],
                $row['national_id'],
                $row['mobile'],
            ]));
        }

        return implode("\r\n", $lines) . "\r\n";
    }

    private function csvCell(string $value): string
    {
        if (strpbrk($value, ",\"\r\n") === false) {
            return $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    private function uniqueNationalId(): string
    {
        for ($attempt = 0; $attempt < 1000; ++$attempt) {
            $firstNine = sprintf('%09d', $this->nationalIdCounter++);
            $sum = 0;
            for ($index = 0; $index < 9; ++$index) {
                $sum += (int) $firstNine[$index] * (10 - $index);
            }
            $remainder = $sum % 11;
            $checkDigit = $remainder < 2 ? $remainder : 11 - $remainder;
            $candidate = $firstNine . $checkDigit;
            if (NationalIdValidator::isValid($candidate)
                && $this->repository->find_by_national_id(1, $candidate) === null
            ) {
                return $candidate;
            }
        }

        throw new AssertionFailedError('A free valid national ID fixture was not found.');
    }

    private function uniqueMobile(): string
    {
        for ($attempt = 0; $attempt < 1000; ++$attempt) {
            $candidate = sprintf('0912987%04d', $this->mobileCounter++);
            if ($this->repository->findByMobile(1, $candidate) === null) {
                return $candidate;
            }
        }

        throw new AssertionFailedError('A free mobile fixture was not found.');
    }

    private function patientCount(): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_patients'));
    }

    private function createClinic(): int
    {
        $db = App::db();
        $organizationId = (int) $db->fetchValue(
            'SELECT organization_id FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d',
            [1]
        );
        self::assertGreaterThan(0, $organizationId);
        $ok = $db->insert('cpms_clinics', [
            'organization_id' => $organizationId,
            'name' => 'CSV scope fixture',
            'slug' => 'csv-scope-' . bin2hex(random_bytes(6)),
            'timezone' => 'UTC',
            'created_at' => $db->nowUtcSql(),
            'updated_at' => $db->nowUtcSql(),
        ]);
        self::assertTrue($ok);

        return $db->wpdb_last_insert_id();
    }

    /** @return array{message:string,title:string,args:array<string,mixed>}|null */
    private function captureWpDie(callable $callback): ?array
    {
        $captured = [];
        $handler = static function () use (&$captured): callable {
            return static function ($message, $title = '', $args = []) use (&$captured): void {
                $captured[] = [
                    'message' => is_string($message) ? $message : '',
                    'title' => is_string($title) ? $title : '',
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
