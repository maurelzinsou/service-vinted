<?php
namespace Vinted\Utils;

class DateUtils
{
    public static function expiryString(int $minutes): string
    {
        $tz = new \DateTimeZone(TIMEZONE_TEXTE);
        return (new \DateTime("+ $minutes minutes", $tz))->format('Y-m-d H:i:s');
    }
}