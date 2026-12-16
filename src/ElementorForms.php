<?php
/**
 * Adapter for the classic Elementor Pro Form widget.
 *
 * @package ScaleFirst\LeadConnect
 */

namespace ScaleFirst\LeadConnect;

final class ElementorForms implements Provider {
	private const FIELD_TYPES = array(
		'text',
		'email',
		'textarea',
		'url',
		'tel',
		'radio',
		'select',
		'checkbox',
		'number',
		'date',
		'time',
		'hidden',
		'acceptance',
	);

	private ?array $forms = null;

	public function key(): string {
		return 'elementor';
	}

	public function label(): string {
		return __( 'Elementor Pro Forms', 'scalefirst-lead-connect' );
	}

	public function available(): bool {
		return defined( 'ELEMENTOR_PRO_VERSION' ) && class_exists( \Elementor\Plugin::class );
	}

	public function forms(): array {
		if ( null !== $this->forms ) {
			return $this->forms;
		}
		$forms   = array();
		$page    = 1;
		$types   = array_values( get_post_types( array( 'show_ui' => true ) ) );
		$types[] = 'elementor_library';
		do {
			$query = new \WP_Query(
				array(
					'post_type'           => array_unique( $types ),
					'post_status'         => 'publish',
					'posts_per_page'      => 100,
					'paged'               => $page,
					'orderby'             => 'ID',
					'order'               => 'ASC',
					'fields'              => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Elementor's document data narrows this paginated admin query to Elementor posts.
					'meta_key'            => \Elementor\Core\Base\Document::ELEMENTOR_DATA_META_KEY,
					'ignore_sticky_posts' => true,
				)
			);
			foreach ( $query->posts as $post_id ) {
				foreach ( $this->widgets( (int) $post_id ) as $widget_id => $element ) {
					$atomic = self::is_atomic( $element );
					$title  = $atomic ? ElementorAtomic::setting( $element, 'form-name' ) : ( $element['settings']['form_name'] ?? '' );
					if ( $atomic ) {
						/* translators: %s: Elementor form name. */
						$title = sprintf( __( 'Atomic Form: %s', 'scalefirst-lead-connect' ), $title ?: $widget_id );
					}
					$form_id           = ( $atomic ? 'atomic.' : '' ) . $post_id . '.' . $widget_id;
					$forms[ $form_id ] = sprintf(
						/* translators: 1: form name, 2: document title, 3: form widget ID. */
						__( '%1$s — %2$s (%3$s)', 'scalefirst-lead-connect' ),
						is_string( $title ) && '' !== $title ? $title : __( 'Form', 'scalefirst-lead-connect' ),
						get_the_title( $post_id ),
						$widget_id
					);
				}
			}
			++$page;
		} while ( $page <= $query->max_num_pages );
		$this->forms = $forms;
		return $forms;
	}

	public function fields( string $id ): array {
		if ( preg_match( '/^atomic\.([1-9][0-9]*)\.([a-zA-Z0-9]{1,40})$/D', $id, $parts ) ) {
			return $this->atomic_fields( (int) $parts[1], $parts[2] );
		}
		if ( ! preg_match( '/^([1-9][0-9]*)\.([a-zA-Z0-9]{1,40})$/D', $id, $parts ) ) {
			return array();
		}
		$widgets = $this->widgets( (int) $parts[1] );
		$fields  = array();
		foreach ( $widgets[ $parts[2] ]['settings']['form_fields'] ?? array() as $field ) {
			$key   = $field['custom_id'] ?? '';
			$label = $field['field_label'] ?? '';
			if ( self::valid_field_id( $key ) && in_array( $field['field_type'] ?? '', self::FIELD_TYPES, true ) ) {
				$fields[ $key ] = is_string( $label ) && '' !== $label ? $label : $key;
			}
		}
		return $fields;
	}

	private static function is_atomic( array $element ): bool {
		return 'e-form' === ( $element['widgetType'] ?? $element['elType'] ?? '' );
	}

	public function atomic_fields( int $post_id, string $widget ): array {
		// During execution the registered action has already passed Elementor's submission checks.
		$forms = $this->widgets( $post_id, ! wp_doing_ajax() );
		$form  = $forms[ $widget ] ?? array();
		return self::is_atomic( $form ) ? ElementorAtomic::fields( $form ) : array();
	}

	private function widgets( int $post_id, bool $require_read = true ): array {
		if ( 'publish' !== get_post_status( $post_id ) || ( $require_read && ! current_user_can( 'read_post', $post_id ) ) ) {
			return array();
		}
		$document = \Elementor\Plugin::$instance->documents->get( $post_id );
		if ( ! $document || ! $document->is_built_with_elementor() ) {
			return array();
		}
		$atomic_available = ElementorAtomic::available();
		$forms            = array();
		$elements         = $document->get_elements_data();
		while ( is_array( $elements ) && $elements ) {
			$element = array_pop( $elements );
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( ( 'form' === ( $element['widgetType'] ?? '' ) || ( $atomic_available && self::is_atomic( $element ) ) )
				&& self::valid_widget_id( $element['id'] ?? null )
				&& is_array( $element['settings'] ?? null ) ) {
				$forms[ $element['id'] ] = $element;
			}
			foreach ( (array) ( $element['elements'] ?? array() ) as $child ) {
				$elements[] = $child;
			}
		}
		return $forms;
	}

	private static function valid_widget_id( mixed $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/^[a-zA-Z0-9]{1,40}$/D', $id );
	}

	private static function valid_field_id( mixed $id ): bool {
		return ( is_string( $id ) || is_int( $id ) ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{1,100}$/D', (string) $id );
	}

	public function listen( callable $receive ): void {
		ElementorAtomic::listen( $this, $receive );
		add_action(
			'elementor_pro/forms/new_record',
			static function ( $record, $handler ) use ( $receive ): void {
				if ( isset( $handler->is_success ) && ! $handler->is_success ) {
					return;
				}

				// Elementor has already resolved the submission document before firing new_record.
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public form; the builder owns submission validation.
				$post_id   = isset( $_POST['post_id'] ) && is_string( $_POST['post_id'] ) ? sanitize_text_field( wp_unslash( $_POST['post_id'] ) ) : '';
				$widget_id = $record->get_form_settings( 'id' );
				if ( ! preg_match( '/^[1-9][0-9]{0,18}$/D', $post_id ) || ! self::valid_widget_id( $widget_id ) ) {
					return;
				}

				$fields = $record->get( 'fields' );
				if ( ! is_array( $fields ) ) {
					return;
				}
				$values = array();
				foreach ( $fields as $key => $field ) {
					if ( is_array( $field ) && self::valid_field_id( $key ) && in_array( $field['type'] ?? '', self::FIELD_TYPES, true ) && isset( $field['value'] ) ) {
						$values[ $key ] = $field['value'];
					}
				}
				$receive( $post_id . '.' . $widget_id, $values );
			},
			100,
			2
		);
	}
}
