<?php
/**
 * Credit for leftover Premium time when a reader moved from Substack (Premium with an end date, no
 * subscription, so WooCommerce sees S$0 paid) buys Brain Yearly.
 *
 * Value of the time left = days left / 365 x Premium yearly price (S$98).
 *   - Worth less than the Brain Yearly price: it comes off today's price (they pay the difference).
 *   - Worth more: they pay nothing today and the first charge is moved later by the extra time
 *     (the subscription gets a free trial of that many days). They then renew at the normal price.
 * Applies once per reader, to Brain Yearly and Brain Monthly, and not to DWI members (they have the free year).
 *
 * Turn it off with:  add_filter( 'drwealth_brain_credit_enabled', '__return_false' );
 *
 * @package drwealth-utilities
 */

defined( 'ABSPATH' ) || exit;

/** Products the credit applies to, with the days one paid period covers. */
function drwealth_credit_products() {
	return (array) apply_filters(
		'drwealth_brain_credit_products',
		array(
			146205145 => 365,     // Brain Yearly.
			146205122 => 30.4375, // Brain Monthly.
		)
	);
}
const DRWEALTH_CREDIT_USED_META  = '_drwealth_premium_credit_used';

/**
 * What the reader's leftover Premium is worth, or null if they don't qualify.
 *
 * @return array{left_days:float,value:float}|null
 */
function drwealth_credit_for_user( $user_id ) {
	if ( ! apply_filters( 'drwealth_brain_credit_enabled', true ) || ! $user_id || ! function_exists( 'wc_memberships_get_user_membership' ) ) {
		return null;
	}

	if ( get_user_meta( $user_id, DRWEALTH_CREDIT_USED_META, true ) ) {
		return null; // Already used once.
	}

	// DWI members use the free year instead.
	if ( defined( 'DRWEALTH_BRAIN_DWI_SLUG' ) && function_exists( 'drwealth_brain_is_active_member' ) && drwealth_brain_is_active_member( $user_id, DRWEALTH_BRAIN_DWI_SLUG ) ) {
		return null;
	}

	$premium = wc_memberships_get_user_membership( $user_id, 'premium-membership' );

	if ( ! ( $premium instanceof WC_Memberships_User_Membership ) || ! $premium->is_active() ) {
		return null;
	}

	// A Premium that comes from a real subscription is handled by WooCommerce itself.
	if ( is_callable( array( $premium, 'get_subscription_id' ) ) && $premium->get_subscription_id() ) {
		return null;
	}

	$end = (int) $premium->get_end_date( 'timestamp' );

	if ( ! $end || $end <= time() ) {
		return null; // Lifetime (no end date) or already ended: nothing to credit.
	}

	$left_days = ( $end - time() ) / DAY_IN_SECONDS;
	$year      = (float) apply_filters( 'drwealth_brain_premium_year_price', function_exists( 'drwealth_brain_price' ) ? drwealth_brain_price( 146205144, 98 ) : 98 );

	return array(
		'left_days' => $left_days,
		'value'     => round( $left_days / 365 * $year, 2 ),
	);
}

/** Brain Yearly or Monthly line in the cart, or null. */
function drwealth_credit_cart_item( $cart ) {
	$ids = array_keys( drwealth_credit_products() );

	foreach ( $cart->get_cart() as $item ) {
		if ( in_array( (int) $item['product_id'], $ids, true ) || ( ! empty( $item['variation_id'] ) && in_array( (int) $item['variation_id'], $ids, true ) ) ) {
			return $item;
		}
	}

	return null;
}

/** Price of Brain Yearly for this reader (so a DWI discount, if any, is respected). */
function drwealth_credit_price( $item ) {
	$product = $item['data'];

	return ( $product && is_callable( array( $product, 'get_price' ) ) ) ? (float) $product->get_price() : 0.0;
}

/** True while WooCommerce is calculating the first payment (not the renewals). */
function drwealth_credit_is_initial_cart() {
	if ( class_exists( 'WC_Subscriptions_Cart' ) && is_callable( array( 'WC_Subscriptions_Cart', 'get_calculation_type' ) ) ) {
		return 'none' === WC_Subscriptions_Cart::get_calculation_type();
	}

	return true;
}

/* ------------------------------------------------------------------ Worth less than a year: take it off today's price */

add_action(
	'woocommerce_cart_calculate_fees',
	function ( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		if ( ! is_user_logged_in() || ! drwealth_credit_is_initial_cart() ) {
			return;
		}

		$item   = drwealth_credit_cart_item( $cart );
		$credit = drwealth_credit_for_user( get_current_user_id() );

		if ( ! $item || ! $credit ) {
			return;
		}

		$price = drwealth_credit_price( $item );

		// Worth a full year or more: handled by the free first period below, so no fee here.
		if ( $price <= 0 || $credit['value'] >= $price ) {
			return;
		}

		$cart->add_fee( 'Credit for your remaining Premium time', -1 * $credit['value'], false );
	}
);

/* ------------------------------------------------------------------ Worth a year or more: free first period */

/** Days of free first period for a cart item, or 0. */
function drwealth_credit_trial_days( $product ) {
	$products = drwealth_credit_products();

	if ( ! is_user_logged_in() || ! $product || ! isset( $products[ (int) $product->get_id() ] ) || ( is_admin() && ! wp_doing_ajax() ) ) {
		return 0;
	}

	$credit = drwealth_credit_for_user( get_current_user_id() );
	$price  = (float) $product->get_price();

	if ( ! $credit || $price <= 0 || $credit['value'] < $price ) {
		return 0;
	}

	// The credit buys value / price paid periods of Brain in total, so the free period is that long.
	return (int) round( $credit['value'] / $price * (float) $products[ (int) $product->get_id() ] );
}

add_filter(
	'woocommerce_subscriptions_product_trial_length',
	function ( $length, $product ) {
		$days = drwealth_credit_trial_days( $product );

		return $days > 0 ? $days : $length;
	},
	20,
	2
);

add_filter(
	'woocommerce_subscriptions_product_trial_period',
	function ( $period, $product ) {
		return drwealth_credit_trial_days( $product ) > 0 ? 'day' : $period;
	},
	20,
	2
);

/* ------------------------------------------------------------------ Mark the credit as used (once per reader) */

function drwealth_credit_mark_used( $order_id ) {
	$order = wc_get_order( $order_id );

	if ( ! $order || ! $order->get_user_id() || $order->get_meta( '_drwealth_credit_checked' ) ) {
		return;
	}

	$has_brain = false;

	foreach ( $order->get_items() as $line ) {
		if ( isset( drwealth_credit_products()[ (int) $line->get_product_id() ] ) ) {
			$has_brain = true;
			break;
		}
	}

	if ( ! $has_brain ) {
		return;
	}

	$order->update_meta_data( '_drwealth_credit_checked', 1 );

	// Credited if the order has the credit fee, or if it was a free first period (nothing to pay, trial used).
	$credited = false;

	foreach ( $order->get_fees() as $fee ) {
		if ( 0 === strpos( $fee->get_name(), 'Credit for your remaining Premium time' ) ) {
			$credited = true;
		}
	}

	if ( ! $credited && function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order ) && 0.0 === (float) $order->get_total() ) {
		$credited = true;
	}

	if ( $credited ) {
		update_user_meta( $order->get_user_id(), DRWEALTH_CREDIT_USED_META, current_time( 'mysql' ) );
		$order->add_order_note( 'Premium credit used for this reader (once only).' );
	}

	$order->save();
}

add_action( 'woocommerce_payment_complete', 'drwealth_credit_mark_used' );
add_action( 'woocommerce_order_status_processing', 'drwealth_credit_mark_used' );
add_action( 'woocommerce_order_status_completed', 'drwealth_credit_mark_used' );
