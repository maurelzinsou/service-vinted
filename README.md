# BeninVinted

Plateforme web de vente d'articles de seconde main entre particuliers, pensée pour le Bénin.

## 🎯 Objectif final

Permettre à chacun de **publier les articles qu'il n'utilise plus** (vêtements, téléphones, électronique, articles bébé, consommables) et à d'autres de **les acheter en sécurité** :

- paiement obligatoire via la plateforme (**Mobile Money**) avec **séquestre** : l'argent n'est libéré au vendeur qu'après confirmation de réception ;
- vendeurs vérifiés (téléphone + pièce d'identité) pour limiter les arnaques ;
- web d'abord, application mobile ensuite.

## 🧰 Technologies

| | Usage |
|---|---|
| ![PHP](https://img.shields.io/badge/PHP-8.2+-777BB4?logo=php&logoColor=white) | API REST (PHP simple, sans framework) |
| ![MySQL](https://img.shields.io/badge/MySQL-MariaDB-4479A1?logo=mysql&logoColor=white) | Base de données |
| ![Composer](https://img.shields.io/badge/Composer-dépendances-885630?logo=composer&logoColor=white) | Gestion des paquets PHP |
| ![JSON](https://img.shields.io/badge/API-REST%20JSON-000000?logo=json&logoColor=white) | Format des échanges |
| ![Vue.js](https://img.shields.io/badge/Vue.js-3-4FC08D?logo=vuedotjs&logoColor=white) | Frontend *(à venir)* |
| ![Firebase](https://img.shields.io/badge/Firebase-Auth-FFCA28?logo=firebase&logoColor=black) | Connexion Google et Facebook |
| ![Cloudflare](https://img.shields.io/badge/Cloudflare-R2-F38020?logo=cloudflare&logoColor=white) | Stockage des fichiers (public et privé) |
| ![WhatsApp](https://img.shields.io/badge/WhatsApp-Green%20API-25D366?logo=whatsapp&logoColor=white) | Envoi des codes de vérification |
| ![TextBee](https://img.shields.io/badge/SMS-TextBee-FFB400) | Envoi de SMS |

## ✅ Avancement

- [x] Authentification : email/mot de passe, Google, Facebook
- [x] Vérification du téléphone (code OTP) et de l'identité (NPI + CIP)
- [x] Validation des comptes par un administrateur
- [x] Notifications internes
- [x] Catégories et annonces
- [ ] Recherche, messagerie, commandes
- [ ] Paiement Mobile Money et séquestre
- [ ] Frontend Vue.js

## 📁 Structure

```
src/
├── Routes/          Déclaration des routes et middlewares
├── Core/            Router, Request, Response, accès base de données
├── App/
│   ├── Controllers/ Reçoivent la requête et répondent en JSON
│   ├── Middleware/  auth, statut, rôle, vérification
│   └── Migrations/  Création des tables
├── Services/        Logique métier (sans SQL)
└── Utils/Models/    Requêtes SQL de chaque module
```

## 🚀 Installation

```bash
git clone https://github.com/maurelzinsou/service-vinted.git
cd service-vinted
composer install
```

1. Crée une base MySQL vide.
2. Copie le fichier de configuration modèle et renseigne tes valeurs :
   ```bash
   cp src/config.example.php src/config/config.php
   ```
3. Lance le serveur : `php -S localhost:8000`
4. Les tables sont créées automatiquement au premier appel de l'API.

> ⚠️ Ne publie jamais tes clés (`src/config/` est ignoré par git).

## 📄 Documentation

- [Cahier des charges](cahier-des-charges-beninvinted.md)
- [Suivi d'avancement](BeninVinted-avancement.md)