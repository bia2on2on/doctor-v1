<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Migrations\MigrationRunner;
use ReflectionMethod;
use RuntimeException;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

final class MigrationRunnerReloadTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const VERSION = '2030_01_01_0001';
    private CpmsDb $db;
    private string $directory = '';
    private string $function_name = '';

    protected function setUp(): void
    {
        parent::setUp();
        $tag = bin2hex(random_bytes(6));
        $this->directory = sys_get_temp_dir() . '/cpms-reload-' . $tag;
        self::assertTrue(mkdir($this->directory, 0700));
        $this->function_name = 'cpms_reload_' . $tag;
        $this->db = new CpmsDb(App::db()->wpdb(), 'cpms_reload_' . $tag . '_');

        $this->withRealTables(function (): void {
            self::assertTrue($this->db->query('CREATE TABLE ' . $this->db->table('rows') . ' (id INT PRIMARY KEY, value INT NOT NULL) ENGINE=InnoDB'));
            self::assertTrue($this->db->query('CREATE TABLE ' . $this->db->table('cpms_operational_logs') . ' LIKE ' . App::db()->table('cpms_operational_logs')));
            $this->runner()->ensureSchemaTable();
        });
    }

    protected function tearDown(): void
    {
        try {
            $this->withRealTables(function (): void {
                foreach (['rows', 'cpms_schema_migrations', 'cpms_operational_logs'] as $table) {
                    self::assertTrue($this->db->query('DROP TABLE IF EXISTS ' . $this->db->table($table)));
                }
            });
            foreach (glob($this->directory . '/*.php') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Reached guard: retrying up after its first attempt writes then throws.
     * Fails without: cached migration arrays surviving a failed transaction.
     */
    public function testFailedUpRetryNoRedeclare(): void
    {
        $this->writeFixture(true);
        $runner = $this->runner();
        $error = null;
        try {
            $runner->migrate();
        } catch (RuntimeException $caught) {
            $error = $caught;
        }
        self::assertInstanceOf(RuntimeException::class, $error);
        self::assertSame('reload first attempt', $error->getMessage());
        self::assertNull($this->db->fetchRow('SELECT id FROM ' . $this->db->table('rows') . ' WHERE id = 7'));
        self::assertNull($runner->currentVersion());

        self::assertSame([self::VERSION], $runner->migrate());
        self::assertSame(2, (int) $this->db->fetchValue('SELECT value FROM ' . $this->db->table('rows') . ' WHERE id = 7'));
        self::assertSame(self::VERSION, $runner->currentVersion());
    }

    /**
     * Reached guard: down and another up use one file with a top-level function.
     * Fails without: both migration entry points using the cached array.
     */
    public function testMigrateRollbackMigrateNoRedeclare(): void
    {
        $this->writeFixture(false);
        $runner = $this->runner();
        self::assertSame([self::VERSION], $runner->migrate());
        self::assertSame(1, (int) $this->db->fetchValue('SELECT value FROM ' . $this->db->table('rows') . ' WHERE id = 7'));
        self::assertSame(self::VERSION, $runner->rollbackOne());
        self::assertNull($this->db->fetchRow('SELECT id FROM ' . $this->db->table('rows') . ' WHERE id = 7'));
        self::assertNull($runner->currentVersion());

        self::assertSame([self::VERSION], $runner->migrate());
        self::assertSame(2, (int) $this->db->fetchValue('SELECT value FROM ' . $this->db->table('rows') . ' WHERE id = 7'));
    }

    /**
     * Reached guard: separate runner objects load the same migration path.
     * Fails without: process-scoped storage of the returned migration array.
     */
    public function testNewRunnerReusesCache(): void
    {
        $this->writeFixture(false);
        self::assertSame([self::VERSION], $this->runner()->migrate());
        self::assertSame(self::VERSION, $this->runner()->rollbackOne());
        self::assertSame([self::VERSION], $this->runner()->migrate());
        self::assertSame(2, (int) $this->db->fetchValue('SELECT value FROM ' . $this->db->table('rows') . ' WHERE id = 7'));
    }

    /**
     * Reached guard: two path spellings resolve to the same migration file.
     * Fails without: canonical paths in the migration cache key.
     */
    public function testCanonicalPathReusesCache(): void
    {
        $path = $this->writeFixture(false);
        $loader = new ReflectionMethod(MigrationRunner::class, 'load_migration');
        $loader->setAccessible(true);
        $first = $loader->invoke(null, $path);

        self::assertSame($first, $loader->invoke(null, $this->directory . '/./' . basename($path)));
    }

    /**
     * Reached guard: a replacement file carries a different modification time.
     * Fails without: the modification time in the migration cache key.
     */
    public function testChangedMtimeReloadsArray(): void
    {
        $path = $this->writeFixture(false);
        $loader = new ReflectionMethod(MigrationRunner::class, 'load_migration');
        $loader->setAccessible(true);
        $first = $loader->invoke(null, $path);
        self::assertSame('Reload fixture', $first['description']);
        $mtime = filemtime($path);
        self::assertIsInt($mtime);
        $replacement = str_replace(
            [$this->function_name, 'Reload fixture'],
            [$this->function_name . '_changed', 'Reload revised'],
            (string) file_get_contents($path)
        );
        self::assertNotFalse(file_put_contents($path, $replacement));
        self::assertTrue(touch($path, $mtime + 2));
        clearstatcache(true, $path);

        $second = $loader->invoke(null, $path);
        self::assertSame('Reload revised', $second['description']);
        self::assertNotSame($first['up'], $second['up']);
    }

    private function runner(): MigrationRunner
    {
        return new MigrationRunner($this->db, new OpLogger($this->db), $this->directory);
    }

    private function writeFixture(bool $fail_first): string
    {
        $path = $this->directory . '/' . self::VERSION . '_reload.php';
        $source = str_replace(
            ['RELOAD_FUNCTION', 'FAIL_FIRST'],
            [$this->function_name, $fail_first ? 'true' : 'false'],
            <<<'PHP'
<?php
function RELOAD_FUNCTION(): void {}
return [
    'description' => 'Reload fixture',
    'up' => static function (\ClinicCore\Infrastructure\Db\CpmsDb $db): void {
        static $attempt = 0;
        ++$attempt;
        $db->insert('rows', ['id' => 7, 'value' => $attempt]);
        if (FAIL_FIRST && 1 === $attempt) {
            throw new \RuntimeException('reload first attempt');
        }
    },
    'down' => static function (\ClinicCore\Infrastructure\Db\CpmsDb $db): void {
        $db->query('DELETE FROM ' . $db->table('rows') . ' WHERE id = 7');
    },
];
PHP
        );
        self::assertNotFalse(file_put_contents($path, $source));

        return $path;
    }
}
