<?php
/** 統一設定頁的呈現；原設定與處理流程保持原樣。 */

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial as Button;
use YangSheep\Ecommerce\Admin\Partials\YSAdminCardPartial as Card;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFieldPartial as Field;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFormPartial as Form;
use YangSheep\Ecommerce\Admin\Partials\YSAdminLayoutPartial as Layout;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial as Notice;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTextPartial as Text;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings;

$enabled = '1' === (string) ( $settings['enabled'] ?? '0' );
$test_mode = '1' === (string) ( $settings['test_mode'] ?? '1' );
$store_id = (string) ( $settings['store_id'] ?? '' );
$payment_type = (string) ( $settings['payment_type'] ?? 'onetime' );
$field = static function ( string $name, string $label, array $control, string $hint = '' ): void {
	Field::open( [ 'label' => $label, 'for' => $name, 'control' => [ 'name' => $name ] + $control, 'hint' => $hint ] );
	Field::close();
};
$core_requirement_notice = isset( $core_requirement_notice ) && is_string( $core_requirement_notice ) ? $core_requirement_notice : '';

Layout::stack_open();
// 核心未達最低版本時，最前面先講版本（核心提示元件，不另寫樣式）。
if ( '' !== $core_requirement_notice ) {
	Notice::render( [ 'tone' => 'warning', 'text' => $core_requirement_notice ] );
}
// 已知儲存失敗優先於殘留的成功旗標；未知錯誤保持既有顯示語意。
$lifecycle_save_failed = isset( $_GET['ys_ec_jkopay_error'] ) && 'provider_lifecycle_save_failed' === sanitize_text_field( wp_unslash( (string) $_GET['ys_ec_jkopay_error'] ) );
if ( ! $lifecycle_save_failed && isset( $_GET['ys_ec_jkopay_saved'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_GET['ys_ec_jkopay_saved'] ) ) ) {
	// 存檔成功只交給核心的右下浮出通知（YS CART 3.0.5 起），帶結果參數讓重新整理不再跳；核心沒有浮出通知時照舊用核心提示。
	if ( method_exists( Notice::class, 'feedback' ) ) {
		Notice::feedback( [ 'text' => __( '街口支付設定已儲存。', 'ys-cart' ), 'tone' => 'success', 'query_keys' => [ 'ys_ec_jkopay_saved' ] ] );
	} else {
		Notice::render( [ 'tone' => 'success', 'text' => esc_html__( '街口支付設定已儲存。', 'ys-cart' ) ] );
	}
}
$hidden = [ 'action' => 'ys_ec_jkopay_save_settings' ];
if ( isset( $settings['enabled_snapshot'] ) ) {
	$hidden[ YSJkopaySettings::ENABLED_SNAPSHOT_FIELD ] = $settings['enabled_snapshot'];
}
Form::render( [
	'action' => admin_url( 'admin-post.php' ),
	'hidden' => $hidden,
	'body' => static function () use ( $settings, $nonce_action, $enabled, $test_mode, $store_id, $api_key_is_set, $secret_key_is_set, $payment_type, $callback_url, $field ): void {
		wp_nonce_field( $nonce_action );
		Card::open( [ 'title' => esc_html__( '街口支付（OnlinePay）', 'ys-cart' ) ] );
		Layout::stack_open();
		$field( 'ys_ec_jkopay_enabled', esc_html__( '啟用街口支付', 'ys-cart' ), [ 'type' => 'toggle', 'value' => '1', 'checked' => $enabled, 'caption' => esc_html__( '在結帳頁顯示街口支付選項', 'ys-cart' ) ] );
		// 執行環境：並排「正式環境」「測試環境」，選到測試時選項下面出灰字（含上線前改選正式的提醒，選正式時不出現）；存值照舊 '0'／'1'。
		YSJkopaySettings::render_environment_field( $test_mode, __( '執行環境', 'ys-cart' ), __( '正式環境', 'ys-cart' ), __( '測試環境', 'ys-cart' ), __( '目前是測試環境，不會真的扣款。', 'ys-cart' ) . __( '上線前請改成「正式環境」，並換成正式環境的三組金鑰。', 'ys-cart' ) );
		$field( 'ys_ec_jkopay_store_id', esc_html__( '商店 ID', 'ys-cart' ), [ 'type' => 'input', 'value' => $store_id, 'attrs' => [ 'autocomplete' => 'off', 'maxlength' => '36', 'pattern' => '[0-9a-fA-F\-]{36}' ] ], esc_html__( '街口端核發的商家代號（36 字 UUID 格式）。', 'ys-cart' ) );
		foreach ( [ 'api_key' => [ 'API Key', $api_key_is_set ], 'secret_key' => [ 'Secret Key', $secret_key_is_set ] ] as $alias => [ $label, $is_set ] ) {
			$id = 'ys_ec_jkopay_' . $alias;
			$placeholder = $is_set ? esc_html__( '已設定，留空保留現有值；輸入新值即更新', 'ys-cart' ) : ( 'api_key' === $alias ? esc_html__( '請貼上街口商家核發的 API Key', 'ys-cart' ) : esc_html__( '請貼上街口商家核發的 Secret Key', 'ys-cart' ) );
			$hint = $is_set ? '' : ( 'api_key' === $alias ? esc_html__( '會放在每次 API 請求的 api-key 標頭。', 'ys-cart' ) : esc_html__( '用於計算 HMAC-SHA256 摘要。請妥善保密，切勿分享給第三方。', 'ys-cart' ) );
			// 「顯示」按鈕用欄位元件的後綴，跟輸入框同一行。
			$toggle = [ 'label' => esc_html__( '顯示', 'ys-cart' ), 'type' => 'button', 'legacy_class' => 'ys-ec-password-toggle', 'attrs' => [ 'data-target' => $id ], 'a11y' => [ 'aria_label' => esc_html__( '顯示密碼', 'ys-cart' ) ] ];
			$field( $id, $label, [ 'type' => 'input', 'input_type' => 'password', 'value' => '', 'attrs' => [ 'autocomplete' => 'new-password', 'spellcheck' => 'false', 'placeholder' => $placeholder ], 'suffix' => [ 'button' => $toggle ] ], $hint );
		}
		$selected_type = in_array( $payment_type, [ 'onetime', 'onepage' ], true ) ? 'onetime' : ( in_array( $payment_type, [ 'regular', 'app' ], true ) ? 'regular' : '' );
		$field( 'ys_ec_jkopay_payment_type', esc_html__( '付款型態', 'ys-cart' ), [ 'type' => 'select', 'value' => $selected_type, 'options' => [ 'onetime' => esc_html__( '一次付款', 'ys-cart' ), 'regular' => esc_html__( '定期扣款', 'ys-cart' ) ] ], esc_html__( '一次付款為標準消費；定期扣款用於訂閱型商品（會在街口端帶出授權確認流程）。', 'ys-cart' ) );
		$field( 'ys_ec_jkopay_qr_valid_time', esc_html__( 'QR Code 有效時間（秒）', 'ys-cart' ), [ 'type' => 'input', 'input_type' => 'number', 'value' => (string) ( $settings['qr_valid_time'] ?? '600' ), 'attrs' => [ 'min' => '60', 'max' => '1800', 'step' => '30' ] ], esc_html__( '範圍 60 ~ 1800 秒，預設 600 秒（10 分鐘）。', 'ys-cart' ) );
		Field::open( [ 'label' => esc_html__( '付款結果通知網址', 'ys-cart' ) ] );
		Layout::cluster_open( [ 'gap' => 1, 'wrap' => false, 'break' => true ] );
		Text::render( [ 'text' => $callback_url, 'tag' => 'span' ] );
		YSJkopaySettings::render_copy_button( $callback_url, __( '複製付款結果通知網址', 'ys-cart' ) );
		Layout::cluster_close();
		Field::hint( __( '請把這個網址填到街口商家後台的「Result URL」。', 'ys-cart' ) );
		Field::close();
		Layout::stack_close();
		Card::close();
		// 放在水平成組裡，按鈕照字寬，不被表單的直向堆疊拉成整行。
		Layout::cluster_open();
		Button::render( [ 'label' => esc_html__( '儲存街口支付設定', 'ys-cart' ), 'type' => 'submit', 'variant' => 'primary' ] );
		Layout::cluster_close();
	},
] );
if ( '' !== $store_id || $api_key_is_set || $secret_key_is_set ) {
	Card::open( [ 'title' => esc_html__( '測試連線', 'ys-cart' ) ] );
	Layout::stack_open();
	Text::render( [ 'text' => esc_html__( '不會建立任何真實交易。', 'ys-cart' ) ] );
	Layout::cluster_open();
	Button::render( [ 'id' => 'ys-ec-jkopay-test-connection', 'label' => esc_html__( '測試連線', 'ys-cart' ), 'type' => 'button' ] );
	Text::render( [ 'id' => 'ys-ec-jkopay-test-status', 'text' => '', 'tag' => 'span', 'tone' => 'muted', 'live' => 'polite' ] );
	Layout::cluster_close();
	Text::render( [ 'text' => esc_html__( '若顯示「連線正常」表示設定有效；若顯示「認證失敗」請檢查 API Key / Secret Key 是否完整且未被截斷。', 'ys-cart' ), 'tone' => 'muted' ] );
	Layout::stack_close();
	Card::close();
}
Layout::stack_close();
