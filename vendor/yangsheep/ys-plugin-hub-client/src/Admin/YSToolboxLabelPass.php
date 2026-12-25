<?php
/**
 * 共用頂層選單的名稱校正：舊版寫死的名稱改成「YS 工具箱」。
 *
 * @package YangSheep\PluginHubClient\Admin
 */

namespace YangSheep\PluginHubClient\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * 頂層選單（ys-toolbox）叫「YS 工具箱」。市集頁本身的頁面標題「YS 外掛市集」在子選單那一列，這裡不碰。
 *
 * 同站幾支外掛各自內附 Hub client 時，PHP 只留第一份宣告的同名類別：
 * - 2.0.4～2.0.7 的 YSToolboxMenuNormalizer 寫死「電商工具箱」；
 * - ys-cart-blocksy 1.2.5／1.2.6 內附的 2.0.8，normalizer 寫「YS Plugin」，另有 YSToolboxBrandingCompatibility 在最後改成「YS Plugin」；
 * - 2.0.9 開發期間的副本已有 YSToolboxMenuLabel，但目標名稱是沒有發布的「YS 外掛市集」。
 *
 * 所以名稱校正用這個只有 2.0.10 起才有的類別名稱：舊副本不會先宣告它。載入檔在守門前註冊，
 * 掛在 admin_menu 最後一個 priority；先載入的舊副本在它之前註冊，同一個 priority 照註冊順序跑，
 * 舊副本寫回的名稱會被它改過來。目標名稱或舊名稱清單以後要改時，換一個新的類別名稱，
 * 這個類別名稱留成轉接（同 YSToolboxMenuLabel 的做法），否則先宣告的舊行為會蓋過新行為。
 *
 * 只改剛好是舊名稱、或舊名稱後面（可隔空白）接 WordPress 數字徽章（class 有 update-plugins 或 awaiting-mod 的 span）的名稱，
 * 徽章照留。舊名稱後面接空白再接字（例如「YS Plugin Hub」）、只是開頭相同（例如「電商工具箱Pro」）、
 * 接數字徽章以外的 HTML（例如「YS Plugin <b>Hub</b>」）、別的外掛或使用者改過的名稱、圖示、位置、子選單都不動。
 * 例外：名稱被改成剛好是舊名稱（或舊名稱加數字徽章）時，分不出是不是舊預設，一樣會改成「YS 工具箱」。
 * 規則與 YS CART 核心的工具箱改名相同。
 */
final class YSToolboxLabelPass {

    private const PARENT_SLUG = 'ys-toolbox';

    /**
     * 舊版寫死過的頂層名稱：2.0.2 的「YS Plugin」、2.0.3～2.0.7 的「電商工具箱」、blocksy 內附 2.0.8 的「YS Plugin」，
     * 以及 2.0.9 開發期間用過、沒有發布的「YS 外掛市集」。
     */
    private const LEGACY_LABELS = array( '電商工具箱', 'YS Plugin', 'YS 外掛市集' );

    /**
     * 舊名稱後面准接的東西：只有空白，或（可隔空白）WordPress 的數字徽章——class 裡有 update-plugins 或 awaiting-mod
     * 這個字的 span（外掛更新數、留言待審數這類，別的外掛也照這個寫法加）。
     */
    private const LEGACY_TAIL = '/^\s*(?:$|<span\s+class=(["\'])(?:[^"\']*\s)?(?:update-plugins|awaiting-mod)(?:\s[^"\']*)?\1)/';

    /**
     * @var bool
     */
    private static $registered = false;

    /**
     * 每個請求只註冊一次。
     */
    public static function register(): void {
        if ( self::$registered ) {
            return;
        }

        self::$registered = true;
        add_action( 'admin_menu', array( self::class, 'apply' ), PHP_INT_MAX );
    }

    /**
     * 把頂層 ys-toolbox 還是舊預設名稱的選單名稱與頁面標題改成「YS 工具箱」。
     */
    public static function apply(): void {
        global $menu;

        if ( ! is_array( $menu ) ) {
            return;
        }

        $label = esc_html__( 'YS 工具箱', 'ys-plugin-hub-client' );

        foreach ( $menu as $key => $item ) {
            if ( ! is_array( $item ) || self::PARENT_SLUG !== ( $item[2] ?? '' ) ) {
                continue;
            }

            foreach ( array( 0, 3 ) as $field ) {
                if ( ! is_string( $item[ $field ] ?? null ) ) {
                    continue;
                }

                $relabelled = self::relabel( $item[ $field ], $label );
                if ( null !== $relabelled ) {
                    $menu[ $key ][ $field ] = $relabelled;
                }
            }
        }
    }

    /**
     * 舊預設名稱換成新名稱。舊名稱後面只准接空白，或（可隔空白）接其他外掛加的數字徽章（LEGACY_TAIL）；
     * 這兩種情況後面那段照樣保留。其他情況回 null（不改）。
     *
     * @param string $current 目前的名稱。
     * @param string $label   新名稱。
     * @return string|null 不是舊預設名稱時回 null。
     */
    private static function relabel( string $current, string $label ): ?string {
        $trimmed = ltrim( $current );

        foreach ( self::LEGACY_LABELS as $legacy ) {
            if ( 0 !== strpos( $trimmed, $legacy ) ) {
                continue;
            }

            $rest = (string) substr( $trimmed, strlen( $legacy ) );
            if ( '' === $rest || 1 === preg_match( self::LEGACY_TAIL, $rest ) ) {
                return $label . $rest;
            }
        }

        return null;
    }
}
