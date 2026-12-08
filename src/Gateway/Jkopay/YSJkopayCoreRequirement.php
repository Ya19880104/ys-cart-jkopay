<?php
/**
 * 街口支付需要的最低 YS CART 核心版本（結帳與送單用；與 YSCoreCompatibility::MINIMUM_CORE_VERSION 相同，
 * 發布測具核對兩處一致）。
 *
 * 付款嘗試的入帳守衛要靠核心把「最新訂單列」一起交給守衛（v2.67.12 起）；v2.69.9 起核心另外保證
 * 「訂單結束後收到付款通知會通知店家」。下限＝v2.69.9。
 * 低於下限時結帳頁不列街口、process_payment 不送出交易（金鑰沒設時也先講版本）、街口設定頁顯示版本提示；
 * 付款通知與對帳不擋（在途的付款仍要收得到）。
 *
 * @package YangSheep\YSCartJkopay\Gateway\Jkopay
 */

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

final class YSJkopayCoreRequirement {

    /** 最低核心版本 */
    public const MIN_CORE_VERSION = '2.69.9';

    /**
     * 目前載入的核心是否達到下限。讀不到核心版本常數（或不是字串）時視為未達。
     */
    public static function is_met(): bool {
        if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) {
            return false;
        }
        $version = constant( 'YS_ECOMMERCE_VERSION' );

        return is_string( $version ) && version_compare( $version, self::MIN_CORE_VERSION, '>=' );
    }

    /**
     * 核心未達下限時，街口設定頁顯示的提示。
     * 版本數字取自上面的常數，不另外寫死。
     */
    public static function admin_notice_text(): string {
        /* translators: %s: 街口支付需要的最低 YS CART 核心版本 */
        return sprintf( __( '需要 YS CART %s 以上，目前版本無法使用街口支付', 'ys-cart-jkopay' ), self::MIN_CORE_VERSION );
    }
}
