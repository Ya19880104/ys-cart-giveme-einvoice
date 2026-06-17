<?php
/**
 * Giveme API error normalization.
 *
 * @package YangSheep\GivemeEInvoice\Support
 */

namespace YangSheep\GivemeEInvoice\Support;

defined( 'ABSPATH' ) || exit;

final class YSGivemeErrorCodes {

	public static function translate( string $status, string $message = '' ): string {
		$status  = trim( $status );
		$message = trim( $message );

		if ( '' !== $message ) {
			return '' !== $status ? sprintf( 'Giveme API %s: %s', $status, $message ) : $message;
		}

		switch ( $status ) {
			case 'network_error':
				return 'Giveme API network error.';
			case 'parse_error':
				return 'Giveme API returned an invalid response.';
			case '':
				return 'Giveme API request failed.';
			default:
				return 'Giveme API error: ' . $status;
		}
	}

	private function __construct() {}
}
