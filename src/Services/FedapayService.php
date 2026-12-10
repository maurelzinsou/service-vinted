<?php

namespace Vinted\Services;

use FedaPay\Error\ApiConnection;
use FedaPay\Error\SignatureVerification;
use FedaPay\FedaPay;
use FedaPay\Payout;
use FedaPay\Transaction;
use FedaPay\Webhook;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

/**
 * Service utilitaire global pour l'intégration FedaPay.
 *
 * Couvre les trois flux principaux :
 *  - Collecte (transaction) : encaissement d'un paiement.
 *  - Payout : envoi de fonds vers un numéro Mobile Money.
 *  - Webhook : réception et vérification d'événements signés.
 *
 * @package Vinted\Services
 */
class FedapayService
{
    /** Devise par défaut (FCFA - zone UEMOA). */
    private const DEFAULT_CURRENCY = 'XOF';

    /** Code pays par défaut (Bénin). */
    private const DEFAULT_COUNTRY = 'BJ';

    public function __construct()
    {
        FedaPay::setApiKey(FEDAPAY_API_TEST);
        FedaPay::setEnvironment(FEDAPAY_ENVIRONNEMENT);
    }

    // =====================================================================
    //  COLLECTE (TRANSACTION)
    // =====================================================================

    /**
     * Crée une transaction de collecte (paiement entrant).
     *
     * @param array{
     *     montant: int,
     *     description: string,
     *     customer?: array{nom?: string, email?: string, telephone?: string},
     *     callback_url?: string,
     *     metadata?: array
     * } $data
     * @return array{transaction_id: int, token: string, url: string, montant: int}
     * @throws InvalidArgumentException Si les données sont invalides.
     * @throws RuntimeException Si FedaPay est injoignable.
     */
    public function transaction(array $data): array
    {
        $this->validateTransaction($data);

        try {
            $payload = [
                'description' => $data['description'],
                'amount'      => (int) $data['montant'],
                'currency'    => ['iso' => self::DEFAULT_CURRENCY],
                'mode'        => 'checkout',
            ];

            if (!empty($data['callback_url'])) {
                $payload['callback_url'] = $data['callback_url'];
            }

            if (!empty($data['metadata'])) {
                $payload['custom_metadata'] = $data['metadata'];
            }

            // Client : soit par ID existant, soit inline
            $customer = $this->buildCustomer($data['customer'] ?? null);
            if ($customer !== null) {
                $payload['customer'] = $customer;
            }

            $transaction = Transaction::create($payload);
            $token = Transaction::generateTokenFromId($transaction->id);

            return [
                'transaction_id' => $transaction->id,
                'token'          => $token->token,
                'url'            => $transaction->payment_url,
                'montant'        => (int) $data['montant'],
            ];
        } catch (ApiConnection $e) {
            log_error($e->getErrorMessage(), [
                'trace' => $e->getTraceAsString(),
                'line'  => $e->getLine(),
            ]);
            throw new RuntimeException('Une erreur est survenue lors de la transaction', 400);
        }
    }

    // =====================================================================
    //  PAYOUT (ENVOI DE FONDS)
    // =====================================================================

    /**
     * Crée un payout et l'envoie immédiatement au bénéficiaire.
     *
     * @param array{
     *     montant: int,
     *     customer_id: int,
     *     telephone?: string,
     *     description?: string,
     *     metadata?: array
     * } $data
     * @return array{payout_id: int, reference: string, statut: string, montant: int}
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public function payout(array $data): array
    {
        $this->validatePayout($data);

        try {
            $payload = [
                'amount'      => (int) $data['montant'],
                'currency'    => ['iso' => self::DEFAULT_CURRENCY],
                'customer'    => ['id' => $data['customer_id']],
                'description' => $data['description'] ?? 'Payout',
            ];

            if (!empty($data['metadata'])) {
                $payload['custom_metadata'] = $data['metadata'];
            }

            $payout = Payout::create($payload);

            // Envoi immédiat (sendNow supporte un override du numéro)
            if (!empty($data['telephone'])) {
                $payout->sendNow([
                    'phone_number' => [
                        'number'  => $data['telephone'],
                        'country' => self::DEFAULT_COUNTRY,
                    ],
                ]);
            } else {
                $payout->sendNow();
            }

            return [
                'payout_id' => $payout->id,
                'reference' => $payout->reference,
                'statut'    => $payout->status,
                'montant'   => (int) $data['montant'],
            ];
        } catch (ApiConnection $e) {
            log_error($e->getErrorMessage(), [
                'trace' => $e->getTraceAsString(),
                'line'  => $e->getLine(),
            ]);
            throw new RuntimeException('Une erreur est survenue lors du payout', 400);
        }
    }

    // =====================================================================
    //  WEBHOOK
    // =====================================================================

    /**
     * Vérifie et retourne l'événement webhook FedaPay.
     *
     * Lit le corps brut (`php://input`) et l'en-tête `X-FEDAPAY-SIGNATURE`,
     * puis valide via `Webhook::constructEvent`. En cas d'échec, lève une
     * exception qu'il convient de traduire en HTTP 400 côté contrôleur.
     *
     * @return object L'événement décodé (propriétés ->name, ->entity, etc.).
     * @throws RuntimeException Si la signature ou le payload est invalide.
     */
    public function webhook(): object
    {
        $payload    = @file_get_contents('php://input');
        $signature  = $_SERVER['HTTP_X_FEDAPAY_SIGNATURE'] ?? '';
        $secret     = FEDAPAY_WEBHOOK_TEST;

        if ($payload === false || $payload === '') {
            throw new RuntimeException('Payload webhook vide.', 400);
        }

        if ($signature === '') {
            throw new RuntimeException('Signature webhook manquante.', 400);
        }

        try {
            return Webhook::constructEvent($payload, $signature, $secret);
        } catch (UnexpectedValueException $e) {
            throw new RuntimeException('Payload webhook invalide.', 400, $e);
        } catch (SignatureVerification $e) {
            throw new RuntimeException('Signature webhook invalide.', 400, $e);
        }
    }

    // =====================================================================
    //  HELPERS PRIVÉS
    // =====================================================================

    /**
     * Construit le tableau `customer` pour FedaPay.
     *
     * @param array{id?: int, nom?: string, email?: string, telephone?: string}|null $customer
     * @return array|null
     */
    private function buildCustomer(?array $customer): ?array
    {
        if ($customer === null || empty($customer)) {
            return null;
        }

        // Cas 1 : customer existant par ID
        if (!empty($customer['id'])) {
            return ['id' => (int) $customer['id']];
        }

        // Cas 2 : customer inline (nom + email requis)
        if (empty($customer['nom']) || empty($customer['email'])) {
            return null;
        }

        $built = [
            'lastname' => $customer['nom'],
            'email'    => $customer['email'],
        ];

        if (!empty($customer['telephone'])) {
            $built['phone_number'] = [
                'number'  => $customer['telephone'],
                'country' => self::DEFAULT_COUNTRY,
            ];
        }

        return $built;
    }

    private function validateTransaction(array $data): void
    {
        if (empty($data['montant']) || !is_numeric($data['montant']) || (int) $data['montant'] <= 0) {
            throw new InvalidArgumentException('Le montant de la transaction est requis et doit être supérieur à 0', 400);
        }

        if (empty($data['description'])) {
            throw new InvalidArgumentException('La description de la transaction est requise', 400);
        }
    }

    private function validatePayout(array $data): void
    {
        if (empty($data['montant']) || !is_numeric($data['montant']) || (int) $data['montant'] <= 0) {
            throw new InvalidArgumentException('Le montant du payout est requis et doit être supérieur à 0', 400);
        }

        if (empty($data['customer_id'])) {
            throw new InvalidArgumentException('Le customer_id est requis pour un payout', 400);
        }
    }
}