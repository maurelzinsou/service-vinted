<?php

namespace Vinted\Utils;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Utilitaires de manipulation des numéros de téléphone.
 *
 * Toutes les méthodes sont statiques : l'instance de PhoneNumberUtil est
 * partagée et initialisée paresseusement au premier appel.
 *
 * Le pays par défaut est le Bénin (BJ)
 */
class PhoneUtils
{
    /** Instance partagée de PhoneNumberUtil (initialisée au premier appel). */
    private static ?PhoneNumberUtil $phoneUtil = null;

    /**
     * Retourne l'instance partagée de PhoneNumberUtil.
     */
    private static function phoneUtil(): PhoneNumberUtil
    {
        return self::$phoneUtil ??= PhoneNumberUtil::getInstance();
    }

    /**
     * Vérifie si un numéro est valide.
     *
     * @param string $phone   Numéro à tester.
     * @param string $country Code pays ISO2 par défaut (ex: 'BJ').
     * @return bool
     */
    public static function isValid(string $phone, string $country = 'BJ'): bool
    {
        try {
            $number = self::phoneUtil()->parse($phone, $country);
            return self::phoneUtil()->isValidNumber($number);
        } catch (NumberParseException) {
            return false;
        }
    }

    /**
     * Formate un numéro au format international.
     * Exemple : +229 XX XX XX XX
     *
     * @return string|null Null si le numéro est invalide.
     */
    public static function formatInternational(string $phone, string $country = 'BJ'): ?string
    {
        return self::format($phone, $country, PhoneNumberFormat::INTERNATIONAL);
    }

    /**
     * Formate un numéro au format national.
     * Exemple : XX XX XX XX
     *
     * @return string|null Null si le numéro est invalide.
     */
    public static function formatNational(string $phone, string $country = 'BJ'): ?string
    {
        return self::format($phone, $country, PhoneNumberFormat::NATIONAL);
    }

    /**
     * Formate un numéro valide au format E.164 (+22901XXXXXXXX).
     *
     * @return string|null Null si le numéro est invalide.
     */
    public static function formatE164(string $phone, string $country = 'BJ'): ?string
    {
        return self::format($phone, $country, PhoneNumberFormat::E164);
    }

    /**
     * Valide et normalise un numéro béninois (10 chiffres commençant par 01) au format E.164 (+22901XXXXXXXX).
     *
     * Accepte les formats nationaux (01XXXXXXXX, 01 XX XX XX XX) comme internationaux (+22901XXXXXXXX, 0022901XXXXXXXX).
     *
     * @return string|null Le numéro normalisé en E.164 ou null s'il est invalide.
     */
    public static function formatBeninE164(string $phone): ?string
    {
        $cleaned = trim($phone);
        if ($cleaned === '') {
            return null;
        }

        try {
            $util   = self::phoneUtil();
            $number = $util->parse($cleaned, 'BJ');

            if (!$util->isValidNumber($number) || $util->getRegionCodeForNumber($number) !== 'BJ') {
                return null;
            }

            $e164 = $util->format($number, PhoneNumberFormat::E164);

            return preg_match('/^\+22901\d{8}$/', $e164) === 1 ? $e164 : null;
        } catch (NumberParseException) {
            return null;
        }
    }

    /**
     * Méthode interne de formatage.
     *
     * @param string $phone   Numéro à formater.
     * @param string $country Code pays ISO2 par défaut.
     * @param PhoneNumberFormat   $format  Constante PhoneNumberFormat::*.
     * @return string|null Null si le numéro est invalide.
     */
    private static function format(string $phone, string $country, PhoneNumberFormat $format): ?string
    {
        try {
            $util   = self::phoneUtil();
            $number = $util->parse($phone, $country);

            if (!$util->isValidNumber($number)) {
                return null;
            }

            return $util->format($number, $format);
        } catch (NumberParseException) {
            return null;
        }
    }
}