<?php

namespace App\Http\Controllers\Vpn;

use App\Http\Controllers\Controller;
use App\Services\Vpn\AppReleases;

/**
 * "Download CFBTEL VPN for Android": sends the browser straight to the APK of the newest CFBTEL VPN for Android
 * release on GitHub (Android 8.0 or later).
 */
class AndroidAppController extends Controller
{
    public function download()
    {
        $repo = (string) config('services.vpn_android.repo', 'cfbtel/cfbtel-vpn-android');

        return redirect()->away(AppReleases::latestAsset($repo, '/^CFBTEL-VPN-[\d.]+\.apk$/') ?? "https://github.com/{$repo}/releases");
    }
}
