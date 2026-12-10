<?php

namespace Vinted\Services\Auth;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use Vinted\Services\StorageService;
use Vinted\Services\WhatsAppService;
use Vinted\Utils\Models\Notification;
use Vinted\Utils\Module\Utilisateur\ActionUtils;
use Vinted\Utils\Module\Utilisateur\SearchUtils;

class VerificationIdentiteService
{
    private const CIPHER_METHOD     = 'aes-256-gcm';
    private const CIPHER_IV_BYTES   = 12;
    private const CIPHER_TAG_BYTES  = 16;
    private const DOSSIER_STORAGE   = 'identites';
    private const IMAGE_MAX_OCTETS  = 2_097_152; // 2 Mo
    private const PDF_MAX_OCTETS    = 5_242_880; // 5 Mo
    private const URL_SIGNEE_MIN    = 10;
    private const STATUTS_VALIDES   = ['EN_ATTENTE', 'VALIDE', 'REJETE'];

    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;
    private StorageService $storageService;
    private ?WhatsAppService $whatsAppService;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?ActionUtils $actionUtils = null,
        ?StorageService $storageService = null,
        ?WhatsAppService $whatsAppService = null
    ) {
        $this->searchUtils     = $searchUtils ?? new SearchUtils();
        $this->actionUtils     = $actionUtils ?? new ActionUtils();
        $this->storageService  = $storageService ?? new StorageService();
        $this->whatsAppService = $whatsAppService;
    }

    /**
     * Vérifie si l'utilisateur a déjà validé son identité de vendeur.
     */
    public function isValide(string $utilisateurId): bool
    {
        $user = $this->requireExistingUser($utilisateurId);

        return !empty($user['identite_verifiee_le']);
    }

    /**
     * Soumet une demande de vérification d'identité (NPI + carte CIP en image ou PDF).
     *
     * Exige que l'utilisateur ait déjà un numéro de téléphone vérifié, chiffre le NPI,
     * contrôle l'empreinte sur les comptes déjà validés, dépose le fichier dans le bucket
     * privé R2, enregistre la demande et notifie les administrateurs.
     *
     * @param array<string, mixed> $fichier Entrée normalisée de $_FILES.
     * @return array{id: string, statut: string, fichier_type: string, telephone: string}
     */
    public function soumettre(string $utilisateurId, string $npi, array $fichier): array
    {
        $user = $this->requireExistingUser($utilisateurId);

        if (($user['statut'] ?? '') !== 'ACTIF') {
            throw new RuntimeException($this->buildSuspensionMessage($user), 403);
        }

        if (empty($user['telephone']) || empty($user['telephone_verifie_le'])) {
            throw new RuntimeException(
                'Vous devez vérifier votre numéro de téléphone avant de soumettre votre identité.',
                403
            );
        }

        if (!empty($user['identite_verifiee_le'])) {
            throw new RuntimeException('Votre identité est déjà vérifiée.', 409);
        }

        if ($this->searchUtils->hasPendingIdentityVerification($user['id'])) {
            throw new RuntimeException('Une demande de vérification d\'identité est déjà en cours de traitement.', 409);
        }

        $npi = trim($npi);
        if (preg_match('/^\d{10}$/', $npi) !== 1) {
            throw new InvalidArgumentException('Le numéro NPI doit contenir exactement 10 chiffres.', 422);
        }

        [$fichierType, $mimesAutorises, $tailleMax] = $this->validerFichierCip($fichier);

        $empreinte = $this->computeNpiFingerprint($npi);
        if ($this->searchUtils->hasValidatedIdentityByFingerprint($empreinte, $user['id'])) {
            throw new RuntimeException(
                'Impossible de soumettre cette demande de vérification avec les informations fournies.',
                409
            );
        }

        $npiChiffre = $this->encryptNpi($npi);

        $upload = $this->storageService->uploadFichier(
            (string) $fichier['tmp_name'],
            self::DOSSIER_STORAGE,
            StorageService::ESPACE_PRIVE,
            $mimesAutorises,
            $tailleMax,
            ['utilisateur-id' => $user['id']]
        );

        try {
            $demandeId = $this->actionUtils->createIdentityVerification([
                'utilisateur_id' => $user['id'],
                'npi_chiffre'    => $npiChiffre,
                'npi_empreinte'  => $empreinte,
                'fichier_cip'    => $upload['cle'],
                'fichier_type'   => $fichierType,
                'statut'         => 'EN_ATTENTE',
            ]);
        } catch (Throwable $e) {
            $this->storageService->supprimer($upload['cle'], StorageService::ESPACE_PRIVE);
            throw $e;
        }

        $this->notifierAdministrateurs($user);

        return [
            'id'           => $demandeId,
            'statut'       => 'EN_ATTENTE',
            'fichier_type' => $fichierType,
            'telephone'    => $user['telephone'],
        ];
    }

    /**
     * Retourne le statut de vérification d'identité de l'utilisateur.
     *
     * @return array<string, mixed>
     */
    public function statut(string $utilisateurId): array
    {
        $user = $this->requireExistingUser($utilisateurId);
        $demande = $this->searchUtils->findLatestIdentityVerificationByUser($user['id']);

        if ($demande === null) {
            $estVerifie = !empty($user['identite_verifiee_le']);
            return [
                'id'           => null,
                'est_verifie'  => $estVerifie,
                'statut'       => $estVerifie ? 'VALIDE' : 'NON_SOUMIS',
                'motif_rejet'  => null,
                'fichier_type' => null,
                'soumis_le'    => null,
                'traite_le'    => $user['identite_verifiee_le'] ?? null,
            ];
        }

        return [
            'id'           => $demande['id'],
            'est_verifie'  => !empty($user['identite_verifiee_le']),
            'statut'       => $demande['statut'],
            'motif_rejet'  => $demande['motif_rejet'],
            'fichier_type' => $demande['fichier_type'],
            'soumis_le'    => $demande['cree_le'],
            'traite_le'    => $demande['traite_le'],
        ];
    }

    /**
     * Liste paginée des vérifications d'identité pour les administrateurs (en attente par défaut).
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, par_page: int}
     */
    public function lister(int $page = 1, int $parPage = 20, string $statut = 'EN_ATTENTE'): array
    {
        $statut = strtoupper(trim($statut));
        if (!in_array($statut, self::STATUTS_VALIDES, true)) {
            throw new InvalidArgumentException('Statut de vérification invalide.', 422);
        }

        return $this->searchUtils->listIdentityVerifications($statut, $page, $parPage);
    }

    /**
     * Retourne le détail d'une vérification à partir de son ID avec l'URL signée du fichier associé.
     *
     * @return array<string, mixed>
     */
    public function detail(string $verificationId): array
    {
        $demande = $this->requireDemande($verificationId);

        $urlSignee = $this->storageService->urlTemporaire(
            $demande['fichier_cip'],
            self::URL_SIGNEE_MIN,
            null,
            true,
            StorageService::ESPACE_PRIVE
        );

        return [
            'id'             => $demande['id'],
            'utilisateur_id' => $demande['utilisateur_id'],
            'npi'            => $this->decryptNpi($demande['npi_chiffre']),
            'fichier_type'   => $demande['fichier_type'],
            'fichier_url'    => $urlSignee,
            'statut'         => $demande['statut'],
            'motif_rejet'    => $demande['motif_rejet'],
            'traite_par'     => $demande['traite_par'],
            'traite_le'      => $demande['traite_le'],
            'cree_le'        => $demande['cree_le'],
            'utilisateur'    => [
                'nom'                  => $demande['nom'],
                'prenom'               => $demande['prenom'],
                'email'                => $demande['email'],
                'telephone'            => $demande['telephone'],
                'photo'                => $demande['photo'],
                'identite_verifiee_le' => $demande['identite_verifiee_le'],
            ],
        ];
    }

    /**
     * Valide une demande d'identité : met à jour la demande et `identite_verifiee_le`
     * dans une transaction, puis notifie l'utilisateur (notification interne + WhatsApp).
     *
     * @return array{id: string, statut: string, utilisateur_id: string, whatsapp_envoye: bool}
     */
    public function valider(string $verificationId, string $adminId): array
    {
        $demande = $this->requireDemande($verificationId);

        if ($demande['statut'] !== 'EN_ATTENTE') {
            throw new RuntimeException('Cette demande de vérification a déjà été traitée.', 409);
        }

        if ($this->searchUtils->hasValidatedIdentityByFingerprint($demande['npi_empreinte'], $demande['utilisateur_id'])) {
            throw new RuntimeException(
                'Validation impossible : ce document est déjà associé à un autre compte validé.',
                409
            );
        }

        $approved = $this->actionUtils->approveIdentityVerification(
            $demande['id'],
            $demande['utilisateur_id'],
            $adminId
        );

        if (!$approved) {
            throw new RuntimeException('Cette demande de vérification a déjà été traitée.', 409);
        }

        Notification::ajouter(
            $demande['utilisateur_id'],
            'Identité vérifiée',
            'Votre vérification d\'identité a été approuvée. Vous pouvez désormais vendre sur BeninVinted.',
            'SUCCES'
        );

        $whatsappEnvoye = false;
        if (!empty($demande['telephone'])) {
            $nomComplet = trim(($demande['prenom'] ?? '') . ' ' . ($demande['nom'] ?? ''));
            $salutation = $nomComplet !== '' ? "Bonjour {$nomComplet}," : 'Bonjour,';

            $message = "🔹 *BeninVinted* 🔹\n\n"
                . "{$salutation}\n\n"
                . "✅ Votre vérification d'identité a été *approuvée* !\n"
                . "Votre compte vendeur est désormais actif. Vous pouvez dès maintenant publier vos articles.";

            $whatsapp = $this->whatsAppService ??= new WhatsAppService();
            $whatsappEnvoye = $whatsapp->envoyerMessage($demande['telephone'], $message);
        }

        return [
            'id'              => $demande['id'],
            'statut'          => 'VALIDE',
            'utilisateur_id'  => $demande['utilisateur_id'],
            'whatsapp_envoye' => $whatsappEnvoye,
        ];
    }

    /**
     * Rejette une demande de vérification d'identité avec un motif et notifie l'utilisateur cible.
     *
     * @return array{id: string, statut: string, motif_rejet: string, utilisateur_id: string}
     */
    public function rejeter(string $verificationId, string $adminId, string $motif): array
    {
        $motif = trim($motif);
        if ($motif === '' || mb_strlen($motif, 'UTF-8') > 255) {
            throw new InvalidArgumentException('Le motif de rejet est requis (255 caractères maximum).', 422);
        }

        $demande = $this->requireDemande($verificationId);

        if ($demande['statut'] !== 'EN_ATTENTE') {
            throw new RuntimeException('Cette demande de vérification a déjà été traitée.', 409);
        }

        $rejected = $this->actionUtils->rejectIdentityVerification($demande['id'], $adminId, $motif);
        if (!$rejected) {
            throw new RuntimeException('Cette demande de vérification a déjà été traitée.', 409);
        }

        Notification::ajouter(
            $demande['utilisateur_id'],
            'Vérification d\'identité rejetée',
            "Votre demande de vérification d'identité a été rejetée : {$motif}",
            'ALERTE'
        );

        return [
            'id'             => $demande['id'],
            'statut'         => 'REJETE',
            'motif_rejet'    => $motif,
            'utilisateur_id' => $demande['utilisateur_id'],
        ];
    }

    /**
     * Valide que le fichier CIP uploadé est soit une image autorisée, soit un PDF valide.
     *
     * @param array<string, mixed> $fichier
     * @return array{0: string, 1: string[], 2: int} [fichier_type, mimesAutorises, tailleMax]
     */
    private function validerFichierCip(array $fichier): array
    {
        $tmpName = $fichier['tmp_name'] ?? null;
        if (
            ($fichier['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_string($tmpName)
            || $tmpName === ''
            || !is_file($tmpName)
            || !is_readable($tmpName)
        ) {
            throw new InvalidArgumentException('Le fichier de la carte CIP est requis ou invalide.', 422);
        }

        if (isAllowedImage($fichier)) {
            return ['IMAGE', ['image/jpeg', 'image/png', 'image/webp'], self::IMAGE_MAX_OCTETS];
        }

        $extension = strtolower(pathinfo((string) ($fichier['name'] ?? ''), PATHINFO_EXTENSION));
        $taille = (int) ($fichier['size'] ?? 0);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpName);

        if ($extension === 'pdf' && $mime === 'application/pdf' && $taille > 0 && $taille <= self::PDF_MAX_OCTETS) {
            $contenu = file_get_contents($tmpName);
            if ($contenu !== false && isAllowedPDF($contenu, self::PDF_MAX_OCTETS)) {
                return ['PDF', ['application/pdf'], self::PDF_MAX_OCTETS];
            }
        }

        throw new InvalidArgumentException(
            'Fichier CIP invalide. Formats acceptés : JPG, PNG, WEBP (2 Mo max) ou PDF (5 Mo max).',
            422
        );
    }

    /**
     * Calcule l'empreinte HMAC-SHA256 du NPI pour contrôler l'unicité sans exposer la valeur.
     */
    private function computeNpiFingerprint(string $npi): string
    {
        return hash_hmac('sha256', $npi, (string) APP_KEY);
    }

    /**
     * Chiffre le NPI avec AES-256-GCM à partir d'une clé dérivée d'APP_KEY.
     */
    private function encryptNpi(string $npi): string
    {
        $key = hash('sha256', (string) APP_KEY, true);
        $iv = random_bytes(self::CIPHER_IV_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $npi,
            self::CIPHER_METHOD,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::CIPHER_TAG_BYTES
        );

        if ($ciphertext === false || strlen($tag) !== self::CIPHER_TAG_BYTES) {
            throw new RuntimeException('Impossible de chiffrer le numéro NPI.', 500);
        }

        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Déchiffre un NPI stocké en base.
     */
    private function decryptNpi(string $encoded): ?string
    {
        $raw = base64_decode($encoded, true);
        $headerLen = self::CIPHER_IV_BYTES + self::CIPHER_TAG_BYTES;
        if ($raw === false || strlen($raw) <= $headerLen) {
            return null;
        }

        $iv = substr($raw, 0, self::CIPHER_IV_BYTES);
        $tag = substr($raw, self::CIPHER_IV_BYTES, self::CIPHER_TAG_BYTES);
        $ciphertext = substr($raw, $headerLen);
        $key = hash('sha256', (string) APP_KEY, true);

        $plain = openssl_decrypt(
            $ciphertext,
            self::CIPHER_METHOD,
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        return $plain === false ? null : $plain;
    }

    /**
     * Notifie tous les administrateurs actifs lors d'une nouvelle soumission.
     *
     * @param array<string, mixed> $user
     */
    private function notifierAdministrateurs(array $user): void
    {
        $adminIds = $this->searchUtils->findActiveAdminIds();
        if ($adminIds === []) {
            return;
        }

        $identite = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));
        if ($identite === '') {
            $identite = (string) ($user['email'] ?? $user['id']);
        }

        Notification::ajouterPourPlusieurs(
            $adminIds,
            'Nouvelle vérification d\'identité',
            sprintf(
                "L'utilisateur %s (%s) a soumis sa pièce d'identité pour validation.",
                $identite,
                (string) $user['telephone']
            ),
            'INFO'
        );
    }

    private function requireExistingUser(string $utilisateurId): array
    {
        $user = $this->searchUtils->findById($utilisateurId);
        if ($user === null || $user['supprime_le'] !== null) {
            throw new RuntimeException('Utilisateur introuvable.', 404);
        }

        return $user;
    }

    private function requireDemande(string $verificationId): array
    {
        $demande = $this->searchUtils->findIdentityVerificationById($verificationId);
        if ($demande === null) {
            throw new RuntimeException('Demande de vérification introuvable.', 404);
        }

        return $demande;
    }

    private function buildSuspensionMessage(array $user): string
    {
        return !empty($user['motif_suspension'])
            ? 'Votre compte est suspendu : ' . $user['motif_suspension']
            : 'Votre compte est suspendu.';
    }
}
