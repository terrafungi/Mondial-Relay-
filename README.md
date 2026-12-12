# Mondial Relay – outil d'expédition

Petit outil web (un seul fichier PHP) pour créer des expéditions Mondial Relay via l'API Web Service (WSI2), avec un **expéditeur personnalisable**.

## Fonctionnalités
- Expéditeur libre + expéditeurs enregistrés (liste déroulante)
- Livraison Point Relais (widget carte officiel) ou domicile (24R, 24L, HOM, LD1)
- Étiquette PDF A4 / A5 / 10x15, numéro et lien de suivi
- Historique des envois, accès protégé par mot de passe

## Installation
1. Hébergement PHP 7.4+ avec l'extension **SOAP** activée.
2. Copier `mondial-relay.php` sur le serveur.
3. Renseigner en haut du fichier : `MR_ENSEIGNE`, `MR_CLE_PRIVEE`, `MR_MARQUE`, `APP_PASSWORD`.
4. Le dossier `mr-data/` (expéditeurs, historique) est créé automatiquement et protégé par un `.htaccess` (Apache). Sous Nginx, bloquer son accès dans la config.

Par défaut, le compte de test `BDTEST13` / `PrivateK` est configuré : les étiquettes ne sont pas valables.

## Notes
- Mondial Relay n'accepte que des majuscules sans accents, 32 caractères max par ligne : la conversion est automatique.
- Les colis non retirés retournent à l'adresse de l'expéditeur.
- Ne jamais committer de vraies clés : à terme, les déplacer dans un `config.local.php` (ignoré par git).
