<?php
/**
 * Local Webhook action for Elementor Pro Atomic Forms.
 *
 * @package ScaleFirst\LeadConnect
 */

namespace ScaleFirst\LeadConnect;

use ElementorPro\Modules\AtomicForm\Actions\Action_Base;
use ElementorPro\Modules\AtomicForm\Actions\Action_Runner;

final class ElementorAtomic {
	public const WEBHOOK_URL = 'https://scalefirst.invalid/atomic-form';

	private const FIELD_TYPES = array(
		'e-form-input',
		'e-form-textarea',
		'e-form-radio-button',
		'e-form-checkbox',
		'e-form-date-picker',
		'e-form-time-picker',
		'e-form-select',
		'e-form-hidden',
	);

	public static function available(): bool {
		return defined( 'ELEMENTOR_PRO_VERSION' )
			&& version_compare( ELEMENTOR_PRO_VERSION, '4.1', '>=' )
			&& class_exists( Action_Runner::class );
	}

	public static function setting( array $element, string $key ): string {
		$value = $element['settings'][ $key ] ?? '';
		if ( is_array( $value ) ) {
			$value = $value['value'] ?? '';
		}
		return is_string( $value ) ? $value : '';
	}

	/** Only persisted field definitions can opt a submitted field into delivery. */
	public static function fields( array $form ): array {
		$fields   = array();
		$elements = array_reverse( (array) ( $form['elements'] ?? array() ) );
		while ( $elements ) {
			$element = array_pop( $elements );
			if ( ! is_array( $element ) ) {
				continue;
			}
			$type = $element['widgetType'] ?? $element['elType'] ?? '';
			if ( 'e-form' === $type ) {
				continue;
			}
			$id         = $element['id'] ?? '';
			$input_type = self::setting( $element, 'type' );
			if ( in_array( $type, self::FIELD_TYPES, true ) && is_string( $id )
				&& preg_match( '/^[a-zA-Z0-9]{1,40}$/D', $id ) && 'password' !== $input_type ) {
				$label         = self::setting( $element, '_cssid' );
				$fields[ $id ] = '' !== $label ? $label : $id;
			}
			foreach ( array_reverse( (array) ( $element['elements'] ?? array() ) ) as $child ) {
				if ( is_array( $child ) ) {
					$elements[] = $child;
				}
			}
		}
		return $fields;
	}

	public static function listen( ElementorForms $provider, callable $receive ): void {
		add_action(
			'elementor_pro/atomic_forms/actions/register',
			static function ( $runner ) use ( $provider, $receive ): void {
				if ( ! is_a( $runner, Action_Runner::class, true ) ) {
					return;
				}
				$webhook = $runner::create_action( 'webhook' );
				if ( ! $webhook instanceof Action_Base ) {
					return;
				}

				$runner::register_action(
					new class( $webhook, $provider, \Closure::fromCallable( $receive ) ) extends Action_Base {
						public function __construct(
							private Action_Base $webhook,
							private ElementorForms $provider,
							private \Closure $receive,
						) {}

						public function get_type(): string {
							return 'webhook';
						}

						public function execute( array $form_data, array $widget_settings, array $context ): array {
							if ( ElementorAtomic::WEBHOOK_URL !== trim( (string) ( $widget_settings['webhook_url'] ?? '' ) ) ) {
								return $this->webhook->execute( $form_data, $widget_settings, $context );
							}

							$post   = $context['post_id'] ?? 0;
							$widget = $context['form_id'] ?? '';
							if ( is_int( $post ) && $post > 0 && is_string( $widget ) && preg_match( '/^[a-zA-Z0-9]{1,40}$/D', $widget ) ) {
								$id     = 'atomic.' . $post . '.' . $widget;
								$config = get_option( 'sflc_integration', array() );
								if ( ! empty( $config['active'] ) && 'elementor' === $config['provider'] && $id === $config['form'] ) {
									$fields = $this->provider->atomic_fields( $post, $widget );
									if ( $fields ) {
										$values     = array_intersect_key( $form_data, $fields );
										$submission = $context['submission_id'] ?? '';
										( $this->receive )( $id, $values, is_scalar( $submission ) ? (string) $submission : '' );
									}
								}
							}

							// This action is asynchronous. Other Elementor actions and the visitor response are independent of Salesforce.
							return array(
								'status'  => 'success',
								'message' => __( 'ScaleFirst Lead Connect handled the local action.', 'scalefirst-lead-connect' ),
							);
						}
					}
				);
			},
			20,
			1
		);
	}
}
