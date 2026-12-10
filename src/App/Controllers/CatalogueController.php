<?php

namespace Vinted\Controllers;

use Throwable;
use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Services\Catalogue\Categories\ActionService;
use Vinted\Services\Catalogue\Categories\LectureService;
use Vinted\Utils\Models\Audit;

class CatalogueController
{
    private LectureService $lectureService;
    private ActionService $actionService;

    public function __construct(
        ?LectureService $lectureService = null,
        ?ActionService $actionService = null
    ) {
        $this->lectureService = $lectureService ?? new LectureService();
        $this->actionService  = $actionService ?? new ActionService();
    }

    // =====================================================================
    //  PUBLIC : CATÉGORIES
    // =====================================================================

    /**
     * GET /categories — Arbre des catégories actives triées par ordre.
     */
    public function arbrePublic(Request $request): void
    {
        try {
            $arbre = $this->lectureService->arbrePublic();
            Response::success(['categories' => $arbre], 'Liste des catégories', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /categories/{slug} — Détail d'une catégorie active (règles et attributs ordonnés).
     */
    public function detailPublic(Request $request): void
    {
        try {
            $slug = (string) ($request->params['slug'] ?? '');
            $detail = $this->lectureService->detailPublic($slug);

            Response::success(['categorie' => $detail], 'Détail de la catégorie', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    // =====================================================================
    //  ADMIN : CATÉGORIES
    // =====================================================================

    /**
     * GET /admin/categories — Liste complète avec compteurs (filtres : actif, parent_id).
     */
    public function listerAdmin(Request $request): void
    {
        try {
            $categories = $this->lectureService->listerAdmin($request->query);
            Response::success(['categories' => $categories], 'Liste des catégories', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/categories/{id} — Détail complet d'une catégorie (attributs, commission, stats).
     */
    public function detailAdmin(Request $request): void
    {
        try {
            $id = (string) ($request->params['id'] ?? '');
            $detail = $this->lectureService->detailAdmin($id);

            Response::success(['categorie' => $detail], 'Détail de la catégorie', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/categories — Crée une catégorie.
     */
    public function creer(Request $request): void
    {
        try {
            $categorie = $this->actionService->creer($request->body ?? []);

            Audit::record([
                'action' => 'Création de la catégorie : ' . $categorie['nom'],
                'type'   => 'CREATION',
                'detail' => ['categorie_id' => $categorie['id'], 'slug' => $categorie['slug']],
            ], $request);

            Response::success(['categorie' => $categorie], 'Catégorie créée avec succès', 201);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PUT /admin/categories/{id} — Modifie les informations et règles d'une catégorie.
     */
    public function modifier(Request $request): void
    {
        try {
            $id = (string) ($request->params['id'] ?? '');
            $donnees = $request->body ?? [];
            $categorie = $this->actionService->modifier($id, $donnees);

            Audit::record([
                'action' => 'Modification de la catégorie : ' . $categorie['nom'],
                'type'   => 'UPDATE',
                'detail' => ['categorie_id' => $categorie['id'], 'champs' => array_keys($donnees)],
            ], $request);

            Response::success(['categorie' => $categorie], 'Catégorie mise à jour', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PATCH /admin/categories/{id}/statut — Active ou désactive une catégorie.
     */
    public function changerStatut(Request $request): void
    {
        try {
            $id = (string) ($request->params['id'] ?? '');
            $rawActif = $request->input('actif');
            $actif = $this->parseRequiredBool($rawActif, 'actif');

            $this->actionService->changerStatut($id, $actif);

            Audit::record([
                'action' => $actif ? 'Activation de catégorie' : 'Désactivation de catégorie',
                'type'   => 'UPDATE',
                'detail' => ['categorie_id' => $id, 'actif' => $actif],
            ], $request);

            Response::success(
                ['id' => $id, 'actif' => $actif],
                $actif ? 'Catégorie activée' : 'Catégorie désactivée',
                200
            );
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PUT /admin/categories/ordre — Réorganise l'ordre d'affichage des catégories.
     */
    public function reordonner(Request $request): void
    {
        try {
            $ids = $request->input('ids');
            if (!is_array($ids)) {
                Response::error('Le champ ids doit être un tableau d\'identifiants.', 422);
            }

            $this->actionService->reordonner($ids);

            Audit::record([
                'action' => 'Réorganisation de l\'ordre des catégories',
                'type'   => 'UPDATE',
                'detail' => ['ids' => $ids],
            ], $request);

            Response::success(null, 'Ordre des catégories mis à jour', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * DELETE /admin/categories/{id} — Suppression logique d'une catégorie.
     */
    public function supprimer(Request $request): void
    {
        try {
            $id = (string) ($request->params['id'] ?? '');
            $this->actionService->supprimer($id);

            Audit::record([
                'action' => 'Suppression de catégorie',
                'type'   => 'DELETE',
                'detail' => ['categorie_id' => $id],
            ], $request);

            Response::success(null, 'Catégorie supprimée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    // =====================================================================
    //  ADMIN : ATTRIBUTS DE CATÉGORIE
    // =====================================================================

    /**
     * GET /admin/categories/{id}/attributs — Liste ordonnée des champs d'une catégorie.
     */
    public function listerAttributs(Request $request): void
    {
        try {
            $categorieId = (string) ($request->params['id'] ?? '');
            $attributs = $this->lectureService->listerAttributs($categorieId);

            Response::success(['attributs' => $attributs], 'Liste des attributs', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/categories/{id}/attributs — Ajoute un champ dynamique à une catégorie.
     */
    public function creerAttribut(Request $request): void
    {
        try {
            $categorieId = (string) ($request->params['id'] ?? '');
            $attribut = $this->actionService->creerAttribut($categorieId, $request->body ?? []);

            Audit::record([
                'action' => 'Ajout de l\'attribut : ' . $attribut['code'],
                'type'   => 'CREATION',
                'detail' => ['categorie_id' => $categorieId, 'attribut_id' => $attribut['id'], 'code' => $attribut['code']],
            ], $request);

            Response::success(['attribut' => $attribut], 'Attribut ajouté avec succès', 201);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PUT /admin/categories/{id}/attributs/ordre — Réordonne les attributs d'une catégorie.
     */
    public function reordonnerAttributs(Request $request): void
    {
        try {
            $categorieId = (string) ($request->params['id'] ?? '');
            $ids = $request->input('ids');
            if (!is_array($ids)) {
                Response::error('Le champ ids doit être un tableau d\'identifiants.', 422);
            }

            $this->actionService->reordonnerAttributs($categorieId, $ids);

            Audit::record([
                'action' => 'Réorganisation des attributs d\'une catégorie',
                'type'   => 'UPDATE',
                'detail' => ['categorie_id' => $categorieId, 'ids' => $ids],
            ], $request);

            Response::success(null, 'Ordre des attributs mis à jour', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PUT /admin/attributs/{id} — Modifie un attribut existant.
     */
    public function modifierAttribut(Request $request): void
    {
        try {
            $id = (string) ($request->params['id'] ?? '');
            $donnees = $request->body ?? [];
            $attribut = $this->actionService->modifierAttribut($id, $donnees);

            Audit::record([
                'action' => 'Modification de l\'attribut : ' . $attribut['code'],
                'type'   => 'UPDATE',
                'detail' => ['attribut_id' => $attribut['id'], 'champs' => array_keys($donnees)],
            ], $request);

            Response::success(['attribut' => $attribut], 'Attribut mis à jour', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * DELETE /admin/attributs/{id} — Supprime un attribut inutilisé.
     */
    public function supprimerAttribut(Request $request): void
    {
        try {
            $id = (string) ($request->params['id'] ?? '');
            $this->actionService->supprimerAttribut($id);

            Audit::record([
                'action' => 'Suppression d\'attribut',
                'type'   => 'DELETE',
                'detail' => ['attribut_id' => $id],
            ], $request);

            Response::success(null, 'Attribut supprimé', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    // =====================================================================
    //  INTERNE
    // =====================================================================

    private function parseRequiredBool(mixed $value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1 || $value === '0' || $value === '1') {
            return (bool) $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            Response::error("Le champ {$field} doit être un booléen.", 422);
        }

        return $parsed;
    }

    /**
     * @return never
     */
    private function handleException(Throwable $e): void
    {
        $code = $e->getCode();
        $status = is_int($code) && $code >= 400 && $code < 600 ? $code : 500;

        if ($status >= 500) {
            log_error('[CatalogueController] Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            Response::error('Une erreur interne est survenue.', 500);
        }

        Response::error($e->getMessage(), $status);
    }
}
