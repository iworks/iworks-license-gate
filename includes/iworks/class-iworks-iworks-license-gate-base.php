<?php
/**
 * iWorks iWorks License Gate Base Class
 *
 * This is the base class for the iWorks License Gate, providing
 * common functionality and properties for the plugin.
 *
 * @package    Iworks_License_Gate
 * @subpackage Includes
 * @author     Marcin Pietrzak <marcin@iworks.pl>
 * @copyright  2026-PLUGIN_TILL_YEAR Marcin Pietrzak
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0
 * @version    1.0.0
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prevent multiple class definitions.
 *
 * Ensures that the iworks_iworks_license_gate_base class is only defined once
 * to prevent fatal errors in case the file is loaded multiple times.
 *
 * @since 1.0.0
 */
if ( class_exists( 'iworks_iworks_license_gate_base' ) ) {
	return;
}

/**
 * iWorks iWorks License Gate Base Class.
 *
 * This class provides the foundation for the iWorks License Gate,
 * offering essential properties and methods used throughout the plugin.
 *
 * @package Iworks_License_Gate
 * @since 1.0.0
 */
class iworks_iworks_license_gate_base {

	/**
	 * Developer mode flag.
	 *
	 * Determines whether the plugin is running in developer mode,
	 * which affects asset minification and caching.
	 *
	 * @since 1.0.0
	 * @var   bool $dev Whether developer mode is enabled
	 */
	protected $dev;

	/**
	 * Meta data prefix.
	 *
	 * Prefix used for all post meta keys to avoid conflicts
	 * with other plugins and WordPress core.
	 *
	 * @since 1.0.0
	 * @var   string $meta_prefix Prefix for meta data keys
	 */
	protected $meta_prefix = '_iw';

	/**
	 * Base directory path.
	 *
	 * Absolute path to the plugin's base directory.
	 *
	 * @since 1.0.0
	 * @var   string $base Absolute path to the plugin directory
	 */
	protected $base;

	/**
	 * Directory path.
	 *
	 * Plugin directory path relative to WordPress plugins directory.
	 *
	 * @since 1.0.0
	 * @var   string $dir Plugin directory path
	 */
	protected $dir;

	/**
	 * URL path.
	 *
	 * Full URL to the plugin directory.
	 *
	 * @since 1.0.0
	 * @var   string $url Plugin URL path
	 */
	protected $url;

	/**
	 * Plugin file name.
	 *
	 * Base name of the main plugin file.
	 *
	 * @since 1.0.0
	 * @var   string $plugin_file Name of the plugin file
	 */
	protected $plugin_file;

	/**
	 * Plugin file path.
	 *
	 * Full filesystem path to the main plugin file.
	 *
	 * @since 1.0.0
	 * @var   string $plugin_file_path Full path to the plugin file
	 */
	protected $plugin_file_path;

	/**
	 * Plugin capability.
	 *
	 * Required capability for accessing plugin settings and functionality.
	 *
	 * @since 1.0.0
	 * @var   string $capability Required capability for plugin settings
	 */
	private string $capability = 'manage_options';

	/**
	 * Plugin version.
	 *
	 * Current version of the plugin, used for cache busting and updates.
	 *
	 * @since 1.0.0
	 * @var   string $version Current plugin version
	 */
	protected string $version = 'PLUGIN_VERSION.BUILDTIMESTAMP';

	/**
	 * Includes directory.
	 *
	 * Path to the plugin's includes directory containing additional classes.
	 *
	 * @since 1.0.0
	 * @var   string $includes_directory Path to plugin includes directory
	 */
	protected string $includes_directory;

	/**
	 * Debug mode flag.
	 *
	 * Determines whether debug mode is enabled, affecting error reporting
	 * and development features.
	 *
	 * @since 1.0.0
	 * @var   bool $debug Whether debug mode is enabled
	 */
	protected $debug = false;

	/**
	 * End of line character.
	 *
	 * Character used for line endings in output, useful for debugging
	 * and code formatting.
	 *
	 * @since 1.0.0
	 * @var   string $eol End of line character for output
	 */
	protected string $eol = '';

	/**
	 * iWorks Options Class Object.
	 *
	 * Instance of the options class for managing plugin settings.
	 *
	 * @since 1.0.0
	 * @var   iworks_options $options Instance of the options class
	 */
	protected $options;


	/**
	 * Media option name.
	 *
	 * Option name for storing media data.
	 *
	 * @since 1.0.0
	 * @var   string $option_name_media Option name for media data
	 */
	protected string $option_name_media = '_iworks_license_gate_media';

	/**
	 * Constructor.
	 *
	 * Initializes all necessary properties and sets up the plugin environment
	 * including debug mode, directories, URLs, and WordPress hooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function __construct() {
		// Static settings.
		$this->debug = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || ( defined( 'IWORKS_DEV_MODE' ) && IWORKS_DEV_MODE );
		// Use minimized scripts if not debug.
		$this->dev = $this->debug ? '' : '.min';
		// Add EOL if debug.
		$this->eol = $this->debug ? PHP_EOL : '';
		// Directories and URLs.
		$this->base = __DIR__;
		$this->dir  = basename( dirname( $this->base, 2 ) );
		$this->url  = plugins_url( $this->dir );
		// Plugin ID.
		$this->plugin_file_path = $this->dir . '/iworks-license-gate.php';
		$this->plugin_file      = plugin_basename( $this->plugin_file_path );
		// Plugin includes directory.
		$this->includes_directory = __DIR__ . '/iworks-license-gate';
		// WordPress Hooks.
	}

	/**
	 * Get the plugin version.
	 *
	 * Returns either the current version or a timestamp/file hash in dev mode
	 * for cache busting during development.
	 *
	 * @since 1.0.0
	 *
	 * @param string|null $file Optional file path for hash generation.
	 * @return string Version string or timestamp/hash.
	 */
	public function get_version( $file = null ): string {
		if ( defined( 'IWORKS_DEV_MODE' ) && IWORKS_DEV_MODE ) {
			if ( null !== $file ) {
				$file = dirname( $this->base ) . $file;
				if ( is_file( $file ) ) {
					return md5_file( $file );
				}
			}
			return time();
		}
		return $this->version;
	}

	/**
	 * Generate a meta key name.
	 *
	 * Creates a properly formatted meta key name using the prefix
	 * to avoid conflicts with other plugins.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Base name for the meta key.
	 * @return string Formatted meta key name.
	 */
	protected function get_meta_name( $name ): string {
		return sprintf( '%s_%s', $this->meta_prefix, sanitize_title( $name ) );
	}

	/**
	 * Get the post type.
	 *
	 * Returns the current post type being handled by the plugin.
	 *
	 * @since 1.0.0
	 *
	 * @return string Post type name.
	 */
	public function get_post_type(): string {
		return $this->post_type;
	}

	/**
	 * Get the plugin capability.
	 *
	 * Returns the required capability for plugin settings and functionality.
	 *
	 * @since 1.0.0
	 *
	 * @return string Capability name.
	 */
	public function get_this_capability(): string {
		return $this->capability;
	}

	/**
	 * Generate a slug name.
	 *
	 * Creates a URL-safe slug from the given name by combining
	 * the class name with the provided string.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Input name to convert.
	 * @return string URL-safe slug.
	 */
	private function slug_name( $name ): string {
		return preg_replace( '/[_ ]+/', '-', strtolower( __CLASS__ . '_' . $name ) );
	}

	/**
	 * Get post meta value.
	 *
	 * Retrieves a post meta value using the plugin's meta prefix.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $post_id  Post ID to get meta for.
	 * @param string $meta_key Meta key name.
	 * @return mixed Meta value.
	 */
	public function get_post_meta( $post_id, $meta_key ) {
		return get_post_meta( $post_id, $this->get_meta_name( $meta_key ), true );
	}

	/**
	 * Print table body for post meta fields.
	 *
	 * Generates an HTML table with form inputs for post meta fields.
	 * This method directly outputs HTML content.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $post_id Post ID to display meta for.
	 * @param array $fields  Array of field definitions.
	 * @return void
	 */
	protected function print_table_body( $post_id, $fields ) {
		echo '<table class="widefat striped"><tbody>';
		foreach ( $fields as $name => $data ) {
			$key   = $this->get_meta_name( $name );
			$value = $this->get_post_meta( $post_id, $name );
			// Extra attributes.
			$extra = isset( $data['placeholder'] ) ? sprintf( ' placeholder="%s" ', esc_attr( $data['placeholder'] ) ) : '';
			foreach ( array( 'placeholder', 'style', 'class', 'id' ) as $extra_key ) {
				if ( isset( $data[ $extra_key ] ) ) {
					$extra .= sprintf( ' %s="%s" ', esc_attr( $extra_key ), esc_attr( $data[ $extra_key ] ) );
				}
			}
			// Start row.
			echo '<tr>';
			printf( '<th scope="row" style="width: 130px">%s</th>', esc_html( $data['title'] ) );
			echo '<td>';
			switch ( $data['type'] ) {
				case 'number':
					foreach ( array( 'min', 'max', 'step' ) as $extra_key ) {
						if ( isset( $data[ $extra_key ] ) ) {
							$extra .= sprintf( ' min="%d" ', intval( $data[ $extra_key ] ) );
						}
					}
					printf(
						'<input type="number" name="%s" value="%d" %s />',
						esc_attr( $key ),
						intval( $value ),
						// Data string escaped few lines above.
						$extra // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped earlier in this method
					);
					break;
				case 'date':
					$date = intval( $this->get_post_meta( $post_id, $name ) );
					if ( empty( $date ) ) {
						$date = strtotime( 'now' );
					}
					printf(
						'<input type="text" class="datepicker" name="%s" value="%s" />',
						esc_attr( $this->get_meta_name( $name ) ),
						esc_attr( $date )
					);
					break;
			}
			echo '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Get module file path.
	 *
	 * Constructs and returns the full path to a module file within the vendor directory.
	 *
	 * @since 1.0.0
	 *
	 * @param string $filename Name of the file to locate.
	 * @param string $vendor   Vendor directory name. Default 'iworks'.
	 * @return string|false Full path to the file or false if not found.
	 */
	protected function get_module_file( $filename, $dir = '' ) {
		if ( $dir ) {
			$dir = '/' . trim( $dir, '/' );
		}
		$path = sprintf(
			'%s/%s/assets/templates%s/%s.php',
			WP_PLUGIN_DIR,
			$this->dir,
			$dir,
			$filename
		);
		return realpath( $path );
	}

	/**
	 * Output HTML title.
	 *
	 * Outputs a properly escaped HTML heading element for admin pages.
	 *
	 * @since 1.0.0
	 *
	 * @param string $text Title text to display.
	 * @return void
	 */
	protected function html_title( $text ): void {
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html( $text ) );
	}

	/**
	 * Check option object.
	 *
	 * Ensures the options object is properly initialized and available.
	 * Creates a new instance if one doesn't exist.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	protected function check_option_object(): void {
		if ( is_a( $this->options, 'iworks_options' ) ) {
			return;
		}
		$this->options = iworks_iworks_license_gate_get_options();
	}

	/**
	 * Get a plugin option value.
	 *
	 * Reads the option stored by the iworks_options framework, falling back
	 * to the configured default value from etc/options.php.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Option name (without prefix).
	 * @return mixed Option value or null when not set.
	 */
	public function get_option_value( string $name ) {
		$this->check_option_object();
		$default = $this->options->get_default_value( $name );
		return get_option( IWORKS_IWORKS_LICENSE_GATE_PREFIX . $name, $default );
	}

	/**
	 * Build a friendly HTML email around a plain-text body.
	 *
	 * The body is escaped, URLs in {portal_url}-style placeholders are
	 * turned into links, and the editable footer (email_footer option)
	 * is appended. Used by every email the plugin sends.
	 *
	 * @since 1.0.0
	 *
	 * @param string                $body         Plain-text body with placeholders.
	 * @param array<string, string> $placeholders Placeholder replacements; URL values become links.
	 * @param array<string, string> $url_placeholders Placeholders that should render as links.
	 * @param string[]              $html_placeholders Placeholders whose values are pre-built, trusted HTML.
	 * @param string[]              $code_placeholders Placeholders rendered as a monospace key box.
	 * @return string HTML email content.
	 */
	protected function build_email_html( string $body, array $placeholders = array(), array $url_placeholders = array(), array $html_placeholders = array(), array $code_placeholders = array() ): string {
		$site_name = get_bloginfo( 'name' );
		// Escape first, then inject placeholder values as HTML links.
		$html = nl2br( esc_html( $body ) );
		/**
		 * Bold the first line when it reads like a greeting (short,
		 * no punctuation-heavy content): "Hello!" becomes the visual
		 * headline of the email.
		 */
		if ( preg_match( '/^([^<\n]{1,32})(<br[^>]*>)/', $html, $greeting ) ) {
			$html = '<span style="font-size:19px;font-weight:700;color:#1d2327;">' . $greeting[1] . '</span>' . $greeting[2] . substr( $html, strlen( $greeting[0] ) );
		}
		foreach ( $placeholders as $name => $value ) {
			if ( in_array( $name, $url_placeholders, true ) && esc_url( $value ) ) {
				$html = str_replace(
					esc_html( $name ),
					'<a href="' . esc_url( $value ) . '">' . esc_html( $value ) . '</a>',
					$html
				);
			} elseif ( in_array( $name, $code_placeholders, true ) && '' !== (string) $value ) {
				$html = str_replace(
					esc_html( $name ),
					'<span style="display:block;text-align:center;background:#f0f0f1;padding:.8em;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:15px;letter-spacing:.05em;color:#1d2327;">' . esc_html( $value ) . '</span>',
					$html
				);
			} elseif ( in_array( $name, $html_placeholders, true ) ) {
				$html = str_replace( esc_html( $name ), (string) $value, $html );
			} else {
				$html = str_replace( esc_html( $name ), esc_html( $value ), $html );
			}
		}
		$footer = (string) $this->get_option_value( 'email_footer' );
		if ( '' !== $footer ) {
			$footer = str_replace(
				array( '{site_name}', '{portal_url}', '{email}' ),
				array(
					'<a href="' . esc_url( home_url( '/' ) ) . '" style="color:#757575;">' . esc_html( $site_name ) . '</a>',
					esc_url( (string) ( $placeholders['{portal_url}'] ?? $this->get_portal_url() ) ),
					esc_html( (string) ( $placeholders['{email}'] ?? '' ) ),
				),
				$footer
			);
		}
		/**
		 * Branded header: site logo (custom logo, falling back to the
		 * site icon) next to the site title.
		 */
		$logo_url = '';
		if ( has_custom_logo() ) {
			$logo_url = (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'medium' );
		}
		if ( '' === $logo_url ) {
			$icon_id  = (int) get_option( 'site_icon' );
			$logo_url = $icon_id ? (string) wp_get_attachment_image_url( $icon_id, 'thumbnail' ) : '';
		}
		$header = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto;"><tr>';
		if ( '' !== $logo_url ) {
			$header .= '<td style="padding:0 10px 0 0;vertical-align:middle;"><img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $site_name ) . '" width="44" height="44" style="display:block;border:none;max-height:44px;" /></td>';
		}
		$header .= '<td style="padding:0;vertical-align:middle;"><span style="font-size:24px;font-weight:700;line-height:1.2;color:#1d2327;">' . esc_html( $site_name ) . '</span></td>';
		$header .= '</tr></table>';
		/**
		 * Layout: gray page, white content card, small footer.
		 */
		$out  = '<div style="background:#f0f0f1;padding:40px 16px;font-family:-apple-system,Segoe UI,Roboto,sans-serif;">';
		$out .= '<div style="text-align:center;padding:0 0 28px;">' . $header . '</div>';
		$out .= '<div style="box-sizing:border-box;max-width:560px;margin:0 auto;padding:40px;font-size:15px;line-height:1.7;color:#1e1e1e;background:#ffffff;border:1px solid #e2e4e7;border-radius:8px;">';
		$out .= $html;
		$out .= '</div>';
		if ( '' !== $footer ) {
			$out .= '<div style="max-width:560px;margin:0 auto;padding:16px 8px 0;text-align:center;font-size:12px;line-height:1.5;color:#757575;">' . wp_kses_post( $footer ) . '</div>';
		}
		$out .= '</div>';
		return $out;
	}

	/**
	 * Customer portal URL.
	 *
	 * Returns the permalink of the configured portal page, falling
	 * back to the site home when the page is not set or unpublished.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	protected function get_portal_url(): string {
		$portal_page_id = $this->get_portal_page_id_translated();
		if ( $portal_page_id > 0 && 'publish' === get_post_status( $portal_page_id ) ) {
			$permalink = get_permalink( $portal_page_id );
			if ( $permalink ) {
				return $permalink;
			}
		}
		return home_url( '/' );
	}

	/**
	 * The portal page ID translated into the current language.
	 *
	 * With WPML or Polylang, the page selected in the settings exists
	 * in the default language only; its translations have their own
	 * post IDs. This resolves the stored ID to the translation of the
	 * language currently being served (falling back to the original
	 * when no translation exists or no multilingual plugin is active).
	 *
	 * @since 1.2.0
	 *
	 * @return int Translated portal page ID (or the stored one).
	 */
	protected function get_portal_page_id_translated(): int {
		$portal_page_id = intval( $this->get_option_value( 'portal_page_id' ) );
		if ( $portal_page_id <= 0 ) {
			return $portal_page_id;
		}
		/**
		 * WPML: the wpml_object_id filter returns the translation for
		 * the current language (with fallback to the default language).
		 */
		if ( has_filter( 'wpml_object_id' ) ) {
			$translated = intval( apply_filters( 'wpml_object_id', $portal_page_id, 'page', true ) );
			return $translated > 0 ? $translated : $portal_page_id;
		}
		/**
		 * Polylang.
		 */
		if ( function_exists( 'pll_get_post' ) ) {
			$translated = intval( pll_get_post( $portal_page_id ) );
			return $translated > 0 ? $translated : $portal_page_id;
		}
		return $portal_page_id;
	}

	/**
	 * wp_mail headers declaring an HTML email.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	protected function get_email_headers(): array {
		return array( 'Content-Type: text/html; charset=UTF-8' );
	}

	/**
	 * Log message using Simple History.
	 *
	 * Logs a message using the Simple History plugin if available,
	 * including current user information.
	 *
	 * Read more: https://simple-history.com/docs/logging-api/#using-simpleLogger
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Log message.
	 * @param array  $data    Additional log data.
	 * @param string $level   Log level: 'debug', 'warning', 'notice'. Default 'notice'.
	 * @return void
	 */
	protected function simple_history_logger_helper( $message, $data, $level = 'notice' ): void {
		// Check if Simple History plugin is active.
		if ( ! function_exists( 'SimpleLogger' ) ) {
			return;
		}
		// Add logged in user data to log.
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			$data = wp_parse_args(
				$data,
				array(
					'username'    => $user->display_name ?? $user->user_login,
					'_user_id'    => get_current_user_id(),
					'_user_login' => $user->user_login,
					'_user_email' => $user->user_email,
				)
			);
		}
		// Select level and write log.
		switch ( $level ) {
			case 'debug':
				SimpleLogger()->debug( $message, $data );
				break;
			case 'warning':
				SimpleLogger()->warning( $message, $data );
				break;
			case 'notice':
				SimpleLogger()->notice( $message, $data );
				break;
			default:
				SimpleLogger()->notice( $message, $data );
				break;
		}
	}
	private function get_attachment_data( $attachment_id ) {
		$content_type = explode( '/', get_post_mime_type( $attachment_id ) );
		if ( ! is_array( $content_type ) ) {
			$content_type = array(
				'unknown',
				'unknown',
			);
		}
		return array(
			'id'      => $attachment_id,
			'caption' => wp_get_attachment_caption( $attachment_id ),
			'url'     => wp_get_attachment_url( $attachment_id ),
			'type'    => $content_type[0],
			'subtype' => isset( $content_type[1] ) ? $content_type[1] : '',
			'icon'    => wp_get_attachment_image_src( $attachment_id, 'thumbnail', true )[0],
		);
	}

	protected function get_media_html( $post_id ) {
		$content = '';
		$value   = get_post_meta( $post_id, $this->option_name_media );
		if ( ! empty( $value ) && is_array( $value ) ) {
			$value = array_unique( $value );
			foreach ( $value as $attachment_id ) {
				$data     = $this->get_attachment_data( $attachment_id );
				$content .= sprintf(
					'<p class="iworks-license-gate-url iworks-license-gate-media-url-%s-%s"><a href="%s" rel="alternate">%s</a></p>',
					esc_attr( $data['type'] ),
					esc_attr( $data['subtype'] ),
					esc_attr( $data['url'] ),
					esc_html( empty( $data['caption'] ) ? $data['url'] : $data['caption'] )
				);
			}
		}
		return $content;
	}
}
