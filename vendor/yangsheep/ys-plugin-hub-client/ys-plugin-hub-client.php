<?php
/**
 * Plugin Name: YS Plugin Hub Client
 * Plugin URI:  https://yangsheep.com.tw
 * Description: YANGSHEEP DESIGN 外掛市集客戶端 — 連接 Hub 取得更新和市集資訊。
 * Version:     2.0.12
 * Author:      YANGSHEEP DESIGN
 * Author URI:  https://yangsheep.com.tw
 * License:     GPL-2.0-or-later
 * Text Domain: ys-plugin-hub-client
 * Domain Path: /languages
 * Requires PHP: 8.0
 * Requires at least: 5.8
 *
 * @package YangSheep\PluginHubClient
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/*
 * This compatibility layer must run even when an older vendored client loaded
 * first. It only normalizes the shared WordPress admin menu; it does not boot a
 * second updater client.
 */
$ys_hub_client_menu_normalizer = __DIR__ . '/src/Admin/YSToolboxMenuNormalizer.php';
if (
    ! class_exists( '\YangSheep\PluginHubClient\Admin\YSToolboxMenuNormalizer', false )
    && file_exists( $ys_hub_client_menu_normalizer )
) {
    require_once $ys_hub_client_menu_normalizer;
}
if ( class_exists( '\YangSheep\PluginHubClient\Admin\YSToolboxMenuNormalizer', false ) ) {
    \YangSheep\PluginHubClient\Admin\YSToolboxMenuNormalizer::register();
}

/*
 * 頂層選單叫「YS 工具箱」。舊副本先載入時，PHP 留的是它的 normalizer（寫死舊名稱），
 * 所以名稱校正放在只有 2.0.10 起才有的類別（YSToolboxLabelPass）。它註冊在先載入的舊副本之後，
 * 同一個 priority 照註冊順序跑，舊副本寫回的名稱會被它改過來。
 */
$ys_hub_client_label_pass = __DIR__ . '/src/Admin/YSToolboxLabelPass.php';
if (
    ! class_exists( '\YangSheep\PluginHubClient\Admin\YSToolboxLabelPass', false )
    && file_exists( $ys_hub_client_label_pass )
) {
    require_once $ys_hub_client_label_pass;
}
if ( class_exists( '\YangSheep\PluginHubClient\Admin\YSToolboxLabelPass', false ) ) {
    \YangSheep\PluginHubClient\Admin\YSToolboxLabelPass::register();

    /*
     * 舊副本在類別不存在時才載入自己的名稱類別，然後呼叫 register()。先宣告同名類別（轉給上面的名稱校正），
     * 那幾份就不會載入：
     * - YSToolboxMenuLabel：2.0.9 開發期間的副本，會改成沒有發布的「YS 外掛市集」；
     * - YSToolboxBrandingCompatibility：ys-cart-blocksy 1.2.5／1.2.6 內附的 2.0.8，會改成「YS Plugin」。
     */
    $ys_hub_client_menu_label = __DIR__ . '/src/Admin/YSToolboxMenuLabel.php';
    if (
        ! class_exists( '\YangSheep\PluginHubClient\Admin\YSToolboxMenuLabel', false )
        && file_exists( $ys_hub_client_menu_label )
    ) {
        require_once $ys_hub_client_menu_label;
    }

    $ys_hub_client_branding_compat = __DIR__ . '/src/Admin/YSToolboxBrandingCompatibility.php';
    if (
        ! class_exists( '\YangSheep\PluginHubClient\Admin\YSToolboxBrandingCompatibility', false )
        && file_exists( $ys_hub_client_branding_compat )
    ) {
        require_once $ys_hub_client_branding_compat;
    }
}

/* ──────────────────────────────────────────────
 * 防止重複載入（必須在常數定義之前！）
 * 當多個 YS 外掛的 vendor/ 都包含此檔案時，只載入第一個。
 * ────────────────────────────────────────────── */
if ( defined( 'YS_HUB_CLIENT_VERSION' ) || did_action( 'ys_hub_client_loaded' ) ) {
    return;
}

/* ──────────────────────────────────────────────
 * 常數定義（放在防重複之後，確保只定義一次）
 * ────────────────────────────────────────────── */
define( 'YS_HUB_CLIENT_VERSION', '2.0.12' );
define( 'YS_HUB_CLIENT_FILE', __FILE__ );
define( 'YS_HUB_CLIENT_DIR', plugin_dir_path( __FILE__ ) );
define( 'YS_HUB_CLIENT_URL', plugin_dir_url( __FILE__ ) );
define( 'YS_HUB_CLIENT_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Hub 伺服器 URL（寫死，不可變更）
 */
if ( ! function_exists( 'ys_hub_client_allowed_hosts' ) ) {
    function ys_hub_client_allowed_hosts(): array {
        $hosts = array( 'yangsheep.com.tw', '*.yangsheep.com.tw' );
        if ( function_exists( 'apply_filters' ) ) {
            $hosts = (array) apply_filters( 'ys_hub_client_allowed_hosts', $hosts );
        }

        return array_values( array_filter( array_map(
            static function ( $host ): string {
                return strtolower( trim( (string) $host ) );
            },
            $hosts
        ) ) );
    }
}

if ( ! function_exists( 'ys_hub_client_url_part' ) ) {
    function ys_hub_client_url_part( string $url, int $component ): string {
        $value = function_exists( 'wp_parse_url' )
            ? wp_parse_url( $url, $component )
            : parse_url( $url, $component );

        return strtolower( trim( (string) $value ) );
    }
}

if ( ! function_exists( 'ys_hub_client_is_allowed_host' ) ) {
    function ys_hub_client_is_allowed_host( string $host ): bool {
        $host = strtolower( trim( $host ) );
        if ( '' === $host ) {
            return false;
        }

        foreach ( ys_hub_client_allowed_hosts() as $allowed ) {
            if ( $host === $allowed ) {
                return true;
            }

            if ( 0 === strpos( $allowed, '*.' ) ) {
                $suffix = substr( $allowed, 1 );
                if ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) {
                    return true;
                }
            }
        }

        return false;
    }
}

if ( ! function_exists( 'ys_hub_client_is_allowed_package_url' ) ) {
    function ys_hub_client_is_allowed_package_url( string $url ): bool {
        return 'https' === ys_hub_client_url_part( $url, PHP_URL_SCHEME )
            && ys_hub_client_is_allowed_host( ys_hub_client_url_part( $url, PHP_URL_HOST ) );
    }
}

if ( ! function_exists( 'ys_hub_client_sanitize_hub_url' ) ) {
    function ys_hub_client_sanitize_hub_url( string $url, string $fallback ): string {
        $url      = rtrim( trim( $url ), '/' );
        $fallback = rtrim( trim( $fallback ), '/' );

        if ( ! ys_hub_client_is_allowed_package_url( $url ) ) {
            return $fallback;
        }

        return function_exists( 'esc_url_raw' ) ? rtrim( esc_url_raw( $url ), '/' ) : $url;
    }
}

$ys_hub_client_default_hub_url = 'https://yangsheep.com.tw';
$ys_hub_client_requested_url   = defined( 'YS_CART_HUB_URL' )
    ? (string) YS_CART_HUB_URL
    : (string) get_option( 'ys_cart_hub_url', $ys_hub_client_default_hub_url );

define(
    'YS_HUB_CLIENT_HUB_URL',
    ys_hub_client_sanitize_hub_url( $ys_hub_client_requested_url, $ys_hub_client_default_hub_url )
);

/* ──────────────────────────────────────────────
 * Fallback PSR-4 Autoloader
 * ────────────────────────────────────────────── */
spl_autoload_register( function ( $class ) {
    $prefix    = 'YangSheep\\PluginHubClient\\';
    $base_dir  = __DIR__ . '/src/';
    $len       = strlen( $prefix );

    if ( 0 !== strncmp( $prefix, $class, $len ) ) {
        return;
    }

    $relative = substr( $class, $len );
    $file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';

    if ( file_exists( $file ) ) {
        require_once $file;
    }
} );

/* ──────────────────────────────────────────────
 * Activation Hook — 建立資料表
 * ────────────────────────────────────────────── */
register_activation_hook( __FILE__, function () {
    $table_maker = \YangSheep\PluginHubClient\Database\YSHubClientTableMaker::instance();
    $table_maker->create_table();
} );

/* ──────────────────────────────────────────────
 * 主要啟動
 * ────────────────────────────────────────────── */
add_action( 'plugins_loaded', function () {
    // 檢查 schema 版本，必要時升級資料表
    $table_maker = \YangSheep\PluginHubClient\Database\YSHubClientTableMaker::instance();
    if ( $table_maker->schema_update_required() ) {
        $table_maker->create_table();
    }

    // 初始化主 Facade
    \YangSheep\PluginHubClient\YSPluginHubClient::instance();

    /**
     * 標記已載入，供其他外掛偵測
     */
    do_action( 'ys_hub_client_loaded' );
}, 10 );
