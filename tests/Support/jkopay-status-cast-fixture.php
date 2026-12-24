<?php
/** Offline behavior fixture. Real client HMAC and each pinned Core lifecycle/detail CAS. */
declare( strict_types = 1 );

namespace {
    define( 'ABSPATH', __DIR__ . '/' );
    define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
    $options = getopt( '', [ 'plugin-root:', 'core-root:', 'mailer:' ] );
    $GLOBALS['cast_plugin_root'] = (string) ( $options['plugin-root'] ?? ( defined( 'YS_JKO_CAST_PLUGIN_ROOT' ) ? constant( 'YS_JKO_CAST_PLUGIN_ROOT' ) : '' ) );
    $GLOBALS['cast_core_root'] = (string) ( $options['core-root'] ?? '' );
    // --mailer=2617：Core 2.61.7～2.69.8 的信件管理器形狀（沒有付款收尾店家信方法與範本）；不帶＝現行 Core 形狀。
    $GLOBALS['cast_mailer_shape'] = (string) ( $options['mailer'] ?? '' );
    if ( ! in_array( $GLOBALS['cast_mailer_shape'], [ '', '2617' ], true ) ) { fwrite( STDERR, 'HARNESS unknown --mailer' . PHP_EOL ); exit( 2 ); }
    final class CastFixture {
        public static array $row = [];
        public static array $logs = [];
        public static array $actions = [];
        public static array $queries = [];
        public static int $paid_transitions = 0;
        public static int $transition_attempts = 0;
        public static int $transition_errors = 0;
        public static int $http_calls = 0;
        public static int $effect_calls = 0;
        public static string $now = '2026-12-06 03:30:00';
        public static ?\Closure $entry_seam = null;
        public static ?\Closure $inquiry_seam = null;
        public static ?\Closure $before_core_find = null;
        public static array $entry_object = [];
        public static array $inquiry_object = [];
        public static array $results = [];
        public static int $lookups = 0;
        public static bool $unconfigured = false;
        /** 外掛自己寫的訂單事件（action 以 jkopay_ 開頭），與 Core 已付款副作用分開計。 */
        public static array $events = [];
        public static bool $event_fail = false;
        /** Core 中央信件替身：寄出的店家信、可用範本、寄送失敗注入。 */
        public static array $mails = [];
        public static array $templates = [ 'admin_payment_received_after_close' ];
        public static bool $mail_throw = false;
        /** 寄信回 false 注入；寄信嘗試次數（Core 店家信與 wp_mail 都算，失敗也算）。 */
        public static bool $mail_false = false;
        public static int $mail_attempts = 0;
        /** YS CART 店家信箱設定（null＝沒設定，取預設值）與站台選項（get_option）。 */
        public static ?string $store_email = null;
        public static array $options = [];
        /** 接下來幾次 YSOrder::find 丟例外（模擬讀回失敗）。 */
        public static int $find_throws = 0;
        /** 合併整合：接下來幾次 Core 狀態轉換丟例外（模擬入帳途中丟例外）。 */
        public static int $transition_throws = 0;
        /** @var list<int> 核心恢復已結束的訂單之後，請結算政策寄店家信的訂單（依序）。 */
        public static array $restored = [];
        /** 這棵核心收到驗證過的付款時，會不會把已結束的訂單恢復成已付款（YS CART 3.0.4 起會，更早的留在原狀態）。cast_require_plugin() 之後才能問。 */
        public static function core_restores_closed(): bool { return defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( (string) YS_ECOMMERCE_VERSION, '3.0.4', '>=' ); }
        /** 已結束的訂單由這一筆付款恢復成已付款：入帳一次、Core 收據一筆、恢復標記記著原狀態、店家信請寄一次；沒有遲到帳本與事件。 */
        public static function restored_once( string $from, string $trade = 'T-7' ): bool {
            $detail = self::detail(); $marks = $detail['_ys_payment_settlement']['paid_after_close_restored'] ?? null;
            return 'processing' === self::$row['status'] && 1 === self::$paid_transitions && 1 === self::$effect_calls && 1 === count( $detail['_ys_payment_effects'] ?? [] )
                && $trade === self::$row['gateway_trade_no'] && is_array( $marks ) && 1 === count( $marks ) && $from === ( $marks[ hash( 'sha256', 'payment|' . $trade ) ]['from'] ?? null )
                && [ 7 ] === self::$restored && [] === ( $detail['_ys_jkopay_late_settlements'] ?? [] ) && [] === self::$events;
        }
        /**
         * 合併整合：回呼預設帶的街口號碼。reset() 是升級前送出的在途單（號碼＝商城單號 YS7T1，付款明細根層記著它），
         * 付款嘗試綁定那條線把它判成舊格式目前嘗試；create() 綁新號成功後改成新號（YSJ7A…）。
         */
        public static string $number = 'YS7T1';
        /** 合併整合：升級前在途單的付款嘗試（nonce 是 32 碼十六進位，與 Core 產生的形狀相同）。 */
        public const LEGACY_NONCE = '0123456789abcdef0123456789abcdef';
        public static function detail(): array { global $wpdb; return json_decode( (string) $wpdb->value, true ) ?: []; }
        /**
         * 合併整合：照 Core 結帳派送建單——開新付款嘗試、保留派送、在派送 context 內呼叫 process_payment，
         * 之後照 Core 收尾把派送標成 submitted（成功時）。號碼由外掛在送出 Entry 前綁定；成功後回呼改帶新號。
         * Core 沒有派送 context 時直接呼叫（外掛會拒送）。
         */
        /** create() 交給外掛前一刻的付款明細原文（Core 已開新嘗試、保留派送；外掛還沒寫任何東西）。 */
        public static ?string $before_gateway = null;
        /** 外掛的最低核心版本是否達到（未達時 process_payment 不綁號、不送 Entry）。 */
        public static function core_ready(): bool {
            return class_exists( 'YangSheep\\YSCartJkopay\\Gateway\\Jkopay\\YSJkopayCoreRequirement' ) && \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayCoreRequirement::is_met();
        }
        /** $new_attempt＝false：沿用目前的付款嘗試再派送一次（同一嘗試同號）。 */
        public static function create( object $gateway, bool $new_attempt = true ): array {
            global $wpdb;
            self::$before_gateway = $wpdb->value;
            $dispatch_ns = 'YangSheep\\Ecommerce\\Services\\Payment\\YSPaymentDispatch';
            $attempt_ns  = 'YangSheep\\Ecommerce\\Services\\Payment\\YSPaymentAttempt';
            if ( ! method_exists( $dispatch_ns, 'with_context' ) || ! method_exists( $attempt_ns, 'begin' ) || ! method_exists( $dispatch_ns, 'make' ) ) { return $gateway->process_payment(7); }
            $next     = $new_attempt ? $attempt_ns::begin( self::detail(), 'jkopay', 'ys_ec_jkopay', [] ) : self::detail();
            $dispatch = $dispatch_ns::make( 7, $attempt_ns::current( $next ), 'ys_ec_jkopay' );
            $next[ $dispatch_ns::KEY ] = $dispatch['record'];
            $wpdb->value = wp_json_encode( $next );
            self::$before_gateway = $wpdb->value;
            $result = $dispatch_ns::with_context( $dispatch['token'], 7, $dispatch['operation_key'], static fn(): array => $gateway->process_payment(7) );
            $root = self::detail()['ys_jkopay_platform_order_id'] ?? null;
            if ( true === ( $result['success'] ?? null ) && is_string( $root ) && '' !== $root ) { self::$number = $root; }
            return $result;
        }
        public static function reset( array $detail = [] ): void {
            global $wpdb;
            self::$number = 'YS7T1';
            self::$row = [ 'id' => 7, 'order_number' => 'YS7T1', 'status' => 'pending', 'total' => '100', 'gateway_id' => 'ys_ec_jkopay', 'payment_method' => 'ys_ec_jkopay', 'gateway_trade_no' => '', 'subscription_id' => null, 'customer_id' => 1 ];
            self::$logs = self::$actions = self::$queries = [];
            self::$paid_transitions = self::$transition_attempts = self::$transition_errors = self::$http_calls = self::$effect_calls = self::$lookups = 0;
            self::$unconfigured = self::$event_fail = self::$mail_throw = self::$mail_false = false;
            self::$events = self::$mails = self::$restored = [];
            self::$templates = [ 'admin_payment_received_after_close' ];
            self::$mail_attempts = self::$find_throws = self::$transition_throws = 0;
            self::$store_email = null;
            self::$options = [ 'admin_email' => 'owner@synthetic.invalid', 'blogname' => '合成商店' ];
            self::$now = '2026-12-06 03:30:00';
            self::$entry_seam = self::$inquiry_seam = self::$before_core_find = null;
            // 官方 Entry API 回包形狀：result_object 只有 payment_url、qr_img、qr_timeout（沒有 tradeNo）。
            self::$entry_object = [ 'payment_url' => 'https://synthetic.invalid/pay', 'qr_img' => 'https://synthetic.invalid/qr', 'qr_timeout' => 1528447912 ];
            self::$inquiry_object = [ 'status' => 0, 'tradeNo' => 'T-7', 'final_price' => '100' ];
            $wpdb = new CastWpdb();
            // 合併整合：根層 ys_jkopay_platform_order_id＝升級前送出的號碼（商城單號），nonce 改 32 碼十六進位。
            $wpdb->value = wp_json_encode( array_merge( [ '_other_writer_ledger' => [ 'refund' => 'succeeded' ], 'ys_payment_attempt' => [ 'id' => 'T-7', 'generation' => 1, 'nonce' => self::LEGACY_NONCE, 'provider' => 'jkopay', 'gateway_id' => 'ys_ec_jkopay', 'started_at' => '2026-12-06 03:00:00' ], 'ys_jkopay_platform_order_id' => 'YS7T1' ], $detail ) );
        }
        public static function callback( mixed $status = 0, bool $include_status = true, string $amount = '100', ?string $number = null ): WP_REST_Request {
            $number ??= self::$number;
            $transaction = [ 'platform_order_id' => $number, 'tradeNo' => 'T-7', 'final_price' => $amount ];
            if ( $include_status ) { $transaction['status'] = $status; }
            $body = wp_json_encode( [ 'transaction' => $transaction, 'result' => '000' ], JSON_PRESERVE_ZERO_FRACTION );
            $client = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayClient();
            return new WP_REST_Request( $body, [ 'digest' => $client->sign_payload( $body ) ] );
        }
        public static function call( WP_REST_Request $request ): WP_REST_Response {
            return \YangSheep\YSCartJkopay\Api\YSJkopayCallbackController::handle_callback( $request );
        }
        public static function check( string $id, string $label, bool $ok, array $observed = [] ): void {
            self::$results[] = [ 'id' => $id, 'label' => $label, 'pass' => $ok, 'observed' => $observed ];
            echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $id . ' ' . $label . PHP_EOL;
        }
        public static function receipt_logs(): array {
            return array_values( array_filter( self::$logs, static fn( array $entry ): bool => 'jkopay_webhook' === ( $entry['args'][0] ?? '' ) && is_array( $entry['args'][2] ?? null ) && isset( $entry['args'][2]['order_id'] ) ) );
        }
        public static function observations( ?array $detail = null ): array {
            $book = ( $detail ?? self::detail() )['_ys_jkopay_success_observations'] ?? null;
            if ( ! is_array( $book ) || 1 !== ( $book['schema'] ?? null ) || ! is_array( $book['entries'] ?? null ) ) { return []; }
            return $book['entries'];
        }
        public static function has_observation( string $trade = 'T-7', string $source = 'callback' ): bool {
            foreach ( self::observations() as $id => $entry ) {
                $facts = $entry['facts'] ?? [];
                if ( is_string( $id ) && 64 === strlen( $id ) && 'provider_success_observed' === ( $entry['kind'] ?? null )
                    && 7 === ( $facts['order_id'] ?? null ) && self::$number === ( $facts['platform_order_id'] ?? null )
                    && $trade === ( $facts['trade_no'] ?? null ) && 0 === ( $facts['status'] ?? null ) && $source === ( $facts['source'] ?? null )
                    && ( null === ( $facts['amount'] ?? null ) || ( is_string( $facts['amount'] ) && '' !== $facts['amount'] ) )
                    && is_string( $entry['observed_at'] ?? null ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $entry['observed_at'] ) ) { return true; }
            }
            return false;
        }
        /**
         * 合併整合：Core 低於外掛最低版本（2.69.9）時的行為。外掛不支援這種 Core（結帳不列街口），但收了錢一定要有紀錄：
         * 建單在任何 HTTP 之前拒絕、不寫付款明細；付款成功通知不入帳，記遲到付款帳本＋訂單事件＋CRITICAL 一次後 ACK，
         * 重送不重記、不再告警；非成功狀態不轉訂單狀態、不改付款明細。只在最低版本未達時呼叫。
         */
        public static function below_min_contract( object $gateway ): void {
            global $wpdb;
            $call = static function ( \WP_REST_Request $request ): \WP_REST_Response {
                try { return self::call( $request ); } catch ( \Throwable $error ) { return new \WP_REST_Response( [ 'result' => 'uncaught', 'error' => get_class( $error ) . ': ' . $error->getMessage() ], 0 ); }
            };
            $criticals = static fn(): int => count( array_filter( self::$logs, static fn( array $l ): bool => 'error' === $l['level'] && 'jkopay_webhook' === ( $l['args'][0] ?? '' ) && str_starts_with( (string) ( $l['args'][1] ?? '' ), 'CRITICAL:' ) ) );
            $late = static fn(): array => array_values( array_filter( self::$events, static fn( array $e ): bool => 'jkopay_late_payment' === $e['action'] ) );
            $acked = static fn( \WP_REST_Response $r ): bool => 200 === $r->get_status() && '000' === ( $r->get_data()['result'] ?? null );

            self::reset(); $created = self::create( $gateway );
            self::check( 'BELOW-MIN-CREATE', 'below the minimum Core the gateway refuses before any HTTP and writes no payment detail', false === ( $created['success'] ?? null ) && 0 === self::$http_calls && self::$before_gateway === $wpdb->value && 'pending' === self::$row['status'], [ 'result' => $created ] );

            self::reset(); $request = self::callback(); $first = $call( $request ); $first_criticals = $criticals(); $second = $call( $request ); $events = $late(); $ledger = self::detail()['_ys_jkopay_late_settlements'] ?? null;
            self::check( 'BELOW-MIN-SUCCESS-RECORDED', 'below the minimum Core a success is never credited: late ledger + order event + one CRITICAL, ACK; the resend adds no record and no alert',
                $acked( $first ) && 'payment_held' === ( $first->get_data()['action'] ?? null ) && $acked( $second ) && 0 === self::$paid_transitions && 'pending' === self::$row['status']
                && is_array( $ledger ) && 1 === count( $ledger ) && 2 === count( $events ) && 1 === count( array_unique( array_column( $events, 'key' ) ) ) && 'T-7' === ( $events[0]['data']['trade_no'] ?? null )
                && 1 === $first_criticals && 1 === $criticals(), [ 'first' => $first->get_data(), 'second' => $second->get_data(), 'ledger' => $ledger, 'events' => $events ] );

            foreach ( [ 100, 101 ] as $code ) {
                self::reset(); $before = $wpdb->value; $response = $call( self::callback( $code ) );
                self::check( 'BELOW-MIN-NONSUCCESS', 'below the minimum Core status ' . $code . ' changes neither the order nor its payment detail and is ACKed', $acked( $response ) && 'pending' === self::$row['status'] && $before === $wpdb->value && 0 === self::$paid_transitions, [ 'data' => $response->get_data() ] );
            }
        }
    }
    final class CastWpdb {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public bool $ready = true;
        public ?string $value = '{}';
        public int $query_errors = 0;
        public int $lost_queries = 0;
        public bool $marker_error = false;
        public bool $race_observation = false;
        public bool $advance_observation_once = false;
        /** 找單（order_number）替身：可見性與讀錯注入；這句查詢本身不清 last_error。 */
        public bool $order_visible = true;
        public string $lookup_fault = '';
        public int $throw_reads = 0;
        /** 下一句 UPDATE 前執行一次（模擬並行的另一方先寫進去）；回 true 時這一句當成 CAS 落敗。 */
        public ?\Closure $race_update = null;
        /** 成功的 UPDATE 落盤後、讀回前執行（模擬別的 writer 推進）：收到落盤後的 detail，回陣列就改成它並只觸發一次，回 null 繼續等。 */
        public ?\Closure $advance_after_update = null;
        public function prepare( string $sql, mixed ...$args ): string { return json_encode( [ 'sql' => $sql, 'args' => $args ], JSON_THROW_ON_ERROR ); }
        public function get_row( string $prepared ): ?object {
            $p = json_decode( $prepared, true );
            if ( is_array( $p ) && is_string( $p['sql'] ?? null ) && str_contains( $p['sql'], 'WHERE order_number = %s' ) ) {
                ++CastFixture::$lookups;
                if ( 'error' === $this->lookup_fault ) { $this->last_error = 'synthetic lookup failure'; return null; }
                if ( 'throw' === $this->lookup_fault ) { throw new \RuntimeException( 'synthetic lookup exception' ); }
                if ( 'disconnect' === $this->lookup_fault ) { $this->ready = false; return null; }
                if ( ! $this->order_visible || ( $p['args'][0] ?? null ) !== CastFixture::$row['order_number'] ) { return null; }
                return (object) array_merge( CastFixture::$row, [ 'payment_detail' => $this->value ] );
            }
            if ( $this->throw_reads > 0 ) { --$this->throw_reads; throw new \RuntimeException( 'synthetic read exception' ); }
            $this->last_error = '';
            if ( str_contains( $prepared, 'ys_payment_detail_idle_session' ) || str_contains( $prepared, 'ys_payment_effect_external_idle */' ) ) { return (object) [ 'autocommit_mode' => '1', 'cid' => '77', 'dbname' => 'offline_fixture' ]; }
            if ( ! is_array( $p ) || ! preg_match( '/SELECT\s+(.+?)\s+FROM/is', $p['sql'], $match ) ) { throw new \RuntimeException( 'HARNESS unsupported read: ' . $prepared ); }
            $source = array_merge( CastFixture::$row, [ 'payment_detail' => $this->value ] );
            if ( '*' === trim( $match[1] ) ) { return (object) $source; }
            $row = [];
            foreach ( explode( ',', $match[1] ) as $column ) { $column = trim( $column, " `\r\n\t" ); if ( array_key_exists( $column, $source ) ) { $row[ $column ] = $source[ $column ]; } }
            return (object) $row;
        }
        public function get_var( string $sql ): mixed { return null; }
        public function get_results( string $sql ): array { return []; }
        public function query( string $prepared ): int|false {
            if ( str_contains( $prepared, 'SET TRANSACTION READ WRITE' ) ) { $this->last_error = ''; return 0; }
            $p = json_decode( $prepared, true );
            if ( ! is_array( $p ) || ! preg_match( '/^UPDATE .+? SET (.+?) WHERE (.+)$/is', $p['sql'], $match ) ) { throw new \RuntimeException( 'HARNESS unsupported write: ' . $prepared ); }
            CastFixture::$queries[] = $p;
            if ( $this->query_errors > 0 ) { --$this->query_errors; $this->last_error = 'synthetic SQL failure'; return false; }
            if ( $this->lost_queries > 0 ) { --$this->lost_queries; return 0; }
            preg_match_all( '/`?([a-z_]+)`?\s*=\s*%[sd]/', $match[1], $sets );
            $set_count = count( $sets[1] );
            $next = (string) $p['args'][ array_search( 'payment_detail', $sets[1], true ) ];
            $detail = json_decode( $next, true );
            $old = CastFixture::detail();
            if ( null !== $this->race_update ) {
                // 回 null：不是要攔的那一句，繼續等；回 true：另一方先寫進去，這一句 CAS 落敗；回 false：放行。
                $verdict = ( $this->race_update )( is_array( $detail ) ? $detail : [] );
                if ( null !== $verdict ) { $this->race_update = null; if ( true === $verdict ) { return 0; } }
            }
            if ( $this->race_observation && isset( $detail['_ys_jkopay_success_observations'] ) && ! isset( $old['_ys_jkopay_success_observations'] ) ) {
                $this->race_observation = false; $old['_race_other_writer'] = [ 'invoice' => 'committed' ]; $this->value = wp_json_encode( $old ); return 0;
            }
            if ( $this->marker_error && array_key_exists( '_ys_jkopay_last_status', $detail ) && ( $detail['_ys_jkopay_last_status'] ?? null ) !== ( $old['_ys_jkopay_last_status'] ?? null ) ) {
                $this->marker_error = false; $this->last_error = 'synthetic provider marker failure'; return false;
            }
            $where_args = array_slice( $p['args'], $set_count );
            if ( 7 !== (int) array_shift( $where_args ) ) { return 0; }
            // 3.0.x 是 BINARY status = BINARY %s，2.61.7 是 status = %s。
            if ( 1 === preg_match( '/(?<![A-Za-z_`])(?:BINARY )?status = (?:BINARY )?%s/', $match[2] ) && CastFixture::$row['status'] !== array_shift( $where_args ) ) { return 0; }
            if ( str_contains( $match[2], 'payment_detail IS NULL' ) ) { if ( null !== $this->value ) { return 0; } }
            else { if ( $this->value !== array_shift( $where_args ) ) { return 0; } }
            foreach ( $sets[1] as $i => $column ) { if ( 'payment_detail' === $column ) { $this->value = $p['args'][ $i ]; } else { CastFixture::$row[ $column ] = $p['args'][ $i ]; } }
            if ( $this->advance_observation_once && isset( $detail['_ys_jkopay_success_observations'] ) && ! isset( $old['_ys_jkopay_success_observations'] ) ) {
                $this->advance_observation_once = false; $advanced = CastFixture::detail(); $advanced['_post_cas_foreign'] = 'committed'; $this->value = wp_json_encode( $advanced );
            }
            if ( null !== $this->advance_after_update ) {
                $next = ( $this->advance_after_update )( CastFixture::detail() );
                if ( is_array( $next ) ) { $this->advance_after_update = null; $this->value = wp_json_encode( $next ); }
            }
            return 1;
        }
    }
    class WP_REST_Request {
        public function __construct( public string $body, public array $headers ) {}
        public function get_body(): string { return $this->body; }
        public function get_header( string $key ): string { return (string) ( $this->headers[ $key ] ?? '' ); }
    }
    class WP_REST_Response {
        public function __construct( private mixed $data, private int $status = 200 ) {}
        public function get_status(): int { return $this->status; }
        public function get_data(): mixed { return $this->data; }
    }
    function current_time( string $type ): string { return CastFixture::$now; }
    function wp_json_encode( mixed $data, int $flags = 0 ): string|false { return json_encode( $data, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }
    function do_action( string $hook, mixed ...$args ): void {
        CastFixture::$actions[] = [ $hook, $args ];
        if ( 'ys_ec_register_payment_reconcilers' === $hook ) { $args[0]->register( new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler() ); }
    }
    function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
    function add_action( mixed ...$args ): void {}
    function add_filter( mixed ...$args ): void {}
    function get_option( string $key, mixed $default = false ): mixed { return array_key_exists( $key, CastFixture::$options ) ? CastFixture::$options[ $key ] : $default; }
    /** wp_mail 替身：記下收件人、主旨、內文；可注入丟例外或回 false。 */
    function wp_mail( mixed $to, string $subject, string $message, mixed $headers = '', mixed $attachments = [] ): bool {
        ++CastFixture::$mail_attempts;
        if ( CastFixture::$mail_throw ) { throw new \RuntimeException( 'synthetic wp_mail failure' ); }
        if ( CastFixture::$mail_false ) { return false; }
        CastFixture::$mails[] = [ 'via' => 'wp_mail', 'to' => $to, 'subject' => $subject, 'message' => $message, 'headers' => $headers ];
        return true;
    }
    function get_transient( mixed ...$args ): mixed { return false; }
    function set_transient( mixed ...$args ): bool { return true; }
    function delete_transient( mixed ...$args ): bool { return true; }
    function wp_cache_delete( mixed ...$args ): bool { return true; }
    function home_url( string $path = '' ): string { return 'https://synthetic.invalid' . $path; }
    function rest_url( string $path = '' ): string { return 'https://synthetic.invalid/wp-json/' . $path; }
    function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
    function wp_date( string $format, int $timestamp ): string { return '2026-12-06 03:40:00'; }
    if ( ! function_exists( 'mb_substr' ) ) { function mb_substr( string $value, int $start, ?int $length = null ): string { return substr( $value, $start, $length ); } }
    function wp_remote_post( string $url, array $args ): array {
        if ( ! str_ends_with( $url, '/platform/entry' ) && ! str_ends_with( $url, '/platform/inquiry' ) ) { throw new \RuntimeException( 'HARNESS outbound HTTP forbidden' ); }
        ++CastFixture::$http_calls;
        if ( str_ends_with( $url, '/platform/entry' ) && null !== CastFixture::$entry_seam ) { $seam = CastFixture::$entry_seam; CastFixture::$entry_seam = null; $seam(); }
        if ( str_ends_with( $url, '/platform/inquiry' ) && null !== CastFixture::$inquiry_seam ) { $seam = CastFixture::$inquiry_seam; CastFixture::$inquiry_seam = null; $seam(); }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'result' => '000', 'result_object' => str_ends_with( $url, '/platform/entry' ) ? CastFixture::$entry_object : CastFixture::$inquiry_object ], JSON_PRESERVE_ZERO_FRACTION ) ];
    }
    /**
     * 合併整合：查單照官方規格改成 GET /platform/inquiry?platform_order_ids=…，回包 result_object.transactions 是清單。
     * 測格只給單筆欄位（沒有 transactions 鍵）時，包成官方形狀、platform_order_id 帶查詢的號碼；有 transactions 鍵就原樣回。
     */
    function wp_remote_get( string $url, array $args = [] ): array {
        if ( ! str_contains( $url, '/platform/inquiry?' ) ) { throw new \RuntimeException( 'HARNESS outbound HTTP forbidden' ); }
        ++CastFixture::$http_calls;
        if ( null !== CastFixture::$inquiry_seam ) { $seam = CastFixture::$inquiry_seam; CastFixture::$inquiry_seam = null; $seam(); }
        parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
        $object = CastFixture::$inquiry_object;
        if ( ! array_key_exists( 'transactions', $object ) ) { $object = [ 'transactions' => [ [ 'platform_order_id' => (string) ( $query['platform_order_ids'] ?? '' ) ] + $object ] ]; }
        return [ 'response' => [ 'code' => 200 ], 'body' => wp_json_encode( [ 'result' => '000', 'result_object' => $object ], JSON_PRESERVE_ZERO_FRACTION ) ];
    }
    function wp_remote_retrieve_response_code( array $response ): int { return $response['response']['code']; }
    function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
    function is_wp_error( mixed $response ): bool { return false; }
    /**
     * 合併整合：載入外掛類別。付款嘗試綁定那條線多了付款嘗試（號碼歸屬）與最低核心版本兩個類別；
     * 最低核心版本讀核心的版本常數，照 --core-root 匯出的 ys-cart.php 定義（讀不到就不定義＝視為未達）。
     * 較早的外掛樹沒有的檔不載入。
     * 核心 3.0.5 起付款明細用 YSPaymentDetailJson 解碼，有這個檔就一起載入。
     */
    function cast_require_plugin( string $plugin, string $core ): void {
        if ( ! defined( 'YS_ECOMMERCE_VERSION' ) && is_file( $core . '/ys-cart.php' )
            && 1 === preg_match( "/define\\(\\s*'YS_ECOMMERCE_VERSION',\\s*'([^']+)'\\s*\\)/", (string) file_get_contents( $core . '/ys-cart.php' ), $match ) ) {
            define( 'YS_ECOMMERCE_VERSION', $match[1] );
        }
        if ( is_file( $core . '/src/Services/Payment/YSPaymentDetailJson.php' ) ) { require_once $core . '/src/Services/Payment/YSPaymentDetailJson.php'; }
        foreach ( [ 'Gateway/Jkopay/YSJkopayCoreRequirement.php', 'Gateway/Jkopay/YSJkopayPaymentAttempt.php', 'Gateway/Jkopay/YSJkopayStatus.php', 'Gateway/Jkopay/YSJkopayPaymentObservation.php', 'Gateway/Jkopay/YSJkopayDuplicatePayment.php', 'Gateway/Jkopay/YSJkopayLatePaid.php' ] as $relative ) { if ( is_file( $plugin . '/src/' . $relative ) ) { require_once $plugin . '/src/' . $relative; } }
        foreach ( [ 'Gateway/Jkopay/YSJkopayClient.php', 'Gateway/Jkopay/YSJkopayGateway.php', 'Gateway/Jkopay/YSJkopayWebhookHandler.php', 'Gateway/Jkopay/YSJkopayPaymentReconciler.php', 'Api/YSJkopayCallbackController.php' ] as $relative ) { require_once $plugin . '/src/' . $relative; }
    }
}

namespace YangSheep\Ecommerce {
    class YSEcommerce {
        public static function get_instance(): self { return new self(); }
        public function get_setting( string $key, mixed $default = '' ): mixed {
            if ( \CastFixture::$unconfigured && 'ys_ec_jkopay_secret_key' === $key ) { return ''; }
            if ( 'admin_email' === $key ) { return null === \CastFixture::$store_email ? $default : \CastFixture::$store_email; }
            return [ 'ys_ec_jkopay_store_id' => 'synthetic-store', 'ys_ec_jkopay_api_key' => 'synthetic-api', 'ys_ec_jkopay_secret_key' => 'synthetic-secret', 'ys_ec_jkopay_test_mode' => '1' ][ $key ] ?? $default;
        }
    }
}
namespace YangSheep\Ecommerce\Models {
    class YSOrder {
        public const TRANSITION_WON = 'won'; public const TRANSITION_LOST = 'lost'; public const TRANSITION_ERROR = 'error';
        public static function table(): string { return 'wp_ys_ec_orders'; }
        public static function forget( int $id ): void {}
        public static function find( int $id ): ?object {
            global $wpdb;
            if ( \CastFixture::$find_throws > 0 ) { --\CastFixture::$find_throws; throw new \RuntimeException( 'synthetic order read failure' ); }
            if ( null !== \CastFixture::$before_core_find && [] !== \CastFixture::observations() ) { $seam = \CastFixture::$before_core_find; \CastFixture::$before_core_find = null; $seam(); }
            return 7 === $id ? (object) array_merge( \CastFixture::$row, [ 'payment_detail' => $wpdb->value ] ) : null;
        }
        // 核心 3.0.4 起入帳讀單用這個：與 find() 讀同一列，讀取丟例外回 error、查無回 missing。
        public static function find_checked( int $id ): array {
            try { $row = self::find( $id ); } catch ( \Throwable $error ) { return [ 'status' => 'error', 'error' => 'lookup_query_failed' ]; }
            return null === $row ? [ 'status' => 'missing' ] : [ 'status' => 'found', 'order' => $row ];
        }
        // 與四個 Core 釘值相同：經由 $wpdb->get_row( prepare( ... order_number = %s ) )，無快取。
        public static function find_by_number( string $number ): ?object { global $wpdb; $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE order_number = %s', $number ) ); return $row ? self::find( (int) $row->id ) : null; }
        public static function issue_tks_token( int $id ): void {}
        public static function generate_order_key( int $id, string $number ): string { return 'synthetic-order-key'; }
        public static function get_items( int $id ): array { return [ (object) [ 'is_subscription' => false ] ]; }
        public static function activate_deferred_created_event( int $id ): bool { return true; }
        public static function publish_deferred_created_event( int $id ): bool { return true; }
        public static function deferred_created_event_connection_poisoned(): bool { return false; }
        public static function update( int $id, array $values ): bool { global $wpdb; foreach ( $values as $key => $value ) { if ( 'payment_detail' === $key ) { $wpdb->value = $value; } else { \CastFixture::$row[ $key ] = $value; } } return true; }
        public static function transition_with_detail( int $id, string $expected_status, string $status, ?string $raw, string $next, array $columns = [], ?string $total = null, array $preimages = [] ): string {
            global $wpdb; ++\CastFixture::$transition_attempts;
            if ( \CastFixture::$transition_throws > 0 ) { --\CastFixture::$transition_throws; throw new \RuntimeException( 'synthetic transition exception' ); }
            if ( \CastFixture::$transition_errors > 0 ) { --\CastFixture::$transition_errors; return self::TRANSITION_ERROR; }
            if ( \CastFixture::$row['status'] !== $expected_status || $wpdb->value !== $raw || ( null !== $total && $total !== (string) \CastFixture::$row['total'] ) ) { return self::TRANSITION_LOST; }
            foreach ( $preimages as $key => $value ) { if ( \CastFixture::$row[ $key ] !== $value ) { return self::TRANSITION_LOST; } }
            \CastFixture::$row['status'] = $status; $wpdb->value = $next;
            foreach ( $columns as $key => $value ) { \CastFixture::$row[ $key ] = $value; }
            if ( 'processing' === $status ) { ++\CastFixture::$paid_transitions; }
            return self::TRANSITION_WON;
        }
    }
}
namespace YangSheep\Ecommerce\Utils {
    class YSLogger {
        public static function info( mixed ...$args ): void { \CastFixture::$logs[] = [ 'level' => 'info', 'args' => $args ]; }
        public static function warning( mixed ...$args ): void { \CastFixture::$logs[] = [ 'level' => 'warning', 'args' => $args ]; }
        public static function error( mixed ...$args ): void { \CastFixture::$logs[] = [ 'level' => 'error', 'args' => $args ]; }
    }
    class YSPriceHelper { public static function round( float $value ): float { return round( $value, 2 ); } }
    class YSCrypto { public static function decrypt_from_storage( string $value ): string { return $value; } }
}
namespace YangSheep\Ecommerce\Security {
    class YSWebhookGuard { public static function verify_ip( string $provider ): bool { return true; } }
    class YSRateLimiter { public static function check( mixed ...$args ): bool { return true; } public static function get_client_ip(): string { return '192.0.2.1'; } }
}
namespace YangSheep\Ecommerce\Services\Payment {
    class YSPaidEffectsShutdownBatch { public static function enqueue( int $id ): void {} }
    // 核心 3.0.5 起入帳與晚到款紀錄直接用到的兩個類別（正式站一定有）；更早的核心不走那幾處，維持不定義。
    // 恢復標記照核心的鍵寫；店家信只記有請它寄、當場算寄出，所以從不回報有待補寄的信。
    // 核心自己的擋下付款紀錄與名稱對照不在本測具範圍：不寫明細、不寄信，名稱回付款方式代碼。
    if ( '' !== $GLOBALS['cast_core_root'] && is_file( $GLOBALS['cast_core_root'] . '/src/Services/Payment/YSPaymentLateSuccess.php' ) ) {
        class YSPaymentSettlementPolicy {
            public const CLOSED_UNPAID_STATUSES = [ 'cancelled', 'failed', 'timeout', 'abnormal', 'trash', 'refunded' ];
            public static function has_pending_restore_notice( mixed $detail ): bool { return false; }
            public static function with_paid_after_close_restore( array $detail, string $from_status, array $facts, int $now ): array {
                $detail['_ys_payment_settlement']['paid_after_close_restored'][ hash( 'sha256', 'payment|' . trim( (string) ( $facts['trade_no'] ?? '' ) ) ) ] ??= [ 'from' => $from_status, 'at' => $now ];
                return $detail;
            }
            public static function notify_paid_restored( int $order_id ): bool { \CastFixture::$restored[] = $order_id; return true; }
            public static function with_observed_payment( array $detail, mixed ...$args ): array { return $detail; }
            public static function notify_blocked_payment( mixed ...$args ): bool { return true; }
            public static function notify_unmatched_payment( mixed ...$args ): bool { return true; }
        }
        class YSOrderPaymentMethodDisplay {
            public static function name( object $order, ?string $method = null, mixed ...$args ): string { return $method ?? (string) ( $order->payment_method ?? '' ); }
        }
    }
}
namespace YangSheep\Ecommerce\Services\Checkout {
    class YSCheckoutTransactionFence {
        public static function mysql8_idle_transaction_probe( object $db ): bool { return false !== $db->query( '/* synthetic idle probe */ SET TRANSACTION READ WRITE' ); }
    }
}
namespace YangSheep\Ecommerce\Email {
    if ( '2617' === $GLOBALS['cast_mailer_shape'] ) {
        // Core 2.61.7～2.69.8 形狀：有 get_instance／get_template，沒有付款收尾店家信方法，也沒有那個範本。
        class YSEmailManager {
            public static function get_instance(): self { return new self(); }
            public function get_template( string $key ): ?object { return null; }
        }
    } else {
        class YSEmailManager {
            public static function get_instance(): self { return new self(); }
            public function get_template( string $key ): ?object { return in_array( $key, \CastFixture::$templates, true ) ? (object) [ 'email_key' => $key ] : null; }
            public function send_payment_settlement_admin_notice( string $key, object $order, array $extra ): bool {
                ++\CastFixture::$mail_attempts;
                if ( \CastFixture::$mail_throw ) { throw new \RuntimeException( 'synthetic mail failure' ); }
                if ( \CastFixture::$mail_false ) { return false; }
                \CastFixture::$mails[] = [ 'via' => 'core', 'key' => $key, 'order_id' => (int) ( $order->id ?? 0 ), 'extra' => $extra ];
                return true;
            }
        }
    }
}
namespace YangSheep\Ecommerce\Admin {
    class YSOrderAdmin {
        public static function log_order_event_once( int $id, string $type, string $key, array $data ): bool {
            if ( str_starts_with( $type, 'jkopay_' ) ) { \CastFixture::$events[] = [ 'order_id' => $id, 'action' => $type, 'key' => $key, 'data' => $data ]; return ! \CastFixture::$event_fail; }
            ++\CastFixture::$effect_calls; return true;
        }
    }
}

namespace {
    // 其他測具只借用上方替身時先定義此常數，本檔測格不執行。
    if ( defined( 'YS_JKO_CAST_SUPPORT_ONLY' ) ) { return; }
    try {
        $core = $GLOBALS['cast_core_root']; $plugin = $GLOBALS['cast_plugin_root'];
        if ( '' === $core || ! is_file( $core . '/src/Services/Payment/YSPaymentLifecycleService.php' ) ) { throw new \RuntimeException( 'explicit --core-root pinned source export is required; no live Core/DB fallback' ); }
        foreach ( [ 'Enums/YSPaymentType.php', 'Enums/YSOrderStatus.php', 'DTOs/YSPaymentDetailDTO.php', 'Services/Payment/YSPaymentDetailResult.php', 'Services/Payment/YSPaymentDetailStore.php', 'Services/Payment/YSPaymentAttempt.php', 'Services/Payment/YSPaymentDispatch.php', 'Services/Payment/YSPaymentEffects.php', 'Services/Payment/YSPaymentLifecycleService.php', 'Services/Payment/YSPaymentReconcileResult.php', 'Services/Payment/YSPaymentReconcilerInterface.php', 'Services/Payment/YSPaymentReconcileRegistry.php', 'Services/Payment/YSPaymentReconciliationService.php', 'Gateways/YSGatewayInterface.php' ] as $relative ) { require_once $core . '/src/' . $relative; }
        // The true registry's unrelated built-ins cannot select this JKoPay order.
        class CastUnusedReconciler implements \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface {
            public function supports( object $order ): bool { return false; }
            public function reconcile( object $order ): \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult { throw new \RuntimeException( 'HARNESS unrelated provider must never execute' ); }
        }
        class_alias( CastUnusedReconciler::class, 'YangSheep\\Ecommerce\\Services\\Payment\\Reconcilers\\YSPayuniPaymentReconciler' );
        class_alias( CastUnusedReconciler::class, 'YangSheep\\Ecommerce\\Services\\Payment\\Reconcilers\\YSShoplinePaymentReconciler' );
        cast_require_plugin( $plugin, $core );
        $gateway = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway();
        // Reflection invocation reproduces weak callers of the historical int API.
        $map = new \ReflectionMethod( \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler::class, 'map_status' );
        foreach ( [ 'P', false, 0.0, '', '00', '0e0' ] as $invalid_map ) {
            try { $mapped = $map->invoke( null, $invalid_map ); } catch ( \TypeError $error ) { $mapped = 'exception:' . get_class( $error ); }
            CastFixture::check( 'DIRECT-MAP-INVALID', 'public weak caller raw ' . get_debug_type( $invalid_map ) . ':' . json_encode( $invalid_map ) . ' stays unknown', 'unknown' === $mapped );
        }
        foreach ( [ 0, '0', 100, '100', 101, '101', 102, '102' ] as $valid_map ) {
            // 官方 OrderStatusCode：0 交易成功、100 付款失敗、101 訂單尚未付款、102 訂單編號不存在。
            $expected_map = match ( (string) $valid_map ) { '0' => 'success', '100' => 'failed', '101' => 'pending', '102' => 'not_found' };
            CastFixture::check( 'DIRECT-MAP-VALID', 'public strict code ' . get_debug_type( $valid_map ) . ':' . $valid_map . ' maps correctly', $expected_map === $map->invoke( null, $valid_map ) );
        }
        // 合併整合：外掛的最低核心版本未達時（這裡是 Core 2.61.7）建單不綁號、不送 Entry、不寫付款明細；
        // 成功通知不入帳（記遲到付款帳本＋訂單事件＋CRITICAL），依賴入帳的格在這種 Core 上會紅（v125 BELOW-MIN-* 核實際行為）。
        $core_ready = CastFixture::core_ready();
        foreach ( [ 0, '0' ] as $success ) {
            CastFixture::reset(); $created = CastFixture::create( $gateway ); $detail = CastFixture::detail();
            // 合併整合：建單不再寫「狀態未知」標記；Entry 回包沒有狀態時，付款明細裡沒有任何像已付款的狀態或交易序號，號碼綁成這次嘗試的新號。
            CastFixture::check( 'CREATE-UNKNOWN', 'entry omitted status leaves no paid-looking marker', $core_ready
                ? true === $created['success'] && ! array_key_exists( '_ys_jkopay_last_status', $detail ) && ! array_key_exists( '_ys_jkopay_trade_no', $detail ) && str_starts_with( CastFixture::$number, 'YSJ7A' ) && CastFixture::$number === ( $detail['mer_trade_no'] ?? null ) && 1 === CastFixture::$http_calls
                : false === $created['success'] && 0 === CastFixture::$http_calls && CastFixture::$before_gateway === $wpdb->value && 'YS7T1' === CastFixture::$number );
            $response = CastFixture::call( CastFixture::callback( $success ) );
            CastFixture::check( 'P-TO-0', 'same trade P to ' . get_debug_type( $success ) . ' success settles', 200 === $response->get_status() && 1 === CastFixture::$paid_transitions && 'processing' === CastFixture::$row['status'], [ 'http' => $response->get_status(), 'status' => CastFixture::$row['status'], 'paid' => CastFixture::$paid_transitions ] );
        }
        foreach ( [ null, 'P', false, 0, '0' ] as $stored ) {
            CastFixture::reset( [ '_ys_jkopay_trade_no' => 'T-7', '_ys_jkopay_last_status' => $stored ] );
            $response = CastFixture::call( CastFixture::callback() );
            CastFixture::check( 'UNPROVEN-META', 'pending with marker ' . get_debug_type( $stored ) . ':' . json_encode( $stored ) . ' must settle', 200 === $response->get_status() && 1 === CastFixture::$paid_transitions );
        }
        CastFixture::reset( [ '_ys_jkopay_trade_no' => 'T-7' ] ); $response = CastFixture::call( CastFixture::callback() );
        CastFixture::check( 'MISSING-META', 'missing last status does not suppress success', 200 === $response->get_status() && 1 === CastFixture::$paid_transitions );
        $detail = CastFixture::detail(); $receipts = array_values( $detail['_ys_payment_effects'] ?? [] );
        CastFixture::check( 'CORE-DURABLE', 'true Core receipt and consumers finish once, preserving unrelated ledger', 1 === count( $receipts ) && 'processing' === $receipts[0]['target'] && 'done' === $receipts[0]['effects']['order_event']['state'] && 'done' === $receipts[0]['effects']['downloads']['state'] && 1 === CastFixture::$effect_calls && [ 'refund' => 'succeeded' ] === $detail['_other_writer_ledger'] );
        CastFixture::reset( [ '_ys_jkopay_trade_no' => 'T-7', '_ys_jkopay_last_status' => 0 ] ); CastFixture::$row['status'] = 'processing';
        $response = CastFixture::call( CastFixture::callback() );
        CastFixture::check( 'META-WITHOUT-RECORD', 'paid-looking status plus marker cannot bypass true Core receipt creation', 200 === $response->get_status() && CastFixture::has_observation() && 1 === count( CastFixture::detail()['_ys_payment_effects'] ?? [] ) && 1 === CastFixture::$effect_calls );
        foreach ( [ 'P', false, true, 0.0, 0.4, '0e0', '0.0', '', ' 0', '00', [], null ] as $invalid ) {
            CastFixture::reset(); $response = CastFixture::call( CastFixture::callback( $invalid ) );
            CastFixture::check( 'INVALID-STATUS', 'callback ' . get_debug_type( $invalid ) . ':' . json_encode( $invalid ) . ' never paid', 0 === CastFixture::$paid_transitions && 'pending' === CastFixture::$row['status'] );
        }
        foreach ( [ 100, '100', 101, '101', 102, '102' ] as $nonpayment ) {
            CastFixture::reset(); $response = CastFixture::call( CastFixture::callback( $nonpayment ) );
            $expected = match ( (int) $nonpayment ) { 100 => 'failed', 101 => 'offline_payment', 102 => 'pending' };
            CastFixture::check( 'VALID-NONPAYMENT', 'known ' . get_debug_type( $nonpayment ) . ':' . $nonpayment . ' retains mapping', 200 === $response->get_status() && $expected === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions && [] === CastFixture::observations() );
        }
        foreach ( [ 'P', false, 0.0, 0.4, '0e0', [], null ] as $invalid ) {
            CastFixture::reset();
            \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler::handle( 7, [ 'tradeNo' => 'T-7', 'platform_order_id' => 'YS7T1', 'status' => $invalid, 'transaction' => [ 'final_price' => '100' ] ] );
            CastFixture::check( 'DIRECT-INVALID', 'handler raw ' . get_debug_type( $invalid ) . ':' . json_encode( $invalid ) . ' never paid', 0 === CastFixture::$paid_transitions && 'pending' === CastFixture::$row['status'] );
        }
        CastFixture::reset(); $response = CastFixture::call( CastFixture::callback( null, false ) );
        CastFixture::check( 'MISSING-STATUS', 'missing callback status is traceable and never paid', 0 === CastFixture::$paid_transitions && ( $response->get_status() >= 300 || [] !== CastFixture::receipt_logs() ) );
        CastFixture::reset(); $request = CastFixture::callback(); CastFixture::$transition_errors = 1; $first = CastFixture::call( $request );
        $observed_before_retry = CastFixture::has_observation() && ! isset( CastFixture::detail()['_ys_payment_effects'] );
        $second = CastFixture::call( $request );
        CastFixture::check( 'CORE-ERROR-RETRY', 'true Core transition error leaves observation and same signed callback settles', $first->get_status() >= 300 && $observed_before_retry && 200 === $second->get_status() && 1 === CastFixture::$paid_transitions && 1 === count( CastFixture::observations() ) );
        CastFixture::reset(); $request = CastFixture::callback(); $initial = CastFixture::call( $request );
        $before = CastFixture::$transition_attempts; $before_observations = CastFixture::observations(); CastFixture::$now = '2026-12-06 03:31:00'; $response = CastFixture::call( $request );
        $provider_hooks = count( array_filter( CastFixture::$actions, static fn( array $action ): bool => 'ys_jkopay_payment_status_changed' === $action[0] ) );
        CastFixture::check( 'DUPLICATE', 'durable success duplicate adds no transition, effect, provider hook or observation', 200 === $initial->get_status() && 200 === $response->get_status() && $before === CastFixture::$transition_attempts && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls && 1 === $provider_hooks && CastFixture::has_observation() && 1 === count( CastFixture::observations() ) && $before_observations === CastFixture::observations() );
        foreach ( [ 'amount', 'closed' ] as $rejection ) {
            CastFixture::reset(); if ( 'closed' === $rejection ) { CastFixture::$row['status'] = 'cancelled'; }
            $response = CastFixture::call( CastFixture::callback( 0, true, 'amount' === $rejection ? '1' : '100' ) );
            if ( 'closed' === $rejection && CastFixture::core_restores_closed() ) {
                CastFixture::check( 'CORE-RESTORE-CLOSED', 'YS CART 3.0.4+: a verified payment on a cancelled order restores it to paid once, with one Core receipt and no late-payment record', 200 === $response->get_status() && CastFixture::restored_once( 'cancelled' ) && CastFixture::has_observation(), [ 'http' => $response->get_status(), 'data' => $response->get_data(), 'row' => CastFixture::$row ] );
                continue;
            }
            // 回 200 才算「擋下並記好」；回 500 是處理途中出錯，也不會入帳，不能當成擋下。
            CastFixture::check( 'CORE-REJECT', $rejection . ' has provider observation receipt and no false Core payment receipt', 200 === $response->get_status() && 0 === CastFixture::$paid_transitions && CastFixture::has_observation() && ! isset( CastFixture::detail()['_ys_payment_effects'] ) );
        }
        foreach ( [ 'query_errors' => 1, 'lost_queries' => 100 ] as $fault => $count ) {
            CastFixture::reset(); $wpdb->{$fault} = $count; $response = CastFixture::call( CastFixture::callback() );
            CastFixture::check( 'PROVIDER-CAS', $fault . ' does not receive ACK success', $response->get_status() >= 300 && 0 === CastFixture::$paid_transitions );
        }
        CastFixture::reset(); $wpdb->race_observation = true; $response = CastFixture::call( CastFixture::callback() );
        CastFixture::check( 'OBSERVATION-RACE', 'observation CAS retries on fresh foreign ledger instead of overwriting it', 200 === $response->get_status() && CastFixture::has_observation() && 1 === CastFixture::$paid_transitions && [ 'invoice' => 'committed' ] === ( CastFixture::detail()['_race_other_writer'] ?? null ) );
        CastFixture::reset(); $wpdb->advance_observation_once = true; $request = CastFixture::callback(); $first = CastFixture::call( $request );
        CastFixture::check( 'OBSERVATION-ADVANCED', 'true Core typed postimage uncertainty is not treated as durable ACK authority', 500 === $first->get_status() && CastFixture::has_observation() && 0 === CastFixture::$paid_transitions && 'committed' === ( CastFixture::detail()['_post_cas_foreign'] ?? null ) );
        $second = CastFixture::call( $request );
        CastFixture::check( 'OBSERVATION-ADVANCED-RETRY', 'fresh same-notification retry can verify advanced receipt and pay once', 200 === $second->get_status() && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls && 'committed' === ( CastFixture::detail()['_post_cas_foreign'] ?? null ) );
        foreach ( [ 'invalid-scalar', [ 'schema' => 2, 'entries' => [] ], [ 'schema' => 1, 'entries' => [ 'bad-entry' => [] ] ] ] as $invalid_book ) {
            CastFixture::reset( [ '_ys_jkopay_success_observations' => $invalid_book ] ); $before_invalid_book = $wpdb->value;
            $response = CastFixture::call( CastFixture::callback() );
            CastFixture::check( 'INVALID-OBSERVATION-BOOK', 'invalid owned ledger is preserved and cannot authorize paid', $response->get_status() >= 300 && $before_invalid_book === $wpdb->value && 0 === CastFixture::$paid_transitions );
        }
        CastFixture::reset(); CastFixture::$transition_errors = 1; $request = CastFixture::callback(); $first = CastFixture::call( $request );
        $detail = CastFixture::detail(); $detail['_ys_jkopay_success_observations']['entries']['invalid-extra-entry'] = []; $wpdb->value = wp_json_encode( $detail ); $before_composite = $wpdb->value;
        $second = CastFixture::call( $request );
        CastFixture::check( 'COMPOSITE-INVALID-OBSERVATION', 'ABORTED with valid prior target and another invalid entry cannot ACK an unpaid observation', 500 === $first->get_status() && 500 === $second->get_status() && CastFixture::has_observation() && $before_composite === $wpdb->value && 'pending' === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions && 0 === CastFixture::$effect_calls );
        CastFixture::reset(); $response = CastFixture::call( CastFixture::callback( 0, true, '100', 'UNKNOWN-ORDER' ) );
        CastFixture::check( 'UNKNOWN-ORDER', 'authenticated unknown order success remains retryable', 500 === $response->get_status() && 0 === CastFixture::$paid_transitions );
        CastFixture::reset( [ '_ys_jkopay_trade_no' => 'CANONICAL-OTHER' ] ); CastFixture::$row['gateway_trade_no'] = 'CANONICAL-OTHER';
        $response = CastFixture::call( CastFixture::callback() );
        // 同平台單號的已驗章成功款交 Core 入帳；已綁的不同交易號不覆寫（Core write-once），鏡像改記入帳的這筆。
        CastFixture::check( 'DIFFERENT-TRADE', 'different trade for the same platform order settles without overwriting canonical trade', 200 === $response->get_status() && CastFixture::has_observation() && 'CANONICAL-OTHER' === CastFixture::$row['gateway_trade_no'] && 'T-7' === CastFixture::detail()['_ys_jkopay_trade_no'] && 1 === CastFixture::$paid_transitions && [] === CastFixture::$events );
        CastFixture::reset(); CastFixture::call( CastFixture::callback() ); $before_detail = CastFixture::detail(); $before_scalar = CastFixture::$row['gateway_trade_no'];
        CastFixture::$entry_object['tradeNo'] = 'LATE-CREATE-OTHER'; CastFixture::create( $gateway ); $after_detail = CastFixture::detail();
        CastFixture::check( 'LATE-CREATE', 'late entry response preserves paid receipt, observation and canonical identity', 'processing' === CastFixture::$row['status'] && $before_scalar === CastFixture::$row['gateway_trade_no'] && ( $before_detail['_ys_payment_effects'] ?? null ) === ( $after_detail['_ys_payment_effects'] ?? null ) && ( $before_detail['_ys_jkopay_success_observations'] ?? null ) === ( $after_detail['_ys_jkopay_success_observations'] ?? null ), [ 'before_trade' => $before_scalar, 'after_trade' => CastFixture::$row['gateway_trade_no'] ] );
        CastFixture::reset(); CastFixture::$entry_seam = static function (): void { global $wpdb; $detail = CastFixture::detail(); $detail['_http_other_writer'] = [ 'refund' => 'committed' ]; $wpdb->value = wp_json_encode( $detail ); };
        $create_result = CastFixture::create( $gateway );
        CastFixture::check( 'CREATE-FOREIGN-MERGE', 'entry response merges foreign ledger written during HTTP seam', $core_ready
            ? true === $create_result['success'] && [ 'refund' => 'committed' ] === ( CastFixture::detail()['_http_other_writer'] ?? null ) && 'https://synthetic.invalid/pay' === ( CastFixture::detail()['ys_jkopay_payment_url'] ?? null )
            : false === $create_result['success'] && 0 === CastFixture::$http_calls && CastFixture::$before_gateway === $wpdb->value );
        // 合併整合：比對基準改成外掛接手前一刻（Core 開新嘗試、保留派送之後）；綁號寫不進去就不送 Entry。
        CastFixture::reset(); $wpdb->query_errors = 1; $create_result = CastFixture::create( $gateway );
        CastFixture::check( 'CREATE-PERSIST-FAIL', 'entry persist failure returns failure without canonical changes', false === $create_result['success'] && CastFixture::$before_gateway === $wpdb->value && 0 === CastFixture::$http_calls && '' === CastFixture::$row['gateway_trade_no'] && 'pending' === CastFixture::$row['status'] );
        CastFixture::reset( [ '_ys_jkopay_trade_no' => 'EXISTING-TRADE' ] ); CastFixture::$row['gateway_trade_no'] = 'EXISTING-TRADE';
        $create_result = CastFixture::create( $gateway );
        // 已綁交易號的待付款單重新建單仍拿到付款連結；建單不改 canonical 交易號。
        // 合併整合：新嘗試綁號時清掉上一輪的回呼標記（含交易序號鏡像），訂單欄位的交易號不動。
        CastFixture::check( 'CREATE-DIFFERENT-IDENTITY', 'entry for an order with a bound trade still returns a pay link and keeps canonical identity', ( $core_ready
            ? true === $create_result['success'] && '' !== (string) ( $create_result['redirect_url'] ?? '' ) && ! array_key_exists( '_ys_jkopay_trade_no', CastFixture::detail() )
            : false === $create_result['success'] && 0 === CastFixture::$http_calls && 'EXISTING-TRADE' === ( CastFixture::detail()['_ys_jkopay_trade_no'] ?? null ) ) && 'EXISTING-TRADE' === CastFixture::$row['gateway_trade_no'], [ 'result' => $create_result, 'trade' => CastFixture::$row['gateway_trade_no'] ] );
        // 合併整合：Entry 送出期間街口先回呼（帶這次綁的新號）入帳。外掛照常回付款連結（訂單已不是待付款，付款網址不補記；
        // 顧客若再去付，扣款前確認會回不可扣款），不得抹掉 Core 收據與觀測帳。
        CastFixture::reset(); CastFixture::$entry_seam = static function (): void { CastFixture::call( CastFixture::callback( 0, true, '100', (string) ( CastFixture::detail()['ys_jkopay_platform_order_id'] ?? '' ) ) ); }; $create_result = CastFixture::create( $gateway );
        CastFixture::check( 'LATE-CREATE-RACE', 'callback wins during entry HTTP and late create cannot erase success receipts', $core_ready
            ? true === $create_result['success'] && 'processing' === CastFixture::$row['status'] && CastFixture::has_observation() && 1 === count( CastFixture::detail()['_ys_payment_effects'] ?? [] ) && 1 === CastFixture::$effect_calls && ! array_key_exists( 'ys_jkopay_payment_url', CastFixture::detail() )
            : false === $create_result['success'] && 0 === CastFixture::$http_calls && 'pending' === CastFixture::$row['status'] );
        // 合併整合：首購（payment_method 已是街口、gateway_id 欄空）綁號時同一句寫入閘道欄；Entry 送出期間 Core 換了新嘗試，
        // 這次的付款網址不得補記到新嘗試上，新嘗試原樣保留。
        CastFixture::reset(); CastFixture::$row['gateway_id'] = CastFixture::$row['gateway_trade_no'] = '';
        CastFixture::$entry_seam = static function (): void { global $wpdb; $detail = CastFixture::detail(); $detail['ys_payment_attempt']['generation'] = 9; $detail['ys_payment_attempt']['nonce'] = 'fedcba9876543210fedcba9876543210'; $detail['ys_payment_attempt']['id'] = ''; $wpdb->value = wp_json_encode( $detail ); };
        $create_result = CastFixture::create( $gateway );
        CastFixture::check( 'CREATE-ATTEMPT-ROTATION', 'pending empty-scalar new attempt during HTTP cannot receive old entry projection', 'pending' === CastFixture::$row['status'] && '' === CastFixture::$row['gateway_trade_no'] && ! isset( CastFixture::detail()['_ys_jkopay_trade_no'] ) && ! isset( CastFixture::detail()['ys_jkopay_payment_url'] ) && ( $core_ready
            ? 'ys_ec_jkopay' === CastFixture::$row['gateway_id'] && 9 === CastFixture::detail()['ys_payment_attempt']['generation'] && 'fedcba9876543210fedcba9876543210' === CastFixture::detail()['ys_payment_attempt']['nonce'] && '' === CastFixture::detail()['ys_payment_attempt']['id']
            : false === $create_result['success'] && 0 === CastFixture::$http_calls && '' === CastFixture::$row['gateway_id'] ) );
        CastFixture::reset(); $request = CastFixture::callback(); CastFixture::call( $request );
        $detail = CastFixture::detail(); $book = $detail['_ys_jkopay_success_observations'] ?? null;
        if ( is_array( $book ) ) {
            foreach ( $book['entries'] as &$entry ) { $entry['facts'] = array_reverse( $entry['facts'], true ); $entry = array_reverse( $entry, true ); } unset( $entry );
            $book['entries'] = array_reverse( $book['entries'], true ); $book = array_reverse( $book, true ); $detail['_ys_jkopay_success_observations'] = $book; $wpdb->value = wp_json_encode( $detail );
        }
        $before_reorder = CastFixture::observations(); CastFixture::$now = '2026-12-06 04:00:00'; $response = CastFixture::call( $request );
        CastFixture::check( 'JSON-KEY-ORDER', 'reordered observation object keys preserve first seen and Core idempotency', 200 === $response->get_status() && CastFixture::has_observation() && $before_reorder === CastFixture::observations() && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls );
        foreach ( [ 'identity', 'attempt' ] as $rotation ) {
            CastFixture::reset();
            CastFixture::$before_core_find = static function () use ( $rotation ): void {
                global $wpdb; $detail = CastFixture::detail();
                if ( 'identity' === $rotation ) { CastFixture::$row['gateway_trade_no'] = 'ROTATED-OTHER'; $detail['_ys_jkopay_trade_no'] = 'ROTATED-OTHER'; }
                else { $detail['ys_payment_attempt']['generation'] = 2; $detail['ys_payment_attempt']['nonce'] = 'rotated-attempt-nonce'; }
                $wpdb->value = wp_json_encode( $detail );
            };
            $request = CastFixture::callback(); $response = CastFixture::call( $request );
            if ( 'identity' === $rotation ) {
                // 觀測後、Core 前被綁上另一個交易號——Core 拒寫交易號（可重試）回 500；重送時不再帶交易號欄，照樣入帳一次。
                $first_status = $response->get_status(); $paid_after_first = CastFixture::$paid_transitions; $response = CastFixture::call( $request );
                CastFixture::check( 'PRE-CORE-ROTATION', 'identity bound between observation and Core: retry then settles once without overwriting the new trade', null === CastFixture::$before_core_find && 500 === $first_status && 0 === $paid_after_first && 200 === $response->get_status() && 'mark_paid' === ( $response->get_data()['action'] ?? '' ) && 'processing' === CastFixture::$row['status'] && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls && 'ROTATED-OTHER' === CastFixture::$row['gateway_trade_no'] && [] === CastFixture::$events, [ 'first' => $first_status, 'second' => $response->get_status(), 'data' => $response->get_data() ] );
            } else {
                // 顧客換了付款嘗試、只有舊的街口款付了，仍算已付款：付款嘗試輪替後的舊成功款照樣交 Core 入帳。
                CastFixture::check( 'PRE-CORE-ROTATION', 'attempt rotated after observation: old success still settles through Core', null === CastFixture::$before_core_find && 200 === $response->get_status() && 'mark_paid' === ( $response->get_data()['action'] ?? '' ) && CastFixture::has_observation() && 'processing' === CastFixture::$row['status'] && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls && 1 === count( CastFixture::detail()['_ys_payment_effects'] ?? [] ) && [] === CastFixture::$events, [ 'http' => $response->get_status(), 'data' => $response->get_data() ] );
            }
        }
        CastFixture::reset(); CastFixture::$before_core_find = static function (): void { global $wpdb; $detail = CastFixture::detail(); $detail['_between_core_foreign'] = [ 'invoice' => 'committed' ]; $wpdb->value = wp_json_encode( $detail ); };
        $response = CastFixture::call( CastFixture::callback() );
        CastFixture::check( 'PRE-CORE-FOREIGN-MERGE', 'foreign-only write between observation and Core stays eligible and is preserved', null === CastFixture::$before_core_find && 200 === $response->get_status() && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls && CastFixture::has_observation() && [ 'invoice' => 'committed' ] === ( CastFixture::detail()['_between_core_foreign'] ?? null ) );
        $query = static fn(): array => \YangSheep\Ecommerce\Services\Payment\YSPaymentReconciliationService::reconcile_before_timeout( \YangSheep\Ecommerce\Models\YSOrder::find( 7 ), 'formal_query' );
        foreach ( [ 0, '0' ] as $query_success ) {
            CastFixture::reset(); CastFixture::$inquiry_object['status'] = $query_success; $query_result = $query();
            CastFixture::check( 'QUERY-CORE', 'true Core orchestration pays known ' . get_debug_type( $query_success ) . ' zero with original query guard', true === $query_result['handled'] && 'paid' === $query_result['action'] && 'processing' === CastFixture::$row['status'] && 1 === count( CastFixture::detail()['_ys_payment_effects'] ?? [] ) && 1 === CastFixture::$effect_calls && [] === CastFixture::observations() );
        }
        CastFixture::reset(); CastFixture::$transition_errors = 1; $query_result = $query();
        CastFixture::check( 'QUERY-CORE-ERROR', 'failed true Core query CAS cannot report handled payment or permit timeout', false === $query_result['handled'] && false === $query_result['allow_timeout'] && 0 === CastFixture::$paid_transitions );
        $query_result = $query();
        CastFixture::check( 'QUERY-CORE-RETRY', 'same query retries original Core guarded path after temporary failure', true === $query_result['handled'] && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls );
        foreach ( [ 'P', false, 0.0, '0e0', '0.0', null ] as $invalid ) {
            CastFixture::reset(); CastFixture::$inquiry_object['status'] = $invalid;
            $query_result = $query();
            CastFixture::check( 'QUERY-INVALID', 'query status ' . get_debug_type( $invalid ) . ':' . json_encode( $invalid ) . ' never reports paid', false === $query_result['handled'] && 0 === CastFixture::$paid_transitions && [] === CastFixture::observations() );
        }
        CastFixture::reset(); CastFixture::$inquiry_object['final_price'] = '1'; $query_result = $query();
        CastFixture::check( 'QUERY-REJECT', 'existing Core query amount rejection remains unhandled without inventing addon observation guarantee', false === $query_result['handled'] && false === $query_result['allow_timeout'] && 0 === CastFixture::$paid_transitions && [] === CastFixture::observations() );
        foreach ( [ 'identity', 'attempt' ] as $rotation ) {
            CastFixture::reset(); CastFixture::$inquiry_seam = static function () use ( $rotation ): void {
                global $wpdb; $detail = CastFixture::detail();
                if ( 'identity' === $rotation ) { CastFixture::$row['gateway_trade_no'] = 'QUERY-ROTATED'; }
                else { $detail['ys_payment_attempt']['generation'] = 2; $detail['ys_payment_attempt']['nonce'] = 'query-rotated-nonce'; $wpdb->value = wp_json_encode( $detail ); }
            };
            $query_result = $query();
            CastFixture::check( 'QUERY-ORIGINAL-GUARD', $rotation . ' drift during true query is refused by original Core prequery guard', null === CastFixture::$inquiry_seam && false === $query_result['handled'] && false === $query_result['allow_timeout'] && 'pending' === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions && 0 === CastFixture::$effect_calls );
        }
        $fail = count( array_filter( CastFixture::$results, static fn( array $row ): bool => ! $row['pass'] ) );
        echo json_encode( [ 'core_root' => $core, 'plugin_root' => $plugin, 'core_lifecycle' => 'original-source', 'core_detail_cas' => 'original-source', 'core_reconciliation' => 'original-source', 'client_hmac' => 'original-source', 'http' => 'finite synthetic entry/inquiry transport only', 'database' => 'finite stateful memory substitute', 'checks' => count( CastFixture::$results ), 'fail' => $fail, 'results' => CastFixture::$results ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
        exit( 0 === $fail ? 0 : 1 );
    } catch ( \Throwable $error ) {
        fwrite( STDERR, 'HARNESS_ERROR ' . get_class( $error ) . ': ' . $error->getMessage() . PHP_EOL . $error->getTraceAsString() . PHP_EOL );
        exit( 2 );
    }
}
