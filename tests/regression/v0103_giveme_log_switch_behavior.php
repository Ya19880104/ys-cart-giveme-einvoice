<?php
/**
 * 「紀錄 Giveme API log」開關與日誌裡的個人資料。
 *
 *   A  關閉時：成功的送出和回應都不寫；失敗的回應、連線錯誤、HTTP 錯誤照樣寫。
 *   B  開啟時：每次送出和回應都寫；帳號、密碼、簽章、電話、地址、Email、姓名、載具都遮住，回應文字裡帶到的也遮。
 *   C  設定頁「目前請在訂單頁手動開立」的說明：YS CART 限定供應商介面、而供應商沒有實作時才出現；
 *      發票設定開著自動開立或自動作廢時，多說要先關閉。
 *
 * 不連資料庫、不上網：設定、HTTP、日誌是替身；供應商與 API 用戶端是真的。
 *
 * Run: php -n -d extension=mbstring tests/regression/v0103_giveme_log_switch_behavior.php
 */

declare( strict_types=1 );

namespace YangSheep\Ecommerce\Utils {
	final class YSLogger {
		/** @var list<array{0:string,1:string,2:string,3:array<string,mixed>}> */
		public static array $rows = [];
		public static function info( string $channel, string $message, array $context = [] ): void { self::$rows[] = [ 'info', $channel, $message, $context ]; }
		public static function warning( string $channel, string $message, array $context = [] ): void { self::$rows[] = [ 'warning', $channel, $message, $context ]; }
		public static function error( string $channel, string $message, array $context = [] ): void { self::$rows[] = [ 'error', $channel, $message, $context ]; }
	}
}

namespace YangSheep\Ecommerce\Invoice {
	interface YSInvoiceProviderInterface {}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_GIVEME_EINVOICE_DIR', dirname( __DIR__, 2 ) . '/' );
	if ( ! function_exists( 'mb_strlen' ) ) {
		fwrite( STDERR, "HOST_GATE: mbstring is required\n" );
		exit( 2 );
	}

	final class WP_Error {
		public function __construct( private string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}
	$GLOBALS['giveme_reply'] = null;
	$GLOBALS['giveme_sent']  = [];
	$GLOBALS['giveme_debug'] = null;
	function get_option( string $key, mixed $default = false ): mixed {
		$settings = [ 'uncode' => '12345678', 'idno' => 'acct-4321', 'password' => 'demo-pass-9' ];
		return match ( $key ) {
			'ys_ec_giveme_enabled'  => '1',
			'ys_ec_giveme_settings' => null === $GLOBALS['giveme_debug'] ? $settings : $settings + [ 'debug_log' => $GLOBALS['giveme_debug'] ],
			default                 => $default,
		};
	}
	function wp_doing_cron(): bool { return false; }
	function __( string $text, string $domain = '' ): string { return $text; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function wp_remote_retrieve_response_code( mixed $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( mixed $response ): string { return $response['body']; }
	function wp_remote_post( string $url, array $args ): array|WP_Error {
		$GLOBALS['giveme_sent'][] = json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR );
		return is_string( $GLOBALS['giveme_reply'] ) ? [ 'code' => 200, 'body' => $GLOBALS['giveme_reply'] ] : $GLOBALS['giveme_reply'];
	}

	require_once YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';

	use YangSheep\Ecommerce\Utils\YSLogger;
	use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin;
	use YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider;

	$pass  = 0;
	$fail  = 0;
	$check = static function ( string $label, mixed $expected, mixed $actual ) use ( &$pass, &$fail ): void {
		$ok = $expected === $actual;
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok ? '' : ' expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ' got=' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};

	$order = [
		'buyer_type' => 'personal', 'buyer_name' => '王小明', 'buyer_email' => 'buyer@example.test', 'carrier_type' => 'mobile', 'carrier_id' => '/ABCD123',
		'total_amount' => 500.0, 'tax_amount' => 23.81, 'items' => [ [ 'name' => '棉質上衣', 'qty' => 1, 'amount' => 500.0 ] ],
	];
	$member = [ 'carrier_type' => 'member', 'carrier_id' => 'MEMBER0099' ] + $order;
	$run    = static function ( ?string $debug, string|array|WP_Error $reply, callable $call ): array {
		$GLOBALS['giveme_debug'] = $debug;
		$GLOBALS['giveme_reply'] = $reply;
		$GLOBALS['giveme_sent']  = [];
		YSLogger::$rows          = [];
		$call( new YSGivemeInvoiceProvider() );
		return YSLogger::$rows;
	};
	$issue  = static fn ( array $data ): callable => static fn ( YSGivemeInvoiceProvider $p ): array => $p->issue_invoice( $data );
	$query  = static fn ( YSGivemeInvoiceProvider $p ): array => $p->query_invoice( 'AB12345678' );
	$void   = static fn ( YSGivemeInvoiceProvider $p ): array => $p->void_invoice( 'AB12345678', '測試' );
	$levels = static fn ( array $rows ): array => array_map( static fn ( array $row ): array => [ $row[0], $row[2] ], $rows );
	$text   = static fn ( array $rows ): string => json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
	$ok     = '{"success":"true","code":"AB12345678","randomCode":"1234"}';
	$bad    = '{"success":"false","msg":"王小明 的手機條碼 /ABCD123 或 buyer@example.test 有誤"}';

	// ── A：關閉（沒有存過設定的店家也是關閉）──
	foreach ( [ '0' => '關閉', '' => '空值', 'none' => '沒有存過' ] as $value => $name ) {
		$debug = 'none' === $value ? null : (string) $value;
		$check( "A1 {$name}：開立成功不寫", [], $levels( $run( $debug, $ok, $issue( $order ) ) ) );
		$check( "A2 {$name}：請求照樣送出", 1, count( $GLOBALS['giveme_sent'] ) );
	}
	$check( 'A3 關閉：查詢與作廢成功不寫', [ [], [] ], [ $levels( $run( '0', $ok, $query ) ), $levels( $run( '0', $ok, $void ) ) ] );
	$rows = $run( '0', $bad, $issue( $order ) );
	$check( 'A4 關閉：Giveme 回失敗仍寫一筆，內容帶操作與原因', [ [ [ 'warning', '[issue_b2c] failed' ] ], 'issue_b2c', true ], [ $levels( $rows ), $rows[0][3]['op'] ?? null, str_contains( (string) ( $rows[0][3]['message'] ?? '' ), '有誤' ) ] );
	$check( 'A5 關閉：失敗紀錄不帶姓名、載具與 Email', [ false, false, false ], [ str_contains( $text( $rows ), '王小明' ), str_contains( $text( $rows ), 'ABCD123' ), str_contains( $text( $rows ), 'buyer@example.test' ) ] );
	$check( 'A6 關閉：連線錯誤仍寫', [ [ 'error', '[issue_b2c] timed out' ] ], $levels( $run( '0', new WP_Error( 'timed out' ), $issue( $order ) ) ) );
	$check( 'A7 關閉：HTTP 500 仍寫', [ [ 'error', '[void] HTTP 500' ] ], $levels( $run( '0', [ 'code' => 500, 'body' => 'x' ], $void ) ) );
	$check( 'A8 關閉：空回應仍寫', [ [ 'error', '[query] empty response body' ] ], $levels( $run( '0', '', $query ) ) );
	$rows = $run( '0', '<html>buyer@example.test /ABCD123</html>', $issue( $order ) );
	$check( 'A9 關閉：回應不是 JSON 仍寫，原文裡的載具與 Email 遮住', [ [ [ 'warning', '[issue_b2c] failed' ] ], false, false ], [ $levels( $rows ), str_contains( $text( $rows ), 'ABCD123' ), str_contains( $text( $rows ), 'buyer@example.test' ) ] );

	// ── B：開啟 ──
	$rows    = $run( '1', $ok, $issue( $order ) );
	$payload = $rows[0][3]['payload'] ?? [];
	$check( 'B1 開啟：送出與回應各一筆', [ [ 'info', '[issue_b2c] request' ], [ 'info', '[issue_b2c] success' ] ], $levels( $rows ) );
	$check( 'B2 送出內容：個人資料、載具、帳號、簽章遮住', [ 'idno' => '***', 'sign' => '***', 'email' => '***', 'customerName' => '***', 'phone' => '***' ], array_intersect_key( $payload, array_flip( [ 'idno', 'email', 'customerName', 'phone', 'sign' ] ) ) );
	$check( 'B3 送出內容：金額、課稅別、品名留著', [ '500', '0', '棉質上衣' ], [ $payload['totalFee'] ?? null, $payload['taxType'] ?? null, $payload['items'][0]['name'] ?? null ] );
	$check( 'B4 真正送給 Giveme 的內容沒有被遮', [ 'buyer@example.test', '王小明', '/ABCD123' ], [ $GLOBALS['giveme_sent'][0]['email'], $GLOBALS['giveme_sent'][0]['customerName'], $GLOBALS['giveme_sent'][0]['phone'] ] );
	$rows = $run( '1', $ok, $issue( $member ) );
	$check( 'B5 會員載具（orderCode）遮住', [ '***', false ], [ $rows[0][3]['payload']['orderCode'] ?? null, str_contains( $text( $rows ), 'MEMBER0099' ) ] );
	$rows = $run( '1', $ok, $issue( [ 'buyer_email' => '', 'carrier_type' => '', 'carrier_id' => '' ] + $order ) );
	$check( 'B6 沒有填的欄位維持空白', '', $rows[0][3]['payload']['email'] ?? null );
	$rows = $run( '1', '{"success":"true","code":"AB12345678","status":"0","email":"other@example.test","address":"測試市測試路 1 號","mobile":"0900000000","phone":"0911111111","detail":{"buyer_name":"李小華","tel":"021234567","Address":"另一個地址"},"items":[{"name":"棉質上衣"}]}', $query );
	$check( 'B7 查詢回應：電話、地址、Email、姓名遮住，包在裡面的也遮', [ '***', '***', '***', '***', [ 'buyer_name' => '***', 'tel' => '***', 'Address' => '***' ], '棉質上衣', 'AB12345678' ], [
		$rows[1][3]['raw']['email'] ?? null, $rows[1][3]['raw']['address'] ?? null, $rows[1][3]['raw']['mobile'] ?? null, $rows[1][3]['raw']['phone'] ?? null, $rows[1][3]['raw']['detail'] ?? null, $rows[1][3]['raw']['items'][0]['name'] ?? null, $rows[1][3]['raw']['code'] ?? null,
	] );
	$rows = $run( '1', '{"success":"true","code":"AB12345678","status":"0","customerPhone":"0922222222","buyerEmail":"third@example.test","carrierNum":"/XYZ9876","totalFee":"500"}', $query );
	$check( 'B7a 查詢回應的欄位換了寫法：一樣遮住，金額留著', [ '***', '***', '***', '500' ], [ $rows[1][3]['raw']['customerPhone'] ?? null, $rows[1][3]['raw']['buyerEmail'] ?? null, $rows[1][3]['raw']['carrierNum'] ?? null, $rows[1][3]['raw']['totalFee'] ?? null ] );
	$rows = $run( '1', $bad, $issue( $order ) );
	$check( 'B8 失敗回應的文字帶到姓名、載具與 Email：遮住，其他文字留著', [ '*** 的手機條碼 *** 或 *** 有誤', '*** 的手機條碼 *** 或 *** 有誤' ], [ $rows[1][3]['message'] ?? null, $rows[1][3]['raw']['msg'] ?? null ] );
	$every = $text( [ ...$run( '1', $ok, $issue( $order ) ), ...$run( '1', $bad, $void ), ...$run( '1', new WP_Error( 'x' ), $query ), ...$run( '1', '{"success":"false","msg":"acct-4321 / demo-pass-9 登入失敗"}', $query ) ] );
	$check( 'B9 任何一筆都沒有帳號和密碼', [ false, false ], [ str_contains( $every, 'acct-4321' ), str_contains( $every, 'demo-pass-9' ) ] );

	// ── C：手動開立的說明 ──
	$check( 'C1 YS CART 沒有供應商介面限制：不顯示', '', YSGivemeAdmin::manual_issue_hint() );
	eval( 'namespace YangSheep\Ecommerce\Invoice; interface YSInvoiceExactEffectProviderInterface {} final class YSInvoiceManager { public static function get_settings(): array { return $GLOBALS["giveme_invoice_settings"]; } }' );
	$hint = static function ( string $mode, bool $auto_void ): string {
		$GLOBALS['giveme_invoice_settings'] = [ 'mode' => $mode, 'auto_void_on_cancel' => $auto_void ];
		return YSGivemeAdmin::manual_issue_hint();
	};
	$close = '目前請在訂單頁手動開立；發票設定的「自動開立」與「取消訂單自動作廢」請先關閉。';
	$check( 'C2 手動開立、不自動作廢：只請店家手動開立', '目前請在訂單頁手動開立。', $hint( 'manual', false ) );
	$check( 'C3 自動開立開著、自動作廢開著、兩個都開：請先關閉', [ $close, $close, $close ], [ $hint( 'auto', false ), $hint( 'manual', true ), $hint( 'auto', true ) ] );
	$child = "namespace YangSheep\\Ecommerce\\Invoice { interface YSInvoiceExactEffectProviderInterface {} }"
		. " namespace YangSheep\\GivemeEInvoice\\Providers { class YSGivemeInvoiceProvider implements \\YangSheep\\Ecommerce\\Invoice\\YSInvoiceExactEffectProviderInterface {} }"
		. " namespace { define( 'ABSPATH', '/' ); require '" . str_replace( '\\', '/', YS_GIVEME_EINVOICE_DIR ) . "src/Admin/YSGivemeAdmin.php'; echo '[' . \\YangSheep\\GivemeEInvoice\\Admin\\YSGivemeAdmin::manual_issue_hint() . ']'; }";
	$process = proc_open( [ PHP_BINARY, '-n', '-r', $child ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'redirect', 1 ] ], $pipes, null, null, [ 'bypass_shell' => true ] );
	fclose( $pipes[0] );
	$printed = stream_get_contents( $pipes[1] );
	$check( 'C4 供應商實作自動介面後：說明自動消失', [ '[]', 0 ], [ $printed, proc_close( $process ) ] );

	echo "RESULT {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
