<?php
/**
 * 同一張訂單不會開出兩張發票：沒有收到 Giveme 明確結果的那一次，YS CART 每小時的排程不能自動再送。
 *
 * Giveme 的開立請求沒有訂單編號，平台認不出重複，所以「可能已經開立」的只能由店家查過再決定。
 *
 *   A  逾時、HTTP 錯誤、空回應、不是 JSON、沒有寫成功或失敗、寫成功卻沒有發票號碼：
 *      告訴店家先到 Giveme 後台查；排程跑幾次都不再送。店家查過、自己再按一次才會再送。
 *   B  送出途中中斷、留在開立中的，被每日清理改成失敗後，排程也不再送；舊版留下的失敗紀錄同理。
 *   C  Giveme 明確說失敗的、還沒送出就因為資料庫出錯停下的，排程照舊重試。
 *   D  課稅別不只一種、沒有送出的：排程不重試，發票紀錄不會越積越多。
 *   E  Giveme 說失敗的，用中文寫原因和下一步，對不上的照 Giveme 的原文；IP 不在白名單、帳號密碼、簽章這三種
 *      是設定問題，排程不再送，店家改好後自己按才送。Giveme 的回覆裡有主機 IP（IPv4、IPv6）就寫出來，不是 IP 的不寫。
 *      字軌用完、統一編號不正確也寫下一步，排程照舊重試。
 *
 * 不連資料庫、不上網：資料表、訂單、HTTP 是替身；發票管理器、發票列、排程、外掛的啟動檔和供應商都是真的。
 *
 * Run: php -n -d extension=mbstring tests/regression/v0103_giveme_no_double_issue_behavior.php <YS CART 3.0.5 以上的匯出夾>
 */

declare( strict_types=1 );

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'YS_ECOMMERCE_VERSION', '3.0.5.1' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	define( 'YS_GIVEME_EINVOICE_VERSION', 'test' );

	$core = $argv[1] ?? '';
	if ( '' === $core || ! is_file( $core . '/src/Cron/YSInvoiceCron.php' ) || ! function_exists( 'mb_strlen' ) ) {
		fwrite( STDERR, "HOST_GATE: usage: php -n -d extension=mbstring v0103_giveme_no_double_issue_behavior.php <core export>\n" );
		exit( 2 );
	}

	final class WP_Error {
		public function __construct( private string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}

	final class GivemeTestStore {
		public static function get_instance(): self { static $store; return $store ??= new self(); }
		public function get_setting( string $key, mixed $default = null ): mixed {
			return match ( $key ) { 'currency' => 'TWD', 'price_rounding' => 'ceil', default => $default };
		}
	}
	class_alias( GivemeTestStore::class, 'YangSheep\Ecommerce\YSEcommerce' );

	/** 資料庫替身：發票表真的存列，照查詢的條件找；商品表只有稅別。 */
	final class GivemeTestWpdb {
		public string $prefix = 'wp_';
		public string $last_error = '';
		public int $insert_id = 0;
		/** @var array<int,array<string,mixed>> */
		public array $invoices = [];
		/** @var array<int,string> */
		public array $product_taxes = [];
		public bool $tax_read_fails = false;
		public function prepare( string $sql, mixed ...$args ): string {
			foreach ( $args as $arg ) {
				$sql = (string) preg_replace( '/%[dsf]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $sql, 1 );
			}
			return $sql;
		}
		public function insert( string $table, array $row, mixed $format = null ): int {
			$this->insert_id                    = count( $this->invoices ) + 1;
			$this->invoices[ $this->insert_id ] = [ 'id' => $this->insert_id ] + $row;
			return 1;
		}
		public function update( string $table, array $row, array $where, mixed ...$formats ): int {
			$this->invoices[ $where['id'] ] = array_merge( $this->invoices[ $where['id'] ], $row );
			return 1;
		}
		public function get_var( string $sql ): mixed { return str_contains( $sql, 'GET_LOCK' ) ? '1' : null; }
		public function query( string $sql ): int { return 1; }
		public function get_row( string $sql ): ?object { return $this->get_results( $sql )[0] ?? null; }
		public function get_results( string $sql ): array {
			$this->last_error = '';
			if ( str_contains( $sql, 'FROM wp_ys_ec_products' ) ) {
				if ( $this->tax_read_fails ) {
					$this->last_error = 'synthetic read failure';
					return [];
				}
				return array_map( static fn ( int $id, string $tax ): object => (object) [ 'id' => (string) $id, 'tax_type' => $tax ], array_keys( $this->product_taxes ), $this->product_taxes );
			}
			$rows = $this->invoices;
			foreach ( [ '/\bid = (\d+)/' => 'id', '/order_id = (\d+)/' => 'order_id', "/status = '(\w+)'/" => 'status' ] as $pattern => $column ) {
				if ( preg_match( $pattern, $sql, $match ) ) {
					$rows = array_filter( $rows, static fn ( array $row ): bool => $match[1] === (string) $row[ $column ] );
				}
			}
			if ( preg_match( '/retry_count < (\d+)/', $sql, $match ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => $row['retry_count'] < (int) $match[1] );
			}
			if ( preg_match( "/created_at < '([^']+)'/", $sql, $match ) ) {
				$rows = array_filter( $rows, static fn ( array $row ): bool => $row['created_at'] < $match[1] );
			}
			return array_map( static fn ( array $row ): object => (object) $row, array_values( str_contains( $sql, 'DESC' ) ? array_reverse( $rows ) : $rows ) );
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
	function get_option( string $key, mixed $default = false ): mixed {
		return match ( $key ) {
			'ys_ec_giveme_settings' => $GLOBALS['giveme_settings'] ?? [ 'uncode' => '12345678', 'idno' => 'demo', 'password' => 'demo-pass', 'default_tax_type' => '0' ],
			default                 => $default,
		};
	}
	function __( string $text, string $domain = '' ): string { return $text; }
	function current_time( string $type ): string { return '2026-12-22 12:00:00'; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function wp_remote_retrieve_response_code( mixed $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( mixed $response ): string { return $response['body']; }
	function wp_remote_post( string $url, array $args ): array|WP_Error {
		++$GLOBALS['giveme_requests'];
		return array_shift( $GLOBALS['giveme_replies'] ) ?? [ 'code' => 200, 'body' => '{"success":"true","code":"AB12345678","randomCode":"1234"}' ];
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
}

namespace YangSheep\Ecommerce\Admin {
	final class YSOrderAdmin { public static function log_order_event( mixed ...$args ): void {} }
}

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger { public static function __callStatic( string $name, array $args ): void {} }
}

namespace YangSheep\Ecommerce\Invoice {
	final class YSInvoiceRegistry {
		public static function get( string $id ): object { return new \YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider(); }
		public static function get_active(): object { return self::get( 'giveme' ); }
		public static function get_active_for_order( int $order_id ): object { return self::get( 'giveme' ); }
		public static function is_operable( string $id ): bool { return true; }
	}
}

namespace {
	use YangSheep\Ecommerce\Cron\YSInvoiceCron;
	use YangSheep\Ecommerce\Invoice\YSInvoiceManager;
	use YangSheep\Ecommerce\Models\YSInvoice;
	use YangSheep\Ecommerce\Models\YSOrder;

	require_once $core . '/tests/Support/src-autoload.php';
	foreach ( [ 'Services/Order/YSOrderAmountDisplay', 'Services/Checkout/YSCheckoutTransactionFence', 'Invoice/YSInvoiceProviderInterface', 'Invoice/YSInvoiceExactEffectProviderInterface', 'Invoice/YSInvoiceManager', 'Models/YSInvoice', 'Cron/YSInvoiceCron' ] as $file ) {
		require_once $core . '/src/' . $file . '.php';
	}
	require_once YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';
	\YangSheep\GivemeEInvoice\YSGivemePlugin::instance();

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
		$ok = $expected === $actual;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};

	// 一張 500 元的訂單；$taxes 是商品頁的稅別（1 應稅、3 免稅）。
	$start = static function ( array $taxes = [ 501 => '1' ] ): GivemeTestWpdb {
		$db                         = new GivemeTestWpdb();
		$db->product_taxes          = $taxes;
		$GLOBALS['wpdb']            = $db;
		$GLOBALS['giveme_requests'] = 0;
		$GLOBALS['giveme_replies']  = [];
		$price                      = 500 / count( $taxes ) . '.00';
		YSOrder::$items             = array_map( static fn ( int $id ): object => (object) [
			'id' => (string) ( $id + 1000 ), 'order_id' => '7801', 'product_id' => (string) $id, 'variant_id' => null,
			'product_title' => '商品' . $id, 'quantity' => '1', 'unit_price' => $price, 'line_total' => $price,
			'discount_apportioned' => '0.00', 'coupon_apportioned' => '0.00', 'tier_apportioned' => '0.00', 'credit_apportioned' => '0.00',
		], array_keys( $taxes ) );
		YSOrder::$order             = (object) [
			'id' => '7801', 'order_number' => 'YS7801', 'status' => 'processing', 'total' => '500.00', 'shipping_total' => '0.00', 'currency' => 'TWD',
			'invoice_buyer_type' => 'personal', 'invoice_buyer_name' => '', 'billing_name' => '測試買家', 'billing_email' => 'buyer@example.test',
			'invoice_tax_id' => '', 'invoice_carrier_type' => '', 'invoice_carrier_id' => '', 'invoice_donate_code' => '',
			'payment_method' => 'ys_ec_cod', 'gateway_id' => 'ys_ec_cod', 'gateway_trade_no' => null, 'payment_detail' => null,
		];
		return $db;
	};
	// 店家在訂單頁按「手動開立發票」。
	$press = static fn (): array => YSInvoiceManager::issue_for_order( 7801, 'giveme' );
	// 每小時的排程跑 $hours 次。
	$cron = static function ( int $hours ): void {
		$GLOBALS['giveme_cron'] = true;
		for ( $i = 0; $i < $hours; ++$i ) {
			YSInvoiceCron::run_status_refresh();
		}
		$GLOBALS['giveme_cron'] = false;
	};
	// [ 送出幾次, 發票紀錄幾列, 已開立幾張 ]
	$state = static fn ( GivemeTestWpdb $db ): array => [ $GLOBALS['giveme_requests'], count( $db->invoices ), count( array_filter( $db->invoices, static fn ( array $row ): bool => 'issued' === $row['status'] ) ) ];
	$text  = '沒有收到 Giveme 的明確回覆，這張發票可能已經開立。請先到 Giveme 後台查：已經開立，回訂單頁按「已在發票平台手動開立」；沒有開立，再按一次開立。';
	$reply = static fn ( string $body, int $code = 200 ): array => [ 'code' => $code, 'body' => $body ];

	// ── A：沒有明確結果 ──
	$unclear = [
		'逾時'                 => new WP_Error( 'cURL error 28: Operation timed out' ),
		'HTTP 502'             => $reply( 'Bad Gateway', 502 ),
		'空回應'               => $reply( '' ),
		'不是 JSON'            => $reply( '<html>維護中</html>' ),
		'沒有寫成功或失敗'     => $reply( '{"msg":"processing"}' ),
		'寫成功但沒有發票號碼' => $reply( '{"success":"true"}' ),
	];
	foreach ( $unclear as $name => $answer ) {
		$db                        = $start();
		$GLOBALS['giveme_replies'] = [ $answer ];
		$result                    = $press();
		$check( "A1 {$name}：請店家先到 Giveme 後台查", [ false, $text, $text ], [ $result['success'], $result['error'], $db->invoices[1]['error_message'] ] );
		$cron( 6 );
		$check( "A2 {$name}：排程跑 6 次都不再送、不多寫紀錄", [ 1, 1, 0 ], $state( $db ) );
		$press();
		$check( "A3 {$name}：店家再按一次才再送", [ 2, 2, 1 ], $state( $db ) );
		$press();
		$check( "A4 {$name}：已經開立後再按，不再送", [ 2, 2, 1 ], $state( $db ) );
	}

	// ── B：送出途中中斷、舊版留下的紀錄 ──
	$left = static fn ( string $status, ?string $error ): array => [
		'order_id' => 7801, 'provider' => 'giveme', 'invoice_number' => null, 'status' => $status, 'total_amount' => 500.0, 'raw_response' => '',
		'error_message' => $error, 'retry_count' => 0, 'created_at' => '2000-01-01 00:00:00',
	];
	$db = $start();
	$db->insert( '', $left( 'pending', null ) );
	$GLOBALS['giveme_cron'] = true;
	YSInvoiceCron::run_pending_cleanup();
	$check( 'B1 中斷的那一列被每日清理改成失敗', 'failed', $db->invoices[1]['status'] );
	$cron( 6 );
	$check( 'B2 中斷的：排程不再送、沒有開出發票', [ 0, 0 ], [ $state( $db )[0], $state( $db )[2] ] );
	foreach ( [ 'Giveme API network_error: network: timed out', 'Giveme API parse_error: Giveme API response is not valid JSON.' ] as $old ) {
		$db = $start();
		$db->insert( '', $left( 'failed', $old ) );
		$cron( 6 );
		$check( "B3 舊版留下的「{$old}」：排程不再送", [ 0, 0 ], [ $state( $db )[0], $state( $db )[2] ] );
	}
	$db                        = $start();
	$GLOBALS['giveme_replies'] = [ new WP_Error( 'timed out' ), $reply( '{"success":"false","msg":"字軌已用完"}' ) ];
	$press();
	$press();
	$cron( 6 );
	$check( 'B4 逾時一次、再按後 Giveme 說失敗：第一次可能已經開立，排程不再送', [ 2, 0 ], [ $state( $db )[0], $state( $db )[2] ] );

	// ── C：可以安全重試的照舊 ──
	$db                        = $start();
	$GLOBALS['giveme_replies'] = [ $reply( '{"success":"false","msg":"字軌已用完"}' ) ];
	$result                    = $press();
	$check( 'C1 Giveme 明確說失敗：顯示原因', true, ! $result['success'] && str_contains( $result['error'], '字軌已用完' ) );
	$cron( 1 );
	$check( 'C2 Giveme 明確說失敗：排程重試後開立一張', [ 2, 2, 1 ], $state( $db ) );
	$cron( 6 );
	$check( 'C3 開立後排程不再送', [ 2, 1 ], [ $state( $db )[0], $state( $db )[2] ] );
	$db                 = $start();
	$db->tax_read_fails = true;
	$press();
	$db->tax_read_fails = false;
	$cron( 1 );
	$check( 'C4 還沒送出就因為資料庫出錯停下：排程重試後開立一張', [ 1, 2, 1 ], $state( $db ) );

	// ── D：課稅別不只一種 ──
	$db     = $start( [ 501 => '1', 502 => '3' ] );
	$result = $press();
	$check( 'D1 應稅加免稅：不送出', [ 0, true ], [ $GLOBALS['giveme_requests'], str_contains( $result['error'], '一張發票只能有一種課稅別' ) ] );
	$cron( 6 );
	$check( 'D2 排程跑 6 次，發票紀錄維持 1 列', [ 0, 1, 0 ], $state( $db ) );

	// ── E：Giveme 說失敗時的說明，以及設定問題不再送 ──
	$setup = [
		'IP不在白名單!IP:203.0.113.10' => '網站主機的 IP（203.0.113.10）還沒有加入 Giveme 的白名單。請聯絡 Giveme 把這個 IP 加進去',
		'IP不在白名單!IP:2001:db8::10' => '網站主機的 IP（2001:db8::10）還沒有加入 Giveme 的白名單。請聯絡 Giveme 把這個 IP 加進去',
		'IP不在白名單!IP:999.1.1.10'   => '網站主機的 IP 還沒有加入 Giveme 的白名單。請聯絡 Giveme 把主機 IP 加進去',
		'IP不在白名單!IP:unknown'      => '網站主機的 IP 還沒有加入 Giveme 的白名單。請聯絡 Giveme 把主機 IP 加進去',
		'IP不在白名單'                 => '網站主機的 IP 還沒有加入 Giveme 的白名單。請聯絡 Giveme 把主機 IP 加進去',
		'IP not in whitelist'          => '網站主機的 IP 還沒有加入 Giveme 的白名單。請聯絡 Giveme 把主機 IP 加進去',
		'簽章錯誤'                     => '簽章不正確，通常是帳號或密碼填錯。請到 Giveme 設定頁重新填寫並儲存',
		'签名错误'                     => '簽章不正確，通常是帳號或密碼填錯。請到 Giveme 設定頁重新填寫並儲存',
		'sign error'                   => '簽章不正確，通常是帳號或密碼填錯。請到 Giveme 設定頁重新填寫並儲存',
		'帳號或密碼錯誤'               => '統一編號、帳號或密碼不正確。請到 Giveme 設定頁改好並儲存',
		'idno not found'               => '統一編號、帳號或密碼不正確。請到 Giveme 設定頁改好並儲存',
	];
	$refuse = static fn ( string $message ): array => $reply( (string) json_encode( [ 'msg' => $message, 'success' => 'false' ] ) );
	foreach ( $setup as $message => $explained ) {
		$db                        = $start();
		$GLOBALS['giveme_replies'] = [ $refuse( $message ) ];
		$result                    = $press();
		$expected                  = "Giveme 沒有接受這次開立：{$explained}，再回到這張訂單按一次開立。";
		$check( "E1 「{$message}」：寫原因和下一步", [ false, $expected, $expected ], [ $result['success'], $result['error'], $db->invoices[1]['error_message'] ] );
		$cron( 6 );
		$check( "E2 「{$message}」：排程跑 6 次都不再送", [ 1, 1, 0 ], $state( $db ) );
		$press();
		$check( "E3 「{$message}」：店家改好再按，開立一張", [ 2, 2, 1 ], $state( $db ) );
	}
	$db = $start();
	$db->insert( '', [ 'raw_response' => '{"msg":"IP不在白名單!IP:203.0.113.10","success":"false"}' ] + $left( 'failed', 'Giveme API failed: IP不在白名單!IP:203.0.113.10' ) );
	$GLOBALS['giveme_replies'] = array_fill( 0, 9, $refuse( 'IP不在白名單!IP:203.0.113.10' ) );
	$cron( 6 );
	$check( 'E4 升級前留下的 IP 失敗紀錄：排程最多再送一次就停', [ 1, 0 ], [ $state( $db )[0], $state( $db )[2] ] );
	$again    = '再回到這張訂單按一次';
	$by_hand  = '請跟顧客確認統一編號，到 Giveme 後台開立，再回訂單頁按「已在發票平台手動開立」。';
	$numbers  = "字軌已用完，或這一期的字軌還沒有設定。請到 Giveme 後台補上字軌，{$again}開立。";
	$not_set  = 'Giveme 那邊還沒有設定這一期的字軌，請到 Giveme 後台設定後，再按「手動開立發票」。';
	$uncode   = "統一編號不正確。請核對 Giveme 設定頁的統一編號，改好並儲存，{$again}開立。設定頁沒有錯、訂單開給公司的，{$by_hand}";
	$explains = [
		'字軌已用完'         => $numbers,
		'本期字軌未設定'     => $not_set,
		'本期未設定字軌'     => $not_set,
		'尚未设定字轨'       => $not_set,
		'字軌沒有設定'       => $not_set,
		'未取得字軌'         => $numbers,
		'發票號碼不足'       => $numbers,
		'发票号码已用完'     => $numbers,
		'無可用字軌'         => $numbers,
		'統一編號錯誤'       => $uncode,
		'統編不存在'         => $uncode,
		'買方統一編號錯誤'   => "買方的統一編號不正確。{$by_hand}",
		'買受人統編格式不符' => "買方的統一編號不正確。{$by_hand}",
	];
	foreach ( $explains as $message => $explained ) {
		$db                        = $start();
		$GLOBALS['giveme_replies'] = array_fill( 0, 9, $refuse( $message ) );
		$expected                  = "Giveme 沒有接受這次開立：{$explained}";
		$check( "E14 「{$message}」：寫原因和下一步", [ $expected, $expected ], [ $press()['error'], $db->invoices[1]['error_message'] ] );
		$cron( 6 );
		$check( "E15 「{$message}」：排程照舊重試 3 次後停", 4, $GLOBALS['giveme_requests'] );
	}
	foreach ( [ '會員載具帳號不存在', '手機條碼密碼錯誤', 'VIP 等級不符', '發票號碼重複', '手機號碼不足 10 碼', '字軌格式錯誤', '統編發票不能使用載具' ] as $message ) {
		$db                        = $start();
		$GLOBALS['giveme_replies'] = array_fill( 0, 9, $refuse( $message ) );
		$check( "E5 「{$message}」對不上：照 Giveme 的原文", "Giveme 沒有接受這次開立：{$message}", $press()['error'] );
		$cron( 6 );
		$check( "E6 「{$message}」：排程照舊重試 3 次後停", 4, $GLOBALS['giveme_requests'] );
	}
	$db                        = $start();
	$GLOBALS['giveme_replies'] = [ $reply( '{"success":"false"}' ) ];
	$check( 'E7 沒有回原因：請店家到 Giveme 後台查', 'Giveme 沒有接受這次開立，也沒有回覆原因。請到 Giveme 後台查看，或聯絡 Giveme。', $press()['error'] );

	$giveme = new \YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider();
	$answer = static function ( string $action, mixed $answer ) use ( $giveme, $start ): ?string {
		$start();
		$GLOBALS['giveme_replies'] = [ $answer ];
		return $giveme->{$action}( 'AB12345678' )['error'];
	};
	$ip = '：網站主機的 IP（203.0.113.10）還沒有加入 Giveme 的白名單。請聯絡 Giveme 把這個 IP 加進去，再回到這張訂單按一次';
	$check( 'E8 作廢和查詢被拒絕：寫原因和下一步', [ "Giveme 沒有接受這次作廢{$ip}作廢。", "Giveme 沒有接受這次查詢{$ip}查詢。" ],
		[ $answer( 'void_invoice', $refuse( 'IP不在白名單!IP:203.0.113.10' ) ), $answer( 'query_invoice', $refuse( 'IP不在白名單!IP:203.0.113.10' ) ) ] );
	$seller = '統一編號不正確。請到 Giveme 設定頁改好並儲存，再回到這張訂單按一次';
	$check( 'E16 作廢和查詢只送店家自己的統一編號：請到設定頁改', [ "Giveme 沒有接受這次作廢：{$seller}作廢。", "Giveme 沒有接受這次查詢：{$seller}查詢。" ],
		[ $answer( 'void_invoice', $refuse( '統一編號錯誤' ) ), $answer( 'query_invoice', $refuse( '統編不存在' ) ) ] );
	$check( 'E17 作廢和查詢不用字軌：照 Giveme 的原文', [ 'Giveme 沒有接受這次作廢：字軌已用完', 'Giveme 沒有接受這次查詢：發票號碼不足' ],
		[ $answer( 'void_invoice', $refuse( '字軌已用完' ) ), $answer( 'query_invoice', $refuse( '發票號碼不足' ) ) ] );
	$void_unclear = '沒有收到 Giveme 的明確回覆，這張發票可能已經作廢。請到 Giveme 後台查，還沒作廢就直接在 Giveme 後台作廢。';
	$check( 'E9 作廢沒有明確回覆：請店家先到 Giveme 後台查', array_fill( 0, 4, $void_unclear ),
		[ $answer( 'void_invoice', new WP_Error( 'timed out' ) ), $answer( 'void_invoice', $reply( 'Bad Gateway', 502 ) ), $answer( 'void_invoice', $reply( '<html>' ) ), $answer( 'void_invoice', $reply( '{"msg":"processing"}' ) ) ] );
	$check( 'E10 查詢沒有明確回覆：請店家稍後再查', array_fill( 0, 2, '沒有收到 Giveme 的明確回覆，請稍後再查一次。' ),
		[ $answer( 'query_invoice', new WP_Error( 'timed out' ) ), $answer( 'query_invoice', $reply( '<html>' ) ) ] );
	$check( 'E11 作廢成功、查詢成功：沒有錯誤說明', [ null, null ], [ $answer( 'void_invoice', $reply( '{"success":"true"}' ) ), $answer( 'query_invoice', $reply( '{"success":"true"}' ) ) ] );
	$db                         = $start();
	$GLOBALS['giveme_settings'] = [ 'uncode' => '12345678' ];
	$unset                      = '還沒有填好 Giveme 的統一編號、帳號和密碼。請到 Giveme 設定頁填好並儲存，再回到這張訂單按一次';
	$check( 'E12 帳號密碼沒填：請店家到設定頁填', [ "{$unset}開立。", "{$unset}作廢。", "{$unset}查詢。" ], [ $press()['error'], $giveme->void_invoice( 'AB12345678' )['error'], $giveme->query_invoice( 'AB12345678' )['error'] ] );
	$cron( 6 );
	$GLOBALS['giveme_settings'] = null;
	$check( 'E13 帳號密碼沒填：沒有送出，排程不重試', [ 0, 1, 0 ], $state( $db ) );

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
