<?php
/**
 * D10 R4：主控 12-04 轉達的使用者裁定（第 10、15、16、17 列）。
 *
 *   - 15 小數（ADD2 主控 12-07 改判，CTRL1015-JKO-ADD2-SCOPE 擴充）：結帳清單照常列出街口；送出、綁號、扣款前確認、
 *     退款金額都照商店進位設定取整（同一個進位函式）、不擋單；實收照取整比對規則（相鄰整元算相符）核對，
 *     照原值交 Core（Core 收不收見 d10r6_core_rounded_paid_behavior）；退款上限＝實收減已退。
 *   - 16 主機：一律用街口官方文件的 OnlinePay 主機（正式 onlinepay.jkopay.com、UAT test-onlinepay.jkopay.app）。
 *   - 17①：Entry 帶 confirm_url，確認端點回「這個編號現在付款會不會入帳」（參考既有 Woo 街口外掛的做法）。
 *   - 17②：付款通知的交易時間 trans_time 存進付款明細（帶 +08:00）。
 *   - 17③：Entry 帶 unredeem＝0。
 *   - 17④：可用發號空間不足、結果待確認的顧客訊息各自分開（整數金額限制的訊息 ADD2 拿掉：小數不再擋單）。
 *   - 審查 O-4：核心版本不足的提示用外掛自己的文字網域 ys-cart-jkopay。
 *
 * 用法：
 *   php -n -d sys_temp_dir=G:/tmp tests/regression/d10r4_rulings_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束。輸出只印固定文字，讓 stdout SHA256 可以跨樹比對。
 */

declare( strict_types = 1 );

use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayClient;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentAttempt;
use YangSheep\YSCartJkopay\Plugin;

$r4_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
$r4_options = is_array( $r4_options ) ? $r4_options : [];
$GLOBALS['d10_core_root']   = is_string( $r4_options['core-root'] ?? null ) ? $r4_options['core-root'] : '';
$GLOBALS['d10_plugin_root'] = is_string( $r4_options['plugin-root'] ?? null ) ? $r4_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
	echo "SKIP d10r4_rulings_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}

require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

// R4-DOMAIN：記下 __() 用的文字網域（夾具沒有定義 __()）。
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		$GLOBALS['r4_gettext'][] = [ $text, $domain ];
		return $text;
	}
}

$r4_pass = 0;
$r4_fail = 0;

const R4_NUMBERS_FULL   = '這張訂單建立街口付款的次數已達上限，這次沒有建立街口付款。請改用其他付款方式，或聯絡商店協助。';
const R4_RESULT_PENDING = '街口支付這次的建立結果還在確認中，請先不要重新付款。若已在街口 APP 完成付款，商店確認後會更新訂單；有疑問請聯絡商店。';
const R4_CONFIRM_URL    = 'https://shop.fixture.invalid/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm';

function r4_check( string $label, bool $ok ): void {
	global $r4_pass, $r4_fail;
	if ( $ok ) {
		echo "[PASS] {$label}\n";
		$r4_pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$r4_fail++;
}

/** 每格從乾淨狀態開始，並照外掛真實的載入路徑註冊 hook。 */
function r4_cell( string $name, callable $body ): void {
	echo "## {$name}\n";
	D10::reset();
	if ( class_exists( Plugin::class ) ) {
		Plugin::instance()->init();
	}
	try {
		$body();
	} catch ( \Throwable $error ) {
		r4_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
	}
}

/** @return array<string,mixed> 最後一次送出的 Entry。 */
function r4_last_entry(): array {
	$calls = D10::calls( '/platform/entry' );
	return [] === $calls ? [] : $calls[ count( $calls ) - 1 ];
}

/** 建單、第一次嘗試送出；回號碼。 */
function r4_first( int $order_id, array $over = [] ): string {
	D10::seed( $order_id, $over );
	d10_pay( $order_id, d10_checkout( $order_id ) );
	return (string) ( r4_last_entry()['payload']['platform_order_id'] ?? '' );
}

/** 逾時後重付街口並送出；回新號碼。 */
function r4_again( int $order_id ): string {
	d10_expire( $order_id );
	d10_pay( $order_id, d10_repay( $order_id ) );
	return (string) ( r4_last_entry()['payload']['platform_order_id'] ?? '' );
}

/** @return array{0:int,1:mixed} 扣款前確認的 HTTP 狀態與回覆內容。 */
function r4_confirm( string $body ): array {
	$response = YSJkopayCallbackController::handle_confirm( new WP_REST_Request( $body ) );
	return [ $response->get_status(), $response->get_data() ];
}

/** @return array{0:int,1:mixed} */
function r4_confirm_number( string $number ): array {
	return r4_confirm( (string) json_encode( [ 'platform_order_id' => $number ] ) );
}

function r4_is_valid( array $reply ): bool {
	return 200 === $reply[0] && [ 'valid' => true ] === $reply[1];
}

function r4_is_invalid( array $reply, int $status = 200 ): bool {
	return $status === $reply[0] && [ 'valid' => false ] === $reply[1];
}

function r4_logs( string $level, string $channel, string $message ): int {
	return count( array_filter( D10::$logs, static fn( array $l ): bool => $level === $l['level'] && $channel === $l['channel'] && $message === $l['message'] ) );
}

// =============================================================================
// R4-DEC（ADD2，主控 12-07 改判裁定 15，並照 CTRL1015-JKO-ADD2-SCOPE 擴充）：台灣金流不送小數，但不擋單。
//   - 送出、綁號（CAS 內）、扣款前確認、退款金額都用同一個進位函式 YSJkopayPaymentAttempt::charge_amount()：
//     照 Core PAYUNi 的寫法用 YSPriceHelper::round()（商店進位設定）取整；送出時的進位設定記進付款明細（ys_jkopay_rounding）。
//   - 付款成功通知與查單：目前嘗試要等於送出的凍結金額，而且是訂單金額相鄰的整數元（取整比對規則）；
//     街口實收照原值當 paid_amount 交 Core（不改值），收不收由 Core 決定（見 d10r6_core_rounded_paid_behavior）。
//   - 退款上限＝街口實收減已退（已退也照進位設定取整）。
// 三種進位設定各一格；讀不到進位設定（舊 Core 沒有 YSPriceHelper）的那一格在 d10r5_rounding_fallback_behavior。
// =============================================================================
const R4_ROUNDING_CASES = [
	'floor' => [ '500.50' => 500, '500.01' => 500, '1.99' => 1 ],
	'ceil'  => [ '500.50' => 501, '500.01' => 501, '1.99' => 2 ],
	'round' => [ '500.50' => 501, '500.01' => 500, '1.99' => 2 ],
];
/** 送出 500.01 之後把訂單金額改成這個值：凍結金額仍是相鄰的整數元，但照進位設定取整已經不是它。 */
const R4_CONFIRM_SHIFT = [ 'floor' => '499.60', 'ceil' => '501.40', 'round' => '500.60' ];
/** 退款金額照進位設定取整（null＝取整後不到 1 元，送出前拒絕）。 */
const R4_REFUND_ROUNDING = [
	'floor' => [ '100.40' => 100, '100.50' => 100, '0.40' => null ],
	'ceil'  => [ '100.40' => 101, '100.50' => 101, '0.40' => 1 ],
	'round' => [ '100.40' => 100, '100.50' => 101, '0.40' => null ],
];
/** 已退 100.50 元照進位設定取整後的金額。 */
const R4_REFUNDED_ROUNDED = [ 'floor' => 100, 'ceil' => 101, 'round' => 101 ];

/** @return list<string> 付款明細 notes 裡的備註文字（依序）。 */
function r4_notes( int $order_id ): array {
	$notes = D10::detail( $order_id )['notes'] ?? [];
	if ( ! is_array( $notes ) ) {
		return [];
	}
	return array_values( array_map( static fn( mixed $n ): string => is_array( $n ) ? (string) ( $n['note'] ?? '' ) : '', $notes ) );
}

/** @return list<array<string,mixed>> 送到街口退款端點的請求。 */
function r4_refunds(): array {
	return array_values( array_map( static fn( array $c ): array => (array) ( $c['payload'] ?? [] ), D10::calls( '/platform/refund' ) ) );
}

/** 直接改訂單列的欄位，並照真 Core 讓下一次讀單拿到新值。 */
function r4_set_row( int $order_id, string $column, string $value ): void {
	D10::$rows[ $order_id ][ $column ] = $value;
	\YangSheep\Ecommerce\Models\YSOrder::forget( $order_id );
}

/**
 * 已由街口收款入帳的訂單（直接建列，只給退款用）：付款號碼＝目前號碼、送出時凍結的金額、Core 記下的 paid_amount（null＝沒記）。
 */
function r4_settled( int $order_id, string $total, int $frozen, mixed $paid_amount, string $refunded = '0.00' ): void {
	$number = 'YSJ' . $order_id . 'A0123456789ABCDEF';
	$detail = [
		'ys_jkopay_platform_order_id'      => $number,
		'mer_trade_no'                     => $number,
		'ys_jkopay_paid_platform_order_id' => $number,
		'ys_jkopay_amount'                 => $frozen,
	];
	if ( null !== $paid_amount ) {
		$detail['paid_amount'] = $paid_amount;
	}
	D10::seed( $order_id, [
		'status'          => 'processing',
		'total'           => $total,
		'gateway_id'      => D10::GATEWAY_ID,
		'refunded_amount' => $refunded,
		'payment_detail'  => (string) json_encode( $detail, JSON_PRESERVE_ZERO_FRACTION ),
	] );
}

/** 退款超過街口實收可退金額時的拒絕訊息。 */
function r4_refund_over( int $want, int $left, int $paid, int $refunded ): string {
	return sprintf( '退款金額（$%d）超過街口實收可退金額（$%d；實收 $%d，已退 $%d）。', $want, $left, $paid, $refunded );
}

/** 相鄰的另一個整數元（訂單金額有小數時，無條件捨去與無條件進位兩個整數元裡不是 $expected 的那一個）。 */
function r4_other_adjacent( int $expected, string $total ): int {
	return $expected === (int) floor( (float) $total ) ? $expected + 1 : $expected - 1;
}

foreach ( R4_ROUNDING_CASES as $r4_rounding => $r4_cases ) {
	r4_cell( "R4-DEC 小數金額照進位設定取整（進位 {$r4_rounding}）", static function () use ( $r4_rounding, $r4_cases ): void {
		D10::$settings['price_rounding'] = $r4_rounding;
		$gateway = new YSJkopayGateway();
		r4_check( "R4-DEC（{$r4_rounding}）結帳清單：小數金額（500.5、500.01、1.99、1.5、'500.50'、order_total 500.5）照常列出街口",
			true === $gateway->is_available( [ 'total' => 500.5 ] ) && true === $gateway->is_available( [ 'total' => 500.01 ] )
			&& true === $gateway->is_available( [ 'total' => 1.99 ] ) && true === $gateway->is_available( [ 'total' => 1.5 ] )
			&& true === $gateway->is_available( [ 'total' => '500.50' ] ) && true === $gateway->is_available( [ 'order_total' => 500.5 ] ) );
		r4_check( "R4-DEC（{$r4_rounding}）結帳清單：整數金額照常列出、低於 1 元照舊不列",
			true === $gateway->is_available( [ 'total' => 500.0 ] ) && true === $gateway->is_available( [ 'total' => '500.00' ] )
			&& false === $gateway->is_available( [ 'total' => 0.5 ] ) );

		// 送出：180＝500.50、181＝500.01、182＝1.99
		$numbers  = [];
		$order_id = 180;
		foreach ( $r4_cases as $total => $expected ) {
			$total = (string) $total;
			D10::seed( $order_id, [ 'total' => $total ] );
			$res    = d10_pay( $order_id, d10_checkout( $order_id ) );
			$entry  = r4_last_entry()['payload'] ?? [];
			$detail = D10::detail( $order_id );
			r4_check( "R4-DEC（{$r4_rounding}）訂單金額 {$total}：照進位設定送出 {$expected} 元（Entry 的 total_price、final_price 與凍結金額相同），付款明細記下送出時的進位設定",
				true === ( $res['result']['success'] ?? null ) && YSPaymentDispatch::STATE_SUBMITTED === $res['state']
				&& $expected === ( $entry['total_price'] ?? null ) && $expected === ( $entry['final_price'] ?? null )
				&& $expected === ( $detail['ys_jkopay_amount'] ?? null ) && $r4_rounding === ( $detail['ys_jkopay_rounding'] ?? null ) );
			$numbers[ $order_id ] = [ (string) ( $entry['platform_order_id'] ?? '' ), $total, $expected ];
			$order_id++;
		}
		r4_check( "R4-DEC（{$r4_rounding}）小數金額不再擋單：沒有「未送出街口交易」的 error log",
			0 === r4_logs( 'error', 'jkopay', '訂單金額有小數，街口只收整數元，未送出街口交易' ) && 3 === count( D10::calls( '/platform/entry' ) ) );

		D10::seed( 183, [ 'total' => '500.00' ] );
		$res = d10_pay( 183, d10_checkout( 183 ) );
		r4_check( "R4-DEC（{$r4_rounding}）訂單金額 500.00（對照）：照常送出 500，不記進位設定",
			true === ( $res['result']['success'] ?? null ) && 500 === ( r4_last_entry()['payload']['final_price'] ?? null )
			&& ! array_key_exists( 'ys_jkopay_rounding', D10::detail( 183 ) ) );

		// 180：扣款前確認（凍結金額＝訂單金額照進位設定取整的結果）
		[ $number, $total, $expected ] = $numbers[180];
		r4_check( "R4-DEC（{$r4_rounding}）扣款前確認：凍結的 {$expected} 元等於訂單金額 {$total} 照進位設定取整的結果，回 {\"valid\":true}",
			r4_is_valid( r4_confirm_number( $number ) ) );

		// 179：扣款前確認用同一個進位函式（不是相鄰規則）：送出後訂單金額變動，凍結金額仍相鄰、但照進位設定取整已不是它 → 不扣款
		$shift = R4_CONFIRM_SHIFT[ $r4_rounding ];
		$m179  = r4_first( 179, [ 'total' => '500.01' ] );
		$sent  = D10::detail( 179 )['ys_jkopay_amount'] ?? null;
		r4_set_row( 179, 'total', $shift );
		r4_check( "R4-DEC（{$r4_rounding}）送出 500.01 → {$r4_cases['500.01']} 元後訂單金額改成 {$shift}（凍結金額仍相鄰，但照進位設定取整不再是它）：扣款前確認回 {\"valid\":false}",
			'' !== $m179 && $r4_cases['500.01'] === $sent && r4_is_invalid( r4_confirm_number( $m179 ) ) );

		// 176：讀訂單金額之後、綁號 CAS 之前訂單金額被改（審查突變 MR21）→ 綁號判 amount_mismatch，不送 Entry
		D10::seed( 176, [ 'total' => '500.50' ] );
		$dispatch = d10_checkout( 176 );
		$changed  = false;
		D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$changed ): void {
			if ( 176 === $id && ! $changed && str_contains( $sql, 'total' ) ) {
				$changed                 = true;
				D10::$rows[176]['total'] = '600.50';
			}
		};
		$before            = count( D10::calls( '/platform/entry' ) );
		$res               = d10_pay( 176, $dispatch );
		D10::$select_hooks = [];
		$bind_logs         = array_values( array_filter( D10::$logs, static fn( array $l ): bool => 'jkopay' === $l['channel']
			&& '付款嘗試綁定失敗，未送出街口交易' === $l['message'] && 176 === ( $l['context']['order_id'] ?? null ) ) );
		r4_check( "R4-DEC（{$r4_rounding}）讀訂單金額 500.50 之後、綁號之前金額被改成 600.50：綁號判 amount_mismatch，不送 Entry、不綁號",
			$changed && false === ( $res['result']['success'] ?? null ) && '街口支付無法建立這次付款，請重新整理後再試。' === ( $res['result']['message'] ?? null )
			&& $before === count( D10::calls( '/platform/entry' ) ) && 1 === count( $bind_logs ) && 'amount_mismatch' === ( $bind_logs[0]['context']['decision'] ?? null )
			&& ! array_key_exists( 'ys_jkopay_platform_order_id', D10::detail( 176 ) ) );

		// 177：綁號 CAS 比的是同一個進位函式的結果（不是相鄰規則）：讀到 500.50 之後、綁號之前金額改成 500.40（仍相鄰）。
		//      無條件捨去、無條件進位取整結果不變 → 照常綁號送出；四捨五入 501 → 500 不同 → amount_mismatch、不送
		D10::seed( 177, [ 'total' => '500.50' ] );
		$dispatch = d10_checkout( 177 );
		$changed  = false;
		D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$changed ): void {
			if ( 177 === $id && ! $changed && str_contains( $sql, 'total' ) ) {
				$changed                 = true;
				D10::$rows[177]['total'] = '500.40';
			}
		};
		$before            = count( D10::calls( '/platform/entry' ) );
		$res               = d10_pay( 177, $dispatch );
		D10::$select_hooks = [];
		$bind_logs         = array_values( array_filter( D10::$logs, static fn( array $l ): bool => 'jkopay' === $l['channel']
			&& '付款嘗試綁定失敗，未送出街口交易' === $l['message'] && 177 === ( $l['context']['order_id'] ?? null ) ) );
		if ( 'round' === $r4_rounding ) {
			r4_check( 'R4-DEC（round）讀訂單金額 500.50（送 501）之後、綁號之前金額改成 500.40（四捨五入是 500，仍相鄰）：綁號判 amount_mismatch，不送 Entry',
				$changed && false === ( $res['result']['success'] ?? null ) && $before === count( D10::calls( '/platform/entry' ) )
				&& 1 === count( $bind_logs ) && 'amount_mismatch' === ( $bind_logs[0]['context']['decision'] ?? null )
				&& ! array_key_exists( 'ys_jkopay_platform_order_id', D10::detail( 177 ) ) );
		} else {
			$want = $r4_cases['500.50'];
			r4_check( "R4-DEC（{$r4_rounding}）讀訂單金額 500.50 之後、綁號之前金額改成 500.40（照進位設定取整仍是 {$want}）：照常綁號送出 {$want} 元",
				$changed && true === ( $res['result']['success'] ?? null ) && $before + 1 === count( D10::calls( '/platform/entry' ) )
				&& $want === ( r4_last_entry()['payload']['final_price'] ?? null ) && $want === ( D10::detail( 177 )['ys_jkopay_amount'] ?? null )
				&& [] === $bind_logs );
		}

		// 181：通知金額是訂單金額相鄰的另一個整數元，但不是送出的凍結金額 → 外掛先擋（不交 Core）、記帳本
		[ $number, $total, $expected ] = $numbers[181];
		$other = r4_other_adjacent( $expected, $total );
		d10_callback( d10_tx( $number, 0, 'TX181', (string) $other ) );
		r4_check( "R4-DEC（{$r4_rounding}）訂單金額 {$total}、送出 {$expected}，通知金額 {$other}（相鄰但不是送出的金額）：不入帳、記一筆遲到帳本",
			'pending' === D10::status( 181 ) && 0 === D10::paid_transitions( 181 ) && 1 === count( D10::ledger( 181 ) )
			&& 'amount_mismatch' === ( D10::ledger( 181 )[0]['reason'] ?? null ) );

		// 182：查單金額是相鄰的另一個整數元、不是送出的凍結金額 → 暫緩、不交 Core
		[ $number, $total, $expected ] = $numbers[182];
		$other = r4_other_adjacent( $expected, $total );
		d10_inquiry( [ d10_tx( $number, 0, 'TQ182', (string) $other ) ] );
		$queried = d10_reconcile( 182 );
		r4_check( "R4-DEC（{$r4_rounding}）訂單金額 {$total}、送出 {$expected}，查單金額 {$other}（相鄰但不是送出的金額）：暫緩、不交 Core 入帳",
			'hold' === $queried['action'] && null === $queried['response'] && 'pending' === D10::status( 182 ) && 0 === D10::paid_transitions( 182 ) );

		// 189：小數訂單已由街口收款入帳（Core 記下的 paid_amount＝街口實收）：退款上限＝實收減已退
		$expected = $r4_cases['500.50'];
		r4_settled( 189, '500.50', $expected, (float) $expected );
		$refund = $gateway->process_refund( 189, (float) ( $expected + 1 ), '多退', [ 'refund_request_id' => 'r4-dec-over' ] );
		r4_check( "R4-DEC（{$r4_rounding}）退款 " . ( $expected + 1 ) . " 元超過街口實收 {$expected} 元：送出前拒絕（可重試），不送街口、不寫退款憑證",
			false === ( $refund['success'] ?? null ) && 'rejected_terminal' === ( $refund['outcome'] ?? null )
			&& r4_refund_over( $expected + 1, $expected, $expected, 0 ) === ( $refund['message'] ?? null )
			&& [] === r4_refunds() && ! array_key_exists( '_ys_jkopay_refunds', D10::detail( 189 ) ) );
		$refund = $gateway->process_refund( 189, (float) $expected, '全退', [ 'refund_request_id' => 'r4-dec-full' ] );
		r4_check( "R4-DEC（{$r4_rounding}）退款 {$expected} 元（等於實收）：照常送出",
			true === ( $refund['success'] ?? null ) && 1 === count( r4_refunds() ) && $expected === ( r4_refunds()[0]['refund_amount'] ?? null ) );
		$refunded = R4_REFUNDED_ROUNDED[ $r4_rounding ];
		$left     = $expected - $refunded;
		r4_set_row( 189, 'refunded_amount', '100.50' );
		$refund = $gateway->process_refund( 189, (float) ( $left + 1 ), '部分多退', [ 'refund_request_id' => 'r4-dec-part-over' ] );
		r4_check( "R4-DEC（{$r4_rounding}）已退 100.50 元（照進位設定取整成 {$refunded}），再退 " . ( $left + 1 ) . " 元超過可退 {$left} 元：送出前拒絕",
			false === ( $refund['success'] ?? null ) && 'rejected_terminal' === ( $refund['outcome'] ?? null )
			&& r4_refund_over( $left + 1, $left, $expected, $refunded ) === ( $refund['message'] ?? null ) && 1 === count( r4_refunds() ) );
		$refund = $gateway->process_refund( 189, (float) $left, '部分退', [ 'refund_request_id' => 'r4-dec-part' ] );
		r4_check( "R4-DEC（{$r4_rounding}）已退 100.50 元，再退 {$left} 元（等於可退金額）：照常送出",
			true === ( $refund['success'] ?? null ) && 2 === count( r4_refunds() ) && $left === ( r4_refunds()[1]['refund_amount'] ?? null ) );
		r4_set_row( 189, 'refunded_amount', (string) $expected );
		$refund = $gateway->process_refund( 189, 1.0, '再退', [ 'refund_request_id' => 'r4-dec-more' ] );
		r4_check( "R4-DEC（{$r4_rounding}）實收已全數退回後再退 1 元：送出前拒絕，不送街口",
			false === ( $refund['success'] ?? null ) && 'rejected_terminal' === ( $refund['outcome'] ?? null ) && 2 === count( r4_refunds() ) );
		$refund = $gateway->process_refund( 189, (float) $expected, '全退', [ 'refund_request_id' => 'r4-dec-full' ] );
		r4_check( "R4-DEC（{$r4_rounding}）同一筆退款請求重送（沿用退款編號）：不再核實收上限，照原退款編號再送一次（街口依退款編號去重）",
			true === ( $refund['success'] ?? null ) && 3 === count( r4_refunds() )
			&& '' !== (string) ( r4_refunds()[0]['refund_order_id'] ?? '' ) && ( r4_refunds()[0]['refund_order_id'] ?? null ) === ( r4_refunds()[2]['refund_order_id'] ?? null ) );

		// 178：退款金額照進位設定取整（審查突變 MR26：不能用四捨五入或無條件進位代替商店設定）
		r4_settled( 178, '500.00', 500, 500.0 );
		foreach ( R4_REFUND_ROUNDING[ $r4_rounding ] as $asked => $want ) {
			$asked  = (string) $asked;
			$sent   = count( r4_refunds() );
			$refund = $gateway->process_refund( 178, (float) $asked, '部分退款', [ 'refund_request_id' => 'r4-dec-round-' . $asked ] );
			$calls  = r4_refunds();
			if ( null === $want ) {
				r4_check( "R4-DEC（{$r4_rounding}）退款 {$asked} 元：照進位設定取整後不到 1 元，送出前拒絕（退款金額不正確），不送街口",
					false === ( $refund['success'] ?? null ) && 'rejected_terminal' === ( $refund['outcome'] ?? null )
					&& '退款金額不正確。' === ( $refund['message'] ?? null ) && $sent === count( $calls ) );
				continue;
			}
			r4_check( "R4-DEC（{$r4_rounding}）退款 {$asked} 元：照進位設定取整送出 {$want} 元",
				true === ( $refund['success'] ?? null ) && $sent + 1 === count( $calls ) && $want === ( $calls[ count( $calls ) - 1 ]['refund_amount'] ?? null ) );
		}
	} );
}

r4_cell( 'R4-DEC 整數金額訂單（對照）', static function (): void {
	D10::$settings['price_rounding'] = 'ceil';
	$m = r4_first( 185 );
	d10_callback( d10_tx( $m, 0, 'TX185', '500' ) );
	$detail = D10::detail( 185 );
	r4_check( 'R4-DEC 整數金額訂單入帳：街口實收 500 元照原值交 Core（付款明細 paid_amount＝500），不記進位設定、外掛不加備註',
		'processing' === D10::status( 185 ) && 1 === D10::paid_transitions( 185 ) && 500.0 === (float) ( $detail['paid_amount'] ?? 0 )
		&& ! array_key_exists( 'ys_jkopay_rounding', $detail )
		&& [] === array_values( array_filter( r4_notes( 185 ), static fn( string $n ): bool => str_starts_with( $n, '街口實收' ) ) ) );
	$gateway = new YSJkopayGateway();
	$refund  = $gateway->process_refund( 185, 501.0, '多退', [ 'refund_request_id' => 'r4-dec-int-over' ] );
	r4_check( 'R4-DEC 整數金額訂單退款 501 元超過街口實收 500 元：送出前拒絕，不送街口',
		false === ( $refund['success'] ?? null ) && 'rejected_terminal' === ( $refund['outcome'] ?? null )
		&& r4_refund_over( 501, 500, 500, 0 ) === ( $refund['message'] ?? null ) && [] === r4_refunds() );
	$refund = $gateway->process_refund( 185, 500.0, '全退', [ 'refund_request_id' => 'r4-dec-int' ] );
	r4_check( 'R4-DEC 整數金額訂單退款 500 元（等於實收）：照常送出',
		true === ( $refund['success'] ?? null ) && 500 === ( r4_refunds()[0]['refund_amount'] ?? null ) );
} );

r4_cell( 'R4-DEC 退款的已退金額扣掉金流以外的人工退款紀錄', static function (): void {
	D10::$settings['price_rounding'] = 'floor';
	// 184：500 元已由街口收款；訂單已退 300 元，其中 200 元是金流以外（現金、匯款）的人工退款紀錄，街口那邊只退過 100 元。
	r4_settled( 184, '500.00', 500, 500.0, '300.00' );
	$detail            = D10::detail( 184 );
	$detail['refunds'] = [
		[ 'type' => 'manual_record', 'channel' => 'outside', 'amount' => 200.0 ],
		[ 'type' => 'gateway', 'amount' => 100.0 ],
	];
	r4_set_row( 184, 'payment_detail', (string) json_encode( $detail, JSON_PRESERVE_ZERO_FRACTION ) );
	$gateway = new YSJkopayGateway();
	// Core 有退款基準（YSRefundChannel::provider_baseline，3.0.2 起）：已退 300 − 人工 200 ＝ 100，可退 400；
	// 舊 Core 沒有：已退照進位設定取整 300，可退 200。
	$baseline = method_exists( '\\YangSheep\\Ecommerce\\Services\\Payment\\YSRefundChannel', 'provider_baseline' );
	$refunded = $baseline ? 100 : 300;
	$left     = 500 - $refunded;
	$refund   = $gateway->process_refund( 184, (float) ( $left + 1 ), '多退', [ 'refund_request_id' => 'r4-dec-outside-over' ] );
	r4_check( 'R4-DEC 已退 300 元（其中 200 元是金流以外的人工紀錄）：' . ( $baseline ? 'Core 有退款基準，已退以 100 元計' : '舊 Core 沒有退款基準，已退以 300 元計' )
		. "，退 " . ( $left + 1 ) . " 元超過可退 {$left} 元：送出前拒絕",
		false === ( $refund['success'] ?? null ) && 'rejected_terminal' === ( $refund['outcome'] ?? null )
		&& r4_refund_over( $left + 1, $left, 500, $refunded ) === ( $refund['message'] ?? null ) && [] === r4_refunds() );
	$refund = $gateway->process_refund( 184, (float) $left, '退可退金額', [ 'refund_request_id' => 'r4-dec-outside' ] );
	r4_check( "R4-DEC 已退 300 元（其中 200 元是金流以外的人工紀錄）：退 {$left} 元（等於可退金額）照常送出",
		true === ( $refund['success'] ?? null ) && 1 === count( r4_refunds() ) && $left === ( r4_refunds()[0]['refund_amount'] ?? null ) );
} );

r4_cell( 'R4-DEC 送出後訂單金額被改（小數）', static function (): void {
	D10::$settings['price_rounding'] = 'ceil';
	// 186：送出 500.50 → 501 後訂單金額改成 600.50；付款成功通知 501 元（等於凍結金額，但不是新訂單金額相鄰的整數元）
	$m186 = r4_first( 186, [ 'total' => '500.50' ] );
	r4_set_row( 186, 'total', '600.50' );
	r4_check( 'R4-DEC 送出 501 元後訂單金額改成 600.50：扣款前確認回 {"valid":false}', r4_is_invalid( r4_confirm_number( $m186 ) ) );
	d10_callback( d10_tx( $m186, 0, 'TX186', '501' ) );
	r4_check( 'R4-DEC 送出 501 元後訂單金額改成 600.50，付款成功通知 501 元：不入帳、記一筆遲到帳本（金額不符）',
		'pending' === D10::status( 186 ) && 0 === D10::paid_transitions( 186 ) && 1 === count( D10::ledger( 186 ) )
		&& 'amount_mismatch' === ( D10::ledger( 186 )[0]['reason'] ?? null ) && ! array_key_exists( 'ys_jkopay_paid_platform_order_id', D10::detail( 186 ) ) );

	// 187：同樣情況走主動查詢
	$m187 = r4_first( 187, [ 'total' => '500.50' ] );
	r4_set_row( 187, 'total', '600.50' );
	d10_inquiry( [ d10_tx( $m187, 0, 'TQ187', '501' ) ] );
	$queried = d10_reconcile( 187 );
	r4_check( 'R4-DEC 送出 501 元後訂單金額改成 600.50，查單金額 501 元：暫緩、不入帳',
		'hold' === $queried['action'] && null === $queried['response'] && 'pending' === D10::status( 187 ) && 0 === D10::paid_transitions( 187 ) );

	// 188：小數金額的嘗試之後，訂單金額改成整數再重付：新嘗試不帶上一輪的進位設定
	r4_first( 188, [ 'total' => '500.50' ] );
	$first = D10::detail( 188 )['ys_jkopay_rounding'] ?? null;
	r4_set_row( 188, 'total', '500.00' );
	$m188   = r4_again( 188 );
	$detail = D10::detail( 188 );
	r4_check( 'R4-DEC 小數金額嘗試後訂單金額改成 500.00 再重付：送出 500 元，付款明細拿掉上一輪的進位設定',
		'ceil' === $first && '' !== $m188 && 500 === ( r4_last_entry()['payload']['final_price'] ?? null )
		&& 500 === ( $detail['ys_jkopay_amount'] ?? null ) && ! array_key_exists( 'ys_jkopay_rounding', $detail ) );
} );

/** 扣款前確認回覆不可扣款的 warning log 裡，這張訂單、原因是 $reason 的筆數。 */
function r4_confirm_refusals( int $order_id, string $reason ): int {
	return count( array_filter( D10::$logs, static fn( array $l ): bool => 'warning' === $l['level'] && 'jkopay_confirm' === $l['channel']
		&& '扣款前確認：回覆不可扣款' === $l['message'] && $order_id === ( $l['context']['order_id'] ?? null ) && $reason === ( $l['context']['reason'] ?? null ) ) );
}

// 192：送出後訂單金額讀不出、是 0 元，或照進位設定取整後不到 1 元（同一個進位函式回 null）→ 扣款前確認不能當成可付款。
r4_cell( 'R4-DEC 扣款前確認：送出後訂單金額讀不出、0 元或取整後不到 1 元', static function (): void {
	D10::$settings['price_rounding'] = 'floor';
	$m192 = r4_first( 192, [ 'total' => '500.50' ] );
	r4_check( 'R4-DEC（floor）送出 500.50 → 500 元，扣款前確認（對照）：{"valid":true}',
		'' !== $m192 && 500 === ( D10::detail( 192 )['ys_jkopay_amount'] ?? null ) && r4_is_valid( r4_confirm_number( $m192 ) ) );
	$changed = [ '' => '空字串，讀不出', 'abc' => '不是數字，讀不出', '0.00' => '0 元', '0.40' => '無條件捨去後是 0 元' ];
	foreach ( $changed as $total => $why ) {
		$total = (string) $total;
		r4_set_row( 192, 'total', $total );
		$before = r4_confirm_refusals( 192, 'amount_changed' );
		r4_check( "R4-DEC（floor）送出 500 元後訂單金額改成 '{$total}'（{$why}）：扣款前確認回 {\"valid\":false}（原因 amount_changed）",
			r4_is_invalid( r4_confirm_number( $m192 ) ) && $before + 1 === r4_confirm_refusals( 192, 'amount_changed' ) );
	}
	r4_set_row( 192, 'total', '500.50' );
	r4_check( 'R4-DEC（floor）訂單金額改回 500.50：扣款前確認回 {"valid":true}', r4_is_valid( r4_confirm_number( $m192 ) ) );
} );

// 193、194：扣款前確認照目前的進位設定取整。送出後店家改了進位設定、照新設定取整不再是送出的金額 → 不扣款；
//          取整結果沒變（無條件進位改成四捨五入，500.50 都是 501）時仍可扣款。
r4_cell( 'R4-DEC 扣款前確認：送出後進位設定被改', static function (): void {
	D10::$settings['price_rounding'] = 'floor';
	$m193 = r4_first( 193, [ 'total' => '500.50' ] );
	r4_check( 'R4-DEC 進位 floor 送出 500.50 → 500 元，扣款前確認（對照）：{"valid":true}',
		'' !== $m193 && 500 === ( D10::detail( 193 )['ys_jkopay_amount'] ?? null ) && 'floor' === ( D10::detail( 193 )['ys_jkopay_rounding'] ?? null )
		&& r4_is_valid( r4_confirm_number( $m193 ) ) );
	foreach ( [ 'ceil', 'round' ] as $mode ) {
		D10::$settings['price_rounding'] = $mode;
		$before = r4_confirm_refusals( 193, 'amount_changed' );
		r4_check( "R4-DEC 進位 floor 送出 500 元後，設定改成 {$mode}（500.50 照新設定是 501）：扣款前確認回 {\"valid\":false}（原因 amount_changed）",
			r4_is_invalid( r4_confirm_number( $m193 ) ) && $before + 1 === r4_confirm_refusals( 193, 'amount_changed' ) );
	}
	D10::$settings['price_rounding'] = 'floor';
	r4_check( 'R4-DEC 進位設定改回 floor：扣款前確認回 {"valid":true}', r4_is_valid( r4_confirm_number( $m193 ) ) );

	D10::$settings['price_rounding'] = 'ceil';
	$m194 = r4_first( 194, [ 'total' => '500.50' ] );
	r4_check( 'R4-DEC 進位 ceil 送出 500.50 → 501 元，扣款前確認（對照）：{"valid":true}',
		'' !== $m194 && 501 === ( D10::detail( 194 )['ys_jkopay_amount'] ?? null ) && r4_is_valid( r4_confirm_number( $m194 ) ) );
	D10::$settings['price_rounding'] = 'floor';
	$before = r4_confirm_refusals( 194, 'amount_changed' );
	r4_check( 'R4-DEC 進位 ceil 送出 501 元後，設定改成 floor（500.50 照新設定是 500）：扣款前確認回 {"valid":false}（原因 amount_changed）',
		r4_is_invalid( r4_confirm_number( $m194 ) ) && $before + 1 === r4_confirm_refusals( 194, 'amount_changed' ) );
	D10::$settings['price_rounding'] = 'round';
	r4_check( 'R4-DEC 進位 ceil 送出 501 元後，設定改成 round（500.50 照新設定仍是 501）：扣款前確認回 {"valid":true}',
		r4_is_valid( r4_confirm_number( $m194 ) ) );
} );

r4_cell( 'R4-DEC 入帳 CAS 前換嘗試、訂單金額也改了（舊嘗試規則重核）', static function (): void {
	D10::$settings['price_rounding'] = 'ceil';
	// 191：送出 500.50 → 501；付款成功通知進來、交 Core 入帳的 CAS 之前，顧客在另一個請求把訂單金額改成 600.50 並重付（新嘗試送 601）。
	// Core 回嘗試已改變 → 外掛重讀判成舊嘗試的款，照舊嘗試規則用最新訂單金額重核：501 不是 600.50 相鄰的整數元 → 金額不符，不再交 Core。
	$m191  = r4_first( 191, [ 'total' => '500.50' ] );
	$fired = false;
	D10::$select_hooks[] = static function ( string $sql, int $id ) use ( &$fired ): void {
		if ( $fired || 191 !== $id || ! str_starts_with( $sql, 'SELECT status, payment_detail, total' ) ) {
			return;
		}
		$fired = true;
		r4_set_row( 191, 'total', '600.50' );
		d10_pay( 191, d10_repay( 191, D10::GATEWAY_ID, true ) );
	};
	$reply             = d10_callback( d10_tx( $m191, 0, 'TX191', '501' ) );
	D10::$select_hooks = [];
	$ledger            = D10::ledger( 191 );
	r4_check( 'R4-DEC 入帳 CAS 前換嘗試且訂單金額改成 600.50，舊號付款 501 元：照舊嘗試規則重核為金額不符，回 200、不入帳、記一筆遲到帳本（amount_mismatch，不是交 Core 後被拒）',
		$fired && '' !== $m191 && 2 === count( D10::calls( '/platform/entry' ) ) && 601 === ( r4_last_entry()['payload']['final_price'] ?? null )
		&& 200 === $reply->get_status() && 'pending' === D10::status( 191 ) && 0 === D10::paid_transitions( 191 )
		&& 1 === count( $ledger ) && 'amount_mismatch' === ( $ledger[0]['reason'] ?? null ) );
} );

r4_cell( 'R4-DEC 通知與查單的 final_price 是 JSON 浮點數（審查 O-3）', static function (): void {
	// 街口文件的 final_price 是整數元。JSON 浮點數（連 500.0 也算）一律不當金額：不入帳，記遲到帳本與訂單事件給店家核對（錢的紀錄不丟）；
	// 500.5 絕不能被截斷成 500 入帳（審查突變 MR08）。整數與整數字串（'500'、'500.0'）照舊收。
	foreach ( [ 175 => [ 500.0, '500.0' ], 174 => [ 500.5, '500.5' ] ] as $order_id => [ $price, $raw ] ) {
		$m     = r4_first( $order_id );
		$body  = (string) json_encode( [ 'transaction' => d10_tx( $m, 0, 'TXF' . $order_id, $price ) ], JSON_PRESERVE_ZERO_FRACTION );
		$reply = d10_callback( [], $body );
		r4_check( "R4-DEC 付款成功通知 final_price 是浮點數（原文 \"final_price\":{$raw}）：回 200、不入帳，記一筆遲到帳本（金額不合格）＋訂單事件",
			'' !== $m && str_contains( $body, '"final_price":' . $raw . '}' ) && 200 === $reply->get_status()
			&& 'pending' === D10::status( $order_id ) && 0 === D10::paid_transitions( $order_id )
			&& 1 === count( D10::ledger( $order_id ) ) && 'invalid_final_price' === ( D10::ledger( $order_id )[0]['reason'] ?? null )
			&& 1 === D10::events_for( $order_id, 'jkopay_late_payment' ) );
	}
	foreach ( [ 173 => [ 500.0, '500.0' ], 172 => [ 500.5, '500.5' ] ] as $order_id => [ $price, $raw ] ) {
		$m    = r4_first( $order_id );
		$body = (string) json_encode( [ 'result' => '000', 'message' => null, 'result_object' => [ 'transactions' => [ d10_tx( $m, 0, 'TQF' . $order_id, $price ) ] ] ], JSON_PRESERVE_ZERO_FRACTION );
		D10::$jko_script['/platform/inquiry'][] = [ 'raw' => $body ];
		$queried = d10_reconcile( $order_id );
		r4_check( "R4-DEC 查單 final_price 是浮點數（原文 \"final_price\":{$raw}）：暫緩、不交 Core 入帳",
			'' !== $m && str_contains( $body, '"final_price":' . $raw . '}' ) && 'hold' === $queried['action'] && null === $queried['response'] && 'pending' === D10::status( $order_id ) && 0 === D10::paid_transitions( $order_id ) );
	}
} );

r4_cell( 'R4-DEC 金額換成分、進位函式與退款實收來源', static function (): void {
	// 換成分先四捨五入到分：4.35×100、1.15×100 在浮點是 434.99…、114.99…，直接截斷會少 1 分。
	r4_check( 'R4-DEC 訂單金額換成分避開浮點誤差（4.35→435、1.15→115、500.01→50001）',
		435 === YSJkopayPaymentAttempt::book_cents( '4.35' ) && 435 === YSJkopayPaymentAttempt::book_cents( 4.35 )
		&& 115 === YSJkopayPaymentAttempt::book_cents( '1.15' ) && 50001 === YSJkopayPaymentAttempt::book_cents( '500.01' ) );
	D10::$settings['price_rounding'] = 'ceil';
	r4_check( 'R4-DEC 進位函式（ceil）：整數金額照原值、小數照進位設定、讀不出金額或取整後不到 1 元回 null',
		500 === YSJkopayPaymentAttempt::charge_amount( '500.00' ) && 500 === YSJkopayPaymentAttempt::charge_amount( 500.0 )
		&& 501 === YSJkopayPaymentAttempt::charge_amount( '500.01' ) && 101 === YSJkopayPaymentAttempt::charge_amount( 100.4 )
		&& 1 === YSJkopayPaymentAttempt::charge_amount( 0.4 ) && null === YSJkopayPaymentAttempt::charge_amount( '0' )
		&& null === YSJkopayPaymentAttempt::charge_amount( 'abc' ) && null === YSJkopayPaymentAttempt::charge_amount( -5.5 ) );

	$current = 'YSJ190A0123456789ABCDEF';
	$older   = 'YSJ190AFEDCBA9876543210';
	r4_check( 'R4-DEC 退款實收：整數金額訂單就是訂單金額（Core 入帳時核過實收等於訂單金額），不看送出時凍結的金額',
		500 === YSJkopayPaymentAttempt::paid_amount( [ 'ys_jkopay_amount' => 500, 'ys_jkopay_platform_order_id' => $current ], '500.00' )
		&& 500 === YSJkopayPaymentAttempt::paid_amount( [], 500 )
		&& 500 === YSJkopayPaymentAttempt::paid_amount( [ 'ys_jkopay_amount' => 400, 'ys_jkopay_platform_order_id' => $current ], '500.00' ) );
	r4_check( 'R4-DEC 退款實收：小數訂單用 Core 記下的 paid_amount（外掛交的街口實收，訂單金額相鄰的整數元）',
		501 === YSJkopayPaymentAttempt::paid_amount( [ 'paid_amount' => 501.0, 'ys_jkopay_amount' => 501, 'ys_jkopay_platform_order_id' => $current, 'ys_jkopay_paid_platform_order_id' => $current ], '500.50' )
		&& 500 === YSJkopayPaymentAttempt::paid_amount( [ 'paid_amount' => 500, 'ys_jkopay_amount' => 501, 'ys_jkopay_platform_order_id' => $current, 'ys_jkopay_paid_platform_order_id' => $older ], '500.50' ) );
	r4_check( 'R4-DEC 退款實收：小數訂單沒有可用的 paid_amount（沒記、0、不是相鄰整數元）時，付款號碼是目前號碼或沒有付款號碼才用送出時的金額',
		501 === YSJkopayPaymentAttempt::paid_amount( [ 'paid_amount' => 0.0, 'ys_jkopay_amount' => 501, 'ys_jkopay_platform_order_id' => $current, 'ys_jkopay_paid_platform_order_id' => $current ], '500.50' )
		&& 501 === YSJkopayPaymentAttempt::paid_amount( [ 'paid_amount' => 700.0, 'ys_jkopay_amount' => 501, 'ys_jkopay_platform_order_id' => $current ], '500.50' )
		&& 501 === YSJkopayPaymentAttempt::paid_amount( [ 'ys_jkopay_amount' => 501, 'ys_jkopay_platform_order_id' => $current ], '500.50' ) );
	r4_check( 'R4-DEC 退款實收：小數訂單付款號碼不是目前號碼、又沒有可用的 paid_amount：外掛不另設上限（由 Core 核）',
		null === YSJkopayPaymentAttempt::paid_amount( [ 'ys_jkopay_amount' => 501, 'ys_jkopay_platform_order_id' => $current, 'ys_jkopay_paid_platform_order_id' => $older ], '500.50' ) );
} );

r4_cell( 'R4-DOMAIN 文字網域（審查 O-4）', static function (): void {
	$GLOBALS['r4_gettext'] = [];
	$text = \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayCoreRequirement::admin_notice_text();
	r4_check( 'R4-DOMAIN 核心版本不足的提示用外掛自己的文字網域 ys-cart-jkopay（與 YSCoreCompatibility 一致）',
		'需要 YS CART 2.69.9 以上，目前版本無法使用街口支付' === $text
		&& [ [ '需要 YS CART %s 以上，目前版本無法使用街口支付', 'ys-cart-jkopay' ] ] === $GLOBALS['r4_gettext'] );
} );

// =============================================================================
// R4-HOST（裁定 16）：官方文件的 OnlinePay 主機
// =============================================================================
r4_cell( 'R4-HOST 官方文件主機', static function (): void {
	$uat  = new YSJkopayClient( [ 'store_id' => D10::STORE_ID, 'api_key' => 'a', 'secret_key' => 'b', 'test_mode' => true ] );
	$prod = new YSJkopayClient( [ 'store_id' => D10::STORE_ID, 'api_key' => 'a', 'secret_key' => 'b', 'test_mode' => false ] );
	r4_check( 'R4-HOST client：UAT＝https://test-onlinepay.jkopay.app、正式＝https://onlinepay.jkopay.com',
		'https://test-onlinepay.jkopay.app' === $uat->get_base_url() && 'https://onlinepay.jkopay.com' === $prod->get_base_url() );

	r4_first( 190 );
	r4_check( 'R4-HOST 測試模式的 Entry 送到 https://test-onlinepay.jkopay.app/platform/entry',
		'https://test-onlinepay.jkopay.app/platform/entry' === ( r4_last_entry()['url'] ?? null ) );
	D10::$settings['ys_ec_jkopay_test_mode'] = '0';
	r4_first( 191 );
	r4_check( 'R4-HOST 正式模式的 Entry 送到 https://onlinepay.jkopay.com/platform/entry',
		'https://onlinepay.jkopay.com/platform/entry' === ( r4_last_entry()['url'] ?? null ) );

	$root     = D10::$plugin_root;
	$manifest = (string) file_get_contents( $root . '/manifest.php' );
	$hosts    = [];
	if ( 1 === preg_match( "/'allowed_hosts'\\s*=>\\s*\\[(.*?)\\]/s", $manifest, $m ) ) {
		preg_match_all( "/'([^']+)'/", $m[1], $all );
		$hosts = $all[1];
	}
	r4_check( 'R4-HOST manifest allowed_hosts 只列官方文件的兩個主機',
		[ 'test-onlinepay.jkopay.app', 'onlinepay.jkopay.com' ] === $hosts );

	$texts = [];
	foreach ( [ 'src', 'templates' ] as $dir ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$texts[] = (string) file_get_contents( $file->getPathname() );
			}
		}
	}
	$texts[] = $manifest;
	$old     = 0;
	foreach ( $texts as $text ) {
		$code = (string) preg_replace( '/整份文件沒有 api\.jkopay\.com/u', '', $text );
		$old += substr_count( $code, 'uat-api.jkopay.com' ) + substr_count( $code, '//api.jkopay.com' ) + substr_count( $code, 'onlinepay.jkopay.app' ) - substr_count( $code, 'test-onlinepay.jkopay.app' );
	}
	r4_check( 'R4-HOST 程式、樣板與 manifest 不再出現 api.jkopay.com、uat-api.jkopay.com、onlinepay.jkopay.app', 0 === $old );

	foreach ( [ 'jkopay-settings.php', 'jkopay-settings-kh.php' ] as $tpl ) {
		$text = (string) file_get_contents( $root . '/templates/admin/gateways/' . $tpl );
		r4_check( "R4-HOST {$tpl}：測試模式說明寫 test-onlinepay.jkopay.app（提示與開關說明各一處）",
			2 === substr_count( $text, 'test-onlinepay.jkopay.app' )
			&& str_contains( $text, '所有交易都送往 test-onlinepay.jkopay.app，不會產生真實扣款。' )
			&& str_contains( $text, '送單到 test-onlinepay.jkopay.app（測試環境）' ) );
	}
} );

// =============================================================================
// R4-ENTRY（裁定 17①③）：Entry 帶 unredeem＝0 與 confirm_url
// =============================================================================
r4_cell( 'R4-ENTRY unredeem 與 confirm_url', static function (): void {
	r4_first( 200 );
	$payload = r4_last_entry()['payload'] ?? [];
	r4_check( 'R4-ENTRY unredeem 送整數 0', array_key_exists( 'unredeem', $payload ) && 0 === $payload['unredeem'] );
	r4_check( 'R4-ENTRY confirm_url 指向本站扣款前確認端點', R4_CONFIRM_URL === ( $payload['confirm_url'] ?? null ) );
	r4_check( 'R4-ENTRY 其他欄位照舊（金額 500、result_url 不變）',
		500 === ( $payload['total_price'] ?? null ) && 500 === ( $payload['final_price'] ?? null )
		&& 'https://shop.fixture.invalid/wp-json/ys-ecommerce-headless/v1/payment/jkopay/callback' === ( $payload['result_url'] ?? null ) );

	$seen = [];
	add_filter( 'ys_jkopay_entry_confirm_url', static function ( $url, $order_id ) use ( &$seen ) {
		$seen[] = [ $url, $order_id ];
		return '';
	}, 10, 2 );
	$before = count( D10::calls( '/platform/entry' ) );
	r4_first( 201 );
	$payload = r4_last_entry()['payload'] ?? [];
	r4_check( 'R4-ENTRY filter ys_jkopay_entry_confirm_url 回空字串：不帶 confirm_url、照常送出',
		$before + 1 === count( D10::calls( '/platform/entry' ) ) && ! array_key_exists( 'confirm_url', $payload ) && 0 === ( $payload['unredeem'] ?? null ) );
	r4_check( 'R4-ENTRY filter 收到預設網址與訂單 ID', [ [ R4_CONFIRM_URL, 201 ] ] === $seen );
} );

// =============================================================================
// R4-CONFIRM（裁定 17①）：扣款前確認
// =============================================================================
r4_cell( 'R4-CONFIRM 目前嘗試與已付款', static function (): void {
	$m      = r4_first( 210 );
	$writes = count( D10::$writes );
	$trans  = count( D10::$transitions );
	r4_check( 'R4-CONFIRM 目前嘗試、訂單待付款：HTTP 200 {"valid":true}', r4_is_valid( r4_confirm_number( $m ) ) );
	r4_check( 'R4-CONFIRM 只讀：不寫訂單、不轉狀態', $writes === count( D10::$writes ) && $trans === count( D10::$transitions ) );
	r4_check( 'R4-CONFIRM 可以扣款時記一筆 info log', 1 === r4_logs( 'info', 'jkopay_confirm', '扣款前確認：可以扣款' ) );
	d10_callback( d10_tx( $m, 0, 'TA210', '500' ) );
	r4_check( 'R4-CONFIRM 已付款之後再問：{"valid":false}', 'processing' === D10::status( 210 ) && r4_is_invalid( r4_confirm_number( $m ) ) );
	r4_check( 'R4-CONFIRM 回覆不可扣款時記 warning（帶原因）',
		1 === count( array_filter( D10::$logs, static fn( array $l ): bool => 'warning' === $l['level'] && '扣款前確認：回覆不可扣款' === $l['message'] && 'order_not_payable' === ( $l['context']['reason'] ?? null ) ) ) );
} );

r4_cell( 'R4-CONFIRM 重付後的新舊號', static function (): void {
	$m1 = r4_first( 211 );
	$m2 = r4_again( 211 );
	r4_check( 'R4-CONFIRM 重付後舊號：{"valid":false}（舊嘗試）', '' !== $m1 && $m1 !== $m2 && r4_is_invalid( r4_confirm_number( $m1 ) ) );
	r4_check( 'R4-CONFIRM 重付後新號：{"valid":true}', r4_is_valid( r4_confirm_number( $m2 ) ) );
} );

r4_cell( 'R4-CONFIRM 等待付款通知之後', static function (): void {
	$m = r4_first( 212 );
	// 合併整合：狀態碼照官方 OrderStatusCode（101＝訂單尚未付款、100＝付款失敗），原格的「等待付款」改送 101。
	d10_callback( d10_tx( $m, 101, 'TA212', '500' ) );
	r4_check( 'R4-CONFIRM 街口回訂單尚未付款（101）、訂單轉 offline_payment：{"valid":true}', 'offline_payment' === D10::status( 212 ) && r4_is_valid( r4_confirm_number( $m ) ) );
} );

r4_cell( 'R4-CONFIRM 訂單已結束', static function (): void {
	foreach ( [ 213 => 'timeout', 214 => 'cancelled', 215 => 'failed' ] as $order_id => $status ) {
		$m = r4_first( $order_id );
		D10::$rows[ $order_id ]['status'] = $status;
		r4_check( "R4-CONFIRM 訂單 {$status}：{\"valid\":false}", r4_is_invalid( r4_confirm_number( $m ) ) );
	}
} );

r4_cell( 'R4-CONFIRM 送出後金額被改', static function (): void {
	$m = r4_first( 216 );
	D10::$rows[216]['total'] = '600.00';
	r4_check( 'R4-CONFIRM 訂單金額改成 600、凍結 500：{"valid":false}', r4_is_invalid( r4_confirm_number( $m ) ) );
	D10::$rows[216]['total'] = '500.00';
	r4_check( 'R4-CONFIRM 金額改回 500：{"valid":true}', r4_is_valid( r4_confirm_number( $m ) ) );
	// R4 突變缺口（R4-CF-NOFROZEN）：目前嘗試的付款明細沒有送出金額時，付款成功通知不會入帳（金額無從核對），確認也要回 false。
	$detail = json_decode( (string) D10::$rows[216]['payment_detail'], true );
	$had    = is_array( $detail ) && array_key_exists( 'ys_jkopay_amount', $detail );
	unset( $detail['ys_jkopay_amount'] );
	D10::$rows[216]['payment_detail'] = (string) json_encode( $detail );
	r4_check( 'R4-CONFIRM 目前嘗試的付款明細缺送出金額（ys_jkopay_amount）：{"valid":false}', $had && r4_is_invalid( r4_confirm_number( $m ) ) );
} );

r4_cell( 'R4-CONFIRM 不認得的號碼與查無訂單', static function (): void {
	r4_first( 217 );
	r4_check( 'R4-CONFIRM 同訂單 ID 但不是這張單發過的號碼：{"valid":false}', r4_is_invalid( r4_confirm_number( 'YSJ217A0000000000000000' ) ) );
	r4_check( 'R4-CONFIRM 號碼裡的訂單不存在：{"valid":false}', r4_is_invalid( r4_confirm_number( 'YSJ99999A0000000000000000' ) ) );
	r4_check( 'R4-CONFIRM 舊格式號碼查無訂單：{"valid":false}', r4_is_invalid( r4_confirm_number( 'NO-SUCH-ORDER' ) ) );
	r4_check( 'R4-CONFIRM 查無訂單記 warning', 2 === r4_logs( 'warning', 'jkopay_confirm', '扣款前確認找不到對應訂單，回覆不可扣款' ) );
} );

r4_cell( 'R4-CONFIRM 本站讀取失敗照常放行', static function (): void {
	$m = r4_first( 218 );
	D10::$read_faults = [ 'fail' ];
	r4_check( 'R4-CONFIRM 讀單查詢失敗：{"valid":true}', r4_is_valid( r4_confirm_number( $m ) ) );
	D10::$read_faults = [ 'throw' ];
	r4_check( 'R4-CONFIRM 讀單丟例外：{"valid":true}', r4_is_valid( r4_confirm_number( $m ) ) );
	r4_check( 'R4-CONFIRM 讀取失敗各記一筆 error log', 2 === r4_logs( 'error', 'jkopay_confirm', '扣款前確認讀取訂單失敗，照常放行（入帳仍由付款通知核對）' ) );
	D10::$rows[218]['payment_detail'] = new stdClass();
	r4_check( 'R4-CONFIRM 判斷時丟例外：{"valid":true}＋error log',
		r4_is_valid( r4_confirm_number( $m ) ) && 1 === r4_logs( 'error', 'jkopay_confirm', '扣款前確認判斷時發生例外，照常放行（入帳仍由付款通知核對）' ) );
} );

r4_cell( 'R4-CONFIRM 格式不對', static function (): void {
	r4_first( 219 );
	foreach ( [
		'空 body'                => '',
		'不是 JSON'              => 'not json',
		'空號碼'                 => '{"platform_order_id":""}',
		'號碼不是字串'           => '{"platform_order_id":219}',
		'號碼含逗號'             => '{"platform_order_id":"YSJ219A0000000000000000,X"}',
		'號碼超過 60 字'         => '{"platform_order_id":"' . str_repeat( 'A', 61 ) . '"}',
		'body 超過 4096 位元組'  => '{"platform_order_id":"YSJ219A0000000000000000","pad":"' . str_repeat( 'x', 4096 ) . '"}',
	] as $label => $body ) {
		r4_check( "R4-CONFIRM {$label}：HTTP 400 {\"valid\":false}", r4_is_invalid( r4_confirm( $body ), 400 ) );
	}
} );

r4_cell( 'R4-CONFIRM 舊格式在途單', static function (): void {
	d10_seed_legacy_inflight( 220 );
	$number = substr( (string) D10::$rows[220]['order_number'], 0, 32 );
	r4_check( 'R4-CONFIRM 升級前送出的舊格式號碼（仍是目前嘗試）：{"valid":true}', r4_is_valid( r4_confirm_number( $number ) ) );
	D10::$rows[220]['status'] = 'timeout';
	r4_check( 'R4-CONFIRM 舊格式在途單已逾時：{"valid":false}', r4_is_invalid( r4_confirm_number( $number ) ) );
} );

r4_cell( 'R4-CONFIRM 路由與 manifest', static function (): void {
	$root       = D10::$plugin_root;
	$controller = (string) file_get_contents( $root . '/src/Api/YSJkopayCallbackController.php' );
	$manifest   = (string) file_get_contents( $root . '/manifest.php' );
	r4_check( 'R4-CONFIRM controller 註冊 POST /payment/jkopay/confirm，權限用 confirm_permission',
		1 === preg_match( "#register_rest_route\\(\\s*self::REST_NAMESPACE,\\s*'/payment/jkopay/confirm',\\s*\\[\\s*'methods'\\s*=>\\s*'POST',\\s*'callback'\\s*=>\\s*\\[\\s*__CLASS__,\\s*'handle_confirm'\\s*\\],\\s*'permission_callback'\\s*=>\\s*\\[\\s*__CLASS__,\\s*'confirm_permission'\\s*\\]#", $controller ) );
	r4_check( 'R4-CONFIRM confirm_permission 用 YSInboundPermission、不限 Content-Type',
		1 === preg_match( "#function confirm_permission\\(.*?YSInboundPermission::build\\(\\s*self::REPLAY_CONTEXT,\\s*\\[.*?'allowed_types'\\s*=>\\s*\\[\\],#s", $controller ) );
	r4_check( 'R4-CONFIRM manifest 宣告確認路由與 confirm_permission',
		str_contains( $manifest, "'route' => '/payment/jkopay/confirm', 'methods' => [ 'POST' ], 'permission_callback' => [ \\YangSheep\\YSCartJkopay\\Api\\YSJkopayCallbackController::class, 'confirm_permission' ]" ) );
	r4_check( 'R4-CONFIRM 閘道的確認網址＝本站 REST 路由', R4_CONFIRM_URL === YSJkopayGateway::get_confirm_url() );
} );

// =============================================================================
// R4-TRANS（裁定 17②）：交易時間存進付款明細
// =============================================================================
r4_cell( 'R4-TRANS 付款成功通知的交易時間', static function (): void {
	$m = r4_first( 230 );
	d10_callback( d10_tx( $m, 0, 'TA230', '500' ) );
	r4_check( 'R4-TRANS 付款成功：ys_jkopay_trans_time＝2026-12-02T12:00:00+08:00',
		'processing' === D10::status( 230 ) && '2026-12-02T12:00:00+08:00' === ( D10::detail( 230 )['ys_jkopay_trans_time'] ?? null ) );

	foreach ( [ 231 => '2026/12/02 12:00:00', 232 => '2026-02-30 12:00:00', 233 => '2026-12-02T12:00:00', 234 => 1796212800, 235 => '2026-12-02 24:00:00' ] as $order_id => $value ) {
		$m = r4_first( $order_id );
		d10_callback( d10_tx( $m, 0, 'TA' . $order_id, '500', [ 'trans_time' => $value ] ) );
		r4_check( 'R4-TRANS 交易時間 ' . var_export( $value, true ) . ' 格式或日期不對：照常入帳、不存交易時間',
			'processing' === D10::status( $order_id ) && ! array_key_exists( 'ys_jkopay_trans_time', D10::detail( $order_id ) ) );
	}
} );

r4_cell( 'R4-TRANS 跟著最後一則通知', static function (): void {
	// 合併整合：狀態碼照官方 OrderStatusCode（101＝訂單尚未付款、100＝付款失敗），兩格的碼對調、意思不變。
	$m = r4_first( 236 );
	d10_callback( d10_tx( $m, 101, 'TA236', '500', [ 'trans_time' => '2026-12-02 11:00:00' ] ) );
	r4_check( 'R4-TRANS 訂單尚未付款（101）通知也存交易時間', '2026-12-02T11:00:00+08:00' === ( D10::detail( 236 )['ys_jkopay_trans_time'] ?? null ) );
	d10_callback( d10_tx( $m, 0, 'TA236', '500', [ 'trans_time' => 'bad' ] ) );
	r4_check( 'R4-TRANS 付款成功通知沒有可用的時間：拿掉等待付款那則留下的時間',
		'processing' === D10::status( 236 ) && ! array_key_exists( 'ys_jkopay_trans_time', D10::detail( 236 ) ) );

	$m = r4_first( 237 );
	d10_callback( d10_tx( $m, 100, 'TA237', '500', [ 'trans_time' => '2026-12-02 11:05:00' ] ) );
	r4_check( 'R4-TRANS 付款失敗（100）通知也存交易時間', '2026-12-02T11:05:00+08:00' === ( D10::detail( 237 )['ys_jkopay_trans_time'] ?? null ) );
} );

r4_cell( 'R4-TRANS 換嘗試', static function (): void {
	$m = r4_first( 238 );
	// 合併整合：原格的「等待付款」照官方碼改送 101（訂單尚未付款）。
	d10_callback( d10_tx( $m, 101, 'TA238', '500', [ 'trans_time' => '2026-12-02 11:10:00' ] ) );
	r4_again( 238 );
	$detail  = D10::detail( 238 );
	$history = is_array( $detail['ys_payment_attempt_history'] ?? null ) ? $detail['ys_payment_attempt_history'] : [];
	$last    = [] !== $history ? (array) end( $history ) : [];
	r4_check( 'R4-TRANS 重付：上一輪的交易時間進 Core 歸檔、不在根層',
		'2026-12-02T11:10:00+08:00' === ( $last['fields']['ys_jkopay_trans_time'] ?? null ) && ! array_key_exists( 'ys_jkopay_trans_time', $detail ) );

	// 根層殘留（例如上一輪沒被歸檔）：新嘗試第一次綁定時清掉。
	D10::seed( 239, [ 'payment_detail' => (string) json_encode( [ 'ys_jkopay_trans_time' => '2026-12-01T10:00:00+08:00' ] ) ] );
	d10_pay( 239, d10_checkout( 239 ) );
	r4_check( 'R4-TRANS 新嘗試綁定時清掉根層殘留的交易時間',
		'' !== (string) ( D10::detail( 239 )['ys_jkopay_platform_order_id'] ?? '' ) && ! array_key_exists( 'ys_jkopay_trans_time', D10::detail( 239 ) ) );
} );

// =============================================================================
// R4-COPY（裁定 17④）：顧客訊息分開
// =============================================================================
r4_cell( 'R4-COPY 可用發號空間不足', static function (): void {
	$issued = [];
	for ( $i = 1; $i <= 50; $i++ ) {
		$issued[] = d10_number( 240, hash( 'sha256', 'r4-issued-' . $i ) );
	}
	D10::seed( 240, [ 'payment_detail' => (string) json_encode( [ '_ys_jkopay_issued_numbers' => $issued ] ) ] );
	$res = d10_pay( 240, d10_checkout( 240 ) );
	r4_check( 'R4-COPY 發號清單已滿：不送 Entry、回可用發號空間不足訊息',
		false === ( $res['result']['success'] ?? null ) && [] === D10::calls( '/platform/entry' ) && R4_NUMBERS_FULL === ( $res['result']['message'] ?? null ) );

	D10::seed( 241 );
	$a = d10_checkout( 241 );
	D10::$rows[241]['status'] = 'cancelled';
	$res = d10_pay( 241, $a );
	r4_check( 'R4-COPY 其他綁定失敗（訂單已取消）仍回原本的訊息',
		false === ( $res['result']['success'] ?? null ) && '街口支付無法建立這次付款，請重新整理後再試。' === ( $res['result']['message'] ?? null ) );
} );

r4_cell( 'R4-COPY 結果待確認', static function (): void {
	$cases = [
		'連線失敗'          => new WP_Error( 'http_request_failed', 'cURL error 28: timeout' ),
		'HTTP 502'          => [ 'code' => 502, 'body' => [ 'code_msg' => 'Bad Gateway' ] ],
		'999 Internal Error' => [ 'code' => 200, 'body' => [ 'result' => '999', 'message' => 'Internal Error', 'result_object' => null ] ],
		'101 Order is paid' => [ 'code' => 200, 'body' => [ 'result' => '101', 'message' => 'Order is paid', 'result_object' => null ] ],
	];
	$order_id = 250;
	foreach ( $cases as $label => $reply ) {
		D10::$jko_script['/platform/entry'] = [ $reply ];
		D10::seed( $order_id );
		$res = d10_pay( $order_id, d10_checkout( $order_id ) );
		r4_check( "R4-COPY Entry {$label}：結果不明、回結果待確認訊息（不叫顧客再付）",
			false === ( $res['result']['success'] ?? null ) && true === ( $res['result']['indeterminate'] ?? null )
			&& R4_RESULT_PENDING === ( $res['result']['message'] ?? null ) );
		$order_id++;
	}

	D10::$jko_script['/platform/entry'] = [ [ 'code' => 200, 'body' => [ 'result' => '201', 'result_object' => null ] ] ];
	D10::seed( 260 );
	$res = d10_pay( 260, d10_checkout( 260 ) );
	r4_check( 'R4-COPY Entry 明確拒絕（201）：照舊回街口的錯誤訊息、可重付',
		false === ( $res['result']['success'] ?? null ) && false === ( $res['result']['indeterminate'] ?? null )
		&& '街口錯誤碼 201' === ( $res['result']['message'] ?? null ) && YSPaymentDispatch::STATE_TERMINAL === $res['state'] );

	// ADD2：小數金額不再擋單，整數金額限制的訊息常數拿掉；其餘兩則照舊。
	r4_check( 'R4-COPY 閘道的兩則訊息常數與本測具釘的文字逐字相同、與 Core 版號不合的訊息互不相同；整數金額限制的訊息常數已拿掉',
		R4_NUMBERS_FULL === YSJkopayGateway::MESSAGE_NUMBERS_FULL && R4_RESULT_PENDING === YSJkopayGateway::MESSAGE_RESULT_PENDING
		&& ! defined( YSJkopayGateway::class . '::MESSAGE_WHOLE_AMOUNT' )
		&& 3 === count( array_unique( [ R4_NUMBERS_FULL, R4_RESULT_PENDING, '街口支付目前無法使用，請改用其他付款方式。' ] ) ) );
} );

echo "\nREGRESSION d10r4_rulings_behavior PASS={$r4_pass} FAIL={$r4_fail}\n";
exit( $r4_fail > 0 ? 1 : 0 );
