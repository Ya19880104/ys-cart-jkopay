<?php
/**
 * Release metadata contract: version, minimum Core and shipped text stay consistent.
 *
 * - Plugin header Version, YS_CART_JKOPAY_VERSION and the first CHANGELOG section are the same version.
 * - Plugin header "Requires YS CART", YSJkopayCoreRequirement::MIN_CORE_VERSION and the README requirement agree;
 *   YSCoreCompatibility::MINIMUM_CORE_VERSION refers to the requirement class instead of repeating the literal.
 * - CHANGELOG has a single 1.1.10 section, first in the file.
 * - Shipped text (plugin files, src, templates, docs, sdk, skills, assets, README, CHANGELOG) carries no review labels.
 *
 * Run: php -n -d sys_temp_dir=G:/tmp tests/regression/v127_jkopay_release_metadata_contract.php [--source-root=<root>]
 */
declare( strict_types = 1 );

$root = dirname( __DIR__, 2 );
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( str_starts_with( $arg, '--source-root=' ) ) {
		$root = rtrim( substr( $arg, 14 ), '/\\' );
	}
}
$read = static fn( string $rel ): string => str_replace( "\r\n", "\n", (string) @file_get_contents( $root . '/' . $rel ) );

$pass = 0;
$fail = 0;
$check = static function ( bool $ok, string $label, mixed $actual = null ) use ( &$pass, &$fail ): void {
	if ( $ok ) {
		++$pass;
		echo "[PASS] {$label}\n";
		return;
	}
	++$fail;
	echo "[FAIL] {$label} " . json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
};

$main        = $read( 'ys-cart-jkopay.php' );
$changelog   = $read( 'CHANGELOG.md' );
$readme      = $read( 'README.md' );
$compat      = $read( 'src/YSCoreCompatibility.php' );
$requirement = $read( 'src/Gateway/Jkopay/YSJkopayCoreRequirement.php' );

preg_match( '/^[ \t]*\*[ \t]*Version:[ \t]*([0-9.]+)[ \t]*$/m', $main, $header );
preg_match( "/define\\(\\s*'YS_CART_JKOPAY_VERSION',\\s*'([0-9.]+)'\\s*\\)/", $main, $constant );
preg_match( '/^## \[([0-9.]+)\] - \d{4}-\d{2}-\d{2}$/m', $changelog, $section );
$versions = [ 'header' => $header[1] ?? '', 'constant' => $constant[1] ?? '', 'changelog' => $section[1] ?? '' ];
$check( '1.1.10' === $versions['header'] && 1 === count( array_unique( $versions ) ), 'header, constant and first CHANGELOG section are 1.1.10', $versions );

// Only one dated or undated section per version, and the first section heading is the release (no Unreleased block above it).
preg_match_all( '/^## \[([^\]]+)\]/m', $changelog, $headings );
$check( '1.1.10' === ( $headings[1][0] ?? '' ) && 1 === count( array_keys( $headings[1], '1.1.10', true ) ), 'CHANGELOG has exactly one 1.1.10 section and it comes first', $headings[1] );

// The minimum Core literal lives in one place (the checkout/send gate); the admin-notice class refers to it.
preg_match( '/^[ \t]*\*[ \t]*Requires YS CART:[ \t]*([0-9.]+)[ \t]*$/m', $main, $requires );
preg_match( "/MIN_CORE_VERSION\\s*=\\s*'([0-9.]+)'/", $requirement, $minimum );
preg_match( '/^- YS CART ([0-9.]+)\+$/m', $readme, $readme_min );
$floors = [ 'header' => $requires[1] ?? '', 'class' => $minimum[1] ?? '', 'readme' => $readme_min[1] ?? '' ];
$check( '2.69.9' === $floors['header'] && 1 === count( array_unique( $floors ) ), 'minimum Core 2.69.9 agrees in header, core requirement class and README', $floors );
$check(
	(
		1 === preg_match( '/MINIMUM_CORE_VERSION\s*=\s*\\\\?YangSheep\\\\YSCartJkopay\\\\Gateway\\\\Jkopay\\\\YSJkopayCoreRequirement::MIN_CORE_VERSION\s*;/', $compat )
		|| (
			1 === preg_match( '/^use YangSheep\\\\YSCartJkopay\\\\Gateway\\\\Jkopay\\\\YSJkopayCoreRequirement;$/m', $compat )
			&& 1 === preg_match( '/MINIMUM_CORE_VERSION\s*=\s*YSJkopayCoreRequirement::MIN_CORE_VERSION\s*;/', $compat )
		)
	)
		&& 0 === preg_match( "/'\\d+\\.\\d+\\.\\d+'/", $compat ),
	'admin-notice compatibility class takes the floor from the core requirement class (no second literal)'
);

// Review labels that must not ship: round/finding codes, task codes, batch labels, reviewer names, AI tool names.
$labels = [
	'/\bR\d{1,2}-F\d\b/', '/\bR\d{1,2}｜/', '/\bP\d-[A-Z]\b/', '/\bv\d+\.\d+\.\d+ (?:P\d|G\d)\b/', '/\bTASK\d+\b/', '/\bBATCH\b/',
	'/(?i)\bcodex\b/', '/(?i)\bclaude\b/', '/終審|審件|定案|主控|派令|熱修|窄核/', '/\bB-JK1\b|\bCASTFIX\b/',
	'/窄審|裁定|待定|Unreleased/', '/\bCTRL\d*/', '/\bD10\b/', '/\bR\d(?:\.\d)?(?![\w.])/', '/\bS1[48]\b/', '/\bM2\b/', '/\bG[12]\b/', '/\bP[12]\b/',
	'/\bK-\d\b/', '/\bO-\d\b/', '/\bACK-\d\b/',
];
$files = [ 'ys-cart-jkopay.php', 'manifest.php', 'index.php', 'README.md', 'CHANGELOG.md' ];
foreach ( [ 'src', 'templates', 'docs', 'sdk', 'skills', 'assets' ] as $dir ) {
	if ( ! is_dir( $root . '/' . $dir ) ) {
		continue;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		if ( $file->isFile() ) {
			$files[] = $dir . '/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root . '/' . $dir ) + 1 ) );
		}
	}
}
sort( $files );
$hits = [];
foreach ( $files as $rel ) {
	foreach ( explode( "\n", $read( $rel ) ) as $i => $line ) {
		foreach ( $labels as $pattern ) {
			if ( preg_match( $pattern, $line, $m ) ) {
				$hits[] = $rel . ':' . ( $i + 1 ) . ' ' . $m[0];
			}
		}
	}
}
$check( count( $files ) > 10 && [] === $hits, 'shipped text carries no review labels (' . count( $files ) . ' files scanned)', array_slice( $hits, 0, 20 ) );

echo "\njkopay release metadata contract: {$pass} PASS / {$fail} FAIL\n";
exit( $fail > 0 ? 1 : 0 );
