<?php

namespace Vinted\Utils\Module\Annonce;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;

class MediaUtils
{
    public function transaction(callable $callback): mixed
    {
        return Client::transaction($callback);
    }

    /**
     * Récupère une image appartenant à une annonce donnée.
     *
     * @return array<string, mixed>|null
     */
    public function findImageByIdAndAnnonce(string $imageId, string $annonceId): ?array
    {
        return Client::one(
            'SELECT id, annonce_id, cle_fichier, cle_miniature, ordre, principale, largeur, hauteur, poids, cree_le
             FROM annonce_images
             WHERE id = :id AND annonce_id = :annonce_id
             LIMIT 1',
            [
                ':id'         => trim($imageId),
                ':annonce_id' => trim($annonceId),
            ]
        );
    }

    /**
     * Retourne le prochain numéro d'ordre et le nombre actuel d'images d'une annonce.
     *
     * @return array{count: int, next_ordre: int}
     */
    public function getImagesStats(string $annonceId): array
    {
        $row = Client::one(
            'SELECT COUNT(*) AS total, COALESCE(MAX(ordre), 0) AS max_ordre
             FROM annonce_images
             WHERE annonce_id = :annonce_id',
            [':annonce_id' => trim($annonceId)]
        );

        return [
            'count'      => (int) ($row['total'] ?? 0),
            'next_ordre' => ((int) ($row['max_ordre'] ?? 0)) + 1,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createImage(array $data): string
    {
        $id = $data['id'] ?? Uuid::uuid4()->toString();

        Client::insert('annonce_images', array_merge($data, ['id' => $id]));

        return $id;
    }

    /**
     * Réordonne toutes les images d'une annonce en transaction (la première devient principale).
     *
     * @param string[] $imageIds
     */
    public function reorderImages(string $annonceId, array $imageIds): void
    {
        Client::transaction(function () use ($annonceId, $imageIds): void {
            foreach (array_values($imageIds) as $index => $imageId) {
                Client::update(
                    'annonce_images',
                    [
                        'ordre'      => $index + 1,
                        'principale' => $index === 0 ? 1 : 0,
                    ],
                    'id = :id AND annonce_id = :annonce_id',
                    [
                        'id'         => $imageId,
                        'annonce_id' => $annonceId,
                    ]
                );
            }
        });
    }

    /**
     * Supprime une image en base et promeut la suivante si elle était principale.
     */
    public function deleteImageAndPromoteNext(string $annonceId, string $imageId, bool $wasPrincipal): void
    {
        Client::transaction(function () use ($annonceId, $imageId, $wasPrincipal): void {
            Client::delete(
                'annonce_images',
                'id = :id AND annonce_id = :annonce_id',
                [
                    'id'         => $imageId,
                    'annonce_id' => $annonceId,
                ]
            );

            if ($wasPrincipal) {
                $nextId = Client::scalar(
                    'SELECT id FROM annonce_images WHERE annonce_id = :annonce_id ORDER BY ordre ASC, cree_le ASC LIMIT 1',
                    [':annonce_id' => $annonceId]
                );

                if (is_string($nextId) && $nextId !== '') {
                    Client::updateById('annonce_images', $nextId, ['principale' => 1]);
                }
            }
        });
    }

    /**
     * Compte les vidéos actives ou en cours (hors REFUSEE) d'une annonce.
     */
    public function countActiveOrPendingVideos(string $annonceId): int
    {
        return (int) Client::scalar(
            "SELECT COUNT(*) FROM annonce_videos WHERE annonce_id = :annonce_id AND statut <> 'REFUSEE'",
            [':annonce_id' => trim($annonceId)]
        );
    }

    /**
     * Récupère une vidéo appartenant à une annonce donnée.
     *
     * @return array<string, mixed>|null
     */
    public function findVideoByIdAndAnnonce(string $videoId, string $annonceId): ?array
    {
        return Client::one(
            'SELECT *
             FROM annonce_videos
             WHERE id = :id AND annonce_id = :annonce_id
             LIMIT 1',
            [
                ':id'         => trim($videoId),
                ':annonce_id' => trim($annonceId),
            ]
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createVideo(array $data): string
    {
        $id = $data['id'] ?? Uuid::uuid4()->toString();

        Client::insert('annonce_videos', array_merge($data, ['id' => $id]));

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateVideoById(string $videoId, array $data): int
    {
        return Client::updateById('annonce_videos', $videoId, $data);
    }

    /**
     * Supprime une vidéo en base et remet `annonces.a_video = 0` si aucune autre vidéo validée ne subsiste.
     */
    public function deleteVideoAndSyncAnnonce(string $annonceId, string $videoId, bool $wasValidated): void
    {
        Client::transaction(function () use ($annonceId, $videoId, $wasValidated): void {
            Client::delete(
                'annonce_videos',
                'id = :id AND annonce_id = :annonce_id',
                [
                    'id'         => $videoId,
                    'annonce_id' => $annonceId,
                ]
            );

            if ($wasValidated) {
                $remainingValidated = (int) Client::scalar(
                    "SELECT COUNT(*) FROM annonce_videos WHERE annonce_id = :annonce_id AND statut = 'VALIDEE'",
                    [':annonce_id' => $annonceId]
                );

                if ($remainingValidated === 0) {
                    Client::updateById('annonces', $annonceId, ['a_video' => 0]);
                }
            }
        });
    }
}
