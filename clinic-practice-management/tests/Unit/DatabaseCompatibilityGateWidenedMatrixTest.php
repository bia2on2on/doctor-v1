<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Infrastructure\Db\DatabaseCompatibilityGate;
use PHPUnit\Framework\TestCase;

/**
 * Widened database compatibility gate matrix (40 test methods covering 42 cells: 19 ACCEPT, 23 REFUSE).
 *
 * Includes distro suffix shapes (`+`, `~`, `:`, `-log`, and MariaDB ` from <distro>`).
 * Distro suffix shapes follow package conventions, not observed on a server by this PR.
 */
final class DatabaseCompatibilityGateWidenedMatrixTest extends TestCase
{
    private const MYSQL_COMMENT   = 'MySQL Community Server - GPL';
    private const MARIADB_COMMENT = 'mariadb.org binary distribution';

    private function assertAccepted(string $version, string $comment, string $expectedEngine): void
    {
        $res = DatabaseCompatibilityGate::check($version, $comment);
        $msg = sprintf(
            'version=%s comment=%s supported=%s engine=%s reason=%s',
            $version,
            $comment,
            $res['supported'] ? 'true' : 'false',
            $res['engine'],
            $res['reason']
        );
        self::assertTrue($res['supported'], $msg);
        self::assertSame($expectedEngine, $res['engine'], $msg);
    }

    private function assertRefused(string $version, string $comment): void
    {
        $res = DatabaseCompatibilityGate::check($version, $comment);
        $msg = sprintf(
            'version=%s comment=%s supported=%s engine=%s reason=%s',
            $version,
            $comment,
            $res['supported'] ? 'true' : 'false',
            $res['engine'],
            $res['reason']
        );
        self::assertFalse($res['supported'], $msg);
    }

    // --- ACCEPT (10 cells) ---

    public function test_accept_mysql_8_0_46(): void
    {
        $this->assertAccepted('8.0.46', self::MYSQL_COMMENT, DatabaseCompatibilityGate::ENGINE_MYSQL);
    }

    public function test_accept_mysql_8_4_13(): void
    {
        $this->assertAccepted('8.4.13', self::MYSQL_COMMENT, DatabaseCompatibilityGate::ENGINE_MYSQL);
    }

    public function test_accept_mariadb_10_11_0(): void
    {
        $this->assertAccepted('10.11.0-MariaDB', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_10_11_19(): void
    {
        $this->assertAccepted('10.11.19-MariaDB-ubu2204', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_4_0(): void
    {
        $this->assertAccepted('11.4.0-MariaDB', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_4_13(): void
    {
        $this->assertAccepted('11.4.13-MariaDB', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_4_14(): void
    {
        $this->assertAccepted('11.4.14-MariaDB', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_4_99(): void
    {
        $this->assertAccepted('5.5.5-11.4.99-MariaDB-log', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_8_0(): void
    {
        $this->assertAccepted('11.8.0-MariaDB', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_8_3(): void
    {
        $this->assertAccepted('11.8.3-MariaDB-ubu2404', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    // --- REFUSE (13 methods covering 15 cells; 8 more refusal methods below = 23 REFUSE cells total) ---

    public function test_refuse_mariadb_10_6_28(): void
    {
        $this->assertRefused('10.6.28-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_10_5_29(): void
    {
        $this->assertRefused('10.5.29-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_3_2(): void
    {
        $this->assertRefused('11.3.2-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_5_0(): void
    {
        $this->assertRefused('11.5.0-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_7_2(): void
    {
        $this->assertRefused('11.7.2-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_9_0(): void
    {
        $this->assertRefused('11.9.0-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_12_0_1(): void
    {
        $this->assertRefused('12.0.1-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mysql_9_0_1_and_9_1_0(): void
    {
        $this->assertRefused('9.0.1', self::MYSQL_COMMENT);
        $this->assertRefused('9.1.0', self::MYSQL_COMMENT);
    }

    public function test_refuse_mysql_5_7_44(): void
    {
        $this->assertRefused('5.7.44', self::MYSQL_COMMENT);
    }

    public function test_refuse_mariadb_11_40_1_anchoring(): void
    {
        $this->assertRefused('11.40.1-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_10_110_1_anchoring(): void
    {
        $this->assertRefused('10.110.1-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_4_13x_anchoring(): void
    {
        $this->assertRefused('11.4.13x-MariaDB', self::MARIADB_COMMENT);
    }

    public function test_refuse_empty_and_garbage_string(): void
    {
        $this->assertRefused('', '');
        $this->assertRefused('not-a-version', self::MARIADB_COMMENT);
    }

    // --- DISTRO SUFFIXES: ACCEPT (7 new methods; 11.8.3-MariaDB-ubu2404 already covered above) ---

    public function test_accept_mariadb_11_8_9_deb13(): void
    {
        $this->assertAccepted('11.8.9-MariaDB-0+deb13u1', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_8_9_deb13_from_debian(): void
    {
        $this->assertAccepted('11.8.9-MariaDB-0+deb13u1 from Debian', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_10_11_6_deb12(): void
    {
        $this->assertAccepted('10.11.6-MariaDB-0+deb12u1', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_4_13_deb12(): void
    {
        $this->assertAccepted('11.4.13-MariaDB-0+deb12u1', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_4_13_ubu2404(): void
    {
        $this->assertAccepted('11.4.13-MariaDB-ubu2404', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_8_9_log(): void
    {
        $this->assertAccepted('11.8.9-MariaDB-log', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mysql_8_0_36_ubuntu(): void
    {
        $this->assertAccepted('8.0.36-0ubuntu0.22.04.1', self::MYSQL_COMMENT, DatabaseCompatibilityGate::ENGINE_MYSQL);
    }

    // --- DISTRO SUFFIXES: REFUSE (7 new methods) ---

    public function test_refuse_mariadb_11_9_0_deb13(): void
    {
        $this->assertRefused('11.9.0-MariaDB-0+deb13u1', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_9_0_deb13_from_debian(): void
    {
        $this->assertRefused('11.9.0-MariaDB-0+deb13u1 from Debian', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_10_6_18_deb12(): void
    {
        $this->assertRefused('10.6.18-MariaDB-0+deb12u1', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_8_9_deb13_trailing_token(): void
    {
        $this->assertRefused('11.8.9-MariaDB-0+deb13u1 x', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_8_9_deb13_bare_from(): void
    {
        $this->assertRefused('11.8.9-MariaDB-0+deb13u1 from', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_8_9_deb13_from_debian_extra(): void
    {
        $this->assertRefused('11.8.9-MariaDB-0+deb13u1 from Debian x', self::MARIADB_COMMENT);
    }

    public function test_refuse_mariadb_11_8_9_semicolon(): void
    {
        $this->assertRefused('11.8.9;x', self::MARIADB_COMMENT);
    }

    public function test_accept_mariadb_11_4_13_epoch_maria_ubu2404(): void
    {
        $this->assertAccepted('11.4.13-MariaDB-1:11.4.13+maria~ubu2404', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_accept_mariadb_11_8_9_tilde_bookworm(): void
    {
        $this->assertAccepted('11.8.9-MariaDB-1~bookworm', self::MARIADB_COMMENT, DatabaseCompatibilityGate::ENGINE_MARIADB);
    }

    public function test_refuse_mariadb_11_9_0_epoch_maria_ubu2404(): void
    {
        $this->assertRefused('11.9.0-MariaDB-1:11.9.0+maria~ubu2404', self::MARIADB_COMMENT);
    }
}
