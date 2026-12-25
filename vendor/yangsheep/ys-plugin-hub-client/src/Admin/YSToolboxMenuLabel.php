<?php
/**
 * 與 2.0.9 開發期間副本同名的轉接類別。
 *
 * @package YangSheep\PluginHubClient\Admin
 */

namespace YangSheep\PluginHubClient\Admin;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * 2.0.9 開發期間的副本在載入檔守門前做這件事：類別不存在才 require 自己的 YSToolboxMenuLabel，然後呼叫 register()；
 * 那一份把頂層改成沒有發布的「YS 外掛市集」。
 *
 * 本版的載入檔先宣告同名類別，那一份就不會載入；它呼叫的 register()、apply() 轉給 YSToolboxLabelPass，
 * 名稱照「YS 工具箱」。那一份先載入時這支不會被用到，由 YSToolboxLabelPass 在它之後改回來。
 */
final class YSToolboxMenuLabel {

    /**
     * 開發期副本載入檔呼叫的入口：只註冊名稱校正（重複呼叫不會多註冊）。
     */
    public static function register(): void {
        YSToolboxLabelPass::register();
    }

    /**
     * 與開發期副本同名的公開方法，行為改成名稱校正。
     */
    public static function apply(): void {
        YSToolboxLabelPass::apply();
    }
}
