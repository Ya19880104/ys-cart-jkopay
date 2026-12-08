<?php

namespace YangSheep\YSCartJkopay;

use YangSheep\Ecommerce\Gateways\YSGatewayRegistry;
use YangSheep\YSCartJkopay\Api\Admin\YSJkopayTestConnectionController;
use YangSheep\YSCartJkopay\Api\YSJkopayCallbackController;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayClient;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentAttempt;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayPaymentReconciler;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings;
use YangSheep\Ecommerce\YSEcommerce;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function init(): void {
		YSJkopaySettings::register();

		add_filter( 'ys_ec_provider_manifests', [ $this, 'register_manifest' ], 10, 1 );
		add_action( 'ys_ec_register_gateways', [ $this, 'register_gateway' ] );
		add_action( 'ys_ec_register_admin_rest_routes', [ $this, 'register_admin_routes' ] );
		add_action( 'ys_ec_register_storefront_routes', [ $this, 'register_storefront_routes' ] );
		add_action( 'ys_ec_register_payment_reconcilers', [ $this, 'register_payment_reconciler' ] );
		// 重付時把上一次街口嘗試的號碼、金額交給 Core 歸檔，舊號碼的回呼才認得出是舊嘗試。
		// 不看啟用狀態：關掉街口後，之前用街口的訂單重付仍要歸檔。
		add_filter( 'ys_ec_repay_attempt_history_keys', [ YSJkopayPaymentAttempt::class, 'contribute_history_keys' ], 10, 2 );
	}

	/**
	 * @param array<int,array<string,mixed>> $manifests
	 * @return array<int,array<string,mixed>>
	 */
	public function register_manifest( array $manifests ): array {
		$manifests[] = self::manifest();

		return $manifests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function manifest(): array {
		static $manifest = null;

		if ( null === $manifest ) {
			$manifest = require YS_CART_JKOPAY_DIR . 'manifest.php';
		}

		return $manifest;
	}

	public function register_gateway(): void {
		if ( class_exists( YSGatewayRegistry::class ) && $this->is_payment_enabled() ) {
			YSGatewayRegistry::register( new YSJkopayGateway() );
		}
	}

	private function is_payment_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled( 'payment', YSJkopayGateway::GATEWAY_ID, self::manifest() );
		}

		if ( ! class_exists( YSEcommerce::class ) ) {
			return false;
		}

		return '1' === (string) YSEcommerce::get_instance()->get_setting( 'ys_ec_jkopay_enabled', '0' );
	}

	public function register_admin_routes( $registrar = null ): void {
		unset( $registrar );

		if ( ! $this->is_payment_enabled() ) {
			return;
		}

		YSJkopayTestConnectionController::register_routes();
	}

	public function register_storefront_routes( string $namespace = '' ): void {
		unset( $namespace );

		// 付款通知路由不綁供應商、能力、方式開關：方式關掉後，已下單的街口單仍要收得到入帳通知。
		// 憑證沒設時路由照樣在，由 handler 在驗章、找單之前回 503（可重試），不會拿空金鑰驗章。
		YSJkopayCallbackController::register_routes();
	}

	/**
	 * 付款對帳器只看外掛已載入、憑證已設定，不看供應商、能力、方式開關。
	 *
	 * 開關只決定還開不開放新結帳；關掉之後，已下單、還沒付款的街口單仍要在逾時取消前向街口補查。
	 * 憑證沒設時查不了街口，不註冊，核心照「沒有對帳器」處理，不會顯示成會自動確認。
	 */
	public function register_payment_reconciler( $registry ): void {
		if ( ! interface_exists( '\YangSheep\Ecommerce\Services\Payment\YSPaymentReconcilerInterface' ) ) {
			return;
		}

		$client = new YSJkopayClient();
		if ( ! $client->is_configured() || ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return;
		}

		$registry->register( new YSJkopayPaymentReconciler( $client ) );
	}
}
