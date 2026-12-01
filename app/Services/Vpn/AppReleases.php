<?php

namespace App\Services\Vpn;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The newest download of a CFBTEL VPN app on GitHub (Mac .pkg, Android .apk), so the links on the staff page
 * never go stale. Answers are kept for an hour; drafts are skipped.
 */
class AppReleases
{
    /** The download URL of the first asset matching $name in the newest release that has one, or null. */
    public static function latestAsset(string $repo, string $name): ?string
    {
        $key = 'vpn.app.asset.' . md5($repo . '|' . $name);
        if (is_string($cached = Cache::get($key))) {
            return $cached;
        }
        try {
            $response = Http::timeout(8)->acceptJson()
                ->withHeaders(['User-Agent' => 'PFCentral'])
                ->get("https://api.github.com/repos/{$repo}/releases", ['per_page' => 10]);
        } catch (\Throwable) {
            return null;
        }
        if (!$response->successful()) {
            return null;
        }
        foreach ((array) $response->json() as $release) {
            if (!empty($release['draft'])) {
                continue;
            }
            foreach ((array) ($release['assets'] ?? []) as $asset) {
                $url = (string) ($asset['browser_download_url'] ?? '');
                if (preg_match($name, (string) ($asset['name'] ?? '')) && str_starts_with($url, 'https://github.com/')) {
                    Cache::put($key, $url, 3600); // GitHub lists the newest release first
                    return $url;
                }
            }
        }
        return null;
    }
}
