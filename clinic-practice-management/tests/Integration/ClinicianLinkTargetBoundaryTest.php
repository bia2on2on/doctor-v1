<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

/**
 * CPMS-20261224-141 — link-target boundary for the Classic clinician
 * admin screen (saveClinician create + update paths), driven with real
 * admin-post requests as a non-administrator clinic manager.
 *
 * Pinned rule:
 *  - the actor may link their own account (also a site administrator
 *    account, also a practice-manager account);
 *  - linking another person's administrator account is refused;
 *  - linking a user with no active membership in this Clinic (a user
 *    of another Clinic, or a plain account) is refused;
 *  - an account already linked to a clinician profile stays refused
 *    (1:1), on create and on update;
 *  - refusals carry a Persian message with a next step and write
 *    nothing;
 *  - supported journeys keep working: manager self-link, own-clinic
 *    doctor link, administrator self-link, provisioned-account create.
 */
final class ClinicianLinkTargetBoundaryTest extends WP_UnitTestCase
{
    private const TZ     = 'Asia/Tehran';
    private const NOTICE = 'cpms_clinic_notice';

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

    // (a) another person's administrator account

    public function testCreateRefusesOtherPersonsAdministratorAccount(): void
    {
        $fx = $this->stage('admcreate');
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, 0, $fx['adminVictim'], 'Dr Adm Create');

        self::assertStringStartsWith('خطا', $notice, 'ایجاد پروفایل متصل به حساب مدیر سایتِ شخص دیگر رد می‌شود: ' . $notice);
        self::assertSame(0, $this->clinicianRows($fx['clinic'], $fx['adminVictim']), 'هیچ ردیف پزشکی با حساب مدیر سایت ساخته نمی‌شود');
        self::assertFalse(
            App::authorization_service()->can($fx['adminVictim'], $fx['clinic'], RolesAndCapabilities::MEDICAL_READ),
            'حساب مدیر سایت حق پزشکی در این مطب به دست نمی‌آورد'
        );
    }

    public function testUpdateRefusesOtherPersonsAdministratorAccount(): void
    {
        $fx   = $this->stage('admupdate');
        $free = $this->insertClinician('Dr Free Adm', $fx['clinic'], 1, 0);
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, $free, $fx['adminVictim']);

        self::assertStringStartsWith('خطا', $notice, 'اتصال پروفایل آزاد به حساب مدیر سایتِ شخص دیگر رد می‌شود: ' . $notice);
        self::assertSame(0, $this->linkedUser($free), 'پروفایل آزاد بدون تغییر می‌ماند');
    }

    // (b) a user who belongs to another clinic (or to no clinic)

    public function testCreateRefusesUserOfAnotherClinic(): void
    {
        $fx = $this->stage('foreigncreate');
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, 0, $fx['foreignDoctor'], 'Dr Foreign Create');

        self::assertStringStartsWith('خطا', $notice, 'ایجاد پروفایل متصل به کاربر مطب دیگر رد می‌شود: ' . $notice);
        self::assertSame(0, $this->clinicianRows($fx['clinic'], $fx['foreignDoctor']), 'هیچ ردیف پزشکی در این مطب برای کاربر مطب دیگر ساخته نمی‌شود');
        self::assertFalse(
            App::authorization_service()->can($fx['foreignDoctor'], $fx['clinic'], RolesAndCapabilities::MEDICAL_READ),
            'کاربر مطب دیگر حق پزشکی در این مطب به دست نمی‌آورد'
        );
    }

    public function testUpdateRefusesUserOfAnotherClinic(): void
    {
        $fx   = $this->stage('foreignupdate');
        $free = $this->insertClinician('Dr Free Foreign', $fx['clinic'], 1, 0);
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, $free, $fx['foreignDoctor']);

        self::assertStringStartsWith('خطا', $notice, 'اتصال پروفایل آزاد به کاربر مطب دیگر رد می‌شود: ' . $notice);
        self::assertSame(0, $this->linkedUser($free), 'پروفایل آزاد بدون تغییر می‌ماند');
    }

    public function testCreateRefusesPlainUserWithoutMembership(): void
    {
        $fx = $this->stage('plaincreate');
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, 0, $fx['plainUser'], 'Dr Plain Create');

        self::assertStringStartsWith('خطا', $notice, 'ایجاد پروفایل متصل به کاربر بدون عضویت رد می‌شود: ' . $notice);
        self::assertSame(0, $this->clinicianRows($fx['clinic'], $fx['plainUser']), 'هیچ ردیف پزشکی برای کاربر بدون عضویت ساخته نمی‌شود');
    }

    // (c) an account already used elsewhere (1:1 link)

    public function testCreateRefusesAccountAlreadyLinkedElsewhere(): void
    {
        $fx = $this->stage('takenecreate');
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, 0, $fx['linkedElsewhere'], 'Dr Taken Create');

        self::assertStringStartsWith('خطا', $notice, 'ایجاد پروفایل دوم برای حساب متصل رد می‌شود: ' . $notice);
        self::assertSame(1, $this->clinicianRows($fx['clinic'], $fx['linkedElsewhere']), 'فقط همان پروفایل قبلی می‌ماند');
    }

    public function testUpdateRefusesAccountAlreadyLinkedElsewhere(): void
    {
        $fx   = $this->stage('takenupdate');
        $free = $this->insertClinician('Dr Free Taken', $fx['clinic'], 1, 0);
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, $free, $fx['linkedElsewhere']);

        self::assertStringStartsWith('خطا', $notice, 'اتصال حساب متصل به پروفایل دیگر رد می‌شود: ' . $notice);
        self::assertSame(0, $this->linkedUser($free), 'پروفایل آزاد بدون تغییر می‌ماند');
    }

    // supported journeys

    public function testManagerLinksOwnAccountOnCreate(): void
    {
        $fx = $this->stage('owncreate');
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, 0, $fx['manager'], 'Dr Own Create');

        self::assertStringStartsWith('پزشک ثبت شد', $notice, 'اتصال حساب خود مدیر باید کار کند: ' . $notice);
        self::assertSame(1, $this->clinicianRows($fx['clinic'], $fx['manager']));
    }

    public function testManagerLinksOwnClinicDoctorOnUpdate(): void
    {
        $fx   = $this->stage('ownclinic');
        $free = $this->insertClinician('Dr Free Own', $fx['clinic'], 1, 0);
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, $free, $fx['ownDoctor']);

        self::assertStringStartsWith('پروفایل', $notice, 'اتصال پزشکِ عضو همین مطب باید کار کند: ' . $notice);
        self::assertSame($fx['ownDoctor'], $this->linkedUser($free));
    }

    public function testAdministratorManagerLinksOwnAccountOnCreate(): void
    {
        $fx = $this->stage('adminself');
        wp_set_current_user($fx['adminManager']);

        $notice = $this->submit($fx, 0, $fx['adminManager'], 'Dr Admin Self');

        self::assertStringStartsWith('پزشک ثبت شد', $notice, 'مدیرِ سایت که پزشک است حساب خودش را وصل می‌کند: ' . $notice);
        self::assertSame(1, $this->clinicianRows($fx['clinic'], $fx['adminManager']));
    }

    public function testCreateWithProvisionedAccountStillWorks(): void
    {
        $fx = $this->stage('provisioned');
        wp_set_current_user($fx['manager']);
        $login = 'cl141prov' . bin2hex(random_bytes(3));

        $notice = $this->submit($fx, 0, 0, 'Dr Provisioned', [
            'create_account'    => '1',
            'account_username'  => $login,
            'account_email'     => $login . '@test.local',
            'account_password'  => 'Provision!12345',
        ]);

        self::assertStringStartsWith('پزشک ثبت شد', $notice, 'ساخت حساب تازه در همان فرم باید کار کند: ' . $notice);
        $row = App::db()->fetchRow(
            'SELECT wp_user_id FROM ' . App::db()->table('cpms_clinicians') . ' WHERE clinic_id = %d AND full_name = %s',
            [$fx['clinic'], 'Dr Provisioned']
        );
        self::assertIsArray($row, 'پروفایل پزشک ساخته شده است');
        self::assertGreaterThan(0, (int) $row['wp_user_id'], 'حساب تازه به پروفایل وصل است');
        self::assertSame($login, (string) (get_userdata((int) $row['wp_user_id'])->user_login ?? ''));
    }

    // (a)+(b) inside a clinic with no active location: the form posts
    // an empty location list, so the location-sync membership throw
    // stays out of this path.

    public function testCreateRefusesAdministratorInClinicWithoutLocations(): void
    {
        $fx = $this->stageNoLocation('noloccreate');
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, 0, $fx['adminVictim'], 'Dr NoLoc Create');

        self::assertStringStartsWith('خطا', $notice, 'ایجاد پروفایل متصل به مدیر سایت در مطب بدون موقعیت رد می‌شود: ' . $notice);
        self::assertSame(0, $this->clinicianRows($fx['clinic'], $fx['adminVictim']), 'هیچ ردیف پزشکی برای حساب مدیر سایت ساخته نمی‌شود');
    }

    public function testUpdateRefusesForeignUserInClinicWithoutLocations(): void
    {
        $fx   = $this->stageNoLocation('nolocupdate');
        $free = $this->insertClinician('Dr Free NoLoc', $fx['clinic'], 1, 0);
        wp_set_current_user($fx['manager']);

        $notice = $this->submit($fx, $free, $fx['foreignDoctor']);

        self::assertStringStartsWith('خطا', $notice, 'اتصال پروفایل آزاد به کاربر مطب دیگر در مطب بدون موقعیت رد می‌شود: ' . $notice);
        self::assertSame(0, $this->linkedUser($free), 'پروفایل آزاد بدون تغییر می‌ماند');
    }

    // ================= fixtures =================

    /**
     * @return array<string,int>
     */
    private function stage(string $tag): array
    {
        $org      = $this->insertOrg('CL141 ' . $tag);
        $clinic   = $this->insertClinicInOrg('CL141 Clinic ' . $tag, $org, self::TZ);
        $clinicB  = $this->insertClinicInOrg('CL141 Clinic B ' . $tag, $org, self::TZ);
        $location = $this->insertLocation($clinic, 'CL141 Loc ' . $tag, self::TZ, 1);

        $manager = $this->makeUser('cl141_mgr_' . $tag, RolesAndCapabilities::ROLE_MANAGER);
        cpms_test_seed_membership($manager, $clinic, RolesAndCapabilities::ROLE_MANAGER);

        $adminManager = $this->makeUser('cl141_admmgr_' . $tag, 'administrator');
        cpms_test_seed_membership($adminManager, $clinic, RolesAndCapabilities::ROLE_MANAGER);

        $adminVictim = $this->makeUser('cl141_admin_' . $tag, 'administrator');

        $foreignDoctor = $this->makeUser('cl141_fdoc_' . $tag, RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($foreignDoctor, $clinicB, RolesAndCapabilities::ROLE_DOCTOR);

        $ownDoctor = $this->makeUser('cl141_odoc_' . $tag, RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($ownDoctor, $clinic, RolesAndCapabilities::ROLE_DOCTOR);

        $linkedElsewhere = $this->makeUser('cl141_taken_' . $tag, RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($linkedElsewhere, $clinic, RolesAndCapabilities::ROLE_DOCTOR);
        $this->insertClinician('Dr Taken ' . $tag, $clinic, 1, $linkedElsewhere);

        $plainUser = $this->makeUser('cl141_plain_' . $tag, 'subscriber');

        return [
            'clinic'           => $clinic,
            'clinicB'          => $clinicB,
            'location'         => $location,
            'manager'          => $manager,
            'adminManager'     => $adminManager,
            'adminVictim'      => $adminVictim,
            'foreignDoctor'    => $foreignDoctor,
            'ownDoctor'        => $ownDoctor,
            'linkedElsewhere'  => $linkedElsewhere,
            'plainUser'        => $plainUser,
        ];
    }

    /**
     * Clinic with no location row (fresh clinic before its first
     * location exists), a manager member, one site administrator, and
     * one doctor whose only membership sits in a second clinic.
     *
     * @return array<string,int>
     */
    private function stageNoLocation(string $tag): array
    {
        $org     = $this->insertOrg('CL141NL ' . $tag);
        $clinic  = $this->insertClinicInOrg('CL141NL Clinic ' . $tag, $org, self::TZ);
        $clinicB = $this->insertClinicInOrg('CL141NL Clinic B ' . $tag, $org, self::TZ);

        $manager = $this->makeUser('cl141nl_mgr_' . $tag, RolesAndCapabilities::ROLE_MANAGER);
        cpms_test_seed_membership($manager, $clinic, RolesAndCapabilities::ROLE_MANAGER);

        $adminVictim = $this->makeUser('cl141nl_admin_' . $tag, 'administrator');

        $foreignDoctor = $this->makeUser('cl141nl_fdoc_' . $tag, RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($foreignDoctor, $clinicB, RolesAndCapabilities::ROLE_DOCTOR);

        return [
            'clinic'        => $clinic,
            'location'      => 0,
            'manager'       => $manager,
            'adminVictim'   => $adminVictim,
            'foreignDoctor' => $foreignDoctor,
        ];
    }

    /**
     * Drive the real admin-post handler; return the operator notice.
     *
     * @param array<string,int>          $fx
     * @param array<string,mixed>        $extra
     */
    private function submit(array $fx, int $clinicianId, int $linkUser, string $fullName = '', array $extra = []): string
    {
        $escape = static function (string $url): string {
            throw new P3S6RedirectExitSimulatedException('wp_redirect intercepted: ' . $url);
        };
        add_filter('wp_redirect', $escape, 1);
        delete_transient(self::NOTICE);
        try {
            $_POST = array_merge([
                'clinic_id'    => (string) $fx['clinic'],
                'clinician_id' => (string) $clinicianId,
                'full_name'    => $fullName !== '' ? $fullName : 'Dr Edit ' . $clinicianId,
                'specialty'    => '',
                'room'         => '',
                'wp_user_id'   => (string) $linkUser,
                'location_ids' => (int) ($fx['location'] ?? 0) > 0 ? [(string) $fx['location']] : [],
            ], $extra);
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

    private function linkedUser(int $clinicianId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COALESCE(wp_user_id, 0) FROM ' . App::db()->table('cpms_clinicians') . ' WHERE id = %d',
            [$clinicianId]
        );
    }

    private function clinicianRows(int $clinicId, int $wpUserId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinicians') . ' WHERE clinic_id = %d AND wp_user_id = %d',
            [$clinicId, $wpUserId]
        );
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
        $now  = App::db()->nowUtcSql();
        $user = $wpUserId > 0 ? (string) $wpUserId : 'NULL';
        $wpdb->query($wpdb->prepare('INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, ' . $user . ', %d, %s, %s)', $clinicId, $name, $active, $now, $now));

        return (int) $wpdb->insert_id;
    }
}
