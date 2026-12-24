<?php
/**
 * Registers the gateway. ZestCart draws its settings (Settings → Payments), routes its
 * webhook (/wp-json/zestcart/v1/webhooks/mollie) and calls it at checkout and at each
 * subscription renewal.
 *
 * @package ZestCartMollie
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-mollie-gateway.php';

add_filter(
	'zestcart_payment_gateways',
	static function ( array $gateways ): array {
		$gateways[] = new ZestCart_Mollie_Gateway();
		return $gateways;
	}
);

// Translations: PHP strings, and the admin screen's JavaScript (languages/).
load_textdomain( 'mollie-gateway', dirname( __DIR__ ) . '/languages/mollie-gateway-' . determine_locale() . '.mo' );
