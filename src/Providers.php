<?php

namespace ScaleFirst\LeadConnect;

interface Provider {
	public function key(): string;
	public function label(): string;
	public function available(): bool;
	public function forms(): array;
	public function fields( string $id ): array;

	/** Emit the string form ID, native field values, and stable submission ID if available. */
	public function listen( callable $receive ): void;
}

final class Registry {
	private array $providers = array();

	public function add( Provider $provider ): void {
		$this->providers[ $provider->key() ] = $provider;
	}

	public function all(): array {
		return $this->providers;
	}

	public function get( string $key ): ?Provider {
		return $this->providers[ $key ] ?? null;
	}

	public function listen( Processor $processor ): void {
		foreach ( $this->providers as $key => $provider ) {
			$provider->listen( static fn ( string $form, array $values, string $id = '' ) => $processor->receive( $key, $form, $values, $id ) );
		}
	}
}

final class ContactForm7 implements Provider {
	public function key(): string {
		return 'cf7';
	}

	public function label(): string {
		return 'Contact Form 7';
	}

	public function available(): bool {
		return class_exists( \WPCF7_ContactForm::class );
	}

	public function forms(): array {
		$result = array();
		foreach ( \WPCF7_ContactForm::find( array( 'posts_per_page' => -1 ) ) as $form ) {
			$result[ $form->id() ] = $form->title();
		}
		return $result;
	}

	public function fields( string $id ): array {
		$form   = \WPCF7_ContactForm::get_instance( (int) $id );
		$result = array();
		if ( $form ) {
			foreach ( $form->scan_form_tags() as $tag ) {
				if ( $tag->name && ! in_array( $tag->basetype, array( 'file', 'password', 'acceptance', 'quiz', 'captcha', 'captchar' ), true ) ) {
					$result[ $tag->name ] = $tag->name;
				}
			}
		}
		return $result;
	}

	public function listen( callable $receive ): void {
		add_action(
			'wpcf7_mail_sent',
			static function ( $form ) use ( $receive ): void {
				$submission = \WPCF7_Submission::get_instance();
				if ( $submission ) {
					$receive( (string) $form->id(), (array) $submission->get_posted_data() );
				}
			}
		);
	}
}

final class Processor {
	private string $request_id;

	public function __construct( private Queue $queue ) {
		$this->request_id = wp_generate_uuid4();
	}

	public function receive( string $provider, string $form, array $values, string $id ): void {
		$config = get_option( 'sflc_integration', array() );
		if ( empty( $config['active'] ) || $provider !== $config['provider'] || $form !== $config['form'] ) {
			return;
		}
		$key = hash( 'sha256', wp_json_encode( array( $provider, $form, $id ?: $this->request_id ) ) );
		try {
			$payload = Salesforce::map( $config['rules'], $values );
		} catch ( \InvalidArgumentException $error ) {
			$this->queue->enqueue( $key, $config, array(), $error->getMessage() );
			return;
		}
		$this->queue->enqueue( $key, $config, $payload );
	}
}

final class WPForms implements Provider {
	public function key(): string {
		return 'wpforms';
	}

	public function label(): string {
		return 'WPForms';
	}

	public function available(): bool {
		return function_exists( 'wpforms' ) && is_callable( array( wpforms(), 'obj' ) );
	}

	public function forms(): array {
		$result = array();
		foreach ( wpforms()->obj( 'form' )->get() ?: array() as $form ) {
			$result[ $form->ID ] = $form->post_title;
		}
		return $result;
	}

	public function fields( string $id ): array {
		$form   = wpforms()->obj( 'form' )->get( (int) $id, array( 'content_only' => true ) );
		$result = array();
		foreach ( $form['fields'] ?? array() as $field_id => $field ) {
			if ( self::supported( $field['type'] ?? '' ) ) {
				$result[ $field_id ] = $field['label'] ?: (string) $field_id;
			}
		}
		return $result;
	}

	private static function supported( string $type ): bool {
		return in_array( $type, array( 'text', 'textarea', 'name', 'email', 'select', 'checkbox', 'radio', 'number', 'phone', 'url', 'address', 'hidden', 'date-time' ), true );
	}

	public function listen( callable $receive ): void {
		add_action(
			'wpforms_process_complete',
			static function ( array $fields, $entry, array $form, $entry_id ) use ( $receive ): void {
				$values = array();
				foreach ( $fields as $id => $field ) {
					if ( self::supported( $form['fields'][ $id ]['type'] ?? '' ) && isset( $field['value'] ) ) {
						$values[ $id ] = $field['value'];
					}
				}
				$receive( (string) $form['id'], $values, $entry_id ? (string) $entry_id : '' );
			},
			10,
			4
		);
	}
}
