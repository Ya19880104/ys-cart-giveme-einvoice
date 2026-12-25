<?php
/**
 * Giveme provider admin settings.
 *
 * @package YangSheep\GivemeEInvoice\Admin
 */

namespace YangSheep\GivemeEInvoice\Admin;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTextPartial;
use YangSheep\Ecommerce\Admin\YSAdminApp;
use YangSheep\Ecommerce\Admin\YSAdminAssets;
use YangSheep\Ecommerce\Admin\YSProviderAdmin;
use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
use YangSheep\Ecommerce\Invoice\YSInvoiceExactEffectProviderInterface;
use YangSheep\Ecommerce\Invoice\YSInvoiceManager;
use YangSheep\Ecommerce\Invoice\YSInvoiceManualIssueMark;
use YangSheep\Ecommerce\Invoice\YSInvoiceRegistry;
use YangSheep\Ecommerce\Models\YSInvoice;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\GivemeEInvoice\Providers\YSGivemeAutoInvoiceProvider;
use YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider;
use YangSheep\GivemeEInvoice\Support\YSGivemeSwitchCutover;
use YangSheep\GivemeEInvoice\YSGivemePlugin;

final class YSGivemeAdmin {

	public const OPTION_SETTINGS = 'ys_ec_giveme_settings';
	/** 設定頁啟用開關的欄位名稱。0.1.2 以前也用這個名稱另外存一份在 wp_options，現在只在更新後讀一次（YSGivemeSwitchCutover），不改。 */
	public const OPTION_ENABLED  = 'ys_ec_giveme_enabled';

	public const NONCE_ACTION     = 'ys_ec_save_giveme_settings';
	public const ADMIN_POST_ACTION = 'ys_ec_save_giveme_settings';
	public const MENU_SLUG         = 'ys-provider-giveme';
	public const CAP               = 'manage_options';

	/** 關閉 Giveme 並存檔後，導到 YS CART 供應商頁時帶的參數。 */
	private const DISABLED_NOTICE_ARG = 'ys_ec_giveme_disabled';

	/** 啟用了卻不能開立時，放一行說明的 YS CART 頁面：總覽、發票設定、電子發票供應商。 */
	private const NOTICE_PAGES = [ 'ys-cart', 'ys-ec-invoice-settings', 'ys-ec-invoice-providers' ];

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
		$enabled  = YSGivemePlugin::is_enabled();
		$notice   = self::resolve_notice();

		$field_errors = self::field_errors( $notice );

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

		$enabled    = ! empty( $raw[ self::OPTION_ENABLED ] );
		// 舊核心沒有回傳結果，只有明確的 false 代表寫入失敗。
		$saved      = false !== YSProviderLifecycleState::set_provider_enabled( 'ys_giveme', $enabled, YSGivemePlugin::manifest() );
		if ( $saved ) {
			YSGivemeSwitchCutover::forget_turned_off();
		}
		$page       = self::MENU_SLUG;
		$notice_key = $saved ? 'ys_ec_giveme_saved' : 'ys_ec_giveme_save_failed';
		if ( $saved && ! $enabled ) {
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

	/** 列出電子發票供應商的 YS CART 頁面；較早的版本和金物流放在同一頁。 */
	private static function providers_page(): string {
		return method_exists( YSProviderAdmin::class, 'render_invoice' ) ? 'ys-ec-invoice-providers' : 'ys-ec-providers';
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
				'label'       => '統一編號',
				'type'        => 'text',
				'required'    => true,
				'placeholder' => '',
				'description' => '',
				'default'     => '',
			],
			[
				'key'         => 'idno',
				'label'       => '帳號',
				'type'        => 'text',
				'required'    => true,
				'placeholder' => '',
				'description' => '',
				'default'     => '',
			],
			[
				'key'         => 'password',
				'label'       => 'API 密碼',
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
	 * 這個版本的 YS CART 還不能自動開立、自動作廢時的說明；能自動處理時回空字串。
	 *
	 * 發票設定開著其中一項時，同一張訂單的其他自動處理會停住，所以請店家先關閉，不代替店家改設定。
	 */
	public static function manual_issue_hint(): string {
		if ( YSGivemePlugin::supports_auto() || ! interface_exists( YSInvoiceExactEffectProviderInterface::class ) ) {
			return '';
		}

		$invoice = YSInvoiceManager::get_settings();

		return 'auto' === ( $invoice['mode'] ?? '' ) || ! empty( $invoice['auto_void_on_cancel'] )
			? __( '目前請在訂單頁手動開立；發票設定的「自動開立」與「取消訂單自動作廢」請先關閉。', 'ys-cart-giveme-einvoice' )
			: __( '目前請在訂單頁手動開立。', 'ys-cart-giveme-einvoice' );
	}

	/** 啟用開關下方的說明：現在是開還是關、和哪一頁是同一個開關（更新時被改成停用的說明原因），以及這個版本的 YS CART 要不要手動開立。 */
	public static function enable_hint(): string {
		$turned_off = YSGivemeSwitchCutover::turned_off_note();
		if ( '' !== $turned_off ) {
			return $turned_off . self::manual_issue_hint();
		}

		$page = 'ys-ec-invoice-providers' === self::providers_page()
			? __( '電子發票供應商', 'ys-cart-giveme-einvoice' )
			: __( '供應商管理', 'ys-cart-giveme-einvoice' );
		$text = YSGivemePlugin::is_enabled()
			/* translators: %s: YS CART 供應商頁的名稱。 */
			? __( '目前已啟用，和「%s」頁是同一個開關。', 'ys-cart-giveme-einvoice' )
			/* translators: %s: YS CART 供應商頁的名稱。 */
			: __( '目前已停用。要啟用請到「%s」頁打開。', 'ys-cart-giveme-einvoice' );

		return sprintf( $text, $page ) . self::manual_issue_hint();
	}

	/**
	 * 不能開立的原因寫在哪一欄下方。
	 *
	 * @param array{type:string,message:string}|null $notice
	 * @return array<string,string> 欄位 => 說明。
	 */
	private static function field_errors( ?array $notice ): array {
		$errors   = array_fill_keys( array_keys( self::missing_fields() ), __( '還沒有填寫，目前不會用 Giveme 開立發票。', 'ys-cart-giveme-einvoice' ) );
		$password = self::password_error();
		if ( '' !== $password ) {
			$errors['password'] = $password;
		}
		if ( 'error' === ( $notice['type'] ?? '' ) && ! self::has_inline_feedback() ) {
			// 沒有原位提示的 YS CART，頁首已經用提示框寫了密碼解不開。
			unset( $errors['password'] );
		}

		return $errors;
	}

	/**
	 * 啟用了但還沒有填好的必填欄位；沒有啟用時是空的。
	 *
	 * @return array<string,string> 欄位 => 設定頁上的名稱。
	 */
	private static function missing_fields(): array {
		return YSGivemePlugin::is_enabled() ? ( self::resolve_provider()?->missing_fields() ?? [] ) : [];
	}

	/** 啟用了卻不能開立的原因；停用或沒有問題時是空字串。 */
	private static function problem(): string {
		$missing = self::missing_fields();
		if ( [] === $missing ) {
			return '';
		}
		if ( self::password_needs_reentry() ) {
			return __( 'Giveme 的 API 密碼解不開，請到 Giveme 設定頁重新填寫。', 'ys-cart-giveme-einvoice' );
		}

		/* translators: %s: 欄位名稱，用頓號隔開。 */
		return sprintf( __( 'Giveme 還沒有填好：%s，請到 Giveme 設定頁填寫。', 'ys-cart-giveme-einvoice' ), implode( '、', $missing ) );
	}

	/** 總覽、發票設定、電子發票供應商頁：啟用了卻不能開立時寫一行原因。只給有原位提示的 YS CART 用。 */
	public static function render_page_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只決定要不要顯示說明。
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( in_array( $page, self::NOTICE_PAGES, true ) ) {
			self::render_problem( [ 'data-ys-notice-placement' => 'page' ] );
		}

		// 3.0.6 起供應商頁一家一列，說明收在名稱旁的問號裡，所以在頁面上再寫一行。
		$turned_off = 'ys-ec-invoice-providers' === $page && version_compare( YS_ECOMMERCE_VERSION, '3.0.6', '>=' ) ? YSGivemeSwitchCutover::turned_off_note() : '';
		if ( '' !== $turned_off ) {
			/* translators: %s: 改成停用的原因。 */
			YSAdminNoticePartial::line( [ 'tone' => 'muted', 'text' => sprintf( __( 'Giveme：%s', 'ys-cart-giveme-einvoice' ), $turned_off ), 'attrs' => [ 'data-ys-notice-placement' => 'page' ] ] );
		}
	}

	/** 供應商頁 Giveme 那一列的說明：更新時被改成停用、店家還沒有決定之前，換成原因。 */
	public static function describe_turned_off( $providers ) {
		$turned_off = is_array( $providers ) && isset( $providers['ys_giveme'] ) ? YSGivemeSwitchCutover::turned_off_note() : '';
		if ( '' !== $turned_off ) {
			$providers['ys_giveme']['description'] = $turned_off;
		}

		return $providers;
	}

	/** @param array<string,string> $attrs */
	private static function render_problem( array $attrs = [] ): void {
		$text = self::problem();
		if ( '' === $text ) {
			return;
		}

		$link = [ 'text' => __( '前往 Giveme 設定', 'ys-cart-giveme-einvoice' ), 'href' => admin_url( 'admin.php?page=' . self::MENU_SLUG ) ];
		if ( self::has_inline_feedback() ) {
			YSAdminNoticePartial::line( [ 'tone' => 'danger', 'text' => $text, 'link' => $link, 'attrs' => $attrs ] );
			return;
		}
		printf( '<p class="ysca-field__error" role="alert">%s <a href="%s">%s</a></p>', esc_html( $text ), esc_url( $link['href'] ), esc_html( $link['text'] ) );
	}

	/** 訂單頁：不能開立時，可以開立的供應商裡沒有 Giveme，寫出原因。已經開立、本來就不開立、或由別家開立的訂單不寫。 */
	private static function render_order_problem( object $order, int $order_id ): void {
		if ( (float) ( $order->total ?? 0 ) <= 0
			|| 'TWD' !== strtoupper( ( $order->currency ?? '' ) ?: 'TWD' )
			|| ( is_callable( [ YSInvoiceManager::class, 'order_status_allows_invoice_issue' ] ) && ! YSInvoiceManager::order_status_allows_invoice_issue( $order->status ?? null ) )
			|| ( class_exists( YSInvoiceManualIssueMark::class ) && YSInvoiceManualIssueMark::is_marked( $order ) )
			|| [] === self::missing_fields()
			|| [] !== array_diff( array_column( YSInvoice::find_by_order( $order_id ), 'status' ), [ 'failed' ] ) ) {
			return;
		}

		// 店家選了別家、而且那一家能開立時，和這張訂單無關。
		$settings = (array) get_option( 'ys_ec_invoice_settings', [] );
		if ( YSGivemeInvoiceProvider::ID === ( $settings['active_provider'] ?? '' ) || null === YSInvoiceRegistry::get_active_for_order( $order_id ) ) {
			self::render_problem();
		}
	}

	/** 訂單頁：說明為什麼不能開立、為什麼沒有自動開立，或為什麼沒有自動作廢。 */
	public static function render_order_note( $order, $order_id ): void {
		if ( ! is_object( $order ) ) {
			return;
		}

		self::render_order_problem( $order, (int) $order_id );
		if ( ! YSGivemePlugin::supports_auto() ) {
			return;
		}

		$invoices = YSInvoice::find_by_order( (int) $order_id );
		$text     = '';
		$tone     = 'muted';
		foreach ( $invoices as $invoice ) {
			if ( 'issued' === $invoice->status && YSGivemeInvoiceProvider::ID === $invoice->provider ) {
				[ $text, $tone ] = YSGivemeAutoInvoiceProvider::void_note( $order, $invoice );
			}
		}
		if ( [] === array_diff( array_column( $invoices, 'status' ), [ 'failed' ] ) && self::is_paid_before_start( $order, (int) $order_id ) ) {
			$text = YSGivemeAutoInvoiceProvider::PAID_BEFORE_START;
		}

		if ( '' !== $text ) {
			YSAdminTextPartial::render( [ 'text' => $text, 'tag' => 'p', 'tone' => $tone ] );
		}
	}

	/** 會自動開立的訂單，因為在開始自動開立之前就付款而沒有開。開立模式是手動時，開始時間是 0，不會算進來。 */
	private static function is_paid_before_start( object $order, int $order_id ): bool {
		return in_array( $order->status ?? '', [ 'processing', 'awaiting_ship', 'shipped', 'completed' ], true )
			&& (float) ( $order->total ?? 0 ) > 0
			&& 'TWD' === strtoupper( ( $order->currency ?? '' ) ?: 'TWD' )
			&& YSInvoiceRegistry::get_active_for_order( $order_id ) instanceof YSGivemeAutoInvoiceProvider
			&& YSGivemeAutoInvoiceProvider::paid_before_start( $order, (int) get_option( YSGivemeAutoInvoiceProvider::OPTION_SINCE ) )
			&& ! ( class_exists( YSInvoiceManualIssueMark::class ) && YSInvoiceManualIssueMark::is_marked( $order ) );
	}

	/** 已儲存的密碼解不開時的說明；沒有問題回空字串。 */
	public static function password_error(): string {
		return self::password_needs_reentry()
			? __( '存著的 API 密碼用網站目前的加密金鑰解不開，目前不會用 Giveme 開立發票。請重新輸入 API 密碼後儲存。', 'ys-cart-giveme-einvoice' )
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
