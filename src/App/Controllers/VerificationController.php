<?php

namespace Vinted\Controllers;

use Throwable;
use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Services\Auth\VerificationIdentiteService;
use Vinted\Services\Auth\VerificationTelephoneService;
use Vinted\Utils\StringUtils;

class VerificationController
{
    private VerificationTelephoneService $telephoneService;
    private VerificationIdentiteService $identiteService;

    public function __construct(
        ?VerificationTelephoneService $telephoneService = null,
        ?VerificationIdentiteService $identiteService = null
    ) {
        $this->telephoneService = $telephoneService ?? new VerificationTelephoneService();
        $this->identiteService  = $identiteService ?? new VerificationIdentiteService();
    }

    // =====================================================================
    //  VÉRIFICATION TÉLÉPHONE
    // =====================================================================

    /**
     * GET /verification/telephone — Indique si le téléphone de l'utilisateur est vérifié.
     */
    public function statutTelephone(Request $request): void
    {
        try {
            $userId = $this->requireUserId($request);
            $valide = $this->telephoneService->isValide($userId);

            Response::success(['telephone_verifie' => $valide], 'Statut de vérification téléphone', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /verification/telephone/envoyer — Envoie le code OTP par SMS.
     */
    public function envoyerCodeTelephone(Request $request): void
    {
        try {
            $userId = $this->requireUserId($request);
            $telephone = $request->input('telephone', '');

            if (!is_string($telephone)) {
                Response::error('Numéro de téléphone invalide.', 422);
            }

            $result = $this->telephoneService->envoyerCode($userId, $telephone, 'sms');
            Response::success($result, 'Code de vérification envoyé par SMS', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /verification/telephone/envoyer/nouveau — Renvoie un code OTP (choix whatsapp ou sms).
     */
    public function renvoyerCodeTelephone(Request $request): void
    {
        try {
            $userId = $this->requireUserId($request);
            $telephone = $request->input('telephone', '');
            $canal = $request->input('canal', 'whatsapp');

            if (!is_string($telephone) || !is_string($canal)) {
                Response::error('Paramètres d\'envoi invalides.', 422);
            }

            $result = $this->telephoneService->envoyerCode($userId, $telephone, $canal);
            Response::success($result, 'Code de vérification envoyé', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /verification/telephone/confirmer — Valide le code OTP reçu.
     */
    public function confirmerCodeTelephone(Request $request): void
    {
        try {
            $userId = $this->requireUserId($request);
            $code = $request->input('code', '');

            if (!is_string($code)) {
                Response::error('Code de vérification invalide.', 422);
            }

            $result = $this->telephoneService->confirmerCode($userId, $code);
            Response::success($result, 'Numéro de téléphone vérifié avec succès', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    // =====================================================================
    //  VÉRIFICATION IDENTITÉ (UTILISATEUR)
    // =====================================================================

    /**
     * POST /verification/identite — Soumet le NPI et la carte CIP (multipart/form-data).
     */
    public function soumettreIdentite(Request $request): void
    {
        try {
            $userId = $this->requireUserId($request);
            $npi = $request->input('npi', '');

            if (!is_string($npi)) {
                Response::error('Numéro NPI invalide.', 422);
            }

            $fichier = $request->file('fichier')
                ?? $request->file('fichier_cip')
                ?? $request->file('cip')
                ?? [];

            $result = $this->identiteService->soumettre($userId, $npi, $fichier);
            Response::success($result, 'Demande de vérification d\'identité soumise', 201);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /verification/identite — Statut de la dernière demande de vérification d'identité.
     */
    public function statutIdentite(Request $request): void
    {
        try {
            $userId = $this->requireUserId($request);
            $result = $this->identiteService->statut($userId);

            Response::success($result, 'Statut de la vérification d\'identité', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    // =====================================================================
    //  VÉRIFICATION IDENTITÉ (ADMIN / MODÉRATEUR)
    // =====================================================================

    /**
     * GET /admin/verifications-identite — Liste paginée et filtrable par statut.
     */
    public function listerIdentites(Request $request): void
    {
        try {
            $page    = (int) ($request->query['page'] ?? 1);
            $parPage = (int) ($request->query['par_page'] ?? 20);
            $statut  = $request->query['statut'] ?? 'EN_ATTENTE';

            if (!is_string($statut)) {
                Response::error('Paramètre statut invalide.', 422);
            }

            $result = $this->identiteService->lister($page, $parPage, $statut);
            Response::success($result, 'Liste des vérifications d\'identité', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /admin/verifications-identite/{id} — Détail d'une demande avec URL signée du fichier.
     */
    public function detailIdentite(Request $request): void
    {
        try {
            $id = $this->requireRouteUuid($request);
            $result = $this->identiteService->detail($id);

            Response::success($result, 'Détail de la vérification d\'identité', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/verifications-identite/{id}/valider — Approuve la demande d'identité.
     */
    public function validerIdentite(Request $request): void
    {
        try {
            $adminId = $this->requireUserId($request);
            $id      = $this->requireRouteUuid($request);

            $result = $this->identiteService->valider($id, $adminId);
            Response::success($result, 'Vérification d\'identité approuvée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /admin/verifications-identite/{id}/rejeter — Rejette la demande avec un motif.
     */
    public function rejeterIdentite(Request $request): void
    {
        try {
            $adminId = $this->requireUserId($request);
            $id      = $this->requireRouteUuid($request);
            $motif   = $request->input('motif') ?? $request->input('motif_rejet', '');

            if (!is_string($motif)) {
                Response::error('Motif de rejet invalide.', 422);
            }

            $result = $this->identiteService->rejeter($id, $adminId, $motif);
            Response::success($result, 'Vérification d\'identité rejetée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    // =====================================================================
    //  INTERNE
    // =====================================================================

    private function requireUserId(Request $request): string
    {
        $userId = $request->user['user_id'] ?? null;
        if (!is_string($userId) || $userId === '') {
            Response::error('Utilisateur non authentifié.', 401);
        }

        return $userId;
    }

    private function requireRouteUuid(Request $request): string
    {
        $id = $request->params['id'] ?? '';
        if (!is_string($id) || !StringUtils::isUuid($id)) {
            Response::error('Identifiant de vérification invalide.', 422);
        }

        return $id;
    }

    /**
     * @return never
     */
    private function handleException(Throwable $e): void
    {
        $code = $e->getCode();
        $status = is_int($code) && $code >= 400 && $code < 600 ? $code : 500;

        if ($status >= 500) {
            log_error('[VerificationController]: error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            Response::error('Une erreur interne est survenue.', 500);
        }

        Response::error($e->getMessage(), $status);
    }
}
