<?php

namespace App\Services\Hotspot;

use App\Models\Account;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Branding values for the captive portal layout. */
class PortalTheme
{
    /** @return array{name: string, color: string, contrast: string, hasLogo: bool, supportPhone: ?string, supportEmail: ?string, initial: string} */
    public function for(Account $account): array
    {
        $color = $account->brandColor() ?? (string) config('workspace.default_brand_color', '#0891b2');
        $name = $account->displayName();

        return [
            'name' => $name,
            'color' => $color,
            'contrast' => $this->contrast($color),
            'hasLogo' => $account->logoUrl() !== null,
            'supportPhone' => filled($account->support_phone) ? (string) $account->support_phone : null,
            'supportEmail' => filled($account->support_email) ? (string) $account->support_email : null,
            'initial' => mb_strtoupper(mb_substr(trim($name), 0, 1)) ?: 'W',
        ];
    }

    /** Serve the workspace logo from the portal's own host. */
    public function logo(Account $account): Response
    {
        abort_if($account->logoUrl() === null, 404);

        $path = (string) $account->logo_path;
        $type = array_search(strtolower(pathinfo($path, PATHINFO_EXTENSION)), (array) config('workspace.logo.types', []), true);
        abort_if($type === false, 404);

        try {
            $contents = Storage::disk((string) config('workspace.logo.disk', 'public'))->get($path);
        } catch (Throwable) {
            $contents = null;
        }

        abort_if($contents === null || $contents === '', 404);

        return response($contents, 200, [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function contrast(string $hex): string
    {
        $channels = array_map(function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        // Pick whichever text colour has the higher WCAG contrast.
        $onWhite = 1.05 / ($luminance + 0.05);
        $onDark = ($luminance + 0.05) / (0.0086 + 0.05);

        return $onDark > $onWhite ? '#111827' : '#ffffff';
    }
}
