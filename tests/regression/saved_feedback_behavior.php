<?php
/**
 * 街口設定頁「設定已儲存」：核心有右下浮出通知（YSAdminNoticePartial::feedback，YS CART 3.0.5 起）時只交給浮出通知，
 * 不在頁面頂部畫帶框提示；核心沒有時照舊（舊頁用 WordPress 提示外框、重做頁用核心提示元件）。
 *
 *   S1 樣板原始碼：兩種頁面都先問核心有沒有 feedback，再決定走浮出通知或照舊。
 *   S2 有浮出通知的核心（YS_CART_CORE_ROOT）：舊頁（核心 2.x、V3 一般頁）與重做頁各畫一次，「設定已儲存」只出現在
 *      一個 data-ysca-operation-feedback="success" 的隱藏元素裡，帶結果參數 ys_ec_jkopay_saved（重新整理不再跳）。
 *   S3 已知儲存失敗（provider_lifecycle_save_failed）：不出現成功訊息；失敗訊息交給一個 danger 浮出通知（帶結果參數
 *      ys_ec_jkopay_error、ys_ec_jkopay_saved），並在原位留一行紅字（核心 line，role=alert），不畫帶框提示。
 *   S4 沒有浮出通知的核心（--fallback-core-root）：三種畫法都照舊顯示提示，不出浮出通知標記；儲存失敗照舊是 role=alert 的提示。
 *
 * 用法：YS_CART_CORE_ROOT=<有 feedback 的 Core 匯出> php -n -d sys_temp_dir=<暫存目錄> tests/regression/saved_feedback_behavior.php \
 *         --fallback-core-root=<沒有 feedback 的 Core 匯出>
 * 非真人瀏覽器驗收；浮出通知在真瀏覽器上的樣子要在 DEV 看。
 */

declare( strict_types=1 );

$pass  = 0;
$fail  = 0;
$check = static function ( bool $ok, string $label ) use ( &$pass, &$fail ): void {
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
};
$arg = static function ( string $name ): string {
	foreach ( array_slice( $GLOBALS['argv'], 1 ) as $item ) {
		if ( str_starts_with( $item, '--' . $name . '=' ) ) {
			return rtrim( str_replace( '\\', '/', substr( $item, strlen( $name ) + 3 ) ), '/' );
		}
	}
	return '';
};

$root          = rtrim( str_replace( '\\', '/', dirname( __DIR__, 2 ) ), '/' );
$feedback_core = getenv( 'YS_CART_CORE_ROOT' );
$fallback_core = $arg( 'fallback-core-root' );
$has_feedback  = static function ( string $core ): bool {
	$file = $core . '/src/Admin/Partials/YSAdminNoticePartial.php';
	return is_file( $file ) && str_contains( (string) file_get_contents( $file ), 'public static function feedback(' );
};
if ( ! is_string( $feedback_core ) || ! is_file( $feedback_core . '/tests/Support/src-autoload.php' ) || ! is_file( $fallback_core . '/tests/Support/src-autoload.php' ) ) {
	fwrite( STDERR, "HOST_GATE: set YS_CART_CORE_ROOT to a core export with feedback and pass --fallback-core-root to one without it.\n" );
	exit( 2 );
}
if ( ! $has_feedback( $feedback_core ) || $has_feedback( $fallback_core ) ) {
	fwrite( STDERR, "HOST_GATE: YS_CART_CORE_ROOT must have YSAdminNoticePartial::feedback and --fallback-core-root must not.\n" );
	exit( 2 );
}

$saved_text = '街口支付設定已儲存。';
$failed_text = '設定未完整儲存，請重新整理後再試。';

echo "## S1 樣板原始碼\n";
$kh     = (string) file_get_contents( $root . '/templates/admin/gateways/jkopay-settings-kh.php' );
$legacy = (string) file_get_contents( $root . '/templates/admin/gateways/jkopay-settings.php' );
$check(
	str_contains( $kh, "if ( method_exists( Notice::class, 'feedback' ) ) {\n\t\tNotice::feedback( [ 'text' => __( '{$saved_text}', 'ys-cart' ), 'tone' => 'success', 'query_keys' => [ 'ys_ec_jkopay_saved' ] ] );\n\t} else {\n\t\tNotice::render( [ 'tone' => 'success', 'text' => esc_html__( '{$saved_text}', 'ys-cart' ) ] );\n\t}" ),
	'S1 重做頁：有 feedback 走浮出通知，沒有照舊用核心提示'
);
$check(
	str_contains( $legacy, "<?php if ( \$saved ) : ?><?php if ( class_exists( YSAdminNoticePartial::class ) && method_exists( YSAdminNoticePartial::class, 'feedback' ) ) : ?><?php" )
	&& str_contains( $legacy, "YSAdminNoticePartial::feedback( [ 'text' => __( '{$saved_text}', 'ys-cart' ), 'tone' => 'success', 'query_keys' => [ 'ys_ec_jkopay_saved' ] ] );\n        ?><?php else : ?>\n        <div class=\"notice notice-success is-dismissible\">\n            <p><?php esc_html_e( '{$saved_text}', 'ys-cart' ); ?></p>\n        </div>\n    <?php endif; ?><?php endif; ?>" ),
	'S1 舊頁：有 feedback 走浮出通知，沒有照舊用 WordPress 提示外框（外框那段原樣保留）'
);

$fixture_path = $root . '/tests/fixtures/unify-a10/legacy.json';
$fixture      = json_decode( (string) file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );
$base_case    = null;
foreach ( $fixture['cases'] as $item ) {
	if ( 'configured' === $item['id'] ) {
		$base_case = $item;
	}
}
$flags  = [ '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), '-d', 'date.timezone=UTC', '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', '-d', 'log_errors=0' ];
$render = static function ( string $core, string $mode, array $case ) use ( $root, $fixture_path, $flags ): array {
	$env                      = getenv();
	$env['YS_CART_CORE_ROOT'] = $core;
	$command                  = array_merge( [ PHP_BINARY ], $flags, [ $root . '/tests/Support/unify-a10-render-probe.php', $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture_path ] );
	$process                  = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, $env, [ 'bypass_shell' => true ] );
	if ( ! is_resource( $process ) ) {
		return [ 'html' => '', 'error' => 'could not start the render probe' ];
	}
	fclose( $pipes[0] );
	$stdout = (string) stream_get_contents( $pipes[1] );
	$stderr = (string) stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$rc = proc_close( $process );
	if ( 0 !== $rc || '' !== $stderr ) {
		return [ 'html' => '', 'error' => 'rc=' . $rc . ' ' . $stderr ];
	}
	return json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR ) + [ 'error' => '' ];
};
$dom = static function ( string $html ): DOMXPath {
	$d = new DOMDocument();
	libxml_use_internal_errors( true );
	$d->loadHTML( '<?xml encoding="UTF-8">' . $html );
	libxml_clear_errors();
	return new DOMXPath( $d );
};
$modes = [ 'core2' => '核心 2.x 舊頁', 'v3-legacy' => 'V3 一般頁', 'kh' => 'V3 重做頁' ];

echo "## S2 有浮出通知的核心\n";
foreach ( $modes as $mode => $mode_name ) {
	$result = $render( $feedback_core, $mode, $base_case );
	$html   = (string) $result['html'];
	$x      = $dom( $html );
	$toast  = $x->query( '//span[@hidden and @data-ysca-operation-feedback="success" and @data-ysca-operation-query="ys_ec_jkopay_saved" and normalize-space(.)="' . $saved_text . '"]' );
	$check( '' === $result['error'] && '' !== $html, "S2 {$mode_name}：畫得出來" . ( '' !== $result['error'] ? '（' . trim( $result['error'] ) . '）' : '' ) );
	$check( 1 === $toast->length && 1 === substr_count( $html, $saved_text ), "S2 {$mode_name}：「設定已儲存」只交給一個浮出通知，帶結果參數" );
	$check( ! str_contains( $html, 'notice-success' ) && 0 === $x->query( '//*[contains(concat(" ",normalize-space(@class)," ")," alert-success ")]' )->length, "S2 {$mode_name}：頁面頂部沒有成功的帶框提示" );
}

echo "## S3 已知儲存失敗\n";
$failed        = $base_case;
$failed['get'] = [ 'ys_ec_jkopay_saved' => '1', 'ys_ec_jkopay_error' => 'provider_lifecycle_save_failed' ];
foreach ( $modes as $mode => $mode_name ) {
	$result = $render( $feedback_core, $mode, $failed );
	$html   = (string) $result['html'];
	$check( '' === $result['error'] && '' !== $html && ! str_contains( $html, $saved_text ) && ! str_contains( $html, 'data-ysca-operation-feedback="success"' ), "S3 {$mode_name}：儲存失敗時不出現成功訊息" );
	$x     = $dom( $html );
	$toast = $x->query( '//span[@hidden and @data-ysca-operation-feedback="danger" and @data-ysca-operation-query="ys_ec_jkopay_error ys_ec_jkopay_saved" and normalize-space(.)="' . $failed_text . '"]' );
	$line  = $x->query( '//div[contains(concat(" ",normalize-space(@class)," ")," ysca-notice-line ") and @role="alert" and normalize-space(.)="' . $failed_text . '"]' );
	$check( 1 === $toast->length && 1 === $line->length && 2 === substr_count( $html, $failed_text ), "S3 {$mode_name}：儲存失敗交給一個 danger 浮出通知（帶結果參數），並在原位留一行 role=alert 的紅字，沒有帶框提示" );
}

echo "## S4 沒有浮出通知的核心\n";
foreach ( $modes as $mode => $mode_name ) {
	$result = $render( $fallback_core, $mode, $base_case );
	$html   = (string) $result['html'];
	$check( '' === $result['error'] && '' !== $html, "S4 {$mode_name}：畫得出來" . ( '' !== $result['error'] ? '（' . trim( $result['error'] ) . '）' : '' ) );
	$legacy_box = str_contains( $html, "<div class=\"notice notice-success is-dismissible\">\n            <p>{$saved_text}</p>\n        </div>" );
	$check( 1 === substr_count( $html, $saved_text ) && ! str_contains( $html, 'data-ysca-operation-feedback' ) && ( 'kh' === $mode ? ! $legacy_box : $legacy_box ), "S4 {$mode_name}：照舊顯示提示，沒有浮出通知標記" );
	$result = $render( $fallback_core, $mode, $failed );
	$html   = (string) $result['html'];
	$x      = $dom( $html );
	$check( '' === $result['error'] && 1 === substr_count( $html, $failed_text ) && 1 === $x->query( '//*[@role="alert" and contains(., "' . $failed_text . '")]' )->length && ! str_contains( $html, 'data-ysca-operation-feedback' ) && ! str_contains( $html, 'ysca-notice-line' ), "S4 {$mode_name}：儲存失敗照舊是 role=alert 的提示，沒有浮出通知標記" );
}

echo "\nsaved feedback: PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 || 0 === $pass ? 1 : 0 );
