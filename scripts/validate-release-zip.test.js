const { execFileSync, spawnSync } = require( 'child_process' );
const { mkdtempSync, mkdirSync, rmSync, writeFileSync } = require( 'fs' );
const { tmpdir } = require( 'os' );
const { join } = require( 'path' );

const requiredPaths = [
	'previewshare.php',
	'composer.json',
	'readme.txt',
	'license.txt',
	'config/constants.php',
	'src/Plugin.php',
	'assets/dist/js/previewshare-editor.js',
	'assets/dist/js/previewshare-editor.asset.php',
	'assets/dist/js/previewshare-settings.js',
	'assets/dist/js/previewshare-settings.asset.php',
	'assets/dist/js/previewshare-dataviews.abcdef01.min.js',
	'assets/dist/js/previewshare.min.js',
	'languages/previewshare.pot',
	'vendor/autoload.php',
];
const defaultPotContent = [
	'msgid "Settings saved."',
	'msgid "Access extended by 24 hours. New expiry: %s."',
	'',
].join( '\n' );
const defaultSettingsAssetContent =
	"<?php return array('dependencies' => array('react', 'react-dom'), 'version' => 'test');";

function writeFixtureZip(
	extraFiles,
	potContent,
	settingsAssetContent,
	omit = []
) {
	const tempDirectory = mkdtempSync(
		join( tmpdir(), 'previewshare-zip-test-' )
	);
	const pluginDirectory = join( tempDirectory, 'previewshare' );

	for ( const file of [ ...requiredPaths, ...extraFiles ].filter(
		( path ) => ! omit.includes( path )
	) ) {
		const path = join( pluginDirectory, file );
		let content = '';

		if ( file === 'languages/previewshare.pot' ) {
			content = potContent ?? defaultPotContent;
		} else if ( file === 'assets/dist/js/previewshare-settings.js' ) {
			content = 'previewshare-dataviews.abcdef01.min.js';
		} else if (
			file === 'assets/dist/js/previewshare-settings.asset.php'
		) {
			content = settingsAssetContent ?? defaultSettingsAssetContent;
		}

		mkdirSync( join( path, '..' ), { recursive: true } );
		writeFileSync( path, content );
	}

	const zipPath = join( tempDirectory, 'previewshare.zip' );
	execFileSync( 'zip', [ '-qr', zipPath, 'previewshare' ], {
		cwd: tempDirectory,
	} );

	return { tempDirectory, zipPath };
}

describe( 'release ZIP validation', () => {
	test( 'rejects a package without the lazy inventory chunk', () => {
		const { tempDirectory, zipPath } = writeFixtureZip(
			[],
			undefined,
			undefined,
			[ 'assets/dist/js/previewshare-dataviews.abcdef01.min.js' ]
		);
		try {
			const result = spawnSync(
				'bash',
				[ 'scripts/validate-release-zip.sh', zipPath ],
				{ cwd: process.cwd(), encoding: 'utf8' }
			);
			expect( result.status ).toBe( 1 );
			expect( result.stderr ).toContain(
				'Release zip is missing the settings inventory chunk.'
			);
		} finally {
			rmSync( tempDirectory, { recursive: true, force: true } );
		}
	} );

	test( 'requires the complete settings translation template', () => {
		const { tempDirectory, zipPath } = writeFixtureZip( [], '' );

		try {
			const result = spawnSync(
				'bash',
				[ 'scripts/validate-release-zip.sh', zipPath ],
				{
					cwd: process.cwd(),
					encoding: 'utf8',
				}
			);

			expect( result.status ).toBe( 1 );
			expect( result.stderr ).toContain(
				'Release zip translation template is missing:'
			);
		} finally {
			rmSync( tempDirectory, { recursive: true, force: true } );
		}
	} );

	test.each( [
		'react-jsx-runtime',
		'wp-primitives',
		'wp-private-apis',
		'wp-theme',
	] )(
		'rejects script dependency %s missing from WordPress 5.8',
		( dependency ) => {
			const { tempDirectory, zipPath } = writeFixtureZip(
				[],
				undefined,
				`<?php return array('dependencies' => array('${ dependency }'));`
			);

			try {
				const result = spawnSync(
					'bash',
					[ 'scripts/validate-release-zip.sh', zipPath ],
					{
						cwd: process.cwd(),
						encoding: 'utf8',
					}
				);

				expect( result.status ).toBe( 1 );
				expect( result.stderr ).toContain(
					'Settings bundle depends on a script handle that WordPress 5.8 does not register.'
				);
			} finally {
				rmSync( tempDirectory, { recursive: true, force: true } );
			}
		}
	);

	test.each( [ '.nvmrc', '.wp-env.json', '.wp-env.override.json' ] )(
		'rejects %s in the release ZIP',
		( filename ) => {
			const { tempDirectory, zipPath } = writeFixtureZip( [ filename ] );

			try {
				const result = spawnSync(
					'bash',
					[ 'scripts/validate-release-zip.sh', zipPath ],
					{
						cwd: process.cwd(),
						encoding: 'utf8',
					}
				);

				expect( result.status ).toBe( 1 );
				expect( result.stderr ).toContain(
					'Release zip contains development-only files.'
				);
			} finally {
				rmSync( tempDirectory, { recursive: true, force: true } );
			}
		}
	);
} );
