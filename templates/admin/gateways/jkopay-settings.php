<?php
/**
 * 街口支付後台設定頁
 *
 * 由 YSJkopaySettings::render_page() 呼叫，期望已注入下列變數：
 *
 * @var array  $settings           當前設定值（以 alias 為 key，例如 enabled / test_mode / store_id ...）
 *                                  注意 v2.41.0 起 api_key / secret_key 一律為 ''（空字串），
 *                                  以 api_key_is_set / secret_key_is_set 旗標判斷是否已設定。
 * @var string $callback_url       Webhook callback 完整 URL（複製到街口商家後台用）
 * @var string $nonce_action       表單 nonce action 名稱
 * @var bool   $api_key_is_set     api_key 是否已存於資料庫（僅判斷有無，不洩漏值）
 * @var bool   $secret_key_is_set  secret_key 是否已存於資料庫
 * @var string $core_requirement_notice 核心未達街口最低版本時的提示文字；空字串＝不顯示
 *
 * @package YangSheep\Ecommerce\Gateways\Jkopay
 * @since   2.38.0
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\YSCartJkopay\Gateway\Jkopay\YSJkopaySettings;

if ( ! current_user_can( 'manage_options' ) ) {
    return;
}

// 安全：必要變數 fallback
$settings     = isset( $settings )     && is_array( $settings ) ? $settings : [];
$callback_url = isset( $callback_url ) && is_string( $callback_url ) ? $callback_url : '';
$nonce_action = isset( $nonce_action ) && is_string( $nonce_action ) ? $nonce_action : 'ys_ec_jkopay_save_settings';

$enabled       = (string) ( $settings['enabled']       ?? '0' );
$test_mode     = (string) ( $settings['test_mode']     ?? '1' );
$store_id      = (string) ( $settings['store_id']      ?? '' );
$qr_valid_time = (string) ( $settings['qr_valid_time'] ?? '600' );
$payment_type  = (string) ( $settings['payment_type']  ?? 'onetime' );

// v2.41.0：api_key / secret_key 永不從 $settings 取「值」回顯到 input，
// 改以 _is_set 旗標判斷是否要顯示「已設定」標記，並把 input value 強制留空。
$api_key_is_set    = isset( $api_key_is_set )    ? (bool) $api_key_is_set    : (bool) ( $settings['api_key_is_set']    ?? false );
$secret_key_is_set = isset( $secret_key_is_set ) ? (bool) $secret_key_is_set : (bool) ( $settings['secret_key_is_set'] ?? false );

// 已知儲存失敗優先於殘留的成功旗標；未知錯誤保持既有顯示語意。
$lifecycle_save_failed = isset( $_GET['ys_ec_jkopay_error'] ) && 'provider_lifecycle_save_failed' === sanitize_text_field( wp_unslash( (string) $_GET['ys_ec_jkopay_error'] ) );
$saved = ! $lifecycle_save_failed && isset( $_GET['ys_ec_jkopay_saved'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_GET['ys_ec_jkopay_saved'] ) );

// 核心未達街口的最低版本時要顯示的提示（空字串＝不顯示）。
$core_requirement_notice = isset( $core_requirement_notice ) && is_string( $core_requirement_notice ) ? $core_requirement_notice : '';
?>
<div class="ysca-jkopay-settings">

    <?php
    // 最前面先講版本：用核心的提示元件；核心沒有這個元件時退回 WordPress 原生提示外框，不另寫樣式。
    // 提示後面的換行與縮排放在條件裡：核心達標時，頁面與加版本提示之前逐位元組相同。
    if ( '' !== $core_requirement_notice ) :
        if ( class_exists( YSAdminNoticePartial::class ) ) {
            YSAdminNoticePartial::render( [ 'tone' => 'warning', 'text' => $core_requirement_notice ] );
        } else {
            ?>
            <div class="notice notice-warning"><p><?php echo esc_html( $core_requirement_notice ); ?></p></div>
            <?php
        }
        ?>

    <?php endif; ?><?php if ( $saved ) : ?><?php if ( class_exists( YSAdminNoticePartial::class ) && method_exists( YSAdminNoticePartial::class, 'feedback' ) ) : ?><?php
        // 存檔成功只交給核心的右下浮出通知（YS CART 3.0.5 起），帶結果參數讓重新整理不再跳；
        // 核心沒有浮出通知時照舊用 WordPress 提示外框（下面那段原樣保留，畫出來的位元組不變）。
        YSAdminNoticePartial::feedback( [ 'text' => __( '街口支付設定已儲存。', 'ys-cart' ), 'tone' => 'success', 'query_keys' => [ 'ys_ec_jkopay_saved' ] ] );
        ?><?php else : ?>
        <div class="notice notice-success is-dismissible">
            <p><?php esc_html_e( '街口支付設定已儲存。', 'ys-cart' ); ?></p>
        </div>
    <?php endif; ?><?php endif; ?>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ysca-surface ysca-card ysca-card--soft">
        <?php
        wp_nonce_field( $nonce_action );
        if ( isset( $settings['enabled_snapshot'] ) ) {
            ?>
            <input type="hidden" name="<?php echo esc_attr( YSJkopaySettings::ENABLED_SNAPSHOT_FIELD ); ?>" value="<?php echo esc_attr( $settings['enabled_snapshot'] ); ?>" />
            <?php
        }
        ?>
        <input type="hidden" name="action" value="ys_ec_jkopay_save_settings" />

        <div class="ysca-form-grid">

            <div class="ysca-field">
                    <label class="ysca-field__label" for="ys_ec_jkopay_enabled"><?php esc_html_e( '啟用街口支付', 'ys-cart' ); ?></label>
                    <label class="ysca-checkbox-line">
                        <input type="checkbox"
                            id="ys_ec_jkopay_enabled"
                            name="ys_ec_jkopay_enabled"
                            value="1"
                            <?php checked( '1', $enabled ); ?> />
                        <?php esc_html_e( '在結帳頁顯示街口支付選項', 'ys-cart' ); ?>
                    </label>
            </div>

            <div class="ysca-field">
                    <span class="ysca-field__label" id="ys_ec_jkopay_test_mode-label"><?php esc_html_e( '執行環境', 'ys-cart' ); ?></span>
                    <div class="ysca-choice-list" role="radiogroup" aria-labelledby="ys_ec_jkopay_test_mode-label">
                        <label class="ysca-choice" for="ys_ec_jkopay_test_mode-0"><input type="radio"
                            id="ys_ec_jkopay_test_mode-0"
                            name="ys_ec_jkopay_test_mode"
                            value="0"
                            <?php checked( '1' !== $test_mode, true ); ?> /> <?php esc_html_e( '正式環境', 'ys-cart' ); ?></label>
                        <label class="ysca-choice" for="ys_ec_jkopay_test_mode-1"><input type="radio"
                            id="ys_ec_jkopay_test_mode-1"
                            name="ys_ec_jkopay_test_mode"
                            value="1"
                            <?php checked( '1', $test_mode ); ?><?php echo '1' === $test_mode ? ' aria-describedby="ys_ec_jkopay_test_mode-1-note"' : ''; ?> /> <?php esc_html_e( '測試環境', 'ys-cart' ); ?></label>
                    </div>
                    <?php if ( '1' === $test_mode ) : ?>
                    <p class="ysca-field__hint" id="ys_ec_jkopay_test_mode-1-note">
                        <?php esc_html_e( '目前是測試環境，不會真的扣款。', 'ys-cart' ); ?><?php esc_html_e( '上線前請改成「正式環境」，並換成正式環境的三組金鑰。', 'ys-cart' ); ?>
                    </p>
                    <?php endif; ?>
            </div>

            <div class="ysca-field">
                    <label class="ysca-field__label" for="ys_ec_jkopay_store_id"><?php esc_html_e( '商店 ID', 'ys-cart' ); ?></label>
                    <input type="text"
                        id="ys_ec_jkopay_store_id"
                        name="ys_ec_jkopay_store_id"
                        value="<?php echo esc_attr( $store_id ); ?>"
                        class="ysca-input"
                        autocomplete="off"
                        maxlength="36"
                        pattern="[0-9a-fA-F\-]{36}" />
                    <p class="ysca-field__hint"><?php esc_html_e( '街口端核發的商家代號（36 字 UUID 格式）。', 'ys-cart' ); ?></p>
            </div>

            <div class="ysca-field">
                    <label class="ysca-field__label" for="ys_ec_jkopay_api_key">
                        <?php esc_html_e( 'API Key', 'ys-cart' ); ?>
                        <?php if ( $api_key_is_set ) : ?>
                            <span class="ysca-badge ysca-badge--success ysca-secret-saved-badge">
                                <?php esc_html_e( '✓ 已設定', 'ys-cart' ); ?>
                            </span>
                        <?php endif; ?>
                    </label>
                    <?php /* v2.41.0：value 強制為空，避免把已加密儲存的金鑰解密後寫進 DOM。 */ ?>
                    <input type="password"
                        id="ys_ec_jkopay_api_key"
                        name="ys_ec_jkopay_api_key"
                        value=""
                        class="ysca-input"
                        autocomplete="new-password"
                        spellcheck="false"
                        placeholder="<?php echo $api_key_is_set
                            ? esc_attr__( '已設定，留空保留現有值；輸入新值即更新', 'ys-cart' )
                            : esc_attr__( '請貼上街口商家核發的 API Key', 'ys-cart' ); ?>" />
                    <button type="button"
                        class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-password-toggle"
                        data-target="ys_ec_jkopay_api_key"
                        aria-label="<?php esc_attr_e( '顯示密碼', 'ys-cart' ); ?>">
                        <?php esc_html_e( '顯示', 'ys-cart' ); ?>
                    </button>
                    <?php if ( ! $api_key_is_set ) : ?>
                    <p class="ysca-field__hint"><?php esc_html_e( '會放在每次 API 請求的 api-key 標頭。', 'ys-cart' ); ?></p>
                    <?php endif; ?>
            </div>

            <div class="ysca-field">
                    <label class="ysca-field__label" for="ys_ec_jkopay_secret_key">
                        <?php esc_html_e( 'Secret Key', 'ys-cart' ); ?>
                        <?php if ( $secret_key_is_set ) : ?>
                            <span class="ysca-badge ysca-badge--success ysca-secret-saved-badge">
                                <?php esc_html_e( '✓ 已設定', 'ys-cart' ); ?>
                            </span>
                        <?php endif; ?>
                    </label>
                    <?php /* v2.41.0：value 強制為空，避免把 HMAC secret 解密後寫進 DOM。 */ ?>
                    <input type="password"
                        id="ys_ec_jkopay_secret_key"
                        name="ys_ec_jkopay_secret_key"
                        value=""
                        class="ysca-input"
                        autocomplete="new-password"
                        spellcheck="false"
                        placeholder="<?php echo $secret_key_is_set
                            ? esc_attr__( '已設定，留空保留現有值；輸入新值即更新', 'ys-cart' )
                            : esc_attr__( '請貼上街口商家核發的 Secret Key', 'ys-cart' ); ?>" />
                    <button type="button"
                        class="ysca-btn ysca-btn--ghost ysca-btn--sm ys-ec-password-toggle"
                        data-target="ys_ec_jkopay_secret_key"
                        aria-label="<?php esc_attr_e( '顯示密碼', 'ys-cart' ); ?>">
                        <?php esc_html_e( '顯示', 'ys-cart' ); ?>
                    </button>
                    <?php if ( ! $secret_key_is_set ) : ?>
                    <p class="ysca-field__hint"><?php esc_html_e( '用於計算 HMAC-SHA256 摘要。請妥善保密，切勿分享給第三方。', 'ys-cart' ); ?></p>
                    <?php endif; ?>
            </div>

            <div class="ysca-field">
                    <label class="ysca-field__label" for="ys_ec_jkopay_payment_type"><?php esc_html_e( '付款型態', 'ys-cart' ); ?></label>
                    <?php
                    // v2.38.1：街口真實 spec 用 onetime / regular。向下相容 v2.38.0 舊值
                    // （onepage→onetime / app→regular），讓既有設定 render 時仍能正確 selected。
                    $payment_type_is_onetime = in_array( $payment_type, [ 'onetime', 'onepage' ], true );
                    $payment_type_is_regular = in_array( $payment_type, [ 'regular', 'app' ], true );
                    ?>
                    <select id="ys_ec_jkopay_payment_type" name="ys_ec_jkopay_payment_type" class="ysca-select">
                        <option value="onetime" <?php selected( $payment_type_is_onetime, true ); ?>>
                            <?php esc_html_e( '一次付款', 'ys-cart' ); ?>
                        </option>
                        <option value="regular" <?php selected( $payment_type_is_regular, true ); ?>>
                            <?php esc_html_e( '定期扣款', 'ys-cart' ); ?>
                        </option>
                    </select>
                    <p class="ysca-field__hint">
                        <?php esc_html_e( '一次付款為標準消費；定期扣款用於訂閱型商品（會在街口端帶出授權確認流程）。', 'ys-cart' ); ?>
                    </p>
            </div>

            <div class="ysca-field">
                    <label class="ysca-field__label" for="ys_ec_jkopay_qr_valid_time"><?php esc_html_e( 'QR Code 有效時間（秒）', 'ys-cart' ); ?></label>
                    <input type="number"
                        id="ys_ec_jkopay_qr_valid_time"
                        name="ys_ec_jkopay_qr_valid_time"
                        value="<?php echo esc_attr( $qr_valid_time ); ?>"
                        min="60"
                        max="1800"
                        step="30"
                        class="ysca-input" />
                    <p class="ysca-field__hint"><?php esc_html_e( '範圍 60 ~ 1800 秒，預設 600 秒（10 分鐘）。', 'ys-cart' ); ?></p>
            </div>

            <div class="ysca-field">
                <span class="ysca-field__label"><?php esc_html_e( '付款結果通知網址', 'ys-cart' ); ?></span>
                    <code class="ysca-code-pill ysca-input-full">
                        <?php echo esc_html( $callback_url ); ?>
                    </code>
                    <p class="ysca-field__hint">
                        <?php esc_html_e( '請把這個網址填到街口商家後台的「Result URL」。', 'ys-cart' ); ?>
                    </p>
            </div>

        </div>

        <p class="ysca-inline-actions ysca-inline-actions--start">
            <button type="submit" class="ysca-btn ysca-btn--primary">
                <?php esc_html_e( '儲存街口支付設定', 'ys-cart' ); ?>
            </button>
        </p>
    </form>

    <?php
    // v2.39.5：測試連線（settings 已存在時才顯示，避免在「完全沒設」狀態下誤導使用者）
    // 即使 api_key / secret_key 已設定但 store_id 未填，仍渲染按鈕，
    // 後端 controller 會回 incomplete_config 並列出缺項。
    if ( '' !== $store_id || $api_key_is_set || $secret_key_is_set ) :
        ?>
        <section class="ysca-surface ysca-card ysca-card--soft ysca-jkopay-test-connection-card">
            <header class="ysca-card__head">
                <h2 class="ysca-card__title">
                <span class="dashicons dashicons-admin-network" aria-hidden="true"></span>
                <?php esc_html_e( '測試連線', 'ys-cart' ); ?>
                </h2>
            </header>
            <div>
                <p>
                    <?php esc_html_e( '不會建立任何真實交易。', 'ys-cart' ); ?>
                </p>
                <p class="ysca-inline-actions ysca-inline-actions--start">
                    <button type="button"
                        class="ysca-btn ysca-btn--ghost"
                        id="ys-ec-jkopay-test-connection">
                        <?php esc_html_e( '測試連線', 'ys-cart' ); ?>
                    </button>
                    <span id="ys-ec-jkopay-test-status" class="ysca-field__hint"></span>
                </p>
                <p class="ysca-field__hint">
                    <?php esc_html_e( '若顯示「✓ 連線正常」表示設定有效；若顯示「✗ 認證失敗」請檢查 API Key / Secret Key 是否完整且未被截斷。', 'ys-cart' ); ?>
                </p>
            </div>
        </section>
    <?php endif; ?>
