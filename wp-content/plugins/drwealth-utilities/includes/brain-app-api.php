<?php
/**
 * Brain app API: lets the separate Brain app (my.drwealth.com) talk to this site.
 *
 * Everything the app calls is signed with a shared secret (HMAC-SHA256), so only the
 * app can use it. Nothing here is public. See BRAIN-APP-API.md for how the app calls it.
 *
 *  1. Login hand-off ("SSO"): the app sends the reader to drwealth.com, they log in here,
 *     and come back to the app with a one-time code the app exchanges for who they are.
 *  2. GET  /wp-json/drwealth/v1/brain/access     - does this person have Brain? (also: free year available?)
 *  3. POST /wp-json/drwealth/v1/brain/free-year  - start a DWI member's free year of Brain.
 *  4. POST /wp-json/drwealth/v1/brain/sso-exchange - swap the one-time code for the person's details.
 *
 * The free year: Brain membership with a 1 year end date and no subscription, only for
 * active "DWI Members", only once, only up to the deadline. If they pay for Premium, the
 * next Premium charge (or the end date, for readers moved from Substack) moves 1 year later.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const DRWEALTH_BRAIN_DWI_SLUG     = 'dwi-members';
const DRWEALTH_BRAIN_PLAN_SLUG    = 'brain-membership';
const DRWEALTH_BRAIN_PREMIUM_SLUG = 'premium-membership';
const DRWEALTH_BRAIN_STARTED_META = '_drwealth_brain_free_year_started';

/* ------------------------------------------------------------------ Secret + signing */

/** The shared secret. Set DRWEALTH_BRAIN_API_SECRET in wp-config.php, or one is made and kept in the database. */
function drwealth_brain_secret() {
	if ( defined( 'DRWEALTH_BRAIN_API_SECRET' ) && DRWEALTH_BRAIN_API_SECRET ) {
		return (string) DRWEALTH_BRAIN_API_SECRET;
	}

	$secret = get_option( 'drwealth_brain_api_secret' );

	if ( ! $secret ) {
		$secret = wp_generate_password( 48, false, false );
		update_option( 'drwealth_brain_api_secret', $secret, false );
	}

	return (string) $secret;
}

/** HMAC-SHA256 (hex) of the parts joined with new lines. */
function drwealth_brain_sign( $parts ) {
	return hash_hmac( 'sha256', implode( "\n", $parts ), drwealth_brain_secret() );
}

/**
 * Check a signed request. The signature is sign( [ action, value, ts ] ) where value is
 * the email (access, free-year) or the code (sso-exchange). ts is a unix timestamp,
 * accepted for 10 minutes either side.
 *
 * @return string|WP_Error The signed value (lower-cased) or an error.
 */
function drwealth_brain_verify( WP_REST_Request $request, $action, $field ) {
	$value = strtolower( trim( (string) $request->get_param( $field ) ) );
	$ts    = (int) $request->get_param( 'ts' );
	$sig   = strtolower( trim( (string) $request->get_param( 'sig' ) ) );

	if ( '' === $value || ! $ts || '' === $sig ) {
		return new WP_Error( 'bad_request', 'Needs ' . $field . ', ts and sig.', array( 'status' => 400 ) );
	}

	if ( abs( time() - $ts ) > 600 ) {
		return new WP_Error( 'expired', 'Request is too old (or the clock is wrong). Send a fresh ts.', array( 'status' => 401 ) );
	}

	if ( ! hash_equals( drwealth_brain_sign( array( $action, $value, (string) $ts ) ), $sig ) ) {
		return new WP_Error( 'bad_signature', 'Signature does not match.', array( 'status' => 401 ) );
	}

	return $value;
}

/* ------------------------------------------------------------------ Membership helpers */

function drwealth_brain_ready() {
	return function_exists( 'wc_memberships_get_user_membership' ) && function_exists( 'wc_memberships_create_user_membership' );
}

/** The last day a free year can be started (site time), as a unix timestamp. Filter: drwealth_brain_free_year_deadline. */
function drwealth_brain_deadline() {
	$end = new DateTimeImmutable( '2027-12-31 23:59:59', wp_timezone() );

	return (int) apply_filters( 'drwealth_brain_free_year_deadline', $end->getTimestamp() );
}

function drwealth_brain_is_active_member( $user_id, $slug ) {
	return function_exists( 'wc_memberships_is_user_active_member' ) && wc_memberships_is_user_active_member( $user_id, $slug );
}

/** End of a membership as a unix timestamp (0 = no end date or none). */
function drwealth_brain_membership_end( $user_id, $slug ) {
	$membership = wc_memberships_get_user_membership( $user_id, $slug );

	if ( ! $membership instanceof WC_Memberships_User_Membership ) {
		return 0;
	}

	return (int) $membership->get_end_date( 'timestamp' );
}

/** Everything the app may want to know about a person. */
function drwealth_brain_status( $user_id ) {
	$has_brain = drwealth_brain_is_active_member( $user_id, DRWEALTH_BRAIN_PLAN_SLUG );
	$started   = get_user_meta( $user_id, DRWEALTH_BRAIN_STARTED_META, true );
	$dwi       = drwealth_brain_is_active_member( $user_id, DRWEALTH_BRAIN_DWI_SLUG );
	$end       = $has_brain ? drwealth_brain_membership_end( $user_id, DRWEALTH_BRAIN_PLAN_SLUG ) : 0;

	return array(
		'has_brain'           => (bool) $has_brain,
		'brain_ends'          => $end ? gmdate( 'c', $end ) : null, // null = no end date.
		'is_dwi_member'       => (bool) $dwi,
		'free_year_started'   => $started ? true : false,
		'free_year_available' => ( $dwi && ! $started && ! $has_brain && time() <= drwealth_brain_deadline() ),
	);
}

/* ------------------------------------------------------------------ Starting the free year */

/**
 * Give a DWI member their free year of Brain. Safe to call twice: the second call changes nothing.
 *
 * @return array|WP_Error
 */
function drwealth_brain_start_free_year( $user_id ) {
	$user_id = (int) $user_id;

	if ( ! drwealth_brain_ready() ) {
		return new WP_Error( 'no_memberships', 'WooCommerce Memberships is not available.', array( 'status' => 500 ) );
	}

	$started = get_user_meta( $user_id, DRWEALTH_BRAIN_STARTED_META, true );

	if ( $started ) {
		$end = drwealth_brain_membership_end( $user_id, DRWEALTH_BRAIN_PLAN_SLUG );

		return array( 'status' => 'already_started', 'started_at' => $started, 'brain_ends' => $end ? gmdate( 'c', $end ) : null );
	}

	if ( ! drwealth_brain_is_active_member( $user_id, DRWEALTH_BRAIN_DWI_SLUG ) ) {
		return new WP_Error( 'not_dwi_member', 'This person is not an active DWI member.', array( 'status' => 403 ) );
	}

	if ( time() > drwealth_brain_deadline() ) {
		return new WP_Error( 'deadline_passed', 'The free year can no longer be started.', array( 'status' => 403 ) );
	}

	if ( drwealth_brain_is_active_member( $user_id, DRWEALTH_BRAIN_PLAN_SLUG ) ) {
		return new WP_Error( 'already_has_brain', 'This person already has Brain.', array( 'status' => 409 ) );
	}

	$plan = wc_memberships_get_membership_plan( DRWEALTH_BRAIN_PLAN_SLUG );

	if ( ! $plan ) {
		return new WP_Error( 'no_brain_plan', 'The Brain membership plan was not found.', array( 'status' => 500 ) );
	}

	$end_ts  = strtotime( '+1 year', time() );
	$end_gmt = gmdate( 'Y-m-d H:i:s', $end_ts ); // Memberships stores end dates in UTC.

	$membership = wc_memberships_get_user_membership( $user_id, $plan->get_id() );

	if ( ! $membership ) {
		$membership = wc_memberships_create_user_membership(
			array(
				'user_id' => $user_id,
				'plan_id' => $plan->get_id(),
			)
		);
	}

	if ( ! ( $membership instanceof WC_Memberships_User_Membership ) ) {
		$membership = wc_memberships_get_user_membership( $user_id, $plan->get_id() );
	}

	if ( ! ( $membership instanceof WC_Memberships_User_Membership ) ) {
		return new WP_Error( 'membership_failed', 'Could not create the Brain membership.', array( 'status' => 500 ) );
	}

	if ( 'active' !== $membership->get_status() ) {
		$membership->update_status( 'active' );
	}

	$membership->set_end_date( $end_gmt );
	$membership->add_note( 'Free year of Brain started (DWI Members). Ends ' . wp_date( 'j M Y', $end_ts ) . '.' );

	$extra   = 0;
	$premium = drwealth_brain_shift_premium( $user_id, $extra );

	// Premium with no card (moved from Substack): the time they had left becomes extra Brain time.
	if ( $extra > 0 ) {
		$end_ts += $extra;
		$membership->set_end_date( gmdate( 'Y-m-d H:i:s', $end_ts ) );
		$membership->add_note( sprintf( 'Left-over Premium time added to Brain: %d extra days. Brain now ends %s.', (int) round( $extra / DAY_IN_SECONDS ), wp_date( 'j M Y', $end_ts ) ) );
	}

	update_user_meta( $user_id, DRWEALTH_BRAIN_STARTED_META, current_time( 'mysql' ) );

	do_action( 'drwealth_brain_free_year_started', $user_id, $membership );

	return array(
		'status'     => 'started',
		'brain_ends' => gmdate( 'c', $end_ts ),
		'premium'    => $premium,
	);
}

/** Regular price of a product, or a fallback when it can't be read. */
function drwealth_brain_price( $product_id, $fallback ) {
	$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
	$price   = $product ? (float) $product->get_regular_price() : 0;

	return $price > 0 ? $price : (float) $fallback;
}

/**
 * Brain includes Premium, so they shouldn't pay for both. Move Premium one year later:
 * the next charge of a Premium subscription, or the end date of a Premium membership with
 * no subscription (readers moved from Substack). Lifetime Premium (no end date) is left alone.
 *
 * @return string What was done (for the response and the notes).
 */
function drwealth_brain_shift_premium( $user_id, &$extra_seconds = 0 ) {
	$extra_seconds = 0;

	$product_ids = (array) apply_filters( 'drwealth_brain_premium_product_ids', array( 146205096, 146205144 ) ); // Premium Monthly, Premium Yearly.

	if ( function_exists( 'wcs_get_users_subscriptions' ) ) {
		foreach ( wcs_get_users_subscriptions( $user_id ) as $subscription ) {
			if ( ! $subscription->has_status( 'active' ) ) {
				continue;
			}

			$is_premium = false;

			foreach ( $product_ids as $pid ) {
				if ( $subscription->has_product( (int) $pid ) ) {
					$is_premium = true;
					break;
				}
			}

			$next = $is_premium ? (int) $subscription->get_time( 'next_payment' ) : 0;

			if ( ! $next ) {
				continue;
			}

			$new = strtotime( '+1 year', $next );

			try {
				$subscription->update_dates( array( 'next_payment' => gmdate( 'Y-m-d H:i:s', $new ) ) );
				$subscription->add_order_note( 'Free year of Brain started: next payment moved from ' . wp_date( 'j M Y', $next ) . ' to ' . wp_date( 'j M Y', $new ) . '.' );

				return 'subscription_next_payment_moved';
			} catch ( Exception $e ) {
				$subscription->add_order_note( 'Free year of Brain started, but the next payment could not be moved: ' . $e->getMessage() );

				return 'subscription_not_moved: ' . $e->getMessage();
			}
		}
	}

	$premium = wc_memberships_get_user_membership( $user_id, DRWEALTH_BRAIN_PREMIUM_SLUG );

	if ( $premium instanceof WC_Memberships_User_Membership && $premium->is_active() ) {
		$end = (int) $premium->get_end_date( 'timestamp' );

		if ( $end ) {
			$left = $end - time();

			if ( $left <= 0 ) {
				return 'nothing_to_move';
			}

			// Value of the time left (at the Premium yearly price) divided by what a year of Brain costs.
			$premium_year = (float) apply_filters( 'drwealth_brain_premium_year_price', drwealth_brain_price( 146205144, 98 ) );
			// Insiders only: converted at the Insider price (Brain yearly with the DWI Members discount, 50% = S$99).
			$insider_off  = (float) apply_filters( 'drwealth_brain_insider_discount', 0.5 );

			// Agreed exception (3 readers with very large leftovers): their time is converted at the normal Brain price
			// instead. This only affects the conversion. If they buy Brain later they still pay the Insider price.
			$user          = get_userdata( $user_id );
			$full_rate_for = array_map( 'strtolower', (array) apply_filters( 'drwealth_brain_full_rate_emails', array( 'whoongchun@gmail.com', 'christophersoh@yahoo.com', 'wkjpoh@yahoo.com.au' ) ) );

			if ( $user && in_array( strtolower( $user->user_email ), $full_rate_for, true ) ) {
				$insider_off = 0;
			}

			$brain_year   = (float) apply_filters( 'drwealth_brain_convert_price', drwealth_brain_price( 146205145, 198 ) * ( 1 - $insider_off ) );
			$extra        = (int) round( $left * $premium_year / $brain_year );
			$max_extra    = (int) apply_filters( 'drwealth_brain_max_extra_seconds', 0 ); // 0 = no cap.
			$extra        = $max_extra > 0 ? min( $extra, $max_extra ) : $extra;

			$extra_seconds = $extra;
			$premium->add_note( sprintf( 'Free year of Brain started: Premium time left (%d days) was turned into %d extra days of Brain. The Premium end date is not changed.', (int) round( $left / DAY_IN_SECONDS ), (int) round( $extra / DAY_IN_SECONDS ) ) );

			return 'membership_time_added_to_brain';
		}
	}

	return 'nothing_to_move';
}

/**
 * Premium "ending soon" / "ended" emails must not go out while the person still has active Brain
 * (their Premium time was turned into Brain time, so it can run out during the Brain year).
 */
foreach ( array( 'wc_memberships_user_membership_ending_soon_email', 'wc_memberships_user_membership_ended_email', 'wc_memberships_user_membership_renewal_reminder_email' ) as $drwealth_brain_email_id ) {
	add_filter(
		'woocommerce_email_enabled_' . $drwealth_brain_email_id,
		function ( $enabled, $membership = null ) {
			if ( ! $enabled || ! ( $membership instanceof WC_Memberships_User_Membership ) || ! function_exists( 'wc_memberships_get_user_membership' ) ) {
				return $enabled;
			}

			$plan = $membership->get_plan();

			if ( ! $plan || DRWEALTH_BRAIN_PREMIUM_SLUG !== $plan->get_slug() ) {
				return $enabled;
			}

			$brain = wc_memberships_get_user_membership( $membership->get_user_id(), DRWEALTH_BRAIN_PLAN_SLUG );

			return ( $brain instanceof WC_Memberships_User_Membership && $brain->is_active() ) ? false : $enabled;
		},
		20,
		2
	);
}

/* ------------------------------------------------------------------ REST endpoints */

add_action(
	'rest_api_init',
	function () {
		$open = '__return_true'; // The signature is the lock (see drwealth_brain_verify()).

		register_rest_route(
			'drwealth/v1',
			'/brain/access',
			array(
				'methods'             => 'GET',
				'permission_callback' => $open,
				'callback'            => function ( WP_REST_Request $request ) {
					$email = drwealth_brain_verify( $request, 'access', 'email' );

					if ( is_wp_error( $email ) ) {
						return $email;
					}

					$user = get_user_by( 'email', $email );

					if ( ! $user ) {
						return rest_ensure_response( array( 'found' => false ) );
					}

					return rest_ensure_response( array_merge( array( 'found' => true, 'user_id' => $user->ID ), drwealth_brain_status( $user->ID ) ) );
				},
			)
		);

		register_rest_route(
			'drwealth/v1',
			'/brain/free-year',
			array(
				'methods'             => 'POST',
				'permission_callback' => $open,
				'callback'            => function ( WP_REST_Request $request ) {
					$email = drwealth_brain_verify( $request, 'free-year', 'email' );

					if ( is_wp_error( $email ) ) {
						return $email;
					}

					$user = get_user_by( 'email', $email );

					if ( ! $user ) {
						return new WP_Error( 'no_such_user', 'No account with that email.', array( 'status' => 404 ) );
					}

					$result = drwealth_brain_start_free_year( $user->ID );

					return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
				},
			)
		);

		register_rest_route(
			'drwealth/v1',
			'/brain/sso-exchange',
			array(
				'methods'             => 'POST',
				'permission_callback' => $open,
				'callback'            => function ( WP_REST_Request $request ) {
					$code = drwealth_brain_verify( $request, 'exchange', 'code' );

					if ( is_wp_error( $code ) ) {
						return $code;
					}

					$key     = 'dw_brain_sso_' . hash( 'sha256', $code );
					$user_id = (int) get_transient( $key );

					delete_transient( $key ); // One use only.

					$user = $user_id ? get_userdata( $user_id ) : false;

					if ( ! $user ) {
						return new WP_Error( 'bad_code', 'That code is unknown, used or expired.', array( 'status' => 400 ) );
					}

					return rest_ensure_response(
						array_merge(
							array(
								'user_id' => $user->ID,
								'email'   => $user->user_email,
								'name'    => $user->display_name,
							),
							drwealth_brain_status( $user->ID )
						)
					);
				},
			)
		);
	}
);

/* ------------------------------------------------------------------ Login hand-off */

/** Hosts the reader may be sent back to after logging in. Filter: drwealth_brain_sso_hosts. */
function drwealth_brain_sso_hosts() {
	return (array) apply_filters( 'drwealth_brain_sso_hosts', array( 'brain.drwealth.com', 'my.drwealth.com', 'staging.drwealth-app.pages.dev' ) );
}

/**
 * Visit  https://drwealth.com/?dw_brain_sso=1&return=https://brain.drwealth.com/auth/callback
 * Not logged in: sent to My Account to log in or sign up, then back here. Logged in: sent to the return address
 * with ?code=... (one use, 2 minutes). The app swaps the code via /brain/sso-exchange.
 */
add_action(
	'template_redirect',
	function () {
		if ( empty( $_GET['dw_brain_sso'] ) || empty( $_GET['return'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		$return = esc_url_raw( wp_unslash( $_GET['return'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$parts  = wp_parse_url( $return );

		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) || 'https' !== $parts['scheme'] || ! in_array( strtolower( $parts['host'] ), array_map( 'strtolower', drwealth_brain_sso_hosts() ), true ) ) {
			wp_die( 'That return address is not allowed.', 'Not allowed', array( 'response' => 400 ) );
		}

		if ( ! is_user_logged_in() ) {
			// Logged-out readers go to My Account (it has sign-up as well as log in; wp-login.php has no sign-up).
			// redirect_to is the hand-off address. The theme reads it after login, sign-up and Google, and sends
			// people there, so they come back here already logged in and get the code. add_query_arg() does not
			// encode the values it adds, so both are encoded here.
			$here  = add_query_arg(
				array(
					'dw_brain_sso' => 1,
					'return'       => rawurlencode( $return ),
				),
				home_url( '/' )
			);
			$login = function_exists( 'wc_get_page_permalink' )
				? add_query_arg( 'redirect_to', rawurlencode( $here ), wc_get_page_permalink( 'myaccount' ) )
				: wp_login_url( $here );

			nocache_headers();
			wp_safe_redirect( apply_filters( 'drwealth_brain_sso_login_url', $login, $here ) );
			exit;
		}

		$code = strtolower( wp_generate_password( 40, false, false ) ); // Lower case, so signing it is unambiguous.

		set_transient( 'dw_brain_sso_' . hash( 'sha256', $code ), get_current_user_id(), 2 * MINUTE_IN_SECONDS );

		// The host was checked against the allow-list above, so a plain redirect is safe here.
		wp_redirect( add_query_arg( 'code', rawurlencode( $code ), $return ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	},
	1
);

/* ------------------------------------------------------------------ Admin page (secret + addresses) */

add_action(
	'admin_post_drwealth_brain_rotate',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}

		check_admin_referer( 'drwealth_brain_rotate' );
		delete_option( 'drwealth_brain_api_secret' );
		drwealth_brain_secret(); // Makes a new one.
		wp_safe_redirect( admin_url( 'tools.php?page=drwealth-substack-sync&tab=brain&rotated=1' ) );
		exit;
	}
);

function drwealth_brain_render_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$from_config = defined( 'DRWEALTH_BRAIN_API_SECRET' ) && DRWEALTH_BRAIN_API_SECRET;
	$base        = rest_url( 'drwealth/v1/brain/' );
	$deadline    = wp_date( 'j M Y', drwealth_brain_deadline() );
	?>
	<div>
		<h2>Brain app API</h2>
		<?php if ( isset( $_GET['rotated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success"><p>New secret made. Give it to the Brain app; the old one no longer works.</p></div>
		<?php endif; ?>
		<p>Lets the separate Brain app check who has Brain, start a DWI member's free year, and log people in through this site. Every call is signed with the secret below. Full instructions: <code>BRAIN-APP-API.md</code> in the project.</p>

		<h2>Secret</h2>
		<?php if ( $from_config ) : ?>
			<p>Set in <code>wp-config.php</code> (<code>DRWEALTH_BRAIN_API_SECRET</code>). Change it there.</p>
		<?php else : ?>
			<p><input type="text" readonly class="large-text code" value="<?php echo esc_attr( drwealth_brain_secret() ); ?>" onclick="this.select()" /></p>
			<p class="description">Keep it private: only the Brain app's server should have it, never the phone or browser code.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'drwealth_brain_rotate' ); ?>
				<input type="hidden" name="action" value="drwealth_brain_rotate" />
				<button class="button" onclick="return confirm('Make a new secret? The app stops working until it gets the new one.');">Make a new secret</button>
			</form>
		<?php endif; ?>

		<h2>Addresses</h2>
		<table class="widefat striped" style="max-width:900px">
			<tbody>
				<tr><th>Does this person have Brain?</th><td>GET <code><?php echo esc_html( $base ); ?>access</code></td></tr>
				<tr><th>Start the free year</th><td>POST <code><?php echo esc_html( $base ); ?>free-year</code> (until <?php echo esc_html( $deadline ); ?>)</td></tr>
				<tr><th>Swap a login code</th><td>POST <code><?php echo esc_html( $base ); ?>sso-exchange</code></td></tr>
				<tr><th>Send a reader to log in</th><td><code><?php echo esc_html( home_url( '/?dw_brain_sso=1&return=' ) ); ?>https://brain.drwealth.com/...</code></td></tr>
				<tr><th>Allowed return hosts</th><td><code><?php echo esc_html( implode( ', ', drwealth_brain_sso_hosts() ) ); ?></code></td></tr>
			</tbody>
		</table>
	</div>
	<?php
}
