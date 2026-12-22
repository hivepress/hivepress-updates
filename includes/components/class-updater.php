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
			return $this->products;
		}

		// Get license key.
		$license_key = $this->get_license_key();

		// Get cache key.
		$cache_key = 'products_' . md5( $license_key );

		// Get cached products.
		$products = hivepress()->cache->get_cache( $cache_key );

		if ( is_null( $products ) ) {
			$products = [];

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

			if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) !== 429 ) {
				$response = json_decode( wp_remote_retrieve_body( $response ), true );

				if ( is_array( $response ) && isset( $response['data'] ) ) {
					$products = array_filter(
						(array) $response['data'],
						function ( $product ) {
							return isset( $product['download_url'] );
						}
					);
				}

				// Cache products.
				hivepress()->cache->set_cache( $cache_key, null, $products, HOUR_IN_SECONDS );
			}
		}

		$this->products = $products;

		return $products;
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
