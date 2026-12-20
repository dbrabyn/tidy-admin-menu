<?php
/**
 * AJAX Handler Class
 *
 * Handles all AJAX requests for the plugin.
 *
 * @package Tidy_Admin_Menu
 * @since 1.0.0
 */

namespace Tidy_Admin_Menu;

defined( 'ABSPATH' ) || exit;

/**
 * Ajax_Handler class.
 */
class Ajax_Handler {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'wp_ajax_tidy_save_all_settings', array( $this, 'save_all_settings' ) );
		add_action( 'wp_ajax_tidy_save_settings', array( $this, 'save_settings' ) );
		add_action( 'wp_ajax_tidy_reset_menu', array( $this, 'reset_menu' ) );
		add_action( 'wp_ajax_tidy_export_config', array( $this, 'export_config' ) );
		add_action( 'wp_ajax_tidy_import_config', array( $this, 'import_config' ) );
	}

	/**
	 * Verify nonce and capability.
	 *
	 * @return bool True if valid, sends JSON error and dies if not.
	 */
	private function verify_request() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'tidy_admin_menu_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'tidy-admin-menu' ) ) );
		}

		// Verify capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'tidy-admin-menu' ) ) );
		}

		return true;
	}

	/**
	 * Sanitize menu slug.
	 *
	 * @param string $slug Raw slug.
	 * @return string Sanitized slug.
	 */
	private function sanitize_menu_slug( $slug ) {
		// Callers pass already-unslashed data, so don't unslash again.
		if ( ! is_scalar( $slug ) ) {
			return '';
		}

		// Menu slugs can contain special characters like ? and =, and
		// percent-encoded sequences like %2F. sanitize_text_field() strips
		// the latter, so the saved slug would never match the menu again.
		$slug = wp_check_invalid_utf8( (string) $slug );
		$slug = wp_strip_all_tags( $slug );
		$slug = preg_replace( '/[\r\n\t ]+/', ' ', $slug );
		return trim( $slug );
	}

	/**
	 * Sanitize a list of menu slugs.
	 *
	 * @param array $slugs Raw slugs.
	 * @return array Sanitized slugs, without empty ones.
	 */
	private function sanitize_slug_list( $slugs ) {
		return array_values( array_filter( array_map( array( $this, 'sanitize_menu_slug' ), $slugs ) ) );
	}

	/**
	 * Sanitize hidden submenus.
	 *
	 * @param mixed $raw Decoded, unslashed data.
	 * @return array Sanitized associative array of parent_slug => array of submenu slugs.
	 */
	private function sanitize_hidden_submenus( $raw ) {
		$sanitized = array();

		if ( ! is_array( $raw ) ) {
			return $sanitized;
		}

		foreach ( $raw as $parent_slug => $submenu_slugs ) {
			$parent_slug = $this->sanitize_menu_slug( $parent_slug );
			if ( empty( $parent_slug ) || ! is_array( $submenu_slugs ) ) {
				continue;
			}

			$submenu_slugs = $this->sanitize_slug_list( $submenu_slugs );
			if ( ! empty( $submenu_slugs ) ) {
				$sanitized[ $parent_slug ] = $submenu_slugs;
			}
		}

		return $sanitized;
	}

	/**
	 * Get the role being edited from the request. Sends a JSON error if it isn't valid.
	 *
	 * @return string Role slug.
	 */
	private function get_posted_role() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$role = isset( $_POST['role'] ) ? sanitize_text_field( wp_unslash( $_POST['role'] ) ) : '';
		$this->require_role( $role );
		return $role;
	}

	/**
	 * Send a JSON error unless the role exists and can access the admin.
	 *
	 * @param string $role Role slug.
	 */
	private function require_role( $role ) {
		$configurable_roles = Menu_Manager::get_configurable_roles();
		if ( empty( $role ) || ! isset( $configurable_roles[ $role ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid role specified.', 'tidy-admin-menu' ) ) );
		}
	}

	/**
	 * Save all settings (order and hidden) in one request.
	 */
	public function save_all_settings() {
		$this->verify_request();

		// Get and sanitize menu order.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(), sanitized per-item below.
		$order = isset( $_POST['order'] ) ? wp_unslash( $_POST['order'] ) : array();

		if ( ! is_array( $order ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid data format.', 'tidy-admin-menu' ) ) );
		}

		// Get and sanitize hidden items.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(), sanitized per-item below.
		$hidden = isset( $_POST['hidden'] ) ? wp_unslash( $_POST['hidden'] ) : array();

		if ( ! is_array( $hidden ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid data format.', 'tidy-admin-menu' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(), JSON decoded and sanitized per-item below.
		$hidden_submenus = isset( $_POST['hidden_submenus'] ) ? wp_unslash( $_POST['hidden_submenus'] ) : '';

		$apply_to = Menu_Manager::get_apply_to();

		Menu_Manager::save_config(
			$apply_to,
			'role' === $apply_to ? $this->get_posted_role() : '',
			array(
				'order'           => $this->sanitize_slug_list( $order ),
				'hidden'          => $this->sanitize_slug_list( $hidden ),
				'hidden_submenus' => $this->sanitize_hidden_submenus( is_string( $hidden_submenus ) ? json_decode( $hidden_submenus, true ) : array() ),
			)
		);

		// Save extra options (global settings, not per-role/user).
		$settings = get_option( 'tidy_admin_menu_settings', array() );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$settings['hide_collapse_menu'] = isset( $_POST['hide_collapse_menu'] ) && 'true' === $_POST['hide_collapse_menu'];
		$settings['hide_theme_editor']    = isset( $_POST['hide_theme_editor'] ) && 'true' === $_POST['hide_theme_editor'];
		$settings['hide_plugin_editor']   = isset( $_POST['hide_plugin_editor'] ) && 'true' === $_POST['hide_plugin_editor'];
		$settings['hide_available_tools'] = isset( $_POST['hide_available_tools'] ) && 'true' === $_POST['hide_available_tools'];
		$settings['hide_privacy']         = isset( $_POST['hide_privacy'] ) && 'true' === $_POST['hide_privacy'];
		$settings['hide_customize']       = isset( $_POST['hide_customize'] ) && 'true' === $_POST['hide_customize'];
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		update_option( 'tidy_admin_menu_settings', $settings, true );

		wp_send_json_success( array( 'message' => __( 'Settings saved.', 'tidy-admin-menu' ) ) );
	}

	/**
	 * Save general settings.
	 */
	public function save_settings() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$apply_to = isset( $_POST['apply_to'] ) ? sanitize_text_field( wp_unslash( $_POST['apply_to'] ) ) : 'all';

		// Validate apply_to value.
		if ( ! in_array( $apply_to, array( 'all', 'user', 'role' ), true ) ) {
			$apply_to = 'all';
		}

		// Merge with existing settings to preserve extra options.
		$settings             = get_option( 'tidy_admin_menu_settings', array() );
		$settings['apply_to'] = $apply_to;

		update_option( 'tidy_admin_menu_settings', $settings, true ); // Autoload settings.

		wp_send_json_success( array( 'message' => __( 'Settings saved.', 'tidy-admin-menu' ) ) );
	}

	/**
	 * Reset menu to default.
	 */
	public function reset_menu() {
		$this->verify_request();

		$apply_to = Menu_Manager::get_apply_to();
		Menu_Manager::reset_config( $apply_to, 'role' === $apply_to ? $this->get_posted_role() : '' );

		wp_send_json_success( array( 'message' => __( 'Menu reset to default.', 'tidy-admin-menu' ) ) );
	}

	/**
	 * Export configuration.
	 */
	public function export_config() {
		$this->verify_request();

		$settings = get_option( 'tidy_admin_menu_settings', array() );
		$apply_to = isset( $settings['apply_to'] ) ? $settings['apply_to'] : 'all';

		// Get the role being exported (if in role mode).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$export_role = isset( $_POST['role'] ) ? sanitize_text_field( wp_unslash( $_POST['role'] ) ) : '';

		$config = array_merge(
			array(
				'version'  => TIDY_ADMIN_MENU_VERSION,
				'settings' => $settings,
			),
			Menu_Manager::get_config( $apply_to, $export_role )
		);

		// Include role in export if applicable.
		if ( 'role' === $apply_to && ! empty( $export_role ) ) {
			$config['role'] = $export_role;
		}

		wp_send_json_success( $config );
	}

	/**
	 * Import configuration.
	 */
	public function import_config() {
		$this->verify_request();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in verify_request(), JSON decoded and sanitized below.
		$config = isset( $_POST['config'] ) ? wp_unslash( $_POST['config'] ) : '';

		if ( empty( $config ) ) {
			wp_send_json_error( array( 'message' => __( 'No configuration data provided.', 'tidy-admin-menu' ) ) );
		}

		// Decode JSON.
		$data = json_decode( $config, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			wp_send_json_error( array( 'message' => __( 'Invalid JSON format.', 'tidy-admin-menu' ) ) );
		}

		// Validate structure.
		if ( ! isset( $data['order'] ) || ! isset( $data['hidden'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid configuration format.', 'tidy-admin-menu' ) ) );
		}

		$config = array(
			'order'           => $this->sanitize_slug_list( (array) $data['order'] ),
			'hidden'          => $this->sanitize_slug_list( (array) $data['hidden'] ),
			// Optional, older exports may not have this.
			'hidden_submenus' => $this->sanitize_hidden_submenus( isset( $data['hidden_submenus'] ) ? $data['hidden_submenus'] : array() ),
		);

		$apply_to = Menu_Manager::get_apply_to();

		// In role mode, any file is imported into the role being edited and the
		// global settings stay as they are.
		if ( 'role' === $apply_to ) {
			$role = $this->get_posted_role();
			Menu_Manager::save_config( 'role', $role, $config );
			wp_send_json_success(
				array(
					'message' => __( 'Configuration imported successfully.', 'tidy-admin-menu' ),
					'role'    => $role,
				)
			);
		}

		$role         = '';
		$has_settings = isset( $data['settings'] ) && is_array( $data['settings'] );

		// The import switches to the mode in the file, so the configuration has
		// to go where that mode reads it.
		if ( $has_settings ) {
			$apply_to = isset( $data['settings']['apply_to'] ) ? $data['settings']['apply_to'] : 'all';
			if ( ! in_array( $apply_to, array( 'all', 'user', 'role' ), true ) ) {
				$apply_to = 'all';
			}

			// Without a role, the file holds the "All users" menu that roles fall back to.
			if ( 'role' === $apply_to && isset( $data['role'] ) ) {
				$role = is_string( $data['role'] ) ? sanitize_text_field( $data['role'] ) : '';
				$this->require_role( $role );
			}
		}

		Menu_Manager::save_config( $apply_to, $role, $config );

		if ( $has_settings ) {
			// Merge into existing settings so options missing from older exports survive.
			$settings             = get_option( 'tidy_admin_menu_settings', array() );
			$settings['apply_to'] = $apply_to;

			$extra_options = array_merge( array( 'hide_collapse_menu' ), array_keys( Menu_Manager::get_quick_hides() ) );
			foreach ( $extra_options as $key ) {
				if ( isset( $data['settings'][ $key ] ) ) {
					$settings[ $key ] = (bool) $data['settings'][ $key ];
				}
			}

			update_option( 'tidy_admin_menu_settings', $settings, true );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Configuration imported successfully.', 'tidy-admin-menu' ),
				'role'    => $role,
			)
		);
	}
}
