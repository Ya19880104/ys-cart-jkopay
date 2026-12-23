<?php
/**
 * 街口支付付款嘗試身分（重付時 platform_order_id 必須跟著嘗試走）
 *
 * 一張訂單可以重付很多次。街口 Entry API 規定 platform_order_id「需為唯一值，不可重複」，
 * 同一個號碼送出不同金額會被拒（result 200「Order has been used as entry but they do not
 * match with each others」）；付款未完成前用同號再呼叫 Entry 只會拿回同一個付款網址。
 * 所以這裡把號碼綁在 Core 的付款嘗試上：
 *
 *   - 同一次嘗試（同一把 Core operation key）不論 process_payment() 被呼叫幾次，都沿用存下的號碼；
 *   - 新的嘗試一定換新號碼，舊號碼的回呼永遠不會被當成目前這一次。
 *
 * 新付款採訂單編號及嘗試序號。既有的 `YSJ{訂單 ID}A{雜湊}` 仍可辨識及作為格式退路。
 *
 * 歸屬一律在 Core 訂單狀態＋付款明細 CAS 讀到的最新一列上判斷，只看付款嘗試身分，
 * 不用任何時間、transient 或「幾分鐘內算同一次」。
 *
 * @package YangSheep\YSCartJkopay\Gateway\Jkopay
 */

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailResult;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\Utils\YSPriceHelper;

final class YSJkopayPaymentAttempt {

    /** Core 付款嘗試的 provider 名稱。 */
    public const PROVIDER = 'jkopay';

    /** 回呼歸屬分類：目前嘗試（新格式號碼）。 */
    public const CLASS_CURRENT = 'current';

    /** 回呼歸屬分類：升級前發出、仍屬於目前嘗試的舊格式號碼。 */
    public const CLASS_LEGACY_CURRENT = 'legacy_current';

    /** 回呼歸屬分類：這張訂單先前的嘗試。 */
    public const CLASS_STALE = 'stale';

    /** 回呼歸屬分類：無法證明屬於這張訂單的任何嘗試。 */
    public const CLASS_UNKNOWN = 'unknown';

    /** 目前嘗試的街口號碼（根層；重付時由 Core 歸檔到嘗試歷史）。 */
    public const NUMBER_KEY = 'ys_jkopay_platform_order_id';

    /** 目前嘗試的 Core operation key（根層）。 */
    public const OPERATION_KEY = 'ys_jkopay_operation_key';

    /** 目前嘗試送給街口的金額（整數元，根層；同一嘗試不得改額）。 */
    public const AMOUNT_KEY = 'ys_jkopay_amount';

    /** 實際付款成功的號碼（退款用）。 */
    public const PAID_NUMBER_KEY = 'ys_jkopay_paid_platform_order_id';

    /**
     * 訂單金額有小數時，送出那一次用的商店進位設定（比對依據；根層）。整數金額不記。
     * 值：floor／ceil／round，或讀不到進位設定時的 ROUNDING_CORE_DEFAULT。
     */
    public const ROUNDING_KEY = 'ys_jkopay_rounding';

    /** 讀不到商店進位設定（舊 Core 沒有 YSPriceHelper）時記的值：照核心預設無條件捨去。 */
    public const ROUNDING_CORE_DEFAULT = 'core_default_floor';

    /** 遲到／異常付款帳本（不入帳，給店家人工處理）。底線開頭：Core 重付時不歸檔、不清除。 */
    public const LATE_KEY = '_ys_jkopay_late_settlements';

    /** 遲到付款的訂單事件動作名稱。 */
    public const LATE_EVENT = 'jkopay_late_payment';

    /** 帳本寫入結果。 */
    public const LATE_RECORDED  = 'recorded';
    public const LATE_DUPLICATE = 'duplicate';
    public const LATE_FULL      = 'full';
    public const LATE_FAILED    = 'failed';

    /** 帳本上限：超過就不再寫入（仍留 error log 與訂單事件）。 */
    private const LATE_MAX_ENTRIES = 20;

    /**
     * 這張訂單發過的街口號碼（底線開頭：Core 重付時不歸檔、不清除）。
     *
     * Core 的付款嘗試歷史只留最近 10 次；舊號碼滑出歷史後仍要認得出是「這張訂單先前的嘗試」，
     * 遲到付款才會記帳給店家，而不是被當成不認得的號碼只留 log。
     */
    public const ISSUED_KEY = '_ys_jkopay_issued_numbers';

    /** 發號清單上限：滿了就不再發新號（綁定失敗、不送 Entry），轉人工處理。 */
    private const ISSUED_MAX_ENTRIES = 50;

    /** 閘道 ID（與 YSJkopayGateway::GATEWAY_ID 相同；這裡不載入閘道類別）。 */
    private const GATEWAY_ID = 'ys_ec_jkopay';

    /** 帶可解析訂單 ID 的既有格式。 */
    private const NUMBER_PATTERN = '/^YSJ([1-9][0-9]{0,11})A([0-9A-F]{16})$/D';

    /**
     * 重付時交給 Core 歸檔到付款嘗試歷史的根層鍵（只在上一次是街口時貢獻）。
     * 不放網址（付款網址、QR 圖）與底線開頭的鍵：前者太長且對帳用不到，後者 Core 不收。
     */
    private const HISTORY_KEYS = [
        self::NUMBER_KEY,
        self::OPERATION_KEY,
        self::AMOUNT_KEY,
        'ys_jkopay_payment_type',
        'ys_jkopay_test_mode',
        'ys_jkopay_status_label',
        'ys_jkopay_callback_at',
        'ys_jkopay_trans_time',
    ];

    /**
     * 扣款前確認（confirm_url）：Core mark_paid() 接受的來源狀態。訂單不在這些狀態時，付款成功通知不會入帳。
     */
    private const CONFIRM_PAYABLE_STATUSES = [ 'pending', 'offline_payment' ];

    /** confirm_decision() 的結果：可以扣款。 */
    public const CONFIRM_PAYABLE = 'payable';

    // =========================================================================
    // 號碼
    // =========================================================================

    /**
     * 由訂單 ID 與 Core operation key 導出街口號碼；導不出時回空字串（呼叫端不得送出）。
     */
    public static function platform_order_id( int $order_id, string $operation_key ): string {
        if ( $order_id <= 0 || $order_id > 999999999999 || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $operation_key ) ) {
            return '';
        }

        return 'YSJ' . $order_id . 'A'
            . strtoupper( substr( hash( 'sha256', 'ys_jkopay_platform_order_id|' . $operation_key ), 0, 16 ) );
    }

    /** 新格式號碼裡的訂單 ID；不是新格式時回 0。 */
    public static function parse_order_id( string $number ): int {
        if ( 1 !== preg_match( self::NUMBER_PATTERN, $number, $match ) ) {
            return 0;
        }

        return (int) $match[1];
    }

    /** 是否為新格式號碼。 */
    public static function is_modern( string $number ): bool {
        return 1 === preg_match( self::NUMBER_PATTERN, $number );
    }

    /** 從付款嘗試取出實際存下的號碼。 */
    public static function attempt_number( int $order_id, array $attempt ): string {
        $stored = $attempt['id'] ?? null;
        return $order_id > 0 && self::attempt_is_jkopay( $attempt ) && is_string( $stored ) ? $stored : '';
    }

    // =========================================================================
    // 歸屬
    // =========================================================================

    /**
     * 回呼號碼屬於這張訂單的哪一次嘗試。
     *
     * 只用付款嘗試身分判斷，必須傳入 CAS 讀到的最新明細與訂單列。
     *
     * @param array<string,mixed> $detail
     * @param object|null         $row          最新訂單列（至少含 gateway_id、payment_method）
     * @param string              $order_number 舊版呼叫端保留的訂單編號參數
     */
    public static function classify( int $order_id, string $number, array $detail, ?object $row, string $order_number = '' ): string {
        unset( $order_number );
        if ( $order_id <= 0 || '' === $number ) {
            return self::CLASS_UNKNOWN;
        }

        $root = is_string( $detail[ self::NUMBER_KEY ] ?? null ) ? $detail[ self::NUMBER_KEY ] : '';

        if ( self::is_current_binding( $order_id, $number, $detail, $row ) ) {
            return self::CLASS_CURRENT;
        }
        if ( self::is_modern( $number ) ) {
            if ( self::parse_order_id( $number ) !== $order_id ) {
                return self::CLASS_UNKNOWN;
            }
            return self::number_is_known_old( $number, $detail )
                ? self::CLASS_STALE
                : self::CLASS_UNKNOWN;
        }

        // 升級前的舊格式號碼（商城單號）。
        if ( '' !== $root && hash_equals( $root, $number ) && ! self::is_modern( $root ) ) {
            $attempt = YSPaymentAttempt::current( $detail );
            if ( ! array_key_exists( self::OPERATION_KEY, $detail )
                && ( [] === $attempt || self::attempt_is_jkopay( $attempt ) )
                && self::row_gateway_is_jkopay( $row, true ) ) {
                return self::CLASS_LEGACY_CURRENT;
            }

            return self::CLASS_STALE;
        }

        if ( self::number_is_known_old( $number, $detail ) ) {
            return self::CLASS_STALE;
        }

        return self::CLASS_UNKNOWN;
    }

    /**
     * CAS 守衛：最新一列仍把這個號碼判成同一個分類（目前嘗試還要核凍結金額）。
     */
    public static function guard_for( int $order_id, string $number, string $expected_class, ?int $frozen_amount = null ): callable {
        return static function ( array $detail, ?object $row = null ) use ( $order_id, $number, $expected_class, $frozen_amount ): bool {
            if ( ! in_array( $expected_class, [ self::CLASS_CURRENT, self::CLASS_LEGACY_CURRENT ], true )
                || self::classify( $order_id, $number, $detail, $row ) !== $expected_class ) {
                return false;
            }
            if ( self::CLASS_CURRENT === $expected_class && null !== $frozen_amount ) {
                return self::amount_equals( $detail[ self::AMOUNT_KEY ] ?? null, $frozen_amount );
            }

            return true;
        };
    }

    /**
     * 扣款前確認（confirm_url，參考既有 Woo 街口外掛的做法）：這個編號現在付款，通知會不會入帳。
     *
     * 既有做法只看訂單是否待付款；這裡多看付款嘗試與金額：
     *   - 訂單狀態是 Core 入帳接受的來源狀態（pending、offline_payment）；
     *   - 編號是這張訂單目前的付款嘗試（舊格式在途單也算）；
     *   - 新格式編號：送出時凍結的金額仍等於最新訂單金額照商店進位設定取整的結果（與送出、綁號同一個進位函式
     *     charge_amount()；照 Core PAYUNi 綁號時的寫法，不用相鄰規則）。
     * 其他（舊嘗試、不認得的編號、已付款、已結束、送出後金額被改）回原因字串，街口據此不扣款，
     * 免得錢收了卻只能記遲到付款等人工處理。
     *
     * @param object $order 最新的訂單列（至少含 status、total、payment_detail、gateway_id、payment_method、order_number）
     */
    public static function confirm_decision( int $order_id, string $number, object $order ): string {
        $status = is_string( $order->status ?? null ) ? $order->status : '';
        if ( ! in_array( $status, self::CONFIRM_PAYABLE_STATUSES, true ) ) {
            return 'order_not_payable';
        }

        $detail = json_decode( (string) ( $order->payment_detail ?? '' ), true );
        $detail = is_array( $detail ) ? $detail : [];
        $class  = self::classify( $order_id, $number, $detail, $order, (string) ( $order->order_number ?? '' ) );
        if ( self::CLASS_STALE === $class ) {
            return 'stale_attempt';
        }
        if ( self::CLASS_CURRENT === $class ) {
            $frozen = self::frozen_amount( $detail );
            if ( null === $frozen || self::charge_amount( $order->total ?? null ) !== $frozen ) {
                return 'amount_changed';
            }

            return self::CONFIRM_PAYABLE;
        }
        if ( self::CLASS_LEGACY_CURRENT === $class ) {
            return self::CONFIRM_PAYABLE;
        }

        return 'unknown_attempt';
    }

    /** 目前嘗試凍結的金額（新格式；沒有時回 null）。 */
    public static function frozen_amount( array $detail ): ?int {
        $value = $detail[ self::AMOUNT_KEY ] ?? null;

        return self::positive_whole( $value );
    }

    /**
     * 整數元金額；不是正整數元時回 null。
     */
    public static function whole_amount( mixed $value ): ?int {
        if ( is_int( $value ) ) {
            return $value > 0 ? $value : null;
        }
        if ( is_float( $value ) ) {
            return is_finite( $value ) && $value > 0 && floor( $value ) === $value && $value <= PHP_INT_MAX ? (int) $value : null;
        }
        if ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]{1,15}(?:\.0+)?$/D', $value ) ) {
            return null;
        }
        $amount = (int) $value;

        return $amount > 0 ? $amount : null;
    }

    // =========================================================================
    // 小數金額（台灣金流不送小數：照商店進位設定取整後送出，不擋單）
    //   - 送出、綁號、扣款前確認、退款金額：同一個進位函式 charge_amount()；
    //   - 付款成功通知與查單的實收：取整比對規則 amount_matches_book()（相鄰整數元算相符），
    //     實收照原值交 Core，收不收由 Core 決定（Core 3.0.2.x 會拒收小數訂單的整數實收，外掛記遲到帳本）。
    // =========================================================================

    /**
     * 訂單金額換成分（先四捨五入到分，避開浮點誤差）；讀不出正數金額時回 null。字串只收純數字與小數點。
     */
    public static function book_cents( mixed $total ): ?int {
        if ( is_int( $total ) || is_float( $total ) ) {
            $value = (float) $total;
        } elseif ( is_string( $total ) && 1 === preg_match( '/^[0-9]{1,13}(?:\.[0-9]+)?$/D', $total ) ) {
            $value = (float) $total;
        } else {
            return null;
        }
        if ( ! is_finite( $value ) || $value <= 0 || $value >= 1.0e13 ) {
            return null;
        }
        $cents = (int) round( $value * 100 );

        return $cents > 0 ? $cents : null;
    }

    /** 訂單金額到分有沒有小數；讀不出金額時回 false。 */
    public static function book_has_fraction( mixed $total ): bool {
        if ( null !== self::whole_amount( $total ) ) {
            return false;
        }
        $cents = self::book_cents( $total );

        return null !== $cents && 0 !== $cents % 100;
    }

    /**
     * 取整比對規則：街口實收（整數元）跟訂單金額相符＝實收是訂單金額相鄰的整數元。
     *
     * 訂單金額是整數元時只有它本身；有小數時是無條件捨去或無條件進位的那一個。不看現在的進位設定：
     * 送出後店家改了設定，已經送出、顧客也付了的金額仍算相符（晚到的成功照流程）。
     */
    public static function amount_matches_book( ?int $paid, mixed $total ): bool {
        if ( null === $paid || $paid <= 0 ) {
            return false;
        }
        $whole = self::whole_amount( $total );
        if ( null !== $whole ) {
            return $paid === $whole;
        }
        $cents = self::book_cents( $total );
        if ( null === $cents ) {
            return false;
        }
        $floor = intdiv( $cents, 100 );
        $ceil  = 0 === $cents % 100 ? $floor : $floor + 1;

        return $paid === $floor || $paid === $ceil;
    }

    /**
     * 照商店進位設定把金額取整成整數元：Core YSPriceHelper::round()（照 Core PAYUNi 的寫法）；
     * 讀不到進位設定（舊 Core 沒有 YSPriceHelper）時照核心預設無條件捨去。先四捨五入到分，避開浮點誤差。
     * 零、負數、非有限值回 0。charge_amount() 與退款的已退金額都用它。
     */
    public static function round_whole( float $value ): int {
        if ( ! is_finite( $value ) || $value <= 0 || $value >= 1.0e13 ) {
            return 0;
        }
        $cents = (int) round( $value * 100 );

        return method_exists( YSPriceHelper::class, 'round' )
            ? (int) YSPriceHelper::round( $cents / 100 )
            : intdiv( $cents, 100 );
    }

    /**
     * 同一個進位函式：送出金額、綁號 CAS 內的比對、扣款前確認、退款金額都用它。
     * 整數金額照原值；有小數時照商店進位設定取整（round_whole()）。
     * 取整結果不是金額相鄰的正整數元（例如 0.5 元無條件捨去成 0）或讀不出金額時回 null，呼叫端不得送出。
     */
    public static function charge_amount( mixed $total ): ?int {
        $whole = self::whole_amount( $total );
        if ( null !== $whole ) {
            return $whole;
        }
        $cents = self::book_cents( $total );
        if ( null === $cents ) {
            return null;
        }
        $amount = self::round_whole( $cents / 100 );

        return self::amount_matches_book( $amount, $total ) ? $amount : null;
    }

    /**
     * 目前的商店進位設定（小數訂單送出時記進付款明細當依據）。
     * 沒有 YSPriceHelper 回 ROUNDING_CORE_DEFAULT；有取整但讀不出設定名稱時回空字串（不記，免得寫猜的）。
     */
    public static function rounding_mode(): string {
        if ( ! method_exists( YSPriceHelper::class, 'round' ) ) {
            return self::ROUNDING_CORE_DEFAULT;
        }
        if ( ! method_exists( YSPriceHelper::class, 'get_rounding_mode' ) ) {
            return '';
        }
        $mode = YSPriceHelper::get_rounding_mode();

        return in_array( $mode, [ 'floor', 'ceil', 'round' ], true ) ? $mode : '';
    }

    /**
     * 退款用的街口實收（整數元）；外掛判不出時回 null（不另設上限，由 Core 核）。
     *
     *   - 整數金額訂單：就是訂單金額（Core 入帳時核過實收等於訂單金額）。
     *   - 小數金額訂單：Core 記下的 paid_amount（外掛入帳時照原值交給 Core 的街口實收）是訂單金額相鄰的整數元就用它；
     *     沒有可用的 paid_amount 時，付款號碼是目前號碼（或沒有付款號碼）才用送出時凍結的金額。
     *
     * @param array<string,mixed> $detail
     */
    public static function paid_amount( array $detail, mixed $total ): ?int {
        $whole = self::whole_amount( $total );
        if ( null !== $whole ) {
            return $whole;
        }
        $recorded = self::whole_amount( $detail['paid_amount'] ?? null );
        if ( null !== $recorded && self::amount_matches_book( $recorded, $total ) ) {
            return $recorded;
        }
        $paid_number = $detail[ self::PAID_NUMBER_KEY ] ?? null;
        if ( null !== $paid_number && $paid_number !== ( $detail[ self::NUMBER_KEY ] ?? null ) ) {
            return null;
        }

        return self::frozen_amount( $detail );
    }

    // =========================================================================
    // 發號綁定
    // =========================================================================

    /**
     * 在送出 Entry 之前，用 Core CAS 把這次嘗試的號碼、金額與閘道欄位一起寫進最新的付款明細。
     *
     * 寫不進去（訂單不是待付款、閘道不符、金額已變、嘗試已換、Core 派送已不是自己的）就回失敗，
     * 呼叫端不得送出 Entry。
     *
     * @param list<string>          $stale_keys    換新嘗試時要清掉的上一輪街口鍵
     * @param array<string,string>  $bind_columns  同一句 UPDATE 要寫的閘道欄位
     * @return array{ok:bool, number:string, decision:string, outcome:string}
     */
    public static function bind(
        int $order_id,
        string $operation_key,
        int $amount,
        string $payment_type,
        string $test_mode,
        array $stale_keys,
        array $bind_columns
    ): array {
        $legacy_number = self::platform_order_id( $order_id, $operation_key );
        if ( '' === $legacy_number || $amount <= 0 ) {
            return [ 'ok' => false, 'number' => '', 'decision' => 'no_attempt_identity', 'outcome' => '' ];
        }
        $number_api = is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] );

        $result = YSPaymentDetailStore::mutate(
            $order_id,
            static function ( array $detail, int $round, &$decision, ?object $row = null ) use (
                $order_id,
                $operation_key,
                $legacy_number,
                $amount,
                $payment_type,
                $test_mode,
                $stale_keys,
                $number_api
            ): ?array {
                unset( $round );
                if ( ! self::row_gateway_can_bind( $row ) ) {
                    $decision = 'gateway_mismatch';
                    return null;
                }
                // 金額必須是最新訂單金額照進位設定取整的那個整數元（整數金額就是它本身）。
                if ( ! is_object( $row ) || self::charge_amount( $row->total ?? null ) !== $amount ) {
                    $decision = 'amount_mismatch';
                    return null;
                }

                $attempt = YSPaymentAttempt::current( $detail );
                if ( ! self::attempt_is_jkopay( $attempt )
                    || ! hash_equals( YSPaymentDispatch::operation_key( $order_id, $attempt ), $operation_key ) ) {
                    $decision = YSPaymentDetailStore::STALE;
                    return null;
                }
                $attempt_id = $attempt['id'] ?? null;
                if ( ! is_string( $attempt_id ) ) {
                    $decision = 'attempt_identity_conflict';
                    return null;
                }

                $number           = $legacy_number;
                $root             = is_string( $detail[ self::NUMBER_KEY ] ?? null ) ? $detail[ self::NUMBER_KEY ] : '';
                $stored_operation = $detail[ self::OPERATION_KEY ] ?? null;
                $same_attempt     = '' !== $root && is_string( $stored_operation ) && hash_equals( $stored_operation, $operation_key );
                $fallback         = '';
                if ( $same_attempt ) {
                    $number = $root;
                } elseif ( '' === $attempt_id && $number_api ) {
                    $order_number = is_string( $row->order_number ?? null ) ? $row->order_number : '';
                    $issued_detail = $detail;
                    $candidate = YSPaymentMerchantTradeNo::for_issue( $issued_detail, $order_number, self::PROVIDER, $operation_key, 50, '-', '_-' );
                    if ( 1 === preg_match( '/\A[A-Za-z0-9_-]{1,50}\z/D', $candidate ) && ! self::is_modern( $candidate ) && ! hash_equals( $root, $candidate )
                        && ! self::number_is_known_old( $candidate, $detail ) ) {
                        $number = $candidate;
                        $detail = $issued_detail;
                    } else {
                        if ( '' === $candidate ) {
                            $detail = $issued_detail;
                        }
                        $fallback = '' === $candidate || self::is_modern( $candidate ) ? 'format' : 'used';
                    }
                }
                if ( '' !== $attempt_id && ! hash_equals( $attempt_id, $number ) ) {
                    $decision = 'attempt_identity_conflict';
                    return null;
                }
                if ( array_key_exists( 'mer_trade_no', $detail )
                    && ( ! is_string( $detail['mer_trade_no'] ) || ! hash_equals( $detail['mer_trade_no'], $number ) ) ) {
                    $decision = 'merchant_trade_no_conflict';
                    return null;
                }
                if ( $number_api && ! YSPaymentMerchantTradeNo::remember( $detail, self::PROVIDER, $operation_key, $number ) ) {
                    $decision = 'merchant_trade_no_conflict';
                    return null;
                }

                $issued = self::issued_numbers( $detail );
                if ( null === $issued ) {
                    $decision = 'issued_numbers_malformed';
                    return null;
                }

                if ( '' !== $root && hash_equals( $root, $number ) ) {
                    // 同一次嘗試再次進入：號碼與金額已凍結，不得改額。
                    if ( ! self::amount_equals( $detail[ self::AMOUNT_KEY ] ?? null, $amount )
                        || ! is_string( $detail[ self::OPERATION_KEY ] ?? null )
                        || ! hash_equals( $detail[ self::OPERATION_KEY ], $operation_key ) ) {
                        $decision = 'frozen_attempt_mismatch';
                        return null;
                    }
                } else {
                    // 新嘗試第一次綁定：上一輪留在根層的號碼（Core 沒歸檔時）記進發號清單，
                    // 上一輪的回呼標記與付款網址不屬於這一次，清掉。
                    if ( '' !== $root && ! in_array( $root, $issued, true ) ) {
                        $issued[] = $root;
                    }
                    foreach ( $stale_keys as $key ) {
                        if ( is_string( $key ) ) {
                            unset( $detail[ $key ] );
                        }
                    }
                }
                if ( ! in_array( $number, $issued, true ) ) {
                    $issued[] = $number;
                }
                if ( count( $issued ) > self::ISSUED_MAX_ENTRIES ) {
                    $decision = 'issued_numbers_full';
                    return null;
                }

                $detail[ self::ISSUED_KEY ]       = $issued;
                $attempt['id']                    = $number;
                $detail[ YSPaymentAttempt::KEY ]  = $attempt;
                $detail[ self::NUMBER_KEY ]       = $number;
                $detail['mer_trade_no']           = $number;
                $detail[ self::OPERATION_KEY ]    = $operation_key;
                $detail[ self::AMOUNT_KEY ]       = $amount;
                $detail['ys_jkopay_payment_type'] = $payment_type;
                $detail['ys_jkopay_test_mode']    = $test_mode;
                // 訂單金額有小數：記下這次送出用的進位設定（比對依據）；整數金額不記，上一輪留下的也拿掉。
                $rounding = self::book_has_fraction( $row->total ?? null ) ? self::rounding_mode() : '';
                if ( '' !== $rounding ) {
                    $detail[ self::ROUNDING_KEY ] = $rounding;
                } else {
                    unset( $detail[ self::ROUNDING_KEY ] );
                }
                $decision = '' === $fallback ? 'bound' : 'bound_fallback_' . $fallback;

                return $detail;
            },
            YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
            true,
            $bind_columns,
            'pending',
            $number_api ? [ 'total', 'order_number' ] : [ 'total' ]
        );

        $persisted = $result->get_detail();
        $number = is_array( $persisted ) && is_string( $persisted[ self::NUMBER_KEY ] ?? null )
            ? $persisted[ self::NUMBER_KEY ]
            : '';
        $ok = $result->is_persisted() && '' !== $number;
        if ( $ok && $number_api && ! YSPaymentMerchantTradeNo::index_issued_reference( $order_id, self::PROVIDER, $number ) ) {
            return [ 'ok' => false, 'number' => '', 'decision' => 'reference_index_failed', 'outcome' => $result->get_outcome() ];
        }
        if ( $ok && 'bound_fallback_format' === $result->get_decision() && is_callable( [ YSPaymentMerchantTradeNo::class, 'record_fallback' ] ) ) {
            YSPaymentMerchantTradeNo::record_fallback( $order_id, self::PROVIDER );
        }
        if ( $ok && 'bound_fallback_used' === $result->get_decision() && is_callable( [ YSOrderAdmin::class, 'log_order_event_once' ] ) ) {
            try {
                $recorded = YSOrderAdmin::log_order_event_once( $order_id, 'payment_reference_fallback', self::PROVIDER . ':' . hash( 'sha256', $operation_key ), [
                    'actor'   => 'system',
                    'message' => '這個編號曾用於同一張訂單的另一筆街口付款，這次改用街口原有的編號格式。',
                ] );
                if ( ! $recorded ) {
                    YSLogger::warning( 'jkopay', '街口編號回退未能寫入訂單歷程。', [ 'order_id' => $order_id ] );
                }
            } catch ( \Throwable $error ) {
                YSLogger::warning( 'jkopay', '街口編號回退未能寫入訂單歷程。', [ 'order_id' => $order_id ] );
            }
        }
        return [
            'ok'       => $ok,
            'number'   => $number,
            'decision' => is_scalar( $result->get_decision() ) ? (string) $result->get_decision() : '',
            'outcome'  => $result->get_outcome(),
        ];
    }

    /**
     * Entry 成功後補記付款網址（只給顧客顯示用，不是歸屬依據）。
     *
     * 只在最新一列仍是同一次嘗試、仍待付款時寫；回呼若已先到（訂單已不是待付款），
     * 什麼都不覆寫。
     */
    public static function record_issued( int $order_id, string $number, int $amount, string $payment_url, string $qrcode_url ): bool {
        $guard  = self::guard_for( $order_id, $number, self::CLASS_CURRENT, $amount );
        $result = YSPaymentDetailStore::mutate(
            $order_id,
            static function ( array $detail, int $round, &$decision, ?object $row = null ) use ( $guard, $payment_url, $qrcode_url ): ?array {
                unset( $round );
                if ( ! $guard( $detail, $row ) ) {
                    $decision = YSPaymentDetailStore::STALE;
                    return null;
                }
                $detail['ys_jkopay_payment_url'] = $payment_url;
                $detail['ys_jkopay_qrcode_url']  = $qrcode_url;
                $decision                        = 'issued';

                return $detail;
            },
            YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
            true,
            [],
            'pending',
            [ 'gateway_id', 'payment_method' ]
        );

        return $result->is_persisted();
    }

    // =========================================================================
    // 遲到／異常付款帳本
    // =========================================================================

    /**
     * 把不能自動入帳的街口回呼記進帳本（舊嘗試付款、目前嘗試但金額或欄位不符）。
     *
     * 不轉狀態、不碰目前嘗試的任何鍵與 gateway_trade_no 欄。同一份內容重送不重複記。
     *
     * @param array{trade_no:string,status:int,final_price:string,currency:string} $facts
     * @return array{state:string, key:string, entry:array<string,mixed>}
     */
    public static function record_late( int $order_id, string $number, array $facts, string $class, string $reason ): array {
        $key   = hash( 'sha256', $number . '|' . $facts['trade_no'] . '|' . $facts['status'] . '|' . $facts['final_price'] );
        $entry = [
            'platform_order_id' => $number,
            'trade_no'          => $facts['trade_no'],
            'status'            => $facts['status'],
            'final_price'       => $facts['final_price'],
            'currency'          => $facts['currency'],
            'class'             => $class,
            'reason'            => $reason,
            'recorded_at'       => current_time( 'mysql' ),
        ];

        $result = YSPaymentDetailStore::mutate(
            $order_id,
            static function ( array $detail, int $round, &$decision ) use ( $key, $entry ): ?array {
                unset( $round );
                $ledger = $detail[ self::LATE_KEY ] ?? [];
                if ( ! is_array( $ledger ) || ( [] !== $ledger && array_is_list( $ledger ) ) ) {
                    $decision = 'malformed_ledger';
                    return null;
                }
                if ( isset( $ledger[ $key ] ) ) {
                    $decision = self::LATE_DUPLICATE;
                    return $detail;
                }
                if ( count( $ledger ) >= self::LATE_MAX_ENTRIES ) {
                    $decision = self::LATE_FULL;
                    return null;
                }
                $ledger[ $key ]            = $entry;
                $detail[ self::LATE_KEY ] = $ledger;
                $decision                  = self::LATE_RECORDED;

                return $detail;
            },
            YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
            false
        );

        $decision = is_string( $result->get_decision() ) ? $result->get_decision() : '';
        if ( $result->is_persisted() && in_array( $decision, [ self::LATE_RECORDED, self::LATE_DUPLICATE ], true ) ) {
            $state = $decision;
        } elseif ( self::LATE_FULL === $decision ) {
            $state = self::LATE_FULL;
        } else {
            $state = self::LATE_FAILED;
        }

        return [ 'state' => $state, 'key' => $key, 'entry' => $entry ];
    }

    /**
     * 帳本記好之後：訂單事件（每筆一次）、店家通知（訂單已結束時）、對外 action。
     *
     * 帳本在付款明細裡、後台看不到；訂單事件是店家在訂單上看得到的那一筆紀錄。
     * 回傳訂單事件是否確認在帳上（新寫入或先前已寫入）：寫不進去時呼叫端讓街口重送，
     * 重送時帳本以內容雜湊去重、訂單事件以同一個 key 去重，不會重複。
     * 核心沒有去重寫入（舊版）時無從確認，第一次記帳寫一般事件、視為已寫入。
     * 店家通知與對外 action 是附帶的；失敗只留 log。
     *
     * @param array{state:string, key:string, entry:array<string,mixed>} $record
     */
    public static function announce_late( int $order_id, array $record, string $order_status ): bool {
        $entry = $record['entry'];
        $data  = [
            'platform_order_id' => (string) $entry['platform_order_id'],
            'trade_no'          => (string) $entry['trade_no'],
            'status'            => (int) $entry['status'],
            'final_price'       => (string) $entry['final_price'],
            'class'             => (string) $entry['class'],
            'reason'            => (string) $entry['reason'],
            'message'           => self::late_message( (string) $entry['reason'] ),
        ];

        $event_recorded = true;
        try {
            if ( class_exists( YSOrderAdmin::class ) && method_exists( YSOrderAdmin::class, 'log_order_event_once' ) ) {
                $event_recorded = true === YSOrderAdmin::log_order_event_once( $order_id, self::LATE_EVENT, 'jkopay_late|' . $record['key'], $data );
            } elseif ( self::LATE_RECORDED === $record['state'] && class_exists( YSOrderAdmin::class ) ) {
                YSOrderAdmin::log_order_event( $order_id, self::LATE_EVENT, $data );
            }
        } catch ( \Throwable $error ) {
            $event_recorded = false;
            YSLogger::error( 'jkopay_webhook', '遲到付款訂單事件寫入失敗', [
                'order_id' => $order_id,
                'error'    => $error->getMessage(),
            ] );
        }

        if ( 0 === (int) $entry['status']
            && class_exists( YSPaymentSettlementPolicy::class )
            && in_array( $order_status, YSPaymentSettlementPolicy::CLOSED_UNPAID_STATUSES, true )
            && method_exists( YSPaymentSettlementPolicy::class, 'notify_paid_after_close' ) ) {
            try {
                YSPaymentSettlementPolicy::notify_paid_after_close( $order_id, 'payment', (string) $entry['trade_no'], [
                    'trade_no'        => (string) $entry['trade_no'],
                    'mer_trade_no'    => (string) $entry['platform_order_id'],
                    'paid_amount'     => (string) $entry['final_price'],
                    'paid_amount_raw' => (string) $entry['final_price'],
                    'payment_label'   => '街口支付',
                ] );
            } catch ( \Throwable $error ) {
                YSLogger::error( 'jkopay_webhook', '遲到付款店家通知失敗', [
                    'order_id' => $order_id,
                    'error'    => $error->getMessage(),
                ] );
            }
        }

        /**
         * 街口遲到／異常付款已記帳（沒有入帳）。
         *
         * @param int    $order_id
         * @param array  $entry    帳本內容（號碼、街口交易序號、狀態、金額、分類、原因）
         * @param string $state    recorded｜duplicate｜full｜failed
         */
        do_action( 'ys_jkopay_late_payment_recorded', $order_id, $entry, $record['state'] );

        return $event_recorded;
    }

    /**
     * 遲到付款訂單事件的說明：照帳本原因寫，店家看得懂為什麼沒有自動入帳。
     */
    private static function late_message( string $reason ): string {
        $why = match ( $reason ) {
            'amount_mismatch', 'invalid_final_price' => '付款金額與訂單不符',
            'currency_mismatch'                      => '付款幣別不是新台幣',
            'invalid_trade_no'                       => '通知缺少或帶了無法辨識的街口交易序號',
            'lifecycle_rejected'                     => '訂單目前的狀態不能入帳（例如已結束或金額已變更）',
            'rounded_amount_rejected'                => '訂單金額有小數，街口收的是照商店進位設定取整的整數元，目前的 YS CART 核心版本不接受和訂單金額不同的實收',
            'stale_in_cas', 'attempt_unattributable' => '入帳當下訂單的付款嘗試已變更，無法確認這筆屬於哪一次付款',
            'paid_elsewhere'                         => '這張訂單先前已由其他付款或另一筆街口交易收款，這筆可能是重複付款',
            default                                  => '',
        };

        return '' === $why
            ? '收到街口付款成功通知，但系統沒有自動入帳；請到街口後台核對並人工處理。'
            : '收到街口付款成功通知，但' . $why . '，系統沒有自動入帳；請到街口後台核對並人工處理。';
    }

    // =========================================================================
    // 重付歸檔
    // =========================================================================

    /**
     * `ys_ec_repay_attempt_history_keys`：上一次是街口時，把街口嘗試鍵交給 Core 歸檔。
     *
     * @param mixed $keys
     * @param mixed $previous_gateway_id
     * @return list<string>
     */
    public static function contribute_history_keys( $keys, $previous_gateway_id = '' ): array {
        $base = is_array( $keys ) && array_is_list( $keys ) ? $keys : [];
        if ( self::GATEWAY_ID !== $previous_gateway_id ) {
            return $base;
        }

        $out = [];
        foreach ( array_merge( $base, self::HISTORY_KEYS ) as $key ) {
            if ( is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $key ) ) {
                $out[ $key ] = true;
            }
        }

        return array_keys( $out );
    }

    // =========================================================================
    // 內部
    // =========================================================================

    /** 根層與嘗試紀錄必須同號，並屬於目前的操作。 */
    private static function is_current_binding( int $order_id, string $number, array $detail, ?object $row ): bool {
        $attempt = YSPaymentAttempt::current( $detail );
        if ( ! hash_equals( self::attempt_number( $order_id, $attempt ), $number )
            || ! is_string( $detail[ self::NUMBER_KEY ] ?? null ) || ! hash_equals( $detail[ self::NUMBER_KEY ], $number )
            || ! is_string( $detail['mer_trade_no'] ?? null ) || ! hash_equals( $detail['mer_trade_no'], $number )
            || ! self::row_gateway_is_jkopay( $row, false ) ) {
            return false;
        }
        $operation = YSPaymentDispatch::operation_key( $order_id, $attempt );
        $stored_operation = $detail[ self::OPERATION_KEY ] ?? null;
        if ( self::is_modern( $number ) ) {
            if ( self::parse_order_id( $number ) !== $order_id ) {
                return false;
            }
            return is_string( $stored_operation )
                ? '' !== $operation && hash_equals( $operation, $stored_operation )
                : hash_equals( self::platform_order_id( $order_id, $operation ), $number );
        }
        $issued = self::issued_numbers( $detail );
        return '' !== $operation && is_string( $stored_operation ) && hash_equals( $operation, $stored_operation )
            && null !== $issued && in_array( $number, $issued, true );
    }

    /** 舊嘗試的實際號碼存在歷史、發號清單或遲到帳本。 */
    private static function number_is_known_old( string $number, array $detail ): bool {
        $history = $detail[ YSPaymentAttempt::HISTORY_KEY ] ?? null;
        if ( is_array( $history ) && array_is_list( $history ) ) {
            foreach ( $history as $entry ) {
                if ( ! is_array( $entry ) ) {
                    continue;
                }
                $fields = is_array( $entry['fields'] ?? null ) ? $entry['fields'] : [];
                if ( is_string( $fields[ self::NUMBER_KEY ] ?? null ) && hash_equals( $fields[ self::NUMBER_KEY ], $number ) ) {
                    return true;
                }
                $old_attempt = is_array( $entry['attempt'] ?? null ) ? $entry['attempt'] : [];
                if ( self::attempt_is_jkopay( $old_attempt ) ) {
                    foreach ( [ $fields['mer_trade_no'] ?? null, $old_attempt['id'] ?? null ] as $stored ) {
                        if ( is_string( $stored ) && hash_equals( $stored, $number ) ) {
                            return true;
                        }
                    }
                }
            }
        }

        $issued = self::issued_numbers( $detail );
        if ( null !== $issued && in_array( $number, $issued, true ) ) {
            return true;
        }

        $ledger = $detail[ self::LATE_KEY ] ?? null;
        if ( is_array( $ledger ) ) {
            foreach ( $ledger as $entry ) {
                if ( is_array( $entry ) && is_string( $entry['platform_order_id'] ?? null )
                    && hash_equals( $entry['platform_order_id'], $number ) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 發號清單；沒有時回空陣列，格式不對時回 null（呼叫端不得寫入）。
     *
     * @param array<string,mixed> $detail
     * @return list<string>|null
     */
    private static function issued_numbers( array $detail ): ?array {
        if ( ! array_key_exists( self::ISSUED_KEY, $detail ) ) {
            return [];
        }
        $list = $detail[ self::ISSUED_KEY ];
        if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
            return null;
        }
        foreach ( $list as $value ) {
            if ( ! is_string( $value ) || '' === $value ) {
                return null;
            }
        }

        return $list;
    }

    /** @param array<string,mixed> $attempt */
    private static function attempt_is_jkopay( array $attempt ): bool {
        return self::PROVIDER === ( $attempt['provider'] ?? null )
            && self::GATEWAY_ID === ( $attempt['gateway_id'] ?? null )
            && is_int( $attempt['generation'] ?? null ) && $attempt['generation'] > 0
            && is_string( $attempt['nonce'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $attempt['nonce'] );
    }

    /**
     * 最新訂單列的閘道是街口。新格式要求兩欄都是街口（綁定時同一句寫入）；
     * 舊格式容許 gateway_id 欄還沒寫（首購只寫 payment_method）。
     */
    private static function row_gateway_is_jkopay( ?object $row, bool $legacy ): bool {
        if ( ! is_object( $row ) || ! property_exists( $row, 'gateway_id' ) || ! property_exists( $row, 'payment_method' ) ) {
            return false;
        }
        if ( self::GATEWAY_ID === $row->gateway_id && self::GATEWAY_ID === $row->payment_method ) {
            return true;
        }

        return $legacy
            && ( null === $row->gateway_id || '' === $row->gateway_id )
            && self::GATEWAY_ID === $row->payment_method;
    }

    /** 首購只寫了 payment_method、gateway_id 還空著，或兩欄都已是街口，才可以綁定。 */
    private static function row_gateway_can_bind( ?object $row ): bool {
        return is_object( $row )
            && property_exists( $row, 'gateway_id' )
            && property_exists( $row, 'payment_method' )
            && self::GATEWAY_ID === $row->payment_method
            && ( null === $row->gateway_id || '' === $row->gateway_id || self::GATEWAY_ID === $row->gateway_id );
    }

    private static function amount_equals( mixed $stored, int $expected ): bool {
        return $expected > 0 && self::positive_whole( $stored ) === $expected;
    }

    private static function positive_whole( mixed $value ): ?int {
        if ( is_int( $value ) ) {
            return $value > 0 ? $value : null;
        }
        if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,14}$/D', $value ) ) {
            return (int) $value;
        }

        return null;
    }
}
