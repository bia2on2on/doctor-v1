<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Application\Clinic\ClinicianPhotoService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\ClinicianRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * عکسِ پزشک (D10) — مزرعهٔ واقعی: مهاجرت، مخزن، مسیر عمومی و فرم مدیریت.
 *
 * فایل‌های این تست در پوشهٔ موقتِ خودش (Settingِ `files.storage_path` همان
 * درمانگاه) نوشته می‌شوند و در tearDown پاک می‌شوند؛ هیچ مسیرِ ثابتی، هیچ
 * Optionِ سراسری و هیچ فایلِ مشترکی دست‌کاری نمی‌شود (Lesson 948).
 */
final class ClinicianPhotoTest extends WP_UnitTestCase
{
    /** PNG معتبرِ ۱۲۰×۱۲۰. */
    private const PNG_120 = 'iVBORw0KGgoAAAANSUhEUgAAAHgAAAB4CAIAAAC2BqGFAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAB0UlEQVR4nO3bQUrDYBRF4VdxMbolHbg1Hbgmt+OgUAQVaZP/3Is5Z1goST4umSQ5PTy9jq3vLn0CR0loKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGhhIYSGkpoKKGh7tMncEUf7y/ff3x8fuPP5IZO5R90/oj7W83ovdBXEX+tk7v0Hn2z8sb/rqtu0TsyVU27a9H7jrFq2kXQK1x6rFug14mUWFdAr7ZosK6APkJ5aGZu8VGHocnrz1rnF32QktD8xIKjdtFQQkMJDRWDTt0uU8d10VBCQwkNJTSU0FBCQ8WgUw/0Usd10VBCQwkNlYTmb5fBNz1cNFQYmpxY9sWl/KKZ64+/HpaHPkgV0KvnFp/zlEDPSosG5emBnjUiJcpTBT17u/QoT+GL6Oc2PtmrIj7XtehLW6QKlad20Zf8KiuQ3xna35Xeo/9fQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkMJDSU0lNBQQkN9AqrHVPuODl0jAAAAAElFTkSuQmCC';

    /** متنِ یک فایلِ غیرتصویری با نامِ گمراه‌کننده. */
    private const NOT_AN_IMAGE = 'this is not a picture, only text pretending to be one';

    private int $orgId = 0;
    private int $clinicId = 0;
    private int $otherClinicId = 0;
    private int $adminId = 0;
    private int $otherAdminId = 0;
    private int $locMain = 0;
    private int $locOther = 0;

    /** ریشهٔ ذخیرهٔ همین تست. */
    private string $root = '';

    /** فایل‌های موقتی که خودِ تست ساخته است. */
    private array $temps = [];

    /** @var callable|null */
    private $redirectEscape = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();

        $this->root = sys_get_temp_dir() . '/cpms-photo-int-' . bin2hex( random_bytes( 6 ) );
        mkdir( $this->root, 0700, true );

        $this->orgId          = $this->createOrganization();
        $this->clinicId       = $this->createClinic( 'A' );
        $this->otherClinicId  = $this->createClinic( 'B' );
        $this->locMain        = $this->createLocation( $this->clinicId, 'A1' );
        $this->locOther       = $this->createLocation( $this->otherClinicId, 'B1' );

        App::settingsFactory()->forClinic( $this->clinicId )->set( 'files.storage_path', $this->root . '/A' );
        App::settingsFactory()->forClinic( $this->otherClinicId )->set( 'files.storage_path', $this->root . '/B' );

        $this->adminId      = self::factory()->user->create( [ 'role' => 'administrator' ] );
        $this->otherAdminId = self::factory()->user->create( [ 'role' => 'administrator' ] );
        cpms_test_seed_membership( $this->adminId, $this->clinicId, 'cpms_manager' );
        cpms_test_seed_membership( $this->otherAdminId, $this->otherClinicId, 'cpms_manager' );
        wp_set_current_user( $this->adminId );
    }

    protected function tearDown(): void
    {
        $this->removeRedirectEscape();
        $_POST    = [];
        $_GET     = [];
        $_REQUEST = [];
        $_FILES   = [];
        delete_transient( 'cpms_clinic_notice' );
        wp_set_current_user( 0 );
        App::resetScope();

        foreach ( $this->temps as $temp ) {
            @unlink( $temp );
        }
        $this->temps = [];

        $this->remove_tree( $this->root );

        parent::tearDown();
    }

    // ================= مهاجرت و مخزن =================

    public function test_migration_adds_one_nullable_column_and_adds_no_table(): void
    {
        $db     = App::db();
        $column = $db->fetchRow( 'SHOW COLUMNS FROM ' . $db->table( 'cpms_clinicians' ) . " LIKE 'photo_key'" );

        self::assertIsArray( $column, 'ستونِ photo_key باید وجود داشته باشد' );
        self::assertSame( 'varchar(190)', strtolower( (string) $column['Type'] ) );
        self::assertSame( 'YES', strtoupper( (string) $column['Null'] ) );
        self::assertNull( $column['Default'] );

        self::assertSame( '2026_12_26_0041', App::migrations()->currentVersion() );
        self::assertSame( [], App::migrations()->migrate(), 'اجرای دوبارهٔ مهاجرت‌ها تغییری نمی‌دهد' );

        $tables = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s AND table_name NOT IN (%s,%s,%s,%s)',
            [ $db->dbPrefix() . 'cpms\_%', $db->table( 'cpms_manager_requests' ), $db->table( 'cpms_building_totals_grants' ), $db->table( 'cpms_building_staff_requests' ), $db->table( 'cpms_building_finance_consents' ) ]
        );
        // 0041 (F1) adds exactly one durable cpms_refunds table; the count
        // excludes the same four non-schema tables as before.
        self::assertSame( 65, $tables, 'شمارِ جدول‌های cpms نباید تغییر کند' );
    }

    public function test_repository_persists_and_clears_the_photo_key_within_the_clinic(): void
    {
        $repo = new ClinicianRepository( App::db() );
        $id   = $repo->create( $this->clinicId, [ 'full_name' => 'دکتر عکس‌دار' ] );
        $key  = $this->store_photo( $this->clinicId );

        self::assertSame( 1, $repo->updateForClinic( $id, $this->clinicId, [ 'photo_key' => $key ], true ) );
        self::assertSame( $key, (string) $repo->find( $id )['photo_key'] );

        // درمانگاهِ دیگر: هیچ ردیفی جهش نمی‌کند و مقدار دست‌نخورده می‌ماند.
        self::assertSame( 0, $repo->updateForClinic( $id, $this->otherClinicId, [ 'photo_key' => null ] ) );
        self::assertSame( $key, (string) $repo->find( $id )['photo_key'] );

        self::assertSame( 1, $repo->updateForClinic( $id, $this->clinicId, [ 'photo_key' => null ], true ) );
        self::assertNull( $repo->find( $id )['photo_key'] );
    }

    // ================= مسیرِ عمومی =================

    public function test_public_route_serves_the_stored_bytes_with_safe_headers(): void
    {
        $clinicianId = $this->clinician_with_photo();

        $response = $this->get_photo( $this->clinicId, $clinicianId );

        self::assertSame( 200, $response->get_status() );
        self::assertSame( self::png(), $response->get_data(), 'بدنه دقیقاً همان بایت‌های ذخیره‌شده است' );

        $headers = $response->get_headers();
        self::assertSame( 'image/png', $headers['Content-Type'] ?? null, 'نوعِ محتوا از محتوای تأییدشده' );
        self::assertSame( 'nosniff', $headers['X-Content-Type-Options'] ?? null );
        self::assertSame( 'public, max-age=300', $headers['Cache-Control'] ?? null );
        self::assertSame( (string) strlen( self::png() ), $headers['Content-Length'] ?? null );
        self::assertArrayNotHasKey( 'Content-Disposition', $headers, 'عکس درون‌خطی نمایش داده می‌شود، نه دانلود' );
    }

    public function test_public_route_answers_the_same_404_for_every_denial(): void
    {
        $withPhoto    = $this->clinician_with_photo();
        $withoutPhoto = ( new ClinicianRepository( App::db() ) )->create( $this->clinicId, [ 'full_name' => 'دکتر بی‌عکس' ] );
        $inactive     = $this->clinician_with_photo( 0 );

        // کلید در DB هست ولی فایل روی دیسک نیست.
        $repo      = new ClinicianRepository( App::db() );
        $missing   = $repo->create( $this->clinicId, [ 'full_name' => 'دکتر فایل‌گم‌شده' ] );
        $orphanKey = $this->store_photo( $this->clinicId );
        $repo->updateForClinic( $missing, $this->clinicId, [ 'photo_key' => $orphanKey ], true );
        ( new ClinicianPhotoService( $this->resolver( $this->clinicId ) ) )->delete_key( $this->clinicId, $orphanKey );

        $cases = [
            'بدونِ عکس'          => [ $this->clinicId, $withoutPhoto ],
            'درمانگاهِ دیگر'      => [ $this->otherClinicId, $withPhoto ],
            'پزشکِ غیرفعال'      => [ $this->clinicId, $inactive ],
            'فایلِ گم‌شده'        => [ $this->clinicId, $missing ],
            'پزشکِ ناموجود'      => [ $this->clinicId, 999999 ],
        ];

        $fingerprints = [];
        foreach ( $cases as $label => [ $clinicId, $clinicianId ] ) {
            $response = $this->get_photo( $clinicId, $clinicianId );
            self::assertSame( 404, $response->get_status(), 'رد باید ۴۰۴ باشد: ' . $label );

            $data = $response->get_data();
            self::assertIsArray( $data, 'پاسخِ رد Envelope است، نه بایتِ فایل: ' . $label );
            $fingerprints[ $label ] = [ $data['code'] ?? null, $data['message'] ?? null, $data['data']['status'] ?? null ];
            self::assertStringNotContainsString( $this->root, (string) wp_json_encode( $data ), 'هیچ جزئیاتِ مسیر در رد نیست: ' . $label );
        }

        self::assertCount( 1, array_unique( array_map( 'wp_json_encode', $fingerprints ) ), 'همهٔ ردها یک اثرِ انگشت دارند' );
    }

    public function test_public_route_ignores_any_path_shaped_argument(): void
    {
        $clinicianId = $this->clinician_with_photo();
        $decoy       = $this->root . '/A/decoy-secret.txt';
        if ( ! is_dir( dirname( $decoy ) ) ) {
            mkdir( dirname( $decoy ), 0700, true );
        }
        file_put_contents( $decoy, 'DECOY-CONTENT-MUST-NOT-BE-SERVED' );

        $request = new WP_REST_Request( 'GET', '/clinic/v1/public/clinics/' . $this->clinicId . '/clinicians/' . $clinicianId . '/photo' );
        $request->set_query_params(
            [
                'path' => '../../decoy-secret.txt',
                'file' => 'decoy-secret.txt',
                'key'  => 'A/decoy-secret.txt',
            ]
        );
        $response = rest_do_request( $request );

        self::assertSame( 200, $response->get_status() );
        self::assertStringNotContainsString( 'DECOY-CONTENT-MUST-NOT-BE-SERVED', (string) $response->get_data(), 'مسیرِ درخواست هیچ فایلی از پوشه انتخاب نمی‌کند' );

        // تنها یک مسیرِ عمومی با نامِ photo وجود دارد و فقط GET است.
        $matches = [];
        foreach ( array_keys( rest_get_server()->get_routes() ) as $path ) {
            if ( str_contains( (string) $path, '/public/' ) && str_contains( (string) $path, '/photo' ) ) {
                $matches[] = (string) $path;
            }
        }
        self::assertSame(
            [ '/clinic/v1/public/clinics/(?P<clinic_id>\d+)/clinicians/(?P<id>\d+)/photo' ],
            $matches,
            'یک مسیرِ عمومیِ عکس، بدونِ پارامترِ مسیرِ فایل'
        );
    }

    // ================= فرمِ مدیریت =================

    public function test_form_creates_replaces_and_removes_the_photo_file(): void
    {
        $clinicianId = $this->create_through_form( self::png() );
        $firstKey    = (string) App::db()->fetchValue(
            'SELECT photo_key FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE id = %d',
            [ $clinicianId ]
        );
        self::assertNotSame( '', $firstKey, 'فرمِ ایجاد، عکس را روی ردیف می‌نشاند' );
        self::assertFileExists( $this->root . '/A/' . $firstKey );

        // جایگزینی: کلید عوض می‌شود و فایلِ قبلی حذف می‌گردد.
        $notice = $this->submit_form( $clinicianId, self::png() );
        self::assertSame( 'پروفایل پزشک ذخیره شد.', $notice );

        $secondKey = (string) App::db()->fetchValue(
            'SELECT photo_key FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE id = %d',
            [ $clinicianId ]
        );
        self::assertNotSame( $firstKey, $secondKey, 'جایگزینی کلیدِ تازه می‌سازد' );
        self::assertFileExists( $this->root . '/A/' . $secondKey );
        self::assertFileDoesNotExist( $this->root . '/A/' . $firstKey, 'فایلِ قبلی پس از جایگزینی می‌رود' );

        // برداشتنِ عکس: ستون NULL و فایل حذف می‌شود.
        $notice = $this->submit_form( $clinicianId, null, true );
        self::assertSame( 'پروفایل پزشک ذخیره شد.', $notice );
        self::assertNull(
            App::db()->fetchValue(
                'SELECT photo_key FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE id = %d',
                [ $clinicianId ]
            )
        );
        self::assertFileDoesNotExist( $this->root . '/A/' . $secondKey );
    }

    public function test_form_rejects_a_non_image_and_writes_nothing(): void
    {
        $clinicianId = $this->create_through_form( self::png() );
        $keyBefore   = (string) App::db()->fetchValue(
            'SELECT photo_key FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE id = %d',
            [ $clinicianId ]
        );

        $notice = $this->submit_form( $clinicianId, self::NOT_AN_IMAGE );

        self::assertStringStartsWith( 'خطا', $notice, 'پیامِ فارسیِ رد برای اپراتور: ' . $notice );
        self::assertSame(
            $keyBefore,
            (string) App::db()->fetchValue(
                'SELECT photo_key FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE id = %d',
                [ $clinicianId ]
            ),
            'رد شدن، کلیدِ ذخیره‌شده را تغییر نمی‌دهد'
        );
        self::assertFileExists( $this->root . '/A/' . $keyBefore, 'عکسِ قبلی پس از رد شدن سالم می‌ماند' );
    }

    public function test_a_manager_of_another_clinic_cannot_attach_a_photo(): void
    {
        $clinicianId = $this->create_through_form( self::png() );
        $keyBefore   = (string) App::db()->fetchValue(
            'SELECT photo_key FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE id = %d',
            [ $clinicianId ]
        );

        wp_set_current_user( $this->otherAdminId );
        $notice = $this->submit_form( $clinicianId, self::png(), false, $this->otherClinicId );

        self::assertStringStartsWith( 'خطا', $notice, 'مدیرِ درمانگاهِ دیگر رد می‌شود: ' . $notice );
        self::assertSame(
            $keyBefore,
            (string) App::db()->fetchValue(
                'SELECT photo_key FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE id = %d',
                [ $clinicianId ]
            ),
            'هیچ جهشی روی ردیفِ درمانگاهِ دیگر انجام نشد'
        );
    }

    public function test_a_post_without_a_valid_nonce_is_refused(): void
    {
        $clinicianId = $this->create_through_form( self::png() );

        $this->installRedirectEscape();
        $_POST                       = $this->stage_post( $clinicianId, null, true );
        $_REQUEST                    = $_POST;
        $_REQUEST['_wpnonce']        = 'not-a-nonce';

        try {
            $this->expectException( \WPDieException::class );
            ClinicianAdminPage::saveClinician();
        } finally {
            $this->removeRedirectEscape();
        }
    }

    // ================= ابزار =================

    /** بایت‌های واقعیِ PNG (فیکسچر به‌صورت base64 نگه داشته می‌شود). */
    private static function png(): string
    {
        return (string) base64_decode( self::PNG_120, true );
    }

    private function store_photo( int $clinicId ): string
    {
        $result = ( new ClinicianPhotoService( $this->resolver( $clinicId ) ) )
            ->store_bytes( $clinicId, self::png() );
        self::assertSame( 'stored', $result['status'], 'precondition: the photo is stored: ' . $result['error'] );

        return (string) $result['key'];
    }

    /**
     * @return callable(int): \ClinicCore\Infrastructure\Storage\LocalFileStorage
     */
    private function resolver( int $clinicId ): callable
    {
        $root = $this->root;

        return static function ( int $id ) use ( $clinicId, $root ): \ClinicCore\Infrastructure\Storage\LocalFileStorage {
            $base = ( $id === $clinicId ? $root . '/A' : $root . '/B' );

            return new \ClinicCore\Infrastructure\Storage\LocalFileStorage( $base );
        };
    }

    private function clinician_with_photo( int $active = 1 ): int
    {
        $repo = new ClinicianRepository( App::db() );
        $id   = $repo->create(
            $this->clinicId,
            [
                'full_name' => 'دکتر عکس‌دار ' . bin2hex( random_bytes( 3 ) ),
                'is_active' => $active,
            ]
        );
        $repo->updateForClinic( $id, $this->clinicId, [ 'photo_key' => $this->store_photo( $this->clinicId ) ], true );

        return $id;
    }

    private function get_photo( int $clinicId, int $clinicianId ): WP_REST_Response
    {
        $request  = new WP_REST_Request( 'GET', '/clinic/v1/public/clinics/' . $clinicId . '/clinicians/' . $clinicianId . '/photo' );
        $response = rest_do_request( $request );
        self::assertInstanceOf( WP_REST_Response::class, $response );

        return $response;
    }

    private function create_through_form( string $content ): int
    {
        $notice = $this->submit_form( 0, $content );
        self::assertStringContainsString( 'پزشک ثبت شد', $notice, 'فرمِ ایجاد پزشک: ' . $notice );

        return (int) App::db()->fetchValue(
            'SELECT MAX(id) FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d',
            [ $this->clinicId ]
        );
    }

    /**
     * @param string|null $content محتوای عکس؛ null یعنی فایلی فرستاده نمی‌شود.
     */
    private function submit_form( int $clinicianId, ?string $content, bool $remove = false, ?int $clinicId = null ): string
    {
        $this->installRedirectEscape();
        try {
            $_POST    = $this->stage_post( $clinicianId, $content, $remove, $clinicId );
            $_REQUEST = $_POST;
            $_REQUEST['_wpnonce'] = wp_create_nonce( 'cpms_clinician_save' );
            $_FILES   = $content === null ? [] : [ 'cpms_photo' => $this->staged_file( $content ) ];
            delete_transient( 'cpms_clinic_notice' );

            ClinicianAdminPage::saveClinician();
        } catch ( P3S6RedirectExitSimulatedException $e ) {
            unset( $e );
        } finally {
            $this->removeRedirectEscape();
            $_FILES = [];
        }

        return (string) get_transient( 'cpms_clinic_notice' );
    }

    /**
     * @return array<string, mixed>
     */
    private function stage_post( int $clinicianId, ?string $content, bool $remove, ?int $clinicId = null ): array
    {
        $target = $clinicId ?? $this->clinicId;
        $post   = [
            'clinic_id'    => (string) $target,
            'full_name'    => 'دکتر فرمِ عکس ' . ( $clinicianId > 0 ? (string) $clinicianId : 'نو' ),
            'specialty'    => '',
            'room'         => '',
            'wp_user_id'   => '0',
            'location_ids' => [ (string) ( $target === $this->clinicId ? $this->locMain : $this->locOther ) ],
        ];
        if ( $clinicianId > 0 ) {
            $post['clinician_id'] = (string) $clinicianId;
        }
        if ( $remove ) {
            $post['cpms_photo_remove'] = '1';
        }

        return $post;
    }

    /**
     * @return array{name: string, type: string, tmp_name: string, size: int, error: int}
     */
    private function staged_file( string $content, string $name = 'doctor.jpg' ): array
    {
        $temp          = sys_get_temp_dir() . '/cpms-photo-upload-' . bin2hex( random_bytes( 6 ) );
        file_put_contents( $temp, $content );
        $this->temps[] = $temp;

        return [
            'name'     => $name,
            'type'     => 'image/jpeg',
            'tmp_name' => $temp,
            'size'     => strlen( $content ),
            'error'    => UPLOAD_ERR_OK,
        ];
    }

    private function installRedirectEscape(): void
    {
        $escape = static function ( string $url ): string {
            throw new P3S6RedirectExitSimulatedException( 'wp_redirect intercepted (exit simulated): ' . $url );
        };
        add_filter( 'wp_redirect', $escape, 1 );
        $this->redirectEscape = $escape;
    }

    private function removeRedirectEscape(): void
    {
        if ( $this->redirectEscape !== null ) {
            remove_filter( 'wp_redirect', $this->redirectEscape, 1 );
            $this->redirectEscape = null;
        }
    }

    private function remove_tree( string $path ): void
    {
        if ( $path === '' || ! is_dir( $path ) ) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ( $it as $entry ) {
            $entry->isDir() && ! $entry->isLink() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
        }
        @rmdir( $path );
    }

    private function createOrganization(): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex( random_bytes( 5 ) );
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at)
                 VALUES (%s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'D10 Org ' . $unique,
                'd10-org-' . $unique,
                $now,
                $now
            )
        );
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan( 0, $id, 'precondition: organization inserted (' . $wpdb->last_error . ')' );

        return $id;
    }

    private function createClinic( string $tag ): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex( random_bytes( 4 ) );
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics
                     (organization_id, name, slug, timezone, created_at, updated_at)
                 VALUES (%d, %s, %s, "UTC", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->orgId,
                'D10 Clinic ' . $tag . ' ' . $unique,
                'd10-clinic-' . strtolower( $tag ) . '-' . $unique,
                $now,
                $now
            )
        );
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan( 0, $id, 'precondition: clinic inserted (' . $wpdb->last_error . ')' );

        return $id;
    }

    private function createLocation( int $clinicId, string $tag ): int
    {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex( random_bytes( 4 ) );
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_locations
                     (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
                 VALUES (%d, %s, %s, "UTC", 1, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                'D10 Loc ' . $tag . ' ' . $unique,
                'd10-loc-' . strtolower( $tag ) . '-' . $unique,
                $now,
                $now
            )
        );
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan( 0, $id, 'precondition: location inserted (' . $wpdb->last_error . ')' );

        return $id;
    }
}
