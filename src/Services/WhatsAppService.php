<?php

namespace Vinted\Services;

use CURLFile;
use RuntimeException;

/**
 * Envoi de messages WhatsApp via Green API.
 *
 * Constantes attendues dans config.php :
 *   WHATSAPP_URL        ex. 'https://7107.api.greenapi.com'
 *   WHATSAPP_INSTANCE   ex. '7107635741'
 *   WHATSAPP_TOKEN      token de l'instance
 *   WHATSAPP_MEDIA_URL  (optionnel) ex. 'https://7107.media.greenapi.com'
 *                       Si absente, WHATSAPP_URL est utilisee. A renseigner si ton
 *                       instance a une URL media distincte (envoi de fichier par upload).
 *
 * Toutes les methodes d'envoi retournent un bool. En cas d'echec, la raison est
 * disponible via derniereErreur(), et l'identifiant du message via dernierIdMessage().
 */
class WhatsAppService
{
    private const MARQUE = 'BeninVinted';

    private const MESSAGE_MAX_CARACTERES = 20000;
    private const LEGENDE_MAX_CARACTERES = 1024;
    private const TYPING_MIN_MS = 1000;
    private const TYPING_MAX_MS = 20000;
    private const IMAGE_MAX_OCTETS = 5_242_880; // 5 Mo

    private const TIMEOUT_TEXTE = 15;
    private const TIMEOUT_MEDIA = 40;

    private const IMAGES_AUTORISEES = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
    ];

    private string $baseUrl;
    private string $baseMediaUrl;
    private string $instance;
    private string $token;

    private ?string $derniereErreur = null;
    private ?string $dernierIdMessage = null;

    public function __construct()
    {
        foreach (['WHATSAPP_URL', 'WHATSAPP_INSTANCE', 'WHATSAPP_TOKEN'] as $constante) {
            if (!defined($constante)) {
                throw new RuntimeException("Configuration WhatsApp incomplete : {$constante} est manquante.");
            }
        }

        $this->baseUrl      = rtrim((string) WHATSAPP_URL, '/');
        $this->baseMediaUrl = rtrim((string) WHATSAPP_URL, '/');
        $this->instance     = (string) WHATSAPP_INSTANCE;
        $this->token        = (string) WHATSAPP_TOKEN;
    }

    // =====================================================================
    //  API PUBLIQUE
    // =====================================================================

    /**
     * Envoie un message texte simple.
     *
     * @param string   $numero   Numero au format international (+229..., 229..., 00229...).
     * @param string   $message  Texte du message (20 000 caracteres max).
     * @param int|null $typingMs Duree d'affichage "en train d'ecrire" (1000 a 20000 ms), null = aucune.
     */
    public function envoyerMessage(string $numero, string $message, ?int $typingMs = null): bool
    {
        $this->reinitialiser();

        $chatId = $this->chatId($numero);
        if ($chatId === null) {
            return $this->echec('Numero WhatsApp invalide.');
        }

        $message = trim($message);
        if ($message === '') {
            return $this->echec('Le message est vide.');
        }
        if (mb_strlen($message) > self::MESSAGE_MAX_CARACTERES) {
            return $this->echec('Le message depasse la longueur autorisee.');
        }

        $donnees = ['chatId' => $chatId, 'message' => $message];
        if ($typingMs !== null) {
            $donnees['typingTime'] = $this->normaliserTyping($typingMs);
        }

        return $this->enregistrerResultat(
            $this->appelerJson('sendMessage', $donnees)
        );
    }

    /**
     * Envoie un code de verification (OTP).
     *
     * Le code n'est jamais ecrit dans les logs.
     *
     * @param string $numero             Numero au format international.
     * @param string $code               Code a transmettre (4 a 10 caracteres alphanumeriques).
     * @param int    $expirationMinutes  Duree de validite affichee dans le message.
     */
    public function envoyerCodeVerification(string $numero, string $code, int $expirationMinutes = 10): bool
    {
        $this->reinitialiser();

        if (!preg_match('/^[A-Za-z0-9]{4,10}$/', $code)) {
            return $this->echec('Code de verification invalide.');
        }

        $expirationMinutes = max(1, $expirationMinutes);
        $marque = self::MARQUE;

        $message = "🔹 *{$marque}* 🔹\n\n"
            . "Votre code de verification est :\n"
            . "```{$code}```\n\n"
            . "⏱️ _Ce code est valable *{$expirationMinutes} minutes*._\n\n"
            . "⚠️ _Pour votre securite, ne le partagez jamais, meme avec l'equipe {$marque}._\n"
            . "Si vous n'etes pas a l'origine de cette demande, ignorez ce message.";

        return $this->envoyerMessage($numero, $message);
    }

    /**
     * Envoie une image a partir d'une URL publique HTTPS (sendFileByUrl).
     *
     * @param string      $numero      Numero au format international.
     * @param string      $urlImage    URL HTTPS directe de l'image (jpg, png, webp).
     * @param string|null $legende     Texte affiche sous l'image (1024 caracteres max).
     * @param string|null $nomFichier  Nom du fichier affiche (deduit de l'URL par defaut).
     */
    public function envoyerImage(
        string $numero,
        string $urlImage,
        ?string $legende = null,
        ?string $nomFichier = null
    ): bool {
        $this->reinitialiser();

        $chatId = $this->chatId($numero);
        if ($chatId === null) {
            return $this->echec('Numero WhatsApp invalide.');
        }

        if (!filter_var($urlImage, FILTER_VALIDATE_URL) || parse_url($urlImage, PHP_URL_SCHEME) !== 'https') {
            return $this->echec("L'URL de l'image doit etre une URL HTTPS valide.");
        }

        $nom = $nomFichier ?: basename((string) parse_url($urlImage, PHP_URL_PATH));
        $nom = $this->nomFichierImage($nom);

        $donnees = [
            'chatId'   => $chatId,
            'urlFile'  => $urlImage,
            'fileName' => $nom,
        ];

        $legende = $this->nettoyerLegende($legende);
        if ($legende !== null) {
            $donnees['caption'] = $legende;
        }

        return $this->enregistrerResultat(
            $this->appelerJson('sendFileByUrl', $donnees, true, self::TIMEOUT_MEDIA)
        );
    }

    /**
     * Envoie une image stockee sur le serveur (sendFileByUpload).
     *
     * Utile quand l'image n'est pas encore publique (ex. fichier tout juste televerse).
     *
     * @param string      $numero  Numero au format international.
     * @param string      $chemin  Chemin local du fichier (jpg, png, webp, 5 Mo max).
     * @param string|null $legende Texte affiche sous l'image.
     */
    public function envoyerImageDepuisFichier(string $numero, string $chemin, ?string $legende = null): bool
    {
        $this->reinitialiser();

        $chatId = $this->chatId($numero);
        if ($chatId === null) {
            return $this->echec('Numero WhatsApp invalide.');
        }

        $chemin = realpath($chemin) ?: '';
        if ($chemin === '' || !is_file($chemin) || !is_readable($chemin)) {
            return $this->echec('Fichier image introuvable.');
        }

        $taille = filesize($chemin);
        if ($taille === false || $taille <= 0 || $taille > self::IMAGE_MAX_OCTETS) {
            return $this->echec("Taille de l'image invalide (5 Mo maximum).");
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($chemin);
        if (!in_array($mime, self::IMAGES_AUTORISEES, true)) {
            return $this->echec("Format d'image non autorise (jpg, png ou webp).");
        }

        $extension = array_search($mime, self::IMAGES_AUTORISEES, true);
        $nom = $this->nomFichierImage(basename($chemin), $extension === 'jpeg' ? 'jpg' : (string) $extension);

        $champs = [
            'chatId'   => $chatId,
            'fileName' => $nom,
            'file'     => new CURLFile($chemin, $mime, $nom),
        ];

        $legende = $this->nettoyerLegende($legende);
        if ($legende !== null) {
            $champs['caption'] = $legende;
        }

        return $this->enregistrerResultat(
            $this->appelerMultipart('sendFileByUpload', $champs)
        );
    }

    /**
     * Verifie qu'un numero possede un compte WhatsApp (checkWhatsapp).
     *
     * Utile avant d'envoyer un code : evite un OTP envoye dans le vide.
     *
     * @return bool|null true/false si l'API repond, null si la verification a echoue.
     */
    public function numeroExisteSurWhatsApp(string $numero): ?bool
    {
        $this->reinitialiser();

        $chatId = $this->chatId($numero);
        if ($chatId === null) {
            $this->echec('Numero WhatsApp invalide.');
            return null;
        }

        $reponse = $this->appelerJson('checkWhatsapp', [
            'phoneNumber' => (int) strstr($chatId, '@', true),
        ]);

        if ($reponse === null || !array_key_exists('existsWhatsapp', $reponse)) {
            return null;
        }

        return (bool) $reponse['existsWhatsapp'];
    }

    /** Derniere erreur rencontree (message lisible), ou null. */
    public function derniereErreur(): ?string
    {
        return $this->derniereErreur;
    }

    /** Identifiant Green API du dernier message envoye, ou null. */
    public function dernierIdMessage(): ?string
    {
        return $this->dernierIdMessage;
    }

    // =====================================================================
    //  INTERNE : CONSTRUCTION DES REQUETES
    // =====================================================================

    /** Construit l'URL d'une methode : {base}/waInstance{id}/{methode}/{token}. */
    private function endpoint(string $methode, bool $media = false): string
    {
        $base = $media ? $this->baseMediaUrl : $this->baseUrl;

        return $base . '/waInstance' . $this->instance . '/' . $methode . '/' . $this->token;
    }

    /** Appel POST avec corps JSON. */
    private function appelerJson(
        string $methode,
        array $donnees,
        bool $media = false,
        int $timeout = self::TIMEOUT_TEXTE
    ): ?array {
        return $this->executer(
            $methode,
            $this->endpoint($methode, $media),
            json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ['Content-Type: application/json'],
            $timeout
        );
    }

    /** Appel POST multipart/form-data (envoi de fichier). Le Content-Type est gere par cURL. */
    private function appelerMultipart(string $methode, array $champs): ?array
    {
        return $this->executer(
            $methode,
            $this->endpoint($methode, true),
            $champs,
            [],
            self::TIMEOUT_MEDIA
        );
    }

    /**
     * Execute la requete cURL.
     *
     * @return array|null Reponse JSON decodee si HTTP 200, sinon null (erreur memorisee).
     */
    private function executer(string $methode, string $url, array|string $corps, array $entetes, int $timeout): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $corps,
            CURLOPT_HTTPHEADER     => $entetes,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $brut       = curl_exec($ch);
        $statut     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erreurCurl = curl_error($ch);

        if ($brut === false) {
            $this->echec('Service WhatsApp injoignable.');
            // On ne logue jamais l'URL : elle contient le token de l'instance.
            log_error('WhatsApp : echec reseau', ['methode' => $methode, 'curl' => $erreurCurl]);
            return null;
        }

        $reponse = json_decode((string) $brut, true);

        if ($statut !== 200) {
            $detail = is_array($reponse) ? ($reponse['message'] ?? null) : null;
            $this->echec('Le service WhatsApp a refuse la requete.');
            log_error('WhatsApp : reponse en erreur', [
                'methode' => $methode,
                'statut'  => $statut,
                'detail'  => $detail,
            ]);
            return null;
        }

        return is_array($reponse) ? $reponse : [];
    }

    // =====================================================================
    //  INTERNE : OUTILS
    // =====================================================================

    /**
     * Transforme un numero en chatId prive (chiffres + "@c.us").
     * Accepte +229..., 00229..., 229... ou un chatId deja forme.
     * Le numero doit deja etre au format international : aucun indicatif n'est devine.
     */
    private function chatId(string $numero): ?string
    {
        $numero = trim(explode('@', $numero)[0]);
        $chiffres = preg_replace('/\D+/', '', $numero) ?? '';

        if (str_starts_with($chiffres, '00')) {
            $chiffres = substr($chiffres, 2);
        }

        if (strlen($chiffres) < 8 || strlen($chiffres) > 15) {
            return null;
        }

        return $chiffres . '@c.us';
    }

    private function normaliserTyping(int $ms): int
    {
        return max(self::TYPING_MIN_MS, min(self::TYPING_MAX_MS, $ms));
    }

    private function nettoyerLegende(?string $legende): ?string
    {
        $legende = $legende !== null ? trim($legende) : '';

        return $legende === '' ? null : mb_substr($legende, 0, self::LEGENDE_MAX_CARACTERES);
    }

    /** Garantit un nom de fichier sain avec une extension image reconnue. */
    private function nomFichierImage(string $nom, string $extensionParDefaut = 'jpg'): string
    {
        $nom = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($nom)) ?: 'image';

        $extension = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
        if (!isset(self::IMAGES_AUTORISEES[$extension])) {
            $nom = pathinfo($nom, PATHINFO_FILENAME) . '.' . $extensionParDefaut;
        }

        return $nom;
    }

    private function reinitialiser(): void
    {
        $this->derniereErreur   = null;
        $this->dernierIdMessage = null;
    }

    private function echec(string $message): bool
    {
        $this->derniereErreur = $message;

        return false;
    }

    /** Memorise l'idMessage et retourne true si Green API a bien accepte l'envoi. */
    private function enregistrerResultat(?array $reponse): bool
    {
        if ($reponse === null) {
            return false;
        }

        if (empty($reponse['idMessage'])) {
            return $this->echec("Reponse inattendue du service WhatsApp.");
        }

        $this->dernierIdMessage = (string) $reponse['idMessage'];

        return true;
    }
}