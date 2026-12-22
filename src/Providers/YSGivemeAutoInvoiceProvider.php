<?php
/**
 * Giveme provider with automatic issue and void support.
 *
 * @package YangSheep\GivemeEInvoice\Providers
 */

namespace YangSheep\GivemeEInvoice\Providers;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Invoice\YSInvoiceExactEffectProviderInterface;
use YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence;

/**
 * 付款後自動開立、取消訂單自動作廢。組內容、送出、判斷結果都和手動相同（YSGivemeInvoiceProvider）。
 *
 * YS CART 從 2.60 起才有這個介面，所以另外成一個類別；沒有這個介面時不能載入這個檔案。
 * 類別名稱會存進 YS CART 等待中的發票工作（例如付款後幾天才開立），改名會讓那些工作送不出去。
 */
final class YSGivemeAutoInvoiceProvider extends YSGivemeInvoiceProvider implements YSInvoiceExactEffectProviderInterface {

	/** 從什麼時候開始自動開立（時間戳）。 */
	public const OPTION_SINCE = 'ys_ec_giveme_auto_since';

	public const PAID_BEFORE_START = '這張訂單在升級前就付款，沒有自動開立；確認沒有開過發票後再按開立。';

	/** @var array<string,mixed>|null 自動處理時，從 YS CART 指定的連線讀到的設定。 */
	private ?array $effect_settings = null;

	/** 記下開始自動開立的時間，只記一次。 */
	public static function remember_start(): void {
		if ( false === get_option( self::OPTION_SINCE ) ) {
			add_option( self::OPTION_SINCE, time() );
		}
	}

	/** 這張訂單是不是在開始自動開立之前就付款；店家可能已經在 Giveme 後台開過。看不出付款時間時看成立時間，都看不出來也算。 */
	public static function paid_before_start( object $order, int $since ): bool {
		$paid_at = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) ( ( $order->paid_at ?? '' ) ?: ( $order->created_at ?? '' ) ), wp_timezone() );

		return false === $paid_at || $paid_at->getTimestamp() < $since;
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

		if ( [] === $orders || self::paid_before_start( $orders[0], (int) ( $since[0]->option_value ?? PHP_INT_MAX ) ) ) {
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
		if ( null === $settings ) {
			return [ 'dispatch_outcome' => self::DISPATCH_NOT_ATTEMPTED ];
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
