<?php
declare(strict_types=1); // phpcs:ignoreFile -- standalone CLI script for the owner's offline machine: no WordPress APIs are loaded there and the file is outside the release ZIP.
// gen.php — throwaway Ed25519 LICENSE keypair (PHP 8 + sodium).
// Usage: php gen.php [license.key]
// Writes base64(64-byte secret key) to the file, mode 0600, refuses an existing file.
// Prints ONLY the public key (base64, 44 chars): put that in LicenseKeys.php.
// The key lands next to this script (tools/license-signing/), not in the
// directory the shell happens to be in, so the folder .gitignore covers it.
$target = $argv[1] ?? __DIR__ . DIRECTORY_SEPARATOR . 'license.key';
if ( file_exists( $target ) ) {
	fwrite( STDERR, "REFUSED: $target already exists — delete it yourself if you mean to replace the key\n" );
	exit( 1 );
}
if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
	fwrite( STDERR, "PHP sodium extension is missing\n" );
	exit( 2 );
}
$kp = sodium_crypto_sign_keypair();
$sk = sodium_crypto_sign_secretkey( $kp );
$pk = sodium_crypto_sign_publickey( $kp );
$fh = fopen( $target, 'x' );           // 'x' = create, fail if it exists (O_EXCL)
if ( false === $fh ) {
	fwrite( STDERR, "REFUSED: failed to create $target\n" );
	exit( 1 );
}
chmod( $target, 0600 );
fwrite( $fh, base64_encode( $sk ) . "\n" );
fclose( $fh );
echo base64_encode( $pk ), "\n";
