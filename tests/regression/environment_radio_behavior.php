<?php
/**
 * 街口設定頁的執行環境：並排「正式環境」（'0'）「測試環境」（'1'），選到測試時選項下面出灰字（帶 id，測試選項的 input
 * 用 aria-describedby 指向它）；頁面頂部不再另放跟灰字同句的測試模式提示。存值照舊 '0'／'1'（存檔另見
 * provider_lifecycle_settings_contract 的 env-* 案例）。
 *
 *   E1 真的 Field Partial：外掛看核心 YSAdminUi::supports( 'field.radio_inline' ) 選路。YS CART a202259e（3.0.6）公布這個能力，
 *      走中央 radio_group（inline、checked_note）；b571dfb3（3.0.2.1）、7e8997df（3.0.5）沒有，走外掛畫的同款標記
 *      （6668f52d 的 Field 已會並排、但 Ui 還沒公布能力名，也走退路）。一般頁與重做頁各比對整段 HTML，會載入的核心檔逐檔釘 SHA256。
 *      選路本身（有 supports 只看能力名、沒有 supports 才看中央輸出）見 environment_support_behavior。
 *   E2 樣板原始碼：重做頁交給 render_environment_field()；舊頁用核心既有的選項清單 class，沒有測試模式勾選框。
 *   E3 離線呈現探針（tests/Support/unify-a10-render-probe.php，子行程帶 -n）：舊頁（核心 2.x、V3 一般頁）與重做頁
 *      實際畫出的兩個選項、勾選、灰字，以及重做頁與舊頁的控制項逐項相同。
 *
 * 用法：YS_CART_CORE_ROOT=<Core 匯出> php -n -d sys_temp_dir=<暫存目錄> tests/regression/environment_radio_behavior.php \
 *         [--radio-core-root=<E1 用的核心匯出；預設用 --core-root>] [--core-root=<Core 匯出>]
 * 非真人瀏覽器驗收；畫面在真瀏覽器上的樣子要在 DEV 看。
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce\Admin {
	/** 重做頁開關（真的 YSAdminAssets 要讀 WordPress 的畫面資訊）。 */
	final class YSAdminAssets {
		public static bool $rebuilt = false;
		public static function is_rebuilt_request(): bool {
			return self::$rebuilt;
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	function esc_html( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
	function esc_attr( mixed $value ): string {
		return esc_html( $value );
	}
	function esc_url( mixed $value ): string {
		return esc_attr( $value );
	}
	function esc_textarea( mixed $value ): string {
		return esc_html( $value );
	}
	function __( string $text, string $domain = '' ): string {
		return $text;
	}
	function esc_html__( string $text, string $domain = '' ): string {
		return esc_html( $text );
	}

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
	};
	$finish = static function () use ( &$pass, &$fail ): never {
		echo "\nenvironment radio: PASS={$pass} FAIL={$fail}\n";
		exit( $fail > 0 || 0 === $pass ? 1 : 0 );
	};
	$arg = static function ( string $name ): string {
		foreach ( array_slice( $GLOBALS['argv'], 1 ) as $item ) {
			if ( str_starts_with( $item, '--' . $name . '=' ) ) {
				return rtrim( str_replace( '\\', '/', substr( $item, strlen( $name ) + 3 ) ), '/' );
			}
		}
		return '';
	};

	$root       = rtrim( str_replace( '\\', '/', dirname( __DIR__, 2 ) ), '/' );
	$probe_core = getenv( 'YS_CART_CORE_ROOT' );
	$radio_core = '' !== $arg( 'radio-core-root' ) ? $arg( 'radio-core-root' ) : $arg( 'core-root' );
	if ( ! is_string( $probe_core ) || ! is_file( $probe_core . '/tests/Support/src-autoload.php' ) || ! is_file( $radio_core . '/src/Admin/Partials/YSAdminFieldPartial.php' ) ) {
		fwrite( STDERR, "HOST_GATE: set YS_CART_CORE_ROOT to the V3 core export and pass --core-root (or --radio-core-root); no core source is vendored.\n" );
		exit( 2 );
	}

	$label      = '執行環境';
	$production = '正式環境';
	$test       = '測試環境';
	$uat_note   = '目前是測試環境，不會真的扣款。';
	$hint       = '上線前請改成「正式環境」，並換成正式環境的三組金鑰。';
	// 上線前改選正式的提醒併進灰字：只在選到測試時出現，選正式時不出現；欄位本身沒有常駐說明。
	$note       = $uat_note . $hint;

	echo "## E1 真的 Field Partial\n";
	$shared_305 = [
		'src/Admin/Partials/YSAdminHelpTipPartial.php' => '82A55DCF27AB2C66A28F6194FDE91FAAF54A9B95CA4F79A398737C4622D15B53',
		'src/Admin/Ui/YSAdminUi.php'                   => 'BAF6D10B11FF1E3DDFC704780EC542744C4940F1B287C5DF7CFE5E43000A1808',
		'src/Admin/Partials/YSAdminIconPartial.php'    => '87B209D122DF113C3E8692ECF36165847D85251C8A1AF7240A6EAC59EC9CE0FB',
		'src/Admin/Partials/YSAdminTextPartial.php'    => 'E7D757624D2A735FE21DD3C5518DF0A8FF4046895E272F5DC58F706712A8DC22',
	];
	$sources = [
		'F7AE9279C93CF37E3B88A541EF836BBC12D2B15D8BD4D79A45F3BDE7FC8441B8' => [ 'b571dfb3', 'fallback', [
			'src/Admin/Partials/YSAdminHelpTipPartial.php' => 'E4DEBEE5174E5BC2DEB88DE936756FB6A9295E1EC9FDABA5CDD81A00691B0A34',
			'src/Admin/Ui/YSAdminUi.php'                   => '43E495793C9DA498A09BA78B5DAB0CB1E56CD12E9479510368AFD8E4D771DE7B',
			'src/Admin/Partials/YSAdminIconPartial.php'    => '8FD345A59DB7CBC9E78753A7A028EB9273650B255DCB617F8B00F15554670726',
			'src/Admin/Partials/YSAdminTextPartial.php'    => 'EB2220A29C099CEC42B389A0718873FF39509FD4C26D69CFCCA9DE16ECA778C4',
		] ],
		'2839A71B1D832E2D1A942565E17B29E5F2E68235852CDEDC6282C8AA1121103F' => [ '7e8997df', 'fallback', $shared_305 ],
		'A2246B8040746EA89542307A30BDE7CFEB9432166672A79A0D3B577138356D28' => [ '6668f52d', 'fallback', $shared_305 ],
		'825BE20D8CD47217D489B7DF8E81160A6CCBD1FD48016ABC9E2FB8B61FD9CF70' => [ 'a202259e', 'central', [ 'src/Admin/Ui/YSAdminUi.php' => '57E199990E35DBDC7B65774B7E1B894C5EA89C088F4ACD131894B14F4D0DE88B' ] + $shared_305 ],
	];
	$field_sha = strtoupper( (string) hash_file( 'sha256', $radio_core . '/src/Admin/Partials/YSAdminFieldPartial.php' ) );
	$check( isset( $sources[ $field_sha ] ), 'E1 固定核心來源：Field Partial 是認得的提交' );
	if ( ! isset( $sources[ $field_sha ] ) ) {
		$finish();
	}
	[ $source, $path, $pins ] = $sources[ $field_sha ];
	$pins['src/Admin/Partials/YSAdminFieldPartial.php'] = $field_sha;
	$pinned = true;
	foreach ( $pins as $file => $sha ) {
		$pinned = $pinned && is_file( $radio_core . '/' . $file ) && hash_equals( $sha, strtoupper( (string) hash_file( 'sha256', $radio_core . '/' . $file ) ) );
	}
	$check( $pinned, 'E1 ' . $source . ' 會載入的核心檔都符合釘值（' . count( $pins ) . ' 檔）' );
	spl_autoload_register(
		static function ( string $class ) use ( $radio_core, $pins ): void {
			$prefix = 'YangSheep\\Ecommerce\\';
			$file   = 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( str_starts_with( $class, $prefix ) && isset( $pins[ $file ] ) ) {
				require_once $radio_core . '/' . $file;
			}
		}
	);
	// 固定來源本身：中央那條路的核心公布 field.radio_inline，退路的核心沒有公布（3.0.2 起都有 supports）。
	$check(
		$pinned && method_exists( \YangSheep\Ecommerce\Admin\Ui\YSAdminUi::class, 'supports' ) && ( 'central' === $path ) === \YangSheep\Ecommerce\Admin\Ui\YSAdminUi::supports( 'field.radio_inline' ),
		'E1 ' . $source . ' 只有中央那條路公布 field.radio_inline'
	);
	require_once $root . '/src/Gateway/Jkopay/YSJkopaySettings.php';
	$settings_class = '\\YangSheep\\YSCartJkopay\\Gateway\\Jkopay\\YSJkopaySettings';
	$has_method     = method_exists( $settings_class, 'render_environment_field' );
	$check( $has_method, 'E1 設定類別提供 render_environment_field()' );
	foreach ( [ 'mirbal' => false, 'khamba' => true ] as $mode => $rebuilt ) {
		\YangSheep\Ecommerce\Admin\YSAdminAssets::$rebuilt = $rebuilt;
		foreach ( [ true, false ] as $test_mode ) {
			$html = '';
			if ( $has_method && $pinned ) {
				ob_start();
				$settings_class::render_environment_field( $test_mode, $label, $production, $test, $note );
				$html = (string) ob_get_clean();
			}
			$value       = $test_mode ? '1' : '0';
			$hidden_note = 'central' === $path && $rebuilt;
			// 灰字帶 id（選項 id-note），並串進該選項 input 的 aria-describedby（a202259e 中央元件的標記，退路照抄）。
			$option      = static fn( int $i, string $option_value, string $text, bool $with_note ): string => '<div class="form-check"><input type="radio" class="form-check-input" id="ys_ec_jkopay_test_mode-' . $i . '" name="ys_ec_jkopay_test_mode" value="' . $option_value . '"'
				. ( $option_value === $value ? ' checked' : '' ) . ( $with_note ? ' aria-describedby="ys_ec_jkopay_test_mode-' . $i . '-note"' : '' )
				. '><label class="form-check-label" for="ys_ec_jkopay_test_mode-' . $i . '">' . $text . '</label>'
				. ( $with_note ? '<div class="form-text ysca-radio-note" id="ys_ec_jkopay_test_mode-' . $i . '-note">' . $note . '</div>' : '' ) . '</div>';
			$title_class = $rebuilt ? 'form-label small fw-semibold d-block' : 'form-label d-block';
			$expected    = '<div class="ysca-field">'
				. ( 'central' === $path
					? '<span class="' . $title_class . '" id="ys_ec_jkopay_test_mode-label">執行環境</span><div class="d-flex flex-wrap column-gap-4 row-gap-2" role="radiogroup" aria-labelledby="ys_ec_jkopay_test_mode-label">'
					: '<span class="' . $title_class . '">執行環境</span><div class="d-flex flex-wrap column-gap-4 row-gap-2" role="radiogroup" aria-label="執行環境">' )
				. $option( 0, '0', $production, false )
				. $option( 1, '1', $test, $test_mode || $hidden_note )
				. '</div></div>';
			$case = 'E1 ' . $source . ' ' . $mode . ' ' . ( $test_mode ? '測試' : '正式' );
			$check( $expected === $html, $case . '：並排兩個選項逐位元組（' . $path . '）' );
			$check( 1 === substr_count( $html, 'role="radiogroup"' ) && ! str_contains( $html, 'vstack' ) && ! str_contains( $html, '<!--' ) && ! str_contains( $html, 'type="checkbox"' ), $case . '：只畫一次、沒有直排、沒有缺件註記、沒有勾選框' );
			$check( 0 === preg_match( '/\sstyle=|<script|\son[a-z]+=/i', $html ), $case . '：沒有行內樣式或腳本' );
			$check( ( $test_mode || $hidden_note ) === str_contains( $html, $note ), $case . '：灰字只跟著測試環境' );
			$check( ( $test_mode || $hidden_note ) === str_contains( $html, $hint ) && ! str_contains( $html, 'ys_ec_jkopay_test_mode-hint' ), $case . '：上線提醒在灰字裡，選正式時不出現，沒有常駐說明' );
		}
	}

	echo "## E2 樣板原始碼\n";
	$kh     = (string) file_get_contents( $root . '/templates/admin/gateways/jkopay-settings-kh.php' );
	$legacy = (string) file_get_contents( $root . '/templates/admin/gateways/jkopay-settings.php' );
	$check(
		str_contains( $kh, "YSJkopaySettings::render_environment_field( \$test_mode, __( '執行環境', 'ys-cart' ), __( '正式環境', 'ys-cart' ), __( '測試環境', 'ys-cart' ), __( '{$uat_note}', 'ys-cart' ) . __( '{$hint}', 'ys-cart' ) );" )
		&& ! str_contains( $kh, "\$field( 'ys_ec_jkopay_test_mode'" ),
		'E2 重做頁的執行環境交給 render_environment_field()，不再用開關'
	);
	$check(
		1 === substr_count( $legacy, '<div class="ysca-choice-list" role="radiogroup" aria-labelledby="ys_ec_jkopay_test_mode-label">' )
		&& 2 === substr_count( $legacy, 'name="ys_ec_jkopay_test_mode"' ) && ! str_contains( $legacy, 'type="checkbox"' . "\n" . '                            id="ys_ec_jkopay_test_mode"' )
		&& str_contains( $legacy, "<?php if ( '1' === \$test_mode ) : ?>" ) && str_contains( $legacy, $uat_note ) && str_contains( $legacy, $hint ),
		'E2 舊頁用核心既有的選項清單 class 畫兩個選項，灰字只在測試環境，沒有測試模式勾選框'
	);
	$check(
		1 === substr_count( $legacy, $hint ) && str_contains( $legacy, "<?php if ( '1' === \$test_mode ) : ?>\n                    <p class=\"ysca-field__hint\" id=\"ys_ec_jkopay_test_mode-1-note\">\n                        <?php esc_html_e( '{$uat_note}', 'ys-cart' ); ?><?php esc_html_e( '{$hint}', 'ys-cart' ); ?>\n                    </p>\n                    <?php endif; ?>" )
		&& ! str_contains( $kh . $legacy, 'ys_ec_jkopay_test_mode-hint' ),
		'E2 上線提醒併進測試環境的灰字（兩種頁面都沒有常駐說明）'
	);
	$check(
		1 === substr_count( $legacy, '<p class="ysca-field__hint" id="ys_ec_jkopay_test_mode-1-note">' )
		&& 1 === substr_count( $legacy, "<?php echo '1' === \$test_mode ? ' aria-describedby=\"ys_ec_jkopay_test_mode-1-note\"' : ''; ?>" ),
		'E2 舊頁的灰字帶 id，選到測試時測試選項的 input 用 aria-describedby 指向它'
	);
	$check(
		! str_contains( $kh . $legacy, '取消勾選「測試模式」' ) && ! str_contains( $kh . $legacy, '目前為測試（UAT）模式' ) && ! str_contains( $kh . $legacy, '不會產生真實扣款' )
		&& ! str_contains( $kh . $legacy, '正式上線前請把「執行環境」改成「正式環境」。' ),
		'E2 頁面頂部不再另放跟灰字同句的測試模式提示（兩種頁面）'
	);

	echo "## E3 離線呈現探針\n";
	$fixture_path = $root . '/tests/fixtures/unify-a10/legacy.json';
	$fixture      = json_decode( (string) file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );
	$base_case    = null;
	foreach ( $fixture['cases'] as $item ) {
		if ( 'configured' === $item['id'] ) {
			$base_case = $item;
		}
	}
	$flags  = [ '-n', '-d', 'sys_temp_dir=' . ( ini_get( 'sys_temp_dir' ) ?: sys_get_temp_dir() ), '-d', 'date.timezone=UTC', '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', '-d', 'log_errors=0' ];
	$render = static function ( string $mode, array $case ) use ( $root, $fixture_path, $flags ): array {
		$command = array_merge( [ PHP_BINARY ], $flags, [ $root . '/tests/Support/unify-a10-render-probe.php', $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture_path ] );
		$process = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, $root, null, [ 'bypass_shell' => true ] );
		if ( ! is_resource( $process ) ) {
			return [ 'html' => '', 'status' => 0, 'error' => 'could not start the render probe' ];
		}
		fclose( $pipes[0] );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$rc = proc_close( $process );
		if ( 0 !== $rc || '' !== $stderr ) {
			return [ 'html' => '', 'status' => 0, 'error' => 'rc=' . $rc . ' ' . $stderr ];
		}
		return json_decode( $stdout, true, 512, JSON_THROW_ON_ERROR );
	};
	$controls = static function ( string $html ): array {
		$d = new DOMDocument();
		libxml_use_internal_errors( true );
		$d->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();
		$x    = new DOMXPath( $d );
		$rows = [];
		foreach ( $x->query( '//input[@name="ys_ec_jkopay_test_mode"]' ) as $n ) {
			$rows[] = [ $n->getAttribute( 'type' ), $n->getAttribute( 'id' ), $n->getAttribute( 'value' ), $n->hasAttribute( 'checked' ), 1 === $x->query( '//label[@for="' . $n->getAttribute( 'id' ) . '"]' )->length ];
		}
		return [ $rows, $x, $d ];
	};
	// 第三組：存值不是 '0'／'1'（例如空字串）時，付款端（YSJkopayClient）當成正式環境，兩種頁面也都要勾「正式環境」。
	foreach ( [ [ '1', '1', '測試' ], [ '0', '0', '正式' ], [ '', '0', '存值不是 0／1' ] ] as [ $stored, $value, $value_name ] ) {
		$case                                       = $base_case;
		$case['settings']['ys_ec_jkopay_test_mode'] = $stored;
		$case['core_version']                       = '3.0.2.1';
		$expected_rows                              = [ [ 'radio', 'ys_ec_jkopay_test_mode-0', '0', '0' === (string) $value, true ], [ 'radio', 'ys_ec_jkopay_test_mode-1', '1', '1' === (string) $value, true ] ];
		$kh_rows                                    = null;
		$legacy_rows                                = null;
		foreach ( [ 'core2' => '核心 2.x 舊頁', 'v3-legacy' => 'V3 一般頁', 'kh' => 'V3 重做頁' ] as $mode => $mode_name ) {
			$result                  = $render( $mode, $case );
			$html                    = (string) $result['html'];
			[ $rows, $x, $d ]        = $controls( $html );
			$label_text              = "E3 {$mode_name}／{$value_name}";
			$check( 200 === ( $result['status'] ?? 0 ) && '' !== $html, $label_text . '：探針畫得出設定頁' . ( isset( $result['error'] ) ? '（' . $result['error'] . '）' : '' ) );
			$check( $expected_rows === $rows, $label_text . '：兩個選項（正式 0、測試 1），勾選目前的環境，每個選項都有連著的 label' );
			$group = 'kh' === $mode
				? '//div[@role="radiogroup" and @class="d-flex flex-wrap column-gap-4 row-gap-2"][.//input[@name="ys_ec_jkopay_test_mode"]]'
				: '//div[@role="radiogroup" and @class="ysca-choice-list" and @aria-labelledby="ys_ec_jkopay_test_mode-label"][.//input[@name="ys_ec_jkopay_test_mode"]]';
			$check( 1 === $x->query( $group )->length && str_contains( $d->textContent, $label ), $label_text . '：並排群組、標題「執行環境」都在' );
			// 頁面上每個 aria-describedby 都要指到存在的元素（拿掉常駐說明後不留斷掉的參照）。
			$dangling = 0;
			foreach ( $x->query( '//*[@aria-describedby]' ) as $n ) {
				foreach ( preg_split( '/\s+/', trim( $n->getAttribute( 'aria-describedby' ) ) ) as $ref ) {
					$dangling += 0 === $x->query( '//*[@id="' . $ref . '"]' )->length ? 1 : 0;
				}
			}
			$check( 0 === $dangling, $label_text . '：aria-describedby 都指到頁面上的元素' );
			if ( 'kh' === $mode ) {
				// 重做頁：3.0.6 的中央元件每一項都畫灰字、由中央樣式依 :checked 只顯示選到的那一項，所以看「選到的那一項」底下有沒有灰字。
				$checked_note = $x->query( '//div[@class="form-check"][input[@name="ys_ec_jkopay_test_mode" and @checked]]/div[@class="form-text ysca-radio-note" and normalize-space(.)="' . $note . '"]' )->length;
				$check( ( '1' === (string) $value ? 1 : 0 ) === $checked_note, $label_text . '：灰字只跟著選到的測試環境' );
			} else {
				$check( ( '1' === (string) $value ) === str_contains( $d->textContent, $note ), $label_text . '：灰字只在測試環境' );
				$check( ( '1' === (string) $value ) === str_contains( $d->textContent, $hint ), $label_text . '：上線提醒只在測試環境' );
			}
			// 灰字帶 id，測試選項的 input 用 aria-describedby 指向它（選到測試時一定要有；有指的話一定指到灰字）；頂部沒有同句的提示。
			$test_input = $x->query( '//input[@name="ys_ec_jkopay_test_mode" and @value="1"]' )->item( 0 );
			$described  = $test_input instanceof DOMElement ? $test_input->getAttribute( 'aria-describedby' ) : '';
			$note_node  = '' !== $described ? $x->query( '//*[@id="' . $described . '"]' )->item( 0 ) : null;
			$points     = null !== $note_node && $note === trim( (string) $note_node->textContent );
			$check( ( '1' !== (string) $value || $points ) && ( '' === $described || $points ), $label_text . '：測試選項用 aria-describedby 指向帶 id 的灰字' );
			$check( ! str_contains( $d->textContent, '目前為測試（UAT）模式' ) && ! str_contains( $d->textContent, '不會產生真實扣款' ), $label_text . '：頂部沒有跟灰字同句的提示' );
			if ( 'kh' === $mode ) {
				$kh_rows = $rows;
			} elseif ( 'core2' === $mode ) {
				$legacy_rows = $rows;
			}
		}
		$check( null !== $kh_rows && $kh_rows === $legacy_rows, "E3 {$value_name}：重做頁與舊頁的執行環境控制項逐項相同（type、id、value、勾選）" );
	}

	$finish();
}
