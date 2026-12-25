<?php
/**
 * D10 街口付款嘗試綁定離線夾具。
 *
 * --core-root 指向 Core 31563cc8 的 git archive 匯出：付款明細 CAS（YSPaymentDetailStore）、付款嘗試（YSPaymentAttempt）、
 * 派送（YSPaymentDispatch）、狀態轉換（YSPaymentLifecycleService）、DTO 與對帳結果都用 Core 原始碼。
 * --plugin-root 指向要測的外掛樹（預設本 repo）。外掛的 client 也是原始碼，只有 wp_remote_post 是替身。
 *
 * 替身：WP 函式、訂單列 SQL（只解析本測具會遇到的 SELECT／UPDATE 形狀，其他一律丟例外）、街口 HTTP、
 * 訂單事件、店家通知、付款後效果、續約結算路徑的擁有者交易（只到 Core 回 stale 為止，見 Services\Subscription 段）。
 * 不連資料庫、不連街口、不讀任何站台設定或金鑰。
 */

declare( strict_types = 1 );

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	// 要用核心供應商開關的測具先自己定義外掛目錄；沒定義的測具不載入核心的供應商開關，照設定值判斷啟用。
	$GLOBALS['d10_real_lifecycle'] = defined( 'YS_CART_JKOPAY_DIR' );
	// 核心顯示付款方式名稱時會讀外掛的 manifest.php，所以目錄要指到外掛根目錄，不能是測試目錄。
	defined( 'YS_CART_JKOPAY_DIR' ) || define( 'YS_CART_JKOPAY_DIR', rtrim( $GLOBALS['d10_plugin_root'], '/\\' ) . '/' );
	defined( 'YS_CART_JKOPAY_VERSION' ) || define( 'YS_CART_JKOPAY_VERSION', 'fixture' );
	defined( 'YS_CART_JKOPAY_BASENAME' ) || define( 'YS_CART_JKOPAY_BASENAME', 'ys-cart-jkopay/ys-cart-jkopay.php' );

	final class D10 {
		public const SECRET     = 'fixture-secret-key-not-real';
		public const STORE_ID   = 'store-fixture-0001';
		public const TABLE      = 'wp_ys_ec_orders';
		public const GATEWAY_ID = 'ys_ec_jkopay';

		public static string $core_root   = '';
		public static string $plugin_root = '';

		/** @var array<int,array<string,mixed>> */
		public static array $rows = [];
		/** @var array<string,string> */
		public static array $settings = [];
		/** @var array<string,list<array{0:int,1:callable,2:int}>> */
		public static array $filters = [];
		public static array $fired = [];
		public static array $logs = [];
		public static array $http = [];
		/** @var array<string,list<mixed>> */
		public static array $jko_script = [];
		public static array $jko_orders = [];
		public static ?array $inquiry_body = null;
		/** @var (callable(string,array):void)|null */
		public static $on_http = null;
		public static array $events = [];
		public static array $event_keys = [];
		public static array $notices = [];
		public static array $notice_keys = [];
		/** @var list<int> 核心恢復已結束的訂單之後，請結算政策寄店家信的訂單（依序）。 */
		public static array $restored = [];
		public static array $transitions = [];
		public static array $writes = [];
		/** @var list<callable(int,array,string):?string> */
		public static array $update_hooks = [];
		/** @var list<callable(string,int):void> */
		public static array $select_hooks = [];
		public static bool $order_update_fail = false;
		public static array $order_updates = [];
		/**
		 * YSOrder::find()／find_by_number() 的讀取故障佇列：每讀一次取一個；
		 * null＝正常、'fail'＝查詢失敗（回 null 並留下 $wpdb->last_error）、'throw'＝丟例外。
		 *
		 * @var list<?string>
		 */
		public static array $read_faults = [];
		/** @var list<array{via:string,key:string,effect:string,row:bool}> YSOrder 讀取紀錄（依序）。 */
		public static array $reads = [];
		/**
		 * 真 Core YSOrder::find() 的請求內快取（src/Models/YSOrder.php find()／forget()）：查無或查詢失敗記住 null，
		 * 直到 forget()（R3：讓「讀單前先 forget」可以被測到）。
		 *
		 * @var array<int,true>
		 */
		public static array $null_cached = [];
		/**
		 * 讀到的列也照真 Core 留在請求內快取，forget() 才清；同一行程裡別處直接改 D10::$rows，
		 * 沒 forget 的 find() 仍回快取裡的舊列。Core 自己的寫入（composite CAS 贏、整列更新、付款明細 CAS）照真 Core 會 forget。
		 *
		 * @var array<int,object>
		 */
		public static array $row_cache = [];
		/**
		 * 讀到列之後、回給呼叫端之前的 hook（S17）：測具用 d10_other_request() 在裡面模擬「另一個請求」緊接著這次讀取改單。
		 *
		 * @var list<callable(string,string,object):void>
		 */
		public static array $read_hooks = [];
		/**
		 * 限流替身（R3 後續：金流通知不准依次數擋驗章通過的請求）：照 Core YSRateLimiter::check() 的計數語意——
		 * 同一個鍵次數已達上限回 false，否則加一回 true；每次呼叫都記下鍵、上限、窗口。
		 *
		 * @var list<array{key:string,max:int,window:int}>
		 */
		public static array $rate_calls = [];
		/** @var array<string,int> */
		public static array $rate_counts = [];
		/** IP 允許清單替身的結果，與被問到的 context（依序）。 */
		public static bool $ip_allowed = true;
		/** @var list<string> */
		public static array $ip_checks = [];
		/**
		 * 續約結算路徑的假 Core：假 YSSubscriptionSettlementTransaction::prepare() 讀快照之前依序呼叫，
		 * 測具在裡面用 d10_other_request() 模擬「Core 分流讀單之後、prepare 讀快照之前」另一個請求重付。
		 *
		 * @var list<callable(int):void>
		 */
		public static array $prepare_hooks = [];
		/** @var list<int> 假 prepare() 被呼叫時的訂單 ID（依序）；有值＝Core 真的走了續約結算路徑。 */
		public static array $prepare_calls = [];
		/** @var array<string,mixed> update_option() 寫進來的站台設定；測具直接預放的在 $GLOBALS['d10_options']。 */
		public static array $options = [];
		/** 依狀態與付款明細鍵整批找訂單（D10Wpdb::get_col()）的次數；$scan_fail 為 true 時模擬查詢失敗。 */
		public static int $scans = 0;
		public static bool $scan_fail = false;

		public static function reset(): void {
			self::$options = [];
			self::$scans = 0;
			self::$scan_fail = false;
			self::$rows = [];
			self::$filters = [];
			self::$fired = [];
			self::$logs = [];
			self::$http = [];
			self::$jko_script = [];
			self::$jko_orders = [];
			self::$inquiry_body = null;
			self::$on_http = null;
			self::$events = [];
			self::$event_keys = [];
			self::$notices = [];
			self::$notice_keys = [];
			self::$restored = [];
			self::$transitions = [];
			self::$writes = [];
			self::$update_hooks = [];
			self::$select_hooks = [];
			self::$order_update_fail = false;
			self::$order_updates = [];
			self::$read_faults = [];
			self::$reads = [];
			self::$null_cached = [];
			self::$row_cache = [];
			self::$read_hooks = [];
			self::$rate_calls = [];
			self::$rate_counts = [];
			self::$ip_allowed = true;
			self::$ip_checks = [];
			self::$prepare_hooks = [];
			self::$prepare_calls = [];
			self::$settings = [
				'ys_ec_jkopay_store_id'      => self::STORE_ID,
				'ys_ec_jkopay_api_key'       => 'api-fixture-not-real',
				'ys_ec_jkopay_secret_key'    => self::SECRET,
				'ys_ec_jkopay_test_mode'     => '1',
				'ys_ec_jkopay_qr_valid_time' => '600',
				'ys_ec_jkopay_payment_type'  => 'onetime',
				'ys_ec_jkopay_enabled'       => '1',
			];
		}

		public static function seed( int $id, array $over = [] ): void {
			unset( self::$null_cached[ $id ], self::$row_cache[ $id ] );
			self::$rows[ $id ] = array_merge( [
				'id'                      => (string) $id,
				'order_number'            => sprintf( 'YS20261202%04d', $id ),
				'status'                  => 'pending',
				'total'                   => '500.00',
				'currency'                => 'TWD',
				'gateway_id'              => null,
				'payment_method'          => self::GATEWAY_ID,
				'gateway_trade_no'        => null,
				'payment_detail'          => '{}',
				'customer_id'             => '0',
				'user_id'                 => '0',
				'subscription_period_key' => null,
				'updated_at'              => '2026-12-02 11:00:00',
			], $over );
		}

		/** @return array<string,mixed> */
		public static function detail( int $id ): array {
			$raw     = self::$rows[ $id ]['payment_detail'] ?? null;
			$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
			return is_array( $decoded ) ? $decoded : [];
		}

		public static function set_detail( int $id, array $detail ): void {
			self::$rows[ $id ]['payment_detail'] = json_encode( $detail );
		}

		public static function status( int $id ): string {
			return (string) ( self::$rows[ $id ]['status'] ?? '' );
		}

		/** @return list<array<string,mixed>> */
		public static function calls( string $endpoint ): array {
			return array_values( array_filter( self::$http, static fn( array $c ): bool => $endpoint === $c['endpoint'] ) );
		}

		public static function paid_transitions( int $id ): int {
			return count( array_filter( self::$transitions, static fn( array $t ): bool => $id === $t['id'] && 'processing' === $t['to'] ) );
		}

		/** @return list<array<string,mixed>> */
		public static function ledger( int $id ): array {
			$ledger = self::detail( $id )['_ys_jkopay_late_settlements'] ?? [];
			return is_array( $ledger ) ? array_values( $ledger ) : [];
		}

		public static function events_for( int $id, string $action ): int {
			return count( array_filter( self::$events, static fn( array $e ): bool => $id === $e['order_id'] && $action === $e['action'] ) );
		}
	}

	final class D10Wpdb {
		public string $prefix = 'wp_';
		public string $last_error = '';
		public int $insert_id = 0;
		public bool $reference_writable = true;
		public array $references = [];

		public function prepare( string $sql, mixed ...$args ): string {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = array_values( $args[0] );
			}
			return json_encode( [ 'sql' => $sql, 'args' => $args ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION );
		}

		public function get_row( string $prepared ): ?object {
			$this->last_error = '';
			$p = json_decode( $prepared, true );
			if ( ! is_array( $p ) || ! is_string( $p['sql'] ?? null ) ) {
				throw new \RuntimeException( 'D10 fixture: unsupported raw SQL read: ' . substr( $prepared, 0, 120 ) );
			}
			if ( 1 !== preg_match( '/^\s*SELECT\s+(.+?)\s+FROM\s+(\S+)\s+WHERE\s+id\s*=\s*%d\s*$/is', $p['sql'], $m ) || D10::TABLE !== $m[2] ) {
				throw new \RuntimeException( 'D10 fixture: unsupported SELECT: ' . $p['sql'] );
			}
			$id = (int) ( $p['args'][0] ?? 0 );
			foreach ( D10::$select_hooks as $hook ) {
				$hook( $p['sql'], $id );
			}
			if ( ! isset( D10::$rows[ $id ] ) ) {
				return null;
			}
			$out = [];
			foreach ( explode( ',', $m[1] ) as $column ) {
				$column = trim( $column, " `\r\n\t" );
				if ( '*' === $column ) {
					$out = D10::$rows[ $id ];
					continue;
				}
				if ( ! array_key_exists( $column, D10::$rows[ $id ] ) ) {
					throw new \RuntimeException( 'D10 fixture: unknown column ' . $column );
				}
				$out[ $column ] = D10::$rows[ $id ][ $column ];
			}
			return (object) $out;
		}

		public function get_var( string $prepared ): mixed {
			throw new \RuntimeException( 'D10 fixture: unsupported get_var' );
		}

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		/** 只認一種形狀：SELECT id FROM 訂單表 WHERE status IN ( … ) AND ( payment_detail LIKE … OR … )，LIKE 的值是前後各一個 % 夾住的字。 */
		public function get_col( string $prepared ): array {
			$this->last_error = '';
			++D10::$scans;
			if ( D10::$scan_fail ) {
				$this->last_error = 'fixture scan failure';
				return [];
			}
			$query = json_decode( $prepared, true );
			$sql   = (string) preg_replace( '/\s+/', ' ', (string) ( $query['sql'] ?? '' ) );
			if ( 1 !== preg_match( '/^SELECT id FROM (\S+) WHERE status IN \( (%s(?:, ?%s)*) \) AND \( (payment_detail LIKE %s(?: OR payment_detail LIKE %s)*) \)$/D', $sql, $m ) || D10::TABLE !== $m[1] ) {
				throw new \RuntimeException( 'D10 fixture: unsupported get_col: ' . $sql );
			}
			$count    = substr_count( $m[2], '%s' );
			$statuses = array_slice( $query['args'], 0, $count );
			$needles  = array_map( static fn( string $like ): string => stripslashes( substr( $like, 1, -1 ) ), array_slice( $query['args'], $count ) );
			$ids      = [];
			foreach ( D10::$rows as $id => $row ) {
				foreach ( $needles as $needle ) {
					if ( in_array( $row['status'], $statuses, true ) && str_contains( (string) $row['payment_detail'], $needle ) ) {
						$ids[] = (string) $id;
						break;
					}
				}
			}
			return $ids;
		}

		public function get_results( string $prepared, mixed $output = null ): array {
			$query = json_decode( $prepared, true );
			if ( str_contains( (string) ( $query['sql'] ?? '' ), 'FROM wp_ys_ec_order_payment_reference_index' ) && ! str_contains( $query['sql'], 'JSON_' ) ) {
				[ $provider, $number ] = $query['args'];
				$id = $this->references[ $provider . ':' . $number ] ?? null;
				return null === $id ? [] : [ (object) ( D10::$rows[ $id ] ?? [] ) ];
			}
			if ( str_contains( (string) ( $query['sql'] ?? '' ), '_ys_jkopay_issued_numbers' ) ) {
				$number = $query['args'][0] ?? null;
				$matches = [];
				foreach ( D10::$rows as $id => $row ) {
					$detail = D10::detail( $id );
					if ( $number === ( $detail['ys_jkopay_platform_order_id'] ?? null )
						|| in_array( $number, $detail['_ys_jkopay_issued_numbers'] ?? [], true ) ) {
						$matches[] = (object) $row;
					}
				}
				return array_slice( $matches, 0, 2 );
			}
			throw new \RuntimeException( 'D10 fixture: unsupported get_results' );
		}

		public function query( string $prepared ): int|false {
			$this->last_error = '';
			$p = json_decode( $prepared, true );
			if ( str_contains( (string) ( $p['sql'] ?? '' ), 'INSERT INTO wp_ys_ec_order_payment_reference_index' )
				&& str_contains( (string) $p['sql'], 'WHERE id = %d' ) ) {
				if ( ! $this->reference_writable ) {
					$this->last_error = 'fixture index write failed';
					return false;
				}
				[ $provider, $number, $id ] = $p['args'];
				if ( ! \YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo::issued( D10::detail( $id ), $provider, $number ) ) {
					return 0;
				}
				$this->references[ $provider . ':' . $number ] ??= $id;
				return 1;
			}
			if ( ! is_array( $p ) || 1 !== preg_match( '/^\s*UPDATE\s+(\S+)\s+SET\s+(.+?)\s+WHERE\s+(.+)$/s', (string) ( $p['sql'] ?? '' ), $m ) || D10::TABLE !== $m[1] ) {
				throw new \RuntimeException( 'D10 fixture: unsupported write SQL' );
			}
			$args = $p['args'];
			$set  = [];
			foreach ( explode( ',', $m[2] ) as $assignment ) {
				if ( 1 !== preg_match( '/^`?([a-z_]+)`?\s*=\s*%[sd]$/', trim( $assignment ), $a ) ) {
					throw new \RuntimeException( 'D10 fixture: unsupported SET ' . $assignment );
				}
				$set[ $a[1] ] = array_shift( $args );
			}
			$conditions = [];
			foreach ( explode( ' AND ', $m[3] ) as $condition ) {
				$condition = trim( $condition );
				if ( 1 === preg_match( '/^id\s*=\s*%d$/', $condition ) ) {
					$conditions[] = [ 'id', 'eq_int', array_shift( $args ) ];
				} elseif ( 1 === preg_match( '/^BINARY (\w+) = BINARY %s$/', $condition, $c ) ) {
					$conditions[] = [ $c[1], 'binary', array_shift( $args ) ];
				} elseif ( 'CAST( CAST( payment_detail AS CHAR ) AS BINARY ) = CAST( %s AS BINARY )' === $condition ) {
					$conditions[] = [ 'payment_detail', 'binary', array_shift( $args ) ];
				} elseif ( 1 === preg_match( '/^`?(\w+)`? IS NULL$/', $condition, $c ) ) {
					$conditions[] = [ $c[1], 'null', null ];
				} elseif ( 1 === preg_match( '/^`?(\w+)`?\s*=\s*%s$/', $condition, $c ) ) {
					$conditions[] = [ $c[1], 'eq', array_shift( $args ) ];
				} else {
					throw new \RuntimeException( 'D10 fixture: unsupported WHERE ' . $condition );
				}
			}
			if ( [] !== $args ) {
				throw new \RuntimeException( 'D10 fixture: placeholder count mismatch' );
			}
			$id = (int) $conditions[0][2];
			foreach ( D10::$update_hooks as $hook ) {
				$effect = $hook( $id, $set, (string) $p['sql'] );
				if ( 'fail' === $effect ) {
					$this->last_error = 'fixture write failure';
					return false;
				}
				if ( 'lost' === $effect ) {
					return 0;
				}
			}
			if ( ! isset( D10::$rows[ $id ] ) ) {
				return 0;
			}
			$row = D10::$rows[ $id ];
			foreach ( $conditions as [ $column, $kind, $value ] ) {
				if ( 'id' === $column ) {
					continue;
				}
				if ( ! array_key_exists( $column, $row ) ) {
					throw new \RuntimeException( 'D10 fixture: unknown WHERE column ' . $column );
				}
				$actual = $row[ $column ];
				$ok = match ( $kind ) {
					'binary' => null !== $actual && (string) $actual === (string) $value,
					'null'   => null === $actual,
					'eq'     => null !== $actual && ( is_numeric( $actual ) && is_numeric( $value )
						? abs( (float) $actual - (float) $value ) < 0.000001
						: (string) $actual === (string) $value ),
					default  => false,
				};
				if ( ! $ok ) {
					return 0;
				}
			}
			foreach ( $set as $column => $value ) {
				D10::$rows[ $id ][ $column ] = null === $value ? null : (string) $value;
			}
			D10::$writes[] = [ 'id' => $id, 'columns' => array_keys( $set ) ];
			return 1;
		}
	}

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_message(): string { return $this->message; }
		public function get_error_code(): string { return $this->code; }
	}

	class WP_REST_Request {
		public function __construct( private string $body = '', private array $headers = [] ) {}
		public function get_body(): string { return $this->body; }
		public function get_header( string $key ): ?string { return $this->headers[ strtolower( $key ) ] ?? null; }
		public function get_params(): array { return []; }
	}

	class WP_REST_Response {
		public function __construct( private mixed $data = null, private int $status = 200 ) {}
		public function get_status(): int { return $this->status; }
		public function get_data(): mixed { return $this->data; }
	}

	function current_time( string $type, mixed $gmt = 0 ): string|int {
		return 'mysql' === $type ? '2026-12-02 12:00:00' : 1796212800;
	}
	function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $value, $flags, $depth );
	}
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		D10::$filters[ $hook ][] = [ $priority, $callback, $accepted_args ];
		return true;
	}
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_filter( $hook, $callback, $priority, $accepted_args );
	}
	function has_filter( string $hook ): bool {
		return ! empty( D10::$filters[ $hook ] );
	}
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		$callbacks = D10::$filters[ $hook ] ?? [];
		usort( $callbacks, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		foreach ( $callbacks as [ , $callback, $accepted ] ) {
			$value = $callback( ...array_slice( array_merge( [ $value ], $args ), 0, max( 1, $accepted ) ) );
		}
		return $value;
	}
	function do_action( string $hook, mixed ...$args ): void {
		D10::$fired[] = [ 'hook' => $hook, 'args' => $args ];
		if ( 'shutdown' === $hook ) {
			return;
		}
		$callbacks = D10::$filters[ $hook ] ?? [];
		usort( $callbacks, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		foreach ( $callbacks as [ , $callback, $accepted ] ) {
			$callback( ...array_slice( $args, 0, $accepted ) );
		}
	}
	function remove_filter( string $hook, mixed $callback, int $priority = 10 ): bool {
		foreach ( D10::$filters[ $hook ] ?? [] as $index => $entry ) {
			if ( $entry[1] === $callback && $entry[0] === $priority ) {
				unset( D10::$filters[ $hook ][ $index ] );
				return true;
			}
		}
		return false;
	}
	function remove_action( string $hook, mixed $callback, int $priority = 10 ): bool { return remove_filter( $hook, $callback, $priority ); }
	function wp_timezone(): DateTimeZone { return new DateTimeZone( 'UTC' ); }
	function get_option( string $name, mixed $default = false ): mixed { return D10::$options[ $name ] ?? $GLOBALS['d10_options'][ $name ] ?? $default; }
	function update_option( string $name, mixed $value, mixed $autoload = null ): bool { D10::$options[ $name ] = $value; return true; }
	function get_transient( string $name ): mixed { return false; }
	function set_transient( string $name, mixed $value, int $ttl = 0 ): bool { return true; }
	function delete_transient( string $name ): bool { return true; }
	function wp_cache_get( mixed ...$args ): mixed { return false; }
	function wp_cache_set( mixed ...$args ): bool { return true; }
	function wp_cache_delete( mixed ...$args ): bool { return true; }
	function home_url( string $path = '' ): string { return 'https://shop.fixture.invalid' . $path; }
	function rest_url( string $path = '' ): string { return 'https://shop.fixture.invalid/wp-json/' . ltrim( $path, '/' ); }
	function admin_url( string $path = '' ): string { return 'https://shop.fixture.invalid/wp-admin/' . ltrim( $path, '/' ); }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_date( string $format, ?int $timestamp = null ): string { return gmdate( $format, $timestamp ?? 1796212800 ); }
	function wp_generate_uuid4(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}
	function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
	function wp_remote_retrieve_response_code( mixed $response ): int|string { return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : ''; }
	function wp_remote_retrieve_body( mixed $response ): string { return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : ''; }
	if ( ! function_exists( 'sanitize_key' ) ) {
		// 核心收外掛的 manifest 時會用到；沒有它，manifest 會整份被退回。
		function sanitize_key( mixed $key ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	}
	if ( ! function_exists( 'mb_substr' ) ) {
		// -n 下沒有 mbstring；舊版閘道用 mb_substr 截商城單號（本測具的單號全是 ASCII）。
		function mb_substr( string $string, int $start, ?int $length = null, ?string $encoding = null ): string {
			return null === $length ? substr( $string, $start ) : substr( $string, $start, $length );
		}
	}

	/** 街口替身：預設照文件回 Entry（同號不同固定欄位回 200、已付款回 101）、Inquiry、Refund。 */
	function wp_remote_post( string $url, array $args = [] ): array|WP_Error {
		$path    = (string) parse_url( $url, PHP_URL_PATH );
		$payload = json_decode( (string) ( $args['body'] ?? '' ), true );
		$payload = is_array( $payload ) ? $payload : [];
		$state   = '';
		if ( '/platform/entry' === $path ) {
			$extra = json_decode( (string) ( $payload['extra_info'] ?? '' ), true );
			$oid   = is_array( $extra ) ? (int) ( $extra['order_id'] ?? 0 ) : 0;
			if ( $oid > 0 ) {
				$state = \YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch::state( D10::detail( $oid ) );
			}
		}
		// R4.1：多記 wp_remote_post 的原始參數（逾時、轉址、標頭、原始 body），給扣款前確認網址自我檢查的測具核對。
		D10::$http[] = [ 'endpoint' => $path, 'payload' => $payload, 'dispatch_state' => $state, 'url' => $url, 'args' => $args ];
		if ( null !== D10::$on_http ) {
			( D10::$on_http )( $path, $payload );
		}
		if ( ! empty( D10::$jko_script[ $path ] ) ) {
			$next = array_shift( D10::$jko_script[ $path ] );
			if ( $next instanceof WP_Error ) {
				return $next;
			}
			return [ 'response' => [ 'code' => (int) ( $next['code'] ?? 200 ) ], 'body' => json_encode( $next['body'] ) ];
		}
		$reply = static fn( array $body ): array => [ 'response' => [ 'code' => 200 ], 'body' => json_encode( $body ) ];
		if ( '/platform/entry' === $path ) {
			$number = (string) ( $payload['platform_order_id'] ?? '' );
			$fixed  = [ (string) ( $payload['store_id'] ?? '' ), (string) ( $payload['currency'] ?? '' ), (string) ( $payload['total_price'] ?? '' ), (string) ( $payload['final_price'] ?? '' ) ];
			if ( isset( D10::$jko_orders[ $number ] ) ) {
				if ( D10::$jko_orders[ $number ]['paid'] ) {
					return $reply( [ 'result' => '101', 'message' => 'Order is paid', 'result_object' => null ] );
				}
				if ( D10::$jko_orders[ $number ]['fixed'] !== $fixed ) {
					return $reply( [ 'result' => '200', 'message' => 'Order has been used as entry but they do not match with each others', 'result_object' => null ] );
				}
			} else {
				D10::$jko_orders[ $number ] = [ 'fixed' => $fixed, 'paid' => false ];
			}
			return $reply( [ 'result' => '000', 'message' => null, 'result_object' => [
				'payment_url' => 'https://jko.fixture.invalid/pay/' . $number,
				'qr_img'      => 'https://jko.fixture.invalid/qr/' . $number . '.png',
				'qr_timeout'  => 600,
			] ] );
		}
		if ( '/platform/inquiry' === $path ) {
			// 1.1.10 起 Inquiry 只走 GET platform_order_ids（官方文件），不得有 POST 後備。
			throw new \RuntimeException( 'D10 fixture: Inquiry must be GET, got POST' );
		}
		if ( '/platform/refund' === $path ) {
			return $reply( [ 'result' => '000', 'message' => null, 'result_object' => [ 'refund_order_id' => (string) ( $payload['refund_order_id'] ?? '' ) ] ] );
		}
		throw new \RuntimeException( 'D10 fixture: unexpected outbound endpoint ' . $path );
	}

	/**
	 * 街口 Inquiry 替身（GET，官方 `platform_order_ids` 參數放在查詢字串）。
	 * 夾具紀錄的 payload 是解析後的查詢參數，外加 method＝GET。
	 */
	function wp_remote_get( string $url, array $args = [] ): array|WP_Error {
		$path  = (string) parse_url( $url, PHP_URL_PATH );
		$query = [];
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$payload = [ 'method' => (string) ( $args['method'] ?? 'GET' ) ] + $query;
		D10::$http[] = [ 'endpoint' => $path, 'payload' => $payload, 'dispatch_state' => '', 'url' => $url ];
		if ( null !== D10::$on_http ) {
			( D10::$on_http )( $path, $payload );
		}
		if ( '/platform/inquiry' !== $path ) {
			throw new \RuntimeException( 'D10 fixture: unexpected GET endpoint ' . $path );
		}
		if ( ! empty( D10::$jko_script[ $path ] ) ) {
			$next = array_shift( D10::$jko_script[ $path ] );
			if ( $next instanceof WP_Error ) {
				return $next;
			}
			// 'raw' 是原文回應（例如 final_price 寫成 JSON 浮點數 500.0），照原文回、不再 json_encode。
			$body = is_string( $next['raw'] ?? null ) ? $next['raw'] : json_encode( $next['body'] );
			return [ 'response' => [ 'code' => (int) ( $next['code'] ?? 200 ) ], 'body' => $body ];
		}
		return [ 'response' => [ 'code' => 200 ], 'body' => json_encode( D10::$inquiry_body ?? [ 'result' => '000', 'message' => null, 'result_object' => [ 'transactions' => [] ] ] ) ];
	}
}

namespace YangSheep\Ecommerce\Models {
	class YSOrder {
		public const TRANSITION_WON   = 'won';
		public const TRANSITION_LOST  = 'lost';
		public const TRANSITION_ERROR = 'error';
		public const TRANSITION_NO_OP = 'no_op';

		public static function table(): string { return \D10::TABLE; }
		public static function forget( int $id ): void {
			unset( \D10::$null_cached[ $id ], \D10::$row_cache[ $id ] );
		}
		/**
		 * 讀單替身：照下面 find_uncached 讀，並在這次讀單的紀錄（D10::$reads 第一筆新增的）補上呼叫者
		 * （「類別::方法」），讓測具分得出 handler 在入帳流程裡的重讀與 Core 自己的讀單。不改讀單結果。
		 */
		public static function find( int $id ): ?object {
			$trace  = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 );
			$caller = ( $trace[1]['class'] ?? '' ) . '::' . ( $trace[1]['function'] ?? '' );
			$before = count( \D10::$reads );
			try {
				return self::find_uncached( $id );
			} finally {
				if ( isset( \D10::$reads[ $before ] ) ) {
					\D10::$reads[ $before ]['caller'] = $caller;
				}
			}
		}
		public static function find_checked( int $id ): array {
			global $wpdb;
			if ( false === ( $wpdb->ready ?? true ) ) {
				return [ 'status' => 'error' ];
			}
			self::forget( $id );
			try {
				$row = self::find( $id );
			} catch ( \Throwable $error ) {
				return [ 'status' => 'error', 'error' => $error->getMessage() ];
			}
			return '' !== $wpdb->last_error
				? [ 'status' => 'error', 'error' => $wpdb->last_error ]
				: ( null === $row ? [ 'status' => 'missing' ] : [ 'status' => 'found', 'order' => $row ] );
		}
		private static function find_uncached( int $id ): ?object {
			if ( isset( \D10::$null_cached[ $id ] ) ) {
				// 真 Core：快取裡是 null 就直接回 null，不查詢（last_error 不變）。
				\D10::$reads[] = [ 'via' => 'find', 'key' => (string) $id, 'effect' => 'cached_null', 'row' => false ];
				return null;
			}
			if ( isset( \D10::$row_cache[ $id ] ) ) {
				// S17：真 Core 讀到的列也留在快取，同一個物件直接回，不查詢（期間別處改了列也看不到）。
				\D10::$reads[] = [ 'via' => 'find', 'key' => (string) $id, 'effect' => 'cached_row', 'row' => true ];
				return \D10::$row_cache[ $id ];
			}
			$row = self::read_row( 'find', (string) $id, isset( \D10::$rows[ $id ] ) ? $id : 0 );
			if ( null === $row ) {
				\D10::$null_cached[ $id ] = true;
			} else {
				\D10::$row_cache[ $id ] = $row;
			}
			return $row;
		}
		public static function find_by_number( string $number ): ?object {
			$found = 0;
			foreach ( \D10::$rows as $id => $row ) {
				if ( $number === $row['order_number'] ) {
					$found = (int) $id;
					break;
				}
			}
			return self::read_row( 'find_by_number', $number, $found );
		}
		/**
		 * 讀單替身：照真 Core 的讀法（$wpdb->get_row 每句查詢先重設 last_error），
		 * 再依 D10::$read_faults 注入故障：'fail'＝查詢失敗回 null 並留下 last_error，'throw'＝丟例外。
		 */
		private static function read_row( string $via, string $key, int $id ): ?object {
			global $wpdb;
			$wpdb->last_error = '';
			$effect = array_shift( \D10::$read_faults );
			\D10::$reads[] = [ 'via' => $via, 'key' => $key, 'effect' => $effect ?? 'ok', 'row' => $id > 0 ];
			if ( 'fail' === $effect ) {
				$wpdb->last_error = 'fixture read failure';
				return null;
			}
			if ( 'throw' === $effect ) {
				throw new \RuntimeException( 'fixture read exception' );
			}
			if ( $id <= 0 ) {
				return null;
			}
			$row = (object) \D10::$rows[ $id ];
			// S17：這次讀到的列先定下來，hook 之後才改的（例如另一個請求緊接著重付）這一次看不到。
			foreach ( \D10::$read_hooks as $hook ) {
				$hook( $via, $key, $row );
			}
			return $row;
		}
		/** Core 的整列寫入（無條件）；只給舊版閘道與退款憑證持久化使用。 */
		public static function update( int $id, array $data ): bool {
			if ( \D10::$order_update_fail || ! isset( \D10::$rows[ $id ] ) ) {
				return false;
			}
			foreach ( $data as $column => $value ) {
				\D10::$rows[ $id ][ $column ] = null === $value ? null : (string) $value;
			}
			\D10::$order_updates[] = [ 'id' => $id, 'columns' => array_keys( $data ) ];
			self::forget( $id );
			return true;
		}
		public static function issue_tks_token( int $id ): void {}
		public static function generate_order_key( int $id, string $number = '' ): string { return 'fixture-key-' . $id; }
		public static function get_status_label( string $status ): string { return $status; }
		public static function get_items( int $id ): array { return []; }
		public static function fire_post_commit_status_hooks( mixed ...$args ): void {}

		/** Core composite CAS 的替身：status＋payment_detail（＋total、純量前像）同時相符才寫。 */
		public static function transition_with_detail(
			int $id,
			string $expected_status,
			string $status,
			?string $expected_detail,
			string $next_detail,
			array $extra_columns = [],
			?string $expected_total = null,
			array $expected_column_values = []
		): string {
			$set = [ 'status' => $status, 'payment_detail' => $next_detail ];
			foreach ( $extra_columns as $column => $value ) {
				if ( in_array( $column, [ 'status', 'payment_detail', 'updated_at', 'id' ], true ) ) {
					continue;
				}
				$set[ $column ] = is_scalar( $value ) ? (string) $value : '';
			}
			foreach ( \D10::$update_hooks as $hook ) {
				$effect = $hook( $id, $set, 'transition_with_detail' );
				if ( 'fail' === $effect ) {
					return self::TRANSITION_ERROR;
				}
				if ( 'lost' === $effect ) {
					return self::TRANSITION_LOST;
				}
			}
			$row = \D10::$rows[ $id ] ?? null;
			if ( null === $row || $row['status'] !== $expected_status || $row['payment_detail'] !== $expected_detail ) {
				return self::TRANSITION_LOST;
			}
			if ( null !== $expected_total && abs( (float) $row['total'] - (float) $expected_total ) > 0.000001 ) {
				return self::TRANSITION_LOST;
			}
			foreach ( $expected_column_values as $column => $value ) {
				$actual = $row[ $column ] ?? null;
				if ( null === $value ? null !== $actual : ( null === $actual || (string) $actual !== (string) $value ) ) {
					return self::TRANSITION_LOST;
				}
			}
			foreach ( $set as $column => $value ) {
				\D10::$rows[ $id ][ $column ] = $value;
			}
			\D10::$transitions[] = [ 'id' => $id, 'from' => $expected_status, 'to' => $status ];
			// 真 Core：CAS 贏了就 forget，之後的讀取拿新值（S17）。
			self::forget( $id );
			return self::TRANSITION_WON;
		}
	}
}

namespace YangSheep\Ecommerce\Utils {
	class YSLogger {
		public static function error( mixed ...$args ): void { self::record( 'error', $args ); }
		public static function warning( mixed ...$args ): void { self::record( 'warning', $args ); }
		public static function info( mixed ...$args ): void { self::record( 'info', $args ); }
		public static function debug( mixed ...$args ): void { self::record( 'debug', $args ); }
		private static function record( string $level, array $args ): void {
			\D10::$logs[] = [ 'level' => $level, 'channel' => (string) ( $args[0] ?? '' ), 'message' => (string) ( $args[1] ?? '' ), 'context' => $args[2] ?? [] ];
		}
	}
	// $GLOBALS['d10_no_price_helper'] 為 true 時不定義（模擬讀不到進位設定的舊 Core，見 d10r5_rounding_fallback_behavior）。
	if ( empty( $GLOBALS['d10_no_price_helper'] ) ) {
		class YSPriceHelper {
			/**
			 * 照真 Core 的簽名與行為（src/Utils/YSPriceHelper.php：round( float ): int）：依設定 price_rounding
			 * 取整，floor（預設）／ceil／round。舊替身回兩位小數的浮點數，讓結帳頁小數判斷在替身下假綠。
			 */
			public static function round( float $value ): int {
				return match ( self::get_rounding_mode() ) {
					'ceil'  => (int) ceil( $value ),
					'round' => (int) round( $value ),
					default => (int) floor( $value ),
				};
			}
			/** 照真 Core get_rounding_mode()：讀 price_rounding，沒設或不是三種之一時回 floor。 */
			public static function get_rounding_mode(): string {
				$mode = \D10::$settings['price_rounding'] ?? 'floor';
				return in_array( $mode, [ 'floor', 'ceil', 'round' ], true ) ? $mode : 'floor';
			}
			public static function format( mixed $value, string $currency = 'TWD' ): string { return 'NT$' . number_format( (float) $value, 0, '.', ',' ); }
			/** 照真 Core（3.0.4 起）currency_decimals()：新台幣等零位小數幣別回 0（Core 3.0.4 的取整收款核對會問）。 */
			public static function currency_decimals( string $currency ): int {
				return in_array( strtoupper( trim( $currency ) ) ?: 'TWD', [ 'TWD', 'JPY', 'KRW', 'VND' ], true ) ? 0 : 2;
			}
		}
	}
	class YSCrypto {
		public static function decrypt_from_storage( string $value ): string { return ''; }
	}
}

namespace YangSheep\Ecommerce {
	class YSEcommerce {
		private static ?self $instance = null;
		public static function get_instance(): self { return self::$instance ??= new self(); }
		public function get_setting( string $key, mixed $default = '' ): mixed { return \D10::$settings[ $key ] ?? $default; }
	}
}

namespace YangSheep\Ecommerce\Security {
	class YSWebhookGuard {
		public static function verify_ip( string $context ): bool {
			\D10::$ip_checks[] = $context;
			return \D10::$ip_allowed;
		}
	}
	class YSRateLimiter {
		/** 照 Core check()：同鍵次數已達上限回 false（不再加），否則加一回 true；每次呼叫都記下來。 */
		public static function check( mixed ...$args ): bool {
			$key    = (string) ( $args[0] ?? '' );
			$max    = (int) ( $args[1] ?? 30 );
			$window = (int) ( $args[2] ?? 60 );
			\D10::$rate_calls[] = [ 'key' => $key, 'max' => $max, 'window' => $window ];
			$count = \D10::$rate_counts[ $key ] ?? 0;
			if ( $count >= $max ) {
				return false;
			}
			\D10::$rate_counts[ $key ] = $count + 1;
			return true;
		}
		public static function get_client_ip(): string { return '192.0.2.10'; }
	}
}

namespace YangSheep\Ecommerce\Admin {
	class YSOrderAdmin {
		public static function log_order_event( int $order_id, string $action, array $data = [] ): void {
			\D10::$events[] = [ 'order_id' => $order_id, 'action' => $action, 'key' => '', 'data' => $data ];
		}
		public static function log_order_event_once( int $order_id, string $action, string $idempotency_key, array $data = [] ): bool {
			if ( $order_id <= 0 || '' === $action || strlen( $action ) > 50 || '' === $idempotency_key || strlen( $idempotency_key ) > 191 ) {
				return false;
			}
			$key = $order_id . '|' . $action . '|' . $idempotency_key;
			// 合併整合：與 Core 契約一致——回傳「這筆事件已在帳上」（新寫入或先前已寫入），已存在不重插、回 true。
			if ( isset( \D10::$event_keys[ $key ] ) ) {
				return true;
			}
			\D10::$event_keys[ $key ] = true;
			\D10::$events[] = [ 'order_id' => $order_id, 'action' => $action, 'key' => $idempotency_key, 'data' => $data ];
			return true;
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	/** 付款後效果不在本測具範圍：收據編號回空字串，Core 據此不規劃、不執行外部效果。 */
	class YSPaymentEffects {
		public const KEY                  = '_ys_payment_effects';
		public const PAID_EFFECTS         = [ 'order_event', 'downloads' ];
		public const PAYUNI_CARD_RECOVERY = 'payuni_card_recovery';
		public const STATE_PENDING        = 'pending';
		public static function plan_in_detail( array $data, mixed ...$args ): array { return $data; }
		public static function receipt_id( mixed ...$args ): string { return ''; }
		public static function receipt( mixed ...$args ): array { return []; }
		public static function outstanding( mixed ...$args ): array { return []; }
		public static function run( mixed ...$args ): array { return [ 'failed' => 0 ]; }
	}

	// $GLOBALS['d10_core_settlement_policy'] 為 true 時不定義替身，用 Core 原始碼（測具自己備妥店家信替身，見 v1111_unpaid_redirect_reopen_behavior）。
	if ( empty( $GLOBALS['d10_core_settlement_policy'] ) ) {
		class YSPaymentSettlementPolicy {
			public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded' ];
			public static function notify_paid_after_close( int $order_id, string $source, string $transaction, array $facts = [] ): bool {
				if ( $order_id <= 0 || '' === trim( $transaction ) ) {
					return false;
				}
				$key = $order_id . '|' . hash( 'sha256', $source . '|' . $transaction );
				if ( isset( \D10::$notice_keys[ $key ] ) ) {
					return false;
				}
				\D10::$notice_keys[ $key ] = true;
				\D10::$notices[] = [ 'order_id' => $order_id, 'source' => $source, 'transaction' => $transaction, 'facts' => $facts ];
				return true;
			}
			public static function notify_unpaid_after_processing( mixed ...$args ): bool { return false; }
			/**
			 * YS CART 3.0.4 起：已結束的訂單收到驗證過的付款會恢復成已付款，恢復標記跟狀態同一句寫入。
			 * 替身照核心的鍵寫標記（原狀態、時間）；訂單備註與現金事實不在本測具範圍。
			 */
			public static function with_paid_after_close_restore( array $detail, string $from_status, array $facts, int $now ): array {
				$trade = is_string( $facts['trade_no'] ?? null ) ? trim( $facts['trade_no'] ) : '';
				if ( '' === $trade || ! in_array( $from_status, self::CLOSED_UNPAID_STATUSES, true ) ) {
					return $detail;
				}
				$detail['_ys_payment_settlement']['paid_after_close_restored'][ hash( 'sha256', 'payment|' . $trade ) ] ??= [ 'from' => $from_status, 'at' => $now ];
				return $detail;
			}
			/** 恢復後的店家信：只記有請它寄；當場算寄出，所以從不回報有待補寄的信。 */
			public static function notify_paid_restored( int $order_id ): bool {
				\D10::$restored[] = $order_id;
				return true;
			}
			public static function has_pending_restore_notice( mixed $detail ): bool { return false; }
		}
	}
}

namespace YangSheep\YSCartJkopay\Gateway\Jkopay {
	/** 設定頁註冊不在本測具範圍（Plugin::init() 會呼叫）。 */
	class YSJkopaySettings {
		public static function register(): void {}
	}
}

namespace YangSheep\Ecommerce\Services\Subscription {
	/*
	 * 續約結算路徑的假 Core。
	 *
	 * Core 3.0.2.1 的 YSPaymentLifecycleService::transition_to() 先 forget、再 YSOrder::find() 讀一次分流用的列；
	 * 這張列是續訂單、而且帶結算契約時，轉進 settle_owned_renewal_payment()。那條路的
	 * YSSubscriptionSettlementTransaction::prepare() 直接下 SQL 讀快照（不 forget、不經 find()），再用快照跑付款嘗試守衛，
	 * 不符就回 stale。所以分流時 find() 留在請求內快取的列，Core 回 stale 時還在。
	 *
	 * 這裡只照真 Core 重現 lifecycle 在 stale 之前會用到的部分，讓 Core 自己的 settle_owned_renewal_payment() 原碼跑起來：
	 *   - YSSubscriptionSettlementSchedule 用 Core 原始碼（結算鍵、已付款狀態清單、legacy_payment_detail()，3.0.6 起入帳還會問
	 *     settlement_payment_identity()），由下面的自動載入器載入。
	 *   - YSSubscriptionSettlementTransaction::prepare()：直接 SQL 讀整列（不 forget、不碰快取），回 Core 的形狀。
	 *     真 Core 另外驗連線閒置與資料表對照，這裡不模擬；保管（db／fence）路徑不在本夾具範圍，回 null。
	 *   - accept_paid() 之後的擁有者交易不在本夾具範圍，呼叫就丟例外（測格只走到 stale）。
	 *
	 * 只有續訂單（帳期欄位或明細 type）會走到；其他測格的訂單都不是續訂單，行為不變。Core 2.69.9 沒有這條路，不會呼叫。
	 */
	if ( ! class_exists( YSSubscriptionSettlementTransaction::class, false ) ) {
		final class YSSubscriptionSettlementTransaction {
			/** @return array{db:object,idle:array,tables:array,order:array<string,mixed>,external_fence:null}|null */
			public static function prepare( int $order_id, array $custody ): ?array {
				global $wpdb;
				\D10::$prepare_calls[] = $order_id;
				if ( null !== ( $custody['db'] ?? null ) || null !== ( $custody['fence'] ?? null ) ) {
					return null;
				}
				foreach ( \D10::$prepare_hooks as $hook ) {
					$hook( $order_id );
				}
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . \D10::TABLE . ' WHERE id = %d', $order_id ) );
				if ( '' !== (string) $wpdb->last_error || ! is_object( $row ) ) {
					return null;
				}
				return [ 'db' => $wpdb, 'idle' => [], 'tables' => [], 'order' => (array) $row, 'external_fence' => null ];
			}
			public static function accept_paid( mixed ...$args ): array {
				throw new \RuntimeException( 'D10 fixture: renewal accept_paid is not modeled' );
			}
			public static function complete_paid( mixed ...$args ): array {
				throw new \RuntimeException( 'D10 fixture: renewal complete_paid is not modeled' );
			}
			public static function blocked_receipt( mixed ...$args ): array {
				throw new \RuntimeException( 'D10 fixture: renewal blocked_receipt is not modeled' );
			}
			public static function notice_blocked_once( mixed ...$args ): bool {
				throw new \RuntimeException( 'D10 fixture: renewal notice_blocked_once is not modeled' );
			}
		}
	}
}

namespace YangSheep\Ecommerce\Services\Payment {
	/** Core 付款服務的 error_log 收進夾具紀錄（不寫 stderr）。 */
	function error_log( string $message, int $type = 0, ?string $destination = null, ?string $headers = null ): bool {
		\D10::$logs[] = [ 'level' => 'core', 'channel' => 'error_log', 'message' => $message, 'context' => [] ];
		return true;
	}
}

namespace {
	global $wpdb;
	$wpdb = new D10Wpdb();
	D10::$core_root   = rtrim( (string) ( $GLOBALS['d10_core_root'] ?? '' ), '/\\' );
	D10::$plugin_root = rtrim( (string) ( $GLOBALS['d10_plugin_root'] ?? '' ), '/\\' );
	D10::reset();

	// 以指定核心樹載入核心依賴，原有舊格式測具仍在沒有新編號 API 的環境跑。
	spl_autoload_register( static function ( string $class ): void {
		$prefix = 'YangSheep\\Ecommerce\\';
		if ( ! str_starts_with( $class, $prefix ) || $prefix . 'Services\\Payment\\YSPaymentMerchantTradeNo' === $class ) {
			return;
		}
		if ( ( $prefix . 'Core\\Provider\\YSProviderLifecycleState' === $class && empty( $GLOBALS['d10_real_lifecycle'] ) )
			|| ( $prefix . 'Utils\\YSPriceHelper' === $class && ! empty( $GLOBALS['d10_no_price_helper'] ) ) ) {
			return;
		}
		// 恢復已結束的訂單時重扣庫存（YS CART 3.0.6 起）要真的資料庫交易，不在夾具範圍；載不到時核心走一般的狀態寫入。
		if ( $prefix . 'Services\\Payment\\YSPaidAfterCloseRestock' === $class && empty( $GLOBALS['d10_core_settlement_policy'] ) ) {
			return;
		}
		$path = D10::$core_root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require_once $path;
		}
	} );

	// Core 版本常數（外掛的最低 Core 條件讀它）：預設照 Core 匯出的 ys-cart.php；
	// 測具可用 $GLOBALS['d10_core_version'] 模擬舊 Core（常數一個行程只能定義一次）；設成 false＝模擬沒有版本常數。
	if ( ! defined( 'YS_ECOMMERCE_VERSION' ) && false !== ( $GLOBALS['d10_core_version'] ?? null ) ) {
		$d10_version = is_string( $GLOBALS['d10_core_version'] ?? null ) ? $GLOBALS['d10_core_version'] : '';
		if ( '' === $d10_version && is_file( D10::$core_root . '/ys-cart.php' ) ) {
			$d10_main = (string) file_get_contents( D10::$core_root . '/ys-cart.php' );
			if ( 1 === preg_match( "/define\\(\\s*'YS_ECOMMERCE_VERSION',\\s*'([^']+)'\\s*\\)/", $d10_main, $d10_match ) ) {
				$d10_version = $d10_match[1];
			}
		}
		if ( '' !== $d10_version ) {
			define( 'YS_ECOMMERCE_VERSION', $d10_version );
		}
	}

	foreach ( [
		'Enums/YSPaymentType.php',
		'Enums/YSOrderStatus.php',
		'DTOs/YSPaymentDetailDTO.php',
		'Services/Payment/YSPaymentDetailResult.php',
		'Services/Payment/YSPaymentDetailStore.php',
		'Services/Payment/YSPaymentAttempt.php',
		'Services/Payment/YSPaymentDispatch.php',
		'Services/Payment/YSPaymentLifecycleService.php',
		'Services/Payment/YSPaidEffectsShutdownBatch.php',
		'Services/Payment/YSPaymentReconcileResult.php',
		'Services/Payment/YSPaymentReconcilerInterface.php',
		'Gateways/YSGatewayInterface.php',
	] as $d10_rel ) {
		require_once D10::$core_root . '/src/' . $d10_rel;
	}
	// 退款管道（3.0.2 起才有；載入零相依）：真 Core 由自動載入器載入，外掛退款上限的已退基準用它的 provider_baseline()。
	// 夾具沒有自動載入器，有這個檔就照真 Core 載入，舊 Core 沒有就不載。
	if ( is_file( D10::$core_root . '/src/Services/Payment/YSRefundChannel.php' ) ) {
		require_once D10::$core_root . '/src/Services/Payment/YSRefundChannel.php';
	}
	foreach ( [
		'src/Gateway/Jkopay/YSJkopayCoreRequirement.php',
		'src/Gateway/Jkopay/YSJkopayPaymentAttempt.php',
		// 官方狀態碼解析、成功觀測帳、重複付款（夾具沒有自動載入器，逐一載入）。
		'src/Gateway/Jkopay/YSJkopayStatus.php',
		'src/Gateway/Jkopay/YSJkopayPaymentObservation.php',
		'src/Gateway/Jkopay/YSJkopayDuplicatePayment.php',
		'src/Gateway/Jkopay/YSJkopayLatePaid.php',
		'src/Gateway/Jkopay/YSJkopayWebhookHandler.php',
		'src/Gateway/Jkopay/YSJkopayClient.php',
		'src/Gateway/Jkopay/YSJkopayGateway.php',
		'src/Gateway/Jkopay/YSJkopayPaymentReconciler.php',
		'src/Api/YSJkopayCallbackController.php',
		// init() 掛回跳網域 filter 時，這裡的 add_filter 替身要求 callable，類別要先在（舊樹沒有這個檔就跳過）。
		'src/Analytics/YSJkopayOrderSourceReturnHosts.php',
		'src/Plugin.php',
	] as $d10_rel ) {
		if ( is_file( D10::$plugin_root . '/' . $d10_rel ) ) {
			require_once D10::$plugin_root . '/' . $d10_rel;
		}
	}

	/** 與外掛無關、由測具獨立算出的新格式號碼（YSJ{訂單 ID}A{sha256 前 16 碼大寫}）。 */
	function d10_number( int $order_id, string $operation_key ): string {
		return 'YSJ' . $order_id . 'A' . strtoupper( substr( hash( 'sha256', 'ys_jkopay_platform_order_id|' . $operation_key ), 0, 16 ) );
	}

	/**
	 * Core 重付時交給 YSPaymentAttempt::retire() 的鍵（照 YSCheckoutHandler::repay_attempt_identity_keys() 的規則重現）。
	 *
	 * @return list<string>
	 */
	function d10_history_keys( string $previous_gateway, string $next_gateway, int $order_id ): array {
		$contributed = apply_filters( 'ys_ec_repay_attempt_history_keys', [], $previous_gateway, $next_gateway, $order_id );
		$contributed = is_array( $contributed ) && array_is_list( $contributed ) ? $contributed : [];
		$blocked     = [ 'card_id', 'pay_no', 'bank_type', 'expire_date', 'atm_bank_type', 'sdk_token', 'mode', 'message', 'bank_name', 'bank_code', 'account_no', 'account_name',
			\YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt::KEY, \YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt::HISTORY_KEY, \YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch::KEY ];
		$keys = [];
		foreach ( array_merge( [ 'trade_no', 'mer_trade_no', 'gateway_trade_no', 'payuni_requested_amount' ], array_slice( $contributed, 0, 64 ) ) as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) || str_starts_with( $key, '_ys_' ) || in_array( $key, $blocked, true ) ) {
				continue;
			}
			$keys[ $key ] = true;
		}
		return array_keys( $keys );
	}

	/**
	 * 照 Core begin_payment_dispatch() 非保管分支重現：一條 status＋payment_detail composite CAS 開新嘗試並保留派送。
	 * $force＝true 只用來模擬「另一個請求已經換了嘗試」的併發，略過派送互鎖。
	 *
	 * @return array{ok:bool,token:string,operation_key:string,attempt:array,reason:string}
	 */
	function d10_begin( int $order_id, string $gateway, array $clear_keys, ?string $expected_status, ?string $target_status, array $extra_columns, bool $force = false ): array {
		$dispatch_ns = \YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch::class;
		$attempt_ns  = \YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt::class;
		// 真 Core begin_payment_dispatch() 讀前像前先 forget（YSCheckoutHandler.php:3866-3867）。
		\YangSheep\Ecommerce\Models\YSOrder::forget( $order_id );
		$fresh   = \YangSheep\Ecommerce\Models\YSOrder::find( $order_id );
		$raw     = $fresh->payment_detail ?? null;
		$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : [];
		$current = (string) ( $fresh->status ?? '' );
		if ( null !== $expected_status && $current !== $expected_status ) {
			return [ 'ok' => false, 'token' => '', 'operation_key' => '', 'attempt' => [], 'reason' => 'status_changed' ];
		}
		if ( ! $force && $dispatch_ns::UNPAID_TERMINAL_ALLOWED !== $dispatch_ns::classify_unpaid_terminal_interlock( $decoded, $order_id ) ) {
			return [ 'ok' => false, 'token' => '', 'operation_key' => '', 'attempt' => [], 'reason' => 'dispatch_' . $dispatch_ns::state( $decoded ) ];
		}
		$provider = 'jkopay';
		foreach ( [ 'shopline', 'ecpay', 'payuni', 'newebpay', 'jkopay', 'linepay' ] as $candidate ) {
			if ( str_starts_with( $gateway, 'ys_ec_' . $candidate ) ) {
				$provider = $candidate;
				break;
			}
		}
		$next = $attempt_ns::begin( $decoded, $provider, $gateway, $clear_keys );
		foreach ( [ 'card_id', 'pay_no', 'bank_type', 'expire_date', 'atm_bank_type', 'sdk_token', 'mode', 'message', 'bank_name', 'bank_code', 'account_no', 'account_name' ] as $purge ) {
			unset( $next[ $purge ] );
		}
		$attempt  = $attempt_ns::current( $next );
		$dispatch = $dispatch_ns::make( $order_id, $attempt, $gateway );
		$next[ $dispatch_ns::KEY ] = $dispatch['record'];
		$outcome = \YangSheep\Ecommerce\Models\YSOrder::transition_with_detail(
			$order_id,
			$current,
			null !== $target_status ? $target_status : $current,
			is_string( $raw ) ? $raw : null,
			(string) json_encode( $next ),
			$extra_columns
		);
		return [ 'ok' => 'won' === $outcome, 'token' => $dispatch['token'], 'operation_key' => $dispatch['operation_key'], 'attempt' => $attempt, 'reason' => $outcome ];
	}

	/** 首購：建單時付款方式已是街口、gateway_id 欄還空著；開第一次嘗試（不寫閘道欄）。 */
	function d10_checkout( int $order_id ): array {
		return d10_begin( $order_id, D10::GATEWAY_ID, [], 'pending', null, [] );
	}

	/** 顧客重付：Core 歸檔上一輪嘗試鍵（含外掛貢獻的鍵）、換新嘗試、同句寫入付款方式與閘道欄。 */
	function d10_repay( int $order_id, string $gateway = D10::GATEWAY_ID, bool $force = false ): array {
		$row      = D10::$rows[ $order_id ];
		$previous = (string) ( $row['gateway_id'] ?? '' );
		if ( '' === $previous ) {
			$previous = (string) ( $row['payment_method'] ?? '' );
		}
		return d10_begin(
			$order_id,
			$gateway,
			d10_history_keys( $previous, $gateway, $order_id ),
			$row['status'],
			'pending',
			[ 'payment_method' => $gateway, 'gateway_id' => $gateway, 'gateway_trade_no' => '' ],
			$force
		);
	}

	/** 模擬 Core 逾時收尾：派送記成失敗終態、訂單轉逾時，之後才能重付。 */
	function d10_expire( int $order_id, string $status = 'timeout' ): void {
		D10::set_detail( $order_id, \YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch::settle_in_detail( D10::detail( $order_id ), 'failed' ) );
		D10::$rows[ $order_id ]['status'] = $status;
	}

	/** 這棵核心收到驗證過的付款時，會不會把已結束的訂單恢復成已付款（YS CART 3.0.4 起會，更早的留在原狀態）。 */
	function d10_core_restores_closed(): bool {
		return defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( (string) YS_ECOMMERCE_VERSION, '3.0.4', '>=' );
	}

	/** 已結束的訂單由這一筆付款恢復成已付款：入帳一次、恢復標記記著原狀態、店家信請寄一次；沒有遲到帳本與事件，也沒有「沒收進訂單」的通知。 */
	function d10_restored_once( int $order_id, string $from, string $trade_no ): bool {
		$marks = D10::detail( $order_id )['_ys_payment_settlement']['paid_after_close_restored'] ?? null;
		return 'processing' === D10::status( $order_id ) && 1 === D10::paid_transitions( $order_id )
			&& $trade_no === ( D10::$rows[ $order_id ]['gateway_trade_no'] ?? null )
			&& is_array( $marks ) && 1 === count( $marks ) && $from === ( $marks[ hash( 'sha256', 'payment|' . $trade_no ) ]['from'] ?? null )
			&& 1 === count( array_keys( D10::$restored, $order_id, true ) )
			&& [] === D10::ledger( $order_id ) && 0 === D10::events_for( $order_id, 'jkopay_late_payment' )
			&& [] === array_filter( D10::$notices, static fn( array $n ): bool => $trade_no === $n['transaction'] );
	}

	/**
	 * 在 Core 派送 context 內呼叫閘道，之後照 Core run_dispatch() 的成功／失敗收尾（成功標 submitted；
	 * 沒送出就 finish failed；送出且明確拒絕 finish failed；其餘 indeterminate）。
	 *
	 * @return array{result:array,state:string}
	 */
	function d10_pay( int $order_id, array $dispatch, bool $with_context = true ): array {
		$dispatch_ns = \YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch::class;
		$gateway     = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway();
		$result      = $with_context
			? $dispatch_ns::with_context( $dispatch['token'], $order_id, $dispatch['operation_key'], static fn(): array => $gateway->process_payment( $order_id ) )
			: $gateway->process_payment( $order_id );
		$result = is_array( $result ) ? $result : [];
		if ( $with_context ) {
			$state = $dispatch_ns::state( D10::detail( $order_id ) );
			if ( ! empty( $result['success'] ) ) {
				$dispatch_ns::mark_submitted( $order_id, $dispatch['token'] );
			} elseif ( $dispatch_ns::STATE_RESERVED === $state ) {
				$dispatch_ns::finish( $order_id, $dispatch['token'], 'failed' );
			} elseif ( $dispatch_ns::STATE_SUBMITTED === $state ) {
				if ( array_key_exists( 'indeterminate', $result ) && false === $result['indeterminate'] ) {
					$dispatch_ns::finish( $order_id, $dispatch['token'], 'failed' );
				} else {
					$dispatch_ns::mark_indeterminate( $order_id, $dispatch['token'], (string) ( $result['message'] ?? '' ) );
				}
			}
		}
		return [ 'result' => $result, 'state' => $dispatch_ns::state( D10::detail( $order_id ) ) ];
	}

	/**
	 * 模擬另一個 PHP 請求（S17）：真站上每個請求有自己的 YSOrder 快取。$fn 執行期間換上空的快取，
	 * 結束後換回本請求原本的快取（另一個請求讀到、寫入時 forget 的都不影響本請求快取裡的舊列）。
	 */
	function d10_other_request( callable $fn ): mixed {
		$rows  = D10::$row_cache;
		$nulls = D10::$null_cached;
		D10::$row_cache   = [];
		D10::$null_cached = [];
		try {
			return $fn();
		} finally {
			D10::$row_cache   = $rows;
			D10::$null_cached = $nulls;
		}
	}

	/** 街口結果通知（照官方 result_url 形狀：{ "transaction": {...} }），以夾具密鑰簽 digest。 */
	function d10_callback( array $transaction, ?string $raw_body = null ): WP_REST_Response {
		$body = $raw_body ?? (string) json_encode( [ 'transaction' => $transaction ] );
		$request = new WP_REST_Request( $body, [ 'digest' => hash_hmac( 'sha256', $body, D10::SECRET ) ] );
		return \YangSheep\YSCartJkopay\Api\YSJkopayCallbackController::handle_callback( $request );
	}

	function d10_tx( string $number, mixed $status, string $trade_no, mixed $final_price = '500', array $extra = [] ): array {
		$tx = [ 'platform_order_id' => $number, 'status' => $status, 'tradeNo' => $trade_no, 'trans_time' => '2026-12-02 12:00:00', 'currency' => 'TWD' ];
		if ( null !== $final_price ) {
			$tx['final_price'] = $final_price;
		}
		return array_merge( $tx, $extra );
	}

	/** Core 主動查詢的已付款分支（照 YSPaymentReconciliationService：選對帳器 → 查詢 → 用查詢前像守衛 mark_paid）。 */
	function d10_reconcile( int $order_id ): array {
		// 真 Core 對帳服務讀單前先 forget（YSPaymentReconciliationService.php:401-402）。
		\YangSheep\Ecommerce\Models\YSOrder::forget( $order_id );
		$order  = \YangSheep\Ecommerce\Models\YSOrder::find( $order_id );
		$detail = json_decode( (string) ( $order->payment_detail ?? '{}' ), true );
		$detail = is_array( $detail ) ? $detail : [];
		$scalars = [];
		foreach ( [ 'gateway_id', 'payment_method', 'gateway_trade_no' ] as $column ) {
			$scalars[ $column ] = null === $order->{$column} ? null : (string) $order->{$column};
		}
		$guard = static function ( array $fresh, ?object $row = null ) use ( $detail, $scalars ): bool {
			if ( $fresh !== $detail || ! is_object( $row ) ) {
				return false;
			}
			foreach ( $scalars as $column => $expected ) {
				$actual = $row->{$column} ?? null;
				if ( null === $expected ? null !== $actual : ( null === $actual || (string) $actual !== $expected ) ) {
					return false;
				}
			}
			return true;
		};
		$reconciler = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler();
		if ( ! $reconciler->supports( $order ) ) {
			return [ 'action' => 'not_supported', 'response' => null ];
		}
		$result   = $reconciler->reconcile( $order );
		$response = null;
		if ( 'paid' === $result->get_action() && null !== $result->get_detail() ) {
			$response = \YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::mark_paid( $order_id, $result->get_detail(), 'cron_payment_reconcile', $guard );
		}
		return [ 'action' => $result->get_action(), 'response' => $response ];
	}

	function d10_inquiry( array $transactions ): void {
		D10::$inquiry_body = [ 'result' => '000', 'message' => null, 'result_object' => [ 'transactions' => $transactions ] ];
	}

	/** 舊版（升級前）在途單的明細形狀：Core 嘗試＋已送出派送、號碼＝商城單號、閘道欄已寫。 */
	function d10_seed_legacy_inflight( int $order_id ): void {
		D10::seed( $order_id, [ 'gateway_id' => D10::GATEWAY_ID ] );
		$dispatch = d10_checkout( $order_id );
		\YangSheep\Ecommerce\Services\Payment\YSPaymentDispatch::mark_submitted( $order_id, $dispatch['token'] );
		$detail = D10::detail( $order_id );
		$number = substr( (string) D10::$rows[ $order_id ]['order_number'], 0, 32 );
		$detail['_ys_jkopay_trade_no']          = '';
		$detail['_ys_jkopay_last_status']       = 'P';
		$detail['ys_jkopay_platform_order_id']  = $number;
		$detail['ys_jkopay_payment_url']        = 'https://jko.fixture.invalid/pay/' . $number;
		$detail['ys_jkopay_qrcode_url']         = 'https://jko.fixture.invalid/qr/' . $number . '.png';
		$detail['ys_jkopay_payment_type']       = 'onetime';
		$detail['ys_jkopay_test_mode']          = '1';
		D10::set_detail( $order_id, $detail );
		D10::$rows[ $order_id ]['gateway_trade_no'] = '';
	}
}
