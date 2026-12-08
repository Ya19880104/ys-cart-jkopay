<?php
/**
 * JKoPay payment reconciliation contract.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$pass = 0;
$fail = 0;

function v116_read(string $relative): string {
	global $root;
	$path = $root . '/' . ltrim($relative, '/\\');
	if (!is_file($path)) {
		fwrite(STDERR, "Missing required file: {$relative}\n");
		exit(1);
	}
	return (string) file_get_contents($path);
}

function v116_check(string $label, bool $ok): void {
	global $pass, $fail;
	if ($ok) {
		echo "[PASS] {$label}\n";
		$pass++;
		return;
	}
	echo "[FAIL] {$label}\n";
	$fail++;
}

$main       = v116_read('ys-cart-jkopay.php');
$plugin     = v116_read('src/Plugin.php');
$client     = v116_read('src/Gateway/Jkopay/YSJkopayClient.php');
$gateway    = v116_read('src/Gateway/Jkopay/YSJkopayGateway.php');
$handler    = v116_read('src/Gateway/Jkopay/YSJkopayWebhookHandler.php');
$reconciler = v116_read('src/Gateway/Jkopay/YSJkopayPaymentReconciler.php');
// D10：號碼改由付款嘗試類別在 Core CAS 內綁定（閘道只呼叫它）。
$attempt    = v116_read('src/Gateway/Jkopay/YSJkopayPaymentAttempt.php');

echo "## JKoPay payment reconciliation contract\n";

v116_check(
	'Provider registers a payment reconciler only through the YS CART hook',
	str_contains($plugin, "add_action( 'ys_ec_register_payment_reconcilers'")
		&& str_contains($plugin, 'public function register_payment_reconciler')
		&& str_contains($plugin, '$registry->register( new YSJkopayPaymentReconciler( $client ) );')
);

// CTRL1015-ADDON-NOTIFY-UNGATE-1121：對帳器只看憑證，不看供應商、能力、方式開關（方式關掉後舊單仍要能補查）。
preg_match('/public function register_payment_reconciler\(.*?\n\t}\n/s', $plugin, $v116_register);
$v116_register = (string) ($v116_register[0] ?? '');
v116_check(
	'Reconciler registration is gated by configured client only, not by provider, capability or method switches',
	'' !== $v116_register
		&& str_contains($v116_register, '$client->is_configured()')
		&& str_contains($v116_register, "interface_exists( '\\YangSheep\\Ecommerce\\Services\\Payment\\YSPaymentReconcilerInterface' )")
		&& ! str_contains($v116_register, 'is_payment_enabled')
		&& ! str_contains($v116_register, 'is_method_enabled')
		&& ! str_contains($v116_register, 'is_provider_enabled')
);

v116_check(
	'Gateway stores platform order id and trade number for future reconciliation',
	str_contains($gateway, "YSJkopayWebhookHandler::META_TRADE_NO")
		&& str_contains($gateway, 'YSJkopayPaymentAttempt::bind(')
		&& str_contains($attempt, "NUMBER_KEY = 'ys_jkopay_platform_order_id'")
		&& 1 === preg_match("/'payment_method'\\s*=>\\s*self::GATEWAY_ID/", $gateway)
);

v116_check(
	'Client exposes official GET inquiry with plural query parameter',
	str_contains($client, 'public function inquiry')
		&& str_contains($client, '/platform/inquiry')
		&& str_contains($client, "request_get( '/platform/inquiry', 'platform_order_ids=' . \$platform_order_id )")
);

// Inquiry 的 101（尚未付款）、102（編號不存在）不是付款失敗證據，判失敗會讓 Core 開新嘗試；
// 只有官方 100（付款失敗）判 failed（新嘗試換新號碼，舊號碼晚到成功仍照晚到成功流程入帳）。
// 補查已付款要同號、唯一、狀態 0、金額相符；其他一律 hold，不對成 handled／refunded。
v116_check(
	'Reconciler confirms paid, fails only official 100 and holds other inquiry states (never handled or refunded)',
	str_contains($reconciler, 'implements YSPaymentReconcilerInterface')
		&& str_contains($reconciler, 'YSPaymentReconcileResult::paid')
		&& str_contains($reconciler, 'YSPaymentReconcileResult::hold')
		&& str_contains($reconciler, "'platform_order_id'")
		&& str_contains($reconciler, '1 !== count( $matches )')
		&& str_contains($reconciler, "\$transaction['tradeNo']")
		&& 1 === substr_count($reconciler, 'YSPaymentReconcileResult::failed(')
		&& 1 === preg_match('/if \( 100 === \$status \) \{.*?YSPaymentReconcileResult::failed\(/s', $reconciler)
		&& 1 === preg_match('/if \( 0 !== \$status \) \{\s*return YSPaymentReconcileResult::hold\(/', $reconciler)
		&& ! str_contains($reconciler, 'YSPaymentReconcileResult::handled')
		&& ! str_contains($reconciler, "'refunded'")
);

v116_check(
	'Reconciler recognizes only JKoPay-owned orders',
	str_contains($reconciler, 'YSJkopayGateway::GATEWAY_ID')
		&& str_contains($reconciler, 'ys_jkopay_platform_order_id')
		&& str_contains($reconciler, 'YSJkopayWebhookHandler::META_TRADE_NO')
);

v116_check(
	'Reconciler does not claim generic trade_no records from other payment providers',
	str_contains($reconciler, "\$detail[ YSJkopayWebhookHandler::META_TRADE_NO ] ?? ''")
		&& ! str_contains($reconciler, "\$detail['trade_no'] ?? ''")
);

preg_match('/Version:\s*([0-9.]+)/', $main, $version_match);
preg_match("/YS_CART_JKOPAY_VERSION', '([0-9.]+)'/", $main, $constant_match);
v116_check(
	'Plugin version is bumped for payment reconciliation',
	version_compare((string) ($version_match[1] ?? ''), '1.1.6', '>=')
		&& version_compare((string) ($constant_match[1] ?? ''), '1.1.6', '>=')
);

echo "\nREGRESSION v116_payment_reconciler_contract PASS={$pass} FAIL={$fail}\n";
exit($fail > 0 ? 1 : 0);
