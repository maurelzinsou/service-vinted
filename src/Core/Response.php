<?php

namespace Vinted\Core;

/**
 * Gestionnaire de réponses HTTP JSON de l'application.
 *
 * Cette classe centralise la construction, l'audit et l'envoi des réponses
 * JSON (succès ou erreur). Elle termine systématiquement le script après
 * l'envoi (`exit`) afin de garantir qu'aucun autre code ne s'exécute.
 *
 * Convention de payload :
 *  - Si `$data` est un tableau associatif non vide, ses clés sont fusionnées
 *    avec la réponse de base (`success`, `message`, `timestamp`).
 *  - Si `$data` est une valeur scalaire (string, int, objet...), elle est
 *    placée sous la clé `data` (succès) ou `details` (erreur).
 *  - Si `$data` est `null`, aucune donnée additionnelle n'est ajoutée.
 *
 * @package Card\Core
 */
class Response
{
    /**
     * Envoie une réponse de succès (HTTP 2xx par défaut).
     *
     * @param mixed        $data    Données à retourner (tableau, scalaire ou null).
     * @param string       $message Message lisible par le client.
     * @param int          $status  Code HTTP (200, 201, 204...).
     * @param Request|null $request Requête courante (pour l'audit). Null = pas d'audit.
     * @param string       $type    Type d'audit (ex: 'NORMAL', 'LOGIN', 'PAYMENT'...).
     *
     * @return void  Cette méthode termine le script (`exit`).
     */
    public static function success(
        mixed $data = null,
        string $message = "Opération réussie",
        int $status = 200,
        ?Request $request = null,
        string $type = 'NORMAL'
    ): void {
        self::send([
            'success'   => true,
            'status'    => $status,
            'message'   => $message,
            'payload'   => $data,
            'request'   => $request,
            'auditType' => $type,
        ]);
    }

    /**
     * Envoie une réponse d'erreur (HTTP 4xx/5xx par défaut).
     *
     * @param string       $message Message d'erreur lisible par le client.
     * @param mixed        $details Détails complémentaires (tableau ou scalaire).
     * @param int          $status  Code HTTP (400, 401, 404, 422, 500...).
     * @param Request|null $request Requête courante (pour l'audit). Null = pas d'audit.
     * @param string       $type    Type d'audit (ex: 'NORMAL', 'SECURITY', 'VALIDATION'...).
     *
     * @return void  Cette méthode termine le script (`exit`).
     */
    public static function error(
        string $message = "Une erreur est survenue",
        int $status = 400,
        mixed $details = null,
        ?Request $request = null,
        string $type = 'NORMAL'
    ): void {
        self::send([
            'success'   => false,
            'status'    => $status,
            'message'   => $message,
            'payload'   => $details,
            'request'   => $request,
            'auditType' => $type,
        ]);
    }

    /**
     * Méthode interne centralisée pour l'envoi de la réponse.
     *
     * Étapes :
     *  1. Envoie les en-têtes HTTP + code de statut.
     *  2. Enregistre un audit si une requête est fournie.
     *  3. Construit le tableau de réponse (fusion intelligente du payload).
     *  4. Encode en JSON et termine le script.
     *
     * @param array{
     *     success: bool,
     *     status: int,
     *     message: string,
     *     payload: mixed,
     *     request: Request|null,
     *     auditType: string
     * } $data Données internes de la réponse.
     *
     * @return never
     */
    private static function send(array $data): void
    {
        // --- 1. En-têtes HTTP ---
        header("Content-Type: application/json; charset=utf-8");
        http_response_code((int) $data['status']);

        // --- 2. Audit (si une requête est disponible) ---
        if ($data['request'] instanceof Request) {
            // Audit::record([
            //     'action' => $data['message'],
            //     'detail' => [
            //         'message'      => $data['message'],
            //         'informations' => $data['payload'],
            //     ],
            //     'type' => $data['auditType'],
            // ], $data['request']);
        }

        // --- 3. Construction de la réponse ---
        $response = [
            'success'   => (bool) $data['success'],
            'message'   => $data['message'],
            'timestamp' => date('c'),
        ];

        // Fusion intelligente des données :
        //  - tableau associatif non vide  -> fusion à la racine
        //  - scalaire (non null)          -> clé dédiée (data / details)
        //  - null                         -> rien à ajouter
        $payload = $data['payload'];

        if (is_array($payload) && !empty($payload)) {
            // Protection : les clés réservées ne doivent pas être écrasées.
            $reserved = ['success', 'message', 'timestamp'];
            foreach ($reserved as $key) {
                unset($payload[$key]);
            }
            $response = array_merge($response, $payload);
        } elseif ($payload !== null) {
            $key = $data['success'] ? 'data' : 'details';
            $response[$key] = $payload;
        }

        // --- 4. Envoi et fin d'exécution ---
        echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}