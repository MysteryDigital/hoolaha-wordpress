<?php
/**
 * Import defaults and the optional AI disclosure.
 *
 * @package Hoolaha
 */

namespace Hoolaha\Import;

use Hoolaha\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Option Data::OPTION_IMPORT_SETTINGS, edited on Settings > Hoolaha.
 *
 * @phpstan-type Settings array{status: string, author: int, category: int, tags: string, disclosure_enabled: bool, disclosure_text: string, disclosure_position: string, auto_import: bool}
 */
class Import_Settings {

	private const GROUP    = 'hoolaha_settings';
	private const PAGE     = 'hoolaha';
	private const STATUSES = array( 'draft', 'pending', 'publish' );

	/** Register the option and its section on the Connect settings page. */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/** Option, section and fields. */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			Data::OPTION_IMPORT_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
		add_settings_section(
			'hoolaha_import',
			__( 'Article import', 'hoolaha' ),
			'__return_false',
			self::PAGE,
			array(
				'before_section' => '<div class="hoolaha-card">',
				'after_section'  => '</div>',
			)
		);
		foreach ( array(
			'status'              => __( 'Post status', 'hoolaha' ),
			'author'              => __( 'Author', 'hoolaha' ),
			'category'            => __( 'Category', 'hoolaha' ),
			'tags'                => __( 'Tags', 'hoolaha' ),
			'disclosure_enabled'  => __( 'AI disclosure', 'hoolaha' ),
			'disclosure_text'     => __( 'Disclosure text', 'hoolaha' ),
			'disclosure_position' => __( 'Disclosure position', 'hoolaha' ),
			'auto_import'         => __( 'Automatic import', 'hoolaha' ),
		) as $key => $label ) {
			add_settings_field(
				'hoolaha_import_' . $key,
				$label,
				array( $this, 'render_field' ),
				self::PAGE,
				'hoolaha_import',
				array(
					'key'       => $key,
					'label_for' => 'hoolaha_import_' . $key,
				)
			);
		}
	}

	/**
	 * Defaults. Nothing publishes on its own and no disclosure is added (B5, B7).
	 *
	 * @return Settings
	 */
	public static function defaults(): array {
		return array(
			'status'              => 'draft',
			'author'              => 0,
			'category'            => 0,
			'tags'                => '',
			'disclosure_enabled'  => false,
			'disclosure_text'     => __( 'This article was written with the help of AI.', 'hoolaha' ),
			'disclosure_position' => 'bottom',
			'auto_import'         => false,
		);
	}

	/**
	 * Stored settings merged over the defaults.
	 *
	 * @return Settings
	 */
	public function get(): array {
		$stored = get_option( Data::OPTION_IMPORT_SETTINGS, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::defaults() ) : array() );
	}

	/**
	 * Sanitize every key; anything unknown is dropped.
	 *
	 * @param mixed $input Submitted value.
	 * @return Settings
	 */
	public function sanitize( mixed $input ): array {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();

		$status = isset( $input['status'] ) && is_string( $input['status'] ) ? $input['status'] : 'draft';
		if ( ! in_array( $status, self::STATUSES, true ) || ( 'publish' === $status && ! current_user_can( 'publish_posts' ) ) ) {
			$status = 'draft';
		}

		$author = isset( $input['author'] ) && is_scalar( $input['author'] ) ? absint( $input['author'] ) : 0;
		if ( $author && ! get_userdata( $author ) ) {
			$author = 0;
		}

		$category = isset( $input['category'] ) && is_scalar( $input['category'] ) ? absint( $input['category'] ) : 0;
		if ( $category && ! term_exists( $category, 'category' ) ) {
			$category = 0;
		}

		$tags = isset( $input['tags'] ) && is_string( $input['tags'] ) ? sanitize_text_field( $input['tags'] ) : '';
		$tags = implode( ', ', array_filter( array_map( 'trim', explode( ',', $tags ) ), static fn( string $tag ) => '' !== $tag ) );

		$text = isset( $input['disclosure_text'] ) && is_string( $input['disclosure_text'] ) ? sanitize_text_field( $input['disclosure_text'] ) : '';

		return array(
			'status'              => $status,
			'author'              => $author,
			'category'            => $category,
			'tags'                => $tags,
			'disclosure_enabled'  => ! empty( $input['disclosure_enabled'] ),
			'disclosure_text'     => '' === $text ? $defaults['disclosure_text'] : $text,
			'disclosure_position' => isset( $input['disclosure_position'] ) && 'top' === $input['disclosure_position'] ? 'top' : 'bottom',
			'auto_import'         => ! empty( $input['auto_import'] ),
		);
	}

	/**
	 * Print one field.
	 *
	 * @param array{key?: string} $args Field arguments.
	 */
	public function render_field( array $args ): void {
		$key   = $args['key'] ?? '';
		$value = $this->get();
		$name  = Data::OPTION_IMPORT_SETTINGS . '[' . $key . ']';
		$id    = 'hoolaha_import_' . $key;

		switch ( $key ) {
			case 'status':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" aria-describedby="' . esc_attr( $id ) . '_help">';
				$labels = array(
					'draft'   => __( 'Draft', 'hoolaha' ),
					'pending' => __( 'Pending review', 'hoolaha' ),
					'publish' => __( 'Published', 'hoolaha' ),
				);
				foreach ( $labels as $status => $label ) {
					echo '<option value="' . esc_attr( $status ) . '"' . selected( $value['status'], $status, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select><p class="description" id="' . esc_attr( $id ) . '_help">' . esc_html__( 'Imported articles are drafts unless you choose otherwise here.', 'hoolaha' ) . '</p>';
				break;
			case 'author':
				wp_dropdown_users(
					array(
						'name'            => $name,
						'id'              => $id,
						'selected'        => $value['author'],
						'show_option_all' => __( 'The user who imports', 'hoolaha' ),
						'capability'      => 'edit_posts',
					)
				);
				break;
			case 'category':
				wp_dropdown_categories(
					array(
						'name'            => $name,
						'id'              => $id,
						'selected'        => $value['category'],
						'show_option_all' => __( 'Site default', 'hoolaha' ),
						'hide_empty'      => false,
					)
				);
				break;
			case 'tags':
				echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value['tags'] ) . '" aria-describedby="' . esc_attr( $id ) . '_help" />';
				echo '<p class="description" id="' . esc_attr( $id ) . '_help">' . esc_html__( 'Separate tags with commas.', 'hoolaha' ) . '</p>';
				break;
			case 'disclosure_enabled':
				echo '<label><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( $value['disclosure_enabled'], true, false ) . ' /> ';
				echo esc_html__( 'Add a disclosure to imported articles', 'hoolaha' ) . '</label>';
				break;
			case 'disclosure_text':
				echo '<input type="text" class="large-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value['disclosure_text'] ) . '" />';
				break;
			case 'disclosure_position':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				echo '<option value="top"' . selected( $value['disclosure_position'], 'top', false ) . '>' . esc_html__( 'Top of the article', 'hoolaha' ) . '</option>';
				echo '<option value="bottom"' . selected( $value['disclosure_position'], 'bottom', false ) . '>' . esc_html__( 'Bottom of the article', 'hoolaha' ) . '</option>';
				echo '</select>';
				break;
			case 'auto_import':
				echo '<label><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( $value['auto_import'], true, false ) . ' aria-describedby="' . esc_attr( $id ) . '_help" /> ';
				echo esc_html__( 'Check for new articles every hour', 'hoolaha' ) . '</label>';
				echo '<p class="description" id="' . esc_attr( $id ) . '_help">' . esc_html__( 'New articles are imported as drafts, at most 5 an hour, whatever the post status above. Nothing is published for you.', 'hoolaha' ) . '</p>';
				break;
		}//end switch
	}
}
