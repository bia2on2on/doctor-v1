<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Recall\RecallAccess;
use ClinicCore\Application\Recall\RecallService;
use ClinicCore\Application\Sms\PatternGuard;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Recall\RecallPreset;
use ClinicCore\Domain\Recall\RecallStatus;
use ClinicCore\Domain\Sms\SmsEvents;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * REST routes for the return reminder (CPMS-20261224-052).
 *
 * Each route runs the same two checks before it touches a row:
 *   1. the actor is signed in and the request carries a valid REST nonce
 *      (`permission_callback`), and
 *   2. `RecallAccess` says the actor may do this, in THIS Clinic, for THIS
 *      patient. A doctor is narrowed to their own patients; a secretary sees
 *      their own practice; anybody else is refused (box B2).
 *
 * The clinic id comes from the existing clinic context, and stays out of the
 * request body, which keeps the call pinned to the caller's own practice.
 */
final class RecallController extends RestBase {

    public function __construct(
        private readonly RecallService $recalls,
        private readonly RecallAccess $access
    ) {
    }

    public function register_routes(): void {
        $auth = [ $this, 'authenticated' ];

        register_rest_route(
            self::NS,
            '/recalls',
            [
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'list_upcoming' ],
					'permission_callback' => $auth,
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'create' ],
					'permission_callback' => $auth,
				],
			]
        );

        register_rest_route(
            self::NS,
            '/recalls/(?P<id>\d+)',
            [
				[
					'methods'             => 'PATCH',
					'callback'            => [ $this, 'change' ],
					'permission_callback' => $auth,
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'cancel' ],
					'permission_callback' => $auth,
				],
			]
        );

        register_rest_route(
            self::NS,
            '/recalls/history/(?P<patient_id>\d+)',
            [
				'methods'             => 'GET',
				'callback'            => [ $this, 'history' ],
				'permission_callback' => $auth,
			]
        );

        register_rest_route(
            self::NS,
            '/recalls/options',
            [
				'methods'             => 'GET',
				'callback'            => [ $this, 'options' ],
				'permission_callback' => $auth,
			]
        );
    }

    public function authenticated( WP_REST_Request $request ): bool|WP_Error {
        unset( $request );

        return is_user_logged_in()
            ? true
            : new WP_Error( 'cpms_auth_required', 'احراز هویت لازم است.', [ 'status' => 401 ] );
    }

    // ================================================================

    public function options( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $context = $this->context( $request );
        if ( $context instanceof WP_Error ) {
            return $context;
        }

        $standing = $this->access->standing( $context['user_id'], $context['clinic_id'] );
        if ( $standing === null ) {
            return $this->forbidden();
        }

        $presets = [];
        foreach ( RecallPreset::labels() as $key => $label ) {
            $presets[] = [ 'key' => $key, 'label' => $label ];
        }

        return $this->ok(
            [
				'presets'         => $presets,
				'statuses'        => RecallStatus::labels(),
				'windows'         => [
					[ 'key' => 'today', 'label' => 'امروز' ],
					[ 'key' => 'week', 'label' => 'این هفته' ],
					[ 'key' => 'month', 'label' => 'این ماه' ],
					[ 'key' => 'overdue', 'label' => 'عقب‌افتاده' ],
					[ 'key' => 'all', 'label' => 'همه' ],
				],
				'role'            => $standing['role'],
				'clinician_limit' => $standing['clinician_limit'],
				'remind_offset'   => $this->recalls->offset_days( $context['clinic_id'] ),
				'remind_time'     => $this->recalls->remind_time( $context['clinic_id'] ),
				'pattern_warning' => $this->pattern_state( $context['clinic_id'] ),
			]
        );
    }

    public function list_upcoming( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $context = $this->context( $request );
        if ( $context instanceof WP_Error ) {
            return $context;
        }
        if ( ! $this->access->may_list( $context['user_id'], $context['clinic_id'] ) ) {
            return $this->forbidden();
        }

        $window = (string) ( $request->get_param( 'window' ) ?? 'week' );
        $limit  = $this->access->list_clinician_limit( $context['user_id'], $context['clinic_id'] );

        $rows = $this->recalls->upcoming( $context['clinic_id'], $window, $limit );

        return $this->ok(
            [
				'window'  => $window,
				'items'   => array_map( [ $this, 'present' ], $rows ),
				'pattern' => $this->pattern_state( $context['clinic_id'] ),
			]
        );
    }

    public function history( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $context = $this->context( $request );
        if ( $context instanceof WP_Error ) {
            return $context;
        }

        $patient_id = (int) $request->get_param( 'patient_id' );
        if ( ! $this->access->may_read_patient( $context['user_id'], $context['clinic_id'], $patient_id ) ) {
            return $this->forbidden();
        }

        $limit = $this->access->list_clinician_limit( $context['user_id'], $context['clinic_id'] );
        $rows  = $this->recalls->history( $context['clinic_id'], $patient_id, $limit );

        return $this->ok( [ 'items' => array_map( [ $this, 'present' ], $rows ) ] );
    }

    public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $context = $this->context( $request );
        if ( $context instanceof WP_Error ) {
            return $context;
        }

        $patient_id   = (int) $request->get_param( 'patient_id' );
        $clinician_id = (int) $request->get_param( 'clinician_id' );

        if ( ! $this->access->may_write( $context['user_id'], $context['clinic_id'], $patient_id, $clinician_id ) ) {
            return $this->forbidden();
        }

        try {
            $row = $this->recalls->create(
                [
					'clinic_id'     => $context['clinic_id'],
					'patient_id'    => $patient_id,
					'clinician_id'  => $clinician_id,
					'preset'        => (string) $request->get_param( 'preset' ),
					'custom_jalali' => $request->get_param( 'custom_jalali' ) === null ? null : (string) $request->get_param( 'custom_jalali' ),
					'reason'        => $request->get_param( 'reason' ) === null ? null : (string) $request->get_param( 'reason' ),
					'actor_user_id' => $context['user_id'],
					'actor_role'    => (string) ( $this->access->standing( $context['user_id'], $context['clinic_id'] )['role'] ?? '' ),
				]
            );
        } catch ( \Throwable $e ) {
            return new WP_Error( 'cpms_recall_invalid', $e->getMessage(), [ 'status' => 400 ] );
        }

        return $this->ok( [ 'item' => $this->present( $row ) ], 201 );
    }

    public function change( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $context = $this->context( $request );
        if ( $context instanceof WP_Error ) {
            return $context;
        }

        $id  = (int) $request->get_param( 'id' );
        $row = $this->recalls->find( $context['clinic_id'], $id );
        if ( $row === [] ) {
            return new WP_Error( 'cpms_recall_not_found', 'یادآور پیدا نشد.', [ 'status' => 404 ] );
        }
        if ( ! $this->access->may_write( $context['user_id'], $context['clinic_id'], (int) $row['patient_id'], (int) $row['clinician_id'] ) ) {
            return $this->forbidden();
        }

        $in = [];
        foreach ( [ 'preset', 'custom_jalali', 'reason' ] as $key ) {
            if ( $request->get_param( $key ) !== null ) {
                $in[ $key ] = (string) $request->get_param( $key );
            }
        }

        try {
            $row = $this->recalls->change( $context['clinic_id'], $id, $in );
        } catch ( \Throwable $e ) {
            return new WP_Error( 'cpms_recall_invalid', $e->getMessage(), [ 'status' => 400 ] );
        }

        return $this->ok( [ 'item' => $this->present( $row ) ] );
    }

    public function cancel( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $context = $this->context( $request );
        if ( $context instanceof WP_Error ) {
            return $context;
        }

        $id  = (int) $request->get_param( 'id' );
        $row = $this->recalls->find( $context['clinic_id'], $id );
        if ( $row === [] ) {
            return new WP_Error( 'cpms_recall_not_found', 'یادآور پیدا نشد.', [ 'status' => 404 ] );
        }
        if ( ! $this->access->may_write( $context['user_id'], $context['clinic_id'], (int) $row['patient_id'], (int) $row['clinician_id'] ) ) {
            return $this->forbidden();
        }

        return $this->ok( [ 'item' => $this->present( $this->recalls->cancel( $context['clinic_id'], $id ) ) ] );
    }

    // ================================================================

    /**
     * The row shape the screens read.
     *
     * `reason_private` IS included, because the box asks for it to be shown to
     * the doctor who wrote it and to the secretary of the same practice, and it
     * is this same shape that is returned only after `RecallAccess` has agreed.
     * It stays out of the SMS: `RecallService::sms_variables()` does not read
     * that column, which is where the box's "kept out of the SMS" is enforced.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present( array $row ): array {
        return [
            'id'               => (int) ( $row['id'] ?? 0 ),
            'patient_id'       => (int) ( $row['patient_id'] ?? 0 ),
            'patient_name'     => (string) ( $row['patient_name'] ?? '' ),
            'patient_mobile'   => (string) ( $row['patient_mobile'] ?? '' ),
            'clinician_id'     => (int) ( $row['clinician_id'] ?? 0 ),
            'clinician_name'   => (string) ( $row['clinician_name'] ?? '' ),
            'due_jalali'       => (string) ( $row['due_jalali'] ?? '' ),
            'due_jalali_fa'    => \ClinicCore\Domain\Recall\JalaliDate::to_persian_digits( (string) ( $row['due_jalali'] ?? '' ) ),
            'due_date'         => (string) ( $row['due_date'] ?? '' ),
            'preset_key'       => (string) ( $row['preset_key'] ?? '' ),
            'preset_label'     => RecallPreset::label( (string) ( $row['preset_key'] ?? '' ) ),
            'reason_private'   => $row['reason_private'] === null ? '' : (string) $row['reason_private'],
            'status'           => (string) ( $row['status'] ?? '' ),
            'status_label'     => RecallStatus::label( (string) ( $row['status'] ?? '' ) ),
            'remind_time'      => (string) ( $row['remind_time'] ?? '' ),
            'sent_at'          => $row['sent_at'] === null ? null : (string) $row['sent_at'],
            'last_error'       => $row['last_error'] === null ? '' : (string) $row['last_error'],
            'cancelled_reason' => $row['cancelled_reason'] === null ? '' : (string) $row['cancelled_reason'],
            'created_at'       => (string) ( $row['created_at'] ?? '' ),
        ];
    }

    /**
     * Whether the recall pattern code is configured, and the Persian warning
     * with its settings link when it is not (box B5).
     *
     * @return array<string, mixed>
     */
    private function pattern_state( int $clinic_id ): array {
        try {
            $templates = (array) App::settingsFactory()->forClinic( $clinic_id )->get( 'sms.templates', [] );
        } catch ( \Throwable ) {
            $templates = [];
        }

        $check = PatternGuard::check( $templates, SmsEvents::RECALL, PatternGuard::settings_url( $clinic_id ) );

        return [
            'ready'   => $check['allowed'],
            'warning' => $check['warning'],
            'link'    => $check['link'],
            'html'    => $check['allowed'] ? '' : PatternGuard::warning_html( 'یادآور برگشت بیمار', $check['link'] ),
        ];
    }

    /**
     * The signed-in user and the Clinic the request is working in.
     *
     * CPMS-20261224-065 (part C3) — this used to read `App::scope()->clinicId()`.
     * Neither half of that expression can work. `App::scope()` resolves implicitly
     * only when the installation holds ONE Clinic and otherwise throws
     * ScopeRequiredException (src/Bootstrap/App.php, SystemClinicResolver), and
     * ClinicScope declares no `clinicId()` method — it declares forClinic(),
     * withOrganization() and withLocation() only. The `catch (\Throwable)` below
     * therefore turned each call into 0, and on a site with several practices each
     * recall route answered 400 cpms_scope_required even for a doctor who is an
     * active member of a Clinic (measured on a live 4-practice install: GET
     * /clinic/v1/recalls and /clinic/v1/recalls/options as user 6, an active member
     * of clinic 1, both returned 400 cpms_scope_required).
     *
     * The Clinic now comes from the signed-in user's own active membership, the
     * same honest source CPMS-20261224-059 used in DoctorDashboardPage and that
     * CPMS-20261224-065 part C3 used in RecallPanel. An explicit `clinic_id` request
     * parameter is honoured only when this user IS already an active member of that
     * Clinic, so it grants nothing on its own. Authorization is unchanged: the
     * per-route capability checks and RecallAccess still run afterwards.
     *
     * @return array{user_id:int, clinic_id:int}|WP_Error
     */
    private function context( WP_REST_Request $request ): array|WP_Error {
        $user_id = get_current_user_id();
        if ( $user_id <= 0 ) {
            return new WP_Error( 'cpms_auth_required', 'احراز هویت لازم است.', [ 'status' => 401 ] );
        }

        $clinic_id = $this->clinic_id_for_request( $request, $user_id );
        if ( $clinic_id <= 0 ) {
            return new WP_Error( 'CLINIC_SCOPE_REQUIRED', 'برای دیدن اطلاعات، یک مطب مجاز را انتخاب کنید.', [ 'status' => 400 ] );
        }

        return [ 'user_id' => $user_id, 'clinic_id' => $clinic_id ];
    }

    /**
     * The Clinic this request works in, taken from the user's own active
     * membership. Returns 0 when no single Clinic can be resolved, and the caller
     * then answers 400 CLINIC_SCOPE_REQUIRED exactly as before.
     */
    private function clinic_id_for_request( WP_REST_Request $request, int $user_id ): int {
        try {
            $repo = new \ClinicCore\Infrastructure\Repository\MembershipRepository( App::db() );
            $ids  = $repo->active_clinic_ids_for_user( $user_id );
        } catch ( \Throwable ) {
            return 0;
        }

        $ids = is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : [];
        if ( $ids === [] ) {
            return 0;
        }
        if ( count( $ids ) === 1 ) {
            return (int) $ids[0];
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector from the REST request; honoured only for a Clinic this user is already an active member of, so it grants nothing.
        $requested = absint( (string) $request->get_param( 'clinic_id' ) );
        if ( $requested > 0 && in_array( $requested, $ids, true ) ) {
            return $requested;
        }

        return 0;
    }

    private function forbidden(): WP_Error {
        return new WP_Error( 'cpms_forbidden', 'شما به این بخش دسترسی ندارید.', [ 'status' => 403 ] );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function ok( array $data, int $status = 200 ): WP_REST_Response {
        unset( $status );

        return new WP_REST_Response( $data );
    }
}
