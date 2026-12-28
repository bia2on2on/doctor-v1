<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicSettingsPage;
use ClinicCore\Application\Clinic\ClinicSettingsException;
use ClinicCore\Application\Clinic\ClinicSettingsService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * P1 — the shared Clinic settings writer and its two screens.
 *
 * Written acceptance: only the manager of the own practice may change these
 * values; each saved value must be enforced by code that reads it, and a
 * refused or invalid form must leave stored state untouched. The refused cells
 * compare the stored Settings row and the cpms_clinics row before and after the
 * attempt, so a "refusal" that quietly wrote something fails the test.
 */
final class ClinicSettingsWriteTest extends WP_UnitTestCase
{
    use \ClinicCore\Tests\Support\LicenseRenewalFixture;

    public function test_blocked_booking_guides_guest_patient_and_own_manager(): void {
        remove_all_filters( 'cpms_license_dev_mode' );
        $this->renewal_clear_state();
        $this->renewal_insert_state_row( '{}' );
        self::assertFalse( App::licenseGate()->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_APPOINTMENT_BOOK )->allowed );
        App::settingsFactory()->forClinic( $this->clinicA )->set( 'public.listing_opt_in', true );
        App::db()->query( 'UPDATE ' . App::db()->table( 'cpms_clinics' ) . ' SET phone = %s WHERE id = %d', [ '02155551234', $this->clinicA ] );
        wp_set_current_user( 0 );
        $atts = [ 'clinic_id' => (string) $this->clinicA ];
        $guest = \ClinicCore\Frontend\PublicBookingShortcode::render( $atts );
        $patient_id = (int) self::factory()->user->create( [ 'role' => 'cpms_patient' ] );
        wp_set_current_user( $patient_id );
        $patient = \ClinicCore\Frontend\PublicBookingShortcode::render_for_patient_portal( $this->clinicA );
        wp_set_current_user( $this->managerB );
        $foreign = \ClinicCore\Frontend\PublicBookingShortcode::render( $atts );
        foreach ( [ $guest, $patient, $foreign ] as $html ) {
            self::assertStringContainsString( 'با مطب تماس بگیرید', $html );
            self::assertStringContainsString( '02155551234', $html );
            self::assertStringNotContainsString( 'مجوز', $html );
            self::assertStringNotContainsString( 'section=license', $html );
        }
        wp_set_current_user( $this->managerA );
        $manager = \ClinicCore\Frontend\PublicBookingShortcode::render( $atts );
        self::assertStringContainsString( 'section=license', $manager );
        self::assertStringContainsString( 'مجوز سامانه اجازهٔ ثبت نوبت جدید را نمی‌دهد', $manager );
    }

    private int $clinicA = 0;
    private int $clinicB = 0;
    private int $managerA = 0;
    private int $managerB = 0;

    public function test_settings_save_refusal_explains_access_and_returns_403(): void {
        wp_set_current_user( 0 );
        try {
            ClinicSettingsPage::handle_save();
            self::fail( 'Expected a refusal.' );
        } catch ( \WPDieException $e ) {
            self::assertSame( 403, $e->getCode() );
            self::assertStringContainsString( 'مدیر مطب', $e->getMessage() );
            self::assertStringNotContainsString( '<a ', $e->getMessage() );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        add_filter('cpms_license_dev_mode', '__return_true');
        Settings::flushCache();
        wp_set_current_user(0);

        $this->clinicA = $this->clinicIdBySlug('default');
        $this->clinicB = $this->insertClinic('practice-b-' . bin2hex(random_bytes(3)));

        $this->managerA = $this->makeMember(RolesAndCapabilities::ROLE_MANAGER, $this->clinicA, RolesAndCapabilities::ROLE_MANAGER);
        $this->managerB = $this->makeMember(RolesAndCapabilities::ROLE_MANAGER, $this->clinicB, RolesAndCapabilities::ROLE_MANAGER);
    }

    protected function tearDown(): void
    {
        ClinicSettingsService::reset_registered_groups();
        ClinicSettingsPage::reset_renderers();
        wp_set_current_user(0);
        App::resetScope();
        remove_filter('cpms_license_dev_mode', '__return_true');
        Settings::flushCache();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function clinicIdBySlug(string $slug): int
    {
        global $wpdb;
        $id = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE slug = %s LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $slug
            )
        );
        self::assertGreaterThan(0, $id, 'The migrated default Clinic must exist.');

        return $id;
    }

    private function insertClinic(string $slug): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $org = (int) $wpdb->get_var('SELECT id FROM ' . $wpdb->prefix . 'cpms_organizations ORDER BY id LIMIT 1'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        self::assertGreaterThan(0, $org, 'The migrated Organization must exist.');
        $inserted = $wpdb->insert(
            $wpdb->prefix . 'cpms_clinics',
            [
                'organization_id' => $org,
                'name' => 'مطب دوم ' . $slug,
                'slug' => $slug,
                'timezone' => 'Asia/Tehran',
                'address' => 'نشانی دوم',
                'phone' => '02100000000',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );
        self::assertNotFalse($inserted, 'The second Clinic must persist.');

        return (int) $wpdb->insert_id;
    }

    private function makeMember(string $wpRole, int $clinicId, string $membershipRole): int
    {
        $id = (int) self::factory()->user->create(['role' => $wpRole]);
        cpms_test_seed_membership($id, $clinicId, $membershipRole);

        return $id;
    }

    /** @return array<string, mixed> */
    private function bookingInput(array $overrides = []): array
    {
        return array_merge(
            [
                'booking.min_lead_hours' => '3',
                'booking.max_future_days' => '45',
                'booking.cancel_deadline_hours' => '12',
                'booking.reschedule_deadline_hours' => '8',
                'booking.max_active_appointments_per_account' => '4',
            ],
            $overrides
        );
    }

    private function setting(int $clinicId, string $key): mixed
    {
        Settings::flushCache();

        return App::settingsFactory()->forClinic($clinicId)->get($key);
    }

    /** @return array<string, mixed> */
    private function clinicRow(int $clinicId): array
    {
        $row = App::clinicRepository()->find($clinicId);
        self::assertIsArray($row, 'The Clinic row must exist.');

        return $row;
    }

    private function auditCount(string $settingKey): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_audit_logs WHERE action = %s AND after_json LIKE %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'SETTING_UPDATE',
                '%' . $wpdb->esc_like($settingKey) . '%'
            )
        );
    }

    // ------------------------------------------------------------------ allow

    public function testManagerOfTheOwnPracticeSavesEveryBookingKeyAndEachIsStored(): void
    {
        $result = (new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory()))
            ->update($this->managerA, $this->clinicA, ClinicSettingsService::SECTION_BOOKING, $this->bookingInput());

        self::assertFalse($result['noop'], 'A real change is not a no-op.');
        self::assertSame(
            [
                'booking.min_lead_hours',
                'booking.max_future_days',
                'booking.cancel_deadline_hours',
                'booking.reschedule_deadline_hours',
                'booking.max_active_appointments_per_account',
            ],
            $result['changed'],
            'Every posted key of the section is written and reported.'
        );
        self::assertSame(3, (int) $this->setting($this->clinicA, 'booking.min_lead_hours'));
        self::assertSame(45, (int) $this->setting($this->clinicA, 'booking.max_future_days'));
        self::assertSame(12, (int) $this->setting($this->clinicA, 'booking.cancel_deadline_hours'));
        self::assertSame(8, (int) $this->setting($this->clinicA, 'booking.reschedule_deadline_hours'));
        self::assertSame(4, (int) $this->setting($this->clinicA, 'booking.max_active_appointments_per_account'));
        self::assertSame(1, $this->auditCount('booking.reschedule_deadline_hours'), 'A real change is audited once as SETTING_UPDATE.');
    }

    public function testTheOtherPracticeIsUntouchedWhenOnePracticeSaves(): void
    {
        $before = (int) $this->setting($this->clinicB, 'booking.min_lead_hours');

        (new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory()))
            ->update($this->managerA, $this->clinicA, ClinicSettingsService::SECTION_BOOKING, $this->bookingInput(['booking.min_lead_hours' => '7']));

        self::assertSame(7, (int) $this->setting($this->clinicA, 'booking.min_lead_hours'));
        self::assertSame($before, (int) $this->setting($this->clinicB, 'booking.min_lead_hours'), 'The sibling practice keeps its own values.');
    }

    public function testSavingTheSameValuesAgainIsANoopAndIsNotAuditedTwice(): void
    {
        $service = new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory());
        $service->update($this->managerA, $this->clinicA, ClinicSettingsService::SECTION_BOOKING, $this->bookingInput());
        $audited = $this->auditCount('booking.min_lead_hours');

        $second = $service->update($this->managerA, $this->clinicA, ClinicSettingsService::SECTION_BOOKING, $this->bookingInput());

        self::assertTrue($second['noop'], 'The same values are reported as no change.');
        self::assertSame([], $second['changed']);
        self::assertSame($audited, $this->auditCount('booking.min_lead_hours'), 'A no-op write leaves no extra audit row.');
    }

    public function testPracticeSectionWritesTheClinicRowAndSameValuesAreANoop(): void
    {
        $service = new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory());
        $input = ['name' => 'مطب نوبت اول', 'address' => 'خیابان تازه ۵', 'phone' => '02112345678'];

        $first = $service->update($this->managerA, $this->clinicA, ClinicSettingsService::SECTION_PRACTICE, $input);
        self::assertFalse($first['noop']);
        $row = $this->clinicRow($this->clinicA);
        self::assertSame('مطب نوبت اول', (string) $row['name']);
        self::assertSame('خیابان تازه ۵', (string) $row['address']);
        self::assertSame('02112345678', (string) $row['phone']);
        self::assertSame('default', (string) $row['slug'], 'The slug stays fixed.');

        $second = $service->update($this->managerA, $this->clinicA, ClinicSettingsService::SECTION_PRACTICE, $input);
        self::assertTrue($second['noop'], 'Re-saving the same practice details reports no change.');
    }

    // ---------------------------------------------------------------- refusals

    public function testEveryNonManagerActorIsRefusedAndLeavesStoredStateUnchanged(): void
    {
        $secretary = $this->makeMember(RolesAndCapabilities::ROLE_SECRETARY, $this->clinicA, RolesAndCapabilities::ROLE_SECRETARY);
        $doctor = $this->makeMember(RolesAndCapabilities::ROLE_DOCTOR, $this->clinicA, RolesAndCapabilities::ROLE_DOCTOR);
        $assistant = $this->makeMember('subscriber', $this->clinicA, 'assistant');
        $noPractice = (int) self::factory()->user->create(['role' => RolesAndCapabilities::ROLE_MANAGER]);
        $buildingManager = $this->seededBuildingManager();
        $service = new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory());

        $actors = [
            'secretary' => $secretary,
            'doctor' => $doctor,
            'assistant' => $assistant,
            'medical-building manager' => $buildingManager,
            'manager of another practice' => $this->managerB,
            'user with no practice' => $noPractice,
            'signed-out user' => 0,
        ];

        foreach ($actors as $label => $actor) {
            $beforeSetting = $this->setting($this->clinicA, 'booking.min_lead_hours');
            $beforeRow = $this->clinicRow($this->clinicA);
            $thrown = null;
            try {
                $service->update($actor, $this->clinicA, ClinicSettingsService::SECTION_BOOKING, $this->bookingInput(['booking.min_lead_hours' => '9']));
            } catch (ClinicSettingsException $e) {
                $thrown = $e;
            }
            self::assertInstanceOf(ClinicSettingsException::class, $thrown, $label . ' must be refused');
            self::assertContains(
                $thrown->errorCode(),
                [ClinicSettingsException::PERMISSION_DENIED, ClinicSettingsException::AUTH_REQUIRED],
                $label . ' is refused by permission, not by luck'
            );
            self::assertSame($beforeSetting, $this->setting($this->clinicA, 'booking.min_lead_hours'), $label . ' writes nothing');
            self::assertSame($beforeRow, $this->clinicRow($this->clinicA), $label . ' leaves the Clinic row unchanged');

            $practiceBefore = $this->clinicRow($this->clinicA);
            $practiceThrown = null;
            try {
                $service->update($actor, $this->clinicA, ClinicSettingsService::SECTION_PRACTICE, ['name' => 'نام جعلی', 'address' => '', 'phone' => '']);
            } catch (ClinicSettingsException $e) {
                $practiceThrown = $e;
            }
            self::assertInstanceOf(ClinicSettingsException::class, $practiceThrown, $label . ' cannot rename the practice either');
            self::assertSame($practiceBefore, $this->clinicRow($this->clinicA), $label . ' leaves the practice name unchanged');
        }
    }

    public function testOutOfRangeValueWritesNoneOfTheSiblingFields(): void
    {
        $service = new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory());
        $before = [
            'booking.min_lead_hours' => $this->setting($this->clinicA, 'booking.min_lead_hours'),
            'booking.max_future_days' => $this->setting($this->clinicA, 'booking.max_future_days'),
        ];

        $thrown = null;
        try {
            $service->update(
                $this->managerA,
                $this->clinicA,
                ClinicSettingsService::SECTION_BOOKING,
                $this->bookingInput(['booking.min_lead_hours' => '5', 'booking.max_future_days' => '400'])
            );
        } catch (ClinicSettingsException $e) {
            $thrown = $e;
        }

        self::assertInstanceOf(ClinicSettingsException::class, $thrown);
        self::assertSame(ClinicSettingsException::VALIDATION, $thrown->errorCode());
        self::assertSame(400, $thrown->httpStatus());
        self::assertArrayHasKey('booking.max_future_days', $thrown->data()['errors'] ?? []);
        self::assertSame($before['booking.min_lead_hours'], $this->setting($this->clinicA, 'booking.min_lead_hours'), 'The valid sibling in the same form is not written either.');
        self::assertSame($before['booking.max_future_days'], $this->setting($this->clinicA, 'booking.max_future_days'));
    }

    public function testKeysOutsideTheWhitelistIncludingRuntimeTelemetryAreRefused(): void
    {
        $service = new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory());
        $telemetryBefore = (string) $this->setting($this->clinicA, 'jobs.last_tick_at');

        foreach (['jobs.last_tick_at', 'booking.hold_ttl_sec', 'sms.auth'] as $key) {
            $thrown = null;
            try {
                $service->update($this->managerA, $this->clinicA, ClinicSettingsService::SECTION_BOOKING, [$key => 'x']);
            } catch (ClinicSettingsException $e) {
                $thrown = $e;
            }
            self::assertInstanceOf(ClinicSettingsException::class, $thrown, $key . ' must be refused by the whitelist');
            self::assertSame(ClinicSettingsException::UNKNOWN_KEY, $thrown->errorCode());
        }
        self::assertSame($telemetryBefore, (string) $this->setting($this->clinicA, 'jobs.last_tick_at'), 'Telemetry keys are never writable from a screen.');
    }

    public function testUnknownSectionIsRefused(): void
    {
        $thrown = null;
        try {
            (new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory()))
                ->update($this->managerA, $this->clinicA, 'no-such-section', []);
        } catch (ClinicSettingsException $e) {
            $thrown = $e;
        }
        self::assertInstanceOf(ClinicSettingsException::class, $thrown);
        self::assertSame(ClinicSettingsException::UNKNOWN_SECTION, $thrown->errorCode());
    }

    // ------------------------------------------------------------- the screen

    public function testPostWithoutTheClinicBoundNonceWritesNothingAndWithItWrites(): void
    {
        wp_set_current_user($this->managerA);
        $before = $this->setting($this->clinicA, 'booking.min_lead_hours');

        $refused = ClinicSettingsPage::process(
            [
                'section' => ClinicSettingsService::SECTION_BOOKING,
                'clinic_id' => (string) $this->clinicA,
                'cpms_setting' => $this->bookingInput(['booking.min_lead_hours' => '6']),
            ],
            $this->managerA
        );
        self::assertSame('nonce', $refused['state'], 'A form without a valid nonce is refused as a stale form.');
        self::assertSame($before, $this->setting($this->clinicA, 'booking.min_lead_hours'));

        $accepted = ClinicSettingsPage::process(
            [
                'section' => ClinicSettingsService::SECTION_BOOKING,
                'clinic_id' => (string) $this->clinicA,
                '_wpnonce' => wp_create_nonce(ClinicSettingsPage::ACTION . '_' . $this->clinicA),
                'cpms_setting' => $this->bookingInput(['booking.min_lead_hours' => '6']),
            ],
            $this->managerA
        );
        self::assertSame('saved', $accepted['state']);
        self::assertSame(6, (int) $this->setting($this->clinicA, 'booking.min_lead_hours'));
    }

    public function testPostForAnotherPracticeIsRefusedEvenWithAValidNonceOfThatPractice(): void
    {
        // Manager A holds a valid nonce for practice A, then points the form at
        // practice B: the scope check answers before a write.
        wp_set_current_user($this->managerA);
        $before = (int) $this->setting($this->clinicB, 'booking.min_lead_hours');

        $result = ClinicSettingsPage::process(
            [
                'section' => ClinicSettingsService::SECTION_BOOKING,
                'clinic_id' => (string) $this->clinicB,
                '_wpnonce' => wp_create_nonce(ClinicSettingsPage::ACTION . '_' . $this->clinicB),
                'cpms_setting' => $this->bookingInput(['booking.min_lead_hours' => '6']),
            ],
            $this->managerA
        );

        self::assertSame('denied', $result['state']);
        self::assertSame($before, (int) $this->setting($this->clinicB, 'booking.min_lead_hours'));
    }

    public function testPostByASecretaryIsRefusedBeforeTheNonceAndWritesNothing(): void
    {
        $secretary = $this->makeMember(RolesAndCapabilities::ROLE_SECRETARY, $this->clinicA, RolesAndCapabilities::ROLE_SECRETARY);
        wp_set_current_user($secretary);
        $before = $this->setting($this->clinicA, 'booking.min_lead_hours');

        $result = ClinicSettingsPage::process(
            [
                'section' => ClinicSettingsService::SECTION_BOOKING,
                'clinic_id' => (string) $this->clinicA,
                '_wpnonce' => wp_create_nonce(ClinicSettingsPage::ACTION . '_' . $this->clinicA),
                'cpms_setting' => $this->bookingInput(['booking.min_lead_hours' => '6']),
            ],
            $secretary
        );

        self::assertSame('denied', $result['state']);
        self::assertSame($before, $this->setting($this->clinicA, 'booking.min_lead_hours'));
    }

    public function testTheScreenShowsAPersianFormForTheOwnPracticeOnly(): void
    {
        wp_set_current_user($this->managerA);
        $_GET = ['page' => 'cpms-settings', 'section' => ClinicSettingsService::SECTION_PRACTICE, 'clinic_id' => (string) $this->clinicA];
        ob_start();
        try {
            \ClinicCore\Admin\MenuNavigation::settings(ClinicSettingsService::SECTION_PRACTICE);
            $html = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            $_GET = [];
            throw $e;
        }
        $_GET = [];

        self::assertStringContainsString('data-cpms-settings-form="practice"', $html, 'The practice section renders its own writable form.');
        self::assertStringContainsString('ذخیرهٔ اطلاعات مطب', $html);
        self::assertStringContainsString('name="_wpnonce"', $html) ;
        self::assertStringContainsString('value="' . ClinicSettingsPage::ACTION . '"', $html, 'The form posts to the shared writer.');
        self::assertStringContainsString('id="cpms-practice-name"', $html);
        self::assertStringContainsString('id="cpms-practice-phone"', $html);
    }

    public function testTheBookingFormNamesItsFieldsSoDotsSurviveThePost(): void
    {
        wp_set_current_user($this->managerA);
        $_GET = ['page' => 'cpms-settings', 'section' => ClinicSettingsService::SECTION_BOOKING, 'clinic_id' => (string) $this->clinicA];
        ob_start();
        try {
            \ClinicCore\Admin\MenuNavigation::settings(ClinicSettingsService::SECTION_BOOKING);
            $html = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            $_GET = [];
            throw $e;
        }
        $_GET = [];

        self::assertStringContainsString('data-cpms-settings-form="booking"', $html);
        foreach (array_keys(ClinicSettingsService::fields(ClinicSettingsService::SECTION_BOOKING)) as $key) {
            self::assertStringContainsString(
                'name="cpms_setting[' . $key . ']"',
                $html,
                $key . ' must be posted inside the cpms_setting array; PHP would rewrite a dotted top-level name to underscores.'
            );
        }
        self::assertStringNotContainsString('name="booking.min_lead_hours"', $html, 'A dotted top-level field name would be lost on POST.');
        self::assertStringContainsString('ذخیرهٔ تنظیمات نوبت‌دهی', $html);
    }

    // --------------------------------------------------------- extension point

    public function testAnotherPackageRegistersOneSectionAndTheSharedWriterHandlesIt(): void
    {
        ClinicSettingsService::register_group(
            'files',
            [
                'label' => 'پرونده و فایل‌ها',
                'description' => 'محدودیت فایل این مطب.',
                'fields' => [
                    'files.max_upload_bytes' => ['label' => 'حجم هر فایل (بایت)', 'type' => 'int', 'min' => 1024, 'max' => 104857600],
                ],
            ]
        );

        self::assertTrue(ClinicSettingsService::owns('files'), 'A registered section is renderable and writable.');
        self::assertArrayHasKey('files.max_upload_bytes', ClinicSettingsService::fields('files'));
        self::assertArrayHasKey('booking.min_lead_hours', ClinicSettingsService::fields(ClinicSettingsService::SECTION_BOOKING), 'Registration does not disturb the built-in sections.');

        $result = (new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory()))
            ->update($this->managerA, $this->clinicA, 'files', ['files.max_upload_bytes' => '5242880']);
        self::assertSame(['files.max_upload_bytes'], $result['changed']);
        self::assertSame(5242880, (int) $this->setting($this->clinicA, 'files.max_upload_bytes'));

        $refused = null;
        try {
            (new ClinicSettingsService(App::authorization_service(), App::clinic_profile_service(), App::settingsFactory()))
                ->update($this->managerA, $this->clinicA, 'files', ['files.max_upload_bytes' => '999']);
        } catch (ClinicSettingsException $e) {
            $refused = $e;
        }
        self::assertInstanceOf(ClinicSettingsException::class, $refused, 'A registered section keeps the same range validation.');
        self::assertSame(ClinicSettingsException::VALIDATION, $refused->errorCode());
    }

    public function testRegistrationCannotShadowABuiltInSectionAKeyOrARuntimeKey(): void
    {
        foreach (
            [
                'reserved section' => [ClinicSettingsService::SECTION_BOOKING, ['label' => 'x', 'fields' => ['x.y' => ['type' => 'int']]]],
                'already registered key' => ['files', ['label' => 'x', 'fields' => ['booking.min_lead_hours' => ['type' => 'int']]]],
                'runtime key' => ['files', ['label' => 'x', 'fields' => ['jobs.last_tick_at' => ['type' => 'text']]]],
                'no fields' => ['files', ['label' => 'x']],
            ] as $label => $definition
        ) {
            $thrown = null;
            try {
                ClinicSettingsService::register_group((string) $definition[0], (array) $definition[1]);
            } catch (\InvalidArgumentException $e) {
                $thrown = $e;
            }
            self::assertInstanceOf(\InvalidArgumentException::class, $thrown, $label . ' must be refused at registration time');
        }
    }

    /** A user with Organization authority over the same building and no Clinic membership. */
    private function seededBuildingManager(): int
    {
        global $wpdb;
        $userId = (int) self::factory()->user->create(['role' => 'subscriber']);
        $org = (int) $wpdb->get_var('SELECT organization_id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id = ' . (int) $this->clinicA); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $now = App::db()->nowUtcSql();
        $inserted = $wpdb->insert(
            $wpdb->prefix . 'cpms_organization_memberships',
            [
                'organization_id' => $org,
                'wp_user_id' => $userId,
                'role_key' => 'organization_manager',
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%d', '%d', '%s', '%s', '%s', '%s']
        );
        self::assertNotFalse($inserted, 'The Organization manager assignment must persist.');

        return $userId;
    }
}
