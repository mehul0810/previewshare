<?php
/**
 * Preview REST controller tests.
 *
 * @package PreviewShare
 */

namespace PreviewShare\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use PreviewShare\Container;
use PreviewShare\REST\PreviewController;
use PreviewShare\Services\PostMetaStorage;
use PreviewShare\Services\TokenService;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

class PreviewControllerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg( 1 );
	}

	public function test_cursor_inventory_uses_additive_continuation_and_preserves_legacy_route(): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$controller = $this->makeController( $storage );
		$storage->shouldReceive( 'list_tokens_by_cursor' )->once()->with( 25, 'start' )->andReturn( [ 'items' => [], 'total' => 1, 'next_cursor' => 'opaque' ] );
		$storage->shouldReceive( 'list_tokens_checked' )->never();
		$storage->shouldReceive( 'count_tokens_checked' )->never();
		Functions\expect( 'get_current_user_id' )->once()->andReturn( 7 );
		Functions\expect( 'get_option' )->once()->with( 'previewshare_enable_logging', false )->andReturn( false );
		$response = $controller->list_tokens( new WP_REST_Request( [ 'per_page' => 25, 'cursor' => 'start' ] ) );
		self::assertSame( [ 'items' => [], 'total' => 1, 'next_cursor' => 'opaque' ], $response->get_data() );
	}

	public function test_cursor_change_is_returned_as_an_error(): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$controller = $this->makeController( $storage );
		$error = new WP_Error( 'previewshare_inventory_changed', 'Refresh', [ 'status' => 409 ] );
		$storage->shouldReceive( 'list_tokens_by_cursor' )->once()->with( 50, 'cursor' )->andReturn( $error );
		self::assertSame( $error, $controller->list_tokens( new WP_REST_Request( [ 'cursor' => 'cursor' ] ) ) );
	}

	public function test_list_tokens_returns_enriched_response(): void {
		$storage    = Mockery::mock( PostMetaStorage::class );
		$controller = $this->makeController( $storage );

		$storage->shouldReceive( 'list_tokens_checked' )
			->once()
			->with( 25, 2 )
			->andReturn(
				[
					[
						'id'             => 'abc',
						'post_id'        => 42,
						'label'          => 'Client review',
						'created_at'     => 100,
						'expires_at'     => null,
						'revoked'        => false,
						'expired'        => false,
						'status'         => 'active',
						'view_count'     => 3,
						'last_viewed_at' => null,
					],
				]
			);
		$storage->shouldReceive( 'count_tokens_checked' )->once()->andReturn( 1 );
		Functions\expect( '_prime_post_caches' )->once()->with( [ 42 ], false, false );

		Functions\expect( 'get_post' )
			->once()
			->with( 42 )
			->andReturn( new WP_Post( [ 'ID' => 42, 'post_type' => 'post' ] ) );
		Functions\expect( 'get_the_title' )->once()->andReturn( 'Draft post' );
		Functions\expect( 'get_edit_post_link' )
			->once()
			->with( 42, 'raw' )
			->andReturn( 'https://example.test/wp-admin/post.php?post=42&action=edit' );
		Functions\expect( 'get_current_user_id' )->once()->andReturn( 7 );
		Functions\expect( 'get_option' )->once()->with( 'previewshare_enable_logging', false )->andReturn( false );
		Functions\expect( 'do_action' )->never();

		$response = $controller->list_tokens( new WP_REST_Request( [ 'per_page' => 25, 'page' => 2 ] ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Draft post', $response->get_data()['items'][0]['post_title'] );
		$this->assertSame( 'post', $response->get_data()['items'][0]['post_type'] );
		$this->assertSame( 'https://example.test/wp-admin/post.php?post=42&action=edit', $response->get_data()['items'][0]['edit_url'] );
		$this->assertSame( 1, $response->get_data()['total'] );
	}

	/** @dataProvider inventory_failure_stages */
	public function test_unfiltered_inventory_returns_database_errors( string $stage ): void {
		$storage = Mockery::mock( PostMetaStorage::class );
		$controller = $this->makeController( $storage );
		$error = new WP_Error( 'previewshare_inventory_unavailable', 'Unavailable', [ 'status' => 500 ] );
		$storage->shouldReceive( 'list_tokens_checked' )->once()->with( 50, 1 )->andReturn( 'list' === $stage ? $error : [] );
		if ( 'count' === $stage ) {
			$storage->shouldReceive( 'count_tokens_checked' )->once()->andReturn( $error );
		} else {
			$storage->shouldReceive( 'count_tokens_checked' )->never();
		}
		self::assertSame( $error, $controller->list_tokens( new WP_REST_Request( [] ) ) );
	}

	public function inventory_failure_stages(): array {
		return [ 'list failure' => [ 'list' ], 'count failure' => [ 'count' ] ];
	}

	public function test_revoke_by_id_rejects_empty_sanitized_id(): void {
		$controller = $this->makeController();

		$response = $controller->revoke_by_id( new WP_REST_Request( [ 'id' => '###' ] ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'invalid_id', $response->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $response->get_error_data() );
	}

	public function test_delete_by_id_requires_a_strict_hash_and_returns_deleted_revoked_state(): void {
		$storage    = Mockery::mock( PostMetaStorage::class );
		$controller = $this->makeController( $storage );
		$id         = str_repeat( 'a', 64 );
		$storage->shouldReceive( 'delete_token_by_id' )->once()->with( $id )->andReturn( true );

		$response = $controller->delete_by_id( new WP_REST_Request( [ 'id' => $id ] ) );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( [ 'deleted' => true, 'revoked' => true ], $response->get_data() );

		$invalid = $controller->delete_by_id( new WP_REST_Request( [ 'id' => str_repeat( 'g', 64 ) ] ) );
		$this->assertInstanceOf( WP_Error::class, $invalid );
		$this->assertSame( 'invalid_id', $invalid->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $invalid->get_error_data() );
	}

	public function test_delete_route_requires_manage_options(): void {
		$controller = $this->makeController();
		$routes     = [];
		Functions\expect( 'register_rest_route' )->times( 7 )->andReturnUsing(
			static function ( string $namespace, string $route, array $args ) use ( &$routes ): bool {
				$routes[ $route ] = $args;
				return true;
			}
		);
		$controller->register_routes();

		$this->assertSame( 'POST', $routes['/tokens/delete']['methods'] );
		Functions\expect( 'current_user_can' )->once()->with( 'manage_options' )->andReturn( false );
		$this->assertFalse( $routes['/tokens/delete']['permission_callback']() );
	}

	public function test_extend_by_id_returns_the_new_expiry(): void {
		$storage    = Mockery::mock( PostMetaStorage::class );
		$controller = $this->makeController( $storage );
		$new_expiry = time() + ( 27 * HOUR_IN_SECONDS );
		$storage->shouldReceive( 'extend_token_by_id' )
			->once()
			->with( 'abc123' )
			->andReturn( [ 'expires_at' => $new_expiry ] );

		Functions\expect( 'get_current_user_id' )->once()->andReturn( 7 );
		Functions\expect( 'get_option' )
			->once()
			->with( 'previewshare_enable_logging', false )
			->andReturn( false );
		Functions\expect( 'do_action' )->never();

		$response = $controller->extend_by_id( new WP_REST_Request( [ 'id' => 'abc123' ] ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'expires_at' => $new_expiry ], $response->get_data() );
	}

	public function test_extend_by_id_rejects_empty_sanitized_id(): void {
		$controller = $this->makeController();

		$response = $controller->extend_by_id( new WP_REST_Request( [ 'id' => '###' ] ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'invalid_id', $response->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $response->get_error_data() );
	}

	public function test_extend_route_requires_manage_options(): void {
		$controller = $this->makeController();
		$routes     = [];

		Functions\expect( 'register_rest_route' )
			->times( 7 )
			->andReturnUsing(
				static function ( string $namespace, string $route, array $args ) use ( &$routes ): bool {
					$routes[ $route ] = $args;
					return true;
				}
			);

		$controller->register_routes();

		$this->assertSame( 'POST', $routes['/tokens/extend']['methods'] );
		$this->assertTrue( $routes['/tokens/extend']['args']['id']['required'] );
		$this->assertSame( 'string', $routes['/tokens/extend']['args']['id']['type'] );

		Functions\expect( 'current_user_can' )
			->once()
			->with( 'manage_options' )
			->andReturn( false );

		$this->assertFalse( $routes['/tokens/extend']['permission_callback']() );
	}

	public function test_generate_permission_requires_edit_post_capability(): void {
		$controller = $this->makeController();

		Functions\expect( 'current_user_can' )
			->once()
			->with( 'edit_post', 42 )
			->andReturn( false );

		$this->assertFalse( $controller->permission_generate( new WP_REST_Request( [ 'post_id' => 42 ] ) ) );
	}

	public function test_revoke_permission_falls_back_to_manage_options_without_post_id(): void {
		$controller = $this->makeController();

		Functions\expect( 'current_user_can' )
			->once()
			->with( 'manage_options' )
			->andReturn( true );

		$this->assertTrue( $controller->permission_revoke( new WP_REST_Request() ) );
	}

	/**
	 * @return array<string,array{bool,string}>
	 */
	public static function preview_url_formats(): array {
		return [
			'pretty'         => [ true, '/preview/generated-token' ],
			'plain or index' => [ false, '/?previewshare_token=generated-token' ],
		];
	}

	/**
	 * @dataProvider preview_url_formats
	 */
	public function test_generate_stores_token_for_supported_previewable_post( bool $pretty, string $path ): void {
		$storage       = Mockery::mock( PostMetaStorage::class );
		$token_service = Mockery::mock( TokenService::class );
		$controller    = $this->makeController( $storage, $token_service );
		$post          = new WP_Post(
			[
				'ID'          => 42,
				'post_type'   => 'post',
				'post_status' => 'draft',
			]
		);

		Functions\expect( 'get_post' )
			->once()
			->with( 42 )
			->andReturn( $post );
		$this->mockSupportedPostTypes();
		Functions\expect( 'get_post_meta' )
			->once()
			->with( 42, '_previewshare_ttl_hours', true )
			->andReturn( '' );
		Functions\expect( 'update_post_meta' )
			->never()
			->with( 42, '_previewshare_enabled', true );
		Functions\expect( 'home_url' )
			->once()
			->with( $path )
			->andReturn( 'https://example.test' . $path );

		$token_service->shouldReceive( 'generate' )->once()->andReturn( 'generated-token' );
		$storage->shouldReceive( 'get_post_id_by_token' )
			->once()
			->with( 'generated-token' )
			->andReturn( false );
		$storage->shouldReceive( 'store_token' )
			->once()
			->with( 42, 'generated-token', 12, 'Client review', false, false )
			->andReturn( true );

		$previous_rewrite      = $GLOBALS['wp_rewrite'] ?? null;
		$GLOBALS['wp_rewrite'] = Mockery::mock( \WP_Rewrite::class );
		$GLOBALS['wp_rewrite']->shouldReceive( 'using_mod_rewrite_permalinks' )->once()->andReturn( $pretty );

		try {
			$response = $controller->generate(
				new WP_REST_Request(
					[
						'post_id' => 42,
						'label'   => '<b>Client review</b>',
					]
				)
			);
		} finally {
			if ( null === $previous_rewrite ) {
				unset( $GLOBALS['wp_rewrite'] );
			} else {
				$GLOBALS['wp_rewrite'] = $previous_rewrite;
			}
		}

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'https://example.test' . $path, $response->get_data()['url'] );
		$this->assertSame( 'generated-token', $response->get_data()['token'] );
	}

	public function test_generate_returns_error_when_token_storage_fails(): void {
		$storage       = Mockery::mock( PostMetaStorage::class );
		$token_service = Mockery::mock( TokenService::class );
		$controller    = $this->makeController( $storage, $token_service );
		$post          = new WP_Post(
			[
				'ID'          => 42,
				'post_type'   => 'post',
				'post_status' => 'draft',
			]
		);

		Functions\expect( 'get_post' )
			->once()
			->with( 42 )
			->andReturn( $post );
		$this->mockSupportedPostTypes();
		Functions\expect( 'get_post_meta' )
			->once()
			->with( 42, '_previewshare_ttl_hours', true )
			->andReturn( '' );

		$token_service->shouldReceive( 'generate' )->once()->andReturn( 'generated-token' );
		$storage->shouldReceive( 'get_post_id_by_token' )
			->once()
			->with( 'generated-token' )
			->andReturn( false );
		$storage->shouldReceive( 'store_token' )
			->once()
			->with( 42, 'generated-token', 12, 'Client review', false, false )
			->andReturn( false );

		$response = $controller->generate(
			new WP_REST_Request(
				[
					'post_id' => 42,
					'label'   => '<b>Client review</b>',
				]
			)
		);

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'token_storage_failed', $response->get_error_code() );
		$this->assertSame( [ 'status' => 500 ], $response->get_error_data() );
	}

	public function test_generate_rejects_unsupported_post_type(): void {
		$controller = $this->makeController();
		$post       = new WP_Post(
			[
				'ID'          => 55,
				'post_type'   => 'product',
				'post_status' => 'draft',
			]
		);

		Functions\expect( 'get_post' )
			->once()
			->with( 55 )
			->andReturn( $post );
		$this->mockSupportedPostTypes();

		$response = $controller->generate( new WP_REST_Request( [ 'post_id' => 55 ] ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'unsupported_post_type', $response->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $response->get_error_data() );
	}

	public function test_revoke_post_id_uses_post_scoped_storage(): void {
		$storage    = Mockery::mock( PostMetaStorage::class );
		$controller = $this->makeController( $storage );

		$storage->shouldReceive( 'revoke_token_for_post' )
			->once()
			->with( 42 )
			->andReturn( true );

		$response = $controller->revoke( new WP_REST_Request( [ 'post_id' => 42 ] ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['revoked'] );
	}

	public function test_revoke_post_id_propagates_incomplete_storage_revocation(): void {
		Functions\when( '__' )->returnArg( 1 );
		$storage    = Mockery::mock( PostMetaStorage::class );
		$controller = $this->makeController( $storage );
		$storage->shouldReceive( 'revoke_token_for_post' )->once()->with( 42 )->andReturn( false );

		$response = $controller->revoke( new WP_REST_Request( [ 'post_id' => 42 ] ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 500, $response->get_status() );
		$this->assertFalse( $response->get_data()['revoked'] );
	}

	public function test_revoke_requires_token_when_post_id_is_missing(): void {
		$controller = $this->makeController();

		$response = $controller->revoke( new WP_REST_Request() );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'invalid_token', $response->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $response->get_error_data() );
	}

	public function test_update_settings_resets_defaults_when_requested(): void {
		$controller = $this->makeController();

		Functions\expect( 'get_current_user_id' )->once()->andReturn( 9 );
		Functions\expect( 'do_action' )->never();
		Functions\expect( 'get_post_types' )
			->times( 3 )
			->with( [ 'public' => true ], 'objects' )
			->andReturn(
				[
					'post' => (object) [
						'label'  => 'Posts',
						'labels' => (object) [ 'singular_name' => 'Post' ],
					],
				]
			);
		Functions\expect( 'is_post_type_viewable' )->times( 3 )->andReturn( true );
		Functions\expect( 'update_option' )->times( 4 )->andReturn( true );
		Functions\expect( 'get_option' )
			->times( 5 )
			->andReturnUsing(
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

		$response = $controller->update_settings( new WP_REST_Request( [ 'reset_defaults' => true ] ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 6, $response->get_data()['default_ttl_hours'] );
		$this->assertSame( [ 'post' ], $response->get_data()['post_types'] );
	}

	private function makeController( ?PostMetaStorage $storage = null, ?TokenService $token_service = null ): PreviewController {
		Functions\expect( 'add_action' )->once()->with( 'rest_api_init', Mockery::type( 'array' ) );
		Functions\expect( 'did_action' )->once()->with( 'rest_api_init' )->andReturn( 0 );

		$token_service = $token_service ?: new TokenService();
		$storage       = $storage ?: Mockery::mock( PostMetaStorage::class );

		Container::set( 'token_service', $token_service );
		Container::set( 'storage', $storage );

		return new PreviewController( $token_service, $storage );
	}

	private function mockSupportedPostTypes(): void {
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
					'previewshare_default_ttl_hours' => 12,
					'previewshare_enable_logging'    => false,
					'previewshare_enable_caching'    => true,
				];

				return $values[ $option ] ?? $default;
			}
		);
	}
}
