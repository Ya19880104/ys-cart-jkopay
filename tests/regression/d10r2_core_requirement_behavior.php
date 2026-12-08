<?php
/**
 * 終審 R2：最低 Core 版本（主控裁定 v2.69.9）。
 *
 * v2.67.12 以前的 Lifecycle 不把訂單列交給守衛，D10 的入帳守衛會把每一筆付款成功判成「不是目前嘗試」；
 * v2.69.9 起 Core 另外保證「訂單結束後收到付款通知會通知店家」。低於下限時：
 *   - 結帳頁不列街口（is_available 回 false）；
 *   - process_payment 不綁號、不送 Entry，派送收尾成可改用別的付款方式；
 *   - 金鑰沒設時也先講版本（回版本訊息，不回「尚未完成設定」；主控裁定 Q2）；
 *   - 下限只寫在一個常數（src 內只有一個檔案出現版本字串）。
 *
 * 版本常數一個行程只能定義一次，所以每個 Core 版本各跑一個子行程（本檔以 --core-version 叫自己），
 * 父行程轉印子行程的 [PASS]／[FAIL] 並合計。
 *
 * 用法：
 *   php -n -d sys_temp_dir=G:/tmp tests/regression/d10r2_core_requirement_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束：Core 不在本 repo 內。
 */

declare( strict_types = 1 );

$cr_options = getopt( '', [ 'core-root:', 'plugin-root:', 'core-version:' ] );
$cr_options = is_array( $cr_options ) ? $cr_options : [];
$cr_core    = is_string( $cr_options['core-root'] ?? null ) ? $cr_options['core-root'] : '';
$cr_plugin  = is_string( $cr_options['plugin-root'] ?? null ) ? $cr_options['plugin-root'] : dirname( __DIR__, 2 );

if ( '' === $cr_core || ! is_file( $cr_core . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
	echo "SKIP d10r2_core_requirement_behavior: 需要 --core-root=<Core 匯出>\n";
	exit( 0 );
}

/** 「主控裁定的下限」：測具自己寫死，不讀外掛常數。 */
const CR_MIN_CORE = '2.69.9';

// =============================================================================
// 子行程：用指定的 Core 版本常數跑結帳與送出
// =============================================================================
if ( is_string( $cr_options['core-version'] ?? null ) ) {
	$cr_version = $cr_options['core-version'];
	$GLOBALS['d10_core_root']    = $cr_core;
	$GLOBALS['d10_plugin_root']  = $cr_plugin;
	$GLOBALS['d10_core_version'] = 'none' === $cr_version ? false : $cr_version;
	require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

	$allowed = 'none' !== $cr_version && version_compare( $cr_version, CR_MIN_CORE, '>=' );
	$name    = 'none' === $cr_version ? '沒有版本常數' : 'Core ' . $cr_version;
	$expect  = $allowed ? '列出街口' : '不列出街口';
	$out     = static function ( string $label, bool $ok ) use ( $name ): void {
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . "{$name}：{$label}\n";
	};

	D10::reset();
	\YangSheep\YSCartJkopay\Plugin::instance()->init();
	$gateway = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway();
	$out( "結帳頁{$expect}（is_available）", $allowed === $gateway->is_available( [ 'total' => 500.0, 'order_total' => 500.0 ] ) );

	D10::seed( 300 );
	$dispatch = d10_checkout( 300 );
	$pay      = d10_pay( 300, $dispatch );
	$sent     = count( D10::calls( '/platform/entry' ) );
	$bound    = array_key_exists( 'ys_jkopay_platform_order_id', D10::detail( 300 ) );
	if ( $allowed ) {
		$out( '送出 Entry、綁定號碼', true === ( $pay['result']['success'] ?? null ) && 1 === $sent && $bound );
	} else {
		$out( '不送 Entry、不綁號、派送收尾成可改用別的付款方式',
			false === ( $pay['result']['success'] ?? null ) && 0 === $sent && ! $bound
			&& \YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch::STATE_TERMINAL === $pay['state'] );
		$logged = false;
		foreach ( D10::$logs as $log ) {
			if ( 'jkopay' === $log['channel'] && is_array( $log['context'] ) && CR_MIN_CORE === ( $log['context']['required'] ?? null ) && 300 === ( $log['context']['order_id'] ?? null ) ) {
				$logged = true;
			}
		}
		$out( 'error log 記下最低版本需求', $logged );
	}

	// 主控裁定 Q2（CTRL1015-JKOPAY-D10-R2-RULINGS-1203）：「尚未完成設定」的判斷要先看核心版本。
	// 金鑰沒設時，版本不足要回版本訊息，不回「尚未完成設定」；版本達標時照舊回「尚未完成設定」。
	D10::reset();
	D10::$settings['ys_ec_jkopay_secret_key'] = '';
	D10::seed( 301 );
	$unconfigured = ( new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway() )->process_payment( 301 );
	$no_entry     = 0 === count( D10::calls( '/platform/entry' ) ) && ! array_key_exists( 'ys_jkopay_platform_order_id', D10::detail( 301 ) );
	if ( $allowed ) {
		$out( '金鑰沒設：回「街口支付尚未完成設定。」、不送 Entry、不綁號',
			false === ( $unconfigured['success'] ?? null ) && '街口支付尚未完成設定。' === ( $unconfigured['message'] ?? null ) && $no_entry );
	} else {
		$out( '金鑰沒設：先講版本，回「街口支付目前無法使用，請改用其他付款方式。」而不是「尚未完成設定」、不送 Entry、不綁號',
			false === ( $unconfigured['success'] ?? null ) && '街口支付目前無法使用，請改用其他付款方式。' === ( $unconfigured['message'] ?? null ) && $no_entry );
	}
	exit( 0 );
}

// =============================================================================
// 父行程
// =============================================================================
$cr_pass = 0;
$cr_fail = 0;
function cr_line( string $line ): void {
	global $cr_pass, $cr_fail;
	if ( str_starts_with( $line, '[PASS] ' ) ) {
		$cr_pass++;
	} elseif ( str_starts_with( $line, '[FAIL] ' ) ) {
		$cr_fail++;
	} else {
		return;
	}
	echo $line . "\n";
}

echo "## R2 下限只寫在一處\n";
$hits = [];
$iter = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $cr_plugin . '/src', FilesystemIterator::SKIP_DOTS ) );
foreach ( $iter as $file ) {
	if ( str_ends_with( (string) $file, '.php' ) && str_contains( (string) file_get_contents( (string) $file ), "'" . CR_MIN_CORE . "'" ) ) {
		$hits[] = str_replace( '\\', '/', substr( (string) $file, strlen( $cr_plugin ) + 1 ) );
	}
}
cr_line( ( [ 'src/Gateway/Jkopay/YSJkopayCoreRequirement.php' ] === $hits ? '[PASS] ' : '[FAIL] ' ) . "R2 外掛 src 裡只有 YSJkopayCoreRequirement.php 寫最低 Core 版本 '" . CR_MIN_CORE . "'" );

$cr_flags = [ '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), '-d', 'date.timezone=UTC', '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', '-d', 'log_errors=0' ];
foreach ( [ '2.67.12', '2.69.8', '2.69.9', '3.0.2.1', 'none' ] as $version ) {
	echo "## R2 Core 版本：{$version}\n";
	$command = array_merge( [ PHP_BINARY ], $cr_flags, [ __FILE__, '--core-root=' . $cr_core, '--plugin-root=' . $cr_plugin, '--core-version=' . $version ] );
	$process = proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
	if ( ! is_resource( $process ) ) {
		cr_line( "[FAIL] R2 Core 版本 {$version} 的子行程無法啟動" );
		continue;
	}
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$rc    = proc_close( $process );
	// 只用 CR／LF 切行；/\R/ 沒有 u 修飾時會把 0x85 單一位元組當換行，切斷「先」「其」這類中文字。
	$lines = preg_split( '/\r\n|\n|\r/', trim( $stdout ) ) ?: [];
	$seen  = 0;
	$torn  = 0;
	foreach ( $lines as $line ) {
		$is_cell = str_starts_with( $line, '[PASS] ' ) || str_starts_with( $line, '[FAIL] ' );
		if ( $is_cell ) {
			$seen++;
		}
		// 子行程只印 [PASS]／[FAIL] 格；其他非空行或不是完整 UTF-8 的行，代表格名在轉送時被切開。
		if ( ( ! $is_cell && '' !== $line ) || 1 !== preg_match( '//u', $line ) ) {
			$torn++;
		}
		cr_line( $line );
	}
	if ( 0 !== $rc || '' !== $stderr || $seen < 2 ) {
		cr_line( "[FAIL] R2 Core 版本 {$version} 的子行程異常結束（rc 或 stderr 不乾淨、或格數不足）" );
	}
	if ( 0 !== $torn ) {
		cr_line( "[FAIL] R2 Core 版本 {$version} 的子行程輸出有 {$torn} 行被切開或不是完整 UTF-8（格名被截斷）" );
	}
}

echo "\nREGRESSION d10r2_core_requirement_behavior PASS={$cr_pass} FAIL={$cr_fail}\n";
exit( $cr_fail > 0 ? 1 : 0 );
