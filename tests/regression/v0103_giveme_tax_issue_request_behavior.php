<?php
/**
 * 課稅別從設定頁到開立請求：用真的存檔流程存下課稅別，再用 YS CART 真的手動開立流程開一張單，核對送給 Giveme 的內容。
 *
 *   A  應稅、零稅率、免稅各一組，個人、手機條碼、捐贈、公司統編都核對課稅別代號、銷售額欄位與稅額。
 *   B  商品頁設成零稅率或免稅的商品照商品頁（YS CART 的 2、3 對到 Giveme 的 1、2），其他商品、運費照「預設課稅別」；
 *      算出來有兩種以上課稅別的訂單不送出，說明差在哪裡、店家可以怎麼處理。
 *   C  沒有提供商品稅別的 YS CART 照舊整張用設定；提供收件國家時，海外訂單用海外那一格。
 *
 * 不連資料庫、不上網：訂單、發票列、供應商註冊表、HTTP 是替身；組發票資料的是真的 YSInvoiceManager。
 *
 * Run: php -n -d extension=mbstring tests/regression/v0103_giveme_tax_issue_request_behavior.php <YS CART 3.0.4 以上的匯出夾>
 */

declare( strict_types=1 );

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_ECOMMERCE_VERSION', '3.0.5.1' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );
	define( 'YS_GIVEME_EINVOICE_BASENAME', 'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php' );

	$core = $argv[1] ?? '';
	if ( '' === $core || ! is_file( $core . '/src/Invoice/YSInvoiceManager.php' ) || ! function_exists( 'mb_strlen' ) ) {
		fwrite( STDERR, "HOST_GATE: usage: php -n -d extension=mbstring v0103_giveme_tax_issue_request_behavior.php <core export>\n" );
		exit( 2 );
	}

	final class GivemeTestRedirect extends RuntimeException {}
	final class WP_Error {
		public function __construct( private string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}

	/** 店家設定替身：新台幣、無條件進位。 */
	final class GivemeTestStore {
		public static function get_instance(): self { static $store; return $store ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed {
			return match ( $key ) { 'currency' => 'TWD', 'price_rounding' => 'ceil', default => $default };
		}
	}
	class_alias( GivemeTestStore::class, 'YangSheep\Ecommerce\YSEcommerce' );

	/** 資料庫替身：開立鎖與商品稅別。 */
	final class GivemeTestWpdb {
		public string $prefix = 'wp_';
		public string $last_error = '';
		/** @var array<int,string> */
		public array $product_taxes = [];
		public bool $tax_read_fails = false;
		public function prepare( string $sql, mixed ...$args ): string {
			foreach ( $args as $arg ) {
				$sql = (string) preg_replace( '/%[dsf]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $sql, 1 );
			}
			return $sql;
		}
		public function get_var( string $sql ): mixed { return str_contains( $sql, 'GET_LOCK' ) ? '1' : null; }
		public function get_row( string $sql ): ?object { return null; }
		public function query( string $sql ): int { return 1; }
		public function get_results( string $sql ): array {
			$this->last_error = '';
			if ( ! str_contains( $sql, 'FROM wp_ys_ec_products' ) || ! preg_match( '/\bid\s+IN\s*\(([^)]+)\)/i', $sql, $match ) ) {
				return [];
			}
			if ( $this->tax_read_fails ) {
				$this->last_error = 'synthetic read failure';
				return [];
			}
			$rows = [];
			foreach ( array_map( 'intval', explode( ',', $match[1] ) ) as $id ) {
				if ( isset( $this->product_taxes[ $id ] ) ) {
					$rows[] = (object) [ 'id' => (string) $id, 'tax_type' => $this->product_taxes[ $id ] ];
				}
			}
			return $rows;
		}
	}

	$GLOBALS['giveme_options'] = [];
	$GLOBALS['giveme_http']    = [];
	function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['giveme_options'][ $key ] ?? $default; }
	function update_option( string $key, mixed $value, mixed $autoload = null ): bool { $GLOBALS['giveme_options'][ $key ] = $value; return true; }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function check_admin_referer( string $action ): void {}
	function current_user_can( string $cap ): bool { return true; }
	function admin_url( string $path ): string { return '/wp-admin/' . $path; }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_redirect( string $url ): never { throw new GivemeTestRedirect( $url ); }
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
	function do_action( string $hook, mixed ...$args ): void {}
	function __( string $text, string $domain = '' ): string { return $text; }
	function sanitize_text_field( string $text ): string { return trim( strip_tags( $text ) ); }
	function sanitize_textarea_field( string $text ): string { return trim( strip_tags( $text ) ); }
	function sanitize_key( string $key ): string { return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ); }
	function wp_doing_cron(): bool { return false; }
	function current_time( string $type ): string { return '2026-12-22 12:00:00'; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function wp_remote_retrieve_response_code( mixed $response ): int { return (int) ( $response['response']['code'] ?? 0 ); }
	function wp_remote_retrieve_body( mixed $response ): string { return (string) ( $response['body'] ?? '' ); }
	function wp_remote_post( string $url, array $args ): array {
		$GLOBALS['giveme_http'][] = [ 'url' => $url, 'body' => json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR ) ];
		return [ 'response' => [ 'code' => 200 ], 'body' => '{"success":"true","code":"AB12345678","randomCode":"1234"}' ];
	}
}

namespace YangSheep\Ecommerce\Models {
	final class YSOrder {
		public static ?object $order = null;
		/** @var list<object> */
		public static array $items = [];
		public static function find( int $id ): ?object { return self::$order; }
		public static function get_items( int $order_id ): array { return self::$items; }
	}
	final class YSInvoice {
		/** @var array<string,mixed> */
		public static array $row = [];
		public static function find_active_for_order( int $order_id ): ?object { return null; }
		public static function find_pending_for_order( int $order_id ): ?object { return null; }
		public static function find_by_order( int $order_id ): array { return []; }
		public static function create( array $data ): int { self::$row = $data; return 1; }
		public static function update( int $id, array $data ): bool { self::$row = array_merge( self::$row, $data ); return true; }
	}
}

namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState { public static function set_provider_enabled( string $id, bool $enabled, ?array $manifest = null ): bool { return true; } }
}

namespace YangSheep\Ecommerce\Admin {
	final class YSOrderAdmin { public static function log_order_event( mixed ...$args ): void {} }
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger { public static function __callStatic( string $name, array $args ): void {} }
}

namespace YangSheep\Ecommerce\Invoice {
	final class YSInvoiceRegistry {
		public static ?object $provider = null;
		public static function get( string $id ): ?object { return self::$provider; }
		public static function get_active(): ?object { return self::$provider; }
		public static function get_active_for_order( int $order_id ): ?object { return self::$provider; }
		public static function is_operable( string $id ): bool { return true; }
	}
}

namespace {
	use YangSheep\Ecommerce\Invoice\YSInvoiceManager;
	use YangSheep\Ecommerce\Invoice\YSInvoiceRegistry;
	use YangSheep\Ecommerce\Models\YSInvoice;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin;
	use YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider;

	require_once $core . '/tests/Support/src-autoload.php';
	foreach ( [ 'Services/Order/YSOrderAmountDisplay', 'Services/Checkout/YSCheckoutTransactionFence', 'Invoice/YSInvoiceProviderInterface', 'Invoice/YSInvoiceExactEffectProviderInterface', 'Invoice/YSInvoiceManager' ] as $file ) {
		require_once $core . '/src/' . $file . '.php';
	}
	require_once YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
		$ok = $expected === $actual;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};

	// 店家在設定頁選課稅別並儲存（真的存檔流程）。
	$save = static function ( string $default_tax, string $oversea_tax = '1' ): void {
		$_POST = [
			YSGivemeAdmin::OPTION_ENABLED => '1', 'uncode' => '12345678', 'idno' => 'demo', 'password' => 'demo-pass',
			'default_tax_type' => $default_tax, 'oversea_tax_type' => $oversea_tax,
			'enable_member_carrier' => '1', 'enable_mobile_carrier' => '1', 'enable_cdc_carrier' => '1', 'enable_donate' => '1',
		];
		try {
			YSGivemeAdmin::handle_save();
		} catch ( GivemeTestRedirect ) {
		}
	};

	$row = static fn ( int $product_id, string $title, string $amount, string $coupon = '0.00' ): object => (object) [
		'id' => (string) ( $product_id + 1000 ), 'order_id' => '7801', 'product_id' => (string) $product_id, 'variant_id' => null,
		'product_title' => $title, 'quantity' => '1', 'unit_price' => $amount, 'line_total' => $amount,
		'discount_apportioned' => '0.00', 'coupon_apportioned' => $coupon, 'tier_apportioned' => '0.00', 'credit_apportioned' => '0.00',
	];
	$order = static fn ( string $total, string $shipping, array $extra = [] ): object => (object) array_merge( [
		'id' => '7801', 'order_number' => 'YS7801', 'status' => 'processing', 'total' => $total, 'shipping_total' => $shipping, 'currency' => 'TWD',
		'invoice_buyer_type' => 'personal', 'invoice_buyer_name' => '', 'billing_name' => '測試買家', 'orderer_name' => null,
		'billing_email' => 'buyer@example.test', 'orderer_email' => null, 'invoice_tax_id' => '', 'invoice_carrier_type' => '',
		'invoice_carrier_id' => '', 'invoice_donate_code' => '', 'payment_method' => 'ys_ec_cod', 'gateway_id' => 'ys_ec_cod',
		'gateway_trade_no' => null, 'paid_at' => null, 'payment_detail' => null,
	], $extra );

	// 後台按「手動開立發票」（真的 YSInvoiceManager::issue_for_order()）。
	$issue = static function ( object $o, array $items, array $product_taxes, bool $tax_read_fails = false ): array {
		$db                     = new GivemeTestWpdb();
		$db->product_taxes      = $product_taxes;
		$db->tax_read_fails     = $tax_read_fails;
		$GLOBALS['wpdb']        = $db;
		$GLOBALS['giveme_http'] = [];
		YSOrder::$order         = $o;
		YSOrder::$items         = $items;
		YSInvoice::$row         = [];
		YSInvoiceRegistry::$provider = new YSGivemeInvoiceProvider();
		$result = YSInvoiceManager::issue_for_order( 7801, YSGivemeInvoiceProvider::ID );
		return [ 'result' => $result, 'http' => $GLOBALS['giveme_http'], 'row' => YSInvoice::$row ];
	};
	// 送給 Giveme 的稅相關內容。
	$tax_view = static function ( array $issued ): array {
		if ( 1 !== count( $issued['http'] ) ) {
			return [ 'requests' => count( $issued['http'] ), 'error' => $issued['result']['error'] ?? null ];
		}
		$body = $issued['http'][0]['body'];
		return [
			'action' => (string) parse_url( $issued['http'][0]['url'], PHP_URL_QUERY ),
			'tax'    => $body['taxType'] ?? null,
			'amount' => array_intersect_key( $body, array_flip( [ 'amount', 'totalFee', 'sales', 'zeroAmount', 'freeAmount' ] ) ),
			'items'  => array_map( static fn ( array $item ): array => [ $item['name'], $item['money'] * $item['number'], $item['tax_type'] ], $body['items'] ),
		];
	};
	$expected = static fn ( string $action, string $tax, array $amount, array $items ): array => [
		'action' => 'action=' . $action, 'tax' => $tax, 'amount' => $amount, 'items' => array_map( static fn ( array $item ): array => [ $item[0], $item[1], $tax ], $items ),
	];

	$shirt = [ $row( 501, '棉質上衣', '500.00' ) ];
	$goods = [ [ '棉質上衣', 500 ], [ '運費', 60 ] ];
	$plain = [ 501 => '1' ];

	// ── A：三種課稅別各從設定頁走到開立請求 ──
	$settings = [
		'0' => [ '應稅', [ 'amount' => '27', 'totalFee' => '560', 'sales' => '533' ], [ 'amount' => '27', 'totalFee' => '560', 'sales' => '533' ] ],
		'1' => [ '零稅率', [ 'amount' => '0', 'totalFee' => '560', 'zeroAmount' => '560' ], [ 'amount' => '0', 'totalFee' => '560', 'sales' => '560' ] ],
		'2' => [ '免稅', [ 'amount' => '0', 'totalFee' => '560', 'freeAmount' => '560' ], [ 'amount' => '0', 'totalFee' => '560', 'sales' => '560' ] ],
	];
	foreach ( $settings as $tax => [ $name, $personal, $company ] ) {
		$tax = (string) $tax;
		$save( $tax );
		$check( "A{$tax} 設定存成「{$name}」", $tax, $GLOBALS['giveme_options'][ YSGivemeAdmin::OPTION_SETTINGS ]['default_tax_type'] ?? null );
		$r = $issue( $order( '560.00', '60.00' ), $shirt, $plain );
		$check( "A{$tax} {$name}、個人發票：課稅別、銷售額欄位、稅額", $expected( 'addB2C', $tax, $personal, $goods ), $tax_view( $r ) );
		$check( "A{$tax} {$name}、個人發票：YS CART 記成已開立", [ true, 'issued', 'AB12345678', '1234' ], [ $r['result']['success'], $r['row']['status'], $r['row']['invoice_number'], $r['row']['random_code'] ] );
		$r = $issue( $order( '560.00', '60.00', [ 'invoice_carrier_type' => 'mobile', 'invoice_carrier_id' => '/ABCD123' ] ), $shirt, $plain );
		$check( "A{$tax} {$name}、手機條碼", [ $expected( 'addB2C', $tax, $personal, $goods ), '/ABCD123', '0' ], [ $tax_view( $r ), $r['http'][0]['body']['phone'] ?? null, $r['http'][0]['body']['state'] ?? null ] );
		$r = $issue( $order( '560.00', '60.00', [ 'invoice_carrier_type' => 'donate', 'invoice_donate_code' => '919' ] ), $shirt, $plain );
		$check( "A{$tax} {$name}、捐贈", [ $expected( 'addB2C', $tax, $personal, $goods ), '919', '1' ], [ $tax_view( $r ), $r['http'][0]['body']['donationCode'] ?? null, $r['http'][0]['body']['state'] ?? null ] );
		$r = $issue( $order( '560.00', '60.00', [ 'invoice_buyer_type' => 'company', 'invoice_tax_id' => '24549210', 'invoice_buyer_name' => '測試公司' ] ), $shirt, $plain );
		$check( "A{$tax} {$name}、公司統編", [ $expected( 'addB2B', $tax, $company, $goods ), '24549210' ], [ $tax_view( $r ), $r['http'][0]['body']['phone'] ?? null ] );
	}

	// ── B：商品頁的稅別 ──
	$book    = [ $row( 502, '童書', '500.00' ) ];
	$pair    = [ $row( 501, '棉質上衣', '300.00' ), $row( 502, '童書', '200.00' ) ];
	$free    = [ 'amount' => '0', 'totalFee' => '500', 'freeAmount' => '500' ];
	$zero    = [ 'amount' => '0', 'totalFee' => '500', 'zeroAmount' => '500' ];
	$refused = static function ( array $issued, array $names ) use ( $check ): array {
		$error = (string) ( $issued['result']['error'] ?? '' );
		return [ count( $issued['http'] ), $issued['result']['success'] ?? null, $issued['row']['status'] ?? null, $issued['row']['error_message'] ?? null ]
			=== [ 0, false, 'failed', $error ]
			&& [] === array_filter( [ '所以沒有送出', '請到 Giveme 後台分開開立', '「已在發票平台手動開立」', '「預設課稅別」', ...$names ], static fn ( string $text ): bool => ! str_contains( $error, $text ) )
			&& ! str_contains( $error, 'payload' )
			? [ 'refused' ] : [ 'requests' => count( $issued['http'] ), 'result' => $issued['result'], 'row' => $issued['row'] ];
	};
	$save( '0' );
	$check( 'B1 預設應稅、商品頁免稅、沒有運費：整張免稅', $expected( 'addB2C', '2', $free, [ [ '童書', 500 ] ] ), $tax_view( $issue( $order( '500.00', '0.00' ), $book, [ 502 => '3' ] ) ) );
	$check( 'B2 預設應稅、商品頁零稅率、沒有運費：整張零稅率', $expected( 'addB2C', '1', $zero, [ [ '童書', 500 ] ] ), $tax_view( $issue( $order( '500.00', '0.00' ), $book, [ 502 => '2' ] ) ) );
	$check( 'B3 預設應稅、商品頁免稅、公司統編：整張免稅', $expected( 'addB2B', '2', [ 'amount' => '0', 'totalFee' => '500', 'sales' => '500' ], [ [ '童書', 500 ] ] ),
		$tax_view( $issue( $order( '500.00', '0.00', [ 'invoice_buyer_type' => 'company', 'invoice_tax_id' => '24549210' ] ), $book, [ 502 => '3' ] ) ) );
	$check( 'B4 預設應稅、免稅商品加運費：不送出，說明運費差在哪裡、怎麼改設定', [ 'refused' ], $refused( $issue( $order( '560.00', '60.00' ), $book, [ 502 => '3' ] ), [ '商品是免稅，運費或手續費是應稅', '如果店裡只賣免稅商品', '改成免稅' ] ) );
	$check( 'B4a 預設應稅、零稅率商品加運費', [ 'refused' ], $refused( $issue( $order( '560.00', '60.00' ), $book, [ 502 => '2' ] ), [ '商品是零稅率，運費或手續費是應稅', '改成零稅率' ] ) );
	$check( 'B5 預設應稅、應稅加免稅商品：不送出，說明是商品不同', [ 'refused' ], $refused( $issue( $order( '500.00', '0.00' ), $pair, [ 501 => '1', 502 => '3' ] ), [ '這張訂單的商品有應稅、免稅' ] ) );
	$check( 'B5a 應稅加免稅商品再加運費：說明仍是商品不同', [ 'refused' ], $refused( $issue( $order( '560.00', '60.00' ), $pair, [ 501 => '1', 502 => '3' ] ), [ '這張訂單的商品有應稅、免稅' ] ) );
	$check( 'B6 零稅率加免稅商品：不送出', [ 'refused' ], $refused( $issue( $order( '500.00', '0.00' ), $pair, [ 501 => '2', 502 => '3' ] ), [ '這張訂單的商品有零稅率、免稅' ] ) );
	$check( 'B7 進位差跟著免稅商品：整張免稅', $expected( 'addB2C', '2', [ 'amount' => '0', 'totalFee' => '501', 'freeAmount' => '501' ], [ [ '童書', 500 ], [ '進位差', 1 ] ] ),
		$tax_view( $issue( $order( '500.49', '0.00' ), [ $row( 502, '童書', '500.49' ) ], [ 502 => '3' ] ) ) );
	$check( 'B8 0 元免稅贈品不影響應稅商品', $expected( 'addB2C', '0', [ 'amount' => '24', 'totalFee' => '500', 'sales' => '476' ], [ [ '棉質上衣', 500 ] ] ),
		$tax_view( $issue( $order( '500.00', '0.00' ), [ ...$shirt, $row( 502, '贈品', '0.00' ) ], [ 501 => '1', 502 => '3' ] ) ) );
	$check( 'B9 折扣後的免稅商品：金額照折後、整張免稅', $expected( 'addB2C', '2', [ 'amount' => '0', 'totalFee' => '410', 'freeAmount' => '410' ], [ [ '童書', 410 ] ] ),
		$tax_view( $issue( $order( '410.00', '0.00' ), [ $row( 502, '童書', '500.00', '90.00' ) ], [ 502 => '3' ] ) ) );
	$check( 'B10 商品已刪除、讀不到稅別：照預設課稅別', $expected( 'addB2C', '0', [ 'amount' => '27', 'totalFee' => '560', 'sales' => '533' ], $goods ), $tax_view( $issue( $order( '560.00', '60.00' ), $shirt, [] ) ) );
	$r = $issue( $order( '500.00', '0.00' ), $book, [ 502 => '3' ], true );
	$check( 'B11 讀商品稅別時資料庫出錯：不送出', [ 0, false ], [ count( $r['http'] ), $r['result']['success'] ] );
	$save( '2' );
	$check( 'B12 預設免稅、免稅商品加運費：整張免稅', $expected( 'addB2C', '2', [ 'amount' => '0', 'totalFee' => '560', 'freeAmount' => '560' ], [ [ '童書', 500 ], [ '運費', 60 ] ] ),
		$tax_view( $issue( $order( '560.00', '60.00' ), $book, [ 502 => '3' ] ) ) );
	$check( 'B13 預設免稅、商品頁沒改稅別：整張免稅', $expected( 'addB2C', '2', [ 'amount' => '0', 'totalFee' => '560', 'freeAmount' => '560' ], $goods ), $tax_view( $issue( $order( '560.00', '60.00' ), $shirt, $plain ) ) );

	// ── C：沒有提供商品稅別的 YS CART、收件國家 ──
	$direct = static function ( array $extra ) use ( $tax_view ): array {
		$GLOBALS['giveme_http'] = [];
		$result = ( new YSGivemeInvoiceProvider() )->issue_invoice( array_merge( [
			'buyer_type' => 'personal', 'buyer_name' => '測試買家', 'total_amount' => 560.0, 'tax_amount' => 26.67,
			'items' => [ [ 'name' => '棉質上衣', 'qty' => 1, 'amount' => 500.0 ], [ 'name' => '運費', 'qty' => 1, 'amount' => 60.0 ] ],
		], $extra ) );
		return $tax_view( [ 'http' => $GLOBALS['giveme_http'], 'result' => $result ] );
	};
	$save( '0', '1' );
	$check( 'C1 明細沒有商品稅別：整張照預設課稅別', $expected( 'addB2C', '0', $settings['0'][1], $goods ), $direct( [] ) );
	$check( 'C2 收件國家是日本：照海外訂單課稅別', $expected( 'addB2C', '1', $settings['1'][1], $goods ), $direct( [ 'buyer_country' => 'JP' ] ) );
	$check( 'C3 收件國家是台灣：照預設課稅別', $expected( 'addB2C', '0', $settings['0'][1], $goods ), $direct( [ 'buyer_country' => 'TW' ] ) );
	$check( 'C4 沒有明細：一列「商品」、照預設課稅別', $expected( 'addB2C', '0', $settings['0'][1], [ [ '商品', 560 ] ] ), $direct( [ 'items' => [] ] ) );
	$source = static fn ( string $tax_type ): array => [ 'source' => [ 'kind' => 'order_item', 'order_item_id' => 1, 'product_id' => 1, 'variant_id' => null, 'tax_type' => $tax_type ] ];
	$check( 'C5 明細裡有 0 元的免稅贈品：不影響課稅別', $expected( 'addB2C', '0', $settings['0'][1], [ [ '棉質上衣', 560 ], [ '贈品', 0 ] ] ), $direct( [ 'items' => [
		[ 'name' => '棉質上衣', 'qty' => 1, 'amount' => 560.0 ] + $source( '1' ), [ 'name' => '贈品', 'qty' => 1, 'amount' => 0.0 ] + $source( '3' ),
	] ] ) );
	$check( 'C6 明細加總比實付少或多：補一列「調整」或「折扣」，加總等於實付', [ [ [ '棉質上衣', 500, '0' ], [ '調整', 60, '0' ] ], [ [ '棉質上衣', 600, '0' ], [ '折扣', -40, '0' ] ] ],
		array_map( static fn ( float $amount ): array => $direct( [ 'items' => [ [ 'name' => '棉質上衣', 'qty' => 1, 'amount' => $amount ] ] ] )['items'], [ 500.0, 600.0 ] ) );

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
