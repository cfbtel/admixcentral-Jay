<?php

namespace App\Http\Controllers\Vpn;

use App\Http\Controllers\Controller;
use App\Services\Vpn\AppReleases;

/**
 * "Download CFBTEL VPN for Mac": sends the browser straight to the installer (.pkg, Apple silicon and Intel)
 * of the newest CFBTEL VPN for Mac release on GitHub.
 */
class MacAppController extends Controller
{
    public function download()
    {
        $repo = (string) config('services.vpn_macos.repo', 'cfbtel/cfbtel-vpn-macos');

        return redirect()->away(AppReleases::latestAsset($repo, '/^CFBTEL-VPN-[\d.]+\.pkg$/') ?? "https://github.com/{$repo}/releases");
    }
}
