<?php
namespace ClinicCore\Tests\Integration;
use ClinicCore\Admin\PluginOwnedPages as Pages;
use ClinicCore\Frontend\StaffPortalShell;
use WP_UnitTestCase;
final class PluginOwnedPagesTest extends WP_UnitTestCase {
    private function login(string $role,bool $member):int { $id=self::factory()->user->create(['role'=>$role]);if($member)cpms_test_seed_membership($id,1,$role);wp_set_current_user($id);return $id; }
    private function runAction(string $op,string $kind,int $clinic=0,int $id=0,int $replacement=0,string $title='نمونه') {return Pages::change($op,$kind,$clinic,$id,$replacement,$title,wp_create_nonce(Pages::nonce_key($op,$kind,$clinic,$id)));}
    public function test_clinic_rights_nonce_and_non_owned_page():void {
        $this->login('cpms_manager',true);self::assertFalse(current_user_can('edit_pages'));$p=$this->runAction('create','booking',1);self::assertIsInt($p);self::assertSame('[cpms_public_booking clinic_id="1"]',get_post($p)->post_content);
        foreach(['','bad'] as $nonce) self::assertWPError(Pages::change('rename','booking',1,$p,0,'بدون مجوز',$nonce));
        self::assertWPError($this->runAction('rename','booking',2,$p));$ordinary=self::factory()->post->create(['post_type'=>'page']);self::assertWPError($this->runAction('trash','booking',1,$ordinary));self::assertSame($p,$this->runAction('rename','booking',1,$p,0,'نام تازه'));self::assertSame('نام تازه',get_post($p)->post_title);
        $this->login('cpms_secretary',true);self::assertWPError($this->runAction('trash','booking',1,$p));$this->login('cpms_manager',true);self::assertSame($p,$this->runAction('trash','booking',1,$p));self::assertSame('trash',get_post_status($p));self::assertFalse((new \ClinicCore\Application\Clinic\PublicClinicDirectory())->is_listed(1));
    }
    public function test_site_admin_without_membership_must_choose_same_portal_first():void {
        $old=StaffPortalShell::ensure_portal_page();$this->login('cpms_manager',true);self::assertWPError($this->runAction('prepare','staff',0,$old));$this->login('administrator',false);self::assertSame([],\ClinicCore\Admin\AdminClinicSelector::choices(get_current_user_id(),'cpms_config'));$next=$this->runAction('prepare','staff',0,$old);self::assertIsInt($next);self::assertSame($old,(int)get_option(StaffPortalShell::PAGE_OPTION));$foreign=\ClinicCore\Frontend\PatientPortalShell::ensure_portal_page();foreach([0,$old,$foreign,self::factory()->post->create(['post_type'=>'page'])] as $bad)self::assertWPError($this->runAction('replace_trash','staff',0,$old,$bad));self::assertSame('publish',get_post_status($old));self::assertSame($next,$this->runAction('replace_trash','staff',0,$old,$next));self::assertSame('trash',get_post_status($old));self::assertSame(get_permalink($next),StaffPortalShell::portal_url());
    }
    public function test_adopted_page_remains_published():void {
        $this->login('administrator',false);$p=self::factory()->post->create(['post_type'=>'page','post_status'=>'publish']);update_option(StaffPortalShell::PAGE_OPTION,$p);$next=$this->runAction('prepare','staff',0,$p);self::assertIsInt($next);self::assertWPError($this->runAction('replace_trash','staff',0,$p,$next));self::assertWPError($this->runAction('rename','staff',0,$p));self::assertSame($next,$this->runAction('replace','staff',0,$p,$next));self::assertSame('publish',get_post_status($p));self::assertSame('',get_post_meta($p,'cpms_created_page',true));
    }
    private function consent(int $clinic, bool $on, ?string $nonce = null): ?bool {
        $original = $_POST;
        try {
            $_POST = ['cpms_public_listing_save'=>'1', 'cpms_public_listing_nonce'=>$nonce ?? wp_create_nonce('cpms_public_listing_'.$clinic)];
            if ($on) $_POST['cpms_public_listing_enabled']='1';
            return \ClinicCore\Admin\PublicListingAdminAction::maybe_save($clinic,get_current_user_id());
        } finally { $_POST=$original; }
    }
    public function test_consent_actor_clinic_and_nonce(): void {
        $manager=$this->login('cpms_manager',true);
        $directory=new \ClinicCore\Application\Clinic\PublicClinicDirectory();
        self::assertTrue($this->consent(1,true)); self::assertTrue($directory->is_listed(1));
        foreach (['','bad',wp_create_nonce('cpms_public_listing_2')] as $nonce) self::assertFalse($this->consent(1,false,$nonce));
        $admin=$this->login('administrator',false); self::assertFalse($this->consent(1,false));
        cpms_test_seed_membership($admin,1,'cpms_manager'); self::assertTrue($this->consent(1,false));
        self::assertFalse($directory->is_listed(1));
        foreach (['cpms_doctor','cpms_secretary','cpms_assistant'] as $role) {
            $this->login($role,true); self::assertFalse($this->consent(1,true));
        }
        $db=\ClinicCore\Bootstrap\App::db(); $now=$db->nowUtcSql();
        $org=(int)$db->fetchValue('SELECT organization_id FROM '.$db->table('cpms_clinics').' WHERE id = %d',[1]);
        self::assertTrue($db->insert('cpms_clinics',['organization_id'=>$org,'name'=>'Other','slug'=>'consent-other','timezone'=>'Asia/Tehran','status'=>'active','created_at'=>$now,'updated_at'=>$now]));
        $other=(int)$db->fetchValue('SELECT id FROM '.$db->table('cpms_clinics').' WHERE slug = %s',['consent-other']);
        wp_set_current_user($manager); self::assertFalse($this->consent($other,true)); self::assertFalse($directory->is_listed($other));
        self::assertTrue($db->insert('cpms_organization_memberships',['organization_id'=>$org,'wp_user_id'=>$manager,'role_key'=>'organization_manager','status'=>'active','created_by_wp_user_id'=>$admin,'created_at'=>$now,'updated_at'=>$now]));
        self::assertFalse($this->consent(1,true)); self::assertFalse($directory->is_listed(1));
    }
}
