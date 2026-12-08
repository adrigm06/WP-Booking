<?php
/**
 * Mailer.
 *
 * @package WP_Booking
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders and sends the plugin emails.
 *
 * Every message goes through wp_mail(), so any SMTP plugin keeps working and the site is not
 * locked into a transport. Templates are plain PHP files that receive the booking data and call
 * wrap() for the shared shell: one layout, six messages, no template engine to install.
 */
final class WPB_Mailer {

	/**
	 * Templates that render() may include.
	 *
	 * An allowlist and not a path: a template name can only ever select one of these files, so
	 * no caller can turn it into a directory traversal.
	 *
	 * @return string[]
	 */
	public static function templates() {
		return array(
			'customer-created',
			'admin-created',
			'customer-confirmed',
			'customer-cancelled',
			'customer-rescheduled',
			'customer-reminder',
		);
	}

	/**
	 * Translated heading for a notification type.
	 *
	 * The same string heads the email body and names the subject in the queue processor, so the
	 * two can never drift apart.
	 *
	 * @param string $type Notification type.
	 * @return string Empty string for an unknown type.
	 */
	public static function title( $type ) {
		$titles = array(
			'customer-created'     => __( 'Booking received', 'wp-booking' ),
			'admin-created'        => __( 'New booking', 'wp-booking' ),
			'customer-confirmed'   => __( 'Booking confirmed', 'wp-booking' ),
			'customer-cancelled'   => __( 'Booking cancelled', 'wp-booking' ),
			'customer-rescheduled' => __( 'Booking rescheduled', 'wp-booking' ),
			'customer-reminder'    => __( 'Appointment reminder', 'wp-booking' ),
		);

		$type = sanitize_key( $type );

		return isset( $titles[ $type ] ) ? $titles[ $type ] : '';
	}

	/**
	 * Send one HTML email.
	 *
	 * @param string               $to      Recipient address.
	 * @param string               $subject Subject line.
	 * @param string               $body    HTML body.
	 * @param array<int,string>    $headers Extra headers.
	 * @return bool True when WordPress handed the message to the transport.
	 */
	public function send( $to, $subject, $body, $headers = array() ) {
		$to = sanitize_email( $to );

		if ( ! is_email( $to ) ) {
			return false;
		}

		$headers = array_merge( array( 'Content-Type: text/html; charset=UTF-8' ), (array) $headers );

		/**
		 * Filter the headers of a plugin email.
		 *
		 * The plugin sends HTML by default; a site can add Reply-To, Bcc or an SMTP-specific
		 * header here without forking a template.
		 *
		 * @param array<int,string> $headers Email headers.
		 * @param string            $to      Recipient address.
		 * @param string            $subject Subject line.
		 */
		$headers = apply_filters( 'wpb_mail_headers', $headers, $to, $subject );

		return (bool) wp_mail( $to, wp_strip_all_tags( (string) $subject ), (string) $body, $headers );
	}

	/**
	 * Render one email template into a string.
	 *
	 * @param string              $template Template name, one of templates().
	 * @param array<string,mixed> $data     Variables exposed to the template.
	 * @return string Empty string when the template does not exist.
	 */
	public function render( $template, array $data ) {
		$template = (string) $template;

		if ( ! in_array( $template, self::templates(), true ) ) {
			return '';
		}

		$file = WPB_PATH . 'includes/views/emails/' . $template . '.php';

		if ( ! is_readable( $file ) ) {
			return '';
		}

		if ( ! isset( $data['title'] ) ) {
			$data['title'] = self::title( $template );
		}

		/*
		 * The resolved service and resource names travel next to the booking so the caller keeps
		 * one data shape per message. Folding them into the booking here lets wrap() print the
		 * summary from a single argument instead of every template repeating the merge.
		 */
		if ( isset( $data['booking'] ) && is_array( $data['booking'] ) ) {
			foreach ( array( 'service_name', 'resource_name' ) as $key ) {
				if ( isset( $data[ $key ] ) && ! isset( $data['booking'][ $key ] ) ) {
					$data['booking'][ $key ] = $data[ $key ];
				}
			}
		}

		ob_start();

		try {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- the data is the template contract.
			extract( $data, EXTR_SKIP );
			include $file;
		} finally {
			/*
			 * Close the buffer even when a template throws: the exception is caught upstream to
			 * protect the booking request, and it must not leave the caller inside an open buffer.
			 */
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Wrap message lines in the shared HTML shell.
	 *
	 * The shell is inline-styled and table-less so it survives every webmail client without an
	 * external stylesheet. A template calls this with its own title and a fragment of HTML that
	 * it has already escaped; the booking summary is appended from the booking row.
	 *
	 * @param string              $title     Heading shown at the top of the email.
	 * @param string              $lines_html Escaped HTML built by the template.
	 * @param array<string,mixed> $booking   Booking row, optionally with service and resource names.
	 * @return string
	 */
	public function wrap( $title, $lines_html, $booking = array() ) {
		$business = (string) WPB_Settings::get( 'business_name' );

		if ( '' === $business ) {
			$business = get_bloginfo( 'name' );
		}

		$html  = '<div style="max-width:600px;margin:0 auto;padding:24px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.6;color:#1d2327;">';
		$html .= '<p style="margin:0 0 20px;font-size:12px;font-weight:600;letter-spacing:0.08em;text-transform:uppercase;color:#646970;">' . esc_html( $business ) . '</p>';
		$html .= '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;color:#1d2327;">' . esc_html( $title ) . '</h1>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes its own lines before calling wrap().
		$html .= '<div style="margin:0 0 24px;">' . $lines_html . '</div>';
		$html .= $this->summary( (array) $booking );
		$html .= '</div>';

		return $html;
	}

	/**
	 * Human readable date and time in the site timezone.
	 *
	 * Used by the templates and by the notification builder, so the same instant is spelled the
	 * same way everywhere.
	 *
	 * @param string $utc UTC database value.
	 * @return string
	 */
	public function local_label( $utc ) {
		$timestamp = strtotime( (string) $utc . ' UTC' );

		if ( ! $timestamp ) {
			return '';
		}

		return wp_date( 'l, F j, Y \a\t H:i', $timestamp );
	}

	/**
	 * Booking summary block.
	 *
	 * @param array<string,mixed> $booking Booking row.
	 * @return string
	 */
	private function summary( array $booking ) {
		$rows = array();

		if ( ! empty( $booking['service_name'] ) ) {
			$rows[ __( 'Service', 'wp-booking' ) ] = $booking['service_name'];
		}

		if ( ! empty( $booking['resource_name'] ) ) {
			$rows[ __( 'Resource', 'wp-booking' ) ] = $booking['resource_name'];
		}

		if ( ! empty( $booking['start_at'] ) ) {
			$rows[ __( 'Date and time', 'wp-booking' ) ] = $this->when_label( $booking );
		}

		if ( ! empty( $booking['status'] ) ) {
			$labels = WPB_Booking_Service::status_labels();
			$rows[ __( 'Status', 'wp-booking' ) ] = isset( $labels[ $booking['status'] ] ) ? $labels[ $booking['status'] ] : $booking['status'];
		}

		if ( ! empty( $booking['id'] ) ) {
			$rows[ __( 'Reference', 'wp-booking' ) ] = '#' . (int) $booking['id'];
		}

		if ( ! $rows ) {
			return '';
		}

		$html  = '<div style="margin:0 0 24px;padding:16px;border:1px solid #dcdcde;border-radius:4px;">';
		$html .= '<p style="margin:0 0 8px;font-size:12px;font-weight:600;letter-spacing:0.06em;text-transform:uppercase;color:#646970;">' . esc_html__( 'Booking details', 'wp-booking' ) . '</p>';

		foreach ( $rows as $label => $value ) {
			$html .= '<p style="margin:4px 0;"><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value ) . '</p>';
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * Start and end of an appointment, with the site timezone.
	 *
	 * @param array<string,mixed> $booking Booking row.
	 * @return string
	 */
	private function when_label( array $booking ) {
		$when = $this->local_label( $booking['start_at'] );

		if ( empty( $booking['end_at'] ) ) {
			return $when;
		}

		$end = wp_date( 'H:i', (int) strtotime( $booking['end_at'] . ' UTC' ) );

		return sprintf( '%1$s - %2$s (%3$s)', $when, $end, wp_timezone_string() );
	}
}
