<?php
/**
 * Prefixes the third-party PHP namespaces vendored for this plugin.
 *
 * WordPress plugins share one execution space, so every library bundled by the
 * plugin must use a unique namespace prefix. This script rewrites the standard
 * Composer namespaces of PhpSpreadsheet and its dependencies to the plugin's
 * own `WPFactory\PEIE\Vendor\` prefix.
 *
 * Usage (from the plugin root):
 *    composer update
 *    php composer-build/prefix.php
 *
 * The script:
 *   1. rewrites the third-party package files inside vendor/ in place,
 *   2. deletes dead files,
 *   3. rewrites the generated Composer autoloader maps so they only contain the
 *      prefixed PSR-4 keys (Composer also emits the upstream packages' original
 *      namespace keys, which would make class_exists('PhpOffice\\PhpSpreadsheet\\...')
 *      re-include our prefixed files and fatal).
 *
 * @author WPFactory
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$vendorDir = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__ ) . '/vendor';

// Ordered so the longest/most specific namespaces are rewritten first. Each
// source prefix below is a whole namespace segment and none of them is a
// substring of another, but keeping the PhpSpreadsheet rewrite first means any
// internal references to the smaller libraries are handled afterwards.
$prefixes = array(
	'PhpOffice\\PhpSpreadsheet\\' => 'WPFactory\\PEIE\\Vendor\\PhpOffice\\PhpSpreadsheet\\',
	'Composer\\Pcre\\'             => 'WPFactory\\PEIE\\Vendor\\Composer\\Pcre\\',
	'Psr\\SimpleCache\\'           => 'WPFactory\\PEIE\\Vendor\\Psr\\SimpleCache\\',
	'ZipStream\\'                  => 'WPFactory\\PEIE\\Vendor\\ZipStream\\',
	'Matrix\\'                     => 'WPFactory\\PEIE\\Vendor\\Matrix\\',
	'Complex\\'                    => 'WPFactory\\PEIE\\Vendor\\Complex\\',
);

// "namespace X;" (root namespace, no trailing backslash) declarations.
$rootNamespaces = array(
	'PhpOffice\\PhpSpreadsheet' => 'WPFactory\\PEIE\\Vendor\\PhpOffice\\PhpSpreadsheet',
	'Composer\\Pcre'             => 'WPFactory\\PEIE\\Vendor\\Composer\\Pcre',
	'Psr\\SimpleCache'           => 'WPFactory\\PEIE\\Vendor\\Psr\\SimpleCache',
	'ZipStream'                  => 'WPFactory\\PEIE\\Vendor\\ZipStream',
	'Matrix'                     => 'WPFactory\\PEIE\\Vendor\\Matrix',
	'Complex'                    => 'WPFactory\\PEIE\\Vendor\\Complex',
);

$packageDirs = array(
	'phpoffice/phpspreadsheet',
	'composer/pcre',
	'psr/simple-cache',
	'maennchen/zipstream-php',
	'markbaker/matrix',
	'markbaker/complex',
);

// Tooling / test-only files that must never be shipped. Helper\Handler only
// exists to trigger warnings for PhpSpreadsheet's own PHPUnit suite (it contains
// the date_default_timezone_set call flagged by WordPress.org), and results.sarif
// is a static-analysis artifact. Both are deleted from the vendored copy.
$deadFiles = array(
	'phpoffice/phpspreadsheet/src/PhpSpreadsheet/Helper/Handler.php',
	'maennchen/zipstream-php/results.sarif',
);

$filesRewritten = 0;

foreach ( $packageDirs as $packageDir ) {
	$dir = $vendorDir . '/' . $packageDir;
	if ( ! is_dir( $dir ) ) {
		fwrite( STDERR, "Skipping missing directory: {$dir}" . PHP_EOL );
		continue;
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
	);

	foreach ( $iterator as $file ) {
		if ( 'php' !== strtolower( $file->getExtension() ) ) {
			continue;
		}

		$path     = $file->getPathname();
		$contents = file_get_contents( $path );

		// Idempotency guard: never double-prefix if the script is re-run on an
		// already-prefixed tree.
		if ( false !== strpos( $contents, 'WPFactory\\PEIE\\Vendor\\' ) ) {
			continue;
		}

		$original = $contents;

		foreach ( $prefixes as $from => $to ) {
			$contents = str_replace( $from, $to, $contents );
		}

		foreach ( $rootNamespaces as $from => $to ) {
			$contents = str_replace( 'namespace ' . $from . ';', 'namespace ' . $to . ';', $contents );
		}

		if ( $contents !== $original ) {
			file_put_contents( $path, $contents );
			++$filesRewritten;
		}
	}
}

foreach ( $deadFiles as $deadFile ) {
	$path = $vendorDir . '/' . $deadFile;
	if ( is_file( $path ) && unlink( $path ) ) {
		echo "Deleted {$deadFile}" . PHP_EOL;
	}
}

rewrite_autoloader_maps( $vendorDir );

echo "Rewrote {$filesRewritten} PHP file(s)." . PHP_EOL;

/**
 * Rewrites the Composer autoloader PSR-4 maps so they contain only the prefixed
 * namespaces. Composer generates the upstream packages' original namespace keys
 * as well (e.g. 'PhpOffice\\PhpSpreadsheet\\'); leaving them in place makes the
 * autoloader resolve class_exists('PhpOffice\\PhpSpreadsheet\\IOFactory') to our
 * already-prefixed file and re-include it, causing a "cannot declare class"
 * fatal. See https://github.com/composer/composer/discussions/... for the same
 * problem other prefixed-vendor setups hit.
 *
 * @param string $vendorDir Path to the plugin's vendor directory.
 */
function rewrite_autoloader_maps( $vendorDir ) {
	$psr4File = $vendorDir . '/composer/autoload_psr4.php';

	file_put_contents( $psr4File, <<<'PHP'
<?php

// autoload_psr4.php @generated by Composer (prefixed by WPFactory)

$vendorDir = dirname(__DIR__);
$baseDir = dirname($vendorDir);

return array(
    'WPFactory\\PEIE\\Vendor\\ZipStream\\' => array($vendorDir . '/maennchen/zipstream-php/src'),
    'WPFactory\\PEIE\\Vendor\\Psr\\SimpleCache\\' => array($vendorDir . '/psr/simple-cache/src'),
    'WPFactory\\PEIE\\Vendor\\PhpOffice\\PhpSpreadsheet\\' => array($vendorDir . '/phpoffice/phpspreadsheet/src/PhpSpreadsheet'),
    'WPFactory\\PEIE\\Vendor\\Matrix\\' => array($vendorDir . '/markbaker/matrix/classes/src'),
    'WPFactory\\PEIE\\Vendor\\Composer\\Pcre\\' => array($vendorDir . '/composer/pcre/src'),
    'WPFactory\\PEIE\\Vendor\\Complex\\' => array($vendorDir . '/markbaker/complex/classes/src'),
);
PHP
	);
	echo 'Rewrote autoload_psr4.php' . PHP_EOL;

	$staticFile = $vendorDir . '/composer/autoload_static.php';
	$contents   = file_get_contents( $staticFile );

	$newLengths = <<<'PHP'
    public static $prefixLengthsPsr4 = array (
        'W' => 
        array (
            'WPFactory\\PEIE\\Vendor\\ZipStream\\' => 27,
            'WPFactory\\PEIE\\Vendor\\Psr\\SimpleCache\\' => 33,
            'WPFactory\\PEIE\\Vendor\\PhpOffice\\PhpSpreadsheet\\' => 42,
            'WPFactory\\PEIE\\Vendor\\Matrix\\' => 24,
            'WPFactory\\PEIE\\Vendor\\Composer\\Pcre\\' => 31,
            'WPFactory\\PEIE\\Vendor\\Complex\\' => 25,
        ),
    );
PHP;

	$newDirs = <<<'PHP'
    public static $prefixDirsPsr4 = array (
        'WPFactory\\PEIE\\Vendor\\ZipStream\\' => 
        array (
            0 => __DIR__ . '/..' . '/maennchen/zipstream-php/src',
        ),
        'WPFactory\\PEIE\\Vendor\\Psr\\SimpleCache\\' => 
        array (
            0 => __DIR__ . '/..' . '/psr/simple-cache/src',
        ),
        'WPFactory\\PEIE\\Vendor\\PhpOffice\\PhpSpreadsheet\\' => 
        array (
            0 => __DIR__ . '/..' . '/phpoffice/phpspreadsheet/src/PhpSpreadsheet',
        ),
        'WPFactory\\PEIE\\Vendor\\Matrix\\' => 
        array (
            0 => __DIR__ . '/..' . '/markbaker/matrix/classes/src',
        ),
        'WPFactory\\PEIE\\Vendor\\Composer\\Pcre\\' => 
        array (
            0 => __DIR__ . '/..' . '/composer/pcre/src',
        ),
        'WPFactory\\PEIE\\Vendor\\Complex\\' => 
        array (
            0 => __DIR__ . '/..' . '/markbaker/complex/classes/src',
        ),
    );
PHP;

	$contents = preg_replace_callback(
		'/public static \$prefixLengthsPsr4 = array \(.*?\n    \);/s',
		static function () use ( $newLengths ) {
			return $newLengths;
		},
		$contents,
		1,
		$lengthsCount
	);

	$contents = preg_replace_callback(
		'/public static \$prefixDirsPsr4 = array \(.*?\n    \);/s',
		static function () use ( $newDirs ) {
			return $newDirs;
		},
		$contents,
		1,
		$dirsCount
	);

	if ( $lengthsCount || $dirsCount ) {
		file_put_contents( $staticFile, $contents );
		echo 'Rewrote autoload_static.php' . PHP_EOL;
	}
}
