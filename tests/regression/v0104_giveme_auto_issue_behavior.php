<?php
/**
 * 付款後自動開立、取消訂單自動作廢。
 *
 *   A  升級後付款的訂單自動開立一張，送給 Giveme 的內容和手動開立相同；重送、之後「完成」都不再送。
 *   B  沒有收到明確結果：請店家先到 Giveme 後台查；事件重送、「完成」、每小時排程都不再送，店家可以自己再按。
 *   C  手動開立時沒有明確結果、或送出途中中斷的，自動那條路也不再送；Giveme 明確說失敗的才會送。
 *   D  開始自動開立之前就付款的訂單不自動開立，不留失敗紀錄；訂單頁用灰字請店家確認後再按。
 *      開立模式改成手動再改回自動、Giveme 停用再啟用，開始時間都重新記。
 *   E  送出前讀不到資料：這次不送，下一次讀得到再送。
 *   F  取消訂單自動作廢；沒有明確結果就不再送，手動作廢也請店家先到平台查。沒有作廢成功時，訂單頁寫原因和下一步。
 *   G  課稅別不只一種：不送出，寫原因。
 *   H  YS CART 3.0.2 以前（或沒有自動介面）：不自動開立、不自動作廢；失敗原因寫進訂單紀錄，顧客的訂單頁只看到一句。
 *   K  升級前就取消或退款的訂單不自動作廢，訂單頁用灰字說明；升級後才取消、才退款的照常作廢。有一次讀不到那份清單時不重記。
 *   L  供應商打開後，訂單頁馬上有 Giveme；必填沒有填好時沒有，紅字寫出缺哪幾欄。
 *
 * 不連資料庫、不上網：資料表和 HTTP 是替身；發票管理器、供應商名單、發票列、訂單、排程、連線圍欄、外掛的啟動檔和供應商都是真的。
 *
 * Run: php -n -d extension=mbstring tests/regression/v0104_giveme_auto_issue_behavior.php <YS CART 3.0.1 以上的匯出夾> [--no-exact-interface]
 */

declare( strict_types=1 );

namespace {
	$core  = $argv[1] ?? '';
	$exact = '--no-exact-interface' !== ( $argv[2] ?? '' );
	if ( '' === $core || ! is_file( $core . '/src/Cron/YSInvoiceCron.php' ) || ! function_exists( 'mb_strlen' ) ) {
		fwrite( STDERR, "HOST_GATE: usage: php -n -d extension=mbstring v0104_giveme_auto_issue_behavior.php <core export> [--no-exact-interface]\n" );
		exit( 2 );
	}
	preg_match( "/'YS_ECOMMERCE_VERSION'\s*,\s*'([^']+)'/", (string) file_get_contents( $core . '/ys-cart.php' ), $version );

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'DB_USER', 'shop' );
	define( 'DB_PASSWORD', 'shop' );
	define( 'DB_NAME', 'shop' );
	define( 'DB_HOST', 'shop' );
	define( 'AUTH_SALT', 'shop' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_ECOMMERCE_VERSION', $version[1] );
	$auto = $exact && version_compare( YS_ECOMMERCE_VERSION, '3.0.2', '>=' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );

	final class WP_Error {
		public function __construct( private string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}

	/** 資料庫替身：每個物件是一條連線，資料共用。看得懂發票管理器與連線圍欄送出的 SQL。 */
	final class wpdb {
		/** @var array<string,array<int,array<string,mixed>>> */
		public static array $tables = [];
		public static int $connections = 81000;
		/** 讀哪一張表時出錯。 */
		public static string $broken_table = '';

		public string $prefix = 'wp_';
		public string $options = 'wp_options';
		public string $last_error = '';
		public int $insert_id = 0;
		public string $cid;
		public string $owner = '';

		public function __construct( string ...$login ) { $this->cid = (string) ++self::$connections; }
		public function set_prefix( string $prefix ): string { return $this->prefix = $prefix; }
		public function suppress_errors( bool $suppress = true ): bool { return $suppress; }
		public function close(): bool { return true; }

		public function prepare( string $sql, mixed ...$args ): string {
			return (string) preg_replace_callback( '/%[dsf]/', static function () use ( &$args ): string {
				$arg = array_shift( $args );
				return is_int( $arg ) || is_float( $arg ) ? (string) $arg : "'" . str_replace( "'", "''", (string) $arg ) . "'";
			}, $sql );
		}

		private const VALUE = "NULL|-?\\d+(?:\\.\\d+)?|'(?:[^']|'')*'|CONVERT\\(UNHEX\\('[0-9a-f]*'\\) USING utf8mb4\\)";

		private static function value( string $token ): ?string {
			return match ( true ) {
				'NULL' === $token                  => null,
				str_starts_with( $token, 'CONVERT' ) => (string) hex2bin( explode( "'", $token )[1] ),
				str_starts_with( $token, "'" )     => str_replace( "''", "'", substr( $token, 1, -1 ) ),
				default                            => $token,
			};
		}

		/** @return array<int,array<string,mixed>> */
		private function rows( string $sql ): array {
			preg_match( '/(?:FROM|UPDATE|INTO) `?(wp_\w+)/', $sql, $table );
			$rows  = self::$tables[ $table[1] ?? '' ] ?? [];
			$where = explode( 'NOT EXISTS', (string) ( preg_split( '/\sWHERE\s/', $sql, 2 )[1] ?? '' ) )[0];
			if ( str_contains( $where, 'CONNECTION_ID()' ) && ( ! str_contains( $where, "'{$this->cid}'" ) || ! str_contains( $where, "'{$this->owner}'" ) ) ) {
				return [];
			}
			preg_match_all( '/(?<![\w@.])(?:BINARY )?(?:CAST\()?`?(\w+)`?(?: AS BINARY\))? = (?:BINARY )?(?:CAST\()?(' . self::VALUE . ')/', $where, $equals, PREG_SET_ORDER );
			foreach ( $equals as [ , $column, $token ] ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => array_key_exists( $column, $row ) && null !== $row[ $column ] && self::value( $token ) === (string) $row[ $column ] );
			}
			preg_match_all( '/`(\w+)` IS NULL/', $where, $nulls );
			foreach ( $nulls[1] as $column ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => null === ( $row[ $column ] ?? null ) );
			}
			if ( preg_match( '/\bid IN \(([\d,]+)\)/', $where, $match ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => in_array( (string) $row['id'], explode( ',', $match[1] ), true ) );
			}
			if ( preg_match( '/retry_count < (\d+)/', $where, $match ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => (int) $row['retry_count'] < (int) $match[1] );
			}
			if ( preg_match( "/created_at < '([^']+)'/", $where, $match ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => $row['created_at'] < $match[1] );
			}
			if ( str_contains( $where, 'LEFT(error_message' ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => ! str_starts_with( (string) $row['error_message'], 'ys_exact_invoice_dispatch:v1:' ) );
			}
			return str_contains( $sql, 'DESC' ) ? array_reverse( $rows, true ) : $rows;
		}

		public function get_results( string $sql ): array {
			$this->last_error = '';
			if ( '' !== self::$broken_table && str_contains( $sql, 'FROM ' . self::$broken_table ) ) {
				$this->last_error = 'synthetic read failure';
				return [];
			}
			if ( preg_match( '/FROM (wp_\w+) (\w+) INNER JOIN (wp_\w+) (\w+) ON \4\.id = \2\.order_id WHERE (.+)$/s', $sql, $join ) ) {
				$found = [];
				foreach ( self::$tables[ $join[1] ] as $row ) {
					$both = [ $join[2] => $row, $join[4] => self::$tables[ $join[3] ][ $row['order_id'] ] ];
					preg_match_all( '/(\w+)\.(\w+) (?:= |IN \()((?:' . self::VALUE . ")(?:, ?'[^']*')*)/", $join[5], $wants, PREG_SET_ORDER );
					if ( [] === array_filter( $wants, static fn ( array $want ): bool => ! str_contains( $want[3], "'" . $both[ $want[1] ][ $want[2] ] . "'" ) ) ) {
						$found[] = (object) [ 'id' => (string) $row['id'], 'order_id' => (string) $row['order_id'], 'status' => $both[ $join[4] ]['status'] ];
					}
				}
				return $found;
			}
			return array_map( static fn ( array $row ): object => (object) array_map( static fn ( mixed $value ): ?string => null === $value ? null : (string) $value, $row ), array_values( $this->rows( $sql ) ) );
		}

		public function get_row( string $sql ): ?object {
			$this->last_error = '';
			if ( ! str_contains( $sql, 'FROM wp_' ) ) {
				return (object) [ 'cid' => $this->cid, 'dbname' => 'shop', 'owner' => $this->owner, 'autocommit_mode' => '1', 'in_transaction' => '0', 'db_now' => '2026-12-22 05:00:00' ];
			}
			$row = $this->get_results( $sql )[0] ?? null;
			if ( null !== $row && str_contains( $sql, 'ys_site_effect_utc' ) ) {
				$row->ys_site_effect_utc = '2026-12-22 05:00:00';
			}
			return $row;
		}

		public function get_var( string $sql ): ?string {
			$this->last_error = '';
			if ( preg_match( "/^SELECT option_id FROM wp_options WHERE option_name = '([^']+)'/", $sql, $option ) ) {
				$this->last_error = in_array( $option[1], $GLOBALS['giveme_unread'], true ) ? 'synthetic read failure' : '';
				return '' === $this->last_error && in_array( $option[1], array_column( self::$tables['wp_options'], 'option_name' ), true ) ? '9' : null;
			}
			return match ( true ) { str_contains( $sql, 'GET_LOCK' ) => '1', str_contains( $sql, 'COUNT(*)' ) => '0', default => null };
		}

		public function query( string $sql ): int|false {
			$this->last_error = '';
			if ( preg_match( "/^SET @ys_checkout_tx_owner = '(\w+)'/", $sql, $match ) ) {
				$this->owner = $match[1];
				return 0;
			}
			if ( preg_match( '/^INSERT INTO (wp_ys_ec_invoices) \(([^)]+)\) SELECT (.+) FROM DUAL/s', $sql, $match ) ) {
				if ( ! str_contains( $sql, "'{$this->cid}'" ) ) {
					return 0;
				}
				preg_match_all( '/' . self::VALUE . '/', $match[3], $tokens );
				return $this->insert( $match[1], array_combine( explode( ', ', str_replace( '`', '', $match[2] ) ), array_map( self::value( ... ), $tokens[0] ) ) );
			}
			if ( preg_match( '/^UPDATE (wp_ys_ec_invoices) SET (.+?) WHERE /s', $sql, $match ) ) {
				preg_match_all( '/`(\w+)` = (' . self::VALUE . ')/', $match[2], $sets, PREG_SET_ORDER );
				$rows = $this->rows( $sql );
				foreach ( array_keys( $rows ) as $id ) {
					foreach ( $sets as [ , $column, $token ] ) {
						self::$tables[ $match[1] ][ $id ][ $column ] = self::value( $token );
					}
				}
				return count( $rows );
			}
			return 0;
		}

		public function insert( string $table, array $row, mixed $format = null ): int {
			static $id       = 500;
			$this->insert_id = ++$id;
			self::$tables[ $table ][ $id ] = [ 'id' => $id ] + $row;
			return 1;
		}

		public function update( string $table, array $row, array $where, mixed ...$formats ): int {
			self::$tables[ $table ][ $where['id'] ] = array_merge( self::$tables[ $table ][ $where['id'] ], $row );
			return 1;
		}

		public function delete( string $table, array $where, mixed $format = null ): int {
			$before = self::$tables[ $table ];
			self::$tables[ $table ] = array_filter( $before, static fn ( array $row ): bool => array_map( 'strval', array_intersect_key( $row, $where ) ) !== array_map( 'strval', $where ) );
			return count( $before ) - count( self::$tables[ $table ] );
		}
	}

	$GLOBALS['giveme_hooks'] = [];
	$GLOBALS['giveme_cron']  = false;
	function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { $GLOBALS['giveme_hooks'][ $hook ][] = [ $callback, $args ]; return true; }
	function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool { return add_action( $hook, $callback, $priority, $args ); }
	function do_action( string $hook, mixed ...$args ): void {
		foreach ( $GLOBALS['giveme_hooks'][ $hook ] ?? [] as [ $callback, $count ] ) {
			$callback( ...array_slice( $args, 0, $count ) );
		}
	}
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
	function wp_doing_cron(): bool { return $GLOBALS['giveme_cron']; }
	function get_transient( string $key ): mixed { return false; }
	function set_transient( string $key, mixed $value, int $ttl = 0 ): bool { return true; }
	function delete_transient( string $key ): bool { return true; }
	// 讀取出錯時，WordPress 在這個請求裡一直當成沒有存過；giveme_late 是直接再讀一次就讀得到的，有物件快取的網站會一直記到清掉 notoptions 為止。
	$GLOBALS['giveme_unread'] = $GLOBALS['giveme_late'] = [];
	function wp_cache_delete( string $key, string $group = '' ): bool {
		if ( [ 'notoptions', 'options' ] === [ $key, $group ] ) {
			$GLOBALS['giveme_late'] = [];
		}
		return true;
	}
	function get_option( string $name, mixed $default = false ): mixed {
		if ( in_array( $name, [ ...$GLOBALS['giveme_unread'], ...$GLOBALS['giveme_late'] ], true ) ) {
			return $default;
		}
		foreach ( wpdb::$tables['wp_options'] as $row ) {
			if ( $name === $row['option_name'] ) {
				$value = @unserialize( $row['option_value'] );
				return false === $value ? $row['option_value'] : $value;
			}
		}
		return $default;
	}
	function add_option( string $name, mixed $value = '', mixed ...$args ): bool {
		if ( false !== get_option( $name ) ) {
			return false;
		}
		delete_option( $name ); // 讀不到時當成沒有這一筆，寫入會蓋過原來的值，和 WordPress 相同。
		wpdb::$tables['wp_options'][] = [ 'option_name' => $name, 'option_value' => is_array( $value ) ? serialize( $value ) : (string) $value ];
		return true;
	}
	function update_option( string $name, mixed $value, mixed ...$args ): bool { delete_option( $name ); return add_option( $name, $value ); }
	function delete_option( string $name ): bool {
		$before                     = count( wpdb::$tables['wp_options'] );
		wpdb::$tables['wp_options'] = array_values( array_filter( wpdb::$tables['wp_options'], static fn ( array $row ): bool => $name !== $row['option_name'] ) );
		return count( wpdb::$tables['wp_options'] ) < $before;
	}
	function __( string $text, string $domain = '' ): string { return $text; }
	function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( mixed $text ): string { return esc_html( $text ); }
	function esc_url( mixed $url ): string { return esc_html( $url ); }
	function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
	function esc_html_e( string $text, string $domain = '' ): void { echo esc_html( $text ); }
	function esc_attr_e( string $text, string $domain = '' ): void { echo esc_html( $text ); }
	function sanitize_html_class( string $class ): string { return $class; }
	function wp_date( string $format, ?int $timestamp = null ): string { return ( new DateTimeImmutable( '@' . ( $timestamp ?? time() ) ) )->setTimezone( wp_timezone() )->format( $format ); }
	function current_user_can( string $cap ): bool { return false; }
	function get_current_user_id(): int { return 0; }
	function is_user_logged_in(): bool { return false; }
	function wp_hash( string $data ): string { return md5( $data ); }
	function admin_url( string $path = '' ): string { return 'https://shop.example.test/wp-admin/' . $path; }
	function rest_url( string $path = '' ): string { return 'https://shop.example.test/wp-json/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_timezone(): DateTimeZone { return new DateTimeZone( 'Asia/Taipei' ); }
	function current_time( string $type ): string { return '2026-12-22 13:00:00'; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function wp_remote_retrieve_response_code( mixed $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( mixed $response ): string { return $response['body']; }
	function wp_remote_post( string $url, array $args ): array|WP_Error {
		$action                   = explode( 'action=', $url )[1];
		$GLOBALS['giveme_sent'][] = [ $action, json_decode( $args['body'], true ) ];
		return array_shift( $GLOBALS['giveme_replies'] ) ?? [ 'code' => 200, 'body' => 'cancelInvoice' === $action ? '{"success":"true"}' : '{"success":"true","code":"AB12345678","randomCode":"1234"}' ];
	}
}

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static function get_instance(): self { static $store; return $store ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed {
			return match ( $key ) { 'currency' => 'TWD', 'price_rounding' => 'ceil', default => $default };
		}
	}
}

namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState {
		public static function is_provider_enabled( string $id ): bool { return '1' === get_option( 'ys_provider_ys_giveme_enabled' ); }
		public static function is_method_enabled( string $type, string $id ): bool { return self::is_provider_enabled( 'ys_giveme' ); }
	}
}

namespace YangSheep\Ecommerce\Admin {
	final class YSOrderAdmin {
		public static function __callStatic( string $name, array $args ): bool {
			$GLOBALS['giveme_log'][] = [ $name, $args[0], $args[2]['message'] ?? '' ];
			return true;
		}
	}
}

namespace YangSheep\Ecommerce\Admin\Partials {
	final class YSAdminTextPartial { public static function render( array $args ): void { echo '[' . $args['tone'] . ']' . $args['text']; } }
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger { public static function __callStatic( string $name, array $args ): void {} }
}

namespace {
	use YangSheep\Ecommerce\Cron\YSInvoiceCron;
	use YangSheep\Ecommerce\Invoice\YSInvoiceManager;
	use YangSheep\Ecommerce\Invoice\YSInvoiceRegistry;
	use YangSheep\Ecommerce\Models\YSOrder;

	require_once $core . '/tests/Support/src-autoload.php';
	foreach ( [ 'Services/Checkout/YSCheckoutTransactionFence', 'Invoice/YSInvoiceProviderInterface', 'Invoice/YSInvoiceRegistry', 'Invoice/YSInvoiceManager', 'Invoice/YSInvoiceManualIssueMark', 'Models/YSInvoice', 'Models/YSOrder', 'Cron/YSInvoiceCron' ] as $file ) {
		if ( is_file( $core . '/src/' . $file . '.php' ) ) {
			require_once $core . '/src/' . $file . '.php';
		}
	}
	if ( $exact ) {
		require_once $core . '/src/Invoice/YSInvoiceExactEffectProviderInterface.php';
	}
	require_once YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';
	\YangSheep\GivemeEInvoice\YSGivemePlugin::instance();

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
		$ok = $expected === $actual;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) ) . "\n";
	};

	// 台北時間 2026-12-22 12:00:00 升級。
	$upgraded = 1797912000;
	// 一張 500 元、升級後 12:30 付款的訂單，發票設定是付款後自動開立、取消時自動作廢。$taxes 是商品頁的稅別（1 應稅、3 免稅）。
	$start = static function ( array $order = [], array $taxes = [ 501 => '1' ], array $settings = [], ?string $since = null ) use ( $upgraded ): void {
		$price        = 500 / count( $taxes ) . '.00';
		wpdb::$tables = [
			'wp_options'            => [
				[ 'option_name' => 'timezone_string', 'option_value' => 'Asia/Taipei' ],
				[ 'option_name' => 'ys_provider_ys_giveme_enabled', 'option_value' => '1' ],
				[ 'option_name' => 'ys_ec_giveme_settings', 'option_value' => serialize( [ 'uncode' => '12345678', 'idno' => 'demo', 'password' => 'demo-pass', 'default_tax_type' => '0' ] ) ],
				[ 'option_name' => 'ys_ec_invoice_settings', 'option_value' => serialize( $settings + [ 'mode' => 'auto', 'auto_issue_trigger' => 'paid', 'auto_issue_delay_days' => 0, 'auto_void_on_cancel' => true, 'active_provider' => 'giveme', 'max_retries' => 3 ] ) ],
				[ 'option_name' => 'ys_ec_giveme_auto_since', 'option_value' => $since ?? (string) $upgraded ],
			],
			'wp_ys_ec_orders'       => [ 78 => $order + [
				'id' => 78, 'order_number' => 'YS78', 'status' => 'processing', 'total' => '500.00', 'shipping_total' => '0.00', 'currency' => 'TWD',
				'created_at' => '2026-12-20 09:00:00', 'paid_at' => '2026-12-22 12:30:00', 'payment_detail' => '{}',
				'invoice_buyer_type' => 'personal', 'invoice_buyer_name' => '', 'billing_name' => '測試買家', 'billing_email' => 'buyer@example.test',
				'invoice_tax_id' => '', 'invoice_carrier_type' => '', 'invoice_carrier_id' => '', 'invoice_donate_code' => '',
				'payment_method' => 'ys_ec_card', 'gateway_id' => 'ys_ec_card', 'gateway_trade_no' => null,
			] ],
			'wp_ys_ec_order_items'  => array_map( static fn ( int $id ): array => [
				'id' => $id + 1000, 'order_id' => 78, 'product_id' => $id, 'variant_id' => null, 'product_title' => '商品' . $id, 'quantity' => '1', 'unit_price' => $price, 'line_total' => $price,
				'discount_apportioned' => '0.00', 'coupon_apportioned' => '0.00', 'tier_apportioned' => '0.00', 'credit_apportioned' => '0.00',
			], array_keys( $taxes ) ),
			'wp_ys_ec_products'     => array_map( static fn ( int $id, string $tax ): array => [ 'id' => $id, 'tax_type' => $tax ], array_keys( $taxes ), $taxes ),
			'wp_ys_ec_invoices'     => [],
			'wp_ys_ec_settings'     => [],
		];
		wpdb::$broken_table        = '';
		$GLOBALS['giveme_unread']  = $GLOBALS['giveme_late'] = [];
		$GLOBALS['wpdb']           = new wpdb();
		$GLOBALS['wpdb']->owner    = str_repeat( 'a', 32 );
		$GLOBALS['giveme_sent']    = [];
		$GLOBALS['giveme_replies'] = [];
		$GLOBALS['giveme_log']     = [];
		( new ReflectionProperty( YSOrder::class, 'cache_by_id' ) )->setValue( null, [] );
		YSInvoiceRegistry::reset();
		YSInvoiceRegistry::init();
	};
	$fence = static fn ( wpdb $db ): array => [
		'connection_id' => $db->cid, 'database' => 'shop', 'owner_nonce' => $db->owner, 'table_prefix' => 'wp_', 'effect_time' => '2026-12-22 13:00:00', 'effect_time_utc' => '2026-12-22 05:00:00',
		'domain_tables' => array_combine( $names = [ 'orders', 'order_items', 'products', 'product_variants', 'credits', 'coupons', 'coupon_usage', 'discounts', 'discount_usage' ], array_map( static fn ( string $name ): string => 'wp_ys_ec_' . $name, $names ) ),
		'consumer_tables' => [ 'settings' => 'wp_ys_ec_settings', 'invoices' => 'wp_ys_ec_invoices', 'options' => 'wp_options' ],
	];
	$set_status = static function ( string $status ): void {
		wpdb::$tables['wp_ys_ec_orders'][78]['status'] = $status;
		( new ReflectionProperty( YSOrder::class, 'cache_by_id' ) )->setValue( null, [] );
	};
	// 訂單換狀態時，YS CART 的事件先決定要做什麼，再交給供應商做；做不成（false）會重送，這裡最多 12 次。回傳每件事做成了沒有。
	// $now：排了一陣子才處理到時，訂單現在的狀態。
	$last  = [];
	$event = static function ( string $old, string $new, int $tries = 12, ?string $now = null ) use ( $fence, $set_status, &$last ): array|string|null {
		static $number = 0;
		$set_status( $now ?? $new );
		$db      = $GLOBALS['wpdb'];
		$failure = null;
		$intents = YSInvoiceManager::discover_order_status_invoice_intents_exact( (object) [ 'event_id' => '78:' . ++$number, 'order_id' => 78, 'old_status' => $old, 'new_status' => $new ], $db, $fence( $db ), $failure );
		if ( ! is_array( $intents ) ) {
			return $failure;
		}
		$last = $intents;
		$done = [];
		foreach ( $intents as $intent ) {
			for ( $try = 0, $ok = false; ! $ok && $try < $tries; ++$try ) {
				$worker          = new wpdb();
				$worker->owner   = str_repeat( 'b', 32 );
				$observer        = new wpdb();
				$observer->owner = str_repeat( 'c', 32 );
				$ok              = YSInvoiceManager::deliver_order_status_invoice_intent_exact( $db, $fence( $db ), $intent, $worker, $fence( $worker ), $observer, $fence( $observer ) );
			}
			$done[ $intent['action'] ] = $ok;
		}
		return $done;
	};
	// 同一件事再送一次（事件重送）。
	$again = static function () use ( &$last, $fence ): bool {
		$db              = $GLOBALS['wpdb'];
		$worker          = new wpdb();
		$worker->owner   = str_repeat( 'b', 32 );
		$observer        = new wpdb();
		$observer->owner = str_repeat( 'c', 32 );
		return YSInvoiceManager::deliver_order_status_invoice_intent_exact( $db, $fence( $db ), $last[0], $worker, $fence( $worker ), $observer, $fence( $observer ) );
	};
	$press     = static fn (): array => YSInvoiceManager::issue_for_order( 78, 'giveme' );
	$press_off = static fn (): array => YSInvoiceManager::void_invoice( (int) array_key_first( wpdb::$tables['wp_ys_ec_invoices'] ), '客戶取消', 78 );
	// 每小時的重試與每日的清理各跑 6 次。
	$cron = static function (): void {
		$GLOBALS['giveme_cron'] = true;
		for ( $i = 0; $i < 6; ++$i ) {
			YSInvoiceCron::run_status_refresh();
			YSInvoiceCron::run_pending_cleanup();
		}
		$GLOBALS['giveme_cron'] = false;
	};
	$column = static fn ( string $name ): array => array_column( wpdb::$tables['wp_ys_ec_invoices'], $name );
	$sent   = static fn (): array => array_column( $GLOBALS['giveme_sent'], 0 );
	$note   = static function (): string {
		ob_start();
		do_action( 'ys_ec_admin_order_detail_main_after_amounts', YSOrder::find( 78 ), 78, [] );
		return (string) ob_get_clean();
	};
	// 顧客的訂單頁（YS CART 的範本）。
	$customer = static function () use ( $core ): string {
		$order_id = 78;
		$order    = YSOrder::find( 78 );
		ob_start();
		include $core . '/templates/account/invoice-list.php';
		return trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) ob_get_clean() ) ) );
	};
	$private = static fn (): array => preg_match_all( '/203\.0\.113\.10|IP|白名單|帳號|密碼|字軌|Giveme|ys_exact/', $customer(), $found ) > 0 ? $found[0] : [];
	// 改一個設定；null 是刪掉。改完重新載入供應商，等於下一個請求。
	$set_option = static function ( string $name, mixed $value ): void {
		delete_option( $name );
		null === $value || add_option( $name, $value );
		YSInvoiceRegistry::reset();
		YSInvoiceRegistry::init();
	};
	$reply        = static fn ( string $body, int $code = 200 ): array => [ 'code' => $code, 'body' => $body ];
	$unclear_text = '沒有收到 Giveme 的明確回覆，這張發票可能已經開立。請先到 Giveme 後台查：已經開立，回訂單頁按「已在發票平台手動開立」；沒有開立，再按一次開立。';
	$before_text  = '這張訂單在開始自動開立之前就付款，沒有自動開立；確認沒有開過發票後再按開立。';
	$void_text    = '沒有收到 Giveme 的明確回覆，這張發票可能已經作廢。請到 Giveme 後台查，還沒作廢就直接在 Giveme 後台作廢。';
	$closed_text  = '這張訂單在升級前就取消了，發票沒有自動作廢。要作廢請按「作廢」；已經在 Giveme 後台作廢的不用再按。';
	$neutral      = '發票還沒有開立，店家會處理。';
	$unclear      = [
		'逾時'                 => new WP_Error( 'cURL error 28: Operation timed out' ),
		'HTTP 502'             => $reply( 'Bad Gateway', 502 ),
		'空回應'               => $reply( '' ),
		'不是 JSON'            => $reply( '<html>維護中</html>' ),
		'不是 UTF-8'           => $reply( "<html>\xba\xfb\xc5\x40</html>" ),
		'沒有寫成功或失敗'     => $reply( '{"msg":"processing"}' ),
		'寫成功但沒有發票號碼' => $reply( '{"success":"true"}' ),
	];
	$rejected = $reply( '{"success":"false","msg":"字軌已用完"}' );
	$ip_text  = '：網站主機的 IP（203.0.113.10）還沒有加入 Giveme 的白名單。請聯絡 Giveme 把這個 IP 加進去，再回到這張訂單按一次';
	$ip_reply = $reply( '{"msg":"IP不在白名單!IP:203.0.113.10","success":"false"}' );

	// ── L：供應商打開後的訂單頁。必填沒有填好時，可以開立的名單裡沒有 Giveme，紅字寫出缺哪幾欄；填好儲存後，下一次打開就有。──
	$listed   = static fn (): bool => isset( YSInvoiceRegistry::get_enabled()['giveme'] );
	$unfilled = static fn ( string $fields ): string => "<p class=\"ysca-field__error\" role=\"alert\">Giveme 還沒有填好：{$fields}，請到 Giveme 設定頁填寫。 <a href=\"https://shop.example.test/wp-admin/admin.php?page=ys-provider-giveme\">前往 Giveme 設定</a></p>";
	$start();
	$account = get_option( 'ys_ec_giveme_settings' );
	$check( 'L1 都填好了：名單裡有 Giveme，訂單頁沒有多出說明', [ true, '' ], [ $listed(), $note() ] );
	$set_option( 'ys_ec_giveme_settings', [ 'uncode' => '12345678' ] );
	$check( 'L2 帳號密碼沒有填：寫出缺帳號和密碼', [ false, $unfilled( '帳號、API 密碼' ) ], [ $listed(), $note() ] );
	$set_option( 'ys_ec_giveme_settings', null );
	$check( 'L3 從來沒有存過設定：三欄都寫', [ false, $unfilled( '統一編號、帳號、API 密碼' ) ], [ $listed(), $note() ] );
	$check( 'L4 顧客的訂單頁看不到', [], $private() );
	$set_option( 'ys_provider_ys_giveme_enabled', '0' );
	$check( 'L5 沒有啟用 Giveme：不寫', [ false, '' ], [ $listed(), $note() ] );
	$set_option( 'ys_ec_giveme_settings', $account );
	$set_option( 'ys_provider_ys_giveme_enabled', '1' );
	$check( 'L6 帳號密碼早就填好，只在供應商頁打開：下一次打開訂單頁就有 Giveme', [ true, false ], [ $listed(), str_contains( $note(), '還沒有填好' ) ] );
	$press();
	$set_option( 'ys_ec_giveme_settings', [] );
	$check( 'L7 已經開立的訂單：不寫', [ [ 'issued' ], '' ], [ $column( 'status' ), $note() ] );
	if ( class_exists( \YangSheep\Ecommerce\Invoice\YSInvoiceManualIssueMark::class ) ) {
		$start( [ 'payment_detail' => json_encode( [ \YangSheep\Ecommerce\Invoice\YSInvoiceManualIssueMark::META_KEY => [ 'user_id' => 1, 'at' => '2026-12-22 12:20:00' ] ] ) ] );
		$set_option( 'ys_ec_giveme_settings', [] );
		$check( 'L8 標記過已在發票平台手動開立的訂單：不寫', '', $note() );
	}
	foreach ( [ '0 元訂單' => [ 'total' => '0.00' ], '外幣訂單' => [ 'currency' => 'USD' ] ] + ( is_callable( [ YSInvoiceManager::class, 'order_status_allows_invoice_issue' ] ) ? [ '訂單已取消' => [ 'status' => 'cancelled' ] ] : [] ) as $name => $order ) {
		$start( $order );
		$set_option( 'ys_ec_giveme_settings', [] );
		$check( "L9 {$name}本來就不開立：不寫", '', $note() );
	}

	// 店家選了別家開發票，Giveme 開著但沒有填好。
	$other = new class() implements \YangSheep\Ecommerce\Invoice\YSInvoiceProviderInterface {
		public bool $enabled = true;
		public function get_id(): string { return 'other_invoice'; }
		public function get_title(): string { return '別家發票'; }
		public function is_enabled(): bool { return $this->enabled; }
		public function get_settings_fields(): array { return []; }
		public function issue_invoice( array $invoice_data ): array { return []; }
		public function void_invoice( string $invoice_number, string $reason = '' ): array { return []; }
		public function query_invoice( string $invoice_number ): array { return []; }
		public function get_carrier_types(): array { return []; }
		public function get_customer_invoice_url( string $invoice_number, array $context = [] ): array { return []; }
	};
	$start( [], [ 501 => '1' ], [ 'active_provider' => 'other_invoice' ] );
	$set_option( 'ys_ec_giveme_settings', [] );
	YSInvoiceRegistry::register( $other );
	$check( 'L10 店家選了別家、那一家能開立：不寫', [ [ 'other_invoice' ], '' ], [ array_keys( YSInvoiceRegistry::get_enabled() ), $note() ] );
	$other->enabled = false;
	$check( 'L11 那一家也不能開立：照舊寫缺哪幾欄', [ [], $unfilled( '統一編號、帳號、API 密碼' ) ], [ array_keys( YSInvoiceRegistry::get_enabled() ), $note() ] );

	if ( ! $auto ) {
		// ── H：YS CART 3.0.2 以前，或沒有自動介面 ──
		$start( [ 'paid_at' => '2026-12-22 11:00:00' ] );
		$check( 'H1 沿用原本的供應商，手動開立照舊', [ 'YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider', true ], [ get_class( YSInvoiceRegistry::get( 'giveme' ) ), $press()['success'] ] );
		$check( 'H2 訂單頁沒有多出說明', '', $note() );
		$start( [ 'status' => 'cancelled' ] );
		$set_option( 'ys_ec_giveme_auto_since', null );
		$check( 'H3 不記開始時間，也不記升級前取消的訂單', [ false, false ], [ get_option( 'ys_ec_giveme_auto_since' ), get_option( 'ys_ec_giveme_closed_before' ) ] );
		$start();
		$press();
		$GLOBALS['giveme_replies'] = [ new WP_Error( 'timed out' ) ];
		$check( 'H4 作廢逾時：請店家到 Giveme 後台查', $void_text, $press_off()['error'] );
		$start();
		$event( 'pending', 'processing' );
		$press();
		$event( 'processing', 'cancelled' );
		$check( 'H5 發票設定開著自動開立和自動作廢：付款和取消都不自動送', [ [ 'addB2C' ], [ 'issued' ] ], [ $sent(), $column( 'status' ) ] );
		$check( 'H6 設定頁請店家手動開立，並先關閉自動開立和自動作廢', $exact ? '目前請在訂單頁手動開立；發票設定的「自動開立」與「取消訂單自動作廢」請先關閉。' : '', \YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin::manual_issue_hint() );

		// 3.0.2 起，顧客的訂單頁由 YS CART 換成它自己的一句。
		$shown = version_compare( YS_ECOMMERCE_VERSION, '3.0.2', '>=' ) ? '發票開立遇到問題，店家會協助處理。' : $neutral;
		foreach ( [
			// 3.0.6 起重試要隔一段時間；這裡時間不動，排程不會再送。
			'被拒'                => [ $rejected, '字軌已用完', is_file( $core . '/src/Invoice/YSInvoiceRetryPolicy.php' ) ? 1 : 4 ],
			'主機 IP 不在白名單'  => [ $ip_reply, "Giveme 沒有接受這次開立{$ip_text}開立。", 1 ],
			'帳號密碼不正確'      => [ $reply( '{"success":"false","msg":"帳號或密碼錯誤"}' ), '統一編號、帳號或密碼不正確。請到 Giveme 設定頁改好並儲存', 1 ],
			'逾時'                => [ new WP_Error( 'timed out' ), $unclear_text, 1 ],
			'帳號密碼還沒填好'    => [ null, '還沒有填好 Giveme 的統一編號、帳號和密碼。', 0 ],
		] as $name => [ $answer, $explained, $requests ] ) {
			$start();
			$GLOBALS['giveme_replies'] = array_fill( 0, 9, $answer );
			if ( null === $answer ) {
				// 沒有送出的，YS CART 存的回應是空的 []。
				$row = [ 'order_id' => 78, 'provider' => 'giveme', 'invoice_number' => null, 'status' => 'failed', 'raw_response' => '[]', 'error_message' => $explained, 'retry_count' => 0, 'created_at' => '2026-12-22 12:31:00' ];
				$GLOBALS['wpdb']->insert( 'wp_ys_ec_invoices', $row );
				do_action( 'ys_ec_invoice_failed', 78, $GLOBALS['wpdb']->insert_id, $row );
				$result = [ 'success' => false, 'error' => $explained ];
			} else {
				$result = $press();
			}
			$check( "H7 {$name}：店家按下當下看得到原因", [ false, true ], [ $result['success'], str_contains( $result['error'], $explained ) ] );
			$check( "H8 {$name}：發票紀錄只留一句，原因寫進訂單紀錄", [ [ $neutral ], [ [ 'log_order_event', 78, true ] ] ], [ $column( 'error_message' ), array_map( static fn ( array $log ): array => [ $log[0], $log[1], str_contains( $log[2], $explained ) ], $GLOBALS['giveme_log'] ) ] );
			$check( "H9 {$name}：Giveme 的回應照樣留著", null === $answer ? [] : ( is_array( $answer ) ? json_decode( $answer['body'], true ) : [ 'success' => false, 'status' => 'network_error', 'message' => 'network: timed out' ] ), json_decode( $column( 'raw_response' )[0], true ) );
			$check( "H10 {$name}：顧客的訂單頁只看到那一句", [ true, [] ], [ str_contains( $customer(), $shown ), $private() ] );
			$cron();
			$check( "H11 {$name}：排程跑 6 次後送出的次數、發票紀錄的說明", [ $requests, [ $neutral ] ], [ count( $GLOBALS['giveme_sent'] ), array_values( array_unique( $column( 'error_message' ) ) ) ] );
			$check( "H12 {$name}：排程之後，顧客的訂單頁仍只看到那一句", [ true, [] ], [ str_contains( $customer(), $shown ), $private() ] );
			$GLOBALS['giveme_replies'] = [];
			$check( "H13 {$name}：處理好後店家再按就開立", [ true, 1 ], [ $press()['success'], count( array_keys( $column( 'status' ), 'issued', true ) ) ] );
		}

		$start();
		$account = get_option( 'ys_ec_giveme_settings' );
		$set_option( 'ys_ec_giveme_settings', [] );
		$press();
		$check( 'H15 帳號密碼是空的：不送，顧客看不到原因', [ [], [] ], [ $sent(), $private() ] );
		$set_option( 'ys_ec_giveme_settings', $account );
		$check( 'H16 填好帳號密碼後再按就開立', true, $press()['success'] );

		// 結果不明的看 Giveme 的回應，不看說明文字：重試次數沒有記滿時也不再送。
		$start();
		$GLOBALS['giveme_replies'] = [ new WP_Error( 'timed out' ) ];
		$press();
		foreach ( array_keys( wpdb::$tables['wp_ys_ec_invoices'] ) as $id ) {
			wpdb::$tables['wp_ys_ec_invoices'][ $id ]['retry_count'] = 0;
		}
		$cron();
		$check( 'H14 逾時的那一筆重試次數被歸零：排程仍不再送', [ 'addB2C' ], $sent() );
		echo "RESULT {$pass} passed, {$fail} failed\n";
		exit( $fail > 0 ? 1 : 0 );
	}
	$check( 'H6 能自動開立的 YS CART：設定頁不請店家手動開立', '', \YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin::manual_issue_hint() );

	// ── A：升級後付款 ──
	$start();
	$check( 'A1 付款後自動開立', [ [ 'issue' => true ], [ 'addB2C' ], [ 'issued' ], [ 'AB12345678' ], [ '1234' ] ], [ $event( 'pending', 'processing' ), $sent(), $column( 'status' ), $column( 'invoice_number' ), $column( 'random_code' ) ] );
	$auto = array_diff_key( $GLOBALS['giveme_sent'][0][1] ?? [], [ 'timeStamp' => 1, 'sign' => 1 ] );
	$check( 'A2 事件重送、之後訂單完成、排程：不再送', [ true, [], 1 ], [ [] === $last || $again(), $event( 'processing', 'completed' ), count( $GLOBALS['giveme_sent'] ) + (int) $cron() ] );
	$check( 'A3 已經開立後店家再按：不再送', [ true, 1 ], [ $press()['success'], count( $GLOBALS['giveme_sent'] ) ] );
	$start();
	$press();
	$check( 'A4 自動和手動送給 Giveme 的內容相同', array_diff_key( $GLOBALS['giveme_sent'][0][1], [ 'timeStamp' => 1, 'sign' => 1 ] ), $auto );
	$start( [], [ 501 => '3' ] );
	$event( 'pending', 'processing' );
	$check( 'A5 商品頁設成免稅：開成免稅', '2', $GLOBALS['giveme_sent'][0][1]['taxType'] ?? null );
	$start();
	$GLOBALS['giveme_replies'] = [ $rejected ];
	$check( 'A6 Giveme 明確說失敗：寫下原因', [ [ 'issue' => true ], [ 'failed' ], true ], [ $event( 'pending', 'processing' ), $column( 'status' ), str_contains( $column( 'error_message' )[0] ?? '', '字軌已用完' ) ] );
	$press();
	$check( 'A7 Giveme 明確說失敗：店家可以再按', [ [ 'addB2C', 'addB2C' ], [ 'failed', 'issued' ] ], [ $sent(), $column( 'status' ) ] );
	foreach ( [ '主機 IP 不在白名單' => [ $ip_reply, "Giveme 沒有接受這次開立{$ip_text}開立。" ], '其他原因' => [ $rejected, 'Giveme 沒有接受這次開立：字軌已用完' ] ] as $name => [ $answer, $explained ] ) {
		$start();
		$GLOBALS['giveme_replies'] = [ $answer ];
		$event( 'pending', 'processing' );
		$check( "A9 Giveme 拒絕自動開立（{$name}）：寫原因和下一步", true, str_contains( $column( 'error_message' )[0] ?? '', $explained ) );
		$replayed = $again();
		$cron();
		$event( 'processing', 'completed' );
		$cron();
		$check( "A10 Giveme 拒絕自動開立（{$name}）：事件重送、排程、訂單完成都不再送，也不多寫紀錄", [ true, [ 'addB2C' ], [ 'failed' ] ], [ $replayed, $sent(), $column( 'status' ) ] );
		$check( "A12 Giveme 拒絕自動開立（{$name}）：顧客的訂單頁看不到原因", [], $private() );
		$check( "A11 Giveme 拒絕自動開立（{$name}）：店家改好再按就開立", [ true, [ 'failed', 'issued' ] ], [ $press()['success'], $column( 'status' ) ] );
	}
	$start( [], [ 501 => '1' ], [ 'mode' => 'manual' ] );
	$check( 'A8 發票設定是手動開立：付款後不送', [ [], [] ], [ $event( 'pending', 'processing' ), $sent() ] );

	// ── B：沒有明確結果 ──
	foreach ( $unclear as $name => $answer ) {
		$start();
		$GLOBALS['giveme_replies'] = [ $answer ];
		$check( "B1 {$name}：請店家先到 Giveme 後台查", [ [ 'issue' => true ], [ 'failed' ], [ $unclear_text ] ], [ $event( 'pending', 'processing' ), $column( 'status' ), $column( 'error_message' ) ] );
		$replayed = [] !== $last && $again();
		$later    = $event( 'processing', 'completed' );
		$cron();
		$check( "B2 {$name}：事件重送、訂單完成、排程都不再送，也不多寫紀錄", [ true, [ 'issue' => true ], [ 'addB2C' ], [ 'failed' ] ], [ $replayed, $later, $sent(), $column( 'status' ) ] );
		$check( "B3 {$name}：店家查過再按一次才再送", [ true, [ 'failed', 'issued' ] ], [ $press()['success'], $column( 'status' ) ] );
	}

	$start();
	$GLOBALS['giveme_replies'] = [ $unclear['不是 UTF-8'] ];
	$event( 'pending', 'processing' );
	$check( 'B4 不是 UTF-8 的回應：留在發票紀錄裡，查得到', true, str_contains( $column( 'raw_response' )[0] ?? '', 'parse_error' ) );

	// ── C：手動開立留下的紀錄 ──
	foreach ( [ '逾時' => $unclear['逾時'], '寫成功但沒有發票號碼' => $unclear['寫成功但沒有發票號碼'] ] as $name => $answer ) {
		$start();
		$GLOBALS['giveme_replies'] = [ $answer ];
		$press();
		$check( "C1 手動開立{$name}後，付款與完成的自動開立都不送", [ [ 'issue' => true ], [ 'issue' => true ], 1, [ 'failed' ] ], [ $event( 'pending', 'processing' ), $event( 'processing', 'completed' ), count( $GLOBALS['giveme_sent'] ), $column( 'status' ) ] );
	}
	foreach ( [ 'pending_timeout — provider call interrupted (cleaned by cron)', 'Giveme API network_error: network: timed out', 'Giveme API parse_error: Giveme API response is not valid JSON.' ] as $old ) {
		$start();
		$GLOBALS['wpdb']->insert( 'wp_ys_ec_invoices', [ 'order_id' => 78, 'provider' => 'giveme', 'invoice_number' => null, 'status' => 'failed', 'raw_response' => '', 'error_message' => $old, 'retry_count' => 99, 'created_at' => '2026-12-22 12:31:00' ] );
		$check( "C2 之前留下「{$old}」：自動開立不送", [ [ 'issue' => true ], [], [ 'failed' ] ], [ $event( 'processing', 'completed' ), $sent(), $column( 'status' ) ] );
	}
	// YS CART 更新到 3.0.2 以前留下的紀錄，說明都是同一句，要看 Giveme 的回應。
	foreach ( [
		'逾時'     => [ '{"success":false,"status":"network_error","message":"network: timed out"}', [] ],
		'被拒'     => [ '{"success":"false","msg":"字軌已用完"}', [ 'addB2C' ] ],
		'沒有送出' => [ '[]', [ 'addB2C' ] ],
	] as $name => [ $kept, $expected ] ) {
		$start();
		$GLOBALS['wpdb']->insert( 'wp_ys_ec_invoices', [ 'order_id' => 78, 'provider' => 'giveme', 'invoice_number' => null, 'status' => 'failed', 'raw_response' => $kept, 'error_message' => $neutral, 'retry_count' => 99, 'created_at' => '2026-12-22 12:31:00' ] );
		$event( 'processing', 'completed' );
		$check( "C2 之前留下的紀錄只有一句說明，回應是{$name}：自動開立" . ( [] === $expected ? '不送' : '會送' ), $expected, $sent() );
	}
	$start();
	$GLOBALS['giveme_replies'] = [ $rejected, $unclear['逾時'] ];
	$press();
	$press();
	$cron();
	$check( 'C4 先被拒、再逾時：排程不再送，也不多寫紀錄', [ [ 'addB2C', 'addB2C' ], [ 'failed', 'failed' ] ], [ $sent(), $column( 'status' ) ] );
	$start();
	$GLOBALS['giveme_replies'] = [ $rejected ];
	$press();
	$check( 'C3 手動開立時 Giveme 明確說失敗：自動開立會送', [ [ 'issue' => true ], [ 'failed', 'issued' ] ], [ $event( 'processing', 'completed' ), $column( 'status' ) ] );

	// ── D：升級前付款 ──
	$start( [ 'paid_at' => '2026-12-22 11:59:59' ] );
	$check( 'D1 升級前付款、升級後才處理到付款事件：不送、不留發票紀錄', [ [ 'issue' => true ], [], [] ], [ $event( 'pending', 'processing' ), $sent(), $column( 'status' ) ] );
	$check( 'D2 升級前付款、升級後才完成：不送、不留發票紀錄', [ [ 'issue' => true ], [], [] ], [ $event( 'processing', 'completed' ), $sent(), $column( 'status' ) ] );
	$check( 'D3 訂單頁用灰字說明', '[muted]' . $before_text, $note() );
	$check( 'D4 店家按開立才送，開立後說明消失', [ true, [ 'addB2C' ], '' ], [ $press()['success'], $sent(), $note() ] );
	$start( [ 'paid_at' => '2026-12-22 12:00:00' ] );
	$check( 'D5 升級那一秒付款：自動開立，沒有說明', [ '', [ 'issue' => true ], [ 'issued' ] ], [ $note(), $event( 'pending', 'processing' ), $column( 'status' ) ] );
	$start( [ 'paid_at' => null ] );
	$check( 'D6 沒有付款時間、升級前成立：不送', [ [ 'issue' => true ], [], [] ], [ $event( 'pending', 'processing' ), $sent(), $column( 'status' ) ] );
	$start( [ 'paid_at' => null, 'created_at' => '2026-12-22 12:10:00' ] );
	$check( 'D7 沒有付款時間、升級後成立：自動開立', [ 'issued' ], [ $event( 'pending', 'processing' ), $column( 'status' ) ][1] );
	$start( [ 'paid_at' => null, 'created_at' => '' ] );
	$check( 'D18 看不出付款和成立時間：不送，訂單頁用灰字說明', [ [ 'issue' => true ], [], '[muted]' . $before_text ], [ $event( 'pending', 'processing' ), $sent(), $note() ] );
	$start();
	delete_option( 'ys_ec_giveme_auto_since' );
	add_option( 'ys_ec_giveme_auto_since', 0 );
	$check( 'D19 剛改回自動、還沒記到開始時間：不送', [ [ 'issue' => true ], [] ], [ $event( 'pending', 'processing' ), $sent() ] );
	$early = [ 'paid_at' => '2026-12-22 11:00:00' ];
	foreach ( [
		'發票設定是手動開立' => [ $early, [ 'mode' => 'manual' ] ],
		'訂單已取消'         => [ $early + [ 'status' => 'cancelled' ], [] ],
		'還沒付款'           => [ [ 'paid_at' => null, 'status' => 'pending' ], [] ],
		'0 元訂單'           => [ $early + [ 'total' => '0.00' ], [] ],
		'外幣訂單'           => [ $early + [ 'currency' => 'USD' ], [] ],
		'升級後付款'         => [ [], [] ],
	] as $name => [ $order, $settings ] ) {
		$start( $order, [ 501 => '1' ], $settings );
		$check( "D8 {$name}：沒有說明", '', $note() );
	}
	if ( class_exists( \YangSheep\Ecommerce\Invoice\YSInvoiceManualIssueMark::class ) ) {
		$start( $early + [ 'payment_detail' => json_encode( [ \YangSheep\Ecommerce\Invoice\YSInvoiceManualIssueMark::META_KEY => [ 'user_id' => 1, 'at' => '2026-12-22 12:20:00' ] ] ) ] );
		$check( 'D8 店家已標記手動開立：沒有說明', '', $note() );
	}
	$start( [ 'paid_at' => '2026-12-22 04:30:00', 'payment_detail' => '{"source":"woocommerce"}' ] );
	$check( 'D12 從 WooCommerce 匯入的訂單，付款時間存的是 UTC：升級後付款照樣自動開立', [ '', [ 'issue' => true ], [ 'issued' ] ], [ $note(), $event( 'pending', 'processing' ), $column( 'status' ) ] );
	$start();
	$since = static fn (): mixed => get_option( 'ys_ec_giveme_auto_since' );
	$near  = static fn ( int $from ): bool => is_numeric( $since() ) && (int) $since() >= $from && (int) $since() <= time();
	$mode  = static fn ( string $mode ): array => [ 'mode' => $mode ] + get_option( 'ys_ec_invoice_settings' );
	$set_option( 'ys_ec_invoice_settings', $mode( 'auto' ) );
	$check( 'D9 開立模式一直是自動：開始時間記過就不再改', (string) $upgraded, $since() );
	$now = time();
	$set_option( 'ys_ec_giveme_auto_since', null );
	$check( 'D10 沒記過：第一次載入時記下現在', true, $near( $now ) );
	$start();
	$set_option( 'ys_provider_ys_giveme_enabled', '0' );
	$check( 'D11 Giveme 沒有啟用：不留開始時間', '0', $since() );
	$now = time();
	$set_option( 'ys_provider_ys_giveme_enabled', '1' );
	$check( 'D13 Giveme 停用一陣子再啟用：重新記', true, $near( $now ) );

	$start();
	$set_option( 'ys_ec_invoice_settings', $mode( 'manual' ) );
	$check( 'D14 開立模式改成手動：不留開始時間，付款後不送，訂單頁沒有說明', [ '0', [], [], '' ], [ $since(), $event( 'pending', 'processing' ), $sent(), $note() ] );
	$now = time();
	$set_option( 'ys_ec_invoice_settings', $mode( 'auto' ) );
	$check( 'D15 改回自動：重新記開始時間', true, $near( $now ) );
	$check( 'D16 改回自動以前付款的訂單，完成時不送，訂單頁用灰字說明', [ [ 'issue' => true ], [], [], '[muted]' . $before_text ], [ $event( 'processing', 'completed' ), $sent(), $column( 'status' ), $note() ] );
	wpdb::$tables['wp_ys_ec_orders'][78]['paid_at'] = wp_date( 'Y-m-d H:i:s', time() + 5 );
	$check( 'D17 改回自動以後付款的訂單照常自動開立', [ [ 'issue' => true ], [ 'issued' ] ], [ $event( 'pending', 'processing' ), $column( 'status' ) ] );

	// ── E：送出前讀不到資料 ──
	foreach ( [ 'wp_options' => '設定', 'wp_ys_ec_orders' => '訂單', 'wp_ys_ec_invoices' => '發票紀錄' ] as $table => $name ) {
		$start();
		YSInvoiceRegistry::get( 'giveme' ); // 供應商已經載入。
		$db        = $GLOBALS['wpdb'];
		$directly  = static fn (): array => YSInvoiceRegistry::get( 'giveme' )->issue_invoice_effect_exact( [ 'order_id' => 78, 'total_amount' => 500, 'items' => [] ], $db, $fence( $db ) );
		wpdb::$broken_table = $table;
		$first              = $directly();
		wpdb::$broken_table = '';
		$db->owner          = str_repeat( 'd', 32 );
		$fenced             = [ 'owner_nonce' => str_repeat( 'a', 32 ) ] + $fence( $db );
		$moved              = YSInvoiceRegistry::get( 'giveme' )->issue_invoice_effect_exact( [ 'order_id' => 78, 'total_amount' => 500, 'items' => [] ], $db, $fenced );
		$check( "E1 讀不到{$name}、連線換了：這次不送，之後可以再試", [ [ 'dispatch_outcome' => 'not_attempted' ], [ 'dispatch_outcome' => 'not_attempted' ], [] ], [ $first, $moved, $sent() ] );
	}

	// ── F：作廢 ──
	$issued = static function () use ( $start, $press ): void {
		$start();
		$press();
		$GLOBALS['giveme_sent'] = [];
	};
	$issued();
	$check( 'F1 取消訂單自動作廢', [ [ 'void' => true ], [ 'cancelInvoice' ], 'AB12345678', [ 'voided' ] ], [ $event( 'processing', 'cancelled' ), $sent(), $GLOBALS['giveme_sent'][0][1]['code'] ?? null, $column( 'status' ) ] );
	$issued();
	$GLOBALS['giveme_replies'] = [ $rejected ];
	$check( 'F2 Giveme 明確說不能作廢：維持已開立', [ [ 'void' => true ], [ 'issued' ], true ], [ $event( 'processing', 'cancelled' ), $column( 'status' ), str_contains( $column( 'error_message' )[0] ?? '', 'Giveme 沒有接受這次作廢：字軌已用完' ) ] );
	$check( 'F10 Giveme 明確說不能作廢：訂單頁用紅字寫原因，顧客看不到', [ '[danger]Giveme 沒有接受這次作廢：字軌已用完', [] ], [ $note(), $private() ] );
	$check( 'F3 Giveme 明確說不能作廢：店家可以再按，作廢後說明消失', [ true, [ 'voided' ], '' ], [ $press_off()['success'], $column( 'status' ), $note() ] );
	$issued();
	$GLOBALS['giveme_replies'] = [ $ip_reply ];
	$event( 'processing', 'cancelled' );
	$check( 'F9 自動作廢時主機 IP 不在白名單：訂單頁寫原因和下一步，顧客看不到', [ "[danger]Giveme 沒有接受這次作廢{$ip_text}作廢。", [] ], [ $note(), $private() ] );
	$check( 'F11 店家改好再按就作廢，說明消失', [ true, [ 'voided' ], '' ], [ $press_off()['success'], $column( 'status' ), $note() ] );
	foreach ( array_diff_key( $unclear, [ '寫成功但沒有發票號碼' => 1 ] ) as $name => $answer ) {
		$issued();
		$GLOBALS['giveme_replies'] = [ $answer ];
		$check( "F4 自動作廢{$name}：維持已開立", [ [ 'void' => true ], [ 'issued' ] ], [ $event( 'processing', 'cancelled' ), $column( 'status' ) ] );
		$check( "F12 自動作廢{$name}：訂單頁請店家到 Giveme 後台查，顧客看不到", [ '[danger]' . $void_text, [] ], [ $note(), $private() ] );
		$replayed = [] !== $last && $again();
		$event( 'cancelled', 'refunded', 1 );
		$result = $press_off();
		$check( "F5 自動作廢{$name}：重送、之後退款、店家再按都不送，請店家到平台查", [ true, [ 'cancelInvoice' ], false, true ], [ $replayed, $sent(), $result['success'], str_contains( $result['error'], '平台' ) || str_contains( $result['error'], '人工確認' ) || str_contains( $result['error'], '等待' ) ] );
		$issued();
		$GLOBALS['giveme_replies'] = [ $answer ];
		$result                    = $press_off();
		$event( 'processing', 'cancelled', 1 );
		$check( "F6 手動作廢{$name}：不說平台拒絕，之後取消訂單也不再送", [ 'void_indeterminate', false, [ 'cancelInvoice' ], [ 'issued' ] ], [ $result['error_code'] ?? null, str_contains( $result['error'], '拒絕' ), $sent(), $column( 'status' ) ] );
	}
	$issued();
	$db                 = $GLOBALS['wpdb'];
	wpdb::$broken_table = 'wp_options';
	$check( 'F7 讀不到設定：這次不送作廢', [ [ 'dispatch_outcome' => 'not_attempted' ], [] ], [ YSInvoiceRegistry::get( 'giveme' )->void_invoice_effect_exact( 'AB12345678', '訂單取消', $db, $fence( $db ) ), $sent() ] );
	$issued();
	$event( 'processing', 'refunded' );
	$set_status( 'pending' );
	$check( 'F13 退款作廢後重新付款：再自動開立一張', [ [ 'issue' => true ], [ 'voided', 'issued' ] ], [ $event( 'pending', 'processing' ), $column( 'status' ) ] );
	$issued();
	delete_option( 'ys_ec_giveme_closed_before' );
	$check( 'F14 還沒記下升級前取消的訂單：試過都不送，訂單頁說可以再按一次', [ [ 'void' => false ], [], '[danger]作廢沒有送出，可以再按一次作廢。' ], [ $event( 'processing', 'cancelled' ), $sent(), $note() ] );
	$start( [], [ 501 => '1' ], [ 'auto_void_on_cancel' => false ] );
	$press();
	$check( 'F8 沒有開「取消訂單自動作廢」：不送', [ [], [ 'addB2C' ] ], [ $event( 'processing', 'cancelled' ), $sent() ] );

	// ── K：升級前就取消或退款 ──
	$closed = static fn (): mixed => get_option( 'ys_ec_giveme_closed_before' );
	// 手動開立一張、訂單變成 $status 之後才升級；升級前的那件事升級後才處理到。
	$closed_first = static function ( string $status ) use ( $issued, $set_status, $set_option ): void {
		$issued();
		$set_status( $status );
		$set_option( 'ys_ec_giveme_closed_before', null );
	};
	$closed_first( 'cancelled' );
	$kept = json_decode( $column( 'raw_response' )[0], true );
	$check( 'K1 升級時記下訂單已取消、還是已開立的發票', [ $column( 'id' )[0] => 'cancelled' ], $closed() );
	$check( 'K2 還沒處理到那件事時，訂單頁就用灰字說明', '[muted]' . $closed_text, $note() );
	$check( 'K3 升級前取消：不送、這件事收掉、維持已開立、開立時的回應還在', [ [ 'void' => true ], [], [ 'issued' ], $kept ], [ $event( 'processing', 'cancelled' ), $sent(), $column( 'status' ), json_decode( $column( 'raw_response' )[0], true ) ] );
	$check( 'K4 升級前取消：重送也不送，訂單頁用灰字說明，顧客看不到', [ true, [], '[muted]' . $closed_text, [] ], [ $again(), $sent(), $note(), $private() ] );
	$GLOBALS['giveme_replies'] = [ $rejected ];
	$press_off();
	$check( 'K5 店家按作廢被拒：改寫被拒的原因', '[danger]Giveme 沒有接受這次作廢：字軌已用完', $note() );
	$check( 'K6 店家可以按作廢，作廢後說明消失', [ true, [ 'voided' ], '' ], [ $press_off()['success'], $column( 'status' ), $note() ] );
	$closed_first( 'refunded' );
	$check( 'K7 升級前退款：不送，說明寫退款', [ [ 'void' => true ], [], '[muted]' . str_replace( '取消', '退款', $closed_text ) ], [ $event( 'processing', 'refunded' ), $sent(), $note() ] );
	$closed_first( 'cancelled' );
	$event( 'processing', 'cancelled' );
	$check( 'K8 升級前取消、升級後退款：照常作廢', [ [ 'void' => true ], [ 'cancelInvoice' ], [ 'voided' ], '' ], [ $event( 'cancelled', 'refunded' ), $sent(), $column( 'status' ), $note() ] );
	$issued();
	$check( 'K9 升級時還沒取消：沒有記下', [], $closed() );
	$set_status( 'cancelled' );
	$set_option( 'ys_ec_giveme_auto_since', null );
	$check( 'K10 升級後才取消：不補記，照常作廢', [ [], '', [ 'void' => true ], [ 'cancelInvoice' ] ], [ $closed(), $note(), $event( 'processing', 'cancelled' ), $sent() ] );
	foreach ( [ 'unread' => '讀不到', 'late' => '剛才讀不到、再讀一次讀得到' ] as $how => $name ) {
		$issued();
		$set_status( 'cancelled' );
		$GLOBALS[ 'giveme_' . $how ] = [ 'ys_ec_giveme_closed_before' ];
		YSInvoiceRegistry::reset();
		YSInvoiceRegistry::init();
		$GLOBALS['giveme_unread'] = [];
		$row = array_column( wpdb::$tables['wp_options'], 'option_value', 'option_name' )['ys_ec_giveme_closed_before'] ?? null;
		$check( "K28 升級後才取消，有一次{$name}那份清單：不重記，照常作廢", [ 'a:0:{}', [ 'void' => true ], [ 'cancelInvoice' ], [ 'voided' ] ], [ $row, $event( 'processing', 'cancelled' ), $sent(), $column( 'status' ) ] );
	}
	$closed_first( 'cancelled' );
	$press_off();
	$set_option( 'ys_ec_giveme_closed_before', null );
	$check( 'K11 升級前取消而且已經作廢：不用記', [], $closed() );
	$issued();
	$set_status( 'cancelled' );
	wpdb::$broken_table = 'wp_ys_ec_invoices';
	$set_option( 'ys_ec_giveme_closed_before', null );
	wpdb::$broken_table = '';
	$db                 = $GLOBALS['wpdb'];
	$check( 'K12 升級時讀不到發票紀錄：先不記，這次也不送作廢', [ false, [ 'dispatch_outcome' => 'not_attempted' ], [] ], [ $closed(), YSInvoiceRegistry::get( 'giveme' )->void_invoice_effect_exact( 'AB12345678', '訂單狀態變更為 cancelled', $db, $fence( $db ) ), $sent() ] );
	YSInvoiceRegistry::reset();
	YSInvoiceRegistry::init();
	$check( 'K13 下一次讀得到就補記', [ $column( 'id' )[0] => 'cancelled' ], $closed() );
	$closed_first( 'cancelled' );
	$set_option( 'ys_ec_invoice_settings', $mode( 'manual' ) );
	$check( 'K14 開立模式是手動：一樣不送、用灰字說明', [ [ 'void' => true ], [], '[muted]' . $closed_text ], [ $event( 'processing', 'cancelled' ), $sent(), $note() ] );
	$closed_first( 'cancelled' );
	$set_status( 'processing' );
	$check( 'K15 升級前取消、升級後恢復處理：沒有說明', '', $note() );
	$closed_first( 'cancelled' );
	wpdb::$tables['wp_ys_ec_invoices'][ array_key_first( wpdb::$tables['wp_ys_ec_invoices'] ) ]['provider'] = 'other';
	$check( 'K16 發票是別家開的：沒有說明', '', $note() );
	// 升級前取消、升級前又恢復處理，取消那件事升級後才處理到。
	$closed_first( 'processing' );
	$kept = json_decode( $column( 'raw_response' )[0], true );
	$check( 'K17 處理到取消時訂單已經恢復：不送、這件事收掉、維持已開立、開立時的回應還在', [ [ 'void' => true ], [], [ 'issued' ], $kept ], [ $event( 'processing', 'cancelled', 12, 'processing' ), $sent(), $column( 'status' ), json_decode( $column( 'raw_response' )[0], true ) ] );
	$check( 'K18 處理到取消時訂單已經恢復：訂單頁用灰字說明，顧客看不到', [ '[muted]處理自動作廢時，訂單已經恢復，發票沒有作廢。要作廢請按「作廢」。', [] ], [ $note(), $private() ] );
	$check( 'K19 恢復以後又取消：照常作廢', [ [ 'void' => true ], [ 'cancelInvoice' ], [ 'voided' ], '' ], [ $event( 'processing', 'cancelled' ), $sent(), $column( 'status' ), $note() ] );
	$closed_first( 'refunded' );
	$check( 'K20 升級前取消再退款，兩件事升級後才處理到：都不送，說明寫退款', [ [ 'void' => true ], [ 'void' => true ], [], [ 'issued' ], '[muted]' . str_replace( '取消', '退款', $closed_text ) ], [ $event( 'processing', 'cancelled', 12, 'refunded' ), $event( 'cancelled', 'refunded' ), $sent(), $column( 'status' ), $note() ] );
	$closed_first( 'cancelled' );
	$press_off();
	wpdb::$tables['wp_ys_ec_invoices'][ array_key_first( wpdb::$tables['wp_ys_ec_invoices'] ) ]['invoice_number'] = 'AB00000001'; // 假回應每次都給同一個號碼，舊的那張換掉。
	$set_status( 'pending' );
	$event( 'pending', 'processing' );
	$GLOBALS['giveme_sent'] = [];
	$check( 'K21 升級前取消並作廢、重新付款開了新的一張，升級後再取消：新的那張照常作廢', [ [ 'void' => true ], [ 'cancelInvoice' ], [ 'voided', 'voided' ], '' ], [ $event( 'processing', 'cancelled' ), $sent(), $column( 'status' ), $note() ] );
	$issued();
	$set_status( 'cancelled' );
	YSInvoiceRegistry::get( 'giveme' ); // 供應商已經載入。
	$db                 = $GLOBALS['wpdb'];
	$directly           = static fn (): array => YSInvoiceRegistry::get( 'giveme' )->void_invoice_effect_exact( 'AB12345678', '開立時訂單已取消或退款，自動作廢', $db, $fence( $db ) );
	wpdb::$broken_table = 'wp_ys_ec_orders';
	$first              = $directly();
	wpdb::$broken_table = '';
	$check( 'K22 作廢時讀不到訂單：這次不送，之後可以再試', [ [ 'dispatch_outcome' => 'not_attempted' ], [] ], [ $first, $sent() ] );
	$set_status( 'timeout' );
	$check( 'K23 訂單逾時：照常作廢', [ 'confirmed', [ 'cancelInvoice' ] ], [ $directly()['dispatch_outcome'], $sent() ] );
	// 垃圾桶也是一種訂單狀態，要先取消、退款、逾時或付款失敗才能移進去，所以不是恢復處理。
	$issued();
	$check( 'K24 升級後取消，處理到時已經移到垃圾桶：照常作廢', [ [ 'void' => true ], [ 'cancelInvoice' ], [ 'voided' ], '' ], [ $event( 'processing', 'cancelled', 12, 'trash' ), $sent(), $column( 'status' ), $note() ] );
	$closed_first( 'cancelled' );
	$set_status( 'trash' );
	$check( 'K25 升級前取消、升級後移到垃圾桶：還沒處理到那件事時，訂單頁就用灰字說明', '[muted]' . $closed_text, $note() );
	$check( 'K26 升級前取消、升級後移到垃圾桶：不送，說明不變', [ [ 'void' => true ], [], [ 'issued' ], '[muted]' . $closed_text ], [ $event( 'processing', 'cancelled', 12, 'trash' ), $sent(), $column( 'status' ), $note() ] );
	$closed_first( 'trash' );
	$check( 'K27 升級前就移到垃圾桶：不送，說明寫移到垃圾桶', [ [ 'void' => true ], [], [ 'issued' ], '[muted]' . str_replace( '取消', '移到垃圾桶', $closed_text ) ], [ $event( 'processing', 'cancelled', 12, 'trash' ), $sent(), $column( 'status' ), $note() ] );

	// ── G：課稅別不只一種 ──
	$start( [], [ 501 => '1', 502 => '3' ] );
	$check( 'G1 應稅加免稅：不送出，寫原因', [ [ 'issue' => true ], [], [ 'failed' ], true ], [ $event( 'pending', 'processing' ), $sent(), $column( 'status' ), str_contains( $column( 'error_message' )[0] ?? '', '一張發票只能有一種課稅別' ) ] );
	$cron();
	$check( 'G2 排程不重試', [ [], [ 'failed' ] ], [ $sent(), $column( 'status' ) ] );

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
