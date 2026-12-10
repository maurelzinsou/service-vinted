<?php

namespace Vinted\Services\Auth;

use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Vinted\Services\SmsService;
use Vinted\Services\WhatsAppService;
use Vinted\Utils\DateUtils;
use Vinted\Utils\PhoneUtils;
use Vinted\Utils\StringUtils;
use Vinted\Utils\Module\Utilisateur\ActionUtils;
use Vinted\Utils\Module\Utilisateur\SearchUtils;

class VerificationTelephoneService
{
    private const EXPIRATION_MINUTES   = 10;
    private const CODE_LENGTH          = 6;
    private const MAX_PAR_MINUTE       = 1;
    private const MAX_PAR_HEURE        = 3;
    private const MAX_TENTATIVES       = 5;
    private const CANAUX_AUTORISES     = ['sms', 'whatsapp'];

    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;
    private ?SmsService $smsService;
    private ?WhatsAppService $whatsAppService;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?ActionUtils $actionUtils = null,
        ?SmsService $smsService = null,
        ?WhatsAppService $whatsAppService = null
    ) {
        $this->searchUtils     = $searchUtils ?? new SearchUtils();
        $this->actionUtils     = $actionUtils ?? new ActionUtils();
        $this->smsService      = $smsService;
        $this->whatsAppService = $whatsAppService;
    }

    /**
     * Vérifie si l'utilisateur a déjà validé son numéro de téléphone.
     */
    public function isValide(string $utilisateurId): bool
    {
        $user = $this->requireExistingUser($utilisateurId);

        return !empty($user['telephone']) && !empty($user['telephone_verifie_le']);
    }

    /**
     * Envoie un code de vérification à 6 chiffres par SMS (par défaut) ou WhatsApp.
     *
     * Normalise le numéro béninois en E.164 (+22901XXXXXXXX), applique la limitation
     * d'envois (1/minute, 3/heure), invalide les anciens codes, stocke le hash valable
     * 10 minutes, envoie le message et supprime la ligne si l'envoi échoue.
     *
     * @return array{telephone: string, canal: string, expire_le: string}
     */
    public function envoyerCode(string $utilisateurId, string $telephone, string $canal = 'sms'): array
    {
        $canal = mb_strtolower(trim($canal), 'UTF-8');
        if (!in_array($canal, self::CANAUX_AUTORISES, true)) {
            throw new InvalidArgumentException('Canal d\'envoi invalide. Utilisez sms ou whatsapp.', 422);
        }

        $user = $this->requireActiveUnverifiedUser($utilisateurId);

        $e164 = PhoneUtils::formatBeninE164($telephone);
        if ($e164 === null) {
            throw new InvalidArgumentException(
                'Numéro de téléphone invalide. Format béninois attendu : 10 chiffres commençant par 01.',
                422
            );
        }

        if ($this->searchUtils->telephoneExists($e164)) {
            throw new RuntimeException('Ce numéro de téléphone est déjà utilisé par un autre compte.', 409);
        }

        $stats = $this->searchUtils->getPhoneVerificationRateStats($user['id']);
        if ($stats['last_minute'] >= self::MAX_PAR_MINUTE) {
            throw new RuntimeException('Veuillez patienter 1 minute avant de demander un nouveau code.', 429);
        }
        if ($stats['last_hour'] >= self::MAX_PAR_HEURE) {
            throw new RuntimeException('Limite d\'envois atteinte (3 maximum par heure). Réessayez plus tard.', 429);
        }

        $code = StringUtils::randomCode(self::CODE_LENGTH, true);
        $codeHash = password_hash($code, PASSWORD_BCRYPT);
        $expireLe = DateUtils::expiryString(self::EXPIRATION_MINUTES);

        $verificationId = $this->actionUtils->createPhoneVerification(
            $user['id'],
            $e164,
            $codeHash,
            $expireLe
        );

        [$envoye, $erreurEnvoi] = $this->dispatchCode($canal, $e164, $code);

        if (!$envoye) {
            $this->actionUtils->deletePhoneVerification($verificationId);
            throw new RuntimeException(
                $erreurEnvoi ?: 'Impossible d\'envoyer le code de vérification.',
                502
            );
        }

        return [
            'telephone' => $e164,
            'canal'     => $canal,
            'expire_le' => $expireLe,
        ];
    }

    /**
     * Vérifie le code saisi par l'utilisateur et valide son numéro dans une transaction.
     *
     * Bloque après 5 tentatives échouées. Le numéro n'est écrit dans `utilisateurs`
     * qu'une fois confirmé afin de ne jamais bloquer un autre utilisateur.
     *
     * @return array{telephone: string, telephone_verifie: bool}
     */
    public function confirmerCode(string $utilisateurId, string $code): array
    {
        $code = trim($code);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            throw new InvalidArgumentException('Le code de vérification doit contenir exactement 6 chiffres.', 422);
        }

        $user = $this->requireActiveUnverifiedUser($utilisateurId);

        $verification = $this->searchUtils->findLatestActivePhoneVerification($user['id']);
        if ($verification === null) {
            throw new RuntimeException('Aucun code actif ou code expiré. Veuillez demander un nouveau code.', 404);
        }

        if ((int) $verification['tentatives'] >= self::MAX_TENTATIVES) {
            throw new RuntimeException(
                'Nombre maximal de tentatives atteint (5). Veuillez demander un nouveau code.',
                429
            );
        }

        if (!password_verify($code, $verification['code_hash'])) {
            $attempts = $this->actionUtils->registerFailedPhoneAttempt($verification['id'], self::MAX_TENTATIVES);
            if ($attempts >= self::MAX_TENTATIVES) {
                throw new RuntimeException(
                    'Code incorrect. Nombre maximal de tentatives atteint (5), veuillez demander un nouveau code.',
                    429
                );
            }

            $restantes = self::MAX_TENTATIVES - $attempts;
            throw new RuntimeException("Code de vérification incorrect. {$restantes} tentative(s) restante(s).", 422);
        }

        if ($this->searchUtils->telephoneExists($verification['telephone'])) {
            throw new RuntimeException('Ce numéro de téléphone est déjà utilisé par un autre compte.', 409);
        }

        try {
            $confirmed = $this->actionUtils->confirmPhoneVerification(
                $verification['id'],
                $user['id'],
                $verification['telephone']
            );
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new RuntimeException('Ce numéro de téléphone est déjà utilisé par un autre compte.', 409, $e);
            }
            throw $e;
        }

        if (!$confirmed) {
            throw new RuntimeException('Ce code a expiré ou a déjà été utilisé.', 409);
        }

        return [
            'telephone'         => $verification['telephone'],
            'telephone_verifie' => true,
        ];
    }

    /**
     * Envoie le code via le canal choisi (SMS ou WhatsApp).
     *
     * @return array{0: bool, 1: ?string} [succès, message d'erreur éventuel]
     */
    private function dispatchCode(string $canal, string $e164, string $code): array
    {
        if ($canal === 'whatsapp') {
            $service = $this->whatsAppService ??= new WhatsAppService();
            $ok = $service->envoyerCodeVerification($e164, $code, self::EXPIRATION_MINUTES);
            return [$ok, $service->derniereErreur()];
        }

        $service = $this->smsService ??= new SmsService();
        $ok = $service->envoyerCodeVerification($e164, $code, self::EXPIRATION_MINUTES);
        return [$ok, $service->derniereErreur()];
    }

    /**
     * Charge l'utilisateur et vérifie qu'il existe et n'est pas supprimé.
     *
     * @return array<string, mixed>
     */
    private function requireExistingUser(string $utilisateurId): array
    {
        $user = $this->searchUtils->findById($utilisateurId);
        if ($user === null || $user['supprime_le'] !== null) {
            throw new RuntimeException('Utilisateur introuvable.', 404);
        }

        return $user;
    }

    /**
     * Vérifie que l'utilisateur existe, est actif et n'a pas encore vérifié son téléphone.
     *
     * @return array<string, mixed>
     */
    private function requireActiveUnverifiedUser(string $utilisateurId): array
    {
        $user = $this->requireExistingUser($utilisateurId);

        if (($user['statut'] ?? '') !== 'ACTIF') {
            $motif = !empty($user['motif_suspension'])
                ? 'Votre compte est suspendu : ' . $user['motif_suspension']
                : 'Votre compte est suspendu.';
            throw new RuntimeException($motif, 403);
        }

        if (!empty($user['telephone']) && !empty($user['telephone_verifie_le'])) {
            throw new RuntimeException('Votre numéro de téléphone est déjà vérifié.', 409);
        }

        return $user;
    }
}
