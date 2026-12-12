import { select } from '@wordpress/data';
import { preserveSharingOnEditorSave } from './editor-save';

jest.mock( '@wordpress/data', () => ( { select: jest.fn() } ) );

describe( 'PreviewShare metadata on block editor saves', () => {
	const save = {
		path: '/wp/v2/posts/18?_locale=user',
		method: 'PUT',
		data: {
			title: 'Synthetic post',
			meta: { another_plugin: 'new value', _previewshare_enabled: false },
		},
	};
	const isSavingPost = jest.fn();
	const getPostType = jest.fn();
	const next = jest.fn();

	beforeEach( () => {
		isSavingPost.mockReturnValue( true );
		getPostType.mockReturnValue( { rest_base: 'posts' } );
		next.mockReset();
		select.mockImplementation( ( store ) =>
			store === 'core/editor'
				? {
						isSavingPost,
						getCurrentPostId: () => 18,
						getCurrentPostType: () => 'post',
				  }
				: { getPostType }
		);
	} );

	it( 'omits the server-owned flag from a merged metadata save', () => {
		preserveSharingOnEditorSave( save, next );

		expect( next ).toHaveBeenCalledWith( {
			...save,
			data: {
				title: 'Synthetic post',
				meta: { another_plugin: 'new value' },
			},
		} );
		expect( save.data.meta._previewshare_enabled ).toBe( false );
	} );

	it( 'protects the current post autosave in a custom REST namespace', () => {
		getPostType.mockReturnValue( {
			rest_base: 'articles',
			rest_namespace: 'editorial/v1',
		} );
		preserveSharingOnEditorSave(
			{
				...save,
				path: '/editorial/v1/articles/18/autosaves',
				method: 'POST',
			},
			next
		);

		expect( next.mock.calls[ 0 ][ 0 ].data.meta ).toEqual( {
			another_plugin: 'new value',
		} );
	} );

	it( 'preserves requests to other posts and outside a core editor save', () => {
		const another = { ...save, path: '/wp/v2/posts/21' };
		preserveSharingOnEditorSave( another, next );
		expect( next.mock.calls[ 0 ][ 0 ] ).toBe( another );

		isSavingPost.mockReturnValue( false );
		preserveSharingOnEditorSave( save, next );
		expect( next.mock.calls[ 1 ][ 0 ] ).toBe( save );
	} );
} );
