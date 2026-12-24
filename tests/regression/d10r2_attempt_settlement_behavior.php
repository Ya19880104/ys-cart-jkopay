<?php
/**
 * 補格：付款成功通知「回 200 只能是已入帳／冪等或帳本已寫入」、帳本與入帳寫失敗要回非 200、
 * 綁定與歸屬的邊界、上限、對帳器。
 *
 * 用法：
 *   php -n -d sys_temp_dir=<暫存目錄> tests/regression/d10r2_attempt_settlement_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束：Core 不在本 repo 內。
 *
 * 格子編號沿用反例清單（X06、X09～X13、X15、X20、X21，另加選配格 X22），
 * 期望照修正後的規則寫死：重送一律 HTTP 500（1.1.10 的碼）。輸出只印固定文字，不印號碼或亂數，
 * 讓 stdout SHA256 可以跨樹比對。
 */

declare( strict_types = 1 );

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler;
use YangSheep\YSCartJkopay\Plugin;

$r2_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$r2_options = is_array( $r2_options ) ? $r2_options : [];
$GLOBALS['d10_core_root']   = is_string( $r2_options['core-root'] ?? null ) ? $r2_options['core-root'] : '';
$GLOBALS['d10_plugin_root'] = is_string( $r2_options['plugin-root'] ?? null ) ? $r2_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
	echo "SKIP d10r2_attempt_settlement_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}

require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

$r2_pass = 0;
$r2_fail = 0;

function r2_check( string $label, bool $ok ): void {
	global $r2_pass, $r2_fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$r2_pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$r2_fail++;
}

/** 每格從乾淨狀態開始，並照外掛真實的載入路徑註冊 hook。 */
function r2_cell( string $name, callable $body ): void {
	echo "## {$name}\n";
	D10::reset();
	if ( class_exists( Plugin::class ) ) {
		Plugin::instance()->init();
	}
	try {
		$body();
	} catch ( \Throwable $error ) {
		r2_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
	}
}

function r2_last_sent(): string {
	$calls = D10::calls( '/platform/entry' );
	return [] === $calls ? '' : (string) ( $calls[ count( $calls ) - 1 ]['payload']['platform_order_id'] ?? '' );
}

function r2_action( WP_REST_Response $response ): string {
	$data = $response->get_data();
	return is_array( $data ) ? (string) ( $data['action'] ?? '' ) : '';
}

/** @return list<string> 這張訂單觸發 ys_jkopay_payment_status_changed 時帶的 action。 */
function r2_hook_actions( int $order_id ): array {
	$out = [];
	foreach ( D10::$fired as $fired ) {
		if ( 'ys_jkopay_payment_status_changed' === $fired['hook'] && $order_id === ( $fired['args'][0] ?? null ) ) {
			$out[] = (string) ( $fired['args'][3] ?? '' );
		}
	}
	return $out;
}

function r2_notices( string $transaction ): int {
	return count( array_filter( D10::$notices, static fn( array $n ): bool => $transaction === $n['transaction'] ) );
}

/** 建單、第一次嘗試送出；回 [號碼, 派送]。 */
function r2_first( int $order_id, array $over = [] ): array {
	D10::seed( $order_id, $over );
	$dispatch = d10_checkout( $order_id );
	d10_pay( $order_id, $dispatch );
	return [ r2_last_sent(), $dispatch ];
}

/** 逾時後重付街口並送出；回 [號碼, 派送]。 */
function r2_again( int $order_id ): array {
	d10_expire( $order_id );
	$dispatch = d10_repay( $order_id );
	d10_pay( $order_id, $dispatch );
	return [ r2_last_sent(), $dispatch ];
}

/** Core 的入帳讀取（status、payment_detail、total）那一刻觸發一次。 */
function r2_on_core_read( int $order_id, callable $effect ): void {
	$fired = false;
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$fired, $order_id, $effect ): void {
		if ( $fired || $order_id !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
			return;
		}
		$fired = true;
		$effect();
	};
}

// =============================================================================
// X10（R1 現象一）：付款成功通知與別的寫入者同時改狀態，Core 回 lost
// =============================================================================
r2_cell( 'X10 付款通知與逾時收尾同時發生', static function (): void {
	[ $n ] = r2_first( 170 );
	$expired = false;
	r2_on_core_read( 170, static function () use ( &$expired ): void {
		$expired = true;
		// Core 已讀到「待付款」之後、入帳 CAS 之前，排程把這張單收成逾時。
		d10_expire( 170, 'timeout' );
	} );
	$r = d10_callback( d10_tx( $n, 0, 'TA170', '500' ) );
	r2_check( 'X10 逾時搶先（Core 回 lost）：回 500 要求重送；不入帳、沒有帳本、不發 hook',
		$expired && 500 === $r->get_status() && 'timeout' === D10::status( 170 ) && 0 === D10::paid_transitions( 170 )
		&& [] === D10::ledger( 170 ) && [] === r2_hook_actions( 170 ) );
	$retry = d10_callback( d10_tx( $n, 0, 'TA170', '500' ) );
	if ( d10_core_restores_closed() ) {
		r2_check( 'X10 街口重送後（YS CART 3.0.4 起）：200、逾時的訂單恢復成已付款一次、店家通知一次、不記遲到帳本，hook 發一次',
			200 === $retry->get_status() && 'mark_paid' === r2_action( $retry ) && d10_restored_once( 170, 'timeout', 'TA170' ) && [ 'mark_paid' ] === r2_hook_actions( 170 ) );
	} else {
		$ledger = D10::ledger( 170 );
		r2_check( 'X10 街口重送後：200、payment_held、帳本一筆（lifecycle_rejected）、訂單事件一筆、店家通知一次，仍不入帳',
			200 === $retry->get_status() && 'payment_held' === r2_action( $retry ) && 1 === count( $ledger )
			&& 'lifecycle_rejected' === ( $ledger[0]['reason'] ?? null ) && 1 === D10::events_for( 170, 'jkopay_late_payment' )
			&& 1 === r2_notices( 'TA170' ) && 'timeout' === D10::status( 170 ) && 0 === D10::paid_transitions( 170 ) );
	}

	// 對照：搶先的是同一筆付款通知的另一個投遞。
	[ $m ] = r2_first( 171 );
	$inner = null;
	r2_on_core_read( 171, static function () use ( &$inner, $m ): void {
		$inner = d10_callback( d10_tx( $m, 0, 'TA171', '500' ) );
	} );
	$r = d10_callback( d10_tx( $m, 0, 'TA171', '500' ) );
	r2_check( 'X10 同一通知兩個投遞交錯：只入帳一次，先到的回 200，後到的回 200 或 500（不得無聲成功）',
		$inner instanceof WP_REST_Response && 200 === $inner->get_status() && 'processing' === D10::status( 171 )
		&& 1 === D10::paid_transitions( 171 ) && in_array( $r->get_status(), [ 200, 500 ], true ) );
	$again = d10_callback( d10_tx( $m, 0, 'TA171', '500' ) );
	r2_check( 'X10 交錯後再重送：200 冪等、仍只入帳一次、hook 只在實際推進的那一次發',
		200 === $again->get_status() && 1 === D10::paid_transitions( 171 ) && [ 'mark_paid' ] === r2_hook_actions( 171 ) );
} );

// =============================================================================
// X06：帳本寫失敗 → 500 → 重送後收斂、不重複
// =============================================================================
r2_cell( 'X06 帳本寫失敗', static function (): void {
	// (a) 舊嘗試付款、帳本寫入 DB 錯誤。
	[ $n1 ] = r2_first( 110 );
	r2_again( 110 );
	D10::$update_hooks[] = static fn( int $id, array $set, string $sql ): ?string => 110 === $id && 'transition_with_detail' !== $sql ? 'fail' : null;
	$fail = d10_callback( d10_tx( $n1, 0, 'TA110', '500' ) );
	r2_check( 'X06a 舊嘗試付款、帳本寫失敗：回 500 要求重送、沒有事件、沒有入帳',
		500 === $fail->get_status() && [] === D10::ledger( 110 ) && 0 === D10::events_for( 110, 'jkopay_late_payment' )
		&& 'pending' === D10::status( 110 ) && 0 === D10::paid_transitions( 110 ) );
	D10::$update_hooks = [];
	$retry = d10_callback( d10_tx( $n1, 0, 'TA110', '500' ) );
	$dup   = d10_callback( d10_tx( $n1, 0, 'TA110', '500' ) );
	// 合併整合（晚到成功照流程）：舊嘗試的款不再記遲到帳本，重送時交 Core 入帳；再重送冪等。
	r2_check( 'X06a 重送後照舊嘗試入帳一次、不記帳，再重送冪等不重複',
		200 === $retry->get_status() && 200 === $dup->get_status() && [] === D10::ledger( 110 )
		&& 0 === D10::events_for( 110, 'jkopay_late_payment' ) && 1 === D10::paid_transitions( 110 ) && 'processing' === D10::status( 110 ) );

	// (b) 目前嘗試、Core 拒絕入帳（金額已改）、帳本寫入 DB 錯誤。
	[ $n ] = r2_first( 111 );
	D10::$rows[111]['total'] = '450.00';
	D10::$update_hooks[] = static fn( int $id, array $set, string $sql ): ?string => 111 === $id && 'transition_with_detail' !== $sql ? 'fail' : null;
	$fail = d10_callback( d10_tx( $n, 0, 'TA111', '500' ) );
	r2_check( 'X06b Core 拒絕入帳且帳本寫失敗：回 500 要求重送、沒有入帳',
		500 === $fail->get_status() && [] === D10::ledger( 111 ) && 0 === D10::paid_transitions( 111 ) && 'pending' === D10::status( 111 ) );
	D10::$update_hooks = [];
	$codes = [];
	for ( $i = 0; $i < 12; $i++ ) {
		$codes[] = d10_callback( d10_tx( $n, 0, 'TA111', '500' ) )->get_status();
	}
	r2_check( 'X06b 之後重送 12 次：都回 200、帳本只有一筆、事件一筆、從頭到尾沒有入帳',
		[ 200 ] === array_values( array_unique( $codes ) ) && 1 === count( D10::ledger( 111 ) )
		&& 1 === D10::events_for( 111, 'jkopay_late_payment' ) && 0 === D10::paid_transitions( 111 ) );

	// (c) 帳本 CAS 一直落敗。
	[ $n1 ] = r2_first( 112 );
	r2_again( 112 );
	D10::$update_hooks[] = static fn( int $id, array $set, string $sql ): ?string => 112 === $id && 'transition_with_detail' !== $sql ? 'lost' : null;
	$lost = d10_callback( d10_tx( $n1, 0, 'TA112', '500' ) );
	r2_check( 'X06c 帳本 CAS 一直落敗：回 500 要求重送、沒有帳本、沒有事件',
		500 === $lost->get_status() && [] === D10::ledger( 112 ) && 0 === D10::events_for( 112, 'jkopay_late_payment' ) );
	D10::$update_hooks = [];

	// (d) 已取消訂單、目前號碼付款、帳本寫失敗後重送：店家通知只一次。
	[ $n ] = r2_first( 113 );
	d10_expire( 113, 'cancelled' );
	D10::$update_hooks[] = static fn( int $id, array $set, string $sql ): ?string => 113 === $id && 'transition_with_detail' !== $sql ? 'fail' : null;
	$fail = d10_callback( d10_tx( $n, 0, 'TA113', '500' ) );
	D10::$update_hooks = [];
	$held_open = 'cancelled' === D10::status( 113 ) && 0 === D10::paid_transitions( 113 ) && [] === D10::ledger( 113 );
	$retry = d10_callback( d10_tx( $n, 0, 'TA113', '500' ) );
	$again = d10_callback( d10_tx( $n, 0, 'TA113', '500' ) );
	if ( d10_core_restores_closed() ) {
		r2_check( 'X06d 已取消訂單收到目前號碼付款、付款明細先寫不進去（YS CART 3.0.4 起）：先 500、訂單不動；重送 200 恢復成已付款一次、店家通知一次，再重送冪等',
			500 === $fail->get_status() && $held_open && 200 === $retry->get_status() && 'mark_paid' === r2_action( $retry )
			&& 200 === $again->get_status() && 'idempotent_noop' === r2_action( $again ) && d10_restored_once( 113, 'cancelled', 'TA113' ) );
	} else {
		r2_check( 'X06d 已取消訂單收到目前號碼付款、帳本先失敗後成功：先 500 後 200、帳本一筆、店家通知一次、狀態不變',
			500 === $fail->get_status() && $held_open && 200 === $retry->get_status() && 1 === count( D10::ledger( 113 ) )
			&& 1 === r2_notices( 'TA113' ) && 'cancelled' === D10::status( 113 ) && 0 === D10::paid_transitions( 113 ) );
	}
} );

// =============================================================================
// X20：入帳那一句寫失敗、丟例外 → 500 → 重送入帳一次
// 也涵蓋 J-OLD-WRITE：入帳前不先寫交易序號或處理標記，寫入失敗不被吞掉。
// =============================================================================
r2_cell( 'X20（J-OLD-WRITE）入帳落盤失敗與例外', static function (): void {
	[ $n ] = r2_first( 220 );
	$once = false;
	D10::$update_hooks[] = static function ( int $id, array $set, string $sql ) use ( &$once ): ?string {
		if ( $once || 220 !== $id || 'transition_with_detail' !== $sql ) {
			return null;
		}
		$once = true;
		return 'fail';
	};
	$fail  = d10_callback( d10_tx( $n, 0, 'TA220', '500' ) );
	$retry = d10_callback( d10_tx( $n, 0, 'TA220', '500' ) );
	r2_check( 'X20（J-OLD-WRITE）入帳那一句寫入失敗：回 500、未入帳；重送後入帳一次',
		$once && 500 === $fail->get_status() && 200 === $retry->get_status() && 'processing' === D10::status( 220 ) && 1 === D10::paid_transitions( 220 ) );

	[ $m ] = r2_first( 221 );
	$thrown = false;
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$thrown ): void {
		if ( $thrown || 221 !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
			return;
		}
		$thrown = true;
		throw new \RuntimeException( 'fixture: database went away' );
	};
	$fail  = d10_callback( d10_tx( $m, 0, 'TA221', '500' ) );
	$retry = d10_callback( d10_tx( $m, 0, 'TA221', '500' ) );
	r2_check( 'X20（J-OLD-WRITE）入帳途中丟例外：回 500；重送後入帳一次',
		$thrown && 500 === $fail->get_status() && 200 === $retry->get_status() && 1 === D10::paid_transitions( 221 ) );
} );

// =============================================================================
// X11：小數金額照商店進位設定取整後送 Entry，不擋單（入帳、退款與記錄依據見
// d10r4_rulings_behavior 的 R4-DEC）。結帳頁照常列出街口。
// 夾具的 YSPriceHelper::round 是真 Core 的簽名（回 int，依 price_rounding 取整）；三種進位模式各跑一次。
// 0.50：無條件捨去後是 0 元，不送出（金額不正確）；無條件進位與四捨五入是 1 元，照送。
// =============================================================================
const X11_SENT = [
	'floor' => [ 180 => 500, 181 => 500, 182 => null ],
	'ceil'  => [ 180 => 501, 181 => 501, 182 => 1 ],
	'round' => [ 180 => 501, 181 => 500, 182 => 1 ],
];
foreach ( [ 'floor', 'ceil', 'round' ] as $r2_rounding ) {
	r2_cell( "X11 小數金額（進位 {$r2_rounding}）", static function () use ( $r2_rounding ): void {
		D10::$settings['price_rounding'] = $r2_rounding;
		foreach ( [ 180 => '500.50', 181 => '500.01', 182 => '0.50' ] as $order_id => $total ) {
			D10::seed( $order_id, [ 'total' => $total ] );
			$before = count( D10::calls( '/platform/entry' ) );
			$res    = d10_pay( $order_id, d10_checkout( $order_id ) );
			$sent   = X11_SENT[ $r2_rounding ][ $order_id ];
			if ( null === $sent ) {
				r2_check( "X11（{$r2_rounding}）訂單金額 {$total}：取整後 0 元，不送 Entry、不綁號、派送收尾",
					false === ( $res['result']['success'] ?? null ) && '訂單金額不正確。' === ( $res['result']['message'] ?? null )
					&& $before === count( D10::calls( '/platform/entry' ) )
					&& ! array_key_exists( 'ys_jkopay_platform_order_id', D10::detail( $order_id ) ) && YSPaymentDispatch::STATE_TERMINAL === $res['state'] );
				continue;
			}
			r2_check( "X11（{$r2_rounding}）訂單金額 {$total}：照進位設定送出 {$sent} 元、綁號、派送標成已送出",
				true === ( $res['result']['success'] ?? null ) && $before + 1 === count( D10::calls( '/platform/entry' ) )
				&& $sent === ( D10::detail( $order_id )['ys_jkopay_amount'] ?? null ) && '' !== (string) ( D10::detail( $order_id )['ys_jkopay_platform_order_id'] ?? '' )
				&& YSPaymentDispatch::STATE_SUBMITTED === $res['state'] );
		}
		D10::seed( 183, [ 'total' => '500.00' ] );
		$res = d10_pay( 183, d10_checkout( 183 ) );
		r2_check( "X11（{$r2_rounding}）訂單金額 500.00（對照）：照常送出", true === ( $res['result']['success'] ?? null ) && 500 === ( D10::detail( 183 )['ys_jkopay_amount'] ?? null ) );

		// 小數金額訂單在結帳頁照常列出街口；0.5 低於最低 1 元照舊不列。
		$gateway = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway();
		r2_check( "X11（{$r2_rounding}）結帳頁：小數金額（500.5、500.01、1.99，total 或 order_total）照常列出街口，0.5 低於最低金額不列",
			true === $gateway->is_available( [ 'total' => 500.5 ] ) && true === $gateway->is_available( [ 'total' => 500.01 ] )
			&& true === $gateway->is_available( [ 'total' => 1.99 ] ) && false === $gateway->is_available( [ 'total' => 0.5 ] )
			&& true === $gateway->is_available( [ 'order_total' => 500.5 ] ) && true === $gateway->is_available( [ 'total' => '500.50' ] ) );
		r2_check( "X11（{$r2_rounding}）結帳頁：整數金額（500、500.00 字串、四捨五入到分後是整數的浮點誤差）照常列出",
			true === $gateway->is_available( [ 'total' => 500.0 ] ) && true === $gateway->is_available( [ 'total' => '500.00' ] )
			&& true === $gateway->is_available( [ 'total' => 299.99999999 ] ) && true === $gateway->is_available( [ 'order_total' => 1.0 ] ) );
	} );
}

// =============================================================================
// X21：訂單不是待付款時不綁號、不送 Entry
// =============================================================================
r2_cell( 'X21 綁定只在待付款時成立', static function (): void {
	D10::seed( 230 );
	$a = d10_checkout( 230 );
	D10::$rows[230]['status'] = 'cancelled';
	$before = count( D10::calls( '/platform/entry' ) );
	$res    = d10_pay( 230, $a );
	r2_check( 'X21 派送保留後訂單被取消：不送 Entry、號碼沒有寫進已取消的訂單',
		false === ( $res['result']['success'] ?? null ) && $before === count( D10::calls( '/platform/entry' ) )
		&& ! array_key_exists( 'ys_jkopay_platform_order_id', D10::detail( 230 ) ) && null === D10::$rows[230]['gateway_id'] );
} );

// =============================================================================
// X09：發號清單 50、帳本 20 的上限
// =============================================================================
r2_cell( 'X09 上限', static function (): void {
	[ $n1 ] = r2_first( 160 );
	for ( $i = 2; $i <= 50; $i++ ) {
		r2_again( 160 );
	}
	$issued = D10::detail( 160 )['_ys_jkopay_issued_numbers'] ?? [];
	r2_check( 'X09 同一張訂單 50 次街口嘗試：都送出、發號清單 50 筆不重複',
		50 === count( D10::calls( '/platform/entry' ) ) && is_array( $issued ) && 50 === count( $issued ) && 50 === count( array_unique( $issued ) ) );
	d10_expire( 160 );
	$d51 = d10_repay( 160 );
	$p51 = d10_pay( 160, $d51 );
	$after = D10::detail( 160 )['_ys_jkopay_issued_numbers'] ?? [];
	r2_check( 'X09 第 51 次：不送 Entry、清單不再成長、派送收尾成可再重付',
		false === ( $p51['result']['success'] ?? null ) && 50 === count( D10::calls( '/platform/entry' ) ) && 50 === count( $after )
		&& YSPaymentDispatch::STATE_TERMINAL === $p51['state'] );
	$late = d10_callback( d10_tx( $n1, 0, 'TA160', '500' ) );
	// 合併整合（晚到成功照流程）：舊嘗試的款交 Core 入帳；發號清單仍認得滑出 Core 歷史的第 1 個號碼。
	r2_check( 'X09 第 1 次的號碼（早已滑出 Core 10 筆歷史）付款：仍判舊嘗試、入帳一次、不記帳',
		200 === $late->get_status() && [] === D10::ledger( 160 ) && 1 === D10::paid_transitions( 160 )
		&& ( D10::detail( 160 )['ys_jkopay_paid_platform_order_id'] ?? null ) === $n1 );

	[ $m1 ] = r2_first( 161 );
	r2_again( 161 );
	$codes = [];
	for ( $i = 1; $i <= 21; $i++ ) {
		$codes[] = d10_callback( d10_tx( $m1, 0, 'TL161N' . $i, '500' ) )->get_status();
	}
	$dups = D10::detail( 161 )['_ys_jkopay_duplicate_payments'] ?? [];
	// 合併整合：第 1 筆入帳；之後同一舊號的其他交易序號是重複付款（每筆一份紀錄、兩筆備註＋店家信），不自動退款、不再入帳。
	r2_check( 'X09 同一舊號 21 筆不同交易序號的付款：都回 200、只入帳第 1 筆、其餘 20 筆記成重複付款、不記遲到帳本',
		[ 200 ] === array_values( array_unique( $codes ) ) && [] === D10::ledger( 161 ) && 1 === D10::paid_transitions( 161 )
		&& is_array( $dups ) && 20 === count( $dups ) );
} );

// =============================================================================
// X13：升級前殘留的舊格式號碼＋別家嘗試
// =============================================================================
r2_cell( 'X13 升級前換閘道的殘留鍵', static function (): void {
	$core_keys = [ 'trade_no', 'mer_trade_no', 'gateway_trade_no', 'payuni_requested_amount' ];
	d10_seed_legacy_inflight( 200 );
	d10_expire( 200 );
	// 升級前的重付：外掛還沒有歸檔 hook，Core 只歸檔自己的四個鍵，街口號碼留在根層。
	$p = d10_begin( 200, 'ys_ec_payuni_credit', $core_keys, 'timeout', 'pending',
		[ 'payment_method' => 'ys_ec_payuni_credit', 'gateway_id' => 'ys_ec_payuni_credit', 'gateway_trade_no' => '' ] );
	$left = D10::detail( 200 )['ys_jkopay_platform_order_id'] ?? null;
	$reconciler = new YSJkopayPaymentReconciler();
	r2_check( 'X13 街口對帳器不認領這張單', false === $reconciler->supports( YSOrder::find( 200 ) ) );
	$r    = d10_callback( d10_tx( 'YS202612020200', 0, 'TL200', '500' ) );
	r2_check( 'X13 前提成立：已換到別家、根層仍留舊格式街口號碼', $p['ok'] && 'YS202612020200' === $left );
	// 合併整合（顧客改選其他付款方式、訂單還沒付款時，先前的街口付款成功仍交 Core 入帳）：付款方式改回街口，之後退款走街口。
	r2_check( 'X13 別家嘗試待付款時收到舊格式街口付款：入帳一次、付款方式改回街口、交易序號欄寫入這筆、不記帳',
		200 === $r->get_status() && 'processing' === D10::status( 200 ) && 1 === D10::paid_transitions( 200 )
		&& 'TL200' === D10::$rows[200]['gateway_trade_no'] && D10::GATEWAY_ID === D10::$rows[200]['gateway_id'] && [] === D10::ledger( 200 ) );

	// 別家先入帳的單（另開一張，保留原格「別家入帳後不被改」的保護）：街口成功款是重複付款，失敗通知是舊嘗試只記錄。
	d10_seed_legacy_inflight( 201 );
	d10_expire( 201 );
	d10_begin( 201, 'ys_ec_payuni_credit', $core_keys, 'timeout', 'pending',
		[ 'payment_method' => 'ys_ec_payuni_credit', 'gateway_id' => 'ys_ec_payuni_credit', 'gateway_trade_no' => '' ] );
	D10::$rows[201]['status']           = 'processing';
	D10::$rows[201]['gateway_trade_no'] = 'PU201';
	$dup    = d10_callback( d10_tx( 'YS202612020201', 0, 'TL201', '500' ) );
	$failed = d10_callback( d10_tx( 'YS202612020201', 100, 'TL201', '500' ) );
	$dups   = D10::detail( 201 )['_ys_jkopay_duplicate_payments'] ?? [];
	r2_check( 'X13 別家已入帳後舊格式街口通知（成功、失敗）：交易序號與狀態不被改；成功款記重複付款、失敗只記錄',
		200 === $dup->get_status() && 200 === $failed->get_status()
		&& 'PU201' === D10::$rows[201]['gateway_trade_no'] && 'ys_ec_payuni_credit' === D10::$rows[201]['gateway_id'] && 'processing' === D10::status( 201 )
		&& 0 === D10::paid_transitions( 201 ) && [] === D10::ledger( 201 ) && is_array( $dups ) && 1 === count( $dups ) );
} );

// =============================================================================
// X15：訂單列的閘道和明細分歧
// =============================================================================
r2_cell( 'X15 列的閘道欄與明細分歧', static function (): void {
	[ $n ] = r2_first( 210 );
	D10::$rows[210]['gateway_id']     = 'ys_ec_payuni_credit';
	D10::$rows[210]['payment_method'] = 'ys_ec_payuni_credit';
	$r = d10_callback( d10_tx( $n, 0, 'TA210', '500' ) );
	// 合併整合：訂單列已換別家、還沒付款時，發過的街口號碼付款成功判舊嘗試、交 Core 入帳，付款方式改回街口。
	r2_check( 'X15 訂單列的閘道已不是街口（明細還是街口嘗試）：判舊嘗試、入帳一次、付款方式改回街口、不記帳',
		200 === $r->get_status() && 'processing' === D10::status( 210 ) && 1 === D10::paid_transitions( 210 )
		&& 'TA210' === D10::$rows[210]['gateway_trade_no'] && D10::GATEWAY_ID === D10::$rows[210]['gateway_id']
		&& [] === D10::ledger( 210 ) );
} );

// =============================================================================
// X22（選配格）：沒有嘗試紀錄的舊單、訂單列的閘道已是別家 → 合併整合後：舊格式號碼判舊嘗試、未付款時入帳
// =============================================================================
r2_cell( 'X22 沒有嘗試紀錄的舊單已換別家', static function (): void {
	D10::seed( 240, [ 'gateway_id' => 'ys_ec_payuni_credit', 'payment_method' => 'ys_ec_payuni_credit', 'gateway_trade_no' => '' ] );
	D10::set_detail( 240, [ 'ys_jkopay_platform_order_id' => 'YS202612020240' ] );
	$r = d10_callback( d10_tx( 'YS202612020240', 0, 'TL240', '500' ) );
	// 合併整合：根層留有這個舊格式號碼＝本單發過的街口號碼；訂單還沒付款，判舊嘗試、交 Core 入帳。
	r2_check( 'X22 沒有 Core 嘗試紀錄、訂單列閘道是別家：舊格式街口付款判舊嘗試、入帳一次、付款方式改回街口、不記帳',
		200 === $r->get_status() && 'processing' === D10::status( 240 ) && 1 === D10::paid_transitions( 240 )
		&& 'TL240' === D10::$rows[240]['gateway_trade_no'] && D10::GATEWAY_ID === D10::$rows[240]['gateway_id']
		&& [] === D10::ledger( 240 ) );
} );

// =============================================================================
// X12：查詢狀態不是 0 但帶交易序號與相符金額 → 不入帳；Inquiry 用 GET platform_order_ids
// =============================================================================
r2_cell( 'X12 查詢與回呼先後', static function (): void {
	[ $n ] = r2_first( 190 );
	d10_inquiry( [ [ 'platform_order_id' => $n, 'status' => 0, 'tradeNo' => 'TQ190', 'currency' => 'TWD', 'final_price' => '500' ] ] );
	$out = d10_reconcile( 190 );
	r2_check( 'X12 查詢先確認已付款：入帳一次', 'paid' === $out['action'] && 'processing' === D10::status( 190 ) && 1 === D10::paid_transitions( 190 ) );
	$late = d10_callback( d10_tx( $n, 0, 'TQ190', '500' ) );
	r2_check( 'X12 查詢入帳後回呼才到：200、不重複入帳',
		200 === $late->get_status() && 1 === D10::paid_transitions( 190 ) && 'processing' === D10::status( 190 ) );

	[ $m ] = r2_first( 191 );
	d10_callback( d10_tx( $m, 0, 'TA191', '500' ) );
	d10_inquiry( [ [ 'platform_order_id' => $m, 'status' => 0, 'tradeNo' => 'TZ191', 'currency' => 'TWD', 'final_price' => '500' ] ] );
	d10_reconcile( 191 );
	r2_check( 'X12 已入帳後查詢回不同交易序號：不重複入帳、交易序號不變', 1 === D10::paid_transitions( 191 ) && 'TA191' === D10::$rows[191]['gateway_trade_no'] );

	// 查詢回應沒有 transactions 清單（舊式攤平形狀）。
	[ $k ] = r2_first( 192 );
	D10::$inquiry_body = [ 'result' => '000', 'message' => null, 'result_object' => [ 'platform_order_id' => $k, 'status' => 0, 'tradeNo' => 'TQ192', 'final_price' => '500' ] ];
	$out = d10_reconcile( 192 );
	r2_check( 'X12 查詢回應沒有 transactions 清單：不入帳', 'paid' !== $out['action'] && 'pending' === D10::status( 192 ) );
	$inquiries = D10::calls( '/platform/inquiry' );
	$request   = $inquiries[ count( $inquiries ) - 1 ]['payload'] ?? [];
	r2_check( 'X12 查詢請求是 GET、參數是 platform_order_ids＝目前嘗試的號碼、沒有單數參數',
		'GET' === ( $request['method'] ?? null ) && $k === ( $request['platform_order_ids'] ?? null ) && ! array_key_exists( 'platform_order_id', $request ) );

	// 查詢狀態不是 0，但同一列帶著交易序號與相符金額（街口碼表：100 付款失敗、101 尚未付款、102 編號不存在）。
	[ $j ]   = r2_first( 193 );
	$actions = [];
	// 註：夾具的街口替身用 json_encode 轉一次，浮點 0.0 會變成整數 0，所以這裡不放浮點（夾具的限制，不是外掛的行為）。
	foreach ( [ 100, 101, 102, '100', -1, null, 'abc', true ] as $state ) {
		d10_inquiry( [ [ 'platform_order_id' => $j, 'status' => $state, 'tradeNo' => 'TQ193', 'currency' => 'TWD', 'final_price' => '500' ] ] );
		$actions[] = d10_reconcile( 193 )['action'];
	}
	r2_check( 'X12 查詢狀態不是整數 0（100、101、102、字串、負值、缺值、布林）但帶交易序號與相符金額：一律不入帳',
		! in_array( 'paid', $actions, true ) && 'pending' === D10::status( 193 ) && 0 === D10::paid_transitions( 193 ) );
} );

echo "\nREGRESSION d10r2_attempt_settlement_behavior PASS={$r2_pass} FAIL={$r2_fail}\n";
exit( $r2_fail > 0 ? 1 : 0 );
