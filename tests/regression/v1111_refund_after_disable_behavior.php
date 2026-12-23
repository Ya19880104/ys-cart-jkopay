<?php
/**
 * 1.1.11：關掉街口（供應商、付款能力或付款方式）之後，先前已付款的街口訂單仍要能線上退款；結帳與重新付款照樣選不到。
 * 「只用來處理先前訂單的退款」只在供應商（或付款能力）關著時寫；只在「金流設置」關掉那一列的，照一般說明。
 *
 * 跑外掛真碼（Plugin::register_gateway()、街口閘道）加 YS CART 真的 YSGatewayRegistry（可選清單、退款能力）與
 * YSProviderLifecycleState（三層開關）。設定、訂單表、街口 HTTP 是替身，見 tests/Support/d10-attempt-binding-fixture.php；
 * 商品與國家限制規則固定放行。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=mbstring
 *       tests/regression/v1111_refund_after_disable_behavior.php --core-root=<YS CART 根目錄> [--plugin-root=<外掛根目錄>]
 * 沒給 --core-root 時印 SKIP 並以 0 結束。
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce\Handlers {
	/** 商品、國家、分類限制不在本測具範圍：一律放行，選不選得到只看開關與閘道自己。 */
	final class YSRestrictionEngine {
		public static function is_available( mixed ...$unused ): bool { return true; }
	}
}

namespace {
	use YangSheep\Ecommerce\Gateways\YSGatewayRegistry as Registry;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\YSCartJkopay\Plugin;

	$rd_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
	$rd_options = is_array( $rd_options ) ? $rd_options : [];
	$GLOBALS['d10_core_root']   = is_string( $rd_options['core-root'] ?? null ) ? rtrim( str_replace( '\\', '/', $rd_options['core-root'] ), '/' ) : '';
	$GLOBALS['d10_plugin_root'] = is_string( $rd_options['plugin-root'] ?? null ) ? rtrim( str_replace( '\\', '/', $rd_options['plugin-root'] ), '/' ) : dirname( __DIR__, 2 );
	if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Gateways/YSGatewayRegistry.php' ) ) {
		echo "SKIP v1111_refund_after_disable_behavior: 需要 --core-root=<YS CART 根目錄>\n";
		exit( 0 );
	}

	define( 'YS_CART_JKOPAY_DIR', $GLOBALS['d10_plugin_root'] . '/' );
	define( 'YS_CART_JKOPAY_VERSION', 'fixture' );
	define( 'YS_CART_JKOPAY_BASENAME', 'ys-cart-jkopay/ys-cart-jkopay.php' );
	define( 'MINUTE_IN_SECONDS', 60 );
	function __( string $text, string $domain = 'default' ): string { return $text; }
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function sanitize_key( mixed $key ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	function sanitize_text_field( mixed $text ): string { return trim( strip_tags( (string) $text ) ); }
	require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';
	if ( is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentMerchantTradeNo.php' ) ) {
		require_once $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentMerchantTradeNo.php';
	}

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' ' . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) ) . "\n";
	};

	/** 照三層開關與憑證重新開一個請求：外掛掛好接點，YS CART 的註冊表是空的。 */
	$request = static function ( array $settings ): void {
		D10::$filters  = [];
		D10::$settings = array_merge( D10::$settings, $settings );
		foreach ( [ 'gateways' => [], 'third_party_loaded' => false ] as $name => $value ) {
			( new ReflectionProperty( Registry::class, $name ) )->setValue( null, $value );
		}
		Plugin::instance()->init();
	};
	/** 供應商、付款能力、付款方式三個開關的設定值。 */
	$switches = static fn ( bool $provider, bool $capability, bool $method ): array => [
		'ys_provider_ys_jkopay_enabled'           => $provider ? '1' : '0',
		'ys_capability_ys_jkopay_payment_enabled' => $capability ? '1' : '0',
		'ys_methods_payment_state'                => (string) json_encode( [ 'ys_ec_jkopay' => [ 'enabled' => $method, 'provider_id' => 'ys_jkopay' ] ] ),
	];
	$no_keys = [ 'ys_ec_jkopay_store_id' => '', 'ys_ec_jkopay_api_key' => '', 'ys_ec_jkopay_secret_key' => '' ];
	/** 這個請求裡 YS CART 看到的：登記了沒、退款能力、結帳與重新付款列不列、金流設置那一列的說明。 */
	$seen = static function (): array {
		$gateway = Registry::get( D10::GATEWAY_ID );
		$order   = [ 'total' => 500.0, 'order_total' => 500.0, 'currency' => 'TWD' ];
		return [
			'registered' => null !== $gateway,
			'refund'     => Registry::refund_capability( D10::GATEWAY_ID ),
			'listed'     => array_key_exists( D10::GATEWAY_ID, Registry::get_available( $order ) ) || array_key_exists( D10::GATEWAY_ID, Registry::get_available( $order, true ) ),
			'text'       => null !== $gateway ? $gateway->get_description() : '',
		];
	};
	$normal  = '使用街口支付 APP 掃碼或網頁付款。';
	$refunds = '這個付款方式已關閉，只用來處理先前訂單的退款。';

	$request( $switches( true, true, true ) );
	$open = $seen();
	$check( [ 'registered' => true, 'refund' => 'auto', 'listed' => true, 'text' => $normal ] === $open, 'R1 開著時照舊：結帳列得出來、可以線上退款', $open );

	foreach ( [
		'R2 只關付款方式' => [ $switches( true, true, false ), $normal ],
		'R3 關供應商'     => [ $switches( false, true, true ), $refunds ],
		'R4 關付款能力'   => [ $switches( true, false, true ), $refunds ],
	] as $label => [ $settings, $text ] ) {
		$request( $settings );
		$now = $seen();
		$check( [ 'registered' => true, 'refund' => 'auto', 'listed' => false, 'text' => $text ] === $now, $label . '：結帳與重新付款不列，先前的訂單照樣可以線上退款，說明寫清楚', $now );
	}

	$request( $switches( false, false, false ) + $no_keys );
	$gone = $seen();
	$check( [ 'registered' => false, 'refund' => 'missing', 'listed' => false, 'text' => '' ] === $gone, 'R5 關掉而且沒有金鑰：退不了款，不登記', $gone );
	$request( $switches( true, true, true ) + $no_keys );
	$bare = $seen();
	$check( true === $bare['registered'] && false === $bare['listed'], 'R6 開著但沒有金鑰：照舊登記、結帳不列', $bare );

	// 真的退一筆：顧客用街口付款入帳之後，店家關掉街口，再從訂單退款。
	D10::reset();
	$request( $switches( true, true, true ) );
	D10::seed( 801, [ 'paid_at' => null, 'refunded_amount' => '0.00' ] );
	$paid = d10_pay( 801, d10_checkout( 801 ) );
	$sent = D10::calls( '/platform/entry' );
	$code = d10_callback( d10_tx( (string) ( $sent[0]['payload']['platform_order_id'] ?? '' ), 0, 'TX801' ) )->get_status();
	$request( $switches( false, false, false ) );
	YSOrder::forget( 801 );
	$order   = YSOrder::find( 801 );
	$gateway = Registry::get( Registry::resolve_order_gateway_id( $order ) );
	$refund  = null !== $gateway ? $gateway->process_refund( 801, 200.0, '測試退款', [ 'refund_request_id' => 'fixture-refund-1' ] ) : null;
	$calls   = D10::calls( '/platform/refund' );
	$check( ! empty( $paid['result']['success'] ) && 200 === $code && 'processing' === D10::status( 801 ) && 'auto' === Registry::refund_capability_for_order( $order ), 'R7 關掉之後，先前已付款的街口訂單仍判成可以線上退款', [ $paid, $code, D10::status( 801 ) ] );
	$check( true === ( $refund['success'] ?? null ) && 1 === count( $calls ) && ( $sent[0]['payload']['platform_order_id'] ?? '' ) === ( $calls[0]['payload']['platform_order_id'] ?? null ) && 200 === (int) ( $calls[0]['payload']['refund_amount'] ?? 0 ),
		'R8 關掉之後真的送得出街口退款，只送一次', [ $refund, $calls ] );

	echo "SUMMARY pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
