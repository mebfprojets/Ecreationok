# Déploiement en production — e-Création (creerentreprise.me.bf)

Procédure de mise en production depuis la branche `main`.
La première partie vaut pour chaque déploiement ; la seconde liste ce qui est propre au déploiement de novembre 2026.

Serveur : Windows, Apache (wamp64), PHP 8.1 avec le pilote SQL Server, base SQL Server.
Toutes les commandes `php` et `composer` se lancent **depuis le dossier du projet**, avec le PHP 8.1 de wamp
(celui qui contient l'extension `sqlsrv`), par exemple `C:\wamp64\bin\php\php8.1.28\php.exe`.

---

## 1. Avant de déployer (poste du développeur)

1. Tout est commité et poussé sur la branche de travail (`git status` ne montre plus rien).
2. La branche est fusionnée dans `main`, puis `main` est poussée :

   ```bash
   git checkout main
   git merge <branche>
   git push origin main
   ```

---

## 2. Procédure de mise en production (serveur)

### 2.1 Sauvegardes

- Base de données SQL Server (sauvegarde complète).
- Fichier `.env` du serveur.
- Dossier `storage\app` (pièces jointes, signatures, formalités) si le déploiement touche aux fichiers.

### 2.2 Maintenance

```bash
php artisan down
```

### 2.3 Récupération du code

> **Attention au `.env` (déploiement de novembre 2026 et tout serveur encore sur un ancien `main`)** :
> le fichier `.env` était suivi par git dans les anciennes versions de `main` et ne l'est plus.
> Le `git pull` qui apporte ce changement **supprime le `.env` du serveur** (ou refuse de s'exécuter si le fichier a été modifié).
> Copier le `.env` **hors du dossier du projet** avant le `pull`, puis le remettre en place :
>
> ```bat
> copy .env ..\env-production-sauvegarde.txt
> ```
>
> Si `git pull` refuse à cause de modifications locales du `.env` (la copie ci-dessus étant faite) :
>
> ```bat
> git checkout -- .env
> ```

```bash
git pull origin main
```

Remettre ensuite le `.env` de production en place et vérifier qu'il n'apparaît plus dans `git status` (il est ignoré) :

```bat
copy ..\env-production-sauvegarde.txt .env
git status --short
```

### 2.4 Dépendances PHP (si `composer.lock` a changé)

```bash
composer install --no-dev --optimize-autoloader
```

Si une commande `php artisan` échoue ensuite avec `Class "Facade\Ignition\IgnitionServiceProvider" not found`,
le cache des paquets cite encore un paquet de développement : supprimer les deux fichiers générés puis le reconstruire.

```bat
del bootstrap\cache\packages.php bootstrap\cache\services.php
php artisan package:discover
```

### 2.5 Fichier `.env`

Comparer avec `.env.example` et ajouter les clés manquantes (voir § 3.2). Ne jamais commiter le `.env`.

### 2.6 Base de données

Toujours regarder d'abord ce qui va s'exécuter :

```bash
php artisan migrate:status
```

Si seules les migrations attendues sont « Pending » :

```bash
php artisan migrate --force
```

Si d'anciennes migrations inattendues apparaissent aussi en « Pending », ne pas lancer `migrate` seul :
passer les migrations attendues une par une avec `php artisan migrate --force --path=database/migrations/<fichier>.php`.

### 2.7 Caches

```bash
php artisan optimize:clear
php artisan config:cache
php artisan view:cache
```

> Ne pas lancer `php artisan route:cache` : `routes/api.php` contient une route définie par une fonction anonyme,
> ce que Laravel 8 ne sait pas mettre en cache.

### 2.8 Remise en service

```bash
php artisan up
```

### 2.9 Vérifications

1. Contrôles de sécurité (rapport horodaté enregistré dans `scripts\`) :

   ```powershell
   powershell -ExecutionPolicy Bypass -File .\scripts\verifier-recommandations-anssi.ps1 -SansPorts
   ```

   Le contrôle des ports (sans `-SansPorts`) se lance depuis un réseau extérieur (4G, autre fournisseur).

2. Site public : accueil (ni bandeau de maintenance ni bouton « Vérifier un nom commercial » dans l'en-tête), page Contacts,
   inscription (code reçu sur une adresse extérieure, Gmail par exemple, hors indésirables et avec le logo CEFORE ; `envois_mail` indique `envoye` ; dans la base, `created_at` et `email_verified_at` du nouveau compte ont une heure, pas `00:00:00`),
   connexion, mot de passe oublié, formulaire « Enregistrement du promoteur » (pied de page en bas de l'écran, fenêtre de confirmation ;
   « Type de pièce d'identité » sur CNIB : 16 chiffres affichent un message d'erreur, 17 chiffres sont acceptés ; sur Passeport, de 6 à 12 lettres ou chiffres ;
   situation « Marié » puis « Créer un conjoint » : les listes « Genre » et « Civilité » se déroulent et le conjoint s'enregistre),
   formulaire de demande (bouton « Ajouter usager ») **enregistré jusqu'au bout avec une demande de test** : la page suivante s'affiche
   et le fichier `signature.png` est créé dans `storage\app\public\files\<id du promoteur>\`.
   Demande de test d'entreprise individuelle dans la province du BAZEGA ou du GANZOURGOU : montant total à payer **42 330 FCFA** (47 380 ailleurs).
   Sur le détail d'une demande immatriculée, la carte « Mes formalités » affiche les dates en jj/mm/aaaa.
   L'adresse `/login`, ouverte directement, affiche l'accueil avec la fenêtre « Se connecter » ouverte (et non une erreur 500).
3. Espace agents : tableau de bord, liste « Comptes des promoteurs » (colonne « Créé le » avec l'heure pour les comptes récents), une liste avec un filtre de période, liste « Validées » (colonnes « N° RCCM » et « Date immatriculation »,
   recherche par numéro RCCM), détail d'une demande (carte « Immatriculation » si un numéro est attribué, aperçu des pièces,
   rubrique « Activité du promoteur » avec ses onglets Parcours, Connexions et E-mails), plein écran d'une pièce (« Suivante », case « À corriger »),
   motif de correction après avoir coché d'autres pièces et rouvert la fenêtre, validation et rejet d'une demande de test (l'e-mail doit partir,
   sans identifiant de demande visible, et son bouton doit ouvrir la demande).
   Avec le compte d'un agent de CEFORE (hors siège) : les listes « Comptes » et « Promoteurs » contiennent aussi des lignes sans aucune demande ;
   dans « Comptes », le nom commercial de la colonne « Dernière demande » ouvre le détail de la demande.
   Tableau de bord et « Statistiques » : « Exporter vers Excel » télécharge un fichier qui s'ouvre dans Excel sans message d'erreur, avec les mêmes totaux que la page.
4. Journal des erreurs : `storage\logs\laravel.log` ne doit pas contenir de nouvelle erreur.

### 2.10 En cas de problème

- Remettre le site en maintenance (`php artisan down`), revenir au commit précédent (`git checkout <commit>`),
  vider les caches (§ 2.7), puis `php artisan up`.
- Les migrations de ce déploiement ne modifient aucune donnée existante (création de tables et d'index, ajout de colonnes) :
  l'ancien code continue de fonctionner avec la base migrée.

---

## 3. Déploiement de novembre 2026 (branche `barro`)

Contenu : corrections ANSSI, espace agents AdminLTE 4 / Bootstrap 5.3, tableau de bord (indicateurs, période,
décisions par agent), listes paginées côté serveur avec filtre de période, page de traitement des demandes,
historique des e-mails et activité des promoteurs, reprise de signature, réinitialisation des comptes agents,
refonte des pages publiques (accueil, parcours de demande, Contacts).

Compléments du 8 novembre 2026 :

- Bandeau « Maintenance en cours » retiré de l'en-tête public, avec le réglage `maintenance_banner` de `config/app.php`.
- Bouton « Vérifier un nom commercial » retiré de l'en-tête (la vérification reste dans la carte « Avant de commencer » de l'accueil).
- Formulaire « Enregistrement du promoteur » (`/create/usager`) : pied de formulaire refait, fenêtre de confirmation revue,
  ancien formulaire « personne morale » caché supprimé. La page s'affichait en mode dégradé (pied de page étiré, grande zone vide).
- Formulaire de demande : les boutons « Ajouter usager » / « Créer Dirigeant » ouvrent de nouveau la fenêtre de création d'usager.
- Table `users` : `created_at`, `updated_at` et `email_verified_at` sont de nouveau enregistrés avec l'heure (voir § 3.3).

Correctifs du 9 novembre 2026 (aucune migration, aucune clé de `.env` à ajouter) :

- **Enregistrement des demandes rétabli** : depuis l'ajout de la reprise de signature, toute création de demande échouait avec le message
  « La demande n’a pas pu être enregistrée… » (erreur `must be of type App\Models\Usager, stdClass given` dans `storage\logs\laravel.log`).
- Fichier de signature : de nouveau nommé `signature.png` dans `storage\app\public\files\<id du promoteur>\`
  (au lieu de `signature-<date>-<aléatoire>.png`).
- Espace agents, traitement d'une demande :
  - « À corriger » : à chaque ouverture de « Demander une correction », le motif reprend les pièces cochées. Auparavant, seules celles de la
    première ouverture étaient prises en compte. Les commentaires de l'agent sont conservés ; une pièce décochée dont la ligne porte
    un commentaire reste dans le motif, à effacer à la main.
  - Plein écran : boutons « Précédente » / « Suivante », position (« Pièce 3 / 7 »), case « À corriger » liée à celle de la liste,
    message à la place de l'aperçu si le fichier d'une pièce est introuvable.
- Espace agents, immatriculation (affichage seul : aucun écran ne saisit ces numéros, qui continuent d'arriver de l'extérieur) :
  - Détail d'une demande : carte « Immatriculation » avec le numéro et la date du RCCM, de l'IFU, de la CNSS et du CPC s'il a été demandé
    (« En attente » pour un numéro manquant). La carte n'apparaît que si au moins un numéro est attribué.
  - Liste « Validées » : colonnes « N° RCCM » et « Date immatriculation », triables ; la recherche porte aussi sur le numéro RCCM.
- Espace promoteur, détail d'une demande, carte « Mes formalités » : dates des numéros au format jj/mm/aaaa (au lieu de `2026-10-14`).
- E-mails de l'application (code d'inscription, validation, rejet, mot de passe) : logo CEFORE (`public/frontend/images/CEFORE.jpg`, nom en majuscules)
  à la place du logo MEBF dans l'en-tête (`resources/views/emails/layout.blade.php`). Le gabarit étant compilé, `php artisan view:cache` (§ 2.7) le prend en compte.
- E-mails de validation et de correction : l'identifiant de la demande n'y apparaît plus. Il ne reste que le bouton (plus de lien en clair en dessous),
  qui pointe vers la nouvelle route `/ma-demande/<jeton chiffré>` puis redirige vers la demande (voir § 3.3). L'e-mail de mot de passe garde son lien de secours.

Envoi des e-mails par Microsoft 365 (9 novembre 2026, aucune migration, **clés de `.env` à ajouter**, voir § 3.2 et § 3.3) :

- Nouveau mode d'envoi `MAIL_MAILER=graph` par l'API Microsoft Graph, avec la boîte `cefore@me.bf` : tous les e-mails de l'application passent par lui
  sans autre changement (codes d'inscription, décisions, mots de passe).
- Motif : le compte MailerSend est au plan gratuit et refusait les envois (`450 … 429 Too many requests`), ce qui bloquait les créations de compte.
- L'authentification se fait par l'application Entra (identifiant + secret client) : elle n'est pas concernée par la double authentification des comptes.
- Fichiers concernés : `app/Support/TransportMicrosoftGraph.php` (nouveau), `app/Providers/AppServiceProvider.php`, `config/mail.php`, `config/services.php`, `.env.example`.

Correctifs du 11 novembre 2026 (aucune migration, aucune clé de `.env` à ajouter) :

- Numéro de pièce d'identité contrôlé à la création d'un usager : formulaire « Enregistrement du promoteur » et fenêtres de création d'usager
  (boutons « Ajouter usager » / « Créer Dirigeant » du formulaire de demande, « Créer un conjoint »).
  - Nouveau champ obligatoire « Type de pièce d'identité » (CNIB ou Passeport) avant le numéro.
  - CNIB : NIP de **17 chiffres exactement**, sans lettre. Passeport : **de 6 à 12 caractères**, lettres et chiffres uniquement
    (au lieu de 8 exactement le 11 novembre : certains passeports étrangers en ont 9).
  - Les espaces sont retirés et les lettres mises en majuscules pendant la saisie ; le numéro est enregistré ainsi dans `usagers.CIN`.
  - Message en français si le format est faux, dans le navigateur et sur le serveur (`app/Http/Controllers/UsagerController.php`).
- Le type de pièce n'est pas enregistré : il se déduit du numéro (17 chiffres = CNIB, sinon passeport). Aucune colonne ajoutée.
- Fichiers concernés : `UsagerController.php`, `public/frontend/js/front-personal.js`, `resources/views/usager/create.blade.php`,
  `resources/views/demande/test.blade.php`, `resources/views/partials/frontend/footer.blade.php` (le script est désormais chargé avec un numéro de version,
  pour que les navigateurs prennent le nouveau fichier).

Correctifs du 26 novembre 2026 (aucune migration ; clés de `.env` facultatives, voir § 3.2 et § 3.3) :

- **IFU non facturé pour les provinces du BAZEGA et du GANZOURGOU** (rattachées au CEFORE OUA, liste du paramètre 19
  « Localités dont le IFU n'est pas pris en compte ») : le coût de l'IFU est retiré de la colonne `montant` du tarif (`montant_demandes`),
  puis les 2 % sont recalculés et ajoutés, arrondis au franc.

  | Demande | Total habituel | BAZEGA / GANZOURGOU |
  |---|---|---|
  | Entreprise individuelle (IFU 5 000) | 47 380 | 46 500 − 5 000 = 41 500, + 2 % = **42 330** |
  | Société sans CPC (IFU 7 500) | 65 540 | 64 500 − 7 500 = 57 000, + 2 % = **58 140** |
  | Société avec CPC (IFU 7 500) | 83 430 | 81 761 − 7 500 = 74 261, + 2 % = **75 746** |

  La règle existait, mais lisait les montants de l'IFU par `env()`, qui ne renvoie rien une fois la configuration en cache (§ 2.7) :
  en production, l'IFU restait facturé. Les montants sont désormais dans `config/tarifs.php` (calcul : `DemandeController::calculerMontant()`).
- Fenêtres de création d'usager (« Créer un conjoint », « Ajouter usager », « Créer Dirigeant ») :
  - la liste « Civilité » de la fenêtre « Créer un conjoint » ne se déroulait pas (liste Select2 ouverte derrière la fenêtre) : le conjoint ne pouvait pas être enregistré ;
  - la liste « Genre » affiche « Choisir le genre » (elle paraissait vide) ; le genre choisi est enregistré. Avant, il était ignoré et déduit de la civilité :
    un conjoint « Docteur », « Professeur », « Officier » ou « Autres » était enregistré au féminin ;
  - le conjoint rattaché au promoteur est enregistré « Marié(e) » (il l'était « Célibataire »).
- Espace agents, « Comptes des promoteurs » : la colonne « Créé le » affiche l'heure (« 09/11/2026 à 19:29 »). Les comptes créés avant le
  correctif du 8 novembre n'ont que la date : leur heure n'a jamais été enregistrée.
- L'adresse `/login` ouverte directement renvoyait une erreur 500 (« Undefined variable $statistiques ») ; elle affiche l'accueil et ouvre la fenêtre de connexion.
- Commandes d'essai pour le poste de développement (`php artisan essai:compte`, `essai:voir`, `essai:supprimer`) : **refusées en production**, rien à faire sur le serveur.
  Aucun e-mail n'est envoyé aux adresses `@essai.test` qu'elles utilisent.
- Fichiers concernés : `app/Http/Controllers/DemandeController.php`, `UsagerController.php`, `UserController.php`, `config/tarifs.php` (nouveau),
  `.env.example`, `app/Providers/AppServiceProvider.php`, `app/Support/StatistiquesAccueil.php` et `app/Support/DonneesEssai.php` (nouveaux),
  `app/Console/Commands/Essai*.php` (nouveaux), `resources/views/usager/create.blade.php`, `resources/views/demande/test.blade.php`,
  `resources/views/layouts/frontend.blade.php`.

Correctifs du 15 décembre 2026 (aucune migration, aucune clé de `.env` à ajouter) :

- Espace agents, menus « Comptes » et « Promoteurs » : tous les agents chargés des demandes voient les comptes et les promoteurs de **toute la base**,
  quel que soit leur CEFORE. Auparavant, un agent hors siège ne voyait que ceux ayant une demande dans son CEFORE.
- Menu « Comptes » : nouvelle colonne « Dernière demande », comme dans « Promoteurs » : nom commercial (lien vers le détail de la demande), état et date.
- L'accès aux demandes ne change pas : dans les deux listes, la colonne « Demandes » les compte toutes, mais si elles relèvent toutes
  d'un autre CEFORE, la colonne « Dernière demande » indique « Dans un autre CEFORE », sans nom ni lien.
- Tableau de bord et « Statistiques » : bouton « Exporter vers Excel », qui télécharge un fichier `.xlsx` avec les chiffres de la page, pour la période
  (et le CEFORE) affichés. Le tableau de bord donne quatre feuilles : « Synthèse », « Par CEFORE », « Décisions par agent », « Dernières actions » (les 50 dernières).
  Un agent hors siège n'y trouve que son CEFORE, comme sur la page. Aucune dépendance à installer (extension `zip` de PHP, intégrée à PHP 8.1 pour Windows).
- « Statistiques » : une date vidée dans le filtre reprend sa valeur par défaut (1er janvier ou aujourd'hui).
- Fichiers concernés : `app/Http/Controllers/Controller.php`, `UserController.php`, `UsagerController.php`, `DemandeController.php`,
  `app/Support/ClasseurExcel.php` (nouveau), `routes/web.php`, `resources/views/users/compte.blade.php`,
  `resources/views/backend/adminlte/dashboard.blade.php` et `statistique.blade.php`.

### 3.1 Migrations attendues (6)

| Migration | Effet |
|---|---|
| `2026_11_11_100000_add_synchro_tampon_le_aux_tables_en_ligne` | Colonne `synchro_tampon_le` (vide) et son index sur `usagers`, `demandes`, `piece_jointes` et `demande_dirigeants` : date de copie vers la base tampon, pour la future synchronisation optimisée. Ne modifie aucune donnée ; les procédures de synchronisation actuelles l'ignorent |
| `2026_10_29_150000_create_journal_actions_table` | Journal des actions des agents, rempli avec l'historique des validations et des rejets (peut prendre un moment) |
| `2026_10_29_170000_add_index_colonnes_liaison` | Index sur les colonnes de liaison (accélère les listes) |
| `2026_10_31_090000_add_vu_promoteur_le_to_journal_actions` | Notifications « Nouveau » des promoteurs |
| `2026_10_31_100000_create_activites_promoteur_table` | Connexions et modifications faites par les promoteurs |
| `2026_10_31_120000_create_envois_mail_table` | Historique des e-mails envoyés |

### 3.2 Clés du `.env` à vérifier ou ajouter

| Clé | Valeur attendue | Si elle manque ou est fausse |
|---|---|---|
| `APP_ENV` | `production` | — |
| `APP_DEBUG` | `false` | erreurs détaillées affichées (ANSSI Vul-001) |
| `APP_URL` | `https://creerentreprise.me.bf` | liens erronés dans les e-mails, en-tête Host non filtré (Vul-005) |
| `SESSION_SECURE_COOKIE` | `true` | cookies sans attribut Secure (Vul-006) |
| `CSP_MODE` | `enforce` | la CSP n'est envoyée qu'en observation (rapport de suivi ANSSI) |
| `FNRCCM_URL`, `FNRCCM_UTILISATEUR`, `FNRCCM_MOT_DE_PASSE` | identifiants de l'API du Fichier national RCCM | « Vérifier un nom commercial » répond « momentanément indisponible » |
| `FNRCCM_VERIFIER_SSL` | `true` | — |
| `FNRCCM_API_CLE` et/ou `FNRCCM_API_IPS` | clé longue et aléatoire (transmise au FNRCCM, en-tête `X-Api-Key`) et/ou adresses IP du FNRCCM | **le FNRCCM ne peut plus consulter `/api/fnrccm` (erreur 403)** |
| `MAIL_MAILER` | `graph` | avec `smtp`, les e-mails repartent par MailerSend et son quota |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `cefore@me.bf`, `CEFORE` | l'adresse doit être une vraie boîte Microsoft 365, sinon aucun e-mail ne part |
| `MS_TENANT_ID`, `MS_CLIENT_ID` | « ID de l'annuaire (locataire) » et « ID d'application (client) » de l'application Entra | pas d'e-mail de décision, de code d'inscription ni de réinitialisation |
| `MS_CLIENT_SECRET` | **valeur** du secret client (pas son ID), uniquement dans le `.env` | idem (`invalid_client` dans `envois_mail`) |
| `LOG_CHANNEL` | `daily` | `laravel.log` grossit sans limite (2 Go constatés) |
| `SESSION_INACTIVITE_AGENTS` | `30` (minutes) | valeur par défaut : 30 |
| `AUTH_REMEMBER_MINUTES` | `10080` (7 jours) | valeur par défaut : 7 jours |
| `MAINTENANCE_BANNER` | à supprimer | sans effet : le bandeau n'existe plus |
| `montant_individuel_ss_ifu` | `5000` (facultative, valeur par défaut) | coût de l'IFU retiré des entreprises individuelles du BAZEGA et du GANZOURGOU |
| `montant_societaire_ss_ifu` | `7500` (facultative, valeur par défaut) | **une valeur supérieure au montant de la demande (ex. `75000`) donne un total négatif** : à vérifier (§ 3.3) |

`CSP_MODE=enforce` a été testé sur l'ensemble des pages en local. Si une page devait se bloquer en production,
passer temporairement `CSP_MODE=report`, puis `php artisan config:cache`, et signaler la page.

### 3.3 Points d'attention

- **`.env` : le `git pull` le supprime** (il n'est plus suivi par git) : appliquer la sauvegarde puis la remise en place décrites au § 2.3.
  Le même problème touche tout poste de développement qui passe de l'ancien `main` à une version récente.
- **Secrets dans l'historique git** : d'anciennes versions du `.env` (avec le mot de passe SQL Server, celui de la messagerie,
  les accès à l'API Moov et la clé `APP_KEY`) restent dans l'historique du dépôt. Changer ces mots de passe, et désactiver
  le compte `sa` au profit d'un compte applicatif aux droits limités (ANSSI Vul-003). Pour `APP_KEY`, voir avant de la changer :
  elle invalide les sessions ouvertes et les données chiffrées avec l'ancienne clé.
- **`public\upload` : sauvegarder ce dossier avant le `git pull`.** Les 224 images de signatures qu'il contenait
  (accessibles sans connexion, ANSSI Vul-009) sont retirées du dépôt : le `git pull` les supprime du serveur.
  Elles restent récupérables dans l'historique git.
- **Dates de la table `users`** : les colonnes sont déjà de type `datetime`, mais le modèle `User` n'envoyait que la date
  (redéfinition de `getDateFormat()` en `'Y-d-m'`, supprimée) : tous les comptes existants sont à `00:00:00`.
  **Aucune migration** : la correction est dans le code et s'applique dès le `git pull`. Les nouveaux comptes et les
  mises à jour gardent l'heure ; les heures déjà perdues ne sont pas récupérables (les dates restent justes).
- **Demandes refusées avant le correctif du 9 novembre** : l'échec survenait avant toute écriture de la demande ; rien n'est enregistré à moitié
  et les pièces déposées sont conservées. Les promoteurs concernés doivent simplement renvoyer leur demande une fois le correctif déployé.
- **Signature : un seul fichier par promoteur.** Le nom étant fixe, une nouvelle demande ou une reprise de signature remplace le fichier `signature.png`
  précédent, et toutes les demandes du promoteur qui pointent vers ce fichier affichent la dernière signature.
  Les fichiers déjà créés sous l'ancien nom (`signature-<date>-<aléatoire>.png`) restent valables : leur chemin est enregistré en base.
- **Microsoft Graph, certificats** : le serveur doit pouvoir vérifier les certificats de Microsoft. Si `envois_mail` indique `cURL error 60`,
  renseigner `curl.cainfo = "<chemin d'un fichier de certificats>"` dans le `php.ini` chargé par Apache, puis redémarrer Apache.
  Ne pas désactiver la vérification SSL : le secret client passe par cette connexion.
- **Microsoft Graph, erreurs** : le message est dans la colonne `erreur` de `envois_mail`.

  | Erreur | Cause probable |
  |---|---|
  | `invalid_client` ou `AADSTS7000215` | secret incorrect (ID copié à la place de la valeur) ou expiré |
  | `ErrorAccessDenied` | `Mail.Send` ou le consentement administrateur absent, ou boîte exclue de la restriction ci-dessous |
  | `MailboxNotEnabledForRESTAPI` ou utilisateur introuvable | `MAIL_FROM_ADDRESS` n'est pas une vraie boîte avec licence |

- **Microsoft Graph, à faire par l'administrateur Microsoft 365** : la permission `Mail.Send` de type Application permet d'envoyer au nom de **n'importe quelle boîte `@me.bf`**.
  La limiter à `cefore@me.bf` (RBAC for Applications ou Application Access Policy).
- **Microsoft Graph, expiration du secret** : tous les e-mails s'arrêtent à la date de fin du secret client. Noter cette date et renouveler le secret avant
  (nouvelle valeur dans `MS_CLIENT_SECRET`, puis `php artisan config:cache`).
- **Microsoft Graph, retour arrière** : remettre `MAIL_MAILER=smtp` puis `php artisan config:cache`. Les réglages SMTP de MailerSend restent utilisables, dans la limite de son quota.
- **E-mails non partis pendant le blocage du quota** : ils ne sont pas renvoyés automatiquement. Les promoteurs en inscription n'ont qu'à cliquer sur « Renvoyer le code » ;
  les décisions concernées se retrouvent avec `SELECT created_at, type, destinataire, demande_id FROM envois_mail WHERE statut = 'echec' ORDER BY id DESC;`.
- **Journal de 2 Go** : `storage\logs\laravel.log` peut être vidé sans risque pour l'application (on perd l'historique des anciennes erreurs). Garder d'abord les erreurs récentes,
  depuis le dossier de l'application :

  ```powershell
  Get-Content storage\logs\laravel.log -Tail 20000 | Where-Object { $_ -match '^\[\d{4}-\d{2}-\d{2} ' } | Set-Content storage\logs\extrait-erreurs.txt -Encoding utf8
  Clear-Content storage\logs\laravel.log
  ```

  L'extrait peut contenir des adresses e-mail : le supprimer une fois lu. Avec `LOG_CHANNEL=daily`, il y a ensuite un fichier par jour et seuls les 14 derniers jours sont conservés.
- **Boutons des e-mails de demande** : le jeton est chiffré avec `APP_KEY`. Si cette clé change, les boutons des e-mails déjà envoyés mènent à « Mes demandes » au lieu de la demande.
  Les liens des anciens e-mails (`/detail/demande/<id>`) restent valables. Après le clic, la barre d'adresse affiche l'identifiant, comme partout dans l'application ;
  l'accès reste contrôlé sur la page de détail.
- **Pièce d'identité, passeports** : de 6 à 12 lettres ou chiffres. Si un passeport valide est refusé (« Le numéro de passeport doit comporter de 6 à 12 caractères… »),
  la règle se trouve dans `UsagerController::FORMATS_PIECE_IDENTITE` et, pour le navigateur, dans `public/frontend/js/front-personal.js` (les deux à modifier ensemble).
- **IFU du BAZEGA et du GANZOURGOU, montants** : avant `php artisan config:cache` (§ 2.7), vérifier dans le `.env` de production les clés
  `montant_individuel_ss_ifu` et `montant_societaire_ss_ifu`. Absentes, elles valent 5 000 et 7 500. **Une valeur comme `75000` pour les sociétés
  donnerait un montant négatif** (le tarif d'une société sans CPC est de 64 500) : la corriger à `7500`. Sans `config:cache`, la nouvelle
  `config/tarifs.php` n'est pas prise en compte.
- **IFU du BAZEGA et du GANZOURGOU, demandes existantes** : seules les nouvelles demandes bénéficient de la remise ; les demandes déjà créées gardent leur montant,
  payé ou non. Pour les retrouver :

  ```sql
  SELECT id, numero_demande, request_type, province_code, montant, montant_total, paye, created_at
  FROM demandes WHERE province_code IN ('4', '9') ORDER BY id DESC;
  ```

- **IFU, liste des provinces** : elle vient du paramètre 19 (table `valeurs`, codes `4` et `9`). Ajouter ou retirer une province s'y fait sans changer le code.
- **Pièce d'identité, données existantes** : le contrôle ne s'applique qu'aux nouveaux usagers. Les numéros déjà enregistrés ne sont ni vérifiés ni modifiés.
  Une page de formulaire ouverte avant le déploiement n'a pas le champ « Type de pièce » : l'envoi est refusé avec « Choisissez le type de pièce d’identité » ;
  il suffit de recharger la page.
- Dépendances : `composer.lock` contient des mises à jour mineures, donc `composer install` est nécessaire (§ 2.4).
- Pages publiques retirées : les anciennes vues Jetstream et les modèles inutilisés ont été supprimés.
  Les adresses `/admin` et `/dash` n'existent plus (ANSSI Vul-004).
- Les en-têtes de sécurité (HSTS, X-Frame-Options, nosniff, version masquée) restent configurés dans Apache :
  ne pas les retirer de `httpd.conf`.

- **Erreur 403 « nginx » sans trace dans le log Laravel** : c'est le proxy placé devant le serveur qui refuse la requête, pas l'application.
  Constaté en décembre 2026 : il refuse les adresses trop longues et tout formulaire dont un champ contient `image/png`.
  La signature est donc envoyée sans son préfixe `data:image/png;base64,` (l'ancienne forme reste acceptée). Après ce déploiement :
  `php artisan view:cache`. Aucune migration ni clé `.env`.

### 3.4 Hors de ce déploiement

- Pare-feu : ports 21, 22, 135, 139, 445, 1433, 3306 et 5985 encore ouverts sur Internet au 27/10/2026 (ANSSI Vul-003).
- Montée de version de Laravel 8 et de PHP 8.1, qui ne sont plus maintenus (ANSSI Vul-007 ; `composer audit` signale
  des failles corrigées seulement dans les versions récentes).
