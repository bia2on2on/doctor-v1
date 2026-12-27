<?php

declare(strict_types=1);

namespace ClinicCore\Application\System;

/**
 * D2 (STORAGE) — آیا پوشهٔ خصوصی واقعاً از اینترنت بسته است؟
 *
 * ریشهٔ خصوصی (`PrivateStorageLocation::root()`) بیرون از `ABSPATH` می‌نشیند،
 * ولی «بیرون از ABSPATH» با «بیرون از وب» یکی نیست: روی هاست اشتراکی،
 * `ABSPATH` معمولاً `public_html/<domain>` است و ریشهٔ خصوصی دقیقاً کنارش،
 * یعنی `public_html/cpms-private` — همان پوشهٔ عمومی حساب. آن‌جا `isInsideWebRoot()`
 * منفی است و ادعای «بیرون از وب» دروغ می‌شود.
 *
 * این کلاس سه حالتِ صادقانه می‌دهد و هیچ ادعای بدونِ مدرک نمی‌کند:
 *  - `open`    : یک درخواست واقعی، فایلِ آزمایشی را برگرداند ⇒ قرمز.
 *  - `closed`  : یا ریشه بیرون از هر پوشهٔ وب است و نامِ پوشهٔ عمومی هم ندارد،
 *                یا درخواست واقعی کدِ ۲۰۰ نداد / بدنه توکنِ آزمایشی را نداشت.
 *  - `unknown` : درخواست انجام نشد یا پاسخ روشن نبود ⇒ «نامشخص»، هرگز سبز.
 *
 * فایل آزمایشی نامِ تصادفی و بدونِ نقطهٔ ابتدایی دارد (فایل نقطه‌دار می‌تواند
 * توسط وب‌سرور مسدود شود و «سبزِ دروغین» بدهد)، توکنِ تصادفی در بدنه دارد،
 * همیشه در `finally` حذف می‌شود و نسخهٔ کهنه‌تر از یک روز هم پاک می‌شود.
 */
final class PrivateStorageReachability {
    public const STATE_OPEN    = 'open';
    public const STATE_CLOSED  = 'closed';
    public const STATE_UNKNOWN = 'unknown';

    /** پیشوند و پسوندِ فایل آزمایشی — بدونِ نقطهٔ ابتدایی. */
    public const PROBE_PREFIX = 'cpms-reach-';
    public const PROBE_SUFFIX = '.txt';

    /** حداکثر عمرِ فایل آزمایشیِ جامانده (یک روز). */
    public const PROBE_MAX_AGE = 86400;

    /** حداکثر عمرِ کشِ پاسخ (یک ساعت). */
    public const CACHE_TTL = 3600;

    /** نام‌های رایجِ پوشهٔ وب روی هاست‌های اشتراکی. */
    public const WEB_FOLDER_NAMES = [ 'public_html', 'www', 'htdocs', 'httpdocs', 'html', 'web' ];

    private const TRANSIENT_PREFIX = 'cpms_priv_reach_';

    /** @var callable|null */
    private $now;

    /**
     * @param string      $root         ریشهٔ خصوصی (همان مسیری که ذخیره‌سازی استفاده می‌کند)
     * @param string      $site_url      نشانی سایت (home_url) برای ساختنِ نشانیِ آزمایش
     * @param string      $abspath      ریشهٔ وردپرس
     * @param string|null $document_root ریشهٔ وب‌سرور ($_SERVER['DOCUMENT_ROOT'])
     * @param callable|null $now        ساعت (برای تست)
     */
    public function __construct(
        private readonly string $root,
        private readonly string $site_url,
        private readonly string $abspath,
        private readonly ?string $document_root = null,
        ?callable $now = null
    ) {
        $this->now = $now;
    }

    private function ts(): int {
        return $this->now !== null ? (int) ( $this->now )() : time();
    }

    /**
     * نتیجهٔ بررسی — با کشِ یک‌ساعته به‌ازای (ریشه، نشانی سایت، ریشهٔ وردپرس، ریشهٔ وب).
     *
     * @return array{state:string,detail:string,root:string,url:string,code:int,probed:bool}
     */
    public function inspect(): array {
        $cached = $this->cached();
        if ( null !== $cached ) {
            return $cached;
        }

        $result = $this->classify();

        if ( function_exists( 'set_transient' ) ) {
            set_transient( $this->cache_key(), $result, self::CACHE_TTL );
        }

        return $result;
    }

    /**
     * پاسخِ کش‌شدهٔ همین زمینه، بدونِ هیچ درخواست و بدونِ نوشتنِ فایل آزمایشی.
     *
     * @return array{state:string,detail:string,root:string,url:string,code:int,probed:bool}|null
     */
    public function cached(): ?array {
        $cached = function_exists( 'get_transient' ) ? get_transient( $this->cache_key() ) : false;
        if ( is_array( $cached ) && isset( $cached['state'] ) ) {
            return $cached;
        }

        return null;
    }

    private function cache_key(): string {
        return self::TRANSIENT_PREFIX . hash(
            'sha256',
            implode( '|', [ $this->root, $this->site_url, $this->abspath, (string) $this->document_root ] )
        );
    }

    /**
     * @return array{state:string,detail:string,root:string,url:string,code:int,probed:bool}
     */
    private function classify(): array {
        $root = rtrim( trim( $this->root ), '/' );

        if ( '' === $root ) {
            return $this->result( self::STATE_UNKNOWN, 'نامشخص — مسیر پوشهٔ خصوصی تنظیم نشده است؛ در wp-config.php مقدار CPMS_PRIVATE_STORAGE_DIR را به مسیری بیرون از پوشهٔ عمومی سایت بدهید.' );
        }

        $this->sweep_stale_probes( $root );

        $resolved   = $this->resolve( $root );
        $probe_name = self::PROBE_PREFIX . bin2hex( random_bytes( 8 ) ) . self::PROBE_SUFFIX;

        foreach ( $this->web_roots() as $web_root ) {
            if ( ! $this->is_within( $resolved, $web_root['path'] ) ) {
                continue;
            }

            $relative = trim( substr( $resolved, strlen( $web_root['path'] ) ), '/' );
            $url      = $this->probe_url( $web_root['base'], $relative, $probe_name );

            return $this->run_probe( $root, $url );
        }

        if ( $this->has_web_folder_segment( $resolved ) ) {
            return $this->result(
                self::STATE_UNKNOWN,
                'نامشخص — پوشهٔ خصوصی بیرون از پوشهٔ عمومی سایت نیست و نامش شبیه پوشهٔ عمومی میزبان است. پوشه را بیرون از آن ببرید و در wp-config.php مقدار CPMS_PRIVATE_STORAGE_DIR را به همان مسیر تنظیم کنید: ' . $root
            );
        }

        return $this->result(
            self::STATE_CLOSED,
            'پوشهٔ خصوصی بیرون از پوشهٔ عمومی سایت است و نشانی‌ای از اینترنت به آن نمی‌رسد: ' . $root
        );
    }

    /**
     * درخواست واقعی به فایل آزمایشی — فایل در هر حالت در `finally` حذف می‌شود.
     *
     * @return array{state:string,detail:string,root:string,url:string,code:int,probed:bool}
     */
    private function run_probe( string $root, string $url ): array {
        if ( ! is_dir( $root ) ) {
            return $this->result(
                self::STATE_UNKNOWN,
                'نامشخص — پوشهٔ خصوصی هنوز ساخته نشده، پس بررسیِ دسترسی از اینترنت انجام نشد: ' . $root
            );
        }

        if ( ! wp_is_writable( $root ) ) {
            return $this->result(
                self::STATE_UNKNOWN,
                'نامشخص — پوشهٔ خصوصی برای وب‌سرور قابل‌نوشتن نیست، پس فایل آزمایشی ساخته نشد: ' . $root,
                $url
            );
        }

        $token = bin2hex( random_bytes( 16 ) );
        $file  = rtrim( $root, '/' ) . '/' . basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
        $body  = "CPMS private storage reachability probe\n" . $token . "\n";

        $written = @file_put_contents( $file, $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- failure becomes an honest «نامشخص» below.
        if ( false === $written ) {
            return $this->result(
                self::STATE_UNKNOWN,
                'نامشخص — فایل آزمایشی در پوشهٔ خصوصی ساخته نشد، پس بررسیِ دسترسی از اینترنت انجام نشد: ' . $root,
                $url
            );
        }

        try {
            if ( ! function_exists( 'wp_remote_get' ) ) {
                return $this->result(
                    self::STATE_UNKNOWN,
                    'نامشخص — درخواستِ آزمایشی در این نسخهٔ وردپرس ممکن نشد؛ پوشه را بیرون از پوشهٔ عمومی سایت ببرید و در wp-config.php مقدار CPMS_PRIVATE_STORAGE_DIR را تنظیم کنید: ' . $url,
                    $url
                );
            }

            $response = wp_remote_get(
                $url,
                [
                    'timeout'     => 5,
                    'redirection' => 0,
                    'blocking'    => true,
                ]
            );

            if ( is_wp_error( $response ) ) {
                return $this->result(
                    self::STATE_UNKNOWN,
                    'نامشخص — درخواستِ آزمایشی پاسخ نداد (' . $response->get_error_code() . ')؛ پوشه را بیرون از پوشهٔ عمومی سایت ببرید و در wp-config.php مقدار CPMS_PRIVATE_STORAGE_DIR را تنظیم کنید: ' . $url,
                    $url,
                    0,
                    true
                );
            }

            $code = (int) wp_remote_retrieve_response_code( $response );
            $text = (string) wp_remote_retrieve_body( $response );

            if ( 200 === $code && str_contains( $text, $token ) ) {
                return $this->result(
                    self::STATE_OPEN,
                    'این پوشه از اینترنت باز است: فایل آزمایشی از راه نشانی سایت خوانده شد. تا این پوشه را بیرون از پوشهٔ عمومی سایت نبرید، پرونده‌های بیماران ممکن است دانلود شوند: ' . $url,
                    $url,
                    $code,
                    true
                );
            }

            if ( 200 === $code ) {
                return $this->result(
                    self::STATE_CLOSED,
                    'درخواستِ آزمایشی کد ۲۰۰ داد ولی خودِ فایل را برنگرداند (پاسخِ ثابتِ سرور)؛ پوشه از اینترنت بسته است: ' . $url,
                    $url,
                    $code,
                    true
                );
            }

            return $this->result(
                self::STATE_CLOSED,
                'درخواستِ آزمایشی با کد ' . $code . ' پاسخ داد و فایل خوانده نشد؛ پوشه از اینترنت بسته است: ' . $url,
                $url,
                $code,
                true
            );
        } finally {
            if ( is_file( $file ) ) {
                @unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- the probe file must not be left behind even when removal fails.
            }
        }
    }

    /**
     * حذفِ فایل‌های آزمایشیِ جامانده (قدیمی‌تر از یک روز) با همان الگوی نام.
     */
    private function sweep_stale_probes( string $root ): void {
        if ( ! is_dir( $root ) ) {
            return;
        }

        $stale = glob( rtrim( $root, '/' ) . '/' . self::PROBE_PREFIX . '*' . self::PROBE_SUFFIX );
        if ( false === $stale ) {
            return;
        }

        $limit = $this->ts() - self::PROBE_MAX_AGE;
        foreach ( $stale as $path ) {
            if ( ! is_file( $path ) ) {
                continue;
            }
            $mtime = filemtime( $path );
            if ( false !== $mtime && $mtime < $limit ) {
                wp_delete_file( $path );
            }
        }
    }

    /**
     * ریشه‌های واقعیِ وب: ریشهٔ وردپرس و ریشهٔ DocumentRoot (تکراری‌ها یکی می‌شوند).
     *
     * @return list<array{path:string,base:string}>
     */
    private function web_roots(): array {
        $roots = [];

        $abspath = $this->resolve( $this->abspath );
        if ( '' !== $abspath && is_dir( $abspath ) ) {
            $roots[ $abspath ] = [ 'path' => $abspath, 'base' => rtrim( $this->site_url, '/' ) ];
        }

        if ( null !== $this->document_root && '' !== trim( $this->document_root ) ) {
            $document_root = $this->resolve( $this->document_root );
            if ( '' !== $document_root && is_dir( $document_root ) && ! isset( $roots[ $document_root ] ) ) {
                $scheme = 'http';
                $host   = '';
                if ( function_exists( 'wp_parse_url' ) ) {
                    $parts  = wp_parse_url( $this->site_url );
                    $scheme = is_array( $parts ) && isset( $parts['scheme'] ) ? (string) $parts['scheme'] : 'http';
                    $host   = is_array( $parts ) && isset( $parts['host'] ) ? (string) $parts['host'] : '';
                }
                if ( '' !== $host ) {
                    $roots[ $document_root ] = [ 'path' => $document_root, 'base' => $scheme . '://' . $host ];
                }
            }
        }

        return array_values( $roots );
    }

    private function probe_url( string $base, string $relative, string $probe_name ): string {
        $url = rtrim( $base, '/' );
        if ( '' !== $relative ) {
            $url .= '/' . $relative;
        }

        return $url . '/' . $probe_name;
    }

    private function is_within( string $path, string $root ): bool {
        if ( '' === $path || '' === $root ) {
            return false;
        }

        return str_starts_with( rtrim( $path, '/' ) . '/', rtrim( $root, '/' ) . '/' );
    }

    /**
     * آیا بخشی از مسیر یکی از نام‌های رایجِ پوشهٔ وب است؟
     */
    private function has_web_folder_segment( string $path ): bool {
        foreach ( explode( '/', $path ) as $segment ) {
            if ( in_array( strtolower( $segment ), self::WEB_FOLDER_NAMES, true ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * نزدیک‌ترین والدِ موجود را realpath می‌کند و بخشِ ناموجود را برمی‌گرداند.
     */
    private function resolve( string $path ): string {
        $path = rtrim( str_replace( '\\', '/', trim( $path ) ), '/' );
        if ( '' === $path ) {
            return '';
        }

        $real = realpath( $path );
        if ( false !== $real ) {
            return rtrim( str_replace( '\\', '/', $real ), '/' );
        }

        $probe  = $path;
        $suffix = '';
        $real   = realpath( $probe );
        while ( false === $real ) {
            $parent = dirname( $probe );
            if ( $parent === $probe ) {
                return '';
            }
            $suffix = '/' . basename( $probe ) . $suffix;
            $probe  = $parent;
            $real   = realpath( $probe );
        }

        return rtrim( str_replace( '\\', '/', $real ), '/' ) . $suffix;
    }

    /**
     * @return array{state:string,detail:string,root:string,url:string,code:int,probed:bool}
     */
    private function result( string $state, string $detail, string $url = '', int $code = 0, bool $probed = false ): array {
        return [
            'state'  => $state,
            'detail' => $detail,
            'root'   => $this->root,
            'url'    => $url,
            'code'   => $code,
            'probed' => $probed,
        ];
    }

    /**
     * نگاشتِ حالت به وضعیتِ ردیفِ سلامت: باز ⇒ FAIL، نامشخص ⇒ WARNING، بسته ⇒ PASS.
     */
    public static function health_status( string $state ): string {
        return match ( $state ) {
            self::STATE_OPEN => SystemHealthService::FAIL,
            self::STATE_UNKNOWN => SystemHealthService::WARNING,
            default => SystemHealthService::PASS,
        };
    }
}
