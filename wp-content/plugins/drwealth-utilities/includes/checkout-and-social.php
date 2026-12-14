<?php
/**
 * - Checkout: no phone number field.
 * - People who sign up with Google (Nextend Social Login) never choose a password, so
 *   they don't get the "set your password" welcome email.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Classic checkout: drop the phone field (filter drwealth_checkout_hide_phone to turn off).
add_filter(
	'woocommerce_checkout_fields',
	function ( $fields ) {
		if ( apply_filters( 'drwealth_checkout_hide_phone', true ) && isset( $fields['billing']['billing_phone'] ) ) {
			unset( $fields['billing']['billing_phone'] );
		}

		return $fields;
	},
	99
);

// Note when an account is being created by a social login (Nextend).
add_action(
	'nsl_register_new_user',
	function () {
		$GLOBALS['drwealth_social_registering'] = true;
	},
	1
);

// WordPress's "welcome, set your password" email to the new user: skip it for social sign-ups.
add_filter(
	'wp_send_new_user_notification_to_user',
	function ( $send, $user = null ) {
		if ( ! empty( $GLOBALS['drwealth_social_registering'] ) || isset( $_REQUEST['loginSocial'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return apply_filters( 'drwealth_skip_password_email_for_social', true ) ? false : $send;
		}

		return $send;
	},
	10,
	2
);
