<?php
/**
 * Giveme provider settings template.
 *
 * @package YangSheep\GivemeEInvoice\Templates
 */

defined( 'ABSPATH' ) || exit;

/** @var array<int,array<string,mixed>> $fields */
/** @var array<string,mixed> $settings */
/** @var bool $enabled */
/** @var array{type:string,message:string}|null $notice */
/** @var array<string,string> $field_errors */

$admin_class = \YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin::class;
$save_url    = admin_url( 'admin-post.php' );

$field_map = [];
foreach ( $fields as $field ) {
	$key = (string) ( $field['key'] ?? '' );
	if ( '' !== $key ) {
		$field_map[ $key ] = $field;
	}
}

$field_groups = [
	'api'      => [
		'title'       => __( 'API 憑證', 'ys-cart-giveme-einvoice' ),
		'description' => __( '輸入 Giveme 電子發票後台提供的簽章資料。', 'ys-cart-giveme-einvoice' ),
		'fields'      => [ 'uncode', 'idno', 'password' ],
	],
	'tax'      => [
		'title'       => __( '課稅設定', 'ys-cart-giveme-einvoice' ),
		'description' => __( '開立發票時使用的課稅別。', 'ys-cart-giveme-einvoice' ),
		'fields'      => [ 'default_tax_type', 'oversea_tax_type' ],
	],
	'carriers' => [
		'title'       => __( '載具與捐贈', 'ys-cart-giveme-einvoice' ),
		'description' => __( '控制前台可選用的發票歸戶方式。', 'ys-cart-giveme-einvoice' ),
		'fields'      => [ 'enable_member_carrier', 'enable_mobile_carrier', 'enable_cdc_carrier', 'enable_donate' ],
	],
	'advanced' => [
		'title'       => __( '進階設定', 'ys-cart-giveme-einvoice' ),
		'description' => __( '日誌會遮住帳號、密碼、簽章、姓名、電話、地址、Email 和載具。', 'ys-cart-giveme-einvoice' ),
		'fields'      => [ 'debug_log' ],
	],
];

$render_field = static function ( array $field ) use ( $settings, $field_errors ): void {
	$key = (string) ( $field['key'] ?? '' );
	if ( '' === $key ) {
		return;
	}

	$label    = (string) ( $field['label'] ?? $key );
	$type     = (string) ( $field['type'] ?? 'text' );
	$required = ! empty( $field['required'] );
	$desc     = (string) ( $field['description'] ?? '' );
	$ph       = (string) ( $field['placeholder'] ?? '' );
	$default  = (string) ( $field['default'] ?? '' );
	$value    = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : $default;
	$field_id = 'ys-ec-giveme-' . sanitize_html_class( $key );
	?>
	<div class="ysca-field">
		<label class="ysca-field__label<?php echo $required ? ' ysca-field__label--required' : ''; ?>" for="<?php echo esc_attr( $field_id ); ?>">
			<?php echo esc_html( $label ); ?>
		</label>

		<?php if ( 'toggle' === $type ) : ?>
			<label class="ysca-switch-label ysca-switch-label--trailing" for="<?php echo esc_attr( $field_id ); ?>">
				<span><?php esc_html_e( '啟用', 'ys-cart-giveme-einvoice' ); ?></span>
				<span class="ysca-switch" aria-hidden="true">
					<input
						type="checkbox"
						name="<?php echo esc_attr( $key ); ?>"
						id="<?php echo esc_attr( $field_id ); ?>"
						value="1"
						<?php checked( '1' === $value ); ?>
					>
					<span class="ysca-switch-slider"></span>
				</span>
			</label>
		<?php elseif ( 'select' === $type ) : ?>
			<select
				name="<?php echo esc_attr( $key ); ?>"
				id="<?php echo esc_attr( $field_id ); ?>"
				class="ysca-select ysca-field--md"
			>
				<?php foreach ( (array) ( $field['options'] ?? [] ) as $option_value => $option_label ) : ?>
					<option value="<?php echo esc_attr( (string) $option_value ); ?>" <?php selected( $value, (string) $option_value ); ?>>
						<?php echo esc_html( (string) $option_label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		<?php elseif ( 'password' === $type ) : ?>
			<input
				type="password"
				name="<?php echo esc_attr( $key ); ?>"
				id="<?php echo esc_attr( $field_id ); ?>"
				class="ysca-input ysca-field--md"
				value=""
				placeholder="<?php echo esc_attr( '' !== $value ? __( '已儲存密碼，留空則不變更', 'ys-cart-giveme-einvoice' ) : $ph ); ?>"
				autocomplete="new-password"
				spellcheck="false"
			>
		<?php elseif ( 'textarea' === $type ) : ?>
			<textarea
				name="<?php echo esc_attr( $key ); ?>"
				id="<?php echo esc_attr( $field_id ); ?>"
				class="ysca-textarea"
				rows="4"
				placeholder="<?php echo esc_attr( $ph ); ?>"
			><?php echo esc_textarea( $value ); ?></textarea>
		<?php else : ?>
			<input
				type="text"
				name="<?php echo esc_attr( $key ); ?>"
				id="<?php echo esc_attr( $field_id ); ?>"
				class="ysca-input ysca-field--md"
				value="<?php echo esc_attr( $value ); ?>"
				placeholder="<?php echo esc_attr( $ph ); ?>"
			>
		<?php endif; ?>

		<?php if ( '' !== $desc ) : ?>
			<p class="description ysca-field__hint"><?php echo esc_html( $desc ); ?></p>
		<?php endif; ?>
<?php if ( isset( $field_errors[ $key ] ) ) : ?>
			<p class="ysca-field__error" role="alert"><?php echo esc_html( $field_errors[ $key ] ); ?></p>
<?php endif; ?>
	</div>
	<?php
};
?>

<?php if ( null !== $notice && 'save_error' === $notice['type'] && class_exists( \YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial::class ) ) : ?>
	<?php \YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial::render( [ 'tone' => 'danger', 'text' => $notice['message'] ] ); ?>
<?php elseif ( null !== $notice ) : ?>
	<?php $notice_class = 'success' === $notice['type'] ? 'notice-success' : 'notice-error'; ?>
	<div class="notice <?php echo esc_attr( $notice_class ); ?> is-dismissible ysca-notice-spaced" role="status">
		<p><?php echo esc_html( $notice['message'] ); ?></p>
	</div>
<?php endif; ?>

<nav class="ysca-tabs ysca-tabs--navigation ysca-tabs--scroll" role="navigation" aria-label="<?php esc_attr_e( 'Giveme 設定分頁', 'ys-cart-giveme-einvoice' ); ?>">
	<a class="ysca-tab ysca-tabs__item ysca-tabs__item--active is-active" href="#ys-ec-giveme-api"><?php esc_html_e( 'API', 'ys-cart-giveme-einvoice' ); ?></a>
	<a class="ysca-tab ysca-tabs__item" href="#ys-ec-giveme-tax"><?php esc_html_e( '課稅', 'ys-cart-giveme-einvoice' ); ?></a>
	<a class="ysca-tab ysca-tabs__item" href="#ys-ec-giveme-carriers"><?php esc_html_e( '載具', 'ys-cart-giveme-einvoice' ); ?></a>
	<a class="ysca-tab ysca-tabs__item" href="#ys-ec-giveme-advanced"><?php esc_html_e( '進階', 'ys-cart-giveme-einvoice' ); ?></a>
</nav>

<form id="ys-ec-giveme-settings-form" method="post" action="<?php echo esc_url( $save_url ); ?>" class="ysca-stack-md" aria-labelledby="ys-ec-giveme-settings-heading">
	<input type="hidden" name="action" value="<?php echo esc_attr( $admin_class::ADMIN_POST_ACTION ); ?>">
	<?php wp_nonce_field( $admin_class::NONCE_ACTION ); ?>

	<section class="ysca-card ysca-card--soft ysca-section" aria-labelledby="ys-ec-giveme-settings-heading">
		<div class="ysca-inline-cluster">
			<div>
				<h2 id="ys-ec-giveme-settings-heading" class="ysca-section__title">
					<?php esc_html_e( 'Giveme 電子發票', 'ys-cart-giveme-einvoice' ); ?>
				</h2>
				<p class="description">
					<?php esc_html_e( '啟用後，YS CART 的電子發票開立、作廢與查詢都交給 Giveme。', 'ys-cart-giveme-einvoice' ); ?>
				</p>
				<p class="description" id="ys-ec-giveme-enabled-hint"><?php echo esc_html( $admin_class::enable_hint() ); ?></p>
			</div>
			<div>
				<label class="ysca-switch-label ysca-switch-label--trailing" for="ys-ec-giveme-enabled">
					<span><?php esc_html_e( '啟用 Giveme 電子發票', 'ys-cart-giveme-einvoice' ); ?></span>
					<span class="ysca-switch" aria-hidden="true">
						<input
							type="checkbox"
							name="<?php echo esc_attr( $admin_class::OPTION_ENABLED ); ?>"
							id="ys-ec-giveme-enabled"
							value="1"
							<?php checked( $enabled ); ?>
						>
						<span class="ysca-switch-slider"></span>
					</span>
				</label>
			</div>
		</div>
	</section>

	<?php foreach ( $field_groups as $section_id => $group ) : ?>
		<section
			id="ys-ec-giveme-<?php echo esc_attr( $section_id ); ?>"
			class="ysca-card ysca-card--soft ysca-section"
			aria-labelledby="ys-ec-giveme-<?php echo esc_attr( $section_id ); ?>-title"
		>
			<div class="ysca-section-head">
				<div>
					<h2 id="ys-ec-giveme-<?php echo esc_attr( $section_id ); ?>-title" class="ysca-section-head__title">
						<?php echo esc_html( (string) $group['title'] ); ?>
					</h2>
					<p class="ysca-section-head__desc">
						<?php echo esc_html( (string) $group['description'] ); ?>
					</p>
				</div>
			</div>
			<div class="ysca-form-grid ysca-form-grid--2">
				<?php
				foreach ( (array) $group['fields'] as $field_key ) {
					if ( isset( $field_map[ $field_key ] ) ) {
						$render_field( $field_map[ $field_key ] );
					}
				}
				?>
			</div>
		</section>
	<?php endforeach; ?>

	<div class="ysca-actions-bar ysca-actions-bar--wrap">
		<button type="submit" class="ysca-btn ysca-btn--primary">
			<?php esc_html_e( '儲存設定', 'ys-cart-giveme-einvoice' ); ?>
		</button>
	</div>
</form>
