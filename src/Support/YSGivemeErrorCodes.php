<?php
/**
 * 把 Giveme 的失敗回覆寫成店家看得懂的原因和下一步。
 *
 * @package YangSheep\GivemeEInvoice\Support
 */

namespace YangSheep\GivemeEInvoice\Support;

defined( 'ABSPATH' ) || exit;

final class YSGivemeErrorCodes {

	// 設定問題：改好以前，再送也不會成功。Giveme 只回一句文字、沒有代碼，所以看文字分辨。
	private const IP_NOT_ALLOWED = '/白名[單单]|whitelist|(?<![a-z])ip(?![a-z])/iu';

	/** @var array<string,string> Giveme 回覆的文字 => 原因和下一步。載具和條碼的帳號密碼不算設定問題。 */
	private const WRONG_CREDENTIALS = [
		'/[簽签][章名]|(?<![a-z])sign/iu' => '簽章不正確，通常是帳號或密碼填錯。請到 Giveme 設定頁重新填寫並儲存',
		'/^(?!.*(?:載具|條碼|會員)).*(?:[帳账帐][號号]|密[碼码]|password|idno|uncode)/iu' => '統一編號、帳號或密碼不正確。請到 Giveme 設定頁改好並儲存',
	];

	/** Giveme 明確說失敗時的說明；認不出的照 Giveme 的原文。$action 是「開立」「作廢」或「查詢」。 */
	public static function rejected( string $message, string $action ): string {
		if ( '' === $message ) {
			return "Giveme 沒有接受這次{$action}，也沒有回覆原因。請到 Giveme 後台查看，或聯絡 Giveme。";
		}

		$problem = self::setup_problem( $message );

		return "Giveme 沒有接受這次{$action}：" . ( null === $problem ? $message : "{$problem}，再回到這張訂單按一次{$action}。" );
	}

	public static function is_setup_problem( string $message ): bool {
		return null !== self::setup_problem( $message );
	}

	public static function not_configured( string $action ): string {
		return "還沒有填好 Giveme 的統一編號、帳號和密碼。請到 Giveme 設定頁填好並儲存，再回到這張訂單按一次{$action}。";
	}

	private static function setup_problem( string $message ): ?string {
		if ( 1 === preg_match( self::IP_NOT_ALLOWED, $message ) ) {
			$ip = self::ip_in( $message );

			return '' === $ip
				? '網站主機的 IP 還沒有加入 Giveme 的白名單。請聯絡 Giveme 把主機 IP 加進去'
				: "網站主機的 IP（{$ip}）還沒有加入 Giveme 的白名單。請聯絡 Giveme 把這個 IP 加進去";
		}

		foreach ( self::WRONG_CREDENTIALS as $pattern => $problem ) {
			if ( 1 === preg_match( $pattern, $message ) ) {
				return $problem;
			}
		}

		return null;
	}

	/** Giveme 回覆裡的主機 IP；沒有寫，或寫的不是 IP 時回空字串。 */
	private static function ip_in( string $message ): string {
		return 1 === preg_match( '/IP\s*[:：]\s*([0-9a-f:.]+)/iu', $message, $match ) && false !== filter_var( $match[1], FILTER_VALIDATE_IP ) ? $match[1] : '';
	}

	private function __construct() {}
}
