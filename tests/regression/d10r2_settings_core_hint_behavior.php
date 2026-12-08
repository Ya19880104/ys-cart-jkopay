<?php
/**
 * 主控裁定 CTRL1015-JKOPAY-D10-R2-RULINGS-1203 Q1／Q2：核心低於街口的最低版本時，街口設定頁顯示版本提示。
 *
 *   - 核心低於 2.69.9、或版本字串讀不出來時，設定頁在最前面顯示一則
 *     「需要 YS CART 2.69.9 以上，目前版本無法使用街口支付」；
 *   - 提示用核心的提示元件輸出（舊頁身分 class ysca-notice、重做頁 alert-warning），不帶行內樣式；
 *   - 核心達標時不顯示，舊頁也不多出任何空白（與加提示前逐位元組相同，R2 終審 S5）；沒有後台權限時什麼都不輸出；
 *   - 版本不足時頁面不出現「尚未完成設定／設定不完整」這類字樣（只講版本這個真正的原因）。
 *
 * 三種畫面都跑：核心 2.x 的舊頁（core2）、V3 核心但不是重做頁（v3-legacy）、V3 重做頁（kh）。
 * 用 A10 的離線呈現探針（tests/Support/unify-a10-render-probe.php），每個案例一個子行程，
 * 版本由案例的 core_version 指定。
 *
 * 用法：YS_CART_CORE_ROOT=<Core 匯出> php -n -d sys_temp_dir=G:/tmp tests/regression/d10r2_settings_core_hint_behavior.php
 */

declare( strict_types = 1 );

$root = dirname( __DIR__, 2 );
$core = getenv( 'YS_CART_CORE_ROOT' );
if ( ! is_string( $core ) || ! is_file( $core . '/tests/Support/src-autoload.php' ) ) {
	fwrite( STDERR, "HOST_GATE: set YS_CART_CORE_ROOT to the V3 core export; no core source is vendored.\n" );
	exit( 2 );
}

/** 主控裁定的提示文字：測具自己寫死，不讀外掛常數。 */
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
 * D10 R3（R2 終審 S5）：核心達標時，舊頁要跟加版本提示之前逐位元組相同（不多空白）。
 * 釘值取自加提示前的父版 legacy.json（git show a2606a96^:tests/fixtures/unify-a10/legacy.json）。
 * D10 R4（主控裁定 16）：測試模式說明的主機改成官方文件的 test-onlinepay.jkopay.app；比對前把新主機換回
 * 舊字 uat-api.jkopay.com，其餘位元組仍要與加提示前完全相同（另核頁面裡只有新主機、沒有舊字）。
 */
const SH_R4_HOST_NEW = 'test-onlinepay.jkopay.app';
const SH_R4_HOST_OLD = 'uat-api.jkopay.com';
const SH_PREHINT_PINS = [
	'empty'      => [ '4b87ca5550786b2242f379b8a01a337e562e1b64d75be0ff973e71824e85cf38', 7012 ],
	'configured' => [ 'a37577d8954773f90b0387daf442bf215e0bb89250ead229dcbb9afe4003949f', 9494 ],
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
					$prior = str_replace( SH_R4_HOST_NEW, SH_R4_HOST_OLD, $html );
					$check( $label . '：達標，舊頁與加提示前逐位元組相同（沒有多出的空白；主機字換回舊字後比對）',
						SH_PREHINT_PINS[ $case_id ][0] === hash( 'sha256', $prior ) && SH_PREHINT_PINS[ $case_id ][1] === strlen( $prior )
						&& str_contains( $html, SH_R4_HOST_NEW ) && ! str_contains( $html, SH_R4_HOST_OLD ) );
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
