<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsSetupWizard;
use ClinicCore\Application\Onboarding\BuildingSetupRunService;
use ClinicCore\Application\Onboarding\FacilitySetupException;
use ClinicCore\Application\Onboarding\FacilitySetupService;
use ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * ADR-0032 — «ساختمان پزشکان» opened in the SINGLE setup wizard (cpms-wizard).
 *
 * Owner requirement approved by the technical manager, 2026-12-24. The approved
 * authority is the WordPress administrator who runs that wizard, bounded to the
 * Organization that owns the Clinic being set up.
 *
 * Contract under test — the ALLOW side:
 *  - an administrator holding an ACTIVE Clinic membership WITH the configuration
 *    capability in the Clinic being set up can designate the building manager and
 *    create the practices, each with its own explicitly designated manager;
 *  - repeating the same submission (reload / back button) does not duplicate a practice;
 *  - the building manager gets NO clinical, financial or patient access, and becomes
 *    a practice manager only for a practice explicitly chosen as his own;
 *  - the wizard completes only when a real building run exists.
 *
 * Contract under test — the REFUSAL side:
 *  - a WordPress administrator WITHOUT an active Clinic membership gets nothing;
 *  - the run is refused for an Organization that does not own this Clinic;
 *  - a patient account is refused as a designation target;
 *  - the pre-existing «راه‌اندازی مرکز چنددرمانگاهی» authority is NOT widened: without
 *    an explicit run context the very same calls are refused exactly as before.
 *
 * Fixture rules: dynamic Organizations, purged by Organization in tearDown.
 */
final class MedicalBuildingWizardSetupTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const TZ = 'Asia/Tehran';

    private int $org = 0;
    private int $otherOrg = 0;
    private int $runClinic = 0;
    private int $otherClinic = 0;

    /** The administrator who runs the wizard; holds an active Clinic membership. */
    private int $admin = 0;

    /** An administrator with no Clinic membership. */
    private int $outsider = 0;

    private int $buildingManager = 0;
    private int $practiceManager = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn (): array => App::migrations()->migrate());
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();

        $this->org         = $this->createOrganization('MB Org');
        $this->otherOrg    = $this->createOrganization('MB Other Org');
        $this->runClinic   = $this->createClinic($this->org, 'مطب مجری راه‌اندازی');
        $this->otherClinic = $this->createClinic($this->otherOrg, 'مطب ساختمان دیگر');

        $this->admin           = $this->makeUser('mb_admin', 'administrator');
        $this->outsider        = $this->makeUser('mb_outsider', 'administrator');
        $this->buildingManager = $this->makeUser('mb_bmgr', 'subscriber');
        $this->practiceManager = $this->makeUser('mb_pmgr', 'subscriber');

        // The wizard's own gate: an ACTIVE Clinic membership WITH CONFIG in the
        // Clinic being set up. The outsider deliberately gets none.
        $this->clinicMembership($this->admin, $this->runClinic, RolesAndCapabilities::ROLE_MANAGER);
        $this->actingAs($this->admin, $this->runClinic);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        App::settingsFactory()->reset();
        wp_set_current_user(0);
        $_GET = [];
        delete_option(BuildingSetupRunService::OPTION_PREFIX . $this->runClinic);
        $wpdb->query('DELETE FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE clinic_id IN (' . $this->runClinic . ',' . $this->otherClinic . ')'); // phpcs:ignore
        $this->purgeOrganization($this->org);
        $this->purgeOrganization($this->otherOrg);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // ALLOW — the approved administrator building-setup run.
    // ------------------------------------------------------------------

    public function testAdministratorWithClinicMembershipDesignatesBuildingManagerAndCreatesPractices(): void
    {
        $run = App::building_setup_run_service();

        self::assertTrue($run->can_run($this->admin, $this->runClinic), 'precondition: the run authority is proven for this administrator');

        $record = $run->save_building($this->admin, $this->runClinic, 'ساختمان پزشکان مهر', $this->buildingManager);
        self::assertSame('ساختمان پزشکان مهر', (string) $record['building_name']);
        self::assertSame($this->buildingManager, (int) $record['building_manager_user_id']);

        // The building manager holds the pre-existing organization_manager
        // membership, and nothing else.
        self::assertSame(1, $this->organizationManagerCount($this->buildingManager, $this->org), 'the building manager is designated exactly once');
        self::assertSame(0, $this->clinicMembershipCount($this->buildingManager, $this->runClinic), 'designating the building manager grants no Clinic membership in the Clinic being set up');

        $practice = $run->add_practice(
            $this->admin,
            $this->runClinic,
            FacilitySetupService::new_request_key(),
            'مطب قلب',
            'قلب و عروق',
            $this->practiceManager,
            false
        );
        self::assertGreaterThan(0, (int) $practice['clinic_id']);
        self::assertSame('قلب و عروق', (string) $practice['specialty']);

        // Each practice is its own Clinic inside THIS Organization, held until an
        // explicit activation, with its own active designated manager.
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT organization_id, status FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id = %d', (int) $practice['clinic_id']), ARRAY_A);
        self::assertSame($this->org, (int) $row['organization_id'], 'the practice belongs to the Organization that owns the Clinic being set up');
        self::assertSame('suspended', (string) $row['status'], 'a practice takes no new demand until it is explicitly activated');
        self::assertSame(1, $this->clinicMembershipCount($this->practiceManager, (int) $practice['clinic_id']), 'the practice manager holds an active membership in that practice alone');

        // The run is audited with the approved authority named.
        $audit = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s',
            [OrganizationClinicProvisioningService::BUILDING_RUN_AUDIT_ACTION]
        );
        self::assertGreaterThan(0, $audit, 'every run action is audited');

        // ... and the REUSED facility-setup writes name the authority that was
        // actually used. This administrator holds no organization_manager membership,
        // so the audit must not claim one.
        self::assertSame(0, $this->organizationManagerCount($this->admin, $this->org), 'precondition: the administrator holds no organization_manager membership');
        global $wpdb;
        $provisioned = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT actor_role, meta_json FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE action IN (%s, %s)',
                OrganizationClinicProvisioningService::AUDIT_ACTION,
                OrganizationClinicProvisioningService::MANAGER_AUDIT_ACTION
            ),
            ARRAY_A
        );
        self::assertNotSame([], $provisioned, 'the reused path wrote its own audit rows');
        foreach ($provisioned as $row) {
            self::assertSame('wordpress_administrator', (string) $row['actor_role'], 'the audit names the authority that was actually used');
            self::assertStringContainsString(
                OrganizationClinicProvisioningService::BUILDING_RUN_AUTHORITY,
                (string) $row['meta_json'],
                'and records the approved authority in the audit meta'
            );
        }
    }

    public function testReloadAndBackWithTheSameRequestKeyNeverDuplicateAPractice(): void
    {
        $run = App::building_setup_run_service();
        $run->save_building($this->admin, $this->runClinic, 'ساختمان پزشکان پایدار', $this->buildingManager);

        $key   = FacilitySetupService::new_request_key();
        $first = $run->add_practice($this->admin, $this->runClinic, $key, 'مطب عمومی', 'عمومی', $this->practiceManager, false);
        $again = $run->add_practice($this->admin, $this->runClinic, $key, 'مطب عمومی', 'عمومی', $this->practiceManager, false);

        self::assertSame((int) $first['clinic_id'], (int) $again['clinic_id'], 'the same request key adopts the existing practice instead of creating a second one');
        self::assertCount(1, $run->practices($this->admin, $this->runClinic), 'a reload or a back button leaves exactly one practice');
    }

    public function testBuildingManagerGetsNoPatientAccessAndOwnsAPracticeOnlyByExplicitChoice(): void
    {
        $run = App::building_setup_run_service();
        $run->save_building($this->admin, $this->runClinic, 'ساختمان پزشکان مرز', $this->buildingManager);

        $notOwn = $run->add_practice($this->admin, $this->runClinic, FacilitySetupService::new_request_key(), 'مطب الف', 'عمومی', $this->practiceManager, false);
        $own    = $run->add_practice($this->admin, $this->runClinic, FacilitySetupService::new_request_key(), 'مطب ب', 'اطفال', 0, true);

        // The building manager is NOT the manager of a practice he was not chosen for.
        self::assertSame(0, $this->clinicMembershipCount($this->buildingManager, (int) $notOwn['clinic_id']), 'no silent practice ownership');
        // ... and IS the manager of the single practice explicitly chosen as his own.
        self::assertSame(1, $this->clinicMembershipCount($this->buildingManager, (int) $own['clinic_id']), 'self-practice ownership only by explicit choice');
        self::assertTrue((bool) $own['manager_is_building_manager']);

        // No silent patient access. The BUILDING-MANAGER designation itself carries
        // no patient access, and it does not reach a practice he was not
        // explicitly designated for. (A person explicitly designated manager of his
        // OWN practice holds the pre-existing cpms_manager role in that one Clinic -
        // that is a separate, explicit designation, and its capabilities are the
        // product's own and are not changed here.)
        $authz = App::authorization_service();
        self::assertFalse($authz->can($this->buildingManager, $this->runClinic, RolesAndCapabilities::PATIENT_READ), 'designating the building manager grants no patient access in the Clinic being set up');
        self::assertFalse($authz->can($this->buildingManager, (int) $notOwn['clinic_id'], RolesAndCapabilities::PATIENT_READ), 'and no patient access in a practice he was not designated for');
        self::assertSame(0, $this->clinicMembershipCount($this->buildingManager, $this->runClinic), 'the building manager holds no Clinic membership in the Clinic being set up');
        self::assertSame(0, $this->clinicMembershipCount($this->buildingManager, (int) $notOwn['clinic_id']), 'and none in the other practice');
    }

    public function testWizardFinishesOnlyAfterARealBuildingRun(): void
    {
        $run = App::building_setup_run_service();
        // Several Clinics exist in this fixture, so the wizard's Settings are
        // established for the Clinic being set up explicitly - not inferred.
        $settings = new Settings(App::db(), $this->runClinic, App::audit());
        $saved    = CpmsSetupWizard::save_facility($settings, ['facility_type' => 'other', 'structure' => 'medical_building'], $this->admin);
        self::assertSame('', $saved, 'precondition: the medical-building facility selection is saved');
        self::assertSame('other', CpmsSetupWizard::selected_facility_type(), 'precondition: the facility type is readable');

        self::assertFalse(CpmsSetupWizard::step_is_complete('building', $settings), 'a declared flow is not a building');
        self::assertFalse(CpmsSetupWizard::step_is_complete('practices', $settings), 'and it is not a practice');
        self::assertNotSame('', $this->callSaveFinish($settings), 'finish is refused while no real building run exists');
        self::assertFalse((bool) $settings->get(CpmsSetupWizard::COMPLETE_KEY, false));

        $run->save_building($this->admin, $this->runClinic, 'ساختمان پزشکان کامل', $this->buildingManager);
        self::assertTrue(CpmsSetupWizard::step_is_complete('building', $settings), 'a real building with an explicitly designated manager completes the building step');
        self::assertFalse(CpmsSetupWizard::step_is_complete('practices', $settings), 'the practices step still needs a real practice');

        $run->add_practice($this->admin, $this->runClinic, FacilitySetupService::new_request_key(), 'مطب کامل', 'عمومی', $this->practiceManager, false);
        self::assertTrue(CpmsSetupWizard::step_is_complete('practices', $settings));
        self::assertSame([], CpmsSetupWizard::missing_required_steps($settings), 'no required step is missing any more');

        self::assertSame('', $this->callSaveFinish($settings), 'a genuine building run may finish');
        self::assertTrue((bool) $settings->get(CpmsSetupWizard::COMPLETE_KEY, false));
    }

    // ------------------------------------------------------------------
    // REFUSAL — everything that must NOT have been opened.
    // ------------------------------------------------------------------

    public function testAdministratorWithoutActiveClinicMembershipGetsNothing(): void
    {
        // The outsider is a full WordPress administrator, but holds no membership in
        // the Clinic being set up - so the run is refused before a write.
        wp_set_current_user($this->outsider);
        ScopeContext::clear();
        App::resetScope();

        // Refusal 1: this administrator is refused a trusted Clinic scope,
        // because the scope is an ACTIVE membership and there is none. No Clinic is
        // ever inferred for him.
        $scope_threw = false;
        try {
            $this->actingAs($this->outsider, $this->runClinic);
        } catch (\Throwable) {
            $scope_threw = true;
        }
        self::assertTrue($scope_threw, 'a zero-membership administrator must not get an inferred Clinic scope');

        $run = App::building_setup_run_service();
        self::assertFalse($run->can_run($this->outsider, $this->runClinic), 'a bare WordPress role is never the authority');

        $before = $this->tenantSnapshot();
        foreach ([
            fn (): array => $run->save_building($this->outsider, $this->runClinic, 'ساختمان پزشکان نامجاز', $this->buildingManager),
            fn (): array => $run->add_practice($this->outsider, $this->runClinic, FacilitySetupService::new_request_key(), 'مطب نامجاز', 'عمومی', $this->practiceManager, false),
        ] as $operation) {
            $thrown = null;
            try {
                $operation();
            } catch (FacilitySetupException $e) {
                $thrown = $e;
            }
            self::assertNotNull($thrown, 'the run must be refused');
            self::assertSame('denied', $thrown->reason(), 'and refused as a denial');
        }
        self::assertSame($before, $this->tenantSnapshot(), 'a refused run writes no Clinic, Location or membership row');
        self::assertSame(0, $this->organizationManagerCount($this->outsider, $this->org), 'and creates no building manager');
    }

    public function testTheRunCannotBeScopedToAnOrganizationThatDoesNotOwnThisClinic(): void
    {
        $provisioning = App::organization_clinic_provisioning_service();

        // The admin holds an active membership in runClinic (organization $this->org).
        // Asserting the run against the OTHER Organization must fail, even though the
        // admin really is a WordPress administrator with a real Clinic membership.
        self::assertTrue($provisioning->can_run_building_setup($this->admin, $this->org, $this->runClinic));
        self::assertFalse($provisioning->can_run_building_setup($this->admin, $this->otherOrg, $this->runClinic), 'the run is bounded to the Organization that owns this Clinic');

        // ... and a Clinic of a foreign Organization is not a valid run scope either.
        self::assertFalse($provisioning->can_run_building_setup($this->admin, $this->org, $this->otherClinic));
    }

    public function testTheExistingMultiClinicAuthorityIsNotWidenedWithoutAnExplicitRunContext(): void
    {
        $provisioning = App::organization_clinic_provisioning_service();

        // Exactly the same actor, exactly the same Organization and exactly the same
        // Clinic - but WITHOUT the explicit run context, which is how the pre-existing
        // «راه‌اندازی مرکز چنددرمانگاهی» screen calls it. It must still refuse.
        self::assertFalse(
            $provisioning->can($this->admin, $this->org, OrganizationClinicProvisioningService::CAPABILITY),
            'without an explicit run context a WordPress Administrator without an organization_manager membership still gets nothing'
        );
        self::assertTrue(
            $provisioning->can($this->admin, $this->org, OrganizationClinicProvisioningService::CAPABILITY, $this->runClinic),
            'and with the explicit run context of THIS Clinic it is allowed'
        );

        $before  = $this->tenantSnapshot();
        $refused = 0;
        try {
            $provisioning->provision_held($this->admin, $this->org, 'درمانگاه نامجاز', 'mb-denied-' . bin2hex(random_bytes(3)), self::TZ);
        } catch (\RuntimeException $e) {
            $refused++;
            self::assertSame('organization provisioning denied', $e->getMessage());
        }
        try {
            $provisioning->designate_clinic_manager($this->admin, $this->org, $this->runClinic, $this->practiceManager);
        } catch (\RuntimeException $e) {
            $refused++;
            self::assertSame('organization clinic manager designation denied', $e->getMessage());
        }
        try {
            $provisioning->set_clinic_status($this->admin, $this->org, $this->runClinic, false);
        } catch (\RuntimeException $e) {
            $refused++;
            self::assertSame('organization clinic lifecycle denied', $e->getMessage());
        }
        self::assertSame(3, $refused, 'every pre-existing Organization-level write still refuses a bare administrator');
        self::assertSame($before, $this->tenantSnapshot(), 'and none of them wrote anything');
    }

    public function testAPatientAccountCanNeverBeDesignated(): void
    {
        $patient = $this->makeUser('mb_patient', RolesAndCapabilities::ROLE_PATIENT);
        self::assertTrue(\ClinicCore\Application\Patients\PatientAccountPolicy::is_patient_account($patient), 'precondition: this account really is a patient account');

        $run     = App::building_setup_run_service();
        $refused = false;
        try {
            $run->save_building($this->admin, $this->runClinic, 'ساختمان پزشکان بیمار', $patient);
        } catch (FacilitySetupException) {
            $refused = true;
        }
        self::assertTrue($refused, 'a patient account is never a building manager');
        self::assertSame(0, $this->organizationManagerCount($patient, $this->org), 'and no membership was created for it');
    }

    public function testPracticeWithoutAnExplicitManagerIsRefused(): void
    {
        $run = App::building_setup_run_service();
        $run->save_building($this->admin, $this->runClinic, 'ساختمان پزشکان بدون مدیر مطب', $this->buildingManager);

        $thrown = null;
        try {
            $run->add_practice($this->admin, $this->runClinic, FacilitySetupService::new_request_key(), 'مطب بی‌مدیر', 'عمومی', 0, false);
        } catch (FacilitySetupException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'a practice without an explicitly designated manager is refused');
        self::assertSame('invalid_manager', $thrown->reason());
        self::assertSame([], $run->practices($this->admin, $this->runClinic), 'and no practice was created');
    }

    // ------------------------------------------------------------------
    // Helpers.
    // ------------------------------------------------------------------

    private function callSaveFinish(Settings $settings): string
    {
        $ref = new \ReflectionMethod(CpmsSetupWizard::class, 'saveFinish');
        $ref->setAccessible(true);

        return (string) $ref->invoke(null, $settings, $this->admin);
    }

    /**
     * Act as $userId with an EXPLICIT Clinic scope - the wizard does not infer a
     * Clinic, and neither does this fixture.
     */
    private function actingAs(int $userId, int $clinicId): void
    {
        wp_set_current_user($userId);
        ScopeContext::clear();
        App::resetScope();
        // The trusted scope must be establishable first (active membership); only
        // then is it pinned explicitly for the rest of the request.
        (new \ClinicCore\Application\Scope\TrustedClinicEstablisher(App::db(), new \ClinicCore\Infrastructure\Repository\MembershipRepository(App::db())))->establish($userId, $clinicId);
        App::replaceExplicitScope(\ClinicCore\Application\Scope\ClinicScope::forClinic($clinicId));
    }

    private function organizationManagerCount(int $userId, int $organizationId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_organization_memberships')
            . ' WHERE organization_id = %d AND wp_user_id = %d AND role_key = %s AND status = %s',
            [$organizationId, $userId, 'organization_manager', 'active']
        );
    }

    private function clinicMembershipCount(int $userId, int $clinicId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinic_memberships')
            . ' WHERE clinic_id = %d AND wp_user_id = %d AND status = %s',
            [$clinicId, $userId, 'active']
        );
    }

    /** @return array<string, int> */
    private function tenantSnapshot(): array
    {
        $out = [];
        foreach (['cpms_clinics', 'cpms_locations', 'cpms_clinic_memberships', 'cpms_organization_memberships'] as $table) {
            $out[$table] = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table($table), []);
        }

        return $out;
    }

    private function createOrganization(string $label): int
    {
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        App::db()->insert('cpms_organizations', [
            'name'       => $label . ' ' . $unique,
            'slug'       => 'mb-org-' . $unique,
            'status'     => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $id = App::db()->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id, 'precondition: organization inserted');

        return $id;
    }

    private function createClinic(int $organizationId, string $name): int
    {
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex(random_bytes(5));
        App::db()->insert('cpms_clinics', [
            'organization_id' => $organizationId,
            'name'            => $name,
            'slug'            => 'mb-clinic-' . $unique,
            'timezone'        => self::TZ,
            'status'          => 'active',
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $id = App::db()->wpdb_last_insert_id();
        self::assertGreaterThan(0, $id, 'precondition: clinic inserted');

        return $id;
    }

    private function clinicMembership(int $userId, int $clinicId, string $roleKey): void
    {
        $now = App::db()->nowUtcSql();
        App::db()->insert('cpms_clinic_memberships', [
            'clinic_id'   => $clinicId,
            'wp_user_id'  => $userId,
            'role_key'    => $roleKey,
            'scope_mode'  => 'clinic',
            'status'      => 'active',
            'is_primary'  => 1,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        self::assertGreaterThan(0, App::db()->wpdb_last_insert_id(), 'precondition: clinic membership');
    }

    private function makeUser(string $login, string $role): int
    {
        $unique = $login . '_' . bin2hex(random_bytes(3));
        $userId = (int) wp_create_user($unique, wp_generate_password(22), $unique . '@mb.test');
        self::assertGreaterThan(0, $userId, 'precondition: wp user ' . $login);
        $user = get_userdata($userId);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $userId;
    }

    private function purgeOrganization(int $org): void
    {
        global $wpdb;
        if ($org <= 0) {
            return;
        }
        $p        = $wpdb->prefix;
        $clinics  = 'SELECT id FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . $org;
        foreach ([
            'DELETE t FROM ' . $p . 'cpms_schedule_slots t WHERE t.clinic_id IN (' . $clinics . ')',
            'DELETE t FROM ' . $p . 'cpms_schedule_exceptions t WHERE t.clinic_id IN (' . $clinics . ')',
            'DELETE t FROM ' . $p . 'cpms_schedule t WHERE t.clinic_id IN (' . $clinics . ')',
            'DELETE ml FROM ' . $p . 'cpms_membership_locations ml JOIN ' . $p . 'cpms_clinic_memberships m ON m.id = ml.membership_id JOIN ' . $p . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org,
            'DELETE mc FROM ' . $p . 'cpms_membership_capabilities mc JOIN ' . $p . 'cpms_clinic_memberships m ON m.id = mc.membership_id JOIN ' . $p . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org,
            'DELETE m FROM ' . $p . 'cpms_clinic_memberships m JOIN ' . $p . 'cpms_clinics c ON c.id = m.clinic_id WHERE c.organization_id = ' . $org,
            'DELETE t FROM ' . $p . 'cpms_clinicians t WHERE t.clinic_id IN (' . $clinics . ')',
            'DELETE t FROM ' . $p . 'cpms_settings t WHERE t.clinic_id IN (' . $clinics . ')',
            'DELETE t FROM ' . $p . 'cpms_locations t WHERE t.clinic_id IN (' . $clinics . ')',
            'DELETE FROM ' . $p . 'cpms_clinics WHERE organization_id = ' . $org,
            'DELETE c FROM ' . $p . 'cpms_organization_membership_capabilities c JOIN ' . $p . 'cpms_organization_memberships m ON m.id = c.membership_id WHERE m.organization_id = ' . $org,
            'DELETE FROM ' . $p . 'cpms_organization_memberships WHERE organization_id = ' . $org,
            'DELETE FROM ' . $p . 'cpms_organizations WHERE id = ' . $org,
        ] as $sql) {
            $wpdb->query($sql); // phpcs:ignore
        }
        delete_option(FacilitySetupService::OPTION_PREFIX . $org);
    }
}
