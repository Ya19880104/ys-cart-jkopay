<?php
/**
 * YSPluginHubClient - 主 Facade 類別
 *
 * 負責初始化所有子模組，偵測 YS 系列外掛。
 *
 * @package YangSheep\PluginHubClient
 */

namespace YangSheep\PluginHubClient;

use YangSheep\PluginHubClient\Admin\YSHubRestController;
use YangSheep\PluginHubClient\Http\YSHubApiClient;
use YangSheep\PluginHubClient\Marketplace\YSMarketplacePage;
use YangSheep\PluginHubClient\Updater\YSUpdateChecker;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * 主 Facade — 統一初始化所有子系統
 */
final class YSPluginHubClient {

    /**
     * 署名連結的樣式（程式常數，不接受外部輸入）
     *
     * @var array<string, string>
     */
    private const CREDIT_LINK_STYLES = array(
        'footer' => 'text-decoration:none;',
        'hero'   => 'color:rgba(255,255,255,0.95);text-decoration:none;',
    );

    /**
     * 單例實例
     *
     * @var self|null
     */
    private static $instance = null;

    /**
     * 取得單例實例
     *
     * @return self
     */
    public static function instance(): self {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * 私有建構子
     */
    private function __construct() {
        $this->init_hooks();
    }

    /**
     * 初始化 Hooks
     *
     * @return void
     */
    private function init_hooks(): void {
        // REST routes must exist for cookie-authenticated requests even when
        // is_admin() is false. Registration itself performs no Hub request.
        YSHubRestController::init();

        // 更新檢查器（前後台 + Cron 都需要，不限 is_admin）
        YSUpdateChecker::init();

        // 背景 Cron hook（不限 is_admin，WP Cron 也需要）
        add_action( 'ys_hub_bg_check', array( YSUpdateChecker::class, 'background_check' ) );

        // 以下僅後台
        if ( ! is_admin() ) {
            return;
        }

        // 註冊選單（priority 20，比其他 YS 外掛的 21 早，確保 ys-toolbox 首頁由市集控制）
        add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );

        // WP admin footer 加入 YANGSHEEP CLOUD
        add_filter( 'admin_footer_text', array( $this, 'admin_footer_text' ) );

        // 聯絡我們外部連結 target="_blank"
        add_action( 'admin_footer', array( $this, 'contact_link_script' ) );
    }

    /**
     * 註冊後台選單
     *
     * 加入 ys-toolbox 子選單；若 ys-toolbox 不存在則自建頂層選單。
     *
     * @return void
     */
    public function register_menu(): void {
        global $menu;

        // 檢查 ys-toolbox 頂層選單是否存在
        $toolbox_exists = false;
        if ( is_array( $menu ) ) {
            foreach ( $menu as $item ) {
                if ( isset( $item[2] ) && 'ys-toolbox' === $item[2] ) {
                    $toolbox_exists = true;
                    break;
                }
            }
        }

        if ( ! $toolbox_exists ) {
            // 頂層選單：首頁直接顯示市集；名稱、圖示與位置由共用契約固定（2.0.9 起名稱「YS 工具箱」）。
            add_menu_page(
                esc_html__( 'YS 工具箱', 'ys-plugin-hub-client' ),
                esc_html__( 'YS 工具箱', 'ys-plugin-hub-client' ),
                'manage_options',
                'ys-toolbox',
                array( YSMarketplacePage::class, 'render' ),
                'dashicons-store',
                56
            );
        }

        // 第一個子選單覆蓋（顯示為「外掛市集」；頁面標題是市集頁本身的名稱「YS 外掛市集」）
        add_submenu_page(
            'ys-toolbox',
            esc_html__( 'YS 外掛市集', 'ys-plugin-hub-client' ),
            esc_html__( '外掛市集', 'ys-plugin-hub-client' ),
            'manage_options',
            'ys-toolbox', // 與 parent 同 slug → 覆蓋首頁子選單
            array( YSMarketplacePage::class, 'render' )
        );

        // 系統資訊與聯絡我們由晚期 normalizer 註冊、去重並固定在最後。
    }

    /**
     * 渲染日誌頁面
     *
     * @return void
     */
    public function render_logs_page(): void {
        $log_repo = \YangSheep\PluginHubClient\Database\YSHubClientLogRepo::instance();

        $filter_level  = sanitize_key( $_GET['level'] ?? '' );
        $filter_action = sanitize_key( $_GET['action_filter'] ?? '' );
        $page          = max( 1, absint( $_GET['paged'] ?? 1 ) );

        $args = array(
            'limit'  => 50,
            'offset' => ( $page - 1 ) * 50,
        );

        if ( ! empty( $filter_level ) ) {
            $args['level'] = $filter_level;
        }
        if ( ! empty( $filter_action ) ) {
            $args['action'] = $filter_action;
        }

        $logs  = $log_repo->get_logs( $args );
        $total = $log_repo->count( $filter_level, $filter_action );

        // Enqueue marketplace CSS（共用莫蘭迪色系）
        $css_file    = YS_HUB_CLIENT_DIR . 'assets/css/ys-marketplace.css';
        $css_version = YS_HUB_CLIENT_VERSION . '.' . ( file_exists( $css_file ) ? filemtime( $css_file ) : time() );
        wp_enqueue_style( 'ys-marketplace', YS_HUB_CLIENT_URL . 'assets/css/ys-marketplace.css', array(), $css_version );

        include YS_HUB_CLIENT_DIR . 'templates/logs-page.php';
    }

    /**
     * WP admin footer 加入 YANGSHEEP CLOUD 標示
     *
     * @param string $text 原始 footer 文字
     * @return string
     */
    public function admin_footer_text( string $text ): string {
        return $text . ' | ' . self::developer_credit_html( 'footer' );
    }

    /**
     * 「由 YANGSHEEP CLOUD 開發與維護」署名行
     *
     * WP 後台頁尾、系統資訊頁與市集頁共用。譯文只當文字：先 esc_html 跳脫，
     * 再由 format_message() 把唯一的佔位符換成程式自建、已跳脫的連結，譯文格式不合時退回原文。
     *
     * @param string $context footer＝WP 後台頁尾；hero＝外掛中心自己頁面的標題列。
     * @return string 可直接輸出的 HTML
     */
    public static function developer_credit_html( string $context = 'footer' ): string {
        $credit_link = sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer" style="%s">%s</a>',
            esc_url( 'https://yangsheep.com.tw' ),
            self::CREDIT_LINK_STYLES[ $context ] ?? self::CREDIT_LINK_STYLES['footer'],
            esc_html( 'YANGSHEEP CLOUD' )
        );

        /* translators: %s: YANGSHEEP CLOUD link */
        $translated = esc_html__( '由 %s 開發與維護', 'ys-plugin-hub-client' );

        return self::format_message( $translated, esc_html( '由 %s 開發與維護' ), array( $credit_link ) );
    }

    /**
     * 組一句帶佔位符的訊息；譯文格式不合時退回原文
     *
     * 不把譯文交給 sprintf 當格式字串：譯文多一個 %、寫成 %2$s 或 %S 時 PHP 8 會丟例外，
     * 已經做完的安裝、更新、啟用、停用、刪除就會被回報成失敗；%.2s 會截斷內容。
     *
     * @param string                 $translated 譯文；要輸出成 HTML 時須先跳脫。
     * @param string                 $original   原文（msgid），跳脫方式與譯文相同。
     * @param array<int, string|int> $values     依序填入的內容，不會再被解析。
     * @return string
     */
    public static function format_message( string $translated, string $original, array $values ): string {
        return self::fill_placeholders( $translated, $values )
            ?? self::fill_placeholders( $original, $values )
            ?? $original;
    }

    /**
     * 把文字裡的佔位符換成指定內容
     *
     * 只接受 %s、%1$s 這類位置寫法，值是整數時也接受 %d；%% 輸出字面 %。其他以 % 開頭的寫法
     * （精度、寬度、超出範圍的位置、其他轉換字元、單獨 %）一律視為不合格。
     * 每個值都要用到；只有一個值時恰好用一次。
     *
     * @param string                 $text   文字
     * @param array<int, string|int> $values 依序填入的內容
     * @return string|null 不合格時回傳 null
     */
    private static function fill_placeholders( string $text, array $values ): ?string {
        $parts = preg_split( '/(%(?:%|(?:[1-9]\d?\$)?[sd]))/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( false === $parts ) {
            return null;
        }

        $output = '';
        $next   = 0;
        $used   = array();
        foreach ( $parts as $index => $part ) {
            if ( 0 === $index % 2 ) {
                if ( false !== strpos( $part, '%' ) ) {
                    return null;
                }
                $output .= $part;
                continue;
            }
            if ( '%%' === $part ) {
                $output .= '%';
                continue;
            }

            $position = false === strpos( $part, '$' ) ? $next++ : (int) substr( $part, 1 ) - 1;
            if ( ! array_key_exists( $position, $values ) || ( 'd' === substr( $part, -1 ) && ! is_int( $values[ $position ] ) ) ) {
                return null;
            }
            $used[]  = $position;
            $output .= $values[ $position ];
        }

        if ( count( array_unique( $used ) ) !== count( $values ) || ( 1 === count( $values ) && 1 !== count( $used ) ) ) {
            return null;
        }

        return $output;
    }

    /**
     * 聯絡我們連結新開視窗
     *
     * @return void
     */
    public function contact_link_script(): void {
        ?>
        <script>
        jQuery(function($){
            $('#adminmenu a[href*="yangsheep.com.tw/contact"]').attr('target', '_blank').attr('rel', 'noopener noreferrer');
        });
        </script>
        <?php
    }

    /**
     * 向後相容：外掛手動註冊（v1.0 API）
     *
     * v2.0 使用 detect_ys_plugins() 自動偵測，此方法保留給已整合 v1.0 register() 的外掛。
     * 呼叫此方法不會有任何副作用，僅為避免 fatal error。
     *
     * @param array $config 外掛設定（slug, version, plugin_file, name）
     * @return void
     */
    public static function register( array $config ): void {
        // No-op — v2.0 自動偵測，不需要手動註冊
    }

    /**
     * 偵測已安裝的 YS 系列外掛
     *
     * 掃描 slug 以 ys- 或 yangsheep- 開頭的外掛。
     *
     * @return array [ slug => version ] 對應表
     */
    public static function detect_ys_plugins(): array {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins  = get_plugins();
        $ys_plugins   = array();

        foreach ( $all_plugins as $plugin_file => $plugin_data ) {
            $slug = dirname( $plugin_file );

            // 只偵測 ys- 或 yangsheep- 開頭的外掛
            if ( 0 === strpos( $slug, 'ys-' ) || 0 === strpos( $slug, 'yangsheep-' ) ) {
                $ys_plugins[ $slug ] = array(
                    'version'   => $plugin_data['Version'] ?? '0.0.0',
                    'name'      => $plugin_data['Name'] ?? $slug,
                    'active'    => is_plugin_active( $plugin_file ),
                    'file'      => $plugin_file,
                );
            }
        }

        return $ys_plugins;
    }
}
