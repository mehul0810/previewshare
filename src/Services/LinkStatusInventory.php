<?php
/**
 * Correct status filtering for older or unusual stored link records.
 *
 * @package PreviewShare
 */

namespace PreviewShare\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keep status filtering consistent with normalized link records.
 *
 * @internal
 */
final class LinkStatusInventory {
	/**
	 * Use the ordinary SQL status query only when every record has a known layout.
	 * Otherwise scan in bounded batches using the existing PHP formatter and status logic.
	 *
	 * @param string   $prefix Detail meta key prefix.
	 * @param string   $status Requested status.
	 * @param int      $per_page Page size.
	 * @param int      $offset Starting item offset.
	 * @param callable $format Converts raw detail rows to inventory items.
	 * @return array{items:array<int,array<string,mixed>>,total:int}|\WP_Error|null Null means the fast SQL path is safe.
	 */
	public static function fallback_if_needed( string $prefix, string $status, int $per_page, int $offset, callable $format ) {
		$query = new LinkInventoryQuery( $prefix );
		if ( ! $query->needs_status_scan() ) {
			return null;
		}

		$items  = [];
		$total  = 0;
		$before = PHP_INT_MAX;
		do {
			$rows = $query->batch( 200, $before );
			if ( null === $rows ) {
				return new \WP_Error( 'previewshare_inventory_unavailable', __( 'Preview links could not be loaded. Please try again.', 'previewshare' ), [ 'status' => 503 ] );
			}
			if ( empty( $rows ) ) {
				break;
			}
			$row_count = count( $rows );
			$last      = end( $rows );
			$before    = (int) $last['meta_id'];
			foreach ( $format( $rows ) as $item ) {
				if ( ( $item['status'] ?? '' ) !== $status ) {
					continue;
				}
				if ( $total >= $offset && count( $items ) < $per_page ) {
					$items[] = $item;
				}
				++$total;
			}
		} while ( 200 === $row_count && $before > 0 );

		return [
			'items' => $items,
			'total' => $total,
		];
	}
}
