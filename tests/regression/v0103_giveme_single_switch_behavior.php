<?php
/**
 * Giveme 只有一個啟用開關：YS CART「電子發票供應商」頁和 Giveme 設定頁改的是同一份，畫面寫什麼就是什麼。
 *
 *   A  Giveme 設定頁關閉後，到供應商頁打開：畫面「已啟用」，也真的能開立。
 *   B  Giveme 設定頁打開後，到供應商頁關閉：畫面「未啟用」，也真的不能開立。
 *   C  從 0.1.2 升級，兩邊一致：照舊。
 *   D  從 0.1.2 升級，兩邊不一致：以供應商頁的畫面為準。
 *   E  設定頁打開或關閉後，供應商頁跟著變。
 * 0.1.2 另外存在 wp_options 的 ys_ec_giveme_enabled 不讀、不改、不刪。
 *
 * 供應商頁、供應商設定、發票供應商名單、外掛的啟動檔、設定頁和存檔都是真的；WordPress 和設定表是替身。
 *
 * Run: php -n -d extension=mbstring tests/regression/v0103_giveme_single_switch_behavior.php <YS CART 匯出夾>
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce {
	/** YS CART 的設定表。 */
	final class YSEcommerce {
		/** @var array<string,string> */
		public static array $settings = [];
		public static function get_instance(): self { static $store; return $store ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed { return self::$settings[ $key ] ?? $default; }
		public function update_setting( string $key, mixed $value ): bool { self::$settings[ $key ] = (string) $value; return true; }
		public function forget_setting( string $key ): void {}
		public function read_setting_for_update( string $key ): array {
			return isset( self::$settings[ $key ] ) ? [ 'status' => 'value', 'value' => self::$settings[ $key ] ] : [ 'status' => 'missing', 'value' => null ];
		}
		public function insert_setting_if_absent( string $key, string $value ): string {
			if ( isset( self::$settings[ $key ] ) ) {
				return 'lost';
			}
			self::$settings[ $key ] = $value;
			return 'written';
		}
		public function compare_and_set_setting( string $key, ?string $before, string $after ): string {
			if ( $before !== ( self::$settings[ $key ] ?? null ) ) {
				return 'lost';
			}
			self::$settings[ $key ] = $after;
			return 'written';
		}
	}
}

namespace YangSheep\Ecommerce\Admin {
	final class YSAdminApp {
		public static function open( string $title, string $breadcrumb = '' ): void {}
		public static function close(): void {}
	}
	final class YSAdminAssets {
		public static function is_rebuilt_request(): bool { return false; }
	}
}

namespace {
	use YangSheep\Ecommerce\Admin\YSProviderAdmin;
	use YangSheep\Ecommerce\Invoice\YSInvoiceRegistry;
	use YangSheep\Ecommerce\YSEcommerce;
	use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin;

	$core = $argv[1] ?? '';
	if ( '' === $core || ! is_file( $core . '/tests/Support/src-autoload.php' ) || ! function_exists( 'mb_strlen' ) ) {
		fwrite( STDERR, "HOST_GATE: usage: php -n -d extension=mbstring v0103_giveme_single_switch_behavior.php <core export>\n" );
		exit( 2 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_VERSION', '3.0.5.1' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );

	final class GivemeRedirect extends RuntimeException {}

	$GLOBALS['giveme_hooks']   = [];
	$GLOBALS['giveme_options'] = [];
	// 資料庫裡沒有訂單。
	$GLOBALS['wpdb'] = new class() {
		public string $prefix     = 'wp_';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): string { return $sql; }
		public function get_results( string $sql ): array { return []; }
	};
	function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { $GLOBALS['giveme_hooks'][ $hook ][] = $callback; return true; }
	function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { return add_action( $hook, $callback ); }
	function do_action( string $hook, mixed ...$args ): void {
		foreach ( $GLOBALS['giveme_hooks'][ $hook ] ?? [] as $callback ) {
			$callback( ...$args );
		}
	}
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( $GLOBALS['giveme_hooks'][ $hook ] ?? [] as $callback ) {
			$value = $callback( $value ) ?? $value;
		}
		return $value;
	}
	function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['giveme_options'][ $key ] ?? $default; }
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool { $GLOBALS['giveme_options'][ $key ] = $value; return true; }
	function add_option( string $key, mixed $value ): bool { $GLOBALS['giveme_options'][ $key ] ??= $value; return true; }
	function is_admin(): bool { return true; }
	function current_user_can( string $cap ): bool { return true; }
	function check_admin_referer( string $action ): bool { return true; }
	function wp_get_referer(): bool { return false; }
	function wp_safe_redirect( string $url ): never { throw new GivemeRedirect( $url ); }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function wp_parse_url( string $url, int $part = -1 ): mixed { return parse_url( $url, $part ); }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function wp_nonce_field( string $action ): void {}
	function admin_url( string $path = '' ): string { return 'https://example.test/wp-admin/' . $path; }
	function add_query_arg( mixed ...$args ): string { return is_array( $args[0] ) ? $args[1] . '?' . http_build_query( $args[0] ) : $args[2] . '&' . $args[0] . '=' . $args[1]; }
	function remove_query_arg( mixed $keys, string $url ): string { return $url; }
	function sanitize_key( mixed $key ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $key ) ); }
	function sanitize_text_field( mixed $text ): string { return trim( strip_tags( (string) $text ) ); }
	function sanitize_textarea_field( mixed $text ): string { return sanitize_text_field( $text ); }
	function sanitize_html_class( mixed $text ): string { return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $text ); }
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( mixed $text ): string { return esc_html( $text ); }
	function esc_textarea( mixed $text ): string { return esc_html( $text ); }
	function esc_url( mixed $text ): string { return esc_html( $text ); }
	function wp_kses_post( mixed $text ): string { return (string) $text; }
	function __( string $text, string $domain = '' ): string { return $text; }
	function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
	function esc_attr__( string $text, string $domain = '' ): string { return esc_html( $text ); }
	function esc_html_e( string $text, string $domain = '' ): void { echo esc_html( $text ); }
	function esc_attr_e( string $text, string $domain = '' ): void { echo esc_html( $text ); }
	function checked( mixed $value, mixed $expected = true ): void { echo $value == $expected ? ' checked="checked"' : ''; }
	function selected( mixed $value, mixed $expected = true ): void { echo $value == $expected ? ' selected="selected"' : ''; }

	require_once $core . '/tests/Support/src-autoload.php';
	require_once $core . '/src/Core/Provider/YSProviderLifecycleState.php';
	require_once $core . '/src/Core/Provider/YSProviderLifecycleRegistry.php';
	require_once $core . '/src/Invoice/YSInvoiceProviderInterface.php';
	require_once $core . '/src/Invoice/YSInvoiceExactEffectProviderInterface.php';
	require_once $core . '/src/Invoice/YSInvoiceRegistry.php';
	require_once $core . '/src/Admin/YSProviderAdmin.php';
	require_once YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';
	\YangSheep\GivemeEInvoice\YSGivemePlugin::instance();

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
		$ok = $expected === $actual;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};

	$start = static function ( array $settings, ?string $old_copy ): void {
		YSEcommerce::$settings     = $settings;
		$GLOBALS['giveme_options'] = [ 'ys_ec_giveme_settings' => [ 'uncode' => '12345678', 'idno' => 'demo', 'password' => 'demo-pass' ] ]
			+ ( null === $old_copy ? [] : [ 'ys_ec_giveme_enabled' => $old_copy ] );
	};
	$request = static function ( callable $page, array $post = [] ): string {
		$_POST = $post;
		$_GET  = [];
		YSInvoiceRegistry::reset();
		YSInvoiceRegistry::init();
		ob_start();
		try {
			$page();
		} catch ( GivemeRedirect ) {
			// 存檔後導到別頁。
		}
		return (string) ob_get_clean();
	};
	// 供應商頁卡片上的按鈕；按下去就換成另一個狀態。
	$press_card = static fn (): string => $request( [ YSProviderAdmin::class, 'render_invoice' ], [ 'ys_ec_toggle_provider' => 'ys_giveme' ] );
	$save       = static fn ( bool $on ): string => $request( [ YSGivemeAdmin::class, 'handle_save' ], ( $on ? [ YSGivemeAdmin::OPTION_ENABLED => '1' ] : [] ) + [ 'uncode' => '12345678', 'idno' => 'demo', 'password' => 'demo-pass' ] );
	// 供應商頁寫的狀態、設定頁的開關、能不能開立（YS CART 手動開立與自動處理各看一份名單）。
	$look = static function () use ( $request ): array {
		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8"><div>' . $request( [ YSProviderAdmin::class, 'render_invoice' ] ) . '</div><section>' . $request( [ YSGivemeAdmin::class, 'render' ] ) . '</section>' );
		$x         = new DOMXPath( $dom );
		$exact_ids = method_exists( YSInvoiceRegistry::class, 'operable_ids_exact' ) ? YSInvoiceRegistry::operable_ids_exact() : array_keys( YSInvoiceRegistry::get_enabled() );
		return [
			trim( (string) $x->evaluate( 'string(//form[.//input[@name="ys_ec_toggle_provider" and @value="ys_giveme"]]//button)' ) ),
			$x->query( '//input[@name="ys_ec_giveme_enabled" and @type="checkbox" and @checked]' )->length > 0 ? '開' : '關',
			[ [ 'giveme' ], [ 'giveme' ], true ] === [ array_keys( YSInvoiceRegistry::get_enabled() ), $exact_ids, YSInvoiceRegistry::is_operable( 'giveme' ) ] ? '能開立'
				: ( [ [], [], false ] === [ array_keys( YSInvoiceRegistry::get_enabled() ), $exact_ids, YSInvoiceRegistry::is_operable( 'giveme' ) ] ? '不能開立' : '兩份名單不同' ),
		];
	};
	$old_copy = static fn (): mixed => get_option( 'ys_ec_giveme_enabled', '沒有這一筆' );
	$on       = [ 'ys_provider_ys_giveme_enabled' => '1', 'ys_ec_giveme_enabled' => '1', 'ys_capability_ys_giveme_invoice_enabled' => '1', 'ys_methods_invoice_state' => '{"giveme":{"enabled":true,"order":0,"provider_id":"ys_giveme"}}' ];
	$off      = [ 'ys_provider_ys_giveme_enabled' => '0', 'ys_ec_giveme_enabled' => '0' ] + $on;
	$enabled  = [ '已啟用', '開', '能開立' ];
	$disabled = [ '未啟用', '關', '不能開立' ];

	// ── A、B：兩個頁面輪流改 ──
	$start( $on, '1' );
	$save( false );
	$check( 'A1 設定頁關閉：供應商頁未啟用，不能開立', $disabled, $look() );
	$press_card();
	$check( 'A2 接著在供應商頁打開：已啟用，設定頁的開關也是開，能開立', $enabled, $look() );
	$start( $off, '0' );
	$save( true );
	$check( 'B1 設定頁打開：供應商頁已啟用，能開立', $enabled, $look() );
	$press_card();
	$check( 'B2 接著在供應商頁關閉：未啟用，設定頁的開關也是關，不能開立', $disabled, $look() );
	$start( [], null );
	$check( 'B3 全新安裝：未啟用', $disabled, $look() );
	$press_card();
	$check( 'B4 全新安裝，直接在供應商頁打開：能開立', $enabled, $look() );

	// ── C、D：從 0.1.2 升級 ──
	$start( $on, '1' );
	$check( 'C1 升級前兩邊都開：照舊能開立', $enabled, $look() );
	$start( $off, '0' );
	$check( 'C2 升級前兩邊都關：照舊不能開立', $disabled, $look() );
	$start( $on, '0' );
	$check( 'D1 升級前供應商頁已啟用、另一份是關：以供應商頁為準，能開立', $enabled, $look() );
	$start( $on, null );
	$check( 'D2 升級前供應商頁已啟用、沒有另一份：能開立', $enabled, $look() );
	$start( $off, '1' );
	$check( 'D3 升級前供應商頁未啟用、另一份是開：以供應商頁為準，不能開立', $disabled, $look() );
	$start( [], '1' );
	$check( 'D4 YS CART 沒有存過這家供應商、另一份是開：供應商頁未啟用，不能開立', $disabled, $look() );

	// ── E：舊的那一份留著，不跟著改 ──
	foreach ( [ '0', '1', null ] as $value ) {
		$start( $on, $value );
		$save( false );
		$save( true );
		$press_card();
		$press_card();
		$check( 'E 兩個頁面都改過後，wp_options 的 ys_ec_giveme_enabled 還是原來的 ' . json_encode( $value ), $value ?? '沒有這一筆', $old_copy() );
	}

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
