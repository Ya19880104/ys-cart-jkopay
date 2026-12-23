<?php
/**
 * 街口通知找單分清「讀錯」與「查無」。
 *
 * 借用 status-cast 替身（找單經 $wpdb->get_row，order_number 這句不清 last_error），
 * Core lifecycle／detail CAS 用 --core-root 指定的原始碼。不開資料庫、不連網。
 *
 * 用法：php -n -d sys_temp_dir=<暫存目錄> v124_jkopay_notify_not_found_contract.php --plugin-root=<外掛> --core-root=<Core 匯出>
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
        // 合併整合：外掛類別改由夾具統一載入（多了付款嘗試與最低核心版本）。
        cast_require_plugin( $plugin, $core );

        $signed = static function ( array $transaction ): WP_REST_Request {
            $body = wp_json_encode( [ 'transaction' => $transaction, 'result' => '000' ], JSON_PRESERVE_ZERO_FRACTION );
            $client = new \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayClient();
            return new WP_REST_Request( $body, [ 'digest' => $client->sign_payload( $body ) ] );
        };
        // 未攔住的例外記成 HTTP 0（失敗），讓單格變紅而不是整支測具中止。
        $call = static function ( WP_REST_Request $request ): WP_REST_Response {
            try { return CastFixture::call( $request ); } catch ( \Throwable $error ) { return new WP_REST_Response( [ 'result' => 'uncaught', 'error' => get_class( $error ) . ': ' . $error->getMessage() ], 0 ); }
        };
        $webhook_logs = static fn( string $level ): array => array_values( array_filter( CastFixture::$logs, static fn( array $l ): bool => $level === $l['level'] && 'jkopay_webhook' === ( $l['args'][0] ?? '' ) ) );
        $criticals = static fn(): array => array_values( array_filter( $webhook_logs( 'error' ), static fn( array $l ): bool => str_starts_with( (string) ( $l['args'][1] ?? '' ), 'CRITICAL:' ) ) );
        $plain_errors = static fn(): array => array_values( array_filter( $webhook_logs( 'error' ), static fn( array $l ): bool => ! str_starts_with( (string) ( $l['args'][1] ?? '' ), 'CRITICAL:' ) ) );
        $keys = static function ( array $log ): array { $k = array_keys( is_array( $log['args'][2] ?? null ) ? $log['args'][2] : [] ); sort( $k ); return $k; };
        $seen = static fn( WP_REST_Response $r ): array => [ 'http' => $r->get_status(), 'data' => $r->get_data(), 'status' => CastFixture::$row['status'], 'paid' => CastFixture::$paid_transitions, 'lookups' => CastFixture::$lookups, 'logs' => CastFixture::$logs ];
        $is_retry = static fn( WP_REST_Response $r ): bool => 500 === $r->get_status() && '999' === ( $r->get_data()['result'] ?? null );
        $is_ack = static fn( WP_REST_Response $r ): bool => 200 === $r->get_status() && '000' === ( $r->get_data()['result'] ?? null );

        // 付款成功（0／'0'）乾淨查無 → 500 '999'，一筆 CRITICAL，紀錄只含有界欄位。
        // 合併整合：紀錄另帶 parsed_order_id（號碼裡解析出的訂單 ID；舊格式號碼為 0）與狀態；查無也另記一筆 warning（所有狀態都記）。
        // 1.1.11：查無也帶原因碼 reason（跟讀錯那則一樣）；這裡核心沒有付款編號索引，舊格式號碼查詢成功、零列＝no_row。
        foreach ( [ 0, '0' ] as $success ) {
            CastFixture::reset(); $wpdb->order_visible = false;
            $request = CastFixture::callback( $success ); $response = $call( $request );
            $critical = $criticals(); $context = $critical[0]['args'][2] ?? [];
            $flat = json_encode( CastFixture::$logs );
            CastFixture::check( 'T-JK-1', 'success ' . get_debug_type( $success ) . ' clean missing order retries with one bounded CRITICAL', $is_retry( $response ) && 1 === count( $critical ) && [ 'final_price', 'parsed_order_id', 'platform_order_id', 'reason', 'status', 'trade_no' ] === $keys( $critical[0] ?? [] )
                && 'YS7T1' === ( $context['platform_order_id'] ?? null ) && 'T-7' === ( $context['trade_no'] ?? null ) && '100' === ( $context['final_price'] ?? null ) && 0 === ( $context['parsed_order_id'] ?? null ) && 0 === ( $context['status'] ?? null ) && 'no_row' === ( $context['reason'] ?? null )
                && [] === $plain_errors() && 1 === CastFixture::$lookups && 0 === CastFixture::$paid_transitions && 'pending' === CastFixture::$row['status']
                && ! str_contains( $flat, $request->get_header( 'digest' ) ) && ! str_contains( $flat, 'synthetic-secret' ) && ! str_contains( $flat, '"transaction"' ), $seen( $response ) );
        }
        // 合併整合：platform_order_id 超過 60 字元在驗章後就回 400（號碼格式核對），走不到找單；
        // 有界截斷改用 60 字元的號碼（整段保留）＋超長交易序號（截 64）＋超長金額（截 32）核。
        CastFixture::reset(); $wpdb->order_visible = false;
        $response = $call( $signed( [ 'platform_order_id' => str_repeat( 'P', 61 ), 'tradeNo' => 'T-7', 'final_price' => '100', 'status' => 0 ] ) );
        CastFixture::check( 'T-JK-1-OVERLONG-NUMBER', 'platform_order_id over 60 characters is rejected 400 before any lookup', 400 === $response->get_status() && 0 === CastFixture::$lookups && [] === $criticals(), $seen( $response ) );
        CastFixture::reset(); $wpdb->order_visible = false;
        $response = $call( $signed( [ 'platform_order_id' => str_repeat( 'P', 60 ), 'tradeNo' => str_repeat( 'T', 80 ), 'final_price' => str_repeat( '9', 40 ), 'status' => 0 ] ) );
        $context = $criticals()[0]['args'][2] ?? [];
        CastFixture::check( 'T-JK-1-BOUNDED', 'CRITICAL facts are bounded to 64/64/32 bytes', $is_retry( $response ) && 1 === count( $criticals() ) && str_repeat( 'P', 60 ) === ( $context['platform_order_id'] ?? null ) && str_repeat( 'T', 64 ) === ( $context['trade_no'] ?? null ) && str_repeat( '9', 32 ) === ( $context['final_price'] ?? null ), $seen( $response ) );
        CastFixture::reset(); $wpdb->order_visible = false;
        $response = $call( $signed( [ 'platform_order_id' => 'YS7T1', 'tradeNo' => 'T-7', 'final_price' => [ 'nested' => '100' ], 'status' => 0 ] ) );
        $context = $criticals()[0]['args'][2] ?? [];
        CastFixture::check( 'T-JK-1-NONSCALAR-PRICE', 'non-scalar final_price is recorded as empty string', $is_retry( $response ) && '' === ( $context['final_price'] ?? null ), $seen( $response ) );

        // 非成功狀態乾淨查無 → 200 '000'，不記 CRITICAL。
        foreach ( [ 100, '100', 101, '101', 102, '102' ] as $nonpayment ) {
            CastFixture::reset(); $wpdb->order_visible = false; $response = $call( CastFixture::callback( $nonpayment ) );
            CastFixture::check( 'T-JK-2', 'non-success ' . get_debug_type( $nonpayment ) . ':' . $nonpayment . ' clean missing order is acknowledged', $is_ack( $response ) && [] === $criticals() && [] === $plain_errors() && 1 === count( $webhook_logs( 'warning' ) ) && 1 === CastFixture::$lookups && 'pending' === CastFixture::$row['status'], $seen( $response ) );
        }

        // 讀錯（查前 ready=false、last_error、例外、查詢中斷線）不論狀態都 500，不記 CRITICAL、不當查無。
        // 合併整合：查詢錯誤的原因碼是 query_error；紀錄另帶 parsed_order_id。
        foreach ( [ 'ready_false' => 'connection', 'error' => 'query_error', 'throw' => 'exception', 'disconnect' => 'connection' ] as $fault => $reason ) {
            foreach ( [ 0, 101 ] as $status ) {
                CastFixture::reset();
                if ( 'ready_false' === $fault ) { $wpdb->ready = false; } else { $wpdb->lookup_fault = $fault; }
                $response = $call( CastFixture::callback( $status ) );
                $errors = $plain_errors(); $context = $errors[0]['args'][2] ?? [];
                CastFixture::check( 'T-JK-3', $fault . ' with status ' . $status . ' is a read error (500, bounded error log, no CRITICAL)', $is_retry( $response ) && [] === $criticals() && 1 === count( $errors )
                    && [ 'final_price', 'parsed_order_id', 'platform_order_id', 'reason', 'status', 'trade_no' ] === $keys( $errors[0] ?? [] ) && $reason === ( $context['reason'] ?? null ) && $status === ( $context['status'] ?? null )
                    && ( 'ready_false' === $fault ? 0 : 1 ) === CastFixture::$lookups && 0 === CastFixture::$paid_transitions && 'pending' === CastFixture::$row['status'], $seen( $response ) );
            }
        }

        // handler 拋例外、未落盤、Core 轉換失敗 → 500（不是 503）。
        // 合併整合：非付款通知（101）推進時丟例外只記一般錯誤（沒有收到錢）；付款成功通知入帳途中丟例外才記 CRITICAL。
        CastFixture::reset(); $wpdb->throw_reads = 1; $response = $call( CastFixture::callback( 101 ) );
        CastFixture::check( 'T-JK-4-EXCEPTION', 'non-payment handler exception never ACKs: 500 with one plain error', $is_retry( $response ) && [] === $criticals() && 1 === count( $plain_errors() ) && 'pending' === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions, $seen( $response ) );
        CastFixture::reset(); CastFixture::$transition_throws = 1; $response = $call( CastFixture::callback() );
        CastFixture::check( 'T-JK-4-SUCCESS-EXCEPTION', 'success settlement exception never ACKs: 500 with one CRITICAL', $is_retry( $response ) && 1 === count( $criticals() ) && 'pending' === CastFixture::$row['status'] && 0 === CastFixture::$paid_transitions, $seen( $response ) );
        CastFixture::reset(); $wpdb->query_errors = 1; $response = $call( CastFixture::callback() );
        CastFixture::check( 'T-JK-4-NOT-PERSISTED', 'observation not persisted returns 500 not 503', $is_retry( $response ) && 0 === CastFixture::$paid_transitions, $seen( $response ) );
        CastFixture::reset(); CastFixture::$transition_errors = 1; $response = $call( CastFixture::callback() );
        CastFixture::check( 'T-JK-4-CORE-ERROR', 'Core transition error returns 500 not 503', $is_retry( $response ) && 0 === CastFixture::$paid_transitions, $seen( $response ) );

        // 查前殘留 last_error、查詢本身成功 → 照實際結果判（查無 200／找到入帳），不誤判讀錯。
        CastFixture::reset(); $wpdb->order_visible = false; $wpdb->last_error = 'stale earlier failure';
        $response = $call( CastFixture::callback( 101 ) );
        CastFixture::check( 'T-JK-5-MISSING', 'stale last_error before a clean zero-row lookup is MISSING (200)', $is_ack( $response ) && [] === $plain_errors() && [] === $criticals(), $seen( $response ) );
        CastFixture::reset(); $wpdb->last_error = 'stale earlier failure';
        $response = $call( CastFixture::callback() );
        CastFixture::check( 'T-JK-5-FOUND', 'stale last_error before a clean found lookup still settles once', $is_ack( $response ) && 1 === CastFixture::$paid_transitions && 'processing' === CastFixture::$row['status'] && [] === $plain_errors(), $seen( $response ) );

        // 查無 500 之後訂單可見，同一份重送 → 200，只入帳一次。
        CastFixture::reset(); $wpdb->order_visible = false; $request = CastFixture::callback();
        $first = $call( $request ); $wpdb->order_visible = true; $second = $call( $request ); $third = $call( $request );
        CastFixture::check( 'T-JK-6', 'missing-then-visible order: same signed resend settles exactly once', $is_retry( $first ) && $is_ack( $second ) && $is_ack( $third ) && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls && 1 === count( CastFixture::observations() ), [ 'first' => $first->get_status(), 'second' => $second->get_status(), 'third' => $third->get_status(), 'paid' => CastFixture::$paid_transitions ] );

        // v1.1.9 只比 trade_no＋last_status 兩欄的冪等捷徑核對——Core 未入帳時回 500，重送仍入帳一次。
        // 合併整合：兩欄改在 Core 入帳那一句 CAS 一起寫（不再先寫），Core 轉換失敗後兩欄都沒有，捷徑無從吞掉重送。
        CastFixture::reset(); CastFixture::$transition_errors = 1; $request = CastFixture::callback();
        $first = $call( $request ); $after_first = CastFixture::detail(); $status_after_first = CastFixture::$row['status'];
        $second = $call( $request ); $third = $call( $request );
        CastFixture::check( 'T-JK-7', 'failed Core transition leaves no two-field marker that could swallow the resend', $is_retry( $first ) && ! array_key_exists( '_ys_jkopay_trade_no', $after_first ) && ! array_key_exists( '_ys_jkopay_last_status', $after_first ) && 'pending' === $status_after_first,
            [ 'first' => $first->get_status(), 'marker' => [ $after_first['_ys_jkopay_trade_no'] ?? null, $after_first['_ys_jkopay_last_status'] ?? null ], 'status' => $status_after_first ] );
        CastFixture::check( 'T-JK-7-RESEND', 'resend after two-field marker settles exactly once', $is_ack( $second ) && $is_ack( $third ) && 1 === CastFixture::$paid_transitions && 1 === CastFixture::$effect_calls, [ 'second' => $second->get_status(), 'third' => $third->get_status(), 'paid' => CastFixture::$paid_transitions ] );

        // 範圍外不變：伺服器缺憑證仍 503。
        CastFixture::reset(); $request = CastFixture::callback(); CastFixture::$unconfigured = true; $response = $call( $request );
        CastFixture::check( 'T-JK-UNCONFIGURED', 'gateway not configured stays 503', 503 === $response->get_status() && 0 === CastFixture::$lookups, $seen( $response ) );

        $fail = count( array_filter( CastFixture::$results, static fn( array $row ): bool => ! $row['pass'] ) );
        echo json_encode( [ 'harness' => 'v124', 'core_root' => $core, 'plugin_root' => $plugin, 'checks' => count( CastFixture::$results ), 'fail' => $fail ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
        exit( 0 === $fail ? 0 : 1 );
    } catch ( \Throwable $error ) {
        fwrite( STDERR, 'HARNESS_ERROR ' . get_class( $error ) . ': ' . $error->getMessage() . PHP_EOL . $error->getTraceAsString() . PHP_EOL );
        exit( 2 );
    }
}
