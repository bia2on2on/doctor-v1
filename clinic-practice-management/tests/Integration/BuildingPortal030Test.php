<?php
namespace ClinicCore\Tests\Integration;
use ClinicCore\Admin\P3BuildingPractices as Building;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\CustomRoleRepository;
use WP_UnitTestCase;
require_once __DIR__.'/Fixtures/IranV1Fixture.php';
final class BuildingPortal030Test extends WP_UnitTestCase {
    use RealTableMigrations;
    use Fixtures\IranV1Fixture;
    private ?int $b1ClinicId=null;
    private ?int $b1OrgId=null;
    private array $b1UserIds=[];
    protected function setUp():void {parent::setUp();$this->withRealTables(function(){ $this->iv1_boot(); });}
    protected function tearDown():void {
        // The snapshot test must COMMIT so the child worker process can see the
        // committed fixture rows; that COMMIT also ends the WP test transaction,
        // so the rollback in parent::tearDown() cannot remove them afterwards.
        // Delete only this test's committed tenant here (same pattern as
        // AuditAppendConcurrencyTest::tearDown); a leftover clinic would break
        // the single-clinic assumption of every later test in the suite.
        // FIX-SCOPE-2 item 4: each fixture piece is cleaned up independently
        // (org-only / user-only partial creation included); the audit sequence
        // is rewound ONLY when the deleted clinic rows are verified to be the
        // chain tail with the seq head consistent — a mid-chain deletion or a
        // seq/head mismatch is reported, never silently repaired (the former
        // unconditional `seq = MAX(id)` hid exactly those); and every table
        // the cleanup touches is asserted residue-free after COMMIT.
        // Violations are collected so cleanup always runs to completion
        // before the assertion fires (AuditAppendConcurrencyTest's rule).
        $violations=[];
        $clinic=$this->b1ClinicId;$org=$this->b1OrgId;$userIds=$this->b1UserIds;
        if($clinic!==null||$org!==null||$userIds!==[]){
            global $wpdb;$p=$wpdb->prefix;
            $seqBefore=null;$maxBefore=null;$clinicAuditMin=null;
            if($clinic!==null){
                $seqBefore=(int)$wpdb->get_var('SELECT last_audit_id FROM '.$p.'cpms_audit_seq WHERE id = 1');
                $maxBefore=(int)$wpdb->get_var('SELECT COALESCE(MAX(id),0) FROM '.$p.'cpms_audit_logs');
                $minAudit=$wpdb->get_var($wpdb->prepare('SELECT MIN(id) FROM '.$p.'cpms_audit_logs WHERE clinic_id=%d',$clinic));
                $clinicAuditMin=$minAudit===null?null:(int)$minAudit;
                if($seqBefore!==$maxBefore){$violations[]='audit seq head mismatch before cleanup: seq='.$seqBefore.' max='.$maxBefore;}
            }
            $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
            if($clinic!==null){
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_membership_capabilities WHERE membership_id IN (SELECT id FROM '.$p.'cpms_clinic_memberships WHERE clinic_id=%d)',$clinic));
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_membership_locations WHERE membership_id IN (SELECT id FROM '.$p.'cpms_clinic_memberships WHERE clinic_id=%d)',$clinic));
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_custom_role_capabilities WHERE role_def_id IN (SELECT id FROM '.$p.'cpms_custom_role_defs WHERE clinic_id=%d)',$clinic));
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_audit_logs WHERE clinic_id=%d',$clinic));
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_custom_role_defs WHERE clinic_id=%d',$clinic));
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_clinic_memberships WHERE clinic_id=%d',$clinic));
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_locations WHERE clinic_id=%d',$clinic));
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_clinics WHERE id=%d',$clinic));
            }
            if($org!==null){
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_organization_memberships WHERE organization_id=%d',$org));
                $wpdb->query($wpdb->prepare('DELETE FROM '.$p.'cpms_organizations WHERE id=%d',$org));
            }
            $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
            foreach($userIds as $uid){$wpdb->delete($wpdb->usermeta,['user_id'=>$uid],['%d']);$wpdb->delete($wpdb->users,['ID'=>$uid],['%d']);}
            // Audit sequence: rewind only a verified tail deletion under a
            // consistent head; anything else is a chain problem to REPORT.
            if($clinic!==null&&$clinicAuditMin!==null){
                $maxAfter=(int)$wpdb->get_var('SELECT COALESCE(MAX(id),0) FROM '.$p.'cpms_audit_logs');
                if($maxAfter>=$clinicAuditMin){$violations[]='clinic audit rows were not the chain tail (min deleted='.$clinicAuditMin.', remaining max='.$maxAfter.'); seq left untouched';}
                elseif($seqBefore===$maxBefore){$wpdb->query($wpdb->prepare('UPDATE '.$p.'cpms_audit_seq SET last_audit_id=%d WHERE id = 1',$maxAfter));}
            }
            // Like AuditAppendConcurrencyTest::tearDown: COMMIT the removal so the
            // WP test rollback in parent::tearDown() cannot resurrect the rows.
            $wpdb->query('COMMIT');
            $this->b1ClinicId=null;$this->b1OrgId=null;$this->b1UserIds=[];
            // Residue assertions: nothing this test committed may survive.
            $counts=[];
            if($clinic!==null){
                $counts['clinics']=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$p.'cpms_clinics WHERE id=%d',$clinic));
                $counts['clinic_memberships']=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$p.'cpms_clinic_memberships WHERE clinic_id=%d',$clinic));
                $counts['custom_role_defs']=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$p.'cpms_custom_role_defs WHERE clinic_id=%d',$clinic));
                $counts['audit_logs']=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$p.'cpms_audit_logs WHERE clinic_id=%d',$clinic));
            }
            if($org!==null){
                $counts['organizations']=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$p.'cpms_organizations WHERE id=%d',$org));
                $counts['organization_memberships']=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$p.'cpms_organization_memberships WHERE organization_id=%d',$org));
            }
            foreach($userIds as $uid){
                $counts['users']=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$wpdb->users.' WHERE ID=%d',$uid));
                $counts['usermeta']=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.$wpdb->usermeta.' WHERE user_id=%d',$uid));
                if($counts['users']!==0){$violations[]='residue: users#'.$uid.'='.$counts['users'];}
                if($counts['usermeta']!==0){$violations[]='residue: usermeta#'.$uid.'='.$counts['usermeta'];}
                unset($counts['users'],$counts['usermeta']);
            }
            foreach($counts as $what=>$n){if($n!==0){$violations[]='residue: '.$what.'='.$n;}}
        }
        parent::tearDown();
        self::assertSame([],$violations,'BuildingPortal030 cleanup violations: '.implode('; ',$violations));
    }
    public function test_building_rename_uses_org_authority_without_clinic_membership():void {
        $db=App::db();$now=$db->nowUtcSql();$org=$this->iv1_org();$clinic=$this->iv1_clinic($org);$foreign=$this->iv1_clinic($this->iv1_org());$actor=$this->iv1_user('subscriber','building');
        self::assertTrue($db->insert('cpms_organization_memberships',['organization_id'=>$org,'wp_user_id'=>$actor,'role_key'=>'organization_manager','status'=>'active','created_by_wp_user_id'=>$actor,'created_at'=>$now,'updated_at'=>$now]));
        wp_set_current_user($actor);App::facility_setup_service()->start($actor,$org,'other','medical_building','ساختمان');
        $nonce=static fn($c)=>wp_create_nonce('cpms_building_name_'.$org.'_'.$c);
        self::assertFalse(Building::rename($org,$foreign,'نام',$nonce($foreign))); self::assertFalse(Building::rename($org,$clinic,'نام','bad'));
        self::assertTrue(Building::rename($org,$clinic,'نام تازه',$nonce($clinic))); self::assertSame('نام تازه',App::clinicRepository()->find($clinic)['name']);
        self::assertNull(App::membership_service()->active_membership_for($clinic,$actor));
        foreach(['cpms_manager','cpms_doctor','cpms_secretary','subscriber'] as $role){$u=$this->iv1_user($role,$role);$this->iv1_membership($u,$clinic,$role);wp_set_current_user($u);self::assertFalse(Building::rename($org,$clinic,'نادرست',$nonce($clinic)));}
    }
    public function test_tehran_month_includes_first_and_last_day(): void {
        foreach ([['۱۴۰۳/۱۲','2025-02-18 20:30:00','2025-03-20 20:30:00','اسفند ۱۴۰۳'],['۱۴۰۴/۱۲','2026-02-19 20:30:00','2026-03-20 20:30:00','اسفند ۱۴۰۴'],['۱۴۰۴/۰۱','2025-03-20 20:30:00','2025-04-20 20:30:00','فروردین ۱۴۰۴']] as [$month,$first,$end,$label]) {
            self::assertSame([$first,$end,$label],\ClinicCore\Admin\BuildingMonth::period($month));
        }
    }
    public function test_practice_grants_and_staff_decisions(): void {
        $db=App::db(); $org=$this->iv1_org(); $clinic=$this->iv1_clinic($org); $other=$this->iv1_clinic($this->iv1_org());
        $actor=$this->iv1_user('subscriber','origin'); $manager=$this->iv1_user('cpms_manager','owner'); $this->iv1_membership($manager,$clinic,'cpms_manager');
        $now=$db->nowUtcSql(); self::assertTrue($db->insert('cpms_organization_memberships',['organization_id'=>$org,'wp_user_id'=>$actor,'role_key'=>'organization_manager','status'=>'active','created_by_wp_user_id'=>$actor,'created_at'=>$now,'updated_at'=>$now]));
        wp_set_current_user($actor);App::facility_setup_service()->start($actor,$org,'other','medical_building','ساختمان');
        $run=static function($user,$op,$data=[],$nonce=null)use($org,$clinic){wp_set_current_user($user);return \ClinicCore\Admin\BuildingPracticeActions::execute($org,$clinic,$op,$nonce??wp_create_nonce("cpms_b1_{$op}_{$org}_{$clinic}"),$data+['month'=>'۱۴۰۵/۰۹']);};
        $denied=static function($call){try{$call();}catch(\RuntimeException){self::assertTrue(true);return;}self::fail('Expected refusal');};
        $denied(fn()=>$run($actor,'totals'));$denied(fn()=>$run($actor,'grant'));$denied(fn()=>$run($manager,'grant',[],'bad'));
        foreach(['cpms_manager','cpms_doctor','cpms_secretary','subscriber'] as $role){$u=$this->iv1_user($role,'matrix'.$role);$this->iv1_membership($u,$role==='cpms_manager'?$other:$clinic,$role);$denied(fn()=>$run($u,'grant'));}
        $run($manager,'grant');self::assertSame(['net'],array_keys($run($actor,'totals')));$stranger=$this->iv1_user('subscriber','foreignbuilding');$denied(fn()=>$run($stranger,'totals'));$run($manager,'revoke');$denied(fn()=>$run($actor,'totals'));
        $table=$db->table('cpms_building_staff_requests');$denied(fn()=>$run($actor,'request',['name'=>'نام','role'=>'manager','contact'=>'wrong@example.test']));
        foreach(['cancel','reject','approve','approve'] as $index=>$decision){$role=$index===3?'doctor':'secretary';$email='fixture'.$index.'@example.test';$run($actor,'request',['name'=>'نمونه','role'=>$role,'contact'=>$email]);self::assertFalse(get_user_by('email',$email));$id=(int)$db->fetchValue("SELECT id FROM {$table} WHERE clinic_id=%d AND contact=%s",[$clinic,$email]);self::assertGreaterThan(0,$id);$data=['request_id'=>$id];$denied(fn()=>$run($actor,'approve',$data));$run($decision==='cancel'?$actor:$manager,$decision,$data);$denied(fn()=>$run($manager,'approve',$data));if($decision==='approve'){$user=get_user_by('email',$email);self::assertInstanceOf(\WP_User::class,$user);self::assertSame('cpms_'.$role,App::membership_service()->active_membership_for($clinic,$user->ID)['role_key']);}else{self::assertFalse(get_user_by('email',$email));}}
        foreach(['request'=>4,'approve'=>2,'reject'=>1,'cancel'=>1,'grant'=>1,'revoke'=>1] as $op=>$count){self::assertSame($count,(int)$db->fetchValue('SELECT COUNT(*) FROM '.$db->table('cpms_audit_logs').' WHERE clinic_id=%d AND action=%s',[$clinic,'BUILDING_'.strtoupper($op)]));}self::assertNull(App::membership_service()->active_membership_for($clinic,$actor));
    }
    public function test_snapshot_conflict_restarts_portal_transaction_without_reducing_isolation():void {
        global $wpdb;
        $org=$this->iv1_org();$this->b1OrgId=$org;$clinic=$this->iv1_clinic($org);$this->b1ClinicId=$clinic;$manager=$this->iv1_user('cpms_manager','operator');$this->b1UserIds[]=$manager;$target=$this->iv1_user('subscriber','target');$this->b1UserIds[]=$target;$this->iv1_membership($manager,$clinic,'cpms_manager');$mid=$this->iv1_membership($target,$clinic,'cpms_secretary');
        wp_set_current_user($manager);$key='b1_'.bin2hex(random_bytes(3));(new CustomRoleRepository(App::db()))->define($clinic,$key,[],'نقش');
        self::assertNotFalse($wpdb->query('COMMIT'));
        // دو نشست مستقل باید ردیف‌های واقعی و ثبت‌شده را ببینند. فرایند فرزند وردپرس عادی را اجرا می‌کند.
        $command=[PHP_BINARY,dirname(__DIR__).'/bin/building-role-snapshot-worker.php',(string)$clinic,(string)$manager,(string)$target,(string)$mid,$key];
        $env=['PATH'=>getenv('PATH'),'WP_TESTS_CONFIG_FILE_PATH'=>getenv('WP_TESTS_CONFIG_FILE_PATH') ?: getenv('WP_TESTS_DIR').'/wp-tests-config.php'];
        foreach([1,2] as $limit){$env['B1_CONFLICTS']=(string)$limit;
        $p=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env);self::assertIsResource($p);
        $body=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);self::assertSame(0,proc_close($p),$errors);
        self::assertSame(1,substr_count($body,"\nB1_RESULT "));$r=json_decode(explode("\nB1_RESULT ",$body,2)[1],true);self::assertIsArray($r,$body);self::assertNotSame($r['first'],$r['second']);self::assertTrue($r['changed']);if($limit===2 && $r['snapshot']){self::assertFalse($r['ok']);self::assertSame('cpms_secretary',$r['stored']);self::assertSame(0,$r['audit_delta']);self::assertSame(2,count(array_filter($r['errors'],static fn($e)=>$e===1020)));}else{self::assertTrue($r['ok']);self::assertSame($key,$r['stored']);}self::assertSame($r['before'],$r['after']);
        if($r['snapshot'])self::assertContains(1020,$r['errors']);}
    }
}
