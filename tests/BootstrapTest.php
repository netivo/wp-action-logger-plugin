<?php

declare( strict_types=1 );

namespace Netivo\ActionLoggerMU\Tests;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The plugin has no Composer autoloader at runtime: every class is loaded by an
 * explicit require_once in netivo-action-logger-mu.php. The test suite uses the
 * Composer autoloader, so a file missing from that list passes every other test
 * and only fails on a live site. This test keeps the list and src/ in step.
 */
final class BootstrapTest extends TestCase {

	public function test_plugin_file_requires_every_source_file(): void {
		$root      = dirname( __DIR__ );
		$bootstrap = (string) file_get_contents( $root . '/netivo-action-logger-mu.php' );

		preg_match_all( "~require_once __DIR__ \. '/(src/[^']+\.php)';~", $bootstrap, $matches );
		$required = $matches[1];

		$sources  = [];
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', RecursiveDirectoryIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file instanceof SplFileInfo && 'php' === $file->getExtension() ) {
				$sources[] = 'src/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root . '/src/' ) ) );
			}
		}

		self::assertSame( [], array_values( array_diff( $sources, $required ) ), 'Source files not required by netivo-action-logger-mu.php.' );
		self::assertSame( [], array_values( array_diff( $required, $sources ) ), 'netivo-action-logger-mu.php requires files that do not exist.' );
	}
}
