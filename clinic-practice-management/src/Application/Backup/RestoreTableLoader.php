<?php

declare( strict_types=1 );

namespace ClinicCore\Application\Backup;

use ClinicCore\Domain\Backup\RestoreDumpReader;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\RestorePatientLoginKeyValidator;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use ClinicCore\Infrastructure\Db\CpmsDb;

/**
 * بارگذاری بدون DDLِ dump در جدول‌های آمادهٔ خالی (design §5 سطر :101).
 *
 * هیچ DDLای اجرا نمی‌شود؛ تنها نوشتن‌ها `INSERT INTO` و یک `UPDATE` بستنِ
 * bindingها هستند. پیش‌شرط‌ها پیش از نخستین نوشتن اثبات می‌شوند (نسخهٔ schema،
 * حضور و خالی‌بودن جدول‌های دو طرف، ستون‌ها، sql_mode) و ترتیب از گراف FK
 * واقعی می‌آید (cycle = Refuse). بدون DDL هیچ implicit commit رخ نمی‌دهد
 * (https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)، پس شکست
 * میانی با ROLLBACK به «صفر ردیف» برمی‌گردد. به مسیر تولیدی وصل نیست.
 */
final class RestoreTableLoader {
    /** درج نمی‌شوند و از قاعدهٔ خالی مستثنا هستند (نام کوتاه). */
    public const SKIP_TABLES = [ 'schema_migrations', 'audit_seq' ];

    private const CHUNK_ROWS = 200;

    /**
     * Rate buckets that carry no WordPress user id: client IP, hashed mobile, hashed national id,
     * hashed username. Their builders: LoginRateLimiter (`login-ip:`, `login-user:`), OtpService
     * (`otp-ip:`, `otp-verify-ip:`, `otp-day:`/`otp-hour:` via mobile_rate_limit_key_with_domain),
     * PatientNidHmac (`pl-ip:`, `pl-mob:`, `nid:`), PatientRegistrationService (`reg-ip:` via
     * ip_rate_limit_key_with_domain, `reg-mob:`, `reg-nid:` via the HMAC helpers).
     */
    public const RATE_KEY_PREFIXES = [
        'login-ip:', 'login-user:', 'otp-ip:', 'otp-verify-ip:', 'otp-day:', 'otp-hour:',
        'pl-ip:', 'pl-mob:', 'nid:', 'reg-ip:', 'reg-mob:', 'reg-nid:',
    ];

    /** Shape of `cpms_rate_limits` in the restore (map mode) path; short name as used by the loader. */
    private const RATE_LIMIT_SHORT = 'rate_limits';

    /** Rate-limit rows dropped by the last map-mode load (user-keyed or unclassified buckets). */
    private int $rate_rows_dropped = 0;

    public function __construct( private readonly CpmsDb $db ) {
    }

    /**
     * True only for a bucket whose key is positively known to carry no WordPress user id.
     * A key outside that list (user-keyed or unclassified) is dropped by the map-mode load.
     */
    public static function rate_key_is_restorable( string $key ): bool {
        foreach ( self::RATE_KEY_PREFIXES as $prefix ) {
            if ( str_starts_with( $key, $prefix ) ) {
                return true;
            }
        }

        return false;
    }

    /** Number of `cpms_rate_limits` rows the last map-mode load dropped (rate state is not data). */
    public function rate_rows_dropped(): int {
        return $this->rate_rows_dropped;
    }

    /**
     * پاس فقط‌خواندنی؛ نسخهٔ schema از ledgerِ خودِ dump.
     *
     * @param RestoreUserIdMap|null $map با نقشه، هدفِ «آماده» (با seedهای نصب) هم پذیرفته می‌شود.
     * @return array{source_prefix: string, target_prefix: string, table_map: array<string, string>, source_version: string, tables: list<string>, columns: array<string, list<string>>, rows: array<string, int>, digest: string, order: list<string>}
     */
    public function preflight( RestoreDumpReader $reader, ?string $expected_version = null, ?RestoreUserIdMap $map = null ): array {
        if ( null !== $map ) {
            ( new RestorePreparedTarget( $this->db ) )->assert_prepared();
        }
        $digest        = $reader->digest();
        $source_tables = $reader->tables();
        $prefix_map    = ( new RestorePrefixMap( $this->db ) )->resolve( $source_tables );
        $dump_tables   = array_values( $prefix_map['tables'] );

        // The tables() pass is complete now; a dump that changed under it is refused before any write.
        $this->assert_completed_pass_digest( $reader, $digest );

        $columns = [];
        $rows    = [];
        $source  = '';
        foreach ( $reader->inserts() as $batch ) {
            if ( ! isset( $prefix_map['tables'][ $batch['table'] ] ) ) {
                throw BackupException::of( 'RESTORE_DUMP_SYNTAX', 'The dump inserts into a table it never declares.' );
            }
            $table = $prefix_map['tables'][ $batch['table'] ];
            if ( $this->short_name( $table ) === 'schema_migrations' ) {
                $source = $this->max_version( $source, $batch );
                continue;
            }
            // Census of loaded rows only: a skipped table is read or seeded, never inserted.
            if ( ! $this->skipped( $table ) ) {
                $rows[ $table ] = ( $rows[ $table ] ?? 0 ) + count( $batch['rows'] );
            }
            if ( isset( $columns[ $table ] ) && $columns[ $table ] !== $batch['columns'] ) {
                throw BackupException::of( 'RESTORE_COLUMN_MISMATCH', 'The dump declares two different column sets for one table.' );
            }
            $columns[ $table ] = $batch['columns'];
        }
        // ... and so is the inserts() pass. Failing here still precedes the first write.
        $this->assert_completed_pass_digest( $reader, $digest );

        return [
            'source_prefix'  => $prefix_map['source'],
            'target_prefix'  => $prefix_map['target'],
            'table_map'      => $prefix_map['tables'],
            'source_version' => $source,
            'tables'         => $dump_tables,
            'columns'        => $columns,
            'rows'           => $rows,
            'digest'         => $digest,
            'order'          => $this->assert_target_ready( $dump_tables, $source, $columns, $expected_version, $map ),
        ];
    }

    /**
     * بارگذاری در یک تراکنش (پیش‌شرط‌ها دوباره پیش از نخستین نوشتن بررسی می‌شوند).
     *
     * @param array{source_prefix: string, target_prefix: string, table_map: array<string, string>, source_version: string, tables: list<string>, columns: array<string, list<string>>, rows: array<string, int>, digest: string, order: list<string>} $plan
     * @param RestoreUserIdMap|null $map بدون نقشه: مسیر پیشین بدون تغییر. با نقشه:
     *                                           allowlist هدفِ آماده به‌جای «هیچ ردیفی»،
     *                                           ساخت کاربران مجاز، حذف seedها (برعکسِ ترتیب FK)،
     *                                           remap ردیف‌ها و سپس K::validate_and_recompute —
     *                                           همه در همین یک تراکنش.
     * @return array{tables: int, rows: int, bindings_closed: int}
     */
    public function load( array $plan, RestoreDumpReader $reader, ?RestoreUserIdMap $map = null ): array {
        $counts          = [];
        $rows            = 0;
        $bindings_closed = 0;
        $strict          = $this->db->is_strict();
        $this->db->setStrict( true );
        // Value-bearing SQL never reaches display/log: suppression is restored in finally.
        $show_errors     = $this->db->wpdb()->show_errors( false );
        $suppress_errors = $this->db->wpdb()->suppress_errors( true );
        // Diagnostics snapshot: only rows added by THIS load may be touched afterwards.
        $ez_count      = isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) ? count( $GLOBALS['EZSQL_ERROR'] ) : 0;
        $queries_count = is_array( $this->db->wpdb()->queries ?? null ) ? count( $this->db->wpdb()->queries ) : 0;
        $failed        = false;
        // old id => new id of the users this run creates (filled by the transaction, read on failure).
        $assigned = [];

        $this->rate_rows_dropped = 0;
        try {
            // The plan belongs to specific bytes: a different dump with the same columns must not load.
            if ( ( $plan['digest'] ?? '' ) === '' || $reader->digest() !== $plan['digest'] ) {
                throw BackupException::of( 'RESTORE_DUMP_CHANGED', 'The dump is not the one this plan was built from.' );
            }
            $prefix_map = ( new RestorePrefixMap( $this->db ) )->resolve( array_keys( $plan['table_map'] ) );
            if ( $prefix_map['tables'] !== $plan['table_map'] || $prefix_map['source'] !== $plan['source_prefix'] || $prefix_map['target'] !== $plan['target_prefix'] ) {
                throw BackupException::of( 'RESTORE_DUMP_CHANGED', 'The restore prefix plan changed after preflight.' );
            }
            if ( $this->assert_target_ready( $plan['tables'], $plan['source_version'], $plan['columns'], null, $map ) !== $plan['order'] ) {
                throw BackupException::of( 'RESTORE_FK_ORDER_CHANGED', 'The target foreign-key graph changed after preflight.' );
            }
            $this->db->transactional(
                function () use ( $reader, $plan, $map, &$counts, &$rows, &$bindings_closed, &$assigned ): void {
                    if ( null !== $map ) {
                        // (1) کاربران مجاز پیش از جدول‌ها ساخته/حفظ می‌شوند؛
                        //     شناسهٔ تازهٔ هر کاربرِ ساخته‌شده
                        //     در نقشه می‌نشیند و پیش از نخستین remap کامل می‌شود.
                        ( new WpUserRestorePolicy( $this->db ) )->apply_plan( $map->plan(), $assigned );
                        $map->assign_created( $assigned );
                        $map->assert_complete();
                        // (2) seedهای هدف با ردیف‌های dump جایگزین می‌شوند: فرزند پیش از والد،
                        //     ledger و audit_seq دست‌نخورده می‌مانند.
                        foreach ( array_reverse( $plan['order'] ) as $table ) {
                            if ( ! $this->db->query( 'DELETE FROM %i', [ $table ] ) ) {
                                throw BackupException::of( 'RESTORE_LOAD_FAILED', 'A restore DELETE was refused.' );
                            }
                        }
                    }
                    // Parent tables first: the order comes from the live FK graph.
                    foreach ( $plan['order'] as $table ) {
                        if ( ! isset( $plan['columns'][ $table ] ) ) {
                            continue; // Declared but empty: no INSERT, no extra dump pass.
                        }
                        foreach ( $reader->inserts() as $batch ) {
                            if ( ( $plan['table_map'][ $batch['table'] ] ?? null ) !== $table ) {
                                continue;
                            }
                            if ( ( $plan['columns'][ $table ] ?? null ) !== $batch['columns'] ) {
                                throw BackupException::of( 'RESTORE_COLUMN_MISMATCH', 'The dump no longer matches the preflight column census.' );
                            }
                            $rows            += $this->insert_batch(
                                $table,
                                $batch['columns'],
                                $batch['rows'],
                                $map,
                                $this->rate_rows_dropped
                            );
                            $counts[ $table ] = ( $counts[ $table ] ?? 0 ) + count( $batch['rows'] );
                        }
                        // Every completed pass, not only the last one, must be the plan's bytes.
                        $this->assert_completed_pass_digest( $reader, (string) $plan['digest'] );
                    }
                    // Map mode: patient_logins keys are recomputed from the mapped ids and bindings
                    // closed, then WP sessions cleared — inside this transaction, before COMMIT.
                    if ( null !== $map ) {
                        $validator        = new RestorePatientLoginKeyValidator( $this->db );
                        $summary          = $validator->validate_and_recompute();
                        $bindings_closed += (int) $summary['bindings_closed'];
                        $validator->clear_all_wp_sessions();
                    }
                    // The bytes this pass consumed must be the bytes the plan was built from:
                    // checked BEFORE the transaction commits, so a mismatch rolls back.
                    $this->assert_pass_digest( $reader, $plan );
                    // Every planned table must deliver exactly the rows preflight counted.
                    foreach ( $plan['rows'] ?? [] as $table => $expected ) {
                        if ( ( $counts[ $table ] ?? 0 ) !== $expected ) {
                            throw BackupException::of( 'RESTORE_LOAD_INCOMPLETE', 'The dump lost rows between preflight and load.' );
                        }
                    }
                    if ( null === $map ) {
                        $bindings_closed += $this->close_bindings();
                    }
                }
            );
        } catch ( BackupException $error ) {
            $failed = true;
            $this->clear_last_query();
            $this->clean_planned_user_caches( array_values( $assigned ) );

            throw $error;
        } catch ( \Throwable $error ) {
            $failed = true;
            $this->clear_last_query();
            $this->clean_planned_user_caches( array_values( $assigned ) );

            // Never surface driver text: the barrier/UI boundary owns messaging. A failed
            // transaction control leaves the rows' fate unproven, so no rollback is claimed.
            if ( str_starts_with( $error->getMessage(), 'transaction ' ) ) {
                throw BackupException::of( 'RESTORE_LOAD_UNKNOWN_STATE', 'The restore load failed and the transaction state is unknown; reconciliation is required.' );
            }

            throw BackupException::of( 'RESTORE_LOAD_FAILED', 'The restore load failed and was rolled back.' );
        } finally {
            try {
                $this->scrub_diagnostics( $ez_count, $queries_count, $failed );
            } finally {
                $this->db->setStrict( $strict );
                $this->db->wpdb()->show_errors( $show_errors );
                $this->db->wpdb()->suppress_errors( $suppress_errors );
            }
        }

        return [ 'tables' => count( $counts ), 'rows' => $rows, 'bindings_closed' => $bindings_closed ];
    }

    /** آخرین کوئری/خطای wpdb (که می‌تواند مقدارِ ردیف را در خود داشته باشد) پاک می‌شود. */
    private function clear_last_query(): void {
        $this->db->wpdb()->last_query = '';
        $this->db->wpdb()->last_error = '';
    }

    /**
     * شناسهٔ کاربرانِ ساخته‌شده (هدف) پس از یک شکست پاک می‌شود تا
     * کاربرِ برگشت‌خورده در حافظهٔ فرایند باقی نماند.
     *
     * @param list<int> $ids
     */
    private function clean_planned_user_caches( array $ids ): void {
        foreach ( $ids as $id ) {
            if ( $id > 0 ) {
                clean_user_cache( $id );
            }
        }
    }

    /**
     * هر پاسِ کامل‌شده باید همان بایت‌های plan باشد (پیش از COMMIT و پیش از هر نوشتن).
     *
     * A pass the reader abandoned mid-way leaves the digest null, and a null digest is never
     * compared as if that pass had completed; only a finished pass can disprove the bytes.
     */
    private function assert_completed_pass_digest( RestoreDumpReader $reader, string $expected ): void {
        $streamed = $reader->last_pass_digest();
        if ( null !== $streamed && $streamed !== $expected ) {
            throw BackupException::of( 'RESTORE_DUMP_CHANGED', 'The dump changed while it was being read.' );
        }
    }

    /**
     * پاسِ اخیرِ خواننده باید همان بایت‌های plan باشد (پیش از COMMIT).
     *
     * If no pass ran, the dump declared no INSERT at all, so this load read no dump bytes and
     * the path digest checked at the start of `load()` is the only evidence there is; falling
     * back to it cannot hide a changed value because no value was written.
     */
    private function assert_pass_digest( RestoreDumpReader $reader, array $plan ): void {
        $streamed = $reader->last_pass_digest() ?? $reader->digest();
        if ( $streamed !== $plan['digest'] ) {
            throw BackupException::of( 'RESTORE_DUMP_CHANGED', 'The dump changed while it was being read.' );
        }
    }

    /**
     * پاک‌سازیِ تشخیص‌های افزودهٔ همین بارگذاری. ردیف‌های قدیمی دست‌نخورده می‌مانند و
     * ردیف‌های تازه حذف نمی‌شوند بلکه درجا بی‌اثر می‌شوند (ledger آزمون به آن تکیه دارد).
     */
    private function scrub_diagnostics( int $ez_count, int $queries_count, bool $failed ): void {
        global $EZSQL_ERROR;

        $marker = '[restore statement redacted]';
        $wpdb   = $this->db->wpdb();
        if ( is_array( $EZSQL_ERROR ) ) {
            $total = count( $EZSQL_ERROR );
            for ( $index = $ez_count; $index < $total; ++$index ) {
                if ( ! is_array( $EZSQL_ERROR[ $index ] ) ) {
                    continue;
                }
                foreach ( [ 'query', 'error_str' ] as $key ) {
                    if ( isset( $EZSQL_ERROR[ $index ][ $key ] ) ) {
                        $EZSQL_ERROR[ $index ][ $key ] = $marker; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- redacts one core diagnostic row in place; the global itself is never replaced.
                    }
                }
            }
        }
        if ( $failed ) {
            $wpdb->last_query = $marker;
            $wpdb->last_error = $marker;
        }
        $wpdb->func_call = '';
        if ( is_array( $wpdb->queries ?? null ) ) {
            array_splice( $wpdb->queries, $queries_count );
        }
    }

    /**
     * HG-4: drop the columns the engine computes itself. `SHOW COLUMNS` reports
     * GENERATED in `Extra` for a generated column (cpms_slot_holds.active_hold,
     * migration 0033); an INSERT naming one is refused, so a dump that still
     * carries such a column loads its storable columns only. Values are keyed by
     * column name, so removing a column leaves the remaining tuples aligned.
     *
     * @param list<string> $columns
     * @return list<string>
     */
    private function insertable_columns( string $table, array $columns ): array {
        $rows      = $this->db->fetch_all_strict( 'SHOW COLUMNS FROM %i', [ $this->db->table( $this->short_name( $table ) ) ] );
        $generated = [];
        foreach ( $rows as $row ) {
            $folded = array_change_key_case( $row, CASE_LOWER );
            if ( str_contains( strtoupper( (string) ( $folded['extra'] ?? '' ) ), 'GENERATED' ) ) {
                $generated[] = (string) ( $folded['field'] ?? '' );
            }
        }
        if ( [] === $generated ) {
            return $columns;
        }

        return array_values( array_filter( $columns, static fn ( string $column ): bool => ! in_array( $column, $generated, true ) ) );
    }

    /**
     * @param list<array<string, string|null>> $rows
     * @param RestoreUserIdMap|null            $map با نقشه، هر تکه پیش از INSERT بازنگاشت می‌شود؛
     *                                          ارجاع به مدیرِ SKIPPED همین‌جا رد می‌شود.
     * @param int $dropped شمارندهٔ ردیف‌های rate-limit حذف‌شده.
     * @return int تعداد ردیف‌های درج‌شده
     */
    private function insert_batch(
        string $table,
        array $columns,
        array $rows,
        ?RestoreUserIdMap $map = null,
        int &$dropped = 0
    ): int {
        $columns  = $this->insertable_columns( $table, $columns );
        $short    = null === $map ? '' : $this->short_name( $table );
        $inserted = 0;
        foreach ( array_chunk( $rows, self::CHUNK_ROWS ) as $chunk ) {
            if ( null !== $map ) {
                $kept = [];
                foreach ( $chunk as $row ) {
                    // Rate state is not data: a bucket that may name a WP user is dropped inside this transaction.
                    $key = (string) ( $row['window_key'] ?? '' );
                    if ( self::RATE_LIMIT_SHORT === $short && ! self::rate_key_is_restorable( $key ) ) {
                        ++$dropped;
                        continue;
                    }
                    $mapped = $map->remap_row( $short, $row );
                    if ( null !== $mapped ) {
                        $kept[] = $mapped;
                    }
                }
                $chunk = $kept;
            }
            if ( [] === $chunk ) {
                continue;
            }
            $values       = [];
            $placeholders = [];
            foreach ( $chunk as $row ) {
                $tuple = [];
                foreach ( $columns as $column ) {
                    if ( null === $row[ $column ] ) {
                        $tuple[] = 'NULL'; // Literal NULL; every value stays a %s placeholder.
                        continue;
                    }
                    $tuple[]  = '%s';
                    $values[] = $row[ $column ];
                }
                $placeholders[] = '(' . implode( ',', $tuple ) . ')';
            }
            $sql    = 'INSERT INTO %i (' . implode( ',', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES ' . implode( ',', $placeholders );
            $params = array_merge( [ $this->db->table( $this->short_name( $table ) ) ], $columns, $values );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built above from %i identifiers and %s values only.
            if ( ! $this->db->query( $sql, $params ) ) {
                throw BackupException::of( 'RESTORE_LOAD_FAILED', 'A restore INSERT was refused.' );
            }
            $inserted += count( $chunk );
        }

        return $inserted;
    }

    /** بستنِ همهٔ bindingها با حفظ account و hash (`patient-identity-login-design.md:65-66,79`). */
    private function close_bindings(): int {
        return $this->db->execute(
            'UPDATE %i SET state = %s, live_key = NULL WHERE kind = %s',
            [ $this->db->table( 'patient_logins' ), 'closed', 'binding' ]
        );
    }

    /**
     * @param list<string>                $dump_tables
     * @param array<string, list<string>> $tables ستون‌های dump هر جدول
     * @param RestoreUserIdMap|null       $map با نقشه، به‌جای «هیچ ردیفی» allowlist هدفِ آماده
     *                                    (RestorePreparedTarget) اعمال می‌شود و users/usermeta هم
     *                                    باید InnoDB باشند.
     * @return list<string> ترتیب بارگذاری (والد قبل از فرزند)
     */
    private function assert_target_ready( array $dump_tables, string $source_version, array $tables, ?string $expected_version = null, ?RestoreUserIdMap $map = null ): array {
        if ( '' === $source_version || [] === $dump_tables ) {
            throw BackupException::of( 'RESTORE_SCHEMA_MISMATCH', 'The dump declares no usable DB schema version or tables.' );
        }
        $target = $this->target_tables();
        if ( $source_version !== $this->ledger_version( $target ) ) {
            throw BackupException::of( 'RESTORE_SCHEMA_MISMATCH', 'The backup and target DB migration versions differ.' );
        }
        // Proven after the whole target census, so no refusal depends on the caller.
        if ( null !== $expected_version && $expected_version !== $source_version ) {
            throw BackupException::of( 'RESTORE_SCHEMA_MISMATCH', 'The dump ledger does not match the expected backup schema version.' );
        }
        // The dump escapes with backslashes; a server ignoring them stores other bytes.
        if ( str_contains( strtoupper( (string) $this->db->fetchValue( 'SELECT @@SESSION.sql_mode' ) ), 'NO_BACKSLASH_ESCAPES' ) ) {
            throw BackupException::of( 'RESTORE_SQL_MODE_UNSUPPORTED', 'NO_BACKSLASH_ESCAPES cannot restore this dump.' );
        }

        $loadable = [];
        foreach ( $dump_tables as $table ) {
            if ( $this->skipped( $table ) ) {
                continue;
            }
            if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) || ! in_array( $table, $target, true ) ) {
                throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'A dumped table is unsupported or missing in the target install.' );
            }
            $loadable[] = $table;
        }
        foreach ( $target as $table ) {
            if ( ! $this->skipped( $table ) && ! in_array( $table, $dump_tables, true ) ) {
                throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'A target table is missing from the dump.' );
            }
        }
        foreach ( $tables as $table => $columns ) {
            $known = $this->target_columns( $table );
            foreach ( $columns as $column ) {
                if ( ! in_array( $column, $known, true ) ) {
                    throw BackupException::of( 'RESTORE_COLUMN_MISMATCH', 'A dumped column does not exist in the target schema.' );
                }
            }
        }
        if ( null !== $map ) {
            // A prepared target may still hold the install-time seed rows (PR #60 allowlist).
            ( new RestorePreparedTarget( $this->db ) )->assert_prepared();
        } else {
            foreach ( $loadable as $table ) {
                if ( [] !== $this->db->fetch_all_strict( 'SELECT 1 FROM %i LIMIT 1', [ $this->db->table( $this->short_name( $table ) ) ] ) ) {
                    throw BackupException::of( 'RESTORE_TARGET_NOT_EMPTY', 'Restore requires a prepared empty target.' );
                }
            }
        }

        $this->assert_engines_transactional( $loadable, null !== $map );

        return $this->foreign_key_order( $loadable );
    }

    /**
     * هر جدولی که load() در آن می‌نویسد باید InnoDB باشد؛ در غیر این صورت rollback
     * ناقص می‌شود و «صفر ردیف» دروغ است (nontransactional-tables).
     *
     * @param list<string> $loadable
     * @param bool         $with_wp_tables users/usermeta هم نوشته می‌شوند (مسیر نقشه).
     */
    private function assert_engines_transactional( array $loadable, bool $with_wp_tables = false ): void {
        $tables   = $loadable;
        $tables[] = $this->db->table( 'patient_logins' );
        if ( $with_wp_tables ) {
            $tables[] = $this->db->wpdb()->users;
            $tables[] = $this->db->wpdb()->usermeta;
        }
        $rows = $this->db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode( ',', array_fill( 0, count( $tables ), '%s' ) ) . ')',
            $tables
        );
        $this->verify_engines( $tables, $rows );
    }

    /**
     * غایب = Refuse؛ هر موتور جز InnoDB (بی‌توجه به بزرگی/کوچکی حروف) = Refuse.
     *
     * @param list<string>               $tables
     * @param list<array<string, mixed>> $rows
     */
    private function verify_engines( array $tables, array $rows ): void {
        $engines = [];
        foreach ( $rows as $row ) {
            // Fold the row's own keys: a server may answer TABLE_NAME/ENGINE whatever the alias case.
            $folded = array_change_key_case( $row, CASE_LOWER );
            $engines[ strtolower( (string) ( $folded['table_name'] ?? '' ) ) ] = $folded['engine'] ?? null;
        }
        foreach ( $tables as $table ) {
            $key = strtolower( $table );
            if ( ! array_key_exists( $key, $engines ) ) {
                throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'A table the load writes is missing from the target schema.' );
            }
            if ( ! is_string( $engines[ $key ] ) || 0 !== strcasecmp( $engines[ $key ], 'InnoDB' ) ) {
                throw BackupException::of( 'RESTORE_ENGINE_UNSUPPORTED', 'Only InnoDB targets can be restored atomically.' );
            }
        }
    }

    /** @return list<string> ستون‌های واقعی یک جدول هدف. */
    private function target_columns( string $table ): array {
        $rows    = $this->db->fetch_all_strict(
            'SELECT COLUMN_NAME AS column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s',
            [ $table ]
        );
        $columns = [];
        foreach ( $rows as $row ) {
            $columns[] = (string) $row['column_name'];
        }

        return $columns;
    }

    /**
     * @return list<string> نام کامل جدول‌های CPMS در هدف (شامل ledger)
     */
    private function target_tables(): array {
        $rows   = $this->db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $this->db->esc_like( $this->db->table( '' ) ) . '%' ]
        );
        $tables = [];
        foreach ( $rows as $row ) {
            $name = (string) $row['table_name'];
            if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', $name ) || null === $this->short_or_null( $name ) ) {
                throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'Unsupported target table name.' );
            }
            $tables[] = $name;
        }
        sort( $tables );

        return $tables;
    }

    /**
     * @param list<string> $target
     */
    private function ledger_version( array $target ): string {
        $ledger = $this->db->table( 'schema_migrations' );
        if ( ! in_array( $ledger, $target, true ) ) {
            throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'The target has no migration ledger.' );
        }
        $row = $this->db->fetch_all_strict( 'SELECT MAX(version) AS version FROM %i', [ $ledger ] )[0] ?? null;

        return is_array( $row ) && is_string( $row['version'] ?? null ) ? (string) $row['version'] : '';
    }

    /** @param array{table: string, columns: list<string>, rows: list<array<string, string|null>>} $batch */
    private function max_version( string $source, array $batch ): string {
        if ( ! in_array( 'version', $batch['columns'], true ) ) {
            return $source;
        }
        foreach ( $batch['rows'] as $row ) {
            $version = (string) ( $row['version'] ?? '' );
            if ( '' !== $version && strcmp( $version, $source ) > 0 ) {
                $source = $version;
            }
        }

        return $source;
    }

    /**
     * ترتیب توپولوژیکِ قطعی از گراف FK؛ cycleِ بین‌جدولی = Refuse.
     * @param list<string> $loadable
     * @return list<string>
     */
    private function foreign_key_order( array $loadable ): array {
        $rows  = $this->db->fetch_all_strict(
            'SELECT TABLE_NAME AS child, REFERENCED_TABLE_NAME AS parent FROM information_schema.KEY_COLUMN_USAGE'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL'
        );
        $edges = [];
        foreach ( $rows as $row ) {
            $child  = (string) $row['child'];
            $parent = (string) $row['parent'];
            if ( $child !== $parent && in_array( $child, $loadable, true ) && in_array( $parent, $loadable, true ) ) {
                $edges[] = [ $child, $parent ];
            }
        }

        $order    = [];
        $resolved = [];
        $pending  = $loadable;
        sort( $pending );
        while ( [] !== $pending ) {
            $progress = false;
            foreach ( $pending as $index => $table ) {
                foreach ( $edges as $edge ) {
                    if ( $edge[0] === $table && ! isset( $resolved[ $edge[1] ] ) ) {
                        continue 2;
                    }
                }
                $order[]            = $table;
                $resolved[ $table ] = true;
                unset( $pending[ $index ] );
                $progress = true;
            }
            if ( ! $progress ) {
                throw BackupException::of( 'RESTORE_FK_ORDER_UNRESOLVED', 'The target foreign-key graph has a cycle.' );
            }
        }

        return $order;
    }

    /** نام کوتاه `cpms_x` (ورودی `CpmsDb::table()`)، یا null بیرون از پیشوند. */
    private function short_or_null( string $table ): ?string {
        $prefix = $this->db->table( '' );

        return str_starts_with( $table, $prefix ) ? substr( $table, strlen( $prefix ) ) : null;
    }

    private function short_name( string $table ): string {
        $short = $this->short_or_null( $table );
        if ( null === $short ) {
            throw BackupException::of( 'RESTORE_TARGET_NOT_PREPARED', 'A table name is outside the CPMS prefix.' );
        }

        return $short;
    }

    private function skipped( string $table ): bool {
        return in_array( $this->short_or_null( $table ), self::SKIP_TABLES, true );
    }
}
