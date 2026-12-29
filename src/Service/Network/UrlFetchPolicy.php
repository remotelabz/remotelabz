<?php

namespace App\Service\Network;

use Psr\Log\LoggerInterface;

/**
 * SECURITY FIX (H2/H7): central policy for server-side URL fetching.
 *
 * Every place where the application downloads a user-influenced URL
 * (ISO/image URL validation, lab export of "url" images, EVE-NG import)
 * must pass the URL through validateFetchableUrl() first, and must NOT
 * follow redirects (CURLOPT_FOLLOWLOCATION) because redirect targets are
 * a trivial bypass of any host allow-list.
 *
 * The policy rejects:
 *  - non http/https schemes (file:, gopher:, dict:, ftp:, ...),
 *  - loopback, link-local, private (RFC1918/ULA), reserved and
 *    unspecified addresses, including the cloud metadata endpoint
 *    (169.254.169.254),
 *  - hostnames that resolve to any of the ranges above.
 */
class UrlFetchPolicy
{
    public const ALLOWED_SCHEMES = ['http', 'https'];

    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * @return string|null an error message, or null when the URL may be fetched
     */
    public function validateFetchableUrl(?string $url): ?string
    {
        if (null === $url || '' === trim($url)) {
            return 'URL is empty.';
        }

        $url = trim($url);
        $parts = parse_url($url);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return 'Invalid URL.';
        }

        if (!in_array(strtolower($parts['scheme']), self::ALLOWED_SCHEMES, true)) {
            return 'Only http and https URLs are allowed.';
        }

        $host = $parts['host'];
        // IPv6 literals come bracketed from parse_url.
        if ('[' === $host[0] && ']' === substr($host, -1)) {
            $host = substr($host, 1, -1);
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $this->checkIp($host) ?? null;
        }

        // Resolve the hostname; a DNS failure is not a fetchable URL.
        $addresses = gethostbynamel($host);
        if (false === $addresses || [] === $addresses) {
            return 'The host cannot be resolved.';
        }
        foreach ($addresses as $ip) {
            if (null !== ($error = $this->checkIp($ip))) {
                $this->logger->warning('[UrlFetchPolicy] Refusing URL (forbidden address): ' . $url . ' -> ' . $ip);

                return 'Fetching this host is not allowed.';
            }
        }

        return null;
    }

    /**
     * @return string|null an error message, or null when the IP is fetchable
     */
    private function checkIp(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            $this->logger->warning('[UrlFetchPolicy] Refusing fetch of forbidden IP: ' . $ip);

            return 'Fetching this address is not allowed.';
        }

        return null;
    }
}
