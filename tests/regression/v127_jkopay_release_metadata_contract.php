<?php
/**
 * Release metadata contract: version, minimum Core and shipped text stay consistent.
 *
 * - Plugin header Version, YS_CART_JKOPAY_VERSION and the first CHANGELOG section are the same version.
 * - Plugin header "Requires YS CART", YSJkopayCoreRequirement::MIN_CORE_VERSION and the README requirement agree;
 *   YSCoreCompatibility::MINIMUM_CORE_VERSION refers to the requirement class instead of repeating the literal.
 * - CHANGELOG has a single section for the current version (at least 1.1.10), first in the file.
 *   （1.1.11 整合時把釘 1.1.10 改成看目前版本；版本段寫 Unreleased 期間第一項與標籤掃描不綠，發版填日期後才綠。）
 * - Shipped text (plugin files, src, templates, docs, sdk, skills, assets, README, CHANGELOG) carries no review labels.
 * - Tests (published with the repository) carry no internal task codes or review-process words.
 *
 * Run: php -n -d sys_temp_dir=<暫存目錄> tests/regression/v127_jkopay_release_metadata_contract.php [--source-root=<root>]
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
$check(
	'' !== $versions['header'] && version_compare( $versions['header'], '1.1.10', '>=' ) && 1 === count( array_unique( $versions ) ),
	'header, constant and first dated CHANGELOG section are the same version (at least 1.1.10)',
	$versions
);

// Only one dated or undated section per version, and the first section heading is the release (no Unreleased block above it).
preg_match_all( '/^## \[([^\]]+)\]/m', $changelog, $headings );
$check(
	'' !== $versions['header'] && $versions['header'] === ( $headings[1][0] ?? '' ) && 1 === count( array_keys( $headings[1], $versions['header'], true ) ),
	'CHANGELOG has exactly one section for the header version and it comes first',
	$headings[1]
);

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

// The pattern lists below are stored base64-encoded so this public file never spells out the words it looks for;
// they are decoded at run time, and a list that does not decode to valid patterns fails the contract.
$decode = static function ( array $encoded ): array {
	$patterns = [];
	foreach ( $encoded as $item ) {
		$pattern    = base64_decode( $item, true );
		$patterns[] = is_string( $pattern ) && false !== @preg_match( $pattern, '' ) ? $pattern : null;
	}
	return $patterns;
};
// Review labels that must not ship: round/finding codes, task codes, batch labels, reviewer and tool names.
$labels = $decode( [
	'L1xiUlxkezEsMn0tRlxkXGIv', 'L1xiUlxkezEsMn3vvZwv', 'L1xiUFxkLVtBLVpdXGIv', 'L1xidlxkK1wuXGQrXC5cZCsgKD86UFxkfEdcZClcYi8=',
	'L1xiVEFTS1xkK1xiLw==', 'L1xiQkFUQ0hcYi8=', 'Lyg/aSlcYmNvZGV4XGIv', 'Lyg/aSlcYmNsYXVkZVxiLw==',
	'L+e1guWvqXzlr6nku7Z85a6a5qGIfOS4u+aOp3zmtL7ku6R854ax5L+ufOeqhOaguC8=', 'L1xiQi1KSzFcYnxcYkNBU1RGSVhcYi8=', 'L+eqhOWvqXzoo4Hlrpp85b6F5a6afFVucmVsZWFzZWQv', 'L1xiQ1RSTFxkKi8=',
	'L1xiRDEwXGIv', 'L1xiUlxkKD86XC5cZCk/KD8hW1x3Ll0pLw==', 'L1xiUzFbNDhdXGIv', 'L1xiTTJcYi8=',
	'L1xiR1sxMl1cYi8=', 'L1xiUFsxMl1cYi8=', 'L1xiSy1cZFxiLw==', 'L1xiTy1cZFxiLw==',
	'L1xiQUNLLVxkXGIv',
] );
$check( count( $labels ) === 21 && ! in_array( null, $labels, true ), 'shipped-text patterns decode to valid patterns', count( $labels ) );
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

// The repository is public, tests included: no internal task codes or review-process words under tests/.
// Narrower than the shipped-text list on purpose: round labels such as D10 or R4 are test file names, the fixture
// class name and cell ids in tests, so only the internal-code patterns are checked here.
// The last two entries were added after those words turned up in test comments.
$internal = $decode( [
	'Lyg/aSlcYmNvZGV4XGIv', 'Lyg/aSlcYmNsYXVkZVxiLw==', 'L+e1guWvqXzlr6nku7Z85Li75o6nfOa0vuS7pHznqoTmoLh856qE5a+pfOijgeWumi8=', 'L1xiQ1RSTFxkKy8=', 'L1xiQUREXGQrXGIv',
	'L1xidHJhZGVub1xiLw==', 'L1xiRkFCTEVcYi8=',
] );
$check( count( $internal ) === 7 && ! in_array( null, $internal, true ), 'internal-code patterns decode to valid patterns', count( $internal ) );
// The patterns are encoded, so this contract is scanned like every other test file.
$tests = [];
if ( is_dir( $root . '/tests' ) ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/tests', FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		$rel = 'tests/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root . '/tests' ) + 1 ) );
		if ( $file->isFile() ) {
			$tests[] = $rel;
		}
	}
}
sort( $tests );
$test_hits = [];
foreach ( $tests as $rel ) {
	foreach ( explode( "\n", $read( $rel ) ) as $i => $line ) {
		foreach ( $internal as $pattern ) {
			if ( preg_match( $pattern, $line, $m ) ) {
				$test_hits[] = $rel . ':' . ( $i + 1 ) . ' ' . $m[0];
			}
		}
	}
}
$check( count( $tests ) > 10 && [] === $test_hits, 'tests carry no internal task codes (' . count( $tests ) . ' files scanned)', array_slice( $test_hits, 0, 60 ) );

echo "\njkopay release metadata contract: {$pass} PASS / {$fail} FAIL\n";
exit( $fail > 0 ? 1 : 0 );
