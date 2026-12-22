<?php
/**
 * Updater component.
 *
 * @package HivePress\Components
 */

namespace HivePress\Components;

use HivePress\Helpers as hp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Updater component class.
 *
 * @class Updater
 */
final class Updater extends Component {

	/**
	 * Purchased products.
	 *
	 * @var array
	 */
	protected $products;

	/**
	 * Class constructor.
	 *
	 * @param array $args Component arguments.
	 */
	public function __construct( $args = [] ) {

		// Add admin notices.
		add_filter( 'hivepress/v1/admin_notices', [ $this, 'add_admin_notices' ] );

		// Check license key.
		if ( ! $this->get_license_key() ) {
			return;
		}

		// Check theme updates.
		add_filter( 'pre_set_site_transient_update_themes', [ $this, 'check_theme_updates' ] );

		// Check plugin updates.
		add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_plugin_updates' ] );

		// Set plugin details.
		add_filter( 'plugins_api', [ $this, 'set_plugin_details' ], 10, 3 );

		// Set theme details.
		add_filter( 'themes_api', [ $this, 'set_theme_details' ], 10, 3 );

		// Alter products.
		add_filter( 'hivepress/v1/components/admin/themes', [ $this, 'alter_products' ] );
		add_filter( 'hivepress/v1/components/admin/extensions', [ $this, 'alter_products' ] );

		parent::__construct( $args );
	}

	/**
	 * Gets license key.
	 *
	 * @return string
	 */
	protected function get_license_key() {
		return implode(
			',',
			array_unique(
				array_filter(
					preg_replace( '/[^a-zA-Z0-9_-]/', '', preg_split( '/[\r\n,]+/', (string) get_option( 'hp_hivepress_license_key' ) ) )
				)
			)
		);
	}

	/**
	 * Gets products.
	 *
	 * @return array
	 */
	protected function get_products() {

		// Check products.
		if ( isset( $this->products ) ) {
			return $this->products ? $this->products : [];
		}

		// Get license key.
		$license_key = $this->get_license_key();

		// Get cache key.
		$cache_key = 'products_' . md5( $license_key );

		// Get cached products.
		$products = hivepress()->cache->get_cache( $cache_key );

		if ( is_null( $products ) ) {
			$products = 0;

			// Get API response.
			$response = wp_remote_get(
				'https://store.hivepress.io/api/v1/products?' . http_build_query(
					[
						'license_key' => $license_key,
					]
				),
				[
					'timeout' => wp_doing_cron() ? 30 : 10,
				]
			);

			if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) < 429 ) {
				$response = json_decode( wp_remote_retrieve_body( $response ), true );

				if ( is_array( $response ) && ! isset( $response['code'] ) ) {
					$products = array_filter(
						(array) hp\get_array_value( $response, 'data' ),
						function ( $product ) {
							return isset( $product['download_url'] );
						}
					);
				}
			}

			// Cache products.
			hivepress()->cache->set_cache( $cache_key, null, $products, is_array( $products ) ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS * 5 );
		}

		$this->products = $products;

		return $products ? $products : [];
	}

	/**
	 * Gets catalog.
	 *
	 * @return array
	 */
	protected function get_catalog() {

		// Get cached catalog.
		$catalog = hivepress()->cache->get_cache( 'catalog' );

		if ( is_null( $catalog ) ) {
			$catalog = [];

			// Get API response.
			$response = json_decode( wp_remote_retrieve_body( wp_remote_get( 'https://store.hivepress.io/api/v1/products', [ 'timeout' => 10 ] ) ), true );

			if ( is_array( $response ) && isset( $response['data'] ) && ! isset( $response['code'] ) ) {
				$catalog = (array) $response['data'];
			}

			// Cache catalog.
			hivepress()->cache->set_cache( 'catalog', null, $catalog, $catalog ? DAY_IN_SECONDS : MINUTE_IN_SECONDS * 5 );
		}

		return $catalog;
	}

	/**
	 * Gets themes.
	 *
	 * @return array
	 */
	protected function get_themes() {
		$themes = [];

		foreach ( $this->get_products() as $product ) {
			if ( 'theme' === $product['type'] ) {

				// Add theme.
				$themes[ $product['slug'] ] = [
					'theme'        => $product['slug'],
					'name'         => $product['name'],
					'new_version'  => $product['version'],
					'requires'     => $product['wp_min_version'],
					'requires_php' => $product['php_version'],
					'url'          => $product['buy_url'],
					'package'      => $product['download_url'],
				];
			}
		}

		return $themes;
	}

	/**
	 * Gets plugins.
	 *
	 * @return array
	 */
	protected function get_plugins() {
		$plugins = [];

		foreach ( $this->get_products() as $product ) {
			if ( 'extension' === $product['type'] && 'bundle' !== $product['slug'] ) {

				// Add plugin.
				$plugins[ $product['slug'] ] = (object) [
					'name'          => $product['name'],
					'slug'          => $product['slug'],
					'version'       => $product['version'],
					'new_version'   => $product['version'],
					'tested'        => $product['wp_max_version'],
					'requires'      => $product['wp_min_version'],
					'requires_php'  => $product['php_version'],
					'id'            => $product['buy_url'],
					'url'           => $product['buy_url'],
					'package'       => $product['download_url'],
					'download_link' => $product['download_url'],
					'plugin'        => $product['slug'] . '/' . $product['slug'] . '.php',
					'author'        => '<a href="https://hivepress.io/" target="_blank">HivePress</a>',
					'banners'       => [],
					'banners_rtl'   => [],
					'compatibility' => (object) [],

					'icons'         => [
						'1x' => $product['image_url'],
						'2x' => $product['image_url'],
					],

					'sections'      => [
						'description' => $product['description'],
					],
				];
			}
		}

		return $plugins;
	}

	/**
	 * Adds admin notices.
	 *
	 * @param array $notices Admin notices.
	 * @return array
	 */
	public function add_admin_notices( $notices ) {

		// Check core notice.
		if ( method_exists( hivepress()->admin, 'get_purchases' ) ) {
			return $notices;
		}

		// Get purchased slugs.
		$slugs = [];

		if ( $this->get_license_key() ) {
			$slugs = array_column( $this->get_products(), 'slug' );

			// Check products.
			if ( ! is_array( $this->products ) ) {
				return $notices;
			}
		}

		// Get unlicensed products.
		$products = array_filter(
			$this->get_catalog(),
			function ( $product ) use ( $slugs ) {
				if ( ! isset( $product['price'] ) || 'bundle' === $product['slug'] || in_array( $product['slug'], $slugs, true ) ) {
					return false;
				}

				if ( 'theme' === $product['type'] ) {
					return wp_get_theme( $product['slug'] )->exists();
				}

				return file_exists( WP_PLUGIN_DIR . '/' . $product['slug'] . '/' . $product['slug'] . '.php' );
			}
		);

		if ( $products ) {

			// Sort products.
			$products = array_merge( wp_list_filter( $products, [ 'type' => 'theme' ] ), wp_list_filter( $products, [ 'type' => 'theme' ], 'NOT' ) );

			$product_names = implode(
				', ',
				array_map(
					function ( $name ) {
						return trim( str_replace( hivepress()->get_name(), '', $name ) );
					},
					array_column( $products, 'name' )
				)
			);

			// Add notice.
			$notices[ 'license_request_' . md5( $product_names ) ] = [
				'type'        => 'warning',
				'dismissible' => true,
				'text'        => sprintf(
					/* translators: 1: settings URL, 2: unlicensed products. */
					hp\sanitize_html( __( 'Please <a href="%1$s">add the license keys</a> for the installed premium HivePress themes and extensions to keep receiving security and feature updates: %2$s.', 'hivepress-updates' ) ),
					esc_url( admin_url( 'admin.php?page=hp_settings&tab=integrations' ) ),
					$product_names
				),
			];
		}

		return $notices;
	}

	/**
	 * Checks theme updates.
	 *
	 * @param object $transient Transient object.
	 * @return object
	 */
	public function check_theme_updates( $transient ) {
		if ( ! empty( $transient->checked ) ) {

			// Get themes.
			$themes = $this->get_themes();

			foreach ( $themes as $theme ) {

				// Get version.
				$version = hp\get_array_value( $transient->checked, $theme['theme'] );

				if ( $version && version_compare( $version, $theme['new_version'], '<' ) ) {

					// Add update.
					$transient->response[ $theme['theme'] ] = $theme;
				} elseif ( $version ) {

					// Add no update.
					$transient->no_update[ $theme['theme'] ] = $theme;
				}
			}
		}

		return $transient;
	}

	/**
	 * Checks plugin updates.
	 *
	 * @param object $transient Transient object.
	 * @return object
	 */
	public function check_plugin_updates( $transient ) {
		if ( ! empty( $transient->checked ) ) {

			// Get plugins.
			$plugins = $this->get_plugins();

			foreach ( $plugins as $plugin ) {

				// Get version.
				$version = hp\get_array_value( $transient->checked, $plugin->plugin );

				if ( $version && version_compare( $version, $plugin->version, '<' ) ) {

					// Add update.
					$transient->response[ $plugin->plugin ] = $plugin;
				} elseif ( $version ) {

					// Add no update.
					$transient->no_update[ $plugin->plugin ] = $plugin;
				}
			}
		}

		return $transient;
	}

	/**
	 * Sets plugin details.
	 *
	 * @param object $response API response.
	 * @param string $action API action.
	 * @param array  $args Request arguments.
	 * @return object
	 */
	public function set_plugin_details( $response, $action, $args ) {
		if ( 'plugin_information' === $action ) {

			// Get plugin.
			$plugin = hp\get_array_value( $this->get_plugins(), $args->slug );

			if ( $plugin ) {

				// Set details.
				$response = $plugin;
			}
		}

		return $response;
	}

	/**
	 * Sets theme details.
	 *
	 * @param object $response API response.
	 * @param string $action API action.
	 * @param object $args Request arguments.
	 * @return object
	 */
	public function set_theme_details( $response, $action, $args ) {
		if ( 'theme_information' === $action ) {

			// Get theme.
			$theme = hp\get_array_value( $this->get_themes(), $args->slug );

			if ( $theme ) {

				// Set details.
				$response = (object) [
					'name'          => $theme['name'],
					'slug'          => $theme['theme'],
					'version'       => $theme['new_version'],
					'download_link' => $theme['package'],
					'preview_url'   => $theme['url'],
					'author'        => 'HivePress',
					'description'   => '',
					'rating'        => 0,
					'num_ratings'   => 0,
				];
			}
		}

		return $response;
	}

	/**
	 * Alters products.
	 *
	 * @param array $products Product details.
	 * @return array
	 */
	public function alter_products( $products ) {

		// Get purchased slugs.
		$slugs = array_column( $this->get_products(), 'slug' );

		foreach ( $products as $index => $product ) {
			if ( in_array( $product['slug'], $slugs, true ) ) {

				// Set purchased flag.
				$products[ $index ]['purchased'] = true;
			}
		}

		return $products;
	}
}
