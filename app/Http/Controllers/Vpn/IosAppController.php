<?php

namespace App\Http\Controllers\Vpn;

use App\Http\Controllers\Controller;

/**
 * "Download CFBTEL VPN for iPhone and iPad": sends the browser to the app on the App Store. The App Store link is
 * set with VPN_IOS_APP_URL (services.vpn_ios.app_store_url) once Apple has approved the app; until then the link
 * goes to the Help page, which explains the WireGuard app.
 */
class IosAppController extends Controller
{
    public static function appStoreUrl(): ?string
    {
        $url = trim((string) config('services.vpn_ios.app_store_url', ''));
        return str_starts_with($url, 'https://apps.apple.com/') ? $url : null;
    }

    public function download()
    {
        return redirect()->away(self::appStoreUrl() ?? '/vpn/help');
    }
}
