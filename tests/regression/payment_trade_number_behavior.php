<?php

declare( strict_types=1 );

namespace {
	use YangSheep\Ecommerce\Services\Payment\YSPaymentAttempt;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo;
	use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentAttempt;
	use YangSheep\YSCartJkopay\Plugin;

	$options = getopt( '', [ 'core-root:', 'plugin-root:' ] );
	$GLOBALS['d10_core_root']   = (string) ( $options['core-root'] ?? '' );
	$GLOBALS['d10_plugin_root'] = (string) ( $options['plugin-root'] ?? dirname( __DIR__, 2 ) );
	if ( '' === $GLOBALS['d10_core_root'] ) {
		throw new \RuntimeException( 'Specify --core-root.' );
	}
	require __DIR__ . '/../Support/d10-attempt-binding-fixture.php';
	require_once $GLOBALS['d10_core_root'] . '/src/Services/Payment/YSPaymentMerchantTradeNo.php';

	$failed = 0;
	$check = static function ( string $label, bool $passed, array $facts = [] ) use ( &$failed ): void {
		echo ( $passed ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		if ( ! $passed && [] !== $facts ) {
			echo wp_json_encode( $facts, JSON_UNESCAPED_UNICODE ) . "\n";
		}
		$failed += $passed ? 0 : 1;
	};
	$sent = static fn( int $index ): string => (string) ( D10::calls( '/platform/entry' )[ $index ]['payload']['platform_order_id'] ?? '' );
	$confirm = static fn( string $id ): bool => true === ( YSJkopayCallbackController::handle_confirm( new WP_REST_Request( wp_json_encode( [ 'platform_order_id' => $id ] ) ) )->get_data()['valid'] ?? null );
	$pre_send = [];
	D10::$on_http = static function ( string $path, array $payload ) use ( &$pre_send ): void {
		if ( '/platform/entry' !== $path ) {
			return;
		}
		$extra = json_decode( $payload['extra_info'] ?? '', true );
		$found = D10::detail( (int) ( $extra['order_id'] ?? 0 ) );
		$pre_send[] = ( $found[ YSJkopayPaymentAttempt::NUMBER_KEY ] ?? null ) === $payload['platform_order_id']
			&& ( $found['mer_trade_no'] ?? null ) === $payload['platform_order_id']
			&& YSPaymentMerchantTradeNo::issued( $found, 'jkopay', $payload['platform_order_id'] );
	};

	Plugin::instance()->init();
	D10::seed( 1, [ 'order_number' => 'EC261214001' ] );
	$first = d10_checkout( 1 );
	d10_pay( 1, $first );
	$GLOBALS['d10_options'][ YSPaymentMerchantTradeNo::SITE_PREFIX_OPTION ] = 'ALT';
	d10_pay( 1, $first );
	$check( 'First Entry uses the order number; changing the prefix cannot rename a submitted attempt.', 'EC261214001' === $sent( 0 ) && $sent( 0 ) === $sent( 1 ) );
	unset( $GLOBALS['d10_options'][ YSPaymentMerchantTradeNo::SITE_PREFIX_OPTION ] );
	d10_expire( 1 );
	d10_pay( 1, d10_repay( 1 ) );
	$check( 'A second attempt uses -1 and persists the exact sent value.', 'EC261214001-1' === $sent( 2 ) && $sent( 2 ) === ( D10::detail( 1 )[ YSJkopayPaymentAttempt::NUMBER_KEY ] ?? null ) );
	$check( 'Old attempt cannot authorize payment; current exact attempt authorizes.', ! $confirm( 'EC261214001' ) && $confirm( 'EC261214001-1' ) );
	$late = d10_callback( d10_tx( 'EC261214001', 0, 'OLDTRADE', '440' ) );
	$check( 'Late paid old number with a mismatched amount is recorded without settling the current attempt.', 200 === $late->get_status() && 'pending' === D10::status( 1 ) && [] !== D10::ledger( 1 ), [ $late->get_status(), $late->get_data(), D10::status( 1 ), array_slice( D10::$logs, -3 ) ] );

	// Another order cannot claim a number already indexed to the original order.
	$conflicting = [ YSJkopayPaymentAttempt::ISSUED_KEY => [ 'EC261214001-1' ] ];
	YSPaymentMerchantTradeNo::remember( $conflicting, 'jkopay', 'conflicting-operation', 'EC261214001-1' );
	D10::seed( 2, [ 'order_number' => 'UNRELATED', 'payment_detail' => wp_json_encode( $conflicting ) ] );
	$check( 'A competing reservation cannot replace the index owner, and casing is exact.',
		! YSPaymentMerchantTradeNo::index_issued_reference( 2, 'jkopay', 'EC261214001-1' )
			&& $confirm( 'EC261214001-1' ) && ! $confirm( 'ec261214001-1' ) );
	D10::set_detail( 2, [] );
	$paid = d10_callback( d10_tx( 'EC261214001-1', 0, 'CURRENTTRADE' ) );
	$check( 'Only the exact current value settles.', 200 === $paid->get_status() && 'processing' === D10::status( 1 ), [ $paid->get_status(), $paid->get_data(), D10::status( 1 ), array_slice( D10::$logs, -3 ) ] );
	$unbound = d10_callback( d10_tx( 'UNRELATED', 0, 'UNBOUNDTRADE' ) );
	$check( 'An order number alone is not proof of a previously sent payment.', 200 === $unbound->get_status() && 'pending' === D10::status( 2 ) );

	D10::seed( 3, [ 'order_number' => str_repeat( 'A', 61 ) ] );
	$attempt = d10_checkout( 3 );
	d10_pay( 3, $attempt );
	$fallbacks = array_values( array_filter( D10::$events, static fn( array $event ): bool => 'payment_reference_fallback' === $event['action'] ) );
	$check( 'An over-length number keeps the legacy fallback and records the reason.', $sent( 3 ) === d10_number( 3, $attempt['operation_key'] ) && 1 === count( $fallbacks ) && 3 === $fallbacks[0]['order_id'] );

	$issued = [];
	YSPaymentMerchantTradeNo::remember( $issued, 'ecpay', 'previous-provider-operation', 'EC261214004' );
	D10::seed( 4, [ 'order_number' => 'EC261214004', 'payment_detail' => wp_json_encode( $issued ) ] );
	$reset = d10_checkout( 4 );
	d10_pay( 4, $reset );
	$check( 'A reset generation after a different provider issued the bare number uses the next suffix.', 1 === $reset['attempt']['generation'] && 'EC261214004-1' === $sent( 4 ) );

	D10::seed( 5, [ 'order_number' => 'EC261214005' ] );
	d10_checkout( 5 );
	$unissued = YSPaymentMerchantTradeNo::entries( D10::detail( 5 ) );
	d10_expire( 5 );
	$after_abandon = d10_repay( 5 );
	d10_pay( 5, $after_abandon );
	$check( 'Moving past a reservation that never sent Entry does not consume the bare number.', [] === $unissued && 2 === $after_abandon['attempt']['generation'] && 'EC261214005' === $sent( 5 ) );
	$check( 'Every Entry request uses the exact number already saved by the payment transaction.', array_fill( 0, 6, true ) === $pre_send );

	D10::seed( 6, [ 'order_number' => 'EC261214006' ] );
	$blocked = d10_checkout( 6 );
	$GLOBALS['wpdb']->reference_writable = false;
	d10_pay( 6, $blocked );
	$check( 'An unconfirmed index write never makes an Entry request.', 6 === count( D10::calls( '/platform/entry' ) ) );
	$GLOBALS['wpdb']->reference_writable = true;

	exit( $failed > 0 ? 1 : 0 );
}
