<?php
/**
 * Giveme invoice provider manifest for YS CART.
 *
 * @package YangSheep\GivemeEInvoice
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return [
	'id'                 => 'ys_giveme',
	'name'               => 'Giveme 電子發票',
	'description'        => 'Giveme 電子發票 provider，提供 B2C/B2B 開立、作廢與查詢。',
	'version'            => YS_GIVEME_EINVOICE_VERSION,
	'contract_version'   => 1,
	'plugin_file'        => YS_GIVEME_EINVOICE_BASENAME,
	'icon'               => 'dashicons-media-spreadsheet',
	'documentation_url'  => 'https://www.giveme.com.tw/',
	'legacy_setting_key' => 'ys_ec_giveme_enabled',
	'domains'            => [ 'invoice' ],
	'admin_group'        => 'invoice',
	'capabilities'       => [
		'invoice' => [
			'providers' => [
				[
					'id'          => \YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider::ID,
					'label'       => 'Giveme 電子發票',
					'class'       => \YangSheep\GivemeEInvoice\Providers\YSGivemeInvoiceProvider::class,
					'description' => 'Giveme 電子發票開立、作廢與查詢。',
				],
			],
		],
	],
	'admin_page'         => [
		'slug'                => 'ys-provider-giveme',
		'title'               => 'Giveme 電子發票',
		'render_callback'     => [ \YangSheep\GivemeEInvoice\Admin\YSGivemeAdmin::class, 'render' ],
		'capability_required' => 'manage_options',
		'icon'                => 'dashicons-media-spreadsheet',
	],
	'callback_routes'    => [],
	'allowed_hosts'      => [
		'www.giveme.com.tw',
	],
	'health_check'       => [
		'callback'  => '__return_true',
		'cache_ttl' => 3600,
	],
];
