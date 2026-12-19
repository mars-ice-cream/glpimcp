#!/usr/bin/env bash
# GLPI 11 jetable + plugin GLPI MCP + données de test, pour les tests de bout en bout.
# Utilisé par la CI (GitHub Actions) ; reproductible en local :
#   DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=root WORK=/tmp/glpimcp-e2e bash tests/e2e/ci_setup.sh
# N'utilise aucune instance existante : base dédiée (DB_NAME, recréée), GLPI téléchargé, jetons générés à la volée.
set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
GLPI_VERSION="${GLPI_VERSION:-11.0.12}"
WORK="${WORK:-${RUNNER_TEMP:-/tmp}/glpimcp-e2e}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-glpi_e2e}"
DB_USER="${DB_USER:-root}"
DB_PASSWORD="${DB_PASSWORD:-root}"
PORT="${GLPI_PORT:-8080}"
GLPI="$WORK/glpi"
CONSOLE=(php "$GLPI/bin/console" --allow-superuser --no-interaction)

mkdir -p "$WORK"
if [ ! -f "$GLPI/bin/console" ]; then
  echo "== Téléchargement de GLPI $GLPI_VERSION"
  curl -fsSL "https://github.com/glpi-project/glpi/releases/download/$GLPI_VERSION/glpi-$GLPI_VERSION.tgz" -o "$WORK/glpi.tgz"
  tar xzf "$WORK/glpi.tgz" -C "$WORK"
fi

echo "== Plugin (copie de travail, sans .git)"
rm -rf "$GLPI/plugins/glpimcp"
mkdir -p "$GLPI/plugins/glpimcp"
tar -C "$PLUGIN_DIR" --exclude=.git -cf - . | tar -C "$GLPI/plugins/glpimcp" -xf -
# Commande de données de test : copiée seulement pour les tests, jamais livrée
mkdir -p "$GLPI/plugins/glpimcp/src/Console"
cp "$PLUGIN_DIR/tests/e2e/FixturesCommand.php" "$GLPI/plugins/glpimcp/src/Console/FixturesCommand.php"

echo "== Base jetable $DB_NAME"
# db:install --force ne recrée que les tables de GLPI : celles des plugins d'une exécution précédente sont retirées aussi
if command -v mysql > /dev/null; then
  MYSQL=(mysql -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" ${DB_PASSWORD:+-p"$DB_PASSWORD"})
  "${MYSQL[@]}" -N -B -e "SELECT CONCAT('DROP TABLE IF EXISTS \`', table_name, '\`;') FROM information_schema.tables
    WHERE table_schema='$DB_NAME' AND table_name LIKE 'glpi\\_plugin\\_%'" 2>/dev/null | "${MYSQL[@]}" "$DB_NAME" 2>/dev/null || true
fi
"${CONSOLE[@]}" db:install -H "$DB_HOST" -P "$DB_PORT" -d "$DB_NAME" -u "$DB_USER" -p "$DB_PASSWORD" \
  --no-telemetry --force --reconfigure -L en_GB > "$WORK/db_install.log" 2>&1 || { tail -30 "$WORK/db_install.log"; exit 1; }
"${CONSOLE[@]}" config:set url_base "http://127.0.0.1:$PORT" > /dev/null

echo "== Installation du plugin"
"${CONSOLE[@]}" plugin:install glpimcp --username=glpi
"${CONSOLE[@]}" plugin:activate glpimcp
# Instance de test : suppression définitive autorisée pour tester l'approbation humaine
"${CONSOLE[@]}" config:set --context=plugin:glpimcp perm_purge 1 > /dev/null
"${CONSOLE[@]}" cache:clear > /dev/null

echo "== Données de test (entités, compte à deux profils, jetons)"
GLPIMCP_E2E=1 "${CONSOLE[@]}" plugins:glpimcp:e2e-fixtures 2>/dev/null | sed -n '/^{/,/^}/p' > "$WORK/fixtures.json"
python3 - "$WORK/fixtures.json" "$WORK/e2e.env" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
with open(sys.argv[2], "w") as f:
    for k, v in d.items():
        f.write(f"{k}={v}\n")
PY

echo "== Serveur web de test (plusieurs processus : nécessaire au test de confirmations simultanées)"
cd "$GLPI"
PHP_CLI_SERVER_WORKERS=8 setsid nohup php -S "127.0.0.1:$PORT" -t public public/index.php > "$WORK/php-server.log" 2>&1 < /dev/null &
echo $! > "$WORK/php-server.pid"
cd - > /dev/null
for _ in $(seq 1 60); do curl -fs -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 0.5; done
curl -fs -o /dev/null "http://127.0.0.1:$PORT/" || { tail -30 "$WORK/php-server.log"; exit 1; }

# Plugin VulnWatch (facultatif) : VULNWATCH_DIR=/chemin/vers/vulnwatch. Installé, puis peuplé par son propre
# test d'intégration (entités et actifs « VW », inventaires GLPI Agent, NVD/KEV/flux servis localement).
if [ -n "${VULNWATCH_DIR:-}" ]; then
  echo "== VulnWatch : installation et jeu de données"
  rm -rf "$GLPI/plugins/vulnwatch"
  mkdir -p "$GLPI/plugins/vulnwatch"
  tar -C "$VULNWATCH_DIR" --exclude=.git -cf - . | tar -C "$GLPI/plugins/vulnwatch" -xf -
  if ! { "${CONSOLE[@]}" plugin:install vulnwatch --username=glpi && "${CONSOLE[@]}" plugin:activate vulnwatch; } > "$WORK/vw-install.log" 2>&1; then
    echo "(VulnWatch ne s'installe pas sur GLPI $GLPI_VERSION : ses tests seront ignorés)"; grep -m1 -i "error" "$WORK/vw-install.log" || true
    rm -rf "$GLPI/plugins/vulnwatch"
    VULNWATCH_DIR=""
  fi
fi
if [ -n "${VULNWATCH_DIR:-}" ]; then
  "${CONSOLE[@]}" config:set --context=inventory enabled_inventory 1 > /dev/null
  # GLPI 12 exige un réglage explicite de l'authentification de l'inventaire (instance de test : aucune)
  "${CONSOLE[@]}" config:set --context=inventory auth_required none > /dev/null
  (cd "$GLPI/plugins/vulnwatch" && setsid nohup php -S 127.0.0.2:8099 tests/fixture_router.php > "$WORK/vw-fixtures.log" 2>&1 < /dev/null &)
  for _ in $(seq 1 20); do curl -fs --noproxy '*' -o /dev/null http://127.0.0.2:8099/kev.json && break; sleep 0.5; done
  (cd "$GLPI" && php plugins/vulnwatch/tests/integration.php "$GLPI" "http://127.0.0.1:$PORT" > "$WORK/vw-seed.log" 2>&1) \
    || { echo "(jeu de données VulnWatch incomplet, voir $WORK/vw-seed.log)"; tail -5 "$WORK/vw-seed.log"; }
  "${CONSOLE[@]}" cache:clear > /dev/null
fi

# Plugin SecIncident (facultatif) : SECINCIDENT_DIR=/chemin/vers/secincident (GLPI 12 seulement pour la 2.x).
# Super-Admin et Admin : tous les droits SecIncident ; type d'action « Incidents de sécurité » activé pour l'assistant.
if [ -n "${SECINCIDENT_DIR:-}" ]; then
  echo "== SecIncident : installation"
  rm -rf "$GLPI/plugins/secincident"
  mkdir -p "$GLPI/plugins/secincident"
  tar -C "$SECINCIDENT_DIR" --exclude=.git -cf - . | tar -C "$GLPI/plugins/secincident" -xf -
  if { "${CONSOLE[@]}" plugin:install secincident --username=glpi && "${CONSOLE[@]}" plugin:activate secincident; } > "$WORK/secincident-install.log" 2>&1; then
    mysql -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" ${DB_PASSWORD:+-p"$DB_PASSWORD"} "$DB_NAME" \
      -e "UPDATE glpi_profilerights SET rights=29727 WHERE profiles_id IN (3, 4) AND name='plugin_secincident_incident'"
    "${CONSOLE[@]}" config:set --context=plugin:glpimcp perm_security 1 > /dev/null
    "${CONSOLE[@]}" cache:clear > /dev/null
  else
    echo "(SecIncident ne s'installe pas sur GLPI $GLPI_VERSION : ses tests seront ignorés)"; grep -m1 -i "error" "$WORK/secincident-install.log" || true
    rm -rf "$GLPI/plugins/secincident"
  fi
fi

# Plugin Gestion des commandes (facultatif) : ORDER_DIR=/chemin/vers/order (avec son dossier vendor : composer install --no-dev).
# Circuit de validation et génération du matériel activés ; Admin : tous les droits ; Technicien : créer, modifier,
# réceptionner, sans le droit de valider. Un fournisseur, un budget et deux références avec leur prix.
if [ -n "${ORDER_DIR:-}" ]; then
  echo "== Gestion des commandes : installation et jeu de données"
  rm -rf "$GLPI/plugins/order"
  mkdir -p "$GLPI/plugins/order"
  tar -C "$ORDER_DIR" --exclude=.git -cf - . | tar -C "$GLPI/plugins/order" -xf -
  if { "${CONSOLE[@]}" plugin:install order --username=glpi && "${CONSOLE[@]}" plugin:activate order; } > "$WORK/order-install.log" 2>&1; then
    mysql --default-character-set=utf8mb4 -h"$DB_HOST" -P"$DB_PORT" -u"$DB_USER" ${DB_PASSWORD:+-p"$DB_PASSWORD"} "$DB_NAME" <<'SQL'
UPDATE glpi_profilerights SET rights=16255 WHERE profiles_id=3 AND name='plugin_order_order';
UPDATE glpi_profilerights SET rights=127 WHERE profiles_id=3 AND name IN ('plugin_order_bill','plugin_order_reference');
UPDATE glpi_profilerights SET rights=8199 WHERE profiles_id=6 AND name='plugin_order_order';
UPDATE glpi_profilerights SET rights=1 WHERE profiles_id=6 AND name IN ('plugin_order_bill','plugin_order_reference');
UPDATE glpi_plugin_order_configs SET use_validation=1, generate_assets=1;
INSERT INTO glpi_suppliers (name, entities_id, is_recursive, date_creation, date_mod) VALUES ('E2E Fournisseur commandes', 0, 1, NOW(), NOW());
SET @s = LAST_INSERT_ID();
INSERT INTO glpi_budgets (name, entities_id, is_recursive, value, begin_date, end_date, date_creation, date_mod)
  VALUES ('E2E Budget informatique', 0, 1, 10000, CONCAT(YEAR(NOW()), '-01-01'), CONCAT(YEAR(NOW()), '-12-31'), NOW(), NOW());
INSERT INTO glpi_plugin_order_references (entities_id, is_recursive, name, manufacturers_reference, itemtype, is_active, date_mod)
  VALUES (0, 1, 'E2E PC portable', 'PRO14', 'Computer', 1, NOW());
SET @r1 = LAST_INSERT_ID();
INSERT INTO glpi_plugin_order_references (entities_id, is_recursive, name, manufacturers_reference, itemtype, is_active, date_mod)
  VALUES (0, 1, 'E2E Écran 24 pouces', 'E24', 'Monitor', 1, NOW());
SET @r2 = LAST_INSERT_ID();
INSERT INTO glpi_plugin_order_references_suppliers (entities_id, is_recursive, plugin_order_references_id, suppliers_id, price_taxfree, reference_code)
  VALUES (0, 1, @r1, @s, 899.00, 'F-PRO14'), (0, 1, @r2, @s, 149.90, 'F-E24');
SQL
    "${CONSOLE[@]}" cache:clear > /dev/null
  else
    echo "(Gestion des commandes ne s'installe pas sur GLPI $GLPI_VERSION : ses tests seront ignorés)"; grep -m1 -i "error" "$WORK/order-install.log" || true
    rm -rf "$GLPI/plugins/order"
  fi
fi

cat >> "$WORK/e2e.env" <<EOF
MCP_URL=http://127.0.0.1:$PORT/plugins/glpimcp/mcp
GLPI_VERSION=$GLPI_VERSION
GLPI_LOGIN=glpi
GLPI_PASSWORD=glpi
DUAL_LOGIN=mcpdual
DUAL_PASSWORD=mcpdual-E2E-1
SELF_LOGIN=post-only
SELF_PASSWORD=postonly
DB_CLI="mysql -h$DB_HOST -P$DB_PORT -u$DB_USER${DB_PASSWORD:+ -p$DB_PASSWORD} $DB_NAME"
EOF
echo "Prêt : variables dans $WORK/e2e.env"
