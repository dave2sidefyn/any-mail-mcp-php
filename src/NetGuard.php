<?php
declare(strict_types=1);

namespace AnyMailMcp;

/**
 * Keeps people who are not admins from pointing the server at its own network (SSRF): mail servers and autoconfig
 * hosts they enter must resolve only to public addresses. Admins may use private hosts (own mail server, tests).
 *
 * A host name is checked when it is used; DNS could still change between the check and the connection (rebinding).
 * HTTP fetches pin the checked address (see Setup\Autodetect); IMAP/SMTP connections cannot, so they rely on the check.
 */
final class NetGuard
{
    /** @return list<string> the IPv4/IPv6 addresses of a host (or the host itself if it is an IP) */
    public static function resolve(string $host): array
    {
        $host = trim(strtolower($host), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $ips = @gethostbynamel($host) ?: [];
        if (function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                if (isset($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        return array_values(array_unique($ips));
    }

    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        // Ranges PHP's flags miss: CGNAT, IPv4-mapped/compatible IPv6, NAT64, unique local and link-local IPv6.
        $bin = inet_pton($ip);
        if (strlen($bin) === 4) {
            return !self::inRange($bin, '100.64.0.0', 10) && !self::inRange($bin, '192.0.0.0', 24) && !self::inRange($bin, '198.18.0.0', 15);
        }
        foreach ([['::ffff:0:0', 96], ['::', 96], ['64:ff9b::', 96], ['fc00::', 7], ['fe80::', 10], ['2001:db8::', 32], ['2002::', 16]] as [$net, $bits]) {
            if (self::inRange($bin, $net, $bits)) {
                return false;
            }
        }
        return true;
    }

    /** Why a host may not be used by someone who is not an admin; null if it resolves only to public addresses. */
    public static function hostProblem(string $host): ?string
    {
        $ips = self::resolve($host);
        if ($ips === []) {
            return $host . ' cannot be found (DNS).';
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return $host . ' points to a private or reserved address – only public mail servers can be used.';
            }
        }
        return null;
    }

    /** First public address of a host, for pinning a connection to the address that was checked; null if not allowed. */
    public static function publicAddress(string $host): ?string
    {
        return self::hostProblem($host) === null ? self::resolve($host)[0] : null;
    }

    private static function inRange(string $bin, string $net, int $bits): bool
    {
        $n = inet_pton($net);
        if (strlen($n) !== strlen($bin)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (substr($bin, 0, $bytes) !== substr($n, 0, $bytes)) {
            return false;
        }
        return $rest === 0 || ((ord($bin[$bytes]) ^ ord($n[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0;
    }
}
