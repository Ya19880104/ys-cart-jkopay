<?php
/**
 * 街口設定頁（商店統一介面）的按鈕排法：
 *   - API Key、Secret Key 的「顯示」按鈕跟輸入框同一行（核心欄位元件的後綴按鈕），說明文字留在欄位下面；
 *   - 「儲存街口支付設定」照字寬，不被表單的直向堆疊拉成整行；
 *   - 付款結果通知網址在標題下面靠左，旁邊是核心的複製鈕（YS CART 3.0.6 起；較早的核心沒有這顆鈕，只有網址）。
 *
 * 用離線呈現探針（tests/Support/unify-a10-render-probe.php，子行程帶 -n）畫出真的核心元件，再看 DOM 結構。
 *
 * 用法：YS_CART_CORE_ROOT=<核心匯出> php -n -d sys_temp_dir=<暫存目錄> tests/regression/settings_inline_buttons_behavior.php
 * 非真人瀏覽器驗收；實際寬度要在瀏覽器上看。
 */

declare( strict_types=1 );

$root = rtrim( str_replace( '\\', '/', dirname( __DIR__, 2 ) ), '/' );
$core = getenv( 'YS_CART_CORE_ROOT' );
if ( ! is_string( $core ) || ! is_file( $core . '/tests/Support/src-autoload.php' ) ) {
	fwrite( STDERR, "HOST_GATE: set YS_CART_CORE_ROOT to the V3 core export; no core source is vendored.\n" );
	exit( 2 );
}

$pass  = 0;
$fail  = 0;
$check = static function ( bool $ok, string $label ) use ( &$pass, &$fail ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
};

$fixture_path = $root . '/tests/fixtures/unify-a10/legacy.json';
$fixture      = json_decode( (string) file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );
$flags        = [ '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), '-d', 'date.timezone=UTC', '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', '-d', 'log_errors=0' ];
$render       = static function ( array $case ) use ( $root, $fixture_path, $flags ): string {
	$command = array_merge( [ PHP_BINARY ], $flags, [ $root . '/tests/Support/unify-a10-render-probe.php', $root, 'kh', base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture_path ] );
	$process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, null, [ 'bypass_shell' => true ] );
	if ( ! is_resource( $process ) ) {
		return '';
	}
	fclose( $pipes[0] );
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	if ( 0 !== proc_close( $process ) || '' !== $stderr ) {
		echo '探針錯誤：' . $stderr . "\n";
		return '';
	}
	return (string) json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR )['html'];
};
// 核心的按鈕元件會不會畫複製鈕。
$core_copies = str_contains( (string) file_get_contents( $core . '/src/Admin/Partials/YSAdminButtonPartial.php' ), 'data-ysca-copy-value' );
echo 'MODE copy_button=' . ( $core_copies ? 'yes' : 'no' ) . "\n";
$has_class = static fn( string $name ): string => 'contains(concat(" ",normalize-space(@class)," ")," ' . $name . ' ")';

foreach ( $fixture['cases'] as $case ) {
	if ( ! in_array( $case['id'], [ 'empty', 'configured' ], true ) ) {
		continue;
	}
	$html = $render( $case );
	$dump = getenv( 'YS_SETTINGS_HTML_DIR' );
	if ( is_string( $dump ) && is_dir( $dump ) ) {
		file_put_contents( $dump . '/jkopay-' . $case['id'] . '.html', $html );
	}
	$document = new DOMDocument();
	libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="UTF-8"><body>' . $html . '</body>' );
	libxml_clear_errors();
	$x    = new DOMXPath( $document );
	$name = $case['id'];
	$check( '' !== $html && 1 === $x->query( '//form' )->length, $name . '：探針畫得出設定頁' );
	foreach ( [ 'ys_ec_jkopay_api_key' => 'API Key', 'ys_ec_jkopay_secret_key' => 'Secret Key' ] as $id => $label ) {
		$group  = '//div[' . $has_class( 'input-group' ) . '][input[@id="' . $id . '" and @type="password"]]';
		$button = $group . '/button[@type="button" and @data-target="' . $id . '" and @aria-label="顯示密碼" and ' . $has_class( 'ys-ec-password-toggle' ) . ']';
		$check( 1 === $x->query( $button )->length, $name . "：{$label} 的「顯示」按鈕跟輸入框在同一個輸入群組" );
		$check( 1 === $x->query( '//button[@data-target="' . $id . '"]' )->length, $name . "：{$label} 只有一顆「顯示」按鈕" );
		$check( 1 === $x->query( $button . '/preceding-sibling::input[@id="' . $id . '"]' )->length, $name . "：{$label} 的按鈕排在輸入框右邊" );
		$check( 1 === $x->query( '//div[' . $has_class( 'ysca-field' ) . '][label[@for="' . $id . '"]]//button[@data-target="' . $id . '"]' )->length, $name . "：{$label} 的按鈕在自己的欄位裡" );
	}
	$notify = '//div[' . $has_class( 'ysca-field' ) . '][span[normalize-space(.)="付款結果通知網址"]]';
	$url    = trim( (string) $x->evaluate( 'string(' . $notify . '/div[' . $has_class( 'd-flex' ) . ']/span)' ) );
	$copy   = $x->query( $notify . '/div/span/following-sibling::button[@type="button" and @aria-label="複製付款結果通知網址" and @data-ysca-copy-value="' . $url . '"]' )->length;
	$check( 1 === $x->query( $notify )->length && str_starts_with( $url, 'https://' ) && 0 === $x->query( '//dl' )->length, $name . '：付款結果通知網址在標題下面，跟其他欄位一樣靠左' );
	$check( ( $core_copies ? 1 : 0 ) === $copy && $copy === $x->query( $notify . '//button' )->length, $name . '：核心有複製鈕時放一顆在網址旁邊，複製的就是這個網址；沒有時不放' );
	$check( '請把這個網址填到街口商家後台的「Result URL」。' === trim( (string) $x->evaluate( 'string(' . $notify . '/div[' . $has_class( 'form-text' ) . '])' ) ), $name . '：網址下面的灰字說明要填到哪裡' );
	$submit = '//form//button[@type="submit" and normalize-space(.)="儲存街口支付設定"]';
	$check( 1 === $x->query( $submit )->length, $name . '：只有一顆儲存按鈕' );
	$parent = $x->query( $submit . '/..' )->item( 0 );
	$class  = $parent instanceof DOMElement ? ' ' . $parent->getAttribute( 'class' ) . ' ' : '';
	$check( 'div' === ( $parent?->nodeName ?? '' ) && str_contains( $class, ' d-flex ' ) && ! str_contains( $class, ' vstack ' ), $name . '：儲存按鈕放在水平成組裡，照字寬' );
}

echo "\nsettings inline buttons: PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 || 0 === $pass ? 1 : 0 );
