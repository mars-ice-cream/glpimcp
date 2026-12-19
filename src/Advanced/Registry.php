<?php

/**
 * Outils avancés : ils s'appuient sur les outils du socle (mêmes droits, aperçu, confirmation, journal, annulation).
 */

namespace GlpiPlugin\Glpimcp\Advanced;

use GlpiPlugin\Glpimcp\Mcp\RpcException;

/** Outils avancés et parcours guidés */
final class Registry
{
    /** @return class-string[] */
    public static function toolClasses(): array
    {
        return [
            Tools\SetupAudit::class,
            Tools\SetupQuestionnaire::class,
            Tools\SetupApplyPlan::class,
            Tools\FormCreate::class,
            Tools\FormDestinations::class,
            Tools\FormAudit::class,
            Tools\FormConsolidate::class,
            Tools\RuleCreate::class,
            Tools\SoftwareAudit::class,
            Tools\SoftwareNormalize::class,
            Tools\ImpactBuild::class,
            Tools\ImpactQuery::class,
            Tools\ImpactRisks::class,
            Tools\TicketCheck::class,
        ];
    }

    public const INSTRUCTIONS = "Outils avancés disponibles en plus des outils GLPI de base : ils préparent des actions complètes (paramétrage, formulaires,\n"
        . "nettoyage logiciel, analyse d'impact…) qui passent par le MÊME cycle : aperçu, « oui » explicite de l'utilisateur, glpi_confirm_action, journal, annulation.\n"
        . 'Quand un outil renvoie un schéma Mermaid, dessine-le pour l\'utilisateur si c\'est possible.';

    /** @return array<int, array{name: string, title: string, description: string, arguments: array, tool: string}> */
    private static function prompts(): array
    {
        return [
            ['name' => 'premier_parametrage', 'title' => 'Premier paramétrage de GLPI', 'tool' => 'glpi_setup_audit',
                'description' => "L'IA fait l'état des lieux, pose les questions essentielles une à une, puis propose un plan complet à valider.",
                'arguments' => [['name' => 'organisation', 'description' => "Nom de l'organisation (optionnel)", 'required' => false]]],
            ['name' => 'audit_glpi', 'title' => 'Audit de la configuration GLPI', 'tool' => 'glpi_setup_audit',
                'description' => "Analyse la configuration actuelle et propose une liste d'améliorations priorisées.", 'arguments' => []],
            ['name' => 'creer_formulaire', 'title' => 'Créer un formulaire en langage naturel', 'tool' => 'glpi_form_create',
                'description' => "Décris le besoin, l'IA conçoit le formulaire GLPI et te le soumet avant création.",
                'arguments' => [['name' => 'besoin', 'description' => 'Ce que le formulaire doit permettre', 'required' => true]]],
            ['name' => 'nettoyer_logiciels', 'title' => 'Trier et regrouper les logiciels', 'tool' => 'glpi_software_audit',
                'description' => 'Doublons, bruit, catégories, et règles pour que les prochains inventaires restent propres.', 'arguments' => []],
            ['name' => 'cartographier_dependances', 'title' => "Cartographier les dépendances (analyse d'impact)", 'tool' => 'glpi_impact_build',
                'description' => 'Graphe déduit des liens connus, dessiné, complété par tes autres sources puis par questions.', 'arguments' => []],
            ['name' => 'audit_infrastructure', 'title' => "Audit de l'infrastructure : faiblesses et points uniques de défaillance", 'tool' => 'glpi_impact_risks',
                'description' => "Éléments critiques, points uniques de défaillance, maillons faibles et plan d'actions, en rapport client.",
                'arguments' => [['name' => 'client', 'description' => 'Nom du client ou du site', 'required' => false]]],
            ['name' => 'revue_qualite_tickets', 'title' => 'Revue qualité des tickets ouverts', 'tool' => 'glpi_ticket_check',
                'description' => 'Tickets mal typés, sans catégorie valide, non attribués, en retard ou avec un problème de langue.', 'arguments' => []],
            ...(\GlpiPlugin\Glpimcp\Integrations\OrderPlugin::canCreate() ? [
                ['name' => 'preparer_commande', 'title' => 'Préparer une commande', 'tool' => 'glpi_order_create',
                    'description' => "Décris ce qu'il faut acheter : l'IA cherche les références et les prix, prépare le bon de commande et te le soumet.",
                    'arguments' => [['name' => 'besoin', 'description' => 'Ce qu\'il faut commander (matériel, quantité, pour qui)', 'required' => true]]],
            ] : []),
            ...(\GlpiPlugin\Glpimcp\Integrations\OrderPlugin::canView() ? [
                ['name' => 'suivi_commandes', 'title' => 'Suivi des commandes', 'tool' => 'glpi_order_followup',
                    'description' => 'Commandes à valider, en retard, en cours de livraison ou à payer, avec les relances à faire.', 'arguments' => []],
            ] : []),
        ];
    }

    private static function text(string $name, array $a): string
    {
        $s = fn(string $k) => trim((string) ($a[$k] ?? ''));
        return match ($name) {
            'premier_parametrage' => 'Je veux faire le premier paramétrage de notre GLPI' . ($s('organisation') !== '' ? ' pour ' . $s('organisation') : '') . ".\n"
                . "1. Appelle glpi_whoami puis glpi_setup_audit, et résume-moi l'état des lieux (ce qui est fait, ce qui manque, les risques).\n"
                . "2. Appelle glpi_setup_questionnaire et pose-moi les questions étape par étape (1 à 3 à la fois), en proposant la réponse recommandée.\n"
                . "3. Quand tout est clair, récapitule le plan complet en langage simple, puis appelle glpi_setup_apply_plan et montre-moi l'aperçu.\n"
                . "4. Ne confirme qu'avec mon accord explicite. Termine par la liste de ce qui reste à faire hors IA.",
            'audit_glpi' => 'Fais un audit de mon GLPI : appelle glpi_whoami puis glpi_setup_audit. Présente un résumé clair (ce qui est bien configuré, ce qui manque, '
                . 'les risques), puis des actions priorisées (indispensable / recommandé / confort). Propose de les réaliser une par une, avec aperçu.',
            'creer_formulaire' => 'Je veux un formulaire GLPI pour : ' . $s('besoin') . "\n1. Appelle glpi_form_question_types.\n"
                . "2. Pose-moi au maximum 3 questions (qui le remplit, infos obligatoires, catégorie du ticket).\n"
                . "3. Propose la structure en langage simple.\n4. Quand je valide, appelle glpi_form_create, montre l'aperçu et confirme seulement avec mon accord.",
            'nettoyer_logiciels' => "Mets de l'ordre dans les logiciels de mon GLPI.\n1. Appelle glpi_software_audit et présente une synthèse simple.\n"
                . "2. Montre les familles de doublons avec le nom proposé, et le bruit avec ton conseil (ignorer ou regrouper). Demande ce que je garde, renomme ou ignore.\n"
                . "3. Prépare avec glpi_software_normalize : fusions, classement, règles du dictionnaire et de catégorie. Présente l'aperçu en langage clair.\n"
                . "4. Confirme seulement avec mon accord ; rappelle que tout est annulable depuis le journal.",
            'cartographier_dependances' => "Cartographie les dépendances de mon parc dans GLPI.\n1. Appelle glpi_impact_build avec questions_only=true. Dessine le schéma et résume.\n"
                . "2. Pour chaque point manquant, cherche d'abord la réponse dans tes autres connecteurs (documentation Notion ou SharePoint, hyperviseur, "
                . "supervision…) en citant la source. Pose-moi seulement le reste, regroupé et simple.\n"
                . "3. Appelle glpi_impact_build avec add_links (provenance, UUID / n° de série des éléments à créer), montre l'aperçu et le schéma complété, "
                . "confirme seulement avec mon accord.\n4. Indique où voir le graphe dans GLPI (onglet Analyse d'impact) et propose « qui est touché si … tombe ? ».",
            'audit_infrastructure' => "Fais l'audit des faiblesses de l'infrastructure" . ($s('client') !== '' ? ' de ' . $s('client') : '') . ".\n"
                . "1. Si le graphe de dépendances est pauvre, propose d'abord de le compléter (cartographier_dependances).\n"
                . "2. Appelle glpi_impact_risks. Pose-moi les questions de redondance.\n"
                . "3. Rédige un rapport clair et non technique : résumé, éléments les plus critiques, points uniques de défaillance, maillons faibles, "
                . "plan d'actions par priorité avec effort estimé, schéma (critiques en rouge).\n"
                . "4. Propose d'en faire un document client et, si je veux, de créer les actions dans GLPI (avec aperçu et confirmation).",
            'revue_qualite_tickets' => 'Fais une revue qualité des tickets ouverts : glpi_ticket_check sans ids. Résume par type de constat, puis propose les corrections '
                . 'ticket par ticket (ou groupées), avec aperçu, seulement avec mon accord.',
            'preparer_commande' => 'Je veux passer une commande pour : ' . $s('besoin') . "\n"
                . "1. Cherche les références correspondantes avec glpi_order_references (prix par fournisseur) et propose-moi le meilleur choix.\n"
                . "2. Demande-moi ce qui manque : fournisseur si plusieurs, quantités, budget, lieu de livraison, numéro de commande.\n"
                . "3. Appelle glpi_order_create, montre l'aperçu avec les totaux HT et TTC, et confirme seulement avec mon accord.\n"
                . "4. Propose ensuite de demander la validation (glpi_order_workflow).",
            'suivi_commandes' => "Fais le point sur les commandes : appelle glpi_order_followup. Résume par groupe (à valider, en retard, en cours de livraison, "
                . "livrées non payées) avec les montants. Pour les retards, propose un message de relance au fournisseur. Pour une commande reçue, "
                . "propose d'enregistrer la réception (glpi_order_receive), toujours avec aperçu et mon accord.",
            default => '',
        };
    }

    /** Parcours guidés dont l'outil principal est permis (interrupteurs de l'administrateur) */
    public static function promptList(callable $tool_allowed): array
    {
        $out = [];
        foreach (self::prompts() as $p) {
            if ($tool_allowed($p['tool'])) {
                unset($p['tool']);
                $out[] = $p;
            }
        }
        return $out;
    }

    public static function promptGet(string $name, mixed $arguments, callable $tool_allowed): array
    {
        foreach (self::prompts() as $p) {
            if ($p['name'] === $name && $tool_allowed($p['tool'])) {
                return ['description' => $p['title'], 'messages' => [
                    ['role' => 'user', 'content' => ['type' => 'text', 'text' => self::text($name, is_array($arguments) ? $arguments : [])]],
                ]];
            }
        }
        throw new RpcException(-32602, "Unknown prompt: {$name}");
    }
}
