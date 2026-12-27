<?php
namespace ClinicCore\Tests\Integration;
use ClinicCore\Admin\P3PracticeSettings as Sms;
use ClinicCore\Admin\P3SystemRetention as System;
use ClinicCore\Admin\P3BuildingPractices as Buildings;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;
require_once __DIR__.'/Fixtures/IranV1Fixture.php';
final class P3SettingsTest extends WP_UnitTestCase {
    use RealTableMigrations;
    use Fixtures\IranV1Fixture;
    protected function setUp(): void {parent::setUp(); $this->withRealTables(function(){ $this->iv1_boot(); });}
    public function test_clinic_retention_is_opt_in_scoped_and_terminal_only(): void {
        $org=$this->iv1_org(); $a=$this->iv1_clinic($org);$b=$this->iv1_clinic($org);
        $manager=$this->iv1_user('cpms_manager'); $this->iv1_membership($manager,$a,'cpms_manager'); wp_set_current_user($manager);
        $db=App::db(); $old=gmdate('Y-m-d H:i:s',time()-100*DAY_IN_SECONDS);
        foreach ([[$a,'SENT',null,$old],[$a,'QUEUED',null,$old],[$a,'SENT',str_repeat('a',64),$old],[$b,'SENT',null,$old],[$a,'SENT',null,$db->nowUtcSql()]] as [$clinic,$status,$key,$date]) {
            self::assertTrue($db->insert('cpms_sms_messages',['clinic_id'=>$clinic,'event'=>'test','recipient'=>'09000000000','message'=>'test','status'=>$status,'dedupe_key'=>$key,'created_at'=>$date]));
        }
        self::assertSame(0,Sms::cleanup($a));
        self::assertFalse(Sms::save($a,'bad',5,3,7)); self::assertFalse(Sms::save($b,wp_create_nonce('cpms_p3_sms_'.$b),5,3,7));
        $nonce=wp_create_nonce('cpms_p3_sms_'.$a);self::assertFalse(Sms::save($a,$nonce,0,3,7)); self::assertTrue(Sms::save($a,$nonce,6,2,7));
        self::assertSame(1,Sms::cleanup($a));self::assertSame(0,Sms::cleanup($a)); self::assertTrue(Sms::save($a,$nonce,6,2,0));self::assertFalse(wp_next_scheduled('cpms_practice_sms_archive_tick',[$a]));
        self::assertFalse(System::save('operations',365,wp_create_nonce('cpms_system_days_operations')));
        $this->iv1_membership($u=$this->iv1_user('cpms_secretary','secretary'),$a,'cpms_secretary');wp_set_current_user($u);self::assertFalse(Sms::save($a,wp_create_nonce('cpms_p3_sms_'.$a),5,3,7));
        wp_set_current_user($this->iv1_user('administrator','site'));self::assertFalse(Sms::save($a,wp_create_nonce('cpms_p3_sms_'.$a),5,3,7));self::assertFalse(System::save('operations',365,'bad'));self::assertTrue(System::save('operations',365,wp_create_nonce('cpms_system_days_operations')));
    }
    public function test_building_list_refuses_foreign_and_revoked_membership(): void {
        $org=$this->iv1_org();$other=$this->iv1_org();$db=App::db();$now=$db->nowUtcSql();
        foreach ([$org,$other] as $oid) {
            $actors[$oid]=$this->iv1_user('subscriber','org'.$oid);$u=$actors[$oid];self::assertTrue($db->insert('cpms_organization_memberships',['organization_id'=>$oid,'wp_user_id'=>$u,'role_key'=>'organization_manager','status'=>'active','created_by_wp_user_id'=>$u,'created_at'=>$now,'updated_at'=>$now]));wp_set_current_user($u);
            App::facility_setup_service()->start($u,$oid,'other','medical_building','ساختمان');
        }
        wp_set_current_user($actors[$org]);self::assertSame([$org],array_map('intval',array_column(Buildings::buildings(),'id')));
        $db->query('UPDATE '.$db->table('cpms_organization_memberships')." SET status='suspended' WHERE organization_id=%d AND wp_user_id=%d",[$org,$actors[$org]]);self::assertSame([],Buildings::buildings());
    }
}
