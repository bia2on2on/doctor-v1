<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Jobs\JobPayloadInvalidException;
use ClinicCore\Application\Jobs\JobsDispatcher;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_UnitTestCase;

/**
 * TP-13 — Queue: enqueue/claim/complete/fail/retry + Idempotency Dispatcher.
 */
final class JobQueueTest extends WP_UnitTestCase
{
    private \ClinicCore\Infrastructure\Queue\JobQueue $queue;

    /** @var list<int> Job ids created by this class, tracked at enqueue time. */
    private static array $ownJobIds = [];

    /** Every job type this class enqueues (grep `enqueue('` in this file). */
    private const OWN_JOB_TYPES = [
        'test.job', 'test.later', 'test.flaky', 'test.low', 'test.high', 'test.stale',
        'test.count', 'test.doomed', 'test.lostlock', 'test.ownerfail', 'test.finalfail',
        'test.nid_retryable', 'test.nid_retryable_valid', 'test.nid_terminal', 'test.nid_terminal_valid',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        $this->queue = App::jobs();
        // FIX-SCOPE-2 item 4 — isolate only this class's own rows. Foreign
        // committed rows (activation worker seed jobs, fork-child side
        // effects) are their owners' cleanup duty; the former broad
        // `status IN ("queued", "processing")` purge deleted them inside
        // this transaction (rolled back at tearDown) and hid their leaks.
        // The precondition now fails loudly instead of purging.
        $this->deleteOwnJobRows();
        $this->assertNoForeignClaimableJobs();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            // Post-rollback (autocommit): rows this class committed outside
            // its transaction (e.g. after a migration DDL implicit commit in
            // setUp) are removed here so later classes never claim them.
            $this->deleteOwnJobRows();
        }
    }

    public function testEnqueueClaimComplete(): void
    {
        $jobId = $this->enqueueJob('test.job', ['x' => 1]);
        $job = $this->queue->claim('worker-test');
        $this->assertNotNull($job);
        $this->assertSame((string) $jobId, (string) $job['id']);
        $this->queue->complete((int) $job['id']);

        $status = $this->dbStatus((int) $job['id']);
        $this->assertSame('success', $status);
    }

    public function testFutureJobNotClaimed(): void
    {
        $this->enqueueJob('test.later', [], (new \DateTimeImmutable('+1 hour', new \DateTimeZone('UTC'))));
        $this->assertNull($this->queue->claim('worker-test'));
    }

    public function testFailRetriesWithBackoffThenFails(): void
    {
        $jobId = $this->enqueueJob('test.flaky', [], null, 5, 2); // max 2 attempts

        $job = $this->queue->claim('w');
        $this->queue->fail((int) $job['id'], 'boom-1');
        $this->assertSame('queued', $this->dbStatus((int) $job['id']), 'آزمون اول → retry');

        // جاب را قابل Claim مجدد کن (بازگشت run_after)
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_jobs SET run_after = %s WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            '2020-01-01 00:00:00.000',
            $jobId
        ));

        $job2 = $this->queue->claim('w');
        $this->assertNotNull($job2);
        $this->queue->fail((int) $job2['id'], 'boom-2');
        $this->assertSame('failed', $this->dbStatus((int) $job2['id']), 'آزمون دوم → failed نهایی');
    }

    public function testPriorityOrdering(): void
    {
        $this->enqueueJob('test.low', [], null, 1);
        $this->enqueueJob('test.high', [], null, 9);

        $first = $this->queue->claim('w');
        $this->assertSame('test.high', $first['type']);
    }

    public function testReleaseStaleLocks(): void
    {
        global $wpdb;
        $jobId = $this->enqueueJob('test.stale');
        $job = $this->queue->claim('dead-worker');
        $this->assertNotNull($job);

        // لاک را منقضی نشان بده (شبیه‌سازی Worker مرده)
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_jobs SET lock_expires_at = %s WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            '2020-01-01 00:00:00.000',
            $jobId
        ));

        $this->queue->releaseStaleLocks();
        $this->assertSame('queued', $this->dbStatus((int) $job['id']));

        // دوباره قابل Claim
        $again = $this->queue->claim('new-worker');
        $this->assertNotNull($again);
    }

    public function testDispatcherProcessesAndStopsWhenEmpty(): void
    {
        // زیرساختِ عمومیِ تست: `test.count` یک نوعِ **مصنوعی** است و عمداً در
        // `JobScopeRegistry` محصول ثبت نشده. از Slice 1B.1 به بعد enforcementِ
        // T/S/W **پیش‌فرض** است، پس opt-out باید صریح باشد (آرگومانِ سوم).
        // این تنها مصرف‌کنندهٔ مجازِ حالتِ سهل‌گیر است؛ production هرگز از آن
        // استفاده نمی‌کند.
        $dispatcher = new JobsDispatcher($this->queue, App::op(), true);
        $calls = 0;
        $dispatcher->register('test.count', static function (array $payload) use (&$calls): void {
            $calls += (int) ($payload['n'] ?? 1);
        });

        $this->enqueueJob('test.count', ['n' => 2]);
        $this->enqueueJob('test.count', ['n' => 3]);

        $processed = $dispatcher->tick(10);
        $this->assertSame(2, $processed);
        $this->assertSame(5, $calls);

        // tick دوم: Job باقی‌مانده نیست (Idempotency چرخه)
        $this->assertSame(0, $dispatcher->tick(10));
        $this->assertSame(5, $calls, 'تکرار tick نباید دوباره اجرا کند');
    }

    /**
     * FR-5.5 — جاب‌های تکرارشونده: بعد از اجرا (complete) دوباره
     * زمان‌بندی می‌شوند و بدون نسخه Queued دوباره ثبت نمی‌شوند (Idempotent).
     */
    public function testRecurringJobsAreRescheduledIdempotently(): void
    {
        // R4 (1.0): `visits.no_show` is no longer scheduled, so the recurring-lane
        // contract is exercised with a lane that is still scheduled (`notif.dispatch`).
        App::scheduleRecurringJobs();
        $queuedCount = static fn (): int => (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_jobs') . ' WHERE type = %s AND status = %s',
            ['notif.dispatch', \ClinicCore\Infrastructure\Queue\JobQueue::QUEUED]
        );
        $this->assertSame(1, $queuedCount());
        $this->assertSame(
            0,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table('cpms_jobs') . ' WHERE type = %s',
                ['visits.no_show']
            ),
            'R4: the retired no-show sweep must not be scheduled at all'
        );

        // دوباره صدا زدن → هیچ نسخه جدیدی (dedup)
        App::scheduleRecurringJobs();
        $this->assertSame(1, $queuedCount());

        // اجرای tick واقعی → جاب پردازش شد → صفِ همان lane خالی
        $processed = App::dispatcher()->tick(20);
        $this->assertGreaterThanOrEqual(1, $processed);
        $this->assertSame(0, $queuedCount());

        // زمان‌بندی دوباره (مثل cpms_jobs_tick بعدی) → باز در صف
        App::scheduleRecurringJobs();
        $this->assertSame(1, $queuedCount());
    }

    /**
     * Regression (Pilot Gate / J-4): مسیر CLI (`bin/cpms jobs tick`) و WP-Cron
     * باید یکسان باشند — هر Tick جاب‌های دوره‌ای را (Idempotent) دوباره
     * زمان‌بندی «و در همان Tick اجرا» کند. قبلاً bin/cpms فقط dispatcher()
     * را صدا می‌زد → در استقرار system-cron جاب‌های دوره‌ای بعد از اولین
     * اجرا برای همیشه متوقف می‌شدند (FR-5.5).
     */
    public function testRunTickReschedulesAndProcessesRecurringJobs(): void
    {
        // R4 (1.0): the recurring exemplar is a lane that is still scheduled.
        $successCount = static fn (): int => (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_jobs') . ' WHERE type = %s AND status = %s',
            ['notif.dispatch', \ClinicCore\Infrastructure\Queue\JobQueue::SUCCESS]
        );

        // خالی کردن صف (Tick قبل از تست — بدون re-schedule)
        App::dispatcher()->tick(50);
        $before = $successCount();
        $this->assertSame(
            0,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table('cpms_jobs') . ' WHERE status = %s',
                [\ClinicCore\Infrastructure\Queue\JobQueue::QUEUED]
            ),
            'پیش‌شرط: صف باید خالی باشد'
        );

        // runTick = مسیر مشترک WP-Cron و CLI: re-enqueue + اجرا در همان چرخه
        $processed = App::runTick(50);
        $this->assertGreaterThanOrEqual(1, $processed, 'runTick باید جاب‌های دوره‌ای re-enqueue شده را اجرا کند');
        $this->assertSame(
            $before + 1,
            $successCount(),
            'جاب دوره‌ای باید در همان runTick دوباره زمان‌بندی و اجرا شود (R4: lane فعال)'
        );

        // چرخه دوم هم باید دوباره اجرا کند (پیوستگی زمان‌بندی دوره‌ای)
        $this->assertGreaterThanOrEqual(1, App::runTick(50));
        $this->assertSame($before + 2, $successCount());
    }

    public function testFailedJobAlertsOpLog(): void
    {
        $jobId = $this->enqueueJob('test.doomed', [], null, 5, 1);
        $job = $this->queue->claim('w');
        $this->queue->fail((int) $job['id'], 'final-error');

        global $wpdb;
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_operational_logs WHERE message = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'JOB_FAILED_FINAL'
            )
        );
        $this->assertSame(1, (int) $found);
    }

    public function testFailWithLostLockDoesNotTouchJob(): void
    {
        // F1-6 — Worker کهنه بعد از چرخش قفل حق تغییر سرنوشت Job را ندارد
        $jobId = $this->enqueueJob('test.lostlock', [], null, 5, 3);
        $job = $this->queue->claim('w1');
        $this->assertNotNull($job);

        global $wpdb;
        // شبیه‌سازی چرخش قفل: Worker دیگری (w2) بعد از انقضای لاک Claim کرده است
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_jobs SET locked_by = %s WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            'w2',
            $jobId
        ));

        $this->queue->fail((int) $job['id'], 'zombie-fail', 'w1');

        $this->assertSame('processing', $this->dbStatus($jobId), 'Status نباید عوض شود');
        $row = $this->dbRow($jobId);
        $this->assertSame('w2', (string) $row['locked_by'], 'قفل باید دست Worker جدید بماند');
        $this->assertNull($row['last_error'], 'last_error نباید نوشته شود');
        $this->assertSame('1', (string) $row['attempts'], 'attempts نباید دست بخورد');
    }

    public function testFailWithOwnerWorkerSchedulesRetry(): void
    {
        $jobId = $this->enqueueJob('test.ownerfail', [], null, 5, 3);
        $job = $this->queue->claim('w1');
        $this->assertNotNull($job);

        $this->queue->fail($jobId, 'boom', 'w1');

        $this->assertSame('queued', $this->dbStatus($jobId));
        $row = $this->dbRow($jobId);
        $this->assertNull($row['locked_by']);
        $this->assertSame('boom', (string) $row['last_error']);
        $this->assertGreaterThan(
            gmdate('Y-m-d H:i:s'),
            substr((string) $row['run_after'], 0, 19),
            'run_after باید آینده باشد (Backoff)'
        );
    }

    public function testFailFinalWithOwnerWorkerMarksFailed(): void
    {
        $jobId = $this->enqueueJob('test.finalfail', [], null, 5, 1);
        $job = $this->queue->claim('w1');
        $this->assertNotNull($job);

        $this->queue->fail($jobId, 'fatal', 'w1');

        $this->assertSame('failed', $this->dbStatus($jobId));
        $row = $this->dbRow($jobId);
        $this->assertNotNull($row['completed_at']);
        $this->assertNull($row['locked_by']);
    }

    /**
     * @return array<string, mixed>
     */
    private function dbRow(int $jobId): array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . $wpdb->prefix . 'cpms_jobs WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $jobId
            ),
            ARRAY_A
        );
        $this->assertNotNull($row, 'Job باید وجود داشته باشد');

        return $row;
    }

    private function dbStatus(int $jobId): string
    {
        global $wpdb;

        return (string) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT status FROM ' . $wpdb->prefix . 'cpms_jobs WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $jobId
            )
        );
    }

    /** JobsDispatcher:120 masks before JobQueue::fail() stores `last_error`. */
    public function testDispatcherRetryableFailureMasksNidInPersistedLastError(): void
    {
        $nid = '0499999999';
        self::assertSame('[nid-redacted]', NationalIdValidator::redact_digits($nid), 'precondition: the fixture NID is exactly 10 ASCII digits, so redact_digits() masks it');
        $this->assertNoForeignClaimableJobs();
        $dispatcher = new JobsDispatcher($this->queue, App::op(), true);
        $dispatcher->register('test.nid_retryable', static function (array $payload) use ($nid): void {
            throw new \RuntimeException('اعتبارسنجی ناموفق؛ کد ملی ' . $nid . ' رد شد');
        });

        $jobId = $this->enqueueJob('test.nid_retryable', [], null, 99, 3);
        $dispatcher->tick(1);

        $row = $this->dbRow($jobId);
        self::assertArrayHasKey('last_error', $row, 'the durable row must expose last_error');
        self::assertNotNull($row['last_error'], 'the retryable failure must persist last_error');
        $stored = (string) $row['last_error'];

        self::assertStringNotContainsString($nid, $stored);
        self::assertStringContainsString('[nid-redacted]', $stored);
        self::assertStringContainsString('اعتبارسنجی ناموفق', $stored);
        self::assertStringContainsString('رد شد', $stored);
        self::assertSame('queued', (string) $row['status']);
    }

    /** Same masking with a checksum-valid NID, not just a 10-digit string. */
    public function testDispatcherRetryableFailureMasksChecksumValidNidInPersistedLastError(): void
    {
        $nid = PatientTwoProofTestHelper::next_valid_national_id();
        self::assertTrue(NationalIdValidator::isValid($nid), 'precondition: the helper returns a checksum-valid NID');
        $this->assertNoForeignClaimableJobs();
        $dispatcher = new JobsDispatcher($this->queue, App::op(), true);
        $dispatcher->register('test.nid_retryable_valid', static function (array $payload) use ($nid): void {
            throw new \RuntimeException('اعتبارسنجی ناموفق؛ کد ملی ' . $nid . ' رد شد');
        });

        $jobId = $this->enqueueJob('test.nid_retryable_valid', [], null, 99, 3);
        $dispatcher->tick(1);

        $row = $this->dbRow($jobId);
        self::assertArrayHasKey('last_error', $row, 'the durable row must expose last_error');
        self::assertNotNull($row['last_error'], 'the retryable failure must persist last_error');
        $stored = (string) $row['last_error'];

        self::assertStringNotContainsString($nid, $stored);
        self::assertStringContainsString('[nid-redacted]', $stored);
        self::assertStringContainsString('اعتبارسنجی ناموفق', $stored);
        self::assertStringContainsString('رد شد', $stored);
        self::assertSame('queued', (string) $row['status']);
    }

    /** The same stored-column contract on the terminal path, :115. */
    public function testDispatcherTerminalFailureMasksNidInPersistedLastError(): void
    {
        $nid = '0498888888';
        self::assertSame('[nid-redacted]', NationalIdValidator::redact_digits($nid), 'precondition: the fixture NID is exactly 10 ASCII digits, so redact_digits() masks it');
        $this->assertNoForeignClaimableJobs();
        $dispatcher = new JobsDispatcher($this->queue, App::op(), true);
        $dispatcher->register('test.nid_terminal', static function (array $payload) use ($nid): void {
            throw new JobPayloadInvalidException('JOB_PAYLOAD_INVALID', 'payload نامعتبر برای کد ملی ' . $nid . ' است', ['nid' => $nid]);
        });

        $jobId = $this->enqueueJob('test.nid_terminal', [], null, 99, 3);
        $dispatcher->tick(1);

        $row = $this->dbRow($jobId);
        self::assertArrayHasKey('last_error', $row, 'the durable row must expose last_error');
        self::assertNotNull($row['last_error'], 'the terminal failure must persist last_error');
        $stored = (string) $row['last_error'];

        self::assertStringNotContainsString($nid, $stored);
        self::assertStringContainsString('[nid-redacted]', $stored);
        self::assertStringContainsString('payload نامعتبر', $stored);
        self::assertStringContainsString('است', $stored);
        self::assertSame('failed', (string) $row['status']);
        self::assertSame('1', (string) $row['attempts']);
    }

    /** Terminal path with a checksum-valid NID. */
    public function testDispatcherTerminalFailureMasksChecksumValidNidInPersistedLastError(): void
    {
        $nid = PatientTwoProofTestHelper::next_valid_national_id();
        self::assertTrue(NationalIdValidator::isValid($nid), 'precondition: the helper returns a checksum-valid NID');
        $this->assertNoForeignClaimableJobs();
        $dispatcher = new JobsDispatcher($this->queue, App::op(), true);
        $dispatcher->register('test.nid_terminal_valid', static function (array $payload) use ($nid): void {
            throw new JobPayloadInvalidException('JOB_PAYLOAD_INVALID', 'payload نامعتبر برای کد ملی ' . $nid . ' است', ['nid' => $nid]);
        });

        $jobId = $this->enqueueJob('test.nid_terminal_valid', [], null, 99, 3);
        $dispatcher->tick(1);

        $row = $this->dbRow($jobId);
        self::assertArrayHasKey('last_error', $row, 'the durable row must expose last_error');
        self::assertNotNull($row['last_error'], 'the terminal failure must persist last_error');
        $stored = (string) $row['last_error'];

        self::assertStringNotContainsString($nid, $stored);
        self::assertStringContainsString('[nid-redacted]', $stored);
        self::assertStringContainsString('payload نامعتبر', $stored);
        self::assertStringContainsString('است', $stored);
        self::assertSame('failed', (string) $row['status']);
        self::assertSame('1', (string) $row['attempts']);
    }

    /**
     * Enqueue through the queue and remember the new job id, so cleanup
     * deletes only rows this class created (FIX-REVIEW-3 item 4) —
     * never by job type, which could hide another owner's leaked rows.
     */
    private function enqueueJob(string $type, array $payload = [], ?\DateTimeImmutable $runAfter = null, int $priority = 5, int $maxAttempts = 3): int
    {
        $id = $this->queue->enqueue($type, $payload, $runAfter, $priority, $maxAttempts);
        self::$ownJobIds[] = $id;

        return $id;
    }

    /**
     * Delete ONLY the job rows this class created (ids tracked at
     * enqueue time, all statuses). Used in setUp (hide own committed
     * leftovers from a DDL-broken transaction) and in tearDown after
     * the rollback (remove own rows committed outside the transaction
     * so no later class can claim them).
     */
    private function deleteOwnJobRows(): void
    {
        if (self::$ownJobIds === []) {
            return;
        }

        global $wpdb;

        $placeholders = implode(',', array_fill(0, count(self::$ownJobIds), '%d'));
        $wpdb->query(
            $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'DELETE FROM ' . $wpdb->prefix . 'cpms_jobs WHERE id IN (' . $placeholders . ')',
                ...self::$ownJobIds
            )
        );
        self::$ownJobIds = [];
    }

    /**
     * claim()/tick() take the highest-priority due queued row of ANY type
     * (ORDER BY priority DESC, id ASC, JobQueue.php:87-89), so a foreign
     * committed leftover would be claimed instead of this fixture's job.
     * Foreign rows are their owners' cleanup duty (post-rollback deletes,
     * like AppActivationDatabaseGateTest); this precondition fails loudly
     * instead of purging them (FIX-SCOPE-2 item 4). The scope is claim()'s
     * own predicate (JobQueue.php:86) minus this class's own types.
     */
    private function assertNoForeignClaimableJobs(): void
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count(self::OWN_JOB_TYPES), '%s'));
        $foreign = (int) $wpdb->get_var(
            $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_jobs WHERE status = %s AND run_after <= %s AND type NOT IN (' . $placeholders . ')',
                'queued',
                App::db()->nowUtcSql(),
                ...self::OWN_JOB_TYPES
            )
        );
        self::assertSame(0, $foreign, 'precondition: no earlier test left a claimable foreign job that claim()/tick(1) could take instead');
    }
}
