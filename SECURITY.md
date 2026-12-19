# Sécurité

GLPI MCP donne à un assistant IA l'accès à GLPI. Une faille peut donc toucher toutes les données d'un parc :
merci de la signaler **en privé**, pas dans une issue publique.

## Signaler une faille

- **De préférence** : onglet *Security* du dépôt, puis *Report a vulnerability* (avis de sécurité privé GitHub).
- **Ou** une pull request qui corrige directement, comme la revue de @trihta (PR #10), si la faille n'est pas
  exploitable telle quelle ou si le correctif ne la dévoile pas trop.

Merci d'indiquer la version du plugin, la version de GLPI, les étapes pour reproduire et l'impact (quel compte
peut obtenir quoi). Une première réponse est donnée sous 7 jours.

## Versions corrigées

Seule la dernière version publiée reçoit des correctifs de sécurité. Elle est compatible avec GLPI 11 et 12.

## Ce qui relève de la sécurité

- un assistant qui obtient plus que les droits GLPI du compte, ou sort du périmètre de son jeton (profil, entités) ;
- une écriture sans aperçu ni confirmation, ou une action critique sans l'approbation humaine dans GLPI ;
- l'accès aux jetons, aux secrets de configuration ou aux types interdits ;
- un contournement d'OAuth (clients, codes, jetons de rafraîchissement) ou des pages d'approbation ;
- une injection de consignes qui fait agir l'assistant hors de ce que l'utilisateur a demandé, malgré les garde-fous.

## Choix assumés

- **Appels MCP sans ré-authentification GLPI 12** : un client MCP s'authentifie par un jeton (clé API ou OAuth),
  pas par une session web. La ré-authentification de GLPI 12 s'applique là où un humain agit dans GLPI :
  l'approbation des actions critiques et les réglages sensibles de l'administration (création de clé pour un
  autre compte, blocage d'un compte).
- **Enregistrement dynamique des clients OAuth actif par défaut** : Claude, ChatGPT et les autres clients MCP en
  ont besoin pour se connecter sans configuration. Il est limité (60 enregistrements par heure et par adresse IP,
  300 au total), les clients jamais utilisés sont supprimés au bout de 7 jours, et l'administrateur peut le
  désactiver (*Administration > Assistant IA (MCP) > Général*).
