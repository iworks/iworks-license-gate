<?php
/*
Plugin Name: iWorks License Gate
Text Domain: iworks-license-gate
Plugin URI: PLUGIN_URI
Description: PLUGIN_TAGLINE
Version: PLUGIN_VERSION
Author: Marcin Pietrzak
Author URI: http://iworks.pl/
License: GPLv3 or later
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Copyright 2026-PLUGIN_TILL_YEAR Marcin Pietrzak (marcin@iworks.pl)

this program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License, version 3, as
published by the Free Software Foundation.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA

 */
defined( 'ABSPATH' ) || exit; // Exit if accessed directly

/**
 * Define static options and constants for the plugin
 */
// Define plugin version constant
define( 'IWORKS_IWORKS_LICENSE_GATE_VERSION', 'PLUGIN_VERSION' );
// Define prefix for all plugin options and functions
define( 'IWORKS_IWORKS_LICENSE_GATE_PREFIX', 'iworks_iworks-license-gate_' );
// Get the base directory path
$iworks_license_gate_base = __DIR__;
// Set vendor directory path (where core classes are located)
$iworks_license_gate_vendor = $iworks_license_gate_base . '/includes';

/**
 * Load the main plugin class if it doesn't exist
 * This is the core class that handles all plugin functionality
 */
if ( ! class_exists( 'iworks_iworks_license_gate' ) ) {
	// Load the main plugin class from the includes directory
	require_once $iworks_license_gate_vendor . '/iworks/class-iworks-iworks-license-gate.php';
}

/**
 * Load configuration options
 * This file contains all plugin configuration settings
 */
require_once $iworks_license_gate_base . '/etc/options.php';

/**
 * Load the options class if it doesn't exist
 * This class handles all plugin options and settings
 */
if ( ! class_exists( 'iworks_options' ) ) {
	// Load the options class from the includes directory
	require_once $iworks_license_gate_vendor . '/iworks/options/options.php';
}

/**
 * Post Type Filters
 * These filters control which custom post types are loaded by the plugin
 * Each filter returns false by default - change to true to enable the post type
 */
// FAQ post type
add_filter( 'iworks-license-gate/load/post-type/faq', '__return_false' );
// Hero post type
add_filter( 'iworks-license-gate/load/post-type/hero', '__return_false' );
// Opinion post type
add_filter( 'iworks-license-gate/load/post-type/opinion', '__return_false' );
// Custom page post type
add_filter( 'iworks-license-gate/load/post-type/page', '__return_false' );
// Person post type
add_filter( 'iworks-license-gate/load/post-type/person', '__return_false' );
// Custom post post type
add_filter( 'iworks-license-gate/load/post-type/post', '__return_false' );
// Project post type
add_filter( 'iworks-license-gate/load/post-type/project', '__return_false' );
// Promo post type
add_filter( 'iworks-license-gate/load/post-type/promo', '__return_false' );
// Publication post type
add_filter( 'iworks-license-gate/load/post-type/publication', '__return_false' );

/**
 * Initialize and get plugin options
 * This function creates and returns the options object
 *
 * @return iworks_options The plugin options object
 */
function iworks_iworks_license_gate_get_options() {
	// Use global variable to store options object
	global $iworks_iworks_license_gate_options;

	// Return existing options object if it exists
	if ( is_object( $iworks_iworks_license_gate_options ) ) {
		return $iworks_iworks_license_gate_options;
	}

	// Create new options object if it doesn't exist
	$iworks_iworks_license_gate_options = new iworks_options();

	// Set the function name for options
	$iworks_iworks_license_gate_options->set_option_function_name( 'iworks_iworks_license_gate_options' );
	// Set the option prefix for all plugin options
	$iworks_iworks_license_gate_options->set_option_prefix( IWORKS_IWORKS_LICENSE_GATE_PREFIX );

	// Set the plugin file name if the method exists
	if ( method_exists( $iworks_iworks_license_gate_options, 'set_plugin' ) ) {
		$iworks_iworks_license_gate_options->set_plugin( basename( __FILE__ ) );
	}

	// Initialize the options
	$iworks_iworks_license_gate_options->options_init();

	// Return the options object
	return $iworks_iworks_license_gate_options;
}

// Initialize the main plugin class
$iworks_iworks_license_gate = new iworks_iworks_license_gate();

/**
 * Register plugin activation and deactivation hooks
 */
// Register activation hook to run when plugin is activated
register_activation_hook( __FILE__, array( $iworks_iworks_license_gate, 'register_activation_hook' ) );
// Register deactivation hook to run when plugin is deactivated
register_deactivation_hook( __FILE__, array( $iworks_iworks_license_gate, 'register_deactivation_hook' ) );
