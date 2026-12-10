<?php

namespace Vinted\Utils\Models;

use Ramsey\Uuid\Uuid;
use Throwable;
use Vinted\Core\Client;
use Vinted\Core\Request;

class Audit
{
    public const TYPES = ['CREATION', 'UPDATE', 'DELETE', 'NORMAL', 'ALERTE'];

    private const ACTION_MAX     = 250;
    private const IP_MAX         = 50;
    private const USER_AGENT_MAX = 100;

    /**
     * Enregistre une action utilisateur dans la table `audits`.
     *
     * @param array{
     *     action: string,
     *     detail?: mixed,
     *     type?: string,
     *     utilisateur_id?: ?string
     * } $data
     */
    public static function record(array $data, ?Request $request = null): ?string
    {
        $action = trim((string) ($data['action'] ?? ''));
        if ($action === '') {
            return null;
        }

        $type = strtoupper(trim((string) ($data['type'] ?? 'NORMAL')));
        if (!in_array($type, self::TYPES, true)) {
            $type = 'NORMAL';
        }

        $utilisateurId = $data['utilisateur_id'] ?? ($request?->user['user_id'] ?? null);
        if (is_string($utilisateurId)) {
            $utilisateurId = trim($utilisateurId) !== '' ? trim($utilisateurId) : null;
        } else {
            $utilisateurId = null;
        }

        $detail = null;
        if (array_key_exists('detail', $data) && $data['detail'] !== null) {
            $encoded = is_string($data['detail'])
                ? $data['detail']
                : json_encode($data['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $detail = $encoded !== false ? $encoded : null;
        }

        $ip = substr(Request::ip(), 0, self::IP_MAX);
        $rawUa = $request?->header('user-agent') ?? ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $userAgent = is_string($rawUa) && trim($rawUa) !== ''
            ? mb_substr(trim($rawUa), 0, self::USER_AGENT_MAX, 'UTF-8')
            : null;

        $id = Uuid::uuid4()->toString();

        try {
            Client::insert('audits', [
                'id'             => $id,
                'utilisateur_id' => $utilisateurId,
                'action'         => mb_substr($action, 0, self::ACTION_MAX, 'UTF-8'),
                'detail'         => $detail,
                'type'           => $type,
                'ip_adress'      => $ip !== '' ? $ip : null,
                'user_agent'     => $userAgent,
            ]);

            return $id;
        } catch (Throwable $e) {
            log_error('[Audit] Echec enregistrement', [
                'action'  => $action,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
