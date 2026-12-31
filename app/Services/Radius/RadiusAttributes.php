<?php

namespace App\Services\Radius;

use App\Models\Package;
use App\Models\Subscriber;
use Carbon\CarbonImmutable;

final class RadiusAttributes
{
    private const UINT32 = 4_294_967_295;

    /** @return array<string, int|string> */
    public function for(Subscriber $subscriber, Package $package, CarbonImmutable $now): array
    {
        $attributes = [
            'Mikrotik-Rate-Limit' => $package->fairUseAt((int) $subscriber->data_used_bytes) === Package::FUP_THROTTLE
                ? $this->throttledLimit($package)
                : $this->rateLimit($package),
            'Acct-Interim-Interval' => RadiusValues::interim($package),
            'Port-Limit' => max(1, (int) $package->device_limit),
        ];

        if ($package->data_cap_bytes !== null) {
            $remaining = max(0, $package->data_cap_bytes - (int) $subscriber->data_used_bytes);
            $attributes['Mikrotik-Total-Limit'] = $remaining & self::UINT32;

            if ($remaining > self::UINT32) {
                $attributes['Mikrotik-Total-Limit-Gigawords'] = $remaining >> 32;
            }
        }

        if (filter_var($subscriber->static_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $attributes['Framed-IP-Address'] = $subscriber->static_ip;
        }

        $ends = $subscriber->accessEndsAt();

        if ($ends !== null) {
            $seconds = (int) ceil($now->diffInMilliseconds($ends, false) / 1000);
            $attributes['Session-Timeout'] = min(self::UINT32, max(1, $seconds));
        }

        return $attributes;
    }

    /**
     * MikroTik lists the client's upload first and its download second.
     */
    private function rateLimit(Package $package): string
    {
        $upload = max(0, (int) $package->upload_kbps);
        $download = max(0, (int) $package->download_kbps);
        $limit = $this->pair($upload, $download);

        $burstUpload = (int) $package->burst_upload_kbps;
        $burstDownload = (int) $package->burst_download_kbps;
        $seconds = (int) $package->burst_seconds;

        if ($seconds <= 0 || ($burstUpload <= $upload && $burstDownload <= $download)) {
            return $limit;
        }

        $thresholdUpload = (int) ($package->burst_threshold_upload_kbps ?? $upload);
        $thresholdDownload = (int) ($package->burst_threshold_download_kbps ?? $download);

        return implode(' ', [
            $limit,
            $this->pair(max($upload, $burstUpload), max($download, $burstDownload)),
            $this->pair($thresholdUpload, $thresholdDownload),
            $seconds.'/'.$seconds,
        ]);
    }

    /** The fair-use speed, never above the package speed and without burst. */
    private function throttledLimit(Package $package): string
    {
        $speed = function (int $base, ?int $throttled): int {
            $base = max(0, $base);

            if ($throttled === null || $throttled <= 0) {
                return $base;
            }

            return $base === 0 ? $throttled : min($base, $throttled);
        };

        return $this->pair(
            $speed((int) $package->upload_kbps, $package->fup_upload_kbps),
            $speed((int) $package->download_kbps, $package->fup_download_kbps),
        );
    }

    private function pair(int $upload, int $download): string
    {
        return $upload.'k/'.$download.'k';
    }
}
