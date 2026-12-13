<?php
/**
 * PSR-4 loader for plugin installs without Composer.
 *
 * @package WebhookHub
 */

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'WebhookHub\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);
