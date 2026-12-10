<?php

namespace Vinted\Services\Auth;

use InvalidArgumentException;
use RuntimeException;
use Vinted\Utils\Module\Utilisateur\ActionUtils;
use Vinted\Utils\Module\Utilisateur\SearchUtils;

class CompletionService
{
    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;

    public function __construct(?SearchUtils $searchUtils = null, ?ActionUtils $actionUtils = null)
    {
        $this->searchUtils = $searchUtils ?? new SearchUtils();
        $this->actionUtils = $actionUtils ?? new ActionUtils();
    }

    /**
     * Vérifie si l'utilisateur a complété son profil (email, nom, prénom)
     * et retourne la liste des champs manquants ainsi que les valeurs actuelles.
     *
     * @return array{
     *     is_complete: bool,
     *     champs_manquants: string[],
     *     profil: array{email: string|null, nom: string|null, prenom: string|null}
     * }
     */
    public function isComplete(string $utilisateurId): array
    {
        $user = $this->requireActiveOrExistingUser($utilisateurId);
        $missing = $this->detectMissingProfileFields($user);

        return [
            'is_complete'      => $missing === [],
            'champs_manquants' => $missing,
            'profil'           => [
                'email'  => $this->normalizeNullableString($user['email'] ?? null),
                'nom'    => $this->normalizeNullableString($user['nom'] ?? null),
                'prenom' => $this->normalizeNullableString($user['prenom'] ?? null),
            ],
        ];
    }

    /**
     * Complète les informations manquantes du profil utilisateur (email, nom, prénom).
     *
     * @param array<string, mixed> $data
     * @return array{
     *     is_complete: bool,
     *     champs_manquants: string[],
     *     profil: array{email: string, nom: string, prenom: string}
     * }
     */
    public function complete(string $utilisateurId, array $data): array
    {
        $user = $this->requireActiveOrExistingUser($utilisateurId);

        $currentEmail  = $this->normalizeNullableString($user['email'] ?? null);
        $currentNom    = $this->normalizeNullableString($user['nom'] ?? null);
        $currentPrenom = $this->normalizeNullableString($user['prenom'] ?? null);

        $updates = [];

        if (array_key_exists('email', $data)) {
            $email = $this->validateEmail($data['email']);
            if ($email !== $currentEmail) {
                if ($this->searchUtils->emailExistsForOtherUser($email, $utilisateurId)) {
                    throw new RuntimeException('Cette adresse email est déjà utilisée.', 409);
                }
                $updates['email'] = $email;
            }
            $finalEmail = $email;
        } elseif ($currentEmail !== null) {
            $finalEmail = $currentEmail;
        } else {
            throw new InvalidArgumentException('L\'adresse email est requise pour compléter votre profil.', 422);
        }

        if (array_key_exists('nom', $data)) {
            $nom = $this->validateNameField($data['nom'], 'Le nom');
            if ($nom !== $currentNom) {
                $updates['nom'] = $nom;
            }
            $finalNom = $nom;
        } elseif ($currentNom !== null) {
            $finalNom = $currentNom;
        } else {
            throw new InvalidArgumentException('Le nom est requis pour compléter votre profil.', 422);
        }

        if (array_key_exists('prenom', $data)) {
            $prenom = $this->validateNameField($data['prenom'], 'Le prénom');
            if ($prenom !== $currentPrenom) {
                $updates['prenom'] = $prenom;
            }
            $finalPrenom = $prenom;
        } elseif ($currentPrenom !== null) {
            $finalPrenom = $currentPrenom;
        } else {
            throw new InvalidArgumentException('Le prénom est requis pour compléter votre profil.', 422);
        }

        if ($updates !== []) {
            $this->actionUtils->updateById($utilisateurId, $updates);
        }

        return [
            'is_complete'      => true,
            'champs_manquants' => [],
            'profil'           => [
                'email'  => $finalEmail,
                'nom'    => $finalNom,
                'prenom' => $finalPrenom,
            ],
        ];
    }

    /**
     * Vérifie si le compte utilisateur dispose déjà d'un mot de passe défini.
     *
     * @return array{is_secure: bool, fournisseur: string|null}
     */
    public function isSecure(string $utilisateurId): array
    {
        $security = $this->requireSecurityState($utilisateurId);
        $hasPassword = is_string($security['password'] ?? null) && $security['password'] !== '';

        return [
            'is_secure'   => $hasPassword,
            'fournisseur' => $security['fournisseur'] ?? null,
        ];
    }

    /**
     * Permet à un utilisateur inscrit via un fournisseur social (Google/Facebook)
     * d'ajouter un mot de passe à son compte s'il n'en possède pas encore.
     *
     * @param array<string, mixed> $data
     * @return array{is_secure: bool, fournisseur: string|null}
     */
    public function secure(string $utilisateurId, array $data): array
    {
        $security = $this->requireSecurityState($utilisateurId);

        if (is_string($security['password'] ?? null) && $security['password'] !== '') {
            throw new RuntimeException('Ce compte dispose déjà d\'un mot de passe.', 409);
        }

        $password = $data['password'] ?? null;
        if (!is_string($password) || trim($password) === '' || mb_strlen($password, 'UTF-8') < 8) {
            throw new InvalidArgumentException('Le mot de passe doit contenir au moins 8 caractères.', 422);
        }

        if (array_key_exists('password_confirmation', $data)) {
            if (!is_string($data['password_confirmation']) || $data['password_confirmation'] !== $password) {
                throw new InvalidArgumentException('La confirmation du mot de passe ne correspond pas.', 422);
            }
        }

        $this->actionUtils->updateById($utilisateurId, [
            'password' => password_hash($password, PASSWORD_BCRYPT),
        ]);

        return [
            'is_secure'   => true,
            'fournisseur' => $security['fournisseur'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requireActiveOrExistingUser(string $utilisateurId): array
    {
        $id = trim($utilisateurId);
        if ($id === '') {
            throw new InvalidArgumentException('Identifiant utilisateur invalide.', 401);
        }

        $user = $this->searchUtils->findById($id);
        if ($user === null || ($user['supprime_le'] ?? null) !== null) {
            throw new RuntimeException('Utilisateur introuvable.', 404);
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireSecurityState(string $utilisateurId): array
    {
        $id = trim($utilisateurId);
        if ($id === '') {
            throw new InvalidArgumentException('Identifiant utilisateur invalide.', 401);
        }

        $security = $this->searchUtils->findSecurityStateById($id);
        if ($security === null || ($security['supprime_le'] ?? null) !== null) {
            throw new RuntimeException('Utilisateur introuvable.', 404);
        }

        return $security;
    }

    /**
     * @param array<string, mixed> $user
     * @return string[]
     */
    private function detectMissingProfileFields(array $user): array
    {
        $missing = [];

        foreach (['email', 'nom', 'prenom'] as $field) {
            if ($this->normalizeNullableString($user[$field] ?? null) === null) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        return $trimmed === '' ? null : $trimmed;
    }

    private function validateEmail(mixed $rawEmail): string
    {
        if (!is_string($rawEmail)) {
            throw new InvalidArgumentException('Adresse email invalide.', 422);
        }

        $email = mb_strtolower(trim($rawEmail), 'UTF-8');
        if ($email === '' || mb_strlen($email, 'UTF-8') > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Adresse email invalide.', 422);
        }

        return $email;
    }

    private function validateNameField(mixed $rawValue, string $label): string
    {
        $value = is_string($rawValue) ? trim($rawValue) : '';
        if ($value === '' || mb_strlen($value, 'UTF-8') > 80) {
            throw new InvalidArgumentException($label . ' est requis (80 caractères maximum).', 422);
        }

        return $value;
    }
}
