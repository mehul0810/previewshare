import { createElement, createRoot } from '@wordpress/element';
import { registerPlugin } from '@wordpress/plugins';
import { select, useDispatch, useSelect } from '@wordpress/data';
import './main';

// eslint-disable-next-line import/no-extraneous-dependencies
const React = require( 'react' );
// eslint-disable-next-line import/no-extraneous-dependencies
const { Simulate } = require( 'react-dom/test-utils' );
const { act } = React;

jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );
jest.mock( '@wordpress/editor', () => ( {
	PluginDocumentSettingPanel: ( { children } ) => children,
} ) );
jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );
jest.mock( './wp-components', () => {
	const { createElement: el } = require( '@wordpress/element' );
	return {
		Button: ( { children, disabled, label, onClick } ) =>
			el(
				'button',
				{ disabled, 'aria-label': label, onClick },
				children
			),
		ToggleControl: ( { checked, disabled, label, onChange } ) =>
			el( 'input', {
				type: 'checkbox',
				'aria-label': label,
				checked,
				disabled,
				onChange: ( event ) => onChange( event.target.checked ),
			} ),
		TextControl: ( { label, onChange, readOnly, value, ...rest } ) =>
			el( 'input', {
				'aria-label': rest[ 'aria-label' ] || label,
				value,
				readOnly,
				onChange: onChange
					? ( event ) => onChange( event.target.value )
					: undefined,
			} ),
	};
} );

describe( 'PreviewShare editor sharing state', () => {
	const Panel = registerPlugin.mock.calls[ 0 ][ 1 ].render;
	const apiFetch = jest.fn();
	const createNotice = jest.fn();
	const editPost = jest.fn();
	const tokenMeta = ( activeCount ) => ( {
		meta: { active_count: activeCount, links: [] },
		sharing_enabled: activeCount > 0,
	} );
	let meta;
	let element;
	let root;
	let request;

	const toggle = () =>
		element.querySelector( '[aria-label="Enable Public Preview"]' );
	const url = () => element.querySelector( '[aria-label="Preview URL"]' );
	const button = ( text ) =>
		Array.from( element.querySelectorAll( 'button' ) ).find(
			( candidate ) => candidate.textContent === text
		);

	beforeEach( () => {
		meta = { _previewshare_enabled: false, _previewshare_ttl_hours: 6 };
		const editor = {
			getCurrentPostId: () => 18,
			getCurrentPostType: () => 'post',
			getCurrentPostAttribute: () => 'draft',
			getEditedPostAttribute: ( key ) =>
				key === 'meta' ? meta : 'draft',
		};
		select.mockReturnValue( editor );
		useSelect.mockImplementation( ( map ) => map( select ) );
		editPost.mockReset();
		editPost.mockImplementation( ( update ) => {
			meta = { ...meta, ...update.meta };
		} );
		useDispatch.mockImplementation( ( store ) =>
			store === 'core/editor' ? { editPost } : { createNotice }
		);
		createNotice.mockClear();
		window.wp = { apiFetch };
		window.previewshare_rest = { post_types: [ 'post' ] };
		Object.defineProperty( window.navigator, 'clipboard', {
			configurable: true,
			value: { writeText: jest.fn().mockResolvedValue() },
		} );
		request = ( { path } ) => {
			if ( path.startsWith( '/previewshare/v1/post-meta?' ) ) {
				return Promise.resolve( tokenMeta( 0 ) );
			}
			throw new Error( 'Unexpected request: ' + path );
		};
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( options ) => request( options ) );
		element = document.createElement( 'div' );
		document.body.appendChild( element );
		root = createRoot( element );
		global.React = React;
		global.IS_REACT_ACT_ENVIRONMENT = true;
	} );

	afterEach( async () => {
		await act( async () => root.unmount() );
		element.remove();
		delete window.wp;
		delete window.previewshare_rest;
		delete window.navigator.clipboard;
		delete global.React;
		delete global.IS_REACT_ACT_ENVIRONMENT;
	} );

	async function mount() {
		await act( async () => root.render( createElement( Panel ) ) );
	}

	it( 'does not mark sharing enabled when generation fails', async () => {
		const fetchMeta = request;
		request = ( options ) =>
			options.method === 'POST'
				? Promise.reject( new Error( 'Generation failed' ) )
				: fetchMeta( options );
		await mount();

		await act( async () => toggle().click() );

		expect( meta._previewshare_enabled ).toBe( false );
		expect( toggle().checked ).toBe( false );
		expect( url() ).toBeNull();
		expect( createNotice ).toHaveBeenCalledWith(
			'error',
			'Preview link could not be generated.',
			expect.anything()
		);
	} );

	it( 'preserves newer editor metadata when generation completes', async () => {
		let finishGeneration;
		request = ( options ) =>
			options.method === 'POST'
				? new Promise( ( resolve ) => {
						finishGeneration = resolve;
				  } )
				: Promise.resolve( tokenMeta( finishGeneration ? 1 : 0 ) );
		await mount();
		await act( async () => button( 'Generate & copy' ).click() );
		expect( toggle().disabled ).toBe( true );
		meta = {
			...meta,
			_previewshare_ttl_hours: 24,
			another_plugin: 'latest',
		};

		await act( async () => {
			finishGeneration( { url: 'https://example.test/preview/test' } );
		} );

		expect( meta ).toEqual( {
			_previewshare_enabled: false,
			_previewshare_ttl_hours: 24,
			another_plugin: 'latest',
		} );
		expect( editPost ).not.toHaveBeenCalled();
		expect( toggle().checked ).toBe( true );
		expect( url().value ).toBe( 'https://example.test/preview/test' );
	} );

	it( 'only edits the expiry field when changing expiry', async () => {
		await mount();
		const input = element.querySelector(
			'[aria-label="Public Preview expires in (hours)"]'
		);
		await act( async () => {
			Simulate.change( input, { target: { value: '24' } } );
		} );

		expect( editPost ).toHaveBeenCalledWith( {
			meta: { _previewshare_ttl_hours: 24 },
		} );
	} );

	it( 'keeps the new URL revocable when generation status cannot be refreshed', async () => {
		let generated = false;
		request = ( { path } ) => {
			if ( path === '/previewshare/v1/v2/generate' ) {
				generated = true;
				return Promise.resolve( {
					url: 'https://example.test/preview/test',
				} );
			}
			return generated
				? Promise.reject( new Error( 'Refresh failed' ) )
				: Promise.resolve( tokenMeta( 0 ) );
		};
		await mount();
		await act( async () => button( 'Generate & copy' ).click() );

		expect( url().value ).toBe( 'https://example.test/preview/test' );
		expect( button( 'Revoke all' ).disabled ).toBe( false );
		expect( button( 'Refresh sharing status' ) ).toBeDefined();
		expect( editPost ).not.toHaveBeenCalled();
	} );

	it.each( [ false, true ] )(
		'refreshes an open review after revocation (retry needed: %s)',
		async ( retry ) => {
			let revoked = false;
			let failRefresh = retry;
			const history = () =>
				element.querySelectorAll(
					'.previewshare-panel__review-history li'
				);
			request = async ( { path } ) => {
				if ( path.startsWith( '/previewshare/v1/reviews/history?' ) ) {
					const entries = [ 'Keep this comment' ];
					if ( revoked ) {
						entries.unshift( 'Last response before revocation' );
					}
					return {
						state: 'commented',
						history: entries.map( ( comment, index ) => ( {
							id: entries.length - index,
							response_type: 'comment',
							comment,
							created_at: 1700000000,
						} ) ),
					};
				}
				if ( path === '/previewshare/v1/v2/revoke' ) {
					revoked = true;
					return { revoked: true };
				}
				if ( revoked && failRefresh ) {
					throw new Error( 'Refresh failed' );
				}
				const data = tokenMeta( revoked ? 0 : 1 );
				data.meta.links = [
					{
						id: 'original',
						status: revoked ? 'revoked' : 'active',
						revoked,
					},
				];
				return data;
			};
			await mount();
			await act( async () =>
				button( 'Review settings and history' ).click()
			);
			expect( history() ).toHaveLength( 1 );

			await act( async () => toggle().click() );
			expect( toggle() === null ).toBe( retry );
			expect( button( 'Revoke all' ) ).toBeUndefined();
			expect( history() ).toHaveLength( retry ? 0 : 2 );
			if ( retry ) {
				failRefresh = false;
				await act( async () =>
					button( 'Refresh sharing status' ).click()
				);
			}
			expect( toggle().checked ).toBe( false );
			expect( history() ).toHaveLength( 2 );
			expect( history()[ 0 ].closest( '[hidden]' ) ).toBeNull();
			expect( history()[ 0 ].textContent ).toContain(
				'Last response before revocation'
			);
			expect( history()[ 1 ].textContent ).toContain(
				'Keep this comment'
			);
			expect( element.textContent ).toContain( 'Revoked' );
		}
	);

	it.each( [ 0, 1 ] )(
		'recovers the current sharing state after a failed revoke refresh (%i active)',
		async ( activeCount ) => {
			let refreshFails = false;
			request = ( { path } ) => {
				if ( path === '/previewshare/v1/v2/generate' ) {
					return Promise.resolve( {
						url: 'https://example.test/preview/test',
					} );
				}
				if ( path === '/previewshare/v1/v2/revoke' ) {
					refreshFails = true;
					return Promise.resolve( { revoked: true } );
				}
				return refreshFails
					? Promise.reject( new Error( 'Refresh failed' ) )
					: Promise.resolve( tokenMeta( 1 ) );
			};
			await mount();
			await act( async () => button( 'Generate & copy' ).click() );
			await act( async () => button( 'Revoke all' ).click() );

			expect( url() ).toBeNull();
			expect( toggle() ).toBeNull();
			expect( editPost ).not.toHaveBeenCalled();
			expect( createNotice ).toHaveBeenCalledWith(
				'warning',
				'Preview sharing status could not be refreshed.',
				expect.anything()
			);
			request = () => Promise.resolve( tokenMeta( activeCount ) );
			await act( async () => button( 'Refresh sharing status' ).click() );

			expect( toggle().checked ).toBe( activeCount > 0 );
			// A later save must not replay a sharing state that may be stale.
			expect( editPost ).not.toHaveBeenCalled();
		}
	);
} );
