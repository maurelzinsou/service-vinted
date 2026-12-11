<?php

namespace Vinted\Controllers;

use Throwable;
use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Services\Annonce\ActionService;
use Vinted\Services\Annonce\ImageService;
use Vinted\Services\Annonce\LectureService;
use Vinted\Services\Annonce\VideoService;
use Vinted\Utils\Models\Audit;

class AnnonceController
{
    private LectureService $lectureService;
    private ActionService $actionService;
    private ImageService $imageService;
    private VideoService $videoService;

    public function __construct(
        ?LectureService $lectureService = null,
        ?ActionService $actionService = null,
        ?ImageService $imageService = null,
        ?VideoService $videoService = null
    ) {
        $this->lectureService = $lectureService ?? new LectureService();
        $this->actionService  = $actionService ?? new ActionService();
        $this->imageService   = $imageService ?? new ImageService();
        $this->videoService   = $videoService ?? new VideoService();
    }

    /**
     * POST /annonces — Crée un brouillon d'annonce.
     */
    public function creer(Request $request): void
    {
        try {
            $userId = $this->requireAuthenticatedUserId($request);
            $result = $this->actionService->creerBrouillon($userId, $request->body ?? []);

            Audit::record([
                'action'         => 'Création d\'un brouillon d\'annonce : ' . ($result['titre'] ?? ''),
                'type'           => 'CREATION',
                'utilisateur_id' => $userId,
                'detail'         => ['annonce_id' => $result['id'] ?? null],
            ], $request);

            Response::success($result, 'Brouillon d\'annonce créé', 201);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PUT /annonces/{id} — Modifie une annonce (brouillon, refusée, en attente ou publiée).
     */
    public function modifier(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $result    = $this->actionService->modifier($userId, $annonceId, $request->body ?? []);

            Audit::record([
                'action'         => 'Modification d\'une annonce : ' . ($result['titre'] ?? ''),
                'type'           => 'UPDATE',
                'utilisateur_id' => $userId,
                'detail'         => [
                    'annonce_id' => $result['id'] ?? $annonceId,
                    'statut'     => $result['statut'] ?? null,
                ],
            ], $request);

            Response::success($result, 'Annonce mise à jour', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /annonces/{id}/soumettre — Soumet une annonce (brouillon ou refusée) pour publication/modération.
     */
    public function soumettre(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $result    = $this->actionService->soumettre($userId, $annonceId);

            Audit::record([
                'action'         => 'Soumission d\'une annonce : ' . ($result['titre'] ?? ''),
                'type'           => 'UPDATE',
                'utilisateur_id' => $userId,
                'detail'         => [
                    'annonce_id' => $result['id'] ?? $annonceId,
                    'statut'     => $result['statut'] ?? null,
                ],
            ], $request);

            Response::success($result, 'Annonce soumise avec succès', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /mes-annonces — Liste paginée des annonces de l'utilisateur connecté.
     */
    public function mesAnnonces(Request $request): void
    {
        try {
            $userId = $this->requireAuthenticatedUserId($request);
            $result = $this->lectureService->mesAnnonces($userId, $request->query ?? []);
            Response::success($result, 'Mes annonces récupérées', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /mes-annonces/{id} — Fiche complète d'une annonce appartenant à l'utilisateur connecté.
     */
    public function monAnnonceDetail(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $result    = $this->lectureService->monAnnonceDetail($userId, $annonceId);
            Response::success($result, 'Détail de l\'annonce récupéré', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /annonces/{id}/images — Envoie une photo (détail + miniature WebP).
     */
    public function ajouterImage(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $file      = $request->file('image') ?? $request->file('photo') ?? $request->file('fichier');

            if ($file === null) {
                Response::error('Aucune image n\'a été envoyée (champ image attendu).', 422);
            }

            $result = $this->imageService->ajouter($userId, $annonceId, $file);
            Response::success($result, 'Photo ajoutée', 201);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * PUT /annonces/{id}/images/ordre — Réordonne les photos d'une annonce.
     */
    public function reordonnerImages(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $ids       = $request->input('ids') ?? $request->input('images') ?? [];

            if (!is_array($ids)) {
                Response::error('La liste ordonnée des identifiants est invalide.', 422);
            }

            $result = $this->imageService->reordonner($userId, $annonceId, $ids);
            Response::success($result, 'Ordre des photos mis à jour', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * DELETE /annonces/{id}/images/{imageId} — Supprime une photo.
     */
    public function supprimerImage(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $imageId   = (string) ($request->params['imageId'] ?? '');

            $this->imageService->supprimer($userId, $annonceId, $imageId);
            Response::success(null, 'Photo supprimée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /annonces/{id}/video/autorisation — Temps 1 : autorise l'upload direct vers R2.
     */
    public function autoriserVideo(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $result    = $this->videoService->autoriser($userId, $annonceId, $request->body ?? []);
            Response::success($result, 'Autorisation d\'envoi vidéo accordée', 201);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /annonces/{id}/video/{videoId}/apercu — Temps 3 : enregistre l'image d'aperçu WebP.
     */
    public function apercuVideo(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $videoId   = (string) ($request->params['videoId'] ?? '');
            $file      = $request->file('apercu') ?? $request->file('image') ?? $request->file('fichier');

            if ($file === null) {
                Response::error('Aucune image d\'aperçu n\'a été envoyée.', 422);
            }

            $result = $this->videoService->apercu($userId, $annonceId, $videoId, $file);
            Response::success($result, 'Aperçu vidéo enregistré', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /annonces/{id}/video/{videoId}/confirmer — Temps 4 : valide le MP4 uploadé sur R2.
     */
    public function confirmerVideo(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $videoId   = (string) ($request->params['videoId'] ?? '');

            $result = $this->videoService->confirmer($userId, $annonceId, $videoId);
            Response::success($result, 'Vidéo confirmée et soumise pour modération', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * DELETE /annonces/{id}/video/{videoId} — Supprime la vidéo et son aperçu.
     */
    public function supprimerVideo(Request $request): void
    {
        try {
            $userId    = $this->requireAuthenticatedUserId($request);
            $annonceId = (string) ($request->params['id'] ?? '');
            $videoId   = (string) ($request->params['videoId'] ?? '');

            $this->videoService->supprimer($userId, $annonceId, $videoId);
            Response::success(null, 'Vidéo supprimée', 200);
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
            log_error('[AnnonceController] Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            Response::error('Une erreur interne est survenue.', 500);
        }

        Response::error($e->getMessage(), $status);
    }
}
