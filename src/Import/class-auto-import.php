<?php
/**
 * Hourly import of new articles as drafts (story B8).
 *
 * @package Hoolaha
 */

namespace Hoolaha\Import;

use Hoolaha\Activity\Log;
use Hoolaha\Api\Api_Exception;
use Hoolaha\Api\Articles_Api;
use Hoolaha\Connection\Connection_Status;
use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Off by default. Always drafts (B5), at most MAX_PER_RUN a run, and the Importer's dedup keeps it idempotent.
 */
class Auto_Import {

	public const MAX_PER_RUN = 5;

	/**
	 * Store dependencies.
	 *
	 * @param Articles_Api      $articles Articles API.
	 * @param Connection_Status $status   Connection state.
	 * @param Import_Settings   $settings Import settings.
	 * @param Importer          $importer Importer.
	 */
	public function __construct( private Articles_Api $articles, private Connection_Status $status, private Import_Settings $settings, private Importer $importer ) {}

	/** Register hooks. Needed on every request: wp-cron runs on the front end. */
	public function register(): void {
		add_action( Data::CRON_AUTO_IMPORT, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'sync' ), 20 );
		// Turning it off or disconnecting must stop the schedule now, not at the next page view.
		foreach ( array( 'updated_option', 'added_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( $this, 'maybe_sync' ) );
		}
	}

	/**
	 * Re-sync when an option that decides the schedule changes.
	 *
	 * @param string $option Option name.
	 */
	public function maybe_sync( string $option ): void {
		if ( in_array( $option, array( Data::OPTION_IMPORT_SETTINGS, Data::OPTION_BRAND_ID, Data::OPTION_API_KEY, Data::OPTION_CONNECTION ), true ) ) {
			$this->sync();
		}
	}

	/** Schedule the hourly event while it should run, remove it otherwise. */
	public function sync(): void {
		$next = wp_next_scheduled( Data::CRON_AUTO_IMPORT );
		if ( $this->wanted() && false === $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Data::CRON_AUTO_IMPORT );
		} elseif ( ! $this->wanted() && false !== $next ) {
			wp_clear_scheduled_hook( Data::CRON_AUTO_IMPORT );
		}
	}

	/** On, allowed to read articles and a brand set. */
	private function wanted(): bool {
		// articles_enabled() also covers a revoked or publish-only key, which would only fill the log with failed runs.
		return $this->settings->get()['auto_import'] && $this->status->articles_enabled() && '' !== (string) get_option( Data::OPTION_BRAND_ID, '' );
	}

	/** Cron callback. Stops quietly on any Hoolaha error: the next hour tries again. */
	public function run(): void {
		if ( ! $this->wanted() ) {
			return;
		}
		$brand = (string) get_option( Data::OPTION_BRAND_ID, '' );
		try {
			$list = $this->articles->list_articles( $brand );
		} catch ( Api_Exception $e ) {
			Log::add( Log::TYPE_IMPORT, sprintf( /* translators: %s: short error code such as unreachable. */ __( 'Automatic import stopped: %s.', 'hoolaha' ), $e->reason() ) );
			return;
		}

		$known = $this->importer->posts_by_slug( $brand, true );
		$done  = 0;
		foreach ( $list as $article ) {
			if ( $done >= self::MAX_PER_RUN ) {
				break;
			}
			if ( isset( $known[ $article['slug'] ] ) ) {
				continue;
			}
			// Count attempts, not successes: a failing insert must not make the run fetch every article.
			++$done;
			$result = $this->importer->import( $brand, $article['slug'], false, true );
			if ( is_wp_error( $result ) && str_starts_with( (string) $result->get_error_code(), 'hoolaha_api_' ) ) {
				return;
			}
		}
	}
}
