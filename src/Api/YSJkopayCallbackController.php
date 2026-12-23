<?php
/**
 * 街口支付 Webhook REST 端點
 *
 * 路由：POST /wp-json/ys-ecommerce-headless/v1/payment/jkopay/callback
 *       POST /wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm（扣款前確認，見 handle_confirm()）
 *
 * 安全鏈（v2.39.7 重排；之後拿掉驗章通過後的計次）：
 *   0. 路由 permission_callback：只做 body 上限、Content-Type、IP 允許清單，不依次數拒絕
 *      （這一層還不能驗章，依次數擋會連驗章通過的街口重送一起擋）
 *   1. IP allowlist（YSWebhookGuard，可選）
 *   2. 必要欄位存在（digest header + body）
 *   3. Body size cap（防 memory exhaustion DoS — cheap）
 *   4. HMAC 簽章驗證 FIRST（hash_equals — timing safe，~1ms）
 *      → 失敗：進失敗桶（10/min/IP），超過回 429，否則回 401；計次本身出錯也回 429（只影響沒通過驗章的請求）
 *      → 通過：從不計次、從不因次數被擋（金流通知不准時間鎖／冷卻）
 *      第 2、3 步的格式錯誤（缺 body 或 digest、body 太大）也進同一個失敗桶。
 *   5. 依核心索引找回已存的付款。升級前號碼只用內嵌訂單 ID 或完全相同的商城單號查找：
 *      讀取失敗回 500 讓街口重送；查詢成功但沒有這張單時，付款成功（0）回 500 並記 CRITICAL（成功款要能留下紀錄），
 *      其他狀態回 200
 *   6. 委由 YSJkopayWebhookHandler 做付款嘗試歸屬 + lifecycle 推進
 *      （重送的冪等由 Core lifecycle 的狀態＋明細 CAS 保證，
 *       不在 callback 層用 replay guard，避免擋掉街口的合法重試）
 *
 * 為什麼 HMAC 在 rate limit 之前？
 *   v2.39.6 把 rate limit 設成 60/min/IP（pre-HMAC）+ 300/min/IP（post-HMAC）。
 *   但只要 pre-HMAC 60/min 被擋住，post-HMAC burst 300/min 永遠進不來。
 *   街口在 12 次重試 burst 中會撞到 60/min 上限導致 verified callback 被擋。
 *   解：HMAC 失敗才是真正的 spam 訊號，先 HMAC 再判 rate limit bucket。
 *   之後驗章通過的 300/min burst 也拿掉——已收款的通知不能因為次數被擋。
 *
 * 狀態只認官方四個碼（0、100、101、102；整數或完全相同的字串，見 YSJkopayStatus）：
 * "00"、"0.0"、"abc" 之類的值不得被轉成 0（付款成功），一律回 422。
 *
 * 入帳完成（含冪等）、帳本或訂單紀錄已寫入，或 handler 明確回「不可重試」（retryable 嚴格為 false）
 * 才回 HTTP 200 + `{ "result": "000" }`；其餘（落盤失敗、例外、結果格式不對、說不清）一律回 500，
 * 讓街口合法重送；付款成功通知寫不進訂單或帳本時 handler 另記 CRITICAL log。簽章、格式等既有拒絕回應維持原樣。
 *
 * @package YangSheep\Ecommerce\Api
 * @since   2.38.0
 */

namespace YangSheep\YSCartJkopay\Api;

defined( 'ABSPATH' ) || exit;

use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayClient;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentAttempt;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayStatus;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Security\YSRateLimiter;
use YangSheep\Ecommerce\Security\YSWebhookGuard;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
use YangSheep\Ecommerce\Utils\YSLogger;

class YSJkopayCallbackController {

    /** REST namespace（與 Storefront 共用） */
    public const REST_NAMESPACE = 'ys-ecommerce-headless/v1';

    /**
     * 付款通知的失敗桶（v2.39.7 起的 strict bucket，anti-bruteforce / anti-spam）。
     *
     * 只有驗章失敗與驗章前的格式錯誤（缺 body 或 digest、body 太大）計次；預設 10/min/IP，
     * 超過回 429。可透過 ys_ec_jkopay_invalid_hmac_rate_limit／_window filter 調整。
     * 驗章通過的通知從不計次（原本的 verified burst bucket 已拿掉）。
     */
    private const RATE_LIMIT_KEY_INVALID = 'jkopay_callback_invalid_hmac';

    /**
     * 扣款前確認的失敗桶：只有格式錯誤（body 空的或太大、不是 JSON、沒有或不合格的 platform_order_id）計次，
     * 上限與付款通知的失敗桶相同。格式正確的確認請求從不計次：確認被擋＝街口不扣款＝顧客付不了款。
     */
    private const RATE_LIMIT_KEY_CONFIRM_INVALID = 'jkopay_confirm_invalid_request';

    /**
     * v2.39.7：body size cap（防 memory exhaustion DoS）。
     *
     * 街口正常 callback payload < 4KB；64KB 已經非常寬鬆。
     * 在 HMAC 之前檢查（cheap = strlen），不讓 attacker 用大 body 拖垮 HMAC 計算。
     */
    private const MAX_BODY_BYTES = 65536;

    /** Webhook context（IP allowlist filter 共用名稱） */
    private const REPLAY_CONTEXT = 'jkopay_webhook';

    /** lookup_order() 的三種結果：查到、查詢成功但沒有這張單、讀取失敗（查詢錯誤、連線中斷或例外）。 */
    private const LOOKUP_FOUND   = 'found';
    private const LOOKUP_MISSING = 'missing';
    private const LOOKUP_ERROR   = 'error';

    /** 保留值，目前沒有地方會產生：Core 3.0.4 的正常流程在訂單寫入提交（COMMIT）之後才送去付款，通知不會碰到建立中的訂單。不接進回應分支。 */
    public const LOOKUP_BUILDING = 'building';

    /** 扣款前確認的 body 上限：官方只帶 `{"platform_order_id":"…"}`（號碼最長 60 字）。 */
    private const MAX_CONFIRM_BODY_BYTES = 4096;

    /**
     * 註冊 REST routes（給 YSRestBootstrap::register_routes() 呼叫）
     */
    public static function register_routes(): void {
        register_rest_route( self::REST_NAMESPACE, '/payment/jkopay/callback', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'handle_callback' ],
            'permission_callback' => [ __CLASS__, 'callback_permission' ],
        ] );
        // Entry 的 confirm_url，街口在顧客輸入密碼後、扣款前呼叫。
        register_rest_route( self::REST_NAMESPACE, '/payment/jkopay/confirm', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'handle_confirm' ],
            'permission_callback' => [ __CLASS__, 'confirm_permission' ],
        ] );
    }

    /**
     * 扣款前確認的前置防護：body 上限、IP 允許清單（與付款通知同一個 context，店家設的街口 IP 清單一併適用）。
     *
     * 不限 Content-Type：官方文件沒寫街口確認請求的 Content-Type，這一道擋錯就等於街口不扣款。
     * 不依次數拒絕：這一層分不出合法請求，次數只在 handle_confirm() 的格式錯誤計（確認失敗桶）。
     */
    public static function confirm_permission( \WP_REST_Request $request ) {
        if ( ! class_exists( YSInboundPermission::class ) ) {
            return true;
        }
        if ( ! self::core_defers_rate_limit() ) {
            return self::legacy_permission( $request, self::MAX_CONFIRM_BODY_BYTES, [] );
        }

        $callback = YSInboundPermission::build( self::REPLAY_CONTEXT, [
            'body_max_bytes'                      => self::MAX_CONFIRM_BODY_BYTES,
            'rate_limit_failed_verification_only' => true,
            'allowed_types'                       => [],
        ] );
        return $callback( $request );
    }

    /**
     * 扣款前確認（confirm_url，參考既有 Woo 街口外掛的做法）。
     *
     * 官方規格：街口 POST `{"platform_order_id":"…"}`，商店回 `{"valid": true}` 才扣款；連線逾時 5 秒、讀取逾時 10 秒、重試 3 次。
     * 官方文件沒有替這個請求定義簽章，既有做法也不驗；這裡只讀不寫，回答「這個編號現在付款會不會入帳」
     * （YSJkopayPaymentAttempt::confirm_decision()）。入帳仍只認付款通知的驗章與 Core CAS。
     *
     *   - 讀取訂單失敗（查詢錯誤或例外）、判斷時丟例外：回 valid=true，不因為本站暫時讀不到就擋下顧客付款
     *     （不卡收單；付款成功通知仍會照歸屬與金額核對，不符就記遲到付款）。
     *   - 查詢成功但沒有這張單：valid=false。
     *   - body 不是 JSON、沒有或不合格的 platform_order_id：HTTP 400、valid=false；這類格式錯誤計入確認失敗桶，
     *     超過上限回 HTTP 429、valid=false。格式正確的請求從不計次。
     */
    public static function handle_confirm( \WP_REST_Request $request ): \WP_REST_Response {
        $body = (string) $request->get_body();
        if ( '' === $body || strlen( $body ) > self::MAX_CONFIRM_BODY_BYTES ) {
            YSLogger::warning( 'jkopay_confirm', '扣款前確認的 body 是空的或太大', [ 'size' => strlen( $body ) ] );
            return self::reply_confirm( false, self::over_failure_limit( self::RATE_LIMIT_KEY_CONFIRM_INVALID, 'jkopay_confirm' ) ? 429 : 400 );
        }

        $payload = json_decode( $body, true );
        $number  = is_array( $payload ) && is_string( $payload['platform_order_id'] ?? null ) ? $payload['platform_order_id'] : '';
        if ( '' === $number || strlen( $number ) > 60 || 1 === preg_match( '/[\x00-\x1F\x7F,]/', $number ) ) {
            YSLogger::warning( 'jkopay_confirm', '扣款前確認缺少或無效的 platform_order_id' );
            return self::reply_confirm( false, self::over_failure_limit( self::RATE_LIMIT_KEY_CONFIRM_INVALID, 'jkopay_confirm' ) ? 429 : 400 );
        }

        $parsed_order_id = YSJkopayPaymentAttempt::parse_order_id( $number );
        $lookup          = self::lookup_order( $number, $parsed_order_id );
        if ( self::LOOKUP_ERROR === $lookup['state'] ) {
            YSLogger::error( 'jkopay_confirm', '扣款前確認讀取訂單失敗，照常放行（入帳仍由付款通知核對）', [
                'platform_order_id' => $number,
                'parsed_order_id'   => $parsed_order_id,
                'reason'            => $lookup['reason'],
            ] );
            return self::reply_confirm( true );
        }
        if ( self::LOOKUP_FOUND !== $lookup['state'] ) {
            YSLogger::warning( 'jkopay_confirm', '扣款前確認找不到對應訂單，回覆不可扣款', [
                'platform_order_id' => $number,
                'parsed_order_id'   => $parsed_order_id,
            ] );
            return self::reply_confirm( false );
        }

        $order_id = (int) $lookup['order']->id;
        try {
            $decision = YSJkopayPaymentAttempt::confirm_decision( $order_id, $number, $lookup['order'] );
        } catch ( \Throwable $error ) {
            unset( $error );
            YSLogger::error( 'jkopay_confirm', '扣款前確認判斷時發生例外，照常放行（入帳仍由付款通知核對）', [
                'order_id'          => $order_id,
                'platform_order_id' => $number,
            ] );
            return self::reply_confirm( true );
        }

        $valid = YSJkopayPaymentAttempt::CONFIRM_PAYABLE === $decision;
        if ( $valid ) {
            YSLogger::info( 'jkopay_confirm', '扣款前確認：可以扣款', [
                'order_id'          => $order_id,
                'platform_order_id' => $number,
            ] );
        } else {
            YSLogger::warning( 'jkopay_confirm', '扣款前確認：回覆不可扣款', [
                'order_id'          => $order_id,
                'platform_order_id' => $number,
                'reason'            => $decision,
            ] );
        }

        return self::reply_confirm( $valid );
    }

    /**
     * 付款通知的前置防護：body 上限、Content-Type、IP 允許清單。
     *
     * 不依次數拒絕（金流通知不准時間鎖／冷卻）：這一層還不能驗章，在這裡計次會連
     * 驗章通過的街口重送一起擋。次數只在 handle_callback() 驗章失敗或驗章前格式錯誤時計（失敗桶）。
     */
    public static function callback_permission( \WP_REST_Request $request ) {
        if ( ! class_exists( YSInboundPermission::class ) ) {
            return true;
        }
        if ( ! self::core_defers_rate_limit() ) {
            return self::legacy_permission( $request, self::MAX_BODY_BYTES, [ 'application/json', 'text/plain' ] );
        }

        $callback = YSInboundPermission::build( self::REPLAY_CONTEXT, [
            'body_max_bytes'                      => self::MAX_BODY_BYTES,
            'rate_limit_failed_verification_only' => true,
            'allowed_types'                       => [ 'application/json', 'text/plain' ],
        ] );
        return $callback( $request );
    }

    /**
     * Core 的 YSInboundPermission 能不能把限流留給驗章失敗（rate_limit_failed_verification_only，Core 3.0.2 起）。
     * 以 check_failed_verification() 是否存在判斷：兩者同一版加入。
     */
    private static function core_defers_rate_limit(): bool {
        return method_exists( YSInboundPermission::class, 'check_failed_verification' );
    }

    /**
     * 舊 Core（2.69.x）的 YSInboundPermission::build() 一定計次，改用與它相同的檢查、相同的錯誤碼與 HTTP 狀態，
     * 只是不計次：body 上限（413）、Content-Type（415，$allowed_types 空陣列＝不限）、IP 允許清單（403）。
     *
     * @param list<string> $allowed_types 小寫媒體類型。
     * @return true|\WP_Error
     */
    private static function legacy_permission( \WP_REST_Request $request, int $max_bytes, array $allowed_types ) {
        $body = (string) $request->get_body();
        if ( strlen( $body ) > $max_bytes ) {
            YSLogger::warning( 'inbound_permission', self::REPLAY_CONTEXT . ': body too large', [
                'size' => strlen( $body ),
                'max'  => $max_bytes,
            ] );
            return new \WP_Error( 'ys_ec_body_too_large', 'Request body is too large.', [ 'status' => 413 ] );
        }

        if ( [] !== $allowed_types ) {
            $content_type = self::content_type( $request );
            if ( '' === $content_type || ! in_array( $content_type, $allowed_types, true ) ) {
                YSLogger::warning( 'inbound_permission', self::REPLAY_CONTEXT . ': unsupported content type', [
                    'content_type' => $content_type,
                ] );
                return new \WP_Error( 'ys_ec_unsupported_media_type', 'Unsupported media type.', [ 'status' => 415 ] );
            }
        }

        if ( ! YSWebhookGuard::verify_ip( self::REPLAY_CONTEXT ) ) {
            return new \WP_Error( 'ys_ec_ip_blocked', 'IP not allowed.', [ 'status' => 403 ] );
        }

        return true;
    }

    /** 請求的媒體類型（小寫、不含參數），照 Core YSInboundPermission 的讀法。 */
    private static function content_type( \WP_REST_Request $request ): string {
        $parsed = method_exists( $request, 'get_content_type' ) ? $request->get_content_type() : null;
        $value  = is_array( $parsed ) ? strtolower( trim( (string) ( $parsed['value'] ?? '' ) ) ) : '';
        if ( '' !== $value ) {
            return $value;
        }

        $raw = strtolower( trim( (string) $request->get_header( 'content-type' ) ) );
        if ( '' === $raw ) {
            return '';
        }

        return trim( explode( ';', $raw, 2 )[0] );
    }

    /**
     * 失敗桶計次：只給驗章失敗與格式錯誤用，驗章通過或格式正確的請求從不呼叫這裡。
     * 回 true＝這次已超過上限（呼叫端回 429）。上限與窗口沿用 ys_ec_jkopay_invalid_hmac_rate_limit／_window。
     * 計次本身出錯（例如快取後端丟例外）時也回 true：只會拒絕這個沒通過驗章的請求，合法通知從不走到這裡。
     */
    private static function over_failure_limit( string $bucket, string $channel ): bool {
        $max    = (int) apply_filters( 'ys_ec_jkopay_invalid_hmac_rate_limit', 10 );
        $window = (int) apply_filters( 'ys_ec_jkopay_invalid_hmac_window', 60 );
        if ( $max < 1 ) {
            $max = 10;
        }
        if ( $window < 1 ) {
            $window = 60;
        }
        try {
            if ( YSRateLimiter::check( $bucket, $max, $window ) ) {
                return false;
            }
        } catch ( \Throwable $error ) {
            unset( $error );
            YSLogger::warning( $channel, '失敗桶計次出錯，拒絕這個沒通過驗章的請求', [ 'bucket' => $bucket ] );
            return true;
        }

        YSLogger::warning( $channel, '驗章失敗或格式錯誤的請求超過上限', [
            'bucket' => $bucket,
            'ip'     => YSRateLimiter::get_client_ip(),
            'max'    => $max,
            'window' => $window,
        ] );
        return true;
    }

    /**
     * 主要處理器
     *
     * v2.39.7 — HMAC-first ordering：
     *   先做 cheap defense（IP allowlist → body sanity → body cap → HMAC verify）。
     *   只有驗章失敗與驗章前的格式錯誤進失敗桶；驗章通過的通知從不計次、從不因次數被擋。
     */
    public static function handle_callback( \WP_REST_Request $request ): \WP_REST_Response {
        // ─── Step 1: IP allowlist（可選；管理員未設定 filter 時預設放行）───
        if ( ! YSWebhookGuard::verify_ip( self::REPLAY_CONTEXT ) ) {
            return self::reply_error( 'IP not allowed', 403 );
        }

        $body   = (string) $request->get_body();
        $digest = (string) $request->get_header( 'digest' );

        // ─── Step 2: Body / digest 必填（cheap header check）───
        // 驗章前的格式錯誤：街口的合法通知一定帶 body 與 digest，計入失敗桶。
        if ( '' === $body || '' === $digest ) {
            YSLogger::warning( 'jkopay_webhook', '缺少 body 或 digest 標頭', [
                'has_body'   => '' !== $body,
                'has_digest' => '' !== $digest,
            ] );
            return self::reject_unverified( 'Missing body or digest', 400 );
        }

        // ─── Step 3: Body size cap（cheap strlen，防 HMAC 計算成本被大 body 拖垮）───
        if ( strlen( $body ) > self::MAX_BODY_BYTES ) {
            YSLogger::warning( 'jkopay_webhook', 'Body too large', [
                'size' => strlen( $body ),
                'cap'  => self::MAX_BODY_BYTES,
            ] );
            return self::reject_unverified( 'Body too large', 413 );
        }

        // ─── Step 4: Gateway 設定檢查（沒設定就無法 verify）───
        $client = new YSJkopayClient();
        if ( ! $client->is_configured() ) {
            YSLogger::error( 'jkopay_webhook', '收到 webhook 但設定不完整，拒絕' );
            return self::reply_error( 'Gateway not configured', 503 );
        }

        // ─── Step 5: HMAC 驗章 FIRST（hash_equals — timing safe，~1ms）───
        // 注意：不要在 verify 之前做任何 expensive state read（DB query、order lookup），
        //       否則 attacker 可以用 invalid HMAC 觸發 expensive query → DoS。
        $is_valid_hmac = $client->verify_signature( $body, $digest );

        if ( ! $is_valid_hmac ) {
            // ─── Step 5a: HMAC 失敗 → 失敗桶（anti-bruteforce），預設 10/min/IP，超過回 429 ───
            $response = self::reject_unverified( 'Invalid signature', 401 );
            if ( 401 === $response->get_status() ) {
                YSLogger::error( 'jkopay_webhook', 'HMAC 驗證失敗', [
                    'ip' => YSRateLimiter::get_client_ip(),
                ] );
            }
            return $response;
        }

        // ─── Step 5b：驗章通過 → 不計次、不因次數擋 ───
        // 原本這裡有 300/min/IP 的 verified burst bucket；已收款的通知被它擋下＝錢收了卻沒入帳，
        // 違反「金流通知不准時間鎖／冷卻」。之後的格式錯誤（壞 JSON 等）也不計次：簽章對的請求只會來自街口。

        // ─── Step 6: 解析 payload ───
        // v2.38.0 hotfix：原本在這裡呼叫 YSWebhookGuard::check_replay() 攔截重複 digest，
        // 但街口在沒收到 200 reply 時會合法重試最多 12 次（2^n 退避）。
        // 同 body = 同 digest → 重放守衛會把合法重試誤判為攻擊 → 街口反覆重試到放棄
        // → 訂單狀態最終卡住。
        // 解法：移除 callback 端的 replay guard，idempotency 改由 handler 交給
        // Core lifecycle 的狀態＋明細 CAS（重送得到 idempotent_noop，見 YSJkopayWebhookHandler）。
        // 仍保留所有其他安全檢查：HMAC 驗章、驗章失敗的失敗桶、IP allowlist、body length。

        $payload = json_decode( $body, true );
        if ( ! is_array( $payload ) ) {
            YSLogger::warning( 'jkopay_webhook', 'JSON 解析失敗' );
            return self::reply_error( 'Invalid JSON', 400 );
        }

        // v2.38.1：街口真實 callback payload 為 `{ "transaction": { ... } }` 巢狀結構，
        // 必要欄位（platform_order_id / status / tradeNo）皆在 transaction 物件內。
        $transaction = $payload['transaction'] ?? null;
        if ( ! is_array( $transaction ) ) {
            YSLogger::warning( 'jkopay_webhook', '缺少 transaction 物件', [
                'top_level_keys' => array_keys( $payload ),
            ] );
            return self::reply_error( 'Missing transaction object', 422 );
        }

        // 號碼只認 transaction.platform_order_id（不再從 extra_info 退回商城單號）；
        // 狀態只認官方四個碼（整數或完全相同的字串），"00"、"abc" 之類的值不得被轉成 0（付款成功）。
        $platform_order_id = is_string( $transaction['platform_order_id'] ?? null ) ? $transaction['platform_order_id'] : '';
        $status            = YSJkopayStatus::parse( $transaction['status'] ?? null );
        $trade_no          = is_scalar( $transaction['tradeNo'] ?? null ) ? (string) $transaction['tradeNo'] : '';

        if ( '' === $platform_order_id || strlen( $platform_order_id ) > 60 || 1 === preg_match( '/[\x00-\x1F\x7F,]/', $platform_order_id ) ) {
            YSLogger::warning( 'jkopay_webhook', '缺少或無效的 platform_order_id' );
            return self::reply_error( 'Missing platform_order_id', 400 );
        }

        if ( null === $status ) {
            YSLogger::warning( 'jkopay_webhook', '缺少或無效的 status 欄位', [
                'platform_order_id' => $platform_order_id,
            ] );
            return self::reply_error( 'Missing status', 422 );
        }

        // ─── Step 7: 找訂單 ───
        // 有內嵌 ID 的舊號可直接定位。其他號碼用實際存下的資料定位，再由結算核對當前嘗試。
        // 讀取失敗（查詢錯誤、連線中斷或例外）和「查詢成功但沒有這張單」分開處理，讀取失敗回 500 讓街口重送。
        $parsed_order_id = YSJkopayPaymentAttempt::parse_order_id( $platform_order_id );
        $lookup          = self::lookup_order( $platform_order_id, $parsed_order_id );
        if ( self::LOOKUP_ERROR === $lookup['state'] ) {
            // 街口重送用完時這則 log 是唯一的痕跡，補上有界的交易序號、狀態、金額。
            YSLogger::error( 'jkopay_webhook', '讀取訂單失敗，等待街口重送', self::bounded_facts( $platform_order_id, $trade_no, $transaction ) + [
                'parsed_order_id' => $parsed_order_id,
                'reason'          => $lookup['reason'],
                'status'          => $status,
            ] );
            return self::reply_error( 'Order lookup temporarily failed', 500 );
        }
        if ( self::LOOKUP_FOUND !== $lookup['state'] ) {
            YSLogger::warning( 'jkopay_webhook', '找不到對應訂單', [
                'platform_order_id' => substr( $platform_order_id, 0, 64 ),
                'reason'            => $lookup['reason'],
                'status'            => $status,
            ] );
            if ( 0 === $status ) {
                // 付款成功通知找不到訂單：街口那邊已經收了錢，這裡卻留不下任何訂單紀錄。
                // 記 CRITICAL 並回 500 讓街口重送（約 12 次），重送期間訂單讀得到就照常入帳。
                // 只記有界的純量，不記簽章、原始 body 或任何金鑰。
                YSLogger::error( 'jkopay_webhook', 'CRITICAL: 街口付款成功通知找不到對應訂單，要求重送；請人工核對街口交易', self::bounded_facts( $platform_order_id, $trade_no, $transaction ) + [
                    'parsed_order_id' => $parsed_order_id,
                    'reason'          => $lookup['reason'],
                    'status'          => $status,
                ] );
                return self::reply_error( 'Payment observation cannot be recorded', 500 );
            }
            // 查詢成功、確定沒有這張單、也不是付款成功：回 200 — 避免街口因為「找不到訂單」一直重試
            return self::reply_success( 'order not found, no retry' );
        }
        $order = $lookup['order'];

        // ─── Step 8: 委由 handler 推進 ───
        // v2.38.1：把扁平化過的關鍵欄位 + 完整 transaction 物件一起傳，
        // handler 可以直接用 status/tradeNo，也保留巢狀資料供未來擴充。
        $handler_payload = [
            'tradeNo'           => $trade_no,
            'status'            => $status,
            'platform_order_id' => $platform_order_id,
            'transaction'       => $transaction,
            // 為了讓 handler::build_detail_dto 取得 result/code_msg，仍保留 top-level 欄位
            'result'            => (string) ( $payload['result']   ?? '' ),
            'code_msg'          => (string) ( $payload['code_msg'] ?? '' ),
        ];

        try {
            $result = YSJkopayWebhookHandler::handle( (int) $order->id, $handler_payload );
        } catch ( \Throwable $error ) {
            YSLogger::error( 'jkopay_webhook', 'CRITICAL: 街口通知處理中斷，等待合法重送', [ 'order_id' => (int) $order->id ] );
            return self::reply_error( 'Payment settlement temporarily failed', 500 );
        }

        // 官方 Entry API result_url：成功回 HTTP 200；失敗使用供方既有重送機制。
        // 只有 handler 明確回 retryable=false（已入帳、冪等、已記帳、舊嘗試的非付款通知、不認得的號碼）才回 200；
        // 缺 retryable、非布林或為 true 一律回 500，讓街口重送。
        if ( ! is_array( $result ) || ( empty( $result['success'] ) && false !== ( $result['retryable'] ?? true ) ) ) {
            return self::reply_error( 'Payment settlement temporarily failed', 500 );
        }

        YSLogger::info( 'jkopay_webhook', 'webhook 流程完成', [
            'order_id' => (int) $order->id,
            'action'   => $result['action'] ?? '',
        ] );

        return self::reply_success( (string) ( $result['action'] ?? 'ok' ) );
    }

    /**
     * 讀單：分清「查到」「查詢成功但沒有這張單」「讀取失敗」。
     *
     * YSOrder::find()／find_by_number() 查詢失敗時一樣回 null，只有 $wpdb->last_error 分得出來；
     * 這裡照 Core YSPaymentDetailStore 讀訂單列的做法：先 forget 模型層快取（快取可能存著上一次讀到的 null），
     * 清掉 last_error，查詢，查完看 last_error；查前、查後都核連線（ready 為 false＝讀取失敗）。
     * 丟例外也算讀取失敗。錯誤原文不往外傳（可能含 SQL）。
     * 離線替身若沒宣告 ready／last_error（也沒有魔術存取），就不讀不寫該屬性。
     *
     * @return array{state:string, order:?object, reason:string}
     */
    private static function lookup_order( string $platform_order_id, int $parsed_order_id ): array {
        if ( $parsed_order_id <= 0 && YSJkopayPaymentAttempt::is_modern( $platform_order_id ) ) {
            // 新格式號碼卻解析不出訂單 ID：不查、不退回商城單號。
            return [ 'state' => self::LOOKUP_MISSING, 'order' => null, 'reason' => 'unparsable_number' ];
        }

        $indexed_core = is_callable( [ YSPaymentMerchantTradeNo::class, 'index_issued_reference' ] );
        if ( $indexed_core ) {
            $indexed = YSPaymentMerchantTradeNo::find_issued_order( 'jkopay', $platform_order_id );
            if ( 'found' === $indexed['state'] && is_object( $indexed['order'] ) ) {
                $order = $indexed['order'];
                $raw = $order->payment_detail ?? null;
                $detail = is_array( $raw ) ? $raw : json_decode( (string) ( $raw ?? '' ), true );
                $issued = is_array( $detail[ YSJkopayPaymentAttempt::ISSUED_KEY ] ?? null ) ? $detail[ YSJkopayPaymentAttempt::ISSUED_KEY ] : [];
                if ( $platform_order_id === ( $detail[ YSJkopayPaymentAttempt::NUMBER_KEY ] ?? null ) || in_array( $platform_order_id, $issued, true ) ) {
                    return [ 'state' => self::LOOKUP_FOUND, 'order' => $order, 'reason' => '' ];
                }
                return [ 'state' => self::LOOKUP_MISSING, 'order' => null, 'reason' => 'unbound_number' ];
            }
            if ( 'missing' !== $indexed['state'] ) {
                return [ 'state' => self::LOOKUP_ERROR, 'order' => null, 'reason' => $indexed['error'] ?? 'reference_index_unavailable' ];
            }
        }

        global $wpdb;
        $db          = is_object( $wpdb ) ? $wpdb : null;
        $read_ready  = null !== $db && ( property_exists( $db, 'ready' ) || method_exists( $db, '__get' ) );
        $read_error  = null !== $db && ( property_exists( $db, 'last_error' ) || method_exists( $db, '__get' ) );
        $clear_error = null !== $db && ( property_exists( $db, 'last_error' ) || method_exists( $db, '__set' ) );

        if ( $read_ready && false === $db->ready ) {
            return [ 'state' => self::LOOKUP_ERROR, 'order' => null, 'reason' => 'connection' ];
        }
        try {
            if ( $parsed_order_id > 0 && method_exists( YSOrder::class, 'forget' ) ) {
                YSOrder::forget( $parsed_order_id );
            }
            if ( $clear_error ) {
                $db->last_error = '';
            }
            $order = $parsed_order_id > 0
                ? YSOrder::find( $parsed_order_id )
                : YSOrder::find_by_number( $platform_order_id );
            if ( ( 0 === $parsed_order_id && $platform_order_id !== ( $order->order_number ?? null ) )
                || ( $parsed_order_id > 0 && $parsed_order_id !== (int) ( $order->id ?? 0 ) ) ) {
                $order = null;
            }
            $error = $read_error ? (string) ( $db->last_error ?? '' ) : '';
        } catch ( \Throwable $exception ) {
            unset( $exception );
            return [ 'state' => self::LOOKUP_ERROR, 'order' => null, 'reason' => 'exception' ];
        }

        if ( '' !== $error ) {
            return [ 'state' => self::LOOKUP_ERROR, 'order' => null, 'reason' => 'query_error' ];
        }
        if ( $read_ready && false === $db->ready ) {
            return [ 'state' => self::LOOKUP_ERROR, 'order' => null, 'reason' => 'connection' ];
        }
        if ( ! $order ) {
            return [ 'state' => self::LOOKUP_MISSING, 'order' => null, 'reason' => 'no_row' ];
        }

        if ( $indexed_core ) {
            $raw = $order->payment_detail ?? null;
            $detail = is_array( $raw ) ? $raw : json_decode( (string) ( $raw ?? '' ), true );
            if ( is_array( $detail ) && YSPaymentMerchantTradeNo::issued( $detail, 'jkopay', $platform_order_id ) ) {
                return [ 'state' => self::LOOKUP_ERROR, 'order' => null, 'reason' => 'reference_not_indexed' ];
            }
        }

        return [ 'state' => self::LOOKUP_FOUND, 'order' => $order, 'reason' => '' ];
    }

    /**
     * 紀錄只留有界欄位，不含 body、digest、密鑰。
     *
     * @param array<string,mixed> $transaction
     * @return array{platform_order_id:string, trade_no:string, final_price:string}
     */
    private static function bounded_facts( string $platform_order_id, string $trade_no, array $transaction ): array {
        $price = $transaction['final_price'] ?? '';
        return [
            'platform_order_id' => substr( $platform_order_id, 0, 64 ),
            'trade_no'          => substr( $trade_no, 0, 64 ),
            'final_price'       => is_scalar( $price ) ? substr( (string) $price, 0, 32 ) : '',
        ];
    }

    // =========================================================================
    // Reply helpers
    // =========================================================================

    /**
     * 街口正常回覆格式：HTTP 200 + JSON `{"result":"000"}`
     */
    private static function reply_success( string $action = 'ok' ): \WP_REST_Response {
        return new \WP_REST_Response( [
            'result'   => '000',
            'code_msg' => 'OK',
            'action'   => $action,
        ], 200 );
    }

    /**
     * 沒通過驗章的付款通知（簽章錯誤、缺 body 或 digest、body 太大）：計入失敗桶，超過上限回 429，否則回原本的錯誤。
     */
    private static function reject_unverified( string $message, int $http_code ): \WP_REST_Response {
        if ( self::over_failure_limit( self::RATE_LIMIT_KEY_INVALID, 'jkopay_webhook' ) ) {
            return self::reply_error( 'Invalid HMAC rate limit exceeded', 429 );
        }

        return self::reply_error( $message, $http_code );
    }

    /**
     * 扣款前確認回覆：官方格式 `{"valid": true|false}`（布林）。
     */
    private static function reply_confirm( bool $valid, int $http_code = 200 ): \WP_REST_Response {
        return new \WP_REST_Response( [ 'valid' => $valid ], $http_code );
    }

    /**
     * 錯誤回覆 — 街口會在非 200 時重試（最多 12 次，2^n 退避），
     * 因此只在「真的需要街口重試或被拒絕」時回 4xx/5xx。
     */
    private static function reply_error( string $message, int $http_code ): \WP_REST_Response {
        return new \WP_REST_Response( [
            'result'   => '999',
            'code_msg' => $message,
        ], $http_code );
    }
}
