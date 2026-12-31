<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PluginHeaderIdentityTest extends TestCase
{
    public function testHeaderIdentity(): void
    {
        $pluginFile = dirname(__DIR__, 2) . '/clinic-practice-management.php';
        self::assertFileExists($pluginFile);
        $source = (string) file_get_contents($pluginFile);
        self::assertSame(1, preg_match('~^<\?php\s*/\*\*(.*?)\*/~s', $source, $header));
        self::assertSame(1, preg_match("/define\\(\\s*'CPMS_VERSION'\\s*,\\s*'([^']+)'\\s*\\);/", $source, $version));

        $fields = [
            'Plugin URI' => 'https://mataban.ir',
            'Update URI' => 'https://mataban.ir',
            'License' => 'proprietary',
            'Version' => $version[1],
        ];
        foreach ($fields as $name => $expected) {
            $values = [];
            foreach (explode("\n", $header[1]) as $line) {
                if (preg_match('/^\s*\*\s*' . preg_quote($name, '/') . ':[ \t]*(.*)$/i', $line, $match) === 1) {
                    $values[] = trim($match[1]);
                }
            }
            self::assertSame([$expected], $values, $name);
        }
        foreach (explode("\n", $header[1]) as $line) {
            self::assertSame(0, preg_match('/^\s*\*\s*License URI:/i', $line));
        }
    }
}
