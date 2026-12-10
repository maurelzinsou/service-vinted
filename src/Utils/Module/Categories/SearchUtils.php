<?php

namespace Vinted\Utils\Module\Categories;

use Vinted\Core\Client;

class SearchUtils
{
    /**
     * Retourne toutes les catégories actives (non supprimées), triées par ordre.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAllActive(): array
    {
        return Client::all(
            'SELECT id, parent_id, nom, slug, description, icone, ordre,
                    moderation_prealable, photos_min, photos_max, video_autorisee
             FROM categories
             WHERE actif = 1
               AND supprime_le IS NULL
             ORDER BY ordre ASC, nom ASC'
        );
    }

    /**
     * Retourne une catégorie active par son slug.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveBySlug(string $slug): ?array
    {
        return Client::one(
            'SELECT id, parent_id, nom, slug, description, icone, ordre,
                    moderation_prealable, photos_min, photos_max, video_autorisee
             FROM categories
             WHERE slug = :slug
               AND actif = 1
               AND supprime_le IS NULL
             LIMIT 1',
            [':slug' => trim($slug)]
        );
    }

    /**
     * Retourne une catégorie (active ou inactive, non supprimée) par son UUID.
     *
     * @return array<string, mixed>|null
     */
    public function findById(string $id): ?array
    {
        return Client::one(
            'SELECT id, parent_id, nom, slug, description, icone, ordre, actif,
                    commission_taux, commission_minimum, moderation_prealable,
                    photos_min, photos_max, video_autorisee, cree_le, modifie_le
             FROM categories
             WHERE id = :id
               AND supprime_le IS NULL
             LIMIT 1',
            [':id' => trim($id)]
        );
    }

    /**
     * Retourne la liste complète des catégories (actives et inactives) avec compteurs
     * d'annonces (non supprimées) et d'attributs, filtrable par `actif` et `parent_id`.
     *
     * @param array{actif?: bool, parent_id?: ?string, has_parent_filter?: bool} $filtres
     * @return array<int, array<string, mixed>>
     */
    public function listAdmin(array $filtres = []): array
    {
        $conditions = ['c.supprime_le IS NULL'];
        $params = [];

        if (array_key_exists('actif', $filtres) && $filtres['actif'] !== null) {
            $conditions[] = 'c.actif = :actif';
            $params[':actif'] = $filtres['actif'] ? 1 : 0;
        }

        if (!empty($filtres['has_parent_filter'])) {
            if ($filtres['parent_id'] === null) {
                $conditions[] = 'c.parent_id IS NULL';
            } else {
                $conditions[] = 'c.parent_id = :parent_id';
                $params[':parent_id'] = $filtres['parent_id'];
            }
        }

        $sql = 'SELECT
                    c.id, c.parent_id, c.nom, c.slug, c.description, c.icone,
                    c.ordre, c.actif, c.commission_taux, c.commission_minimum,
                    c.moderation_prealable, c.photos_min, c.photos_max, c.video_autorisee,
                    c.cree_le, c.modifie_le,
                    COALESCE(ann.nb_annonces, 0) AS nb_annonces,
                    COALESCE(att.nb_attributs, 0) AS nb_attributs
                FROM categories c
                LEFT JOIN (
                    SELECT categorie_id, COUNT(*) AS nb_annonces
                    FROM annonces
                    WHERE supprime_le IS NULL
                    GROUP BY categorie_id
                ) ann ON ann.categorie_id = c.id
                LEFT JOIN (
                    SELECT categorie_id, COUNT(*) AS nb_attributs
                    FROM attributs_categorie
                    GROUP BY categorie_id
                ) att ON att.categorie_id = c.id
                WHERE ' . implode(' AND ', $conditions) . '
                ORDER BY c.ordre ASC, c.nom ASC';

        return Client::all($sql, $params);
    }

    /**
     * Retourne la liste ordonnée des attributs d'une catégorie.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAttributsByCategorieId(string $categorieId): array
    {
        return Client::all(
            'SELECT id, categorie_id, code, libelle, type, options, unite,
                    obligatoire, filtrable, public, sensible, regles, ordre
             FROM attributs_categorie
             WHERE categorie_id = :categorie_id
             ORDER BY ordre ASC, libelle ASC',
            [':categorie_id' => trim($categorieId)]
        );
    }

    /**
     * Retourne des statistiques d'annonces et de sous-catégories pour une catégorie.
     *
     * @return array<string, int>
     */
    public function getAdminStats(string $categorieId): array
    {
        $id = trim($categorieId);

        $annonces = Client::one(
            "SELECT
                COUNT(*) AS total_annonces,
                COALESCE(SUM(statut = 'PUBLIEE'), 0) AS annonces_publiees,
                COALESCE(SUM(statut = 'EN_ATTENTE'), 0) AS annonces_en_attente,
                COALESCE(SUM(statut = 'VENDUE'), 0) AS annonces_vendues,
                COALESCE(SUM(statut = 'BROUILLON'), 0) AS annonces_brouillon
             FROM annonces
             WHERE categorie_id = :categorie_id
               AND supprime_le IS NULL",
            [':categorie_id' => $id]
        );

        $nbSousCategories = (int) Client::scalar(
            'SELECT COUNT(*) FROM categories WHERE parent_id = :parent_id AND supprime_le IS NULL',
            [':parent_id' => $id]
        );

        $nbAttributs = (int) Client::scalar(
            'SELECT COUNT(*) FROM attributs_categorie WHERE categorie_id = :categorie_id',
            [':categorie_id' => $id]
        );

        return [
            'total_annonces'      => (int) ($annonces['total_annonces'] ?? 0),
            'annonces_publiees'   => (int) ($annonces['annonces_publiees'] ?? 0),
            'annonces_en_attente' => (int) ($annonces['annonces_en_attente'] ?? 0),
            'annonces_vendues'    => (int) ($annonces['annonces_vendues'] ?? 0),
            'annonces_brouillon'  => (int) ($annonces['annonces_brouillon'] ?? 0),
            'nb_sous_categories'  => $nbSousCategories,
            'nb_attributs'        => $nbAttributs,
        ];
    }

    /**
     * Retourne les paramètres globaux de commission depuis `parametres`.
     *
     * @return array{taux: ?float, minimum: ?int}
     */
    public function getCommissionGlobale(): array
    {
        $rows = Client::all(
            "SELECT cle, valeur
             FROM parametres
             WHERE cle IN ('commission_taux_global', 'commission_minimum_global')"
        );

        $map = [];
        foreach ($rows as $row) {
            $map[$row['cle']] = $row['valeur'];
        }

        return [
            'taux'    => isset($map['commission_taux_global']) ? (float) $map['commission_taux_global'] : null,
            'minimum' => isset($map['commission_minimum_global']) ? (int) $map['commission_minimum_global'] : null,
        ];
    }

    /**
     * Calcule le prochain numéro d'ordre disponible au niveau donné (racine ou sous un parent).
     */
    public function getNextOrdre(?string $parentId = null): int
    {
        if ($parentId === null || $parentId === '') {
            return (int) Client::scalar(
                'SELECT COALESCE(MAX(ordre), 0) + 1
                 FROM categories
                 WHERE parent_id IS NULL AND supprime_le IS NULL'
            );
        }

        return (int) Client::scalar(
            'SELECT COALESCE(MAX(ordre), 0) + 1
             FROM categories
             WHERE parent_id = :parent_id AND supprime_le IS NULL',
            [':parent_id' => trim($parentId)]
        );
    }

    /**
     * Compte les annonces non supprimées rattachées à une catégorie.
     */
    public function countNonDeletedAnnonces(string $categorieId): int
    {
        return (int) Client::scalar(
            'SELECT COUNT(*) FROM annonces WHERE categorie_id = :id AND supprime_le IS NULL',
            [':id' => trim($categorieId)]
        );
    }

    /**
     * Compte les sous-catégories non supprimées d'une catégorie.
     */
    public function countNonDeletedChildren(string $categorieId): int
    {
        return (int) Client::scalar(
            'SELECT COUNT(*) FROM categories WHERE parent_id = :id AND supprime_le IS NULL',
            [':id' => trim($categorieId)]
        );
    }

    /**
     * Retourne le nombre de catégories actives/inactives (non supprimées) correspondant aux UUID fournis.
     *
     * @param string[] $ids
     */
    public function countExistingByIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $placeholders = [];
        $params = [];
        foreach (array_values($ids) as $i => $id) {
            $key = ':id_' . $i;
            $placeholders[] = $key;
            $params[$key] = $id;
        }

        return (int) Client::scalar(
            'SELECT COUNT(*) FROM categories WHERE supprime_le IS NULL AND id IN (' . implode(', ', $placeholders) . ')',
            $params
        );
    }

    /**
     * Retourne un attribut de catégorie par son UUID.
     *
     * @return array<string, mixed>|null
     */
    public function findAttributById(string $id): ?array
    {
        return Client::one(
            'SELECT id, categorie_id, code, libelle, type, options, unite,
                    obligatoire, filtrable, public, sensible, regles, ordre
             FROM attributs_categorie
             WHERE id = :id
             LIMIT 1',
            [':id' => trim($id)]
        );
    }

    /**
     * Vérifie si un code d'attribut existe déjà dans une catégorie donnée.
     */
    public function attributCodeExists(string $categorieId, string $code): bool
    {
        return Client::exists(
            'SELECT 1
             FROM attributs_categorie
             WHERE categorie_id = :categorie_id AND code = :code
             LIMIT 1',
            [
                ':categorie_id' => trim($categorieId),
                ':code'         => strtolower(trim($code)),
            ]
        );
    }

    /**
     * Calcule le prochain ordre disponible pour un attribut d'une catégorie.
     */
    public function getNextAttributOrdre(string $categorieId): int
    {
        return (int) Client::scalar(
            'SELECT COALESCE(MAX(ordre), 0) + 1
             FROM attributs_categorie
             WHERE categorie_id = :categorie_id',
            [':categorie_id' => trim($categorieId)]
        );
    }

    /**
     * Compte le nombre de valeurs enregistrées pour un attribut dans `annonce_valeurs_attributs`.
     */
    public function countAttributValues(string $attributId): int
    {
        return (int) Client::scalar(
            'SELECT COUNT(*) FROM annonce_valeurs_attributs WHERE attribut_id = :attribut_id',
            [':attribut_id' => trim($attributId)]
        );
    }

    /**
     * Retourne le nombre d'attributs appartenant à une catégorie parmi une liste d'UUID.
     *
     * @param string[] $ids
     */
    public function countExistingAttributsByIds(string $categorieId, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $placeholders = [];
        $params = [':categorie_id' => trim($categorieId)];
        foreach (array_values($ids) as $i => $id) {
            $key = ':id_' . $i;
            $placeholders[] = $key;
            $params[$key] = $id;
        }

        return (int) Client::scalar(
            'SELECT COUNT(*) FROM attributs_categorie WHERE categorie_id = :categorie_id AND id IN (' . implode(', ', $placeholders) . ')',
            $params
        );
    }
}
