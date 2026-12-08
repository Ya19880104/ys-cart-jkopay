<?php
/**
 * JKoPay provider manifest for YS CART.
 *
 * @package YangSheep\YSCartJkopay
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

return [
	'id'                 => 'ys_jkopay',
	'name'               => '街口支付',
	'description'        => '街口支付直連 OnlinePay 收款。',
	'version'            => YS_CART_JKOPAY_VERSION,
	'contract_version'   => 1,
	'plugin_file'        => YS_CART_JKOPAY_BASENAME,
	'icon'               => 'dashicons-money-alt',
	'documentation_url'  => 'https://www.jkopay.com/',
	'legacy_setting_key' => 'ys_ec_jkopay_enabled',
	'domains'            => [ 'payment' ],
	'capabilities'       => [
		'payment' => [
			'methods'              => [
				[
					'id'          => 'ys_ec_jkopay',
					'label'       => '街口支付',
					'class'       => \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayGateway::class,
					'description' => '街口支付 APP 掃碼或網頁付款。',
				],
			],
			'supported_currencies' => [ 'TWD' ],
			'supported_countries'  => [ 'TW' ],
			'test_mode_available'  => true,
		],
	],
	'admin_page'         => [
		'slug'                => 'ys-provider-jkopay',
		'title'               => '街口支付設定',
		'render_callback'     => [ \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings::class, 'render_page' ],
		'capability_required' => 'manage_options',
		'icon'                => 'dashicons-money-alt',
	],
	'callback_routes'    => [
		'payment_notify'  => [ 'namespace' => 'ys-ecommerce-headless/v1', 'route' => '/payment/jkopay/callback', 'methods' => [ 'POST' ], 'permission_callback' => [ \YangSheep\YSCartJkopay\Api\YSJkopayCallbackController::class, 'callback_permission' ], 'signature_scheme' => 'jkopay_hmac' ],
		// 扣款前確認（Entry 的 confirm_url）：官方文件沒有替這個請求定義簽章，端點只讀不寫。
		'payment_confirm' => [ 'namespace' => 'ys-ecommerce-headless/v1', 'route' => '/payment/jkopay/confirm', 'methods' => [ 'POST' ], 'permission_callback' => [ \YangSheep\YSCartJkopay\Api\YSJkopayCallbackController::class, 'confirm_permission' ], 'signature_scheme' => 'none' ],
	],
	// 街口官方文件的 OnlinePay 主機（正式／UAT），與 YSJkopayClient 送出的網域一致。
	'allowed_hosts'      => [
		'test-onlinepay.jkopay.app',
		'onlinepay.jkopay.com',
	],
	'health_check'       => [
		'callback'  => null,
		'cache_ttl' => 3600,
	],
];
