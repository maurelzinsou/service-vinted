<?php
namespace Vinted\Migrations;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;

/**
 * Module portefeuille : comptabilite interne, operations FedaPay, retraits.
 * Depend de la table : utilisateurs.
 *
 * Regles generales :
 *  - montants en FCFA entiers (BIGINT), jamais de decimales ;
 *  - portefeuille_mouvements est un journal : on y AJOUTE des lignes, on ne les modifie
 *    ni ne les supprime jamais (une erreur se corrige par une ecriture inverse) ;
 *  - toutes les cles etrangeres sont en RESTRICT : l historique financier ne disparait pas.
 */
class Portefeuille
{
    public static function run(): array
    {
        return [

            // ------------------------------------------------------------------
            // portefeuilles
            // ------------------------------------------------------------------
            "create_portefeuilles_table" => function (): void {
                $sql = <<<'SQL'
                    CREATE TABLE IF NOT EXISTS portefeuilles (
                        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Identifiant UUID v4 du portefeuille',
                        utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Proprietaire du portefeuille. NULL pour un compte systeme',
                        type ENUM('UTILISATEUR','PLATEFORME','AGREGATEUR') NOT NULL DEFAULT 'UTILISATEUR'
                            COMMENT 'UTILISATEUR = compte d un membre, PLATEFORME = commissions de BeninVinted, AGREGATEUR = contrepartie des flux FedaPay',
                        code_systeme VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Code unique d un compte systeme (PLATEFORME ou AGREGATEUR). NULL pour un compte utilisateur',
                        solde_disponible BIGINT NOT NULL DEFAULT 0
                            COMMENT 'FCFA retirables. Jamais negatif pour un utilisateur. Peut etre negatif pour le compte AGREGATEUR (argent detenu chez FedaPay pour les autres comptes)',
                        solde_sequestre BIGINT NOT NULL DEFAULT 0
                            COMMENT 'FCFA bloques en sequestre en attendant la confirmation de remise. Jamais negatif pour un utilisateur',
                        statut ENUM('ACTIF','GELE') NOT NULL DEFAULT 'ACTIF'
                            COMMENT 'GELE = tout retrait est interdit (fraude, suspension, enquete)',
                        motif_gel VARCHAR(255) NULL
                            COMMENT 'Raison du gel du portefeuille',
                        gele_le DATETIME NULL
                            COMMENT 'Date du gel',
                        gele_par CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Administrateur ayant gele le portefeuille',
                        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date de creation',
                        modifie_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                            COMMENT 'Date de derniere modification',
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_portefeuilles_utilisateur (utilisateur_id),
                        UNIQUE KEY uq_portefeuilles_code_systeme (code_systeme),
                        KEY idx_portefeuilles_type (type),
                        KEY idx_portefeuilles_gele_par (gele_par),
                        CONSTRAINT chk_portefeuilles_soldes
                            CHECK (type <> 'UTILISATEUR' OR (solde_disponible >= 0 AND solde_sequestre >= 0)),
                        CONSTRAINT fk_portefeuilles_utilisateur
                            FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT,
                        CONSTRAINT fk_portefeuilles_gele_par
                            FOREIGN KEY (gele_par) REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                      COMMENT='Portefeuilles des utilisateurs et comptes systeme (soldes courants)';
                SQL;

                Client::query($sql);
            },

            // ------------------------------------------------------------------
            // transactions (operations avec FedaPay)
            // ------------------------------------------------------------------
            "create_transactions_table" => function (): void {
                $sql = <<<'SQL'
                    CREATE TABLE IF NOT EXISTS transactions (
                        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Identifiant UUID v4 de la transaction',
                        fournisseur ENUM('FEDAPAY') NOT NULL DEFAULT 'FEDAPAY'
                            COMMENT 'Agregateur de paiement concerne (prevoit un changement eventuel)',
                        type ENUM('ENCAISSEMENT','DECAISSEMENT') NOT NULL
                            COMMENT 'ENCAISSEMENT = argent qui entre (paiement), DECAISSEMENT = argent qui sort (retrait, remboursement)',
                        objet ENUM('PAIEMENT_COMMANDE','RETRAIT_VENDEUR','REMBOURSEMENT') NOT NULL
                            COMMENT 'Raison de l operation',
                        reference_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Commande ou retrait concerne selon objet. Sans cle etrangere tant que le module commande n existe pas',
                        utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Payeur (encaissement) ou beneficiaire (decaissement)',
                        montant BIGINT UNSIGNED NOT NULL
                            COMMENT 'Montant de l operation en FCFA',
                        frais_agregateur BIGINT UNSIGNED NULL
                            COMMENT 'Frais preleves par FedaPay en FCFA, renseignes quand ils sont connus',
                        operateur ENUM('MTN','MOOV','CELTIIS') NULL
                            COMMENT 'Operateur Mobile Money utilise',
                        numero VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Numero Mobile Money utilise, format international',
                        reference_interne VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Reference generee par BeninVinted et envoyee a FedaPay (merchant_reference pour un depot). Unique',
                        reference_externe VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Identifiant donne par FedaPay',
                        statut ENUM('EN_ATTENTE','EN_COURS','REUSSIE','ECHOUEE','ANNULEE') NOT NULL DEFAULT 'EN_ATTENTE'
                            COMMENT 'Statut normalise, independant du fournisseur',
                        statut_externe VARCHAR(30) NULL
                            COMMENT 'Statut brut renvoye par FedaPay, utile au depannage',
                        motif_echec VARCHAR(255) NULL
                            COMMENT 'Raison de l echec ou de l annulation',
                        expire_le DATETIME NULL
                            COMMENT 'Fin de validite d un paiement en attente (verrou temporaire de l article)',
                        finalisee_le DATETIME NULL
                            COMMENT 'Date a laquelle la transaction a atteint un statut final',
                        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date de creation',
                        modifie_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                            COMMENT 'Date de derniere modification',
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_transactions_reference_interne (reference_interne),
                        UNIQUE KEY uq_transactions_reference_externe (fournisseur, reference_externe),
                        KEY idx_transactions_statut (statut, cree_le),
                        KEY idx_transactions_objet (objet, reference_id),
                        KEY idx_transactions_utilisateur (utilisateur_id, cree_le),
                        CONSTRAINT chk_transactions_montant CHECK (montant > 0),
                        CONSTRAINT fk_transactions_utilisateur
                            FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                      COMMENT='Operations avec l agregateur de paiement (encaissements et decaissements)';
                SQL;

                Client::query($sql);
            },

            // ------------------------------------------------------------------
            // portefeuille_mouvements (journal, jamais modifie)
            // ------------------------------------------------------------------
            "create_portefeuille_mouvements_table" => function (): void {
                $sql = <<<'SQL'
                    CREATE TABLE IF NOT EXISTS portefeuille_mouvements (
                        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Identifiant UUID v4 de l ecriture',
                        seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT
                            COMMENT 'Numero d ordre strict des ecritures (un UUID n est pas chronologique)',
                        operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Regroupe les ecritures d une meme operation, dont la somme vaut toujours 0',
                        portefeuille_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Portefeuille concerne',
                        compartiment ENUM('DISPONIBLE','SEQUESTRE') NOT NULL
                            COMMENT 'Compartiment du portefeuille affecte par l ecriture',
                        type ENUM('PAIEMENT','COMMISSION','LIBERATION','REMBOURSEMENT','RETRAIT','RETRAIT_ECHEC','FRAIS','AJUSTEMENT') NOT NULL
                            COMMENT 'Nature de l ecriture',
                        montant BIGINT NOT NULL
                            COMMENT 'Montant signe en FCFA : positif = credit, negatif = debit. Jamais 0',
                        solde_apres BIGINT NOT NULL
                            COMMENT 'Solde du compartiment juste apres l ecriture, pour relire l historique sans recalcul',
                        transaction_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Operation FedaPay liee, si elle existe',
                        reference_type ENUM('COMMANDE','RETRAIT','LITIGE','AJUSTEMENT') NULL
                            COMMENT 'Nature de l element ayant provoque l ecriture',
                        reference_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Identifiant de l element ayant provoque l ecriture (sans cle etrangere)',
                        cle_idempotence VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Cle unique par ecriture (ex : operation:portefeuille:compartiment). Rejouer une operation ne cree aucun doublon',
                        description VARCHAR(255) NOT NULL
                            COMMENT 'Libelle lisible affiche a l utilisateur',
                        cree_par CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Administrateur auteur de l ecriture (ajustements manuels)',
                        cree_le DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
                            COMMENT 'Date et heure de l ecriture, a la milliseconde',
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_mouvements_seq (seq),
                        UNIQUE KEY uq_mouvements_cle_idempotence (cle_idempotence),
                        KEY idx_mouvements_portefeuille (portefeuille_id, seq),
                        KEY idx_mouvements_operation (operation_id),
                        KEY idx_mouvements_reference (reference_type, reference_id),
                        KEY idx_mouvements_transaction (transaction_id),
                        KEY idx_mouvements_cree_par (cree_par),
                        CONSTRAINT chk_mouvements_montant CHECK (montant <> 0),
                        CONSTRAINT fk_mouvements_portefeuille
                            FOREIGN KEY (portefeuille_id) REFERENCES portefeuilles (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT,
                        CONSTRAINT fk_mouvements_transaction
                            FOREIGN KEY (transaction_id) REFERENCES transactions (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT,
                        CONSTRAINT fk_mouvements_cree_par
                            FOREIGN KEY (cree_par) REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                      COMMENT='Journal comptable des portefeuilles : ecritures ajoutees, jamais modifiees ni supprimees';
                SQL;

                Client::query($sql);
            },

            // ------------------------------------------------------------------
            // webhooks_recus
            // ------------------------------------------------------------------
            "create_webhooks_recus_table" => function (): void {
                $sql = <<<'SQL'
                    CREATE TABLE IF NOT EXISTS webhooks_recus (
                        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Identifiant UUID v4 de la reception',
                        fournisseur ENUM('FEDAPAY') NOT NULL DEFAULT 'FEDAPAY'
                            COMMENT 'Emetteur de la notification',
                        type_evenement VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Type d evenement recu (ex : transaction.approved)',
                        empreinte CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'SHA-256 du contenu brut. Unique : un evenement identique renvoye est reconnu comme doublon',
                        signature_valide TINYINT(1) NOT NULL DEFAULT 0
                            COMMENT '1 = la signature de la notification a ete verifiee avec succes',
                        transaction_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Transaction retrouvee a partir de la notification',
                        contenu MEDIUMTEXT NOT NULL
                            COMMENT 'Corps brut recu. Peut contenir des numeros de telephone : purge reguliere prevue',
                        statut ENUM('RECU','TRAITE','IGNORE','ERREUR') NOT NULL DEFAULT 'RECU'
                            COMMENT 'RECU = enregistre, TRAITE = applique, IGNORE = doublon ou evenement inutile, ERREUR = echec de traitement',
                        erreur VARCHAR(500) NULL
                            COMMENT 'Message d erreur en cas d echec de traitement',
                        recu_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date de reception',
                        traite_le DATETIME NULL
                            COMMENT 'Date de fin de traitement',
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_webhooks_empreinte (empreinte),
                        KEY idx_webhooks_statut (statut, recu_le),
                        KEY idx_webhooks_transaction (transaction_id),
                        CONSTRAINT fk_webhooks_transaction
                            FOREIGN KEY (transaction_id) REFERENCES transactions (id)
                            ON UPDATE CASCADE ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                      COMMENT='Notifications recues de l agregateur : controle des doublons et depannage';
                SQL;

                Client::query($sql);
            },

            // ------------------------------------------------------------------
            // moyens_retrait
            // ------------------------------------------------------------------
            "create_moyens_retrait_table" => function (): void {
                $sql = <<<'SQL'
                    CREATE TABLE IF NOT EXISTS moyens_retrait (
                        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Identifiant UUID v4 du moyen de retrait',
                        utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Proprietaire du moyen de retrait',
                        operateur ENUM('MTN','MOOV','CELTIIS') NOT NULL
                            COMMENT 'Operateur Mobile Money',
                        numero VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Numero Mobile Money au format international',
                        libelle VARCHAR(60) NULL
                            COMMENT 'Nom donne par l utilisateur (ex : Mon MTN)',
                        code_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Code OTP de verification HACHE, envoye au numero',
                        code_expire_le DATETIME NULL
                            COMMENT 'Fin de validite du code de verification',
                        tentatives TINYINT UNSIGNED NOT NULL DEFAULT 0
                            COMMENT 'Nombre d essais de code incorrects (anti-abus)',
                        verifie_le DATETIME NULL
                            COMMENT 'Renseigne = numero valide par code OTP',
                        utilisable_des DATETIME NULL
                            COMMENT 'Date a partir de laquelle le numero peut servir (delai de securite apres verification)',
                        par_defaut TINYINT(1) NOT NULL DEFAULT 0
                            COMMENT '1 = numero propose en premier lors d un retrait',
                        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date d ajout',
                        supprime_le DATETIME NULL
                            COMMENT 'Suppression logique : l historique des retraits reste lisible',
                        PRIMARY KEY (id),
                        KEY idx_moyens_retrait_utilisateur (utilisateur_id, supprime_le),
                        KEY idx_moyens_retrait_numero (utilisateur_id, numero),
                        CONSTRAINT fk_moyens_retrait_utilisateur
                            FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                      COMMENT='Numeros Mobile Money enregistres et verifies pour les retraits';
                SQL;

                Client::query($sql);
            },

            // ------------------------------------------------------------------
            // retraits
            // ------------------------------------------------------------------
            "create_retraits_table" => function (): void {
                $sql = <<<'SQL'
                    CREATE TABLE IF NOT EXISTS retraits (
                        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Identifiant UUID v4 du retrait',
                        portefeuille_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Portefeuille debite',
                        utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Utilisateur ayant demande le retrait',
                        moyen_retrait_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Moyen de retrait choisi',
                        operateur ENUM('MTN','MOOV','CELTIIS') NOT NULL
                            COMMENT 'Copie figee de l operateur au moment de la demande',
                        numero VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Copie figee du numero au moment de la demande',
                        montant BIGINT UNSIGNED NOT NULL
                            COMMENT 'Montant debite du solde disponible, en FCFA',
                        frais BIGINT UNSIGNED NOT NULL DEFAULT 0
                            COMMENT 'Frais de retrait en FCFA (0 si non factures)',
                        montant_net BIGINT UNSIGNED NOT NULL
                            COMMENT 'Montant recu par l utilisateur = montant - frais',
                        statut ENUM('DEMANDE','EN_COURS','REUSSI','ECHOUE','REJETE','ANNULE') NOT NULL DEFAULT 'DEMANDE'
                            COMMENT 'DEMANDE = en attente de validation, EN_COURS = envoye a FedaPay, REUSSI, ECHOUE = erreur de paiement, REJETE = refuse par l administrateur, ANNULE = annule par l utilisateur',
                        transaction_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Decaissement FedaPay cree lors du traitement',
                        motif VARCHAR(255) NULL
                            COMMENT 'Motif de rejet ou d echec',
                        cle_idempotence VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Cle unique : un double clic ne cree pas deux retraits',
                        traite_par CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Administrateur ayant valide ou rejete',
                        traite_le DATETIME NULL
                            COMMENT 'Date de validation ou de rejet',
                        demande_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date de la demande',
                        modifie_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                            COMMENT 'Date de derniere modification',
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_retraits_cle_idempotence (cle_idempotence),
                        KEY idx_retraits_utilisateur (utilisateur_id, demande_le),
                        KEY idx_retraits_statut (statut, demande_le),
                        KEY idx_retraits_portefeuille (portefeuille_id),
                        KEY idx_retraits_moyen (moyen_retrait_id),
                        KEY idx_retraits_transaction (transaction_id),
                        KEY idx_retraits_traite_par (traite_par),
                        CONSTRAINT chk_retraits_montants
                            CHECK (montant > 0 AND frais <= montant AND montant_net + frais = montant),
                        CONSTRAINT fk_retraits_portefeuille
                            FOREIGN KEY (portefeuille_id) REFERENCES portefeuilles (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT,
                        CONSTRAINT fk_retraits_utilisateur
                            FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT,
                        CONSTRAINT fk_retraits_moyen
                            FOREIGN KEY (moyen_retrait_id) REFERENCES moyens_retrait (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT,
                        CONSTRAINT fk_retraits_transaction
                            FOREIGN KEY (transaction_id) REFERENCES transactions (id)
                            ON UPDATE CASCADE ON DELETE RESTRICT,
                        CONSTRAINT fk_retraits_traite_par
                            FOREIGN KEY (traite_par) REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE ON DELETE SET NULL
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                      COMMENT='Demandes de retrait des utilisateurs vers Mobile Money';
                SQL;

                Client::query($sql);
            },

            // ------------------------------------------------------------------
            // comptes systeme (PLATEFORME et AGREGATEUR)
            // ------------------------------------------------------------------
            "seed_comptes_systeme" => function (): void {
                foreach (['PLATEFORME', 'AGREGATEUR'] as $code) {
                    $existe = (int) Client::scalar(
                        "SELECT COUNT(*) FROM portefeuilles WHERE code_systeme = '$code'"
                    );
                    if ($existe === 0) {
                        Client::insert("portefeuilles", [
                            'id'           => Uuid::uuid4()->toString(),
                            'type'         => $code,
                            'code_systeme' => $code,
                        ]);
                    }
                }
            },
        ];
    }
}