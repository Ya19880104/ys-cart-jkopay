<?php
/** Finite host fixture. Loads exact Core lifecycle source via --core-file; no DB or HTTP. */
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
        public static string $cas_mode = '';
        public static int $cas_attempts = 0;
        public static array $fail_keys = [];
        public static array $db_reads = [];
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
        public function get_row( array $query ): ?object { $key = $query[1][0]; JkoTrace::$db_reads[] = $key; if ( 'method-read-error' === JkoTrace::$cas_mode && 'ys_methods_payment_state' === $key ) { $this->last_error = 'synthetic read failure'; return null; } return array_key_exists( $key, JkoTrace::$options ) ? (object) [ 'setting_value' => JkoTrace::$options[$key] ] : null; }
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
                if ( in_array( $key, \JkoTrace::$fail_keys, true ) ) { return false; }
                if ( \JkoTrace::$silent_method && 'ys_methods_payment_state' === $key ) { return false; }
            } else { \JkoTrace::$writes[] = [ $key, $value ]; }
            \JkoTrace::$options[$key] = $value;
            return true;
        }
        public function forget_setting( $key ): void { unset( $this->cache[$key] ); \JkoTrace::$calls[] = [ 'forget', $key ]; }
        public function forget_setting_for_table( $table, $key ): void { $this->forget_setting( $key ); }
        public function compare_and_set_setting( $key, $expected, $next ): string {
            \JkoTrace::$core_writes[] = [ 'cas', $key, $expected, $next ];
            ++\JkoTrace::$cas_attempts;
            if ( 'ys_methods_payment_state' === $key && in_array( \JkoTrace::$cas_mode, [ 'lost-once', 'lost-always' ], true ) && ( 'lost-always' === \JkoTrace::$cas_mode || 1 === \JkoTrace::$cas_attempts ) ) {
                $winner = json_decode( \JkoTrace::$options[$key], true ); $winner['foreign']['order'] = 70; $winner['foreign']['extra']['winner'] = 'retain';
                \JkoTrace::$options[$key] = json_encode( $winner ); $this->forget_setting( $key ); return 'lost';
            }
            if ( 'false' === \JkoTrace::$cas_mode || ( \JkoTrace::$options[$key] ?? null ) !== $expected ) { return 'failed'; }
            \JkoTrace::$options[$key] = $next;
            $this->forget_setting( $key );
            return 'written';
        }
    }
}
namespace YangSheep\Ecommerce\Core\Provider {
    final class YSProviderLifecycleRegistry {
        public static function get( string $id ): array { return \YangSheep\YSCartJkopay\Plugin::manifest(); }
        public static function all(): array { return [ 'ys_jkopay' => \YangSheep\YSCartJkopay\Plugin::manifest() ]; }
        public static function domain_items( array $manifest, string $domain ): array { return 'payment' === $domain ? [ [ 'id' => 'ys_ec_jkopay' ] ] : []; }
        /** YS CART 3.0.6 起啟用供應商時會問這一家宣告了哪些方式。 */
        public static function item_ids( array $manifest, string $domain ): array { return array_column( self::domain_items( $manifest, $domain ), 'id' ); }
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
    $case = ''; $core_file = '';
    foreach ( array_slice( $argv, 1 ) as $arg ) {
        if ( str_starts_with( $arg, '--source=' ) ) { $source = substr( $arg, 9 ); }
        if ( str_starts_with( $arg, '--case=' ) ) { $case = substr( $arg, 7 ); }
        if ( str_starts_with( $arg, '--core-file=' ) ) { $core_file = substr( $arg, 12 ); }
    }
    $cases = [ 'modern-false', 'modern-provider-false', 'modern-success', 'legacy-bool-false', 'legacy-provider-false', 'legacy-bool-success', 'legacy-void-success', 'legacy-void-disable', 'legacy-void-method-silent', 'legacy-void-provider-silent', 'legacy-null-success', 'legacy-null-method-silent', 'legacy-null-provider-silent', 'absent-success', 'error-notice', 'interleaved-flags', 'unknown-error-success', 'success-notice', 'real-success', 'real-nochange', 'real-method-read-error', 'real-cas-false', 'real-lost-twice', 'real-lost-once', 'real-provider-false', 'real-mirror-false' ];
    if ( ! in_array( $case, $cases, true ) ) { fwrite( STDERR, "A known --case is required.\n" ); exit( 2 ); }
    if ( 8 !== PHP_MAJOR_VERSION || 5 !== PHP_MINOR_VERSION ) { fwrite( STDERR, "PHP 8.5 is required.\n" ); exit( 2 ); }
    define( 'ABSPATH', __DIR__ );
    JkoTrace::$case = $case; JkoTrace::$real = str_starts_with( $case, 'real-' );
    $legacy_void = str_starts_with( $case, 'legacy-void-' );
    $legacy_null = str_starts_with( $case, 'legacy-null-' );
    $legacy_bool = str_starts_with( $case, 'legacy-bool-' ) || 'legacy-provider-false' === $case;
    $disable = 'legacy-void-disable' === $case;
    JkoTrace::$method_result = ! in_array( $case, [ 'modern-false', 'legacy-bool-false' ], true );
    JkoTrace::$provider_result = ! in_array( $case, [ 'modern-provider-false', 'legacy-provider-false' ], true );
    JkoTrace::$silent_method = in_array( $case, [ 'legacy-void-method-silent', 'legacy-null-method-silent' ], true );
    JkoTrace::$silent_provider = in_array( $case, [ 'legacy-void-provider-silent', 'legacy-null-provider-silent' ], true );
    if ( $disable || 'real-nochange' === $case ) {
        JkoTrace::$state['ys_ec_jkopay']['enabled'] = true; JkoTrace::$provider_enabled = true; JkoTrace::$options['ys_ec_jkopay_enabled'] = '1';
    }
    $before_state = JkoTrace::$state; $before_options = JkoTrace::$options;
    if ( JkoTrace::$real ) {
        if ( '' === $core_file || ! is_file( $core_file ) ) { fwrite( STDERR, "Exact --core-file is required.\n" ); exit( 2 ); }
        define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' ); $wpdb = new JkoDb();
        JkoTrace::$options['ys_methods_payment_state'] = json_encode( JkoTrace::$state );
        JkoTrace::$options['ys_provider_ys_jkopay_enabled'] = 'real-nochange' === $case ? '1' : '0';
        JkoTrace::$options['ys_capability_ys_jkopay_payment_enabled'] = '1';
        JkoTrace::$cas_mode = match( $case ) { 'real-method-read-error' => 'method-read-error', 'real-cas-false' => 'false', 'real-lost-twice' => 'lost-always', 'real-lost-once' => 'lost-once', default => '' };
        JkoTrace::$fail_keys = match( $case ) { 'real-provider-false' => [ 'ys_provider_ys_jkopay_enabled' ], 'real-mirror-false' => [ 'ys_ec_jkopay_enabled' ], default => [] };
        require $core_file;
    } elseif ( 'absent-success' !== $case ) {
        $common = 'public static function get_methods_state(string $d, bool $fresh=false): array { \JkoTrace::$calls[] = [$fresh ? "fresh-methods" : "read",$d]; return \JkoTrace::$state; } public static function is_provider_enabled(string $p, ?array $m=null, bool $fresh=false): bool { \JkoTrace::$calls[] = [$fresh ? "fresh-provider" : "provider-read",$p]; return \JkoTrace::$provider_enabled; } public static function is_method_enabled(string $d, string $m, ?array $manifest=null, bool $fresh=false): bool { return \JkoTrace::$provider_enabled && true === (\JkoTrace::$state[$m]["enabled"] ?? null); }';
        if ( $legacy_void || $legacy_null ) {
            $return_type = $legacy_void ? ': void' : '';
            $methods = 'public static function update_methods_state(string $d,array $s)' . $return_type . ' { \JkoTrace::legacy($d,$s); }';
            $provider = 'public static function set_provider_enabled(string $p,bool $e,?array $m=null)' . $return_type . ' { \JkoTrace::provider($p,$e,$m); }';
        } else {
            $methods = $legacy_bool ? 'public static function update_methods_state(string $d,array $s): bool { return \JkoTrace::legacy($d,$s); }' : 'public static function set_provider_methods_enabled(string $d,string $p,array $m): bool { return \JkoTrace::methods($d,$p,$m); } public static function update_methods_state(string $d,array $s): bool { throw new \LogicException("legacy API must not follow new API"); }';
            $provider = 'public static function set_provider_enabled(string $p,bool $e,?array $m=null): bool { return \JkoTrace::provider($p,$e,$m); }';
        }
        eval( 'namespace YangSheep\\Ecommerce\\Core\\Provider; final class YSProviderLifecycleState {' . $common . $methods . $provider . '}' );
    }
    $_POST = [ 'ys_ec_jkopay_enabled' => '1', 'ys_ec_jkopay_test_mode' => '1', 'ys_ec_jkopay_store_id' => 'SYNTHETIC-STORE', 'ys_ec_jkopay_api_key' => 'SYNTHETIC-API', 'ys_ec_jkopay_secret_key' => 'SYNTHETIC-SECRET', 'ys_ec_jkopay_qr_valid_time' => '120', 'ys_ec_jkopay_payment_type' => 'regular' ];
    if ( $disable ) { unset( $_POST['ys_ec_jkopay_enabled'] ); }
    // 表單帶渲染當下的啟用值（缺值會被拒存）；一律模擬店家切換了啟用，才會走到供應商與方法層同步。
    $_POST['ys_ec_jkopay_enabled_snapshot'] = $disable ? '1' : '0';
    // 合併整合：設定頁會問核心版本下限（YSJkopayCoreRequirement）。本測具只管儲存與通知元件，
    // 核心版本當成剛好達到下限；低於下限的提示由 d10r2_settings_core_hint_behavior 守。
    $requirement = dirname( $source ) . '/YSJkopayCoreRequirement.php';
    if ( is_file( $requirement ) ) {
        require_once $requirement;
        if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) { define( 'YS_ECOMMERCE_VERSION', \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayCoreRequirement::MIN_CORE_VERSION ); }
    }
    $_GET = []; require $source;
    $checks = [];
    $check = static function( bool $ok, string $label, mixed $actual=null ) use (&$checks): void { $checks[] = [ 'pass' => $ok, 'label' => $label, 'actual' => $ok ? null : $actual ]; };
    $render = in_array( $case, [ 'error-notice', 'interleaved-flags', 'unknown-error-success', 'success-notice' ], true );
    try {
        if ( $render ) { $_GET = [ 'ys_ec_jkopay_saved' => 'error-notice' === $case ? '0' : '1', 'ys_ec_jkopay_error' => 'unknown-error-success' === $case ? 'unknown-error' : ( 'success-notice' === $case ? '' : 'provider_lifecycle_save_failed' ) ]; ob_start(); \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings::render_page(); $html = ob_get_clean(); }
        else { \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings::handle_save(); }
    } catch ( JkoStop $e ) {} catch ( \Throwable $e ) { if ( ob_get_level() ) { ob_end_clean(); } $check( false, 'no unexpected fatal or throwable', get_class($e) . ': ' . $e->getMessage() ); }
    if ( $render ) {
        $notice = JkoTrace::$notices[0] ?? [];
        $check( [] === JkoTrace::$writes && [] === JkoTrace::$core_writes, 'render writes no settings' );
        if ( in_array( $case, [ 'unknown-error-success', 'success-notice' ], true ) ) {
            $check( [] === JkoTrace::$notices, 'unknown or absent failure does not invent error notice' );
            $check( str_contains( $html ?? '', '街口支付設定已儲存。' ), 'success remains visible without known failure', $html ?? '' );
        } else {
        $check( 1 === count( JkoTrace::$notices ), 'one central failure notice', JkoTrace::$notices );
        $check( '設定未完整儲存，請重新整理後再試。' === ($notice['text'] ?? null), 'exact user failure wording', $notice );
        $check( 'danger' === ($notice['tone'] ?? null) && 'alert' === ($notice['attrs']['role'] ?? null), 'central failure tone and role retained', $notice );
        $check( in_array( [ '設定未完整儲存，請重新整理後再試。', 'ys-cart-jkopay' ], JkoTrace::$translations, true ), 'failure gettext uses addon domain', JkoTrace::$translations );
        if ( 'interleaved-flags' === $case ) { $check( ! str_contains( $html ?? '', '設定已儲存' ), 'failure flag suppresses stale success message', $html ?? '' ); }
        }
    } else {
        parse_str( parse_url( JkoTrace::$redirect, PHP_URL_QUERY ) ?: '', $query );
        $failed = in_array( $case, [ 'modern-false', 'modern-provider-false', 'legacy-bool-false', 'legacy-provider-false', 'legacy-void-method-silent', 'legacy-void-provider-silent', 'legacy-null-method-silent', 'legacy-null-provider-silent', 'real-method-read-error', 'real-cas-false', 'real-lost-twice', 'real-provider-false', 'real-mirror-false' ], true );
        $check( 'redirect' === JkoTrace::$stop, 'save completes controlled redirect without fatal', JkoTrace::$stop );
        $check( [ 'cap', 'manage_options' ] === JkoTrace::$calls[0] && [ 'nonce', 'ys_ec_jkopay_save_settings' ] === JkoTrace::$calls[1], 'permission and nonce checked before mutation' );
        if ( $failed ) {
            $check( [] === JkoTrace::$writes, 'failure writes zero addon-owned options', JkoTrace::$writes );
            $check( '0' === ($query['ys_ec_jkopay_saved'] ?? null) && 'provider_lifecycle_save_failed' === ($query['ys_ec_jkopay_error'] ?? null), 'failure cannot redirect as saved', $query );
            foreach ( $before_options as $key => $value ) { $check( $value === JkoTrace::$options[$key], 'failure preserves ' . $key ); }
        } else {
            // 關閉之後設定頁不登記：回供應商管理頁。
            $check( ($disable ? [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1', 'ys_ec_jkopay_disabled' => '1' ] : [ 'page' => 'ys-provider-jkopay', 'ys_ec_jkopay_saved' => '1' ]) === $query, 'success returns to a page that still exists and removes stale error', $query );
            $check( 7 === count( JkoTrace::$writes ), 'successful save performs seven addon option writes', JkoTrace::$writes );
            $check( ($disable ? '0' : '1') === JkoTrace::$options['ys_ec_jkopay_enabled'], 'own enabled option follows POST' );
        }
        if ( JkoTrace::$real ) {
            $state = json_decode( JkoTrace::$options['ys_methods_payment_state'], true );
            $expected_foreign = $before_state['foreign'];
            if ( in_array( $case, [ 'real-lost-twice', 'real-lost-once' ], true ) ) { $expected_foreign['order'] = 70; $expected_foreign['extra']['winner'] = 'retain'; }
            $check( $expected_foreign === $state['foreign'] && $before_state['odd'] === $state['odd'], 'real Core keeps foreign winner data and scalar row', $state );
            $check( 3 === $state['ys_ec_jkopay']['order'] && 'retain' === $state['ys_ec_jkopay']['extra'], 'real Core keeps owned order and metadata' );
            $method_committed = ! in_array( $case, [ 'real-method-read-error', 'real-cas-false', 'real-lost-twice' ], true );
            $check( $method_committed === $state['ys_ec_jkopay']['enabled'], 'real method state reflects committed part only', $state );
            $provider_committed = ! $failed || 'real-mirror-false' === $case;
            $check( ($provider_committed ? '1' : '0') === JkoTrace::$options['ys_provider_ys_jkopay_enabled'], 'provider state reflects partial failure exactly' );
            if ( 'real-nochange' === $case ) { $check( 0 === JkoTrace::$cas_attempts, 'nochange true performs zero method CAS writes', JkoTrace::$core_writes ); }
            // 只輸一次的第二次就寫成；每次都輸的重做到 YS CART 自己的上限才放棄（3.0.5 起是 WRITE_ATTEMPTS，以前是兩次）。
            $limit = YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::class . '::WRITE_ATTEMPTS';
            $limit = defined( $limit ) ? constant( $limit ) : 2;
            if ( 'real-lost-twice' === $case || 'real-lost-once' === $case ) { $check( ( 'real-lost-once' === $case ? 2 : $limit ) === JkoTrace::$cas_attempts, 'real Core retries a lost write and gives up at its own limit', JkoTrace::$core_writes ); }
            if ( in_array( $case, [ 'real-method-read-error', 'real-cas-false', 'real-lost-twice' ], true ) ) { $check( [] === array_values( array_filter( JkoTrace::$core_writes, static fn($r) => 'update' === $r[0] ) ), 'method failure never proceeds to provider or mirror updates' ); }
            if ( method_exists( 'YangSheep\\Ecommerce\\Core\\Provider\\YSProviderLifecycleState', 'set_provider_methods_enabled' ) ) { $check( in_array( 'ys_methods_payment_state', JkoTrace::$db_reads, true ), 'actual Core reads canonical payment row' ); }
            $check( realpath( (string) (new \ReflectionClass('YangSheep\\Ecommerce\\Core\\Provider\\YSProviderLifecycleState'))->getFileName() ) === realpath( $core_file ), 'actual lifecycle class loaded from supplied blob' );
        } elseif ( 'absent-success' !== $case ) {
            $check( $before_state['foreign'] === JkoTrace::$state['foreign'] && $before_state['odd'] === JkoTrace::$state['odd'], 'synthetic legacy path preserves unrelated state' );
            // 關閉只關供應商，付款方式那一列留著。
            if ( ! $failed ) { $check( true === JkoTrace::$state['ys_ec_jkopay']['enabled'] && ! $disable === JkoTrace::$provider_enabled, 'provider reflects checkbox, method is on after enabling and stays on after closing' ); }
            if ( $legacy_void || $legacy_null ) {
                $names = array_column( JkoTrace::$calls, 0 );
                $check( $disable ? [] === array_intersect( [ 'read', 'fresh-methods', 'legacy' ], $names ) : in_array( 'fresh-methods', $names, true ), 'void/null method write always has fresh readback; closing does not touch methods' );
                $method_failed = in_array( $case, [ 'legacy-void-method-silent', 'legacy-null-method-silent' ], true );
                $check( $method_failed ? ! in_array( 'provider', $names, true ) : in_array( 'fresh-provider', $names, true ), 'provider follows verified method and null requires fresh verification' );
            }
        }
    }
    $pass = ! in_array( false, array_column($checks,'pass'), true );
    echo json_encode( [ 'case'=>$case, 'pass'=>$pass, 'checks'=>$checks, 'observed'=>[ 'redirect'=>JkoTrace::$redirect, 'calls'=>JkoTrace::$calls, 'addon_writes'=>JkoTrace::$writes, 'core_writes'=>JkoTrace::$core_writes, 'cas_attempts'=>JkoTrace::$cas_attempts, 'db_reads'=>JkoTrace::$db_reads ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
    exit($pass ? 0 : 1);
}
