<?php
/**
 * Admin tool: add Dr Wealth Insiders (DWI Members plan) in bulk.
 *
 * Tools → Member Tools → "DWI Members import" tab (tab hosted by drwealth-substack-sync). Paste emails (one per line, or a CSV column),
 * tick the box if people without an account should get one, press the button.
 * Grants the "dwi-members" plan with no end date. Safe to run again: people who
 * already have it are skipped.
 *
 * @package drwealth-utilities
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pull valid emails out of pasted text (newlines, commas, semicolons, tabs, spaces).
 *
 * @return array{0:string[],1:string[]} Valid unique lower-case emails, and rejected tokens.
 */
function drwealth_dwi_parse_emails( $text ) {
	$valid   = array();
	$invalid = array();

	foreach ( preg_split( '/[\s,;]+/', (string) $text, -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
		$token = strtolower( trim( $token, " \t\n\r\0\x0B\"'<>" ) );

		if ( 'email' === $token ) { // CSV header.
			continue;
		}

		if ( is_email( $token ) ) {
			$valid[ $token ] = $token;
		} else {
			$invalid[] = $token;
		}
	}

	return array( array_values( $valid ), $invalid );
}

/**
 * Give one person the DWI Members plan.
 *
 * @return string granted | already | no_account | created | failed
 */
function drwealth_dwi_grant( $email, $create_accounts, $dry_run ) {
	$user = get_user_by( 'email', $email );

	if ( ! $user && ! $create_accounts ) {
		return 'no_account';
	}

	if ( $user ) {
		$existing = wc_memberships_get_user_membership( $user->ID, DRWEALTH_BRAIN_DWI_SLUG );

		if ( $existing && 'active' === $existing->get_status() ) {
			return 'already';
		}
	}

	if ( $dry_run ) {
		return $user ? 'granted' : 'created';
	}

	$created = false;

	if ( ! $user ) {
		$base  = sanitize_user( current( explode( '@', $email ) ), true );
		$login = '' !== $base ? $base : 'insider';
		$i     = 1;

		while ( username_exists( $login ) ) {
			$i++;
			$login = ( '' !== $base ? $base : 'insider' ) . $i;
		}

		// Quiet create: no welcome email, no Kit call (same approach as the Substack importer).
		$block = array( 'DrWealth_Substack_Importer', 'block_marketing_requests' );

		if ( is_callable( $block ) ) {
			add_filter( 'pre_http_request', $block, 9999, 3 );
		}

		$uid = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => $email,
				'user_pass'  => wp_generate_password( 20, true ),
				'role'       => 'customer',
			)
		);

		if ( is_callable( $block ) ) {
			remove_filter( 'pre_http_request', $block, 9999 );
		}

		if ( is_wp_error( $uid ) ) {
			return 'failed';
		}

		delete_user_meta( $uid, 'drwealth_signup_at' );
		$user    = get_user_by( 'id', $uid );
		$created = true;
	}

	$plan = wc_memberships_get_membership_plan( DRWEALTH_BRAIN_DWI_SLUG );

	if ( ! $plan ) {
		return 'failed';
	}

	$membership = wc_memberships_get_user_membership( $user->ID, $plan->get_id() );

	if ( ! $membership ) {
		$membership = wc_memberships_create_user_membership(
			array(
				'user_id' => $user->ID,
				'plan_id' => $plan->get_id(),
			)
		);
	}

	if ( ! ( $membership instanceof WC_Memberships_User_Membership ) ) {
		$membership = wc_memberships_get_user_membership( $user->ID, $plan->get_id() );
	}

	if ( ! ( $membership instanceof WC_Memberships_User_Membership ) ) {
		return 'failed';
	}

	if ( 'active' !== $membership->get_status() ) {
		$membership->update_status( 'active' );
	}

	$membership->set_end_date( '' );
	$membership->add_note( 'Added to DWI Members by bulk import.' );

	return $created ? 'created' : 'granted';
}

function drwealth_dwi_import_render() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$labels = array(
		'granted'    => 'Given DWI Members',
		'created'    => 'Account made + given DWI Members',
		'already'    => 'Already a DWI member (skipped)',
		'no_account' => 'No account on the site (skipped)',
		'failed'     => 'Failed',
	);

	$results = null;
	$invalid = array();
	$dry     = false;

	if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['dwi_emails'] ) ) {
		check_admin_referer( 'drwealth_dwi_import' );

		if ( ! function_exists( 'wc_memberships_get_user_membership' ) ) {
			echo '<div class="notice notice-error"><p>WooCommerce Memberships is not active.</p></div>';
		} else {
			$dry                = isset( $_POST['dwi_preview'] );
			$create             = ! empty( $_POST['dwi_create'] );
			list( $emails, $invalid ) = drwealth_dwi_parse_emails( wp_unslash( $_POST['dwi_emails'] ) );
			$results            = array();

			foreach ( $emails as $email ) {
				$results[ $email ] = drwealth_dwi_grant( $email, $create, $dry );
			}
		}
	}
	?>
	<div>
		<h2>DWI Members import</h2>
		<p>Paste the emails of Dr Wealth Insiders. They get the <strong>DWI Members</strong> plan with no end date. Running it again is safe: people who already have it are skipped. No emails are sent from here.</p>

		<form method="post">
			<?php wp_nonce_field( 'drwealth_dwi_import' ); ?>
			<p><textarea name="dwi_emails" rows="12" class="large-text code" placeholder="one email per line (a pasted CSV column works too)"><?php echo isset( $_POST['dwi_emails'] ) ? esc_textarea( wp_unslash( $_POST['dwi_emails'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification ?></textarea></p>
			<p><label><input type="checkbox" name="dwi_create" value="1" <?php checked( ! empty( $_POST['dwi_create'] ) ); // phpcs:ignore WordPress.Security.NonceVerification ?> /> Make an account for emails that have none (no email is sent; they can log in with Google or "Lost your password?")</label></p>
			<p>
				<button class="button" name="dwi_preview" value="1">Preview only</button>
				<button class="button button-primary" onclick="return confirm('Give these people DWI Members now?');">Give DWI Members</button>
			</p>
		</form>

		<?php if ( null !== $results ) : ?>
			<h2><?php echo $dry ? 'Preview (nothing changed)' : 'Done'; ?></h2>
			<?php
			$counts = array_count_values( $results );
			echo '<p>';
			foreach ( $labels as $key => $label ) {
				if ( ! empty( $counts[ $key ] ) ) {
					echo esc_html( $label . ': ' . $counts[ $key ] ) . '<br />';
				}
			}
			if ( $invalid ) {
				echo esc_html( 'Not an email (ignored): ' . count( $invalid ) );
			}
			echo '</p>';
			?>
			<table class="widefat striped" style="max-width:800px">
				<thead><tr><th>Email</th><th>Result</th></tr></thead>
				<tbody>
				<?php foreach ( $results as $email => $res ) : ?>
					<tr><td><?php echo esc_html( $email ); ?></td><td><?php echo esc_html( $labels[ $res ] ); ?></td></tr>
				<?php endforeach; ?>
				<?php foreach ( $invalid as $bad ) : ?>
					<tr><td><?php echo esc_html( $bad ); ?></td><td>Not an email (ignored)</td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}
