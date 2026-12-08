<?php
/**
 * 街口扣款前確認網址（Entry 的 confirm_url）自我連通檢查
 *
 * 後台「測試連線」時，從本站對 Entry 會帶給街口的同一個 confirm_url 送一次確認請求：
 *   - 網址取法和送出交易相同：filter `ys_jkopay_entry_confirm_url`（訂單 ID 帶 0），沒回非空字串就是沒帶 confirm_url，略過檢查。
 *   - 編號用不存在的 TEST_PROBE_CONFIRM_{uuid}；確認端點只讀不寫，預期 HTTP 200 + {"valid":false}（不可扣款）。
 *   - 不是 https、本機或內網網址（只看網址字面，不查 DNS）時不送請求，直接警示。
 *   - 連不到、被擋、被轉址或回覆不對時警示：街口收不到「可以扣款」就不扣款，街口付款會全部失敗。
 *   - 只回報、記 warning，不改設定、不自動關閉 confirm_url。
 *
 * 限制：這是本站連自己。本站連得到不代表街口一定連得到（外部防火牆只擋街口時這裡看不出來）；
 * 主機名稱解析到內網位址時也看不出來。本站主機不允許連回自己（loopback）時會誤報，說明裡有寫。
 *
 * @package YangSheep\YSCartJkopay\Gateway\Jkopay
 */

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Utils\YSLogger;

final class YSJkopayConfirmSelfCheck {

    /** 自我檢查用的編號前綴（後接 uuid，共 55 字，不超過確認端點的 60 字上限；不是街口付款編號格式）。 */
    public const PROBE_PREFIX = 'TEST_PROBE_CONFIRM_';

    /** 請求逾時秒數（街口確認請求是連線 5 秒、讀取 10 秒）。 */
    public const TIMEOUT = 10;

    public const REASON_OK               = 'ok';
    public const REASON_DISABLED         = 'disabled';
    public const REASON_INVALID_URL      = 'invalid_url';
    public const REASON_NOT_HTTPS        = 'not_https';
    public const REASON_LOCAL_ADDRESS    = 'local_address';
    public const REASON_UNREACHABLE      = 'unreachable';
    public const REASON_IP_ALLOWLIST     = 'ip_allowlist';
    public const REASON_REDIRECT         = 'redirect';
    public const REASON_HTTP_STATUS      = 'http_status';
    public const REASON_UNEXPECTED_REPLY = 'unexpected_reply';
    public const REASON_ANSWERED_PAYABLE = 'answered_payable';
    public const REASON_EXCEPTION        = 'exception';

    public const MESSAGE_OK       = '扣款前確認網址自我檢查正常：本站連得到，不存在的編號回「不可扣款」。';
    public const MESSAGE_DISABLED = '扣款前確認網址已由 ys_jkopay_entry_confirm_url 關閉，街口付款不會呼叫它，略過自我檢查。';

    /** 會讓街口付款全部失敗的警示共用的說明（接在各原因後面）。 */
    public const MESSAGE_BLOCKING = '街口在顧客輸入密碼後、扣款前會呼叫這個網址，收不到「可以扣款」就不扣款，街口付款會全部失敗。可能原因：防火牆或安全外掛擋下未登入的 REST 請求、網址是本機或內網位址、網站不是 https。本站主機不能連回自己時也會看到這則警示，請從外部確認這個網址連得到。系統不會自動關閉這項確認。';

    public const MESSAGE_IP_ALLOWLIST = '扣款前確認網址被付款通知的 IP 允許清單擋下（本站的 IP 不在清單內），這裡無法確認街口連不連得到。請確認清單包含街口的來源 IP；清單沒有街口的 IP 時，街口付款會全部失敗。系統不會自動關閉這項確認。';
    public const MESSAGE_PAYABLE      = '扣款前確認網址對不存在的編號回了「可以扣款」，回覆不正常（可能是本站讀取訂單失敗）；請查看 jkopay_confirm 紀錄。';
    public const MESSAGE_EXCEPTION    = '扣款前確認網址自我檢查發生例外，無法確認街口連不連得到；請稍後再按一次測試連線。';
    public const MESSAGE_UNEXPECTED   = '扣款前確認網址有回應，但不是確認端點的回覆（預期 {"valid":false}），可能被快取、防火牆或其他外掛攔下。';

    /** 核心入站權限檢查擋下 IP 時的錯誤碼（YSInboundPermission）。 */
    private const IP_BLOCKED_CODE = 'ys_ec_ip_blocked';

    /** 外部連不到的網域：保留給本機、區網或測試用的頂層名稱（只比對網址字面）。 */
    private const LOCAL_SUFFIXES = [ 'localhost', 'localdomain', 'local', 'lan', 'internal', 'home.arpa', 'test', 'example', 'invalid' ];

    /** 說明裡顯示的網址與錯誤訊息最多幾個字。 */
    private const DETAIL_MAX = 200;

    /**
     * 執行一次自我檢查。
     *
     * @return array{ok:bool, reason:string, http_status:int, url:string, message:string}
     *         ok＝true 表示確認端點照預期回「不可扣款」，或沒帶 confirm_url（reason=disabled）。
     */
    public static function run(): array {
        $url = '';
        try {
            $url    = self::confirm_url();
            $result = self::check( $url );
        } catch ( \Throwable $error ) {
            unset( $error );
            $result = self::result( false, self::REASON_EXCEPTION, 0, $url, self::MESSAGE_EXCEPTION );
        }

        if ( ! $result['ok'] ) {
            YSLogger::warning( 'jkopay_test', '扣款前確認網址自我檢查未通過', [
                'reason'      => $result['reason'],
                'http_status' => $result['http_status'],
                'url'         => $result['url'],
            ] );
        }

        return $result;
    }

    /** 送出交易時帶給街口的 confirm_url（和 YSJkopayGateway::process_payment() 同一個 filter）；沒帶時回空字串。 */
    private static function confirm_url(): string {
        $url = apply_filters( 'ys_jkopay_entry_confirm_url', YSJkopayGateway::get_confirm_url(), 0 );

        return is_string( $url ) ? $url : '';
    }

    /**
     * @return array{ok:bool, reason:string, http_status:int, url:string, message:string}
     */
    private static function check( string $url ): array {
        if ( '' === $url ) {
            return self::result( true, self::REASON_DISABLED, 0, '', self::MESSAGE_DISABLED );
        }

        $parts  = wp_parse_url( $url );
        $scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
        $host   = is_array( $parts ) ? rtrim( strtolower( trim( (string) ( $parts['host'] ?? '' ), '[]' ) ), '.' ) : '';
        if ( '' === $scheme || '' === $host ) {
            return self::blocking( self::REASON_INVALID_URL, 0, $url, '扣款前確認網址格式不對（' . self::clip( $url ) . '）。' );
        }
        if ( 'https' !== $scheme ) {
            return self::blocking( self::REASON_NOT_HTTPS, 0, $url, '扣款前確認網址不是 https（' . self::clip( $url ) . '），街口規定要用 https。' );
        }
        if ( self::is_local_host( $host ) ) {
            return self::blocking( self::REASON_LOCAL_ADDRESS, 0, $url, '扣款前確認網址是本機或內網位址（' . self::clip( $host ) . '），街口連不到。' );
        }

        // 不帶 cookie：和街口一樣是未登入的請求。不跟轉址：轉址本身就是問題。
        $response = wp_remote_post( $url, [
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,
            'sslverify'   => true,
            'headers'     => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            'body'        => (string) wp_json_encode( [ 'platform_order_id' => self::PROBE_PREFIX . wp_generate_uuid4() ] ),
        ] );

        if ( is_wp_error( $response ) ) {
            $detail = trim( (string) $response->get_error_message() );
            return self::blocking( self::REASON_UNREACHABLE, 0, $url, '本站連不到扣款前確認網址（' . ( '' === $detail ? '沒有錯誤訊息' : self::clip( $detail ) ) . '）。' );
        }

        $code  = (int) wp_remote_retrieve_response_code( $response );
        $reply = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        if ( 200 === $code ) {
            if ( is_array( $reply ) && array_key_exists( 'valid', $reply ) && false === $reply['valid'] ) {
                return self::result( true, self::REASON_OK, 200, $url, self::MESSAGE_OK );
            }
            if ( is_array( $reply ) && true === ( $reply['valid'] ?? null ) ) {
                return self::result( false, self::REASON_ANSWERED_PAYABLE, 200, $url, self::MESSAGE_PAYABLE );
            }
            return self::blocking( self::REASON_UNEXPECTED_REPLY, 200, $url, self::MESSAGE_UNEXPECTED );
        }
        if ( 403 === $code && is_array( $reply ) && self::IP_BLOCKED_CODE === ( $reply['code'] ?? null ) ) {
            return self::result( false, self::REASON_IP_ALLOWLIST, 403, $url, self::MESSAGE_IP_ALLOWLIST );
        }
        if ( $code >= 300 && $code < 400 ) {
            return self::blocking( self::REASON_REDIRECT, $code, $url, '扣款前確認網址被轉址（HTTP ' . $code . '）。' );
        }

        return self::blocking( self::REASON_HTTP_STATUS, $code, $url, '扣款前確認網址回 HTTP ' . $code . '，不是預期的 200。' );
    }

    /**
     * 網址字面就看得出外部連不到：本機、私有或保留 IP，沒有網域的單一名稱，保留給本機或區網的頂層名稱。
     */
    private static function is_local_host( string $host ): bool {
        if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
            return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
        }
        if ( false === strpos( $host, '.' ) ) {
            return true;
        }
        foreach ( self::LOCAL_SUFFIXES as $suffix ) {
            if ( $host === $suffix || str_ends_with( $host, '.' . $suffix ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * 會讓街口付款全部失敗的警示：原因加共用說明。
     *
     * @return array{ok:bool, reason:string, http_status:int, url:string, message:string}
     */
    private static function blocking( string $reason, int $http_status, string $url, string $cause ): array {
        return self::result( false, $reason, $http_status, $url, $cause . self::MESSAGE_BLOCKING );
    }

    /**
     * @return array{ok:bool, reason:string, http_status:int, url:string, message:string}
     */
    private static function result( bool $ok, string $reason, int $http_status, string $url, string $message ): array {
        return [
            'ok'          => $ok,
            'reason'      => $reason,
            'http_status' => $http_status,
            'url'         => $url,
            'message'     => $message,
        ];
    }

    private static function clip( string $text ): string {
        return mb_substr( $text, 0, self::DETAIL_MAX );
    }
}
