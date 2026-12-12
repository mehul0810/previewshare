import { select } from '@wordpress/data';

export function preserveSharingOnEditorSave( options, next ) {
	const meta = options.data?.meta;
	if (
		! meta ||
		! Object.prototype.hasOwnProperty.call(
			meta,
			'_previewshare_enabled'
		) ||
		! [ 'POST', 'PUT', 'PATCH' ].includes( options.method ) ||
		! options.path
	) {
		return next( options );
	}

	const editor = select( 'core/editor' );
	if ( ! editor?.isSavingPost() ) {
		return next( options );
	}

	const postId = editor.getCurrentPostId();
	const postType = select( 'core' ).getPostType(
		editor.getCurrentPostType()
	);
	if ( ! postId || ! postType?.rest_base ) {
		return next( options );
	}

	const postPath = `/${ postType.rest_namespace || 'wp/v2' }/${
		postType.rest_base
	}/${ postId }`;
	const path = options.path.split( '?' )[ 0 ].replace( /\/$/, '' );
	if ( path !== postPath && path !== postPath + '/autosaves' ) {
		return next( options );
	}

	// Core merges post metadata before saving. Its snapshot can predate a
	// PreviewShare REST action or a link created by a different editor.
	const savedMeta = { ...meta };
	delete savedMeta._previewshare_enabled;
	return next( {
		...options,
		data: { ...options.data, meta: savedMeta },
	} );
}
