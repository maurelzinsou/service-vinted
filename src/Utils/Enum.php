<?php

namespace Vinted\Utils;

class Enum
{
    public const ANNONCE = [
        'etat' => ['NEUF', 'COMME_NEUF', 'BON_ETAT', 'ETAT_CORRECT', 'A_REPARER'],
        'statut' => ['BROUILLON', 'EN_ATTENTE', 'PUBLIEE', 'EN_PAUSE', 'RESERVEE', 'VENDUE', 'EXPIREE', 'REFUSEE'],
    ];

    public const ANNONCE_VIDEOS = [
        'statut' => ['EN_TRAITEMENT', 'EN_ATTENTE', 'VALIDEE', 'REFUSEE']
    ];

    public const ANNONCE_MISE_EN_AVANT = [
        'type'      => ['A_LA_UNE', 'TOP_CATEGORIE', 'VIDEO_VEDETTE'],
        'source'    => ['ABONNEMENT', 'ACHAT_UNITAIRE', 'ADMIN'],
        'statut'    => ['PLANIFIEE', 'ACTIVE', 'TERMINEE', 'ANNULEE']
    ];

    public const AUDITS = [
        'type'      => ['CREATION', 'UPDATE', 'DELETE', 'NORMAL', 'ALERTE', 'PARAMETRES']
    ];

    public const ATTRIBUTS_CATEGORIES = [
        'type'      => ['TEXTE', 'NOMBRE', 'LISTE', 'BOOLEEN', 'DATE']
    ];

    public const NOTIFICATIONS = [
        'type'      => ['INFO', 'SUCCES', 'ALERTE', 'ERREUR']
    ];

    public const PARAMETRES = [
        'type'      => ['ENTIER', 'DECIMAL', 'TEXTE', 'BOOLEEN']
    ];

    public const UTILISATEUR = [
        'fournisseur' =>    ['google', 'facebook', 'email'],
        'statut'      =>    ['ACTIF', 'SUSPENDUE']
    ];

    public const IDENTITE = [
        'fichier_type' =>   ['IMAGE', 'PDF'],
        'statut'       =>   ['EN_ATTENTE', 'VALIDE', 'REJETE']
    ];

    public const ROLES = ['UTILISATEUR', 'ADMINISTRATEUR', 'MODERATEUR'];
}
