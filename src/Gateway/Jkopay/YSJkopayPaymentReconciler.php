<?php

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult;
use YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface;
use YangSheep\Ecommerce\Utils\YSLogger;

/**
 * 街口付款對帳（逾時前主動查詢）
 *
 * 只認目前付款嘗試。
 *   - supports()：只認目前閘道是街口的訂單；換到別家後留下的街口鍵不算（否則會搶走別家對帳器）。
 *   - reconcile()：只查目前嘗試綁定的號碼（不退回商城單號），只看號碼完全相符、唯一的那一筆。
 *     狀態依官方查詢碼（0／100／101／102，整數或完全相同的數字字串）：
 *       - 0 交易成功：有交易序號、幣別 TWD、金額等於這次嘗試凍結金額（訂單金額有小數時另要是相鄰的整數元；
 *         金額照原值當 paid_amount 交 Core，Core 3.0.2.x 會拒收小數訂單的整數實收、訂單留在待付款）才判已付款；
 *         金額只收 JSON 整數或整數字串，浮點數不收（hold）。查單入帳的交易號隨付款明細
 *         寫成訂單備註（YSJkopayPaymentObservation::QUERY_PAID_NOTE），另寫一筆查單成功訂單事件。
 *         交易號無法辨識、與這次嘗試已記錄的不同（只核新格式號碼）、幣別或金額不符時 hold，
 *         訂單事件照寫原因，並給 Core 留一筆「已付款但沒入帳」（YSJkopayLatePaid），Core 不會開放重付。
 *       - 100 付款失敗：付款編號、交易序號、金額都和訂單相同時判失敗（目標狀態是取消），Core 照付款期限關單；
 *         對不上時 hold 並標成沒有付款，見 not_paid()。目前嘗試已記過交易序號、街口回的不同或沒有給時只 hold。
 *         之後 Core 開的新嘗試換新號碼，舊號碼若晚到成功仍照晚到成功流程交 Core 入帳。
 *       - 101 訂單尚未付款、102 訂單編號不存在、其他：hold（不是付款失敗）。
 */
final class YSJkopayPaymentReconciler implements YSPaymentReconcilerInterface {
	/** 查單確認付款成功時寫的訂單事件（另表，不動 payment_detail）。 */
	public const EVENT_QUERY_PAID = 'jkopay_query_paid';

	private YSJkopayClient $client;

	public function __construct( ?YSJkopayClient $client = null ) {
		$this->client = $client ?: new YSJkopayClient();
	}

	public function supports( object $order ): bool {
		$gateway_id = is_string( $order->gateway_id ?? null ) ? $order->gateway_id : '';
		if ( '' === $gateway_id ) {
			$gateway_id = is_string( $order->payment_method ?? null ) ? $order->payment_method : '';
		}

		return YSJkopayGateway::GATEWAY_ID === $gateway_id;
	}

	public function reconcile( object $order ): YSPaymentReconcileResult {
		$detail            = $this->payment_detail( $order );
		$order_id          = (int) ( $order->id ?? 0 );
		$platform_order_id = is_string( $detail['ys_jkopay_platform_order_id'] ?? null ) ? $detail['ys_jkopay_platform_order_id'] : '';

		// 1.1.10 以前只記在遲到付款紀錄的付款，先補成 Core 讀得到的紀錄；付款明細已經改過，這一輪不查，下一輪照常。
		if ( YSJkopayLatePaid::adopt_ledger( $order, $detail ) ) {
			return YSPaymentReconcileResult::hold( 'An earlier JKoPay payment is waiting for review.' );
		}
		if ( '' === $platform_order_id ) {
			return YSPaymentReconcileResult::unsupported( 'JKoPay platform order id is missing.' );
		}
		// 號碼字元不合 Inquiry 參數規則時不送查詢（避免把非法字元拼進查詢字串）。
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,60}$/D', $platform_order_id ) ) {
			return YSPaymentReconcileResult::error( 'JKoPay platform order id is invalid.' );
		}

		$class = YSJkopayPaymentAttempt::classify( $order_id, $platform_order_id, $detail, $order, (string) ( $order->order_number ?? '' ) );
		if ( ! in_array( $class, [ YSJkopayPaymentAttempt::CLASS_CURRENT, YSJkopayPaymentAttempt::CLASS_LEGACY_CURRENT ], true ) ) {
			return YSPaymentReconcileResult::hold( 'JKoPay number does not belong to the current payment attempt.' );
		}
		$current = YSJkopayPaymentAttempt::CLASS_CURRENT === $class;
		$frozen  = $current ? YSJkopayPaymentAttempt::frozen_amount( $detail ) : null;
		// 目前嘗試若已記過街口交易序號，查詢結果必須是同一筆。
		$recorded_trade = (string) ( $detail[ YSJkopayWebhookHandler::META_TRADE_NO ] ?? '' );

		try {
			$result = $this->client->inquiry( $platform_order_id );
		} catch ( \Throwable $e ) {
			return YSPaymentReconcileResult::error( 'JKoPay inquiry raised an exception.' );
		}
		$data = is_array( $result['data'] ?? null ) ? $result['data'] : [];

		if ( empty( $result['success'] ) ) {
			return YSPaymentReconcileResult::error( (string) ( $result['message'] ?? 'JKoPay inquiry failed.' ), null, $data );
		}

		$transactions = $data['result_object']['transactions'] ?? null;
		if ( ! is_array( $transactions ) ) {
			return YSPaymentReconcileResult::hold( 'JKoPay inquiry has no transaction list.', null, $data );
		}
		$matches = array_values( array_filter(
			$transactions,
			static fn( mixed $transaction ): bool => is_array( $transaction ) && ( $transaction['platform_order_id'] ?? null ) === $platform_order_id
		) );
		if ( 1 !== count( $matches ) ) {
			return YSPaymentReconcileResult::hold( 'JKoPay inquiry requires exactly one matching transaction.', null, $data );
		}
		$transaction = $matches[0];
		$status      = $this->extract_status( $transaction );
		$trade_no    = is_string( $transaction['tradeNo'] ?? null ) ? trim( $transaction['tradeNo'] ) : '';

		if ( 100 === $status ) {
			// 官方 100＝付款失敗。目前嘗試已記過交易序號時，要是同一個才判失敗；不同、或街口沒有給序號，都看不出是同一筆，先等之後再查。
			if ( '' !== $recorded_trade && $recorded_trade !== $trade_no ) {
				return YSPaymentReconcileResult::hold( 'JKoPay inquiry failed trade does not match the recorded one.', null, $data );
			}
			return $this->not_paid( $order, $detail, $platform_order_id, $trade_no, $this->extract_paid_amount( $transaction ), $data );
		}
		if ( 0 !== $status ) {
			return YSPaymentReconcileResult::hold( 'JKoPay inquiry has not confirmed payment.', null, $data );
		}

		$amount   = $this->extract_paid_amount( $transaction );
		$currency = is_string( $transaction['currency'] ?? null ) ? strtoupper( trim( $transaction['currency'] ) ) : '';
		$hold     = '';
		$why      = '';
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $trade_no ) ) {
			$hold = 'JKoPay inquiry has no confirmed trade number.';
			$why  = '交易號無法辨識';
		} elseif ( YSJkopayPaymentAttempt::CLASS_CURRENT === $class && '' !== $recorded_trade && $recorded_trade !== $trade_no ) {
			// 只核新格式號碼的嘗試：綁號時清掉舊交易序號，之後記下的只會是這一次的。升級前的舊格式號碼可能殘留舊版建單或
			// 先前通知寫的交易序號，同一個號碼後來真的付款成功時照常入帳（與付款成功通知一致）。
			$hold = 'JKoPay inquiry trade number differs from the recorded one.';
			$why  = '交易號與這次付款已記錄的不同';
		} elseif ( '' !== $currency && 'TWD' !== $currency ) {
			$hold = 'JKoPay inquiry currency is not TWD.';
			$why  = '幣別不是新台幣';
		} elseif ( ! self::amount_ok( $amount, $current, $frozen, $order->total ?? null ) ) {
			$hold = 'JKoPay inquiry amount does not match this payment attempt.';
			$why  = '金額與這次付款不符';
		}

		// 街口確認付款成功：不論能不能自動入帳都先留訂單事件（同一筆供方事實只寫一次）。
		// 回 paid 前不改 payment_detail，保留 Core 的查詢前像、入帳與事件恢復。
		$this->record_query_success( $order, $platform_order_id, $trade_no, $amount, $why );
		if ( '' !== $hold ) {
			// 寫不進去時已記 CRITICAL，照樣 hold，下一輪再記。
			YSJkopayLatePaid::keep( $order, $class, $platform_order_id, $trade_no, $currency, $transaction['final_price'] ?? null );
			$held = YSPaymentReconcileResult::hold( $hold, null, $data );
			// Core 3.0.6 起：顧客回到本站時這一次查到的是「已付款」，不是「沒有查到結果」，不能開放重付。
			return method_exists( $held, 'with_observation' ) ? $held->with_observation( [ 'return_state' => 'paid' ] ) : $held;
		}

		$payment_detail = $this->detail_from_query( $platform_order_id, $trade_no, (int) $amount );
		// 入帳的交易號隨付款明細交 Core：Core 收下入帳才和狀態同一次寫入，之後同一筆通知不會被當成重複付款。
		$note = YSJkopayPaymentObservation::query_paid_note( $trade_no );
		if ( null !== $note ) {
			$payment_detail = $payment_detail->add_note( $note, 'info' );
		}

		return YSPaymentReconcileResult::paid( $payment_detail, 'JKoPay inquiry confirmed payment.', $data );
	}

	/**
	 * 付款失敗，請 Core 關單。待付款的訂單，Core 核對付款編號、街口交易序號、金額（付款明細與回覆最外層都要有）都和訂單相同才收下，
	 * 不收的會一直停在待付款。核對不會過的改回「沒有付款」，由 Core 照等候次數關單：
	 *   - 街口沒有回金額，或和訂單總額不同（訂單總額有小數時，送給街口的是取整後的金額）；
	 *   - 訂單或付款明細記著別的交易編號；
	 *   - 1.1.9 以前送出的付款，付款明細沒有 mer_trade_no。
	 *
	 * 目標狀態用「取消」：期限到了一樣關單；期限內顧客回到本站時，Core 會讓訂單留在待付款並開放重新付款，用「失敗」則會馬上關單。
	 *
	 * @param array<string,mixed> $detail 訂單的付款明細
	 * @param array<string,mixed> $data   街口的回覆
	 */
	private function not_paid( object $order, array $detail, string $platform_order_id, string $trade_no, ?int $amount, array $data ): YSPaymentReconcileResult {
		$message = 'JKoPay inquiry reported a failed payment.';
		$stored  = array_filter(
			[ $detail['trade_no'] ?? null, $detail['gateway_trade_no'] ?? null, $order->gateway_trade_no ?? null ],
			static fn( mixed $value ): bool => is_scalar( $value ) && ! in_array( trim( (string) $value ), [ '', $trade_no ], true )
		);
		if ( null === $amount || (float) $amount !== (float) ( $order->total ?? 0 ) || [] !== $stored || ( $detail['mer_trade_no'] ?? null ) !== $platform_order_id ) {
			$held = YSPaymentReconcileResult::hold( $message, null, $data );
			return method_exists( $held, 'with_observation' ) ? $held->with_observation( [ 'return_state' => 'unpaid', 'kind' => 'unpaid' ] ) : $held;
		}
		return YSPaymentReconcileResult::failed( $this->failed_detail( $platform_order_id, $trade_no, $amount ), 'cancelled', $message, [ 'TradeAmt' => $amount ] + $data );
	}

	/**
	 * 查單確認付款成功：寫一筆訂單事件（同一筆供方事實只寫一次）。
	 *
	 * 寫不成只記 CRITICAL，不改變對帳結果；回錯會讓累計的 hold 走到可逾時取消。
	 *
	 * @param string $why 不能自動入帳的原因（空字串＝交由系統入帳），照實寫進訊息。
	 */
	private function record_query_success( object $order, string $platform_order_id, string $trade_no, ?int $amount, string $why ): void {
		$order_id = (int) ( $order->id ?? 0 );
		$facts    = [
			'order_id'          => $order_id,
			'platform_order_id' => substr( $platform_order_id, 0, 64 ),
			'trade_no'          => substr( $trade_no, 0, 64 ),
			'status'            => 0,
			'amount'            => $amount,
			'source'            => 'query',
		];
		$message  = '' === $why
			? '街口查單確認付款成功（交易號 %s，金額 %s），交由系統入帳。'
			: '街口查單確認付款成功（交易號 %s，金額 %s），但' . $why . '，系統沒有自動入帳；請到街口後台核對。';
		$recorded = false;
		try {
			$key      = self::EVENT_QUERY_PAID . ':' . hash( 'sha256', (string) json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION ) );
			$recorded = $order_id > 0 && class_exists( YSOrderAdmin::class ) && method_exists( YSOrderAdmin::class, 'log_order_event_once' )
				&& true === YSOrderAdmin::log_order_event_once( $order_id, self::EVENT_QUERY_PAID, $key, [
					'message'  => sprintf(
						$message,
						'' !== $facts['trade_no'] ? $facts['trade_no'] : '未提供',
						null !== $amount ? (string) $amount : '未提供'
					),
					'actor'    => 'system',
					'actor_id' => 0,
					'meta'     => $facts,
				] );
		} catch ( \Throwable $exception ) {
			unset( $exception );
			$recorded = false;
		}
		if ( ! $recorded ) {
			try {
				YSLogger::error( 'payment_reconcile', 'CRITICAL: 街口查單確認付款成功，但寫不進訂單紀錄', [
					'order_id'          => $order_id,
					'platform_order_id' => $facts['platform_order_id'],
					'trade_no'          => $facts['trade_no'],
				] );
			} catch ( \Throwable $exception ) {
				unset( $exception );
			}
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function payment_detail( object $order ): array {
		$detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		return is_array( $detail ) ? $detail : [];
	}

	/**
	 * 狀態只取同一筆、id 完全相符的交易；只認官方碼（整數或完全相同的數字字串，與通知同一套
	 * YSJkopayStatus::parse），"00"、"0.0"、小數、布林等其他值回 -1。
	 *
	 * @param array<string,mixed> $transaction
	 */
	private function extract_status( array $transaction ): int {
		return YSJkopayStatus::parse( $transaction['status'] ?? null ) ?? -1;
	}

	/**
	 * 查單成功款的金額能不能入帳（與付款成功通知同一套規則，見 YSJkopayWebhookHandler::success_problem()）：
	 * 照取整比對規則核訂單金額，目前嘗試另要等於凍結金額。送出後訂單金額被改時 Core 不會收，在這裡就不判已付款，才留得到紀錄。
	 */
	private static function amount_ok( ?int $amount, bool $current, ?int $frozen, mixed $book ): bool {
		return YSJkopayPaymentAttempt::amount_matches_book( $amount, $book ) && ( ! $current || $amount === $frozen );
	}

	/**
	 * @param int $amount 交給 Core 核對的街口實收（已在 amount_ok() 核過；照原值，不為了過 Core 的金額守衛改值）。
	 */
	private function detail_from_query( string $platform_order_id, string $trade_no, int $amount ): YSPaymentDetailDTO {
		$legacy = [
			'payment_type'                  => 'jkopay',
			'trade_status'                  => '0',
			'trade_no'                      => $trade_no,
			'gateway_trade_no'              => $trade_no,
			'mer_trade_no'                  => $platform_order_id,
			'response_code'                 => '0',
			'response_message'              => '',
			'ys_jkopay_platform_order_id'   => $platform_order_id,
			YSJkopayWebhookHandler::META_TRADE_NO => $trade_no,
			YSJkopayWebhookHandler::META_LAST_STATUS => 0,
			// 帶 paid_amount 讓核心金額守衛在 CAS 內再核一次（缺金額等於不核對）。
			'paid_amount'                   => (float) $amount,
		];

		return YSPaymentDetailDTO::from_legacy_array( $legacy, YSJkopayGateway::GATEWAY_ID );
	}

	/** 付款失敗的付款明細。金額是街口回覆的交易金額，給 Core 核對是不是這張訂單，不是收到的錢；交易序號空值時 Core 合併會略過。 */
	private function failed_detail( string $platform_order_id, string $trade_no, int $amount ): YSPaymentDetailDTO {
		$legacy = [
			'payment_type'                  => 'jkopay',
			'trade_status'                  => '100',
			'trade_no'                      => $trade_no,
			'gateway_trade_no'              => $trade_no,
			'mer_trade_no'                  => $platform_order_id,
			'response_code'                 => '100',
			'response_message'              => '',
			'ys_jkopay_platform_order_id'   => $platform_order_id,
			YSJkopayWebhookHandler::META_TRADE_NO => $trade_no,
			YSJkopayWebhookHandler::META_LAST_STATUS => 100,
			'paid_amount'                   => (float) $amount,
		];

		return YSPaymentDetailDTO::from_legacy_array( $legacy, YSJkopayGateway::GATEWAY_ID );
	}

	/**
	 * 同一筆交易的 final_price（訂單實際消費金額，整數元 TWD）。缺值、零、負值或非整數元回 null。
	 *
	 * @param array<string,mixed> $transaction
	 */
	private function extract_paid_amount( array $transaction ): ?int {
		$raw = $transaction['final_price'] ?? null;
		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : null;
		}
		if ( is_string( $raw ) && 1 === preg_match( '/^[1-9][0-9]{0,14}(?:\.0+)?$/D', $raw ) ) {
			return (int) $raw;
		}

		return null;
	}
}
