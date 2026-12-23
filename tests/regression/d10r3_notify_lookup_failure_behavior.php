<?php
/**
 * 付款通知讀單的查詢失敗，不得當成「找不到訂單」回 200。
 *
 *   - J-OUTER-ERROR：controller 第一次讀單的查詢失敗或丟例外 → 回 500 讓街口重送，訂單列一個位元組都不寫，留 error log；
 *     排除故障後同一則通知重送 → 200、入帳一次。新格式號碼（find）、舊格式號碼（find_by_number）、丟例外各一格。
 *   - 查無正控：查詢成功、零列（訂單真的不存在）→ 非付款成功的通知照具名政策回 200「order not found, no retry」；
 *     另外：付款成功通知除了原本的 warning，再記一筆結構化 error log（街口交易序號、號碼、狀態、金額），
 *     不帶簽章、原始 body 或金鑰；不新增後台通知。非付款成功的通知維持只有 warning。
 *     合併整合：付款成功通知找不到訂單改回 500 要求重送，error log 以「CRITICAL:」開頭。
 *   - J-INNER-ERROR：外層讀到單、handler 重新讀單讀不到（或丟例外）→ 回 500；重送入帳一次。
 *   - Core 回 stale 之後 handler 重讀讀不到 → 回 500（不記成「歸屬不明」）；重送後照常分類（合併整合後：舊嘗試入帳一次、不記帳）。
 *   - J-OLD-WRITE（入帳那一句寫入失敗）掛在 d10r2_attempt_settlement_behavior 的 X20。
 *
 * 用法：
 *   php -n -d sys_temp_dir=<暫存目錄> tests/regression/d10r3_notify_lookup_failure_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束：Core 不在本 repo 內。
 *
 * 讀單故障注入在夾具的 YSOrder 替身（D10::$read_faults）：照真 Core 的 $wpdb->get_row，每讀一次先清 last_error；
 * 'fail' 回 null 並留下 last_error，'throw' 丟例外。替身也照真 Core find() 把讀到的 null 留在請求內快取、forget() 才清。
 * 真的資料庫錯誤碼、連線中斷、替換 $wpdb 的 db.php 都沒有跑。
 * 輸出只印固定文字，不印號碼或亂數，讓 stdout SHA256 可以跨樹比對。
 */

declare( strict_types = 1 );

use YangSheep\YSCartJkopay\Plugin;

$r3_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$r3_options = is_array( $r3_options ) ? $r3_options : [];
$GLOBALS['d10_core_root']   = is_string( $r3_options['core-root'] ?? null ) ? $r3_options['core-root'] : '';
$GLOBALS['d10_plugin_root'] = is_string( $r3_options['plugin-root'] ?? null ) ? $r3_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
	echo "SKIP d10r3_notify_lookup_failure_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}

require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

$r3_pass = 0;
$r3_fail = 0;

function r3_check( string $label, bool $ok ): void {
	global $r3_pass, $r3_fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$r3_pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$r3_fail++;
}

/** 每格從乾淨狀態開始，並照外掛真實的載入路徑註冊 hook。 */
function r3_cell( string $name, callable $body ): void {
	echo "## {$name}\n";
	D10::reset();
	if ( class_exists( Plugin::class ) ) {
		Plugin::instance()->init();
	}
	try {
		$body();
	} catch ( \Throwable $error ) {
		r3_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
	}
}

/** 建單、第一次街口嘗試送出；回這次嘗試綁定的號碼。 */
function r3_first( int $order_id ): string {
	D10::seed( $order_id );
	d10_pay( $order_id, d10_checkout( $order_id ) );
	return (string) ( D10::detail( $order_id )['ys_jkopay_platform_order_id'] ?? '' );
}

/**
 * 送一則簽章正確的通知；$faults 是 YSOrder 讀取故障佇列（每讀一次取一個，null＝正常）。
 *
 * @return array{http:?int,action:string,code_msg:string,thrown:string,reads:list<array<string,mixed>>}
 */
function r3_send( array $tx, array $faults = [] ): array {
	D10::$read_faults = $faults;
	D10::$reads       = [];
	$out              = [ 'http' => null, 'action' => '', 'code_msg' => '', 'thrown' => '', 'reads' => [] ];
	try {
		$response        = d10_callback( $tx );
		$data            = $response->get_data();
		$out['http']     = $response->get_status();
		$out['action']   = is_array( $data ) ? (string) ( $data['action'] ?? '' ) : '';
		$out['code_msg'] = is_array( $data ) ? (string) ( $data['code_msg'] ?? '' ) : '';
	} catch ( \Throwable $error ) {
		$out['thrown'] = get_class( $error );
	}
	$out['reads']     = D10::$reads;
	D10::$read_faults = [];
	return $out;
}

/** 失敗的那一次：不是 200、沒有入帳、沒有帳本、訂單列（明細、交易序號欄）一個位元組都沒被寫。 */
function r3_untouched( array $r, int $order_id, string $raw_before, int $writes_before ): bool {
	return 200 !== $r['http'] && 'pending' === D10::status( $order_id ) && 0 === D10::paid_transitions( $order_id )
		&& [] === D10::ledger( $order_id ) && $raw_before === D10::$rows[ $order_id ]['payment_detail']
		&& $writes_before === count( D10::$writes ) && '' === (string) ( D10::$rows[ $order_id ]['gateway_trade_no'] ?? '' );
}

/** @return list<array<string,mixed>> jkopay_webhook 通道指定等級、訊息含指定字樣的 log。 */
function r3_logs( string $level, string $needle ): array {
	return array_values( array_filter(
		D10::$logs,
		static fn( array $l ): bool => $level === $l['level'] && 'jkopay_webhook' === $l['channel'] && str_contains( (string) $l['message'], $needle )
	) );
}

/** @return list<array<string,mixed>> 實際查詢的讀單（快取命中不算；只有實際查詢會吃 D10::$read_faults）。 */
function r3_real_reads( array $reads ): array {
	return array_values( array_filter(
		$reads,
		static fn( array $read ): bool => ! in_array( $read['effect'] ?? '', [ 'cached_null', 'cached_row' ], true )
	) );
}

function r3_paid_once( array $r, int $order_id ): bool {
	return 200 === $r['http'] && 'mark_paid' === $r['action'] && 'processing' === D10::status( $order_id ) && 1 === D10::paid_transitions( $order_id );
}

// =============================================================================
// J-OUTER-ERROR：controller 第一次讀單的查詢失敗
// =============================================================================
r3_cell( 'J-OUTER-ERROR 外層讀單失敗', static function (): void {
	// 新格式號碼（YSJ{訂單 ID}A…）：用號碼裡的訂單 ID 讀單（find）。
	$n      = r3_first( 501 );
	$raw    = D10::$rows[501]['payment_detail'];
	$writes = count( D10::$writes );
	$r      = r3_send( d10_tx( $n, 0, 'TLF501', '500' ), [ 'fail' ] );
	r3_check( 'J-OUTER-ERROR 新格式號碼、讀單查詢失敗：回 500（讀單暫時失敗），不入帳、沒有帳本、訂單列沒有被寫',
		500 === $r['http'] && 'Order lookup temporarily failed' === $r['code_msg'] && r3_untouched( $r, 501, $raw, $writes ) );
	r3_check( 'J-OUTER-ERROR 新格式號碼：只讀了那一次（find）就停，沒有進 handler',
		1 === count( $r['reads'] ) && 'find' === ( $r['reads'][0]['via'] ?? '' ) && 'fail' === ( $r['reads'][0]['effect'] ?? '' ) );
	$logged = r3_logs( 'error', '讀取訂單失敗' );
	r3_check( 'J-OUTER-ERROR 新格式號碼：留下一筆 error log（帶號碼），沒有記成找不到訂單',
		1 === count( $logged ) && $n === ( $logged[0]['context']['platform_order_id'] ?? null ) && [] === r3_logs( 'warning', '找不到對應訂單' ) );
	$again = r3_send( d10_tx( $n, 0, 'TLF501', '500' ) );
	r3_check( 'J-OUTER-ERROR 新格式號碼：排除故障後同一則通知重送，200、入帳一次、交易序號在入帳時寫入',
		r3_paid_once( $again, 501 ) && 'TLF501' === (string) D10::$rows[501]['gateway_trade_no'] );
	// 真 Core 的 find() 會把上一次讀到的 null 留在請求內快取；controller 讀單前先 forget，重送時真的重新查詢。
	r3_check( 'J-OUTER-ERROR 新格式號碼：同一行程裡重送時重新查詢，不吃上一次失敗留在快取裡的 null',
		'find' === ( $again['reads'][0]['via'] ?? '' ) && 'ok' === ( $again['reads'][0]['effect'] ?? '' ) );

	// 舊格式號碼（升級前在途，號碼＝商城單號）：用商城單號讀單（find_by_number）。
	d10_seed_legacy_inflight( 502 );
	$legacy = substr( (string) D10::$rows[502]['order_number'], 0, 32 );
	$raw    = D10::$rows[502]['payment_detail'];
	$writes = count( D10::$writes );
	$r      = r3_send( d10_tx( $legacy, 0, 'TLF502', '500' ), [ 'fail' ] );
	r3_check( 'J-OUTER-ERROR 舊格式號碼、讀單查詢失敗：回 500，不入帳、沒有帳本、訂單列沒有被寫',
		500 === $r['http'] && r3_untouched( $r, 502, $raw, $writes )
		&& 1 === count( $r['reads'] ) && 'find_by_number' === ( $r['reads'][0]['via'] ?? '' ) );
	$again = r3_send( d10_tx( $legacy, 0, 'TLF502', '500' ) );
	r3_check( 'J-OUTER-ERROR 舊格式號碼：重送後 200、入帳一次', r3_paid_once( $again, 502 ) );

	// 讀單丟例外：要收成受控的 500，不能讓例外外逸成致命錯誤頁。
	$n      = r3_first( 503 );
	$raw    = D10::$rows[503]['payment_detail'];
	$writes = count( D10::$writes );
	D10::$logs = [];
	$r      = r3_send( d10_tx( $n, 0, 'TLF503', '500' ), [ 'throw' ] );
	r3_check( 'J-OUTER-ERROR 讀單丟例外：回受控的 500（例外沒有外逸），不入帳、訂單列沒有被寫、留 error log',
		'' === $r['thrown'] && 500 === $r['http'] && 'Order lookup temporarily failed' === $r['code_msg']
		&& r3_untouched( $r, 503, $raw, $writes ) && 1 === count( r3_logs( 'error', '讀取訂單失敗' ) ) );
	$again = r3_send( d10_tx( $n, 0, 'TLF503', '500' ) );
	r3_check( 'J-OUTER-ERROR 讀單丟例外：重送後 200、入帳一次', r3_paid_once( $again, 503 ) );
} );

// =============================================================================
// 查無正控：查詢成功、零列（訂單真的不存在）→ 具名政策 200；另記結構化 error log（S14）
// =============================================================================
r3_cell( '查無正控 訂單真的不存在', static function (): void {
	r3_first( 504 );
	$writes = count( D10::$writes );
	$cases  = [
		'新格式號碼（訂單 ID 不存在）' => [ 'YSJ999A0123456789ABCDEF', 'TLF999', 'find' ],
		'舊格式號碼（沒有這個商城單號）'  => [ 'YS2026120299999', 'TLF998', 'find_by_number' ],
	];
	foreach ( $cases as $name => [ $number, $trade, $via ] ) {
		D10::$logs = [];
		$tx   = d10_tx( $number, 0, $trade, '500' );
		$body = (string) json_encode( [ 'transaction' => $tx ] );
		$sig  = hash_hmac( 'sha256', $body, D10::SECRET );
		$r    = r3_send( $tx );
		// 合併整合（付款成功要留下紀錄）：付款成功通知找不到訂單改回 500 讓街口重送，重送期間訂單讀得到就照常入帳；
		// 非付款成功的通知仍照具名政策回 200（見本格最後一則）。
		r3_check( "查無正控 {$name}：查詢成功、零列的付款成功通知回 500 要求重送，沒有寫入任何訂單",
			500 === $r['http'] && 'Payment observation cannot be recorded' === $r['code_msg'] && $writes === count( D10::$writes )
			&& 1 === count( $r['reads'] ) && $via === ( $r['reads'][0]['via'] ?? '' ) && 'ok' === ( $r['reads'][0]['effect'] ?? '' )
			&& 0 === D10::paid_transitions( 504 ) );
		$warned = r3_logs( 'warning', '找不到對應訂單' );
		$errors = r3_logs( 'error', '付款成功通知找不到對應訂單' );
		$ctx    = $errors[0]['context'] ?? null;
		// 1.1.11：查無的 CRITICAL 另帶原因碼 reason；查詢成功、零列＝no_row（新舊格式號碼都一樣）。
		r3_check( "查無正控 {$name}：保留原本的 warning，另記一筆結構化 CRITICAL error log（街口交易序號、號碼、狀態、金額、原因碼）",
			1 === count( $warned ) && 1 === count( $errors ) && is_array( $ctx )
			&& str_starts_with( (string) ( $errors[0]['message'] ?? '' ), 'CRITICAL:' )
			&& [ 'final_price', 'parsed_order_id', 'platform_order_id', 'reason', 'status', 'trade_no' ] === ( static function ( array $keys ): array { sort( $keys ); return $keys; } )( array_keys( $ctx ) )
			&& $number === $ctx['platform_order_id'] && $trade === $ctx['trade_no'] && 0 === $ctx['status'] && '500' === $ctx['final_price'] && 'no_row' === $ctx['reason'] );
		$dump = (string) json_encode( D10::$logs, JSON_UNESCAPED_UNICODE );
		r3_check( "查無正控 {$name}：log 不含簽章、原始 body 或金鑰",
			! str_contains( $dump, $sig ) && ! str_contains( $dump, D10::SECRET ) && ! str_contains( $dump, '"transaction"' )
			&& ! str_contains( $dump, 'api-fixture-not-real' ) );
	}
	// 號碼與交易序號是街口送來的字：結構化 log 只收有界的純量，超長的截斷。
	D10::$logs = [];
	$r = r3_send( d10_tx( 'YSJ998A0123456789ABCDEF', 0, str_repeat( 'T', 200 ), [ 'nested' => 'x' ] ) );
	$errors = r3_logs( 'error', '付款成功通知找不到對應訂單' );
	$ctx    = $errors[0]['context'] ?? [];
	r3_check( '查無正控：交易序號超長、金額不是純量時，log 只留有界的純量（交易序號截到 64 字、金額記空字串）',
		500 === $r['http'] && 1 === count( $errors ) && 64 === strlen( (string) ( $ctx['trade_no'] ?? '' ) ) && '' === ( $ctx['final_price'] ?? null ) );
	// 不是付款成功的通知（例如 101 付款失敗）找不到訂單：沒有錢要對，維持只有 warning。
	D10::$logs = [];
	$r = r3_send( d10_tx( 'YSJ997A0123456789ABCDEF', 101, 'TLF997', '500' ) );
	r3_check( '查無正控：付款失敗通知找不到訂單，200、只有 warning，不記付款成功那筆 error log',
		200 === $r['http'] && 'order not found, no retry' === $r['action'] && 1 === count( r3_logs( 'warning', '找不到對應訂單' ) )
		&& [] === r3_logs( 'error', '付款成功通知找不到對應訂單' ) );
} );

// =============================================================================
// J-INNER-ERROR：外層讀到單，handler 重新讀單讀不到
// =============================================================================
r3_cell( 'J-INNER-ERROR 內層重讀失敗', static function (): void {
	$n      = r3_first( 505 );
	$raw    = D10::$rows[505]['payment_detail'];
	$writes = count( D10::$writes );
	$r      = r3_send( d10_tx( $n, 0, 'TLF505', '500' ), [ null, 'fail' ] );
	r3_check( 'J-INNER-ERROR 第 2 次讀單（handler 重讀）失敗：回 500，不入帳、沒有帳本、訂單列沒有被寫',
		500 === $r['http'] && r3_untouched( $r, 505, $raw, $writes ) && 2 === count( $r['reads'] ) );
	r3_check( 'J-INNER-ERROR 留下 error log（重新讀取訂單失敗），不是「訂單不存在」的 warning',
		1 === count( r3_logs( 'error', '重新讀取訂單失敗' ) ) && [] === r3_logs( 'warning', '訂單不存在' ) );
	$again = r3_send( d10_tx( $n, 0, 'TLF505', '500' ) );
	r3_check( 'J-INNER-ERROR 重送後 200、入帳一次', r3_paid_once( $again, 505 ) );

	$n      = r3_first( 506 );
	$raw    = D10::$rows[506]['payment_detail'];
	$writes = count( D10::$writes );
	$r      = r3_send( d10_tx( $n, 0, 'TLF506', '500' ), [ null, 'throw' ] );
	r3_check( 'J-INNER-ERROR 第 2 次讀單丟例外：回受控的 500，不入帳、訂單列沒有被寫',
		'' === $r['thrown'] && 500 === $r['http'] && r3_untouched( $r, 506, $raw, $writes ) );
	$again = r3_send( d10_tx( $n, 0, 'TLF506', '500' ) );
	r3_check( 'J-INNER-ERROR 讀單丟例外後重送：200、入帳一次', r3_paid_once( $again, 506 ) );
} );

// =============================================================================
// Core 回 stale 之後 handler 重讀讀不到：不記成「歸屬不明」，回 500 等重送
// =============================================================================
/** 第一次街口嘗試送出後，在 Core 入帳讀取那一刻讓顧客在另一個請求重付換嘗試；$fail_at＝第幾次 YSOrder 讀取失敗。 */
function r3_stale( int $order_id, ?int $fail_at ): array {
	$n         = r3_first( $order_id );
	$fired     = false;
	$reread_at = null;
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$fired, $order_id ): void {
		if ( $fired || $order_id !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
			return;
		}
		$fired = true;
		d10_pay( $order_id, d10_repay( $order_id, D10::GATEWAY_ID, true ) );
	};
	// 合併後 stale 重讀之後還會再交 Core 一次，重讀不再是最後一次讀單：記下 handler 在入帳流程（settle）裡
	// 直接呼叫 YSOrder::find 的那一次是第幾次實際查詢（只在沒有故障的對照跑得到；快取命中不算、也不吃故障）。
	D10::$read_hooks[] = static function ( string $via, string $key, object $row ) use ( &$fired, &$reread_at ): void {
		if ( ! $fired || null !== $reread_at ) {
			return;
		}
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 );
		foreach ( $trace as $i => $frame ) {
			if ( 'find' === ( $frame['function'] ?? '' ) && \YangSheep\Ecommerce\Models\YSOrder::class === ( $frame['class'] ?? '' ) ) {
				$caller = $trace[ $i + 1 ] ?? [];
				if ( \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler::class === ( $caller['class'] ?? '' )
					&& 'settle' === ( $caller['function'] ?? '' ) ) {
					$reread_at = count( r3_real_reads( D10::$reads ) );
				}
				return;
			}
		}
	};
	$faults = null === $fail_at ? [] : array_merge( array_fill( 0, $fail_at - 1, null ), [ 'fail' ] );
	$r      = r3_send( d10_tx( $n, 0, 'TST' . $order_id, '500' ), $faults );
	return [ $r, $fired, $n, $reread_at ];
}

r3_cell( 'STALE-REREAD Core 回 stale 後重讀失敗', static function (): void {
	// 合併整合（晚到成功照流程）：Core 回 stale 後重讀判成舊嘗試，交 Core 以舊嘗試入帳一次（不記遲到帳本）。
	[ $control, $fired, , $total ] = r3_stale( 530, null );
	r3_check( 'STALE-REREAD 對照（沒有讀取故障）：換嘗試後舊號付款 200、重讀判舊嘗試入帳一次、不記帳',
		$fired && 200 === $control['http'] && [] === D10::ledger( 530 ) && 1 === D10::paid_transitions( 530 )
		&& 'processing' === D10::status( 530 ) );
	// 下面的故障注在「handler 在 Core 回 stale 後重讀」那一次實際查詢上，並核 log 的階段是 stale_reread。
	$real = r3_real_reads( $control['reads'] );
	r3_check( 'STALE-REREAD 對照：找得到 Core 回 stale 後 handler 的重讀，且它是一次實際查詢（不是快取命中）',
		is_int( $total ) && $total >= 3 && count( $real ) >= $total && 'find' === ( $real[ $total - 1 ]['via'] ?? '' ) );
	$total = is_int( $total ) ? $total : 1;

	D10::$logs = [];
	[ $r, $fired, $n ] = r3_stale( 531, $total );
	$real   = r3_real_reads( $r['reads'] );
	$reread = r3_logs( 'error', '重新讀取訂單失敗' );
	r3_check( 'STALE-REREAD stale 後的重讀失敗：回 500，不記成歸屬不明、沒有帳本、不入帳',
		$fired && 500 === $r['http'] && [] === D10::ledger( 531 ) && 0 === D10::paid_transitions( 531 )
		&& $total === count( $real ) && 'fail' === ( $real[ $total - 1 ]['effect'] ?? '' )
		&& 1 === count( $reread ) && 'stale_reread' === ( $reread[0]['context']['stage'] ?? null )
		&& 0 === D10::events_for( 531, 'jkopay_paid_not_settled' ) );
	$again = r3_send( d10_tx( $n, 0, 'TST531', '500' ) );
	r3_check( 'STALE-REREAD 重送後：200、照常判成舊嘗試入帳一次、不記帳',
		200 === $again['http'] && [] === D10::ledger( 531 ) && 1 === D10::paid_transitions( 531 ) );
} );

echo "\nREGRESSION d10r3_notify_lookup_failure_behavior PASS={$r3_pass} FAIL={$r3_fail}\n";
exit( $r3_fail > 0 ? 1 : 0 );
