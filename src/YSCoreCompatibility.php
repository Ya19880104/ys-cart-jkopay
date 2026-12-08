<?php

namespace YangSheep\YSCartJkopay;

use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayCoreRequirement;

defined( 'ABSPATH' ) || exit;

/**
 * 核心版本低於下限時，在後台各頁提示管理員。
 *
 * 下限只寫在 YSJkopayCoreRequirement（結帳與送單的把關也在那裡）；這裡只負責全站提示與通知元件。
 * 付款通知與補查不受版本下限影響。
 *
 * 最低 Core 2.69.9：通知自動入帳要 Core 2.67.12 以上的付款嘗試守衛；
 * 2.69.9 起 Core 有中央寄信，重複付款店家信不必走 wp_mail 退路（退路程式仍保留給更舊的 Core）。
 */
final class YSCoreCompatibility {
    public const MINIMUM_CORE_VERSION = YSJkopayCoreRequirement::MIN_CORE_VERSION;

    public static function register_notices(): void {
        $version = defined( 'YS_ECOMMERCE_VERSION' ) && is_string( YS_ECOMMERCE_VERSION )
            ? YS_ECOMMERCE_VERSION : '';
        if ( '' !== $version && version_compare( $version, self::MINIMUM_CORE_VERSION, '>=' ) ) {
            return;
        }
        add_action( 'admin_notices', static function () use ( $version ): void {
            if ( ! current_user_can( 'manage_options' ) ) {
                return;
            }
            $text = '' === $version
                ? sprintf( __( '無法確認 YS CART 核心版本。街口支付需要 YS CART %s 以上；確認並升級核心前，結帳頁不會出現街口支付，也請先不要變更街口設定。', 'ys-cart-jkopay' ), self::MINIMUM_CORE_VERSION )
                : sprintf( __( '街口支付需要 YS CART %1$s 以上，目前為 %2$s。升級核心前，結帳頁不會出現街口支付，也請先不要變更街口設定。', 'ys-cart-jkopay' ), self::MINIMUM_CORE_VERSION, $version );
            self::render_notice( $text, 'warning' );
        } );
    }

    /** 優先使用 Core 中央元件；舊 Core 缺元件時用 WordPress 中央通知。 */
    public static function render_notice( string $text, string $tone = 'warning' ): void {
        if ( class_exists( YSAdminNoticePartial::class ) && method_exists( YSAdminNoticePartial::class, 'render' ) ) {
            YSAdminNoticePartial::render( [
                'text' => $text,
                'tone' => 'error' === $tone ? 'danger' : $tone,
                'attrs' => [ 'role' => 'alert' ],
            ] );
            return;
        }
        $type = in_array( $tone, [ 'danger', 'error' ], true ) ? 'error' : 'warning';
        if ( function_exists( 'wp_admin_notice' ) ) {
            wp_admin_notice( esc_html( $text ), [ 'type' => $type ] );
            return;
        }
        if ( function_exists( 'add_settings_error' ) && function_exists( 'settings_errors' ) ) {
            add_settings_error( 'ys-cart-jkopay', 'ys-cart-jkopay-core-requirement', esc_html( $text ), $type );
            settings_errors( 'ys-cart-jkopay' );
        }
    }
}
