<?php
/**
 * 街口支付 Webhook 處理器
 *
 * 提供給 YSJkopayCallbackController 呼叫，負責：
 *   - 歸屬：回呼號碼屬於這張訂單的哪一次付款嘗試（YSJkopayPaymentAttempt::classify）
 *   - 狀態映射（官方 OrderStatusCode：0 交易成功、100 付款失敗、101 訂單尚未付款、102 訂單編號不存在）
 *   - 付款成功先記成功觀測（YSJkopayPaymentObservation），再交 Core；觀測紀錄不代表已入帳
 *   - 已驗章的成功款交 Core 入帳：目前嘗試的款，以及這張訂單先前嘗試的款（顧客換了付款嘗試、只有舊的街口款付了，仍算已付款）
 *   - 訂單已由別的付款或別筆交易付清（重複付款）：兩筆訂單備註＋店家信（YSJkopayDuplicatePayment），不自動退款
 *   - 交易號、金額或幣別不符、Core 拒絕入帳：不入帳，記遲到付款帳本＋訂單事件＋log，給店家處理
 *   - 訂單金額有小數：實收要是訂單金額相鄰的整數元（取整比對規則），照原值交 Core；Core 拒收（3.0.2.x 不接受
 *     和訂單金額不同的實收）時記遲到付款帳本（原因 rounded_amount_rejected）＋訂單事件＋CRITICAL
 *   - 號碼不屬於這張訂單的任何付款嘗試：不入帳，寫訂單事件（jkopay_paid_not_settled）＋CRITICAL
 *   - 透過 YSPaymentLifecycleService 統一推進訂單狀態（每個呼叫都帶付款嘗試守衛）
 *   - 觸發 `ys_jkopay_payment_status_changed` 動作 hook（只在 Core 回 applied、狀態確實推進時）
 *
 * 順序：先在最新明細上核對付款嘗試與金額，再寫。回呼自己的標記（交易序號、最後狀態、入帳交易號）
 * 由 Lifecycle 在狀態轉換的同一條 CAS 內以 detail_patch 寫入，gateway_trade_no 欄也在同一句；
 * 守衛在 CAS 讀到的最新一列上重驗。歸屬只看付款嘗試身分，不用任何時間鎖或 transient。
 *
 * 回覆規則：retryable 只有在「已入帳或冪等」「帳本或訂單紀錄已寫入」「Core 明確說不可重試」
 * 時才是 false；例外、Core 結果格式不對、落盤失敗都回 retryable=true，由 controller 回非 200。
 * 付款成功通知更嚴：只有「已入帳或冪等」「帳本或訂單紀錄已寫入」才回 false；Core 回 lost、
 * 不認得的結果都回 true，Core 回 stale 而重讀判不出是舊嘗試時記帳（attempt_unattributable）。
 * 重新讀單讀不到（進入時的重讀、Core 回 stale 之後的重讀）一律回 true：讀取失敗不能當成
 * 「訂單不存在」或「歸屬不明」回 200。
 * 付款成功通知寫不進訂單或帳本（Core 回 error、lost、入帳途中丟例外、帳本寫入失敗）時，
 * 除了回 retryable=true，另記一筆 CRITICAL log（error 等級、「CRITICAL: 」開頭，見 log_unrecorded()）。
 *
 * @package YangSheep\YSCartJkopay\Gateway\Jkopay
 * @since   2.38.0
 */

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
use YangSheep\Ecommerce\Utils\YSLogger;

class YSJkopayWebhookHandler {

    /** Meta key — 儲存街口端的交易序號 */
    public const META_TRADE_NO = '_ys_jkopay_trade_no';

    /** Meta key — 最近處理過的街口狀態，僅供資訊；不是成功入帳或去重依據 */
    public const META_LAST_STATUS = '_ys_jkopay_last_status';

    /**
     * Meta key — Core 收下街口成功款時，同一句 CAS 記下的街口交易號（見 detail_patch()）。
     * 用來分辨同一筆交易的重送與另一筆付款（見 YSJkopayPaymentObservation::settled_trades()）；
     * 交易號欄位只能寫一次，待付款單殘留舊交易號時欄位不會換成入帳的這筆。查單入帳改記在查單入帳備註。
     */
    public const META_PAID_TRADE_NO = '_ys_jkopay_paid_trade_no';

    /**
     * 付款明細鍵 — 街口交易時間（參考既有 Woo 街口外掛的做法存 trans_time）。
     *
     * 官方 result_url 規格：trans_time 是 UTC+8、`yyyy-MM-dd HH:mm:ss`。驗過格式與日期後存成帶 +08:00 的
     * ISO 8601（例：2026-12-02T12:00:00+08:00），不換算時區；格式不對就不存（同時拿掉上一則通知留下的值）。
     */
    public const META_TRANS_TIME = 'ys_jkopay_trans_time';

    /**
     * 街口狀態碼對應描述
     *
     * 依官方 OrderStatusCode（docs/jkos-open-doc/markdown/012-466-代碼意義 API Response Code.md）：
     *   - 0   = success    交易成功
     *   - 100 = failed     付款失敗
     *   - 101 = pending    訂單尚未付款
     *   - 102 = not_found  訂單編號不存在（只記錄，不轉狀態）
     */
    private const STATUS_LABELS = [
        0   => 'success（交易成功）',
        100 => 'failed（付款失敗）',
        101 => 'pending（訂單尚未付款）',
        102 => 'not_found（訂單編號不存在）',
    ];

    /**
     * 整數狀態碼 → 內部 action 名稱（給 switch 用）
     *
     * @since 2.38.1
     */
    public const STATUS_MAP = [
        0   => 'success',
        100 => 'failed',
        101 => 'pending',
        102 => 'not_found',
    ];

    /** 號碼不屬於這張訂單任何付款嘗試的已驗章成功款：寫的訂單事件。 */
    public const EVENT_PAID_NOT_SETTLED = 'jkopay_paid_not_settled';

    /**
     * 對外暴露的 status mapper（測試用）；只認官方四個碼（整數或完全相同的字串）。
     *
     * @since 2.38.1
     */
    public static function map_status( mixed $code ): string {
        $status = YSJkopayStatus::parse( $code );
        return null === $status ? 'unknown' : self::STATUS_MAP[ $status ];
    }

    /**
     * 主要入口 — 由 REST controller 呼叫
     *
     * @param int   $order_id YS 訂單 ID
     * @param array $payload  webhook payload：platform_order_id / tradeNo / status / transaction
     * @return array { success: bool, action: string, mapped?: string, retryable: bool, message: string }
     */
    public static function handle( int $order_id, array $payload ): array {
        $raw_trade = $payload['tradeNo'] ?? $payload['trade_no'] ?? '';
        $trade_no  = is_scalar( $raw_trade ) ? trim( (string) $raw_trade ) : '';
        $status    = YSJkopayStatus::parse( $payload['status'] ?? null );
        $number    = is_string( $payload['platform_order_id'] ?? null ) ? $payload['platform_order_id'] : '';

        if ( method_exists( YSOrder::class, 'forget' ) ) {
            YSOrder::forget( $order_id );
        }
        $order = YSOrder::find( $order_id );
        if ( ! $order ) {
            // controller 剛剛才讀到這張單，這裡讀不到＝讀取失敗（或期間被刪），讓街口重送；
            // 重送時 controller 會重新判斷。補上有界的號碼、交易序號、狀態、金額（重送用完時這是唯一的痕跡）。
            $transaction = is_array( $payload['transaction'] ?? null ) ? $payload['transaction'] : [];
            $raw_price   = $transaction['final_price'] ?? null;
            YSLogger::error( 'jkopay_webhook', '重新讀取訂單失敗，等待街口重送', [
                'order_id'          => $order_id,
                'platform_order_id' => substr( $number, 0, 64 ),
                'trade_no'          => substr( $trade_no, 0, 64 ),
                'status'            => $status,
                'final_price'       => is_scalar( $raw_price ) ? substr( (string) $raw_price, 0, 32 ) : '',
                'stage'             => 'entry_reread',
            ] );
            return [ 'success' => false, 'action' => 'order_reread_failed', 'retryable' => true, 'message' => 'order reread failed' ];
        }

        if ( null === $status ) {
            return [ 'success' => false, 'action' => 'missing_status', 'retryable' => false, 'message' => '缺少或無效的 status 欄位' ];
        }
        if ( '' === $number ) {
            return [ 'success' => false, 'action' => 'missing_platform_order_id', 'retryable' => false, 'message' => '缺少 platform_order_id' ];
        }

        $detail = json_decode( (string) ( $order->payment_detail ?? '' ), true );
        $detail = is_array( $detail ) ? $detail : [];
        $class  = YSJkopayPaymentAttempt::classify( $order_id, $number, $detail, $order, (string) ( $order->order_number ?? '' ) );
        $mapped = self::STATUS_MAP[ $status ];
        $facts  = self::payment_facts( $payload, $trade_no, $status );

        if ( 'success' === $mapped ) {
            return self::handle_success( $order_id, $order, $detail, $number, $class, $facts, $payload );
        }

        if ( YSJkopayPaymentAttempt::CLASS_UNKNOWN === $class ) {
            YSLogger::error( 'jkopay_webhook', '回呼號碼不屬於這張訂單的任何付款嘗試，未寫入', [
                'order_id'          => $order_id,
                'platform_order_id' => substr( $number, 0, 64 ),
                'trade_no'          => substr( $facts['trade_no'], 0, 64 ),
                'status'            => $status,
            ] );
            return [ 'success' => false, 'action' => 'unknown_attempt', 'mapped' => $mapped, 'retryable' => false, 'message' => 'unknown payment attempt' ];
        }

        if ( YSJkopayPaymentAttempt::CLASS_STALE === $class ) {
            // 舊嘗試的非付款通知：不涉及收款，不動訂單，回 200 免得街口一直重送。
            YSLogger::warning( 'jkopay_webhook', '舊付款嘗試的非付款通知，不轉狀態', [
                'order_id'          => $order_id,
                'platform_order_id' => substr( $number, 0, 64 ),
                'status'            => $status,
            ] );
            return [ 'success' => true, 'action' => 'stale_ignored', 'mapped' => $mapped, 'retryable' => false, 'message' => 'stale attempt notification ignored' ];
        }

        if ( ! YSJkopayPaymentObservation::owns_trade( $detail, $order, $facts['trade_no'] ) ) {
            // 目前嘗試已綁了另一筆街口交易：這則非付款通知不屬於它，不涉及收款，不動訂單，回 200 免得街口一直重送。
            YSLogger::warning( 'jkopay_webhook', '非付款成功狀態不屬於這張訂單目前的街口交易，只記錄不處理', [
                'order_id'          => $order_id,
                'status'            => $status,
                'trade_no'          => self::utf8_cut( $facts['trade_no'], 64 ),
                'platform_order_id' => self::utf8_cut( $number, 64 ),
            ] );
            return [ 'success' => true, 'action' => 'status_ignored', 'mapped' => $mapped, 'retryable' => false, 'message' => '狀態不屬於目前的街口交易，未處理' ];
        }

        return self::handle_status( $order_id, $detail, $number, $class, $facts, $status, $mapped, $payload );
    }

    /**
     * 付款成功通知：成功觀測 → 歸屬 → 核對 → 交 Core。
     *
     * @param array<string,mixed> $detail
     * @param array<string,mixed> $facts
     * @param array<string,mixed> $payload
     */
    private static function handle_success( int $order_id, object $order, array $detail, string $number, string $class, array $facts, array $payload ): array {
        // 成功觀測先持久記錄（有交易號才記）；寫不進去就讓街口重送，不能只剩 log。
        $entry_id = '';
        if ( '' !== $facts['trade_no'] ) {
            $observation = YSJkopayPaymentObservation::record_success(
                $order_id,
                $number,
                $facts['trade_no'],
                null !== $facts['amount'] ? (float) $facts['amount'] : null,
                'callback'
            );
            if ( true !== $observation['persisted'] ) {
                self::log_unrecorded( '付款成功觀測寫不進訂單，請街口重送', $order_id, $number, $facts, 'observation_persist_failed' );
                return [ 'success' => false, 'action' => 'persist_failed', 'mapped' => 'success', 'retryable' => true, 'message' => 'success observation not persisted' ];
            }
            $entry_id = (string) $observation['entry_id'];
        }

        if ( YSJkopayPaymentAttempt::CLASS_UNKNOWN === $class ) {
            // 號碼不屬於這張訂單的任何付款嘗試：不入帳。不記進遲到帳本（帳本裡的號碼之後會被認成這張單的舊嘗試），
            // 改寫訂單事件給店家核對。
            return self::record_unsettled( $order, $entry_id, $number, $facts, 'unknown_attempt' );
        }

        // 先核對再寫：交易序號、金額（目前嘗試＝送給街口的凍結金額；舊格式與舊嘗試＝取整比對規則）、幣別。
        $current = YSJkopayPaymentAttempt::CLASS_CURRENT === $class;
        $problem = self::success_problem(
            $facts,
            $current,
            $current ? YSJkopayPaymentAttempt::frozen_amount( $detail ) : null,
            $order->total ?? null
        );
        if ( '' !== $problem ) {
            return self::hold_payment( $order_id, $order, $number, $class, $facts, $problem );
        }

        return self::settle( $order_id, $order, $detail, $number, $class, $facts, $payload, false );
    }

    /**
     * 已核對的付款成功款交 Core 入帳。
     *
     * 目前嘗試（含升級前仍在付款途中的舊格式號碼）帶付款嘗試守衛與凍結金額；這張訂單先前嘗試的款只要求
     * 號碼仍認得是這張單的。兩者都再帶 YSJkopayPaymentObservation::success_guard()：訂單已由別的付款或別筆交易付清時
     * 不併進既有收據，改記重複付款。
     *
     * @param array<string,mixed> $detail
     * @param array<string,mixed> $facts
     * @param array<string,mixed> $payload
     */
    private static function settle( int $order_id, object $order, array $detail, string $number, string $class, array $facts, array $payload, bool $rechecked ): array {
        $stale        = YSJkopayPaymentAttempt::CLASS_STALE === $class;
        $order_number = (string) ( $order->order_number ?? '' );
        $trade        = $facts['trade_no'];
        $status       = (int) $facts['status'];

        if ( $stale ) {
            $attempt_guard = static fn ( array $fresh_detail, ?object $row = null ): bool =>
                YSJkopayPaymentAttempt::CLASS_UNKNOWN !== YSJkopayPaymentAttempt::classify( $order_id, $number, $fresh_detail, $row, $order_number );
        } else {
            $frozen        = YSJkopayPaymentAttempt::CLASS_CURRENT === $class ? YSJkopayPaymentAttempt::frozen_amount( $detail ) : null;
            $attempt_guard = YSJkopayPaymentAttempt::guard_for( $order_id, $number, $class, $frozen );
        }
        $paid_guard = YSJkopayPaymentObservation::success_guard( [ 'trade_no' => $trade ] );
        $guard      = static fn ( array $fresh_detail, ?object $row = null ): bool =>
            $attempt_guard( $fresh_detail, $row ) && $paid_guard( $fresh_detail, $row );

        // 街口實收照原值當 paid_amount 交 Core，不為了過 Core 的金額守衛改值（改值等於假造實收）。
        // 訂單金額有小數時實收跟訂單金額差不到 1 元：Core 3.0.2.x 的守衛（容差 0.01）會拒收，下面記帳給店家；
        // 接受依進位設定取整的實收是 Core 的事（Core 自己記依據）。
        try {
            $result = YSPaymentLifecycleService::mark_paid(
                $order_id,
                // 舊嘗試的款不帶商店單號：不覆寫目前嘗試的綁定。
                self::build_detail_dto( $stale ? '' : $number, $trade, $status, $facts['amount'], $payload ),
                'webhook_jkopay',
                $guard,
                [
                    'detail_patch' => self::detail_patch( $number, $trade, $status, true, $facts['trans_time'] ),
                    'columns'      => self::success_columns( $order, $trade ),
                ]
            );
        } catch ( \Throwable $error ) {
            // 付款成功通知入帳途中丟例外＝錢收了、寫入結果不明，記 CRITICAL 並讓街口重送。
            self::log_unrecorded( '付款狀態推進發生例外，請街口重送', $order_id, $number, $facts, 'lifecycle_exception', [
                'error' => substr( $error->getMessage(), 0, 200 ),
            ] );
            return [ 'success' => false, 'action' => 'lifecycle_exception', 'mapped' => 'success', 'retryable' => true, 'message' => 'lifecycle exception' ];
        }

        // Core 回傳的格式不對（不是陣列、缺 success、success 不是布林）＝說不清，讓街口重送。
        if ( ! self::valid_lifecycle_result( $result ) ) {
            self::log_unrecorded( '核心付款結果格式不對，請街口重送', $order_id, $number, $facts, 'invalid_lifecycle_result', [
                'type' => get_debug_type( $result ),
            ] );
            return [ 'success' => false, 'action' => 'invalid_lifecycle_result', 'mapped' => 'success', 'retryable' => true, 'message' => 'invalid core payment result' ];
        }
        $outcome = is_string( $result['outcome'] ?? null ) ? $result['outcome'] : '';
        $action  = self::lifecycle_action( 'mark_paid', $result );

        if ( true === $result['success'] ) {
            return self::finish( $order_id, $status, $payload, $action, 'success', $trade, YSPaymentLifecycleService::OUTCOME_APPLIED === $outcome );
        }

        // 沒入帳：訂單已由別的付款或別筆交易付清（success_guard 一定擋這種單）＝重複付款，兩筆備註＋店家信。
        $duplicate = self::record_duplicate( $order_id, $number, $facts );
        if ( null !== $duplicate ) {
            return $duplicate;
        }

        if ( YSPaymentLifecycleService::OUTCOME_STALE === $outcome ) {
            // CAS 讀到的最新一列不是這次核對的狀態（期間重付）：重新分類。
            // 下面的 forget 不是多餘的，不要拿掉：Core 3.0.2.1 的續約結算路徑（settle_owned_renewal_payment →
            // YSSubscriptionSettlementTransaction::prepare）用直接 SQL 的快照判 stale、之後沒有 forget，
            // mark_paid 分流用的那次 find() 讀到的重付前舊列會留在快取；少了 forget 會用舊列重新分類。
            if ( method_exists( YSOrder::class, 'forget' ) ) {
                YSOrder::forget( $order_id );
            }
            $fresh = YSOrder::find( $order_id );
            if ( ! $fresh ) {
                // 重讀讀不到＝分不出歸屬，不能記成「歸屬不明」也不能回 200；讓街口重送後重新分類。
                YSLogger::error( 'jkopay_webhook', '重新讀取訂單失敗，等待街口重送', self::money_context( $order_id, $number, $facts, 'stale_reread' ) );
                return [ 'success' => false, 'action' => 'order_reread_failed', 'mapped' => 'success', 'retryable' => true, 'message' => 'order reread failed' ];
            }
            $fresh_detail = json_decode( (string) ( $fresh->payment_detail ?? '' ), true );
            $fresh_detail = is_array( $fresh_detail ) ? $fresh_detail : [];
            $fresh_class  = YSJkopayPaymentAttempt::classify( $order_id, $number, $fresh_detail, $fresh, (string) ( $fresh->order_number ?? '' ) );
            if ( YSJkopayPaymentAttempt::CLASS_STALE === $fresh_class && ! $stale && ! $rechecked ) {
                // 期間換了付款嘗試：這筆變成這張訂單先前嘗試的款，照舊嘗試的規則再交 Core 一次（只重來一次）。
                $problem = self::success_problem( $facts, false, null, $fresh->total ?? null );
                if ( '' !== $problem ) {
                    return self::hold_payment( $order_id, $fresh, $number, $fresh_class, $facts, $problem );
                }
                return self::settle( $order_id, $fresh, $fresh_detail, $number, $fresh_class, $facts, $payload, true );
            }
            // 付款成功通知不得「回 200 又不留紀錄」。歸屬說不清（例如舊 Core 的守衛拿不到訂單列）
            // 也記帳給店家、不入帳；帳本寫不進去時 hold_payment 回 retryable，讓街口重送。
            // 訂單已由別的付款或別筆交易收款、但重複付款紀錄寫不進去（紀錄格式壞了）時，原因照實寫「先前已收款」。
            if ( ! $paid_guard( $fresh_detail, $fresh ) ) {
                $reason = 'paid_elsewhere';
            } else {
                $reason = YSJkopayPaymentAttempt::CLASS_STALE === $fresh_class ? 'stale_in_cas' : 'attempt_unattributable';
            }
            return self::hold_payment( $order_id, $fresh, $number, $class, $facts, $reason );
        }

        if ( false !== ( $result['retryable'] ?? null ) ) {
            // 只有 Core 明確說「不可重試」才可能回 200；retryable 為 true、缺值或不是布林都讓街口重送。
            // 付款成功通知寫不進訂單＝錢收了、沒有紀錄，記 CRITICAL（重送由 Core CAS 保證冪等）。
            self::log_unrecorded( '付款狀態落盤失敗或結果不明，請街口重送', $order_id, $number, $facts, 'persist_failed', [
                'outcome' => substr( $outcome, 0, 64 ),
            ] );
            return [ 'success' => false, 'action' => 'persist_failed', 'mapped' => 'success', 'retryable' => true, 'message' => 'payment state persist failed' ];
        }

        if ( YSPaymentLifecycleService::OUTCOME_REJECTED === $outcome ) {
            // 錢已經收到，但 Core 拒絕入帳（訂單已結束、金額在期間被改）：記帳給店家處理。
            // 訂單金額有小數、Core 回金額不符＝這版 Core 不接受依進位設定取整的實收，原因另外寫，店家才看得懂。
            // 帳本寫不進去時要讓街口重送，所以直接回 hold 的結果（不吞掉 retryable）。
            $reason = YSJkopayPaymentAttempt::book_has_fraction( $order->total ?? null )
                && 'payment amount mismatch' === ( $result['message'] ?? null )
                ? 'rounded_amount_rejected'
                : 'lifecycle_rejected';
            return self::hold_payment( $order_id, $order, $number, $class, $facts, $reason );
        }

        // Core 回 lost 只代表「這一次沒寫進去」（例如訂單狀態期間被逾時排程改掉），不代表錢已入帳；
        // 不認得的結果也一樣說不清。讓街口重送：下一次會落在冪等（已入帳）或拒絕入帳（記帳＋通知店家）。
        self::log_unrecorded( '付款成功通知未入帳也未記帳（Core 這次沒有寫入），請街口重送', $order_id, $number, $facts, $action, [
            'outcome' => substr( $outcome, 0, 64 ),
        ] );
        return [ 'success' => false, 'action' => $action, 'mapped' => 'success', 'retryable' => true, 'message' => 'payment transition not applied, retry' ];
    }

    /**
     * 目前嘗試（含升級前仍在付款途中的舊格式號碼）的非付款狀態：100 付款失敗、101 尚未付款、102 只記錄。
     *
     * @param array<string,mixed> $detail
     * @param array<string,mixed> $facts
     * @param array<string,mixed> $payload
     */
    private static function handle_status(
        int $order_id,
        array $detail,
        string $number,
        string $class,
        array $facts,
        int $status,
        string $mapped,
        array $payload
    ): array {
        $frozen        = YSJkopayPaymentAttempt::CLASS_CURRENT === $class
            ? YSJkopayPaymentAttempt::frozen_amount( $detail )
            : null;
        $attempt_guard = YSJkopayPaymentAttempt::guard_for( $order_id, $number, $class, $frozen );
        $trade         = $facts['trade_no'];
        // 付款嘗試守衛之外，再核最新一列仍沒有綁別筆街口交易（進場時核過，CAS 內再核一次）。
        $guard         = static fn ( array $fresh_detail, ?object $row = null ): bool =>
            $attempt_guard( $fresh_detail, $row ) && YSJkopayPaymentObservation::owns_trade( $fresh_detail, $row, $trade );
        $result        = null;
        $base          = '';

        try {
            switch ( $mapped ) {
                case 'failed':                     // 100 — 付款失敗
                    $base   = 'mark_failed';
                    $result = YSPaymentLifecycleService::mark_failed(
                        $order_id,
                        self::build_detail_dto( $number, $trade, $status, null, $payload )->add_note( '街口支付付款失敗（webhook）', 'warning' ),
                        'webhook_jkopay',
                        'failed',
                        $guard,
                        [ 'detail_patch' => self::detail_patch( $number, $trade, $status, false, $facts['trans_time'] ) ]
                    );
                    break;

                case 'pending':                    // 101 — 訂單尚未付款
                    $base   = 'mark_pending_offline';
                    $result = YSPaymentLifecycleService::mark_pending_offline(
                        $order_id,
                        self::build_detail_dto( $number, $trade, $status, null, $payload ),
                        'webhook_jkopay_pending',
                        $guard,
                        [ 'detail_patch' => self::detail_patch( $number, $trade, $status, false, $facts['trans_time'] ) ]
                    );
                    break;

                default:                           // 102 — 訂單編號不存在：只記錄狀態，不轉狀態
                    return self::record_status( $order_id, $number, $facts, $status, $mapped, $payload, $guard );
            }
        } catch ( \Throwable $error ) {
            YSLogger::error( 'jkopay_webhook', '付款狀態推進發生例外，請街口重送', [
                'order_id' => $order_id,
                'error'    => substr( $error->getMessage(), 0, 200 ),
            ] );
            return [ 'success' => false, 'action' => 'lifecycle_exception', 'mapped' => $mapped, 'retryable' => true, 'message' => 'lifecycle exception' ];
        }

        // Core 回傳的格式不對（不是陣列、缺 success、success 不是布林）＝說不清，讓街口重送。
        if ( ! self::valid_lifecycle_result( $result ) ) {
            YSLogger::error( 'jkopay_webhook', '核心付款結果格式不對，請街口重送', [
                'order_id' => $order_id,
                'type'     => get_debug_type( $result ),
            ] );
            return [ 'success' => false, 'action' => 'invalid_lifecycle_result', 'mapped' => $mapped, 'retryable' => true, 'message' => 'invalid core payment result' ];
        }
        $outcome = is_string( $result['outcome'] ?? null ) ? $result['outcome'] : '';
        $action  = self::lifecycle_action( $base, $result );

        if ( YSPaymentLifecycleService::OUTCOME_STALE === $outcome ) {
            // 期間換了付款嘗試：非付款通知不涉及收款，不寫入、回 200。
            YSLogger::error( 'jkopay_webhook', '付款嘗試在寫入前已改變，無法歸屬，未寫入', [
                'order_id'          => $order_id,
                'platform_order_id' => substr( $number, 0, 64 ),
                'trade_no'          => substr( $trade, 0, 64 ),
            ] );
            return [ 'success' => false, 'action' => 'stale_attempt', 'mapped' => $mapped, 'retryable' => false, 'message' => 'payment attempt changed' ];
        }

        if ( false === $result['success'] ) {
            if ( false !== ( $result['retryable'] ?? null ) ) {
                // 只有 Core 明確說「不可重試」才回 200；retryable 為 true、缺值或不是布林都讓街口重送。
                YSLogger::error( 'jkopay_webhook', '付款狀態落盤失敗或結果不明，請街口重送', [
                    'order_id' => $order_id,
                    'outcome'  => substr( $outcome, 0, 64 ),
                ] );
                return [ 'success' => false, 'action' => 'persist_failed', 'mapped' => $mapped, 'retryable' => true, 'message' => 'payment state persist failed' ];
            }
            YSLogger::info( 'jkopay_webhook', 'Core 判定不可重試，不轉狀態', [
                'order_id' => $order_id,
                'outcome'  => substr( $outcome, 0, 64 ),
                'action'   => $action,
            ] );
            return [ 'success' => false, 'action' => $action, 'mapped' => $mapped, 'retryable' => false, 'message' => 'core declined transition' ];
        }

        return self::finish( $order_id, $status, $payload, $action, $mapped, $trade, YSPaymentLifecycleService::OUTCOME_APPLIED === $outcome );
    }

    /**
     * 只記錄的狀態（102 訂單編號不存在）：在付款嘗試守衛下把最後狀態與說明寫進明細，不轉訂單狀態、不發 hook。
     *
     * 守衛擋下（期間換了嘗試或綁了別筆交易）＝不屬於目前的交易，回 200 不處理；寫不進去讓街口重送。
     *
     * @param array<string,mixed> $facts
     * @param array<string,mixed> $payload
     */
    private static function record_status( int $order_id, string $number, array $facts, int $status, string $mapped, array $payload, callable $guard ): array {
        $trade  = $facts['trade_no'];
        $patch  = self::detail_patch( $number, $trade, $status, false, $facts['trans_time'] );
        $result = YSPaymentDetailStore::mutate(
            $order_id,
            static function ( array $detail, int $round, &$decision, ?object $row = null ) use ( $guard, $patch ): ?array {
                unset( $round );
                if ( ! $guard( $detail, $row ) ) {
                    $decision = YSPaymentDetailStore::STALE;
                    return null;
                }
                $decision = 'recorded';
                return $patch( $detail );
            },
            YSPaymentDetailStore::DEFAULT_MAX_ATTEMPTS,
            true,
            [],
            null,
            [ 'gateway_id', 'payment_method', 'gateway_trade_no' ]
        );
        if ( $result->is_persisted() ) {
            YSLogger::warning( 'jkopay_webhook', '街口回報訂單編號不存在，只記錄不轉狀態', [
                'order_id'          => $order_id,
                'platform_order_id' => substr( $number, 0, 64 ),
                'trade_no'          => substr( $trade, 0, 64 ),
            ] );
            return self::finish( $order_id, $status, $payload, 'status_recorded', $mapped, $trade, false );
        }
        if ( YSPaymentDetailStore::STALE === $result->get_decision() ) {
            YSLogger::warning( 'jkopay_webhook', '非付款成功狀態不屬於這張訂單目前的街口交易，只記錄不處理', [
                'order_id'          => $order_id,
                'status'            => $status,
                'trade_no'          => self::utf8_cut( $trade, 64 ),
                'platform_order_id' => self::utf8_cut( $number, 64 ),
            ] );
            return [ 'success' => true, 'action' => 'status_ignored', 'mapped' => $mapped, 'retryable' => false, 'message' => '狀態不屬於目前的街口交易，未處理' ];
        }
        YSLogger::error( 'jkopay_webhook', '付款狀態落盤失敗或結果不明，請街口重送', [
            'order_id' => $order_id,
            'outcome'  => substr( (string) $result->get_outcome(), 0, 64 ),
        ] );
        return [ 'success' => false, 'action' => 'persist_failed', 'mapped' => $mapped, 'retryable' => true, 'message' => 'payment_detail persist failed.' ];
    }

    /**
     * 處理完成：只在狀態真的推進時發 hook（冪等重送、拒絕、記帳、只記錄的通知都不發），記 log，回 200。
     *
     * @param array<string,mixed> $payload
     */
    private static function finish( int $order_id, int $status, array $payload, string $action, string $mapped, string $trade, bool $applied ): array {
        if ( $applied ) {
            /**
             * 街口支付狀態變更（只在 Core 確實推進了狀態時觸發）
             *
             * status 為官方整數碼（0 交易成功、100 付款失敗、101 訂單尚未付款）
             *
             * @since 2.38.0
             *
             * @param int    $order_id 訂單 ID
             * @param int    $status   街口端狀態整數（0/100/101）
             * @param array  $payload  原始 webhook payload
             * @param string $action   本次處理結果（mark_paid / mark_failed / mark_pending_offline）
             * @param string $mapped   對應內部 action（success / failed / pending）
             */
            do_action( 'ys_jkopay_payment_status_changed', $order_id, $status, $payload, $action, $mapped );
        }

        YSLogger::info( 'jkopay_webhook', 'webhook 處理完成', [
            'order_id' => $order_id,
            'trade_no' => substr( $trade, 0, 64 ),
            'status'   => $status,
            'mapped'   => $mapped,
            'action'   => $action,
        ] );

        return [
            'success'   => true,
            'action'    => $action,
            'mapped'    => $mapped,
            'retryable' => false,
            'message'   => 'processed',
        ];
    }

    /**
     * 重複付款：訂單已由別的付款或別筆交易付清時記兩筆備註＋店家信（同一筆交易一次），不是就回 null。
     *
     * @param array<string,mixed> $facts
     */
    private static function record_duplicate( int $order_id, string $number, array $facts ): ?array {
        if ( '' === $facts['trade_no'] ) {
            return null;
        }
        try {
            $duplicate = YSJkopayDuplicatePayment::record(
                $order_id,
                $number,
                $facts['trade_no'],
                null !== $facts['amount'] ? (float) $facts['amount'] : null
            );
        } catch ( \Throwable $error ) {
            self::log_unrecorded( '重複付款紀錄寫入時發生例外，請街口重送', $order_id, $number, $facts, 'duplicate_exception', [
                'error_class' => get_class( $error ),
            ] );
            return [ 'success' => false, 'action' => 'duplicate_record_failed', 'mapped' => 'success', 'retryable' => true, 'message' => 'duplicate payment record failed' ];
        }
        if ( null === $duplicate ) {
            return null;
        }
        $ok = true === ( $duplicate['success'] ?? null );

        return $duplicate + [ 'mapped' => 'success', 'retryable' => ! $ok ];
    }

    /**
     * 不能入帳的付款成功款（交易號、金額或幣別不符、Core 拒絕、歸屬說不清）：記遲到付款帳本給店家處理。
     * 先留 Core 讀得到的那一份（YSJkopayLatePaid）：少了它，Core 等候時間一到就會開放重付，顧客會付兩次。
     *
     * @param array<string,mixed> $facts
     */
    private static function hold_payment( int $order_id, object $order, string $number, string $class, array $facts, string $problem ): array {
        $record = self::keep_for_core( $order, $class, $number, $facts )
            ? YSJkopayPaymentAttempt::record_late( $order_id, $number, self::ledger_facts( $facts ), $class, $problem )
            : null;
        if ( null === $record || YSJkopayPaymentAttempt::LATE_FAILED === $record['state'] ) {
            // 帳本寫不進去＝錢收了、沒有紀錄，記 CRITICAL 並讓街口重送（兩份紀錄都去重，重送不重複）。
            self::log_unrecorded( '付款成功通知無法入帳（' . $problem . '），帳本也寫不進去，請街口重送', $order_id, $number, $facts, 'hold_persist_failed', [
                'problem' => $problem,
            ] );
            return [ 'success' => false, 'action' => 'hold_persist_failed', 'mapped' => 'success', 'retryable' => true, 'message' => 'payment hold persist failed' ];
        }
        // 錢收了卻沒入帳，要人工處理：第一次記進帳本（或帳本已滿、只剩訂單事件）時記 CRITICAL；
        // 同一筆的重送（帳本已有）只記一般 error，不重複告警。
        $prefix = YSJkopayPaymentAttempt::LATE_DUPLICATE === $record['state'] ? '' : 'CRITICAL: ';
        self::log_quietly( 'error', $prefix . '付款成功通知無法入帳（' . $problem . '），已記帳待人工處理', [
            'order_id'          => $order_id,
            'platform_order_id' => substr( $number, 0, 64 ),
            'trade_no'          => substr( (string) $facts['trade_no'], 0, 64 ),
            'final_price'       => $facts['final_price'],
            'ledger'            => $record['state'],
        ] );
        // 訂單事件是店家在訂單上看得到的紀錄：寫不進去就讓街口重送（帳本與事件都去重），不能只剩 log。
        if ( ! YSJkopayPaymentAttempt::announce_late( $order_id, $record, (string) ( $order->status ?? '' ) ) ) {
            self::log_quietly( 'error', 'CRITICAL: 未入帳的街口成功款寫不進訂單紀錄，要求重送', [
                'order_id' => $order_id,
                'ledger'   => $record['state'],
            ] );
            return [ 'success' => false, 'action' => 'late_event_failed', 'mapped' => 'success', 'retryable' => true, 'message' => '未入帳的成功款尚未寫入訂單紀錄' ];
        }

        return [ 'success' => true, 'action' => 'payment_held', 'mapped' => 'success', 'retryable' => false, 'message' => $problem ];
    }

    /**
     * 給 Core 留一筆「街口說已付款、沒有入帳」。
     *
     * @param array<string,mixed> $facts
     */
    private static function keep_for_core( object $order, string $class, string $number, array $facts ): bool {
        return YSJkopayLatePaid::keep( $order, $class, $number, $facts['trade_no'], $facts['currency'], $facts['amount'] ?? $facts['final_price_raw'] );
    }

    /**
     * 號碼不屬於這張訂單任何付款嘗試的已驗章成功款：給 Core 留紀錄、寫訂單事件（同一筆都只寫一次）並記 CRITICAL。
     *
     * 都寫成才回成功（200）；寫不成就回失敗讓街口重送，不能只剩 log。
     *
     * @param array<string,mixed> $facts
     */
    private static function record_unsettled( object $order, string $entry_id, string $number, array $facts, string $reason ): array {
        $order_id    = (int) $order->id;
        $platform_id = self::utf8_cut( $number, 64 );
        $trade_no    = self::utf8_cut( (string) $facts['trade_no'], 64 );
        $amount      = null !== $facts['amount'] ? (string) $facts['amount'] : '';
        // 沒有交易號（沒有成功觀測）時，以號碼、交易號與金額認同一筆。
        $key         = '' !== $entry_id ? $entry_id : hash( 'sha256', $number . '|' . $facts['trade_no'] . '|' . $facts['final_price_raw'] );
        self::log_quietly( 'error', 'CRITICAL: 街口付款成功但未自動入帳，需人工確認補入帳或退款', self::money_context( $order_id, $number, $facts, $reason ) + [
            'entry_id' => $key,
        ] );
        $recorded = false;
        try {
            $recorded = self::keep_for_core( $order, YSJkopayPaymentAttempt::CLASS_UNKNOWN, $number, $facts )
                && class_exists( YSOrderAdmin::class ) && method_exists( YSOrderAdmin::class, 'log_order_event_once' )
                && true === YSOrderAdmin::log_order_event_once( $order_id, self::EVENT_PAID_NOT_SETTLED, self::EVENT_PAID_NOT_SETTLED . ':' . $key, [
                    'message'  => sprintf(
                        '街口付款成功（交易號 %s，金額 %s），但付款編號不屬於這張訂單的付款嘗試，系統沒有自動入帳。請到街口後台核對，確認要補入帳或退款。',
                        '' !== $trade_no ? $trade_no : '未提供',
                        '' !== $amount ? $amount : '未提供'
                    ),
                    'actor'    => 'system',
                    'actor_id' => 0,
                    'meta'     => [
                        'platform_order_id' => $platform_id,
                        'trade_no'          => $trade_no,
                        'amount'            => $amount,
                        'reason'            => $reason,
                        'entry_id'          => $key,
                    ],
                ] );
        } catch ( \Throwable $exception ) {
            unset( $exception );
            $recorded = false;
        }
        if ( ! $recorded ) {
            self::log_quietly( 'error', 'CRITICAL: 未入帳的街口成功款寫不進訂單紀錄，要求重送', [ 'order_id' => $order_id, 'entry_id' => $key ] );
            return [ 'success' => false, 'action' => 'unsettled_record_failed', 'mapped' => 'success', 'retryable' => true, 'message' => '未入帳的成功款尚未寫入訂單紀錄' ];
        }
        return [ 'success' => true, 'action' => 'recorded_unsettled', 'mapped' => 'success', 'retryable' => false, 'message' => '成功款已寫入訂單紀錄，未自動入帳' ];
    }

    /**
     * 付款成功通知能不能入帳；可以時回空字串。
     *
     * 金額：目前嘗試要等於送出時凍結的金額；訂單金額有小數時另要是訂單金額相鄰的整數元（送出後訂單金額被改時在這裡就擋下，
     * 不交 Core）。舊格式與舊嘗試的款照取整比對規則（YSJkopayPaymentAttempt::amount_matches_book()），
     * 整數金額訂單就是要等於訂單金額。通過的實收照原值交 Core（見 settle()）。
     *
     * @param array<string,mixed> $facts
     * @param int|null            $frozen 目前嘗試送出時凍結的金額；不是目前嘗試時不看。
     * @param mixed               $book   訂單金額（訂單列的 total）
     */
    private static function success_problem( array $facts, bool $current, ?int $frozen, mixed $book ): string {
        if ( ! self::valid_trade_no( $facts['trade_no'] ) ) {
            return 'invalid_trade_no';
        }
        if ( null === $facts['amount'] ) {
            return 'invalid_final_price';
        }
        if ( '' !== $facts['currency'] && 'TWD' !== $facts['currency'] ) {
            return 'currency_mismatch';
        }
        if ( $current ) {
            if ( null === $frozen || $facts['amount'] !== $frozen ) {
                return 'amount_mismatch';
            }
            if ( YSJkopayPaymentAttempt::book_has_fraction( $book ) && ! YSJkopayPaymentAttempt::amount_matches_book( $facts['amount'], $book ) ) {
                return 'amount_mismatch';
            }

            return '';
        }
        if ( ! YSJkopayPaymentAttempt::amount_matches_book( $facts['amount'], $book ) ) {
            return 'amount_mismatch';
        }

        return '';
    }

    /**
     * 成功款交 Core 時一併寫入的欄位。
     *
     * 訂單還沒付款時，把付款方式改成街口，之後退款才會走對的閘道（顧客換付款方式後舊的街口款晚到）。
     * 交易號只在訂單還沒綁、或綁的就是這筆時才帶；Core 不讓已綁的不同交易號被覆寫。
     * 這裡讀的是 handler 進場時的訂單；期間被改動時 Core 的 CAS 會拒絕，街口重送時再以新值判斷。
     *
     * @return array<string,string>
     */
    private static function success_columns( object $order, string $trade_no ): array {
        $columns = [];
        if ( in_array( (string) ( $order->status ?? '' ), [ 'pending', 'offline_payment' ], true ) ) {
            $columns['gateway_id']     = YSJkopayGateway::GATEWAY_ID;
            $columns['payment_method'] = YSJkopayGateway::GATEWAY_ID;
        }
        $bound = (string) ( $order->gateway_trade_no ?? '' );
        if ( '' !== $trade_no && ( '' === $bound || $bound === $trade_no ) ) {
            $columns['gateway_trade_no'] = $trade_no;
        }
        return $columns;
    }

    /** 依位元組上限截斷，但不切在 UTF-8 多位元組字中間；原字串本身不是合法 UTF-8 時回空字串。 */
    public static function utf8_cut( string $text, int $bytes ): string {
        $cut = strlen( $text ) <= $bytes ? $text : substr( $text, 0, $bytes );
        if ( 1 === preg_match( '//u', $cut ) ) {
            return $cut;
        }
        $cut = (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut );
        return 1 === preg_match( '//u', $cut ) ? $cut : '';
    }

    private static function valid_trade_no( string $trade_no ): bool {
        return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $trade_no );
    }

    /**
     * 取出歸屬與核對要用的事實。金額只認 transaction.final_price（訂單實際消費金額，整數元）：JSON 整數或整數字串
     * （'500'、'500.0'）；JSON 浮點數一律不收（連 500.0 也不收，500.5 更不能截斷成 500），金額記成不合格、走遲到帳本。
     * final_price_raw：街口送來的原值（有界的純量字串），只給 log 用；帳本與核對仍用 final_price。
     *
     * @param array<string,mixed> $payload
     * @return array{trade_no:string, status:int, amount:?int, final_price:string, final_price_raw:string, currency:string, trans_time:string}
     */
    private static function payment_facts( array $payload, string $trade_no, int $status ): array {
        $transaction = is_array( $payload['transaction'] ?? null ) ? $payload['transaction'] : [];
        $raw_price   = $transaction['final_price'] ?? null;
        $amount      = null;
        if ( is_int( $raw_price ) && $raw_price > 0 ) {
            $amount = $raw_price;
        } elseif ( is_string( $raw_price ) && 1 === preg_match( '/^[1-9][0-9]{0,14}(?:\.0+)?$/D', $raw_price ) ) {
            $amount = (int) $raw_price;
        }
        $currency = is_string( $transaction['currency'] ?? null ) ? strtoupper( trim( $transaction['currency'] ) ) : '';

        return [
            'trade_no'        => $trade_no,
            'status'          => $status,
            'amount'          => $amount,
            'final_price'     => null !== $amount ? (string) $amount : '',
            'final_price_raw' => is_scalar( $raw_price ) ? substr( (string) $raw_price, 0, 32 ) : '',
            'currency'        => $currency,
            'trans_time'      => self::trans_time( $transaction['trans_time'] ?? null ),
        ];
    }

    /**
     * 街口交易時間（官方 result_url：UTC+8、`yyyy-MM-dd HH:mm:ss`）→ 帶 +08:00 的 ISO 8601；格式或日期不對回空字串。
     */
    private static function trans_time( mixed $value ): string {
        if ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value ) ) {
            return '';
        }
        $time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( '+08:00' ) );
        // 逐字回推一次，擋掉 2026-02-30、25:00:00 這類會被自動進位的值。
        if ( false === $time || $time->format( 'Y-m-d H:i:s' ) !== $value ) {
            return '';
        }

        return $time->format( 'Y-m-d\TH:i:sP' );
    }

    /**
     * 帳本只留有界、可讀的最小事實（不留原始 body、簽章或網址）。
     *
     * @param array<string,mixed> $facts
     * @return array{trade_no:string,status:int,final_price:string,currency:string}
     */
    private static function ledger_facts( array $facts ): array {
        $trade = (string) $facts['trade_no'];
        if ( ! self::valid_trade_no( $trade ) ) {
            $trade = substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $trade ), 0, 64 );
        }
        $currency = 1 === preg_match( '/^[A-Z]{3}$/D', (string) $facts['currency'] ) ? (string) $facts['currency'] : '';

        return [
            'trade_no'    => $trade,
            'status'      => (int) $facts['status'],
            'final_price' => (string) $facts['final_price'],
            'currency'    => $currency,
        ];
    }

    /**
     * 回呼自己的標記：在 Lifecycle 的同一條 CAS 內、守衛通過後才套用到最新明細。
     *
     * 入帳時另記實際付款的號碼（退款用）與入帳交易號（META_PAID_TRADE_NO）：Core 只在守衛通過、和狀態（或冪等收下）
     * 同一句 CAS 落盤時才寫進去；守衛擋下（重複付款、歸屬不符）或 Core 拒收時都不會寫。
     * 之後同一筆交易重送，success_guard 與重複付款判斷都以它認出是同一筆；別筆交易（含舊交易號）走重複付款。
     */
    private static function detail_patch( string $number, string $trade_no, int $status, bool $paid, string $trans_time = '' ): callable {
        return static function ( array $detail ) use ( $number, $trade_no, $status, $paid, $trans_time ): array {
            $same = ( $detail[ self::META_TRADE_NO ] ?? null ) === $trade_no
                && ( $detail[ self::META_LAST_STATUS ] ?? null ) === $status;
            if ( '' !== $trade_no ) {
                $detail[ self::META_TRADE_NO ] = $trade_no;
            }
            $detail[ self::META_LAST_STATUS ]   = $status;
            $detail['ys_jkopay_status_label'] = self::STATUS_LABELS[ $status ] ?? (string) $status;
            if ( ! $same || ! isset( $detail['ys_jkopay_callback_at'] ) ) {
                $detail['ys_jkopay_callback_at'] = current_time( 'mysql' );
            }
            // 交易時間跟著這一則通知；這則沒有可用的時間就拿掉上一則留下的，不讓舊時間冒充這一則。
            if ( '' !== $trans_time ) {
                $detail[ self::META_TRANS_TIME ] = $trans_time;
            } else {
                unset( $detail[ self::META_TRANS_TIME ] );
            }
            if ( $paid ) {
                $detail[ YSJkopayPaymentAttempt::PAID_NUMBER_KEY ] = $number;
                if ( '' !== $trade_no ) {
                    $detail[ self::META_PAID_TRADE_NO ] = $trade_no;
                }
            }

            return $detail;
        };
    }

    /**
     * 記帳路徑的日誌是旁路留證：日誌失敗不得改變回覆（帳本才是依據）。
     *
     * @param array<string,mixed> $context
     */
    private static function log_quietly( string $level, string $message, array $context ): void {
        try {
            if ( 'error' === $level ) {
                YSLogger::error( 'jkopay_webhook', $message, $context );
            } else {
                YSLogger::warning( 'jkopay_webhook', $message, $context );
            }
        } catch ( \Throwable $error ) {
            unset( $error );
        }
    }

    /**
     * 付款成功通知（驗章已過）沒能留下入帳或帳本紀錄、要街口重送時的 CRITICAL log。
     *
     * 專案的 YSLogger 沒有 critical 等級，照 Core 慣例用 error 等級、訊息以「CRITICAL: 」開頭。
     * 和記帳路徑的日誌一樣是旁路留證：日誌失敗不得改變回覆。
     *
     * @param array<string,mixed> $facts
     * @param array<string,mixed> $extra 有界的純量（Core 結果、帳本原因、問題代碼等）。
     */
    private static function log_unrecorded( string $message, int $order_id, string $number, array $facts, string $stage, array $extra = [] ): void {
        self::log_quietly( 'error', 'CRITICAL: ' . $message, self::money_context( $order_id, $number, $facts, $stage ) + $extra );
    }

    /**
     * 付款通知 log 的共同欄位：只收有界的純量，不收簽章、原始 body 或任何金鑰。
     *
     * @param array<string,mixed> $facts
     * @return array{order_id:int, platform_order_id:string, trade_no:string, status:int, final_price:string, stage:string}
     */
    private static function money_context( int $order_id, string $number, array $facts, string $stage ): array {
        return [
            'order_id'          => $order_id,
            'platform_order_id' => substr( $number, 0, 64 ),
            'trade_no'          => substr( (string) $facts['trade_no'], 0, 64 ),
            'status'            => (int) $facts['status'],
            'final_price'       => (string) ( $facts['final_price_raw'] ?? $facts['final_price'] ),
            'stage'             => $stage,
        ];
    }

    /** Core 付款結果至少要是陣列、有布林 success；否則一律當成說不清。 */
    private static function valid_lifecycle_result( mixed $result ): bool {
        return is_array( $result ) && array_key_exists( 'success', $result ) && is_bool( $result['success'] );
    }

    /** Lifecycle 結果 → 本處理器的 action 名稱。 */
    private static function lifecycle_action( string $base, mixed $result ): string {
        $outcome = is_array( $result ) ? (string) ( $result['outcome'] ?? '' ) : '';

        return match ( $outcome ) {
            YSPaymentLifecycleService::OUTCOME_APPLIED    => $base,
            YSPaymentLifecycleService::OUTCOME_IDEMPOTENT => 'idempotent_noop',
            YSPaymentLifecycleService::OUTCOME_STALE      => 'stale_attempt',
            YSPaymentLifecycleService::OUTCOME_LOST       => $base . '_lost',
            YSPaymentLifecycleService::OUTCOME_ERROR      => 'persist_failed',
            default                                       => $base . '_rejected',
        };
    }

    /**
     * 建立 DTO（用於餵給 YSPaymentLifecycleService）
     *
     * 帶 `paid_amount`（街口回傳的訂單實際消費金額），讓核心金額守衛在 CAS 內再核一次；
     * 只有通過嘗試與金額核對的付款成功通知才會帶金額走到這裡；金額照街口原值，不改。
     * 商店單號空字串時不帶（舊嘗試的款不覆寫目前嘗試的綁定）。
     */
    private static function build_detail_dto( string $number, string $trade_no, int $status, ?int $paid_amount, array $payload ): YSPaymentDetailDTO {
        $legacy = [
            'payment_type'     => 'jkopay',
            'trade_status'     => (string) $status,
            'trade_no'         => $trade_no,
            'gateway_trade_no' => $trade_no,
            'response_code'    => is_scalar( $payload['result'] ?? null ) ? (string) $payload['result'] : '',
            'response_message' => is_scalar( $payload['code_msg'] ?? null ) ? (string) $payload['code_msg'] : '',
        ];
        if ( '' !== $number ) {
            $legacy['mer_trade_no'] = $number;
        }
        if ( null !== $paid_amount ) {
            $legacy['paid_amount'] = (float) $paid_amount;
        }

        return YSPaymentDetailDTO::from_legacy_array( $legacy, YSJkopayGateway::GATEWAY_ID );
    }
}
