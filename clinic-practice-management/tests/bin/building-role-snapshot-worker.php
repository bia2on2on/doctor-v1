<?php
declare(strict_types=1);
use ClinicCore\Bootstrap\App;
if ('cli' !== PHP_SAPI || $argc !== 6 || !is_file((string)getenv('WP_TESTS_CONFIG_FILE_PATH'))) exit(2);
require getenv('WP_TESTS_CONFIG_FILE_PATH');
if (!isset($table_prefix) || !str_starts_with($table_prefix,'wptests_')) exit(2);
define('WP_USE_THEMES',false);define('DISABLE_WP_CRON',true);$boot=rtrim((string)constant('ABSPATH'),'/').'/wp-settings.php';if(!is_file($boot))exit(2);require $boot;global $wpdb;require dirname(__DIR__,2).'/vendor/autoload.php';
[$self,$clinic,$manager,$target,$mid,$key]=$argv;wp_set_current_user((int)$manager);$other=new wpdb(constant('DB_USER'),constant('DB_PASSWORD'),constant('DB_NAME'),constant('DB_HOST'));$table=$wpdb->prefix.'cpms_clinic_memberships';$changed=false;$errors=[];$count=0;$limit=(int)getenv('B1_CONFLICTS');$attempt_fired=false;$audit_count=static fn()=>(int)$other->get_var($other->prepare('SELECT COUNT(*) FROM '.$wpdb->prefix.'cpms_audit_logs WHERE clinic_id=%d',(int)$clinic));$initial=$audit_count();
$first=$wpdb->get_var('SELECT CONNECTION_ID()');$second=$other->get_var('SELECT CONNECTION_ID()');$before=$wpdb->get_var('SELECT @@tx_isolation');$snapshot=(bool)$wpdb->get_row("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'");
if($snapshot && false===$wpdb->query('SET SESSION innodb_snapshot_isolation=ON'))exit(3);
add_filter('query',static function($sql)use(&$count,$limit,&$changed,&$errors,&$attempt_fired,$wpdb,$other,$table,$mid){if(trim($sql)==='/*cpms*/ COMMIT'||trim($sql)==='/*cpms*/ ROLLBACK')$attempt_fired=false;if($wpdb->last_error)$errors[]=$wpdb->__get('dbh')->errno;if(!$attempt_fired && $count<$limit && trim($sql)==='/*cpms*/ SAVEPOINT cpms_sp_nested_1'){$attempt_fired=true;$changed=true;++$count;if(1!==$other->update($table,['role_key'=>$count===1?'cpms_accountant':'cpms_secretary'],['id'=>(int)$mid]))throw new RuntimeException('fixture update failed');}return $sql;});
$result=App::management_portal_service()->assign_custom_role((int)$manager,(int)$clinic,(int)$target,$key);$stored=$other->get_var($other->prepare("SELECT role_key FROM {$table} WHERE id=%d",(int)$mid));$after=$wpdb->get_var('SELECT @@tx_isolation');echo "\nB1_RESULT ",wp_json_encode(compact('first','second','before','after','snapshot','stored','errors','changed')+['ok'=>$result['ok'],'audit_delta'=>$audit_count()-$initial]);
