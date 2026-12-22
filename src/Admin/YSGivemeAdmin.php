<?php
/**
 * Giveme provider admin settings.
 *
 * @package YangSheep\GivemeEInvoice\Admin
 */

namespace YangSheep\GivemeEInvoice\Admin;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Admin\YSAdminApp;
use YangSheep\Ecommerce\Admin\YSAdminAssets;
use YangSheep\Ecommerce\Admin\YSProviderAdmin;
use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
use YangSheep\Ecommerce\Invoice\YSInvoiceExactEffectProviderInterface;
use YangSheep\Ecommerce\Invoice\YSInvoiceManager;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider;
use YangSheep\GivemeEInvoice\YSGivemePlugin;

final class YSGivemeAdmin {

	public const OPTION_SETTINGS = 'ys_ec_giveme_settings';
	public const OPTION_ENABLED  = 'ys_ec_giveme_enabled';

	public const NONCE_ACTION     = 'ys_ec_save_giveme_settings';
	public const ADMIN_POST_ACTION = 'ys_ec_save_giveme_settings';
	public const MENU_SLUG         = 'ys-provider-giveme';
	public const CAP               = 'manage_options';

	/** 關閉 Giveme 並存檔後，導到 YS CART 供應商頁時帶的參數。 */
	private const DISABLED_NOTICE_ARG = 'ys_ec_giveme_disabled';

	public static function register_admin_post_handlers(): void {
		add_action( 'admin_post_ys_ec_save_giveme_settings', [ self::class, 'handle_save' ] );
		add_action( 'admin_notices', [ self::class, 'render_disabled_notice' ] );
	}

	/** YS CART 有右下通知與原位一行字時為真；沒有的版本沿用頁首提示。 */
	public static function has_inline_feedback(): bool {
		return method_exists( YSAdminNoticePartial::class, 'feedback' ) && method_exists( YSAdminNoticePartial::class, 'line' );
	}

	/** 供應商頁上的「已儲存、已停用」；關閉後設定頁不存在，結果要在這一頁說。 */
	public static function render_disabled_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 只決定要不要顯示存檔結果。
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$flag = isset( $_GET[ self::DISABLED_NOTICE_ARG ] ) && '1' === $_GET[ self::DISABLED_NOTICE_ARG ];
		// phpcs:enable
		if ( ! $flag || self::providers_page() !== $page || ! current_user_can( self::CAP ) ) {
			return;
		}

		$message = __( 'Giveme 設定已儲存，Giveme 已停用。', 'ys-cart-giveme-einvoice' );
		if ( self::has_inline_feedback() ) {
			YSAdminNoticePartial::feedback( [ 'tone' => 'success', 'text' => $message, 'query_keys' => [ self::DISABLED_NOTICE_ARG ] ] );
			return;
		}
		printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $message ) );
	}

	/** 只宣告已完成重做介面的設定頁。 */
	public static function khamba_routes( $routes ): array {
		$routes = is_array( $routes ) ? $routes : [];
		$routes[ self::MENU_SLUG ] = [ '' ];
		return $routes;
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( '權限不足', 'ys-cart-giveme-einvoice' ) );
		}

		$provider = self::resolve_provider();
		$fields   = self::resolve_settings_fields( $provider );
		$settings = self::resolve_settings( $provider );
		$enabled  = self::is_provider_enabled();
		$notice   = self::resolve_notice();

		YSAdminApp::open(
			__( 'Giveme 電子發票', 'ys-cart-giveme-einvoice' ),
			__( '電商系統 / 電子發票 / Giveme', 'ys-cart-giveme-einvoice' )
		);

		if ( method_exists( YSAdminAssets::class, 'is_rebuilt_request' ) && YSAdminAssets::is_rebuilt_request() ) {
			$kh_template = YS_GIVEME_EINVOICE_DIR . 'templates/admin/settings-kh.php';
			if ( is_file( $kh_template ) ) {
				include $kh_template;
			}
		} else {
			include YS_GIVEME_EINVOICE_DIR . 'templates/admin/settings.php';
		}

		YSAdminApp::close();
	}

	public static function handle_save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( '權限不足', 'ys-cart-giveme-einvoice' ) );
		}

		check_admin_referer( self::NONCE_ACTION );

		$provider = self::resolve_provider();
		$fields   = self::resolve_settings_fields( $provider );
		$existing = self::resolve_settings( $provider );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$raw = wp_unslash( $_POST );
		// phpcs:enable

		$sanitized = self::sanitize_settings_payload( $fields, $raw, $existing );
		$sanitized = self::preserve_unusable_password( $sanitized, $raw );

		update_option( self::OPTION_SETTINGS, self::prepare_settings_for_storage( $sanitized ), true );

		$enabled = ! empty( $raw[ self::OPTION_ENABLED ] ) ? '1' : '0';
		$saved   = self::sync_provider_lifecycle( '1' === $enabled );
		if ( $saved ) {
			// 核心拒絕寫入時，保留發票供應商仍會讀取的舊開關。
			update_option( self::OPTION_ENABLED, $enabled, true );
		}
		$page       = self::MENU_SLUG;
		$notice_key = $saved ? 'ys_ec_giveme_saved' : 'ys_ec_giveme_save_failed';
		if ( $saved && '1' !== $enabled && self::has_provider_lifecycle() ) {
			// YS CART 只替啟用中的供應商註冊設定頁，關閉後導回設定頁會是「沒有存取權限」。
			$page       = self::providers_page();
			$notice_key = self::DISABLED_NOTICE_ARG;
		}

		wp_safe_redirect(
			add_query_arg(
				[
					'page'      => $page,
					$notice_key => '1',
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private static function resolve_provider(): ?YSGivemeInvoiceProvider {
		if ( ! class_exists( YSGivemeInvoiceProvider::class ) ) {
			return null;
		}

		return new YSGivemeInvoiceProvider();
	}

	private static function is_provider_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_provider_enabled(
				'ys_giveme',
				YSGivemePlugin::manifest()
			);
		}

		return '1' === (string) get_option( self::OPTION_ENABLED, '0' );
	}

	private static function has_provider_lifecycle(): bool {
		return is_callable( [ YSProviderLifecycleState::class, 'set_provider_enabled' ] );
	}

	/** 列出電子發票供應商的 YS CART 頁面；較早的版本和金物流放在同一頁。 */
	private static function providers_page(): string {
		return method_exists( YSProviderAdmin::class, 'render_invoice' ) ? 'ys-ec-invoice-providers' : 'ys-ec-providers';
	}

	private static function sync_provider_lifecycle( bool $enabled ): bool {
		if ( ! self::has_provider_lifecycle() ) {
			return true;
		}

		// 舊核心沒有回傳結果，只有明確的 false 代表寫入失敗。
		return false !== YSProviderLifecycleState::set_provider_enabled(
			'ys_giveme',
			$enabled,
			YSGivemePlugin::manifest()
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function resolve_settings_fields( ?YSGivemeInvoiceProvider $provider ): array {
		if ( null !== $provider ) {
			$fields = $provider->get_settings_fields();
			if ( [] !== $fields ) {
				return $fields;
			}
		}

		return [
			[
				'key'         => 'uncode',
				'label'       => '統一編號 uncode',
				'type'        => 'text',
				'required'    => true,
				'placeholder' => '',
				'description' => '',
				'default'     => '',
			],
			[
				'key'         => 'idno',
				'label'       => '帳號 idno',
				'type'        => 'text',
				'required'    => true,
				'placeholder' => '',
				'description' => '',
				'default'     => '',
			],
			[
				'key'         => 'password',
				'label'       => 'API password',
				'type'        => 'password',
				'required'    => true,
				'placeholder' => '',
				'description' => '',
				'default'     => '',
			],
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function resolve_settings( ?YSGivemeInvoiceProvider $provider ): array {
		if ( null !== $provider ) {
			return $provider->get_settings();
		}

		$stored = get_option( self::OPTION_SETTINGS, [] );
		return is_array( $stored ) ? $stored : [];
	}

	/**
	 * @param array<int,array<string,mixed>> $fields
	 * @param array<string,mixed>            $raw
	 * @param array<string,mixed>            $existing
	 * @return array<string,mixed>
	 */
	private static function sanitize_settings_payload( array $fields, array $raw, array $existing ): array {
		$sanitized = [];

		foreach ( $fields as $field ) {
			$key = (string) ( $field['key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}

			$type = (string) ( $field['type'] ?? 'text' );
			$val  = $raw[ $key ] ?? '';

			switch ( $type ) {
				case 'toggle':
					$sanitized[ $key ] = ! empty( $val ) ? '1' : '0';
					break;

				case 'select':
					$candidate    = is_scalar( $val ) ? sanitize_text_field( (string) $val ) : '';
					// PHP 會把 '0'、'1'、'2' 這類陣列鍵轉成整數；先轉回字串再嚴格比對，否則課稅別永遠退回預設值。
					$allowed_keys = array_map( 'strval', array_keys( (array) ( $field['options'] ?? [] ) ) );
					$default      = (string) ( $field['default'] ?? '' );
					$sanitized[ $key ] = ( [] !== $allowed_keys && in_array( $candidate, $allowed_keys, true ) ) ? $candidate : $default;
					break;

				case 'password':
					$candidate = is_scalar( $val ) ? sanitize_text_field( (string) $val ) : '';
					$sanitized[ $key ] = '' === $candidate ? (string) ( $existing[ $key ] ?? '' ) : $candidate;
					break;

				case 'textarea':
					$sanitized[ $key ] = is_scalar( $val ) ? sanitize_textarea_field( (string) $val ) : '';
					break;

				case 'text':
				default:
					$sanitized[ $key ] = is_scalar( $val ) ? sanitize_text_field( (string) $val ) : '';
					break;
			}
		}

		return $sanitized;
	}

	/**
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private static function prepare_settings_for_storage( array $settings ): array {
		if ( isset( $settings['password'] ) ) {
			$settings['password'] = self::encrypt_password( (string) $settings['password'] );
		}

		return $settings;
	}

	private static function encrypt_password( string $password ): string {
		$password = trim( $password );
		if ( '' === $password || ! class_exists( YSCrypto::class ) || self::looks_encrypted( $password ) ) {
			return $password;
		}

		try {
			$encrypted = YSCrypto::encrypt_for_storage( $password );
			return '' !== $encrypted ? $encrypted : $password;
		} catch ( \Throwable $e ) {
			return $password;
		}
	}

	private static function decrypt_password( string $password ): string {
		$password = trim( $password );
		if ( '' === $password || ! class_exists( YSCrypto::class ) || ! self::looks_encrypted( $password ) ) {
			return $password;
		}

		try {
			return YSCrypto::decrypt_from_storage( $password );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	public static function password_needs_reentry(): bool {
		$stored = get_option( self::OPTION_SETTINGS, [] );
		$raw    = is_array( $stored ) ? trim( (string) ( $stored['password'] ?? '' ) ) : '';

		return '' !== $raw && self::looks_encrypted( $raw ) && '' === self::decrypt_password( $raw );
	}

	/**
	 * 還不能自動開立、自動作廢時的說明；能自動處理時回空字串。
	 *
	 * 有 YSInvoiceExactEffectProviderInterface 的 YS CART，只替實作它的供應商自動處理。發票設定開著其中一項時請店家先關閉，
	 * 不代替店家改設定。
	 */
	public static function manual_issue_hint(): string {
		if ( ! interface_exists( YSInvoiceExactEffectProviderInterface::class )
			|| is_subclass_of( YSGivemeInvoiceProvider::class, YSInvoiceExactEffectProviderInterface::class ) ) {
			return '';
		}

		$invoice = YSInvoiceManager::get_settings();

		return 'auto' === ( $invoice['mode'] ?? '' ) || ! empty( $invoice['auto_void_on_cancel'] )
			? __( '目前請在訂單頁手動開立；發票設定的「自動開立」與「取消訂單自動作廢」請先關閉。', 'ys-cart-giveme-einvoice' )
			: __( '目前請在訂單頁手動開立。', 'ys-cart-giveme-einvoice' );
	}

	/** 已儲存的密碼解不開時的說明；沒有問題回空字串。 */
	public static function password_error(): string {
		return self::password_needs_reentry()
			? __( '已儲存的 API password 無法解密，請重新輸入後儲存。', 'ys-cart-giveme-einvoice' )
			: '';
	}

	/**
	 * @param array<string,mixed> $sanitized
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	private static function preserve_unusable_password( array $sanitized, array $raw ): array {
		$posted = is_scalar( $raw['password'] ?? '' ) ? trim( (string) ( $raw['password'] ?? '' ) ) : '';
		if ( '' !== $posted || '' !== (string) ( $sanitized['password'] ?? '' ) ) {
			return $sanitized;
		}

		$stored = get_option( self::OPTION_SETTINGS, [] );
		$raw_pw = is_array( $stored ) ? (string) ( $stored['password'] ?? '' ) : '';
		if ( '' !== $raw_pw && self::looks_encrypted( $raw_pw ) ) {
			$sanitized['password'] = $raw_pw;
		}

		return $sanitized;
	}

	private static function looks_encrypted( string $value ): bool {
		$decoded = base64_decode( $value, true );

		return false !== $decoded && strlen( $decoded ) >= 28;
	}

	/**
	 * @return array{type:string,message:string}|null
	 */
	private static function resolve_notice(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- query string only drives PRG notices.
		if ( ! empty( $_GET['ys_ec_giveme_save_failed'] ) ) {
			return [
				'type'    => 'save_error',
				'message' => __( '設定未完整儲存，請重新整理後再試', 'ys-cart-giveme-einvoice' ),
			];
		}
		if ( ! empty( $_GET['ys_ec_giveme_saved'] ) ) {
			return [
				'type'    => 'success',
				'message' => __( '設定已儲存。', 'ys-cart-giveme-einvoice' ),
			];
		}
		// phpcs:enable

		$password_error = self::password_error();

		return '' !== $password_error ? [ 'type' => 'error', 'message' => $password_error ] : null;
	}
}
