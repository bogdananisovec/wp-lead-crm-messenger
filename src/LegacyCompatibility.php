<?php

namespace LeadCRM;

final class LegacyCompatibility
{
	public function boot(): void
	{
		add_action('after_setup_theme', array($this, 'disable_legacy_hooks'), PHP_INT_MAX);
		add_action('wp_enqueue_scripts', array($this, 'frontend_assets'), 30);
	}

	public function disable_legacy_hooks(): void
	{
		global $wp_filter;

		foreach ($wp_filter as $hook_name => $hook) {
			if (!is_object($hook) || empty($hook->callbacks) || !is_array($hook->callbacks)) {
				continue;
			}
			foreach ($hook->callbacks as $priority => $callbacks) {
				foreach ($callbacks as $entry) {
					$callback = $entry['function'] ?? null;
					if (is_string($callback) && $this->is_legacy_callback($callback)) {
						remove_filter($hook_name, $callback, (int) $priority);
					}
				}
			}
		}
	}

	public function frontend_assets(): void
	{
		wp_enqueue_style(
			'lead-crm-messenger-frontend',
			LEAD_CRM_MESSENGER_URL . 'assets/css/frontend.css',
			array(),
			LEAD_CRM_MESSENGER_VERSION
		);
		wp_enqueue_script(
			'lead-crm-messenger-frontend',
			LEAD_CRM_MESSENGER_URL . 'assets/js/frontend.js',
			array(),
			LEAD_CRM_MESSENGER_VERSION,
			true
		);
		wp_localize_script('lead-crm-messenger-frontend', 'leadCrmMessenger', array(
			'ajaxUrl'             => admin_url('admin-ajax.php'),
			'nonce'               => wp_create_nonce('design_interera_submit_lead'),
			'redirectAfterSubmit' => !empty(Settings::value('redirect_after_submit')),
			'workerUrl'           => untrailingslashit((string) Settings::value('worker_url')),
			'siteKey'             => (string) Settings::value('site_key', 'main'),
			'relayMode'           => Settings::is_relay(),
			'metrikaEnabled'      => !empty(Settings::value('metrika_enabled')),
			'metrikaAutoDetect'   => !empty(Settings::value('metrika_auto_detect')),
			'metrikaCounterId'    => (string) Settings::value('metrika_counter_id'),
		));
		wp_add_inline_script('lead-crm-messenger-frontend', 'window.designIntereraLeadCrm = window.designIntereraLeadCrm || {redirectAfterSubmit: !!(window.leadCrmMessenger && window.leadCrmMessenger.redirectAfterSubmit)};', 'before');
	}

	private function is_legacy_callback(string $callback): bool
	{
		if (0 === strpos($callback, 'design_interera_lead_crm_')) {
			return true;
		}

		return in_array($callback, array(
			'design_interera_register_lead_ajax_handlers',
			'design_interera_lead_admin_columns',
			'design_interera_render_lead_admin_column',
			'design_interera_add_lead_metaboxes',
			'design_interera_save_lead_status',
		), true);
	}
}
