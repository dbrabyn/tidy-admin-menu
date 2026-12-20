<?php
/**
 * Menu Manager Class
 *
 * Handles admin menu ordering, hiding, and separator management.
 *
 * @package Tidy_Admin_Menu
 * @since 1.0.0
 */

namespace Tidy_Admin_Menu;

defined( 'ABSPATH' ) || exit;

/**
 * Menu_Manager class.
 */
class Menu_Manager {

	/**
	 * Cached menu order.
	 *
	 * @var array|null
	 */
	private $menu_order = null;

	/**
	 * Cached hidden items.
	 *
	 * @var array|null
	 */
	private $hidden_items = null;

	/**
	 * Cached hidden submenu items.
	 *
	 * @var array|null
	 */
	private $hidden_submenus = null;

	/**
	 * Separators this plugin added to $menu on this request.
	 *
	 * @var string[]
	 */
	private static $added_separators = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		// The network and user admin have their own menus, which a site's
		// configuration doesn't describe.
		if ( is_network_admin() || is_user_admin() ) {
			return;
		}

		// Enable custom menu order only if user has configured one.
		add_filter( 'custom_menu_order', array( $this, 'should_use_custom_order' ) );

		// Apply custom menu order.
		add_filter( 'menu_order', array( $this, 'apply_menu_order' ), 999 );

		// Register custom separators.
		add_action( 'admin_menu', array( $this, 'register_separators' ), 998 );

		// Hide menu items.
		add_action( 'admin_menu', array( $this, 'hide_menu_items' ), 999 );

		// Hide submenu items.
		add_action( 'admin_menu', array( $this, 'hide_submenu_items' ), 999 );

		// Add Show All toggle to admin menu.
		add_action( 'adminmenu', array( $this, 'render_show_all_toggle' ) );

		// Enqueue toggle script on all admin pages.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_toggle_assets' ) );

		// Add separator styles.
		add_action( 'admin_head', array( $this, 'separator_styles' ) );
	}

	/**
	 * Check if custom menu order should be used.
	 *
	 * Only returns true if the user has actually configured a menu order.
	 *
	 * @return bool Whether to use custom menu order.
	 */
	public function should_use_custom_order() {
		$order = $this->get_menu_order();
		return ! empty( $order );
	}

	/**
	 * Get menu order from options based on settings.
	 *
	 * @return array Menu order array.
	 */
	public function get_menu_order() {
		$this->load_config();
		return $this->menu_order;
	}

	/**
	 * Get hidden items from options based on settings.
	 *
	 * @return array Hidden items array.
	 */
	public function get_hidden_items() {
		$this->load_config();
		return $this->hidden_items;
	}

	/**
	 * Get hidden submenu items from options based on settings.
	 *
	 * @return array Associative array of parent_slug => array of hidden submenu slugs.
	 */
	public function get_hidden_submenus() {
		$this->load_config();
		return $this->hidden_submenus;
	}

	/**
	 * Load the configuration that applies to the current user, once per request.
	 */
	private function load_config() {
		if ( null !== $this->menu_order ) {
			return;
		}

		$apply_to = self::get_apply_to();
		$role     = 'role' === $apply_to ? (string) self::get_user_primary_role() : '';
		$config   = self::get_config( $apply_to, $role );

		$this->menu_order      = $config['order'];
		$this->hidden_items    = $config['hidden'];
		$this->hidden_submenus = $config['hidden_submenus'];
	}

	/**
	 * Get who the settings apply to.
	 *
	 * @return string 'all', 'user' or 'role'.
	 */
	public static function get_apply_to() {
		$settings = get_option( 'tidy_admin_menu_settings', array() );
		return isset( $settings['apply_to'] ) ? $settings['apply_to'] : 'all';
	}

	/**
	 * Read a stored configuration.
	 *
	 * The sidebar, the settings page and the export all read through here, so
	 * they can't disagree about what applies. A role without its own
	 * configuration uses the "All users" one.
	 *
	 * @param string $apply_to 'all', 'user' or 'role'.
	 * @param string $role     Role slug, for role mode.
	 * @return array Array with 'order', 'hidden' and 'hidden_submenus' keys.
	 */
	public static function get_config( $apply_to, $role = '' ) {
		$role_config = 'role' === $apply_to && '' !== $role ? get_option( 'tidy_admin_menu_role_' . $role, array() ) : array();
		$config      = array();

		foreach ( array( 'order', 'hidden', 'hidden_submenus' ) as $key ) {
			if ( 'user' === $apply_to ) {
				// On multisite this prefers the value for the current site and
				// falls back to the network-wide one older versions saved.
				$value = get_user_option( 'tidy_admin_menu_' . $key, get_current_user_id() );
			} elseif ( isset( $role_config[ $key ] ) ) {
				$value = $role_config[ $key ];
			} else {
				$value = get_option( 'tidy_admin_menu_' . $key, array() );
			}
			$config[ $key ] = is_array( $value ) ? $value : array();
		}

		return $config;
	}

	/**
	 * Store a configuration.
	 *
	 * @param string $apply_to 'all', 'user' or 'role'.
	 * @param string $role     Role slug, for role mode.
	 * @param array  $config   Array with 'order', 'hidden' and 'hidden_submenus' keys.
	 */
	public static function save_config( $apply_to, $role, $config ) {
		if ( 'role' === $apply_to && '' !== $role ) {
			update_option( 'tidy_admin_menu_role_' . $role, $config, false );
			return;
		}

		foreach ( array( 'order', 'hidden', 'hidden_submenus' ) as $key ) {
			if ( 'user' === $apply_to ) {
				// User meta is shared by every site in a network, so save per site there.
				update_user_option( get_current_user_id(), 'tidy_admin_menu_' . $key, $config[ $key ], ! is_multisite() );
			} else {
				update_option( 'tidy_admin_menu_' . $key, $config[ $key ], false );
			}
		}
	}

	/**
	 * Reset a configuration to the WordPress default menu.
	 *
	 * @param string $apply_to 'all', 'user' or 'role'.
	 * @param string $role     Role slug, for role mode.
	 */
	public static function reset_config( $apply_to, $role = '' ) {
		// Saving an empty configuration rather than deleting it: a role would
		// otherwise go back to the "All users" menu, and a multisite user to
		// the network-wide menu older versions saved.
		self::save_config(
			$apply_to,
			$role,
			array(
				'order'           => array(),
				'hidden'          => array(),
				'hidden_submenus' => array(),
			)
		);
	}

	/**
	 * Normalize a menu slug for comparison.
	 *
	 * WordPress registers some slugs with HTML entities
	 * ("edit-tags.php?taxonomy=x&amp;post_type=y"), but the browser sends them
	 * back decoded. Customizer slugs also carry a return URL that changes with
	 * every page, so that argument is dropped. The others stay, because they
	 * tell Customize, Header and Background apart.
	 *
	 * @param string $slug Menu slug.
	 * @return string Normalized slug.
	 */
	public static function normalize_slug( $slug ) {
		$slug = html_entity_decode( (string) $slug, ENT_QUOTES, 'UTF-8' );

		if ( preg_match( '/^customize\.php(\?|$)/', $slug ) ) {
			wp_parse_str( (string) wp_parse_url( $slug, PHP_URL_QUERY ), $args );
			unset( $args['return'] );
			$slug = 'customize.php' . ( $args ? '?' . http_build_query( $args, '', '&' ) : '' );
		}

		return $slug;
	}

	/**
	 * Whether this plugin added the given separator to the current menu.
	 *
	 * @param string $slug Separator slug.
	 * @return bool
	 */
	public static function is_added_separator( $slug ) {
		return in_array( $slug, self::$added_separators, true );
	}

	/**
	 * Apply custom menu order.
	 *
	 * WordPress's menu_order filter only receives core menu items by default.
	 * Plugin-added menu items (via add_menu_page) are NOT in this array.
	 * We need to build a complete order from the global $menu array.
	 *
	 * @param array $menu_order Default menu order (often incomplete).
	 * @return array Modified menu order.
	 */
	public function apply_menu_order( $menu_order ) {
		global $menu;

		$custom_order = $this->get_menu_order();

		if ( empty( $custom_order ) ) {
			return $menu_order;
		}

		// Build complete menu order from the global $menu array.
		// This ensures we include ALL menu items, not just core ones.
		$complete_menu_order = array();
		if ( is_array( $menu ) ) {
			// Sort by key (position) to get current order.
			$sorted_menu = $menu;
			ksort( $sorted_menu );
			foreach ( $sorted_menu as $item ) {
				if ( isset( $item[2] ) && '' !== $item[2] ) {
					$complete_menu_order[] = $item[2];
				}
			}
		}

		// Start with custom order.
		$new_order = array();

		// Track which items from the complete menu we've processed.
		$processed = array();

		// Add items from custom order that exist in the menu.
		// WordPress sorts by the raw slug, so return that, not the normalized one.
		$raw_slugs = array();
		foreach ( $complete_menu_order as $item ) {
			$raw_slugs[ self::normalize_slug( $item ) ] = $item;
		}
		foreach ( $custom_order as $item ) {
			$key = self::normalize_slug( $item );
			if ( isset( $raw_slugs[ $key ] ) ) {
				$item = $raw_slugs[ $key ];
			} elseif ( strpos( $item, 'separator' ) !== 0 ) {
				continue;
			}
			if ( ! isset( $processed[ $item ] ) ) {
				$new_order[]        = $item;
				$processed[ $item ] = true;
			}
		}

		// Add remaining items that weren't in custom order.
		// These retain their original relative order from the menu.
		foreach ( $complete_menu_order as $item ) {
			if ( ! isset( $processed[ $item ] ) ) {
				$new_order[]        = $item;
				$processed[ $item ] = true;
			}
		}

		return $new_order;
	}

	/**
	 * Register custom separators and reorder menu.
	 *
	 * WordPress only has separator1 and separator2 by default.
	 * We need to add custom separators AND reposition items in $menu.
	 */
	public function register_separators() {
		global $menu;

		$custom_order = $this->get_menu_order();

		if ( empty( $custom_order ) || ! is_array( $menu ) ) {
			return;
		}

		// Find all separator references in the order.
		$separators_needed = array();
		foreach ( $custom_order as $item ) {
			if ( preg_match( '/^separator(\d+)$/', $item, $matches ) ) {
				$num = (int) $matches[1];
				if ( $num > 2 ) { // separator1 and separator2 exist by default.
					$separators_needed[] = $item;
				}
			}
		}

		// Register any custom separators that don't exist.
		foreach ( $separators_needed as $separator ) {
			$exists = false;
			foreach ( $menu as $menu_item ) {
				if ( isset( $menu_item[2] ) && $menu_item[2] === $separator ) {
					$exists = true;
					break;
				}
			}

			if ( ! $exists ) {
				// Add separator at a high position temporarily.
				$position        = 500 + (int) filter_var( $separator, FILTER_SANITIZE_NUMBER_INT );
				$menu[ $position ] = array( '', 'read', $separator, '', 'wp-menu-separator' );

				self::$added_separators[] = $separator;
			}
		}

		// Rebuild menu array with correct positions based on custom order.
		$new_menu     = array();
		$position     = 1;
		$menu_by_slug = array();

		// Index menu items by slug for quick lookup. Two plugins can register the
		// same slug, so each slug holds a list.
		// Items with empty slugs (e.g., ACF options pages without menu_slug) can't
		// be ordered, but must stay in the menu, so keep them with the remaining items.
		// Preserve original position for items not in custom order.
		$unslugged = array();
		foreach ( $menu as $key => $item ) {
			if ( isset( $item[2] ) && '' !== $item[2] ) {
				$menu_by_slug[ self::normalize_slug( $item[2] ) ][] = array(
					'item'              => $item,
					'original_position' => $key,
				);
			} else {
				$unslugged[] = array(
					'item'              => $item,
					'original_position' => $key,
				);
			}
		}

		// Add items from custom order first.
		foreach ( $custom_order as $slug ) {
			$slug = self::normalize_slug( $slug );
			if ( isset( $menu_by_slug[ $slug ] ) ) {
				foreach ( $menu_by_slug[ $slug ] as $data ) {
					$new_menu[ $position ] = $data['item'];
					$position++;
				}
				unset( $menu_by_slug[ $slug ] );
			}
		}

		// Sort remaining items by their original position before adding.
		$remaining = array_merge( $unslugged, ...array_values( $menu_by_slug ) );
		usort(
			$remaining,
			function ( $a, $b ) {
				// Positions can be decimal strings like "26.5", which subtraction would truncate.
				return (float) $a['original_position'] <=> (float) $b['original_position'];
			}
		);

		// Add remaining items that weren't in custom order, preserving their relative order.
		foreach ( $remaining as $data ) {
			$new_menu[ $position ] = $data['item'];
			$position++;
		}

		// Replace global menu.
		$menu = $new_menu;
	}

	/**
	 * Hide menu items based on settings.
	 */
	public function hide_menu_items() {
		global $menu;

		$hidden = $this->get_hidden_items();

		if ( empty( $hidden ) || ! is_array( $menu ) ) {
			return;
		}

		$hidden = array_map( array( __CLASS__, 'normalize_slug' ), $hidden );

		// Check for Show All toggle via cookie/session (client-side handles this).
		// The actual hiding is done via CSS when Show All is not active.
		// We add a data attribute to hidden items for CSS targeting.
		foreach ( $menu as $key => $item ) {
			// Skip items with empty slugs.
			if ( ! isset( $item[2] ) || '' === $item[2] ) {
				continue;
			}
			if ( in_array( self::normalize_slug( $item[2] ), $hidden, true ) ) {
				// Add a class to mark as hidden by Tidy Admin Menu.
				if ( ! isset( $menu[ $key ][4] ) ) {
					$menu[ $key ][4] = '';
				}
				$menu[ $key ][4] .= ' tidy-hidden-item';
			}
		}
	}

	/**
	 * Hide submenu items based on settings.
	 *
	 * Items get a CSS class and stay in $submenu. WordPress uses $submenu to
	 * work out a plugin page's parent, so removing an item makes its page
	 * unreachable. It also links a parent to its first submenu item, so removing
	 * that one would repoint the parent (e.g. Posts to Add New).
	 */
	public function hide_submenu_items() {
		global $submenu;

		if ( ! is_array( $submenu ) ) {
			return;
		}

		$settings = get_option( 'tidy_admin_menu_settings', array() );

		// Build a lookup of parent slug => submenu slug => true.
		$hidden = array();
		foreach ( self::get_quick_hides() as $option => $quick_hide ) {
			if ( ! empty( $settings[ $option ] ) ) {
				$hidden[ $quick_hide['parent'] ][ $quick_hide['submenu'] ] = true;
			}
		}
		foreach ( $this->get_hidden_submenus() as $parent_slug => $submenu_slugs ) {
			foreach ( (array) $submenu_slugs as $submenu_slug ) {
				$hidden[ self::normalize_slug( $parent_slug ) ][ self::normalize_slug( $submenu_slug ) ] = true;
			}
		}

		if ( empty( $hidden ) ) {
			return;
		}

		foreach ( $submenu as $parent_slug => $submenu_items ) {
			$parent_key = self::normalize_slug( $parent_slug );
			if ( ! isset( $hidden[ $parent_key ] ) ) {
				continue;
			}

			foreach ( $submenu_items as $key => $item ) {
				if ( isset( $item[2] ) && isset( $hidden[ $parent_key ][ self::normalize_slug( $item[2] ) ] ) ) {
					$submenu[ $parent_slug ][ $key ][4] = trim( ( isset( $item[4] ) ? $item[4] : '' ) . ' tidy-hidden-submenu' );
				}
			}
		}
	}

	/**
	 * Get the submenu items behind the "Quick access" options.
	 *
	 * Block themes move both file editors to the Tools menu.
	 *
	 * @return array Associative array of option name => array with 'parent' and 'submenu' slugs.
	 */
	public static function get_quick_hides() {
		$is_block_theme = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();

		return array(
			'hide_theme_editor'    => array(
				'parent'  => $is_block_theme ? 'tools.php' : 'themes.php',
				'submenu' => 'theme-editor.php',
			),
			'hide_plugin_editor'   => array(
				'parent'  => $is_block_theme ? 'tools.php' : 'plugins.php',
				'submenu' => 'plugin-editor.php',
			),
			'hide_available_tools' => array(
				'parent'  => 'tools.php',
				'submenu' => 'tools.php',
			),
			'hide_privacy'         => array(
				'parent'  => 'options-general.php',
				'submenu' => 'options-privacy.php',
			),
			'hide_customize'       => array(
				'parent'  => 'themes.php',
				'submenu' => 'customize.php',
			),
		);
	}

	/**
	 * Render the Show All toggle button in admin menu.
	 *
	 * Uses JavaScript to append to the menu since the adminmenu hook
	 * fires after the menu element closes.
	 */
	public function render_show_all_toggle() {
		$hidden = $this->get_hidden_items();

		// Only show toggle if there are hidden items.
		if ( empty( $hidden ) ) {
			return;
		}

		$button_label = __( 'Show hidden menu items', 'tidy-admin-menu' );
		$text_more    = __( 'More menu', 'tidy-admin-menu' );
		$text_less    = __( 'Less menu', 'tidy-admin-menu' );

		?>
		<script>
		(function() {
			var adminMenu = document.getElementById('adminmenu');
			if (adminMenu) {
				var li = document.createElement('li');
				li.id = 'tidy-show-all-toggle';
				li.className = 'tidy-show-all-wrapper';
				li.innerHTML = '<button type="button" class="tidy-show-all-btn" aria-pressed="false" aria-label="<?php echo esc_attr( $button_label ); ?>" data-text-more="<?php echo esc_attr( $text_more ); ?>" data-text-less="<?php echo esc_attr( $text_less ); ?>">' +
					'<span class="tidy-toggle-icon">+</span>' +
					'<span class="tidy-toggle-text"><?php echo esc_html( $text_more ); ?></span>' +
					'</button>';
				adminMenu.appendChild(li);
			}
		})();
		</script>
		<?php
	}

	/**
	 * Output inline styles for admin menu separators, hidden items, and collapse menu.
	 *
	 * Critical styles are inlined here to ensure they load on all admin pages,
	 * including plugin pages (e.g., MailPoet) that may not process wp_enqueue_scripts.
	 */
	public function separator_styles() {
		$settings           = get_option( 'tidy_admin_menu_settings', array() );
		$hide_collapse_menu = ! empty( $settings['hide_collapse_menu'] );
		$hidden             = $this->get_hidden_items();
		?>
		<style>
		#adminmenu li.wp-menu-separator {
			padding: 0;
			margin: 6px 0;
		}
		#adminmenu div.separator {
			height: 1px;
			padding: 0;
			border-top: 1px solid #555;
		}
		#adminmenu .wp-submenu li.tidy-hidden-submenu {
			display: none !important;
		}
		<?php if ( $hide_collapse_menu ) : ?>
		#collapse-menu {
			display: none !important;
		}
		<?php endif; ?>
		<?php if ( ! empty( $hidden ) ) : ?>
		/* Critical: Hide menu items - inlined to work on all admin pages */
		#adminmenu li.tidy-hidden-item {
			display: none !important;
		}
		#adminmenu li.tidy-hidden-item.current,
		#adminmenu li.tidy-hidden-item.wp-has-current-submenu {
			display: block !important;
		}
		/* Show All toggle - critical styles */
		#adminmenu .tidy-show-all-wrapper {
			background: #1d2327;
			border-top: 1px solid #3c434a;
			padding: 0;
			margin: 0;
		}
		#adminmenu .tidy-show-all-wrapper .tidy-show-all-btn {
			display: flex;
			align-items: center;
			justify-content: start;
			gap: 8px;
			width: 100%;
			padding: 12px 10px;
			background: transparent;
			border: none;
			color: #a7aaad;
			font-size: 13px;
			cursor: pointer;
		}
		#adminmenu .tidy-show-all-wrapper .tidy-show-all-btn:hover {
			background: #2c3338;
			color: #fff;
		}
		#adminmenu .tidy-show-all-wrapper .tidy-show-all-btn .tidy-toggle-icon {
			font-size: 18px;
			font-weight: bold;
			line-height: 1;
		}
		.folded #adminmenu .tidy-show-all-wrapper .tidy-toggle-text {
			display: none;
		}
		.folded #adminmenu .tidy-show-all-wrapper .tidy-show-all-btn {
			justify-content: center;
			padding: 12px 6px;
		}
		/* Show All active state */
		body.tidy-show-all-active #adminmenu li.tidy-hidden-item {
			display: block !important;
			opacity: 0.85;
		}
		body.tidy-show-all-active #adminmenu li.tidy-hidden-item > a {
			font-style: italic;
			border-left: 3px solid #d63638 !important;
		}
		#adminmenu .tidy-show-all-wrapper .tidy-show-all-btn[aria-pressed="true"] {
			background: #2271b1;
			color: #fff;
		}
		<?php endif; ?>
		</style>
		<?php
	}

	/**
	 * Enqueue assets for the Show All toggle.
	 */
	public function enqueue_toggle_assets() {
		$hidden = $this->get_hidden_items();

		// Only load if there are hidden items.
		if ( empty( $hidden ) ) {
			return;
		}

		wp_enqueue_style(
			'tidy-admin-menu-toggle',
			TIDY_ADMIN_MENU_URL . 'admin/css/toggle.css',
			array(),
			TIDY_ADMIN_MENU_VERSION
		);

		wp_enqueue_script(
			'tidy-admin-menu-toggle',
			TIDY_ADMIN_MENU_URL . 'admin/js/toggle.js',
			array(),
			TIDY_ADMIN_MENU_VERSION,
			true
		);
	}

	/**
	 * Get menu items that have empty slugs and cannot be managed.
	 *
	 * @return array Array of menu item titles that have empty slugs.
	 */
	public static function get_unmanageable_menu_items() {
		global $menu;

		$unmanageable = array();

		if ( ! is_array( $menu ) ) {
			return $unmanageable;
		}

		foreach ( $menu as $item ) {
			// Skip completely empty items and separators.
			if ( empty( $item[0] ) && empty( $item[2] ) ) {
				continue;
			}

			$slug  = isset( $item[2] ) ? $item[2] : '';
			$title = isset( $item[0] ) ? $item[0] : '';
			$class = isset( $item[4] ) ? $item[4] : '';

			// Skip separators.
			if ( strpos( $class, 'wp-menu-separator' ) !== false ) {
				continue;
			}

			// Check for empty slug with a title (actual menu item, not separator).
			if ( '' === $slug && '' !== $title ) {
				// Clean up the title for display.
				$title = preg_replace( '/[\s\xC2\xA0]?<span[^>]*>.*?<\/span>/su', '', $title );
				$title = preg_replace( '/<br\s*\/?>/i', ' ', $title );
				$title = wp_strip_all_tags( $title );
				$title = trim( $title );

				if ( '' !== $title ) {
					$unmanageable[] = $title;
				}
			}
		}

		return $unmanageable;
	}

	/**
	 * Get all current menu items for the settings page.
	 *
	 * @param string $for_role Optional. Filter items by what this role can access.
	 * @return array Menu items with slug, title, and icon.
	 */
	public static function get_all_menu_items( $for_role = '' ) {
		global $menu;

		$items = array();

		if ( ! is_array( $menu ) ) {
			return $items;
		}

		// Get role capabilities if filtering by role.
		$role_caps = array();
		if ( ! empty( $for_role ) ) {
			$role_obj = get_role( $for_role );
			if ( $role_obj ) {
				$role_caps = array_keys( array_filter( $role_obj->capabilities ) );
			}
		}

		foreach ( $menu as $position => $item ) {
			// Skip empty items.
			if ( empty( $item[0] ) && empty( $item[2] ) ) {
				continue;
			}

			$slug       = isset( $item[2] ) ? $item[2] : '';
			$title      = isset( $item[0] ) ? $item[0] : '';
			$capability = isset( $item[1] ) ? $item[1] : '';

			// Skip items with empty slugs (e.g., ACF options pages without menu_slug).
			// These items can't be reliably reordered since they have no identifier.
			if ( '' === $slug ) {
				continue;
			}

			// Filter by role capability if specified.
			if ( ! empty( $for_role ) && ! empty( $capability ) ) {
				// Check if role has this capability.
				if ( ! in_array( $capability, $role_caps, true ) ) {
					continue;
				}
			}

			// Remove notification bubbles (e.g., "Comments 5" -> "Comments").
			// Match optional space (regular or non-breaking) before span tags.
			$title = preg_replace( '/[\s\xC2\xA0]?<span[^>]*>.*?<\/span>/su', '', $title );
			// Replace <br> tags with spaces before stripping (ACF options pages use <br> in menu titles).
			$title = preg_replace( '/<br\s*\/?>/i', ' ', $title );
			$title = wp_strip_all_tags( $title );
			$title = trim( $title );
			$icon  = isset( $item[6] ) ? $item[6] : '';
			$class = isset( $item[4] ) ? $item[4] : '';

			// Check if it's a separator.
			$is_separator = strpos( $class, 'wp-menu-separator' ) !== false;

			$slug = self::normalize_slug( $slug );

			// Items that share a slug can only be ordered and hidden together,
			// so list them as one.
			if ( isset( $items[ $slug ] ) ) {
				$items[ $slug ]['title'] = self::join_titles( $items[ $slug ]['title'], $title );
				continue;
			}

			$items[ $slug ] = array(
				'slug'         => $slug,
				'title'        => $title,
				'icon'         => $icon,
				'position'     => $position,
				'is_separator' => $is_separator,
			);
		}

		return array_values( $items );
	}

	/**
	 * Join the titles of menu items that share a slug.
	 *
	 * @param string $titles Titles so far.
	 * @param string $title  Title to add.
	 * @return string Joined titles, without repeats.
	 */
	private static function join_titles( $titles, $title ) {
		return implode( ' / ', array_unique( array_filter( array_merge( explode( ' / ', $titles ), array( $title ) ) ) ) );
	}

	/**
	 * Get all current submenu items for the settings page.
	 *
	 * @param string $for_role Optional. Filter items by what this role can access.
	 * @return array Associative array of parent_slug => array of submenu items.
	 */
	public static function get_all_submenu_items( $for_role = '' ) {
		global $submenu;

		$items = array();

		if ( ! is_array( $submenu ) ) {
			return $items;
		}

		// Get role capabilities if filtering by role.
		$role_caps = array();
		if ( ! empty( $for_role ) ) {
			$role_obj = get_role( $for_role );
			if ( $role_obj ) {
				$role_caps = array_keys( array_filter( $role_obj->capabilities ) );
			}
		}

		foreach ( $submenu as $parent => $submenu_items ) {
			foreach ( $submenu_items as $submenu_item ) {
				$title      = isset( $submenu_item[0] ) ? $submenu_item[0] : '';
				$capability = isset( $submenu_item[1] ) ? $submenu_item[1] : '';
				$slug       = isset( $submenu_item[2] ) ? $submenu_item[2] : '';

				if ( empty( $slug ) ) {
					continue;
				}

				// Filter by role capability if specified.
				if ( ! empty( $for_role ) && ! empty( $capability ) ) {
					if ( ! in_array( $capability, $role_caps, true ) ) {
						continue;
					}
				}

				$slug       = self::normalize_slug( $slug );
				$parent_key = self::normalize_slug( $parent );

				// Clean title (remove notification bubbles and HTML).
				$title = preg_replace( '/[\s\xC2\xA0]?<span[^>]*>.*?<\/span>/su', '', $title );
				$title = preg_replace( '/<br\s*\/?>/i', ' ', $title );
				$title = wp_strip_all_tags( $title );
				$title = trim( $title );

				if ( empty( $title ) ) {
					continue;
				}

				if ( isset( $items[ $parent_key ][ $slug ] ) ) {
					$items[ $parent_key ][ $slug ]['title'] = self::join_titles( $items[ $parent_key ][ $slug ]['title'], $title );
					continue;
				}

				$items[ $parent_key ][ $slug ] = array(
					'slug'       => $slug,
					'title'      => $title,
					'capability' => $capability,
				);
			}
		}

		return array_map( 'array_values', $items );
	}

	/**
	 * Get the current user's primary (highest-privilege) role.
	 *
	 * For users with multiple roles, returns the role with the most capabilities.
	 *
	 * @return string|null Role slug or null if no roles.
	 */
	public static function get_user_primary_role() {
		$user = wp_get_current_user();

		if ( ! $user->exists() || empty( $user->roles ) ) {
			return null;
		}

		$roles = $user->roles;

		// If only one role, return it.
		if ( count( $roles ) === 1 ) {
			return reset( $roles );
		}

		// Sort by capability count (highest = most privileged).
		$role_caps = array();
		foreach ( $roles as $role_slug ) {
			$role_obj = get_role( $role_slug );
			$role_caps[ $role_slug ] = $role_obj ? count( array_filter( $role_obj->capabilities ) ) : 0;
		}

		arsort( $role_caps );
		return array_key_first( $role_caps );
	}

	/**
	 * Get all roles that have admin menu access.
	 *
	 * Returns roles that have the 'read' capability, which is required
	 * to access the WordPress admin area. Sorted by capability count (highest first).
	 *
	 * @return array Associative array of role_slug => role_name.
	 */
	public static function get_configurable_roles() {
		$all_roles    = wp_roles()->roles;
		$configurable = array();

		// Build array with capability counts for sorting.
		$role_data = array();
		foreach ( $all_roles as $role_slug => $role_info ) {
			// Check if role can access admin (has 'read' capability).
			if ( ! empty( $role_info['capabilities']['read'] ) ) {
				$role_data[ $role_slug ] = array(
					'name'      => translate_user_role( $role_info['name'] ),
					'cap_count' => count( array_filter( $role_info['capabilities'] ) ),
				);
			}
		}

		// Sort by capability count (highest first).
		uasort(
			$role_data,
			function ( $a, $b ) {
				return $b['cap_count'] - $a['cap_count'];
			}
		);

		// Extract just the names.
		foreach ( $role_data as $role_slug => $data ) {
			$configurable[ $role_slug ] = $data['name'];
		}

		return $configurable;
	}

	/**
	 * Get standard WordPress roles for the role tabs UI.
	 *
	 * Returns the 5 standard WP roles in order of privilege, with info about
	 * whether each role has users and can access admin.
	 *
	 * @return array Array of role data with slug, name, has_users, and can_admin keys.
	 */
	public static function get_standard_roles_for_tabs() {
		static $result = null;

		// Called twice per settings page load (enqueue and render).
		if ( null !== $result ) {
			return $result;
		}

		// Standard WordPress roles in order of privilege.
		$standard_roles = array(
			'administrator' => __( 'Administrator', 'tidy-admin-menu' ),
			'editor'        => __( 'Editor', 'tidy-admin-menu' ),
			'author'        => __( 'Author', 'tidy-admin-menu' ),
			'contributor'   => __( 'Contributor', 'tidy-admin-menu' ),
			'subscriber'    => __( 'Subscriber', 'tidy-admin-menu' ),
		);

		$all_roles = wp_roles()->roles;
		$result    = array();

		foreach ( $standard_roles as $role_slug => $role_name ) {
			// Check if role exists and can access admin.
			$can_admin = false;
			if ( isset( $all_roles[ $role_slug ] ) ) {
				$can_admin = ! empty( $all_roles[ $role_slug ]['capabilities']['read'] );
			}

			// Only need to know whether one user exists, so fetch at most one ID.
			$has_users = (bool) get_users(
				array(
					'role'        => $role_slug,
					'fields'      => 'ID',
					'number'      => 1,
					'count_total' => false,
				)
			);

			$result[ $role_slug ] = array(
				'slug'      => $role_slug,
				'name'      => $role_name,
				'has_users' => $has_users,
				'can_admin' => $can_admin,
			);
		}

		return $result;
	}
}
