<?php

namespace LeadCRM;

final class PackageDefaults
{
	public static function values(): array
	{
		return array(
			'transport_mode'             => 'relay',
			'worker_url'                 => '',
			'worker_registration_secret' => '',
			'telegram_bot_username'      => '',
			'max_bot_username'           => '',
			'max_api_url'                => '',
		);
	}
}
