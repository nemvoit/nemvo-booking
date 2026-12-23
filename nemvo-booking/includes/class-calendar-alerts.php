<?php
/**
 * Emails about conflict calendars that can't be read.
 *
 * @package NemvoBooking
 */

namespace NemvoBooking;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps track of hosts' conflict calendars that Google's free/busy can't read, and emails every
 * administrator of the site about them: once when a calendar can't be read, again at most once a
 * day while that lasts, and once more when it can be read again.
 *
 * While one of a host's calendars can't be read, the host has no free times (see
 * Google::busy_times()), so nobody can book over a meeting in it.
 */
class Calendar_Alerts {

	/**
	 * Option with the calendars that can't be read, keyed by a hash of host, account and calendar.
	 */
	const OPTION = 'nemvo_booking_calendar_alerts';

	/**
	 * Least time between two emails about the same calendar.
	 */
	const REMIND_AFTER = DAY_IN_SECONDS;

	/**
	 * Records the result of one free/busy lookup and sends the emails that are due.
	 *
	 * @param array    $connection Employee, or one of an employee's extra accounts.
	 * @param string[] $asked      Calendar IDs Google was asked about.
	 * @param string[] $failed     Calendar ID => Google's reason, for the calendars that couldn't be read.
	 * @param string[] $readable   Calendar IDs that were read.
	 */
	public static function check( array $connection, array $asked, array $failed, array $readable ) {
		$account     = Accounts::is_account( $connection ) ? $connection : null;
		$employee    = $account ? Employees::get( (int) $account['employee_id'] ) : $connection;
		$account_id  = $account ? (int) $account['id'] : 0;
		$employee_id = $employee ? (int) $employee['id'] : 0;
		if ( ! $employee_id ) {
			return;
		}

		$asked    = array_map( 'strval', $asked );
		$readable = array_map( 'strval', $readable );
		$alerts   = self::all();
		$changed  = false;
		$now      = time();

		foreach ( $failed as $calendar => $reason ) {
			$calendar = (string) $calendar;
			$reason   = (string) $reason;
			$key      = self::key( $employee_id, $account_id, $calendar );
			$entry    = $alerts[ $key ] ?? null;
			if ( ! $entry ) {
				$entry   = array(
					'employee' => $employee_id,
					'account'  => $account_id,
					'calendar' => $calendar,
					'reason'   => $reason,
					'since'    => $now,
					'sent'     => 0,
				);
				$changed = true;
				Log::warning(
					'google.calendar_unreadable',
					sprintf( 'Cannot read calendar %1$s of %2$s: %3$s Bookings with this host are paused until it can be read.', $calendar, $employee['name'], self::plain_reason( $reason ) ),
					array( 'employee_id' => $employee_id )
				);
			} elseif ( $entry['reason'] !== $reason ) {
				$entry['reason'] = $reason;
				$changed         = true;
			}
			$alerts[ $key ] = $entry;
			if ( $now - (int) $entry['sent'] >= self::REMIND_AFTER ) {
				// Saved as sent before sending, so a slow mail server can't make a second request send it too.
				$entry['sent']  = $now;
				$alerts[ $key ] = $entry;
				self::save( $alerts );
				$changed = false;
				self::send_unreadable( $employee, $account, $connection, $entry );
			}
		}

		foreach ( $alerts as $key => $entry ) {
			$calendar = (string) $entry['calendar'];
			if ( (int) $entry['employee'] !== $employee_id || (int) $entry['account'] !== $account_id || isset( $failed[ $calendar ] ) ) {
				continue;
			}
			if ( in_array( $calendar, $readable, true ) ) {
				unset( $alerts[ $key ] );
				self::save( $alerts );
				$changed = false;
				Log::info(
					'google.calendar_readable',
					sprintf( 'Calendar %1$s of %2$s can be read again.', $calendar, $employee['name'] ),
					array( 'employee_id' => $employee_id )
				);
				if ( $entry['sent'] ) {
					self::send_readable( $employee, $account, $connection, $entry );
				}
			} elseif ( ! in_array( $calendar, $asked, true ) ) {
				// Unticked under "Check for conflicts". A calendar left out of Google's answer is kept.
				unset( $alerts[ $key ] );
				$changed = true;
				Log::info(
					'google.calendar_unchecked',
					sprintf( 'Calendar %1$s of %2$s is no longer checked for conflicts.', $calendar, $employee['name'] ),
					array( 'employee_id' => $employee_id )
				);
			}
		}

		if ( $changed ) {
			self::save( $alerts );
		}
	}

	/**
	 * A host's calendars that can't be read (main and extra accounts).
	 *
	 * @param int $employee_id Employee ID.
	 * @return array[] The host's entries.
	 */
	public static function for_employee( int $employee_id ): array {
		$out = array();
		foreach ( self::current() as $key => $entry ) {
			if ( (int) $entry['employee'] === $employee_id ) {
				$out[ $key ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * The employee or account an entry belongs to, if it still exists and is connected.
	 *
	 * @param array $entry Alert entry.
	 * @return array|null
	 */
	public static function connection_of( array $entry ): ?array {
		$employee = Employees::get( (int) ( $entry['employee'] ?? 0 ) );
		if ( ! $employee || ! Employees::is_connected( $employee ) ) {
			return null;
		}
		if ( empty( $entry['account'] ) ) {
			return $employee;
		}
		$account = Accounts::get( (int) $entry['account'] );
		if ( ! $account || (int) $account['employee_id'] !== (int) $employee['id'] || '' === (string) $account['refresh_token'] ) {
			return null;
		}
		return $account;
	}

	/**
	 * Calendars that can't be read right now, for hosts and accounts that still exist.
	 *
	 * @return array[] Entries with employee, account, calendar, reason, since and sent.
	 */
	public static function current(): array {
		$out = array();
		foreach ( self::all() as $key => $entry ) {
			if ( self::connection_of( $entry ) ) {
				$out[ $key ] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Forgets calendars of hosts or accounts that were removed or disconnected (daily).
	 */
	public static function prune() {
		$alerts = self::all();
		$kept   = self::current();
		if ( count( $kept ) !== count( $alerts ) ) {
			self::save( $kept );
		}
	}

	/**
	 * A calendar's name for messages: its name in Google and its ID.
	 *
	 * @param array  $connection Employee or account the calendar belongs to.
	 * @param string $calendar   Calendar ID.
	 * @return string
	 */
	public static function calendar_label( array $connection, string $calendar ): string {
		if ( 'primary' === $calendar ) {
			return __( 'primary calendar', 'nemvo-booking' );
		}
		foreach ( (array) ( $connection['calendars'] ?? array() ) as $cal ) {
			if ( ( $cal['id'] ?? '' ) === $calendar && '' !== (string) ( $cal['summary'] ?? '' ) && $cal['summary'] !== $calendar ) {
				return sprintf( '%1$s (%2$s)', $cal['summary'], $calendar );
			}
		}
		return $calendar;
	}

	/**
	 * Google's reason for a calendar it couldn't read, in plain words.
	 *
	 * @param string $reason Reason from the free/busy answer, e.g. notFound.
	 * @return string
	 */
	public static function plain_reason( string $reason ): string {
		switch ( $reason ) {
			case 'notFound':
				$text = __( 'Google can\'t find this calendar for this Google account. It may have been deleted, or it is no longer shared with the account.', 'nemvo-booking' );
				break;
			case 'internalError':
			case 'backendError':
				$text = __( 'Google had a problem on its side while reading this calendar. This usually passes by itself.', 'nemvo-booking' );
				break;
			default:
				$text = __( 'Google could not read this calendar.', 'nemvo-booking' );
		}
		if ( '' !== $reason ) {
			/* translators: 1: explanation, 2: Google's short error code, e.g. notFound */
			$text = sprintf( __( '%1$s (Google\'s code: %2$s)', 'nemvo-booking' ), $text, $reason );
		}
		return $text;
	}

	/**
	 * Emails the administrators that a calendar can't be read.
	 *
	 * @param array      $employee   Employee (host).
	 * @param array|null $account    The extra account the calendar is in, or null for the main one.
	 * @param array      $connection Employee or account the calendar belongs to.
	 * @param array      $entry      Alert entry.
	 */
	private static function send_unreadable( array $employee, ?array $account, array $connection, array $entry ) {
		$host     = (string) $employee['name'];
		$calendar = self::calendar_label( $connection, $entry['calendar'] );
		$pages    = Employees::page_titles( $employee );
		$subject  = sprintf(
			/* translators: 1: site name, 2: host name */
			__( '[%1$s] Nemvo Booking can\'t read a calendar of %2$s', 'nemvo-booking' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$host
		);

		$html = '<p>' . sprintf(
			/* translators: 1: calendar name, 2: host name */
			esc_html__( 'Nemvo Booking can\'t read the calendar %1$s of %2$s.', 'nemvo-booking' ),
			'<strong>' . esc_html( $calendar ) . '</strong>',
			'<strong>' . esc_html( $host ) . '</strong>'
		);
		if ( $account ) {
			/* translators: %s: Google account email */
			$html .= ' ' . esc_html( sprintf( __( 'It is in the Google account %s, which is only checked for conflicts.', 'nemvo-booking' ), $account['google_email'] ) );
		}
		$html .= '</p>';
		$html .= '<p>' . esc_html__( 'What went wrong:', 'nemvo-booking' ) . ' ' . esc_html( self::plain_reason( (string) $entry['reason'] ) ) . '</p>';

		/* translators: %s: host name */
		$html .= '<p>' . esc_html( sprintf( __( 'To prevent double bookings, booking pages offer no times with %s until this calendar can be read again or is unticked.', 'nemvo-booking' ), $host ) );
		if ( $pages ) {
			$html .= ' ' . esc_html__( 'Booking pages paused:', 'nemvo-booking' ) . ' <strong>' . esc_html( implode( ', ', $pages ) ) . '</strong>';
		}
		$html .= '</p>';

		$html .= '<p><strong>' . esc_html__( 'How to fix it', 'nemvo-booking' ) . '</strong><br>';
		/* translators: %s: host name */
		$html .= esc_html( sprintf( __( 'Open Nemvo Booking › Employees and edit %s. Under "Check for conflicts", untick this calendar, or make sure the Google account can read it again (for example, share it with the account again) and click "Refresh calendar list".', 'nemvo-booking' ), $host ) ) . '<br>';
		$url   = admin_url( 'admin.php?page=nemvo-booking-employees&edit=' . (int) $employee['id'] );
		$html .= '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p>';
		$html .= '<p style="color:#6b7280;font-size:13px">' . esc_html__( 'While the calendar can\'t be read, it is sent again at most once a day. You get one more email when the calendar can be read again.', 'nemvo-booking' ) . '</p>';

		self::deliver( $subject, $html );
	}

	/**
	 * Emails the administrators that a calendar reported earlier can be read again.
	 *
	 * @param array      $employee   Employee (host).
	 * @param array|null $account    The extra account the calendar is in, or null for the main one.
	 * @param array      $connection Employee or account the calendar belongs to.
	 * @param array      $entry      Alert entry.
	 */
	private static function send_readable( array $employee, ?array $account, array $connection, array $entry ) {
		$host     = (string) $employee['name'];
		$calendar = self::calendar_label( $connection, $entry['calendar'] );
		$subject  = sprintf(
			/* translators: 1: site name, 2: host name */
			__( '[%1$s] Nemvo Booking can read a calendar of %2$s again', 'nemvo-booking' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$host
		);
		$html = '<p>' . sprintf(
			/* translators: 1: calendar name, 2: host name */
			esc_html__( 'Nemvo Booking can read the calendar %1$s of %2$s again. Bookings with this host are open again.', 'nemvo-booking' ),
			'<strong>' . esc_html( $calendar ) . '</strong>',
			'<strong>' . esc_html( $host ) . '</strong>'
		);
		if ( $account ) {
			/* translators: %s: Google account email */
			$html .= ' ' . esc_html( sprintf( __( 'It is in the Google account %s.', 'nemvo-booking' ), $account['google_email'] ) );
		}
		$html .= '</p>';
		$html .= '<p style="color:#6b7280;font-size:13px">' . esc_html__( 'Nothing needs to be done.', 'nemvo-booking' ) . '</p>';

		self::deliver( $subject, $html );
	}

	/**
	 * Sends one email to every administrator of the site.
	 *
	 * @param string $subject Subject.
	 * @param string $html    Body.
	 */
	private static function deliver( string $subject, string $html ) {
		foreach ( self::recipients() as $to ) {
			Mailer::deliver( $to, $subject, $html );
		}
	}

	/**
	 * Email addresses of the site's administrators (on multisite: this site's), or the site's
	 * admin email when there are none.
	 *
	 * @return string[]
	 */
	public static function recipients(): array {
		$users  = get_users(
			array(
				'role'   => 'administrator',
				'fields' => array( 'user_email' ),
			)
		);
		$emails = array_filter( array_map( 'strval', wp_list_pluck( $users, 'user_email' ) ), 'is_email' );
		if ( ! $emails ) {
			$emails = array_filter( array( (string) get_option( 'admin_email' ) ), 'is_email' );
		}
		return self::filtered( array_values( array_unique( array_map( 'strtolower', $emails ) ) ), 'calendar' );
	}

	/**
	 * Lets another plugin decide who gets an alert.
	 *
	 * @param string[] $emails Addresses.
	 * @param string   $type   calendar or connection.
	 * @return string[]
	 */
	public static function filtered( array $emails, string $type ): array {
		/**
		 * Filters who gets Nemvo Booking's alerts (since 1.2.9). An empty array sends none.
		 *
		 * @param string[] $emails Email addresses.
		 * @param string   $type   calendar: a host's calendar can't be read, or can be again.
		 *                         connection: a host's Google connection stopped working (the host's own
		 *                         copy is not in the list, that is the setting under Connection alerts).
		 */
		$emails = apply_filters( 'nemvo_booking_alert_recipients', $emails, $type );
		return array_values( array_unique( array_filter( is_array( $emails ) ? $emails : array(), 'is_email' ) ) );
	}

	/**
	 * Every stored entry.
	 *
	 * @return array[]
	 */
	private static function all(): array {
		$alerts = get_option( self::OPTION, array() );
		return is_array( $alerts ) ? $alerts : array();
	}

	/**
	 * Stores the entries (not autoloaded: only read when Google is asked).
	 *
	 * @param array[] $alerts Entries.
	 */
	private static function save( array $alerts ) {
		if ( $alerts ) {
			update_option( self::OPTION, $alerts, false );
		} else {
			delete_option( self::OPTION );
		}
	}

	/**
	 * Key of a calendar of a host's main or extra account.
	 *
	 * @param int    $employee_id Employee ID.
	 * @param int    $account_id  Account ID, 0 for the main account.
	 * @param string $calendar    Calendar ID.
	 * @return string
	 */
	private static function key( int $employee_id, int $account_id, string $calendar ): string {
		return md5( $employee_id . '|' . $account_id . '|' . $calendar );
	}
}
