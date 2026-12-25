<?php
/**
 * Giveme provider with automatic issue and void support.
 *
 * @package YangSheep\GivemeEInvoice\Providers
 */

namespace YangSheep\GivemeEInvoice\Providers;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Invoice\YSInvoiceErrorDisplay;
use YangSheep\Ecommerce\Invoice\YSInvoiceExactEffectProviderInterface;
use YangSheep\Ecommerce\Invoice\YSInvoiceManager;
use YangSheep\Ecommerce\Models\YSInvoice;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence;
use YangSheep\GivemeEInvoice\Support\YSGivemeSwitchCutover;

/**
 * 付款後自動開立、取消訂單自動作廢。組內容、送出、判斷結果都和手動相同（YSGivemeInvoiceProvider）。
 *
 * 較早的 YS CART 沒有這個介面，所以另外成一個類別；沒有這個介面時不能載入這個檔案。
 * 類別名稱會存進 YS CART 等待中的發票工作（例如付款後幾天才開立），改名會讓那些工作送不出去。
 */
final class YSGivemeAutoInvoiceProvider extends YSGivemeInvoiceProvider implements YSInvoiceExactEffectProviderInterface {

	/** 從什麼時候開始自動開立（時間戳）；現在沒有自動開立時是 0。 */
	public const OPTION_SINCE = 'ys_ec_giveme_auto_since';

	/** 升級當下已經取消、退款、付款失敗或移到垃圾桶，發票卻還是已開立的訂單：發票紀錄的 id => 訂單當時的狀態。 */
	private const OPTION_CLOSED = 'ys_ec_giveme_closed_before';

	public const PAID_BEFORE_START = '這張訂單在開始自動開立之前就付款，沒有自動開立；確認沒有開過發票後再按開立。';

	private const ORDER_REOPENED = '處理自動作廢時，訂單已經恢復，發票沒有作廢。要作廢請按「作廢」。';

	/** YS CART 垃圾桶裡的訂單狀態。 */
	private const TRASH = 'trash';

	/** @var array<string,mixed>|null 自動處理時，從 YS CART 指定的連線讀到的設定。 */
	private ?array $effect_settings = null;

	/**
	 * 記下從什麼時候開始自動處理。每次載入供應商時都會呼叫。
	 *
	 * 開立模式改成手動、或 Giveme 停用過，之後再開始自動開立時重新記：中間付款的訂單，店家可能已經在 Giveme 後台開過。
	 * 讀取出錯時，看起來和關著、沒有記過一樣，所以要寫之前再確認一次：沒有真的讀到就什麼都不寫，下一個請求再看。
	 */
	public static function track_start( bool $enabled ): void {
		if ( $enabled && false === get_option( self::OPTION_CLOSED ) && YSGivemeSwitchCutover::option_read( self::OPTION_CLOSED ) ) {
			self::remember_closed_orders();
		}

		// 直接讀發票設定：每個請求都會走到這裡，不為了一個值載入發票管理器。沒有存過時，YS CART 的預設是手動。
		$auto  = $enabled && 'auto' === ( ( (array) get_option( 'ys_ec_invoice_settings', [] ) )['mode'] ?? '' );
		$since = (int) get_option( self::OPTION_SINCE, -1 );
		if ( ( $auto ? $since <= 0 : 0 !== $since )
			&& YSGivemeSwitchCutover::switches_read() && YSGivemeSwitchCutover::option_read( 'ys_ec_invoice_settings' ) && YSGivemeSwitchCutover::option_read( self::OPTION_SINCE ) ) {
			update_option( self::OPTION_SINCE, $auto ? time() : 0 );
		}
	}

	/** 這張訂單是不是在開始自動開立之前就付款；店家可能已經在 Giveme 後台開過。看不出付款時間時看成立時間，都看不出來也算。 */
	public static function paid_before_start( object $order, int $since ): bool {
		return ( YSOrder::paid_at_timestamp( $order ) ?? YSOrder::created_at_timestamp( $order ) ?? 0 ) < $since;
	}

	/**
	 * 訂單頁：發票還是已開立時，說明為什麼沒有作廢。
	 *
	 * @return array{0:string,1:string} 說明和樣式；沒有要說明的，說明是空字串。
	 */
	public static function void_note( object $order, object $invoice ): array {
		$closed  = get_option( self::OPTION_CLOSED, [] )[ (int) $invoice->id ] ?? '';
		$skipped = self::closed_before_note( $closed );
		$reason  = self::void_reason( (string) ( $invoice->error_message ?? '' ) );
		if ( '' === $reason && self::closed_before( $closed, (string) ( $order->status ?? '' ) ) ) {
			$reason = $skipped;
		}

		return [ $reason, in_array( $reason, [ $skipped, self::ORDER_REOPENED ], true ) ? 'muted' : 'danger' ];
	}

	/**
	 * @param array<string,mixed> $invoice_data
	 * @param array<string,mixed> $session_fence
	 * @return array<string,mixed>
	 */
	public function issue_invoice_effect_exact( array $invoice_data, object $db, array $session_fence ): array {
		$order_id = (int) ( $invoice_data['order_id'] ?? 0 );
		$settings = self::read( $db, $session_fence, $session_fence['consumer_tables']['options'], 'option_name', self::OPTION_SETTINGS );
		$since    = self::read( $db, $session_fence, $session_fence['consumer_tables']['options'], 'option_name', self::OPTION_SINCE );
		$orders   = self::read( $db, $session_fence, $session_fence['domain_tables']['orders'], 'id', $order_id );
		$invoices = self::read( $db, $session_fence, $session_fence['consumer_tables']['invoices'], 'order_id', $order_id );
		if ( null === $settings || null === $since || null === $orders || null === $invoices ) {
			return [ 'dispatch_outcome' => self::DISPATCH_NOT_ATTEMPTED ];
		}

		if ( [] === $orders || self::paid_before_start( $orders[0], (int) ( $since[0]->option_value ?? 0 ) ?: PHP_INT_MAX ) ) {
			return self::not_sent( self::PAID_BEFORE_START );
		}
		if ( self::may_be_issued( $invoices ) ) {
			return self::not_sent( self::UNCLEAR_RESULT );
		}

		// 沒有明確結果時也回「失敗」加說明：回「不明」的話，YS CART 會停在處理中，店家看不到說明，也不能再按開立。
		// 之後由 settle_failed_invoice() 和 may_be_issued() 擋住自動再送。
		return self::confirmed( $this->with_settings( $settings, fn (): array => $this->send_issue( $invoice_data ) ) );
	}

	/**
	 * @param array<string,mixed> $session_fence
	 * @return array<string,mixed>
	 */
	public function void_invoice_effect_exact( string $invoice_number, string $reason, object $db, array $session_fence ): array {
		$settings = self::read( $db, $session_fence, $session_fence['consumer_tables']['options'], 'option_name', self::OPTION_SETTINGS );
		$closed   = self::read( $db, $session_fence, $session_fence['consumer_tables']['options'], 'option_name', self::OPTION_CLOSED );
		$invoices = self::read( $db, $session_fence, $session_fence['consumer_tables']['invoices'], 'invoice_number', $invoice_number );
		if ( null === $settings || null === $invoices || null === $closed || [] === $closed ) {
			return [ 'dispatch_outcome' => self::DISPATCH_NOT_ATTEMPTED ];
		}

		// 這件事可能排了很久才處理到，所以看訂單現在的狀態：已經恢復的不作廢。
		// 升級前就取消或退款的，店家可能已經自己處理過這張發票，也不作廢；升級後狀態又變了（取消後才退款）的照常作廢。
		$closed = (array) @unserialize( (string) $closed[0]->option_value, [ 'allowed_classes' => false ] );
		foreach ( $invoices as $invoice ) {
			if ( self::ID !== $invoice->provider ) {
				continue;
			}
			$orders = self::read( $db, $session_fence, $session_fence['domain_tables']['orders'], 'id', (int) $invoice->order_id );
			if ( null === $orders || [] === $orders ) {
				return [ 'dispatch_outcome' => self::DISPATCH_NOT_ATTEMPTED ];
			}
			$status = (string) $orders[0]->status;
			$before = $closed[ (int) $invoice->id ] ?? '';
			$skip   = self::closed_before( $before, $status ) ? self::closed_before_note( $before ) : '';
			// 移到垃圾桶不是恢復：訂單要先取消、退款、逾時或付款失敗，才能移進去。
			if ( self::TRASH !== $status && YSInvoiceManager::order_status_allows_invoice_issue( $status ) ) {
				$skip = self::ORDER_REOPENED;
			}
			if ( '' !== $skip ) {
				// 回「失敗」YS CART 才會收掉這件事，店家也能再按作廢；開立時的回應原樣帶回去。
				return self::confirmed( [ 'success' => false, 'raw' => (array) json_decode( (string) $invoice->raw_response, true ), 'error' => $skip ] );
			}
		}

		$result = $this->with_settings( $settings, fn (): array => parent::void_invoice( $invoice_number, $reason ) );

		return self::UNCLEAR_VOID === $result['error'] ? [ 'dispatch_outcome' => self::DISPATCH_INDETERMINATE ] : self::confirmed( $result );
	}

	/**
	 * 手動作廢沒有明確結果時丟例外：YS CART 會記成「沒有結果」，請店家到平台查，之後手動和自動都不再送出。
	 *
	 * @return array{success:bool,raw:array,error:?string}
	 */
	public function void_invoice( string $invoice_number, string $reason = '' ): array {
		$result = parent::void_invoice( $invoice_number, $reason );
		if ( self::UNCLEAR_VOID === $result['error'] ) {
			throw new \RuntimeException( self::UNCLEAR_VOID );
		}

		return $result;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function get_settings(): array {
		return $this->effect_settings ?? parent::get_settings();
	}

	/**
	 * @param list<object>                 $rows 設定那一列。
	 * @param \Closure():array<string,mixed> $send
	 * @return array<string,mixed>
	 */
	private function with_settings( array $rows, \Closure $send ): array {
		$this->effect_settings = $this->prepare_settings( @unserialize( (string) ( $rows[0]->option_value ?? '' ), [ 'allowed_classes' => false ] ) );
		try {
			return $send();
		} finally {
			$this->effect_settings = null;
		}
	}

	/**
	 * 經 YS CART 指定的連線讀資料；讀取出錯或連線已經換掉時回 null。
	 *
	 * @param array<string,mixed> $session_fence
	 * @return list<object>|null
	 */
	private static function read( object $db, array $session_fence, string $table, string $column, int|string $value ): ?array {
		$fence = YSCheckoutTransactionFence::values( $session_fence );
		if ( null === $fence ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- 表名和連線條件由 YS CART 提供。
		$rows = $db->get_results( $db->prepare( "SELECT * FROM {$table} WHERE {$column} = " . ( is_int( $value ) ? '%d' : '%s' ) . ' AND ' . YSCheckoutTransactionFence::sql( $session_fence ), $value, ...$fence ) );

		return is_array( $rows ) && '' === (string) $db->last_error && YSCheckoutTransactionFence::session_matches( $db, $session_fence ) ? $rows : null;
	}

	/** 記下已經取消、退款、付款失敗或移到垃圾桶，發票卻還是已開立的訂單。讀不到就先不記，下一個請求再試；記下以前，自動作廢不送出。 */
	private static function remember_closed_orders(): void {
		global $wpdb;
		$invoices = YSInvoice::table();
		$orders   = YSOrder::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- 表名由 YS CART 提供。
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.id, o.status FROM {$invoices} i INNER JOIN {$orders} o ON o.id = i.order_id WHERE i.provider = %s AND i.status = 'issued' AND o.status IN ('cancelled','refunded','failed','trash')", self::ID ) );
		if ( is_array( $rows ) && '' === (string) $wpdb->last_error ) {
			add_option( self::OPTION_CLOSED, array_column( $rows, 'status', 'id' ) );
		}
	}

	/** 訂單還是升級當下記下的狀態；之後只是移到垃圾桶的，也算沒有變。 */
	private static function closed_before( string $closed, string $status ): bool {
		return '' !== $closed && in_array( $status, [ $closed, self::TRASH ], true );
	}

	/** 升級前就取消或退款，所以沒有自動作廢的說明。 */
	private static function closed_before_note( string $status ): string {
		return '' === $status ? '' : sprintf( '這張訂單在升級前就%s了，發票沒有自動作廢。要作廢請按「作廢」；已經在 Giveme 後台作廢的不用再按。', [ 'refunded' => '退款', 'failed' => '付款失敗', self::TRASH => '移到垃圾桶' ][ $status ] ?? '取消' );
	}

	/** 作廢沒有成功時，YS CART 記在發票上的原因。 */
	private static function void_reason( string $error ): string {
		if ( 1 !== preg_match( '/^ys_exact_invoice_dispatch:v1:void:[0-9a-f]{64}:(\w+)(?:\n(.*))?$/Ds', $error, $match ) ) {
			return '';
		}

		return match ( $match[1] ) {
			'confirmed_failure'            => $match[2] ?? '',
			'indeterminate_after_dispatch' => self::UNCLEAR_VOID,
			'not_attempted'                => YSInvoiceErrorDisplay::text( $error ),
			default                        => '',
		};
	}

	/**
	 * 決定不送出。YS CART 會先寫一筆失敗紀錄，再由 settle_failed_invoice() 移除。
	 *
	 * @return array<string,mixed>
	 */
	private static function not_sent( string $reason ): array {
		return self::confirmed( [ 'success' => false, 'invoice_number' => '', 'random_code' => '', 'raw' => self::NOT_SENT, 'error' => $reason ] );
	}

	/**
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private static function confirmed( array $result ): array {
		// 回應裡有不是 UTF-8 的字時，YS CART 不收，會變成一直處理中；換成替代字元。
		$result['raw'] = (array) json_decode( (string) json_encode( $result['raw'], JSON_INVALID_UTF8_SUBSTITUTE ), true );

		return [ 'dispatch_outcome' => self::DISPATCH_CONFIRMED, 'result' => $result ];
	}
}
