<?php

declare( strict_types=1 );

namespace ClinicCore\Application\Backup;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Db\CpmsDb;

/**
 * هدفِ «آمادهٔ خالی» برای بازیابی (RESTORE-STEP2).
 *
 * نسخهٔ مستقلِ allowlist آماده‌سازی از BackupService::require_empty_restore_target()
 * و has_disallowed_row() (PR #60): BackupService دست‌نخورده می‌ماند و این کلاس
 * فقط خواندنی است. مجاز: seedهای نصب (clinics/organizations با id=1 و slug
 * دقیقِ default، locations با slug دقیقِ main، license_install با id=1،
 * audit_seq با id=1)، پنج پیامِ عملیاتیِ نصب، کلید jobs.last_tick_at،
 * ردیف‌های job از نوع‌های دوره‌ایِ ثبت‌شده و کل جدول rate_limits. هر ردیف
 * دیگر پیش از نخستین نوشتن رد می‌شود (RESTORE_TARGET_NOT_EMPTY)؛ ledger
 * (schema_migrations) بررسی نمی‌شود.
 */
final class RestorePreparedTarget {

    public function __construct( private readonly CpmsDb $db ) {
    }

    /**
     * @throws BackupException RESTORE_TARGET_NOT_PREPARED یا RESTORE_TARGET_NOT_EMPTY
     */
    public function assert_prepared(): void {
        $ledger = $this->db->table( 'schema_migrations' );
        $tables = $this->db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $this->db->esc_like( $this->db->table( '' ) ) . '%' ]
        );

        foreach ( $tables as $row ) {
            $table = (string) $row['table_name'];
            if ( $ledger === $table ) {
                continue;
            }
            if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) ) {
                throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'Unsupported target table name.' );
            }
            if ( $this->has_disallowed_row( $table ) ) {
                throw BackupException::of( 'RESTORE_TARGET_NOT_EMPTY', 'Restore requires a prepared empty target.' );
            }
        }
    }

    /**
     * True when $table holds a row outside the prepared-restore allowlist.
     * Unlisted tables hold zero rows. Allowed rows: install-time seeds
     * (clinics/organizations id 1 + default slug, locations main slug,
     * license_install id 1, audit_seq id 1), the MIGRATION_START,
     * MIGRATION_DONE, CPMS_ACTIVATED, PHASE2_TZ_DIVERGENCE and LOGIN_FAILED
     * operational-log messages, the jobs.last_tick_at setting, recurring job
     * rows (plus the per-Clinic recall.reminder root scheduled for the default
     * Clinic on a fresh install) regardless of status or attempt count, and
     * rate-limit window rows.
     * Column string comparisons use CAST(... AS BINARY) so case and trailing
     * spaces are byte-exact; NULL checks are unchanged.
     *
     * Copied from BackupService::has_disallowed_row() (PR #60); the two
     * copies must stay in step until a later mission removes the duplicate.
     */
    public function has_disallowed_row( string $table ): bool {
        if ( $table === $this->db->table( 'cpms_clinics' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE NOT (id = 1 AND CAST(slug AS BINARY) = %s) LIMIT 1', [ $table, 'default' ] );
        }
        if ( $table === $this->db->table( 'cpms_organizations' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE NOT (id = 1 AND CAST(slug AS BINARY) = %s) LIMIT 1', [ $table, 'default' ] );
        }
        if ( $table === $this->db->table( 'cpms_locations' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE (slug IS NULL OR CAST(slug AS BINARY) <> %s) LIMIT 1', [ $table, 'main' ] );
        }
        if ( $table === $this->db->table( 'cpms_license_install' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE id <> 1 LIMIT 1', [ $table ] );
        }
        if ( $table === $this->db->table( 'cpms_audit_seq' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE id <> 1 LIMIT 1', [ $table ] );
        }
        if ( $table === $this->db->table( 'cpms_operational_logs' ) ) {
            $messages = [ 'MIGRATION_START', 'MIGRATION_DONE', 'CPMS_ACTIVATED', 'PHASE2_TZ_DIVERGENCE', 'LOGIN_FAILED' ];
            $in_m     = implode( ', ', array_fill( 0, count( $messages ), '%s' ) );

            return [] !== $this->db->fetch_all_strict(
                "SELECT 1 FROM %i WHERE message IS NULL OR CAST(message AS BINARY) NOT IN ($in_m) LIMIT 1",
                array_merge( [ $table ], $messages )
            );
        }
        if ( $table === $this->db->table( 'cpms_settings' ) ) {
            return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i WHERE `key` IS NULL OR CAST(`key` AS BINARY) <> %s LIMIT 1', [ $table, 'jobs.last_tick_at' ] );
        }
        if ( $table === $this->db->table( 'cpms_jobs' ) ) {
            $types   = array_keys( App::RECURRING_JOBS );
            $types[] = \ClinicCore\Application\Jobs\RecallReminderHandler::JOB;
            $in      = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

            return [] !== $this->db->fetch_all_strict(
                "SELECT 1 FROM %i WHERE type IS NULL OR CAST(type AS BINARY) NOT IN ($in) LIMIT 1",
                array_merge( [ $table ], $types )
            );
        }
        if ( $table === $this->db->table( 'cpms_rate_limits' ) ) {
            return false;
        }

        return [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i LIMIT 1', [ $table ] );
    }
}
