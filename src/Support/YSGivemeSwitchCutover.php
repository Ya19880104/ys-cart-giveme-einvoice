<?php
/**
 * 更新到 0.1.6 時的一次性整理：供應商頁開著、實際上卻不能開立的，照舊不開立。
 *
 * 0.1.2 以前還要看設定頁另外存的一份開關（ys_ec_giveme_enabled），那一份是關的就不能開立，畫面卻寫已啟用。
 * 0.1.3 起只看供應商頁，那一份留著不動，所以光看它分不出店家是從哪一版更新，要再看有沒有用 Giveme 開過發票。
 *
 * @package YangSheep\GivemeEInvoice\Support
 */

namespace YangSheep\GivemeEInvoice\Support;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin;
use YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider;
use YangSheep\GivemeEInvoice\YSGivemePlugin;

final class YSGivemeSwitchCutover {

	/** 整理過的記號。 */
	private const OPTION_SETTLED = 'ys_ec_giveme_switch_settled';

	/** '1' 是更新時把供應商頁的 Giveme 改成停用，店家還沒有打開或按過儲存；其他是 '0'。 */
	private const OPTION_TURNED_OFF = 'ys_ec_giveme_update_turned_off';

	/** 和 YSGivemeAutoInvoiceProvider::OPTION_SINCE 相同；沒有自動介面的 YS CART 不能載入那個檔案。 */
	private const OPTION_AUTO_SINCE = 'ys_ec_giveme_auto_since';

	/** 更新後的第一個請求整理一次。回 false 是讀不到資料或開關寫不進去：這次先不要開立，下一個請求再試。 */
	public static function settle(): bool {
		if ( false !== get_option( self::OPTION_SETTLED ) ) {
			if ( YSGivemePlugin::is_enabled() && '1' === (string) get_option( self::OPTION_TURNED_OFF, '0' ) ) {
				self::forget_turned_off();
			}
			return true;
		}

		// 有一筆沒有讀到就先不整理：讀不到記號會重新整理一次，讀不到其他幾筆會判斷錯。
		foreach ( [ self::OPTION_SETTLED, YSGivemeAdmin::OPTION_ENABLED, YSGivemeInvoiceProvider::OPTION_SETTINGS, self::OPTION_AUTO_SINCE ] as $name ) {
			if ( ! self::option_read( $name ) ) {
				return false;
			}
		}

		$turn_off = self::was_not_issuing();
		if ( null === $turn_off || ! self::switches_read() ) {
			return false;
		}
		if ( $turn_off ) {
			// 先記再改：改成停用之後才進來的請求，不會把它當成店家自己關的。
			update_option( self::OPTION_TURNED_OFF, '1' );
			// 舊核心沒有回傳結果，只有明確的 false 代表寫入失敗。
			if ( false === YSProviderLifecycleState::set_provider_enabled( 'ys_giveme', false, YSGivemePlugin::manifest() ) ) {
				return false;
			}
		}
		// 每個請求都會看它；沒有這一筆時，每次都要多查一次資料庫。
		add_option( self::OPTION_TURNED_OFF, '0' );

		// 開著但必填沒有填好、密碼解不開的，更新當下沒有在開立：自動開立從現在重新算，更新前付款的訂單不會在填好之後補開。
		if ( (int) get_option( self::OPTION_AUTO_SINCE, 0 ) > 0 && YSGivemePlugin::is_enabled() && ! ( new YSGivemeInvoiceProvider() )->is_enabled() ) {
			update_option( self::OPTION_AUTO_SINCE, time() );
		}

		// 同時有好幾個請求時，只有寫進記號的那一個寫日誌。
		if ( add_option( self::OPTION_SETTLED, '1' ) && $turn_off ) {
			YSLogger::info( 'invoice', '更新 Giveme 電子發票外掛後照舊不開立：設定頁原本是關閉的，已把供應商頁的 Giveme 改成停用。', [ 'provider_id' => 'ys_giveme' ] );
		}

		return true;
	}

	/** 更新時被改成停用、店家還沒有打開或按過儲存時的說明；其他時候是空字串。 */
	public static function turned_off_note(): string {
		return '1' === (string) get_option( self::OPTION_TURNED_OFF, '0' ) && ! YSGivemePlugin::is_enabled()
			? __( '更新時依設定頁的開關改成停用；要繼續開發票，請在這裡打開。', 'ys-cart-giveme-einvoice' )
			: '';
	}

	/** 店家已經自己決定開或關，不再說明。 */
	public static function forget_turned_off(): void {
		update_option( self::OPTION_TURNED_OFF, '0' );
	}

	/** 供應商頁的開關剛才真的讀到了嗎。設定讀取出錯時，這個請求一直當成沒有存過，所以再直接讀一次；讀取出錯、或剛才當成沒有現在卻讀得到，都是還不知道。 */
	public static function switches_read(): bool {
		if ( ! method_exists( YSEcommerce::class, 'read_setting_for_update' ) ) {
			return true; // 較早的 YS CART 分不出讀不到和沒有存過。
		}

		$core = YSEcommerce::get_instance();
		foreach ( [ YSProviderLifecycleState::provider_key( 'ys_giveme' ), (string) ( YSGivemePlugin::manifest()['legacy_setting_key'] ?? '' ) ] as $key ) {
			$used = $core->get_setting( $key, null ); // 要先看：下一行會清掉這個請求記住的值。
			$read = $core->read_setting_for_update( $key );
			if ( 'read_failed' === $read['status'] || ( null === $used && 'value' === $read['status'] ) ) {
				return false;
			}
		}

		return true;
	}

	/** 這一筆 WordPress 設定剛才真的讀到了嗎。讀取出錯時 get_option() 也當成沒有存過，所以沒有值的再直接讀一次：讀得到、又真的沒有這一筆，才是沒有存過。 */
	public static function option_read( string $name ): bool {
		if ( false !== get_option( $name ) ) {
			return true;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 要略過這個請求記住的結果。
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		if ( null !== $stored ) {
			// 有物件快取的網站會一直記得「沒有存過」；清掉，下一次才讀得到。
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( $name, 'options' );
		}

		return null === $stored && '' === (string) $wpdb->last_error;
	}

	/** 供應商頁開著，更新前卻因為另外存的那一份是關的而不能開立；讀不到資料時回 null。 */
	private static function was_not_issuing(): ?bool {
		$old = get_option( YSGivemeAdmin::OPTION_ENABLED );
		if ( false === $old || '1' === (string) $old
			// 0.1.4 起記下的，有它就是已經只看供應商頁的版本。
			|| false !== get_option( self::OPTION_AUTO_SINCE )
			|| ! YSGivemePlugin::is_enabled() ) {
			return false;
		}

		// 供應商頁打開之後還有 Giveme 的發票紀錄，代表更新前就能開立。發票的時間是網站當地時間，開關的時間照資料庫，所以先換算。
		global $wpdb;
		$tables = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- 表名由 YS CART 提供。
		$opened = $wpdb->get_var( $wpdb->prepare( "SELECT UNIX_TIMESTAMP(updated_at) FROM {$tables}settings WHERE setting_key = %s", YSProviderLifecycleState::provider_key( 'ys_giveme' ) ) );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		$used = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tables}invoices WHERE provider = %s AND created_at >= %s", YSGivemeInvoiceProvider::ID, wp_date( 'Y-m-d H:i:s', (int) $opened ) ) );
		// phpcs:enable

		return null === $used || '' !== (string) $wpdb->last_error ? null : 0 === (int) $used;
	}
}
