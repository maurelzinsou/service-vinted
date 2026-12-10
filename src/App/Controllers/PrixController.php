<?php

namespace Vinted\Controllers;

use Throwable;
use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Services\PrixService;

class PrixController
{
    private PrixService $prixService;

    public function __construct(?PrixService $prixService = null)
    {
        $this->prixService = $prixService ?? new PrixService();
    }

    /**
     * POST /prix/simuler — Simule le calcul de commission, prix affiché et total acheteur.
     */
    public function simuler(Request $request): void
    {
        try {
            $rawPrix = $request->input('prix_vendeur');
            $categorieId = $request->input('categorie_id', '');
            $rawLivraison = $request->input('frais_livraison');

            if (is_bool($rawPrix) || filter_var($rawPrix, FILTER_VALIDATE_INT) === false) {
                Response::error('Le prix vendeur doit être un entier valide.', 422);
            }

            if (!is_string($categorieId) || trim($categorieId) === '') {
                Response::error('L\'identifiant de la catégorie est requis.', 422);
            }

            $fraisLivraison = null;
            if ($rawLivraison !== null && $rawLivraison !== '') {
                if (is_bool($rawLivraison) || filter_var($rawLivraison, FILTER_VALIDATE_INT) === false) {
                    Response::error('Les frais de livraison doivent être un entier valide.', 422);
                }
                $fraisLivraison = (int) $rawLivraison;
            }

            $result = $this->prixService->simuler((int) $rawPrix, $categorieId, $fraisLivraison);
            Response::success($result, 'Simulation effectuée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * @return never
     */
    private function handleException(Throwable $e): void
    {
        $code = $e->getCode();
        $status = is_int($code) && $code >= 400 && $code < 600 ? $code : 500;

        if ($status >= 500) {
            log_error('[PrixController] Error', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            Response::error('Une erreur interne est survenue.', 500);
        }

        Response::error($e->getMessage(), $status);
    }
}
