<?php

namespace Vinted\Services;

use InvalidArgumentException;
use RuntimeException;
use Vinted\Core\Request;
use Vinted\Utils\Enum;
use Vinted\Utils\Models\Audit;
use Vinted\Utils\Module\Parametre\ActionUtils;
use Vinted\Utils\Module\Parametre\SearchUtils;

class ParametreService
{
    /**
     * Définition du type de valeur (Enum::PARAMETRES['type']) et des bornes par clé.
     *
     * @var array<string, array{type_valeur: string, min?: int|float, max?: int|float}>
     */
    private const REGLES_CLES = [
        'commission_taux_global'                 => ['type_valeur' => Enum::PARAMETRES['type'][1], 'min' => 0.0, 'max' => 100.0],
        'commission_minimum_global'              => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 0,   'max' => 1000000],
        'prix_arrondi_multiple'                  => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 1000],
        'prix_vendeur_min'                       => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 50000000],
        'prix_vendeur_max'                       => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 100000000],
        'annonce_duree_jours'                    => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 365],
        'annonce_photos_max'                     => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 30],
        'video_par_annonce_max'                  => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 0,   'max' => 10],
        'video_duree_max_secondes'               => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 600],
        'video_poids_max_mo'                     => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 500],
        'video_lecture_auto'                     => ['type_valeur' => Enum::PARAMETRES['type'][3]],
        'commande_delai_reponse_vendeur_heures'  => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 720],
        'commande_delai_confirmation_heures'     => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 720],
        'litige_delai_ouverture_heures'          => ['type_valeur' => Enum::PARAMETRES['type'][0], 'min' => 1,   'max' => 720],
    ];

    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;

    /** @var callable */
    private $auditRecorder;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?ActionUtils $actionUtils = null,
        ?callable $auditRecorder = null
    ) {
        $this->searchUtils   = $searchUtils ?? new SearchUtils();
        $this->actionUtils   = $actionUtils ?? new ActionUtils();
        $this->auditRecorder = $auditRecorder ?? [Audit::class, 'record'];
    }

    /**
     * GET /parametres/publics — Retourne uniquement les paramètres publics typés pour le frontend.
     *
     * @return array<string, int|float|bool|string>
     */
    public function publics(): array
    {
        $rows = $this->searchUtils->findPublic();
        $result = [];

        foreach ($rows as $row) {
            $cle = (string) $row['cle'];
            $result[$cle] = $this->castValue($cle, (string) $row['valeur']);
        }

        return $result;
    }

    /**
     * GET /admin/parametres — Retourne tous les paramètres regroupés par type (catégorie).
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function listerAdmin(): array
    {
        $rows = $this->searchUtils->findAllWithModifier();
        $grouped = [];

        foreach ($rows as $row) {
            $categorie = (string) $row['type'];
            $grouped[$categorie][] = $this->formatAdminParametre($row);
        }

        return $grouped;
    }

    /**
     * GET /admin/parametres/{cle} — Retourne le détail complet d'un paramètre.
     *
     * @return array<string, mixed>
     */
    public function detailAdmin(string $cle): array
    {
        $cle = $this->normalizeCle($cle);
        $row = $this->searchUtils->findByCle($cle);

        if ($row === null) {
            throw new RuntimeException('Paramètre introuvable.', 404);
        }

        return $this->formatAdminParametre($row);
    }

    /**
     * PUT /admin/parametres/{cle} — Modifie la valeur d'un paramètre et archive l'ancienne valeur.
     *
     * @return array<string, mixed>
     */
    public function modifier(string $cle, mixed $valeur, string $adminId, ?Request $request = null): array
    {
        $cle = $this->normalizeCle($cle);
        $existing = $this->searchUtils->findByCle($cle);

        if ($existing === null) {
            throw new RuntimeException('Paramètre introuvable.', 404);
        }

        $normalizedNew = $this->validateAndNormalizeValue($cle, $valeur);
        $ancienneValeur = (string) $existing['valeur'];

        $this->validatePriceBoundsForChanges([$cle => $normalizedNew]);

        if ($normalizedNew !== $ancienneValeur) {
            $this->persistChangesWithAudit(
                [[
                    'cle'             => $cle,
                    'ancienne_valeur' => $ancienneValeur,
                    'nouvelle_valeur' => $normalizedNew,
                ]],
                $adminId,
                $request
            );
        }

        $updated = $this->searchUtils->findByCle($cle);
        return $this->formatAdminParametre($updated ?? array_merge($existing, ['valeur' => $normalizedNew]));
    }

    /**
     * PUT /admin/parametres — Modifie plusieurs paramètres en transaction (tout ou rien).
     *
     * @param array<mixed> $payload
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function modifierPlusieurs(array $payload, string $adminId, ?Request $request = null): array
    {
        $entrees = $this->extractBatchEntries($payload);
        if ($entrees === []) {
            throw new InvalidArgumentException('Aucun paramètre à modifier n\'a été fourni.', 422);
        }

        $allRows = $this->searchUtils->findAllWithModifier();
        $byCle = [];
        foreach ($allRows as $row) {
            $byCle[(string) $row['cle']] = $row;
        }

        $pendingChanges = [];
        $resultingValues = [];

        foreach ($entrees as $cle => $valeur) {
            $cle = $this->normalizeCle((string) $cle);
            if (!isset($byCle[$cle])) {
                throw new RuntimeException("Paramètre introuvable : {$cle}.", 404);
            }

            $normalizedNew = $this->validateAndNormalizeValue($cle, $valeur);
            $ancienneValeur = (string) $byCle[$cle]['valeur'];
            $resultingValues[$cle] = $normalizedNew;

            if ($normalizedNew !== $ancienneValeur) {
                $pendingChanges[] = [
                    'cle'             => $cle,
                    'ancienne_valeur' => $ancienneValeur,
                    'nouvelle_valeur' => $normalizedNew,
                ];
            }
        }

        $this->validatePriceBoundsForChanges($resultingValues, $byCle);

        if ($pendingChanges !== []) {
            $this->persistChangesWithAudit($pendingChanges, $adminId, $request);
        }

        return $this->listerAdmin();
    }

    /**
     * GET /admin/parametres/{cle}/historique — Historique non paginé des changements depuis `audits`.
     *
     * @return array{cle: string, historique: array<int, array<string, mixed>>}
     */
    public function historique(string $cle): array
    {
        $cle = $this->normalizeCle($cle);
        if ($this->searchUtils->findByCle($cle) === null) {
            throw new RuntimeException('Paramètre introuvable.', 404);
        }

        $rows = $this->searchUtils->findHistoriqueByCle($cle);
        $historique = [];

        foreach ($rows as $row) {
            $detail = is_string($row['detail'] ?? null)
                ? json_decode($row['detail'], true)
                : ($row['detail'] ?? []);

            if (!is_array($detail)) {
                $detail = [];
            }

            $historique[] = [
                'id'              => $row['id'],
                'cle'             => $detail['cle'] ?? $cle,
                'ancienne_valeur' => $detail['ancienne_valeur'] ?? null,
                'nouvelle_valeur' => $detail['nouvelle_valeur'] ?? null,
                'modifie_par'     => $this->formatModifier($row, 'utilisateur_id'),
                'modifie_le'      => $row['date_ajout'],
            ];
        }

        return [
            'cle'        => $cle,
            'historique' => $historique,
        ];
    }

    /**
     * @param array<int, array{cle: string, ancienne_valeur: string, nouvelle_valeur: string}> $changes
     */
    private function persistChangesWithAudit(array $changes, string $adminId, ?Request $request): void
    {
        $this->actionUtils->transaction(function () use ($changes, $adminId, $request): void {
            foreach ($changes as $change) {
                $this->actionUtils->updateValeur($change['cle'], $change['nouvelle_valeur'], $adminId);

                ($this->auditRecorder)([
                    'action'         => 'Modification du paramètre ' . $change['cle'],
                    'type'           => 'PARAMETRES',
                    'utilisateur_id' => $adminId,
                    'detail'         => [
                        'cle'             => $change['cle'],
                        'ancienne_valeur' => $change['ancienne_valeur'],
                        'nouvelle_valeur' => $change['nouvelle_valeur'],
                    ],
                ], $request);
            }
        });
    }

    /**
     * @param array<string, string>              $newValues
     * @param array<string, array<string, mixed>>|null $preloadedByCle
     */
    private function validatePriceBoundsForChanges(array $newValues, ?array $preloadedByCle = null): void
    {
        if (!array_key_exists('prix_vendeur_min', $newValues) && !array_key_exists('prix_vendeur_max', $newValues)) {
            return;
        }

        $minRaw = $newValues['prix_vendeur_min']
            ?? ($preloadedByCle['prix_vendeur_min']['valeur'] ?? $this->searchUtils->findByCle('prix_vendeur_min')['valeur'] ?? null);
        $maxRaw = $newValues['prix_vendeur_max']
            ?? ($preloadedByCle['prix_vendeur_max']['valeur'] ?? $this->searchUtils->findByCle('prix_vendeur_max')['valeur'] ?? null);

        if ($minRaw !== null && $maxRaw !== null && (int) $minRaw >= (int) $maxRaw) {
            throw new InvalidArgumentException(
                'Le prix vendeur minimum doit être strictement inférieur au prix vendeur maximum.',
                422
            );
        }
    }

    /**
     * @param array<mixed> $payload
     * @return array<string, mixed>
     */
    private function extractBatchEntries(array $payload): array
    {
        $source = array_key_exists('parametres', $payload) && is_array($payload['parametres'])
            ? $payload['parametres']
            : $payload;

        if ($source === []) {
            return [];
        }

        // Format liste: [['cle' => '...', 'valeur' => ...], ...]
        if (array_is_list($source)) {
            $entries = [];
            foreach ($source as $item) {
                if (!is_array($item) || !isset($item['cle']) || !is_string($item['cle']) || !array_key_exists('valeur', $item)) {
                    throw new InvalidArgumentException('Chaque entrée doit contenir les champs cle et valeur.', 422);
                }
                $entries[$item['cle']] = $item['valeur'];
            }
            return $entries;
        }

        // Format objet clé => valeur
        $entries = [];
        foreach ($source as $cle => $valeur) {
            if (!is_string($cle) || trim($cle) === '') {
                throw new InvalidArgumentException('Clé de paramètre invalide.', 422);
            }
            $entries[$cle] = $valeur;
        }

        return $entries;
    }

    private function normalizeCle(string $cle): string
    {
        $normalized = trim($cle);
        if ($normalized === '' || strlen($normalized) > 100) {
            throw new InvalidArgumentException('Clé de paramètre invalide.', 422);
        }

        return $normalized;
    }

    private function getRuleForKey(string $cle): array
    {
        return self::REGLES_CLES[$cle] ?? ['type_valeur' => Enum::PARAMETRES['type'][2]];
    }

    private function validateAndNormalizeValue(string $cle, mixed $rawValue): string
    {
        if (is_array($rawValue) || is_object($rawValue) || $rawValue === null) {
            throw new InvalidArgumentException("Valeur invalide pour le paramètre {$cle}.", 422);
        }

        $rule = $this->getRuleForKey($cle);
        $type = $rule['type_valeur'];

        switch ($type) {
            case 'ENTIER':
                if (is_bool($rawValue) || filter_var($rawValue, FILTER_VALIDATE_INT) === false) {
                    throw new InvalidArgumentException("Le paramètre {$cle} doit être un entier valide.", 422);
                }
                $val = (int) $rawValue;
                $this->assertBounds($cle, $val, $rule);
                return (string) $val;

            case 'DECIMAL':
                if (is_bool($rawValue) || !is_numeric($rawValue)) {
                    throw new InvalidArgumentException("Le paramètre {$cle} doit être un nombre décimal valide.", 422);
                }
                $val = (float) $rawValue;
                if (!is_finite($val)) {
                    throw new InvalidArgumentException("Le paramètre {$cle} doit être un nombre fini.", 422);
                }
                $this->assertBounds($cle, $val, $rule);
                return rtrim(rtrim(number_format($val, 4, '.', ''), '0'), '.');

            case 'BOOLEEN':
                if (is_bool($rawValue)) {
                    return $rawValue ? '1' : '0';
                }
                $str = mb_strtolower(trim((string) $rawValue), 'UTF-8');
                if (in_array($str, ['1', 'true', 'oui'], true)) {
                    return '1';
                }
                if (in_array($str, ['0', 'false', 'non'], true)) {
                    return '0';
                }
                throw new InvalidArgumentException("Le paramètre {$cle} doit être un booléen (0 ou 1).", 422);

            case 'TEXTE':
            default:
                $str = trim((string) $rawValue);
                if ($str === '' || mb_strlen($str, 'UTF-8') > 500) {
                    throw new InvalidArgumentException("Le paramètre {$cle} doit contenir entre 1 et 500 caractères.", 422);
                }
                return $str;
        }
    }

    /**
     * @param array{type_valeur: string, min?: int|float, max?: int|float} $rule
     */
    private function assertBounds(string $cle, int|float $val, array $rule): void
    {
        if (isset($rule['min']) && $val < $rule['min']) {
            throw new InvalidArgumentException("Le paramètre {$cle} doit être supérieur ou égal à {$rule['min']}.", 422);
        }
        if (isset($rule['max']) && $val > $rule['max']) {
            throw new InvalidArgumentException("Le paramètre {$cle} doit être inférieur ou égal à {$rule['max']}.", 422);
        }
    }

    private function castValue(string $cle, string $valeur): int|float|bool|string
    {
        $type = $this->getRuleForKey($cle)['type_valeur'];

        return match ($type) {
            'ENTIER'  => (int) $valeur,
            'DECIMAL' => (float) $valeur,
            'BOOLEEN' => $valeur === '1' || mb_strtolower($valeur, 'UTF-8') === 'true',
            default   => $valeur,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatAdminParametre(array $row): array
    {
        $cle = (string) $row['cle'];
        $rule = $this->getRuleForKey($cle);

        return [
            'cle'          => $cle,
            'valeur'       => $this->castValue($cle, (string) $row['valeur']),
            'valeur_brute' => (string) $row['valeur'],
            'type_valeur'  => $rule['type_valeur'],
            'categorie'    => (string) $row['type'],
            'description'  => $row['description'] ?? null,
            'public'       => (bool) ($row['public'] ?? false),
            'modifie_le'   => $row['modifie_le'] ?? null,
            'modifie_par'  => $this->formatModifier($row, 'modifie_par'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function formatModifier(array $row, string $idKey): ?array
    {
        $id = $row[$idKey] ?? null;
        if (!is_string($id) || trim($id) === '') {
            return null;
        }

        return [
            'id'     => $id,
            'nom'    => $row['modifie_par_nom'] ?? null,
            'prenom' => $row['modifie_par_prenom'] ?? null,
            'email'  => $row['modifie_par_email'] ?? null,
        ];
    }
}
