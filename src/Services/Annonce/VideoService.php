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
use Vinted\Utils\VideoUtils;

class VideoService
{
    private const STATUTS_AUTORISES = ['BROUILLON', 'EN_ATTENTE', 'PUBLIEE', 'EN_PAUSE', 'REFUSEE'];
    private const DEFAULT_VIDEO_MAX = 1;
    private const DEFAULT_DUREE_MAX_SECONDES = 60;
    private const DEFAULT_POIDS_MAX_MO = 30;
    private const UPLOAD_URL_MINUTES = 10;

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
     * Temps 1 : POST /annonces/{id}/video/autorisation
     * Contrôle la catégorie, le quota et les métadonnées déclarées, puis génère une URL présignée PutObject.
     *
     * @param array<string, mixed> $donnees
     * @return array{id: string, cle: string, upload_url: string, expire_le: string}
     */
    public function autoriser(string $utilisateurId, string $annonceId, array $donnees): array
    {
        $annonce = $this->requireEditableOwnerAnnonce($utilisateurId, $annonceId);

        if (!(bool) ($annonce['video_autorisee'] ?? false)) {
            throw new InvalidArgumentException('Les vidéos ne sont pas autorisées pour cette catégorie.', 422);
        }

        $limites = $this->getVideoLimits();
        if ($limites['par_annonce_max'] <= 0) {
            throw new InvalidArgumentException('L\'envoi de vidéos est actuellement désactivé.', 422);
        }

        $nbVideos = $this->mediaUtils->countActiveOrPendingVideos($annonce['id']);
        if ($nbVideos >= $limites['par_annonce_max']) {
            throw new RuntimeException(
                "Cette annonce a déjà atteint le nombre maximal de vidéos ({$limites['par_annonce_max']}).",
                409
            );
        }

        $mime = is_string($donnees['type'] ?? null) ? strtolower(trim($donnees['type'])) : '';
        if ($mime !== 'video/mp4') {
            throw new InvalidArgumentException('Seul le format vidéo video/mp4 est autorisé.', 422);
        }

        $poids = $this->requirePositiveInt($donnees['poids'] ?? null, 'Le poids de la vidéo');
        if ($poids > $limites['poids_max_octets']) {
            throw new InvalidArgumentException(
                "Le poids de la vidéo dépasse la limite autorisée ({$limites['poids_max_mo']} Mo).",
                422
            );
        }

        $largeur = $this->requirePositiveInt($donnees['largeur'] ?? null, 'La largeur de la vidéo');
        $hauteur = $this->requirePositiveInt($donnees['hauteur'] ?? null, 'La hauteur de la vidéo');
        if ($hauteur <= $largeur) {
            throw new InvalidArgumentException(
                'Format vertical obligatoire : la hauteur doit être supérieure à la largeur.',
                422
            );
        }

        $dureeSecondes = null;
        if (array_key_exists('duree_secondes', $donnees) && $donnees['duree_secondes'] !== null && $donnees['duree_secondes'] !== '') {
            $dureeSecondes = $this->requirePositiveInt($donnees['duree_secondes'], 'La durée de la vidéo');
            if ($dureeSecondes > $limites['duree_max_secondes']) {
                throw new InvalidArgumentException(
                    "La durée maximale autorisée est de {$limites['duree_max_secondes']} secondes.",
                    422
                );
            }
        }

        $upload = $this->storageService->urlUploadTemporaire(
            'annonces/videos',
            'mp4',
            'video/mp4',
            self::UPLOAD_URL_MINUTES,
            StorageService::ESPACE_PUBLIC
        );

        $videoId = $this->mediaUtils->createVideo([
            'annonce_id'     => $annonce['id'],
            'cle_fichier'    => $upload['cle'],
            'duree_secondes' => $dureeSecondes,
            'poids'          => $poids,
            'largeur'        => $largeur,
            'hauteur'        => $hauteur,
            'mime'           => 'video/mp4',
            'statut'         => 'EN_TRAITEMENT',
        ]);

        return [
            'id'         => $videoId,
            'cle'        => $upload['cle'],
            'upload_url' => $upload['url'],
            'expire_le'  => $upload['expire_le'],
        ];
    }

    /**
     * Temps 3 : POST /annonces/{id}/video/{videoId}/apercu
     * Reçoit l'image d'aperçu (poster) capturée côté navigateur, la traite en WebP et l'associe à la vidéo.
     *
     * @param array<string, mixed> $file
     * @return array{id: string, miniature_url: string}
     */
    public function apercu(string $utilisateurId, string $annonceId, string $videoId, array $file): array
    {
        $annonce = $this->requireEditableOwnerAnnonce($utilisateurId, $annonceId);
        $video   = $this->requireVideo($videoId, $annonce['id']);

        if ($video['statut'] !== 'EN_TRAITEMENT') {
            throw new RuntimeException('L\'aperçu ne peut être envoyé que pendant le traitement de la vidéo.', 409);
        }

        $processed = ImageUtils::traiterUpload($file);

        $upload = $this->storageService->uploadContenu(
            $processed['miniature'],
            'annonces/videos/apercus',
            StorageService::ESPACE_PUBLIC,
            ['image/webp']
        );

        try {
            $this->mediaUtils->updateVideoById($video['id'], [
                'cle_miniature' => $upload['cle'],
            ]);
        } catch (Throwable $e) {
            $this->storageService->supprimer($upload['cle'], StorageService::ESPACE_PUBLIC);
            throw $e;
        }

        if (!empty($video['cle_miniature']) && $video['cle_miniature'] !== $upload['cle']) {
            $this->storageService->supprimer((string) $video['cle_miniature'], StorageService::ESPACE_PUBLIC);
        }

        return [
            'id'            => $video['id'],
            'miniature_url' => (string) $upload['url'],
        ];
    }

    /**
     * Temps 4 : POST /annonces/{id}/video/{videoId}/confirmer
     * Télécharge le MP4 depuis R2, vérifie sa signature et ses métadonnées réelles,
     * puis passe la vidéo en EN_ATTENTE (ou supprime de R2 et refuse avec un motif précis).
     *
     * @return array<string, mixed>
     */
    public function confirmer(string $utilisateurId, string $annonceId, string $videoId): array
    {
        $annonce = $this->requireEditableOwnerAnnonce($utilisateurId, $annonceId);
        $video   = $this->requireVideo($videoId, $annonce['id']);

        if ($video['statut'] !== 'EN_TRAITEMENT') {
            throw new RuntimeException('Cette vidéo a déjà été confirmée ou traitée.', 409);
        }

        if (empty($video['cle_miniature'])) {
            throw new InvalidArgumentException(
                'L\'image d\'aperçu doit être envoyée avant de confirmer la vidéo.',
                422
            );
        }

        $limites = $this->getVideoLimits();
        $tmpPath = $this->storageService->telechargerVersTemp(
            (string) $video['cle_fichier'],
            StorageService::ESPACE_PUBLIC
        );

        if ($tmpPath === null) {
            throw new InvalidArgumentException(
                'Le fichier vidéo est introuvable sur le stockage. Veuillez réessayer l\'envoi.',
                422
            );
        }

        try {
            $analyse = VideoUtils::analyserEtValiderMp4(
                $tmpPath,
                $limites['poids_max_octets'],
                $limites['duree_max_secondes']
            );
        } catch (Throwable $e) {
            $this->storageService->supprimer((string) $video['cle_fichier'], StorageService::ESPACE_PUBLIC);
            $this->mediaUtils->updateVideoById($video['id'], [
                'statut'      => 'REFUSEE',
                'motif_refus' => mb_substr($e->getMessage(), 0, 255, 'UTF-8'),
            ]);
            throw new InvalidArgumentException($e->getMessage(), 422, $e);
        } finally {
            @unlink($tmpPath);
        }

        $this->mediaUtils->updateVideoById($video['id'], [
            'duree_secondes' => $analyse['duree_secondes'],
            'poids'          => $analyse['poids'],
            'largeur'        => $analyse['largeur'],
            'hauteur'        => $analyse['hauteur'],
            'mime'           => $analyse['mime'],
            'statut'         => 'EN_ATTENTE',
            'motif_refus'    => null,
        ]);

        return [
            'id'             => $video['id'],
            'url'            => $this->storageService->url((string) $video['cle_fichier']),
            'miniature_url'  => $this->storageService->url((string) $video['cle_miniature']),
            'duree_secondes' => $analyse['duree_secondes'],
            'poids'          => $analyse['poids'],
            'largeur'        => $analyse['largeur'],
            'hauteur'        => $analyse['hauteur'],
            'mime'           => $analyse['mime'],
            'statut'         => 'EN_ATTENTE',
        ];
    }

    /**
     * DELETE /annonces/{id}/video/{videoId} — Supprime la vidéo, son aperçu et met à jour `a_video`.
     */
    public function supprimer(string $utilisateurId, string $annonceId, string $videoId): void
    {
        $annonce = $this->requireEditableOwnerAnnonce($utilisateurId, $annonceId);
        $video   = $this->requireVideo($videoId, $annonce['id']);

        $this->mediaUtils->deleteVideoAndSyncAnnonce(
            $annonce['id'],
            $video['id'],
            $video['statut'] === 'VALIDEE'
        );

        $this->storageService->supprimer((string) $video['cle_fichier'], StorageService::ESPACE_PUBLIC);
        if (!empty($video['cle_miniature'])) {
            $this->storageService->supprimer((string) $video['cle_miniature'], StorageService::ESPACE_PUBLIC);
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

    /**
     * @return array<string, mixed>
     */
    private function requireVideo(string $videoId, string $annonceId): array
    {
        $videoId = trim($videoId);
        if (!StringUtils::isUuid($videoId)) {
            throw new RuntimeException('Vidéo introuvable.', 404);
        }

        $video = $this->mediaUtils->findVideoByIdAndAnnonce($videoId, $annonceId);
        if ($video === null) {
            throw new RuntimeException('Vidéo introuvable.', 404);
        }

        return $video;
    }

    /**
     * @return array{par_annonce_max: int, duree_max_secondes: int, poids_max_mo: int, poids_max_octets: int}
     */
    private function getVideoLimits(): array
    {
        $params = $this->parametreSearchUtils->findValeursByCles([
            'video_par_annonce_max',
            'video_duree_max_secondes',
            'video_poids_max_mo',
        ]);

        $parAnnonce = isset($params['video_par_annonce_max'])
            ? (int) $params['video_par_annonce_max']
            : self::DEFAULT_VIDEO_MAX;
        $duree = isset($params['video_duree_max_secondes'])
            ? max(1, (int) $params['video_duree_max_secondes'])
            : self::DEFAULT_DUREE_MAX_SECONDES;
        $poidsMo = isset($params['video_poids_max_mo'])
            ? max(1, (int) $params['video_poids_max_mo'])
            : self::DEFAULT_POIDS_MAX_MO;

        return [
            'par_annonce_max'    => max(0, $parAnnonce),
            'duree_max_secondes' => $duree,
            'poids_max_mo'       => $poidsMo,
            'poids_max_octets'   => $poidsMo * 1_048_576,
        ];
    }

    private function requirePositiveInt(mixed $raw, string $label): int
    {
        if (is_bool($raw) || filter_var($raw, FILTER_VALIDATE_INT) === false || (int) $raw <= 0) {
            throw new InvalidArgumentException("{$label} doit être un entier strictement positif.", 422);
        }

        return (int) $raw;
    }
}
