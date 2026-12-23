<?php
/** A10：真實核心元件、不可變的舊介面位元組，以及表單與前端掛點對照。 */
declare( strict_types=1 );

$root = dirname( __DIR__, 2 );
$fixture_path = $root . '/tests/fixtures/unify-a10/legacy.json';
$fixture = json_decode( file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );
$core = getenv( 'YS_CART_CORE_ROOT' );
if ( ! is_string( $core ) || ! is_file( $core . '/tests/Support/src-autoload.php' ) ) {
	fwrite( STDERR, "HOST_GATE: set YS_CART_CORE_ROOT to the V3 core export; no core source is vendored.\n" ); exit( 2 );
}
$render_inputs = [ $root . '/' . $fixture['source'], $root . '/' . $fixture['kh_template'], $core . '/src/Admin/Ui/YSAdminUi.php', $core . '/tests/Support/src-autoload.php', ...( glob( $core . '/src/Admin/Partials/*.php' ) ?: [] ) ];
if ( null !== $fixture['legacy_template'] ) { $render_inputs[] = $root . '/' . $fixture['legacy_template']; }
foreach ( $render_inputs as $path ) {
	if ( str_contains( file_get_contents( $path ), "\r\n" ) ) { fwrite( STDERR, "HOST_GATE: CRLF rendering input {$path}; use an exact Git-object export; do not normalize golden output.\n" ); exit( 2 ); }
}
$run_dir = sys_get_temp_dir() . '/ys-a10-' . $fixture['slug'] . '-' . gmdate( 'Ymd\THis\Z' ) . '-' . getmypid();
if ( ! mkdir( $run_dir, 0777, true ) ) { throw new RuntimeException( 'Cannot retain child raw.' ); }
$pass = $fail = 0;
function a10_check( string $name, bool $ok ): void {
	global $pass, $fail;
	if ( $ok ) { ++$pass; echo "[PASS] {$name}\n"; } else { ++$fail; echo "[FAIL] {$name}\n"; }
}
function a10_probe( string $mode, array $case ): array {
	global $root, $fixture_path, $run_dir;
	$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), $root . '/tests/Support/unify-a10-render-probe.php', $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture_path ];
	$out = $run_dir . '/' . $case['id'] . '-' . $mode;
	$process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $out . '.stdout', 'x' ], 2 => [ 'file', $out . '.stderr', 'x' ] ], $pipes, $root, null, [ 'bypass_shell' => true, 'create_new_console' => false ] );
	if ( ! is_resource( $process ) ) { throw new RuntimeException( 'Cannot run renderer.' ); }
	fclose( $pipes[0] ); $rc = proc_close( $process );
	$raw = file_get_contents( $out . '.stdout' ); $error = file_get_contents( $out . '.stderr' );
	if ( 0 !== $rc || '' !== $error ) { throw new RuntimeException( 'Renderer failed: ' . $out . ' rc=' . $rc . ' ' . $error ); }
	return json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
}
function a10_dom( string $html ): array {
	$d = new DOMDocument(); libxml_use_internal_errors( true );
	$d->loadHTML( '<?xml encoding="UTF-8">' . $html ); libxml_clear_errors();
	return [ $d, new DOMXPath( $d ) ];
}
function a10_controls( string $html, bool $legacy = false ): array {
	[ $d, $x ] = a10_dom( $html ); $result = []; $unnamed = 0;
	foreach ( $x->query( '//input|//select|//textarea' ) as $n ) {
		$row = [ 'name' => $n->getAttribute( 'name' ), 'tag' => $n->tagName ];
		$id = $n->getAttribute( 'id' );
		// 舊頁缺少的 id 只按固定命名補期望，既有 id 則逐字保存。
		if ( $legacy && '' === $id && 'hidden' !== $n->getAttribute( 'type' ) ) { $id = '' !== $row['name'] ? $row['name'] : 'ys-newebpay-callback-' . [ 'notify', 'return', 'store', 'shipping' ][ $unnamed++ ]; }
		$row['id'] = $id;
		foreach ( [ 'type', 'value', 'autocomplete', 'placeholder', 'pattern', 'maxlength', 'min', 'max', 'step', 'spellcheck' ] as $a ) { if ( $n->hasAttribute( $a ) ) { $row[ $a ] = $n->getAttribute( $a ); } }
		foreach ( [ 'checked', 'required', 'disabled', 'readonly' ] as $a ) { $row[ $a ] = $n->hasAttribute( $a ); }
		if ( 'select' === $n->tagName ) {
			$row['options'] = [];
			foreach ( $n->getElementsByTagName( 'option' ) as $o ) { $row['options'][] = [ $o->getAttribute( 'value' ), $o->hasAttribute( 'selected' ), $o->hasAttribute( 'disabled' ) ]; }
		}
		$result[] = $row;
	}
	usort( $result, static fn( $a, $b ) => $a['name'] <=> $b['name'] );
	return $result;
}

$source = file_get_contents( $root . '/' . $fixture['source'] );
$template = file_get_contents( $root . '/' . $fixture['kh_template'] );
a10_check( 'Khamba template uses only Partial emitters; zero handwritten HTML and ysca classes', ! preg_match( '/<[A-Za-z!\/]|ysca-/', $template ) );
a10_check( 'Markup selection detects the method and asks the request predicate', str_contains( $source, "method_exists( YSAdminAssets::class, 'is_rebuilt_request' ) && YSAdminAssets::is_rebuilt_request()" ) );
a10_check( 'No addon JS or CSS is introduced for presentation', ! str_contains( $template, '<script' ) && ! str_contains( $template, '<style' ) );
foreach ( $fixture['cases'] as $case ) {
	$label = $case['id'];
	$legacy = a10_probe( 'core2', $case );
	a10_check( $label . ' core 2.x output equals the pinned parent bytes', hash( 'sha256', $legacy['html'] ) === $case['sha256'] && $legacy['status'] === $case['status'] );
	$old_v3 = a10_probe( 'v3-legacy', $case );
	a10_check( $label . ' V3 predicate=false remains the same legacy bytes', $old_v3['html'] === $legacy['html'] && $old_v3['status'] === $legacy['status'] );
	$kh = a10_probe( 'kh', $case );
	a10_check( $label . ' method absence, false and true fixtures remain distinct', [ true, false, null ] === $legacy['predicate_fixture'] && [ true, true, false ] === $old_v3['predicate_fixture'] && [ true, true, true ] === $kh['predicate_fixture'] );
	a10_check( $label . ' opt-in preserves other providers and claims only empty action', $kh['routes'] === [ 'another-addon' => [ 'edit' ], $fixture['page'] => [ '' ] ] );
	if ( 403 === $case['status'] ) {
		a10_check( $label . ' manage_options denial emits no content in either mode', 403 === $kh['status'] && '' === $kh['html'] && '' === $legacy['html'] ); continue;
	}
	[ $d, $x ] = a10_dom( $kh['html'] );
	a10_check( $label . ' Khamba fields preserve id/name/type/value/placeholder/required and constraints', a10_controls( $kh['html'] ) === a10_controls( $legacy['html'], true ) );
	a10_check( $label . ' classic POST URL, action and nonce stay intact', 1 === $x->query( '//form[@method="post" and @action="https://a10.example.test/wp-admin/admin-post.php"]' )->length && 1 === $x->query( '//input[@name="_wpnonce" and @value="fixture-' . $fixture['nonce'] . '"]' )->length );
	a10_check( $label . ' no ciphertext/secret value is disclosed', ! str_contains( $kh['html'], 'A10-CIPHERTEXT-' ) && 0 === $x->query( '//input[@type="password" and @value!=""]' )->length );
	a10_check( $label . ' real core Partials produce Khamba card and zero legacy visual classes', $x->query( '//*[contains(concat(" ",normalize-space(@class)," ")," card-x ")]' )->length > 0 && 0 === $x->query( '//*[contains(concat(" ",normalize-space(@class)," ")," card-body ") or contains(concat(" ",normalize-space(@class)," ")," ysca-input ") or contains(concat(" ",normalize-space(@class)," ")," btn-primary ")]' )->length );
	// 完整掃描每個 class；只認固定核心元件的身分掛點與重做頁樣式。
	$allowed_classes = explode( ' ', 'alert alert-link alert-success alert-warning align-items-center bg-transparent border-0 btn-dark-x btn-soft card-head card-x col-12 col-md-6 col-sm-4 col-sm-8 col-xl-3 column-gap-3 column-gap-4 d-block d-flex flex-nowrap flex-wrap form-check form-check-input form-check-label form-control form-label form-select form-switch form-text fs-5 fw-bold fw-normal fw-semibold g-3 gap-1 gap-2 gap-3 icon-btn input-group mb-0 on pref-row row row-gap-1 row-gap-2 sm sm-btn small tabs text-body-secondary text-break vstack ys-ec-password-toggle ysca-btn ysca-btn--primary ysca-btn--sm ysca-card ysca-description-list ysca-field ysca-field-unit ysca-kh ysca-notice ysca-notice--success ysca-notice--warning ysca-radio-note ysca-stack-md ysca-switch-state__off ysca-switch-state__on ysca-tabs ysca-tabs--navigation' );
	$unknown = []; foreach ( $x->query( '//*[@class]' ) as $n ) { foreach ( preg_split( '/\s+/', trim( $n->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $c ) { if ( ! in_array( $c, $allowed_classes, true ) ) { $unknown[] = $c; } } }
	a10_check( $label . ' every emitted class belongs to the pinned core vocabulary', [] === $unknown );
	$unnamed = [];
	foreach ( $x->query( '//input[not(@type="hidden")]|//select|//textarea' ) as $node ) {
		$id = $node->getAttribute( 'id' );
		if ( '' === $id || 0 === $x->query( '//label[@for="' . $id . '"]' )->length ) { $unnamed[] = $id; }
	}
	a10_check( $label . ' every visible field has a connected visible label', [] === $unnamed );
	$unsafe = 0;
	foreach ( $x->query( '//*' ) as $node ) { foreach ( $node->attributes as $attr ) { if ( 'style' === $attr->name || str_starts_with( strtolower( $attr->name ), 'on' ) ) { ++$unsafe; } } }
	a10_check( $label . ' no inline style, event handler or script; hostile merchant stays escaped', 0 === $unsafe && 0 === $x->query( '//script|//img[@src="x"]' )->length );
	if ( 'jkopay' === $fixture['slug'] ) {
		a10_check( $label . ' both password toggles keep the frozen JS class and exact targets', 1 === $x->query( '//button[contains(concat(" ",normalize-space(@class)," ")," ys-ec-password-toggle ") and @data-target="ys_ec_jkopay_api_key"]' )->length && 1 === $x->query( '//button[contains(concat(" ",normalize-space(@class)," ")," ys-ec-password-toggle ") and @data-target="ys_ec_jkopay_secret_key"]' )->length );
		foreach ( [ '在結帳頁顯示街口支付選項', '執行環境', '正式環境', '測試環境' ] as $text ) { a10_check( $label . ' original toggle description stays visible ' . $text, str_contains( $d->textContent, $text ) ); }
		// The test-mode toggle became two side-by-side options; the go-live reminder sits in the note under the selected test option.
		a10_check( $label . ' test environment note is shown when the test option is selected', '0' === (string) ( $case['settings']['ys_ec_jkopay_test_mode'] ?? '1' ) || str_contains( $d->textContent, '目前是測試環境，不會真的扣款。上線前請改成「正式環境」，並換成正式環境的三組金鑰。' ) );
		// The go-live reminder lives only inside the test option's note (shown with that option), never as a standing field description.
		$reminder_outside = 0;
		foreach ( $x->query( '//text()[contains(., "上線前請改成「正式環境」")]' ) as $t ) {
			if ( 0 === $x->query( 'ancestor::*[starts-with(@id, "ys_ec_jkopay_test_mode-") and substring(@id, string-length(@id) - 4) = "-note"]', $t )->length ) { ++$reminder_outside; }
		}
		a10_check( $label . ' go-live reminder sits only in the test option note; no standing description', 0 === $reminder_outside && 0 === $x->query( '//*[@id="ys_ec_jkopay_test_mode-hint"]' )->length );
		// 畫面只寫店家看得懂的字；街口文件上的英文名稱放在 README 的對照表。欄位的 id、name 由上面逐欄位的比對看著。
		foreach ( [ 'Khamba' => $kh['html'], 'legacy' => $legacy['html'] ] as $ui => $page_html ) {
			[ $page_dom, $page_x ] = a10_dom( $page_html );
			$shown  = preg_replace( '/\s+/u', ' ', $page_dom->textContent );
			$jargon = array_filter( [ 'dummy probe', '/platform/', 'API Key + Secret Key', 'Webhook', 'HMAC 摘要送出', '（store_id）', '（onetime）', '（regular）', 'UAT', 'test-onlinepay', 'api_key' ], static fn( string $word ): bool => str_contains( $shown, $word ) );
			a10_check( $label . ' ' . $ui . ' page shows no JKoPay API terms: ' . implode( ' | ', $jargon ), [] === $jargon );
			$types = []; foreach ( $page_x->query( '//select[@name="ys_ec_jkopay_payment_type"]/option' ) as $o ) { $types[ $o->getAttribute( 'value' ) ] = trim( $o->textContent ); }
			a10_check( $label . ' ' . $ui . ' store and payment type labels are plain words', [ 'onetime' => '一次付款', 'regular' => '定期扣款' ] === $types && 1 === $page_x->query( '//label[@for="ys_ec_jkopay_store_id" and normalize-space(.)="商店 ID"]' )->length );
			a10_check( $label . ' ' . $ui . ' notification URL says where to paste it', str_contains( $shown, '付款結果通知網址' ) && str_contains( $shown, '請把這個網址填到街口商家後台的「Result URL」。' ) && str_contains( $shown, '/jkopay/' ) );
			a10_check( $label . ' ' . $ui . ' connection test says it creates no transaction', str_contains( $shown, '不會建立任何真實交易。' ) === ( 1 === $page_x->query( '//*[@id="ys-ec-jkopay-test-connection"]' )->length ) );
		}
		// 頁首不寫付款編號用哪一種格式；金鑰已經設定時，輸入框裡的字就夠了，下面不再寫一次，還沒設定時才寫說明。
		foreach ( [ 'Khamba' => $kh['html'], 'legacy' => $legacy['html'] ] as $ui => $page_html ) {
			[ $page_dom, $page_x ] = a10_dom( $page_html );
			$shown = preg_replace( '/\s+/u', ' ', $page_dom->textContent );
			a10_check( $label . ' ' . $ui . ' page has no order-number format line', ! str_contains( $shown, '編號統一' ) && ! str_contains( $shown, '沿用舊格式' ) );
			foreach ( [ 'api_key' => '會放在每次 API 請求的 api-key 標頭。', 'secret_key' => '用於計算 HMAC-SHA256 摘要。請妥善保密，切勿分享給第三方。' ] as $key => $explanation ) {
				$saved = '已設定，留空保留現有值；輸入新值即更新' === $page_x->evaluate( 'string(//input[@id="ys_ec_jkopay_' . $key . '"]/@placeholder)' );
				a10_check( $label . ' ' . $ui . ' ' . $key . ' is explained below the input only while it is not set', $saved !== str_contains( $shown, $explanation ) && ! str_contains( $shown, '金鑰不會顯示於此處' ) );
			}
		}
		$script_version = 'fixture-addon.' . substr( hash_file( 'sha256', $root . '/assets/js/admin/jkopay-test-connection.js' ), 0, 12 );
		a10_check( $label . ' modified script has a content-bound cache version and unchanged REST binding', $script_version === ( $kh['enqueues']['ys-ec-jkopay-test-connection']['version'] ?? null ) && 'https://a10.example.test/wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection' === ( $kh['localized']['ys-ec-jkopay-test-connection']['value']['endpoint'] ?? null ) && 'fixture-wp-rest' === ( $kh['localized']['ys-ec-jkopay-test-connection']['value']['nonce'] ?? null ) );
	}
	if ( 'paynow' === $fixture['slug'] ) {
		[ $ld, $lx ] = a10_dom( $legacy['html'] );
		$descriptions = [ '供應商狀態' => [ '由 YS CART 供應商管理控制' ], 'API 模式' => [ '目前送到 PayNow 測試環境', '目前送到 PayNow 正式 API' ], 'API 憑證' => [ '商店代號、加密金鑰、加密向量已保存', '請填入 PayNow API 憑證' ], '物流方法' => [ '方法啟用請到物流設定管理' ] ];
		foreach ( $descriptions as $title => $messages ) {
			$cards = $x->query( '//section[.//h5[text()="' . $title . '"]]' ); $expected = '';
			foreach ( $messages as $message ) { if ( str_contains( $ld->textContent, $message ) ) { $expected = $message; } }
			a10_check( $label . ' status card retains its original description ' . $title, '' !== $expected && 1 === $cards->length && str_contains( $cards->item( 0 )->textContent, $expected ) );
		}
	}
	foreach ( $fixture['js_ids'] as $id ) {
		[ $ld, $lx ] = a10_dom( $legacy['html'] );
		a10_check( $label . ' JS hook retains condition and identity ' . $id, $x->query( '//*[@id="' . $id . '"]' )->length === $lx->query( '//*[@id="' . $id . '"]' )->length );
	}
}
$missing = a10_probe( 'missing-class', $fixture['cases'][0] );
a10_check( 'Core without YSAdminAssets also renders the parent legacy UI', hash( 'sha256', $missing['html'] ) === $fixture['cases'][0]['sha256'] && [ false, false, null ] === $missing['predicate_fixture'] );
if ( 'jkopay' === $fixture['slug'] ) {
	$out = $run_dir . '/jkopay-status-node';
	$p = proc_open( [ 'node', $root . '/tests/regression/v30000_unify_a10_jkopay_status_behavior.mjs' ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $out . '.stdout', 'x' ], 2 => [ 'file', $out . '.stderr', 'x' ] ], $pipes, $root, null, [ 'bypass_shell' => true, 'create_new_console' => false ] );
	if ( ! is_resource( $p ) ) { throw new RuntimeException( 'Cannot run offline status probe.' ); }
	fclose( $pipes[0] ); $rc = proc_close( $p );
	a10_check( 'offline Node VM status behavior has no browser, network or inline style', 0 === $rc && '' === file_get_contents( $out . '.stderr' ) && str_contains( file_get_contents( $out . '.stdout' ), 'FAIL=0' ) );
}
echo 'A10 ' . $fixture['slug'] . ': PASS=' . $pass . ' FAIL=' . $fail . "\nRAW=" . $run_dir . "\n";
exit( $fail ? 1 : 0 );
