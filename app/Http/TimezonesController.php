<?php

namespace App\Http;

use DateTimeZone;
use Illuminate\Http\JsonResponse;

final class TimezonesController
{
    public function __invoke(): JsonResponse
    {
        $instant = now();
        $entries = [];
        foreach (json_decode(file_get_contents(resource_path('timezones.json')), true, flags: JSON_THROW_ON_ERROR) as [$label, $value]) {
            $seconds = (new DateTimeZone($value))->getOffset($instant);
            // Preserve the reference endpoint's floor-division display for negative fractional hours.
            $hours = (int) floor($seconds / 3600);
            $offset = sprintf('%s%02d:%02d', $hours < 0 ? '-' : '+', abs($hours), ($seconds - $hours * 3600) / 60);
            $entries[] = [$seconds, $label, [
                'utc_offset' => 'UTC'.$offset, 'gmt_offset' => 'GMT'.$offset, 'value' => $value, 'label' => $label,
            ]];
        }
        sort($entries);
        return response()->json(['timezones' => array_column($entries, 2)]);
    }
}
