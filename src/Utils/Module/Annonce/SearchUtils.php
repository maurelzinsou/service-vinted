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
                c.actif AS categorie_actif,
                c.supprime_le AS categorie_supprime_le,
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

    /**
     * Retourne les compteurs de modération (annonces et vidéos en attente + plus ancienne).
     *
     * @return array<string, mixed>
     */
    public function getModerationCounters(): array
    {
        $annonces = Client::one(
            "SELECT COUNT(*) AS total, MIN(modifie_le) AS plus_ancienne
             FROM annonces
             WHERE statut = 'EN_ATTENTE' AND supprime_le IS NULL"
        );

        $videos = Client::one(
            "SELECT COUNT(*) AS total, MIN(av.cree_le) AS plus_ancienne
             FROM annonce_videos av
             INNER JOIN annonces a ON a.id = av.annonce_id
             WHERE av.statut = 'EN_ATTENTE'
               AND a.statut IN ('EN_ATTENTE', 'PUBLIEE', 'EN_PAUSE')
               AND a.supprime_le IS NULL"
        );

        return [
            'annonces_en_attente'   => (int) ($annonces['total'] ?? 0),
            'annonce_plus_ancienne' => $annonces['plus_ancienne'] ?? null,
            'videos_en_attente'     => (int) ($videos['total'] ?? 0),
            'video_plus_ancienne'   => $videos['plus_ancienne'] ?? null,
        ];
    }

    /**
     * File paginée des annonces à modérer (plus ancienne en premier).
     *
     * @param array<string, mixed> $filtres
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, par_page: int}
     */
    public function listAnnoncesForModeration(array $filtres = [], int $page = 1, int $parPage = 20): array
    {
        $page    = max(1, $page);
        $parPage = max(1, min(50, $parPage));
        $offset  = ($page - 1) * $parPage;

        $statut = !empty($filtres['statut']) ? (string) $filtres['statut'] : 'EN_ATTENTE';
        $where  = ['a.supprime_le IS NULL', 'a.statut = :statut'];
        $params = [':statut' => $statut];

        if (!empty($filtres['categorie_id'])) {
            $where[] = 'a.categorie_id = :categorie_id';
            $params[':categorie_id'] = trim((string) $filtres['categorie_id']);
        }

        if (!empty($filtres['vendeur_id'])) {
            $where[] = 'a.utilisateur_id = :vendeur_id';
            $params[':vendeur_id'] = trim((string) $filtres['vendeur_id']);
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
                a.prix_vendeur,
                a.prix_affiche,
                a.statut,
                a.cree_le,
                a.modifie_le,
                c.id AS categorie_id,
                c.nom AS categorie_nom,
                c.slug AS categorie_slug,
                u.id AS vendeur_id,
                u.nom AS vendeur_nom,
                u.prenom AS vendeur_prenom,
                (
                    SELECT COALESCE(ai.cle_miniature, ai.cle_fichier)
                    FROM annonce_images ai
                    WHERE ai.annonce_id = a.id
                    ORDER BY ai.principale DESC, ai.ordre ASC, ai.cree_le ASC
                    LIMIT 1
                ) AS miniature_cle
             FROM annonces a
             INNER JOIN categories c ON c.id = a.categorie_id
             INNER JOIN utilisateurs u ON u.id = a.utilisateur_id
             WHERE {$whereSql}
             ORDER BY a.modifie_le ASC, a.cree_le ASC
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
     * Charge le dossier complet d'une annonce et le profil vendeur pour la modération.
     *
     * @return array<string, mixed>|null
     */
    public function findAnnonceForModeration(string $annonceId): ?array
    {
        return Client::one(
            "SELECT
                a.*,
                c.nom AS categorie_nom,
                c.slug AS categorie_slug,
                c.actif AS categorie_actif,
                c.supprime_le AS categorie_supprime_le,
                c.moderation_prealable,
                u.nom AS vendeur_nom,
                u.prenom AS vendeur_prenom,
                u.email AS vendeur_email,
                u.telephone AS vendeur_telephone,
                u.photo AS vendeur_photo,
                u.cree_le AS vendeur_cree_le,
                (
                    SELECT COUNT(*)
                    FROM annonces a2
                    WHERE a2.utilisateur_id = u.id AND a2.statut = 'PUBLIEE' AND a2.supprime_le IS NULL
                ) AS vendeur_annonces_actives,
                (
                    SELECT COUNT(*)
                    FROM annonces a3
                    WHERE a3.utilisateur_id = u.id AND a3.statut = 'REFUSEE' AND a3.supprime_le IS NULL
                ) AS vendeur_refus_passes
             FROM annonces a
             INNER JOIN categories c ON c.id = a.categorie_id
             INNER JOIN utilisateurs u ON u.id = a.utilisateur_id
             WHERE a.id = :id AND a.supprime_le IS NULL
             LIMIT 1",
            [':id' => trim($annonceId)]
        );
    }

    /**
     * Retourne l'historique des décisions de modération depuis `audits`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findModerationHistory(string $cible, string $cibleId): array
    {
        return Client::all(
            "SELECT
                au.id,
                au.utilisateur_id,
                au.action,
                au.detail,
                au.date_ajout,
                u.nom AS moderateur_nom,
                u.prenom AS moderateur_prenom,
                u.email AS moderateur_email
             FROM audits au
             LEFT JOIN utilisateurs u ON u.id = au.utilisateur_id
             WHERE JSON_UNQUOTE(JSON_EXTRACT(au.detail, '$.cible')) = :cible
               AND JSON_UNQUOTE(JSON_EXTRACT(au.detail, '$.cible_id')) = :cible_id
             ORDER BY au.date_ajout DESC",
            [
                ':cible'    => $cible,
                ':cible_id' => trim($cibleId),
            ]
        );
    }

    /**
     * File paginée des vidéos EN_ATTENTE dont l'annonce est EN_ATTENTE, PUBLIEE ou EN_PAUSE.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, par_page: int}
     */
    public function listVideosForModeration(int $page = 1, int $parPage = 20): array
    {
        $page    = max(1, $page);
        $parPage = max(1, min(50, $parPage));
        $offset  = ($page - 1) * $parPage;

        $whereSql = "av.statut = 'EN_ATTENTE'
                     AND a.statut IN ('EN_ATTENTE', 'PUBLIEE', 'EN_PAUSE')
                     AND a.supprime_le IS NULL";

        $total = (int) Client::scalar(
            "SELECT COUNT(*)
             FROM annonce_videos av
             INNER JOIN annonces a ON a.id = av.annonce_id
             WHERE {$whereSql}"
        );

        $items = Client::all(
            "SELECT
                av.id,
                av.annonce_id,
                av.cle_fichier,
                av.cle_miniature,
                av.duree_secondes,
                av.poids,
                av.largeur,
                av.hauteur,
                av.statut,
                av.cree_le,
                a.titre AS annonce_titre,
                a.statut AS annonce_statut,
                c.nom AS categorie_nom,
                u.id AS vendeur_id,
                u.nom AS vendeur_nom,
                u.prenom AS vendeur_prenom
             FROM annonce_videos av
             INNER JOIN annonces a ON a.id = av.annonce_id
             INNER JOIN categories c ON c.id = a.categorie_id
             INNER JOIN utilisateurs u ON u.id = a.utilisateur_id
             WHERE {$whereSql}
             ORDER BY av.cree_le ASC
             LIMIT " . (int) $parPage . ' OFFSET ' . (int) $offset
        );

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'par_page' => $parPage,
        ];
    }

    /**
     * Charge le détail d'une vidéo avec le résumé de son annonce et du vendeur.
     *
     * @return array<string, mixed>|null
     */
    public function findVideoForModeration(string $videoId): ?array
    {
        return Client::one(
            "SELECT
                av.*,
                a.titre AS annonce_titre,
                a.statut AS annonce_statut,
                a.utilisateur_id AS vendeur_id,
                a.prix_affiche AS annonce_prix_affiche,
                c.nom AS categorie_nom,
                u.nom AS vendeur_nom,
                u.prenom AS vendeur_prenom,
                u.email AS vendeur_email
             FROM annonce_videos av
             INNER JOIN annonces a ON a.id = av.annonce_id
             INNER JOIN categories c ON c.id = a.categorie_id
             INNER JOIN utilisateurs u ON u.id = a.utilisateur_id
             WHERE av.id = :id AND a.supprime_le IS NULL
             LIMIT 1",
            [':id' => trim($videoId)]
        );
    }

    /**
     * Retourne le nombre d'annonces non supprimées par statut pour un utilisateur.
     *
     * @return array<string, int>
     */
    public function countByStatutForOwner(string $utilisateurId): array
    {
        $rows = Client::all(
            'SELECT statut, COUNT(*) AS total
             FROM annonces
             WHERE utilisateur_id = :utilisateur_id
               AND supprime_le IS NULL
             GROUP BY statut',
            [':utilisateur_id' => trim($utilisateurId)]
        );

        $counts = [];
        foreach (\Vinted\Utils\Enum::ANNONCE['statut'] as $statut) {
            $counts[$statut] = 0;
        }

        $total = 0;
        foreach ($rows as $row) {
            $statut = (string) $row['statut'];
            $nb = (int) $row['total'];
            $counts[$statut] = $nb;
            $total += $nb;
        }

        $counts['total'] = $total;

        return $counts;
    }
}
