<?php
/**
 * YSMarketplaceInstaller - 外掛安裝 / 更新處理
 *
 * 使用 WordPress Plugin_Upgrader API 進行安裝和更新。
 *
 * @package YangSheep\PluginHubClient\Marketplace
 */

namespace YangSheep\PluginHubClient\Marketplace;

use YangSheep\PluginHubClient\Database\YSHubClientLogRepo;
use YangSheep\PluginHubClient\Http\YSHubApiClient;
use YangSheep\PluginHubClient\YSPluginHubClient;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * 外掛安裝和更新操作
 */
final class YSMarketplaceInstaller {

    /**
     * 安裝外掛
     *
     * @param string $slug    外掛 slug
     * @param string $version 版本號
     * @return true|\WP_Error
     */
    public static function install( string $slug, string $version ) {
        $download_url = YSHubApiClient::instance()->get_download_url( $slug, $version );

        if ( empty( $download_url ) ) {
            return new \WP_Error(
                'ys_hub_no_download_url',
                __( '無法取得下載連結', 'ys-plugin-hub-client' )
            );
        }
        if ( ! self::is_allowed_download_url( $download_url ) ) {
            YSHubClientLogRepo::error( 'install', sprintf( 'Blocked install package URL for %s.', $slug ), array( 'url' => $download_url ) );
            return new \WP_Error(
                'ys_hub_package_host_blocked',
                __( 'The plugin package URL is not from an allowed YS Hub host.', 'ys-plugin-hub-client' )
            );
        }


        // 載入必要的 WP 類別（Plugin_Upgrader 依賴多個 admin includes）
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        // 使用靜默 skin 避免輸出 HTML
        $skin     = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Plugin_Upgrader( $skin );

        YSHubClientLogRepo::info( 'install', sprintf( '開始安裝 %s v%s', $slug, $version ), array( 'url' => $download_url ) );

        $result = $upgrader->install( $download_url );

        if ( is_wp_error( $result ) ) {
            YSHubClientLogRepo::error( 'install', sprintf( '安裝 %s 失敗：%s', $slug, $result->get_error_message() ) );
            return $result;
        }

        if ( is_wp_error( $skin->result ) ) {
            YSHubClientLogRepo::error( 'install', sprintf( '安裝 %s 失敗：%s', $slug, $skin->result->get_error_message() ) );
            return $skin->result;
        }

        if ( ! $result ) {
            $feedback = $skin->get_upgrade_messages();
            YSHubClientLogRepo::error( 'install', sprintf( '安裝 %s 失敗（未知原因）', $slug ), array( 'feedback' => $feedback ) );
            return new \WP_Error(
                'ys_hub_install_failed',
                __( '安裝失敗', 'ys-plugin-hub-client' )
            );
        }

        YSHubClientLogRepo::success( 'install', sprintf( '外掛 %s v%s 安裝成功', $slug, $version ) );
        return true;
    }

    /**
     * 更新外掛
     *
     * @param string $slug    外掛 slug
     * @param string $version 目標版本號
     * @return true|\WP_Error
     */
    public static function update( string $slug, string $version ) {
        // 找到外掛檔案路徑
        $plugin_file = self::find_plugin_file( $slug );

        if ( empty( $plugin_file ) ) {
            return new \WP_Error(
                'ys_hub_plugin_not_found',
                YSPluginHubClient::format_message(
                    /* translators: %s: 外掛 slug */
                    __( '找不到外掛 %s', 'ys-plugin-hub-client' ),
                    '找不到外掛 %s',
                    array( $slug )
                )
            );
        }

        $download_url = YSHubApiClient::instance()->get_download_url( $slug, $version );

        if ( empty( $download_url ) ) {
            return new \WP_Error(
                'ys_hub_no_download_url',
                __( '無法取得下載連結', 'ys-plugin-hub-client' )
            );
        }
        if ( ! self::is_allowed_download_url( $download_url ) ) {
            YSHubClientLogRepo::error( 'update', sprintf( 'Blocked update package URL for %s.', $slug ), array( 'url' => $download_url ) );
            return new \WP_Error(
                'ys_hub_package_host_blocked',
                __( 'The plugin package URL is not from an allowed YS Hub host.', 'ys-plugin-hub-client' )
            );
        }


        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        // 記錄更新前的啟用狀態
        $was_active         = is_plugin_active( $plugin_file );
        $was_network_active = is_plugin_active_for_network( $plugin_file );

        $skin     = new \WP_Ajax_Upgrader_Skin();
        $upgrader = new \Plugin_Upgrader( $skin );

        $offer = (object) array_merge( array(
            'slug'        => $slug,
            'plugin'      => $plugin_file,
            'new_version' => $version,
            'package'     => $download_url,
        ), self::target_requirements( $slug, $version, $plugin_file ) );

        // WP 5.8 的 bulk 尚未驗 metadata；不能只依賴新 WP 的預檢。
        if ( isset( $offer->requires ) && ! is_wp_version_compatible( $offer->requires ) ) {
            return self::compatibility_error( new \WP_Error(
                'incompatible_wp_required_version',
                YSPluginHubClient::format_message(
                    /* translators: %s: 需要的 WordPress 版本 */
                    __( '此外掛版本需要 WordPress %s 或更新版本，更新未執行。', 'ys-plugin-hub-client' ),
                    '此外掛版本需要 WordPress %s 或更新版本，更新未執行。',
                    array( $offer->requires )
                )
            ), (array) $offer );
        }
        if ( isset( $offer->requires_php ) && ! is_php_version_compatible( $offer->requires_php ) ) {
            return self::compatibility_error( new \WP_Error(
                'incompatible_php_required_version',
                YSPluginHubClient::format_message(
                    /* translators: %s: 需要的 PHP 版本 */
                    __( '此外掛版本需要 PHP %s 或更新版本，更新未執行。', 'ys-plugin-hub-client' ),
                    '此外掛版本需要 PHP %s 或更新版本，更新未執行。',
                    array( $offer->requires_php )
                )
            ), (array) $offer );
        }

        // 只在這次操作投射目標 offer，不把暫時下載 URL 寫回共用快取。
        $inject_offer = static function ( $current ) use ( $plugin_file, $offer ) {
            $current = is_object( $current ) ? clone $current : new \stdClass();
            $current->response = is_array( $current->response ?? null ) ? $current->response : array();
            $current->response[ $plugin_file ] = clone $offer;
            return $current;
        };

        YSHubClientLogRepo::info( 'update', sprintf( '開始更新 %s → v%s（啟用: %s）', $slug, $version, $was_active ? 'yes' : 'no' ) );

        add_filter( 'site_transient_update_plugins', $inject_offer, PHP_INT_MAX );
        // 舊 WP 的 bulk 也沒有掛 check_package；與 WP 原生 callback 同 ID，避免重複。
        add_filter( 'upgrader_source_selection', array( $upgrader, 'check_package' ) );
        try {
            // bulk 不先停用舊外掛；metadata 與套件標頭兩層皆須守住。
            $results = $upgrader->bulk_upgrade( array( $plugin_file ), array( 'clear_update_cache' => false ) );
        } finally {
            remove_filter( 'site_transient_update_plugins', $inject_offer, PHP_INT_MAX );
            // WordPress 在連線失敗的提早 return 不會移除這個 callback。
            remove_filter( 'upgrader_clear_destination', array( $upgrader, 'delete_old_plugin' ) );
            remove_filter( 'upgrader_source_selection', array( $upgrader, 'check_package' ) );
        }

        // bulk 的外層陣列不代表成功；只能看指名外掛的實際安裝結果。
        $result = is_array( $results ) && array_key_exists( $plugin_file, $results ) ? $results[ $plugin_file ] : false;

        if ( is_wp_error( $result ) ) {
            // 用實際下載標頭建立診斷，不把 WP_Error 的任意 data 當顧客文字。
            $result = self::compatibility_error( $result, array(
                'requires_php' => $upgrader->new_plugin_data['RequiresPHP'] ?? null,
                'requires'     => $upgrader->new_plugin_data['RequiresWP'] ?? null,
            ) );
            YSHubClientLogRepo::error( 'update', sprintf( '更新 %s 失敗：%s', $slug, $result->get_error_message() ) );
            return $result;
        }

        if ( is_wp_error( $skin->result ) ) {
            YSHubClientLogRepo::error( 'update', sprintf( '更新 %s 失敗：%s', $slug, $skin->result->get_error_message() ) );
            return $skin->result;
        }

        if ( ! is_array( $result ) || empty( $result['destination_name'] ) ) {
            return new \WP_Error(
                'ys_hub_update_failed',
                __( '更新失敗', 'ys-plugin-hub-client' )
            );
        }

        // 更新成功 → 重新啟用（如果原本是啟用狀態）
        if ( $was_active ) {
            $activate_result = activate_plugin( $plugin_file, '', $was_network_active, true );
            if ( is_wp_error( $activate_result ) ) {
                YSHubClientLogRepo::error( 'update', sprintf(
                    '更新 %s 成功但重新啟用失敗：%s',
                    $slug,
                    $activate_result->get_error_message()
                ) );
                return $activate_result;
            } else {
                YSHubClientLogRepo::success( 'update', sprintf( '外掛 %s 已更新至 v%s 並重新啟用', $slug, $version ) );
            }
        } else {
            YSHubClientLogRepo::success( 'update', sprintf( '外掛 %s 已更新至 v%s（未啟用）', $slug, $version ) );
        }

        // 清除更新快取
        wp_clean_plugins_cache();
        delete_site_transient( 'ys_hub_update_data' );

        return true;
    }

    /**
     * 只採用同一外掛、同一目標版本的明示最低版本；缺值仍交給 ZIP 標頭守門。
     * 不以舊版外掛標頭或預設 PHP 版本冒充目標套件的需求。
     *
     * @return array<string,string>
     */
    private static function target_requirements( string $slug, string $version, string $plugin_file ): array {
        $rows = array();
        $current = get_site_transient( 'update_plugins' );
        $wp_offer = is_object( $current ) && is_array( $current->response ?? null ) ? ( $current->response[ $plugin_file ] ?? null ) : null;
        if ( is_object( $wp_offer ) && ( $wp_offer->plugin ?? null ) === $plugin_file ) {
            $row = (array) $wp_offer;
            $row['version'] = $row['new_version'] ?? null;
            $rows[] = $row;
        }

        $updates = get_site_transient( 'ys_hub_update_data' );
        if ( is_array( $updates ) && is_array( $updates[ $slug ] ?? null ) ) {
            $rows[] = $updates[ $slug ];
        }
        $marketplace = get_site_transient( 'ys_hub_marketplace_data' );
        if ( is_array( $marketplace ) && is_array( $marketplace['plugins'] ?? null ) ) {
            $rows = array_merge( $rows, $marketplace['plugins'] );
        }

        $requirements = array();
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) || ( $row['slug'] ?? null ) !== $slug || ( $row['version'] ?? null ) !== $version ) {
                continue;
            }
            foreach ( array( 'requires', 'requires_php' ) as $field ) {
                $minimum = $row[ $field ] ?? null;
                if ( ! is_string( $minimum ) || ! preg_match( '/^\d+(?:\.\d+)*$/D', $minimum ) ) {
                    continue;
                }
                if ( ! isset( $requirements[ $field ] ) || version_compare( $minimum, $requirements[ $field ], '>' ) ) {
                    $requirements[ $field ] = $minimum;
                }
            }
        }
        return $requirements;
    }

    /**
     * 只描述兩個已知相容錯誤；需求來自已選定 metadata 或剛驗過的套件標頭。
     * WordPress 的原始 error data 可能是路徑、除錯物件或已翻譯文字，不解析或公開它。
     */
    private static function compatibility_error( \WP_Error $error, array $requirements ): \WP_Error {
        $kind = match ( $error->get_error_code() ) {
            'incompatible_php_required_version' => 'php',
            'incompatible_wp_required_version'  => 'wordpress',
            default                            => null,
        };
        if ( null === $kind ) {
            return $error;
        }

        $minimum = $requirements[ 'php' === $kind ? 'requires_php' : 'requires' ] ?? null;
        $current = 'php' === $kind ? PHP_VERSION : get_bloginfo( 'version' );
        if ( ! is_string( $minimum ) || ! preg_match( '/^\d+(?:\.\d+)*$/D', $minimum )
            || ! is_string( $current ) || ! preg_match( '/^\d+(?:\.\d+)*(?:[-+][a-zA-Z0-9.-]+)?$/D', $current ) ) {
            return $error;
        }

        $label = 'php' === $kind ? 'PHP' : 'WordPress';
        return new \WP_Error(
            $error->get_error_code(),
            YSPluginHubClient::format_message(
                /* translators: 1: PHP or WordPress, 2: Required version, 3: Current version. */
                __( '此外掛版本需要 %1$s %2$s 或更新版本；目前為 %1$s %3$s，更新未執行。', 'ys-plugin-hub-client' ),
                '此外掛版本需要 %1$s %2$s 或更新版本；目前為 %1$s %3$s，更新未執行。',
                array( $label, $minimum, $current )
            ),
            array( 'platform' => $kind, 'current_version' => $current, 'required_version' => $minimum )
        );
    }

    /**
     * 根據 slug 找到外掛檔案路徑
     *
     * @param string $slug 外掛 slug
     * @return string 外掛檔案路徑（如 ys-paynow-shipping/ys-paynow-shipping.php），找不到回傳空字串
     */
    private static function find_plugin_file( string $slug ): string {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins = get_plugins();

        foreach ( $all_plugins as $plugin_file => $plugin_data ) {
            if ( dirname( $plugin_file ) === $slug ) {
                return $plugin_file;
            }
        }

        return '';
    }

    private static function is_allowed_download_url( string $download_url ): bool {
        return function_exists( 'ys_hub_client_is_allowed_package_url' )
            && \ys_hub_client_is_allowed_package_url( $download_url );
    }
}
