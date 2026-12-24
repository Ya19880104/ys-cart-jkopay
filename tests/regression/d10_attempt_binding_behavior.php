<?php
/**
 * D10：重付時 platform_order_id 跟著付款嘗試走、回呼先核嘗試與金額再寫（行為測具）。
 *
 * 用法：
 *   php -n -d sys_temp_dir=<暫存目錄> tests/regression/d10_attempt_binding_behavior.php \
 *       --core-root=<Core 31563cc8 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束：Core 不在本 repo 內。
 *
 * 格子對照 D10 調查件的先紅測格（D10-R01～R11）與情境 S1～S5；R03（重付前的 Core 准入閘）
 * 與 R12（街口時區）不在外掛修正範圍，見交件檔。
 */

declare( strict_types = 1 );

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler;
use YangSheep\YSCartJkopay\Plugin;

$d10_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$d10_options = is_array( $d10_options ) ? $d10_options : [];
$GLOBALS['d10_core_root']   = is_string( $d10_options['core-root'] ?? null ) ? $d10_options['core-root'] : '';
$GLOBALS['d10_plugin_root'] = is_string( $d10_options['plugin-root'] ?? null ) ? $d10_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
	echo "SKIP d10_attempt_binding_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}

require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

$d10_pass = 0;
$d10_fail = 0;

function d10_check( string $label, bool $ok ): void {
	global $d10_pass, $d10_fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$d10_pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$d10_fail++;
}

/** 每格從乾淨狀態開始，並照外掛真實的載入路徑註冊 hook。 */
function d10_boot(): void {
	D10::reset();
	if ( class_exists( Plugin::class ) ) {
		Plugin::instance()->init();
	}
}

function d10_cell( string $name, callable $body ): void {
	echo "## {$name}\n";
	d10_boot();
	try {
		$body();
	} catch ( \Throwable $error ) {
		d10_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
	}
}

/** 第幾次 Entry 實際送出的號碼（舊版是商城單號、新版是嘗試號碼；測具不假設格式）。 */
function d10_sent( int $index ): string {
	$calls = D10::calls( '/platform/entry' );
	return (string) ( $calls[ $index ]['payload']['platform_order_id'] ?? '' );
}

function d10_action( WP_REST_Response $response ): string {
	$data = $response->get_data();
	return is_array( $data ) ? (string) ( $data['action'] ?? '' ) : '';
}

function d10_ok( array $pay ): bool {
	return true === ( $pay['result']['success'] ?? null );
}

/** 建單 → 第一次嘗試送出 → 逾時 → 重付換嘗試 → 第二次送出；回傳兩次實際送出的號碼。 */
function d10_two_attempts( int $order_id ): array {
	D10::seed( $order_id );
	$a = d10_checkout( $order_id );
	d10_pay( $order_id, $a );
	d10_expire( $order_id );
	$b = d10_repay( $order_id );
	d10_pay( $order_id, $b );
	return [ d10_sent( 0 ), d10_sent( 1 ), $a, $b ];
}

// =============================================================================
// S1／D10-R01：同一嘗試同號、新嘗試新號
// =============================================================================
d10_cell( 'S1 同一嘗試同號、新嘗試新號', static function (): void {
	D10::seed( 1 );
	$a     = d10_checkout( 1 );
	$first = d10_pay( 1, $a );
	d10_pay( 1, $a );
	d10_expire( 1 );
	$b = d10_repay( 1 );
	d10_pay( 1, $b );
	$n0 = d10_sent( 0 );
	$n1 = d10_sent( 1 );
	$n2 = d10_sent( 2 );

	d10_check( 'S1 首次 Entry 成功', d10_ok( $first ) );
	d10_check( 'S1 號碼＝YSJ{訂單 ID}A{operation key 雜湊}（測具獨立算出）', '' !== $n0 && $n0 === d10_number( 1, $a['operation_key'] ) );
	d10_check( 'S1 號碼只含大寫英數、不超過 32 字', 1 === preg_match( '/^[A-Z0-9]{1,32}$/D', $n0 ) );
	d10_check( 'S1 同一嘗試再次進入沿用同號', 3 === count( D10::calls( '/platform/entry' ) ) && $n1 === $n0 );
	d10_check( 'S1 新嘗試換新號', $n2 === d10_number( 1, $b['operation_key'] ) && $n2 !== $n0 );
	$detail = D10::detail( 1 );
	d10_check( 'S1 根層號碼、商店單號與 Core 嘗試 ID 都是新號',
		( $detail['ys_jkopay_platform_order_id'] ?? null ) === $n2
		&& ( $detail['mer_trade_no'] ?? null ) === $n2
		&& ( $detail['ys_payment_attempt']['id'] ?? null ) === $n2 );
} );

// =============================================================================
// S2／D10-R02：同一嘗試不得改額；重付新號新額
// =============================================================================
d10_cell( 'S2 同一嘗試改額、重付新額', static function (): void {
	D10::seed( 2 );
	$a = d10_checkout( 2 );
	d10_pay( 2, $a );
	D10::$rows[2]['total'] = '450.00';
	$again = d10_pay( 2, $a );
	d10_check( 'S2 同一嘗試改額：不送第二次 Entry', 1 === count( D10::calls( '/platform/entry' ) ) && false === ( $again['result']['success'] ?? null ) );
	d10_check( 'S2 同一嘗試的凍結金額不變（500）', 500 === ( D10::detail( 2 )['ys_jkopay_amount'] ?? null ) );

	d10_expire( 2 );
	$b    = d10_repay( 2 );
	$paid = d10_pay( 2, $b );
	$all  = D10::calls( '/platform/entry' );
	$last = (array) ( end( $all )['payload'] ?? [] );
	d10_check( 'S2 重付用新號送新金額，街口接受',
		d10_ok( $paid )
		&& 450 === ( $last['final_price'] ?? null )
		&& ( $last['platform_order_id'] ?? null ) === d10_number( 2, $b['operation_key'] ) );
	d10_check( 'S2 重付後凍結金額＝新金額（450）', 450 === ( D10::detail( 2 )['ys_jkopay_amount'] ?? null ) );
} );

// =============================================================================
// S3：換嘗試時上一輪的回呼標記與付款網址清掉，舊號進 Core 歸檔與發號清單
// =============================================================================
d10_cell( 'S3 上一輪鍵清除與歸檔', static function (): void {
	D10::seed( 3 );
	$a = d10_checkout( 3 );
	d10_pay( 3, $a );
	$na     = d10_sent( 0 );
	$detail = D10::detail( 3 );
	// 上一輪收過的回呼標記（例如等待付款通知）。
	$detail['_ys_jkopay_trade_no']    = 'T-OLD-3';
	$detail['_ys_jkopay_last_status'] = 100;
	$detail['ys_jkopay_status_label'] = 'pending（等待付款）';
	$detail['ys_jkopay_callback_at']  = '2026-12-02 11:30:00';
	D10::set_detail( 3, $detail );
	d10_expire( 3 );
	$b = d10_repay( 3 );
	d10_pay( 3, $b );
	$nb = d10_sent( 1 );

	$detail  = D10::detail( 3 );
	$history = is_array( $detail['ys_payment_attempt_history'] ?? null ) ? $detail['ys_payment_attempt_history'] : [];
	$last    = [] !== $history ? (array) end( $history ) : [];
	d10_check( 'S3 Core 歸檔的上一輪欄位含舊號', '' !== $na && ( $last['fields']['ys_jkopay_platform_order_id'] ?? null ) === $na );
	d10_check( 'S3 上一輪的回呼標記全部不在根層',
		! array_key_exists( '_ys_jkopay_trade_no', $detail )
		&& ! array_key_exists( '_ys_jkopay_last_status', $detail )
		&& ! array_key_exists( 'ys_jkopay_status_label', $detail )
		&& ! array_key_exists( 'ys_jkopay_callback_at', $detail ) );
	d10_check( 'S3 根層付款網址屬於新號', $nb !== $na && str_ends_with( (string) ( $detail['ys_jkopay_payment_url'] ?? '' ), '/' . $nb ) );
	d10_check( 'S3 發號清單依序記下新舊號碼', ( $detail['_ys_jkopay_issued_numbers'] ?? null ) === [ $na, $nb ] );
} );

// =============================================================================
// S4／D10-R06：舊嘗試的付款通知
// =============================================================================
// 合併整合（12-05 定案：晚到成功照流程）：已驗章、金額等於訂單金額的舊嘗試付款成功交 Core 入帳，
// 不再只記遲到帳本；目前嘗試的號碼不變，實際付款的號碼與交易號記在同一句。之後別筆成功款是重複付款
// （兩筆訂單備註＋店家信，不自動退款）。原格的保護（不重複入帳、不覆寫已入帳的號碼與交易序號）照守。
d10_cell( 'S4 舊嘗試付款通知入帳', static function (): void {
	[ $na, $nb ] = d10_two_attempts( 4 );

	$r = d10_callback( d10_tx( $na, 0, 'TA4', '500' ) );
	$detail = D10::detail( 4 );
	d10_check( 'S4 舊號付款成功：回 200（不要求重送）', 200 === $r->get_status() );
	d10_check( 'S4 舊號付款成功：交 Core 入帳一次', 'processing' === D10::status( 4 ) && 1 === D10::paid_transitions( 4 ) );
	d10_check( 'S4 舊號付款成功：不記遲到帳本、沒有遲到付款事件', [] === D10::ledger( 4 ) && 0 === D10::events_for( 4, 'jkopay_late_payment' ) );
	d10_check( 'S4 舊號付款成功：目前嘗試的號碼不變；實際付款號碼、入帳交易號與交易序號欄同一句記下舊號那筆',
		( $detail['ys_jkopay_platform_order_id'] ?? null ) === $nb
		&& ( $detail['ys_jkopay_paid_platform_order_id'] ?? null ) === $na
		&& 'TA4' === ( $detail['_ys_jkopay_paid_trade_no'] ?? null )
		&& 'TA4' === D10::$rows[4]['gateway_trade_no'] );

	$again = d10_callback( d10_tx( $na, 0, 'TA4', '500' ) );
	d10_check( 'S4 舊號付款通知重送：200、冪等不再入帳、不記帳',
		200 === $again->get_status() && 1 === D10::paid_transitions( 4 ) && [] === D10::ledger( 4 ) );

	$failed  = d10_callback( d10_tx( $na, 100, 'TA4', '500' ) );
	$waiting = d10_callback( d10_tx( $na, 101, 'TA4', '500' ) );
	d10_check( 'S4 舊號付款失敗（100）／尚未付款（101）通知：不轉狀態',
		'stale_ignored' === d10_action( $failed ) && 'stale_ignored' === d10_action( $waiting ) && 'processing' === D10::status( 4 ) );

	$notes_before = count( is_array( D10::detail( 4 )['notes'] ?? null ) ? D10::detail( 4 )['notes'] : [] );
	$dup    = d10_callback( d10_tx( $nb, 0, 'TB4', '500' ) );
	$detail = D10::detail( 4 );
	d10_check( 'S4 舊號入帳後目前號碼另一筆付款成功：200、記重複付款（兩筆備註），不再入帳、不改入帳號碼與交易序號',
		200 === $dup->get_status() && 'recorded_duplicate' === d10_action( $dup )
		&& 1 === D10::paid_transitions( 4 ) && 'TA4' === D10::$rows[4]['gateway_trade_no']
		&& ( $detail['ys_jkopay_paid_platform_order_id'] ?? null ) === $na
		&& 1 === count( is_array( $detail['_ys_jkopay_duplicate_payments'] ?? null ) ? $detail['_ys_jkopay_duplicate_payments'] : [] )
		&& $notes_before + 2 === count( is_array( $detail['notes'] ?? null ) ? $detail['notes'] : [] ) );
} );

d10_cell( 'S4c 已入帳後舊號付款', static function (): void {
	[ $na, $nb ] = d10_two_attempts( 5 );
	d10_callback( d10_tx( $nb, 0, 'TB5', '500' ) );
	$late   = d10_callback( d10_tx( $na, 0, 'TA5', '500' ) );
	$detail = D10::detail( 5 );
	d10_check( 'S4c 已入帳後舊號付款：記重複付款、不覆寫交易序號與付款號碼、不再入帳',
		200 === $late->get_status()
		&& 'recorded_duplicate' === d10_action( $late )
		&& 'processing' === D10::status( 5 )
		&& 'TB5' === D10::$rows[5]['gateway_trade_no']
		&& ( $detail['ys_jkopay_paid_platform_order_id'] ?? null ) === $nb
		&& 1 === count( is_array( $detail['_ys_jkopay_duplicate_payments'] ?? null ) ? $detail['_ys_jkopay_duplicate_payments'] : [] )
		&& 1 === D10::paid_transitions( 5 ) );
} );

d10_cell( 'S4d 已結束訂單收到付款', static function (): void {
	[ $na, $nb ] = d10_two_attempts( 6 );
	d10_expire( 6, 'cancelled' );
	$first = d10_callback( d10_tx( $na, 0, 'TA6', '500' ) );
	$again = d10_callback( d10_tx( $na, 0, 'TA6', '500' ) );
	if ( d10_core_restores_closed() ) {
		d10_check( 'S4d 已取消訂單收到舊號付款（YS CART 3.0.4 起）：恢復成已付款一次、店家通知一次、不記遲到帳本；重送冪等',
			200 === $first->get_status() && 'mark_paid' === d10_action( $first ) && 200 === $again->get_status() && 'idempotent_noop' === d10_action( $again )
			&& d10_restored_once( 6, 'cancelled', 'TA6' ) );
		$other      = d10_callback( d10_tx( $nb, 0, 'TB6', '500' ) );
		$duplicates = D10::detail( 6 )['_ys_jkopay_duplicate_payments'] ?? null;
		d10_check( 'S4d 恢復後目前號碼另一筆付款成功（YS CART 3.0.4 起）：記一筆重複付款，不再入帳、不改入帳的交易',
			200 === $other->get_status() && 'recorded_duplicate' === d10_action( $other ) && is_array( $duplicates ) && 1 === count( $duplicates )
			&& d10_restored_once( 6, 'cancelled', 'TA6' ) );
		return;
	}
	// YS CART 3.0.4 以前：訂單結束後才收到的付款不改訂單，記帳並通知店家。
	$ta = count( array_filter( D10::$notices, static fn( array $n ): bool => 'TA6' === $n['transaction'] ) );
	d10_check( 'S4d 已取消訂單收到舊號付款：不改狀態、記帳、店家通知一次',
		'cancelled' === D10::status( 6 ) && 1 === count( D10::ledger( 6 ) ) && 1 === $ta );

	$current = d10_callback( d10_tx( $nb, 0, 'TB6', '500' ) );
	$tb      = count( array_filter( D10::$notices, static fn( array $n ): bool => 'TB6' === $n['transaction'] ) );
	$ledger  = D10::ledger( 6 );
	d10_check( 'S4d 已取消訂單收到目前號碼付款：不改狀態、記帳（lifecycle_rejected）、店家通知一次',
		'cancelled' === D10::status( 6 )
		&& 'payment_held' === d10_action( $current )
		&& 2 === count( $ledger )
		&& in_array( 'lifecycle_rejected', array_column( $ledger, 'reason' ), true )
		&& 1 === $tb );
} );

// =============================================================================
// D10-R07：重送冪等、入帳 CAS 前換嘗試
// =============================================================================
d10_cell( 'R07 重送與交錯', static function (): void {
	D10::seed( 7 );
	$a = d10_checkout( 7 );
	d10_pay( 7, $a );
	$na = d10_sent( 0 );
	d10_callback( d10_tx( $na, 0, 'TA7', '500' ) );
	$again = d10_callback( d10_tx( $na, 0, 'TA7', '500' ) );
	d10_check( 'R07 同一付款通知重送：冪等、只入帳一次',
		200 === $again->get_status() && 'processing' === D10::status( 7 ) && 1 === D10::paid_transitions( 7 ) && 'TA7' === D10::$rows[7]['gateway_trade_no'] );

	D10::seed( 8 );
	$c = d10_checkout( 8 );
	d10_pay( 8, $c );
	$nc    = d10_sent( 1 );
	$fired = false;
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$fired ): void {
		if ( $fired || 8 !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
			return;
		}
		$fired = true;
		// 分類之後、入帳 CAS 之前，顧客在另一個請求重付換了嘗試，新嘗試也已用同金額送出。
		d10_pay( 8, d10_repay( 8, D10::GATEWAY_ID, true ) );
	};
	$late   = d10_callback( d10_tx( $nc, 0, 'TC8', '500' ) );
	$ledger = D10::ledger( 8 );
	// 合併整合（晚到成功照流程）：Core 回 stale 後重讀判成舊嘗試，照舊嘗試的規則（核訂單金額）再交 Core 一次（只重來一次）。
	d10_check( 'R07 入帳 CAS 前換嘗試（新嘗試同金額已送出）：舊號付款照舊嘗試規則再交 Core、入帳一次',
		$fired && 3 === count( D10::calls( '/platform/entry' ) ) && 200 === $late->get_status() && 'processing' === D10::status( 8 ) && 1 === D10::paid_transitions( 8 )
		&& ( D10::detail( 8 )['ys_jkopay_paid_platform_order_id'] ?? null ) === $nc );
	d10_check( 'R07 入帳 CAS 前換嘗試：不記遲到帳本', [] === $ledger );

	d10_seed_legacy_inflight( 44 );
	$legacy_fired = false;
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$legacy_fired ): void {
		if ( $legacy_fired || 44 !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
			return;
		}
		$legacy_fired = true;
		d10_pay( 44, d10_repay( 44, D10::GATEWAY_ID, true ) );
	};
	$legacy = d10_callback( d10_tx( 'YS202612020044', 0, 'TL44', '500' ) );
	d10_check( 'R07 升級前舊格式號碼在入帳 CAS 前被換掉：照舊嘗試規則再交 Core、入帳一次、不記帳',
		$legacy_fired && 200 === $legacy->get_status() && 'processing' === D10::status( 44 ) && 1 === D10::paid_transitions( 44 )
		&& [] === D10::ledger( 44 ) );
} );

// =============================================================================
// D10-R08：欄位不合格一律不入帳
// =============================================================================
d10_cell( 'R08 付款通知欄位不合格', static function (): void {
	D10::seed( 9 );
	$a = d10_checkout( 9 );
	d10_pay( 9, $a );
	$na = d10_sent( 0 );

	$bad = d10_callback( d10_tx( $na, 'abc', 'TA9', '500' ) );
	d10_check( 'R08 status 非數字：422、不轉狀態', 422 === $bad->get_status() && 'pending' === D10::status( 9 ) );

	foreach ( [
		'invalid_final_price' => d10_tx( $na, 0, 'TA9', null ),
		'amount_mismatch'     => d10_tx( $na, 0, 'TA9', '450' ),
		'invalid_trade_no'    => d10_tx( $na, 0, '', '500' ),
		'currency_mismatch'   => d10_tx( $na, 0, 'TA9', '500', [ 'currency' => 'USD' ] ),
	] as $reason => $tx ) {
		$held = d10_callback( $tx );
		d10_check( "R08 {$reason}：不入帳、記帳待人工",
			'payment_held' === d10_action( $held )
			&& 'pending' === D10::status( 9 )
			&& in_array( $reason, array_column( D10::ledger( 9 ), 'reason' ), true ) );
	}
	$detail = D10::detail( 9 );
	d10_check( 'R08 不合格通知沒有碰交易序號欄與回呼標記',
		null === D10::$rows[9]['gateway_trade_no'] && ! array_key_exists( '_ys_jkopay_trade_no', $detail ) && ! array_key_exists( '_ys_jkopay_last_status', $detail ) );

	d10_callback( d10_tx( $na, '0', 'TA9', '500' ) );
	d10_check( 'R08 status 為數字字串 "0"、金額相符：照常入帳', 'processing' === D10::status( 9 ) && 'TA9' === D10::$rows[9]['gateway_trade_no'] );
} );

// =============================================================================
// D10-R05：付款通知比 Entry 回應先到
// =============================================================================
d10_cell( 'R05 回呼比 Entry 回應先到', static function (): void {
	D10::seed( 10 );
	$a = d10_checkout( 10 );
	D10::$on_http = static function ( string $path, array $payload ): void {
		if ( '/platform/entry' !== $path ) {
			return;
		}
		D10::$on_http = null;
		// 另一個請求（不在這次派送 context 內）。
		YSPaymentDispatch::with_context( '', 0, '', static fn() => d10_callback( d10_tx( (string) ( $payload['platform_order_id'] ?? '' ), 0, 'TA10', '500' ) ) );
	};
	d10_pay( 10, $a );
	$detail = D10::detail( 10 );
	d10_check( 'R05 先到的付款通知照常入帳', 'processing' === D10::status( 10 ) && 1 === D10::paid_transitions( 10 ) );
	d10_check( 'R05 晚到的 Entry 回應不覆寫已入帳的明細與交易序號',
		'TA10' === D10::$rows[10]['gateway_trade_no']
		&& 'TA10' === ( $detail['_ys_jkopay_trade_no'] ?? null )
		&& ! array_key_exists( 'ys_jkopay_payment_url', $detail ) );
} );

// =============================================================================
// D10-R04：送出前後的派送狀態與「結果不明」
// =============================================================================
d10_cell( 'R04 送出順序與結果不明', static function (): void {
	D10::seed( 11 );
	$a = d10_checkout( 11 );
	d10_pay( 11, $a );
	d10_check( 'R04 送出 Entry 的當下 Core 派送已是 submitted', YSPaymentDispatch::STATE_SUBMITTED === ( D10::$http[0]['dispatch_state'] ?? '' ) );

	$order_id = 30;
	foreach ( [
		'連線失敗（WP_Error）'     => [ new WP_Error( 'http_request_failed', 'timeout' ), true ],
		'HTTP 502'                 => [ [ 'code' => 502, 'body' => [ 'message' => 'bad gateway' ] ], true ],
		'101 Order is paid'        => [ [ 'body' => [ 'result' => '101', 'message' => 'Order is paid', 'result_object' => null ] ], true ],
		'999 Internal Error'       => [ [ 'body' => [ 'result' => '999', 'message' => 'Internal Error', 'result_object' => null ] ], true ],
		'200 同號已建單但內容不同' => [ [ 'body' => [ 'result' => '200', 'message' => 'Order has been used as entry but they do not match with each others', 'result_object' => null ] ], true ],
		'200 參數錯誤'             => [ [ 'body' => [ 'result' => '200', 'message' => 'Bad parameters', 'result_object' => null ] ], false ],
	] as $label => [ $reply, $expect ] ) {
		$order_id++;
		D10::seed( $order_id );
		$d = d10_checkout( $order_id );
		D10::$jko_script['/platform/entry'] = [ $reply ];
		$res   = d10_pay( $order_id, $d );
		$state = $expect ? YSPaymentDispatch::STATE_INDETERMINATE : YSPaymentDispatch::STATE_TERMINAL;
		d10_check( "R04 Entry {$label}：indeterminate=" . ( $expect ? 'true' : 'false' ) . '、派送 ' . $state,
			false === ( $res['result']['success'] ?? null ) && $expect === ( $res['result']['indeterminate'] ?? null ) && $state === $res['state'] );
	}

	$before = count( D10::calls( '/platform/entry' ) );
	D10::seed( 40 );
	$d   = d10_checkout( 40 );
	$res = d10_pay( 40, $d, false );
	d10_check( 'R04 沒有 Core 派送 context：不送 Entry', $before === count( D10::calls( '/platform/entry' ) ) && false === ( $res['result']['success'] ?? null ) );

	D10::seed( 41 );
	$d = d10_checkout( 41 );
	D10::$update_hooks[] = static fn( int $id, array $set, string $sql ): ?string =>
		41 === $id && 'transition_with_detail' !== $sql && array_key_exists( 'gateway_id', $set ) ? 'fail' : null;
	$res = d10_pay( 41, $d );
	d10_check( 'R04 號碼綁定寫入失敗：不送 Entry、派送收尾', $before === count( D10::calls( '/platform/entry' ) ) && false === ( $res['result']['success'] ?? null ) && YSPaymentDispatch::STATE_TERMINAL === $res['state'] );

	D10::seed( 42 );
	$d      = d10_checkout( 42 );
	$writes = 0;
	D10::$update_hooks[] = static function ( int $id, array $set, string $sql ) use ( &$writes ): ?string {
		if ( 42 !== $id || 'transition_with_detail' === $sql ) {
			return null;
		}
		$writes++;
		return 2 === $writes ? 'fail' : null; // 第 1 句是號碼綁定、第 2 句是標成 submitted。
	};
	$res = d10_pay( 42, $d );
	d10_check( 'R04 派送標成 submitted 失敗：不送 Entry', $before === count( D10::calls( '/platform/entry' ) ) && false === ( $res['result']['success'] ?? null ) );
} );

// =============================================================================
// S5／D10-R09：不屬於這張訂單或格式不合的號碼
// =============================================================================
d10_cell( 'S5 跨站與格式不合的號碼', static function (): void {
	D10::seed( 15 );
	$a = d10_checkout( 15 );
	d10_pay( 15, $a );
	$writes  = count( D10::$writes );
	$updates = count( D10::$order_updates );
	$foreign = 'YSJ15A' . strtoupper( substr( hash( 'sha256', 'another-site-attempt' ), 0, 16 ) );
	$r       = d10_callback( d10_tx( $foreign, 0, 'TX15', '500' ) );
	$detail  = D10::detail( 15 );
	// 合併整合（付款一定留紀錄）：號碼不屬於這張單任何嘗試的已驗章成功款不入帳、不改訂單、不記遲到帳本（帳本裡的號碼之後會被認成舊嘗試），
	// 改留成功觀測與一筆訂單事件（jkopay_paid_not_settled）給店家核對；事件寫成才回 200。
	d10_check( 'S5 別站同訂單 ID 的新格式號碼：不入帳、不改訂單欄、不記帳；留成功觀測與訂單事件、回 200',
		200 === $r->get_status() && 'recorded_unsettled' === d10_action( $r ) && 'pending' === D10::status( 15 ) && $updates === count( D10::$order_updates ) && [] === D10::ledger( 15 )
		&& 1 === D10::events_for( 15, 'jkopay_paid_not_settled' ) && is_array( $detail['_ys_jkopay_success_observations'] ?? null )
		&& ! array_key_exists( '_ys_jkopay_trade_no', $detail ) && ! array_key_exists( 'ys_jkopay_paid_platform_order_id', $detail ) );
	$writes = count( D10::$writes );

	$missing = 'YSJ999A' . strtoupper( substr( hash( 'sha256', 'no-such-order' ), 0, 16 ) );
	$r       = d10_callback( d10_tx( $missing, 0, 'TX999', '500' ) );
	// 合併整合：付款成功找不到訂單回 500＋CRITICAL，讓街口重送（成功款要留得下紀錄）；不寫入任何訂單。
	d10_check( 'S5 號碼指向不存在的訂單：付款成功回 500 要求重送、不寫入', 500 === $r->get_status() && $writes === count( D10::$writes ) );

	D10::seed( 16 );
	$b = d10_checkout( 16 );
	d10_pay( 16, $b );
	$r      = d10_callback( d10_tx( 'YS202612020016', 0, 'TL16', '500' ) );
	$ledger = D10::ledger( 16 );
	// 商城單號可找到訂單，只有曾儲存為街口付款編號時才能入帳。
	d10_check( 'S5 未送過的商城單號只留待核事件，目前號碼與待付款狀態不變',
		200 === $r->get_status() && 'recorded_unsettled' === d10_action( $r ) && 'pending' === D10::status( 16 )
		&& 0 === D10::paid_transitions( 16 ) && [] === $ledger
		&& ( D10::detail( 16 )['ys_jkopay_platform_order_id'] ?? null ) === d10_sent( 1 ) );

	foreach ( [
		'含逗號'   => 'YSJ15A0000000000000000,YSJ16A0000000000000000',
		'超過 60 字' => str_repeat( 'A', 61 ),
		'不是字串' => 15,
	] as $label => $value ) {
		$r = d10_callback( [ 'platform_order_id' => $value, 'status' => 0, 'tradeNo' => 'TM15', 'final_price' => '500', 'currency' => 'TWD' ] );
		d10_check( "S5 platform_order_id {$label}：400、不轉狀態", 400 === $r->get_status() && 'pending' === D10::status( 15 ) );
	}
} );

// =============================================================================
// D10-R10：升級前的舊格式號碼、歸檔滑出 Core 歷史
// =============================================================================
d10_cell( 'R10 舊格式號碼與長歷史', static function (): void {
	d10_seed_legacy_inflight( 17 );
	d10_callback( d10_tx( 'YS202612020017', 0, 'TL17', '500' ) );
	d10_check( 'R10 升級前在途、仍是目前嘗試的舊格式號碼：照常入帳', 'processing' === D10::status( 17 ) && 'TL17' === D10::$rows[17]['gateway_trade_no'] );

	d10_seed_legacy_inflight( 18 );
	d10_expire( 18 );
	$p = d10_repay( 18, 'ys_ec_payuni_credit' );
	$r = d10_callback( d10_tx( 'YS202612020018', 0, 'TL18', '500' ) );
	// 合併整合（顧客改選其他付款方式、訂單還沒付款時先前的街口款仍交 Core 入帳）：付款方式改回街口、交易序號欄寫入這筆，之後退款走街口。
	d10_check( 'R10 改用其他閘道後舊格式號碼付款：入帳一次、付款方式改回街口、交易序號欄寫入、不記帳',
		$p['ok'] && 200 === $r->get_status() && 'processing' === D10::status( 18 ) && 1 === D10::paid_transitions( 18 ) && [] === D10::ledger( 18 )
		&& 'TL18' === D10::$rows[18]['gateway_trade_no'] && D10::GATEWAY_ID === D10::$rows[18]['gateway_id'] && D10::GATEWAY_ID === D10::$rows[18]['payment_method'] );

	D10::seed( 19 );
	$a = d10_checkout( 19 );
	d10_pay( 19, $a );
	$na = d10_sent( 0 );
	for ( $i = 0; $i < 11; $i++ ) {
		d10_expire( 19 );
		$next = d10_repay( 19 );
		d10_pay( 19, $next );
	}
	$history    = (array) ( D10::detail( 19 )['ys_payment_attempt_history'] ?? [] );
	$in_history = false;
	foreach ( $history as $entry ) {
		if ( is_array( $entry ) && ( $entry['fields']['ys_jkopay_platform_order_id'] ?? null ) === $na ) {
			$in_history = true;
		}
	}
	$r = d10_callback( d10_tx( $na, 0, 'TA19', '500' ) );
	// 合併整合：滑出 Core 歷史的舊號仍由發號清單認得是這張單的舊嘗試（不是不認得的號碼），照晚到成功入帳。
	d10_check( 'R10 舊號滑出 Core 嘗試歷史（只留 10 筆）後付款：仍認得是舊嘗試、入帳一次、記下實際付款號碼',
		! $in_history && 10 === count( $history ) && 200 === $r->get_status() && 'processing' === D10::status( 19 ) && 1 === D10::paid_transitions( 19 )
		&& [] === D10::ledger( 19 ) && ( D10::detail( 19 )['ys_jkopay_paid_platform_order_id'] ?? null ) === $na );
} );

// =============================================================================
// D10-R11：退款只用實際入帳的號碼
// =============================================================================
d10_cell( 'R11 退款號碼', static function (): void {
	[ , $nb ] = d10_two_attempts( 20 );
	d10_callback( d10_tx( $nb, 0, 'TB20', '500' ) );
	$gateway = new YSJkopayGateway();
	$first   = $gateway->process_refund( 20, 100.0, '退款', [ 'refund_request_id' => 'req-20-1' ] );
	$refunds = D10::calls( '/platform/refund' );
	d10_check( 'R11 退款送實際付款成功的號碼', true === ( $first['success'] ?? null ) && 1 === count( $refunds ) && ( $refunds[0]['payload']['platform_order_id'] ?? null ) === $nb );
	$gateway->process_refund( 20, 100.0, '退款', [ 'refund_request_id' => 'req-20-1' ] );
	$refunds = D10::calls( '/platform/refund' );
	d10_check( 'R11 同一退款請求重試沿用同一個 refund_order_id',
		2 === count( $refunds ) && '' !== (string) ( $refunds[0]['payload']['refund_order_id'] ?? '' )
		&& ( $refunds[0]['payload']['refund_order_id'] ?? null ) === ( $refunds[1]['payload']['refund_order_id'] ?? null ) );

	D10::seed( 21, [ 'status' => 'processing', 'gateway_id' => D10::GATEWAY_ID ] );
	$none = $gateway->process_refund( 21, 100.0, '退款', [ 'refund_request_id' => 'req-21-1' ] );
	d10_check( 'R11 沒有街口號碼時不退回商城單號', false === ( $none['success'] ?? null ) && 'rejected_terminal' === ( $none['outcome'] ?? null ) && 2 === count( D10::calls( '/platform/refund' ) ) );

	D10::seed( 28, [
		'status'         => 'processing',
		'gateway_id'     => D10::GATEWAY_ID,
		'payment_detail' => json_encode( [
			'ys_jkopay_paid_platform_order_id' => 'YSJ28APAIDAAAAAAAAAAAA',
			'ys_jkopay_platform_order_id'      => 'YSJ28ACURRENTBBBBBBBBB',
		] ),
	] );
	$gateway->process_refund( 28, 100.0, '退款', [ 'refund_request_id' => 'req-28-1' ] );
	$refunds = D10::calls( '/platform/refund' );
	d10_check( 'R11 付款號碼優先於目前嘗試的號碼', 'YSJ28APAIDAAAAAAAAAAAA' === ( end( $refunds )['payload']['platform_order_id'] ?? null ) );
} );

// =============================================================================
// D10-R07／R08（主動查詢）：只認目前嘗試、同號唯一、狀態 0、金額相符
// =============================================================================
d10_cell( 'REC 主動查詢對帳', static function (): void {
	D10::seed( 22, [
		'gateway_id'     => 'ys_ec_payuni_credit',
		'payment_method' => 'ys_ec_payuni_credit',
		'payment_detail' => json_encode( [ 'ys_jkopay_platform_order_id' => 'YSJ22A0123456789ABCDEF' ] ),
	] );
	$reconciler = new YSJkopayPaymentReconciler();
	d10_check( 'REC1 已改用其他閘道的訂單：街口對帳器不認領', false === $reconciler->supports( YSOrder::find( 22 ) ) );

	D10::seed( 23 );
	d10_pay( 23, d10_checkout( 23 ) );
	$n23 = d10_sent( 0 );
	d10_inquiry( [ [ 'platform_order_id' => $n23, 'status' => 0, 'tradeNo' => 'TQ23', 'currency' => 'TWD', 'final_price' => '500' ] ] );
	$out = d10_reconcile( 23 );
	d10_check( 'REC2 查詢確認目前嘗試已付款：入帳', 'paid' === $out['action'] && 'processing' === D10::status( 23 ) );
	d10_check( 'REC2 查詢以 GET platform_order_ids 送目前嘗試的號碼', 'GET' === ( D10::calls( '/platform/inquiry' )[0]['payload']['method'] ?? null )
		&& ( D10::calls( '/platform/inquiry' )[0]['payload']['platform_order_ids'] ?? null ) === $n23 );

	D10::seed( 24 );
	d10_pay( 24, d10_checkout( 24 ) );
	$n24 = d10_sent( 1 );
	d10_inquiry( [ [ 'platform_order_id' => $n24, 'status' => 101, 'tradeNo' => '', 'currency' => 'TWD', 'final_price' => '500' ] ] );
	$out = d10_reconcile( 24 );
	d10_check( 'REC3 查詢回尚未付款（101）：hold，不判失敗', 'hold' === $out['action'] && 'pending' === D10::status( 24 ) );

	D10::seed( 25 );
	d10_pay( 25, d10_checkout( 25 ) );
	$n25 = d10_sent( 2 );
	d10_inquiry( [
		[ 'platform_order_id' => $n25, 'status' => 0, 'tradeNo' => 'TQ25A', 'currency' => 'TWD', 'final_price' => '200' ],
		[ 'platform_order_id' => $n25, 'status' => 0, 'tradeNo' => 'TQ25B', 'currency' => 'TWD', 'final_price' => '300' ],
	] );
	$split = d10_reconcile( 25 );
	d10_inquiry( [
		[ 'platform_order_id' => $n25, 'status' => 0, 'tradeNo' => 'TQ25D', 'currency' => 'TWD', 'final_price' => '500' ],
		[ 'platform_order_id' => $n25, 'status' => 0, 'tradeNo' => 'TQ25E', 'currency' => 'TWD', 'final_price' => '500' ],
	] );
	$duplicate = d10_reconcile( 25 );
	d10_inquiry( [ [ 'platform_order_id' => 'YSJ25AFFFFFFFFFFFFFFFF', 'status' => 0, 'tradeNo' => 'TQ25C', 'currency' => 'TWD', 'final_price' => '500' ] ] );
	$borrowed = d10_reconcile( 25 );
	d10_check( 'REC4 同號多列（拆成兩筆湊足金額、兩筆各自足額）、只有別的號碼：hold',
		'hold' === $split['action'] && 'hold' === $duplicate['action'] && 'hold' === $borrowed['action'] && 'pending' === D10::status( 25 ) );

	D10::seed( 26 );
	d10_pay( 26, d10_checkout( 26 ) );
	$n26 = d10_sent( 3 );
	d10_inquiry( [ [ 'platform_order_id' => $n26, 'status' => 0, 'tradeNo' => 'TQ26', 'currency' => 'TWD', 'final_price' => '450' ] ] );
	$amount = d10_reconcile( 26 );
	$detail = D10::detail( 26 );
	$detail['_ys_jkopay_trade_no'] = 'TX26';
	D10::set_detail( 26, $detail );
	d10_inquiry( [ [ 'platform_order_id' => $n26, 'status' => 0, 'tradeNo' => 'TY26', 'currency' => 'TWD', 'final_price' => '500' ] ] );
	$trade = d10_reconcile( 26 );
	d10_check( 'REC5 金額不符、交易序號與已記錄的不同：hold', 'hold' === $amount['action'] && 'hold' === $trade['action'] && 'pending' === D10::status( 26 ) );

	D10::seed( 27 );
	d10_pay( 27, d10_checkout( 27 ) );
	$n27 = d10_sent( 4 );
	d10_expire( 27 );
	d10_repay( 27 );
	d10_inquiry( [ [ 'platform_order_id' => $n27, 'status' => 0, 'tradeNo' => 'TQ27', 'currency' => 'TWD', 'final_price' => '500' ] ] );
	$stale = d10_reconcile( 27 );
	d10_check( 'REC6 重付換嘗試、新號還沒送出：不拿舊號查詢入帳', 'paid' !== $stale['action'] && 'pending' === D10::status( 27 ) && 0 === D10::paid_transitions( 27 ) );
} );

// =============================================================================
// 重付歸檔 hook 與原始碼契約
// =============================================================================
d10_cell( 'HIST 重付歸檔 hook', static function (): void {
	$keys  = apply_filters( 'ys_ec_repay_attempt_history_keys', [], 'ys_ec_jkopay', 'ys_ec_payuni_credit', 1 );
	$other = apply_filters( 'ys_ec_repay_attempt_history_keys', [], 'ys_ec_payuni_credit', 'ys_ec_jkopay', 1 );
	d10_check( 'HIST1 上一次是街口：交出號碼、operation key、金額給 Core 歸檔',
		is_array( $keys )
		&& in_array( 'ys_jkopay_platform_order_id', $keys, true )
		&& in_array( 'ys_jkopay_operation_key', $keys, true )
		&& in_array( 'ys_jkopay_amount', $keys, true ) );
	d10_check( 'HIST1 上一次不是街口：不貢獻任何鍵', [] === $other );
} );

d10_cell( 'SRC 原始碼契約', static function (): void {
	$read       = static fn( string $rel ): string => is_file( D10::$plugin_root . '/' . $rel ) ? (string) file_get_contents( D10::$plugin_root . '/' . $rel ) : '';
	$attempt    = $read( 'src/Gateway/Jkopay/YSJkopayPaymentAttempt.php' );
	$handler    = $read( 'src/Gateway/Jkopay/YSJkopayWebhookHandler.php' );
	$controller = $read( 'src/Api/YSJkopayCallbackController.php' );
	$gateway    = $read( 'src/Gateway/Jkopay/YSJkopayGateway.php' );
	$no_time_lock = static fn( string $code ): bool => ! str_contains( $code, '_transient(' ) && ! str_contains( $code, 'strtotime(' );
	d10_check( 'SRC1 歸屬判斷沒有時間鎖或 transient（付款嘗試類別存在）', '' !== $attempt && $no_time_lock( $attempt ) && $no_time_lock( $handler ) && $no_time_lock( $controller ) );
	d10_check( 'SRC2 付款流程不再整包寫回明細（YSOrder::update 只留給退款憑證）', 1 === substr_count( $gateway, 'YSOrder::update(' ) );
	d10_check( 'SRC3 回呼不從 extra_info 退回商城單號', '' !== $controller && ! str_contains( $controller, "['extra_info']" ) );
} );

echo "\nREGRESSION d10_attempt_binding_behavior PASS={$d10_pass} FAIL={$d10_fail}\n";
exit( $d10_fail > 0 ? 1 : 0 );
