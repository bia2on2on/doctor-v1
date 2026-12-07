<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestoreUserIdMap;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use WP_UnitTestCase;

/**
 * RESTORE-STEP2 — RestoreUserIdMap (نگاشت شناسهٔ کاربران وردپرس).
 *
 * build() پیش از هر نوشتن اعتبارسنجی می‌کند؛ این فایل سلول‌های سطح نقشه را دارد
 * (سلول‌های سطحِ loader در RestoreTableLoaderTest و RestoreAccountPreservationTest‌اند).
 * DDL اجرا نمی‌شود، پس withRealTables() لازم نیست.
 *
 * Reached guard / Fails without هر cell در docblock همان cell آمده است.
 */
final class RestoreUserIdMapTest extends WP_UnitTestCase {

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
    }

    /**
     * Cell old_user_id_now_belongs_to_someone_else — شناسهٔ قدیمیِ یک کاربر
     * غیرمدیر اکنون به شخصِ دیگری در هدف تعلق دارد: RESTORE_USER_ID_COLLISION،
     * صفر نوشتن، و ردیفِ کاربرِ هدف دست‌نخورده.
     * Reached guard: evaluate_user() در build() روی تصادمِ شناسه Refuse می‌دهد.
     * Fails without: همان سنجش (نقشه ساخته می‌شد و نوشتنِ بعدی رخ می‌داد).
     */
    public function test_old_user_id_now_belongs_to_someone_else_is_refused_with_zero_writes(): void {
        $target_login = 'mt_target_' . bin2hex( random_bytes( 4 ) );
        $target_email = $target_login . '@example.test';
        $target_id    = (int) self::factory()->user->create(
            [
                'user_login' => $target_login,
                'user_email' => $target_email,
                'role'       => RolesAndCapabilities::ROLE_MANAGER,
            ]
        );
        self::assertGreaterThan( 0, $target_id, 'fixture: the target user exists' );
        $before = (string) get_userdata( $target_id )->user_pass;

        $writes = [];
        $spy    = static function ( string $statement ) use ( &$writes ): string {
            if ( preg_match( '/\A\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE|RENAME)\b/i', $statement ) === 1 ) {
                $writes[] = $statement;
            }

            return $statement;
        };

        $code = '';
        add_filter( 'query', $spy );
        try {
            ( new RestoreUserIdMap( App::db() ) )->build(
                [ 'users' => [ self::snapshot_user( $target_id, 'mt_other_' . bin2hex( random_bytes( 4 ) ), RolesAndCapabilities::ROLE_PATIENT ) ] ],
                1
            );
            self::fail( 'Expected RESTORE_USER_ID_COLLISION; build succeeded.' );
        } catch ( BackupException $error ) {
            $code = $error->getErrorCode();
        } finally {
            remove_filter( 'query', $spy );
        }

        self::assertSame( 'RESTORE_USER_ID_COLLISION', $code, 'an old id that belongs to someone else refuses' );
        self::assertSame( [], $writes, 'the refusal performs zero writes' );

        clean_user_cache( $target_id );
        $after = get_userdata( $target_id );
        self::assertSame( $target_login, $after->user_login, 'the target user login is unchanged' );
        self::assertSame( $target_email, $after->user_email, 'the target user email is unchanged' );
        self::assertSame( $before, $after->user_pass, 'the target user password hash is unchanged' );
    }

    /**
     * Cell nonadmin_collision — تصادمِ لاگین یا ایمیلِ یک کاربر غیرمدیر با
     * کاربرِ موجودِ هدف، پیش از نخستین نوشتن رد می‌شود.
     * Reached guard: evaluate_user() در build() روی تصادمِ لاگین/ایمیل Refuse می‌دهد.
     * Fails without: همان سنجش.
     */
    public function test_nonadmin_login_or_email_collision_is_refused_before_the_first_write(): void {
        $existing_login = 'mt_exist_' . bin2hex( random_bytes( 4 ) );
        $existing_email = $existing_login . '@example.test';
        $existing_id    = (int) self::factory()->user->create(
            [
                'user_login' => $existing_login,
                'user_email' => $existing_email,
                'role'       => RolesAndCapabilities::ROLE_SECRETARY,
            ]
        );
        self::assertGreaterThan( 0, $existing_id, 'fixture: the existing target user exists' );

        $max_id  = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ App::db()->wpdb()->users ] );
        $fresh_1 = $max_id + 601;
        $fresh_2 = $max_id + 602;

        $writes = [];
        $spy    = static function ( string $statement ) use ( &$writes ): string {
            if ( preg_match( '/\A\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE|RENAME)\b/i', $statement ) === 1 ) {
                $writes[] = $statement;
            }

            return $statement;
        };

        add_filter( 'query', $spy );
        try {
            $login_code = $this->build_code( [ self::snapshot_user( $fresh_1, $existing_login, RolesAndCapabilities::ROLE_DOCTOR ) ], 1 );
            $email_code = $this->build_code( [ self::snapshot_user( $fresh_2, 'mt_distinct_' . bin2hex( random_bytes( 4 ) ), RolesAndCapabilities::ROLE_DOCTOR, strtoupper( $existing_email ) ) ], 1 );
        } finally {
            remove_filter( 'query', $spy );
        }

        self::assertSame( 'RESTORE_USER_LOGIN_COLLISION', $login_code, 'a login that belongs to another target user refuses' );
        self::assertSame( 'RESTORE_USER_EMAIL_COLLISION', $email_code, 'an email that belongs to another target user refuses' );
        self::assertSame( [], $writes, 'both refusals perform zero writes' );
        self::assertFalse( get_userdata( $fresh_1 ), 'the refused login entry stays uncreated' );
        self::assertFalse( get_userdata( $fresh_2 ), 'the refused email entry stays uncreated' );
    }

    /**
     * Cells admin_skip + recovery-admin exception — مدیرِ پشتیبان ساخته نمی‌شود:
     * در نقشه نیست و در plan نیست؛ تنها وقتی شناسهٔ قدیمی برابر recovery_admin_id
     * باشد و کاربرِ هدف با همان شناسه مدیر باشد، map[old]=old می‌شود. کاربری که
     * هدفش مدیر نیست SKIPPED می‌ماند. P::plan همچنان نقش administrator را رد می‌کند.
     * Reached guard: شاخهٔ administrator در build() (skip یا نگاشتِ به خود).
     * Fails without: بدون skip، مدیر به plan می‌رفت؛ بدون شرطِ «هدف مدیر است»،
     * شناسهٔ مساویِ یک کاربر غیرمدیر هم نگاشت می‌شد.
     */
    public function test_administrator_is_skipped_and_the_recovery_administrator_maps_to_itself(): void {
        $admin_login = 'mt_admin_' . bin2hex( random_bytes( 4 ) );
        $admin_id    = (int) self::factory()->user->create(
            [
                'user_login' => $admin_login,
                'user_email' => $admin_login . '@example.test',
                'role'       => 'administrator',
            ]
        );
        self::assertGreaterThan( 0, $admin_id, 'fixture: the recovery administrator exists' );

        $plain_login = 'mt_plain_' . bin2hex( random_bytes( 4 ) );
        $plain_id    = (int) self::factory()->user->create(
            [
                'user_login' => $plain_login,
                'user_email' => $plain_login . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_PATIENT,
            ]
        );
        self::assertGreaterThan( 0, $plain_id, 'fixture: the non-administrator target user exists' );

        $max_id   = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ App::db()->wpdb()->users ] );
        $doctor   = self::snapshot_user( $max_id + 611, 'mt_doc_' . bin2hex( random_bytes( 4 ) ), RolesAndCapabilities::ROLE_DOCTOR );
        $admin_entry = self::snapshot_user( $admin_id, $admin_login, 'administrator' );

        // (a) recovery_admin_id differs from the snapshot administrator: SKIPPED.
        $map = ( new RestoreUserIdMap( App::db() ) )->build( [ 'users' => [ $admin_entry, $doctor ] ], $max_id + 999 );
        self::assertArrayNotHasKey( $admin_id, $map->ids(), 'the snapshot administrator is skipped: no map entry' );
        self::assertSame( [ $admin_id ], $map->skipped_ids(), 'the skipped id is recorded' );
        self::assertCount( 1, $map->plan(), 'only the non-administrator reaches the plan' );
        self::assertSame( $max_id + 611, $map->plan()[0]['user']['ID'], 'the planned step belongs to the doctor' );

        // (b) id equals recovery_admin_id but the target user at that id is NOT an administrator: SKIPPED.
        $plain_entry = self::snapshot_user( $plain_id, $plain_login, 'administrator' );
        $map         = ( new RestoreUserIdMap( App::db() ) )->build( [ 'users' => [ $plain_entry, $doctor ] ], $plain_id );
        self::assertArrayNotHasKey( $plain_id, $map->ids(), 'a matching id whose target user is not an administrator stays skipped' );
        self::assertSame( [ $plain_id ], $map->skipped_ids(), 'the non-administrator match is recorded as skipped' );

        // (c) the exception: id equals recovery_admin_id AND the target user is an administrator: map[old]=old.
        $map = ( new RestoreUserIdMap( App::db() ) )->build( [ 'users' => [ $admin_entry, $doctor ] ], $admin_id );
        self::assertSame( $admin_id, $map->ids()[ $admin_id ], 'the recovery administrator maps to itself' );
        self::assertSame( [], $map->skipped_ids(), 'no administrator is skipped in the exception case' );
        self::assertCount( 1, $map->plan(), 'the recovery administrator is not created: only the doctor is planned' );

        // P::plan() still refuses the administrator role outright (the P-level close stays).
        $p_code = '';
        try {
            ( new WpUserRestorePolicy( App::db() ) )->plan( [ 'users' => [ $admin_entry ] ] );
            self::fail( 'Expected RESTORE_USER_DISALLOWED_ROLE from WpUserRestorePolicy::plan().' );
        } catch ( BackupException $error ) {
            $p_code = $error->getErrorCode();
        }
        self::assertSame( 'RESTORE_USER_DISALLOWED_ROLE', $p_code, 'the P-level administrator refusal stays' );
    }

    /**
     * Cell remap — ارجاع به مدیرِ SKIPPED با RESTORE_USER_UNMAPPED_REFERENCE و
     * برچسبِ E_UNMAPPED رد می‌شود (نمونه: «فاکتور صادرشده توسط مدیری که ساخته
     * نمی‌شود»); NULL و 0 و ستون‌های مستثنا (account_key، actor_wp_user_id)
     * دست‌نخورده می‌مانند و ارجاعِ نگاشت‌شده از نقشه می‌آید.
     * Reached guard: refuse_reference() در remap_row().
     * Fails without: بدون آن، ارجاع به مدیرِ skip‌شده بی‌صدا وارد هدف می‌شد.
     */
    public function test_remap_row_refuses_a_skipped_administrator_reference(): void {
        $admin_login = 'mt_skip_' . bin2hex( random_bytes( 4 ) );
        $admin_id    = (int) self::factory()->user->create(
            [
                'user_login' => $admin_login,
                'user_email' => $admin_login . '@example.test',
                'role'       => 'administrator',
            ]
        );
        $max_id   = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ App::db()->wpdb()->users ] );
        $doctor   = self::snapshot_user( $max_id + 621, 'mt_map_doc_' . bin2hex( random_bytes( 4 ) ), RolesAndCapabilities::ROLE_DOCTOR );
        $admin    = self::snapshot_user( $admin_id, $admin_login, 'administrator' );
        $map      = ( new RestoreUserIdMap( App::db() ) )->build( [ 'users' => [ $admin, $doctor ] ], $max_id + 999 );
        $doc_id   = $max_id + 621;
        $new_doc_id = $doc_id + 1;
        // A created user enters the map only through assign_created(); without it remap_row() refuses.
        $map->assign_created( [ $doc_id => $new_doc_id ] );

        $code    = '';
        $message = '';
        $reason  = '';
        try {
            $map->remap_row( 'cpms_invoices', [ 'id' => '5', 'issued_by_wp_user_id' => (string) $admin_id ] );
            self::fail( 'Expected RESTORE_USER_UNMAPPED_REFERENCE for the invoice issuer.' );
        } catch ( BackupException $error ) {
            $code    = $error->getErrorCode();
            $message = $error->getMessage();
            $reason  = (string) ( $error->data['reason'] ?? '' );
        }
        self::assertSame( 'RESTORE_USER_UNMAPPED_REFERENCE', $code, 'a skipped-administrator issuer refuses' );
        self::assertSame( 'فاکتور صادرشده توسط مدیری که ساخته نمی‌شود.', $message, 'the Persian message names the skipped issuer' );
        self::assertSame( 'E_UNMAPPED', $reason, 'the internal reason label is E_UNMAPPED' );

        $code = '';
        try {
            $map->remap_row( 'cpms_messages', [ 'id' => '9', 'sender_wp_user_id' => (string) $admin_id ] );
            self::fail( 'Expected RESTORE_USER_UNMAPPED_REFERENCE for the message sender.' );
        } catch ( BackupException $error ) {
            $code = $error->getErrorCode();
        }
        self::assertSame( 'RESTORE_USER_UNMAPPED_REFERENCE', $code, 'the same refusal covers the other reference columns' );

        // NULL and 0 stay unchanged; a mapped id goes through the map.
        self::assertSame(
            [ 'received_by_wp_user_id' => '0', 'voided_by_wp_user_id' => null ],
            $map->remap_row( 'cpms_payments', [ 'received_by_wp_user_id' => '0', 'voided_by_wp_user_id' => null ] ),
            'NULL and 0 references stay unchanged'
        );
        self::assertSame(
            [ 'issued_by_wp_user_id' => (string) $new_doc_id ],
            $map->remap_row( 'cpms_invoices', [ 'issued_by_wp_user_id' => (string) $doc_id ] ),
            'a mapped reference resolves through the map'
        );

        // The two excluded columns keep the source id.
        self::assertSame(
            [ 'actor_wp_user_id' => (string) $admin_id ],
            $map->remap_row( 'cpms_audit_logs', [ 'actor_wp_user_id' => (string) $admin_id ] ),
            'audit_logs.actor_wp_user_id keeps the source id'
        );
        self::assertSame(
            [ 'wp_user_id' => (string) $new_doc_id, 'account_key' => (string) $admin_id ],
            $map->remap_row( 'cpms_patient_logins', [ 'wp_user_id' => (string) $doc_id, 'account_key' => (string) $admin_id ] ),
            'patient_logins.account_key keeps the source id'
        );

        // A table outside REFERENCE_COLUMNS passes through untouched.
        self::assertSame(
            [ 'id' => '3', 'clinic_id' => '1' ],
            $map->remap_row( 'cpms_schedule_slots', [ 'id' => '3', 'clinic_id' => '1' ] ),
            'a table without reference columns passes through'
        );
    }

    /**
     * Cell duplicate snapshot entry — دو ورودی با یک شناسه رد می‌شوند.
     * Reached guard: سنجشِ تکرار در build().
     * Fails without: بدون آن، نقشه با دو ورودیِ هم‌شناسه ساخته می‌شد.
     */
    public function test_duplicate_snapshot_id_is_refused(): void {
        $max_id = (int) App::db()->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ App::db()->wpdb()->users ] );
        $first  = self::snapshot_user( $max_id + 631, 'mt_dup_a_' . bin2hex( random_bytes( 4 ) ), RolesAndCapabilities::ROLE_PATIENT );
        $second = self::snapshot_user( $max_id + 631, 'mt_dup_b_' . bin2hex( random_bytes( 4 ) ), RolesAndCapabilities::ROLE_PATIENT );

        self::assertSame( 'RESTORE_USER_SNAPSHOT_DUPLICATE', $this->build_code( [ $first, $second ], 1 ), 'a duplicate snapshot id refuses' );
    }

    /**
     * Cell second build on one object — build() دوباره روی همان شیء: X در buildِ
     * اول غیرمدیر (CREATE) است و در buildِ دوم مدیرِ SKIPPED (recovery admin id دیگر).
     * نقشه، plan و فهرستِ skip از buildِ قبلی باقی نمی‌مانند: plan هیچ CREATE برای X
     * ندارد، remap_row روی صادرکنندهٔ X رد می‌شود و هر دو build صفر نوشتن دارند.
     * Reached guard: بازنشانیِ ids/skipped/plan در ابتدای build().
     * Fails without: بدون بازنشانی، CREATEِ قبلیِ X و ورودیِ نقشه می‌ماند و صادرکنندهٔ X پذیرفته می‌شد.
     */
    public function test_second_build_on_the_same_object_starts_clean(): void {
        $db     = App::db();
        $max_id = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $x      = $max_id + 641;
        $y      = $max_id + 642;

        $writes = [];
        $spy    = static function ( string $statement ) use ( &$writes ): string {
            if ( preg_match( '/\A\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE|RENAME)\b/i', $statement ) === 1 ) {
                $writes[] = $statement;
            }

            return $statement;
        };

        add_filter( 'query', $spy );
        try {
            // First build: X is a free non-administrator id -> CREATE.
            $map = ( new RestoreUserIdMap( $db ) )->build(
                [ 'users' => [ self::snapshot_user( $x, 'mt_reuse_doc_' . bin2hex( random_bytes( 4 ) ), RolesAndCapabilities::ROLE_DOCTOR ) ] ],
                1
            );
            self::assertCount( 1, $map->plan(), 'fixture: the first build plans one step' );
            self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $map->plan()[0]['decision'], 'fixture: the first build plans a CREATE' );
            self::assertSame( [ $x ], $map->pending_ids(), 'fixture: X waits for its target id after the first build' );
            self::assertArrayNotHasKey( $x, $map->ids(), 'fixture: X is not mapped before the user API returns its id' );

            // Second build on the SAME object: X is an administrator whose id is not the recovery admin -> SKIPPED; Y is created.
            $map = $map->build(
                [
                    'users' => [
                        self::snapshot_user( $x, 'mt_reuse_adm_' . bin2hex( random_bytes( 4 ) ), 'administrator' ),
                        self::snapshot_user( $y, 'mt_reuse_doc2_' . bin2hex( random_bytes( 4 ) ), RolesAndCapabilities::ROLE_DOCTOR ),
                    ],
                ],
                $max_id + 999
            );
        } finally {
            remove_filter( 'query', $spy );
        }

        self::assertSame( [], $writes, 'both builds perform zero writes' );
        self::assertArrayNotHasKey( $x, $map->ids(), 'the id entry of the first build does not survive the second build' );
        self::assertSame( [ $x ], $map->skipped_ids(), 'X is skipped in the second build' );
        self::assertSame( [ $y ], array_map( static fn ( array $step ): int => (int) $step['user']['ID'], $map->plan() ), 'the plan holds Y only: no step for X' );
        self::assertSame( [ WpUserRestorePolicy::DECISION_CREATE ], array_map( static fn ( array $step ): string => (string) $step['decision'], $map->plan() ), 'the planned step for Y is a CREATE' );

        $code = '';
        try {
            $map->remap_row( 'cpms_invoices', [ 'issued_by_wp_user_id' => (string) $x ] );
        } catch ( BackupException $error ) {
            $code = $error->getErrorCode();
        }
        self::assertSame( 'RESTORE_USER_UNMAPPED_REFERENCE', $code, 'an invoice issued by X refuses after the second build' );
    }

    /**
     * @param list<array<string, mixed>> $users
     */
    private function build_code( array $users, int $recovery_admin_id ): string {
        try {
            ( new RestoreUserIdMap( App::db() ) )->build( [ 'users' => $users ], $recovery_admin_id );
        } catch ( BackupException $error ) {
            return $error->getErrorCode();
        }

        return '';
    }

    /** @return array{ID: int, user_login: string, user_email: string, roles: list<string>} */
    private static function snapshot_user( int $id, string $login, string $role, ?string $email = null ): array {
        return [
            'ID'         => $id,
            'user_login' => $login,
            'user_email' => $email ?? $login . '@example.test',
            'roles'      => [ $role ],
        ];
    }
}
