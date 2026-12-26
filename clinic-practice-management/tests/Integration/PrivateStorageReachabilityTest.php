<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\System\PrivateStorageReachability;
use ClinicCore\Application\System\SystemHealthService;
use WP_Error;
use WP_UnitTestCase;

/**
 * D2 (STORAGE) — the private folder must be reported honestly: green only when
 * it is proven closed, red when a real request read the probe file, «نامشخص»
 * (warning) when the request could not be made or the answer is unclear.
 *
 * The probe is a real file in the private root with a random name and a random
 * token inside; the request is faked through `pre_http_request` so the file must
 * exist on disk at the moment of the request, and each case proves the file is
 * removed afterwards.
 */
final class PrivateStorageReachabilityTest extends WP_UnitTestCase
{
    private string $baseDir = '';

    private int $requests = 0;

    /** @var list<string> */
    private array $seenUrls = [];

    /** @var list<callable> فقط فیلترهایی که خودِ این تست افزوده است. */
    private array $ownFilters = [];

    /** @var list<string> کلیدهای کشی که این تست ساخته است. */
    private array $cacheKeys = [];

    protected function tearDown(): void
    {
        foreach ($this->ownFilters as $callback) {
            remove_filter('pre_http_request', $callback, 10);
        }
        $this->ownFilters = [];

        foreach ($this->cacheKeys as $key) {
            delete_transient($key);
        }
        $this->cacheKeys = [];

        if ('' !== $this->baseDir && is_dir($this->baseDir)) {
            $this->removeTree($this->baseDir);
        }
        $this->baseDir = '';
        $this->requests = 0;
        $this->seenUrls = [];
        parent::tearDown();
    }

    public function test_a_200_answer_with_the_token_is_red_and_the_probe_file_is_removed(): void
    {
        $docroot  = $this->tmpDir('docroot');
        $root     = $this->tmpDir('docroot/private-cpms');
        $this->serve_from_disk($root, 200);

        $result = $this->inspect($root, $docroot, $docroot . '/site');

        self::assertSame(PrivateStorageReachability::STATE_OPEN, $result['state'], 'یک درخواست واقعی فایل آزمایشی را خواند.');
        self::assertSame(SystemHealthService::FAIL, PrivateStorageReachability::health_status($result['state']));
        self::assertTrue($result['probed']);
        self::assertSame(200, $result['code']);
        self::assertSame([], $this->probeFiles($root), 'فایل آزمایشی نباید بماند.');
        self::assertCount(1, $this->seenUrls);
        self::assertStringStartsWith('http://', $this->seenUrls[0]);
        self::assertStringContainsString('/private-cpms/', $this->seenUrls[0]);
    }

    public function test_a_404_answer_is_green_and_the_probe_file_is_removed(): void
    {
        $docroot = $this->tmpDir('docroot');
        $root    = $this->tmpDir('docroot/private-cpms');
        $this->serve_from_disk($root, 404);

        $result = $this->inspect($root, $docroot, $docroot . '/site');

        self::assertSame(PrivateStorageReachability::STATE_CLOSED, $result['state']);
        self::assertSame(SystemHealthService::PASS, PrivateStorageReachability::health_status($result['state']));
        self::assertSame(404, $result['code']);
        self::assertSame([], $this->probeFiles($root));
    }

    public function test_a_403_answer_is_green(): void
    {
        $docroot = $this->tmpDir('docroot');
        $root    = $this->tmpDir('docroot/private-cpms');
        $this->serve_from_disk($root, 403);

        $result = $this->inspect($root, $docroot, $docroot . '/site');

        self::assertSame(PrivateStorageReachability::STATE_CLOSED, $result['state']);
        self::assertSame(SystemHealthService::PASS, PrivateStorageReachability::health_status($result['state']));
        self::assertSame([], $this->probeFiles($root));
    }

    public function test_a_transport_error_is_unknown_and_the_probe_file_is_removed(): void
    {
        $docroot = $this->tmpDir('docroot');
        $root    = $this->tmpDir('docroot/private-cpms');
        $this->intercept(static fn (): WP_Error => new WP_Error('http_request_failed', 'cURL error 28: timed out'));

        $result = $this->inspect($root, $docroot, $docroot . '/site');

        self::assertSame(PrivateStorageReachability::STATE_UNKNOWN, $result['state'], 'خطای شبکه یعنی نامشخص، هرگز سبز.');
        self::assertSame(SystemHealthService::WARNING, PrivateStorageReachability::health_status($result['state']));
        self::assertStringContainsString('نامشخص', $result['detail']);
        self::assertSame([], $this->probeFiles($root), 'حتی در خطای شبکه فایل آزمایشی حذف می‌شود.');
    }

    public function test_a_200_answer_without_the_token_is_green(): void
    {
        $docroot = $this->tmpDir('docroot');
        $root    = $this->tmpDir('docroot/private-cpms');
        $this->intercept(static fn (): array => self::response(200, 'index'));

        $result = $this->inspect($root, $docroot, $docroot . '/site');

        self::assertSame(PrivateStorageReachability::STATE_CLOSED, $result['state'], 'پاسخ ۲۰۰ بدونِ توکن یعنی سرور فایل را نداد.');
        self::assertSame(SystemHealthService::PASS, PrivateStorageReachability::health_status($result['state']));
        self::assertSame([], $this->probeFiles($root));
    }

    public function test_a_root_outside_every_web_folder_is_green_without_a_request(): void
    {
        $outside = $this->tmpDir('private-store');
        $abspath = $this->tmpDir('site');

        $result = $this->inspect($outside, null, $abspath);

        self::assertSame(PrivateStorageReachability::STATE_CLOSED, $result['state']);
        self::assertSame(SystemHealthService::PASS, PrivateStorageReachability::health_status($result['state']));
        self::assertSame(0, $this->requests, 'وقتی ریشه بیرون از هر پوشهٔ وب است، هیچ درخواستی لازم نیست.');
        self::assertFalse($result['probed']);
        self::assertSame([], $this->probeFiles($outside));
    }

    public function test_a_root_under_a_public_html_segment_is_unknown_and_makes_no_request(): void
    {
        $public = $this->tmpDir('host/public_html');
        $root   = $this->tmpDir('host/public_html/cpms-private');
        $abspath = $this->tmpDir('host/public_html/site');

        $result = $this->inspect($root, null, $abspath);

        self::assertSame(PrivateStorageReachability::STATE_UNKNOWN, $result['state'], 'پوشهٔ کنارِ public_html با شانهٔ وب هم‌نام، ادعای سبز نمی‌گیرد.');
        self::assertSame(SystemHealthService::WARNING, PrivateStorageReachability::health_status($result['state']));
        self::assertStringContainsString('نامشخص', $result['detail']);
        self::assertStringContainsString('CPMS_PRIVATE_STORAGE_DIR', $result['detail']);
        self::assertSame(0, $this->requests);
    }

    public function test_a_root_inside_the_document_root_but_outside_abspath_is_probed(): void
    {
        $docroot = $this->tmpDir('host');
        $root    = $this->tmpDir('host/private-cpms');
        $abspath = $this->tmpDir('host/sub-site');
        $this->serve_from_disk($root, 200);

        $result = $this->inspect($root, $docroot, $abspath);

        self::assertSame(PrivateStorageReachability::STATE_OPEN, $result['state'], 'ریشه داخلِ DocumentRoot ولی بیرونِ ABSPATH هم بررسی می‌شود.');
        self::assertCount(1, $this->seenUrls);
        self::assertStringContainsString('/private-cpms/', $this->seenUrls[0]);
        self::assertStringNotContainsString('/sub-site/', $this->seenUrls[0]);
    }

    public function test_a_stale_probe_file_older_than_a_day_is_removed(): void
    {
        $outside = $this->tmpDir('private-store');
        $abspath = $this->tmpDir('site');

        $stale = $outside . '/' . PrivateStorageReachability::PROBE_PREFIX . 'deadbeef' . PrivateStorageReachability::PROBE_SUFFIX;
        file_put_contents($stale, "old\n");
        touch($stale, time() - ( 2 * PrivateStorageReachability::PROBE_MAX_AGE ));

        $fresh = $outside . '/' . PrivateStorageReachability::PROBE_PREFIX . 'cafe' . PrivateStorageReachability::PROBE_SUFFIX;
        file_put_contents($fresh, "new\n");

        $this->inspect($outside, null, $abspath);

        self::assertFileDoesNotExist($stale, 'فایل آزمایشیِ کهنه پاک می‌شود.');
        self::assertFileExists($fresh, 'فایل تازه نباید دست بخورد.');
    }

    public function test_the_answer_is_cached_for_one_hour(): void
    {
        $docroot = $this->tmpDir('docroot');
        $root    = $this->tmpDir('docroot/private-cpms');
        $this->serve_from_disk($root, 404);

        $first  = $this->inspect($root, $docroot, $docroot . '/site');
        self::assertSame( $first, get_transient( $this->cacheKeys[0] ) );
        $second = $this->inspect($root, $docroot, $docroot . '/site');

        self::assertSame($first, $second, 'پاسخِ کش‌شده همان نتیجه است.');
        self::assertSame(1, $this->requests, 'بار دوم هیچ درخواستی فرستاده نمی‌شود.');
        self::assertSame([], $this->probeFiles($root));
    }

    public function test_the_health_row_is_present_and_never_green_without_proof(): void
    {
        // صفحهٔ سلامت در محیط آزمون ریشهٔ خصوصی را بیرون از ABSPATH می‌بیند و
        // هیچ درخواستی نمی‌فرستد؛ ردیف باید موجود و صادقانه باشد.
        $this->intercept(static function (): void {
            self::fail('ساختنِ صفحهٔ سلامت نباید در این چیدمان درخواست بفرستد.');
        });

        // C6: بررسی فقط با اجازهٔ صفحهٔ سلامت اجرا می‌شود.
        $health = \ClinicCore\Bootstrap\App::system_health_service()->run(true);

        $row = null;
        foreach ($health['checks'] as $check) {
            if ('storage.private.root' === $check['key']) {
                $row = $check;
                break;
            }
        }

        self::assertIsArray($row, 'ردیفِ پوشهٔ خصوصی باید همیشه ساخته شود.');
        self::assertContains($row['status'], [SystemHealthService::PASS, SystemHealthService::FAIL, SystemHealthService::WARNING]);
        self::assertNotSame('', trim((string) $row['detail']));
        self::assertStringNotContainsString('سازمان', (string) $row['label']);
        self::assertStringNotContainsString('مدیر کلینیک', (string) $row['label']);
    }

    // ==================================================================
    // Harness
    // ==================================================================

    /**
     * @return array{state:string,detail:string,root:string,url:string,code:int,probed:bool}
     */
    private function inspect( string $root, ?string $documentRoot, string $abspath ): array
    {
        $reachability = new PrivateStorageReachability( $root, 'http://example.test', $abspath, $documentRoot );

        $prefix = (string) ( new \ReflectionClass( PrivateStorageReachability::class ) )->getConstant( 'TRANSIENT_PREFIX' );
        $this->cacheKeys[] = $prefix . hash( 'sha256', implode( '|', [ $root, 'http://example.test', $abspath, (string) $documentRoot ] ) );

        return $reachability->inspect();
    }

    /**
     * پاسخ ۲۰۰ با همان فایلِ روی دیسک ⇒ توکنِ واقعی داخلِ بدنه.
     */
    private function serve_from_disk( string $root, int $code ): void
    {
        $this->intercept(
            static function ( string $url ) use ( $root, $code ): array {
                $name = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
                $path = rtrim( $root, '/' ) . '/' . $name;
                $body = is_file( $path ) ? (string) file_get_contents( $path ) : '';

                return self::response( $code, $body );
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function response( int $code, string $body ): array
    {
        return [
            'headers'  => [],
            'body'     => $body,
            'response' => [ 'code' => $code, 'message' => '' ],
            'cookies'  => [],
            'filename' => null,
        ];
    }

    private function intercept( callable $responder ): void
    {
        $test = $this;
        $callback = static function ( $pre, $args, $url ) use ( $responder, $test ) {
            unset( $pre, $args );
            $test->count_request( (string) $url );

            return $responder( (string) $url );
        };

        $this->ownFilters[] = $callback;

        add_filter( 'pre_http_request', $callback, 10, 3 );
    }

    public function count_request( string $url ): void
    {
        ++$this->requests;
        $this->seenUrls[] = $url;
    }

    /**
     * @return list<string>
     */
    private function probeFiles( string $root ): array
    {
        $found = glob( rtrim( $root, '/' ) . '/' . PrivateStorageReachability::PROBE_PREFIX . '*' . PrivateStorageReachability::PROBE_SUFFIX );

        return false === $found ? [] : array_values( $found );
    }

    private function tmpDir( string $relative ): string
    {
        if ( '' === $this->baseDir ) {
            $this->baseDir = rtrim( sys_get_temp_dir(), '/' ) . '/cpms-c5-' . bin2hex( random_bytes( 4 ) );
            self::assertTrue( mkdir( $this->baseDir, 0755, true ) || is_dir( $this->baseDir ) );
        }

        $base = $this->baseDir;

        $dir = rtrim( $base . '/' . trim( $relative, '/' ), '/' );
        if ( ! is_dir( $dir ) ) {
            self::assertTrue( mkdir( $dir, 0755, true ) || is_dir( $dir ), 'precondition: ' . $dir );
        }

        return $dir;
    }

    private function removeTree( string $dir ): void
    {
        $items = scandir( $dir );
        if ( false === $items ) {
            return;
        }
        foreach ( $items as $item ) {
            if ( '.' === $item || '..' === $item ) {
                continue;
            }
            $path = $dir . '/' . $item;
            if ( is_dir( $path ) ) {
                $this->removeTree( $path );
                continue;
            }
            @unlink( $path );
        }
        @rmdir( $dir );
    }
}
