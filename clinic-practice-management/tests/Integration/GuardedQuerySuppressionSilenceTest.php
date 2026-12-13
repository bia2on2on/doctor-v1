<?php
/**
 * D6 — first activation prints nothing, while the national-ID guard keeps
 * reporting the failures the caller did NOT silence.
 *
 * The line is written by error_log() from CpmsDb::log_redacted_nid_failure().
 * wpdb::print_error() appends to $EZSQL_ERROR after wpdb's own suppressed-output
 * return, so a caller-suppressed failure used to reach the guard's report too.
 * The guard now keeps the caller's own suppression state and publishes nothing
 * for such a call. Each case below reaches the guard (a bound national ID is in
 * the query) and fails in MySQL for real, so the pair proves the difference.
 */
declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Db\CpmsDb;
use WP_UnitTestCase;
use wpdb;

final class GuardedQuerySuppressionSilenceTest extends WP_UnitTestCase
{
    /** Checksum-valid ten-digit NID (same fixture value as the existing NID suite). */
    private const NID = '0499370899';

    private wpdb $wpdb;

    private CpmsDb $db;

    private string $log_path = '';

    private string $previous_log = '';

    private bool $previous_suppress = false;

    private bool $previous_show = false;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        $this->db   = App::db();
        $this->wpdb = $this->db->wpdb();

        $this->previous_log = (string) ini_get('error_log');
        $path               = (string) tempnam(sys_get_temp_dir(), 'cpms-d6-log-');
        self::assertNotSame('', $path);
        $this->log_path = $path;
        ini_set('error_log', $this->log_path);

        $this->previous_suppress = (bool) $this->wpdb->suppress_errors;
        $this->previous_show     = (bool) $this->wpdb->show_errors;
        $this->wpdb->suppress_errors(false);
        $this->wpdb->show_errors(false);
    }

    protected function tearDown(): void
    {
        $this->wpdb->suppress_errors($this->previous_suppress);
        $this->wpdb->show_errors($this->previous_show);
        ini_set('error_log', $this->previous_log);
        @unlink($this->log_path);
        parent::tearDown();
    }

    /**
     * A caller that suppressed wpdb errors on purpose — the operational log
     * during first activation, before its table exists — gets no diagnostic line,
     * even though the failed statement carries a national ID.
     */
    public function testCallerSuppressedFailureIsSilent(): void
    {
        $this->wpdb->suppress_errors(true);
        try {
            $this->db->query($this->failingSql(), [self::NID]);
            $log = (string) @file_get_contents($this->log_path);
        } finally {
            $this->wpdb->suppress_errors(false);
        }

        self::assertStringNotContainsString('[cpms-nid-db]', $log, 'a caller-silenced failure publishes nothing');
    }

    /**
     * The same failure WITHOUT caller suppression is reported once, and the value
     * stays redacted — the guard is not muted for everybody.
     */
    public function testUnsuppressedFailureIsStillReported(): void
    {
        $this->db->query($this->failingSql(), [self::NID]);
        $log = (string) @file_get_contents($this->log_path);

        self::assertStringContainsString('[cpms-nid-db] failed guarded query', $log, 'the guard still reports real failures');
        self::assertStringNotContainsString(self::NID, $log, 'the value stays redacted');
    }

    /** The suppression state the caller had survives the call either way. */
    public function testCallerSuppressionStateIsRestored(): void
    {
        $this->wpdb->suppress_errors(true);
        try {
            $this->db->query($this->failingSql(), [self::NID]);

            self::assertTrue(
                (bool) $this->wpdb->suppress_errors,
                'the guard does not turn the caller suppression off'
            );
        } finally {
            $this->wpdb->suppress_errors(false);
        }
    }

    /**
     * A statement MySQL rejects (absent column) with the NID bound as a value, so
     * the call genuinely enters the national-ID guard and genuinely fails.
     */
    private function failingSql(): string
    {
        return 'SELECT id FROM ' . $this->db->table('cpms_patients')
            . ' WHERE cpms_d6_no_such_column = 1 AND national_id = %s LIMIT 1';
    }
}
