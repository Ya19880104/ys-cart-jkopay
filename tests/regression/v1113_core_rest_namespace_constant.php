<?php
declare(strict_types=1);

/**
 * 1.1.13：測試連線的 REST 路由要能同時配合 YS CART 命名空間常數的新舊兩種名稱，自己也不能再有名為 NAMESPACE 的類別常數。
 *
 * PHP 8.6 棄用名為 namespace 的類別常數，YS CART 改叫 REST_NAMESPACE；較舊的版本只有 NAMESPACE。
 * 類別常數定義後不能改，所以每一種 YS CART 各用一個 PHP 行程：
 *   legacy   只有舊名稱（YS CART 3.0.5 以前）
 *   dual     兩個都有、值相同（3.0.6 起）
 *   prefer   兩個都有、舊名稱的值不對：證明用的是新名稱
 *   new-only 只有新名稱
 *
 * 用法：php v1113_core_rest_namespace_constant.php
 */

$modes = [ 'legacy', 'dual', 'prefer', 'new-only' ];
$root  = dirname( __DIR__, 2 );
if ( ! isset( $argv[1] ) ) {
    $failed = 0;
    foreach ( $modes as $mode ) {
        $out     = tmpfile();
        $process = proc_open( [ PHP_BINARY, '-n', '-d', 'error_reporting=32767', '-d', 'display_errors=1', __FILE__, $mode ], [ 1 => $out, 2 => $out ], $pipes );
        $code    = is_resource( $process ) ? proc_close( $process ) : -1;
        rewind( $out );
        $text = trim( (string) stream_get_contents( $out ) );
        fclose( $out );
        $ok      = 0 === $code && 'routes 3' === $text;
        $failed += $ok ? 0 : 1;
        echo ( $ok ? 'PASS ' : 'FAIL ' ) . $mode . ': ' . $text . "\n";
    }

    $declared = [];
    $scanned  = 0;
    foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
        if ( 'php' !== $file->getExtension() ) {
            continue;
        }
        ++$scanned;
        if ( 1 === preg_match( '/\bconst\s+(?:[\w\\\\|?]+\s+)?NAMESPACE\s*=/i', (string) file_get_contents( $file->getPathname() ) ) ) {
            $declared[] = $file->getFilename();
        }
    }
    $ok      = $scanned > 0 && [] === $declared;
    $failed += $ok ? 0 : 1;
    echo ( $ok ? 'PASS ' : 'FAIL ' ) . 'no class constant named NAMESPACE in ' . $scanned . ' files ' . implode( ' ', $declared ) . "\n";
    echo ( 5 - $failed ) . ' passed, ' . $failed . " failed\n";
    exit( 0 === $failed ? 0 : 1 );
}

$mode = $argv[1];
if ( ! in_array( $mode, $modes, true ) ) {
    throw new InvalidArgumentException( 'unknown mode' );
}
define( 'ABSPATH', $root . '/' );
const EXPECTED = 'ys-ecommerce-headless/v1';
$constants     = 'new-only' === $mode ? '' : 'public const NAMESPACE = ' . var_export( 'prefer' === $mode ? 'retired/v0' : EXPECTED, true ) . ';';
$constants    .= 'legacy' === $mode ? '' : 'public const REST_NAMESPACE = ' . var_export( EXPECTED, true ) . ';';
eval( 'namespace YangSheep\Ecommerce\Api\Storefront; final class YSRouteRegistrar {' . $constants . '}' );
spl_autoload_register( static function ( string $class ) use ( $root ): void {
    $prefix = 'YangSheep\\YSCartJkopay\\';
    $file   = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
    if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
        require_once $file;
    }
} );
$registered = [];
function register_rest_route( string $namespace, string $route, array $args ): bool {
    $GLOBALS['registered'][] = $args['methods'] . ' ' . $namespace . $route;
    return true;
}

YangSheep\YSCartJkopay\Api\Admin\YSJkopayTestConnectionController::register_routes();
YangSheep\YSCartJkopay\Api\YSJkopayCallbackController::register_routes();
$expected = [
    'POST ' . EXPECTED . '/admin/jkopay/test-connection',
    'POST ' . EXPECTED . '/payment/jkopay/callback',
    'POST ' . EXPECTED . '/payment/jkopay/confirm',
];
if ( $registered !== $expected ) {
    echo 'routes differ: ' . implode( ' ', array_diff( $registered, $expected ) );
    exit( 1 );
}
echo 'routes ' . count( $registered );
