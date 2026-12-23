<?php
/**
 * Settings save behaviour against isolated, stateful Core API doubles.
 * Run only with php -n -d sys_temp_dir=<暫存目錄>; children retain both arguments.
 * --source=<path> permits the same assertions against an immutable base or mutant.
 * This proves add-on control flow; it does not run WordPress, HTTP or a database.
 */
declare( strict_types = 1 );

namespace {
    final class JkoStop extends \RuntimeException {}
    final class JkoTrace {
        public static array $options = [ 'ys_ec_jkopay_enabled' => '0', 'ys_ec_jkopay_api_key' => 'old-api', 'ys_ec_jkopay_secret_key' => 'old-secret', 'ys_ec_jkopay_store_id' => 'old-store', 'ys_ec_jkopay_test_mode' => 'old-test', 'ys_ec_jkopay_qr_valid_time' => 'old-qr', 'ys_ec_jkopay_payment_type' => 'old-type', 'unrelated_option' => 'keep' ];
        public static array $writes = [];
        public static array $core_writes = [];
        public static array $calls = [];
        public static array $translations = [];
        public static array $notices = [];
        public static array $state = [ 'foreign' => [ 'enabled' => false, 'order' => 7, 'provider_id' => 'other', 'extra' => [ 'keep' => true ] ], 'odd' => 'keep-scalar', 'ys_ec_jkopay' => [ 'enabled' => false, 'order' => 3, 'provider_id' => 'ys_jkopay', 'extra' => 'retain' ] ];
        public static string $case = '';
        public static string $mode = '';
        public static string $redirect = '';
        public static string $stop = '';
        public static bool $cap = true;
        public static bool $nonce = true;
        public static bool $method_result = true;
        public static bool $provider_result = true;
        public static bool $method_throw = false;
        public static bool $provider_throw = false;
        public static bool $provider_enabled = false;
        public static bool $silent_method = false;
        public static bool $silent_provider = false;
        public static bool $real = false;
        public static string $referer = '/admin.php?page=ys-provider-jkopay&ys_ec_jkopay_saved=1&ys_ec_jkopay_error=stale';
        public static function methods( string $domain, string $provider, array $map ): bool {
            self::$calls[] = [ 'new', $domain, $provider, $map ];
            if ( self::$method_throw ) { throw new \RuntimeException( 'synthetic Core method failure' ); }
            if ( ! self::$method_result ) { return false; }
            foreach ( $map as $id => $enabled ) {
                $row = is_array( self::$state[$id] ?? null ) ? self::$state[$id] : [ 'order' => 8 ];
                self::$state[$id] = array_replace( $row, [ 'enabled' => $enabled, 'provider_id' => $provider ] );
            }
            return true;
        }
        public static function provider( string $id, bool $enabled, ?array $manifest ): bool {
            self::$calls[] = [ 'provider', $id, $enabled, $manifest ];
            if ( self::$provider_throw ) { throw new \RuntimeException( 'synthetic Core provider failure' ); }
            if ( self::$provider_result && ! self::$silent_provider ) { self::$provider_enabled = $enabled; }
            return self::$provider_result;
        }
        public static function legacy( string $domain, array $state ): bool {
            self::$calls[] = [ 'legacy', $domain, $state ];
            if ( self::$method_throw ) { throw new \RuntimeException( 'synthetic legacy failure' ); }
            if ( self::$method_result && ! self::$silent_method ) { self::$state = $state; }
            return self::$method_result;
        }
    }
    function current_user_can( $cap ): bool { JkoTrace::$calls[] = [ 'cap', $cap ]; return JkoTrace::$cap; }
    function check_admin_referer( $action ): void { JkoTrace::$calls[] = [ 'nonce', $action ]; if ( ! JkoTrace::$nonce ) { JkoTrace::$stop = 'nonce'; throw new JkoStop(); } }
    function wp_die( $message, $title = '', $args = [] ): void { JkoTrace::$stop = 'die'; throw new JkoStop( (string) $message ); }
    function __( $text, $domain = 'default' ): string { JkoTrace::$translations[] = [ $text, $domain ]; return $text; }
    function esc_html__( $text, $domain = 'default' ): string { return esc_html( __( $text, $domain ) ); }
    function esc_attr__( $text, $domain = 'default' ): string { return esc_attr( __( $text, $domain ) ); }
    function esc_html_e( $text, $domain = 'default' ): void { echo esc_html__( $text, $domain ); }
    function esc_attr_e( $text, $domain = 'default' ): void { echo esc_attr__( $text, $domain ); }
    function esc_html( $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
    function esc_attr( $v ): string { return esc_html( $v ); }
    function esc_url( $v ): string { return esc_html( $v ); }
    function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
    function sanitize_text_field( $v ): string { return trim( strip_tags( (string) $v ) ); }
    function absint( $v ): int { return abs( (int) $v ); }
    // The isolated -n runtime has no mbstring; ASCII fixture values need no multibyte slicing.
    function mb_substr( $v, $start, $length = null ): string { return null === $length ? substr( $v, $start ) : substr( $v, $start, $length ); }
    function wp_get_referer() { return JkoTrace::$referer; }
    function admin_url( $path ): string { return '/wp-admin/' . $path; }
    function add_query_arg( $key, $value = null, $url = null ): string {
        if ( is_array( $key ) ) { $args = $key; $url = $value; } else { $args = [ $key => $value ]; }
        $parts = explode( '?', (string) $url, 2 );
        parse_str( $parts[1] ?? '', $query );
        foreach ( $args as $k => $v ) { if ( false === $v ) { unset( $query[$k] ); } else { $query[$k] = $v; } }
        return $parts[0] . ( $query ? '?' . http_build_query( $query ) : '' );
    }
    function wp_safe_redirect( $url ): void { JkoTrace::$redirect = $url; JkoTrace::$stop = 'redirect'; throw new JkoStop(); }
    function wp_nonce_field( $action ): void {}
    function checked( $a, $b ): void { if ( $a === $b ) { echo 'checked'; } }
    function selected( $a, $b ): void { if ( $a === $b ) { echo 'selected'; } }
    function sanitize_key( $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
    function wp_json_encode( $value ) { return json_encode( $value ); }
    final class JkoDb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public function prepare( $sql, ...$args ): array { return [ $sql, 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args ]; }
        public function get_row( array $query ): ?object { $key = $query[1][0]; return array_key_exists( $key, JkoTrace::$options ) ? (object) [ 'setting_value' => JkoTrace::$options[$key] ] : null; }
    }
}

namespace YangSheep\Ecommerce {
    final class YSEcommerce {
        private array $cache = [];
        public static function get_instance(): self { static $ec; return $ec ??= new self(); }
        public function get_setting( $key, $default = null ) {
            if ( ! \JkoTrace::$real ) { return \JkoTrace::$options[$key] ?? $default; }
            return array_key_exists( $key, $this->cache ) ? $this->cache[$key] : ( $this->cache[$key] = \JkoTrace::$options[$key] ?? $default );
        }
        public function update_setting( $key, $value ): bool {
            $from_core = in_array( 'YangSheep\\Ecommerce\\Core\\Provider\\YSProviderLifecycleState', array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ), 'class' ), true );
            if ( $from_core ) {
                \JkoTrace::$core_writes[] = [ 'update', $key, $value ];
                if ( \JkoTrace::$silent_method && 'ys_methods_payment_state' === $key ) { return false; }
            } else { \JkoTrace::$writes[] = [ $key, $value ]; }
            \JkoTrace::$options[$key] = $value;
            return true;
        }
        public function forget_setting( $key ): void { unset( $this->cache[$key] ); \JkoTrace::$calls[] = [ 'forget', $key ]; }
        public function forget_setting_for_table( $table, $key ): void { $this->forget_setting( $key ); }
        public function compare_and_set_setting( $key, $expected, $next ): string {
            \JkoTrace::$core_writes[] = [ 'cas', $key, $expected, $next ];
            if ( \JkoTrace::$silent_method || ( \JkoTrace::$options[$key] ?? null ) !== $expected ) { return 'conflict'; }
            \JkoTrace::$options[$key] = $next;
            $this->forget_setting( $key );
            return 'written';
        }
    }
}
namespace YangSheep\Ecommerce\Core\Provider {
    final class YSProviderLifecycleRegistry {
        public static function get( string $id ): array { return \YangSheep\YSCartJkopay\Plugin::manifest(); }
        public static function domain_items( array $manifest, string $domain ): array { return 'payment' === $domain ? [ [ 'id' => 'ys_ec_jkopay' ] ] : []; }
    }
}
namespace YangSheep\Ecommerce\Utils { final class YSCrypto { public static function encrypt_for_storage( $v ): string { return 'encrypted:' . $v; } } }
namespace YangSheep\Ecommerce\Admin { final class YSAdminApp { public static function open( ...$args ): void {} public static function close(): void {} } }
namespace YangSheep\Ecommerce\Admin\Partials { final class YSAdminNoticePartial { public static function render( array $args ): void { \JkoTrace::$notices[] = $args; } } }
namespace YangSheep\YSCartJkopay { final class Plugin { public static function manifest(): array { return [ 'id' => 'ys_jkopay', 'domains' => [ 'payment' ], 'legacy_setting_key' => 'ys_ec_jkopay_enabled' ]; } } }
namespace YangSheep\YSCartJkopay\Gateway\Jkopay {
    final class YSJkopayGateway {
        public const GATEWAY_ID = 'ys_ec_jkopay';
        public static function normalize_payment_type( $v ): string { return in_array( $v, [ 'regular', 'app' ], true ) ? 'regular' : 'onetime'; }
        public static function get_callback_url(): string { return '/synthetic-callback'; }
    }
}

namespace {
    $source = dirname( __DIR__, 2 ) . '/src/Gateway/Jkopay/YSJkopaySettings.php';
    $case = '';
    $core_file = '';
    foreach ( array_slice( $argv, 1 ) as $arg ) {
        if ( str_starts_with( $arg, '--source=' ) ) { $source = substr( $arg, 9 ); }
        if ( str_starts_with( $arg, '--case=' ) ) { $case = substr( $arg, 7 ); }
        if ( str_starts_with( $arg, '--core-file=' ) ) { $core_file = substr( $arg, 12 ); }
    }
    $cases = [ 'modern-enable', 'modern-disable', 'modern-no-fresh', 'modern-false', 'modern-throw', 'provider-false', 'provider-throw', 'legacy-void', 'legacy-void-disable', 'legacy-void-silent-method', 'legacy-void-silent-provider', 'legacy-no-fresh', 'legacy-true', 'legacy-true-disable', 'legacy-false', 'legacy-throw', 'legacy-provider-false', 'legacy-mixed', 'legacy-new-row', 'absent-class', 'absent-methods', 'permission', 'nonce', 'settings-mixed', 'blank-secrets', 'error-notice', 'no-error-notice', 'fallback-redirect', 'env-production', 'env-missing', 'env-invalid', 'env-space-lead', 'env-space-trail', 'env-zero-space', 'env-true', 'env-array', 'env-tag', 'env-empty', 'env-slashed' ];
    if ( '' === $case ) {
        $pass = 0; $fail = 0; $assertions = 0;
        foreach ( $cases as $name ) {
            $pipes = [];
            $process = proc_open( [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), __FILE__, '--case=' . $name, '--source=' . $source ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
            if ( ! is_resource( $process ) ) { echo "FAIL {$name}: could not start isolated child\n"; ++$fail; continue; }
            fclose( $pipes[0] ); $out = stream_get_contents( $pipes[1] ); $err = stream_get_contents( $pipes[2] ); fclose( $pipes[1] ); fclose( $pipes[2] ); $rc = proc_close( $process );
            $result = json_decode( trim( $out ), true );
            if ( 0 === $rc && is_array( $result ) && 0 === $result['fail'] ) { echo "PASS {$name} ({$result['pass']} assertions)\n"; ++$pass; } else { echo "FAIL {$name} rc={$rc} {$out}{$err}\n"; ++$fail; }
            $assertions += (int) ( $result['pass'] ?? 0 ) + (int) ( $result['fail'] ?? 0 );
        }
        echo "settings lifecycle: {$pass} CASE PASS / {$fail} CASE FAIL; {$assertions} assertions; isolated stateful doubles only\n";
        exit( $fail ? 1 : 0 );
    }
    if ( ! in_array( $case, array_merge( $cases, [ 'real-base', 'real-head', 'real-base-silent', 'real-head-conflict' ] ), true ) ) { fwrite( STDERR, "unknown case\n" ); exit( 2 ); }
    define( 'ABSPATH', __DIR__ );
    JkoTrace::$case = $case;
    JkoTrace::$real = str_starts_with( $case, 'real-' );
    JkoTrace::$mode = str_starts_with( $case, 'legacy-' ) ? ( str_starts_with( $case, 'legacy-void' ) || 'legacy-no-fresh' === $case ? 'legacy-void' : 'legacy-bool' ) : 'modern';
    if ( 'absent-class' === $case ) { JkoTrace::$mode = 'absent'; }
    if ( 'absent-methods' === $case ) { JkoTrace::$mode = 'neither'; }
    if ( in_array( $case, [ 'modern-false', 'legacy-false' ], true ) ) { JkoTrace::$method_result = false; }
    if ( in_array( $case, [ 'modern-throw', 'legacy-throw' ], true ) ) { JkoTrace::$method_throw = true; }
    if ( in_array( $case, [ 'provider-false', 'legacy-provider-false' ], true ) ) { JkoTrace::$provider_result = false; }
    if ( 'provider-throw' === $case ) { JkoTrace::$provider_throw = true; }
    if ( 'legacy-void-silent-method' === $case ) { JkoTrace::$silent_method = true; }
    if ( in_array( $case, [ 'real-base-silent', 'real-head-conflict' ], true ) ) { JkoTrace::$silent_method = true; }
    if ( 'legacy-void-silent-provider' === $case ) { JkoTrace::$silent_provider = true; }
    if ( 'permission' === $case ) { JkoTrace::$cap = false; }
    if ( 'nonce' === $case ) { JkoTrace::$nonce = false; }
    if ( 'legacy-new-row' === $case ) { JkoTrace::$state['ys_ec_jkopay'] = 'invalid-old-row'; }
    if ( 'fallback-redirect' === $case ) { JkoTrace::$referer = ''; }
    $legacy_disable = in_array( $case, [ 'legacy-void-disable', 'legacy-true-disable' ], true );
    $disable = $legacy_disable || 'modern-disable' === $case;
    if ( $disable ) {
        JkoTrace::$state['ys_ec_jkopay']['enabled'] = true;
        JkoTrace::$provider_enabled = true;
        JkoTrace::$options['ys_ec_jkopay_enabled'] = '1';
    }
    $original_state = JkoTrace::$state;
    $common = 'public static function get_methods_state(string $d, bool $fresh = false): array { \JkoTrace::$calls[] = [$fresh ? "fresh-methods" : "read", $d]; return \JkoTrace::$state; } public static function is_provider_enabled(string $id, ?array $manifest = null, bool $fresh = false): bool { \JkoTrace::$calls[] = [$fresh ? "fresh-provider" : "provider-read", $id]; return \JkoTrace::$provider_enabled; } public static function is_method_enabled(string $d, string $m, ?array $manifest = null, bool $fresh = false): bool { return \JkoTrace::$provider_enabled && true === (\JkoTrace::$state[$m]["enabled"] ?? null); }';
    if ( 'legacy-no-fresh' === $case ) { $common = 'public static function get_methods_state(string $d): array { return \JkoTrace::$state; } public static function is_provider_enabled(string $id): bool { return false; }'; }
    if ( 'modern-no-fresh' === $case ) { $common = ''; }
    $provider = 'public static function set_provider_enabled(string $id, bool $enabled, ?array $manifest = null): bool { return \JkoTrace::provider($id, $enabled, $manifest); }';
    if ( 'legacy-void' === JkoTrace::$mode ) { $provider = 'public static function set_provider_enabled(string $id, bool $enabled, ?array $manifest = null): void { \JkoTrace::provider($id, $enabled, $manifest); }'; }
    $methods = match ( JkoTrace::$mode ) {
        'modern' => 'public static function set_provider_methods_enabled(string $d, string $p, array $m): bool { return \JkoTrace::methods($d,$p,$m); } public static function update_methods_state(string $d, array $s): bool { throw new \RuntimeException("legacy must not be called when new API exists"); }',
        'legacy-void' => 'public static function update_methods_state(string $d, array $s): void { \JkoTrace::legacy($d,$s); }',
        'legacy-bool' => 'public static function update_methods_state(string $d, array $s): bool { return \JkoTrace::legacy($d,$s); }',
        default => '',
    };
    if ( JkoTrace::$real ) {
        define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
        $wpdb = new JkoDb();
        JkoTrace::$options['ys_methods_payment_state'] = json_encode( JkoTrace::$state );
        JkoTrace::$options['ys_provider_ys_jkopay_enabled'] = '0';
        JkoTrace::$options['ys_capability_ys_jkopay_payment_enabled'] = '1';
        require $core_file;
    } elseif ( 'absent' !== JkoTrace::$mode ) { eval( 'namespace YangSheep\\Ecommerce\\Core\\Provider; final class YSProviderLifecycleState {' . $common . $provider . $methods . '}' ); }
    $_POST = [ 'ys_ec_jkopay_enabled' => '1', 'ys_ec_jkopay_test_mode' => '1', 'ys_ec_jkopay_store_id' => '<b>12345678-1234-1234-1234-123456789012-TOO-LONG</b>', 'ys_ec_jkopay_api_key' => '<b>new-api</b>', 'ys_ec_jkopay_secret_key' => 'new-secret', 'ys_ec_jkopay_qr_valid_time' => '120', 'ys_ec_jkopay_payment_type' => 'app' ];
    $_GET = [];
    if ( 'modern-disable' === $case ) { unset( $_POST['ys_ec_jkopay_enabled'], $_POST['ys_ec_jkopay_test_mode'] ); }
    // 執行環境是兩個選項：字串 '1' 存測試、'0' 存正式（去掉 WP 跳脫後完全相同，不先修剪）；
    // 沒送照舊頁勾選框的行為存正式；其他值（前後空白、'true'、'on'、陣列、空字串）不寫，原本的環境不翻轉。
    $env_posted = [ 'env-production' => '0', 'env-invalid' => 'on', 'env-space-lead' => ' 1', 'env-space-trail' => '1 ', 'env-zero-space' => ' 0', 'env-true' => 'true', 'env-array' => [ '1' ], 'env-tag' => '<b>1</b>', 'env-empty' => '', 'env-slashed' => '\\1' ];
    if ( array_key_exists( $case, $env_posted ) ) { $_POST['ys_ec_jkopay_test_mode'] = $env_posted[ $case ]; }
    if ( 'env-missing' === $case ) { unset( $_POST['ys_ec_jkopay_test_mode'] ); }
    if ( $legacy_disable ) { unset( $_POST['ys_ec_jkopay_enabled'] ); }
    if ( 'blank-secrets' === $case ) { $_POST['ys_ec_jkopay_api_key'] = ''; $_POST['ys_ec_jkopay_secret_key'] = ''; }
    if ( 'settings-mixed' === $case ) { $_POST['ys_ec_jkopay_qr_valid_time'] = '1801'; $_POST['ys_ec_jkopay_payment_type'] = 'unexpected'; }
    // 表單帶渲染當下的啟用值（缺值會被拒存）；這裡一律模擬店家切換了啟用，才會走到供應商與方法層同步。
    $_POST['ys_ec_jkopay_enabled_snapshot'] = isset( $_POST['ys_ec_jkopay_enabled'] ) ? '0' : '1';
    // 合併整合：設定頁會問核心版本下限（YSJkopayCoreRequirement）。本測具只管儲存與通知元件，
    // 核心版本當成剛好達到下限；低於下限的提示由 d10r2_settings_core_hint_behavior 守。
    $requirement = dirname( $source ) . '/YSJkopayCoreRequirement.php';
    if ( is_file( $requirement ) ) {
        require_once $requirement;
        if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) { define( 'YS_ECOMMERCE_VERSION', \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayCoreRequirement::MIN_CORE_VERSION ); }
    }
    require $source;
    $pass = 0; $fail = 0; $failed = [];
    $assert = static function ( bool $ok, string $label ) use ( &$pass, &$fail, &$failed ): void { if ( $ok ) { ++$pass; } else { ++$fail; $failed[] = $label; } };
    try {
        if ( in_array( $case, [ 'error-notice', 'no-error-notice' ], true ) ) {
            $_GET = [ 'ys_ec_jkopay_saved' => '0', 'ys_ec_jkopay_error' => 'error-notice' === $case ? 'provider_lifecycle_save_failed' : 'unknown' ];
            ob_start(); \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings::render_page(); ob_end_clean();
        } else { \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings::handle_save(); }
    } catch ( JkoStop $e ) {} catch ( \Throwable $e ) { $assert( false, 'unexpected ' . get_class( $e ) . ': ' . $e->getMessage() ); }
    $writes = JkoTrace::$writes;
    $core = array_values( array_filter( JkoTrace::$calls, static fn( $r ) => in_array( $r[0], [ 'new', 'legacy', 'provider', 'read', 'fresh-methods', 'fresh-provider' ], true ) ) );
    if ( JkoTrace::$real ) {
        parse_str( parse_url( JkoTrace::$redirect, PHP_URL_QUERY ) ?: '', $query );
        $state = json_decode( JkoTrace::$options['ys_methods_payment_state'], true );
        $silent = in_array( $case, [ 'real-base-silent', 'real-head-conflict' ], true );
        $assert( 'redirect' === JkoTrace::$stop, 'real Core reaches controlled redirect without fatal' );
        $assert( $original_state['foreign'] === $state['foreign'] && $original_state['odd'] === $state['odd'], 'real Core preserves unrelated mixed method rows' );
        $assert( 'retain' === $state['ys_ec_jkopay']['extra'] && 3 === $state['ys_ec_jkopay']['order'], 'real Core preserves owned metadata and order' );
        if ( $silent ) {
            $assert( [] === JkoTrace::$writes, 'real Core failure writes zero add-on options' );
            $assert( '0' === ( $query['ys_ec_jkopay_saved'] ?? '' ) && 'provider_lifecycle_save_failed' === ( $query['ys_ec_jkopay_error'] ?? '' ), 'real Core failure returns failure notice route' );
            $assert( false === $state['ys_ec_jkopay']['enabled'] && '0' === JkoTrace::$options['ys_provider_ys_jkopay_enabled'], 'real Core failure leaves method/provider disabled' );
        } else {
            $assert( '1' === ( $query['ys_ec_jkopay_saved'] ?? '' ) && ! isset( $query['ys_ec_jkopay_error'] ), 'real Core saves successfully and clears stale failure' );
            $assert( true === $state['ys_ec_jkopay']['enabled'] && 'ys_jkopay' === $state['ys_ec_jkopay']['provider_id'], 'real Core receives payment domain, JKO provider and enabled method delta' );
            $assert( '1' === JkoTrace::$options['ys_provider_ys_jkopay_enabled'] && '1' === JkoTrace::$options['ys_ec_jkopay_enabled'], 'real Core provider plus legacy mirror enabled' );
            $assert( 7 === count( JkoTrace::$writes ), 'real Core success continues all seven add-on option writes' );
        }
        $method_writes = array_values( array_filter( JkoTrace::$core_writes, static fn( $r ) => 'ys_methods_payment_state' === $r[1] ) );
        $assert( 1 === count( $method_writes ), 'real Core makes one owned method mutation attempt' );
        if ( str_starts_with( $case, 'real-base' ) ) {
            $assert( 'void' === (string) ( new \ReflectionMethod( '\\YangSheep\\Ecommerce\\Core\\Provider\\YSProviderLifecycleState', 'update_methods_state' ) )->getReturnType(), 'pinned base uses actual void API' );
            $forgotten = array_column( JkoTrace::$calls, 1 );
            $assert( in_array( 'ys_methods_payment_state', $forgotten, true ), 'actual base void method checked by fresh readback' );
            $assert( $silent || in_array( 'ys_provider_ys_jkopay_enabled', $forgotten, true ), 'actual base void provider checked by fresh readback' );
        } else {
            $assert( ! method_exists( '\\YangSheep\\Ecommerce\\Core\\Provider\\YSProviderLifecycleState', 'update_methods_state' ), 'pinned head genuinely lacks legacy API' );
            $assert( 'cas' === $method_writes[0][0] && 'ys_methods_payment_state' === $method_writes[0][1], 'actual head uses payment CAS path' );
            $next = json_decode( $method_writes[0][3], true );
            $expected = $original_state; $expected['ys_ec_jkopay']['enabled'] = true; $expected['ys_ec_jkopay']['provider_id'] = 'ys_jkopay';
            $assert( $expected === $next, 'actual head CAS payload contains exactly JKO enabled map change' );
        }
    } elseif ( in_array( $case, [ 'error-notice', 'no-error-notice' ], true ) ) {
        $assert( [] === $writes, 'render has zero settings writes' );
        if ( 'error-notice' === $case ) {
            $notice = JkoTrace::$notices[0] ?? [];
            $assert( 1 === count( JkoTrace::$notices ), 'exactly one central notice' );
            $assert( 'danger' === ( $notice['tone'] ?? '' ) && 'alert' === ( $notice['attrs']['role'] ?? '' ), 'danger notice has alert role' );
            $assert( '設定未完整儲存，請重新整理後再試。' === ( $notice['text'] ?? '' ), 'actionable save failure text' );
            $assert( in_array( [ $notice['text'] ?? '', 'ys-cart-jkopay' ], JkoTrace::$translations, true ), 'gettext uses add-on domain' );
        } else { $assert( [] === JkoTrace::$notices, 'unknown error does not display failure notice' ); }
    } elseif ( in_array( $case, [ 'permission', 'nonce' ], true ) ) {
        $assert( [] === $writes && [] === $core, 'authorization rejection has zero writes or Core calls' );
        $assert( '' === JkoTrace::$redirect, 'authorization rejection cannot report success' );
        $assert( ( 'permission' === $case ? 'die' : 'nonce' ) === JkoTrace::$stop, 'existing permission/nonce gate stops request' );
        $assert( 'permission' !== $case || 1 === count( JkoTrace::$calls ), 'permission rejection precedes nonce' );
    } else {
        $failed_save = in_array( $case, [ 'modern-false', 'modern-throw', 'provider-false', 'provider-throw', 'legacy-false', 'legacy-throw', 'legacy-provider-false', 'legacy-void-silent-method', 'legacy-void-silent-provider', 'legacy-no-fresh' ], true );
        parse_str( parse_url( JkoTrace::$redirect, PHP_URL_QUERY ) ?: '', $query );
        if ( $failed_save ) {
            $assert( [] === $writes, 'Core failure writes zero add-on settings' );
            $assert( '0' === ( $query['ys_ec_jkopay_saved'] ?? '' ), 'Core failure clears stale success' );
            $assert( 'provider_lifecycle_save_failed' === ( $query['ys_ec_jkopay_error'] ?? '' ), 'Core failure redirects with precise error' );
            $assert( 'old-api' === JkoTrace::$options['ys_ec_jkopay_api_key'] && '0' === JkoTrace::$options['ys_ec_jkopay_enabled'], 'failure preserves enabled and credential options' );
            if ( in_array( $case, [ 'modern-false', 'modern-throw', 'legacy-false', 'legacy-throw', 'legacy-void-silent-method', 'legacy-no-fresh' ], true ) ) { $assert( ! in_array( 'provider', array_column( $core, 0 ), true ), 'failed method write does not change provider' ); }
        } else {
            $enabled = ! $disable;
            // 關閉之後設定頁不登記：回供應商管理頁，不帶設定頁的參數。
            $assert( ( $enabled ? [ 'page' => 'ys-provider-jkopay', 'ys_ec_jkopay_saved' => '1' ] : [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1', 'ys_ec_jkopay_disabled' => '1' ] ) === $query, 'success returns to a page that still exists and removes stale error' );
            $assert( ( $enabled ? '1' : '0' ) === JkoTrace::$options['ys_ec_jkopay_enabled'], 'own enabled option reflects checkbox' );
            $assert( 'keep' === JkoTrace::$options['unrelated_option'], 'unrelated option preserved' );
            $assert( '12345678-1234-1234-1234-123456789012' === JkoTrace::$options['ys_ec_jkopay_store_id'], 'store ID sanitizes and caps at 36 characters' );
            $env_expected = match ( true ) {
                in_array( $case, [ 'modern-disable', 'env-missing', 'env-production' ], true ) => '0',
                in_array( $case, [ 'env-invalid', 'env-space-lead', 'env-space-trail', 'env-zero-space', 'env-true', 'env-array', 'env-tag', 'env-empty' ], true ) => 'old-test',
                default => '1',
            };
            $assert( $env_expected === JkoTrace::$options['ys_ec_jkopay_test_mode'], 'execution environment: exact string 1 or 0 saved, missing saves production like the old checkbox, other values leave the stored value unchanged' );
            $assert( ( 'settings-mixed' === $case ? '600' : '120' ) === JkoTrace::$options['ys_ec_jkopay_qr_valid_time'], 'QR limits preserved' );
            $assert( ( 'settings-mixed' === $case ? 'onetime' : 'regular' ) === JkoTrace::$options['ys_ec_jkopay_payment_type'], 'payment type normalization preserved' );
            $assert( ( 'blank-secrets' === $case ? 'old-api' : 'encrypted:new-api' ) === JkoTrace::$options['ys_ec_jkopay_api_key'], 'API key encryption/blank retention preserved' );
            $assert( ( 'blank-secrets' === $case ? 'old-secret' : 'encrypted:new-secret' ) === JkoTrace::$options['ys_ec_jkopay_secret_key'], 'secret encryption/blank retention preserved' );
            if ( in_array( JkoTrace::$mode, [ 'absent', 'neither' ], true ) ) { $assert( [] === $core, 'unavailable lifecycle mutators use own options only' ); }
            else {
                $assert( true === JkoTrace::$state['ys_ec_jkopay']['enabled'], 'method is on after enabling and stays on after closing' );
                $assert( 'ys_jkopay' === JkoTrace::$state['ys_ec_jkopay']['provider_id'], 'method belongs to this provider' );
                $assert( $original_state['foreign'] === ( JkoTrace::$state['foreign'] ?? null ) && $original_state['odd'] === ( JkoTrace::$state['odd'] ?? null ), 'mixed unrelated rows preserved exactly' );
                $assert( ( 'legacy-new-row' === $case ? 8 : 3 ) === JkoTrace::$state['ys_ec_jkopay']['order'], 'existing order or append position preserved' );
                $assert( 'legacy-new-row' === $case || 'retain' === ( JkoTrace::$state['ys_ec_jkopay']['extra'] ?? null ), 'owned extra fields preserved' );
                $assert( in_array( 'provider', array_column( $core, 0 ), true ), 'provider toggle is written' );
                $assert( $enabled === JkoTrace::$provider_enabled, 'provider state reflects checkbox' );
                if ( $disable ) {
                    // 關閉只關供應商：付款方式那一列原樣留著，再啟用才會一次就全部打開。
                    $assert( true === $original_state['ys_ec_jkopay']['enabled'] && ! isset( $_POST['ys_ec_jkopay_enabled'] )
                        && $original_state === JkoTrace::$state && false === JkoTrace::$provider_enabled
                        && '0' === JkoTrace::$options['ys_ec_jkopay_enabled'], 'enabled-to-disabled save closes provider and own mirror, method rows untouched' );
                    $assert( ( 'legacy-void' === JkoTrace::$mode ? [ 'provider', 'fresh-provider' ] : [ 'provider' ] ) === array_column( $core, 0 ), 'closing calls only the provider switch (void API verified by fresh readback)' );
                } elseif ( 'modern' === JkoTrace::$mode ) { $assert( [ 'new', 'payment', 'ys_jkopay', [ 'ys_ec_jkopay' => true ] ] === $core[0], 'new API preferred with precise delta and no stale read' ); }
                else {
                    // 舊核心退路先 fresh 讀最新方法層再改（不吃快取），void 再讀回確認。
                    $assert( ( 'legacy-void' === JkoTrace::$mode ? [ 'fresh-methods', 'legacy', 'fresh-methods', 'provider', 'fresh-provider' ] : [ 'fresh-methods', 'legacy', 'provider' ] ) === array_column( $core, 0 ), 'legacy guarded fallback reads fresh state first and verifies void with fresh readback' );
                    $domain_calls = array_values( array_filter( $core, static fn( array $call ): bool => in_array( $call[0], [ 'read', 'legacy', 'fresh-methods' ], true ) ) );
                    $assert( ( 'legacy-void' === JkoTrace::$mode ? 3 : 2 ) === count( $domain_calls ), 'legacy read, mutation and required fresh readback are observed' );
                    foreach ( $domain_calls as $call ) { $assert( 'payment' === ( $call[1] ?? null ), 'legacy ' . $call[0] . ' uses payment domain' ); }
                }
            }
            $assert( 'fallback-redirect' !== $case || str_starts_with( JkoTrace::$redirect, '/wp-admin/admin.php?page=ys-provider-jkopay' ), 'missing referer uses provider page' );
        }
        $assert( [ 'cap', 'manage_options' ] === JkoTrace::$calls[0] && [ 'nonce', 'ys_ec_jkopay_save_settings' ] === JkoTrace::$calls[1], 'permission and nonce precede save' );
    }
    echo json_encode( [ 'case' => $case, 'pass' => $pass, 'fail' => $fail, 'failed' => $failed ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
    exit( $fail ? 1 : 0 );
}
