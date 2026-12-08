/**
 * 街口支付（JKoPay）後台測試連線 — v2.39.5
 *
 * 對應 PHP 端：
 *   - 模板：templates/admin/gateways/jkopay-settings.php（含 #ys-ec-jkopay-test-connection 按鈕）
 *   - 端點：POST /wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection
 *   - 控制器：YSJkopayTestConnectionController
 *
 * 流程：
 *   1. 使用者按下「測試連線」 → 顯示「測試中...」
 *   2. fetch POST 帶 X-WP-Nonce
 *   3. 解析 response.success / auth_ok，以共用狀態樣式顯示結果
 *   4. 顯示 round-trip 時間 + test/prod 標記
 *   5. 回覆帶 confirm_check（扣款前確認網址自我檢查）時，在結果後面加一行；
 *      ok 不是 true 就用警示樣式（文字由後端給，沒有文字時用預設警示）。
 */

(function () {
    'use strict';

    var btn = document.getElementById( 'ys-ec-jkopay-test-connection' );
    var status = document.getElementById( 'ys-ec-jkopay-test-status' );

    if ( ! btn || ! status ) {
        return;
    }

    /**
     * 取得 REST nonce — 優先序：
     *   1. wpApiSettings.nonce（WP 註冊 'wp-api' script 後注入）
     *   2. window.ysJkopayTestConnection.nonce（PHP 端 wp_localize_script 注入）
     */
    function getNonce() {
        if ( window.wpApiSettings && window.wpApiSettings.nonce ) {
            return window.wpApiSettings.nonce;
        }
        if ( window.ysJkopayTestConnection && window.ysJkopayTestConnection.nonce ) {
            return window.ysJkopayTestConnection.nonce;
        }
        return '';
    }

    /**
     * 取得 REST 端點 root；若 PHP 端有注入（例如 multisite path），使用之；否則 fallback
     */
    function getEndpoint() {
        if ( window.ysJkopayTestConnection && window.ysJkopayTestConnection.endpoint ) {
            return window.ysJkopayTestConnection.endpoint;
        }
        return '/wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection';
    }

    /**
     * 渲染純文字狀態；重做頁跟隨淺深色，舊頁沿用共用標記樣式。
     *
     * @param {string} title
     * @param {string} detail
     * @param {string} state
     */
    function render( title, detail, state ) {
        var kh = !! status.closest( '.ysca-kh' );
        var tones = kh
            ? { pending: 'text-body-secondary', success: 'text-success-emphasis fw-semibold', danger: 'text-danger-emphasis fw-semibold' }
            : { pending: 'ysca-field__hint', success: 'ysca-badge ysca-badge--success', danger: 'ysca-badge ysca-badge--danger' };
        var primary = document.createElement( 'span' );
        primary.className = tones[ state ];
        var prefix = ! kh && state !== 'pending' ? ( state === 'success' ? '\u2713 ' : '\u2717 ' ) : '';
        primary.textContent = prefix + title;
        while ( status.firstChild ) {
            status.removeChild( status.firstChild );
        }
        status.appendChild( primary );
        if ( detail ) {
            var secondary = document.createElement( 'span' );
            secondary.className = kh ? 'text-body-secondary' : 'ysca-field__hint';
            secondary.textContent = ' (' + detail + ')';
            status.appendChild( secondary );
        }
    }

    /**
     * 失敗訊息渲染（紅色）
     */
    function renderFail( title, detail ) {
        render( title, detail, 'danger' );
    }

    /**
     * 成功訊息渲染（綠色）
     */
    function renderPass( rtMs, isTestMode ) {
        var modeLabel = isTestMode ? 'TEST' : 'PROD';
        render( '連線正常', rtMs + 'ms, ' + modeLabel, 'success' );
    }

    /**
     * 扣款前確認網址自我檢查：接在測試結果後面，一行純文字。
     * 不是物件（或是陣列）就不顯示；ok 嚴格為 true 用說明樣式，其他一律警示樣式。
     */
    function renderConfirm( check ) {
        if ( ! check || typeof check !== 'object' || Array.isArray( check ) ) {
            return;
        }
        var warn = check.ok !== true;
        var text = typeof check.message === 'string' ? check.message : '';
        if ( ! text ) {
            if ( ! warn ) {
                return;
            }
            text = '扣款前確認網址自我檢查未通過，街口付款可能全部失敗。';
        }
        var kh = !! status.closest( '.ysca-kh' );
        var line = document.createElement( 'span' );
        if ( warn ) {
            line.className = kh ? 'alert alert-warning d-block mt-2 mb-0' : 'ysca-notice ysca-notice--warning ysca-notice--compact';
        } else {
            line.className = kh ? 'd-block mt-2 text-body-secondary' : 'ysca-notice ysca-notice--info ysca-notice--compact';
        }
        line.textContent = text;
        status.appendChild( line );
    }

    /**
     * 依後端回覆顯示測試結果（原本的判斷順序不變）。
     */
    function renderResult( result, data ) {
        if ( data.error === 'incomplete_config' ) {
            var missing = Array.isArray( data.missing ) ? data.missing.join( ', ' ) : '未知欄位';
            renderFail( '設定不完整', '缺：' + missing );
            return;
        }

        if ( data.error === 'exception' ) {
            renderFail( '測試發生例外', data.message || '請查看 log' );
            return;
        }

        if ( data.success && data.auth_ok ) {
            renderPass( data.rt_ms || 0, !! data.test_mode );
            return;
        }

        // 非 auth_ok（HTTP 4xx/5xx 或 response code 命中黑名單）
        var http = data.http_status || result.status || 0;
        var code = data.response_code || '—';
        renderFail( '認證失敗', 'HTTP ' + http + ', code: ' + code );
    }

    btn.addEventListener( 'click', function () {
        btn.disabled = true;
        render( '測試中...', '', 'pending' );

        var nonce = getNonce();
        if ( ! nonce ) {
            renderFail( '無法取得 nonce', '請重新整理頁面再試' );
            btn.disabled = false;
            return;
        }

        fetch( getEndpoint(), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-WP-Nonce': nonce,
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: '{}'
        } )
        .then( function ( resp ) {
            // 即使 4xx 也要解 body（後端會帶 error 欄位）
            return resp.json().then( function ( data ) {
                return { httpOk: resp.ok, status: resp.status, data: data };
            } );
        } )
        .then( function ( result ) {
            var data = result.data || {};
            renderResult( result, data );
            renderConfirm( data.confirm_check );
        } )
        .catch( function ( err ) {
            renderFail( '網路錯誤', err && err.message ? err.message : 'unknown' );
        } )
        .then( function () {
            btn.disabled = false;
        } );
    } );
}());
