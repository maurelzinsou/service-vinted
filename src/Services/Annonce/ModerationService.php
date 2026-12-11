<?php

namespace Vinted\Services\Annonce;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Vinted\Core\Request;
use Vinted\Services\StorageService;
use Vinted\Utils\Enum;
use Vinted\Utils\Models\Audit;
use Vinted\Utils\Models\Notification;
use Vinted\Utils\Module\Annonce\ActionUtils;
use Vinted\Utils\Module\Annonce\MediaUtils;
use Vinted\Utils\Module\Annonce\SearchUtils;
use Vinted\Utils\Module\Parametre\SearchUtils as ParametreSearchUtils;
use Vinted\Utils\StringUtils;

class ModerationService
{
    private const DEFAULT_ANNONCE_DUREE_JOURS = 60;
    private const STATUTS_ANNONCE_REFUSABLES = ['EN_ATTENTE', 'PUBLIEE', 'EN_PAUSE'];
    private const STATUTS_ANNONCE_RETIRABLES = ['PUBLIEE', 'EN_PAUSE'];
    private const STATUTS_VIDEO_REFUSABLES   = ['EN_ATTENTE', 'VALIDEE'];

    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;
    private MediaUtils $mediaUtils;
    private ParametreSearchUtils $parametreSearchUtils;
    private StorageService $storageService;

    /** @var callable */
    private $auditRecorder;

    /** @var callable */
    private $notifyUser;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?ActionUtils $actionUtils = null,
        ?MediaUtils $mediaUtils = null,
        ?ParametreSearchUtils $parametreSearchUtils = null,
        ?StorageService $storageService = null,
        ?callable $auditRecorder = null,
        ?callable $notifyUser = null
    ) {
        $this->searchUtils          = $searchUtils ?? new SearchUtils();
        $this->actionUtils          = $actionUtils ?? new ActionUtils();
        $this->mediaUtils           = $mediaUtils ?? new MediaUtils();
        $this->parametreSearchUtils = $parametreSearchUtils ?? new ParametreSearchUtils();
        $this->storageService       = $storageService ?? new StorageService();
        $this->auditRecorder        = $auditRecorder ?? [Audit::class, 'record'];
        $this->notifyUser           = $notifyUser ?? [Notification::class, 'ajouter'];
    }

    /**
     * GET /admin/moderation/compteurs
     *
     * @return array<string, mixed>
     */
    public function compteurs(): array
    {
        return $this->searchUtils->getModerationCounters();
    }

    /**
     * GET /admin/moderation/motifs
     *
     * @return array<string, array<int, array{code: string, libelle: string}>>
     */
    public function motifs(): array
    {
        return Enum::MODERATION['motifs'];
    }

    /**
     * GET /admin/moderation/annonces
     *
     * @param array<string, mixed> $filtres
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, par_page: int}
     */
    public function listerAnnonces(array $filtres = []): array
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
            $catId = trim($filtres['categorie_id']);
            if (!StringUtils::isUuid($catId)) {
                throw new InvalidArgumentException('Identifiant de catégorie invalide.', 422);
            }
            $cleanFiltres['categorie_id'] = $catId;
        }

        $vendeurId = $filtres['vendeur_id'] ?? $filtres['vendeur'] ?? null;
        if (is_string($vendeurId) && trim($vendeurId) !== '') {
            if (!StringUtils::isUuid(trim($vendeurId))) {
                throw new InvalidArgumentException('Identifiant vendeur invalide.', 422);
            }
            $cleanFiltres['vendeur_id'] = trim($vendeurId);
        }

        $mot = $filtres['mot'] ?? $filtres['recherche'] ?? $filtres['q'] ?? null;
        if (is_string($mot) && trim($mot) !== '') {
            $cleanFiltres['mot'] = trim($mot);
        }

        $page    = isset($filtres['page']) ? max(1, (int) $filtres['page']) : 1;
        $parPage = isset($filtres['par_page']) ? max(1, min(50, (int) $filtres['par_page'])) : 20;

        $res = $this->searchUtils->listAnnoncesForModeration($cleanFiltres, $page, $parPage);

        $items = array_map(function (array $row): array {
            $miniCle = $row['miniature_cle'] ?? null;

            return [
                'id'               => $row['id'],
                'titre'            => $row['titre'],
                'prix_vendeur'     => (int) $row['prix_vendeur'],
                'prix_affiche'     => (int) $row['prix_affiche'],
                'statut'           => $row['statut'],
                'miniature_url'    => is_string($miniCle) && $miniCle !== ''
                    ? $this->storageService->url($miniCle)
                    : null,
                'categorie'        => [
                    'id'   => $row['categorie_id'],
                    'nom'  => $row['categorie_nom'],
                    'slug' => $row['categorie_slug'],
                ],
                'vendeur'          => [
                    'id'     => $row['vendeur_id'],
                    'nom'    => $row['vendeur_nom'],
                    'prenom' => $row['vendeur_prenom'],
                ],
                'date_soumission'  => $row['modifie_le'] ?? $row['cree_le'],
            ];
        }, $res['items']);

        return [
            'items'    => $items,
            'total'    => $res['total'],
            'page'     => $res['page'],
            'par_page' => $res['par_page'],
        ];
    }

    /**
     * GET /admin/moderation/annonces/{id}
     *
     * @return array<string, mixed>
     */
    public function detailAnnonce(string $annonceId): array
    {
        $annonce = $this->requireAnnonce($annonceId);

        $images = array_map(function (array $img): array {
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

        $videoRow = $this->searchUtils->findVideoByAnnonceId($annonce['id']);
        $video = $videoRow === null ? null : [
            'id'             => $videoRow['id'],
            'url'            => $this->storageService->url((string) $videoRow['cle_fichier']),
            'miniature_url'  => !empty($videoRow['cle_miniature'])
                ? $this->storageService->url((string) $videoRow['cle_miniature'])
                : null,
            'duree_secondes' => isset($videoRow['duree_secondes']) ? (int) $videoRow['duree_secondes'] : null,
            'statut'         => $videoRow['statut'],
            'motif_refus'    => $videoRow['motif_refus'] ?? null,
        ];

        $attributs = array_map(function (array $attr): array {
            $isSensible = (bool) ($attr['sensible'] ?? false);
            $rawVal     = (string) $attr['valeur'];

            if ($isSensible) {
                $plain  = StringUtils::decrypt($rawVal);
                $valeur = $plain !== null ? StringUtils::maskSensitive($plain, 4) : '****';
            } else {
                $valeur = $rawVal;
            }

            return [
                'attribut_id' => $attr['attribut_id'],
                'code'        => $attr['code'],
                'libelle'     => $attr['libelle'],
                'type'        => $attr['type'],
                'unite'       => $attr['unite'] ?? null,
                'public'      => (bool) $attr['public'],
                'sensible'    => $isSensible,
                'valeur'      => $valeur,
            ];
        }, $this->searchUtils->findValeursAttributsByAnnonceId($annonce['id']));

        return [
            'id'                   => $annonce['id'],
            'titre'                => $annonce['titre'],
            'description'          => $annonce['description'],
            'etat'                 => $annonce['etat'],
            'prix_vendeur'         => (int) $annonce['prix_vendeur'],
            'commission_taux'      => (string) $annonce['commission_taux'],
            'commission_montant'   => (int) $annonce['commission_montant'],
            'prix_affiche'         => (int) $annonce['prix_affiche'],
            'livraison_disponible' => (bool) $annonce['livraison_disponible'],
            'frais_livraison'      => $annonce['frais_livraison'] !== null ? (int) $annonce['frais_livraison'] : null,
            'retrait_disponible'   => (bool) $annonce['retrait_disponible'],
            'ville'                => $annonce['ville'],
            'quartier'             => $annonce['quartier'] ?? null,
            'lieu_retrait'         => $annonce['lieu_retrait'] ?? null,
            'statut'               => $annonce['statut'],
            'motif_refus'          => $annonce['motif_refus'] ?? null,
            'modifie_le'           => $annonce['modifie_le'],
            'cree_le'              => $annonce['cree_le'],
            'publiee_le'           => $annonce['publiee_le'] ?? null,
            'expire_le'            => $annonce['expire_le'] ?? null,
            'categorie'            => [
                'id'                   => $annonce['categorie_id'],
                'nom'                  => $annonce['categorie_nom'],
                'slug'                 => $annonce['categorie_slug'],
                'moderation_prealable' => (bool) $annonce['moderation_prealable'],
            ],
            'vendeur'              => [
                'id'               => $annonce['utilisateur_id'],
                'nom'              => $annonce['vendeur_nom'],
                'prenom'           => $annonce['vendeur_prenom'],
                'email'            => $annonce['vendeur_email'],
                'telephone'        => $annonce['vendeur_telephone'],
                'photo'            => $annonce['vendeur_photo'] ?? null,
                'anciennete'       => $annonce['vendeur_cree_le'],
                'annonces_actives' => (int) ($annonce['vendeur_annonces_actives'] ?? 0),
                'refus_passes'     => (int) ($annonce['vendeur_refus_passes'] ?? 0),
            ],
            'images'               => $images,
            'video'                => $video,
            'attributs'            => $attributs,
            'historique'           => $this->formatAuditHistory(
                $this->searchUtils->findModerationHistory('annonce', $annonce['id'])
            ),
        ];
    }

    /**
     * POST /admin/moderation/annonces/{id}/valider
     *
     * @return array<string, mixed>
     */
    public function validerAnnonce(
        string $annonceId,
        string $moderateurId,
        string $modifieLe,
        ?Request $request = null
    ): array {
        $annonce = $this->requireAnnonce($annonceId);

        if ($annonce['statut'] !== 'EN_ATTENTE') {
            throw new RuntimeException(
                'Seule une annonce en attente de modération peut être validée (statut actuel : ' . $annonce['statut'] . ').',
                409
            );
        }

        $modifieLe = trim($modifieLe);
        if ($modifieLe === '' || $modifieLe !== (string) $annonce['modifie_le']) {
            throw new RuntimeException(
                'L\'annonce a été modifiée depuis son ouverture. Veuillez recharger le dossier avant de valider.',
                409
            );
        }

        $now        = new DateTimeImmutable('now', new DateTimeZone(TIMEZONE_TEXTE));
        $dureeJours = $this->getAnnonceDureeJours();
        $expireDt   = $now->modify("+{$dureeJours} days");
        $plafonneePeremption = false;

        $peremption = $this->findDatePeremption($annonce['id']);
        if ($peremption !== null && $peremption < $expireDt) {
            $expireDt = $peremption;
            $plafonneePeremption = true;
        }

        $nowStr    = $now->format('Y-m-d H:i:s');
        $expireStr = $expireDt->format('Y-m-d H:i:s');

        $this->actionUtils->transaction(function () use (
            $annonce,
            $moderateurId,
            $nowStr,
            $expireStr,
            $request
        ): void {
            $this->actionUtils->updateAnnonceById($annonce['id'], [
                'statut'      => 'PUBLIEE',
                'motif_refus' => null,
                'modere_par'  => $moderateurId,
                'modere_le'   => $nowStr,
                'publiee_le'  => $annonce['publiee_le'] ?? $nowStr,
                'expire_le'   => $expireStr,
            ]);

            $this->recordModerationAudit(
                'Validation de l\'annonce ' . $annonce['titre'],
                'annonce',
                $annonce['id'],
                $annonce['id'],
                'VALIDEE',
                (string) $annonce['statut'],
                'PUBLIEE',
                null,
                null,
                $moderateurId,
                $request
            );
        });

        $messageNotif = "Votre annonce « {$annonce['titre']} » a été validée et est désormais publiée sur BeninVinted.";
        if ($plafonneePeremption) {
            $messageNotif .= ' Sa date d\'expiration a été alignée sur la date limite de consommation renseignée ('
                . $expireDt->format('d/m/Y') . ').';
        }

        ($this->notifyUser)(
            (string) $annonce['utilisateur_id'],
            'Annonce validée et publiée',
            $messageNotif,
            'SUCCES'
        );

        return $this->detailAnnonce($annonce['id']);
    }

    /**
     * POST /admin/moderation/annonces/{id}/refuser
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function refuserAnnonce(
        string $annonceId,
        string $moderateurId,
        array $donnees,
        ?Request $request = null
    ): array {
        return $this->applyAnnonceRefusal(
            $annonceId,
            $moderateurId,
            $donnees,
            self::STATUTS_ANNONCE_REFUSABLES,
            'Refus de l\'annonce',
            'Annonce refusée',
            $request
        );
    }

    /**
     * POST /admin/moderation/annonces/{id}/retirer — Retire une annonce publiée ou en pause.
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function retirerAnnonce(
        string $annonceId,
        string $moderateurId,
        array $donnees,
        ?Request $request = null
    ): array {
        return $this->applyAnnonceRefusal(
            $annonceId,
            $moderateurId,
            $donnees,
            self::STATUTS_ANNONCE_RETIRABLES,
            'Retrait de l\'annonce publiée',
            'Annonce retirée par la modération',
            $request
        );
    }

    /**
     * GET /admin/moderation/videos
     *
     * @param array<string, mixed> $filtres
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, par_page: int}
     */
    public function listerVideos(array $filtres = []): array
    {
        $page    = isset($filtres['page']) ? max(1, (int) $filtres['page']) : 1;
        $parPage = isset($filtres['par_page']) ? max(1, min(50, (int) $filtres['par_page'])) : 20;

        $res = $this->searchUtils->listVideosForModeration($page, $parPage);

        $items = array_map(function (array $row): array {
            return [
                'id'             => $row['id'],
                'url'            => $this->storageService->url((string) $row['cle_fichier']),
                'miniature_url'  => !empty($row['cle_miniature'])
                    ? $this->storageService->url((string) $row['cle_miniature'])
                    : null,
                'duree_secondes' => isset($row['duree_secondes']) ? (int) $row['duree_secondes'] : null,
                'poids'          => isset($row['poids']) ? (int) $row['poids'] : null,
                'largeur'        => isset($row['largeur']) ? (int) $row['largeur'] : null,
                'hauteur'        => isset($row['hauteur']) ? (int) $row['hauteur'] : null,
                'statut'         => $row['statut'],
                'cree_le'        => $row['cree_le'],
                'annonce'        => [
                    'id'        => $row['annonce_id'],
                    'titre'     => $row['annonce_titre'],
                    'statut'    => $row['annonce_statut'],
                    'categorie' => $row['categorie_nom'],
                ],
                'vendeur'        => [
                    'id'     => $row['vendeur_id'],
                    'nom'    => $row['vendeur_nom'],
                    'prenom' => $row['vendeur_prenom'],
                ],
            ];
        }, $res['items']);

        return [
            'items'    => $items,
            'total'    => $res['total'],
            'page'     => $res['page'],
            'par_page' => $res['par_page'],
        ];
    }

    /**
     * GET /admin/moderation/videos/{id}
     *
     * @return array<string, mixed>
     */
    public function detailVideo(string $videoId): array
    {
        $video = $this->requireVideo($videoId);

        return [
            'id'             => $video['id'],
            'url'            => $this->storageService->url((string) $video['cle_fichier']),
            'miniature_url'  => !empty($video['cle_miniature'])
                ? $this->storageService->url((string) $video['cle_miniature'])
                : null,
            'duree_secondes' => isset($video['duree_secondes']) ? (int) $video['duree_secondes'] : null,
            'poids'          => isset($video['poids']) ? (int) $video['poids'] : null,
            'largeur'        => isset($video['largeur']) ? (int) $video['largeur'] : null,
            'hauteur'        => isset($video['hauteur']) ? (int) $video['hauteur'] : null,
            'mime'           => $video['mime'],
            'statut'         => $video['statut'],
            'motif_refus'    => $video['motif_refus'] ?? null,
            'cree_le'        => $video['cree_le'],
            'annonce'        => [
                'id'           => $video['annonce_id'],
                'titre'        => $video['annonce_titre'],
                'statut'       => $video['annonce_statut'],
                'prix_affiche' => (int) $video['annonce_prix_affiche'],
                'categorie'    => $video['categorie_nom'],
            ],
            'vendeur'        => [
                'id'     => $video['vendeur_id'],
                'nom'    => $video['vendeur_nom'],
                'prenom' => $video['vendeur_prenom'],
                'email'  => $video['vendeur_email'],
            ],
            'historique'     => $this->formatAuditHistory(
                $this->searchUtils->findModerationHistory('video', $video['id'])
            ),
        ];
    }

    /**
     * POST /admin/moderation/videos/{id}/valider
     *
     * @return array<string, mixed>
     */
    public function validerVideo(string $videoId, string $moderateurId, ?Request $request = null): array
    {
        $video = $this->requireVideo($videoId);

        if ($video['statut'] !== 'EN_ATTENTE') {
            throw new RuntimeException(
                'Seule une vidéo en attente peut être validée (statut actuel : ' . $video['statut'] . ').',
                409
            );
        }

        $nowStr = date('Y-m-d H:i:s');

        $this->actionUtils->transaction(function () use ($video, $moderateurId, $nowStr, $request): void {
            $this->mediaUtils->updateVideoById($video['id'], [
                'statut'      => 'VALIDEE',
                'motif_refus' => null,
                'modere_par'  => $moderateurId,
                'modere_le'   => $nowStr,
            ]);

            $this->actionUtils->updateAnnonceById((string) $video['annonce_id'], ['a_video' => 1]);

            $this->recordModerationAudit(
                'Validation de la vidéo de l\'annonce ' . $video['annonce_titre'],
                'video',
                $video['id'],
                (string) $video['annonce_id'],
                'VALIDEE',
                (string) $video['statut'],
                'VALIDEE',
                null,
                null,
                $moderateurId,
                $request
            );
        });

        ($this->notifyUser)(
            (string) $video['vendeur_id'],
            'Vidéo validée',
            "La vidéo de votre annonce « {$video['annonce_titre']} » a été validée.",
            'SUCCES'
        );

        return $this->detailVideo($video['id']);
    }

    /**
     * POST /admin/moderation/videos/{id}/refuser
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function refuserVideo(
        string $videoId,
        string $moderateurId,
        array $donnees,
        ?Request $request = null
    ): array {
        $video = $this->requireVideo($videoId);

        if (!in_array($video['statut'], self::STATUTS_VIDEO_REFUSABLES, true)) {
            throw new RuntimeException(
                'Cette vidéo ne peut pas être refusée dans son statut actuel (' . $video['statut'] . ').',
                409
            );
        }

        [$motifCode, $motifTexte] = $this->validateMotif('video', $donnees);
        $nowStr = date('Y-m-d H:i:s');

        $this->actionUtils->transaction(function () use (
            $video,
            $moderateurId,
            $motifCode,
            $motifTexte,
            $nowStr,
            $request
        ): void {
            $this->mediaUtils->updateVideoById($video['id'], [
                'statut'      => 'REFUSEE',
                'motif_refus' => mb_substr($motifTexte, 0, 255, 'UTF-8'),
                'modere_par'  => $moderateurId,
                'modere_le'   => $nowStr,
            ]);

            $this->actionUtils->syncAnnonceAVideo((string) $video['annonce_id']);

            $this->recordModerationAudit(
                'Refus de la vidéo de l\'annonce ' . $video['annonce_titre'],
                'video',
                $video['id'],
                (string) $video['annonce_id'],
                'REFUSEE',
                (string) $video['statut'],
                'REFUSEE',
                $motifCode,
                $motifTexte,
                $moderateurId,
                $request
            );
        });

        ($this->notifyUser)(
            (string) $video['vendeur_id'],
            'Vidéo refusée',
            "La vidéo de votre annonce « {$video['annonce_titre']} » a été refusée. Motif : {$motifTexte}. Vous pouvez en envoyer une nouvelle.",
            'ALERTE'
        );

        return $this->detailVideo($video['id']);
    }

    /**
     * @param string[]             $allowedStatuts
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    private function applyAnnonceRefusal(
        string $annonceId,
        string $moderateurId,
        array $donnees,
        array $allowedStatuts,
        string $auditPrefix,
        string $notifTitre,
        ?Request $request
    ): array {
        $annonce = $this->requireAnnonce($annonceId);

        if (!in_array($annonce['statut'], $allowedStatuts, true)) {
            throw new RuntimeException(
                'Action impossible pour une annonce au statut ' . $annonce['statut'] . '.',
                409
            );
        }

        [$motifCode, $motifTexte] = $this->validateMotif('annonce', $donnees);
        $nowStr = date('Y-m-d H:i:s');

        $this->actionUtils->transaction(function () use (
            $annonce,
            $moderateurId,
            $motifCode,
            $motifTexte,
            $nowStr,
            $auditPrefix,
            $request
        ): void {
            $this->actionUtils->updateAnnonceById($annonce['id'], [
                'statut'      => 'REFUSEE',
                'motif_refus' => mb_substr($motifTexte, 0, 255, 'UTF-8'),
                'modere_par'  => $moderateurId,
                'modere_le'   => $nowStr,
            ]);

            $this->actionUtils->releaseImei($annonce['id']);

            $this->recordModerationAudit(
                "{$auditPrefix} {$annonce['titre']}",
                'annonce',
                $annonce['id'],
                $annonce['id'],
                'REFUSEE',
                (string) $annonce['statut'],
                'REFUSEE',
                $motifCode,
                $motifTexte,
                $moderateurId,
                $request
            );
        });

        ($this->notifyUser)(
            (string) $annonce['utilisateur_id'],
            $notifTitre,
            "Votre annonce « {$annonce['titre']} » a été refusée. Motif : {$motifTexte}. Vous pouvez la modifier et la soumettre à nouveau.",
            'ALERTE'
        );

        return $this->detailAnnonce($annonce['id']);
    }

    /**
     * @param array<string, mixed> $donnees
     * @return array{0: string, 1: string} [motif_code, motif_texte]
     */
    private function validateMotif(string $cible, array $donnees): array
    {
        $code = is_string($donnees['motif_code'] ?? null) ? trim($donnees['motif_code']) : '';
        if ($code === '') {
            throw new InvalidArgumentException('Le code du motif de refus est obligatoire.', 422);
        }

        $motifs = Enum::MODERATION['motifs'][$cible] ?? [];
        $libelle = null;
        foreach ($motifs as $item) {
            if ($item['code'] === $code) {
                $libelle = $item['libelle'];
                break;
            }
        }

        if ($libelle === null) {
            throw new InvalidArgumentException('Code de motif de refus invalide.', 422);
        }

        $commentaire = is_string($donnees['commentaire'] ?? null) ? trim($donnees['commentaire']) : '';
        if ($code === 'autre' && $commentaire === '') {
            throw new InvalidArgumentException('Un commentaire est obligatoire lorsque le motif est « autre ».', 422);
        }

        if ($commentaire !== '' && mb_strlen($commentaire, 'UTF-8') > 255) {
            throw new InvalidArgumentException('Le commentaire ne doit pas dépasser 255 caractères.', 422);
        }

        $texte = $commentaire !== '' ? ($code === 'autre' ? $commentaire : "{$libelle} — {$commentaire}") : $libelle;

        return [$code, $texte];
    }

    private function recordModerationAudit(
        string $action,
        string $cible,
        string $cibleId,
        string $annonceId,
        string $decision,
        string $ancienStatut,
        string $nouveauStatut,
        ?string $motifCode,
        ?string $motifTexte,
        string $moderateurId,
        ?Request $request
    ): void {
        ($this->auditRecorder)([
            'action'         => $action,
            'type'           => $decision === 'VALIDEE' ? 'UPDATE' : 'ALERTE',
            'utilisateur_id' => $moderateurId,
            'detail'         => [
                'cible'          => $cible,
                'cible_id'       => $cibleId,
                'annonce_id'     => $annonceId,
                'decision'       => $decision,
                'ancien_statut'  => $ancienStatut,
                'nouveau_statut' => $nouveauStatut,
                'motif_code'     => $motifCode,
                'motif'          => $motifTexte,
            ],
        ], $request);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function formatAuditHistory(array $rows): array
    {
        return array_map(function (array $row): array {
            $detail = is_string($row['detail'] ?? null)
                ? (json_decode($row['detail'], true) ?: [])
                : (is_array($row['detail'] ?? null) ? $row['detail'] : []);

            return [
                'id'             => $row['id'],
                'decision'       => $detail['decision'] ?? null,
                'ancien_statut'  => $detail['ancien_statut'] ?? null,
                'nouveau_statut' => $detail['nouveau_statut'] ?? null,
                'motif_code'     => $detail['motif_code'] ?? null,
                'motif'          => $detail['motif'] ?? null,
                'date'           => $row['date_ajout'],
                'moderateur'     => !empty($row['utilisateur_id']) ? [
                    'id'     => $row['utilisateur_id'],
                    'nom'    => $row['moderateur_nom'] ?? null,
                    'prenom' => $row['moderateur_prenom'] ?? null,
                    'email'  => $row['moderateur_email'] ?? null,
                ] : null,
            ];
        }, $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireAnnonce(string $annonceId): array
    {
        $annonceId = trim($annonceId);
        if (!StringUtils::isUuid($annonceId)) {
            throw new RuntimeException('Annonce introuvable.', 404);
        }

        $annonce = $this->searchUtils->findAnnonceForModeration($annonceId);
        if ($annonce === null) {
            throw new RuntimeException('Annonce introuvable.', 404);
        }

        return $annonce;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireVideo(string $videoId): array
    {
        $videoId = trim($videoId);
        if (!StringUtils::isUuid($videoId)) {
            throw new RuntimeException('Vidéo introuvable.', 404);
        }

        $video = $this->searchUtils->findVideoForModeration($videoId);
        if ($video === null) {
            throw new RuntimeException('Vidéo introuvable.', 404);
        }

        return $video;
    }

    private function findDatePeremption(string $annonceId): ?DateTimeImmutable
    {
        $valeurs = $this->searchUtils->findValeursAttributsByAnnonceId($annonceId);
        foreach ($valeurs as $val) {
            if (($val['code'] ?? '') === 'date_peremption' && !empty($val['valeur_date'])) {
                $dt = DateTimeImmutable::createFromFormat(
                    '!Y-m-d',
                    (string) $val['valeur_date'],
                    new DateTimeZone(TIMEZONE_TEXTE)
                );
                if ($dt !== false) {
                    return $dt->setTime(23, 59, 59);
                }
            }
        }

        return null;
    }

    private function getAnnonceDureeJours(): int
    {
        $params = $this->parametreSearchUtils->findValeursByCles(['annonce_duree_jours']);
        $val = isset($params['annonce_duree_jours'])
            ? (int) $params['annonce_duree_jours']
            : self::DEFAULT_ANNONCE_DUREE_JOURS;

        return max(1, $val);
    }
}
