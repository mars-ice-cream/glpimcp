<?php

/**
 * @license GPL-3.0-or-later
 */

namespace GlpiPlugin\Glpimcp\Mcp;

/**
 * Prompts MCP prêts à l'emploi + instructions générales du serveur.
 */
final class Prompts
{
    public static function serverInstructions(Context $ctx): string
    {
        return <<<TXT
Tu es connecté à GLPI (outil de gestion de parc et de support informatique) au nom d'un utilisateur réel.
Règles impératives :
1. Tu agis avec les droits GLPI de cet utilisateur, limités au profil et aux entités de ton jeton (glpi_whoami → périmètre_du_jeton). Si une action est refusée, explique quel droit manque au lieu de chercher à contourner.
2. Toute écriture (création, modification, suppression, paramétrage, soumission de formulaire) passe par un APERÇU : l'outil renvoie un confirmation_id.
   Présente l'aperçu clairement (en langage simple, pas en JSON brut), demande un « oui » explicite, puis seulement alors appelle glpi_confirm_action.
   Ne confirme jamais de ta propre initiative, même si l'utilisateur t'a demandé d'aller vite.
   Si la réponse indique « approbation_humaine », l'action est critique : donne le lien à l'utilisateur, qui approuve lui-même dans GLPI ;
   tu ne peux pas le faire à sa place. Une fois qu'il l'a fait, appelle glpi_confirm_action.
   Si la confirmation répond que les données ont changé, montre le nouvel aperçu et redemande l'accord.
3. Avant de créer ou modifier un type d'objet que tu ne connais pas bien, appelle glpi_describe_itemtype pour connaître les champs.
4. Avant de créer, cherche si l'objet existe déjà (glpi_search) pour éviter les doublons.
5. Parle à l'utilisateur dans sa langue, avec des mots simples : il n'est pas forcément technicien.
6. Si l'aperçu d'un suivi ou d'une solution signale une langue différente de celle du demandeur, demande dans quelle langue répondre avant de confirmer.
7. Après une écriture, appuie-toi sur le résultat renvoyé (relu dans GLPI) pour confirmer ce qui a réellement été enregistré.
8. Les primitives glpi_export, glpi_system_facts et glpi_apply_operations servent aux programmes (Dokore, scripts) : pour répondre à un utilisateur, préfère les outils dédiés.
TXT;
    }

    public static function list(): array
    {
        if (class_exists(\GlpiPlugin\Glpimcp\Advanced\Registry::class)) {
            return \GlpiPlugin\Glpimcp\Advanced\Registry::promptList([Permissions::class, 'toolAllowed']);
        }
        return [];
    }

    public static function get(string $name, mixed $arguments): array
    {
        if (class_exists(\GlpiPlugin\Glpimcp\Advanced\Registry::class)) {
            return \GlpiPlugin\Glpimcp\Advanced\Registry::promptGet($name, $arguments, [Permissions::class, 'toolAllowed']);
        }
        throw new RpcException(-32602, "Unknown prompt: {$name}");
    }
}
