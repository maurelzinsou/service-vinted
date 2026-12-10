<?php

namespace Vinted\Services\Auth;

use InvalidArgumentException;
use RuntimeException;
use Vinted\Utils\Enum;
use Vinted\Utils\Models\AuthToken;
use Vinted\Utils\Models\Role;
use Vinted\Utils\Module\Utilisateur\ActionUtils;
use Vinted\Utils\Module\Utilisateur\SearchUtils;

class RegisterService
{
    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;

    public function __construct(?SearchUtils $searchUtils = null, ?ActionUtils $actionUtils = null)
    {
        $this->searchUtils = $searchUtils ?? new SearchUtils();
        $this->actionUtils = $actionUtils ?? new ActionUtils();
    }

    /**
     * Inscrit un nouvel utilisateur par email et mot de passe.
     *
     * Valide les données d'entrée, vérifie la disponibilité de l'email,
     * crée l'utilisateur avec le rôle `Utilisateur` et le fournisseur `email`,
     * génère les tokens (access + refresh) et dépose le refresh token en cookie HttpOnly.
     *
     * @param array<string, mixed> $data Données d'inscription (`email`, `password`, `nom`, `prenom`).
     * @return array{access_token: string, expires_at: string, email: string, is_new: bool}
     */
    public function registerWithEmail(array $data): array
    {
        [$email, $password, $nom, $prenom] = $this->validateEmailRegistrationData($data);

        if ($this->searchUtils->emailExists($email)) {
            throw new RuntimeException('Cette adresse email est déjà utilisée.', 409);
        }

        $roleId = Role::defaultRole();

        $userId = $this->actionUtils->create([
            'role_id'     => $roleId,
            'fournisseur' => 'email',
            'email'       => $email,
            'nom'         => $nom,
            'prenom'      => $prenom,
            'password'    => password_hash($password, PASSWORD_BCRYPT),
        ]);

        return $this->issueSessionTokens($userId, $email, true);
    }

    /**
     * Authentifie ou crée un compte social à partir des claims d'un token Firebase (Google ou Facebook).
     *
     * Si un compte existe déjà (via `firebase_id` ou `email`), l'utilisateur est connecté
     * directement (`is_new => false`). Sinon, le compte est créé sans mot de passe (`is_new => true`).
     *
     * @param array<string, mixed> $claims      Payload décodé du token Firebase.
     * @param string               $fournisseur Fournisseur social ('google' ou 'facebook').
     * @return array{access_token: string, expires_at: string, email: string|null, is_new: bool}
     */
    public function createFromFirebase(array $claims, string $fournisseur): array
    {
        $fournisseur = mb_strtolower(trim($fournisseur), 'UTF-8');
        if (!in_array($fournisseur, ['google', 'facebook'], true)) {
            throw new InvalidArgumentException('Fournisseur social non supporté. Utilisez google ou facebook.', 422);
        }

        $rawFirebaseId = $claims['sub'] ?? $claims['user_id'] ?? null;
        $firebaseId = is_string($rawFirebaseId) ? trim($rawFirebaseId) : '';
        if ($firebaseId === '' || strlen($firebaseId) > 128) {
            throw new InvalidArgumentException('Identifiant Firebase invalide ou manquant.', 422);
        }

        $email = $this->extractOptionalFirebaseEmail($claims);

        $existingUser = $this->searchUtils->findByFirebaseId($firebaseId);
        if ($existingUser === null && $email !== null) {
            $existingUser = $this->searchUtils->findByEmail($email);
        }

        if ($existingUser !== null) {
            return $this->loginExistingFirebaseUser($existingUser, $firebaseId, $email);
        }

        $nom = null;
        if (isset($claims['name']) && is_string($claims['name'])) {
            $candidateNom = trim($claims['name']);
            if ($candidateNom !== '') {
                $nom = mb_substr($candidateNom, 0, 80, 'UTF-8');
            }
        }

        $photo = null;
        if (isset($claims['picture']) && is_string($claims['picture'])) {
            $candidatePhoto = trim($claims['picture']);
            if ($candidatePhoto !== '' && mb_strlen($candidatePhoto, 'UTF-8') <= 255) {
                $photo = $candidatePhoto;
            }
        }

        $roleId = Role::defaultRole();

        $userId = $this->actionUtils->create([
            'role_id'               => $roleId,
            'firebase_id'           => $firebaseId,
            'fournisseur'           => $fournisseur,
            'email'                 => $email,
            'nom'                   => $nom,
            'photo'                 => $photo,
            'password'              => null,
            'derniere_connexion_le' => date('Y-m-d H:i:s'),
        ]);

        return $this->issueSessionTokens($userId, $email, true);
    }

    /**
     * Connecte directement un utilisateur existant lors d'une authentification Firebase.
     *
     * @param array<string, mixed> $existingUser
     * @return array{access_token: string, expires_at: string, email: string|null, is_new: bool}
     */
    private function loginExistingFirebaseUser(array $existingUser, string $firebaseId, ?string $email): array
    {
        if ($existingUser['supprime_le'] !== null) {
            throw new RuntimeException('Ce compte a été supprimé.', 403);
        }

        if (($existingUser['statut'] ?? '') !== 'ACTIF') {
            $motif = !empty($existingUser['motif_suspension'])
                ? 'Votre compte est suspendu : ' . $existingUser['motif_suspension']
                : 'Votre compte est suspendu.';
            throw new RuntimeException($motif, 403);
        }

        $updates = ['derniere_connexion_le' => date('Y-m-d H:i:s')];
        if (empty($existingUser['firebase_id'])) {
            $updates['firebase_id'] = $firebaseId;
        }
        $this->actionUtils->updateById($existingUser['id'], $updates);

        return $this->issueSessionTokens(
            $existingUser['id'],
            $existingUser['email'] ?? $email,
            false
        );
    }

    /**
     * Génère les tokens d'authentification, dépose le refresh token en cookie et formate la réponse.
     *
     * @return array{access_token: string, expires_at: string, email: string|null, is_new: bool}
     */
    private function issueSessionTokens(string $userId, ?string $email, bool $isNew): array
    {
        $tokens = AuthToken::createToken($userId, true);
        if ($tokens === false || empty($tokens['refresh_token'])) {
            throw new RuntimeException('Impossible de générer les tokens d\'authentification.', 500);
        }

        AuthToken::setRefreshCookie($tokens['refresh_token']);

        return [
            'access_token' => $tokens['access_token'],
            'expires_at'   => $tokens['expires_at'],
            'email'        => $email,
            'is_new'       => $isNew,
        ];
    }

    /**
     * Extrait et valide l'email optionnel depuis les claims Firebase.
     *
     * @param array<string, mixed> $claims
     */
    private function extractOptionalFirebaseEmail(array $claims): ?string
    {
        if (!isset($claims['email']) || !is_string($claims['email'])) {
            return null;
        }

        $email = mb_strtolower(trim($claims['email']), 'UTF-8');
        if ($email === '') {
            return null;
        }

        if (mb_strlen($email, 'UTF-8') > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Adresse email Firebase invalide.', 422);
        }

        return $email;
    }

    /**
     * Valide et normalise les données d'inscription par email.
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string, 2: string, 3: string} [email, password, nom, prenom]
     */
    private function validateEmailRegistrationData(array $data): array
    {
        $rawEmail = $data['email'] ?? null;
        if (!is_string($rawEmail)) {
            throw new InvalidArgumentException('Adresse email invalide.', 422);
        }

        $email = mb_strtolower(trim($rawEmail), 'UTF-8');
        if ($email === '' || mb_strlen($email, 'UTF-8') > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Adresse email invalide.', 422);
        }

        $password = $data['password'] ?? null;
        if (!is_string($password) || trim($password) === '' || mb_strlen($password, 'UTF-8') < 8) {
            throw new InvalidArgumentException('Le mot de passe doit contenir au moins 8 caractères.', 422);
        }

        $rawNom = $data['nom'] ?? null;
        $nom = is_string($rawNom) ? trim($rawNom) : '';
        if ($nom === '' || mb_strlen($nom, 'UTF-8') > 80) {
            throw new InvalidArgumentException('Le nom est requis (80 caractères maximum).', 422);
        }

        $rawPrenom = $data['prenom'] ?? null;
        $prenom = is_string($rawPrenom) ? trim($rawPrenom) : '';
        if ($prenom === '' || mb_strlen($prenom, 'UTF-8') > 80) {
            throw new InvalidArgumentException('Le prénom est requis (80 caractères maximum).', 422);
        }

        return [$email, $password, $nom, $prenom];
    }
}
