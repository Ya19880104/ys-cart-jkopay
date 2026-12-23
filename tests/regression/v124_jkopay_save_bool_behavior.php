<?php
/** Save-result behavior against finite hosts and an explicitly supplied exact Core lifecycle source. */
declare( strict_types = 1 );

function jko124_arg( string $name, string $default = '' ): string {
    foreach ( array_slice( $GLOBALS['argv'], 1 ) as $arg ) {
        if ( str_starts_with( $arg, '--' . $name . '=' ) ) { return substr( $arg, strlen( $name ) + 3 ); }
    }
    return $default;
}
if ( 8 !== PHP_MAJOR_VERSION || 5 !== PHP_MINOR_VERSION ) { fwrite( STDERR, "PHP 8.5 is required.\n" ); exit( 2 ); }
$root = rtrim( jko124_arg( 'source-root', dirname( __DIR__, 2 ) ), '/\\' );
$core = jko124_arg( 'core-file' );
$shape = jko124_arg( 'core-shape', 'rmw' );
if ( '' === $core || ! is_file( $core ) || ! in_array( $shape, [ 'legacy-void', 'modern', 'rmw' ], true ) ) {
    fwrite( STDERR, "Supply an exact --core-file and --core-shape=legacy-void|modern|rmw.\n" ); exit( 2 );
}
$fixture = dirname( __DIR__ ) . '/Support/jkopay-save-bool-fixture.php';
$cases = [ 'modern-false', 'modern-provider-false', 'modern-success', 'legacy-bool-false', 'legacy-provider-false', 'legacy-bool-success', 'legacy-void-success', 'legacy-void-disable', 'legacy-void-method-silent', 'legacy-void-provider-silent', 'legacy-null-success', 'legacy-null-method-silent', 'legacy-null-provider-silent', 'absent-success', 'error-notice', 'interleaved-flags', 'unknown-error-success', 'success-notice' ];
$real = match( $shape ) {
    'legacy-void' => [ 'real-success' ],
    'modern' => [ 'real-success', 'real-nochange', 'real-cas-false', 'real-provider-false', 'real-mirror-false' ],
    'rmw' => [ 'real-success', 'real-nochange', 'real-method-read-error', 'real-cas-false', 'real-lost-twice', 'real-lost-once', 'real-provider-false', 'real-mirror-false' ],
};
$rows = [];
$run = static function( string $name, array $command ) use (&$rows): void {
    $pipes = [];
    $process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, null, null, [ 'bypass_shell' => true ] );
    if ( ! is_resource( $process ) ) { $rows[] = [ 'case'=>$name, 'pass'=>false, 'child_error'=>'child start failed' ]; return; }
    fclose( $pipes[0] ); $stdout = stream_get_contents( $pipes[1] ); fclose( $pipes[1] );
    $stderr = stream_get_contents( $pipes[2] ); fclose( $pipes[2] ); $exit = proc_close( $process );
    $result = json_decode( $stdout, true );
    $rows[] = [ 'case'=>$name, 'pass'=>0 === $exit && '' === $stderr && true === ($result['pass'] ?? null), 'exit'=>$exit,
        'checks'=>$result['checks'] ?? [], 'observed'=>$result['observed'] ?? [], 'stderr'=>$stderr, 'child_error'=>is_array($result) ? null : $stdout ];
};
foreach ( array_merge( $cases, $real ) as $case ) {
    $run( $case, [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), $fixture, '--case=' . $case, '--source=' . $root . '/src/Gateway/Jkopay/YSJkopaySettings.php', '--core-file=' . $core ] );
}
// The actual bootstrap, gateway/reconciler and route registration remain callable independently of admin notices.
$run( 'checkout-registration', [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), __DIR__ . '/v123_jkopay_core_requirement_behavior.php', '--case=equal', '--source-root=' . $root ] );
$pass = count( array_filter( $rows, static fn(array $r):bool => true === $r['pass'] ) );
echo json_encode( [ 'scope'=>'offline real Settings/template and exact Core lifecycle; finite host; no HTTP/native DB', 'source_root'=>$root,
    'core_file'=>$core, 'core_sha256'=>hash_file('sha256',$core), 'core_shape'=>$shape, 'pass'=>$pass, 'fail'=>count($rows)-$pass, 'rows'=>$rows ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ), "\n";
exit( $pass === count($rows) ? 0 : 1 );
