<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Support;

use Awcodes\Vitals\Models\Monitor;

/**
 * Decides when two addresses are the same site. http and https, and www and
 * no www, stay different sites: either can fail without the other.
 */
final class MonitorUrl
{
    /**
     * Lowercases the scheme and host and drops trailing slashes. Anything
     * that can be case-sensitive, such as credentials and the path, is kept.
     */
    public static function normalize(string $url): string
    {
        $url = rtrim(trim($url), '/');

        return (string) preg_replace_callback(
            '~^([a-z][a-z0-9+.-]*://)([^/?#]*@)?([^/?#]*)~i',
            fn (array $parts): string => mb_strtolower($parts[1]) . $parts[2] . mb_strtolower($parts[3]),
            $url,
        );
    }

    /**
     * Also matches the address exactly as given, for monitors stored before
     * addresses were normalized.
     */
    public static function find(string $url): ?Monitor
    {
        return Monitor::query()
            ->whereIn('url', array_unique([self::normalize($url), rtrim(trim($url), '/')]))
            ->first();
    }
}
