<?php
/**
 * 付款通知七格離線夾具。只載入指定外掛的原 controller／handler。
 * --core-root 指定乾淨核心匯出時，使用原 lifecycle、DTO 與 detail store。
 * WP、client 驗章邊界、模型 SQL 及付款後外部副作用均為記憶體替身；不連 DB／金流。
 */

declare( strict_types = 1 );

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	$options = getopt( '', [ 'plugin-root:', 'core-root:' ] );
	$GLOBALS['notify_core_root'] = (string) ( $options['core-root'] ?? '' );
	$GLOBALS['notify_plugin_root'] = (string) ( $options['plugin-root'] ?? dirname( __DIR__, 2 ) );

	final class NotifyRedirect extends \RuntimeException {}
	final class NotifyFixture {
		public static bool $valid = true;
		public static bool $missing = false;
		public static bool $status_error_once = false;
		public static int $settled = 0;
		public static int $transitions = 0;
		public static array $results = [];
		public static array $logs = [];
		public static bool $throw_log = false;
		public static array $decoded = [];
		public static array $inquiry = [];
		public static int $inquiry_calls = 0;
		public static bool $inquiry_failure = false;
		public static array $seen = [];
		public static array $row = [];
		/**
		 * 通知路由解綁回歸用：client 替身是否已設憑證、驗章被呼叫幾次、
		 * YSOrder::find 被呼叫幾次、限流替身被問到的動作鍵（依序）、要讓限流替身回「超過」的動作鍵、do_action 的 hook 名稱（依序）。
		 */
		public static bool $configured = true;
		public static int $verify_calls = 0;
		public static int $find_calls = 0;
		public static array $rate_keys = [];
		public static array $rate_limited_keys = [];
		public static array $actions = [];
		/** @var list<int> 核心恢復已結束的訂單之後，請結算政策寄店家信的訂單（依序）。 */
		public static array $restored = [];
	}
	class WP_REST_Request {
		public function __construct( public string $body = '', public array $params = [], public array $headers = [] ) {}
		public function get_body(): string { return $this->body; }
		public function get_params(): array { return $this->params; }
		public function get_header( string $key ): string { return (string) ( $this->headers[ $key ] ?? '' ); }
	}
	class WP_REST_Response {
		public function __construct( private mixed $data, private int $status = 200 ) {}
		public function get_status(): int { return $this->status; }
		public function get_data(): mixed { return $this->data; }
	}
	function current_time( string $type ): string { return '2026-10-18 12:00:00'; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
	function apply_filters( string $name, mixed $value, mixed ...$args ): mixed { return $value; }
	function do_action( string $name, mixed ...$args ): void { NotifyFixture::$actions[] = $name; }
	function add_action( mixed ...$args ): void {}
	function add_filter( mixed ...$args ): void {}
	function get_option( string $name, mixed $default = false ): mixed { return $default; }
	function get_transient( string $name ): mixed { return false; }
	function set_transient( mixed ...$args ): bool { return true; }
	function delete_transient( mixed ...$args ): bool { return true; }
	function wp_cache_delete( mixed ...$args ): bool { return true; }
	function home_url( string $path = '' ): string { return 'https://fixture.invalid' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): void { throw new NotifyRedirect( $url ); }

	/** SQL 替身保留原 SQL 與參數，只有 JSON 與預期列相等時才能 CAS。 */
	final class NotifyWpdb {
		public string $prefix = 'wp_';
		public string $options = 'wp_options';
		public string $last_error = '';
		public ?string $value = '{}';
		public bool $query_error_once = false;
		public bool $marker_error_once = false;
		public bool $throw_once = false;
		public int $lost_queries = 0;
		public array $writes = [];

		public function prepare( string $sql, mixed ...$args ): string {
			return json_encode( [ 'sql' => $sql, 'args' => $args ], JSON_THROW_ON_ERROR );
		}
		public function get_row( string $prepared ): ?object {
			$this->last_error = '';
			if ( NotifyFixture::$missing ) { return null; }
			$p = json_decode( $prepared, true );
			$sql = is_array( $p ) ? $p['sql'] : $prepared;
			if ( str_contains( $sql, 'SELECT *' ) ) { return (object) array_merge( NotifyFixture::$row, [ 'payment_detail' => $this->value ] ); }
			if ( ! preg_match( '/SELECT\s+(.+?)\s+FROM/is', $sql, $match ) ) { return null; }
			$row = [];
			foreach ( explode( ',', $match[1] ) as $column ) {
				$column = trim( $column, " `\r\n\t" );
				if ( 'payment_detail' === $column ) { $row[ $column ] = $this->value; }
				elseif ( array_key_exists( $column, NotifyFixture::$row ) ) { $row[ $column ] = NotifyFixture::$row[ $column ]; }
			}
			return (object) $row;
		}
		public function get_var( string $sql ): mixed { return null; }
		public function query( string $prepared ): int|false {
			$p = json_decode( $prepared, true );
			if ( ! is_array( $p ) || ! str_starts_with( $p['sql'], 'UPDATE ' ) ) { throw new \RuntimeException( '不支援的離線 SQL，不能冒充資料庫通過。' ); }
			$sql = $p['sql']; $args = $p['args'];
			if ( $this->throw_once ) { $this->throw_once = false; throw new \RuntimeException( 'fixture temporary exception' ); }
			if ( $this->lost_queries > 0 ) { --$this->lost_queries; return 0; }
			if ( $this->query_error_once ) { $this->query_error_once = false; $this->last_error = 'fixture query failure'; return false; }
			// CAS：逐一比對 WHERE 條件（明細前像、BINARY 欄位前像、IS NULL），任一不符就是落敗（0 列）。
			$set_part = (string) strstr( $sql, ' WHERE ', true );
			$where_args = array_slice( $args, preg_match_all( '/%[sd]/', $set_part ) );
			foreach ( explode( ' AND ', (string) substr( $sql, strpos( $sql, ' WHERE ' ) + 7 ) ) as $condition ) {
				$condition = trim( $condition );
				if ( 0 === preg_match_all( '/%[sd]/', $condition ) ) {
					if ( 1 === preg_match( '/^`?(\w+)`? IS NULL$/', $condition, $c ) ) {
						$actual = 'payment_detail' === $c[1] ? $this->value : ( NotifyFixture::$row[ $c[1] ] ?? null );
						if ( null !== $actual ) { return 0; }
						continue;
					}
					throw new \RuntimeException( '不支援的離線 WHERE：' . $condition );
				}
				$expected = array_shift( $where_args );
				if ( 1 === preg_match( '/^id\s*=\s*%d$/', $condition ) ) { continue; }
				if ( str_contains( $condition, 'payment_detail' ) ) {
					if ( (string) $expected !== (string) $this->value ) { return 0; }
					continue;
				}
				if ( 1 === preg_match( '/^(?:BINARY\s+)?`?(\w+)`?\s*=\s*(?:BINARY\s+)?%s$/', $condition, $c ) ) {
					$actual = NotifyFixture::$row[ $c[1] ] ?? null;
					if ( null === $actual || (string) $actual !== (string) $expected ) { return 0; }
					continue;
				}
				throw new \RuntimeException( '不支援的離線 WHERE：' . $condition );
			}
			$next = (string) $args[0]; $detail = json_decode( $next, true ); $old = json_decode( (string) $this->value, true ) ?: [];
			$marker = 'newebpay' === YS_NOTIFY_PROVIDER ? '_ys_newebpay_last_action' : '_ys_jkopay_last_status';
			if ( $this->marker_error_once && array_key_exists( $marker, $detail ) && ( $detail[ $marker ] ?? null ) !== ( $old[ $marker ] ?? null ) ) {
				$this->marker_error_once = false; $this->last_error = 'fixture marker failure'; return false;
			}
			$this->value = $next;
			$set = strstr( $sql, ' WHERE ', true ); preg_match_all( '/`?([a-z_]+)`?\s*=\s*%[sd]/', $set ?: '', $columns );
			foreach ( $columns[1] as $i => $column ) { if ( 'payment_detail' !== $column ) { NotifyFixture::$row[ $column ] = $args[ $i ]; } }
			$this->writes[] = [ 'sql' => $sql, 'detail' => $detail, 'before' => $old, 'status_at_write' => NotifyFixture::$row['status'] ];
			return 1;
		}
	}
}

namespace YangSheep\Ecommerce\Models {
	class YSOrder {
		public const TRANSITION_WON = 'won';
		public const TRANSITION_LOST = 'lost';
		public const TRANSITION_ERROR = 'error';
		public static function table(): string { return 'wp_ys_ec_orders'; }
		public static function forget( int $id ): void {}
		public static function find( int $id ): ?object { global $wpdb; ++\NotifyFixture::$find_calls; return \NotifyFixture::$missing ? null : (object) array_merge( \NotifyFixture::$row, [ 'payment_detail' => $wpdb->value ] ); }
		/** 核心 3.0.4 起入帳讀單用這個：與 find() 讀同一列，查無回 missing。 */
		public static function find_checked( int $id ): array { $row = self::find( $id ); return null === $row ? [ 'status' => 'missing' ] : [ 'status' => 'found', 'order' => $row ]; }
		public static function find_by_number( string $number ): ?object { return 'YS7T1' === $number ? self::find( 7 ) : null; }
		public static function issue_tks_token( int $id ): void {}
		public static function generate_order_key( int $id, string $number ): string { return 'fixture-key'; }
		public static function transition_with_detail( int $id, string $expected_status, string $status, ?string $expected_detail, string $next_detail, mixed ...$extra ): string {
			global $wpdb; ++\NotifyFixture::$transitions;
			if ( \NotifyFixture::$status_error_once ) { \NotifyFixture::$status_error_once = false; return self::TRANSITION_ERROR; }
			if ( \NotifyFixture::$row['status'] !== $expected_status || $wpdb->value !== $expected_detail ) { return self::TRANSITION_LOST; }
			\NotifyFixture::$row['status'] = $status; $wpdb->value = $next_detail;
			// 同一句寫入的純量欄（例如 gateway_trade_no）也要落到列上，之後的讀取與 CAS 前像才對得上。
			foreach ( is_array( $extra[0] ?? null ) ? $extra[0] : [] as $column => $value ) {
				if ( is_string( $column ) && ! in_array( $column, [ 'id', 'status', 'payment_detail', 'updated_at' ], true ) ) { \NotifyFixture::$row[ $column ] = is_scalar( $value ) ? (string) $value : ''; }
			}
			if ( 'processing' === $status && 'processing' !== $expected_status ) { ++\NotifyFixture::$settled; }
			return self::TRANSITION_WON;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	class YSLogger {
		public static function error( mixed ...$args ): void { self::record( 'error', $args ); }
		public static function warning( mixed ...$args ): void { self::record( 'warning', $args ); }
		public static function info( mixed ...$args ): void { self::record( 'info', $args ); }
		private static function record( string $level, array $args ): void {
			\NotifyFixture::$logs[] = [ 'level' => $level, 'channel' => $args[0] ?? '', 'message' => $args[1] ?? '', 'context' => $args[2] ?? [] ];
			if ( \NotifyFixture::$throw_log && in_array( $level, [ 'warning', 'error' ], true ) && in_array( $args[0] ?? '', [ 'newebpay_webhook', 'jkopay_webhook' ], true ) ) { throw new \RuntimeException( 'fixture logger failure' ); }
		}
	}
}

namespace YangSheep\Ecommerce\Security {
	class YSWebhookGuard {
		public static function verify_ip( string $context ): bool { return true; }
		public static function check_replay( string $context, string $signature, int $ttl ): bool {
			$key = $context . '|' . $signature;
			if ( isset( \NotifyFixture::$seen[ $key ] ) ) { return false; }
			\NotifyFixture::$seen[ $key ] = true; return true;
		}
	}
	class YSRateLimiter {
		public static function check( mixed ...$args ): bool { $key = (string) ( $args[0] ?? '' ); \NotifyFixture::$rate_keys[] = $key; return ! in_array( $key, \NotifyFixture::$rate_limited_keys, true ); }
		public static function get_client_ip(): string { return '127.0.0.1'; }
	}
}

namespace YangSheep\Ecommerce\DTOs {
	if ( '' === $GLOBALS['notify_core_root'] ) {
		class YSPaymentDetailDTO {
			public function __construct( private array $data ) {}
			public static function from_legacy_array( array $data, string $gateway = '' ): self { return new self( $data ); }
			public function add_note( string $note, string $type ): self { return $this; }
			public function get( string $key, mixed $default = null ): mixed { return $this->data[ $key ] ?? $default; }
			public function to_array(): array { return $this->data; }
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	/** 付款後對外副作用不在本格；只保留已驗證 DTO merge／狀態 CAS 的邊界。 */
	class YSPaymentEffects {
		public const PAID_EFFECTS = [ 'order_event', 'downloads' ];
		public const KEY = '_ys_payment_effects';
		public static function plan_in_detail( array $data, mixed ...$args ): array { return $data; }
		public static function receipt_id( mixed ...$args ): string { return ''; }
	}
	// 核心 3.0.5 起入帳與晚到款紀錄直接用到的兩個類別（正式站一定有）；更早的核心不走那幾處，維持不定義。
	// 恢復標記照核心的鍵寫；店家信只記有請它寄、當場算寄出，所以從不回報有待補寄的信；名稱回付款方式代碼。
	if ( '' !== $GLOBALS['notify_core_root'] && is_file( $GLOBALS['notify_core_root'] . '/src/Services/Payment/YSPaymentLateSuccess.php' ) ) {
		class YSPaymentSettlementPolicy {
			public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded' ];
			public static function has_pending_restore_notice( mixed $detail ): bool { return false; }
			public static function with_paid_after_close_restore( array $detail, string $from_status, array $facts, int $now ): array {
				$detail['_ys_payment_settlement']['paid_after_close_restored'][ hash( 'sha256', 'payment|' . trim( (string) ( $facts['trade_no'] ?? '' ) ) ) ] ??= [ 'from' => $from_status, 'at' => $now ];
				return $detail;
			}
			public static function notify_paid_restored( int $order_id ): bool { \NotifyFixture::$restored[] = $order_id; return true; }
		}
		class YSOrderPaymentMethodDisplay {
			public static function name( object $order, ?string $method = null, mixed ...$args ): string { return $method ?? (string) ( $order->payment_method ?? '' ); }
		}
	}
	if ( '' === $GLOBALS['notify_core_root'] ) {
		interface YSPaymentReconcilerInterface {
			public function supports( object $order ): bool;
			public function reconcile( object $order ): YSPaymentReconcileResult;
		}
		class YSPaymentReconcileResult {
			public function __construct( private string $action, private ?\YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO $detail = null ) {}
			public static function paid( \YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO $detail, mixed ...$args ): self { return new self( 'paid', $detail ); }
			public static function failed( \YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO $detail, mixed ...$args ): self { return new self( 'failed', $detail ); }
			public static function hold( string $message, ?\YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO $detail = null, mixed ...$args ): self { return new self( 'hold', $detail ); }
			public static function handled( mixed ...$args ): self { return new self( 'handled' ); }
			public static function error( mixed ...$args ): self { return new self( 'error' ); }
			public static function unsupported( mixed ...$args ): self { return new self( 'unsupported' ); }
			public function get_action(): string { return $this->action; }
			public function get_detail(): ?\YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO { return $this->detail; }
		}
		class YSPaymentLifecycleService {
			public const OUTCOME_APPLIED = 'applied';
			public const OUTCOME_IDEMPOTENT = 'idempotent';
			public const OUTCOME_STALE = 'stale';
			public const OUTCOME_LOST = 'lost';
			public const OUTCOME_REJECTED = 'rejected';
			public const OUTCOME_ERROR = 'error';
			/**
			 * 替身照 Core 的順序：已入帳＝冪等；守衛（帶最新列）不過＝stale；已結束訂單或金額不符＝拒絕；
			 * 之後才做 status＋明細 CAS，detail_patch 與入帳同一句寫入。
			 */
			public static function mark_paid( int $id, \YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO $detail, string $source, ?callable $guard = null, array $options = [] ): mixed {
				global $wpdb;
				if ( \NotifyFixture::$results ) { $result = array_shift( \NotifyFixture::$results ); if ( $result instanceof \Throwable ) { throw $result; } return $result; }
				if ( 'processing' === \NotifyFixture::$row['status'] ) { return [ 'success' => true, 'retryable' => false, 'outcome' => 'idempotent' ]; }
				$current = json_decode( (string) $wpdb->value, true ) ?: [];
				if ( null !== $guard && ! $guard( $current, (object) array_merge( \NotifyFixture::$row, [ 'payment_detail' => $wpdb->value ] ) ) ) { return [ 'success' => false, 'retryable' => false, 'outcome' => 'stale' ]; }
				if ( in_array( \NotifyFixture::$row['status'], [ 'cancelled', 'failed', 'timeout', 'abnormal' ], true ) ) { return [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected' ]; }
				if ( (float) $detail->get( 'paid_amount', 100 ) !== 100.0 ) { return [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected' ]; }
				$next = is_callable( $options['detail_patch'] ?? null ) ? ( $options['detail_patch'] )( $current ) : $current;
				$status = \YangSheep\Ecommerce\Models\YSOrder::transition_with_detail( $id, 'pending', 'processing', $wpdb->value, (string) wp_json_encode( $next ) );
				if ( 'won' === $status && is_array( $options['columns'] ?? null ) ) { foreach ( $options['columns'] as $column => $value ) { \NotifyFixture::$row[ $column ] = (string) $value; } }
				return [ 'success' => 'won' === $status, 'retryable' => 'error' === $status, 'outcome' => 'won' === $status ? 'applied' : $status ];
			}
			public static function mark_failed( mixed ...$args ): array { return [ 'success' => true, 'retryable' => false, 'outcome' => 'applied' ]; }
			public static function mark_pending_offline( mixed ...$args ): array { return [ 'success' => true, 'retryable' => false, 'outcome' => 'idempotent' ]; }
		}
		/** Core 付款嘗試替身：只提供歸屬判斷會讀的鍵與目前嘗試。 */
		class YSPaymentAttempt {
			public const KEY = 'ys_payment_attempt';
			public const HISTORY_KEY = 'ys_payment_attempt_history';
			public static function current( array $detail ): array { return is_array( $detail[ self::KEY ] ?? null ) ? $detail[ self::KEY ] : []; }
		}
		class YSPaymentDetailResult {
			public function __construct( private string $outcome, private mixed $decision = null, private ?array $detail = null ) {}
			public function get_outcome(): string { return $this->outcome; }
			public function is_persisted(): bool { return in_array( $this->outcome, [ 'updated', 'no_op' ], true ); }
			public function get_decision(): mixed { return $this->decision; }
			// 合併整合：Core 的結果帶落盤後的明細（成功觀測讀回核對用），替身照 Core 補上。
			public function get_detail(): ?array { return $this->detail; }
		}
		/** Core 明細 CAS 替身：經由 $wpdb->query 寫（夾具的寫入故障注入一樣有效），落敗重讀重放。 */
		class YSPaymentDetailStore {
			public const DEFAULT_MAX_ATTEMPTS = 5;
			public const STALE = 'stale_attempt';
			public static function mutate( int $order_id, callable $mutator, int $max_attempts = self::DEFAULT_MAX_ATTEMPTS, bool $ambient_dispatch_guard = true, array $columns = [], ?string $expected_status = null, array $compare_columns = [] ): YSPaymentDetailResult {
				global $wpdb;
				for ( $round = 1; $round <= max( 1, $max_attempts ); $round++ ) {
					$raw = $wpdb->value;
					$decoded = json_decode( (string) $raw, true );
					if ( ! is_array( $decoded ) ) { return new YSPaymentDetailResult( 'invalid_json' ); }
					if ( null !== $expected_status && \NotifyFixture::$row['status'] !== $expected_status ) { return new YSPaymentDetailResult( 'aborted', 'unexpected_status' ); }
					$decision = null;
					$next = $mutator( $decoded, $round, $decision, (object) array_merge( \NotifyFixture::$row, [ 'payment_detail' => $raw ] ) );
					if ( null === $next ) { return new YSPaymentDetailResult( 'aborted', $decision ); }
					if ( $next === $decoded ) { return new YSPaymentDetailResult( 'no_op', $decision, $decoded ); }
					$updated = $wpdb->query( $wpdb->prepare( 'UPDATE wp_ys_ec_orders SET payment_detail = %s WHERE id = %d AND payment_detail = %s', (string) wp_json_encode( $next ), $order_id, (string) $raw ) );
					if ( false === $updated ) { return new YSPaymentDetailResult( 'db_error', $decision ); }
					if ( 1 === $updated ) { return new YSPaymentDetailResult( 'updated', $decision, $next ); }
				}
				return new YSPaymentDetailResult( 'conflict_exhausted' );
			}
		}
	}
}

namespace YangSheep\YSCartNewebpay\Gateway\Newebpay {
	class YSNewebpaySettings { public static function get( string $name, string $default = '' ): string { return $default; } }
	class YSNewebpayClient {
		public function is_configured(): bool { return true; }
		public function verify_and_decode_callback( array $params ): ?array { return \NotifyFixture::$valid ? \NotifyFixture::$decoded : null; }
		public static function extract_result_value( array $payload, string $key, string $default = '' ): string { return (string) ( $payload['Result'][ $key ] ?? $payload[ $key ] ?? $default ); }
	}
}

namespace YangSheep\YSCartJkopay\Gateway\Jkopay {
	class YSJkopayClient {
		public function is_configured(): bool { return \NotifyFixture::$configured; }
		public function verify_signature( string $body, string $digest ): bool { ++\NotifyFixture::$verify_calls; return \NotifyFixture::$valid; }
		public function inquiry( string $id ): array { ++\NotifyFixture::$inquiry_calls; return [ 'success' => ! \NotifyFixture::$inquiry_failure, 'data' => \NotifyFixture::$inquiry, 'message' => 'fixture inquiry error' ]; }
	}
	class YSJkopayGateway { public const GATEWAY_ID = 'ys_ec_jkopay'; }
}

namespace {
	$core = $GLOBALS['notify_core_root'];
	if ( '' !== $core ) {
		foreach ( [ 'Enums/YSPaymentType.php', 'Enums/YSOrderStatus.php', 'DTOs/YSPaymentDetailDTO.php', 'Database/YSColumnStorageProbe.php', 'Database/YSOrderLookupColumns.php', 'Services/Payment/YSPaymentDetailResult.php', 'Services/Payment/YSPaymentDetailStore.php', 'Services/Payment/YSPaymentAttempt.php', 'Services/Payment/YSPaymentDispatch.php', 'Services/Payment/YSPaymentLifecycleService.php', 'Services/Payment/YSPaidEffectsShutdownBatch.php' ] as $rel ) {
			require_once $core . '/src/' . $rel;
		}
		// 付款明細的 JSON 解碼（YS CART 3.0.5 起）；更早的核心沒有這個檔。
		if ( is_file( $core . '/src/Services/Payment/YSPaymentDetailJson.php' ) ) {
			require_once $core . '/src/Services/Payment/YSPaymentDetailJson.php';
		}
	}
	$root = $GLOBALS['notify_plugin_root'];
	$provider = YS_NOTIFY_PROVIDER;
	$capital = 'newebpay' === $provider ? 'Newebpay' : 'Jkopay';
	$handler = 'YangSheep\\YSCart' . $capital . '\\Gateway\\' . $capital . '\\YS' . $capital . 'WebhookHandler';
	$controller = 'YangSheep\\YSCart' . $capital . '\\Api\\YS' . $capital . 'CallbackController';
	if ( 'jkopay' === $provider ) {
		// D10：handler 與 controller 用付款嘗試歸屬（新格式號碼解析、classify、遲到帳本）。
		require_once $root . '/src/Gateway/Jkopay/YSJkopayPaymentAttempt.php';
		// 官方狀態碼解析、成功觀測帳、重複付款（夾具沒有自動載入器，外掛自己的類別逐一載入）。
		foreach ( [ 'YSJkopayStatus', 'YSJkopayPaymentObservation', 'YSJkopayDuplicatePayment', 'YSJkopayLatePaid' ] as $jkopay_class ) {
			if ( is_file( $root . '/src/Gateway/Jkopay/' . $jkopay_class . '.php' ) ) {
				require_once $root . '/src/Gateway/Jkopay/' . $jkopay_class . '.php';
			}
		}
	}
	// 只測 controller 重送判斷的測具會先放 handler 替身（d10r2_callback_retry_decision_contract）；其他測具載入原 handler。
	if ( ! class_exists( $handler, false ) ) {
		require_once $root . '/src/Gateway/' . $capital . '/YS' . $capital . 'WebhookHandler.php';
	}
	require_once $root . '/src/Api/YS' . $capital . 'CallbackController.php';
	$pass = 0; $fail = 0; $cells = [];
	$check = static function ( string $cell, string $label, bool $ok ) use ( &$pass, &$fail, &$cells ): void {
		$cells[ $cell ] = ( $cells[ $cell ] ?? true ) && $ok;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $cell . ' ' . $label . PHP_EOL;
	};
	$marker = 'newebpay' === $provider ? '_ys_newebpay_last_action' : '_ys_jkopay_last_status';
	$boot = static function () use ( $provider ): WP_REST_Request {
		global $wpdb;
		$wpdb = new NotifyWpdb(); NotifyFixture::$valid = true; NotifyFixture::$missing = false; NotifyFixture::$status_error_once = false; NotifyFixture::$settled = 0; NotifyFixture::$transitions = 0; NotifyFixture::$results = []; NotifyFixture::$seen = []; NotifyFixture::$logs = []; NotifyFixture::$throw_log = false;
		NotifyFixture::$configured = true; NotifyFixture::$verify_calls = 0; NotifyFixture::$find_calls = 0; NotifyFixture::$rate_keys = []; NotifyFixture::$rate_limited_keys = []; NotifyFixture::$actions = []; NotifyFixture::$restored = [];
		NotifyFixture::$row = [ 'id' => 7, 'order_number' => 'YS7T1', 'status' => 'pending', 'total' => 100.0, 'gateway_id' => 'newebpay' === $provider ? 'ys_ec_newebpay_credit' : 'ys_ec_jkopay', 'payment_method' => 'newebpay' === $provider ? 'ys_ec_newebpay_credit' : 'ys_ec_jkopay', 'gateway_trade_no' => '' ];
		// 街口（D10）：升級前在途的舊格式號碼＝商城單號，綁在明細根層（沒有新格式嘗試鍵）；歸屬判成 legacy_current。
		$wpdb->value = wp_json_encode( 'newebpay' === $provider
			? [ 'newebpay_merchant_order_no' => 'YS7T1', '_fixture_other_writer' => [ 'refund' => 'succeeded' ] ]
			: [ 'ys_jkopay_platform_order_id' => 'YS7T1', '_fixture_other_writer' => [ 'refund' => 'succeeded' ] ] );
		NotifyFixture::$decoded = [ 'Status' => 'SUCCESS', 'Result' => [ 'MerchantOrderNo' => 'YS7T1', 'TradeNo' => 'T-7', 'PaymentType' => 'CREDIT', 'PayTime' => '2026-10-18 12:00:00', 'TradeStatus' => '1', 'Amt' => 100 ] ];
		$transaction = [ 'platform_order_id' => 'YS7T1', 'status' => 0, 'tradeNo' => 'T-7', 'final_price' => '100' ];
		return new WP_REST_Request( wp_json_encode( [ 'transaction' => $transaction ] ), [ 'TradeInfo' => 'fixture-encrypted', 'TradeSha' => 'fixture-signature' ], [ 'digest' => 'fixture-signature' ] );
	};
	$notify = static function ( WP_REST_Request $request ) use ( $controller, $provider ): WP_REST_Response {
		return 'newebpay' === $provider ? $controller::handle_notify( $request ) : $controller::handle_callback( $request );
	};
	$has_marker = static function () use ( $marker ): bool { global $wpdb; return array_key_exists( $marker, json_decode( (string) $wpdb->value, true ) ?: [] ); };
	// 通知路由解綁回歸檔只借用上面的替身與輔助函式，自己跑格子。
	if ( defined( 'YS_NOTIFY_FIXTURE_HELPERS_ONLY' ) && YS_NOTIFY_FIXTURE_HELPERS_ONLY ) {
		return;
	}
	if ( defined( 'YS_NOTIFY_INQUIRY_ONLY' ) && YS_NOTIFY_INQUIRY_ONLY ) {
		if ( '' !== $core ) {
			require_once $core . '/src/Services/Payment/YSPaymentReconcileResult.php';
			require_once $core . '/src/Services/Payment/YSPaymentReconcilerInterface.php';
		}
		require_once $root . '/src/Gateway/Jkopay/YSJkopayPaymentReconciler.php';
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/jkopay-inquiry-status.json' ), true, 512, JSON_THROW_ON_ERROR );
		$reconciler = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler();
		foreach ( $fixture['cases'] as $case ) {
			$boot(); NotifyFixture::$inquiry = $case['response']; NotifyFixture::$inquiry_calls = 0; NotifyFixture::$inquiry_failure = ! empty( $case['client_error'] );
			if ( array_key_exists( 'order_number', $case ) ) {
				// D10：對帳器只查明細根層綁定的號碼（不退回商城單號）；舊格式在途單的號碼就是當時的商城單號。
				NotifyFixture::$row['order_number'] = $case['order_number'];
				$seeded = json_decode( (string) $wpdb->value, true ) ?: [];
				$seeded['ys_jkopay_platform_order_id'] = $case['order_number'];
				$wpdb->value = wp_json_encode( $seeded );
			}
			if ( isset( $case['detail'] ) && is_array( $case['detail'] ) ) {
				// 案例可預先在明細放其他鍵（例如這次嘗試已記錄的交易序號）。
				$wpdb->value = wp_json_encode( array_merge( json_decode( (string) $wpdb->value, true ) ?: [], $case['detail'] ) );
			}
			$result = $reconciler->reconcile( \YangSheep\Ecommerce\Models\YSOrder::find( 7 ) );
			$check( 'INQUIRY', $case['name'], $case['action'] === $result->get_action() );
			$check( 'INQUIRY', $case['name'] . ' 不自行改狀態或入帳，查詢次數符合', 'pending' === NotifyFixture::$row['status'] && 0 === NotifyFixture::$settled && 0 === NotifyFixture::$transitions && ( $case['query_calls'] ?? 1 ) === NotifyFixture::$inquiry_calls );
			if ( null !== $result->get_detail() && isset( $case['paid_amount'] ) ) {
				$check( 'INQUIRY', $case['name'] . ' 保留原有金額取值', (float) $case['paid_amount'] === (float) $result->get_detail()->get( 'paid_amount' ) );
			}
		}
		echo json_encode( [ 'provider' => $provider, 'kind' => 'inquiry', 'core_root' => $core, 'pass' => $pass, 'fail' => $fail, 'cases' => count( $fixture['cases'] ) ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
		exit( 0 === $fail ? 0 : 1 );
	}

	// 第一格（D10 改寫）：入帳前不先寫交易序號或處理標記；交易序號與標記跟著入帳同一句 CAS 寫入。
	// 1.1.10 的「先寫交易資料再入帳」已拿掉，所以獨立明細寫入的故障（SQL 失敗、例外、CAS 一直落敗）不影響入帳。
	// 寫入故障可能落在 Core 入帳之後的明細寫入（例如效果規劃）：那時回 500 由街口重送，重送判冪等，入帳仍只一次。
	foreach ( [ 'query_error_once' => true, 'throw_once' => true, 'lost_queries' => 3 ] as $fault => $value ) {
		$request = $boot(); $wpdb->{$fault} = $value;
		$r = $notify( $request );
		if ( 200 !== $r->get_status() ) { $r = $notify( $request ); }
		$after = json_decode( (string) $wpdb->value, true ) ?: [];
		// 合併整合：付款成功先記成功觀測帳本（_ys_jkopay_success_observations，付款一定留紀錄）再交 Core；
		// 待付款時只准動這一個鍵，交易序號與處理標記仍不得先寫。
		$pending_writes = array_filter( $wpdb->writes, static function ( array $write ): bool {
			if ( 'pending' !== $write['status_at_write'] ) { return false; }
			$before = is_array( $write['before'] ?? null ) ? $write['before'] : [];
			$after  = is_array( $write['detail'] ?? null ) ? $write['detail'] : [];
			unset( $before['_ys_jkopay_success_observations'], $after['_ys_jkopay_success_observations'] );
			return $before !== $after;
		} );
		$check( 'M1', $fault . ' 注入時：訂單還在待付款時除了成功觀測帳本沒有任何明細寫入（不先寫交易序號或標記）', [] === $pending_writes );
		$check( 'M1', $fault . ' 注入時：最後回 200、入帳一次，交易序號與處理標記在入帳後才有，其他 writer 的資料保留',
			200 === $r->get_status() && 1 === NotifyFixture::$settled && 'processing' === NotifyFixture::$row['status']
			&& 'T-7' === ( $after['_ys_jkopay_trade_no'] ?? null ) && $has_marker() && [ 'refund' => 'succeeded' ] === ( $after['_fixture_other_writer'] ?? null ) );
	}

	// 第二格：核心入帳暫時失敗，包含相同簽章重送，不得被前置 replay 短路。
	$request = $boot(); NotifyFixture::$status_error_once = true; $r = $notify( $request );
	$check( 'M2', '首次 mark_paid 失敗回 500，標記仍未寫入', 500 === $r->get_status() && ! $has_marker() && 'pending' === NotifyFixture::$row['status'] );
	$r = $notify( $request );
	$check( 'M2', '第二次同 body／signature 成功，實際入帳一次', 200 === $r->get_status() && 1 === NotifyFixture::$settled && $has_marker() );

	// 第三格：已成功的重複通知只 noop，不能再推進訂單。
	$before = NotifyFixture::$transitions; $r = $notify( $request );
	$check( 'M3', '成功後第三次相同通知為 200 noop、零新增推進', 200 === $r->get_status() && $before === NotifyFixture::$transitions && 1 === NotifyFixture::$settled );

	// 第四格：以核心嚴格布林 retryable 決定 ACK；D10 起付款成功被拒要記帳（不入帳）給店家處理。
	$ledger = static function (): array {
		global $wpdb;
		$detail = json_decode( (string) $wpdb->value, true ) ?: [];
		return is_array( $detail['_ys_jkopay_late_settlements'] ?? null ) ? array_values( $detail['_ys_jkopay_late_settlements'] ) : [];
	};
	/** 付款成功沒有入帳、已記一筆帳（原因相符）、沒有處理標記與交易序號、回 200。 */
	$held = static function ( WP_REST_Response $response, string $reason ) use ( $has_marker, $ledger ): bool {
		global $wpdb;
		$detail = json_decode( (string) $wpdb->value, true ) ?: [];
		$rows = $ledger();
		return 200 === $response->get_status() && 0 === NotifyFixture::$settled && 'pending' === NotifyFixture::$row['status']
			&& ! $has_marker() && ! array_key_exists( '_ys_jkopay_trade_no', $detail )
			&& 1 === count( $rows ) && $reason === ( $rows[0]['reason'] ?? null ) && 'T-7' === ( $rows[0]['trade_no'] ?? null );
	};
	$request = $boot();
	if ( 'newebpay' === $provider ) { NotifyFixture::$decoded['Result']['Amt'] = 1; }
	else { $body = json_decode( $request->body, true ); $body['transaction']['final_price'] = '1'; $request->body = wp_json_encode( $body ); }
	$r = $notify( $request );
	$check( 'M4', 'f. 付款金額與這次嘗試不符：200、不入帳、不送核心、記帳（amount_mismatch）', $held( $r, 'amount_mismatch' ) && 0 === NotifyFixture::$transitions );
	// 訂單已結束（逾時）時收到目前號碼的付款成功。YS CART 3.0.4 以前核心拒絕入帳，記帳給店家；3.0.4 起恢復成已付款。
	// 兩種核心都一樣：付款明細寫不進去要回 500 讓街口重送，那一次不動訂單。
	$restores = '' !== $core && 1 === preg_match( "/define\\(\\s*'YS_ECOMMERCE_VERSION',\\s*'([^']+)'\\s*\\)/", (string) file_get_contents( $core . '/ys-cart.php' ), $core_version )
		&& version_compare( $core_version[1], '3.0.4', '>=' );
	$request = $boot(); NotifyFixture::$row['status'] = 'timeout'; $wpdb->query_error_once = true; $r = $notify( $request );
	$check( 'M4', 'a. 訂單已逾時、付款明細寫不進去：回 500、沒有帳本、不入帳、訂單不動',
		500 === $r->get_status() && [] === $ledger() && 0 === NotifyFixture::$settled && 'timeout' === NotifyFixture::$row['status'] );
	$r = $notify( $request );
	if ( $restores ) {
		$after = json_decode( (string) $wpdb->value, true ) ?: [];
		$marks = $after['_ys_payment_settlement']['paid_after_close_restored'] ?? null;
		$check( 'M4', 'a. 重送後（YS CART 3.0.4 起）：200、逾時的訂單恢復成已付款一次、店家通知一次，交易序號與處理標記跟著入帳寫入，沒有帳本',
			200 === $r->get_status() && 'mark_paid' === ( $r->get_data()['action'] ?? null ) && 1 === NotifyFixture::$settled && 'processing' === NotifyFixture::$row['status']
			&& 'T-7' === ( $after['_ys_jkopay_trade_no'] ?? null ) && $has_marker() && [] === $ledger() && [ 7 ] === NotifyFixture::$restored
			&& is_array( $marks ) && 1 === count( $marks ) && 'timeout' === ( $marks[ hash( 'sha256', 'payment|T-7' ) ]['from'] ?? null ) );
	} else {
		$left = NotifyFixture::$row['status']; NotifyFixture::$row['status'] = 'pending';
		$check( 'M4', 'a. 重送後：200、帳本一筆（lifecycle_rejected）、不入帳、訂單留在逾時、不寫處理標記與交易序號', 'timeout' === $left && $held( $r, 'lifecycle_rejected' ) );
	}
	if ( '' === $core ) {
		$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => 'pending', 'to' => 'processing', 'message' => 'fixture rejected' ] ];
		$r = $notify( $request );
		$check( 'M4', 'a. 嚴格 false 的拒絕入帳：200＋帳本（lifecycle_rejected），不入帳、不寫交易序號', $held( $r, 'lifecycle_rejected' ) );
		$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'retryable' => true, 'outcome' => 'error' ] ]; $r = $notify( $request );
		$check( 'M4', 'b. retryable=true 回 500 且無標記、無帳本', 500 === $r->get_status() && ! $has_marker() && 0 === NotifyFixture::$settled && [] === $ledger() );
		$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'outcome' => 'rejected' ] ]; $r = $notify( $request );
		$check( 'M4', 'c. 缺 retryable 回 500', 500 === $r->get_status() && ! $has_marker() && [] === $ledger() );
		foreach ( [ 'false', 0, null, [], 'true', 1 ] as $value ) {
			$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'retryable' => $value ] ]; $r = $notify( $request );
			$check( 'M4', 'd. 非布林 ' . get_debug_type( $value ) . ' 回 500', 500 === $r->get_status() && ! $has_marker() && 0 === NotifyFixture::$settled );
		}
		foreach ( [ null, false, 'invalid', 1, new stdClass(), [], [ 'success' => 0, 'retryable' => false ], [ 'success' => 'false', 'retryable' => false ] ] as $value ) {
			$request = $boot(); NotifyFixture::$results = [ $value ]; $r = $notify( $request );
			$check( 'M4', '格式異常的核心結果 ' . get_debug_type( $value ) . ' 回 500', 500 === $r->get_status() && ! $has_marker() && 0 === NotifyFixture::$settled );
		}
		$request = $boot(); NotifyFixture::$results = [ new RuntimeException( 'fixture lifecycle exception' ) ]; $r = $notify( $request );
		$check( 'M4', '核心例外回 500、不標記、不入帳', 500 === $r->get_status() && ! $has_marker() && 0 === NotifyFixture::$settled );
		$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected', 'from' => str_repeat( 'f', 2048 ), 'to' => str_repeat( 't', 2048 ), 'message' => str_repeat( 'm', 4096 ) ] ]; $r = $notify( $request );
		$entry = (string) json_encode( $ledger() );
		$check( 'M4', '超長核心文字不進帳本：帳本只留有界事實，不含核心訊息、原始 payload 或簽章',
			$held( $r, 'lifecycle_rejected' ) && strlen( $entry ) < 1024 && ! str_contains( $entry, 'mmmm' ) && ! str_contains( $entry, 'ffff' ) && ! str_contains( $entry, 'tttt' ) && ! str_contains( $entry, 'fixture-signature' ) );
		$request = $boot(); NotifyFixture::$throw_log = true; NotifyFixture::$results = [ [ 'success' => false, 'retryable' => false, 'outcome' => 'rejected' ] ]; $r = $notify( $request );
		$check( 'M4', '日誌寫失敗不改變回覆：拒絕入帳仍 200＋帳本，不落標記、不改狀態', $held( $r, 'lifecycle_rejected' ) );
		// e. 付款成功通知只有「已入帳或冪等」「帳本已寫入」才回 200。
		$hooked = static fn(): bool => in_array( 'ys_jkopay_payment_status_changed', NotifyFixture::$actions, true );
		// Core 回 lost＝這一次沒寫進去（訂單狀態期間被別的寫入者改掉），不代表錢已入帳：回 500 讓街口重送。
		$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'retryable' => false, 'outcome' => 'lost', 'from' => 'pending', 'to' => 'processing', 'message' => 'fixture lost' ] ];
		$r = $notify( $request );
		$check( 'M4', 'e. Core 回 lost：回 500、不入帳、沒有帳本、不寫標記、不發 hook',
			500 === $r->get_status() && 0 === NotifyFixture::$settled && [] === $ledger() && ! $has_marker() && ! $hooked() );
		$r = $notify( $request );
		$check( 'M4', 'e. lost 後街口重送：200、入帳一次、標記在入帳後才有、hook 一次',
			200 === $r->get_status() && 1 === NotifyFixture::$settled && $has_marker() && [] === $ledger()
			&& 1 === count( array_keys( NotifyFixture::$actions, 'ys_jkopay_payment_status_changed', true ) ) );
		// Core 未來若回不認得的結果（retryable=false 但不是拒絕入帳）：說不清就讓街口重送，不得回 200。
		$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'retryable' => false, 'outcome' => 'fixture_unknown_outcome' ] ];
		$r = $notify( $request );
		$check( 'M4', 'e. Core 回不認得的不可重試結果：回 500、不入帳、沒有帳本、不發 hook',
			500 === $r->get_status() && 0 === NotifyFixture::$settled && [] === $ledger() && ! $hooked() );
		// Core 回 stale、外掛重讀卻仍判成目前嘗試（舊 Core 的守衛拿不到訂單列時就是這樣）：記帳給店家，不入帳。
		$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'retryable' => false, 'outcome' => 'stale' ] ];
		$r = $notify( $request );
		$check( 'M4', 'e. Core 回 stale 但重讀仍判目前嘗試（無法歸屬）：200＋帳本（attempt_unattributable），不入帳、不發 hook',
			$held( $r, 'attempt_unattributable' ) && ! $hooked() );
		$request = $boot(); NotifyFixture::$results = [ [ 'success' => false, 'retryable' => false, 'outcome' => 'stale' ] ]; $wpdb->query_error_once = true;
		$r = $notify( $request );
		$check( 'M4', 'e. 無法歸屬且帳本寫失敗：回 500、沒有帳本、不入帳', 500 === $r->get_status() && [] === $ledger() && 0 === NotifyFixture::$settled );
	}

	// 第五格：既有永久錯入口回應原樣，拒絕後不碰訂單狀態。
	$request = $boot(); NotifyFixture::$valid = false; $r = $notify( $request );
	$check( 'M5', '錯簽章維持既有 400／401', ( 'newebpay' === $provider ? 400 : 401 ) === $r->get_status() && 0 === NotifyFixture::$transitions && ! $has_marker() );
	$request = $boot(); NotifyFixture::$missing = true; $r = $notify( $request );
	if ( 'jkopay' === $provider ) {
		// 合併整合：街口付款成功通知查無訂單時回 500 並記一筆 CRITICAL，讓街口重送（成功款要留得下紀錄）；非成功狀態仍回 200（見 v124）。
		$missing_criticals = array_filter( NotifyFixture::$logs, static fn( array $log ): bool => 'error' === $log['level'] && 'jkopay_webhook' === $log['channel'] && str_starts_with( (string) $log['message'], 'CRITICAL:' ) );
		$check( 'M5', '付款成功找不到單：500＋一筆 CRITICAL、不入帳', 500 === $r->get_status() && 1 === count( $missing_criticals ) && 0 === NotifyFixture::$settled );
	} else {
		$check( 'M5', '找不到單維持 200、不入帳', 200 === $r->get_status() && 0 === NotifyFixture::$settled );
	}
	if ( 'jkopay' === $provider ) {
		$request = $boot(); $request->body = '{'; $r = $notify( $request ); $check( 'M5', '格式錯維持 400', 400 === $r->get_status() && 0 === NotifyFixture::$transitions );
		$request = $boot(); $request->body = '{}'; $r = $notify( $request ); $check( 'M5', '缺 transaction 維持 422', 422 === $r->get_status() && 0 === NotifyFixture::$transitions );
	}
	$request = $boot();
	if ( 'newebpay' === $provider ) { NotifyFixture::$decoded['Result']['PaymentType'] = 'VACC'; NotifyFixture::$decoded['Result']['PayTime'] = ''; NotifyFixture::$decoded['Result']['TradeStatus'] = '0'; }
	else { $body = json_decode( $request->body, true ); $body['transaction']['status'] = 102; $request->body = wp_json_encode( $body ); }
	$r = $notify( $request );
	$check( 'M5', '非付款成功通知維持 200，沒有入帳', 200 === $r->get_status() && 0 === NotifyFixture::$settled );

	// 第六格：入帳不仰賴瀏覽器 Return。藍新 Return 失敗後仍能由 Notify 補入帳。
	$request = $boot();
	if ( 'newebpay' === $provider ) {
		NotifyFixture::$status_error_once = true;
		try { $controller::handle_return( $request ); } catch ( NotifyRedirect $redirect ) {}
		$check( 'M6', '瀏覽器 Return 入帳失敗仍保持 pending', 'pending' === NotifyFixture::$row['status'] );
	}
	$r = $notify( $request );
	$check( 'M6', 'Notify 自己完成入帳，不需再走 Return', 200 === $r->get_status() && 'processing' === NotifyFixture::$row['status'] && 1 === NotifyFixture::$settled );

	// 第七格（D10 改寫）：已處理標記不再單獨寫（跟著入帳同一句），只留「舊版毒化標記不當成功」。
	$request = $boot(); $detail = json_decode( (string) $wpdb->value, true );
	if ( 'newebpay' === $provider ) { $detail['_ys_newebpay_trade_no'] = 'T-7'; $detail[ $marker ] = 'SUCCESS|1|T-7|2026-10-18 12:00:00'; NotifyFixture::$seen['newebpay_notify|fixture-signature'] = true; }
	else { $detail['_ys_jkopay_trade_no'] = 'T-7'; $detail[ $marker ] = 0; }
	$wpdb->value = wp_json_encode( $detail ); $r = $notify( $request ); $after = json_decode( (string) $wpdb->value, true );
	$check( 'M7', '舊標記＋pending 必須重新入帳，保留其他 writer 的 ledger', 200 === $r->get_status() && 1 === NotifyFixture::$settled && [ 'refund' => 'succeeded' ] === $after['_fixture_other_writer'] );

	echo json_encode( [ 'provider' => $provider, 'core_root' => $core, 'core_lifecycle' => '' === $core ? 'stub' : 'original-source', 'external_effects' => 'stub', 'pass' => $pass, 'fail' => $fail, 'cells' => $cells ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
	exit( 0 === $fail ? 0 : 1 );
}
