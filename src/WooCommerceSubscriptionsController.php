<?php
/**
 * WooCommerce Subscriptions controller
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\WooCommerce
 */

namespace Pronamic\WordPress\Pay\Extensions\WooCommerce;

use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use WC_Order;
use WC_Subscription;
use WC_Subscriptions_Change_Payment_Gateway;
use WP_Post;

/**
 * WooCommerce Subscriptions controller class
 */
class WooCommerceSubscriptionsController {
	/**
	 * Instance of this class.
	 *
	 * @var self
	 */
	protected static $instance = null;

	/**
	 * Return instance of this class.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Setup.
	 *
	 * @return void
	 */
	public function setup() {
		if ( \has_action( 'plugins_loaded', $this->plugins_loaded( ... ) ) ) {
			return;
		}

		\add_action( 'plugins_loaded', $this->plugins_loaded( ... ) );
	}

	/**
	 * Plugins loaded.
	 *
	 * @return void
	 */
	public function plugins_loaded() {
		if ( ! \class_exists( '\WC_Subscriptions' ) ) {
			return;
		}

		\add_filter( 'pronamic_subscription_source_text_' . Extension::SLUG, self::subscription_source_text( ... ), 10, 2 );
		\add_filter( 'pronamic_subscription_source_description_' . Extension::SLUG, self::subscription_source_description( ... ), 10, 1 );
		\add_filter( 'pronamic_subscription_source_url_' . Extension::SLUG, self::subscription_source_url( ... ), 10, 2 );

		\add_action( 'woocommerce_update_subscription', [ __NAMESPACE__ . '\SubscriptionUpdater', 'maybe_update_pronamic_subscription' ], 20, 1 );

		\add_action( 'woocommerce_subscription_deleted', $this->cancel_pronamic_subscriptions( ... ), 10, 1 );

		\add_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', $this->maybe_dont_update_payment_method( ... ), 10, 2 );

		if ( \is_admin() ) {
			\add_action( 'add_meta_boxes', $this->maybe_add_pronamic_pay_meta_box_to_wc_subscription( ... ), 10, 2 );
		}

		\add_action( 'pronamic_payment_status_update_' . Extension::SLUG, $this->status_update( ... ), 10, 1 );

		\add_action( 'pronamic_pay_update_payment', $this->maybe_process_chargeback( ... ), 20, 1 );
	}

	/**
	 * Subscription source text.
	 *
	 * @param string       $text         Source text.
	 * @param Subscription $subscription Subscription.
	 *
	 * @return string
	 */
	public static function subscription_source_text( $text, Subscription $subscription ) {
		$source_id = $subscription->get_source_id();

		$subscription_edit_link = \sprintf(
			/* translators: %s: order number */
			\__( 'Subscription %s', 'pronamic-pay-woocommerce' ),
			$source_id
		);

		if ( function_exists( '\wcs_get_subscription' ) && function_exists( '\wcs_get_edit_post_link' ) ) {
			$woocommerce_subscription = \wcs_get_subscription( $source_id );

			if ( false !== $woocommerce_subscription ) {
				$edit_post_url = \wcs_get_edit_post_link( $source_id );

				if ( null !== $edit_post_url ) {
					$subscription_edit_link = \sprintf(
						'<a href="%1$s" title="%2$s">%2$s</a>',
						$edit_post_url,
						\sprintf(
							/* translators: %s: order number */
							\__( 'Subscription %s', 'pronamic-pay-woocommerce' ),
							$woocommerce_subscription->get_order_number()
						),
					);
				}
			}
		}

		$text = [
			\__( 'WooCommerce', 'pronamic-pay-woocommerce' ),
			$subscription_edit_link,
		];

		return implode( '<br>', $text );
	}

	/**
	 * Subscription source description.
	 *
	 * @param string $description Source description.
	 * @return string
	 */
	public static function subscription_source_description( $description ) {
		$description = __( 'WooCommerce Subscription', 'pronamic-pay-woocommerce' );

		return $description;
	}

	/**
	 * Subscription source URL.
	 *
	 * @param string       $url          Source URL.
	 * @param Subscription $subscription Subscription.
	 *
	 * @return null|string
	 */
	public static function subscription_source_url( $url, Subscription $subscription ) {
		if ( ! \function_exists( '\wcs_get_edit_post_link' ) ) {
			return $url;
		}

		$source_id = $subscription->get_source_id();

		return \wcs_get_edit_post_link( $source_id );
	}

	/**
	 * Cancel the Pronamic subscriptions of a deleted WooCommerce subscription.
	 *
	 * WooCommerce Subscriptions deletes the subscriptions of an unpaid order and
	 * creates new ones when the customer tries to check out again.
	 *
	 * @param int $woocommerce_subscription_id WooCommerce subscription ID.
	 * @return void
	 */
	private function cancel_pronamic_subscriptions( $woocommerce_subscription_id ) {
		if ( empty( $woocommerce_subscription_id ) ) {
			return;
		}

		$pronamic_subscriptions = \get_pronamic_subscriptions_by_source( Extension::SLUG, (int) $woocommerce_subscription_id );

		foreach ( $pronamic_subscriptions as $pronamic_subscription ) {
			SubscriptionHelper::cancel_unused_pronamic_subscription(
				$pronamic_subscription,
				\sprintf(
					/* translators: %s: WooCommerce subscription ID */
					\__( 'Subscription cancelled because WooCommerce subscription #%s has been deleted.', 'pronamic-pay-woocommerce' ),
					(string) $woocommerce_subscription_id
				)
			);
		}
	}

	/**
	 * Don't update the payment method on checkout when switching to Pronamic Pay.
	 *
	 * @param bool   $update             True if payment method should be updated, false otherwise.
	 * @param string $new_payment_method Payment method indicator.
	 * @return bool
	 */
	public function maybe_dont_update_payment_method( $update, $new_payment_method ) {
		if ( \str_starts_with( $new_payment_method, 'pronamic_pay_' ) ) {
			$update = false;
		}

		return $update;
	}

	/**
	 * Status update.
	 *
	 * @param Payment $payment Payment.
	 * @return void
	 */
	public static function status_update( Payment $payment ) {
		$source_id = $payment->get_source_id();

		/**
		 * Retrieve WooCommerce order from payment source ID,
		 * if no order is found return early.
		 *
		 * @link https://docs.woocommerce.com/wc-apidocs/function-wc_get_order.html
		 */
		$order = \wc_get_order( $source_id );

		if ( false === $order ) {
			return;
		}

		/**
		 * This status update function will not update WooCommerce subscription orders.
		 *
		 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/48
		 */
		if ( 'shop_subscription' !== $order->get_type() ) {
			return;
		}

		/**
		 * Cross-check payment ID.
		 */
		$order_payment_id = (int) $order->get_meta( '_pronamic_payment_id' );

		if ( $order_payment_id !== $payment->get_id() ) {
			return;
		}

		/**
		 * Status check.
		 */
		if ( ! \in_array( $payment->get_status(), [ PaymentStatus::AUTHORIZED, PaymentStatus::SUCCESS ], true ) ) {
			return;
		}

		/**
		 * Payment method check.
		 */
		$payment_method = (string) $payment->get_meta( 'woocommerce_payment_method' );

		if ( '' === $payment_method ) {
			return;
		}

		/**
		 * Update order payment method.
		 */
		WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $order, $payment_method );
	}

	/**
	 * Maybe process chargeback of a renewal order payment.
	 *
	 * A direct debit payment can be charged back after it was completed. The
	 * renewal order is then still to be paid, so we set the order status to
	 * 'failed'. WooCommerce Subscriptions will put the subscription on hold and
	 * send the customer an email with a link to pay the renewal order. We don't
	 * create a refund, because the customer can pay the same order again.
	 *
	 * @link https://github.com/pronamic/pronamic.shop/issues/71
	 * @param Payment $payment Payment.
	 * @return void
	 */
	private function maybe_process_chargeback( Payment $payment ) {
		$charged_back_amount = $payment->get_charged_back_amount();

		if ( null === $charged_back_amount ) {
			return;
		}

		if ( Extension::SLUG !== $payment->get_source() ) {
			return;
		}

		$order = \wc_get_order( $payment->get_source_id() );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! \wcs_order_contains_renewal( $order ) ) {
			return;
		}

		// The order may have been paid again with another payment.
		if ( (int) $order->get_meta( '_pronamic_payment_id' ) !== $payment->get_id() ) {
			return;
		}

		if ( ! $order->is_paid() ) {
			return;
		}

		/**
		 * This function is called every time the payment is saved, so we keep
		 * track of the charged back amount that has already been processed. We do
		 * this per payment, because an order can be paid and charged back again.
		 */
		$payment_id         = (int) $payment->get_id();
		$charged_back_value = (string) $charged_back_amount->get_value();

		$processed_amounts = $order->get_meta( '_pronamic_pay_charged_back_amounts' );
		$processed_amounts = \is_array( $processed_amounts ) ? $processed_amounts : [];

		if ( ( $processed_amounts[ $payment_id ] ?? null ) === $charged_back_value ) {
			return;
		}

		$processed_amounts[ $payment_id ] = $charged_back_value;

		$order->update_meta_data( '_pronamic_pay_charged_back_amounts', $processed_amounts );
		$order->save();

		$note = \sprintf(
			/* translators: 1: payment URL, 2: payment ID, 3: charged back amount */
			\__( '<a href="%1$s">Payment #%2$s</a> has been charged back for an amount of %3$s.', 'pronamic-pay-woocommerce' ),
			\esc_url( $payment->get_edit_payment_url() ),
			\esc_html( (string) $payment->get_id() ),
			\esc_html( $charged_back_amount->format_i18n() )
		);

		$failure_reason = $payment->get_failure_reason();

		if ( null !== $failure_reason ) {
			$note .= ' ' . \sprintf(
				/* translators: %s: failure reason */
				\__( 'Reason: %s.', 'pronamic-pay-woocommerce' ),
				\esc_html( (string) $failure_reason )
			);
		}

		$is_full_chargeback = (float) $charged_back_value >= (float) $order->get_total();

		if ( $is_full_chargeback && $this->can_retry_renewal_order( $order ) ) {
			$order->update_status( WooCommerce::ORDER_STATUS_FAILED, $note );

			return;
		}

		$order->add_order_note(
			$note . ' ' . \__( 'The order status has not been changed automatically, please check this order and the subscription.', 'pronamic-pay-woocommerce' )
		);
	}

	/**
	 * Check if the customer can pay the renewal order again.
	 *
	 * WooCommerce Subscriptions only suspends and reactivates a subscription
	 * based on the last renewal order of the subscription.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool
	 */
	private function can_retry_renewal_order( WC_Order $order ) {
		$subscriptions = \wcs_get_subscriptions_for_renewal_order( $order );

		foreach ( $subscriptions as $subscription ) {
			if ( ! $subscription->has_status( [ 'active', 'pending-cancel' ] ) ) {
				return false;
			}

			if ( ! \wcs_is_order_last_renewal_of_subscription( $order, $subscription ) ) {
				return false;
			}
		}

		return \count( $subscriptions ) > 0;
	}

	/**
	 * Maybe add a Pronamic Pay meta box the WooCommerce subscription.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/41
	 * @link https://developer.wordpress.org/reference/hooks/add_meta_boxes/
	 * @param string           $post_type_or_screen_id Post type or screen ID.
	 * @param WC_Order|WP_Post $post_or_order_object   Post or order object.
	 * @return void
	 */
	public function maybe_add_pronamic_pay_meta_box_to_wc_subscription( $post_type_or_screen_id, $post_or_order_object ) {
		if ( ! \in_array( $post_type_or_screen_id, [ 'shop_order', 'shop_subscription', 'woocommerce_page_wc-orders--shop_subscription' ], true ) ) {
			return;
		}

		$subscription = $post_or_order_object instanceof WC_Subscription ? $post_or_order_object : \wcs_get_subscription( $post_or_order_object->ID );

		if ( ! $subscription instanceof WC_Subscription ) {
			return;
		}

		\add_meta_box(
			'woocommerce-subscription-pronamic-pay',
			\__( 'Pronamic Pay', 'pronamic-pay-woocommerce' ),
			function () use ( $subscription ): void {
				include __DIR__ . '/../views/admin-meta-box-woocommerce-subscription.php';
			},
			$post_type_or_screen_id,
			'side',
			'default'
		);
	}
}
