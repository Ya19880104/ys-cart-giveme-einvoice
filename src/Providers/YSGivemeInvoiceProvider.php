<?php
/**
 * Giveme invoice provider for YS CART.
 *
 * @package YangSheep\GivemeEInvoice\Providers
 */

namespace YangSheep\GivemeEInvoice\Providers;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Invoice\YSInvoiceProviderInterface;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\GivemeEInvoice\Api\YSGivemeApiClient;
use YangSheep\GivemeEInvoice\Api\YSGivemeApiResponse;
use YangSheep\GivemeEInvoice\Support\YSGivemeErrorCodes;

class YSGivemeInvoiceProvider implements YSInvoiceProviderInterface {

	public const ID = 'giveme';

	public const OPTION_SETTINGS = 'ys_ec_giveme_settings';

	public const OPTION_ENABLED = 'ys_ec_giveme_enabled';

	private const TAX_TYPE_TAXABLE = '0';
	private const TAX_TYPE_ZERO    = '1';
	private const TAX_TYPE_FREE    = '2';

	public function get_id(): string {
		return self::ID;
	}

	public function get_title(): string {
		return 'Giveme 電子發票';
	}

	public function is_enabled(): bool {
		if ( '1' !== (string) get_option( self::OPTION_ENABLED, '0' ) ) {
			return false;
		}

		$settings = $this->get_settings();

		return '' !== trim( (string) ( $settings['uncode'] ?? '' ) )
			&& '' !== trim( (string) ( $settings['idno'] ?? '' ) )
			&& '' !== trim( (string) ( $settings['password'] ?? '' ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_settings_fields(): array {
		return [
			[
				'key'         => 'uncode',
				'label'       => '統一編號 uncode',
				'type'        => 'text',
				'required'    => true,
				'placeholder' => '請輸入 Giveme 統一編號',
				'description' => '由 Giveme 電子發票後台提供。',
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
				'options'     => [
					self::TAX_TYPE_TAXABLE => '應稅',
					self::TAX_TYPE_ZERO    => '零稅率',
					self::TAX_TYPE_FREE    => '免稅',
				],
				'description' => 'YS CART 未提供商品稅別時使用。',
				'default'     => self::TAX_TYPE_TAXABLE,
			],
			[
				'key'         => 'oversea_tax_type',
				'label'       => '海外訂單課稅別',
				'type'        => 'select',
				'required'    => false,
				'options'     => [
					self::TAX_TYPE_TAXABLE => '應稅',
					self::TAX_TYPE_ZERO    => '零稅率',
					self::TAX_TYPE_FREE    => '免稅',
				],
				'description' => '當 invoice_data 提供非 TW/ROC 國別時使用。',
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
				'description' => '僅紀錄已遮蔽 sign/password 的 request 與 response 摘要。',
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
		$client = $this->build_client();
		if ( null === $client ) {
			return [
				'success'        => false,
				'invoice_number' => '',
				'random_code'    => '',
				'raw'            => [],
				'error'          => 'Giveme uncode, idno, or password is not configured.',
			];
		}

		try {
			$payload = $this->build_issue_payload( $invoice_data );
		} catch ( \Throwable $e ) {
			return [
				'success'        => false,
				'invoice_number' => '',
				'random_code'    => '',
				'raw'            => [],
				'error'          => 'Giveme payload build failed: ' . $e->getMessage(),
			];
		}

		$response = $this->is_b2b( $invoice_data )
			? $client->issue_b2b( $payload )
			: $client->issue_b2c( $payload );

		return $this->normalize_issue_response( $response, $client );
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
				'error'   => 'Giveme uncode, idno, or password is not configured.',
			];
		}

		$invoice_number = trim( $invoice_number );
		if ( '' === $invoice_number ) {
			return [
				'success' => false,
				'raw'     => [],
				'error'   => 'Invoice number is required.',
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
			'error'   => YSGivemeErrorCodes::translate( $response->status(), $response->message() ),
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
				'error'   => 'Giveme uncode, idno, or password is not configured.',
			];
		}

		$invoice_number = trim( $invoice_number );
		if ( '' === $invoice_number ) {
			return [
				'success' => false,
				'status'  => 'unknown',
				'raw'     => [],
				'error'   => 'Invoice number is required.',
			];
		}

		$response = $client->query( $invoice_number );
		if ( ! $response->success() ) {
			return [
				'success' => false,
				'status'  => 'unknown',
				'raw'     => $response->to_array(),
				'error'   => YSGivemeErrorCodes::translate( $response->status(), $response->message() ),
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
		$stored = get_option( self::OPTION_SETTINGS, [] );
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

		return new YSGivemeApiClient( $uncode, $idno, $password );
	}

	/**
	 * @param array<string,mixed> $invoice_data
	 * @return array<string,mixed>
	 */
	private function build_issue_payload( array $invoice_data ): array {
		$is_b2b       = $this->is_b2b( $invoice_data );
		$tax_type     = $this->map_tax_type( $invoice_data );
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
			$line_amount = (int) round( (float) ( $item['amount'] ?? $item['line_total'] ?? $item['subtotal'] ?? 0 ) );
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
			'error'          => YSGivemeErrorCodes::translate( $response->status(), $response->message() ),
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
