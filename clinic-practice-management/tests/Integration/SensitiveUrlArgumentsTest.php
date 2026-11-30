<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;

final class SensitiveUrlArgumentsTest extends WP_UnitTestCase {
    public function testRouteRegistrySensitiveReadArguments(): void {
        rest_do_request( new WP_REST_Request( 'GET', '/clinic/v1/patient/me' ) );
        $routes = rest_get_server()->get_routes();
        self::assertNotEmpty( $routes );
        self::assertArrayHasKey( '/clinic/v1/patient/me', $routes );
        $checked = 0;
        foreach ( $routes as $path => $endpoints ) {
            if ( ! str_starts_with( $path, '/clinic/v1/' ) ) {
                continue;
            }
            foreach ( $endpoints as $endpoint ) {
                if ( ! is_array( $endpoint ) || empty( $endpoint['methods'] ) ) {
                    continue;
                }
                foreach ( [ 'GET', 'HEAD', 'DELETE' ] as $method ) {
                    if ( empty( $endpoint['methods'][ $method ] ) ) {
                        continue;
                    }
                    ++$checked;
                    foreach ( array_keys( $endpoint['args'] ?? [] ) as $arg ) {
                        self::assertSame( 0, preg_match( '/national|nid|otp|password/i', $arg ), $method . ' ' . $path . ' ' . $arg );
                    }
                }
            }
        }
        self::assertGreaterThan( 0, $checked );
    }
}
