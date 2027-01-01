<?php
/**
 * CPMS-20261224-219 — browser fixture for the refund-dialog lanes of the
 * Browser finance consent job. Runs AFTER the existing consent checks, so the
 * extra rows leave their debt/report expectations unchanged.
 *
 * Run with: wp eval-file tests/browser/seed-refund-dialog-219.php --path="$WP_DIR"
 *
 * Shape: one accountant with the refund capability, one partial invoice for
 * the existing patient and four captured 1,000,000-rial payments. Each refund
 * dialog scenario uses its own payment so the 1280 and 390 passes do not share
 * money state.
 */
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;

global $wpdb;

$cpms_now         = App::db()->nowUtcSql();
$cpms_tehran_noon = ( new DateTimeImmutable( 'today', new DateTimeZone( 'Asia/Tehran' ) ) )
	->setTime( 12, 0, 0 )
	->setTimezone( new DateTimeZone( 'UTC' ) )
	->format( 'Y-m-d H:i:s' );

if ( ! function_exists( 'cpms219_insert' ) ) {
	function cpms219_insert( string $table, array $data ): int {
		global $wpdb;
		$result = $wpdb->insert( $wpdb->prefix . $table, $data );
		if ( false === $result ) {
			throw new RuntimeException( 'seed219 insert failed for ' . $table . ': ' . $wpdb->last_error );
		}
		return (int) $wpdb->insert_id;
	}
}

$cpms_clinic = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}cpms_clinics WHERE slug = 'clinic179' LIMIT 1" );
$cpms_patient = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}cpms_patients WHERE mrn = 'M179-1' LIMIT 1" );
$cpms_visit = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}cpms_visits ORDER BY id LIMIT 1" );
$cpms_manager = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->users} WHERE user_login = 'fin179_clinic_manager' LIMIT 1" );
if ( $cpms_clinic <= 0 || $cpms_patient <= 0 || $cpms_visit <= 0 || $cpms_manager <= 0 ) {
	throw new RuntimeException( 'seed219: the 179 fixture is missing' );
}

$cpms_user_login = 'fin219_refunder';
$cpms_user = get_user_by( 'login', $cpms_user_login );
if ( ! $cpms_user ) {
	$cpms_user_id = (int) wp_create_user( $cpms_user_login, 'Acceptance-2026!', $cpms_user_login . '@browser219.local' );
	get_userdata( $cpms_user_id )->set_role( RolesAndCapabilities::ROLE_ACCOUNTANT );
} else {
	$cpms_user_id = (int) $cpms_user->ID;
}
App::membership_service()->create_membership( $cpms_clinic, $cpms_user_id, RolesAndCapabilities::ROLE_ACCOUNTANT );

$cpms_invoice = cpms219_insert(
	'cpms_invoices',
	array(
		'clinic_id'            => $cpms_clinic,
		'invoice_number'       => 'INV219-A',
		'patient_id'           => $cpms_patient,
		'visit_id'             => $cpms_visit,
		'status'               => 'partial',
		'subtotal'             => '4000400.00',
		'total'                => '4000400.00',
		'currency'             => 'IRR',
		'paid_amount'          => '4000000.00',
		'balance'              => '400.00',
		'issued_by_wp_user_id' => $cpms_manager,
		'created_at'           => $cpms_now,
		'updated_at'           => $cpms_now,
	)
);
cpms219_insert(
	'cpms_invoice_items',
	array(
		'invoice_id'  => $cpms_invoice,
		'description' => 'ویزیت ۲۱۹',
		'quantity'    => '1.00',
		'unit_price'  => '4000400.00',
		'amount'      => '4000400.00',
	)
);

$cpms_payments = array();
for ( $i = 1; $i <= 4; $i++ ) {
	$number = 'PAY219-A' . $i;
	$cpms_payments[ $number ] = cpms219_insert(
		'cpms_payments',
		array(
			'clinic_id'              => $cpms_clinic,
			'patient_id'             => $cpms_patient,
			'invoice_id'             => $cpms_invoice,
			'payment_number'         => $number,
			'amount'                 => '1000000.00',
			'method'                 => 'cash',
			'idempotency_key'        => 'idem219-' . strtolower( $number ),
			'status'                 => 'captured',
			'refunded_amount'        => '0.00',
			'paid_at'                => $cpms_tehran_noon,
			'received_by_wp_user_id' => $cpms_manager,
			'created_at'             => $cpms_now,
		)
	);
}

echo 'SEED219 ' . wp_json_encode(
	array(
		'clinic'   => $cpms_clinic,
		'invoice'  => $cpms_invoice,
		'user'     => $cpms_user_login,
		'payments' => $cpms_payments,
	)
) . "\n";
