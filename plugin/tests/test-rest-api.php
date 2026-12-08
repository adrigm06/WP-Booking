<?php
/**
 * REST API rules: public reads, manager-only reads and graceful handling of unknown ids.
 *
 * @package WP_Booking
 */

/**
 * REST route rules.
 */
trait WPB_Rest_Api_Tests {

	/**
	 * Rule: GET /wp-booking/v1/services is public and returns the items key.
	 *
	 * @return void
	 */
	public function test_get_services_returns_200_and_the_items_key(): void {
		$this->create_service( array( 'name' => $this->marker . ' REST service' ) );

		$response = $this->dispatch_rest( 'GET', '/wp-booking/v1/services' );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'items', $data );
		$this->assertIsArray( $data['items'] );
		$this->assertContains( $this->marker . ' REST service', array_column( $data['items'], 'name' ) );
	}

	/**
	 * Rule: GET /wp-booking/v1/bookings is not public and answers 401 anonymously.
	 *
	 * @return void
	 */
	public function test_get_bookings_as_an_anonymous_request_returns_401(): void {
		$this->assertSame( 0, get_current_user_id() );

		$response = $this->dispatch_rest( 'GET', '/wp-booking/v1/bookings' );

		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * Rule: availability with an unknown service returns 200 with zero slots, never a 500.
	 *
	 * @return void
	 */
	public function test_get_availability_with_an_unknown_service_returns_zero_slots(): void {
		$resource = $this->create_resource();
		$date     = substr( $this->next_weekday_local( 3 ), 0, 10 );

		$response = $this->dispatch_rest(
			'GET',
			'/wp-booking/v1/availability',
			array(
				'service_id'  => 99999999,
				'resource_id' => $resource,
				'date'        => $date,
			)
		);

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();

		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'slots', $data );
		$this->assertSame( array(), $data['slots'] );
	}

	/**
	 * Rule: GET /wp-booking/v1/calendar is manager-only and answers 401 anonymously.
	 *
	 * @return void
	 */
	public function test_get_calendar_as_an_anonymous_request_returns_401(): void {
		$this->assertSame( 0, get_current_user_id() );

		$response = $this->dispatch_rest( 'GET', '/wp-booking/v1/calendar' );

		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * Dispatch one request through a fresh WP_REST_Server and restore the previous one.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $route  Route.
	 * @param array<string,mixed> $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function dispatch_rest( string $method, string $route, array $params = array() ): WP_REST_Response {
		$previous = $GLOBALS['wp_rest_server'] ?? null;

		$GLOBALS['wp_rest_server'] = null;

		$server  = rest_get_server();
		$request = new WP_REST_Request( $method, $route );

		if ( array() !== $params ) {
			$request->set_query_params( $params );
		}

		try {
			$result = $server->dispatch( $request );
		} finally {
			$GLOBALS['wp_rest_server'] = $previous;
		}

		if ( is_wp_error( $result ) ) {
			$result = rest_convert_error_to_response( $result );
		}

		$this->assertInstanceOf( WP_REST_Response::class, $result );

		return $result;
	}
}
