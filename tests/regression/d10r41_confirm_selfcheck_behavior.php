<?php
/**
 * D10 R4.1（主控裁定 (1)）：後台「測試連線」同時對本站的扣款前確認網址（Entry 的 confirm_url）做一次自我連通檢查。
 *
 *   - 用不存在的編號 POST 到 Entry 會帶給街口的同一個網址，預期 HTTP 200 + {"valid":false}（不可扣款）。
 *   - 連不到、被擋、轉址、回覆不對、不是 https、本機或內網網址：回覆的 confirm_check 帶警示（ok=false）與明確說明，
 *     記一筆 warning；不自動關閉 confirm_url，測試連線原本的結果不變。
 *
 * 用法：
 *   php -n -d sys_temp_dir=G:/tmp tests/regression/d10r41_confirm_selfcheck_behavior.php \
 *       --core-root=<Core 匯出> [--plugin-root=<外掛樹，預設本 repo>]
 *
 * 確認端點用外掛原始碼（YSJkopayCallbackController::handle_confirm），夾具只把 wp_remote_post 轉給它或回腳本回覆；
 * 不連網路、不連資料庫。沒帶 --core-root（或找不到 Core 類別）時印 SKIP 並以 0 結束。
 */

declare( strict_types = 1 );

namespace YangSheep\Ecommerce\Api\Storefront {
	// 後台測試連線控制器只讀這個常數（REST namespace）；d10 夾具沒有載入 Core 的路由註冊器。
	if ( ! class_exists( YSRouteRegistrar::class, false ) ) {
		class YSRouteRegistrar {
			public const NAMESPACE = 'ys-ecommerce-headless/v1';
		}
	}
}

namespace {
	use YangSheep\YSCartJkopay\Api\Admin\YSJkopayTestConnectionController;
	use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
	use YangSheep\YSCartJkopay\Plugin;

	$r41_options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
	$r41_options = is_array( $r41_options ) ? $r41_options : [];
	$GLOBALS['d10_core_root']   = is_string( $r41_options['core-root'] ?? null ) ? $r41_options['core-root'] : '';
	$GLOBALS['d10_plugin_root'] = is_string( $r41_options['plugin-root'] ?? null ) ? $r41_options['plugin-root'] : dirname( __DIR__, 2 );

	if ( '' === $GLOBALS['d10_core_root'] || ! is_file( $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentAttempt.php' ) ) {
		echo "SKIP d10r41_confirm_selfcheck_behavior: 需要 --core-root=<Core 匯出>\n";
		exit( 0 );
	}

	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id(): int { return 7; }
	}
	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
	}

	require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';

	foreach ( [ 'src/Gateway/Jkopay/YSJkopayConfirmSelfCheck.php', 'src/Api/Admin/YSJkopayTestConnectionController.php' ] as $r41_rel ) {
		if ( is_file( D10::$plugin_root . '/' . $r41_rel ) ) {
			require_once D10::$plugin_root . '/' . $r41_rel;
		}
	}

	$r41_pass = 0;
	$r41_fail = 0;

	const R41_PATH        = '/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm';
	const R41_PUBLIC_URL  = 'https://shop.yangsheep-fixture.com/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm';
	const R41_DEFAULT_URL = 'https://shop.fixture.invalid/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm';
	const R41_LOG         = '扣款前確認網址自我檢查未通過';
	const R41_OK          = '扣款前確認網址自我檢查正常：本站連得到，不存在的編號回「不可扣款」。';
	const R41_DISABLED    = '扣款前確認網址已由 ys_jkopay_entry_confirm_url 關閉，街口付款不會呼叫它，略過自我檢查。';
	const R41_TAIL        = '街口在顧客輸入密碼後、扣款前會呼叫這個網址，收不到「可以扣款」就不扣款，街口付款會全部失敗。可能原因：防火牆或安全外掛擋下未登入的 REST 請求、網址是本機或內網位址、網站不是 https。本站主機不能連回自己時也會看到這則警示，請從外部確認這個網址連得到。系統不會自動關閉這項確認。';
	const R41_IP          = '扣款前確認網址被付款通知的 IP 允許清單擋下（本站的 IP 不在清單內），這裡無法確認街口連不連得到。請確認清單包含街口的來源 IP；清單沒有街口的 IP 時，街口付款會全部失敗。系統不會自動關閉這項確認。';
	const R41_PAYABLE     = '扣款前確認網址對不存在的編號回了「可以扣款」，回覆不正常（可能是本站讀取訂單失敗）；請查看 jkopay_confirm 紀錄。';
	const R41_EXCEPTION   = '扣款前確認網址自我檢查發生例外，無法確認街口連不連得到；請稍後再按一次測試連線。';
	const R41_UNEXPECTED  = '扣款前確認網址有回應，但不是確認端點的回覆（預期 {"valid":false}），可能被快取、防火牆或其他外掛攔下。';

	function r41_not_https( string $url ): string { return '扣款前確認網址不是 https（' . $url . '），街口規定要用 https。' . R41_TAIL; }
	function r41_invalid( string $url ): string { return '扣款前確認網址格式不對（' . $url . '）。' . R41_TAIL; }
	function r41_local( string $host ): string { return '扣款前確認網址是本機或內網位址（' . $host . '），街口連不到。' . R41_TAIL; }
	function r41_unreachable( string $detail ): string { return '本站連不到扣款前確認網址（' . $detail . '）。' . R41_TAIL; }
	function r41_redirect( int $code ): string { return '扣款前確認網址被轉址（HTTP ' . $code . '）。' . R41_TAIL; }
	function r41_http( int $code ): string { return '扣款前確認網址回 HTTP ' . $code . '，不是預期的 200。' . R41_TAIL; }

	function r41_check( string $label, bool $ok ): void {
		global $r41_pass, $r41_fail;
		if ( $ok ) {
			echo "[PASS] {$label}\n";
			$r41_pass++;
			return;
		}
		echo "[FAIL] {$label}\n";
		$r41_fail++;
	}

	/** 每格從乾淨狀態開始，並照外掛真實的載入路徑註冊 hook。 */
	function r41_cell( string $name, callable $body ): void {
		echo "## {$name}\n";
		D10::reset();
		if ( class_exists( Plugin::class ) ) {
			Plugin::instance()->init();
		}
		try {
			$body();
		} catch ( \Throwable $error ) {
			r41_check( $name . ' 執行時丟出例外（' . get_class( $error ) . '：' . $error->getMessage() . '）', false );
		}
	}

	/** 讓 filter 回指定的確認網址（模擬店家或主機設定）。 */
	function r41_use_url( mixed $value ): void {
		add_filter( 'ys_jkopay_entry_confirm_url', static fn(): mixed => $value );
	}

	/** 確認網址的請求轉給外掛真正的確認端點（先過路由的權限檢查，再交 handle_confirm），用原始 body。 */
	function r41_route_real( ?callable $other = null ): void {
		D10::$on_http = static function ( string $path, array $payload ) use ( $other ): void {
			if ( R41_PATH !== $path ) {
				if ( null !== $other ) {
					$other( $path, $payload );
				}
				return;
			}
			$last    = D10::$http[ count( D10::$http ) - 1 ] ?? [];
			$raw     = (string) ( $last['args']['body'] ?? json_encode( $payload ) );
			$request = new WP_REST_Request( $raw );
			$allowed = YSJkopayCallbackController::confirm_permission( $request );
			if ( true !== $allowed ) {
				D10::$jko_script[ R41_PATH ][] = [ 'code' => 403, 'body' => [ 'code' => 'fixture_permission_refused' ] ];
				return;
			}
			$response = YSJkopayCallbackController::handle_confirm( $request );
			D10::$jko_script[ R41_PATH ][] = [ 'code' => $response->get_status(), 'body' => $response->get_data() ];
		};
	}

	/** @return array{0:int,1:array<string,mixed>} 後台測試連線的 HTTP 狀態與回覆內容。 */
	function r41_probe(): array {
		$response = YSJkopayTestConnectionController::test_connection( new WP_REST_Request() );
		$data     = $response->get_data();
		return [ $response->get_status(), is_array( $data ) ? $data : [] ];
	}

	/** @return list<array<string,mixed>> 送到確認網址的請求。 */
	function r41_confirm_calls(): array {
		return D10::calls( R41_PATH );
	}

	/** @return array<string,mixed> */
	function r41_expected( bool $ok, string $reason, int $http_status, string $url, string $message ): array {
		return [ 'ok' => $ok, 'reason' => $reason, 'http_status' => $http_status, 'url' => $url, 'message' => $message ];
	}

	/** 兩個關聯陣列的鍵與值（含型別）完全相同，不看鍵的順序。 */
	function r41_same( mixed $actual, array $expected ): bool {
		if ( ! is_array( $actual ) ) {
			return false;
		}
		ksort( $actual );
		ksort( $expected );
		return $actual === $expected;
	}

	/** @return list<string> 排序後的鍵。 */
	function r41_sorted_keys( array $data ): array {
		$keys = array_map( 'strval', array_keys( $data ) );
		sort( $keys, SORT_STRING );
		return $keys;
	}

	function r41_logs( string $level, string $channel, string $message ): int {
		return count( array_filter( D10::$logs, static fn( array $l ): bool => $level === $l['level'] && $channel === $l['channel'] && $message === $l['message'] ) );
	}

	/** @return list<array<string,mixed>> 自我檢查未通過的 warning 的 context。 */
	function r41_warning_contexts(): array {
		$contexts = [];
		foreach ( D10::$logs as $log ) {
			if ( 'warning' === $log['level'] && 'jkopay_test' === $log['channel'] && R41_LOG === $log['message'] ) {
				$contexts[] = is_array( $log['context'] ) ? $log['context'] : [];
			}
		}
		return $contexts;
	}

	/** 測試連線原本的結果（街口查詢探針）照舊：HTTP 200、success／auth_ok 為 true、查詢只打一次。 */
	function r41_main_intact( int $status, array $data ): bool {
		return 200 === $status && true === ( $data['ok'] ?? null ) && true === ( $data['success'] ?? null ) && true === ( $data['auth_ok'] ?? null )
			&& 1 === count( D10::calls( '/platform/inquiry' ) ) && str_starts_with( (string) ( $data['probe_token'] ?? '' ), 'TEST_PROBE_' );
	}

	// =============================================================================
	// R41-OK：本站連得到確認端點，真端點對不存在的編號回不可扣款
	// =============================================================================
	r41_cell( 'R41-OK 本站連得到確認端點', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		r41_route_real();
		D10::seed( 401 );
		$row_before = D10::$rows[401];
		[ $status, $data ] = r41_probe();
		r41_check( 'R41-OK 測試連線原本的結果不變（HTTP 200、success／auth_ok 為 true、查詢探針照舊打一次）', r41_main_intact( $status, $data ) );
		r41_check( 'R41-OK 回覆的欄位只多 confirm_check', [ 'auth_ok', 'confirm_check', 'http_status', 'ok', 'probe_token', 'response_code', 'response_message', 'rt_ms', 'success', 'test_mode' ] === r41_sorted_keys( $data ) );
		r41_check( 'R41-OK confirm_check：ok、reason=ok、HTTP 200、檢查的網址、正常說明', r41_same( $data['confirm_check'] ?? null, r41_expected( true, 'ok', 200, R41_PUBLIC_URL, R41_OK ) ) );
		$calls = r41_confirm_calls();
		$call  = $calls[0] ?? [];
		r41_check( 'R41-OK 只對確認網址送一次請求，網址就是 Entry 會帶給街口的 confirm_url', 1 === count( $calls ) && R41_PUBLIC_URL === ( $call['url'] ?? '' ) );
		$args    = is_array( $call['args'] ?? null ) ? $call['args'] : [];
		$headers = is_array( $args['headers'] ?? null ) ? $args['headers'] : [];
		ksort( $headers );
		r41_check( 'R41-OK 請求參數：逾時 10 秒、不跟轉址、驗 TLS、只帶 JSON 標頭，不帶 cookie 或登入資訊',
			10 === ( $args['timeout'] ?? null ) && 0 === ( $args['redirection'] ?? null ) && true === ( $args['sslverify'] ?? null )
			&& [ 'Accept' => 'application/json', 'Content-Type' => 'application/json' ] === $headers && ! array_key_exists( 'cookies', $args ) );
		$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
		$number = is_array( $body ) ? (string) ( $body['platform_order_id'] ?? '' ) : '';
		r41_check( 'R41-OK 請求內容只有 platform_order_id，編號是 TEST_PROBE_CONFIRM_{uuid}（不超過 60 字、不是街口付款編號格式）',
			is_array( $body ) && [ 'platform_order_id' ] === array_keys( $body )
			&& 1 === preg_match( '/^TEST_PROBE_CONFIRM_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $number )
			&& strlen( $number ) <= 60 && ! str_starts_with( $number, 'YSJ' ) );
		r41_check( 'R41-OK 真確認端點查無此單回不可扣款（記一筆 jkopay_confirm warning），訂單沒有任何寫入、狀態轉換或街口交易',
			1 === r41_logs( 'warning', 'jkopay_confirm', '扣款前確認找不到對應訂單，回覆不可扣款' )
			&& [] === D10::$writes && [] === D10::$transitions && [] === D10::$order_updates && $row_before === D10::$rows[401] && [] === D10::calls( '/platform/entry' ) );
		r41_check( 'R41-OK 自我檢查通過時不記警示', [] === r41_warning_contexts() );
	} );

	r41_cell( 'R41-UNIQUE 每次自我檢查換新的不存在編號', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		r41_route_real();
		r41_probe();
		r41_probe();
		$numbers = array_map( static fn( array $c ): string => (string) ( json_decode( (string) ( $c['args']['body'] ?? '' ), true )['platform_order_id'] ?? '' ), r41_confirm_calls() );
		r41_check( 'R41-UNIQUE 兩次測試連線各送一次，編號都以 TEST_PROBE_CONFIRM_ 開頭且不同',
			2 === count( $numbers ) && str_starts_with( $numbers[0], 'TEST_PROBE_CONFIRM_' ) && str_starts_with( $numbers[1], 'TEST_PROBE_CONFIRM_' ) && $numbers[0] !== $numbers[1] );
	} );

	// =============================================================================
	// R41-URL：檢查的網址就是 Entry 會帶的那一個（同一個 filter）
	// =============================================================================
	r41_cell( 'R41-URL 預設網址與 filter 參數', static function (): void {
		$seen = [];
		add_filter( 'ys_jkopay_entry_confirm_url', static function ( mixed $url, mixed $order_id ) use ( &$seen ): mixed {
			$seen[] = [ $url, $order_id ];
			return $url;
		}, 10, 2 );
		[ $status, $data ] = r41_probe();
		r41_check( 'R41-URL filter ys_jkopay_entry_confirm_url 收到預設確認網址與訂單 ID 0（自我檢查不屬於任何訂單）', [ [ R41_DEFAULT_URL, 0 ] ] === $seen );
		r41_check( 'R41-URL 夾具預設網址的網域 .invalid 是保留網域：判成本機或內網位址、不送請求',
			r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'local_address', 0, R41_DEFAULT_URL, r41_local( 'shop.fixture.invalid' ) ) ) && [] === r41_confirm_calls() );
		r41_check( 'R41-URL 警示不改測試連線原本的結果', r41_main_intact( $status, $data ) );
		r41_check( 'R41-URL 警示記一筆 jkopay_test warning（原因、HTTP 狀態、網址）',
			[ [ 'reason' => 'local_address', 'http_status' => 0, 'url' => R41_DEFAULT_URL ] ] === array_map( static function ( array $c ): array { ksort( $c ); return [ 'reason' => $c['reason'] ?? null, 'http_status' => $c['http_status'] ?? null, 'url' => $c['url'] ?? null ]; }, r41_warning_contexts() ) );
	} );

	// =============================================================================
	// R41-HTTP／REDIRECT／IP：確認網址回非 200
	// =============================================================================
	foreach ( [
		[ 401, [ 'code' => 'rest_not_logged_in', 'message' => 'fixture', 'data' => [ 'status' => 401 ] ] ],
		[ 403, [ 'code' => 'rest_forbidden' ] ],
		[ 404, [ 'code' => 'rest_no_route' ] ],
		[ 429, [ 'code' => 'ys_ec_rate_limited' ] ],
		[ 500, [ 'code' => 'internal_server_error' ] ],
		[ 503, '<html>maintenance</html>' ],
		[ 400, [ 'valid' => false ] ],
		[ 201, [ 'valid' => false ] ],
		[ 401, [ 'code' => 'ys_ec_ip_blocked' ] ],
	] as [ $r41_code, $r41_body ] ) {
		r41_cell( "R41-HTTP 回 {$r41_code}", static function () use ( $r41_code, $r41_body ): void {
			r41_use_url( R41_PUBLIC_URL );
			D10::$jko_script[ R41_PATH ][] = [ 'code' => $r41_code, 'body' => $r41_body ];
			[ $status, $data ] = r41_probe();
			r41_check( "R41-HTTP {$r41_code}：警示「回 HTTP {$r41_code}」加上付款會全部失敗的說明、不改原本結果",
				r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'http_status', $r41_code, R41_PUBLIC_URL, r41_http( $r41_code ) ) )
				&& r41_main_intact( $status, $data ) && 1 === count( r41_confirm_calls() ) );
			r41_check( "R41-HTTP {$r41_code}：記一筆 jkopay_test warning", [ [ 'http_status' => $r41_code, 'reason' => 'http_status', 'url' => R41_PUBLIC_URL ] ] === array_map( static function ( array $c ): array { return [ 'http_status' => $c['http_status'] ?? null, 'reason' => $c['reason'] ?? null, 'url' => $c['url'] ?? null ]; }, r41_warning_contexts() ) );
		} );
	}

	foreach ( [ 301, 302, 303, 307, 308 ] as $r41_code ) {
		r41_cell( "R41-REDIRECT 回 {$r41_code}", static function () use ( $r41_code ): void {
			r41_use_url( R41_PUBLIC_URL );
			D10::$jko_script[ R41_PATH ][] = [ 'code' => $r41_code, 'body' => [] ];
			[ $status, $data ] = r41_probe();
			r41_check( "R41-REDIRECT {$r41_code}：警示「被轉址」、不跟轉址",
				r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'redirect', $r41_code, R41_PUBLIC_URL, r41_redirect( $r41_code ) ) )
				&& r41_main_intact( $status, $data ) && 1 === count( r41_confirm_calls() ) && 1 === count( r41_warning_contexts() ) );
		} );
	}

	r41_cell( 'R41-IP 被付款通知的 IP 允許清單擋下', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		D10::$jko_script[ R41_PATH ][] = [ 'code' => 403, 'body' => [ 'code' => 'ys_ec_ip_blocked', 'message' => 'IP not allowed.', 'data' => [ 'status' => 403 ] ] ];
		[ $status, $data ] = r41_probe();
		r41_check( 'R41-IP 403 + ys_ec_ip_blocked：警示說明這裡無法確認、請確認清單包含街口 IP',
			r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'ip_allowlist', 403, R41_PUBLIC_URL, R41_IP ) ) && r41_main_intact( $status, $data ) && 1 === count( r41_warning_contexts() ) );
	} );

	// =============================================================================
	// R41-UNREACHABLE：連線失敗
	// =============================================================================
	foreach ( [
		'timeout' => [ new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received' ), 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received' ],
		'empty'   => [ new WP_Error( 'http_request_failed', '' ), '沒有錯誤訊息' ],
		'long'    => [ new WP_Error( 'http_request_failed', str_repeat( 'x', 300 ) ), str_repeat( 'x', 200 ) ],
	] as $r41_case => [ $r41_error, $r41_detail ] ) {
		r41_cell( "R41-UNREACHABLE {$r41_case}", static function () use ( $r41_case, $r41_error, $r41_detail ): void {
			r41_use_url( R41_PUBLIC_URL );
			D10::$jko_script[ R41_PATH ][] = $r41_error;
			[ $status, $data ] = r41_probe();
			r41_check( "R41-UNREACHABLE {$r41_case}：警示「本站連不到」帶錯誤訊息（最多 200 字）",
				r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'unreachable', 0, R41_PUBLIC_URL, r41_unreachable( $r41_detail ) ) )
				&& r41_main_intact( $status, $data ) && 1 === count( r41_warning_contexts() ) );
		} );
	}

	// =============================================================================
	// R41-REPLY：HTTP 200 但回覆不是 {"valid":false}
	// =============================================================================
	foreach ( [
		'html'         => '<html>blocked</html>',
		'result'       => [ 'result' => '000' ],
		'string-false' => [ 'valid' => 'false' ],
		'zero'         => [ 'valid' => 0 ],
		'null-valid'   => [ 'valid' => null ],
		'empty'        => [],
		'null'         => null,
		'nested'       => [ 'data' => [ 'valid' => false ] ],
	] as $r41_case => $r41_body ) {
		r41_cell( "R41-REPLY {$r41_case}", static function () use ( $r41_case, $r41_body ): void {
			r41_use_url( R41_PUBLIC_URL );
			D10::$jko_script[ R41_PATH ][] = [ 'code' => 200, 'body' => $r41_body ];
			[ $status, $data ] = r41_probe();
			r41_check( "R41-REPLY {$r41_case}：警示「不是確認端點的回覆」",
				r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'unexpected_reply', 200, R41_PUBLIC_URL, R41_UNEXPECTED . R41_TAIL ) )
				&& r41_main_intact( $status, $data ) && 1 === count( r41_warning_contexts() ) );
		} );
	}

	r41_cell( 'R41-PAYABLE 對不存在的編號回可以扣款', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		D10::$jko_script[ R41_PATH ][] = [ 'code' => 200, 'body' => [ 'valid' => true ] ];
		[ $status, $data ] = r41_probe();
		r41_check( 'R41-PAYABLE 腳本回 {"valid":true}：警示回覆不正常（不說付款會全部失敗）',
			r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'answered_payable', 200, R41_PUBLIC_URL, R41_PAYABLE ) ) && r41_main_intact( $status, $data ) && 1 === count( r41_warning_contexts() ) );
	} );

	r41_cell( 'R41-PAYABLE 真確認端點讀單失敗時照常放行', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		r41_route_real();
		D10::$read_faults = [ 'fail' ];
		[ $status, $data ] = r41_probe();
		r41_check( 'R41-PAYABLE 真端點讀單失敗回 {"valid":true}（不卡收單）：自我檢查照實回報 answered_payable',
			r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'answered_payable', 200, R41_PUBLIC_URL, R41_PAYABLE ) )
			&& 1 === r41_logs( 'error', 'jkopay_confirm', '扣款前確認讀取訂單失敗，照常放行（入帳仍由付款通知核對）' ) && r41_main_intact( $status, $data ) );
	} );

	// =============================================================================
	// R41-SCHEME／INVALID／LOCAL：不送請求就能判定的網址
	// =============================================================================
	foreach ( [
		'http://shop.yangsheep-fixture.com/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm',
		'ftp://shop.yangsheep-fixture.com/confirm',
	] as $r41_url ) {
		r41_cell( "R41-SCHEME {$r41_url}", static function () use ( $r41_url ): void {
			r41_use_url( $r41_url );
			r41_route_real();
			[ $status, $data ] = r41_probe();
			r41_check( "R41-SCHEME {$r41_url}：警示不是 https、不送請求",
				r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'not_https', 0, $r41_url, r41_not_https( $r41_url ) ) )
				&& [] === r41_confirm_calls() && r41_main_intact( $status, $data ) && 1 === count( r41_warning_contexts() ) );
		} );
	}

	foreach ( [ 'not a url', 'https://', '/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm', 'https:///wp-json/x', '//shop.yangsheep-fixture.com/x' ] as $r41_url ) {
		r41_cell( "R41-INVALID {$r41_url}", static function () use ( $r41_url ): void {
			r41_use_url( $r41_url );
			r41_route_real();
			[ $status, $data ] = r41_probe();
			r41_check( "R41-INVALID {$r41_url}：警示格式不對、不送請求",
				r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'invalid_url', 0, $r41_url, r41_invalid( $r41_url ) ) )
				&& [] === r41_confirm_calls() && r41_main_intact( $status, $data ) );
		} );
	}

	foreach ( [
		[ 'localhost', 'localhost' ], [ 'LOCALHOST', 'localhost' ], [ 'shop.localhost', 'shop.localhost' ], [ 'localhost:8443', 'localhost' ],
		[ '127.0.0.1', '127.0.0.1' ], [ '127.8.9.10', '127.8.9.10' ], [ '10.0.0.5', '10.0.0.5' ], [ '172.16.3.4', '172.16.3.4' ], [ '172.31.255.1', '172.31.255.1' ],
		[ '192.168.1.10', '192.168.1.10' ], [ '169.254.10.20', '169.254.10.20' ], [ '0.0.0.0', '0.0.0.0' ],
		[ '[::1]', '::1' ], [ '[fd12:3456::1]', 'fd12:3456::1' ], [ '[fe80::1]', 'fe80::1' ],
		[ 'shop.local', 'shop.local' ], [ 'shop.local.', 'shop.local' ], [ 'shop.test', 'shop.test' ], [ 'shop.example', 'shop.example' ], [ 'shop.invalid', 'shop.invalid' ],
		[ 'shop.internal', 'shop.internal' ], [ 'shop.lan', 'shop.lan' ], [ 'nas.home.arpa', 'nas.home.arpa' ], [ 'box.localdomain', 'box.localdomain' ], [ 'intranet', 'intranet' ],
		[ 'home.arpa', 'home.arpa' ],
	] as [ $r41_host, $r41_shown ] ) {
		r41_cell( "R41-LOCAL {$r41_host}", static function () use ( $r41_host, $r41_shown ): void {
			$url = 'https://' . $r41_host . R41_PATH;
			r41_use_url( $url );
			r41_route_real();
			[ $status, $data ] = r41_probe();
			r41_check( "R41-LOCAL {$r41_host}：警示本機或內網位址（{$r41_shown}）、不送請求",
				r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'local_address', 0, $url, r41_local( $r41_shown ) ) )
				&& [] === r41_confirm_calls() && r41_main_intact( $status, $data ) && 1 === count( r41_warning_contexts() ) );
		} );
	}

	// shop.milan：.milan 是真的頂層網域，字尾剛好是 lan，但不是 .lan。
	foreach ( [ 'shop.yangsheep-fixture.com', 'SHOP.YANGSHEEP-FIXTURE.COM', '8.8.8.8', '172.32.0.1', 'local.yangsheep-fixture.com', 'test.yangsheep-fixture.com', '[2001:4860:4860::8888]', 'shop.milan' ] as $r41_host ) {
		r41_cell( "R41-PUBLIC {$r41_host}", static function () use ( $r41_host ): void {
			$url = 'https://' . $r41_host . R41_PATH;
			r41_use_url( $url );
			r41_route_real();
			[ $status, $data ] = r41_probe();
			$calls = r41_confirm_calls();
			r41_check( "R41-PUBLIC {$r41_host}：不是本機或內網位址，照常送請求並通過",
				r41_same( $data['confirm_check'] ?? null, r41_expected( true, 'ok', 200, $url, R41_OK ) )
				&& 1 === count( $calls ) && $url === ( $calls[0]['url'] ?? '' ) && r41_main_intact( $status, $data ) && [] === r41_warning_contexts() );
		} );
	}

	// =============================================================================
	// R41-DISABLED：filter 關掉 confirm_url 時不檢查
	// =============================================================================
	foreach ( [ 'empty' => '', 'null' => null, 'false' => false, 'array' => [ R41_PUBLIC_URL ], 'int' => 123 ] as $r41_case => $r41_value ) {
		r41_cell( "R41-DISABLED {$r41_case}", static function () use ( $r41_case, $r41_value ): void {
			r41_use_url( $r41_value );
			r41_route_real();
			[ $status, $data ] = r41_probe();
			r41_check( "R41-DISABLED {$r41_case}：filter 沒回非空字串（Entry 不帶 confirm_url）時略過自我檢查、不送請求、不記警示",
				r41_same( $data['confirm_check'] ?? null, r41_expected( true, 'disabled', 0, '', R41_DISABLED ) )
				&& [] === r41_confirm_calls() && [] === r41_warning_contexts() && r41_main_intact( $status, $data ) );
		} );
	}

	// =============================================================================
	// R41-KEEP：警示不自動關閉 confirm_url
	// =============================================================================
	r41_cell( 'R41-KEEP 自我檢查未通過後，送出交易仍帶 confirm_url', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		D10::$jko_script[ R41_PATH ][] = [ 'code' => 401, 'body' => [ 'code' => 'rest_not_logged_in' ] ];
		$settings_before = D10::$settings;
		[ , $data ] = r41_probe();
		r41_check( 'R41-KEEP 自我檢查回警示', false === ( $data['confirm_check']['ok'] ?? null ) );
		r41_check( 'R41-KEEP 街口設定沒被改、filter 沒被加減', $settings_before === D10::$settings && 1 === count( D10::$filters['ys_jkopay_entry_confirm_url'] ?? [] ) );
		D10::seed( 410 );
		d10_pay( 410, d10_checkout( 410 ) );
		$entries = D10::calls( '/platform/entry' );
		r41_check( 'R41-KEEP 之後送出的 Entry 照常帶同一個 confirm_url', 1 === count( $entries ) && R41_PUBLIC_URL === ( $entries[0]['payload']['confirm_url'] ?? null ) );
	} );

	// =============================================================================
	// R41-EXCEPTION／INQUIRY／INCOMPLETE
	// =============================================================================
	r41_cell( 'R41-EXCEPTION 自我檢查丟例外', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		D10::$on_http = static function ( string $path ): void {
			if ( R41_PATH === $path ) {
				throw new \RuntimeException( 'fixture self-check failure' );
			}
		};
		[ $status, $data ] = r41_probe();
		r41_check( 'R41-EXCEPTION 例外收在自我檢查裡：警示發生例外、測試連線原本的結果照舊',
			r41_same( $data['confirm_check'] ?? null, r41_expected( false, 'exception', 0, R41_PUBLIC_URL, R41_EXCEPTION ) )
			&& r41_main_intact( $status, $data ) && [ 'exception' ] === array_map( static fn( array $c ): mixed => $c['reason'] ?? null, r41_warning_contexts() ) );
	} );

	r41_cell( 'R41-INQUIRY 查詢探針丟例外時仍附自我檢查結果', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		r41_route_real( static function ( string $path ): void {
			if ( '/platform/inquiry' === $path ) {
				throw new \RuntimeException( 'fixture inquiry failure' );
			}
		} );
		[ $status, $data ] = r41_probe();
		r41_check( 'R41-INQUIRY 回 HTTP 500 error=exception，confirm_check 照常是通過',
			500 === $status && 'exception' === ( $data['error'] ?? null ) && r41_same( $data['confirm_check'] ?? null, r41_expected( true, 'ok', 200, R41_PUBLIC_URL, R41_OK ) ) );
	} );

	r41_cell( 'R41-INCOMPLETE 設定不完整時不做自我檢查', static function (): void {
		r41_use_url( R41_PUBLIC_URL );
		r41_route_real();
		D10::$settings['ys_ec_jkopay_api_key'] = '';
		[ $status, $data ] = r41_probe();
		r41_check( 'R41-INCOMPLETE 照舊回 400 incomplete_config，沒有 confirm_check、不送任何請求',
			400 === $status && 'incomplete_config' === ( $data['error'] ?? null ) && ! array_key_exists( 'confirm_check', $data )
			&& [] === r41_confirm_calls() && [] === D10::calls( '/platform/inquiry' ) );
	} );

	echo "\nREGRESSION d10r41_confirm_selfcheck_behavior PASS={$r41_pass} FAIL={$r41_fail}\n";
	exit( $r41_fail > 0 ? 1 : 0 );
}
