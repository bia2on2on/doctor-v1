<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseDecision;
use ClinicCore\Domain\Licensing\LicenseGate;
use ClinicCore\Domain\Licensing\LicenseState;
use ClinicCore\Tests\Integration\Fixtures\RefusalPageAssert;
use WP_UnitTestCase;

/**
 * «ویرایش بیمار» روی صفحهٔ «بیماران» — قرارداد ورودی، امنیت و پیام‌ها.
 *
 *  - موفقیت: فقط فیلدهای مجازِ همان PatientService::update تغییر می‌کنند؛
 *    موبایل (که در STAFF_EDITABLE نیست) دست‌نخورده می‌ماند.
 *  - ردِ نقش بدون PATIENT_UPDATE، نبود nonce، و بیمارِ کلینیک دیگر.
 *  - خطای اعتبارسنجی: پیام خطا + حفظ مقدارهای تایپ‌شده در فرم.
 *  - تکرار کد ملی در همان کلینیک؛ سرکوب مجوز؛ خروجی escape‌شده.
 *  - پزشک (همان‌طور که PATIENT_UPDATE دارد) لینک و فرم را می‌بیند.
 */
final class PatientAdminEditTest extends WP_UnitTestCase
{
    /** Heading of the patient-record refusal (RefusalNotice 'patient_page_refused'). */
    private const PATIENTS_REFUSAL_TITLE = 'شما به پروندهٔ بیماران دسترسی ندارید';

    /** Heading of the missing-record refusal (RefusalNotice 'no_patient_found'). */
    private const NOT_FOUND_TITLE = 'بیمار پیدا نشد';

    private int $secretaryId = 0;

    private int $doctorId = 0;

    private int $accountantId = 0;

    private int $foreignClinicId = 0;

    private int $foreignPatientId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();
        // نقش‌ها همیشه قبل از ساختِ کاربرانِ آزمون باید روی‌هم‌گذاری شوند (bootstrap معمولاً این کار را می‌کند).
        RolesAndCapabilities::register();

        $this->secretaryId = $this->makeUser( RolesAndCapabilities::ROLE_SECRETARY );
        cpms_test_seed_membership( $this->secretaryId, 1, 'cpms_secretary' );
        $this->grantCapabilityToRole( RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::PATIENT_UPDATE );

        $this->doctorId = $this->makeUser( RolesAndCapabilities::ROLE_DOCTOR );
        cpms_test_seed_membership( $this->doctorId, 1, 'cpms_doctor' );
        $this->grantCapabilityToRole( RolesAndCapabilities::ROLE_DOCTOR, RolesAndCapabilities::PATIENT_UPDATE );

        $this->accountantId = $this->makeUser( RolesAndCapabilities::ROLE_ACCOUNTANT );
        cpms_test_seed_membership( $this->accountantId, 1, 'cpms_accountant' );
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $_REQUEST = [];
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        wp_set_current_user( 0 );
        ScopeContext::clear();
        App::resetScope();
        \ClinicCore\Settings\Settings::flushCache();

        global $wpdb;
        if ( $this->foreignPatientId > 0 ) {
            $wpdb->delete( $wpdb->prefix . 'cpms_patients', [ 'id' => $this->foreignPatientId ] );
        }
        if ( $this->foreignClinicId > 0 ) {
            $wpdb->delete( $wpdb->prefix . 'cpms_clinics', [ 'id' => $this->foreignClinicId ] );
        }

        // هرگز اجازه نمی‌دهیم gateِ موقت در حافظهٔ کلاس App به تست‌های بعدی جا بماند.
        $this->unbindLicenseGate();

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    //  موفقیت
    // ------------------------------------------------------------------

    public function testUpdateSavesAllowedFieldsAndAudits(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $id,
            'first_name' => 'کاوه',
            'last_name' => 'نو',
            'national_id' => '0499370899',
            'birth_date' => '1990-05-05',
            'gender' => 'female',
            'address' => 'تهران، خیابان ولیعصر',
            'phone' => '021-5555',
            'emergency_contact_name' => 'مریم',
            'emergency_contact_phone' => '09120000999',
            'blood_group' => 'A+',
            'medication_allergies' => 'بینسازی',
            'other_allergies' => '',
            'chronic_conditions' => '',
            'current_medications' => '',
            'medical_history' => 'سابقهٔ اتناق',
            'surgery_history' => '',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'], 'the handler accepts a valid secretary update' );
        $this->assertStringContainsString( 'page=cpms-patients', $result['redirect'] );
        $this->assertStringContainsString( 'patient_id=' . $id, $result['redirect'] );

        $notice = get_transient( 'cpms_patient_update_notice_' . $this->secretaryId );
        $this->assertIsString( $notice );
        $this->assertStringNotContainsString( 'خطا', $notice );

        $row = $this->readPatient( $id );
        $this->assertSame( 'کاوه', $row['first_name'] );
        $this->assertSame( 'نو', $row['last_name'] );
        $this->assertSame( '1990-05-05', $row['birth_date'] );
        $this->assertSame( 'female', $row['gender'] );
        $this->assertSame( 'تهران، خیابان ولیعصر', $row['address'] );
        $this->assertSame( '021-5555', $row['phone'] );
        $this->assertSame( 'مریم', $row['emergency_contact_name'] );
        $this->assertSame( '09120000999', $row['emergency_contact_phone'] );
        $this->assertSame( 'A+', $row['blood_group'] );
        $this->assertSame( [ 'بینسازی' ], $row['medication_allergies'] );
        $this->assertNull( $row['other_allergies'] );
        $this->assertSame( 'سابقهٔ اتناق', $row['medical_history'] );
        $this->assertNull( $row['surgery_history'] );
        // موبایل در STAFF_EDITABLE نیست؛ باید همان مقدار قبلی بماند.
        $this->assertSame( '09120000111', $row['mobile'] );
        $this->assertSame( 'active', $row['status'] );

        global $wpdb;
        $audited = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE action = %s AND resource_id = %d',
                'PATIENT_UPDATED',
                $id
            ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        $this->assertGreaterThanOrEqual( 1, $audited, 'the update writes its PATIENT_UPDATED audit row' );
    }

    // ------------------------------------------------------------------
    //  رد دسترسی / امنیت
    // ------------------------------------------------------------------

    public function testForbiddenRoleRefused(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->accountantId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $id,
            'first_name' => 'هک',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertTrue( $result['died'] );
        $this->assertSame( 403, $result['code'] );
        RefusalPageAssert::is_explanatory_refusal( $result['message'], self::PATIENTS_REFUSAL_TITLE, 'forbidden role' );
        $this->assertSame( 'کاوه', $this->readPatient( $id )['first_name'] );
    }

    public function testMissingNonceRefused(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            'patient_id' => $id,
            'first_name' => 'هک',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertTrue( $result['died'], 'a missing nonce refuses the request' );
        $this->assertSame( 'کاوه', $this->readPatient( $id )['first_name'], 'the record is untouched' );
    }

    public function testForeignClinicPatientRefused(): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $this->foreignClinicId = 61001;
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (id, organization_id, name, slug, timezone, created_at, updated_at)
                 VALUES (%d, 1, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->foreignClinicId,
                'بیمار خارجی',
                'edit-foreign-' . bin2hex( random_bytes( 2 ) ),
                'Asia/Tehran',
                $now,
                $now
            )
        );
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
                 VALUES (%d, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->foreignClinicId,
                'MR-FOREIGN-' . bin2hex( random_bytes( 3 ) ),
                'بیمار',
                'خارجی',
                '09120000888',
                $now,
                $now
            )
        );
        $this->foreignPatientId = (int) $wpdb->insert_id;
        self::assertGreaterThan( 0, $this->foreignPatientId );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $this->foreignPatientId,
            'first_name' => 'هک',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertTrue( $result['died'] );
        $this->assertSame( 404, $result['code'], 'a foreign-clinic patient uses the repo 404 convention' );
        RefusalPageAssert::is_explanatory_refusal( $result['message'], self::NOT_FOUND_TITLE, 'foreign-clinic patient' );

        $name = (string) $wpdb->get_var(
            $wpdb->prepare( 'SELECT first_name FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $this->foreignPatientId )
        );
        $this->assertSame( 'بیمار', $name );
    }

    // ------------------------------------------------------------------
    //  اعتبارسنجی و draft
    // ------------------------------------------------------------------

    public function testValidationErrorKeepsTypedValues(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $id,
            'first_name' => '',
            'last_name' => 'نو',
            'national_id' => '',
            'birth_date' => '',
            'gender' => '',
            'address' => '',
            'phone' => '',
            'emergency_contact_name' => '',
            'emergency_contact_phone' => '',
            'blood_group' => '',
            'medication_allergies' => '',
            'other_allergies' => '',
            'chronic_conditions' => '',
            'current_medications' => '',
            'medical_history' => '',
            'surgery_history' => '',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_update_notice_' . $this->secretaryId );
        $this->assertIsString( $notice );
        $this->assertStringContainsString( 'خطا', $notice );
        $this->assertStringContainsString( 'نام', $notice );

        $_GET = [ 'patient_id' => $id ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            PatientAdminPage::render();
        } finally {
            $html = (string) ob_get_clean();
        }

        $this->assertStringContainsString( 'notice-error', $html );
        $this->assertStringContainsString( 'id="cpms_pe_last_name"', $html );
        $this->assertStringContainsString( 'value="' . esc_attr( 'نو' ) . '"', $html );
        $this->assertStringNotContainsString( 'value="' . esc_attr( 'کاوه' ) . '"', $html );
        $this->assertSame( 'کاوه', $this->readPatient( $id )['first_name'] );
    }

    public function testDuplicateNationalIdRefused(): void
    {
        $this->seedPatient( 'کاوه', 'اول', '09120000111', '0499370899' );
        $second = $this->seedPatient( 'سارا', 'دو', '09120000222' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $second,
            'first_name' => 'سارا',
            'national_id' => '0499370899',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_update_notice_' . $this->secretaryId );
        $this->assertIsString( $notice );
        $this->assertStringContainsString( 'خطا', $notice );
        $this->assertStringContainsString( 'کد ملی', $notice );

        global $wpdb;
        $stored = (string) $wpdb->get_var(
            $wpdb->prepare( 'SELECT national_id FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $second )
        );
        $this->assertSame( '', $stored, 'a duplicate national id is refused instead of overwritten' );

        $audited = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE action = %s AND resource_id = %d',
                'PATIENT_UPDATED',
                $second
            ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        $this->assertSame( 0, $audited, 'the duplicate check runs before the write or the audit row' );
    }

    // ------------------------------------------------------------------
    //  مجوز سامانه
    // ------------------------------------------------------------------

    public function testLicenceBlockedShownAsError(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $id,
            'first_name' => 'تغییر',
        ];

        $this->bindDenyingLicenseGate();
        try {
            $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

            $this->assertFalse( $result['died'] );
            $notice = get_transient( 'cpms_patient_update_notice_' . $this->secretaryId );
            $this->assertIsString( $notice );
            $this->assertStringContainsString( 'خطا', $notice );
            $this->assertStringNotContainsString( 'به‌روزرسانی شد', $notice );
            $this->assertSame( 'کاوه', $this->readPatient( $id )['first_name'] );

            $_GET = [ 'patient_id' => $id ];
            $_SERVER['REQUEST_METHOD'] = 'GET';
            ob_start();
            try {
                PatientAdminPage::render();
            } finally {
                $html = (string) ob_get_clean();
            }
            $this->assertStringContainsString( 'notice-error', $html );
        } finally {
            $this->unbindLicenseGate();
        }
    }

    // ------------------------------------------------------------------
    //  خروجی
    // ------------------------------------------------------------------

    public function testNameMarkupIsEscapedInEditForm(): void
    {
        $id = $this->seedPatient( '<script>alert(1)</script>', 'آزمایش', '09120000333' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_GET = [ 'patient_id' => $id ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            PatientAdminPage::render();
        } finally {
            $html = (string) ob_get_clean();
        }

        $this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
        $this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
    }

    // ------------------------------------------------------------------
    //  نقش پزشک
    // ------------------------------------------------------------------

    public function testDoctorSeesEditLinkAndCanSave(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->doctorId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_search' ),
            'q' => 'کاوه',
        ];
        ob_start();
        try {
            PatientAdminPage::render();
        } finally {
            $html = (string) ob_get_clean();
        }

        $this->assertStringContainsString( 'ویرایش', $html );
        $this->assertStringContainsString( 'patient_id=' . $id, $html );

        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $id,
            'first_name' => 'کاوه',
            'last_name' => 'ویرایش‌شده',
        ];
        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'] );
        $this->assertSame( 'ویرایش‌شده', $this->readPatient( $id )['last_name'] );
    }

    // ------------------------------------------------------------------
    //  قرارداد ویرایش: فیلدهای بالینی، کد ملی، پاک‌کردن مقدار
    // ------------------------------------------------------------------

    /** فیلد بالینی «یک مورد در هر خط» است؛ واژهٔ فارسی نباید رد شود. */
    public function testClinicalListFieldAcceptsOneItemPerLine(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce'              => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id'            => $id,
            'first_name'            => 'کاوه',
            'medication_allergies'  => "  پنی‌سیلین  \n\n آسپرین \n",
            'current_medications'   => 'استامینوفن',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_update_notice_' . $this->secretaryId );
        $this->assertIsString( $notice );
        $this->assertStringNotContainsString( 'خطا', $notice, 'a plain Persian word is accepted, not refused' );

        $row = $this->readPatient( $id );
        $this->assertSame( [ 'پنی‌سیلین', 'آسپرین' ], $row['medication_allergies'] );
        $this->assertSame( [ 'استامینوفن' ], $row['current_medications'] );
    }

    /** شکلِ ذخیره‌شده با همین صفحه باید دقیقاً همان چیزی باشد که مسیر سرویس/رست می‌نویسد. */
    public function testClinicalListStoredShapeMatchesTheServiceWrite(): void
    {
        $id    = $this->seedPatient( 'کاوه', 'اول', '09120000111' );
        $other = $this->seedPatient( 'سارا', 'دو', '09120000222' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );

        $_POST = [
            '_wpnonce'             => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id'           => $id,
            'first_name'           => 'کاوه',
            'medication_allergies' => 'آسپرین',
        ];
        $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        // همان شکل ورودیِ مسیر سرویس (آرایهٔ رشته‌ها) — دقیقاً همان چیزی که رست از body می‌فرستد.
        App::patientService()->update( $other, [ 'medication_allergies' => [ 'آسپرین' ] ], $this->secretaryId );

        global $wpdb;
        $page_raw    = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT medication_allergies FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $id ) );
        $service_raw = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT medication_allergies FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $other ) );

        $this->assertSame( $service_raw, $page_raw, 'the page writes exactly the shape the service/REST writes' );
    }

    /** کد ملیِ ثبت‌شده چاپ نمی‌شود؛ فقط وجودش با یک راهنمای فارسی اعلام می‌شود. */
    public function testStoredNationalIdIsNotPrintedButItsPresenceIsHinted(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111', '1234567891' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_GET                      = [ 'patient_id' => $id ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            PatientAdminPage::render();
        } finally {
            $html = (string) ob_get_clean();
        }

        $this->assertStringContainsString( 'id="cpms_pe_national_id"', $html );
        $this->assertMatchesRegularExpression( '~id="cpms_pe_national_id"[^>]*value=""~', $html, 'the box is printed without the stored national id' );
        $this->assertStringContainsString( 'کد ملی ثبت شده', $html, 'the page tells the user a national id is already stored' );
        $this->assertStringNotContainsString( '1234567891', $html, 'the digits themselves do not appear in the page' );
    }

    /** کد ملیِ تایپ‌شده هرگز نباید در wp_options (draft) بنشیند. */
    public function testRefusedSubmitNeverWritesTypedNationalIdToOptions(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce'    => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id'  => $id,
            'first_name'  => '',
            'national_id' => '1234567891',
            'phone'       => '09120000001',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_update_notice_' . $this->secretaryId );
        $this->assertIsString( $notice );
        $this->assertStringContainsString( 'خطا', $notice );

        global $wpdb;
        $like  = '%' . $wpdb->esc_like( '1234567891' ) . '%';
        $count = (int) $wpdb->get_var(
            $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $wpdb->options . ' WHERE option_value LIKE %s', $like ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        $this->assertSame( 0, $count, 'the typed national id does not reach wp_options' );

        $_POST                     = [];
        $_GET                      = [ 'patient_id' => $id ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            PatientAdminPage::render();
        } finally {
            $html = (string) ob_get_clean();
        }
        $this->assertStringNotContainsString( '1234567891', $html, 'after a refused submit the box is blank again' );
        $this->assertSame( '', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT national_id FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $id ) ) );
    }

    /** کد ملیِ خالی = «دست نزن»؛ مقدار و اتصال‌های بیمار دست‌نخورده می‌مانند. */
    public function testBlankNationalIdKeepsTheStoredValue(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111', '1234567891' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce'    => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id'  => $id,
            'first_name'  => 'کاوه',
            'national_id' => '',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_update_notice_' . $this->secretaryId );
        $this->assertIsString( $notice );
        $this->assertStringNotContainsString( 'خطا', $notice );

        global $wpdb;
        $stored = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT national_id FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $id ) );
        $this->assertSame( '1234567891', $stored, 'an empty national id box keeps the stored value' );
    }

    /** پاک‌کردن فیلد اختیاری با ارسال مقدار خالی باید واقعاً ذخیره شود (NULL). */
    public function testClearingOptionalFieldsStoresNull(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        App::patientService()->update(
            $id,
            [
                'phone'                   => '021-5555',
                'emergency_contact_phone' => '09120000999',
                'address'                 => 'تهران، ولیعصر',
                'medical_history'         => 'سابقهٔ تپش قلب',
                'medication_allergies'    => [ 'آسپرین' ],
            ],
            $this->secretaryId
        );

        $before = $this->readPatient( $id );
        $this->assertSame( '021-5555', $before['phone'], 'precondition: the fields start filled' );
        $this->assertSame( [ 'آسپرین' ], $before['medication_allergies'] );

        $_POST = [
            '_wpnonce'                => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id'              => $id,
            'first_name'              => 'کاوه',
            'phone'                   => '',
            'emergency_contact_phone' => '',
            'address'                 => '',
            'medical_history'         => '',
            'medication_allergies'    => '',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_update_notice_' . $this->secretaryId );
        $this->assertIsString( $notice );
        $this->assertStringNotContainsString( 'خطا', $notice );

        $row = $this->readPatient( $id );
        $this->assertNull( $row['phone'], 'an emptied phone is cleared, not silently kept' );
        $this->assertNull( $row['emergency_contact_phone'] );
        $this->assertNull( $row['address'] );
        $this->assertNull( $row['medical_history'] );
        $this->assertNull( $row['medication_allergies'] );
        $this->assertSame( 'کاوه', $row['first_name'], 'untouched fields keep their value' );
        $this->assertSame( '09120000111', $row['mobile'], 'mobile stays untouchable' );
    }

    /** POST ساختگی: status/mobile/clinic_id هرگز از این فرم قابل تغییر نیستند. */
    public function testCraftedPostCannotReachStatusMobileOrClinic(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            '_wpnonce'   => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $id,
            'first_name' => 'کاوه',
            'status'     => 'archived',
            'mobile'     => '09129999999',
            'clinic_id'  => 999999,
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'] );
        $row = $this->readPatient( $id );
        $this->assertSame( 'active', $row['status'] );
        $this->assertSame( '09120000111', $row['mobile'] );

        global $wpdb;
        $clinic = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT clinic_id FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $id ) );
        $this->assertSame( 1, $clinic );

        $audit = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE action = %s AND resource_id = %d ORDER BY id DESC LIMIT 1',
                'PATIENT_UPDATED',
                $id
            ),
            ARRAY_A
        );
        $dump = (string) json_encode( $audit, JSON_UNESCAPED_UNICODE );
        $this->assertNotSame( '', $dump );
        $this->assertStringNotContainsString( 'archived', $dump, 'no audit row records a status change' );
        $this->assertStringNotContainsString( '09129999999', $dump, 'no audit row records a mobile change' );
    }

    /** شناسهٔ ناموجود: ۴۰۴ و هیچ نوشتنی. */
    public function testUnknownPatientIdIsRefusedAndWritesNothing(): void
    {
        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );

        global $wpdb;
        $before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_patients' );

        $_POST = [
            '_wpnonce'   => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => 987654321,
            'first_name' => 'هک',
        ];

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertTrue( $result['died'] );
        $this->assertSame( 404, $result['code'] );
        $after = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_patients' );
        $this->assertSame( $before, $after, 'an unknown patient id writes nothing' );
    }

    /** برچسب/نام/شناسهٔ فهرست جنسیت برای دسترس‌پذیری. */
    public function testGenderSelectCarriesIdNameAndLabel(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_GET                      = [ 'patient_id' => $id ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            PatientAdminPage::render();
        } finally {
            $html = (string) ob_get_clean();
        }

        $this->assertStringContainsString( '<label for="cpms_pe_gender"', $html );
        $this->assertStringContainsString( '<select id="cpms_pe_gender" name="gender"', $html );
        $this->assertStringContainsString( '<option value="female"', $html );
    }

    /** متن‌های بلند فارسی راست‌به‌چپ‌اند؛ متن فرم واژهٔ لاتین ندارد. */
    public function testProseTextareasAreRtlAndFormTextHasNoLatinWords(): void
    {
        $id = $this->seedPatient( 'کاوه', 'اول', '09120000111' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_GET                      = [ 'patient_id' => $id ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            PatientAdminPage::render();
        } finally {
            $html = (string) ob_get_clean();
        }

        foreach ( [ 'medication_allergies', 'other_allergies', 'chronic_conditions', 'current_medications', 'medical_history', 'surgery_history' ] as $field ) {
            $this->assertMatchesRegularExpression( '~<textarea id="cpms_pe_' . $field . '"[^>]*dir="rtl"~', $html, $field . ' prose is RTL' );
            $this->assertDoesNotMatchRegularExpression( '~<textarea id="cpms_pe_' . $field . '"[^>]*dir="ltr"~', $html, $field . ' is not forced LTR' );
        }
        $this->assertMatchesRegularExpression( '~id="cpms_pe_national_id"[^>]*dir="ltr"~', $html, 'the national id stays LTR' );
        $this->assertMatchesRegularExpression( '~id="cpms_pe_birth_date"[^>]*dir="ltr"~', $html );
        $this->assertMatchesRegularExpression( '~id="cpms_pe_phone"[^>]*dir="ltr"~', $html );

        $this->assertSame( 4, substr_count( $html, 'هر مورد در یک خط' ), 'each clinical list field carries the one-item-per-line hint' );
        $this->assertStringNotContainsString( 'Audit', $html, 'no Latin word in the form text' );
        $this->assertStringNotContainsString( 'API', $html );
        $this->assertStringNotContainsString( 'JSON نامعتبر', $html );
    }

    // ------------------------------------------------------------------
    //  راه‌های کمکی
    // ------------------------------------------------------------------

    private function seedPatient( string $first, string $last, string $mobile, ?string $nationalId = null ): int
    {
        $created = App::patientService()->create(
            [
                'first_name' => $first,
                'last_name' => $last,
                'mobile' => $mobile,
                'national_id' => $nationalId,
            ],
            $this->secretaryId
        );

        return (int) $created['id'];
    }

    private function readPatient( int $id ): array
    {
        return App::patientService()->get( $id );
    }

    /**
     * اجرای handler با ضبط wp_die/wp_safe_redirect به‌جای خروج از فرایند.
     *
     * @return array{died: bool, code: int, message: string, redirect: string}
     */
    private function runHandler( callable $handler ): array
    {
        $captured = [ 'died' => false, 'code' => 0, 'message' => '', 'redirect' => '' ];

        $die = static function ( $message, $title = '', $args = [] ) use ( &$captured ): void {
            $captured['died']    = true;
            $captured['code']    = is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : 0;
            $captured['message'] = is_scalar( $message ) ? (string) $message : '';
            throw new \RuntimeException( 'EDIT_DIE' );
        };
        $jump = static function ( $location ) use ( &$captured ): void {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException( 'EDIT_REDIRECT' );
        };
        $die_filter = static fn () => $die;

        add_filter( 'wp_die_handler', $die_filter );
        // wp_redirect یک filterِ عادی است (باید رشتهٔ location برگرداند)؛
        // خودِ $jump را مستقیم ثبت می‌کنیم تا همان لحظه exception پرتاب کند.
        add_filter( 'wp_redirect', $jump );

        // WordPress در wp-load خودش $_REQUEST را از $_GET و $_POST می‌سازد؛
        // تستِ مستقیمِ handler هم باید همین را شبیه‌سازی کند چون check_admin_referer از $_REQUEST می‌خواند.
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        try {
            $handler();
        } catch ( \RuntimeException $exception ) {
            if ( ! in_array( $exception->getMessage(), [ 'EDIT_DIE', 'EDIT_REDIRECT' ], true ) ) {
                throw $exception;
            }
        } finally {
            remove_filter( 'wp_die_handler', $die_filter );
            remove_filter( 'wp_redirect', $jump );
            $_REQUEST = [];
        }

        return $captured;
    }

    private function bindDenyingLicenseGate(): void
    {
        $gate = new class() implements LicenseGate {
            public function assert( string $operation, array $context = [] ): LicenseDecision
            {
                return LicenseDecision::deny( 'license:expired' );
            }

            public function state(): string
            {
                return LicenseState::EXPIRED;
            }

            public function isReadOnly(): bool
            {
                return true;
            }
        };

        $gate_property = new \ReflectionProperty( App::class, 'license_gate' );
        $gate_property->setAccessible( true );
        $gate_property->setValue( null, $gate );

        $pids_property = new \ReflectionProperty( App::class, 'singleton_pids' );
        $pids_property->setAccessible( true );
        $pids = $pids_property->getValue( null );
        $pids['licenseGate'] = getmypid();
        $pids_property->setValue( null, $pids );
    }

    private function unbindLicenseGate(): void
    {
        $gate_property = new \ReflectionProperty( App::class, 'license_gate' );
        $gate_property->setAccessible( true );
        $gate_property->setValue( null, null );

        $pids_property = new \ReflectionProperty( App::class, 'singleton_pids' );
        $pids_property->setAccessible( true );
        $pids = $pids_property->getValue( null );
        unset( $pids['licenseGate'] );
        $pids_property->setValue( null, $pids );
    }

    /**
     * تضمینِ صریحِ Capability روی خودِ نقش (نه فقط روی شیءِ کاربر) تا برای کاربرِ
     * واردشده هم قابل‌اعتبار شود — مستقل از ترتیبِ ثبتِ نقش‌ها در bootstrap.
     */
    private function grantCapabilityToRole( string $role_key, string $capability ): void
    {
        $role = get_role( $role_key );
        if ( $role !== null ) {
            $role->add_cap( $capability );
        }
    }

    private function makeUser( string $role ): int
    {
        $login = 'pe_' . $role . '_' . bin2hex( random_bytes( 3 ) );
        $user_id = (int) wp_create_user( $login, 'InitialStaffPass123', $login . '@test.local' );
        $user    = get_userdata( $user_id );
        if ( $user !== false ) {
            $user->set_role( $role );
        }
        self::assertGreaterThan( 0, $user_id );
        return $user_id;
    }
}
