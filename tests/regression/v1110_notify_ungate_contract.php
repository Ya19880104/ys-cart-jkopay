<?php
/**
 * 街口付款通知路由與對帳器不綁方式開關。
 *
 * 店家關掉街口付款方式（或供應商、能力開關），只代表不再開放新結帳；已下單、還沒付款的單仍要收得到入帳通知，
 * 逾時前仍要能向街口補查。付款通知路由與對帳器只看「外掛已載入、憑證已設定」。
 *
 * A：方式全關、憑證已設：路由與對帳器都在；舊單的通知經由註冊的路由入帳；對帳器查得到已付款。
 * B：憑證未設：對帳器不註冊；路由照樣註冊，但在驗章、找單之前回 503，不入帳。
 * C：簽章錯誤：回 401、不碰訂單，並計入錯簽章限流桶；超過時回 429。驗章通過的通知不計入錯簽章限流桶。
 * D：供應商或方式關掉、憑證還在時照樣登記街口閘道，先前已付款的單才能線上退款；供應商關掉、憑證也清掉才不登記。
 *    新單與重新付款選不選得到，看核心的三層開關，見 v1111_refund_after_disable_behavior。
 * E：已付單重送：200、不重複入帳、付款狀態變更 hook 只發一次（以核心 CAS 為準）；D10 起處理標記與入帳同一句寫入，
 *    hook 只在核心回 applied 時發。
 *
 * 借用 notify-settlement-fixture 的替身。供應商三層開關、閘道註冊表與 register_rest_route 用本檔的替身。
 * --core-root 時，入帳走核心原始 YSPaymentLifecycleService，對帳結果用核心 YSPaymentReconcileResult。
 * 不連 DB、不連街口、不碰站台。
 *
 * Run: php tests/regression/v1110_notify_ungate_contract.php [--core-root=<乾淨核心匯出>]
 */

declare( strict_types = 1 );

namespace YangSheep\Ecommerce\Core\Provider {
	/** 供應商三層開關替身：方式層要能力層開、能力層要供應商層開（同核心 is_method_enabled → is_capability_enabled → is_provider_enabled）。 */
	final class YSProviderLifecycleState {
		public static bool $provider = true;
		public static bool $capability = true;
		/** @var array<string,array<string,bool>> */
		public static array $methods = [];
		/** 每次查詢帶進來的 manifest id，用來確認讀的是外掛自己的真 manifest。 */
		public static array $manifest_ids = [];
		public static function is_provider_enabled( string $provider_id, ?array $manifest = null, bool $fresh = false ): bool {
			self::$manifest_ids[] = (string) ( $manifest['id'] ?? '' );
			return self::$provider;
		}
		public static function is_capability_enabled( string $provider_id, string $domain, ?array $manifest = null, bool $fresh = false ): bool {
			return self::is_provider_enabled( $provider_id, $manifest ) && self::$capability;
		}
		public static function is_method_enabled( string $domain, string $method_id, ?array $manifest = null, bool $fresh = false ): bool {
			return self::is_capability_enabled( (string) ( $manifest['id'] ?? '' ), $domain, $manifest ) && ! empty( self::$methods[ $domain ][ $method_id ] );
		}
	}
}

namespace YangSheep\Ecommerce\Gateways {
	/** 閘道註冊表替身：只記被註冊的類別。 */
	final class YSGatewayRegistry {
		public static array $registered = [];
		public static function register( object $gateway ): void { self::$registered[] = get_class( $gateway ); }
	}
}

namespace {
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
	use YangSheep\Ecommerce\Gateways\YSGatewayRegistry;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Services\Payment\YSPaymentLifecycleService;
	use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway;
	use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler;
	use YangSheep\YSCartJkopay\Plugin;

	/** 只記錄註冊了哪些路由與參數，鍵是 namespace＋route。 */
	function register_rest_route( string $namespace, string $route, array $args = [], bool $override = false ): bool {
		$GLOBALS['ungate_routes'][ $namespace . $route ] = $args;
		return true;
	}

	define( 'YS_NOTIFY_PROVIDER', 'jkopay' );
	define( 'YS_NOTIFY_FIXTURE_HELPERS_ONLY', true );
	require dirname( __DIR__ ) . '/Support/notify-settlement-fixture.php';

	if ( '' !== $core ) {
		require_once $core . '/src/Services/Payment/YSPaymentReconcileResult.php';
		require_once $core . '/src/Services/Payment/YSPaymentReconcilerInterface.php';
	}
	define( 'YS_CART_JKOPAY_DIR', $GLOBALS['notify_plugin_root'] . '/' );
	define( 'YS_CART_JKOPAY_VERSION', 'ungate-fixture' );
	define( 'YS_CART_JKOPAY_BASENAME', 'ys-cart-jkopay/ys-cart-jkopay.php' );
	require_once $GLOBALS['notify_plugin_root'] . '/src/Gateway/Jkopay/YSJkopayPaymentReconciler.php';
	require_once $GLOBALS['notify_plugin_root'] . '/src/Plugin.php';

	$route_key = 'ys-ecommerce-headless/v1/payment/jkopay/callback';
	$invalid_bucket = 'jkopay_callback_invalid_hmac';

	/**
	 * 一個情境：先 $boot() 重置訂單替身，再設三層開關與憑證，最後照 WordPress 載入順序叫外掛註冊路由、對帳器、閘道。
	 *
	 * @return array{0:WP_REST_Request,1:object}
	 */
	$scenario = static function ( bool $provider, bool $capability, bool $method_on, bool $configured ) use ( $boot ): array {
		$request = $boot();
		NotifyFixture::$configured = $configured;
		YSProviderLifecycleState::$provider     = $provider;
		YSProviderLifecycleState::$capability   = $capability;
		YSProviderLifecycleState::$methods      = [ 'payment' => $method_on ? [ 'ys_ec_jkopay' => true ] : [] ];
		YSProviderLifecycleState::$manifest_ids = [];
		YSGatewayRegistry::$registered          = [];
		$GLOBALS['ungate_routes']               = [];
		$registry = new class() {
			public array $items = [];
			public function register( object $reconciler ): void { $this->items[] = $reconciler; }
		};
		$plugin = Plugin::instance();
		$plugin->register_storefront_routes( 'ys-ecommerce-headless/v1' );
		$plugin->register_payment_reconciler( $registry );
		$plugin->register_gateway();
		return [ $request, $registry ];
	};

	/** 經由外掛真的註冊的路由送進請求；路由不存在回 null（等於 WordPress 回 404，不會進 callback）。 */
	$via_route = static function ( string $key, WP_REST_Request $request ): ?WP_REST_Response {
		$args = $GLOBALS['ungate_routes'][ $key ] ?? null;
		if ( ! is_array( $args ) || ! is_callable( $args['callback'] ?? null ) ) {
			return null;
		}
		return ( $args['callback'] )( $request );
	};

	$status_changed = static function (): int {
		return count( array_filter( NotifyFixture::$actions, static fn( string $name ): bool => 'ys_jkopay_payment_status_changed' === $name ) );
	};

	// ── A：方式關閉、憑證已設 ──
	[ $request, $registry ] = $scenario( true, true, false, true );
	$route_args = $GLOBALS['ungate_routes'][ $route_key ] ?? [];
	$check( 'A1', '街口方式關閉：付款通知 POST 路由仍註冊在 ys-ecommerce-headless/v1',
		'POST' === ( $route_args['methods'] ?? null )
		&& [ YSJkopayCallbackController::class, 'handle_callback' ] === ( $route_args['callback'] ?? null ) );
	$check( 'A2', '街口方式關閉：對帳器仍註冊（街口對帳器一個）',
		1 === count( $registry->items ) && $registry->items[0] instanceof YSJkopayPaymentReconciler );
	$check( 'A2', '開關判斷讀的是外掛自己的 manifest（ys_jkopay）',
		[] !== YSProviderLifecycleState::$manifest_ids && [ 'ys_jkopay' ] === array_values( array_unique( YSProviderLifecycleState::$manifest_ids ) ) );

	[ $request, $registry ] = $scenario( false, false, false, true );
	$check( 'A3', '供應商、能力、方式三層全關：通知路由與對帳器照樣在',
		isset( $GLOBALS['ungate_routes'][ $route_key ] )
		&& 1 === count( $registry->items ) && $registry->items[0] instanceof YSJkopayPaymentReconciler );
	$r = $via_route( $route_key, $request );
	$check( 'A4', '三層全關時，既有待付款單的付款成功通知經由註冊的路由入帳（200、轉 processing、入帳一次）',
		null !== $r && 200 === $r->get_status() && 'processing' === NotifyFixture::$row['status'] && 1 === NotifyFixture::$settled );
	$check( 'E0', '首次通知確實入帳並發一次付款狀態 hook', 1 === $status_changed() );
	$check( 'C4', '驗章通過的通知不計入錯簽章限流桶（只有簽章失敗才計入）',
		null !== $r && 1 === NotifyFixture::$verify_calls && ! in_array( $invalid_bucket, NotifyFixture::$rate_keys, true ) );

	// ── E：已付單重送（接著 A4 的已入帳狀態）──
	$transitions_before = NotifyFixture::$transitions;
	$r = $via_route( $route_key, $request );
	$check( 'E1', '同一份通知重送：200、不再推進、入帳仍只有一次',
		null !== $r && 200 === $r->get_status() && 'processing' === NotifyFixture::$row['status']
		&& 1 === NotifyFixture::$settled && $transitions_before === NotifyFixture::$transitions );
	$check( 'E2', '付款狀態變更 hook 在首送加重送之間只發一次', 1 === $status_changed() );

	// E3（D10 改寫）：已處理標記跟著入帳同一句寫入，不再單獨落盤。入帳那一句失敗時回 500、不發 hook；
	// 重送入帳後才發，且只發一次（以核心 CAS 為準）。
	[ $request, $registry ] = $scenario( false, false, false, true );
	NotifyFixture::$status_error_once = true;
	$first = $via_route( $route_key, $request );
	$first_hooks = $status_changed();
	$check( 'E3a', '入帳那一句失敗：回 500、沒有入帳、沒有標記、沒有發 hook',
		500 === $first?->get_status() && 0 === NotifyFixture::$settled && 0 === $first_hooks && ! $has_marker() );
	$r = $via_route( $route_key, $request );
	$check( 'E3b', '同一通知重送：入帳一次、標記同句寫入、hook 只發一次',
		200 === $r?->get_status() && 'processing' === NotifyFixture::$row['status']
		&& 1 === NotifyFixture::$settled && 1 === $status_changed() && $has_marker() );

	// A5：對帳器能替既有單補查（核心 cron 在逾時前呼叫它）。
	[ $request, $registry ] = $scenario( false, false, false, true );
	NotifyFixture::$inquiry = [ 'result' => '000', 'message' => null, 'result_object' => [ 'transactions' => [ [ 'platform_order_id' => 'YS7T1', 'tradeNo' => 'T-7', 'status' => 0, 'final_price' => '100' ] ] ] ];
	NotifyFixture::$inquiry_calls = 0; NotifyFixture::$inquiry_failure = false;
	$order = YSOrder::find( 7 );
	$reconciler = $registry->items[0] ?? null;
	$reconciled = $reconciler instanceof YSJkopayPaymentReconciler && null !== $order && $reconciler->supports( $order )
		? $reconciler->reconcile( $order )
		: null;
	$check( 'A5', '三層全關時，註冊的對帳器認得既有街口單，查到已付款回 paid',
		'paid' === $reconciled?->get_action() && 1 === NotifyFixture::$inquiry_calls );

	$detail = $reconciled?->get_detail();
	$before_notify = null === $detail ? [] : YSPaymentLifecycleService::mark_paid( 7, $detail, 'reconcile_jkopay' );
	$had_marker = $has_marker();
	$transitions_before = NotifyFixture::$transitions;
	$r = $via_route( $route_key, $request );
	$check( 'E4', '對帳已入帳，通知由核心判為冪等：200、不再推進，沒有發 hook',
		'applied' === ( $before_notify['outcome'] ?? null ) && ! $had_marker
		&& 200 === $r?->get_status() && $transitions_before === NotifyFixture::$transitions
		&& 1 === NotifyFixture::$settled && 0 === $status_changed() );

	[ $request ] = $scenario( true, true, true, true );
	$body = json_decode( $request->body, true, 512, JSON_THROW_ON_ERROR );
	$body['transaction']['final_price'] = '1';
	$request->body = wp_json_encode( $body );
	$r = $via_route( $route_key, $request );
	$check( 'E5', '付款金額與這次嘗試不符：200、記帳不入帳，無 hook、入帳或處理標記',
		200 === $r?->get_status() && 'pending' === NotifyFixture::$row['status']
		&& 0 === NotifyFixture::$settled && 0 === $status_changed() && ! $has_marker() );

	if ( '' === $core ) {
		// 最低 Core 版本（2.69.9）一定回 outcome；缺 outcome 說不清是否推進，就不對外宣稱狀態變更。
		[ $request ] = $scenario( true, true, true, true );
		NotifyFixture::$results = [ [ 'success' => true ] ];
		$r = $via_route( $route_key, $request );
		$check( 'E6', '核心成功但缺 outcome：200，不發 hook（不走舊核心相容分支）',
			200 === $r?->get_status() && 0 === $status_changed() );

		[ $request ] = $scenario( true, true, true, true );
		NotifyFixture::$results = [ [ 'success' => true, 'outcome' => null ] ];
		$r = $via_route( $route_key, $request );
		$check( 'E7', 'outcome 存在但不是 applied：不發 hook',
			200 === $r?->get_status() && 0 === $status_changed() );
	}

	[ $request ] = $scenario( true, true, true, true );
	$body = json_decode( $request->body, true, 512, JSON_THROW_ON_ERROR );
	$body['transaction']['status'] = 102;
	$request->body = wp_json_encode( $body );
	$r = $via_route( $route_key, $request );
	// 合併整合：官方 102＝訂單編號不存在（不是退款）；只在明細記最後狀態，不轉訂單狀態、不發 hook。
	$check( 'E8', '102 訂單編號不存在：只記最後狀態、不轉狀態，沒有發付款狀態 hook',
		200 === $r?->get_status() && 0 === NotifyFixture::$transitions && 0 === $status_changed() && 'pending' === NotifyFixture::$row['status']
		&& 102 === ( ( json_decode( (string) $wpdb->value, true ) ?: [] )['_ys_jkopay_last_status'] ?? null ) );

	// ── B：憑證未設 ──
	[ $request, $registry ] = $scenario( true, true, false, false );
	$check( 'B1', '憑證未設：對帳器不註冊（查不了街口，不讓核心以為會自動確認）', [] === $registry->items );
	$check( 'B2', '憑證未設：通知路由照樣註冊（由 handler 回 503）', isset( $GLOBALS['ungate_routes'][ $route_key ] ) );
	$r = $via_route( $route_key, $request );
	$check( 'B3', '憑證未設時的通知：回 503，沒有驗章、沒有找單、沒有寫入、訂單不動',
		null !== $r && 503 === $r->get_status() && 0 === NotifyFixture::$verify_calls && 0 === NotifyFixture::$find_calls
		&& 0 === NotifyFixture::$transitions && [] === $wpdb->writes && 'pending' === NotifyFixture::$row['status'] );

	// ── C：簽章錯誤 ──
	[ $request, $registry ] = $scenario( true, true, false, true );
	$check( 'C1', '解綁後的通知路由仍掛原本的入站防護 permission_callback',
		[ YSJkopayCallbackController::class, 'callback_permission' ] === ( $GLOBALS['ungate_routes'][ $route_key ]['permission_callback'] ?? null ) );
	NotifyFixture::$valid = false;
	$r = $via_route( $route_key, $request );
	$check( 'C2', '簽章錯誤：回 401，不找單、不寫入、不推進、不留已處理標記',
		null !== $r && 401 === $r->get_status() && 0 === NotifyFixture::$find_calls && 0 === NotifyFixture::$transitions
		&& [] === $wpdb->writes && 'pending' === NotifyFixture::$row['status'] && ! $has_marker() );
	$check( 'C2', '簽章錯誤的請求計入錯簽章限流桶（jkopay_callback_invalid_hmac）', in_array( $invalid_bucket, NotifyFixture::$rate_keys, true ) );
	[ $request, $registry ] = $scenario( true, true, false, true );
	NotifyFixture::$valid = false; NotifyFixture::$rate_limited_keys = [ $invalid_bucket ];
	$r = $via_route( $route_key, $request );
	$check( 'C3', '錯簽章限流桶已滿：回 429，不找單、不碰訂單',
		null !== $r && 429 === $r->get_status() && 0 === NotifyFixture::$find_calls && 0 === NotifyFixture::$transitions && [] === $wpdb->writes );

	// ── D：方式關閉時，憑證還在就照樣登記街口閘道（只為了先前訂單的退款）──
	[ $request, $registry ] = $scenario( true, true, false, true );
	$check( 'D1', '街口方式關閉、憑證還在：照樣登記街口閘道，先前已付款的單才能線上退款', [ YSJkopayGateway::class ] === YSGatewayRegistry::$registered );
	$check( 'D1', '同一情境下通知路由與對帳器都在：收舊單的通知',
		isset( $GLOBALS['ungate_routes'][ $route_key ] ) && 1 === count( $registry->items ) );
	$scenario( false, true, true, true );
	$check( 'D2', '供應商層關掉（方式狀態仍記為開）、憑證還在：照樣登記街口閘道', [ YSJkopayGateway::class ] === YSGatewayRegistry::$registered );
	$scenario( true, true, true, true );
	$check( 'D3', '守門：方式開時只註冊街口閘道一次', [ YSJkopayGateway::class ] === YSGatewayRegistry::$registered );
	$scenario( false, true, true, false );
	$check( 'D4', '供應商關掉、憑證也清掉了：退不了款，不登記街口閘道', [] === YSGatewayRegistry::$registered );

	echo json_encode( [ 'provider' => $provider, 'kind' => 'notify-ungate', 'core_root' => $core, 'core_lifecycle' => '' === $core ? 'stub' : 'original-source', 'pass' => $pass, 'fail' => $fail, 'cells' => $cells ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
	exit( 0 === $fail ? 0 : 1 );
}
