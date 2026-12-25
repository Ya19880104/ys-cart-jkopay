<?php
/**
 * 1.1.11：街口關閉再啟用要按一次就做完。
 *
 * 店家有三個地方會動到開關：街口設定頁、YS CART「供應商管理」、YS CART「金流設置」。這裡照店家的操作順序走一遍，每一步都
 * 重新開一個請求，看設定頁在不在、設定頁的開關、「金流設置」那一列鎖不鎖、結帳列不列。
 *
 * 跑外掛真碼（Plugin、YSJkopaySettings、街口閘道）加 YS CART 真碼：供應商三層開關、「供應商管理」的按鈕
 * （YSProviderAdmin::render()）、「金流設置」每一列的鎖定判斷（gateway_setup_status()）、結帳可選清單、右下浮出通知。
 * 設定表是記憶體裡的陣列；「金流設置」存檔只照它寫進設定表的結果重現（結帳清單增減、付款方式那一列同步）。
 * 不連資料庫、不連街口。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=mbstring
 *       tests/regression/v1111_close_and_reopen_behavior.php --core-root=<YS CART 根目錄> [--plugin-root=<外掛根目錄>]
 * 沒給 --core-root 時印 SKIP 並以 0 結束。
 */

declare( strict_types=1 );

namespace {
	final class Shop {
		/** @var array<string,string> 設定表 */
		public static array $settings = [];
		/** @var array<string,list<array{0:int,1:callable,2:int}>> */
		public static array $filters = [];
		/** @var list<string> 寫進設定表的鍵（依序） */
		public static array $writes = [];
		/** @var list<string> 這些鍵寫不進去 */
		public static array $broken = [];
		/** @var list<array{0:string,1:string}> */
		public static array $logs = [];
		public static bool $list_unreadable = false;
		/** @var list<string> 這些鍵讀不到：YS CART 的 get_setting() 回預設值，直接查設定表回資料庫錯誤 */
		public static array $unreadable = [];
		public static string $referer = '';

		public static function write( string $key, string $value ): bool {
			if ( in_array( $key, self::$broken, true ) ) {
				return false;
			}
			self::$writes[]         = $key;
			self::$settings[ $key ] = $value;
			return true;
		}
	}
	final class ShopRedirect extends \RuntimeException {}
	final class ShopDie extends \RuntimeException {}

	/** 設定表的 SELECT（結帳清單併入時直接讀那一列）。 */
	final class ShopDb {
		public string $prefix     = 'wp_';
		public string $options    = 'wp_options';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): array { return $args; }
		public function get_row( array $args ): ?object {
			return array_key_exists( $args[0], Shop::$settings ) ? (object) [ 'setting_value' => Shop::$settings[ $args[0] ] ] : null;
		}
		public function get_var( array $args ): ?string { return Shop::$settings[ $args[0] ] ?? null; }
		public function get_results( array $keys ): array {
			$this->last_error = [] === array_intersect( $keys, Shop::$unreadable ) ? '' : 'Lost connection to MySQL server during query';
			$rows             = [];
			foreach ( '' === $this->last_error ? $keys : [] as $key ) {
				if ( array_key_exists( $key, Shop::$settings ) ) {
					$rows[] = (object) [ 'setting_key' => $key, 'setting_value' => Shop::$settings[ $key ] ];
				}
			}
			return $rows;
		}
	}

	function __( string $text, string $domain = 'default' ): string { return $text; }
	function esc_html__( string $text, string $domain = 'default' ): string { return esc_html( $text ); }
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( mixed $text ): string { return esc_html( $text ); }
	function esc_url( mixed $url ): string { return esc_html( $url ); }
	function sanitize_key( mixed $key ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	function sanitize_text_field( mixed $text ): string { return trim( strip_tags( (string) $text ) ); }
	function wp_unslash( mixed $value ): mixed { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
	function absint( mixed $value ): int { return abs( (int) $value ); }
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
	function current_user_can( string $cap ): bool { return true; }
	function check_admin_referer( mixed $action = -1 ): int { return 1; }
	function wp_doing_ajax(): bool { return false; }
	function wp_die( mixed $message = '', mixed $title = '', mixed $args = [] ): void { throw new ShopDie( (string) $message ); }
	function wp_safe_redirect( string $url ): void { throw new ShopRedirect( $url ); }
	function wp_get_referer(): string|false { return '' !== Shop::$referer ? Shop::$referer : false; }
	function admin_url( string $path = '' ): string { return 'https://shop.fixture.invalid/wp-admin/' . ltrim( $path, '/' ); }
	function add_query_arg( mixed ...$args ): string {
		[ $pairs, $url ] = is_array( $args[0] ) ? [ $args[0], (string) $args[1] ] : [ [ $args[0] => $args[1] ], (string) $args[2] ];
		$parts = explode( '?', $url, 2 );
		parse_str( $parts[1] ?? '', $query );
		foreach ( $pairs as $key => $value ) {
			if ( false === $value ) {
				unset( $query[ $key ] );
			} else {
				$query[ $key ] = $value;
			}
		}
		return $parts[0] . ( [] === $query ? '' : '?' . http_build_query( $query ) );
	}
	function remove_query_arg( array|string $keys, string $url ): string { return add_query_arg( array_fill_keys( (array) $keys, false ), $url ); }
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		Shop::$filters[ $hook ][] = [ $priority, $callback, $accepted_args ];
		return true;
	}
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool { return add_filter( $hook, $callback, $priority, $accepted_args ); }
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		$callbacks = Shop::$filters[ $hook ] ?? [];
		usort( $callbacks, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		foreach ( $callbacks as [ , $callback, $accepted ] ) {
			$value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted ) );
		}
		return $value;
	}
	function do_action( string $hook, mixed ...$args ): void {
		$callbacks = Shop::$filters[ $hook ] ?? [];
		usort( $callbacks, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		foreach ( $callbacks as [ , $callback, $accepted ] ) {
			$callback( ...array_slice( [] === $args ? [ '' ] : $args, 0, $accepted ) );
		}
	}
	function get_option( string $name, mixed $default = false ): mixed { return $default; }
	function home_url( string $path = '' ): string { return 'https://shop.fixture.invalid' . $path; }
	function rest_url( string $path = '' ): string { return 'https://shop.fixture.invalid/wp-json/' . ltrim( $path, '/' ); }
}

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed { return in_array( $key, \Shop::$unreadable, true ) ? $default : ( \Shop::$settings[ $key ] ?? $default ); }
		public function update_setting( string $key, mixed $value ): bool { return \Shop::write( $key, (string) $value ); }
		public function forget_setting( string $key ): void {}
		public function forget_setting_for_table( string $table, string $key ): void {}
		public function read_setting_for_update( string $key ): array {
			return array_key_exists( $key, \Shop::$settings ) ? [ 'status' => 'value', 'value' => \Shop::$settings[ $key ] ] : [ 'status' => 'missing', 'value' => null ];
		}
		public function insert_setting_if_absent( string $key, string $value ): string {
			return array_key_exists( $key, \Shop::$settings ) ? 'lost' : ( \Shop::write( $key, $value ) ? 'written' : 'failed' );
		}
		public function compare_and_set_setting( string $key, ?string $expected, string $value ): string {
			return ( \Shop::$settings[ $key ] ?? null ) !== $expected ? 'lost' : ( \Shop::write( $key, $value ) ? 'written' : 'failed' );
		}
		public function read_checkout_payment_list_setting(): array {
			return \Shop::$list_unreadable ? [ 'status' => 'read_failed', 'value' => null ] : $this->read_setting_for_update( 'gateway_enabled_list' );
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	final class YSCrypto {
		public static function encrypt_for_storage( string $value ): string { return 'sealed:' . $value; }
		public static function decrypt_from_storage( string $value ): string { return str_starts_with( $value, 'sealed:' ) ? substr( $value, 7 ) : ''; }
	}
	final class YSLogger {
		public static function info( string $channel, string $message, array $context = [] ): void { \Shop::$logs[] = [ 'info', $message ]; }
		public static function warning( string $channel, string $message, array $context = [] ): void { \Shop::$logs[] = [ 'warning', $message ]; }
		public static function error( string $channel, string $message, array $context = [] ): void { \Shop::$logs[] = [ 'error', $message ]; }
	}
}

namespace YangSheep\Ecommerce\Admin {
	/** 只留通知元件會問的：這一頁走新版後台。 */
	final class YSAdminAssets {
		public static function is_rebuilt_request(): bool { return true; }
	}
}

namespace YangSheep\Ecommerce\Handlers {
	/** 商品、國家、分類限制不在本測具範圍：一律放行。 */
	final class YSRestrictionEngine {
		public static function is_available( mixed ...$unused ): bool { return true; }
	}
}

namespace {
	use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
	use YangSheep\Ecommerce\Admin\YSPaymentSetupAdmin;
	use YangSheep\Ecommerce\Admin\YSProviderAdmin;
	use YangSheep\Ecommerce\Core\Provider\YSProviderFirstEnable;
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry as Providers;
	use YangSheep\Ecommerce\Gateways\YSGatewayRegistry as Gateways;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMethodSwitch;
	use YangSheep\Ecommerce\YSEcommerce;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings;
	use YangSheep\YSCartJkopay\Plugin;

	$options     = getopt( '', [ 'core-root:', 'plugin-root:' ] );
	$options     = is_array( $options ) ? $options : [];
	$core_root   = is_string( $options['core-root'] ?? null ) ? rtrim( str_replace( '\\', '/', $options['core-root'] ), '/' ) : '';
	$plugin_root = is_string( $options['plugin-root'] ?? null ) ? rtrim( str_replace( '\\', '/', $options['plugin-root'] ), '/' ) : dirname( __DIR__, 2 );
	if ( '' === $core_root || ! is_file( $core_root . '/src/Admin/YSProviderAdmin.php' ) ) {
		echo "SKIP v1111_close_and_reopen_behavior: 需要 --core-root=<YS CART 根目錄>\n";
		exit( 0 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_CART_JKOPAY_DIR', $plugin_root . '/' );
	define( 'YS_CART_JKOPAY_VERSION', 'fixture' );
	define( 'YS_CART_JKOPAY_BASENAME', 'ys-cart-jkopay/ys-cart-jkopay.php' );
	preg_match( "/define\\(\\s*'YS_ECOMMERCE_VERSION',\\s*'([^']+)'\\s*\\)/", (string) file_get_contents( $core_root . '/ys-cart.php' ), $version );
	define( 'YS_ECOMMERCE_VERSION', $version[1] ?? '' );
	spl_autoload_register( static function ( string $class ) use ( $core_root, $plugin_root ): void {
		foreach ( [ 'YangSheep\\YSCartJkopay\\' => $plugin_root, 'YangSheep\\Ecommerce\\' => $core_root ] as $prefix => $root ) {
			$path = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( str_starts_with( $class, $prefix ) && is_file( $path ) ) {
				require_once $path;
			}
		}
	} );
	$GLOBALS['wpdb'] = new ShopDb();
	// 「供應商管理」要還沒送出輸出才會導頁：結果先收著，最後一起印。
	ob_start();

	const JKO      = 'ys_ec_jkopay';
	const PROVIDER = 'ys_provider_ys_jkopay_enabled';
	const METHODS  = 'ys_methods_payment_state';
	const CHECKOUT = 'gateway_enabled_list';
	const NORMAL   = '使用街口支付 APP 掃碼或網頁付款。';
	const REFUNDS  = '這個付款方式已關閉，只用來處理先前訂單的退款。';
	$keys  = [ 'ys_ec_jkopay_store_id' => '12345678-1234-1234-1234-123456789012', 'ys_ec_jkopay_api_key' => 'sealed:api', 'ys_ec_jkopay_secret_key' => 'sealed:secret' ];
	// 結帳頁還有別的付款方式，任何一步都不准動到它。
	$other = [ 'enabled' => true, 'order' => 20, 'note' => 'keep' ];

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) ) . "\n";
	};

	/** 新的請求：設定表留著，YS CART 的供應商與閘道登記重新來過，外掛重新掛好接點。 */
	$request = static function (): void {
		Shop::$filters = [];
		Providers::reset();
		foreach ( [ 'gateways' => [], 'third_party_loaded' => false ] as $name => $value ) {
			( new ReflectionProperty( Gateways::class, $name ) )->setValue( null, $value );
		}
		$_GET = [];
		$_POST = [];
		Plugin::instance()->init();
	};
	/** 後台請求：先跑 admin_init，再做這一頁的事。回導去哪一頁、帶什麼參數。 */
	$admin = static function ( callable $act ) use ( $request ): array {
		$request();
		do_action( 'admin_init' );
		try {
			$act();
		} catch ( ShopRedirect $redirect ) {
			parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
			return $query;
		} catch ( ShopDie $stop ) {
			return [ 'die' => $stop->getMessage() ];
		}
		return [];
	};
	/** 「供應商管理」街口那張卡片的啟用／停用按鈕。$from＝這時網址上的參數。 */
	$press = static fn ( array $from = [ 'page' => 'ys-ec-providers' ] ): array => $admin( static function () use ( $from ): void {
		Shop::$referer = add_query_arg( $from, admin_url( 'admin.php' ) );
		$_POST         = [ 'ys_ec_toggle_provider' => 'ys_jkopay' ];
		YSProviderAdmin::render();
	} );
	/** 街口設定頁按儲存：表單照畫面當下的值送出，只有開關照這次的選擇。 */
	$save = static fn ( bool $on, array $changes = [], ?callable $meanwhile = null ): array => $admin( static function () use ( $on, $changes, $meanwhile ): void {
		$view          = YSJkopaySettings::get_settings_for_render();
		Shop::$referer = admin_url( 'admin.php?page=ys-provider-jkopay&ys_ec_jkopay_saved=1' );
		$_POST         = $changes + ( $on ? [ 'ys_ec_jkopay_enabled' => '1' ] : [] ) + [
			'ys_ec_jkopay_enabled_snapshot' => $view['enabled_snapshot'],
			'ys_ec_jkopay_test_mode'        => (string) $view['test_mode'],
			'ys_ec_jkopay_store_id'         => (string) $view['store_id'],
			'ys_ec_jkopay_api_key'          => '',
			'ys_ec_jkopay_secret_key'       => '',
			'ys_ec_jkopay_qr_valid_time'    => (string) $view['qr_valid_time'],
			'ys_ec_jkopay_payment_type'     => (string) $view['payment_type'],
		];
		if ( null !== $meanwhile ) {
			$meanwhile();
		}
		YSJkopaySettings::handle_save();
	} );
	/** 店家現在看到的樣子（每次都是新的請求）。 */
	$now = static function () use ( $request ): array {
		$request();
		$gateway = Gateways::get( JKO );
		$status  = null === $gateway ? [] : ( new ReflectionMethod( YSPaymentSetupAdmin::class, 'gateway_setup_status' ) )->invoke( null, JKO, $gateway, YSEcommerce::get_instance() );
		$list    = YSPaymentMethodSwitch::checkout_list_state( YSEcommerce::get_instance() )['list'];
		$order   = [ 'total' => 500.0, 'order_total' => 500.0, 'currency' => 'TWD' ];
		return [
			'設定頁'     => in_array( 'ys-provider-jkopay', array_column( Providers::enabled_admin_pages(), 'slug' ), true ),
			'設定頁開關' => '1' === YSJkopaySettings::get_settings_for_render()['enabled'],
			'那一列按得動' => (bool) ( $status['enabled'] ?? false ),
			'那一列開著' => YSPaymentMethodSwitch::in_list( $list, JKO ),
			'結帳列得出' => array_key_exists( JKO, Gateways::get_available( $order ) ) && array_key_exists( JKO, Gateways::get_available( $order, true ) ),
			'說明'       => null !== $gateway ? $gateway->get_description() : '',
		];
	};
	$rows = static fn (): array => json_decode( Shop::$settings[ METHODS ] ?? '[]', true );
	$list = static fn (): ?array => isset( Shop::$settings[ CHECKOUT ] ) ? json_decode( Shop::$settings[ CHECKOUT ], true ) : null;
	/** 「金流設置」切換街口那一列再儲存：鎖住就按不動；存檔會改結帳清單，並把付款方式那一列寫成一樣。 */
	$setup = static function ( bool $on ) use ( $now, $rows, $list ): bool {
		if ( ! $now()['那一列按得動'] ) {
			return false;
		}
		$state                    = $rows();
		$state[ JKO ]['enabled']  = $on;
		Shop::$settings[ METHODS ]  = (string) json_encode( $state );
		$kept                     = array_values( array_diff( $list() ?? [ 'bank_transfer', JKO ], [ JKO ] ) );
		Shop::$settings[ CHECKOUT ] = (string) json_encode( $on ? [ ...$kept, JKO ] : $kept );
		return true;
	};
	/** 供應商管理頁上由外掛印的通知。 */
	$notice = static function ( array $query ) use ( $request ): string {
		$request();
		$_GET = $query;
		ob_start();
		do_action( 'admin_notices' );
		return (string) ob_get_clean();
	};
	$start = static function ( array $settings ) use ( $other ): void {
		Shop::$settings = $settings + [ METHODS => (string) json_encode( [ 'bank_transfer' => $other ] ) ];
		Shop::$writes   = Shop::$logs = Shop::$broken = [];
		Shop::$list_unreadable = false;
		Shop::$unreadable      = [];
	};
	$open      = [ '設定頁' => true, '設定頁開關' => true, '那一列按得動' => true, '那一列開著' => true, '結帳列得出' => true, '說明' => NORMAL ];
	$closed    = [ '設定頁' => false, '設定頁開關' => false, '那一列按得動' => false, '結帳列得出' => false, '說明' => REFUNDS ];
	// 店家只在「金流設置」把街口關掉、供應商開著。
	$row_off   = [ '設定頁' => true, '設定頁開關' => false, '那一列按得動' => true, '那一列開著' => false, '結帳列得出' => false, '說明' => NORMAL ];
	$same      = static fn ( array $expected, array $actual ): bool => $expected === array_intersect_key( $actual, $expected );
	$untouched = static fn (): bool => $other === ( $rows()['bank_transfer'] ?? null );
	$warned    = static fn (): array => array_values( array_filter( Shop::$logs, static fn ( array $log ): bool => 'info' !== $log[0] ) );
	$merges    = class_exists( YSProviderFirstEnable::class );

	// ── 第一次啟用 ──
	$start( [] );
	$to    = $press();
	$blank = $now();
	$check( 'ys-ec-providers' === ( $to['page'] ?? '' ) && [ true, true, false, false ] === [ $blank['設定頁'], $blank['設定頁開關'], $blank['那一列按得動'], $blank['結帳列得出'] ] && NORMAL === $blank['說明'],
		'A1 第一次從供應商管理啟用、還沒填金鑰：設定頁出現、開關顯示開，「金流設置」等金鑰', [ $to, $blank ] );
	$to = $save( true, [ 'ys_ec_jkopay_store_id' => $keys['ys_ec_jkopay_store_id'], 'ys_ec_jkopay_api_key' => 'api', 'ys_ec_jkopay_secret_key' => 'secret' ] );
	$check( 'ys-provider-jkopay' === ( $to['page'] ?? '' ) && '1' === ( $to['ys_ec_jkopay_saved'] ?? '' ) && $open === $now() && $untouched() && [] === $warned(),
		'A2 填好金鑰儲存：回到設定頁，「金流設置」按得動、結帳列得出來', [ $to, $now(), $warned() ] );
	if ( $merges ) {
		$start( $keys + [ CHECKOUT => '["bank_transfer"]' ] );
		$press();
		$check( $open === $now() && [ 'bank_transfer', JKO ] === $list() && $untouched(), 'A3 「金流設置」存過、清單裡還沒有街口時第一次啟用：一樣按一次就全開', [ $now(), $list() ] );
	}

	// ── 在設定頁關閉，再從供應商管理啟用 ──
	$text  = '街口支付設定已儲存，街口支付已停用。';
	$toast = method_exists( YSAdminNoticePartial::class, 'feedback' );
	foreach ( [ 'B 沒存過「金流設置」' => [], 'C 存過「金流設置」' => [ CHECKOUT => '["bank_transfer","ys_ec_jkopay"]' ] ] as $label => $saved_list ) {
		$start( $keys + $saved_list );
		$press();
		$to = $save( false, [ 'ys_ec_jkopay_qr_valid_time' => '900' ] );
		$check( [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1', 'ys_ec_jkopay_disabled' => '1' ] === $to, $label . '：設定頁關閉後儲存，回到供應商管理', $to );
		$check( '900' === Shop::$settings['ys_ec_jkopay_qr_valid_time'] && '0' === Shop::$settings[ PROVIDER ] && $same( $closed, $now() ), $label . '：設定頁收起、結帳不列、那一列鎖住並寫只用來退款；同一次改的設定有存', [ Shop::$settings, $now() ] );
		$check( 'auto' === Gateways::refund_capability( JKO ), $label . '：關閉之後先前的訂單照樣可以線上退款' );
		$printed = $notice( $to );
		$check( 1 === substr_count( $printed, $text ) && ( $toast
			? str_contains( $printed, 'data-ysca-operation-feedback="success"' ) && str_contains( $printed, 'data-ysca-operation-query="ys_ec_jkopay_disabled"' ) && ! str_contains( $printed, 'class="notice' )
			: str_contains( $printed, 'notice-success' ) ), $label . '：供應商管理跳出「' . $text . '」（有右下通知的 YS CART 只用右下通知，重新整理不再跳）', $printed );
		$to = $press( $to );
		$check( 'ys-ec-providers' === ( $to['page'] ?? '' ) && $open === $now() && $untouched() && [] === $warned(), $label . '：再從供應商管理按一次啟用就全部打開', [ $to, $now(), $rows(), $warned() ] );
		$check( '' === $notice( $to ) && '' === $notice( [ 'page' => 'ys-ec-providers', 'ys_ec_jkopay_disabled' => '1' ] ), $label . '：啟用之後不會再說已停用', $to );
	}
	$press();
	$check( $same( $closed, $now() ), 'D1 從供應商管理停用：跟在設定頁關閉一樣', $now() );
	$check( '' === $notice( [ 'page' => 'ys-ec-providers', 'ys_ec_provider_updated' => '1' ] ) && '' === $notice( [ 'page' => 'ys-ec-orders', 'ys_ec_jkopay_disabled' => '1' ] ) && '' === $notice( [ 'page' => [ 'x' ], 'ys_ec_jkopay_disabled' => [ '1' ] ] ),
		'D2 沒帶結果參數、不是供應商管理頁、參數不是字串：都不出通知' );
	$press();
	$check( $open === $now(), 'D3 供應商管理停用再啟用：按一次就全部打開', $now() );

	// ── 店家只在「金流設置」關掉街口 ──
	$start( $keys + [ CHECKOUT => '["bank_transfer","ys_ec_jkopay"]' ] );
	$press();
	$check( true === $setup( false ) && $row_off === $now(), 'E1 只在「金流設置」關掉：設定頁的開關顯示關，那一列照樣按得動，不寫「只用來退款」', $now() );
	$to = $save( false, [ 'ys_ec_jkopay_qr_valid_time' => '900' ] );
	$check( 'ys-provider-jkopay' === ( $to['page'] ?? '' ) && '1' === ( $to['ys_ec_jkopay_saved'] ?? '' ) && '900' === Shop::$settings['ys_ec_jkopay_qr_valid_time'] && $row_off === $now(), 'E2 這時在設定頁只改別的欄位：留在設定頁，開關不變', [ $to, $now() ] );
	$press();
	$check( $same( $closed, $now() ), 'E3 再關供應商', $now() );
	$press();
	$check( $row_off === $now() && [ 'bank_transfer' ] === $list(), 'E4 再從供應商管理啟用：照店家在「金流設置」的選擇維持關閉，那一列按得動', [ $now(), $list() ] );
	$check( true === $setup( true ) && $open === $now(), 'E5 在「金流設置」把那一列打開：結帳列得出來', $now() );
	$setup( false );
	$to = $save( true );
	$check( 'ys-provider-jkopay' === ( $to['page'] ?? '' ) && $open === $now() && [ 'bank_transfer', JKO ] === $list() && $untouched(), 'E6 改在設定頁打開：付款方式和結帳清單一起打開', [ $to, $now(), $list() ] );

	// ── 1.1.10 以前在設定頁關閉過的網站（那時會把付款方式那一列也關掉，結帳清單留著街口） ──
	$old = static fn ( bool $provider, ?string $checkout, bool $with_keys = true ): array => ( $with_keys ? $keys : [] ) + ( null === $checkout ? [] : [ CHECKOUT => $checkout ] ) + [
		PROVIDER                                  => $provider ? '1' : '0',
		'ys_ec_jkopay_enabled'                    => $provider ? '1' : '0',
		'ys_capability_ys_jkopay_payment_enabled' => '1',
		METHODS                                   => (string) json_encode( [ 'bank_transfer' => $other, JKO => [ 'enabled' => false, 'order' => 7, 'provider_id' => 'ys_jkopay', 'note' => 'keep' ] ] ),
	];
	$listed   = '["bank_transfer","ys_ec_jkopay"]';
	$visit    = static fn (): array => $admin( static function (): void {} );
	$restored = [ 'bank_transfer' => $other, JKO => [ 'enabled' => true, 'order' => 7, 'provider_id' => 'ys_jkopay', 'note' => 'keep' ] ];
	foreach ( [ '結帳清單有街口' => $listed, '沒存過「金流設置」' => null ] as $label => $checkout ) {
		$start( $old( false, $checkout ) );
		$visit();
		$check( $restored === $rows() && $same( $closed, $now() ), "F1 更新前是關著的（{$label}）：更新後仍然關著", [ $rows(), $now() ] );
		$press();
		$check( $open === $now(), "F2 更新前是關著的（{$label}）：從供應商管理按一次啟用就全部打開", $now() );

		$start( $old( true, $checkout ) );
		$before = $now();
		$visit();
		$check( false === $before['結帳列得出'] && $open === $now() && $restored === $rows() && [] === $warned() && 1 === count( Shop::$logs ), "F3 重新啟用過卻卡住的（{$label}）：更新後結帳直接恢復，並留一筆紀錄", [ $before, $now(), Shop::$logs ] );
	}
	foreach ( [
		'F4 店家在「金流設置」自己關掉的、供應商開著'       => [ $old( true, '["bank_transfer"]' ), true ],
		'F5 店家在「金流設置」自己關掉的、供應商也關著'     => [ $old( false, '["bank_transfer"]' ), false ],
		'F6 供應商開著、金鑰沒填'                           => [ $old( true, $listed, false ), false ],
		'F7 結帳清單是壞的，看不出是誰關的'                 => [ $old( true, '{"a":1}' ), true ],
	] as $label => [ $settings, $pressable ] ) {
		$start( $settings );
		$visit();
		$check( false === ( $rows()[ JKO ]['enabled'] ?? null ) && $pressable === $now()['那一列按得動'], $label . '：不自動打開' . ( $pressable ? '，那一列按得動' : '' ), [ $rows(), $now() ] );
	}

	$start( $old( true, $listed ) );
	$visit();
	$state                   = $rows();
	$state[ JKO ]['enabled'] = false;
	Shop::$settings[ METHODS ] = (string) json_encode( $state );
	Shop::$writes            = [];
	$visit();
	$visit();
	$check( [] === Shop::$writes && false === $rows()[ JKO ]['enabled'], 'F8 做過一次就記住：之後不再自動打開，也不再寫設定', Shop::$writes );
	$start( $keys );
	$visit();
	$visit();
	$check( 1 === count( Shop::$writes ) && ! isset( $rows()[ JKO ] ), 'F9 沒有東西要還原的網站：只記一次', Shop::$writes );

	$start( $old( true, $listed ) );
	Shop::$list_unreadable = true;
	$visit();
	$skipped               = [ Shop::$writes, $rows()[ JKO ]['enabled'] ];
	Shop::$list_unreadable = false;
	$visit();
	$check( [ [], false ] === $skipped && $open === $now(), 'F10 結帳清單這次讀不到：先不動、不記，下次再做', [ $skipped, $now() ] );
	$start( $old( true, $listed ) );
	Shop::$broken = [ METHODS ];
	$visit();
	$skipped      = [ Shop::$writes, $rows()[ JKO ]['enabled'] ];
	Shop::$broken = [];
	$visit();
	$check( [ [], false ] === $skipped && $open === $now(), 'F11 這次寫不進去：不記，下次再做', [ $skipped, $now() ] );
	foreach ( [
		'F12 付款方式的開關這次讀不到' => [ METHODS ],
		'F13 街口金鑰這次讀不到'       => [ 'ys_ec_jkopay_store_id', 'ys_ec_jkopay_api_key', 'ys_ec_jkopay_secret_key' ],
	] as $label => $keys_down ) {
		$start( $old( true, $listed ) );
		Shop::$unreadable = $keys_down;
		$visit();
		$skipped          = [ Shop::$writes, $rows()[ JKO ]['enabled'] ];
		Shop::$unreadable = [];
		$visit();
		$check( [ [], false ] === $skipped && $open === $now(), $label . '：先不動、不記，下次再做', [ $skipped, $now() ] );
	}
	$start( $old( true, $listed, false ) );
	Shop::$unreadable = [ PROVIDER ];
	$visit();
	$check( [] === Shop::$writes && false === $rows()[ JKO ]['enabled'], 'F14 供應商的開關這次讀不到：不當成關著的，不打開還沒填金鑰的街口', [ Shop::$writes, $rows() ] );
	$start( [ 'ys_ec_jkopay_method_restored' => '1' ] + $old( true, $listed ) );
	Shop::$unreadable = [ 'ys_ec_jkopay_method_restored' ];
	$visit();
	$check( [] === Shop::$writes && false === $rows()[ JKO ]['enabled'], 'F15 「做過了」的記號這次讀不到：不會再做一次', [ Shop::$writes, $rows() ] );

	// ── 新舊兩個啟用設定同時存在、值不一樣：以新的（供應商管理用的）為準，只有舊的才看舊的 ──
	// 金鑰都沒填，「更新後要不要把付款方式打開」就只看供應商當成開著還是關著：關著才打開。
	$enabled = static fn ( ?string $new, ?string $legacy ): array => array_filter( [ PROVIDER => $new, 'ys_ec_jkopay_enabled' => $legacy ], 'is_string' )
		+ array_diff_key( $old( true, $listed, false ), [ PROVIDER => 1, 'ys_ec_jkopay_enabled' => 1 ] );
	foreach ( [
		'H1 新的是關、舊的是開' => [ '0', '1', false ],
		'H2 新的是開、舊的是關' => [ '1', '0', true ],
		'H3 只有舊的、是關'     => [ null, '0', false ],
		'H4 只有舊的、是開'     => [ null, '1', true ],
	] as $label => [ $new, $legacy, $opened ] ) {
		$start( $enabled( $new, $legacy ) );
		$shown = $now()['設定頁'];
		$visit();
		$got   = [ $shown, $rows()[ JKO ]['enabled'] ?? null, Shop::$settings['ys_ec_jkopay_method_restored'] ?? null ];
		$check( [ $opened, ! $opened, '1' ] === $got, $label . '：街口當成' . ( $opened ? '開著，設定頁看得到，不動付款方式' : '關著，設定頁收起，付款方式的開關先還原' ), $got );
		// 金鑰填好、付款方式開著的網站：設定頁的「啟用街口支付」和結帳頁看的是同一個。
		$start( [ METHODS => (string) json_encode( $restored ) ] + $keys + $enabled( $new, $legacy ) );
		$got = array_intersect_key( $now(), [ '設定頁開關' => 1, '結帳列得出' => 1 ] );
		$check( [ '設定頁開關' => $opened, '結帳列得出' => $opened ] === $got, $label . '：設定頁的開關顯示' . ( $opened ? '開，結帳列得出來' : '關，結帳不列' ), $got );
	}

	// ── 存不進去與開著舊頁面 ──
	$start( $keys + [ CHECKOUT => $listed ] );
	$press();
	Shop::$broken = [ PROVIDER ];
	$to           = $save( false, [ 'ys_ec_jkopay_qr_valid_time' => '900' ] );
	Shop::$broken = [];
	$check( 'ys-provider-jkopay' === ( $to['page'] ?? '' ) && '0' === ( $to['ys_ec_jkopay_saved'] ?? '' ) && 'provider_lifecycle_save_failed' === ( $to['ys_ec_jkopay_error'] ?? '' ) && $open === $now() && ! isset( Shop::$settings['ys_ec_jkopay_qr_valid_time'] ),
		'G1 關閉存不進去：留在設定頁說明沒存成，街口維持開著，其他欄位也沒存', [ $to, $now() ] );
	$to = $save( true, [ 'ys_ec_jkopay_qr_valid_time' => '900' ], static function (): void { Shop::$settings[ PROVIDER ] = '0'; } );
	$check( 'ys-ec-providers' === ( $to['page'] ?? '' ) && '1' === ( $to['ys_ec_jkopay_disabled'] ?? '' ) && '0' === Shop::$settings[ PROVIDER ] && '900' === Shop::$settings['ys_ec_jkopay_qr_valid_time'],
		'G2 設定頁開著時別人已在供應商管理停用：設定照存、不把街口打開，回到看得到的供應商管理', $to );
	$start( $keys + [ CHECKOUT => $listed ] );
	$press();
	$setup( false );
	$to = $save( true, [], static function (): void { Shop::$settings[ PROVIDER ] = '0'; Shop::$broken = [ METHODS ]; } );
	$check( 'ys-ec-providers' === ( $to['page'] ?? '' ) && 'provider_lifecycle_save_failed' === ( $to['ys_ec_jkopay_error'] ?? '' ) && ! isset( $to['ys_ec_jkopay_disabled'] ), 'G3 設定頁已經收起來時存不進去：一樣回到供應商管理，不會是沒有權限的頁面', $to );
	$printed = $notice( $to );
	$check( str_contains( $printed, '街口支付設定沒有儲存，街口支付目前是停用的。請先在這裡啟用，再到設定頁重新儲存。' ) && ! str_contains( $printed, $text ) && str_contains( $printed, $toast ? 'data-ysca-operation-feedback="danger"' : 'notice-error' ),
		'G4 供應商管理說明沒有儲存、下一步怎麼做', $printed );

	echo "SUMMARY pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
