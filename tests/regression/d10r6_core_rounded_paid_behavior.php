<?php
/**
 * 小數訂單的街口實收交給 Core 之後，Core 收不收。
 *
 * 外掛把街口實收（照商店進位設定取整後送出、顧客實際付的整數元）照原值當 paid_amount 交 Core，
 * 不為了過 Core 的金額守衛改值（改值等於假造實收）。
 *   - Core 3.0.2.x（沒有 YSRoundedPaidAmount）：金額守衛只容許 0.01 的差，小數訂單一定拒收（REJECTED「payment amount mismatch」）。
 *     外掛要記遲到付款帳本（原因 rounded_amount_rejected）、寫訂單事件、記 CRITICAL log，回 200（紀錄已留下，不要求重送）；
 *     不能靜默，也不能回 200 卻沒有紀錄。同一則通知重送時帳本與事件不重複、不再告警。
 *     查單路徑：外掛判已付款交 Core，Core 拒收、訂單留在待付款，查單成功訂單事件照寫。
 *   - Core 3.0.4 起（有 YSRoundedPaidAmount）：只印資訊（APPLIED／NOT APPLIED 與 Core 記下的依據），不判 PASS／FAIL。
 * 對照：整數金額訂單照常入帳；送出後整數訂單金額被改、Core 拒收時，記帳原因照舊是 lifecycle_rejected。
 *
 * 用法：
 *   php -n -d sys_temp_dir=<暫存目錄> tests/regression/d10r6_core_rounded_paid_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束。輸出只印固定文字，讓 stdout SHA256 可以跨樹比對。
 */

declare( strict_types = 1 );

use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
use YangSheep\YSCartJkopay\Plugin;

$r6_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$r6_options = is_array( $r6_options ) ? $r6_options : [];
$GLOBALS['d10_core_root']   = is_string( $r6_options['core-root'] ?? null ) ? $r6_options['core-root'] : '';
$GLOBALS['d10_plugin_root'] = is_string( $r6_options['plugin-root'] ?? null ) ? $r6_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
	echo "SKIP d10r6_core_rounded_paid_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}

require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

$r6_pass = 0;
$r6_fail = 0;

/** 這棵 Core 有沒有 3.0.4 的取整收款核對。 */
$GLOBALS['r6_rounded_core'] = is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSRoundedPaidAmount.php' );

const R6_CASES        = [
	'floor' => [ '500.50' => 500, '1.99' => 1 ],
	'ceil'  => [ '500.50' => 501, '1.99' => 2 ],
	'round' => [ '500.50' => 501, '1.99' => 2 ],
];
const R6_LATE_MESSAGE = '收到街口付款成功通知，但訂單金額有小數，街口收的是照商店進位設定取整的整數元，目前的 YS CART 核心版本不接受和訂單金額不同的實收，系統沒有自動入帳；請到街口後台核對並人工處理。';
const R6_CRITICAL     = 'CRITICAL: 付款成功通知無法入帳（rounded_amount_rejected），已記帳待人工處理';

function r6_check( string $label, bool $ok ): void {
	global $r6_pass, $r6_fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$r6_pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$r6_fail++;
}

function r6_info( string $label ): void {
	echo "[INFO] {$label}\n";
}

function r6_cell( string $name, callable $body ): void {
	echo "## {$name}\n";
	D10::reset();
	if ( class_exists( Plugin::class ) ) {
		Plugin::instance()->init();
	}
	try {
		$body();
	} catch ( \Throwable $error ) {
		r6_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
	}
}

/** 建單、第一次嘗試送出；回號碼。 */
function r6_first( int $order_id, array $over = [] ): string {
	D10::seed( $order_id, $over );
	d10_pay( $order_id, d10_checkout( $order_id ) );
	$calls = D10::calls( '/platform/entry' );
	return [] === $calls ? '' : (string) ( $calls[ count( $calls ) - 1 ]['payload']['platform_order_id'] ?? '' );
}

/** 逾時後重付街口並送出；回新號碼。 */
function r6_again( int $order_id ): string {
	d10_expire( $order_id );
	d10_pay( $order_id, d10_repay( $order_id ) );
	$calls = D10::calls( '/platform/entry' );
	return [] === $calls ? '' : (string) ( $calls[ count( $calls ) - 1 ]['payload']['platform_order_id'] ?? '' );
}

/** 這張單的 CRITICAL（或其他）error log 筆數。 */
function r6_logs( string $message, int $order_id ): int {
	return count( array_filter( D10::$logs, static fn( array $l ): bool => 'error' === $l['level'] && 'jkopay_webhook' === $l['channel']
		&& $message === $l['message'] && $order_id === ( $l['context']['order_id'] ?? null ) ) );
}

/** @return list<array<string,mixed>> 這張單的遲到付款訂單事件。 */
function r6_late_events( int $order_id ): array {
	return array_values( array_filter( D10::$events, static fn( array $e ): bool => $order_id === $e['order_id'] && 'jkopay_late_payment' === $e['action'] ) );
}

/** Core 有取整收款核對時：印出入帳結果與 Core 記下的依據（資訊，不判 PASS／FAIL）。 */
function r6_info_applied( string $label, int $order_id, int $paid ): void {
	$detail  = D10::detail( $order_id );
	$record  = is_array( $detail['ys_rounded_paid_amount'] ?? null ) ? $detail['ys_rounded_paid_amount'] : [];
	$applied = 'processing' === D10::status( $order_id ) && 1 === D10::paid_transitions( $order_id );
	r6_info( $label . '：' . ( $applied ? 'APPLIED' : 'NOT APPLIED' )
		. '（訂單狀態 ' . D10::status( $order_id )
		. '；Core 記下的實收 ' . var_export( $record['paid_amount'] ?? null, true )
		. ( $paid === ( $record['paid_amount'] ?? null ) ? '＝街口實收' : '' )
		. '、依據 ' . (string) ( $record['basis'] ?? '無' )
		. '；遲到帳本 ' . count( D10::ledger( $order_id ) ) . ' 筆）' );
}

foreach ( R6_CASES as $r6_rounding => $r6_cases ) {
	r6_cell( "R6 小數訂單的街口實收交 Core（進位 {$r6_rounding}）", static function () use ( $r6_rounding, $r6_cases ): void {
		D10::$settings['price_rounding'] = $r6_rounding;
		$rounded = (bool) $GLOBALS['r6_rounded_core'];
		$paid    = $r6_cases['500.50'];

		// 180：目前嘗試的付款成功通知
		$m180  = r6_first( 180, [ 'total' => '500.50' ] );
		$reply = d10_callback( d10_tx( $m180, 0, 'TX180', (string) $paid ) );
		if ( $rounded ) {
			r6_info_applied( "R6（{$r6_rounding}）Core 有取整收款核對：訂單 500.50、付款成功通知 {$paid} 元", 180, $paid );
		} else {
			$ledger = D10::ledger( 180 );
			$events = r6_late_events( 180 );
			r6_check( "R6（{$r6_rounding}）Core 3.0.2.x：訂單 500.50、付款成功通知 {$paid} 元，Core 拒收 → 回 200、不入帳，記一筆遲到帳本（原因 rounded_amount_rejected，金額記街口實收 {$paid}）",
				'' !== $m180 && 200 === $reply->get_status() && 'pending' === D10::status( 180 ) && 0 === D10::paid_transitions( 180 )
				&& 1 === count( $ledger ) && 'rounded_amount_rejected' === ( $ledger[0]['reason'] ?? null )
				&& (string) $paid === ( $ledger[0]['final_price'] ?? null ) && 'current' === ( $ledger[0]['class'] ?? null ) );
			r6_check( "R6（{$r6_rounding}）Core 3.0.2.x 拒收：寫一筆訂單事件（jkopay_late_payment），說明寫明小數訂單取整、核心不接受",
				1 === count( $events ) && R6_LATE_MESSAGE === ( $events[0]['data']['message'] ?? null )
				&& 'rounded_amount_rejected' === ( $events[0]['data']['reason'] ?? null ) );
			r6_check( "R6（{$r6_rounding}）Core 3.0.2.x 拒收：記一筆 CRITICAL log", 1 === r6_logs( R6_CRITICAL, 180 ) );
			r6_check( "R6（{$r6_rounding}）Core 3.0.2.x 拒收：付款明細沒有記成已付款（沒有付款號碼、外掛不加入帳備註）",
				! array_key_exists( 'ys_jkopay_paid_platform_order_id', D10::detail( 180 ) ) && ! array_key_exists( 'ys_jkopay_paid_amount', D10::detail( 180 ) ) );
			$again = d10_callback( d10_tx( $m180, 0, 'TX180', (string) $paid ) );
			r6_check( "R6（{$r6_rounding}）同一則通知重送：回 200，帳本、訂單事件不重複，不再記 CRITICAL",
				200 === $again->get_status() && 1 === count( D10::ledger( 180 ) ) && 1 === count( r6_late_events( 180 ) ) && 1 === r6_logs( R6_CRITICAL, 180 ) );
		}

		// 182：查單確認付款成功
		$paid182 = $r6_cases['1.99'];
		$m182    = r6_first( 182, [ 'total' => '1.99' ] );
		d10_inquiry( [ d10_tx( $m182, 0, 'TQ182', (string) $paid182 ) ] );
		$queried = d10_reconcile( 182 );
		if ( $rounded ) {
			r6_info_applied( "R6（{$r6_rounding}）Core 有取整收款核對：訂單 1.99、查單金額 {$paid182} 元", 182, $paid182 );
		} else {
			r6_check( "R6（{$r6_rounding}）Core 3.0.2.x：訂單 1.99、查單金額 {$paid182} 元，外掛判已付款交 Core，Core 拒收 → 訂單留在待付款，查單成功訂單事件照寫",
				'' !== $m182 && 'paid' === $queried['action'] && false === ( $queried['response']['success'] ?? null )
				&& YSPaymentLifecycleService::OUTCOME_REJECTED === ( $queried['response']['outcome'] ?? null )
				&& 'pending' === D10::status( 182 ) && 0 === D10::paid_transitions( 182 ) && 1 === D10::events_for( 182, 'jkopay_query_paid' ) );
		}

		// 184：重付後舊嘗試的款（K-2）
		$m1    = r6_first( 184, [ 'total' => '500.50' ] );
		$m2    = r6_again( 184 );
		$reply = d10_callback( d10_tx( $m1, 0, 'TX184', (string) $paid ) );
		if ( $rounded ) {
			r6_info_applied( "R6（{$r6_rounding}）Core 有取整收款核對：重付後舊嘗試的款 {$paid} 元（訂單 500.50）", 184, $paid );
		} else {
			$ledger = D10::ledger( 184 );
			r6_check( "R6（{$r6_rounding}）Core 3.0.2.x：重付後舊嘗試的款 {$paid} 元（訂單 500.50），Core 拒收 → 回 200、不入帳，帳本（rounded_amount_rejected）＋訂單事件＋CRITICAL",
				'' !== $m1 && $m1 !== $m2 && 200 === $reply->get_status() && 'pending' === D10::status( 184 ) && 0 === D10::paid_transitions( 184 )
				&& 1 === count( $ledger ) && 'rounded_amount_rejected' === ( $ledger[0]['reason'] ?? null ) && 'stale' === ( $ledger[0]['class'] ?? null )
				&& 1 === count( r6_late_events( 184 ) ) && 1 === r6_logs( R6_CRITICAL, 184 ) );
		}
	} );
}

r6_cell( 'R6 整數金額訂單（對照）', static function (): void {
	D10::$settings['price_rounding'] = 'ceil';
	$m     = r6_first( 185 );
	$reply = d10_callback( d10_tx( $m, 0, 'TX185', '500' ) );
	r6_check( 'R6 整數金額訂單：付款成功通知 500 元，Core 照常入帳',
		'' !== $m && 200 === $reply->get_status() && 'processing' === D10::status( 185 ) && 1 === D10::paid_transitions( 185 ) && [] === D10::ledger( 185 ) );

	// 186：送出 500 元後訂單金額改成 600.00（整數）：Core 拒收，原因照舊是 lifecycle_rejected，不是小數取整
	$m186 = r6_first( 186 );
	D10::$rows[186]['total'] = '600.00';
	\YangSheep\Ecommerce\Models\YSOrder::forget( 186 );
	$reply  = d10_callback( d10_tx( $m186, 0, 'TX186', '500' ) );
	$ledger = D10::ledger( 186 );
	r6_check( 'R6 送出 500 元後整數訂單金額改成 600.00，付款成功通知 500 元：Core 拒收，記帳原因是 lifecycle_rejected（不是 rounded_amount_rejected）',
		'' !== $m186 && 200 === $reply->get_status() && 'pending' === D10::status( 186 ) && 0 === D10::paid_transitions( 186 )
		&& 1 === count( $ledger ) && 'lifecycle_rejected' === ( $ledger[0]['reason'] ?? null ) );
} );

r6_cell( 'R6 已結束的小數訂單', static function (): void {
	D10::$settings['price_rounding'] = 'floor';
	// 187：送出 500.50 → 500 後訂單被取消；付款成功通知 500 元。YS CART 3.0.4 起恢復成已付款（實收取整照收）；
	// 更早的核心因為訂單已結束拒收，原因不是小數取整。
	$m187 = r6_first( 187, [ 'total' => '500.50' ] );
	D10::$rows[187]['status'] = 'cancelled';
	\YangSheep\Ecommerce\Models\YSOrder::forget( 187 );
	$reply  = d10_callback( d10_tx( $m187, 0, 'TX187', '500' ) );
	if ( d10_core_restores_closed() ) {
		$rounded = D10::detail( 187 )['ys_rounded_paid_amount'] ?? null;
		r6_check( 'R6 已取消的小數訂單收到付款成功通知（YS CART 3.0.4 起）：回 200、恢復成已付款一次，Core 記下實收 500 元，沒有遲到帳本',
			'' !== $m187 && 200 === $reply->get_status() && d10_restored_once( 187, 'cancelled', 'TX187' ) && 500 === ( $rounded['paid_amount'] ?? null ) );
		return;
	}
	$ledger = D10::ledger( 187 );
	r6_check( 'R6 已取消的小數訂單收到付款成功通知：回 200、不入帳，記一筆遲到帳本，原因是 lifecycle_rejected（Core 因為訂單已結束拒收，不是小數取整）',
		'' !== $m187 && 200 === $reply->get_status() && 0 === D10::paid_transitions( 187 ) && 1 === count( $ledger )
		&& 'lifecycle_rejected' === ( $ledger[0]['reason'] ?? null ) );
} );

echo "\nREGRESSION d10r6_core_rounded_paid_behavior PASS={$r6_pass} FAIL={$r6_fail}\n";
exit( $r6_fail > 0 ? 1 : 0 );
