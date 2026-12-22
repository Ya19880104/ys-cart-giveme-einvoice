<?php
/**
 * Giveme invoice provider for YS CART.
 *
 * @package YangSheep\GivemeEInvoice\Providers
 */

namespace YangSheep\GivemeEInvoice\Providers;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\Invoice\YSInvoiceProviderInterface;
use YangSheep\Ecommerce\Models\YSInvoice;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\GivemeEInvoice\Api\YSGivemeApiClient;
use YangSheep\GivemeEInvoice\Api\YSGivemeApiResponse;
use YangSheep\GivemeEInvoice\Support\YSGivemeErrorCodes;
use YangSheep\GivemeEInvoice\YSGivemePlugin;

class YSGivemeInvoiceProvider implements YSInvoiceProviderInterface {

	public const ID = 'giveme';

	public const OPTION_SETTINGS = 'ys_ec_giveme_settings';

	protected const UNCLEAR_RESULT = '沒有收到 Giveme 的明確回覆，這張發票可能已經開立。請先到 Giveme 後台查：已經開立，回訂單頁按「已在發票平台手動開立」；沒有開立，再按一次開立。';

	protected const UNCLEAR_VOID = '沒有收到 Giveme 的明確回覆，這張發票可能已經作廢。請到 Giveme 後台查，還沒作廢就直接在 Giveme 後台作廢。';

	/** 自動開立決定不送出時，寫在回應內容的記號。 */
	protected const NOT_SENT = [ 'giveme' => 'not_sent' ];

	/** YS CART 3.0.2 以前，顧客的訂單頁會印出發票紀錄的說明，只留這一句。 */
	private const NOT_ISSUED_YET = '發票還沒有開立，店家會處理。';

	private const UNCLEAR_QUERY = '沒有收到 Giveme 的明確回覆，請稍後再查一次。';

	private const NO_INVOICE_NUMBER = '這張發票沒有發票號碼，沒有送給 Giveme。請到 Giveme 後台查這張訂單的發票。';

	private const TAX_TYPE_TAXABLE = '0';
	private const TAX_TYPE_ZERO    = '1';
	private const TAX_TYPE_FREE    = '2';

	private const TAX_TYPE_LABELS = [
		self::TAX_TYPE_TAXABLE => '應稅',
		self::TAX_TYPE_ZERO    => '零稅率',
		self::TAX_TYPE_FREE    => '免稅',
	];

	public function get_id(): string {
		return self::ID;
	}

	public function get_title(): string {
		return 'Giveme 電子發票';
	}

	public function is_enabled(): bool {
		return YSGivemePlugin::is_enabled() && [] === $this->missing_fields();
	}

	/**
	 * 還沒有填好的必填欄位；密碼解不開也算。
	 *
	 * @return array<string,string> 欄位 => 設定頁上的名稱。
	 */
	public function missing_fields(): array {
		$settings = $this->get_settings();
		$required = array_column( array_filter( $this->get_settings_fields(), static fn ( array $field ): bool => $field['required'] ), 'label', 'key' );

		return array_filter( $required, static fn ( string $key ): bool => '' === trim( (string) ( $settings[ $key ] ?? '' ) ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * 請 YS CART（3.0.4 起）在每一列明細附上商品頁設定的稅別。
	 */
	public function accepts_invoice_line_sources(): bool {
		return true;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_settings_fields(): array {
		// 3.0.4 以前的 YS CART 不提供商品稅別，整張發票只看這裡的設定。
		$has_product_tax = defined( 'YS_ECOMMERCE_VERSION' ) && version_compare( YS_ECOMMERCE_VERSION, '3.0.4', '>=' );

		return [
			[
				'key'         => 'uncode',
				'label'       => '統一編號 uncode',
				'type'        => 'text',
				'required'    => true,
				'placeholder' => '請輸入 Giveme 統一編號',
				'description' => '由 Giveme 電子發票後台提供。使用前要請 Giveme 把網站主機的 IP 加入白名單。',
				'default'     => '',
			],
			[
				'key'         => 'idno',
				'label'       => '帳號 idno',
				'type'        => 'text',
				'required'    => true,
				'placeholder' => '請輸入 Giveme idno',
				'description' => '簽章使用的 Giveme 帳號識別。',
				'default'     => '',
			],
			[
				'key'         => 'password',
				'label'       => 'API password',
				'type'        => 'password',
				'required'    => true,
				'placeholder' => '請輸入 Giveme API password',
				'description' => '簽章使用的密碼。儲存時會透過 YS CART 加密工具保存。',
				'default'     => '',
			],
			[
				'key'         => 'default_tax_type',
				'label'       => '預設課稅別',
				'type'        => 'select',
				'required'    => false,
				'options'     => self::TAX_TYPE_LABELS,
				'description' => $has_product_tax ? '商品頁設成零稅率或免稅的照商品頁，其他商品和運費照這裡。' : '整張發票都用這個課稅別。',
				'default'     => self::TAX_TYPE_TAXABLE,
			],
			[
				'key'         => 'oversea_tax_type',
				'label'       => '海外訂單課稅別',
				'type'        => 'select',
				'required'    => false,
				'options'     => self::TAX_TYPE_LABELS,
				'description' => '目前 YS CART 沒有提供收件國家，海外訂單也照預設課稅別開立。',
				'default'     => self::TAX_TYPE_ZERO,
			],
			[
				'key'         => 'enable_member_carrier',
				'label'       => '啟用 Giveme 會員載具',
				'type'        => 'toggle',
				'required'    => false,
				'description' => 'B2C 會員載具會把載具值送入 orderCode。',
				'default'     => '1',
			],
			[
				'key'         => 'enable_mobile_carrier',
				'label'       => '啟用手機條碼',
				'type'        => 'toggle',
				'required'    => false,
				'description' => '手機條碼會把載具值送入 phone。',
				'default'     => '1',
			],
			[
				'key'         => 'enable_cdc_carrier',
				'label'       => '啟用自然人憑證',
				'type'        => 'toggle',
				'required'    => false,
				'description' => '自然人憑證會把載具值送入 phone。',
				'default'     => '1',
			],
			[
				'key'         => 'enable_donate',
				'label'       => '啟用捐贈',
				'type'        => 'toggle',
				'required'    => false,
				'description' => '捐贈發票會送出 donationCode 與 state=1。',
				'default'     => '1',
			],
			[
				'key'         => 'debug_log',
				'label'       => '紀錄 Giveme API log',
				'type'        => 'toggle',
				'required'    => false,
				'description' => '開啟時記錄每次送出和回應，關閉時只記錄錯誤。',
				'default'     => '0',
			],
		];
	}

	/**
	 * @return array<string,string>
	 */
	public function get_carrier_types(): array {
		$settings = $this->get_settings();
		$out      = [];

		if ( '1' === (string) ( $settings['enable_mobile_carrier'] ?? '1' ) ) {
			$out['mobile'] = '手機條碼';
		}
		if ( '1' === (string) ( $settings['enable_cdc_carrier'] ?? '1' ) ) {
			$out['cdc'] = '自然人憑證';
		}
		if ( '1' === (string) ( $settings['enable_member_carrier'] ?? '1' ) ) {
			$out['member'] = 'Giveme 會員載具';
		}
		if ( '1' === (string) ( $settings['enable_donate'] ?? '1' ) ) {
			$out['donate'] = '捐贈';
		}

		return $out;
	}

	/**
	 * @param array<string,mixed> $invoice_data
	 * @return array{success:bool,invoice_number:string,random_code:string,raw:array,error:?string}
	 */
	public function issue_invoice( array $invoice_data ): array {
		if ( wp_doing_cron() && self::may_be_issued( YSInvoice::find_by_order( (int) ( $invoice_data['order_id'] ?? 0 ) ) ) ) {
			return [ 'success' => false, 'invoice_number' => '', 'random_code' => '', 'raw' => [], 'error' => self::UNCLEAR_RESULT ];
		}

		return $this->send_issue( $invoice_data );
	}

	/**
	 * 手動和自動開立共用：組內容、送出、判斷結果。
	 *
	 * @param array<string,mixed> $invoice_data
	 * @return array{success:bool,invoice_number:string,random_code:string,raw:array,error:?string}
	 */
	protected function send_issue( array $invoice_data ): array {
		$client = $this->build_client();
		if ( null === $client ) {
			return [
				'success'        => false,
				'invoice_number' => '',
				'random_code'    => '',
				'raw'            => [],
				'error'          => YSGivemeErrorCodes::not_configured( '開立' ),
			];
		}

		$tax_types = $this->invoice_tax_types( $invoice_data );
		if ( count( $tax_types ) > 1 ) {
			return [
				'success'        => false,
				'invoice_number' => '',
				'random_code'    => '',
				'raw'            => [],
				'error'          => $this->mixed_tax_message( $invoice_data, $tax_types ),
			];
		}

		try {
			$payload = $this->build_issue_payload( $invoice_data, $tax_types[0] );
		} catch ( \Throwable $e ) {
			YSLogger::error( 'giveme-api', '[issue] payload build failed', [ 'order_id' => $invoice_data['order_id'] ?? 0, 'error' => $e->getMessage() ] );
			return [
				'success'        => false,
				'invoice_number' => '',
				'random_code'    => '',
				'raw'            => [],
				'error'          => '這張訂單的發票資料有問題，沒有送給 Giveme。請檢查訂單的金額和發票資料，再回到這張訂單按一次開立。',
			];
		}

		$response = $this->is_b2b( $invoice_data )
			? $client->issue_b2b( $payload )
			: $client->issue_b2c( $payload );

		return $this->normalize_issue_response( $response, $client );
	}

	/**
	 * 這張訂單之前送出時是不是中斷，或沒有收到明確結果。Giveme 認不出重複的請求，這種不能自動再送。
	 *
	 * 先看 Giveme 的回應；沒有送出的，回應是空的 []。中途中斷的沒有回應，看 YS CART 寫的說明。
	 *
	 * @param array<int,object> $invoices 這張訂單的發票紀錄。
	 */
	protected static function may_be_issued( array $invoices ): bool {
		foreach ( $invoices as $invoice ) {
			if ( self::ID !== $invoice->provider || 'failed' !== $invoice->status ) {
				continue;
			}

			$raw   = json_decode( (string) ( $invoice->raw_response ?? '' ), true );
			$error = (string) ( $invoice->error_message ?? '' );
			if ( ( is_array( $raw ) && [] !== $raw && self::NOT_SENT !== $raw && ! YSGivemeApiResponse::from_json( (string) $invoice->raw_response )->is_conclusive() )
				|| str_contains( $error, self::UNCLEAR_RESULT )
				|| 1 === preg_match( '/^(?:pending_timeout|Giveme API (?:network|parse)_error)/', $error ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * 整理沒有開成的發票紀錄。
	 *
	 * YS CART 每小時會重試失敗的發票。結果不明的、設定要先改好的，把這張訂單每一筆的重試次數記滿，由店家處理；
	 * 其他 Giveme 明確說失敗的，照 YS CART 設定的次數重試。
	 */
	public static function settle_failed_invoice( $order_id, $invoice_id, $invoice ): void {
		$invoice = (array) $invoice;
		// raw_response 是空字串的，是 YS CART 還沒呼叫本外掛就停下的，照舊重試。
		$raw = (string) ( $invoice['raw_response'] ?? '' );
		if ( self::ID !== ( $invoice['provider'] ?? '' ) || '' === $raw ) {
			return;
		}

		if ( self::NOT_SENT === json_decode( $raw, true ) ) {
			// 沒有送出，不是開立失敗。移除這一筆，訂單維持「還沒有發票」，後台和顧客都不會看到失敗。
			global $wpdb;
			$wpdb->delete( YSInvoice::table(), [ 'id' => (int) $invoice_id, 'status' => 'failed' ] );
			return;
		}

		$response = YSGivemeApiResponse::from_json( $raw );
		if ( ! $response->is_conclusive() || YSGivemeErrorCodes::is_setup_problem( $response->message() ) ) {
			foreach ( YSInvoice::find_by_order( (int) $order_id ) as $row ) {
				if ( self::ID === $row->provider && 'failed' === $row->status ) {
					YSInvoice::update( (int) $row->id, [ 'retry_count' => 99 ] );
				}
			}
		} elseif ( wp_doing_cron() ) {
			// 重試又失敗時，YS CART 會另開一筆、次數從 0 算起。新的這筆記滿，只由原本那一筆算次數，才不會越送越多。
			YSInvoice::update( (int) $invoice_id, [ 'retry_count' => 99 ] );
		}

		$error = (string) ( $invoice['error_message'] ?? '' );
		if ( ! YSGivemePlugin::supports_auto() ) {
			// 完整原因寫進訂單紀錄給店家看。
			YSOrderAdmin::log_order_event( (int) $order_id, 'invoice_failed', [ 'message' => $error ] );
			YSInvoice::update( (int) $invoice_id, [ 'error_message' => self::NOT_ISSUED_YET ] );
		} elseif ( str_contains( $error, self::UNCLEAR_RESULT ) ) {
			// 自動開立的紀錄前面多了 YS CART 的記號，畫面會說成「供應商拒絕開立」，這裡只留說明。
			YSInvoice::update( (int) $invoice_id, [ 'error_message' => self::UNCLEAR_RESULT ] );
		}
	}

	/**
	 * @return array{success:bool,raw:array,error:?string}
	 */
	public function void_invoice( string $invoice_number, string $reason = '' ): array {
		$client = $this->build_client();
		if ( null === $client ) {
			return [
				'success' => false,
				'raw'     => [],
				'error'   => YSGivemeErrorCodes::not_configured( '作廢' ),
			];
		}

		$invoice_number = trim( $invoice_number );
		if ( '' === $invoice_number ) {
			return [
				'success' => false,
				'raw'     => [],
				'error'   => self::NO_INVOICE_NUMBER,
			];
		}

		$response = $client->void( $invoice_number, '' !== trim( $reason ) ? $reason : 'YS CART void invoice' );
		if ( $response->success() ) {
			return [
				'success' => true,
				'raw'     => $response->to_array(),
				'error'   => null,
			];
		}

		return [
			'success' => false,
			'raw'     => $response->to_array(),
			'error'   => $response->has_result() ? YSGivemeErrorCodes::rejected( $response->message(), '作廢' ) : self::UNCLEAR_VOID,
		];
	}

	/**
	 * @return array{success:bool,status:string,raw:array,error:?string}
	 */
	public function query_invoice( string $invoice_number ): array {
		$client = $this->build_client();
		if ( null === $client ) {
			return [
				'success' => false,
				'status'  => 'unknown',
				'raw'     => [],
				'error'   => YSGivemeErrorCodes::not_configured( '查詢' ),
			];
		}

		$invoice_number = trim( $invoice_number );
		if ( '' === $invoice_number ) {
			return [
				'success' => false,
				'status'  => 'unknown',
				'raw'     => [],
				'error'   => self::NO_INVOICE_NUMBER,
			];
		}

		$response = $client->query( $invoice_number );
		if ( ! $response->success() ) {
			return [
				'success' => false,
				'status'  => 'unknown',
				'raw'     => $response->to_array(),
				'error'   => $response->has_result() ? YSGivemeErrorCodes::rejected( $response->message(), '查詢' ) : self::UNCLEAR_QUERY,
			];
		}

		return [
			'success' => true,
			'status'  => $this->map_query_status( $response ),
			'raw'     => $response->to_array(),
			'error'   => null,
		];
	}

	/**
	 * Giveme's observed Woo plugin does not expose a customer print/file endpoint.
	 *
	 * @param string              $invoice_number
	 * @param array<string,mixed> $context
	 * @return array{success:bool,file_url:string,raw:?array,error:?string}
	 */
	public function get_customer_invoice_url( string $invoice_number, array $context = [] ): array {
		unset( $invoice_number, $context );

		return [
			'success'  => false,
			'file_url' => '',
			'raw'      => null,
			'error'    => 'Giveme print/file API is unsupported by this provider.',
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public function get_settings(): array {
		return $this->prepare_settings( get_option( self::OPTION_SETTINGS, [] ) );
	}

	/**
	 * 補上預設值、解開密碼。
	 *
	 * @return array<string,mixed>
	 */
	protected function prepare_settings( mixed $stored ): array {
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}

		$defaults = [];
		foreach ( $this->get_settings_fields() as $field ) {
			$defaults[ (string) $field['key'] ] = $field['default'] ?? '';
		}

		$settings = array_merge( $defaults, $stored );
		if ( isset( $settings['password'] ) ) {
			$settings['password'] = $this->decrypt_password( (string) $settings['password'] );
		}

		return $settings;
	}

	public function password_needs_reentry(): bool {
		$stored = get_option( self::OPTION_SETTINGS, [] );
		$raw    = is_array( $stored ) ? trim( (string) ( $stored['password'] ?? '' ) ) : '';
		if ( '' === $raw || ! class_exists( YSCrypto::class ) || ! $this->looks_encrypted( $raw ) ) {
			return false;
		}

		try {
			return '' === YSCrypto::decrypt_from_storage( $raw );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	private function build_client(): ?YSGivemeApiClient {
		$settings = $this->get_settings();
		$uncode   = trim( (string) ( $settings['uncode'] ?? '' ) );
		$idno     = trim( (string) ( $settings['idno'] ?? '' ) );
		$password = trim( (string) ( $settings['password'] ?? '' ) );

		if ( '' === $uncode || '' === $idno || '' === $password ) {
			return null;
		}

		return new YSGivemeApiClient( $uncode, $idno, $password, '1' === (string) ( $settings['debug_log'] ?? '0' ) );
	}

	/**
	 * @param array<string,mixed> $invoice_data
	 * @return array<string,mixed>
	 */
	private function build_issue_payload( array $invoice_data, string $tax_type ): array {
		$is_b2b       = $this->is_b2b( $invoice_data );
		$total_fee    = (int) round( (float) ( $invoice_data['total_amount'] ?? 0 ) );
		$tax_amount   = $this->resolve_tax_amount( $invoice_data, $tax_type, $total_fee );
		$buyer_name   = trim( (string) ( $invoice_data['buyer_name'] ?? '' ) );
		$buyer_email  = trim( (string) ( $invoice_data['buyer_email'] ?? '' ) );
		$buyer_tax_id = trim( (string) ( $invoice_data['buyer_tax_id'] ?? '' ) );

		$today = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Taipei' ) );

		$payload = [
			'datetime'     => $today->format( 'Y-m-d' ),
			'email'        => $buyer_email,
			'taxType'      => $tax_type,
			'amount'       => (string) $tax_amount,
			'totalFee'     => (string) $total_fee,
			'customerName' => '' !== $buyer_name ? $this->truncate( $buyer_name, 60 ) : ( $is_b2b ? '公司戶' : '消費者' ),
			'items'        => $this->build_items_payload( $invoice_data, $tax_type ),
		];

		$amount_key = $this->amount_key_for_tax_type( $tax_type, $is_b2b );
		$payload[ $amount_key ] = (string) ( 'sales' === $amount_key ? $this->resolve_sales_amount( $tax_type, $total_fee, $tax_amount ) : $total_fee );

		if ( $is_b2b ) {
			$payload['phone']    = $buyer_tax_id;
			$payload['taxState'] = 0;
			$payload['state']    = '0';

			return $payload;
		}

		$carrier     = (string) ( $invoice_data['carrier_type'] ?? '' );
		$carrier_id  = trim( (string) ( $invoice_data['carrier_id'] ?? '' ) );
		$donate_code = trim( (string) ( $invoice_data['donate_code'] ?? '' ) );

		if ( 'donate' === $carrier && '' !== $donate_code ) {
			$payload['donationCode'] = $donate_code;
			$payload['state']        = '1';
			return $payload;
		}

		$payload['state'] = '0';
		$giveme_carrier  = $this->map_carrier_type( $carrier );
		if ( '' !== $giveme_carrier && '' !== $carrier_id ) {
			if ( '0' === $giveme_carrier ) {
				$payload['orderCode'] = $carrier_id;
			} else {
				$payload['phone'] = $carrier_id;
			}
		}

		return $payload;
	}

	/**
	 * @param array<string,mixed> $invoice_data
	 * @return array<int,array{name:string,money:int,number:int,tax_type:string}>
	 */
	private function build_items_payload( array $invoice_data, string $tax_type ): array {
		$items_raw = (array) ( $invoice_data['items'] ?? [] );
		$total_fee = (int) round( (float) ( $invoice_data['total_amount'] ?? 0 ) );
		$items     = [];
		$sum       = 0;

		foreach ( $items_raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$qty         = max( 1, (int) ( $item['qty'] ?? $item['quantity'] ?? 1 ) );
			$line_amount = $this->line_amount( $item );
			$money       = (int) round( $line_amount / $qty );
			$name        = $this->clean_item_name( (string) ( $item['name'] ?? '商品' ) );

			$items[] = [
				'name'     => $name,
				'money'    => $money,
				'number'   => $qty,
				'tax_type' => $tax_type,
			];
			$sum += $money * $qty;
		}

		if ( [] === $items ) {
			$items[] = [
				'name'     => '商品',
				'money'    => $total_fee,
				'number'   => 1,
				'tax_type' => $tax_type,
			];
			$sum = $total_fee;
		}

		// balance rounding, discount, shipping, or fee delta to Giveme totalFee.
		$delta = $total_fee - $sum;
		if ( 0 !== $delta ) {
			$items[] = [
				'name'     => $delta > 0 ? '調整' : '折扣',
				'money'    => $delta,
				'number'   => 1,
				'tax_type' => $tax_type,
			];
		}

		return $items;
	}

	/**
	 * @param array<string,mixed> $invoice_data
	 */
	private function is_b2b( array $invoice_data ): bool {
		return 'company' === (string) ( $invoice_data['buyer_type'] ?? 'personal' )
			&& '' !== trim( (string) ( $invoice_data['buyer_tax_id'] ?? '' ) );
	}

	/**
	 * @param array<string,mixed> $invoice_data
	 */
	private function map_tax_type( array $invoice_data ): string {
		$explicit = (string) ( $invoice_data['tax_type'] ?? '' );
		if ( in_array( $explicit, [ self::TAX_TYPE_TAXABLE, self::TAX_TYPE_ZERO, self::TAX_TYPE_FREE ], true ) ) {
			return $explicit;
		}

		$country = strtoupper( trim( (string) ( $invoice_data['buyer_country'] ?? '' ) ) );
		if ( '' !== $country && ! in_array( $country, [ 'TW', 'ROC', 'TAIWAN' ], true ) ) {
			return $this->validated_tax_type( (string) ( $this->get_settings()['oversea_tax_type'] ?? self::TAX_TYPE_ZERO ), self::TAX_TYPE_ZERO );
		}

		return $this->validated_tax_type( (string) ( $this->get_settings()['default_tax_type'] ?? self::TAX_TYPE_TAXABLE ), self::TAX_TYPE_TAXABLE );
	}

	/**
	 * 這張發票的項目用到哪些課稅別（不重複）。
	 *
	 * 商品頁設成零稅率或免稅的照商品頁；其他商品、運費、手續費照設定。0 元的列不會影響課稅別。
	 *
	 * @param array<string,mixed> $invoice_data
	 * @return non-empty-list<string>
	 */
	private function invoice_tax_types( array $invoice_data ): array {
		$default = $this->map_tax_type( $invoice_data );
		$types   = [];

		foreach ( (array) ( $invoice_data['items'] ?? [] ) as $item ) {
			if ( ! is_array( $item ) || 0 === $this->line_amount( $item ) ) {
				continue;
			}
			$types[] = $this->product_tax_type( $item ) ?? $default;
		}

		return [] === $types ? [ $default ] : array_values( array_unique( $types ) );
	}

	/**
	 * 有兩種以上課稅別、沒有送出時給店家的說明：只差在運費或手續費，和商品本身就不同，處理方法不一樣。
	 *
	 * @param array<string,mixed>    $invoice_data
	 * @param non-empty-list<string> $tax_types
	 */
	private function mixed_tax_message( array $invoice_data, array $tax_types ): string {
		$is_goods = static fn ( mixed $item ): bool => is_array( $item ) && 'order_item' === ( $item['source']['kind'] ?? 'order_item' );
		$goods    = $this->invoice_tax_types( [ 'items' => array_filter( (array) $invoice_data['items'], $is_goods ) ] + $invoice_data );
		$labels   = static fn ( array $types ): string => implode( '、', array_map( static fn ( string $type ): string => self::TAX_TYPE_LABELS[ $type ], $types ) );
		$by_hand  = '請到 Giveme 後台分開開立，再回訂單頁按「已在發票平台手動開立」。';

		if ( 1 === count( $goods ) ) {
			return sprintf(
				'商品是%1$s，運費或手續費是%2$s，一張發票只能有一種課稅別，所以沒有送出。如果店裡只賣%1$s商品，把 Giveme 設定的「預設課稅別」改成%1$s，再回來開立；如果也賣其他課稅別的商品，%3$s',
				$labels( $goods ),
				$labels( array_values( array_diff( $tax_types, $goods ) ) ),
				$by_hand
			);
		}

		return sprintf( '這張訂單的商品有%s，一張發票只能有一種課稅別，所以沒有送出。%s商品頁沒有設成零稅率或免稅的，照 Giveme 設定的「預設課稅別」。', $labels( $goods ), $by_hand );
	}

	/**
	 * 商品頁的稅別換成 Giveme 的課稅別；不是零稅率或免稅時回 null。
	 *
	 * YS CART 的編號是 1 應稅、2 零稅率、3 免稅，和 Giveme 的 0、1、2 不同。YS CART 的「應稅」是每個商品的預設值，
	 * 看不出店家有沒有設定過，所以當作沒有另外設定。
	 *
	 * @param array<string,mixed> $item
	 */
	private function product_tax_type( array $item ): ?string {
		$source = is_array( $item['source'] ?? null ) ? $item['source'] : [];

		return match ( (string) ( $source['tax_type'] ?? '' ) ) {
			'2'     => self::TAX_TYPE_ZERO,
			'3'     => self::TAX_TYPE_FREE,
			default => null,
		};
	}

	/**
	 * @param array<string,mixed> $item
	 */
	private function line_amount( array $item ): int {
		return (int) round( (float) ( $item['amount'] ?? $item['line_total'] ?? $item['subtotal'] ?? 0 ) );
	}

	private function validated_tax_type( string $tax_type, string $default ): string {
		return in_array( $tax_type, [ self::TAX_TYPE_TAXABLE, self::TAX_TYPE_ZERO, self::TAX_TYPE_FREE ], true ) ? $tax_type : $default;
	}

	private function amount_key_for_tax_type( string $tax_type, bool $is_b2b ): string {
		if ( self::TAX_TYPE_ZERO === $tax_type ) {
			return $is_b2b ? 'sales' : 'zeroAmount';
		}

		if ( self::TAX_TYPE_FREE === $tax_type ) {
			return $is_b2b ? 'sales' : 'freeAmount';
		}

		return 'sales';
	}

	private function resolve_tax_amount( array $invoice_data, string $tax_type, int $total_fee ): int {
		if ( self::TAX_TYPE_TAXABLE !== $tax_type ) {
			return 0;
		}

		$tax_amount = (int) round( (float) ( $invoice_data['tax_amount'] ?? 0 ) );
		if ( $tax_amount > 0 ) {
			return $tax_amount;
		}

		$sales = (int) round( $total_fee / 1.05 );
		return max( 0, $total_fee - $sales );
	}

	private function resolve_sales_amount( string $tax_type, int $total_fee, int $tax_amount ): int {
		if ( self::TAX_TYPE_TAXABLE === $tax_type ) {
			return max( 0, $total_fee - $tax_amount );
		}

		return $total_fee;
	}

	private function map_carrier_type( string $local ): string {
		$map = [
			'member' => '0',
			'mobile' => '1',
			'cdc'    => '2',
		];

		return $map[ $local ] ?? '';
	}

	private function normalize_issue_response( YSGivemeApiResponse $response, ?YSGivemeApiClient $client = null ): array {
		if ( $response->success() && '' !== $response->invoice_number() ) {
			$invoice_number = $response->invoice_number();
			$raw            = $response->to_array();
			$random_code    = $this->extract_random_code( $response );

			if ( '' === $random_code && null !== $client ) {
				$query_response = $client->query( $invoice_number );
				if ( $query_response->success() ) {
					$query_raw   = $query_response->to_array();
					$query_code  = $this->extract_random_code( $query_response );
					$random_code = '' !== $query_code ? $query_code : $random_code;
					$raw         = [
						'issue' => $raw,
						'query' => $query_raw,
					];
				}
			}

			return [
				'success'        => true,
				'invoice_number' => $invoice_number,
				'random_code'    => $random_code,
				'raw'            => $raw,
				'error'          => null,
			];
		}

		return [
			'success'        => false,
			'invoice_number' => '',
			'random_code'    => '',
			'raw'            => $response->to_array(),
			'error'          => $response->is_conclusive() ? YSGivemeErrorCodes::rejected( $response->message(), '開立' ) : self::UNCLEAR_RESULT,
		];
	}

	private function extract_random_code( YSGivemeApiResponse $response ): string {
		return $response->get( 'randomCode', $response->get( 'random_code', $response->get( 'RandomNumber', '' ) ) );
	}

	private function map_query_status( YSGivemeApiResponse $response ): string {
		$status = strtolower( trim( $response->get( 'status', $response->get( 'state', '' ) ) ) );

		switch ( $status ) {
			case '0':
			case 'issued':
			case 'success':
			case 'normal':
				return 'issued';
			case '1':
			case 'void':
			case 'voided':
			case 'cancelled':
				return 'voided';
			case 'pending':
				return 'pending';
			case 'failed':
			case 'error':
				return 'failed';
			default:
				return 'unknown';
		}
	}

	private function decrypt_password( string $password ): string {
		$password = trim( $password );
		if ( '' === $password || ! class_exists( YSCrypto::class ) || ! $this->looks_encrypted( $password ) ) {
			return $password;
		}

		try {
			return YSCrypto::decrypt_from_storage( $password );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	private function looks_encrypted( string $value ): bool {
		$decoded = base64_decode( $value, true );

		return false !== $decoded && strlen( $decoded ) >= 28;
	}

	private function clean_item_name( string $name ): string {
		$name = str_replace( '|', '', trim( $name ) );
		$name = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $name );

		return '' !== $name ? $this->truncate( $name, 80 ) : '商品';
	}

	private function truncate( string $value, int $max ): string {
		if ( mb_strlen( $value, 'UTF-8' ) <= $max ) {
			return $value;
		}

		return mb_substr( $value, 0, $max, 'UTF-8' );
	}
}
