<?php
/**
 * 建單不要求 tradeNo、換付款方式或付款嘗試後的舊街口成功款交 Core、官方狀態碼、查單巢狀回包與紀錄、
 * 補強的邊界格，以及通知處理的基本語意：寫入一律經 Core、寫不進去要求重送、非數字狀態不算成功、冪等不吃掉重送。
 *
 * 借用 status-cast 替身；Core lifecycle／detail CAS／對帳協調用 --core-root 指定的原始碼。不開資料庫、不連網。
 *
 * 用法：php -n -d sys_temp_dir=<暫存目錄> v125_jkopay_cast_fix_contract.php --plugin-root=<外掛> --core-root=<Core 匯出>
 */
declare( strict_types = 1 );

namespace {
    define( 'YS_JKO_CAST_SUPPORT_ONLY', true );
    define( 'YS_JKO_CAST_PLUGIN_ROOT', dirname( __DIR__, 2 ) );
    require __DIR__ . '/../Support/jkopay-status-cast-fixture.php';
}

namespace {
    try {
        $core = $GLOBALS['cast_core_root']; $plugin = $GLOBALS['cast_plugin_root'];
        if ( '' === $core || ! is_file( $core . '/src/Services/Payment/YSPaymentLifecycleService.php' ) ) { throw new \RuntimeException( 'explicit --core-root pinned source export is required' ); }
        if ( '' === $plugin || ! is_file( $plugin . '/src/Api/YSJkopayCallbackController.php' ) ) { throw new \RuntimeException( 'explicit --plugin-root is required' ); }
        foreach ( [ 'Enums/YSPaymentType.php', 'Enums/YSOrderStatus.php', 'DTOs/YSPaymentDetailDTO.php', 'Services/Payment/YSPaymentDetailResult.php', 'Services/Payment/YSPaymentDetailStore.php', 'Services/Payment/YSPaymentAttempt.php', 'Services/Payment/YSPaymentDispatch.php', 'Services/Payment/YSPaymentEffects.php', 'Services/Payment/YSPaymentLifecycleService.php', 'Services/Payment/YSPaymentReconcileResult.php', 'Services/Payment/YSPaymentReconcilerInterface.php', 'Services/Payment/YSPaymentReconcileRegistry.php', 'Services/Payment/YSPaymentReconciliationService.php', 'Gateways/YSGatewayInterface.php' ] as $relative ) { require_once $core . '/src/' . $relative; }
        class CastUnusedReconciler implements \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface {
            public function supports( object $order ): bool { return false; }
            public function reconcile( object $order ): \YangSheep\Ecommerce\Services\Payment\YSPaymentReconcileResult { throw new \RuntimeException( 'HARNESS unrelated provider must never execute' ); }
        }
        class_alias( CastUnusedReconciler::class, 'YangSheep\\Ecommerce\\Services\\Payment\\Reconcilers\\YSPayuniPaymentReconciler' );
        class_alias( CastUnusedReconciler::class, 'YangSheep\\Ecommerce\\Services\\Payment\\Reconcilers\\YSShoplinePaymentReconciler' );
        // 合併整合：外掛類別改由夾具統一載入（多了付款嘗試與最低核心版本）。
        cast_require_plugin( $plugin, $core );
        $gateway = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway();

        $call = static function ( WP_REST_Request $request ): WP_REST_Response {
            try { return CastFixture::call( $request ); } catch ( \Throwable $error ) { return new WP_REST_Response( [ 'result' => 'uncaught', 'error' => get_class( $error ) . ': ' . $error->getMessage() ], 0 ); }
        };
        // 合併整合：建單照 Core 結帳派送（開新付款嘗試、在派送 context 內呼叫 process_payment）。
        $create = static function () use ( $gateway ): array {
            try { return CastFixture::create( $gateway ); } catch ( \Throwable $error ) { return [ 'success' => 'uncaught', 'error' => get_class( $error ) . ': ' . $error->getMessage() ]; }
        };
        $query = static function (): array {
            try { return \YangSheep\Ecommerce\Services\Payment\YSPaymentReconciliationService::reconcile_before_timeout( \YangSheep\Ecommerce\Models\YSOrder::find( 7 ), 'v125_query' ); }
            catch ( \Throwable $error ) { return [ 'uncaught' => get_class( $error ) . ': ' . $error->getMessage() ]; }
        };
        $signed = static function ( array $transaction ): WP_REST_Request {
            $body = wp_json_encode( [ 'transaction' => $transaction, 'result' => '000' ], JSON_PRESERVE_ZERO_FRACTION );
            $client = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayClient();
            return new WP_REST_Request( $body, [ 'digest' => $client->sign_payload( $body ) ] );
        };
        $events = static fn( string $action ): array => array_values( array_filter( CastFixture::$events, static fn( array $e ): bool => $action === $e['action'] ) );
        $criticals = static fn( string $channel = 'jkopay_webhook' ): array => array_values( array_filter( CastFixture::$logs, static fn( array $l ): bool => 'error' === $l['level'] && $channel === ( $l['args'][0] ?? '' ) && str_starts_with( (string) ( $l['args'][1] ?? '' ), 'CRITICAL:' ) ) );
        $hooks = static fn(): int => count( array_filter( CastFixture::$actions, static fn( array $a ): bool => 'ys_jkopay_payment_status_changed' === $a[0] ) );
        $is_ack = static fn( WP_REST_Response $r ): bool => 200 === $r->get_status() && '000' === ( $r->get_data()['result'] ?? null );
        $is_retry = static fn( WP_REST_Response $r ): bool => 500 === $r->get_status() && '999' === ( $r->get_data()['result'] ?? null );
        $action = static fn( WP_REST_Response $r ): string => (string) ( $r->get_data()['action'] ?? '' );
        $state = static fn(): array => [ 'status' => CastFixture::$row['status'], 'paid' => CastFixture::$paid_transitions, 'effects' => CastFixture::$effect_calls, 'hooks' => count( CastFixture::$actions ), 'row' => CastFixture::$row, 'events' => CastFixture::$events, 'meta_trade' => CastFixture::detail()['_ys_jkopay_trade_no'] ?? null, 'http_calls' => CastFixture::$http_calls ];
        $settle_three = static function ( WP_REST_Request $request ) use ( $call, $is_ack, $hooks ): bool {
            $first = $call( $request ); $second = $call( $request ); $third = $call( $request );
            return $is_ack( $first ) && $is_ack( $second ) && $is_ack( $third ) && 'processing' === CastFixture::$row['status'] && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls && 1 === $hooks();
        };
        $attempt = static fn( string $id, int $generation, string $provider, string $gateway_id ): array => [ 'id' => $id, 'generation' => $generation, 'nonce' => 'nonce-' . $id, 'provider' => $provider, 'gateway_id' => $gateway_id, 'started_at' => '2026-12-06 03:10:00' ];

        // ── 建單不得要求 tradeNo；三條腿都拿到連結、成功入帳一次、重送才 noop ──
        CastFixture::reset(); $created = $create(); $after_create = CastFixture::detail(); $trade_after_create = CastFixture::$row['gateway_trade_no'];
        CastFixture::check( 'K1-ENTRY-DOC-SHAPE', 'official Entry shape (no tradeNo) returns the pay link and binds no trade', true === ( $created['success'] ?? null ) && 'https://synthetic.invalid/pay' === ( $created['redirect_url'] ?? null )
            && 'https://synthetic.invalid/pay' === ( $after_create['ys_jkopay_payment_url'] ?? null ) && 'https://synthetic.invalid/qr' === ( $after_create['ys_jkopay_qrcode_url'] ?? null )
            && ! array_key_exists( '_ys_jkopay_trade_no', $after_create ) && '' === $trade_after_create && 'ys_ec_jkopay' === CastFixture::$row['gateway_id'] && 1 === CastFixture::$http_calls, [ 'result' => $created ] + $state() );
        CastFixture::check( 'K1-ENTRY-DOC-SHAPE-SETTLES', 'after official Entry shape the success notify settles once and resends are noop', $settle_three( CastFixture::callback() ) && 'T-7' === CastFixture::$row['gateway_trade_no'], $state() );
        foreach ( [ 'same' => 'T-7', 'different' => 'T-ENTRY' ] as $leg => $entry_trade ) {
            CastFixture::reset(); CastFixture::$entry_object['tradeNo'] = $entry_trade; $created = $create(); $after_create = CastFixture::detail(); $trade_after_create = CastFixture::$row['gateway_trade_no'];
            // 合併整合：Entry 回包就算帶了 tradeNo 也不記（交易序號只在 Core 入帳那一句寫入），訂單欄位也不綁。
            CastFixture::check( 'K1-ENTRY-WITH-TRADE', 'Entry carrying a ' . $leg . ' tradeNo returns the pay link without binding canonical trade', true === ( $created['success'] ?? null ) && '' !== (string) ( $created['redirect_url'] ?? '' ) && ! array_key_exists( '_ys_jkopay_trade_no', $after_create ) && '' === $trade_after_create, [ 'result' => $created ] + $state() );
            CastFixture::check( 'K1-ENTRY-WITH-TRADE-SETTLES', 'Entry ' . $leg . ' tradeNo: notify T-7 settles once, resends noop, trade bound to the paid one', $settle_three( CastFixture::callback() ) && 'T-7' === CastFixture::$row['gateway_trade_no'] && 'T-7' === CastFixture::detail()['_ys_jkopay_trade_no'], $state() );
        }
        foreach ( [ 'with-trade' => 'NEW-T', 'doc-shape' => null ] as $leg => $entry_trade ) {
            CastFixture::reset( [ '_ys_jkopay_trade_no' => 'OLD-T', 'ys_jkopay_platform_order_id' => 'YS7T1', '_ys_jkopay_last_status' => 'unknown', 'ys_payment_attempt' => $attempt( 'A2', 2, 'jkopay', 'ys_ec_jkopay' ) ] );
            if ( null !== $entry_trade ) { CastFixture::$entry_object['tradeNo'] = $entry_trade; }
            $created = $create();
            // 合併整合：新嘗試綁新號時，上一輪留在根層的交易序號鏡像與狀態標記清掉（不屬於這一次），舊號記進發號清單。
            CastFixture::check( 'K1-REPAY-ROTATED', 'repay after Core attempt rotation (' . $leg . ') is not blocked by the old root trade', true === ( $created['success'] ?? null ) && '' !== (string) ( $created['redirect_url'] ?? '' )
                && ! array_key_exists( '_ys_jkopay_trade_no', CastFixture::detail() ) && ! array_key_exists( '_ys_jkopay_last_status', CastFixture::detail() ) && str_starts_with( CastFixture::$number, 'YSJ7A' ) && in_array( 'YS7T1', CastFixture::detail()['_ys_jkopay_issued_numbers'] ?? [], true ), [ 'result' => $created ] + $state() );
        }
        // 合併整合：同一次付款嘗試再送一次 Entry（例如顧客重新整理付款頁）用同一個號碼，兩次都拿到連結。
        CastFixture::reset(); $first = $create(); $first_number = CastFixture::$number; $second = CastFixture::create( $gateway, false );
        CastFixture::check( 'K1-SAME-NUMBER-RESEND', 'creating twice for the same platform order returns the same link both times', true === ( $first['success'] ?? null ) && true === ( $second['success'] ?? null ) && $first['redirect_url'] === $second['redirect_url'] && 2 === CastFixture::$http_calls && $first_number === CastFixture::$number, [ 'first' => $first, 'second' => $second ] );
        // 合併整合：比對基準改成外掛接手前一刻（Core 開新嘗試、保留派送之後），外掛什麼都沒寫。
        foreach ( [ 'processing', 'cancelled', 'failed', 'timeout' ] as $closed ) {
            CastFixture::reset(); CastFixture::$row['status'] = $closed; $created = $create();
            CastFixture::check( 'K1-STATUS-GUARD', 'Entry for a ' . $closed . ' order fails before any HTTP and writes nothing', false === ( $created['success'] ?? null ) && 0 === CastFixture::$http_calls && CastFixture::$before_gateway === $wpdb->value && $closed === CastFixture::$row['status'], [ 'result' => $created ] + $state() );
        }
        // 合併整合：每次付款嘗試換新號（付款嘗試綁定的設計）。根層原本記的號碼不會遺失：移進發號清單，之後那個號碼的付款仍認得是這張單的舊嘗試。
        CastFixture::reset( [ 'ys_jkopay_platform_order_id' => 'YS-OTHER' ] ); $created = $create();
        CastFixture::check( 'K1-PLATFORM-GUARD', 'Entry keeps the previously recorded platform order id in the issued list instead of losing it', true === ( $created['success'] ?? null ) && str_starts_with( CastFixture::$number, 'YSJ7A' ) && in_array( 'YS-OTHER', CastFixture::detail()['_ys_jkopay_issued_numbers'] ?? [], true ), [ 'result' => $created, 'detail' => CastFixture::detail() ] );
        CastFixture::reset(); CastFixture::$row['gateway_id'] = CastFixture::$row['payment_method'] = 'ys_ec_ecpay'; $created = $create();
        CastFixture::check( 'K1-GATEWAY-GUARD', 'Entry for an order owned by another gateway writes no JKO detail and keeps the gateway columns', false === ( $created['success'] ?? null ) && CastFixture::$before_gateway === $wpdb->value && 0 === CastFixture::$http_calls
            && 'ys_ec_ecpay' === CastFixture::$row['gateway_id'] && 'ys_ec_ecpay' === CastFixture::$row['payment_method'], [ 'result' => $created ] + $state() );

        // ── 換付款方式／換付款嘗試後的舊街口成功款交 Core 入帳 ──
        foreach ( [ 'pending', 'offline_payment' ] as $open ) {
            CastFixture::reset( [ '_ys_jkopay_trade_no' => 'T-7', 'ys_jkopay_platform_order_id' => 'YS7T1', 'ys_payment_attempt' => $attempt( 'E2', 2, 'ecpay', 'ys_ec_ecpay' ) ] );
            CastFixture::$row['status'] = $open; CastFixture::$row['gateway_id'] = CastFixture::$row['payment_method'] = 'ys_ec_ecpay';
            $response = $call( CastFixture::callback() );
            CastFixture::check( 'K2-SWITCHED-GATEWAY', 'old JKO success after switching to another gateway (' . $open . ') settles via Core and routes refunds to JKO', $is_ack( $response ) && 'mark_paid' === $action( $response ) && 'processing' === CastFixture::$row['status'] && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls
                && 'ys_ec_jkopay' === CastFixture::$row['gateway_id'] && 'ys_ec_jkopay' === CastFixture::$row['payment_method'] && 'T-7' === CastFixture::$row['gateway_trade_no'] && [] === CastFixture::$events && [] === $criticals(), [ 'data' => $response->get_data() ] + $state() );
        }
        // 合併整合：不能入帳的成功款記進遲到付款帳本，訂單事件 jkopay_late_payment 同一筆只用一個 key（Core 以 key 去重）、
        // 說明照原因寫；第一次記帳記 CRITICAL，重送不再告警；ACK、不入帳、訂單狀態不動。
        // 已取消的訂單照核心版本分兩種：YS CART 3.0.4 以前如上；3.0.4 起恢復成已付款，錢收進訂單，不留未入帳紀錄。
        foreach ( [ 'amount' => [ 'pending', '1', 'amount_mismatch' ], 'closed' => [ 'cancelled', '100', 'lifecycle_rejected' ] ] as $case => [ $order_status, $price, $reason ] ) {
            CastFixture::reset(); CastFixture::$row['status'] = $order_status; $request = CastFixture::callback( 0, true, $price );
            $first = $call( $request ); $first_criticals = count( $criticals() ); $second = $call( $request ); $recorded = $events( 'jkopay_late_payment' );
            if ( 'closed' === $case && CastFixture::core_restores_closed() ) {
                CastFixture::check( 'K2-CORE-RESTORED-CLOSED', 'YS CART 3.0.4+: a verified payment on a cancelled order restores it to paid once, ACK, no late-payment record, no CRITICAL; the resend is a noop', $is_ack( $first ) && 'mark_paid' === $action( $first )
                    && $is_ack( $second ) && 'idempotent_noop' === $action( $second ) && CastFixture::restored_once( $order_status ) && 1 === $hooks() && [] === $criticals() && CastFixture::has_observation(),
                    [ 'first' => $first->get_data(), 'second' => $second->get_data(), 'criticals' => $criticals(), 'restored' => CastFixture::$restored ] + $state() );
                continue;
            }
            $keys = array_unique( array_column( $recorded, 'key' ) ); $ledger = CastFixture::detail()['_ys_jkopay_late_settlements'] ?? null;
            CastFixture::check( 'K2-CORE-REJECT-RECORDED', $case . ' rejection: ledger + order event + one CRITICAL, ACK, never paid, same key on resend', $is_ack( $first ) && $is_ack( $second ) && 'payment_held' === $action( $first ) && 'payment_held' === $action( $second )
                && 0 === CastFixture::$paid_transitions && $order_status === CastFixture::$row['status'] && is_array( $ledger ) && 1 === count( $ledger )
                && 2 === count( $recorded ) && 1 === count( $keys ) && 1 === preg_match( '/^jkopay_late\|[0-9a-f]{64}$/D', (string) ( $keys[0] ?? '' ) ) && 7 === ( $recorded[0]['order_id'] ?? null )
                && 'T-7' === ( $recorded[0]['data']['trade_no'] ?? null ) && $reason === ( $recorded[0]['data']['reason'] ?? null ) && $price === ( $recorded[0]['data']['final_price'] ?? null )
                && str_contains( (string) ( $recorded[0]['data']['message'] ?? '' ), '沒有自動入帳' ) && 1 === $first_criticals && 1 === count( $criticals() ) && CastFixture::has_observation(),
                [ 'first' => $first->get_data(), 'first_criticals' => $first_criticals, 'criticals' => $criticals(), 'ledger' => $ledger, 'mails' => CastFixture::$mails ] + $state() );
        }
        $cut_seen = null;
        if ( method_exists( \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler::class, 'utf8_cut' ) ) {
            $cut = new \ReflectionMethod( \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler::class, 'utf8_cut' );
            $cut_seen = [ $cut->invoke( null, str_repeat( '中', 100 ), 160 ), $cut->invoke( null, str_repeat( 'a', 200 ), 160 ), $cut->invoke( null, '短原因', 160 ), $cut->invoke( null, "\x80bad", 160 ) ];
        }
        CastFixture::check( 'K2-REASON-UTF8-CUT', 'unsettled reason is cut by bytes without splitting a UTF-8 character (event row stays writable)', [ str_repeat( '中', 53 ), str_repeat( 'a', 160 ), '短原因', '' ] === $cut_seen, [ 'lengths' => null === $cut_seen ? null : array_map( 'strlen', $cut_seen ) ] );
        // 合併整合：通知入口號碼上限 60 位元組（超過回 400、不查單），所以號碼進事件不會被截；
        // 改驗 60 位元組的多位元組號碼整串、不切字留在遲到付款事件，多 1 位元組就在入口擋下。
        $long_number = str_repeat( '單', 20 );
        CastFixture::reset( [ 'ys_jkopay_platform_order_id' => $long_number ] ); CastFixture::$row['order_number'] = $long_number; $response = $call( CastFixture::callback( 0, true, '1', $long_number ) ); $recorded = $events( 'jkopay_late_payment' );
        $too_long = $call( CastFixture::callback( 0, true, '1', $long_number . 'a' ) );
        CastFixture::check( 'K2-UNSETTLED-UTF8-E2E', 'a 60-byte multibyte platform id stays whole in the late-payment event; one more byte is refused at the door', $is_ack( $response ) && 1 === count( $recorded )
            && $long_number === ( $recorded[0]['data']['platform_order_id'] ?? null ) && 1 === preg_match( '//u', (string) ( $recorded[0]['data']['platform_order_id'] ?? '' ) )
            && 400 === $too_long->get_status() && 1 === count( $events( 'jkopay_late_payment' ) ), [ 'data' => $response->get_data(), 'too_long' => [ $too_long->get_status(), $too_long->get_data() ], 'events' => $recorded ] );
        // 合併整合：未入帳成功款寫不進訂單事件就不 ACK（帳本在付款明細裡、後台看不到）；重送時帳本以內容去重、事件寫成才 ACK，第二次不再告警。
        CastFixture::reset(); CastFixture::$event_fail = true; $request = CastFixture::callback( 0, true, '1' ); $first = $call( $request );
        $failed_criticals = count( $criticals() ); CastFixture::$event_fail = false; $second = $call( $request ); $recorded = $events( 'jkopay_late_payment' );
        CastFixture::check( 'K2-EVENT-FAIL-RETRY', 'unsettled success whose order event cannot be written is not ACKed; resend records it', $is_retry( $first ) && 2 === $failed_criticals && 2 === count( $criticals() )
            && $is_ack( $second ) && 'payment_held' === $action( $second ) && 0 === CastFixture::$paid_transitions && 2 === count( $recorded ) && 1 === count( array_unique( array_column( $recorded, 'key' ) ) )
            && 1 === count( CastFixture::detail()['_ys_jkopay_late_settlements'] ?? [] ), [ 'first' => $first->get_data(), 'second' => $second->get_data(), 'criticals' => $criticals() ] + $state() );
        // 合併整合：號碼不屬於這張單任何付款嘗試的成功款（不入帳）寫不進訂單事件就不 ACK；重送寫成才 ACK，
        // 同一筆成功款每次重送都用同一個事件 key（Core 以 key 去重，後台只看到一筆）。
        $foreign = 'YSJ7A' . strtoupper( substr( hash( 'sha256', 'v125-unknown-attempt' ), 0, 16 ) );
        CastFixture::reset(); CastFixture::$event_fail = true; $request = CastFixture::callback( 0, true, '100', $foreign ); $first = $call( $request );
        $unwritten = count( array_filter( $criticals(), static fn( array $l ): bool => str_contains( (string) ( $l['args'][1] ?? '' ), '寫不進訂單紀錄' ) ) );
        CastFixture::$event_fail = false; $second = $call( $request ); $third = $call( $request ); $recorded = $events( 'jkopay_paid_not_settled' );
        CastFixture::check( 'K2-UNKNOWN-EVENT-FAIL-RETRY', 'unattributable success whose order event cannot be written is not ACKed; resends record it under one key', $is_retry( $first ) && 1 === $unwritten
            && $is_ack( $second ) && 'recorded_unsettled' === $action( $second ) && $is_ack( $third ) && 3 === count( $recorded ) && 1 === count( array_unique( array_column( $recorded, 'key' ) ) )
            && 0 === CastFixture::$paid_transitions && 'pending' === CastFixture::$row['status'] && [] === $events( 'jkopay_late_payment' ), [ 'first' => $first->get_data(), 'second' => $second->get_data(), 'third' => $third->get_data(), 'events' => $recorded, 'criticals' => $criticals() ] + $state() );
        foreach ( [ 'other-gateway' => [ 'ys_ec_ecpay', 'EC-1' ], 'other-gateway-no-trade' => [ 'ys_ec_bacs', '' ], 'other-trade' => [ 'ys_ec_jkopay', 'T-OTHER' ] ] as $case => [ $paid_gateway, $paid_trade ] ) {
            CastFixture::reset(); CastFixture::$row['status'] = 'processing'; CastFixture::$row['gateway_id'] = CastFixture::$row['payment_method'] = $paid_gateway; CastFixture::$row['gateway_trade_no'] = $paid_trade; $before = $wpdb->value;
            $response = $call( CastFixture::callback() ); $recorded = $events( 'jkopay_paid_not_settled' ); $after = CastFixture::detail(); $added_notes = $after['notes'] ?? null;
            // 合併整合：根層號碼在付款前就記著（夾具預設），外掛不得改寫，所以不再從比對中排除。
            unset( $after['_ys_jkopay_success_observations'], $after['_ys_jkopay_trade_no'], $after['_ys_jkopay_last_status'], $after['_ys_jkopay_duplicate_payments'], $after['notes'] );
            // 重複付款改記兩筆訂單備註＋店家信一封，不再寫「未入帳」事件；不併進既有收據。
            CastFixture::check( 'K2-DUPLICATE-PAYMENT', 'order already paid by ' . $case . ': JKO success is recorded as duplicate, not merged into the paid receipt', $is_ack( $response ) && 'recorded_duplicate' === $action( $response ) && 0 === count( $recorded )
                && is_array( $added_notes ) && 2 === count( $added_notes ) && 1 === count( CastFixture::$mails )
                && $paid_gateway === CastFixture::$row['gateway_id'] && $paid_trade === CastFixture::$row['gateway_trade_no'] && json_decode( (string) $before, true ) === $after && 0 === CastFixture::$effect_calls,
                [ 'data' => $response->get_data(), 'events' => $recorded, 'mails' => CastFixture::$mails, 'detail_added' => array_diff_key( $after, (array) json_decode( (string) $before, true ) ), 'detail_removed' => array_keys( array_diff_key( (array) json_decode( (string) $before, true ), $after ) ), 'detail_changed' => array_keys( array_filter( $after, static fn( $v, $k ): bool => array_key_exists( $k, (array) json_decode( (string) $before, true ) ) && ( (array) json_decode( (string) $before, true ) )[ $k ] !== $v, ARRAY_FILTER_USE_BOTH ) ) ] + $state() );
        }
        // 這張單換過付款號碼：換號時會把先前送出的號碼留在 _ys_jkopay_issued_numbers，所以先前那個號碼的成功款認得出是這張單的（舊嘗試），
        // 交 Core 入帳一次；根層記的號碼不被改寫，入帳號碼另記（退款用），不寫未入帳事件。
        $renumbered = [ 'ys_jkopay_platform_order_id' => 'YS-OTHER', '_ys_jkopay_issued_numbers' => [ 'YS7T1', 'YS-OTHER' ] ];
        $old_attempt_paid = static function () use ( $events ): bool {
            $detail = CastFixture::detail();
            return 1 === CastFixture::$paid_transitions && 'processing' === CastFixture::$row['status'] && 'T-7' === CastFixture::$row['gateway_trade_no'] && 'YS-OTHER' === ( $detail['ys_jkopay_platform_order_id'] ?? null )
                && 'YS7T1' === ( $detail['ys_jkopay_paid_platform_order_id'] ?? null ) && 'T-7' === ( $detail['_ys_jkopay_paid_trade_no'] ?? null ) && [] === $events( 'jkopay_paid_not_settled' ) && [] === $events( 'jkopay_late_payment' );
        };
        CastFixture::reset( $renumbered ); $response = $call( CastFixture::callback() ); $resend = $call( CastFixture::callback() );
        CastFixture::check( 'K2-PLATFORM-MISMATCH', 'success for a number sent before the current one is the old attempt: paid once via Core, record not overwritten', $is_ack( $response ) && 'mark_paid' === $action( $response ) && $is_ack( $resend ) && $old_attempt_paid(), [ 'data' => $response->get_data(), 'resend' => $resend->get_data(), 'detail' => CastFixture::detail() ] + $state() );
        CastFixture::reset(); CastFixture::$before_core_find = static function () use ( $renumbered ): void { global $wpdb; $wpdb->value = wp_json_encode( array_merge( CastFixture::detail(), $renumbered ) ); };
        $response = $call( CastFixture::callback() );
        CastFixture::check( 'K2-PLATFORM-CHANGED-BEFORE-CORE', 'record rewritten between the observation and Core: the number is re-classified at Core as the old attempt and paid once, record not overwritten', null === CastFixture::$before_core_find && $is_ack( $response ) && 'mark_paid' === $action( $response ) && $old_attempt_paid(),
            [ 'data' => $response->get_data(), 'detail' => CastFixture::detail() ] + $state() );
        // 付款明細沒有送出過這個號碼的紀錄：不因為它和訂單編號一樣就當成這張單的付款。成功款不入帳、留一筆訂單事件給店家核對；付款沒成的狀態不改單。
        CastFixture::reset( [ 'ys_jkopay_platform_order_id' => 'YS-OTHER' ] ); $response = $call( CastFixture::callback() ); $resend = $call( CastFixture::callback() ); $recorded = $events( 'jkopay_paid_not_settled' );
        CastFixture::check( 'K2-PLATFORM-NO-RECORD', 'success for a number that equals the order number but was never recorded as sent: not settled, one order event key, record not overwritten', $is_ack( $response ) && 'recorded_unsettled' === $action( $response ) && $is_ack( $resend )
            && [] !== $recorded && 1 === count( array_unique( array_column( $recorded, 'key' ) ) ) && 0 === CastFixture::$paid_transitions && 'pending' === CastFixture::$row['status'] && '' === CastFixture::$row['gateway_trade_no'] && 'YS-OTHER' === ( CastFixture::detail()['ys_jkopay_platform_order_id'] ?? null ),
            [ 'data' => $response->get_data(), 'resend' => $resend->get_data(), 'events' => $recorded ] + $state() );
        foreach ( [ 100, 101, 102 ] as $code ) {
            CastFixture::reset( [ 'ys_jkopay_platform_order_id' => 'YS-OTHER' ] ); $before = $wpdb->value; $row_before = CastFixture::$row; $response = $call( CastFixture::callback( $code ) );
            CastFixture::check( 'K2-PLATFORM-NO-RECORD', 'status ' . $code . ' for that number is ACKed without touching the order', $is_ack( $response ) && 'unknown_attempt' === $action( $response ) && $before === $wpdb->value && $row_before === CastFixture::$row && 0 === CastFixture::$paid_transitions, [ 'data' => $response->get_data() ] + $state() );
        }
        $facts = [ 'order_id' => 7, 'platform_order_id' => 'YS7T1', 'trade_no' => 'T-7', 'status' => 101, 'amount' => null, 'source' => 'callback' ];
        $entry_id = hash( 'sha256', json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) );
        CastFixture::reset( [ '_ys_jkopay_success_observations' => [ 'schema' => 1, 'entries' => [ $entry_id => [ 'kind' => 'provider_success_observed', 'facts' => $facts, 'observed_at' => '2026-12-06 03:00:00' ] ] ] ] );
        $before = $wpdb->value; $response = $call( CastFixture::callback() );
        CastFixture::check( 'K2-LEDGER-NONZERO-ENTRY', 'a ledger entry whose facts are not status 0 invalidates the ledger (no ACK, no pay, preserved)', $is_retry( $response ) && $before === $wpdb->value && 0 === CastFixture::$paid_transitions, [ 'data' => $response->get_data() ] + $state() );
        CastFixture::reset(); CastFixture::$row['gateway_id'] = CastFixture::$row['payment_method'] = 'ys_ec_ecpay'; $before = $wpdb->value;
        $response = $call( CastFixture::callback( 100 ) );
        CastFixture::check( 'K2-SWITCHED-NONSUCCESS', 'non-success status for an order now on another gateway changes nothing', 'pending' === CastFixture::$row['status'] && $before === $wpdb->value && 0 === CastFixture::$paid_transitions, [ 'data' => $response->get_data() ] + $state() );

        // 非成功狀態的 Core 守衛：身分前像沒變也不收非街口閘道（縱深防禦，直接呼叫公開 API）。
        // 合併整合：非成功狀態的 Core 守衛改用付款嘗試的歸屬守衛（號碼在最新一列仍是同一個分類，且列的閘道是街口）。
        CastFixture::reset(); $guard_detail = CastFixture::detail();
        $guard_rows = [ 'jko' => (object) CastFixture::$row, 'other' => (object) array_merge( CastFixture::$row, [ 'gateway_id' => 'ys_ec_ecpay', 'payment_method' => 'ys_ec_ecpay' ] ) ];
        $guard_seen = [];
        foreach ( $guard_rows as $which => $guard_row ) {
            $guard_seen[ $which ] = ( \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentAttempt::guard_for( 7, 'YS7T1', \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentAttempt::CLASS_LEGACY_CURRENT ) )( $guard_detail, $guard_row );
        }
        CastFixture::check( 'K2-NONSUCCESS-GUARD-GATEWAY', 'non-success Core guard accepts JKO and refuses another gateway even with an unchanged claim', [ 'jko' => true, 'other' => false ] === $guard_seen, $guard_seen );

        // ── 不屬於這張單目前街口交易的非成功狀態，記錄後回 200（不無限重送、不改單）；真的寫不進去仍回 500 ──
        $stale_cases = [
            'other-trade'    => static function (): void { CastFixture::reset( [ '_ys_jkopay_trade_no' => 'T-NEW' ] ); CastFixture::$row['gateway_trade_no'] = 'T-NEW'; },
            'other-gateway'  => static function (): void { CastFixture::reset(); CastFixture::$row['gateway_id'] = CastFixture::$row['payment_method'] = 'ys_ec_ecpay'; },
            'other-platform' => static function () use ( $renumbered ): void { CastFixture::reset( $renumbered ); },
        ];
        // 合併整合：號碼已不是這張單目前的付款嘗試（列的閘道換了、這張單已換過付款號碼）時判成舊嘗試，回 stale_ignored；
        // 號碼仍是目前嘗試、只是交易序號不同時回 status_ignored。兩者都 ACK、不改單。
        foreach ( $stale_cases as $case => $arrange ) {
            foreach ( [ 100, 101, 102 ] as $code ) {
                $arrange(); $before = $wpdb->value; $row_before = CastFixture::$row; $response = $call( CastFixture::callback( $code ) );
                $warned = array_filter( CastFixture::$logs, static fn( array $l ): bool => 'warning' === $l['level'] && 'jkopay_webhook' === ( $l['args'][0] ?? '' ) && $code === ( $l['args'][2]['status'] ?? null ) );
                CastFixture::check( 'O3-STALE-NONSUCCESS', $case . ' status ' . $code . ' is ACKed as ignored without touching the order', $is_ack( $response ) && ( 'other-trade' === $case ? 'status_ignored' : 'stale_ignored' ) === $action( $response )
                    && $before === $wpdb->value && $row_before === CastFixture::$row && 0 === CastFixture::$paid_transitions && 0 === $hooks() && [] !== $warned, [ 'data' => $response->get_data() ] + $state() );
            }
        }
        // 合併整合：非成功狀態改經 Core 狀態轉換寫入，寫不進去用 Core 轉換回錯誤來模擬（付款明細 CAS 的資料庫錯誤不在這條路上）。
        CastFixture::reset(); $request = CastFixture::callback( 100 ); CastFixture::$transition_errors = 1; $first = $call( $request ); $second = $call( $request );
        CastFixture::check( 'O3-OWNED-WRITE-FAIL', 'owned non-success whose write fails still asks for a resend (500), resend applies it', $is_retry( $first ) && $is_ack( $second ) && 'mark_failed' === $action( $second ) && 'failed' === CastFixture::$row['status'], [ 'first' => $first->get_data(), 'second' => $second->get_data() ] + $state() );

        // ── 官方 OrderStatusCode ──
        foreach ( [ 100 => [ 'failed', 'mark_failed' ], 101 => [ 'offline_payment', 'mark_pending_offline' ], 102 => [ 'pending', 'status_recorded' ] ] as $code => [ $expected_status, $expected_action ] ) {
            CastFixture::reset(); $response = $call( CastFixture::callback( $code ) );
            CastFixture::check( 'O1-CALLBACK', 'callback ' . $code . ' follows official meaning', $is_ack( $response ) && $expected_action === $action( $response ) && $expected_status === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions
                && ( 102 !== $code || ( 0 === $hooks() && 'not_found（訂單編號不存在）' === ( CastFixture::detail()['ys_jkopay_status_label'] ?? null ) ) ), [ 'data' => $response->get_data() ] + $state() );
        }
        foreach ( [ 101, 102 ] as $code ) {
            CastFixture::reset(); CastFixture::$inquiry_object['status'] = $code; $result = $query();
            CastFixture::check( 'O1-QUERY', 'inquiry ' . $code . ' holds (not paid yet / unknown order is never failed or settled)', false === ( $result['handled'] ?? null ) && 'pending' === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions && [] === CastFixture::$events, [ 'result' => $result ] + $state() );
        }

        // ── 查單官方巢狀回包、只取自己那筆、Core 拒收也留紀錄 ──
        CastFixture::reset(); CastFixture::$inquiry_object = [ 'transactions' => [ [ 'platform_order_id' => 'YS7T1', 'status' => 0, 'tradeNo' => 'T-7', 'trans_time' => '2026-12-06 03:20:00', 'final_price' => '100' ] ] ];
        $result = $query(); $recorded = $events( 'jkopay_query_paid' );
        CastFixture::check( 'O2-NESTED', 'official nested inquiry settles once and leaves a query-paid order event', true === ( $result['handled'] ?? null ) && 'processing' === CastFixture::$row['status'] && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls
            && 1 === count( $recorded ) && 'T-7' === ( $recorded[0]['data']['meta']['trade_no'] ?? null ) && 1 === preg_match( '/^jkopay_query_paid:[0-9a-f]{64}$/D', (string) ( $recorded[0]['key'] ?? '' ) ), [ 'result' => $result ] + $state() );
        CastFixture::reset(); CastFixture::$inquiry_object = [ 'transactions' => [ [ 'platform_order_id' => 'OTHER-ORDER', 'status' => 0, 'tradeNo' => 'X-1', 'final_price' => '100' ], [ 'platform_order_id' => 'YS7T1', 'status' => 101 ] ] ];
        $result = $query();
        CastFixture::check( 'O2-NESTED-OWN-ROW', 'nested inquiry reads only the row for this platform order', false === ( $result['handled'] ?? null ) && 'pending' === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions && [] === CastFixture::$events, [ 'result' => $result ] + $state() );
        CastFixture::reset(); CastFixture::$inquiry_object = [ 'transactions' => [ [ 'platform_order_id' => 'YS7T1', 'status' => 0, 'tradeNo' => 'T-7', 'final_price' => '1' ] ] ];
        $result = $query(); $recorded = $events( 'jkopay_query_paid' );
        CastFixture::check( 'O2-QUERY-REJECT-RECORDED', 'query-confirmed success rejected by Core still leaves an order event and never permits timeout', false === ( $result['handled'] ?? null ) && false === ( $result['allow_timeout'] ?? null ) && 0 === CastFixture::$paid_transitions && 1 === count( $recorded ), [ 'result' => $result ] + $state() );
        CastFixture::reset(); CastFixture::$event_fail = true; $result = $query();
        CastFixture::check( 'O2-QUERY-EVENT-FAIL', 'query event write failure logs CRITICAL and still hands paid to Core', true === ( $result['handled'] ?? null ) && 1 === CastFixture::$paid_transitions && 1 === count( $criticals( 'payment_reconcile' ) ), [ 'result' => $result ] + $state() );

        // ── 外掛不得自己寫裸等值 CAS；寫入一律經 Core mutate（CAST 比對） ──
        $bare = [];
        foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $plugin . '/src', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
            if ( ! str_ends_with( (string) $file, '.php' ) ) { continue; }
            $text = (string) file_get_contents( (string) $file );
            if ( 1 === preg_match( '/payment_detail\s*=\s*%s|\$wpdb\s*->\s*(query|update)\s*\(/', $text ) ) { $bare[] = basename( (string) $file ); }
        }
        CastFixture::reset(); $response = $call( CastFixture::callback() );
        $detail_updates = array_values( array_filter( CastFixture::$queries, static fn( array $q ): bool => str_contains( $q['sql'], 'payment_detail' ) && str_contains( $q['sql'], 'WHERE' ) ) );
        $all_cast = [] !== $detail_updates && [] === array_filter( $detail_updates, static fn( array $q ): bool => 1 !== preg_match( '/WHERE .*CAST\(\s*CAST\(\s*payment_detail AS CHAR\s*\)\s*AS BINARY\s*\)\s*=\s*CAST\(\s*%s AS BINARY\s*\)/s', $q['sql'] ) );
        CastFixture::check( 'H1-NO-BARE-CAS', 'addon src has no bare payment_detail compare or direct wpdb writes; every detail UPDATE uses the Core CAST compare', [] === $bare && $all_cast && $is_ack( $response ), [ 'bare' => $bare, 'updates' => count( $detail_updates ) ] );

        // ── 成功款寫不進去回 500 '999'；寫進去才 000 ──
        foreach ( [ 'query_errors' => 1, 'lost_queries' => 100 ] as $fault => $count ) {
            CastFixture::reset(); $request = CastFixture::callback(); $wpdb->{$fault} = $count; $first = $call( $request ); $wpdb->{$fault} = 0;
            CastFixture::check( 'H2-NOT-PERSISTED', $fault . ': success not persisted answers 500/999, resend settles once', $is_retry( $first ) && 0 === CastFixture::$paid_transitions && $settle_three( $request ), [ 'first' => $first->get_data() ] + $state() );
        }

        // ── 非數字狀態不算成功（通知的 status 與已存的 last_status 都一樣） ──
        foreach ( [ 'P', 'S', 'F', '', '0abc', ' 0', '00', '-0', '0.0', '0e1', "0\n", 0.0, false, [] ] as $raw ) {
            $shown = get_debug_type( $raw ) . ':' . json_encode( $raw, JSON_PRESERVE_ZERO_FRACTION );
            CastFixture::reset(); $response = $call( CastFixture::callback( $raw ) );
            CastFixture::check( 'H3-NOTIFY-NONNUMERIC', 'notify status ' . $shown . ' is never success', 0 === CastFixture::$paid_transitions && 'pending' === CastFixture::$row['status'] && [] === CastFixture::observations(), [ 'http' => $response->get_status() ] + $state() );
            CastFixture::reset( [ '_ys_jkopay_trade_no' => 'T-7', '_ys_jkopay_last_status' => $raw ] );
            CastFixture::check( 'H3-STORED-NONNUMERIC', 'stored last_status ' . $shown . ' is treated as unprocessed: first success settles', $settle_three( CastFixture::callback() ), $state() );
        }
        CastFixture::reset( [ '_ys_jkopay_last_status' => 'P' ] ); CastFixture::$entry_object['tradeNo'] = 'T-7'; $created = $create();
        CastFixture::check( 'H3-CHECKOUT-P-THEN-SUCCESS', "checkout stored 'P', Entry carried the same tradeNo: first success settles", true === ( $created['success'] ?? null ) && $settle_three( CastFixture::callback() ), $state() );

        // ── 冪等不得吃掉重送（500 → 200 入帳 → 200 不重複、hook 一次） ──
        CastFixture::reset(); CastFixture::$transition_errors = 1; $request = CastFixture::callback(); $first = $call( $request );
        $second = $call( $request ); $third = $call( $request );
        CastFixture::check( 'H4-RESEND-SEQUENCE', 'failed first write then resend settles once; later resend is noop with one provider hook', $is_retry( $first ) && $is_ack( $second ) && 'mark_paid' === $action( $second ) && $is_ack( $third ) && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls && 1 === $hooks(), [ 'first' => $first->get_data(), 'third' => $third->get_data() ] + $state() );

        // 合併整合：Core 低於外掛最低版本（2.69.9）時，上面依賴建單與入帳的格不會過（外掛在這種 Core 上不送 Entry、成功款記帳不入帳）；
        // 這裡改核這種 Core 上的實際行為，收了錢一定有紀錄。
        $core_ready = CastFixture::core_ready();
        if ( ! $core_ready ) { CastFixture::below_min_contract( $gateway ); }

        $fail = count( array_filter( CastFixture::$results, static fn( array $row ): bool => ! $row['pass'] ) );
        echo json_encode( [ 'harness' => 'v125', 'core_root' => $core, 'plugin_root' => $plugin, 'core_meets_minimum' => $core_ready, 'checks' => count( CastFixture::$results ), 'fail' => $fail ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
        exit( 0 === $fail ? 0 : 1 );
    } catch ( \Throwable $error ) {
        fwrite( STDERR, 'HARNESS_ERROR ' . get_class( $error ) . ': ' . $error->getMessage() . PHP_EOL . $error->getTraceAsString() . PHP_EOL );
        exit( 2 );
    }
}
