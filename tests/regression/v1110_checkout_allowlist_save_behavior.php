<?php
/**
 * 街口後台存檔與結帳顯示清單的行為測試。
 * 使用指定核心匯出中的生命週期與清單併入類別，WordPress 與設定表由記憶體替身提供。
 *
 * Run: php tests/regression/v1110_checkout_allowlist_save_behavior.php --core-root=<核心匯出目錄>
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce {

	final class YSEcommerce {
		public static array $settings = [];
		public static array $cached_settings = [];
		public static array $writes = [];

		public static function get_instance(): self {
			return new self();
		}

		public function get_setting( string $key, $default = null ) {
			return self::$cached_settings[ $key ] ?? self::$settings[ $key ] ?? $default;
		}

		public function forget_setting( string $key ): void {
			unset( self::$cached_settings[ $key ] );
		}

		public function update_setting( string $key, string $value ): bool {
			$this->forget_setting( $key );
			self::$settings[ $key ] = $value;
			self::$writes[] = $key;
			return true;
		}

		/** 直接讀設定列（不看快取，也不算一次設定表查詢）。 */
		public function read_setting_for_update( string $key ): array {
			$value = self::$settings[ $key ] ?? null;
			return [ 'status' => null === $value ? 'missing' : 'value', 'value' => $value ];
		}

		public function insert_setting_if_absent( string $key, string $value ): string {
			return array_key_exists( $key, self::$settings ) ? 'lost' : ( $this->update_setting( $key, $value ) ? 'written' : 'failed' );
		}

		/** 值還是讀到的那個才寫（YS CART 3.0.5 起，付款方式與結帳清單都這樣寫）。 */
		public function compare_and_set_setting( string $key, ?string $expected, string $value ): string {
			return ( self::$settings[ $key ] ?? null ) !== $expected ? 'lost' : ( $this->update_setting( $key, $value ) ? 'written' : 'failed' );
		}
	}
}

namespace YangSheep\Ecommerce\Utils {

	final class YSLogger {
		public static array $warnings = [];

		public static function warning( string $channel, string $message, array $context = [] ): void {
			self::$warnings[] = $context;
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
	use YangSheep\Ecommerce\Services\Checkout\YSCheckoutAllowlistMerge;
	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\Ecommerce\YSEcommerce;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings;

	final class AllowlistSaveRedirect extends RuntimeException {}
	final class AllowlistSaveDenied extends RuntimeException {
		public function __construct( string $message, int $status, public readonly array $args = [] ) {
			parent::__construct( $message, $status );
		}
	}

	final class AllowlistSettingsTable {
		public string $prefix = 'wp_';
		public int $reads = 0;

		public function prepare( string $sql, string $key ): string {
			return $key;
		}

		public function get_var( string $key ): ?string {
			++$this->reads;
			return YSEcommerce::$settings[ $key ] ?? null;
		}
	}

	function current_user_can( string $capability ): bool {
		return 'manage_options' === $capability && $GLOBALS['allowlist_can_manage'];
	}

	function esc_html__( string $value, string $domain ): string {
		return $value;
	}

	function __( string $value, string $domain ): string {
		return $value;
	}

	function wp_die( string $message, string|int $title = '', array $args = [] ): never {
		$status = $args['response'] ?? ( is_int( $title ) ? $title : 500 );
		throw new AllowlistSaveDenied( $message, $status, $args );
	}

	function check_admin_referer( string $action ): void {
		if ( 'ys_ec_jkopay_save_settings' !== $action || ! $GLOBALS['allowlist_nonce_valid'] ) {
			throw new AllowlistSaveDenied( 'Nonce rejected', 403 );
		}
	}

	function wp_unslash( string $value ): string {
		return stripslashes( $value );
	}

	function sanitize_text_field( string $value ): string {
		return trim( $value );
	}

	function sanitize_key( string $value ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) );
	}

	function wp_json_encode( $value, int $flags = 0 ): string {
		return json_encode( $value, $flags | JSON_THROW_ON_ERROR );
	}

	// 沒有外掛掛接點。核心寫付款方式開關時會先收集各外掛的宣告（YS CART 3.0.5 起）；街口的宣告由設定頁直接交給核心。
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		return $value;
	}

	function absint( string $value ): int {
		return abs( (int) $value );
	}

	function wp_get_referer(): false {
		return false;
	}

	function admin_url( string $path ): string {
		return '/wp-admin/' . $path;
	}

	// 也接受 WordPress 的陣列形式；值為 false 表示從網址拿掉這個參數（替身網址本來就沒有，略過）。
	function add_query_arg( string|array $key, ?string $value = null, ?string $url = null ): string {
		$args = is_array( $key ) ? $key : [ $key => $value ];
		$url = is_array( $key ) ? (string) $value : (string) $url;
		foreach ( $args as $name => $arg ) {
			if ( false !== $arg ) {
				$url .= '&' . $name . '=' . $arg;
			}
		}
		return $url;
	}

	function wp_safe_redirect( string $url ): never {
		throw new AllowlistSaveRedirect( $url );
	}

	function prepare_save( ?string $saved_list, bool $checked, ?bool $initially_checked = null ): void {
		YSEcommerce::$settings = null === $saved_list ? [] : [ 'gateway_enabled_list' => $saved_list ];
		YSEcommerce::$settings['ys_ec_jkopay_enabled'] = ( $initially_checked ?? ! $checked ) ? '1' : '0';
		YSEcommerce::$cached_settings = [];
		YSEcommerce::$writes = [];
		YSLogger::$warnings = [];
		$GLOBALS['wpdb'] = new AllowlistSettingsTable();
		$GLOBALS['allowlist_can_manage'] = true;
		$GLOBALS['allowlist_nonce_valid'] = true;
		$_POST = $checked ? [ 'ys_ec_jkopay_enabled' => '1' ] : [];
	}

	function save_jkopay_settings( bool $expected_enabled ): bool {
		// 有供應商開關的核心：街口關著時設定頁不登記，回供應商管理頁。
		$expected_url = $expected_enabled || ! class_exists( YSProviderLifecycleState::class, false )
			? '/wp-admin/admin.php?page=ys-provider-jkopay&ys_ec_jkopay_saved=1'
			: '/wp-admin/admin.php?page=ys-ec-providers&ys_ec_provider_updated=1&ys_ec_jkopay_disabled=1';
		try {
			YSJkopaySettings::handle_save();
		} catch ( AllowlistSaveRedirect $redirect ) {
			return $expected_url === $redirect->getMessage()
				&& ( $expected_enabled ? '1' : '0' ) === ( YSEcommerce::$settings['ys_ec_jkopay_enabled'] ?? null );
		}
		return false;
	}

	function list_writes(): int {
		return count( array_keys( YSEcommerce::$writes, 'gateway_enabled_list', true ) );
	}

	$options = getopt( '', [ 'core-root:', 'without-merge-helper' ] );
	$core_root = rtrim( (string) ( $options['core-root'] ?? '' ), '/\\' );
	$helper = $core_root . '/src/Services/Checkout/YSCheckoutAllowlistMerge.php';
	$interface = $core_root . '/src/Gateways/YSGatewayInterface.php';
	$lifecycle = $core_root . '/src/Core/Provider/YSProviderLifecycleState.php';
	$registry = $core_root . '/src/Core/Provider/YSProviderLifecycleRegistry.php';
	if ( '' === $core_root || ! is_file( $helper ) || ! is_file( $interface ) || ! is_file( $lifecycle ) || ! is_file( $registry ) ) {
		fwrite( STDERR, "--core-root must point to the core source export\n" );
		exit( 2 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	require $interface;
	$addon = dirname( __DIR__, 2 );
	require $addon . '/src/Gateway/Jkopay/YSJkopayGateway.php';
	require $addon . '/src/Gateway/Jkopay/YSJkopaySettings.php';

	$original = '["bank_transfer","ys_ec_payuni_credit"]';
	if ( isset( $options['without-merge-helper'] ) ) {
		prepare_save( $original, true );
		try {
			$passed = ! class_exists( YSCheckoutAllowlistMerge::class )
				&& save_jkopay_settings( true )
				&& $original === YSEcommerce::$settings['gateway_enabled_list']
				&& 0 === list_writes()
				&& 0 === $GLOBALS['wpdb']->reads
				&& [] === YSLogger::$warnings;
		} catch ( Throwable $error ) {
			fwrite( STDERR, $error->getMessage() . "\n" );
			$passed = false;
		}
		exit( $passed ? 0 : 1 );
	}

	require $helper;

	$pass = 0;
	$fail = 0;
	$check = static function ( bool $value, string $name ) use ( &$pass, &$fail ): void {
		if ( $value ) {
			++$pass;
			echo "PASS {$name}\n";
			return;
		}
		++$fail;
		echo "FAIL {$name}\n";
	};

	$with_jkopay = '["bank_transfer","ys_ec_payuni_credit","ys_ec_jkopay"]';
	prepare_save( $original, true );
	$check( save_jkopay_settings( true ) && $with_jkopay === YSEcommerce::$settings['gateway_enabled_list'] && 1 === list_writes() && [] === YSLogger::$warnings, 'A 勾選時加到清單尾端並保留原順序' );

	prepare_save( $with_jkopay, true );
	$check( save_jkopay_settings( true ) && $with_jkopay === YSEcommerce::$settings['gateway_enabled_list'] && 0 === list_writes() && [] === YSLogger::$warnings, 'B 已在清單時不重複寫入' );

	prepare_save( $with_jkopay, false );
	$check( save_jkopay_settings( false ) && $with_jkopay === YSEcommerce::$settings['gateway_enabled_list'] && 0 === list_writes() && 0 === $GLOBALS['wpdb']->reads, 'C 取消勾選時不移除也不讀取清單' );

	prepare_save( null, true );
	$check( save_jkopay_settings( true ) && ! array_key_exists( 'gateway_enabled_list', YSEcommerce::$settings ) && 0 === list_writes() && [] === YSLogger::$warnings, 'D 從未存過清單時不建立' );

	$process = proc_open(
		[ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), '-d', 'extension_dir=' . ini_get( 'extension_dir' ), '-d', 'extension=mbstring', __FILE__, '--core-root=' . $core_root, '--without-merge-helper' ],
		[ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
		$pipes
	);
	$old_core_ok = false;
	if ( is_resource( $process ) ) {
		$child_stdout = stream_get_contents( $pipes[1] );
		$child_stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$old_core_ok = 0 === proc_close( $process ) && '' === $child_stdout && '' === $child_stderr;
		if ( ! $old_core_ok ) {
			fwrite( STDERR, $child_stdout . $child_stderr );
		}
	}
	$check( $old_core_ok, 'E 舊核心沒有併入類別時仍完成設定存檔' );

	prepare_save( '[]', true );
	$check( save_jkopay_settings( true ) && '["ys_ec_jkopay"]' === YSEcommerce::$settings['gateway_enabled_list'] && 1 === list_writes(), 'F 曾存過的空清單可加入街口' );

	prepare_save( '{"not":"a list"}', true );
	$check( save_jkopay_settings( true ) && '{"not":"a list"}' === YSEcommerce::$settings['gateway_enabled_list'] && 0 === list_writes() && [ [ 'list' => 'gateway_enabled_list', 'method' => 'ys_ec_jkopay', 'result' => 'malformed' ] ] === YSLogger::$warnings, 'G 清單格式錯誤時保留原值、記警告且完成存檔' );

	foreach ( [ 'allowlist_can_manage' => 'H 無後台權限', 'allowlist_nonce_valid' => 'I nonce 無效' ] as $guard => $name ) {
		prepare_save( $original, true );
		$GLOBALS[ $guard ] = false;
		$rejected = false;
		try {
			YSJkopaySettings::handle_save();
		} catch ( AllowlistSaveDenied $error ) {
			$rejected = 403 === $error->getCode();
		} catch ( AllowlistSaveRedirect $redirect ) {
			$rejected = false;
		}
		$check( $rejected && $original === YSEcommerce::$settings['gateway_enabled_list'] && [] === YSEcommerce::$writes && 0 === $GLOBALS['wpdb']->reads, $name . '時拒絕寫入' );
	}

	prepare_save( $original, true );
	$_POST['ys_ec_jkopay_payment_type'] = 'regular';
	$check(
		save_jkopay_settings( true )
		&& 'regular' === ( YSEcommerce::$settings['ys_ec_jkopay_payment_type'] ?? null )
		&& $with_jkopay === YSEcommerce::$settings['gateway_enabled_list']
		&& 1 === list_writes(),
		'J 啟用定期扣款時保留既有方式順序並加入同一個街口方式'
	);

	prepare_save( $original, false );
	$_POST['ys_ec_jkopay_payment_type'] = 'regular';
	$check(
		save_jkopay_settings( false )
		&& 'regular' === ( YSEcommerce::$settings['ys_ec_jkopay_payment_type'] ?? null )
		&& $original === YSEcommerce::$settings['gateway_enabled_list']
		&& 0 === list_writes()
		&& 0 === $GLOBALS['wpdb']->reads,
		'K 未勾啟用時儲存定期扣款型態不加入街口方式'
	);

	prepare_save( $original, true, true );
	YSEcommerce::$settings += [
		'ys_ec_jkopay_qr_valid_time' => '600',
		'ys_ec_jkopay_store_id' => 'fixture-store-id',
		'ys_ec_jkopay_api_key' => 'fixture-api-blob',
		'ys_ec_jkopay_secret_key' => 'fixture-secret-blob',
		'ys_ec_jkopay_test_mode' => '1',
		'ys_ec_jkopay_payment_type' => 'regular',
	];
	$_POST += [
		'ys_ec_jkopay_qr_valid_time' => '900',
		'ys_ec_jkopay_store_id' => 'fixture-store-id',
		'ys_ec_jkopay_test_mode' => '1',
		'ys_ec_jkopay_payment_type' => 'regular',
	];
	$expected = YSEcommerce::$settings;
	$expected['ys_ec_jkopay_qr_valid_time'] = '900';
	$check(
		save_jkopay_settings( true ) && $expected === YSEcommerce::$settings
		&& ! in_array( 'ys_ec_jkopay_enabled', YSEcommerce::$writes, true )
		&& 0 === list_writes() && 0 === $GLOBALS['wpdb']->reads,
		'L 舊核心維持勾選時只改 QR，保留既有設定與結帳清單'
	);

	require $registry;
	require $lifecycle;
	define( 'YS_CART_JKOPAY_DIR', $addon . '/' );
	define( 'YS_CART_JKOPAY_VERSION', 'fixture-addon' );
	define( 'YS_CART_JKOPAY_BASENAME', 'ys-cart-jkopay/ys-cart-jkopay.php' );
	require $addon . '/src/Plugin.php';

	$provider_key = YSProviderLifecycleState::provider_key( 'ys_jkopay' );
	$capability_key = YSProviderLifecycleState::capability_key( 'ys_jkopay', 'payment' );
	$methods_key = YSProviderLifecycleState::methods_key( 'payment' );
	$snapshot_key = 'ys_ec_jkopay_enabled_snapshot';
	$set_modern = static function (
		string $list,
		bool $provider_enabled,
		bool $checked,
		$enabled_snapshot,
		array $methods
	) use ( $provider_key, $capability_key, $methods_key, $snapshot_key ): void {
		prepare_save( $list, $checked, $provider_enabled );
		YSEcommerce::$settings += [
			$provider_key => $provider_enabled ? '1' : '0',
			$capability_key => '1',
			$methods_key => wp_json_encode( $methods ),
			'ys_ec_jkopay_qr_valid_time' => '600',
		];
		if ( null !== $enabled_snapshot ) {
			$_POST[ $snapshot_key ] = $enabled_snapshot;
		}
		$_POST['ys_ec_jkopay_qr_valid_time'] = '900';
	};

	$toggle_keys = [ 'ys_ec_jkopay_enabled', $provider_key, $capability_key, $methods_key, 'gateway_enabled_list' ];
	$unchanged_toggle = static function ( array $before ) use ( $toggle_keys ): bool {
		return [] === array_intersect( $toggle_keys, YSEcommerce::$writes )
			&& array_intersect_key( $before, array_flip( $toggle_keys ) ) === array_intersect_key( YSEcommerce::$settings, array_flip( $toggle_keys ) )
			&& 0 === $GLOBALS['wpdb']->reads
			&& [] === YSLogger::$warnings
			&& '900' === ( YSEcommerce::$settings['ys_ec_jkopay_qr_valid_time'] ?? null );
	};

	$methods = [
		'bank_transfer' => [ 'enabled' => true, 'order' => 20, 'fixture' => 'current' ],
		'ys_ec_jkopay' => [ 'enabled' => false, 'order' => 7, 'provider_id' => 'ys_jkopay', 'fixture' => 'keep' ],
	];
	$methods_on = $methods;
	$methods_on['ys_ec_jkopay']['enabled'] = true;

	$rendered = [];
	foreach ( [ '都開' => [ true, $methods_on ], '供應商關' => [ false, $methods_on ], '付款方式關' => [ true, $methods ] ] as $case_label => [ $provider_enabled, $case_methods ] ) {
		$set_modern( $original, $provider_enabled, $provider_enabled, '1', $case_methods );
		$render = YSJkopaySettings::get_settings_for_render();
		$rendered[ $case_label ] = [ $render['enabled'], $render['enabled_snapshot'] ?? null ];
	}
	$check(
		[ '都開' => [ '1', '1' ], '供應商關' => [ '0', '0' ], '付款方式關' => [ '0', '0' ] ] === $rendered,
		'M 供應商和付款方式都開著，設定頁才顯示啟用；表單原值與顯示一致'
	);

	foreach ( [
		'街口方法層已關閉' => $methods,
		'街口方法層開啟但已從清單隱藏' => $methods_on,
	] as $case_label => $case_methods ) {
		$set_modern( $original, true, true, '1', $case_methods );
		$before = YSEcommerce::$settings;
		$check(
			save_jkopay_settings( true ) && $unchanged_toggle( $before ),
			'N 只改 QR 時保留既有隱藏狀態，' . $case_label
		);
	}

	foreach ( [ false, true ] as $current_enabled ) {
		$checked_at_render = ! $current_enabled;
		$set_modern(
			$current_enabled ? $with_jkopay : $original,
			$current_enabled,
			$checked_at_render,
			$checked_at_render ? '1' : '0',
			$current_enabled ? $methods_on : $methods
		);
		$before = YSEcommerce::$settings;
		$check(
			save_jkopay_settings( $current_enabled ) && $unchanged_toggle( $before ),
			'O 表單沒動開關時保留其他頁剛設定的供應商與方法層狀態，' . ( $current_enabled ? '已開啟' : '已關閉' )
		);
	}

	$set_modern( $original, false, true, '0', $methods );
	$stale_methods = $methods;
	$stale_methods['bank_transfer']['fixture'] = 'stale';
	YSEcommerce::$cached_settings[ $methods_key ] = wp_json_encode( $stale_methods );
	$check(
		save_jkopay_settings( true )
		&& '1' === ( YSEcommerce::$settings[ $provider_key ] ?? null )
		&& wp_json_encode( $methods_on ) === YSEcommerce::$settings[ $methods_key ]
		&& 1 === count( array_keys( YSEcommerce::$writes, $methods_key, true ) )
		&& $with_jkopay === YSEcommerce::$settings['gateway_enabled_list']
		&& 1 === list_writes() && [] === YSLogger::$warnings,
		'P 明確由關轉開時使用最新方法層，保留其他列與排序並尾加街口'
	);

	$set_modern( $with_jkopay, true, false, '1', $methods_on );
	$check(
		save_jkopay_settings( false )
		&& '0' === ( YSEcommerce::$settings[ $provider_key ] ?? null )
		&& wp_json_encode( $methods_on ) === YSEcommerce::$settings[ $methods_key ]
		&& ! in_array( $methods_key, YSEcommerce::$writes, true )
		&& $with_jkopay === YSEcommerce::$settings['gateway_enabled_list']
		&& 0 === list_writes() && 0 === $GLOBALS['wpdb']->reads,
		'Q 明確由開轉關時只關供應商，方法層與結帳清單都保留'
	);

	$set_modern( $with_jkopay, false, true, '0', $methods );
	$check(
		save_jkopay_settings( true )
		&& '1' === ( YSEcommerce::$settings[ $provider_key ] ?? null )
		&& wp_json_encode( $methods_on ) === YSEcommerce::$settings[ $methods_key ]
		&& $with_jkopay === YSEcommerce::$settings['gateway_enabled_list']
		&& 0 === list_writes() && [] === YSLogger::$warnings,
		'R 明確開啟已在清單上的街口時不重複加入'
	);

	$methods_without_jkopay = $methods;
	unset( $methods_without_jkopay['ys_ec_jkopay'] );
	$set_modern( $original, false, true, '0', $methods_without_jkopay );
	unset( YSEcommerce::$settings[ $capability_key ] );
	$saved = save_jkopay_settings( true );
	$updated_methods = json_decode( YSEcommerce::$settings[ $methods_key ], true, 512, JSON_THROW_ON_ERROR );
	$updated_jkopay = $updated_methods['ys_ec_jkopay'] ?? [];
	unset( $updated_methods['ys_ec_jkopay'] );
	$check(
		$saved
		&& '1' === ( YSEcommerce::$settings[ $capability_key ] ?? null )
		&& 21 === ( $updated_jkopay['order'] ?? null )
		&& true === ( $updated_jkopay['enabled'] ?? null )
		&& 'ys_jkopay' === ( $updated_jkopay['provider_id'] ?? null )
		&& $methods_without_jkopay === $updated_methods
		&& $with_jkopay === YSEcommerce::$settings['gateway_enabled_list'],
		'S 明確首次啟用時初始化能力層及街口方法列'
	);

	foreach ( [ '缺漏' => null, '錯誤字串' => '2', '陣列' => [ '1' ], '非字串' => 1 ] as $case_label => $bad_snapshot ) {
		$set_modern( $original, true, true, $bad_snapshot, $methods );
		$before = YSEcommerce::$settings;
		$rejected = false;
		try {
			YSJkopaySettings::handle_save();
		} catch ( AllowlistSaveDenied $error ) {
			$rejected = 400 === $error->getCode();
		} catch ( AllowlistSaveRedirect $redirect ) {
			$rejected = false;
		}
		$check(
			$rejected && $before === YSEcommerce::$settings && [] === YSEcommerce::$writes
			&& 0 === $GLOBALS['wpdb']->reads && [] === YSLogger::$warnings,
			'T 表單原值' . $case_label . '時拒絕儲存'
		);
	}

	$set_modern( $original, true, true, null, $methods );
	$before = YSEcommerce::$settings;
	$message = '';
	$status = 0;
	$args = [];
	try {
		YSJkopaySettings::handle_save();
	} catch ( AllowlistSaveDenied $error ) {
		$message = $error->getMessage();
		$status = $error->getCode();
		$args = $error->args;
	} catch ( AllowlistSaveRedirect $redirect ) {
		$status = 302;
	}
	$check(
		400 === $status
		&& '表單已過期，這次的變更尚未儲存，請重新載入街口支付設定頁後再儲存。' === $message
		&& '/wp-admin/admin.php?page=ys-provider-jkopay' === ( $args['link_url'] ?? null )
		&& '返回街口支付設定頁' === ( $args['link_text'] ?? null )
		&& $before === YSEcommerce::$settings && [] === YSEcommerce::$writes
		&& 0 === $GLOBALS['wpdb']->reads && [] === YSLogger::$warnings,
		'U 缺快照時提示變更尚未儲存並提供返回街口支付設定頁的連結'
	);

	$settings_source = (string) file_get_contents( $addon . '/src/Gateway/Jkopay/YSJkopaySettings.php' );
	$check(
		str_contains( $settings_source, "'link_text' => esc_html__( '返回街口支付設定頁', 'ys-cart' )" ),
		'V 返回設定頁的連結文字在交給 wp_die 前已跳脫'
	);

	echo "RESULT PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
