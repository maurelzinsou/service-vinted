<?php

namespace Vinted\Services;

use RuntimeException;

/**
 * Envoi de SMS via TextBee (passerelle SMS qui utilise un telephone Android et sa carte SIM).
 *
 * Constantes attendues dans config.php :
 *   SMS_API_KEY    cle API TextBee
 *   SMS_DEVICE_ID  identifiant de l'appareil. Si renseigne, l'envoi passe par
 *                  /gateway/devices/{id}/send-sms ; sinon par /gateway/send-sms
 *                  (TextBee choisit alors l'appareil par defaut).
 *   SMS_URL        (optionnel) URL de base, utile pour une instance TextBee auto-hebergee.
 *                  Defaut : https://api.textbee.dev/api/v1
 *
 * Meme forme que WhatsAppService : les methodes d'envoi retournent un bool,
 * la raison de l'echec est dans derniereErreur().
 */
class SmsService
{
    private const URL_PAR_DEFAUT  = '';
    private const MARQUE          = 'BeninVinted';
    private const MESSAGE_MAX     = 640;
    private const DESTINATAIRES_MAX = 50;
    private const TIMEOUT_CONNEXION = 5;
    private const TIMEOUT_TOTAL     = 20;

    private string $apiKey;
    private ?string $deviceId;
    private string $baseUrl;

    private ?string $derniereErreur = null;
    private ?array $derniereReponse = null;

    public function __construct()
    {
        if (!defined('SMS_API_KEY') || (string) SMS_API_KEY === '') {
            throw new RuntimeException('Configuration SMS incomplete : SMS_API_KEY est manquante.');
        }

        $this->apiKey   = (string) SMS_API_KEY;
        $this->deviceId = defined('SMS_DEVICE_ID') && (string) SMS_DEVICE_ID !== '' ? (string) SMS_DEVICE_ID : null;
        $this->baseUrl  = rtrim((string) (defined('SMS_URL') ? SMS_URL : self::URL_PAR_DEFAUT), '/');
    }

    // =====================================================================
    //  API PUBLIQUE
    // =====================================================================

    /**
     * Envoie un SMS a un ou plusieurs numeros.
     *
     * @param string|string[] $destinataires Numeros au format international (+229..., 00229..., 229...).
     * @param string          $message       Texte du SMS.
     */
    public function envoyerMessage(string|array $destinataires, string $message): bool
    {
        $this->reinitialiser();

        $numeros = $this->normaliserDestinataires((array) $destinataires);
        if ($numeros === null) {
            return $this->echec('Numero de telephone invalide.');
        }

        $message = trim($message);
        if ($message === '') {
            return $this->echec('Le message est vide.');
        }
        if (mb_strlen($message) > self::MESSAGE_MAX) {
            return $this->echec('Le message est trop long.');
        }

        return $this->appeler([
            'recipients' => $numeros,
            'message'    => $message,
        ]);
    }

    /**
     * Envoie un code de verification (OTP) par SMS.
     *
     * Le texte est volontairement sans accent ni emoji : il reste ainsi en alphabet SMS
     * standard (160 caracteres par segment) et ne coute qu'un seul SMS.
     * Le code n'est jamais ecrit dans les logs.
     */
    public function envoyerCodeVerification(string $numero, string $code, int $expirationMinutes = 10): bool
    {
        $this->reinitialiser();

        if (!preg_match('/^[A-Za-z0-9]{4,10}$/', $code)) {
            return $this->echec('Code de verification invalide.');
        }

        $expirationMinutes = max(1, $expirationMinutes);

        $message = self::MARQUE . " : votre code de verification est {$code}. "
            . "Il expire dans {$expirationMinutes} minutes. Ne le partagez jamais.";

        return $this->envoyerMessage($numero, $message);
    }

    /** Derniere erreur rencontree (message lisible), ou null. */
    public function derniereErreur(): ?string
    {
        return $this->derniereErreur;
    }

    /** Reponse decodee de TextBee pour le dernier envoi reussi (utile pour le suivi). */
    public function derniereReponse(): ?array
    {
        return $this->derniereReponse;
    }

    // =====================================================================
    //  INTERNE
    // =====================================================================

    /** URL d'envoi : par appareil si SMS_DEVICE_ID est defini, sinon appareil par defaut. */
    private function endpoint(): string
    {
        return $this->deviceId !== null
            ? $this->baseUrl . '/gateway/devices/' . rawurlencode($this->deviceId) . '/send-sms'
            : $this->baseUrl . '/gateway/send-sms';
    }

    /** Execute l'appel HTTP vers TextBee. */
    private function appeler(array $donnees): bool
    {
        $ch = curl_init($this->endpoint());
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'x-api-key: ' . $this->apiKey,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_CONNEXION,
            CURLOPT_TIMEOUT        => self::TIMEOUT_TOTAL,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $brut       = curl_exec($ch);
        $statut     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erreurCurl = curl_error($ch);

        if ($brut === false) {
            log_error('SMS : echec reseau', ['curl' => $erreurCurl]);
            return $this->echec('Service SMS injoignable.');
        }

        $reponse = json_decode((string) $brut, true);

        if ($statut < 200 || $statut >= 300) {
            // Ni le message, ni la cle API, ni les numeros ne sont journalises.
            log_error('SMS : reponse en erreur', [
                'statut' => $statut,
                'detail' => is_array($reponse) ? ($reponse['message'] ?? $reponse['error'] ?? null) : null,
            ]);

            return $this->echec(match (true) {
                $statut === 401 || $statut === 403 => 'Acces refuse par le service SMS (cle API ou appareil invalide).',
                $statut === 429                    => 'Limite d\'envoi du service SMS atteinte, reessayez plus tard.',
                default                            => 'Le service SMS a refuse la requete.',
            });
        }

        $this->derniereReponse = is_array($reponse) ? $reponse : [];

        return true;
    }

    /**
     * Normalise une liste de numeros en E.164 avec "+" (format exige par TextBee).
     * Retourne null si l'un des numeros est invalide. Aucun indicatif n'est devine.
     *
     * @param string[] $numeros
     * @return string[]|null
     */
    private function normaliserDestinataires(array $numeros): ?array
    {
        if ($numeros === [] || count($numeros) > self::DESTINATAIRES_MAX) {
            return null;
        }

        $normalises = [];
        foreach ($numeros as $numero) {
            $chiffres = preg_replace('/\D+/', '', (string) $numero) ?? '';

            if (str_starts_with($chiffres, '00')) {
                $chiffres = substr($chiffres, 2);
            }

            if (strlen($chiffres) < 8 || strlen($chiffres) > 15) {
                return null;
            }

            $normalises[] = '+' . $chiffres;
        }

        return array_values(array_unique($normalises));
    }

    private function reinitialiser(): void
    {
        $this->derniereErreur  = null;
        $this->derniereReponse = null;
    }

    private function echec(string $message): bool
    {
        $this->derniereErreur = $message;

        return false;
    }
}