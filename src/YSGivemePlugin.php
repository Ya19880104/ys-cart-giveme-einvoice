<?php
/**
 * Addon bootstrap orchestrator.
 *
 * @package YangSheep\GivemeEInvoice
 */

namespace YangSheep\GivemeEInvoice;

defined( 'ABSPATH' ) || exit;

use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin;
use YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider;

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
		add_action( 'ys_ec_invoice_failed', [ YSGivemeInvoiceProvider::class, 'stop_auto_retry' ], 10, 3 );
		add_filter( 'ys_ec_invoice_provider_settings_url', [ $this, 'filter_invoice_provider_settings_url' ], 10, 3 );

		if ( class_exists( YSGivemeAdmin::class ) ) {
			add_filter( 'ys_ec_admin_kh_addon_routes', [ YSGivemeAdmin::class, 'khamba_routes' ] );
			YSGivemeAdmin::register_admin_post_handlers();
			add_action( 'admin_notices', [ $this, 'maybe_render_password_notice' ] );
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
		if ( ! class_exists( '\YangSheep\Ecommerce\Invoice\YSInvoiceRegistry' ) ) {
			return;
		}

		if ( ! $this->is_invoice_enabled() ) {
			return;
		}

		\YangSheep\Ecommerce\Invoice\YSInvoiceRegistry::register( new YSGivemeInvoiceProvider() );
	}

	public function filter_invoice_provider_settings_url( string $url, string $provider_id, object $provider ): string {
		unset( $provider );

		if ( YSGivemeInvoiceProvider::ID !== $provider_id ) {
			return $url;
		}

		return admin_url( 'admin.php?page=ys-provider-giveme' );
	}

	public function maybe_render_password_notice(): void {
		// 有原位提示的 YS CART 在設定頁的密碼欄下方說明，不另外在每個後台頁放提示框。
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || YSGivemeAdmin::has_inline_feedback() ) {
			return;
		}

		if ( ! class_exists( YSGivemeInvoiceProvider::class ) || '1' !== (string) get_option( YSGivemeInvoiceProvider::OPTION_ENABLED, '0' ) ) {
			return;
		}

		$provider = new YSGivemeInvoiceProvider();
		if ( ! method_exists( $provider, 'password_needs_reentry' ) || ! $provider->password_needs_reentry() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong><br>%s</p><p><a class="button button-primary" href="%s">%s</a></p></div>',
			esc_html__( 'Giveme 電子發票密碼需要重新輸入', 'ys-cart-giveme-einvoice' ),
			esc_html__( '目前儲存的 API password 無法以此站台金鑰解密。為避免使用錯誤憑證送出發票，provider 會暫停啟用直到重新儲存密碼。', 'ys-cart-giveme-einvoice' ),
			esc_url( admin_url( 'admin.php?page=ys-provider-giveme' ) ),
			esc_html__( '前往 Giveme 設定', 'ys-cart-giveme-einvoice' )
		);
	}

	private function is_invoice_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled(
				'invoice',
				YSGivemeInvoiceProvider::ID,
				self::manifest()
			);
		}

		return '1' === (string) get_option( YSGivemeInvoiceProvider::OPTION_ENABLED, '0' );
	}

	public function get_version(): string {
		return defined( 'YS_GIVEME_EINVOICE_VERSION' ) ? YS_GIVEME_EINVOICE_VERSION : '0.1.3';
	}
}
