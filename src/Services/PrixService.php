<?php

namespace Vinted\Services;

use InvalidArgumentException;
use RuntimeException;
use Vinted\Utils\Module\Parametre\SearchUtils as ParametreSearchUtils;
use Vinted\Utils\Module\Prix\SearchUtils as PrixSearchUtils;

class PrixService
{
    private const DEFAULT_PRIX_MIN = 500;
    private const DEFAULT_PRIX_MAX = 5000000;
    private const DEFAULT_TAUX_GLOBAL = 8.0;
    private const DEFAULT_MIN_GLOBAL = 100;
    private const DEFAULT_ARRONDI_MULTIPLE = 5;

    private PrixSearchUtils $prixSearchUtils;
    private ParametreSearchUtils $parametreSearchUtils;

    public function __construct(
        ?PrixSearchUtils $prixSearchUtils = null,
        ?ParametreSearchUtils $parametreSearchUtils = null
    ) {
        $this->prixSearchUtils      = $prixSearchUtils ?? new PrixSearchUtils();
        $this->parametreSearchUtils = $parametreSearchUtils ?? new ParametreSearchUtils();
    }

    /**
     * Simule le prix affiché et le total acheteur lors de la création ou modification d'une annonce.
     *
     * @return array{
     *     prix_vendeur: int,
     *     commission_taux: string,
     *     commission_montant: int,
     *     prix_affiche: int,
     *     frais_livraison: int,
     *     total_acheteur: int
     * }
     */
    public function simuler(int $prixVendeur, string $categorieId, ?int $fraisLivraison = null): array
    {
        if ($fraisLivraison !== null && $fraisLivraison < 0) {
            throw new InvalidArgumentException('Les frais de livraison ne peuvent pas être négatifs.', 422);
        }

        $this->validerPrixVendeur($prixVendeur);
        $calcul = $this->calculer($prixVendeur, $categorieId);

        $livraison = $fraisLivraison ?? 0;

        return [
            'prix_vendeur'       => $prixVendeur,
            'commission_taux'    => $calcul['commission_taux'],
            'commission_montant' => $calcul['commission_montant'],
            'prix_affiche'       => $calcul['prix_affiche'],
            'frais_livraison'    => $livraison,
            'total_acheteur'     => $calcul['prix_affiche'] + $livraison,
        ];
    }

    /**
     * Calcule la commission et le prix affiché à enregistrer sur l'annonce.
     *
     * @return array{
     *     commission_taux: string,
     *     commission_montant: int,
     *     prix_affiche: int
     * }
     */
    public function calculer(int $prixVendeur, string $categorieId): array
    {
        $this->validerPrixVendeur($prixVendeur);

        $tarif = $this->resoudreTarif($categorieId);
        $multiple = $this->getArrondiMultiple();

        $tauxFloat = (float) $tarif['taux'];
        $commissionBrute = (int) ceil(round(($prixVendeur * $tauxFloat) / 100, 6));
        $commission = max($commissionBrute, $tarif['minimum']);

        if ($multiple > 1) {
            $reste = $commission % $multiple;
            if ($reste !== 0) {
                $commission += ($multiple - $reste);
            }
        }

        return [
            'commission_taux'    => $tarif['taux'],
            'commission_montant' => $commission,
            'prix_affiche'       => $prixVendeur + $commission,
        ];
    }

    /**
     * Vérifie que le prix vendeur est compris entre prix_vendeur_min et prix_vendeur_max.
     */
    public function validerPrixVendeur(int $prix): void
    {
        $params = $this->parametreSearchUtils->findValeursByCles(['prix_vendeur_min', 'prix_vendeur_max']);

        $min = isset($params['prix_vendeur_min']) ? (int) $params['prix_vendeur_min'] : self::DEFAULT_PRIX_MIN;
        $max = isset($params['prix_vendeur_max']) ? (int) $params['prix_vendeur_max'] : self::DEFAULT_PRIX_MAX;

        if ($prix < $min || $prix > $max) {
            throw new InvalidArgumentException(
                "Le prix vendeur doit être compris entre {$min} et {$max} FCFA.",
                422
            );
        }
    }

    /**
     * Détermine le tarif applicable (catégorie si renseigné, sinon paramètres globaux).
     *
     * @return array{taux: string, minimum: int}
     */
    public function resoudreTarif(string $categorieId): array
    {
        $categorieId = trim($categorieId);
        if ($categorieId === '') {
            throw new InvalidArgumentException('L\'identifiant de la catégorie est requis.', 422);
        }

        $categorie = $this->prixSearchUtils->findCategorieTarifById($categorieId);
        if ($categorie === null || ($categorie['supprime_le'] ?? null) !== null) {
            throw new RuntimeException('Catégorie introuvable.', 404);
        }

        $params = $this->parametreSearchUtils->findValeursByCles([
            'commission_taux_global',
            'commission_minimum_global',
        ]);

        $taux = $categorie['commission_taux'] !== null
            ? (float) $categorie['commission_taux']
            : (isset($params['commission_taux_global']) ? (float) $params['commission_taux_global'] : self::DEFAULT_TAUX_GLOBAL);

        $minimum = $categorie['commission_minimum'] !== null
            ? (int) $categorie['commission_minimum']
            : (isset($params['commission_minimum_global']) ? (int) $params['commission_minimum_global'] : self::DEFAULT_MIN_GLOBAL);

        return [
            'taux'    => number_format($taux, 2, '.', ''),
            'minimum' => max(0, $minimum),
        ];
    }

    /**
     * Calcule le total acheteur à partir du prix affiché déjà figé sur l'annonce (module commande).
     *
     * @return array{prix_affiche: int, frais_livraison: int, total_acheteur: int}
     */
    public function detailPaiement(int $prixAffiche, ?int $fraisLivraison = null): array
    {
        if ($prixAffiche < 0) {
            throw new InvalidArgumentException('Le prix affiché ne peut pas être négatif.', 422);
        }

        if ($fraisLivraison !== null && $fraisLivraison < 0) {
            throw new InvalidArgumentException('Les frais de livraison ne peuvent pas être négatifs.', 422);
        }

        $livraison = $fraisLivraison ?? 0;

        return [
            'prix_affiche'    => $prixAffiche,
            'frais_livraison' => $livraison,
            'total_acheteur'  => $prixAffiche + $livraison,
        ];
    }

    private function getArrondiMultiple(): int
    {
        $params = $this->parametreSearchUtils->findValeursByCles(['prix_arrondi_multiple']);
        $multiple = isset($params['prix_arrondi_multiple'])
            ? (int) $params['prix_arrondi_multiple']
            : self::DEFAULT_ARRONDI_MULTIPLE;

        return max(1, $multiple);
    }
}
