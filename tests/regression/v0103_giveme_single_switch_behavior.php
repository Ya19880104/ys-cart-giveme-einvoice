<?php
/**
 * Giveme 只有一個啟用開關：YS CART「電子發票供應商」頁和 Giveme 設定頁改的是同一份，畫面寫什麼就是什麼。
 *
 *   A  Giveme 設定頁關閉後，到供應商頁打開：畫面「已啟用」，也真的能開立。
 *   B  Giveme 設定頁打開後，到供應商頁關閉：畫面「未啟用」，也真的不能開立。
 *   C  從 0.1.2 升級，兩邊一致：照舊。
 *   D  升級，兩邊不一致：照升級前實際上能不能開立。0.1.2 以前還要看另外存的那一份，那一份是關的就不能開立，
 *      所以把供應商頁改成停用、日誌寫一筆；0.1.3 以後只看供應商頁，已經用它在開立的照舊。
 *   E  設定頁打開或關閉後，供應商頁跟著變。
 *   F  兩邊都開著、必填沒有填好：不改成停用，更新前付款的訂單不會因為之後填好就自動開立。
 *   G  設定頁寫現在是啟用還是停用；必填空白時，紅字寫在那一欄下方。
 *   H  更新時被改成停用的，設定頁和供應商頁各寫一行；店家打開或按過儲存後不再寫。
 *   I  整理過之後，有一次讀不到開關、開立模式或開始時間：自動開立的開始時間不動，讀不到開關的那一次先不開立；真的由關變開才重新記。
 *      「剛才讀不到、再讀一次讀得到」的，YS CART 同一個請求會呼叫登記程式兩輪，第二輪就照讀到的值處理。
 * 0.1.2 另外存在 wp_options 的 ys_ec_giveme_enabled 只在升級後讀一次，不改、不刪。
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
		/** 讀不到的設定：這個請求當成沒有這一列。 @var list<string> */
		public static array $unread = [];
		/** 剛才讀不到、直接再讀一次就讀得到的設定。 @var list<string> */
		public static array $late = [];
		public static function get_instance(): self { static $store; return $store ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed { return in_array( $key, [ ...self::$unread, ...self::$late ], true ) ? $default : ( self::$settings[ $key ] ?? $default ); }
		/** 寫不進去。 */
		public static bool $broken = false;
		public function update_setting( string $key, mixed $value ): bool {
			if ( self::$broken ) {
				return false;
			}
			self::$settings[ $key ] = (string) $value;
			return true;
		}
		public function forget_setting( string $key ): void {}
		public function read_setting_for_update( string $key ): array {
			self::$late = array_values( array_diff( self::$late, [ $key ] ) ); // 真的 YS CART 會先清掉這個請求記住的值。
			if ( in_array( $key, self::$unread, true ) ) {
				return [ 'status' => 'read_failed', 'value' => null ];
			}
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

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		public static function __callStatic( string $name, array $args ): void { $GLOBALS['giveme_log'][] = [ $name, ...$args ]; }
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
	preg_match( "/'YS_ECOMMERCE_VERSION'\s*,\s*'([^']+)'/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );
	define( 'YS_ECOMMERCE_VERSION', $version[1] );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );

	final class GivemeRedirect extends RuntimeException {}

	$GLOBALS['giveme_hooks']   = [];
	$GLOBALS['giveme_options'] = [];
	$GLOBALS['giveme_log']     = [];
	// 資料庫裡沒有訂單；有供應商頁開關的更新時間，和 Giveme 發票紀錄的成立時間（網站當地時間）。
	$GLOBALS['wpdb'] = new class() {
		public string $prefix     = 'wp_';
		public string $options    = 'wp_options';
		public string $last_error = '';
		/** @var list<string> */
		public array $invoices = [];
		public int $switched_at = 1797912000; // 台北時間 2026-12-22 12:00:00。
		public bool $broken = false;
		/** 只有這張表讀失敗。 */
		public string $broken_table = '';
		public function prepare( string $sql, mixed ...$args ): string { return vsprintf( str_replace( '%s', "'%s'", $sql ), $args ); }
		public function get_results( string $sql ): array { return []; }
		public function get_var( string $sql ): ?string {
			$broken           = $this->broken || ( '' !== $this->broken_table && str_contains( $sql, "FROM {$this->broken_table} " ) );
			$this->last_error = $broken ? 'synthetic read failure' : '';
			if ( $broken ) {
				return null;
			}
			if ( 1 === preg_match( "/^SELECT option_id FROM wp_options WHERE option_name = '([^']+)'/", $sql, $option ) ) {
				$this->last_error = in_array( $option[1], $GLOBALS['giveme_unread'], true ) ? 'synthetic read failure' : '';
				return '' === $this->last_error && isset( $GLOBALS['giveme_options'][ $option[1] ] ) ? '9' : null;
			}
			if ( str_contains( $sql, "UNIX_TIMESTAMP(updated_at) FROM wp_ys_ec_settings WHERE setting_key = 'ys_provider_ys_giveme_enabled'" ) ) {
				return (string) $this->switched_at;
			}
			if ( 1 === preg_match( "/FROM wp_ys_ec_invoices WHERE provider = 'giveme' AND created_at >= '([^']+)'/", $sql, $from ) ) {
				return (string) count( array_filter( $this->invoices, static fn ( string $at ): bool => $at >= $from[1] ) );
			}
			throw new LogicException( 'Unexpected query: ' . $sql );
		}
	};
	function wp_date( string $format, ?int $timestamp = null ): string { return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( new DateTimeZone( 'Asia/Taipei' ) )->format( $format ); }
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
	// 讀取出錯時，WordPress 在這個請求裡一直當成沒有存過；giveme_late 是直接再讀一次就讀得到的，有物件快取的網站會一直記到清掉 notoptions 為止。
	$GLOBALS['giveme_unread'] = $GLOBALS['giveme_late'] = [];
	function wp_cache_delete( string $key, string $group = '' ): bool {
		if ( [ 'notoptions', 'options' ] === [ $key, $group ] ) {
			$GLOBALS['giveme_late'] = [];
		}
		return true;
	}
	function get_option( string $key, mixed $default = false ): mixed { return in_array( $key, [ ...$GLOBALS['giveme_unread'], ...$GLOBALS['giveme_late'] ], true ) ? $default : ( $GLOBALS['giveme_options'][ $key ] ?? $default ); }
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool { $GLOBALS['giveme_options'][ $key ] = $value; return true; }
	function add_option( string $key, mixed $value ): bool {
		if ( false !== get_option( $key ) ) {
			return false;
		}
		// 讀不到時當成沒有這一筆，寫入會蓋過原來的值，和 WordPress 相同。
		$GLOBALS['giveme_options'][ $key ] = $value;
		return true;
	}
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
	require_once $core . '/src/Admin/Partials/YSAdminNoticePartial.php';
	require_once YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';
	\YangSheep\GivemeEInvoice\YSGivemePlugin::instance();

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
		$ok = $expected === $actual;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};

	$start = static function ( array $settings, ?string $old_copy, array $options = [], array $invoices = [] ): void {
		YSEcommerce::$settings     = $settings;
		YSEcommerce::$broken       = false;
		YSEcommerce::$unread       = [];
		YSEcommerce::$late         = [];
		$GLOBALS['giveme_unread']  = $GLOBALS['giveme_late'] = [];
		$GLOBALS['wpdb']->invoices = $invoices;
		$GLOBALS['wpdb']->broken   = false;
		$GLOBALS['wpdb']->broken_table = '';
		$GLOBALS['giveme_log']     = [];
		$GLOBALS['giveme_options'] = $options + [ 'ys_ec_giveme_settings' => [ 'uncode' => '12345678', 'idno' => 'demo', 'password' => 'demo-pass' ] ]
			+ ( null === $old_copy ? [] : [ 'ys_ec_giveme_enabled' => $old_copy ] );
	};
	$logged = static fn (): array => $GLOBALS['giveme_log'];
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
		$form      = '//form[.//input[@name="ys_ec_toggle_provider" and @value="ys_giveme"]]';
		// 3.0.6 起按鈕寫的是按下去要做的事（打開／關閉），現況看它送出的目標。
		$target    = (string) $x->evaluate( "string({$form}//input[@name='ys_ec_provider_target']/@value)" );
		$exact_ids = method_exists( YSInvoiceRegistry::class, 'operable_ids_exact' ) ? YSInvoiceRegistry::operable_ids_exact() : array_keys( YSInvoiceRegistry::get_enabled() );
		return [
			[ '0' => '已啟用', '1' => '未啟用' ][ $target ] ?? trim( (string) $x->evaluate( "string({$form}//button)" ) ),
			$x->query( '//input[@name="ys_ec_giveme_enabled" and @type="checkbox" and @checked]' )->length > 0 ? '開' : '關',
			[ [ 'giveme' ], [ 'giveme' ], true ] === [ array_keys( YSInvoiceRegistry::get_enabled() ), $exact_ids, YSInvoiceRegistry::is_operable( 'giveme' ) ] ? '能開立'
				: ( [ [], [], false ] === [ array_keys( YSInvoiceRegistry::get_enabled() ), $exact_ids, YSInvoiceRegistry::is_operable( 'giveme' ) ] ? '不能開立' : '兩份名單不同' ),
		];
	};
	// 一個請求：載入供應商。回傳這個請求裡能不能開立。
	$boot     = static function () use ( $request ): bool {
		$request( static fn () => null );
		return isset( YSInvoiceRegistry::get_enabled()['giveme'] );
	};
	$stored   = static fn ( string $key ): mixed => $GLOBALS['giveme_options'][ $key ] ?? null;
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

	// ── C、D：升級 ──
	$start( $on, '1' );
	$check( 'C1 升級前兩邊都開：照舊能開立', $enabled, $look() );
	$start( $off, '0' );
	$check( 'C2 升級前兩邊都關：照舊不能開立', $disabled, $look() );
	$start( $on, '0' );
	$check( 'D1 從 0.1.2 升級，供應商頁已啟用、另一份是關：升級前不能開立，改成未啟用', $disabled, $look() );
	$check( 'D1a 日誌寫一筆', [ [ 'info', 'invoice', '更新 Giveme 電子發票外掛後照舊不開立：設定頁原本是關閉的，已把供應商頁的 Giveme 改成停用。', [ 'provider_id' => 'ys_giveme' ] ] ], $logged() );
	$press_card();
	$check( 'D1b 之後在供應商頁打開：能開立，不會再被改回去，日誌不再寫', [ $enabled, 1 ], [ $look(), count( $logged() ) ] );
	$start( $on, '0', [], [ '2026-12-22 11:59:59' ] );
	$check( 'D1c 只有供應商頁打開之前的發票：一樣改成未啟用', [ $disabled, 1 ], [ $look(), count( $logged() ) ] );
	$start( $on, '0', [], [ '2026-12-22 12:00:00' ] );
	$check( 'D1d 供應商頁打開之後用 Giveme 開過發票（0.1.3 以上）：照舊能開立，不寫日誌', [ $enabled, [] ], [ $look(), $logged() ] );
	$start( $on, '0', [ 'ys_ec_giveme_auto_since' => 0 ] );
	$check( 'D1e 0.1.4 以上記過自動開立的時間：照舊能開立，不寫日誌', [ $enabled, [] ], [ $look(), $logged() ] );
	$start( $on, '0' );
	$GLOBALS['wpdb']->broken = true;
	$check( 'D1f 讀不到資料：這次先不能開立，供應商頁不動，不寫日誌', [ '已啟用', '開', '不能開立', [] ], [ ...$look(), $logged() ] );
	$GLOBALS['wpdb']->broken = false;
	$check( 'D1g 下一次讀得到就改成未啟用', [ $disabled, 1 ], [ $look(), count( $logged() ) ] );
	$start( $on, '0' );
	$GLOBALS['wpdb']->broken_table = 'wp_ys_ec_invoices';
	$check( 'D1l 設定表讀得到、發票紀錄讀不到：這次先不能開立，不記成整理過，供應商頁不動，不寫日誌', [ '已啟用', '開', '不能開立', false, [] ], [ ...$look(), get_option( 'ys_ec_giveme_switch_settled' ), $logged() ] );
	$GLOBALS['wpdb']->broken_table = '';
	$check( 'D1m 下一次讀得到就改成未啟用', [ $disabled, 1 ], [ $look(), count( $logged() ) ] );
	$start( $on, '0' );
	YSEcommerce::$broken = true;
	$check( 'D1h 供應商頁的開關寫不進去：這次先不能開立，不寫日誌', [ '已啟用', '開', '不能開立', [] ], [ ...$look(), $logged() ] );
	YSEcommerce::$broken = false;
	$check( 'D1i 下一次寫得進去就改成未啟用', [ $disabled, 1 ], [ $look(), count( $logged() ) ] );
	$keys = [ 'ys_provider_ys_giveme_enabled', 'ys_ec_giveme_enabled' ];
	foreach ( [ '兩個設定' => $keys ] + array_combine( $keys, array_chunk( $keys, 1 ) ) as $key => $unread ) {
		foreach ( [ 'unread' => '讀不到', 'late' => '剛才讀不到、再讀一次讀得到' ] as $how => $name ) {
			$start( $on, '0' );
			YSEcommerce::$$how = $unread;
			$can = $boot();
			$check( "D1j {$key} {$name}：這次不能開立", false, $can );
			'late' === $how || $check( "D1j {$key} {$name}：不記成整理過，開關不動，不寫日誌", [ null, '1', [] ], [ $stored( 'ys_ec_giveme_switch_settled' ), YSEcommerce::$settings['ys_provider_ys_giveme_enabled'], $logged() ] );
			YSEcommerce::$$how = [];
			$check( "D1k {$key} 下一次讀得到就改成未啟用", [ $disabled, 1 ], [ $look(), count( $logged() ) ] );
		}
	}
	foreach ( [ 'unread' => '讀不到', 'late' => '剛才讀不到、再讀一次讀得到' ] as $how => $name ) {
		$start( $on, '0' );
		$GLOBALS[ 'giveme_' . $how ] = [ 'ys_ec_giveme_enabled' ];
		$can = $boot();
		$check( "D1n 設定頁另外存的那一份{$name}：這次不能開立", false, $can );
		'late' === $how || $check( "D1n 設定頁另外存的那一份{$name}：不記成整理過，開關不動，不寫日誌", [ null, '1', [] ], [ $stored( 'ys_ec_giveme_switch_settled' ), YSEcommerce::$settings['ys_provider_ys_giveme_enabled'], $logged() ] );
		$GLOBALS['giveme_unread'] = [];
		$check( "D1o 那一份下一次讀得到就改成未啟用（{$name}）", [ $disabled, 1 ], [ $look(), count( $logged() ) ] );
	}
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

	// ── F：兩邊都開著、必填沒有填好 ──
	$auto  = [ 'ys_ec_invoice_settings' => [ 'mode' => 'auto' ] ];
	$blank = [ 'ys_ec_giveme_settings' => [ 'uncode' => '12345678', 'idno' => 'demo', 'password' => '' ] ];
	$start( $on, '1', $auto + $blank + [ 'ys_ec_giveme_auto_since' => 1000 ] );
	$check( 'F1 密碼空白：不改成停用，不能開立，不寫日誌', [ '已啟用', '開', '不能開立', [] ], [ ...$look(), $logged() ] );
	$check( 'F2 自動開立從這次更新重新算：之前付款的訂單，填好密碼後也不自動開立', true, get_option( 'ys_ec_giveme_auto_since' ) >= time() - 60 );
	$GLOBALS['giveme_options']['ys_ec_giveme_auto_since'] = 1000;
	$look();
	$check( 'F3 只在更新後的第一次重新算', 1000, get_option( 'ys_ec_giveme_auto_since' ) );
	$start( $on, '1', $auto + [ 'ys_ec_giveme_auto_since' => 1000 ] );
	$look();
	$check( 'F4 更新當下就在自動開立的：時間不動', 1000, get_option( 'ys_ec_giveme_auto_since' ) );

	// ── I：讀不到的那一次，不當成由關變開 ──
	$running = $auto + [ 'ys_ec_giveme_auto_since' => 1000, 'ys_ec_giveme_switch_settled' => '1', 'ys_ec_giveme_update_turned_off' => '0', 'ys_ec_giveme_closed_before' => [] ];
	$one_key = [ 'ys_ec_giveme_enabled' => null ] + $on; // 只存過供應商頁的開關，沒有舊的那一格。
	foreach ( [ 'unread' => '讀不到', 'late' => '剛才讀不到、再讀一次讀得到' ] as $how => $name ) {
		foreach ( [ '兩格都存過' => [ $on, $keys ], '只存過供應商頁那一格' => [ array_filter( $one_key, is_string( ... ) ), [ $keys[0] ] ] ] as $which => [ $settings, $unread ] ) {
			$start( $settings, '1', $running );
			YSEcommerce::$$how = $unread;
			$can = $boot();
			$check( "I1 供應商頁的開關{$name}（{$which}）：開始時間不動", 1000, $stored( 'ys_ec_giveme_auto_since' ) );
			'late' === $how || $check( "I1 供應商頁的開關{$name}（{$which}）：這次先不能開立", false, $can );
			YSEcommerce::$unread = [];
			$check( "I2 下一次讀得到（{$name}，{$which}）：照常能開立，開始時間還是原來的", [ true, 1000 ], [ $boot(), $stored( 'ys_ec_giveme_auto_since' ) ] );
		}
		// 發票設定和開始時間讀不到時照樣登記：不登記的話，這個請求要處理的自動作廢 YS CART 不會再試。自動開立送出前會自己再讀一次。
		foreach ( [ 'ys_ec_invoice_settings' => '發票設定', 'ys_ec_giveme_auto_since' => '開始時間', 'ys_ec_giveme_switch_settled' => '整理過的記號' ] as $option => $what ) {
			$start( $on, '0', $running );
			$GLOBALS[ 'giveme_' . $how ] = [ $option ];
			$listed_now                  = 'unread' !== $how || 'ys_ec_giveme_switch_settled' !== $option;
			$can                         = $boot();
			$check( "I3 {$what}{$name}：開始時間和開關不動，" . ( $listed_now ? '照樣能開立' : '這次先不能開立' ), [ 1000, '1', $listed_now ], [ $stored( 'ys_ec_giveme_auto_since' ), YSEcommerce::$settings['ys_provider_ys_giveme_enabled'], $can ] );
			$GLOBALS['giveme_unread'] = [];
			$check( "I4 {$what}下一次讀得到（{$name}）：照常能開立，開始時間還是原來的", [ true, 1000 ], [ $boot(), $stored( 'ys_ec_giveme_auto_since' ) ] );
		}
		$start( $on, '1', $auto + [ 'ys_ec_giveme_auto_since' => 1000 ] );
		$GLOBALS[ 'giveme_' . $how ] = [ 'ys_ec_giveme_settings' ];
		$boot();
		$check( "I5 更新後第一次，帳號密碼{$name}：開始時間不動", 1000, $stored( 'ys_ec_giveme_auto_since' ) );
		$GLOBALS['giveme_unread'] = [];
		$check( "I6 帳號密碼下一次讀得到（{$name}）：照常能開立，開始時間還是原來的", [ true, 1000 ], [ $boot(), $stored( 'ys_ec_giveme_auto_since' ) ] );
	}
	$start( $on, '1', $running );
	YSEcommerce::$settings = $off;
	$check( 'I7 店家真的關掉：不能開立，不留開始時間', [ false, 0 ], [ $boot(), $stored( 'ys_ec_giveme_auto_since' ) ] );
	YSEcommerce::$settings = $on;
	$now = time();
	$check( 'I8 再打開：能開立，從現在重新記', [ true, true ], [ $boot(), $stored( 'ys_ec_giveme_auto_since' ) >= $now ] );
	$start( $on, null, $auto );
	$check( 'I9 從來沒有記過開始時間：從現在記', [ true, true ], [ $boot(), $stored( 'ys_ec_giveme_auto_since' ) >= $now ] );

	// ── G：設定頁的說明 ──
	$text = static fn ( string $html, string $path ): string => trim( (string) $GLOBALS['giveme_dom']( $html )->evaluate( 'string(' . $path . ')' ) );
	$GLOBALS['giveme_dom'] = static function ( string $html ): DOMXPath {
		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
		return new DOMXPath( $dom );
	};
	$hint  = '//p[@id="ys-ec-giveme-enabled-hint"]';
	$error = static fn ( string $key ): string => '//div[contains(@class,"ysca-field")][.//*[@id="ys-ec-giveme-' . $key . '"]]//p[@role="alert"]';
	$start( $on, '1' );
	$page = $request( [ YSGivemeAdmin::class, 'render' ] );
	$check( 'G1 啟用中：寫目前已啟用、和哪一頁是同一個開關，沒有紅字', [ '目前已啟用，和「電子發票供應商」頁是同一個開關。', '' ], [ $text( $page, $hint ), $text( $page, '//*[@role="alert"]' ) ] );
	$start( $off, '1' );
	$check( 'G2 停用中：寫要到哪一頁打開', '目前已停用。要啟用請到「電子發票供應商」頁打開。', $text( $request( [ YSGivemeAdmin::class, 'render' ] ), $hint ) );
	$start( $on, '1', $blank );
	$page = $request( [ YSGivemeAdmin::class, 'render' ] );
	$check( 'G3 密碼空白：紅字寫在密碼欄下方，帳號欄沒有', [ '還沒有填寫，目前不會用 Giveme 開立發票。', '' ], [ $text( $page, $error( 'password' ) ), $text( $page, $error( 'idno' ) ) ] );

	// ── H：更新時被改成停用的店 ──
	$off_text  = '更新時依設定頁的開關改成停用；要繼續開發票，請在這裡打開。';
	$plain_off = '目前已停用。要啟用請到「電子發票供應商」頁打開。';
	// 3.0.6 起供應商頁一家一列，說明收在名稱旁的問號，看不到；另外在頁面上寫一行。
	$listed    = version_compare( YS_ECOMMERCE_VERSION, '3.0.6', '>=' );
	/** @return array{0:bool,1:string,2:int,3:string} 供應商那一列有沒有這一句、頁面上那一行、提示框和紅字的數量、設定頁開關下方的說明。 */
	$told = static function ( string $page = 'ys-ec-invoice-providers' ) use ( $request, $off_text, $text, $hint ): array {
		$list = $request( [ YSProviderAdmin::class, 'render_invoice' ] );
		$line = $request( static function () use ( $page ): void {
			$_GET = [ 'page' => $page ];
			do_action( 'admin_notices' );
		} );
		$x    = $GLOBALS['giveme_dom']( $line );
		return [
			str_contains( html_entity_decode( $list, ENT_QUOTES, 'UTF-8' ), $off_text ),
			$text( $line, '//*[@data-ys-notice-placement="page"]' ),
			$x->query( '//*[@role="alert" or contains(concat(" ",@class," ")," notice ")]' )->length,
			$text( $request( [ YSGivemeAdmin::class, 'render' ] ), $hint ),
		];
	};
	$on_text = '目前已啟用，和「電子發票供應商」頁是同一個開關。';
	$start( $on, '0' );
	$check( 'H1 改成停用後：供應商那一列、頁面上一行灰字、設定頁都寫', [ true, $listed ? 'Giveme：' . $off_text : '', 0, $off_text ], $told() );
	$check( 'H2 之後的請求還在；其他後台頁不寫', [ true, '', 0, $off_text ], $told( 'ys-cart' ) );
	$press_card();
	$check( 'H3 店家在供應商頁打開：不再寫', [ false, '', 0, $on_text ], $told() );
	$press_card();
	$check( 'H4 之後自己又關掉：也不再寫', [ false, '', 0, $plain_off ], $told() );
	$start( $on, '0' );
	$look();
	$save( false );
	$check( 'H5 在設定頁關著按過儲存：不再寫', [ false, '', 0, $plain_off ], $told() );
	$start( $on, '0' );
	$look();
	$save( true );
	$check( 'H6 在設定頁打開並儲存：不再寫', [ false, '', 0, $on_text ], $told() );
	$start( $on, '0' );
	$look();
	YSEcommerce::$broken = true;
	$save( true );
	YSEcommerce::$broken = false;
	$check( 'H7 儲存時開關寫不進去：還是停用，那一句還在', [ true, $listed ? 'Giveme：' . $off_text : '', 0, $off_text ], $told() );
	foreach ( [ '更新前就停用' => [ $off, '0', $plain_off ], '兩邊都開著' => [ $on, '1', $on_text ], '全新安裝' => [ [], null, $plain_off ] ] as $name => [ $settings, $copy, $expected ] ) {
		$start( $settings, $copy );
		$check( "H8 {$name}：不寫", [ false, '', 0, $expected ], $told() );
	}

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
