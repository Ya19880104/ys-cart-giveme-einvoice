<?php
/**
 * Normalized Giveme API response.
 *
 * @package YangSheep\GivemeEInvoice\Api
 */

namespace YangSheep\GivemeEInvoice\Api;

defined( 'ABSPATH' ) || exit;

final class YSGivemeApiResponse {

	public const STATUS_PARSE_ERROR   = 'parse_error';
	public const STATUS_NETWORK_ERROR = 'network_error';

	/** @var array<string,mixed> */
	private array $raw;

	/**
	 * @param array<string,mixed> $raw
	 */
	private function __construct( array $raw ) {
		$this->raw = $raw;
	}

	public static function from_json( string $body ): self {
		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			return new self( [
				'success' => false,
				'status'  => self::STATUS_PARSE_ERROR,
				'message' => 'Giveme API response is not valid JSON.',
				'body'    => mb_substr( $body, 0, 500 ),
			] );
		}

		return new self( $decoded );
	}

	public static function from_network_error( string $desc ): self {
		return new self( [
			'success' => false,
			'status'  => self::STATUS_NETWORK_ERROR,
			'message' => $desc,
		] );
	}

	public function success(): bool {
		$value = $this->raw['success'] ?? false;

		return true === $value || 1 === $value || '1' === (string) $value || 'true' === strtolower( (string) $value );
	}

	/** Giveme 有明確說成功或失敗。沒有說的，Giveme 可能已經處理了。 */
	public function has_result(): bool {
		return array_key_exists( 'success', $this->raw )
			&& ! in_array( $this->status(), [ self::STATUS_PARSE_ERROR, self::STATUS_NETWORK_ERROR ], true );
	}

	/** 看得出這次開立的結果：明確說失敗，或成功而且有發票號碼。看不出來的，發票可能已經開立。 */
	public function is_conclusive(): bool {
		return $this->has_result() && ( ! $this->success() || '' !== $this->invoice_number() );
	}

	public function status(): string {
		return $this->get( 'status', $this->get( 'result', $this->success() ? 'success' : 'failed' ) );
	}

	public function message(): string {
		foreach ( [ 'message', 'msg', 'desc', 'error', 'error_message' ] as $key ) {
			$value = $this->get( $key );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return $this->success() ? '' : 'Giveme API request failed.';
	}

	public function invoice_number(): string {
		foreach ( [ 'code', 'invoice_number', 'invoiceNumber', 'InvoiceNumber' ] as $key ) {
			$value = $this->get( $key );
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	public function total_fee(): string {
		return $this->get( 'totalFee', $this->get( 'total_fee', '' ) );
	}

	public function get( string $key, string $default = '' ): string {
		if ( ! array_key_exists( $key, $this->raw ) ) {
			return $default;
		}

		$value = $this->raw[ $key ];
		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return $this->raw;
	}
}
