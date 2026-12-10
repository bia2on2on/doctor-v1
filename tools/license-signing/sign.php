<?php
declare(strict_types=1); // phpcs:ignoreFile -- standalone CLI script for the owner's offline machine: no WordPress APIs are loaded there and the file is outside the release ZIP.
// sign.php — sign a license document exactly like CPMS canonicalizes it.
// Usage: php sign.php doc.json [license.key]
// Without a second argument the key is read from license.key next to this script
// (where gen.php writes it), so the command also works from a different working directory.
// Prints: the canonical message, a line with ---, then base64(detached Ed25519 signature).
$docFile = $argv[1] ?? 'doc.json';
$keyFile = $argv[2] ?? __DIR__ . DIRECTORY_SEPARATOR . 'license.key';
if ( ! is_file( $docFile ) ) { fwrite( STDERR, "missing $docFile\n" ); exit( 1 ); }
if ( ! is_file( $keyFile ) ) { fwrite( STDERR, "missing $keyFile\n" ); exit( 1 ); }
$doc = json_decode( (string) file_get_contents( $docFile ), true );
if ( ! is_array( $doc ) ) { fwrite( STDERR, "doc.json is not a JSON object\n" ); exit( 1 ); }
$sk = base64_decode( trim( (string) file_get_contents( $keyFile ) ), true );
if ( false === $sk || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $sk ) ) {
	fwrite( STDERR, "license.key is not a base64 64-byte Ed25519 secret key\n" );
	exit( 1 );
}
// Same canonicalization as ClinicCore\Domain\Licensing\LicenseSignature::canonicalJson().
$sort = function ( array &$arr ) use ( &$sort ): void {
	ksort( $arr, SORT_STRING );
	foreach ( $arr as &$v ) { if ( is_array( $v ) ) { $sort( $v ); } }
	unset( $v );
};
$sort( $doc );
$message = (string) json_encode( $doc, JSON_UNESCAPED_UNICODE );
// json_encode escapes "/" as "\/" — no other toolchain reproduces that byte, so refuse it.
if ( false !== strpos( $message, '/' ) ) {
	fwrite( STDERR, "REFUSED: the document contains \"/\" — CPMS would sign it as \\/ and no other tool can reproduce the message\n" );
	exit( 3 );
}
echo $message, "\n---\n", base64_encode( sodium_crypto_sign_detached( $message, $sk ) ), "\n";
