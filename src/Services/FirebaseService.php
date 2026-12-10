<?php

namespace Vinted\Services;

use Kreait\Firebase\JWT\Error\IdTokenVerificationFailed;
use Kreait\Firebase\JWT\IdTokenVerifier;

class FirebaseService
{
    private IdTokenVerifier $verifier;

    public function __construct()
    {
        $this->verifier = IdTokenVerifier::createWithProjectId(FIREBASE_ID);
    }

    public function verifyToken(string $token): array
    {
        try {
            $token = $this->verifier->verifyIdToken($token);
            return [
                'valid' => true,
                'claims' => $token->payload()
            ];
        } catch (IdTokenVerificationFailed $e) {
            return [
                'valid' => false,
                'claims' => null,
                'message' => $e->getMessage()
            ];
        }
    }
}
