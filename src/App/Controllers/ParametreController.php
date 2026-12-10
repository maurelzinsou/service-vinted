<?php

namespace Vinted\Controllers;

use Throwable;
use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Services\ParametreService;

class ParametreController
{
    private ParametreService $parametreService;

    public function __construct(?ParametreService $parametreService = null)
    {
        $this->parametreService = $parametreService ?? new ParametreService();
    }

    /**
     * GET /parametres/publics — Paramètres publics utiles au frontend.
     */
    public function publics(Request $request): void
    {
        try {
            $result = $this->parametreService->publics();
            Response::success($result, 'Paramètres publics récupérés', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/parametres — Tous les paramètres regroupés par type.
     */
    public function listerAdmin(Request $request): void
    {
        try {
            $result = $this->parametreService->listerAdmin();
            Response::success($result, 'Paramètres récupérés', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/parametres/{cle} — Détail d'un paramètre.
     */
    public function detailAdmin(Request $request): void
    {
        try {
            $cle = (string) ($request->params['cle'] ?? '');
            $result = $this->parametreService->detailAdmin($cle);
            Response::success($result, 'Détail du paramètre', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PUT /admin/parametres/{cle} — Modifie la valeur d'un paramètre et archive l'ancienne valeur.
     */
    public function modifier(Request $request): void
    {
        try {
            $cle = (string) ($request->params['cle'] ?? '');
            $adminId = $this->requireAuthenticatedUserId($request);
            $body = $request->body ?? [];

            if (!array_key_exists('valeur', $body)) {
                Response::error('Le champ valeur est requis.', 422);
            }

            $result = $this->parametreService->modifier($cle, $body['valeur'], $adminId, $request);
            Response::success($result, 'Paramètre mis à jour', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PUT /admin/parametres — Modifie plusieurs paramètres d'un coup (tout ou rien).
     */
    public function modifierPlusieurs(Request $request): void
    {
        try {
            $adminId = $this->requireAuthenticatedUserId($request);
            $result = $this->parametreService->modifierPlusieurs($request->body ?? [], $adminId, $request);
            Response::success($result, 'Paramètres mis à jour', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/parametres/{cle}/historique — Historique non paginé des modifications d'un paramètre.
     */
    public function historique(Request $request): void
    {
        try {
            $cle = (string) ($request->params['cle'] ?? '');
            $result = $this->parametreService->historique($cle);
            Response::success($result, 'Historique du paramètre récupéré', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    private function requireAuthenticatedUserId(Request $request): string
    {
        $userId = $request->user['user_id'] ?? null;
        if (!is_string($userId) || trim($userId) === '') {
            Response::error('Authentification requise.', 401);
        }

        return $userId;
    }

    /**
     * @return never
     */
    private function handleException(Throwable $e): void
    {
        $code = $e->getCode();
        $status = is_int($code) && $code >= 400 && $code < 600 ? $code : 500;

        if ($status >= 500) {
            log_error('[ParametreController] Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            Response::error('Une erreur interne est survenue.', 500);
        }

        Response::error($e->getMessage(), $status);
    }
}
