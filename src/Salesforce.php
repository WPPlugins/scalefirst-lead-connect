<?php

namespace ScaleFirst\LeadConnect;

final class Salesforce {
	private const HOSTS = array(
		'production' => 'webto.salesforce.com',
		'sandbox'    => 'test.salesforce.com',
	);

	public const FIELDS   = array(
		'first_name',
		'last_name',
		'email',
		'company',
		'phone',
		'mobile',
		'title',
		'URL',
		'industry',
		'revenue',
		'employees',
		'lead_source',
		'rating',
		'street',
		'city',
		'state',
		'state_code',
		'zip',
		'country',
		'country_code',
		'description',
		'Campaign_ID',
	);
	public const REQUIRED = array( 'last_name', 'company' );

	public static function valid_org( string $org ): bool {
		return 1 === preg_match( '/^00D[A-Za-z0-9]{12}(?:[A-Za-z0-9]{3})?$/D', $org );
	}

	public static function valid_field( string $name ): bool {
		return in_array( $name, self::FIELDS, true )
			|| 1 === preg_match( '/^00N[A-Za-z0-9]{12}(?:[A-Za-z0-9]{3})?$/D', $name );
	}

	public static function import( string $html ): array {
		if ( strlen( $html ) > 131072 || ! class_exists( \DOMDocument::class ) ) {
			throw new \InvalidArgumentException( 'import_unavailable' );
		}
		$document = new \DOMDocument();
		$document->loadHTML( $html ?: '<html></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		foreach ( $document->getElementsByTagName( 'form' ) as $form ) {
			$url         = wp_parse_url( $form->getAttribute( 'action' ) );
			$environment = array_search( $url['host'] ?? '', self::HOSTS, true );
			if ( false === $environment || 'https' !== ( $url['scheme'] ?? '' )
				|| '/servlet/servlet.WebToLead' !== ( $url['path'] ?? '' )
				|| isset( $url['user'] ) || isset( $url['port'] ) ) {
				continue;
			}
			$org     = '';
			$captcha = false;
			$fields  = array();
			foreach ( ( new \DOMXPath( $document ) )->query( './/input|.//select|.//textarea', $form ) as $element ) {
				$name = $element->getAttribute( 'name' );
				if ( 'oid' === $name ) {
					$org = $element->getAttribute( 'value' );
				}
				$captcha = $captcha || in_array( $name, array( 'captcha_settings', 'g-recaptcha-response' ), true );
				if ( self::valid_field( $name ) ) {
					$fields[ $name ] = 'hidden' === strtolower( $element->getAttribute( 'type' ) )
						? trim( $element->getAttribute( 'value' ) ) : '';
				}
			}
			if ( self::valid_org( $org ) && count( array_unique( array_merge( self::FIELDS, array_keys( $fields ) ) ) ) <= 60 ) {
				return compact( 'org', 'environment', 'captcha', 'fields' );
			}
		}
		throw new \InvalidArgumentException( 'invalid_html' );
	}

	public static function map( array $rules, array $values ): array {
		$payload = array();
		foreach ( $rules as $name => $rule ) {
			if ( ! self::valid_field( $name ) ) {
				continue;
			}
			$value = $values[ $rule['source'] ?? '' ] ?? '';
			if ( is_array( $value ) ) {
				$value = implode( ';', array_filter( $value, 'is_scalar' ) );
			}
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			$value = '' !== $value ? $value : trim( $rule['fallback'] ?? '' );
			if ( '' !== $value ) {
				$payload[ $name ] = $value;
			}
		}
		self::validate( $payload );
		return $payload;
	}

	private static function validate( array $payload ): void {
		foreach ( self::REQUIRED as $name ) {
			if ( '' === trim( $payload[ $name ] ?? '' ) ) {
				throw new \InvalidArgumentException( 'required_fields' );
			}
		}
		if ( isset( $payload['email'] ) && ! is_email( $payload['email'] ) ) {
			throw new \InvalidArgumentException( 'invalid_email' );
		}
		if ( strlen( http_build_query( $payload ) ) > 32768 ) {
			throw new \InvalidArgumentException( 'payload_size' );
		}
	}

	public function send( array $connection, array $payload ): array {
		$start  = microtime( true );
		$status = 'failed';
		$code   = 0;
		$error  = 'invalid_connection';
		$host   = self::HOSTS[ $connection['environment'] ?? '' ] ?? '';
		if ( $host && self::valid_org( $connection['org'] ?? '' ) && empty( $connection['captcha'] ) ) {
			$payload = array_filter( $payload, array( self::class, 'valid_field' ), ARRAY_FILTER_USE_KEY );
			self::validate( $payload );
			$url      = 'https://' . $host . '/servlet/servlet.WebToLead?encoding=UTF-8';
			$response = wp_safe_remote_post(
				$url,
				array(
					'timeout'             => 8,
					'redirection'         => 0,
					'sslverify'           => true,
					'limit_response_size' => 1024,
					'body'                => array( 'oid' => $connection['org'] ) + $payload,
				)
			);
			if ( is_wp_error( $response ) ) {
				$status = 'uncertain';
				$error  = 'transport_error';
			} else {
				$code = (int) wp_remote_retrieve_response_code( $response );
				if ( $code >= 200 && $code < 300 ) {
					$status = 'delivered';
					$error  = '';
				} elseif ( 0 === $code || $code >= 500 || ( $code >= 300 && $code < 400 ) ) {
					$status = 'uncertain';
					$error  = 'ambiguous_http_response';
				} else {
					$error = 'http_rejected';
				}
			}
		}
		return array(
			'status'      => $status,
			'http_code'   => $code,
			'error_code'  => $error,
			'duration_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
		);
	}
}
