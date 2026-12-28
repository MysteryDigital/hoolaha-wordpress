<?php
/**
 * Autoloader: Hoolaha\Area\Some_Name maps to src/Area/class-some-name.php
 * (or interface-/trait- prefixed). The plugin has no runtime dependencies.
 *
 * @package Hoolaha
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $name ): void {
		if ( 0 !== strpos( $name, 'Hoolaha\\' ) ) {
			return;
		}
		$parts = explode( '\\', substr( $name, 8 ) );
		$leaf  = strtolower( str_replace( '_', '-', (string) array_pop( $parts ) ) );
		$dir   = __DIR__ . '/' . implode( '/', $parts ) . ( $parts ? '/' : '' );
		foreach ( array( 'class', 'interface', 'trait' ) as $kind ) {
			if ( is_readable( "{$dir}{$kind}-{$leaf}.php" ) ) {
				require_once "{$dir}{$kind}-{$leaf}.php";
				return;
			}
		}
	}
);
