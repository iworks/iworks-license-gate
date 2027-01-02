<?php
/**
 * iWorks License Gate Options Configuration
 *
 * This file contains the configuration options for the iWorks License Gate.
 * It defines the structure of the plugin's options and settings pages.
 *
 * @package    Iworks_License_Gate
 * @subpackage Iworks_License_Gate
 * @author     Marcin Pietrzak <marcin@iworks.pl>
 * @copyright  2026-PLUGIN_TILL_YEAR Marcin Pietrzak
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0
 * @version    1.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get plugin options configuration
 *
 * Returns an array containing the configuration for the plugin's options pages
 * and settings.
 *
 * @return array Array of options configuration
 * @since 1.0.0
 */
function iworks_iworks_license_gate_options() {
	/**
	 * Initialize empty options array
	 */
	$options = array();

	/**
	 * Parent page placeholder
	 */
	$parent = null;

	/**
	 * Published pages for page-selector fields.
	 *
	 * @return array<int, string> Page ID => title.
	 */
	if ( ! function_exists( 'iworks_iworks_license_gate_pages_options' ) ) {
		/**
		 * Build the page-selector options list.
		 *
		 * @return array<int, string> Page ID => title.
		 */
		function iworks_iworks_license_gate_pages_options(): array {
			$pages = array( 0 => __( '— select —', 'iworks-license-gate' ) );
			foreach ( get_pages( array( 'sort_column' => 'menu_order,title' ) ) as $page ) {
				$pages[ $page->ID ] = $page->post_title . sprintf( ' (ID %d)', $page->ID );
			}
			return $pages;
		}
	}

	if ( ! function_exists( 'iworks_iworks_license_gate_currencies_options' ) ) {
		/**
		 * Select options for the base currency: translated currency
		 * names keyed by code, national currencies only (funds codes
		 * and the special X codes excluded).
		 *
		 * @return array<string, string> Code => "Zloty (PLN)".
		 */
		function iworks_iworks_license_gate_currencies_options(): array {
			/**
			 * ISO 4217 funds codes — not selectable as a base
			 * currency (index units, WIR balances…).
			 */
			$funds = array( 'BOV', 'CHE', 'CHW', 'CLF', 'COU', 'MXV', 'USN', 'UYI', 'UYW', 'XDR' );
			/**
			 * Currencies with more than 2 decimal digits would
			 * break the price math; also exclude them (JPY-like
			 * zero-decimal currencies are fine, 3-digit ones are
			 * not used by any shop).
			 */
			$three_digits = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );
			$options      = array();
			foreach ( iworks_iworks_license_gate_iso_currencies() as $code => $entry ) {
				if ( str_starts_with( $code, 'X' ) || in_array( $code, $funds, true ) || in_array( $code, $three_digits, true ) ) {
					continue;
				}
				$options[ $code ] = sprintf( '%s (%s)', $entry['i18n'], $code );
			}
			return $options;
		}
	}

	/**
	 * Additional currencies sanitize callback.
	 *
	 * @return string HTML.
	 */
	if ( ! function_exists( 'iworks_iworks_license_gate_sanitize_currencies' ) ) {
		/**
		 * Sanitize a comma-separated currency list: uppercase 3-letter
		 * codes, deduplicated, base and defaults removed, max 10.
		 *
		 * @param string $value Raw field value.
		 * @return string Comma-sanitized list.
		 */
		function iworks_iworks_license_gate_sanitize_currencies( $value ): string {
			$skip      = array(
				iworks_iworks_license_gate_sanitize_base_currency( get_option( 'iworks_lg_rates_base_currency', 'PLN' ) ),
			);
			$sanitized = array();
			foreach ( explode( ',', (string) $value ) as $code ) {
				$code = strtoupper( preg_replace( '/[^a-z]/i', '', (string) $code ) );
				if ( strlen( $code ) !== 3 || ! iworks_iworks_license_gate_is_iso_currency( $code ) || in_array( $code, $skip, true ) || in_array( $code, $sanitized, true ) ) {
					continue;
				}
				$sanitized[] = $code;
				if ( count( $sanitized ) >= 10 ) {
					break;
				}
			}
			return implode( ',', $sanitized );
		}
	}

	/**
	 * ISO 4217 validation helper.
	 */
	if ( ! function_exists( 'iworks_iworks_license_gate_iso_currencies' ) ) {
		/**
		 * Load the ISO 4217 list (etc/iso4217.php), cached. The
		 * names inside are wrapped in __(), so they are already
		 * translated at runtime.
		 *
		 * @return array<string, array> Code => {name, native, country{name, native}}.
		 */
		function iworks_iworks_license_gate_iso_currencies(): array {
			static $codes = null;
			if ( null === $codes ) {
				$file  = __DIR__ . '/iso4217.php';
				$codes = is_readable( $file ) ? require $file : array();
				if ( ! is_array( $codes ) ) {
					$codes = array();
				}
			}
			return $codes;
		}
	}

	if ( ! function_exists( 'iworks_iworks_license_gate_is_iso_currency' ) ) {
		/**
		 * Check whether a code is an active ISO 4217 currency code
		 * (etc/iso4217.php). Falls back to a format-only check when
		 * the list file is unavailable.
		 *
		 * @param string $code Uppercase 3-letter code.
		 * @return bool
		 */
		function iworks_iworks_license_gate_is_iso_currency( string $code ): bool {
			if ( 3 !== strlen( $code ) ) {
				return false;
			}
			$codes = iworks_iworks_license_gate_iso_currencies();
			return array_key_exists( $code, $codes );
		}
	}

	if ( ! function_exists( 'iworks_iworks_license_gate_currency_name' ) ) {
		/**
		 * Translated currency name for an ISO 4217 code ("Złoty").
		 * Falls back to the code itself when unknown or when the
		 * list file is unavailable.
		 *
		 * @param string $code Currency code (any case).
		 * @return string
		 */
		function iworks_iworks_license_gate_currency_name( string $code ): string {
			$codes = iworks_iworks_license_gate_iso_currencies();
			$code  = strtoupper( $code );
			return isset( $codes[ $code ] ) ? (string) $codes[ $code ]['i18n'] : $code;
		}
	}

	if ( ! function_exists( 'iworks_iworks_license_gate_country_name' ) ) {
		/**
		 * Translated country (or issuing organization) name for an
		 * ISO 4217 currency code ("Poland"). Falls back to the code
		 * itself when unknown or when the list file is unavailable.
		 *
		 * @param string $code Currency code (any case).
		 * @return string
		 */
		function iworks_iworks_license_gate_country_name( string $code ): string {
			$codes = iworks_iworks_license_gate_iso_currencies();
			$code  = strtoupper( $code );
			return isset( $codes[ $code ] ) ? (string) $codes[ $code ]['country']['i18n'] : $code;
		}
	}

	if ( ! function_exists( 'iworks_iworks_license_gate_extra_currencies_field' ) ) {
		/**
		 * Render the additional-currencies field: a list of chosen
		 * currencies (one per row, each with a delete button) plus an
		 * "Add currency" button opening a modal with the remaining
		 * currencies. The real value lives in a hidden input as a
		 * comma-separated code list; the sanitize callback validates
		 * it on save.
		 *
		 * @param string $value Stored comma-separated code list.
		 * @return string HTML.
		 */
		function iworks_iworks_license_gate_extra_currencies_field( $value ): string {
			$value  = sanitize_text_field( (string) $value );
			$chosen = array_filter( array_map( 'trim', explode( ',', $value ) ) );
			$base   = strtoupper( (string) get_option( 'iworks_lg_rates_base_currency', 'PLN' ) );
			$rows   = '';
			foreach ( $chosen as $code ) {
				$code  = strtoupper( $code );
				$rows .= sprintf(
					'<li data-code="%s"><span class="iwl-cur-code">%s</span> <span class="iwl-cur-name">%s</span><button type="button" class="button-link iwl-cur-remove" aria-label="%s"><span class="dashicons dashicons-trash"></span></button></li>',
					esc_attr( $code ),
					esc_html( $code ),
					esc_html( iworks_iworks_license_gate_currency_name( $code ) ),
					esc_attr(
						sprintf(
							/* translators: %s: currency code. */
							__( 'Remove %s', 'iworks-license-gate' ),
							$code
						)
					)
				);
			}
			if ( '' === $rows ) {
				$rows = '<li class="iwl-cur-none">' . esc_html__( 'No additional currencies.', 'iworks-license-gate' ) . '</li>';
			}
			/**
			 * Modal select: all selectable national currencies except
			 * the base one; the script additionally disables the
			 * already chosen ones.
			 */
			$options = '';
			foreach ( iworks_iworks_license_gate_currencies_options() as $code => $label ) {
				if ( $base === $code ) {
					continue;
				}
				$options .= sprintf( '<option value="%s">%s</option>', esc_attr( $code ), esc_html( $label ) );
			}
			ob_start();
			?>
<div class="iwl-extra-currencies-field">
	<input type="hidden" class="iwl-extra-input" name="<?php echo esc_attr( IWORKS_IWORKS_LICENSE_GATE_PREFIX . 'rates_extra_currencies' ); ?>" value="<?php echo esc_attr( implode( ',', $chosen ) ); ?>">
	<ul class="iwl-extra-list"><?php echo $rows; // phpcs:ignore WordPress.Security.EscapeOutput -- built above from escaped parts. ?></ul>
	<p>
		<button type="button" class="button button-secondary iwl-cur-add"><?php esc_html_e( 'Add currency', 'iworks-license-gate' ); ?></button>
	</p>
	<div class="iwl-cur-modal" hidden>
		<div class="iwl-cur-modal-panel" role="dialog" aria-modal="true" aria-labelledby="iwl-cur-modal-title">
			<button type="button" class="button-link iwl-cur-modal-close" aria-label="<?php esc_attr_e( 'Close', 'iworks-license-gate' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
			<h2 id="iwl-cur-modal-title"><?php esc_html_e( 'Add currency', 'iworks-license-gate' ); ?></h2>
			<select class="iwl-cur-select"><?php echo $options; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped per option above. ?></select>
			<p class="iwl-cur-error" hidden></p>
			<p class="iwl-cur-modal-actions">
				<button type="button" class="button button-secondary iwl-cur-cancel" tabindex="3"><?php esc_html_e( 'Cancel', 'iworks-license-gate' ); ?></button>
				<button type="button" class="button button-primary iwl-cur-ok" tabindex="2"><?php esc_html_e( 'Add', 'iworks-license-gate' ); ?></button>
			</p>
		</div>
	</div>
</div>
<script>
(function() {
	var root = document.querySelector('.iwl-extra-currencies-field');
	if (!root || root.dataset.bound) { return; }
	root.dataset.bound = '1';
	var input = root.querySelector('.iwl-extra-input'),
		list = root.querySelector('.iwl-extra-list'),
		add = root.querySelector('.iwl-cur-add'),
		modal = root.querySelector('.iwl-cur-modal'),
		select = root.querySelector('.iwl-cur-select'),
		ok = root.querySelector('.iwl-cur-ok'),
		cancel = root.querySelector('.iwl-cur-cancel'),
		error = root.querySelector('.iwl-cur-error'),
		max = 10;
	function codes() {
		return input.value ? input.value.split(',').filter(Boolean) : [];
	}
	function sync() {
		input.value = codes().join(',');
	}
	function render() {
		var rows = codes();
		list.innerHTML = '';
		if (!rows.length) {
			var empty = document.createElement('li');
			empty.className = 'iwl-cur-none';
			empty.textContent = <?php echo wp_json_encode( __( 'No additional currencies.', 'iworks-license-gate' ) ); ?>;
			list.appendChild(empty);
			return;
		}
		rows.forEach(function(code) {
			var li = document.createElement('li');
			li.dataset.code = code;
			var codeEl = document.createElement('span');
			codeEl.className = 'iwl-cur-code';
			codeEl.textContent = code;
			var nameEl = document.createElement('span');
			nameEl.className = 'iwl-cur-name';
			var option = select.querySelector('option[value="' + code + '"]');
			nameEl.textContent = option ? option.text : '';
			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'button-link iwl-cur-remove';
			btn.setAttribute('aria-label', code);
			btn.innerHTML = '<span class="dashicons dashicons-trash"></span>';
			li.appendChild(codeEl);
			li.appendChild(nameEl);
			li.appendChild(btn);
			list.appendChild(li);
		});
	}
	function removeRow(code) {
		var left = codes().filter(function(c) { return c !== code; });
		input.value = left.join(',');
		render();
	}
	function openModal() {
		var used = codes();
		Array.prototype.forEach.call(select.options, function(o) {
			o.disabled = used.indexOf(o.value) >= 0;
		});
		error.hidden = true;
		select.selectedIndex = 0;
		for (var i = 0; i < select.options.length; i++) {
			if (!select.options[i].disabled) { select.selectedIndex = i; break; }
		}
		modal.hidden = false;
		select.focus();
	}
	function closeModal() {
		modal.hidden = true;
		add.focus();
	}
	add.addEventListener('click', function(e) {
		e.preventDefault();
		if (codes().length >= max) {
			window.alert(<?php echo wp_json_encode( __( 'Maximum 10 additional currencies.', 'iworks-license-gate' ) ); ?>);
			return;
		}
		openModal();
	});
	cancel.addEventListener('click', function(e) {
		e.preventDefault();
		closeModal();
	});
	root.querySelector('.iwl-cur-modal-close').addEventListener('click', function(e) {
		e.preventDefault();
		closeModal();
	});
	// Enter in the select confirms.
	select.addEventListener('keydown', function(e) {
		if ('Enter' === e.key) {
			e.preventDefault();
			ok.click();
		}
	});
	modal.addEventListener('mousedown', function(e) {
		if (e.target === modal) {
			closeModal();
		}
	});
	document.addEventListener('keydown', function(e) {
		if ('Escape' === e.key && !modal.hidden) {
			e.preventDefault();
			closeModal();
			return;
		}
		// Focus trap: keep Tab (and Shift+Tab) inside the dialog,
		// following the visual order select → Add → Cancel → ✕.
		if ('Tab' === e.key && !modal.hidden) {
			var sel = root.querySelector('.iwl-cur-modal-close');
			var focusable = [select, ok, cancel, sel];
			var index = focusable.indexOf(document.activeElement);
			if (index === -1) {
				e.preventDefault();
				select.focus();
				return;
			}
			e.preventDefault();
			if (e.shiftKey) {
				index = (index - 1 + focusable.length) % focusable.length;
			} else {
				index = (index + 1) % focusable.length;
			}
			focusable[index].focus();
		}
	});
	ok.addEventListener('click', function(e) {
		e.preventDefault();
		var code = select.value;
		if (!code || select.selectedOptions[0].disabled) {
			error.textContent = <?php echo wp_json_encode( __( 'Choose a currency that is not used yet.', 'iworks-license-gate' ) ); ?>;
			error.hidden = false;
			return;
		}
		input.value = codes().concat([code]).join(',');
		render();
		modal.hidden = true;
	});
	list.addEventListener('click', function(e) {
		var btn = e.target.closest('.iwl-cur-remove');
		if (!btn) { return; }
		e.preventDefault();
		removeRow(btn.closest('li').dataset.code);
	});
})();
</script>
			<?php
			return (string) ob_get_clean();
		}
	}

	/**
	 * Base currency sanitize callback.
	 *
	 * @return string HTML.
	 */
	if ( ! function_exists( 'iworks_iworks_license_gate_sanitize_base_currency' ) ) {
		/**
		 * Sanitize the base currency field: a single uppercase
		 * 3-letter code, falling back to PLN.
		 *
		 * @param string $value Raw field value.
		 * @return string Currency code.
		 */
		function iworks_iworks_license_gate_sanitize_base_currency( $value ): string {
			$code = strtoupper( preg_replace( '/[^a-z]/i', '', (string) $value ) );
			if ( 3 !== strlen( $code ) || ! iworks_iworks_license_gate_is_iso_currency( $code ) ) {
				return 'PLN';
			}
			return $code;
		}
	}

	/**
	 * Exchange rates status.
	 *
	 * @return string HTML.
	 */
	if ( ! function_exists( 'iworks_iworks_license_gate_rates_info' ) ) {
		/**
		 * Build the exchange-rates matrix for the settings tab. Shows
		 * the stored rates and the fetch date without triggering a
		 * fetch — the daily cron (or the first price conversion)
		 * refreshes them.
		 *
		 * @return string HTML.
		 */
		function iworks_iworks_license_gate_rates_info(): string {
			/**
			 * Manual update button (AJAX), shown in every state.
			 */
			$button_id = 'iwl-rates-update';
			$button    = sprintf(
				'<p><button type="button" id="%1$s" class="button" data-nonce="%2$s">%3$s</button><span class="iwl-rates-update-status" aria-live="polite"></span></p>',
				esc_attr( $button_id ),
				esc_attr( wp_create_nonce( 'iwlg-update-rates' ) ),
				esc_html__( 'Update exchange rates', 'iworks-license-gate' )
			);
			$button   .= sprintf(
				'<script>(function(){var b=document.getElementById(%1$s);if(!b||b.dataset.bound){return}b.dataset.bound=1;var s=b.parentNode.querySelector(".iwl-rates-update-status");b.addEventListener("click",function(){b.disabled=true;s.textContent="";var f=new FormData();f.append("action","iwlg_update_rates");f.append("nonce",b.dataset.nonce);fetch(%2$s,{method:"POST",credentials:"same-origin",body:f}).then(function(r){return r.json()}).then(function(r){if(r&&r.success){window.location.reload();return}s.textContent=(r&&r.data&&r.data[0])||"Error";b.disabled=false;}).catch(function(){s.textContent="Error";b.disabled=false;});});})();</script>',
				wp_json_encode( $button_id ),
				wp_json_encode( admin_url( 'admin-ajax.php' ) )
			);
			$data      = get_option( 'iworks_license_gate_currency_rates' );
			if ( ! is_array( $data ) || empty( $data['rates'] ) ) {
				return sprintf(
					'<p class="description">%s</p>%s',
					__( 'No rates stored yet. They are fetched once a day from the Frankfurter API by the daily cron job.', 'iworks-license-gate' ),
					$button
				);
			}
			$rates = (array) $data['rates'];
			$base  = (string) ( $data['base'] ?? 'PLN' );
			/**
			 * Currency matrix: rows are "1 of the row currency",
			 * columns are the target currencies. ONLY the added
			 * currencies are shown — the base currency plus the
			 * extra currencies from the picker — never the EUR/USD
			 * defaults (unless added) nor leftovers from an earlier
			 * configuration.
			 */
			$configured = array( $base );
			$extra      = get_option( 'iworks_lg_rates_extra_currencies', '' );
			foreach ( array_filter( array_map( 'trim', explode( ',', (string) $extra ) ) ) as $currency ) {
				$configured[] = strtoupper( $currency );
			}
			/**
			 * An added currency missing from the snapshot (recently
			 * added, or added by another admin) is fetched here
			 * directly — going through the rates class would call
			 * get_option_value(), which re-enters this options
			 * config (infinite recursion → fatal OOM).
			 */
			$missing = array();
			foreach ( $configured as $currency ) {
				if ( isset( $rates[ $currency ] ) ) {
					continue;
				}
				$missing[] = $currency;
			}
			if ( ! empty( $missing ) ) {
				$url      = sprintf(
					'https://api.frankfurter.dev/v1/latest?base=%1$s&symbols=%2$s',
					rawurlencode( $base ),
					rawurlencode( implode( ',', array_diff( $missing, array( $base ) ) ) )
				);
				$response = wp_safe_remote_get( $url, array( 'timeout' => 15 ) );
				$body     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
				if ( is_array( $body ) && ! empty( $body['rates'] ) && ( $body['base'] ?? '' ) === $base ) {
					foreach ( (array) $body['rates'] as $currency => $rate ) {
						if ( is_numeric( $rate ) && (float) $rate > 0 ) {
							$rates[ strtoupper( (string) $currency ) ] = round( (float) $rate, 6 );
						}
					}
					$data['rates']   = $rates;
					$data['date']    = (string) ( $body['date'] ?? gmdate( 'Y-m-d' ) );
					$data['fetched'] = gmdate( 'Y-m-d H:i:s' );
					update_option( 'iworks_license_gate_currency_rates', $data, false );
				}
			}
			$currencies = array();
			foreach ( $configured as $currency ) {
				$currency = strtoupper( (string) $currency );
				if ( $base === $currency || isset( $rates[ $currency ] ) ) {
					$currencies[ $currency ] = true;
				}
			}
			$currencies = array_keys( $currencies );
			$values     = array();
			$to         = array( $base => 1.0 );
			foreach ( $rates as $currency => $rate ) {
				$to[ strtoupper( (string) $currency ) ] = ( is_numeric( $rate ) && (float) $rate > 0 ) ? (float) $rate : 0.0;
			}
			foreach ( $currencies as $currency ) {
				$values[ $currency ] = ( isset( $rates[ $currency ] ) && is_numeric( $rates[ $currency ] ) && (float) $rates[ $currency ] > 0 )
					? 1 / (float) $rates[ $currency ]
					: 1.0;
			}
			$head = '<tr><th class="iwl-rates-corner">' . esc_html__( 'Base \ Quote', 'iworks-license-gate' ) . '</th>';
			foreach ( $currencies as $currency ) {
				$head .= '<th>' . esc_html( $currency ) . '</th>';
			}
			$head .= '</tr>';
			$rows  = '';
			foreach ( $currencies as $from ) {
				$rows .= '<tr><th>' . esc_html( $from ) . '</th>';
				foreach ( $currencies as $currency ) {
					if ( $currency === $from ) {
						$rows .= '<td class="iwl-rates-num iwl-rates-self">1</td>';
						continue;
					}
					$rows .= '<td class="iwl-rates-num">'
						. esc_html( (string) number_format( $values[ $from ] * $to[ $currency ], 5, '.', '' ) )
						. '</td>';
				}
				$rows .= '</tr>';
			}
			$fetched = sanitize_text_field( (string) ( $data['fetched'] ?? '' ) );
			$footer  = '';
			if ( '' !== $fetched ) {
				$footer = sprintf(
					'<p class="description">%s</p>',
					sprintf(
						/* translators: %s: date and time of the fetch. */
						__( 'Fetched on %s from the Frankfurter API.', 'iworks-license-gate' ),
						esc_html( get_date_from_gmt( $fetched, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) )
					)
				);
			}
			$footer .= $button;
			return sprintf(
				'<p class="description">%s</p><table class="widefat iwl-rates-table" style="max-width:480px"><thead>%s</thead><tbody>%s</tbody></table>%s',
				__( 'Exchange rates matrix: 1 unit of the row currency equals the amount of the column currency.', 'iworks-license-gate' ),
				$head,
				$rows,
				$footer
			);
		}
	}

	/**
	 * Stripe (WP Simple Pay) integration status.
	 *
	 * @return string HTML.
	 */
	if ( ! function_exists( 'iworks_iworks_license_gate_stripe_info' ) ) {
		/**
		 * Build the Stripe integration status box.
		 *
		 * @return string HTML.
		 */
		function iworks_iworks_license_gate_stripe_info(): string {
			$active = class_exists( 'SimplePay\Core\SimplePay' ) || defined( 'SIMPLE_PAY_MAIN_FILE' );
			if ( ! $active ) {
				return sprintf(
					'<div class="notice notice-warning inline"><p><strong>%s</strong> %s</p></div>',
					__( 'WP Simple Pay is not active.', 'iworks-license-gate' ),
					sprintf(
						/* translators: %s: plugin URL. */
						__( 'Install and activate <a href="%s" target="_blank" rel="noopener">WP Simple Pay (Stripe)</a> to sell licenses with one-time or subscription payments.', 'iworks-license-gate' ),
						'https://wordpress.org/plugins/stripe/'
					)
				);
			}
			global $wpdb;
			$forms = (array) $wpdb->get_results( "SELECT p.ID, p.post_title, pr.name FROM {$wpdb->iworks_license_gate_products} pr JOIN {$wpdb->posts} p ON p.ID = pr.simpay_form_id WHERE pr.simpay_form_id > 0" );
			$lines = array(
				'<p>✔ ' . __( 'WP Simple Pay is active. Payments complete the purchase and issue licenses automatically.', 'iworks-license-gate' ) . '</p>',
			);
			if ( empty( $forms ) ) {
				$lines[] = sprintf(
					'<p class="description">%s</p>',
					__( 'No payment form is attached to a product yet. Edit a product and select its payment form. Purchases made with an attached form automatically create a license for that product.', 'iworks-license-gate' )
				);
			} else {
				$lines[] = '<p class="description">' . __( 'Attached payment forms:', 'iworks-license-gate' ) . '</p><ul>';
				foreach ( $forms as $form ) {
					$title   = '' !== trim( (string) $form->post_title ) ? $form->post_title : sprintf( '#%d', $form->ID );
					$lines[] = '<li>' . esc_html( $title . ' → ' . $form->name ) . '</li>';
				}
				$lines[] = '</ul>';
			}
			return implode( "\n", $lines );
		}
	}

	$options['index'] = array(
		'version'    => '1.1',

		'page_title' => __( 'iWorks License Gate', 'iworks-license-gate' ),

		'menu_title' => __( 'Settings', 'iworks-license-gate' ),

		'menu'       => 'submenu',
		'parent'     => 'iworks-license-gate',

		'use_tabs'   => true,

		'options'    => apply_filters(
			'iworks-license-gate/etc/config/options',
			array(
				/**
				 * General.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'General', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'mode',
					'type'              => 'radio',
					'options'           => array(
						'development' => array(
							'label' => __( 'Development', 'iworks-license-gate' ),
						),
						'test'        => array(
							'label' => __( 'Test', 'iworks-license-gate' ),
						),
						'production'  => array(
							'label' => __( 'Production', 'iworks-license-gate' ),
						),
					),
					'th'                => __( 'Mode', 'iworks-license-gate' ),
					'description'       => __( 'Select the environment this license server runs in. Development is the default for local setups. Use production for live license sales.', 'iworks-license-gate' ),
					'sanitize_callback' => array( 'iworks_iworks_license_gate', 'sanitize_mode' ),
					'default'           => 'development',
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'license_validity_days',
					'type'              => 'number',
					'th'                => __( 'Default license validity (days)', 'iworks-license-gate' ),
					'description'       => __( 'Used for new licenses and subscription renewals when no explicit period is given.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 365,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'storage_path',
					'type'              => 'text',
					'th'                => __( 'Update storage directory', 'iworks-license-gate' ),
					'description'       => __( 'Absolute path outside the document root where plugin ZIP packages are stored. The server serves the packages only after license validation.', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					/**
					 * Packages sit outside the document root, so they can
					 * never be fetched directly over HTTP. Reject any
					 * path inside ABSPATH at save time.
					 */
					'sanitize_callback' => function ( $value ) {
						$path = trim( sanitize_text_field( (string) $value ) );
						if ( '' === $path ) {
							return '';
						}
						$real = realpath( $path );
						$base = wp_normalize_path( ABSPATH );
						$full = wp_normalize_path( ( false !== $real ) ? $real : $path );
						if ( '' !== $full && ( 0 === strpos( $full, $base ) || wp_normalize_path( $path ) === $base ) ) {
							add_settings_error(
								'storage_path',
								'iworks-license-gate-storage-path',
								__( 'The storage directory must be outside the WordPress installation directory.', 'iworks-license-gate' )
							);
							return '';
						}
						return $path;
					},
					'since'             => '1.0.0',
					'default'           => '',
				),
				/**
				 * Seller.
				 *
				 * The organization that sells the licenses; used as the
				 * "seller" of the schema.org Offer in the product
				 * JSON-LD. Empty values fall back to the site name and
				 * home URL.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Seller', 'iworks-license-gate' ),
					'since' => '1.1.1',
				),
				array(
					'name'              => 'seller_name',
					'type'              => 'text',
					'th'                => __( 'Seller name', 'iworks-license-gate' ),
					'description'       => __( 'Company or person selling the licenses, shown in the product structured data (schema.org Organization). Defaults to the site name.', 'iworks-license-gate' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => '',
					'since'             => '1.1.1',
				),
				array(
					'name'              => 'seller_url',
					'type'              => 'url',
					'th'                => __( 'Seller URL', 'iworks-license-gate' ),
					'description'       => __( 'Website of the seller. Defaults to the home URL.', 'iworks-license-gate' ),
					'sanitize_callback' => function ( $value ) {
						return esc_url_raw( (string) $value );
					},
					'default'           => '',
					'since'             => '1.1.1',
				),
				array(
					'name'        => 'seller_logo',
					'type'        => 'image',
					'th'          => __( 'Seller logo', 'iworks-license-gate' ),
					'description' => __( 'Logo of the seller, included in the structured data when set.', 'iworks-license-gate' ),
					'max-width'   => 300,
					'max-height'  => 150,
					'default'     => '',
					'since'       => '1.1.1',
				),
				/**
				 * Users.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Users', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'create_account',
					'type'              => 'checkbox',
					'classes'           => array( 'switch-button' ),
					'th'                => __( 'Create account', 'iworks-license-gate' ),
					'description'       => __( 'Create a WordPress account for the buyer when a license is issued. If you disable the option, the plugin delivers licenses by email only.', 'iworks-license-gate' ),
					'sanitize_callback' => 'absint',
					'default'           => 0,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'portal_allow_registration',
					'type'              => 'checkbox',
					'classes'           => array( 'switch-button' ),
					'th'                => __( 'Allow registration', 'iworks-license-gate' ),
					'description'       => __( 'Show a registration form next to the login form on the [license-gate-portal] shortcode. New accounts get a password-set link by email and must confirm their address.', 'iworks-license-gate' ),
					'sanitize_callback' => 'absint',
					'default'           => 1,
					'since'             => '1.0.0',
				),
				array(
					'type'  => 'subheading',
					'label' => __( 'Unconfirmed Accounts', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'confirm_resend_days',
					'type'              => 'number',
					'th'                => __( 'Resend confirmation email after', 'iworks-license-gate' ),
					'label'             => __( 'days', 'iworks-license-gate' ),
					'description'       => __( 'Unconfirmed accounts get one more confirmation email after N days, before they are deleted. Use 0 to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 14,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_days',
					'type'              => 'number',
					'th'                => __( 'Delete unconfirmed accounts after', 'iworks-license-gate' ),
					'label'             => __( 'days', 'iworks-license-gate' ),
					'description'       => __( 'Licenses are kept and re-attach if the account is recreated with the same email. Use 0 to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'absint',
					'default'           => 14,
					'since'             => '1.0.0',
				),
				/**
				 * Pages.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Pages', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'type'  => 'info',
					'value' => (
						intval( get_option( 'iworks_lg_portal_page_id' ) ) > 0
						? ''
						: sprintf(
							'<div class="notice notice-warning inline"><p><strong>%s</strong> %s</p></div>',
							__( 'No portal page selected.', 'iworks-license-gate' ),
							__( 'The "My Licenses" page will not display any portal content until you select a page below.', 'iworks-license-gate' )
						)
					),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'portal_page_id',
					'type'              => 'select',
					'th'                => __( 'Customer portal', 'iworks-license-gate' ),
					'description'       => __( 'Page containing the [license-gate-portal] shortcode. Used for portal redirects and links in emails.', 'iworks-license-gate' ),
					'sanitize_callback' => 'absint',
					'default'           => 0,
					'since'             => '1.0.0',
					'options'           => is_admin() ? iworks_iworks_license_gate_pages_options() : array(),
				),
				/**
				 * Stripe (WP Simple Pay).
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Stripe (WP Simple Pay)', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'type'  => 'info',
					'value' => is_admin() ? iworks_iworks_license_gate_stripe_info() : '',
					'since' => '1.0.0',
				),
				/**
				 * Emails.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Email Messages', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'type'  => 'subheading',
					'label' => __( 'Renewal reminders', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'renewal_reminder_days',
					'type'              => 'text',
					'th'                => __( 'Send reminders (days before expiry)', 'iworks-license-gate' ),
					'description'       => __( 'Comma-separated list, for example 14,7,1. Leave empty to disable.', 'iworks-license-gate' ),
					'classes'           => array( 'small-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => '14',
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'renewal_subject',
					'type'              => 'text',
					'th'                => __( 'Renewal reminder subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your license expires soon', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'renewal_body',
					'type'              => 'textarea',
					'th'                => __( 'Renewal reminder body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {key}, {email}, {expiry}, {days}, {site_name}, {portal_url}, {product}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nThis is an automatic reminder: your {product} license key {key} will expire on {expiry}, which is in {days} days. After that, the license will stop receiving updates.\n\nRenew it in the customer portal: {portal_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 8,
					'since'             => '1.0.0',
				),
				/**
				 * Account confirmation.
				 */
				array(
					'type'  => 'subheading',
					'label' => __( 'Account confirmation', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'confirm_subject',
					'type'              => 'text',
					'th'                => __( 'Confirmation email subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Please confirm your account', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_body',
					'type'              => 'textarea',
					'th'                => __( 'Confirmation email body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {confirm_url}, {email}, {site_name}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nPlease confirm your account by clicking this link:\n{confirm_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 6,
					'since'             => '1.0.0',
				),
				array(
					'type'  => 'subheading',
					'label' => __( 'Unconfirmed Accounts', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_warn_subject',
					'type'              => 'text',
					'th'                => __( 'Deletion warning subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your account will be deleted soon', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_warn_body',
					'type'              => 'textarea',
					'th'                => __( 'Deletion warning body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {confirm_url}, {days}, {email}, {site_name}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nYour account was not confirmed. If you do not confirm it within {days} days, the account will be deleted.\n\nConfirm now: {confirm_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 6,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_subject',
					'type'              => 'text',
					'th'                => __( 'Account deleted subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your account was deleted', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'confirm_delete_body',
					'type'              => 'textarea',
					'th'                => __( 'Account deleted body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {register_url}, {email}, {site_name}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nYour account was not confirmed in time and has been deleted. Your licenses are safe and will be re-attached if you register again with the same email address.\n\nRegister again: {register_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 6,
					'since'             => '1.0.0',
				),
				/**
				 * Key delivery email.
				 */
				array(
					'type'  => 'subheading',
					'label' => __( 'License key delivery email', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'email_footer',
					'type'              => 'textarea',
					'th'                => __( 'Email footer', 'iworks-license-gate' ),
					'description'       => __( 'Appended to every email sent by the plugin. Placeholders: {site_name}, {portal_url}, {email}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( 'This email was sent to {email} by {site_name}.<br />Manage your licenses in the <a href="{portal_url}">customer portal</a>.', 'iworks-license-gate' ),
					'rows'              => 4,
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'key_delivery_subject',
					'type'              => 'text',
					'th'                => __( 'Key delivery subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your license key', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'key_delivery_body',
					'type'              => 'textarea',
					'th'                => __( 'Key delivery body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {key}, {email}, {expiry}, {site_name}, {portal_url}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nThank you for your purchase. Your license key:\n\n{key}\n\nManage your license here: {portal_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 8,
					'since'             => '1.0.0',
				),
				/**
				 * Key resend email.
				 */
				array(
					'type'  => 'subheading',
					'label' => __( 'License key resend email', 'iworks-license-gate' ),
					'since' => '1.0.0',
				),
				array(
					'name'              => 'resend_subject',
					'type'              => 'text',
					'th'                => __( 'Key resend subject', 'iworks-license-gate' ),
					'classes'           => array( 'large-text' ),
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => __( 'Your license key (reminder)', 'iworks-license-gate' ),
					'since'             => '1.0.0',
				),
				array(
					'name'              => 'resend_body',
					'type'              => 'textarea',
					'th'                => __( 'Key resend body', 'iworks-license-gate' ),
					'description'       => __( 'Placeholders: {key}, {product}, {email}, {expiry}, {site_name}, {portal_url}', 'iworks-license-gate' ),
					'classes'           => array( 'code', 'large-text' ),
					'sanitize_callback' => 'wp_kses_post',
					'default'           => __( "Hello!\n\nAs requested, here is your license key for {product} again:\n\n{key}\n\nManage your license here: {portal_url}\n\nBest,\n{site_name}", 'iworks-license-gate' ),
					'rows'              => 8,
					'since'             => '1.0.0',
				),
				/**
				 * Exchange rates.
				 */
				array(
					'type'  => 'heading',
					'label' => __( 'Currencies', 'iworks-license-gate' ),
					'since' => '1.2.0',
				),
				array(
					'name'              => 'rates_base_currency',
					'type'              => 'select',
					'th'                => __( 'Base currency', 'iworks-license-gate' ),
					'description'       => __( 'All rates are fetched against this currency (default PLN). The preview converts every non-base price into it.', 'iworks-license-gate' ),
					'sanitize_callback' => 'iworks_iworks_license_gate_sanitize_base_currency',
					'default'           => 'PLN',
					'since'             => '1.2.0',
					'options'           => is_admin() ? iworks_iworks_license_gate_currencies_options() : array(),
				),
				array(
					'name'              => 'rates_extra_currencies',
					'type'              => 'serialize',
					'th'                => __( 'Additional currencies', 'iworks-license-gate' ),
					'description'       => __( 'Extra currencies added to the base currency and fetched from the Frankfurter API. Maximum 10.', 'iworks-license-gate' ),
					'callback'          => 'iworks_iworks_license_gate_extra_currencies_field',
					'sanitize_callback' => 'iworks_iworks_license_gate_sanitize_currencies',
					'default'           => '',
					'since'             => '1.2.0',
				),
				array(
					'type'  => 'info',
					'value' => is_admin() ? iworks_iworks_license_gate_rates_info( 'full' ) : '',
					'since' => '1.2.0',
				),
			)
		),

		'metaboxes'  => apply_filters( 'iworks-license-gate/etc/config/metaboxes', array() ),

		'pages'      => apply_filters( 'iworks-license-gate/etc/config/pages', array() ),
	);

	return $options;
}
