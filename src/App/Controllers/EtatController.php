<?php

namespace Vinted\Controllers;

use Throwable;
use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Services\Annonce\EtatService;
use Vinted\Utils\Models\Audit;

class EtatController
{
    private EtatService $etatService;

    public function __construct(?EtatService $etatService = null)
    {
        $this->etatService = $etatService ?? new EtatService();
    }

    /**
     * POST /annonces/{id}/pause — Met une annonce publiée en pause.
     */
    public function pause(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $result    = $this->etatService->pause($userId, $annonceId);

            Audit::record([
                'action'         => 'Mise en pause d\'une annonce : ' . ($result['titre'] ?? ''),
                'type'           => 'UPDATE',
                'utilisateur_id' => $userId,
                'detail'         => ['annonce_id' => $annonceId, 'statut' => 'EN_PAUSE'],
            ], $request);

            Response::success($result, 'Annonce mise en pause', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /annonces/{id}/reprendre — Reprend une annonce en pause.
     */
    public function reprendre(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $result    = $this->etatService->reprendre($userId, $annonceId);

            Audit::record([
                'action'         => 'Reprise d\'une annonce en pause : ' . ($result['titre'] ?? ''),
                'type'           => 'UPDATE',
                'utilisateur_id' => $userId,
                'detail'         => ['annonce_id' => $annonceId, 'statut' => $result['statut'] ?? 'PUBLIEE'],
            ], $request);

            Response::success($result, 'Annonce remise en ligne', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /annonces/{id}/renouveler — Renouvelle une annonce expirée.
     */
    public function renouveler(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $result    = $this->etatService->renouveler($userId, $annonceId);

            Audit::record([
                'action'         => 'Renouvellement d\'une annonce expirée : ' . ($result['titre'] ?? ''),
                'type'           => 'UPDATE',
                'utilisateur_id' => $userId,
                'detail'         => ['annonce_id' => $annonceId, 'statut' => $result['statut'] ?? null],
            ], $request);

            Response::success($result, 'Annonce renouvelée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * DELETE /annonces/{id} — Suppression logique d'une annonce.
     */
    public function supprimer(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $this->etatService->supprimer($userId, $annonceId);

            Audit::record([
                'action'         => 'Suppression logique d\'une annonce',
                'type'           => 'DELETE',
                'utilisateur_id' => $userId,
                'detail'         => ['annonce_id' => $annonceId],
            ], $request);

            Response::success(null, 'Annonce supprimée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /mes-annonces/compteurs — Compteurs d'annonces par statut pour le vendeur connecté.
     */
    public function compteurs(Request $request): void
    {
        try {
            $userId = $this->requireAuthenticatedUserId($request);
            $result = $this->etatService->compteurs($userId);
            Response::success($result, 'Compteurs d\'annonces récupérés', 200);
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
            log_error('[EtatController] Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            Response::error('Une erreur interne est survenue.', 500);
        }

        Response::error($e->getMessage(), $status);
    }
}
