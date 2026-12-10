<?php

namespace Vinted\Services\Catalogue\Categories;

use InvalidArgumentException;
use RuntimeException;
use Vinted\Utils\Models\Categorie;
use Vinted\Utils\Module\ArbreUtils;
use Vinted\Utils\Module\Categories\SearchUtils;
use Vinted\Utils\StringUtils;

class LectureService
{
    private SearchUtils $searchUtils;

    public function __construct(?SearchUtils $searchUtils = null)
    {
        $this->searchUtils = $searchUtils ?? new SearchUtils();
    }

    /**
     * Retourne l'arbre des catégories actives, triées par ordre.
     *
     * @return array<int, array<string, mixed>>
     */
    public function arbrePublic(): array
    {
        $lignes = $this->searchUtils->findAllActive();
        $formatees = array_map([Categorie::class, 'formaterPourPublic'], $lignes);

        return ArbreUtils::construire($formatees);
    }

    /**
     * Retourne le détail d'une catégorie active (règles + attributs ordonnés).
     * Lève 404 si la catégorie est absente, inactive ou supprimée.
     *
     * @return array<string, mixed>
     */
    public function detailPublic(string $slug): array
    {
        $slug = trim($slug);
        if ($slug === '') {
            throw new InvalidArgumentException('Slug de catégorie invalide.', 422);
        }

        $categorie = $this->searchUtils->findActiveBySlug($slug);
        if ($categorie === null) {
            throw new RuntimeException('Catégorie introuvable.', 404);
        }

        $attributs = array_map(
            [Categorie::class, 'formaterAttribut'],
            $this->searchUtils->findAttributsByCategorieId($categorie['id'])
        );

        $detail = Categorie::formaterPourPublic($categorie);
        $detail['attributs'] = $attributs;

        return $detail;
    }

    /**
     * Retourne la liste complète des catégories (actives et inactives) avec compteurs
     * d'annonces et d'attributs. Filtres acceptés : `actif`, `parent_id`.
     *
     * @param array<string, mixed> $filtres
     * @return array<int, array<string, mixed>>
     */
    public function listerAdmin(array $filtres = []): array
    {
        $normalises = [];

        if (array_key_exists('actif', $filtres) && $filtres['actif'] !== '' && $filtres['actif'] !== null) {
            $actif = filter_var($filtres['actif'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($actif === null) {
                throw new InvalidArgumentException('Le filtre actif doit être un booléen.', 422);
            }
            $normalises['actif'] = $actif;
        }

        if (array_key_exists('parent_id', $filtres)) {
            $rawParent = $filtres['parent_id'];
            $normalises['has_parent_filter'] = true;

            if ($rawParent === null || $rawParent === '' || $rawParent === 'null') {
                $normalises['parent_id'] = null;
            } elseif (is_string($rawParent) && StringUtils::isUuid(trim($rawParent))) {
                $normalises['parent_id'] = trim($rawParent);
            } else {
                throw new InvalidArgumentException('Le filtre parent_id doit être un UUID valide ou null.', 422);
            }
        }

        $lignes = $this->searchUtils->listAdmin($normalises);

        return array_map([Categorie::class, 'formaterPourAdmin'], $lignes);
    }

    /**
     * Retourne le détail complet d'une catégorie pour l'administration :
     * informations, commission (propre et effective), attributs et statistiques.
     *
     * @return array<string, mixed>
     */
    public function detailAdmin(string $id): array
    {
        $id = trim($id);
        if (!StringUtils::isUuid($id)) {
            throw new InvalidArgumentException('Identifiant de catégorie invalide.', 422);
        }

        $categorie = $this->searchUtils->findById($id);
        if ($categorie === null) {
            throw new RuntimeException('Catégorie introuvable.', 404);
        }

        $attributs = array_map(
            [Categorie::class, 'formaterAttribut'],
            $this->searchUtils->findAttributsByCategorieId($id)
        );
        $stats = $this->searchUtils->getAdminStats($id);
        $globale = $this->searchUtils->getCommissionGlobale();

        $detail = Categorie::formaterPourAdmin($categorie);
        $detail['commission'] = [
            'taux'             => $detail['commission_taux'],
            'minimum'          => $detail['commission_minimum'],
            'taux_effectif'    => $detail['commission_taux'] ?? $globale['taux'],
            'minimum_effectif' => $detail['commission_minimum'] ?? $globale['minimum'],
        ];
        $detail['attributs'] = $attributs;
        $detail['statistiques'] = $stats;

        return $detail;
    }

    /**
     * Retourne la liste ordonnée des champs dynamiques (attributs) d'une catégorie.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listerAttributs(string $categorieId): array
    {
        $categorieId = trim($categorieId);
        if (!StringUtils::isUuid($categorieId)) {
            throw new InvalidArgumentException('Identifiant de catégorie invalide.', 422);
        }

        if ($this->searchUtils->findById($categorieId) === null) {
            throw new RuntimeException('Catégorie introuvable.', 404);
        }

        return array_map(
            [Categorie::class, 'formaterAttribut'],
            $this->searchUtils->findAttributsByCategorieId($categorieId)
        );
    }
}
