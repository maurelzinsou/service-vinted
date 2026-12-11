<?php

namespace Vinted\Utils;

class StringUtils
{
    /**
     * Génère une chaîne alphanumérique aléatoire sécurisée (utilisée pour les codes/tokens).
     *
     * @param int  $length      Longueur souhaitée du code (défaut: 16).
     * @param bool $numericOnly Si true, utilise uniquement des chiffres.
     * @return string           Le code généré.
     */
    public static function randomCode(int $length = 16, bool $numericOnly = false): string
    {
        $characters = $numericOnly
            ? '0123456789'
            : '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

        $max = strlen($characters) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $characters[random_int(0, $max)];
        }

        return $code;
    }

    /**
     * Vérifie si une chaîne est un UUID valide (v4).
     *
     * @param string $value La chaîne à tester.
     * @return bool         True si le format est un UUID.
     */
    public static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }

    /**
     * Détecte la présence de coordonnées (téléphone, email, URL, messagerie) dans un texte.
     */
    public static function contientCoordonnees(string $texte): bool
    {
        if (trim($texte) === '') {
            return false;
        }

        // Emails
        if (preg_match('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $texte) === 1) {
            return true;
        }

        // Liens / domaines de messagerie
        if (preg_match('#(?:https?://|www\.|wa\.me/|t\.me/|bit\.ly/)#i', $texte) === 1) {
            return true;
        }

        // Mentions explicites de messageries externes
        if (preg_match('/\b(whatsapp|telegram|viber)\b/iu', $texte) === 1) {
            return true;
        }

        // Numéros de téléphone (8 à 15 chiffres avec séparateurs éventuels)
        if (preg_match('/(?<!\d)(?:\+?\d[\s.\-()]*){8,15}(?!\d)/', $texte) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Chiffre une donnée sensible (ex: IMEI, numéro de série) en AES-256-GCM avec APP_KEY.
     */
    public static function encrypt(string $plain): string
    {
        $key = hash('sha256', (string) APP_KEY, true);
        $iv  = random_bytes(12);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plain,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            16
        );

        if ($ciphertext === false || strlen($tag) !== 16) {
            throw new \RuntimeException('Impossible de chiffrer la donnée sensible.', 500);
        }

        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Déchiffre une donnée sensible chiffrée avec StringUtils::encrypt().
     */
    public static function decrypt(string $encoded): ?string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= 28) {
            return null;
        }

        $iv         = substr($raw, 0, 12);
        $tag        = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $key        = hash('sha256', (string) APP_KEY, true);

        $plain = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return $plain === false ? null : $plain;
    }

    /**
     * Masque une donnée sensible en ne conservant que les derniers caractères visibles.
     */
    public static function maskSensitive(string $value, int $visibleEnd = 4): string
    {
        $len = mb_strlen($value, 'UTF-8');
        if ($len === 0) {
            return '';
        }

        if ($len <= $visibleEnd) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', $len - $visibleEnd) . mb_substr($value, -$visibleEnd, null, 'UTF-8');
    }
}
