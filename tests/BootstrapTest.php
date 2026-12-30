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

	public function test_plugin_loads_without_composer_autoloader_or_pluggable_functions(): void {
		$plugin_file = dirname( __DIR__ ) . '/netivo-action-logger-mu.php';
		$tmp_script  = sys_get_temp_dir() . '/nt-mu-boot-check-' . bin2hex( random_bytes( 4 ) ) . '.php';
		file_put_contents(
			$tmp_script,
			sprintf(
				"<?php\ndefine('ABSPATH', %s);\nfunction add_action() {}\nfunction did_action() { return 0; }\nrequire %s;\necho 'LOADED_OK';\n",
				var_export( sys_get_temp_dir() . '/', true ),
				var_export( $plugin_file, true )
			)
		);
		try {
			$output = [];
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $tmp_script ) . ' 2>&1', $output, $code );
			self::assertSame( 0, $code, implode( "\n", $output ) );
			self::assertSame( 'LOADED_OK', trim( implode( "\n", $output ) ) );
		} finally {
			@unlink( $tmp_script );
		}
	}
}
