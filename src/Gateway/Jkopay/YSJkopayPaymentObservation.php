<?php

namespace YangSheep\YSCartJkopay\Gateway\Jkopay;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Enums\YSOrderStatus;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailStore;
use YangSheep\Ecommerce\Services\Payment\YSPaymentDetailResult;
use YangSheep\Ecommerce\Utils\YSLogger;

/** 供方成功觀測先落盤再交 Core 入帳；此紀錄本身絕不代表已入帳或授權去重。 */
final class YSJkopayPaymentObservation {
    public const KEY = '_ys_jkopay_success_observations';

    /** 查單入帳時隨付款明細寫進的訂單備註；括號內是入帳的街口交易號（見 settled_trades()）。 */
    public const QUERY_PAID_NOTE = '街口查單確認付款成功並入帳（交易號 %s）';

    /** 寫進備註的交易號：1～64 字，不含控制字元與全形括號（括號會讓備註裡的交易號讀不準）。 */
    private const QUERY_PAID_TRADE_PATTERN = '[^\x00-\x1F\x7F（）]{1,64}';

    /** 只認完整一行、格式完全相同的查單入帳備註。 */
    private const QUERY_PAID_NOTE_PATTERN = '/^街口查單確認付款成功並入帳（交易號 (' . self::QUERY_PAID_TRADE_PATTERN . ')）$/uD';

    /**
     * 記一筆已驗章的成功觀測（同一份事實只記一次）。
     *
     * 只寫觀測帳本，不寫任何鏡像欄位：號碼歸屬（目前嘗試、舊嘗試、不認得）由呼叫端以付款嘗試身分判斷，
     * 交易號、最後狀態等回呼標記只在 Core 入帳的同一句 CAS 內寫（見 YSJkopayWebhookHandler::detail_patch()）。
     *
     * @return array{persisted:bool,reason:string,entry_id:string}
     */
    public static function record_success( int $order_id, string $platform_id, string $trade_no, ?float $amount, string $source ): array {
        $failed = [ 'persisted' => false, 'reason' => 'observation_not_persisted', 'entry_id' => '' ];
        if ( $order_id <= 0 || '' === $platform_id || '' === $trade_no || ! in_array( $source, [ 'callback', 'query' ], true )
            || ! method_exists( YSPaymentDetailStore::class, 'mutate' ) ) {
            return $failed;
        }
        $facts = [
            'order_id'          => $order_id,
            'platform_order_id' => $platform_id,
            'trade_no'          => $trade_no,
            'status'            => 0,
            'amount'            => null !== $amount && is_finite( $amount ) && $amount > 0
                ? json_encode( $amount, JSON_PRESERVE_ZERO_FRACTION ) : null,
            'source'            => $source,
        ];
        $entry_id = hash( 'sha256', json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) );
        $entry = [ 'kind' => 'provider_success_observed', 'facts' => $facts, 'observed_at' => current_time( 'mysql' ) ];
        try {
            $result = YSPaymentDetailStore::mutate(
                $order_id,
                static function ( array $detail, int $attempt, &$decision ) use ( $facts, $entry_id, $entry ): ?array {
                    unset( $attempt );
                    // 自有 ledger 壞值不能轉空後覆蓋；其餘 detail 一律使用 fresh 值。
                    if ( array_key_exists( self::KEY, $detail ) ) {
                        $ledger = $detail[ self::KEY ];
                        if ( ! is_array( $ledger ) || 1 !== ( $ledger['schema'] ?? null ) || ! is_array( $ledger['entries'] ?? null ) ) {
                            $decision = 'INVALID_OBSERVATION_LEDGER';
                            return null;
                        }
                        foreach ( $ledger['entries'] as $id => $prior ) {
                            if ( ! is_string( $id ) || ! self::valid_entry( $id, $prior ) ) {
                                $decision = 'INVALID_OBSERVATION_ENTRY';
                                return null;
                            }
                        }
                    } else {
                        $ledger = [ 'schema' => 1, 'entries' => [] ];
                    }
                    if ( isset( $ledger['entries'][ $entry_id ] ) ) {
                        if ( self::canonical_facts( $ledger['entries'][ $entry_id ]['facts'] ) !== $facts ) {
                            $decision = 'OBSERVATION_CONFLICT';
                            return null;
                        }
                    } else {
                        $ledger['entries'][ $entry_id ] = $entry;
                    }
                    $decision = 'observed';
                    $detail[ self::KEY ] = $ledger;
                    return $detail;
                },
                5, true, [], null, [ 'gateway_id', 'payment_method', 'gateway_trade_no' ]
            );
            if ( ! $result instanceof YSPaymentDetailResult || ! $result->is_persisted()
                || ! self::valid_entry( $entry_id, $result->get_detail()[ self::KEY ]['entries'][ $entry_id ] ?? null )
                || $facts !== self::canonical_facts( $result->get_detail()[ self::KEY ]['entries'][ $entry_id ]['facts'] ) ) {
                return $failed;
            }
            return [ 'persisted' => true, 'reason' => 'observed', 'entry_id' => $entry_id ];
        } catch ( \Throwable $exception ) {
            YSLogger::error( 'jkopay_webhook', 'CRITICAL: 街口成功觀測無法持久寫入', [ 'order_id' => $order_id ] );
            return $failed;
        }
    }

    /**
     * 成功款交 Core 的已付款守衛：訂單已是已付款狀態，而這筆不是入帳的那一筆時擋下（重複付款，不併進既有收據，
     * 改由重複付款紀錄處理）。入帳的閘道不是街口就一定不是；是街口時，有入帳交易號紀錄（settled_trades()）
     * 就只認紀錄裡的交易號，交易號欄位殘留的舊值不算；沒有紀錄（更早入帳的單）才看交易號欄位是空的或就是這筆。
     * 訂單未付款（含已關單）一律放行，由 Core 依狀態入帳或拒收；關單時 Core 會通知店家。
     *
     * 號碼屬不屬於這張訂單的付款嘗試不在這裡判斷：呼叫端另外組上付款嘗試守衛（YSJkopayPaymentAttempt）。
     *
     * @param array{trade_no:string} $facts
     */
    public static function success_guard( array $facts ): callable {
        return static function ( array $detail, ?object $row = null ) use ( $facts ): bool {
            if ( null === $row ) {
                return false;
            }
            if ( ! self::row_is_paid( $row ) ) {
                return true;
            }
            $gateway = (string) ( $row->gateway_id ?? '' );
            if ( '' === $gateway ) {
                $gateway = (string) ( $row->payment_method ?? '' );
            }
            if ( ! in_array( $gateway, [ '', YSJkopayGateway::GATEWAY_ID ], true ) ) {
                return false;
            }
            $settled = self::settled_trades( $detail );
            if ( [] !== $settled ) {
                return in_array( $facts['trade_no'], $settled, true );
            }
            return in_array( (string) ( $row->gateway_trade_no ?? '' ), [ '', $facts['trade_no'] ], true );
        };
    }

    /**
     * 這張單入帳的街口交易號紀錄，按寫入先後排，最後一筆是原付款要寫的那筆。
     *   - 查單入帳：查單入帳備註（QUERY_PAID_NOTE）裡的交易號。Core 的查單入帳只收付款明細，不收自訂欄位，
     *     備註隨付款明細和入帳同一次寫入，Core 拒收（金額不符等）就不會落盤。
     *   - 通知入帳：Core 收下時同一次寫入記下的 YSJkopayWebhookHandler::META_PAID_TRADE_NO，排在最後。
     * 交易號欄位只能寫一次，待付款單殘留舊交易號時入帳後欄位仍是舊值，所以不能只看欄位。
     * 不看成功觀測寫的 _ys_jkopay_trade_no（交 Core 前就寫），也不看 Core 的 trade_no（只寫一次，可能是更早的非成功通知）。
     * 只回答入帳的是哪幾筆；付款閘道是不是街口由呼叫端另外核。
     *
     * @return list<string>
     */
    public static function settled_trades( array $detail ): array {
        $trades = [];
        $notes  = $detail['notes'] ?? null;
        if ( is_array( $notes ) ) {
            foreach ( $notes as $note ) {
                if ( is_array( $note ) && is_string( $note['note'] ?? null )
                    && 1 === preg_match( self::QUERY_PAID_NOTE_PATTERN, $note['note'], $match ) ) {
                    $trades[] = $match[1];
                }
            }
        }
        $paid = $detail[ YSJkopayWebhookHandler::META_PAID_TRADE_NO ] ?? null;
        if ( is_string( $paid ) && '' !== $paid ) {
            $trades[] = $paid;
        }
        return $trades;
    }

    /**
     * 查單入帳備註的文字；交易號是空的、太長（超過 64 字）、有控制字元或全形括號時回 null，不寫備註
     * （這種交易號讀不回來，寫了也不算入帳交易號紀錄）。
     */
    public static function query_paid_note( string $trade_no ): ?string {
        return 1 === preg_match( '/^' . self::QUERY_PAID_TRADE_PATTERN . '$/uD', $trade_no ) ? sprintf( self::QUERY_PAID_NOTE, $trade_no ) : null;
    }

    /** 讀不到狀態時當已付款（只放行同閘道、同交易號），不擴大放行範圍。 */
    private static function row_is_paid( object $row ): bool {
        if ( ! property_exists( $row, 'status' ) || ! is_string( $row->status ) ) {
            return true;
        }
        if ( class_exists( YSOrderStatus::class ) ) {
            return true === YSOrderStatus::safeFrom( $row->status )?->is_paid();
        }
        return ! in_array( $row->status, [ 'pending', 'offline_payment', 'cancelled', 'failed', 'timeout' ], true );
    }

    /**
     * 非成功狀態的交易歸屬：訂單列與明細已綁的交易號是空的或就是這筆。
     * 閘道與付款嘗試由 YSJkopayPaymentAttempt::guard_for() 判斷，這裡只補交易號一項。
     */
    public static function owns_trade( array $detail, ?object $row, string $trade_no ): bool {
        if ( null === $row ) {
            return false;
        }
        foreach ( [ $row->gateway_trade_no ?? '', $detail[ YSJkopayWebhookHandler::META_TRADE_NO ] ?? '' ] as $trade ) {
            if ( ! in_array( $trade, [ null, '', $trade_no ], true ) ) {
                return false;
            }
        }
        return true;
    }

    private static function valid_entry( string $id, mixed $entry ): bool {
        if ( ! is_array( $entry ) || 'provider_success_observed' !== ( $entry['kind'] ?? null )
            || ! is_string( $entry['observed_at'] ?? null ) || '' === $entry['observed_at'] || ! is_array( $entry['facts'] ?? null ) ) {
            return false;
        }
        $facts = self::canonical_facts( $entry['facts'] );
        return null !== $facts && hash_equals( $id, hash( 'sha256', json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) ) );
    }

    /** MySQL JSON 可以重排鍵序；身分雜湊固定欄序，不靠物件儲存順序。 */
    private static function canonical_facts( array $facts ): ?array {
        $keys = array_keys( $facts );
        sort( $keys );
        if ( $keys !== [ 'amount', 'order_id', 'platform_order_id', 'source', 'status', 'trade_no' ]
            || ! is_int( $facts['order_id'] ) || $facts['order_id'] <= 0 || 0 !== $facts['status']
            || ! is_string( $facts['platform_order_id'] ) || '' === $facts['platform_order_id']
            || ! is_string( $facts['trade_no'] ) || '' === $facts['trade_no']
            || ! in_array( $facts['source'], [ 'callback', 'query' ], true )
            || ( null !== $facts['amount'] && ( ! is_string( $facts['amount'] ) || ! is_numeric( $facts['amount'] )
                || ! is_finite( (float) $facts['amount'] ) || (float) $facts['amount'] <= 0 ) ) ) {
            return null;
        }
        return [
            'order_id' => $facts['order_id'],
            'platform_order_id' => $facts['platform_order_id'],
            'trade_no' => $facts['trade_no'],
            'status' => $facts['status'],
            'amount' => $facts['amount'],
            'source' => $facts['source'],
        ];
    }
}
