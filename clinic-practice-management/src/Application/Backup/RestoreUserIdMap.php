<?php

declare( strict_types=1 );

namespace ClinicCore\Application\Backup;

use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use ClinicCore\Infrastructure\Backup\WpUserSnapshotExporter;
use ClinicCore\Infrastructure\Db\CpmsDb;
use WP_User;

/**
 * نقشهٔ شناسهٔ کاربران وردپرس برای بازیابی (RESTORE-STEP2).
 *
 * build() پیش از هر نوشتن اعتبارسنجی می‌کند (فقط SELECT). کاربران غیرمدیر
 * قدیمی→قدیمی نگاشت می‌شوند و با WpUserRestorePolicy سنجیده می‌شوند
 * (تصادم شناسه/لاگین/ایمیل = Refuse). کاربر مدیر: تنها وقتی شناسهٔ قدیمی
 * برابر recovery_admin_id باشد و کاربرِ هدف با همان شناسه مدیر باشد،
 * به خودش نگاشت می‌شود؛ در غیر این صورت SKIPPED است (ساخته نمی‌شود).
 *
 * remap_row() ارجاع‌های کاربر در ستون‌های WpUserSnapshotExporter::REFERENCE_COLUMNS
 * را از نقشه می‌گذراند؛ ارجاع به مدیرِ SKIPPED با RESTORE_USER_UNMAPPED_REFERENCE
 * و برچسب E_UNMAPPED رد می‌شود — ارجاع‌ها به کاربر دیگری منتقل نمی‌شوند.
 * ارجاع به مدیرِ SKIPPED در ستونِ nullable (مثلاً cpms_payments.voided_by_wp_user_id)
 * به NULL تبدیل می‌شود؛ هرگز به شناسهٔ کاربر دیگری متصل نمی‌شود.
 * ستون‌های patient_logins.account_key و audit_logs.actor_wp_user_id عمداً
 * دست‌نخورده می‌مانند (شناسهٔ مبدأ).
 */
final class RestoreUserIdMap {

    public const REASON_UNMAPPED = 'E_UNMAPPED';

    /**
     * Allow-list of nullable reference columns where a skipped administrator's reference is cleared to NULL
     * and is not re-attributed. The three that are not pure provenance (cpms_clinicians.wp_user_id,
     * cpms_payments.voided_by_wp_user_id, cpms_slot_holds.holder_wp_user_id) are recorded as an open item.
     * A nullable column absent from this list (for example cpms_notifications.recipient_wp_user_id) still refuses;
     * a notification whose recipient is a skipped administrator is dropped instead (D-N1, see remap_row()).
     *
     * @var array<string, list<string>>
     */
    private const CLEARABLE_REFERENCES = array(
        'cpms_appointments'         => array( 'cancelled_by_wp_user_id' ),
        'cpms_clinics'              => array( 'status_updated_by_wp_user_id' ),
        'cpms_clinical_notes'       => array( 'updated_by_wp_user_id' ),
        'cpms_clinic_memberships'   => array( 'invited_by_wp_user_id' ),
        'cpms_clinicians'           => array( 'wp_user_id' ),
        'cpms_ocr_jobs'             => array( 'reviewed_by_wp_user_id' ),
        'cpms_payments'             => array( 'voided_by_wp_user_id' ),
        'cpms_settings'             => array( 'updated_by_wp_user_id' ),
        'cpms_slot_holds'           => array( 'holder_wp_user_id' ),
        'cpms_visit_status_history' => array( 'actor_wp_user_id' ),
        'cpms_visits'               => array( 'cancelled_by_wp_user_id' ),
    );

    /** @var array<int, int> old id => target id */
    private array $ids = [];

    /** @var array<int, true> skipped administrator old ids */
    private array $skipped = [];

    /** @var array<int, true> created (missing, non-administrator) old ids that await their target id */
    private array $pending = [];

    /** @var list<array{decision: string, error_code: ?string, reason: string, user: array<string, mixed>, existing_id: ?int}> */
    private array $plan = [];

    /** @var array<string, list<string>> physical table name => WP user id columns (X::REFERENCE_COLUMNS) */
    private array $columns = [];

    /** @var array<string, list<string>> physical table name => columns that keep the source id */
    private array $excluded = [];

    private string $invoices_table = '';

    /** Rows dropped by the non-audit JSON rules (idempotency rows, jobs of a skipped administrator). */
    private int $json_rows_dropped = 0;

    /** Operational-log user fields that named a skipped administrator and were set to JSON null. */
    private int $json_fields_nulled = 0;

    /** Notification rows dropped because their recipient is a skipped administrator (D-N1). */
    private int $notifications_dropped = 0;

    /** @var array<string, array<string, true>> physical table => nullable column set (information_schema) */
    private array $nullable = [];

    /** @var array<string, array<string, true>> physical table => nullable columns that may be cleared */
    private array $clears = [];

    public function __construct( private readonly CpmsDb $db ) {
        // `cpms_invoices` (X's keys) and `invoices` (loader's short names) name the same physical table.
        foreach ( WpUserSnapshotExporter::REFERENCE_COLUMNS as $short => $columns ) {
            $this->columns[ $db->table( $short ) ] = $columns;
        }
        $this->excluded[ $db->table( 'cpms_patient_logins' ) ] = [ 'account_key' ];
        $this->excluded[ $db->table( 'cpms_audit_logs' ) ]     = [ 'actor_wp_user_id' ];
        $this->invoices_table                                  = $db->table( 'cpms_invoices' );
        foreach ( self::CLEARABLE_REFERENCES as $short => $columns ) {
            $this->clears[ $db->table( $short ) ] = array_fill_keys( $columns, true );
        }
    }

    /**
     * @param array<string, mixed> $snapshot Verified WP user snapshot payload.
     * @throws BackupException RESTORE_USER_* on a refused entry.
     */
    public function build( array $snapshot, int $recovery_admin_id ): self {
        // A second build() on the same object starts clean: nothing of the earlier call survives.
        $this->ids                   = array();
        $this->skipped               = array();
        $this->pending               = array();
        $this->plan                  = array();
        $this->nullable              = array();
        $this->json_rows_dropped     = 0;
        $this->json_fields_nulled    = 0;
        $this->notifications_dropped = 0;

        $users = $snapshot['users'] ?? null;
        if ( ! is_array( $users ) ) {
            throw BackupException::of( 'RESTORE_USER_SNAPSHOT_INVALID', 'WP user snapshot users list is missing.' );
        }

        $policy      = new WpUserRestorePolicy( $this->db );
        $seen_ids    = [];
        $seen_logins = [];
        $seen_emails = [];

        foreach ( $users as $entry ) {
            if ( ! is_array( $entry ) ) {
                throw BackupException::of( 'RESTORE_USER_SNAPSHOT_INVALID', 'WP user snapshot contains a non-array user entry.' );
            }

            $id    = is_int( $entry['ID'] ?? null ) ? $entry['ID'] : 0;
            $login = is_string( $entry['user_login'] ?? null ) ? trim( $entry['user_login'] ) : '';
            $email = is_string( $entry['user_email'] ?? null ) ? trim( $entry['user_email'] ) : '';
            $roles = $this->string_roles( $entry['roles'] ?? null );

            if ( $id <= 0 || '' === $login || '' === $email || null === $roles ) {
                throw BackupException::of( 'RESTORE_USER_SNAPSHOT_INVALID', 'Snapshot user entry is missing required ID, login, email, or roles.' );
            }

            $login_key = strtolower( $login );
            $email_key = strtolower( $email );
            if ( isset( $seen_ids[ $id ] ) || isset( $seen_logins[ $login_key ] ) || isset( $seen_emails[ $email_key ] ) ) {
                throw BackupException::of(
                    'RESTORE_USER_SNAPSHOT_DUPLICATE',
                    'WP user snapshot contains duplicate ID, login, or email entries.',
                    [ 'wp_user_id' => $id ]
                );
            }
            $seen_ids[ $id ]           = true;
            $seen_logins[ $login_key ] = true;
            $seen_emails[ $email_key ] = true;

            if ( in_array( 'administrator', $roles, true ) ) {
                if ( $id === $recovery_admin_id && $this->target_user_is_administrator( $id ) ) {
                    $this->ids[ $id ] = $id;
                } else {
                    $this->skipped[ $id ] = true;
                }
                continue;
            }

            $evaluation = $policy->evaluate_user( $entry );
            if ( WpUserRestorePolicy::DECISION_REFUSE === $evaluation['decision'] ) {
                throw BackupException::of(
                    (string) ( $evaluation['error_code'] ?? 'RESTORE_USER_REFUSED' ),
                    $evaluation['reason'],
                    [ 'wp_user_id' => $id ]
                );
            }

            // A created user takes a new id from the WordPress user API; only that id may enter the map.
            if ( WpUserRestorePolicy::DECISION_CREATE === $evaluation['decision'] ) {
                $this->pending[ $id ] = true;
            } else {
                $this->ids[ $id ] = $id;
            }
            $this->plan[] = $evaluation;
        }

        return $this;
    }

    /** @return array<int, int> old id => target id (created users appear only after assign_created()) */
    public function ids(): array {
        return $this->ids;
    }

    /** @return list<int> old ids of created users that still wait for their target id */
    public function pending_ids(): array {
        $ids = array_keys( $this->pending );
        sort( $ids, SORT_NUMERIC );

        return $ids;
    }

    /**
     * Completes the map with the ids the WordPress user API returned for the created users.
     * Validated in full before the first change; the map is then the only source of target ids.
     *
     * @param array<int, int> $created old id => new id
     * @throws BackupException RESTORE_USER_MAP_INVALID on an unknown, repeated, or non-positive id.
     */
    public function assign_created( array $created ): void {
        $targets = [];
        foreach ( $this->ids as $target ) {
            $targets[ $target ] = true;
        }
        foreach ( $created as $old_id => $new_id ) {
            if ( ! isset( $this->pending[ $old_id ] ) || $new_id <= 0 || isset( $targets[ $new_id ] ) ) {
                throw BackupException::of(
                    'RESTORE_USER_MAP_INVALID',
                    'A created user id does not fit the restore map.',
                    [ 'wp_user_id' => $old_id ]
                );
            }
            $targets[ $new_id ] = true;
        }
        foreach ( $created as $old_id => $new_id ) {
            $this->ids[ $old_id ] = $new_id;
            unset( $this->pending[ $old_id ] );
        }
    }

    /**
     * Refuses to load rows while a created user still has no target id.
     *
     * @throws BackupException RESTORE_USER_MAP_INCOMPLETE
     */
    public function assert_complete(): void {
        if ( [] !== $this->pending ) {
            throw BackupException::of( 'RESTORE_USER_MAP_INCOMPLETE', 'A created restore user has no target id yet.' );
        }
    }

    /** Rows dropped by the non-audit JSON rules since the last build(). */
    public function json_rows_dropped(): int {
        return $this->json_rows_dropped;
    }

    /** Operational-log user fields set to null (skipped administrator or absent id) since the last build(). */
    public function json_fields_nulled(): int {
        return $this->json_fields_nulled;
    }

    /** Notification rows dropped because the recipient is a skipped administrator since the last build() (D-N1). */
    public function notifications_dropped(): int {
        return $this->notifications_dropped;
    }

    /** @return list<int> old ids of the skipped administrators */
    public function skipped_ids(): array {
        $ids = array_keys( $this->skipped );
        sort( $ids, SORT_NUMERIC );

        return $ids;
    }

    /**
     * WpUserRestorePolicy plan steps of the mapped (created or preserved) users.
     *
     * @return list<array{decision: string, error_code: ?string, reason: string, user: array<string, mixed>, existing_id: ?int}>
     */
    public function plan(): array {
        return $this->plan;
    }

    /**
     * Remap the WP user id columns of one dump row; NULL and 0 stay unchanged.
     *
     * Non-audit JSON columns: an idempotency row is dropped; a job whose actor_id is not in the map (a skipped
     * administrator, or an id the snapshot does not carry) is dropped and counted; a job's actor_id is remapped;
     * an operational-log wp_user_id, actor or by that is not in the map becomes JSON null and is counted.
     * A notification whose recipient is a skipped administrator is dropped and counted (D-N1); an unmapped
     * recipient that is not skipped still refuses. Audit before/after blobs are not touched.
     *
     * @param string                    $table `cpms_x` (X::REFERENCE_COLUMNS key) or `x` (loader short name).
     * @param array<string, string|null> $row
     * @return array<string, string|null>|null null when the row is dropped
     * @throws BackupException RESTORE_USER_UNMAPPED_REFERENCE (reason E_UNMAPPED).
     */
    public function remap_row( string $table, array $row ): ?array {
        $physical = $this->db->table( $table );
        if ( $physical === $this->db->table( 'cpms_idempotency_keys' ) ) {
            ++$this->json_rows_dropped;

            return null;
        }
        if ( $physical === $this->db->table( 'cpms_jobs' ) && ! $this->remap_job_payload( $row ) ) {
            ++$this->json_rows_dropped;

            return null;
        }
        // D-N1: the administrator of a skipped notification recipient does not exist on the new install.
        if ( $physical === $this->db->table( 'cpms_notifications' ) && $this->recipient_is_skipped( $row ) ) {
            ++$this->notifications_dropped;

            return null;
        }
        if ( $physical === $this->db->table( 'cpms_operational_logs' ) ) {
            $row = $this->remap_operational_context( $row );
        }
        $excluded   = $this->excluded[ $physical ] ?? [];
        $source_key = $this->source_account_key( $physical, $row );
        foreach ( $this->columns[ $physical ] ?? [] as $column ) {
            if ( in_array( $column, $excluded, true ) ) {
                continue;
            }

            $value = $row[ $column ] ?? null;
            if ( null === $value ) {
                continue;
            }
            $old_id = is_numeric( $value ) ? (int) $value : -1;
            if ( 0 === $old_id ) {
                continue;
            }
            if ( $old_id > 0 && isset( $this->ids[ $old_id ] ) ) {
                $row[ $column ] = (string) $this->ids[ $old_id ];
                continue;
            }

            // A skipped administrator's reference in a provenance column is cleared, and is not re-attributed.
            // A delivery target (a notification recipient) is not provenance: NULLing it would keep the row
            // and silently lose who it was for, so that column still refuses.
            if (
                $old_id > 0 && isset( $this->skipped[ $old_id ] )
                && $this->is_nullable( $physical, $column )
                && isset( $this->clears[ $physical ][ $column ] )
            ) {
                $row[ $column ] = null;
                continue;
            }

            $this->refuse_reference( $physical, $column, $old_id );
        }

        // The account key of an account row is the same user id, so it follows the mapped id.
        if ( null !== $source_key ) {
            $row['account_key'] = $row['wp_user_id'] ?? null;
        }

        return $row;
    }

    /**
     * Rewrites the payload actor_id of a job. Returns false when the actor is not in the map (the job is dropped).
     *
     * @param array<string, string|null> $row passed by reference; payload_json is rewritten in place.
     */
    private function remap_job_payload( array &$row ): bool {
        $payload = $this->decode_object( $row['payload_json'] ?? null );
        $actor   = null === $payload ? 0 : $this->json_id( $payload['actor_id'] ?? null );
        if ( $actor <= 0 ) {
            return true;
        }
        [ $skipped, $target ] = $this->json_user_target( $actor );
        if ( $skipped ) {
            return false;
        }
        $payload['actor_id'] = $target;
        $row['payload_json'] = $this->encode_object( $payload );

        return true;
    }

    /**
     * Operational-log user fields (wp_user_id, actor, by) follow the map; a field that is not in the map becomes null.
     * Other text in the context is left unchanged.
     *
     * @param array<string, string|null> $row
     * @return array<string, string|null>
     */
    private function remap_operational_context( array $row ): array {
        $context = $this->decode_object( $row['context_json'] ?? null );
        if ( null === $context ) {
            return $row;
        }
        $changed = false;
        foreach ( [ 'wp_user_id', 'actor', 'by' ] as $key ) {
            $old = $this->json_id( $context[ $key ] ?? null );
            if ( $old <= 0 ) {
                continue;
            }
            [ $skipped, $target ] = $this->json_user_target( $old );
            if ( $skipped ) {
                ++$this->json_fields_nulled;
            }
            $context[ $key ] = $skipped ? null : $target;
            $changed         = true;
        }
        if ( $changed ) {
            $row['context_json'] = $this->encode_object( $context );
        }

        return $row;
    }

    /**
     * Whether a notification recipient names a skipped administrator (D-N1). A recipient that is mapped or
     * absent is not skipped and is handled by the column loop.
     *
     * @param array<string, string|null> $row
     */
    private function recipient_is_skipped( array $row ): bool {
        $old_id = is_numeric( $row['recipient_wp_user_id'] ?? null ) ? (int) $row['recipient_wp_user_id'] : 0;

        return $old_id > 0 && isset( $this->skipped[ $old_id ] );
    }

    /**
     * Target id of a user named inside a JSON field: [false, target] for a kept or created user;
     * [true, null] for a skipped administrator or an id that the snapshot does not carry. The caller drops
     * the job or nulls the log field and counts it, so a JSON id does not refuse the whole restore (OI-10).
     *
     * @return array{0: bool, 1: ?int}
     */
    private function json_user_target( int $old_id ): array {
        if ( isset( $this->ids[ $old_id ] ) ) {
            return [ false, $this->ids[ $old_id ] ];
        }

        return [ true, null ];
    }

    /** @return array<string, mixed>|null */
    private function decode_object( mixed $json ): ?array {
        if ( ! is_string( $json ) || '' === $json ) {
            return null;
        }
        $decoded = json_decode( $json, true );

        return is_array( $decoded ) && ! array_is_list( $decoded ) ? $decoded : null;
    }

    /** @param array<string, mixed> $value */
    private function encode_object( array $value ): string {
        return (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- plain PHP keeps this class loadable without WordPress; JSON_THROW_ON_ERROR is kept.
    }

    /** Positive integer id from a JSON value (int or digit string); 0 when the value is not an id. */
    private function json_id( mixed $value ): int {
        if ( is_int( $value ) ) {
            return $value;
        }

        return is_string( $value ) && ctype_digit( $value ) ? (int) $value : 0;
    }

    /**
     * Source wp_user_id of an account row with a non-NULL account_key, or null when the row has none to follow.
     * A key that differs from the source wp_user_id is refused here, so no mismatched key reaches the target.
     *
     * @param array<string, string|null> $row
     * @throws BackupException RESTORE_ACCOUNT_KEY_MISMATCH
     */
    private function source_account_key( string $physical, array $row ): ?int {
        if ( $physical !== $this->db->table( 'cpms_patient_logins' )
            || ( $row['kind'] ?? null ) !== 'account'
            || null === ( $row['account_key'] ?? null ) ) {
            return null;
        }
        $source_user = is_numeric( $row['wp_user_id'] ?? null ) ? (int) $row['wp_user_id'] : 0;
        if ( ! is_numeric( $row['account_key'] ) || (int) $row['account_key'] !== $source_user ) {
            throw BackupException::of(
                'RESTORE_ACCOUNT_KEY_MISMATCH',
                'Patient login account_key does not match wp_user_id.',
                [ 'wp_user_id' => $source_user ]
            );
        }

        return $source_user;
    }

    /**
     * @return list<string>|null
     */
    private function string_roles( mixed $raw ): ?array {
        if ( ! is_array( $raw ) ) {
            return null;
        }
        $roles = [];
        foreach ( $raw as $role ) {
            if ( ! is_string( $role ) ) {
                return null;
            }
            $trimmed = trim( $role );
            if ( '' !== $trimmed ) {
                $roles[] = $trimmed;
            }
        }

        return array_values( array_unique( $roles ) );
    }

    /**
     * Whether a column accepts NULL, read once per table from information_schema during build().
     */
    private function is_nullable( string $table, string $column ): bool {
        if ( ! isset( $this->nullable[ $table ] ) ) {
            $rows = $this->db->fetch_all_strict(
                'SELECT COLUMN_NAME AS column_name, IS_NULLABLE AS is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s',
                [ $table ]
            );
            $set  = [];
            foreach ( $rows as $row ) {
                if ( 'YES' === strtoupper( (string) $row['is_nullable'] ) ) {
                    $set[ (string) $row['column_name'] ] = true;
                }
            }
            $this->nullable[ $table ] = $set;
        }

        return isset( $this->nullable[ $table ][ $column ] );
    }

    private function target_user_is_administrator( int $id ): bool {
        $user = new WP_User( $id );

        return $user->exists() && in_array( 'administrator', (array) $user->roles, true );
    }

    /**
     * @param string $table physical table name
     * @throws BackupException RESTORE_USER_UNMAPPED_REFERENCE
     */
    private function refuse_reference( string $table, string $column, int $old_id ): void {
        throw $this->unmapped_reference( $table, $column, $old_id );
    }

    /**
     * Builds the RESTORE_USER_UNMAPPED_REFERENCE refusal for one reference.
     *
     * @param string $table physical table name
     */
    private function unmapped_reference( string $table, string $column, int $old_id ): BackupException {
        $skipped_admin = $old_id > 0 && isset( $this->skipped[ $old_id ] );
        if ( $skipped_admin && $this->invoices_table === $table ) {
            $message = 'فاکتور صادرشده توسط مدیری که ساخته نمی‌شود.';
        } elseif ( $skipped_admin ) {
            $message = 'ارجاع به مدیری که در این بازیابی ساخته نمی‌شود.';
        } else {
            $message = 'ارجاع به کاربری که در این بازیابی ساخته نمی‌شود.';
        }

        return BackupException::of(
            'RESTORE_USER_UNMAPPED_REFERENCE',
            $message,
            [
                'reason'     => self::REASON_UNMAPPED,
                'wp_user_id' => max( $old_id, 0 ),
                'table'      => $table,
                'column'     => $column,
            ]
        );
    }
}
