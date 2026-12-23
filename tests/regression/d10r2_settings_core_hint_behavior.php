<?php
/**
 * 核心低於街口的最低版本時，街口設定頁顯示版本提示。
 *
 *   - 核心低於 2.69.9、或版本字串讀不出來時，設定頁在最前面顯示一則
 *     「需要 YS CART 2.69.9 以上，目前版本無法使用街口支付」；
 *   - 提示用核心的提示元件輸出（舊頁身分 class ysca-notice、重做頁 alert-warning），不帶行內樣式；
 *   - 核心達標時不顯示，舊頁也不多出任何空白（與加提示前逐位元組相同）；沒有後台權限時什麼都不輸出；
 *   - 版本不足時頁面不出現「尚未完成設定／設定不完整」這類字樣（只講版本這個真正的原因）。
 *
 * 三種畫面都跑：核心 2.x 的舊頁（core2）、V3 核心但不是重做頁（v3-legacy）、V3 重做頁（kh）。
 * 用 A10 的離線呈現探針（tests/Support/unify-a10-render-probe.php），每個案例一個子行程，
 * 版本由案例的 core_version 指定。
 *
 * 用法：YS_CART_CORE_ROOT=<Core 匯出> php -n -d sys_temp_dir=<暫存目錄> tests/regression/d10r2_settings_core_hint_behavior.php
 */

declare( strict_types = 1 );

$root = dirname( __DIR__, 2 );
$core = getenv( 'YS_CART_CORE_ROOT' );
if ( ! is_string( $core ) || ! is_file( $core . '/tests/Support/src-autoload.php' ) ) {
	fwrite( STDERR, "HOST_GATE: set YS_CART_CORE_ROOT to the V3 core export; no core source is vendored.\n" );
	exit( 2 );
}

/** 規格定的提示文字：測具自己寫死，不讀外掛常數。 */
const SH_HINT = '需要 YS CART 2.69.9 以上，目前版本無法使用街口支付';

$fixture_path = $root . '/tests/fixtures/unify-a10/legacy.json';
$fixture      = json_decode( (string) file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );
$probe_file   = $root . '/tests/Support/unify-a10-render-probe.php';
$base_cases   = [];
foreach ( $fixture['cases'] as $case ) {
	$base_cases[ $case['id'] ] = $case;
}

$flags = [ '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), '-d', 'date.timezone=UTC', '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', '-d', 'log_errors=0' ];
$render = static function ( string $mode, array $case ) use ( $probe_file, $root, $fixture_path, $flags ): array {
	$command = array_merge( [ PHP_BINARY ], $flags, [ $probe_file, $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture_path ] );
	$process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, null, [ 'bypass_shell' => true ] );
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Could not start the render probe.' );
	}
	fclose( $pipes[0] );
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$rc = proc_close( $process );
	if ( 0 !== $rc || '' !== $stderr ) {
		throw new RuntimeException( 'Render probe failed: ' . $mode . ' rc=' . $rc . ' ' . $stderr );
	}
	return json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
};

$pass = 0;
$fail = 0;
$check = static function ( string $label, bool $ok ) use ( &$pass, &$fail ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
};

/** @return array{0:DOMDocument,1:DOMXPath} */
$dom = static function ( string $html ): array {
	$d = new DOMDocument();
	$prior = libxml_use_internal_errors( true );
	$d->loadHTML( '<?xml encoding="UTF-8">' . $html );
	libxml_clear_errors();
	libxml_use_internal_errors( $prior );
	return [ $d, new DOMXPath( $d ) ];
};

/** 找出文字完全等於提示的元素（往上找到帶 class 的提示外框）。 @return list<DOMElement> */
$hint_boxes = static function ( DOMXPath $x ): array {
	$boxes = [];
	foreach ( $x->query( '//text()' ) as $text ) {
		if ( SH_HINT !== trim( $text->nodeValue ) ) {
			continue;
		}
		$node = $text->parentNode;
		while ( $node instanceof DOMElement && '' === $node->getAttribute( 'class' ) ) {
			$node = $node->parentNode;
		}
		if ( $node instanceof DOMElement ) {
			$boxes[] = $node;
		}
	}
	return $boxes;
};

$has_class = static function ( DOMElement $node, string $class ): bool {
	return in_array( $class, preg_split( '/\s+/', trim( $node->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: [], true );
};

$versions = [
	'2.67.12'      => false,
	'2.69.8'       => false,
	'fixture-core' => false, // 不是版本格式，等於讀不到版本
	'2.69.9'       => true,
	'3.0.2.1'      => true,
];
$modes = [ 'core2' => '核心 2.x 舊頁', 'v3-legacy' => 'V3 一般頁', 'kh' => 'V3 重做頁' ];

/**
 * 核心達標時，舊頁要跟加版本提示之前逐位元組相同（不多空白）。
 * 釘值取自加提示前的父版 legacy.json（git show a2606a96^:tests/fixtures/unify-a10/legacy.json）。
 * 頁面不寫街口的主機（主機寫在 README），另核頁面裡沒有新、舊兩個主機。
 * 1.1.11 重釘（2026-12-16，核心 651b29ee）：核心 3.0.6 編號統一在設定頁加了
 * 「編號統一需要核心 3.0.6，目前沿用舊格式。」（`<p class="description">`，+84 bytes、不加換行）；後來拿掉，見最後一段。
 * 新釘值在 core2、v3-legacy 與 2.69.9、3.0.2.1 四種組合都相同；拿掉這一行後回到原釘值
 * empty 4b87ca5550786b2242f379b8a01a337e562e1b64d75be0ff973e71824e85cf38／7012、
 * configured a37577d8954773f90b0387daf442bf215e0bb89250ead229dcbb9afe4003949f／9494（版本提示本身仍不得多出任何位元組）。
 * 執行環境改成並排兩個選項後重封：上一版釘值是 4b87ca55…／7012（empty）、a37577d8…／9494（configured）；
 * 新值的算法是把改後舊頁的執行環境那一格與頂部提示句換回改前內容，要與上一版釘值逐位元組相同，才採用改後的雜湊與長度。
 * 再重封一次（同一次改動）：頂部跟灰字同句的測試模式提示刪掉、灰字帶 id、選到測試時測試選項串 aria-describedby。
 * 上一版釘值是 922a3a21…／7506（empty）、e3ba62e6…／10197（configured）；拿掉 aria-describedby 與灰字 id 後，
 * 跟上一版只差一段被刪掉的內容，且那段只是空白或空白加頂部提示，才採用改後的雜湊與長度。
 * 上線前改選正式的提醒併進測試灰字（選正式時不出現）後重封：上一版釘值是 e838ad64…／7501（empty）、630a8504…／9961（configured）；
 * 改後要等於上一版剛好做三處修改（群組的 aria-describedby 拿掉、常駐提醒那一段刪掉、測試時灰字後面接上提醒），四種組合一致，才採用改後的雜湊與長度。
 * 設定已儲存改走核心浮出通知後重封 configured（只有它帶 ys_ec_jkopay_saved=1）：上一版釘值是 0a566f22…／9783；改後要等於上一版把成功提示外框
 * （含後面那行縮排）剛好一次換成一個隱藏的浮出通知元素，四種組合一致，才採用改後的雜湊與長度；empty 不變。
 * 併入編號統一後重封（兩邊的改動合在一起）：上一版釘值是 d463c0b6…／7225（empty）、619b42c9…／9791（configured）；
 * 改後要等於上一版在同一個位置多出編號統一那一行（+84 bytes、不加換行），拿掉那一行後與上一版逐位元組相同，四種組合一致，才採用改後的雜湊與長度。
 * 設定頁改用店家看得懂的字後重封：上一版釘值是 e0edd1cf…／7309（empty）、5f8dd91a…／9875（configured）；
 * 改後要等於上一版只把那幾句換成新字，其餘位元組相同，才採用改後的雜湊與長度。上一版以前比對前把新主機換回舊主機，現在頁面沒有主機，直接比對。
 * 拿掉兩處重複的說明後重封：上一版釘值是 f7dcd62c…／7226（empty）、aa9841a4…／9527（configured）；
 * 改後要等於上一版拿掉編號統一那一行、拿掉金鑰已設定時輸入框下面那一段（還沒設定時的說明改寫在同一行），其餘位元組相同，才採用改後的雜湊與長度。
 */
const SH_JKO_HOST_NEW = 'test-onlinepay.jkopay.app';
const SH_JKO_HOST_OLD = 'uat-api.jkopay.com';
const SH_PREHINT_PINS = [
	'empty'      => [ '8b0d40b274a3028945d2dd733a66d9085b32da279b2d397109e2fa48d6fa3022', 7028 ],
	'configured' => [ '48e8b8dc0affda90c14c4cb188e20830efe15c91a9d5c513e4ede6e10f155e7b', 8857 ],
];

foreach ( [ 'empty', 'configured' ] as $case_id ) {
	foreach ( $modes as $mode => $mode_name ) {
		echo "## {$case_id}／{$mode_name}\n";
		foreach ( $versions as $version => $met ) {
			$case                 = $base_cases[ $case_id ];
			$case['core_version'] = $version;
			$result               = $render( $mode, $case );
			[ $d, $x ]            = $dom( (string) $result['html'] );
			$boxes                = $hint_boxes( $x );
			$label                = "{$case_id}／{$mode_name}／核心 {$version}";
			if ( $met ) {
				$check( $label . '：達標，不顯示版本提示', 200 === $result['status'] && [] === $boxes && ! str_contains( (string) $result['html'], '目前版本無法使用街口支付' ) );
				if ( 'kh' !== $mode ) {
					$html  = (string) $result['html'];
					$check( $label . '：達標，舊頁與釘值逐位元組相同（沒有多出的空白），頁面不寫街口的主機',
						SH_PREHINT_PINS[ $case_id ][0] === hash( 'sha256', $html ) && SH_PREHINT_PINS[ $case_id ][1] === strlen( $html )
						&& ! str_contains( $html, SH_JKO_HOST_NEW ) && ! str_contains( $html, SH_JKO_HOST_OLD ) );
				}
				continue;
			}
			$box   = $boxes[0] ?? null;
			// 表單在提示之後（提示排在設定表單前面）。
			$first = $box instanceof DOMElement && 1 === $x->query( '//form' )->length && 1 === $x->query( 'following::form', $box )->length;
			$styled = $box instanceof DOMElement && ( $box->hasAttribute( 'style' ) || 0 !== $x->query( './/*[@style]', $box )->length );
			$central = $box instanceof DOMElement && $has_class( $box, 'ysca-notice' )
				&& ( 'kh' !== $mode || ( $has_class( $box, 'alert' ) && $has_class( $box, 'alert-warning' ) ) );
			$check( $label . '：未達標，表單前面顯示一則版本提示', 200 === $result['status'] && 1 === count( $boxes ) && $first );
			$check( $label . '：提示用核心提示元件輸出、沒有行內樣式', $central && ! $styled && 0 === $x->query( '//style' )->length );
			$check( $label . '：頁面沒有「尚未完成設定／設定不完整」字樣', ! str_contains( $d->textContent, '尚未完成設定' ) && ! str_contains( $d->textContent, '設定不完整' ) );
		}
	}
}

echo "## 沒有後台權限\n";
foreach ( $modes as $mode => $mode_name ) {
	$case                 = $base_cases['no-capability'];
	$case['core_version'] = '2.69.8';
	$result               = $render( $mode, $case );
	$check( "no-capability／{$mode_name}／核心 2.69.8：403 且不輸出任何內容（含提示）", 403 === $result['status'] && '' === $result['html'] );
}

echo "\nREGRESSION d10r2_settings_core_hint_behavior PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
