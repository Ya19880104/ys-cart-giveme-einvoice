<?php
/**
 * Giveme API client.
 *
 * @package YangSheep\GivemeEInvoice\Api
 */

namespace YangSheep\GivemeEInvoice\Api;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Utils\YSLogger;

final class YSGivemeApiClient {

	private const ENDPOINT     = 'https://www.giveme.com.tw/invoice.do';
	private const HTTP_TIMEOUT = 30;

	private string $uncode;
	private string $idno;
	private string $password;

	public function __construct( string $uncode, string $idno, string $password ) {
		$this->uncode   = trim( $uncode );
		$this->idno     = trim( $idno );
		$this->password = trim( $password );
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	public function issue_b2c( array $payload ): YSGivemeApiResponse {
		return $this->http_post( 'addB2C', $payload, 'issue_b2c' );
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	public function issue_b2b( array $payload ): YSGivemeApiResponse {
		return $this->http_post( 'addB2B', $payload, 'issue_b2b' );
	}

	public function void( string $invoice_number, string $reason = '' ): YSGivemeApiResponse {
		return $this->http_post(
			'cancelInvoice',
			[
				'code'   => trim( $invoice_number ),
				'remark' => mb_substr( trim( $reason ), 0, 200 ),
			],
			'void'
		);
	}

	public function query( string $invoice_number ): YSGivemeApiResponse {
		return $this->http_post(
			'query',
			[
				'code' => trim( $invoice_number ),
			],
			'query'
		);
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	private function http_post( string $action, array $payload, string $op ): YSGivemeApiResponse {
		$payload = $this->with_auth_fields( $payload );
		$body    = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $body || '' === $body ) {
			return YSGivemeApiResponse::from_network_error( 'Giveme request payload cannot be encoded as JSON.' );
		}

		$url = self::ENDPOINT . '?action=' . rawurlencode( $action );

		$this->log_request( $op, $url, $payload );

		$response = wp_remote_post(
			$url,
			[
				'timeout'     => self::HTTP_TIMEOUT,
				'sslverify'   => true,
				'redirection' => 0,
				'headers'     => [
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json, text/plain;q=0.9',
				],
				'body'        => $body,
				'user-agent'  => 'YS CART Giveme Provider/' . ( defined( 'YS_GIVEME_EINVOICE_VERSION' ) ? YS_GIVEME_EINVOICE_VERSION : '0.1.0' ),
			]
		);

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$this->log_error( $op, $message );
			return YSGivemeApiResponse::from_network_error( 'network: ' . $message );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$resp_body = (string) wp_remote_retrieve_body( $response );
		if ( $http_code < 200 || $http_code >= 300 ) {
			$this->log_error( $op, sprintf( 'HTTP %d', $http_code ) );
			return YSGivemeApiResponse::from_network_error( sprintf( 'http_status: %d', $http_code ) );
		}

		if ( '' === trim( $resp_body ) ) {
			$this->log_error( $op, 'empty response body' );
			return YSGivemeApiResponse::from_network_error( 'empty body' );
		}

		$result = YSGivemeApiResponse::from_json( $resp_body );
		$this->log_response( $op, $result );

		return $result;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	private function with_auth_fields( array $payload ): array {
		$time_stamp = (string) (int) round( microtime( true ) * 1000 );

		return array_merge(
			[
				'timeStamp' => $time_stamp,
				'uncode'    => $this->uncode,
				'idno'      => $this->idno,
				'sign'      => $this->sign( $time_stamp ),
			],
			$payload
		);
	}

	private function sign( string $time_stamp ): string {
		return strtoupper( md5( $time_stamp . $this->idno . $this->password ) );
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	private function redact_payload( array $payload ): array {
		foreach ( [ 'password', 'sign' ] as $secret_key ) {
			if ( array_key_exists( $secret_key, $payload ) ) {
				$payload[ $secret_key ] = '***';
			}
		}

		return $payload;
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	private function log_request( string $op, string $url, array $payload ): void {
		if ( ! class_exists( YSLogger::class ) ) {
			return;
		}

		YSLogger::info(
			'giveme-api',
			sprintf( '[%s] request', $op ),
			[
				'op'      => $op,
				'endpoint' => $url,
				'uncode'  => $this->uncode,
				'idno'    => $this->idno,
				'payload' => $this->redact_payload( $payload ),
			]
		);
	}

	private function log_response( string $op, YSGivemeApiResponse $response ): void {
		if ( ! class_exists( YSLogger::class ) ) {
			return;
		}

		$context = [
			'op'      => $op,
			'success' => $response->success(),
			'status'  => $response->status(),
			'message' => $response->message(),
			'raw'     => $this->redact_payload( $response->to_array() ),
		];

		if ( $response->success() ) {
			YSLogger::info( 'giveme-api', sprintf( '[%s] success', $op ), $context );
			return;
		}

		YSLogger::warning( 'giveme-api', sprintf( '[%s] failed', $op ), $context );
	}

	private function log_error( string $op, string $message ): void {
		if ( ! class_exists( YSLogger::class ) ) {
			return;
		}

		YSLogger::error(
			'giveme-api',
			sprintf( '[%s] %s', $op, $message ),
			[
				'op'     => $op,
				'uncode' => $this->uncode,
				'idno'   => $this->idno,
			]
		);
	}
}
