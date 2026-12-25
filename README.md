# YS CART - JKoPay

External JKoPay gateway provider for YS CART.

## Requirements

- WordPress 6.0+
- PHP 8.1+
- YS CART 2.69.9+

YS CART 低於 2.69.9 時結帳頁不列出街口支付、也不送出交易，街口設定頁會顯示「需要 YS CART 2.69.9 以上，目前版本無法使用街口支付」；請先更新 YS CART，再更新本外掛。舊版核心的「金流設置」頁這時可能把街口標成「API 尚未完成設定」，那段文字由核心產生，實際原因以街口設定頁的版本提示為準。付款通知與主動查詢照常驗章、留下紀錄，但不保證自動入帳：在 YS CART 2.61.7 上，付款成功不會入帳，只記進遲到付款紀錄、留下訂單事件與 CRITICAL log，要人工入帳。

## Provider contract

- Gateway ID: `ys_ec_jkopay`
- Admin page slug: `ys-provider-jkopay`
- Payment callback: `/wp-json/ys-ecommerce-headless/v1/payment/jkopay/callback`
- Payment confirmation (Entry `confirm_url`): `/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm`
- Admin test route: `/wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection`
- JKoPay API hosts: `https://onlinepay.jkopay.com` (production), `https://test-onlinepay.jkopay.app` (UAT)

## 設定頁和街口文件的名稱對照

| 設定頁 | 街口文件 |
|---|---|
| 商店 ID | `store_id` |
| API Key | `api_key` |
| Secret Key | `secret_key` |
| 付款型態「一次付款」「定期扣款」 | `payment_type`：`onetime`、`regular` |
| 付款結果通知網址 | `result_url` |
| 執行環境「正式環境」 | `https://onlinepay.jkopay.com` |
| 執行環境「測試環境」 | UAT，`https://test-onlinepay.jkopay.app` |

## Headless use

Use YS CART checkout APIs as usual. When an order selects `ys_ec_jkopay`, the gateway creates the JKoPay payment request and returns the provider redirect/payment data through the YS CART checkout response.

The callback route is for JKoPay server notifications. It verifies the provider digest/signature and should not be called directly by storefront code.
The admin test route requires authenticated admin capability and a valid nonce;
it is not a storefront route.
Status/reconciler lookups are provider-scoped and must match JKoPay identifiers
stored by this gateway.

## YS Hub updates

This provider bundles the YS Plugin Hub Client runtime under `vendor/yangsheep/ys-plugin-hub-client`.
YS CART can install the provider from YS Hub, and the provider can then receive updates through YS Hub without adding the PayNow/JKoPay runtime back into YS CART core.
Production defaults to `https://yangsheep.com.tw`; staging may override the Hub URL with `YS_CART_HUB_URL` or the `ys_cart_hub_url` option.

## Included user files

- `docs/headless.md`: headless integration notes
- `sdk/ys-cart-jkopay-headless.js`: lightweight storefront constants/helpers
- `skills/ys-cart-jkopay-headless.md`: headless implementation guidance
- `vendor/yangsheep/ys-plugin-hub-client`: YS Hub install/update runtime

## 付款編號、遲到付款與重複付款

- 街口付款編號跟著 YS CART 付款嘗試：`YSJ{訂單 ID}A{16 碼大寫英數}`，最長 32 字。同一次嘗試沿用同號，重付換新號。
- 付款明細鍵：`ys_jkopay_platform_order_id`（目前嘗試的編號）、`ys_jkopay_operation_key`、`ys_jkopay_amount`（送出時的整數金額）、`ys_jkopay_paid_platform_order_id`（實際付款成功的編號，退款用）、`_ys_jkopay_issued_numbers`（發過的編號，最多 50 個）、`_ys_jkopay_late_settlements`（遲到付款紀錄，最多 20 筆）、`_ys_jkopay_late_paid`（街口已付款但沒有入帳的清單，給 YS CART 判斷能不能重新付款，見下方）、`_ys_jkopay_success_observations`（付款成功通知的回報內容）、`_ys_jkopay_paid_trade_no`（入帳的街口交易號）、`_ys_jkopay_duplicate_payments`（重複付款紀錄）、`ys_jkopay_rounding`（訂單金額有小數時才記，見下方）。
- 這張訂單先前付款嘗試的付款成功（顧客重付或改選其他付款方式後，舊的街口付款才完成）照常交核心入帳。
- 交易序號缺少或無法辨識、金額或幣別不符、核心不收、入帳當下無法判斷屬於哪一次付款嘗試的付款成功通知不會入帳，會記進遲到付款紀錄、留訂單事件（`jkopay_late_payment`），第一次記錄時記 CRITICAL log；訂單已結束時另通知店家。請到街口後台核對並人工處理。
- 顧客到街口付款頁沒付就離開時，YS CART 3.0.5 起滿 15 分鐘開放重新付款（外掛以 `ys_ec_redirect_late_success_recorded` 替街口宣告）。街口已付款但沒有入帳的每一筆（上一條與下面「編號不屬於這張訂單」的付款成功通知，以及主動查詢查到已付款但不符的）另外記進 `_ys_jkopay_late_paid`，以 `ys_ec_payment_late_success_keys` 告訴 YS CART：有紀錄的訂單不開放重新付款，後台付款資訊寫紅字，店家收一封信（已逾時、付款失敗的訂單沿用原本的店家通知；編號不屬於這張訂單的，不論訂單狀態都寄這一封）。同一筆後來入帳時標成 `same_payment`，不再算另一筆錢。這份清單寫不進去時付款通知回 HTTP 500 讓街口重送。1.1.10 以前只留在遲到付款紀錄或 `_ys_jkopay_success_observations` 的訂單，更新後第一個請求（`init`）整批補上，補完記在站台設定 `ys_jkopay_late_paid_catch_up`（`done`）；補完之前不宣告 `ys_ec_redirect_late_success_recorded`，街口訂單不依時間開放重新付款；查詢失敗或有訂單寫不進去時一小時後再試。YS CART 3.0.4 以前沒有這個機制，不寫這份清單，也不找舊紀錄。
- 訂單已由其他付款方式或另一筆街口交易付清後，又收到街口付款成功：訂單寫兩筆備註（原付款、這筆街口款的交易號與金額）並寄一封店家信，不自動退款；同一筆交易只記一次、只寄一次。
- 供應商、付款能力或街口付款方式關掉之後，只要街口的憑證還在，付款通知、主動查詢與街口閘道都照樣登記，先前已付款的訂單可以線上退款；結帳與重新付款的清單不列街口。
- 在街口設定頁關閉「啟用街口支付」只停用供應商，不動付款方式的開關，再啟用時一次恢復；停用中的供應商沒有設定頁，所以存檔後導到供應商管理頁（帶 `ys_ec_jkopay_disabled=1`）。設定頁的開關在供應商與付款方式都開著時才顯示開。閘道的 `is_enabled()` 只看供應商，付款方式的開關與結帳清單由 YS CART 判斷。1.1.10 以前在設定頁關閉會連付款方式一起關掉；更新後第一次進後台檢查一次，付款方式關著、結帳清單還有街口（供應商開著時金鑰也要有填）就把付款方式打開，做過記在站台設定 `ys_ec_jkopay_method_restored`（YS CART 3.0.2 起），設定讀不到或寫不進去時不記、下次再檢查。
- 編號不屬於這張訂單任何付款嘗試的付款成功：不入帳，寫訂單事件（`jkopay_paid_not_settled`）並記 CRITICAL log。
- 主動查詢只查目前付款嘗試綁定的編號。狀態 0 時寫一筆訂單事件（`jkopay_query_paid`），交易序號、幣別、金額都符合才交核心入帳，不能入帳時事件寫明原因；狀態 100（付款失敗）時，付款編號、交易序號、金額都和訂單相同就回報付款失敗，核心照付款期限關單；對不上的（例如訂單金額有小數、舊版送出的付款）回報沒有付款，核心照等候次數關單；目前付款嘗試已記過街口交易序號，而這次回覆的序號不同或沒有給序號時暫緩。其他狀態暫緩。
- Hook `ys_jkopay_late_payment_recorded( int $order_id, array $entry, string $state )`：記進遲到付款紀錄後發送，`$state` 是 `recorded`、`duplicate` 或 `full`。
- Hook `ys_jkopay_payment_status_changed`：只在核心回報訂單狀態實際推進時發送。
- 訂單金額有小數（街口只收整數元）時照常送出，不擋單：送出金額照 YS CART 價格進位設定（無條件捨去、無條件進位、四捨五入）取整，核心讀不到設定時照核心預設無條件捨去；取整後是 0 元時回「訂單金額不正確。」。付款明細記 `ys_jkopay_rounding`（送出用的進位設定）。送出前的綁定核對、扣款前確認、退款金額用同一個取整方式。入帳時街口實收是訂單金額相鄰的整數元就算相符（目前付款嘗試仍要等於送出時的金額），實收照原值交核心：目前已發布的 YS CART 核心（含 3.0.2.x）不接受和訂單金額不同的實收，會拒收取整後的實收，付款通知不入帳、記進遲到付款紀錄並留訂單事件與 CRITICAL log 通知店家，請到街口後台核對後人工確認（主動查詢只留查單成功的訂單事件，訂單留在待付款）；核心自動接受取整後的實收，要等之後的 YS CART 版本。街口金額只收整數或整數字串，浮點數（含 `100.0`）不收。退款上限是「街口實收 − 已經由金流退款的金額」，超過時不送出退款。
- 送出交易時帶 `confirm_url`（扣款前確認）與 `unredeem: 0`。確認端點只在訂單待付款（`pending`、`offline_payment`）、編號是目前的付款嘗試、送出時的金額仍等於訂單金額（訂單金額有小數時是照目前進位設定取整的整數元）時回 `{"valid": true}`；讀取訂單失敗時也回 `true`，由付款通知照常核對。filter `ys_jkopay_entry_confirm_url` 回空字串時不帶 `confirm_url`。
- 後台「測試連線」同時檢查本站的扣款前確認網址（送一個不存在的編號，預期回 `{"valid": false}`）。連不到、被擋、被轉址、回覆不對、網址不是 https 或是本機／內網位址時，測試結果下面顯示警示：街口付款會全部失敗，並列出可能原因。只提醒，不會自動關閉 `confirm_url`。本站連得到不代表街口一定連得到（只擋外部來源的防火牆、解析到內網位址的網域，這裡看不出來）；本站主機不能連回自己時也會出現警示，請從外部確認。
- 付款通知的交易時間存進付款明細 `ys_jkopay_trans_time`（帶 `+08:00` 的 ISO 8601）；格式不對時不存。
- 付款通知讀取訂單失敗時回 HTTP 500 讓街口重送，error log 帶編號、街口交易序號、狀態、金額。查詢成功但沒有這張訂單時，付款成功通知回 HTTP 500 讓街口重送並記 CRITICAL log（編號、街口交易序號、狀態、金額），請到街口後台核對；其他狀態的通知回 200。
- 付款成功通知驗章通過、但寫不進訂單或遲到付款紀錄時（資料庫寫入失敗、核心這次沒有寫入、入帳途中出錯），回 HTTP 500 讓街口重送，並記一筆 CRITICAL log（error 等級、訊息以 `CRITICAL:` 開頭，帶訂單 ID、編號、街口交易序號、狀態、金額）。重送不會重複入帳或重複記帳。街口停止重送後仍看到這則 log 沒有後續成功紀錄時，請到街口後台核對並人工處理。
- 限流：驗章通過的付款通知不計次、不會因為次數被擋。簽章錯誤、缺 body 或 `digest` 的請求共用一個計數，同一來源每分鐘超過 10 次回 HTTP 429（filter `ys_ec_jkopay_invalid_hmac_rate_limit`、`ys_ec_jkopay_invalid_hmac_window` 可調）。經過路由、超過 64 KB 的請求，權限檢查會直接回 HTTP 413，不計次。扣款前確認：格式正確的請求不計次；格式錯誤的請求用另一個同上限的計數，超過回 HTTP 429 與 `{"valid": false}`。兩個路由的權限檢查只看 body 大小、Content-Type（只限付款通知）、IP 允許清單，不依次數拒絕。filter `ys_ec_jkopay_verified_callback_burst`、`ys_ec_jkopay_verified_callback_window` 已不再使用。

## 1.1.13 更新後確認

不用重新設定。退款與街口設定頁都沒有改；主動向街口查詢的改動見 CHANGELOG。

## 1.1.12 更新後確認

不用重新設定。街口回覆付款失敗、已經過了付款期限還停在待付款的訂單，更新後由 YS CART 的排程關閉，庫存、購物金和優惠券會還回來。

## 1.1.11 更新後確認

街口設定頁的「測試模式（UAT）」開關改成「執行環境」，並排「正式環境」「測試環境」兩個選項。存值不變，更新後不用重新設定；請到街口設定頁確認「執行環境」選的是要用的環境。

搭配 YS CART 3.0.6 時，新付款改用訂單編號送出，同一筆訂單重付時序號遞增；已送出的舊格式交易照舊查詢、通知與退款。舊版只用商城單號送出、沒有存下付款編號的成功通知，會留下待核對紀錄，請到街口後台核對後處理，不會自動入帳。

先前在設定頁關閉過街口、之後又重新啟用的網站，更新後結帳頁會重新出現街口支付（YS CART 3.0.2 起，金鑰已填，更新後第一次進後台時恢復；更早的版本請到街口設定頁打開「啟用街口支付」）。不想開放的話，請到「金流設置」關掉街口那一列。

## 1.1.10 更新後確認

本版未對正式／UAT 環境實測；目前未具備街口 UAT 金鑰。

更新後請到街口設定按「測試連線」確認查詢格式。
