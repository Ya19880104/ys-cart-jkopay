<?php
/**
 * FABLE-315：付款通知落帳、重送與冪等七格回歸。
 * 可用 --core-root 指定乾淨核心匯出，跑原始 lifecycle／DTO 相容契約。
 */

declare( strict_types = 1 );

define( 'YS_NOTIFY_PROVIDER', 'jkopay' );
require dirname( __DIR__ ) . '/Support/notify-settlement-fixture.php';
