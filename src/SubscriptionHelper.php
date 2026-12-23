<?php
/**
 * Subscription helper
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\WooCommerce
 */

namespace Pronamic\WordPress\Pay\Extensions\WooCommerce;

use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use WC_Subscription;

/**
 * Subscription helper class
 */
class SubscriptionHelper {
	/**
	 * WooCommerce subscription.
	 *
	 * @var WC_Subscription
	 */
	private $woocommerce_subscription;

	/**
	 * Construct subscription updater.
	 *
	 * @param WC_Subscription $woocommerce_subscription WooCommerce subscription.
	 */
	public function __construct( WC_Subscription $woocommerce_subscription ) {
		$this->woocommerce_subscription = $woocommerce_subscription;
	}

	/**
	 * Get Pronamic subscription.
	 *
	 * @return Subscription|null
	 */
	public function get_pronamic_subscription() {
		$woocommerce_subscription = $this->woocommerce_subscription;

		$pronamic_subscription_id = $woocommerce_subscription->get_meta( 'pronamic_subscription_id' );

		if ( empty( $pronamic_subscription_id ) ) {
			return null;
		}

		return \get_pronamic_subscription( $pronamic_subscription_id );
	}

	/**
	 * Cancel a Pronamic subscription that is no longer used by WooCommerce.
	 *
	 * WooCommerce only updates the Pronamic subscription it is linked to, so
	 * without this an unused Pronamic subscription would keep its last status,
	 * for example 'On Hold', forever.
	 *
	 * @param Subscription $pronamic_subscription Pronamic subscription.
	 * @param string       $note                  Note with the reason.
	 * @return void
	 */
	public static function cancel_unused_pronamic_subscription( Subscription $pronamic_subscription, string $note ) {
		if ( \in_array( $pronamic_subscription->get_status(), [ SubscriptionStatus::CANCELLED, SubscriptionStatus::COMPLETED ], true ) ) {
			return;
		}

		$pronamic_subscription->set_status( SubscriptionStatus::CANCELLED );

		$pronamic_subscription->save();

		$pronamic_subscription->add_note( $note );
	}
}
