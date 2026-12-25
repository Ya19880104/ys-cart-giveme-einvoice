<?php
/**
 * 設定頁的存檔結果、密碼錯誤，以及關閉後在供應商頁的提示。
 *
 * YS CART 有右下通知（YSAdminNoticePartial::feedback）與原位一行字（::line）時：
 *   - 存檔成功只有右下通知；沒有完整儲存是右下通知加上表單裡第一個欄位之前的一行紅字；頁首都沒有提示框。
 *   - 已儲存的密碼解不開：密碼欄下方紅字，不跳通知；總覽、發票設定、電子發票供應商頁各一行紅字加設定頁連結，其他後台頁不放。
 *   - 關閉 Giveme 並存檔後，在供應商頁跳「已儲存、已停用」。
 *   - 啟用了但必填沒有填好：紅字寫在空白的那一欄下方。
 *   - 啟用開關下方的灰字寫現在是啟用還是停用。
 * 沒有這兩個方法的 YS CART（3.0.0～3.0.2）照舊用提示框。
 *
 * 畫面用真的 YS CART 元件畫（tests/Support/unify-a11-render-probe.php）。
 *
 * Run: php -n tests/regression/v0103_giveme_settings_feedback_behavior.php <有新提示的核心匯出夾> --fallback-core=<沒有新提示的核心匯出夾>
 */

declare( strict_types=1 );

const SAVED_TEXT    = '設定已儲存。';
const FAILED_TEXT   = '設定未完整儲存，請重新整理後再試';
const PASSWORD_TEXT = '存著的 API 密碼用網站目前的加密金鑰解不開，目前不會用 Giveme 開立發票。請重新輸入 API 密碼後儲存。';
const BROKEN_TEXT   = 'Giveme 的 API 密碼解不開，請到 Giveme 設定頁重新填寫。 前往 Giveme 設定';
const EMPTY_TEXT    = '還沒有填寫，目前不會用 Giveme 開立發票。';
const DISABLED_TEXT = 'Giveme 設定已儲存，Giveme 已停用。';

$root = dirname( __DIR__, 2 );

if ( '--notices' === ( $argv[1] ?? '' ) ) {
	// 子程序：掛在後台頁的兩則提示。通知元件與供應商頁類別用真的核心檔案。
	$core = $argv[2];
	define( 'ABSPATH', __DIR__ . '/' );
	preg_match( "/'YS_ECOMMERCE_VERSION'\s*,\s*'([^']+)'/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );
	define( 'YS_ECOMMERCE_VERSION', $version[1] );
	define( 'YS_GIVEME_EINVOICE_DIR', $root . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );
	$GLOBALS['giveme_hooks'] = [];
	$GLOBALS['giveme_can']   = true;
	eval( 'namespace YangSheep\\Ecommerce\\Admin; final class YSAdminAssets { public static function is_rebuilt_request(): bool { return false; } }' );
	eval( 'namespace YangSheep\\Ecommerce\\Utils; final class YSCrypto { public static function decrypt_from_storage( string $value ): string { return ""; } }' );
	eval( 'namespace YangSheep\\Ecommerce\\Invoice; interface YSInvoiceProviderInterface {}' );
	function add_action( string $hook, callable|array $callback ): void { $GLOBALS['giveme_hooks'][ $hook ][] = $callback; }
	function add_filter( string $hook, callable|array $callback ): void {}
	function is_admin(): bool { return true; }
	function current_user_can( string $cap ): bool { return $GLOBALS['giveme_can']; }
	function get_option( string $key, mixed $default = false ): mixed {
		return [ 'ys_provider_ys_giveme_enabled' => '1', 'ys_ec_giveme_settings' => [ 'password' => base64_encode( str_repeat( 'x', 40 ) ) ] ][ $key ] ?? $default;
	}
	function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
	function wp_unslash( $value ) { return $value; }
	function admin_url( $path = '' ): string { return 'https://example.test/wp-admin/' . $path; }
	function __( $text, $domain = '' ): string { return (string) $text; }
	function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $value ): string { return esc_html( $value ); }
	function esc_url( $value ): string { return esc_html( $value ); }
	function esc_html__( $text, $domain = '' ): string { return esc_html( $text ); }
	require_once $core . '/tests/Support/src-autoload.php';
	require_once $core . '/src/Admin/Partials/YSAdminNoticePartial.php';
	require_once $core . '/src/Admin/YSProviderAdmin.php';
	require_once $root . '/src/autoload.php';
	\YangSheep\GivemeEInvoice\YSGivemePlugin::instance();
	$print = static function ( array $get, bool $can = true ): string {
		$_GET = $get;
		$GLOBALS['giveme_can'] = $can;
		ob_start();
		foreach ( $GLOBALS['giveme_hooks']['admin_notices'] ?? [] as $callback ) {
			$callback();
		}
		return (string) ob_get_clean();
	};
	echo json_encode( [
		'disabled'      => $print( [ 'page' => 'ys-ec-invoice-providers', 'ys_ec_giveme_disabled' => '1' ] ),
		'no_flag'       => $print( [ 'page' => 'ys-ec-invoice-providers' ] ),
		'overview'      => $print( [ 'page' => 'ys-cart' ] ),
		'invoice_page'  => $print( [ 'page' => 'ys-ec-invoice-settings' ] ),
		'other_page'    => $print( [ 'page' => 'ys-ec-orders', 'ys_ec_giveme_disabled' => '1' ] ),
		'no_capability' => $print( [ 'page' => 'ys-ec-invoice-providers', 'ys_ec_giveme_disabled' => '1' ], false ),
	], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	exit( 0 );
}

$core     = $argv[1] ?? '';
$fallback = str_starts_with( $argv[2] ?? '', '--fallback-core=' ) ? substr( $argv[2], 16 ) : '';
$partial  = static fn( string $dir ): string => (string) @file_get_contents( $dir . '/src/Admin/Partials/YSAdminNoticePartial.php' );
if ( ! str_contains( $partial( $core ), 'public static function feedback(' ) || '' === $partial( $fallback ) || str_contains( $partial( $fallback ), 'function feedback(' ) ) {
	fwrite( STDERR, "HOST_GATE: usage: php -n v0103_giveme_settings_feedback_behavior.php <core with feedback and line> --fallback-core=<core without them>\n" );
	exit( 2 );
}

$pass  = 0;
$fail  = 0;
$sort  = static function ( mixed $value ) use ( &$sort ): mixed {
	if ( ! is_array( $value ) ) {
		return $value;
	}
	array_is_list( $value ) || ksort( $value );
	return array_map( $sort, $value );
};
$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail, $sort ): void {
	$ok = $sort( $expected ) === $sort( $actual );
	$ok ? ++$pass : ++$fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
};
$child = static function ( array $args, string $core ) use ( $root ): array {
	$process = proc_open( [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), ...$args ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes, $root, [ 'YS_CART_CORE_ROOT' => $core ] + getenv(), [ 'bypass_shell' => true ] );
	fclose( $pipes[0] );
	$out = (string) stream_get_contents( $pipes[1] );
	if ( 0 !== proc_close( $process ) ) {
		throw new RuntimeException( 'Child failed: ' . $out );
	}
	return json_decode( $out, true, 512, JSON_THROW_ON_ERROR );
};

$fixture = $root . '/tests/fixtures/unify-a11/legacy.json';
$cases   = array_column( json_decode( (string) file_get_contents( $fixture ), true, 512, JSON_THROW_ON_ERROR )['cases'], null, 'id' );
$render  = static function ( string $core, string $id, array $get, array $options = [], string $mode = 'kh' ) use ( $root, $fixture, $cases, $child ): DOMXPath {
	$case = base64_encode( json_encode( [ 'get' => $get, 'options' => $options + (array) $cases[ $id ]['options'] ] + $cases[ $id ], JSON_THROW_ON_ERROR ) );
	$html = $child( [ $root . '/tests/Support/unify-a11-render-probe.php', $root, $mode, $case, $fixture ], $core )['html'];
	return $GLOBALS['giveme_dom']( $html );
};
$GLOBALS['giveme_dom'] = static function ( string $html ): DOMXPath {
	$dom = new DOMDocument();
	libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
	libxml_clear_errors();
	return new DOMXPath( $dom );
};
$has = static fn( string $class ): string => 'contains(concat(" ",normalize-space(@class)," ")," ' . $class . ' ")';
// 畫面上的每一種提示：右下通知〔種類、文字、要從網址拿掉的參數〕、提示框、原位紅字、密碼欄紅字。
$view = static function ( DOMXPath $x ) use ( $has ): array {
	$texts = static fn( DOMNodeList $nodes ): array => array_map( static fn( DOMNode $node ): string => trim( $node->textContent ), iterator_to_array( $nodes, false ) );
	$toast = [];
	foreach ( $x->query( '//*[@data-ysca-operation-feedback]' ) as $node ) {
		$toast[] = [ $node->getAttribute( 'data-ysca-operation-feedback' ), trim( $node->textContent ), $node->getAttribute( 'data-ysca-operation-query' ), $node->hasAttribute( 'hidden' ) ];
	}
	return [
		'toast'    => $toast,
		'boxes'    => $texts( $x->query( '//*[' . $has( 'ysca-notice' ) . ' or ' . $has( 'notice' ) . ']' ) ),
		'lines'    => $texts( $x->query( '//form//*[' . $has( 'ysca-notice-line' ) . ' and @role="alert" and following::input[@name="ys_ec_giveme_enabled"]]' ) ),
		'page'     => $texts( $x->query( '//*[@role="alert" and @data-ys-notice-placement="page" and .//a[@href="https://example.test/wp-admin/admin.php?page=ys-provider-giveme"]]' ) ),
		'password' => $texts( $x->query( '//*[@id="ys-ec-giveme-password-error"]' ) ),
		'invalid'  => $x->query( '//input[@name="password" and @aria-invalid="true" and contains(@aria-describedby,"ys-ec-giveme-password-error")]' )->length,
	];
};
$none   = [ 'toast' => [], 'boxes' => [], 'lines' => [], 'page' => [], 'password' => [], 'invalid' => 0 ];
$keys   = 'ys_ec_giveme_saved ys_ec_giveme_save_failed';
$saved  = [ 'ys_ec_giveme_saved' => '1' ];
$failed = [ 'ys_ec_giveme_save_failed' => '1' ];

$check( '沒有存檔結果：沒有任何提示', $none, $view( $render( $core, 'provider-configured', [] ) ) );
$check( '存檔成功：只有右下通知', [ 'toast' => [ [ 'success', SAVED_TEXT, $keys, true ] ] ] + $none, $view( $render( $core, 'provider-configured', $saved ) ) );
$check( '沒有完整儲存：右下通知加表單裡一行紅字', [ 'toast' => [ [ 'danger', FAILED_TEXT, $keys, true ] ], 'lines' => [ FAILED_TEXT ] ] + $none, $view( $render( $core, 'provider-configured', $failed ) ) );
$check( '兩種旗標同時在：只說沒有完整儲存', [ 'toast' => [ [ 'danger', FAILED_TEXT, $keys, true ] ], 'lines' => [ FAILED_TEXT ] ] + $none, $view( $render( $core, 'provider-configured', $saved + $failed ) ) );
$check( '密碼解不開：密碼欄紅字，不跳通知', [ 'password' => [ PASSWORD_TEXT ], 'invalid' => 1 ] + $none, $view( $render( $core, 'decrypt-failed', [] ) ) );
$check( '存檔成功但密碼仍解不開：通知與密碼欄紅字都在', [ 'toast' => [ [ 'success', SAVED_TEXT, $keys, true ] ], 'password' => [ PASSWORD_TEXT ], 'invalid' => 1 ] + $none, $view( $render( $core, 'decrypt-failed', $saved ) ) );
foreach ( [ '0', '1', '2' ] as $tax ) {
	$x = $render( $core, 'tax-' . $tax, [] );
	$check( "重新打開設定頁：課稅別停在存下的 {$tax}", [ $tax, $tax ], array_map( static fn( string $name ): string => (string) $x->evaluate( 'string(//select[@name="' . $name . '"]/option[@selected]/@value)' ), [ 'default_tax_type', 'oversea_tax_type' ] ) );
}
foreach ( [ '新核心' => $core, '舊核心' => $fallback ] as $name => $dir ) {
	$row = $render( $dir, 'provider-configured', [] )->query( '//form//button[@type="submit" and contains(.,"儲存設定")]/parent::div[' . $has( 'd-flex' ) . ' and not(' . $has( 'flex-column' ) . ') and not(' . $has( 'vstack' ) . ')]' );
	$check( "{$name}：儲存鈕放在水平列裡，不會被拉成整列寬", 1, $row->length );
}
foreach ( [ '新核心' => $core, '舊核心' => $fallback ] as $name => $dir ) {
	$check( "{$name}：帳號那一區直接看得到灰字，寫明要先請 Giveme 把主機 IP 加入白名單", 1, $render( $dir, 'provider-configured', [] )->query( '//*[' . $has( 'form-text' ) . ' or ' . $has( 'ysca-field__hint' ) . '][contains(.,"使用前要請 Giveme 把網站主機的 IP 加入白名單。")]' )->length );
}
$hint_near_switch = static fn ( string $core, array $invoice ): string => trim( (string) $render( $core, 'provider-configured', [], [ 'ys_ec_invoice_settings' => $invoice ] )->evaluate( 'string(//*[@id="ys-ec-giveme-enabled-hint"])' ) );
$state_text       = '目前已啟用，和「供應商管理」頁是同一個開關。';
$hint_expected    = [ $state_text . '目前請在訂單頁手動開立；發票設定的「自動開立」與「取消訂單自動作廢」請先關閉。', $state_text . '目前請在訂單頁手動開立。' ];
foreach ( [ '新核心' => $core, '舊核心' => $fallback ] as $name => $dir ) {
	$check( "{$name}：啟用開關下方的灰字，發票設定開著自動開立時請先關閉，都關閉時只請手動開立", $hint_expected, [
		$hint_near_switch( $dir, [ 'mode' => 'auto', 'auto_void_on_cancel' => false ] ), $hint_near_switch( $dir, [ 'mode' => 'manual', 'auto_void_on_cancel' => false ] ),
	] );
}
// 啟用了但必填沒有填好：紅字寫在空白的那一欄下方。回傳 [ 開關下方的灰字, 統一編號、帳號、密碼欄下方的紅字 ]。
$setup = static function ( string $core, array $filled, string $mode = 'kh', string $enabled = '1' ) use ( $render, $has ): array {
	$x = $render( $core, 'provider-empty', [], [ 'ys_provider_ys_giveme_enabled' => $enabled, 'ys_ec_giveme_settings' => $filled ], $mode );
	return [
		explode( '目前請在訂單頁手動開立', trim( (string) $x->evaluate( 'string(//*[@id="ys-ec-giveme-enabled-hint"])' ) ) )[0],
		...array_map( static fn( string $key ): string => trim( (string) $x->evaluate( 'string(' . ( 'kh' === $mode ? '//*[@id="ys-ec-giveme-' . $key . '-error"]' : '//div[' . $has( 'ysca-field' ) . '][.//*[@id="ys-ec-giveme-' . $key . '"]]//p[@role="alert"]' ) . ')' ) ), [ 'uncode', 'idno', 'password' ] ),
	];
};
$account = [ 'uncode' => '12345678', 'idno' => 'demo', 'password' => 'demo-pass' ];
foreach ( [ '新核心' => [ $core, 'kh' ], '舊核心' => [ $fallback, 'kh' ], '較舊的畫面' => [ $core, 'v3-legacy' ] ] as $name => [ $dir, $mode ] ) {
	$check( "{$name}：啟用了但必填沒有填好，空白的那幾欄下方有紅字；都填好、沒有啟用時不寫", [
		[ $state_text, EMPTY_TEXT, EMPTY_TEXT, EMPTY_TEXT ], [ $state_text, '', EMPTY_TEXT, '' ], [ $state_text, '', '', '' ], [ '目前已停用。要啟用請到「供應商管理」頁打開。', '', '', '' ],
	], [
		$setup( $dir, [], $mode ), $setup( $dir, [ 'idno' => ' ' ] + $account, $mode ), $setup( $dir, $account, $mode ), $setup( $dir, [], $mode, '0' ),
	] );
}
$check( '舊核心存檔成功：照舊提示框', [ 'boxes' => [ SAVED_TEXT ] ] + $none, $view( $render( $fallback, 'provider-configured', $saved ) ) );
$check( '舊核心沒有完整儲存：照舊提示框', [ 'boxes' => [ FAILED_TEXT ] ] + $none, $view( $render( $fallback, 'provider-configured', $failed ) ) );
$check( '舊核心密碼解不開：照舊提示框', [ 'boxes' => [ PASSWORD_TEXT ] ] + $none, $view( $render( $fallback, 'decrypt-failed', [] ) ) );

$new = array_map( static fn( string $html ): array => $view( $GLOBALS['giveme_dom']( $html ) ), $child( [ __FILE__, '--notices', $core ], $core ) );
$broken = [ 'page' => [ BROKEN_TEXT ] ] + $none;
$check( '關閉後的供應商頁：右下通知「已停用」；密碼解不開只在總覽、發票設定、電子發票供應商頁各一行；沒有權限都不顯示', [
	'disabled' => [ 'toast' => [ [ 'success', DISABLED_TEXT, 'ys_ec_giveme_disabled', true ] ] ] + $broken, 'no_flag' => $broken, 'overview' => $broken, 'invoice_page' => $broken, 'other_page' => $none, 'no_capability' => $none,
], $new );
$old   = $child( [ __FILE__, '--notices', $fallback ], $fallback );
$boxes = static fn( string $html ): array => $view( $GLOBALS['giveme_dom']( $html ) )['boxes'];
$check( '舊核心的供應商頁：提示框說已停用，密碼提示照舊每頁都有', [ 2, true, 1, 1, 0 ], [
	count( $boxes( $old['disabled'] ) ), in_array( DISABLED_TEXT, $boxes( $old['disabled'] ), true ), count( $boxes( $old['no_flag'] ) ), count( $boxes( $old['other_page'] ) ), count( $boxes( $old['no_capability'] ) ),
] );

echo "RESULT {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
