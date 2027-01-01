<?php
/** Source-level contract for the 219 refund-claim errno classification. */
declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class RefundClaimErrno219Test extends TestCase {

	private function refund_repository_source(): string {
		$path = dirname( __DIR__, 2 ) . '/src/Infrastructure/Repository/RefundRepository.php';
		self::assertFileExists( $path );
		return (string) file_get_contents( $path );
	}

	public function test_claim_uses_core_wpdb_mysqli_errno_and_maps_lock_timeout_to_409(): void {
		$source = $this->refund_repository_source();
		// WordPress 7.1.3 wpdb has no last_errno property; the mysqli handle
		// is read through wpdb::__get( 'dbh' ) as in CpmsDb::ensureNoSqlError().
		self::assertStringContainsString( "__get( 'dbh' )", $source );
		self::assertStringContainsString( 'instanceof \\mysqli', $source );
		self::assertStringNotContainsString( 'last_errno', $source, 'core wpdb has no last_errno property' );
		self::assertStringContainsString( '1062 === $errno', $source );
		self::assertStringContainsString( '1205 === $errno', $source );
		self::assertStringContainsString( 'CLINIC_REFUND_CLAIM_RACE', $source );
		self::assertStringContainsString( '409', $source );
	}
}
