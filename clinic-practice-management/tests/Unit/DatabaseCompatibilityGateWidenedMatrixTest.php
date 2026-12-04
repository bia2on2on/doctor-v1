<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Infrastructure\Db\DatabaseCompatibilityGate;
use PHPUnit\Framework\TestCase;

/**
 * Widened database compatibility gate matrix (23 single-cell tests).
 *
 * Version string -> expected:
 *  ACCEPT: 8.0.46, 8.4.13 (MySQL); 10.11.0, 10.11.19, 11.4.0, 11.4.13, 11.4.14, 11.4.99, 11.8.0, 11.8.3 (MariaDB)
 *  REFUSE: 10.6.28, 10.5.29, 11.3.2, 11.5.0, 11.7.2, 11.9.0, 12.0.1, 9.0.1, 5.7.44, 11.40.1, 10.110.1, 11.4.13x, empty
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

    // --- REFUSE (13 cells) ---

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

    public function test_refuse_mysql_9_0_1(): void
    {
        $this->assertRefused('9.0.1', self::MYSQL_COMMENT);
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
}
