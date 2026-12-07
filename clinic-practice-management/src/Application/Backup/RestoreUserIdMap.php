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

    /** @var array<string, array<string, true>> physical table => nullable column set (information_schema) */
    private array $nullable = [];

    public function __construct( private readonly CpmsDb $db ) {
        // `cpms_invoices` (X's keys) and `invoices` (loader's short names) name the same physical table.
        foreach ( WpUserSnapshotExporter::REFERENCE_COLUMNS as $short => $columns ) {
            $this->columns[ $db->table( $short ) ] = $columns;
        }
        $this->excluded[ $db->table( 'cpms_patient_logins' ) ] = [ 'account_key' ];
        $this->excluded[ $db->table( 'cpms_audit_logs' ) ]     = [ 'actor_wp_user_id' ];
        $this->invoices_table                                  = $db->table( 'cpms_invoices' );
    }

    /**
     * @param array<string, mixed> $snapshot Verified WP user snapshot payload.
     * @throws BackupException RESTORE_USER_* on a refused entry.
     */
    public function build( array $snapshot, int $recovery_admin_id ): self {
        // A second build() on the same object starts clean: nothing of the earlier call survives.
        $this->ids     = [];
        $this->skipped = [];
        $this->pending = [];
        $this->plan    = [];
        $this->nullable = [];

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
     * @param string                    $table `cpms_x` (X::REFERENCE_COLUMNS key) or `x` (loader short name).
     * @param array<string, string|null> $row
     * @return array<string, string|null>
     * @throws BackupException RESTORE_USER_UNMAPPED_REFERENCE (reason E_UNMAPPED).
     */
    public function remap_row( string $table, array $row ): array {
        $physical   = $this->db->table( $table );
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

            // A skipped administrator's reference in a nullable column is cleared, and is not re-attributed.
            if ( $old_id > 0 && isset( $this->skipped[ $old_id ] ) && $this->is_nullable( $physical, $column ) ) {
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
        $skipped_admin = $old_id > 0 && isset( $this->skipped[ $old_id ] );
        if ( $skipped_admin && $this->invoices_table === $table ) {
            $message = 'فاکتور صادرشده توسط مدیری که ساخته نمی‌شود.';
        } elseif ( $skipped_admin ) {
            $message = 'ارجاع به مدیری که در این بازیابی ساخته نمی‌شود.';
        } else {
            $message = 'ارجاع به کاربری که در این بازیابی ساخته نمی‌شود.';
        }

        throw BackupException::of(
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
