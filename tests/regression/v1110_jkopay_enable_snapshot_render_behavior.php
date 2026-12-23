<?php
/**
 * Offline rendering contract for the JKoPay enable snapshot.
 * Run with YS_CART_CORE_ROOT set to a local YS CART core export.
 */

declare( strict_types=1 );

$root = dirname( __DIR__, 2 );
$core = getenv( 'YS_CART_CORE_ROOT' );
if ( ! is_string( $core ) || ! is_file( $core . '/tests/Support/src-autoload.php' )
	|| ! is_file( $core . '/src/Core/Provider/YSProviderLifecycleState.php' ) ) {
	fwrite( STDERR, "HOST_GATE: set YS_CART_CORE_ROOT to a core export with the provider lifecycle API.\n" );
	exit( 2 );
}

$fixture_path = $root . '/tests/fixtures/unify-a10/legacy.json';
$fixture = json_decode( file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );
$legacy_template = $root . '/' . $fixture['legacy_template'];
if ( str_contains( file_get_contents( $legacy_template ), "\r\n" ) ) {
	fwrite( STDERR, "HOST_GATE: use LF checkout bytes for the pinned legacy template.\n" );
	exit( 2 );
}
$probe_file = $root . '/tests/Support/unify-a10-render-probe.php';

$render = static function ( string $mode, array $case ) use ( $probe_file, $root, $fixture_path ): array {
	$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), $probe_file, $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture_path ];
	$descriptors = [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ];
	$process = proc_open( $command, $descriptors, $pipes, $root, null, [ 'bypass_shell' => true ] );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Could not start the render probe.' );
	}
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$rc = proc_close( $process );
	if ( 0 !== $rc || '' !== $stderr ) {
		throw new RuntimeException( 'Render probe failed: ' . $mode . ' rc=' . $rc . ' ' . $stderr );
	}
	return json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
};

$pass = $fail = 0;
$check = static function ( string $label, bool $ok ) use ( &$pass, &$fail ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
};
foreach ( array_slice( $fixture['cases'], 0, 2 ) as $case ) {
	$legacy = $render( 'core2', $case );
	$check( 'legacy bytes ' . $case['id'], $case['status'] === $legacy['status'] && $case['sha256'] === hash( 'sha256', $legacy['html'] ) );
}

foreach ( [ 'v3-legacy', 'kh' ] as $mode ) {
	// The toggle is on only when both the provider and the payment method are on.
	foreach ( [ [ '1', true, '1' ], [ '1', false, '0' ], [ '0', true, '0' ], [ '0', false, '0' ] ] as [ $provider_on, $method_on, $enabled ] ) {
		// Deliberately give the old key the opposite state.
		$other = '0' === $enabled ? '1' : '0';
		$result = $render( $mode, [
			'provider_lifecycle' => true,
			'settings' => [
				'ys_provider_ys_jkopay_enabled' => $provider_on,
				'ys_ec_jkopay_enabled' => $other,
				'ys_ec_jkopay_test_mode' => '0',
				'ys_capability_ys_jkopay_payment_enabled' => '1',
				'ys_methods_payment_state' => json_encode( [ 'ys_ec_jkopay' => [ 'enabled' => $method_on ] ], JSON_THROW_ON_ERROR ),
			],
			'get' => [],
		] );
		$document = new DOMDocument();
		$prior_errors = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8">' . $result['html'] );
		libxml_clear_errors();
		libxml_use_internal_errors( $prior_errors );
		$xpath = new DOMXPath( $document );
		$form = '//form[@method="post" and @action="https://a10.example.test/wp-admin/admin-post.php"]';
		$toggle = $xpath->query( $form . '//input[@name="ys_ec_jkopay_enabled"]' );
		$snapshot = $xpath->query( $form . '//input[@name="ys_ec_jkopay_enabled_snapshot"]' );
		$expected_theme = 'kh' === $mode ? [ true, true, true ] : [ true, true, false ];
		$check( $mode . ' provider=' . $provider_on . ' method=' . ( $method_on ? '1' : '0' ) . ' shows enabled=' . $enabled . ' and posts the checkbox snapshot',
			200 === $result['status'] && $expected_theme === $result['predicate_fixture'] && 1 === $xpath->query( $form )->length
			&& 1 === $toggle->length && 'checkbox' === $toggle->item( 0 )->getAttribute( 'type' )
			&& ( '1' === $enabled ) === $toggle->item( 0 )->hasAttribute( 'checked' )
			&& 1 === $snapshot->length && 'hidden' === $snapshot->item( 0 )->getAttribute( 'type' )
			&& $enabled === $snapshot->item( 0 )->getAttribute( 'value' ) );
	}
}

echo "RESULT PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
