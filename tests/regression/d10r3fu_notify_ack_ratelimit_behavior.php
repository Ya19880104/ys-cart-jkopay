<?php
/**
 * 後續修正：付款通知寫入失敗時的回應、失敗計次與讀取紀錄。
 *
 *   - ACK：付款成功通知驗章通過，但寫訂單或帳本失敗（入帳那一句寫入失敗、Core 這次沒寫入、帳本寫不進去、入帳途中丟例外）
 *     → 回非 2xx 讓街口重送，並記一筆 CRITICAL log（專案的 YSLogger 沒有 critical 等級，照 Core 慣例用 error 等級、
 *     訊息以「CRITICAL: 」開頭；只帶有界的訂單 ID、號碼、交易序號、狀態、金額與階段，不帶簽章、原始 body 或金鑰）。
 *     重送冪等：入帳一次或帳本一筆，之後的重送回 200、不再記 CRITICAL。付款失敗（100）通知落盤失敗照舊回 500，不記 CRITICAL。
 *     合併整合：狀態碼照官方 OrderStatusCode（100 付款失敗、101 訂單尚未付款）；舊嘗試的成功款交 Core 入帳（ACK-3 改守成功觀測）；
 *     成功款沒入帳、第一次記進帳本時另記一筆 CRITICAL，同一筆的重送不再記（ACK-2、ACK-4）。
 *     Core 回 lost（ACK-2）與入帳途中丟例外（ACK-6）兩格補「整格 log 乾淨」與 CRITICAL 鍵集合完全相符兩項檢查。
 *     付款失敗（100）、訂單尚未付款（101）通知處理途中丟例外不記 CRITICAL，只記一般 error log（ACK-7）。
 *     ACK-3、ACK-4：補「整格 log 乾淨」、CRITICAL 鍵集合完全相符，以及重送記帳後那兩則 log 的鍵集合。
 *   - RL：驗章通過的通知從不計次、從不被擋（11-21：金流通知不准時間鎖／冷卻）。permission_callback 不能驗章，不依次數拒絕
 *     （只留 body 上限、Content-Type、IP 允許清單）。只有驗章失敗、驗章前的格式錯誤（缺 body 或 digest、body 太大）進失敗桶
 *     （jkopay_callback_invalid_hmac），超過上限回 429。扣款前確認同理：格式正確的確認請求不計次，格式錯誤進確認失敗桶
 *     （jkopay_confirm_invalid_request），超過回 429 與 {"valid":false}。
 *   - S18：三則讀取失敗 log（controller 外層讀單、handler 進入時重讀、Core 回 stale 後重讀）補交易序號、狀態、金額（有界）。
 *   - S17：夾具照真 Core 把讀到的列留在請求內快取（forget 才清）；handler 進入時的 forget、Core 回 stale 後重讀拿到最新列各一格。
 *     S17-C：Core 3.0.2.1 的續約結算路徑用直接 SQL 的快照判 stale、之後不 forget，分流用的舊列留在快取；
 *     夾具補兩個假續約類別讓 Core 原碼走到 stale，釘住 handler 重讀前的 forget。Core 2.69.9 沒有這條路，只核對照一般路徑入帳。
 *
 * 用法：
 *   php -n -d sys_temp_dir=<暫存目錄> tests/regression/d10r3fu_notify_ack_ratelimit_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束：Core 不在本 repo 內。
 * 權限檢查用 Core 匯出裡真的 YSInboundPermission；限流用夾具的計數替身（照 Core YSRateLimiter::check() 的計數語意）。
 * 真的 transient、真的用戶端 IP、WordPress REST 派送都沒有跑。輸出只印固定文字，讓 stdout SHA256 可以跨樹比對。
 */

declare( strict_types = 1 );

use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
use YangSheep\YSCartJkopay\Plugin;

$fu_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$fu_options = is_array( $fu_options ) ? $fu_options : [];
$GLOBALS['d10_core_root']   = is_string( $fu_options['core-root'] ?? null ) ? $fu_options['core-root'] : '';
$GLOBALS['d10_plugin_root'] = is_string( $fu_options['plugin-root'] ?? null ) ? $fu_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $GLOBALS['d10_core_root']
	|| ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' )
	|| ! is_file( $GLOBALS['d10_core_root'] . '/src/Security/YSInboundPermission.php' ) ) {
	echo "SKIP d10r3fu_notify_ack_ratelimit_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}

require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

// 核心 3.0.4 起路由權限的拒絕訊息走 __()（夾具沒有定義）。
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/** WordPress sanitize_key() 的替身（Core 限流鍵用）。 */
	function sanitize_key( string $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
}
require_once D10::$core_root . '/src/Security/YSInboundPermission.php';

/** 夾具的 WP_REST_Request 沒有 get_content_type()；照 WordPress 解析 Content-Type 標頭（只取媒體類型）。 */
final class FuRequest extends WP_REST_Request {
	public function get_content_type(): ?array {
		$raw = (string) $this->get_header( 'content-type' );
		if ( '' === $raw ) {
			return null;
		}
		return [ 'value' => strtolower( trim( explode( ';', $raw, 2 )[0] ) ) ];
	}
}

$fu_pass = 0;
$fu_fail = 0;

function fu_check( string $label, bool $ok ): void {
	global $fu_pass, $fu_fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$fu_pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$fu_fail++;
}

/** 每格從乾淨狀態開始，並照外掛真實的載入路徑註冊 hook。 */
function fu_cell( string $name, callable $body ): void {
	echo "## {$name}\n";
	D10::reset();
	if ( class_exists( Plugin::class ) ) {
		Plugin::instance()->init();
	}
	try {
		$body();
	} catch ( \Throwable $error ) {
		fu_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
	}
}

/** 建單、第一次街口嘗試送出；回這次嘗試綁定的號碼。 */
function fu_first( int $order_id, array $over = [] ): string {
	D10::seed( $order_id, $over );
	d10_pay( $order_id, d10_checkout( $order_id ) );
	return (string) ( D10::detail( $order_id )['ys_jkopay_platform_order_id'] ?? '' );
}

/** 逾時後重付街口並送出；回新嘗試的號碼。 */
function fu_again( int $order_id ): string {
	d10_expire( $order_id );
	d10_pay( $order_id, d10_repay( $order_id ) );
	return (string) ( D10::detail( $order_id )['ys_jkopay_platform_order_id'] ?? '' );
}

function fu_action( WP_REST_Response $response ): string {
	$data = $response->get_data();
	return is_array( $data ) ? (string) ( $data['action'] ?? '' ) : '';
}

/** @return list<array<string,mixed>> jkopay_webhook 通道的 CRITICAL log（error 等級、訊息以「CRITICAL: 」開頭）。 */
function fu_critical(): array {
	return array_values( array_filter(
		D10::$logs,
		static fn( array $l ): bool => 'error' === $l['level'] && 'jkopay_webhook' === $l['channel'] && str_starts_with( (string) $l['message'], 'CRITICAL: ' )
	) );
}

/** @return list<array<string,mixed>> 指定通道、等級、訊息含指定字樣的 log。 */
function fu_logs( string $level, string $needle, string $channel = 'jkopay_webhook' ): array {
	return array_values( array_filter(
		D10::$logs,
		static fn( array $l ): bool => $level === $l['level'] && $channel === $l['channel'] && str_contains( (string) $l['message'], $needle )
	) );
}

/** @return list<string> 排序過的 context 鍵。 */
function fu_keys( mixed $context ): array {
	$keys = is_array( $context ) ? array_map( 'strval', array_keys( $context ) ) : [];
	sort( $keys );
	return $keys;
}

/** CRITICAL log 的共同欄位：訂單 ID、號碼、交易序號、狀態、金額、階段（與指定值相符）。 */
function fu_money_context( mixed $ctx, int $order_id, string $number, string $trade, string $price, string $stage ): bool {
	return is_array( $ctx ) && $order_id === ( $ctx['order_id'] ?? null ) && $number === ( $ctx['platform_order_id'] ?? null )
		&& $trade === ( $ctx['trade_no'] ?? null ) && 0 === ( $ctx['status'] ?? null ) && $price === ( $ctx['final_price'] ?? null )
		&& $stage === ( $ctx['stage'] ?? null );
}

/** 全部 log 不含簽章、原始 body、夾具密鑰或 API key。 */
function fu_clean_logs( string $sig ): bool {
	$dump = (string) json_encode( D10::$logs, JSON_UNESCAPED_UNICODE );
	return ! str_contains( $dump, $sig ) && ! str_contains( $dump, D10::SECRET ) && ! str_contains( $dump, '"transaction"' )
		&& ! str_contains( $dump, 'api-fixture-not-real' );
}

function fu_sig( array $tx ): string {
	return hash_hmac( 'sha256', (string) json_encode( [ 'transaction' => $tx ] ), D10::SECRET );
}

/** Core 的入帳讀取（status、payment_detail、total）那一刻觸發一次。 */
function fu_on_core_read( int $order_id, callable $effect ): void {
	$fired = false;
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$fired, $order_id, $effect ): void {
		if ( $fired || $order_id !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
			return;
		}
		$fired = true;
		$effect();
	};
}

/** 帶簽章與 Content-Type 的通知請求（$digest 給字串就用它，給 null 就照夾具密鑰簽）。 */
function fu_request( string $body, ?string $digest = null, string $content_type = 'application/json' ): FuRequest {
	$headers = [];
	if ( '' !== $content_type ) {
		$headers['content-type'] = $content_type;
	}
	$digest = $digest ?? hash_hmac( 'sha256', $body, D10::SECRET );
	if ( '' !== $digest ) {
		$headers['digest'] = $digest;
	}
	return new FuRequest( $body, $headers );
}

/** 照 WordPress REST 派送：先跑路由的 permission_callback，通過才進 handler；權限拒絕回 WP_Error。 */
function fu_route( FuRequest $request ): WP_REST_Response|WP_Error {
	$allowed = YSJkopayCallbackController::callback_permission( $request );
	if ( true !== $allowed ) {
		return $allowed instanceof WP_Error ? $allowed : new WP_Error( 'fixture_permission_refused', 'refused' );
	}
	return YSJkopayCallbackController::handle_callback( $request );
}

function fu_status( WP_REST_Response|WP_Error $reply ): int {
	return $reply instanceof WP_REST_Response ? $reply->get_status() : -1;
}

function fu_error_code( mixed $reply ): string {
	return $reply instanceof WP_Error ? $reply->get_error_code() : ( true === $reply ? 'true' : 'other' );
}

/** @return list<string> 限流替身被問過的鍵（依序）。 */
function fu_rate_keys(): array {
	return array_map( static fn( array $c ): string => $c['key'], D10::$rate_calls );
}

/** @return array{0:int,1:mixed} */
function fu_confirm( string $body ): array {
	$response = YSJkopayCallbackController::handle_confirm( new WP_REST_Request( $body ) );
	return [ $response->get_status(), $response->get_data() ];
}

/** @return list<string> 遲到付款帳本各筆的 reason。 */
function fu_reasons( int $order_id ): array {
	return array_map( static fn( array $e ): string => (string) ( $e['reason'] ?? '' ), D10::ledger( $order_id ) );
}

echo 'core inbound permission defers rate limit: ' . ( method_exists( YSInboundPermission::class, 'check_failed_verification' ) ? 'yes' : 'no' ) . "\n";

// =============================================================================
// ACK：付款成功通知驗章通過，但寫訂單或帳本失敗 → 非 2xx＋CRITICAL；重送冪等
// =============================================================================
fu_cell( 'ACK-1 入帳那一句寫入失敗（Core 回 error）', static function (): void {
	$n    = fu_first( 601 );
	$once = false;
	D10::$update_hooks[] = static function ( int $id, array $set, string $sql ) use ( &$once ): ?string {
		if ( $once || 601 !== $id || 'transition_with_detail' !== $sql ) {
			return null;
		}
		$once = true;
		return 'fail';
	};
	$tx   = d10_tx( $n, 0, 'TACK601', '500' );
	$fail = d10_callback( $tx );
	fu_check( 'ACK-1 寫入失敗：回 500（非 2xx，街口會重送），沒有入帳、沒有帳本',
		$once && 500 === $fail->get_status() && 'pending' === D10::status( 601 ) && 0 === D10::paid_transitions( 601 ) && [] === D10::ledger( 601 ) );
	$crit = fu_critical();
	$ctx  = $crit[0]['context'] ?? null;
	fu_check( 'ACK-1 記一筆 CRITICAL log：帶訂單 ID、號碼、交易序號、狀態、金額、階段 persist_failed、Core 結果 error',
		1 === count( $crit ) && fu_money_context( $ctx, 601, $n, 'TACK601', '500', 'persist_failed' ) && 'error' === ( $ctx['outcome'] ?? null )
		&& str_contains( (string) ( $crit[0]['message'] ?? '' ), '付款狀態落盤失敗或結果不明' ) );
	fu_check( 'ACK-1 log 不含簽章、原始 body 或金鑰', fu_clean_logs( fu_sig( $tx ) ) );
	$retry = d10_callback( $tx );
	$again = d10_callback( $tx );
	fu_check( 'ACK-1 重送：200、入帳一次；再重送 200 冪等（idempotent_noop）、仍只入帳一次、不再記 CRITICAL',
		200 === $retry->get_status() && 'mark_paid' === fu_action( $retry ) && 200 === $again->get_status() && 'idempotent_noop' === fu_action( $again )
		&& 'processing' === D10::status( 601 ) && 1 === D10::paid_transitions( 601 ) && 1 === count( fu_critical() ) );
} );

fu_cell( 'ACK-2 Core 這次沒寫入（lost）', static function (): void {
	$n       = fu_first( 602 );
	$expired = false;
	fu_on_core_read( 602, static function () use ( &$expired ): void {
		$expired = true;
		// Core 已讀到「待付款」之後、入帳 CAS 之前，排程把這張單收成逾時。
		d10_expire( 602, 'timeout' );
	} );
	$tx = d10_tx( $n, 0, 'TACK602', '500' );
	$r  = d10_callback( $tx );
	fu_check( 'ACK-2 逾時搶先、Core 回 lost：回 500，沒有入帳、沒有帳本',
		$expired && 500 === $r->get_status() && 'timeout' === D10::status( 602 ) && 0 === D10::paid_transitions( 602 ) && [] === D10::ledger( 602 ) );
	$crit = fu_critical();
	$ctx  = $crit[0]['context'] ?? null;
	fu_check( 'ACK-2 記一筆 CRITICAL log：階段 mark_paid_lost、Core 結果 lost',
		1 === count( $crit ) && fu_money_context( $ctx, 602, $n, 'TACK602', '500', 'mark_paid_lost' ) && 'lost' === ( $ctx['outcome'] ?? null ) );
	// CRITICAL 只帶有界欄位，鍵集合完全相符（換個鍵名夾帶通知內容也會被抓到）。
	fu_check( 'ACK-2 CRITICAL 的欄位只有訂單 ID、號碼、交易序號、狀態、金額、階段、Core 結果（鍵集合完全相符）',
		[ 'final_price', 'order_id', 'outcome', 'platform_order_id', 'stage', 'status', 'trade_no' ] === fu_keys( $ctx ) );
	$retry = d10_callback( $tx );
	$dup   = d10_callback( $tx );
	$crit  = fu_critical();
	if ( d10_core_restores_closed() ) {
		// YS CART 3.0.4 起：逾時的訂單收到驗證過的付款會恢復成已付款，錢收進訂單，不用人工處理。
		fu_check( 'ACK-2 重送（YS CART 3.0.4 起）：200 恢復成已付款一次、店家通知一次、不記遲到帳本；再重送 200 冪等（idempotent_noop）',
			200 === $retry->get_status() && 'mark_paid' === fu_action( $retry ) && 200 === $dup->get_status() && 'idempotent_noop' === fu_action( $dup )
			&& d10_restored_once( 602, 'timeout', 'TACK602' ) );
		fu_check( 'ACK-2 重送（YS CART 3.0.4 起）：CRITICAL 仍只有第一次沒寫入那一筆', 1 === count( $crit ) );
	} else {
		// 合併整合：成功款沒入帳、第一次記進帳本時另記一筆 CRITICAL（錢收了要人工處理）；同一筆的重送（帳本已有）不再記。
		$event = array_values( array_filter( D10::$events, static fn( array $e ): bool => 602 === $e['order_id'] && 'jkopay_late_payment' === $e['action'] ) );
		fu_check( 'ACK-2 重送：200 payment_held、帳本一筆（lifecycle_rejected）、第一次記帳時一筆 CRITICAL；再重送仍一筆、不入帳、不再記 CRITICAL',
			200 === $retry->get_status() && 'payment_held' === fu_action( $retry ) && 200 === $dup->get_status()
			&& [ 'lifecycle_rejected' ] === fu_reasons( 602 ) && 0 === D10::paid_transitions( 602 ) && 2 === count( $crit )
			&& str_contains( (string) ( $crit[1]['message'] ?? '' ), '已記帳待人工處理' ) && 'recorded' === ( $crit[1]['context']['ledger'] ?? null ) );
		fu_check( 'ACK-2 訂單事件寫一次，訊息照原因寫（訂單狀態不能入帳），不寫成「不屬於目前付款嘗試或金額不符」',
			1 === count( $event ) && str_contains( (string) ( $event[0]['data']['message'] ?? '' ), '訂單目前的狀態不能入帳' )
			&& ! str_contains( (string) ( $event[0]['data']['message'] ?? '' ), '金額不符' ) );
	}
	fu_check( 'ACK-2 整格的 log（第一次與兩次重送）不含簽章、原始 body 或金鑰', fu_clean_logs( fu_sig( $tx ) ) );
} );

// 合併整合：舊嘗試的成功款改交 Core 入帳（不再記遲到帳本），原格「帳本寫不進去」的保護移到
// 付款成功最先寫的成功觀測：寫不進去同樣回 500＋一筆 CRITICAL，重送後入帳一次、冪等。帳本寫不進去仍由 ACK-4 守。
fu_cell( 'ACK-3 舊嘗試付款、成功觀測寫不進去', static function (): void {
	$n1 = fu_first( 603 );
	fu_again( 603 );
	D10::$update_hooks[] = static fn( int $id, array $set, string $sql ): ?string => 603 === $id && 'transition_with_detail' !== $sql ? 'fail' : null;
	$tx = d10_tx( $n1, 0, 'TACK603', '500' );
	$r  = d10_callback( $tx );
	fu_check( 'ACK-3 成功觀測寫入失敗：回 500，沒有帳本、沒有入帳',
		500 === $r->get_status() && [] === D10::ledger( 603 ) && 0 === D10::paid_transitions( 603 ) && 'pending' === D10::status( 603 ) );
	$crit = fu_critical();
	$ctx  = $crit[0]['context'] ?? null;
	fu_check( 'ACK-3 記一筆 CRITICAL log：階段 observation_persist_failed',
		1 === count( $crit ) && fu_money_context( $ctx, 603, $n1, 'TACK603', '500', 'observation_persist_failed' ) );
	// ACK-3：CRITICAL 只帶有界欄位，鍵集合完全相符。
	fu_check( 'ACK-3 CRITICAL 的欄位只有訂單 ID、號碼、交易序號、狀態、金額、階段（鍵集合完全相符）',
		[ 'final_price', 'order_id', 'platform_order_id', 'stage', 'status', 'trade_no' ] === fu_keys( $ctx ) );
	fu_check( 'ACK-3 寫不進去時不記「已記遲到付款帳本」「已記帳待人工處理」（避免誤導）',
		[] === fu_logs( 'error', '已記遲到付款帳本' ) && [] === fu_logs( 'error', '已記帳待人工處理' ) );
	D10::$update_hooks = [];
	$retry = d10_callback( $tx );
	$dup   = d10_callback( $tx );
	fu_check( 'ACK-3 重送：200 mark_paid，再重送 200 idempotent_noop；舊嘗試入帳一次、沒有帳本、不再記 CRITICAL',
		200 === $retry->get_status() && 'mark_paid' === fu_action( $retry ) && 200 === $dup->get_status() && 'idempotent_noop' === fu_action( $dup )
		&& [] === fu_reasons( 603 ) && 1 === D10::paid_transitions( 603 ) && 'processing' === D10::status( 603 ) && 1 === count( fu_critical() ) );
	fu_check( 'ACK-3 整格的 log（第一次與兩次重送）不含簽章、原始 body 或金鑰', fu_clean_logs( fu_sig( $tx ) ) );
} );

/** 只讓「寫進遲到付款帳本」的那一句明細寫入失敗（成功觀測照常寫入；合併整合後付款成功最先寫的是成功觀測）。 */
function fu_fail_ledger_write( int $order_id ): void {
	D10::$update_hooks[] = static fn( int $id, array $set, string $sql ): ?string =>
		$order_id === $id && 'transition_with_detail' !== $sql && str_contains( (string) ( $set['payment_detail'] ?? '' ), '_ys_jkopay_late_settlements' ) ? 'fail' : null;
}

fu_cell( 'ACK-4 金額不符、帳本寫不進去', static function (): void {
	$n = fu_first( 604 );
	fu_fail_ledger_write( 604 );
	$tx = d10_tx( $n, 0, 'TACK604', '450' );
	$r  = d10_callback( $tx );
	fu_check( 'ACK-4 金額不符且帳本寫入失敗：回 500，沒有帳本、沒有入帳',
		500 === $r->get_status() && [] === D10::ledger( 604 ) && 0 === D10::paid_transitions( 604 ) && 'pending' === D10::status( 604 ) );
	$crit = fu_critical();
	$ctx  = $crit[0]['context'] ?? null;
	fu_check( 'ACK-4 記一筆 CRITICAL log：階段 hold_persist_failed、問題 amount_mismatch、金額記街口送來的 450',
		1 === count( $crit ) && fu_money_context( $ctx, 604, $n, 'TACK604', '450', 'hold_persist_failed' ) && 'amount_mismatch' === ( $ctx['problem'] ?? null ) );
	// ACK-4：CRITICAL 只帶有界欄位，鍵集合完全相符。
	fu_check( 'ACK-4 CRITICAL 的欄位只有訂單 ID、號碼、交易序號、狀態、金額、階段、問題代碼（鍵集合完全相符）',
		[ 'final_price', 'order_id', 'platform_order_id', 'problem', 'stage', 'status', 'trade_no' ] === fu_keys( $ctx ) );
	fu_check( 'ACK-4 帳本寫不進去時不再記「已記帳待人工處理」那則（避免誤導）', [] === fu_logs( 'error', '已記帳待人工處理' ) );
	D10::$update_hooks = [];
	$retry = d10_callback( $tx );
	$dup   = d10_callback( $tx );
	$entry = D10::ledger( 604 )[0] ?? [];
	// 合併整合：第一次記進帳本時另記一筆 CRITICAL（成功款沒入帳），同一筆的再重送不再記。
	$crit  = fu_critical();
	$event = array_values( array_filter( D10::$events, static fn( array $e ): bool => 604 === $e['order_id'] && 'jkopay_late_payment' === $e['action'] ) );
	fu_check( 'ACK-4 重送：200 payment_held 兩次；帳本一筆（amount_mismatch、金額 450）、不入帳；CRITICAL 只多記帳那一筆',
		200 === $retry->get_status() && 'payment_held' === fu_action( $retry ) && 200 === $dup->get_status()
		&& [ 'amount_mismatch' ] === fu_reasons( 604 ) && '450' === ( $entry['final_price'] ?? null ) && 0 === D10::paid_transitions( 604 )
		&& 2 === count( $crit ) && 'recorded' === ( $crit[1]['context']['ledger'] ?? null ) );
	fu_check( 'ACK-4 訂單事件寫一次，訊息照原因寫（付款金額與訂單不符）',
		1 === count( $event ) && str_contains( (string) ( $event[0]['data']['message'] ?? '' ), '付款金額與訂單不符' ) );
	$held = fu_logs( 'error', '已記帳待人工處理' );
	fu_check( 'ACK-4 重送記帳後的兩則「已記帳待人工處理」log，欄位只有訂單 ID、號碼、交易序號、金額、帳本結果（鍵集合完全相符）',
		2 === count( $held ) && [ [ 'final_price', 'ledger', 'order_id', 'platform_order_id', 'trade_no' ] ] === array_values( array_unique(
			array_map( static fn( array $l ): array => fu_keys( $l['context'] ), $held ), SORT_REGULAR ) ) );
	fu_check( 'ACK-4 整格的 log（第一次與兩次重送）不含簽章、原始 body 或金鑰', fu_clean_logs( fu_sig( $tx ) ) );

	// 金額不合格（不是整數元）：帳本記正規化後的空字串，CRITICAL 要留街口送來的原值（有界），店家才對得到帳。
	D10::$logs = [];
	$m = fu_first( 608 );
	fu_fail_ledger_write( 608 );
	$tx608 = d10_tx( $m, 0, 'TACK608', '500.5' );
	$r     = d10_callback( $tx608 );
	$crit  = fu_critical();
	fu_check( 'ACK-4 金額不合格（500.5）且帳本寫入失敗：回 500，CRITICAL 記問題 invalid_final_price、金額原值 500.5',
		500 === $r->get_status() && 1 === count( $crit ) && fu_money_context( $crit[0]['context'] ?? null, 608, $m, 'TACK608', '500.5', 'hold_persist_failed' )
		&& 'invalid_final_price' === ( $crit[0]['context']['problem'] ?? null ) );
	fu_check( 'ACK-4 金額不合格：CRITICAL 鍵集合與上面相同，log 不含簽章、原始 body 或金鑰',
		[ 'final_price', 'order_id', 'platform_order_id', 'problem', 'stage', 'status', 'trade_no' ] === fu_keys( $crit[0]['context'] ?? null )
		&& fu_clean_logs( fu_sig( $tx608 ) ) );
} );

fu_cell( 'ACK-5 對照：正常付款、付款失敗通知落盤失敗', static function (): void {
	$n = fu_first( 605 );
	$r = d10_callback( d10_tx( $n, 0, 'TACK605', '500' ) );
	fu_check( 'ACK-5 正常付款：200 mark_paid、入帳一次、沒有 CRITICAL',
		200 === $r->get_status() && 'mark_paid' === fu_action( $r ) && 1 === D10::paid_transitions( 605 ) && [] === fu_critical() );
	$m = fu_first( 606 );
	D10::$update_hooks[] = static fn( int $id, array $set, string $sql ): ?string => 606 === $id ? 'fail' : null;
	// 合併整合：狀態碼照官方 OrderStatusCode，付款失敗是 100（原格用 D10 舊對照的 101）。
	$f = d10_callback( d10_tx( $m, 100, 'TACK606', '500' ) );
	fu_check( 'ACK-5 付款失敗（100）通知落盤失敗：回 500、狀態不變、只有原本的 error log、沒有 CRITICAL（沒有收到錢）',
		500 === $f->get_status() && 'pending' === D10::status( 606 ) && 1 === count( fu_logs( 'error', '付款狀態落盤失敗或結果不明' ) ) && [] === fu_critical() );
} );

fu_cell( 'ACK-6 入帳途中丟例外', static function (): void {
	$n      = fu_first( 607 );
	$thrown = false;
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$thrown ): void {
		if ( $thrown || 607 !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
			return;
		}
		$thrown = true;
		throw new \RuntimeException( 'fixture: database went away' );
	};
	$tx = d10_tx( $n, 0, 'TACK607', '500' );
	$r  = d10_callback( $tx );
	$crit = fu_critical();
	$ctx  = $crit[0]['context'] ?? null;
	fu_check( 'ACK-6 Core 入帳途中丟例外：回 500、沒有入帳，記一筆 CRITICAL log（階段 lifecycle_exception）',
		$thrown && 500 === $r->get_status() && 0 === D10::paid_transitions( 607 ) && 1 === count( $crit )
		&& fu_money_context( $ctx, 607, $n, 'TACK607', '500', 'lifecycle_exception' ) );
	// CRITICAL 只帶有界欄位，鍵集合完全相符；例外訊息是字串（內容不釘，見發版說明）。
	fu_check( 'ACK-6 CRITICAL 的欄位只有訂單 ID、號碼、交易序號、狀態、金額、階段、例外訊息（鍵集合完全相符）',
		[ 'error', 'final_price', 'order_id', 'platform_order_id', 'stage', 'status', 'trade_no' ] === fu_keys( $ctx ) && is_string( $ctx['error'] ?? null ) );
	$retry = d10_callback( $tx );
	fu_check( 'ACK-6 重送：200 mark_paid、入帳一次、不再記 CRITICAL',
		200 === $retry->get_status() && 'mark_paid' === fu_action( $retry ) && 1 === D10::paid_transitions( 607 ) && 1 === count( fu_critical() ) );
	fu_check( 'ACK-6 整格的 log（第一次與重送）不含簽章、原始 body 或金鑰', fu_clean_logs( fu_sig( $tx ) ) );
} );

fu_cell( 'ACK-7 非付款成功的通知（101、100）處理途中丟例外：不記 CRITICAL', static function (): void {
	foreach ( [ [ 609, 101 ], [ 610, 100 ] ] as [ $order_id, $status ] ) {
		D10::$logs = [];
		$n      = fu_first( $order_id );
		$thrown = false;
		D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$thrown, $order_id ): void {
			if ( $thrown || $order_id !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
				return;
			}
			$thrown = true;
			throw new \RuntimeException( 'fixture: database went away' );
		};
		$tx     = d10_tx( $n, $status, 'TACK' . $order_id, '500' );
		$r      = d10_callback( $tx );
		$logged = fu_logs( 'error', '付款狀態推進發生例外，請街口重送' );
		$ctx    = $logged[0]['context'] ?? null;
		fu_check( "ACK-7 {$status} 通知 Core 處理途中丟例外：回 500（街口重送）、狀態不變、沒有 CRITICAL（沒有收到錢）",
			$thrown && 500 === $r->get_status() && 'pending' === D10::status( $order_id ) && [] === fu_critical() );
		fu_check( "ACK-7 {$status} 只記一筆一般 error log（不以 CRITICAL: 開頭），欄位只有訂單 ID、例外訊息",
			1 === count( $logged ) && ! str_starts_with( (string) ( $logged[0]['message'] ?? '' ), 'CRITICAL' )
			&& [ 'error', 'order_id' ] === fu_keys( $ctx ) && $order_id === ( $ctx['order_id'] ?? null ) && is_string( $ctx['error'] ?? null ) );
		fu_check( "ACK-7 {$status} log 不含簽章、原始 body 或金鑰", fu_clean_logs( fu_sig( $tx ) ) );
	}
} );

// =============================================================================
// RL：驗章通過的通知從不計次、從不被擋；只有驗章失敗與驗章前格式錯誤進失敗桶
// =============================================================================
fu_cell( 'RL-1 驗章通過的通知連續 320 次（經由路由權限＋handler）', static function (): void {
	$n     = fu_first( 701 );
	$body  = (string) json_encode( [ 'transaction' => d10_tx( $n, 0, 'TRL701', '500' ) ] );
	$codes = [];
	for ( $i = 0; $i < 320; $i++ ) {
		$codes[] = fu_status( fu_route( fu_request( $body ) ) );
	}
	fu_check( 'RL-1 320 次全部 200（超過舊的 300 次 burst 也不擋）、只入帳一次',
		[ 200 ] === array_values( array_unique( $codes ) ) && 'processing' === D10::status( 701 ) && 1 === D10::paid_transitions( 701 ) );
	fu_check( 'RL-1 限流替身一次都沒有被問到（驗章通過的請求不計次，路由權限也不計次）', [] === D10::$rate_calls );
} );

fu_cell( 'RL-2 簽章錯誤進失敗桶，超過回 429；之後驗章通過的通知照常入帳', static function (): void {
	$n     = fu_first( 702 );
	$body  = (string) json_encode( [ 'transaction' => d10_tx( $n, 0, 'TRL702', '500' ) ] );
	$codes = [];
	$reads = count( D10::$reads );
	for ( $i = 0; $i < 11; $i++ ) {
		$codes[] = YSJkopayCallbackController::handle_callback( fu_request( $body, str_repeat( 'a', 64 ) ) )->get_status();
	}
	fu_check( 'RL-2 簽章錯誤前 10 次回 401、第 11 次回 429；都沒有讀訂單',
		array_merge( array_fill( 0, 10, 401 ), [ 429 ] ) === $codes && $reads === count( D10::$reads ) );
	fu_check( 'RL-2 失敗桶是 jkopay_callback_invalid_hmac（10 次／60 秒），沒有其他鍵',
		array_fill( 0, 11, [ 'key' => 'jkopay_callback_invalid_hmac', 'max' => 10, 'window' => 60 ] ) === D10::$rate_calls );
	$calls = count( D10::$rate_calls );
	$ok    = YSJkopayCallbackController::handle_callback( fu_request( $body ) );
	fu_check( 'RL-2 失敗桶已滿時，驗章通過的通知仍 200 入帳，且沒有被計次',
		200 === $ok->get_status() && 'mark_paid' === fu_action( $ok ) && 1 === D10::paid_transitions( 702 ) && $calls === count( D10::$rate_calls ) );
} );

fu_cell( 'RL-3 驗章前的格式錯誤（缺 digest、缺 body、body 太大）與簽章錯誤共用失敗桶', static function (): void {
	$n     = fu_first( 703 );
	$body  = (string) json_encode( [ 'transaction' => d10_tx( $n, 0, 'TRL703', '500' ) ] );
	$big   = str_repeat( 'x', 65537 );
	$codes = [];
	for ( $i = 0; $i < 4; $i++ ) {
		$codes[] = YSJkopayCallbackController::handle_callback( fu_request( $body, '' ) )->get_status();
	}
	for ( $i = 0; $i < 3; $i++ ) {
		$codes[] = YSJkopayCallbackController::handle_callback( fu_request( '', str_repeat( 'b', 64 ) ) )->get_status();
	}
	for ( $i = 0; $i < 3; $i++ ) {
		$codes[] = YSJkopayCallbackController::handle_callback( fu_request( $big, str_repeat( 'c', 64 ) ) )->get_status();
	}
	fu_check( 'RL-3 前 10 次照原本回 400／400／413', [ 400, 400, 400, 400, 400, 400, 400, 413, 413, 413 ] === $codes );
	fu_check( 'RL-3 每一次都計入 jkopay_callback_invalid_hmac', array_fill( 0, 10, 'jkopay_callback_invalid_hmac' ) === fu_rate_keys() );
	$over_digest = YSJkopayCallbackController::handle_callback( fu_request( $body, '' ) )->get_status();
	$over_sig    = YSJkopayCallbackController::handle_callback( fu_request( $body, str_repeat( 'a', 64 ) ) )->get_status();
	fu_check( 'RL-3 第 11 次起（缺 digest、簽章錯誤）都回 429：同一個失敗桶', 429 === $over_digest && 429 === $over_sig );
	$calls = count( D10::$rate_calls );
	$ok    = YSJkopayCallbackController::handle_callback( fu_request( $body ) );
	fu_check( 'RL-3 失敗桶已滿時，驗章通過的通知仍 200 入帳、沒有被計次',
		200 === $ok->get_status() && 1 === D10::paid_transitions( 703 ) && $calls === count( D10::$rate_calls ) );

	D10::$rate_calls  = [];
	D10::$rate_counts = [];
	add_filter( 'ys_ec_jkopay_invalid_hmac_rate_limit', static fn(): int => 3 );
	add_filter( 'ys_ec_jkopay_invalid_hmac_window', static fn(): int => 30 );
	$codes = [];
	for ( $i = 0; $i < 4; $i++ ) {
		$codes[] = YSJkopayCallbackController::handle_callback( fu_request( $body, '' ) )->get_status();
	}
	fu_check( 'RL-3 失敗桶上限照舊可用 filter 調整（上限 3：第 4 次回 429，窗口 30 秒）',
		[ 400, 400, 400, 429 ] === $codes && [ 'key' => 'jkopay_callback_invalid_hmac', 'max' => 3, 'window' => 30 ] === ( D10::$rate_calls[0] ?? null ) );
} );

fu_cell( 'RL-4 驗章通過但格式不對：不計次', static function (): void {
	fu_first( 704 );
	$codes  = [];
	$bodies = array_merge(
		array_fill( 0, 15, '{not json' ),
		[ (string) json_encode( [ 'nope' => 1 ] ), (string) json_encode( [ 'transaction' => [ 'platform_order_id' => 'YSJ704A0123456789ABCDEF', 'status' => 'abc' ] ] ) ]
	);
	foreach ( $bodies as $body ) {
		$codes[] = YSJkopayCallbackController::handle_callback( fu_request( $body ) )->get_status();
	}
	fu_check( 'RL-4 簽章正確的壞 JSON 15 次都回 400，缺 transaction 與狀態無效回 422（不變成 429）',
		array_merge( array_fill( 0, 15, 400 ), [ 422, 422 ] ) === $codes );
	fu_check( 'RL-4 限流替身一次都沒有被問到', [] === D10::$rate_calls );
} );

fu_cell( 'RL-5 付款通知路由權限：不依次數拒絕，只留 body 上限、Content-Type、IP', static function (): void {
	$results = [];
	for ( $i = 0; $i < 400; $i++ ) {
		$results[] = fu_error_code( YSJkopayCallbackController::callback_permission( fu_request( '{"transaction":{}}', 'x' ) ) );
	}
	fu_check( 'RL-5 同一來源連續 400 次：全部通過', [ 'true' ] === array_values( array_unique( $results ) ) );
	fu_check( 'RL-5 text/plain 也通過', 'true' === fu_error_code( YSJkopayCallbackController::callback_permission( fu_request( '{}', 'x', 'text/plain' ) ) ) );
	fu_check( 'RL-5 body 超過 65536 位元組：413（ys_ec_body_too_large）',
		'ys_ec_body_too_large' === fu_error_code( YSJkopayCallbackController::callback_permission( fu_request( str_repeat( 'x', 65537 ), 'x' ) ) ) );
	fu_check( 'RL-5 Content-Type 不在允許清單或缺少：415（ys_ec_unsupported_media_type）',
		'ys_ec_unsupported_media_type' === fu_error_code( YSJkopayCallbackController::callback_permission( fu_request( '{}', 'x', 'text/html' ) ) )
		&& 'ys_ec_unsupported_media_type' === fu_error_code( YSJkopayCallbackController::callback_permission( fu_request( '{}', 'x', '' ) ) ) );
	D10::$ip_allowed = false;
	D10::$ip_checks  = [];
	fu_check( 'RL-5 IP 不在允許清單：403（ys_ec_ip_blocked），用 jkopay_webhook 的清單',
		'ys_ec_ip_blocked' === fu_error_code( YSJkopayCallbackController::callback_permission( fu_request( '{}', 'x' ) ) ) && [ 'jkopay_webhook' ] === D10::$ip_checks );
	fu_check( 'RL-5 限流替身一次都沒有被問到', [] === D10::$rate_calls );
} );

fu_cell( 'RL-6 扣款前確認路由權限：不依次數拒絕，只留 body 上限、IP', static function (): void {
	$results = [];
	for ( $i = 0; $i < 400; $i++ ) {
		$results[] = fu_error_code( YSJkopayCallbackController::confirm_permission( new FuRequest( '{"platform_order_id":"YSJ1A0123456789ABCDEF"}' ) ) );
	}
	fu_check( 'RL-6 同一來源連續 400 次：全部通過', [ 'true' ] === array_values( array_unique( $results ) ) );
	fu_check( 'RL-6 不限 Content-Type（text/html 也通過）',
		'true' === fu_error_code( YSJkopayCallbackController::confirm_permission( new FuRequest( '{}', [ 'content-type' => 'text/html' ] ) ) ) );
	fu_check( 'RL-6 body 超過 4096 位元組：413（ys_ec_body_too_large）',
		'ys_ec_body_too_large' === fu_error_code( YSJkopayCallbackController::confirm_permission( new FuRequest( str_repeat( 'x', 4097 ) ) ) ) );
	D10::$ip_allowed = false;
	D10::$ip_checks  = [];
	fu_check( 'RL-6 IP 不在允許清單：403（ys_ec_ip_blocked），與付款通知共用 jkopay_webhook 的清單',
		'ys_ec_ip_blocked' === fu_error_code( YSJkopayCallbackController::confirm_permission( new FuRequest( '{}' ) ) ) && [ 'jkopay_webhook' ] === D10::$ip_checks );
	fu_check( 'RL-6 限流替身一次都沒有被問到', [] === D10::$rate_calls );
} );

fu_cell( 'RL-7 扣款前確認：格式錯誤進確認失敗桶，格式正確的不計次', static function (): void {
	$n       = fu_first( 707 );
	$replies = [];
	$bad     = [ '{not json', '', (string) json_encode( [ 'x' => 1 ] ), (string) json_encode( [ 'platform_order_id' => str_repeat( 'A', 61 ) ] ), str_repeat( 'x', 4097 ) ];
	for ( $i = 0; $i < 10; $i++ ) {
		$replies[] = fu_confirm( $bad[ $i % 5 ] );
	}
	fu_check( 'RL-7 格式錯誤前 10 次回 400 {"valid":false}',
		array_fill( 0, 10, [ 400, [ 'valid' => false ] ] ) === $replies );
	fu_check( 'RL-7 每一次都計入 jkopay_confirm_invalid_request（10 次／60 秒）',
		array_fill( 0, 10, [ 'key' => 'jkopay_confirm_invalid_request', 'max' => 10, 'window' => 60 ] ) === D10::$rate_calls );
	fu_check( 'RL-7 第 11 次回 429 {"valid":false}', [ 429, [ 'valid' => false ] ] === fu_confirm( '{not json' ) );
	$calls   = count( D10::$rate_calls );
	$valid   = [];
	for ( $i = 0; $i < 5; $i++ ) {
		$valid[] = fu_confirm( (string) json_encode( [ 'platform_order_id' => $n ] ) );
	}
	$missing = fu_confirm( (string) json_encode( [ 'platform_order_id' => 'YSJ999A0123456789ABCDEF' ] ) );
	fu_check( 'RL-7 確認失敗桶已滿時，目前嘗試的確認仍回 200 {"valid":true}，找不到的單回 200 {"valid":false}',
		array_fill( 0, 5, [ 200, [ 'valid' => true ] ] ) === $valid && [ 200, [ 'valid' => false ] ] === $missing );
	fu_check( 'RL-7 格式正確的確認請求沒有被計次', $calls === count( D10::$rate_calls ) );
	fu_check( 'RL-7 整格只用到 jkopay_confirm_invalid_request 這個鍵（與付款通知的失敗桶分開）',
		[] === array_values( array_filter( fu_rate_keys(), static fn( string $k ): bool => 'jkopay_confirm_invalid_request' !== $k ) ) );
} );

// =============================================================================
// S18：三則讀取失敗 log 補交易序號、狀態、金額（有界）
// =============================================================================
fu_cell( 'S18-1 controller 外層讀單失敗', static function (): void {
	$n = fu_first( 801 );
	D10::$read_faults = [ 'fail' ];
	$r = d10_callback( d10_tx( $n, 0, 'TS18801', '500' ) );
	D10::$read_faults = [];
	$logged = fu_logs( 'error', '讀取訂單失敗' );
	$ctx    = $logged[0]['context'] ?? null;
	fu_check( 'S18-1 回 500；error log 帶號碼、訂單 ID、原因，另補交易序號、狀態、金額',
		500 === $r->get_status() && 1 === count( $logged )
		&& [ 'final_price', 'parsed_order_id', 'platform_order_id', 'reason', 'status', 'trade_no' ] === fu_keys( $ctx )
		&& $n === ( $ctx['platform_order_id'] ?? null ) && 801 === ( $ctx['parsed_order_id'] ?? null ) && 'TS18801' === ( $ctx['trade_no'] ?? null )
		&& 0 === ( $ctx['status'] ?? null ) && '500' === ( $ctx['final_price'] ?? null ) );
	D10::$logs        = [];
	D10::$read_faults = [ 'fail' ];
	$tx = d10_tx( $n, 0, str_repeat( 'T', 200 ), [ 'nested' => 'x' ] );
	d10_callback( $tx );
	D10::$read_faults = [];
	$ctx = fu_logs( 'error', '讀取訂單失敗' )[0]['context'] ?? [];
	fu_check( 'S18-1 交易序號超長截到 64 字、金額不是純量記空字串；log 不含簽章、原始 body 或金鑰',
		64 === strlen( (string) ( $ctx['trade_no'] ?? '' ) ) && '' === ( $ctx['final_price'] ?? null ) && fu_clean_logs( fu_sig( $tx ) ) );
} );

fu_cell( 'S18-2 handler 進入時重讀失敗', static function (): void {
	$n = fu_first( 802 );
	D10::$read_faults = [ null, 'fail' ];
	$tx = d10_tx( $n, 0, 'TS18802', '500' );
	$r  = d10_callback( $tx );
	D10::$read_faults = [];
	$logged = fu_logs( 'error', '重新讀取訂單失敗' );
	$ctx    = $logged[0]['context'] ?? null;
	fu_check( 'S18-2 回 500；error log 帶訂單 ID、號碼、交易序號、狀態、金額、階段 entry_reread',
		500 === $r->get_status() && 1 === count( $logged )
		&& [ 'final_price', 'order_id', 'platform_order_id', 'stage', 'status', 'trade_no' ] === fu_keys( $ctx )
		&& 802 === ( $ctx['order_id'] ?? null ) && $n === ( $ctx['platform_order_id'] ?? null ) && 'TS18802' === ( $ctx['trade_no'] ?? null )
		&& 0 === ( $ctx['status'] ?? null ) && '500' === ( $ctx['final_price'] ?? null ) && 'entry_reread' === ( $ctx['stage'] ?? null )
		&& fu_clean_logs( fu_sig( $tx ) ) );
	fu_check( 'S18-2 讀取失敗不是落盤失敗：沒有 CRITICAL', [] === fu_critical() );
} );

/** 第一次街口嘗試送出後，在 Core 入帳讀取那一刻讓顧客在另一個請求重付換嘗試；$fail_at＝第幾次 YSOrder 讀取失敗。 */
function fu_stale( int $order_id, ?int $fail_at ): array {
	$n     = fu_first( $order_id );
	$fired = false;
	fu_on_core_read( $order_id, static function () use ( &$fired, $order_id ): void {
		$fired = true;
		d10_other_request( static fn(): array => d10_pay( $order_id, d10_repay( $order_id, D10::GATEWAY_ID, true ) ) );
	} );
	D10::$reads       = [];
	D10::$read_faults = null === $fail_at ? [] : array_merge( array_fill( 0, $fail_at - 1, null ), [ 'fail' ] );
	$r                = d10_callback( d10_tx( $n, 0, 'TST' . $order_id, '500' ) );
	D10::$read_faults = [];
	return [ $r, $fired, $n, D10::$reads ];
}

/**
 * handler 在入帳流程（settle）裡、Core 回 stale 之後的那次讀單：回它在 $reads 的位置與它是第幾次實際查詢（1 起算）。
 * 合併整合後 stale 重讀之後還會再交 Core 一次，重讀不再是最後一次讀單，改用夾具記下的呼叫者認。
 *
 * @return array{0:?int,1:?int}
 */
function fu_settle_reread( array $reads ): array {
	$real = 0;
	foreach ( $reads as $i => $read ) {
		if ( in_array( $read['effect'] ?? '', [ 'ok', 'fail', 'throw' ], true ) ) {
			$real++;
		}
		if ( \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler::class . '::settle' === ( $read['caller'] ?? '' ) ) {
			return [ $i, in_array( $read['effect'] ?? '', [ 'ok', 'fail', 'throw' ], true ) ? $real : null ];
		}
	}
	return [ null, null ];
}

fu_cell( 'S18-3 Core 回 stale 後重讀失敗', static function (): void {
	[ $control, $fired, , $reads ] = fu_stale( 803, null );
	// 合併整合（晚到成功照流程）：Core 回 stale 後重讀判成舊嘗試，交 Core 以舊嘗試入帳一次（不記遲到帳本）。
	fu_check( 'S18-3 對照（沒有讀取故障）：200、重讀判舊嘗試入帳一次、不記帳',
		$fired && 200 === $control->get_status() && 'mark_paid' === fu_action( $control ) && [] === fu_reasons( 803 ) && 1 === D10::paid_transitions( 803 ) );
	[ , $total ] = fu_settle_reread( $reads );
	fu_check( 'S18-3 對照：找得到 Core 回 stale 後 handler 的重讀，而且是一次實際查詢', is_int( $total ) && $total >= 3 );
	$total = is_int( $total ) ? $total : 1;

	D10::$logs = [];
	[ $r, $fired, $n ] = fu_stale( 804, $total );
	$logged = fu_logs( 'error', '重新讀取訂單失敗' );
	$ctx    = $logged[0]['context'] ?? null;
	fu_check( 'S18-3 stale 後的重讀失敗：回 500、沒有帳本、沒有入帳；error log 帶訂單 ID、號碼、交易序號、狀態、金額、階段 stale_reread',
		$fired && 500 === $r->get_status() && [] === D10::ledger( 804 ) && 0 === D10::paid_transitions( 804 ) && 1 === count( $logged )
		&& [ 'final_price', 'order_id', 'platform_order_id', 'stage', 'status', 'trade_no' ] === fu_keys( $ctx )
		&& 804 === ( $ctx['order_id'] ?? null ) && $n === ( $ctx['platform_order_id'] ?? null ) && 'TST804' === ( $ctx['trade_no'] ?? null )
		&& 0 === ( $ctx['status'] ?? null ) && '500' === ( $ctx['final_price'] ?? null ) && 'stale_reread' === ( $ctx['stage'] ?? null ) );
} );

// =============================================================================
// S17：夾具照真 Core 快取讀到的列；handler 的兩處 forget
// =============================================================================
fu_cell( 'S17-0 夾具自我檢查：讀到的列留在請求內快取', static function (): void {
	D10::seed( 900 );
	$first = YSOrder_find( 900 );
	D10::$rows[900]['status'] = 'cancelled';
	$cached = YSOrder_find( 900 );
	\YangSheep\Ecommerce\Models\YSOrder::forget( 900 );
	$fresh = YSOrder_find( 900 );
	fu_check( 'S17-0 沒 forget 時回快取裡的舊列（不查詢），forget 後重新查詢拿到新值',
		'pending' === ( $first->status ?? null ) && 'pending' === ( $cached->status ?? null ) && 'cancelled' === ( $fresh->status ?? null )
		&& [ 'ok', 'cached_row', 'ok' ] === array_map( static fn( array $x ): string => $x['effect'], D10::$reads ) );
	$other = d10_other_request( static fn(): ?object => YSOrder_find( 900 ) );
	fu_check( 'S17-0 另一個請求有自己的快取：結束後本請求的快取還在',
		'cancelled' === ( $other->status ?? null ) && isset( D10::$row_cache[900] ) );
} );

/** 讀單替身的包裝（S17-0 用）。 */
function YSOrder_find( int $id ): ?object {
	return \YangSheep\Ecommerce\Models\YSOrder::find( $id );
}

fu_cell( 'S17-A controller 讀單之後另一個請求重付：handler 進入時要重讀', static function (): void {
	$n     = fu_first( 901 );
	$fired = false;
	D10::$read_hooks[] = static function ( string $via, string $key ) use ( &$fired ): void {
		if ( $fired || 'find' !== $via || '901' !== $key ) {
			return;
		}
		$fired = true;
		// controller 剛讀到這張單（舊嘗試），另一個請求緊接著讓顧客重付換新嘗試。
		d10_other_request( static fn(): array => d10_pay( 901, d10_repay( 901, D10::GATEWAY_ID, true ) ) );
	};
	D10::$reads = [];
	$r = d10_callback( d10_tx( $n, 0, 'TS17901', '500' ) );
	// 合併整合（晚到成功照流程）：舊嘗試的款交 Core 入帳。原格分辨「handler 直接判舊嘗試」與「靠 Core 回 stale」用的是帳本原因，
	// 現在改看 Core 有沒有記「callback 屬於先前的付款嘗試」：handler 用舊列判成目前嘗試時 Core 會回 stale 並記這則。
	fu_check( 'S17-A 200、舊嘗試入帳一次、不記帳；handler 重讀拿到最新列、直接判成舊嘗試（Core 沒有回 stale，也沒有在 settle 裡重讀）',
		$fired && 200 === $r->get_status() && 'mark_paid' === fu_action( $r ) && [] === fu_reasons( 901 )
		&& 1 === D10::paid_transitions( 901 ) && $n !== ( D10::detail( 901 )['ys_jkopay_platform_order_id'] ?? '' )
		&& [] === fu_logs( 'warning', 'callback 屬於先前的付款嘗試', 'payment_lifecycle' )
		&& [ null, null ] === fu_settle_reread( D10::$reads ) );
	fu_check( 'S17-A 入帳的是這筆舊號碼：入帳號碼與入帳交易序號寫的是它，目前嘗試的號碼不被改回',
		$n === ( D10::detail( 901 )['ys_jkopay_paid_platform_order_id'] ?? null ) && 'TS17901' === ( D10::detail( 901 )['_ys_jkopay_paid_trade_no'] ?? null ) );
} );

fu_cell( 'S17-B Core 回 stale 後重讀拿到最新列', static function (): void {
	[ $r, $fired, $n, $reads ] = fu_stale( 902, null );
	[ $at ] = fu_settle_reread( $reads );
	$last   = null === $at ? [] : $reads[ $at ];
	// 合併整合（晚到成功照流程）：Core 回 stale 後重讀判成舊嘗試，交 Core 以舊嘗試入帳一次（不記遲到帳本）。
	fu_check( 'S17-B Core 入帳讀取時另一個請求重付：200、Core 回 stale 一次、重讀後判舊嘗試入帳一次、不記帳',
		$fired && 200 === $r->get_status() && 'mark_paid' === fu_action( $r ) && [] === fu_reasons( 902 ) && 1 === D10::paid_transitions( 902 )
		&& 1 === count( fu_logs( 'warning', 'callback 屬於先前的付款嘗試', 'payment_lifecycle' ) ) );
	fu_check( 'S17-B handler 在 stale 之後的那次讀單真的查詢（不是快取裡的舊列）', 'ok' === ( $last['effect'] ?? '' ) );
	fu_check( 'S17-B 號碼已換成新嘗試（重付確實發生在另一個請求）', $n !== ( D10::detail( 902 )['ys_jkopay_platform_order_id'] ?? '' ) );
} );

/** S17-C：把訂單標成帶結算契約的續訂單（帳期欄位、明細 type／訂閱 ID／帳期、結算契約鍵），清掉本請求快取。 */
function fu_mark_renewal( int $order_id ): void {
	D10::$rows[ $order_id ]['subscription_period_key'] = '2026-12';
	$detail                    = D10::detail( $order_id );
	$detail['type']            = 'subscription_renewal';
	$detail['subscription_id'] = 77;
	$detail['period_key']      = '2026-12';
	// Core YSSubscriptionSettlementSchedule::CONTRACT_KEY（寫字面值：不靠夾具的假類別也能建出這張單）。
	$detail['ys_renewal_schedule_contract'] = [ 'rule' => 'fixture' ];
	D10::set_detail( $order_id, $detail );
	\YangSheep\Ecommerce\Models\YSOrder::forget( $order_id );
}

fu_cell( 'S17-C 續約結算路徑：Core 用直接 SQL 的快照回 stale，handler 重讀前要 forget', static function (): void {
	$n            = fu_first( 903 );
	fu_mark_renewal( 903 );
	$renewal_core = method_exists( \YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::class, 'settle_owned_renewal_payment' );
	$fired        = false;
	$cached_old   = false;
	D10::$prepare_hooks[] = static function ( int $id ) use ( &$fired, &$cached_old, $n ): void {
		if ( $fired || 903 !== $id ) {
			return;
		}
		$fired = true;
		// Core 分流的那次 find() 已讀到舊嘗試的列（留在本請求快取）；另一個請求緊接著讓顧客重付換新嘗試，
		// 之後 prepare() 直接下 SQL 讀到的快照是新嘗試，Core 的付款嘗試守衛回 stale。
		d10_other_request( static fn(): array => d10_pay( 903, d10_repay( 903, D10::GATEWAY_ID, true ) ) );
		$cached     = D10::$row_cache[903] ?? null;
		$detail     = is_object( $cached ) ? json_decode( (string) ( $cached->payment_detail ?? '' ), true ) : null;
		$cached_old = is_array( $detail ) && $n === ( $detail['ys_jkopay_platform_order_id'] ?? null );
	};
	$sqls = [];
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$sqls ): void {
		if ( 903 === $id ) {
			$sqls[] = $sql;
		}
	};
	D10::$reads = [];
	$r     = d10_callback( d10_tx( $n, 0, 'TS17903', '500' ) );
	if ( ! $renewal_core ) {
		// Core 2.69.9 沒有續約結算路徑：續訂單照一般入帳，夾具的假續約類別一次都沒被呼叫（M14 在這版 Core 是等價突變）。
		fu_check( 'S17-C（Core 沒有續約結算路徑）續訂單照一般路徑入帳：200 mark_paid、入帳一次；假續約類別沒有被呼叫',
			200 === $r->get_status() && 'mark_paid' === fu_action( $r ) && 1 === D10::paid_transitions( 903 ) && [] === D10::$prepare_calls && ! $fired );
		return;
	}
	$star = array_values( array_filter( $sqls, static fn( string $s ): bool => str_starts_with( $s, 'SELECT * FROM' ) ) );
	$cas  = array_values( array_filter( $sqls, static fn( string $s ): bool => str_starts_with( $s, 'SELECT status, payment_detail, total' ) ) );
	[ $at ] = fu_settle_reread( D10::$reads );
	$last   = null === $at ? [] : D10::$reads[ $at ];
	// 合併整合（晚到成功照流程）：handler 重讀判成舊嘗試後，照舊嘗試的規則再交 Core 一次，所以續約路徑的 prepare() 會再走一次。
	fu_check( 'S17-C Core 走續約結算路徑：第一次 prepare() 直接 SQL 讀快照回 stale、重讀後以舊嘗試再交一次（共兩次），沒有走一般入帳的 CAS 讀取',
		$fired && [ 903, 903 ] === D10::$prepare_calls && 2 === count( $star ) && [] === $cas );
	fu_check( 'S17-C Core 回 stale 時本請求快取裡還是重付前的舊列；Core 記一則「先前的付款嘗試」warning',
		$cached_old && 1 === count( fu_logs( 'warning', 'callback 屬於先前的付款嘗試', 'payment_lifecycle' ) ) );
	// 原格的保護不變：handler 若沒 forget、用快取裡的舊列重新分類，號碼仍是「目前嘗試」，會記成 attempt_unattributable 進帳本。
	// 夾具不模擬續約入帳（accept_paid 丟例外），第二次交 Core 停在 Core 回 error：回 500＋一筆 CRITICAL，讓街口重送。
	$crit = fu_critical();
	fu_check( 'S17-C handler forget 後重讀拿到最新列、判成舊嘗試再交 Core（不是用舊列記成 attempt_unattributable）：沒有帳本；夾具停在 Core error → 500＋CRITICAL',
		500 === $r->get_status() && [] === fu_reasons( 903 ) && 0 === D10::paid_transitions( 903 ) && 'pending' === D10::status( 903 )
		&& 1 === count( $crit ) && 'persist_failed' === ( $crit[0]['context']['stage'] ?? null ) );
	fu_check( 'S17-C handler 在 stale 之後的那次讀單真的查詢（不是快取裡的舊列）', 'ok' === ( $last['effect'] ?? '' ) );
	fu_check( 'S17-C 號碼已換成新嘗試（重付確實發生在另一個請求）', $n !== ( D10::detail( 903 )['ys_jkopay_platform_order_id'] ?? '' ) );
} );

echo "\nREGRESSION d10r3fu_notify_ack_ratelimit_behavior PASS={$fu_pass} FAIL={$fu_fail}\n";
exit( $fu_fail > 0 ? 1 : 0 );
