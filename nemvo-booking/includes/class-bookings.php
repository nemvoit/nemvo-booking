<?php
/**
 * Bookings.
 *
 * @package NemvoBooking
 */

namespace NemvoBooking;

defined( 'ABSPATH' ) || exit;

// Bookings, employees and the log live in the plugin's own tables, which have no WordPress API.
// Queries are prepared; results that are read repeatedly in a request are cached in the class.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Bookings: creating, cancelling and rescheduling them, and the texts and links that go with them.
 */
class Bookings {

	/** URL parameter of the booker's cancel link. */
	const CANCEL_PARAM = 'nemvo_booking_cancel';

	/** URL parameter of the booker's reschedule link. */
	const RESCHEDULE_PARAM = 'nemvo_booking_reschedule';

	/** Cancel link parameter in emails sent before 1.2.2; still accepted. */
	const LEGACY_CANCEL_PARAM = 'nb_cancel';

	/** Reschedule link parameter in emails sent before 1.2.2; still accepted. */
	const LEGACY_RESCHEDULE_PARAM = 'nb_reschedule';

	/** Seconds a booking waits for another one that is being saved (see lock()). */
	const LOCK_WAIT = 15;

	/**
	 * A booking by ID.
	 *
	 * @param int $id Booking ID.
	 * @return array|null The booking, or null when it doesn't exist.
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$table = Plugin::table( 'bookings' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * A booking by the secret token from the booker's links. Short tokens never match, so an
	 * anonymized booking (empty token) can't be found.
	 *
	 * @param string $token Token.
	 * @return array|null
	 */
	public static function by_token( string $token ): ?array {
		global $wpdb;
		if ( strlen( $token ) < 20 ) {
			return null;
		}
		$table = Plugin::table( 'bookings' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', $table, $token ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Converts a database row: numbers, decoded JSON and Unix timestamps.
	 *
	 * @param array $row Database row.
	 * @return array Booking.
	 */
	private static function hydrate( array $row ): array {
		$row['id']           = (int) $row['id'];
		$row['page_id']      = (int) $row['page_id'];
		$row['organizer_id'] = (int) $row['organizer_id'];
		$row['employee_ids'] = array_values( array_filter( array_map( 'intval', explode( ',', $row['employee_ids'] ) ) ) );
		$row['guests']       = Plugin::fallback( json_decode( (string) $row['guests'], true ), array() );
		$row['answers']      = Plugin::fallback( json_decode( (string) $row['answers'], true ), array() );
		$row['start']        = Plugin::from_mysql( $row['start_utc'] );
		$row['end']          = Plugin::from_mysql( $row['end_utc'] );
		$row['sequence']     = (int) $row['sequence'];
		return $row;
	}

	/**
	 * Updates columns of a booking.
	 *
	 * @param int   $id   Booking ID.
	 * @param array $data Column => value.
	 * @return int|false Rows changed, or false when the database refused the update.
	 */
	public static function update( int $id, array $data ) {
		global $wpdb;
		return $wpdb->update( Plugin::table( 'bookings' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Takes the site's booking lock (a MySQL named lock, released when the connection ends), waiting at
	 * most LOCK_WAIT seconds. Creating and moving bookings happen under it, so two visitors can't both
	 * see a time as free and both book it.
	 *
	 * @return bool Whether this request now holds the lock.
	 */
	private static function lock(): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), self::LOCK_WAIT ) );
	}

	/**
	 * Releases the booking lock taken by lock().
	 */
	private static function unlock() {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
	}

	/**
	 * Name of the booking lock: one per site, so a multisite network's sites don't wait for each other.
	 *
	 * @return string
	 */
	private static function lock_name(): string {
		return 'nemvo_booking_' . get_current_blog_id();
	}

	/**
	 * The answer when the booking lock could not be taken: nothing was checked or changed, and the
	 * visitor is asked to try again.
	 *
	 * @param string $what     'create' or 'reschedule', for the log.
	 * @param int    $booking  Booking ID when moving one, else 0.
	 * @return \WP_Error
	 */
	private static function busy( string $what, int $booking = 0 ): \WP_Error {
		Log::warning(
			'booking.busy',
			sprintf(
				'create' === $what
					? 'A booking was refused because another booking was still being saved after %d seconds. The visitor was asked to try again.'
					: 'Moving a booking was refused because another booking was still being saved after %d seconds. The visitor was asked to try again.',
				self::LOCK_WAIT
			),
			$booking ? array( 'booking_id' => $booking ) : array()
		);
		return new \WP_Error( 'busy', __( 'Several people are booking right now. Please try again in a moment.', 'nemvo-booking' ), array( 'status' => 503 ) );
	}

	/**
	 * The answer when the site's database could not save a booking or its new time.
	 *
	 * @return \WP_Error
	 */
	private static function save_failed(): \WP_Error {
		return new \WP_Error( 'save_failed', __( 'We could not save your booking right now. Please try again in a moment.', 'nemvo-booking' ), array( 'status' => 500 ) );
	}

	/**
	 * Start and end of a Google Calendar event, for moving one.
	 *
	 * @param int    $start    Start (Unix timestamp).
	 * @param int    $end      End (Unix timestamp).
	 * @param string $timezone Time zone of the booking page.
	 * @return array
	 */
	private static function event_times( int $start, int $end, string $timezone ): array {
		return array(
			'start' => array(
				'dateTime' => Google::rfc3339( $start ),
				'timeZone' => $timezone,
			),
			'end'   => array(
				'dateTime' => Google::rfc3339( $end ),
				'timeZone' => $timezone,
			),
		);
	}

	/**
	 * Creates a booking: checks the time is still free, creates the Google Calendar event with a
	 * Meet link in the organizer's calendar, stores it and sends the emails.
	 *
	 * @param array $cfg   Booking page configuration.
	 * @param array $input start (ts), duration, timezone, answers (key => value), guests (emails), page_url, ip, consent (bool).
	 * @return array|\WP_Error The confirmed booking.
	 */
	public static function create( array $cfg, array $input ) {
		global $wpdb;

		$start    = (int) $input['start'];
		$duration = (int) $input['duration'];

		// Serialize bookings so two visitors can't grab the same host at the same time. Only confirmed
		// bookings count as busy, so the lock is what keeps the next request out until this one is done.
		if ( ! self::lock() ) {
			return self::busy( 'create' );
		}
		try {
			Availability::flush_local_cache();
			if ( ! Availability::is_available( $cfg, $duration, $start ) ) {
				return new \WP_Error( 'slot_unavailable', __( 'Sorry, that time is no longer available. Please choose another time.', 'nemvo-booking' ), array( 'status' => 409 ) );
			}

			$team      = Pages::hosts( $cfg );
			$organizer = $team[0];

			$inserted = $wpdb->insert(
				Plugin::table( 'bookings' ),
				array(
					'page_id'      => $cfg['id'],
					'status'       => 'pending',
					'start_utc'    => Plugin::to_mysql( $start ),
					'end_utc'      => Plugin::to_mysql( $start + $duration * MINUTE_IN_SECONDS ),
					'duration'     => $duration,
					'timezone'     => $input['timezone'],
					'organizer_id' => $organizer['id'],
					'employee_ids' => implode( ',', wp_list_pluck( $team, 'id' ) ),
					'name'         => $input['answers']['name'],
					'email'        => $input['answers']['email'],
					'guests'       => wp_json_encode( array_values( $input['guests'] ) ),
					'answers'      => wp_json_encode( $input['answers'] ),
					'token'        => wp_generate_password( 40, false ),
					'ip'           => $input['ip'],
					'page_url'     => $input['page_url'],
					'consent_at'   => empty( $input['consent'] ) ? null : Plugin::now_mysql(),
					'created_at'   => Plugin::now_mysql(),
				)
			);
			$booking  = $inserted ? self::get( (int) $wpdb->insert_id ) : null;
			if ( ! $booking ) {
				Log::error(
					'booking.failed',
					sprintf( 'Could not save the booking for %s (%s), so no meeting was created: %s', $input['answers']['name'], $input['answers']['email'], $wpdb->last_error ? $wpdb->last_error : 'unknown database error' ),
					array( 'employee_id' => $organizer['id'] )
				);
				return self::save_failed();
			}

			$calendar     = Employees::target_calendar( $organizer );
			$google_sends = 'google' === Settings::get( 'invite_mode' );
			$event        = Google::create_event( $organizer, $calendar, self::event_body( $booking, $cfg, $team ), $google_sends );

			if ( is_wp_error( $event ) ) {
				self::update( $booking['id'], array( 'status' => 'failed' ) );
				Log::error(
					'booking.failed',
					sprintf( 'Could not create Google Calendar event for %s (%s): %s', $booking['name'], $booking['email'], $event->get_error_message() ),
					array(
						'booking_id'  => $booking['id'],
						'employee_id' => $organizer['id'],
					)
				);
				return new \WP_Error( 'google_failed', __( 'We could not create the meeting right now. Please try again in a moment.', 'nemvo-booking' ), array( 'status' => 502 ) );
			}

			$confirmed = self::update(
				$booking['id'],
				array(
					'status'      => 'confirmed',
					'event_id'    => $event['id'] ?? '',
					'calendar_id' => $calendar,
					'ical_uid'    => $event['iCalUID'] ?? '',
					'meet_link'   => Google::meet_link( $event ),
				)
			);

			if ( false === $confirmed ) {
				// The meeting exists in Google, but the site could not record it: a booking it doesn't
				// know about would block the host without anyone being able to cancel or move it. Take
				// the meeting back out of the calendar and let the visitor try again.
				$db_error = $wpdb->last_error ? $wpdb->last_error : 'unknown database error';
				$deleted  = empty( $event['id'] ) ? new \WP_Error( 'no_event', 'Google returned no event ID.' ) : Google::delete_event( $organizer, $calendar, $event['id'], $google_sends );
				self::update( $booking['id'], array( 'status' => 'failed' ) );
				Log::error(
					'booking.failed',
					sprintf(
						'Created the Google Calendar event for %1$s (%2$s) but could not save the booking: %3$s. %4$s',
						$booking['name'],
						$booking['email'],
						$db_error,
						is_wp_error( $deleted )
							? sprintf( 'Could not delete the event again (%1$s): remove "%2$s" on %3$s from %4$s\'s calendar by hand.', $deleted->get_error_message(), $event['summary'] ?? '', wp_date( 'Y-m-d H:i', $start, Plugin::timezone( $cfg['timezone'] ) ), $organizer['name'] )
							: 'The event was deleted again.'
					),
					array(
						'booking_id'  => $booking['id'],
						'employee_id' => $organizer['id'],
					)
				);
				return self::save_failed();
			}
		} finally {
			self::unlock();
		}

		$booking = self::get( $booking['id'] );
		$tz      = Plugin::timezone( $cfg['timezone'] );
		Log::info(
			'booking.created',
			sprintf(
				'%1$s (%2$s) booked "%3$s" on %4$s with %5$s.',
				$booking['name'],
				$booking['email'],
				$cfg['title'],
				wp_date( 'Y-m-d H:i', $booking['start'], $tz ) . ' ' . $cfg['timezone'],
				implode( ', ', wp_list_pluck( $team, 'name' ) )
			),
			array(
				'booking_id'  => $booking['id'],
				'employee_id' => $organizer['id'],
			)
		);
		if ( ! $booking['meet_link'] ) {
			Log::warning( 'booking.no_meet_link', 'Google did not return a Meet link for the event. Check that Google Meet is enabled for the account.', array( 'booking_id' => $booking['id'] ) );
		}

		Mailer::booking_created( $booking, $cfg );
		do_action( 'nemvo_booking_created', $booking, $cfg );
		return $booking;
	}

	/**
	 * The Google Calendar event for a booking: title, description, time, attendees and a Meet link request.
	 *
	 * @param array   $booking Booking.
	 * @param array   $cfg     Booking page configuration.
	 * @param array[] $team    Hosts, organizer first.
	 * @return array Event resource.
	 */
	private static function event_body( array $booking, array $cfg, array $team ): array {
		$attendees = array(
			array(
				'email'       => $booking['email'],
				'displayName' => $booking['name'],
			),
		);
		foreach ( $booking['guests'] as $guest ) {
			$attendees[] = array( 'email' => $guest );
		}
		foreach ( array_slice( $team, 1 ) as $member ) {
			$attendees[] = array(
				'email'       => Employees::calendar_email( $member ),
				'displayName' => $member['name'],
			);
		}

		$vars = self::vars( $booking, $cfg, $cfg['timezone'] );

		return array(
			'summary'                 => self::render( $cfg['meeting_title'], $vars, false ),
			'description'             => self::event_description( $booking, $cfg ),
			'start'                   => array(
				'dateTime' => Google::rfc3339( $booking['start'] ),
				'timeZone' => $cfg['timezone'],
			),
			'end'                     => array(
				'dateTime' => Google::rfc3339( $booking['end'] ),
				'timeZone' => $cfg['timezone'],
			),
			'attendees'               => $attendees,
			'guestsCanSeeOtherGuests' => true,
			'reminders'               => array( 'useDefault' => true ),
			'conferenceData'          => array(
				'createRequest' => array(
					'requestId'             => 'nb-' . $booking['id'] . '-' . wp_generate_password( 8, false ),
					'conferenceSolutionKey' => array( 'type' => 'hangoutsMeet' ),
				),
			),
		);
	}

	/**
	 * Text of the calendar invitation (Settings → Calendar invitations). With Google invites this is
	 * the only message the booker receives, so it carries the answers and the change/cancel links.
	 *
	 * @param array $booking Booking.
	 * @param array $cfg     Booking page configuration.
	 * @return string Plain text.
	 */
	public static function event_description( array $booking, array $cfg ): string {
		$template = (string) Settings::get( 'event_description' );
		if ( empty( $cfg['allow_reschedule'] ) ) {
			$template = preg_replace( '/^.*\{reschedule_link\}.*\R?/m', '', $template );
		}
		$text = self::render( $template, self::vars( $booking, $cfg, $booking['timezone'] ? $booking['timezone'] : $cfg['timezone'] ), false );
		return trim( preg_replace( "/\n{3,}/", "\n\n", $text ) );
	}

	/**
	 * Cancels a booking: deletes the Google event, marks the booking cancelled and notifies everyone.
	 *
	 * @param array  $booking Booking.
	 * @param string $reason  Reason given, may be empty.
	 * @param string $by      'booker' or 'admin'.
	 * @return true|\WP_Error
	 */
	public static function cancel( array $booking, string $reason, string $by ) {
		if ( 'confirmed' !== $booking['status'] ) {
			return new \WP_Error( 'not_cancellable', __( 'This booking has already been cancelled.', 'nemvo-booking' ), array( 'status' => 409 ) );
		}
		if ( 'booker' === $by && $booking['start'] <= time() ) {
			return new \WP_Error( 'too_late', __( 'This meeting has already started and can no longer be cancelled.', 'nemvo-booking' ), array( 'status' => 409 ) );
		}

		$organizer = Employees::get( $booking['organizer_id'] );
		if ( $booking['event_id'] && $organizer && Employees::is_connected( $organizer ) ) {
			$google_sends = 'google' === Settings::get( 'invite_mode' );
			$deleted      = Google::delete_event( $organizer, $booking['calendar_id'], $booking['event_id'], $google_sends );
			if ( is_wp_error( $deleted ) ) {
				Log::warning(
					'google.delete_failed',
					sprintf( 'Could not delete the Google Calendar event: %s. Remove it manually.', $deleted->get_error_message() ),
					array( 'booking_id' => $booking['id'] )
				);
			}
		}

		self::update(
			$booking['id'],
			array(
				'status'        => 'cancelled',
				'cancel_reason' => $reason,
				'cancelled_by'  => $by,
				'cancelled_at'  => Plugin::now_mysql(),
			)
		);
		$booking = self::get( $booking['id'] );

		Log::info(
			'booking.cancelled',
			sprintf(
				'Booking for %1$s (%2$s) on %3$s was cancelled by %4$s.%5$s',
				$booking['name'],
				$booking['email'],
				wp_date( 'Y-m-d H:i', $booking['start'] ),
				'admin' === $by ? __( 'an administrator', 'nemvo-booking' ) : __( 'the booker', 'nemvo-booking' ),
				$reason ? ' Reason: ' . $reason : ''
			),
			array( 'booking_id' => $booking['id'] )
		);

		Mailer::booking_cancelled( $booking, Pages::config( $booking['page_id'] ) );
		do_action( 'nemvo_booking_cancelled', $booking );
		return true;
	}

	/**
	 * Moves a confirmed booking to a new time. The Google event (and its Meet link) is kept and updated.
	 *
	 * @param array  $booking Booking.
	 * @param int    $start   New start time (Unix timestamp).
	 * @param string $by      'booker' or 'admin'.
	 * @return array|\WP_Error The updated booking.
	 */
	public static function reschedule( array $booking, int $start, string $by = 'booker' ) {
		global $wpdb;
		$cfg = Pages::config( $booking['page_id'] );
		if ( ! self::can_reschedule( $booking, $cfg ) && 'admin' !== $by ) {
			return new \WP_Error( 'not_reschedulable', __( 'This meeting can no longer be rescheduled.', 'nemvo-booking' ), array( 'status' => 409 ) );
		}
		if ( $start === $booking['start'] ) {
			return new \WP_Error( 'same_time', __( 'Please choose a different time.', 'nemvo-booking' ), array( 'status' => 400 ) );
		}

		if ( ! self::lock() ) {
			return self::busy( 'reschedule', $booking['id'] );
		}
		try {
			Availability::flush_local_cache();
			if ( ! Availability::is_available( $cfg, (int) $booking['duration'], $start, $booking['id'] ) ) {
				return new \WP_Error( 'slot_unavailable', __( 'Sorry, that time is no longer available. Please choose another time.', 'nemvo-booking' ), array( 'status' => 409 ) );
			}

			$organizer    = Employees::get( $booking['organizer_id'] );
			$end          = $start + (int) $booking['duration'] * MINUTE_IN_SECONDS;
			$google_sends = 'google' === Settings::get( 'invite_mode' );
			$patched      = $organizer && $booking['event_id']
				? Google::patch_event( $organizer, $booking['calendar_id'], $booking['event_id'], self::event_times( $start, $end, $cfg['timezone'] ), $google_sends )
				: new \WP_Error( 'no_event', 'The booking has no Google Calendar event.' );

			if ( is_wp_error( $patched ) ) {
				Log::error( 'booking.reschedule_failed', 'Could not move the Google Calendar event: ' . $patched->get_error_message(), array( 'booking_id' => $booking['id'] ) );
				return new \WP_Error( 'google_failed', __( 'We could not move the meeting right now. Please try again in a moment.', 'nemvo-booking' ), array( 'status' => 502 ) );
			}

			$saved = self::update(
				$booking['id'],
				array(
					'start_utc' => Plugin::to_mysql( $start ),
					'end_utc'   => Plugin::to_mysql( $end ),
					'sequence'  => $booking['sequence'] + 1,
				)
			);

			if ( false === $saved ) {
				// Google has the new time but the site still has the old one: move the event back, so
				// the calendar, the emails and the booker's links keep agreeing.
				$db_error = $wpdb->last_error ? $wpdb->last_error : 'unknown database error';
				$back     = Google::patch_event( $organizer, $booking['calendar_id'], $booking['event_id'], self::event_times( $booking['start'], $booking['end'], $cfg['timezone'] ), $google_sends );
				Log::error(
					'booking.reschedule_failed',
					sprintf(
						'Moved the Google Calendar event but could not save the new time: %1$s. %2$s',
						$db_error,
						is_wp_error( $back )
							? sprintf( 'Could not move the event back either (%1$s): it is now at %2$s in the calendar but at %3$s here. Move it back by hand.', $back->get_error_message(), wp_date( 'Y-m-d H:i', $start, Plugin::timezone( $cfg['timezone'] ) ), wp_date( 'Y-m-d H:i', $booking['start'], Plugin::timezone( $cfg['timezone'] ) ) )
							: 'The event was moved back to its old time.'
					),
					array( 'booking_id' => $booking['id'] )
				);
				return self::save_failed();
			}
		} finally {
			self::unlock();
		}

		$old                  = $booking['start'];
		$booking              = self::get( $booking['id'] );
		$booking['old_start'] = $old;
		$tz                   = Plugin::timezone( $cfg['timezone'] );
		Log::info(
			'booking.rescheduled',
			sprintf(
				'Booking for %1$s (%2$s) was moved from %3$s to %4$s by %5$s.',
				$booking['name'],
				$booking['email'],
				wp_date( 'Y-m-d H:i', $old, $tz ),
				wp_date( 'Y-m-d H:i', $booking['start'], $tz ) . ' ' . $cfg['timezone'],
				'admin' === $by ? 'an administrator' : 'the booker'
			),
			array( 'booking_id' => $booking['id'] )
		);

		Mailer::booking_rescheduled( $booking, $cfg );
		do_action( 'nemvo_booking_rescheduled', $booking, $old );
		return $booking;
	}

	/**
	 * Whether the booker may still pick a new time: rescheduling is on for the page and the meeting
	 * is confirmed and hasn't started.
	 *
	 * @param array $booking Booking.
	 * @param array $cfg     Booking page configuration.
	 * @return bool
	 */
	public static function can_reschedule( array $booking, array $cfg ): bool {
		return 'confirmed' === $booking['status'] && $booking['start'] > time() && ! empty( $cfg['allow_reschedule'] ) && '' !== $booking['email'];
	}

	/**
	 * Removes personal data but keeps the booking's time, page and hosts (for statistics).
	 * Also removes the booking's history log entries, which contain names and emails.
	 *
	 * @param array $booking Booking.
	 */
	public static function anonymize( array $booking ) {
		global $wpdb;
		self::update(
			$booking['id'],
			array(
				'name'          => __( '(deleted)', 'nemvo-booking' ),
				'email'         => '',
				'guests'        => '[]',
				'answers'       => '{}',
				'ip'            => '',
				'page_url'      => '',
				'cancel_reason' => null,
				'token'         => '',
			)
		);
		$wpdb->delete( Plugin::table( 'log' ), array( 'booking_id' => $booking['id'] ) );
	}

	/**
	 * The booker's personal cancel link: the page they booked on, with their token.
	 *
	 * @param array $booking Booking.
	 * @return string URL.
	 */
	public static function cancel_url( array $booking ): string {
		$base = $booking['page_url'] ? $booking['page_url'] : home_url( '/' );
		return add_query_arg( self::CANCEL_PARAM, $booking['token'], $base );
	}

	/**
	 * The booker's personal link to pick a new time.
	 *
	 * @param array $booking Booking.
	 * @return string URL.
	 */
	public static function reschedule_url( array $booking ): string {
		$base = $booking['page_url'] ? $booking['page_url'] : home_url( '/' );
		return add_query_arg( self::RESCHEDULE_PARAM, $booking['token'], $base );
	}

	/**
	 * Form answers as [label, value] pairs, using the page's current field labels.
	 *
	 * @param array $booking Booking.
	 * @param array $cfg     Booking page configuration.
	 * @return array[]
	 */
	public static function answer_rows( array $booking, array $cfg ): array {
		$labels = array_column( $cfg['fields'], 'label', 'key' );
		$types  = array_column( $cfg['fields'], 'type', 'key' );
		$rows   = array();
		foreach ( $booking['answers'] as $key => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			if ( 'checkbox' === ( $types[ $key ] ?? '' ) ) {
				$value = $value ? __( 'Yes', 'nemvo-booking' ) : __( 'No', 'nemvo-booking' );
			}
			$rows[] = array( $labels[ $key ] ?? $key, (string) $value );
		}
		return $rows;
	}

	/**
	 * Placeholder values (plain text) for templates.
	 *
	 * @param array  $booking        Booking.
	 * @param array  $cfg            Booking page configuration.
	 * @param string $timezone       Time zone for dates and times.
	 * @param string $recipient_name Name for {recipient_name}; the booker's name when empty.
	 * @return string[] Placeholder name (without braces) => value.
	 */
	public static function vars( array $booking, array $cfg, string $timezone, string $recipient_name = '' ): array {
		$tz    = Plugin::timezone( $timezone );
		$hosts = Employees::many( $booking['employee_ids'] );

		$answers = array();
		foreach ( self::answer_rows( $booking, $cfg ) as $row ) {
			$answers[] = $row[0] . ': ' . $row[1];
		}

		$vars = array();
		foreach ( $booking['answers'] as $key => $value ) {
			$vars[ $key ] = (string) $value;
		}

		return array_merge(
			$vars,
			array(
				'name'            => $booking['name'],
				'email'           => $booking['email'],
				'recipient_name'  => $recipient_name ? $recipient_name : $booking['name'],
				'page_title'      => $cfg['title'],
				'date'            => wp_date( Plugin::date_format(), $booking['start'], $tz ),
				'time'            => wp_date( Plugin::time_format(), $booking['start'], $tz ),
				'end_time'        => wp_date( Plugin::time_format(), $booking['end'], $tz ),
				'timezone'        => str_replace( '_', ' ', $tz->getName() ),
				'duration'        => (string) $booking['duration'],
				'host'            => implode( ', ', wp_list_pluck( $hosts, 'name' ) ),
				'meet_link'       => $booking['meet_link'],
				'cancel_link'     => self::cancel_url( $booking ),
				'reschedule_link' => self::reschedule_url( $booking ),
				'old_date'        => isset( $booking['old_start'] ) ? wp_date( Plugin::date_format(), $booking['old_start'], $tz ) : '',
				'old_time'        => isset( $booking['old_start'] ) ? wp_date( Plugin::time_format(), $booking['old_start'], $tz ) : '',
				'booking_url'     => $booking['page_url'] ? $booking['page_url'] : home_url( '/' ),
				'guests'          => $booking['guests'] ? implode( ', ', $booking['guests'] ) : '–',
				'answers'         => implode( "\n", $answers ),
				'cancel_reason'   => $booking['cancel_reason'] ? $booking['cancel_reason'] : '–',
				'site_name'       => get_bloginfo( 'name' ),
			)
		);
	}

	/**
	 * Replaces {placeholders}. In HTML mode values are escaped, URLs linked and newlines kept.
	 *
	 * @param string   $template Template text.
	 * @param string[] $vars     Values from vars().
	 * @param bool     $html     True for HTML, false for plain text.
	 * @return string
	 */
	public static function render( string $template, array $vars, bool $html = true ): string {
		$replace = array();
		foreach ( $vars as $key => $value ) {
			$replace[ '{' . $key . '}' ] = $html ? nl2br( esc_html( $value ) ) : $value;
		}
		$out = strtr( $template, $replace );
		$out = preg_replace( '/\{[a-z0-9_]+\}/', '', $out );
		if ( $html ) {
			$out = make_clickable( wpautop( $out ) );
		}
		return $out;
	}

	/**
	 * Booking summary for the frontend, formatted in the booker's timezone.
	 *
	 * @param array $booking Booking.
	 * @param array $cfg     Booking page configuration.
	 * @return array
	 */
	public static function summary( array $booking, array $cfg ): array {
		$tz = Plugin::timezone( $booking['timezone'] ? $booking['timezone'] : $cfg['timezone'] );
		return array(
			'title'         => $cfg['title'],
			'status'        => $booking['status'],
			'date'          => wp_date( Plugin::date_format(), $booking['start'], $tz ),
			'time'          => wp_date( Plugin::time_format(), $booking['start'], $tz ) . ' – ' . wp_date( Plugin::time_format(), $booking['end'], $tz ),
			'timezone'      => str_replace( '_', ' ', $tz->getName() ),
			'duration'      => $booking['duration'],
			'hosts'         => wp_list_pluck( Employees::many( $booking['employee_ids'] ), 'name' ),
			'meetLink'      => $booking['meet_link'],
			'start'         => $booking['start'],
			'canCancel'     => 'confirmed' === $booking['status'] && $booking['start'] > time(),
			'canReschedule' => self::can_reschedule( $booking, $cfg ),
		);
	}

	/**
	 * Bookings for the Bookings screen.
	 *
	 * @param array $args view (upcoming, past, cancelled or all), page_id, search, per_page and page.
	 * @return array{0: array, 1: int} Rows and total.
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$table = Plugin::table( 'bookings' );
		$where = array( '1=1' );
		$vals  = array();
		$order = 'start_utc ASC';
		$now   = Plugin::now_mysql();

		switch ( $args['view'] ?? 'upcoming' ) {
			case 'upcoming':
				$where[] = "status = 'confirmed' AND end_utc >= %s";
				$vals[]  = $now;
				break;
			case 'past':
				$where[] = "status = 'confirmed' AND end_utc < %s";
				$vals[]  = $now;
				$order   = 'start_utc DESC';
				break;
			case 'cancelled':
				$where[] = "status IN ('cancelled','failed')";
				$order   = 'start_utc DESC';
				break;
			default:
				$order = 'start_utc DESC';
		}
		if ( ! empty( $args['page_id'] ) ) {
			$where[] = 'page_id = %d';
			$vals[]  = (int) $args['page_id'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[] = '(name LIKE %s OR email LIKE %s OR answers LIKE %s)';
			array_push( $vals, $like, $like, $like );
		}

		$where_sql = implode( ' AND ', $where );
		$per_page  = (int) ( $args['per_page'] ?? 25 );
		$offset    = max( 0, ( (int) ( $args['paged'] ?? 1 ) - 1 ) * $per_page );

		// $where_sql and $order are built above from fixed strings; every value is a placeholder.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", array_merge( array( $table ), $vals ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where_sql} ORDER BY {$order} LIMIT %d OFFSET %d", array_merge( array( $table ), $vals, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array( array_map( array( __CLASS__, 'hydrate' ), $rows ? $rows : array() ), $total );
	}
}
