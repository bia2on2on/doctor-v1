<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsSetupWizard;
use ClinicCore\Application\Onboarding\FacilityTypeCatalog;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * Pack 1 of the setup wizard: the three primary facility cards (مطب، درمانگاه،
 * ساختمان پزشکان) and their mapping onto FacilityTypeCatalog.
 *
 * The cards are presentation only. The twelve facility_type radios stay
 * reachable under «انواع دیگر», and the pinned text contract of
 * FacilityOnboardingWizardTest is untouched.
 */
final class FacilityPrimaryCardsTest extends WP_UnitTestCase {

    private const HINTS = [
        'practice' => 'اگر خودتان — تنها یا با یک همکار — بیماران را در مطب ویزیت می‌کنید.',
        'clinic'   => 'اگر چند پزشک در یک درمانگاه مشترک ویزیت می‌کنند و پذیرش و منشی دارید.',
        'building' => 'اگر چند مطب مستقل در یک ساختمان کار می‌کنند و هر مطب مدیریت خودش را دارد.',
    ];

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
    }

    protected function tearDown(): void {
        unset( $_GET['page'], $_GET['step'], $_GET['cpms_first_setup'] );
        $_POST = [];
        Settings::flushCache();
        ScopeContext::clear();
        App::resetScope();
        wp_set_current_user( 0 );
        parent::tearDown();
    }

    private function authorize(): int {
        $id = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        wp_set_current_user( $id );
        $clinic_id = 1;
        try {
            $clinic_id = App::scope()->clinicId;
        } catch ( \Throwable ) {
            $clinic_id = 0;
        }
        if ( $clinic_id > 0 ) {
            cpms_test_seed_membership( $id, $clinic_id, 'cpms_manager' );
        }
        try {
            App::replaceExplicitScope( App::scope() );
        } catch ( \Throwable ) {
            // scope already explicit for this actor
        }

        return $id;
    }

    private function renderOutput( callable $fn ): string {
        $level = ob_get_level();
        ob_start();
        try {
            $fn();

            return (string) ob_get_contents();
        } finally {
            while ( ob_get_level() > $level ) {
                ob_end_clean();
            }
        }
    }

    private function renderFacilityStep(): string {
        $previous = $_GET;
        $_GET['step'] = 'facility';
        try {
            return $this->renderOutput( static function (): void {
                CpmsSetupWizard::render();
            } );
        } finally {
            $_GET = $previous;
        }
    }

    private static function countFacilityRadios( string $html ): int {
        // Only the radio inputs, not the selectors quoted inside the inline script.
        return (int) preg_match_all( '/<input type="radio" name="facility_type"/', $html );
    }

    public function testPrimaryCardsRenderWithCatalogMappingAndKeepEveryTypeReachable(): void {
        $this->authorize();
        $html = $this->renderFacilityStep();

        self::assertStringContainsString( 'cpms-cards', $html, 'the cards must reuse the admin stylesheet card grid' );
        self::assertStringContainsString( 'cpms-card', $html );
        self::assertStringContainsString( 'data-cpms-facility-card="practice"', $html );
        self::assertStringContainsString( 'data-cpms-facility-card="clinic"', $html );
        self::assertStringContainsString( 'data-cpms-facility-card="building"', $html );
        self::assertStringContainsString( 'data-cpms-facility-type="doctor_practice"', $html );
        self::assertStringContainsString( 'data-cpms-facility-type="general_clinic"', $html );
        self::assertStringContainsString( 'data-cpms-facility-type="other"', $html );
        self::assertStringContainsString( 'data-cpms-facility-structure="medical_building"', $html );
        foreach ( [ 'مطب', 'درمانگاه', 'ساختمان پزشکان' ] as $title ) {
            self::assertStringContainsString( '>' . $title . '<', $html, 'each card must show its short Persian name' );
        }
        foreach ( self::HINTS as $key => $hint ) {
            self::assertStringContainsString( $hint, $html, 'card ' . $key . ' must carry one plain sentence' );
        }

        self::assertSame( 12, self::countFacilityRadios( $html ), 'the twelve facility_type radios must stay reachable' );
        self::assertStringContainsString( '<summary>انواع دیگر</summary>', $html );
        foreach ( FacilityTypeCatalog::all() as $type ) {
            self::assertStringContainsString( $type['label'], $html, 'the pinned catalogue label must stay in the markup' );
        }

        self::assertStringContainsString( 'چه نوع مرکز یا مجموعه درمانی می‌خواهید راه‌اندازی کنید؟', $html );
        self::assertStringContainsString( 'dir="rtl"', $html );
        self::assertSame( '', (string) ( App::settings()->get( 'setup.facility_type', '' ) ?? '' ), 'GET must not persist the choice' );
    }

    public function testBuildingCardSendsOtherWithMedicalBuildingStructure(): void {
        $uid = $this->authorize();
        $html = $this->renderFacilityStep();
        self::assertMatchesRegularExpression(
            '/data-cpms-facility-card="building"[^>]*data-cpms-facility-type="other"[^>]*data-cpms-facility-structure="medical_building"/',
            $html,
            'the building card must carry the other + medical_building mapping the client sends'
        );

        $error = CpmsSetupWizard::save_facility(
            App::settings(),
            [ 'facility_type' => 'other', 'structure' => 'medical_building' ],
            $uid
        );
        self::assertSame( '', $error );
        self::assertSame( 'other', (string) App::settings()->get( 'setup.facility_type' ) );
        self::assertSame( 'medical_building', (string) App::settings()->get( 'setup.facility_structure' ) );
        self::assertSame( 'medical_building', FacilityTypeCatalog::resolve_flow( 'other', 'medical_building' ) );
    }

    public function testPracticeAndClinicCardsKeepTheirCatalogFlows(): void {
        $uid = $this->authorize();
        self::assertSame( '', CpmsSetupWizard::save_facility( App::settings(), [ 'facility_type' => 'doctor_practice' ], $uid ) );
        self::assertSame( '', (string) ( App::settings()->get( 'setup.facility_structure', '' ) ?? '' ) );
        self::assertSame( 'simple_practice', FacilityTypeCatalog::resolve_flow( 'doctor_practice', '' ) );

        self::assertSame( '', CpmsSetupWizard::save_facility( App::settings(), [ 'facility_type' => 'general_clinic' ], $uid ) );
        self::assertSame( 'multi_doctor_clinic', FacilityTypeCatalog::resolve_flow( 'general_clinic', '' ) );
    }

    public function testIncompatibleStructureIsStillRefusedForTheServerSideCombination(): void {
        $uid = $this->authorize();
        $error = CpmsSetupWizard::save_facility(
            App::settings(),
            [ 'facility_type' => 'hospital', 'structure' => 'medical_building' ],
            $uid
        );
        self::assertNotSame( '', $error, 'the pinned compatibility policy stays authoritative' );
        self::assertSame( '', (string) ( App::settings()->get( 'setup.facility_type', '' ) ?? '' ) );
    }

    public function testFirstRunScreenShowsCardsBeforeClaimWithoutWritingSetupKeys(): void {
        $actor = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        wp_set_current_user( $actor );
        self::assertTrue( CpmsSetupWizard::onboarding_panel_applies(), 'precondition: unclaimed installation' );

        $html = $this->renderOutput( static function (): void {
            CpmsSetupWizard::render();
        } );

        self::assertStringContainsString( 'data-cpms-facility-card="practice"', $html );
        self::assertStringContainsString( 'data-cpms-facility-card="clinic"', $html );
        self::assertStringContainsString( 'data-cpms-facility-card="building"', $html );
        self::assertSame( 12, self::countFacilityRadios( $html ) );
        self::assertStringContainsString( 'name="action" value="cpms_wizard_facility"', $html, 'the first screen keeps its pre-claim endpoint' );

        global $wpdb;
        $written = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}cpms_settings WHERE `key` LIKE 'setup.%'" // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        );
        self::assertSame( 0, $written, 'rendering before the first claim must not create setup.* keys' );
        self::assertSame(
            '',
            (string) get_user_meta( $actor, 'cpms_onboarding_facility_type', true ),
            'a GET must not store the facility type in user meta either'
        );
    }
}
