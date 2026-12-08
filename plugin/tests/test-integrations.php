<?php
/**
 * Integration rules: Stripe signatures, the portal token lookup and the iCal text escaping.
 *
 * @package WP_Booking
 */

/**
 * Stripe, portal and iCal rules.
 */
trait WPB_Integrations_Tests {

	/**
	 * Rule: a signature computed with hash_hmac over "timestamp.payload" is accepted.
	 *
	 * @return void
	 */
	public function test_stripe_verify_signature_accepts_a_valid_hmac(): void {
		$secret    = 'whsec_phpunit_' . bin2hex( random_bytes( 8 ) );
		$timestamp = (string) time();
		$payload   = '{"id":"evt_phpunit","type":"checkout.session.completed"}';
		$signature = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );

		$this->assertTrue(
			WPB_Stripe::verify_signature( $payload, 't=' . $timestamp . ',v1=' . $signature, $secret )
		);
	}

	/**
	 * Rule: a tampered payload invalidates the signature.
	 *
	 * @return void
	 */
	public function test_stripe_verify_signature_rejects_a_tampered_payload(): void {
		$secret    = 'whsec_phpunit_' . bin2hex( random_bytes( 8 ) );
		$timestamp = (string) time();
		$payload   = '{"id":"evt_phpunit"}';
		$signature = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
		$header    = 't=' . $timestamp . ',v1=' . $signature;

		$this->assertFalse( WPB_Stripe::verify_signature( $payload . 'x', $header, $secret ) );
	}

	/**
	 * Rule: a timestamp 400 seconds old is outside the 300 second tolerance.
	 *
	 * @return void
	 */
	public function test_stripe_verify_signature_rejects_a_400_second_old_timestamp(): void {
		$secret    = 'whsec_phpunit_' . bin2hex( random_bytes( 8 ) );
		$timestamp = (string) ( time() - 400 );
		$payload   = '{"id":"evt_phpunit"}';
		$signature = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
		$header    = 't=' . $timestamp . ',v1=' . $signature;

		$this->assertFalse( WPB_Stripe::verify_signature( $payload, $header, $secret ) );
		$this->assertTrue( WPB_Stripe::verify_signature( $payload, $header, $secret, 500 ), 'The signature itself is valid; only its age must reject it.' );
	}

	/**
	 * Rule: the portal finds a booking by its token and returns null for a random 40-char token.
	 *
	 * @return void
	 */
	public function test_portal_finds_a_booking_by_its_token(): void {
		$id = $this->create_booking();

		$this->assertIsInt( $id );

		$repo = new WPB_Booking_Repository();
		$row  = $repo->find( $id );

		$this->assertNotNull( $row );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{40}$/', (string) $row['token'] );

		$found = $repo->find_by_token( (string) $row['token'] );

		$this->assertNotNull( $found );
		$this->assertSame( (int) $id, (int) $found['id'] );

		$this->assertNull( $repo->find_by_token( bin2hex( random_bytes( 20 ) ) ) );
	}

	/**
	 * Rule: the iCal escape helper escapes commas, semicolons, backslashes and newlines.
	 *
	 * @return void
	 */
	public function test_ical_escape_helper_escapes_reserved_characters(): void {
		$method = new ReflectionMethod( WPB_iCal::class, 'escape_text' );
		$method->setAccessible( true );

		$escaped = $method->invoke( null, "Doe, Jane; room \\ 5\r\nline 2" );

		$this->assertSame( 'Doe\, Jane\; room \\\\ 5\nline 2', $escaped );
	}
}
