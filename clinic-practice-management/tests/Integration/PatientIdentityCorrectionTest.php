<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use WP_Session_Tokens;
use ClinicCore\Tests\Integration\Fixtures\RefusalPageAssert;
use WP_UnitTestCase;

/**
 * «تصحیح شماره موبایل بیمار» — فهرست کاملِ قراردادهای R1 تا R7 به‌همراه
 * منفی‌های هر کدام:
 *  - رد برای نقش‌های بدون مجوز پیکربندی (منشی/پزشک/حسابدار)، با مرزِ سرویس
 *    و مرزِ هندلر هر دو.
 *  - بیمار مطب دیگر رد می‌شود (404) و هیچ چیزی تغییر نمی‌کند.
 *  - مقدار تکراری / خالی / هم‌رقم با قبلی رد می‌شود و Audit نوشته نمی‌شود.
 *  - Audit فقط قالب ماسک‌شدهٔ «سه‌ستاره + چهار رقم آخر» را ذخیره می‌کند.
 *  - حساب ورود متصل به شمارهٔ جدید بازکلید می‌خورد؛ نشست‌های قبلی بسته
 *    می‌شوند؛ چالش یک‌بارمصرف ماندهٔ شمارهٔ قبلی مصرف می‌شود.
 *  - بعد از تصحیح، اولین کد پیامکیِ شمارهٔ جدید از همان مسیرِ ارسال موجود
 *    بیرون می‌رود و شماره‌های قبلی ذکری ندارند.
 */
final class PatientIdentityCorrectionTest extends WP_UnitTestCase
{
    /** Heading of the patient-record refusal (RefusalNotice 'patient_page_refused'). */
    private const PATIENTS_REFUSAL_TITLE = 'شما به پروندهٔ بیماران دسترسی ندارید';

    /** Heading of the missing-record refusal (RefusalNotice 'no_patient_found'). */
    private const NOT_FOUND_TITLE = 'بیمار پیدا نشد';

    private int $secretaryId = 0;
    private int $doctorId = 0;
    private int $accountantId = 0;
    private int $managerId = 0;
    private int $foreignClinicId = 0;
    private int $foreignPatientId = 0;
    private int $foreignOrgId = 0;
    /** @var int[] */
    private array $foreignIdentityIds = [];
    private RecordingSmsProvider $recording;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        RolesAndCapabilities::register();

        $this->recording = new RecordingSmsProvider();
        App::providers()->register( $this->recording );
        App::settings()->set( 'sms.provider', RecordingSmsProvider::ID );
        App::settings()->set( 'sms.templates', [] );
        Settings::flushCache();

        $this->secretaryId = $this->makeUser( 'pic_secretary_', RolesAndCapabilities::ROLE_SECRETARY );
        cpms_test_seed_membership( $this->secretaryId, 1, 'cpms_secretary' );
        $this->grantCapabilityToRole( RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::PATIENT_UPDATE );

        $this->doctorId = $this->makeUser( 'pic_doctor_', RolesAndCapabilities::ROLE_DOCTOR );
        cpms_test_seed_membership( $this->doctorId, 1, 'cpms_doctor' );
        $this->grantCapabilityToRole( RolesAndCapabilities::ROLE_DOCTOR, RolesAndCapabilities::PATIENT_UPDATE );

        $this->accountantId = $this->makeUser( 'pic_accountant_', RolesAndCapabilities::ROLE_ACCOUNTANT );
        cpms_test_seed_membership( $this->accountantId, 1, 'cpms_accountant' );

        $this->managerId = $this->makeUser( 'pic_manager_', RolesAndCapabilities::ROLE_MANAGER );
        cpms_test_seed_membership( $this->managerId, 1, 'cpms_manager' );
    }

    protected function tearDown(): void
    {
        App::settings()->set( 'sms.provider', 'log' );
        App::settings()->set( 'sms.templates', [] );
        Settings::flushCache();

        $_POST = [];
        $_REQUEST = [];
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        wp_set_current_user( 0 );
        ScopeContext::clear();
        App::resetScope();

        global $wpdb;
        foreach ( $this->foreignIdentityIds as $identityId ) {
            $wpdb->delete( $wpdb->prefix . 'cpms_patient_identities', [ 'id' => $identityId ] );
        }
        $this->foreignIdentityIds = [];
        if ( $this->foreignOrgId > 0 ) {
            $wpdb->delete( $wpdb->prefix . 'cpms_organizations', [ 'id' => $this->foreignOrgId ] );
            $this->foreignOrgId = 0;
        }
        if ( $this->foreignPatientId > 0 ) {
            $wpdb->delete( $wpdb->prefix . 'cpms_patients', [ 'id' => $this->foreignPatientId ] );
        }
        if ( $this->foreignClinicId > 0 ) {
            $wpdb->delete( $wpdb->prefix . 'cpms_clinics', [ 'id' => $this->foreignClinicId ] );
        }

        parent::tearDown();
    }

    public function testSecretaryGetsUniform403AndNothingChanges(): void
    {
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110001' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, '09121110002' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertTrue( $result['died'] );
        self::assertSame( 403, $result['code'] );
        RefusalPageAssert::is_explanatory_refusal( $result['message'], self::PATIENTS_REFUSAL_TITLE, 'correction handler' );
        self::assertSame( '09121110001', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    public function testDoctorGetsUniform403AlthoughDoctorCanUpdatePatients(): void
    {
        $patient_id = $this->seedPatient( 'سارا', 'دو', '09121110003' );

        wp_set_current_user( $this->doctorId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, '09121110004' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertTrue( $result['died'] );
        self::assertSame( 403, $result['code'] );
        RefusalPageAssert::is_explanatory_refusal( $result['message'], self::PATIENTS_REFUSAL_TITLE, 'correction handler' );
        self::assertSame( '09121110003', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    public function testAccountantGetsUniform403(): void
    {
        $patient_id = $this->seedPatient( 'مریم', 'سه', '09121110005' );

        wp_set_current_user( $this->accountantId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, '09121110006' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertTrue( $result['died'] );
        self::assertSame( 403, $result['code'] );
        RefusalPageAssert::is_explanatory_refusal( $result['message'], self::PATIENTS_REFUSAL_TITLE, 'correction handler' );
        self::assertSame( '09121110005', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    public function testServiceLevelGateRefusesSecretaryWithoutHandler(): void
    {
        $patient_id = $this->seedPatient( 'نیکا', 'چهار', '09121110007' );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );

        try {
            App::patientService()->correct_mobile( $patient_id, '09121110008', $this->secretaryId );
            self::fail( 'the service refuses a non-config actor before a write' );
        } catch ( BookingException $e ) {
            self::assertSame( 'CLINIC_PERMISSION_DENIED', $e->errorCode );
            self::assertSame( 'دسترسی ندارید', $e->getMessage() );
        }

        self::assertSame( '09121110007', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    public function testForeignClinicPatientRefusedAndNothingRecorded(): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $this->foreignClinicId = 61021;
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (id, organization_id, name, slug, timezone, created_at, updated_at)
                 VALUES (%d, 1, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->foreignClinicId,
                'مطب خارجی تصحیح',
                'pic-foreign-' . bin2hex( random_bytes( 2 ) ),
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
                'MR-PIC-FOREIGN-' . bin2hex( random_bytes( 3 ) ),
                'بیمار',
                'خارجی',
                '09121110099',
                $now,
                $now
            )
        );
        $this->foreignPatientId = (int) $wpdb->insert_id;
        self::assertGreaterThan( 0, $this->foreignPatientId );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $this->foreignPatientId, '09121110098' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertTrue( $result['died'] );
        self::assertSame( 404, $result['code'] );
        RefusalPageAssert::is_explanatory_refusal( $result['message'], self::NOT_FOUND_TITLE, 'foreign-clinic patient' );

        $stored = (string) $wpdb->get_var(
            $wpdb->prepare( 'SELECT mobile FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $this->foreignPatientId )
        );
        self::assertSame( '09121110099', $stored );
        self::assertSame( 0, $this->correctionAuditRows( $this->foreignPatientId ) );
    }

    public function testDuplicateNumberRefusedAndAuditUntouched(): void
    {
        $this->seedPatient( 'سارا', 'دو', '09121110110' );
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110111' );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, '09121110110' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_mobile_correct_notice_' . $this->managerId );
        self::assertIsString( $notice );
        self::assertStringContainsString( 'خطا', $notice );
        self::assertStringContainsString( 'موبایل', $notice );
        self::assertSame( '09121110111', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    public function testEmptyNumberRefusedAndAuditUntouched(): void
    {
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110112' );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, '   ' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_mobile_correct_notice_' . $this->managerId );
        self::assertIsString( $notice );
        self::assertStringContainsString( 'شماره موبایل را وارد کنید', $notice );
        self::assertSame( '09121110112', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    public function testInvalidNumberRefusedAndAuditUntouched(): void
    {
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110113' );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, '09123' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_mobile_correct_notice_' . $this->managerId );
        self::assertIsString( $notice );
        self::assertStringContainsString( 'شماره موبایل نامعتبر است', $notice );
        self::assertSame( '09121110113', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    public function testSameNumberRefusedAndAuditUntouched(): void
    {
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110114' );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, '09121110114' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertFalse( $result['died'] );
        $notice = get_transient( 'cpms_patient_mobile_correct_notice_' . $this->managerId );
        self::assertIsString( $notice );
        self::assertStringContainsString( 'یکی است', $notice );
        self::assertSame( '09121110114', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    public function testManagerCorrectionMigratesAccountDestroysSessionAndConsumesPendingOtp(): void
    {
        $old_mobile = '09121110120';
        $new_mobile = '09121110121';
        $patient_id = $this->seedPatient( 'کاوه', 'اول', $old_mobile );
        [ $portal_user ] = $this->makeLinkedPortalAccount( $patient_id, $old_mobile );

        // یک چالش مانده برای شمارهٔ قبلی
        $this->seedPendingOtp( $old_mobile, 'login' );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, $new_mobile );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertFalse( $result['died'] );
        self::assertStringContainsString( 'page=cpms-patients', $result['redirect'] );
        self::assertStringContainsString( 'patient_id=' . $patient_id, $result['redirect'] );

        self::assertSame( $new_mobile, $this->readMobile( $patient_id ) );

        $account = ( new PatientLoginRepository( App::db() ) )->find_account_by_user_id( $portal_user );
        self::assertIsArray( $account );
        self::assertSame( $new_mobile, (string) $account['mobile'] );
        self::assertNull( ( new PatientLoginRepository( App::db() ) )->find_account_by_mobile( $old_mobile ) );

        self::assertCount( 0, WP_Session_Tokens::get_instance( $portal_user )->get_all() );

        global $wpdb;
        $unconsumed = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_otp_tokens WHERE mobile = %s AND consumed_at IS NULL',
                $old_mobile
            )
        );
        self::assertSame( 0, $unconsumed, 'pending one-time challenges for the old number are consumed' );

        $audit = $this->correctionAuditRows( $patient_id );
        self::assertSame( 1, $audit );

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT before_json, after_json FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE action = %s AND resource_id = %d',
                'PATIENT_MOBILE_CORRECTED',
                $patient_id
            )
        );
        self::assertIsObject( $row );
        $before = (string) $row->before_json;
        $after  = (string) $row->after_json;
        self::assertStringNotContainsString( $old_mobile, $before );
        self::assertStringNotContainsString( $new_mobile, $after );
        self::assertStringContainsString( '***' . substr( $old_mobile, -4 ), $before );
        self::assertStringContainsString( '***' . substr( $new_mobile, -4 ), $after );
    }

    public function testForeignPersonsPortalAccountStaysUntouched(): void
    {
        $old_mobile = '09121110140';
        $new_mobile = '09121110141';
        $patient_id = $this->seedPatient( 'کاوه', 'اول', $old_mobile );
        $other_patient_id = $this->seedPatient( 'سارا', 'دو', '09121110142' );

        global $wpdb;
        $now = App::db()->nowUtcSql();
        $suffix = wp_generate_password( 8, false, false );
        $wpdb->insert(
            $wpdb->prefix . 'cpms_organizations',
            [ 'name' => 'PIC-IDFIX-' . $suffix, 'slug' => 'pic-idfix-' . strtolower( $suffix ), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ]
        );
        $this->foreignOrgId = (int) $wpdb->insert_id;

        foreach ( [ $patient_id, $other_patient_id ] as $index => $pid ) {
            $wpdb->insert(
                $wpdb->prefix . 'cpms_patient_identities',
                [ 'organization_id' => $this->foreignOrgId, 'internal_ref' => 'pic_ref_' . $index . '_' . $suffix, 'created_at' => $now, 'updated_at' => $now ]
            );
            $identity_id = (int) $wpdb->insert_id;
            $this->foreignIdentityIds[] = $identity_id;
            $wpdb->update( $wpdb->prefix . 'cpms_patients', [ 'identity_id' => $identity_id ], [ 'id' => $pid ] );
        }

        // شخص دیگر حسابی در شمارهٔ ثبت‌شدهٔ این رکورد دارد و به دو هویتِ متفاوت پیوند خورده است.
        $foreign_uid = $this->makeUser( 'pic_foreign_', 'cpms_patient' );
        $logins = new PatientLoginRepository( App::db() );
        $account_id = $logins->insert_pending_account( $foreign_uid, $old_mobile, 'بیگانه', 'وصلت' );
        $logins->activate_account_from_pending( (int) $account_id, $foreign_uid );
        $logins->upsert_active_binding( $foreign_uid, 1, $patient_id, $now );
        $logins->upsert_active_binding( $foreign_uid, 1, $other_patient_id, $now );

        $this->seedPendingOtp( $old_mobile, 'login' );
        $store = new \ClinicCore\Application\Auth\PatientSessionProofStore();
        $token = $store->issue_non_persistent_auth_cookie( $foreign_uid );
        $store->record_mobile_proof( $foreign_uid, $old_mobile, null, $token );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, $new_mobile );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertFalse( $result['died'] );
        self::assertSame( $new_mobile, $this->readMobile( $patient_id ) );

        $account = $logins->find_account_by_mobile( $old_mobile );
        self::assertIsArray( $account, 'foreign person account must stay at the recorded number' );
        self::assertSame( $foreign_uid, (int) $account['wp_user_id'] );
        self::assertNull( $logins->find_account_by_mobile( $new_mobile ) );

        self::assertCount( 1, WP_Session_Tokens::get_instance( $foreign_uid )->get_all(), 'foreign person session must stay untouched' );

        $unconsumed = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_otp_tokens WHERE mobile = %s AND consumed_at IS NULL',
                $old_mobile
            )
        );
        self::assertSame( 1, $unconsumed, 'foreign person pending one-time challenges must stay unconsumed' );

        self::assertSame( 1, $this->correctionAuditRows( $patient_id ) );
    }

    public function testOwnPortalAccountAtTheNewNumberIsAdmitted(): void
    {
        $old_mobile = '09121110143';
        $new_mobile = '09121110144';
        $patient_id = $this->seedPatient( 'کاوه', 'اول', $old_mobile );

        // بیمار خودش از قبل با شمارهٔ درست حساب پرتال دارد و به همین رکورد پیوند خورده است.
        [ $portal_user ] = $this->makeLinkedPortalAccount( $patient_id, $new_mobile );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, $new_mobile );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertFalse( $result['died'] );
        self::assertStringContainsString( 'page=cpms-patients', $result['redirect'] );
        self::assertSame( $new_mobile, $this->readMobile( $patient_id ) );

        $account = ( new PatientLoginRepository( App::db() ) )->find_account_by_user_id( $portal_user );
        self::assertIsArray( $account );
        self::assertSame( $new_mobile, (string) $account['mobile'] );
        self::assertSame( 1, $this->correctionAuditRows( $patient_id ) );
    }

    public function testPatientWithoutPortalAccountLeavesNothingToInvalidateAndAudits(): void
    {
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110122' );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, '09121110123' );
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertFalse( $result['died'] );
        self::assertSame( '09121110123', $this->readMobile( $patient_id ) );
        self::assertSame( 1, $this->correctionAuditRows( $patient_id ) );
    }

    public function testNewNumberReceivesOtpAfterChangeViaRecordingProvider(): void
    {
        $old_mobile = '09121110130';
        $new_mobile = '09121110131';
        $patient_id = $this->seedPatient( 'کاوه', 'اول', $old_mobile );
        $this->makeLinkedPortalAccount( $patient_id, $old_mobile );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = $this->correctionPost( $patient_id, $new_mobile );
        $_REQUEST = array_merge( $_REQUEST, $_POST );
        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );
        self::assertFalse( $result['died'] );

        $this->recording->textSends = [];
        App::resetScope();
        ScopeContext::clear();
        wp_set_current_user( 0 );

        App::otpService()->request( $new_mobile, 'login', null, '203.0.113.7' );

        $sends_new = 0;
        $sends_old = 0;
        foreach ( $this->recording->textSends as $send ) {
            if ( $send['mobile'] === $new_mobile ) {
                ++$sends_new;
            }
            if ( $send['mobile'] === $old_mobile ) {
                ++$sends_old;
            }
        }
        self::assertSame( 1, $sends_new );
        self::assertSame( 0, $sends_old );
    }

    public function testManagerSeesCorrectionFormAndSecretaryDoesNot(): void
    {
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110140' );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $html_manager = $this->renderEditPage( $patient_id );
        self::assertStringContainsString( 'تصحیح شماره موبایل بیمار', $html_manager );
        self::assertStringContainsString( 'cpms_patient_mobile_correct', $html_manager );

        wp_set_current_user( $this->secretaryId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $html_secretary = $this->renderEditPage( $patient_id );
        self::assertStringNotContainsString( 'تصحیح شماره موبایل بیمار', $html_secretary );
        self::assertStringContainsString( 'ویرایش بیمار', $html_secretary );
        self::assertSame( '09121110140', $this->readMobile( $patient_id ) );
    }

    public function testAccountantShown403OnTheEditSection(): void
    {
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110141' );

        wp_set_current_user( $this->accountantId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_GET = [ 'patient_id' => $patient_id ];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $captured = [ 'died' => false, 'message' => '', 'code' => 0 ];
        $die = static function ( $message, $title = '', $args = [] ) use ( &$captured ): void {
            $captured['died'] = true;
            $captured['message'] = is_scalar( $message ) ? (string) $message : '';
            $captured['code'] = is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : 0;
            throw new \RuntimeException( 'EDIT_DIE' );
        };
        add_filter( 'wp_die_handler', static fn () => $die );
        try {
            PatientAdminPage::render();
        } catch ( \RuntimeException $exception ) {
            if ( $exception->getMessage() !== 'EDIT_DIE' ) {
                throw $exception;
            }
        } finally {
            remove_filter( 'wp_die_handler', static fn () => $die );
        }

        self::assertTrue( $captured['died'] );
        self::assertSame( 403, $captured['code'] );
        RefusalPageAssert::is_explanatory_refusal( $captured['message'], self::PATIENTS_REFUSAL_TITLE, 'edit screen' );
    }

    public function testMissingNonceRefusesCorrection(): void
    {
        $patient_id = $this->seedPatient( 'کاوه', 'اول', '09121110142' );

        wp_set_current_user( $this->managerId );
        App::replaceExplicitScope( ClinicScope::forClinic( 1 ) );
        $_POST = [
            'patient_id' => $patient_id,
            'mobile' => '09121110143',
        ];
        $_REQUEST = array_merge( $_REQUEST, $_POST );

        $result = $this->runHandler( static fn () => PatientAdminPage::handle_correct_mobile() );

        self::assertTrue( $result['died'] );
        self::assertSame( '09121110142', $this->readMobile( $patient_id ) );
        self::assertSame( 0, $this->correctionAuditRows( $patient_id ) );
    }

    // ------------------------------------------------------------------
    //  راه‌های کمکی
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function correctionPost( int $patient_id, string $mobile ): array
    {
        return [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_mobile_correct' ),
            'action' => 'cpms_patient_mobile_correct',
            'patient_id' => $patient_id,
            'clinic_id' => 1,
            'mobile' => $mobile,
        ];
    }

    private function seedPatient( string $first, string $last, string $mobile ): int
    {
        $created = App::patientService()->create(
            [
                'first_name' => $first,
                'last_name' => $last,
                'mobile' => $mobile,
            ],
            $this->secretaryId
        );

        return (int) $created['id'];
    }

    private function readMobile( int $patient_id ): string
    {
        global $wpdb;
        return (string) $wpdb->get_var(
            $wpdb->prepare( 'SELECT mobile FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $patient_id )
        );
    }

    /**
     * @return array{0: int, 1: string} wp_user_id و session token
     */
    private function makeLinkedPortalAccount( int $patient_id, string $mobile ): array
    {
        $uid = $this->makeUser( 'pic_patient_', 'cpms_patient' );
        $logins = new PatientLoginRepository( App::db() );
        $accountId = $logins->insert_pending_account( $uid, $mobile, 'بیمار', 'وصلت' );
        $logins->activate_account_from_pending( (int) $accountId, $uid );
        $logins->upsert_active_binding( $uid, 1, $patient_id, App::db()->nowUtcSql() );

        $store = new \ClinicCore\Application\Auth\PatientSessionProofStore();
        $token = $store->issue_non_persistent_auth_cookie( $uid );
        $store->record_mobile_proof( $uid, $mobile, null, $token );

        return [ $uid, (string) $token ];
    }

    private function seedPendingOtp( string $mobile, string $purpose ): void
    {
        App::db()->insert(
            'cpms_otp_tokens',
            [
                'mobile' => $mobile,
                'purpose' => $purpose,
                'code_hash' => hash( 'sha256', 'pic-test-code' ),
                'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 900 ),
                'attempts' => 0,
                'created_at' => App::db()->nowUtcSql(),
            ]
        );
    }

    private function correctionAuditRows( int $patient_id ): int
    {
        global $wpdb;
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE action = %s AND resource_id = %d',
                'PATIENT_MOBILE_CORRECTED',
                $patient_id
            )
        );
    }

    private function renderEditPage( int $patient_id ): string
    {
        $_GET = [ 'patient_id' => $patient_id ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            PatientAdminPage::render();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    /**
     * @return array{died: bool, code: int, message: string, redirect: string}
     */
    private function runHandler( callable $handler ): array
    {
        $captured = [ 'died' => false, 'code' => 0, 'message' => '', 'redirect' => '' ];

        $die = static function ( $message, $title = '', $args = [] ) use ( &$captured ): void {
            $captured['died'] = true;
            $captured['code'] = is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : 0;
            $captured['message'] = is_scalar( $message ) ? (string) $message : '';
            throw new \RuntimeException( 'EDIT_DIE' );
        };
        $jump = static function ( $location ) use ( &$captured ): void {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException( 'EDIT_REDIRECT' );
        };
        $die_filter = static fn () => $die;

        add_filter( 'wp_die_handler', $die_filter );
        add_filter( 'wp_redirect', $jump );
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

    private function grantCapabilityToRole( string $role_key, string $capability ): void
    {
        $role = get_role( $role_key );
        if ( $role !== null ) {
            $role->add_cap( $capability );
        }
    }

    private function makeUser( string $prefix, string $role ): int
    {
        $login = $prefix . bin2hex( random_bytes( 3 ) );
        $user_id = (int) wp_create_user( $login, 'InitialPass123!', $login . '@test.local' );
        $user = get_userdata( $user_id );
        if ( $user !== false ) {
            $user->set_role( $role );
        }
        self::assertGreaterThan( 0, $user_id );

        return $user_id;
    }
}
