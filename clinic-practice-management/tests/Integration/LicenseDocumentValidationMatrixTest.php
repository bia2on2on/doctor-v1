<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Licensing\LicenseService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseGate;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Domain\Licensing\LicenseStatus;
use ClinicCore\Domain\Licensing\SignedLicenseGate;
use ClinicCore\Infrastructure\Licensing\HttpVendorGateway;
use ClinicCore\Infrastructure\Licensing\LicenseGatewayException;
use ClinicCore\Infrastructure\Licensing\VendorGateway;
use ClinicCore\Infrastructure\Repository\LicenseRepository;
use WP_UnitTestCase;

/**
 * License document validation matrix — pins rejection of bad documents and suspended enforcement.
 *
 * Entry points are LicenseService methods only; no admin handler is called.
 * Signing uses LicenseSignature::canonicalJson with a test Ed25519 keypair.
 * HTTP is stubbed with pre_http_request; the counter pins zero-call cells.
 */
final class LicenseDocumentValidationMatrixTest extends WP_UnitTestCase
{
    private string $keypair = '';
    private int $httpCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_license_state' ) );
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        remove_all_filters( 'cpms_license_dev_mode' );

        if ( ! LicenseSignature::available() ) {
            $this->fail( 'sodium extension is required for license document checks' );
        }
        $this->keypair = sodium_crypto_sign_keypair();
        $publicKeyB64 = base64_encode( sodium_crypto_sign_publickey( $this->keypair ) );
        $ring = [ 'matrix-test' => $publicKeyB64 ];
        add_filter( 'cpms_license_public_key', static fn (): string => $publicKeyB64 );
        add_filter( 'cpms_license_public_keys', static fn (): array => $ring );

        $this->httpCalls = 0;
        add_filter(
            'pre_http_request',
            function ( $pre, array $args, string $url ) {
                $this->httpCalls++;
                return new \WP_Error( 'http_request_failed', 'blocked in test' );
            },
            10,
            3
        );
    }

    protected function tearDown(): void
    {
        remove_all_filters( 'cpms_license_public_key' );
        remove_all_filters( 'cpms_license_public_keys' );
        remove_all_filters( 'pre_http_request' );
        remove_all_filters( 'cpms_license_dev_mode' );
        parent::tearDown();
    }

    /**
     * Reached guard: LicenseService.php:334 verify_license_document passes for a valid legacy document.
     * Fails without: removing the signature check would still store the document, so this control pins the check.
     */
    public function testValidSignedDocumentIsAccepted(): void
    {
        $service = $this->service();
        $payload = $this->validPayload( $service );
        $document = $this->signedDocument( $payload );

        $meta = $service->activateWithDocument( $document['payload_json'], $document['signature_b64'] );

        $this->assertSame( LicenseStatus::ACTIVE, $meta['status'] );
        $this->assertNotNull( ( new LicenseRepository( App::db() ) )->state() );
        $this->assertSame( 0, $this->httpCalls );
    }

    /**
     * Reached guard: LicenseService.php:244-245 json_decode check throws CLINIC_LICENSE_MALFORMED.
     * Fails without: removing the json_decode check would pass a null payload to verifyAndStore.
     */
    public function testMalformedJsonDocumentIsRejected(): void
    {
        $service = $this->service();
        $before = $this->installRowCount();

        try {
            $service->activateWithDocument( '{not-json', 'AAAA' );
            $this->fail( 'Expected CLINIC_LICENSE_MALFORMED' );
        } catch ( LicenseGatewayException $exception ) {
            $this->assertSame( 'CLINIC_LICENSE_MALFORMED', $exception->apiCode() );
        }

        $this->assertNull( ( new LicenseRepository( App::db() ) )->state() );
        $this->assertSame( $before, $this->installRowCount() );
        $this->assertSame( 0, $this->httpCalls );
    }

    /**
     * Reached guard: LicenseService.php:222 isConfigured check throws CLINIC_LICENSE_NOT_CONFIGURED.
     * Fails without: removing the isConfigured check would call the gateway activate path and trigger HTTP.
     */
    public function testUnconfiguredGatewayIsRejectedWithoutHttp(): void
    {
        $gateway = new class implements VendorGateway {
            public function isConfigured(): bool
            {
                return false;
            }

            public function activate( array $request ): array
            {
                wp_remote_post( 'https://license.example.com/activate', [ 'body' => 'x' ] );
                throw new \RuntimeException( 'gateway activate must not be called' );
            }

            public function refresh( array $request ): array
            {
                throw new \RuntimeException( 'gateway refresh must not be called' );
            }
        };
        $service = $this->serviceWithGateway( $gateway );
        $before = $this->installRowCount();

        try {
            $service->activateWithKey( 'matrix-key-001' );
            $this->fail( 'Expected CLINIC_LICENSE_NOT_CONFIGURED' );
        } catch ( LicenseGatewayException $exception ) {
            $this->assertSame( 'CLINIC_LICENSE_NOT_CONFIGURED', $exception->apiCode() );
        }

        $this->assertNull( ( new LicenseRepository( App::db() ) )->state() );
        $this->assertSame( $before, $this->installRowCount() );
        $this->assertSame( 0, $this->httpCalls );
    }

    /**
     * Reached guard: LicenseService.php:320 product check throws CLINIC_LICENSE_INVALID.
     * Fails without: removing the product check would store a document for another product.
     */
    public function testWrongProductIsRejected(): void
    {
        $service = $this->service();
        $payload = $this->validPayload( $service, [ 'product' => 'other-product' ] );
        $document = $this->signedDocument( $payload );
        $before = $this->installRowCount();

        try {
            $service->activateWithDocument( $document['payload_json'], $document['signature_b64'] );
            $this->fail( 'Expected CLINIC_LICENSE_INVALID' );
        } catch ( LicenseGatewayException $exception ) {
            $this->assertSame( 'CLINIC_LICENSE_INVALID', $exception->apiCode() );
        }

        $this->assertNull( ( new LicenseRepository( App::db() ) )->state() );
        $this->assertSame( $before, $this->installRowCount() );
    }

    /**
     * Reached guard: LicenseService.php:329-330 license_id check throws CLINIC_LICENSE_INVALID.
     * Fails without: removing the license_id check would store a document with an empty license identifier.
     */
    public function testEmptyLicenseIdIsRejected(): void
    {
        $service = $this->service();
        $payload = $this->validPayload( $service, [ 'license_id' => '' ] );
        $document = $this->signedDocument( $payload );
        $before = $this->installRowCount();

        try {
            $service->activateWithDocument( $document['payload_json'], $document['signature_b64'] );
            $this->fail( 'Expected CLINIC_LICENSE_INVALID' );
        } catch ( LicenseGatewayException $exception ) {
            $this->assertSame( 'CLINIC_LICENSE_INVALID', $exception->apiCode() );
        }

        $this->assertNull( ( new LicenseRepository( App::db() ) )->state() );
        $this->assertSame( $before, $this->installRowCount() );
    }

    /**
     * Reached guard: LicenseService.php:329-330 expires_at check throws CLINIC_LICENSE_INVALID.
     * Fails without: removing the expires_at check would store a document with a non-positive expiry.
     */
    public function testNonPositiveExpiryIsRejected(): void
    {
        $service = $this->service();
        $payload = $this->validPayload( $service, [ 'expires_at' => 0, 'issued_at' => 0 ] );
        $document = $this->signedDocument( $payload );
        $before = $this->installRowCount();

        try {
            $service->activateWithDocument( $document['payload_json'], $document['signature_b64'] );
            $this->fail( 'Expected CLINIC_LICENSE_INVALID' );
        } catch ( LicenseGatewayException $exception ) {
            $this->assertSame( 'CLINIC_LICENSE_INVALID', $exception->apiCode() );
        }

        $this->assertNull( ( new LicenseRepository( App::db() ) )->state() );
        $this->assertSame( $before, $this->installRowCount() );
    }

    /**
     * Reached guard: LicenseService.php:329-330 issued_at check throws CLINIC_LICENSE_INVALID.
     * Fails without: removing the issued_at check would store a document where issue time is after expiry.
     */
    public function testIssuedAfterExpiryIsRejected(): void
    {
        $service = $this->service();
        $now = time();
        $payload = $this->validPayload( $service, [ 'issued_at' => $now + 1000, 'expires_at' => $now + 500 ] );
        $document = $this->signedDocument( $payload );
        $before = $this->installRowCount();

        try {
            $service->activateWithDocument( $document['payload_json'], $document['signature_b64'] );
            $this->fail( 'Expected CLINIC_LICENSE_INVALID' );
        } catch ( LicenseGatewayException $exception ) {
            $this->assertSame( 'CLINIC_LICENSE_INVALID', $exception->apiCode() );
        }

        $this->assertNull( ( new LicenseRepository( App::db() ) )->state() );
        $this->assertSame( $before, $this->installRowCount() );
    }

    /**
     * Reached guard: LicenseSignature.php:103 public_key_for returns null for an unknown key_id.
     * Fails without: falling back to the legacy key would accept the document.
     */
    public function testUnknownKeyIdIsRejected(): void
    {
        $service = $this->service();
        $payload = $this->validPayload( $service, [ 'schema_version' => 2, 'key_id' => 'unknown-key' ] );
        $document = $this->signedDocument( $payload );
        $before = $this->installRowCount();

        try {
            $service->activateWithDocument( $document['payload_json'], $document['signature_b64'] );
            $this->fail( 'Expected CLINIC_LICENSE_INVALID' );
        } catch ( LicenseGatewayException $exception ) {
            $this->assertSame( 'CLINIC_LICENSE_INVALID', $exception->apiCode() );
        }

        $this->assertNull( ( new LicenseRepository( App::db() ) )->state() );
        $this->assertSame( $before, $this->installRowCount() );
    }

    /**
     * Reached guard: SignedLicenseGate.php:112 allowsNewBusiness returns false for suspended.
     * Fails without: removing the BLOCKED_UNDER_RESTRICTION check would allow new business under suspended state.
     */
    public function testSuspendedDocumentBlocksNewBusinessButAllowsCancel(): void
    {
        $service = $this->service();
        $payload = $this->validPayload( $service, [ 'suspended' => true ] );
        $document = $this->signedDocument( $payload );
        $service->activateWithDocument( $document['payload_json'], $document['signature_b64'] );

        $this->assertSame( LicenseStatus::SUSPENDED, $service->currentState()['status'] );

        $gate = new SignedLicenseGate( $service );
        $this->assertFalse( $gate->assert( LicenseGate::OP_APPOINTMENT_BOOK )->allowed );
        $this->assertFalse( $gate->assert( LicenseGate::OP_PATIENT_CREATE )->allowed );
        $this->assertTrue( $gate->assert( LicenseGate::OP_APPOINTMENT_CANCEL )->allowed );
    }

    /**
     * Reached guard: LicenseService.php:258 state row check throws CLINIC_LICENSE_NOT_ACTIVATED.
     * Fails without: removing the state check would call the gateway refresh path and trigger HTTP.
     */
    public function testRefreshWithoutStateIsRejectedWithoutHttp(): void
    {
        $service = $this->service( [ 'server_url' => 'https://license.example.com' ] );
        $this->assertNull( ( new LicenseRepository( App::db() ) )->state() );

        try {
            $service->refresh();
            $this->fail( 'Expected CLINIC_LICENSE_NOT_ACTIVATED' );
        } catch ( LicenseGatewayException $exception ) {
            $this->assertSame( 'CLINIC_LICENSE_NOT_ACTIVATED', $exception->apiCode() );
        }

        $this->assertSame( 0, $this->httpCalls );
    }

    private function service( array $settings = [] ): LicenseService
    {
        $db = App::db();
        return new LicenseService( new LicenseRepository( $db ), new HttpVendorGateway( $settings ), $db );
    }

    private function serviceWithGateway( VendorGateway $gateway ): LicenseService
    {
        $db = App::db();
        return new LicenseService( new LicenseRepository( $db ), $gateway, $db );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function validPayload( LicenseService $service, array $overrides = [] ): array
    {
        $base = [
            'product' => 'cpms',
            'license_id' => 'lic-matrix-001',
            'install_id' => $service->installId(),
            'issued_at' => time() - 60,
            'expires_at' => time() + 30 * 86400,
            'revoked' => false,
            'suspended' => false,
            'entitlements' => [ 'features' => [ 'handwriting' => true ] ],
        ];
        return array_merge( $base, $overrides );
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{payload_json: string, signature_b64: string}
     */
    private function signedDocument( array $payload ): array
    {
        $message = LicenseSignature::canonicalJson( $payload );
        $signature = base64_encode( sodium_crypto_sign_detached( $message, sodium_crypto_sign_secretkey( $this->keypair ) ) );
        return [
            'payload_json' => (string) json_encode( $payload, JSON_UNESCAPED_UNICODE ),
            'signature_b64' => $signature,
        ];
    }

    private function installRowCount(): int
    {
        $value = App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_license_install' ) );
        return (int) $value;
    }
}
