<?php
/**
 * 訂單頁「必填還沒有填好」的說明，在較舊的 YS CART 上也寫得出來，後面的退款、備註照常出現。
 *
 * YS CART 2.55 起的訂單頁就有金額明細後面的掛點，3.0.5.1 才有原位一行字的元件；中間的版本要自己輸出。
 *
 *   O1  必填沒有填好：寫出缺哪幾欄，後面的退款、備註照常出現。
 *   O2  從來沒有存過設定：三欄都寫。
 *   O3  都填好、沒有啟用、已經開立：不寫。
 *   O4  只有開立失敗的紀錄：照寫。
 *   O5  文字一律跳脫。
 *
 * 核心類別照核心自己的路徑載入，沒有的就是沒有；外掛的啟動流程是真的。WordPress、設定表和資料表是替身，不上網。
 *
 * Run: php -n -d extension=mbstring tests/regression/v0105_giveme_order_note_old_core_behavior.php <YS CART 2.55～3.0.4 的匯出夾>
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
	}
}

namespace {
	use YangSheep\Ecommerce\YSEcommerce;

	$core = rtrim( str_replace( '\\', '/', $argv[1] ?? '' ), '/' );
	if ( '' === $core || ! is_file( $core . '/src/Models/YSInvoice.php' ) || 1 !== preg_match( '/^[ \t]*\*[ \t]*Version:[ \t]*([0-9.]+)/m', (string) @file_get_contents( $core . '/ys-cart.php' ), $version ) ) {
		fwrite( STDERR, "HOST_GATE: usage: php -n -d extension=mbstring v0105_giveme_order_note_old_core_behavior.php <core export>\n" );
		exit( 2 );
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'AUTH_KEY', 'giveme-order-note-fixture' );
	define( 'YS_ECOMMERCE_VERSION', $version[1] );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );

	$GLOBALS['giveme_hooks']       = [];
	$GLOBALS['giveme_options']     = [];
	$GLOBALS['giveme_invoices']    = [];
	$GLOBALS['giveme_translation'] = '';
	$GLOBALS['wpdb']               = new class() {
		public string $prefix     = 'wp_';
		public string $options    = 'wp_options';
		public string $last_error = '';
		public function prepare( string $sql, mixed ...$args ): string { return $sql; }
		public function get_var( string $sql ): ?string { return null; }
		public function get_results( string $sql ): array { return $GLOBALS['giveme_invoices']; }
		public function get_row( string $sql ): ?object { return $GLOBALS['giveme_invoices'][0] ?? null; }
	};
	function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { $GLOBALS['giveme_hooks'][ $hook ][] = [ $callback, $args ]; return true; }
	function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { return add_action( $hook, $callback, $priority, $args ); }
	function do_action( string $hook, mixed ...$args ): void {
		foreach ( $GLOBALS['giveme_hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
			$callback( ...array_slice( $args, 0, $accepted ) );
		}
	}
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( $GLOBALS['giveme_hooks'][ $hook ] ?? [] as [ $callback ] ) {
			$value = $callback( $value ) ?? $value;
		}
		return $value;
	}
	function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['giveme_options'][ $key ] ?? $default; }
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool { $GLOBALS['giveme_options'][ $key ] = $value; return true; }
	function add_option( string $key, mixed $value = '', string $deprecated = '', mixed $autoload = null ): bool {
		if ( array_key_exists( $key, $GLOBALS['giveme_options'] ) ) {
			return false;
		}
		$GLOBALS['giveme_options'][ $key ] = $value;
		return true;
	}
	function is_admin(): bool { return true; }
	function current_user_can( string $cap ): bool { return true; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function sanitize_key( mixed $key ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $key ) ); }
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( mixed $text ): string { return esc_html( $text ); }
	function esc_url( mixed $text ): string { return esc_html( $text ); }
	function admin_url( string $path = '' ): string { return 'https://shop.example.test/wp-admin/' . $path; }
	function __( string $text, string $domain = '' ): string { return $GLOBALS['giveme_translation'] . $text; }
	function esc_html__( string $text, string $domain = '' ): string { return esc_html( __( $text ) ); }

	spl_autoload_register(
		static function ( string $class ) use ( $core ): void {
			$prefix = 'YangSheep\\Ecommerce\\';
			$file   = $core . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) {
				require_once $file;
			}
		}
	);
	require_once YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';
	\YangSheep\GivemeEInvoice\YSGivemePlugin::instance();

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
		$ok = $expected === $actual;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};
	// 後台訂單頁：金額明細 → 掛點 → 退款 → 備註。[ 說明的文字、說明的標記是不是紅字段落加設定頁連結、後面兩塊有沒有出現 ]
	$page = static function (): array {
		ob_start();
		try {
			do_action( 'ys_ec_admin_order_detail_main_after_amounts', (object) [ 'id' => 7, 'status' => 'processing', 'total' => '500.00', 'currency' => 'TWD', 'payment_detail' => '', 'paid_at' => null ], 7, [] );
			$note = (string) ob_get_contents();
			$rest = '退款、備註照常出現';
		} catch ( \Throwable $error ) {
			$note = '';
			$rest = '訂單頁中斷：' . $error->getMessage();
		} finally {
			ob_end_clean();
		}
		return [ html_entity_decode( strip_tags( $note ), ENT_QUOTES, 'UTF-8' ), '' === $note || 1 === preg_match( '~^<p class="ysca-field__error" role="alert">[^<>]+ <a href="https://shop\.example\.test/wp-admin/admin\.php\?page=ys-provider-giveme">[^<>]+</a></p>$~', trim( $note ) ), $rest ];
	};
	$start = static function ( ?array $account, bool $enabled = true, array $statuses = [] ): void {
		YSEcommerce::$settings      = [ 'ys_provider_ys_giveme_enabled' => $enabled ? '1' : '0' ];
		$GLOBALS['giveme_options']  = null === $account ? [] : [ 'ys_ec_giveme_settings' => $account ];
		$GLOBALS['giveme_invoices'] = array_map( static fn ( string $status ): object => (object) [ 'id' => 1, 'order_id' => 7, 'provider' => 'giveme', 'status' => $status, 'error_message' => '' ], $statuses );
	};
	$text   = static fn ( string $fields ): array => [ "Giveme 還沒有填好：{$fields}，請到 Giveme 設定頁填寫。 前往 Giveme 設定", true, '退款、備註照常出現' ];
	$silent = [ '', true, '退款、備註照常出現' ];

	echo 'MODE core=' . YS_ECOMMERCE_VERSION . "\n";
	$check( 'O0 這個 YS CART 沒有原位一行字的元件', false, method_exists( \YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial::class, 'line' ) );
	$start( [ 'uncode' => '12345678' ] );
	$check( 'O1 帳號、密碼沒有填：寫出缺哪幾欄，後面照常出現', $text( '帳號、API 密碼' ), $page() );
	$start( null );
	$check( 'O2 從來沒有存過設定：三欄都寫', $text( '統一編號、帳號、API 密碼' ), $page() );
	$start( [ 'uncode' => '12345678', 'idno' => 'demo', 'password' => 'demo-pass' ] );
	$check( 'O3 都填好：不寫', $silent, $page() );
	$start( null, false );
	$check( 'O3 沒有啟用：不寫', $silent, $page() );
	$start( null, true, [ 'issued' ] );
	$check( 'O3 已經開立：不寫', $silent, $page() );
	$start( null, true, [ 'failed' ] );
	$check( 'O4 只有開立失敗的紀錄：照寫', $text( '統一編號、帳號、API 密碼' ), $page() );
	$start( [ 'uncode' => '12345678', 'idno' => 'demo' ] );
	$GLOBALS['giveme_translation'] = '<b>"&';
	$expected                      = $text( 'API 密碼' );
	$expected[0]                   = '<b>"&' . str_replace( '前往', '<b>"&前往', $expected[0] );
	$check( 'O5 文字一律跳脫', $expected, $page() );

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
