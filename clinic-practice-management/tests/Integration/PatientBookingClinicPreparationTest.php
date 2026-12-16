<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use WP_UnitTestCase;

final class PatientBookingClinicPreparationTest extends WP_UnitTestCase {

    public function testRejectsInvalidCallerBeforeReadingBookingData(): void {
        $this->expectException( BookingException::class );
        App::patient_binding_promoter()->prepare_booking_clinic( 0, 1, '2031-03-10', '10:00', 1, 1 );
    }

    public function testRejectsInvalidSlotDateAndTime(): void {
        foreach ( [ [ '2031-13-40', '10:00' ], [ '2031-03-10', '25:70' ] ] as $selection ) {
            try {
                App::patient_binding_promoter()->prepare_booking_clinic(
                    1,
                    1,
                    $selection[0],
                    $selection[1],
                    1,
                    1,
                    time(),
                    'missing-session-token'
                );
                self::fail( 'Invalid slot data must be rejected.' );
            } catch ( BookingException $exception ) {
                self::assertSame( PatientAccess::PROOF_FAILED_CODE, $exception->errorCode );
                self::assertSame( 403, $exception->httpStatus );
            }
        }
    }

    public function testMethodAcceptsOnlySlotIdentityAndSessionContext(): void {
        $method = new \\ReflectionMethod( App::patient_binding_promoter(), 'prepare_booking_clinic' );
        self::assertSame(
            [ 'wp_user_id', 'clinician_id', 'slot_date', 'slot_time', 'slot_id', 'location_id', 'now', 'session_token' ],
            array_map( static fn ( \\ReflectionParameter $parameter ): string => $parameter->getName(), $method->getParameters() )
        );
    }

    public function testCopiesOnlyApprovedSourceFields(): void {
        $source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Application/Auth/PatientBindingPromoter.php' );
        self::assertStringContainsString( "'first_name'  => $source['first_name']", $source );
        self::assertStringContainsString( "'last_name'   => $source['last_name']", $source );
        self::assertStringContainsString( "'mobile'      => $mobile", $source );
        self::assertStringContainsString( "'national_id' => $source['national_id']", $source );
        self::assertStringContainsString( "'birth_date'  => $source['birth_date']", $source );
        self::assertStringNotContainsString( "'identity_id' => $source", $source );
        self::assertStringNotContainsString( "'mrn'         => $source", $source );
    }
}
