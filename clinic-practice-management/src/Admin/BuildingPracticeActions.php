<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Backup\RestoreBarrierGate;
use ClinicCore\Application\Finance\BuildingFinanceConsentService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseGate;
use RuntimeException;

final class BuildingPracticeActions {
	public static function execute( int $org, int $clinic, string $op, string $nonce, array $data ): array {
		$actor = get_current_user_id();
		if ( $actor <= 0 || $clinic <= 0 || $org <= 0 || ! wp_verify_nonce( $nonce, "cpms_b1_{$op}_{$org}_{$clinic}" ) || ! in_array( $op, array( 'grant', 'revoke', 'totals', 'request', 'approve', 'reject', 'cancel' ), true ) ) {
			throw new RuntimeException();
		}
		if ( 'totals' !== $op && ( RestoreBarrierGate::blocked() || ! App::licenseGate()->assert( LicenseGate::OP_SETTINGS_WRITE )->allowed ) ) {
			throw new RuntimeException();
		}
		$db = App::db();
		return $db->transactional(
			static function () use ( $db, $actor, $org, $clinic, $op, $data ): array {
				$organization = $db->fetchRowForUpdate( 'SELECT status FROM ' . $db->table( 'cpms_organizations' ) . ' WHERE id=%d', array( $org ) );
				$practice     = $db->fetchRowForUpdate( 'SELECT organization_id FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE id=%d', array( $clinic ) );
				if ( 'active' !== ( $organization['status'] ?? '' ) || $org !== (int) ( $practice['organization_id'] ?? 0 ) || ! App::facility_setup_service()->is_medical_building( $org ) ) {
					throw new RuntimeException();
				}
				if ( in_array( $op, array( 'totals', 'request', 'cancel' ), true ) ) {
					$member = $db->fetchRowForUpdate( 'SELECT role_key,status FROM ' . $db->table( 'cpms_organization_memberships' ) . ' WHERE wp_user_id=%d AND organization_id=%d', array( $actor, $org ) );
					if ( 'active' !== ( $member['status'] ?? '' ) || 'organization_manager' !== ( $member['role_key'] ?? '' ) ) {
						throw new RuntimeException();
					}
				} elseif ( ! P3PracticeSettings::clinic_manager( $clinic ) ) {
					throw new RuntimeException();
				}
				$scope = array( 'clinic_id' => $clinic, 'organization_id' => $org );
				$now   = $db->nowUtcSql();
				$id    = $clinic;
				if ( in_array( $op, array( 'grant', 'revoke', 'totals' ), true ) ) {
					$table = 'cpms_building_totals_grants';
					$grant = $db->fetchRowForUpdate( 'SELECT granted_at,revoked_at FROM ' . $db->table( $table ) . ' WHERE clinic_id=%d AND organization_id=%d', array( $clinic, $org ) );
					if ( 'totals' === $op ) {
						if ( ! $grant || null !== $grant['revoked_at'] ) {
							throw new RuntimeException();
						}
						list( $start, $end ) = BuildingMonth::period( (string) ( $data['month'] ?? '' ) );
						// CPMS-20261224-167: the total sums payments of doctors with an
						// active building-finance consent only. The inner joins resolve
						// payment -> invoice -> visit -> clinician and require a consent
						// row, so doctors without consent and payments with no resolvable
						// doctor contribute nothing (fail closed).
						$total = $db->fetchValue(
							'SELECT COALESCE(SUM(p.amount-p.refunded_amount),0) FROM ' . $db->table( 'cpms_payments' ) . ' p'
							. ' JOIN ' . $db->table( 'cpms_invoices' ) . ' i ON i.id=p.invoice_id AND i.clinic_id=p.clinic_id'
							. ' JOIN ' . $db->table( 'cpms_visits' ) . ' v ON v.id=i.visit_id AND v.clinic_id=p.clinic_id'
							. ' JOIN ' . $db->table( 'cpms_building_finance_consents' ) . ' b ON b.clinician_id=v.clinician_id AND b.clinic_id=%d AND b.organization_id=%d AND b.revoked_at IS NULL'
							. BuildingFinanceConsentService::active_clinician_consent_join( $db )
							. " WHERE p.clinic_id=%d AND p.paid_at >= %s AND p.paid_at < %s AND p.status IN ('captured','refunded')",
							array( $clinic, $org, $clinic, $start, $end )
						);
						if ( ! is_numeric( $total ) ) {
							throw new RuntimeException();
						}
						return array( 'net' => (string) $total );
					}
					if ( ( 'grant' === $op ) === ( $grant && null === $grant['revoked_at'] ) ) {
						throw new RuntimeException();
					}
					$values = 'grant' === $op ? array( 'granted_by' => $actor, 'granted_at' => $now, 'revoked_by' => null, 'revoked_at' => null ) : array( 'revoked_by' => $actor, 'revoked_at' => $now );
					$wrote  = $grant ? 1 === $db->update( $table, $values, $scope, true ) : $db->insert( $table, $values + $scope );
				} elseif ( 'request' === $op ) {
					$role    = $data['role'] ?? '';
					$name    = trim( (string) ( $data['name'] ?? '' ) );
					$contact = trim( (string) ( $data['contact'] ?? '' ) );
					if ( ! in_array( $role, array( 'doctor', 'secretary' ), true ) || '' === $name || mb_strlen( $name ) > 190 || strlen( $contact ) > 190 || ( ! is_email( $contact ) && ! preg_match( '/^\+?[0-9]{10,15}$/D', $contact ) ) ) {
						throw new RuntimeException();
					}
					$wrote = $db->insert( 'cpms_building_staff_requests', $scope + array( 'full_name' => $name, 'contact' => $contact, 'requested_role' => $role, 'requested_by' => $actor, 'requested_at' => $now ) );
					$id    = $db->wpdb_last_insert_id();
				} else {
					$id  = (int) ( $data['request_id'] ?? 0 );
					$row = $db->fetchRowForUpdate( 'SELECT * FROM ' . $db->table( 'cpms_building_staff_requests' ) . ' WHERE id=%d AND clinic_id=%d AND organization_id=%d', array( $id, $clinic, $org ) );
					if ( 'pending' !== ( $row['status'] ?? '' ) || ( 'cancel' === $op && $actor !== (int) $row['requested_by'] ) ) {
						throw new RuntimeException();
					}
					if ( 'approve' === $op ) {
						$portal = App::management_portal_service();
						$result = $portal->enroll_staff( $actor, $clinic, $row['contact'], 'cpms_' . $row['requested_role'], wp_generate_password( 32 ) );
						if ( empty( $result['ok'] ) ) {
							$reason = (string) ( $result['message'] ?? '' );
							throw new RuntimeException( '' !== $reason ? $reason : 'ثبت کاربر در مطب شکست پیدا کرد.' );
						}
						if ( 'doctor' === $row['requested_role'] ) {
							$user             = get_user_by( is_email( $row['contact'] ) ? 'email' : 'login', $row['contact'] );
							$clinician_result = $user ? $portal->register_clinician( $actor, $clinic, $row['full_name'], '', $user->ID ) : array( 'ok' => false, 'message' => 'کاربری با این موبایل یا ایمیل یافت نشد؛ با موبایل یا ایمیل دیگری دوباره تلاش کنید.' );
							if ( empty( $clinician_result['ok'] ) ) {
								$reason = (string) ( $clinician_result['message'] ?? '' );
								throw new RuntimeException( '' !== $reason ? $reason : 'ثبت پروفایل پزشک در مطب شکست پیدا کرد.' );
							}
						}
					}
					$status = array( 'approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled' );
					$wrote  = 1 === $db->update( 'cpms_building_staff_requests', array( 'status' => $status[ $op ], 'resolved_by' => $actor, 'resolved_at' => $now ), array( 'id' => $id, 'status' => 'pending' ) + $scope, true );
				}
				if ( ! $wrote || App::audit()->log( 'BUILDING_' . strtoupper( $op ), array( 'wp_user_id' => $actor ), 'building_practice', $id, null, null, null, $scope, $clinic ) <= 0 ) {
					throw new RuntimeException();
				}
				return array();
			}
		);
	}
}
