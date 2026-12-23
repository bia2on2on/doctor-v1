<?php

declare(strict_types=1);

namespace ClinicCore\Application\Clinic;

use Closure;
use ClinicCore\Domain\Clinical\DoctorDisplayName;
use ClinicCore\Infrastructure\Storage\LocalFileStorage;

/**
 * عکسِ پروفایل پزشک — اعتبارسنجی، ذخیره و حذف.
 *
 * قواعد (تصمیمِ مالک D10):
 *  - نوع فایل فقط از **محتوا** تعیین می‌شود: امضای بایتی (magic bytes) و سپس
 *    `getimagesizefromstring()` — نامِ فایلِ آپلودشده و نوعِ اعلام‌شدهٔ مرورگر
 *    هیچ نقشی ندارند. پسوندِ ذخیره هم از همین تشخیص می‌آید.
 *  - فقط JPEG / PNG / WebP؛ سقف ۲ مگابایت؛ ضلع کوچک ۱۰۰ و ضلع بزرگ ۴۰۰۰ پیکسل.
 *  - بدونِ GD و بدونِ Imagick: هیچ تصویری دوباره کدگذاری یا تغییر اندازه
 *    نمی‌شود؛ بایت‌های اصلی روی دیسک می‌مانند. `getimagesizefromstring()` بخشی
 *    از هستهٔ PHP است و به هیچ افزونه‌ای نیاز ندارد.
 *  - فایل در همان ریشهٔ محافظت‌شدهٔ فایل‌های بالینی
 *    (`{clinic-files}/{clinic_id}/{xx}/{random}.{ext}`) و بیرون از DocumentRoot
 *    ذخیره می‌شود؛ DB فقط کلیدِ نسبی را نگه می‌دارد.
 *  - نامِ ذخیره‌شده تصادفی است (`LocalFileStorage::store()`)، پس نامِ ارسالی
 *    کاربر هرگز به مسیر تبدیل نمی‌شود.
 */
final class ClinicianPhotoService {

    /** سقفِ حجم — ۲ مگابایت. */
    public const MAX_BYTES = 2097152;

    /** کمترین و بیشترین ضلعِ مجاز (پیکسل). */
    public const MIN_SIDE = 100;
    public const MAX_SIDE = 4000;

    /** سقفِ طولِ کلید در ستون `photo_key VARCHAR(190)`. */
    public const KEY_MAX_LENGTH = 190;

    /** کلیدهای پذیرفته‌شده: تشخیصِ محتوا → پسوند و MIME. */
    private const TYPES = [
        'jpg'  => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
    ];

    /** @var Closure(int): LocalFileStorage */
    private readonly Closure $storage_resolver;

    /**
     * @param Closure(int): LocalFileStorage $storage_resolver ریشهٔ ذخیرهٔ یک
     *        Clinicِ **صریح** را در زمانِ عملیات حل می‌کند (الگوی
     *        `MedicalFileService`: Settingِ `files.storage_path` تغییرپذیر است).
     */
    public function __construct( Closure $storage_resolver ) {
        $this->storage_resolver = $storage_resolver;
    }

    // ================= اعتبارسنجی =================

    /**
     * بازرسیِ محتوای یک تصویر — بدونِ هیچ نوشتنی.
     *
     * ترتیب: امضای بایتی، سپس `getimagesizefromstring()`. هر دو باید یک نوع را
     * تأیید کنند؛ اختلاف یعنی تصویرِ دست‌کاری‌شده و درخواست رد می‌شود.
     *
     * @return array{extension: string, mime: string, width: int, height: int}|null
     *         null یعنی «تصویرِ مجاز نیست» یا «ابعاد خارج از محدوده».
     */
    public static function inspect( string $bytes ): ?array {
        if ( $bytes === '' || strlen( $bytes ) > self::MAX_BYTES ) {
            return null;
        }

        $sig = self::signature_extension( $bytes );
        if ( $sig === null ) {
            return null;
        }

        $info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken image is an expected input here, reported as a rejection, not a warning.
        if ( ! is_array( $info ) ) {
            return null;
        }

        $width  = (int) ( $info[0] ?? 0 );
        $height = (int) ( $info[1] ?? 0 );
        if ( $width < self::MIN_SIDE || $height < self::MIN_SIDE ) {
            return null;
        }
        if ( $width > self::MAX_SIDE || $height > self::MAX_SIDE ) {
            return null;
        }

        $type = (int) ( $info[2] ?? 0 );
        $map  = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_WEBP => 'webp',
        ];
        if ( ! isset( $map[ $type ] ) || $map[ $type ] !== $sig ) {
            return null;
        }

        return [
            'extension' => $sig,
            'mime'      => self::TYPES[ $sig ],
            'width'     => $width,
            'height'    => $height,
        ];
    }

    /**
     * پسوند بر اساسِ امضای بایتی — تطابقِ «نوعِ اعلام‌شده» هرگز ورودی نیست.
     *
     * @return string|null 'jpg' | 'png' | 'webp'
     */
    private static function signature_extension( string $bytes ): ?string {
        if ( strlen( $bytes ) >= 3 && substr( $bytes, 0, 3 ) === "\xFF\xD8\xFF" ) {
            return 'jpg';
        }
        if ( strlen( $bytes ) >= 8 && substr( $bytes, 0, 8 ) === "\x89PNG\r\n\x1A\n" ) {
            return 'png';
        }
        if ( strlen( $bytes ) >= 12 && substr( $bytes, 0, 4 ) === 'RIFF' && substr( $bytes, 8, 4 ) === 'WEBP' ) {
            return 'webp';
        }

        return null;
    }

    // ================= ذخیره =================

    /**
     * ذخیرهٔ یک آپلود از `$_FILES` پس از اعتبارسنجیِ محتوا.
     *
     * `status` سه حالت دارد تا مسیرِ فرم میانِ «فایلی نفرستادند» (فیلد خالی —
     * خطا نیست) و «فرستادند ولی رد شد» (پیامِ فارسی) تفاوت بگذارد.
     *
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $file
     * @return array{status: string, key: string, error: string}
     */
    public function store_upload( int $clinic_id, array $file ): array {
        $absent = [ 'status' => 'absent', 'key' => '', 'error' => '' ];
        $tmp    = (string) ( $file['tmp_name'] ?? '' );
        $error  = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );

        if ( $error === UPLOAD_ERR_NO_FILE && $tmp === '' ) {
            return $absent;
        }
        if ( $tmp === '' || ( ! is_uploaded_file( $tmp ) && ! is_file( $tmp ) ) ) {
            return [ 'status' => 'rejected', 'key' => '', 'error' => 'فایلی برای بارگذاری دریافت نشد؛ دوباره تلاش کنید.' ];
        }
        if ( $error !== UPLOAD_ERR_OK ) {
            return [
                'status' => 'rejected',
                'key'    => '',
                'error'  => $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                    ? 'حجم عکس نباید بیشتر از ۲ مگابایت باشد.'
                    : 'بارگذاری عکس ناموفق بود؛ دوباره تلاش کنید.',
            ];
        }

        $size = (int) ( $file['size'] ?? 0 );
        if ( $size <= 0 ) {
            return [ 'status' => 'rejected', 'key' => '', 'error' => 'فایل خالی است؛ یک عکس واقعی انتخاب کنید.' ];
        }
        if ( $size > self::MAX_BYTES ) {
            return [ 'status' => 'rejected', 'key' => '', 'error' => 'حجم عکس نباید بیشتر از ۲ مگابایت باشد.' ];
        }

        $bytes = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temporary upload file, not a remote request.
        if ( $bytes === false || $bytes === '' ) {
            return [ 'status' => 'rejected', 'key' => '', 'error' => 'خواندن فایل ممکن نشد؛ دوباره تلاش کنید.' ];
        }

        return $this->store_bytes( $clinic_id, $bytes );
    }

    /**
     * ذخیرهٔ بایت‌های تأییدشده — تنها مسیرِ نوشتن روی دیسک.
     *
     * @return array{status: string, key: string, error: string}
     */
    public function store_bytes( int $clinic_id, string $bytes ): array {
        $rejected = static fn ( string $message ): array => [ 'status' => 'rejected', 'key' => '', 'error' => $message ];

        if ( $clinic_id <= 0 ) {
            return $rejected( 'عکس برای مطب نامعتبر ذخیره نمی‌شود.' );
        }
        if ( strlen( $bytes ) > self::MAX_BYTES ) {
            return $rejected( 'حجم عکس نباید بیشتر از ۲ مگابایت باشد.' );
        }
        if ( $bytes === '' ) {
            return $rejected( 'فایل خالی است؛ یک عکس واقعی انتخاب کنید.' );
        }

        $signature = self::signature_extension( $bytes );
        $info      = self::inspect( $bytes );
        if ( $info === null ) {
            if ( $signature === null ) {
                return $rejected( 'فقط عکس JPEG، PNG یا WebP پذیرفته می‌شود؛ نوع فایل از محتوای آن تشخیص داده می‌شود.' );
            }

            return $rejected( 'ابعاد عکس باید بین ۱۰۰ و ۴۰۰۰ پیکسل باشد و تصویر باید سالم باشد.' );
        }

        try {
            $key = $this->storage_for( $clinic_id )->store( $bytes, $clinic_id, $info['extension'] );
        } catch ( \Throwable $e ) {
            unset( $e );

            return $rejected( 'ذخیرهٔ عکس ممکن نشد؛ با مدیر سامانه تماس بگیرید.' );
        }

        if ( strlen( $key ) > self::KEY_MAX_LENGTH ) {
            $this->delete_key( $clinic_id, $key );

            return $rejected( 'کلیدِ ذخیرهٔ عکس بیش از حد بلند است.' );
        }

        return [ 'status' => 'stored', 'key' => $key, 'error' => '' ];
    }

    // ================= خواندن و حذف =================

    /**
     * بایت‌های عکسِ یک Clinic، یا null (نبودِ ردیف روی دیسک = ۴۰۴ سرویس).
     */
    public function read( int $clinic_id, string $key ): ?string {
        if ( $clinic_id <= 0 || ! self::key_belongs_to( $clinic_id, $key ) ) {
            return null;
        }

        return $this->storage_for( $clinic_id )->read( $key );
    }

    /**
     * حذفِ فایلِ عکس (جایگزینی یا برداشتنِ عکس). نبودِ فایل خطا نیست.
     */
    public function delete_key( int $clinic_id, ?string $key ): bool {
        if ( $clinic_id <= 0 || $key === null || ! self::key_belongs_to( $clinic_id, $key ) ) {
            return false;
        }

        return $this->storage_for( $clinic_id )->delete( $key );
    }

    /**
     * آیا کلیدِ نسبی به همین Clinic تعلق دارد؟ فقط کلیدهایی که
     * `LocalFileStorage::store()` ساخته‌اند از این گارد می‌گذرند.
     */
    public static function key_belongs_to( int $clinic_id, string $key ): bool {
        if ( $clinic_id <= 0 || $key === '' || strlen( $key ) > self::KEY_MAX_LENGTH ) {
            return false;
        }
        if ( str_contains( $key, '..' ) || str_contains( $key, "\0" ) || str_contains( $key, '\\' ) ) {
            return false;
        }

        return preg_match( '#^' . preg_quote( (string) $clinic_id, '#' ) . '/[0-9a-f]{2}/[0-9a-f]{32}\.(?:jpg|png|webp)$#', $key ) === 1;
    }

    /**
     * MIMEِ تأییدشده برای هدرِ پاسخ — از همان بازرسیِ محتوا، نه از ستونِ DB.
     */
    public static function mime_type( string $bytes ): string {
        $info = self::inspect( $bytes );

        return $info === null ? 'application/octet-stream' : $info['mime'];
    }

    // ================= نمایش =================

    /**
     * آدرسِ خواندنیِ عمومیِ عکس — یک مسیرِ ثابت، بدونِ هیچ بخشی از کلیدِ فایل.
     */
    public static function photo_url( int $clinic_id, int $clinician_id ): string {
        return rest_url( 'clinic/v1/public/clinics/' . $clinic_id . '/clinicians/' . $clinician_id . '/photo' );
    }

    /**
     * حرفِ اولِ نام برای دایرهٔ جانشین («بدونِ عکس»).
     *
     * عنوانِ ابتدایی («دکتر»/«Dr») حذف می‌شود تا همهٔ کارت‌ها «د» نشان ندهند؛
     * بقیهٔ نام دست‌نخورده می‌ماند (قاعدهٔ `DoctorDisplayName`).
     */
    public static function initial( ?string $name ): string {
        $bare = DoctorDisplayName::with_title_or_fallback( $name );
        if ( DoctorDisplayName::starts_with_title( $bare ) ) {
            $rest     = (string) mb_substr( $bare, (int) mb_strlen( DoctorDisplayName::TITLE ) );
            $stripped = (string) preg_replace( '/^[\s\x{00A0}\x{200C}.]+/u', '', $rest );
            if ( $stripped !== '' ) {
                $bare = $stripped;
            }
        }
        if ( $bare === '' ) {
            return 'پ';
        }

        return (string) mb_substr( $bare, 0, 1 );
    }

    /**
     * ذخیره‌سازِ Clinicِ صریح — در زمانِ عملیات.
     */
    private function storage_for( int $clinic_id ): LocalFileStorage {
        return ( $this->storage_resolver )( $clinic_id );
    }
}
