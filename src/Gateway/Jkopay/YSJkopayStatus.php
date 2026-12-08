<?php

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

/** 街口狀態僅接受明列碼；未知值永遠不經數值強轉成為成功。 */
final class YSJkopayStatus {
    public const UNKNOWN = 'unknown';

    public static function parse( mixed $raw ): ?int {
        return match ( $raw ) {
            0, '0'     => 0,
            100, '100' => 100,
            101, '101' => 101,
            102, '102' => 102,
            default    => null,
        };
    }
}
