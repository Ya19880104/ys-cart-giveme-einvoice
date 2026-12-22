<?php
/**
 * Offline GiveMe settings save integration test.
 *
 * Pass a local git archive of the core lifecycle, registry, invoice interface
 * and optional notice partial. Only the WordPress and database boundaries are stubbed.
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static array $settings = [];
		public static string $fault = '';
		public static int $conflicts = 0;

		public static function get_instance(): self {
			return new self();
		}

		public function get_setting( string $key, mixed $default ): mixed {
			return self::$settings[ $key ] ?? $default;
		}

		public function update_setting( string $key, mixed $value ): bool {
			if ( 'provider' === self::$fault && 'ys_provider_ys_giveme_enabled' === $key ) {
				return false;
			}
			self::$settings[ $key ] = $value;
			return true;
		}

		public function compare_and_set_setting( string $key, string $before, string $after ): string {
			if ( 'conflict' === self::$fault && 'ys_methods_invoice_state' === $key ) {
				self::$conflicts++;
				return 'lost';
			}
			if ( $before !== self::$settings[ $key ] ) {
				return 'lost';
			}
			self::$settings[ $key ] = $after;
			return 'written';
		}

		public function forget_setting_for_table( string $table, string $key ): void {}
	}
}

namespace YangSheep\Ecommerce\Admin {
	final class YSAdminApp {
		public static function open( string $title, string $breadcrumb ): void {}
		public static function close(): void {}
	}
	final class YSProviderAdmin {
		public static function render_invoice(): void {}
	}
}

namespace {
	use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
	use YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState;
	use YangSheep\Ecommerce\YSEcommerce as CoreSettings;
	use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin as Settings;

	final class GiveMeRedirect extends \RuntimeException {}

	final class GiveMeWpdb {
		public string $prefix = 'wp_';
		public string $last_error = '';

		public function prepare( string $query, string $key ): string {
			return $key;
		}

		public function get_row( string $key ): ?object {
			if ( 'read' === CoreSettings::$fault && 'ys_methods_invoice_state' === $key ) {
				$this->last_error = 'synthetic read failure';
				return null;
			}
			return isset( CoreSettings::$settings[ $key ] ) ? (object) [ 'setting_value' => CoreSettings::$settings[ $key ] ] : null;
		}
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );

	$GLOBALS['wpdb'] = new GiveMeWpdb();
	function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['giveme_options'][ $key ] ?? $default; }
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool {
		$GLOBALS['giveme_options'][ $key ] = $value;
		return true;
	}
	function apply_filters( string $hook, mixed $value ): mixed { return $value; }
	function wp_unslash( array $value ): array { return $value; }
	function check_admin_referer( string $action ): void {
		if ( 'ys_ec_save_giveme_settings' !== $action ) {
			throw new \LogicException( 'unexpected nonce action' );
		}
	}
	function current_user_can( string $cap ): bool { return 'manage_options' === $cap; }
	function admin_url( string $path ): string { return '/wp-admin/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): never { throw new GiveMeRedirect( $url ); }
	function __( string $text, string $domain ): string {
		if ( '設定未完整儲存，請重新整理後再試' === $text ) {
			$GLOBALS['giveme_notice_domains'][] = $domain;
		}
		return $text;
	}
	function sanitize_key( string $key ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ); }
	function sanitize_text_field( string $text ): string { return trim( strip_tags( $text ) ); }
	function sanitize_html_class( string $text ): string { return preg_replace( '/[^A-Za-z0-9_-]/', '', $text ); }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
	function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( string $text ): string { return esc_html( $text ); }
	function esc_textarea( string $text ): string { return esc_html( $text ); }
	function esc_url( string $text ): string { return esc_attr( $text ); }
	function esc_html_e( string $text, string $domain ): void { echo esc_html( __( $text, $domain ) ); }
	function esc_attr_e( string $text, string $domain ): void { echo esc_attr( __( $text, $domain ) ); }
	function checked( mixed $value, mixed $expected = true ): void { if ( $value == $expected ) { echo ' checked'; } }
	function selected( mixed $value, mixed $expected ): void { if ( $value == $expected ) { echo ' selected'; } }
	function wp_nonce_field( string $action ): void {}

	$core = $argv[1] ?? '';
	if ( '' === $core || ! is_file( $core . '/src/Core/Provider/YSProviderLifecycleState.php' ) ) {
		fwrite( STDERR, "usage: php v30400_giveme_save_bool_behavior.php <core archive directory>\n" );
		exit( 2 );
	}
	foreach ( [
		'src/Invoice/YSInvoiceProviderInterface.php',
		'src/Core/Provider/YSProviderLifecycleRegistry.php',
		'src/Core/Provider/YSProviderLifecycleState.php',
		'src/Admin/Partials/YSAdminNoticePartial.php',
	] as $file ) {
		if ( is_file( $core . '/' . $file ) ) {
			require $core . '/' . $file;
		}
	}
	require YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';

	$cas_attempts = defined( YSProviderLifecycleState::class . '::WRITE_ATTEMPTS' ) ? YSProviderLifecycleState::WRITE_ATTEMPTS : 2;
	$bool_api = 'bool' === (string) ( new \ReflectionMethod( YSProviderLifecycleState::class, 'set_provider_enabled' ) )->getReturnType();
	$central = class_exists( YSAdminNoticePartial::class );
	$failure_message = '設定未完整儲存，請重新整理後再試';
	$success_message = '設定已儲存。';
	$passed = 0;
	$failed = 0;
	$check = static function ( bool $ok, string $label ) use ( &$passed, &$failed ): void {
		$ok ? $passed++ : $failed++;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	};

	foreach ( [ '' => 'normal', 'read' => 'state read failure', 'conflict' => 'exhausted CAS conflict', 'provider' => 'provider write failure' ] as $fault => $label ) {
		CoreSettings::$fault = $fault;
		CoreSettings::$conflicts = 0;
		CoreSettings::$settings = [
			'ys_provider_ys_giveme_enabled' => '0',
			'ys_capability_ys_giveme_invoice_enabled' => '1',
			'ys_methods_invoice_state' => 'conflict' === $fault ? '{"other":{"enabled":true,"order":0}}' : '{"giveme":{"enabled":true,"order":0}}',
			'ys_ec_giveme_enabled' => '0',
		];
		$GLOBALS['giveme_options'] = [ Settings::OPTION_ENABLED => '0' ];
		$GLOBALS['giveme_notice_domains'] = [];
		$_POST = [ Settings::OPTION_ENABLED => '1', 'uncode' => 'example-shop' ];
		try {
			Settings::handle_save();
			throw new \LogicException( 'save did not redirect' );
		} catch ( GiveMeRedirect $redirect ) {
			parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $_GET );
		}
		ob_start();
		Settings::render();
		$html = (string) ob_get_clean();

		if ( $bool_api && '' !== $fault ) {
			$check( [ 'page' => Settings::MENU_SLUG, 'ys_ec_giveme_save_failed' => '1' ] === $_GET, $label . ': error redirect only' );
			$check( str_contains( $html, $failure_message ) && ! str_contains( $html, $success_message )
				&& [ 'ys-cart-giveme-einvoice' ] === $GLOBALS['giveme_notice_domains'], $label . ': translated failure replaces success' );
			$check( $central && str_contains( $html, 'ysca-notice--danger' ), $label . ': core notice partial renders the error' );
			if ( 'conflict' === $fault ) {
				$check( $cas_attempts === CoreSettings::$conflicts, 'core uses up its CAS attempts before returning false' );
			}
		} else {
			$check( [ 'page' => Settings::MENU_SLUG, 'ys_ec_giveme_saved' => '1' ] === $_GET, $label . ': success redirect stays compatible' );
			$check( str_contains( $html, $success_message ) && ! str_contains( $html, $failure_message ), $label . ': renders original success message' );
		}
		$check( '0' === $GLOBALS['giveme_options'][ Settings::OPTION_ENABLED ], $label . ': leaves the old wp_options copy alone' );
		$check( 'example-shop' === $GLOBALS['giveme_options'][ Settings::OPTION_SETTINGS ]['uncode'], $label . ': preserves independent settings write' );
	}

	if ( $bool_api ) {
		$_GET = [ 'ys_ec_giveme_saved' => '1', 'ys_ec_giveme_save_failed' => '1' ];
		ob_start();
		Settings::render();
		$html = (string) ob_get_clean();
		$check( str_contains( $html, $failure_message ) && ! str_contains( $html, $success_message ), 'error takes priority over an earlier success flag' );
	}

	// 關閉啟用：設定頁只替啟用中的供應商註冊，存成後要到供應商頁；沒存成時 Giveme 還是啟用中，留在設定頁。
	foreach ( [ '' => 'turn off', 'provider' => 'turn off with provider write failure' ] as $fault => $label ) {
		CoreSettings::$fault = $fault;
		CoreSettings::$settings = [
			'ys_provider_ys_giveme_enabled' => '1',
			'ys_capability_ys_giveme_invoice_enabled' => '1',
			'ys_methods_invoice_state' => '{"giveme":{"enabled":true,"order":0}}',
			'ys_ec_giveme_enabled' => '1',
		];
		$GLOBALS['giveme_options'] = [ Settings::OPTION_ENABLED => '1' ];
		$_POST = [ 'uncode' => 'example-shop' ];
		try {
			Settings::handle_save();
		} catch ( GiveMeRedirect $redirect ) {
			parse_str( (string) parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $_GET );
		}
		$failed_write = $bool_api && '' !== $fault;
		$check( ( $failed_write ? [ 'page' => Settings::MENU_SLUG, 'ys_ec_giveme_save_failed' => '1' ] : [ 'page' => 'ys-ec-invoice-providers', 'ys_ec_giveme_disabled' => '1' ] ) === $_GET, $label . ': redirects to a page that still exists' );
		$check( ( $failed_write ? '1' : '0' ) === CoreSettings::$settings['ys_provider_ys_giveme_enabled'], $label . ': the core state is the only switch' );
		$check( '1' === $GLOBALS['giveme_options'][ Settings::OPTION_ENABLED ], $label . ': leaves the old wp_options copy alone' );
		$check( 'example-shop' === $GLOBALS['giveme_options'][ Settings::OPTION_SETTINGS ]['uncode'], $label . ': settings are still saved' );
	}

	echo 'RESULT ' . $passed . ' passed, ' . $failed . ' failed' . PHP_EOL;
	exit( $failed > 0 ? 1 : 0 );
}
