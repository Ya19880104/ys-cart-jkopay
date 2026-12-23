<?php
/** Offline bootstrap/notice behavior for the declared minimum Core; --source-root permits immutable base and private mutants. */
declare( strict_types = 1 );

namespace {
    function jko123_arg( string $name, string $default = '' ): string {
        foreach ( $GLOBALS['argv'] ?? [] as $arg ) {
            if ( str_starts_with( $arg, '--' . $name . '=' ) ) { return substr( $arg, strlen( $name ) + 3 ); }
        }
        return $default;
    }
    $jko123_root = rtrim( jko123_arg( 'source-root', dirname( __DIR__, 2 ) ), '/\\' );
    $jko123_case = jko123_arg( 'case' );
    $jko123_cases = [
        'low-partial', 'low-wp', 'low-settings', 'low-old-floor', 'low-auto-settle', 'equal', 'high', 'unknown', 'no-capability',
        'partial-no-render', 'settings-error-wp', 'settings-error-settings', 'settings-error-partial',
        'renderer-escape-wp', 'renderer-no-platform', 'settings-no-app', 'settings-no-open', 'settings-no-close',
    ];
    if ( '' === $jko123_case ) {
        if ( 8 !== PHP_MAJOR_VERSION || 5 !== PHP_MINOR_VERSION ) { fwrite( STDERR, "PHP 8.5 is required.\n" ); exit( 2 ); }
        $main = (string) file_get_contents( $jko123_root . '/ys-cart-jkopay.php' );
        $readme = (string) @file_get_contents( $jko123_root . '/README.md' );
        $rows = [
            [ 'case' => 'minimum-header', 'pass' => 1 === preg_match( '/^[ \t]*\*[ \t]*Requires YS CART:[ \t]*2\.69\.9[ \t]*\r?$/m', $main ), 'assertions' => 1 ],
            [ 'case' => 'minimum-readme', 'pass' => 1 === preg_match( '/^- YS CART 2\.69\.9\+[ \t]*\r?$/m', $readme ) && 0 === preg_match( '/YS CART 2\.(?:48\.4|61\.0)\+/', $readme ), 'assertions' => 2 ],
            [ 'case' => 'compatibility-class-file', 'pass' => is_file( $jko123_root . '/src/YSCoreCompatibility.php' ) && ! is_file( $jko123_root . '/src/CoreCompatibility.php' ), 'assertions' => 2 ],
        ];
        foreach ( $jko123_cases as $case ) {
            $command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), __FILE__, '--case=' . $case, '--source-root=' . $jko123_root ];
            $pipes = [];
            $process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, null, null, [ 'bypass_shell' => true ] );
            if ( ! is_resource( $process ) ) { $rows[] = [ 'case' => $case, 'pass' => false, 'error' => 'child could not start' ]; continue; }
            fclose( $pipes[0] );
            $stdout = stream_get_contents( $pipes[1] ); fclose( $pipes[1] );
            $stderr = stream_get_contents( $pipes[2] ); fclose( $pipes[2] );
            $exit = proc_close( $process );
            $result = json_decode( $stdout, true );
            $pass = 0 === $exit && '' === $stderr && is_array( $result ) && true === ( $result['pass'] ?? null );
            $rows[] = [ 'case' => $case, 'pass' => $pass, 'exit' => $exit, 'assertions' => count( $result['checks'] ?? [] ),
                'checks' => $result['checks'] ?? [], 'stderr' => $stderr, 'child_error' => is_array( $result ) ? null : $stdout ];
        }
        $passed = count( array_filter( $rows, static fn ( array $row ): bool => true === $row['pass'] ) );
        echo json_encode( [ 'scope' => 'offline real addon bootstrap/Plugin/Settings; finite WP/Core doubles; no HTTP/DB', 'source_root' => $jko123_root,
            'pass' => $passed, 'fail' => count( $rows ) - $passed, 'rows' => $rows ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ), "\n";
        exit( count( $rows ) === $passed ? 0 : 1 );
    }
    if ( ! in_array( $jko123_case, $jko123_cases, true ) ) { fwrite( STDERR, "Unknown case.\n" ); exit( 2 ); }
    final class Jko123Trace {
        public static array $actions = [], $filters = [], $notices = [], $translations = [], $capabilities = [], $routes = [], $gateways = [], $reconcilers = [], $checks = [], $app = [], $settings_errors = [];
        public static int $settings_error_renders = 0;
        public static bool $capability = true;
        public static array $settings = [ 'ys_ec_jkopay_enabled' => '1', 'ys_ec_jkopay_test_mode' => '0', 'ys_ec_jkopay_store_id' => 'SYNTHETIC-STORE', 'ys_ec_jkopay_api_key' => 'SYNTHETIC-API', 'ys_ec_jkopay_secret_key' => 'SYNTHETIC-SECRET' ];
    }
    function jko123_check( bool $ok, string $label, mixed $actual = null ): void { Jko123Trace::$checks[] = [ 'pass' => $ok, 'label' => $label, 'actual' => $ok ? null : $actual ]; }
    function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted = 1 ): void { Jko123Trace::$actions[$hook][$priority][] = [ $callback, $accepted ]; }
    function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted = 1 ): void { Jko123Trace::$filters[$hook][$priority][] = [ $callback, $accepted ]; }
    function do_action( string $hook, mixed ...$args ): void {
        $groups = Jko123Trace::$actions[$hook] ?? []; ksort( $groups );
        foreach ( $groups as $items ) { foreach ( $items as [ $callback, $accepted ] ) { $callback( ...array_slice( $args, 0, $accepted ) ); } }
    }
    function current_user_can( string $capability ): bool { Jko123Trace::$capabilities[] = $capability; return Jko123Trace::$capability; }
    function __( string $text, string $domain = 'default' ): string { Jko123Trace::$translations[] = [ $text, $domain ]; return $text; }
    function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
    function esc_attr( mixed $text ): string { return esc_html( $text ); }
    function esc_url( mixed $text ): string { return esc_html( $text ); }
    function esc_html__( string $text, string $domain = 'default' ): string { return esc_html( __( $text, $domain ) ); }
    function esc_attr__( string $text, string $domain = 'default' ): string { return esc_attr( __( $text, $domain ) ); }
    function esc_html_e( string $text, string $domain = 'default' ): void { echo esc_html__( $text, $domain ); }
    function esc_attr_e( string $text, string $domain = 'default' ): void { echo esc_attr__( $text, $domain ); }
    function plugin_dir_path( string $path ): string { return dirname( $path ) . '/'; }
    function plugin_dir_url( string $path ): string { return '/synthetic-plugin/'; }
    function plugin_basename( string $path ): string { return 'ys-cart-jkopay/' . basename( $path ); }
    function admin_url( string $path = '' ): string { return '/wp-admin/' . $path; }
    function rest_url( string $path = '' ): string { return '/wp-json/' . $path; }
    function wp_unslash( mixed $value ): mixed { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value ); }
    function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
    function checked( mixed $expected, mixed $actual ): void { if ( $expected === $actual ) { echo 'checked'; } }
    function selected( mixed $expected, mixed $actual ): void { if ( $expected === $actual ) { echo 'selected'; } }
    function wp_nonce_field( string $action ): void {}
    function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
    function wp_die( mixed $message, mixed ...$rest ): never { throw new \RuntimeException( 'Unexpected wp_die: ' . (string) $message ); }
    function register_rest_route( string $namespace, string $route, array $args ): void { Jko123Trace::$routes[] = [ $namespace, $route, $args ]; }
    function wp_remote_post( mixed ...$args ): never { throw new \LogicException( 'HTTP is forbidden in this offline test.' ); }
    function wp_remote_get( mixed ...$args ): never { throw new \LogicException( 'HTTP is forbidden in this offline test.' ); }
    $jko123_partial = in_array( $jko123_case, [ 'low-partial', 'low-old-floor', 'low-auto-settle', 'equal', 'high', 'settings-error-partial' ], true );
    $jko123_wp = ! in_array( $jko123_case, [ 'low-settings', 'settings-error-settings', 'renderer-no-platform' ], true );
    $jko123_settings_api = 'renderer-no-platform' !== $jko123_case;
    Jko123Trace::$capability = 'no-capability' !== $jko123_case;
    if ( $jko123_wp ) {
        function wp_admin_notice( string $message, array $args = [] ): void { Jko123Trace::$notices[] = [ 'api' => 'wp', 'text' => $message, 'args' => $args ]; echo 'PLATFORM-NOTICE'; }
    }
    if ( $jko123_settings_api ) {
        function add_settings_error( string $setting, string $code, string $message, string $type = 'error' ): void { Jko123Trace::$settings_errors[] = [ 'setting' => $setting, 'code' => $code, 'message' => $message, 'type' => $type ]; }
        function settings_errors( string $setting = '', bool $sanitize = false, bool $hide_on_update = false ): void {
            ++Jko123Trace::$settings_error_renders;
            foreach ( Jko123Trace::$settings_errors as $error ) {
                if ( '' === $setting || $setting === $error['setting'] ) { Jko123Trace::$notices[] = [ 'api' => 'settings', 'text' => $error['message'], 'args' => [ 'type' => $error['type'] ] ]; echo 'SETTINGS-NOTICE'; }
            }
        }
    }
    define( 'ABSPATH', __DIR__ . '/synthetic-wordpress/' );
    define( 'YS_HUB_CLIENT_VERSION', 'SYNTHETIC-ALREADY-LOADED' ); // Verified vendor duplicate-load seam; prevents unrelated Hub initialization.
    // 最低 Core 宣告 2.69.9：等於門檻與更高版不提示；2.69.8、舊門檻 2.61.0、通知自動入帳起點 2.67.12 都低於宣告，要提示。
    $jko123_versions = [ 'equal' => '2.69.9', 'high' => '3.0.4', 'low-old-floor' => '2.61.0', 'low-auto-settle' => '2.67.12' ];
    if ( 'unknown' !== $jko123_case ) { define( 'YS_ECOMMERCE_VERSION', $jko123_versions[ $jko123_case ] ?? '2.69.8' ); }
}
namespace YangSheep\PluginHubClient { final class YSPluginHubClient { public static function register( array $args ): void {} } }
namespace YangSheep\Ecommerce {
    final class YSEcommerce {
        public static function get_instance(): self { static $instance; return $instance ??= new self(); }
        public function get_setting( string $key, mixed $default = null ): mixed { return \Jko123Trace::$settings[$key] ?? $default; }
        public function update_setting( mixed ...$args ): never { throw new \LogicException( 'Settings writes are forbidden in a notice/boot test.' ); }
    }
}
namespace YangSheep\Ecommerce\Gateways {
    interface YSGatewayInterface {}
    final class YSGatewayRegistry { public static function register( object $gateway ): void { \Jko123Trace::$gateways[] = $gateway; } }
}
namespace YangSheep\Ecommerce\Core\Provider {
    final class YSProviderLifecycleState {
        public static function is_method_enabled( string $domain, string $id, ?array $manifest = null ): bool { return true; }
        public static function is_capability_enabled( string $id, string $domain, ?array $manifest = null ): bool { return true; }
        public static function is_provider_enabled( string $id, ?array $manifest = null ): bool { return true; }
    }
}
namespace YangSheep\Ecommerce\Services\Payment { interface YSPaymentReconcilerInterface {} }
namespace YangSheep\Ecommerce\Api\Storefront { final class YSRouteRegistrar { public const NAMESPACE = 'ys-ecommerce-headless/v1'; } }
namespace YangSheep\Ecommerce\Utils { final class YSCrypto { public static function decrypt_from_storage( string $value ): string { return $value; } } }
namespace YangSheep\Ecommerce\Admin {
    if ( 'settings-no-app' === $GLOBALS['jko123_case'] ) {
        // An unsupported old Core may lack the central app shell entirely.
    } elseif ( 'settings-no-open' === $GLOBALS['jko123_case'] ) {
        final class YSAdminApp { public static function close(): void { \Jko123Trace::$app[] = 'close'; } }
    } elseif ( 'settings-no-close' === $GLOBALS['jko123_case'] ) {
        final class YSAdminApp { public static function open( mixed ...$args ): void { \Jko123Trace::$app[] = 'open'; } }
    } else {
        final class YSAdminApp { public static function open( mixed ...$args ): void { \Jko123Trace::$app[] = 'open'; } public static function close(): void { \Jko123Trace::$app[] = 'close'; } }
    }
}
namespace YangSheep\Ecommerce\Admin\Partials {
    if ( $GLOBALS['jko123_partial'] ) {
        final class YSAdminNoticePartial { public static function render( array $args = [] ): void { \Jko123Trace::$notices[] = [ 'api' => 'partial', 'text' => $args['text'] ?? '', 'args' => $args ]; echo 'CORE-PARTIAL-NOTICE'; } }
    } elseif ( 'partial-no-render' === $GLOBALS['jko123_case'] ) {
        final class YSAdminNoticePartial {}
    }
}
namespace {
    require $jko123_root . '/ys-cart-jkopay.php';
    do_action( 'plugins_loaded' );
    $registry = new class { public function register( object $reconciler ): void { Jko123Trace::$reconcilers[] = $reconciler; } };
    do_action( 'ys_ec_register_gateways' );
    do_action( 'ys_ec_register_storefront_routes' );
    do_action( 'ys_ec_register_admin_rest_routes' );
    do_action( 'ys_ec_register_payment_reconcilers', $registry );
    jko123_check( 1 === count( Jko123Trace::$gateways ) && Jko123Trace::$gateways[0] instanceof \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway, 'real gateway still registered' );
    jko123_check( 1 === count( Jko123Trace::$reconcilers ) && Jko123Trace::$reconcilers[0] instanceof \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler, 'real reconciler still registered' );
    $route_names = array_column( Jko123Trace::$routes, 1 );
    jko123_check( in_array( '/payment/jkopay/callback', $route_names, true ) && in_array( '/admin/jkopay/test-connection', $route_names, true ), 'storefront and admin REST routes still registered', $route_names );
    jko123_check( isset( Jko123Trace::$actions['admin_post_ys_ec_jkopay_save_settings'], Jko123Trace::$actions['admin_enqueue_scripts'] ), 'real Settings hooks still registered' );
    jko123_check( isset( Jko123Trace::$filters['ys_ec_provider_manifests'] ), 'provider manifest filter still registered' );
    jko123_check( defined( 'YS_CART_JKOPAY_REQUIRES_CORE' ) && '2.69.9' === YS_CART_JKOPAY_REQUIRES_CORE, 'runtime requirement constant matches floor' );
    jko123_check( class_exists( \YangSheep\YSCartJkopay\YSCoreCompatibility::class ) && '2.69.9' === \YangSheep\YSCartJkopay\YSCoreCompatibility::MINIMUM_CORE_VERSION, 'YS-prefixed compatibility class carries the floor' );
    $settings_page = str_starts_with( $jko123_case, 'settings-' );
    $missing_app = str_starts_with( $jko123_case, 'settings-no-' );
    ob_start();
    if ( $settings_page ) {
        $_GET['ys_ec_jkopay_error'] = 'provider_lifecycle_save_failed';
        \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings::render_page();
    } elseif ( str_starts_with( $jko123_case, 'renderer-' ) ) {
        \YangSheep\YSCartJkopay\YSCoreCompatibility::render_notice( '<unsafe>&"', 'danger' );
    } else {
        do_action( 'admin_notices' );
    }
    $rendered = ob_get_clean();
    $expected_notice = ! in_array( $jko123_case, [ 'equal', 'high', 'no-capability', 'renderer-no-platform' ], true );
    // 合併整合：低於下限時街口設定頁另有一則核心版本提示（YSJkopayCoreRequirement，經 Core 通知元件）；
    // 那則由 d10r2_settings_core_hint_behavior 守，這裡核它恰好一則後，從計數裡拿掉再照原本規則核。
    if ( $settings_page && $jko123_partial && class_exists( \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayCoreRequirement::class ) ) {
        $hint_text = \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayCoreRequirement::admin_notice_text();
        $hints = array_values( array_filter( Jko123Trace::$notices, static fn( array $n ): bool => $hint_text === ( $n['text'] ?? null ) ) );
        jko123_check( 1 === count( $hints ), 'low Core settings page shows exactly one core-version hint', Jko123Trace::$notices );
        Jko123Trace::$notices = array_values( array_filter( Jko123Trace::$notices, static fn( array $n ): bool => $hint_text !== ( $n['text'] ?? null ) ) );
    }
    jko123_check( ( $expected_notice ? 1 : 0 ) === count( Jko123Trace::$notices ), 'expected notice count', Jko123Trace::$notices );
    if ( $expected_notice ) {
        $notice = Jko123Trace::$notices[0] ?? [];
        $expected_api = $jko123_partial ? 'partial' : ( $jko123_wp ? 'wp' : 'settings' );
        jko123_check( $expected_api === ( $notice['api'] ?? null ), 'central renderer preference/fallback', $notice );
        $actual_tone = $notice['args']['tone'] ?? $notice['args']['type'] ?? null;
        jko123_check( in_array( $actual_tone, $missing_app ? [ 'warning', 'danger', 'error' ] : ( $settings_page || str_starts_with( $jko123_case, 'renderer-' ) ? [ 'danger', 'error' ] : [ 'warning' ] ), true ), 'warning/error tone preserved', $notice );
        if ( $missing_app ) {
            jko123_check( [] === Jko123Trace::$app && ! str_contains( $rendered, '<form' ), 'unavailable app shell is not entered and unsafe form is not rendered' );
            jko123_check( '' !== (string) ( $notice['text'] ?? '' ) && in_array( 'ys-cart-jkopay', array_column( Jko123Trace::$translations, 1 ), true ), 'missing app shows addon-domain compatibility explanation', $notice );
        } elseif ( $settings_page ) {
            $error_text = '設定未完整儲存，請重新整理後再試。';
            jko123_check( $error_text === ( $notice['text'] ?? null ), 'old Core settings error message retained', $notice );
            jko123_check( [ 'open', 'close' ] === Jko123Trace::$app && str_contains( $rendered, '<form' ), 'real Settings render and template complete' );
            jko123_check( in_array( [ $error_text, 'ys-cart-jkopay' ], Jko123Trace::$translations, true ), 'settings error gettext domain stays ys-cart-jkopay' );
        } elseif ( 'renderer-escape-wp' === $jko123_case ) {
            jko123_check( '&lt;unsafe&gt;&amp;&quot;' === ( $notice['text'] ?? null ), 'WP fallback receives escaped text', $notice );
        } else {
            jko123_check( str_contains( (string) ( $notice['text'] ?? '' ), '2.69.9' ), 'warning names minimum Core version', $notice );
            if ( 'unknown' !== $jko123_case ) { jko123_check( str_contains( (string) ( $notice['text'] ?? '' ), YS_ECOMMERCE_VERSION ), 'warning names the running Core version', $notice ); }
            jko123_check( in_array( 'manage_options', Jko123Trace::$capabilities, true ), 'notice checks manage_options' );
            jko123_check( in_array( 'ys-cart-jkopay', array_column( Jko123Trace::$translations, 1 ), true ), 'warning uses addon gettext domain' );
        }
        if ( 'settings' === $expected_api ) { jko123_check( Jko123Trace::$settings_error_renders > 0, 'settings_errors renders registered platform error' ); }
    }
    if ( 'no-capability' === $jko123_case ) { jko123_check( in_array( 'manage_options', Jko123Trace::$capabilities, true ) && '' === $rendered, 'unprivileged user sees no notice' ); }
    if ( 'renderer-no-platform' === $jko123_case ) { jko123_check( '' === $rendered, 'no platform notice API safely returns without HTML/fatal' ); }
    $pass = ! in_array( false, array_column( Jko123Trace::$checks, 'pass' ), true );
    echo json_encode( [ 'case' => $jko123_case, 'pass' => $pass, 'checks' => Jko123Trace::$checks ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    exit( $pass ? 0 : 1 );
}
