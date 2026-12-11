<?php

namespace Vinted\Utils\Module\Annonce;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;

class ActionUtils
{
    public function transaction(callable $callback): mixed
    {
        return Client::transaction($callback);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createAnnonce(array $data): string
    {
        $id = $data['id'] ?? Uuid::uuid4()->toString();

        Client::insert('annonces', array_merge($data, ['id' => $id]));

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateAnnonceById(string $id, array $data): int
    {
        return Client::updateById('annonces', $id, $data);
    }

    /**
     * Insère ou met à jour la valeur d'un attribut dynamique pour une annonce.
     *
     * @param array{valeur: string, valeur_nombre: float|null, valeur_date: string|null} $data
     */
    public function upsertValeurAttribut(string $annonceId, string $attributId, array $data): void
    {
        $existingId = Client::scalar(
            'SELECT id FROM annonce_valeurs_attributs WHERE annonce_id = :annonce_id AND attribut_id = :attribut_id LIMIT 1',
            [
                ':annonce_id'  => $annonceId,
                ':attribut_id' => $attributId,
            ]
        );

        if (is_string($existingId) && $existingId !== '') {
            Client::updateById('annonce_valeurs_attributs', $existingId, $data);
            return;
        }

        Client::insert('annonce_valeurs_attributs', array_merge($data, [
            'id'          => Uuid::uuid4()->toString(),
            'annonce_id'  => $annonceId,
            'attribut_id' => $attributId,
        ]));
    }

    public function deleteValeursAttributsByAnnonceId(string $annonceId): int
    {
        return Client::delete(
            'annonce_valeurs_attributs',
            'annonce_id = :annonce_id',
            ['annonce_id' => $annonceId]
        );
    }

    /**
     * Enregistre ou met à jour l'IMEI d'une annonce de téléphone.
     */
    public function upsertImei(
        string $annonceId,
        string $imeiChiffre,
        string $imeiEmpreinte,
        ?string $empreinteActive
    ): void {
        $existingId = Client::scalar(
            'SELECT id FROM annonce_imei WHERE annonce_id = :annonce_id LIMIT 1',
            [':annonce_id' => $annonceId]
        );

        $payload = [
            'imei_chiffre'     => $imeiChiffre,
            'imei_empreinte'   => $imeiEmpreinte,
            'empreinte_active' => $empreinteActive,
        ];

        if (is_string($existingId) && $existingId !== '') {
            Client::updateById('annonce_imei', $existingId, $payload);
            return;
        }

        Client::insert('annonce_imei', array_merge($payload, [
            'id'         => Uuid::uuid4()->toString(),
            'annonce_id' => $annonceId,
        ]));
    }

    public function deleteImeiByAnnonceId(string $annonceId): int
    {
        return Client::delete(
            'annonce_imei',
            'annonce_id = :annonce_id',
            ['annonce_id' => $annonceId]
        );
    }

    public function activateImei(string $annonceId): void
    {
        Client::query(
            'UPDATE annonce_imei SET empreinte_active = imei_empreinte WHERE annonce_id = :annonce_id',
            [':annonce_id' => $annonceId]
        );
    }

    public function releaseImei(string $annonceId): void
    {
        Client::query(
            'UPDATE annonce_imei SET empreinte_active = NULL WHERE annonce_id = :annonce_id',
            [':annonce_id' => $annonceId]
        );
    }

    public function syncAnnonceAVideo(string $annonceId): void
    {
        $hasValidated = (int) Client::scalar(
            "SELECT COUNT(*) FROM annonce_videos WHERE annonce_id = :annonce_id AND statut = 'VALIDEE'",
            [':annonce_id' => $annonceId]
        ) > 0;

        Client::updateById('annonces', $annonceId, ['a_video' => $hasValidated ? 1 : 0]);
    }

    public function softDeleteAnnonce(string $annonceId): void
    {
        Client::query(
            'UPDATE annonces SET supprime_le = NOW() WHERE id = :id',
            [':id' => $annonceId]
        );
    }
}
