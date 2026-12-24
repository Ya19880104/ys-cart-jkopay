<?php
/**
 * 街口支付後台設定
 *
 * 街口支付的設定值都存在 YS CART 自家的 ys_ec_settings 表，
 * 透過 YSEcommerce::get_setting/update_setting 存取（與其他金流一致）。
 *
 * 設定 key 命名（皆以 ys_ec_jkopay_ 為前綴）：
 *   - enabled       是否啟用     ('0'/'1')
 *   - test_mode     UAT 測試模式  ('0'/'1')，預設 '1'
 *   - store_id      街口商店 ID
 *   - api_key       商家 API Key
 *   - secret_key    商家 Secret Key（用於 HMAC）
 *   - qr_valid_time QR Code 有效時間（秒），預設 600
 *   - payment_type  付款型態：onetime（一次付款） / regular（定期扣款）
 *
 * 此類別負責：
 *   1. register()  — 註冊到 admin_init（提供給 YSEcommerce::init_admin 呼叫；目前先提供 API）
 *   2. handle_save() — 後台 POST 表單儲存
 *   3. render_page() — 顯示後台 UI（讀 jkopay-settings.php template）
 *
 * @package YangSheep\YSCartJkopay\Gateway\Jkopay
 * @since   2.38.0
 */

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\YSAdminApp;
use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFieldPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Admin\YSAdminAssets;
use YangSheep\Ecommerce\Admin\Ui\YSAdminUi;
use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
use YangSheep\Ecommerce\Services\Checkout\YSCheckoutAllowlistMerge;
use YangSheep\Ecommerce\Services\Payment\YSPaymentMethodSwitch;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartJkopay\Plugin;

class YSJkopaySettings {

    /** 後台儲存表單 nonce action */
    private const NONCE_ACTION = 'ys_ec_jkopay_save_settings';
    public const ENABLED_SNAPSHOT_FIELD = 'ys_ec_jkopay_enabled_snapshot';

    /** YS CART「供應商管理」頁。街口關著時設定頁不登記，存檔後回這一頁。 */
    private const PROVIDERS_PAGE = 'ys-ec-providers';
    /** 存檔關閉街口之後帶到供應商管理頁的參數。 */
    private const DISABLED_ARG = 'ys_ec_jkopay_disabled';
    /** 先前在設定頁關閉、卡住打不開的付款方式已經檢查過（只做一次）。 */
    private const METHOD_RESTORED_KEY = 'ys_ec_jkopay_method_restored';

    /** 設定 key 完整對照表（用於 register/save 與測試 source-grep） */
    public const SETTING_KEYS = [
        'enabled'         => 'ys_ec_jkopay_enabled',
        'test_mode'       => 'ys_ec_jkopay_test_mode',
        'store_id'        => 'ys_ec_jkopay_store_id',
        'api_key'         => 'ys_ec_jkopay_api_key',    // example: wp_options key mapping, not a credential value
        'secret_key'      => 'ys_ec_jkopay_secret_key', // example: wp_options key mapping, not a credential value
        'qr_valid_time'   => 'ys_ec_jkopay_qr_valid_time',
        'payment_type'    => 'ys_ec_jkopay_payment_type',
    ];

    /**
     * 註冊 hook（給 YSEcommerce::init_admin / Whitelabel registry 呼叫）
     *
     * 為避免變動 init_admin（屬於後台設定頁整合的範圍），此處只註冊 admin_post handler，
     * 不主動 add_menu_page。後台設定頁路由由 settings admin 統一提供。
     *
     * v2.38.1：額外註冊 admin_enqueue_scripts，把 password 顯示/隱藏 toggle
     * 從原先 inline onclick 搬到外部 ys-ec-password-toggle.js。
     */
    public static function register(): void {
        add_filter( 'ys_ec_admin_kh_addon_routes', [ __CLASS__, 'khamba_routes' ] );
        add_action( 'admin_post_ys_ec_jkopay_save_settings', [ __CLASS__, 'handle_save' ] );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
        add_action( 'admin_init', [ __CLASS__, 'restore_method_closed_by_settings_page' ], 1, 0 );
        add_action( 'admin_notices', [ __CLASS__, 'render_providers_page_notice' ], 10, 0 );
    }

    /** 只宣告供應商設定頁；舊核心忽略這個篩選器。 */
    public static function khamba_routes( $routes ): array {
        $routes = is_array( $routes ) ? $routes : [];
        $routes['ys-provider-jkopay'] = [ '' ];
        return $routes;
    }

    /**
     * 註冊街口設定頁專用 admin assets
     *
     * 只在 page=ys-ecommerce-jkopay 載入 ys-ec-password-toggle.js（vanilla JS、無 jQuery 依賴）。
     * v2.38.0 settings template 原先用 inline onclick 處理 password 顯示/隱藏；
     * v2.38.1 改用 .ys-ec-password-toggle class + data-target 屬性 + 外部 JS。
     *
     * @param string $hook 目前 admin page hook（add_menu_page / add_submenu_page 回傳值）
     */
    public static function enqueue_assets( $hook ): void {
        $hook = (string) $hook;

        // 雙重 guard：hook suffix 通常是 toplevel_page_ys-ecommerce-jkopay 或
        //            ys-cart_page_ys-ecommerce-jkopay，視註冊位置而定；
        //            另以 $_GET['page'] 補強，因為後台選單可能尚未 wire 進來。
        $page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['page'] ) ) : '';
        $is_jkopay_page = false !== strpos( $hook, 'ys-ecommerce-jkopay' )
            || false !== strpos( $hook, 'ys-provider-jkopay' )
            || in_array( $page, [ 'ys-ecommerce-jkopay', 'ys-provider-jkopay' ], true );

        if ( ! $is_jkopay_page ) {
            return;
        }

        wp_enqueue_script(
            'ys-ec-password-toggle',
            YS_ECOMMERCE_URL . 'assets/js/admin/ys-ec-password-toggle.js',
            [],
            YS_ECOMMERCE_VERSION,
            true
        );

        // v2.39.5：測試連線按鈕的 vanilla JS handler（無 jQuery 依賴）
        $script_path = dirname( __DIR__, 3 ) . '/assets/js/admin/jkopay-test-connection.js';
        $script_version = YS_CART_JKOPAY_VERSION;
        if ( is_file( $script_path ) ) {
            $script_version .= '.' . substr( (string) hash_file( 'sha256', $script_path ), 0, 12 );
        }
        wp_enqueue_script(
            'ys-ec-jkopay-test-connection',
            YS_CART_JKOPAY_URL . 'assets/js/admin/jkopay-test-connection.js',
            [],
            $script_version,
            true
        );

        // 注入端點 + REST nonce 給前端 fetch() 使用
        // （即使站點安裝在子目錄 /wp/，rest_url 回傳的也是完整路徑）
        wp_localize_script(
            'ys-ec-jkopay-test-connection',
            'ysJkopayTestConnection',
            [
                'endpoint' => esc_url_raw( rest_url( 'ys-ecommerce-headless/v1/admin/jkopay/test-connection' ) ),
                'nonce'    => wp_create_nonce( 'wp_rest' ),
            ]
        );
    }

    /**
     * 取得目前所有設定值（內部用；含加密後的 secret blob，**勿直接給 template**）
     *
     * @return array
     */
    public static function get_all(): array {
        $ec  = YSEcommerce::get_instance();
        $out = [];
        foreach ( self::SETTING_KEYS as $alias => $option_key ) {
            $out[ $alias ] = $ec->get_setting( $option_key, self::default_for( $alias ) );
        }
        return $out;
    }

    /**
     * 取得設定值（給 template 顯示用）— 安全版本
     *
     * v2.41.0：原本 render_page() 會把 api_key/secret_key 解密後直接帶進
     * template 的 input value 屬性，等於把金鑰直接寫進 HTML DOM，會被瀏覽器外掛、
     * password manager、screenshot 工具、或任何能讀 DOM 的腳本擷取。
     *
     * 改為：
     *   - api_key / secret_key 強制清空，**永不**輸出到 template
     *   - 額外提供 api_key_is_set / secret_key_is_set 布林旗標
     *   - Template 用旗標決定是否顯示「已設定」提示，但不顯示金鑰值
     *
     * 對應 PayUni 等其他金流的 masked-secret 模式。
     *
     * @return array {
     *     enabled, test_mode, store_id, qr_valid_time, payment_type: string,
     *     enabled_snapshot?: string (有生命週期時，表單渲染當下的啟用值),
     *     api_key, secret_key: '' (一律空字串，禁止洩漏到 DOM),
     *     api_key_is_set, secret_key_is_set: bool (給 template 判斷顯示「已設定」用)
     * }
     */
    public static function get_settings_for_render(): array {
        $raw = self::get_all();

        // 判斷有沒有設過金鑰（DB 內非空字串即視為已設）
        $api_key_is_set    = '' !== (string) ( $raw['api_key']    ?? '' );
        $secret_key_is_set = '' !== (string) ( $raw['secret_key'] ?? '' );

        $out = $raw;
        if ( class_exists( YSProviderLifecycleState::class ) ) {
            // 供應商和付款方式都開著才算開；店家只在「金流設置」關掉街口時，這裡也要顯示關。
            $out['enabled'] = YSProviderLifecycleState::is_method_enabled( 'payment', YSJkopayGateway::GATEWAY_ID, Plugin::manifest() ) ? '1' : '0';
            $out['enabled_snapshot'] = $out['enabled'];
        } else {
            $out['enabled'] = self::is_provider_enabled() ? '1' : '0';
        }
        // **永不**把（即便已解密的）金鑰塞進 template 變數
        $out['api_key']           = '';
        $out['secret_key']        = '';
        $out['api_key_is_set']    = $api_key_is_set;
        $out['secret_key_is_set'] = $secret_key_is_set;

        return $out;
    }

    /**
     * 取得單項設定預設值
     */
    public static function default_for( string $alias ): string {
        switch ( $alias ) {
            case 'enabled':       return '0';
            case 'test_mode':     return '1';
            case 'qr_valid_time': return '600';
            // v2.38.1：街口真實 spec 是 onetime / regular（替代 v2.38.0 錯誤的 onepage / app）
            case 'payment_type':  return 'onetime';
            default:              return '';
        }
    }

    /**
     * 處理後台 POST 儲存
     *
     * 流程：
     *   - cap check (manage_options)
     *   - nonce 驗證
     *   - 逐項 sanitize 後寫入 ys_ec_settings
     *   - 重新導向回設定頁；存完街口是關著的就回供應商管理頁（關著時設定頁不登記，回去會是「沒有存取這個頁面的權限」）
     */
    public static function handle_save(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( '權限不足。', 'ys-cart' ), 403 );
        }

        check_admin_referer( self::NONCE_ACTION );

        $ec = YSEcommerce::get_instance();

        $has_lifecycle = class_exists( YSProviderLifecycleState::class );
        if ( $has_lifecycle ) {
            $rendered_enabled = $_POST[ self::ENABLED_SNAPSHOT_FIELD ] ?? null;
            if ( ! in_array( $rendered_enabled, [ '0', '1' ], true ) ) {
                wp_die(
                    esc_html__( '表單已過期，這次的變更尚未儲存，請重新載入街口支付設定頁後再儲存。', 'ys-cart' ),
                    '',
                    [
                        'response'  => 400,
                        'link_url'  => admin_url( 'admin.php?page=ys-provider-jkopay' ),
                        'link_text' => esc_html__( '返回街口支付設定頁', 'ys-cart' ),
                    ]
                );
                return;
            }
        } else {
            $rendered_enabled = (string) $ec->get_setting( self::SETTING_KEYS['enabled'], self::default_for( 'enabled' ) );
        }

        // 只有店家切換啟用，才會同步供應商、方法層與結帳清單。
        // 同步沒有確實寫進去時不存外掛自己的任何設定，帶錯誤碼回去（不假裝已儲存）。
        $enabled = isset( $_POST['ys_ec_jkopay_enabled'] );
        $enabled_changed = $enabled !== ( '1' === $rendered_enabled );
        if ( $enabled_changed ) {
            if ( $has_lifecycle && ! self::sync_provider_lifecycle( $enabled ) ) {
                self::redirect_after_save( ! self::is_provider_enabled(), [
                    'ys_ec_jkopay_saved' => '0',
                    'ys_ec_jkopay_error' => 'provider_lifecycle_save_failed',
                ] );
            }
            $ec->update_setting( self::SETTING_KEYS['enabled'], $enabled ? '1' : '0' );
        }
        // 執行環境是兩個選項（正式 '0'、測試 '1'）：只收字串，去掉 WP 跳脫後要和 '0'／'1' 完全相同（不先修剪或清理）。
        // 沒送照舊頁勾選框（不勾就什麼都不送）的行為存成正式；送了其他值（前後空白、'true'、'on'、陣列）不寫，原本的環境不翻轉。
        if ( ! isset( $_POST['ys_ec_jkopay_test_mode'] ) ) {
            $ec->update_setting( self::SETTING_KEYS['test_mode'], '0' );
        } else {
            $test_mode = is_string( $_POST['ys_ec_jkopay_test_mode'] ) ? wp_unslash( $_POST['ys_ec_jkopay_test_mode'] ) : null;
            if ( '0' === $test_mode || '1' === $test_mode ) {
                $ec->update_setting( self::SETTING_KEYS['test_mode'], $test_mode );
            }
        }

        // store_id（v2.38.1：街口 spec 是 36-char UUID，**不可截斷**）
        $ec->update_setting(
            self::SETTING_KEYS['store_id'],
            mb_substr( sanitize_text_field( wp_unslash( (string) ( $_POST['ys_ec_jkopay_store_id'] ?? '' ) ) ), 0, 36 )
        );

        // api_key / secret_key — sanitize 後以 YSCrypto::encrypt_for_storage 加密入庫
        //
        // v2.38.0 hotfix：Client 端讀取已用 YSCrypto::decrypt_from_storage，這裡補齊加密側，
        // 避免設定 DB（option）洩漏即等於洩漏金鑰；與 PayUni / Shopline 設定一致。
        //
        // v2.41.0：改為「留空即保留現有值」(skip-on-empty)。
        //   - 新的 template 不會把已存的金鑰回顯到 input value（DOM 不再洩漏）
        //   - 因此使用者進到設定頁時 input 會是空的，若沒輸入新值就送出，
        //     原本的「空字串覆蓋」會誤把金鑰清掉
        //   - 對應的「清除金鑰」應由獨立按鈕或 WP-CLI / DB 操作；
        //     UI 的 blank 永遠視為「不變」，避免誤觸清空
        $api_key_raw = sanitize_text_field( wp_unslash( (string) ( $_POST['ys_ec_jkopay_api_key'] ?? '' ) ) );
        if ( '' !== $api_key_raw ) {
            $ec->update_setting(
                self::SETTING_KEYS['api_key'],
                YSCrypto::encrypt_for_storage( $api_key_raw )
            );
        }
        $secret_key_raw = sanitize_text_field( wp_unslash( (string) ( $_POST['ys_ec_jkopay_secret_key'] ?? '' ) ) );
        if ( '' !== $secret_key_raw ) {
            $ec->update_setting(
                self::SETTING_KEYS['secret_key'],
                YSCrypto::encrypt_for_storage( $secret_key_raw )
            );
        }

        // qr_valid_time（60 ~ 1800 秒，避免無意義值；超出範圍歸 600）
        $valid_time = absint( wp_unslash( (string) ( $_POST['ys_ec_jkopay_qr_valid_time'] ?? '600' ) ) );
        if ( $valid_time < 60 || $valid_time > 1800 ) {
            $valid_time = 600;
        }
        $ec->update_setting( self::SETTING_KEYS['qr_valid_time'], (string) $valid_time );

        // payment_type（v2.38.1：街口真實 spec 是 onetime / regular）
        // YSJkopayGateway::normalize_payment_type() 會自動把 v2.38.0 的 onepage/app 轉換，
        // 但這邊（save 端）直接寫入新值，避免舊值繼續流傳到 DB。
        $payment_type_raw = sanitize_text_field( wp_unslash( (string) ( $_POST['ys_ec_jkopay_payment_type'] ?? 'onetime' ) ) );
        $payment_type     = YSJkopayGateway::normalize_payment_type( $payment_type_raw );
        $ec->update_setting( self::SETTING_KEYS['payment_type'], $payment_type );

        if ( $enabled_changed && $enabled && class_exists( YSCheckoutAllowlistMerge::class ) ) {
            $list = 'gateway_enabled_list';
            $method_id = YSJkopayGateway::GATEWAY_ID;
            $result = YSCheckoutAllowlistMerge::merge( $list, $method_id, false );
            if ( in_array( $result, YSCheckoutAllowlistMerge::FAILURE_RESULTS, true ) ) {
                YSLogger::warning( 'jkopay', '街口付款方式未能加進結帳顯示清單', [ 'list' => $list, 'method' => $method_id, 'result' => $result ] );
            }
        }

        // 沒有動開關時也要看供應商：設定頁開著的期間，店家可能已在供應商管理停用街口。
        $closed = $has_lifecycle && ( $enabled_changed ? ! $enabled : ! self::is_provider_enabled() );
        self::redirect_after_save( $closed, $closed
            ? [ 'ys_ec_provider_updated' => '1', self::DISABLED_ARG => '1' ]
            : [ 'ys_ec_jkopay_saved' => '1', 'ys_ec_jkopay_error' => false ] );
    }

    /** 存檔後回到看得到的頁面：供應商開著回設定頁，關著回供應商管理頁。 */
    private static function redirect_after_save( bool $provider_closed, array $args ): void {
        $redirect = $provider_closed
            ? admin_url( 'admin.php?page=' . self::PROVIDERS_PAGE )
            : ( wp_get_referer() ?: admin_url( 'admin.php?page=ys-provider-jkopay' ) );
        wp_safe_redirect( add_query_arg( $args, $redirect ) );
        exit;
    }

    /**
     * 街口存檔後回到供應商管理頁時，在那一頁說明結果（那一頁自己不印通知）。
     *
     * YS CART 有右下浮出通知（YSAdminNoticePartial::feedback）時只用它，送出後會從網址拿掉參數，重新整理不再跳；
     * 沒有的版本照舊用一般通知。街口已經又啟用時不印：舊版 YS CART 按「啟用」會把這幾個參數帶回來。
     */
    public static function render_providers_page_notice(): void {
        $query = static fn ( string $key ): string => isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
        if ( self::PROVIDERS_PAGE !== $query( 'page' ) || ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( '1' === $query( self::DISABLED_ARG ) ) {
            $tone       = 'success';
            $text       = __( '街口支付設定已儲存，街口支付已停用。', 'ys-cart-jkopay' );
            $query_keys = [ self::DISABLED_ARG ];
        } elseif ( 'provider_lifecycle_save_failed' === $query( 'ys_ec_jkopay_error' ) ) {
            $tone       = 'danger';
            $text       = __( '街口支付設定沒有儲存，街口支付目前是停用的。請先在這裡啟用，再到設定頁重新儲存。', 'ys-cart-jkopay' );
            $query_keys = [ 'ys_ec_jkopay_error', 'ys_ec_jkopay_saved' ];
        } else {
            return;
        }
        if ( self::is_provider_enabled() ) {
            return;
        }

        // 中央通知元件會自己跳脫文字；WordPress 通知照原樣輸出，要先跳脫。
        if ( method_exists( YSAdminNoticePartial::class, 'feedback' ) ) {
            YSAdminNoticePartial::feedback( [ 'tone' => $tone, 'text' => $text, 'query_keys' => $query_keys ] );
        } elseif ( method_exists( YSAdminNoticePartial::class, 'render' ) ) {
            YSAdminNoticePartial::render( [
                'tone'            => $tone,
                'text'            => $text,
                'wp_admin_notice' => true,
                'attrs'           => [ 'role' => 'danger' === $tone ? 'alert' : 'status' ],
            ] );
        } elseif ( function_exists( 'wp_admin_notice' ) ) {
            wp_admin_notice( esc_html( $text ), [ 'type' => 'danger' === $tone ? 'error' : 'success' ] );
        }
    }

    /**
     * 1.1.10 以前在設定頁關閉街口，會連付款方式一起關掉；之後從供應商管理再啟用，付款方式還是關的，結帳頁不會出現街口。
     * 更新後第一次進後台檢查一次，是這樣關掉的就把付款方式打開，做完記下來不再檢查。
     *
     * 怎麼分辨是誰關的：店家在「金流設置」關掉時，YS CART 會先把街口從結帳清單拿掉；設定頁關閉不動清單（沒存過「金流設置」時
     * 沒有清單，等於都在）。所以清單裡還有街口才打開，清單讀不懂就不動。供應商正開著時，打開會讓結帳頁立刻出現街口，
     * 還要金鑰已填。設定或清單這次讀不到、或寫不進去時不記，下次再檢查。
     */
    public static function restore_method_closed_by_settings_page(): void {
        if ( wp_doing_ajax() || ! class_exists( YSProviderLifecycleState::class ) || ! method_exists( YSPaymentMethodSwitch::class, 'checkout_list_state' ) ) {
            return;
        }
        $ec = YSEcommerce::get_instance();
        if ( '1' === (string) $ec->get_setting( self::METHOD_RESTORED_KEY, '0' ) ) {
            return;
        }

        try {
            $saved = self::read_restore_settings();
            if ( null === $saved || '1' === ( $saved[ self::METHOD_RESTORED_KEY ] ?? '' ) ) {
                return;
            }
            $method_id = YSJkopayGateway::GATEWAY_ID;
            $methods   = json_decode( $saved[ YSProviderLifecycleState::methods_key( 'payment' ) ] ?? '', true );
            $row       = is_array( $methods ) ? ( $methods[ $method_id ] ?? null ) : null;
            if ( is_array( $row ) && array_key_exists( 'enabled', $row ) && ! YSProviderLifecycleState::truthy( $row['enabled'] ) ) {
                $checkout = YSPaymentMethodSwitch::checkout_list_state( $ec );
                if ( YSPaymentMethodSwitch::LIST_READ_FAILED === $checkout['status'] ) {
                    return;
                }
                $provider_on = YSProviderLifecycleState::truthy( $saved[ YSProviderLifecycleState::provider_key( 'ys_jkopay' ) ] ?? $saved[ self::SETTING_KEYS['enabled'] ] ?? '' );
                $client      = new YSJkopayClient( [
                    'test_mode'  => '1',
                    'store_id'   => $saved[ self::SETTING_KEYS['store_id'] ] ?? '',
                    'api_key'    => $saved[ self::SETTING_KEYS['api_key'] ] ?? '',
                    'secret_key' => $saved[ self::SETTING_KEYS['secret_key'] ] ?? '',
                ] );
                if ( YSPaymentMethodSwitch::in_list( $checkout['list'], $method_id ) && ( ! $provider_on || $client->is_configured() ) ) {
                    if ( ! self::save_method_enabled( true ) ) {
                        return;
                    }
                    YSLogger::info( 'jkopay', '街口付款方式先前在設定頁關閉，已恢復為啟用', [ 'method' => $method_id, 'provider_enabled' => $provider_on ] );
                }
            }
            $ec->update_setting( self::METHOD_RESTORED_KEY, '1' );
        } catch ( \Throwable $error ) {
            return;
        }
    }

    /**
     * 上面那次檢查要看的設定，一次讀完。YS CART 的 get_setting() 讀取失敗時回預設值，跟「沒有設定」分不出來，所以直接查設定表。
     *
     * @return array<string,string>|null 有值的設定；null＝這次讀不到
     */
    private static function read_restore_settings(): ?array {
        global $wpdb;
        $keys = [
            self::METHOD_RESTORED_KEY,
            YSProviderLifecycleState::methods_key( 'payment' ),
            YSProviderLifecycleState::provider_key( 'ys_jkopay' ),
            self::SETTING_KEYS['enabled'],
            self::SETTING_KEYS['store_id'],
            self::SETTING_KEYS['api_key'],
            self::SETTING_KEYS['secret_key'],
        ];
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT setting_key, setting_value FROM ' . $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'settings WHERE setting_key IN ( ' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ' )',
            ...$keys
        ) );
        if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
            return null;
        }
        return array_filter( array_column( $rows, 'setting_value', 'setting_key' ), 'is_string' );
    }

    /**
     * 顯示後台設定頁（template 由外部 admin shell 呼叫）
     *
     * 用於後台尚未整合時的 fallback 顯示。
     */
    public static function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( '權限不足。', 'ys-cart' ), 403 );
        }

        // v2.41.0：改用 get_settings_for_render()，**永不**把解密後的 secret
        // 帶進 template。template 內 input value 會強制空字串，僅以 api_key_is_set /
        // secret_key_is_set 旗標顯示「已設定」標籤；要更新請輸入新值，留空保留。
        // 舊 Core 缺少後台外框能力時只顯示相依提示，不影響金流註冊。
        if ( ! class_exists( YSAdminApp::class ) || ! method_exists( YSAdminApp::class, 'open' ) || ! method_exists( YSAdminApp::class, 'close' ) ) {
            \YangSheep\YSCartJkopay\YSCoreCompatibility::render_notice(
                sprintf( __( '街口支付設定頁需要 YS CART %s 以上，請先升級核心。', 'ys-cart-jkopay' ), \YangSheep\YSCartJkopay\YSCoreCompatibility::MINIMUM_CORE_VERSION ),
                'warning'
            );
            return;
        }

        $settings = self::get_settings_for_render();

        // 為了讓 template 取用方便，把旗標獨立解出（與既有變數命名風格一致）
        $api_key_is_set    = (bool) ( $settings['api_key_is_set']    ?? false );
        $secret_key_is_set = (bool) ( $settings['secret_key_is_set'] ?? false );

        $callback_url = YSJkopayGateway::get_callback_url();
        $nonce_action = self::NONCE_ACTION;

        // 核心未達街口的最低版本時，設定頁先講版本這個真正的原因（空字串＝不顯示）。
        $core_requirement_notice = YSJkopayCoreRequirement::is_met() ? '' : YSJkopayCoreRequirement::admin_notice_text();

        YSAdminApp::open( '街口支付（OnlinePay）', '金物流 / 街口支付' );

        $save_error = isset( $_GET['ys_ec_jkopay_error'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ys_ec_jkopay_error'] ) ) : '';
        if ( 'provider_lifecycle_save_failed' === $save_error ) {
            $notice = [
                'text'  => __( '設定未完整儲存，請重新整理後再試。', 'ys-cart-jkopay' ),
                'tone'  => 'danger',
                'attrs' => [ 'role' => 'alert' ],
            ];
            // 儲存失敗是操作結果：核心有右下浮出通知（YS CART 3.0.5 起的 feedback 與 line）時跳 danger 浮出通知，
            // 帶結果參數讓重新整理不再跳，並在原位留一行紅字（line 的紅字一律 role=alert）；核心沒有時照舊用提示。
            if ( class_exists( YSAdminNoticePartial::class ) && method_exists( YSAdminNoticePartial::class, 'feedback' ) && method_exists( YSAdminNoticePartial::class, 'line' ) ) {
                YSAdminNoticePartial::feedback( [ 'text' => $notice['text'], 'tone' => 'danger', 'query_keys' => [ 'ys_ec_jkopay_error', 'ys_ec_jkopay_saved' ] ] );
                YSAdminNoticePartial::line( [ 'text' => $notice['text'], 'tone' => 'danger' ] );
            } elseif ( class_exists( YSAdminNoticePartial::class ) && method_exists( YSAdminNoticePartial::class, 'render' ) ) {
                YSAdminNoticePartial::render( $notice );
            } else {
                \YangSheep\YSCartJkopay\YSCoreCompatibility::render_notice( $notice['text'], 'danger' );
            }
        }

        // 共用變數注入 template。
        $template = dirname( __DIR__, 3 ) . '/templates/admin/gateways/jkopay-settings.php';
        if ( method_exists( YSAdminAssets::class, 'is_rebuilt_request' ) && YSAdminAssets::is_rebuilt_request() ) {
            $template = dirname( __DIR__, 3 ) . '/templates/admin/gateways/jkopay-settings-kh.php';
        }
        if ( file_exists( $template ) ) {
            include $template;
        } else {
            echo '<div class="notice notice-error"><p>'
                . esc_html__( '街口支付設定 template 不存在。', 'ys-cart' )
                . '</p></div>';
        }

        YSAdminApp::close();
    }

    /**
     * 取得 nonce action（給 template 用）
     */
    public static function get_nonce_action(): string {
        return self::NONCE_ACTION;
    }

    /** 重做頁的複製鈕，由中央按鈕元件畫。YS CART 3.0.6 起才有；較早的版本只會輸出一行註解，不印。 */
    public static function render_copy_button( string $text, string $name ): void {
        ob_start();
        try {
            YSAdminButtonPartial::render( [ 'copy' => $text, 'a11y' => [ 'aria_label' => $name ] ] );
        } finally {
            $button = (string) ob_get_clean();
        }
        if ( str_contains( $button, ' data-ysca-copy-value=' ) ) {
            echo $button; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 中央 Button Partial 已逐值跳脫
        }
    }

    /**
     * 重做頁的執行環境欄位：並排「正式環境」（'0'）「測試環境」（'1'），選到測試時選項下面出灰字。
     * 灰字（$note）只跟著測試環境，上線前改選正式的提醒也放在灰字裡；欄位本身沒有常駐說明。
     *
     * YS CART 3.0.6 起中央 radio_group 收 inline（並排）與選項的 checked_note（選到才出現的灰字），並以
     * YSAdminUi::supports( 'field.radio_inline' ) 公布這個能力：公布了就交給中央元件畫。沒公布的核心（3.0.5 以前）
     * 改畫同款標記：標題仍由中央 Field 畫，選項沿用 Bootstrap 既有的 class（不加樣式、不加腳本），灰字只畫目前選到的那一項。
     * 沒有 supports 方法的核心才退回看中央輸出：畫得出並排群組就用，否則丟掉改畫同款標記。文字由樣板傳入（未跳脫，輸出時跳脫）。
     */
    public static function render_environment_field( bool $test_mode, string $label, string $production, string $test, string $note ): void {
        $id    = 'ys_ec_jkopay_test_mode';
        $value = $test_mode ? '1' : '0';
        $inline_class = 'd-flex flex-wrap column-gap-4 row-gap-2';
        // 核心有 YSAdminUi::supports（3.0.2 起）時只看能力名；沒有這個方法時是 null，改看中央輸出。
        $inline = class_exists( YSAdminUi::class ) && method_exists( YSAdminUi::class, 'supports' ) ? YSAdminUi::supports( 'field.radio_inline' ) : null;
        if ( false !== $inline ) {
            ob_start();
            try {
                YSAdminFieldPartial::open( [
                    'label'   => $label,
                    'for'     => $id,
                    'control' => [
                        'type'    => 'radio_group',
                        'inline'  => true,
                        'name'    => $id,
                        'value'   => $value,
                        'options' => [
                            '0' => $production,
                            '1' => [ 'label' => $test, 'checked_note' => $note ],
                        ],
                    ],
                ] );
                YSAdminFieldPartial::close();
            } finally {
                $central = (string) ob_get_clean();
            }
            if ( true === $inline || str_contains( $central, '<div class="' . $inline_class . '" role="radiogroup"' ) ) {
                echo $central; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 中央 Field Partial 已逐值跳脫
                return;
            }
        }
        // 舊核心：標題交給中央 Field（沒有 for 時是 span），群組用標題字當可讀名稱。
        // 灰字帶 id（選項 id-note）並串進該選項 input 的 aria-describedby，跟中央元件同款。
        YSAdminFieldPartial::open( [ 'label' => $label ] );
        printf(
            '<div class="%s" role="radiogroup" aria-label="%s">',
            esc_attr( $inline_class ),
            esc_attr( $label )
        );
        foreach ( [ [ '0', $production, '' ], [ '1', $test, $note ] ] as $index => [ $option, $text, $option_note ] ) {
            $option_id = $id . '-' . $index;
            $note_id   = '' !== $option_note && $option === $value ? $option_id . '-note' : '';
            printf(
                '<div class="form-check"><input type="radio" class="form-check-input" id="%s" name="%s" value="%s"%s%s><label class="form-check-label" for="%s">%s</label>',
                esc_attr( $option_id ),
                esc_attr( $id ),
                esc_attr( $option ),
                $option === $value ? ' checked' : '',
                '' !== $note_id ? ' aria-describedby="' . esc_attr( $note_id ) . '"' : '',
                esc_attr( $option_id ),
                esc_html( $text )
            );
            if ( '' !== $note_id ) {
                printf( '<div class="form-text ysca-radio-note" id="%s">%s</div>', esc_attr( $note_id ), esc_html( $option_note ) );
            }
            echo '</div>';
        }
        echo '</div>';
        YSAdminFieldPartial::close();
    }

    private static function is_provider_enabled(): bool {
        if ( class_exists( YSProviderLifecycleState::class ) ) {
            return YSProviderLifecycleState::is_provider_enabled( 'ys_jkopay', Plugin::manifest() );
        }

        return '1' === (string) YSEcommerce::get_instance()->get_setting( self::SETTING_KEYS['enabled'], '0' );
    }

    /**
     * 切換街口啟用時同步 Core 供應商與方法層。回傳 true 表示確實寫進去（或核心沒有生命週期可同步）。
     *
     * 關閉只關供應商，跟在供應商管理停用一樣；付款方式那一列留著，再啟用才會一次就全部打開。
     * 打開時付款方式也一起打開：店家先前在「金流設置」單獨關掉的，在設定頁按啟用就是要它出現在結帳頁。
     */
    private static function sync_provider_lifecycle( bool $enabled ): bool {
        $lifecycle = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState';
        if ( ! class_exists( $lifecycle ) ) {
            return true;
        }

        $has_new_api = method_exists( $lifecycle, 'set_provider_methods_enabled' );
        $has_old_api = method_exists( $lifecycle, 'update_methods_state' );
        if ( ! $has_new_api && ! $has_old_api ) {
            return true;
        }

        $manifest = Plugin::manifest();
        try {
            if ( ! method_exists( $lifecycle, 'set_provider_enabled' ) ) {
                return false;
            }
            // bool API 直接消費回傳值；舊 void API 先確認有 fresh 讀回能力。
            $provider_return = ( new \ReflectionMethod( $lifecycle, 'set_provider_enabled' ) )->getReturnType();
            $provider_returns_bool = $provider_return instanceof \ReflectionNamedType && 'bool' === $provider_return->getName();
            if ( ! $provider_returns_bool && ( ! method_exists( $lifecycle, 'is_provider_enabled' )
                || ( new \ReflectionMethod( $lifecycle, 'is_provider_enabled' ) )->getNumberOfParameters() < 3 ) ) {
                return false;
            }

            // 方法列失敗時不先切供應商開關，也不繼續存外掛自己的其餘設定。
            if ( $enabled && ! self::save_method_enabled( true ) ) {
                return false;
            }

            $saved = $lifecycle::set_provider_enabled( 'ys_jkopay', $enabled, $manifest );
            if ( null === $saved ) {
                return $enabled === $lifecycle::is_provider_enabled( 'ys_jkopay', $manifest, true );
            }
            return true === $saved;
        } catch ( \Throwable $error ) {
            return false;
        }
    }

    /**
     * 寫街口的付款方式開關（方法層那一列）。回傳 true 表示確實寫進去。
     *
     * 新核心用 set_provider_methods_enabled（核心內部做讀改寫 CAS）；舊核心退回 update_methods_state，
     * 先以 fresh 讀取最新方法層（不吃快取，避免把其他頁剛改的列蓋回舊值），void API 再讀回確認。
     */
    private static function save_method_enabled( bool $enabled ): bool {
        $lifecycle = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState';
        $method_id = YSJkopayGateway::GATEWAY_ID;
        if ( method_exists( $lifecycle, 'set_provider_methods_enabled' ) ) {
            return true === $lifecycle::set_provider_methods_enabled( 'payment', 'ys_jkopay', [ $method_id => $enabled ] );
        }
        if ( ! method_exists( $lifecycle, 'update_methods_state' ) || ! method_exists( $lifecycle, 'get_methods_state' ) ) {
            return false;
        }
        $method_return = ( new \ReflectionMethod( $lifecycle, 'update_methods_state' ) )->getReturnType();
        $method_returns_bool = $method_return instanceof \ReflectionNamedType && 'bool' === $method_return->getName();
        $has_fresh_read = ( new \ReflectionMethod( $lifecycle, 'get_methods_state' ) )->getNumberOfParameters() >= 2;
        if ( ! $method_returns_bool && ! $has_fresh_read ) {
            return false;
        }

        // 讀最新方法層再改街口這一列，其他列與排序原樣保留；先存方法層，核心初始化時就不會為這個方法建立預設列。
        $state = $has_fresh_read ? $lifecycle::get_methods_state( 'payment', true ) : $lifecycle::get_methods_state( 'payment' );
        $order = 0;
        foreach ( $state as $row ) {
            if ( is_array( $row ) && isset( $row['order'] ) ) {
                $order = max( $order, (int) $row['order'] + 1 );
            }
        }

        if ( ! isset( $state[ $method_id ] ) || ! is_array( $state[ $method_id ] ) ) {
            $state[ $method_id ] = [ 'order' => $order ];
        }
        $state[ $method_id ]['enabled']     = $enabled;
        $state[ $method_id ]['provider_id'] = 'ys_jkopay';

        $saved = $lifecycle::update_methods_state( 'payment', $state );
        if ( null === $saved ) {
            $readback = $lifecycle::get_methods_state( 'payment', true );
            return $enabled === ( $readback[ $method_id ]['enabled'] ?? null )
                && 'ys_jkopay' === ( $readback[ $method_id ]['provider_id'] ?? null );
        }
        return true === $saved;
    }
}
