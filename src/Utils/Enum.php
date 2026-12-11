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

    public const MODERATION = [
        'motifs' => [
            'annonce' => [
                ['code' => 'coordonnees_interdites',        'libelle' => 'Présence de coordonnées personnelles (téléphone, email, lien)'],
                ['code' => 'photos_non_conformes',          'libelle' => 'Photos floues, incomplètes ou non conformes'],
                ['code' => 'article_interdit',              'libelle' => 'Article interdit ou non autorisé sur la plateforme'],
                ['code' => 'informations_incompletes',      'libelle' => 'Description ou attributs obligatoires incomplets/erronés'],
                ['code' => 'prix_incoherent',               'libelle' => 'Prix manifestement incohérent'],
                ['code' => 'contrefacon_suspectee',         'libelle' => 'Suspicion de contrefaçon ou produit non authentique'],
                ['code' => 'peremption_trop_proche',        'libelle' => 'Date de péremption trop proche ou expirée'],
                ['code' => 'autre',                         'libelle' => 'Autre motif (préciser en commentaire)'],
            ],
            'video' => [
                ['code' => 'format_non_vertical',           'libelle' => 'Format non vertical ou cadrage incorrect'],
                ['code' => 'qualite_insuffisante',          'libelle' => 'Vidéo floue, sombre ou illisible'],
                ['code' => 'contenu_inapproprie',           'libelle' => 'Contenu inapproprié ou choquant'],
                ['code' => 'coordonnees_visibles',          'libelle' => 'Coordonnées ou publicité externe visibles dans la vidéo'],
                ['code' => 'hors_sujet',                    'libelle' => 'La vidéo ne correspond pas à l\'article de l\'annonce'],
                ['code' => 'autre',                         'libelle' => 'Autre motif (préciser en commentaire)'],
            ],
        ],
    ];

    public const ROLES = ['UTILISATEUR', 'ADMINISTRATEUR', 'MODERATEUR'];
}
