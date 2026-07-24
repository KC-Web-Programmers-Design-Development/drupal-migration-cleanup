<?php
/**
 * Plugin Name: Drupal Migration Cleanup
 * Description: Step-by-step removal of Drupal migration artifacts — orphaned CPTs, stale meta, and FG redirect migration. Auto-detects what's present; works on both attcnetwork and pttcnetwork.
 * Version: 1.2.0
 * Author: KC Web Programmers
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ── Admin page registration ───────────────────────────────────────────────────

add_action( 'admin_menu', function () {
	add_management_page(
		'Drupal Migration Cleanup',
		'Drupal Cleanup',
		'manage_options',
		'drupal-migration-cleanup',
		'dmc_render_page'
	);
} );

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( $hook === 'tools_page_drupal-migration-cleanup' ) {
		wp_enqueue_script( 'jquery' );
	}
} );

// ── Artifact CPT registry ─────────────────────────────────────────────────────
// Ordered for safe deletion: no-dependency types first, fancy_page (has nav items)
// before file (largest batch). educational_resource last (attc-only).

function dmc_artifact_cpts() {
	return [
		'home_page'            => [ 'reparent_attachments' => false ],
		'video_embed'          => [ 'reparent_attachments' => false ],
		'remote_video'         => [ 'reparent_attachments' => false ],
		'video'                => [ 'reparent_attachments' => true  ],
		'fancy_page'           => [ 'reparent_attachments' => true  ],
		'file'                 => [ 'reparent_attachments' => true  ],
		'educational_resource' => [ 'reparent_attachments' => false ],
	];
}

// ── AJAX registration ─────────────────────────────────────────────────────────

add_action( 'wp_ajax_dmc_preflight',              'dmc_ajax_preflight' );
add_action( 'wp_ajax_dmc_cleanup_cpt',            'dmc_ajax_cleanup_cpt' );
add_action( 'wp_ajax_dmc_cleanup_meta',           'dmc_ajax_cleanup_meta' );
add_action( 'wp_ajax_dmc_cleanup_options',        'dmc_ajax_cleanup_options' );
add_action( 'wp_ajax_dmc_migrate_fg_redirects',   'dmc_ajax_migrate_fg_redirects' );
add_action( 'wp_ajax_dmc_prune_upload_redirects', 'dmc_ajax_prune_upload_redirects' );
add_action( 'wp_ajax_dmc_drop_fg_table',          'dmc_ajax_drop_fg_table' );
add_action( 'wp_ajax_dmc_sample_fg_redirects',    'dmc_ajax_sample_fg_redirects' );
add_action( 'wp_ajax_dmc_sample_rank_math',        'dmc_ajax_sample_rank_math' );
add_action( 'wp_ajax_dmc_migrate_rank_math',       'dmc_ajax_migrate_rank_math' );
add_action( 'wp_ajax_dmc_sample_tdrd',             'dmc_ajax_sample_tdrd' );
add_action( 'wp_ajax_dmc_migrate_tdrd',            'dmc_ajax_migrate_tdrd' );
add_action( 'wp_ajax_dmc_post_cleanup_audit',      'dmc_ajax_post_cleanup_audit' );
add_action( 'wp_ajax_dmc_orphaned_acf',            'dmc_ajax_orphaned_acf' );
add_action( 'wp_ajax_dmc_save_kept_cpts',          'dmc_ajax_save_kept_cpts' );

function dmc_check_auth() {
	check_ajax_referer( 'dmc_nonce', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized', 403 );
}

// ── Helpers ───────────────────────────────────────────────────────────────────

/** Returns CPT slugs the user has marked Keep — excluded from all audits and cleanup. */
function dmc_kept_cpts() {
	return (array) get_option( 'dmc_kept_cpts', [] );
}

/** Like dmc_artifact_cpts() but with kept CPTs removed. Use this in every audit and cleanup step. */
function dmc_active_artifact_cpts() {
	$kept = dmc_kept_cpts();
	return array_filter( dmc_artifact_cpts(), function ( $slug ) use ( $kept ) {
		return ! in_array( $slug, $kept, true );
	}, ARRAY_FILTER_USE_KEY );
}

function dmc_ajax_save_kept_cpts() {
	dmc_check_auth();
	$allowed = array_keys( dmc_artifact_cpts() );
	$kept    = array_values( array_filter(
		array_map( 'sanitize_key', (array) ( $_POST['kept'] ?? [] ) ),
		fn( $s ) => in_array( $s, $allowed, true )
	) );
	update_option( 'dmc_kept_cpts', $kept );
	wp_send_json_success( [ 'kept' => $kept ] );
}

function dmc_table_exists( $table ) {
	global $wpdb;
	return $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" ) === $table;
}

/** Returns the hit-count column name for wp_redirection_items, or null. */
function dmc_ri_hit_col() {
	global $wpdb;
	$ri = $wpdb->prefix . 'redirection_items';
	if ( ! dmc_table_exists( $ri ) ) return null;
	$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$ri}" );
	if ( in_array( 'last_count',   $cols, true ) ) return 'last_count';
	if ( in_array( 'access_count', $cols, true ) ) return 'access_count';
	return null;
}

/**
 * Parses ACF field group post_content and returns artifact CPT slugs referenced in location rules.
 * Handles PHP-serialized (ACF 5) and JSON (ACF 6) formats.
 */
function dmc_acf_group_cpt_refs( $post_content, $artifact_slugs ) {
	if ( ! $post_content ) return [];
	$data = @unserialize( $post_content );
	if ( ! is_array( $data ) ) $data = json_decode( $post_content, true );
	if ( ! is_array( $data ) || empty( $data['location'] ) ) return [];
	$found = [];
	foreach ( $data['location'] as $or_group ) {
		if ( ! is_array( $or_group ) ) continue;
		foreach ( $or_group as $condition ) {
			if ( isset( $condition['param'], $condition['value'] )
				&& $condition['param'] === 'post_type'
				&& in_array( $condition['value'], $artifact_slugs, true ) ) {
				$found[] = $condition['value'];
			}
		}
	}
	return array_values( array_unique( $found ) );
}

/** Returns { from, to } column names for wp_tdrd_redirection, or null if unrecognised. */
function dmc_tdrd_url_cols() {
	global $wpdb;
	$table = $wpdb->prefix . 'tdrd_redirection';
	if ( ! dmc_table_exists( $table ) ) return null;
	$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
	foreach ( [
		[ 'from' => 'from_url',      'to' => 'to_url'      ],
		[ 'from' => 'redirect_from', 'to' => 'redirect_to' ],
		[ 'from' => 'source_url',    'to' => 'target_url'  ],
		[ 'from' => 'old_url',       'to' => 'new_url'     ],
		[ 'from' => 'source',        'to' => 'destination' ],
	] as $pair ) {
		if ( in_array( $pair['from'], $cols, true ) && in_array( $pair['to'], $cols, true ) ) {
			return $pair;
		}
	}
	return null;
}

// ── Pre-flight ────────────────────────────────────────────────────────────────

function dmc_ajax_preflight() {
	dmc_check_auth();
	global $wpdb;

	$cpt_results = [];

	foreach ( dmc_active_artifact_cpts() as $slug => $info ) {
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", $slug )
		);
		if ( $count === 0 ) continue;

		$data = [
			'slug'                => $slug,
			'post_count'          => $count,
			'attachment_children' => 0,
			'nav_menu_items'      => 0,
			'nav_items_list'      => [],
			'content_links'       => 0,
			'content_link_posts'  => [],
			'warnings'            => [],
		];

		// Child attachments
		if ( $info['reparent_attachments'] ) {
			$children = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} child
				 INNER JOIN {$wpdb->posts} parent ON parent.ID = child.post_parent
				 WHERE child.post_type = 'attachment' AND parent.post_type = %s",
				$slug
			) );
			$data['attachment_children'] = $children;
			if ( $children > 0 ) {
				$data['warnings'][] = "{$children} child attachment(s) will be re-parented to root (post_parent = 0) before deletion.";
			}
		}

		// Nav menu items pointing to posts of this type
		$nav = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.meta_value
			 WHERE pm.meta_key = '_menu_item_object_id' AND p.post_type = %s",
			$slug
		) );
		$data['nav_menu_items'] = $nav;
		if ( $nav > 0 ) {
			$data['warnings'][] = "{$nav} nav menu item(s) link to {$slug} posts. Remove from Appearance → Menus before applying to production.";
			$nav_rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT
				    p.ID         AS post_id,
				    p.post_title AS post_title,
				    t.name       AS menu_name
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p             ON p.ID             = pm.meta_value
				 INNER JOIN {$wpdb->posts} menu_item     ON menu_item.ID     = pm.post_id
				 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id   = menu_item.ID
				 INNER JOIN {$wpdb->term_taxonomy} tt    ON tt.term_taxonomy_id = tr.term_taxonomy_id
				 INNER JOIN {$wpdb->terms} t             ON t.term_id        = tt.term_id
				 WHERE pm.meta_key = '_menu_item_object_id'
				   AND p.post_type = %s
				   AND tt.taxonomy = 'nav_menu'
				 ORDER BY t.name, p.post_title
				 LIMIT 200",
				$slug
			) );
			foreach ( $nav_rows as $row ) {
				$data['nav_items_list'][] = [
					'post_id'    => (int) $row->post_id,
					'post_title' => $row->post_title,
					'menu_name'  => $row->menu_name,
					'edit_url'   => admin_url( "post.php?post={$row->post_id}&action=edit" ),
					'view_url'   => (string) get_permalink( $row->post_id ),
				];
			}
		}

		// Published posts with hardcoded links to this CPT's URL path.
		// Searches only for internal WordPress-style links (absolute URL on this
		// domain, or a relative href) to avoid false positives from external
		// services like Vimeo that use /video/ in their own embed URLs.
		$abs_pattern = '%' . $wpdb->esc_like( trailingslashit( get_site_url() ) . $slug . '/' ) . '%';
		$rel_pattern = '%href="/' . $wpdb->esc_like( $slug . '/' ) . '%';
		$links = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts}
			 WHERE post_status = 'publish'
			   AND post_type NOT IN ('attachment','revision','oembed_cache')
			   AND ( post_content LIKE %s OR post_content LIKE %s )",
			$abs_pattern,
			$rel_pattern
		) );
		$data['content_links'] = $links;
		if ( $links > 0 ) {
			$data['warnings'][] = "{$links} published post(s) contain hardcoded /{$slug}/ links. Fix manually on production before deleting.";
			$link_rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT ID, post_title, post_type
				 FROM {$wpdb->posts}
				 WHERE post_status = 'publish'
				   AND post_type NOT IN ('attachment','revision','oembed_cache')
				   AND ( post_content LIKE %s OR post_content LIKE %s )
				 ORDER BY post_title
				 LIMIT 50",
				$abs_pattern,
				$rel_pattern
			) );
			foreach ( $link_rows as $post ) {
				$data['content_link_posts'][] = [
					'id'       => (int) $post->ID,
					'title'    => $post->post_title,
					'type'     => $post->post_type,
					'edit_url' => admin_url( "post.php?post={$post->ID}&action=edit" ),
					'view_url' => (string) get_permalink( $post->ID ),
				];
			}
		}

		$cpt_results[] = $data;
	}

	// Redirect system counts
	$redirects = [];

	$fg_table = $wpdb->prefix . 'fg_redirect';
	$ri_table = $wpdb->prefix . 'redirection_items';

	if ( dmc_table_exists( $fg_table ) ) {
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$fg_table}" );
		$live  = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$fg_table} fgr
			 INNER JOIN {$wpdb->posts} p ON p.ID = fgr.id
			 WHERE p.post_status = 'publish'"
		);
		$already = dmc_table_exists( $ri_table )
			? (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$fg_table} fgr
				 INNER JOIN {$wpdb->posts} p ON p.ID = fgr.id
				 INNER JOIN {$ri_table} ri ON ri.url = fgr.old_url
				 WHERE p.post_status = 'publish'"
			  )
			: 0;
		$redirects['fg'] = [
			'total'      => $total,
			'live'       => $live,
			'dead'       => $total - $live,
			'to_migrate' => $live - $already,
		];
	}

	if ( dmc_table_exists( $ri_table ) ) {
		$hit_col      = dmc_ri_hit_col();
		$total        = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ri_table}" );
		$zero_uploads = $hit_col
			? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ri_table} WHERE {$hit_col} = 0 AND action_data LIKE '%/wp-content/uploads/%'" )
			: 0;
		$redirects['redirection'] = [
			'total'            => $total,
			'zero_hit_uploads' => $zero_uploads,
		];
	}

	$rm_table = $wpdb->prefix . 'rank_math_redirections';
	if ( dmc_table_exists( $rm_table ) ) {
		$redirects['rank_math'] = [
			'total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$rm_table} WHERE status = 'active'" ),
		];
	}

	$tdrd_table = $wpdb->prefix . 'tdrd_redirection';
	if ( dmc_table_exists( $tdrd_table ) ) {
		$redirects['tdrd'] = [
			'total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tdrd_table}" ),
		];
	}

	wp_send_json_success( [ 'cpts' => $cpt_results, 'redirects' => $redirects ] );
}

// ── CPT cleanup ───────────────────────────────────────────────────────────────

function dmc_ajax_cleanup_cpt() {
	dmc_check_auth();
	global $wpdb;

	$slug    = sanitize_key( $_POST['cpt'] ?? '' );
	$allowed = array_keys( dmc_artifact_cpts() );
	if ( ! in_array( $slug, $allowed, true ) ) {
		wp_send_json_error( "Invalid CPT: {$slug}" );
	}
	if ( in_array( $slug, dmc_kept_cpts(), true ) ) {
		wp_send_json_error( "CPT {$slug} is marked Keep — uncheck it in CPT Exclusions before running this step." );
	}

	$info = dmc_artifact_cpts()[ $slug ];
	$log  = [];

	// Re-parent child attachments using a JOIN UPDATE to avoid same-table subquery restriction
	if ( $info['reparent_attachments'] ) {
		$n = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->posts} child
			 INNER JOIN {$wpdb->posts} parent ON parent.ID = child.post_parent
			 SET child.post_parent = 0
			 WHERE child.post_type = 'attachment' AND parent.post_type = %s",
			$slug
		) );
		$log[] = "Re-parented {$n} attachment(s).";
	}

	// Delete term relationships via JOIN
	$tr = $wpdb->query( $wpdb->prepare(
		"DELETE tr FROM {$wpdb->term_relationships} tr
		 INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
		 WHERE p.post_type = %s",
		$slug
	) );
	$log[] = "Deleted {$tr} term relationship(s).";

	// Delete postmeta via JOIN
	$pm = $wpdb->query( $wpdb->prepare(
		"DELETE pm FROM {$wpdb->postmeta} pm
		 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
		 WHERE p.post_type = %s",
		$slug
	) );
	$log[] = "Deleted {$pm} postmeta row(s).";

	// Delete posts
	$posts = $wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->posts} WHERE post_type = %s",
		$slug
	) );
	$log[] = "Deleted {$posts} {$slug} post(s).";

	wp_send_json_success( [ 'log' => $log ] );
}

// ── Meta cleanup ──────────────────────────────────────────────────────────────

function dmc_ajax_cleanup_meta() {
	dmc_check_auth();
	global $wpdb;

	$keys = [ '_fgd2wp_old_node_id', '_fgd2wp_old_media_id', 'product_source_database_id' ];
	$log  = [];

	foreach ( $keys as $key ) {
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", $key )
		);
		if ( $count > 0 ) {
			$wpdb->delete( $wpdb->postmeta, [ 'meta_key' => $key ], [ '%s' ] );
			$log[] = "Deleted {$count} row(s): {$key}.";
		} else {
			$log[] = "{$key}: 0 rows — skipped.";
		}
	}

	wp_send_json_success( [ 'log' => $log ] );
}

// ── Options cleanup ───────────────────────────────────────────────────────────

function dmc_ajax_cleanup_options() {
	dmc_check_auth();
	global $wpdb;

	$count = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->options}
		 WHERE option_name LIKE 'fgd2wp%' OR option_name LIKE 'fgd2wpp%'"
	);
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		 WHERE option_name LIKE 'fgd2wp%' OR option_name LIKE 'fgd2wpp%'"
	);

	wp_send_json_success( [ 'log' => [ "Deleted {$count} fgd2wp* option row(s)." ] ] );
}

// ── Redirect migration ────────────────────────────────────────────────────────

function dmc_ajax_migrate_fg_redirects() {
	dmc_check_auth();
	global $wpdb;

	$fg_table = $wpdb->prefix . 'fg_redirect';
	$ri_table = $wpdb->prefix . 'redirection_items';

	if ( ! dmc_table_exists( $fg_table ) ) wp_send_json_error( 'wp_fg_redirect table not found.' );
	if ( ! dmc_table_exists( $ri_table ) ) wp_send_json_error( 'wp_redirection_items table not found.' );

	// Fetch working rules not already present
	$rows = $wpdb->get_results(
		"SELECT fgr.old_url, fgr.id AS post_id
		 FROM {$fg_table} fgr
		 INNER JOIN {$wpdb->posts} p ON p.ID = fgr.id
		 WHERE p.post_status = 'publish'
		   AND fgr.old_url NOT IN (SELECT url FROM {$ri_table})"
	);

	if ( empty( $rows ) ) {
		wp_send_json_success( [ 'log' => [ 'All working FG redirect rules are already in wp_redirection_items — nothing to migrate.' ] ] );
	}

	// Use first available group, or default to 1
	$group_id = (int) $wpdb->get_var(
		"SELECT id FROM {$wpdb->prefix}redirection_groups ORDER BY id ASC LIMIT 1"
	);
	if ( ! $group_id ) $group_id = 1;

	// Detect hit-count column name
	$hit_col  = dmc_ri_hit_col() ?? 'last_count';

	$inserted = 0;
	$skipped  = 0;

	foreach ( $rows as $row ) {
		$permalink = get_permalink( (int) $row->post_id );
		if ( ! $permalink ) {
			$skipped++;
			continue;
		}

		$result = $wpdb->insert( $ri_table, [
			'url'         => $row->old_url,
			'action_type' => 'url',
			'action_code' => 301,
			'action_data' => wp_parse_url( $permalink, PHP_URL_PATH ),
			'status'      => 'enabled',
			'regex'       => 0,
			'position'    => 0,
			$hit_col      => 0,
			'last_access' => '1970-01-01 00:00:00',
			'group_id'    => $group_id,
			'match_type'  => 'url',
		] );

		$result ? $inserted++ : $skipped++;
	}

	$log = [ "Inserted {$inserted} rule(s) into wp_redirection_items." ];
	if ( $skipped ) {
		$log[] = "Skipped {$skipped} rule(s) — no permalink or insert error.";
	}

	wp_send_json_success( [ 'log' => $log ] );
}

// ── Prune zero-hit upload redirects ──────────────────────────────────────────

function dmc_ajax_prune_upload_redirects() {
	dmc_check_auth();
	global $wpdb;

	$ri_table = $wpdb->prefix . 'redirection_items';
	if ( ! dmc_table_exists( $ri_table ) ) wp_send_json_error( 'wp_redirection_items table not found.' );

	$hit_col = dmc_ri_hit_col();
	if ( ! $hit_col ) wp_send_json_error( 'Cannot determine hit-count column in wp_redirection_items.' );

	$count = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$ri_table}
		 WHERE {$hit_col} = 0 AND action_data LIKE '%/wp-content/uploads/%'"
	);

	if ( $count === 0 ) {
		wp_send_json_success( [ 'log' => [ 'No zero-hit upload redirects found — nothing to prune.' ] ] );
	}

	$wpdb->query(
		"DELETE FROM {$ri_table}
		 WHERE {$hit_col} = 0 AND action_data LIKE '%/wp-content/uploads/%'"
	);

	wp_send_json_success( [ 'log' => [ "Pruned {$count} zero-hit upload redirect(s)." ] ] );
}

// ── Drop FG table ─────────────────────────────────────────────────────────────

function dmc_ajax_drop_fg_table() {
	dmc_check_auth();
	global $wpdb;

	$fg_table = $wpdb->prefix . 'fg_redirect';

	if ( ! dmc_table_exists( $fg_table ) ) {
		wp_send_json_success( [ 'log' => [ 'wp_fg_redirect table does not exist — already removed.' ] ] );
	}

	$wpdb->query( "DROP TABLE IF EXISTS {$fg_table}" );
	wp_send_json_success( [ 'log' => [ 'Dropped wp_fg_redirect table.' ] ] );
}

// ── Sample FG redirects ───────────────────────────────────────────────────────

function dmc_ajax_sample_fg_redirects() {
	dmc_check_auth();
	global $wpdb;

	$fg_table = $wpdb->prefix . 'fg_redirect';
	if ( ! dmc_table_exists( $fg_table ) ) {
		wp_send_json_error( 'wp_fg_redirect table not found.' );
	}

	$rows = $wpdb->get_results(
		"SELECT
		    fgr.old_url,
		    p.ID          AS dest_id,
		    p.post_type   AS dest_type,
		    p.post_status AS dest_status,
		    p.post_title  AS dest_title,
		    p.post_name   AS dest_slug
		 FROM {$fg_table} fgr
		 INNER JOIN {$wpdb->posts} p ON p.ID = fgr.id
		 WHERE p.post_status = 'publish'
		 ORDER BY RAND()
		 LIMIT 20"
	);

	$data = [];
	foreach ( $rows as $row ) {
		$data[] = [
			'old_url'     => $row->old_url,
			'dest_id'     => (int) $row->dest_id,
			'dest_type'   => $row->dest_type,
			'dest_title'  => $row->dest_title,
			'dest_status' => $row->dest_status,
			'edit_url'    => admin_url( "post.php?post={$row->dest_id}&action=edit" ),
			'view_url'    => (string) get_permalink( $row->dest_id ),
		];
	}

	wp_send_json_success( $data );
}

// ── ACF orphan scan ───────────────────────────────────────────────────────────

function dmc_ajax_orphaned_acf() {
	dmc_check_auth();
	global $wpdb;

	$artifact_slugs = array_keys( dmc_active_artifact_cpts() );

	$groups = $wpdb->get_results(
		"SELECT ID, post_title, post_status, post_content
		 FROM {$wpdb->posts}
		 WHERE post_type = 'acf-field-group'
		   AND post_status IN ('publish', 'acf-disabled')
		 ORDER BY post_title"
	);

	$results = [];
	foreach ( $groups as $group ) {
		$orphaned_cpts = dmc_acf_group_cpt_refs( $group->post_content, $artifact_slugs );
		if ( empty( $orphaned_cpts ) ) continue;

		// Collect ALL post_type location values to determine fully vs partially orphaned
		$data = @unserialize( $group->post_content );
		if ( ! is_array( $data ) ) $data = json_decode( $group->post_content, true );
		$all_cpt_refs = [];
		if ( is_array( $data ) && ! empty( $data['location'] ) ) {
			foreach ( $data['location'] as $or_group ) {
				foreach ( (array) $or_group as $cond ) {
					if ( isset( $cond['param'], $cond['value'] ) && $cond['param'] === 'post_type' ) {
						$all_cpt_refs[] = $cond['value'];
					}
				}
			}
		}
		$all_cpt_refs   = array_unique( $all_cpt_refs );
		$fully_orphaned = empty( array_diff( $all_cpt_refs, $artifact_slugs ) );

		$field_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts}
			 WHERE post_parent = %d AND post_type = 'acf-field'",
			$group->ID
		) );

		$results[] = [
			'id'             => (int) $group->ID,
			'title'          => $group->post_title,
			'status'         => $group->post_status,
			'orphaned_cpts'  => $orphaned_cpts,
			'fully_orphaned' => $fully_orphaned,
			'fields'         => $field_count,
			'edit_url'       => admin_url( "post.php?post={$group->ID}&action=edit" ),
		];
	}

	wp_send_json_success( $results );
}

// ── Rank Math redirect handlers ───────────────────────────────────────────────

function dmc_ajax_sample_rank_math() {
	dmc_check_auth();
	global $wpdb;
	$rm_table = $wpdb->prefix . 'rank_math_redirections';
	if ( ! dmc_table_exists( $rm_table ) ) {
		wp_send_json_error( 'wp_rank_math_redirections table not found.' );
	}
	$rows = $wpdb->get_results(
		"SELECT id, sources, url_to, header_code, hits FROM {$rm_table} WHERE status = 'active' ORDER BY RAND() LIMIT 20"
	);
	$data = [];
	foreach ( $rows as $row ) {
		$sources = json_decode( $row->sources, true );
		if ( ! is_array( $sources ) ) $sources = @unserialize( $row->sources );
		$pattern = is_array( $sources ) && ! empty( $sources[0]['pattern'] ) ? $sources[0]['pattern'] : '(unknown)';
		$data[] = [
			'from_url'    => $pattern,
			'to_url'      => $row->url_to,
			'header_code' => (int) $row->header_code,
			'hits'        => (int) $row->hits,
		];
	}
	wp_send_json_success( $data );
}

function dmc_ajax_migrate_rank_math() {
	dmc_check_auth();
	global $wpdb;
	$rm_table = $wpdb->prefix . 'rank_math_redirections';
	$ri_table = $wpdb->prefix . 'redirection_items';
	if ( ! dmc_table_exists( $rm_table ) ) wp_send_json_error( 'wp_rank_math_redirections table not found.' );
	if ( ! dmc_table_exists( $ri_table ) ) wp_send_json_error( 'wp_redirection_items table not found.' );

	$rows = $wpdb->get_results( "SELECT id, sources, url_to, header_code FROM {$rm_table} WHERE status = 'active'" );
	if ( empty( $rows ) ) {
		wp_send_json_success( [ 'log' => [ 'No Rank Math redirections found — nothing to migrate.' ] ] );
	}

	$group_id = (int) $wpdb->get_var(
		"SELECT id FROM {$wpdb->prefix}redirection_groups ORDER BY id ASC LIMIT 1"
	);
	if ( ! $group_id ) $group_id = 1;
	$hit_col = dmc_ri_hit_col() ?? 'last_count';

	$inserted = 0; $skipped = 0;
	foreach ( $rows as $row ) {
		$sources = json_decode( $row->sources, true );
		if ( ! is_array( $sources ) ) $sources = @unserialize( $row->sources );
		if ( ! is_array( $sources ) ) { $skipped++; continue; }
		foreach ( $sources as $source ) {
			$pattern    = $source['pattern'] ?? '';
			$comparison = $source['comparison'] ?? 'exact';
			if ( ! $pattern ) { $skipped++; continue; }
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$ri_table} WHERE url = %s", $pattern )
			);
			if ( $exists ) { $skipped++; continue; }
			$result = $wpdb->insert( $ri_table, [
				'url'         => $pattern,
				'action_type' => 'url',
				'action_code' => (int) $row->header_code ?: 301,
				'action_data' => $row->url_to,
				'status'      => 'enabled',
				'regex'       => $comparison === 'regex' ? 1 : 0,
				'position'    => 0,
				$hit_col      => 0,
				'last_access' => '1970-01-01 00:00:00',
				'group_id'    => $group_id,
				'match_type'  => 'url',
			] );
			$result ? $inserted++ : $skipped++;
		}
	}

	$log = [ "Inserted {$inserted} Rank Math rule(s) into wp_redirection_items." ];
	if ( $skipped ) $log[] = "Skipped {$skipped} — duplicate, empty pattern, or insert error.";
	wp_send_json_success( [ 'log' => $log ] );
}

// ── TDRD redirect handlers ────────────────────────────────────────────────────

function dmc_ajax_sample_tdrd() {
	dmc_check_auth();
	global $wpdb;
	$tdrd_table = $wpdb->prefix . 'tdrd_redirection';
	if ( ! dmc_table_exists( $tdrd_table ) ) {
		wp_send_json_error( 'wp_tdrd_redirection table not found.' );
	}
	$cols = dmc_tdrd_url_cols();
	if ( ! $cols ) {
		$known = implode( ', ', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$tdrd_table}" ) );
		wp_send_json_error( "Cannot identify URL columns. Found: {$known}" );
	}
	$from = esc_sql( $cols['from'] );
	$to   = esc_sql( $cols['to'] );
	$rows = $wpdb->get_results(
		"SELECT `{$from}` AS from_url, `{$to}` AS to_url FROM {$tdrd_table} ORDER BY RAND() LIMIT 20"
	);
	$data = [];
	foreach ( $rows as $row ) {
		$data[] = [ 'from_url' => $row->from_url, 'to_url' => $row->to_url ];
	}
	wp_send_json_success( $data );
}

function dmc_ajax_migrate_tdrd() {
	dmc_check_auth();
	global $wpdb;
	$tdrd_table = $wpdb->prefix . 'tdrd_redirection';
	$ri_table   = $wpdb->prefix . 'redirection_items';
	if ( ! dmc_table_exists( $tdrd_table ) ) wp_send_json_error( 'wp_tdrd_redirection table not found.' );
	if ( ! dmc_table_exists( $ri_table ) )   wp_send_json_error( 'wp_redirection_items table not found.' );
	$cols = dmc_tdrd_url_cols();
	if ( ! $cols ) {
		$known = implode( ', ', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$tdrd_table}" ) );
		wp_send_json_error( "Cannot identify URL columns. Found: {$known}" );
	}
	$from = esc_sql( $cols['from'] );
	$to   = esc_sql( $cols['to'] );
	$rows = $wpdb->get_results( "SELECT `{$from}` AS from_url, `{$to}` AS to_url FROM {$tdrd_table}" );
	if ( empty( $rows ) ) {
		wp_send_json_success( [ 'log' => [ 'No TDRD redirections found — nothing to migrate.' ] ] );
	}
	$group_id = (int) $wpdb->get_var(
		"SELECT id FROM {$wpdb->prefix}redirection_groups ORDER BY id ASC LIMIT 1"
	);
	if ( ! $group_id ) $group_id = 1;
	$hit_col = dmc_ri_hit_col() ?? 'last_count';

	$inserted = 0; $skipped = 0;
	foreach ( $rows as $row ) {
		if ( ! $row->from_url ) { $skipped++; continue; }
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$ri_table} WHERE url = %s", $row->from_url )
		);
		if ( $exists ) { $skipped++; continue; }
		$result = $wpdb->insert( $ri_table, [
			'url'         => $row->from_url,
			'action_type' => 'url',
			'action_code' => 301,
			'action_data' => $row->to_url,
			'status'      => 'enabled',
			'regex'       => 0,
			'position'    => 0,
			$hit_col      => 0,
			'last_access' => '1970-01-01 00:00:00',
			'group_id'    => $group_id,
			'match_type'  => 'url',
		] );
		$result ? $inserted++ : $skipped++;
	}
	$log = [ "Inserted {$inserted} TDRD rule(s) into wp_redirection_items." ];
	if ( $skipped ) $log[] = "Skipped {$skipped} — duplicate, empty URL, or insert error.";
	wp_send_json_success( [ 'log' => $log ] );
}

// ── Post-cleanup audit ────────────────────────────────────────────────────────

function dmc_ajax_post_cleanup_audit() {
	dmc_check_auth();
	global $wpdb;
	$checks = [];

	foreach ( dmc_active_artifact_cpts() as $slug => $info ) {
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", $slug )
		);
		$checks[] = [
			'label' => "CPT <code>{$slug}</code>",
			'ok'    => $count === 0,
			'note'  => $count === 0 ? 'No posts remaining' : "{$count} post(s) still present — run CPT cleanup step",
		];
	}

	foreach ( [ '_fgd2wp_old_node_id', '_fgd2wp_old_media_id', 'product_source_database_id' ] as $key ) {
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", $key )
		);
		$checks[] = [
			'label' => "Meta key <code>{$key}</code>",
			'ok'    => $count === 0,
			'note'  => $count === 0 ? 'None remaining' : "{$count} row(s) — run Meta Cleanup",
		];
	}

	$opt_count = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->options}
		 WHERE option_name LIKE 'fgd2wp%' OR option_name LIKE 'fgd2wpp%'"
	);
	$checks[] = [
		'label' => 'fgd2wp* option rows',
		'ok'    => $opt_count === 0,
		'note'  => $opt_count === 0 ? 'None remaining' : "{$opt_count} row(s) — run Options Cleanup",
	];

	$fg_table = $wpdb->prefix . 'fg_redirect';
	$ri_table = $wpdb->prefix . 'redirection_items';
	if ( dmc_table_exists( $fg_table ) ) {
		if ( dmc_table_exists( $ri_table ) ) {
			$unmigrated = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$fg_table} fgr
				 INNER JOIN {$wpdb->posts} p ON p.ID = fgr.id
				 WHERE p.post_status = 'publish'
				   AND fgr.old_url NOT IN (SELECT url FROM {$ri_table})"
			);
			$checks[] = [
				'label' => 'FG redirects unmigrated',
				'ok'    => $unmigrated === 0,
				'note'  => $unmigrated === 0 ? 'All live FG rules present in Redirection plugin' : "{$unmigrated} rule(s) not yet migrated — run Step A",
			];
		}
		$checks[] = [
			'label' => '<code>wp_fg_redirect</code> table',
			'ok'    => false,
			'note'  => 'Still present — run Step C after migration is verified and FG plugins are deactivated',
		];
	} else {
		$checks[] = [
			'label' => '<code>wp_fg_redirect</code> table',
			'ok'    => true,
			'note'  => 'Dropped',
		];
	}

	if ( dmc_table_exists( $ri_table ) ) {
		$hit_col = dmc_ri_hit_col();
		if ( $hit_col ) {
			$zero = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$ri_table}
				 WHERE {$hit_col} = 0 AND action_data LIKE '%/wp-content/uploads/%'"
			);
			$checks[] = [
				'label' => 'Zero-hit upload redirects',
				'ok'    => $zero === 0,
				'note'  => $zero === 0 ? 'None remaining' : "{$zero} upload redirect(s) with zero hits — run Step B",
			];
		}
	}

	$rm_table = $wpdb->prefix . 'rank_math_redirections';
	if ( dmc_table_exists( $rm_table ) ) {
		$rm_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$rm_table} WHERE status = 'active'" );
		$checks[] = [
			'label' => 'Rank Math redirections (active)',
			'ok'    => $rm_count === 0,
			'note'  => $rm_count === 0 ? 'None active (trashed rows do not count)' : "{$rm_count} active rule(s) still in Rank Math — run Step D, then empty Rank Math trash and disable redirect module",
		];
	}

	$tdrd_table = $wpdb->prefix . 'tdrd_redirection';
	if ( dmc_table_exists( $tdrd_table ) ) {
		$tdrd_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tdrd_table}" );
		$checks[] = [
			'label' => 'TDRD redirections',
			'ok'    => $tdrd_count === 0,
			'note'  => $tdrd_count === 0 ? 'Migrated or empty' : "{$tdrd_count} rule(s) still in TDRD — run Step E, then deactivate TDRD plugin",
		];
	}

	// Orphaned ACF field groups
	$artifact_slugs  = array_keys( dmc_active_artifact_cpts() );
	$acf_groups      = $wpdb->get_results(
		"SELECT ID, post_content FROM {$wpdb->posts}
		 WHERE post_type = 'acf-field-group'
		   AND post_status IN ('publish', 'acf-disabled')"
	);
	$fully_count     = 0;
	$partially_count = 0;
	foreach ( $acf_groups as $group ) {
		$refs = dmc_acf_group_cpt_refs( $group->post_content, $artifact_slugs );
		if ( empty( $refs ) ) continue;
		$data = @unserialize( $group->post_content );
		if ( ! is_array( $data ) ) $data = json_decode( $group->post_content, true );
		$all_cpt_refs = [];
		if ( is_array( $data ) && ! empty( $data['location'] ) ) {
			foreach ( $data['location'] as $or_group ) {
				foreach ( (array) $or_group as $cond ) {
					if ( isset( $cond['param'], $cond['value'] ) && $cond['param'] === 'post_type' ) {
						$all_cpt_refs[] = $cond['value'];
					}
				}
			}
		}
		empty( array_diff( array_unique( $all_cpt_refs ), $artifact_slugs ) )
			? $fully_count++
			: $partially_count++;
	}
	$total_acf = $fully_count + $partially_count;
	if ( $total_acf === 0 ) {
		$checks[] = [
			'label' => 'Orphaned ACF field groups',
			'ok'    => true,
			'note'  => 'None found',
		];
	} else {
		$parts = [];
		if ( $fully_count )   $parts[] = "{$fully_count} fully orphaned (safe to delete)";
		if ( $partially_count ) $parts[] = "{$partially_count} partially orphaned (remove location rules only)";
		$checks[] = [
			'label' => 'Orphaned ACF field groups',
			'ok'    => false,
			'note'  => implode( ', ', $parts ) . ' — use Scan ACF Field Groups',
		];
	}

	wp_send_json_success( $checks );
}

// ── Admin page render ─────────────────────────────────────────────────────────

function dmc_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) return;
	$nonce = wp_create_nonce( 'dmc_nonce' );
	?>
	<div class="wrap" id="dmc-wrap">
		<h1>Drupal Migration Cleanup</h1>
		<p>Run pre-flight first to see what's present. Then execute steps in order. All steps are safe to re-run (idempotent).</p>

		<div style="border:1px solid #c3c4c7;background:#f6f7f7;padding:14px 18px;margin-bottom:20px">
			<h2 style="margin-top:0">CPT Exclusions</h2>
			<p style="margin-bottom:10px">CPTs marked <strong>Keep</strong> are excluded from all cleanup steps, ACF audits, and the post-cleanup checklist. Use this to preserve CPTs that are still in active use on this site.</p>
			<?php foreach ( dmc_artifact_cpts() as $slug => $unused ): ?>
			<label style="display:inline-flex;align-items:center;gap:6px;margin-right:20px;margin-bottom:8px">
				<input type="checkbox" class="dmc-keep-chk" value="<?php echo esc_attr( $slug ); ?>"
				       <?php checked( in_array( $slug, dmc_kept_cpts(), true ) ); ?>>
				<code><?php echo esc_html( $slug ); ?></code>
			</label>
			<?php endforeach; ?>
			<p style="margin-top:10px;margin-bottom:0">
				<button type="button" class="button" id="dmc-save-kept-btn">Save Exclusions</button>
				<span id="dmc-kept-saved" style="color:#00a32a;margin-left:10px;display:none">✓ Saved</span>
			</p>
		</div>

		<h2>Pre-flight Audit</h2>
		<p><button class="button button-primary" id="dmc-preflight-btn">Run Pre-flight Audit</button></p>
		<div id="dmc-preflight-output"></div>

		<div id="dmc-steps" style="display:none">

			<hr>
			<h2>CPT Cleanup Steps</h2>
			<p>Execute in the order shown. Each step deletes term relationships and postmeta first, then the posts themselves.</p>
			<div id="dmc-cpt-steps"></div>

			<hr>
			<h2>Cross-cutting Meta Cleanup</h2>
			<p>Removes <code>_fgd2wp_old_node_id</code>, <code>_fgd2wp_old_media_id</code>, and <code>product_source_database_id</code> from all remaining posts. Run after all CPT steps.</p>
			<?php dmc_render_step_btn( 'Run Meta Cleanup', 'dmc_cleanup_meta', 'meta' ); ?>

			<hr>
			<h2>fgd2wp* Options Cleanup</h2>
			<p>Deletes Drupal importer state rows from <code>wp_options</code>. Run after meta cleanup.</p>
			<?php dmc_render_step_btn( 'Run Options Cleanup', 'dmc_cleanup_options', 'options' ); ?>

			<hr>
			<h2>Redirect Migration</h2>
			<div id="dmc-redirect-summary" style="color:#555;margin-bottom:12px"></div>

			<h3>Spot-check: Sample FG Redirections</h3>
			<p>Pull 20 random live redirections from <code>wp_fg_redirect</code> to verify destinations before migrating.</p>
			<p><button class="button" id="dmc-sample-fg-btn">Sample 20 Redirections</button></p>
			<div id="dmc-fg-sample" style="margin-top:10px"></div>

			<h3>Step A — Migrate FG rules → Redirection plugin</h3>
			<p>Inserts all <code>wp_fg_redirect</code> rows with published destinations into <code>wp_redirection_items</code>. Skips duplicates. Run before deactivating FG plugins.</p>
			<?php dmc_render_step_btn( 'Migrate FG Redirects', 'dmc_migrate_fg_redirects', 'migrate' ); ?>

			<h3>Step B — Prune zero-hit upload redirects</h3>
			<p>Removes <code>wp_redirection_items</code> rows pointing to <code>/wp-content/uploads/</code> that have never been accessed. Export via Redirection plugin UI first if you want a backup.</p>
			<?php dmc_render_step_btn( 'Prune Zero-hit Upload Redirects', 'dmc_prune_upload_redirects', 'prune' ); ?>

			<h3>Step C — Drop <code>wp_fg_redirect</code> table</h3>
			<p>Permanently drops the FG redirect table. Only run after Step A is verified and the FG plugins are deactivated.</p>
			<?php dmc_render_step_btn( 'Drop FG Redirect Table', 'dmc_drop_fg_table', 'drop', 'danger' ); ?>

			<div id="dmc-rm-step" style="display:none">
				<h3>Step D — Migrate Rank Math redirects → Redirection plugin</h3>
				<p>Reads <code>wp_rank_math_redirections</code> and inserts rules into <code>wp_redirection_items</code>. Skips duplicates. After migration, disable the redirect module in <strong>Rank Math → General Settings → Redirections</strong>.</p>
				<p><button class="button" id="dmc-sample-rm-btn">Sample Rank Math Redirections</button></p>
				<div id="dmc-rm-sample" style="margin-top:10px;margin-bottom:10px"></div>
				<?php dmc_render_step_btn( 'Migrate Rank Math Redirects', 'dmc_migrate_rank_math', 'rank-math' ); ?>
			</div>

			<div id="dmc-tdrd-step" style="display:none">
				<h3>Step E — Migrate TDRD redirects → Redirection plugin</h3>
				<p>Reads <code>wp_tdrd_redirection</code> and inserts rules into <code>wp_redirection_items</code>. Skips duplicates. After migration, deactivate the TDRD plugin.</p>
				<p><button class="button" id="dmc-sample-tdrd-btn">Sample TDRD Redirections</button></p>
				<div id="dmc-tdrd-sample" style="margin-top:10px;margin-bottom:10px"></div>
				<?php dmc_render_step_btn( 'Migrate TDRD Redirects', 'dmc_migrate_tdrd', 'tdrd' ); ?>
			</div>

			<hr>
			<h2>ACF Field Group Audit</h2>
			<p>Scans all active field groups for location rules that still reference deleted artifact CPTs. <strong>Fully orphaned</strong> groups can be deleted entirely. <strong>Partially orphaned</strong> groups (e.g. attached to multiple post types) need only their artifact CPT location rule removed in <strong>ACF → Field Groups</strong>.</p>
			<p><button class="button" id="dmc-acf-scan-btn">Scan ACF Field Groups</button></p>
			<div id="dmc-acf-output" style="margin-top:10px"></div>

			<hr>
			<h2>Manual Steps (not automated)</h2>
			<ul style="list-style:disc;margin-left:2em;line-height:2">
				<li>Delete ACF field groups for removed CPTs — <strong>ACF → Field Groups</strong></li>
				<li>Delete ACF post type registrations for removed CPTs — <strong>ACF → Post Types</strong></li>
				<li>Deactivate and delete all 5 <strong>FG Drupal to WordPress Premium</strong> plugins after redirect migration is verified</li>
				<li>Deactivate and delete: <strong>Blogger Importer</strong>, <strong>Blogger To WordPress</strong>, <strong>WordPress Importer</strong>, <strong>LiteSpeed Cache Plugin Addon</strong> (no data, no function)</li>
				<li>Fix flagged nav menu items and hardcoded content links — <em>on production/remote dev only, not on .local</em></li>
			</ul>

			<hr>
			<h2>Post-cleanup Audit</h2>
			<p>Run after all steps are complete to confirm nothing is missed.</p>
			<p><button class="button button-primary" id="dmc-post-audit-btn">Run Post-cleanup Audit</button></p>
			<div id="dmc-post-audit-output" style="margin-top:12px"></div>

		</div><!-- #dmc-steps -->
	</div><!-- .wrap -->

	<style>
	#dmc-wrap h2 { margin-top: 1.8em; }
	#dmc-wrap h3 { margin-top: 1.4em; color: #444; }
	.dmc-card { border: 1px solid #ddd; background: #fff; padding: 14px 18px; margin-bottom: 12px; }
	.dmc-card h3 { margin: 0 0 8px; font-size: 14px; }
	.dmc-log {
		font-family: monospace; font-size: 12px; white-space: pre-wrap;
		background: #f6f7f7; padding: 10px 14px; margin-top: 8px;
		border-left: 4px solid #ddd; display: none;
	}
	.dmc-log.ok  { border-color: #00a32a; display: block; }
	.dmc-log.err { border-color: #d63638; display: block; }
	.dmc-warn { color: #9b6a00; }
	.dmc-ok   { color: #00a32a; }
	.dmc-btn-danger { border-color: #d63638 !important; color: #d63638 !important; }
	#dmc-preflight-output table { border-collapse: collapse; margin-top: 12px; }
	#dmc-preflight-output th,
	#dmc-preflight-output td { border: 1px solid #ddd; padding: 6px 12px; font-size: 13px; }
	#dmc-preflight-output th { background: #f6f7f7; text-align: left; }
	.dmc-accordion { margin-top: 10px; }
	.dmc-acc-item { border: 1px solid #e0c88a; margin-bottom: 4px; }
	.dmc-acc-header {
		display: flex; justify-content: space-between; align-items: center;
		width: 100%; padding: 9px 14px; background: #fff8e6;
		border: none; cursor: pointer; font-size: 13px; color: #7a4f00;
		text-align: left;
	}
	.dmc-acc-header:hover { background: #fff0cc; }
	.dmc-acc-arrow { font-size: 10px; margin-left: 10px; flex-shrink: 0; }
	.dmc-acc-body { padding: 12px 14px; background: #fff; border-top: 1px solid #e0c88a; }
	.dmc-detail-table { border-collapse: collapse; width: 100%; margin: 0; }
	.dmc-detail-table th,
	.dmc-detail-table td { border: 1px solid #ddd; padding: 5px 10px; font-size: 12px; }
	.dmc-detail-table th { background: #f6f7f7; text-align: left; }
	.dmc-detail-table td:last-child { white-space: nowrap; }
	</style>

	<script>
	jQuery( function ( $ ) {
		var nonce   = '<?php echo esc_js( $nonce ); ?>';
		var ajaxurl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';

		// Pre-flight
		$( '#dmc-preflight-btn' ).on( 'click', function () {
			$( this ).prop( 'disabled', true ).text( 'Running…' );
			$.post( ajaxurl, { action: 'dmc_preflight', nonce: nonce }, function ( r ) {
				$( '#dmc-preflight-btn' ).prop( 'disabled', false ).text( 'Re-run Pre-flight Audit' );
				if ( ! r.success ) { alert( 'Pre-flight failed.' ); return; }
				renderPreflight( r.data );
				$( '#dmc-steps' ).show();
			} ).fail( function () {
				$( '#dmc-preflight-btn' ).prop( 'disabled', false ).text( 'Run Pre-flight Audit' );
				alert( 'Request failed.' );
			} );
		} );

		function renderPreflight( d ) {
			var $out = $( '#dmc-preflight-output' ).empty();

			// CPT table
			if ( ! d.cpts.length ) {
				$out.append( '<p class="dmc-ok" style="margin-top:8px">✓ No Drupal artifact CPTs found with posts.</p>' );
			} else {
				var rows = d.cpts.map( function ( c ) {
					var nav   = c.nav_menu_items > 0  ? '<span class="dmc-warn">' + c.nav_menu_items  + '</span>' : '0';
					var links = c.content_links > 0   ? '<span class="dmc-warn">' + c.content_links   + '</span>' : '0';
					var notes = c.warnings.length
						? c.warnings.map( function (w) { return '⚠ ' + w; } ).join( '<br>' )
						: '<span class="dmc-ok">✓ Clear</span>';
					return '<tr><td><code>' + c.slug + '</code></td>' +
					       '<td>' + c.post_count + '</td>' +
					       '<td>' + c.attachment_children + '</td>' +
					       '<td>' + nav + '</td>' +
					       '<td>' + links + '</td>' +
					       '<td>' + notes + '</td></tr>';
				} ).join( '' );
				$out.append(
					'<table><thead><tr>' +
					'<th>CPT</th><th>Posts</th><th>Child Attachments</th>' +
					'<th>Nav Items</th><th>Content Links</th><th>Notes</th>' +
					'</tr></thead><tbody>' + rows + '</tbody></table>'
				);
			}

			// Accordion — posts requiring manual fixes on production
			var accItems = [];
			d.cpts.forEach( function ( c ) {
				if ( c.nav_items_list && c.nav_items_list.length ) {
					var extra = c.nav_menu_items > c.nav_items_list.length
						? ' <em>(showing first ' + c.nav_items_list.length + ')</em>' : '';
					accItems.push( {
						title:   '<code>' + c.slug + '</code> — ' + c.nav_menu_items + ' nav menu item(s) to remove' + extra,
						content: buildNavTable( c.nav_items_list ),
					} );
				}
				if ( c.content_link_posts && c.content_link_posts.length ) {
					var extra2 = c.content_links > c.content_link_posts.length
						? ' <em>(showing first ' + c.content_link_posts.length + ')</em>' : '';
					accItems.push( {
						title:   '<code>' + c.slug + '</code> — ' + c.content_links + ' post(s) with hardcoded links' + extra2,
						content: buildLinksTable( c.content_link_posts ),
					} );
				}
			} );
			if ( accItems.length ) {
				$out.append( '<h3 style="margin-top:16px">Manual Fixes Required Before Production</h3>' );
				var $acc = $( '<div class="dmc-accordion"></div>' );
				accItems.forEach( function ( item ) {
					var $hdr  = $( '<button class="dmc-acc-header" type="button"></button>' )
						.append( $( '<span>' ).html( item.title ) )
						.append( '<span class="dmc-acc-arrow">▶</span>' );
					var $body = $( '<div class="dmc-acc-body" style="display:none">' + item.content + '</div>' );
					$hdr.on( 'click', function () {
						$body.slideToggle( 150 );
						$hdr.find( '.dmc-acc-arrow' ).text( $body.is( ':visible' ) ? '▼' : '▶' );
					} );
					$acc.append( $( '<div class="dmc-acc-item"></div>' ).append( $hdr ).append( $body ) );
				} );
				$out.append( $acc );
			}

			// Redirect summary line under pre-flight + in steps section
			var lines = [];
			if ( d.redirects.fg )          lines.push( 'FG table: ' + d.redirects.fg.total + ' total, ' + d.redirects.fg.live + ' live, ' + d.redirects.fg.to_migrate + ' to migrate' );
			if ( d.redirects.redirection ) lines.push( 'Redirection plugin: ' + d.redirects.redirection.total + ' total, ' + d.redirects.redirection.zero_hit_uploads + ' zero-hit uploads' );
			if ( d.redirects.rank_math )   lines.push( 'Rank Math: ' + d.redirects.rank_math.total + ' rules' );
			if ( d.redirects.tdrd )        lines.push( 'TDRD: ' + d.redirects.tdrd.total + ' rules' );
			if ( lines.length ) {
				$out.append( '<p style="margin-top:10px"><strong>Redirect systems:</strong> ' + lines.join( ' · ' ) + '</p>' );
				$( '#dmc-redirect-summary' ).html( lines.map( function(l){ return '• ' + l; } ).join( '<br>' ) );
			}

			// Show/hide optional redirect steps based on what's present
			$( '#dmc-rm-step' )  [ d.redirects.rank_math && d.redirects.rank_math.total > 0 ? 'show' : 'hide' ]();
			$( '#dmc-tdrd-step' )[ d.redirects.tdrd      && d.redirects.tdrd.total      > 0 ? 'show' : 'hide' ]();

			// Build per-CPT step cards
			var $steps = $( '#dmc-cpt-steps' ).empty();
			if ( ! d.cpts.length ) {
				$steps.html( '<p class="dmc-ok">✓ No CPT cleanup steps needed.</p>' );
				return;
			}
			d.cpts.forEach( function ( c, i ) {
				var n        = i + 1;
				var logId    = 'dmc-log-cpt-' + c.slug;
				var warnHtml = c.warnings.map( function (w) {
					return '<li style="color:#9b6a00">⚠ ' + w + '</li>';
				} ).join( '' );
				$steps.append(
					'<div class="dmc-card">' +
					'<h3>Step ' + n + ': <code>' + c.slug + '</code> — ' + c.post_count.toLocaleString() + ' post(s)</h3>' +
					( warnHtml ? '<ul style="margin:.3em 0 .7em 1.4em">' + warnHtml + '</ul>' : '' ) +
					'<button class="button dmc-exec-btn"' +
					' data-action="dmc_cleanup_cpt"' +
					' data-cpt="' + c.slug + '"' +
					' data-log="' + logId + '">' +
					'Run Step ' + n + ' — delete ' + c.slug +
					'</button>' +
					'<div class="dmc-log" id="' + logId + '"></div>' +
					'</div>'
				);
			} );
		}

		// ── Table builders for accordion ──────────────────────────────────────

		function escHtml( str ) {
			return $( '<div>' ).text( str ).html();
		}

		function buildNavTable( items ) {
			var rows = items.map( function ( item ) {
				var edit = '<a href="' + item.edit_url + '" target="_blank" rel="noopener">Edit post</a>';
				var view = item.view_url
					? ' &nbsp;|&nbsp; <a href="' + item.view_url + '" target="_blank" rel="noopener">View</a>'
					: '';
				return '<tr><td>' + escHtml( item.menu_name ) + '</td>' +
				       '<td>' + escHtml( item.post_title ) + '</td>' +
				       '<td>' + edit + view + '</td></tr>';
			} ).join( '' );
			return '<table class="dmc-detail-table"><thead><tr>' +
			       '<th>Menu</th><th>Post Title</th><th>Links</th>' +
			       '</tr></thead><tbody>' + rows + '</tbody></table>';
		}

		function buildLinksTable( items ) {
			var rows = items.map( function ( item ) {
				var edit = '<a href="' + item.edit_url + '" target="_blank" rel="noopener">Edit</a>';
				var view = item.view_url
					? ' &nbsp;|&nbsp; <a href="' + item.view_url + '" target="_blank" rel="noopener">View</a>'
					: '';
				return '<tr><td>' + escHtml( item.title ) + '</td>' +
				       '<td><code>' + escHtml( item.type ) + '</code></td>' +
				       '<td>' + edit + view + '</td></tr>';
			} ).join( '' );
			return '<table class="dmc-detail-table"><thead><tr>' +
			       '<th>Post Title</th><th>Type</th><th>Links</th>' +
			       '</tr></thead><tbody>' + rows + '</tbody></table>';
		}

		// Sample FG redirects
		$( '#dmc-sample-fg-btn' ).on( 'click', function () {
			var $btn = $( this ).prop( 'disabled', true ).text( 'Loading…' );
			$( '#dmc-fg-sample' ).empty();
			$.post( ajaxurl, { action: 'dmc_sample_fg_redirects', nonce: nonce }, function ( r ) {
				$btn.prop( 'disabled', false ).text( 'Refresh Sample' );
				if ( ! r.success ) {
					$( '#dmc-fg-sample' ).html( '<p style="color:#d63638">Error: ' + escHtml( r.data ) + '</p>' );
					return;
				}
				if ( ! r.data.length ) {
					$( '#dmc-fg-sample' ).html( '<p>No live redirections found in wp_fg_redirect.</p>' );
					return;
				}
				var rows = r.data.map( function ( row ) {
					var edit = '<a href="' + row.edit_url + '" target="_blank" rel="noopener">Edit</a>';
					var view = row.view_url
						? ' &nbsp;|&nbsp; <a href="' + row.view_url + '" target="_blank" rel="noopener">View</a>'
						: '';
					return '<tr>' +
					       '<td><code>' + escHtml( row.old_url ) + '</code></td>' +
					       '<td>' + escHtml( row.dest_title ) + '</td>' +
					       '<td><code>' + escHtml( row.dest_type ) + '</code></td>' +
					       '<td>' + edit + view + '</td>' +
					       '</tr>';
				} ).join( '' );
				$( '#dmc-fg-sample' ).html(
					'<table class="dmc-detail-table"><thead><tr>' +
					'<th>Drupal Path</th><th>Destination Title</th><th>Type</th><th>Links</th>' +
					'</tr></thead><tbody>' + rows + '</tbody></table>'
				);
			} ).fail( function () {
				$btn.prop( 'disabled', false ).text( 'Sample 20 Redirections' );
				alert( 'Request failed.' );
			} );
		} );

		// Save CPT exclusions
		$( '#dmc-save-kept-btn' ).on( 'click', function () {
			var $btn = $( this ).prop( 'disabled', true ).text( 'Saving…' );
			var kept = $( '.dmc-keep-chk:checked' ).map( function () { return this.value; } ).get();
			$.post( ajaxurl, { action: 'dmc_save_kept_cpts', nonce: nonce, kept: kept }, function ( r ) {
				$btn.prop( 'disabled', false ).text( 'Save Exclusions' );
				if ( r.success ) {
					$( '#dmc-kept-saved' ).show().delay( 2000 ).fadeOut( 400 );
				} else {
					alert( 'Save failed.' );
				}
			} ).fail( function () {
				$btn.prop( 'disabled', false ).text( 'Save Exclusions' );
				alert( 'Request failed.' );
			} );
		} );

		// Sample Rank Math redirections
		$( '#dmc-sample-rm-btn' ).on( 'click', function () {
			var $btn = $( this ).prop( 'disabled', true ).text( 'Loading…' );
			$( '#dmc-rm-sample' ).empty();
			$.post( ajaxurl, { action: 'dmc_sample_rank_math', nonce: nonce }, function ( r ) {
				$btn.prop( 'disabled', false ).text( 'Refresh Sample' );
				if ( ! r.success ) {
					$( '#dmc-rm-sample' ).html( '<p style="color:#d63638">Error: ' + escHtml( r.data ) + '</p>' );
					return;
				}
				if ( ! r.data.length ) {
					$( '#dmc-rm-sample' ).html( '<p>No Rank Math redirections found.</p>' );
					return;
				}
				var rows = r.data.map( function ( row ) {
					return '<tr>' +
					       '<td><code>' + escHtml( row.from_url ) + '</code></td>' +
					       '<td><code>' + escHtml( row.to_url ) + '</code></td>' +
					       '<td>' + row.header_code + '</td>' +
					       '<td>' + row.hits + '</td>' +
					       '</tr>';
				} ).join( '' );
				$( '#dmc-rm-sample' ).html(
					'<table class="dmc-detail-table"><thead><tr>' +
					'<th>From</th><th>To</th><th>Code</th><th>Hits</th>' +
					'</tr></thead><tbody>' + rows + '</tbody></table>'
				);
			} ).fail( function () {
				$btn.prop( 'disabled', false ).text( 'Sample Rank Math Redirections' );
				alert( 'Request failed.' );
			} );
		} );

		// Sample TDRD redirections
		$( '#dmc-sample-tdrd-btn' ).on( 'click', function () {
			var $btn = $( this ).prop( 'disabled', true ).text( 'Loading…' );
			$( '#dmc-tdrd-sample' ).empty();
			$.post( ajaxurl, { action: 'dmc_sample_tdrd', nonce: nonce }, function ( r ) {
				$btn.prop( 'disabled', false ).text( 'Refresh Sample' );
				if ( ! r.success ) {
					$( '#dmc-tdrd-sample' ).html( '<p style="color:#d63638">Error: ' + escHtml( r.data ) + '</p>' );
					return;
				}
				if ( ! r.data.length ) {
					$( '#dmc-tdrd-sample' ).html( '<p>No TDRD redirections found.</p>' );
					return;
				}
				var rows = r.data.map( function ( row ) {
					return '<tr>' +
					       '<td><code>' + escHtml( row.from_url ) + '</code></td>' +
					       '<td><code>' + escHtml( row.to_url ) + '</code></td>' +
					       '</tr>';
				} ).join( '' );
				$( '#dmc-tdrd-sample' ).html(
					'<table class="dmc-detail-table"><thead><tr>' +
					'<th>From</th><th>To</th>' +
					'</tr></thead><tbody>' + rows + '</tbody></table>'
				);
			} ).fail( function () {
				$btn.prop( 'disabled', false ).text( 'Sample TDRD Redirections' );
				alert( 'Request failed.' );
			} );
		} );

		// ACF field group scan
		$( '#dmc-acf-scan-btn' ).on( 'click', function () {
			var $btn = $( this ).prop( 'disabled', true ).text( 'Scanning…' );
			$( '#dmc-acf-output' ).empty();
			$.post( ajaxurl, { action: 'dmc_orphaned_acf', nonce: nonce }, function ( r ) {
				$btn.prop( 'disabled', false ).text( 'Re-scan' );
				if ( ! r.success ) {
					$( '#dmc-acf-output' ).html( '<p style="color:#d63638">Error: ' + escHtml( r.data ) + '</p>' );
					return;
				}
				if ( ! r.data.length ) {
					$( '#dmc-acf-output' ).html( '<p class="dmc-ok">✓ No field groups reference deleted CPTs.</p>' );
					return;
				}
				var rows = r.data.map( function ( g ) {
					var badge = g.fully_orphaned
						? '<span style="color:#d63638;font-weight:600">fully orphaned</span>'
						: '<span style="color:#9b6a00;font-weight:600">partial</span>';
					var cpts  = g.orphaned_cpts.map( function(s){ return '<code>' + escHtml(s) + '</code>'; } ).join( ', ' );
					var edit  = '<a href="' + g.edit_url + '" target="_blank" rel="noopener">Edit group</a>';
					var action = g.fully_orphaned
						? 'Delete group + ' + g.fields + ' field(s)'
						: 'Remove location rule(s) for: ' + cpts;
					return '<tr>' +
					       '<td>' + escHtml( g.title ) + '</td>' +
					       '<td>' + badge + '</td>' +
					       '<td>' + cpts + '</td>' +
					       '<td>' + escHtml( g.status ) + '</td>' +
					       '<td>' + action + '</td>' +
					       '<td>' + edit + '</td>' +
					       '</tr>';
				} ).join( '' );
				$( '#dmc-acf-output' ).html(
					'<table class="dmc-detail-table"><thead><tr>' +
					'<th>Field Group</th><th>Type</th><th>Orphaned CPTs</th>' +
					'<th>Status</th><th>Action Required</th><th></th>' +
					'</tr></thead><tbody>' + rows + '</tbody></table>'
				);
			} ).fail( function () {
				$btn.prop( 'disabled', false ).text( 'Scan ACF Field Groups' );
				alert( 'Request failed.' );
			} );
		} );

		// Post-cleanup audit
		$( '#dmc-post-audit-btn' ).on( 'click', function () {
			var $btn = $( this ).prop( 'disabled', true ).text( 'Running…' );
			$( '#dmc-post-audit-output' ).empty();
			$.post( ajaxurl, { action: 'dmc_post_cleanup_audit', nonce: nonce }, function ( r ) {
				$btn.prop( 'disabled', false ).text( 'Re-run Post-cleanup Audit' );
				if ( ! r.success ) {
					$( '#dmc-post-audit-output' ).html( '<p style="color:#d63638">Error: ' + escHtml( r.data ) + '</p>' );
					return;
				}
				var allOk  = r.data.every( function (c) { return c.ok; } );
				var banner = allOk
					? '<p class="dmc-ok" style="margin-bottom:8px">✓ All checks passed — cleanup is complete.</p>'
					: '<p class="dmc-warn" style="margin-bottom:8px">⚠ Some steps still need attention — see below.</p>';
				var rows = r.data.map( function ( check ) {
					var icon = check.ok ? '<span class="dmc-ok">✓</span>' : '<span class="dmc-warn">✗</span>';
					return '<tr><td style="text-align:center">' + icon + '</td>' +
					       '<td>' + check.label + '</td>' +
					       '<td>' + escHtml( check.note ) + '</td></tr>';
				} ).join( '' );
				$( '#dmc-post-audit-output' ).html(
					banner +
					'<table class="dmc-detail-table"><thead><tr>' +
					'<th style="width:2em"></th><th>Check</th><th>Status</th>' +
					'</tr></thead><tbody>' + rows + '</tbody></table>'
				);
			} ).fail( function () {
				$btn.prop( 'disabled', false ).text( 'Run Post-cleanup Audit' );
				alert( 'Request failed.' );
			} );
		} );

		// Unified button handler (covers both dynamic CPT cards and static step buttons)
		$( document ).on( 'click', '.dmc-exec-btn, .dmc-step-btn', function () {
			var $btn   = $( this ).prop( 'disabled', true );
			var action = $btn.data( 'action' );
			var cpt    = $btn.data( 'cpt' ) || '';
			var logId  = $btn.data( 'log' );
			$.post( ajaxurl, { action: action, nonce: nonce, cpt: cpt }, function ( r ) {
				$btn.prop( 'disabled', false );
				var $log = $( '#' + logId );
				if ( r.success ) {
					$log.removeClass( 'err' ).addClass( 'ok' ).text( r.data.log.join( '\n' ) );
				} else {
					$log.removeClass( 'ok' ).addClass( 'err' ).text( 'Error: ' + ( r.data || 'Unknown error' ) );
				}
			} ).fail( function () {
				$btn.prop( 'disabled', false );
				alert( 'Request failed.' );
			} );
		} );
	} );
	</script>
	<?php
}

function dmc_render_step_btn( $label, $action, $log_key, $type = 'normal' ) {
	$cls = $type === 'danger'
		? 'button dmc-step-btn dmc-btn-danger'
		: 'button dmc-step-btn';
	printf(
		'<p><button class="%s" data-action="%s" data-log="dmc-log-%s">%s</button></p>' .
		'<div class="dmc-log" id="dmc-log-%s"></div>',
		esc_attr( $cls ),
		esc_attr( $action ),
		esc_attr( $log_key ),
		esc_html( $label ),
		esc_attr( $log_key )
	);
}
