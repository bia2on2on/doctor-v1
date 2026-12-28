<?php
declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Frontend\PatientPortalShell;
use ClinicCore\Frontend\PublicBookingShortcode;

final class PublicPageClarityTest extends \WP_UnitTestCase {
    public function test_unbound_shortcode_explains_the_next_step_without_a_booking_contract(): void {
        wp_set_current_user( 0 );
        $html = PublicBookingShortcode::render( [] );
        self::assertStringContainsString( 'role="alert"', $html );
        self::assertStringContainsString( 'با مطب تماس بگیرید', $html );
        self::assertStringNotContainsString( esc_url( PatientPortalShell::portal_url() ), $html );
        self::assertStringNotContainsString( 'data-clinic-id', $html );
        self::assertStringNotContainsString( '<script', $html );
    }
}
