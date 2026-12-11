<?php

namespace Vinted\Services\Annonce;

use InvalidArgumentException;
use RuntimeException;
use Vinted\Services\StorageService;
use Vinted\Utils\Enum;
use Vinted\Utils\Module\Annonce\SearchUtils;
use Vinted\Utils\StringUtils;

class LectureService
{
    private SearchUtils $searchUtils;
    private StorageService $storageService;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?StorageService $storageService = null
    ) {
        $this->searchUtils    = $searchUtils ?? new SearchUtils();
        $this->storageService = $storageService ?? new StorageService();
    }

    /**
     * GET /mes-annonces — Liste paginée des annonces du vendeur connecté.
     *
     * @param array<string, mixed> $filtres
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, par_page: int}
     */
    public function mesAnnonces(string $utilisateurId, array $filtres = []): array
    {
        $cleanFiltres = [];

        if (isset($filtres['statut']) && is_string($filtres['statut']) && trim($filtres['statut']) !== '') {
            $statut = strtoupper(trim($filtres['statut']));
            if (!in_array($statut, Enum::ANNONCE['statut'], true)) {
                throw new InvalidArgumentException('Statut d\'annonce invalide.', 422);
            }
            $cleanFiltres['statut'] = $statut;
        }

        if (isset($filtres['categorie_id']) && is_string($filtres['categorie_id']) && trim($filtres['categorie_id']) !== '') {
            $categorieId = trim($filtres['categorie_id']);
            if (!StringUtils::isUuid($categorieId)) {
                throw new InvalidArgumentException('Identifiant de catégorie invalide.', 422);
            }
            $cleanFiltres['categorie_id'] = $categorieId;
        }

        $mot = $filtres['mot'] ?? $filtres['recherche'] ?? $filtres['q'] ?? null;
        if (is_string($mot) && trim($mot) !== '') {
            $cleanFiltres['mot'] = trim($mot);
        }

        $page    = isset($filtres['page']) ? max(1, (int) $filtres['page']) : 1;
        $parPage = isset($filtres['par_page']) ? max(1, min(50, (int) $filtres['par_page'])) : 20;

        $result = $this->searchUtils->listByOwner($utilisateurId, $cleanFiltres, $page, $parPage);

        $items = array_map(function (array $row): array {
            $miniatureCle = $row['miniature_cle'] ?? null;

            return [
                'id'                 => $row['id'],
                'titre'              => $row['titre'],
                'etat'               => $row['etat'],
                'prix_vendeur'       => (int) $row['prix_vendeur'],
                'commission_montant' => (int) $row['commission_montant'],
                'prix_affiche'       => (int) $row['prix_affiche'],
                'statut'             => $row['statut'],
                'motif_refus'        => $row['motif_refus'] ?? null,
                'miniature_url'      => is_string($miniatureCle) && $miniatureCle !== ''
                    ? $this->publicUrlSafe($miniatureCle)
                    : null,
                'a_video'            => (bool) ($row['a_video'] ?? false),
                'nb_vues'            => (int) ($row['nb_vues'] ?? 0),
                'categorie'          => [
                    'id'   => $row['categorie_id'],
                    'nom'  => $row['categorie_nom'],
                    'slug' => $row['categorie_slug'],
                ],
                'cree_le'            => $row['cree_le'],
                'modifie_le'         => $row['modifie_le'],
                'publiee_le'         => $row['publiee_le'] ?? null,
                'expire_le'          => $row['expire_le'] ?? null,
            ];
        }, $result['items']);

        return [
            'items'    => $items,
            'total'    => $result['total'],
            'page'     => $result['page'],
            'par_page' => $result['par_page'],
        ];
    }

    /**
     * GET /mes-annonces/{id} — Fiche complète de l'annonce pour le propriétaire (y compris lieu_retrait et attributs sensibles déchiffrés).
     *
     * @return array<string, mixed>
     */
    public function monAnnonceDetail(string $utilisateurId, string $annonceId): array
    {
        $annonceId = trim($annonceId);
        if (!StringUtils::isUuid($annonceId)) {
            throw new RuntimeException('Annonce introuvable.', 404);
        }

        $row = $this->searchUtils->findByIdForOwner($annonceId, $utilisateurId);
        if ($row === null) {
            throw new RuntimeException('Annonce introuvable.', 404);
        }

        $images = array_map(function (array $img): array {
            return [
                'id'            => $img['id'],
                'url'           => $this->publicUrlSafe((string) $img['cle_fichier']),
                'miniature_url' => !empty($img['cle_miniature'])
                    ? $this->publicUrlSafe((string) $img['cle_miniature'])
                    : null,
                'ordre'         => (int) $img['ordre'],
                'principale'    => (bool) $img['principale'],
                'largeur'       => isset($img['largeur']) ? (int) $img['largeur'] : null,
                'hauteur'       => isset($img['hauteur']) ? (int) $img['hauteur'] : null,
                'poids'         => isset($img['poids']) ? (int) $img['poids'] : null,
            ];
        }, $this->searchUtils->findImagesByAnnonceId($annonceId));

        $videoRow = $this->searchUtils->findVideoByAnnonceId($annonceId);
        $video = $videoRow === null ? null : [
            'id'             => $videoRow['id'],
            'url'            => $this->publicUrlSafe((string) $videoRow['cle_fichier']),
            'miniature_url'  => !empty($videoRow['cle_miniature'])
                ? $this->publicUrlSafe((string) $videoRow['cle_miniature'])
                : null,
            'duree_secondes' => isset($videoRow['duree_secondes']) ? (int) $videoRow['duree_secondes'] : null,
            'poids'          => isset($videoRow['poids']) ? (int) $videoRow['poids'] : null,
            'statut'         => $videoRow['statut'],
            'motif_refus'    => $videoRow['motif_refus'] ?? null,
        ];

        $attributs = array_map(function (array $attr): array {
            $isSensible = (bool) ($attr['sensible'] ?? false);
            $rawVal     = (string) $attr['valeur'];

            if ($isSensible) {
                $decrypted = StringUtils::decrypt($rawVal);
                $valeur    = $decrypted !== null
                    ? StringUtils::maskSensitive($decrypted, 4)
                    : '****';
            } else {
                $valeur = $this->castAttributeValue($rawVal, (string) $attr['type']);
            }

            return [
                'attribut_id' => $attr['attribut_id'],
                'code'        => $attr['code'],
                'libelle'     => $attr['libelle'],
                'type'        => $attr['type'],
                'unite'       => $attr['unite'] ?? null,
                'obligatoire' => (bool) $attr['obligatoire'],
                'public'      => (bool) $attr['public'],
                'sensible'    => $isSensible,
                'valeur'      => $valeur,
            ];
        }, $this->searchUtils->findValeursAttributsByAnnonceId($annonceId));

        return [
            'id'                   => $row['id'],
            'titre'                => $row['titre'],
            'description'          => $row['description'],
            'etat'                 => $row['etat'],
            'prix_vendeur'         => (int) $row['prix_vendeur'],
            'commission_taux'      => (string) $row['commission_taux'],
            'commission_montant'   => (int) $row['commission_montant'],
            'prix_affiche'         => (int) $row['prix_affiche'],
            'livraison_disponible' => (bool) $row['livraison_disponible'],
            'frais_livraison'      => $row['frais_livraison'] !== null ? (int) $row['frais_livraison'] : null,
            'retrait_disponible'   => (bool) $row['retrait_disponible'],
            'ville'                => $row['ville'],
            'quartier'             => $row['quartier'] ?? null,
            'lieu_retrait'         => $row['lieu_retrait'] ?? null,
            'statut'               => $row['statut'],
            'motif_refus'          => $row['motif_refus'] ?? null,
            'a_video'              => (bool) ($row['a_video'] ?? false),
            'nb_vues'              => (int) ($row['nb_vues'] ?? 0),
            'categorie'            => [
                'id'                   => $row['categorie_id'],
                'nom'                  => $row['categorie_nom'],
                'slug'                 => $row['categorie_slug'],
                'moderation_prealable' => (bool) $row['moderation_prealable'],
                'photos_min'           => (int) $row['photos_min'],
                'photos_max'           => (int) $row['photos_max'],
                'video_autorisee'      => (bool) $row['video_autorisee'],
            ],
            'images'               => $images,
            'video'                => $video,
            'attributs'            => $attributs,
            'cree_le'              => $row['cree_le'],
            'modifie_le'           => $row['modifie_le'],
            'publiee_le'           => $row['publiee_le'] ?? null,
            'expire_le'            => $row['expire_le'] ?? null,
        ];
    }

    private function publicUrlSafe(string $cle): string
    {
        return $this->storageService->url($cle);
    }

    private function castAttributeValue(string $valeur, string $type): mixed
    {
        return match ($type) {
            'NOMBRE'  => is_numeric($valeur) ? (str_contains($valeur, '.') ? (float) $valeur : (int) $valeur) : $valeur,
            'BOOLEEN' => $valeur === '1' || mb_strtolower($valeur, 'UTF-8') === 'true',
            default   => $valeur,
        };
    }
}
