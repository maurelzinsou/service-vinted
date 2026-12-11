<?php

namespace Vinted\Services\Annonce;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Vinted\Services\PrixService;
use Vinted\Utils\Module\Annonce\ActionUtils;
use Vinted\Utils\Module\Annonce\SearchUtils;
use Vinted\Utils\Module\Parametre\SearchUtils as ParametreSearchUtils;
use Vinted\Utils\StringUtils;

class EtatService
{
    private const STATUTS_NON_SUPPRIMABLES = ['RESERVEE', 'VENDUE'];
    private const DEFAULT_ANNONCE_DUREE_JOURS = 60;

    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;
    private PrixService $prixService;
    private ParametreSearchUtils $parametreSearchUtils;
    private LectureService $lectureService;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?ActionUtils $actionUtils = null,
        ?PrixService $prixService = null,
        ?ParametreSearchUtils $parametreSearchUtils = null,
        ?LectureService $lectureService = null
    ) {
        $this->searchUtils          = $searchUtils ?? new SearchUtils();
        $this->actionUtils          = $actionUtils ?? new ActionUtils();
        $this->prixService          = $prixService ?? new PrixService();
        $this->parametreSearchUtils = $parametreSearchUtils ?? new ParametreSearchUtils();
        $this->lectureService       = $lectureService ?? new LectureService($this->searchUtils);
    }

    /**
     * POST /annonces/{id}/pause — PUBLIEE -> EN_PAUSE (le compteur d'expiration continue).
     *
     * @return array<string, mixed>
     */
    public function pause(string $utilisateurId, string $annonceId): array
    {
        $annonce = $this->requireOwnerAnnonce($utilisateurId, $annonceId);

        if ($annonce['statut'] !== 'PUBLIEE') {
            throw new RuntimeException(
                'Seule une annonce publiée peut être mise en pause (statut actuel : ' . $annonce['statut'] . ').',
                409
            );
        }

        $this->actionUtils->updateAnnonceById($annonce['id'], [
            'statut' => 'EN_PAUSE',
        ]);

        return $this->lectureService->monAnnonceDetail($utilisateurId, $annonce['id']);
    }

    /**
     * POST /annonces/{id}/reprendre — EN_PAUSE -> PUBLIEE (ou EXPIREE si expire_le dépassé).
     *
     * @return array<string, mixed>
     */
    public function reprendre(string $utilisateurId, string $annonceId): array
    {
        $annonce = $this->requireOwnerAnnonce($utilisateurId, $annonceId);

        if ($annonce['statut'] !== 'EN_PAUSE') {
            throw new RuntimeException(
                'Seule une annonce en pause peut être reprise (statut actuel : ' . $annonce['statut'] . ').',
                409
            );
        }

        $now = new DateTimeImmutable('now', new DateTimeZone(TIMEZONE_TEXTE));
        if (!empty($annonce['expire_le'])) {
            $expireDt = new DateTimeImmutable((string) $annonce['expire_le'], new DateTimeZone(TIMEZONE_TEXTE));
            if ($expireDt <= $now) {
                $this->actionUtils->transaction(function () use ($annonce): void {
                    $this->actionUtils->updateAnnonceById($annonce['id'], ['statut' => 'EXPIREE']);
                    $this->actionUtils->releaseImei($annonce['id']);
                });

                throw new RuntimeException(
                    'Cette annonce a expiré pendant la pause. Veuillez la renouveler pour la remettre en ligne.',
                    409
                );
            }
        }

        $imeiEmpreinte = $this->replayPublicationChecks($annonce);

        $this->actionUtils->transaction(function () use ($annonce, $imeiEmpreinte): void {
            $this->actionUtils->updateAnnonceById($annonce['id'], ['statut' => 'PUBLIEE']);
            if ($imeiEmpreinte !== null) {
                $this->actionUtils->activateImei($annonce['id']);
            }
        });

        return $this->lectureService->monAnnonceDetail($utilisateurId, $annonce['id']);
    }

    /**
     * POST /annonces/{id}/renouveler — EXPIREE -> PUBLIEE (ou EN_ATTENTE si modifiée et modération requise).
     *
     * @return array<string, mixed>
     */
    public function renouveler(string $utilisateurId, string $annonceId): array
    {
        $annonce = $this->requireOwnerAnnonce($utilisateurId, $annonceId);

        if ($annonce['statut'] !== 'EXPIREE') {
            throw new RuntimeException(
                'Seule une annonce expirée peut être renouvelée (statut actuel : ' . $annonce['statut'] . ').',
                409
            );
        }

        $imeiEmpreinte = $this->replayPublicationChecks($annonce);

        $moderationPrealable = (bool) ($annonce['moderation_prealable'] ?? false);
        $modereLe            = $annonce['modere_le'] ?? null;
        $modifieLe           = $annonce['modifie_le'] ?? null;
        $contenuModifie      = ($modereLe === null) || ($modifieLe !== null && (string) $modifieLe > (string) $modereLe);

        $now     = new DateTimeImmutable('now', new DateTimeZone(TIMEZONE_TEXTE));
        $updates = ['motif_refus' => null];

        if ($moderationPrealable && $contenuModifie) {
            $updates['statut'] = 'EN_ATTENTE';
        } else {
            $dureeJours = $this->getAnnonceDureeJours();
            $expireDt   = $now->modify("+{$dureeJours} days");
            $peremption = $this->findDatePeremption($annonce['id']);
            if ($peremption !== null && $peremption < $expireDt) {
                $expireDt = $peremption;
            }

            $updates['statut']     = 'PUBLIEE';
            $updates['publiee_le'] = $now->format('Y-m-d H:i:s');
            $updates['expire_le']  = $expireDt->format('Y-m-d H:i:s');
        }

        $this->actionUtils->transaction(function () use ($annonce, $updates, $imeiEmpreinte): void {
            $this->actionUtils->updateAnnonceById($annonce['id'], $updates);
            if ($imeiEmpreinte !== null) {
                $this->actionUtils->activateImei($annonce['id']);
            }
        });

        return $this->lectureService->monAnnonceDetail($utilisateurId, $annonce['id']);
    }

    /**
     * DELETE /annonces/{id} — Suppression logique (refusée pour RESERVEE et VENDUE), libère l'IMEI.
     */
    public function supprimer(string $utilisateurId, string $annonceId): void
    {
        $annonce = $this->requireOwnerAnnonce($utilisateurId, $annonceId);

        if (in_array($annonce['statut'], self::STATUTS_NON_SUPPRIMABLES, true)) {
            throw new RuntimeException(
                'Impossible de supprimer une annonce réservée ou déjà vendue.',
                409
            );
        }

        $this->actionUtils->transaction(function () use ($annonce): void {
            $this->actionUtils->softDeleteAnnonce($annonce['id']);
            $this->actionUtils->releaseImei($annonce['id']);
        });
    }

    /**
     * GET /mes-annonces/compteurs — Nombre d'annonces par statut pour le tableau de bord vendeur.
     *
     * @return array<string, int>
     */
    public function compteurs(string $utilisateurId): array
    {
        return $this->searchUtils->countByStatutForOwner($utilisateurId);
    }

    /**
     * Rejoue les contrôles de publication (catégorie active, prix, photos min, attributs, péremption, IMEI).
     *
     * @param array<string, mixed> $annonce
     */
    private function replayPublicationChecks(array $annonce): ?string
    {
        if (
            ($annonce['categorie_supprime_le'] ?? null) !== null
            || !(bool) ($annonce['categorie_actif'] ?? true)
        ) {
            throw new InvalidArgumentException('La catégorie de cette annonce n\'est plus active.', 422);
        }

        $this->prixService->validerPrixVendeur((int) $annonce['prix_vendeur']);

        $nbPhotos  = $this->searchUtils->countImagesByAnnonceId($annonce['id']);
        $photosMin = max(1, (int) ($annonce['photos_min'] ?? 1));
        if ($nbPhotos < $photosMin) {
            throw new InvalidArgumentException(
                "Cette catégorie exige au moins {$photosMin} photo(s) pour être publiée.",
                422
            );
        }

        $attributsDef   = $this->searchUtils->findAttributsByCategorieId((string) $annonce['categorie_id']);
        $valeursActuels = $this->searchUtils->findValeursAttributsByAnnonceId($annonce['id']);

        $valeursByAttrId = [];
        $imeiEmpreinte   = null;

        foreach ($valeursActuels as $valRow) {
            $raw   = (string) $valRow['valeur'];
            $plain = (bool) ($valRow['sensible'] ?? false)
                ? (StringUtils::decrypt($raw) ?? $raw)
                : $raw;
            $valeursByAttrId[(string) $valRow['attribut_id']] = [
                'plain'       => $plain,
                'valeur_date' => $valRow['valeur_date'] ?? null,
            ];

            if (($valRow['code'] ?? '') === 'imei') {
                $imeiEmpreinte = hash('sha256', trim($plain));
            }
        }

        $today = new DateTimeImmutable('today', new DateTimeZone(TIMEZONE_TEXTE));

        foreach ($attributsDef as $attr) {
            $attrId = (string) $attr['id'];
            $entry  = $valeursByAttrId[$attrId] ?? null;
            $plain  = $entry['plain'] ?? null;

            if ((bool) $attr['obligatoire'] && ($plain === null || trim((string) $plain) === '')) {
                throw new InvalidArgumentException(
                    "L'attribut obligatoire « {$attr['libelle']} » doit être renseigné.",
                    422
                );
            }

            if (($attr['type'] ?? '') === 'DATE' && $plain !== null && trim($plain) !== '') {
                $regles = is_string($attr['regles'] ?? null)
                    ? (json_decode($attr['regles'], true) ?: [])
                    : (is_array($attr['regles'] ?? null) ? $attr['regles'] : []);

                $dt = DateTimeImmutable::createFromFormat('!Y-m-d', trim($plain), new DateTimeZone(TIMEZONE_TEXTE));
                if ($dt === false) {
                    throw new InvalidArgumentException("La date « {$attr['libelle']} » est invalide.", 422);
                }

                $minDays = isset($regles['validite_min_jours']) ? (int) $regles['validite_min_jours'] : 0;
                $minDate = $minDays > 0 ? $today->modify("+{$minDays} days") : $today;
                if ($dt < $minDate) {
                    throw new InvalidArgumentException(
                        "La date « {$attr['libelle']} » est expirée ou trop proche.",
                        422
                    );
                }
            }
        }

        if ($imeiEmpreinte !== null && $this->searchUtils->hasOtherActiveImei($imeiEmpreinte, $annonce['id'])) {
            throw new RuntimeException('Un appareil avec ce numéro IMEI est déjà en vente sur une autre annonce.', 409);
        }

        return $imeiEmpreinte;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireOwnerAnnonce(string $utilisateurId, string $annonceId): array
    {
        $annonceId = trim($annonceId);
        if (!StringUtils::isUuid($annonceId)) {
            throw new RuntimeException('Annonce introuvable.', 404);
        }

        $annonce = $this->searchUtils->findByIdForOwner($annonceId, $utilisateurId);
        if ($annonce === null) {
            throw new RuntimeException('Annonce introuvable.', 404);
        }

        return $annonce;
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
