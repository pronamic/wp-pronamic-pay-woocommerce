<?php
/**
 * Gateway
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\WooCommerce
 */

namespace Pronamic\WordPress\Pay\Extensions\WooCommerce;

use DateTimeZone;
use Pronamic\WordPress\DateTime\DateTime;
use Pronamic\WordPress\DateTime\DateTimeImmutable;
use Pronamic\WordPress\Money\Money;
use Pronamic\WordPress\Money\TaxedMoney;
use Pronamic\WordPress\Number\Number;
use Pronamic\WordPress\Pay\Address;
use Pronamic\WordPress\Pay\Fields\Field;
use Pronamic\WordPress\Pay\ContactName;
use Pronamic\WordPress\Pay\Core\PaymentMethods;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Payments\PaymentLines;
use Pronamic\WordPress\Pay\Payments\PaymentLineType;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use Pronamic\WordPress\Pay\Refunds\Refund;
use Pronamic\WordPress\Pay\Plugin;
use Pronamic\WordPress\Pay\Region;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionPeriod;
use WC_Order;
use WC_Payment_Gateway;

/**
 * Gateway class
 *
 * @link https://github.com/woocommerce/woocommerce/blob/3.5.3/includes/abstracts/abstract-wc-payment-gateway.php
 * @link https://github.com/woocommerce/woocommerce/blob/3.5.3/includes/abstracts/abstract-wc-settings-api.php
 *
 * @version 2.1.2
 * @since   1.0.0
 */
class Gateway extends WC_Payment_Gateway {
	/**
	 * The unique ID of this payment gateway
	 *
	 * @var string
	 */
	const ID = 'pronamic_pay_ideal';

	/**
	 * The payment method
	 *
	 * @var string|null
	 */
	protected $payment_method;

	/**
	 * Is recurring payment
	 *
	 * @var bool|null
	 */
	public $is_recurring;

	/**
	 * Input fields.
	 *
	 * @var array
	 */
	protected $input_fields;

	/**
	 * Config ID.
	 *
	 * @var string|null
	 */
	protected $config_id;

	/**
	 * Payment description.
	 *
	 * @var string|null
	 */
	protected $payment_description;

	/**
	 * Gateway arguments.
	 *
	 * @var array<string, null|string>
	 */
	protected $gateway_args;

	/**
	 * Constructs and initialize a gateway
	 *
	 * @param array<string, string> $args Arguments.
	 */
	public function __construct( $args = [] ) {
		$this->gateway_args = wp_parse_args(
			$args,
			[
				'id'                 => null,
				'method_title'       => null,
				'method_description' => null,
				// Custom.
				'payment_method'     => null,
				'icon'               => null,
			]
		);

		$this->id = $this->gateway_args['id'] ?? static::ID;

		if ( isset( $this->gateway_args['payment_method'] ) ) {
			$this->payment_method = $this->gateway_args['payment_method'];
		}

		$this->method_title = $this->gateway_args['method_title'];

		if ( null === $this->method_title ) {
			$this->method_title = sprintf(
				/* translators: 1: Gateway admin label prefix, 2: Gateway admin label */
				__( '%1$s - %2$s', 'pronamic-pay-woocommerce' ),
				__( 'Pronamic', 'pronamic-pay-woocommerce' ),
				PaymentMethods::get_name( $this->payment_method, __( 'Pronamic', 'pronamic-pay-woocommerce' ) )
			);
		}

		if ( isset( $this->gateway_args['method_description'] ) ) {
			$this->method_description = $this->gateway_args['method_description'];
		}

		/**
		 * Set order button text if payment method is known.
		 *
		 * @since 1.2.7
		 */
		if ( null !== $this->payment_method ) {
			$this->order_button_text = sprintf(
				/* translators: %s: payment method title */
				__( 'Proceed to %s', 'pronamic-pay-woocommerce' ),
				PaymentMethods::get_name( $this->payment_method, __( 'Pronamic', 'pronamic-pay-woocommerce' ) )
			);
		}

		// Load the settings.
		$this->init_settings();

		// The config ID is needed to build the form fields.
		$this->config_id = $this->get_pronamic_option( 'config_id' );

		// Use default config ID if empty.
		if ( empty( $this->config_id ) ) {
			$this->config_id = \get_option( 'pronamic_pay_config_id' );
		}

		// Load the form fields.
		$this->init_form_fields();

		/**
		 * Reload the settings now the form fields are known, so unsaved
		 * settings fall back to the form field defaults (e.g. the title).
		 */
		$this->init_settings();

		// Define user set variables.
		$this->icon                = $this->get_pronamic_option( 'icon' );
		$this->title               = $this->get_pronamic_option( 'title' );
		$this->description         = $this->get_pronamic_option( 'description' );
		$this->enabled             = $this->get_pronamic_option( 'enabled' );
		$this->payment_description = $this->get_pronamic_option( 'payment_description' );

		// Maybe support refunds (uses config ID setting).
		$this->maybe_add_refunds_support();

		// Actions.
		$update_action = 'woocommerce_update_options_payment_gateways_' . $this->id;

		if ( WooCommerce::version_compare( '2.0.0', '<' ) ) {
			$update_action = 'woocommerce_update_options_payment_gateways';
		}

		// @phpstan-ignore return.void (WooCommerce registers this method as action callback the same way.)
		add_action( $update_action, [ $this, 'process_admin_options' ] );

		add_action( 'woocommerce_after_checkout_validation', $this->after_checkout_validation( ... ), 10, 2 );

		// Has fields?
		if ( 'yes' === $this->enabled ) {
			$fields = $this->get_input_fields();

			$this->has_fields = ! empty( $fields );
		}

		/**
		 * WooCommerce Subscriptions.
		 *
		 * @link https://woocommerce.com/document/subscriptions/develop/action-reference/
		 */
		$this->maybe_add_subscriptions_support();

		if ( $this->supports( 'subscriptions' ) ) {
			\add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, $this->process_subscription_payment( ... ), 10, 2 );
		}

		$this->icon = $this->get_pronamic_icon_url();
	}

	/**
	 * Get Pronamic icon URL.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/66
	 * @return string
	 */
	public function get_pronamic_icon_url() {
		$icon_display = $this->get_pronamic_option( 'icon_display' );

		if ( '' === $icon_display && '' === $this->icon ) {
			$icon_display = 'default';
		}

		if ( '' === $icon_display && '' !== $this->icon ) {
			$icon_display = 'custom';
		}

		if ( 'default' === $icon_display && \array_key_exists( 'icon_path', $this->gateway_args ) && '' !== $this->gateway_args['icon_path'] ) {
			$path = \realpath( $this->gateway_args['icon_path'] );

			return \plugins_url( \basename( $path ), $path );
		}

		if ( 'none' === $icon_display ) {
			return '';
		}

		return $this->icon;
	}

	/**
	 * Get Pronamic option
	 *
	 * The WooCommerce settings API only have an 'get_option' function in
	 * WooCommerce version 2 or higher.
	 *
	 * @link https://github.com/woothemes/woocommerce/blob/v2.0.0/classes/abstracts/abstract-wc-settings-api.php#L130
	 *
	 * @param string $key Option key.
	 *
	 * @return mixed
	 */
	public function get_pronamic_option( $key ) {
		$value = false;

		if ( method_exists( $this, 'get_option' ) ) {
			$value = parent::get_option( $key );
		} elseif ( isset( $this->settings[ $key ] ) ) {
			$value = $this->settings[ $key ];
		}

		return $value;
	}

	/**
	 * Get WordPress Pay payment method.
	 *
	 * @return string|null
	 */
	public function get_wp_payment_method() {
		return $this->payment_method;
	}

	/**
	 * Initialise form fields
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$description_prefix = '';

		if ( WooCommerce::version_compare( '2.0.0', '<' ) ) {
			$description_prefix = '<br />';
		}

		$icon_display = $this->get_pronamic_option( 'icon_display' );
		$icon_url     = $this->get_pronamic_option( 'icon' );

		$this->form_fields = [
			'enabled'             => [
				'title'   => __( 'Enable/Disable', 'pronamic-pay-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => sprintf(
					/* translators: %s: payment method title */
					__( 'Enable %s', 'pronamic-pay-woocommerce' ),
					$this->method_title
				),
				'default' => 'no',
			],
			'title'               => [
				'title'       => __( 'Title', 'pronamic-pay-woocommerce' ),
				'type'        => 'text',
				'description' => $description_prefix . __( 'This controls the title which the user sees during checkout.', 'pronamic-pay-woocommerce' ),
				'default'     => PaymentMethods::get_name( $this->payment_method, __( 'Pronamic', 'pronamic-pay-woocommerce' ) ),
			],
			'description'         => [
				'title'       => __( 'Description', 'pronamic-pay-woocommerce' ),
				'type'        => 'textarea',
				'description' => $description_prefix . sprintf(
					/* translators: %s: payment method title */
					__( 'Give the customer instructions for paying via %s, and let them know that their order won\'t be shipping until the money is received.', 'pronamic-pay-woocommerce' ),
					$this->method_title
				),
				'default'     => '',
			],
			'icon_display'        => [
				'title'       => __( 'Icon display', 'pronamic-pay-woocommerce' ),
				'type'        => 'select',
				'options'     => [
					'default' => \__( 'Default', 'pronamic-pay-woocommerce' ),
					'none'    => \__( 'None', 'pronamic-pay-woocommerce' ),
					'custom'  => \__( 'Custom', 'pronamic-pay-woocommerce' ),
				],
				'description' => sprintf(
					'%s%s',
					$description_prefix,
					__( 'This controls how the payment gateway icon is displayed on the checkout page.', 'pronamic-pay-woocommerce' )
				),
				'default'     => ( '' === $icon_display && '' !== $icon_url ) ? 'custom' : '',
			],
			'icon'                => [
				'title'       => __( 'Custom icon URL', 'pronamic-pay-woocommerce' ),
				'type'        => 'text',
				'description' => sprintf(
					'%s%s',
					$description_prefix,
					__( 'Provide a publicly accessible URL for your own payment gateway icon (only used if "Custom" is selected in the icon display setting).', 'pronamic-pay-woocommerce' )
				),
				'default'     => '',
			],
			'config_id'           => [
				'title'   => __( 'Configuration', 'pronamic-pay-woocommerce' ),
				'type'    => 'select',
				'default' => get_option( 'pronamic_pay_config_id' ),
				'options' => Plugin::get_config_select_options( $this->payment_method ),
			],
			'payment'             => [
				'title'       => __( 'Payment Options', 'pronamic-pay-woocommerce' ),
				'type'        => 'title',
				'description' => '',
				'default'     => '',
			],
			'payment_description' => [
				'title'       => __( 'Payment Description', 'pronamic-pay-woocommerce' ),
				'type'        => 'text',
				'description' => sprintf(
					'%s%s<br />%s<br />%s',
					$description_prefix,
					__( 'This controls the payment description.', 'pronamic-pay-woocommerce' ),
					/* translators: %s: default code */
					sprintf( __( 'Default: <code>%s</code>', 'pronamic-pay-woocommerce' ), __( 'Order {order_number}', 'pronamic-pay-woocommerce' ) ),
					/* translators: %s: tags */
					sprintf( __( 'Tags: %s', 'pronamic-pay-woocommerce' ), $this->get_tags_html( [ '{order_number}', '{order_date}', '{payment_lines_name}', '{blogname}' ] ) )
				),
				'default'     => __( 'Order {order_number}', 'pronamic-pay-woocommerce' ),
			],
		];

		$this->maybe_add_ideal_issuers_settings_field();

		$this->maybe_add_change_payment_method_settings_fields( $description_prefix );

		if ( isset( $this->gateway_args['icon'] ) ) {
			$this->form_fields['icon']['default'] = $this->gateway_args['icon'];

			$this->form_fields['icon']['description'] = sprintf(
				'%s%s<br />%s',
				$description_prefix,
				__( 'This controls the icon which the user sees during checkout.', 'pronamic-pay-woocommerce' ),
				/* translators: %s: default code */
				sprintf( __( 'Default: <code>%s</code>', 'pronamic-pay-woocommerce' ), $this->form_fields['icon']['default'] )
			);
		}

		if ( isset( $this->gateway_args['form_fields'] ) && is_array( $this->gateway_args['form_fields'] ) ) {
			foreach ( $this->gateway_args['form_fields'] as $name => $field ) {
				if ( ! isset( $this->form_fields[ $name ] ) ) {
					$this->form_fields[ $name ] = [];
				}

				foreach ( $field as $key => $value ) {
					$this->form_fields[ $name ][ $key ] = $value;
				}
			}
		}
	}

	/**
	 * Get show iDEAL issuers default.
	 *
	 * @return bool
	 */
	private function get_show_show_ideal_issuers_default() {
		if ( '' === $this->config_id ) {
			return false;
		}

		if ( '0' === $this->config_id ) {
			return false;
		}

		$config_post = \get_post( (int) $this->config_id );

		if ( null === $config_post ) {
			return false;
		}

		$config_post_date = \get_post_datetime( $config_post );

		if ( false === $config_post_date ) {
			return false;
		}

		$default_disabled_from_date = new DateTime( '2025-01-01' );

		if ( $config_post_date < $default_disabled_from_date ) {
			return true;
		}

		return false;
	}

	/**
	 * Maybe add settings field for showing iDEAL issuers in checkout.
	 *
	 * @return void
	 */
	private function maybe_add_ideal_issuers_settings_field() {
		// Check iDEAL payment method.
		if ( ! \in_array( $this->payment_method, [ PaymentMethods::IDEAL, PaymentMethods::DIRECT_DEBIT_IDEAL ], true ) ) {
			return;
		}

		$this->form_fields['show_ideal_issuers'] = [
			'type'        => 'checkbox',
			'title'       => \__( 'Show iDEAL issuers', 'pronamic-pay-woocommerce' ),
			'label'       => \__( 'Show iDEAL issuer selection field if available', 'pronamic-pay-woocommerce' ),
			'description' => \__( 'With the introduction of the new iDEAL (2.0) in mid-2024, it is recommended to let customers select their bank on the new iDEAL payment screen. As a result, displaying iDEAL banks on your own website is discouraged.', 'pronamic-pay-woocommerce' ),
			'default'     => $this->get_show_show_ideal_issuers_default() ? 'yes' : 'no',
		];
	}

	/**
	 * Maybe add settings fields for subscription payment method changes.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/61
	 * @param string $description_prefix Description prefix.
	 * @return void
	 */
	private function maybe_add_change_payment_method_settings_fields( $description_prefix ) {
		if ( ! $this->has_pronamic_subscriptions_support() ) {
			return;
		}

		$minimum_amount = \wc_format_localized_price( (string) $this->get_change_payment_method_minimum_amount() );

		$this->form_fields['subscriptions'] = [
			'title'       => \__( 'Subscriptions', 'pronamic-pay-woocommerce' ),
			'type'        => 'title',
			'description' => \__( 'These settings apply when a customer changes the payment method of a subscription.', 'pronamic-pay-woocommerce' ),
		];

		$this->form_fields['change_payment_method_description'] = [
			'title'       => \__( 'Change Payment Method Description', 'pronamic-pay-woocommerce' ),
			'type'        => 'text',
			'description' => \sprintf(
				'%s%s<br />%s<br />%s',
				$description_prefix,
				\__( 'This controls the payment description when a customer changes the payment method of a subscription.', 'pronamic-pay-woocommerce' ),
				/* translators: %s: default code */
				\sprintf( \__( 'Default: <code>%s</code>', 'pronamic-pay-woocommerce' ), \__( 'Change payment method for subscription {subscription_number}', 'pronamic-pay-woocommerce' ) ),
				/* translators: %s: tags */
				\sprintf( \__( 'Tags: %s', 'pronamic-pay-woocommerce' ), $this->get_tags_html( [ '{subscription_number}', '{subscription_date}', '{blogname}' ] ) )
			),
			'default'     => \__( 'Change payment method for subscription {subscription_number}', 'pronamic-pay-woocommerce' ),
		];

		$this->form_fields['change_payment_method_amount'] = [
			'title'       => \__( 'Change Payment Method Amount', 'pronamic-pay-woocommerce' ),
			'type'        => 'price',
			'placeholder' => $minimum_amount,
			'description' => \sprintf(
				'%s%s<br />%s',
				$description_prefix,
				\__( 'Amount charged to verify the new payment method when a customer changes the payment method of a subscription. Leave empty to use the minimum amount of the payment method. Amounts below the minimum are raised to the minimum.', 'pronamic-pay-woocommerce' ),
				/* translators: %s: default amount */
				\sprintf( \__( 'Default: <code>%s</code>', 'pronamic-pay-woocommerce' ), $minimum_amount )
			),
			'default'     => '',
		];
	}

	/**
	 * Get minimum amount for a payment method change verification payment.
	 *
	 * @link https://help.mollie.com/hc/en-us/articles/115000667365-What-are-the-minimum-and-maximum-amounts-per-payment-method-
	 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/51
	 * @return float
	 */
	private function get_change_payment_method_minimum_amount() {
		return match ( $this->payment_method ) {
			PaymentMethods::BANCONTACT, PaymentMethods::DIRECT_DEBIT_BANCONTACT => 0.02,
			PaymentMethods::DIRECT_DEBIT_SOFORT, PaymentMethods::SOFORT => 0.10,
			PaymentMethods::APPLE_PAY, PaymentMethods::CARD, PaymentMethods::CREDIT_CARD, PaymentMethods::PAYPAL => 0.00,
			default => 0.01,
		};
	}

	/**
	 * Get change payment method amount.
	 *
	 * Uses the gateway setting, but never less than the payment method minimum.
	 *
	 * @return float
	 */
	private function get_change_payment_method_amount() {
		$minimum = $this->get_change_payment_method_minimum_amount();

		$setting = $this->get_pronamic_option( 'change_payment_method_amount' );

		if ( ! \is_numeric( $setting ) ) {
			return $minimum;
		}

		return \max( $minimum, (float) $setting );
	}

	/**
	 * Get description replacements for an order.
	 *
	 * @link https://github.com/woothemes/woocommerce/blob/v2.0.19/classes/emails/class-wc-email-new-order.php
	 * @param WC_Order $order Order.
	 * @return array<string, string>
	 */
	private function get_description_replacements( WC_Order $order ) {
		$blogname = get_option( 'blogname' );

		if ( empty( $blogname ) ) {
			$blogname = '';
		}

		// @link https://github.com/WordPress/WordPress/blob/3.8.1/wp-includes/pluggable.php#L1085.
		// The blogname option is escaped with `esc_html` on the way into the database in sanitize_option
		// we want to reverse this for the gateways.
		$blogname = wp_specialchars_decode( $blogname, ENT_QUOTES );

		return [
			'{blogname}'     => $blogname,
			'{site_title}'   => $blogname,
			'{order_date}'   => date_i18n( WooCommerce::get_date_format(), (int) WooCommerce::get_order_date( $order ) ),
			'{order_number}' => $order->get_order_number(),
		];
	}

	/**
	 * Get tags HTML for a setting description.
	 *
	 * @param string[] $tags Tags.
	 * @return string
	 */
	private function get_tags_html( $tags ) {
		return \implode(
			' ',
			\array_map(
				fn( $tag ) => '<code>' . $tag . '</code>',
				$tags
			)
		);
	}

	/**
	 * Get change payment method description.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function get_change_payment_method_description( WC_Order $order ) {
		$template = $this->get_pronamic_option( 'change_payment_method_description' );

		if ( ! \is_string( $template ) || '' === $template ) {
			$template = \__( 'Change payment method for subscription {subscription_number}', 'pronamic-pay-woocommerce' );
		}

		/**
		 * On a payment method change the order is the subscription itself,
		 * so the order number and date are those of the subscription.
		 */
		$replacements = $this->get_description_replacements( $order );

		return \strtr(
			$template,
			[
				'{blogname}'            => $replacements['{blogname}'],
				'{site_title}'          => $replacements['{site_title}'],
				'{subscription_number}' => $replacements['{order_number}'],
				'{subscription_date}'   => $replacements['{order_date}'],
			]
		);
	}

	/**
	 * Process the payment and return the result.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array
	 * @throws \Exception Throws exception if the payment cannot be initiated.
	 */
	public function process_payment( $order_id ) {
		// Gateway.
		$gateway = Plugin::get_gateway( (int) $this->config_id );

		if ( null === $gateway ) {
			$notice = __( 'The payment gateway could not be found.', 'pronamic-pay-woocommerce' );

			if ( current_user_can( 'manage_options' ) && empty( $this->config_id ) ) {
				// @link https://github.com/woothemes/woocommerce/blob/v2.1.5/includes/admin/settings/class-wc-settings-page.php#L66
				$notice = sprintf(
					/* translators: %s: WooCommerce checkout settings URL */
					__( 'You have to select a gateway configuration on the <a href="%s">WooCommerce checkout settings page</a>.', 'pronamic-pay-woocommerce' ),
					add_query_arg(
						[
							'page'    => 'wc-settings',
							'tab'     => 'checkout',
							'section' => sanitize_title( self::class ),
						],
						admin_url( 'admin.php' )
					)
				);
			}

			WooCommerce::add_notice( $notice, 'error' );

			return [ 'result' => 'failure' ];
		}

		// Order.
		$order = wc_get_order( $order_id );

		// Make sure this is a valid order.
		if ( ! ( $order instanceof \WC_Order ) ) {
			return [ 'result' => 'failure' ];
		}

		$payment = $this->new_pronamic_payment_from_wc_order( $order );

		/**
		 * Subscriptions.
		 */
		$subscriptions = $this->get_pronamic_subscriptions( $order );

		if ( \count( $subscriptions ) > 0 ) {
			$has_auto_renew = false;

			foreach ( $subscriptions as $subscription ) {
				// Add subscription and period.
				$payment->add_subscription( $subscription );

				$period = $this->get_subscription_period_from_order_items( $subscription, $order );

				if ( null === $period ) {
					$start_date = $subscription->get_start_date();

					$period = ( null === $start_date ) ? null : $subscription->get_period_for_date( $start_date );
				}

				if ( null !== $period ) {
					$payment->add_period( $period );
				}

				$subscription->save();

				$woocommerce_subscription_id = $subscription->get_source_id();

				$woocommerce_subscription = \wcs_get_subscription( $woocommerce_subscription_id );

				if ( false !== $woocommerce_subscription ) {
					$has_auto_renew = ( $has_auto_renew || ! $woocommerce_subscription->is_manual() );

					$previous_subscription = ( new SubscriptionHelper( $woocommerce_subscription ) )->get_pronamic_subscription();

					$woocommerce_subscription->add_meta_data( 'pronamic_subscription_id', $subscription->get_id(), true );

					$woocommerce_subscription->save();

					// The previous Pronamic subscription is no longer updated by WooCommerce.
					if ( null !== $previous_subscription && $previous_subscription->get_id() !== $subscription->get_id() ) {
						SubscriptionHelper::cancel_unused_pronamic_subscription(
							$previous_subscription,
							\sprintf(
								/* translators: 1: new Pronamic Pay subscription ID, 2: WooCommerce subscription ID */
								\__( 'Subscription cancelled because it has been replaced by subscription #%1$s for WooCommerce subscription #%2$s.', 'pronamic-pay-woocommerce' ),
								(string) $subscription->get_id(),
								(string) $woocommerce_subscription->get_id()
							)
						);
					}
				}
			}

			/**
			 * If one of the subscriptions needs to be automatically renewed, a
			 * mandate must be created with Mollie. For this we set the Mollie
			 * payments sequence type to 'first'.
			 *
			 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/58
			 */
			$payment->set_meta( 'mollie_sequence_type', $has_auto_renew ? 'first' : '' );
		}

		$this->connect_subscription_payment_renewal( $payment, $order );

		// Store WooCommerce gateway in payment meta.
		$payment->set_meta( 'woocommerce_payment_method', $this->id );
		$payment->set_meta( 'woocommerce_payment_method_title', $this->get_title() );

		// Set Mollie sequence type on payment method change.
		if ( \did_action( 'woocommerce_subscription_change_payment_method_via_pay_shortcode' ) ) {
			$payment->set_meta( 'mollie_sequence_type', 'first' );

			$payment->set_meta( 'woocommerce_subscription_change_payment_method', true );

			/**
			 * A payment method change is not a regular order payment, so use
			 * a separate description.
			 *
			 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/61
			 */
			$description = $this->get_change_payment_method_description( $order );

			$payment->set_description( $description );

			/**
			 * Use the change payment method amount for the verification payment.
			 */
			$total_amount = $payment->get_total_amount();

			if ( $total_amount->is_zero() ) {
				$total_amount = new Money( $this->get_change_payment_method_amount(), $total_amount->get_currency() );

				$lines = new PaymentLines();

				$line = $lines->new_line();

				$line->set_type( PaymentLineType::DIGITAL );
				$line->set_name( $description );
				$line->set_quantity( new Number( 1 ) );
				$line->set_unit_price( $total_amount );
				$line->set_total_amount( $total_amount );

				$payment->set_lines( $lines );

				$payment->set_total_amount( $total_amount );
			}
		}

		// Start payment.
		try {
			$payment = Plugin::start_payment( $payment );
		} catch ( \Exception $exception ) {
			$message = $exception->getMessage();

			if ( '' === $message ) {
				$message = Plugin::get_default_error_message();
			}

			WooCommerce::add_notice( $message, 'error' );

			return [
				'result' => 'failure',
			];
		}

		$this->store_payment_details( $order, $payment );

		// Return results array.
		return [
			'result'   => 'success',
			'redirect' => $payment->get_pay_redirect_url(),
		];
	}

	/**
	 * Store payment details.
	 *
	 * @link https://github.com/pronamic/pronamic.shop/issues/53
	 * @param WC_Order $order   WooCommerce order.
	 * @param Payment  $payment Pronamic payment.
	 * @return void
	 */
	private function store_payment_details( $order, $payment ) {
		// Store payment ID in WooCommerce order meta.
		$order->update_meta_data( '_pronamic_payment_id', (string) $payment->get_id() );

		$order->save();
	}

	/**
	 * New Pronamic payment from WooCommerce order.
	 *
	 * @param WC_Order $order Order.
	 * @return Payment
	 */
	private function new_pronamic_payment_from_wc_order( WC_Order $order ) {
		// Title.
		$title = sprintf(
			/* translators: %s: payment data title */
			__( 'Payment for %s', 'pronamic-pay-woocommerce' ),
			sprintf(
				/* translators: %s: order id */
				__( 'WooCommerce order %s', 'pronamic-pay-woocommerce' ),
				$order->get_order_number()
			)
		);

		// Description.
		if ( empty( $this->payment_description ) ) {
			$this->payment_description = $this->form_fields['payment_description']['default'];
		}

		$description = strtr( $this->payment_description, $this->get_description_replacements( $order ) );

		// Order helper.
		$order_helper = new OrderHelper( $order );

		// Contact name.
		$contact_name = $order_helper->get_contact_name();

		// Customer.
		$customer = $order_helper->get_customer();

		// Customer gender.
		$gender = null;

		$key = $this->id . '_gender';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( \array_key_exists( $key, $_POST ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$gender = \sanitize_text_field( \wp_unslash( $_POST[ $key ] ) );
		}

		$gender_field = \get_option( 'pronamic_pay_woocommerce_gender_field' );

		if ( ! empty( $gender_field ) ) {
			$gender = $order->get_meta( '_' . $gender_field, true );
		}

		if ( ! empty( $gender ) ) {
			$customer->set_gender( $gender );
		}

		// Customer birth date.
		$birth_date = null;

		$key = $this->id . '_birth_date';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( \array_key_exists( $key, $_POST ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$birth_date = \sanitize_text_field( \wp_unslash( $_POST[ $key ] ) );
		}

		$birth_date_field = \get_option( 'pronamic_pay_woocommerce_birth_date_field' );

		if ( ! empty( $birth_date_field ) ) {
			$birth_date = $order->get_meta( '_' . $birth_date_field, true );
		}

		if ( ! empty( $birth_date ) ) {
			$customer->set_birth_date( new DateTime( $birth_date ) );
		}

		// Billing address.
		$billing_address = new Address();
		$billing_address->set_name( $contact_name );
		$billing_address->set_company_name( WooCommerce::get_billing_company( $order ) );
		$billing_address->set_line_1( WooCommerce::get_billing_address_1( $order ) );
		$billing_address->set_line_2( WooCommerce::get_billing_address_2( $order ) );
		$billing_address->set_postal_code( WooCommerce::get_billing_postcode( $order ) );
		$billing_address->set_city( WooCommerce::get_billing_city( $order ) );
		$billing_address->set_email( WooCommerce::get_billing_email( $order ) );
		$billing_address->set_phone( WooCommerce::get_billing_phone( $order ) );

		$region = new Region();

		$region->set_code( WooCommerce::get_billing_state( $order ) );

		$billing_address->set_region( $region );

		$billing_country = WooCommerce::get_billing_country( $order );

		if ( ! empty( $billing_country ) ) {
			$billing_address->set_country_code( $billing_country );
			$billing_address->set_country_name( WC()->countries->get_countries()[ $billing_country ] ?? null );
		}

		// Shipping address.
		$shipping_name = new ContactName();
		$shipping_name->set_first_name( WooCommerce::get_shipping_first_name( $order ) );
		$shipping_name->set_last_name( WooCommerce::get_shipping_last_name( $order ) );

		$shipping_address = new Address();
		$shipping_address->set_name( $shipping_name );
		$shipping_address->set_company_name( WooCommerce::get_shipping_company( $order ) );
		$shipping_address->set_line_1( WooCommerce::get_shipping_address_1( $order ) );
		$shipping_address->set_line_2( WooCommerce::get_shipping_address_2( $order ) );
		$shipping_address->set_postal_code( WooCommerce::get_shipping_postcode( $order ) );
		$shipping_address->set_city( WooCommerce::get_shipping_city( $order ) );
		$shipping_address->set_region( WooCommerce::get_shipping_state( $order ) );
		$shipping_address->set_email( WooCommerce::get_shipping_email( $order ) );

		$shipping_country = WooCommerce::get_shipping_country( $order );

		if ( ! empty( $shipping_country ) ) {
			$shipping_address->set_country_code( $shipping_country );
			$shipping_address->set_country_name( WC()->countries->get_countries()[ $shipping_country ] ?? null );
		}

		$payment = new Payment();

		$payment->set_meta( 'woocommerce_order_id', $order->get_id() );

		$payment->order_id = $order->get_order_number();

		$payment->title = $title;

		$payment->set_config_id( (int) $this->config_id );
		$payment->set_description( $description );

		$payment->set_payment_method( $this->payment_method );

		// Issuer.
		$key = $this->id . '_issuer_id';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( \array_key_exists( $key, $_POST ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$issuer = \sanitize_text_field( \wp_unslash( $_POST[ $key ] ) );

			$payment->set_meta( 'issuer', $issuer );
		}

		$payment->set_source( Extension::SLUG );
		$payment->set_source_id( WooCommerce::get_order_id( $order ) );

		$payment->set_customer( $customer );
		$payment->set_billing_address( $billing_address );
		$payment->set_shipping_address( $shipping_address );

		$amount          = WooCommerce::get_order_total( $order );
		$tax_amount      = WooCommerce::get_order_total_tax( $order );
		$shipping_amount = WooCommerce::get_order_shipping_total( $order );

		/*
		 * WooCommerce Deposits remaining amount.
		 * @since 1.1.6
		 */
		if ( WooCommerce::order_has_status( $order, 'partially-paid' ) && isset( $order->wc_deposits_remaining ) ) {
			$amount          = $order->wc_deposits_remaining;
			$tax_amount      = null;
			$shipping_amount = null;
		}

		// Set shipping amount.
		$payment->set_shipping_amount(
			new Money(
				$shipping_amount,
				WooCommerce::get_currency()
			)
		);

		// Set total amount.
		$payment->set_total_amount(
			new TaxedMoney(
				$amount,
				WooCommerce::get_currency(),
				$tax_amount
			)
		);

		// Payment lines and order items.
		$payment->lines = $order_helper->get_lines();

		return $payment;
	}

	/**
	 * Get Pronamic subscriptions.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return Subscription[]
	 */
	private function get_pronamic_subscriptions( WC_Order $order ) {
		$pronamic_subscriptions = [];

		if ( ! \function_exists( '\wcs_get_subscriptions_for_order' ) ) {
			return $pronamic_subscriptions;
		}

		$woocommerce_subscriptions = \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] );

		foreach ( $woocommerce_subscriptions as $woocommerce_subscription ) {
			$pronamic_subscription = new Subscription();

			$subscription_updater = new SubscriptionUpdater( $woocommerce_subscription, $pronamic_subscription );

			$subscription_updater->update_pronamic_subscription();

			$pronamic_subscriptions[] = $pronamic_subscription;
		}

		return $pronamic_subscriptions;
	}

	/**
	 * Connection subscription payment renewal.
	 *
	 * @param Payment  $payment Payment.
	 * @param WC_Order $order   WooCommerce order.
	 * @return void
	 */
	private function connect_subscription_payment_renewal( $payment, $order ) {
		if ( ! \function_exists( '\wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		$woocommerce_subscriptions = \wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'renewal' ] );

		// Add subscription on payment method change.
		if ( $order instanceof \WC_Subscription ) {
			$woocommerce_subscriptions[] = $order;
		}

		foreach ( $woocommerce_subscriptions as $woocommerce_subscription ) {
			$subscription_helper = new SubscriptionHelper( $woocommerce_subscription );

			$pronamic_subscription = $subscription_helper->get_pronamic_subscription();

			if ( null === $pronamic_subscription ) {
				continue;
			}

			$payment->add_subscription( $pronamic_subscription );

			$period = $this->get_subscription_period_from_order_items( $pronamic_subscription, $order );

			if ( null !== $period && ! $this->payment_has_period_for_subscription( $payment, $pronamic_subscription ) ) {
				$payment->add_period( $period );
			}
		}
	}

	/**
	 * Get subscription period from order items.
	 *
	 * The "Pronamic period information for WooCommerce Subscriptions" plugin
	 * stores the period of subscription (renewal) order items in the
	 * `_pronamic_start_date` and `_pronamic_end_date` order item meta.
	 *
	 * @link https://github.com/pronamic/pronamic-woocommerce-subscriptions-period
	 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/68
	 * @param Subscription $pronamic_subscription Pronamic subscription.
	 * @param WC_Order     $order                 WooCommerce order.
	 * @return SubscriptionPeriod|null
	 */
	private function get_subscription_period_from_order_items( Subscription $pronamic_subscription, WC_Order $order ) {
		if ( ! \function_exists( '\wcs_get_subscription' ) ) {
			return null;
		}

		$woocommerce_subscription = \wcs_get_subscription( $pronamic_subscription->get_source_id() );

		if ( false === $woocommerce_subscription ) {
			return null;
		}

		$product_ids = [];

		foreach ( $woocommerce_subscription->get_items() as $subscription_item ) {
			$product_ids[] = \wcs_get_canonical_product_id( $subscription_item );
		}

		foreach ( $order->get_items() as $order_item ) {
			if ( ! \in_array( \wcs_get_canonical_product_id( $order_item ), $product_ids, true ) ) {
				continue;
			}

			$start_date_string = $order_item->get_meta( '_pronamic_start_date' );
			$end_date_string   = $order_item->get_meta( '_pronamic_end_date' );

			if ( ! \is_string( $start_date_string ) || '' === $start_date_string ) {
				continue;
			}

			if ( ! \is_string( $end_date_string ) || '' === $end_date_string ) {
				continue;
			}

			try {
				$start_date = new DateTimeImmutable( $start_date_string, new DateTimeZone( 'UTC' ) );
				$end_date   = new DateTimeImmutable( $end_date_string, new DateTimeZone( 'UTC' ) );
			} catch ( \Exception $exception ) {
				continue;
			}

			$phase = $pronamic_subscription->get_phase_for_date( $start_date );

			if ( null === $phase ) {
				return null;
			}

			return new SubscriptionPeriod( $phase, $start_date, $end_date, $phase->get_amount() );
		}

		return null;
	}

	/**
	 * Check if payment has a period for the specified subscription.
	 *
	 * @param Payment      $payment      Payment.
	 * @param Subscription $subscription Subscription.
	 * @return bool
	 */
	private function payment_has_period_for_subscription( Payment $payment, Subscription $subscription ) {
		$periods = $payment->get_periods();

		if ( null === $periods ) {
			return false;
		}

		foreach ( $periods as $period ) {
			if ( $period->get_phase()->get_subscription()->get_id() === $subscription->get_id() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Process WooCommerce Subscriptions payment.
	 *
	 * This method is hooked in to the 'woocommerce_scheduled_subscription_payment_{$payment_method}' action.
	 *
	 * @param float    $amount Subscription payment amount.
	 * @param WC_Order $order  WooCommerce order.
	 * @return void
	 * @throws \WC_Data_Exception Throws exception when invalid order data is found.
	 */
	public function process_subscription_payment( $amount, $order ) {
		$payment = $this->new_pronamic_payment_from_wc_order( $order );

		$this->connect_subscription_payment_renewal( $payment, $order );

		$payment->set_meta( 'mollie_sequence_type', 'recurring' );

		try {
			$payment = Plugin::start_payment( $payment );
		} catch ( \Exception $exception ) {
			/**
			 * The payment is already marked as failed by `Plugin::start_payment()`,
			 * which also updates the renewal order and subscription status. We don't
			 * rethrow the exception, so the scheduled action doesn't fail.
			 *
			 * @link https://github.com/pronamic/wp-pronamic-pay-woocommerce/issues/92
			 */
			$order->add_order_note(
				\sprintf(
					/* translators: %s: error message */
					\__( 'Renewal payment could not be started: %s', 'pronamic-pay-woocommerce' ),
					\esc_html( $exception->getMessage() )
				)
			);
		}

		if ( PaymentStatus::OPEN === $payment->get_status() ) {
			$order->set_status( WooCommerce::ORDER_STATUS_ON_HOLD );
		}

		$this->store_payment_details( $order, $payment );
	}

	/**
	 * Maybe add refunds support.
	 */
	public function maybe_add_refunds_support() {
		$gateway = Plugin::get_gateway( $this->config_id );

		if ( null !== $gateway && $gateway->supports( 'refunds' ) ) {
			$this->supports[] = 'refunds';
		}
	}

	/**
	 * Has Pronamic subscriptions support.
	 *
	 * @return bool
	 */
	private function has_pronamic_subscriptions_support() {
		$gateway = Plugin::get_gateway( $this->config_id );

		if ( null === $gateway ) {
			return false;
		}

		if ( null === $this->payment_method ) {
			return false;
		}

		$payment_method_object = $gateway->get_payment_method( $this->payment_method );

		if ( null === $payment_method_object ) {
			return false;
		}

		return $payment_method_object->supports( 'recurring' );
	}

	/**
	 * Maybe add subscriptions support.
	 *
	 * @return void
	 */
	public function maybe_add_subscriptions_support() {
		if ( ! $this->has_pronamic_subscriptions_support() ) {
			return;
		}

		$this->supports[] = 'subscriptions';
		$this->supports[] = 'subscription_amount_changes';
		$this->supports[] = 'subscription_cancellation';
		$this->supports[] = 'subscription_date_changes';
		$this->supports[] = 'subscription_payment_method_change_customer';
		$this->supports[] = 'subscription_reactivation';
		$this->supports[] = 'subscription_suspension';
		$this->supports[] = 'multiple_subscriptions';
	}

	/**
	 * Process refund.
	 *
	 * @param int        $order_id Order ID.
	 * @param float|null $amount   Amount.
	 * @param string     $reason   Reason.
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		// Check gateway.
		$gateway = Plugin::get_gateway( $this->config_id );

		if ( null === $gateway ) {
			return new \WP_Error(
				'pronamic-pay-woocommerce-refund-gateway',
				__( 'Unable to process refund as gateway configuration does not exist.', 'pronamic-pay-woocommerce' )
			);
		}

		// Create refund.
		$order = \wc_get_order( $order_id );

		$amount = new Money( $amount, $order->get_currency( 'raw' ) );

		$payment_id = $order->get_meta( '_pronamic_payment_id' );

		$payment = \get_pronamic_payment( $payment_id );

		if ( null === $payment ) {
			return new \WP_Error(
				'pronamic-pay-woocommerce-refund-payment',
				\__( 'Cannot process refund because payment could not be found.', 'pronamic-pay-woocommerce' )
			);
		}

		$payment_lines = $payment->get_lines();

		$refund = new Refund( $payment, $amount );

		$refund->created_by = \wp_get_current_user();

		$refund->set_description( $reason );

		$refunds = $order->get_refunds();

		$refund_order = reset( $refunds );

		if ( false !== $refund_order ) {
			$items = $refund_order->get_items( [ 'line_item', 'fee', 'shipping' ] );

			foreach ( $items as $item_id => $item ) {
				$line = $refund->lines->new_line();

				$type = OrderItemType::transform( $item );

				// Quantity.
				$quantity = wc_stock_amount( $item['qty'] );

				if ( PaymentLineType::SHIPPING === $type ) {
					$quantity = -1;
				}

				// Tax.
				$tax_rate_id = WooCommerce::get_order_item_tax_rate_id( $item );

				$percent = is_null( $tax_rate_id ) ? null : \WC_Tax::get_rate_percent_value( $tax_rate_id );

				// Set line properties.
				$line->set_id( $item_id );
				$line->set_quantity( Number::from_mixed( $quantity )->negative() );
				$line->set_total_amount( new TaxedMoney( -1 * $refund_order->get_line_total( $item, true ), WooCommerce::get_currency(), -1 * $refund_order->get_line_tax( $item ), $percent ) );
				$line->set_meta( 'woocommerce_refunded_item_id', $item->get_meta( '_refunded_item_id' ) );

				if ( null !== $payment_lines ) {
					$payment_line = $payment_lines->first( $item->get_meta( '_refunded_item_id' ) );

					if ( null !== $payment_line ) {
						$line->meta = $payment_line->meta;

						$line->set_payment_line( $payment_line );
					}
				}
			}

			$refund->meta['woocommerce_order_id'] = $refund_order->get_id();
		}

		try {
			Plugin::create_refund( $refund );

			$note = \sprintf(
				/* translators: 1: formatted refund amount, 2: refund gateway reference */
				\__( 'Created refund of %1$s with reference `%2$s`.', 'pronamic-pay-woocommerce' ),
				\esc_html( $amount->format_i18n() ),
				\esc_html( $refund->psp_id )
			);

			$order->add_order_note( $note );
		} catch ( \Exception $e ) {
			return new \WP_Error(
				'pronamic-pay-woocommerce-refund',
				$e->getMessage()
			);
		}

		return true;
	}

	/**
	 * Payment fields
	 *
	 * @link https://github.com/woothemes/woocommerce/blob/v1.6.6/templates/checkout/form-pay.php#L66
	 * @api https://woocommerce.com/document/payment-gateway-api/
	 * @return void
	 */
	public function payment_fields() {
		// @link https://github.com/woothemes/woocommerce/blob/v1.6.6/classes/gateways/class-wc-payment-gateway.php#L181
		parent::payment_fields();

		$fields = $this->get_input_fields();

		$this->print_fields( $fields );
	}


	/**
	 * Filtered payment fields.
	 *
	 * @internal Pronamic internal helper function to get input fields, also used for
	 *           the WooCommerce checkout block.
	 * @return Field[]
	 */
	public function get_input_fields() {
		$gateway = Plugin::get_gateway( $this->config_id );

		if ( null === $gateway ) {
			return [];
		}

		$payment_method_object = $gateway->get_payment_method( $this->payment_method );

		if ( null === $payment_method_object ) {
			return [];
		}

		$fields = \array_filter(
			$payment_method_object->get_fields(),
			function ( $field ) {
				switch ( $field->get_id() ) {
					case 'pronamic_pay_birth_date':
						return '1' !== get_option( 'pronamic_pay_woocommerce_birth_date_field_enable' );

					case 'pronamic_pay_gender':
						return '1' !== get_option( 'pronamic_pay_woocommerce_gender_field_enable' );
				}

				if ( \str_contains( $field->get_id(), 'ideal' ) && \str_contains( $field->get_id(), 'issuer' ) ) {
					return 'yes' === $this->get_pronamic_option( 'show_ideal_issuers' );
				}

				return true;
			}
		);

		return $fields;
	}

	/**
	 * Print the specified fields.
	 *
	 * @internal Pronamic internal helper function to print fields.
	 * @param array $fields Fields to print.
	 * @return void
	 */
	private function print_fields( $fields ) {
		if ( empty( $fields ) ) {
			return;
		}

		?>

		<fieldset id="<?php echo esc_attr( $this->id ); ?>-form" class="wc-payment-form">
			<?php

			foreach ( $fields as $field ) {
				echo '<p class="form-row form-row-wide">';

				$label = $field->get_label();

				if ( ! empty( $label ) ) {
					\printf(
						'<label for="%s">%s</label> ',
						\esc_attr( $field->get_id() ),
						\esc_html( $label )
					);
				}

				try {
					$field->output();
				} catch ( \Exception $e ) {
					echo \esc_html( $e->getMessage() );
				}

				echo '</p>';
			}

			?>

			<div class="clear"></div>
		</fieldset>

		<?php
	}

	/**
	 * Validate required payment method input fields after checkout.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Checkout validation errors.
	 * @return void
	 */
	public function after_checkout_validation( $data, $errors ) {
		if ( ! isset( $data['payment_method'] ) || $this->id !== $data['payment_method'] ) {
			return;
		}

		$input_ids = [
			'gender',
			'birth_date',
		];

		foreach ( $input_ids as $input_id ) {
			$input_name = sprintf( '%s_%s', $this->id, $input_id );

			if ( ! array_key_exists( $input_name, $data ) ) {
				continue;
			}

			$input_value = $data[ $input_name ];

			// Add error for empty input value.
			if ( empty( $input_value ) ) {
				$error = sprintf(
					/* translators: %s: payment method title */
					__( 'A required field for the %s payment method is empty.', 'pronamic-pay-woocommerce' ),
					$this->method_title
				);

				$errors->add( $this->id, $error );
			}
		}
	}
}
