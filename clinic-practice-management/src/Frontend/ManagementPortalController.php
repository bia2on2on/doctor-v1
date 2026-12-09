<?php
/**
 * Request boundary of the dedicated frontend Management Portal.
 *
 * Why a frontend handler and not admin-post.php: the Owner-approved architecture
 * requires authorized business workflows to complete WITHOUT navigating to
 * /wp-admin. Forms therefore post to the portal's own frontend URL, which this
 * controller handles on `template_redirect` (before any output), verifies a
 * nonce, and completes with a Post/Redirect/Get.
 *
 * Security contract:
 *  - authentication is WordPress core authentication (wp_signon), no parallel
 *    credential store;
 *  - every POST requires a valid nonce for a fixed action string;
 *  - Organization/Clinic identifiers submitted by the browser are selectors
 *    only: ManagementPortalService re-establishes durable membership and
 *    capability, and object ownership is re-read from the database;
 *  - failures are uniform and never disclose tenant topology or membership
 *    state;
 *  - no WordPress role is read anywhere on this path.
 *
 * @package ClinicCore
 */

declare(strict_types=1);

namespace ClinicCore\Frontend;

use ClinicCore\Application\Management\ManagementPortalService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Clinical\MedicalSpecialtyCatalog;
use ClinicCore\Domain\Geography\IranProvinceCityCatalog;
use WP_Error;
use WP_User;

/**
 * Handles portal POSTs (including native sign-in) with PRG semantics.
 */
final class ManagementPortalController {

	/** Nonce action for authenticated management writes. */
	public const NONCE_ACTION = 'cpms_management_portal';

	/** Nonce action for the portal's own sign-in form. */
	public const LOGIN_NONCE_ACTION = 'cpms_management_portal_login';

	/** Allowlisted write actions. */
	public const ACTIONS = array(
		'org_create_clinic',
		'org_update_clinic',
		'org_clinic_status',
		'org_designate_clinic_manager',
		'org_set_manager',
		'clinic_update_profile',
		'clinic_location_create',
		'clinic_location_update',
		'clinic_location_active',
		'clinic_staff_role',
		'clinic_staff_custom_role',
		'clinic_staff_enroll',
		'clinic_staff_status',
		'clinic_staff_locations',
		'clinic_staff_capability',
		'clinic_clinician_register',
		'clinic_schedule_create',
		'clinic_facility_booking',
		'org_facility_start',
		'org_facility_ack',
		'org_facility_site',
		'org_facility_clinic',
		'org_facility_room',
		'org_facility_designate',
		'org_facility_activate',
		'org_facility_clinician',
		'org_facility_schedule',
		'org_facility_booking',
	);

	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_handle_request' ), 1 );
	}

	/**
	 * Handle a POST to the portal URL, then redirect (never render on POST).
	 */
	public static function maybe_handle_request(): void {
		if ( ! ManagementPortalShell::is_portal_request() ) {
			return;
		}
		if ( \ClinicCore\Bootstrap\RuntimeSchemaGate::is_blocked() ) {
			return;
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified below, before any state change.
		$action = isset( $_POST['cpms_action'] ) ? sanitize_key( wp_unslash( (string) $_POST['cpms_action'] ) ) : '';

		if ( 'login' === $action ) {
			self::handle_login();

			return;
		}

		if ( ! is_user_logged_in() ) {
			self::redirect( array( 'notice' => 'auth_required' ) );
		}

		if ( ! self::nonce_is_valid( self::NONCE_ACTION ) ) {
			self::redirect( array( 'notice' => 'invalid' ) );
		}

		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			self::redirect( array( 'notice' => 'invalid' ) );
		}

		$actor  = (int) get_current_user_id();
		$input  = self::collect_input( $action );
		$result = self::dispatch( $actor, $action, $input );

		// Correct PRG: the redirect carries only an allowlisted notice KIND.
		// Refill state is reserved for eligible forms; enrollment requests skip it.
		$notice = is_string( $result['notice'] ?? null ) ? (string) $result['notice'] : ( $result['ok'] ? 'done' : 'denied' );
		if ( ! in_array(
			$notice,
			[
				'done',
				'denied',
				'invalid',
				'prerequisite',
				'failed',
				'auth_required',
				'login_failed',
				'staff_created',
				'clinician_location_needed',
			],
			true
		) ) {
			$notice = $result['ok'] ? 'done' : 'denied';
		}
		self::persist_form_state( $actor, $action, $input, $result, $notice );

		self::redirect( array_merge( self::selection_from_input( $input ), array( 'notice' => $notice ) ) );
	}

	/**
	 * Transient key holding one user's last form outcome (message + entered
	 * values). User-scoped and expiring: it never widens visibility.
	 */
	public static function form_state_key( int $actor_wp_user_id ): string {
		return 'cpms_mp_form_state_' . $actor_wp_user_id;
	}

	/**
	 * Save form values only for requests that do not carry enrollment credentials.
	 *
	 * @param array<string,mixed> $input
	 * @param array{ok:bool, message:string, notice?:string} $result
	 */
	private static function persist_form_state(
		int $actor_wp_user_id,
		string $action,
		array $input,
		array $result,
		string $notice
	): void {
		$key = self::form_state_key( $actor_wp_user_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified the nonce before this helper runs.
		$request_has_password = array_key_exists( 'temp_password', $_POST );
		$input_has_password   = array_key_exists( 'temp_password', $input );
		if ( 'clinic_staff_enroll' !== $action && ! $input_has_password && ! $request_has_password ) {
			set_transient(
				$key,
				[
					'notice'  => $notice,
					'message' => (string) ( $result['message'] ?? '' ),
					'action'  => $action,
					'fields'  => self::preserved_fields( $input ),
				],
				10 * MINUTE_IN_SECONDS
			);
			return;
		}

		delete_transient( $key );
	}

	/**
	 * Non-sensitive scalar form values preserved across a failed submission
	 * (name/address/labels, times, numbers, chosen keys). Never a credential.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,string>
	 */
	private static function preserved_fields( array $input ): array {
		$out = array();
		foreach ( $input as $key => $value ) {
			if ( 'action' === $key || is_array( $value ) || ! is_scalar( $value ) ) {
				continue;
			}
			$text = trim( (string) $value );
			if ( '' !== $text && mb_strlen( $text ) <= 255 ) {
				$out[ (string) $key ] = $text;
			}
		}

		return $out;
	}

	/**
	 * Authorized write dispatch. Pure with respect to HTTP: safe to call from
	 * tests with an explicit actor id and an input array.
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public static function dispatch( int $actor_wp_user_id, string $action, array $input ): array {
		// FIX 1 — WordPress reserves POST param `name` (query var → 404 on frontend POST).
		// The portal's entity name fields now post as `cpms_entity_name`. Map it to
		// the existing service contract key `name` while preserving backwards compatibility
		// for controller-level tests that still use `name`.
		if ( isset( $input['cpms_entity_name'] ) && is_scalar( $input['cpms_entity_name'] ) ) {
			$cpms_mapped = trim( (string) $input['cpms_entity_name'] );
			if ( '' !== $cpms_mapped ) {
				$input['name'] = $cpms_mapped;
			} elseif ( ! isset( $input['name'] ) || '' === trim( (string) ( $input['name'] ?? '' ) ) ) {
				$input['name'] = '';
			}
		}

		if ( $actor_wp_user_id <= 0 || ! in_array( $action, self::ACTIONS, true ) ) {
			return self::denied();
		}

		$service = self::service();

		switch ( $action ) {
			case 'org_create_clinic':
				return $service->create_clinic(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					$input
				);

			case 'org_update_clinic':
				return $service->update_clinic_profile(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::int_value( $input, 'clinic_id' ),
					$input
				);

			case 'org_clinic_status':
				return $service->set_clinic_status(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::int_value( $input, 'clinic_id' ),
					self::bool_value( $input, 'active' )
				);

			case 'org_designate_clinic_manager':
				return $service->designate_clinic_manager(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'target_user_id' )
				);

			case 'org_set_manager':
				return $service->set_organization_manager(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::int_value( $input, 'target_user_id' ),
					self::bool_value( $input, 'active' )
				);

			case 'clinic_update_profile':
				return $service->update_clinic_settings(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					$input
				);

			case 'clinic_location_create':
				return $service->create_location(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					$input
				);

			case 'clinic_location_update':
				return $service->update_location(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'location_id' ),
					$input
				);

			case 'clinic_location_active':
				return $service->set_location_active(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'location_id' ),
					self::bool_value( $input, 'active' )
				);

			case 'clinic_staff_role':
				return $service->assign_built_in_role(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'target_user_id' ),
					self::string_value( $input, 'role_key' )
				);

			case 'clinic_staff_custom_role':
				return $service->assign_custom_role(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'target_user_id' ),
					self::string_value( $input, 'role_key' )
				);

			case 'clinic_staff_enroll':
				return $service->enroll_staff(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::string_value( $input, 'identifier' ),
					self::string_value( $input, 'role_key' ),
					isset( $input['temp_password'] ) && is_string( $input['temp_password'] ) ? $input['temp_password'] : ''
				);

			case 'clinic_staff_status':
				return $service->set_staff_status(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'membership_id' ),
					self::bool_value( $input, 'active' )
				);

			case 'clinic_staff_locations':
				return $service->set_staff_locations(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'membership_id' ),
					self::id_list( self::string_value( $input, 'location_ids' ) )
				);

			case 'clinic_staff_capability':
				return $service->set_staff_capability(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'membership_id' ),
					self::string_value( $input, 'capability' ),
					self::string_value( $input, 'effect' )
				);

			case 'clinic_clinician_register':
				// Specialty is resolved here (never in script): a catalogue label is
				// persisted canonically, "Other / سایر" persists the validated manual
				// label, and an unusable/ambiguous payload is rejected before any write.
				try {
					$__resolved_specialty = (string) ( MedicalSpecialtyCatalog::resolve_submitted(
						self::string_value( $input, 'specialty' ) !== '' ? self::string_value( $input, 'specialty' ) : null,
						null
					) ?? '' );
				} catch ( \InvalidArgumentException $e ) {
					return self::invalid_input( $e->getMessage() );
				}
				return $service->register_clinician(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::string_value( $input, 'full_name' ),
					$__resolved_specialty,
					self::int_value( $input, 'target_user_id' ),
					self::clinician_location_ids( $input )
				);

			case 'org_facility_start':
				return $service->start_facility_setup(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::string_value( $input, 'facility_type' ),
					self::string_value( $input, 'structure' ),
					self::string_value( $input, 'display_name' )
				);

			case 'org_facility_ack':
				return $service->acknowledge_facility_outpatient(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' )
				);

			case 'org_facility_site':
				$__site_address = self::string_value( $input, 'address' );
				try {
					$__resolved_site = IranProvinceCityCatalog::resolve_submitted_address(
						$__site_address !== '' ? $__site_address : null,
						self::string_value( $input, 'address_province' ) !== '' ? self::string_value( $input, 'address_province' ) : null,
						self::string_value( $input, 'address_city' ) !== '' ? self::string_value( $input, 'address_city' ) : null,
						self::string_value( $input, 'address_city_custom' ) !== '' ? self::string_value( $input, 'address_city_custom' ) : null
					);
					if ( null !== $__resolved_site ) {
						$__site_address = $__resolved_site;
					}
				} catch ( \InvalidArgumentException $e ) {
					return self::invalid_input( 'استان/شهر انتخابی معتبر نیست؛ نشانی را از فهرست مجاز انتخاب کنید یا متن نشانی را کامل وارد کنید.' );
				}
				return $service->add_facility_site(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::string_value( $input, 'label' ),
					$__site_address
				);

			case 'org_facility_clinic':
				return $service->add_facility_clinic(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::string_value( $input, 'name' ),
					self::string_value( $input, 'site_key' ),
					self::string_value( $input, 'timezone' )
				);

			case 'org_facility_room':
				return $service->add_facility_room(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::string_value( $input, 'clinic_key' ),
					self::string_value( $input, 'name' ),
					self::string_value( $input, 'site_key' )
				);

			case 'org_facility_designate':
				// Preferred frontend path: a login/e-mail is resolved server-side to an
				// existing Subscriber. The numeric-id path is kept for API compatibility
				// (and is still fully re-authorized inside the service).
				$cpms_identifier = self::string_value( $input, 'identifier' );
				if ( '' !== $cpms_identifier ) {
					return $service->designate_facility_manager_by_identifier(
						$actor_wp_user_id,
						self::int_value( $input, 'organization_id' ),
						self::string_value( $input, 'clinic_key' ),
						$cpms_identifier
					);
				}

				return $service->designate_facility_manager(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::string_value( $input, 'clinic_key' ),
					self::int_value( $input, 'target_user_id' )
				);

			case 'org_facility_clinician':
				return $service->assign_facility_clinician(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::string_value( $input, 'clinic_key' ),
					self::int_value( $input, 'target_user_id' ),
					self::string_value( $input, 'full_name' ),
					self::room_keys( $input )
				);

			case 'org_facility_schedule':
				return $service->add_facility_schedule(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::string_value( $input, 'clinic_key' ),
					self::int_value( $input, 'clinician_id' ),
					self::string_value( $input, 'room_key' ),
					self::int_value( $input, 'day_of_week' ),
					self::string_value( $input, 'start_time' ),
					self::string_value( $input, 'end_time' )
				);

			case 'org_facility_booking':
				return $service->save_facility_booking_policy(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' ),
					self::string_value( $input, 'clinic_key' ),
					array(
						'duration' => self::int_value( $input, 'duration' ),
						'capacity' => self::int_value( $input, 'capacity' ),
						'lead'     => self::int_value( $input, 'lead' ),
						'future'   => self::int_value( $input, 'future' ),
						'cancel'   => self::int_value( $input, 'cancel' ),
					)
				);

			case 'org_facility_activate':
				return $service->activate_facility_setup(
					$actor_wp_user_id,
					self::int_value( $input, 'organization_id' )
				);

			case 'clinic_facility_booking':
				// The designated Clinic Manager completes their own Clinic's booking
				// policy from their own portal: clinic_id is a selector only and the
				// service re-establishes ACTIVE membership + CONFIG in that Clinic.
				return $service->save_clinic_booking_policy(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					array(
						'duration' => self::string_value( $input, 'duration' ),
						'capacity' => self::string_value( $input, 'capacity' ),
						'lead'     => self::string_value( $input, 'lead' ),
						'future'   => self::string_value( $input, 'future' ),
						'cancel'   => self::string_value( $input, 'cancel' ),
					)
				);

			case 'clinic_schedule_create':
				return $service->create_schedule(
					$actor_wp_user_id,
					self::int_value( $input, 'clinic_id' ),
					self::int_value( $input, 'clinician_id' ),
					self::int_value( $input, 'location_id' ),
					self::int_value( $input, 'day_of_week' ),
					self::string_value( $input, 'start_time' ),
					self::string_value( $input, 'end_time' )
				);
		}

		return self::denied();
	}

	/**
	 * Native sign-in. On success WordPress issues the auth cookie and the actor
	 * is redirected to the portal; the surfaces are then resolved from durable
	 * membership. No role or capability is granted here.
	 */
	private static function handle_login(): void {
		if ( ! self::nonce_is_valid( self::LOGIN_NONCE_ACTION ) ) {
			self::redirect( array( 'notice' => 'invalid' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified immediately above.
		$login = isset( $_POST['log'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['log'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified immediately above.
		$password = isset( $_POST['pwd'] ) ? (string) wp_unslash( (string) $_POST['pwd'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified immediately above.
		$remember = isset( $_POST['rememberme'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['rememberme'] ) );

		if ( '' === $login || '' === $password ) {
			self::redirect( array( 'notice' => 'login_failed' ) );
		}

		$user = wp_signon(
			array(
				'user_login'    => $login,
				'user_password' => $password,
				'remember'      => $remember,
			),
			is_ssl()
		);

		if ( $user instanceof WP_Error || ! $user instanceof WP_User || (int) $user->ID <= 0 ) {
			self::redirect( array( 'notice' => 'login_failed' ) );
		}

		$service = self::service();
		if ( ! $service->has_any_surface( (int) $user->ID ) ) {
			// Authenticated but no durable CPMS management authority: fail closed
			// without disclosing why (no membership, suspended, or no capability).
			wp_logout();
			self::redirect( array( 'notice' => 'login_failed' ) );
		}

		self::redirect( array() );
	}

	/**
	 * Read the allowlisted request fields for one action.
	 *
	 * @return array<string,mixed>
	 */
	private static function collect_input( string $action ): array {
		$fields = array(
			'organization_id',
			'clinic_id',
			'location_id',
			'target_user_id',
			'active',
			'role_key',
			'name',
			'cpms_entity_name',
			'slug',
			'timezone',
			'location_name',
			'address',
			'phone',
			'membership_id',
			'identifier',
			'temp_password',
			'capability',
			'effect',
			'location_ids',
			'clinician_id',
			'clinician_location_ids',
			'full_name',
			'specialty',
			'day_of_week',
			'start_time',
			'end_time',
			'facility_type',
			'structure',
			'display_name',
			'site_key',
			'clinic_key',
			'label',
			'room_key',
			'duration',
			'capacity',
			'lead',
			'future',
			'cancel',
			'address_province',
			'address_city',
			'address_city_custom',
		);
		$input  = array( 'action' => $action );
		foreach ( $fields as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified the nonce before dispatch.
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified the nonce before dispatch.
			$raw = wp_unslash( $_POST[ $field ] );
			if ( 'temp_password' === $field ) {
				if ( is_string( $raw ) ) {
					$input[ $field ] = $raw;
				}
				continue;
			}
			if ( is_array( $raw ) ) {
				// Multi-value room and clinician-location selections are arrays; their
				// consuming helpers validate each normalized item again.
				$input[ $field ] = array_map(
					static fn( $value ): string => is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '',
					$raw
				);
				continue;
			}
			if ( ! is_scalar( $raw ) ) {
				continue;
			}
			$value           = sanitize_text_field( (string) $raw );
			$input[ $field ] = $value;
		}

		// FIX 1 — map the safe form field `cpms_entity_name` to the service contract `name`.
		// Preserve `name` for backwards compatibility with controller-level tests that still send `name`.
		if ( isset( $input['cpms_entity_name'] ) ) {
			$cpms_mapped = trim( (string) $input['cpms_entity_name'] );
			if ( '' !== $cpms_mapped || ! isset( $input['name'] ) || '' === trim( (string) $input['name'] ) ) {
				$input['name'] = $cpms_mapped;
			}
		}

		return $input;
	}

	/**
	 * Preserve the explicit surface selection across the redirect.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,string>
	 */
	private static function selection_from_input( array $input ): array {
		$selection = array();
		$org       = self::int_value( $input, 'organization_id' );
		$clinic    = self::int_value( $input, 'clinic_id' );
		if ( $org > 0 ) {
			$selection[ ManagementPortalShell::ORG_PARAM ] = (string) $org;
		}
		if ( $clinic > 0 ) {
			$selection[ ManagementPortalShell::CLINIC_PARAM ] = (string) $clinic;
		}

		return $selection;
	}

	/**
	 * Verify a nonce from the POST body.
	 */
	private static function nonce_is_valid( string $action ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- this method IS the nonce verification.
		$nonce = isset( $_POST['_cpms_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_cpms_nonce'] ) ) : '';

		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
	}

	/**
	 * Redirect to the portal with allowlisted query arguments and stop.
	 *
	 * @param array<string,string> $args
	 */
	private static function redirect( array $args ): void {
		$url = ManagementPortalShell::portal_url();
		if ( $args !== array() ) {
			$url = add_query_arg( $args, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function int_value( array $input, string $key ): int {
		$value = $input[ $key ] ?? 0;

		return is_scalar( $value ) ? absint( (string) $value ) : 0;
	}

	/**
	 * Room/Location keys selected for a facility step (server-issued keys only).
	 *
	 * @param array<string,mixed> $input
	 * @return list<string>
	 */
	private static function room_keys( array $input ): array {
		$keys = array();
		foreach ( (array) ( $input['room_key'] ?? array() ) as $key ) {
			$clean = is_scalar( $key ) ? sanitize_key( (string) $key ) : '';
			if ( '' !== $clean && 'primary' !== $clean && 1 !== preg_match( '/^[a-z0-9_-]{1,64}$/', $clean ) ) {
				continue;
			}
			if ( '' !== $clean ) {
				$keys[] = $clean;
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Parse a comma/space separated list of positive integer ids.
	 *
	 * @return list<int>
	 */
	private static function id_list( string $value ): array {
		$ids   = array();
		$parts = preg_split( '/[^0-9]+/', $value );
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			$id = absint( $part );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param array<string,mixed> $input
	 * @return list<int>
	 */
	private static function clinician_location_ids( array $input ): array {
		if ( ! array_key_exists( 'clinician_location_ids', $input ) ) {
			return array();
		}
		$values = $input['clinician_location_ids'];
		if ( ! is_array( $values ) ) {
			return array( 0 );
		}

		$ids = array();
		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', (string) $value ) ) {
				return array( 0 );
			}
			$id = absint( $value );
			if ( $id <= 0 ) {
				return array( 0 );
			}
			$ids[] = $id;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function bool_value( array $input, string $key ): bool {
		$value = $input[ $key ] ?? '0';

		return is_scalar( $value ) && '1' === (string) $value;
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function string_value( array $input, string $key ): string {
		$value = $input[ $key ] ?? '';

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	private static function invalid_input( string $message ): array {
		return array(
			'ok'      => false,
			'message' => $message,
			'notice'  => 'invalid',
		);
	}

	/**
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	private static function denied(): array {
		return array(
			'ok'      => false,
			'message' => 'عملیات انجام نشد؛ دسترسی لازم را ندارید یا داده‌های ارسالی معتبر نیستند و هیچ تغییری ثبت نشد.',
			'notice'  => 'denied',
		);
	}

	private static function service(): ManagementPortalService {
		return App::management_portal_service();
	}
}
