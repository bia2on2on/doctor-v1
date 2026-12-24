<?php
namespace ClinicCore\Tests\Integration;
use ClinicCore\Admin\CpmsDashboard;
use ClinicCore\Auth\RolesAndCapabilities as Caps;
use ClinicCore\Bootstrap\App;
use ClinicCore\Application\Finance\FinanceException;
use WP_UnitTestCase;
final class ManagerDashboardTest extends WP_UnitTestCase {
    public function test_midnight_in_tehran(): void {
        self::assertSame(['2026-12-25','2026-12-24 20:30:00','2026-12-25 20:30:00'], CpmsDashboard::day_bounds('Asia/Tehran',new \DateTimeImmutable('2026-12-24T21:00:00Z')));
    }
    public function test_upgrade_read_without_capture(): void {
        $role=get_role('cpms_manager'); $role->remove_cap(Caps::FINANCE_READ); Caps::register();
        self::assertTrue(get_role('cpms_manager')->has_cap(Caps::FINANCE_READ));
        $id=self::factory()->user->create(['role'=>'cpms_manager']); cpms_test_seed_membership($id,1,'cpms_manager');
        try { App::financeService()->recordPayment($id,1,['amount'=>5],'test-capture'); self::fail('Capture succeeded'); } catch (FinanceException $e) { self::assertSame(403,$e->httpStatus); }
    }
    public function test_income_and_clinic_selection(): void {
        $id=self::factory()->user->create(['role'=>'cpms_manager']); cpms_test_seed_membership($id,1,'cpms_manager'); wp_set_current_user($id);
        $old=$_GET; try { $_GET['clinic_id']='1'; ob_start(); CpmsDashboard::render(); $own=ob_get_clean(); self::assertStringContainsString('دریافتی خالص امروز',$own);
        $_GET['clinic_id']='999999'; ob_start(); CpmsDashboard::render(); $foreign=ob_get_clean(); self::assertStringNotContainsString('دریافتی خالص امروز',$foreign);
        $_GET['clinic_id']='1'; update_option(Caps::OPTION_OVERRIDE,['cpms_manager'=>[Caps::CONFIG]]); Caps::register(); wp_set_current_user(0); wp_set_current_user($id); ob_start(); CpmsDashboard::render(); $denied=ob_get_clean(); self::assertStringNotContainsString('دریافتی خالص امروز',$denied);
        } finally { $_GET=$old; delete_option(Caps::OPTION_OVERRIDE); Caps::register(); }
    }
    public function test_only_selected_clinic_doctors_and_schedule_links_are_visible(): void {
        global $wpdb;
        $id=self::factory()->user->create(['role'=>'cpms_manager']);
        $now=App::db()->nowUtcSql();
        $org=(int)$wpdb->get_var("SELECT organization_id FROM {$wpdb->prefix}cpms_clinics WHERE id=1");
        self::assertSame(1,$wpdb->insert($wpdb->prefix.'cpms_clinics',['name'=>'Other Practice','slug'=>'dash014-other','organization_id'=>$org,'timezone'=>'Asia/Tehran','created_at'=>$now,'updated_at'=>$now]));
        $other=(int)$wpdb->insert_id;
        foreach ([1=>'Local clinician',$other=>'Other clinician'] as $clinic=>$name) {
            self::assertSame(1,$wpdb->insert($wpdb->prefix.'cpms_clinicians',['clinic_id'=>$clinic,'full_name'=>$name,'created_at'=>$now,'updated_at'=>$now]));
            cpms_test_seed_membership($id,$clinic,'cpms_manager');
        }
        wp_set_current_user($id); $old=$_GET;
        try {
            unset($_GET['clinic_id']); ob_start(); CpmsDashboard::render(); $prompt=ob_get_clean();
            self::assertStringContainsString('شما به چند مطب دسترسی دارید',$prompt);
            self::assertStringNotContainsString('دریافتی خالص امروز',$prompt);
            foreach ([1=>['Local clinician','Other clinician'],$other=>['Other clinician','Local clinician']] as $clinic=>$labels) {
                $_GET['clinic_id']=(string)$clinic; ob_start(); CpmsDashboard::render(); $html=ob_get_clean();
                self::assertStringContainsString($labels[0],$html); self::assertStringNotContainsString($labels[1],$html);
            }
        } finally { $_GET=$old; }
    }
}
