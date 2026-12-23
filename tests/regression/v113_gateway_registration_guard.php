<?php
/**
 * v1.1.4 regression: disabled JKoPay must not be selectable at checkout.
 * Since 1.1.11 it stays registered while credentials exist (refunds of earlier orders);
 * the checkout list itself is covered by v1111_refund_after_disable_behavior.
 */

declare( strict_types = 1 );

if ( PHP_SAPI !== 'cli' && ! defined( 'ABSPATH' ) ) {
	exit;
}

$root   = dirname( __DIR__, 2 );
$main   = file_get_contents( $root . '/ys-cart-jkopay.php' ) ?: '';
$plugin = file_get_contents( $root . '/src/Plugin.php' ) ?: '';
$settings = file_get_contents( $root . '/src/Gateway/Jkopay/YSJkopaySettings.php' ) ?: '';

$pass = 0;
$fail = 0;

function v113_check( string $label, bool $ok ): void {
	global $pass, $fail;

	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$pass++;
		return;
	}

	echo "[FAIL] {$label}\n";
	$fail++;
}

preg_match( '/Version:\s*([0-9.]+)/', $main, $version_match );
preg_match( "/YS_CART_JKOPAY_VERSION['\"]\s*,\s*['\"]([0-9.]+)['\"]/", $main, $constant_match );

v113_check(
	'plugin version is v1.1.4 or newer',
	version_compare( (string) ( $version_match[1] ?? '' ), '1.1.4', '>=' )
		&& version_compare( (string) ( $constant_match[1] ?? '' ), '1.1.4', '>=' )
);

v113_check(
	'provider manifest is registered for admin setup access',
	str_contains( $plugin, "ys_ec_provider_manifests" )
		&& str_contains( $plugin, 'register_manifest' )
		&& is_readable( $root . '/manifest.php' )
		&& str_contains( (string) file_get_contents( $root . '/manifest.php' ), "'slug'                => 'ys-provider-jkopay'" )
);

v113_check(
	'gateway registration needs the enabled setting, or saved credentials so that earlier orders can still be refunded',
	(bool) preg_match( '/function\s+register_gateway\s*\([^)]*\)\s*:\s*void\s*\{[^}]*YSGatewayRegistry::class[^}]*\&\&\s*\(\s*\$this->is_payment_enabled\(\)\s*\|\|\s*\(\s*new\s+YSJkopayClient\(\)\s*\)->is_configured\(\)\s*\)[^}]*YSGatewayRegistry::register/s', $plugin )
);

v113_check(
	'enabled guard uses provider lifecycle state with legacy fallback',
	str_contains( $plugin, 'function is_payment_enabled()' )
		&& str_contains( $plugin, 'YSProviderLifecycleState' )
		&& str_contains( $plugin, "is_capability_enabled( 'ys_jkopay', 'payment', self::manifest() )" )
		&& str_contains( $plugin, "get_setting( 'ys_ec_jkopay_enabled', '0' )" )
		&& str_contains( $plugin, "return '1' ===" )
);

v113_check(
	'legacy provider/menu hooks are not used',
	! str_contains( $plugin, "ys_ec_providers" )
		&& ! str_contains( $plugin, "ys_ec_admin_payment_menus" )
);

// Exercise the actual save path; a class alias or guarded legacy fallback
// must not fail merely because the old bulk-update spelling moved.
$mirror_ok = true;
$mirror_trace = [];
foreach ( [ 'modern-no-fresh', 'modern-false', 'legacy-void', 'legacy-void-disable', 'legacy-true-disable', 'absent-methods' ] as $case ) {
	$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), __DIR__ . '/provider_lifecycle_settings_contract.php', '--source=' . $root . '/src/Gateway/Jkopay/YSJkopaySettings.php', '--case=' . $case ];
	$process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root );
	if ( ! is_resource( $process ) ) {
		$mirror_ok = false;
		$mirror_trace[] = [ 'case' => $case, 'error' => 'unable to start isolated contract' ];
		continue;
	}
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$exit = proc_close( $process );
	$result = json_decode( $stdout, true );
	$ok = 0 === $exit && '' === $stderr && is_array( $result ) && 0 === ( $result['fail'] ?? null );
	$mirror_ok = $mirror_ok && $ok;
	$mirror_trace[] = [ 'case' => $case, 'exit' => $exit, 'stderr_bytes' => strlen( $stderr ), 'result' => $result ];
}
if ( ! $mirror_ok ) {
	echo '[DETAIL] lifecycle save contracts: ' . json_encode( $mirror_trace, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
}
v113_check(
	'settings save mirrors JKoPay through modern or guarded legacy APIs and rejects failed writes',
	$mirror_ok
);

// 舊核心退路：先 fresh 讀最新方法層再只改街口這一列（不吃快取，其他列與排序原樣保留）。
v113_check(
	'settings save reads fresh L3 state before updating the single JKoPay method',
	str_contains( $settings, "\$lifecycle::get_methods_state( 'payment', true ) : \$lifecycle::get_methods_state( 'payment' )" )
		&& str_contains( $settings, 'YSJkopayGateway::GATEWAY_ID' )
		&& str_contains( $settings, "\$state[ \$method_id ]['enabled']     = \$enabled;" )
		&& str_contains( $settings, "\$state[ \$method_id ]['provider_id'] = 'ys_jkopay';" )
		&& str_contains( $settings, "\$lifecycle::update_methods_state( 'payment', \$state )" )
);

echo "\nREGRESSION v113_gateway_registration_guard PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
