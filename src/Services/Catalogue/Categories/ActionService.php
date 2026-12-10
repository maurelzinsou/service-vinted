<?php

namespace Vinted\Services\Catalogue\Categories;

use InvalidArgumentException;
use RuntimeException;
use Vinted\Utils\Enum;
use Vinted\Utils\Models\Categorie;
use Vinted\Utils\Module\Categories\ActionUtils;
use Vinted\Utils\Module\Categories\SearchUtils;
use Vinted\Utils\StringUtils;

class ActionService
{
    private const TYPES_ATTRIBUT = Enum::ATTRIBUTS_CATEGORIES['type'];

    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;

    public function __construct(?SearchUtils $searchUtils = null, ?ActionUtils $actionUtils = null)
    {
        $this->searchUtils = $searchUtils ?? new SearchUtils();
        $this->actionUtils = $actionUtils ?? new ActionUtils();
    }

    /**
     * Crée une nouvelle catégorie (génère le slug, calcule l'ordre si omis, valide les règles).
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function creer(array $donnees): array
    {
        $nom = $this->validerNom($donnees['nom'] ?? null);
        $slug = Categorie::slugUnique($nom);
        $parentId = $this->validerEtVerifierParent($donnees['parent_id'] ?? null);

        $photosMin = $this->validerEntierBorne($donnees['photos_min'] ?? 1, 'photos_min', 1, 255);
        $photosMax = $this->validerEntierBorne($donnees['photos_max'] ?? 8, 'photos_max', 1, 255);
        if ($photosMax < $photosMin) {
            throw new InvalidArgumentException('photos_max doit être supérieur ou égal à photos_min.', 422);
        }

        $ordre = array_key_exists('ordre', $donnees) && $donnees['ordre'] !== null && $donnees['ordre'] !== ''
            ? $this->validerEntierBorne($donnees['ordre'], 'ordre', 0, 32767)
            : $this->searchUtils->getNextOrdre($parentId);

        $payload = [
            'parent_id'            => $parentId,
            'nom'                  => $nom,
            'slug'                 => $slug,
            'description'          => $this->validerTexteOptionnel($donnees['description'] ?? null, 'description', 255),
            'icone'                => $this->validerTexteOptionnel($donnees['icone'] ?? null, 'icone', 100),
            'ordre'                => $ordre,
            'actif'                => $this->validerBooleen($donnees['actif'] ?? true, 'actif') ? 1 : 0,
            'commission_taux'      => $this->validerCommissionTaux($donnees['commission_taux'] ?? null),
            'commission_minimum'   => $this->validerCommissionMinimum($donnees['commission_minimum'] ?? null),
            'moderation_prealable' => $this->validerBooleen($donnees['moderation_prealable'] ?? false, 'moderation_prealable') ? 1 : 0,
            'photos_min'           => $photosMin,
            'photos_max'           => $photosMax,
            'video_autorisee'      => $this->validerBooleen($donnees['video_autorisee'] ?? true, 'video_autorisee') ? 1 : 0,
        ];

        $id = $this->actionUtils->create($payload);
        $creee = $this->searchUtils->findById($id);

        if ($creee === null) {
            throw new RuntimeException('Erreur lors de la récupération de la catégorie créée.', 500);
        }

        return Categorie::formaterPourAdmin($creee);
    }

    /**
     * Modifie les informations et les règles d'une catégorie existante.
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function modifier(string $id, array $donnees): array
    {
        $existante = $this->requireCategorie($id);
        $updates = [];

        if (array_key_exists('nom', $donnees)) {
            $nom = $this->validerNom($donnees['nom']);
            $updates['nom'] = $nom;
            if ($nom !== $existante['nom']) {
                $updates['slug'] = Categorie::slugUnique($nom, $existante['id']);
            }
        }

        if (array_key_exists('parent_id', $donnees)) {
            $parentId = $this->validerEtVerifierParent($donnees['parent_id'], $existante['id']);
            $updates['parent_id'] = $parentId;
        }

        if (array_key_exists('description', $donnees)) {
            $updates['description'] = $this->validerTexteOptionnel($donnees['description'], 'description', 255);
        }

        if (array_key_exists('icone', $donnees)) {
            $updates['icone'] = $this->validerTexteOptionnel($donnees['icone'], 'icone', 100);
        }

        if (array_key_exists('ordre', $donnees) && $donnees['ordre'] !== null && $donnees['ordre'] !== '') {
            $updates['ordre'] = $this->validerEntierBorne($donnees['ordre'], 'ordre', 0, 32767);
        }

        if (array_key_exists('actif', $donnees)) {
            $updates['actif'] = $this->validerBooleen($donnees['actif'], 'actif') ? 1 : 0;
        }

        if (array_key_exists('commission_taux', $donnees)) {
            $updates['commission_taux'] = $this->validerCommissionTaux($donnees['commission_taux']);
        }

        if (array_key_exists('commission_minimum', $donnees)) {
            $updates['commission_minimum'] = $this->validerCommissionMinimum($donnees['commission_minimum']);
        }

        if (array_key_exists('moderation_prealable', $donnees)) {
            $updates['moderation_prealable'] = $this->validerBooleen($donnees['moderation_prealable'], 'moderation_prealable') ? 1 : 0;
        }

        if (array_key_exists('video_autorisee', $donnees)) {
            $updates['video_autorisee'] = $this->validerBooleen($donnees['video_autorisee'], 'video_autorisee') ? 1 : 0;
        }

        $photosMin = array_key_exists('photos_min', $donnees)
            ? $this->validerEntierBorne($donnees['photos_min'], 'photos_min', 1, 255)
            : (int) $existante['photos_min'];
        $photosMax = array_key_exists('photos_max', $donnees)
            ? $this->validerEntierBorne($donnees['photos_max'], 'photos_max', 1, 255)
            : (int) $existante['photos_max'];

        if ($photosMax < $photosMin) {
            throw new InvalidArgumentException('photos_max doit être supérieur ou égal à photos_min.', 422);
        }

        if (array_key_exists('photos_min', $donnees)) {
            $updates['photos_min'] = $photosMin;
        }
        if (array_key_exists('photos_max', $donnees)) {
            $updates['photos_max'] = $photosMax;
        }

        if ($updates !== []) {
            $this->actionUtils->updateById($existante['id'], $updates);
        }

        $modifiee = $this->searchUtils->findById($existante['id']);

        return Categorie::formaterPourAdmin($modifiee ?? $existante);
    }

    /**
     * Active ou désactive une catégorie.
     */
    public function changerStatut(string $id, bool $actif): void
    {
        $categorie = $this->requireCategorie($id);
        $this->actionUtils->updateStatus($categorie['id'], $actif);
    }

    /**
     * Réorganise l'ordre d'affichage en vérifiant que tous les identifiants existent.
     *
     * @param array<int, mixed> $ids
     */
    public function reordonner(array $ids): void
    {
        if ($ids === []) {
            throw new InvalidArgumentException('La liste des identifiants ne peut pas être vide.', 422);
        }

        $normalises = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !StringUtils::isUuid(trim($id))) {
                throw new InvalidArgumentException('Chaque identifiant de catégorie doit être un UUID valide.', 422);
            }
            $normalises[] = trim($id);
        }

        if (count(array_unique($normalises)) !== count($normalises)) {
            throw new InvalidArgumentException('La liste contient des identifiants en double.', 422);
        }

        if ($this->searchUtils->countExistingByIds($normalises) !== count($normalises)) {
            throw new RuntimeException('Une ou plusieurs catégories sont introuvables.', 404);
        }

        $this->actionUtils->reorder($normalises);
    }

    /**
     * Suppression logique d'une catégorie (refusée s'il reste des annonces ou des sous-catégories).
     */
    public function supprimer(string $id): void
    {
        $categorie = $this->requireCategorie($id);

        if ($this->searchUtils->countNonDeletedAnnonces($categorie['id']) > 0) {
            throw new RuntimeException(
                'Impossible de supprimer cette catégorie : des annonces y sont encore associées.',
                409
            );
        }

        if ($this->searchUtils->countNonDeletedChildren($categorie['id']) > 0) {
            throw new RuntimeException(
                'Impossible de supprimer cette catégorie : elle contient encore des sous-catégories.',
                409
            );
        }

        $this->actionUtils->softDelete($categorie['id']);
    }

    // =====================================================================
    //  ATTRIBUTS DE CATÉGORIE
    // =====================================================================

    /**
     * Ajoute un champ dynamique à une catégorie après validation et contrôle d'unicité du code.
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function creerAttribut(string $categorieId, array $donnees): array
    {
        $categorie = $this->requireCategorie($categorieId);

        $code = $this->validerCodeAttribut($donnees['code'] ?? null);
        if ($this->searchUtils->attributCodeExists($categorie['id'], $code)) {
            throw new RuntimeException("Le code '{$code}' existe déjà dans cette catégorie.", 409);
        }

        $libelle = $this->validerLibelleAttribut($donnees['libelle'] ?? null);
        $type = $this->validerTypeAttribut($donnees['type'] ?? 'TEXTE');
        $options = $this->validerOptionsAttribut($donnees['options'] ?? null, $type);
        $regles = $this->validerReglesAttribut($donnees['regles'] ?? null);

        $ordre = array_key_exists('ordre', $donnees) && $donnees['ordre'] !== null && $donnees['ordre'] !== ''
            ? $this->validerEntierBorne($donnees['ordre'], 'ordre', 0, 32767)
            : $this->searchUtils->getNextAttributOrdre($categorie['id']);

        $id = $this->actionUtils->createAttribut([
            'categorie_id' => $categorie['id'],
            'code'         => $code,
            'libelle'      => $libelle,
            'type'         => $type,
            'options'      => $options !== null ? json_encode($options, JSON_UNESCAPED_UNICODE) : null,
            'unite'        => $this->validerTexteOptionnel($donnees['unite'] ?? null, 'unite', 20),
            'obligatoire'  => $this->validerBooleen($donnees['obligatoire'] ?? false, 'obligatoire') ? 1 : 0,
            'filtrable'    => $this->validerBooleen($donnees['filtrable'] ?? false, 'filtrable') ? 1 : 0,
            'public'       => $this->validerBooleen($donnees['public'] ?? true, 'public') ? 1 : 0,
            'sensible'     => $this->validerBooleen($donnees['sensible'] ?? false, 'sensible') ? 1 : 0,
            'regles'       => $regles !== null ? json_encode($regles, JSON_UNESCAPED_UNICODE) : null,
            'ordre'        => $ordre,
        ]);

        $cree = $this->searchUtils->findAttributById($id);
        if ($cree === null) {
            throw new RuntimeException('Erreur lors de la récupération de l\'attribut créé.', 500);
        }

        return Categorie::formaterAttribut($cree);
    }

    /**
     * Modifie un attribut existant.
     * Refuse le changement de `code`, et refuse le changement de `type` si déjà utilisé par une annonce.
     *
     * @param array<string, mixed> $donnees
     * @return array<string, mixed>
     */
    public function modifierAttribut(string $id, array $donnees): array
    {
        $existant = $this->requireAttribut($id);
        $updates = [];

        if (array_key_exists('code', $donnees)) {
            $codeFourni = is_string($donnees['code']) ? strtolower(trim($donnees['code'])) : '';
            if ($codeFourni !== $existant['code']) {
                throw new RuntimeException('Le code d\'un attribut est immuable après sa création.', 422);
            }
        }

        if (array_key_exists('type', $donnees)) {
            $nouveauType = $this->validerTypeAttribut($donnees['type']);
            if ($nouveauType !== $existant['type']) {
                if ($this->searchUtils->countAttributValues($existant['id']) > 0) {
                    throw new RuntimeException(
                        'Le type est immuable car des annonces utilisent déjà ce champ.',
                        409
                    );
                }
                $updates['type'] = $nouveauType;
            }
        }

        $typeFinal = $updates['type'] ?? $existant['type'];

        if (array_key_exists('options', $donnees) || isset($updates['type'])) {
            $optionsBrutes = array_key_exists('options', $donnees)
                ? $donnees['options']
                : (!empty($existant['options']) ? json_decode($existant['options'], true) : null);

            $options = $this->validerOptionsAttribut($optionsBrutes, $typeFinal);
            $updates['options'] = $options !== null ? json_encode($options, JSON_UNESCAPED_UNICODE) : null;
        }

        if (array_key_exists('libelle', $donnees)) {
            $updates['libelle'] = $this->validerLibelleAttribut($donnees['libelle']);
        }

        if (array_key_exists('unite', $donnees)) {
            $updates['unite'] = $this->validerTexteOptionnel($donnees['unite'], 'unite', 20);
        }

        if (array_key_exists('obligatoire', $donnees)) {
            $updates['obligatoire'] = $this->validerBooleen($donnees['obligatoire'], 'obligatoire') ? 1 : 0;
        }

        if (array_key_exists('filtrable', $donnees)) {
            $updates['filtrable'] = $this->validerBooleen($donnees['filtrable'], 'filtrable') ? 1 : 0;
        }

        if (array_key_exists('public', $donnees)) {
            $updates['public'] = $this->validerBooleen($donnees['public'], 'public') ? 1 : 0;
        }

        if (array_key_exists('sensible', $donnees)) {
            $updates['sensible'] = $this->validerBooleen($donnees['sensible'], 'sensible') ? 1 : 0;
        }

        if (array_key_exists('regles', $donnees)) {
            $regles = $this->validerReglesAttribut($donnees['regles']);
            $updates['regles'] = $regles !== null ? json_encode($regles, JSON_UNESCAPED_UNICODE) : null;
        }

        if (array_key_exists('ordre', $donnees) && $donnees['ordre'] !== null && $donnees['ordre'] !== '') {
            $updates['ordre'] = $this->validerEntierBorne($donnees['ordre'], 'ordre', 0, 32767);
        }

        if ($updates !== []) {
            $this->actionUtils->updateAttributById($existant['id'], $updates);
        }

        $modifie = $this->searchUtils->findAttributById($existant['id']);

        return Categorie::formaterAttribut($modifie ?? $existant);
    }

    /**
     * Réordonne les attributs d'une catégorie dans une transaction.
     *
     * @param array<int, mixed> $ids
     */
    public function reordonnerAttributs(string $categorieId, array $ids): void
    {
        $categorie = $this->requireCategorie($categorieId);

        if ($ids === []) {
            throw new InvalidArgumentException('La liste des identifiants d\'attributs ne peut pas être vide.', 422);
        }

        $normalises = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !StringUtils::isUuid(trim($id))) {
                throw new InvalidArgumentException('Chaque identifiant d\'attribut doit être un UUID valide.', 422);
            }
            $normalises[] = trim($id);
        }

        if (count(array_unique($normalises)) !== count($normalises)) {
            throw new InvalidArgumentException('La liste contient des identifiants en double.', 422);
        }

        if ($this->searchUtils->countExistingAttributsByIds($categorie['id'], $normalises) !== count($normalises)) {
            throw new RuntimeException('Un ou plusieurs attributs sont introuvables dans cette catégorie.', 404);
        }

        $this->actionUtils->reorderAttributs($categorie['id'], $normalises);
    }

    /**
     * Supprime un attribut, sauf si des annonces ont déjà une valeur pour ce champ.
     */
    public function supprimerAttribut(string $id): void
    {
        $attribut = $this->requireAttribut($id);

        if ($this->searchUtils->countAttributValues($attribut['id']) > 0) {
            throw new RuntimeException(
                'Impossible de supprimer cet attribut : des annonces ont déjà une valeur pour ce champ.',
                409
            );
        }

        $this->actionUtils->deleteAttributById($attribut['id']);
    }

    // =====================================================================
    //  HELPERS DE VALIDATION
    // =====================================================================

    /**
     * @return array<string, mixed>
     */
    private function requireCategorie(string $id): array
    {
        $id = trim($id);
        if (!StringUtils::isUuid($id)) {
            throw new InvalidArgumentException('Identifiant de catégorie invalide.', 422);
        }

        $categorie = $this->searchUtils->findById($id);
        if ($categorie === null) {
            throw new RuntimeException('Catégorie introuvable.', 404);
        }

        return $categorie;
    }

    private function validerNom(mixed $nom): string
    {
        if (!is_string($nom)) {
            throw new InvalidArgumentException('Le nom de la catégorie est requis.', 422);
        }

        $nom = trim($nom);
        $len = mb_strlen($nom, 'UTF-8');
        if ($len < 2 || $len > 100) {
            throw new InvalidArgumentException('Le nom doit contenir entre 2 et 100 caractères.', 422);
        }

        return $nom;
    }

    private function validerTexteOptionnel(mixed $valeur, string $champ, int $max): ?string
    {
        if ($valeur === null) {
            return null;
        }
        if (!is_string($valeur)) {
            throw new InvalidArgumentException("Le champ {$champ} doit être une chaîne de caractères.", 422);
        }

        $valeur = trim($valeur);
        if ($valeur === '') {
            return null;
        }
        if (mb_strlen($valeur, 'UTF-8') > $max) {
            throw new InvalidArgumentException("Le champ {$champ} ne doit pas dépasser {$max} caractères.", 422);
        }

        return $valeur;
    }

    private function validerEtVerifierParent(mixed $rawParentId, ?string $currentId = null): ?string
    {
        if ($rawParentId === null || $rawParentId === '') {
            return null;
        }

        if (!is_string($rawParentId) || !StringUtils::isUuid(trim($rawParentId))) {
            throw new InvalidArgumentException('L\'identifiant du parent doit être un UUID valide.', 422);
        }

        $parentId = trim($rawParentId);
        if ($currentId !== null && $parentId === $currentId) {
            throw new InvalidArgumentException('Une catégorie ne peut pas être son propre parent.', 422);
        }

        $parent = $this->searchUtils->findById($parentId);
        if ($parent === null) {
            throw new RuntimeException('La catégorie parente est introuvable.', 404);
        }

        // Protection contre les cycles hiérarchiques lors d'une modification.
        if ($currentId !== null) {
            $cursor = $parent;
            $visites = [$parentId => true];
            while (!empty($cursor['parent_id'])) {
                $ancetreId = (string) $cursor['parent_id'];
                if ($ancetreId === $currentId) {
                    throw new InvalidArgumentException('Référence circulaire détectée dans la hiérarchie.', 422);
                }
                if (isset($visites[$ancetreId])) {
                    break;
                }
                $visites[$ancetreId] = true;
                $cursor = $this->searchUtils->findById($ancetreId);
                if ($cursor === null) {
                    break;
                }
            }
        }

        return $parentId;
    }

    private function validerCommissionTaux(mixed $valeur): ?float
    {
        if ($valeur === null || $valeur === '') {
            return null;
        }
        if (!is_numeric($valeur)) {
            throw new InvalidArgumentException('commission_taux doit être un nombre valide.', 422);
        }

        $taux = round((float) $valeur, 2);
        if ($taux < 0 || $taux > 100) {
            throw new InvalidArgumentException('commission_taux doit être compris entre 0 et 100.', 422);
        }

        return $taux;
    }

    private function validerCommissionMinimum(mixed $valeur): ?int
    {
        if ($valeur === null || $valeur === '') {
            return null;
        }
        if (filter_var($valeur, FILTER_VALIDATE_INT) === false || (int) $valeur < 0) {
            throw new InvalidArgumentException('commission_minimum doit être un entier positif ou nul.', 422);
        }

        return (int) $valeur;
    }

    private function validerEntierBorne(mixed $valeur, string $champ, int $min, int $max): int
    {
        if (filter_var($valeur, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException("{$champ} doit être un entier.", 422);
        }

        $int = (int) $valeur;
        if ($int < $min || $int > $max) {
            throw new InvalidArgumentException("{$champ} doit être compris entre {$min} et {$max}.", 422);
        }

        return $int;
    }

    private function validerBooleen(mixed $valeur, string $champ): bool
    {
        if (is_bool($valeur)) {
            return $valeur;
        }
        if ($valeur === 0 || $valeur === 1 || $valeur === '0' || $valeur === '1') {
            return (bool) $valeur;
        }

        $parsed = filter_var($valeur, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new InvalidArgumentException("{$champ} doit être un booléen.", 422);
        }

        return $parsed;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireAttribut(string $id): array
    {
        $id = trim($id);
        if (!StringUtils::isUuid($id)) {
            throw new InvalidArgumentException('Identifiant d\'attribut invalide.', 422);
        }

        $attribut = $this->searchUtils->findAttributById($id);
        if ($attribut === null) {
            throw new RuntimeException('Attribut introuvable.', 404);
        }

        return $attribut;
    }

    private function validerCodeAttribut(mixed $code): string
    {
        if (!is_string($code)) {
            throw new InvalidArgumentException('Le code de l\'attribut est requis.', 422);
        }

        $code = strtolower(trim($code));
        if (preg_match('/^[a-z][a-z0-9_]{0,59}$/', $code) !== 1) {
            throw new InvalidArgumentException(
                'Le code doit commencer par une lettre et ne contenir que des lettres minuscules, chiffres ou underscores (60 caractères max).',
                422
            );
        }

        return $code;
    }

    private function validerLibelleAttribut(mixed $libelle): string
    {
        if (!is_string($libelle)) {
            throw new InvalidArgumentException('Le libellé de l\'attribut est requis.', 422);
        }

        $libelle = trim($libelle);
        $len = mb_strlen($libelle, 'UTF-8');
        if ($len < 1 || $len > 100) {
            throw new InvalidArgumentException('Le libellé doit contenir entre 1 et 100 caractères.', 422);
        }

        return $libelle;
    }

    private function validerTypeAttribut(mixed $type): string
    {
        if (!is_string($type)) {
            throw new InvalidArgumentException('Le type de l\'attribut est invalide.', 422);
        }

        $type = strtoupper(trim($type));
        if (!in_array($type, self::TYPES_ATTRIBUT, true)) {
            throw new InvalidArgumentException(
                'Type d\'attribut invalide. Valeurs autorisées : ' . implode(', ', self::TYPES_ATTRIBUT) . '.',
                422
            );
        }

        return $type;
    }

    /**
     * @return string[]|null
     */
    private function validerOptionsAttribut(mixed $options, string $type): ?array
    {
        if ($type !== 'LISTE') {
            if ($options !== null && $options !== []) {
                throw new InvalidArgumentException('Les options ne sont autorisées que pour un attribut de type LISTE.', 422);
            }
            return null;
        }

        if (!is_array($options) || $options === []) {
            throw new InvalidArgumentException('Un attribut de type LISTE doit définir au moins une option.', 422);
        }

        $nettoyees = [];
        foreach ($options as $option) {
            if (!is_scalar($option)) {
                throw new InvalidArgumentException('Chaque option doit être une valeur texte.', 422);
            }
            $val = trim((string) $option);
            if ($val === '') {
                throw new InvalidArgumentException('Les options ne peuvent pas contenir de valeur vide.', 422);
            }
            $nettoyees[] = $val;
        }

        return array_values(array_unique($nettoyees));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validerReglesAttribut(mixed $regles): ?array
    {
        if ($regles === null || $regles === []) {
            return null;
        }

        if (!is_array($regles)) {
            throw new InvalidArgumentException('Les règles de validation doivent être un objet JSON.', 422);
        }

        return $regles;
    }
}
