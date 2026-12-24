<?php
/**
 * Mollie gateway.
 *
 * @package ZestCartMollie
 */

declare( strict_types = 1 );

use ZestCart\Payments\Gateway;
use ZestCart\Support\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Mollie (hosted payment page).
 *
 * Flow: create a Payment with a method list → shopper pays on Mollie → back to the store,
 * where the payment is fetched and checked → webhook confirms too (Mollie's webhook only
 * says "something changed", so the payment is always re-fetched before trusting it).
 *
 * Not every Mollie method settles at once: Klarna and bank transfers stay `open` for a
 * while, so `process()` leaves those orders pending and the webhook completes them.
 *
 * Subscriptions: Mollie's own recurring mandates are built on a first payment or a
 * customer mandate, which only some methods support. This add-on therefore charges
 * saved cards through Mollie's Customers API — see charge_renewal().
 */
final class ZestCart_Mollie_Gateway extends Gateway {

	private const API           = 'https://api.mollie.com/v2/';
	private const PAYMENT_META  = 'mollie_payment_id';
	private const CUSTOMER_META = 'mollie_customer_id';

	/**
	 * Stored on every order paid this way. Keep it stable forever.
	 */
	public function id(): string {
		return 'mollie';
	}

	/**
	 * Name shown at checkout until the store owner renames it.
	 */
	protected function default_title(): string {
		return __( 'Mollie', 'mollie-gateway' );
	}

	/**
	 * Line under the option at checkout.
	 */
	public function description(): string {
		return __( 'Pay by card, iDEAL, Bancontact, SEPA, Klarna and more on Mollie’s secure page.', 'mollie-gateway' );
	}

	/**
	 * Settings ZestCart renders in Settings → Payments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			'api_key'        => array(
				'type'     => 'password',
				'label'    => __( 'API key', 'mollie-gateway' ),
				'required' => true,
				'help'     => __( 'Mollie dashboard → Developers → API keys. Starts with test_ for testing or live_ for real payments.', 'mollie-gateway' ),
			),
			'webhook_secret' => array(
				'type'  => 'password',
				'label' => __( 'Webhook secret', 'mollie-gateway' ),
				'help'  => __( 'Optional but recommended. Mollie sends no signature of its own, so this add-on puts a secret in the webhook URL and refuses calls without it. Copy the webhook URL below, add ?secret= to it, and paste that same secret here.', 'mollie-gateway' ),
			),
			'methods'        => array(
				'type'    => 'text',
				'label'   => __( 'Payment methods', 'mollie-gateway' ),
				'help'    => __( 'Comma-separated Mollie method IDs to offer, e.g. ideal,creditcard,bancontact. Leave blank to let Mollie show everything enabled on your account.', 'mollie-gateway' ),
				'default' => '',
			),
			'locale'         => array(
				'type'    => 'select',
				'label'   => __( 'Payment page language', 'mollie-gateway' ),
				'default' => '',
				'options' => array(
					''      => __( 'Let Mollie decide from the shopper’s browser', 'mollie-gateway' ),
					'en_US' => __( 'English', 'mollie-gateway' ),
					'nl_NL' => __( 'Dutch', 'mollie-gateway' ),
					'de_DE' => __( 'German', 'mollie-gateway' ),
					'fr_FR' => __( 'French', 'mollie-gateway' ),
					'es_ES' => __( 'Spanish', 'mollie-gateway' ),
					'it_IT' => __( 'Italian', 'mollie-gateway' ),
					'pt_PT' => __( 'Portuguese', 'mollie-gateway' ),
					'pl_PL' => __( 'Polish', 'mollie-gateway' ),
					'sv_SE' => __( 'Swedish', 'mollie-gateway' ),
					'da_DK' => __( 'Danish', 'mollie-gateway' ),
					'nb_NO' => __( 'Norwegian', 'mollie-gateway' ),
					'fi_FI' => __( 'Finnish', 'mollie-gateway' ),
				),
			),
		);
	}

	/**
	 * What this gateway can do beyond taking payment.
	 *
	 * @return array<int, string>
	 */
	public function supports(): array {
		return array( 'refunds', 'webhooks', 'subscriptions' );
	}

	/**
	 * Whether the saved key is a test key (shown as a badge in the admin).
	 */
	public function test_mode(): bool {
		return 0 === strpos( (string) $this->option( 'api_key' ), 'test_' );
	}

	/**
	 * Key format checks.
	 *
	 * @param array<string, mixed> $values Settings.
	 * @return array<string, string>
	 */
	public function validate_settings( array $values ): array {
		$errors = array();
		$key    = trim( (string) ( $values['api_key'] ?? '' ) );
		if ( '' !== $key && ! preg_match( '/^(test|live)_[A-Za-z0-9]{20,}$/', $key ) ) {
			$errors['api_key'] = __( 'This doesn’t look like a Mollie API key. It starts with test_ or live_.', 'mollie-gateway' );
		}
		return $errors;
	}

	/**
	 * Creates a Mollie payment and sends the shopper to it.
	 *
	 * @param array<string, mixed> $order Order.
	 * @return array<string, string>
	 */
	public function process( array $order ): array {
		$store = (string) zestcart()->settings->get( 'store_name' );
		$body  = array(
			'amount'      => array(
				'currency' => strtoupper( (string) $order['currency'] ),
				'value'    => $this->decimal_amount( (int) $order['total'], (string) $order['currency'] ),
			),
			'description' => sprintf(
				/* translators: 1: order number, 2: store name. */
				__( 'Order #%1$s – %2$s', 'mollie-gateway' ),
				(string) $order['number'],
				$store
			),
			'redirectUrl' => $this->return_url( $order ),
			'webhookUrl'  => $this->webhook_url( $order ),
			'metadata'    => array(
				'order_id'     => (int) $order['id'],
				'order_number' => (string) $order['number'],
			),
		);

		$methods = $this->method_list();
		if ( $methods ) {
			$body['method'] = count( $methods ) === 1 ? $methods[0] : $methods;
		}

		$locale = (string) $this->option( 'locale' );
		if ( '' !== $locale ) {
			$body['locale'] = $locale;
		}

		// Subscriptions: a Mollie Customer lets a later payment reuse the mandate.
		if ( $this->for_subscription( (int) $order['id'] ) ) {
			$customer = $this->customer_for( $order );
			if ( '' !== $customer ) {
				$body['customerId']   = $customer;
				$body['sequenceType'] = 'first';
			}
		}

		$response = $this->api( 'POST', 'payments', $body );
		if ( ! Http::ok( $response ) || empty( $response['body']['id'] ) ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: Mollie error. */
				'note'    => sprintf( __( 'Mollie couldn’t start the payment: %s', 'mollie-gateway' ), $this->error_text( $response ) ),
				'message' => __( 'We couldn’t start the Mollie payment. You haven’t been charged. Please try again.', 'mollie-gateway' ),
			);
		}

		$payment = (array) $response['body'];
		$id      = (string) $payment['id'];
		zestcart()->orders->update_meta( (int) $order['id'], self::PAYMENT_META, $id );

		$checkout = (string) ( $payment['_links']['checkout']['href'] ?? '' );
		if ( '' === $checkout ) {
			return array(
				'status'  => 'failed',
				'note'    => __( 'Mollie created a payment but returned no payment page.', 'mollie-gateway' ),
				'message' => __( 'We couldn’t open the Mollie payment page. You haven’t been charged.', 'mollie-gateway' ),
			);
		}

		return array(
			'status'    => 'pending',
			/* translators: %s: Mollie payment ID. */
			'note'      => sprintf( __( 'Sent to Mollie (payment %s).', 'mollie-gateway' ), $id ),
			'reference' => $id,
			'redirect'  => $checkout,
		);
	}

	/**
	 * Shopper is back from Mollie: fetch the payment and settle the order.
	 *
	 * Mollie appends ?tid=… to the redirect, but the query string is never trusted on its
	 * own: we always ask the API.
	 *
	 * @param array<string, mixed> $order Order.
	 * @param array<string, mixed> $query Query.
	 */
	public function handle_return( array $order, array $query ): void {
		$id = (string) zestcart()->orders->meta( (int) $order['id'], self::PAYMENT_META );
		if ( '' === $id ) {
			return;
		}
		$this->refresh( (int) $order['id'], $id );
	}

	/**
	 * POST /wp-json/zestcart/v1/webhooks/mollie
	 *
	 * Mollie posts `id=tr_…` as a form body and signs nothing, so the URL carries a shared
	 * secret (see fields()). The payment is then re-fetched from Mollie before anything
	 * is trusted — a webhook body alone can never mark an order paid.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_webhook( WP_REST_Request $request ) {
		$secret = (string) $this->option( 'webhook_secret' );
		if ( '' !== $secret && ! hash_equals( $secret, (string) $request->get_param( 'secret' ) ) ) {
			return new WP_Error( 'mollie_bad_secret', 'Invalid webhook secret.', array( 'status' => 401 ) );
		}

		$id = trim( (string) $request->get_param( 'id' ) );
		if ( '' === $id ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		// Mollie may report a refund or a chargeback here too; those carry their own IDs.
		if ( 0 !== strpos( $id, 'tr_' ) ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}

		$order = $this->find_order_by_payment( $id );
		if ( ! $order ) {
			return new WP_REST_Response( array( 'ignored' => true ) );
		}
		$this->refresh( (int) $order['id'], $id );
		return new WP_REST_Response( array( 'received' => true ) );
	}

	/**
	 * Refund through Mollie.
	 *
	 * @param array<string, mixed> $order  Order.
	 * @param int                  $amount Minor units.
	 * @param string               $reason Reason.
	 * @return true|WP_Error
	 */
	public function process_refund( array $order, int $amount, string $reason ) {
		$id = (string) ( ! empty( $order['payment_reference'] ) ? $order['payment_reference'] : zestcart()->orders->meta( (int) $order['id'], self::PAYMENT_META ) );
		if ( 0 !== strpos( $id, 'tr_' ) ) {
			return new WP_Error( 'mollie_no_payment', __( 'This order has no Mollie payment to refund.', 'mollie-gateway' ), array( 'status' => 409 ) );
		}

		$response = $this->api(
			'POST',
			'payments/' . rawurlencode( $id ) . '/refunds',
			array(
				'amount'      => array(
					'currency' => strtoupper( (string) $order['currency'] ),
					'value'    => $this->decimal_amount( $amount, (string) $order['currency'] ),
				),
				'description' => mb_substr( $reason, 0, 255 ),
				'metadata'    => array( 'order_id' => (int) $order['id'] ),
			)
		);
		if ( ! Http::ok( $response ) ) {
			/* translators: %s: Mollie error. */
			return new WP_Error( 'mollie_refund_failed', sprintf( __( 'Mollie refused the refund: %s', 'mollie-gateway' ), $this->error_text( $response ) ), array( 'status' => 502 ) );
		}
		return true;
	}

	/**
	 * Subscriptions: Mollie can re-charge a saved mandate off-session.
	 *
	 * @param int    $total    Order total (minor units).
	 * @param string $currency ISO code.
	 */
	public function can_save_payment_method( int $total, string $currency ): bool {
		return $this->is_configured();
	}

	/**
	 * Charges the saved mandate for a renewal order.
	 *
	 * @param array<string, mixed> $order   Renewal order.
	 * @param array<string, mixed> $token   { customer, mandate }.
	 * @param int                  $attempt Attempt number.
	 * @return array{status: string, reference?: string, message?: string}
	 */
	public function charge_renewal( array $order, array $token, int $attempt ): array {
		$customer = (string) ( $token['customer'] ?? '' );
		if ( '' === $customer ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'There is no saved Mollie mandate for this subscription.', 'mollie-gateway' ),
			);
		}

		$body = array(
			'amount'       => array(
				'currency' => strtoupper( (string) $order['currency'] ),
				'value'    => $this->decimal_amount( (int) $order['total'], (string) $order['currency'] ),
			),
			'customerId'   => $customer,
			'sequenceType' => 'recurring',
			'description'  => sprintf(
				/* translators: %s: order number. */
				__( 'Renewal order #%s', 'mollie-gateway' ),
				(string) $order['number']
			),
			'metadata'     => array( 'order_id' => (int) $order['id'] ),
		);
		if ( ! empty( $token['mandate'] ) ) {
			$body['mandateId'] = (string) $token['mandate'];
		}
		if ( ! empty( $token['method'] ) ) {
			$body['method'] = (string) $token['method'];
		}

		$response = $this->api( 'POST', 'payments', $body );
		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 'failed',
				'message' => __( 'We couldn’t reach Mollie.', 'mollie-gateway' ),
			);
		}

		$payment = (array) $response['body'];
		$id      = (string) ( $payment['id'] ?? '' );

		if ( Http::ok( $response ) && '' !== $id ) {
			zestcart()->orders->update_meta( (int) $order['id'], self::PAYMENT_META, $id );
			zestcart()->orders->update_meta( (int) $order['id'], '_renewal_charge', $id );

			switch ( (string) ( $payment['status'] ?? '' ) ) {
				case 'paid':
					return array(
						'status'    => 'paid',
						'reference' => $id,
					);
				case 'open':
				case 'pending':
					// Klarna and bank transfers settle later; the webhook finishes the job.
					return array(
						'status'    => 'pending',
						'reference' => $id,
					);
				case 'failed':
				case 'expired':
				case 'canceled':
					$detail = (string) ( $payment['details']['failureMessage'] ?? '' );
					return array(
						'status'  => 'failed',
						'message' => '' !== $detail
							? $detail
							: __( 'Mollie couldn’t charge the saved payment method.', 'mollie-gateway' ),
					);
			}
		}

		$detail = (string) ( $payment['detail'] ?? '' );
		return array(
			'status'  => 'failed',
			'message' => '' !== $detail
				? $detail
				: __( 'Mollie refused the renewal charge.', 'mollie-gateway' ),
		);
	}

	/**
	 * Fetches a payment and moves the order to where it belongs.
	 *
	 * Safe to run twice: payment_complete() ignores a second call, and a cancelled order is
	 * never reopened.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $payment  Mollie payment ID.
	 */
	private function refresh( int $order_id, string $payment ): void {
		$response = $this->api( 'GET', 'payments/' . rawurlencode( $payment ) );
		if ( ! Http::ok( $response ) ) {
			return;
		}
		$body   = (array) $response['body'];
		$order  = zestcart()->orders->find( $order_id );
		$status = (string) ( $body['status'] ?? '' );

		if ( 'paid' === $status ) {
			$already = '' !== (string) zestcart()->orders->meta( $order_id, '_mollie_settled' );
			zestcart()->orders->payment_complete( $order_id, $payment );
			if ( ! $already ) {
				zestcart()->orders->update_meta( $order_id, '_mollie_settled', '1' );
				$this->save_mandate( $order_id, $body );
			}
			return;
		}

		if ( ! $order ) {
			return;
		}

		$final = in_array( $status, array( 'failed', 'expired', 'canceled' ), true );
		if ( $final && in_array( (string) $order['status'], array( 'pending' ), true ) ) {
			zestcart()->orders->set_status(
				$order_id,
				'failed',
				sprintf(
					/* translators: %s: Mollie status. */
					__( 'Mollie reports the payment %s.', 'mollie-gateway' ),
					$status
				)
			);
			return;
		}

		// A renewal that Mollie refused: let ZestCart retry and email a payment link.
		if ( $final && '' !== (string) zestcart()->orders->meta( $order_id, '_renewal_charge' ) ) {
			zestcart()->orders->set_status( $order_id, 'failed', __( 'Mollie declined the renewal charge.', 'mollie-gateway' ) );
		}
	}

	/**
	 * Saves the mandate a paid first payment created, so renewals can reuse it.
	 *
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $payment  Mollie payment object.
	 */
	private function save_mandate( int $order_id, array $payment ): void {
		if ( ! $this->for_subscription( $order_id ) ) {
			return;
		}
		$customer = (string) ( $payment['customerId'] ?? '' );
		$mandate  = (string) ( $payment['mandateId'] ?? '' );
		if ( '' === $customer || '' === $mandate ) {
			zestcart()->orders->add_note( $order_id, __( 'Mollie returned no mandate for this payment; renewals will be paid by link.', 'mollie-gateway' ) );
			return;
		}

		$label  = __( 'Saved Mollie mandate', 'mollie-gateway' );
		$detail = $this->api( 'GET', 'customers/' . rawurlencode( $customer ) . '/mandates/' . rawurlencode( $mandate ) );
		if ( Http::ok( $detail ) ) {
			$m = (array) $detail['body'];
			if ( ! empty( $m['details']['consumerName'] ) && ! empty( $m['details']['consumerAccount'] ) ) {
				/* translators: 1: account holder, 2: masked account. */
				$label = sprintf( __( '%1$s – %2$s', 'mollie-gateway' ), (string) $m['details']['consumerName'], (string) $m['details']['consumerAccount'] );
			} elseif ( ! empty( $m['method'] ) ) {
				$label = ucfirst( (string) $m['method'] );
			}
		}

		zestcart()->subscriptions->save_payment_token(
			$order_id,
			$this->id(),
			array(
				'customer' => $customer,
				'mandate'  => $mandate,
				'method'   => (string) ( $payment['method'] ?? '' ),
			),
			$label
		);
		zestcart()->orders->update_meta( $order_id, self::CUSTOMER_META, $customer );
	}

	/**
	 * Whether an order starts or renews a subscription (so its mandate should be saved).
	 *
	 * @param int $order_id Order ID.
	 */
	private function for_subscription( int $order_id ): bool {
		return '' !== (string) zestcart()->orders->meta( $order_id, \ZestCart\Subscriptions\Subscriptions::PARENT_META )
			|| '' !== (string) zestcart()->orders->meta( $order_id, \ZestCart\Subscriptions\Subscriptions::RENEWAL_META );
	}

	/**
	 * The Mollie customer for this shopper: one saved on an earlier subscription, or a new one.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function customer_for( array $order ): string {
		if ( $order['customer_id'] ) {
			foreach ( zestcart()->subscriptions->list(
				array(
					'customer_id' => (int) $order['customer_id'],
					'per_page'    => 100,
				)
			)['items'] as $sub ) {
				if ( 'mollie' === ( $sub['_token']['gateway'] ?? '' ) && ! empty( $sub['_token']['data']['customer'] ) ) {
					return (string) $sub['_token']['data']['customer'];
				}
			}
		}

		$billing  = (array) ( $order['billing'] ?? array() );
		$response = $this->api(
			'POST',
			'customers',
			array_filter(
				array(
					'name'     => trim( ( $billing['first_name'] ?? '' ) . ' ' . ( $billing['last_name'] ?? '' ) ),
					'email'    => (string) $order['email'],
					'metadata' => array( 'customer_id' => (string) ( $order['customer_id'] ?? '' ) ),
				),
				static fn( $v ) => '' !== $v && array() !== $v
			)
		);
		if ( ! Http::ok( $response ) || empty( $response['body']['id'] ) ) {
			/* translators: %s: Mollie error. */
			zestcart()->orders->add_note( (int) $order['id'], sprintf( __( 'Couldn’t create a Mollie customer to save the payment method (%s); renewals will be paid by link.', 'mollie-gateway' ), $this->error_text( $response ) ) );
			return '';
		}
		return (string) $response['body']['id'];
	}

	/**
	 * Finds the order a Mollie payment belongs to.
	 *
	 * The stored payment ID is checked first, then the payment is fetched so its metadata
	 * can name the order (covers a webhook that arrives before the meta write).
	 *
	 * @param string $payment Mollie payment ID.
	 * @return array<string, mixed>|null
	 */
	private function find_order_by_payment( string $payment ): ?array {
		$response = $this->api( 'GET', 'payments/' . rawurlencode( $payment ) );
		if ( ! Http::ok( $response ) ) {
			return null;
		}
		$body = (array) $response['body'];
		$id   = (int) ( $body['metadata']['order_id'] ?? 0 );
		if ( ! $id ) {
			return null;
		}
		$order = zestcart()->orders->find( $id );
		if ( ! $order || 'mollie' !== $order['payment_method'] ) {
			return null;
		}
		// Only our own payment, for this order.
		$known = (string) zestcart()->orders->meta( $id, self::PAYMENT_META );
		return ( '' === $known || $known === $payment ) ? $order : null;
	}

	/**
	 * Methods to offer at Mollie, from the comma-separated setting.
	 *
	 * @return array<int, string>
	 */
	private function method_list(): array {
		$raw = (string) $this->option( 'methods' );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$list = array();
		foreach ( explode( ',', $raw ) as $method ) {
			$method = strtolower( trim( $method ) );
			if ( '' !== $method && preg_match( '/^[a-z0-9_]+$/', $method ) ) {
				$list[] = $method;
			}
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * Webhook URL for a payment, carrying the shared secret when one is set.
	 *
	 * @param array<string, mixed> $order Order.
	 */
	private function webhook_url( array $order ): string {
		$url    = rest_url( 'zestcart/v1/webhooks/' . $this->id() );
		$secret = (string) $this->option( 'webhook_secret' );
		if ( '' !== $secret ) {
			$url = add_query_arg( 'secret', rawurlencode( $secret ), $url );
		}
		return $url;
	}

	/**
	 * Calls the Mollie API.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under /v2/.
	 * @param array<string, mixed> $body   JSON body.
	 * @return array{status: int, body: array<mixed>}|WP_Error
	 */
	private function api( string $method, string $path, array $body = array() ) {
		$args = array( 'bearer' => (string) $this->option( 'api_key' ) );
		if ( $body ) {
			$args['json'] = $body;
		}
		return Http::request( $method, self::API . $path, $args );
	}

	/**
	 * Human-readable error from a Mollie response, never including the key.
	 *
	 * @param array{status: int, body: array<mixed>}|WP_Error $response Response.
	 */
	private function error_text( $response ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}
		$body = (array) $response['body'];
		if ( ! empty( $body['detail'] ) ) {
			return (string) $body['detail'];
		}
		if ( ! empty( $body['title'] ) ) {
			return (string) $body['title'];
		}
		return 'HTTP ' . $response['status'];
	}
}
