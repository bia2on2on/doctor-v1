<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * T13 — F5: هر گامِ حذف دروازهٔ Throwable خودش را دارد.
 *
 * همان الگوی UninstallEntryGuardTest: ادعای ساختاری/متنی روی منبعِ اجراکننده
 * (خواندن فایل، نه اجرا). اثبات رفتاریِ «خطای یک گام بقیه را متوقف نمی‌کند»
 * از خودِ سازوکار guard() و فهرست errors در گزارش می‌آید.
 */
final class UninstallStepGuardsTest extends TestCase
{
    private function source(): string
    {
        $path = __DIR__ . '/../../src/Application/Uninstall/UninstallExecutor.php';
        self::assertFileExists($path, 'executor must exist at ' . $path);

        return (string) file_get_contents($path);
    }

    public function testEveryFullModeStepRunsInsideItsOwnGuard(): void
    {
        $source = $this->source();

        foreach ([
            '$this->store->resolve( $now )',
            '$this->collect_user_ids()',
            '$this->collect_page_ids()',
            '$this->collect_file_roots()',
            '$this->remove_plugin_users(',
            '$this->delete_portal_pages(',
            '$this->delete_file_roots(',
            '$this->drop_plugin_tables()',
            '$this->delete_plugin_options()',
            '$this->remove_plugin_roles_and_caps()',
            '$this->delete_plugin_cron_events()',
        ] as $call) {
            self::assertMatchesRegularExpression(
                '/\$this->guard\(\s*fn \(\)[^;]*?' . preg_quote($call, '/') . '/s',
                $source,
                'step "' . $call . '" must run inside its own $this->guard(...) wrapper'
            );
        }
    }

    public function testFailedStepIsRecordedInTheErrorsListAndKeepsTheRunGoing(): void
    {
        $source = $this->source();

        self::assertStringContainsString(
            "\$errors[] = get_class( \$e ) . ':' . \$e->getMessage();",
            $source,
            'the guard must record the failure in the errors list'
        );
        self::assertMatchesRegularExpression(
            "/'errors'\s*=>\s*\[\],/",
            $source,
            'the report must carry the errors list'
        );
    }
}
