<?php
/**
 * 街口付款通知 controller 的重送判斷（終審 R4：「拿掉重送判斷時要紅」）。
 *
 * handler 換成替身，直接回測格指定的結果或丟例外，只看 controller 怎麼回街口：
 * 只有 handler 明確回 success=true，或 success=false 且 retryable 嚴格為 false，才回 200；
 * handler 丟例外、回非陣列、缺 retryable、retryable 非布林或為 true，一律回 500 讓街口重送（1.1.10 的碼）。
 *
 * 借用 notify-settlement-fixture 的替身（驗章、找單、限流），不連 DB、不連街口、不碰站台。
 *
 * Run: php -n tests/regression/d10r2_callback_retry_decision_contract.php
 */

declare( strict_types = 1 );

namespace YangSheep\YSCartJkopay\Gateway\Jkopay {
	/** handler 替身：回測格指定的結果（Throwable 就丟出）。 */
	final class YSJkopayWebhookHandler {
		public const META_TRADE_NO    = '_ys_jkopay_trade_no';
		public const META_LAST_STATUS = '_ys_jkopay_last_status';
		public static mixed $next = null;
		public static int $calls = 0;
		public static function handle( int $order_id, array $payload ): mixed {
			++self::$calls;
			if ( self::$next instanceof \Throwable ) {
				throw self::$next;
			}
			return self::$next;
		}
	}
}

namespace {
	define( 'YS_NOTIFY_PROVIDER', 'jkopay' );
	define( 'YS_NOTIFY_FIXTURE_HELPERS_ONLY', true );
	require dirname( __DIR__ ) . '/Support/notify-settlement-fixture.php';

	$rd_pass = 0;
	$rd_fail = 0;
	$rd_check = static function ( string $label, bool $ok ) use ( &$rd_pass, &$rd_fail ): void {
		$ok ? ++$rd_pass : ++$rd_fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . PHP_EOL;
	};
	$handler = \YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopayWebhookHandler::class;

	/** @var array<string,array{0:mixed,1:int}> 測格：handler 結果 → 期望 HTTP 狀態。 */
	$cases = [
		'已入帳（success=true、retryable=false）'           => [ [ 'success' => true, 'action' => 'mark_paid', 'retryable' => false ], 200 ],
		'冪等（success=true，沒有 retryable）'              => [ [ 'success' => true, 'action' => 'idempotent_noop' ], 200 ],
		'已記帳不入帳（success=true、payment_held）'        => [ [ 'success' => true, 'action' => 'payment_held', 'retryable' => false ], 200 ],
		'明確不可重試（success=false、retryable=false）'    => [ [ 'success' => false, 'action' => 'unknown_attempt', 'retryable' => false ], 200 ],
		'要求重送（success=false、retryable=true）'         => [ [ 'success' => false, 'action' => 'mark_paid_lost', 'retryable' => true ], 500 ],
		'缺 retryable（success=false）'                     => [ [ 'success' => false, 'action' => 'x' ], 500 ],
		'retryable 是字串 false'                            => [ [ 'success' => false, 'retryable' => 'false' ], 500 ],
		'retryable 是整數 0'                                => [ [ 'success' => false, 'retryable' => 0 ], 500 ],
		'retryable 是 null'                                 => [ [ 'success' => false, 'retryable' => null ], 500 ],
		'缺 success 與 retryable（空陣列）'                 => [ [], 500 ],
		'handler 回 null'                                   => [ null, 500 ],
		'handler 回字串'                                    => [ 'ok', 500 ],
		'handler 回物件'                                    => [ new \stdClass(), 500 ],
		'handler 丟例外'                                    => [ new \RuntimeException( 'fixture handler exception' ), 500 ],
		'handler 丟 Error'                                  => [ new \Error( 'fixture handler error' ), 500 ],
	];
	foreach ( $cases as $label => [ $result, $expected ] ) {
		$request = $boot();
		$handler::$next  = $result;
		$handler::$calls = 0;
		$response = $notify( $request );
		$rd_check( "RD {$label}：回 {$expected}", 1 === $handler::$calls && $expected === $response->get_status() );
	}

	echo "\nREGRESSION d10r2_callback_retry_decision_contract PASS={$rd_pass} FAIL={$rd_fail}\n";
	exit( $rd_fail > 0 ? 1 : 0 );
}
