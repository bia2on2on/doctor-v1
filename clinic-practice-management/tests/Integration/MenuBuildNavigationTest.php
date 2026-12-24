<?php
namespace ClinicCore\Tests\Integration;
use ClinicCore\Admin\MenuNavigation;
use ClinicCore\Admin\SettingsAdmin;
use ClinicCore\Admin\SystemPage;
use WP_UnitTestCase;
final class MenuBuildNavigationTest extends WP_UnitTestCase {
    private function login(string $role): void {
        $id=self::factory()->user->create(['role'=>$role]); cpms_test_seed_membership($id,1,$role); wp_set_current_user($id);
    }
    public function test_menu_checks_the_registered_capability(): void {
        foreach (['cpms_manager'=>true,'cpms_accountant'=>true,'subscriber'=>false] as $role=>$expected) {
            $this->login($role);
            self::assertSame($expected,MenuNavigation::eligible('cpms-finance'));
            self::assertSame($role==='cpms_manager',MenuNavigation::eligible('cpms-settings'));
        }
    }
    public function test_system_sections_isolate_forms_and_keep_the_old_route(): void {
        $this->login('cpms_manager');$old=$_GET;
        try {foreach(['backup'=>'cpms_backup_run','license'=>'cpms_license_activate','update'=>'cpms_update_check','status'=>'سازگاری میزبان',''=>'cpms_backup_run'] as $section=>$mark){$_GET=['page'=>'cpms-system','clinic_id'=>'1','section'=>$section]; ob_start();SystemPage::render();$html=ob_get_clean();self::assertStringContainsString($mark,$html); if($section!=='backup'&&$section!=='')self::assertStringNotContainsString('name="action" value="cpms_backup_run"',$html);if($section==='backup'){self::assertStringContainsString('admin-post.php',$html);self::assertStringContainsString('name="_wpnonce"',$html);self::assertNotFalse(has_action('admin_post_cpms_backup_run'));}}} finally{$_GET=$old;}
    }
    public function test_sibling_links_mark_current_and_keep_clinic(): void {
        $this->login('cpms_manager');ob_start();MenuNavigation::sibling_links(['مجوز'=>'admin.php?page=cpms-system&section=license','پشتیبان‌گیری'=>'admin.php?page=cpms-system&section=backup'],'مجوز',1);$html=ob_get_clean();self::assertSame(1,substr_count($html,'aria-current="page"'));self::assertSame(2,substr_count($html,'clinic_id=1'));self::assertStringContainsString('section=backup',$html);
    }
    public function test_sms_has_a_visible_without_script_save_notice(): void {
        $this->login('cpms_manager');$old=$_GET;
        try {$_GET=['page'=>'cpms-settings','tab'=>'sms','clinic_id'=>'1'];ob_start();SettingsAdmin::render();$html=ob_get_clean();self::assertMatchesRegularExpression('~<noscript>\s*<p[^>]*>برای ذخیرهٔ تنظیمات پیامک، جاوااسکریپت مرورگر را روشن کنید[.]</p>\s*</noscript>~u',$html);}finally{$_GET=$old;}
    }
    public function test_booking_section_shows_clinic_values_not_login_settings(): void {
        $this->login('cpms_manager');$old=$_GET;try{$_GET=['page'=>'cpms-settings','section'=>'booking','clinic_id'=>'1'];ob_start();SettingsAdmin::render();$html=ob_get_clean();self::assertStringContainsString('مدت هر نوبت',$html);self::assertStringNotContainsString('otp.ttl_sec',$html);self::assertStringNotContainsString('حجم هر فایل',$html);}finally{$_GET=$old;}
    }
}
