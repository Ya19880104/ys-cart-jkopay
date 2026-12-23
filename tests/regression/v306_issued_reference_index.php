<?php
declare( strict_types=1 );

namespace YangSheep\Ecommerce\Services\Payment {
	final class YSPaymentMerchantTradeNo {
		public static array $result = [ 'state' => 'missing', 'order' => null ];
		public static array $calls = [];
		public static function find_issued_order( string $provider, string $reference ): array {
			self::$calls[] = [ $provider, $reference ];
			return self::$result;
		}
		public static function issued( array $detail, string $provider, string $reference ): bool {
			return ( $detail['reserved_without_index'] ?? null ) === $reference;
		}
		public static function index_issued_reference( int $order_id, string $provider, string $reference ): bool { return true; }
	}
}
namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static array $rows = [];
		public static array $reads = [];
		public static function table(): string { return 'test_orders'; }
		public static function forget( int $id ): void {}
		public static function find( int $id ): ?object { self::$reads[] = $id; return self::$rows[ $id ] ?? null; }
		public static function find_by_number( string $number ): ?object {
			self::$reads[] = $number;
			foreach ( self::$rows as $row ) {
				if ( $number === $row->order_number ) { return $row; }
			}
			return null;
		}
	}
}
namespace {
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentMerchantTradeNo as Core;
	use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentAttempt as Attempt;

	define( 'ABSPATH', __DIR__ );
	require dirname( __DIR__, 2 ) . '/src/Gateway/Jkopay/YSJkopayPaymentAttempt.php';
	require dirname( __DIR__, 2 ) . '/src/Api/YSJkopayCallbackController.php';
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	$wpdb = new class {
		public bool $ready = true;
		public string $last_error = '';
		public int $scans = 0;
		public function prepare( string $sql, mixed ...$args ): string { return $sql; }
		public function get_results( string $sql ): array { ++$this->scans; return []; }
	};
	$failed = 0;
	$check = static function ( string $label, bool $passed ) use ( &$failed ): void {
		echo ( $passed ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		$failed += (int) ! $passed;
	};
	$reflection = new ReflectionMethod( YSJkopayCallbackController::class, 'lookup_order' );
	$lookup = static fn( string $number ): array => $reflection->invoke( null, $number, Attempt::parse_order_id( $number ) );
	$new = 'EC001-1';
	$row = (object) [ 'id' => 1, 'order_number' => 'EC001', 'payment_detail' => json_encode( [ Attempt::NUMBER_KEY => $new ] ) ];
	YSOrder::$rows[1] = $row;
	Core::$result = [ 'state' => 'found', 'order' => $row ];
	$check( 'New exact number uses core mapping without a JSON or order-number query.', $row === $lookup( $new )['order'] && [ [ 'jkopay', $new ] ] === Core::$calls && [] === YSOrder::$reads && 0 === $wpdb->scans );
	$check( 'A core result still requires the exact persisted JKOPay number.', 'missing' === $lookup( 'ec001-1' )['state'] );
	Core::$result = [ 'state' => 'error', 'order' => null ];
	$check( 'Core error has a distinguishable reason and never falls back.', 'error' === $lookup( $new )['state'] && [] === YSOrder::$reads && 0 === $wpdb->scans );
	Core::$result = [ 'state' => 'missing', 'order' => null ];
	$legacy = (object) [ 'id' => 8, 'order_number' => 'OLD1', 'payment_detail' => '{}' ];
	YSOrder::$rows[8] = $legacy;
	$check( 'Legacy storefront number can reach review only through exact order number lookup.', $legacy === $lookup( 'OLD1' )['order'] && [ 'OLD1' ] === YSOrder::$reads && 0 === $wpdb->scans );
	$embedded = 'YSJ8A0123456789ABCDEF';
	$check( 'Embedded legacy number keeps its primary-key-only path.', $legacy === $lookup( $embedded )['order'] && [ 'OLD1', 8 ] === YSOrder::$reads && 0 === $wpdb->scans );
	$legacy->payment_detail = json_encode( [ Attempt::NUMBER_KEY => $embedded, 'reserved_without_index' => $embedded ] );
	$check( 'A reservation missing its index cannot use the old embedded ID path.', 'reference_not_indexed' === $lookup( $embedded )['reason'] );
	$settings = file_get_contents( dirname( __DIR__, 2 ) . '/src/Gateway/Jkopay/YSJkopaySettings.php' );
	$check( 'The settings page does not mention the order-number format on any core.', ! str_contains( $settings, '編號統一' ) && ! str_contains( $settings, 'index_issued_reference' ) );
	exit( $failed > 0 ? 1 : 0 );
}
