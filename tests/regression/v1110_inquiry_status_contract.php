<?php
/**
 * 官方 Inquiry API 的 transactions 狀態層級及舊格式後備回歸。
 */

declare( strict_types = 1 );

define( 'YS_NOTIFY_PROVIDER', 'jkopay' );
define( 'YS_NOTIFY_INQUIRY_ONLY', true );
require dirname( __DIR__ ) . '/Support/notify-settlement-fixture.php';
