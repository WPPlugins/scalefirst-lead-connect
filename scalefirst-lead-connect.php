<?php
/**
 * Plugin Name: ScaleFirst Lead Connect
 * Description: Connect supported WordPress forms to Salesforce Web-to-Lead with field mapping and delivery logs.
 * Version: 0.3.8
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 * Text Domain: scalefirst-lead-connect
 */

namespace ScaleFirst\LeadConnect;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/Salesforce.php';
require_once __DIR__ . '/src/Queue.php';
require_once __DIR__ . '/src/Providers.php';
require_once __DIR__ . '/src/ElementorForms.php';
require_once __DIR__ . '/src/ElementorAtomic.php';
require_once __DIR__ . '/src/Documentation.php';
require_once __DIR__ . '/src/Admin.php';

register_activation_hook(
	__FILE__,
	static function ( bool $network_wide ): void {
		if ( $network_wide ) {
			wp_die( esc_html__( 'Activate ScaleFirst Lead Connect separately on each site.', 'scalefirst-lead-connect' ) );
		}
		Queue::install();
		Queue::schedule();
	}
);
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( Queue::HOOK );
		( new Queue() )->discard_pending();
	}
);

add_filter(
	'cron_schedules',
	static function ( array $schedules ): array {
		$schedules['sflc_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (ScaleFirst Lead Connect)', 'scalefirst-lead-connect' ),
		);
		return $schedules;
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		$queue      = new Queue();
		$salesforce = new Salesforce();
		$registry   = new Registry();
		foreach ( apply_filters( 'sflc_form_providers', array( new ContactForm7(), new WPForms(), new ElementorForms() ) ) as $provider ) {
			if ( $provider instanceof Provider && $provider->available() ) {
				$registry->add( $provider );
			}
		}
		$registry->listen( new Processor( $queue ) );
		add_action( Queue::HOOK, static fn () => $queue->work( $salesforce ) );
		add_action(
			'admin_init',
			static function (): void {
				if ( '1' !== get_option( 'sflc_schema' ) ) {
					Queue::install();
				}
				Queue::schedule();
				wp_add_privacy_policy_content(
					'ScaleFirst Lead Connect',
					esc_html__( 'When enabled, this site sends selected form fields to the configured Salesforce organization. Pending deliveries temporarily store mapped fields in the WordPress database for up to one hour. Delivery logs contain operational metadata and are normally removed after 30 days. Contact the site operator to exercise your privacy rights, including for data already sent to Salesforce.', 'scalefirst-lead-connect' )
				);
			}
		);
		if ( is_admin() ) {
			( new Admin( $registry, $salesforce, $queue ) )->register();
		}
	},
	20
);
