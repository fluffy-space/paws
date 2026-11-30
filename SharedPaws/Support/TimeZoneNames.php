<?php

namespace SharedPaws\Support;

/**
 * Old IANA zone spellings that some browsers still report (older ICU data), mapped to the current
 * name. PHP's DateTimeZone::listIdentifiers() lists only current names, so a browser's
 * "Europe/Kiev" was refused on save by TimeRouting::normalize. Used by the server check, the
 * time-of-day zone picker and DateTimeInput's label, so all three name a zone the same way.
 */
class TimeZoneNames
{
    public static function canonical(string $zone): string
    {
        switch ($zone) {
            case 'Europe/Kiev':
            case 'Europe/Uzhgorod':
            case 'Europe/Zaporozhye':
                return 'Europe/Kyiv';
            case 'Asia/Calcutta':
                return 'Asia/Kolkata';
            case 'Asia/Katmandu':
                return 'Asia/Kathmandu';
            case 'Asia/Rangoon':
                return 'Asia/Yangon';
            case 'Asia/Saigon':
                return 'Asia/Ho_Chi_Minh';
            case 'America/Godthab':
                return 'America/Nuuk';
            case 'America/Buenos_Aires':
                return 'America/Argentina/Buenos_Aires';
            case 'Atlantic/Faeroe':
                return 'Atlantic/Faroe';
            case 'Pacific/Ponape':
                return 'Pacific/Pohnpei';
            case 'Pacific/Truk':
                return 'Pacific/Chuuk';
            case 'Africa/Asmera':
                return 'Africa/Asmara';
            case 'America/Catamarca':
                return 'America/Argentina/Catamarca';
            case 'America/Coral_Harbour':
                return 'America/Atikokan';
            case 'America/Cordoba':
                return 'America/Argentina/Cordoba';
            case 'America/Indianapolis':
                return 'America/Indiana/Indianapolis';
            case 'America/Jujuy':
                return 'America/Argentina/Jujuy';
            case 'America/Louisville':
                return 'America/Kentucky/Louisville';
            case 'America/Mendoza':
                return 'America/Argentina/Mendoza';
            case 'Asia/Choibalsan':
                return 'Asia/Ulaanbaatar';
            case 'Pacific/Enderbury':
                return 'Pacific/Kanton';
        }
        return $zone;
    }

    /**
     * A picker's list from the browser's own zones (Intl.supportedValuesOf('timeZone')): current
     * names only, no repeats, UTC always there, the value already chosen kept even if the browser
     * does not list it, sorted.
     *
     * @param string[] $browserZones
     * @return string[]
     */
    public static function listFrom(array $browserZones, string $keep): array
    {
        $zones = [];
        foreach ($browserZones as $zone) {
            $current = self::canonical('' . $zone);
            if (!in_array($current, $zones, true)) {
                $zones[] = $current;
            }
        }
        if (!in_array('UTC', $zones, true)) {
            $zones[] = 'UTC';
        }
        if ($keep !== '' && !in_array($keep, $zones, true)) {
            $zones[] = $keep;
        }
        sort($zones);
        return $zones;
    }
}
