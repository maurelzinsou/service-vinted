<?php

namespace Vinted\Utils\Models;

use InvalidArgumentException;
use Vinted\Core\Client;

class Categorie
{
    private const SLUG_MAX_LENGTH = 120;

    /**
     * Génère un slug ASCII URL-safe à partir d'un libellé.
     */
    public static function genererSlug(string $nom): string
    {
        $texte = trim($nom);
        if ($texte === '') {
            return '';
        }

        // Remplacement explicite des accents courants avant iconv pour rester indépendant de la locale système.
        $remplacements = [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
            'ç' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'ý' => 'y', 'ÿ' => 'y',
            'œ' => 'oe', 'æ' => 'ae',
            'À' => 'a', 'Â' => 'a', 'Ä' => 'a', 'Á' => 'a', 'Ã' => 'a', 'Å' => 'a',
            'Ç' => 'c',
            'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e',
            'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
            'Ñ' => 'n',
            'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Ö' => 'o', 'Õ' => 'o',
            'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u',
            'Ý' => 'y', 'Ÿ' => 'y',
            'Œ' => 'oe', 'Æ' => 'ae',
        ];
        $texte = strtr($texte, $remplacements);

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texte);
            if ($converted !== false) {
                $texte = $converted;
            }
        }

        $slug = strtolower($texte);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        if (strlen($slug) > self::SLUG_MAX_LENGTH) {
            $slug = rtrim(substr($slug, 0, self::SLUG_MAX_LENGTH), '-');
        }

        return $slug;
    }

    /**
     * Génère un slug unique en base de données (ajoute -2, -3... si déjà pris).
     */
    public static function slugUnique(string $nom, ?string $excludeId = null): string
    {
        $base = self::genererSlug($nom);
        if ($base === '') {
            throw new InvalidArgumentException('Impossible de générer un slug valide à partir du nom fourni.', 422);
        }

        $candidat = $base;
        $compteur = 2;

        while (self::slugExiste($candidat, $excludeId)) {
            $suffixe = '-' . $compteur;
            $maxBase = self::SLUG_MAX_LENGTH - strlen($suffixe);
            $tronque = rtrim(substr($base, 0, $maxBase), '-');
            $candidat = ($tronque !== '' ? $tronque : 'cat') . $suffixe;
            $compteur++;
        }

        return $candidat;
    }

    /**
     * Formate une ligne de catégorie pour les endpoints publics.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formaterPourPublic(array $row): array
    {
        return [
            'id'                   => $row['id'],
            'parent_id'            => $row['parent_id'] ?? null,
            'nom'                  => $row['nom'],
            'slug'                 => $row['slug'],
            'description'          => $row['description'] ?? null,
            'icone'                => $row['icone'] ?? null,
            'ordre'                => (int) ($row['ordre'] ?? 0),
            'moderation_prealable' => (bool) ($row['moderation_prealable'] ?? false),
            'photos_min'           => (int) ($row['photos_min'] ?? 1),
            'photos_max'           => (int) ($row['photos_max'] ?? 8),
            'video_autorisee'      => (bool) ($row['video_autorisee'] ?? true),
        ];
    }

    /**
     * Formate une ligne de catégorie pour les endpoints d'administration.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formaterPourAdmin(array $row): array
    {
        $base = self::formaterPourPublic($row);
        $base['actif'] = (bool) ($row['actif'] ?? true);
        $base['commission_taux'] = $row['commission_taux'] !== null ? (float) $row['commission_taux'] : null;
        $base['commission_minimum'] = $row['commission_minimum'] !== null ? (int) $row['commission_minimum'] : null;
        $base['cree_le'] = $row['cree_le'] ?? null;
        $base['modifie_le'] = $row['modifie_le'] ?? null;

        if (array_key_exists('nb_annonces', $row)) {
            $base['nb_annonces'] = (int) $row['nb_annonces'];
        }
        if (array_key_exists('nb_attributs', $row)) {
            $base['nb_attributs'] = (int) $row['nb_attributs'];
        }

        return $base;
    }

    /**
     * Formate une ligne d'attribut de catégorie (décodage JSON et typage bool/int).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function formaterAttribut(array $row): array
    {
        $options = null;
        if (!empty($row['options'])) {
            $decoded = is_string($row['options']) ? json_decode($row['options'], true) : $row['options'];
            $options = is_array($decoded) ? $decoded : null;
        }

        $regles = null;
        if (!empty($row['regles'])) {
            $decoded = is_string($row['regles']) ? json_decode($row['regles'], true) : $row['regles'];
            $regles = is_array($decoded) ? $decoded : null;
        }

        return [
            'id'           => $row['id'],
            'categorie_id' => $row['categorie_id'] ?? null,
            'code'         => $row['code'],
            'libelle'      => $row['libelle'],
            'type'        => $row['type'],
            'options'     => $options,
            'unite'       => $row['unite'] ?? null,
            'obligatoire' => (bool) ($row['obligatoire'] ?? false),
            'filtrable'   => (bool) ($row['filtrable'] ?? false),
            'public'      => (bool) ($row['public'] ?? true),
            'sensible'    => (bool) ($row['sensible'] ?? false),
            'regles'      => $regles,
            'ordre'       => (int) ($row['ordre'] ?? 0),
        ];
    }

    private static function slugExiste(string $slug, ?string $excludeId): bool
    {
        if ($excludeId !== null && $excludeId !== '') {
            return Client::exists(
                'SELECT 1 FROM categories WHERE slug = :slug AND id <> :id LIMIT 1',
                [':slug' => $slug, ':id' => $excludeId]
            );
        }

        return Client::exists(
            'SELECT 1 FROM categories WHERE slug = :slug LIMIT 1',
            [':slug' => $slug]
        );
    }
}
