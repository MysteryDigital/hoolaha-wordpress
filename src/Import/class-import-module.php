<?php
/**
 * Import area entry point.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Import;

use Hoolaha\Api\Articles_Api;
use Hoolaha\Connection\Connection_Status;

defined( 'ABSPATH' ) || exit;

/**
 * Registers every Import hook. Everything here is admin-only.
 */
class Import_Module {

	/**
	 * Store dependencies.
	 *
	 * @param Articles_Api      $articles Articles API.
	 * @param Connection_Status $status   Connection state.
	 */
	public function __construct( private Articles_Api $articles, private Connection_Status $status ) {}

	/** Register hooks. Called on every request. */
	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		$settings = new Import_Settings();
		$importer = new Importer( $this->articles, $settings, new Media_Sideload(), new Markdown_To_Blocks() );
		$settings->register();
		( new Articles_Screen( $this->articles, $this->status, $importer ) )->register();
	}
}
