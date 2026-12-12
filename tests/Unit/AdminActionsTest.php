<?php
/**
 * Admin action tests.
 *
 * @package PreviewShare
 */

namespace PreviewShare\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use PreviewShare\Admin\Actions;
use PreviewShare\Container;
use PreviewShare\Services\PostMetaStorage;
use PreviewShare\Services\TokenService;
use WP_Error;
use WP_Post;
use WP_Query;

class AdminActionsTest extends TestCase {

	/**
	 * @dataProvider classic_generate_url_suffixes
	 *
	 * @param string $url_suffix Suffix returned by the site URL filter.
	 */
	public function test_classic_generate_link_returns_copyable_url_without_storing_it( string $url_suffix ): void {
		$storage       = Mockery::mock( PostMetaStorage::class );
		$token_service = Mockery::mock( TokenService::class );
		$actions       = $this->make_actions( $storage );
		$token         = str_repeat( 'a', 48 );
		$url           = 'https://example.test/preview/' . $token . $url_suffix;
		$escaped_url   = htmlspecialchars( $url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		$message       = '';
		$cache_control_after_wp_die = '';
		$nocache_headers_filter = null;
		$nocache_filter_registration = [];
		$nocache_filter_removal = [];
		$previous_get  = $_GET;

		Container::set( 'storage', $storage );
		Container::set( 'token_service', $token_service );
		$_GET['post_id'] = '42';
		$this->mock_classic_generate_access();
		Functions\when( 'add_filter' )->alias(
			static function( string $hook, callable $callback, int $priority, int $accepted_args ) use ( &$nocache_headers_filter, &$nocache_filter_registration ): bool {
				if ( 'nocache_headers' === $hook ) {
					$nocache_headers_filter      = $callback;
					$nocache_filter_registration = [ $hook, $callback, $priority, $accepted_args ];
				}

				return true;
			}
		);
		Functions\when( 'remove_filter' )->alias(
			static function( string $hook, callable $callback, int $priority ) use ( &$nocache_filter_removal ): bool {
				$nocache_filter_removal = [ $hook, $callback, $priority ];
				return true;
			}
		);

		$token_service->shouldReceive( 'generate' )->once()->andReturn( $token );
		$storage->shouldReceive( 'get_post_id_by_token' )->once()->with( $token )->andReturn( false );
		$storage->shouldReceive( 'store_token' )->once()->with( 42, $token, 6, 'Admin generated link', false, false )->andReturn( true );
		Functions\expect( 'update_post_meta' )->once()->with( 42, '_previewshare_ttl_hours', 6 )->andReturn( true );
		Functions\expect( 'home_url' )->once()->with( '/preview/' . $token )->andReturn( $url );
		Functions\expect( 'wp_get_referer' )->once()->andReturn( 'https://example.test/wp-admin/post.php?post=42&action=edit' );
		Functions\expect( 'esc_attr' )->once()->with( $url )->andReturn( $escaped_url );
		Functions\expect( 'esc_url' )->once()->andReturn( 'https://example.test/wp-admin/post.php?post=42&amp;action=edit' );
		Functions\expect( 'PreviewShare\\Admin\\nocache_headers' )
			->twice()
			->andReturnUsing(
				static function() use ( &$nocache_headers_filter, &$cache_control_after_wp_die ): void {
					if ( null === $nocache_headers_filter ) {
						return;
					}

					// Model the legacy WP 5.8 header set used by wp_get_nocache_headers().
					$headers = $nocache_headers_filter(
						[
							'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
							'Cache-Control' => 'no-cache, must-revalidate, max-age=0',
						]
					);
					$cache_control_after_wp_die = $headers['Cache-Control'];
				}
			);
		Functions\expect( 'PreviewShare\\Admin\\header' )->once()->with( 'Cache-Control: private, no-store, max-age=0', true );
		Functions\expect( 'set_transient' )->never();
		Functions\expect( 'wp_safe_redirect' )->never();
		Functions\expect( 'wp_die' )
			->once()
			->withArgs(
				static function( string $body, string $title, array $args ) use ( &$message ): bool {
					$message = $body;
					// Core's HTML wp_die handler reapplies nocache_headers before output.
					\PreviewShare\Admin\nocache_headers();

					return 'Preview link generated' === $title && [ 'response' => 200 ] === $args;
				}
			)
			->andReturnUsing(
				static function(): void {
					throw new \RuntimeException( 'result rendered' );
				}
			);

		try {
			$actions->handle_admin_generate_link();
			$this->fail( 'The result page should end the request.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'result rendered', $exception->getMessage() );
		} finally {
			$_GET = $previous_get;
		}

		$this->assertStringContainsString( 'value="' . $escaped_url . '"', $message );
		if ( '' !== $url_suffix ) {
			$this->assertStringNotContainsString( 'value="' . $url . '"', $message );
		}
		$this->assertStringContainsString( 'Back to previous page', $message );
		$this->assertSame( 'no-cache, must-revalidate, max-age=0, no-store, private', $cache_control_after_wp_die );
		$this->assertSame( [ 'nocache_headers', $nocache_headers_filter, 10, 1 ], $nocache_filter_registration );
		$this->assertSame( [ 'nocache_headers', $nocache_headers_filter, 10 ], $nocache_filter_removal );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function classic_generate_url_suffixes(): array {
		return [
			'normal URL'          => [ '' ],
			'filtered URL markup' => [ '?x="><script>alert(1)</script>' ],
		];
	}

	public function test_classic_editor_meta_box_uses_the_per_post_editor_selection(): void {
		$actions = $this->make_actions();
		$post    = new WP_Post( [ 'ID' => 42, 'post_type' => 'post', 'post_status' => 'draft' ] );
		$this->mock_classic_meta_box_post_types();

		Functions\expect( 'use_block_editor_for_post' )->once()->with( $post )->andReturn( false );
		Functions\expect( 'use_block_editor_for_post_type' )->never();
		Functions\expect( '__' )->once()->with( 'PreviewShare', 'previewshare' )->andReturn( 'PreviewShare' );
		Functions\expect( 'add_meta_box' )
			->once()
			->with( 'previewshare-classic', 'PreviewShare', [ $actions, 'render_classic_meta_box' ], 'post', 'side', 'default' );

		$actions->register_classic_meta_boxes( 'post', $post );
	}

	public function test_classic_editor_meta_box_hook_accepts_core_post_arguments(): void {
		$registered_hooks = [];
		Functions\when( 'add_action' )->alias(
			static function( ...$arguments ) use ( &$registered_hooks ) {
				$registered_hooks[] = $arguments;
				return true;
			}
		);

		$actions = new Actions( Mockery::mock( PostMetaStorage::class ) );
		$hook    = array_values(
			array_filter(
				$registered_hooks,
				static function( array $arguments ): bool {
					return 'add_meta_boxes' === $arguments[0];
				}
			)
		);

		$this->assertCount( 1, $hook );
		$this->assertSame( [ $actions, 'register_classic_meta_boxes' ], $hook[0][1] );
		$this->assertSame( 10, $hook[0][2] );
		$this->assertSame( 2, $hook[0][3] );
	}

	public function test_classic_editor_meta_box_is_omitted_for_a_block_editor_post(): void {
		$actions = $this->make_actions();
		$post    = new WP_Post( [ 'ID' => 42, 'post_type' => 'post', 'post_status' => 'draft' ] );
		$this->mock_classic_meta_box_post_types();

		Functions\expect( 'use_block_editor_for_post' )->once()->with( $post )->andReturn( true );
		Functions\expect( 'add_meta_box' )->never();

		$actions->register_classic_meta_boxes( 'post', $post );
	}

	public function test_classic_editor_meta_box_keeps_global_classic_editor_fallback(): void {
		$actions = $this->make_actions();
		$this->mock_classic_meta_box_post_types();

		Functions\expect( 'get_post' )->once()->andReturn( null );
		Functions\expect( 'use_block_editor_for_post_type' )->once()->with( 'post' )->andReturn( false );
		Functions\expect( '__' )->once()->with( 'PreviewShare', 'previewshare' )->andReturn( 'PreviewShare' );
		Functions\expect( 'add_meta_box' )
			->once()
			->with( 'previewshare-classic', 'PreviewShare', [ $actions, 'render_classic_meta_box' ], 'post', 'side', 'default' );

		$actions->register_classic_meta_boxes();
	}

	public function test_classic_editor_meta_box_is_not_registered_for_unsupported_post_type(): void {
		$actions = $this->make_actions();
		$post    = new WP_Post( [ 'ID' => 42, 'post_type' => 'attachment', 'post_status' => 'inherit' ] );
		$this->mock_classic_meta_box_post_types();

		Functions\expect( 'use_block_editor_for_post' )->never();
		Functions\expect( 'use_block_editor_for_post_type' )->never();
		Functions\expect( 'add_meta_box' )->never();

		$actions->register_classic_meta_boxes( 'attachment', $post );
	}

	public function test_classic_generate_link_failure_keeps_message_only_notice(): void {
		$storage      = Mockery::mock( PostMetaStorage::class );
		$actions      = $this->make_actions( $storage );
		$previous_get = $_GET;

		Container::set( 'storage', $storage );
		Container::set( 'token_service', null );
		$_GET['post_id'] = '42';
		$this->mock_classic_generate_access( 2 );

		Functions\expect( 'get_current_user_id' )->once()->andReturn( 7 );
		Functions\expect( 'set_transient' )
			->once()
			->with(
				'previewshare_admin_notice_7',
				[
					'type'    => 'error',
					'message' => 'Preview link could not be generated.',
				],
				10 * MINUTE_IN_SECONDS
			);
		Functions\expect( 'wp_get_referer' )->once()->andReturn( 'https://example.test/wp-admin/post.php?post=42&action=edit' );
		Functions\expect( 'wp_safe_redirect' )
			->once()
			->with( 'https://example.test/wp-admin/post.php?post=42&action=edit' )
			->andThrow( new \RuntimeException( 'redirected' ) );
		Functions\expect( 'wp_die' )->never();

		try {
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'redirected' );
			$actions->handle_admin_generate_link();
		} finally {
			$_GET = $previous_get;
		}
	}

	public function test_admin_notice_discards_a_legacy_url_without_rendering_it(): void {
		$actions = $this->make_actions();
		$url     = 'https://example.test/preview/' . str_repeat( 'a', 48 );

		Functions\expect( 'get_current_user_id' )->once()->andReturn( 7 );
		Functions\expect( 'get_transient' )->once()->with( 'previewshare_admin_notice_7' )->andReturn( [ 'type' => 'success', 'url' => $url ] );
		Functions\expect( 'delete_transient' )->once()->with( 'previewshare_admin_notice_7' );

		ob_start();
		try {
			$actions->render_admin_notice();
			$output = ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$this->assertSame( '', $output );
	}

	public function test_admin_notice_still_renders_an_error_message(): void {
		$actions = $this->make_actions();

		Functions\expect( 'get_current_user_id' )->once()->andReturn( 7 );
		Functions\expect( 'get_transient' )->once()->with( 'previewshare_admin_notice_7' )->andReturn( [ 'type' => 'error', 'message' => 'Preview link could not be generated.' ] );
		Functions\expect( 'delete_transient' )->once()->with( 'previewshare_admin_notice_7' );
		Functions\when( 'sanitize_key' )->returnArg( 1 );
		Functions\when( 'esc_attr' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );

		ob_start();
		try {
			$actions->render_admin_notice();
			$output = ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$this->assertStringContainsString( 'notice-error', $output );
		$this->assertStringContainsString( 'Preview link could not be generated.', $output );
	}

	private function mock_classic_generate_access( int $post_calls = 3 ): void {
		$post = new WP_Post( [ 'ID' => 42, 'post_type' => 'post', 'post_status' => 'draft' ] );
		Functions\expect( 'get_post' )->times( $post_calls )->with( 42 )->andReturn( $post );
		Functions\expect( 'get_post_types' )->andReturn(
			[
				'post' => (object) [
					'label'  => 'Posts',
					'labels' => (object) [ 'singular_name' => 'Post' ],
				],
			]
		);
		Functions\expect( 'is_post_type_viewable' )->andReturn( true );
		Functions\when( 'get_option' )->alias(
			static function( string $option, $default = false ) {
				$values = [
					'previewshare_post_types'        => [ 'post' ],
					'previewshare_default_ttl_hours' => 6,
				];
				return $values[ $option ] ?? $default;
			}
		);
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\expect( 'current_user_can' )->once()->with( 'edit_post', 42 )->andReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'previewshare_generate_link_42' );
	}

	private function mock_classic_meta_box_post_types(): void {
		$types = [
			'post' => (object) [
				'label'  => 'Posts',
				'labels' => (object) [ 'singular_name' => 'Post' ],
			],
		];
		Functions\expect( 'get_post_types' )
			->twice()
			->with( [ 'public' => true ], 'objects' )
			->andReturn( $types );
		Functions\expect( 'is_post_type_viewable' )->twice()->andReturn( true );
		Functions\when( 'get_option' )->alias(
			static function( string $option, $default = false ) {
				$values = [
					'previewshare_post_types'        => [ 'post' ],
					'previewshare_default_ttl_hours' => 6,
					'previewshare_enable_logging'    => false,
					'previewshare_enable_caching'    => true,
				];

				return $values[ $option ] ?? $default;
			}
		);
	}

	public function test_preview_bar_styles_are_registered_through_enqueue_api(): void {
		$actions = $this->make_actions();
		$inline_css = '';
		$inline_script = '';

		Functions\expect( 'get_query_var' )
			->once()
			->with( 'previewshare_token' )
			->andReturn( 'preview-token' );
		Functions\expect( 'wp_register_style' )
			->once()
			->with( 'previewshare-preview-bar', false, [], '1.0.0' )
			->andReturn( true );
		Functions\expect( 'wp_enqueue_style' )
			->once()
			->with( 'previewshare-preview-bar' );
		Functions\expect( 'wp_add_inline_style' )
			->once()
			->withArgs(
				static function( string $handle, string $css ) use ( &$inline_css ): bool {
					$inline_css = $css;

					return 'previewshare-preview-bar' === $handle
						&& str_contains( $css, '.previewshare-preview-bar' )
						&& ! str_contains( $css, '<' . 'style' );
				}
			)
			->andReturn( true );
		Functions\expect( 'wp_register_script' )
			->once()
			->with( 'previewshare-preview-bar', false, [], '1.0.0', true )
			->andReturn( true );
		Functions\expect( 'wp_enqueue_script' )
			->once()
			->with( 'previewshare-preview-bar' );
		Functions\expect( 'wp_add_inline_script' )
			->once()
			->withArgs(
				static function( string $handle, string $script ) use ( &$inline_script ): bool {
					$inline_script = $script;

					return 'previewshare-preview-bar' === $handle;
				}
			)
			->andReturn( true );

		$actions->enqueue_preview_bar_styles();

		$this->assertStringContainsString( '.previewshare-preview-bar', $inline_css );
		$this->assertStringNotContainsString( '<' . 'style', $inline_css );
		$this->assertStringContainsString( '--previewshare-preview-bar-offset', $inline_css );
		$this->assertStringContainsString( 'getBoundingClientRect().bottom', $inline_script );
	}

	public function test_filter_preview_robots_forces_noindex_for_preview_requests(): void {
		$actions = $this->make_actions();

		Functions\expect( 'get_query_var' )
			->once()
			->with( 'previewshare_token' )
			->andReturn( 'preview-token' );

		$robots = $actions->filter_preview_robots(
			[
				'index'             => true,
				'follow'            => true,
				'max-image-preview' => 'large',
			]
		);

		$this->assertArrayNotHasKey( 'index', $robots );
		$this->assertArrayNotHasKey( 'follow', $robots );
		$this->assertArrayNotHasKey( 'max-image-preview', $robots );
		$this->assertTrue( $robots['noindex'] );
		$this->assertTrue( $robots['nofollow'] );
		$this->assertTrue( $robots['noarchive'] );
		$this->assertTrue( $robots['nosnippet'] );
		$this->assertTrue( $robots['noimageindex'] );
	}

	public function test_registers_preview_cache_headers_on_send_headers(): void {
		$registered_hooks = [];

		Functions\when( 'add_action' )->alias(
			static function( string $hook, array $callback, ...$args ) use ( &$registered_hooks ): bool {
				$registered_hooks[ $hook ][] = $callback[1];

				return true;
			}
		);
		Functions\when( 'add_filter' )->justReturn( true );

		new Actions( Mockery::mock( PostMetaStorage::class ) );

		$this->assertContains( 'send_preview_cache_headers', $registered_hooks['send_headers'] );
	}

	public function test_preview_cache_headers_keep_tokenized_preview_private_and_non_cacheable(): void {
		$actions = $this->make_actions();

		Functions\expect( 'get_query_var' )
			->once()
			->with( 'previewshare_token' )
			->andReturn( 'preview-token' );
		Functions\when( 'PreviewShare\\Admin\\headers_sent' )->justReturn( false );
		Functions\expect( 'PreviewShare\\Admin\\nocache_headers' )->once();
		Functions\expect( 'PreviewShare\\Admin\\header' )
			->twice()
			->withArgs(
				static function( string $header, bool $replace ): bool {
					return $replace && in_array( $header, [ 'Cache-Control: private, no-store, max-age=0', 'Referrer-Policy: no-referrer' ], true );
				}
			);

		$actions->send_preview_cache_headers();

		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_preview_cache_headers_skip_non_preview_requests(): void {
		$actions = $this->make_actions();

		Functions\expect( 'get_query_var' )
			->once()
			->with( 'previewshare_token' )
			->andReturn( '' );
		Functions\expect( 'PreviewShare\\Admin\\nocache_headers' )->never();
		Functions\expect( 'PreviewShare\\Admin\\header' )->never();

		$actions->send_preview_cache_headers();

		$this->assertTrue( true );
	}

	public function test_robots_protection_covers_zero_like_token_values(): void {
		$actions = $this->make_actions();

		Functions\expect( 'get_query_var' )
			->twice()
			->with( 'previewshare_token' )
			->andReturn( '0' );
		Functions\when( 'PreviewShare\Admin\headers_sent' )->justReturn( false );
		Functions\expect( 'PreviewShare\Admin\header' )
			->with( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex', true )
			->once();

		$actions->send_preview_robots_header();

		$this->assertTrue( $actions->filter_preview_robots( [] )['noindex'] );
	}

	public function test_maybe_handle_preview_request_sets_main_query_for_valid_draft(): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$actions = $this->make_actions( $storage );
		$query   = new WP_Query();
		$post    = new WP_Post(
			[
				'ID'          => 42,
				'post_type'   => 'post',
				'post_status' => 'draft',
			]
		);

		Functions\expect( 'is_admin' )->once()->andReturn( false );
		Functions\when( 'get_query_var' )->alias(
			static function( string $key ) {
				return 'previewshare_token' === $key ? 'preview-token' : null;
			}
		);
		Functions\when( 'PreviewShare\Admin\headers_sent' )->justReturn( true );
		foreach ( [ 'rel_canonical', 'wp_shortlink_wp_head', 'rest_output_link_wp_head', 'rsd_link', 'wlwmanifest_link' ] as $callback ) {
			Functions\expect( 'remove_action' )->with( 'wp_head', $callback, 10 )->once()->andReturn( true );
		}
		Functions\expect( 'remove_action' )->with( 'wp_head', 'feed_links', 2 )->once()->andReturn( true );
		Functions\expect( 'remove_action' )->with( 'wp_head', 'feed_links_extra', 3 )->once()->andReturn( true );
		Functions\expect( 'remove_action' )->with( 'wp_head', 'wp_oembed_add_discovery_links', 4 )->once()->andReturn( true );
		Functions\expect( 'remove_action' )->with( 'wp_head', 'wp_oembed_add_discovery_links', 10 )->once()->andReturn( true );
		Functions\expect( 'remove_action' )->with( 'template_redirect', 'wp_shortlink_header', 11 )->once()->andReturn( true );
		Functions\expect( 'remove_action' )->with( 'template_redirect', 'rest_output_link_header', 11 )->once()->andReturn( true );
		Functions\expect( 'get_post_meta' )
			->once()
			->with( 42, '_previewshare_enabled', true )
			->andReturn( true );
		Functions\expect( 'get_post' )
			->once()
			->with( 42 )
			->andReturn( $post );
		$this->mock_supported_post_types();

		$storage->shouldReceive( 'get_post_id_by_token' )
			->never();
		$storage->shouldReceive( 'get_token_diagnostic' )
			->once()
			->with( 'preview-token' )
			->andReturn(
				[
					'reason_code' => 'active',
					'post_id'     => 42,
					'status'      => 'active',
				]
			);
		$storage->shouldNotReceive( 'get_token_meta' );
		$storage->shouldReceive( 'record_resolved_token_view' )
			->once()
			->with( 'preview-token', 42 )
			->andReturn( true );

		$actions->maybe_handle_preview_request( $query );

		$this->assertSame( 42, $query->query_vars['p'] );
		$this->assertSame( 'post', $query->query_vars['post_type'] );
		$this->assertSame( [ 'publish', 'future', 'draft', 'pending', 'private' ], $query->query_vars['post_status'] );
		$this->assertTrue( $query->query_vars['ignore_sticky_posts'] );
		$this->assertTrue( $query->is_singular );
		$this->assertTrue( $query->is_single );
		$this->assertFalse( $query->is_page );
		$this->assertSame( $post, $query->queried_object );
		$this->assertSame( 42, $query->queried_object_id );
		$this->assertSame( 1, $query->found_posts );
		$this->assertSame( 1, $query->post_count );
	}

	/**
	 * @dataProvider alternate_preview_formats
	 */
	public function test_preview_request_rejects_alternate_formats( string $format ): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$storage->shouldNotReceive( 'get_token_diagnostic' );
		$actions = $this->make_actions( $storage );
		$query   = new WP_Query();
		if ( 'embed' === $format ) {
			$query->set( 'embed', 'true' );
		} else {
			$query->$format = true;
		}

		Functions\expect( 'is_admin' )->once()->andReturn( false );
		Functions\when( 'get_query_var' )->justReturn( 'preview-token' );
		Functions\when( 'PreviewShare\Admin\headers_sent' )->justReturn( false );
		Functions\when( 'PreviewShare\Admin\nocache_headers' )->justReturn( null );
		Functions\expect( 'PreviewShare\Admin\header' )->with( 'Cache-Control: private, no-store, max-age=0', true )->once();
		Functions\expect( 'PreviewShare\Admin\header' )->with( 'Referrer-Policy: no-referrer', true )->once();
		Functions\expect( 'PreviewShare\Admin\header' )->with( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex', true )->once();
		Functions\when( 'esc_html__' )->returnArg( 1 );
		$this->expect_private_error_headers();
		Functions\expect( 'wp_die' )
			->with( '', 'Preview link unavailable', [ 'response' => 404 ] )
			->once()
			->andThrow( new \RuntimeException( 'preview format unavailable' ) );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'preview format unavailable' );

		$actions->maybe_handle_preview_request( $query );
	}

	/**
	 * @return array<string,array{string}>
	 */
	public static function alternate_preview_formats(): array {
		return [
			'feed'      => [ 'is_feed' ],
			'embed'     => [ 'embed' ],
			'trackback' => [ 'is_trackback' ],
		];
	}

	public function test_maybe_handle_preview_request_maps_revoked_token_to_internal_failure_reason(): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$actions = $this->make_actions( $storage );
		$query   = new WP_Query();

		Functions\expect( 'is_admin' )->once()->andReturn( false );
		Functions\when( 'get_query_var' )->alias(
			static function( string $key ) {
				return 'previewshare_token' === $key ? 'revoked-token' : null;
			}
		);
		Functions\when( 'PreviewShare\Admin\headers_sent' )->justReturn( true );
		$this->mock_preview_failure_functions( 'token_revoked', 42 );

		$storage->shouldReceive( 'get_token_diagnostic' )
			->once()
			->with( 'revoked-token' )
			->andReturn(
				[
					'reason_code' => 'token_revoked',
					'post_id'     => 42,
					'status'      => 'revoked',
				]
			);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'preview failed' );

		$actions->maybe_handle_preview_request( $query );
	}

	public function test_maybe_handle_preview_request_maps_disabled_link_to_internal_failure_reason(): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$actions = $this->make_actions( $storage );
		$query   = new WP_Query();

		Functions\expect( 'is_admin' )->once()->andReturn( false );
		Functions\when( 'get_query_var' )->alias(
			static function( string $key ) {
				return 'previewshare_token' === $key ? 'disabled-token' : null;
			}
		);
		Functions\when( 'PreviewShare\Admin\headers_sent' )->justReturn( true );
		Functions\expect( 'get_post_meta' )
			->once()
			->with( 43, '_previewshare_enabled', true )
			->andReturn( false );
		$this->mock_preview_failure_functions( 'link_disabled', 43 );

		$storage->shouldReceive( 'get_token_diagnostic' )
			->once()
			->with( 'disabled-token' )
			->andReturn(
				[
					'reason_code' => 'active',
					'post_id'     => 43,
					'status'      => 'active',
				]
			);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'preview failed' );

		$actions->maybe_handle_preview_request( $query );
	}

	public function test_maybe_handle_preview_request_maps_missing_post_to_internal_failure_reason(): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$actions = $this->make_actions( $storage );
		$query   = new WP_Query();

		Functions\expect( 'is_admin' )->once()->andReturn( false );
		Functions\when( 'get_query_var' )->alias(
			static function( string $key ) {
				return 'previewshare_token' === $key ? 'missing-post-token' : null;
			}
		);
		Functions\when( 'PreviewShare\Admin\headers_sent' )->justReturn( true );
		Functions\expect( 'get_post_meta' )
			->once()
			->with( 44, '_previewshare_enabled', true )
			->andReturn( true );
		Functions\expect( 'get_post' )
			->once()
			->with( 44 )
			->andReturn( null );
		$this->mock_preview_failure_functions( 'missing_post', 44 );

		$storage->shouldReceive( 'get_token_diagnostic' )
			->once()
			->with( 'missing-post-token' )
			->andReturn(
				[
					'reason_code' => 'active',
					'post_id'     => 44,
					'status'      => 'active',
				]
			);
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'preview failed' );

		$actions->maybe_handle_preview_request( $query );
	}

	public function test_maybe_handle_preview_request_maps_unsupported_status_to_internal_failure_reason(): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$actions = $this->make_actions( $storage );
		$query   = new WP_Query();
		$post    = new WP_Post(
			[
				'ID'          => 45,
				'post_type'   => 'post',
				'post_status' => 'trash',
			]
		);

		Functions\expect( 'is_admin' )->once()->andReturn( false );
		Functions\when( 'get_query_var' )->alias(
			static function( string $key ) {
				return 'previewshare_token' === $key ? 'trash-token' : null;
			}
		);
		Functions\when( 'PreviewShare\Admin\headers_sent' )->justReturn( true );
		Functions\expect( 'get_post_meta' )
			->once()
			->with( 45, '_previewshare_enabled', true )
			->andReturn( true );
		Functions\expect( 'get_post' )
			->once()
			->with( 45 )
			->andReturn( $post );
		$this->mock_supported_post_types();
		$this->mock_preview_failure_functions( 'unsupported_post_status', 45 );

		$storage->shouldReceive( 'get_token_diagnostic' )
			->once()
			->with( 'trash-token' )
			->andReturn(
				[
					'reason_code' => 'active',
					'post_id'     => 45,
					'status'      => 'active',
				]
			);
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'preview failed' );

		$actions->maybe_handle_preview_request( $query );
	}

	private function make_actions( ?PostMetaStorage $storage = null ): Actions {
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );

		return new Actions( $storage ?: Mockery::mock( PostMetaStorage::class ) );
	}

	private function mock_supported_post_types(): void {
		Functions\expect( 'get_post_types' )
			->twice()
			->with( [ 'public' => true ], 'objects' )
			->andReturn(
				[
					'post' => (object) [
						'label'  => 'Posts',
						'labels' => (object) [ 'singular_name' => 'Post' ],
					],
				]
			);
		Functions\expect( 'is_post_type_viewable' )->twice()->andReturn( true );
		Functions\when( 'get_option' )->alias(
			static function( string $option, $default = false ) {
				$values = [
					'previewshare_post_types'        => [ 'post' ],
					'previewshare_default_ttl_hours' => 6,
					'previewshare_enable_logging'    => false,
					'previewshare_enable_caching'    => true,
				];

				return $values[ $option ] ?? $default;
			}
		);
	}

	private function expect_private_error_headers(): void {
		$active = null;
		Functions\when( 'add_filter' )->alias(
			static function( string $hook, callable $callback ) use ( &$active ): bool {
				if ( 'nocache_headers' === $hook ) {
					$active = $callback;
				}
				return true;
			}
		);
		Functions\expect( 'remove_filter' )
			->once()
			->withArgs(
				static function( string $hook, callable $callback, int $priority ) use ( &$active ): bool {
					$legacy  = [ 'Cache-Control' => 'no-cache, must-revalidate, max-age=0' ];
					$current = [ 'Cache-Control' => 'no-store, private, no-cache' ];
					return 'nocache_headers' === $hook && 10 === $priority && $active === $callback
						&& 'no-cache, must-revalidate, max-age=0, no-store, private' === $callback( $legacy )['Cache-Control']
						&& $current === $callback( $current );
				}
			)
			->andReturn( true );
	}

	private function mock_preview_failure_functions( string $reason_code, int $post_id ): void {
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'get_option' )->alias(
			static function( string $option, $default = false ) {
				$values = [
					'previewshare_enable_logging'    => false,
					'previewshare_post_types'        => [ 'post' ],
					'previewshare_default_ttl_hours' => 6,
					'previewshare_enable_caching'    => true,
				];

				return $values[ $option ] ?? $default;
			}
		);
		Functions\expect( 'do_action' )
			->once()
			->with( 'previewshare_preview_request_failed', $reason_code, $post_id )
			->andReturn( null );
		$this->expect_private_error_headers();
		Functions\expect( 'wp_die' )
			->once()
			->withArgs(
				static function( string $message, string $title, array $args ): bool {
					return str_contains( $message, 'Preview link unavailable' )
						&& ! str_contains( $message, 'revoked-token' )
						&& 'Preview link unavailable' === $title
						&& [ 'response' => 410 ] === $args;
				}
			)
			->andThrow( new \RuntimeException( 'preview failed' ) );
	}
}
