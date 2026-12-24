<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Admin\CpmsAdminMenu;
use ClinicCore\Admin\PrescriptionPrintPage;
use ClinicCore\Application\Clinical\ClinicalException;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * مرزهای «مدیرِ پزشک» — ممیزی دسترسی ۰۱۱ (F1، F2، F4، F5، F6).
 *
 * خاصیت‌های پین‌شده:
 *  F1 — مدیرِ پزشک هیچ حقِ پزشکی را واگذار نمی‌کند (به دیگری و نه به خودش)؛
 *       مجموعهٔ واگذاری همان Preset مدیر است.
 *  F2 — مدیر پروفایلِ پزشک را فقط وقتی به حساب خودش وصل می‌کند که پروفایل
 *       صاحب دیگری نداشته باشد و سابقهٔ بالینی نداشته باشد؛ اتصال رد‌شده ردیف را
 *       تغییر نمی‌دهد و Audit کاربر قبل/بعد را نگه می‌دارد.
 *  F4 — ردیف پزشکِ Clinic A در Clinic B حق پزشکی نمی‌دهد.
 *  F5 — چاپ نسخهٔ wp-admin برای مدیرِ پزشک، Scope پایدارِ ویزیت را خودش می‌بندد.
 *  F6 — سه دروازهٔ deny: Portal (medical_read)، سرویس (note_create)، wp-admin
 *       (queue_read).
 */
final class ManagerDoctorAccessBoundaryTest extends WP_UnitTestCase
{
    private const NS      = '/clinic/v1';
    private const TZ      = 'Asia/Tehran';
    private const NOTICE  = 'cpms_clinic_notice';

    public function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        \ClinicCore\Settings\Settings::flushCache();
        $_POST    = [];
        $_REQUEST = [];
        $_GET     = [];
    }

    public function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        $_POST    = [];
        $_REQUEST = [];
        $_GET     = [];
        delete_transient(self::NOTICE);
        parent::tearDown();
    }

    // ================= F1 — واگذاری =================

    public function testF1DelegationStaysInsideTheManagerPreset(): void
    {
        $fx = $this->stage('f1');

        $workspace = App::management_portal_service()->clinic_workspace($fx['manager'], $fx['clinic']);
        self::assertIsArray($workspace, 'مدیرِ پزشک باید فضای‌کارِ مدیریت را ببیند');
        $delegable = $workspace['delegable_caps'];
        self::assertSame(
            [],
            array_values(array_diff($delegable, RolesAndCapabilities::MANAGER_CAPS)),
            'مجموعهٔ واگذاری باید همان Preset مدیر بماند'
        );
        self::assertNotContains(RolesAndCapabilities::MEDICAL_READ, $delegable);
        self::assertNotContains(RolesAndCapabilities::NOTE_CREATE, $delegable);
        self::assertNotContains(RolesAndCapabilities::RX_READ, $delegable);

        $secretaryMembership = $this->membershipId($fx['clinic'], $fx['secretary']);

        // واگذاری به دیگری
        $toOther = App::management_portal_service()->set_staff_capability(
            $fx['manager'],
            $fx['clinic'],
            $secretaryMembership,
            RolesAndCapabilities::MEDICAL_READ,
            'grant'
        );
        self::assertFalse($toOther['ok'], 'مدیرِ پزشک نباید MEDICAL_READ را به عضو دیگر واگذار کند');
        self::assertSame(0, $this->capabilityRows($secretaryMembership, RolesAndCapabilities::MEDICAL_READ));

        // واگذاری به خودش
        $toSelf = App::management_portal_service()->set_staff_capability(
            $fx['manager'],
            $fx['clinic'],
            $this->membershipId($fx['clinic'], $fx['manager']),
            RolesAndCapabilities::MEDICAL_READ,
            'grant'
        );
        self::assertFalse($toSelf['ok'], 'مدیرِ پزشک نباید حق پزشکی را به عضویت خودش هم بدهد');

        // کنترل مثبت: مجوزِ خودِ مدیر هنوز واگذار می‌شود.
        $granted = App::management_portal_service()->set_staff_capability(
            $fx['manager'],
            $fx['clinic'],
            $secretaryMembership,
            RolesAndCapabilities::SEARCH,
            'grant'
        );
        self::assertTrue($granted['ok'], 'واگذاری مجوزِ مدیر باید کار کند: ' . (string) $granted['message']);
        self::assertSame(1, $this->capabilityRows($secretaryMembership, RolesAndCapabilities::SEARCH));
    }

    // ================= F2 — اتصال پروفایل =================

    public function testF2ManagerLinksAnUnusedProfileOnlyOnce(): void
    {
        $fx = $this->stage('f2', false, false);
        wp_set_current_user($fx['manager']);

        // (۱) پروفایلِ آزاد و بدون سابقه: اتصال به حساب مدیر مجاز است.
        $free = $this->insertClinician('Dr Free', $fx['clinic'], 1, 0);
        $notice = $this->submit($fx, $free, $fx['manager']);
        self::assertStringStartsWith('پروفایل', $notice, 'اتصالِ اول باید موفق باشد: ' . $notice);
        self::assertSame($fx['manager'], $this->linkedUser($free), 'پروفایلِ آزاد به حساب مدیر وصل می‌شود');
        self::assertSame(
            ['old_wp_user_id' => 0, 'new_wp_user_id' => $fx['manager']],
            $this->auditLink($free),
            'Audit باید هویت قبلی و جدیدِ اتصال را نگه دارد'
        );

        // (۲) پروفایلی که صاحب دیگری دارد: اتصال به حساب مدیر رد می‌شود.
        $taken = $this->insertClinician('Dr Taken', $fx['clinic'], 1, $fx['otherDoctor']);
        $notice = $this->submit($fx, $taken, $fx['manager']);
        self::assertStringStartsWith('خطا', $notice, 'پروفایلِ متعلق به پزشک دیگر رد می‌شود: ' . $notice);
        self::assertSame($fx['otherDoctor'], $this->linkedUser($taken), 'رد اتصال، ردیف را تغییر نمی‌دهد');

        // (۳) پروفایلِ بدون حساب اما با سابقهٔ بالینی: اتصال رد می‌شود.
        $used = $this->insertClinician('Dr Used', $fx['clinic'], 1, 0);
        $this->insertVisit($this->insertPatient($fx['clinic'], 'used'), $used, $fx['clinic'], $fx['location'], 'waiting');
        $notice = $this->submit($fx, $used, $fx['manager']);
        self::assertStringStartsWith('خطا', $notice, 'پروفایل با ویزیت رد می‌شود: ' . $notice);
        self::assertSame(0, $this->linkedUser($used), 'رد اتصال، پروفایلِ دارای سابقه را دست‌نخورده می‌گذارد');

        // (۴) ویرایشِ پروفایلِ متصل به خودِ مدیر آزاد است.
        $notice = $this->submit($fx, $free, $fx['manager'], 'Dr Free Edited');
        self::assertStringStartsWith('پروفایل', $notice, 'ویرایشِ پروفایلِ خودِ مدیر آزاد است: ' . $notice);
    }

    public function testF2SetupWizardOwnDoctorPathStillWorks(): void
    {
        $fx = $this->stage('f2wiz', false, false);
        // مسیر «این پزشک خودم هستم»: پروفایلِ تازه و بدون سابقه برای همین حساب.
        $fresh = $this->insertClinician('Dr Wizard', $fx['clinic'], 1, 0);
        wp_set_current_user($fx['manager']);
        $notice = $this->submit($fx, $fresh, $fx['manager']);
        self::assertStringStartsWith('پروفایل', $notice, 'مسیر ویزارد باید کار کند: ' . $notice);
        self::assertSame($fx['manager'], $this->linkedUser($fresh));
        self::assertTrue(
            App::authorization_service()->can($fx['manager'], $fx['clinic'], RolesAndCapabilities::MEDICAL_READ),
            'پس از اتصال، مدیرِ پزشک حق پزشکیِ همان مطب را دارد'
        );
    }

    // ================= F4 — مرز Clinic =================

    public function testF4ClinicianRowOfClinicAGivesNoDoctorRightInClinicB(): void
    {
        $fx = $this->stage('f4', true);
        $auth = App::authorization_service();

        self::assertTrue(
            $auth->can($fx['manager'], $fx['clinic'], RolesAndCapabilities::MEDICAL_READ),
            'مدیرِ پزشک در مطبِ ردیف، حق پزشکی دارد'
        );
        self::assertFalse(
            $auth->can($fx['manager'], $fx['clinicB'], RolesAndCapabilities::MEDICAL_READ),
            'همان ردیف پزشک در مطبِ دیگر حق پزشکی نمی‌دهد'
        );
        self::assertFalse(
            $auth->can($fx['manager'], $fx['clinicB'], RolesAndCapabilities::RX_READ),
            'حق نسخه هم به مطبِ دیگر سرریز نمی‌کند'
        );

        // کنترل مثبت: پیوند صریح ردیف به Locationِ مطب B حق را در B باز می‌کند.
        App::db()->query(
            'INSERT INTO ' . App::db()->table('cpms_clinician_locations') . ' (clinician_id, location_id, created_at) VALUES (%d, %d, %s)',
            [$fx['clinician'], $fx['locationB'], App::db()->nowUtcSql()]
        );
        self::assertTrue(
            $auth->can($fx['manager'], $fx['clinicB'], RolesAndCapabilities::MEDICAL_READ),
            'پیوندِ Locationِ مطب B حق پزشکی را در B می‌دهد'
        );
    }

    // ================= F5 — چاپ نسخه =================

    public function testF5PrescriptionPrintForManagerDoctorBindsTheVisitScope(): void
    {
        $fx = $this->stageSingleClinic('f5');
        self::assertSame(1, (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinics')), 'پیش‌شرط: مرز wp-admin روی نصبِ تک‌مطب کار می‌کند');
        ScopeContext::set(ClinicScope::forClinic($fx['clinic']));
        $visitId = $this->insertVisit($this->insertPatient($fx['clinic'], 'print'), $fx['clinician'], $fx['clinic'], $fx['location'], 'waiting');
        $rx = App::clinicalService()->createPrescription(
            $fx['manager'],
            $visitId,
            ['items' => [['generic_name' => 'Drug A', 'form' => 'tablet', 'dose' => '1', 'frequency' => '1', 'route' => 'oral']]]
        );
        ScopeContext::clear();
        App::resetScope();

        // مسیرِ واقعیِ صفحه: بدون Scope از پیش بسته‌شده.
        wp_set_current_user($fx['manager']);
        $_GET = ['page' => 'cpms-prescription-print', 'visit_id' => (string) $visitId];
        self::assertNull(ScopeContext::tryGet(), 'پیش‌شرط: صفحه با Scope بسته آغاز می‌شود');

        ob_start();
        try {
            PrescriptionPrintPage::render();
            $html = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            self::fail('چاپ نسخه برای مدیرِ پزشک نباید رد شود: ' . $e->getMessage());
        }

        self::assertStringContainsString('℞', $html, 'خروجی چاپ تولید می‌شود');
        self::assertStringContainsString((string) $rx['prescription_number'], $html, 'شمارهٔ نسخه در خروجی است');
        self::assertNull(ScopeContext::tryGet(), 'Scope موقتِ صفحه پس از رندر پاک می‌شود');
    }

    // ================= F6 — سه دروازهٔ deny =================

    public function testF6PortalRefusesMedicalReadWithoutTheDoctorPreset(): void
    {
        $fx = $this->stage('f6p');
        $visitId = $this->insertVisit($this->insertPatient($fx['clinic'], 'portal'), $fx['clinician'], $fx['clinic'], $fx['location'], 'waiting');

        wp_set_current_user($fx['secretary']);
        $res = $this->dispatch('GET', self::NS . '/doctor/portal/visits/' . $visitId . '/record', [], ['X-CPMS-Clinic-Id' => (string) $fx['clinic']]);
        self::assertSame(403, $res->get_status(), 'منشی بدون Preset پزشک به Portal دسترسی ندارد: ' . $this->errCode($res));
    }

    public function testF6ClinicalServiceRefusesNoteCreateWithoutTheRight(): void
    {
        $fx = $this->stage('f6n');
        ScopeContext::set(ClinicScope::forClinic($fx['clinic']));
        $visitId = $this->insertVisit($this->insertPatient($fx['clinic'], 'note'), $fx['clinician'], $fx['clinic'], $fx['location'], 'waiting');

        try {
            App::clinicalService()->addNote(
                $fx['secretary'],
                $visitId,
                ['category' => 'chief_complaint', 'visibility' => 'patient_visible', 'content_text' => 'headache']
            );
            self::fail('منشی نباید یادداشت بالینی بنویسد');
        } catch (ClinicalException $e) {
            self::assertSame(403, $e->httpStatus, 'رد یادداشت با ۴۰۳: ' . $e->getMessage());
        }

        self::assertSame(0, $this->noteRows($visitId), 'هیچ یادداشتی نوشته نشد');
    }

    public function testF6WpAdminDoctorRightStaysDeniedForAPlainManager(): void
    {
        $fx = $this->stage('f6a');
        // مرز wp-admin پیش از رندر Scope خود را می‌بندد؛ همین را بازتولید می‌کنیم.
        ScopeContext::set(ClinicScope::forClinic($fx['clinic']));
        wp_set_current_user($fx['plainManager']);

        self::assertFalse(
            CpmsAdminMenu::current_user_has_doctor_right(RolesAndCapabilities::QUEUE_READ),
            'مدیرِ بدون پروفایل پزشک، حق صفِ wp-admin را ندارد'
        );
        self::assertFalse(
            CpmsAdminMenu::current_user_has_doctor_right(RolesAndCapabilities::RX_READ),
            'حق نسخه هم ندارد'
        );

        // مدیرِ پزشک همین دروازه را باز می‌کند (کنترل مثبت).
        wp_set_current_user($fx['manager']);
        self::assertTrue(
            CpmsAdminMenu::current_user_has_doctor_right(RolesAndCapabilities::QUEUE_READ),
            'مدیرِ پزشک حق صفِ wp-admin را دارد'
        );
    }

    // ================= ابزار =================

    /**
     * @return array{clinic: int, clinicB: int, location: int, locationB: int, manager: int, plainManager: int, secretary: int, otherDoctor: int, clinician: int}
     */
    private function stage(string $tag, bool $twoClinics = false, bool $ownProfile = true): array
    {
        $org       = $this->insertOrg('MB ' . $tag);
        $clinic    = $this->insertClinicInOrg('MB Clinic ' . $tag, $org, self::TZ);
        $location  = $this->insertLocation($clinic, 'MB Loc ' . $tag, self::TZ, 1);
        $clinicB   = $twoClinics ? $this->insertClinicInOrg('MB Clinic B ' . $tag, $org, self::TZ) : 0;
        $locationB = $twoClinics ? $this->insertLocation($clinicB, 'MB Loc B ' . $tag, self::TZ, 1) : 0;

        $manager = $this->makeUser('mb_mgr_' . $tag, RolesAndCapabilities::ROLE_MANAGER);
        cpms_test_seed_membership($manager, $clinic, RolesAndCapabilities::ROLE_MANAGER);
        if ($twoClinics) {
            cpms_test_seed_membership($manager, $clinicB, RolesAndCapabilities::ROLE_MANAGER);
        }
        $clinician = $this->insertClinician('Dr Manager ' . $tag, $clinic, 1, $ownProfile ? $manager : 0);
        if ($ownProfile) {
            App::db()->query(
                'INSERT INTO ' . App::db()->table('cpms_clinician_locations') . ' (clinician_id, location_id, created_at) VALUES (%d, %d, %s)',
                [$clinician, $location, App::db()->nowUtcSql()]
            );
        }

        $plainManager = $this->makeUser('mb_plain_' . $tag, RolesAndCapabilities::ROLE_MANAGER);
        cpms_test_seed_membership($plainManager, $clinic, RolesAndCapabilities::ROLE_MANAGER);

        $secretary = $this->makeUser('mb_sec_' . $tag, RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($secretary, $clinic, RolesAndCapabilities::ROLE_SECRETARY);

        $otherDoctor = $this->makeUser('mb_doc_' . $tag, RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($otherDoctor, $clinic, RolesAndCapabilities::ROLE_DOCTOR);

        return compact('clinic', 'clinicB', 'location', 'locationB', 'manager', 'plainManager', 'secretary', 'otherDoctor', 'clinician');
    }

    /**
     * نصبِ تک‌مطب: همان Clinicِ موجود، با مدیر و پروفایلِ متصل به او.
     *
     * @return array{clinic: int, location: int, manager: int, clinician: int}
     */
    private function stageSingleClinic(string $tag): array
    {
        $clinic = (int) App::db()->fetchValue('SELECT id FROM ' . App::db()->table('cpms_clinics') . ' ORDER BY id ASC LIMIT 1');
        self::assertGreaterThan(0, $clinic, 'نصب باید یک Clinic داشته باشد');
        $location = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_locations') . ' WHERE clinic_id = %d ORDER BY id ASC LIMIT 1',
            [$clinic]
        );
        if ($location <= 0) {
            $location = $this->insertLocation($clinic, 'MB Loc ' . $tag, self::TZ, 1);
        }

        $manager = $this->makeUser('mb_single_' . $tag, RolesAndCapabilities::ROLE_MANAGER);
        cpms_test_seed_membership($manager, $clinic, RolesAndCapabilities::ROLE_MANAGER);
        $clinician = $this->insertClinician('Dr Single ' . $tag, $clinic, 1, $manager);
        App::db()->query(
            'INSERT INTO ' . App::db()->table('cpms_clinician_locations') . ' (clinician_id, location_id, created_at) VALUES (%d, %d, %s)',
            [$clinician, $location, App::db()->nowUtcSql()]
        );

        return compact('clinic', 'location', 'manager', 'clinician');
    }

    /** فرستادن فرمِ ویرایشِ پزشک از مسیرِ واقعیِ صفحه و برگرداندن Notice. */
    private function submit(array $fx, int $clinicianId, int $linkUser, string $fullName = ''): string
    {
        $escape = static function (string $url): string {
            throw new P3S6RedirectExitSimulatedException('wp_redirect intercepted: ' . $url);
        };
        add_filter('wp_redirect', $escape, 1);
        delete_transient(self::NOTICE);
        try {
            $_POST    = [
                'clinic_id'    => (string) $fx['clinic'],
                'clinician_id' => (string) $clinicianId,
                'full_name'    => $fullName !== '' ? $fullName : 'Dr Edit ' . $clinicianId,
                'specialty'    => '',
                'room'         => '',
                'wp_user_id'   => (string) $linkUser,
                'location_ids' => [(string) $fx['location']],
            ];
            $_REQUEST                 = $_POST;
            $_REQUEST['_wpnonce']     = wp_create_nonce('cpms_clinician_save');
            ClinicianAdminPage::saveClinician();
        } catch (P3S6RedirectExitSimulatedException $e) {
            unset($e);
        } finally {
            remove_filter('wp_redirect', $escape, 1);
        }

        return (string) get_transient(self::NOTICE);
    }

    private function membershipId(int $clinic, int $user): int
    {
        return (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_clinic_memberships') . ' WHERE clinic_id = %d AND wp_user_id = %d',
            [$clinic, $user]
        );
    }

    private function capabilityRows(int $membershipId, string $cap): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_membership_capabilities') . ' WHERE membership_id = %d AND capability = %s',
            [$membershipId, $cap]
        );
    }

    private function linkedUser(int $clinicianId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COALESCE(wp_user_id, 0) FROM ' . App::db()->table('cpms_clinicians') . ' WHERE id = %d',
            [$clinicianId]
        );
    }

    /**
     * @return array<string, int>
     */
    private function auditLink(int $clinicianId): array
    {
        $raw = App::db()->fetchValue(
            "SELECT after_json FROM " . App::db()->table('cpms_audit_logs') . " WHERE action = 'CLINICIAN_UPDATED' AND resource_type = 'clinician' AND resource_id = %d ORDER BY id DESC LIMIT 1",
            [$clinicianId]
        );
        $after = json_decode((string) $raw, true);
        self::assertIsArray($after, 'Audit باید وضعیت پس از نوشتن را داشته باشد');

        return [
            'old_wp_user_id' => (int) ($after['link']['old_wp_user_id'] ?? -1),
            'new_wp_user_id' => (int) ($after['link']['new_wp_user_id'] ?? -1),
        ];
    }

    private function noteRows(int $visitId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinical_notes') . ' WHERE visit_id = %d',
            [$visitId]
        );
    }

    private function dispatch(string $method, string $route, array $params = [], array $headers = []): WP_REST_Response
    {
        $r = new WP_REST_Request($method, $route);
        foreach ($params as $k => $v) {
            $r->set_param($k, $v);
        }
        $r->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        foreach ($headers as $k => $v) {
            $r->set_header($k, $v);
        }

        return rest_do_request($r);
    }

    private function errCode(WP_REST_Response $res): string
    {
        $b = $res->get_data();
        if ($b instanceof \WP_Error) {
            return (string) $b->get_error_code();
        }

        return (string) (is_array($b) ? ($b['code'] ?? '') : '');
    }

    private function makeUser(string $login, string $role): int
    {
        $u  = $login . '_' . bin2hex(random_bytes(3));
        $id = (int) wp_create_user($u, 'pass-not-used-123', $u . '@test.local');
        self::assertGreaterThan(0, $id);
        $user = get_userdata($id);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $id;
    }

    private function insertOrg(string $name): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)', $name, 'org-' . bin2hex(random_bytes(3)), 'active', $now, $now));

        return (int) $wpdb->insert_id;
    }

    private function insertClinicInOrg(string $name, int $orgId, string $tz): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', $orgId, $name, 'cl-' . bin2hex(random_bytes(3)), $tz, $now, $now));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        App::resetScope();

        return $id;
    }

    private function insertLocation(int $clinicId, string $name, string $tz, int $primary): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at) VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', $clinicId, $name, 'loc-' . bin2hex(random_bytes(3)), $tz, $primary, $now, $now));

        return (int) $wpdb->insert_id;
    }

    private function insertClinician(string $name, int $clinicId, int $active, int $wpUserId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        // wp_user_id is UNIQUE: an unlinked profile keeps NULL, the way the
        // repository writes it, so several unused profiles can coexist.
        $user = $wpUserId > 0 ? (string) $wpUserId : 'NULL';
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, ' . $user . ', %d, %s, %s)', $clinicId, $name, $active, $now, $now));

        return (int) $wpdb->insert_id;
    }

    private function insertPatient(int $clinicId, string $tag): int
    {
        global $wpdb;
        $now   = App::db()->nowUtcSql();
        $mrn   = 'MR-MB-' . strtoupper($tag) . '-' . bin2hex(random_bytes(2));
        $cell  = '0912' . sprintf('%07d', random_int(1000000, 9999999));
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_patients (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s)', $clinicId, $mrn, 'Test', 'Patient ' . substr($mrn, -4), $cell, 'active', $now, $now));

        return (int) $wpdb->insert_id;
    }

    private function insertVisit(int $patientId, int $clinicianId, int $clinicId, int $locId, string $status): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $date   = gmdate('Y-m-d');
        $active = 'skipped' === $status ? 0 : 1;
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_visits (clinic_id, location_id, clinician_id, patient_id, source, status, visit_date, check_in_at, waiting_since, active, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %s, %s, %s, %d, %s, %s)', $clinicId, $locId, $clinicianId, $patientId, 'walk_in', $status, $date, $date . ' 10:00:00', $date . ' 10:00:00', $active, $now, $now));

        return (int) $wpdb->insert_id;
    }
}
