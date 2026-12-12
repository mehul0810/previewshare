<?php
/**
 * Read authoritative preview link rows for the admin inventory.
 *
 * @package PreviewShare
 */

namespace PreviewShare\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keep counts, ordered pages and cursor snapshots in the same post domain.
 *
 * @internal
 */
final class LinkInventoryQuery {
	/**
	 * Select only detail records for this inventory.
	 *
	 * @param string $prefix Authoritative link detail metadata prefix.
	 */
	public function __construct( private string $prefix ) {}

	/**
	 * Read a page and its change detector in a single database snapshot.
	 *
	 * @param int      $limit Page size including the extra continuation row.
	 * @param int|null $before Exclusive metadata ID bound.
	 * @return list<array<string,mixed>>|null
	 */
	public function cursor_page( int $limit, ?int $before ): ?array {
		global $wpdb;
		// Keep the portable integer sums for SQLite and unknown database drop-ins.
		[ $revisions, $markers ] = PostMetaRow::inventory_revision_sums( 'wpdb' === get_class( $wpdb ) );
		[ $page, $page_args ]    = $this->keyset( $limit, $before );
		$source                  = $this->summary_source() . $this->metadata_ceiling();

		return $this->read(
			"SELECT inventory.total, inventory.max_id, inventory.id_sum, inventory.revision_sums, link_page.meta_id, link_page.post_id, link_page.meta_key, link_page.meta_value
			FROM (
				SELECT COUNT(*) AS total, COALESCE(MAX(pm.meta_id), 0) AS max_id,
					COALESCE(SUM(pm.meta_id %% 1000000007), 0) AS id_sum, $revisions AS revision_sums
				$source
			) inventory
			LEFT JOIN ($page) link_page ON 1 = 1
			ORDER BY link_page.meta_id DESC",
			array_merge( $markers, $this->parameters(), $page_args )
		);
	}

	/**
	 * Read a bounded batch for PHP status classification of unusual records.
	 *
	 * @param int $limit Batch size.
	 * @param int $before Exclusive metadata ID bound.
	 * @return list<array<string,mixed>>|null
	 */
	public function batch( int $limit, int $before ): ?array {
		return $this->read( ...$this->keyset( $limit, $before ) );
	}

	/**
	 * Check whether SQL can classify every link. On a failed probe use PHP.
	 *
	 * @return bool
	 */
	public function needs_status_scan(): bool {
		[ $canonical, $args ] = PostMetaRow::canonical_status_record_clause();
		$source               = $this->summary_source();
		return [] !== $this->read(
			"SELECT pm.meta_id $source AND NOT COALESCE(($canonical), 0) LIMIT 1",
			array_merge( $this->parameters(), $args )
		);
	}

	/**
	 * Count matching links without fetching their payloads.
	 *
	 * @param string|null $status Optional status for canonical records.
	 * @param int         $now Reference time shared with the matching page.
	 * @return int|null Null on read failure.
	 */
	public function count( ?string $status = null, int $now = 0 ): ?int {
		[ $filter, $args ] = $this->filter( $status, $now );
		$source            = $this->summary_source();
		$rows              = $this->read( "SELECT COUNT(*) AS total $source$filter", $args );
		if ( null === $rows || 1 !== count( $rows ) || ! is_numeric( $rows[0]['total'] ?? null ) ) {
			return null;
		}
		return max( 0, (int) $rows[0]['total'] );
	}

	/**
	 * Read an offset page for the existing REST and Abilities interfaces.
	 *
	 * @param int         $limit Page size.
	 * @param int         $offset Number of matching rows to skip.
	 * @param string|null $status Optional status for canonical records.
	 * @param int         $now Reference time shared with the matching count.
	 * @return list<array<string,mixed>>|null
	 */
	public function page( int $limit, int $offset, ?string $status = null, int $now = 0 ): ?array {
		[ $filter, $args ] = $this->filter( $status, $now );
		$source            = $this->page_source();
		return $this->read(
			"SELECT pm.post_id, pm.meta_key, pm.meta_value $source$filter ORDER BY pm.meta_id DESC LIMIT %d OFFSET %d",
			array_merge( $args, [ $limit, max( 0, $offset ) ] )
		);
	}

	/**
	 * Build a descending page without skipping any rows after a deletion.
	 *
	 * @param int      $limit Number of rows to read.
	 * @param int|null $before Exclusive metadata ID bound.
	 * @return array{string,list<string|int>}
	 */
	private function keyset( int $limit, ?int $before ): array {
		$source = $this->page_source();
		$args   = $this->parameters();
		if ( null !== $before ) {
			$source .= ' AND pm.meta_id < %d';
			$args[]  = $before;
		} else {
			$source .= $this->metadata_ceiling();
		}
		$args[] = $limit;
		return [
			"SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value $source ORDER BY pm.meta_id DESC LIMIT %d",
			$args,
		];
	}

	/**
	 * Give MySQL a primary-key range for both the summary and first page.
	 * This can avoid sorting the page or fetching many rows via the post ID
	 * index. The inclusive maximum comes from this statement's snapshot.
	 * Only matching link IDs contribute to the cursor.
	 *
	 * @return string
	 */
	private function metadata_ceiling(): string {
		global $wpdb;
		return 'wpdb' === get_class( $wpdb )
			? " AND pm.meta_id <= (SELECT MAX(meta_id) FROM {$wpdb->postmeta})"
			: '';
	}

	/**
	 * Let the optimizer choose the join order when every matching row is needed.
	 *
	 * @return string
	 */
	private function summary_source(): string {
		global $wpdb;
		return "FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key LIKE %s AND p.post_type <> %s";
	}

	/**
	 * Let MySQL walk metadata in descending ID order and stop at the limit.
	 * A posts-first join can sort every link before applying the limit.
	 * An absent owner yields NULL and is excluded just like the summary join.
	 *
	 * @return string
	 */
	private function page_source(): string {
		global $wpdb;
		return "FROM {$wpdb->postmeta} pm WHERE pm.meta_key LIKE %s
			AND (SELECT p.post_type FROM {$wpdb->posts} p WHERE p.ID = pm.post_id) <> %s";
	}

	/**
	 * Bind the same detail prefix and excluded post type for both query shapes.
	 *
	 * @return list<string>
	 */
	private function parameters(): array {
		global $wpdb;
		return [ $wpdb->esc_like( $this->prefix ) . '%', 'revision' ];
	}

	/**
	 * Build the same status predicate for page and count.
	 *
	 * @param string|null $status Optional link status.
	 * @param int         $now Reference timestamp.
	 * @return array{string,list<string|int>}
	 */
	private function filter( ?string $status, int $now ): array {
		if ( null === $status ) {
			return [ '', $this->parameters() ];
		}
		[ $clause, $args ] = PostMetaRow::status_clause( $status, $now );
		return [ " AND ($clause)", array_merge( $this->parameters(), $args ) ];
	}

	/**
	 * Reject aborted queries even if the adapter retains a previous result.
	 *
	 * @param string           $template Internal SQL with positional placeholders.
	 * @param list<string|int> $args Values to bind.
	 * @return list<array<string,mixed>>|null Null on failure, an empty list on no matches.
	 */
	private function read( string $template, array $args ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only fixed internal templates are used. All values are bound here.
		$sql = $wpdb->prepare( $template, ...$args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current authoritative rows and check the actual query result.
		$count = $wpdb->query( $sql );
		$rows  = $wpdb->last_result ?? null;
		if ( false === $count || ! is_array( $rows ) || count( $rows ) !== $count || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return array_map( static fn( $row ): array => (array) $row, $rows );
	}
}
