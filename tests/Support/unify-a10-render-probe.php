<?php
/** 離線呈現探針；只讀合成設定，拒絕任何儲存操作。 */
declare( strict_types=1 );

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static function get_instance(): self { return new self(); }
		public function get_setting( string $key, $default = '' ) { return $GLOBALS['a10_settings'][ $key ] ?? $default; }
		public function update_setting( ...$args ): void { throw new \RuntimeException( 'Rendering must not write settings.' ); }
	}
}
namespace YangSheep\Ecommerce\Admin {
	final class YSAdminApp {
		public static function open( string $title, string $crumb = '' ): void {
			$kh = $GLOBALS['a10_mode'] === 'kh';
			echo '<div id="ysca-admin" class="' . ( $kh ? 'ysca-kh' : 'a10-legacy-shell' ) . '"><h1>' . \esc_html( $title ) . '</h1>';
		}
		public static function close(): void { echo '</div>'; }
	}
}
namespace YangSheep\YSCartJkopay\Gateway\Jkopay {
	final class YSJkopayGateway {
		public const GATEWAY_ID = 'ys_ec_jkopay';
		public static function get_callback_url(): string { return \rest_url( 'ys-ecommerce/v1/jkopay/notify' ); }
	}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	final class A10Denied extends \RuntimeException {}
	function current_user_can( $cap ): bool { return $GLOBALS['a10_case']['can_manage'] ?? true; }
	function wp_die( $message, $status = 0 ): void { throw new A10Denied( (string) $message, (int) $status ); }
	function esc_html( $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function esc_attr( $v ): string { return esc_html( $v ); }
	function __( $v, $domain = '' ): string { return (string) $v; }
	function esc_html__( $v, $domain = '' ): string { return esc_html( $v ); }
	function esc_attr__( $v, $domain = '' ): string { return esc_attr( $v ); }
	function esc_html_e( $v, $domain = '' ): void { echo esc_html( $v ); }
	function esc_attr_e( $v, $domain = '' ): void { echo esc_attr( $v ); }
	function esc_url( $v ): string {
		$v = (string) $v;
		return preg_match( '~^(?:https?://|/|#)~i', $v ) ? htmlspecialchars( $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) : '';
	}
	function home_url( $path = '' ): string { return 'https://a10.example.test/' . ltrim( (string) $path, '/' ); }
	function site_url( $path = '' ): string { return home_url( $path ); }
	function admin_url( $path = '' ): string { return home_url( 'wp-admin/' . $path ); }
	function rest_url( $path = '' ): string { return home_url( 'wp-json/' . $path ); }
	function esc_url_raw( $v ): string { return (string) $v; }
	function wp_create_nonce( $action ): string { return 'fixture-wp-rest'; }
	function wp_enqueue_script( $handle, $src, $deps, $version, $footer ): void { $GLOBALS['a10_enqueues'][ $handle ] = [ 'src' => $src, 'deps' => $deps, 'version' => $version, 'footer' => $footer ]; }
	function wp_localize_script( $handle, $object, $value ): void { $GLOBALS['a10_localized'][ $handle ] = [ 'object' => $object, 'value' => $value ]; }
	function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
	function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value ); }
	function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
	function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
	function sanitize_html_class( $value ): string { return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $value ); }
	function wp_kses_post( $value ): string { return (string) $value; }
	function wp_kses( $value, $allowed ): string { return (string) $value; }
	function wp_json_encode( $value, $flags = 0 ): string { return json_encode( $value, $flags | JSON_THROW_ON_ERROR ); }
	function number_format_i18n( $value, $decimals = 0 ): string { return number_format( (float) $value, $decimals ); }
	function checked( $actual, $expected = true, $echo = true ): string {
		$r = (string) $actual === (string) $expected ? ' checked=\'checked\'' : '';
		if ( $echo ) { echo $r; } return $r;
	}
	function selected( $actual, $expected = true, $echo = true ): string {
		$r = (string) $actual === (string) $expected ? ' selected=\'selected\'' : '';
		if ( $echo ) { echo $r; } return $r;
	}
	function wp_nonce_field( $action ): void {
		echo '<input type="hidden" name="_wpnonce" value="fixture-' . esc_attr( $action ) . '"><input type="hidden" name="_wp_http_referer" value="/wp-admin/admin.php">';
	}
	function add_query_arg( $key, $value = null, $url = null ): string {
		$args = is_array( $key ) ? $key : [ $key => $value ];
		$base = is_array( $key ) ? (string) $value : (string) $url;
		$parts = parse_url( $base ); $query = []; parse_str( $parts['query'] ?? '', $query );
		$query = array_replace( $query, $args );
		return preg_replace( '/\?.*$/', '', $base ) . '?' . http_build_query( $query );
	}
	function add_action( $hook, $callback, $priority = 10, $accepted = 1 ): void { $GLOBALS['a10_actions'][ $hook ][] = $callback; }
	function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ): void { $GLOBALS['a10_filters'][ $hook ][] = $callback; }
	function apply_filters( $hook, $value ) {
		foreach ( $GLOBALS['a10_filters'][ $hook ] ?? [] as $callback ) { $value = $callback( $value ); }
		return $value;
	}

	$addon_root = $argv[1];
	$a10_mode = $argv[2];
	$a10_case = json_decode( base64_decode( $argv[3], true ), true, 512, JSON_THROW_ON_ERROR );
	$config = json_decode( file_get_contents( $argv[4] ), true, 512, JSON_THROW_ON_ERROR );
	$a10_settings = $a10_case['settings'];
	$_GET = [ 'page' => $config['page'] ] + $a10_case['get'];
	$_POST = [];
	$a10_actions = $a10_filters = $a10_enqueues = $a10_localized = [];
	if ( 'jkopay' === $config['slug'] ) {
		define( 'YS_ECOMMERCE_URL', home_url( 'wp-content/plugins/ys-cart/' ) );
		// 案例可用 core_version 指定核心版本；沒指定時沿用原本的 fixture-core（不是版本格式，等於讀不到版本）。
		define( 'YS_ECOMMERCE_VERSION', (string) ( $a10_case['core_version'] ?? 'fixture-core' ) );
		define( 'YS_CART_JKOPAY_URL', home_url( 'wp-content/plugins/ys-cart-jkopay/' ) );
		define( 'YS_CART_JKOPAY_VERSION', 'fixture-addon' );
		// 設定頁要問核心版本是否達標；外掛的自動載入不在探針裡，直接載入這支。
		require_once $addon_root . '/src/Gateway/Jkopay/YSJkopayCoreRequirement.php';
	}
	if ( 'core2' === $a10_mode ) {
		eval( 'namespace YangSheep\\Ecommerce\\Admin; final class YSAdminAssets {}' );
	} elseif ( 'missing-class' !== $a10_mode ) {
		eval( 'namespace YangSheep\\Ecommerce\\Admin; final class YSAdminAssets { public static function is_rebuilt_request(): bool { return $GLOBALS["a10_mode"] === "kh"; } }' );
	}
	$core_root = getenv( 'YS_CART_CORE_ROOT' );
	if ( false !== $core_root && is_file( $core_root . '/tests/Support/src-autoload.php' ) ) {
		require_once $core_root . '/tests/Support/src-autoload.php';
		// 產品上的自動載入在 class_exists 時就會載入核心類別；核心的測試後備載入器刻意不在 class_exists 時載入。
		// 街口舊頁用 class_exists 判斷核心有沒有提示元件，這裡先載入，讓舊頁走到產品上的同一條路。
		if ( 'jkopay' === $config['slug'] && is_file( $core_root . '/src/Admin/Partials/YSAdminNoticePartial.php' ) ) {
			require_once $core_root . '/src/Admin/Partials/YSAdminNoticePartial.php';
		}
		// 重做頁的編號統一提示用 is_callable 判斷核心有沒有文字元件；測試後備載入器同樣不在這時載入，
		// 重做頁先載入，讓它走到產品上的文字元件。舊頁不載入：舊頁位元組釘值照沒有文字元件的路徑算。
		if ( 'jkopay' === $config['slug'] && 'kh' === $a10_mode && is_file( $core_root . '/src/Admin/Partials/YSAdminTextPartial.php' ) ) {
			require_once $core_root . '/src/Admin/Partials/YSAdminTextPartial.php';
		}
	}
	if ( 'jkopay' === $config['slug'] && ( $a10_case['provider_lifecycle'] ?? false ) ) {
		// Let the lifecycle-enabled fixture use the installed core and the add-on's real manifest.
		require_once $core_root . '/src/Core/Provider/YSProviderLifecycleState.php';
		define( 'YS_CART_JKOPAY_DIR', $addon_root . '/' );
		define( 'YS_CART_JKOPAY_BASENAME', 'ys-cart-jkopay/ys-cart-jkopay.php' );
		require_once $addon_root . '/src/Plugin.php';
	}
	require $addon_root . '/' . $config['source'];
	$class = $config['class'];
	$class::register();
	if ( 'jkopay' === $config['slug'] ) { $class::enqueue_assets( 'toplevel_page_ys-provider-jkopay' ); }
	$routes = apply_filters( 'ys_ec_admin_kh_addon_routes', [ 'another-addon' => [ 'edit' ] ] );
	$status = 200;
	ob_start();
	try { $class::render_page(); } catch ( A10Denied $e ) { $status = $e->getCode(); }
	$html = ob_get_clean();
	$assets_class = class_exists( '\YangSheep\Ecommerce\Admin\YSAdminAssets', false );
	$request_method = $assets_class && method_exists( '\YangSheep\Ecommerce\Admin\YSAdminAssets', 'is_rebuilt_request' );
	echo json_encode( [ 'html' => $html, 'status' => $status, 'routes' => $routes, 'actions' => array_keys( $a10_actions ), 'mode' => $a10_mode, 'enqueues' => $a10_enqueues, 'localized' => $a10_localized, 'predicate_fixture' => [ $assets_class, $request_method, $request_method ? \YangSheep\Ecommerce\Admin\YSAdminAssets::is_rebuilt_request() : null ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
}
