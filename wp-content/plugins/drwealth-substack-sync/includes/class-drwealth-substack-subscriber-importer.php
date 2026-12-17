<?php
/**
 * Imports subscribers from a Substack "email_list" export CSV into
 * WordPress users, and assigns them into a WooCommerce Membership plan
 * based on their Substack subscription status.
 *
 * Runs independently from the post importer (separate admin form/action),
 * even though both read from the same uploaded export zip.
 *
 * Both Substack publications (Finbite Insights, Growth Dragons) feed into
 * one combined WordPress site, so there's no publication picker here: the
 * publication is auto-detected per file (see detect_publication_from_filename())
 * purely so it can be recorded for historical/admin reference. When the same
 * person is found under more than one publication, they're given whichever
 * membership plan ranks highest overall (see determine_effective_membership()).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DrWealth_Substack_Subscriber_Importer {

	/**
	 * The WooCommerce Membership plans currently in use. The top tier (now "Brain",
	 * plan slug insiders-membership, to become brain-membership) is not assigned by
	 * the import: nothing in the export tells a Brain buyer apart from a regular
	 * premium subscriber. The Premium Lifetime plan is retired, so lifetime
	 * subscribers get the Premium plan with no end date (see ensure_membership()).
	 * Similarly, "comp" and
	 * "other" plan values, and the yearly/monthly distinction, aren't
	 * differentiated yet (undecided whether the client wants that split) —
	 * they're all just treated as regular active subscribers.
	 */
	const MEMBERSHIP_PLAN_PREMIUM_LIFETIME_SLUG = 'premium-lifetime-membership';
	const MEMBERSHIP_PLAN_PREMIUM_SLUG          = 'premium-membership';
	const MEMBERSHIP_PLAN_FREE_SLUG             = 'free-membership';

	// Per-publication meta (suffixed with "_<publication_key>").
	const META_PLAN       = '_drwealth_substack_plan';
	const META_ACTIVE     = '_drwealth_substack_active_subscription';
	const META_EXPIRY     = '_drwealth_substack_expiry';
	const META_CREATED_AT = '_drwealth_substack_created_at';
	const META_MEMBERSHIP = '_drwealth_substack_membership_plan';

	// Not suffixed: a running list of which publications this user came from.
	const META_PUBLICATIONS = '_drwealth_substack_publications';

	/**
	 * Import subscribers from a Substack export zip. There's no publication
	 * picker here (unlike the post importer) — both Substacks feed into the
	 * same combined WordPress site, so the publication is only used as a
	 * historical label. It's auto-detected from the CSV filename itself
	 * (Substack names it "email_list.<publication>.csv"); each zip is
	 * assumed to contain exactly one such file, since that's how Substack's
	 * own per-publication export works.
	 *
	 * The same person will often get imported twice over time — once from
	 * each publication's export — which is exactly what
	 * determine_effective_membership() is for: it looks across every
	 * publication a user is known from and keeps whichever tier is highest,
	 * regardless of which import (or which run) it came from.
	 *
	 * @param string $zip_path Absolute path to the uploaded zip file.
	 * @param int    $limit    Max number of subscribers to import (most recently created first).
	 * @return array {
	 *     @type int   $created Number of new WP users created.
	 *     @type int   $updated Number of existing WP users overwritten.
	 *     @type array $skipped Emails skipped (e.g. blank/invalid).
	 *     @type array $errors  Human-readable error strings.
	 * }
	 */
	public static function import_zip( $zip_path, $only_paid = true ) {

		$result = array(
			'created'  => 0,
			'updated'  => 0,
			'skipped'  => array(),
			'errors'   => array(),
			'not_paid' => 0,
			'staged'   => true,
		);

		if ( ! self::memberships_available() ) {
			$result['errors'][] = 'WooCommerce Memberships functions were not found — users will be created/updated, but no membership plan will be assigned.';
		}

		$extract_to = DrWealth_Substack_Zip_Helper::extract( $zip_path );

		if ( is_wp_error( $extract_to ) ) {
			$result['errors'][] = 'Could not extract zip: ' . $extract_to->get_error_message();
			return $result;
		}

		$csv_path = DrWealth_Substack_Zip_Helper::find_file_by_prefix( $extract_to, 'email_list', '.csv' );

		if ( ! $csv_path ) {
			$result['errors'][] = 'No email_list*.csv found inside the uploaded export.';
			DrWealth_Substack_Zip_Helper::cleanup( $extract_to );
			return $result;
		}

		$publication_key = self::detect_publication_from_filename( $csv_path );
		$rows            = DrWealth_Substack_Zip_Helper::parse_csv( $csv_path );

		// Take rows in the order they appear in the CSV — top to bottom —
		// rather than re-sorting by created_at. The export's own row order
		// isn't guaranteed to be chronological, and re-sorting also made the
		// importer fragile to date-format changes (e.g. a file re-saved in
		// Excel). "Limit" means the first N rows of the file, full stop.
		// Free (inactive) Substack readers are not imported: keep only active paid rows BEFORE the limit
		// is applied, so "first N" means the first N paid subscribers.
		if ( $only_paid ) {
			$paid = array();

			foreach ( $rows as $row ) {
				if ( isset( $row['active_subscription'] ) && 'true' === strtolower( trim( $row['active_subscription'] ) ) ) {
					$paid[] = $row;
				} else {
					$result['not_paid']++;
				}
			}

			// Also leave out paid rows that have already expired.
			$kept = array();

			foreach ( $paid as $row ) {
				$ts = ! empty( $row['expiry'] ) ? strtotime( $row['expiry'] ) : false;

				if ( $ts && $ts < time() - (int) apply_filters( 'drwealth_substack_recent_expiry_days', 0 ) * DAY_IN_SECONDS ) {
					$result['not_paid']++;
				} else {
					$kept[] = $row;
				}
			}

			$rows = $kept;
		}

		self::maybe_install();

		foreach ( $rows as $row ) {
			$outcome = self::stage_row( $row, $publication_key );

			if ( is_wp_error( $outcome ) ) {
				$result['errors'][] = ( isset( $row['email'] ) ? $row['email'] : '?' ) . ': ' . $outcome->get_error_message();
				continue;
			}

			if ( 'created' === $outcome ) {
				$result['created']++;
			} elseif ( 'updated' === $outcome ) {
				$result['updated']++;
			} else {
				$result['skipped'][] = isset( $row['email'] ) ? $row['email'] : '';
			}
		}

		DrWealth_Substack_Zip_Helper::cleanup( $extract_to );

		return $result;
	}

	/**
	 * Derive the publication key from a "email_list.<publication>.csv"
	 * filename. Falls back to "unknown" for anything that doesn't match —
	 * import still proceeds, it's just labeled generically.
	 */
	protected static function detect_publication_from_filename( $csv_path ) {
		$filename = basename( $csv_path );

		if ( preg_match( '/^email_list\.([a-z0-9_-]+)\.csv$/i', $filename, $matches ) ) {
			return strtolower( $matches[1] );
		}

		return 'unknown';
	}

	const TABLE = 'drwealth_substack_subscribers';

	public static function table() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Create the staging table when it is missing. Cheap: one option check. */
	public static function maybe_install() {
		if ( get_option( 'drwealth_substack_subs_table' ) === '2' ) {
			return;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta(
			'CREATE TABLE ' . self::table() . ' (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				email varchar(190) NOT NULL,
				publication varchar(60) NOT NULL,
				plan varchar(40) NOT NULL DEFAULT \'\',
				is_active tinyint(1) NOT NULL DEFAULT 0,
				expiry varchar(40) NOT NULL DEFAULT \'\',
				sub_created_at varchar(40) NOT NULL DEFAULT \'\',
				imported_at datetime NOT NULL,
				end_override datetime DEFAULT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				processed_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY email_pub (email,publication),
				KEY user_id (user_id)
			) ' . $wpdb->get_charset_collate() . ';'
		);

		update_option( 'drwealth_substack_subs_table', '2', false );
	}

	/**
	 * Save one CSV row in the staging table. No WordPress account and no membership
	 * is created here: that happens later, per ticked person (see process_emails()).
	 *
	 * @return string|WP_Error 'created' (new in the list), 'updated', 'skipped'.
	 */
	protected static function stage_row( array $row, $publication_key ) {
		global $wpdb;

		$email = isset( $row['email'] ) ? strtolower( sanitize_email( trim( $row['email'] ) ) ) : '';

		if ( ! $email || ! is_email( $email ) ) {
			return 'skipped';
		}

		$is_active = isset( $row['active_subscription'] ) && 'true' === strtolower( trim( $row['active_subscription'] ) );
		$data      = array(
			'plan'           => isset( $row['plan'] ) ? (string) $row['plan'] : '',
			'is_active'      => $is_active ? 1 : 0,
			'expiry'         => isset( $row['expiry'] ) ? (string) $row['expiry'] : '',
			'sub_created_at' => isset( $row['created_at'] ) ? (string) $row['created_at'] : '',
		);

		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE email = %s AND publication = %s', $email, $publication_key ) ); // phpcs:ignore

		if ( $id ) {
			$wpdb->update( self::table(), $data, array( 'id' => $id ) );

			return 'updated';
		}

		$ok = $wpdb->insert(
			self::table(),
			array_merge(
				$data,
				array(
					'email'       => $email,
					'publication' => $publication_key,
					'imported_at' => current_time( 'mysql' ),
				)
			)
		);

		return $ok ? 'created' : new WP_Error( 'db', 'Could not save the row.' );
	}

	/** Tier of one staged row, same rule as before. */
	protected static function tier_of_row( $row ) {
		// "lifetime" in the export is not trusted (every such row carries an expiry date): treated like any paid plan.
		return ! empty( $row->is_active ) ? self::MEMBERSHIP_PLAN_PREMIUM_SLUG : self::MEMBERSHIP_PLAN_FREE_SLUG;
	}

	/**
	 * What a staged person would get if processed now (nothing is changed).
	 *
	 * @param object[] $rows Staged rows of one email.
	 */
	public static function preview_rows( $rows, $now = null ) {
		$override = self::override_of( $rows );

		if ( $override ) {
			return self::override_plan( $override, $now );
		}

		$entries = array();

		foreach ( $rows as $r ) {
			$entries[] = array(
				'tier' => self::tier_of_row( $r ),
				'ts'   => $r->expiry ? strtotime( $r->expiry ) : false,
			);
		}

		return self::plan_from_entries( $entries, $now );
	}

	/** A fixed end date (site time) set on a staged row, used for test people. */
	protected static function override_of( $rows ) {
		foreach ( $rows as $r ) {
			if ( ! empty( $r->end_override ) ) {
				return $r->end_override;
			}
		}

		return '';
	}

	/** Stored in end_override to mean "Premium with no end date" (special people). */
	const LIFETIME_MARK = '9999-12-31 23:59:59';

	/**
	 * Give the ticked, not-yet-processed people Premium with no end date. They are processed
	 * as usual afterwards (account + membership + email); nothing is created here.
	 *
	 * @param string[] $emails Emails.
	 * @return int Number of people marked.
	 */
	public static function set_lifetime( $emails ) {
		global $wpdb;

		self::maybe_install();

		$emails = array_values( array_unique( array_filter( array_map( 'strtolower', array_map( 'sanitize_email', (array) $emails ) ) ) ) );
		$done   = 0;

		foreach ( $emails as $email ) {
			$changed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET end_override = %s WHERE email = %s AND processed_at IS NULL', self::LIFETIME_MARK, $email ) ); // phpcs:ignore

			if ( $changed ) {
				++$done;
			}
		}

		return $done;
	}

	protected static function override_plan( $end, $now = null ) {
		$now = $now ? (int) $now : time();

		if ( self::LIFETIME_MARK === $end ) {
			return array(
				'slug'           => self::MEMBERSHIP_PLAN_PREMIUM_SLUG,
				'end'            => '',
				'expiry'         => '',
				'remaining_days' => 0,
				'computed_at'    => gmdate( 'Y-m-d H:i:s', $now ),
			);
		}

		return array(
			'slug'           => self::MEMBERSHIP_PLAN_PREMIUM_SLUG,
			'end'            => $end,
			'expiry'         => substr( $end, 0, 10 ),
			'remaining_days' => 0,
			'computed_at'    => gmdate( 'Y-m-d H:i:s', $now ),
		);
	}

	/** Add (or replace) a test person who expires at an exact time. $end is site-local 'Y-m-d H:i:s'. */
	public static function stage_test( $email, $end ) {
		global $wpdb;

		self::maybe_install();

		$email = strtolower( sanitize_email( $email ) );

		if ( ! is_email( $email ) || ! strtotime( $end ) ) {
			return new WP_Error( 'bad', 'Need a valid email and date.' );
		}

		$wpdb->delete( self::table(), array( 'email' => $email ) );
		$gmt = get_gmt_from_date( $end, 'Y-m-d\\TH:i:s\\Z' );

		$wpdb->insert(
			self::table(),
			array(
				'email'          => $email,
				'publication'    => 'test',
				'plan'           => 'test',
				'is_active'      => 1,
				'expiry'         => $gmt,
				'sub_created_at' => '',
				'imported_at'    => current_time( 'mysql' ),
				'end_override'   => $end,
			)
		);

		return true;
	}

	/** All staged rows of the given emails, grouped by email. */
	public static function staged_rows_for( $emails ) {
		global $wpdb;

		$emails = array_values( array_filter( array_map( 'strtolower', (array) $emails ) ) );

		if ( ! $emails ) {
			return array();
		}

		$in   = implode( ',', array_fill( 0, count( $emails ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE email IN ($in) ORDER BY publication", $emails ) ); // phpcs:ignore
		$out  = array();

		foreach ( $rows as $r ) {
			$out[ $r->email ][] = $r;
		}

		return $out;
	}

	/** Take people off the list (staged rows only; WordPress users are never touched). Processed people stay. */
	public static function remove_emails( $emails ) {
		global $wpdb;

		$result = array(
			'sent'    => 0,
			'skipped' => 0,
			'errors'  => array(),
		);

		foreach ( array_unique( array_map( 'strtolower', (array) $emails ) ) as $email ) {
			$gone = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE email = %s AND processed_at IS NULL', $email ) ); // phpcs:ignore

			if ( $gone ) {
				$result['sent']++;
			} else {
				$result['skipped']++;
			}
		}

		return $result;
	}

	/** Send the email again to already processed people. Membership and end date are not touched. */
	public static function resend_emails( $emails ) {
		global $wpdb;

		$result = array(
			'sent'    => 0,
			'skipped' => 0,
			'errors'  => array(),
		);

		foreach ( array_unique( array_map( 'strtolower', (array) $emails ) ) as $email ) {
			$user_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(user_id) FROM ' . self::table() . ' WHERE email = %s AND processed_at IS NOT NULL', $email ) ); // phpcs:ignore

			if ( ! $user_id ) {
				$result['skipped']++;
				continue;
			}

			$sent = DrWealth_Substack_Mailer::send_to_user( $user_id );

			if ( is_wp_error( $sent ) ) {
				$result['errors'][] = $email . ': ' . $sent->get_error_message();
				continue;
			}

			$result['sent']++;
		}

		return $result;
	}

	/**
	 * Process the ticked people: for each email create the account (or reuse it), save the
	 * Substack data, then give the membership and send the email in one step.
	 * Anyone already processed is skipped.
	 *
	 * @param string[] $emails
	 * @return array{sent:int,skipped:int,errors:string[]}
	 */
	public static function process_emails( $emails ) {
		global $wpdb;

		$result = array(
			'sent'    => 0,
			'skipped' => 0,
			'errors'  => array(),
		);

		$groups = self::staged_rows_for( array_unique( (array) $emails ) );

		foreach ( (array) $emails as $email ) {
			$email = strtolower( $email );

			if ( empty( $groups[ $email ] ) ) {
				$result['skipped']++;
				continue;
			}

			$rows = $groups[ $email ];

			if ( ! empty( $rows[0]->processed_at ) ) {
				$result['skipped']++;
				unset( $groups[ $email ] );
				continue;
			}

			unset( $groups[ $email ] ); // A repeated email in the same request is only done once.

			// Nobody with no paid time left is processed: no account, no membership, and the Free email is never sent.
			if ( apply_filters( 'drwealth_substack_skip_free', true ) ) {
				$override = self::override_of( $rows );
				$preview  = $override ? self::override_plan( $override ) : self::preview_rows( $rows );

				if ( self::MEMBERSHIP_PLAN_FREE_SLUG === $preview['slug'] ) {
					$result['errors'][] = $email . ': no paid time left, skipped (nothing created, no email sent).';
					continue;
				}
			}

			$user = get_user_by( 'email', $email );

			if ( $user ) {
				$user_id = $user->ID;
			} else {
				$user_id = self::create_user( $email );

				if ( is_wp_error( $user_id ) ) {
					$result['errors'][] = $email . ': ' . $user_id->get_error_message();
					continue;
				}
			}

			foreach ( $rows as $r ) {
				$pub = $r->publication;

				update_user_meta( $user_id, self::META_ACTIVE . '_' . $pub, $r->is_active ? 'true' : 'false' );
				update_user_meta( $user_id, self::META_PLAN . '_' . $pub, $r->plan );
				update_user_meta( $user_id, self::META_EXPIRY . '_' . $pub, $r->expiry );
				update_user_meta( $user_id, self::META_CREATED_AT . '_' . $pub, $r->sub_created_at );
				update_user_meta( $user_id, self::META_MEMBERSHIP . '_' . $pub, self::tier_of_row( $r ) );
				self::track_publication( $user_id, $pub );
			}

			$override = self::override_of( $rows );

			if ( $override && ! self::get_activation( $user_id ) ) {
				update_user_meta( $user_id, self::META_ACTIVATION, self::override_plan( $override ) );
			}

			$sent = DrWealth_Substack_Mailer::send_to_user( $user_id );

			if ( is_wp_error( $sent ) ) {
				$result['errors'][] = $email . ': ' . $sent->get_error_message();
				continue;
			}

			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET user_id = %d, processed_at = %s WHERE email = %s', $user_id, current_time( 'mysql' ), $email ) ); // phpcs:ignore
			$result['sent']++;
		}

		return $result;
	}

	// Stored result of activate_membership(): array( slug, end, expiry, computed_at ).
	const META_ACTIVATION = '_drwealth_substack_activation';

	/**
	 * Work out the membership a user gets on activation, from the data of every
	 * publication they were imported from. Pure calculation: changes nothing.
	 *
	 * - Otherwise the remaining time on each active paid plan (expiry minus now) is
	 *   added together, counted from $now, as is (no bonus days; filter drwealth_substack_buffer_days), ending at the end of that day.
	 *   A plan that already expired is skipped (filter drwealth_substack_recent_expiry_days sets a grace window). Plans already past their expiry add nothing.
	 * - An active plan with no usable expiry date: Premium with no end date.
	 * - Nothing paid left: Free.
	 *
	 * @param int      $user_id User ID.
	 * @param int|null $now     Unix time to count from (defaults to now).
	 * @return array{slug:string,end:string,expiry:string,remaining_days:int,computed_at:string}
	 */
	public static function plan_activation( $user_id, $now = null ) {
		$entries = array();

		foreach ( self::get_tracked_publications( $user_id ) as $publication_key ) {
			$entries[] = array(
				'tier' => get_user_meta( $user_id, self::META_MEMBERSHIP . '_' . $publication_key, true ),
				'ts'   => self::expiry_timestamp( $user_id, $publication_key ),
			);
		}

		return self::plan_from_entries( $entries, $now );
	}

	/** The calculation behind plan_activation(), from a list of array( tier, ts ). */
	protected static function plan_from_entries( $entries, $now = null ) {
		$now       = $now ? (int) $now : time();
		$lifetime  = false;
		$open      = false;
		$grace     = false;
		$remaining = 0;
		$recent    = (int) apply_filters( 'drwealth_substack_recent_expiry_days', 0 );

		foreach ( $entries as $e ) {
			$slug = $e['tier'];
			$ts   = $e['ts'];

			if ( self::MEMBERSHIP_PLAN_PREMIUM_LIFETIME_SLUG === $slug ) {
				$slug = self::MEMBERSHIP_PLAN_PREMIUM_SLUG; // No lifetime plans: use the expiry dates.
			}

			if ( self::MEMBERSHIP_PLAN_PREMIUM_LIFETIME_SLUG === $slug ) {
				$lifetime = true;
			} elseif ( self::MEMBERSHIP_PLAN_PREMIUM_SLUG === $slug ) {
				if ( ! $ts ) {
					$open = true;
				} elseif ( $ts > $now ) {
					$remaining += $ts - $now;
				} elseif ( ( $now - $ts ) <= $recent * DAY_IN_SECONDS ) {
					$grace = true; // Expired recently: still gets the 14 day buffer.
				}
			}
		}

		$out = array(
			'slug'           => self::MEMBERSHIP_PLAN_FREE_SLUG,
			'end'            => '',
			'expiry'         => '',
			'remaining_days' => 0,
			'computed_at'    => gmdate( 'Y-m-d H:i:s', $now ),
		);

		if ( $lifetime ) {
			$out['slug'] = self::MEMBERSHIP_PLAN_PREMIUM_LIFETIME_SLUG;
		} elseif ( $remaining > 0 || $grace ) {
			// No bonus days by default: Substack's own expiry already includes about 2 weeks of grace after the paid month. Filter to add days.
			$buffer_days = (int) apply_filters( 'drwealth_substack_buffer_days', 0 );
			$end         = ( new DateTime( '@' . ( $now + $remaining + $buffer_days * DAY_IN_SECONDS ) ) )->setTimezone( wp_timezone() );
			$end->setTime( 23, 59, 59 );

			$out['slug']           = self::MEMBERSHIP_PLAN_PREMIUM_SLUG;
			$out['end']            = $end->format( 'Y-m-d H:i:s' );
			$out['expiry']         = $end->format( 'Y-m-d' );
			$out['remaining_days'] = (int) round( $remaining / DAY_IN_SECONDS );
		} elseif ( $open ) {
			$out['slug'] = self::MEMBERSHIP_PLAN_PREMIUM_SLUG;
		}

		return $out;
	}

	/**
	 * Give the user their membership (creating it with the combined end date).
	 * The plan is worked out once and stored, so a retry after a failed email
	 * reuses the same end date instead of moving it.
	 *
	 * @return array Same shape as plan_activation().
	 */
	public static function activate_membership( $user_id ) {
		$stored = get_user_meta( $user_id, self::META_ACTIVATION, true );

		if ( ! is_array( $stored ) || empty( $stored['slug'] ) ) {
			$stored = self::plan_activation( $user_id );
			update_user_meta( $user_id, self::META_ACTIVATION, $stored );
		}

		self::ensure_membership( $user_id, $stored['slug'], $stored['end'] );

		return $stored;
	}

	/** The stored activation, or false if the user hasn't been activated yet. */
	public static function get_activation( $user_id ) {
		$stored = get_user_meta( $user_id, self::META_ACTIVATION, true );

		return ( is_array( $stored ) && ! empty( $stored['slug'] ) ) ? $stored : false;
	}

	/**
	 * The highest WooCommerce Membership tier this user qualifies for,
	 * across every publication they've been imported from.
	 */
	public static function determine_effective_membership( $user_id ) {
		$info = self::get_effective_membership_info( $user_id );

		return $info['slug'];
	}

	/**
	 * Same as determine_effective_membership(), but also returns which
	 * publication's data is behind that tier, plus that publication's raw
	 * `plan` and `expiry` — used by the welcome email to say something
	 * meaningful about "your plan and expiry date".
	 *
	 * Tier always wins first (free < premium < premium-lifetime). Within the
	 * same tier — e.g. one publication says "premium-membership" from a
	 * monthly plan and another says "premium-membership" from a yearly plan
	 * — the one with the furthest-out expiry wins, so a longer plan is never
	 * shadowed by a shorter one just because it happened to be tracked
	 * first.
	 *
	 * @return array{slug: string, publication: string, plan_raw: string, expiry: string}
	 */
	public static function get_effective_membership_info( $user_id ) {
		$rank = array(
			self::MEMBERSHIP_PLAN_FREE_SLUG             => 0,
			self::MEMBERSHIP_PLAN_PREMIUM_SLUG          => 1,
			self::MEMBERSHIP_PLAN_PREMIUM_LIFETIME_SLUG => 2,
		);

		$best = array(
			'slug'        => self::MEMBERSHIP_PLAN_FREE_SLUG,
			'publication' => '',
		);
		$best_rank      = -1;
		$best_expiry_ts = false;

		foreach ( self::get_tracked_publications( $user_id ) as $publication_key ) {
			$slug = get_user_meta( $user_id, self::META_MEMBERSHIP . '_' . $publication_key, true );

			if ( ! isset( $rank[ $slug ] ) ) {
				continue;
			}

			$candidate_rank      = $rank[ $slug ];
			$candidate_expiry_ts = self::expiry_timestamp( $user_id, $publication_key );

			$wins = false;

			if ( $candidate_rank > $best_rank ) {
				$wins = true;
			} elseif ( $candidate_rank === $best_rank ) {
				// Tie within the same tier: prefer whichever has a real
				// expiry date further in the future. If the current best
				// has no usable expiry at all, any candidate with one wins.
				if ( $candidate_expiry_ts && ( ! $best_expiry_ts || $candidate_expiry_ts > $best_expiry_ts ) ) {
					$wins = true;
				}
			}

			if ( $wins ) {
				$best_rank      = $candidate_rank;
				$best_expiry_ts = $candidate_expiry_ts;
				$best           = array(
					'slug'        => $slug,
					'publication' => $publication_key,
				);
			}
		}

		$best['plan_raw'] = $best['publication'] ? get_user_meta( $user_id, self::META_PLAN . '_' . $best['publication'], true ) : '';
		$best['expiry']   = $best['publication'] ? get_user_meta( $user_id, self::META_EXPIRY . '_' . $best['publication'], true ) : '';

		return $best;
	}

	/**
	 * Human-readable label for a membership plan slug, for use in the UI
	 * and in the welcome email.
	 */
	public static function get_plan_label( $slug ) {
		$labels = array(
			self::MEMBERSHIP_PLAN_PREMIUM_LIFETIME_SLUG => 'Premium Membership (lifetime access)',
			self::MEMBERSHIP_PLAN_PREMIUM_SLUG          => 'Premium Membership',
			self::MEMBERSHIP_PLAN_FREE_SLUG             => 'Free Membership',
		);

		return isset( $labels[ $slug ] ) ? $labels[ $slug ] : $slug;
	}

	/**
	 * Parsed expiry timestamp for a user's given publication, or false if
	 * missing/unparseable.
	 */
	protected static function expiry_timestamp( $user_id, $publication_key ) {
		$raw = get_user_meta( $user_id, self::META_EXPIRY . '_' . $publication_key, true );

		return $raw ? strtotime( $raw ) : false;
	}

	/**
	 * Which Substack publication(s) this user is known from.
	 *
	 * @return string[]
	 */
	public static function get_tracked_publications( $user_id ) {
		$existing = get_user_meta( $user_id, self::META_PUBLICATIONS, true );

		return $existing ? array_filter( explode( ',', $existing ) ) : array();
	}

	/**
	 * Create a new WordPress user for a subscriber. Uses wp_insert_user()
	 * directly (not wc_create_new_customer()), so no "new account"/welcome
	 * emails are triggered for a bulk import.
	 *
	 * @return int|WP_Error User ID, or WP_Error on failure.
	 */
	protected static function create_user( $email ) {
		$local_part = current( explode( '@', $email ) );
		$base_login = sanitize_user( $local_part, true );

		if ( '' === $base_login ) {
			$base_login = 'subscriber';
		}

		$login = $base_login;
		$i     = 1;

		while ( username_exists( $login ) ) {
			$i++;
			$login = $base_login . $i;
		}

		// Creating a user fires user_register, and the site's code snippet tags every new user
		// in Kit on that hook. Block Kit/Mailchimp calls while the user is created.
		$block = array( 'DrWealth_Substack_Importer', 'block_marketing_requests' );

		add_filter( 'pre_http_request', $block, 9999, 3 );

		$user_id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => $email,
				'user_pass'  => wp_generate_password( 20, true ),
				'role'       => 'customer',
			)
		);

		remove_filter( 'pre_http_request', $block, 9999 );

		// Imported readers are not "just signed up": no automatic first-article unlock when they log in later.
		if ( ! is_wp_error( $user_id ) ) {
			delete_user_meta( $user_id, 'drwealth_signup_at' );
		}

		return $user_id;
	}

	/**
	 * Record which Substack publication(s) this user is known from.
	 */
	protected static function track_publication( $user_id, $publication_key ) {
		$list = self::get_tracked_publications( $user_id );

		if ( ! in_array( $publication_key, $list, true ) ) {
			$list[] = $publication_key;
		}

		update_user_meta( $user_id, self::META_PUBLICATIONS, implode( ',', $list ) );
	}

	/**
	 * Make sure the user holds an active membership in the given plan
	 * (by slug), creating one if they don't already have it. Existing
	 * memberships in other plans are left untouched.
	 *
	 * These memberships are granted directly (not through a subscription
	 * product purchase), so nothing else on the site will ever expire them.
	 * $end_date fills that gap by setting the membership's own expiration to
	 * match Substack's, and is kept in sync on every re-import (so a renewal
	 * on Substack pushes the WooCommerce expiry out too). Pass '' for plans
	 * that shouldn't expire (lifetime) or when there's no usable expiry data.
	 *
	 * @param int    $user_id   WordPress user ID.
	 * @param string $plan_slug Membership plan slug.
	 * @param string $end_date  Site-local MySQL datetime, or '' to leave/clear it.
	 */
	protected static function ensure_membership( $user_id, $plan_slug, $end_date = '' ) {
		if ( ! self::memberships_available() ) {
			return;
		}

		// The separate Premium Lifetime plan has been retired: lifetime subscribers now
		// hold the normal Premium plan with no end date.
		$is_lifetime = ( self::MEMBERSHIP_PLAN_PREMIUM_LIFETIME_SLUG === $plan_slug );
		$plan        = wc_memberships_get_membership_plan( $is_lifetime ? self::MEMBERSHIP_PLAN_PREMIUM_SLUG : $plan_slug );

		if ( ! $plan && $is_lifetime ) {
			$plan = wc_memberships_get_membership_plan( $plan_slug ); // Old site that still has the lifetime plan.
		}

		if ( ! $plan ) {
			return;
		}

		$membership = wc_memberships_get_user_membership( $user_id, $plan->get_id() );

		if ( ! $membership ) {
			$membership = wc_memberships_create_user_membership(
				array(
					'user_id' => $user_id,
					'plan_id' => $plan->get_id(),
				)
			);
		} elseif ( 'active' !== $membership->get_status() ) {
			$membership->update_status( 'active' );
		}

		// wc_memberships_create_user_membership() is documented to return the
		// new WC_Memberships_User_Membership, but fall back to a fresh lookup
		// in case a given version returns something else (e.g. a post ID).
		if ( ! ( $membership instanceof WC_Memberships_User_Membership ) ) {
			$membership = wc_memberships_get_user_membership( $user_id, $plan->get_id() );
		}

		if ( ! ( $membership instanceof WC_Memberships_User_Membership ) ) {
			return;
		}

		if ( $is_lifetime || '' === (string) $end_date ) {
			$membership->set_end_date( '' ); // Lifetime / no end date: never expires.
		} elseif ( $end_date ) {
			// Memberships stores end dates in UTC; our end date is site time (Singapore), so convert it.
			$membership->set_end_date( get_gmt_from_date( $end_date ) );
		}
	}

	/**
	 * Convert a Substack ISO-8601 datetime (UTC) into a site-local MySQL
	 * datetime, for setting a WooCommerce membership's end date. Returns ''
	 * if the source value is missing or unparseable.
	 */
	protected static function to_local_mysql( $iso_date ) {
		$timestamp = $iso_date ? strtotime( $iso_date ) : false;

		return $timestamp ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $timestamp ) ) : '';
	}

	protected static function memberships_available() {
		return function_exists( 'wc_memberships_get_membership_plan' )
			&& function_exists( 'wc_memberships_get_user_membership' )
			&& function_exists( 'wc_memberships_create_user_membership' );
	}
}
