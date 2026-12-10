<?php

namespace Vinted\Utils\Module\Parametre;

use Vinted\Core\Client;

class SearchUtils
{
    /**
     * Retourne tous les paramètres marqués publics.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findPublic(): array
    {
        return Client::all(
            'SELECT cle, valeur, type, description
             FROM parametres
             WHERE public = 1
             ORDER BY type ASC, cle ASC'
        );
    }

    /**
     * Retourne tous les paramètres avec les informations du dernier modificateur.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAllWithModifier(): array
    {
        return Client::all(
            'SELECT
                p.cle,
                p.valeur,
                p.type,
                p.description,
                p.public,
                p.modifie_par,
                p.modifie_le,
                u.nom AS modifie_par_nom,
                u.prenom AS modifie_par_prenom,
                u.email AS modifie_par_email
             FROM parametres p
             LEFT JOIN utilisateurs u ON u.id = p.modifie_par
             ORDER BY p.type ASC, p.cle ASC'
        );
    }

    /**
     * Retourne le détail d'un paramètre par sa clé, avec son dernier modificateur.
     *
     * @return array<string, mixed>|null
     */
    public function findByCle(string $cle): ?array
    {
        return Client::one(
            'SELECT
                p.cle,
                p.valeur,
                p.type,
                p.description,
                p.public,
                p.modifie_par,
                p.modifie_le,
                u.nom AS modifie_par_nom,
                u.prenom AS modifie_par_prenom,
                u.email AS modifie_par_email
             FROM parametres p
             LEFT JOIN utilisateurs u ON u.id = p.modifie_par
             WHERE p.cle = :cle
             LIMIT 1',
            [':cle' => trim($cle)]
        );
    }

    /**
     * Retourne l'historique complet (non paginé) des modifications d'un paramètre
     * depuis la table `audits` (type = 'PARAMETRES').
     *
     * @return array<int, array<string, mixed>>
     */
    public function findHistoriqueByCle(string $cle): array
    {
        return Client::all(
            "SELECT
                a.id,
                a.utilisateur_id,
                a.action,
                a.detail,
                a.date_ajout,
                u.nom AS modifie_par_nom,
                u.prenom AS modifie_par_prenom,
                u.email AS modifie_par_email
             FROM audits a
             LEFT JOIN utilisateurs u ON u.id = a.utilisateur_id
             WHERE a.type = 'PARAMETRES'
               AND JSON_UNQUOTE(JSON_EXTRACT(a.detail, '$.cle')) = :cle
             ORDER BY a.date_ajout DESC",
            [':cle' => trim($cle)]
        );
    }

    /**
     * Retourne un tableau associatif `cle => valeur` pour une liste de clés.
     *
     * @param string[] $cles
     * @return array<string, string>
     */
    public function findValeursByCles(array $cles): array
    {
        $cles = array_values(array_unique(array_filter(array_map('trim', $cles), fn (string $c): bool => $c !== '')));
        if ($cles === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($cles as $index => $cle) {
            $key = ':cle_' . $index;
            $placeholders[] = $key;
            $params[$key] = $cle;
        }

        $rows = Client::all(
            'SELECT cle, valeur FROM parametres WHERE cle IN (' . implode(', ', $placeholders) . ')',
            $params
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['cle']] = (string) $row['valeur'];
        }

        return $result;
    }
}
