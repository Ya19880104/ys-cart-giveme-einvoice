<?php
/** 離線設定頁探針：合成設定、真實外掛啟動與供應商，以及核心元件。 */
declare( strict_types=1 );

namespace YangSheep\Ecommerce\Admin {
	final class YSAdminApp {
		public static function open( string $title, string $crumb = '' ): void {
			echo '<div id="ysca-admin" class="' . ( 'kh' === $GLOBALS['a11_mode'] ? 'ysca-kh' : 'a11-legacy-shell' ) . '"><h1>' . \esc_html( $title ) . '</h1>';
		}
		public static function close(): void { echo '</div>'; }
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSCrypto {
		public static function decrypt_from_storage( string $value ): string { return ! empty( $GLOBALS['a11_case']['bad_crypto'] ) ? '' : 'A11-PLAINTEXT-SECRET'; }
		public static function encrypt_for_storage( string $value ): string { throw new \RuntimeException( 'Render must not encrypt/write.' ); }
	}
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	final class A11Denied extends \RuntimeException {}
	function current_user_can( $cap ): bool { return $GLOBALS['a11_case']['can_manage'] ?? true; }
	function wp_die( $message, ...$args ): void { throw new A11Denied( (string) $message, 403 ); }
	function esc_html( $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function esc_attr( $v ): string { return esc_html( $v ); }
	function esc_textarea( $v ): string { return esc_html( $v ); }
	function __( $v, $domain = '' ): string { return (string) $v; }
	function esc_html__( $v, $domain = '' ): string { return esc_html( $v ); }
	function esc_attr__( $v, $domain = '' ): string { return esc_attr( $v ); }
	function esc_html_e( $v, $domain = '' ): void { echo esc_html( $v ); }
	function esc_attr_e( $v, $domain = '' ): void { echo esc_attr( $v ); }
	function esc_url( $v ): string { return preg_match( '~^(?:https?://|/|#)~i', (string) $v ) ? esc_attr( $v ) : ''; }
	function home_url( $path = '' ): string { return 'https://a11.example.test/' . ltrim( (string) $path, '/' ); }
	function site_url( $path = '' ): string { return home_url( $path ); }
	function admin_url( $path = '' ): string { return home_url( 'wp-admin/' . $path ); }
	function rest_url( $path = '' ): string { return home_url( 'wp-json/' . $path ); }
	function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
	function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : stripslashes( (string) $v ); }
	function sanitize_text_field( $v ): string { return trim( strip_tags( (string) $v ) ); }
	function sanitize_key( $v ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
	function sanitize_html_class( $v ): string { return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $v ); }
	function wp_kses_post( $v ): string { return (string) $v; }
	function wp_kses( $v, $allowed ): string { return (string) $v; }
	function wp_json_encode( $v, $flags = 0 ): string { return json_encode( $v, $flags | JSON_THROW_ON_ERROR ); }
	function checked( $a, $b = true, $echo = true ): string { $r = (string) $a === (string) $b ? " checked='checked'" : ''; if ( $echo ) { echo $r; } return $r; }
	function selected( $a, $b = true, $echo = true ): string { $r = (string) $a === (string) $b ? " selected='selected'" : ''; if ( $echo ) { echo $r; } return $r; }
	function wp_nonce_field( $action ): void { echo '<input type="hidden" name="_wpnonce" value="fixture-' . esc_attr( $action ) . '"><input type="hidden" name="_wp_http_referer" value="/wp-admin/admin.php">'; }
	function get_option( $key, $default = false ) { return $GLOBALS['a11_case']['options'][ $key ] ?? $default; }
	function update_option( ...$args ): void { ++$GLOBALS['a11_writes']; throw new \RuntimeException( 'Render must not write options.' ); }
	function wp_remote_post( ...$args ): void { ++$GLOBALS['a11_http']; throw new \RuntimeException( 'Render must not call HTTP.' ); }
	function wp_remote_get( ...$args ): void { ++$GLOBALS['a11_http']; throw new \RuntimeException( 'Render must not call HTTP.' ); }
	function add_action( $hook, $callback, $priority = 10, $accepted = 1 ): void { $GLOBALS['a11_actions'][ $hook ][] = $callback; }
	function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ): void { $GLOBALS['a11_filters'][ $hook ][] = $callback; }
	function apply_filters( $hook, $value ) { foreach ( $GLOBALS['a11_filters'][ $hook ] ?? [] as $callback ) { $value = $callback( $value ); } return $value; }

	$addon_root = $argv[1]; $a11_mode = $argv[2];
	$a11_case = json_decode( base64_decode( $argv[3], true ), true, 512, JSON_THROW_ON_ERROR );
	$config = json_decode( file_get_contents( $argv[4] ), true, 512, JSON_THROW_ON_ERROR );
	$_GET = [ 'page' => $config['page'] ] + $a11_case['get']; $_POST = [];
	$a11_actions = $a11_filters = []; $a11_writes = $a11_http = 0;
	define( $config['constant'], rtrim( $addon_root, '/\\' ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );
	if ( 'core2' === $a11_mode ) {
		eval( 'namespace YangSheep\\Ecommerce\\Admin; final class YSAdminAssets {}' );
	} elseif ( 'missing-class' !== $a11_mode ) {
		eval( 'namespace YangSheep\\Ecommerce\\Admin; final class YSAdminAssets { public static function is_rebuilt_request(): bool { return $GLOBALS["a11_mode"] === "kh"; } }' );
	}
	$core = getenv( 'YS_CART_CORE_ROOT' );
	if ( ! is_string( $core ) || ! is_file( $core . '/tests/Support/src-autoload.php' ) ) { throw new \RuntimeException( 'YS_CART_CORE_ROOT must name a core object export.' ); }
	require_once $core . '/tests/Support/src-autoload.php';
	// 上面的測試用 autoloader 不理會 method_exists()、interface_exists()；正式站會載入，所以先載。
	require_once $core . '/src/Invoice/YSInvoiceExactEffectProviderInterface.php';
	if ( 'kh' === $a11_mode ) {
		require_once $core . '/src/Admin/Partials/YSAdminNoticePartial.php';
	}
	if ( ! empty( $a11_case['provider'] ) ) {
		require_once $core . '/src/Invoice/YSInvoiceProviderInterface.php';
		require $addon_root . '/' . $config['provider_source'];
	}
	require $addon_root . '/src/Support/YSGivemeSwitchCutover.php';
	require $addon_root . '/' . $config['source'];
	require $addon_root . '/' . $config['plugin_source'];
	$plugin = $config['plugin_class']; $plugin::instance();
	$routes = apply_filters( 'ys_ec_admin_kh_addon_routes', [ 'another-addon' => [ 'edit' ] ] );
	$malformed_routes = apply_filters( 'ys_ec_admin_kh_addon_routes', null );
	$class = $config['class']; $status = 200;
	ob_start();
	try { $class::render(); } catch ( A11Denied $e ) { $status = $e->getCode(); }
	$html = ob_get_clean();
	$assets_class = class_exists( '\YangSheep\Ecommerce\Admin\YSAdminAssets', false );
	$request_method = $assets_class && method_exists( '\YangSheep\Ecommerce\Admin\YSAdminAssets', 'is_rebuilt_request' );
	echo json_encode( [ 'html' => $html, 'status' => $status, 'routes' => $routes, 'malformed_routes' => $malformed_routes, 'actions' => array_keys( $a11_actions ), 'mode' => $a11_mode, 'writes' => $a11_writes, 'http' => $a11_http, 'predicate_fixture' => [ $assets_class, $request_method, $request_method ? \YangSheep\Ecommerce\Admin\YSAdminAssets::is_rebuilt_request() : null ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
}
