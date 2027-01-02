<?php
/**
 * Tests for the daily currency rates cron job.
 *
 * Fakes the Frankfurter API with pre_http_request and checks that
 * the rates are fetched, stored in the option and reused; that a
 * malformed or failed response keeps the previous data; and that
 * get_rates() refetches when the stored data is stale.
 *
 * @package iworks_license_gate
 */

class TestRates extends WP_UnitTestCase {

	/**
	 * Rates class instance.
	 *
	 * @var iworks_iworks_license_gate_rates
	 */
	private $rates;

	public function set_up(): void {
		parent::set_up();
		delete_option( iworks_iworks_license_gate_rates::OPTION_NAME );
		$this->rates = new iworks_iworks_license_gate_rates();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'iworks-license-gate/rates/url' );
		delete_option( iworks_iworks_license_gate_rates::OPTION_NAME );
		delete_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rates_extra_currencies' );
		delete_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rates_base_currency' );
		parent::tear_down();
	}

	/**
	 * Fake the Frankfurter API response.
	 *
	 * @param mixed $body   Response body (JSON string).
	 * @param int   $code   HTTP status code.
	 * @param mixed $error  WP_Error to return instead of a response.
	 */
	private function fake_response( $body, int $code = 200, $error = null ) {
		add_filter(
			'pre_http_request',
			static function () use ( $body, $code, $error ) {
				if ( $error instanceof WP_Error ) {
					return $error;
				}
				return array(
					'response' => array( 'code' => $code ),
					'body'     => $body,
				);
			}
		);
	}

	/**
	 * A successful fetch stores the rates in the option.
	 */
	public function test_fetch_stores_rates() {
		$this->fake_response(
			(string) wp_json_encode(
				array(
					'amount' => 1.0,
					'base'   => 'PLN',
					'date'   => '2026-12-31',
					'rates'  => array(
						'EUR' => 0.22491,
						'USD' => 0.23806,
					),
				)
			)
		);
		$data = $this->rates->fetch_rates();
		$this->assertIsArray( $data );
		$this->assertSame( 'PLN', $data['base'] );
		$this->assertSame( 0.22491, $data['rates']['EUR'] );
		$this->assertSame( 0.23806, $data['rates']['USD'] );
		$this->assertSame( '2026-12-31', $data['date'] );
		$this->assertSame( $data, get_option( iworks_iworks_license_gate_rates::OPTION_NAME ) );
		// get_rates() reuses the fresh stored data (no extra HTTP call).
		$this->assertSame( $data, $this->rates->get_rates() );
	}

	/**
	 * A malformed or failed response stores nothing when there is no
	 * previous data, and keeps the previous data when there is.
	 */
	public function test_malformed_response_keeps_previous_data() {
		$good = (string) wp_json_encode(
			array(
				'base'  => 'PLN',
				'date'  => '2026-12-31',
				'rates' => array(
					'EUR' => 0.22491,
					'USD' => 0.23806,
				),
			)
		);
		$this->fake_response( $good );
		$first = $this->rates->fetch_rates();
		$this->assertIsArray( $first );

		$bad = array( 'not json', 'gibberish', '', (string) wp_json_encode( array( 'rates' => 'nope' ) ) );
		foreach ( $bad as $body ) {
			$this->fake_response( $body );
			$this->assertFalse( $this->rates->fetch_rates() );
			$this->assertSame( $first, get_option( iworks_iworks_license_gate_rates::OPTION_NAME ) );
		}
		// HTTP error and WP_Error keep the previous data too.
		$this->fake_response( $good, 500 );
		$this->assertFalse( $this->rates->fetch_rates() );
		$this->fake_response( '', 200, new WP_Error( 'http_request_failed', 'boom' ) );
		$this->assertFalse( $this->rates->fetch_rates() );
		$this->assertSame( $first, get_option( iworks_iworks_license_gate_rates::OPTION_NAME ) );

		// get_rates() falls back to the stored data when the refetch fails.
		$this->assertSame( $first, $this->rates->get_rates() );
	}

	/**
	 * A stale (yesterday) stored result is refreshed by get_rates();
	 * missing data triggers a fetch.
	 */
	public function test_get_rates_refetches_when_stale() {
		$good = (string) wp_json_encode(
			array(
				'base'  => 'PLN',
				'date'  => '2027-01-02',
				'rates' => array(
					'EUR' => 0.21,
					'USD' => 0.22,
				),
			)
		);
		// Stale data: fetched yesterday, rates from the fake are newer.
		update_option(
			iworks_iworks_license_gate_rates::OPTION_NAME,
			array(
				'base'    => 'PLN',
				'rates'   => array( 'EUR' => 0.99 ),
				'date'    => '2026-12-01',
				'fetched' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		);
		$this->fake_response( $good );
		$data = $this->rates->get_rates();
		$this->assertSame( 0.21, $data['rates']['EUR'] );
		$this->assertSame( 0.22, $data['rates']['USD'] );

		// No stored data at all: fetched on demand.
		delete_option( iworks_iworks_license_gate_rates::OPTION_NAME );
		$data = $this->rates->get_rates();
		$this->assertSame( 0.21, $data['rates']['EUR'] );
		$this->assertSame( $data, get_option( iworks_iworks_license_gate_rates::OPTION_NAME ) );
	}

	/**
	 * The daily cron hook refreshes the rates.
	 */
	public function test_daily_cron_fetches() {
		$this->fake_response(
			(string) wp_json_encode(
				array(
					'base'  => 'PLN',
					'rates' => array(
						'EUR' => 0.2,
						'USD' => 0.3,
					),
				)
			)
		);
		$this->rates->run_daily_jobs();
		$stored = get_option( iworks_iworks_license_gate_rates::OPTION_NAME );
		$this->assertIsArray( $stored );
		$this->assertSame( 0.3, $stored['rates']['USD'] );
	}

	/**
	 * Extra currencies configured on the settings page are fetched
	 * alongside the defaults; invalid, duplicate, base and default
	 * codes in the field are ignored.
	 */
	public function test_extra_currencies_fetched() {
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rates_extra_currencies', ' gbp, chf, EUR, PL, x1, GBP' );
		$this->fake_response(
			(string) wp_json_encode(
				array(
					'base'  => 'PLN',
					'rates' => array(
						'EUR' => 0.22491,
						'USD' => 0.23806,
						'GBP' => 0.19213,
						'CHF' => 0.22015,
					),
				)
			)
		);
		$data = $this->rates->fetch_rates();
		$this->assertIsArray( $data );
		$this->assertSame( 0.19213, $data['rates']['GBP'] );
		$this->assertSame( 0.22015, $data['rates']['CHF'] );
		$this->assertArrayNotHasKey( 'X1', $data['rates'] );
	}

	/**
	 * A configured extra currency missing from the stored snapshot
	 * (settings field changed after the last fetch) triggers an
	 * immediate refetch, so the full matrix uses ALL extra
	 * currencies.
	 */
	public function test_missing_extra_currency_triggers_refetch() {
		// Stored today, but only the defaults.
		update_option(
			iworks_iworks_license_gate_rates::OPTION_NAME,
			array(
				'base'    => 'PLN',
				'rates'   => array(
					'EUR' => 0.22491,
					'USD' => 0.23806,
				),
				'date'    => gmdate( 'Y-m-d' ),
				'fetched' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rates_extra_currencies', 'GBP,CHF' );
		$this->fake_response(
			(string) wp_json_encode(
				array(
					'base'  => 'PLN',
					'rates' => array(
						'EUR' => 0.22491,
						'USD' => 0.23806,
						'GBP' => 0.19213,
						'CHF' => 0.22015,
					),
				)
			)
		);
		$data = $this->rates->get_rates();
		$this->assertArrayHasKey( 'GBP', $data['rates'] );
		$this->assertArrayHasKey( 'CHF', $data['rates'] );
		// Same-day data with nothing missing is reused as-is.
		$this->assertSame( $data, $this->rates->get_rates() );
	}

	/**
	 * The base currency field changes the API base parameter and the
	 * stored base; an invalid value falls back to PLN.
	 */
	public function test_custom_base_currency() {
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rates_base_currency', 'usd' );
		$this->fake_response(
			(string) wp_json_encode(
				array(
					'base'  => 'USD',
					'rates' => array( 'EUR' => 0.943 ),
				)
			)
		);
		add_filter(
			'iworks-license-gate/rates/url',
			static function ( $url ) {
				$GLOBALS['iwlg_rates_url'] = $url;
				return $url;
			}
		);
		$this->rates->fetch_rates();
		$this->assertSame( 'https://api.frankfurter.dev/v1/latest?base=USD&symbols=EUR', $GLOBALS['iwlg_rates_url'] );
		$stored = get_option( iworks_iworks_license_gate_rates::OPTION_NAME );
		$this->assertSame( 'USD', $stored['base'] );
		$this->assertSame( 'USD', $this->rates->get_base() );
		// Invalid code falls back to PLN.
		update_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rates_base_currency', 'x1!' );
		$this->assertSame( 'PLN', $this->rates->get_base() );
		delete_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rates_base_currency' );
		unset( $GLOBALS['iwlg_rates_url'] );
	}

	/**
	 * The API URL is the Frankfurter v1 latest endpoint with base
	 * PLN and the EUR/USD symbols, and is filterable.
	 */
	public function test_api_url() {
		$url = '';
		add_filter(
			'iworks-license-gate/rates/url',
			static function ( $filtered ) use ( &$url ) {
				$url = $filtered;
				return $filtered;
			}
		);
		$this->fake_response( '' );
		$this->rates->fetch_rates();
		$this->assertSame( 'https://api.frankfurter.dev/v1/latest?base=PLN&symbols=EUR%2CUSD', $url );
	}
}
