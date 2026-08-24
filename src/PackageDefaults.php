<?php

namespace LeadCRM;

final class PackageDefaults
{
	public static function values(): array
	{
		return array(
			'transport_mode'             => 'relay',
			'worker_url'                 => 'https://lead-crm-relay.example.workers.dev',
			'worker_registration_secret' => '',
			'telegram_bot_username'      => 'demo_lead_bot',
			'max_bot_username'           => 'demo_max_bot',
			'max_api_url'                => 'https://lead-crm-relay.example.workers.dev/max-api',
		);
	}
}
