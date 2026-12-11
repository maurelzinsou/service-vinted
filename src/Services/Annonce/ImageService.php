<?php

namespace Vinted\Services\Annonce;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Vinted\Services\StorageService;
use Vinted\Utils\ImageUtils;
use Vinted\Utils\Module\Annonce\MediaUtils;
use Vinted\Utils\Module\Annonce\SearchUtils;
use Vinted\Utils\Module\Parametre\SearchUtils as ParametreSearchUtils;
use Vinted\Utils\StringUtils;

class ImageService
{
    private const STATUTS_AUTORISES = ['BROUILLON', 'EN_ATTENTE', 'PUBLIEE', 'EN_PAUSE', 'REFUSEE'];
    private const DEFAULT_PHOTOS_MAX = 8;

    private SearchUtils $searchUtils;
    private MediaUtils $mediaUtils;
    private ParametreSearchUtils $parametreSearchUtils;
    private StorageService $storageService;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?MediaUtils $mediaUtils = null,
        ?ParametreSearchUtils $parametreSearchUtils = null,
        ?StorageService $storageService = null
    ) {
        $this->searchUtils          = $searchUtils ?? new SearchUtils();
        $this->mediaUtils           = $mediaUtils ?? new MediaUtils();
        $this->parametreSearchUtils = $parametreSearchUtils ?? new ParametreSearchUtils();
        $this->storageService       = $storageService ?? new StorageService();
    }

    /**
     * POST /annonces/{id}/images — Ajoute une photo (détail + miniature WebP) à une annonce.
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public function ajouter(string $utilisateurId, string $annonceId, array $file): array
    {
        $annonce = $this->requireEditableOwnerAnnonce($utilisateurId, $annonceId);

        $stats = $this->mediaUtils->getImagesStats($annonce['id']);
        $limit = $this->resolvePhotosMax((int) ($annonce['photos_max'] ?? self::DEFAULT_PHOTOS_MAX));

        if ($stats['count'] >= $limit) {
            throw new InvalidArgumentException(
                "Limite de photos atteinte ({$limit} maximum pour cette catégorie).",
                422
            );
        }

        $processed = ImageUtils::traiterUpload($file);

        $detailUpload = $this->storageService->uploadContenu(
            $processed['detail'],
            'annonces/images',
            StorageService::ESPACE_PUBLIC,
            ['image/webp']
        );

        try {
            $miniUpload = $this->storageService->uploadContenu(
                $processed['miniature'],
                'annonces/miniatures',
                StorageService::ESPACE_PUBLIC,
                ['image/webp']
            );
        } catch (Throwable $e) {
            $this->storageService->supprimer($detailUpload['cle'], StorageService::ESPACE_PUBLIC);
            throw $e;
        }

        $isFirst = ($stats['count'] === 0);

        try {
            $imageId = $this->mediaUtils->createImage([
                'annonce_id'    => $annonce['id'],
                'cle_fichier'   => $detailUpload['cle'],
                'cle_miniature' => $miniUpload['cle'],
                'ordre'         => $stats['next_ordre'],
                'principale'    => $isFirst ? 1 : 0,
                'largeur'       => $processed['largeur'],
                'hauteur'       => $processed['hauteur'],
                'poids'         => $processed['poids'],
            ]);
        } catch (Throwable $e) {
            $this->storageService->supprimer($detailUpload['cle'], StorageService::ESPACE_PUBLIC);
            $this->storageService->supprimer($miniUpload['cle'], StorageService::ESPACE_PUBLIC);
            throw $e;
        }

        return [
            'id'            => $imageId,
            'url'           => $detailUpload['url'],
            'miniature_url' => $miniUpload['url'],
            'ordre'         => $stats['next_ordre'],
            'principale'    => $isFirst,
            'largeur'       => $processed['largeur'],
            'hauteur'       => $processed['hauteur'],
            'poids'         => $processed['poids'],
        ];
    }

    /**
     * PUT /annonces/{id}/images/ordre — Réordonne les photos d'une annonce (la première devient principale).
     *
     * @param array<mixed> $imageIds
     * @return array<int, array<string, mixed>>
     */
    public function reordonner(string $utilisateurId, string $annonceId, array $imageIds): array
    {
        $annonce = $this->requireEditableOwnerAnnonce($utilisateurId, $annonceId);

        if ($imageIds === []) {
            throw new InvalidArgumentException('La liste ordonnée des identifiants est requise.', 422);
        }

        $cleanIds = [];
        foreach ($imageIds as $id) {
            if (!is_string($id) || !StringUtils::isUuid(trim($id))) {
                throw new InvalidArgumentException('Identifiant de photo invalide.', 422);
            }
            $cleanIds[] = trim($id);
        }

        if (count(array_unique($cleanIds)) !== count($cleanIds)) {
            throw new InvalidArgumentException('La liste contient des identifiants en double.', 422);
        }

        $existing = $this->searchUtils->findImagesByAnnonceId($annonce['id']);
        $existingIds = array_column($existing, 'id');

        if (count($cleanIds) !== count($existingIds)) {
            throw new InvalidArgumentException(
                'La liste doit contenir exactement toutes les photos de l\'annonce.',
                422
            );
        }

        $sortedInput    = $cleanIds;
        $sortedExisting = $existingIds;
        sort($sortedInput);
        sort($sortedExisting);

        if ($sortedInput !== $sortedExisting) {
            throw new InvalidArgumentException('Un ou plusieurs identifiants ne appartiennent pas à cette annonce.', 422);
        }

        $this->mediaUtils->reorderImages($annonce['id'], $cleanIds);

        return array_map(function (array $img): array {
            return [
                'id'            => $img['id'],
                'url'           => $this->storageService->url((string) $img['cle_fichier']),
                'miniature_url' => !empty($img['cle_miniature'])
                    ? $this->storageService->url((string) $img['cle_miniature'])
                    : null,
                'ordre'         => (int) $img['ordre'],
                'principale'    => (bool) $img['principale'],
            ];
        }, $this->searchUtils->findImagesByAnnonceId($annonce['id']));
    }

    /**
     * DELETE /annonces/{id}/images/{imageId} — Supprime une photo (base + R2) et promeut la suivante si principale.
     */
    public function supprimer(string $utilisateurId, string $annonceId, string $imageId): void
    {
        $annonce = $this->requireEditableOwnerAnnonce($utilisateurId, $annonceId);

        $imageId = trim($imageId);
        if (!StringUtils::isUuid($imageId)) {
            throw new RuntimeException('Photo introuvable.', 404);
        }

        $image = $this->mediaUtils->findImageByIdAndAnnonce($imageId, $annonce['id']);
        if ($image === null) {
            throw new RuntimeException('Photo introuvable.', 404);
        }

        $stats = $this->mediaUtils->getImagesStats($annonce['id']);
        $photosMin = max(1, (int) ($annonce['photos_min'] ?? 1));

        if ($annonce['statut'] === 'PUBLIEE' && ($stats['count'] - 1) < $photosMin) {
            throw new InvalidArgumentException(
                "Impossible de supprimer cette photo : une annonce publiée exige au moins {$photosMin} photo(s).",
                422
            );
        }

        $this->mediaUtils->deleteImageAndPromoteNext(
            $annonce['id'],
            $imageId,
            (bool) ($image['principale'] ?? false)
        );

        $this->storageService->supprimer((string) $image['cle_fichier'], StorageService::ESPACE_PUBLIC);
        if (!empty($image['cle_miniature'])) {
            $this->storageService->supprimer((string) $image['cle_miniature'], StorageService::ESPACE_PUBLIC);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireEditableOwnerAnnonce(string $utilisateurId, string $annonceId): array
    {
        $annonceId = trim($annonceId);
        if (!StringUtils::isUuid($annonceId)) {
            throw new RuntimeException('Annonce introuvable.', 404);
        }

        $annonce = $this->searchUtils->findByIdForOwner($annonceId, $utilisateurId);
        if ($annonce === null) {
            throw new RuntimeException('Annonce introuvable.', 404);
        }

        if (!in_array($annonce['statut'], self::STATUTS_AUTORISES, true)) {
            throw new RuntimeException(
                'Les médias ne peuvent plus être modifiés dans le statut actuel (' . $annonce['statut'] . ').',
                409
            );
        }

        return $annonce;
    }

    private function resolvePhotosMax(int $categoriePhotosMax): int
    {
        $params = $this->parametreSearchUtils->findValeursByCles(['annonce_photos_max']);
        $globalMax = isset($params['annonce_photos_max'])
            ? (int) $params['annonce_photos_max']
            : self::DEFAULT_PHOTOS_MAX;

        return max(1, min($globalMax, max(1, $categoriePhotosMax)));
    }
}
