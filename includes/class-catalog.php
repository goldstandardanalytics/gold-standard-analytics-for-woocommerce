<?php
/**
 * Catalog synchronization and validation.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Catalog {
	private $api;
	private $logger;

	public function __construct( API_Client $api, Logger $logger ) {
		$this->api    = $api;
		$this->logger = $logger;
	}

	/**
	 * Fetch every cursor page and persist a normalized, non-autoloaded cache.
	 */
	public function sync() {
		$items    = array();
		$cursor   = '';
		$revision = '';

		for ( $page = 0; $page < 20; $page++ ) {
			$result = $this->api->get_catalog_page( $cursor );
			if ( ! is_array( $result ) || ! isset( $result['items'] ) || ! is_array( $result['items'] ) ) {
				throw new API_Exception( esc_html__( 'The catalog response was incomplete.', 'gold-standard-analytics-for-woocommerce' ), 'INVALID_CATALOG' );
			}
			if ( isset( $result['catalogRevision'] ) ) {
				$revision = sanitize_text_field( (string) $result['catalogRevision'] );
			}
			foreach ( $result['items'] as $item ) {
				if ( is_array( $item ) && isset( $item['kind'], $item['id'] ) ) {
					$items[] = $this->sanitize_item( $item );
				}
			}
			if ( empty( $result['hasMore'] ) ) {
				break;
			}
			$next = isset( $result['nextCursor'] ) ? (string) $result['nextCursor'] : '';
			if ( '' === $next || hash_equals( $cursor, $next ) ) {
				throw new API_Exception( esc_html__( 'The catalog cursor did not advance.', 'gold-standard-analytics-for-woocommerce' ), 'INVALID_CATALOG' );
			}
			$cursor = $next;
		}

		$cache = array(
			'revision'  => $revision,
			'synced_at' => gmdate( 'c' ),
			'items'     => $items,
		);
		Options::set_catalog_cache( $cache );
		$this->logger->info( 'Catalog synchronized.', array( 'status' => 'success' ) );
		return $cache;
	}

	public function cache() {
		return Options::catalog_cache();
	}

	public function items( $kind = '' ) {
		$cache = $this->cache();
		$items = isset( $cache['items'] ) && is_array( $cache['items'] ) ? $cache['items'] : array();
		if ( '' === $kind ) {
			return $items;
		}
		return array_values(
			array_filter(
				$items,
				static function ( $item ) use ( $kind ) {
					return is_array( $item ) && isset( $item['kind'] ) && $kind === $item['kind'];
				}
			)
		);
	}

	public function categories() {
		return $this->items( 'category' );
	}

	public function compounds() {
		return $this->items( 'compound' );
	}

	public function tests() {
		return $this->items( 'test' );
	}

	public function validate_config( $config ) {
		if ( ! is_array( $config ) || empty( $config['category_id'] ) || empty( $config['compound_name'] ) ) {
			return new \WP_Error( 'goldstan_incomplete_product_config', __( 'Choose a category and compound.', 'gold-standard-analytics-for-woocommerce' ) );
		}
		$category_id   = (string) $config['category_id'];
		$compound_name = (string) $config['compound_name'];
		$category      = $this->find( 'category', $category_id, 'id' );
		$compound      = $this->find( 'compound', $compound_name, 'name' );
		if ( ! $category || ! $compound || ! isset( $compound['categoryId'] ) || $category_id !== (string) $compound['categoryId'] ) {
			return new \WP_Error( 'goldstan_invalid_product_mapping', __( 'The selected compound does not belong to the selected category.', 'gold-standard-analytics-for-woocommerce' ) );
		}

		$valid_tests = array();
		foreach ( isset( $config['test_ids'] ) && is_array( $config['test_ids'] ) ? $config['test_ids'] : array() as $test_id ) {
			$test = $this->find( 'test', (string) $test_id, 'id' );
			if ( ! $test || ! $this->test_applies( $test, $category_id, $compound ) ) {
				return new \WP_Error( 'goldstan_invalid_test_mapping', sprintf( /* translators: %s: test ID */ __( 'Test %s does not apply to this product.', 'gold-standard-analytics-for-woocommerce' ), sanitize_text_field( (string) $test_id ) ) );
			}
			$valid_tests[] = (string) $test_id;
		}
		$config['test_ids'] = array_values( array_unique( $valid_tests ) );
		return $config;
	}

	public function applicable_tests( $category_id, $compound_name ) {
		$compound = $this->find( 'compound', (string) $compound_name, 'name' );
		if ( ! $compound ) {
			return array();
		}
		return array_values(
			array_filter(
				$this->tests(),
				function ( $test ) use ( $category_id, $compound ) {
					return $this->test_applies( $test, (string) $category_id, $compound );
				}
			)
		);
	}

	private function find( $kind, $value, $field ) {
		foreach ( $this->items( $kind ) as $item ) {
			if ( isset( $item[ $field ] ) && (string) $item[ $field ] === (string) $value ) {
				return $item;
			}
		}
		return null;
	}

	private function test_applies( $test, $category_id, $compound ) {
		$category_ids = isset( $test['categoryIds'] ) && is_array( $test['categoryIds'] ) ? $test['categoryIds'] : array();
		if ( $category_ids && ! in_array( $category_id, $category_ids, true ) ) {
			return false;
		}
		$name             = isset( $compound['name'] ) ? (string) $compound['name'] : '';
		$family           = isset( $compound['family'] ) ? (string) $compound['family'] : '';
		$include          = isset( $test['includeCompounds'] ) && is_array( $test['includeCompounds'] ) ? $test['includeCompounds'] : array();
		$exclude          = isset( $test['excludeCompounds'] ) && is_array( $test['excludeCompounds'] ) ? $test['excludeCompounds'] : array();
		$include_families = isset( $test['includeFamilies'] ) && is_array( $test['includeFamilies'] ) ? $test['includeFamilies'] : array();
		$exclude_families = isset( $test['excludeFamilies'] ) && is_array( $test['excludeFamilies'] ) ? $test['excludeFamilies'] : array();
		if ( $include && ! in_array( $name, $include, true ) ) {
			return false;
		}
		if ( in_array( $name, $exclude, true ) ) {
			return false;
		}
		if ( $include_families && ! in_array( $family, $include_families, true ) ) {
			return false;
		}
		return ! in_array( $family, $exclude_families, true );
	}

	private function sanitize_item( $item ) {
		$clean = array();
		foreach ( $item as $key => $value ) {
			$key = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $key );
			if ( '' === $key ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$clean[ $key ] = array_map(
					static function ( $entry ) {
						return is_scalar( $entry ) || null === $entry ? $entry : '';
					},
					$value
				);
			} elseif ( is_string( $value ) ) {
				$clean[ $key ] = sanitize_text_field( $value );
			} elseif ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}
}
