<?php

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLateSuccess;
use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy;
use YangSheep\Ecommerce\Utils\YSLogger;

defined( 'ABSPATH' ) || exit;

/**
 * 顧客到街口付款頁沒付就離開，過 YS CART 的等候時間（3.0.5 起，15 分鐘）要能重新付款；已經收到錢的不能被放行。
 *
 * YS CART 只替宣告過的金流依時間開放重付（declare_recorded()）。宣告的意思是：街口說已付款、但沒有入帳到訂單的每一筆，
 * 都在付款明細留下 YS CART 讀得到的紀錄（RECORD_KEY）。有紀錄時 YS CART 不再開放重付，後台付款資訊寫紅字請店家核對。
 *
 * 原本的遲到付款紀錄（YSJkopayPaymentAttempt::LATE_KEY）照舊寫，它以內容雜湊當鍵，YS CART 讀不到，所以另外留這一份。
 * YS CART 3.0.4 以前沒有這個讀取點，也不會依時間開放重付：不寫，一切照舊。
 */
final class YSJkopayLatePaid {
	/** 付款明細的鍵，值是清單；用 filter `ys_ec_payment_late_success_keys` 告訴 YS CART。 */
	public const RECORD_KEY = '_ys_jkopay_late_paid';

	/** 先前那一次付款之後才付款，沒有入帳。 */
	public const KIND_PREVIOUS = 'previous_attempt';
	/** 編號不是這張訂單目前或先前的付款。 */
	public const KIND_UNKNOWN = 'unknown_attempt';
	/** 目前這一次的付款不能入帳（金額、幣別、交易號不符，或 YS CART 拒收）。 */
	public const KIND_REJECTED = 'rejected';
	/** 後來這一筆已入帳到訂單：不是另一筆錢，YS CART 不算。 */
	private const KIND_SAME_PAYMENT = 'same_payment';

	/** 已經不能重新付款的訂單狀態：不留紀錄，照舊由 YS CART 的「已結束的訂單收到付款」處理。 */
	private const ENDED = [ 'cancelled', 'refunded', 'trash' ];

	/** 站台設定：1.1.10 以前留下的付款補完了沒有。值是 CAUGHT_UP，或下一次可以再試的 Unix 時間。 */
	private const CATCH_UP_OPTION = 'ys_jkopay_late_paid_catch_up';
	private const CAUGHT_UP       = 'done';

	/**
	 * filter `ys_ec_redirect_late_success_recorded`：只替街口回 true，其他原樣回傳。
	 * 1.1.10 以前留下的付款還沒補完時不替街口宣告：那些訂單 YS CART 還讀不到紀錄，依時間開放的話顧客會付兩次。
	 */
	public static function declare_recorded( $declared, $provider = '', $gateway_id = '' ) {
		return 'jkopay' === $provider && 'ys_ec_jkopay' === $gateway_id && self::CAUGHT_UP === get_option( self::CATCH_UP_OPTION ) ? true : $declared;
	}

	/**
	 * action `init`：更新後第一個請求，把還能重新付款的訂單上、1.1.10 以前收到而沒有入帳的街口付款整批補成紀錄，補完才開始宣告。
	 * YS CART 沒有讀取點時不找也不記，之後更新了 YS CART 才補。查詢失敗或有一張寫不進去時，一小時後再試。
	 */
	public static function catch_up(): void {
		global $wpdb;
		$state = get_option( self::CATCH_UP_OPTION, 0 );
		if ( self::CAUGHT_UP === $state || time() < (int) $state || ! self::core_reads_records() ) {
			return;
		}
		update_option( self::CATCH_UP_OPTION, time() + 3600, true );

		$ids  = $wpdb->get_col( $wpdb->prepare(
			'SELECT id FROM ' . YSOrder::table() . ' WHERE status IN ( %s, %s, %s, %s ) AND ( payment_detail LIKE %s OR payment_detail LIKE %s )',
			'pending',
			'offline_payment',
			'failed',
			'timeout',
			'%' . $wpdb->esc_like( YSJkopayPaymentAttempt::LATE_KEY ) . '%',
			'%' . $wpdb->esc_like( YSJkopayPaymentObservation::KEY ) . '%'
		) );
		$done = '' === (string) $wpdb->last_error;
		foreach ( $ids as $id ) {
			try {
				$order  = YSOrder::find( (int) $id );
				$detail = is_object( $order ) ? json_decode( (string) ( $order->payment_detail ?? '' ), true ) : null;
				// 付款明細讀不出來的訂單，YS CART 本來就不開放重付，略過。
				$done = is_object( $order ) && ( ! is_array( $detail ) || null !== self::adopt_ledger( $order, $detail, true ) ) && $done;
			} catch ( \Throwable $error ) {
				$done = false;
				YSLogger::error( 'jkopay', '更新前留下的街口付款沒有補成紀錄，一小時後再試', [ 'order_id' => (int) $id, 'reason' => get_class( $error ) ] );
			}
		}
		if ( $done ) {
			update_option( self::CATCH_UP_OPTION, self::CAUGHT_UP, true );
		}
	}

	/** filter `ys_ec_payment_late_success_keys`。 @return array<int|string,mixed> */
	public static function contribute_key( $keys ): array {
		$keys   = is_array( $keys ) ? $keys : [];
		$keys[] = self::RECORD_KEY;
		return $keys;
	}

	/**
	 * 街口說已付款、但沒有入帳：留紀錄（同一筆只記一次），並請 YS CART 寄店家信（同一筆只寄一次）。
	 * 已結束的訂單不另外請寄：遲到付款紀錄那邊已經寄「已結束的訂單收到付款」。編號不認得的不進遲到付款紀錄，一律在這裡留、在這裡請寄。
	 *
	 * @param string $class 編號歸屬（YSJkopayPaymentAttempt::CLASS_*）
	 * @param mixed  $paid  街口回報的實收金額，照原值
	 * @return bool 紀錄已在，或不需要紀錄；false＝寫不進去
	 */
	public static function keep( object $order, string $class, string $number, string $trade_no, string $currency, mixed $paid ): bool {
		$order_id = (int) ( $order->id ?? 0 );
		$status   = (string) ( $order->status ?? '' );
		$unknown  = YSJkopayPaymentAttempt::CLASS_UNKNOWN === $class;
		if ( ! self::core_reads_records() || ( ! $unknown && in_array( $status, self::ENDED, true ) ) ) {
			return true;
		}

		$entry = self::entry( $class, $number, $trade_no, $currency, $paid, time() );
		if ( ! self::write( $order_id, [ $entry ] ) ) {
			return false;
		}
		if ( $unknown || '' === $entry['trade_no'] || ! in_array( $status, YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES, true ) ) {
			do_action( 'ys_ec_payment_late_success_recorded', $order_id );
		}
		return true;
	}

	/**
	 * 1.1.10 以前只寫在遲到付款紀錄裡的付款，補成 YS CART 讀得到的紀錄，並請 YS CART 寄店家信（已結束的訂單當時寄過了，不再請寄）。
	 *
	 * $with_seen：連只留在成功觀測、沒有入帳的也補（編號不認得的，當時只寫訂單事件、沒有寄信）。付款對帳不帶：那裡接著就會向街口查詢並入帳。
	 *
	 * @param array<string,mixed> $detail
	 * @return bool|null true＝這次有補；false＝不用補；null＝寫不進去
	 */
	public static function adopt_ledger( object $order, array $detail, bool $with_seen = false ): ?bool {
		if ( ! self::core_reads_records() ) {
			return false;
		}
		$order_id = (int) ( $order->id ?? 0 );
		$text     = static fn ( mixed $value ): string => is_string( $value ) ? $value : '';
		$ledger   = [];
		foreach ( (array) ( $detail[ YSJkopayPaymentAttempt::LATE_KEY ] ?? [] ) as $late ) {
			if ( is_array( $late ) && 0 === ( $late['status'] ?? null ) ) {
				$ledger[] = self::entry( $text( $late['class'] ?? '' ), $text( $late['platform_order_id'] ?? '' ), $text( $late['trade_no'] ?? '' ), $text( $late['currency'] ?? '' ), $text( $late['final_price'] ?? '' ), $text( $late['recorded_at'] ?? '' ) );
			}
		}
		$seen = [];
		foreach ( $with_seen ? (array) ( $detail[ YSJkopayPaymentObservation::KEY ]['entries'] ?? [] ) : [] as $observed ) {
			$number = $text( $observed['facts']['platform_order_id'] ?? '' );
			$trade  = $text( $observed['facts']['trade_no'] ?? '' );
			if ( '' !== $trade ) {
				$class  = YSJkopayPaymentAttempt::classify( $order_id, $number, $detail, $order, (string) ( $order->order_number ?? '' ) );
				$seen[] = self::entry( $class, $number, $trade, '', $observed['facts']['amount'] ?? null, $text( $observed['observed_at'] ?? '' ) );
			}
		}

		$with_ledger = self::with_entries( $detail, $ledger );
		$with_all    = self::with_entries( $with_ledger, $seen );
		if ( $with_all === $detail ) {
			return false;
		}
		if ( ! self::write( $order_id, array_merge( $ledger, $seen ) ) ) {
			return null;
		}
		if ( $with_all !== $with_ledger || in_array( '', array_column( $ledger, 'trade_no' ), true )
			|| ! in_array( (string) ( $order->status ?? '' ), YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES, true ) ) {
			do_action( 'ys_ec_payment_late_success_recorded', $order_id );
		}
		return true;
	}

	/**
	 * action `ys_ec_order_paid`（YS CART 已把訂單記成已付款）：先前記過的同一筆後來入帳了，標成同一筆付款，不再算另一筆錢。
	 * 比 YS CART 自己的晚到付款通知先跑（掛 10，YS CART 掛 20）。寫不進去只記警告，不影響入帳。
	 */
	public static function on_order_paid( $order_id ): void {
		$order_id = is_numeric( $order_id ) ? (int) $order_id : 0;
		try {
			if ( is_callable( [ YSOrder::class, 'forget' ] ) ) {
				YSOrder::forget( $order_id );
			}
			$order  = $order_id > 0 ? YSOrder::find( $order_id ) : null;
			$detail = is_object( $order ) ? json_decode( (string) ( $order->payment_detail ?? '' ), true ) : null;
			if ( ! is_array( $detail ) || self::with_same_payment( $detail ) === $detail ) {
				return;
			}
			$result = YSPaymentDetailStore::mutate(
				$order_id,
				static fn ( array $fresh ): array => self::with_same_payment( $fresh ),
				YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
				false
			);
			if ( $result->is_persisted() ) {
				return;
			}
			$reason = (string) $result->get_outcome();
		} catch ( \Throwable $error ) {
			$reason = get_class( $error );
		}
		YSLogger::warning( 'jkopay', '訂單已付款，但先前留下的街口待核對紀錄沒有標成同一筆付款', [ 'order_id' => $order_id, 'reason' => $reason ] );
	}

	/** YS CART 有晚到付款的讀取點（3.0.5 起），才會依時間開放重付。 */
	private static function core_reads_records(): bool {
		return class_exists( YSPaymentLateSuccess::class );
	}

	/**
	 * YS CART 認得的一筆紀錄：文字只收可列印的 ASCII，金額是正數（整數元記成整數），讀不出金額時是 null。
	 *
	 * @param int|string $detected_at Unix 秒，或站台時間字串
	 * @return array{trade_no:string,mer_trade_no:string,amount:int|float|null,currency:string,kind:string,detected_at:int|string}
	 */
	private static function entry( string $class, string $number, string $trade_no, string $currency, mixed $paid, int|string $detected_at ): array {
		$printable = static fn ( string $text ): string => substr( (string) preg_replace( '/[^\x21-\x7E]/', '', $text ), 0, 64 );
		$amount    = ( is_int( $paid ) || is_float( $paid ) || is_string( $paid ) ) && is_numeric( $paid ) ? (float) $paid : 0.0;
		if ( ! is_finite( $amount ) || $amount <= 0 ) {
			$amount = null;
		} elseif ( floor( $amount ) === $amount && $amount < PHP_INT_MAX ) {
			$amount = (int) $amount;
		}

		return [
			'trade_no'     => $printable( $trade_no ),
			'mer_trade_no' => $printable( $number ),
			'amount'       => $amount,
			// 街口沒寫幣別時就是新台幣；寫了別的照寫，不是三碼代號的留空。
			'currency'     => '' === $currency ? 'TWD' : ( 1 === preg_match( '/^[A-Z]{3}$/D', $currency ) ? $currency : '' ),
			'kind'         => match ( $class ) {
				YSJkopayPaymentAttempt::CLASS_STALE   => self::KIND_PREVIOUS,
				YSJkopayPaymentAttempt::CLASS_UNKNOWN => self::KIND_UNKNOWN,
				default                               => self::KIND_REJECTED,
			},
			'detected_at'  => $detected_at,
		];
	}

	/** @param list<array<string,mixed>> $entries */
	private static function write( int $order_id, array $entries ): bool {
		$reason = '';
		try {
			$result = YSPaymentDetailStore::mutate(
				$order_id,
				static fn ( array $fresh ): array => self::with_entries( $fresh, $entries ),
				YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
				false
			);
			if ( $result->is_persisted() ) {
				return true;
			}
			$reason = (string) $result->get_outcome();
		} catch ( \Throwable $error ) {
			$reason = get_class( $error );
		}
		YSLogger::error( 'jkopay', 'CRITICAL: 街口已付款但未入帳，給 YS CART 的紀錄寫不進去', [
			'order_id'          => $order_id,
			'platform_order_id' => implode( ',', array_column( $entries, 'mer_trade_no' ) ),
			'trade_no'          => implode( ',', array_column( $entries, 'trade_no' ) ),
			'reason'            => $reason,
		] );
		return false;
	}

	/**
	 * 加上還沒記過的；已經入帳的那一筆不是另一筆錢，不加。
	 *
	 * @param array<string,mixed>       $detail
	 * @param list<array<string,mixed>> $entries
	 * @return array<string,mixed>
	 */
	private static function with_entries( array $detail, array $entries ): array {
		$settled = YSJkopayPaymentObservation::settled_trades( $detail );
		$records = $detail[ self::RECORD_KEY ] ?? [];
		$records = is_array( $records ) && array_is_list( $records ) ? $records : [ $records ];
		foreach ( $entries as $entry ) {
			$known = in_array( $entry['trade_no'], $settled, true );
			foreach ( $records as $record ) {
				$known = $known || ( is_array( $record )
					&& $entry['trade_no'] === ( $record['trade_no'] ?? null ) && $entry['mer_trade_no'] === ( $record['mer_trade_no'] ?? null )
					&& ( '' !== $entry['trade_no'] || $entry['amount'] === ( $record['amount'] ?? null ) ) );
			}
			if ( ! $known ) {
				$records[]                  = $entry;
				$detail[ self::RECORD_KEY ] = $records;
			}
		}
		return $detail;
	}

	/**
	 * @param array<string,mixed> $detail
	 * @return array<string,mixed>
	 */
	private static function with_same_payment( array $detail ): array {
		$settled = YSJkopayPaymentObservation::settled_trades( $detail );
		foreach ( (array) ( $detail[ self::RECORD_KEY ] ?? [] ) as $index => $record ) {
			if ( is_array( $record ) && in_array( $record['trade_no'] ?? null, $settled, true ) ) {
				$detail[ self::RECORD_KEY ][ $index ]['kind'] = self::KIND_SAME_PAYMENT;
			}
		}
		return $detail;
	}
}
