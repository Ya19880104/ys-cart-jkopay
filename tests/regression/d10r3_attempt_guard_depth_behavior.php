<?php
/**
 * D10 R2 終審第 5.4 節沒抓到的三個突變（J19、J19B、J24）補正式測格：深度防禦各層要各自有格子。
 *
 *   X05（前一輪終審的反例，R2 終審附錄 A.4 搬進來）：別張訂單的 Core 派送 context 內呼叫街口的 process_payment()。
 *     甲：在訂單 300 的派送內付訂單 301 → 第一層（派送 context 的訂單 ID）就擋下：不進綁定、不送 Entry、兩張訂單都不綁號。
 *     乙：context 的訂單 ID 寫成 301、operation key 卻是訂單 300 那一次嘗試的 → 第二層（綁定核 operation key 是否
 *         由這張訂單的嘗試導出）擋下：不送 Entry、不綁號，error log 記 stale_attempt。
 *   HIST2：街口付款方式關掉之後，之前用街口的訂單改用別家重付，仍要把上一輪的街口號碼交給 Core 歸檔
 *     （src/Plugin.php 的重付歸檔 filter 不看啟用開關）。
 *
 * 用法：
 *   php -n -d sys_temp_dir=G:/tmp tests/regression/d10r3_attempt_guard_depth_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束：Core 不在本 repo 內。
 * 輸出只印固定文字，不印號碼或亂數。
 */

declare( strict_types = 1 );

use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway;
use YangSheep\YSCartJkopay\Plugin;

$g3_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$g3_options = is_array( $g3_options ) ? $g3_options : [];
$GLOBALS['d10_core_root']   = is_string( $g3_options['core-root'] ?? null ) ? $g3_options['core-root'] : '';
$GLOBALS['d10_plugin_root'] = is_string( $g3_options['plugin-root'] ?? null ) ? $g3_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
	echo "SKIP d10r3_attempt_guard_depth_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}

require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

$g3_pass = 0;
$g3_fail = 0;

function g3_check( string $label, bool $ok ): void {
	global $g3_pass, $g3_fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$g3_pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$g3_fail++;
}

/** 每格從乾淨狀態開始，並照外掛真實的載入路徑註冊 hook。 */
function g3_cell( string $name, callable $body ): void {
	echo "## {$name}\n";
	D10::reset();
	if ( class_exists( Plugin::class ) ) {
		Plugin::instance()->init();
	}
	try {
		$body();
	} catch ( \Throwable $error ) {
		g3_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
	}
}

function g3_bound( int $order_id ): bool {
	return array_key_exists( 'ys_jkopay_platform_order_id', D10::detail( $order_id ) );
}

/** @return list<array<string,mixed>> 街口閘道（jkopay 通道）的 error log。 */
function g3_gateway_errors( string $needle ): array {
	return array_values( array_filter(
		D10::$logs,
		static fn( array $l ): bool => 'error' === $l['level'] && 'jkopay' === $l['channel'] && str_contains( (string) $l['message'], $needle )
	) );
}

// =============================================================================
// X05：別張訂單的派送 context 內付款（J19、J19B）
// =============================================================================
g3_cell( 'X05 別張訂單的派送 context', static function (): void {
	// 甲：訂單 300 的派送 context 內，付訂單 301（301 自己也有一次街口嘗試）。
	D10::seed( 300 );
	D10::seed( 301 );
	$a       = d10_checkout( 300 );
	$b       = d10_checkout( 301 );
	$gateway = new YSJkopayGateway();
	$result  = YSPaymentDispatch::with_context( $a['token'], 300, $a['operation_key'], static fn(): array => $gateway->process_payment( 301 ) );
	g3_check( 'X05 甲 前提：兩張訂單的派送都開成功、operation key 不同', true === $a['ok'] && true === $b['ok'] && $a['operation_key'] !== $b['operation_key'] );
	g3_check( 'X05 甲 在訂單 300 的派送內付訂單 301：第一層（派送 context 的訂單 ID）就擋下，回「無法確認這次付款嘗試」，沒有進綁定',
		is_array( $result ) && false === ( $result['success'] ?? null )
		&& '街口支付無法確認這次付款嘗試，未建立交易，請重新整理後再試。' === ( $result['message'] ?? null )
		&& 1 === count( g3_gateway_errors( '缺少 Core 付款嘗試身分' ) ) && [] === g3_gateway_errors( '付款嘗試綁定失敗' ) );
	g3_check( 'X05 甲 沒有送 Entry、兩張訂單都沒有綁號',
		0 === count( D10::calls( '/platform/entry' ) ) && ! g3_bound( 301 ) && ! g3_bound( 300 ) );

	// 乙：context 的訂單 ID 寫成 301，但 operation key 是訂單 300 那一次嘗試的（身分對不上）。
	D10::reset();
	Plugin::instance()->init();
	D10::seed( 300 );
	D10::seed( 301 );
	$a       = d10_checkout( 300 );
	$b       = d10_checkout( 301 );
	$gateway = new YSJkopayGateway();
	$result  = YSPaymentDispatch::with_context( $b['token'], 301, $a['operation_key'], static fn(): array => $gateway->process_payment( 301 ) );
	$bind    = g3_gateway_errors( '付款嘗試綁定失敗' );
	g3_check( 'X05 乙 context 的 operation key 不是訂單 301 這次嘗試導出的：第二層（綁定）擋下，記 stale_attempt',
		is_array( $result ) && true !== ( $result['success'] ?? null )
		&& 1 === count( $bind ) && 'stale_attempt' === ( $bind[0]['context']['decision'] ?? null ) );
	g3_check( 'X05 乙 沒有送 Entry、訂單 301 沒有綁號、閘道欄沒有被寫',
		0 === count( D10::calls( '/platform/entry' ) ) && ! g3_bound( 301 ) && null === D10::$rows[301]['gateway_id'] );
} );

// =============================================================================
// HIST2：街口關掉之後重付，上一輪街口號碼仍交給 Core 歸檔（J24）
// =============================================================================
g3_cell( 'HIST2 街口停用後的重付歸檔', static function (): void {
	// 街口還開著時，訂單 310 用街口送出第一次嘗試。
	D10::seed( 310 );
	d10_pay( 310, d10_checkout( 310 ) );
	$n = (string) ( D10::detail( 310 )['ys_jkopay_platform_order_id'] ?? '' );

	// 之後店家把街口付款方式關掉：下一個請求照外掛真實的載入路徑重新註冊 hook。
	D10::$settings['ys_ec_jkopay_enabled'] = '0';
	D10::$filters                          = [];
	Plugin::instance()->init();
	$enabled = ( new \ReflectionMethod( Plugin::class, 'is_payment_enabled' ) )->invoke( Plugin::instance() );
	$keys    = apply_filters( 'ys_ec_repay_attempt_history_keys', [], 'ys_ec_jkopay', 'ys_ec_payuni_credit', 310 );
	g3_check( 'HIST2 前提：外掛自己的啟用判斷確實是「關閉」', false === $enabled );
	g3_check( 'HIST2 街口付款方式關閉時，重付歸檔 filter 仍註冊：上一次是街口就交出號碼、operation key、金額',
		'' !== $n && is_array( $keys ) && in_array( 'ys_jkopay_platform_order_id', $keys, true )
		&& in_array( 'ys_jkopay_operation_key', $keys, true ) && in_array( 'ys_jkopay_amount', $keys, true ) );

	// 逾時後顧客改用別家重付：Core 歸檔上一輪嘗試的鍵（含外掛貢獻的鍵）。
	d10_expire( 310 );
	$p = d10_begin( 310, 'ys_ec_payuni_credit', d10_history_keys( 'ys_ec_jkopay', 'ys_ec_payuni_credit', 310 ), 'timeout', 'pending',
		[ 'payment_method' => 'ys_ec_payuni_credit', 'gateway_id' => 'ys_ec_payuni_credit', 'gateway_trade_no' => '' ] );
	$detail  = D10::detail( 310 );
	$history = $detail[ YSPaymentAttempt::HISTORY_KEY ] ?? [];
	$last    = is_array( $history ) && [] !== $history ? $history[ count( $history ) - 1 ] : [];
	g3_check( 'HIST2 停用後改用別家重付：上一輪街口號碼從根層移進 Core 嘗試歷史',
		true === $p['ok'] && ! array_key_exists( 'ys_jkopay_platform_order_id', $detail )
		&& $n === ( $last['fields']['ys_jkopay_platform_order_id'] ?? null ) );

	// 舊號的付款成功通知：判成舊嘗試（號碼若沒歸檔會變成歸屬不明、不入帳）。
	// 合併整合（晚到成功照流程）：訂單還沒付款，舊嘗試的款交 Core 入帳，付款方式改回街口、交易序號欄寫這筆。
	$r = d10_callback( d10_tx( $n, 0, 'TH310', '500' ) );
	g3_check( 'HIST2 停用後舊街口號碼的付款成功：200、判舊嘗試入帳一次、不記帳、付款方式改回街口、交易序號欄寫這筆',
		200 === $r->get_status() && [] === D10::ledger( 310 ) && 1 === D10::paid_transitions( 310 )
		&& 'TH310' === (string) D10::$rows[310]['gateway_trade_no'] && D10::GATEWAY_ID === D10::$rows[310]['gateway_id']
		&& 'processing' === D10::status( 310 )
		&& 0 === D10::events_for( 310, 'jkopay_paid_not_settled' ) );
} );

echo "\nREGRESSION d10r3_attempt_guard_depth_behavior PASS={$g3_pass} FAIL={$g3_fail}\n";
exit( $g3_fail > 0 ? 1 : 0 );
