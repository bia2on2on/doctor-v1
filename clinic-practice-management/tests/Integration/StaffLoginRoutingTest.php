<?php
namespace ClinicCore\Tests\Integration;
use ClinicCore\Frontend\PortalLogin;
use ClinicCore\Frontend\StaffPortalShell;
use ClinicCore\Frontend\ManagementPortalShell;
use ClinicCore\Admin\CpmsDashboard;
use WP_UnitTestCase;
final class StaffLoginRoutingTest extends WP_UnitTestCase {
    private function member(string $role): \WP_User {
        $id=self::factory()->user->create(['role'=>$role]);
        cpms_test_seed_membership($id,1,$role);
        return get_userdata($id);
    }
    public function test_manager_destinations_depend_on_entry(): void {
        $u=$this->member('cpms_manager');
        self::assertSame(ManagementPortalShell::portal_url(),PortalLogin::staff_destination($u->ID));
        self::assertSame(CpmsDashboard::url(),PortalLogin::wordpress_destination(admin_url(),'', $u));
    }
    public function test_explicit_redirect_is_local_and_other_plugin_target_is_preserved(): void {
        $u=$this->member('cpms_secretary');$local=admin_url('profile.php');
        self::assertSame($local,PortalLogin::wordpress_destination($local,$local,$u));
        self::assertSame(add_query_arg('cpms-module','reception',StaffPortalShell::portal_url()),PortalLogin::wordpress_destination('https://external.invalid/','https://external.invalid/',$u));
        $shop=home_url('/my-account/');self::assertSame($shop,PortalLogin::wordpress_destination($shop,'',$u));
    }
    public function test_accountant_opens_finance_not_management(): void {
        $u=$this->member('cpms_accountant');
        self::assertSame(add_query_arg('cpms-module','finance',StaffPortalShell::portal_url()),PortalLogin::staff_destination($u->ID));
    }
    public function test_patient_and_unassigned_account_are_refused(): void {
        foreach(['cpms_patient','subscriber'] as $role){$u=get_userdata(self::factory()->user->create(['role'=>$role]));self::assertFalse(PortalLogin::is_authorized($u->ID,'staff'));self::assertSame('',PortalLogin::staff_destination($u->ID));self::assertSame(admin_url(),PortalLogin::wordpress_destination(admin_url(),'',$u));}
    }
}
