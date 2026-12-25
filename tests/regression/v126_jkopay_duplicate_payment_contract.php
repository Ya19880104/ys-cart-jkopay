<?php
/**
 * 重複付款——訂單已由別的付款方式或別筆交易付清後又收到街口成功款：
 * 訂單備註兩筆（原付款、這筆街口款，各含交易號與金額）＋店家信一封，不自動退款；同一筆重送只記一次、只寄一次。
 * 店家信：Core 有中央店家信與範本就走 Core；沒有（Core 2.61.7～2.69.8，或範本不在）就用 wp_mail 寄給店家信箱。
 * 關單的訂單交給 Core（外掛不自寫）。待付款單殘留舊交易號時，同一筆交易的重送不算重複付款；
 * 已記下入帳交易號的單，別筆交易（含舊交易號）不得靜默收下。通知入帳與查單入帳都在入帳那一次寫入記下交易號。
 *
 * 借用 status-cast 替身；Core lifecycle／detail CAS 用 --core-root 指定的原始碼。不開資料庫、不連網。
 *
 * 用法：php -n -d sys_temp_dir=<暫存目錄> v126_jkopay_duplicate_payment_contract.php --plugin-root=<外掛> --core-root=<Core 匯出> [--mailer=2617]
 *   --mailer=2617：信件管理器換成 Core 2.61.7～2.69.8 的形狀（沒有付款收尾店家信方法與範本），店家信應改走 wp_mail。
 */
declare( strict_types = 1 );

namespace {
    define( 'YS_JKO_CAST_SUPPORT_ONLY', true );
    define( 'YS_JKO_CAST_PLUGIN_ROOT', dirname( __DIR__, 2 ) );
    require __DIR__ . '/../Support/jkopay-status-cast-fixture.php';
    function admin_url( string $path = '' ): string { return 'https://synthetic.invalid/wp-admin/' . $path; }
}

namespace {
    try {
        $core = $GLOBALS['cast_core_root']; $plugin = $GLOBALS['cast_plugin_root'];
        if ( '' === $core || ! is_file( $core . '/src/Services/Payment/YSPaymentLifecycleService.php' ) ) { throw new \RuntimeException( 'explicit --core-root pinned source export is required' ); }
        if ( '' === $plugin || ! is_file( $plugin . '/src/Api/YSJkopayCallbackController.php' ) ) { throw new \RuntimeException( 'explicit --plugin-root is required' ); }
        foreach ( [ 'Enums/YSPaymentType.php', 'Enums/YSOrderStatus.php', 'DTOs/YSPaymentDetailDTO.php', 'Services/Payment/YSPaymentDetailResult.php', 'Services/Payment/YSPaymentDetailStore.php', 'Services/Payment/YSPaymentAttempt.php', 'Services/Payment/YSPaymentDispatch.php', 'Services/Payment/YSPaymentEffects.php', 'Services/Payment/YSPaymentLifecycleService.php', 'Services/Payment/YSPaymentReconcileResult.php', 'Services/Payment/YSPaymentReconcilerInterface.php', 'Services/Payment/YSPaymentReconcileRegistry.php', 'Services/Payment/YSPaymentReconciliationService.php', 'Gateways/YSGatewayInterface.php' ] as $relative ) { require_once $core . '/src/' . $relative; }
        // Core 對帳登錄表會建立內建的對帳器；這兩個不該被這張街口單選到。
        class CastUnusedReconciler implements \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface {
            public function supports( object $order ): bool { return false; }
            public function reconcile( object $order ): \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult { throw new \RuntimeException( 'HARNESS unrelated provider must never execute' ); }
        }
        class_alias( CastUnusedReconciler::class, 'YangSheep\\Ecommerce\\Services\\Payment\\Reconcilers\\YSPayuniPaymentReconciler' );
        class_alias( CastUnusedReconciler::class, 'YangSheep\\Ecommerce\\Services\\Payment\\Reconcilers\\YSShoplinePaymentReconciler' );
        // 合併整合：外掛類別改由夾具統一載入（多了付款嘗試與最低核心版本）。
        cast_require_plugin( $plugin, $core );
        // YS CART 3.0.4 起，已結束的訂單收到付款會恢復成已付款；先前已收過款的單例外，判斷在退款資格類別（看付款時間）。
        // 正式站由自動載入器載入，這裡逐一載入。
        if ( CastFixture::core_restores_closed() ) {
            foreach ( [ 'Gateways/YSPaymentCollectionMode.php', 'Services/Payment/YSDeferredCollection.php', 'Services/Order/YSOrderRefundEligibility.php' ] as $relative ) { if ( is_file( $core . '/src/' . $relative ) ) { require_once $core . '/src/' . $relative; } }
        }

        // 現行 Core 形狀走 Core 中央店家信；2.61.7 形狀走 wp_mail。
        $core_mail = '' === $GLOBALS['cast_mailer_shape'];
        // Core 2.69.9 以前的付款生命週期（本測具只跑過 v2.61.7）：沒有已付款收據續作，舊付款嘗試的成功款 Core 自己判 stale、不入帳。
        // 依賴 3.0.x 生命週期的格在這種 Core 上只核「不記成重複付款、不寄信」，或明列跳過，不算通過。
        $pre_2699_core = ! method_exists( \YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::class, 'notify_paid_after_close' );
        $skipped = [];
        $skip = static function ( string $id, string $why ) use ( &$skipped ): void { $skipped[] = [ 'id' => $id, 'why' => $why ]; echo '[SKIP] ' . $id . ' ' . $why . PHP_EOL; };
        $call = static function ( WP_REST_Request $request ): WP_REST_Response {
            try { return CastFixture::call( $request ); } catch ( \Throwable $error ) { return new WP_REST_Response( [ 'result' => 'uncaught', 'error' => get_class( $error ) . ': ' . $error->getMessage() ], 0 ); }
        };
        $signed = static function ( string $trade ): WP_REST_Request {
            $body = wp_json_encode( [ 'transaction' => [ 'platform_order_id' => 'YS7T1', 'tradeNo' => $trade, 'final_price' => '100', 'status' => 0 ], 'result' => '000' ], JSON_PRESERVE_ZERO_FRACTION );
            $client = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayClient();
            return new WP_REST_Request( $body, [ 'digest' => $client->sign_payload( $body ) ] );
        };
        $unsettled = static fn(): array => array_values( array_filter( CastFixture::$events, static fn( array $e ): bool => 'jkopay_paid_not_settled' === $e['action'] ) );
        // 合併整合：不能入帳的成功款（這張單的付款嘗試）記遲到付款帳本＋訂單事件 jkopay_late_payment。
        $late_events = static fn(): array => array_values( array_filter( CastFixture::$events, static fn( array $e ): bool => 'jkopay_late_payment' === $e['action'] ) );
        $query_events = static fn(): array => array_values( array_filter( CastFixture::$events, static fn( array $e ): bool => 'jkopay_query_paid' === $e['action'] ) );
        $criticals = static fn( string $needle ): array => array_values( array_filter( CastFixture::$logs, static fn( array $l ): bool => 'error' === $l['level'] && 'jkopay_webhook' === ( $l['args'][0] ?? '' ) && str_starts_with( (string) ( $l['args'][1] ?? '' ), 'CRITICAL:' ) && str_contains( (string) ( $l['args'][1] ?? '' ), $needle ) ) );
        $is_ack = static fn( WP_REST_Response $r ): bool => 200 === $r->get_status() && '000' === ( $r->get_data()['result'] ?? null );
        $is_retry = static fn( WP_REST_Response $r ): bool => 500 === $r->get_status() && '999' === ( $r->get_data()['result'] ?? null );
        $action = static fn( WP_REST_Response $r ): string => (string) ( $r->get_data()['action'] ?? '' );
        $notes = static fn(): array => array_values( array_filter( is_array( CastFixture::detail()['notes'] ?? null ) ? CastFixture::detail()['notes'] : [], static fn( mixed $n ): bool => is_array( $n ) && str_starts_with( (string) ( $n['note'] ?? '' ), '重複付款核對：' ) ) );
        $book = static fn(): mixed => CastFixture::detail()['_ys_jkopay_duplicate_payments'] ?? null;
        $paid_key = static fn(): mixed => CastFixture::detail()['_ys_jkopay_paid_trade_no'] ?? null;
        $query_notes = static fn(): array => array_values( array_map( static fn( array $n ): string => (string) $n['note'], array_filter( is_array( CastFixture::detail()['notes'] ?? null ) ? CastFixture::detail()['notes'] : [], static fn( mixed $n ): bool => is_array( $n ) && str_starts_with( (string) ( $n['note'] ?? '' ), '街口查單' ) ) ) );
        $query = static function (): array {
            try { return \YangSheep\Ecommerce\Services\Payment\YSPaymentReconciliationService::reconcile_before_timeout( \YangSheep\Ecommerce\Models\YSOrder::find( 7 ), 'v126_query' ); }
            catch ( \Throwable $error ) { return [ 'uncaught' => get_class( $error ) . ': ' . $error->getMessage() ]; }
        };
        $state = static fn(): array => [ 'status' => CastFixture::$row['status'], 'row' => CastFixture::$row, 'paid' => CastFixture::$paid_transitions, 'effects' => CastFixture::$effect_calls, 'events' => CastFixture::$events, 'mails' => CastFixture::$mails, 'attempts' => CastFixture::$mail_attempts, 'notes' => CastFixture::detail()['notes'] ?? null, 'book' => CastFixture::detail()['_ys_jkopay_duplicate_payments'] ?? null, 'paid_key' => CastFixture::detail()['_ys_jkopay_paid_trade_no'] ?? null, 'logs' => array_map( static fn( array $l ): string => $l['level'] . ' ' . (string) ( $l['args'][1] ?? '' ), CastFixture::$logs ) ];
        // 店家信內容：Core 走範本的欄位；wp_mail 走純文字，主旨要寫明「可能重複付款」、不可有換行。
        $mail_ok = static function ( array $mail, string $original_trade, string $trade = 'T-7', string $amount = '100', string $to = 'owner@synthetic.invalid' ) use ( $core_mail ): bool {
            if ( $core_mail ) {
                return 'core' === ( $mail['via'] ?? null ) && 'admin_payment_received_after_close' === ( $mail['key'] ?? null ) && 7 === ( $mail['order_id'] ?? null )
                    && $trade === ( $mail['extra']['trade_no'] ?? null ) && 'YS7T1' === ( $mail['extra']['merchant_trade_no'] ?? null ) && $amount === ( $mail['extra']['paid_amount'] ?? null )
                    && str_contains( (string) ( $mail['extra']['close_handling'] ?? '' ), '重複付款' ) && str_contains( (string) ( $mail['extra']['close_handling'] ?? '' ), $original_trade )
                    && str_contains( (string) ( $mail['extra']['close_handling'] ?? '' ), '不會自動退款' ) && str_contains( (string) ( $mail['extra']['order_status_label'] ?? '' ), '重複付款' )
                    && str_contains( (string) ( $mail['extra']['admin_order_url'] ?? '' ), 'id=7' );
            }
            $subject = (string) ( $mail['subject'] ?? '' ); $message = (string) ( $mail['message'] ?? '' );
            return 'wp_mail' === ( $mail['via'] ?? null ) && $to === ( $mail['to'] ?? null )
                && str_starts_with( $subject, '[合成商店] ' ) && str_contains( $subject, '訂單 YS7T1' ) && str_contains( $subject, '可能重複付款' ) && 0 === preg_match( '/[\x00-\x1F\x7F]/', $subject )
                && str_contains( $message, '訂單 YS7T1' ) && str_contains( $message, '交易號 ' . $trade . '，金額 ' . $amount ) && str_contains( $message, '交易號 ' . $original_trade )
                && str_contains( $message, '可能是重複付款' ) && str_contains( $message, '不會自動退款' ) && str_contains( $message, 'id=7' );
        };
        $wp_mail_ok = static function ( array $mail, string $original_trade, string $to = 'owner@synthetic.invalid' ): bool {
            $subject = (string) ( $mail['subject'] ?? '' ); $message = (string) ( $mail['message'] ?? '' );
            return 'wp_mail' === ( $mail['via'] ?? null ) && $to === ( $mail['to'] ?? null )
                && str_starts_with( $subject, '[合成商店] ' ) && str_contains( $subject, '訂單 YS7T1' ) && str_contains( $subject, '可能重複付款' ) && 0 === preg_match( '/[\x00-\x1F\x7F]/', $subject )
                && str_contains( $message, '交易號 T-7，金額 100' ) && str_contains( $message, '交易號 ' . $original_trade ) && str_contains( $message, '不會自動退款' );
        };
        // settle：先用 Core 真的付款生命週期把待付款單付清（原付款的閘道與交易號寫進欄位、留下 Core 付款收據），再推到要測的狀態；
        // 不 settle：直接擺欄位（沒有 Core 付款收據，例如店家手動改成已付款的單）。
        $arrange = static function ( string $status, string $gateway, string $trade, array $detail = [ 'paid_amount' => '100' ], bool $settle = true ): void {
            CastFixture::reset( $detail );
            if ( $settle ) {
                $columns = [ 'gateway_id' => $gateway, 'payment_method' => $gateway ] + ( '' !== $trade ? [ 'gateway_trade_no' => $trade ] : [] );
                $setup = \YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService::mark_paid( 7, \YangSheep\Ecommerce\DTOs\YSPaymentDetailDTO::from_legacy_array( [ 'paid_amount' => (float) CastFixture::$row['total'] ] ), 'v126_setup_paid', null, [ 'columns' => $columns ] );
                if ( true !== ( $setup['success'] ?? null ) || 'processing' !== CastFixture::$row['status'] || $gateway !== CastFixture::$row['gateway_id'] || $trade !== CastFixture::$row['gateway_trade_no'] || [] === ( CastFixture::detail()['_ys_payment_effects'] ?? [] ) ) {
                    throw new \RuntimeException( 'HARNESS setup payment failed: ' . json_encode( [ $setup, CastFixture::$row ], JSON_UNESCAPED_UNICODE ) );
                }
                CastFixture::$paid_transitions = CastFixture::$effect_calls = CastFixture::$transition_attempts = 0;
                CastFixture::$events = CastFixture::$logs = CastFixture::$actions = CastFixture::$mails = [];
            } else {
                CastFixture::$row['gateway_id'] = CastFixture::$row['payment_method'] = $gateway; CastFixture::$row['gateway_trade_no'] = $trade;
            }
            CastFixture::$row['status'] = $status;
        };

        // ── 已付款訂單（處理中、已出貨、完成；原付款有 Core 收據→Core 依 success_guard 回 STALE）三種重複付款：兩筆備註＋店家信一封；重送不重複 ──
        $cases = [ 'other-gateway' => [ 'ys_ec_ecpay', 'EC-1' ], 'other-gateway-no-trade' => [ 'ys_ec_bacs', '' ], 'other-trade' => [ 'ys_ec_jkopay', 'T-OTHER' ] ];
        foreach ( [ 'processing', 'shipped', 'completed' ] as $status ) {
            foreach ( $cases as $case => [ $gateway, $trade ] ) {
                $arrange( $status, $gateway, $trade ); $request = CastFixture::callback();
                $first = $call( $request ); $after_first = $notes(); $mails_first = count( CastFixture::$mails );
                $original_trade = '' !== $trade ? $trade : '未記錄';
                CastFixture::check( 'DUP-TWO-NOTES', $status . ' ' . $case . ': first duplicate success writes the original payment note and the JKO payment note (trade + amount)',
                    $is_ack( $first ) && 'recorded_duplicate' === $action( $first ) && 2 === count( $after_first )
                    && str_contains( (string) $after_first[0]['note'], '「' . $gateway . '」' ) && str_contains( (string) $after_first[0]['note'], '交易號 ' . $original_trade ) && str_contains( (string) $after_first[0]['note'], '金額 100' )
                    && str_contains( (string) $after_first[1]['note'], '街口' ) && str_contains( (string) $after_first[1]['note'], '交易號 T-7' ) && str_contains( (string) $after_first[1]['note'], '金額 100' ) && str_contains( (string) $after_first[1]['note'], '不會自動退款' )
                    && $status === CastFixture::$row['status'] && $gateway === CastFixture::$row['gateway_id'] && $gateway === CastFixture::$row['payment_method'] && $trade === CastFixture::$row['gateway_trade_no']
                    && 0 === CastFixture::$paid_transitions && 0 === CastFixture::$effect_calls && [] === $unsettled(), [ 'data' => $first->get_data() ] + $state() );
                CastFixture::check( 'DUP-ONE-MAIL', $status . ' ' . $case . ': one store mail (' . ( $core_mail ? 'Core central admin notice' : 'wp_mail fallback' ) . ') with both payments',
                    1 === $mails_first && 1 === CastFixture::$mail_attempts && $mail_ok( CastFixture::$mails[0] ?? [], $original_trade ), [ 'mails' => CastFixture::$mails ] );
                $second = $call( $request ); $third = $call( $request ); $entries = $book();
                CastFixture::check( 'DUP-RESEND-ONCE', $status . ' ' . $case . ': resends ACK without another note, mail or CRITICAL; the paid-trade record is not written for a duplicate',
                    $is_ack( $second ) && $is_ack( $third ) && 'recorded_duplicate' === $action( $third ) && 2 === count( $notes() ) && 1 === count( CastFixture::$mails ) && 1 === CastFixture::$mail_attempts
                    && is_array( $entries ) && 1 === count( $entries ) && is_string( array_values( $entries )[0]['notified_at'] ?? null )
                    && 1 === count( $criticals( '重複付款' ) ) && 0 === CastFixture::$paid_transitions && [] === $unsettled() && null === $paid_key(), [ 'second' => $second->get_data(), 'third' => $third->get_data() ] + $state() );
            }
        }

        // 原付款金額取付款明細的實付金額；沒有時用訂單金額。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1', [ 'paid_amount' => 120 ], false ); $call( CastFixture::callback() ); $seen = $notes();
        CastFixture::check( 'DUP-ORIGINAL-AMOUNT', 'original payment note uses the recorded paid amount when present', 2 === count( $seen ) && str_contains( (string) $seen[0]['note'], '金額 120' ), $state() );
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1', [], false ); CastFixture::$row['total'] = '135'; $call( CastFixture::callback( 0, true, '135' ) ); $seen = $notes();
        CastFixture::check( 'DUP-ORIGINAL-TOTAL', 'original payment note falls back to the order total', 2 === count( $seen ) && str_contains( (string) $seen[0]['note'], '金額 135' ) && str_contains( (string) $seen[1]['note'], '金額 135' ), $state() );

        // 同一張單第二筆不同的街口交易：另記兩筆、另寄一封（冪等鍵是交易，不是訂單）。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); $call( CastFixture::callback() ); $second = $call( $signed( 'T-8' ) ); $entries = $book();
        $second_mail = CastFixture::$mails[1] ?? [];
        CastFixture::check( 'DUP-SECOND-TRADE', 'a second different JKO trade on the same order is recorded and mailed separately', $is_ack( $second ) && 4 === count( $notes() ) && 2 === count( CastFixture::$mails )
            && is_array( $entries ) && 2 === count( $entries ) && ( $core_mail ? 'T-8' === ( $second_mail['extra']['trade_no'] ?? null ) : str_contains( (string) ( $second_mail['message'] ?? '' ), '交易號 T-8，金額 100' ) ), $state() );

        // 寫不進去：回 500 讓街口重送，不寄信；重送時記兩筆、寄一封。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); $request = CastFixture::callback();
        $wpdb->race_update = static function ( array $detail ): ?bool { global $wpdb; if ( ! isset( $detail['_ys_jkopay_duplicate_payments'] ) ) { return null; } $wpdb->query_errors = 20; return true; };
        $first = $call( $request ); $notes_first = count( $notes() ); $mails_first = count( CastFixture::$mails ); $wpdb->query_errors = 0; $second = $call( $request );
        CastFixture::check( 'DUP-WRITE-FAIL-RETRY', 'duplicate notes that cannot be written answer 500/999 with no mail; the resend records and mails once', $is_retry( $first ) && 0 === $notes_first && 0 === $mails_first
            && 1 === count( $criticals( '備註寫不進去' ) ) && [] === $criticals( '可能未寄' )
            && $is_ack( $second ) && 'recorded_duplicate' === $action( $second ) && 2 === count( $notes() ) && 1 === count( CastFixture::$mails ), [ 'first' => $first->get_data(), 'second' => $second->get_data() ] + $state() );

        // 並行：另一個請求先把同一筆寫進去（含已通知，記號是它自己的）——這一方 CAS 落敗後重讀到已記錄，不再加備註、不寄信。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' );
        $wpdb->race_update = static function ( array $detail ): ?bool {
            global $wpdb; if ( ! is_array( $detail['_ys_jkopay_duplicate_payments'] ?? null ) ) { return null; }
            foreach ( $detail['_ys_jkopay_duplicate_payments'] as &$winner ) { $winner['recorded_by'] = $winner['notified_by'] = 'other-request'; } unset( $winner );
            $wpdb->value = wp_json_encode( $detail ); return true;
        };
        $response = $call( CastFixture::callback() ); $entries = $book();
        CastFixture::check( 'DUP-CONCURRENT-ONCE', 'a concurrent winner already recorded the same trade: no extra notes and no mail from the loser', $is_ack( $response ) && 'recorded_duplicate' === $action( $response )
            && 2 === count( $notes() ) && 0 === count( CastFixture::$mails ) && 0 === CastFixture::$mail_attempts && is_array( $entries ) && 1 === count( $entries ), [ 'data' => $response->get_data() ] + $state() );

        // 結果不確定、磁碟上是另一個真的請求（同一筆交易）的紀錄：A 的 CAS 已送出、讀回前 B 取代成自己的紀錄並寄信；
        // A 讀回記號不是自己的→不寄、回 500；全程一封；之後重送也不寄。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); $request = CastFixture::callback(); $depth = 0; $competitor = null;
        $wpdb->advance_after_update = static function ( array $stored ) use ( &$depth, &$competitor, $request, $call ): ?array {
            if ( $depth > 0 || ! isset( $stored['_ys_jkopay_duplicate_payments'] ) ) { return null; }
            ++$depth;
            unset( $stored['_ys_jkopay_duplicate_payments'] );
            $kept = array_values( array_filter( $stored['notes'] ?? [], static fn( mixed $n ): bool => ! ( is_array( $n ) && str_starts_with( (string) ( $n['note'] ?? '' ), '重複付款核對：' ) ) ) );
            if ( [] === $kept ) { unset( $stored['notes'] ); } else { $stored['notes'] = $kept; }
            global $wpdb; $wpdb->value = wp_json_encode( $stored );
            $competitor = $call( $request );
            --$depth;
            return CastFixture::detail();
        };
        $first = $call( $request ); $mails_after = count( CastFixture::$mails ); $entries = $book(); $third = $call( $request );
        CastFixture::check( 'DUP-TOKEN-REAL-COMPETITOR', 'uncertain write whose readback shows a real competing request entry: the loser does not mail; exactly one mail overall; resend adds nothing',
            $competitor instanceof WP_REST_Response && $is_ack( $competitor ) && 'recorded_duplicate' === $action( $competitor ) && $is_retry( $first ) && 1 === $mails_after
            && is_array( $entries ) && 1 === count( $entries ) && 2 === count( $notes() ) && $is_ack( $third ) && 1 === count( CastFixture::$mails ) && 1 === CastFixture::$mail_attempts,
            [ 'first' => $first->get_data(), 'competitor' => $competitor instanceof WP_REST_Response ? $competitor->get_data() : null, 'third' => $third->get_data() ] + $state() );

        // CAS 已贏、讀回前別的 writer 推進了別的鍵（Core 回結果不確定）：重讀這筆紀錄記號是我們的＝寫成，信照寄一封；重送不再寄。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' );
        $wpdb->advance_after_update = static function ( array $stored ): ?array { if ( ! isset( $stored['_ys_jkopay_duplicate_payments'] ) ) { return null; } $stored['_post_cas_foreign'] = 'committed'; return $stored; };
        $request = CastFixture::callback(); $first = $call( $request ); $mails_first = count( CastFixture::$mails ); $second = $call( $request );
        CastFixture::check( 'DUP-READBACK-ADVANCED', 'a won CAS whose readback advanced elsewhere still counts as recorded: one mail, no resend mail', null === $wpdb->advance_after_update && $is_ack( $first ) && 'recorded_duplicate' === $action( $first )
            && 1 === $mails_first && $is_ack( $second ) && 1 === count( CastFixture::$mails ) && 2 === count( $notes() ) && 'committed' === ( CastFixture::detail()['_post_cas_foreign'] ?? null ), [ 'first' => $first->get_data(), 'second' => $second->get_data() ] + $state() );

        // CAS 已贏、Core 讀回時丟例外：這次自己重讀，記號是我們的＝寫成，信寄一封、回 200；重送不再寄。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' );
        $wpdb->advance_after_update = static function ( array $stored ): ?array { if ( ! isset( $stored['_ys_jkopay_duplicate_payments'] ) ) { return null; } global $wpdb; $wpdb->throw_reads = 1; $stored['_post_cas_foreign'] = 'committed'; return $stored; };
        $request = CastFixture::callback(); $first = $call( $request ); $mails_first = count( CastFixture::$mails ); $second = $call( $request );
        CastFixture::check( 'DUP-READBACK-THROW-OURS', 'a won CAS whose Core readback throws is re-read by the recorder: our own entry mails once and ACKs; the resend does not mail again',
            null === $wpdb->advance_after_update && $is_ack( $first ) && 'recorded_duplicate' === $action( $first ) && 1 === $mails_first && $is_ack( $second ) && 1 === count( CastFixture::$mails ) && 1 === CastFixture::$mail_attempts
            && 2 === count( $notes() ) && [] === $criticals( '處理未完成' ), [ 'first' => $first->get_data(), 'first_status' => $first->get_status(), 'second' => $second->get_data() ] + $state() );

        // CAS 已贏、讀回也讀不到（最多一次）：回 500、不寄；CRITICAL 要寫清楚「備註可能已寫入、店家信可能未寄」，不能說寫不進去；重送看到已認領也不寄。
        foreach ( [ 'readback-mismatch' => false, 'core-readback-throws' => true ] as $variant => $core_throws ) {
            $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' );
            $wpdb->advance_after_update = static function ( array $stored ) use ( $core_throws ): ?array {
                if ( ! isset( $stored['_ys_jkopay_duplicate_payments'] ) ) { return null; }
                global $wpdb; if ( $core_throws ) { $wpdb->throw_reads = 1; }
                CastFixture::$find_throws = 1; $stored['_post_cas_foreign'] = 'committed'; return $stored;
            };
            $request = CastFixture::callback(); $first = $call( $request ); $second = $call( $request ); $uncertain = $criticals( '店家信可能未寄' );
            CastFixture::check( 'DUP-READBACK-UNKNOWN-AT-MOST-ONCE', $variant . ': a won CAS whose readback cannot be read answers 500 without mail and logs that the notes may exist and the store mail may be missing; the resend ACKs without mail',
                $is_retry( $first ) && 1 === count( $uncertain ) && str_contains( (string) ( $uncertain[0]['args'][1] ?? '' ), '備註可能已寫入' )
                && [] === $criticals( '備註寫不進去' ) && [] === $criticals( '處理未完成' ) && $is_ack( $second ) && 'recorded_duplicate' === $action( $second )
                && 0 === CastFixture::$mail_attempts && 2 === count( $notes() ), [ 'first' => $first->get_data(), 'second' => $second->get_data() ] + $state() );
        }

        // 讀回時這筆紀錄已被改掉（不是我們寫的樣子）：不算寫成，不寄信、回 500。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' );
        $wpdb->advance_after_update = static function ( array $stored ): ?array { if ( ! is_array( $stored['_ys_jkopay_duplicate_payments'] ?? null ) ) { return null; } foreach ( $stored['_ys_jkopay_duplicate_payments'] as &$foreign ) { $foreign['notified_by'] = 'other-writer'; } unset( $foreign ); return $stored; };
        $first = $call( CastFixture::callback() );
        CastFixture::check( 'DUP-ADVANCED-OWN-ENTRY-CHANGED', 'a readback where our own entry no longer matches is not treated as recorded: 500 and no mail', $is_retry( $first ) && 0 === count( CastFixture::$mails ) && 0 === CastFixture::$mail_attempts, [ 'first' => $first->get_data() ] + $state() );

        // 寄信丟例外：已認領，不補寄（同一請求內也不重試）；備註照留、CRITICAL 一筆。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); CastFixture::$mail_throw = true; $request = CastFixture::callback(); $first = $call( $request );
        CastFixture::$mail_throw = false; $second = $call( $request );
        CastFixture::check( 'DUP-MAIL-FAIL-NO-RESEND', 'a mail failure after the claim is logged as CRITICAL and never re-sent; notes stay', $is_ack( $first ) && $is_ack( $second ) && 2 === count( $notes() ) && 0 === count( CastFixture::$mails )
            && 1 === CastFixture::$mail_attempts && 1 === count( $criticals( '店家信沒有寄出' ) ), $state() );

        // 寄信回 false：記 CRITICAL，已認領不補寄（同一請求內也不重試）。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); CastFixture::$mail_false = true; $request = CastFixture::callback(); $first = $call( $request );
        CastFixture::$mail_false = false; $second = $call( $request );
        CastFixture::check( 'DUP-MAIL-FALSE-NO-RESEND', 'a mailer that returns false is logged as CRITICAL once and never retried, neither in the request nor on resend',
            $is_ack( $first ) && $is_ack( $second ) && 1 === CastFixture::$mail_attempts && [] === CastFixture::$mails && 1 === count( $criticals( '店家信沒有寄出' ) ) && 2 === count( $notes() ),
            [ 'first' => $first->get_data(), 'second' => $second->get_data() ] + $state() );

        // Core 範本不在：改用 wp_mail 寄一封給店家信箱（主旨寫明可能重複付款），已認領；範本回來後的重送也不再寄。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); CastFixture::$templates = []; $request = CastFixture::callback(); $first = $call( $request ); $entries = $book();
        $first_entry = is_array( $entries ) && 1 === count( $entries ) ? array_values( $entries )[0] : null;
        CastFixture::$templates = [ 'admin_payment_received_after_close' ]; $second = $call( $request );
        CastFixture::check( 'DUP-NO-TEMPLATE-WPMAIL', 'without the Core template the store mail falls back to wp_mail with an accurate subject, claimed once; resends do not mail again',
            $is_ack( $first ) && is_string( $first_entry['notified_at'] ?? null ) && $is_ack( $second ) && 1 === count( CastFixture::$mails ) && 1 === CastFixture::$mail_attempts && $wp_mail_ok( CastFixture::$mails[0] ?? [], 'EC-1' )
            && 2 === count( $notes() ) && [] === $criticals( '無法寄出' ), $state() );

        // wp_mail 收件人：YS CART 店家信箱優先，沒設定才用站台管理員信箱；主旨裡的站名、訂單編號拿掉控制字元。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); CastFixture::$templates = []; CastFixture::$store_email = 'shop@synthetic.invalid'; CastFixture::$options['blogname'] = "合成\r\n商店"; $call( CastFixture::callback() );
        $mail = CastFixture::$mails[0] ?? [];
        CastFixture::check( 'DUP-WPMAIL-RECIPIENT', 'wp_mail goes to the YS CART store email when configured and the subject carries no control characters',
            1 === count( CastFixture::$mails ) && 'shop@synthetic.invalid' === ( $mail['to'] ?? null ) && 0 === preg_match( '/[\x00-\x1F\x7F]/', (string) ( $mail['subject'] ?? '' ) ) && str_contains( (string) ( $mail['subject'] ?? '' ), '可能重複付款' ), $state() );
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); CastFixture::$templates = []; CastFixture::$store_email = '  '; $call( CastFixture::callback() );
        CastFixture::check( 'DUP-WPMAIL-RECIPIENT', 'a blank YS CART store email falls back to the site admin email', 1 === count( CastFixture::$mails ) && 'owner@synthetic.invalid' === ( CastFixture::$mails[0]['to'] ?? null ), $state() );

        // 寄不了信（沒有 Core 店家信、也沒有收件信箱）：備註照寫、不認領、CRITICAL 一筆；之後的重送不再寫、不再記；有收件信箱後的重送補寄一封。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' ); CastFixture::$templates = []; CastFixture::$store_email = ''; CastFixture::$options['admin_email'] = ''; $request = CastFixture::callback();
        $first = $call( $request ); $second = $call( $request ); $third = $call( $request ); $entries = $book(); $entry = is_array( $entries ) && 1 === count( $entries ) ? array_values( $entries )[0] : null;
        CastFixture::check( 'DUP-NO-MAILER-RESEND-QUIET', 'while no store mail can be sent, resends ACK without rewriting or repeating CRITICAL logs',
            $is_ack( $first ) && $is_ack( $second ) && $is_ack( $third ) && 2 === count( $notes() ) && is_array( $entry ) && array_key_exists( 'notified_at', $entry ) && null === $entry['notified_at']
            && 1 === count( $criticals( '無法寄出' ) ) && 1 === count( $criticals( '其他付款收款' ) ) && 0 === CastFixture::$mail_attempts,
            [ 'first' => $first->get_data(), 'second' => $second->get_data(), 'third' => $third->get_data() ] + $state() );
        CastFixture::$options['admin_email'] = 'owner@synthetic.invalid'; $fourth = $call( $request ); $fifth = $call( $request );
        CastFixture::check( 'DUP-NO-MAILER-LATER-MAIL', 'once a store mail can be sent, the next resend mails exactly once without another note',
            $is_ack( $fourth ) && $is_ack( $fifth ) && 1 === count( CastFixture::$mails ) && 1 === CastFixture::$mail_attempts && $wp_mail_ok( CastFixture::$mails[0] ?? [], 'EC-1' ) && 2 === count( $notes() ), $state() );

        // 關單（先前收過款）交給 Core：外掛不自寫備註、不自寄信，照原本留未入帳紀錄。
        // 合併整合：未入帳紀錄改成遲到付款帳本＋訂單事件 jkopay_late_payment（原因：訂單目前的狀態不能入帳）。
        // 先前收過款的單有付款時間；YS CART 3.0.4 起靠它分辨這是重複付款，訂單不恢復。
        // 原付款的交易編號在付款明細也有一份（金流入帳時兩邊都寫）：YS CART 3.0.5 只拿付款明細那一份分辨是不是同一筆重送，3.0.6 起兩份都看。
        $arrange( 'cancelled', 'ys_ec_ecpay', 'EC-1', [ 'paid_amount' => '100', 'trade_no' => 'EC-1', 'gateway_trade_no' => 'EC-1' ] ); CastFixture::$row['paid_at'] = '2026-12-06 03:20:00'; $response = $call( CastFixture::callback() ); $late = $late_events();
        CastFixture::check( 'DUP-CLOSED-TO-CORE', 'a closed order is left to Core: no add-on duplicate notes or mail, the late-payment record remains', $is_ack( $response ) && 'payment_held' === $action( $response ) && 0 === count( $notes() ) && 0 === count( CastFixture::$mails )
            && null === $book() && 1 === count( $late ) && 'lifecycle_rejected' === ( $late[0]['data']['reason'] ?? null ) && 'T-7' === ( $late[0]['data']['trade_no'] ?? null )
            && 0 === CastFixture::$paid_transitions && 'cancelled' === CastFixture::$row['status'] && [] === CastFixture::$restored, [ 'data' => $response->get_data() ] + $state() );

        // 已付款（有 Core 收據）、同一個街口交易號：不是重複付款，Core 冪等收下。
        foreach ( [ 'processing', 'completed' ] as $status ) {
            $arrange( $status, 'ys_ec_jkopay', 'T-7' ); $response = $call( CastFixture::callback() );
            // 2.69.9 以前的 Core 對這張單判 stale 或禁止轉換，外掛照原本留未入帳事件；不記成重複付款這點兩種 Core 都要成立。
            CastFixture::check( 'DUP-SAME-TRADE-NOT-DUPLICATE', $status . ': an order paid by this same JKO trade is not a duplicate payment', $is_ack( $response ) && 'recorded_duplicate' !== $action( $response ) && 0 === count( $notes() ) && 0 === count( CastFixture::$mails )
                && null === $book() && ( $pre_2699_core || [] === $unsettled() ) && 0 === CastFixture::$paid_transitions && 0 === CastFixture::$mail_attempts, [ 'data' => $response->get_data() ] + $state() );
        }

        // 已出貨、完成但沒有 Core 付款收據（例如店家手動改成已付款）：Core 回可重試；success_guard 一定擋，這筆不會入帳——一樣記兩筆、寄一封，不讓街口一直重送。
        foreach ( [ 'shipped', 'completed' ] as $status ) {
            $arrange( $status, 'ys_ec_bacs', '', [ 'paid_amount' => '100' ], false ); $request = CastFixture::callback(); $first = $call( $request ); $second = $call( $request );
            CastFixture::check( 'DUP-NO-CORE-RECEIPT', $status . ' without a Core paid receipt: the duplicate is recorded once and mailed once instead of endless 500', $is_ack( $first ) && 'recorded_duplicate' === $action( $first ) && $is_ack( $second )
                && 2 === count( $notes() ) && 1 === count( CastFixture::$mails ) && $status === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions && [] === $unsettled(), [ 'first' => $first->get_data(), 'second' => $second->get_data() ] + $state() );
        }

        // 可重試分支不誤判：店家手動改成已付款、付款方式仍是街口、沒有 Core 收據；交易號空或就是這一筆 → 不是重複付款（不寫備註、不寄信）。
        foreach ( [ 'processing|', 'shipped|', 'completed|', 'shipped|T-7', 'completed|T-7' ] as $spec ) {
            [ $status, $bound ] = explode( '|', $spec );
            $arrange( $status, 'ys_ec_jkopay', $bound, [ 'paid_amount' => '100' ], false ); $request = CastFixture::callback(); $first = $call( $request ); $second = $call( $request );
            CastFixture::check( 'DUP-RETRYABLE-NOT-DUPLICATE', $status . ' bound=' . ( '' === $bound ? 'empty' : $bound ) . ': a JKO-paid order without a Core receipt is not a duplicate payment (no notes, no mail)',
                'recorded_duplicate' !== $action( $first ) && 'recorded_duplicate' !== $action( $second ) && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts && [] === CastFixture::$mails,
                [ 'first' => $first->get_data(), 'first_status' => $first->get_status(), 'second' => $second->get_data() ] + $state() );
        }
        // 未付款（顧客已換成別的付款方式）而 Core 暫時錯誤回可重試：不是重複付款，回 500 讓街口重送；重送時照常入帳。
        $arrange( 'pending', 'ys_ec_ecpay', '', [ 'paid_amount' => '100' ], false ); CastFixture::$transition_errors = 1; $request = CastFixture::callback();
        $first = $call( $request ); $notes_first = count( $notes() ); $second = $call( $request );
        // 2.69.9 以前的 Core 自己判這筆舊付款嘗試 stale、不入帳（外掛留未入帳事件）；不記成重複付款這點兩種 Core 都要成立。
        CastFixture::check( 'DUP-PENDING-RETRYABLE-NOT-DUPLICATE', 'an unpaid order switched to another method whose Core transition errs is ' . ( $pre_2699_core ? 'not recorded as duplicate (this Core does not settle it)' : 'retried, then settled; never recorded as duplicate' ),
            ( $pre_2699_core ? 'recorded_duplicate' !== $action( $first ) && $is_ack( $second ) && 'recorded_duplicate' !== $action( $second )
                : $is_retry( $first ) && $is_ack( $second ) && 'mark_paid' === $action( $second ) && 1 === CastFixture::$paid_transitions )
            && 0 === $notes_first && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts, [ 'first' => $first->get_data(), 'second' => $second->get_data() ] + $state() );
        // 付款方式欄位空白（success_guard 視同街口）→ 一致：不是重複付款。
        $arrange( 'shipped', '', '', [ 'paid_amount' => '100' ], false ); $request = CastFixture::callback(); $first = $call( $request );
        CastFixture::check( 'DUP-BLANK-GATEWAY-NOT-DUPLICATE', 'a paid order with blank gateway columns follows success_guard: not recorded as duplicate',
            'recorded_duplicate' !== $action( $first ) && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts, [ 'first' => $first->get_data(), 'first_status' => $first->get_status() ] + $state() );

        // 待付款單交易號欄位殘留舊的街口交易號 T-OLD（舊版建單寫入）：T-7 入帳後欄位仍是 T-OLD（Core 只寫一次），
        // 入帳那一句 CAS 同時記下 T-7；之後同一筆 T-7 重送（含已出貨後）照常收下，不算重複付款、不寄信。另一筆 T-8 仍是重複付款。
        foreach ( [ 'pending', 'offline_payment' ] as $start ) {
            CastFixture::reset( [ 'paid_amount' => '100', '_ys_jkopay_trade_no' => 'T-OLD' ] ); CastFixture::$row['status'] = $start; CastFixture::$row['gateway_trade_no'] = 'T-OLD';
            $request = CastFixture::callback(); $settle = $call( $request ); $after_settle = [ 'status' => CastFixture::$row['status'], 'column' => CastFixture::$row['gateway_trade_no'], 'paid_key' => $paid_key() ];
            if ( $pre_2699_core ) {
                // 這種 Core 不讓殘留舊交易號的單入帳（Core 自己判 stale），沒有「入帳後同一筆重送」可測；只核沒有記成重複付款、沒有記下交易號。
                $second = $call( $request );
                CastFixture::check( 'DUP-STALE-BOUND-SAME-TRADE', $start . ': this Core does not settle a stale-bound order; the success and its resend are not recorded as duplicate and no paid trade is recorded',
                    $is_ack( $settle ) && $is_ack( $second ) && 'recorded_duplicate' !== $action( $settle ) && 'recorded_duplicate' !== $action( $second ) && $start === CastFixture::$row['status']
                    && null === $paid_key() && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts, [ 'settle' => $settle->get_data(), 'second' => $second->get_data() ] + $state() );
                $skip( 'DUP-STALE-BOUND-SAME-TRADE', $start . ' after shipping: needs a settled stale-bound order (Core 2.69.9+)' );
                $skip( 'DUP-STALE-BOUND-OTHER-TRADE', $start . ': needs a settled stale-bound order (Core 2.69.9+)' );
                continue;
            }
            $second = $call( $request ); $third = $call( $request );
            CastFixture::check( 'DUP-STALE-BOUND-SAME-TRADE', $start . ': with a stale bound trade, the settling trade is recorded with the payment and its resends are accepted, not recorded as duplicate',
                $is_ack( $settle ) && 'mark_paid' === $action( $settle ) && [ 'status' => 'processing', 'column' => 'T-OLD', 'paid_key' => 'T-7' ] === $after_settle
                && $is_ack( $second ) && $is_ack( $third ) && 'recorded_duplicate' !== $action( $second ) && 'recorded_duplicate' !== $action( $third )
                && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts && [] === $unsettled() && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls,
                [ 'settle' => $settle->get_data(), 'after_settle' => $after_settle, 'second' => $second->get_data(), 'third' => $third->get_data() ] + $state() );
            CastFixture::$row['status'] = 'shipped'; $shipped = $call( $request );
            CastFixture::check( 'DUP-STALE-BOUND-SAME-TRADE', $start . ': after shipping, the same trade resend is still not a duplicate payment',
                $is_ack( $shipped ) && 'recorded_duplicate' !== $action( $shipped ) && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts && 'shipped' === CastFixture::$row['status'] && [] === $unsettled(),
                [ 'shipped' => $shipped->get_data() ] + $state() );
            $other = $call( $signed( 'T-8' ) );
            CastFixture::check( 'DUP-STALE-BOUND-OTHER-TRADE', $start . ': another JKO trade on the same order is still a duplicate payment (two notes, one mail) naming the settled trade as the original, and does not replace the recorded trade',
                $is_ack( $other ) && 'recorded_duplicate' === $action( $other ) && 2 === count( $notes() ) && 1 === count( CastFixture::$mails ) && 'T-7' === $paid_key()
                && str_contains( (string) ( $notes()[0]['note'] ?? '' ), '交易號 T-7' ) && str_contains( (string) ( $notes()[1]['note'] ?? '' ), '交易號 T-8' ), [ 'other' => $other->get_data() ] + $state() );
        }

        // 殘留舊交易號的單入帳後，同一筆重送時 Core 回可重試（已出貨，但目前嘗試沒有付款收據）：紀錄器也要認出同一筆，不記成重複付款。
        if ( $pre_2699_core ) {
            $skip( 'DUP-STALE-BOUND-RETRYABLE-NOT-DUPLICATE', 'needs a settled stale-bound order (Core 2.69.9+)' );
        } else {
            CastFixture::reset( [ 'paid_amount' => '100', '_ys_jkopay_trade_no' => 'T-OLD' ] ); CastFixture::$row['gateway_trade_no'] = 'T-OLD';
            $request = CastFixture::callback(); $settle = $call( $request );
            $detail = CastFixture::detail(); unset( $detail['_ys_payment_effects'] ); $wpdb->value = wp_json_encode( $detail ); CastFixture::$row['status'] = 'shipped';
            $resend = $call( $request );
            CastFixture::check( 'DUP-STALE-BOUND-RETRYABLE-NOT-DUPLICATE', 'a settled stale-bound order whose same-trade resend gets a retryable Core answer is not recorded as duplicate by the recorder either',
                $is_ack( $settle ) && 'T-7' === $paid_key() && 'recorded_duplicate' !== $action( $resend ) && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts,
                [ 'settle' => $settle->get_data(), 'resend' => $resend->get_data(), 'resend_status' => $resend->get_status() ] + $state() );
        }

        // 殘留舊交易號的單由 T-7 入帳後，又收到舊交易號 T-OLD 的成功款（真的第二筆付款）：交易號欄位雖然還是 T-OLD，
        // 已記下入帳的是 T-7，這筆不得靜默收下——走重複付款（兩筆備註、店家信一封、不自動退款），也不得改掉已記下的 T-7。
        foreach ( [ 'plain' => [ 'paid_amount' => '100' ], 'legacy-meta' => [ 'paid_amount' => '100', '_ys_jkopay_trade_no' => 'T-OLD' ] ] as $variant => $detail ) {
            if ( $pre_2699_core ) {
                $skip( 'DUP-SETTLED-OTHER-TRADE-NOT-SWALLOWED', $variant . ': needs a settled stale-bound order (Core 2.69.9+)' );
                continue;
            }
            CastFixture::reset( $detail ); CastFixture::$row['gateway_trade_no'] = 'T-OLD';
            $settle = $call( CastFixture::callback() );
            $old = $call( $signed( 'T-OLD' ) ); $old_again = $call( $signed( 'T-OLD' ) ); $mails_after_old = count( CastFixture::$mails ); $seen = $notes();
            $resend = $call( CastFixture::callback() );
            CastFixture::check( 'DUP-SETTLED-OTHER-TRADE-NOT-SWALLOWED', $variant . ': an old-trade success after the order settled with T-7 is recorded as duplicate (two notes, one mail), keeps T-7 as the paid trade, and the T-7 resend is still accepted',
                $is_ack( $settle ) && 'mark_paid' === $action( $settle )
                && $is_ack( $old ) && 'recorded_duplicate' === $action( $old ) && $is_ack( $old_again ) && 'recorded_duplicate' === $action( $old_again )
                && 2 === count( $seen ) && str_contains( (string) ( $seen[0]['note'] ?? '' ), '交易號 T-7' ) && str_contains( (string) ( $seen[1]['note'] ?? '' ), '交易號 T-OLD' )
                && 1 === $mails_after_old && $mail_ok( CastFixture::$mails[0] ?? [], 'T-7', 'T-OLD' )
                && 'T-7' === $paid_key() && 'T-OLD' === CastFixture::$row['gateway_trade_no'] && 'processing' === CastFixture::$row['status'] && 1 === CastFixture::$paid_transitions && [] === $unsettled()
                && $is_ack( $resend ) && 'recorded_duplicate' !== $action( $resend ) && 1 === count( CastFixture::$mails ) && 1 === CastFixture::$mail_attempts && 2 === count( $notes() ),
                [ 'settle' => $settle->get_data(), 'old' => $old->get_data(), 'old_again' => $old_again->get_data(), 'resend' => $resend->get_data() ] + $state() );
        }

        // 已記下入帳交易號 T-7、交易號欄位卻是空的街口單：別筆 T-8 不得因欄位空白被靜默收下，走重複付款；T-7 重送照常收下。
        $arrange( 'processing', 'ys_ec_jkopay', '', [ 'paid_amount' => '100', '_ys_jkopay_paid_trade_no' => 'T-7' ] );
        $other = $call( $signed( 'T-8' ) ); $mails_after_other = count( CastFixture::$mails ); $seen = $notes(); $same = $call( CastFixture::callback() );
        CastFixture::check( 'DUP-SETTLED-TRADE-BLANK-COLUMN', 'a JKO order with a recorded paid trade and a blank trade column: another trade is recorded as duplicate, the recorded trade stays and its resend is not a duplicate',
            $is_ack( $other ) && 'recorded_duplicate' === $action( $other ) && 2 === count( $seen ) && str_contains( (string) ( $seen[0]['note'] ?? '' ), '交易號 T-7' ) && str_contains( (string) ( $seen[1]['note'] ?? '' ), '交易號 T-8' )
            && 1 === $mails_after_other && $mail_ok( CastFixture::$mails[0] ?? [], 'T-7', 'T-8' ) && 'T-7' === $paid_key() && 0 === CastFixture::$paid_transitions
            && $is_ack( $same ) && 'recorded_duplicate' !== $action( $same ) && 1 === count( CastFixture::$mails ) && 2 === count( $notes() ),
            [ 'other' => $other->get_data(), 'same' => $same->get_data() ] + $state() );

        // 查單（主動查詢）入帳：Core 這條路只收外掛給的付款明細（不收自訂欄位），外掛在同一次寫入留一筆查單入帳備註記下交易號；
        // 之後同一筆 T-7 的通知（含已出貨後）不是重複付款；別筆 T-8、舊交易號 T-OLD 仍走重複付款，原付款寫 T-7。
        foreach ( [ 'plain' => [ 'paid_amount' => '100' ], 'legacy-meta' => [ 'paid_amount' => '100', '_ys_jkopay_trade_no' => 'T-OLD' ] ] as $variant => $detail ) {
            CastFixture::reset( $detail ); CastFixture::$row['gateway_trade_no'] = 'T-OLD';
            $queried = $query(); $after_query = [ 'status' => CastFixture::$row['status'], 'paid' => CastFixture::$paid_transitions, 'query_notes' => $query_notes(), 'paid_key' => $paid_key() ];
            $same = $call( CastFixture::callback() ); $same_again = $call( CastFixture::callback() );
            // 2.61.7 的 Core 冪等收下時不把訂單列交給守衛，已付款單的重送一律判 stale，外掛照原本留未入帳事件；不記成重複付款這點兩種 Core 都要成立。
            CastFixture::check( 'DUP-QUERY-SETTLED-SAME-TRADE', $variant . ': a query-settled order records the paid trade in the same write; the same trade notification is accepted, not recorded as duplicate',
                true === ( $queried['handled'] ?? null ) && [ 'status' => 'processing', 'paid' => 1, 'query_notes' => [ '街口查單確認付款成功並入帳（交易號 T-7）' ], 'paid_key' => null ] === $after_query
                && $is_ack( $same ) && 'recorded_duplicate' !== $action( $same ) && $is_ack( $same_again ) && 'recorded_duplicate' !== $action( $same_again )
                && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts && ( $pre_2699_core || [] === $unsettled() ) && 1 === CastFixture::$paid_transitions,
                [ 'queried' => $queried, 'after_query' => $after_query, 'same' => $same->get_data(), 'same_again' => $same_again->get_data() ] + $state() );
            CastFixture::$row['status'] = 'shipped'; $shipped = $call( CastFixture::callback() );
            // 2.69.9 以前的 Core 不收已出貨單的重送（禁止轉換），外掛照原本留未入帳事件；不記成重複付款這點兩種 Core 都要成立。
            CastFixture::check( 'DUP-QUERY-SETTLED-SAME-TRADE', $variant . ': after shipping, the same trade notification is still not a duplicate payment',
                $is_ack( $shipped ) && 'recorded_duplicate' !== $action( $shipped ) && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts && ( $pre_2699_core || [] === $unsettled() ),
                [ 'shipped' => $shipped->get_data() ] + $state() );
            $other = $call( $signed( 'T-8' ) ); $old = $call( $signed( 'T-OLD' ) ); $seen = $notes();
            CastFixture::check( 'DUP-QUERY-SETTLED-OTHER-TRADE', $variant . ': on a query-settled order another trade and the old trade are each recorded as duplicate with T-7 as the original payment',
                $is_ack( $other ) && 'recorded_duplicate' === $action( $other ) && $is_ack( $old ) && 'recorded_duplicate' === $action( $old )
                && 4 === count( $seen ) && str_contains( (string) ( $seen[0]['note'] ?? '' ), '交易號 T-7' ) && str_contains( (string) ( $seen[1]['note'] ?? '' ), '交易號 T-8' )
                && str_contains( (string) ( $seen[2]['note'] ?? '' ), '交易號 T-7' ) && str_contains( (string) ( $seen[3]['note'] ?? '' ), '交易號 T-OLD' )
                && 2 === count( CastFixture::$mails ) && $mail_ok( CastFixture::$mails[0] ?? [], 'T-7', 'T-8' ) && $mail_ok( CastFixture::$mails[1] ?? [], 'T-7', 'T-OLD' ) && 1 === CastFixture::$paid_transitions,
                [ 'other' => $other->get_data(), 'old' => $old->get_data() ] + $state() );
        }
        // Core 拒收查單結果（金額不符）：沒有入帳，也不留查單入帳備註。
        CastFixture::reset( [ 'paid_amount' => '100' ] ); CastFixture::$inquiry_object['final_price'] = '1'; $queried = $query();
        CastFixture::check( 'DUP-QUERY-REJECT-NO-NOTE', 'a query result Core rejects leaves no query-paid note and no paid trade',
            true !== ( $queried['handled'] ?? null ) && 0 === CastFixture::$paid_transitions && [] === $query_notes() && null === $paid_key(), [ 'queried' => $queried ] + $state() );
        // 交易號讀不準（有控制字元、全形括號、超過 64 字）時不寫查單入帳備註。
        // 合併整合：交易號格式不對時查單不自動入帳（與通知同一套交易號規則），改留查單成功訂單事件寫明交易號無法辨識、等店家核對；不寫入帳備註。
        foreach ( [ 'control' => "T-7\tX", 'paren' => 'T-7）X', 'too-long' => str_repeat( '9', 65 ) ] as $case => $bad_trade ) {
            CastFixture::reset( [ 'paid_amount' => '100' ] ); CastFixture::$inquiry_object['tradeNo'] = $bad_trade; $queried = $query(); $recorded = $query_events();
            CastFixture::check( 'DUP-QUERY-BAD-TRADE-NO-NOTE', $case . ': a trade number that cannot be read back leaves no query-paid note; the query is held and the payment is recorded as an order event',
                true !== ( $queried['handled'] ?? null ) && false === ( $queried['allow_timeout'] ?? null ) && 'pending' === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions && [] === $query_notes()
                && 1 === count( $recorded ) && str_contains( (string) ( $recorded[0]['data']['message'] ?? '' ), '交易號無法辨識' ) && str_contains( (string) ( $recorded[0]['data']['message'] ?? '' ), '沒有自動入帳' ),
                [ 'queried' => $queried ] + $state() );
        }
        // 只有外掛自己寫的整行查單入帳備註才算入帳交易號紀錄：前後多字、尾端換行、多了括號的相似備註都不算——
        // 這張單交易號欄位就是 T-7，T-7 的重送照常收下，不因相似備註裡的別筆交易號被記成重複付款。
        foreach ( [ 'prefix' => '店家備註：街口查單確認付款成功並入帳（交易號 T-OTHER）', 'suffix' => '街口查單確認付款成功並入帳（交易號 T-OTHER）已人工核對',
            'newline' => "街口查單確認付款成功並入帳（交易號 T-OTHER）\n", 'paren' => '街口查單確認付款成功並入帳（交易號 T-OTHER）（已核對）' ] as $case => $near ) {
            $arrange( 'processing', 'ys_ec_jkopay', 'T-7', [ 'paid_amount' => '100', 'notes' => [ [ 'note' => $near, 'type' => 'info', 'time' => '2026-12-06 03:00:00' ] ] ] );
            $response = $call( CastFixture::callback() );
            CastFixture::check( 'DUP-QUERY-NOTE-EXACT-ONLY', $case . ': a look-alike note is not a recorded paid trade; the bound trade resend is not a duplicate payment',
                $is_ack( $response ) && 'recorded_duplicate' !== $action( $response ) && 0 === count( $notes() ) && null === $book() && 0 === CastFixture::$mail_attempts, [ 'data' => $response->get_data() ] + $state() );
        }
        // 入帳交易號紀錄的順序：查單入帳備註依寫入先後，通知入帳記下的交易號排最後（原付款寫最後一筆）；別的備註、非文字備註不算。
        $observation_class = \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentObservation::class;
        $settled_seen = method_exists( $observation_class, 'settled_trades' ) ? $observation_class::settled_trades( [ 'notes' => [ [ 'note' => '街口查單確認付款成功並入帳（交易號 T-7）' ], [ 'note' => '付款成功' ],
            [ 'note' => [ '街口查單確認付款成功並入帳（交易號 T-X）' ] ], 'legacy-text', [ 'note' => '街口查單確認付款成功並入帳（交易號 T-8）' ] ], '_ys_jkopay_paid_trade_no' => 'T-9' ] ) : null;
        CastFixture::check( 'DUP-SETTLED-TRADES-ORDER', 'recorded paid trades list the query-paid notes in order and the notified paid trade last', [ 'T-7', 'T-8', 'T-9' ] === $settled_seen, [ 'seen' => $settled_seen ] );
        // 入帳紀錄有兩筆不同交易號（查單入帳備註 T-9、通知入帳記下 T-7），交易號欄位還殘留舊值 T-OLD：別筆 T-8 記成重複付款時，
        // 原付款要寫紀錄的最後一筆 T-7——不是第一筆 T-9，也不是欄位的 T-OLD；已記下的 T-7 不變。
        $arrange( 'processing', 'ys_ec_jkopay', 'T-OLD', [ 'paid_amount' => '100', 'notes' => [ [ 'note' => '街口查單確認付款成功並入帳（交易號 T-9）', 'type' => 'info', 'time' => '2026-12-06 03:00:00' ] ], '_ys_jkopay_paid_trade_no' => 'T-7' ] );
        $other = $call( $signed( 'T-8' ) ); $seen = $notes(); $entries = $book(); $entry = is_array( $entries ) ? ( array_values( $entries )[0] ?? [] ) : [];
        CastFixture::check( 'DUP-ORIGINAL-TRADE-LAST-SETTLED', 'with two recorded paid trades the duplicate note names the last recorded trade as the original payment',
            $is_ack( $other ) && 'recorded_duplicate' === $action( $other ) && 2 === count( $seen )
            && str_contains( (string) ( $seen[0]['note'] ?? '' ), '交易號 T-7' ) && ! str_contains( (string) ( $seen[0]['note'] ?? '' ), 'T-9' ) && ! str_contains( (string) ( $seen[0]['note'] ?? '' ), 'T-OLD' )
            && str_contains( (string) ( $seen[1]['note'] ?? '' ), '交易號 T-8' ) && 'T-7' === ( $entry['original']['trade_no'] ?? null )
            && 1 === count( CastFixture::$mails ) && $mail_ok( CastFixture::$mails[0] ?? [], 'T-7', 'T-8' ) && 'T-7' === $paid_key() && 0 === CastFixture::$paid_transitions,
            [ 'other' => $other->get_data() ] + $state() );

        // 同一筆交易的依據只認 Core 收下時記的那一筆：成功觀測的 _ys_jkopay_trade_no、Core 只寫一次的 trade_no 等於這筆都不算；
        // 付款方式不是街口時，即使記錄是這筆也照樣是重複付款。
        foreach ( [ 'observation-and-core-trade' => [ 'ys_ec_jkopay', [ 'paid_amount' => '100', '_ys_jkopay_trade_no' => 'T-7', 'trade_no' => 'T-7', 'gateway_trade_no' => 'T-7' ] ],
            'other-gateway-with-record' => [ 'ys_ec_ecpay', [ 'paid_amount' => '100', '_ys_jkopay_paid_trade_no' => 'T-7' ] ] ] as $case => [ $gateway, $detail ] ) {
            $arrange( 'processing', $gateway, 'T-OTHER', $detail ); $response = $call( CastFixture::callback() );
            CastFixture::check( 'DUP-PAID-TRADE-NOT-SPOOFED', $case . ': only the trade recorded when Core accepted the payment, on a JKO-paid order, counts as the same trade',
                $is_ack( $response ) && 'recorded_duplicate' === $action( $response ) && 2 === count( $notes() ) && 1 === count( CastFixture::$mails ) && 0 === CastFixture::$paid_transitions,
                [ 'data' => $response->get_data() ] + $state() );
        }

        // 觀測後、Core 前這張單換了付款號碼：換號時先前送出的號碼會留在 _ys_jkopay_issued_numbers，所以仍認得出是這張單先前那次付款；
        // 訂單已由別的付款收款，所以照重複付款記兩筆備註＋店家信一封，根層記的號碼不被改寫，不留未入帳紀錄。
        $arrange( 'processing', 'ys_ec_ecpay', 'EC-1' );
        CastFixture::$before_core_find = static function (): void { global $wpdb; $detail = CastFixture::detail(); $detail['ys_jkopay_platform_order_id'] = 'YS-OTHER'; $detail['_ys_jkopay_issued_numbers'] = [ 'YS7T1', 'YS-OTHER' ]; $wpdb->value = wp_json_encode( $detail ); };
        $response = $call( CastFixture::callback() );
        CastFixture::check( 'DUP-PLATFORM-CHANGED', 'a root number changed before Core does not change attribution: the old-attempt success on an order paid elsewhere is a duplicate payment, the root is kept', null === CastFixture::$before_core_find && $is_ack( $response ) && 'recorded_duplicate' === $action( $response )
            && 2 === count( $notes() ) && 1 === count( CastFixture::$mails ) && $mail_ok( CastFixture::$mails[0] ?? [], 'EC-1' ) && 'YS-OTHER' === ( CastFixture::detail()['ys_jkopay_platform_order_id'] ?? null )
            && [] === $unsettled() && [] === $late_events() && 0 === CastFixture::$paid_transitions && 'ys_ec_ecpay' === CastFixture::$row['gateway_id'] && 'EC-1' === CastFixture::$row['gateway_trade_no'], [ 'data' => $response->get_data() ] + $state() );

        // 紀錄格式壞了：不轉空覆蓋；照原本留未入帳紀錄（收了錢一定有紀錄）。
        // 合併整合：未入帳紀錄改成遲到付款帳本＋訂單事件，原因寫事實——訂單先前已由別的付款收款（可能是重複付款）。
        foreach ( [ 'book' => [ 'paid_amount' => '100', '_ys_jkopay_duplicate_payments' => 'bad' ], 'notes' => [ 'paid_amount' => '100', 'notes' => 'legacy-text' ] ] as $which => $detail ) {
            $arrange( 'processing', 'ys_ec_ecpay', 'EC-1', $detail, false ); $response = $call( CastFixture::callback() ); $after = CastFixture::detail(); $late = $late_events();
            CastFixture::check( 'DUP-UNREADABLE-FALLBACK', 'unreadable ' . $which . ' is preserved and the success falls back to the late-payment record naming the earlier payment', $is_ack( $response ) && 'payment_held' === $action( $response )
                && ( 'book' === $which ? 'bad' === ( $after['_ys_jkopay_duplicate_payments'] ?? null ) : 'legacy-text' === ( $after['notes'] ?? null ) ) && 0 === count( CastFixture::$mails )
                && 1 === count( $late ) && 'paid_elsewhere' === ( $late[0]['data']['reason'] ?? null ) && str_contains( (string) ( $late[0]['data']['message'] ?? '' ), '可能是重複付款' )
                && 1 === count( $criticals( '已記帳待人工處理' ) ) && 0 === CastFixture::$paid_transitions, [ 'data' => $response->get_data() ] + $state() );
        }

        $fail = count( array_filter( CastFixture::$results, static fn( array $row ): bool => ! $row['pass'] ) );
        echo json_encode( [ 'harness' => 'v126', 'mailer' => $core_mail ? 'core' : '2617', 'pre_2699_core' => $pre_2699_core, 'core_root' => $core, 'plugin_root' => $plugin, 'checks' => count( CastFixture::$results ), 'fail' => $fail, 'skipped' => $skipped, 'failed' => array_values( array_filter( CastFixture::$results, static fn( array $row ): bool => ! $row['pass'] ) ) ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
        exit( 0 === $fail ? 0 : 1 );
    } catch ( \Throwable $error ) {
        echo '[FAIL] HARNESS ' . get_class( $error ) . ': ' . $error->getMessage() . PHP_EOL;
        exit( 1 );
    }
}
