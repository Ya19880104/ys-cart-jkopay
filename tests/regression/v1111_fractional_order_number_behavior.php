<?php
/**
 * 小數金額的訂單，配 YS CART 3.0.6 起的訂單編號格式。
 *
 * YS CART 3.0.6 起，送給街口的編號就是訂單編號，重付加 -1、-2。綁號時一起核對的欄位、找訂單的方式都和舊格式不同，
 * 所以小數金額（照商店進位設定取整後送出）要用新編號從送出走到退款再驗一次。三種進位設定各跑一遍：
 *   A  送出的編號就是訂單編號，金額照進位設定取整；扣款前確認照同一個取整結果。
 *   B  付款成功通知：等於送出的金額才入帳，YS CART 記下街口實收；重送不重複入帳；相鄰的另一個整數元不入帳。
 *   C  退款：上限是街口實收，送到實際付款的那個編號。
 *   D  重付：編號加 -1、金額相同，舊編號不能再扣款；兩個編號哪一個付款成功就記哪一個。
 *   E  主動查詢用新編號，查到的金額等於送出的金額就入帳；付款通知晚到不重複入帳，退款送到同一個編號。
 *   F  讀訂單金額之後、綁號之前金額被改：不送出、不佔用編號。
 *   G  整數金額（對照）：照常送出、入帳，不記進位設定。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=mbstring
 *       tests/regression/v1111_fractional_order_number_behavior.php --core-root=<YS CART 3.0.6 以上的根目錄> [--plugin-root=<外掛根目錄>]
 * 沒給 --core-root，或那個版本還沒有新編號時，印 SKIP 並以 0 結束。
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce\Email {
	/** 店家信替身：不寄信。 */
	final class YSEmailManager {
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_template( string $key ): object { return (object) [ 'template_key' => $key, 'is_enabled' => 1 ]; }
		public function send_payment_settlement_admin_notice( string $template, object $order, array $data = [] ): bool { return true; }
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	/** 後台「已結束的訂單收到付款」提醒索引替身：只要回報寫好了。 */
	final class YSPaidAfterCloseRegistry {
		public static function record( int $order_id, string $kind, array $facts = [], ?int $now = null ): bool { return $order_id > 0; }
	}
	/** 付款方式名稱替身。 */
	final class YSOrderPaymentMethodDisplay {
		public static function name( object $order, mixed ...$unused ): string { return '街口支付'; }
	}
}

namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo as TradeNo;
	use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway;
	use YangSheep\YSCartJkopay\Plugin;

	$fo_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
	$fo_options = is_array( $fo_options ) ? $fo_options : [];
	$GLOBALS['d10_core_root']   = is_string( $fo_options['core-root'] ?? null ) ? rtrim( str_replace( '\\', '/', $fo_options['core-root'] ), '/' ) : '';
	$GLOBALS['d10_plugin_root'] = is_string( $fo_options['plugin-root'] ?? null ) ? $fo_options['plugin-root'] : dirname( __DIR__, 2 );
	$fo_trade_no                = $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentMerchantTradeNo.php';
	if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $fo_trade_no ) ) {
		echo "SKIP v1111_fractional_order_number_behavior: 需要 --core-root=<YS CART 3.0.6 以上的根目錄>\n";
		exit( 0 );
	}

	$GLOBALS['d10_core_settlement_policy'] = true;
	define( 'MINUTE_IN_SECONDS', 60 );
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function __( string $text, string $domain = 'default' ): string { return $text; }
	require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';
	require_once $fo_trade_no;

	/** paid＝500.50 取整；small＝1.99 取整；other＝500.50 相鄰的另一個整數元；shift＝送出後改成這個金額，取整就不是 paid；part＝退 100.50 取整。 */
	const FO_CASES = [
		'floor' => [ 'base' => 200, 'paid' => 500, 'small' => 1, 'other' => 501, 'shift' => '499.60', 'part' => 100 ],
		'ceil'  => [ 'base' => 300, 'paid' => 501, 'small' => 2, 'other' => 500, 'shift' => '501.40', 'part' => 101 ],
		'round' => [ 'base' => 400, 'paid' => 501, 'small' => 2, 'other' => 500, 'shift' => '501.60', 'part' => 101 ],
	];
	/** 每種進位設定的檢查項數；少跑一項也算失敗。 */
	const FO_CHECKS = 19;

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $facts = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) {
			++$pass;
			echo "PASS {$label}\n";
			return;
		}
		++$fail;
		echo "FAIL {$label} " . json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) . "\n";
	};
	/** 每段從乾淨狀態開始，照外掛真實的載入路徑註冊 hook。 */
	$cell = static function ( string $name, string $rounding, callable $body ) use ( $check ): void {
		echo "## {$name}（{$rounding}）\n";
		D10::reset();
		$GLOBALS['wpdb']->references     = [];
		D10::$settings['price_rounding'] = $rounding;
		Plugin::instance()->init();
		try {
			$body();
		} catch ( \Throwable $error ) {
			$check( false, "{$name}（{$rounding}）：執行時丟出例外", get_class( $error ) . ': ' . $error->getMessage() . ' @' . basename( $error->getFile() ) . ':' . $error->getLine() );
		}
	};

	$number_of = static fn( int $id ): string => 'EC261223' . $id;
	/** 最後一次送到街口建立付款的內容。 */
	$last_entry = static function (): array {
		$calls = D10::calls( '/platform/entry' );
		return [] === $calls ? [] : (array) $calls[ count( $calls ) - 1 ]['payload'];
	};
	$refunds = static fn(): array => array_map( static fn( array $call ): array => (array) $call['payload'], D10::calls( '/platform/refund' ) );
	/** 建立訂單。 */
	$seed = static function ( int $id, string $total ) use ( $number_of ): void {
		D10::seed( $id, [ 'order_number' => $number_of( $id ), 'total' => $total, 'paid_at' => null, 'refunded_amount' => '0.00' ] );
	};
	/** 顧客結帳選街口並送出；回傳送給街口的編號。 */
	$first = static function ( int $id, string $total ) use ( $seed, $last_entry ): string {
		$seed( $id, $total );
		d10_pay( $id, d10_checkout( $id ) );
		return (string) ( $last_entry()['platform_order_id'] ?? '' );
	};
	/** 逾時後重付街口並送出；回傳新的編號。 */
	$again = static function ( int $id ) use ( $last_entry ): string {
		d10_expire( $id );
		YSOrder::forget( $id );
		d10_pay( $id, d10_repay( $id ) );
		return (string) ( $last_entry()['platform_order_id'] ?? '' );
	};
	/** 扣款前確認：可以扣款回 true，不能扣款回 false。 */
	$confirm = static function ( string $number ): mixed {
		$response = YSJkopayCallbackController::handle_confirm( new WP_REST_Request( (string) wp_json_encode( [ 'platform_order_id' => $number ] ) ) );
		$data     = $response->get_data();
		return 200 === $response->get_status() && is_array( $data ) ? ( $data['valid'] ?? null ) : null;
	};
	/** 付款成功通知；回傳 HTTP 狀態。 */
	$notify = static fn( string $number, string $trade_no, int $amount ): int => d10_callback( d10_tx( $number, 0, $trade_no, (string) $amount ) )->get_status();
	$set_total = static function ( int $id, string $total ): void {
		D10::$rows[ $id ]['total'] = $total;
		YSOrder::forget( $id );
	};
	/** 入帳一次、記下的實收與付款編號都對。付款編號只有付款通知會另外記；主動查詢只查目前編號，不另外記，傳 null 就不看。 */
	$settled = static function ( int $id, ?string $number, int $paid, string $total ): bool {
		$detail = D10::detail( $id );
		$record = is_array( $detail['ys_rounded_paid_amount'] ?? null ) ? $detail['ys_rounded_paid_amount'] : [];
		return 'processing' === D10::status( $id ) && 1 === D10::paid_transitions( $id ) && [] === D10::ledger( $id )
			&& ( null === $number || $number === ( $detail['ys_jkopay_paid_platform_order_id'] ?? null ) )
			&& $paid === ( $record['paid_amount'] ?? null ) && $total === ( $record['ledger_total'] ?? null );
	};
	/** 失敗時印出來的現況。 */
	$facts = static fn( int $id ): array => [
		'status'      => D10::status( $id ),
		'transitions' => D10::paid_transitions( $id ),
		'ledger'      => D10::ledger( $id ),
		'detail'      => D10::detail( $id ),
		'refunds'     => D10::calls( '/platform/refund' ),
		'logs'        => array_slice( D10::$logs, -4 ),
	];

	foreach ( FO_CASES as $rounding => $case ) {
		$base  = $case['base'];
		$paid  = $case['paid'];
		$small = $case['small'];
		$other = $case['other'];
		$shift = $case['shift'];
		$part  = $case['part'];

		$cell( 'A 送出與扣款前確認', $rounding, static function () use ( $rounding, $base, $paid, $shift, $check, $seed, $last_entry, $number_of, $confirm, $set_total, $facts ): void {
			$id     = $base + 1;
			$number = $number_of( $id );
			$seed( $id, '500.50' );
			$result = d10_pay( $id, d10_checkout( $id ) );
			$entry  = $last_entry();
			$detail = D10::detail( $id );
			$check( true === ( $result['result']['success'] ?? null ) && YSPaymentDispatch::STATE_SUBMITTED === $result['state']
				&& $number === ( $entry['platform_order_id'] ?? null ) && $paid === ( $entry['total_price'] ?? null ) && $paid === ( $entry['final_price'] ?? null ),
				"A1（{$rounding}）訂單 500.50：用訂單編號 {$number} 送出 {$paid} 元", [ $result, $entry, $facts( $id ) ] );
			$check( $paid === ( $detail['ys_jkopay_amount'] ?? null ) && $rounding === ( $detail['ys_jkopay_rounding'] ?? null )
				&& $number === ( $detail['ys_jkopay_platform_order_id'] ?? null ) && TradeNo::issued( $detail, 'jkopay', $number ),
				"A2（{$rounding}）付款明細記下編號、送出的金額與當時的進位設定", $facts( $id ) );
			$check( true === $confirm( $number ), "A3（{$rounding}）扣款前確認：送出的 {$paid} 元等於訂單金額取整，可以扣款", $facts( $id ) );
			$set_total( $id, $shift );
			$changed = $confirm( $number );
			$set_total( $id, '500.50' );
			$check( false === $changed && true === $confirm( $number ), "A4（{$rounding}）送出後訂單金額改成 {$shift}：不能扣款；改回來就可以", [ $changed, $facts( $id ) ] );
		} );

		$cell( 'B 付款成功通知', $rounding, static function () use ( $rounding, $base, $paid, $other, $check, $first, $notify, $settled, $facts ): void {
			$id     = $base + 2;
			$number = $first( $id, '500.50' );
			$status = $notify( $number, 'TX' . $id, $paid );
			$check( 200 === $status && $settled( $id, $number, $paid, '500.50' ) && 'TX' . $id === ( D10::$rows[ $id ]['gateway_trade_no'] ?? null ),
				"B1（{$rounding}）街口實收 {$paid} 元：入帳一次，YS CART 記下實收與付款編號", [ $status, $facts( $id ) ] );
			$status = $notify( $number, 'TX' . $id, $paid );
			$check( 200 === $status && $settled( $id, $number, $paid, '500.50' ), "B2（{$rounding}）同一則通知重送：不重複入帳", [ $status, $facts( $id ) ] );

			$wrong  = $base + 3;
			$number = $first( $wrong, '500.50' );
			$status = $notify( $number, 'TX' . $wrong, $other );
			$ledger = D10::ledger( $wrong );
			$check( 200 === $status && 'pending' === D10::status( $wrong ) && 0 === D10::paid_transitions( $wrong )
				&& 1 === count( $ledger ) && 'amount_mismatch' === ( $ledger[0]['reason'] ?? null ),
				"B3（{$rounding}）街口實收 {$other} 元，不是送出的 {$paid} 元：不入帳，記一筆待核對", [ $status, $facts( $wrong ) ] );
		} );

		$cell( 'C 退款', $rounding, static function () use ( $rounding, $base, $paid, $part, $check, $first, $notify, $refunds, $facts ): void {
			$id      = $base + 4;
			$number  = $first( $id, '500.50' );
			$notify( $number, 'TX' . $id, $paid );
			$gateway = new YSJkopayGateway();
			$over    = $gateway->process_refund( $id, (float) ( $paid + 1 ), '多退', [ 'refund_request_id' => 'over-' . $id ] );
			$check( 'processing' === D10::status( $id ) && false === ( $over['success'] ?? null ) && [] === $refunds()
				&& sprintf( '退款金額（$%d）超過街口實收可退金額（$%d；實收 $%d，已退 $0）。', $paid + 1, $paid, $paid ) === ( $over['message'] ?? null ),
				"C1（{$rounding}）退款 " . ( $paid + 1 ) . " 元超過街口實收 {$paid} 元：不送出", [ $over, $facts( $id ) ] );
			$partial = $gateway->process_refund( $id, 100.5, '部分退款', [ 'refund_request_id' => 'part-' . $id ] );
			$sent    = $refunds();
			$check( true === ( $partial['success'] ?? null ) && 1 === count( $sent )
				&& $number === ( $sent[0]['platform_order_id'] ?? null ) && $part === ( $sent[0]['refund_amount'] ?? null ),
				"C2（{$rounding}）退款 100.50 元：對付款的編號送出 {$part} 元", [ $partial, $facts( $id ) ] );

			$full   = $base + 5;
			$number = $first( $full, '500.50' );
			$notify( $number, 'TX' . $full, $paid );
			$result = $gateway->process_refund( $full, (float) $paid, '全退', [ 'refund_request_id' => 'full-' . $full ] );
			$sent   = $refunds();
			$check( true === ( $result['success'] ?? null ) && 2 === count( $sent )
				&& $number === ( $sent[1]['platform_order_id'] ?? null ) && $paid === ( $sent[1]['refund_amount'] ?? null ),
				"C3（{$rounding}）退款 {$paid} 元（等於街口實收）：照常送出", [ $result, $facts( $full ) ] );
		} );

		$cell( 'D 重付', $rounding, static function () use ( $rounding, $base, $paid, $check, $first, $again, $last_entry, $number_of, $confirm, $notify, $settled, $refunds, $facts ): void {
			$id    = $base + 6;
			$old   = $first( $id, '500.50' );
			$new   = $again( $id );
			$entry = $last_entry();
			$check( $number_of( $id ) === $old && $old . '-1' === $new && $paid === ( $entry['final_price'] ?? null ) && $paid === ( D10::detail( $id )['ys_jkopay_amount'] ?? null ),
				"D1（{$rounding}）重付：編號加 -1，金額同樣是 {$paid} 元", [ $old, $new, $entry, $facts( $id ) ] );
			$check( false === $confirm( $old ) && true === $confirm( $new ), "D2（{$rounding}）重付之後舊編號不能扣款，新編號可以", $facts( $id ) );
			$status = $notify( $new, 'TX' . $id, $paid );
			$check( 200 === $status && $settled( $id, $new, $paid, '500.50' ), "D3（{$rounding}）新編號付款成功：入帳一次，記下新編號", [ $status, $facts( $id ) ] );

			$late   = $base + 7;
			$old    = $first( $late, '500.50' );
			$again( $late );
			$status = $notify( $old, 'TX' . $late, $paid );
			$refund = ( new YSJkopayGateway() )->process_refund( $late, (float) $paid, '全退', [ 'refund_request_id' => 'late-' . $late ] );
			$sent   = $refunds();
			$check( 200 === $status && $settled( $late, $old, $paid, '500.50' ) && true === ( $refund['success'] ?? null )
				&& 1 === count( $sent ) && $old === ( $sent[0]['platform_order_id'] ?? null ) && $paid === ( $sent[0]['refund_amount'] ?? null ),
				"D4（{$rounding}）重付之後，先前那個編號才付款成功：照常入帳，退款送到那個編號", [ $status, $refund, $facts( $late ) ] );
		} );

		$cell( 'E 主動查詢', $rounding, static function () use ( $rounding, $base, $small, $check, $first, $notify, $settled, $refunds, $facts ): void {
			$id     = $base + 8;
			$number = $first( $id, '1.99' );
			$sent   = D10::detail( $id )['ys_jkopay_amount'] ?? null;
			d10_inquiry( [ d10_tx( $number, 0, 'TQ' . $id, (string) $small ) ] );
			$query = d10_reconcile( $id );
			$asked = D10::calls( '/platform/inquiry' );
			$check( $small === $sent && 'paid' === $query['action'] && 1 === count( $asked ) && $number === ( $asked[0]['payload']['platform_order_ids'] ?? null )
				&& $settled( $id, null, $small, '1.99' ) && $number === ( D10::detail( $id )['ys_jkopay_platform_order_id'] ?? null ),
				"E1（{$rounding}）訂單 1.99 送出 {$small} 元：用新編號查到已付款，照常入帳", [ $sent, $query, $asked, $facts( $id ) ] );
			$status = $notify( $number, 'TQ' . $id, $small );
			$check( 200 === $status && $settled( $id, null, $small, '1.99' ), "E2（{$rounding}）查詢入帳之後付款通知才到：不重複入帳", [ $status, $facts( $id ) ] );
			$gateway = new YSJkopayGateway();
			$over    = $gateway->process_refund( $id, (float) ( $small + 1 ), '多退', [ 'refund_request_id' => 'over-' . $id ] );
			$blocked = [] === $refunds();
			$full    = $gateway->process_refund( $id, (float) $small, '全退', [ 'refund_request_id' => 'full-' . $id ] );
			$sent    = $refunds();
			$check( false === ( $over['success'] ?? null ) && $blocked && true === ( $full['success'] ?? null ) && 1 === count( $sent )
				&& $number === ( $sent[0]['platform_order_id'] ?? null ) && $small === ( $sent[0]['refund_amount'] ?? null ),
				"E3（{$rounding}）查詢入帳的訂單退款：超過街口實收不送出，等於街口實收 {$small} 元送到同一個編號", [ $over, $full, $facts( $id ) ] );
		} );

		$cell( 'F 綁號前金額被改', $rounding, static function () use ( $rounding, $base, $check, $seed, $facts ): void {
			$id = $base + 9;
			$seed( $id, '500.50' );
			$dispatch = d10_checkout( $id );
			$changed  = false;
			D10::$select_hooks[] = static function ( string $sql, int $row_id ) use ( $id, &$changed ): void {
				if ( $row_id === $id && ! $changed && str_contains( $sql, 'total' ) ) {
					$changed                   = true;
					D10::$rows[ $id ]['total'] = '600.50';
				}
			};
			$result            = d10_pay( $id, $dispatch );
			D10::$select_hooks = [];
			$logs              = array_values( array_filter( D10::$logs, static fn( array $log ): bool => 'amount_mismatch' === ( is_array( $log['context'] ) ? ( $log['context']['decision'] ?? null ) : null ) ) );
			$detail            = D10::detail( $id );
			$check( $changed && false === ( $result['result']['success'] ?? null ) && [] === D10::calls( '/platform/entry' ) && 1 === count( $logs )
				&& ! array_key_exists( 'ys_jkopay_platform_order_id', $detail ) && [] === TradeNo::entries( $detail ),
				"F1（{$rounding}）讀訂單金額之後、綁號之前金額被改：不送出、不佔用編號", [ $changed, $result, $facts( $id ) ] );
		} );

		$cell( 'G 整數金額（對照）', $rounding, static function () use ( $rounding, $base, $check, $first, $last_entry, $number_of, $notify, $facts ): void {
			$id     = $base + 10;
			$number = $first( $id, '500.00' );
			$entry  = $last_entry();
			$status = $notify( $number, 'TX' . $id, 500 );
			$detail = D10::detail( $id );
			$check( $number_of( $id ) === $number && 500 === ( $entry['final_price'] ?? null ) && 200 === $status && 'processing' === D10::status( $id ) && 1 === D10::paid_transitions( $id )
				&& ! array_key_exists( 'ys_jkopay_rounding', $detail ) && ! array_key_exists( 'ys_rounded_paid_amount', $detail ),
				"G1（{$rounding}）訂單 500.00：送出 500 元、照常入帳，不記進位設定", [ $entry, $status, $facts( $id ) ] );
		} );
	}

	$expected = FO_CHECKS * count( FO_CASES );
	if ( $expected !== $pass + $fail ) {
		++$fail;
		echo "FAIL 應該檢查 {$expected} 項，實際 " . ( $pass + $fail - 1 ) . " 項\n";
	}
	echo "SUMMARY pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
