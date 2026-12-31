<?php
/**
 * CPMS-20261224-179 — browser fixture seed for the finance/consent acceptance job.
 *
 * Run with: wp eval-file tests/browser/seed-finance-consent.php --path="$WP_DIR"
 *
 * Fixture shape:
 * - one medical-building organization with one clinic and one location;
 * - Doctor A with an invoice total of 1200 and one captured payment of 700
 *   (invoice balance 500);
 * - Doctor B with captured payments 300 and 250 (invoice balance 200);
 * - one patient who owes both doctors (partial invoices);
 * - a clinic manager, a read-only clinic manager (payment correction denied),
 *   a building manager, and a dual-role manager (practice-manager membership
 *   plus organization membership);
 * - totals grant issued by the clinic manager; consent rows start empty;
 * - a secretary (fin179_secretary) for the debt screens;
 * - Doctor A has a waiting visit so the reception drawer has a live row;
 * - Doctor B has two earlier-day partial invoices (C: payment 140 of
 *   400, balance 260; D: payment 180 of 320, balance 140) for the
 *   correct/void checks; their invoice creation dates match those days;
 * - one pending doctor cooperation request from Doctor B for the
 *   refusal check.
 *
 * Payment timestamps sit at midday Asia/Tehran today so the totals month
 * chooser (current Persian month) picks the seeded payments up.
 */

use ClinicCore\Admin\BuildingPracticeActions;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;

global $wpdb;

$cpms_now         = App::db()->nowUtcSql();
$cpms_tehran_noon = ( new DateTimeImmutable( 'today', new DateTimeZone( 'Asia/Tehran' ) ) )
	->setTime( 12, 0, 0 )
	->setTimezone( new DateTimeZone( 'UTC' ) )
	->format( 'Y-m-d H:i:s' );

$cpms_tehran_noon_c = ( new DateTimeImmutable( 'today', new DateTimeZone( 'Asia/Tehran' ) ) )->modify( '-3 days' )
	->setTime( 12, 0, 0 )
	->setTimezone( new DateTimeZone( 'UTC' ) )
	->format( 'Y-m-d H:i:s' );
$cpms_tehran_noon_d = ( new DateTimeImmutable( 'today', new DateTimeZone( 'Asia/Tehran' ) ) )->modify( '-2 days' )
	->setTime( 12, 0, 0 )
	->setTimezone( new DateTimeZone( 'UTC' ) )
	->format( 'Y-m-d H:i:s' );

if ( ! function_exists( 'cpms179_user' ) ) {
	function cpms179_user( string $login, string $role ): int {
		$existing = get_user_by( 'login', $login );
		if ( $existing ) {
			return (int) $existing->ID;
		}
		$id = (int) wp_create_user( $login, 'Acceptance-2026!', $login . '@browser179.local' );
		get_userdata( $id )->set_role( $role );
		return $id;
	}
}

if ( ! function_exists( 'cpms179_insert' ) ) {
	function cpms179_insert( string $table, array $data ): int {
		global $wpdb;
		$result = $wpdb->insert( $wpdb->prefix . $table, $data );
		if ( false === $result ) {
			throw new RuntimeException( 'seed insert failed for ' . $table . ': ' . $wpdb->last_error );
		}
		return (int) $wpdb->insert_id;
	}
}

$cpms_org    = cpms179_insert(
	'cpms_organizations',
	array(
		'name'       => 'ساختمان براوو ۱۷۹',
		'slug'       => 'org179',
		'status'     => 'active',
		'created_at' => $cpms_now,
		'updated_at' => $cpms_now,
	)
);
$cpms_clinic = cpms179_insert(
	'cpms_clinics',
	array(
		'organization_id' => $cpms_org,
		'name'            => 'مطب براوو ۱۷۹',
		'slug'            => 'clinic179',
		'timezone'        => 'Asia/Tehran',
		'created_at'      => $cpms_now,
		'updated_at'      => $cpms_now,
	)
);
$cpms_loc    = cpms179_insert(
	'cpms_locations',
	array(
		'clinic_id'  => $cpms_clinic,
		'name'       => 'اصلی',
		'slug'       => 'loc179',
		'timezone'   => 'Asia/Tehran',
		'is_primary' => 1,
		'is_active'  => 1,
		'created_at' => $cpms_now,
		'updated_at' => $cpms_now,
	)
);

$cpms_doctor_a = cpms179_user( 'fin179_doctor_a', RolesAndCapabilities::ROLE_DOCTOR );
$cpms_doctor_b = cpms179_user( 'fin179_doctor_b', RolesAndCapabilities::ROLE_DOCTOR );
$cpms_cmgr     = cpms179_user( 'fin179_clinic_manager', RolesAndCapabilities::ROLE_MANAGER );
$cpms_readonly = cpms179_user( 'fin179_readonly_manager', RolesAndCapabilities::ROLE_MANAGER );
$cpms_bmgr     = cpms179_user( 'fin179_building_manager', 'subscriber' );
$cpms_dual     = cpms179_user( 'fin179_dual_manager', RolesAndCapabilities::ROLE_MANAGER );

$cpms_memberships = App::membership_service();
$cpms_memberships->create_membership( $cpms_clinic, $cpms_doctor_a, RolesAndCapabilities::ROLE_DOCTOR );
$cpms_memberships->create_membership( $cpms_clinic, $cpms_doctor_b, RolesAndCapabilities::ROLE_DOCTOR );
$cpms_memberships->create_membership( $cpms_clinic, $cpms_cmgr, RolesAndCapabilities::ROLE_MANAGER );
$cpms_readonly_membership = $cpms_memberships->create_membership( $cpms_clinic, $cpms_readonly, RolesAndCapabilities::ROLE_MANAGER );
foreach ( array( RolesAndCapabilities::INVOICE_CREATE, RolesAndCapabilities::INVOICE_ADJUST, RolesAndCapabilities::INVOICE_VOID, RolesAndCapabilities::PAYMENT_CREATE, RolesAndCapabilities::PAYMENT_VOID, RolesAndCapabilities::PAYMENT_REFUND, RolesAndCapabilities::PAYMENT_CORRECT ) as $cpms_readonly_cap ) {
	$cpms_memberships->set_capability( $cpms_readonly_membership, $cpms_readonly_cap, 'deny' );
}
$cpms_memberships->create_membership( $cpms_clinic, $cpms_dual, RolesAndCapabilities::ROLE_MANAGER );

$cpms_secretary = cpms179_user( 'fin179_secretary', RolesAndCapabilities::ROLE_SECRETARY );
$cpms_memberships->create_membership( $cpms_clinic, $cpms_secretary, RolesAndCapabilities::ROLE_SECRETARY );

$cpms_clinician_a = cpms179_insert(
	'cpms_clinicians',
	array(
		'clinic_id'  => $cpms_clinic,
		'wp_user_id' => $cpms_doctor_a,
		'full_name'  => 'دکتر الف براوو',
		'is_active'  => 1,
		'created_at' => $cpms_now,
		'updated_at' => $cpms_now,
	)
);
$cpms_clinician_b = cpms179_insert(
	'cpms_clinicians',
	array(
		'clinic_id'  => $cpms_clinic,
		'wp_user_id' => $cpms_doctor_b,
		'full_name'  => 'دکتر ب چارلی',
		'is_active'  => 1,
		'created_at' => $cpms_now,
		'updated_at' => $cpms_now,
	)
);

foreach ( array( $cpms_bmgr, $cpms_dual ) as $cpms_org_manager_id ) {
	cpms179_insert(
		'cpms_organization_memberships',
		array(
			'organization_id'       => $cpms_org,
			'wp_user_id'            => $cpms_org_manager_id,
			'role_key'              => 'organization_manager',
			'status'                => 'active',
			'created_by_wp_user_id' => $cpms_org_manager_id,
			'created_at'            => $cpms_now,
			'updated_at'            => $cpms_now,
		)
	);
}

wp_set_current_user( $cpms_bmgr );
App::facility_setup_service()->start( $cpms_bmgr, $cpms_org, 'other', 'medical_building', 'ساختمان' );
if ( ! App::facility_setup_service()->is_medical_building( $cpms_org ) ) {
	throw new RuntimeException( 'seed org did not resolve as a medical building' );
}

$cpms_patient = cpms179_insert(
	'cpms_patients',
	array(
		'clinic_id'  => $cpms_clinic,
		'mrn'        => 'M179-1',
		'first_name' => 'بیمار',
		'last_name'  => 'براوو',
		'mobile'     => '09120001790',
		'status'     => 'active',
		'created_at' => $cpms_now,
		'updated_at' => $cpms_now,
	)
);

$cpms_visit_a = cpms179_insert(
	'cpms_visits',
	array(
		'clinic_id'      => $cpms_clinic,
		'location_id'    => $cpms_loc,
		'clinician_id'   => $cpms_clinician_a,
		'patient_id'     => $cpms_patient,
		'appointment_id' => null,
		'source'         => 'walk_in',
		'status'         => 'waiting',
		'waiting_since'  => $cpms_tehran_noon,
		'visit_date'     => substr( $cpms_tehran_noon, 0, 10 ),
		'check_in_at'    => $cpms_tehran_noon,
		'active'         => 1,
		'created_at'     => $cpms_now,
		'updated_at'     => $cpms_now,
	)
);
$cpms_visit_b = cpms179_insert(
	'cpms_visits',
	array(
		'clinic_id'      => $cpms_clinic,
		'location_id'    => $cpms_loc,
		'clinician_id'   => $cpms_clinician_b,
		'patient_id'     => $cpms_patient,
		'appointment_id' => null,
		'source'         => 'walk_in',
		'status'         => 'paid',
		'visit_date'     => substr( $cpms_tehran_noon, 0, 10 ),
		'check_in_at'    => $cpms_tehran_noon,
		'active'         => 1,
		'created_at'     => $cpms_now,
		'updated_at'     => $cpms_now,
	)
);

$cpms_visit_c = cpms179_insert(
	'cpms_visits',
	array(
		'clinic_id'      => $cpms_clinic,
		'location_id'    => $cpms_loc,
		'clinician_id'   => $cpms_clinician_b,
		'patient_id'     => $cpms_patient,
		'appointment_id' => null,
		'source'         => 'walk_in',
		'status'         => 'paid',
		'visit_date'     => substr( $cpms_tehran_noon_c, 0, 10 ),
		'check_in_at'    => $cpms_tehran_noon_c,
		'active'         => 1,
		'created_at'     => $cpms_now,
		'updated_at'     => $cpms_now,
	)
);
$cpms_visit_d = cpms179_insert(
	'cpms_visits',
	array(
		'clinic_id'      => $cpms_clinic,
		'location_id'    => $cpms_loc,
		'clinician_id'   => $cpms_clinician_b,
		'patient_id'     => $cpms_patient,
		'appointment_id' => null,
		'source'         => 'walk_in',
		'status'         => 'paid',
		'visit_date'     => substr( $cpms_tehran_noon_d, 0, 10 ),
		'check_in_at'    => $cpms_tehran_noon_d,
		'active'         => 1,
		'created_at'     => $cpms_now,
		'updated_at'     => $cpms_now,
	)
);

$cpms_invoice_a = cpms179_insert(
	'cpms_invoices',
	array(
		'clinic_id'            => $cpms_clinic,
		'location_id'          => $cpms_loc,
		'invoice_number'       => 'INV179-A',
		'patient_id'           => $cpms_patient,
		'visit_id'             => $cpms_visit_a,
		'status'               => 'partial',
		'subtotal'             => '1200.00',
		'total'                => '1200.00',
		'currency'             => 'IRR',
		'paid_amount'          => '700.00',
		'balance'              => '500.00',
		'issued_by_wp_user_id' => $cpms_cmgr,
		'created_at'           => $cpms_tehran_noon,
		'updated_at'           => $cpms_tehran_noon,
	)
);
$cpms_invoice_b = cpms179_insert(
	'cpms_invoices',
	array(
		'clinic_id'            => $cpms_clinic,
		'location_id'          => $cpms_loc,
		'invoice_number'       => 'INV179-B',
		'patient_id'           => $cpms_patient,
		'visit_id'             => $cpms_visit_b,
		'status'               => 'partial',
		'subtotal'             => '750.00',
		'total'                => '750.00',
		'currency'             => 'IRR',
		'paid_amount'          => '550.00',
		'balance'              => '200.00',
		'issued_by_wp_user_id' => $cpms_cmgr,
		'created_at'           => $cpms_tehran_noon,
		'updated_at'           => $cpms_tehran_noon,
	)
);

$cpms_invoice_c = cpms179_insert(
	'cpms_invoices',
	array(
		'clinic_id'            => $cpms_clinic,
		'location_id'          => $cpms_loc,
		'invoice_number'       => 'INV179-C',
		'patient_id'           => $cpms_patient,
		'visit_id'             => $cpms_visit_c,
		'status'               => 'partial',
		'subtotal'             => '400.00',
		'total'                => '400.00',
		'currency'             => 'IRR',
		'paid_amount'          => '140.00',
		'balance'              => '260.00',
		'issued_by_wp_user_id' => $cpms_cmgr,
		'created_at'           => $cpms_tehran_noon_c,
		'updated_at'           => $cpms_tehran_noon_c,
	)
);
$cpms_invoice_d = cpms179_insert(
	'cpms_invoices',
	array(
		'clinic_id'            => $cpms_clinic,
		'location_id'          => $cpms_loc,
		'invoice_number'       => 'INV179-D',
		'patient_id'           => $cpms_patient,
		'visit_id'             => $cpms_visit_d,
		'status'               => 'partial',
		'subtotal'             => '320.00',
		'total'                => '320.00',
		'currency'             => 'IRR',
		'paid_amount'          => '180.00',
		'balance'              => '140.00',
		'issued_by_wp_user_id' => $cpms_cmgr,
		'created_at'           => $cpms_tehran_noon_d,
		'updated_at'           => $cpms_tehran_noon_d,
	)
);

$cpms_pay = static function ( int $invoice_id, string $number, string $amount, string $paid_at = '' ) use ( $wpdb, $cpms_clinic, $cpms_patient, $cpms_cmgr, $cpms_tehran_noon, $cpms_now ): void {
	cpms179_insert(
		'cpms_payments',
		array(
			'clinic_id'              => $cpms_clinic,
			'patient_id'             => $cpms_patient,
			'invoice_id'             => $invoice_id,
			'payment_number'         => $number,
			'amount'                 => $amount,
			'method'                 => 'cash',
			'idempotency_key'        => 'idem179-' . strtolower( $number ),
			'status'                 => 'captured',
			'refunded_amount'        => '0.00',
			'paid_at'                => '' !== $paid_at ? $paid_at : $cpms_tehran_noon,
			'received_by_wp_user_id' => $cpms_cmgr,
			'created_at'             => $cpms_now,
		)
	);
};
$cpms_pay( $cpms_invoice_a, 'PAY179-A1', '700.00' );
$cpms_pay( $cpms_invoice_b, 'PAY179-B1', '300.00' );
$cpms_pay( $cpms_invoice_b, 'PAY179-B2', '250.00' );
$cpms_pay( $cpms_invoice_c, 'PAY179-C1', '140.00', $cpms_tehran_noon_c );
$cpms_pay( $cpms_invoice_d, 'PAY179-D1', '180.00', $cpms_tehran_noon_d );

cpms179_insert(
	'cpms_building_staff_requests',
	array(
		'clinic_id'       => $cpms_clinic,
		'organization_id' => $cpms_org,
		'requested_by'    => $cpms_doctor_b,
		'requested_at'    => $cpms_now,
		'full_name'       => 'دکتر ب چارلی',
		'contact'         => 'fin179_doctor_b',
		'requested_role'  => 'doctor',
		'status'          => 'pending',
	)
);

wp_set_current_user( $cpms_cmgr );
BuildingPracticeActions::execute( $cpms_org, $cpms_clinic, 'grant', wp_create_nonce( "cpms_b1_grant_{$cpms_org}_{$cpms_clinic}" ), array() );

$cpms_consent_rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cpms_building_finance_consents" );

echo 'SEED179 ' . wp_json_encode(
	array(
		'org'          => $cpms_org,
		'clinic'       => $cpms_clinic,
		'today'        => substr( $cpms_tehran_noon, 0, 10 ),
		'earlier_c'    => substr( $cpms_tehran_noon_c, 0, 10 ),
		'earlier_d'    => substr( $cpms_tehran_noon_d, 0, 10 ),
		'clinician_a'  => $cpms_clinician_a,
		'clinician_b'  => $cpms_clinician_b,
		'visit_a'      => $cpms_visit_a,
		'visit_b'      => $cpms_visit_b,
		'visit_c'      => $cpms_visit_c,
		'visit_d'      => $cpms_visit_d,
		'invoice_a'    => $cpms_invoice_a,
		'invoice_b'    => $cpms_invoice_b,
		'invoice_c'    => $cpms_invoice_c,
		'invoice_d'    => $cpms_invoice_d,
		'amounts'      => array(
			'a_correct_target' => 700,
			'a_after_correct'  => 650,
			'b_void_target'    => 300,
			'b_keep_hidden'    => 250,
			'c_correct_target' => 140,
			'c_after_correct'  => 110,
			'd_void_target'    => 180,
		),
		'balance_a'    => 500,
		'balance_b'    => 200,
		'balance_c'    => 260,
		'balance_d'    => 140,
		'consent_rows' => $cpms_consent_rows,
		'schema_head'  => App::migrations()->currentVersion(),
	)
) . "\n";
