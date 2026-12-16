<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Queue.php';

if ( is_multisite() ) {
	$sflc_offset = 0;
	do {
		$sflc_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $sflc_offset,
			)
		);
		foreach ( $sflc_sites as $sflc_site ) {
			switch_to_blog( (int) $sflc_site );
			ScaleFirst\LeadConnect\Queue::remove();
			restore_current_blog();
		}
		$sflc_offset += 100;
	} while ( count( $sflc_sites ) === 100 );
} else {
	ScaleFirst\LeadConnect\Queue::remove();
}
