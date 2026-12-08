<?php
/**
 * 街口重複付款：訂單已由別的付款方式或別筆交易付清後，又收到已驗章的街口成功款。
 *
 * 處理方式：寫兩筆訂單備註＋寄一封店家信，不自動退款。
 *   - 關單（先前收過款）的訂單：Core 付款生命週期會處理並通知店家，外掛照常交 Core，不在這裡重寫。
 *   - 訂單仍是已付款狀態：Core 沒有中央處理，由這裡做——
 *       - 付款明細的訂單備註兩筆：原付款（付款方式、交易號、金額）與這筆街口款（交易號、金額）。
 *       - 店家信一封：Core 有中央店家信 YSEmailManager::send_payment_settlement_admin_notice() 與既有範本就走 Core；
 *         沒有（Core 2.69.9 以前，或範本不在）就用 wp_mail 寄純文字信給 YS CART 設定的店家信箱（沒設定用站台管理員信箱），
 *         主旨寫明「可能重複付款」。兩者都寄不了時只寫備註並記 CRITICAL，之後的重送寄得了時再寄。
 *   - 同一筆街口交易只記一次、只寄一次：備註、冪等鍵與「已通知」認領在同一句 payment_detail CAS 寫入
 *     （訂單狀態與付款欄位前像都進 WHERE）；只有真的寫進去的那一次請求寄信。不用時間鎖。
 *     紀錄帶這次請求的隨機記號（recorded_by／notified_by）；Core 回結果不確定時讀回核對記號，是我們的才算寫成。
 *   - 這裡認定的重複付款，正好是 YSJkopayPaymentObservation::success_guard() 一定擋下的情況（已付款、街口編號屬於這張訂單的
 *     付款嘗試、付款閘道不是街口或入帳的是別筆交易），Core 不可能把這筆入帳；所以 Core 回可重試（例如已出貨、完成的訂單沒有
 *     Core 付款收據）或終局拒收都可以改走這裡，不必讓街口一直重送。
 *     兩邊用同一套入帳交易號紀錄（YSJkopayPaymentObservation::settled_trades()：通知入帳記下的交易號、查單入帳備註）：
 *     這筆在紀錄裡是同一筆交易的重送，不算重複付款；不在紀錄裡（含交易號欄位殘留的舊交易號）就是重複付款，
 *     重複付款不會寫進入帳交易號紀錄（紀錄只隨 Core 收下的入帳寫入）。
 *
 * @package YangSheep\YSCartJkopay\Gateway\Jkopay
 */

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Enums\YSOrderStatus;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;

final class YSJkopayDuplicatePayment {

    /** payment_detail 上的重複付款紀錄：交易鍵 → 這筆街口款、原付款與「已通知」時間。 */
    public const KEY = '_ys_jkopay_duplicate_payments';

    /** Core 既有的店家信範本（Core 處理關單後收到付款時也用這一個）。 */
    public const TEMPLATE = 'admin_payment_received_after_close';

    private const NOT_DUPLICATE = 'not_duplicate';
    private const RECORDED      = 'recorded';
    private const ALREADY       = 'already_recorded';
    private const CHANGED       = 'payment_changed';
    private const UNREADABLE    = 'unreadable';

    /** 結果不確定時讀回的判斷：是我們寫的、不是（沒寫成或別人寫的）、讀不到。 */
    private const OURS    = 'ours';
    private const OTHER   = 'other';
    private const UNKNOWN = 'unknown';

    /**
     * 是重複付款就記兩筆備註並寄店家信（同一筆交易一次）。
     *
     * @return array{success:bool,action:string,message:string}|null 不是重複付款，或紀錄格式壞了寫不進去時回 null，
     *         由呼叫端照原本流程留訂單事件與 CRITICAL。
     */
    public static function record( int $order_id, string $platform_id, string $trade_no, ?float $amount ): ?array {
        if ( $order_id <= 0 || '' === $trade_no || ! method_exists( YSPaymentDetailStore::class, 'mutate' ) ) {
            return null;
        }
        YSOrder::forget( $order_id );
        $order = YSOrder::find( $order_id );
        if ( ! is_object( $order ) || ! is_string( $order->status ?? null ) || ! self::is_duplicate( $order, self::order_detail( $order ), $trade_no ) ) {
            return null;
        }
        $status   = $order->status;
        $number   = is_string( $order->order_number ?? null ) ? $order->order_number : '';
        $gateway  = self::row_gateway( $order );
        $label    = self::method_label( $order, $gateway );
        $mailer   = self::mailer();
        $key      = hash( 'sha256', $platform_id . '|' . $trade_no );
        $trade    = YSJkopayWebhookHandler::utf8_cut( $trade_no, 64 );
        $platform = YSJkopayWebhookHandler::utf8_cut( $platform_id, 64 );
        $paid     = self::amount_text( $amount );
        // 這一次請求自己的記號：寫進紀錄（建立者／認領者），結果不確定時讀回核對是不是我們寫的。不是時間鎖。
        $token    = bin2hex( random_bytes( 16 ) );
        $claimed  = false;
        $entry    = null;

        try {
            $result = YSPaymentDetailStore::mutate(
                $order_id,
                static function ( array $detail, int $attempt, &$decision, ?object $row = null ) use ( $order_id, $number, $trade_no, $platform_id, $gateway, $label, $mailer, $key, $trade, $platform, $paid, $token, &$claimed, &$entry ): ?array {
                    unset( $attempt );
                    $claimed = false;
                    $entry   = null;
                    // 這一次 CAS 讀到的訂單列才算數：已不是重複付款（例如已改回未付款），或這個街口編號不屬於這張訂單的
                    // 任何付款嘗試，就交回原本流程（與 success_guard 擋下的條件一致：只有「已由別的付款收款」才算重複付款）。
                    if ( null === $row || ! self::is_duplicate( $row, $detail, $trade_no )
                        || YSJkopayPaymentAttempt::CLASS_UNKNOWN === YSJkopayPaymentAttempt::classify( $order_id, $platform_id, $detail, $row, $number ) ) {
                        $decision = self::NOT_DUPLICATE;
                        return null;
                    }
                    if ( self::row_gateway( $row ) !== $gateway ) {
                        $decision = self::CHANGED;
                        return null;
                    }
                    $book  = $detail[ self::KEY ] ?? [];
                    $notes = $detail['notes'] ?? [];
                    if ( ! is_array( $book ) || ( [] !== $book && array_is_list( $book ) ) || ! is_array( $notes )
                        || ( array_key_exists( $key, $book ) && ! is_array( $book[ $key ] ) ) ) {
                        // 壞掉的紀錄不轉空覆蓋。
                        $decision = self::UNREADABLE;
                        return null;
                    }
                    $current = $book[ $key ] ?? null;
                    if ( null === $current ) {
                        $original_trade  = YSJkopayWebhookHandler::utf8_cut( self::original_trade( $detail, $row, $gateway ), 64 );
                        $original_amount = self::amount_text( self::original_amount( $detail, $row ) );
                        $now             = current_time( 'mysql' );
                        $notes[] = [
                            'note' => sprintf(
                                '重複付款核對：這張訂單先前已由「%s」收款（交易號 %s，金額 %s）。',
                                $label,
                                '' !== $original_trade ? $original_trade : '未記錄',
                                '' !== $original_amount ? $original_amount : '未記錄'
                            ),
                            'type' => 'warning',
                            'time' => $now,
                        ];
                        $notes[] = [
                            'note' => sprintf(
                                '重複付款核對：訂單已付款後又收到街口支付付款成功（交易號 %s，金額 %s），可能是重複付款。這筆沒有併入訂單、系統不會自動退款；請到街口後台核對，確認重複後請退款給顧客。',
                                $trade,
                                '' !== $paid ? $paid : '未提供'
                            ),
                            'type' => 'warning',
                            'time' => $now,
                        ];
                        $detail['notes'] = $notes;
                        $current = [
                            'platform_order_id' => $platform,
                            'trade_no'          => $trade,
                            'amount'            => $paid,
                            'original'          => [ 'gateway' => $gateway, 'label' => $label, 'trade_no' => $original_trade, 'amount' => $original_amount ],
                            'recorded_at'       => $now,
                            'recorded_by'       => $token,
                            'notified_at'       => null,
                            'notified_by'       => null,
                        ];
                    } elseif ( null !== ( $current['notified_at'] ?? null ) || null === $mailer ) {
                        // 已記過；信已認領過，或現在仍寄不了信：不再寫。
                        $decision = self::ALREADY;
                        return null;
                    }
                    if ( null !== $mailer ) {
                        // 「已通知」和備註同一句 CAS 認領：並行的重送只有一方寫得進去，也只有那一方寄信。
                        $current['notified_at'] = current_time( 'mysql' );
                        $current['notified_by'] = $token;
                        $claimed = true;
                    }
                    $book[ $key ]        = $current;
                    $detail[ self::KEY ] = $book;
                    $entry               = $current;
                    $decision            = self::RECORDED;
                    return $detail;
                },
                5, true, [], $status, [ 'gateway_id', 'payment_method', 'gateway_trade_no', 'total' ]
            );
        } catch ( \Throwable $error ) {
            if ( ! is_array( $entry ) ) {
                // 還沒產生我們的紀錄就失敗：交回原本流程（呼叫端記 Core 處理未完成並要求重送）。
                throw $error;
            }
            // 我們的紀錄已送出寫入、之後才失敗（例如 Core 讀回時丟例外）：當成結果不確定，下面讀回核對。
            $result = null;
        }

        $decision = null !== $result ? $result->get_decision() : null;
        if ( null !== $result && $result->is_persisted() ) {
            // 紀錄帶著這次請求的記號，落盤（含讀到的狀態已等於我們要寫的）就是我們寫的。
            $landed = self::RECORDED === $decision && is_array( $entry ) ? self::OURS : self::OTHER;
        } elseif ( self::NOT_DUPLICATE === $decision || self::UNREADABLE === $decision ) {
            return null;
        } elseif ( self::ALREADY === $decision ) {
            return [ 'success' => true, 'action' => 'recorded_duplicate', 'message' => '重複付款已記錄過' ];
        } else {
            // 結果不確定（例如 CAS 已贏但讀回前別人推進了別的鍵）：讀回這筆紀錄，記號是我們的才算寫成。
            // 不這樣核的話，備註與「已通知」可能已落盤、信卻沒寄，重送時看到已記錄——那封信就永遠不會寄出。
            $landed = is_array( $entry ) ? self::entry_landed( $order_id, $key, $entry ) : self::OTHER;
        }
        if ( self::UNKNOWN === $landed ) {
            // 讀回本身失敗：不知道有沒有寫進去。不寄信（最多一次），要求重送；重送若看到已記錄就不會再寄，所以要寫清楚。
            YSLogger::error( 'jkopay_webhook', 'CRITICAL: 街口重複付款的寫入結果讀不回來：訂單備註可能已寫入、店家信可能未寄；請查訂單備註，必要時自行通知店家', [
                'order_id' => $order_id,
                'trade_no' => $trade,
            ] );
            return [ 'success' => false, 'action' => 'duplicate_record_uncertain', 'message' => '重複付款紀錄結果未確認，店家信可能未寄' ];
        }
        if ( self::OURS !== $landed ) {
            YSLogger::error( 'jkopay_webhook', 'CRITICAL: 街口重複付款的訂單備註寫不進去，要求重送', [ 'order_id' => $order_id ] );
            return [ 'success' => false, 'action' => 'duplicate_record_failed', 'message' => '重複付款尚未寫入訂單備註' ];
        }
        YSLogger::error( 'jkopay_webhook', 'CRITICAL: 街口重複付款：訂單已由其他付款收款，這筆街口款沒有入帳，需店家核對後退款', [
            'order_id'          => $order_id,
            'trade_no'          => $trade,
            'original_gateway'  => $gateway,
        ] );
        if ( $claimed && null !== $mailer ) {
            self::send( $mailer, $order_id, $entry );
        } elseif ( null === $mailer ) {
            YSLogger::error( 'jkopay_webhook', 'CRITICAL: 街口重複付款店家信無法寄出（沒有 Core 店家信，也沒有店家收件信箱）；訂單備註已寫入', [ 'order_id' => $order_id ] );
        }
        return [ 'success' => true, 'action' => 'recorded_duplicate', 'message' => '重複付款已寫入訂單備註' ];
    }

    /**
     * 結果不確定時重讀訂單：這筆紀錄的建立者與認領者記號都等於我們寫的，才算這次寫成
     * （同 Core YSPaymentEffects 只核自己那一格的做法，別的鍵被推進不算失敗）。讀不到回 UNKNOWN。
     */
    private static function entry_landed( int $order_id, string $key, array $entry ): string {
        try {
            YSOrder::forget( $order_id );
            $order  = YSOrder::find( $order_id );
            $detail = is_object( $order ) ? json_decode( (string) ( $order->payment_detail ?? '' ), true ) : null;
            if ( ! is_array( $detail ) ) {
                return self::UNKNOWN;
            }
            $have = is_array( $detail[ self::KEY ] ?? null ) ? ( $detail[ self::KEY ][ $key ] ?? null ) : null;
            $ours = is_array( $have )
                && ( $entry['recorded_by'] ?? null ) === ( $have['recorded_by'] ?? null )
                && ( $entry['notified_by'] ?? null ) === ( $have['notified_by'] ?? null );
            return $ours ? self::OURS : self::OTHER;
        } catch ( \Throwable $error ) {
            unset( $error );
            return self::UNKNOWN;
        }
    }

    /**
     * 訂單是已付款狀態，而且付款閘道不是街口、或入帳的是另一筆交易。讀不到狀態不算（交回原本流程）。
     * 與 success_guard 同一套依據：有入帳交易號紀錄（YSJkopayPaymentObservation::settled_trades()）就只認紀錄，
     * 這筆在紀錄裡是同一筆交易的重送，不在就是另一筆（交易號欄位殘留的舊值也算另一筆）；沒有紀錄才看交易號欄位。
     */
    private static function is_duplicate( object $row, array $detail, string $trade_no ): bool {
        if ( ! is_string( $row->status ?? null ) || ! class_exists( YSOrderStatus::class )
            || true !== YSOrderStatus::safeFrom( $row->status )?->is_paid() ) {
            return false;
        }
        $bound   = is_string( $row->gateway_trade_no ?? null ) ? $row->gateway_trade_no : '';
        $settled = YSJkopayPaymentObservation::settled_trades( $detail );
        if ( [] !== $settled ) {
            $bound = in_array( $trade_no, $settled, true ) ? $trade_no : (string) end( $settled );
        }
        return ! in_array( self::row_gateway( $row ), [ '', YSJkopayGateway::GATEWAY_ID ], true )
            || ( '' !== $bound && $bound !== $trade_no );
    }

    /** 訂單列上的付款明細（解不開＝空陣列）。 */
    private static function order_detail( object $order ): array {
        $detail = json_decode( (string) ( $order->payment_detail ?? '' ), true );
        return is_array( $detail ) ? $detail : [];
    }

    private static function row_gateway( object $row ): string {
        $gateway = is_string( $row->gateway_id ?? null ) ? $row->gateway_id : '';
        if ( '' === $gateway && is_string( $row->payment_method ?? null ) ) {
            $gateway = $row->payment_method;
        }
        return $gateway;
    }

    /**
     * 原付款的交易號：原付款是街口、而且有入帳交易號紀錄，就用紀錄的最後一筆（通知入帳記下的優先，其次查單入帳備註；
     * 交易號欄位可能殘留舊值）；否則用交易號欄位。
     */
    private static function original_trade( array $detail, object $row, string $gateway ): string {
        $settled = YSJkopayPaymentObservation::settled_trades( $detail );
        if ( in_array( $gateway, [ '', YSJkopayGateway::GATEWAY_ID ], true ) && [] !== $settled ) {
            return (string) end( $settled );
        }
        return is_string( $row->gateway_trade_no ?? null ) ? $row->gateway_trade_no : '';
    }

    /** 原付款金額：付款明細記的實付金額，沒有就用訂單金額。 */
    private static function original_amount( array $detail, object $row ): mixed {
        $paid = $detail['paid_amount'] ?? null;
        if ( ( is_int( $paid ) || is_float( $paid ) || ( is_string( $paid ) && is_numeric( $paid ) ) ) && (float) $paid > 0 ) {
            return $paid;
        }
        return $row->total ?? null;
    }

    /** 金額顯示：正數才顯示，最多兩位小數，不猜千分位文字。 */
    private static function amount_text( mixed $amount ): string {
        if ( ! is_int( $amount ) && ! is_float( $amount ) && ! ( is_string( $amount ) && is_numeric( $amount ) ) ) {
            return '';
        }
        $value = (float) $amount;
        if ( ! is_finite( $value ) || $value <= 0 ) {
            return '';
        }
        return rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
    }

    /** 付款方式名稱：Core 讀得到就用 Core 的顯示名稱，否則用付款方式代碼。 */
    private static function method_label( object $order, string $gateway ): string {
        $fallback = '' !== $gateway ? $gateway : '未記錄的付款方式';
        $display  = 'YangSheep\\Ecommerce\\Services\\Payment\\YSOrderPaymentMethodDisplay';
        if ( '' === $gateway || ! class_exists( $display ) || ! method_exists( $display, 'name' ) ) {
            return $fallback;
        }
        try {
            $name = $display::name( $order, $gateway );
            return is_string( $name ) && '' !== trim( $name ) ? YSJkopayWebhookHandler::utf8_cut( trim( $name ), 120 ) : $fallback;
        } catch ( \Throwable $error ) {
            unset( $error );
            return $fallback;
        }
    }

    /**
     * 店家信的寄法：Core 中央店家信與範本都在就走 Core（manager）；否則有收件信箱就用 wp_mail（to）。
     * 兩者都不行回 null：不認領「已通知」，備註照寫。
     *
     * @return array{manager?:object,to?:string}|null
     */
    private static function mailer(): ?array {
        $class = 'YangSheep\\Ecommerce\\Email\\YSEmailManager';
        if ( class_exists( $class ) && method_exists( $class, 'get_instance' )
            && method_exists( $class, 'send_payment_settlement_admin_notice' ) && method_exists( $class, 'get_template' ) ) {
            try {
                $manager = $class::get_instance();
                if ( is_object( $manager ) && is_object( $manager->get_template( self::TEMPLATE ) ) ) {
                    return [ 'manager' => $manager ];
                }
            } catch ( \Throwable $error ) {
                unset( $error );
            }
        }
        $to = function_exists( 'wp_mail' ) ? self::store_email() : '';
        return '' !== $to ? [ 'to' => $to ] : null;
    }

    /** 店家收件信箱：YS CART 設定的店家信箱，沒設定用站台管理員信箱（同 Core 店家通知）。 */
    private static function store_email(): string {
        $fallback = function_exists( 'get_option' ) ? (string) get_option( 'admin_email', '' ) : '';
        if ( class_exists( YSEcommerce::class ) && method_exists( YSEcommerce::class, 'get_instance' ) ) {
            try {
                $configured = YSEcommerce::get_instance()->get_setting( 'admin_email', $fallback );
                if ( is_string( $configured ) && '' !== trim( $configured ) ) {
                    return trim( $configured );
                }
            } catch ( \Throwable $error ) {
                unset( $error );
            }
        }
        return trim( $fallback );
    }

    /** 已認領「已通知」之後才寄；寄送失敗不補寄（同 Core 付款收尾店家信），只留紀錄。 */
    private static function send( array $channel, int $order_id, array $entry ): void {
        $mailer = $channel['manager'] ?? null;
        try {
            YSOrder::forget( $order_id );
            $order = YSOrder::find( $order_id );
            if ( ! is_object( $order ) ) {
                throw new \RuntimeException( 'order not readable' );
            }
            $sent = is_object( $mailer )
                ? $mailer->send_payment_settlement_admin_notice( self::TEMPLATE, $order, self::core_notice( $order, $order_id, $entry ) )
                : self::send_plain( (string) ( $channel['to'] ?? '' ), $order, $order_id, $entry );
            if ( true !== $sent ) {
                throw new \RuntimeException( 'mail not sent' );
            }
        } catch ( \Throwable $error ) {
            YSLogger::error( 'jkopay_webhook', 'CRITICAL: 街口重複付款店家信沒有寄出；已記為已通知，不會補寄', [
                'order_id'    => $order_id,
                'error_class' => get_class( $error ),
            ] );
        }
    }

    /** Core 中央店家信範本的欄位（HTML 範本，值要跳脫）。 */
    private static function core_notice( object $order, int $order_id, array $entry ): array {
        $status   = (string) ( $order->status ?? '' );
        $original = is_array( $entry['original'] ?? null ) ? $entry['original'] : [];
        return [
            'order_status_label' => sprintf( '%s（訂單先前已收過款，這筆可能是重複付款）', self::status_label( $status ) ),
            'paid_source'        => '街口支付回報付款成功',
            'trade_no'           => (string) ( $entry['trade_no'] ?? '—' ),
            'merchant_trade_no'  => '' !== (string) ( $entry['platform_order_id'] ?? '' ) ? (string) $entry['platform_order_id'] : '—',
            'paid_amount'        => '' !== (string) ( $entry['amount'] ?? '' ) ? (string) $entry['amount'] : '—',
            'admin_order_url'    => self::admin_order_url( $order_id ),
            'close_handling'     => sprintf(
                '這張訂單先前已由「%s」收款（交易號 %s，金額 %s），這筆街口款可能是<strong>重複付款</strong>（兩筆收款都留在訂單備註）。系統沒有把這筆併入訂單，也<strong>不會自動退款</strong>；請到街口後台核對，確認重複後請退款給顧客。',
                self::esc( (string) ( $original['label'] ?? '' ) ),
                self::esc( '' !== (string) ( $original['trade_no'] ?? '' ) ? (string) $original['trade_no'] : '未記錄' ),
                self::esc( '' !== (string) ( $original['amount'] ?? '' ) ? (string) $original['amount'] : '未記錄' )
            ),
        ];
    }

    /** Core 沒有中央店家信時：wp_mail 純文字信，主旨寫明可能重複付款。 */
    private static function send_plain( string $to, object $order, int $order_id, array $entry ): bool {
        if ( '' === $to ) {
            return false;
        }
        $original = is_array( $entry['original'] ?? null ) ? $entry['original'] : [];
        $number   = is_string( $order->order_number ?? null ) && '' !== $order->order_number ? $order->order_number : '#' . $order_id;
        $known    = static fn( mixed $value ): string => '' !== (string) $value ? self::plain( (string) $value ) : '未記錄';
        $subject  = sprintf( '[%s] 訂單 %s 可能重複付款，請到街口後台核對', self::plain( function_exists( 'get_option' ) ? (string) get_option( 'blogname', '' ) : '' ), self::plain( $number ) );
        $body     = implode( "\n", [
            sprintf( '訂單 %s 先前已收款，之後又收到一筆街口支付付款成功，這筆可能是重複付款。', self::plain( $number ) ),
            '',
            sprintf( '原付款：%s（交易號 %s，金額 %s）', $known( $original['label'] ?? '' ), $known( $original['trade_no'] ?? '' ), $known( $original['amount'] ?? '' ) ),
            sprintf( '這筆街口支付：交易號 %s，金額 %s（街口訂單編號 %s）', $known( $entry['trade_no'] ?? '' ), '' !== (string) ( $entry['amount'] ?? '' ) ? self::plain( (string) $entry['amount'] ) : '未提供', $known( $entry['platform_order_id'] ?? '' ) ),
            '',
            '系統沒有把這筆街口款併入訂單，也不會自動退款；兩筆收款都已寫在訂單備註。',
            '請到街口後台核對，確認重複後請退款給顧客。',
            '',
            '訂單：' . self::admin_order_url( $order_id ),
        ] );
        return true === wp_mail( $to, $subject, $body );
    }

    private static function admin_order_url( int $order_id ): string {
        return function_exists( 'admin_url' ) ? (string) admin_url( 'admin.php?page=ys-ec-orders&action=view&id=' . $order_id ) : '';
    }

    private static function status_label( string $status ): string {
        try {
            $label = class_exists( YSOrderStatus::class ) ? YSOrderStatus::safeFrom( $status )?->label() : null;
            return is_string( $label ) && '' !== $label ? $label : $status;
        } catch ( \Throwable $error ) {
            unset( $error );
            return $status;
        }
    }

    /** 純文字信件用：拿掉控制字元（含換行），避免主旨或內文欄位被拆行。 */
    private static function plain( string $text ): string {
        return (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
    }

    private static function esc( string $text ): string {
        return function_exists( 'esc_html' ) ? (string) esc_html( $text ) : htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
    }
}
