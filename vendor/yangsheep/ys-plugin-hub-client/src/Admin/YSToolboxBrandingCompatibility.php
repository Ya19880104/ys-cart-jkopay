<?php
/**
 * 與 ys-cart-blocksy 1.2.5／1.2.6 內附 Hub client 2.0.8 同名的相容類別。
 *
 * @package YangSheep\PluginHubClient\Admin
 */

namespace YangSheep\PluginHubClient\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * blocksy 內附的 2.0.8 在載入檔守門前做這件事：類別不存在才 require 自己的這支，然後呼叫 register()；
 * 它那一版會在 admin_menu 最後把頂層改成「YS Plugin」。
 *
 * 本版的載入檔先宣告同名類別，blocksy 那一份就不會載入；它呼叫的 register() 轉給 YSToolboxLabelPass，
 * 名稱照「YS 工具箱」。blocksy 先載入時這支不會被用到，由 YSToolboxLabelPass 在它之後改回來。
 */
final class YSToolboxBrandingCompatibility {

    /**
     * blocksy 2.0.8 載入檔呼叫的入口：只註冊名稱校正（重複呼叫不會多註冊）。
     */
    public static function register(): void {
        YSToolboxLabelPass::register();
    }

    /**
     * 與 blocksy 2.0.8 同名的公開方法，行為改成名稱校正。
     */
    public static function normalize_label(): void {
        YSToolboxLabelPass::apply();
    }
}
