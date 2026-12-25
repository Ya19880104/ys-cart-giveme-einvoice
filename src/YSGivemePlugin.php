<?php
/**
 * Addon bootstrap orchestrator.
 *
 * @package YangSheep\GivemeEInvoice
 */

namespace YangSheep\GivemeEInvoice;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
use YangSheep\Ecommerce\Invoice\YSInvoiceExactEffectProviderInterface;
use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin;
use YangSheep\GivemeEInvoice\Providers\YSGivemeAutoInvoiceProvider;
use YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider;
use YangSheep\GivemeEInvoice\Support\YSGivemeSwitchCutover;

final class YSGivemePlugin {

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', [ $this, 'load_textdomain' ], 0 );
		add_filter( 'ys_ec_provider_manifests', [ $this, 'register_manifest' ], 10, 1 );
		add_action( 'ys_ec_register_invoice_providers', [ $this, 'register_provider' ] );
		add_action( 'ys_ec_invoice_failed', [ YSGivemeInvoiceProvider::class, 'settle_failed_invoice' ], 10, 3 );
		add_filter( 'ys_ec_invoice_provider_settings_url', [ $this, 'filter_invoice_provider_settings_url' ], 10, 3 );

		if ( class_exists( YSGivemeAdmin::class ) ) {
			add_filter( 'ys_ec_admin_kh_addon_routes', [ YSGivemeAdmin::class, 'khamba_routes' ] );
			YSGivemeAdmin::register_admin_post_handlers();
			add_action( 'admin_notices', [ $this, 'maybe_render_password_notice' ] );
			// 較早的 YS CART 把發票供應商和金物流放在同一頁。
			add_filter( 'ys_ec_invoice_providers', [ YSGivemeAdmin::class, 'describe_turned_off' ] );
			add_filter( 'ys_ec_providers', [ YSGivemeAdmin::class, 'describe_turned_off' ] );
			add_action( 'ys_ec_admin_order_detail_main_after_amounts', [ YSGivemeAdmin::class, 'render_order_note' ], 10, 2 );
		}
	}

	public function load_textdomain(): void {
		load_plugin_textdomain(
			'ys-cart-giveme-einvoice',
			false,
			dirname( YS_GIVEME_EINVOICE_BASENAME ) . '/languages/'
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $manifests
	 * @return array<int,array<string,mixed>>
	 */
	public function register_manifest( array $manifests ): array {
		$manifests[] = self::manifest();

		return $manifests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function manifest(): array {
		static $manifest = null;

		if ( null === $manifest ) {
			$manifest = require YS_GIVEME_EINVOICE_DIR . 'manifest.php';
		}

		return $manifest;
	}

	public function register_provider(): void {
		if ( ! class_exists( '\YangSheep\Ecommerce\Invoice\YSInvoiceRegistry' ) || ! YSGivemeSwitchCutover::settle() ) {
			return;
		}

		$auto = self::supports_auto();
		if ( $auto ) {
			YSGivemeAutoInvoiceProvider::track_start( self::is_enabled() );
		}

		if ( ! self::is_enabled() ) {
			return;
		}

		\YangSheep\Ecommerce\Invoice\YSInvoiceRegistry::register( $auto ? new YSGivemeAutoInvoiceProvider() : new YSGivemeInvoiceProvider() );
	}

	/** 這個版本的 YS CART 能不能自動開立、自動作廢。3.0.2 以前，顧客的訂單頁會直接印出失敗原因，自動作廢失敗後也不能再按作廢，所以維持手動。 */
	public static function supports_auto(): bool {
		return interface_exists( YSInvoiceExactEffectProviderInterface::class )
			&& defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( YS_ECOMMERCE_VERSION, '3.0.2', '>=' );
	}

	public function filter_invoice_provider_settings_url( string $url, string $provider_id, object $provider ): string {
		unset( $provider );

		if ( YSGivemeInvoiceProvider::ID !== $provider_id ) {
			return $url;
		}

		return admin_url( 'admin.php?page=ys-provider-giveme' );
	}

	public function maybe_render_password_notice(): void {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// 有原位提示的 YS CART 只在總覽、發票設定、電子發票供應商頁各寫一行，不在每個後台頁放提示框。
		if ( YSGivemeAdmin::has_inline_feedback() ) {
			YSGivemeAdmin::render_page_notice();
			return;
		}

		if ( ! class_exists( YSGivemeInvoiceProvider::class ) || ! self::is_enabled() ) {
			return;
		}

		$provider = new YSGivemeInvoiceProvider();
		if ( ! method_exists( $provider, 'password_needs_reentry' ) || ! $provider->password_needs_reentry() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong><br>%s</p><p><a class="button button-primary" href="%s">%s</a></p></div>',
			esc_html__( 'Giveme 電子發票密碼需要重新輸入', 'ys-cart-giveme-einvoice' ),
			esc_html__( '目前儲存的 API 密碼無法以此站台金鑰解密。為避免使用錯誤憑證送出發票，會先暫停 Giveme，直到重新儲存密碼。', 'ys-cart-giveme-einvoice' ),
			esc_url( admin_url( 'admin.php?page=ys-provider-giveme' ) ),
			esc_html__( '前往 Giveme 設定', 'ys-cart-giveme-einvoice' )
		);
	}

	/** Giveme 有沒有啟用。只看 YS CART 的供應商設定，和電子發票供應商頁顯示的相同；設定頁的開關也存在那裡。 */
	public static function is_enabled(): bool {
		return YSProviderLifecycleState::is_provider_enabled( 'ys_giveme', self::manifest() );
	}

	public function get_version(): string {
		return defined( 'YS_GIVEME_EINVOICE_VERSION' ) ? YS_GIVEME_EINVOICE_VERSION : '0.1.6';
	}
}
