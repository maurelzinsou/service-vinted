<?php

namespace Vinted\Controllers;

use Throwable;
use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Services\Annonce\ModerationService;

class ModerationController
{
    private ModerationService $moderationService;

    public function __construct(?ModerationService $moderationService = null)
    {
        $this->moderationService = $moderationService ?? new ModerationService();
    }

    /**
     * GET /admin/moderation/compteurs
     */
    public function compteurs(Request $request): void
    {
        try {
            $result = $this->moderationService->compteurs();
            Response::success($result, 'Compteurs de modération récupérés', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/moderation/motifs
     */
    public function motifs(Request $request): void
    {
        try {
            $result = $this->moderationService->motifs();
            Response::success($result, 'Motifs de refus récupérés', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/moderation/annonces
     */
    public function listerAnnonces(Request $request): void
    {
        try {
            $result = $this->moderationService->listerAnnonces($request->query ?? []);
            Response::success($result, 'File de modération des annonces', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/moderation/annonces/{id}
     */
    public function detailAnnonce(Request $request): void
    {
        try {
            $id     = (string) ($request->params['id'] ?? '');
            $result = $this->moderationService->detailAnnonce($id);
            Response::success($result, 'Dossier complet de l\'annonce', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/moderation/annonces/{id}/valider
     */
    public function validerAnnonce(Request $request): void
    {
        try {
            $moderateurId = $this->requireAuthenticatedUserId($request);
            $id           = (string) ($request->params['id'] ?? '');
            $modifieLe    = (string) ($request->input('modifie_le', ''));

            if (trim($modifieLe) === '') {
                Response::error('Le champ modifie_le est requis pour valider l\'annonce.', 422);
            }

            $result = $this->moderationService->validerAnnonce($id, $moderateurId, $modifieLe, $request);
            Response::success($result, 'Annonce validée et publiée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/moderation/annonces/{id}/refuser
     */
    public function refuserAnnonce(Request $request): void
    {
        try {
            $moderateurId = $this->requireAuthenticatedUserId($request);
            $id           = (string) ($request->params['id'] ?? '');
            $result       = $this->moderationService->refuserAnnonce($id, $moderateurId, $request->body ?? [], $request);
            Response::success($result, 'Annonce refusée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/moderation/annonces/{id}/retirer
     */
    public function retirerAnnonce(Request $request): void
    {
        try {
            $moderateurId = $this->requireAuthenticatedUserId($request);
            $id           = (string) ($request->params['id'] ?? '');
            $result       = $this->moderationService->retirerAnnonce($id, $moderateurId, $request->body ?? [], $request);
            Response::success($result, 'Annonce retirée de la publication', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/moderation/videos
     */
    public function listerVideos(Request $request): void
    {
        try {
            $result = $this->moderationService->listerVideos($request->query ?? []);
            Response::success($result, 'File de modération des vidéos', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/moderation/videos/{id}
     */
    public function detailVideo(Request $request): void
    {
        try {
            $id     = (string) ($request->params['id'] ?? '');
            $result = $this->moderationService->detailVideo($id);
            Response::success($result, 'Détail de la vidéo', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/moderation/videos/{id}/valider
     */
    public function validerVideo(Request $request): void
    {
        try {
            $moderateurId = $this->requireAuthenticatedUserId($request);
            $id           = (string) ($request->params['id'] ?? '');
            $result       = $this->moderationService->validerVideo($id, $moderateurId, $request);
            Response::success($result, 'Vidéo validée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/moderation/videos/{id}/refuser
     */
    public function refuserVideo(Request $request): void
    {
        try {
            $moderateurId = $this->requireAuthenticatedUserId($request);
            $id           = (string) ($request->params['id'] ?? '');
            $result       = $this->moderationService->refuserVideo($id, $moderateurId, $request->body ?? [], $request);
            Response::success($result, 'Vidéo refusée', 200);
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
            log_error('[ModerationController] Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            Response::error('Une erreur interne est survenue.', 500);
        }

        Response::error($e->getMessage(), $status);
    }
}
