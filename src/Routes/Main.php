<?php

namespace Vinted\Routes;

use Vinted\Controllers\AnnonceController;
use Vinted\Controllers\AuthController;
use Vinted\Controllers\CatalogueController;
use Vinted\Controllers\EtatController;
use Vinted\Controllers\ModerationController;
use Vinted\Controllers\ParametreController;
use Vinted\Controllers\PrixController;
use Vinted\Controllers\TestController;
use Vinted\Controllers\VerificationController;

class Main
{
    public static function routes(): array
    {
        return array_merge(
            self::test(),
            self::auth(),
            self::verification(),
            self::adminVerification(),
            self::catalogue(),
            self::adminCatalogue(),
            self::parametre(),
            self::adminParametre(),
            self::prix(),
            self::annonce(),
            self::adminModeration()
        );
    }

    private static function test(): array
    {
        return [
            ['GET', '/', [TestController::class, 'test']]
        ];
    }

    private static function auth(): array
    {
        return [
            ['POST', '/auth/register',      [AuthController::class, 'register']],
            ['POST', '/auth/login',         [AuthController::class, 'login']],
            ['POST', '/auth/social',        [AuthController::class, 'social']],
            ['POST', '/auth/refresh',       [AuthController::class, 'refresh']],
            ['GET',  '/auth/is-connected',  [AuthController::class, 'isConnected']],
            ['POST', '/auth/logout',        [AuthController::class, 'logout'],      ['auth']],
            ['GET',  '/auth/is-complete',   [AuthController::class, 'isComplete'],  ['auth']],
            ['POST', '/auth/complete',      [AuthController::class, 'complete'],    ['auth', 'statut']],
            ['GET',  '/auth/is-secure',     [AuthController::class, 'isSecure'],    ['auth']],
            ['POST', '/auth/secure',        [AuthController::class, 'secure'],      ['auth', 'statut']],
        ];
    }

    private static function verification(): array
    {
        return [
            ['GET',  '/verification/telephone',                 [VerificationController::class, 'statutTelephone'],       ['auth']],
            ['POST', '/verification/telephone/envoyer',         [VerificationController::class, 'envoyerCodeTelephone'],  ['auth', 'statut']],
            ['POST', '/verification/telephone/envoyer/nouveau', [VerificationController::class, 'renvoyerCodeTelephone'], ['auth', 'statut']],
            ['POST', '/verification/telephone/confirmer',       [VerificationController::class, 'confirmerCodeTelephone'],['auth', 'statut']],
            ['POST', '/verification/identite',                  [VerificationController::class, 'soumettreIdentite'],     ['auth', 'statut']],
            ['GET',  '/verification/identite',                  [VerificationController::class, 'statutIdentite'],        ['auth']],
        ];
    }

    private static function adminVerification(): array
    {
        $adminMiddlewares = ['auth', 'statut', 'role:ADMINISTRATEUR|MODERATEUR'];

        return [
            ['GET',  '/admin/verifications-identite',              [VerificationController::class, 'listerIdentites'],  $adminMiddlewares],
            ['GET',  '/admin/verifications-identite/{id}',         [VerificationController::class, 'detailIdentite'],  $adminMiddlewares],
            ['POST', '/admin/verifications-identite/{id}/valider', [VerificationController::class, 'validerIdentite'], $adminMiddlewares],
            ['POST', '/admin/verifications-identite/{id}/rejeter', [VerificationController::class, 'rejeterIdentite'], $adminMiddlewares],
        ];
    }

    private static function catalogue(): array
    {
        return [
            ['GET', '/categories',        [CatalogueController::class, 'arbrePublic']],
            ['GET', '/categories/{slug}', [CatalogueController::class, 'detailPublic']],
        ];
    }

    private static function adminCatalogue(): array
    {
        $adminMiddlewares = ['auth', 'statut', 'role:ADMINISTRATEUR'];

        return [
            ['GET',    '/admin/categories',                      [CatalogueController::class, 'listerAdmin'],         $adminMiddlewares],
            ['PUT',    '/admin/categories/ordre',                [CatalogueController::class, 'reordonner'],          $adminMiddlewares],
            ['GET',    '/admin/categories/{id}',                 [CatalogueController::class, 'detailAdmin'],         $adminMiddlewares],
            ['POST',   '/admin/categories',                      [CatalogueController::class, 'creer'],               $adminMiddlewares],
            ['PUT',    '/admin/categories/{id}',                 [CatalogueController::class, 'modifier'],            $adminMiddlewares],
            ['PATCH',  '/admin/categories/{id}/statut',          [CatalogueController::class, 'changerStatut'],       $adminMiddlewares],
            ['DELETE', '/admin/categories/{id}',                 [CatalogueController::class, 'supprimer'],           $adminMiddlewares],
            ['GET',    '/admin/categories/{id}/attributs',       [CatalogueController::class, 'listerAttributs'],     $adminMiddlewares],
            ['POST',   '/admin/categories/{id}/attributs',       [CatalogueController::class, 'creerAttribut'],       $adminMiddlewares],
            ['PUT',    '/admin/categories/{id}/attributs/ordre', [CatalogueController::class, 'reordonnerAttributs'], $adminMiddlewares],
            ['PUT',    '/admin/attributs/{id}',                  [CatalogueController::class, 'modifierAttribut'],    $adminMiddlewares],
            ['DELETE', '/admin/attributs/{id}',                  [CatalogueController::class, 'supprimerAttribut'],   $adminMiddlewares],
        ];
    }

    private static function parametre(): array
    {
        return [
            ['GET', '/parametres/publics', [ParametreController::class, 'publics']],
        ];
    }

    private static function adminParametre(): array
    {
        $adminMiddlewares = ['auth', 'statut', 'role:ADMINISTRATEUR'];

        return [
            ['GET', '/admin/parametres',                  [ParametreController::class, 'listerAdmin'],       $adminMiddlewares],
            ['PUT', '/admin/parametres',                  [ParametreController::class, 'modifierPlusieurs'], $adminMiddlewares],
            ['GET', '/admin/parametres/{cle}/historique', [ParametreController::class, 'historique'],        $adminMiddlewares],
            ['GET', '/admin/parametres/{cle}',            [ParametreController::class, 'detailAdmin'],       $adminMiddlewares],
            ['PUT', '/admin/parametres/{cle}',            [ParametreController::class, 'modifier'],          $adminMiddlewares],
        ];
    }

    private static function prix(): array
    {
        return [
            ['POST', '/prix/simuler', [PrixController::class, 'simuler'], ['auth']],
        ];
    }

    private static function annonce(): array
    {
        $vendeurVerifie = ['auth', 'statut', 'telephone', 'identite'];
        $utilisateur    = ['auth', 'statut'];

        return [
            ['POST',   '/annonces',                             [AnnonceController::class, 'creer'],            $vendeurVerifie],
            ['PUT',    '/annonces/{id}',                        [AnnonceController::class, 'modifier'],         $vendeurVerifie],
            ['POST',   '/annonces/{id}/soumettre',              [AnnonceController::class, 'soumettre'],        $vendeurVerifie],
            ['POST',   '/annonces/{id}/pause',                  [EtatController::class,    'pause'],            $vendeurVerifie],
            ['POST',   '/annonces/{id}/reprendre',              [EtatController::class,    'reprendre'],        $vendeurVerifie],
            ['POST',   '/annonces/{id}/renouveler',             [EtatController::class,    'renouveler'],       $vendeurVerifie],
            ['DELETE', '/annonces/{id}',                        [EtatController::class,    'supprimer'],        $utilisateur],
            ['POST',   '/annonces/{id}/images',                 [AnnonceController::class, 'ajouterImage'],     $vendeurVerifie],
            ['PUT',    '/annonces/{id}/images/ordre',           [AnnonceController::class, 'reordonnerImages'], $vendeurVerifie],
            ['DELETE', '/annonces/{id}/images/{imageId}',       [AnnonceController::class, 'supprimerImage'],   $vendeurVerifie],
            ['POST',   '/annonces/{id}/video/autorisation',     [AnnonceController::class, 'autoriserVideo'],   $vendeurVerifie],
            ['POST',   '/annonces/{id}/video/{videoId}/apercu', [AnnonceController::class, 'apercuVideo'],      $vendeurVerifie],
            ['POST',   '/annonces/{id}/video/{videoId}/confirmer',[AnnonceController::class, 'confirmerVideo'], $vendeurVerifie],
            ['DELETE', '/annonces/{id}/video/{videoId}',        [AnnonceController::class, 'supprimerVideo'],   $vendeurVerifie],
            ['GET',    '/mes-annonces',                         [AnnonceController::class, 'mesAnnonces'],      $utilisateur],
            ['GET',    '/mes-annonces/compteurs',               [EtatController::class,    'compteurs'],        $utilisateur],
            ['GET',    '/mes-annonces/{id}',                    [AnnonceController::class, 'monAnnonceDetail'], $utilisateur],
        ];
    }

    private static function adminModeration(): array
    {
        $modMiddlewares = ['auth', 'statut', 'role:ADMINISTRATEUR|MODERATEUR'];

        return [
            ['GET',  '/admin/moderation/compteurs',             [ModerationController::class, 'compteurs'],      $modMiddlewares],
            ['GET',  '/admin/moderation/motifs',                [ModerationController::class, 'motifs'],         $modMiddlewares],
            ['GET',  '/admin/moderation/annonces',              [ModerationController::class, 'listerAnnonces'], $modMiddlewares],
            ['GET',  '/admin/moderation/annonces/{id}',         [ModerationController::class, 'detailAnnonce'],  $modMiddlewares],
            ['POST', '/admin/moderation/annonces/{id}/valider', [ModerationController::class, 'validerAnnonce'], $modMiddlewares],
            ['POST', '/admin/moderation/annonces/{id}/refuser', [ModerationController::class, 'refuserAnnonce'], $modMiddlewares],
            ['POST', '/admin/moderation/annonces/{id}/retirer', [ModerationController::class, 'retirerAnnonce'], $modMiddlewares],
            ['GET',  '/admin/moderation/videos',                [ModerationController::class, 'listerVideos'],   $modMiddlewares],
            ['GET',  '/admin/moderation/videos/{id}',           [ModerationController::class, 'detailVideo'],    $modMiddlewares],
            ['POST', '/admin/moderation/videos/{id}/valider',   [ModerationController::class, 'validerVideo'],   $modMiddlewares],
            ['POST', '/admin/moderation/videos/{id}/refuser',   [ModerationController::class, 'refuserVideo'],   $modMiddlewares],
        ];
    }
}
