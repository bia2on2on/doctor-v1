<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsSetupWizard;
use ClinicCore\Admin\FirstPracticeSetupPage;
use ClinicCore\Application\Onboarding\FacilityTypeCatalog;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Clinical\MedicalSpecialtyCatalog;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * Pack 2 of the setup wizard (INSTALLER3-WIZ-2).
 *
 *  A — the card mapping survives a browser without JavaScript, and the
 *      chosen card is the selected one after a reload before the first claim;
 *  B — the first claim stores that choice on the Clinic and the wizard
 *      continues with the next step instead of asking the type again;
 *  C — practice name and practice specialty in the clinic step
 *      (`practice.specialty` through MedicalSpecialtyCatalog);
 *  D — the first doctor in the doctors step, registered through
 *      ManagementPortalService::register_clinician with rollback on refusal.
 */
final class SetupWizardPackTwoTest extends WP_UnitTestCase {

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
    }

    protected function tearDown(): void {
        unset( $_GET['page'], $_GET['step'], $_GET['clinic_id'] );
        $_POST = [];
        Settings::flushCache();
        ScopeContext::clear();
        App::resetScope();
        wp_set_current_user( 0 );
        parent::tearDown();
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

    private function renderWizard( string $step = '' ): string {
        $previous = $_GET;
        if ( $step !== '' ) {
            $_GET['step'] = $step;
        }
        try {
            return $this->renderOutput( static function (): void {
                CpmsSetupWizard::render();
            } );
        } finally {
            $_GET = $previous;
        }
    }

    private function captureRedirect( callable $fn ): string {
        $location = '';
        $handler  = static function ( string $loc ) use ( &$location ): string {
            $location = $loc;
            throw new \RuntimeException( 'REDIRECT::' . $loc );
        };
        add_filter( 'wp_redirect', $handler, 1 );
        try {
            $fn();
        } catch ( \RuntimeException $e ) {
            if ( str_starts_with( $e->getMessage(), 'REDIRECT::' ) ) {
                return $location;
            }
            throw $e;
        } finally {
            remove_filter( 'wp_redirect', $handler, 1 );
        }

        return $location;
    }

    /** Post-claim state: an administrator with an active manager membership. */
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

    /**
     * Fresh-install state: one Clinic, no membership, no claim marker, and no
     * setup.* key — the first-practice panel is the only journey.
     */
    private function freshFirstRunAdmin(): array {
        $uid = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        wp_set_current_user( $uid );
        $clinic_id = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_clinics' ) . ' ORDER BY id ASC LIMIT 1'
        );
        App::db()->delete( 'cpms_clinic_memberships', [ 'clinic_id' => $clinic_id ] );
        App::db()->query(
            'UPDATE ' . App::db()->table( 'cpms_clinics' ) . ' SET first_setup_claimed_at = NULL WHERE id = %d',
            [ $clinic_id ]
        );
        App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_settings' ) . ' WHERE clinic_id = %d', [ $clinic_id ] );
        delete_user_meta( $uid, 'cpms_onboarding_facility_type' );
        delete_user_meta( $uid, 'cpms_onboarding_structure' );
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();

        return [ $uid, $clinic_id ];
    }

    private function clinicianCount( int $clinic_id ): int {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d',
            [ $clinic_id ]
        );
    }

    // ------------------------------------------------------------------
    // A — mapping without JavaScript.
    // ------------------------------------------------------------------

    public function testBuildingCardStoresMedicalBuildingStructureWithoutJavaScript(): void {
        [ $uid ] = $this->freshFirstRunAdmin();
        self::assertTrue( FacilityTypeCatalog::is_valid( 'other' ) );

        // A browser without script posts the facility_type radio and leaves the
        // structure select at its default ('').
        $_POST = [
            '_wpnonce'      => wp_create_nonce( 'cpms_wizard_facility' ),
            'action'        => 'cpms_wizard_facility',
            'facility_type' => 'other',
            'structure'     => '',
        ];
        $this->captureRedirect( static function (): void {
            CpmsSetupWizard::save_facility_selection();
        } );

        self::assertSame( 'other', (string) get_user_meta( $uid, 'cpms_onboarding_facility_type', true ) );
        self::assertSame(
            'medical_building',
            (string) get_user_meta( $uid, 'cpms_onboarding_structure', true ),
            'the building card stores the building structure even when the select keeps its default'
        );
        self::assertSame( 'medical_building', FacilityTypeCatalog::resolve_flow( 'other', (string) get_user_meta( $uid, 'cpms_onboarding_structure', true ) ) );
        self::assertSame( '', (string) ( App::settings()->get( 'setup.facility_type', '' ) ?? '' ), 'no setup.* key before the claim' );
    }

    public function testClinicScopedFacilitySaveAppliesTheSameStructureRule(): void {
        $uid = $this->authorize();
        $error = CpmsSetupWizard::save_facility(
            App::settings(),
            [ 'facility_type' => 'other', 'structure' => '' ],
            $uid
        );
        self::assertSame( '', $error );
        self::assertSame( 'other', (string) App::settings()->get( 'setup.facility_type', '' ) );
        self::assertSame( 'medical_building', (string) App::settings()->get( 'setup.facility_structure', '' ) );
    }

    public function testFirstRunScreenShowsTheChosenCardSelectedAfterAReload(): void {
        [ $uid ] = $this->freshFirstRunAdmin();
        $_POST    = [
            '_wpnonce'      => wp_create_nonce( 'cpms_wizard_facility' ),
            'action'        => 'cpms_wizard_facility',
            'facility_type' => 'other',
            'structure'     => '',
        ];
        $this->captureRedirect( static function (): void {
            CpmsSetupWizard::save_facility_selection();
        } );

        // Reload: the same first-run screen must show the saved card as the
        // checked one, and the claim panel must stay on the page.
        $html = $this->renderWizard();
        self::assertStringContainsString( 'data-cpms-facility-card="building"', $html );
        $start = (int) strpos( $html, 'data-cpms-facility-card="building"' );
        $card  = substr( $html, $start, 700 );
        self::assertMatchesRegularExpression( '/value="other"\s+required\s+checked/', $card, 'the building card radio is the checked one after the reload' );
        $practice_card_start = (int) strpos( $html, 'data-cpms-facility-card="practice"' );
        $practice_card       = substr( $html, $practice_card_start, 400 );
        self::assertDoesNotMatchRegularExpression( '/value="doctor_practice"\s+required\s+checked/', $practice_card );
        self::assertStringContainsString( 'name="action" value="cpms_first_practice_setup"', $html, 'the claim panel stays embedded below the cards' );
        self::assertSame( 'other', (string) get_user_meta( $uid, 'cpms_onboarding_facility_type', true ) );
    }

    // ------------------------------------------------------------------
    // B — continuing after the first claim.
    // ------------------------------------------------------------------

    public function testFirstClaimStoresTheChoiceOnTheClinicAndTheWizardContinues(): void {
        [ $uid, $clinic_id ] = $this->freshFirstRunAdmin();
        update_user_meta( $uid, 'cpms_onboarding_facility_type', 'other' );
        update_user_meta( $uid, 'cpms_onboarding_structure', '' );

        self::assertTrue( CpmsSetupWizard::persist_first_claim_selection( $clinic_id, $uid ) );
        self::assertSame( 'other', (string) App::settings()->get( 'setup.facility_type', '' ) );
        self::assertSame( 'medical_building', (string) App::settings()->get( 'setup.facility_structure', '' ) );
        self::assertTrue( CpmsSetupWizard::step_is_complete( 'facility', App::settings() ) );
        self::assertSame( 'medical_building', FacilityTypeCatalog::resolve_flow( CpmsSetupWizard::selected_facility_type(), (string) App::settings()->get( 'setup.facility_structure', '' ) ) );
        // ADR-0032 (owner requirement approved by the technical manager, 2026-12-24): this
        // claim is the medical-building one ('other' + 'medical_building'), and that flow
        // now continues with its own «ساختمان پزشکان» step instead of the single-Clinic step.
        self::assertStringContainsString(
            'step=building',
            CpmsSetupWizard::first_claim_redirect_url(),
            'the wizard continues with the step after the facility question'
        );
    }

    public function testFirstPracticeClaimRedirectsIntoTheWizardNextStep(): void {
        [ $uid, $clinic_id ] = $this->freshFirstRunAdmin();
        update_user_meta( $uid, 'cpms_onboarding_facility_type', 'doctor_practice' );
        update_user_meta( $uid, 'cpms_onboarding_structure', '' );

        $page = $this->renderOutput( static function (): void {
            FirstPracticeSetupPage::render();
        } );
        self::assertSame( 1, preg_match( '/name="_wpnonce"\s+value="([^"]+)"/', $page, $nonce ) );

        $_POST = [
            '_wpnonce'         => $nonce[1],
            'action'           => 'cpms_first_practice_setup',
            'clinic_id'        => (string) $clinic_id,
            'confirm_identity' => '1',
            'practice_name'    => 'مطب دکتر پک دو',
        ];
        $location = $this->captureRedirect( static function (): void {
            FirstPracticeSetupPage::handle();
        } );

        self::assertStringContainsString( 'page=' . CpmsSetupWizard::PAGE_SLUG, $location );
        self::assertStringContainsString( 'step=clinic', $location, 'simple practice continues with the step after the type question' );
        self::assertSame( 'doctor_practice', (string) App::settings()->get( 'setup.facility_type', '' ) );
        self::assertTrue( CpmsSetupWizard::step_is_complete( 'facility', App::settings() ) );
        self::assertNotNull( App::membership_service()->membership_for( $clinic_id, $uid ) );
    }

    // ------------------------------------------------------------------
    // C — practice name and practice specialty in the clinic step.
    // ------------------------------------------------------------------

    public function testClinicStepRendersAndSavesPracticeSpecialty(): void {
        $uid = $this->authorize();
        $labels      = MedicalSpecialtyCatalog::labels();
        $canonical   = (string) $labels[0];

        $html = $this->renderWizard( 'clinic' );
        self::assertStringContainsString( 'name="practice_specialty"', $html );
        self::assertStringContainsString( 'name="clinic_name"', $html, 'the practice name field stays in the clinic step' );

        $error = CpmsSetupWizard::save_clinic(
            App::settings(),
            [
                'clinic_name'        => 'مطب دکتر پک دو',
                'practice_specialty' => $canonical,
            ],
            $uid
        );
        self::assertSame( '', $error );
        self::assertSame( $canonical, (string) App::settings()->get( 'practice.specialty', '' ) );
        self::assertSame( 'مطب دکتر پک دو', (string) App::db()->fetchValue(
            'SELECT name FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d',
            [ App::settings()->clinicId() ]
        ) );

        $reloaded = $this->renderWizard( 'clinic' );
        self::assertStringContainsString( $canonical, $reloaded, 'the saved specialty is shown after a reload' );
    }

    public function testClinicStepRefusesAnUnusablePracticeSpecialtyWithoutWriting(): void {
        $uid = $this->authorize();
        App::settings()->set( 'practice.specialty', 'پزشکی عمومی', $uid );
        $error = CpmsSetupWizard::save_clinic(
            App::settings(),
            [
                'clinic_name'        => 'مطب دکتر پک دو',
                'practice_specialty' => str_repeat( 'ط', 200 ),
            ],
            $uid
        );
        self::assertNotSame( '', $error );
        self::assertSame( 'پزشکی عمومی', (string) App::settings()->get( 'practice.specialty', '' ) );
        self::assertNotSame( 'مطب دکتر پک دو', (string) App::db()->fetchValue(
            'SELECT name FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d',
            [ App::settings()->clinicId() ]
        ) );
    }

    // ------------------------------------------------------------------
    // D — the first doctor in the doctors step.
    // ------------------------------------------------------------------

    private function preparePracticeFlow( int $uid ): int {
        $clinic_id = (int) App::settings()->clinicId();
        self::assertSame( '', CpmsSetupWizard::save_facility( App::settings(), [ 'facility_type' => 'doctor_practice', 'structure' => '' ], $uid ) );
        App::settings()->set( 'practice.specialty', 'قلب و عروق', $uid );

        return $clinic_id;
    }

    public function testDoctorsStepRendersAndRegistersTheDoctorWithThePracticeSpecialty(): void {
        $uid       = $this->authorize();
        $clinic_id = $this->preparePracticeFlow( $uid );

        $html = $this->renderWizard( 'doctors' );
        self::assertStringContainsString( 'name="doctor_name"', $html );
        self::assertStringContainsString( 'name="doctor_specialty"', $html );
        self::assertStringContainsString( 'قلب و عروق', $html, 'the practice specialty prefills the doctor specialty' );

        $error = CpmsSetupWizard::save_doctors(
            App::settings(),
            [ 'intended_clinicians' => '1', 'doctor_name' => 'دکتر سارا نمونه', 'doctor_specialty' => '' ],
            $uid
        );
        self::assertSame( '', $error );
        self::assertSame( 1, $this->clinicianCount( $clinic_id ) );
        $row = App::db()->fetchRow(
            'SELECT full_name, specialty FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d',
            [ $clinic_id ]
        );
        self::assertIsArray( $row );
        self::assertSame( 'دکتر سارا نمونه', (string) ( $row['full_name'] ?? '' ) );
        self::assertSame( 'قلب و عروق', (string) ( $row['specialty'] ?? '' ) );
        self::assertTrue( CpmsSetupWizard::step_is_complete( 'doctors', App::settings() ) );
    }

    public function testDoctorsStepRollsBackWhenRegistrationIsRefused(): void {
        $uid       = $this->authorize();
        $clinic_id = $this->preparePracticeFlow( $uid );
        $before    = $this->clinicianCount( $clinic_id );

        $error = CpmsSetupWizard::save_doctors(
            App::settings(),
            [
                'intended_clinicians' => '1',
                'doctor_name'         => 'دکتر ناقص',
                'doctor_specialty'    => str_repeat( 'ط', 200 ),
            ],
            $uid
        );

        self::assertNotSame( '', $error, 'an unusable specialty is refused with a message' );
        self::assertSame( $before, $this->clinicianCount( $clinic_id ), 'no clinician row survives the refusal' );
        self::assertFalse( App::settings()->has_stored( 'setup.intended_clinicians' ), 'the step writes nothing on refusal' );
    }
}
