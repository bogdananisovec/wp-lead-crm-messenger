<?php

namespace LeadCRM;

final class RelayAuth
{
	public const TOKEN_PREFIX = 'lcsite1';
	public const MAX_AGE = 300;

	public static function registration_token(string $site_key, string $site_url, string $secret): string
	{
		$site_key = strtolower(trim($site_key));
		$site_url = self::normalize_site_url($site_url);
		if (!preg_match('/^[a-z0-9-]{1,50}$/', $site_key) || '' === $site_url || '' === $secret) {
			return '';
		}

		$payload = self::base64url_encode((string) json_encode(array(
			'v'        => 1,
			'site_key' => $site_key,
			'site_url' => $site_url,
		), JSON_UNESCAPED_SLASHES));
		$unsigned = self::TOKEN_PREFIX . '.' . $payload;

		return $unsigned . '.' . hash_hmac('sha256', $unsigned, $secret);
	}

	public static function parse_registration_token(string $token, string $secret): ?array
	{
		$parts = explode('.', trim($token));
		if (3 !== count($parts) || self::TOKEN_PREFIX !== $parts[0] || !preg_match('/^[a-f0-9]{64}$/', $parts[2])) {
			return null;
		}
		$expected = hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret);
		if (!hash_equals($expected, $parts[2])) {
			return null;
		}
		$decoded = self::base64url_decode($parts[1]);
		$data = false === $decoded ? null : json_decode($decoded, true);
		if (!is_array($data) || 1 !== ($data['v'] ?? null)) {
			return null;
		}
		$site_key = strtolower(trim((string) ($data['site_key'] ?? '')));
		$site_url = self::normalize_site_url((string) ($data['site_url'] ?? ''));
		if (!preg_match('/^[a-z0-9-]{1,50}$/', $site_key) || '' === $site_url) {
			return null;
		}

		return array('v' => 1, 'site_key' => $site_key, 'site_url' => $site_url);
	}

	public static function derive_site_secret(string $registration_secret, string $site_key, string $site_url): string
	{
		return hash_hmac('sha256', "lead-crm-relay\n" . strtolower(trim($site_key)) . "\n" . self::normalize_site_url($site_url), $registration_secret);
	}

	public static function derive_gudok_token(string $registration_secret, string $site_key, string $site_url): string
	{
		$site_key = strtolower(trim($site_key));
		$site_url = self::normalize_site_url($site_url);
		if ('' === $registration_secret || !preg_match('/^[a-z0-9-]{1,50}$/', $site_key) || '' === $site_url) {
			return '';
		}

		return hash_hmac('sha256', "lead-crm-gudok\n" . $site_key . "\n" . $site_url, $registration_secret);
	}

	public static function canonical_request(int $timestamp, string $method, string $path, string $body): string
	{
		return $timestamp . "\n" . strtoupper($method) . "\n" . self::normalize_path($path) . "\n" . hash('sha256', $body);
	}

	public static function sign_request(string $site_secret, int $timestamp, string $method, string $path, string $body): string
	{
		return hash_hmac('sha256', self::canonical_request($timestamp, $method, $path, $body), $site_secret);
	}

	public static function verify_request(string $site_secret, int $timestamp, string $method, string $path, string $body, string $signature, ?int $now = null): bool
	{
		$now = null === $now ? time() : $now;
		if ('' === $site_secret || !preg_match('/^[a-f0-9]{64}$/', $signature) || abs($now - $timestamp) > self::MAX_AGE) {
			return false;
		}

		return hash_equals(self::sign_request($site_secret, $timestamp, $method, $path, $body), $signature);
	}

	public static function normalize_site_url(string $url): string
	{
		$url = rtrim(trim($url), '/');
		$parts = parse_url($url);
		if (!is_array($parts) || 'https' !== strtolower((string) ($parts['scheme'] ?? '')) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
			return '';
		}
		$normalized = 'https://' . strtolower((string) $parts['host']);
		if (!empty($parts['port']) && 443 !== (int) $parts['port']) {
			$normalized .= ':' . (int) $parts['port'];
		}
		$path = isset($parts['path']) ? '/' . trim((string) $parts['path'], '/') : '';

		return $normalized . ('/' === $path ? '' : $path);
	}

	private static function normalize_path(string $path): string
	{
		$parsed = parse_url($path, PHP_URL_PATH);
		$path = is_string($parsed) && '' !== $parsed ? $parsed : '/';

		return '/' . ltrim($path, '/');
	}

	private static function base64url_encode(string $value): string
	{
		return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
	}

	private static function base64url_decode(string $value)
	{
		if (!preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
			return false;
		}
		$padding = strlen($value) % 4;
		if ($padding) {
			$value .= str_repeat('=', 4 - $padding);
		}

		return base64_decode(strtr($value, '-_', '+/'), true);
	}
}
