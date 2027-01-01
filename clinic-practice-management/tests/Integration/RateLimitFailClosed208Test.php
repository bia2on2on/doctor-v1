<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Security\LoginRateLimiter;
use WP_Error;
use WP_UnitTestCase;
use WP_User;

/**
 * CPMS-20261224-208 S1 — rate-limiter database failures.
 *
 * A real MySQL 1054 is injected through the WordPress `query` filter, so the
 * production limiter runs against the real table through the real driver; no
 * production object is replaced and no assertion is relaxed.
 */
final class RateLimitFailClosed208Test extends WP_UnitTestCase
{
    /** @var callable|null */
    private $fault = null;

    private bool $previous_suppression = false;

    private ?string $old_remote = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        $this->old_remote = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(2, 250);
    }

    protected function tearDown(): void
    {
        $this->restore_fault();
        if ($this->old_remote === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->old_remote;
        }
        parent::tearDown();
    }

    /** A failed counter INSERT is a counting failure: the attempt is denied. */
    public function testHitDeniesWhenCounterInsertFails(): void
    {
        $this->fail_rate_sql('INSERT');
        $result = App::rate()->hit('cpms208-insert:' . bin2hex(random_bytes(4)), 3, 3600);

        self::assertFalse($result['allowed'], 'a failed counter insert must deny the attempt');
        self::assertSame(0, $result['remaining']);

        $this->restore_fault();
        self::assertTrue(
            App::rate()->hit('cpms208-insert-witness:' . bin2hex(random_bytes(4)), 3, 3600)['allowed'],
            'a healthy counter insert still admits the first attempt'
        );
    }

    /** A failed counter SELECT is a reading failure: the attempt is denied. */
    public function testHitDeniesWhenCounterReadFails(): void
    {
        $this->fail_rate_sql('SELECT');
        $result = App::rate()->hit('cpms208-read:' . bin2hex(random_bytes(4)), 3, 3600);

        self::assertFalse($result['allowed'], 'a failed counter read must deny the attempt');
        self::assertSame(0, $result['remaining']);

        $this->restore_fault();
        self::assertTrue(
            App::rate()->hit('cpms208-read-witness:' . bin2hex(random_bytes(4)), 3, 3600)['allowed'],
            'a healthy counter read still admits the first attempt'
        );
    }

    /** peek() has no boolean channel; on a broken read its integer is a denial. */
    public function testPeekDeniesWhenCounterReadFails(): void
    {
        $key = 'cpms208-peek:' . bin2hex(random_bytes(4));
        self::assertSame(0, App::rate()->peek($key, LoginRateLimiter::WINDOW_SEC));

        $this->fail_rate_sql('SELECT');
        $peek = App::rate()->peek($key, LoginRateLimiter::WINDOW_SEC);
        self::assertGreaterThanOrEqual(
            LoginRateLimiter::MAX_PER_IP,
            $peek,
            'a failed read must make the bucket look full to its callers'
        );

        $this->restore_fault();
        self::assertSame(0, App::rate()->peek($key, LoginRateLimiter::WINDOW_SEC));
    }

    /**
     * The classes guard core wp-login.php through the shared authenticate
     * filter. A broken limiter table leaves core authentication untouched so
     * administrators keep access to WordPress; the healthy-table ceiling is
     * the positive witness in the same request.
     */
    public function testCoreWpLoginStaysAvailableWhenLimiterTableIsBroken(): void
    {
        $username = 'cpms208_admin_' . bin2hex(random_bytes(4));
        $password = 'cpms208-password';
        $user = self::factory()->user->create_and_get([
            'user_login' => $username,
            'user_pass' => $password,
            'role' => 'administrator',
        ]);
        self::assertInstanceOf(WP_User::class, $user);

        $this->fail_rate_sql('SELECT');
        $result = wp_authenticate($username, $password);

        self::assertInstanceOf(WP_User::class, $result, 'a broken limiter table must not lock administrators out of WordPress');
        self::assertSame($user->ID, $result->ID);

        $this->restore_fault();
        for ($i = 0; $i < LoginRateLimiter::MAX_PER_USERNAME; $i++) {
            wp_authenticate($username, 'wrong-' . $i);
        }
        $blocked = wp_authenticate($username, $password);
        self::assertInstanceOf(WP_Error::class, $blocked, 'a healthy table still throttles at the ceiling');
        self::assertSame('CLINIC_RATE_LIMITED', $blocked->get_error_code());
    }

    /** The unavailable signal carries safe Persian text and no SQL text. */
    public function testUnavailableSignalUsesSafePersianTextWithoutSql(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.208';
        $this->fail_rate_sql('SELECT');

        $caught = null;
        try {
            App::loginRateLimiter()->is_login_throttled('cpms208_target');
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        self::assertInstanceOf(\RuntimeException::class, $caught, 'a broken read needs an explicit unavailable signal');
        self::assertMatchesRegularExpression('/[\x{0600}-\x{06FF}]/u', $caught->getMessage());
        self::assertStringNotContainsString('cpms_208_fault_no_such_column', $caught->getMessage());
        self::assertStringNotContainsString('SELECT', $caught->getMessage());
        self::assertStringNotContainsString('Unknown column', $caught->getMessage());
    }

    /** Inject one real MySQL 1054 into an INSERT or a SELECT of cpms_rate_limits. */
    private function fail_rate_sql(string $verb): void
    {
        global $wpdb;
        self::assertNull($this->fault, 'one injected fault at a time');
        $name = $wpdb->prefix . 'cpms_rate_limits';
        $fault = static function ($query) use ($name, $verb) {
            $sql = (string) $query;
            if (preg_match('/\A\s*' . $verb . '\s+/i', $sql) === 1 && str_contains($sql, $name)) {
                return 'SELECT `cpms_208_fault_no_such_column` FROM ' . $name;
            }

            return $query;
        };
        $this->previous_suppression = (bool) $wpdb->suppress_errors(true);
        add_filter('query', $fault, 5);
        $this->fault = $fault;
    }

    private function restore_fault(): void
    {
        if ($this->fault === null) {
            return;
        }
        remove_filter('query', $this->fault, 5);
        $this->fault = null;
        global $wpdb;
        $wpdb->suppress_errors($this->previous_suppression);
        $wpdb->last_error = '';
    }
}
