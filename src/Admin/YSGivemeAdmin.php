<?php
/**
 * Giveme provider admin settings.
 *
 * @package YangSheep\GivemeEInvoice\Admin
 */

namespace YangSheep\GivemeEInvoice\Admin;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\YSAdminApp;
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

	public static function register_admin_post_handlers(): void {
		add_action( 'admin_post_ys_ec_save_giveme_settings', [ self::class, 'handle_save' ] );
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

		include YS_GIVEME_EINVOICE_DIR . 'templates/admin/settings.php';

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
		update_option( self::OPTION_ENABLED, $enabled, true );
		self::sync_provider_lifecycle( '1' === $enabled );

		wp_safe_redirect(
			add_query_arg(
				[
					'page'               => self::MENU_SLUG,
					'ys_ec_giveme_saved' => '1',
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

	private static function sync_provider_lifecycle( bool $enabled ): void {
		if ( ! class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return;
		}

		\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::set_provider_enabled(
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
					$allowed_keys = array_keys( (array) ( $field['options'] ?? [] ) );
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
		if ( ! empty( $_GET['ys_ec_giveme_saved'] ) ) {
			return [
				'type'    => 'success',
				'message' => __( '設定已儲存。', 'ys-cart-giveme-einvoice' ),
			];
		}
		// phpcs:enable

		if ( self::password_needs_reentry() ) {
			return [
				'type'    => 'error',
				'message' => __( '已儲存的 API password 無法解密，請重新輸入後儲存。', 'ys-cart-giveme-einvoice' ),
			];
		}

		return null;
	}
}
