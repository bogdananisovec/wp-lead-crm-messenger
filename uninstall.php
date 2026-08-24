<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
	exit;
}

$settings = get_option('lead_crm_messenger_settings', array());
if (empty($settings['delete_data'])) {
	return;
}

$ids = get_posts(array(
	'post_type'      => 'design_lead',
	'post_status'    => 'any',
	'fields'         => 'ids',
	'posts_per_page' => -1,
));
foreach ($ids as $id) {
	wp_delete_post((int) $id, true);
}

delete_option('lead_crm_messenger_settings');
delete_option('lead_crm_outbox_schema');
global $wpdb;
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lead_crm_outbox');
remove_role('lead_crm_manager');
