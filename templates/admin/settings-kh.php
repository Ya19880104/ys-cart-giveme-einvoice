<?php
/** YS CART 3.x 重做頁的設定畫面；較舊的 YS CART 用 settings.php。 */

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial as Button;
use YangSheep\Ecommerce\Admin\Partials\YSAdminCardPartial as Card;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFieldPartial as Field;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFormPartial as Form;
use YangSheep\Ecommerce\Admin\Partials\YSAdminLayoutPartial as Layout;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNavTabsPartial as NavTabs;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial as Notice;
use YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin;

$field_map = [];
foreach ( $fields as $field ) {
	$key = (string) ( $field['key'] ?? '' );
	if ( '' !== $key ) {
		$field_map[ $key ] = $field;
	}
}
$groups = [
	'api' => [ esc_html__( 'API 憑證', 'ys-cart-giveme-einvoice' ), esc_html__( '輸入 Giveme 電子發票後台提供的簽章資料。', 'ys-cart-giveme-einvoice' ), [ 'uncode', 'idno', 'password' ] ],
	'tax' => [ esc_html__( '課稅設定', 'ys-cart-giveme-einvoice' ), esc_html__( '開立發票時使用的課稅別。', 'ys-cart-giveme-einvoice' ), [ 'default_tax_type', 'oversea_tax_type' ] ],
	'carriers' => [ esc_html__( '載具與捐贈', 'ys-cart-giveme-einvoice' ), esc_html__( '控制前台可選用的發票歸戶方式。', 'ys-cart-giveme-einvoice' ), [ 'enable_member_carrier', 'enable_mobile_carrier', 'enable_cdc_carrier', 'enable_donate' ] ],
	'advanced' => [ esc_html__( '進階設定', 'ys-cart-giveme-einvoice' ), esc_html__( '日誌會遮住帳號、密碼、簽章、姓名、電話、地址、Email 和載具。', 'ys-cart-giveme-einvoice' ), [ 'debug_log' ] ],
];
// 有右下通知與原位一行字的 YS CART：存檔成功只跳通知；沒存成跳通知並在表單內留一行紅字；密碼解不開寫在密碼欄下方。
$inline_feedback = YSGivemeAdmin::has_inline_feedback();
$save_error      = $inline_feedback && null !== $notice && 'save_error' === $notice['type'] ? $notice['message'] : '';
$password_error  = $inline_feedback ? YSGivemeAdmin::password_error() : '';
$render_field = static function ( array $field ) use ( $settings, $password_error ): void {
	$key = (string) ( $field['key'] ?? '' );
	if ( '' === $key ) {
		return;
	}
	$type = (string) ( $field['type'] ?? 'text' );
	$value = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : (string) ( $field['default'] ?? '' );
	$attrs = [ 'placeholder' => (string) ( $field['placeholder'] ?? '' ) ];
	$control = [ 'type' => 'input', 'name' => $key, 'value' => $value ];
	if ( 'toggle' === $type ) {
		$control = [ 'type' => 'toggle', 'name' => $key, 'value' => '1', 'checked' => '1' === $value ];
		$attrs = [];
	} elseif ( 'select' === $type ) {
		$control['type'] = 'select';
		$control['options'] = (array) ( $field['options'] ?? [] );
		$attrs = [];
	} elseif ( 'password' === $type ) {
		$control['input_type'] = 'password';
		$control['value'] = '';
		$attrs = [ 'placeholder' => '' !== $value ? esc_html__( '已儲存密碼，留空則不變更', 'ys-cart-giveme-einvoice' ) : $attrs['placeholder'], 'autocomplete' => 'new-password', 'spellcheck' => 'false' ];
	} elseif ( 'textarea' === $type ) {
		$control['type'] = 'textarea';
		$control['rows'] = 4;
	}
	$control['attrs'] = $attrs;
	// 舊模板只有視覺上的必填標記，這裡同樣不新增瀏覽器驗證。
	$label = (string) ( $field['label'] ?? $key ) . ( ! empty( $field['required'] ) ? esc_html__( '（必填）', 'ys-cart-giveme-einvoice' ) : '' );
	Field::open( [ 'label' => $label, 'for' => 'ys-ec-giveme-' . sanitize_html_class( $key ), 'hint' => (string) ( $field['description'] ?? '' ), 'error' => 'password' === $type ? $password_error : '', 'control' => $control ] );
	Field::close();
};

Layout::stack_open();
if ( null !== $notice && ! $inline_feedback ) {
	Notice::render( [ 'tone' => 'success' === $notice['type'] ? 'success' : 'danger', 'text' => $notice['message'] ] );
} elseif ( null !== $notice && 'error' !== $notice['type'] ) {
	Notice::feedback( [
		'tone'       => 'success' === $notice['type'] ? 'success' : 'danger',
		'text'       => $notice['message'],
		'query_keys' => [ 'ys_ec_giveme_saved', 'ys_ec_giveme_save_failed' ],
	] );
}
NavTabs::render( [ 'items' => [
	[ 'label' => esc_html__( 'API', 'ys-cart-giveme-einvoice' ), 'href' => '#ys-ec-giveme-api', 'active' => true ],
	[ 'label' => esc_html__( '課稅', 'ys-cart-giveme-einvoice' ), 'href' => '#ys-ec-giveme-tax' ],
	[ 'label' => esc_html__( '載具', 'ys-cart-giveme-einvoice' ), 'href' => '#ys-ec-giveme-carriers' ],
	[ 'label' => esc_html__( '進階', 'ys-cart-giveme-einvoice' ), 'href' => '#ys-ec-giveme-advanced' ],
], 'a11y' => [ 'aria_label' => esc_html__( 'Giveme 設定分頁', 'ys-cart-giveme-einvoice' ) ] ] );
Form::render( [
	'id' => 'ys-ec-giveme-settings-form',
	'action' => admin_url( 'admin-post.php' ),
	'hidden' => [ 'action' => YSGivemeAdmin::ADMIN_POST_ACTION ],
	'attrs' => [ 'aria-label' => esc_html__( 'Giveme 電子發票', 'ys-cart-giveme-einvoice' ) ],
	'body' => static function () use ( $enabled, $groups, $field_map, $render_field, $save_error ): void {
		wp_nonce_field( YSGivemeAdmin::NONCE_ACTION );
		Card::open( [ 'title' => esc_html__( 'Giveme 電子發票', 'ys-cart-giveme-einvoice' ), 'description' => esc_html__( '啟用後，YS CART 會將電子發票開立、作廢與查詢交由 Giveme provider 處理。', 'ys-cart-giveme-einvoice' ) ] );
		if ( '' !== $save_error ) {
			Notice::line( [ 'tone' => 'danger', 'text' => $save_error ] );
		}
		Field::open( [ 'label' => esc_html__( '啟用 provider', 'ys-cart-giveme-einvoice' ), 'for' => 'ys-ec-giveme-enabled', 'hint' => YSGivemeAdmin::manual_issue_hint(), 'control' => [ 'type' => 'toggle', 'name' => YSGivemeAdmin::OPTION_ENABLED, 'value' => '1', 'checked' => $enabled ] ] );
		Field::close();
		Card::close();
		foreach ( $groups as $id => [ $title, $description, $keys ] ) {
			Card::open( [ 'id' => 'ys-ec-giveme-' . $id, 'title' => $title, 'description' => $description ] );
			Layout::stack_open();
			foreach ( $keys as $key ) {
				if ( isset( $field_map[ $key ] ) ) {
					$render_field( $field_map[ $key ] );
				}
			}
			Layout::stack_close();
			Card::close();
		}
		Layout::cluster_open();
		Button::render( [ 'label' => esc_html__( '儲存設定', 'ys-cart-giveme-einvoice' ), 'type' => 'submit', 'variant' => 'primary' ] );
		Layout::cluster_close();
	},
] );
Layout::stack_close();
