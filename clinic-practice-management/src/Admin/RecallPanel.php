<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Recall\RecallAccess;
use ClinicCore\Application\Recall\RecallService;
use ClinicCore\Application\Sms\PatternGuard;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Recall\JalaliDate;
use ClinicCore\Domain\Recall\RecallPreset;
use ClinicCore\Domain\Recall\RecallStatus;
use ClinicCore\Domain\Sms\SmsEvents;

/**
 * The return-reminder screens (CPMS-20261224-052).
 *
 * The box asks for the list of upcoming returns to be shown "in the doctor panel
 * and in the matching staff dashboard", and for the create/change/cancel/history
 * controls to sit on the patient page. This class is that markup, and it is
 * rendered INSIDE the existing screens — `DoctorDashboardPage` for the doctor
 * panel, `SecretaryQueuePage` for the staff dashboard and `PatientAdminPage` for
 * the patient page. No new top-level menu entry is registered, so the frozen
 * menu contract in AdminUnifiedMenuTest is untouched.
 *
 * Everything is decided server-side by `RecallAccess`: the same markup renders
 * for a doctor and for a secretary, but the doctor's queries are narrowed to
 * their own patients and the secretary's are narrowed to their own practice
 * (box B2). A person with no standing sees the Persian refusal instead of data.
 */
final class RecallPanel {

    public const NONCE_ACTION = 'cpms_recall';

    /** Wire the two admin-post endpoints the forms in this class post to. */
    public static function register(): void {
        add_action( 'admin_post_cpms_recall_save', [ self::class, 'handle_save' ] );
        add_action( 'admin_post_cpms_recall_cancel', [ self::class, 'handle_cancel' ] );
    }

    /** Create or change a return reminder from the patient page (box B1). */
    public static function handle_save(): void {
        check_admin_referer( self::NONCE_ACTION, 'cpms_recall_nonce' );

        $user_id      = (int) get_current_user_id();
        $clinic_id    = self::current_clinic_id();
        $patient_id   = isset( $_POST['patient_id'] ) ? absint( $_POST['patient_id'] ) : 0;
        $clinician_id = isset( $_POST['clinician_id'] ) ? absint( $_POST['clinician_id'] ) : 0;
        $preset       = isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : '';
        $custom       = isset( $_POST['custom_jalali'] ) ? sanitize_text_field( wp_unslash( $_POST['custom_jalali'] ) ) : '';
        $reason       = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';

        $access = App::recall_access();
        if ( ! $access->may_write( $user_id, $clinic_id, $patient_id, $clinician_id ) ) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }

        $service = App::recall_service();
        $note    = 'saved';

        try {
            $existing = $service->history( $clinic_id, $patient_id, $clinician_id, 1 );
            $open     = null;
            foreach ( $existing as $row ) {
                if ( in_array( (string) $row['status'], [ RecallStatus::WAITING, RecallStatus::FAILED ], true ) ) {
                    $open = $row;
                    break;
                }
            }

            if ( $open !== null ) {
                $service->change(
                    $clinic_id,
                    (int) $open['id'],
                    [
						'preset'        => $preset,
						'custom_jalali' => $custom,
						'reason'        => $reason,
					]
                );
            } else {
                $service->create(
                    [
						'clinic_id'     => $clinic_id,
						'patient_id'    => $patient_id,
						'clinician_id'  => $clinician_id,
						'preset'        => $preset,
						'custom_jalali' => $custom,
						'reason'        => $reason,
						'actor_user_id' => $user_id,
						'actor_role'    => (string) ( $access->standing( $user_id, $clinic_id )['role'] ?? '' ),
					]
                );
            }
        } catch ( \Throwable $e ) {
            $note = rawurlencode( $e->getMessage() );
        }

        wp_safe_redirect( self::back_url( $patient_id, $note ) );
        exit;
    }

    /** Cancel a return reminder from the patient page (box B1). */
    public static function handle_cancel(): void {
        check_admin_referer( self::NONCE_ACTION, 'cpms_recall_nonce' );

        $user_id   = (int) get_current_user_id();
        $clinic_id = self::current_clinic_id();
        $recall_id = isset( $_POST['recall_id'] ) ? absint( $_POST['recall_id'] ) : 0;
        $service   = App::recall_service();
        $row       = $service->find( $clinic_id, $recall_id );

        if ( $row === [] ) {
            wp_die( esc_html( 'یادآور پیدا نشد.' ), 404 );
        }
        if ( ! App::recall_access()->may_write( $user_id, $clinic_id, (int) $row['patient_id'], (int) $row['clinician_id'] ) ) {
            RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }

        $service->cancel( $clinic_id, $recall_id );
        wp_safe_redirect( self::back_url( (int) $row['patient_id'], 'cancelled' ) );
        exit;
    }

    private static function current_clinic_id(): int {
        return self::clinic_id_for_user( (int) get_current_user_id() );
    }

    /**
     * CPMS-20261224-065 (part C3) — the Clinic a recall screen is about, resolved
     * from the signed-in user's own active membership.
     *
     * `App::scope()` resolves implicitly only when the installation holds ONE
     * Clinic (SystemClinicResolver, fail-closed by design). On a site with several
     * practices it throws ScopeRequiredException, and the previous `catch (\Throwable)`
     * here turned that into 0 — so the whole return-reminder block silently vanished
     * from the patient page and from the redirect URL, while nothing was logged.
     * That is the same trap CPMS-20261224-059 fixed in DoctorDashboardPage, and the
     * same honest source is used here: the membership of this user. An explicit
     * `clinic_id` request parameter is honoured only when the user IS an active
     * member of that Clinic, so it authorises nothing on its own.
     *
     * Returns 0 when no single Clinic can be read; the caller then skips the block.
     */
    public static function clinic_id_for_user( int $user_id ): int {
        if ( $user_id <= 0 ) {
            return 0;
        }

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

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector; honoured only for a Clinic this user is already an active member of, so it grants nothing.
        $requested = isset( $_GET['clinic_id'] ) ? absint( wp_unslash( $_GET['clinic_id'] ) ) : 0;
        if ( $requested > 0 && in_array( $requested, $ids, true ) ) {
            return $requested;
        }

        return 0;
    }

    private static function back_url( int $patient_id, string $note ): string {
        $args      = [ 'page' => 'cpms-patients', 'patient_id' => $patient_id, 'cpms_recall_note' => $note ];
        $clinic_id = self::current_clinic_id();
        if ( $clinic_id > 0 ) {
            $args['clinic_id'] = $clinic_id;
        }

        return add_query_arg( $args, admin_url( 'admin.php' ) );
    }

    /** The windows the list offers (box B3). */
    public const WINDOWS = [
        'today'   => 'امروز',
        'week'    => 'این هفته',
        'month'   => 'این ماه',
        'overdue' => 'عقب‌افتاده',
        'all'     => 'همه',
    ];

    /**
     * The upcoming-returns list (box B3).
     *
     * @param int    $user_id   the acting WordPress user.
     * @param int    $clinic_id the Clinic whose returns are listed.
     * @param string $window    one of the WINDOWS keys; an unknown value falls back to `week`.
     * @param string $title     the heading rendered above the list.
     *
     * The caller passes no clinician id: RecallAccess decides the clinician scope,
     * so that decision stays in one place.
     */
    public static function render_list( int $user_id, int $clinic_id, string $window = 'week', string $title = 'برگشت‌های پیش رو' ): void {
        $access = App::recall_access();

        echo '<div class="cpms-recall-list" dir="rtl">';
        echo '<h2>' . esc_html( $title ) . '</h2>';

        if ( ! $access->may_list( $user_id, $clinic_id ) ) {
            echo '<p class="notice notice-warning">' . esc_html( 'شما به این بخش دسترسی ندارید.' ) . '</p></div>';

            return;
        }

        self::render_pattern_warning( $clinic_id );

        $window = array_key_exists( $window, self::WINDOWS ) ? $window : 'week';
        $limit  = $access->list_clinician_limit( $user_id, $clinic_id );

        try {
            $rows = App::recall_service()->upcoming( $clinic_id, $window, $limit );
        } catch ( \Throwable $e ) {
            echo '<p class="notice notice-error">' . esc_html( 'خواندن فهرست برگشت‌ها ممکن نشد.' ) . '</p></div>';

            return;
        }

        echo '<p>';
        foreach ( self::WINDOWS as $key => $label ) {
            $url = add_query_arg( 'cpms_recall_window', $key );
            printf(
                '<a class="button%s" href="%s">%s</a> ',
                $key === $window ? ' button-primary' : '',
                esc_url( (string) $url ),
                esc_html( $label )
            );
        }
        echo '</p>';

        if ( $rows === [] ) {
            echo '<p>' . esc_html( 'در این بازه برگشتی ثبت نشده است.' ) . '</p></div>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach ( [ 'بیمار', 'پزشک', 'تاریخ برگشت', 'وضعیت', 'یادآور', 'دلیل لغو' ] as $heading ) {
            echo '<th>' . esc_html( $heading ) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ( $rows as $row ) {
            $status = (string) $row['status'];
            echo '<tr>';
            echo '<td>' . esc_html( (string) ( $row['patient_name'] ?? '' ) ) . '<br><small>' . esc_html( (string) ( $row['patient_mobile'] ?? '' ) ) . '</small></td>';
            echo '<td>' . esc_html( (string) ( $row['clinician_name'] ?? '' ) ) . '</td>';
            echo '<td>' . esc_html( JalaliDate::to_persian_digits( (string) $row['due_jalali'] ) ) . '</td>';
            echo '<td>' . esc_html( RecallStatus::label( $status ) ) . '</td>';
            echo '<td>' . esc_html( self::reminder_text( $row ) ) . '</td>';
            echo '<td>' . esc_html( self::cancel_text( $row ) ) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table></div>';
    }

    /**
     * The per-patient block on the patient page (box B1): create, change,
     * cancel and the history.
     */
    public static function render_patient_panel( int $user_id, int $clinic_id, int $patient_id, int $clinician_id ): void {
        $access = App::recall_access();

        echo '<div class="cpms-recall-patient" dir="rtl"><h2>' . esc_html( 'ویزیت بعدی و یادآور برگشت' ) . '</h2>';

        if ( ! $access->may_read_patient( $user_id, $clinic_id, $patient_id ) ) {
            echo '<p class="notice notice-warning">' . esc_html( 'شما به این بخش دسترسی ندارید.' ) . '</p></div>';

            return;
        }

        self::render_pattern_warning( $clinic_id );

        $may_write = $clinician_id > 0 && $access->may_write( $user_id, $clinic_id, $patient_id, $clinician_id );

        if ( $may_write ) {
            self::render_form( $clinic_id, $patient_id, $clinician_id );
        } else {
            echo '<p>' . esc_html( 'ثبت یا تغییر یادآور برگشت برای شما مجاز نیست.' ) . '</p>';
        }

        self::render_history( $user_id, $clinic_id, $patient_id, $may_write );
        echo '</div>';
    }

    private static function render_form( int $clinic_id, int $patient_id, int $clinician_id ): void {
        $service = App::recall_service();
        $offset  = $service->offset_days( $clinic_id );
        $time    = $service->remind_time( $clinic_id );

        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( self::NONCE_ACTION, 'cpms_recall_nonce' );
        echo '<input type="hidden" name="action" value="cpms_recall_save">';
        echo '<input type="hidden" name="patient_id" value="' . esc_attr( (string) $patient_id ) . '">';
        echo '<input type="hidden" name="clinician_id" value="' . esc_attr( (string) $clinician_id ) . '">';

        // CPMS-20261224-065 part C1 — the panel must not offer a day the practice
        // closed as an available return date, and it must say so in Persian.
        $from       = JalaliDate::from_gregorian( new \DateTimeImmutable( 'now', new \DateTimeZone( RecallService::TIMEZONE ) ) );
        $closed     = [];
        $preset_due = [];
        try {
            foreach ( RecallPreset::labels() as $key => $label ) {
                if ( RecallPreset::CUSTOM === $key ) {
                    continue;
                }
                $due                = RecallPreset::resolve( $key, $from );
                $preset_due[ $key ] = $due;
            }
            if ( $preset_due !== [] ) {
                $dates    = array_map( static fn ( JalaliDate $d ): string => $d->to_gregorian()->format( 'Y-m-d' ), $preset_due );
                $earliest = min( $dates );
                $latest   = max( $dates );
                // One read covers the whole window the presets can offer.
                $closed = $service->closed_notes_between( $clinic_id, $earliest, $latest );
            }
        } catch ( \Throwable ) {
            $closed = [];
        }

        echo '<p><label for="cpms_recall_preset">' . esc_html( 'زمان برگشت' ) . '</label> ';
        echo '<select name="preset" id="cpms_recall_preset">';
        foreach ( RecallPreset::labels() as $key => $label ) {
            $due      = $preset_due[ $key ] ?? null;
            $note     = null === $due ? '' : ( $closed[ $due->to_gregorian()->format( 'Y-m-d' ) ] ?? '' );
            $disabled = '' === $note ? '' : ' disabled';
            $suffix   = '' === $note ? '' : ' — ' . $note;
            echo '<option value="' . esc_attr( $key ) . '"' . esc_attr( $disabled ) . '>' . esc_html( $label . $suffix ) . '</option>';
        }
        echo '</select></p>';

        if ( $closed !== [] ) {
            echo '<div class="notice notice-warning inline cpms-recall-closed" dir="rtl"><p><strong>'
                . esc_html( 'روزهای تعطیل مطب' ) . '</strong></p><ul>';
            foreach ( $closed as $date => $note ) {
                echo '<li>' . esc_html( $note ) . '</li>';
            }
            echo '</ul><p>' . esc_html( 'برای این تاریخ‌ها نوبت و یادآور برگشت ثبت نمی‌شود.' ) . '</p></div>';
        }

        echo '<p><label for="cpms_recall_custom">' . esc_html( 'تاریخ دلخواه شمسی (نمونهٔ ۱۴۰۵/۰۷/۰۱)' ) . '</label> ';
        echo '<input type="text" name="custom_jalali" data-cpms-jalali-post="1" id="cpms_recall_custom" inputmode="numeric" placeholder="۱۴۰۵/۰۷/۰۱"></p>';

        echo '<p><label for="cpms_recall_reason">' . esc_html( 'دلیل (اختیاری، محرمانه)' ) . '</label> ';
        echo '<input type="text" name="reason" id="cpms_recall_reason" maxlength="500" size="40">';
        echo '<br><small>' . esc_html( 'این دلیل فقط در پرونده دیده می‌شود و در پیامک نمی‌آید.' ) . '</small></p>';

        echo '<p class="description">' . esc_html(
            sprintf( 'پیامک یادآوری به‌طور پیش‌فرض %s روز پیش از تاریخ برگشت، ساعت %s به وقت تهران فرستاده می‌شود.', JalaliDate::to_persian_digits( (string) $offset ), JalaliDate::to_persian_digits( $time ) )
        ) . '</p>';

        echo '<p><button type="submit" class="button button-primary">' . esc_html( 'ثبت یادآور برگشت' ) . '</button></p>';
        echo '</form>';
    }

    private static function render_history( int $user_id, int $clinic_id, int $patient_id, bool $may_write ): void {
        $limit = App::recall_access()->list_clinician_limit( $user_id, $clinic_id );

        try {
            $rows = App::recall_service()->history( $clinic_id, $patient_id, $limit );
        } catch ( \Throwable $e ) {
            return;
        }

        echo '<h3>' . esc_html( 'تاریخچهٔ برگشت‌ها' ) . '</h3>';
        if ( $rows === [] ) {
            echo '<p>' . esc_html( 'تاکنون برگشتی برای این بیمار ثبت نشده است.' ) . '</p>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach ( [ 'تاریخ برگشت', 'بازه', 'وضعیت', 'دلیل محرمانه', 'ثبت‌کننده', 'اقدام' ] as $heading ) {
            echo '<th>' . esc_html( $heading ) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ( $rows as $row ) {
            echo '<tr>';
            echo '<td>' . esc_html( JalaliDate::to_persian_digits( (string) $row['due_jalali'] ) ) . '</td>';
            echo '<td>' . esc_html( RecallPreset::label( (string) $row['preset_key'] ) ) . '</td>';
            echo '<td>' . esc_html( RecallStatus::label( (string) $row['status'] ) ) . '</td>';
            echo '<td>' . esc_html( (string) ( $row['reason_private'] ?? '' ) ) . '</td>';
            echo '<td>' . esc_html( (string) ( $row['created_by_role'] ?? '' ) ) . '</td>';
            echo '<td>';
            if ( $may_write && in_array( (string) $row['status'], [ RecallStatus::WAITING, RecallStatus::FAILED ], true ) ) {
                self::render_cancel_button( (int) $row['id'] );
            } else {
                echo '&mdash;';
            }
            echo '</td></tr>';
        }

        echo '</tbody></table>';
    }

    private static function render_cancel_button( int $recall_id ): void {
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
        wp_nonce_field( self::NONCE_ACTION, 'cpms_recall_nonce' );
        echo '<input type="hidden" name="action" value="cpms_recall_cancel">';
        echo '<input type="hidden" name="recall_id" value="' . esc_attr( (string) $recall_id ) . '">';
        echo '<button type="submit" class="button">' . esc_html( 'لغو یادآور' ) . '</button>';
        echo '</form>';
    }

    /**
     * Box B5 — when the recall pattern code is missing, show a Persian warning
     * with a link to the setting, and do not send.
     */
    private static function render_pattern_warning( int $clinic_id ): void {
        try {
            $templates = (array) App::settingsFactory()->forClinic( $clinic_id )->get( 'sms.templates', [] );
        } catch ( \Throwable ) {
            return;
        }

        $check = PatternGuard::check( $templates, SmsEvents::RECALL );
        if ( $check['allowed'] ) {
            return;
        }

        echo wp_kses_post( PatternGuard::warning_html( 'یادآور برگشت بیمار', PatternGuard::settings_url( $clinic_id ) ) );
    }

    /** @param array<string, mixed> $row */
    private static function reminder_text( array $row ): string {
        $status = (string) $row['status'];
        if ( $status === RecallStatus::SENT ) {
            return 'ارسال شد';
        }
        if ( $status === RecallStatus::FAILED ) {
            $error = trim( (string) ( $row['last_error'] ?? '' ) );

            return $error === '' ? 'ارسال نشد' : $error;
        }
        if ( $status === RecallStatus::CANCELLED ) {
            return 'لغو شد';
        }

        return 'ساعت ' . JalaliDate::to_persian_digits( (string) $row['remind_time'] );
    }

    /** @param array<string, mixed> $row */
    private static function cancel_text( array $row ): string {
        if ( (string) $row['status'] !== RecallStatus::CANCELLED ) {
            return '';
        }

        return (string) ( $row['cancelled_reason'] ?? '' ) === RecallStatus::CANCEL_REASON_BOOKED
            ? 'بیمار نوبت گرفت'
            : 'لغو دستی';
    }
}
