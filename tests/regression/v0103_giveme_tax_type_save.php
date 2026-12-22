<?php
/**
 * Giveme 課稅別存檔：選「零稅率」「免稅」要存得進去，不在選項內的值退回預設。
 *
 * 用真的欄位定義與真的存檔流程，只替換 WordPress 邊界。執行：php tests/regression/v0103_giveme_tax_type_save.php
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Invoice {
	interface YSInvoiceProviderInterface {}
}

namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState { public static function set_provider_enabled( string $id, bool $enabled, ?array $manifest = null ): bool { return true; } }
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );

	final class GivemeRedirect extends RuntimeException {}

	$GLOBALS['giveme_options'] = [];
	function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['giveme_options'][ $key ] ?? $default; }
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool { $GLOBALS['giveme_options'][ $key ] = $value; return true; }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function check_admin_referer( string $action ): void {}
	function current_user_can( string $cap ): bool { return true; }
	function admin_url( string $path ): string { return '/wp-admin/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): never { throw new GivemeRedirect( $url ); }
	function apply_filters( string $hook, mixed $value ): mixed { return $value; }
	function __( string $text, string $domain = '' ): string { return $text; }
	function sanitize_text_field( string $text ): string { return trim( strip_tags( $text ) ); }
	function sanitize_textarea_field( string $text ): string { return trim( strip_tags( $text ) ); }
	function sanitize_key( string $key ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ); }
	function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }

	require YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';

	use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin as Settings;
	use YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider as Provider;

	$pass = $fail = 0;
	$check = static function ( bool $ok, string $label ) use ( &$pass, &$fail ): void { $ok ? $pass++ : $fail++; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL; };
	$save  = static function ( mixed $tw, mixed $oversea ): array {
		$_POST = [ Settings::OPTION_ENABLED => '1', 'uncode' => '12345678', 'idno' => 'demo', 'default_tax_type' => $tw, 'oversea_tax_type' => $oversea, 'enable_donate' => '1' ];
		try { Settings::handle_save(); } catch ( GivemeRedirect $r ) {}
		return $GLOBALS['giveme_options'][ Settings::OPTION_SETTINGS ];
	};

	foreach ( [ '0' => '應稅', '1' => '零稅率', '2' => '免稅' ] as $value => $label ) {
		$value  = (string) $value;
		$stored = $save( $value, $value );
		$check( $value === $stored['default_tax_type'], "台灣訂單選「{$label}」存得進去" );
		$check( $value === $stored['oversea_tax_type'], "海外訂單選「{$label}」存得進去" );
		$map = new ReflectionMethod( Provider::class, 'map_tax_type' );
		$check( $value === $map->invoke( new Provider(), [ 'buyer_country' => 'TW' ] ), "開票時台灣訂單真的用「{$label}」" );
		$check( $value === $map->invoke( new Provider(), [ 'buyer_country' => 'JP' ] ), "開票時海外訂單真的用「{$label}」" );
	}
	foreach ( [ '9', '', '2 ', [ '2' ], '02' ] as $bad ) {
		$stored = $save( $bad, $bad );
		$want   = '2 ' === $bad ? '2' : '0';
		$check( $want === $stored['default_tax_type'], '不在選項內的值退回預設：' . json_encode( $bad ) );
	}
	$stored = $save( '2', '2' );
	$check( '1' === $stored['enable_donate'] && '0' === $stored['debug_log'] && '12345678' === $stored['uncode'], '其他欄位照舊' );

	echo "RESULT {$pass} passed, {$fail} failed" . PHP_EOL;
	exit( $fail > 0 ? 1 : 0 );
}
