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

	// 不是設定問題，但看得懂的原因。要說得出哪裡不對才算，只提到統編或字軌的照原文。
	private const WRONG_TAX_ID = '/(?:[統统][編编]|[統统]一[編编][號号]).*(?:[錯错誤误]|不正[確确]|不符|不存在|[無无]效|格式)|(?:查[無无]|[無无]效|[錯错][誤误]).*(?:[統统][編编]|[統统]一[編编][號号])/u';

	private const BUYER = '/[買买][方受]|客[戶户]|[顧顾]客/u';

	private const NUMBERS_NOT_SET = '/字[軌轨].*(?:未|[沒没]有?)[設设]|(?:未|[沒没]有?)[設设].*字[軌轨]/u';

	private const NO_INVOICE_NUMBERS = '/(?:字[軌轨]|[發发]票[號号][碼码]).*(?:用完|用[盡尽]|不足|不[夠够])|字[軌轨].*(?:未|[沒没]有|[無无]|不存在)|(?:未|[沒没]有|[無无]).*字[軌轨]/u';

	/** Giveme 明確說失敗時的說明；認不出的照 Giveme 的原文。$action 是「開立」「作廢」或「查詢」。 */
	public static function rejected( string $message, string $action ): string {
		if ( '' === $message ) {
			return "Giveme 沒有接受這次{$action}，也沒有回覆原因。請到 Giveme 後台查看，或聯絡 Giveme。";
		}

		$problem = self::setup_problem( $message );

		return "Giveme 沒有接受這次{$action}：" . ( null === $problem ? self::other_problem( $message, $action ) : "{$problem}，再回到這張訂單按一次{$action}。" );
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

	/** 統一編號不正確、沒有發票號碼可以用時的原因和下一步；其他的照 Giveme 的原文。自動再送的次數不看這裡。 */
	private static function other_problem( string $message, string $action ): string {
		$issuing = '開立' === $action;

		if ( 1 === preg_match( self::WRONG_TAX_ID, $message ) ) {
			// 作廢和查詢只送店家自己的統一編號；開立公司發票時還會送買方的。
			if ( ! $issuing ) {
				return "統一編號不正確。請到 Giveme 設定頁改好並儲存，再回到這張訂單按一次{$action}。";
			}

			$by_hand = '請跟顧客確認統一編號，到 Giveme 後台開立，再回訂單頁按「已在發票平台手動開立」。';

			return 1 === preg_match( self::BUYER, $message )
				? "買方的統一編號不正確。{$by_hand}"
				: "統一編號不正確。請核對 Giveme 設定頁的統一編號，改好並儲存，再回到這張訂單按一次開立。設定頁沒有錯、訂單開給公司的，{$by_hand}";
		}

		if ( $issuing && 1 === preg_match( self::NUMBERS_NOT_SET, $message ) ) {
			return 'Giveme 那邊還沒有設定這一期的字軌，請到 Giveme 後台設定後，再按「手動開立發票」。';
		}

		if ( $issuing && 1 === preg_match( self::NO_INVOICE_NUMBERS, $message ) ) {
			return '字軌已用完，或這一期的字軌還沒有設定。請到 Giveme 後台補上字軌，再回到這張訂單按一次開立。';
		}

		return $message;
	}

	/** Giveme 回覆裡的主機 IP；沒有寫，或寫的不是 IP 時回空字串。 */
	private static function ip_in( string $message ): string {
		return 1 === preg_match( '/IP\s*[:：]\s*([0-9a-f:.]+)/iu', $message, $match ) && false !== filter_var( $match[1], FILTER_VALIDATE_IP ) ? $match[1] : '';
	}

	private function __construct() {}
}
