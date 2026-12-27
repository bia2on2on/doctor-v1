<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\System\SystemHealthService;
use ClinicCore\Infrastructure\Update\WpUpdateBridge;
use PHPUnit\Framework\TestCase;

/**
 * F10 — سازنده‌های خالص WpUpdateBridge (ADR-0029): ورودی transient وردپرس و
 * شیء plugins_api از نتیجهٔ UpdateService (بدون WP/I/O — فقط شکل داده).
 */
final class WpUpdateBridgeTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function available(): array
    {
        return [
            'available' => true,
            'version' => '1.1.0',
            'package_url' => 'https://updates.cpms.example/packages/cpms-1.1.0.zip',
            'package_sha256' => str_repeat('a', 64),
            'channel' => 'stable',
            'release_notes' => 'نسخهٔ امن',
            'checked_at' => 1_800_000_000,
        ];
    }

    public function testUpdateEntryHasWordPressShape(): void
    {
        $e = WpUpdateBridge::updateEntry($this->available(), 'clinic-practice-management/clinic-practice-management.php');

        $this->assertSame('clinic-practice-management', $e->slug);
        $this->assertSame('clinic-practice-management/clinic-practice-management.php', $e->plugin);
        $this->assertSame('1.1.0', $e->new_version);
        $this->assertSame('https://updates.cpms.example/packages/cpms-1.1.0.zip', $e->package);
        $this->assertSame('نسخهٔ امن', $e->url);
        // کفِ WP باید همان منبعِ حقیقتِ افزونه باشد، نه یک literalِ جدا که واگرا شود.
        $this->assertSame(
            SystemHealthService::MIN_WORDPRESS_VERSION,
            $e->requires,
            'ورودی transient باید کفِ WP را از منبعِ حقیقت اعلام کند.'
        );
        $this->assertNotEmpty($e->requires_php);
    }

    public function testPluginApiObjectHasDetailsShape(): void
    {
        $o = WpUpdateBridge::apiObject($this->available(), WpUpdateBridge::PLUGIN_SLUG);

        // CPMS-20261224-065 (combined tree) — behaviour-change expectation updated,
        // no method deleted and no assertion removed.
        // OLD: 'Clinic Practice Management (CPMS)'. NEW: 'مطب‌بان', because
        // CPMS-20261224-059 changed the plugin header "Plugin Name" to مطب‌بان
        // (its audit finding E1) and this assertion was left on the previous literal.
        // The added assertion below keeps the literal honest by tying it back to the
        // plugin header itself, so the two stay in step.
        $this->assertSame('مطب‌بان', $o->name);
        $header = (string) file_get_contents( dirname( __DIR__, 2 ) . '/clinic-practice-management.php' );
        $this->assertMatchesRegularExpression(
            '/^ \* Plugin Name:\s+مطب‌بان$/m',
            $header,
            'the published API name must match the plugin header Plugin Name'
        );
        $this->assertSame(WpUpdateBridge::PLUGIN_SLUG, $o->slug);
        $this->assertSame('1.1.0', $o->version);
        $this->assertSame('https://updates.cpms.example/packages/cpms-1.1.0.zip', $o->download_link);
        $this->assertSame('نسخهٔ امن', $o->sections['description']);
        $this->assertArrayHasKey('last_updated', (array) $o);
        // جزئیاتِ نسخه نیز همان کفِ اعلام‌شده را منتشر کند (بدون literalِ واگرا).
        $this->assertSame(SystemHealthService::MIN_WORDPRESS_VERSION, $o->requires);
    }
}
