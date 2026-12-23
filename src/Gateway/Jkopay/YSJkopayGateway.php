<?php
/**
 * 街口支付 OnlinePay 閘道
 *
 * 直接串接街口支付平台（非透過 PayUni / Shopline 二房東）。
 *
 * 流程：
 *   1. 顧客選擇街口 → process_payment() 呼叫 client::create_entry()
 *   2. 街口回傳 payment_url（網頁版）或 qr_img（APP 版；v2.39.6 修正：
 *      原本僅讀 qrcode_url，但官方 spec 使用 qr_img）
 *   3. 顧客完成付款後街口背景 POST 到 callback URL
 *   4. YSJkopayCallbackController 驗 HMAC + 呼叫 YSJkopayWebhookHandler::handle()
 *
 * @package YangSheep\YSCartJkopay\Gateway\Jkopay
 * @since   2.38.0
 */

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Gateways\YSGatewayInterface;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch;
use YangSheep\Ecommerce\Services\Payment\YSRefundChannel;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\Utils\YSPriceHelper;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartJkopay\Plugin;

class YSJkopayGateway implements YSGatewayInterface {

    /** 閘道 ID（前後台與註冊表用） */
    public const GATEWAY_ID = 'ys_ec_jkopay';

    /** 預設 QR Code 有效時間（秒） */
    private const DEFAULT_QR_VALID_TIME = 600;

    /**
     * 上一次街口嘗試留在根層、換新嘗試時必須清掉的鍵。
     *
     * 回呼標記（交易序號、最後狀態）與付款網址都只屬於發出它們的那一次嘗試；
     * 留著會讓新嘗試看起來已經收過回呼、或把顧客導到舊的付款頁。
     */
    private const STALE_ATTEMPT_KEYS = [
        YSJkopayWebhookHandler::META_TRADE_NO,
        YSJkopayWebhookHandler::META_LAST_STATUS,
        'ys_jkopay_payment_url',
        'ys_jkopay_qrcode_url',
        'ys_jkopay_status_label',
        'ys_jkopay_callback_at',
        YSJkopayWebhookHandler::META_TRANS_TIME,
    ];

    /**
     * Entry 回這些業務碼時，街口那邊可能已經有一筆可付款或已付款的交易，結果不能當成明確失敗：
     *   - 101：Order is paid（這個號碼已付款）
     *   - 999：Internal Error（街口非預期錯誤）
     * 另外 200「Order has been used as entry but they do not match」代表同號已建過單（見 indeterminate_entry_failure()）。
     */
    private const ENTRY_INDETERMINATE_RESULTS = [ '101', '999' ];

    /**
     * 給顧客的訊息（各種狀況分開寫）。
     *
     *   - 可用發號空間不足：這張訂單發過的街口編號已滿，不再送出新的街口交易。
     *   - 結果待確認：Entry 已送出但結果不明，街口那邊可能已有可付款或已付款的交易；不叫顧客再付一次。
     * Core 版號不合與晚付待人工核對的文字各自在原處（版本檢查、遲到付款訂單事件），本來就與上面不同。
     * 訂單金額有小數不再擋單（照商店進位設定取整後送出），原本的整數金額限制訊息已拿掉。
     */
    public const MESSAGE_NUMBERS_FULL   = '這張訂單建立街口付款的次數已達上限，這次沒有建立街口付款。請改用其他付款方式，或聯絡商店協助。';
    public const MESSAGE_RESULT_PENDING = '街口支付這次的建立結果還在確認中，請先不要重新付款。若已在街口 APP 完成付款，商店確認後會更新訂單；有疑問請聯絡商店。';

    /** Lazy-loaded API client，避免 boot 時無謂初始化 */
    private ?YSJkopayClient $client_instance = null;

    /**
     * 取得 Client（lazy）
     */
    protected function get_client(): YSJkopayClient {
        if ( null === $this->client_instance ) {
            $this->client_instance = new YSJkopayClient();
        }
        return $this->client_instance;
    }

    // =========================================================================
    // YSGatewayInterface 必要實作
    // =========================================================================

    public function get_id(): string {
        return self::GATEWAY_ID;
    }

    public function get_title(): string {
        return '街口支付';
    }

    /**
     * 供應商關著時街口還登記著，只為了先前訂單的退款（Plugin::register_gateway()）。
     * 那一句列在 YS CART「金流設置」那一列給店家看；結帳頁不列關掉的方式，顧客看不到。
     */
    public function get_description(): string {
        return $this->is_enabled() ? '使用街口支付 APP 掃碼或網頁付款。' : '這個付款方式已關閉，只用來處理先前訂單的退款。';
    }

    public function get_icon(): string {
        return 'dashicons-money-alt';
    }

    /**
     * 自訂 SVG icon（街口品牌色 #D71A22）
     */
    public function get_icon_html(): string {
        return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#D71A22" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
             . '<rect x="5" y="2" width="14" height="20" rx="2"/>'
             . '<path d="M9 7h6"/>'
             . '<path d="M12 18h.01"/>'
             . '</svg>';
    }

    /**
     * 街口這個來源開著沒有：只看供應商，不看「金流設置」那一列自己的開關。
     *
     * YS CART 列結帳可選方式時，另外檢查那一列的開關和結帳清單。這裡回 false 會讓「金流設置」把那一列鎖住（「來源設定未啟用」），
     * 店家在那裡關掉之後就再也按不開。
     */
    public function is_enabled(): bool {
        if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
            return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_capability_enabled( 'ys_jkopay', 'payment', Plugin::manifest() );
        }

        $ec = YSEcommerce::get_instance();
        return $ec->get_setting( 'ys_ec_jkopay_enabled', '0' ) === '1';
    }

    public function is_available( array $order_data ): bool {
        if ( ! $this->is_enabled() || ! $this->get_client()->is_configured() ) {
            return false;
        }
        // 核心低於最低版本時不列街口（送出前的 process_payment 也同條件擋）。
        if ( ! YSJkopayCoreRequirement::is_met() ) {
            return false;
        }
        $total = (float) ( $order_data['total'] ?? $order_data['order_total'] ?? 0 );
        if ( $total > 0 ) {
            // 小數金額照常列出：送出時照商店進位設定取整（見 process_payment()）。
            $min = $this->get_min_amount();
            $max = $this->get_max_amount();
            if ( $min > 0 && $total < $min ) {
                return false;
            }
            if ( $max > 0 && $total > $max ) {
                return false;
            }
        }
        return true;
    }

    public function get_min_amount(): float {
        return 1.0;
    }

    /**
     * 街口無官方上限，回 0 表示不限
     */
    public function get_max_amount(): float {
        return 0.0;
    }

    public function supports_token(): bool {
        return false;
    }

    public function process_token_charge( int $subscription_id, float $override_amount = 0.0 ): array {
        return [ 'success' => false, 'message' => '街口支付不支援 Token 定期扣款。' ];
    }

    public function get_settings_fields(): array {
        // 設定 UI 由 YSJkopaySettings + jkopay-settings.php 提供
        return [];
    }

    /**
     * 規範化 payment_type（v2.38.1：對齊街口真實 spec onetime / regular）
     *
     * v2.38.0 用了錯的值 onepage / app，這裡向下相容自動轉換：
     *   - onepage → onetime
     *   - app     → regular
     *   - 其他無效值 → onetime（預設）
     */
    public static function normalize_payment_type( string $value ): string {
        $legacy_map = [
            'onepage' => 'onetime',
            'app'     => 'regular',
        ];
        if ( isset( $legacy_map[ $value ] ) ) {
            return $legacy_map[ $value ];
        }
        return in_array( $value, [ 'onetime', 'regular' ], true ) ? $value : 'onetime';
    }

    // =========================================================================
    // 付款流程
    // =========================================================================

    /**
     * 處理付款 — 呼叫街口 entry API，回傳跳轉 URL
     *
     * v2.39.6：QR code URL 從 result_object 取出時嘗試多個欄位名（qr_img 為官方
     * spec 主名稱，qrcode_url / qr_image / qrCodeUrl 為 fallback）。回傳 key 仍維持
     * `qrcode_url` 不破壞既有 caller。
     *
     * platform_order_id 由 Core 付款嘗試的 operation key 導出（同一嘗試同號、新嘗試新號），
     * 送出前先以 Core CAS 綁定號碼與金額、再把派送標成 submitted；任一步失敗都不送出 Entry。
     * Entry 已送出卻失敗時，回 `indeterminate` 讓 Core 分辨「街口明確拒絕」與「結果不明」。
     *
     * @param int $order_id YS 訂單 ID
     * @return array { success: bool, redirect_url?: string, message?: string, payment_url?: string, qrcode_url?: string, indeterminate?: bool }
     */
    public function process_payment( int $order_id ): array {
        $order = YSOrder::find( $order_id );
        if ( ! $order ) {
            return [ 'success' => false, 'message' => '訂單不存在。' ];
        }

        $ec       = YSEcommerce::get_instance();
        $client   = $this->get_client();

        // 核心低於最低版本時，入帳守衛拿不到訂單列，付款成功會判不出目前嘗試；不綁號、不送出。
        // 先看核心版本、再看金鑰，版本不足時不回誤導的「尚未完成設定」。
        if ( ! YSJkopayCoreRequirement::is_met() ) {
            YSLogger::error( 'jkopay', 'YS CART 核心版本低於街口支付的最低需求，未送出街口交易', [
                'order_id' => $order_id,
                'required' => YSJkopayCoreRequirement::MIN_CORE_VERSION,
            ] );
            return [ 'success' => false, 'message' => '街口支付目前無法使用，請改用其他付款方式。' ];
        }

        if ( ! $client->is_configured() ) {
            return [ 'success' => false, 'message' => '街口支付尚未完成設定。' ];
        }

        // 台灣金流不送小數，但不擋單：訂單金額有小數時照商店進位設定取整後送出（讀不到設定時照核心預設無條件捨去）。
        // 綁定那一道在 CAS 內再核一次（金額＝最新訂單金額取整的整數元）；入帳時照取整比對規則核對實收。
        $amount = YSJkopayPaymentAttempt::charge_amount( $order->total ?? null );
        if ( null === $amount ) {
            return [ 'success' => false, 'message' => '訂單金額不正確。' ];
        }

        // ── 計算 callback / return URL ──
        $callback_url = self::get_callback_url();

        // v2.21.7：發放 TKS session cookie（與其他金流一致），讓感謝頁能驗證
        if ( method_exists( YSOrder::class, 'issue_tks_token' ) ) {
            YSOrder::issue_tks_token( (int) $order_id );
        }
        $thankyou_url = add_query_arg( [
            'order' => $order_id,
            'key'   => YSOrder::generate_order_key( $order_id, $order->order_number ),
        ], home_url( '/thankyou/' ) );

        $valid_time   = (int) $ec->get_setting( 'ys_ec_jkopay_qr_valid_time', (string) self::DEFAULT_QR_VALID_TIME );
        if ( $valid_time <= 0 ) {
            $valid_time = self::DEFAULT_QR_VALID_TIME;
        }
        // v2.38.1: 街口 spec 要求 valid_time 是 `yyyy-MM-dd HH:mm:ss` datetime，
        // 不是「秒數」。設定值仍保留為「過期秒數」（UI 直觀），這裡轉成 datetime 字串。
        $valid_time_str = wp_date( 'Y-m-d H:i:s', time() + $valid_time );

        // v2.38.1: payment_type 真實 spec 是 onetime / regular，不是 onepage / app。
        // normalize_payment_type() 同時處理 v2.38.0 舊值 (onepage→onetime / app→regular)。
        $payment_type = self::normalize_payment_type(
            (string) $ec->get_setting( 'ys_ec_jkopay_payment_type', 'onetime' )
        );

        // ── 號碼跟著 Core 付款嘗試走（同一嘗試同號、新嘗試新號） ──
        // operation key 只在 Core 派送期間存在；拿不到就證明不了這是哪一次嘗試，不送出。
        $core_ready = method_exists( YSPaymentDispatch::class, 'current_operation_key' )
            && method_exists( YSPaymentDispatch::class, 'current_order_id' )
            && method_exists( YSPaymentDispatch::class, 'mark_submitted_from_context' );
        $operation_key = $core_ready ? (string) YSPaymentDispatch::current_operation_key() : '';
        if ( '' === $operation_key || (int) YSPaymentDispatch::current_order_id() !== (int) $order_id ) {
            YSLogger::error( 'jkopay', '缺少 Core 付款嘗試身分，未送出街口交易', [ 'order_id' => $order_id ] );
            return [ 'success' => false, 'message' => '街口支付無法確認這次付款嘗試，未建立交易，請重新整理後再試。' ];
        }

        $test_mode = $client->is_test_mode() ? '1' : '0';
        // 號碼、金額與閘道欄位在同一句 Core CAS 寫入（gateway_trade_no 不在這裡寫：
        // Entry 不回街口交易序號，由付款成功回呼在狀態轉換的同一句寫入）。
        $bind_columns = [
            'gateway_id'       => self::GATEWAY_ID,
            'payment_method'   => self::GATEWAY_ID,
        ];
        $binding = YSJkopayPaymentAttempt::bind(
            (int) $order_id,
            $operation_key,
            $amount,
            $payment_type,
            $test_mode,
            self::STALE_ATTEMPT_KEYS,
            $bind_columns
        );
        if ( ! $binding['ok'] ) {
            YSLogger::error( 'jkopay', '付款嘗試綁定失敗，未送出街口交易', [
                'order_id' => $order_id,
                'decision' => $binding['decision'],
                'outcome'  => $binding['outcome'],
            ] );
            if ( 'issued_numbers_full' === $binding['decision'] ) {
                return [ 'success' => false, 'message' => self::MESSAGE_NUMBERS_FULL ];
            }
            return [ 'success' => false, 'message' => '街口支付無法建立這次付款，請重新整理後再試。' ];
        }
        $platform_order_id = $binding['number'];

        // Core 派送狀態必須在送出之前落盤成 submitted；寫不進去就不送。
        if ( ! YSPaymentDispatch::mark_submitted_from_context() ) {
            YSLogger::error( 'jkopay', '派送狀態無法標記為已送出，未送出街口交易', [ 'order_id' => $order_id ] );
            return [ 'success' => false, 'message' => '街口支付無法建立這次付款，請重新整理後再試。' ];
        }

        $extra_info = wp_json_encode( [
            'order_no'  => $order->order_number,
            'order_id'  => (int) $order_id,
        ] );

        // 參考既有 Woo 街口外掛的做法：
        //   - unredeem 固定送 0（不可折抵金額 0＝全額都可用街口幣／街口券折抵；官方範例未帶時付款網址也是 0）。
        //   - confirm_url 指向本外掛的確認端點（YSJkopayCallbackController::handle_confirm）：街口在顧客輸入密碼後、
        //     扣款前來問「這個編號現在能不能收」，回 valid=false 時街口不扣款。v2.38.1 因為沒有確認端點而拿掉這欄，
        //     現在補上端點後恢復。filter 回空字串時不帶（確認端點連不到時街口不會扣款，店家可以先關掉這一道）。
        $confirm_url = apply_filters( 'ys_jkopay_entry_confirm_url', self::get_confirm_url(), (int) $order_id );
        $payload = [
            'platform_order_id'  => $platform_order_id,
            'currency'           => 'TWD',
            'total_price'        => $amount,
            'final_price'        => $amount,
            'unredeem'           => 0,
            'valid_time'         => $valid_time_str,
            'result_url'         => $callback_url,
            'result_display_url' => $thankyou_url,
            'payment_type'       => $payment_type,
            'extra_info'         => is_string( $extra_info ) ? $extra_info : '',
        ];
        if ( is_string( $confirm_url ) && '' !== $confirm_url ) {
            $payload['confirm_url'] = $confirm_url;
        }

        $result = $client->create_entry( $payload );

        if ( ! $result['success'] ) {
            // 已經送出 Entry：只有街口明確、乾淨地拒絕才回 indeterminate=false（Core 據此收尾、允許重付）；
            // 連線失敗、非 2xx、缺業務碼、或街口那邊可能已有交易的業務碼，一律回 true（Core 凍結、禁止重付）。
            $indeterminate = self::indeterminate_entry_failure( $result );
            YSLogger::error( 'jkopay', '建立交易失敗', [
                'order_id'          => $order_id,
                'platform_order_id' => $platform_order_id,
                'indeterminate'     => $indeterminate,
                'message'           => $result['message'],
            ] );
            // 結果不明時不回街口原文（可能是「請重試」類訊息），改回「確認中、先不要重新付款」。
            return [
                'success'       => false,
                'indeterminate' => $indeterminate,
                'message'       => $indeterminate
                    ? self::MESSAGE_RESULT_PENDING
                    : ( $result['message'] ?: '街口支付建立交易失敗。' ),
            ];
        }

        $object       = is_array( $result['data']['result_object'] ?? null ) ? $result['data']['result_object'] : [];
        $payment_url  = (string) ( $object['payment_url'] ?? '' );
        // v2.39.6：街口官方 spec 用 qr_img 為主，但歷史回應/其他環境可能使用
        // qrcode_url / qr_image / qrCodeUrl。defensive 嘗試多個名稱以避免 QR 取不到。
        // DB 仍存為 ys_jkopay_qrcode_url（向下相容既有 payment_detail 讀取端）。
        $qrcode_url   = (string) (
            $object['qr_img']     ??
            $object['qrcode_url'] ??
            $object['qr_image']   ??
            $object['qrCodeUrl']  ??
            ''
        );

        // 付款網址只給顧客顯示：在最新明細上、仍是同一次嘗試且仍待付款時才補記。
        // 回呼若比 Entry 回應先到（訂單已入帳），這裡什麼都不覆寫；Entry 時讀到的舊快照不再整包寫回。
        if ( ! YSJkopayPaymentAttempt::record_issued( (int) $order_id, $platform_order_id, $amount, $payment_url, $qrcode_url ) ) {
            YSLogger::info( 'jkopay', '付款網址未補記（訂單已不是待付款或嘗試已換）', [
                'order_id'          => $order_id,
                'platform_order_id' => $platform_order_id,
            ] );
        }

        $redirect_url = $payment_url ?: $qrcode_url ?: $thankyou_url;

        return [
            'success'      => true,
            'redirect_url' => $redirect_url,
            'payment_url'  => $payment_url,
            'qrcode_url'   => $qrcode_url,
            'message'      => '',
        ];
    }

    /**
     * 處理退款
     *
     * 街口支援部分退款（refund_amount 可小於 total_price），且街口以 refund_order_id
     * 做 idempotent key 去重（同 refund_order_id 視為同一筆退款，會直接拒絕重送）。
     *
     * v2.39.2 修正（邊界情況）：
     *   v2.39.1 把 signature 改成 md5( order_id . '_' . amount . '_' . reason )，
     *   解決了 v2.39.0 的 retry 不穩問題。但這留下 edge case：
     *     若同一張單需要做兩次「同金額、同原因」的合法部分退款（例如員工分兩次操作、
     *     或對帳系統重新觸發），會被誤判成同一筆 retry，重用同一個 refund_order_id，
     *     第二次合法退款被街口拒絕（duplicate refund_order_id）。
     *
     *   修正策略：引入 caller-supplied refund_request_id 作為主 idempotency key。
     *     - $context['refund_request_id'] 由上層 handler 傳入（YSRefundHandler 每次
     *       generate UUID；caller 可選擇複用以表達「真正的 retry」）。
     *     - 主路徑 signature = md5( order_id . '_request_' . refund_request_id )
     *     - 沒帶 refund_request_id 的 legacy caller 走 fallback：
     *       signature = md5( order_id . '_legacy_' . amount . '_' . reason )
     *       行為與 v2.39.1 完全一致，向下相容無破壞。
     *
     * v2.41.0 修正（高風險，已在 v2.39.1 完成）：
     *   v2.39.0 用 count(refund_history) 做 signature → 同次重試在不同時間點算出
     *   不同 signature → 找不到既有 entry → 重用失敗 → 產生新 refund_order_id →
     *   街口執行第二次扣款 → 退兩次錢。已改用穩定輸入。
     *
     * v2.38.1 既有行為保留：
     *   - 多次部分退款支援：refund history 存於 array `_ys_jkopay_refunds`
     *   - 向下相容 v2.38.0 留下的 single value `_ys_jkopay_refund_id`
     *
     * @param int    $order_id YS 訂單 ID
     * @param float  $amount   退款金額（元）
     * @param string $reason   退款原因（fallback 路徑會混入 signature）
     * @param array  $context  v2.39.2+；context['refund_request_id'] 為主 idempotency key
     */
    /**
     * 自動金流退款能力宣告（core v2.56.4 退款能力協定）——本閘道具真實
     * 退款 API（process_refund 打 API），宣告 true 讓 core 直接呼叫、
     * 後台不顯示「訂單退款≠金流退款」警示。
     */
    public function supports_gateway_refund(): bool {
        return true;
    }

    public function process_refund( int $order_id, float $amount, string $reason = '', array $context = [] ): array {
        // pre-send 業務拒絕（金流未動）→ outcome=rejected_terminal（可安全重試）。
        //         字面值＝與 core YSRefundHandler::REFUND_OUTCOME_* 契約一致。
        $order = YSOrder::find( $order_id );
        if ( ! $order ) {
            return [ 'success' => false, 'outcome' => 'rejected_terminal', 'message' => '訂單不存在。' ];
        }

        $payment_detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true ) ?: [];
        // 退款只認實際付款成功的號碼（沒有付款紀錄的舊單才用目前嘗試的號碼），
        // 絕不退回商城單號——重付後商城單號可能從來不是街口收款的號碼。
        $platform_id    = self::refund_platform_order_id( $payment_detail );

        if ( '' === $platform_id ) {
            return [ 'success' => false, 'outcome' => 'rejected_terminal', 'message' => '找不到街口對應的訂單編號。' ];
        }

        // 退款金額照商店進位設定取整（與送單同一個進位函式，照 Core PAYUNi 退款的寫法）；取整後不到 1 元不送。
        $refund_amount = YSJkopayPaymentAttempt::charge_amount( $amount );
        if ( null === $refund_amount ) {
            return [ 'success' => false, 'outcome' => 'rejected_terminal', 'message' => '退款金額不正確。' ];
        }

        // ── 讀取既有退款歷史 ──
        $refund_history = $payment_detail['_ys_jkopay_refunds'] ?? [];
        if ( ! is_array( $refund_history ) ) {
            $refund_history = [];
        }

        // ── 向下相容 v2.38.0：把舊的 single value `_ys_jkopay_refund_id` 升級到 array ──
        if ( isset( $payment_detail['_ys_jkopay_refund_id'] ) && empty( $refund_history ) ) {
            $legacy_id = (string) $payment_detail['_ys_jkopay_refund_id'];
            if ( '' !== $legacy_id ) {
                $refund_history[] = [
                    'refund_order_id' => $legacy_id,
                    'amount'          => 0,                  // unknown legacy
                    'reason'          => '',
                    'signature'       => 'legacy_v2380',
                    'requested_at'    => null,
                ];
            }
        }

        // ── v2.39.2：caller-supplied refund_request_id 為主 idempotency key ──
        // 主路徑：context['refund_request_id'] 由上層 YSRefundHandler 提供（每次呼叫
        // generate 唯一 UUID；若 caller 想表達「真正的 retry」可複用同一 ID）。
        // Fallback 路徑：未帶 refund_request_id 的 legacy caller 走 v2.39.1 行為，
        //                 amount + reason 作為 signature 來源（同 amount/reason 仍會
        //                 被視為 retry — 這是已知 v2.39.1 limitation，但向下相容無破壞）。
        $refund_request_id = isset( $context['refund_request_id'] )
            ? (string) $context['refund_request_id']
            : '';

        if ( '' !== $refund_request_id ) {
            // 主路徑：穩定 + 區分新退款
            $signature_input = $order_id . '_request_' . $refund_request_id;
        } else {
            // Fallback：v2.39.1 行為（amount + reason）
            $signature_input = $order_id . '_legacy_' . $refund_amount . '_' . $reason;
        }
        $refund_signature = md5( $signature_input );

        // 如果 history 中已有同 signature → 是重試 → 重用既有 refund_order_id
        $reused          = false;
        $refund_order_id = '';
        foreach ( $refund_history as $entry ) {
            if ( ( $entry['signature'] ?? '' ) === $refund_signature ) {
                $refund_order_id = (string) ( $entry['refund_order_id'] ?? '' );
                if ( '' !== $refund_order_id ) {
                    $reused = true;
                    break;
                }
            }
        }

        // 退款上限＝街口實收減已退（參考 Core PAYUNi 的 core_refunded：已退照進位設定取整、扣掉沒有經過金流的人工記錄）。
        // 小數訂單送出時取整，實收和訂單金額可能差不到 1 元，所以用實收、不用訂單金額。
        // 只擋新的退款（重送沿用既有 refund_order_id，街口自己去重）；判不出實收時不另設上限，由 Core 核。
        $paid = YSJkopayPaymentAttempt::paid_amount( $payment_detail, $order->total ?? null );
        if ( ! $reused && null !== $paid ) {
            $refunded = self::refunded_through_gateway( $order );
            $left     = max( 0, $paid - $refunded );
            if ( $refund_amount > $left ) {
                return [
                    'success' => false,
                    'outcome' => 'rejected_terminal',
                    'message' => sprintf(
                        '退款金額（$%s）超過街口實收可退金額（$%s；實收 $%s，已退 $%s）。',
                        number_format( $refund_amount ),
                        number_format( $left ),
                        number_format( $paid ),
                        number_format( $refunded )
                    ),
                ];
            }
        }

        // 新一筆退款 → 產生新的 refund_order_id 並寫入 history
        if ( ! $reused ) {
            // v2.39.2：把 UUID 內的 dash 拿掉再 substr，確保 32-char 限制下仍有充足
            // 唯一性（去 dash 後 32 hex chars 提供 ~10^38 collision space）。
            $uuid_no_dash    = str_replace( '-', '', wp_generate_uuid4() );
            $refund_order_id = substr( 'YS' . $order_id . 'R' . $uuid_no_dash, 0, 32 );
            $refund_history[] = [
                'refund_order_id'   => $refund_order_id,
                'amount'            => $refund_amount,
                'reason'            => $reason,
                'refund_request_id' => $refund_request_id,
                'signature'         => $refund_signature,
                'requested_at'      => current_time( 'mysql' ),
            ];
            $payment_detail['_ys_jkopay_refunds'] = $refund_history;
            // 也保留舊欄位最近一次值，避免外部讀舊 key 找不到（只是 informational mirror）
            $payment_detail['_ys_jkopay_refund_id'] = $refund_order_id;
            // v2.56.4：refund_order_id 是對街口的冪等憑證，落盤
            // 失敗絕不可送出——否則 crash 後 retry 會產生新 refund_order_id 再送一次
            // ＝重複退款。寫入失敗＝金流未動，中止讓 caller 安全重試。
            if ( ! YSOrder::update( (int) $order_id, [
                'payment_detail' => wp_json_encode( $payment_detail ),
            ] ) ) {
                YSLogger::error( 'jkopay', '退款 refund_order_id 持久化失敗，已中止（未送出退款請求）', [
                    'order_id'        => $order_id,
                    'refund_order_id' => $refund_order_id,
                ] );
                return [
                    'success' => false,
                    'outcome' => 'rejected_terminal',
                    'message' => '退款請求無法持久化（冪等憑證寫入失敗），已中止；未送出街口退款請求，請重試。',
                ];
            }
        }

        $result = $this->get_client()->refund( $platform_id, $refund_order_id, $refund_amount );

        if ( $result['success'] ) {
            YSLogger::info( 'jkopay', '退款成功', [
                'order_id'          => $order_id,
                'refund_order_id'   => $refund_order_id,
                'refund_amount'     => $refund_amount,
                'refund_request_id' => $refund_request_id,
                'reused'            => $reused,
            ] );
            return [
                'success'         => true,
                'transaction_id'  => $refund_order_id,
                'refund_order_id' => $refund_order_id,
                'message'         => '街口支付退款成功。',
            ];
        }

        // 依 client 的 indeterminate 旗標組 typed outcome——傳輸/非 2xx 不確定→
        // indeterminate（core 凍結、禁重送）；明確拒絕（result≠000）→rejected_terminal（可重試）。
        // 字面值＝與 core YSRefundHandler::REFUND_OUTCOME_* 契約一致。
        $refund_outcome = ! empty( $result['indeterminate'] ) ? 'indeterminate' : 'rejected_terminal';
        YSLogger::error( 'jkopay', '退款失敗', [
            'order_id' => $order_id,
            'outcome'  => $refund_outcome,
            'message'  => $result['message'],
        ] );
        return [
            'success' => false,
            'outcome' => $refund_outcome,
            'message' => $result['message'] ?: '街口支付退款失敗。',
        ];
    }

    // =========================================================================
    // 工具
    // =========================================================================

    /**
     * Entry 失敗時街口那邊是否可能已有交易。
     *
     * @param array<string,mixed> $result client 回傳
     */
    private static function indeterminate_entry_failure( array $result ): bool {
        if ( ! array_key_exists( 'indeterminate', $result ) || false !== $result['indeterminate'] ) {
            return true;
        }
        $data = is_array( $result['data'] ?? null ) ? $result['data'] : [];
        $code = is_scalar( $data['result'] ?? null ) ? (string) $data['result'] : '';
        if ( in_array( $code, self::ENTRY_INDETERMINATE_RESULTS, true ) ) {
            return true;
        }
        if ( '200' !== $code ) {
            return false;
        }
        // 文件的訊息欄是 message；client 既有寫法讀 code_msg，兩個都看。
        foreach ( [ 'message', 'code_msg' ] as $field ) {
            $message = is_scalar( $data[ $field ] ?? null ) ? (string) $data[ $field ] : '';
            if ( false !== stripos( $message, 'used as entry' ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * 退款用的街口號碼——付款成功的號碼優先，其次是目前嘗試綁定的號碼；都沒有回空字串。
     *
     * @param array<string,mixed> $payment_detail
     */
    private static function refund_platform_order_id( array $payment_detail ): string {
        foreach ( [ YSJkopayPaymentAttempt::PAID_NUMBER_KEY, YSJkopayPaymentAttempt::NUMBER_KEY ] as $key ) {
            $value = $payment_detail[ $key ] ?? null;
            if ( is_string( $value ) && '' !== $value ) {
                return $value;
            }
        }

        return '';
    }

    /**
     * 已經由金流退掉的金額（整數元）：Core 有 YSRefundChannel::provider_baseline()（3.0.2 起）就用它——訂單已退照商店進位設定取整、
     * 扣掉沒有經過金流的人工記錄，與 Core PAYUNi 退款用的基準相同；舊 Core 用訂單已退金額照同一個進位函式取整。
     */
    private static function refunded_through_gateway( object $order ): int {
        if ( method_exists( YSPriceHelper::class, 'round' )
            && class_exists( YSRefundChannel::class )
            && method_exists( YSRefundChannel::class, 'provider_baseline' ) ) {
            return max( 0, (int) YSRefundChannel::provider_baseline( $order ) );
        }
        $refunded = is_numeric( $order->refunded_amount ?? null ) ? (float) $order->refunded_amount : 0.0;

        return YSJkopayPaymentAttempt::round_whole( $refunded );
    }

    /**
     * 取得 webhook callback URL（給管理員 UI 與 entry payload 共用）
     */
    public static function get_callback_url(): string {
        return rest_url( 'ys-ecommerce-headless/v1/payment/jkopay/callback' );
    }

    /**
     * 取得扣款前確認端點 URL（Entry 的 confirm_url）
     */
    public static function get_confirm_url(): string {
        return rest_url( 'ys-ecommerce-headless/v1/payment/jkopay/confirm' );
    }

    /**
     * 取得後台設定頁網址
     */
    public function get_settings_url(): string {
        return admin_url( 'admin.php?page=ys-provider-jkopay' );
    }
}
