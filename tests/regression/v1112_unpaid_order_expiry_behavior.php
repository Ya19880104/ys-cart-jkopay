<?php
/**
 * 1.1.12：顧客在街口沒有付成，付款期限到了訂單要關得掉，不能一直停在待付款。
 *
 * 關單由 YS CART 做：對帳器說付款失敗，YS CART 核對付款編號、街口交易序號、金額都和訂單相同才收下；不收的訂單不會關。
 * 這裡跑外掛真碼（建立付款、查詢、對帳器）加 YS CART 真的核對（YSCheckoutCompensationService::build_terminal_failure_claim()）。
 * 訂單表與街口 HTTP 是替身，見 tests/Support/d10-attempt-binding-fixture.php。
 *
 *   A  金額、編號都對得上：YS CART 收下，目標是「取消」（回「失敗」的話，顧客一回到本站訂單就關了，不能重新付款）。
 *   B  YS CART 核對不會過的：改回「沒有付款」，由 YS CART 照等候次數關單。
 *   C  不能確定沒有付成的：照舊只等，不說「沒有付款」。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=mbstring
 *       tests/regression/v1112_unpaid_order_expiry_behavior.php --core-root=<YS CART 根目錄> [--plugin-root=<外掛根目錄>]
 * 沒給 --core-root 時印 SKIP 並以 0 結束。
 */

declare( strict_types=1 );

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Checkout\YSCheckoutCompensationService as Compensation;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult as Result;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler as Reconciler;

$ue_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$ue_options = is_array( $ue_options ) ? $ue_options : [];
$GLOBALS['d10_core_root']   = is_string( $ue_options['core-root'] ?? null ) ? rtrim( str_replace( '\\', '/', $ue_options['core-root'] ), '/' ) : '';
$GLOBALS['d10_plugin_root'] = is_string( $ue_options['plugin-root'] ?? null ) ? $ue_options['plugin-root'] : dirname( __DIR__, 2 );
if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Checkout/YSCheckoutCompensationService.php' ) ) {
	echo "SKIP v1112_unpaid_order_expiry_behavior: 需要 --core-root=<YS CART 根目錄>\n";
	exit( 0 );
}
function __( string $text, string $domain = 'default' ): string { return $text; }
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

/** 顧客選街口、到付款頁：新版的付款編號，或升級前送出、還沒有結果的舊格式。 */
$leave = static function ( int $id, array $row = [] ): void {
	D10::seed( $id, $row );
	$dispatch = d10_checkout( $id );
	$paid     = d10_pay( $id, $dispatch );
	if ( empty( $paid['result']['success'] ) || ! Dispatch::claim_payable_handoff( $id, $dispatch['token'], $dispatch['operation_key'] ) ) {
		throw new RuntimeException( 'payment page was not handed over: ' . json_encode( $paid, JSON_UNESCAPED_UNICODE ) );
	}
};
/**
 * 向街口查這張單，把答案交給 YS CART 核對。
 *
 * @return array{0:string,1:mixed,2:?string} 對帳器的答案、觀察值、YS CART 收下的目標狀態（不收是 null）
 */
$ask = static function ( int $id, mixed $price = '500', string $trade = 'TX1', int $status = 100 ): array {
	d10_inquiry( [ d10_tx( D10::detail( $id )['ys_jkopay_platform_order_id'], $status, $trade, $price ) ] );
	YSOrder::forget( $id );
	$before = D10::$rows[ $id ];
	$order  = YSOrder::find( $id );
	$result = ( new Reconciler() )->reconcile( $order );
	$claim  = ( new ReflectionMethod( Compensation::class, 'build_terminal_failure_claim' ) )->invoke( null, $order, $result );
	if ( $before !== D10::$rows[ $id ] ) {
		throw new RuntimeException( 'the reconciler changed the order itself' );
	}
	return [ $result->get_action(), method_exists( $result, 'get_observation' ) ? $result->get_observation() : [], $claim['target_status'] ?? null ];
};
$accepted = [ 'failed', 'cancelled' ];
$unpaid   = [ 'hold', method_exists( Result::class, 'with_observation' ) ? [ 'return_state' => 'unpaid', 'kind' => 'unpaid' ] : [], null ];
$waiting  = [ 'hold', [], null ];

// ── A：對得上，YS CART 收下 ─────────────────────────────────────────────────────────────────────────────────────
foreach ( [
	'街口有給交易序號'       => [ '500', 'TX1' ],
	'街口沒有給交易序號'     => [ '500', '' ],
	'街口的金額是數字'       => [ 500, 'TX1' ],
	'街口的金額帶 .00'       => [ '500.00', 'TX1' ],
] as $label => [ $price, $trade ] ) {
	$leave( $id = ( $id ?? 100 ) + 1 );
	$got = $ask( $id, $price, $trade );
	$check( $accepted === [ $got[0], $got[2] ], "A 付款失敗、{$label}：YS CART 收下，期限到了可以關單，期限內可以重新付款", $got );
}
$leave( 110, [ 'gateway_trade_no' => 'TX1' ] );
$got = $ask( 110 );
$check( $accepted === [ $got[0], $got[2] ], 'A 訂單上已經記下同一個街口交易序號：照樣收下', $got );
$leave( 111 );
D10::set_detail( 111, [ '_ys_jkopay_trade_no' => 'TX1' ] + D10::detail( 111 ) );
$got = $ask( 111 );
$check( $accepted === [ $got[0], $got[2] ], 'A 這次付款記過街口交易序號、街口回同一個：照樣收下', $got );

// ── B：核對不會過的，改回「沒有付款」 ───────────────────────────────────────────────────────────────────────────
$leave( 201, [ 'total' => '500.40' ] );
$got = $ask( 201 );
$check( $unpaid === $got, 'B1 訂單金額有小數、街口只收整數元：回沒有付款，不會卡住', $got );
$leave( 202 );
$got = $ask( 202, null );
$check( $unpaid === $got, 'B2 街口沒有回金額：回沒有付款', $got );
$leave( 203 );
$got = $ask( 203, '400' );
$check( $unpaid === $got, 'B3 街口回的金額和訂單不同：回沒有付款', $got );
$leave( 204 );
D10::$rows[204]['gateway_trade_no'] = 'OTHER';
$got = $ask( 204 );
$check( $unpaid === $got, 'B4 訂單上留著別的交易編號：回沒有付款', $got );
$got = $ask( 204, '500', '' );
$check( $unpaid === $got, 'B5 訂單上留著別的交易編號、街口沒有給交易序號：回沒有付款', $got );
foreach ( [ 'trade_no', 'gateway_trade_no' ] as $offset => $key ) {
	$leave( 205 + $offset );
	D10::set_detail( 205 + $offset, [ $key => 'OTHER' ] + D10::detail( 205 + $offset ) );
	$got = $ask( 205 + $offset );
	$check( $unpaid === $got, "B6 付款明細的 {$key} 是別的交易編號：回沒有付款", $got );
}
d10_seed_legacy_inflight( 207 );
$got = $ask( 207 );
$check( $unpaid === $got, 'B7 升級前送出的舊格式付款（付款明細沒有 mer_trade_no）：回沒有付款', $got );

// ── C：不能確定沒有付成的，照舊只等 ─────────────────────────────────────────────────────────────────────────────
$leave( 301 );
D10::set_detail( 301, [ '_ys_jkopay_trade_no' => 'TX-RECORDED' ] + D10::detail( 301 ) );
$got = $ask( 301 );
$check( $waiting === $got, 'C1 這次付款已經記過另一筆交易序號：這筆失敗不是它的，照舊只等', $got );
$got = $ask( 301, '500', '' );
$check( $waiting === $got, 'C1 這次付款已經記過交易序號、街口回付款失敗卻沒有給序號：看不出是不是同一筆，先不關單，之後再查', $got );
foreach ( [ 101 => '還沒付款', 102 => '編號不存在' ] as $status => $label ) {
	$leave( 201 + $status );
	$got = $ask( 201 + $status, '500', '', $status );
	$check( $waiting === $got, "C2 街口回 {$status}（{$label}）：照舊只等", $got );
}

echo "SUMMARY pass={$pass} fail={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
