<?php
/** Node gate for the 219 refund-dialog idempotency contract; missing node = FAIL, not skip. */
declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class RefundDialogIdempotency219Test extends TestCase {

	private const SPEC_JS = 'js/refund-dialog-idempotency.spec.js';

	private function plugin_file( string $rel ): string {
		$path = dirname( __DIR__, 2 ) . '/' . $rel;
		self::assertFileExists( $path, $rel . ' must exist' );
		$src = (string) file_get_contents( $path );
		self::assertNotSame( '', $src, $rel . ' must not be empty' );
		return $src;
	}

	public function test_refund_dialog_idempotency_spec_passes_with_node(): void {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		self::assertNotSame( '', $node, 'node binary must be available in CI.' );
		$spec    = dirname( __DIR__ ) . '/' . self::SPEC_JS;
		$output  = [];
		$exit    = 0;
		self::assertFileExists( $spec );
		exec( $node . ' ' . escapeshellarg( $spec ) . ' 2>&1', $output, $exit );
		self::assertSame( 0, $exit, "refund-dialog-idempotency.spec.js failed:\n" . implode( "\n", $output ) );
	}

	/** Guard against a silent pass: the spec loads the shipped admin page. */
	public function test_spec_is_wired_to_the_shipped_page(): void {
		$spec = (string) file_get_contents( dirname( __DIR__ ) . '/' . self::SPEC_JS );
		self::assertStringContainsString( "src/Admin/SecretaryFinancePage.php", $spec );
		$page = $this->plugin_file( 'src/Admin/SecretaryFinancePage.php' );
		self::assertStringContainsString( 'var refundIntent = null;', $page, 'refund intent state must be shipped' );
		self::assertStringContainsString( 'function refundKeyFor(', $page );
		self::assertStringContainsString( 'function clearRefundIntent(', $page );
		self::assertStringContainsString( 'function refundRetryMessage(', $page );
		self::assertStringContainsString( 'function newIdempotencyKey(', $page );
		self::assertStringContainsString( 'getRandomValues', $page );
	}
}
