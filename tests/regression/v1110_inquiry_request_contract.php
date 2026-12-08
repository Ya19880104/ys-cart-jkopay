<?php
/** FABLE-317：載入真 client／後台探針；HTTP 與 WP 邊界為替身，不送網路。 */
declare( strict_types = 1 );

namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['jko_calls'] = [];
	$GLOBALS['jko_response'] = [ 'response' => [ 'code' => 200 ], 'body' => '{"result":"000","message":null,"result_object":{"transactions":[]}}' ];
	$GLOBALS['jko_settings'] = [ 'ys_ec_jkopay_store_id' => 'fixture-store', 'ys_ec_jkopay_api_key' => 'fixture-key-not-real', 'ys_ec_jkopay_secret_key' => 'fixture-secret-not-real', 'ys_ec_jkopay_test_mode' => '1' ];
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value, JSON_UNESCAPED_SLASHES ); }
	function apply_filters( string $name, mixed $value, mixed ...$args ): mixed { return $value; }
	function wp_remote_get( string $url, array $args ): mixed { return jko_capture( 'GET', $url, $args ); }
	function wp_remote_post( string $url, array $args ): mixed { return jko_capture( 'POST', $url, $args ); }
	function wp_parse_url( string $url, int $component = -1 ): mixed { return parse_url( $url, $component ); }
	function jko_capture( string $entry, string $url, array $args ): mixed {
		$GLOBALS['jko_calls'][] = [ 'entry' => $entry, 'url' => $url, 'args' => $args ];
		return $GLOBALS['jko_response'];
	}
	class WP_Error { public function get_error_message(): string { return 'fixture timeout'; } }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function wp_remote_retrieve_response_code( array $r ): int { return $r['response']['code']; }
	function wp_remote_retrieve_body( array $r ): string { return $r['body']; }
	function get_current_user_id(): int { return 7; }
	function wp_generate_uuid4(): string { return '12345678-1234-1234-1234-123456789012'; }
	// 探針既有的輸出裁切在本夾具只用 ASCII；不冒充完整 mbstring 行為。
	if ( ! function_exists( 'mb_substr' ) ) { function mb_substr( string $s, int $a, ?int $b = null ): string { return substr( $s, $a, $b ); } }
	class WP_REST_Request {}
	class WP_REST_Response {
		public function __construct( private mixed $data, private int $status = 200 ) {}
		public function get_data(): mixed { return $this->data; }
	}
}
namespace YangSheep\Ecommerce {
	class YSEcommerce {
		public static function get_instance(): self { return new self(); }
		public function get_setting( string $key, mixed $default = '' ): mixed { return $GLOBALS['jko_settings'][ $key ] ?? $default; }
	}
}
namespace YangSheep\Ecommerce\Utils {
	class YSCrypto { public static function decrypt_from_storage( string $v ): string { return ''; } }
	class YSLogger { public static function error( mixed ...$a ): void {} public static function warning( mixed ...$a ): void {} public static function info( mixed ...$a ): void {} }
}
namespace YangSheep\Ecommerce\Api\Storefront { class YSRouteRegistrar { public const NAMESPACE = 'fixture/v1'; } }
namespace YangSheep\YSCartJkopay\Gateway\Jkopay {
	// R4.1：後台測試連線會做扣款前確認網址自我檢查（讀閘道的確認網址）；本夾具不載閘道，只給固定的公開網址。
	class YSJkopayGateway { public static function get_confirm_url(): string { return 'https://shop.fixture-public.com/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm'; } }
}
namespace {
	$options = getopt( '', [ 'plugin-root:', 'core-root:' ] );
	$root = (string) ( $options['plugin-root'] ?? dirname( __DIR__, 2 ) );
	require $root . '/src/Gateway/Jkopay/YSJkopayClient.php';
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayClient;
	$pass = 0; $fail = 0;
	$check = static function ( string $label, bool $ok ) use ( &$pass, &$fail ): void { $ok ? ++$pass : ++$fail; echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL; };
	$client = new YSJkopayClient();
	// 以下 secret 為街口公開文件的固定範例，不是真實商家金鑰。
	$vector = new YSJkopayClient( [ 'secret_key' => 'r0odDC1e9LHXDmxuvmOv9bgaWLf2CXB2c4gMheoFucVKNMi1K0Id9zwRHJF1r-kdtAKriKgb11VDlo7Kb8R-FQ' ] );
	$check( '官方固定向量 7778b958（簽參數、沒有問號或路徑）', '7778b95890af17c5b41e8cef957f4769e7bfecc79e9f9ee555923293ebd8e880' === $vector->sign_payload( 'platform_order_ids=test123,demo-order-001' ) );
	foreach ( [ 'YS7T1', 'A', 'id_1-2', str_repeat( 'A', 60 ), 'TEST_PROBE_12345678-1234-1234-1234-123456789012' ] as $id ) {
		$GLOBALS['jko_calls'] = [];
		$r = $client->inquiry( $id ); $call = $GLOBALS['jko_calls'][0] ?? [];
		$query = 'platform_order_ids=' . $id;
		$keys = array_keys( $call['args']['headers'] ?? [] ); sort( $keys );
		$check( '組成 GET／唯一複數 query／無 body／三標頭／同字串簽名：' . strlen( $id ),
			1 === count( $GLOBALS['jko_calls'] ) && 'GET' === ( $call['entry'] ?? '' ) && 'GET' === ( $call['args']['method'] ?? '' )
			&& 'https://test-onlinepay.jkopay.app/platform/inquiry?' . $query === ( $call['url'] ?? '' )
			&& ! array_key_exists( 'body', $call['args'] ?? [] ) && [ 'Content-Type', 'api-key', 'digest' ] === $keys
			&& hash_hmac( 'sha256', $query, 'fixture-secret-not-real' ) === ( $call['args']['headers']['digest'] ?? '' )
			&& true === $r['success'] && true === ( $call['args']['sslverify'] ?? false ) && 0 === ( $call['args']['redirection'] ?? -1 ) );
	}
	foreach ( [ '', str_repeat( 'A', 61 ), 'bad space', 'a/b', 'a?x=1', 'A,B', 'A%20', '中文', "YS7T1\n", '#', 'a+b' ] as $id ) {
		$GLOBALS['jko_calls'] = []; $r = $client->inquiry( $id );
		$check( '不合法 id 不送請求：' . strlen( $id ), false === $r['success'] && [] === $GLOBALS['jko_calls'] && 0 === $client->get_last_http_status() );
	}
	// D10 R4（主控裁定 16）：主機改成官方文件的 UAT 主機 test-onlinepay.jkopay.app；路徑、body、簽章不變。
	foreach ( [ 'entry', 'refund' ] as $operation ) {
		$GLOBALS['jko_calls'] = [];
		$r = 'entry' === $operation ? $client->create_entry( [ 'platform_order_id' => 'YS7T1', 'total_price' => 100, 'final_price' => 100 ] ) : $client->refund( 'YS7T1', 'R-7', 10 );
		$call = $GLOBALS['jko_calls'][0];
		$body = 'entry' === $operation ? '{"platform_order_id":"YS7T1","total_price":100,"final_price":100,"store_id":"fixture-store"}' : '{"store_id":"fixture-store","platform_order_id":"YS7T1","refund_order_id":"R-7","refund_amount":10,"currency":"TWD"}';
		$check( $operation . ' POST URL／body／簽章逐位元組不變', true === $r['success'] && 'POST' === $call['entry'] && 'POST' === $call['args']['method'] && 'https://test-onlinepay.jkopay.app/platform/' . $operation === $call['url'] && $body === $call['args']['body'] && hash_hmac( 'sha256', $body, 'fixture-secret-not-real' ) === $call['args']['headers']['digest'] );
	}
	$valid = $GLOBALS['jko_response'];
	foreach ( [ [ new WP_Error(), true, 0 ], [ [ 'response' => [ 'code' => 503 ], 'body' => '{}' ], true, 503 ], [ [ 'response' => [ 'code' => 200 ], 'body' => '{' ], true, 200 ], [ [ 'response' => [ 'code' => 200 ], 'body' => '{}' ], true, 200 ], [ [ 'response' => [ 'code' => 200 ], 'body' => '{"result":"999","message":"fixture business error"}' ], false, 200 ] ] as [ $response, $unknown, $http ] ) {
		$GLOBALS['jko_response'] = $response; $r = $client->inquiry( 'YS7T1' );
		$check( '查詢錯誤仍顯形，不改 POST 退路：' . $http, false === $r['success'] && $unknown === $r['indeterminate'] && $http === $client->get_last_http_status() );
	}
	$GLOBALS['jko_response'] = $valid;
	$r = $client->inquiry( 'YS7T1' );
	$check( '成功保留完整 result_object.transactions envelope', json_decode( $valid['body'], true ) === $r['data'] );
	if ( is_file( $root . '/src/Gateway/Jkopay/YSJkopayConfirmSelfCheck.php' ) ) {
		require $root . '/src/Gateway/Jkopay/YSJkopayConfirmSelfCheck.php';
	}
	require $root . '/src/Api/Admin/YSJkopayTestConnectionController.php';
	$GLOBALS['jko_response'] = [ 'response' => [ 'code' => 200 ], 'body' => '{"result":"999","message":"INVALID_API_KEY","code_msg":"legacy neutral message"}' ];
	$r = \YangSheep\YSCartJkopay\Api\Admin\YSJkopayTestConnectionController::test_connection( new WP_REST_Request() ); $data = $r->get_data();
	$check( '後台測試連線讀官方 message，不能被 code_msg 蓋掉認證失敗', false === $data['auth_ok'] && 'INVALID_API_KEY' === $data['response_message'] );
	$GLOBALS['jko_response'] = [ 'response' => [ 'code' => 200 ], 'body' => '{"result":"999","code_msg":"INVALID_SIGNATURE"}' ];
	$data = \YangSheep\YSCartJkopay\Api\Admin\YSJkopayTestConnectionController::test_connection( new WP_REST_Request() )->get_data();
	$check( '後台探針仍接受既有 code_msg 格式', false === $data['auth_ok'] && 'INVALID_SIGNATURE' === $data['response_message'] );
	echo json_encode( [ 'kind' => 'inquiry-request', 'network_sent' => false, 'public_official_vector' => true, 'pass' => $pass, 'fail' => $fail ], JSON_THROW_ON_ERROR ) . PHP_EOL;
	exit( 0 === $fail ? 0 : 1 );
}
