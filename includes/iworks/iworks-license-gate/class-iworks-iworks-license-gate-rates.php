<?php
/**
 * The iWorks License Gate - Currency Rates Class
 *
 * Fetches the daily PLN-based currency rates (EUR and USD) from the
 * Frankfurter API and stores them in an option for reuse when
 * presenting prices in other currencies.
 *
 * @package Iworks_License_Gate
 * @author  Marcin Pietrzak <marcin@iworks.pl>
 * @license GPL-3.0-or-later
 * @since 1.2.0
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'iworks_iworks_license_gate_rates' ) ) {
	return;
}

require_once dirname( __DIR__, 2 ) . '/class-iworks-iworks-license-gate-base.php';

/**
 * Currency rates for iWorks License Gate.
 *
 * @since 1.2.0
 */
class iworks_iworks_license_gate_rates extends iworks_iworks_license_gate_base {

	/**
	 * Option name storing the latest rates.
	 *
	 * @since 1.2.0
	 * @var   string
	 */
	const OPTION_NAME = 'iworks_license_gate_currency_rates';

	/**
	 * Fallback base currency of the stored rates.
	 *
	 * @since 1.2.0
	 * @var   string
	 */
	const BASE_CURRENCY = 'PLN';

	/**
	 * The configured base currency (Settings → Currencies), falling
	 * back to PLN.
	 *
	 * @since 1.2.0
	 * @return string
	 */
	public function get_base(): string {
		$base = strtoupper( sanitize_key( (string) $this->get_option_value( 'rates_base_currency' ) ) );
		if ( 3 !== strlen( $base ) ) {
			return self::BASE_CURRENCY;
		}
		return $base;
	}

	/**
	 * Default currencies fetched alongside the base.
	 *
	 * @since 1.2.0
	 * @var   string[]
	 */
	const SYMBOLS = array( 'EUR', 'USD' );

	/**
	 * Maximum number of currencies fetched per request.
	 *
	 * @since 1.2.0
	 * @var   int
	 */
	const MAX_SYMBOLS = 12;

	/**
	 * Class constructor.
	 *
	 * @since 1.2.0
	 */
	public function __construct() {
		parent::__construct();
		add_action( 'iworks-license-gate/cron/daily/run', array( $this, 'run_daily_jobs' ) );
	}

	/**
	 * Daily cron job: refresh the currency rates.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function run_daily_jobs() {
		$this->fetch_rates();
	}

	/**
	 * The currencies to fetch: the defaults plus the extra currencies
	 * configured on the settings page (comma-separated "Additional
	 * currencies" field), deduplicated and capped. The base currency
	 * is never included — it comes via the base parameter.
	 *
	 * @since 1.2.0
	 * @return string[]
	 */
	private function get_symbols(): array {
		$base    = $this->get_base();
		$symbols = array();
		foreach ( array_merge( self::SYMBOLS, $this->get_extra_currencies() ) as $symbol ) {
			$symbol = strtoupper( sanitize_key( (string) $symbol ) );
			if ( 3 !== strlen( $symbol ) || $base === $symbol || in_array( $symbol, $symbols, true ) ) {
				continue;
			}
			$symbols[] = $symbol;
			if ( count( $symbols ) >= self::MAX_SYMBOLS - 1 ) {
				break;
			}
		}
		return $symbols;
	}

	/**
	 * The extra currencies from the settings field.
	 *
	 * @since 1.2.0
	 * @return string[]
	 */
	private function get_extra_currencies(): array {
		$value = (string) $this->get_option_value( 'rates_extra_currencies' );
		if ( '' === trim( $value ) ) {
			return array();
		}
		return array_map( 'trim', explode( ',', $value ) );
	}

	/**
	 * Build the Frankfurter API URL.
	 *
	 * @since 1.2.0
	 * @return string
	 */
	private function get_api_url(): string {
		$url = sprintf(
			'https://api.frankfurter.dev/v1/latest?base=%s&symbols=%s',
			rawurlencode( $this->get_base() ),
			rawurlencode( implode( ',', $this->get_symbols() ) )
		);
		/**
		 * Filter the Frankfurter API URL, mainly for tests.
		 *
		 * @since 1.2.0
		 *
		 * @param string $url API URL.
		 * @return string
		 */
		return (string) apply_filters( 'iworks-license-gate/rates/url', $url );
	}

	/**
	 * Fetch the PLN-based rates from the Frankfurter API and store
	 * them in an option. An existing stored result is kept when the
	 * request or the response is unusable.
	 *
	 * @since 1.2.0
	 *
	 * @return array|false Stored data or false when nothing was stored.
	 */
	public function fetch_rates() {
		$response = wp_remote_get(
			$this->get_api_url(),
			array(
				'timeout'    => 15,
				'user-agent' => 'iWorks-License-Gate/' . $this->get_version(),
			)
		);
		$date     = '';
		$rates    = array();       if ( ! is_wp_error( $response ) && 200 === intval( wp_remote_retrieve_response_code( $response ) ) ) {
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( is_array( $body ) && isset( $body['rates'] ) && is_array( $body['rates'] ) ) {
				$date = sanitize_text_field( (string) ( $body['date'] ?? '' ) );
				$base = $this->get_base();
				foreach ( array_merge( array( $base ), $this->get_symbols() ) as $symbol ) {
					if ( $base === $symbol ) {
						continue;
					}
					$value = $body['rates'][ $symbol ] ?? null;
					if ( is_numeric( $value ) && (float) $value > 0 ) {
						$rates[ $symbol ] = round( (float) $value, 6 );
					}
				}
			}
		}
		if ( empty( $rates ) ) {
			return false;
		}
		$data = array(
			'base'    => $this->get_base(),
			'rates'   => $rates,
			'date'    => $date,
			'fetched' => gmdate( 'Y-m-d H:i:s' ),
		);
		update_option( self::OPTION_NAME, $data, false );
		return $data;
	}

	/**
	 * Get the stored rates. When nothing has been fetched yet (or the
	 * stored day is older than today), trigger a fetch once.
	 *
	 * @since 1.2.0
	 *
	 * @return array|false {base, rates{EUR,USD}, date, fetched} or false.
	 */
	public function get_rates() {
		$stored = get_option( self::OPTION_NAME );
		if ( is_array( $stored ) && ! empty( $stored['rates'] ) ) {
			/**
			 * Refetch when the stored day is not today or a
			 * configured extra currency is missing from the
			 * snapshot (the settings field changed since the last
			 * fetch).
			 */
			$stale = gmdate( 'Y-m-d' ) !== substr( (string) ( $stored['fetched'] ?? '' ), 0, 10 );
			if ( (string) ( $stored['base'] ?? '' ) !== $this->get_base() ) {
				$stale = true;
			}
			foreach ( $this->get_extra_currencies() as $symbol ) {
				$symbol = strtoupper( sanitize_key( $symbol ) );
				if ( 3 === strlen( $symbol ) && ! isset( $stored['rates'][ $symbol ] ) ) {
					$stale = true;
					break;
				}
			}
			if ( ! $stale ) {
				return $stored;
			}
			$fresh = $this->fetch_rates();
			return is_array( $fresh ) ? $fresh : $stored;
		}
		return $this->fetch_rates();
	}
}
