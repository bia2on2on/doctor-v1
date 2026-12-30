<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Booking\SlotOpenStateService;
use ClinicCore\Application\Finance\BuildingFinanceConsentService;
use ClinicCore\Application\Location\DoctorPortalLocationEligibility;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Machine\VisitMachine;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\ScheduleRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Doctor Portal independent shell — context endpoints (read-only Today+Live Queue).
 */
final class DoctorPortalController extends RestBase {
	/**
	 * Established portal bounded-list result limit (same convention as the
	 * delivered Staff/Finance Portal boards: fetch limit+1, return at most
	 * limit rows and report `has_more`). Deliberately NOT the legacy
	 * `past_visits` 50.
	 */
	private const HISTORY_RESULT_LIMIT = 100;

	public function __construct( private readonly MembershipRepository $memberships ) {
	}

	public function register_routes(): void {
		register_rest_route(
			self::NS,
			'/doctor/portal/context',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->context( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_doctor( $r ),
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/locations',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->locations( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_doctor( $r ),
					'args'                => [
						'clinic_id' => [
							'required'          => false,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
					],
				],
			]
		);

		// CPMS-20261224-167 — doctor own switch: «مدیر ساختمان حساب‌های من را ببیند».
		// The service re-checks that the actor owns the clinician row and that
		// the clinic organization is a medical building; managers and admins
		// acting for a doctor gain nothing here.
		register_rest_route(
			self::NS,
			'/doctor/building-finance-consent',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->building_finance_consent( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_doctor( $r ),
					'args'                => [
						'clinician_id' => [
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'clinic_id'    => [
							'required'          => false,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'enabled'      => [
							'required' => true,
							'type'     => 'boolean',
						],
					],
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/clinics',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->clinics( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_doctor( $r ),
				],
			]
		);

		// Doctor Portal queue actions use this Portal boundary too, rather than
		// the legacy shared /visits/{id}/... surface. That makes explicit Clinic
		// and Location selection, clinician ownership, and scoped capability
		// checks unavoidable for daily-workflow mutations.
		foreach ( [ 'call', 'recall', 'start', 'skip' ] as $event ) {
			$cap = 'start' === $event ? RolesAndCapabilities::CONSULT_START : RolesAndCapabilities::QUEUE_CALL;
			register_rest_route(
				self::NS,
				'/doctor/portal/visits/(?P<id>\\d+)/' . $event,
				[
					[
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => fn( WP_REST_Request $r ) => $this->workspace_doctor_action( $r, $event ),
						'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, $cap ),
						'args'                => [
							'reason' => [ 'required' => false, 'type' => 'string' ],
							'room'   => [ 'required' => false, 'type' => 'string' ],
						],
					],
				]
			);
		}

		// Phase 10 Slice 3 — Visit Workspace (portal-specific authority boundary).
		// These adapter routes add the Doctor Portal guard in front of the
		// established shared E7/E8 clinical behavior (which stays untouched).
		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/record',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_record( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::MEDICAL_READ ),
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/medical-history',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_medical_history( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::MEDICAL_READ ),
					'args'                => $this->workspace_inert_client_args(),
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/notes',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_add_note( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::NOTE_CREATE ),
					'args'                => [
						'category'      => [
							'required' => true,
							'type'     => 'string',
						],
						'visibility'    => [
							'required' => false,
							'type'     => 'string',
							'default'  => 'patient_visible',
						],
						'content_text'  => [
							'required' => true,
							'type'     => 'string',
						],
						'change_reason' => [
							'required' => false,
							'type'     => 'string',
						],
					],
				],
			]
		);

		// Phase 10 Rx write — Doctor Portal prescription boundary. Same adapter
		// architecture as the Visit Workspace: portal-specific guard in front
		// of the established shared E10/E11 behavior (which stays untouched).
		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/prescriptions',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_create_prescription( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::RX_CREATE ),
					'args'                => [
						'items'              => [
							'required' => true,
							'type'     => 'array',
							'items'    => [ 'type' => 'object' ],
						],
						'is_patient_visible' => [
							'required' => false,
							'type'     => 'boolean',
							'default'  => true,
						],
					],
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/prescriptions/(?P<prescription_id>\d+)/print',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_print_prescription( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::RX_READ ),
					'args'                => $this->workspace_inert_client_args(),
				],
			]
		);

		// Phase 13 Slice 2 — bounded finalized structured-prescription history
		// for the CURRENT trusted Location. Read-only projection whose only
		// purpose is to let the doctor re-invoke the delivered Slice 1 print
		// route, which independently re-validates authority and eligibility.
		register_rest_route(
			self::NS,
			'/doctor/portal/prescriptions/history',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->prescription_history( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::RX_READ ),
					'args'                => $this->workspace_inert_client_args(),
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/prescriptions/(?P<id>\d+)/finalize',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_finalize_prescription( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::RX_CREATE ),
				],
			]
		);

		// Phase 10 — Recommendation + Follow-Up authoring inside the Visit
		// Workspace. Same adapter architecture as the notes/Rx boundaries:
		// portal-specific guard in front of the established shared E12/E13
		// behavior (which stays untouched).
		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/recommendations',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_add_recommendations( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::REC_CREATE ),
					'args'                => [
						'items' => [
							'required' => true,
							'type'     => 'array',
							'items'    => [ 'type' => 'object' ],
						],
					],
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/follow-ups',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_add_follow_up( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::REC_CREATE ),
					'args'                => [
						'is_needed'      => [
							'required' => false,
							'type'     => 'boolean',
							'default'  => true,
						],
						'suggested_date' => [
							'required' => false,
							'type'     => 'string',
						],
						'interval_days'  => [
							'required' => false,
							'type'     => 'integer',
						],
						'reason'         => [
							'required' => false,
							'type'     => 'string',
						],
					],
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/complete',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_complete_consultation( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::CONSULT_COMPLETE ),
				],
			]
		);

		// C2 — free-slot open state in the Doctor portal. Clinic, Location and the
		// clinician identity arrive from the trusted bound scope; the request
		// carries only the date and the row ids, not authority. The three
		// routes sit behind the established portal boundary (nonce, active
		// clinician, trusted Clinic, eligible Location) and need both the create
		// and the cancel capability.
		register_rest_route(
			self::NS,
			'/doctor/portal/slots/day',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_slots_day( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace_slot_state( $r ),
					'args'                => [
						'date' => [
							'required' => true,
							'type'     => 'string',
						],
					],
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/slots/close',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_slots_close( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace_slot_state( $r ),
					'args'                => [
						'slot_ids' => [
							'required' => true,
						],
					],
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/slots/reopen',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_slots_reopen( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace_slot_state( $r ),
					'args'                => [
						'slot_ids' => [
							'required' => true,
						],
					],
				],
			]
		);

		// Phase 10 Medical Files — Visit Workspace file boundary. Same adapter
		// architecture as the rest of the Visit Workspace: portal-specific guard
		// in front of the established shared E16/E17 file behavior (which stays
		// untouched). The route carries the Visit selector; the body carries only
		// the file + category + visibility — never authority.
		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/files',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_upload_visit_file( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::FILE_UPLOAD ),
					'args'                => [
						'category'   => [
							'required' => false,
							'type'     => 'string',
							'default'  => 'other',
						],
						'visibility' => [
							'required' => false,
							'type'     => 'string',
							'default'  => 'patient_visible',
						],
					] + $this->workspace_inert_client_args(),
				],
			]
		);
		register_rest_route(
			self::NS,
			'/doctor/portal/visits/(?P<id>\d+)/files/(?P<file_id>\d+)/stream',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_stream_visit_file( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::FILE_READ ),
					'args'                => $this->workspace_inert_client_args(),
				],
			]
		);
		// Visit-scoped handwriting: every document/page selector is rebound to the Visit.
		$hw_base = '/doctor/portal/visits/(?P<id>\\d+)/handwriting';
		register_rest_route(
			self::NS,
			$hw_base,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_handwriting( $r, 'list' ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::MEDICAL_READ ),
					'args'                => $this->workspace_inert_client_args(),
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_handwriting( $r, 'create' ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::NOTE_CREATE ),
					'args'                => $this->workspace_inert_client_args(),
				],
			]
		);
		register_rest_route(
			self::NS,
			$hw_base . '/documents/(?P<document_id>\\d+)/pages',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => fn( WP_REST_Request $r ) => $this->workspace_handwriting( $r, 'add' ),
				'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::NOTE_CREATE ),
				'args'                => $this->workspace_inert_client_args(),
			]
		);
		register_rest_route(
			self::NS,
			$hw_base . '/pages/(?P<page_id>\\d+)',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_handwriting( $r, 'page' ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::MEDICAL_READ ),
					'args'                => $this->workspace_inert_client_args(),
				],
				[
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_handwriting( $r, 'save' ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace( $r, RolesAndCapabilities::NOTE_CREATE ),
					'args'                => $this->workspace_inert_client_args(),
				],
			]
		);

		// D8 — the doctor's own weekly schedule (portal boundary).
		//
		// The Clinic comes from the explicit selector header; the clinician is
		// Derived from the logged-in WordPress user. A clinician_id or clinic_id
		// sent in the body is ignored, so the request does not name somebody
		// else's schedule (ownership is re-checked on each write).
		register_rest_route(
			self::NS,
			'/doctor/portal/schedules',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_schedules_list( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace_schedule( $r ),
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_schedules_create( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace_schedule( $r ),
				],
			]
		);

		register_rest_route(
			self::NS,
			'/doctor/portal/schedules/(?P<id>\d+)',
			[
				[
					'methods'             => 'PUT, PATCH',
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_schedules_update( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace_schedule( $r ),
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => fn( WP_REST_Request $r ) => $this->workspace_schedules_delete( $r ),
					'permission_callback' => fn( WP_REST_Request $r ) => $this->perm_workspace_schedule( $r ),
				],
			]
		);
	}

	/**
	 * Preserve bounded operational-Location denial metadata when the established
	 * trusted-scope binder rejects an explicit Location before our Visit guard.
	 * This cannot turn a denial into authorization and never exposes eligible IDs.
	 *
	 * @param mixed $response Response from the existing binder.
	 * @param mixed $handler Matched REST handler.
	 * @param mixed $request Current REST request.
	 * @return mixed
	 */
	public function handwriting_location_denial( mixed $response, mixed $handler, mixed $request ): mixed {
		unset( $handler );
		if ( ! $response instanceof WP_Error || ! $request instanceof WP_REST_Request ) {
			return $response;
		}
		if ( 'CLINIC_SCOPE_UNAVAILABLE' !== $response->get_error_code() || ! preg_match( '#^/clinic/v1/doctor/portal/visits/([0-9]+)/handwriting(?:/|$)#', $request->get_route(), $matches ) ) {
			return $response;
		}
		// The scope-reason pass-through must not suppress this audit: the
		// handwriting denial is recorded exactly once, here, for the request.
		$clinic   = $request->get_header( 'X-CPMS-Clinic-Id' );
		$location = $request->get_header( 'X-CPMS-Location-Id' );
		if ( ! is_string( $clinic ) || ! ctype_digit( $clinic ) || ! is_string( $location ) || ! ctype_digit( $location ) ) {
			return $response;
		}
		$clinic_id   = (int) $clinic;
		$location_id = (int) $location;
		$user_id     = (int) get_current_user_id();
		if ( $clinic_id < 1 || $location_id < 1 || $user_id < 1 ) {
			return $response;
		}
		// Audit every trusted-binder denial on this live handwriting route.
		// The binder and the selector projection answer different questions
		// (Visit-bound continuity vs. selectable Locations), so re-deriving
		// "eligibility" here could wrongly suppress the denial audit.
		$this->workspace_handwriting_denial( (int) $matches[1], 'location' );
		return new WP_Error( 'CLINIC_SCOPE_UNAVAILABLE', $response->get_error_message(), [ 'status' => 403, 'reason' => 'location' ] );
	}

	/** Rebind every selector to the authorized Visit before calling the shared engine service. */
	private function workspace_handwriting( WP_REST_Request $r, string $operation ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		// Handwriting is a live clinical workspace, never a historical
		// projection: even the exact active Visit cannot keep it at an inactive
		// Location. The bounded reason is preserved for the portal envelope.
		$scope = App::scope();
		// The shared scope value object exposes established camelCase properties;
		// read them once through get_object_vars() so this boundary stays
		// WPCS-clean without renaming a published value-object contract.
		$scope_vars   = get_object_vars( $scope );
		$scope_loc    = (int) ( $scope_vars['locationId'] ?? 0 );
		$scope_clinic = (int) ( $scope_vars['clinicId'] ?? 0 );
		$active_loc   = $scope_loc > 0
			? App::db()->fetchValue(
				'SELECT id FROM ' . App::db()->table( 'cpms_locations' ) . ' WHERE id = %d AND clinic_id = %d AND is_active = 1 LIMIT 1',
				[ $scope_loc, $scope_clinic ]
			)
			: null;
		if ( null === $active_loc ) {
			$this->workspace_handwriting_denial( $visit_id, 'location', $r );
			return new WP_Error( 'CLINIC_SCOPE_UNAVAILABLE', 'Trusted clinic context is not available.', [ 'status' => 403, 'reason' => 'location' ] );
		}
		$guard = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			// A guard denial whose bounded reason is the operational Location is a
			// Location-scope denial: it must be audited as such, not as the route
			// operation, so the bounded reason and the audit agree.
			$guard_reason = (string) ( $guard->get_error_data()['reason'] ?? '' );
			$denial_kind  = 'CLINIC_SCOPE_UNAVAILABLE' === $guard->get_error_code() && 'location' === $guard_reason ? 'location' : $operation;
			$this->workspace_handwriting_denial( $visit_id, $denial_kind, $r );
			return $guard;
		}

		$document_id = (int) ( $r['document_id'] ?? 0 );
		$page_id     = (int) ( $r['page_id'] ?? 0 );
		if ( 'add' === $operation || 'page' === $operation || 'save' === $operation ) {
			$db = App::db();
			if ( 'add' === $operation ) {
				$document = $db->fetchRow(
					'SELECT id, visit_id, clinic_id FROM ' . $db->table( 'cpms_handwriting_documents' ) . ' WHERE id = %d LIMIT 1',
					[ $document_id ]
				);
			} else {
				$document = $db->fetchRow(
					'SELECT d.id, d.visit_id, d.clinic_id FROM ' . $db->table( 'cpms_handwriting_pages' ) . ' p INNER JOIN ' . $db->table( 'cpms_handwriting_documents' ) . ' d ON d.id = p.document_id WHERE p.id = %d LIMIT 1',
					[ $page_id ]
				);
			}
			// Even a valid foreign document/page is indistinguishable from a missing one.
			if ( null === $document || (int) $document['visit_id'] !== $visit_id || (int) $document['clinic_id'] !== (int) App::scope()->clinicId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- existing scope contract
				$this->workspace_handwriting_denial( $visit_id, $operation, $r );
				return new WP_Error( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', [ 'status' => 404 ] );
			}
		}

		$actor   = (int) wp_get_current_user()->ID;
		$service = App::handwritingService();
		try {
			switch ( $operation ) {
				case 'list':
					$list = $service->listDocuments( $actor, $visit_id ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- next statement assigns an array key, not a peer variable
					$list['autosave_sec'] = max( 2, (int) App::settingsFactory()->forClinic( (int) App::scope()->clinicId )->get( 'hw.autosave_sec', 5 ) ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- array key and established scope contract

					$scope        = App::scope();
					$eligible     = $this->eligible_locations_for_clinic( (int) $scope->clinicId, $actor ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- trusted scope property
					$location_id  = $scope->locationId ?? ( 1 === count( $eligible ) ? $eligible[0]['id'] : null ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- trusted scope property
					$clinician_id = $this->memberships->active_clinician_id_for_wp_user( $actor );

					$list['paper_context'] = null !== $location_id && null !== $clinician_id
						? \ClinicCore\Application\Handwriting\PrescriptionPaperContext::for_visit( App::db(), $visit_id, (int) $scope->clinicId, (int) $location_id, $clinician_id ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- trusted scope property
						: null;
					return $this->success( $list );
				case 'create':
					return $this->success( $service->createDocument( $actor, $visit_id, null, [] ), 201 );
				case 'add':
					$body = array_intersect_key( $this->workspace_body( $r ), array_flip( [ 'width', 'height', 'background_template' ] ) );
					return $this->success( $service->addPage( $actor, $document_id, $body ), 201 );
				case 'page':
					return $this->success( $service->getPage( $actor, $page_id ) );
				case 'save':
					$key = $this->idempotencyKey( $r );
					if ( null === $key ) {
						return $this->error( 'CLINIC_VALIDATION', 400, 'هدر Idempotency-Key (UUID) برای ذخیره دست‌خط الزامی است' );
					}
					$body   = array_intersect_key( $this->workspace_body( $r ), array_flip( [ 'client_revision', 'stroke_data', 'width', 'height', 'background_template', 'saved_by', 'conflict_reason' ] ) );
					$result = $service->savePage( $actor, $page_id, $body, $key );
					return $this->success( $result['response'], $result['status'] );
			}
		} catch ( \ClinicCore\Application\Handwriting\HandwritingException $e ) {
			return $this->error( $e->errorCode, $e->httpStatus, $e->getMessage(), $e->data ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- existing exception contract
		} catch ( \Throwable $e ) {
			error_log( '[CPMS][DoctorPortalController] handwriting: ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- existing controller convention
			return $this->error( 'CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور — لطفاً دوباره تلاش کنید' );
		}
		return $this->error( 'CLINIC_NOT_FOUND', 404, 'مراجعه یافت نشد' );
	}

	private function workspace_handwriting_denial( int $visit_id, string $operation, ?WP_REST_Request $request = null ): void {
		if ( null !== $request ) {
			// One audit per denied HTTP request, whichever layer denied it.
			$request->set_param( '_cpms_hw_audited', true );
		}
		$user = wp_get_current_user();
		App::audit()->log( 'FORBIDDEN_ACCESS_ATTEMPT', [ 'wp_user_id' => (int) $user->ID, 'role' => RolesAndCapabilities::ROLE_DOCTOR ], 'handwriting', $visit_id, null, null, null, [ 'operation' => $operation ] );
	}

	/**
	 * Record the denial audit for a handwriting request that the shared scope
	 * binder rejected before the route callback ran. Runs on the final response
	 * so early WP_Error short-circuits are still covered, and is idempotent with
	 * the controller-level denial through the per-request marker.
	 *
	 * @param mixed $response Final REST response.
	 * @param mixed $server   REST server instance.
	 * @param mixed $request  Current REST request.
	 * @return mixed
	 */
	public function handwriting_post_dispatch( mixed $response, mixed $server, mixed $request ): mixed {
		unset( $server );
		if ( ! $response instanceof WP_REST_Response || ! $request instanceof WP_REST_Request ) {
			return $response;
		}
		if ( true === $request->get_param( '_cpms_hw_audited' ) ) {
			return $response;
		}
		$data = $response->get_data();
		$code = is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '';
		if ( 'CLINIC_SCOPE_UNAVAILABLE' !== $code || 403 !== (int) $response->get_status() ) {
			return $response;
		}
		if ( ! preg_match( '#^/clinic/v1/doctor/portal/visits/([0-9]+)/handwriting(?:/|$)#', (string) $request->get_route(), $matches ) ) {
			return $response;
		}
		$this->workspace_handwriting_denial( (int) $matches[1], 'location', $request );
		return $response;
	}


	/**
	 * Portal entry boundary (WordPress-independent business access).
	 *
	 * Authority is CPMS data only: authenticated actor + server-derived ACTIVE
	 * clinician identity + at least one ACTIVE Clinic membership. The WordPress
	 * business role and the WordPress-global capability are NOT entry
	 * requirements any more — a Subscriber with a durable doctor membership uses
	 * the same portal. Nothing is widened by this: every Clinic the portal may
	 * offer is filtered by {@see self::eligible_portal_clinics()} (active
	 * Organization, clinician participation, scoped capability per Clinic) and
	 * every operational route re-authorizes through the trusted scope below.
	 */
	/**
	 * CPMS-20261224-167 — doctor self-service building-finance consent switch.
	 * Body: clinician_id (own row only), enabled bool, optional clinic_id.
	 * Audited in the service.
	 */
	private function building_finance_consent( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$user_id      = (int) ( wp_get_current_user()->ID ?? 0 );
		$clinician_id = (int) $r->get_param( 'clinician_id' );
		$enabled      = (bool) $r->get_param( 'enabled' );
		$raw_clinic   = $r->get_param( 'clinic_id' );
		$clinic_id    = null === $raw_clinic ? null : (int) $raw_clinic;
		try {
			$result = ( new BuildingFinanceConsentService() )->set_for_clinician( $user_id, $clinician_id, $enabled, $clinic_id );
		} catch ( \RuntimeException $e ) {
			return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'تغییر اجازهٔ مشاهدهٔ دادهٔ مالی فقط توسط خود پزشک و در ساختمان پزشکان ممکن است.', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
		}
		return $this->success( $result );
	}

	private function perm_doctor( WP_REST_Request $r ): bool|WP_Error {
		$nonce = $this->requireNonce( $r );
		if ( $nonce instanceof WP_Error ) {
			return $nonce;
		}
		$user = wp_get_current_user();
		if ( ! ( $user instanceof \WP_User ) || (int) $user->ID <= 0 ) {
			return new WP_Error( 'CLINIC_UNAUTHORIZED', 'Unauthorized', [ 'status' => 401, RestClinicContext::UNIFORM_403_MARKER => true ] );
		}
		$db            = App::db(); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment, keep readability
		$clinician_id = $db->fetchValue(
			'SELECT id FROM ' . $db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1',
			[ (int) $user->ID ]
		);
		if ( null === $clinician_id || (int) $clinician_id <= 0 ) {
			return new WP_Error( 'CLINIC_PERMISSION_DENIED', 'Doctor not linked to active clinician', [ 'status' => 403, RestClinicContext::UNIFORM_403_MARKER => true ] );
		}
		$active_clinics = $this->memberships->active_clinic_ids_for_user( (int) $user->ID );
		if ( [] === $active_clinics ) {
			return new WP_Error( 'CLINIC_SCOPE_UNAVAILABLE', 'No active clinic membership', [ 'status' => 403, RestClinicContext::UNIFORM_403_MARKER => true ] );
		}
		return true;
	}

	/**
	 * Phase 10 Slice 3 — Visit Workspace permission (portal boundary).
	 *
	 * Nonce + capability + doctor role + server-derived active clinician
	 * identity. Visit ownership / trusted-Location matching is enforced in
	 * {@see self::workspace_authorize_visit()} — the visit_id/location_id
	 * selectors never establish authority by themselves.
	 */
	private function perm_workspace( WP_REST_Request $r, string $cap ): bool|WP_Error {
		$nonce = $this->requireNonce( $r );
		if ( $nonce instanceof WP_Error ) {
			return $nonce;
		}
		$user = wp_get_current_user();
		if ( ! ( $user instanceof \WP_User ) || (int) $user->ID <= 0 ) {
			return new WP_Error( 'CLINIC_UNAUTHORIZED', 'Unauthorized', [ 'status' => 401, RestClinicContext::UNIFORM_403_MARKER => true ] );
		}
		$db           = App::db();
		$clinician_id = $db->fetchValue(
			'SELECT id FROM ' . $db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1',
			[ (int) $user->ID ]
		);
		if ( null === $clinician_id || (int) $clinician_id <= 0 ) {
			return new WP_Error( 'CLINIC_PERMISSION_DENIED', 'Doctor not linked to active clinician', [ 'status' => 403, RestClinicContext::UNIFORM_403_MARKER => true ] );
		}
		$clinic_id = $this->explicit_request_id( $r, 'X-CPMS-Clinic-Id', 'clinic_id' );
		if ( null === $clinic_id ) {
			if ( $this->has_request_selector( $r, 'X-CPMS-Clinic-Id', 'clinic_id' ) ) {
				return $this->error(
					'CLINIC_VALIDATION_FAILED',
					422,
					'Invalid clinic id.',
					[ 'field' => 'clinic_id' ]
				);
			}
			return $this->error(
				'CLINIC_SCOPE_REQUIRED',
				400,
				'Clinic scope required',
				[ 'field' => 'clinic_id', 'reason' => 'clinic_required' ]
			);
		}
		// Establish the trusted Clinic boundary BEFORE capability evaluation: a
		// foreign/unavailable Clinic is the established CLINIC_SCOPE_UNAVAILABLE
		// envelope, never a capability oracle. No Location is validated here yet,
		// so an endpoint capability DENY still precedes Location validation.
		$clinic_scope = RestClinicContext::verify_doctor_portal_clinic( (int) $user->ID, $clinic_id );
		if ( $clinic_scope instanceof WP_Error ) {
			return $clinic_scope;
		}
		if ( ! App::authorization_service()->can( (int) $user->ID, $clinic_id, $cap ) ) {
			return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید' );
		}
		$location_id = $this->explicit_request_id( $r, 'X-CPMS-Location-Id', 'location_id' );
		if ( null === $location_id ) {
			if ( $this->has_request_selector( $r, 'X-CPMS-Location-Id', 'location_id' ) ) {
				return $this->error(
					'CLINIC_VALIDATION_FAILED',
					422,
					'Invalid location id.',
					[ 'field' => 'location_id' ]
				);
			}
			return $this->error(
				'CLINIC_SCOPE_REQUIRED',
				400,
				'Location scope required',
				[ 'field' => 'location_id', 'reason' => 'location_required' ]
			);
		}
		$bound = RestClinicContext::bind_doctor_portal_scope_after_authorization(
			$r,
			(int) $user->ID,
			$clinic_id,
			$location_id
		);
		// The Doctor Portal binds its operational Location inside the permission
		// callback, after the shared trusted-Clinic binder has already returned:
		// a Location denial here is still a denial of this request and must carry
		// the same single audit as the route-level boundary.
		if (
			$bound instanceof WP_Error
			&& 'CLINIC_SCOPE_UNAVAILABLE' === $bound->get_error_code()
			&& 'location' === (string) ( $bound->get_error_data()['reason'] ?? '' )
			&& preg_match( '#^/clinic/v1/doctor/portal/visits/([0-9]+)/handwriting(?:/|$)#', (string) $r->get_route(), $matches )
		) {
			$this->workspace_handwriting_denial( (int) $matches[1], 'location', $r );
		}
		return $bound;
	}

	/**
	 * Phase 10 Slice 3 — Visit Workspace record read (portal boundary).
	 *
	 * Reuses the established E7 clinical record AFTER the portal-specific
	 * guard; the shared E7 contract itself stays untouched.
	 */
	private function workspace_record( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		return $this->workspace_wrap(
			fn() => App::clinicalService()->record( (int) wp_get_current_user()->ID, $visit_id )
		);
	}

	/**
	 * Relevant medical history for the authorized Visit inside the SAME trusted
	 * Clinic.
	 *
	 * Security invariants:
	 *  - Guarded by `perm_workspace( MEDICAL_READ )` AND `workspace_authorize_visit`,
	 *    so cross-Clinic, cross-Location, or other-doctor active Visit selectors
	 *    collapse to the canonical non-enumerating 404.
	 *  - Prior visits are strictly scoped to `v.clinic_id = $clinic_id AND v.patient_id = $patient_id AND v.id <> $visit_id`
	 *    (no cross-Clinic leakage).
	 *  - Query-level privacy filter on clinical notes: returns `patient_visible`
	 *    notes plus this clinician's OWN `doctor_private` notes ONLY when this
	 *    user holds scoped `PRIVATE_NOTE_READ` in `$clinic_id` (`DENY > GRANT > preset`
	 *    via `AuthorizationService::can()`, WordPress-independent for Subscriber
	 *    doctors). Another doctor's `doctor_private` notes are NEVER selected or
	 *    returned.
	 *  - Finalized prescriptions are returned only when the user holds scoped
	 *    `RX_READ` in `$clinic_id` via `AuthorizationService::can()`.
	 *  - Mandatory `MEDICAL_RECORD_VIEWED` audit runs inside `workspace_wrap`
	 *    before returning the payload; an audit failure aborts the response with
	 *    the standard `CLINIC_INTERNAL_ERROR` envelope and never leaks internals.
	 */
	private function workspace_medical_history( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}

		return $this->workspace_wrap(
			function () use ( $visit_id ): array {
				$user_id = (int) ( wp_get_current_user()->ID ?? 0 );
				$db      = App::db();
				$visit   = $db->fetchRow(
					'SELECT id, clinic_id, location_id, clinician_id, patient_id FROM ' . $db->table( 'cpms_visits' ) . ' WHERE id = %d LIMIT 1',
					[ $visit_id ]
				);
				if ( null === $visit ) {
					throw \ClinicCore\Application\Clinical\ClinicalException::of( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404 );
				}

				$clinic_id       = (int) $visit['clinic_id'];
				$clinician_id    = (int) $visit['clinician_id'];
				$patient_id      = (int) $visit['patient_id'];
				$actor_clinician = $this->memberships->active_clinician_id_for_wp_user( $user_id );
				if (
					null === $actor_clinician
					|| $actor_clinician !== $clinician_id
					|| ! $this->memberships->clinician_participates_in( $actor_clinician, $clinic_id )
				) {
					throw \ClinicCore\Application\Clinical\ClinicalException::of( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', 404 );
				}

				$patient = $db->fetchRow(
					'SELECT id, clinic_id, mrn, blood_group, medication_allergies, other_allergies, chronic_conditions, medical_history, surgery_history, current_medications FROM ' . $db->table( 'cpms_patients' ) . ' WHERE id = %d LIMIT 1',
					[ $patient_id ]
				);
				if ( null === $patient || (int) $patient['clinic_id'] !== $clinic_id ) {
					throw \ClinicCore\Application\Clinical\ClinicalException::of( 'CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404 );
				}

				$prior_rows = $db->fetchAll(
					'SELECT v.id, v.visit_date, v.status, v.clinician_id, c.full_name AS clinician_name'
					. ' FROM ' . $db->table( 'cpms_visits' ) . ' v'
					. ' LEFT JOIN ' . $db->table( 'cpms_clinicians' ) . ' c ON c.id = v.clinician_id'
					. ' WHERE v.clinic_id = %d AND v.patient_id = %d AND v.id <> %d'
					. ( null === App::doctor_patient_scope()->clinician_limit( $user_id, $clinic_id ) ? ' AND %d > 0' : ' AND v.clinician_id = %d' )
					. ' ORDER BY v.visit_date DESC, v.id DESC LIMIT 10',
					[ $clinic_id, $patient_id, $visit_id, $clinician_id ]
				);
				$prior_rows = is_array( $prior_rows ) ? $prior_rows : [];

				$authorization    = App::authorization_service();
				$can_read_private = $authorization->can( $user_id, $clinic_id, RolesAndCapabilities::PRIVATE_NOTE_READ );
				$can_read_rx      = $authorization->can( $user_id, $clinic_id, RolesAndCapabilities::RX_READ );

				$notes_by_visit = [];
				$rx_by_visit    = [];
				$fu_by_visit    = [];

				if ( [] !== $prior_rows ) {
					$prior_ids    = array_map( static fn( array $row ): int => (int) $row['id'], $prior_rows );
					$placeholders = implode( ',', array_fill( 0, count( $prior_ids ), '%d' ) );

					$note_rows = $db->fetchAll(
						'SELECT id, visit_id, category, visibility, content_text'
						. ' FROM ' . $db->table( 'cpms_clinical_notes' )
						. ' WHERE clinic_id = %d AND is_archived = 0 AND visit_id IN (' . $placeholders . ')'
						. " AND ( visibility = 'patient_visible' OR ( visibility = 'doctor_private' AND clinician_id = %d AND 1 = %d ) )"
						. ' ORDER BY id ASC',
						array_merge( [ $clinic_id ], $prior_ids, [ $clinician_id, $can_read_private ? 1 : 0 ] )
					);
					foreach ( is_array( $note_rows ) ? $note_rows : [] as $note ) {
						$vid                      = (int) $note['visit_id'];
						$notes_by_visit[ $vid ][] = [
							'id'           => (int) $note['id'],
							'category'     => (string) $note['category'],
							'visibility'   => (string) $note['visibility'],
							'content_text' => mb_substr( (string) $note['content_text'], 0, 500 ),
						];
					}

					if ( $can_read_rx ) {
						$rx_rows = $db->fetchAll(
							'SELECT id, visit_id, prescription_number'
							. ' FROM ' . $db->table( 'cpms_prescriptions' )
							. ' WHERE clinic_id = %d AND visit_id IN (' . $placeholders . ") AND status = 'finalized'"
							. ' ORDER BY id DESC',
							array_merge( [ $clinic_id ], $prior_ids )
						);
						$rx_rows = is_array( $rx_rows ) ? $rx_rows : [];
						if ( [] !== $rx_rows ) {
							$rx_ids          = array_map( static fn( array $rx ): int => (int) $rx['id'], $rx_rows );
							$rx_placeholders = implode( ',', array_fill( 0, count( $rx_ids ), '%d' ) );
							$item_rows       = $db->fetchAll(
								'SELECT prescription_id, generic_name, dose, frequency, duration_days'
								. ' FROM ' . $db->table( 'cpms_prescription_items' )
								. ' WHERE prescription_id IN (' . $rx_placeholders . ') ORDER BY id ASC',
								$rx_ids
							);
							$items_by_rx     = [];
							foreach ( is_array( $item_rows ) ? $item_rows : [] as $item ) {
								$rx_id                   = (int) $item['prescription_id'];
								$items_by_rx[ $rx_id ][] = [
									'generic_name'  => (string) $item['generic_name'],
									'dose'          => (string) $item['dose'],
									'frequency'     => (string) $item['frequency'],
									'duration_days' => null !== $item['duration_days'] ? (int) $item['duration_days'] : null,
								];
							}
							foreach ( $rx_rows as $rx ) {
								$vid                   = (int) $rx['visit_id'];
								$rx_id                 = (int) $rx['id'];
								$rx_by_visit[ $vid ][] = [
									'prescription_number' => (string) $rx['prescription_number'],
									'items'               => $items_by_rx[ $rx_id ] ?? [],
								];
							}
						}
					}

					$fu_rows = $db->fetchAll(
						'SELECT visit_id, is_needed, suggested_date, interval_days, reason, status'
						. ' FROM ' . $db->table( 'cpms_follow_ups' )
						. ' WHERE clinic_id = %d AND visit_id IN (' . $placeholders . ') ORDER BY id DESC',
						array_merge( [ $clinic_id ], $prior_ids )
					);
					foreach ( is_array( $fu_rows ) ? $fu_rows : [] as $fu ) {
						$vid                   = (int) $fu['visit_id'];
						$suggested             = isset( $fu['suggested_date'] ) && '' !== (string) $fu['suggested_date'] ? (string) $fu['suggested_date'] : null;
						$fu_by_visit[ $vid ][] = [
							'is_needed'             => 1 === (int) $fu['is_needed'],
							'suggested_date'        => $suggested,
							'suggested_date_jalali' => null !== $suggested
								? Jalali::format_display_ymd( $suggested )
								: null,
							'interval_days'         => null !== $fu['interval_days'] ? (int) $fu['interval_days'] : null,
							'reason'                => isset( $fu['reason'] ) ? (string) $fu['reason'] : '',
							'status'                => (string) $fu['status'],
						];
					}
				}

				$prior_visits = [];
				foreach ( $prior_rows as $pv ) {
					$vid            = (int) $pv['id'];
					$vdate          = (string) $pv['visit_date'];
					$prior_visits[] = [
						'visit_id'       => $vid,
						'visit_date'     => $vdate,
						'jalali_date'    => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $vdate )
							? Jalali::format_display_ymd( $vdate )
							: $vdate,
						'status'         => (string) $pv['status'],
						'clinician_name' => (string) ( $pv['clinician_name'] ?? '' ),
						'notes'          => $notes_by_visit[ $vid ] ?? [],
						'prescriptions'  => $rx_by_visit[ $vid ] ?? [],
						'follow_ups'     => $fu_by_visit[ $vid ] ?? [],
					];
				}

				$decode_json_list = static function ( $raw ): array {
					if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
						return [];
					}
					$decoded = json_decode( $raw, true );
					if ( ! is_array( $decoded ) ) {
						return [ trim( $raw ) ];
					}
					$clean = [];
					foreach ( $decoded as $entry ) {
						if ( is_scalar( $entry ) && '' !== trim( (string) $entry ) ) {
							$clean[] = trim( (string) $entry );
						}
					}
					return $clean;
				};

				App::audit()->log(
					'MEDICAL_RECORD_VIEWED',
					[
						'wp_user_id' => $user_id,
						'role'       => RolesAndCapabilities::ROLE_DOCTOR,
					],
					'visit',
					$visit_id,
					$patient_id,
					null,
					null,
					[
						'via'       => 'doctor_portal_medical_history',
						'clinic_id' => $clinic_id,
					],
					$clinic_id
				);

				$allergy_items = array_values(
					array_unique(
						array_merge(
							$decode_json_list( $patient['medication_allergies'] ?? null ),
							$decode_json_list( $patient['other_allergies'] ?? null )
						)
					)
				);

				return [
					'visit_id'        => $visit_id,
					'patient_summary' => [
						'mrn'                 => (string) ( $patient['mrn'] ?? '' ),
						'blood_group'         => isset( $patient['blood_group'] ) ? (string) $patient['blood_group'] : '',
						'allergies'           => $allergy_items,
						'chronic_conditions'  => $decode_json_list( $patient['chronic_conditions'] ?? null ),
						'current_medications' => $decode_json_list( $patient['current_medications'] ?? null ),
						'medical_history'     => isset( $patient['medical_history'] ) ? (string) $patient['medical_history'] : '',
						'surgery_history'     => isset( $patient['surgery_history'] ) ? (string) $patient['surgery_history'] : '',
					],
					'prior_visits'    => $prior_visits,
				];
			}
		);
	}

	/**
	 * Phase 10 Slice 3 — Visit Workspace note creation (portal boundary).
	 *
	 * Reuses the established E8 note creation (visibility validation,
	 * versioning, auditing) AFTER the portal-specific guard; the shared E8
	 * contract itself stays untouched.
	 */
	private function workspace_add_note( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		return $this->workspace_wrap(
			fn() => App::clinicalService()->addNote( (int) wp_get_current_user()->ID, $visit_id, $this->workspace_body( $r ) )
		);
	}

	/**
	 * Phase 10 Rx write — draft prescription creation (portal boundary).
	 *
	 * Reuses the established E10 create (structured item
	 * validation/enums/duration limits, drug_ref existence, established
	 * prescription number, draft lifecycle start, existing audit) AFTER the
	 * portal-specific Visit guard; the shared E10 contract stays untouched.
	 */
	private function workspace_create_prescription( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		return $this->workspace_wrap(
			fn() => App::clinicalService()->createPrescription( (int) wp_get_current_user()->ID, $visit_id, $this->workspace_body( $r ) )
		);
	}

	/**
	 * Phase 10 — recommendation authoring (portal boundary).
	 *
	 * Reuses the established E12 behavior (established type set, text
	 * validation, per-item patient visibility, server-derived ownership,
	 * existing audit) AFTER the portal-specific Visit guard; the shared E12
	 * contract itself stays untouched.
	 */
	private function workspace_add_recommendations( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		return $this->workspace_wrap(
			fn() => App::clinicalService()->addRecommendations( (int) wp_get_current_user()->ID, $visit_id, $this->workspace_body( $r ) )
		);
	}

	/**
	 * Phase 10 — follow-up authoring (portal boundary).
	 *
	 * Reuses the established E13 behavior (is_needed / suggested_date /
	 * interval_days / reason contract, existing audit, reminder processing
	 * left to the existing jobs path) AFTER the portal-specific Visit guard;
	 * the shared E13 contract itself stays untouched.
	 */
	private function workspace_add_follow_up( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		return $this->workspace_wrap(
			fn() => App::clinicalService()->addFollowUp( (int) wp_get_current_user()->ID, $visit_id, $this->workspace_body( $r ) )
		);
	}

	/**
	 * Phase 10 — Visit Complete (portal boundary).
	 *
	 * Thin adapter: the portal Visit guard (server-derived clinician, active
	 * Clinic, trusted Location, Visit ownership) runs FIRST, then the
	 * established E14 completeConsultation is reused unchanged — its Chief
	 * Complaint policy (422), state machine (409 on repeat/wrong state),
	 * history and audit. No extra audit and no finance side effect here.
	 */
	private function workspace_doctor_action( WP_REST_Request $r, string $event ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}

		$body = array_intersect_key( $this->workspace_body( $r ), array_flip( [ 'reason', 'room' ] ) );

		return $this->workspace_wrap(
			fn() => App::visitService()->transition( (int) wp_get_current_user()->ID, $visit_id, $event, $body )
		);
	}

	private function workspace_complete_consultation( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		return $this->workspace_wrap(
			fn() => App::clinicalService()->completeConsultation( (int) wp_get_current_user()->ID, $visit_id )
		);
	}

	// ==================================================================
	// C2 — free-slot open state (close / reopen) in the Doctor portal.
	// ==================================================================

	/**
	 * C2 — the three slot-state routes need BOTH the create and the cancel
	 * capability, and deny exactly like the Visit Workspace neighbours.
	 */
	private function perm_workspace_slot_state( WP_REST_Request $r ): bool|WP_Error {
		$guard = $this->perm_workspace( $r, RolesAndCapabilities::APPT_CREATE );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}

		$user_id   = (int) ( wp_get_current_user()->ID ?? 0 );
		$clinic_id = $this->explicit_request_id( $r, 'X-CPMS-Clinic-Id', 'clinic_id' );
		if ( $user_id <= 0 || null === $clinic_id || (int) $clinic_id <= 0 ) {
			return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید' );
		}
		if ( ! App::authorization_service()->can( $user_id, (int) $clinic_id, RolesAndCapabilities::APPT_CANCEL ) ) {
			return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید' );
		}

		return true;
	}

	/**
	 * C2 — trusted tenant of the slot-state routes: the bound Clinic, the
	 * server-derived clinician and the explicitly selected eligible Location.
	 * No part of it is client-provided authority.
	 *
	 * @return array{clinic_id: int, location_id: int, clinician_id: int}|WP_Error
	 */
	private function workspace_slot_state_tenant(): array|WP_Error {
		$clinic_id    = 0;
		$clinician_id = 0;
		$location_id  = 0;
		$guard        = $this->workspace_trusted_context( $clinic_id, $clinician_id, $location_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}

		return [
			'clinic_id'    => $clinic_id,
			'location_id'  => $location_id,
			'clinician_id' => $clinician_id,
		];
	}

	/**
	 * C2 — one day of the server-derived clinician in the trusted Location.
	 */
	private function workspace_slots_day( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$tenant = $this->workspace_slot_state_tenant();
		if ( $tenant instanceof WP_Error ) {
			return $tenant;
		}

		$date = trim( (string) ( $r['date'] ?? '' ) );

		return $this->slot_state_wrap(
			fn(): array => [
				'date'  => $date,
				'slots' => App::slot_open_state_service()->list_day(
					$tenant['clinic_id'],
					$tenant['location_id'],
					$tenant['clinician_id'],
					$date
				),
			]
		);
	}

	/**
	 * C2 — close the selected rows of the trusted day.
	 */
	private function workspace_slots_close( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->workspace_slot_state_change( $r, 'close' );
	}

	/**
	 * C2 — reopen the selected rows of the trusted day.
	 */
	private function workspace_slots_reopen( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->workspace_slot_state_change( $r, 'reopen' );
	}

	/**
	 * C2 — one close/reopen call. A row the service refuses is an ordinary
	 * answer, not an HTTP error: the envelope carries the applied ids and
	 * the refused ones with their code and their bounded Persian answer.
	 */
	private function workspace_slot_state_change( WP_REST_Request $r, string $action ): WP_REST_Response|WP_Error {
		$tenant = $this->workspace_slot_state_tenant();
		if ( $tenant instanceof WP_Error ) {
			return $tenant;
		}

		$actor_user_id = (int) ( wp_get_current_user()->ID ?? 0 );
		$slot_ids      = $this->slot_state_ids( $r );

		return $this->slot_state_wrap(
			function () use ( $tenant, $actor_user_id, $slot_ids, $action ): array {
				$service = App::slot_open_state_service();
				if ( 'close' === $action ) {
					$result = $service->close(
						$tenant['clinic_id'],
						$tenant['location_id'],
						$tenant['clinician_id'],
						$actor_user_id,
						$slot_ids
					);

					return [
						'closed'  => $result['closed'],
						'refused' => $this->slot_state_refused( $result['refused'] ),
					];
				}

				$result = $service->reopen(
					$tenant['clinic_id'],
					$tenant['location_id'],
					$tenant['clinician_id'],
					$actor_user_id,
					$slot_ids
				);

				return [
					'reopened' => $result['reopened'],
					'refused'  => $this->slot_state_refused( $result['refused'] ),
				];
			}
		);
	}

	/**
	 * @return array<int, mixed> The raw selector list; the service validates it.
	 */
	private function slot_state_ids( WP_REST_Request $r ): array {
		$body = $this->workspace_body( $r );
		$ids  = $body['slot_ids'] ?? null;
		if ( null === $ids ) {
			$ids = $r['slot_ids'] ?? null;
		}

		return is_array( $ids ) ? array_values( $ids ) : [];
	}

	/**
	 * @param array<int|string, string> $refused Slot id => refusal code.
	 *
	 * @return list<array{slot_id: int, code: string, message: string}>
	 */
	private function slot_state_refused( array $refused ): array {
		$messages = $this->slot_state_messages();
		$mapped   = [];
		foreach ( $refused as $slot_id => $code ) {
			$mapped[] = [
				'slot_id' => (int) $slot_id,
				'code'    => (string) $code,
				'message' => (string) ( $messages[ (string) $code ] ?? 'وضعیت این ساعت تغییر نکرد' ),
			];
		}

		return $mapped;
	}

	/**
	 * @return array<string, string> The fixed Persian answer of each refusal code.
	 */
	private function slot_state_messages(): array {
		return [
			SlotOpenStateService::REFUSED_HAS_BOOKING     => 'این ساعت نوبت دارد؛ از منشی بخواهید اول لغو کند',
			SlotOpenStateService::REFUSED_HAS_HOLD        => 'این ساعت در حال رزرو است؛ چند دقیقه بعد دوباره تلاش کنید',
			SlotOpenStateService::REFUSED_PAST            => 'این ساعت گذشته است',
			SlotOpenStateService::REFUSED_NOT_FOUND       => 'این ساعت پیدا نشد',
			SlotOpenStateService::REFUSED_ALREADY_CLOSED  => 'این ساعت از قبل بسته است',
			SlotOpenStateService::REFUSED_ALREADY_OPEN    => 'این ساعت از قبل باز است',
			SlotOpenStateService::REFUSED_NOT_IN_SCHEDULE => 'این ساعت دیگر در برنامهٔ هفتگی نیست و باز نمی‌شود',
		];
	}

	/**
	 * C2 envelope: a malformed selector list or date is a bounded 422 and
	 * changes nothing; a different failure keeps the portal convention.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 */
	private function slot_state_wrap( callable $callback ): WP_REST_Response|WP_Error {
		try {
			return $this->success( $callback() );
		} catch ( \InvalidArgumentException $e ) {
			unset( $e );
			return $this->error( 'CLINIC_VALIDATION_FAILED', 422, 'درخواست نامعتبر است' );
		} catch ( \Throwable $e ) {
			error_log( '[CPMS][DoctorPortalController] slot state: ' . get_class( $e ) . ': ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- established controller convention
			return $this->error( 'CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور — لطفاً دوباره تلاش کنید' );
		}
	}

	/**
	 * Phase 10 Rx write — draft finalize (portal boundary).
	 *
	 * The raw prescription_id is only a selector: the SERVER resolves its
	 * owning Visit and authorizes THAT Visit through the portal boundary
	 * before delegating to the established E11 transition (existing
	 * finalized_at, existing repeat-finalize 409 semantics, existing audit).
	 * The shared E11 contract stays untouched.
	 */
	private function workspace_finalize_prescription( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$rx_id = (int) $r['id'];
		$guard = $this->workspace_authorize_prescription( $rx_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		return $this->workspace_wrap(
			fn() => App::clinicalService()->finalizePrescription( (int) wp_get_current_user()->ID, $rx_id )
		);
	}

	/**
	 * Phase 13 Slice 1 — read-only structured prescription print projection.
	 * The Visit selector is authorized first; the prescription selector is then
	 * rebound to that exact persisted Visit in ClinicalService. The Location id
	 * comes only from the portal's trusted 0/1/N policy, never request data.
	 */
	private function workspace_print_prescription( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id            = (int) $r['id'];
		$prescription_id     = (int) $r['prescription_id'];
		$trusted_location_id = null;
		$guard               = $this->workspace_authorize_visit( $visit_id, $trusted_location_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		if ( null === $trusted_location_id || $trusted_location_id <= 0 ) {
			return $this->error( 'CLINIC_SCOPE_UNAVAILABLE', 403, 'Trusted clinic context is not available.', [ 'reason' => 'location' ] );
		}

		return $this->workspace_wrap(
			fn() => App::clinicalService()->finalized_prescription_for_portal_print(
				(int) wp_get_current_user()->ID,
				$visit_id,
				$prescription_id,
				$trusted_location_id
			)
		);
	}

	/**
	 * Phase 13 Slice 2 — bounded finalized structured-prescription history.
	 *
	 * Read-only. Authority is entirely server-derived (trusted Clinic +
	 * clinician<->WP-user mapping + CURRENT trusted Location under the strict
	 * 0/1/N policy). An inactive Location remains available for this read-only
	 * history projection only while the clinician has an active Visit there;
	 * every client-supplied identity argument is inert. The response carries only
	 * the privacy-minimal reprint row; listing a row
	 * never grants print authority — the existing Slice 1 print route
	 * re-validates independently.
	 */
	private function prescription_history( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		unset( $r );
		$clinic_id    = 0;
		$clinician_id = 0;
		$location_id  = 0;
		$context      = $this->workspace_trusted_context( $clinic_id, $clinician_id, $location_id, null, true );
		if ( $context instanceof WP_Error ) {
			return $context;
		}

		return $this->workspace_wrap(
			fn() => App::clinicalService()->finalized_prescription_history_for_portal(
				(int) wp_get_current_user()->ID,
				$clinic_id,
				$clinician_id,
				$location_id,
				self::HISTORY_RESULT_LIMIT,
				// The trusted-context guard above already established continuity:
				// this clinician has active treatment at the (possibly inactive)
				// Location, so read-only history stays available there.
				true
			)
		);
	}

	/**
	 * Client authority keys are deliberately inert at the portal file boundary:
	 * the SERVER derives patient/clinician/clinic/Location from the persisted
	 * authorized Visit (route selector + trusted selector headers only). Each
	 * key is dropped at arg sanitization — before the shared scope binder reads
	 * any selector — so a forged body key can never create authority, retarget
	 * a row, or block/alter a legitimate request (accepted Phase 10 contract:
	 * forged patient_id/clinician_id/clinic_id/location_id/visit_id are inert).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function workspace_inert_client_args(): array {
		return [
			'patient_id'   => [ 'required' => false, 'sanitize_callback' => static fn() => null ],
			'clinician_id' => [ 'required' => false, 'sanitize_callback' => static fn() => null ],
			'clinic_id'    => [ 'required' => false, 'sanitize_callback' => static fn() => null ],
			'location_id'  => [ 'required' => false, 'sanitize_callback' => static fn() => null ],
			'visit_id'     => [ 'required' => false, 'sanitize_callback' => static fn() => null ],
		];
	}

	/**
	 * Phase 10 Medical Files — Visit Workspace upload (portal boundary).
	 *
	 * The client may select ONLY: the Visit via the route, the uploaded file,
	 * category and visibility. The SERVER derives patient/clinician/clinic from
	 * the persisted authorized Visit and delegates storage/validation/audit to
	 * the established MedicalFileService (shared E16 — reused, never duplicated).
	 * Client patient_id/clinician_id/clinic_id/location_id/visit_id keys are
	 * never read — a forged key cannot create authority or re-target the upload.
	 */
	private function workspace_upload_visit_file( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		$limited = $this->rateLimit( $r, 'files:upload:' . (int) wp_get_current_user()->ID, 10, 3600 );
		if ( $limited instanceof WP_Error ) {
			return $limited;
		}
		// Server-derived patient — read only from the persisted authorized Visit.
		$db    = App::db();
		$visit = $db->fetchRow(
			'SELECT id, patient_id FROM ' . $db->table( 'cpms_visits' ) . ' WHERE id = %d LIMIT 1',
			[ $visit_id ]
		);
		if ( null === $visit ) {
			return new WP_Error( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', [ 'status' => 404 ] );
		}
		$actor      = (int) wp_get_current_user()->ID;
		$patient_id = (int) $visit['patient_id']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established snake_case row/domain name
		$category   = (string) ( $r['category'] ?? 'other' );
		$visibility = (string) ( $r['visibility'] ?? 'patient_visible' );
		$file       = $this->workspace_uploaded_file( $r );

		return $this->workspace_wrap(
			fn() => App::medicalFileService()->upload( $actor, $file, $patient_id, $visit_id, $category, $visibility ),
			201
		);
	}

	/**
	 * Phase 10 Medical Files — Visit Workspace secure open/download (portal
	 * boundary). The file_id is a selector ONLY: the persisted file -> Visit
	 * binding is checked against the authorized current Visit BEFORE any disk
	 * read, then the established protected MedicalFileService::stream (shared
	 * E17) does resource authorization, visibility and audit. A file of another
	 * Visit is never downloadable just because the patient matches; a null-Visit
	 * (patient-level) file never silently gains current-Visit authority. Every
	 * file-dimension denial shares one non-enumerating fingerprint.
	 */
	private function workspace_stream_visit_file( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$visit_id = (int) $r['id'];
		$guard    = $this->workspace_authorize_visit( $visit_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}
		$file_id = (int) $r['file_id'];
		$db      = App::db();
		$file    = $db->fetchRow(
			'SELECT id, visit_id FROM ' . $db->table( 'cpms_medical_attachments' ) . ' WHERE id = %d AND deleted_at IS NULL LIMIT 1',
			[ $file_id ]
		);
		if ( null === $file || null === $file['visit_id'] || (int) $file['visit_id'] !== $visit_id ) {
			return new WP_Error( 'CLINIC_NOT_FOUND', 'فایل یافت نشد', [ 'status' => 404 ] );
		}
		try {
			$payload = App::medicalFileService()->stream( (int) wp_get_current_user()->ID, $file_id );
		} catch ( \ClinicCore\Application\Clinical\ClinicalException $e ) {
			return $this->error( $e->errorCode, $e->httpStatus, $e->getMessage(), $e->data ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
		} catch ( \Throwable $e ) {
			unset( $e );
			error_log( '[CPMS][DoctorPortalController] unexpected stream: file ' . $file_id ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- established controller convention

			return $this->error( 'CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور — لطفاً دوباره تلاش کنید' );
		}
        // Same protected delivery contract as the established shared stream: the
        // stored bytes are served as they are, so core does not JSON-encode them
        // after the headers (and the raw Content-Length) were already sent.
        $bytes    = (string) $payload['content'];
        $response = new WP_REST_Response( $bytes, 200 );
        $response->header( 'Content-Type', $payload['mime_type'] );
        $response->header( 'Content-Length', (string) strlen( $bytes ) );
        $response->header( 'Content-Disposition', 'attachment; filename="' . rawurlencode( $payload['original_filename'] ) . '"' );
        $response->header( 'Cache-Control', 'private, max-age=0, no-cache' );
        $response->header( 'X-Content-Type-Options', 'nosniff' );
        RawDownload::arm( $response, $bytes );

		return $response;
	}

	/**
	 * Multipart upload payload ($_FILES shape). The portal file boundary accepts
	 * only this one file field plus category/visibility selectors.
	 *
	 * @return array{name?: string, tmp_name?: string, size?: int, error?: int}
	 */
	private function workspace_uploaded_file( WP_REST_Request $r ): array {
		$files = $r->get_file_params();
		if ( ! is_array( $files ) || ! isset( $files['file'] ) || ! is_array( $files['file'] ) ) {
			return [];
		}

		return $files['file'];
	}

	/**
	 * Establish authorized Clinic/clinician/Location scope before resolving the
	 * prescription selector. The query is limited to that tenant and clinician;
	 * inactive-Location finalization additionally requires an active Visit.
	 * Unknown and out-of-scope prescriptions collapse to the same 404.
	 */
	private function workspace_authorize_prescription( int $prescription_id ): bool|WP_Error {
		$clinic_id    = 0;
		$clinician_id = 0;
		$location_id  = 0;
		$context      = $this->workspace_trusted_context( $clinic_id, $clinician_id, $location_id, null, true );
		if ( $context instanceof WP_Error ) {
			return $context;
		}

		$visit_statuses = VisitMachine::ACTIVE_STATUSES;
		$placeholders   = implode( ',', array_fill( 0, count( $visit_statuses ), '%s' ) );
		$db             = App::db();
		$rx             = $db->fetchRow(
			'SELECT p.id, p.visit_id FROM ' . $db->table( 'cpms_prescriptions' ) . ' p' .
			' INNER JOIN ' . $db->table( 'cpms_visits' ) . ' v ON v.id = p.visit_id' .
			' INNER JOIN ' . $db->table( 'cpms_locations' ) . ' l ON l.id = v.location_id AND l.clinic_id = v.clinic_id' .
			' WHERE p.id = %d AND v.clinic_id = %d AND v.location_id = %d AND v.clinician_id = %d' .
			' AND (l.is_active = 1 OR (v.active = 1 AND v.status IN (' . $placeholders . '))) LIMIT 1',
			array_merge( [ $prescription_id, $clinic_id, $location_id, $clinician_id ], $visit_statuses )
		);
		if ( null === $rx ) {
			return new WP_Error( 'CLINIC_NOT_FOUND', 'نسخه یافت نشد', [ 'status' => 404 ] );
		}

		return $this->workspace_authorize_visit( (int) $rx['visit_id'] );
	}

	/**
	 * Server-derived Doctor Portal authority for the history projection (which
	 * has no Visit selector): trusted Clinic, server-derived clinician identity,
	 * and an explicitly selected eligible Location. An inactive Location is
	 * allowed only while this clinician has an active Visit there; an appointment
	 * alone cannot reopen unrelated historical workspace access.
	 *
	 * @param int $clinic_id    Out: trusted Clinic id.
	 * @param int $clinician_id Out: server-derived clinician id.
	 * @param int $location_id  Out: CURRENT trusted Location id.
	 */
	private function workspace_trusted_context(
		int &$clinic_id,
		int &$clinician_id,
		int &$location_id,
		?int $continuity_visit_id = null,
		bool $active_visit_continuity_only = false
	): bool|WP_Error {
		$user_id = (int) ( wp_get_current_user()->ID ?? 0 );

		// 1) Trusted Clinic scope — bound by RestClinicContext from selector headers.
		try {
			$scope = App::scope();
		} catch ( \Throwable $e ) {
			unset( $e );
			return new WP_Error( 'CLINIC_SCOPE_REQUIRED', 'Clinic scope required', [ 'status' => 400 ] );
		}
		if ( $scope->source !== ClinicScope::SOURCE_EXPLICIT ) {
			return new WP_Error(
				'CLINIC_SCOPE_REQUIRED',
				'Explicit Clinic scope required',
				[ 'status' => 400, 'field' => 'clinic_id', 'reason' => 'clinic_required' ]
			);
		}
		$clinic_id = (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract

		// 2) Server-derived clinician identity — never client-provided.
		try {
			$derived = $this->memberships->active_clinician_id_for_wp_user( $user_id );
		} catch ( \Throwable $e ) {
			unset( $e );
			$derived = null; // Ambiguous identities fail closed.
		}
		if ( null === $derived || ! $this->memberships->clinician_participates_in( $derived, $clinic_id ) ) {
			return new WP_Error( 'CLINIC_PERMISSION_DENIED', 'Doctor identity is not active in the trusted clinic', [ 'status' => 403 ] );
		}
		$clinician_id = (int) $derived;

		// 3) Explicit operational Location — no sole/primary inference. Inactive
		// Locations are eligible only for existing continuity, never new demand.
		$eligible_locations = $this->eligible_locations_for_clinic( $clinic_id, $user_id );
		$eligible_by_id     = [];
		foreach ( $eligible_locations as $eligible_location ) {
			$eligible_by_id[ (int) $eligible_location['id'] ] = $eligible_location;
		}
		if ( [] === $eligible_by_id ) {
			return new WP_Error( 'CLINIC_SCOPE_UNAVAILABLE', 'Trusted clinic context is not available.', [ 'status' => 403, 'reason' => 'location' ] );
		}
		$selected = $scope->locationId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
		if ( null === $selected ) {
			return new WP_Error(
				'CLINIC_SCOPE_REQUIRED',
				'Location scope required: explicit Location selection',
				[
					'status' => 400,
					'field'  => 'location_id',
					'reason' => 'location_required',
				]
			);
		}
		$selected = (int) $selected;
		if ( ! isset( $eligible_by_id[ $selected ] ) ) {
			return new WP_Error( 'CLINIC_SCOPE_UNAVAILABLE', 'Trusted clinic context is not available.', [ 'status' => 403, 'reason' => 'location' ] );
		}

		$location = $eligible_by_id[ $selected ];
		if ( ! $location['is_active'] ) {
			// Inactive Locations stay available only through continuity:
			//  - the read-only prescription-history projection requires active
			//    treatment by this clinician at this Location;
			//  - a Visit Workspace request requires the EXACT selected Visit to
			//    still be active for this clinician there.
			$continuity   = new DoctorPortalLocationEligibility( App::db(), $this->memberships );
			$can_continue = null !== $continuity_visit_id
				? $continuity->has_active_visit( $clinic_id, $user_id, $selected, $continuity_visit_id )
				: ( $active_visit_continuity_only && $continuity->has_active_visit_at_location( $clinic_id, $user_id, $selected ) );
			if ( ! $can_continue ) {
				return new WP_Error( 'CLINIC_SCOPE_UNAVAILABLE', 'Trusted clinic context is not available.', [ 'status' => 403, 'reason' => 'location' ] );
			}
		}
		$location_id = $selected;

		return true;
	}

	/**
	 * Portal-specific Visit Workspace authority — the narrow Doctor Portal
	 * boundary in front of the shared E7/E8 behavior.
	 *
	 * Authority = authenticated WP user + server-derived active clinician
	 * identity + explicitly selected trusted Clinic + explicitly selected,
	 * eligible operational Location (no sole/primary inference; foreign or
	 * unassigned selectors fail closed). An inactive Location is accepted only
	 * when the exact selected Visit is still active for this clinician.
	 *
	 * Raw visit_id/location_id remain selectors only; every foreign Visit
	 * selector fails non-enumerating with the established repository
	 * convention (404 CLINIC_NOT_FOUND).
	 */
	private function workspace_authorize_visit( int $visit_id, ?int &$trusted_location_id = null ): bool|WP_Error {
		$clinic_id    = 0;
		$clinician_id = 0;
		$location_id  = 0;
		$context      = $this->workspace_trusted_context( $clinic_id, $clinician_id, $location_id, $visit_id );
		if ( $context instanceof WP_Error ) {
			return $context;
		}

		// 4) Visit ownership — every mismatch is the same non-enumerating 404.
		$db    = App::db();
		$visit = $db->fetchRow(
			'SELECT id, clinic_id, location_id, clinician_id FROM ' . $db->table( 'cpms_visits' ) . ' WHERE id = %d LIMIT 1',
			[ $visit_id ]
		);
		if (
			null === $visit
			|| (int) $visit['clinic_id'] !== $clinic_id
			|| (int) $visit['location_id'] !== $location_id
			|| (int) $visit['clinician_id'] !== $clinician_id
		) {
			return new WP_Error( 'CLINIC_NOT_FOUND', 'مراجعه یافت نشد', [ 'status' => 404 ] );
		}

		$trusted_location_id = $location_id;

		return true;
	}

	/**
	 * Envelope for the reused ClinicalService/MedicalFileService calls (same
	 * convention as the shared clinical controller — bounded error codes, no
	 * raw leakage).
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 */
	private function workspace_wrap( callable $callback, int $status = 200 ): WP_REST_Response|WP_Error {
		try {
			return $this->success( $callback(), $status );
		} catch ( \ClinicCore\Application\Clinical\ClinicalException $e ) {
			return $this->error( $e->errorCode, $e->httpStatus, $e->getMessage(), $e->data ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
		} catch ( \ClinicCore\Domain\Visits\VisitException $e ) {
			return $this->error( $e->errorCode, $e->httpStatus, $e->getMessage(), $e->data ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
		} catch ( \Throwable $e ) {
			error_log( '[CPMS][DoctorPortalController] unexpected: ' . get_class( $e ) . ': ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- established controller convention
			return $this->error( 'CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور — لطفاً دوباره تلاش کنید' );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function workspace_body( WP_REST_Request $r ): array {
		$params = $r->get_json_params();
		if ( is_array( $params ) ) {
			return $params;
		}
		$params = $r->get_params();

		return is_array( $params ) ? $params : [];
	}

	private function context( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$user    = wp_get_current_user();
		$user_id = (int) ( $user->ID ?? 0 );
		$db      = App::db();

		$clinician_row  = $db->fetchRow(
			'SELECT id, full_name FROM ' . $db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1',
			[ $user_id ]
		);
		$clinician_id   = $clinician_row ? (int) $clinician_row['id'] : 0;
		$clinician_name = $clinician_row ? (string) $clinician_row['full_name'] : '';
		$clinics        = $this->eligible_portal_clinics( $user_id, $clinician_id );

		$selected_clinic_id   = $this->explicit_request_id( $r, 'X-CPMS-Clinic-Id', 'clinic_id' );
		$selected_location_id = $this->explicit_request_id( $r, 'X-CPMS-Location-Id', 'location_id' );
		if ( null === $selected_clinic_id && $this->has_request_selector( $r, 'X-CPMS-Location-Id', 'location_id' ) ) {
			return $this->error(
				'CLINIC_VALIDATION_FAILED',
				422,
				'Location cannot establish Clinic.',
				[ 'field' => 'location_id' ]
			);
		}

		$current_clinic     = null;
		$current_location   = null;
		$eligible_locations = [];
		if ( null !== $selected_clinic_id ) {
			foreach ( $clinics as $clinic ) {
				if ( (int) $clinic['id'] === $selected_clinic_id ) {
					$current_clinic = $clinic;
					break;
				}
			}
			if ( null === $current_clinic ) {
				return $this->error(
					'CLINIC_SCOPE_UNAVAILABLE',
					403,
					'Trusted clinic context is not available.',
					[ 'reason' => 'membership' ]
				);
			}
			$eligible_locations = $this->eligible_locations_for_clinic( $selected_clinic_id, $user_id );
		}

		if ( null !== $selected_location_id ) {
			foreach ( $eligible_locations as $location ) {
				if ( (int) $location['id'] === $selected_location_id ) {
					$current_location = $location;
					break;
				}
			}
			if ( null === $current_location ) {
				return $this->error(
					'CLINIC_SCOPE_UNAVAILABLE',
					403,
					'Trusted clinic context is not available.',
					[ 'reason' => 'location' ]
				);
			}
		}

		return $this->success(
			[
				'doctor'               => [
					'wp_user_id'     => $user_id,
					'clinician_id'   => $clinician_id,
					'clinician_name' => $clinician_name,
					'display_name'   => (string) $user->display_name,
				],
				'clinics'              => $clinics,
				'current_clinic'       => $current_clinic,
				'current_location'     => $current_location,
				'selected_clinic_id'   => $selected_clinic_id,
				'selected_location_id' => $selected_location_id,
				'eligible_locations'   => $eligible_locations,
			]
		);
	}

	private function clinics( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		unset( $r );
		$user_id      = (int) wp_get_current_user()->ID;
		$clinician_id = $this->memberships->active_clinician_id_for_wp_user( $user_id );

		return $this->success( [ 'clinics' => $this->eligible_portal_clinics( $user_id, (int) ( $clinician_id ?? 0 ) ) ] );
	}

	private function locations( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$user_id   = (int) ( wp_get_current_user()->ID ?? 0 );
		$clinic_id = $this->explicit_request_id( $r, 'X-CPMS-Clinic-Id', 'clinic_id' );
		if ( null === $clinic_id ) {
			if ( $this->has_request_selector( $r, 'X-CPMS-Clinic-Id', 'clinic_id' ) ) {
				return $this->error(
					'CLINIC_VALIDATION_FAILED',
					422,
					'Invalid clinic id.',
					[ 'field' => 'clinic_id' ]
				);
			}
			return $this->error(
				'CLINIC_SCOPE_REQUIRED',
				400,
				'Clinic scope required for locations',
				[ 'field' => 'clinic_id', 'reason' => 'clinic_required' ]
			);
		}

		$clinician_id = $this->memberships->active_clinician_id_for_wp_user( $user_id );
		$clinics      = $this->eligible_portal_clinics( $user_id, (int) ( $clinician_id ?? 0 ) );
		$authorized   = false;
		foreach ( $clinics as $clinic ) {
			if ( (int) $clinic['id'] === $clinic_id ) {
				$authorized = true;
				break;
			}
		}
		if ( ! $authorized ) {
			return $this->error(
				'CLINIC_SCOPE_UNAVAILABLE',
				403,
				'Trusted clinic context is not available.',
				[ 'reason' => 'membership' ]
			);
		}

		return $this->success(
			[
				'locations' => $this->eligible_locations_for_clinic( $clinic_id, $user_id ),
				'clinic_id' => $clinic_id,
			]
		);
	}

	/**
	 * Clinic choices are the intersection of active durable memberships,
	 * active Organization scopes, clinician participation, and scoped Portal
	 * authority. AuthorizationService is the only capability resolver, so an
	 * explicit membership DENY always wins over the Doctor role preset.
	 *
	 * @return list<array{id:int,name:string,slug:string,organization_id:int}>
	 */
	private function eligible_portal_clinics( int $user_id, int $clinician_id ): array {
		if ( $user_id <= 0 || $clinician_id <= 0 ) {
			return [];
		}
		$memberships = $this->memberships->active_for_user( $user_id );
		$clinic_ids  = array_values(
			array_unique(
				array_filter(
					array_map( static fn( array $m ): int => (int) ( $m['clinic_id'] ?? 0 ), $memberships ),
					static fn( int $id ): bool => $id > 0
				)
			)
		);
		if ( $clinic_ids === [] ) {
			return [];
		}

		$placeholders  = implode( ',', array_fill( 0, count( $clinic_ids ), '%d' ) );
		$org_rows      = App::db()->fetchAll(
			'SELECT c.id, c.organization_id, o.status AS organization_status FROM ' . App::db()->table( 'cpms_clinics' ) . ' c'
			. ' INNER JOIN ' . App::db()->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id'
			. " WHERE c.id IN ({$placeholders})",
			$clinic_ids
		);
		$organizations = [];
		foreach ( is_array( $org_rows ) ? $org_rows : [] as $row ) {
			$organizations[ (int) $row['id'] ] = $row;
		}

		$authorized    = [];
		$authorization = App::authorization_service();
		foreach ( $memberships as $membership ) {
			$clinic_id = (int) ( $membership['clinic_id'] ?? 0 );
			$org       = $organizations[ $clinic_id ] ?? null;
			if ( $clinic_id <= 0 || $org === null || (string) $org['organization_status'] !== 'active' ) {
				continue;
			}
			if ( ! $this->memberships->clinician_participates_in( $clinician_id, $clinic_id ) ) {
				continue;
			}
			if (
				! $authorization->can( $user_id, $clinic_id, RolesAndCapabilities::QUEUE_READ )
				|| ! $authorization->can( $user_id, $clinic_id, RolesAndCapabilities::MEDICAL_READ )
			) {
				continue;
			}
			$authorized[] = [
				'id'              => $clinic_id,
				'name'            => (string) ( $membership['clinic_name'] ?? 'Clinic ' . $clinic_id ),
				'slug'            => (string) ( $membership['clinic_slug'] ?? '' ),
				'organization_id' => (int) $org['organization_id'],
			];
		}

		return $authorized;
	}

	private function explicit_request_id( WP_REST_Request $r, string $header, string $param ): ?int {
		$header_raw = $r->get_header( $header );
		$param_raw  = $r->get_param( $param );
		$header_id  = $this->parse_selector_id( $header_raw );
		$param_id   = $this->parse_selector_id( $param_raw );
		$has_header = null !== $header_raw && '' !== $header_raw && false !== $header_raw;
		$has_param  = null !== $param_raw && '' !== $param_raw && false !== $param_raw;

		if (
			( $has_header && null === $header_id )
			|| ( $has_param && null === $param_id )
			|| ( null !== $header_id && null !== $param_id && $header_id !== $param_id )
		) {
			return null;
		}

		return $header_id ?? $param_id;
	}

	private function parse_selector_id( mixed $raw ): ?int {
		if ( is_int( $raw ) && $raw > 0 ) {
			return $raw;
		}
		if ( is_string( $raw ) && preg_match( '/^[1-9][0-9]{0,18}$/', $raw ) === 1 ) {
			return (int) $raw;
		}

		return null;
	}

	private function has_request_selector( WP_REST_Request $r, string $header, string $param ): bool {
		$header_raw = $r->get_header( $header );
		$param_raw  = $r->get_param( $param );

		return $this->explicit_request_id( $r, $header, $param ) !== null
			|| ( null !== $header_raw && '' !== $header_raw && false !== $header_raw )
			|| ( null !== $param_raw && '' !== $param_raw && false !== $param_raw );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function eligible_locations_for_clinic( int $clinic_id, int $wp_user_id ): array {
		return ( new DoctorPortalLocationEligibility( App::db(), $this->memberships ) )
			->eligible_locations( $clinic_id, $wp_user_id );
	}

	/**
	 * A doctor bound to a Location subset may schedule only inside that subset;
	 * another Location of the Clinic is refused. An id that is absent or not a
	 * positive number is left to ScheduleService, which keeps today's answer.
	 */
	private function assert_schedule_location_allowed( WP_REST_Request $r, int $clinic_id ): void {
		$body   = $this->workspace_body( $r );
		$wanted = (int) ( $body['location_id'] ?? 0 );
		if ( $wanted <= 0 ) {
			return;
		}
		$actor = (int) ( wp_get_current_user()->ID ?? 0 );
		if ( ! in_array( $wanted, $this->eligible_location_ids_for_clinic( $clinic_id, $actor ), true ) ) {
			throw BookingException::of( 'CLINIC_NOT_FOUND', 'محل یافت نشد', 404 );
		}
	}

	/**
	 * @return list<int>
	 */
	private function eligible_location_ids_for_clinic( int $clinic_id, int $wp_user_id ): array {
		return array_map(
			static fn( array $location ): int => (int) $location['id'],
			$this->eligible_locations_for_clinic( $clinic_id, $wp_user_id )
		);
	}

	/**
	 * D8 — one trusted identity for the weekly-schedule routes.
	 *
	 * Explicit Clinic selector (header or body) → trusted Clinic verified for
	 * this user → the ACTIVE clinician row of the logged-in user (two rows are
	 * ambiguous and fail closed) → participation in the trusted Clinic. The
	 * returned scope carries the Clinic and no Location: a schedule row names
	 * its own Location and ScheduleService validates it against the trusted
	 * Clinic.
	 *
	 * @return array{clinic_id: int, clinician_id: int, scope: ClinicScope}|WP_Error
	 */
	private function schedule_identity( WP_REST_Request $r ): array|WP_Error {
		$user = wp_get_current_user();
		if ( ! ( $user instanceof \WP_User ) || (int) $user->ID <= 0 ) {
			return new WP_Error( 'CLINIC_UNAUTHORIZED', 'Unauthorized', [ 'status' => 401, RestClinicContext::UNIFORM_403_MARKER => true ] );
		}
		$clinic_id = $this->explicit_request_id( $r, 'X-CPMS-Clinic-Id', 'clinic_id' );
		if ( null === $clinic_id ) {
			if ( $this->has_request_selector( $r, 'X-CPMS-Clinic-Id', 'clinic_id' ) ) {
				return $this->error( 'CLINIC_VALIDATION_FAILED', 422, 'Invalid clinic id.', [ 'field' => 'clinic_id' ] );
			}

			return $this->error( 'CLINIC_SCOPE_REQUIRED', 400, 'Clinic scope required', [ 'field' => 'clinic_id', 'reason' => 'clinic_required' ] );
		}
		$verified = RestClinicContext::verify_doctor_portal_clinic( (int) $user->ID, (int) $clinic_id );
		if ( $verified instanceof WP_Error ) {
			return $verified;
		}
		try {
			$clinician_id = $this->memberships->active_clinician_id_for_wp_user( (int) $user->ID );
		} catch ( \Throwable $e ) {
			unset( $e );
			$clinician_id = null; // Two active clinician rows: ambiguous, fail closed.
		}
		if ( null === $clinician_id || ! $this->memberships->clinician_participates_in( (int) $clinician_id, (int) $clinic_id ) ) {
			return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید' );
		}
		try {
			$scope = ( new TrustedClinicEstablisher( App::db(), $this->memberships ) )
				->establish_for_doctor_portal( (int) $user->ID, (int) $clinic_id, null );
		} catch ( \ClinicCore\Application\Scope\ScopeRequiredException $e ) {
			unset( $e );
			return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید' );
		}

		return [
			'clinic_id'    => (int) $clinic_id,
			'clinician_id' => (int) $clinician_id,
			'scope'        => $scope,
		];
	}

	/**
	 * D8 — the weekly-schedule boundary: nonce, then the trusted identity. No
	 * capability is asked for; a doctor reaches only the clinician row that
	 * belongs to their own WordPress user.
	 */
	private function perm_workspace_schedule( WP_REST_Request $r ): bool|WP_Error {
		$nonce = $this->requireNonce( $r );
		if ( $nonce instanceof WP_Error ) {
			return $nonce;
		}
		$identity = $this->schedule_identity( $r );
		if ( $identity instanceof WP_Error ) {
			return $identity;
		}

		return true;
	}

	/**
	 * Run one weekly-schedule operation with the trusted Clinic scope set for
	 * the duration of the call and restore whatever scope the request had
	 * afterwards. A service refusal keeps its code, HTTP status and Persian
	 * message so the portal prints it unchanged.
	 *
	 * @param callable(array{clinic_id: int, clinician_id: int, scope: ClinicScope}): array<string, mixed> $callback
	 */
	private function workspace_schedule_wrap( WP_REST_Request $r, callable $callback ): WP_REST_Response|WP_Error {
		$identity = $this->schedule_identity( $r );
		if ( $identity instanceof WP_Error ) {
			return $identity;
		}
		$previous = ScopeContext::tryGet();
		ScopeContext::set( $identity['scope'] );
		try {
			return $this->success( $callback( $identity ) );
		} catch ( BookingException $e ) {
			return $this->error( $e->errorCode, $e->httpStatus, $e->getMessage(), $e->data ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style, established contract
		} catch ( \Throwable $e ) {
			error_log( '[CPMS][DoctorPortalController] weekly schedule: ' . get_class( $e ) . ': ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- established controller convention
			return $this->error( 'CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور — لطفاً دوباره تلاش کنید' );
		} finally {
			if ( $previous instanceof ClinicScope ) {
				ScopeContext::set( $previous );
			} else {
				ScopeContext::clear();
			}
		}
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	private function workspace_schedules_list( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->workspace_schedule_wrap(
			$r,
			function ( array $identity ): array {
				$rows = App::scheduleService()->list( (int) $identity['clinician_id'] );
				$out  = [];
				foreach ( $rows as $row ) {
					$out[] = $this->schedule_row_payload( (array) $row, (int) $identity['clinic_id'], (int) $identity['clinician_id'] );
				}

				return [
					'schedules' => $out,
					'locations' => $this->schedule_clinic_locations( (int) $identity['clinic_id'], (int) ( wp_get_current_user()->ID ?? 0 ) ),
				];
			}
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	private function workspace_schedules_create( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->workspace_schedule_wrap(
			$r,
			function ( array $identity ) use ( $r ): array {
				// A Location outside the doctor's own subset answers exactly like
				// an unusable one: no other Location of the Clinic is disclosed.
				$this->assert_schedule_location_allowed( $r, (int) $identity['clinic_id'] );
				$body   = $this->workspace_body( $r );
				$fields = [
					// The clinician comes from the logged-in doctor, not the payload.
					'clinician_id' => (int) $identity['clinician_id'],
					'day_of_week'  => $body['day_of_week'] ?? '',
					'location_id'  => $body['location_id'] ?? '',
					'start_time'   => (string) ( $body['start_time'] ?? '' ),
					'end_time'     => (string) ( $body['end_time'] ?? '' ),
					'is_active'    => $body['is_active'] ?? 1,
				];
				foreach ( [ 'break_start', 'break_end', 'appointment_duration_min', 'slot_capacity' ] as $key ) {
					if ( array_key_exists( $key, $body ) ) {
						$fields[ $key ] = $body[ $key ];
					}
				}
				$actor = (int) ( wp_get_current_user()->ID ?? 0 );
				$view  = App::scheduleService()->create( $actor, $fields );
				$id    = (int) ( $view['id'] ?? 0 );
				// The stored row must carry this doctor and this Clinic.
				$this->assert_own_schedule_row( $id, (int) $identity['clinic_id'], (int) $identity['clinician_id'] );

				return [ 'schedule' => $this->schedule_row_payload( $view, (int) $identity['clinic_id'], (int) $identity['clinician_id'] ) ];
			}
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	private function workspace_schedules_update( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->workspace_schedule_wrap(
			$r,
			function ( array $identity ) use ( $r ): array {
				$schedule_id = (int) $r['id'];
				// A row of another doctor answers exactly like a missing row.
				$this->own_schedule_row( $schedule_id, (int) $identity['clinic_id'], (int) $identity['clinician_id'] );
				$body   = $this->workspace_body( $r );
				$fields = [];
				// Day, Location and the row's clinician are not client-writable.
				foreach ( [ 'start_time', 'end_time', 'break_start', 'break_end', 'appointment_duration_min', 'slot_capacity', 'is_active' ] as $key ) {
					if ( array_key_exists( $key, $body ) ) {
						$fields[ $key ] = $body[ $key ];
					}
				}
				$actor = (int) ( wp_get_current_user()->ID ?? 0 );
				$view  = App::scheduleService()->update( $actor, $schedule_id, $fields );
				$this->assert_own_schedule_row( $schedule_id, (int) $identity['clinic_id'], (int) $identity['clinician_id'] );

				return [ 'schedule' => $this->schedule_row_payload( $view, (int) $identity['clinic_id'], (int) $identity['clinician_id'] ) ];
			}
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	private function workspace_schedules_delete( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->workspace_schedule_wrap(
			$r,
			function ( array $identity ) use ( $r ): array {
				$schedule_id = (int) $r['id'];
				$this->own_schedule_row( $schedule_id, (int) $identity['clinic_id'], (int) $identity['clinician_id'] );
				$actor = (int) ( wp_get_current_user()->ID ?? 0 );
				$done  = App::scheduleService()->delete( $actor, $schedule_id );
				if ( true !== (bool) ( $done['deleted'] ?? false ) || null !== $this->schedule_stored_row( $schedule_id, (int) $identity['clinic_id'] ) ) {
					throw BookingException::of( 'CLINIC_INTERNAL_ERROR', 'برنامه حذف نشد؛ دوباره تلاش کنید', 500 );
				}

				return [ 'id' => $schedule_id, 'deleted' => true ];
			}
		);
	}

	/**
	 * The stored row of this doctor in the trusted Clinic; a row that belongs to
	 * somebody else (or does not exist) answers as «برنامه یافت نشد».
	 *
	 * @return array<string, mixed>
	 */
	private function own_schedule_row( int $schedule_id, int $clinic_id, int $clinician_id ): array {
		$row = $this->schedule_stored_row( $schedule_id, $clinic_id );
		if ( null === $row || (int) ( $row['clinician_id'] ?? 0 ) !== $clinician_id ) {
			throw BookingException::of( 'CLINIC_NOT_FOUND', 'برنامه یافت نشد', 404 );
		}

		return $row;
	}

	private function assert_own_schedule_row( int $schedule_id, int $clinic_id, int $clinician_id ): void {
		$row = $this->schedule_stored_row( $schedule_id, $clinic_id );
		if ( null === $row || (int) ( $row['clinician_id'] ?? 0 ) !== $clinician_id || (int) ( $row['clinic_id'] ?? 0 ) !== $clinic_id ) {
			throw BookingException::of( 'CLINIC_INTERNAL_ERROR', 'برنامه ذخیره نشد؛ دوباره تلاش کنید', 500 );
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function schedule_stored_row( int $schedule_id, int $clinic_id ): ?array {
		if ( $schedule_id <= 0 || $clinic_id <= 0 ) {
			return null;
		}

		return ( new ScheduleRepository( App::db() ) )->findForClinic( $schedule_id, $clinic_id );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function schedule_row_payload( array $row, int $clinic_id, int $clinician_id ): array {
		$day         = (int) ( $row['day_of_week'] ?? 0 );
		$location_id = (int) ( $row['location_id'] ?? 0 );
		$break_start = $row['break_start'] ?? null;
		$break_end   = $row['break_end'] ?? null;

		return [
			'id'                       => (int) ( $row['id'] ?? 0 ),
			'day_of_week'              => $day,
			'start_time'               => substr( (string) ( $row['start_time'] ?? '' ), 0, 5 ),
			'end_time'                 => substr( (string) ( $row['end_time'] ?? '' ), 0, 5 ),
			'break_start'              => null === $break_start ? null : substr( (string) $break_start, 0, 5 ),
			'break_end'                => null === $break_end ? null : substr( (string) $break_end, 0, 5 ),
			'appointment_duration_min' => (int) ( $row['appointment_duration_min'] ?? 0 ),
			'slot_capacity'            => (int) ( $row['slot_capacity'] ?? 0 ),
			'is_active'                => (bool) ( $row['is_active'] ?? false ),
			'location_id'              => $location_id,
			'location_name'            => $this->schedule_location_name( $clinic_id, $location_id ),
			'booked_ahead'             => $this->schedule_booked_ahead( $clinic_id, $clinician_id, $location_id, $day ),
		];
	}

	private function schedule_location_name( int $clinic_id, int $location_id ): string {
		if ( $location_id <= 0 ) {
			return '';
		}
		$name = App::db()->fetchValue(
			'SELECT name FROM ' . App::db()->table( 'cpms_locations' ) . ' WHERE id = %d AND clinic_id = %d LIMIT 1',
			[ $location_id, $clinic_id ]
		);

		return null === $name ? '' : (string) $name;
	}

	/**
	 * @return list<array{id: int, name: string}>
	 */
	private function schedule_clinic_locations( int $clinic_id, int $wp_user_id ): array {
		$allowed = array_fill_keys( $this->eligible_location_ids_for_clinic( $clinic_id, $wp_user_id ), true );
		$rows    = App::db()->fetchAll(
			'SELECT id, name FROM ' . App::db()->table( 'cpms_locations' )
			. ' WHERE clinic_id = %d AND is_active = 1 ORDER BY is_primary DESC, name, id',
			[ $clinic_id ]
		);
		$out     = [];
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			// A doctor bound to a Location subset is offered only that subset; a
			// Clinic-wide doctor keeps the full list of active Locations.
			if ( ! isset( $allowed[ $id ] ) ) {
				continue;
			}
			$out[] = [ 'id' => $id, 'name' => (string) $row['name'] ];
		}

		return $out;
	}

	/**
	 * Future slots of this doctor on this weekday that already carry a booking.
	 * The portal prints them before a delete so the doctor knows the day is not
	 * empty (the service keeps those appointments; the hours stop being offered).
	 *
	 * Iranian weekday numbering: 0 = شنبه … 6 = جمعه. MySQL DAYOFWEEK() is
	 * 1 = Sunday … 7 = Saturday, so Saturday maps to 0 and the rest keep their
	 * number.
	 */
	private function schedule_booked_ahead( int $clinic_id, int $clinician_id, int $location_id, int $day_of_week ): int {
		if ( $location_id <= 0 ) {
			return 0;
		}
		$count = App::db()->fetchValue(
			'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_schedule_slots' )
			. ' WHERE clinic_id = %d AND clinician_id = %d AND location_id = %d AND booked_count > 0 AND slot_date >= %s'
			. ' AND IF(DAYOFWEEK(slot_date) = 7, 0, DAYOFWEEK(slot_date)) = %d',
			[ $clinic_id, $clinician_id, $location_id, gmdate( 'Y-m-d' ), $day_of_week ]
		);

		return (int) $count;
	}
}
