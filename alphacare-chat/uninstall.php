<?php
// Runs when the plugin is deleted in WordPress: removes its saved settings, including the API key.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
delete_option( 'acchat_settings' );
delete_option( 'acchat_stats' );
