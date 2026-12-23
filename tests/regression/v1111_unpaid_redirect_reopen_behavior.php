<?php
/**
 * 1.1.11：顧客到街口付款頁沒付就離開，過 YS CART 的等候時間（15 分鐘）要能重新付款；已經收到錢的不能被放行。
 *
 * 跑外掛真碼（Plugin::init() 掛的接點、建立付款、付款通知、付款對帳）加 YS CART 真的 YSPaymentDispatch（重付要不要開放）、
 * YSPaymentLateSuccess（沒入帳付款的紀錄、拒絕重付、店家信）、YSPaymentSettlementPolicy 與付款生命週期。
 * 訂單表、街口 HTTP 與寄信是替身，見 tests/Support/d10-attempt-binding-fixture.php。
 *
 *   A  付款頁交給顧客後 15 分鐘內不能重付、寫還要等多久；滿 15 分鐘開放。只替街口宣告，別家金流不受影響。
 *   B  已付款但金額不符、幣別不符、核心拒收、沒有交易號：留 YS CART 讀得到的紀錄、不開放重付、店家收一封信；
 *      同一筆重送不多記、不多寄；紀錄寫不進去就不回收到，讓街口重送。
 *   C  編號不屬於這張訂單的付款成功：同樣留紀錄、不開放重付、一封信。
 *   D  開放重付之後，先前那一次才付款成功：直接入帳、只算一筆；金額不符時留紀錄。
 *   E  已逾時、已取消、已付款的訂單：留紀錄，店家信仍只有一封。
 *   F  後來同一筆入帳了：不再算另一筆錢。
 *   G  付款對帳查到已付款但不符：同樣留紀錄、不開放重付、一封信；查到還沒付款不影響開放。
 *   H  更新前已收到、沒有入帳的付款：更新後第一個請求整批補成 YS CART 讀得到的紀錄，補完之前不依時間開放重付；對帳時也會補。
 *   I  YS CART 沒有這兩個接點（3.0.4 以前）：不多寫、不出錯，付款通知照舊處理。
 *
 * 用法：php -n -d sys_temp_dir=<暫存夾> -d extension_dir=<ext> -d extension=mbstring
 *       tests/regression/v1111_unpaid_redirect_reopen_behavior.php --core-root=<YS CART 根目錄> [--plugin-root=<外掛根目錄>]
 * 沒給 --core-root 時印 SKIP 並以 0 結束。
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce\Email {
	/** 店家信替身：範本都在、都啟用，寄出的記下來。 */
	final class YSEmailManager {
		/** @var list<array{template:string,order_id:int,data:array<string,mixed>}> */
		public static array $sent = [];
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_template( string $key ): object { return (object) [ 'template_key' => $key, 'is_enabled' => 1 ]; }
		public function send_payment_settlement_admin_notice( string $template, object $order, array $data = [] ): bool {
			self::$sent[] = [ 'template' => $template, 'order_id' => (int) $order->id, 'data' => $data ];
			return true;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	/** 後台「已結束的訂單收到付款」提醒索引替身：只要回報寫好了。 */
	final class YSPaidAfterCloseRegistry {
		public static function record( int $order_id, string $kind, array $facts = [], ?int $now = null ): bool { return $order_id > 0; }
	}
	/** 店家信上的付款方式名稱替身。 */
	final class YSOrderPaymentMethodDisplay {
		public static function name( object $order, mixed ...$unused ): string { return '街口支付'; }
	}
}

namespace {
	use YangSheep\Ecommerce\Email\YSEmailManager as Mail;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch as Dispatch;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentLateSuccess as Late;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentReturnCheck as ReturnCheck;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentObservation as Observation;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler as Reconciler;
	use YangSheep\YSCartJkopay\Plugin;

	$lp_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
	$lp_options = is_array( $lp_options ) ? $lp_options : [];
	$GLOBALS['d10_core_root']   = is_string( $lp_options['core-root'] ?? null ) ? rtrim( str_replace( '\\', '/', $lp_options['core-root'] ), '/' ) : '';
	$GLOBALS['d10_plugin_root'] = is_string( $lp_options['plugin-root'] ?? null ) ? $lp_options['plugin-root'] : dirname( __DIR__, 2 );
	if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentDispatch.php' ) ) {
		echo "SKIP v1111_unpaid_redirect_reopen_behavior: 需要 --core-root=<YS CART 根目錄>\n";
		exit( 0 );
	}

	$GLOBALS['d10_core_settlement_policy'] = true;
	define( 'MINUTE_IN_SECONDS', 60 );
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function __( string $text, string $domain = 'default' ): string { return $text; }
	require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';
	if ( is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentMerchantTradeNo.php' ) ) {
		require_once $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentMerchantTradeNo.php';
	}

	/** YS CART 有沒有晚到付款的讀取點（3.0.5 起）、顧客回到本站時的查詢（3.0.6 起）。 */
	$reads_records  = class_exists( Late::class );
	$checks_returns = class_exists( ReturnCheck::class );
	echo 'MODE core=' . ( defined( 'YS_ECOMMERCE_VERSION' ) ? YS_ECOMMERCE_VERSION : '?' )
		. ' records=' . ( $reads_records ? 'yes' : 'no' ) . ' return_check=' . ( $checks_returns ? 'yes' : 'no' ) . "\n";

	const LP_KEY = '_ys_jkopay_late_paid';
	const LP_DAY = 86400;

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label, mixed $diag = null ) use ( &$pass, &$fail ): void {
		if ( $ok ) {
			++$pass;
			echo "PASS {$label}\n";
			return;
		}
		++$fail;
		echo "FAIL {$label} " . json_encode( $diag, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) . "\n";
	};
	$cell = static function ( string $name, callable $body ) use ( $check, $reads_records ): void {
		echo "## {$name}\n";
		D10::reset();
		Mail::$sent = [];
		Plugin::instance()->init();
		if ( $reads_records ) {
			Late::register();
		}
		do_action( 'init' );
		try {
			$body();
		} catch ( \Throwable $error ) {
			$check( false, $name . '：執行時丟出例外', get_class( $error ) . ': ' . $error->getMessage() . ' @' . basename( $error->getFile() ) . ':' . $error->getLine() );
		}
	};

	/** 送出這一次街口付款，並把付款頁交給顧客；回傳送給街口的編號。 */
	$hand_over = static function ( int $id, array $dispatch ): string {
		$paid = d10_pay( $id, $dispatch );
		if ( empty( $paid['result']['success'] ) || ! Dispatch::claim_payable_handoff( $id, $dispatch['token'], $dispatch['operation_key'] ) ) {
			throw new RuntimeException( 'payment page was not handed over: ' . json_encode( $paid, JSON_UNESCAPED_UNICODE ) );
		}
		$calls = D10::calls( '/platform/entry' );
		return (string) ( $calls[ count( $calls ) - 1 ]['payload']['platform_order_id'] ?? '' );
	};
	/** 顧客結帳選街口、到付款頁沒付就離開。 */
	$leave = static function ( int $id, array $row = [] ) use ( $hand_over ): string {
		D10::seed( $id, $row + [ 'paid_at' => null, 'refunded_amount' => '0.00' ] );
		return $hand_over( $id, d10_checkout( $id ) );
	};
	/** 付款頁交給顧客之後第 $seconds 秒，重付入口看到的。 */
	$view = static function ( int $id, int $seconds ) use ( $reads_records ): array {
		$detail = D10::detail( $id );
		$column = D10::$rows[ $id ]['gateway_trade_no'];
		$record = $detail[ Dispatch::KEY ];
		$at     = max( (int) ( $record['payable_handoff']['claimed_at'] ?? 0 ), (int) ( $record['submitted_at'] ?? 0 ) ) + $seconds;
		$shown  = Dispatch::repay_availability( $detail, $id, $at, (string) D10::$rows[ $id ]['gateway_id'], $column );
		$late   = $reads_records ? Late::repay_refusal( $detail ) : null;
		return [
			'open'    => null === $late && true === $shown['actionable'] && Dispatch::UNPAID_TERMINAL_ALLOWED === Dispatch::repay_interlock( $detail, $id, $column, $at ),
			'message' => $shown['message'],
			'wait'    => $shown['retry_after'] ?? null,
			'late'    => $late,
		];
	};
	$pay      = static fn ( string $number, string $trade, mixed $price = '500', array $extra = [] ): int => d10_callback( d10_tx( $number, 0, $trade, $price, $extra ) )->get_status();
	$records  = static fn ( int $id ): array => $reads_records ? Late::records( D10::detail( $id ) ) : [];
	$mails    = static fn ( int $id ): array => array_column( array_filter( Mail::$sent, static fn ( array $mail ): bool => $id === $mail['order_id'] ), 'template' );
	$status   = static function ( int $id, string $to ): void { D10::$rows[ $id ]['status'] = $to; YSOrder::forget( $id ); };
	$facts    = static fn ( int $id ): array => [
		'row'    => array_diff_key( D10::$rows[ $id ] ?? [], [ 'payment_detail' => 1 ] ),
		'ledger' => array_column( D10::ledger( $id ), 'reason' ),
		'late'   => D10::detail( $id )[ LP_KEY ] ?? null,
		'mails'  => Mail::$sent,
		'logs'   => array_slice( D10::$logs, -4 ),
	];
	/** YS CART 提交入帳之後發的已付款事件（夾具的訂單寫入不發）。 */
	$order_paid = static function ( int $id ): void { do_action( 'ys_ec_order_paid', $id, D10::detail( $id ) ); };

	if ( ! $reads_records ) {
		$cell( 'I 沒有接點的 YS CART：照舊', static function () use ( $check, $leave, $pay, $mails, $facts, $order_paid ): void {
			$ok     = $leave( 991 );
			$paid   = $pay( $ok, 'TX991' );
			$order_paid( 991 );
			$check( 200 === $paid && 'processing' === D10::status( 991 ) && 1 === D10::paid_transitions( 991 ) && ! array_key_exists( LP_KEY, D10::detail( 991 ) ), 'I1 付款成功照舊入帳一次', [ $paid, $facts( 991 ) ] );
			$held   = $leave( 992 );
			$reply  = $pay( $held, 'TX992', '400' );
			$again  = $pay( $held, 'TX992', '400' );
			$check( 200 === $reply && 200 === $again && 'pending' === D10::status( 992 ) && 1 === count( D10::ledger( 992 ) ) && ! array_key_exists( LP_KEY, D10::detail( 992 ) ) && [] === $mails( 992 ),
				'I2 金額不符照舊記進遲到付款紀錄，不多寫 YS CART 讀不到的東西、不多寄信', [ $reply, $again, $facts( 992 ) ] );
			$known = $leave( 993 );
			$other = $pay( 'YSJ993A0123456789ABCDEF', 'TX993' );
			d10_inquiry( [ d10_tx( $known, 0, 'TX993B', '400' ) ] );
			$query = d10_reconcile( 993 );
			$check( 200 === $other && 1 === D10::events_for( 993, 'jkopay_paid_not_settled' ) && 'hold' === $query['action'] && ! array_key_exists( LP_KEY, D10::detail( 993 ) ) && [] === $mails( 993 ),
				'I3 編號不屬於這張訂單的付款、對帳查到金額不符：照舊寫訂單紀錄', [ $other, $query, $facts( 993 ) ] );
			$declared = apply_filters( 'ys_ec_repay_attempt_history_keys', [], D10::GATEWAY_ID, D10::GATEWAY_ID, 991 );
			$check( in_array( 'ys_jkopay_platform_order_id', $declared, true ), 'I4 重付歸檔照舊', $declared );
			do_action( 'init' );
			$check( [] === D10::$options && 0 === D10::$scans && ! array_key_exists( LP_KEY, D10::detail( 992 ) ), 'I5 不找舊紀錄、不記「補完了」：YS CART 之後更新時才補', [ D10::$options, D10::$scans ] );
		} );
		echo "SUMMARY pass={$pass} fail={$fail}\n";
		exit( $fail > 0 ? 1 : 0 );
	}

	$cell( 'A 沒付就離開，15 分鐘後開放', static function () use ( $check, $leave, $view, $facts ): void {
		$number = $leave( 901 );
		$early  = $view( 901, 899 );
		$due    = $view( 901, 900 );
		$check( false === $early['open'] && 1 === $early['wait'] && str_contains( (string) $early['message'], '1 分鐘後' ), 'A1 滿 15 分鐘之前不能重付，頁面寫還要等多久', $early );
		$check( true === $due['open'], 'A2 沒付就離開的顧客，滿 15 分鐘可以重新付款', $due );
		$check( '' !== $number && $number === ( D10::detail( 901 )['mer_trade_no'] ?? null ) && '' === (string) D10::$rows[901]['gateway_trade_no'], 'A3 送給街口的編號留在付款明細', $facts( 901 ) );
		$declared = static fn ( mixed $value, string $provider, string $gateway ): mixed => apply_filters( 'ys_ec_redirect_late_success_recorded', $value, $provider, $gateway );
		$others   = [
			'ecpay'                 => $declared( false, 'ecpay', 'ys_ec_ecpay_credit' ),
			'other provider'        => $declared( false, 'ecpay', D10::GATEWAY_ID ),
			'other gateway'         => $declared( false, 'jkopay', 'ys_ec_jkopay_other' ),
			'payuni jkopay'         => $declared( false, 'payuni', 'ys_ec_payuni_jkopay' ),
			'kept null'             => $declared( null, 'newebpay', 'ys_ec_newebpay_atm' ),
		];
		$check( [] === array_filter( $others ) && true === $declared( true, 'ecpay', 'ys_ec_ecpay_credit' ) && true === $declared( false, 'jkopay', D10::GATEWAY_ID ), 'A4 只替街口宣告，別家金流維持原本的值', $others );
		$check( in_array( LP_KEY, Late::keys(), true ) && in_array( 'ecpay_late_paid', Late::keys(), true ), 'A5 YS CART 認得街口的紀錄鍵，原本的鍵都還在', Late::keys() );
	} );

	$cell( 'B 已付款但沒能入帳', static function () use ( $check, $leave, $view, $pay, $records, $mails, $facts ): void {
		$n1 = $leave( 911 );
		$b1 = $pay( $n1, 'TX911', '400' );
		$v1 = $view( 911, LP_DAY );
		$r1 = $records( 911 );
		$check( 200 === $b1 && 'pending' === D10::status( 911 ) && false === $v1['open'] && str_contains( (string) ( $v1['late']['facts'] ?? '' ), '400 TWD' ), 'B1 金額不符：不開放重付，顧客看到已收到付款', [ $b1, $v1, $facts( 911 ) ] );
		$check( 1 === count( $r1 ) && 'TX911' === $r1[0]['trade_no'] && $n1 === $r1[0]['mer_trade_no'] && 400.0 === (float) $r1[0]['amount'] && 'TWD' === $r1[0]['currency'] && '' !== $r1[0]['at'] && 'rejected' === $r1[0]['kind'],
			'B2 YS CART 讀得到是哪一筆：交易號、送出編號、金額、時間', $r1 );
		$check( 1 === count( $mails( 911 ) ) && 1 === count( D10::ledger( 911 ) ) && 1 === D10::events_for( 911, 'jkopay_late_payment' ), 'B3 店家收一封信；原本的遲到付款紀錄與訂單紀錄照舊', $facts( 911 ) );
		$again = $pay( $n1, 'TX911', '400' );
		$check( 200 === $again && 1 === count( $records( 911 ) ) && 1 === count( $mails( 911 ) ), 'B4 同一筆重送不多記、不多寄', $facts( 911 ) );

		$n2 = $leave( 912 );
		$b5 = $pay( $n2, 'TX912', '500', [ 'currency' => 'USD' ] );
		$v5 = $view( 912, LP_DAY );
		$check( 200 === $b5 && 'pending' === D10::status( 912 ) && false === $v5['open'] && str_contains( (string) ( $v5['late']['facts'] ?? '' ), '500 USD' ) && 1 === count( $mails( 912 ) ), 'B5 幣別不符：不開放重付、一封信', [ $b5, $v5, $facts( 912 ) ] );

		$n3 = $leave( 913 );
		D10::$rows[913]['total'] = '600.00';
		YSOrder::forget( 913 );
		$b6 = $pay( $n3, 'TX913' );
		$v6 = $view( 913, LP_DAY );
		$check( 200 === $b6 && 'pending' === D10::status( 913 ) && [ 'lifecycle_rejected' ] === array_column( D10::ledger( 913 ), 'reason' ) && false === $v6['open'] && [ 'TX913' ] === array_column( $records( 913 ), 'trade_no' ), 'B6 核心拒收（送出後訂單金額被改）：不開放重付', [ $b6, $v6, $facts( 913 ) ] );
		$pay( $n3, 'TX913' );
		$check( 1 === count( $mails( 913 ) ) && 1 === count( $records( 913 ) ), 'B7 核心拒收：店家只收一封信，重送也不多寄', $facts( 913 ) );

		$n4 = $leave( 914 );
		$b8 = $pay( $n4, '' );
		$v8 = $view( 914, LP_DAY );
		$check( 200 === $b8 && false === $v8['open'] && null !== $v8['late'] && 1 === count( $mails( 914 ) ) && 1 === count( $records( 914 ) ), 'B8 沒有交易號的付款成功：不開放重付、一封信', [ $b8, $v8, $facts( 914 ) ] );

		$n5 = $leave( 915 );
		$b9 = d10_callback( [], '{"transaction":{"platform_order_id":"' . $n5 . '","status":0,"tradeNo":"TX915","trans_time":"2026-12-02 12:00:00","currency":"TWD","final_price":500.5}}' )->get_status();
		$v9 = $view( 915, LP_DAY );
		$check( 200 === $b9 && false === $v9['open'] && 500.5 === ( $records( 915 )[0]['amount'] ?? null ), 'B9 街口送來小數金額：不開放重付，紀錄寫街口送來的金額', [ $b9, $v9, $facts( 915 ) ] );

		$n6 = $leave( 916 );
		D10::$update_hooks['late'] = static fn ( int $id, array $set ): ?string => 916 === $id && str_contains( (string) ( $set['payment_detail'] ?? '' ), LP_KEY ) ? 'fail' : null;
		$b10 = $pay( $n6, 'TX916', '400' );
		$b10r = [ $records( 916 ), $mails( 916 ) ];
		D10::$update_hooks = [];
		$b11 = $pay( $n6, 'TX916', '400' );
		$check( 500 === $b10 && [ [], [] ] === $b10r, 'B10 紀錄寫不進去：不回收到，讓街口重送', [ $b10, $b10r, $facts( 916 ) ] );
		$check( 200 === $b11 && 1 === count( $records( 916 ) ) && 1 === count( $mails( 916 ) ) && 1 === count( D10::ledger( 916 ) ) && 1 === D10::events_for( 916, 'jkopay_late_payment' ), 'B11 重送時補上，各只有一筆', [ $b11, $facts( 916 ) ] );
	} );

	$cell( 'C 編號不屬於這張訂單的付款成功', static function () use ( $check, $leave, $view, $pay, $records, $mails, $facts ): void {
		$leave( 921 );
		$c1 = $pay( 'YSJ921A0123456789ABCDEF', 'TX921' );
		$pay( 'YSJ921A0123456789ABCDEF', 'TX921' );
		$v1 = $view( 921, LP_DAY );
		$check( 200 === $c1 && false === $v1['open'] && 1 === count( $records( 921 ) ) && 'unknown_attempt' === $records( 921 )[0]['kind'] && 1 === count( $mails( 921 ) ) && 1 === D10::events_for( 921, 'jkopay_paid_not_settled' ),
			'C1 留紀錄、不開放重付、一封信；重送不重複', [ $c1, $v1, $facts( 921 ) ] );
	} );

	$cell( 'D 開放重付之後，先前那一次才付款成功', static function () use ( $check, $leave, $hand_over, $view, $pay, $records, $mails, $facts, $order_paid ): void {
		$old = $leave( 931 );
		$d0  = $view( 931, 900 );
		$new = $hand_over( 931, d10_repay( 931, D10::GATEWAY_ID, true ) );
		$d1  = $pay( $old, 'TX931' );
		$order_paid( 931 );
		$pay( $old, 'TX931' );
		$check( true === $d0['open'] && '' !== $new && $old !== $new && 200 === $d1 && 'processing' === D10::status( 931 ) && 1 === D10::paid_transitions( 931 ) && 'TX931' === D10::$rows[931]['gateway_trade_no']
			&& [] === $records( 931 ) && [] === $mails( 931 ) && [] === D10::ledger( 931 ), 'D1 先前那一次的付款直接入帳，只算一筆，不留待核對紀錄、不寄信', [ $d0, $old, $new, $d1, $facts( 931 ) ] );
		$d2 = $pay( $new, 'TX931B' );
		$check( 200 === $d2 && 1 === D10::paid_transitions( 931 ) && 'TX931' === D10::$rows[931]['gateway_trade_no'] && 1 === count( $mails( 931 ) ) && [] === $records( 931 ), 'D2 重付的那一次也付了：照原本的重複付款處理，一封信', [ $d2, $facts( 931 ) ] );
		// 已入帳的同一筆，訂單金額之後被改，街口又重送：不是另一筆錢。
		D10::$rows[931]['total'] = '600.00';
		YSOrder::forget( 931 );
		$pay( $old, 'TX931' );
		$check( [] === $records( 931 ) && 1 === count( $mails( 931 ) ), 'D3 已入帳的同一筆重送不會被當成另一筆錢', $facts( 931 ) );

		$old = $leave( 932 );
		$hand_over( 932, d10_repay( 932, D10::GATEWAY_ID, true ) );
		$d4  = $pay( $old, 'TX932', '400' );
		$v4  = $view( 932, LP_DAY );
		$check( 200 === $d4 && 'pending' === D10::status( 932 ) && false === $v4['open'] && [ 'previous_attempt' ] === array_column( $records( 932 ), 'kind' ) && $old === $records( 932 )[0]['mer_trade_no'] && 1 === count( $mails( 932 ) ),
			'D4 先前那一次金額不符：留紀錄、不開放重付、一封信', [ $d4, $v4, $facts( 932 ) ] );
	} );

	$cell( 'E 已逾時、已付款的訂單', static function () use ( $check, $leave, $hand_over, $view, $pay, $records, $mails, $status, $facts ): void {
		$n1 = $leave( 941 );
		$status( 941, 'timeout' );
		$e1 = $pay( $n1, 'TX941', '400' );
		$pay( $n1, 'TX941', '400' );
		$check( 200 === $e1 && 'timeout' === D10::status( 941 ) && null !== $view( 941, LP_DAY )['late'] && 1 === count( $records( 941 ) ), 'E1 已逾時的訂單收到金額不符的付款：不再開放重付', [ $e1, $facts( 941 ) ] );
		$check( [ 'admin_payment_received_after_close' ] === $mails( 941 ), 'E2 店家信仍是「已結束的訂單收到付款」那一封，不多寄', $mails( 941 ) );
		$old = $leave( 942 );
		$new = $hand_over( 942, d10_repay( 942, D10::GATEWAY_ID, true ) );
		$pay( $new, 'TX942' );
		$e3  = $pay( $old, 'TX942B', '400' );
		$pay( $old, 'TX942B', '400' );
		$check( 200 === $e3 && 'processing' === D10::status( 942 ) && 'TX942' === D10::$rows[942]['gateway_trade_no'] && [ 'TX942B' ] === array_column( $records( 942 ), 'trade_no' ) && 1 === count( $mails( 942 ) ),
			'E3 已付款的訂單又收到金額不符的街口款：留紀錄、一封信，訂單不變', [ $e3, $facts( 942 ) ] );
		// 編號不屬於這張訂單的付款不進遲到付款紀錄，所以也沒有「已結束的訂單收到付款」那一封。
		foreach ( [ 943 => 'timeout', 944 => 'failed', 945 => 'cancelled' ] as $id => $closed ) {
			$leave( $id );
			$status( $id, $closed );
			$number = 'YSJ' . $id . 'A0123456789ABCDEF';
			$e4     = $pay( $number, 'TX' . $id );
			$pay( $number, 'TX' . $id );
			$check( 200 === $e4 && $closed === D10::status( $id ) && [ 'unknown_attempt' ] === array_column( $records( $id ), 'kind' ) && 1 === count( $mails( $id ) ) && 1 === D10::events_for( $id, 'jkopay_paid_not_settled' ),
				"E4 訂單已是 {$closed}、收到編號不屬於這張訂單的付款：留紀錄、店家收一封信，重送不重複", [ $e4, $facts( $id ) ] );
		}
		$n6 = $leave( 946 );
		$status( 946, 'cancelled' );
		$pay( $n6, 'TX946', '400' );
		$check( [] === $records( 946 ) && [ 'admin_payment_received_after_close' ] === $mails( 946 ) && 1 === count( D10::ledger( 946 ) ), 'E5 已取消的訂單收到金額不符的付款：照舊只寄「已結束的訂單收到付款」', $facts( 946 ) );
	} );

	$cell( 'F 後來同一筆入帳了', static function () use ( $check, $leave, $pay, $records, $mails, $facts, $order_paid ): void {
		$n = $leave( 951 );
		D10::$rows[951]['total'] = '600.00';
		YSOrder::forget( 951 );
		$pay( $n, 'TX951' );
		$before = [ count( $records( 951 ) ), count( $mails( 951 ) ) ];
		D10::$rows[951]['total'] = '500.00';
		YSOrder::forget( 951 );
		$f1 = $pay( $n, 'TX951' );
		$order_paid( 951 );
		$check( [ 1, 1 ] === $before && 200 === $f1 && 'processing' === D10::status( 951 ) && [] === $records( 951 ) && 1 === count( $mails( 951 ) ) && 1 === count( D10::detail( 951 )[ LP_KEY ] ?? [] ),
			'F1 店家改好訂單金額後同一筆入帳：不再算另一筆錢，不再寄信', [ $before, $f1, $facts( 951 ) ] );
		// 別家金流的訂單、沒有紀錄的訂單不動。
		D10::seed( 952, [ 'status' => 'processing', 'gateway_id' => 'ys_ec_ecpay_credit', 'payment_method' => 'ys_ec_ecpay_credit', 'gateway_trade_no' => 'EC952', 'payment_detail' => '{"trade_no":"EC952"}' ] );
		$raw = D10::$rows[952];
		$order_paid( 952 );
		$check( $raw === D10::$rows[952], 'F2 別家金流的訂單付款不受影響', D10::$rows[952] );
	} );

	$cell( 'G 付款對帳', static function () use ( $check, $leave, $view, $pay, $records, $mails, $facts, $checks_returns ): void {
		$query = static function ( int $id ): array {
			YSOrder::forget( $id );
			$result = ( new Reconciler() )->reconcile( YSOrder::find( $id ) );
			return [ $result->get_action(), $result->get_observation()['return_state'] ?? null ];
		};
		$n1 = $leave( 961 );
		d10_inquiry( [ d10_tx( $n1, 0, 'TX961', '400' ) ] );
		$g1 = $query( 961 );
		$query( 961 );
		$v1 = $view( 961, LP_DAY );
		$check( [ 'hold', 'paid' ] === $g1 && false === $v1['open'] && [ 'TX961' ] === array_column( $records( 961 ), 'trade_no' ) && 1 === count( $mails( 961 ) ), 'G1 查到已付款但金額不符：留紀錄、不開放重付、一封信', [ $g1, $v1, $facts( 961 ) ] );
		$pay( $n1, 'TX961', '400' );
		$check( 1 === count( $records( 961 ) ) && 1 === count( $mails( 961 ) ), 'G2 同一筆的付款通知之後才到：不多記、不多寄', $facts( 961 ) );

		$n3 = $leave( 963 );
		d10_inquiry( [ d10_tx( $n3, 0, 'TX963', '500', [ 'currency' => 'USD' ] ) ] );
		$g3 = $query( 963 );
		$check( [ 'hold', 'paid' ] === $g3 && false === $view( 963, LP_DAY )['open'] && '500 USD' === substr( (string) ( $view( 963, 0 )['late']['facts'] ?? '' ), -7 ), 'G3 查到已付款但幣別不符：不開放重付', [ $g3, $facts( 963 ) ] );

		$n4 = $leave( 964 );
		D10::$rows[964]['total'] = '600.00';
		d10_inquiry( [ d10_tx( $n4, 0, 'TX964', '500' ) ] );
		$g4 = $query( 964 );
		$check( [ 'hold', 'paid' ] === $g4 && false === $view( 964, LP_DAY )['open'] && 1 === count( $mails( 964 ) ), 'G4 送出後訂單金額被改、查到已付款：核心不會收，不開放重付', [ $g4, $facts( 964 ) ] );

		$n5 = $leave( 965 );
		d10_inquiry( [ d10_tx( $n5, 101, '', '500' ) ] );
		$g5 = $query( 965 );
		$check( 'hold' === $g5[0] && 'paid' !== $g5[1] && [] === $records( 965 ) && true === $view( 965, 900 )['open'] && [] === $mails( 965 ), 'G5 查到還沒付款：不留紀錄，滿 15 分鐘照樣開放', [ $g5, $facts( 965 ) ] );

		$n6 = $leave( 966 );
		d10_inquiry( [ d10_tx( $n6, 0, 'TX966', '500' ) ] );
		$g6 = d10_reconcile( 966 );
		$check( 'paid' === $g6['action'] && 'processing' === D10::status( 966 ) && [] === $records( 966 ) && [] === $mails( 966 ), 'G6 查到已付款而且相符：照舊入帳', [ $g6, $facts( 966 ) ] );

		if ( $checks_returns ) {
			$n7 = $leave( 967 );
			d10_inquiry( [ d10_tx( $n7, 0, 'TX967', '400' ) ] );
			ReturnCheck::run( 967 );
			$check( 'pending' === D10::status( 967 ) && false === $view( 967, 0 )['open'] && false === $view( 967, LP_DAY )['open'] && 1 === count( $records( 967 ) ) && 1 === count( $mails( 967 ) ),
				'G7 顧客回到本站、街口說已付款但金額不符：不會當成沒有查到結果而開放重付', [ $view( 967, 0 ), $facts( 967 ) ] );
			$n8 = $leave( 968 );
			d10_inquiry( [ d10_tx( $n8, 101, '', '500' ) ] );
			ReturnCheck::run( 968 );
			$check( 'pending' === D10::status( 968 ) && true === $view( 968, 1 )['open'] && [] === $records( 968 ), 'G8 顧客回到本站、街口說還沒付款：可以重新付款', [ $view( 968, 1 ), $facts( 968 ) ] );
		}
	} );

	/** 1.1.10 留下的遲到付款紀錄（金額不符的先前付款）。 */
	$old_ledger = static function ( int $id, array $over = [] ): void {
		$detail = D10::detail( $id );
		$detail['_ys_jkopay_late_settlements'] = [ str_repeat( 'a', 64 ) => $over + [
			'platform_order_id' => 'YSJ' . $id . 'A0123456789ABCDEF', 'trade_no' => 'TX' . $id, 'status' => 0, 'final_price' => '400', 'currency' => 'TWD',
			'class' => 'stale', 'reason' => 'amount_mismatch', 'recorded_at' => '2026-12-10 09:00:00',
		] ];
		D10::set_detail( $id, $detail );
		YSOrder::forget( $id );
	};
	/** 1.1.10 收到編號不屬於這張訂單的付款成功：只留在成功觀測（與訂單事件）。 */
	$old_seen = static function ( int $id, string $trade ): void {
		$seen = Observation::record_success( $id, 'YSJ' . $id . 'A0123456789ABCDEF', $trade, 500.0, 'callback' );
		if ( true !== $seen['persisted'] ) {
			throw new RuntimeException( 'success observation was not recorded' );
		}
		YSOrder::forget( $id );
	};

	$cell( 'H 更新前已收到、沒有入帳的付款', static function () use ( $check, $leave, $view, $records, $mails, $status, $facts, $old_ledger, $old_seen ): void {
		$number = $leave( 971 );
		$old_ledger( 971 );
		d10_inquiry( [ d10_tx( $number, 101, '', '500' ) ] );
		d10_reconcile( 971 );
		d10_reconcile( 971 );
		$h1 = $view( 971, LP_DAY );
		$check( false === $h1['open'] && [ 'TX971' ] === array_column( $records( 971 ), 'trade_no' ) && '2026-12-10 09:00' === $records( 971 )[0]['at'] && 'YSJ971A0123456789ABCDEF' === $records( 971 )[0]['mer_trade_no'] && 1 === count( $mails( 971 ) ),
			'H1 對帳時補上 YS CART 讀得到的紀錄（只補一次）、不開放重付、一封信', [ $h1, $facts( 971 ) ] );

		// 剛更新：還沒有任何請求跑過，站上有舊紀錄的單與只是沒付就離開的單。
		$updated = static function () use ( $leave, $old_ledger ): void {
			D10::$rows = D10::$options = D10::$row_cache = D10::$null_cached = [];
			D10::$scans = 0;
			Mail::$sent = [];
			$leave( 972 );
			$old_ledger( 972 );
			$leave( 973 );
		};
		$updated();
		$before = [ $view( 972, LP_DAY )['open'], $view( 973, LP_DAY )['open'] ];
		do_action( 'init' );
		$h3 = $view( 972, 0 );
		$check( [ false, false ] === $before, 'H2 補完之前不依時間開放重付（跟 1.1.10 一樣），沒有空窗', $before );
		$check( false === $h3['open'] && str_contains( (string) ( $h3['late']['facts'] ?? '' ), '400 TWD' ) && [ 'TX972' ] === array_column( $records( 972 ), 'trade_no' ) && 1 === count( $mails( 972 ) ),
			'H3 更新後第一個請求就補上：不開放重付、一封信', [ $h3, $facts( 972 ) ] );
		$check( false === $view( 973, 899 )['open'] && true === $view( 973, 900 )['open'] && ! array_key_exists( LP_KEY, D10::detail( 973 ) ) && [] === $mails( 973 ), 'H4 沒有舊紀錄的訂單，滿 15 分鐘照樣開放', [ $view( 973, 900 ), $facts( 973 ) ] );
		do_action( 'init' );
		do_action( 'init' );
		$check( 1 === D10::$scans && 1 === count( $records( 972 ) ) && 1 === count( $mails( 972 ) ), 'H5 補完就不再找，不重複記、不重複寄', [ D10::$scans, D10::$options, $facts( 972 ) ] );

		$updated();
		$leave( 974 );
		$old_ledger( 974 );
		$status( 974, 'timeout' );
		$leave( 975 );
		$old_seen( 975, 'TX975' );
		$status( 975, 'failed' );
		$leave( 976 );
		$old_ledger( 976 );
		D10::$rows[976]['gateway_id'] = D10::$rows[976]['payment_method'] = 'ys_ec_ecpay_credit';
		$leave( 977 );
		$old_ledger( 977 );
		$status( 977, 'processing' );
		$leave( 978 );
		$old_ledger( 978 );
		$status( 978, 'cancelled' );
		$leave( 979 );
		$old_ledger( 979 );
		$old_seen( 979, 'TX979' );
		$untouched = [ D10::$rows[977], D10::$rows[978] ];
		D10::seed( 970, [ 'payment_detail' => '{"_ys_jkopay_late_settlements":' ] );
		do_action( 'init' );
		$check( [ 'TX974' ] === array_column( $records( 974 ), 'trade_no' ) && [] === $mails( 974 ), 'H6 已逾時的訂單補上紀錄；當時已寄過「已結束的訂單收到付款」，不再寄', $facts( 974 ) );
		$check( [ 'unknown_attempt' ] === array_column( $records( 975 ), 'kind' ) && 'TX975' === $records( 975 )[0]['trade_no'] && 500.0 === (float) $records( 975 )[0]['amount'] && 1 === count( $mails( 975 ) ), 'H7 編號不屬於這張訂單的付款（當時只留在成功觀測、沒寄過信）也補上，一封信', $facts( 975 ) );
		$check( [ 'TX976' ] === array_column( $records( 976 ), 'trade_no' ) && 1 === count( $mails( 976 ) ), 'H8 之後改用別家金流、還沒付款的訂單也補上', $facts( 976 ) );
		$check( $untouched === [ D10::$rows[977], D10::$rows[978] ] && [] === $mails( 977 ) && [] === $mails( 978 ), 'H9 已付款、已取消的訂單不動、不寄信', [ $facts( 977 ), $facts( 978 ) ] );
		$check( 1 === count( $records( 979 ) ) && 1 === count( $mails( 979 ) ), 'H10 兩份舊紀錄是同一筆時只記一筆、一封信', $facts( 979 ) );
		$check( '{"_ys_jkopay_late_settlements":' === D10::$rows[970]['payment_detail'] && true === $view( 973, 900 )['open'], 'H11 付款明細讀不出來的訂單略過（YS CART 本來就不開放），不擋其他訂單', D10::$options );

		$updated();
		D10::$update_hooks['late'] = static fn ( int $id, array $set ): ?string => 972 === $id && str_contains( (string) ( $set['payment_detail'] ?? '' ), LP_KEY ) ? 'fail' : null;
		do_action( 'init' );
		do_action( 'init' );
		$failed = [ $view( 972, LP_DAY )['open'], $view( 973, LP_DAY )['open'], $records( 972 ), $mails( 972 ), D10::$scans ];
		D10::$update_hooks = [];
		$check( [ false, false, [], [], 1 ] === $failed, 'H12 有一筆寫不進去：先不依時間開放，也不是每個請求都重找', $failed );
		// 過了等候時間再試。
		foreach ( D10::$options as $name => $value ) {
			D10::$options[ $name ] = is_numeric( $value ) ? (int) $value - LP_DAY : $value;
		}
		do_action( 'init' );
		$check( 2 === D10::$scans && [ 'TX972' ] === array_column( $records( 972 ), 'trade_no' ) && 1 === count( $mails( 972 ) ) && true === $view( 973, 900 )['open'], 'H13 之後再試、補上了才開始依時間開放', [ D10::$scans, D10::$options, $facts( 972 ) ] );

		$updated();
		D10::$scan_fail = true;
		do_action( 'init' );
		D10::$scan_fail = false;
		$check( false === $view( 972, LP_DAY )['open'] && false === $view( 973, LP_DAY )['open'] && [] === $records( 972 ), 'H14 找舊紀錄的查詢失敗：不當成沒有舊紀錄', [ D10::$options, $facts( 972 ) ] );
	} );

	echo "SUMMARY pass={$pass} fail={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
