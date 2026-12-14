<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * Trusted proxies from config('navisuite.trusted_proxies'): every proxy on
 * the cloud (behind the VPS proxy, so URLs and redirects use https), none on
 * a vessel server, where a forged X-Forwarded-For would otherwise make a crew
 * PC look like the server itself.
 */
class TrustProxies extends Middleware
{
    protected function proxies()
    {
        $value = trim((string) config('navisuite.trusted_proxies', ''));
        if ($value === '') {
            return null;
        }
        if ($value === '*') {
            return '*';
        }

        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }
}
