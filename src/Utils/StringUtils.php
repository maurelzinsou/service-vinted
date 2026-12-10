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
     * Extrait la clé relative d'un fichier depuis son URL publique Cloudflare R2.
     *
     * @param string $url L'URL complète du fichier.
     * @return string|null La clé du fichier ou Null si l'URL ne correspond pas au bucket configuré.
     */
    public static function extraireKey(string $url): ?string
    {
        $base = rtrim(CLOUDFLARE_R2['PUBLIC_URL'], '/');
        if (strpos($url, $base) !== 0) {
            return null;
        }
        return ltrim(substr($url, strlen($base)), '/');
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
}
