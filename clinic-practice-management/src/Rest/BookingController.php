<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Application\Auth\PatientSessionScope;
use ClinicCore\Application\Booking\BookingService;
use ClinicCore\Application\Clinic\PublicClinicDirectory;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;

/**
 * Endpointهای نوبت‌دهی (F3) — API Contract A1/A4 + B1–B6 + D9–D11b.
 *
 * مجوز (5 لایه — auth-authorization.md §2.1):
 *  1) Authentication/Nonce  2) Capability/Role  3) Data-Access (در Service)
 *  4) Field-Access (View Service)  5) Action Rules (Service + State Machine).
 *
 * GAP-1/G-3 (تأیید 2026-09-05): B1/D10 `clinician_id` الزامی؛ B5 اختیاری
 * (Default = پزشک فعلی نوبت — در Controller resolve می‌شود).
 */
final class BookingController extends RestBase
{
    public function __construct(
        private readonly BookingService $booking,
        private readonly ?PatientSessionScope $session_scope = null,
        private readonly ?PatientAccess $patient_access = null
    ) {
    }

    protected function patient_access(): PatientAccess {
        return $this->patient_access ?? parent::patient_access();
    }

    private function session_scope(): PatientSessionScope {
        return $this->session_scope ?? App::patient_session_scope();
    }

    public function register_routes(): void
    {
        // ---------- Public ----------
        register_rest_route(self::NS, '/availability', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $request) => $this->availability($request),
                'permission_callback' => fn () => $this->permPublic(),
                'args' => [
                    'clinician_id' => ['required' => true, 'type' => 'integer'],
                    // Phase 6 Slice 2: بدون پیش‌فرض gmdate — پنجرهٔ پیش‌فرض از
                    // تقویم محلیِ Locationهای دارای برنامهٔ فعالِ پزشک مشتق می‌شود
                    // (BookingService::availability با from/to = null).
                    'from' => ['required' => false, 'type' => 'string'],
                    'to' => ['required' => false, 'type' => 'string'],
                    // Phase 8 Slice 4 — optional Clinic selector. BC: omitted ⇒
                    // the clinician's home Clinic (established behaviour). A
                    // supplied value is only accepted when the clinician holds
                    // an active durable participation in it.
                    'clinic_id'    => ['required' => false, 'type' => 'integer'],
                ],
            ],
        ]);

        register_rest_route(self::NS, '/booking/quote', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->quote($request),
                'permission_callback' => fn () => $this->permPublic(),
                'args' => [
                    'clinician_id' => ['required' => true, 'type' => 'integer'],
                    'slot_date' => ['required' => true, 'type' => 'string'],
                    'slot_time' => ['required' => true, 'type' => 'string'],
                    'slot_id' => ['required' => false, 'type' => 'integer'],
                    'location_id'  => ['required' => false, 'type' => 'integer'],
                ],
            ],
        ]);

        // ---------- Patient (B1–B6) ----------
        register_rest_route(self::NS, '/booking/hold', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->hold($request),
                'permission_callback' => fn ( WP_REST_Request $request ) => $this->require_patient_access(
                    $request,
                    [
                        'mode'                => PatientAccess::MODE_RECORDS_LIST,
                        'clinic_id'           => null,
                        'link_id'             => null,
                        'uniform_role_denial' => true,
                    ]
                ),
                'args' => [
                    'clinician_id' => ['required' => true, 'type' => 'integer'],
                    'slot_date' => ['required' => true, 'type' => 'string'],
                    'slot_time' => ['required' => true, 'type' => 'string'],
                    'slot_id' => ['required' => false, 'type' => 'integer'],
                    'patient_id' => ['required' => false, 'type' => 'integer'],
                    'location_id'  => ['required' => false, 'type' => 'integer'],
                ],
            ],
        ]);

        register_rest_route(
            self::NS,
            '/booking/prepare-clinic',
            [
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => fn ( WP_REST_Request $request ) => $this->prepare_clinic( $request ),
                    'permission_callback' => fn ( WP_REST_Request $request ) => $this->require_patient_access(
                        $request,
                        [
                            'mode'                => PatientAccess::MODE_RECORDS_LIST,
                            'clinic_id'           => null,
                            'link_id'             => null,
                            'uniform_role_denial' => true,
                        ]
                    ),
                    'args'                => [
                        'clinician_id' => [ 'required' => true, 'type' => 'integer' ],
                        'slot_date'    => [ 'required' => true, 'type' => 'string' ],
                        'slot_time'    => [ 'required' => true, 'type' => 'string' ],
                        'slot_id'      => [ 'required' => false, 'type' => 'integer' ],
                        'location_id'  => [ 'required' => false, 'type' => 'integer' ],
                    ],
                ],
            ]
        );

        register_rest_route(self::NS, '/booking/confirm', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->confirm($request),
                'permission_callback' => fn ( WP_REST_Request $request ) => $this->require_patient_access(
                    $request,
                    [
                        'mode'                => PatientAccess::MODE_RECORDS_LIST,
                        'clinic_id'           => null,
                        'link_id'             => null,
                        'uniform_role_denial' => true,
                    ]
                ),
                'args' => [
                    'hold_token' => ['required' => true, 'type' => 'string'],
                    'reason' => ['required' => false, 'type' => 'string'],
                    // Phase 8 Slice 2 — B2 never creates a Patient and is not
                    // a profile-update route. first_name/last_name are accepted
                    // for REST backwards compatibility and ignored by the
                    // server; the hold's resolved Patient is the only subject
                    // (round 14 OD-A F1 fail-closed).
                    'first_name' => ['required' => false, 'type' => 'string'],
                    'last_name' => ['required' => false, 'type' => 'string'],
                ],
            ],
        ]);

        register_rest_route(self::NS, '/booking/resume', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $request) => $this->resume($request),
                'permission_callback' => fn ( WP_REST_Request $request ) => $this->require_patient_access(
                    $request,
                    [
                        'mode'                => PatientAccess::MODE_RECORDS_LIST,
                        'uniform_role_denial' => true,
                    ]
                ),
                'args' => [
                    'hold_token' => ['required' => true, 'type' => 'string'],
                ],
            ],
        ]);

        register_rest_route(self::NS, '/appointments/mine', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $request) => $this->mine($request),
                'permission_callback' => fn ( WP_REST_Request $request ) => $this->require_patient_access(
                    $request,
                    [ 'mode' => PatientAccess::MODE_RECORDS_LIST ]
                ),
                'args' => [
                    'from' => ['required' => false, 'type' => 'string', 'default' => gmdate('Y-m-d')],
                    'to' => ['required' => false, 'type' => 'string', 'default' => gmdate('Y-m-d', time() + 365 * 86400)],
                ],
            ],
        ]);

        register_rest_route(
            self::NS,
            '/appointments/(?P<id>\d+)/reschedule-options',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => fn ( WP_REST_Request $request ) => $this->reschedule_options( $request ),
                    'permission_callback' => fn ( WP_REST_Request $request ) => $this->require_patient_access(
                        $request,
                        [
                            'mode'      => PatientAccess::MODE_BOOKING_APPOINTMENT,
                            'clinic_id' => null,
                        ]
                    ),
                    'args'                => [
                        'id' => [
                            'required' => true,
                            'type'     => 'integer',
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(self::NS, '/appointments/(?P<id>\d+)/reschedule', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->reschedule($request),
                'permission_callback' => fn (WP_REST_Request $request) => $this->reschedulePermission($request),
                'args' => [
                    'id' => ['required' => true, 'type' => 'integer'],
                    'slot_date' => ['required' => true, 'type' => 'string'],
                    'slot_time' => ['required' => true, 'type' => 'string'],
                    'clinician_id' => ['required' => false, 'type' => 'integer'],
                    'slot_id' => ['required' => false, 'type' => 'integer'],
                ],
            ],
        ]);

        // ---------- Secretary/Staff (D9–D11) ----------
        register_rest_route(self::NS, '/appointments', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $request) => $this->staffList($request),
                'permission_callback' => fn (WP_REST_Request $r) => $this->permCap($r, RolesAndCapabilities::APPT_READ),
                'args' => [
                    'date' => ['required' => false, 'type' => 'string', 'default' => gmdate('Y-m-d')],
                    'clinician_id' => ['required' => true, 'type' => 'integer'],
                    'status' => ['required' => false, 'type' => 'string'],
                ],
            ],
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->staffCreate($request),
                'permission_callback' => fn (WP_REST_Request $r) => $this->permCap($r, RolesAndCapabilities::APPT_CREATE),
                'args' => [
                    'patient_id' => ['required' => true, 'type' => 'integer'],
                    'clinician_id' => ['required' => true, 'type' => 'integer'],
                    'slot_date' => ['required' => true, 'type' => 'string'],
                    'slot_time' => ['required' => true, 'type' => 'string'],
                    'reason' => ['required' => false, 'type' => 'string'],
                    'slot_id' => ['required' => false, 'type' => 'integer'],
                ],
            ],
        ]);

        register_rest_route(self::NS, '/appointments/(?P<id>\d+)/cancel', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->cancel($request),
                'permission_callback' => fn (WP_REST_Request $request) => $this->cancelPermission($request),
                'args' => [
                    'id' => ['required' => true, 'type' => 'integer'],
                    'reason' => ['required' => false, 'type' => 'string'],
                ],
            ],
        ]);

        register_rest_route(self::NS, '/appointments/(?P<id>\\d+)/no-show', [
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request) => $this->noShow($request),
                'permission_callback' => fn (WP_REST_Request $r) => $this->permCap($r, RolesAndCapabilities::APPT_NO_SHOW),
                'args' => [
                    'id' => ['required' => true, 'type' => 'integer'],
                    'reason' => ['required' => false, 'type' => 'string'],
                ],
            ],
        ]);
    }

    // ---------- Handlers ----------

    private function availability( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $from      = $request->get_param( 'from' );
        $to        = $request->get_param( 'to' );
        $clinic_id = $request->get_param( 'clinic_id' );
        $directory = new PublicClinicDirectory();

        return $this->wrap(
            fn () => $this->booking->availability(
                (int) $request->get_param( 'clinician_id' ),
                is_string( $from ) && '' !== $from ? $from : null,
                is_string( $to ) && '' !== $to ? $to : null,
                null !== $clinic_id && '' !== $clinic_id ? (int) $clinic_id : null,
                static fn ( int $id ): bool => $directory->may_see_clinic( $id, $request->get_header( 'X-WP-Nonce' ) )
            )
        );
    }

    private function quote( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $slot_id     = $request->get_param( 'slot_id' );
        $location_id = $request->get_param( 'location_id' );
        $directory   = new PublicClinicDirectory();

        return $this->wrap(
            fn () => $this->booking->quote(
                (int) $request->get_param( 'clinician_id' ),
                (string) $request->get_param( 'slot_date' ),
                (string) $request->get_param( 'slot_time' ),
                null !== $slot_id && '' !== $slot_id ? (int) $slot_id : null,
                null !== $location_id && '' !== $location_id ? (int) $location_id : null,
                static fn ( int $id ): bool => $directory->may_see_clinic( $id, $request->get_header( 'X-WP-Nonce' ) )
            ),
            true
        );
    }

    private function hold(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $user = wp_get_current_user();
        $rate = $this->rateLimit($request, 'booking-' . (int) $user->ID, 10, 3600);
        if ($rate instanceof WP_Error) {
            return $rate;
        }

        $slotId = $request->get_param('slot_id');
        $patientId = $request->get_param('patient_id');
        $location_id = $request->get_param( 'location_id' );
        return $this->wrap(fn () => $this->booking->hold(
            (int) $user->ID,
            (int) $request->get_param('clinician_id'),
            (string) $request->get_param('slot_date'),
            (string) $request->get_param('slot_time'),
            $slotId !== null && $slotId !== '' ? (int) $slotId : null,
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
            $patientId !== null && $patientId !== '' ? (int) $patientId : null,
            $location_id !== null && $location_id !== '' ? (int) $location_id : null
        ));
    }

    private function prepare_clinic( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $user = wp_get_current_user();
        $rate = $this->rateLimit( $request, 'booking-prepare-' . (int) $user->ID, 10, 3600 );
        if ( $rate instanceof WP_Error ) {
            return $this->prepare_clinic_failure();
        }

        $clinician_id = $request->get_param( 'clinician_id' );
        $slot_date    = $request->get_param( 'slot_date' );
        $slot_time    = $request->get_param( 'slot_time' );
        $slot_id      = $request->get_param( 'slot_id' );
        $location_id  = $request->get_param( 'location_id' );

        $slot_time = is_string( $slot_time ) ? trim( $slot_time ) : '';
        if ( 1 === preg_match( '/^([0-9]{2}:[0-9]{2}):[0-9]{2}$/', $slot_time, $matches ) ) {
            $slot_time = $matches[1];
        }

        try {
            $result = App::patient_binding_promoter()->prepare_booking_clinic(
                (int) $user->ID,
                is_numeric( $clinician_id ) ? (int) $clinician_id : 0,
                is_string( $slot_date ) ? trim( $slot_date ) : '',
                $slot_time,
                is_numeric( $slot_id ) ? (int) $slot_id : 0,
                is_numeric( $location_id ) ? (int) $location_id : 0
            );
        } catch ( \Throwable $exception ) {
            return $this->prepare_clinic_failure();
        }

        if ( ! is_array( $result ) || true !== ( $result['prepared'] ?? false ) ) {
            return $this->prepare_clinic_failure();
        }

        return new WP_REST_Response( array( 'prepared' => true ), 200 );
    }

    /**
     * پاسخ یکنواختِ آماده‌سازی — بدون نام مطب، بدون علت فنی؛ همان ساختار ۴۰۳ مسیرهای هم‌خانواده.
     */
    private function prepare_clinic_failure(): WP_Error {
        return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'آماده‌سازی مطب انتخاب‌شده انجام نشد. لطفاً دوباره با کد پیامکی وارد شوید.' );
    }

    private function confirm(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $user = wp_get_current_user();
        $key = $this->idempotencyKey($request);
        if ($key === null) {
            return $this->error('CLINIC_VALIDATION_FAILED', 400, 'هدر Idempotency-Key (UUID) برای confirm الزامی است');
        }

        return $this->wrap(fn () => $this->booking->confirm(
            (string) $request->get_param('hold_token'),
            (int) $user->ID,
            $request->get_param('reason') !== null ? (string) $request->get_param('reason') : null,
            $key,
            $request->get_param('first_name') !== null ? (string) $request->get_param('first_name') : null,
            $request->get_param('last_name') !== null ? (string) $request->get_param('last_name') : null
        ));
    }

    private function resume(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $user = wp_get_current_user();

        return $this->wrap(fn () => $this->booking->resume(
            (string) $request->get_param('hold_token'),
            (int) $user->ID
        ));
    }

    private function mine(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $user = wp_get_current_user();

        return $this->wrap(
            function () use ( $request, $user ): array {
                $clinic_id = $this->session_scope()->require_clinic_for_read( (int) $user->ID );
                if ( null === $clinic_id ) {
                    return [];
                }

                return $this->booking->listMine(
                    (int) $user->ID,
                    (string) $request->get_param( 'from' ),
                    (string) $request->get_param( 'to' ),
                    $clinic_id
                );
            }
        );
    }

    /**
     * گزینه‌های اسلات آزاد برای جابه‌جایی نوبتِ خودِ بیمار (بدون افشای clinic_id/patient_id).
     */
    private function reschedule_options( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $user           = wp_get_current_user();
        $appointment_id = (int) $request->get_param( 'id' );
        if ( $appointment_id <= 0 ) {
            return $this->error( 'CLINIC_VALIDATION_FAILED', 422, 'شناسهٔ نوبت نامعتبر است' );
        }

        return $this->wrap(
            fn () => $this->booking->reschedule_options( (int) $user->ID, $appointment_id )
        );
    }

    private function reschedule(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $user = wp_get_current_user();
        $key = $this->idempotencyKey($request);
        if ($key === null) {
            return $this->error('CLINIC_VALIDATION_FAILED', 400, 'هدر Idempotency-Key (UUID) برای reschedule الزامی است');
        }
        $appointment_id = (int) $request->get_param( 'id' );
        $is_staff       = $this->is_staff_booking_actor( $user, $request, RolesAndCapabilities::APPT_RESCHEDULE );
        $bound_scope    = false;

        if ( $is_staff && null === ScopeContext::tryGet() ) {
            $clinic_selector = $this->extract_booking_clinic_selector( $request );
            if ( $clinic_selector['invalid'] ) {
                return $this->error( 'CLINIC_VALIDATION_FAILED', 422, 'شناسهٔ کلینیک نامعتبر است' );
            }
            try {
                $scope = ( new TrustedClinicEstablisher( App::db(), new MembershipRepository( App::db() ) ) )
                    ->establish( (int) $user->ID, $clinic_selector['clinic_id'], null );
                App::replaceExplicitScope( $scope );
                $bound_scope = true;
            } catch ( ScopeRequiredException $e ) {
                return $this->error( $e->apiCode(), $e->httpStatus(), $e->getMessage(), $e->getData() );
            }
        }

        try {
            if ( $is_staff ) {
                $denied = $this->requireClinicPermission( RolesAndCapabilities::APPT_RESCHEDULE );
                if ( $denied instanceof WP_Error ) {
                    return $denied;
                }
            }

            return $this->wrap(
                function () use ( $request, $user, $key, $appointment_id, $is_staff ) {
                    // GAP-1/G-3: clinician_id اختیاری — Default = پزشک فعلی نوبت.
                    // (Data-Access/مالکیت در Service enforce می‌شود؛ این خط فقط مقدار فیلد را resolve می‌کند.)
                    $new_clinician_id = $request->get_param( 'clinician_id' );
                    if ( $new_clinician_id === null || $new_clinician_id === '' ) {
                        $current = $this->clinicianIdOfAppointment( $appointment_id );
                        if ( $current === null ) {
                            throw new BookingException( 'CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404 );
                        }
                        $new_clinician_id = $current;
                    }

                    $new_slot_id = $request->get_param( 'slot_id' );
                    $slot_id     = $new_slot_id !== null && $new_slot_id !== '' ? (int) $new_slot_id : null;

                    return $is_staff
                        ? $this->booking->rescheduleByStaff(
                            (int) $user->ID,
                            $appointment_id,
                            (int) $new_clinician_id,
                            (string) $request->get_param( 'slot_date' ),
                            (string) $request->get_param( 'slot_time' ),
                            $key,
                            $slot_id
                        )
                        : $this->booking->reschedule(
                            (int) $user->ID,
                            $appointment_id,
                            (int) $new_clinician_id,
                            (string) $request->get_param( 'slot_date' ),
                            (string) $request->get_param( 'slot_time' ),
                            $key,
                            $slot_id
                        );
                }
            );
        } finally {
            if ( $bound_scope ) {
                App::replaceExplicitScope( null );
            }
        }
    }

    private function staffList(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        // Phase 3 Slice 6B — D9 مسیر کارکنی: مجوز Clinic-scoped cpms_appt_read.
        $denied = $this->requireClinicPermission(RolesAndCapabilities::APPT_READ);
        if ($denied instanceof WP_Error) {
            return $denied;
        }

        return $this->wrap(fn () => $this->booking->listForClinician(
            (int) $request->get_param('clinician_id'),
            (string) $request->get_param('date'),
            $request->get_param('status') !== null ? (string) $request->get_param('status') : null
        ));
    }

    private function staffCreate(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        // Phase 3 Slice 6B — D10 مسیر کارکنی: مجوز Clinic-scoped cpms_appt_create.
        $denied = $this->requireClinicPermission(RolesAndCapabilities::APPT_CREATE);
        if ($denied instanceof WP_Error) {
            return $denied;
        }
        $user = wp_get_current_user();
        $rate = $this->rateLimit($request, 'booking-' . (int) $user->ID, 10, 3600);
        if ($rate instanceof WP_Error) {
            return $rate;
        }

        $slotId = $request->get_param('slot_id');
        return $this->wrap(fn () => $this->booking->createByStaff(
            (int) $user->ID,
            (int) $request->get_param('patient_id'),
            (int) $request->get_param('clinician_id'),
            (string) $request->get_param('slot_date'),
            (string) $request->get_param('slot_time'),
            $request->get_param('reason') !== null ? (string) $request->get_param('reason') : null,
            $slotId !== null && $slotId !== '' ? (int) $slotId : null
        ));
    }

    private function noShow(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $denied = $this->requireClinicPermission(RolesAndCapabilities::APPT_NO_SHOW);
        if ($denied instanceof WP_Error) {
            return $denied;
        }
        $user = wp_get_current_user();
        $appointmentId = (int) $request->get_param('id');
        $reason = $request->get_param('reason') !== null ? (string) $request->get_param('reason') : null;

        return $this->wrap(fn () => $this->booking->markNoShowByStaff((int) $user->ID, $appointmentId, $reason));
    }

    private function cancel(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $user           = wp_get_current_user();
        $appointment_id = (int) $request->get_param( 'id' );
        $reason         = $request->get_param( 'reason' ) !== null ? (string) $request->get_param( 'reason' ) : null;
        $is_staff       = $this->is_staff_booking_actor( $user, $request, RolesAndCapabilities::APPT_CANCEL );

        if ( $is_staff ) {
            // Phase 3 Slice 6B — D11 مسیر کارکنی: مجوز Clinic-scoped cpms_appt_cancel.
            // شاخه بیمار (B4) عمداً از مجوزسازی کارکنی عبور نمی‌کند (patient-self).
            $denied = $this->requireClinicPermission( RolesAndCapabilities::APPT_CANCEL );
            if ( $denied instanceof WP_Error ) {
                return $denied;
            }
        }

        return $this->wrap(
            fn () => $is_staff
                ? $this->booking->cancelByStaff( (int) $user->ID, $appointment_id, $reason )
                : $this->booking->cancelByPatient( (int) $user->ID, $appointment_id, $reason )
        );
    }

    // ---------- Permission / error helpers ----------

    /**
     * B5/staff reschedule: بیمار (نقش) یا Staff با `cpms_appt_reschedule`.
     * شاخه کارکنی مجوز Clinic-scoped را در handler اعمال می‌کند (همان الگوی D11).
     */
    private function reschedulePermission( WP_REST_Request $request ): bool|WP_Error {
        $nonce_error = $this->requireNonce( $request );
        if ( $nonce_error instanceof WP_Error ) {
            return $nonce_error;
        }
        $user = wp_get_current_user();
        if ( ! $user->exists() ) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید' );
        }

        if ( $this->is_staff_booking_actor( $user, $request, RolesAndCapabilities::APPT_RESCHEDULE ) ) {
            return true;
        }

        return $this->require_patient_access(
            $request,
            [
                'mode'      => PatientAccess::MODE_BOOKING_APPOINTMENT,
                'clinic_id' => null,
            ]
        );
    }

    /**
     * B4/D11: بیمار (نقش) یا Staff با `cpms_appt_cancel`.
     */
    private function cancelPermission( WP_REST_Request $request ): bool|WP_Error {
        $nonce_error = $this->requireNonce( $request );
        if ( $nonce_error instanceof WP_Error ) {
            return $nonce_error;
        }
        $user = wp_get_current_user();
        if ( ! $user->exists() ) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید' );
        }

        if ( $this->is_staff_booking_actor( $user, $request, RolesAndCapabilities::APPT_CANCEL ) ) {
            return true;
        }

        return $this->require_patient_access(
            $request,
            [
                'mode'      => PatientAccess::MODE_BOOKING_APPOINTMENT,
                'clinic_id' => null,
            ]
        );
    }

    /**
     * Identifies non-patient callers eligible for the staff booking path via
     * scoped Clinic authority (membership preset, custom role, explicit grant)
     * or global WordPress capability (whose Clinic-level deny is enforced inside
     * the handler via `requireClinicPermission()`, preserving `CLINIC_PERMISSION_DENIED`).
     */
    private function is_staff_booking_actor( WP_User $user, WP_REST_Request $request, string $capability ): bool {
        $user_id = (int) $user->ID;
        if ( $user_id <= 0 || in_array( RolesAndCapabilities::ROLE_PATIENT, (array) $user->roles, true ) ) {
            return false;
        }

        if ( $user->has_cap( $capability ) ) {
            return true;
        }

        $scope     = ScopeContext::tryGet();
        $clinic_id = ( null !== $scope && (int) $scope->clinicId > 0 ) ? (int) $scope->clinicId : null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published API.
        if ( null === $clinic_id ) {
            $selector = $this->extract_booking_clinic_selector( $request );
            if ( ! $selector['invalid'] && null !== $selector['clinic_id'] ) {
                $clinic_id = $selector['clinic_id'];
            } elseif ( ! $selector['invalid'] ) {
                $active_clinics = ( new MembershipRepository( App::db() ) )->active_clinic_ids_for_user( $user_id );
                if ( 1 === count( $active_clinics ) ) {
                    $clinic_id = (int) $active_clinics[0];
                }
            }
        }

        if ( null !== $clinic_id && $clinic_id > 0 ) {
            $decision = App::authorization_service()->scoped_decision( $user_id, $clinic_id, $capability );
            if ( null !== $decision ) {
                return $decision;
            }
        }

        return false;
    }

    /**
     * @return array{clinic_id: ?int, invalid: bool}
     */
    private function extract_booking_clinic_selector( WP_REST_Request $request ): array {
        $header_raw = $request->get_header( 'X-CPMS-Clinic-Id' );
        $param_raw  = $request->get_param( 'clinic_id' );
        $header_id  = $this->parse_booking_clinic_id( $header_raw );
        $param_id   = $this->parse_booking_clinic_id( $param_raw );
        if ( false === $header_id || false === $param_id ) {
            return [ 'clinic_id' => null, 'invalid' => true ];
        }
        if ( null !== $header_id && null !== $param_id && $header_id !== $param_id ) {
            return [ 'clinic_id' => null, 'invalid' => true ];
        }

        return [
            'clinic_id' => $header_id ?? $param_id,
            'invalid'   => false,
        ];
    }

    /**
     * @param mixed $raw Raw selector value.
     */
    private function parse_booking_clinic_id( mixed $raw ): int|null|false {
        if ( null === $raw || '' === $raw || false === $raw ) {
            return null;
        }
        if ( is_int( $raw ) ) {
            return $raw > 0 ? $raw : false;
        }
        if ( is_string( $raw ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/', trim( $raw ) ) ) {
            return (int) trim( $raw );
        }

        return false;
    }

    /**
     * @return int|null
     */
    private function clinicianIdOfAppointment(int $appointmentId): ?int
    {
        $v = App::db()->fetchValue(
            'SELECT clinician_id FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d LIMIT 1',
            [$appointmentId]
        );

        return $v === null ? null : (int) $v;
    }

    /**
     * Wrap استاندارد: BookingException → WP_Error با کد CLINIC_* + HTTP.
     *
     * @template T
     * @param callable(): T $operation Execute the booking operation.
     * @param bool $uniform_not_found Use one public quote envelope for hidden and missing selections.
     * @return WP_REST_Response|WP_Error
     */
    private function wrap( callable $operation, bool $uniform_not_found = false ): WP_REST_Response|WP_Error {
        try {
            return $this->success( $operation(), 200 );
        } catch (BookingException $e) {
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Published BookingException properties.
            if ( $uniform_not_found && 'CLINIC_NOT_FOUND' === $e->errorCode && 404 === $e->httpStatus ) {
                return $this->error( 'CLINIC_NOT_FOUND', 404, 'پزشک یافت نشد' );
            }

            return $this->error($e->errorCode, $e->httpStatus, $e->getMessage(), $e->data);
        } catch ( ScopeRequiredException $e ) {
            return $this->error( $e->apiCode(), $e->httpStatus(), $e->getMessage(), $e->getData() );
        } catch ( \Throwable $e ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational boundary log without leaking raw exception details to client.
            error_log( '[CPMS][BookingController] unexpected: ' . get_class( $e ) . ': ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- established controller convention; the argument is exception text with NID digit runs already masked.
            return $this->error( 'CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور؛ لطفاً دوباره تلاش کنید.' );
        }
    }
}
