<?php

namespace Vinted\Utils\Module\Annonce;

use Vinted\Core\Client;

class SearchUtils
{
    /**
     * Récupère une catégorie par son UUID (avec ses règles de publication).
     *
     * @return array<string, mixed>|null
     */
    public function findCategorieById(string $categorieId): ?array
    {
        return Client::one(
            'SELECT id, nom, slug, actif, moderation_prealable, photos_min, photos_max, video_autorisee, supprime_le
             FROM categories
             WHERE id = :id
             LIMIT 1',
            [':id' => trim($categorieId)]
        );
    }

    /**
     * Retourne les attributs dynamiques d'une catégorie, triés par ordre.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAttributsByCategorieId(string $categorieId): array
    {
        return Client::all(
            'SELECT id, code, libelle, type, options, unite, obligatoire, filtrable, public, sensible, regles, ordre
             FROM attributs_categorie
             WHERE categorie_id = :categorie_id
             ORDER BY ordre ASC, cree_le ASC',
            [':categorie_id' => trim($categorieId)]
        );
    }

    /**
     * Récupère une annonce non supprimée appartenant à un utilisateur donné.
     *
     * @return array<string, mixed>|null
     */
    public function findByIdForOwner(string $annonceId, string $utilisateurId): ?array
    {
        return Client::one(
            'SELECT
                a.*,
                c.nom AS categorie_nom,
                c.slug AS categorie_slug,
                c.moderation_prealable,
                c.photos_min,
                c.photos_max,
                c.video_autorisee
             FROM annonces a
             INNER JOIN categories c ON c.id = a.categorie_id
             WHERE a.id = :id
               AND a.utilisateur_id = :utilisateur_id
               AND a.supprime_le IS NULL
             LIMIT 1',
            [
                ':id'             => trim($annonceId),
                ':utilisateur_id' => trim($utilisateurId),
            ]
        );
    }

    /**
     * Liste les images d'une annonce, ordonnées par position.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findImagesByAnnonceId(string $annonceId): array
    {
        return Client::all(
            'SELECT id, cle_fichier, cle_miniature, ordre, principale, largeur, hauteur, poids, cree_le
             FROM annonce_images
             WHERE annonce_id = :annonce_id
             ORDER BY ordre ASC, cree_le ASC',
            [':annonce_id' => trim($annonceId)]
        );
    }

    /**
     * Compte le nombre de photos enregistrées pour une annonce.
     */
    public function countImagesByAnnonceId(string $annonceId): int
    {
        return (int) Client::scalar(
            'SELECT COUNT(*) FROM annonce_images WHERE annonce_id = :annonce_id',
            [':annonce_id' => trim($annonceId)]
        );
    }

    /**
     * Récupère la vidéo associée à une annonce (si présente).
     *
     * @return array<string, mixed>|null
     */
    public function findVideoByAnnonceId(string $annonceId): ?array
    {
        return Client::one(
            'SELECT id, cle_fichier, cle_miniature, duree_secondes, poids, largeur, hauteur, mime, statut, motif_refus, cree_le
             FROM annonce_videos
             WHERE annonce_id = :annonce_id
             ORDER BY cree_le DESC
             LIMIT 1',
            [':annonce_id' => trim($annonceId)]
        );
    }

    /**
     * Récupère les valeurs d'attributs saisies pour une annonce avec leurs métadonnées.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findValeursAttributsByAnnonceId(string $annonceId): array
    {
        return Client::all(
            'SELECT
                v.id,
                v.attribut_id,
                v.valeur,
                v.valeur_nombre,
                v.valeur_date,
                ac.code,
                ac.libelle,
                ac.type,
                ac.options,
                ac.unite,
                ac.obligatoire,
                ac.public,
                ac.sensible,
                ac.regles,
                ac.ordre
             FROM annonce_valeurs_attributs v
             INNER JOIN attributs_categorie ac ON ac.id = v.attribut_id
             WHERE v.annonce_id = :annonce_id
             ORDER BY ac.ordre ASC',
            [':annonce_id' => trim($annonceId)]
        );
    }

    /**
     * Vérifie si une empreinte IMEI est déjà active sur une autre annonce.
     */
    public function hasOtherActiveImei(string $empreinte, string $excludeAnnonceId): bool
    {
        return Client::exists(
            'SELECT 1
             FROM annonce_imei
             WHERE empreinte_active = :empreinte
               AND annonce_id <> :annonce_id
             LIMIT 1',
            [
                ':empreinte'  => $empreinte,
                ':annonce_id' => trim($excludeAnnonceId),
            ]
        );
    }

    /**
     * Liste paginée des annonces d'un utilisateur avec filtres (statut, catégorie, mot du titre).
     *
     * @param array<string, mixed> $filtres
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, par_page: int}
     */
    public function listByOwner(string $utilisateurId, array $filtres = [], int $page = 1, int $parPage = 20): array
    {
        $page    = max(1, $page);
        $parPage = max(1, min(50, $parPage));
        $offset  = ($page - 1) * $parPage;

        $where  = ['a.utilisateur_id = :utilisateur_id', 'a.supprime_le IS NULL'];
        $params = [':utilisateur_id' => trim($utilisateurId)];

        if (!empty($filtres['statut'])) {
            $where[] = 'a.statut = :statut';
            $params[':statut'] = (string) $filtres['statut'];
        }

        if (!empty($filtres['categorie_id'])) {
            $where[] = 'a.categorie_id = :categorie_id';
            $params[':categorie_id'] = trim((string) $filtres['categorie_id']);
        }

        if (!empty($filtres['mot'])) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $filtres['mot']));
            $where[] = 'a.titre LIKE :mot';
            $params[':mot'] = '%' . $escaped . '%';
        }

        $whereSql = implode(' AND ', $where);

        $total = (int) Client::scalar(
            "SELECT COUNT(*) FROM annonces a WHERE {$whereSql}",
            $params
        );

        $items = Client::all(
            "SELECT
                a.id,
                a.titre,
                a.etat,
                a.prix_vendeur,
                a.commission_montant,
                a.prix_affiche,
                a.statut,
                a.motif_refus,
                a.a_video,
                a.nb_vues,
                a.cree_le,
                a.modifie_le,
                a.publiee_le,
                a.expire_le,
                c.id AS categorie_id,
                c.nom AS categorie_nom,
                c.slug AS categorie_slug,
                (
                    SELECT COALESCE(ai.cle_miniature, ai.cle_fichier)
                    FROM annonce_images ai
                    WHERE ai.annonce_id = a.id
                    ORDER BY ai.principale DESC, ai.ordre ASC, ai.cree_le ASC
                    LIMIT 1
                ) AS miniature_cle
             FROM annonces a
             INNER JOIN categories c ON c.id = a.categorie_id
             WHERE {$whereSql}
             ORDER BY a.modifie_le DESC, a.cree_le DESC
             LIMIT " . (int) $parPage . ' OFFSET ' . (int) $offset,
            $params
        );

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'par_page' => $parPage,
        ];
    }

    /**
     * Retourne les UUID des modérateurs et administrateurs actifs.
     *
     * @return string[]
     */
    public function findActiveModeratorsAndAdminIds(): array
    {
        $rows = Client::all(
            "SELECT u.id
             FROM utilisateurs u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE UPPER(r.nom) IN ('ADMINISTRATEUR', 'MODERATEUR')
               AND u.statut = 'ACTIF'
               AND u.supprime_le IS NULL"
        );

        return array_column($rows, 'id');
    }
}
