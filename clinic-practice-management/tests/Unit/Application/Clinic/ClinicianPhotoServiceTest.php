<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit\Application\Clinic;

use ClinicCore\Application\Clinic\ClinicianPhotoService;
use ClinicCore\Infrastructure\Storage\LocalFileStorage;
use PHPUnit\Framework\TestCase;

/**
 * عکسِ پزشک (D10) — واحد، بدونِ وردپرس و بدونِ دیتابیس.
 *
 * سه فیکسچرِ کوچکِ واقعی (PNG/JPEG/WebP با ابعاد ۱۲۰×۱۲۰) به‌صورتِ base64 در
 * همین فایل نگه داشته می‌شوند تا تست به فایلِ بیرونی وابسته نباشد و هیچ حالتِ
 * سراسری (define، مسیرِ ثابت، تنظیمِ وردپرس) نسازد. قواعدِ ابعاد با وصلهٔ سربرگِ
 * IHDR همان PNG آزموده می‌شوند: عرض/ارتفاع از سربرگ خوانده می‌شود، پس نه فایلِ
 * چندمگابایتی لازم است و نه رمزگذاریِ تصویر.
 */
final class ClinicianPhotoServiceTest extends TestCase {
    /** PNG ۱۲۰×۱۲۰ (یک مستطیل و یک دایره) — کوچک و معتبر. */
    private const PNG_120 = 'iVBORw0KGgoAAAANSUhEUgAAAHgAAAB4CAIAAAC2BqGFAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAB0UlEQVR4nO3bQUrDYBRF'
        . '4VdxMbolHbg1Hbgmt+OgUAQVaZP/3Is5Z1goST4umSQ5PTy9jq3vLn0CR0loKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpo'
        . 'KKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGh7tMncEUf7y/ff3x8fuPP'
        . '5IZO5R90/oj7W83ovdBXEX+tk7v0Hn2z8sb/rqtu0TsyVU27a9H7jrFq2kXQK1x6rFug14mUWFdAr7ZosK6APkJ5aGZu8VGH'
        . 'ocnrz1rnF32QktD8xIKjdtFQQkMJDRWDTt0uU8d10VBCQwkNJTSU0FBCQ8WgUw/0Usd10VBCQwkNlYTmb5fBNz1cNFQYmpxY'
        . '9sWl/KKZ64+/HpaHPkgV0KvnFp/zlEDPSosG5emBnjUiJcpTBT17u/QoT+GL6Oc2PtmrIj7XtehLW6QKlad20Zf8KiuQ3xna'
        . '35Xeo/9fQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJ'
        . 'DSU0lNBQQkMJDSU0lNBQQkN9AqrHVPuODl0jAAAAAElFTkSuQmCC';

    /** JPEG ۱۲۰×۱۲۰. */
    private const JPG_120 = '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2NjIpLCBxdWFs'
        . 'aXR5ID0gNDAK/9sAQwAUDg8SDw0UEhASFxUUGB4yIR4cHB49LC4kMklATEtHQEZFUFpzYlBVbVZFRmSIZW13e4GCgU5gjZeM'
        . 'fZZzfoF8/9sAQwEVFxceGh47ISE7fFNGU3x8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8'
        . 'fHx8/8AAEQgAeAB4AwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQE'
        . 'AAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RV'
        . 'VldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY'
        . '2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQE'
        . 'AAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNU'
        . 'VVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW'
        . '19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8AzaKKK9A4wooooAKKKKACiiigAooooAKKKKACiiigAooooAKK'
        . 'KKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiprS1lvZ1hgXLHqewHqfajYCGiuxsdCtLVP3qLcSHOW'
        . 'dePwHStNVVFCqAqgYAAwAKwdZdEaqk+p53RXa3mjWd1EVWFIXx8rxrjB+g61yuo6fLp8/ly8qeUcDhh/j7VpCopEyg4lSiii'
        . 'rICiiigAooooAKKKKACiiigArsdAsltbBZOsk4Dsc8Y7D8jXHV6IqqihVAVQMAAYAFYVnoka0lrcWiiiuY3CqmpWS39m0LcN'
        . '95DnGG7fhVuimnZ3Bq551RVi/VUv7lVAVRKwAAwAMmq9d61OQKKKKBBRRRQAUUUUAFFFFABXa6Jdx3WnRBSN8ShHXPIxwD+O'
        . 'K4qrenahLp8/mRcqeHQnhh/j71FSHMi4S5Wd1RVSx1G3v0zC+G5yjcMPw9Kt1xtNbnSncKr3t3HZWrzSEcD5QTjcewovLyCy'
        . 'iMk7heMhe7fQd65LVtUk1GXAykCn5E/qff8AlVwg5PyIlLlM+iiiuw5gooooAKKKKACiiigAooooAKKKKACrC312ihVup1UD'
        . 'AAkIAFV6KLDCiiigQUUUUAFFFFABRRRQAUUUUAFFFFABRRRQAUUUUAFFFFABRRRQAUUUUAFFFFABRRRQAUUUUAFFFFABRRRQ'
        . 'AUUUUAFFFFABRRRQAUUUUAf/2Q==';

    /** WebP ۱۲۰×۱۲۰. */
    private const WEBP_120 = 'UklGRnIBAABXRUJQVlA4IGYBAACwCwCdASp4AHgAPu12t1MpqKYiphv4KTAdiWVu3V7So/XtKiM8EyVu0P2MFGCU2eypxiUi'
        . 'XMbgJP57sQHQEP2ybhMKPsw7yv9yJFoOJDeim5dZwga7av6qTApofNsIxP9BSJja8gAA/ueP/9SpsvypP5YnSGP6khOUAJIX'
        . 'CarymJGVP0AAQPVK8XSv1ScUNPMxb1pEt/ytSpv4FNBIWVGvM8pfBmC4nmYz7rtY3KVmQmU1lYvk7XGQP3HLNGhqnxKjzUyb'
        . 'PQZhnqfxXeze0zoxnRkJ5FQAn6oOcc1aD4FlL63Lz5c4h/llq63dtFrqUs7HSK5Bc6AlW+DOACRkPY7KtbvDbj/+1NKTxuu2'
        . 'UMVoCj+4SuXrXbt4eWjwK/1PkqGy+S7RoSE9rqZlkSbAPvmGXWDMjz3lhnG97IgVibsDl9ov88Eh5tyMnm85VnN5tIVgGuUG'
        . 'u+IGoDqDK7g/AGMAAEUFAAAA';

    private string $root;
    private ClinicianPhotoService $service;

    protected function setUp(): void {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/cpms-photo-' . bin2hex( random_bytes( 6 ) );
        mkdir( $this->root, 0700, true );
        $root         = $this->root;
        $this->service = new ClinicianPhotoService(
            static fn ( int $clinic_id ): LocalFileStorage => new LocalFileStorage( $root )
        );
    }

    protected function tearDown(): void {
        if ( is_dir( $this->root ) ) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ( $it as $entry ) {
                $entry->isDir() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
            }
            @rmdir( $this->root );
        }
        parent::tearDown();
    }

    // ================= ابزار =================

    private static function bytes( string $base64 ): string {
        return (string) base64_decode( $base64, true );
    }

    /**
     * فایلِ موقت با محتوای دلخواه «و نامی که ادعا می‌کند چیزِ دیگری است».
     */
    private function upload( string $content, string $declared_name, string $declared_type = 'image/jpeg' ): array {
        $tmp = sys_get_temp_dir() . '/cpms-photo-upload-' . bin2hex( random_bytes( 6 ) );
        file_put_contents( $tmp, $content );
        $this->temps[] = $tmp;

        return [
            'name'     => $declared_name,
            'type'     => $declared_type,
            'tmp_name' => $tmp,
            'size'     => strlen( $content ),
            'error'    => UPLOAD_ERR_OK,
        ];
    }

    private function png_with_sides( int $width, int $height ): string {
        $png = self::bytes( self::PNG_120 );
        // IHDR: ۸ بایت امضا + ۴ طول + ۴ نوع، سپس عرض و ارتفاعِ ۴ بایتی.
        foreach ( [ 16 => $width, 20 => $height ] as $offset => $value ) {
            $png[ $offset ]     = chr( ( $value >> 24 ) & 0xFF );
            $png[ $offset + 1 ] = chr( ( $value >> 16 ) & 0xFF );
            $png[ $offset + 2 ] = chr( ( $value >> 8 ) & 0xFF );
            $png[ $offset + 3 ] = chr( $value & 0xFF );
        }

        return $png;
    }

    /** @var list<string> */
    private array $temps = [];

    // ================= نوع از محتوا =================

    public function test_content_decides_the_type_not_the_declared_name(): void {
        $cases = [
            'png'  => [ self::PNG_120, 'jpg', 'image/jpeg' ],
            'jpg'  => [ self::JPG_120, 'png', 'image/png' ],
            'webp' => [ self::WEBP_120, 'pdf', 'application/pdf' ],
        ];

        foreach ( $cases as $extension => [ $base64, $declared_name, $declared_type ] ) {
            $result = $this->service->store_upload(
                1,
                $this->upload( self::bytes( $base64 ), 'photo.' . $declared_name, $declared_type )
            );
            self::assertSame( 'stored', $result['status'], 'نوعِ فایل از محتوا می‌آید: ' . $extension );
            self::assertSame( 1, preg_match( '#^1/[0-9a-f]{2}/[0-9a-f]{32}\.' . $extension . '$#', $result['key'] ), 'کلیدِ نسبیِ درمانگاهِ ۱: ' . $extension );
            self::assertTrue( ClinicianPhotoService::key_belongs_to( 1, $result['key'] ) );
            self::assertSame( self::bytes( $base64 ), $this->service->read( 1, $result['key'] ) );
        }
    }

    public function test_text_payload_named_jpg_is_rejected(): void {
        $result = $this->service->store_upload( 1, $this->upload( 'this is not an image', 'doctor.jpg' ) );

        self::assertSame( 'rejected', $result['status'] );
        self::assertSame( '', $result['key'] );
        self::assertNotSame( '', $result['error'] );
        self::assertSame( [], $this->stored_files(), 'رد شدن نباید چیزی روی دیسک بنویسد' );
    }

    public function test_svg_payload_is_rejected_even_with_image_content_type(): void {
        $svg  = '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="120"><rect width="120" height="120"/></svg>';
        $result = $this->service->store_upload( 1, $this->upload( $svg, 'doctor.png', 'image/png' ) );

        self::assertSame( 'rejected', $result['status'] );
        self::assertSame( [], $this->stored_files() );
    }

    public function test_empty_upload_is_rejected(): void {
        $result = $this->service->store_upload( 1, $this->upload( '', 'doctor.png', 'image/png' ) );

        self::assertSame( 'rejected', $result['status'] );
        self::assertSame( [], $this->stored_files() );
    }

    public function test_upload_above_two_megabytes_is_rejected(): void {
        $big  = self::bytes( self::PNG_120 ) . str_repeat( "\0", ClinicianPhotoService::MAX_BYTES );
        $result = $this->service->store_upload( 1, $this->upload( $big, 'doctor.png', 'image/png' ) );

        self::assertSame( 'rejected', $result['status'] );
        self::assertSame( [], $this->stored_files() );
    }

    public function test_a_missing_file_field_is_not_an_error(): void {
        $result = $this->service->store_upload( 1, [ 'name' => '', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE ] );

        self::assertSame( 'absent', $result['status'] );
        self::assertSame( '', $result['error'] );
    }

    // ================= ابعاد =================

    public function test_sides_below_one_hundred_pixels_are_rejected(): void {
        $result = $this->service->store_bytes( 1, $this->png_with_sides( 50, 50 ) );

        self::assertSame( 'rejected', $result['status'] );
        self::assertSame( [], $this->stored_files() );
    }

    public function test_sides_above_four_thousand_pixels_are_rejected(): void {
        foreach ( [ [ 5000, 120 ], [ 120, 5000 ] ] as [ $width, $height ] ) {
            $result = $this->service->store_bytes( 1, $this->png_with_sides( $width, $height ) );
            self::assertSame( 'rejected', $result['status'], 'ضلعِ بیش از ۴۰۰۰ پیکسل: ' . $width . '×' . $height );
        }
        self::assertSame( [], $this->stored_files() );
    }

    public function test_bounds_are_inclusive_at_one_hundred_and_four_thousand(): void {
        foreach ( [ [ 100, 100 ], [ 4000, 120 ] ] as [ $width, $height ] ) {
            $result = $this->service->store_bytes( 1, $this->png_with_sides( $width, $height ) );
            self::assertSame( 'stored', $result['status'], 'مرزِ مجاز: ' . $width . '×' . $height );
        }
    }

    // ================= گاردِ کلید و حذف =================

    public function test_key_guard_rejects_foreign_clinic_and_traversal(): void {
        $png    = self::bytes( self::PNG_120 );
        $stored = $this->service->store_bytes( 1, $png );
        $key    = $stored['key'];
        self::assertTrue( ClinicianPhotoService::key_belongs_to( 1, $key ) );

        self::assertFalse( ClinicianPhotoService::key_belongs_to( 2, $key ), 'کلیدِ درمانگاهِ ۱ برای درمانگاهِ ۲ مجاز نیست' );
        self::assertNull( $this->service->read( 2, $key ) );
        self::assertFalse( $this->service->delete_key( 2, $key ) );
        self::assertSame( $png, $this->service->read( 1, $key ), 'رد شدنِ درمانگاهِ دیگر نباید فایل را حذف کند' );

        foreach ( [ '1/../2/ab/x.png', '1/ab/' . str_repeat( 'a', 32 ) . '.php', '', '1/ab/short.png' ] as $bad ) {
            self::assertFalse( ClinicianPhotoService::key_belongs_to( 1, $bad ), 'کلیدِ نامعتبر: ' . $bad );
        }
    }

    public function test_read_and_delete_roundtrip(): void {
        $png    = self::bytes( self::PNG_120 );
        $stored = $this->service->store_bytes( 1, $png );

        self::assertSame( $png, $this->service->read( 1, $stored['key'] ) );
        self::assertTrue( $this->service->delete_key( 1, $stored['key'] ) );
        self::assertNull( $this->service->read( 1, $stored['key'] ) );
        self::assertSame( [], $this->stored_files() );
    }

    public function test_store_refuses_an_invalid_clinic(): void {
        $result = $this->service->store_bytes( 0, self::bytes( self::PNG_120 ) );

        self::assertSame( 'rejected', $result['status'] );
    }

    // ================= دایرهٔ حرفِ اول =================

    public function test_initial_skips_the_doctor_title(): void {
        self::assertSame( 'س', ClinicianPhotoService::initial( 'دکتر سارا احمدی' ) );
        self::assertSame( 'س', ClinicianPhotoService::initial( 'سارا احمدی' ) );
        self::assertSame( 'د', ClinicianPhotoService::initial( 'دکترزاده' ), 'واژهٔ نام که فقط با همان حروف شروع می‌شود دست‌نخورده است' );
        self::assertSame( 'S', ClinicianPhotoService::initial( 'Dr. Smith' ) );
        self::assertSame( 'پ', ClinicianPhotoService::initial( '' ) );
        self::assertSame( 'پ', ClinicianPhotoService::initial( null ) );
    }

    // ================= بدونِ GD / Imagick =================

    public function test_service_source_does_not_reach_for_gd_or_imagick(): void {
        $source = (string) file_get_contents( dirname( __DIR__, 4 ) . '/src/Application/Clinic/ClinicianPhotoService.php' );
        self::assertNotSame( '', $source );

        foreach ( [ 'imagecreate', 'imagecopy', 'imagescale', 'imagejpeg', 'imagepng', 'imagewebp', 'new Imagick', 'imagick_' ] as $needle ) {
            self::assertStringNotContainsString( $needle, $source, 'کد نباید به GD/Imagick تکیه کند: ' . $needle );
        }
    }

    /**
     * فایل‌های نوشته‌شده روی دیسکِ موقت (برای اثباتِ «رد شدن = بدونِ نوشتن»).
     *
     * @return list<string>
     */
    private function stored_files(): array {
        if ( ! is_dir( $this->root ) ) {
            return [];
        }
        // گاردهای ریشه (.htaccess / web.config / index.php / README) را
        // `LocalFileStorage::ensure_ready()` می‌نویسد؛ آن‌ها بخشی از خودِ ریشه‌اند
        // و «فایلِ ذخیره‌شده» شمرده نمی‌شوند.
        $guards = [ '.htaccess', 'web.config', 'index.php', 'README-SECURITY.txt' ];
        $files  = [];
        $it     = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ) );
        foreach ( $it as $entry ) {
            if ( $entry->isFile() && ! in_array( $entry->getBasename(), $guards, true ) ) {
                $files[] = $entry->getPathname();
            }
        }
        sort( $files );

        return $files;
    }
}
