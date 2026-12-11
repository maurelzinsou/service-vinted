<?php

namespace Vinted\Services\Annonce;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Vinted\Services\PrixService;
use Vinted\Utils\Enum;
use Vinted\Utils\Models\Notification;
use Vinted\Utils\Module\Annonce\ActionUtils;
use Vinted\Utils\Module\Annonce\SearchUtils;
use Vinted\Utils\Module\Parametre\SearchUtils as ParametreSearchUtils;
use Vinted\Utils\StringUtils;

class ActionService
{
    private const STATUTS_MODIFIABLES = ['BROUILLON', 'REFUSEE', 'EN_ATTENTE', 'PUBLIEE'];
    private const STATUTS_SOUMETTABLES = ['BROUILLON', 'REFUSEE'];
    private const DEFAULT_ANNONCE_DUREE_JOURS = 60;

    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;
    private PrixService $prixService;
    private ParametreSearchUtils $parametreSearchUtils;
    private LectureService $lectureService;

    /** @var callable */
    private $notifyUser;

    /** @var callable */
    private $notifyMany;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?ActionUtils $actionUtils = null,
        ?PrixService $prixService = null,
        ?ParametreSearchUtils $parametreSearchUtils = null,
        ?LectureService $lectureService = null,
        ?callable $notifyUser = null,
        ?callable $notifyMany = null
    ) {
        $this->searchUtils          = $searchUtils ?? new SearchUtils();
        $this->actionUtils          = $actionUtils ?? new ActionUtils();
        $this->prixService          = $prixService ?? new PrixService();
        $this->parametreSearchUtils = $parametreSearchUtils ?? new ParametreSearchUtils();
        $this->lectureService       = $lectureService ?? new LectureService($this->searchUtils);
        $this->notifyUser           = $notifyUser ?? [Notification::class, 'ajouter'];
        $this->notifyMany           = $notifyMany ?? [Notification::class, 'ajouterPourPlusieurs'];
    }

    /**
     * POST /annonces — Crée un brouillon d'annonce.
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function creerBrouillon(string $utilisateurId, array $donnees): array
    {
        $categorieId = $this->requireValidUuid($donnees['categorie_id'] ?? null, 'La catégorie est requise.');
        $categorie   = $this->requireActiveCategorie($categorieId);

        $titre       = $this->validateTitre($donnees['titre'] ?? null);
        $description = $this->validateDescription($donnees['description'] ?? null);
        $etat        = $this->validateEtat($donnees['etat'] ?? null);
        $prixVendeur = $this->validateIntField($donnees['prix_vendeur'] ?? null, 'Le prix vendeur');
        $ville       = $this->validateRequiredText($donnees['ville'] ?? null, 'La ville', 100);
        $quartier    = $this->validateOptionalText($donnees['quartier'] ?? null, 'Le quartier', 100);
        $lieuRetrait = $this->validateOptionalText($donnees['lieu_retrait'] ?? null, 'Le lieu de retrait', 255);

        [$livraisonDisponible, $fraisLivraison, $retraitDisponible] = $this->validateDeliveryOptions($donnees);

        $calcul = $this->prixService->calculer($prixVendeur, $categorieId);

        $attributsDef = $this->searchUtils->findAttributsByCategorieId($categorieId);
        $preparedAttrs = $this->prepareAttributes(
            $attributsDef,
            $donnees['attributs'] ?? [],
            false
        );

        $annonceId = $this->actionUtils->transaction(function () use (
            $utilisateurId,
            $categorieId,
            $titre,
            $description,
            $etat,
            $prixVendeur,
            $calcul,
            $livraisonDisponible,
            $fraisLivraison,
            $retraitDisponible,
            $ville,
            $quartier,
            $lieuRetrait,
            $preparedAttrs
        ): string {
            $id = $this->actionUtils->createAnnonce([
                'utilisateur_id'       => $utilisateurId,
                'categorie_id'         => $categorieId,
                'titre'                => $titre,
                'description'          => $description,
                'etat'                 => $etat,
                'prix_vendeur'         => $prixVendeur,
                'commission_taux'      => $calcul['commission_taux'],
                'commission_montant'   => $calcul['commission_montant'],
                'prix_affiche'         => $calcul['prix_affiche'],
                'livraison_disponible' => $livraisonDisponible ? 1 : 0,
                'frais_livraison'      => $fraisLivraison,
                'retrait_disponible'   => $retraitDisponible ? 1 : 0,
                'ville'                => $ville,
                'quartier'             => $quartier,
                'lieu_retrait'         => $lieuRetrait,
                'statut'               => 'BROUILLON',
            ]);

            $this->persistPreparedAttributes($id, $preparedAttrs, false);

            return $id;
        });

        return $this->lectureService->monAnnonceDetail($utilisateurId, $annonceId);
    }

    /**
     * PUT /annonces/{id} — Modifie un brouillon, une annonce refusée, en attente ou publiée.
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function modifier(string $utilisateurId, string $annonceId, array $donnees): array
    {
        $annonce = $this->requireOwnerAnnonce($utilisateurId, $annonceId);

        if (!in_array($annonce['statut'], self::STATUTS_MODIFIABLES, true)) {
            throw new RuntimeException(
                'Cette annonce ne peut plus être modifiée dans son statut actuel (' . $annonce['statut'] . ').',
                409
            );
        }

        $newCategorieId = array_key_exists('categorie_id', $donnees)
            ? $this->requireValidUuid($donnees['categorie_id'], 'Catégorie invalide.')
            : (string) $annonce['categorie_id'];

        $categorieChanged = ($newCategorieId !== (string) $annonce['categorie_id']);
        $categorie = $categorieChanged
            ? $this->requireActiveCategorie($newCategorieId)
            : $this->requireActiveCategorie($newCategorieId, false);

        $updates = [];
        $sensibleTextOrStructureChanged = false;

        if (array_key_exists('titre', $donnees)) {
            $titre = $this->validateTitre($donnees['titre']);
            if ($titre !== $annonce['titre']) {
                $updates['titre'] = $titre;
                $sensibleTextOrStructureChanged = true;
            }
        }

        if (array_key_exists('description', $donnees)) {
            $description = $this->validateDescription($donnees['description']);
            if ($description !== $annonce['description']) {
                $updates['description'] = $description;
                $sensibleTextOrStructureChanged = true;
            }
        }

        if (array_key_exists('etat', $donnees)) {
            $updates['etat'] = $this->validateEtat($donnees['etat']);
        }

        if (array_key_exists('ville', $donnees)) {
            $updates['ville'] = $this->validateRequiredText($donnees['ville'], 'La ville', 100);
        }

        if (array_key_exists('quartier', $donnees)) {
            $updates['quartier'] = $this->validateOptionalText($donnees['quartier'], 'Le quartier', 100);
        }

        if (array_key_exists('lieu_retrait', $donnees)) {
            $updates['lieu_retrait'] = $this->validateOptionalText($donnees['lieu_retrait'], 'Le lieu de retrait', 255);
        }

        if (
            array_key_exists('livraison_disponible', $donnees)
            || array_key_exists('frais_livraison', $donnees)
            || array_key_exists('retrait_disponible', $donnees)
        ) {
            $mergedDelivery = [
                'livraison_disponible' => $donnees['livraison_disponible'] ?? $annonce['livraison_disponible'],
                'frais_livraison'      => array_key_exists('frais_livraison', $donnees)
                    ? $donnees['frais_livraison']
                    : $annonce['frais_livraison'],
                'retrait_disponible'   => $donnees['retrait_disponible'] ?? $annonce['retrait_disponible'],
            ];
            [$livDispo, $fraisLiv, $retDispo] = $this->validateDeliveryOptions($mergedDelivery);
            $updates['livraison_disponible'] = $livDispo ? 1 : 0;
            $updates['frais_livraison']      = $fraisLiv;
            $updates['retrait_disponible']   = $retDispo ? 1 : 0;
        }

        $newPrixVendeur = array_key_exists('prix_vendeur', $donnees)
            ? $this->validateIntField($donnees['prix_vendeur'], 'Le prix vendeur')
            : (int) $annonce['prix_vendeur'];

        $prixChanged = ($newPrixVendeur !== (int) $annonce['prix_vendeur']);

        if ($categorieChanged) {
            $updates['categorie_id'] = $newCategorieId;
            $sensibleTextOrStructureChanged = true;
        }

        if ($prixChanged || $categorieChanged) {
            $calcul = $this->prixService->calculer($newPrixVendeur, $newCategorieId);
            $updates['prix_vendeur']       = $newPrixVendeur;
            $updates['commission_taux']    = $calcul['commission_taux'];
            $updates['commission_montant'] = $calcul['commission_montant'];
            $updates['prix_affiche']       = $calcul['prix_affiche'];
        }

        $hasAttrPayload = array_key_exists('attributs', $donnees);
        $preparedAttrs  = ['valeurs' => [], 'imei' => null];
        if ($hasAttrPayload || $categorieChanged) {
            if ($hasAttrPayload && !is_array($donnees['attributs'])) {
                throw new InvalidArgumentException('Le format des attributs est invalide.', 422);
            }
            $attributsDef = $this->searchUtils->findAttributsByCategorieId($newCategorieId);
            $strictRequired = in_array($annonce['statut'], ['EN_ATTENTE', 'PUBLIEE'], true);
            $preparedAttrs = $this->prepareAttributes(
                $attributsDef,
                $donnees['attributs'] ?? [],
                $strictRequired
            );
            if ($hasAttrPayload) {
                $sensibleTextOrStructureChanged = true;
            }
        }

        if (
            $annonce['statut'] === 'PUBLIEE'
            && (bool) ($categorie['moderation_prealable'] ?? false)
            && $sensibleTextOrStructureChanged
        ) {
            $updates['statut']      = 'EN_ATTENTE';
            $updates['motif_refus'] = null;
            $updates['modere_par']  = null;
            $updates['modere_le']   = null;
        }

        $isImeiActive = in_array($updates['statut'] ?? $annonce['statut'], ['EN_ATTENTE', 'PUBLIEE'], true);
        if ($isImeiActive && $preparedAttrs['imei'] !== null) {
            if ($this->searchUtils->hasOtherActiveImei($preparedAttrs['imei']['empreinte'], $annonceId)) {
                throw new RuntimeException('Un appareil avec ce numéro IMEI est déjà en vente.', 409);
            }
        }

        $this->actionUtils->transaction(function () use (
            $annonceId,
            $updates,
            $categorieChanged,
            $hasAttrPayload,
            $preparedAttrs,
            $isImeiActive
        ): void {
            if ($updates !== []) {
                $this->actionUtils->updateAnnonceById($annonceId, $updates);
            }

            if ($categorieChanged) {
                $this->actionUtils->deleteValeursAttributsByAnnonceId($annonceId);
                $this->actionUtils->deleteImeiByAnnonceId($annonceId);
            }

            if ($hasAttrPayload || $categorieChanged) {
                $this->persistPreparedAttributes($annonceId, $preparedAttrs, $isImeiActive);
            }
        });

        return $this->lectureService->monAnnonceDetail($utilisateurId, $annonceId);
    }

    /**
     * POST /annonces/{id}/soumettre — Vérifie la complétude et soumet l'annonce (EN_ATTENTE ou PUBLIEE).
     *
     * @return array<string, mixed>
     */
    public function soumettre(string $utilisateurId, string $annonceId): array
    {
        $annonce = $this->requireOwnerAnnonce($utilisateurId, $annonceId);

        if (!in_array($annonce['statut'], self::STATUTS_SOUMETTABLES, true)) {
            throw new RuntimeException(
                'Seule une annonce en brouillon ou refusée peut être soumise.',
                409
            );
        }

        $this->prixService->validerPrixVendeur((int) $annonce['prix_vendeur']);

        if ((bool) $annonce['livraison_disponible'] && $annonce['frais_livraison'] === null) {
            throw new InvalidArgumentException('Les frais de livraison sont requis lorsque la livraison est activée.', 422);
        }

        // Vérification du nombre de photos
        $nbPhotos  = $this->searchUtils->countImagesByAnnonceId($annonceId);
        $photosMin = max(1, (int) ($annonce['photos_min'] ?? 1));
        if ($nbPhotos < $photosMin) {
            throw new InvalidArgumentException(
                "Cette catégorie exige au moins {$photosMin} photo(s) avant soumission.",
                422
            );
        }

        // Vérification de la complétude des attributs obligatoires et de leurs règles
        $attributsDef   = $this->searchUtils->findAttributsByCategorieId((string) $annonce['categorie_id']);
        $valeursActuels = $this->searchUtils->findValeursAttributsByAnnonceId($annonceId);

        $valeursByAttrId = [];
        $imeiEmpreinte   = null;
        foreach ($valeursActuels as $valRow) {
            $raw = (string) $valRow['valeur'];
            $plain = (bool) ($valRow['sensible'] ?? false)
                ? (StringUtils::decrypt($raw) ?? $raw)
                : $raw;
            $valeursByAttrId[(string) $valRow['attribut_id']] = $plain;

            if (($valRow['code'] ?? '') === 'imei') {
                $imeiEmpreinte = hash('sha256', trim($plain));
            }
        }

        foreach ($attributsDef as $attr) {
            $attrId = (string) $attr['id'];
            $val    = $valeursByAttrId[$attrId] ?? null;

            if ((bool) $attr['obligatoire'] && ($val === null || trim((string) $val) === '')) {
                throw new InvalidArgumentException(
                    "L'attribut obligatoire « {$attr['libelle']} » doit être renseigné avant soumission.",
                    422
                );
            }

            if ($val !== null && trim((string) $val) !== '') {
                $this->validateSingleAttribute($attr, $val);
            }
        }

        if ($imeiEmpreinte !== null && $this->searchUtils->hasOtherActiveImei($imeiEmpreinte, $annonceId)) {
            throw new RuntimeException('Un appareil avec ce numéro IMEI est déjà en vente.', 409);
        }

        $moderationPrealable = (bool) ($annonce['moderation_prealable'] ?? false);
        $now                 = date('Y-m-d H:i:s');
        $updates             = [
            'motif_refus' => null,
            'modere_par'  => null,
            'modere_le'   => null,
        ];

        if ($moderationPrealable) {
            $updates['statut'] = 'EN_ATTENTE';
        } else {
            $dureeJours = $this->getAnnonceDureeJours();
            $expireLe   = (new DateTimeImmutable('now', new DateTimeZone(TIMEZONE_TEXTE)))
                ->modify("+{$dureeJours} days")
                ->format('Y-m-d H:i:s');

            $updates['statut']     = 'PUBLIEE';
            $updates['publiee_le'] = $annonce['publiee_le'] ?? $now;
            $updates['expire_le']  = $expireLe;
        }

        $this->actionUtils->transaction(function () use ($annonceId, $updates, $imeiEmpreinte): void {
            $this->actionUtils->updateAnnonceById($annonceId, $updates);
            if ($imeiEmpreinte !== null) {
                $this->actionUtils->activateImei($annonceId);
            }
        });

        $this->notifierSoumission($utilisateurId, $annonce, $moderationPrealable);

        return $this->lectureService->monAnnonceDetail($utilisateurId, $annonceId);
    }

    /**
     * @param array<string, mixed> $annonce
     */
    private function notifierSoumission(string $utilisateurId, array $annonce, bool $moderationPrealable): void
    {
        $titreAnnonce = (string) $annonce['titre'];

        if ($moderationPrealable) {
            ($this->notifyUser)(
                $utilisateurId,
                'Annonce soumise pour validation',
                "Votre annonce « {$titreAnnonce} » a bien été soumise et est en attente de validation par notre équipe.",
                'INFO'
            );
        } else {
            ($this->notifyUser)(
                $utilisateurId,
                'Annonce publiée',
                "Votre annonce « {$titreAnnonce} » est désormais publiée sur BeninVinted.",
                'SUCCES'
            );
        }

        $staffIds = $this->searchUtils->findActiveModeratorsAndAdminIds();
        if ($staffIds !== []) {
            $etatTexte = $moderationPrealable
                ? 'est en attente de validation préalable'
                : 'a été soumise et publiée (contrôle a posteriori disponible)';

            ($this->notifyMany)(
                $staffIds,
                'Nouvelle annonce soumise',
                "L'annonce « {$titreAnnonce} » {$etatTexte}.",
                'INFO'
            );
        }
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

    /**
     * @return array<string, mixed>
     */
    private function requireActiveCategorie(string $categorieId, bool $requireActive = true): array
    {
        $categorie = $this->searchUtils->findCategorieById($categorieId);
        if ($categorie === null || ($categorie['supprime_le'] ?? null) !== null) {
            throw new RuntimeException('Catégorie introuvable.', 404);
        }

        if ($requireActive && !(bool) ($categorie['actif'] ?? false)) {
            throw new InvalidArgumentException('Cette catégorie n\'est plus active.', 422);
        }

        return $categorie;
    }

    private function requireValidUuid(mixed $value, string $message): string
    {
        if (!is_string($value) || !StringUtils::isUuid(trim($value))) {
            throw new InvalidArgumentException($message, 422);
        }

        return trim($value);
    }

    private function validateTitre(mixed $raw): string
    {
        $titre = $this->validateRequiredText($raw, 'Le titre', 150);
        if (StringUtils::contientCoordonnees($titre)) {
            throw new InvalidArgumentException(
                'Le titre ne doit contenir ni numéro de téléphone, ni email, ni lien ou coordonnée externe.',
                422
            );
        }

        return $titre;
    }

    private function validateDescription(mixed $raw): string
    {
        $description = $this->validateRequiredText($raw, 'La description', 10000);
        if (StringUtils::contientCoordonnees($description)) {
            throw new InvalidArgumentException(
                'La description ne doit contenir ni numéro de téléphone, ni email, ni lien ou coordonnée externe.',
                422
            );
        }

        return $description;
    }

    private function validateEtat(mixed $raw): string
    {
        if (!is_string($raw)) {
            throw new InvalidArgumentException('L\'état de l\'article est invalide.', 422);
        }

        $etat = strtoupper(trim($raw));
        if (!in_array($etat, Enum::ANNONCE['etat'], true)) {
            throw new InvalidArgumentException('L\'état de l\'article est invalide.', 422);
        }

        return $etat;
    }

    private function validateRequiredText(mixed $raw, string $label, int $maxLen): string
    {
        $val = is_string($raw) ? trim($raw) : '';
        if ($val === '' || mb_strlen($val, 'UTF-8') > $maxLen) {
            throw new InvalidArgumentException("{$label} est requis ({$maxLen} caractères maximum).", 422);
        }

        return $val;
    }

    private function validateOptionalText(mixed $raw, string $label, int $maxLen): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (!is_string($raw)) {
            throw new InvalidArgumentException("{$label} est invalide.", 422);
        }
        $val = trim($raw);
        if ($val === '') {
            return null;
        }
        if (mb_strlen($val, 'UTF-8') > $maxLen) {
            throw new InvalidArgumentException("{$label} ne doit pas dépasser {$maxLen} caractères.", 422);
        }

        return $val;
    }

    private function validateIntField(mixed $raw, string $label): int
    {
        if (is_bool($raw) || filter_var($raw, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException("{$label} doit être un entier valide.", 422);
        }

        return (int) $raw;
    }

    /**
     * @param array<string, mixed> $donnees
     * @return array{0: bool, 1: ?int, 2: bool}
     */
    private function validateDeliveryOptions(array $donnees): array
    {
        $livraison = filter_var($donnees['livraison_disponible'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $retrait   = array_key_exists('retrait_disponible', $donnees)
            ? filter_var($donnees['retrait_disponible'], FILTER_VALIDATE_BOOLEAN)
            : true;

        if (!$livraison && !$retrait) {
            throw new InvalidArgumentException(
                'Au moins un mode de remise (livraison ou retrait sur place) doit être activé.',
                422
            );
        }

        $frais = null;
        if ($livraison) {
            $rawFrais = $donnees['frais_livraison'] ?? null;
            if (is_bool($rawFrais) || filter_var($rawFrais, FILTER_VALIDATE_INT) === false || (int) $rawFrais < 0) {
                throw new InvalidArgumentException(
                    'Les frais de livraison doivent être un entier positif ou nul lorsque la livraison est activée.',
                    422
                );
            }
            $frais = (int) $rawFrais;
        }

        return [$livraison, $frais, $retrait];
    }

    /**
     * Valide et prépare les valeurs d'attributs (et l'IMEI éventuel) pour l'enregistrement.
     *
     * @param array<int, array<string, mixed>> $attributsDef
     * @param array<mixed>                     $inputAttributs
     * @return array{
     *     valeurs: array<int, array{attribut_id: string, valeur: string, valeur_nombre: ?float, valeur_date: ?string}>,
     *     imei: ?array{chiffre: string, empreinte: string}
     * }
     */
    private function prepareAttributes(array $attributsDef, array $inputAttributs, bool $requireMandatory): array
    {
        $indexedInput = $this->normalizeAttributesInput($inputAttributs);
        $valeurs      = [];
        $imei         = null;

        foreach ($attributsDef as $attr) {
            $attrId = (string) $attr['id'];
            $code   = (string) $attr['code'];

            $hasValue = array_key_exists($code, $indexedInput) || array_key_exists($attrId, $indexedInput);
            $rawVal   = $indexedInput[$code] ?? $indexedInput[$attrId] ?? null;

            if (!$hasValue || $rawVal === null || (is_string($rawVal) && trim($rawVal) === '')) {
                if ($requireMandatory && (bool) $attr['obligatoire']) {
                    throw new InvalidArgumentException(
                        "L'attribut obligatoire « {$attr['libelle']} » est manquant.",
                        422
                    );
                }
                continue;
            }

            [$normalized, $valNombre, $valDate] = $this->validateSingleAttribute($attr, $rawVal);

            $storedVal = (bool) ($attr['sensible'] ?? false)
                ? StringUtils::encrypt($normalized)
                : $normalized;

            $valeurs[] = [
                'attribut_id'   => $attrId,
                'valeur'        => $storedVal,
                'valeur_nombre' => $valNombre,
                'valeur_date'   => $valDate,
            ];

            if ($code === 'imei') {
                $imei = [
                    'chiffre'   => $storedVal,
                    'empreinte' => hash('sha256', $normalized),
                ];
            }
        }

        return [
            'valeurs' => $valeurs,
            'imei'    => $imei,
        ];
    }

    /**
     * @param array<mixed> $input
     * @return array<string, mixed>
     */
    private function normalizeAttributesInput(array $input): array
    {
        if ($input === []) {
            return [];
        }

        if (array_is_list($input)) {
            $map = [];
            foreach ($input as $item) {
                if (!is_array($item) || !array_key_exists('valeur', $item)) {
                    throw new InvalidArgumentException('Format d\'attribut invalide.', 422);
                }
                $key = $item['code'] ?? $item['attribut_id'] ?? null;
                if (!is_string($key) || trim($key) === '') {
                    throw new InvalidArgumentException('Chaque attribut doit préciser code ou attribut_id.', 422);
                }
                $map[trim($key)] = $item['valeur'];
            }
            return $map;
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $attr
     * @return array{0: string, 1: ?float, 2: ?string}
     */
    private function validateSingleAttribute(array $attr, mixed $rawVal): array
    {
        $libelle = (string) $attr['libelle'];
        $type    = (string) $attr['type'];
        $regles  = is_string($attr['regles'] ?? null)
            ? (json_decode($attr['regles'], true) ?: [])
            : (is_array($attr['regles'] ?? null) ? $attr['regles'] : []);

        switch ($type) {
            case 'NOMBRE':
                if (is_bool($rawVal) || !is_numeric($rawVal)) {
                    throw new InvalidArgumentException("L'attribut « {$libelle} » doit être un nombre.", 422);
                }
                $num = (float) $rawVal;
                if (isset($regles['min']) && $num < $regles['min']) {
                    throw new InvalidArgumentException("L'attribut « {$libelle} » doit être >= {$regles['min']}.", 422);
                }
                if (isset($regles['max']) && $num > $regles['max']) {
                    throw new InvalidArgumentException("L'attribut « {$libelle} » doit être <= {$regles['max']}.", 422);
                }
                $str = rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.');
                return [$str, $num, null];

            case 'BOOLEEN':
                $bool = $this->parseStrictBool($rawVal, $libelle);
                if (!empty($regles['doit_etre_vrai']) && !$bool) {
                    throw new InvalidArgumentException("L'attribut « {$libelle} » doit être validé (vrai).", 422);
                }
                return [$bool ? '1' : '0', null, null];

            case 'LISTE':
                $options = is_string($attr['options'] ?? null)
                    ? (json_decode($attr['options'], true) ?: [])
                    : (is_array($attr['options'] ?? null) ? $attr['options'] : []);
                $val = is_string($rawVal) ? trim($rawVal) : (string) $rawVal;
                if (!in_array($val, $options, true)) {
                    throw new InvalidArgumentException("Valeur non autorisée pour « {$libelle} ».", 422);
                }
                return [$val, null, null];

            case 'DATE':
                if (!is_string($rawVal)) {
                    throw new InvalidArgumentException("L'attribut « {$libelle} » doit être une date valide (YYYY-MM-DD).", 422);
                }
                $dateStr = trim($rawVal);
                $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr, new DateTimeZone(TIMEZONE_TEXTE));
                if ($dt === false || $dt->format('Y-m-d') !== $dateStr) {
                    throw new InvalidArgumentException("L'attribut « {$libelle} » doit être au format YYYY-MM-DD.", 422);
                }
                if (isset($regles['validite_min_jours'])) {
                    $minDate = (new DateTimeImmutable('today', new DateTimeZone(TIMEZONE_TEXTE)))
                        ->modify('+' . (int) $regles['validite_min_jours'] . ' days');
                    if ($dt < $minDate) {
                        throw new InvalidArgumentException(
                            "La date « {$libelle} » doit être d'au moins {$regles['validite_min_jours']} jours dans le futur.",
                            422
                        );
                    }
                }
                return [$dateStr, null, $dateStr];

            case 'TEXTE':
            default:
                if (is_array($rawVal) || is_object($rawVal)) {
                    throw new InvalidArgumentException("L'attribut « {$libelle} » doit être une chaîne de texte.", 422);
                }
                $val = trim((string) $rawVal);
                if (isset($regles['longueur']) && mb_strlen($val, 'UTF-8') !== (int) $regles['longueur']) {
                    throw new InvalidArgumentException(
                        "L'attribut « {$libelle} » doit contenir exactement {$regles['longueur']} caractères.",
                        422
                    );
                }
                if (StringUtils::contientCoordonnees($val) && ($attr['code'] ?? '') !== 'imei') {
                    throw new InvalidArgumentException(
                        "L'attribut « {$libelle} » ne doit pas contenir de coordonnées externes.",
                        422
                    );
                }
                return [$val, null, null];
        }
    }

    private function parseStrictBool(mixed $raw, string $libelle): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        $str = mb_strtolower(trim((string) $raw), 'UTF-8');
        if (in_array($str, ['1', 'true', 'oui'], true)) {
            return true;
        }
        if (in_array($str, ['0', 'false', 'non'], true)) {
            return false;
        }

        throw new InvalidArgumentException("L'attribut « {$libelle} » doit être un booléen.", 422);
    }

    /**
     * @param array{
     *     valeurs: array<int, array{attribut_id: string, valeur: string, valeur_nombre: ?float, valeur_date: ?string}>,
     *     imei: ?array{chiffre: string, empreinte: string}
     * } $preparedAttrs
     */
    private function persistPreparedAttributes(string $annonceId, array $preparedAttrs, bool $isImeiActive): void
    {
        foreach ($preparedAttrs['valeurs'] as $item) {
            $this->actionUtils->upsertValeurAttribut($annonceId, $item['attribut_id'], [
                'valeur'        => $item['valeur'],
                'valeur_nombre' => $item['valeur_nombre'],
                'valeur_date'   => $item['valeur_date'],
            ]);
        }

        if ($preparedAttrs['imei'] !== null) {
            $empreinte = $preparedAttrs['imei']['empreinte'];
            $this->actionUtils->upsertImei(
                $annonceId,
                $preparedAttrs['imei']['chiffre'],
                $empreinte,
                $isImeiActive ? $empreinte : null
            );
        }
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
