<?php
/**
 * ADD2（主控 12-07）：讀不到商店進位設定時的小數金額。
 *
 * 舊 Core 若沒有 YSPriceHelper（拿不到 price_rounding），外掛的進位函式照核心自己的預設「無條件捨去」取整，不擋單：
 *   - 取捨：核心讀不到或設定值無效時也是無條件捨去，照它算出來的金額與核心其他地方一致；代價是商店少收不到 1 元。
 *     不改用四捨五入或無條件進位，免得向顧客多收；也不擋單（不卡收單）。
 *   - 送出、扣款前確認、退款金額與已退金額都用這個預設；付款明細記 ys_jkopay_rounding＝core_default_floor。
 *   - 街口實收照原值交 Core；Core 3.0.2.x 拒收小數訂單的實收，外掛記遲到帳本（rounded_amount_rejected）。
 *
 * 用法：
 *   php -n -d sys_temp_dir=G:/tmp tests/regression/d10r5_rounding_fallback_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束。輸出只印固定文字，讓 stdout SHA256 可以跨樹比對。
 */

declare( strict_types = 1 );

use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway;
use YangSheep\YSCartJkopay\Plugin;

$r5_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$r5_options = is_array( $r5_options ) ? $r5_options : [];
$GLOBALS['d10_core_root']   = is_string( $r5_options['core-root'] ?? null ) ? $r5_options['core-root'] : '';
$GLOBALS['d10_plugin_root'] = is_string( $r5_options['plugin-root'] ?? null ) ? $r5_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
	echo "SKIP d10r5_rounding_fallback_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}
// Core 3.0.4 起有取整收款核對，它自己會載入 YSPriceHelper：「讀不到進位設定」的舊 Core 情境不成立。
if ( is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSRoundedPaidAmount.php' ) ) {
	echo "SKIP d10r5_rounding_fallback_behavior: 這棵 Core 有取整收款核對（3.0.4 起），本身就有 YSPriceHelper，「讀不到進位設定」不適用\n";
	exit( 0 );
}

// 夾具不定義 YSPriceHelper：模擬讀不到進位設定的舊 Core。
$GLOBALS['d10_no_price_helper'] = true;
require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

$r5_pass = 0;
$r5_fail = 0;

function r5_check( string $label, bool $ok ): void {
	global $r5_pass, $r5_fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$r5_pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$r5_fail++;
}

function r5_cell( string $name, callable $body ): void {
	echo "## {$name}\n";
	D10::reset();
	if ( class_exists( Plugin::class ) ) {
		Plugin::instance()->init();
	}
	try {
		$body();
	} catch ( \Throwable $error ) {
		r5_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
	}
}

/** @return array<string,mixed> 最後一次送出的 Entry。 */
function r5_last_entry(): array {
	$calls = D10::calls( '/platform/entry' );
	return [] === $calls ? [] : (array) ( $calls[ count( $calls ) - 1 ]['payload'] ?? [] );
}

/** @return list<array<string,mixed>> 送到街口退款端點的請求。 */
function r5_refunds(): array {
	return array_values( array_map( static fn( array $c ): array => (array) ( $c['payload'] ?? [] ), D10::calls( '/platform/refund' ) ) );
}

r5_cell( 'R5-FALLBACK 讀不到進位設定（舊 Core 沒有 YSPriceHelper）', static function (): void {
	// 就算站上存了 ceil，讀不到就是讀不到：照核心預設無條件捨去。
	D10::$settings['price_rounding'] = 'ceil';
	r5_check( 'R5-FALLBACK 前提：這個行程沒有 YSPriceHelper', ! class_exists( '\\YangSheep\\Ecommerce\\Utils\\YSPriceHelper', false ) );

	$sent = [];
	foreach ( [ 180 => [ '500.50', 500 ], 181 => [ '1.99', 1 ], 182 => [ '500.00', 500 ] ] as $order_id => [ $total, $expected ] ) {
		D10::seed( $order_id, [ 'total' => $total ] );
		$res    = d10_pay( $order_id, d10_checkout( $order_id ) );
		$entry  = r5_last_entry();
		$detail = D10::detail( $order_id );
		$sent[ $order_id ] = (string) ( $entry['platform_order_id'] ?? '' );
		$fraction = '500.00' !== $total;
		r5_check( "R5-FALLBACK 訂單金額 {$total}：無條件捨去送出 {$expected} 元、不擋單"
			. ( $fraction ? '，付款明細記 core_default_floor' : '，整數金額不記進位設定' ),
			true === ( $res['result']['success'] ?? null ) && YSPaymentDispatch::STATE_SUBMITTED === $res['state']
			&& $expected === ( $entry['final_price'] ?? null ) && $expected === ( $detail['ys_jkopay_amount'] ?? null )
			&& ( $fraction ? 'core_default_floor' === ( $detail['ys_jkopay_rounding'] ?? null ) : ! array_key_exists( 'ys_jkopay_rounding', $detail ) ) );
	}

	$confirm = YSJkopayCallbackController::handle_confirm( new WP_REST_Request( (string) json_encode( [ 'platform_order_id' => $sent[181] ] ) ) );
	r5_check( 'R5-FALLBACK 扣款前確認：訂單 1.99 送出的 1 元等於無條件捨去的結果，回 {"valid":true}',
		200 === $confirm->get_status() && [ 'valid' => true ] === $confirm->get_data() );

	$reply = d10_callback( d10_tx( $sent[180], 0, 'TF180', '500' ) );
	r5_check( 'R5-FALLBACK 付款成功通知 500 元（訂單 500.50）：街口實收照原值交 Core，Core 3.0.2.x 拒收 → 回 200、不入帳，記遲到帳本（rounded_amount_rejected）',
		200 === $reply->get_status() && 'pending' === D10::status( 180 ) && 0 === D10::paid_transitions( 180 )
		&& 1 === count( D10::ledger( 180 ) ) && 'rounded_amount_rejected' === ( D10::ledger( 180 )[0]['reason'] ?? null )
		&& '500' === ( D10::ledger( 180 )[0]['final_price'] ?? null ) );

	// 退款：已由街口收款入帳的小數訂單（直接建列）。上限＝實收減已退；退款與已退金額照核心預設無條件捨去。
	$number = 'YSJ183A0123456789ABCDEF';
	D10::seed( 183, [
		'status'          => 'processing',
		'total'           => '500.50',
		'gateway_id'      => D10::GATEWAY_ID,
		'refunded_amount' => '0.00',
		'payment_detail'  => (string) json_encode( [
			'ys_jkopay_platform_order_id'      => $number,
			'mer_trade_no'                     => $number,
			'ys_jkopay_paid_platform_order_id' => $number,
			'ys_jkopay_amount'                 => 500,
			'paid_amount'                      => 500.0,
		], JSON_PRESERVE_ZERO_FRACTION ),
	] );
	$gateway = new YSJkopayGateway();
	$refund  = $gateway->process_refund( 183, 501.0, '多退', [ 'refund_request_id' => 'r5-over' ] );
	r5_check( 'R5-FALLBACK 退款 501 元超過街口實收 500 元：送出前拒絕，不送街口',
		false === ( $refund['success'] ?? null ) && 'rejected_terminal' === ( $refund['outcome'] ?? null )
		&& '退款金額（$501）超過街口實收可退金額（$500；實收 $500，已退 $0）。' === ( $refund['message'] ?? null ) && [] === r5_refunds() );
	$refund = $gateway->process_refund( 183, 100.5, '部分退款', [ 'refund_request_id' => 'r5-part' ] );
	r5_check( 'R5-FALLBACK 退款 100.5 元：照核心預設無條件捨去送出 100 元',
		true === ( $refund['success'] ?? null ) && 1 === count( r5_refunds() ) && 100 === ( r5_refunds()[0]['refund_amount'] ?? null ) );
	D10::$rows[183]['refunded_amount'] = '100.50';
	\YangSheep\Ecommerce\Models\YSOrder::forget( 183 );
	$refund = $gateway->process_refund( 183, 401.0, '再退', [ 'refund_request_id' => 'r5-more' ] );
	r5_check( 'R5-FALLBACK 已退 100.50 元（無條件捨去成 100）再退 401 元：超過可退 400 元，送出前拒絕',
		false === ( $refund['success'] ?? null ) && 'rejected_terminal' === ( $refund['outcome'] ?? null )
		&& '退款金額（$401）超過街口實收可退金額（$400；實收 $500，已退 $100）。' === ( $refund['message'] ?? null ) && 1 === count( r5_refunds() ) );
} );

echo "\nREGRESSION d10r5_rounding_fallback_behavior PASS={$r5_pass} FAIL={$r5_fail}\n";
exit( $r5_fail > 0 ? 1 : 0 );
