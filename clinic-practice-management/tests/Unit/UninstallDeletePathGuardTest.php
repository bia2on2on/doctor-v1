<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Uninstall\DeletePathGuard;
use PHPUnit\Framework\TestCase;

/**
 * T5 — جدولِ دروازهٔ مسیر (D5f). هیچ فایلی حذف نمی‌شود؛ فقط طبقه‌بندی مسیر.
 *
 * ریشه‌های ممنوعه در تست شبیه‌سازی می‌شوند تا آزمون به نصب واقعی وابسته نباشد.
 */
final class UninstallDeletePathGuardTest extends TestCase
{
    private string $tmp = '';
    private string $forbidden = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/cpms-guard-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0777, true);
        mkdir($this->tmp . '/abs', 0777, true);
        mkdir($this->tmp . '/abs/wp-content/uploads', 0777, true);
        mkdir($this->tmp . '/abs/wp-content/uploads/clinic-files', 0777, true);
        $this->forbidden = $this->tmp . '/abs';
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmp);
    }

    public function testRefusalCasesTable(): void
    {
        $absent = $this->tmp . '/does-not-exist';
        $traversal = $this->tmp . '/abs/../abs/wp-content';

        $cases = [
            'empty path'            => ['', DeletePathGuard::EMPTY_PATH],
            'whitespace only'       => ['   ', DeletePathGuard::EMPTY_PATH],
            'relative path'         => ['wp-content/clinic-files', DeletePathGuard::RELATIVE],
            'dot-dot segment'       => [$traversal, DeletePathGuard::TRAVERSAL],
            'unresolvable path'     => [$absent, DeletePathGuard::UNRESOLVED],
            'equals forbidden root' => [$this->forbidden, DeletePathGuard::FORBIDDEN],
            'filesystem root'       => [DIRECTORY_SEPARATOR, DeletePathGuard::FORBIDDEN],
        ];

        foreach ($cases as $label => [$path, $expected]) {
            $verdict = DeletePathGuard::classify($path, [$this->forbidden]);

            self::assertFalse(
                $verdict['allowed'],
                'case "' . $label . '" path=' . var_export($path, true) . ' must be refused'
            );
            self::assertSame(
                $expected,
                $verdict['reason'],
                'case "' . $label . '" path=' . var_export($path, true) . ' reason'
            );
        }
    }

    public function testAncestorOfForbiddenRootIsRefused(): void
    {
        $ancestor = $this->tmp;

        $verdict = DeletePathGuard::classify($ancestor, [$this->forbidden]);

        self::assertFalse($verdict['allowed'], 'an ancestor of the forbidden root (' . $ancestor . ') must be refused');
        self::assertSame(DeletePathGuard::FORBIDDEN, $verdict['reason'], 'ancestor reason');
    }

    public function testSymlinkRootIsRefused(): void
    {
        $target = $this->tmp . '/abs/wp-content/uploads/clinic-files';
        $link = $this->tmp . '/link-to-files';
        symlink($target, $link);

        self::assertTrue(is_link($link), 'symlink fixture must exist at ' . $link);

        $verdict = DeletePathGuard::classify($link, [$this->forbidden]);

        self::assertFalse($verdict['allowed'], 'a symlink root (' . $link . ') must be refused');
        self::assertSame(DeletePathGuard::SYMLINK, $verdict['reason'], 'symlink reason');
    }

    public function testPluginOwnedDescendantOfAForbiddenRootIsAllowed(): void
    {
        $path = $this->forbidden . '/wp-content/uploads/clinic-files';

        self::assertTrue(is_dir($path), 'positive-control fixture must exist at ' . $path);

        $verdict = DeletePathGuard::classify($path, [$this->forbidden]);

        self::assertTrue(
            $verdict['allowed'],
            'a plugin-owned directory inside the forbidden root (' . $path . ') must be allowed, got ' . $verdict['reason']
        );
        self::assertSame(realpath($path), $verdict['real'], 'resolved path');
    }

    public function testSiblingPrivateRootIsAllowed(): void
    {
        mkdir($this->tmp . '/cpms-private', 0777, true);

        $verdict = DeletePathGuard::classify($this->tmp . '/cpms-private', [$this->forbidden]);

        self::assertTrue($verdict['allowed'], 'a sibling private root must be allowed, got ' . $verdict['reason']);
    }

    public function testSameOrAncestorHelper(): void
    {
        self::assertTrue(DeletePathGuard::same_or_ancestor('/a/b', '/a/b'), 'equal paths');
        self::assertTrue(DeletePathGuard::same_or_ancestor('/a/b', '/a/b/c'), 'direct ancestor');
        self::assertFalse(DeletePathGuard::same_or_ancestor('/a/b', '/a/bc'), 'prefix but not a path ancestor');
        self::assertFalse(DeletePathGuard::same_or_ancestor('/a/b', '/a'), 'descendant is not an ancestor');
    }

    public function testKnownSubdirectoryList(): void
    {
        self::assertSame(
            ['cpms-private', 'cpms-backups', 'clinic-files'],
            DeletePathGuard::known_subdirectories(),
            'the custom-root subdirectory list'
        );
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }

        foreach ((array) scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . '/' . $entry;
            if (is_link($child) || is_file($child)) {
                unlink($child);
                continue;
            }

            $this->removeTree($child);
        }

        rmdir($path);
    }
}
