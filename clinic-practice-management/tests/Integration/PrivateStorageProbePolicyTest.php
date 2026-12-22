<?php
/**
 * C6 (Part B): the storage reachability probe runs only when the health page asks
 * for it. The dashboard and the setup wizard build the same health report, and on
 * a host that blocks requests to its own site those screens must not wait for the
 * probe: they show the cached answer when there is one and no row when there is not.
 *
 * Each case counts requests through the pre_http_request filter, so "no request"
 * is measured, not assumed.
 *
 * @package ClinicCore\Tests\Integration
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\System\PrivateStorageReachability;
use ClinicCore\Application\System\SystemHealthService;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

/**
 * @covers \ClinicCore\Application\System\PrivateStorageReachability
 * @covers \ClinicCore\Application\System\SystemHealthService
 */
final class PrivateStorageProbePolicyTest extends WP_UnitTestCase
{
    private const ROW = 'storage.private.root';

    private int $requests = 0;

    /** @var list<string> */
    private array $seenUrls = [];

    /** @var string|null */
    private $previousDocumentRoot = null;

    protected function tearDown(): void
    {
        remove_all_filters('pre_http_request');

        if (null === $this->previousDocumentRoot) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        }
        $this->previousDocumentRoot = null;
        $this->requests             = 0;
        $this->seenUrls             = [];

        parent::tearDown();
    }

    public function test_the_dashboard_build_probes_nothing_and_adds_no_row_with_a_cold_cache(): void
    {
        $root = $this->arrangeZone();
        $this->clear_cached_answer($root);

        $this->intercept(static function ( string $url ): array {
            self::fail('داشبورد نباید هیچ درخواستی بفرستد، اما فرستاد: ' . $url);
        });

        // دقیقاً همان فراخوانی CpmsDashboard.php:46 و CpmsSetupWizard.php:711.
        $health = App::system_health_service()->run();

        self::assertNull($this->row($health), 'بدونِ پاسخِ کش‌شده هیچ ردیفی ساخته نمی‌شود.');
        self::assertSame(0, $this->requests, 'داشبورد صفر درخواست می‌فرستد.');
        self::assertSame([], $this->probeFiles($root), 'هیچ فایل آزمایشی نوشته نمی‌شود.');
    }

    public function test_the_health_page_probes_once_and_the_dashboard_then_shows_the_cached_row(): void
    {
        $root = $this->arrangeZone();
        $this->clear_cached_answer($root);
        $this->serve_from_disk($root, 404);

        // فقط صفحهٔ سلامت اجازهٔ بررسی دارد (SystemPage.php:121).
        $page = App::system_health_service()->run(true);

        $row = $this->row($page);
        self::assertIsArray($row, 'صفحهٔ سلامت ردیف را می‌سازد.');
        self::assertSame(SystemHealthService::PASS, $row['status'], 'پاسخ ۴۰۴ یعنی بسته.');
        self::assertSame(1, $this->requests, 'یک درخواست، نه بیشتر.');

        // همان صفحه، بار دوم: پاسخ کش‌شده، بدونِ درخواستِ تازه.
        $again = App::system_health_service()->run();
        $row2  = $this->row($again);
        self::assertIsArray($row2, 'داشبورد پاسخِ کش‌شده را نشان می‌دهد.');
        self::assertSame($row['status'], $row2['status'], 'همان وضعیتِ کش‌شده.');
        self::assertSame($row['detail'], $row2['detail'], 'همان توضیحِ کش‌شده.');
        self::assertSame(1, $this->requests, 'داشبورد درخواستِ تازه نمی‌فرستد.');
        self::assertSame([], $this->probeFiles($root), 'فایل آزمایشی باقی نمی‌ماند.');
    }

    public function test_the_cache_does_not_leak_between_permission_paths(): void
    {
        $root = $this->arrangeZone();
        $this->clear_cached_answer($root);
        $this->serve_from_disk($root, 404);

        App::system_health_service()->run(true);
        self::assertSame(1, $this->requests);

        // پاسخِ کش‌شده تنها چیزی است که مسیرِ بی‌اجازه می‌بیند؛ شمارش تکان نمی‌خورد.
        App::system_health_service()->run();
        App::system_health_service()->run();
        self::assertSame(1, $this->requests, 'دو بار داشبورد = صفر درخواستِ تازه.');
    }

    /**
     * ریشهٔ خصوصی را داخلِ یک DocumentRootِ آزمایشی می‌گذارد تا بررسی واقعاً
     * درخواست بسازد؛ ثابت فقط یک بار تعریف می‌شود (PHP اجازهٔ حذف نمی‌دهد).
     */
    private function arrangeZone(): string
    {
        $docroot = sys_get_temp_dir() . '/cpms-c6-probe-policy/docroot';
        $root    = $docroot . '/cpms-private';
        if (! is_dir($root) && ! mkdir($root, 0775, true) && ! is_dir($root)) {
            self::fail('پوشهٔ آزمایشی ساخته نشد: ' . $root);
        }

        if (! defined('CPMS_PRIVATE_STORAGE_DIR')) {
            define('CPMS_PRIVATE_STORAGE_DIR', $root);
        }

        $this->previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT']   = $docroot;

        return $root;
    }

    private function clear_cached_answer( string $root ): void
    {
        $reflection = new \ReflectionClass( PrivateStorageReachability::class );
        $prefix     = (string) $reflection->getConstant( 'TRANSIENT_PREFIX' );
        $document   = (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' );
        $key        = $prefix . md5( implode( '|', [ $root, (string) home_url( '/' ), ABSPATH, $document ] ) );

        delete_transient( $key );
    }

    /**
     * @param array{checks?:list<array<string,mixed>>} $health
     *
     * @return array<string, mixed>|null
     */
    private function row( array $health ): ?array
    {
        foreach ( (array) ( $health['checks'] ?? [] ) as $check ) {
            if ( self::ROW === ( $check['key'] ?? '' ) ) {
                return (array) $check;
            }
        }

        return null;
    }

    private function serve_from_disk( string $root, int $code ): void
    {
        $this->intercept(
            static function ( string $url ) use ( $root, $code ): array {
                $name = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
                $path = rtrim( $root, '/' ) . '/' . $name;
                $body = is_file( $path ) ? (string) file_get_contents( $path ) : '';

                return [
                    'headers'  => [],
                    'body'     => $body,
                    'response' => [ 'code' => $code, 'message' => '' ],
                    'cookies'  => [],
                    'filename' => null,
                ];
            }
        );
    }

    private function intercept( callable $responder ): void
    {
        $test = $this;
        add_filter(
            'pre_http_request',
            static function ( $pre, $args, $url ) use ( $responder, $test ) {
                unset( $pre, $args );
                ++$test->requests;
                $test->seenUrls[] = (string) $url;

                return $responder( (string) $url );
            },
            10,
            3
        );
    }

    /**
     * @return list<string>
     */
    private function probeFiles( string $root ): array
    {
        $found = glob( rtrim( $root, '/' ) . '/' . PrivateStorageReachability::PROBE_PREFIX . '*' . PrivateStorageReachability::PROBE_SUFFIX );

        return false === $found ? [] : array_values( $found );
    }
}
