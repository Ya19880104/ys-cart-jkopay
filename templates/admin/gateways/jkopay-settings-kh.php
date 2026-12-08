<?php
/** 統一設定頁的呈現；原設定與處理流程保持原樣。 */

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial as Button;
use YangSheep\Ecommerce\Admin\Partials\YSAdminCardPartial as Card;
use YangSheep\Ecommerce\Admin\Partials\YSAdminDescriptionListPartial as DescriptionList;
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
	Notice::render( [ 'tone' => 'success', 'text' => esc_html__( '街口支付設定已儲存。', 'ys-cart' ) ] );
}
if ( $test_mode && $enabled ) {
	Notice::render( [ 'tone' => 'warning', 'text' => [ [ 'strong' => esc_html__( '目前為測試（UAT）模式：', 'ys-cart' ) ], [ 'text' => esc_html__( '所有交易都送往 test-onlinepay.jkopay.app，不會產生真實扣款。正式上線前請取消勾選「測試模式」。', 'ys-cart' ) ] ] ] );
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
		$field( 'ys_ec_jkopay_test_mode', esc_html__( '測試模式（UAT）', 'ys-cart' ), [ 'type' => 'toggle', 'value' => '1', 'checked' => $test_mode, 'caption' => esc_html__( '送單到 test-onlinepay.jkopay.app（測試環境）', 'ys-cart' ) ], esc_html__( '上線前請務必取消勾選，並使用正式環境的 store_id / api_key / secret_key。', 'ys-cart' ) );
		$field( 'ys_ec_jkopay_store_id', esc_html__( '商店 ID（store_id）', 'ys-cart' ), [ 'type' => 'input', 'value' => $store_id, 'attrs' => [ 'autocomplete' => 'off', 'maxlength' => '36', 'pattern' => '[0-9a-fA-F\-]{36}' ] ], esc_html__( '街口端核發的商家代號（36 字 UUID 格式）。', 'ys-cart' ) );
		foreach ( [ 'api_key' => [ 'API Key', $api_key_is_set ], 'secret_key' => [ 'Secret Key', $secret_key_is_set ] ] as $alias => [ $label, $is_set ] ) {
			$id = 'ys_ec_jkopay_' . $alias;
			$placeholder = $is_set ? esc_html__( '已設定，留空保留現有值；輸入新值即更新', 'ys-cart' ) : ( 'api_key' === $alias ? esc_html__( '請貼上街口商家核發的 API Key', 'ys-cart' ) : esc_html__( '請貼上街口商家核發的 Secret Key', 'ys-cart' ) );
			$hint = $is_set ? esc_html__( '已設定。為了安全，金鑰不會顯示於此處。如需更新，請輸入新值；留空則維持現有值。', 'ys-cart' ) : ( 'api_key' === $alias ? esc_html__( '會放在每次 API 請求的 api-key 標頭。', 'ys-cart' ) : esc_html__( '用於計算 HMAC-SHA256 摘要。請妥善保密，切勿分享給第三方。', 'ys-cart' ) );
			$field( $id, $label, [ 'type' => 'input', 'input_type' => 'password', 'value' => '', 'attrs' => [ 'autocomplete' => 'new-password', 'spellcheck' => 'false', 'placeholder' => $placeholder ] ], $hint );
			Button::render( [ 'label' => esc_html__( '顯示', 'ys-cart' ), 'type' => 'button', 'size' => 'sm', 'legacy_class' => 'ys-ec-password-toggle', 'attrs' => [ 'data-target' => $id ], 'a11y' => [ 'aria_label' => esc_html__( '顯示密碼', 'ys-cart' ) ] ] );
		}
		$selected_type = in_array( $payment_type, [ 'onetime', 'onepage' ], true ) ? 'onetime' : ( in_array( $payment_type, [ 'regular', 'app' ], true ) ? 'regular' : '' );
		$field( 'ys_ec_jkopay_payment_type', esc_html__( '付款型態', 'ys-cart' ), [ 'type' => 'select', 'value' => $selected_type, 'options' => [ 'onetime' => esc_html__( '一次付款（onetime）', 'ys-cart' ), 'regular' => esc_html__( '定期扣款（regular）', 'ys-cart' ) ] ], esc_html__( '一次付款為標準消費；定期扣款用於訂閱型商品（會在街口端帶出授權確認流程）。', 'ys-cart' ) );
		$field( 'ys_ec_jkopay_qr_valid_time', esc_html__( 'QR Code 有效時間（秒）', 'ys-cart' ), [ 'type' => 'input', 'input_type' => 'number', 'value' => (string) ( $settings['qr_valid_time'] ?? '600' ), 'attrs' => [ 'min' => '60', 'max' => '1800', 'step' => '30' ] ], esc_html__( '範圍 60 ~ 1800 秒，預設 600 秒（10 分鐘）。', 'ys-cart' ) );
		DescriptionList::dl( [ 'rows' => [ [ 'term' => esc_html__( 'Webhook 回調網址', 'ys-cart' ), 'value' => $callback_url ] ] ] );
		Text::render( [ 'text' => esc_html__( '請將此網址設定到街口商家後台的 Result URL；街口會以 POST + HMAC 摘要送出付款結果。', 'ys-cart' ), 'tone' => 'muted' ] );
		Layout::stack_close();
		Card::close();
		Button::render( [ 'label' => esc_html__( '儲存街口支付設定', 'ys-cart' ), 'type' => 'submit', 'variant' => 'primary' ] );
	},
] );
if ( '' !== $store_id || $api_key_is_set || $secret_key_is_set ) {
	Card::open( [ 'title' => esc_html__( '測試連線', 'ys-cart' ) ] );
	Layout::stack_open();
	Text::render( [ 'text' => esc_html__( '點擊下方按鈕即時驗證 API Key + Secret Key 設定。', 'ys-cart' ) ] );
	Text::render( [ 'text' => esc_html__( '系統會送一筆 dummy probe 到 /platform/inquiry，依街口回應判斷 HMAC 簽章與 API Key 是否正確；不會建立任何真實交易。', 'ys-cart' ) ] );
	Layout::cluster_open();
	Button::render( [ 'id' => 'ys-ec-jkopay-test-connection', 'label' => esc_html__( '測試連線', 'ys-cart' ), 'type' => 'button' ] );
	Text::render( [ 'id' => 'ys-ec-jkopay-test-status', 'text' => '', 'tag' => 'span', 'tone' => 'muted', 'live' => 'polite' ] );
	Layout::cluster_close();
	Text::render( [ 'text' => esc_html__( '若顯示「連線正常」表示設定有效；若顯示「認證失敗」請檢查 API Key / Secret Key 是否完整且未被截斷。', 'ys-cart' ), 'tone' => 'muted' ] );
	Layout::stack_close();
	Card::close();
}
Layout::stack_close();
