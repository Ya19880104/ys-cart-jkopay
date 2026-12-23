<?php
/**
 * 街口設定頁的執行環境欄位怎麼選路：
 *   S1 核心沒有 YSAdminUi（等於沒有 supports 方法）：退回看中央輸出，中央畫的不是並排群組就改畫外掛的同款標記。
 *   S2 有 YSAdminUi::supports 且 field.radio_inline 為 true：只交給中央 radio_group，不看輸出內容、不畫退路。
 *   S3 有 YSAdminUi::supports 但 field.radio_inline 為 false：不叫中央 radio_group，直接畫外掛的同款標記。
 *
 * 用這支自己的中央 Field 替身（radio_group 跟 3.0.5 一樣畫直排）與 YSAdminUi 替身（S2 起才宣告），不載入真的核心。
 *
 * 用法：php -n -d sys_temp_dir=<暫存目錄> tests/regression/environment_support_behavior.php
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce\Admin\Partials {
	final class YSAdminFieldPartial {
		public static array $calls = [];
		public static function open( array $args = [] ): void {
			self::$calls[] = $args;
			echo '<div class="ysca-field"><span>' . esc_html( (string) ( $args['label'] ?? '' ) ) . '</span>';
			if ( 'radio_group' === ( $args['control']['type'] ?? null ) ) {
				echo '<div class="vstack gap-2" role="radiogroup">';
				foreach ( (array) $args['control']['options'] as $value => $text ) {
					echo '<input type="radio" name="' . esc_attr( (string) $args['control']['name'] ) . '" value="' . esc_attr( (string) $value ) . '">' . esc_html( is_array( $text ) ? (string) $text['label'] : (string) $text );
				}
				echo '</div>';
			}
		}
		public static function close(): void {
			echo '</div>';
		}
	}
}

namespace YangSheep\Ecommerce\Admin\Ui {
	/** S2 起才宣告 YSAdminUi 替身（S1 要先驗沒有這個類別的核心）。 */
	function ys_jkopay_test_declare_ui(): void {
		final class YSAdminUi {
			public static bool $inline = false;
			public static array $asked = [];
			public static function supports( string $feature ): bool {
				self::$asked[] = $feature;
				return 'field.radio_inline' === $feature && self::$inline;
			}
		}
	}
}

namespace {
	use YangSheep\Ecommerce\Admin\Partials\YSAdminFieldPartial;

	define( 'ABSPATH', __DIR__ . '/' );
	function esc_html( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
	function esc_attr( mixed $value ): string {
		return esc_html( $value );
	}

	$pass  = 0;
	$fail  = 0;
	$check = static function ( bool $ok, string $label ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
	};

	require_once dirname( __DIR__, 2 ) . '/src/Gateway/Jkopay/YSJkopaySettings.php';
	$ui_class = 'YangSheep\\Ecommerce\\Admin\\Ui\\YSAdminUi';
	$note     = '目前為測試環境（UAT），交易送往 test-onlinepay.jkopay.app，不會產生實際扣款。上線前請改選「正式環境」，並使用正式環境的 store_id / api_key / secret_key。';
	$fallback = '<div class="d-flex flex-wrap column-gap-4 row-gap-2" role="radiogroup" aria-label="執行環境">';
	$render   = static function () use ( $note ): array {
		YSAdminFieldPartial::$calls = [];
		ob_start();
		\YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings::render_environment_field( true, '執行環境', '正式環境', '測試環境', $note );
		$html  = (string) ob_get_clean();
		$radio = array_values( array_filter( YSAdminFieldPartial::$calls, static fn( array $args ): bool => 'radio_group' === ( $args['control']['type'] ?? null ) ) );
		return [ $html, $radio ];
	};
	$fallback_drawn = static fn( string $html ): bool => ! str_contains( $html, 'vstack' ) && str_contains( $html, $fallback )
		&& str_contains( $html, 'value="1" checked aria-describedby="ys_ec_jkopay_test_mode-1-note">' )
		&& 1 === substr_count( $html, '<div class="form-text ysca-radio-note" id="ys_ec_jkopay_test_mode-1-note">' . $note . '</div>' );

	echo "## S1 核心沒有 YSAdminUi\n";
	[ $html, $radio ] = $render();
	$check( ! class_exists( $ui_class, false ), 'S1 這時還沒有 YSAdminUi' );
	$check( 1 === count( $radio ) && true === ( $radio[0]['control']['inline'] ?? null ), 'S1 先請中央 radio_group 畫（並排）' );
	$check( $fallback_drawn( $html ), 'S1 中央畫的是直排，丟掉改畫外掛的同款標記（選到測試、灰字帶 id 並串進 aria-describedby）' );

	\YangSheep\Ecommerce\Admin\Ui\ys_jkopay_test_declare_ui();
	foreach ( [ true, false ] as $inline ) {
		$name = $inline ? 'S2' : 'S3';
		echo $inline ? "## S2 supports( 'field.radio_inline' ) 為 true\n" : "## S3 supports( 'field.radio_inline' ) 為 false\n";
		$ui_class::$inline = $inline;
		$ui_class::$asked  = [];
		[ $html, $radio ]  = $render();
		$check( [ 'field.radio_inline' ] === $ui_class::$asked, $name . ' 問的是公布的能力名 field.radio_inline，只問一次' );
		if ( $inline ) {
			$check( 1 === count( $radio ) && true === ( $radio[0]['control']['inline'] ?? null ) && $note === ( $radio[0]['control']['options']['1']['checked_note'] ?? null ), 'S2 交給中央 radio_group 一次（並排、帶灰字）' );
			$check( str_contains( $html, '<div class="vstack gap-2" role="radiogroup">' ) && ! str_contains( $html, 'aria-label="執行環境"' ), 'S2 照中央輸出，不畫外掛的同款標記' );
		} else {
			$check( [] === $radio && 1 === count( YSAdminFieldPartial::$calls ) && ! isset( YSAdminFieldPartial::$calls[0]['control'] ), 'S3 不叫中央 radio_group（只請中央畫標題）' );
			$check( $fallback_drawn( $html ), 'S3 畫外掛的同款標記（選到測試、灰字帶 id 並串進 aria-describedby）' );
		}
	}

	echo "\nenvironment support: PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 || 0 === $pass ? 1 : 0 );
}
