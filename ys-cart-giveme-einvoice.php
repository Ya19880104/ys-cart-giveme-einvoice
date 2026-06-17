<?php
/**
 * Plugin Name: YS CART Giveme E-Invoice
 * Plugin URI: https://github.com/Ya19880104/ys-cart-giveme-einvoice
 * Description: Independent Giveme electronic invoice provider addon for YS CART.
 * Version: 0.1.0
 * Author: YANGSHEEP DESIGN
 * Author URI: https://yangsheep.com.tw
 * Text Domain: ys-cart-giveme-einvoice
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Requires Plugins: ys-cart
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package YangSheep\GivemeEInvoice
 */

defined( 'ABSPATH' ) || exit;

define( 'YS_GIVEME_EINVOICE_VERSION', '0.1.0' );
define( 'YS_GIVEME_EINVOICE_FILE', __FILE__ );
define( 'YS_GIVEME_EINVOICE_DIR', plugin_dir_path( __FILE__ ) );
define( 'YS_GIVEME_EINVOICE_URL', plugin_dir_url( __FILE__ ) );
define( 'YS_GIVEME_EINVOICE_BASENAME', plugin_basename( __FILE__ ) );
define( 'YS_GIVEME_EINVOICE_MIN_YS_CART_VERSION', '2.51.0' );

$ys_giveme_vendor = YS_GIVEME_EINVOICE_DIR . 'vendor/autoload.php';
if ( is_readable( $ys_giveme_vendor ) ) {
	require_once $ys_giveme_vendor;
}

require_once YS_GIVEME_EINVOICE_DIR . 'src/autoload.php';

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! defined( 'YS_ECOMMERCE_VERSION' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'YS CART Giveme E-Invoice requires YS CART to be active.', 'ys-cart-giveme-einvoice' );
					echo '</p></div>';
				}
			);
			return;
		}

		if ( version_compare( YS_ECOMMERCE_VERSION, YS_GIVEME_EINVOICE_MIN_YS_CART_VERSION, '<' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					printf(
						'<div class="notice notice-error"><p>%s</p></div>',
						esc_html(
							sprintf(
								/* translators: %s: minimum YS CART version. */
								__( 'YS CART Giveme E-Invoice requires YS CART %s or newer.', 'ys-cart-giveme-einvoice' ),
								YS_GIVEME_EINVOICE_MIN_YS_CART_VERSION
							)
						)
					);
				}
			);
			return;
		}

		if ( class_exists( \YangSheep\PluginHubClient\YSPluginHubClient::class ) ) {
			\YangSheep\PluginHubClient\YSPluginHubClient::register( [
				'slug'        => 'ys-cart-giveme-einvoice',
				'version'     => YS_GIVEME_EINVOICE_VERSION,
				'plugin_file' => __FILE__,
				'name'        => 'YS CART Giveme E-Invoice',
			] );
		}

		\YangSheep\GivemeEInvoice\YSGivemePlugin::instance();
	},
	0
);
