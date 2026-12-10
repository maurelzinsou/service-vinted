<?php

namespace Vinted\Utils\Models;

use Vinted\Core\Client;
use Vinted\Utils\Enum;

class Role
{
    public static function id(string $nom): string
    {
        return (string) Client::query("SELECT id FROM roles WHERE nom = :nom", [':nom' => $nom])->fetchColumn();
    }

    public static function nom(string $id): string
    {
        return (string) Client::scalar("SELECT nom FROM roles WHERE id = :id", [':id' => $id]);
    }

    public static function defaultRole(): string
    {
        $roleId = self::id(Enum::ROLES[0]);
        if ($roleId === '') {
            throw new \RuntimeException('Le rôle Utilisateur est introuvable.', 500);
        }
        return $roleId;
    }
}
