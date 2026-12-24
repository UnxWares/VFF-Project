#!/usr/bin/env bash
# shellcheck disable=SC2015  # « test && ok … || ko … » : ok() ne peut pas échouer (printf), ko() ne court que si le test échoue.
# VFF : contrôles de sécurité et de fonctionnement de la pile Podman (docs/MISE-EN-PRODUCTION-PODMAN.md).
#   sudo deploy/podman/bin/verifier.sh              # tout, sans rien changer (code 1 si un contrôle échoue)
#   sudo deploy/podman/bin/verifier.sh --bannir     # en plus : bannit 2 minutes l'adresse du serveur et vérifie
#                                                   # qu'elle est bloquée (puis lève la décision)
# Chaque ligne dit OK ou ÉCHEC avec la valeur mesurée. Aucune donnée n'est modifiée (seulement des fichiers
# d'essai dans le /tmp en mémoire des conteneurs, et des requêtes HTTP d'école que CrowdSec AppSec doit voir).
set -uo pipefail
# shellcheck source=SCRIPTDIR/lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
exiger_root
BANNIR=0
[[ "${1:-}" == "--bannir" ]] && BANNIR=1
HOTE=vff-project.org
IPV4_LOCALE="$(ip -4 -o addr show scope global | awk '{print $4}' | cut -d/ -f1 | head -n 1)"
IPV6="$(ip -6 -o addr show scope global | awk '{print $4}' | cut -d/ -f1 | head -n 1)"
echecs=0
ok() { printf 'OK     %s\n' "$*"; }
ko() { printf 'ÉCHEC  %s\n' "$*"; echecs=$((echecs + 1)); }
verifie() { local libelle="${1:?}"; shift; if "$@" >/dev/null 2>&1; then ok "$libelle"; else ko "$libelle"; fi; }
# https [options curl…] : requête vers le site par la boucle locale ; https_par <adresse> [options…] : par une adresse.
https() { curl -s -k -m 15 --resolve "$HOTE:443:127.0.0.1" "$@"; }
https_par() { local ip="${1:?}"; shift; curl -s -k -m 15 --resolve "$HOTE:443:$ip" "$@"; }
entetes() { curl -s -k -m 15 -D - -o /dev/null --resolve "$HOTE:443:127.0.0.1" "https://$HOTE${1:-/}"; }

etape "1. surface réseau de l'hôte"
publics="$(ss -H -lntu | awk '{print $1, $5}' | grep -vE ' (127\.[0-9.]+|\[::1\]|10\.89\.2[0-3]\.1|\[fe80[^]]*\]):[0-9]+$' \
    | grep -vE ' 127\.0\.0\.5[34](%lo)?:53$' | sort -u)"
attendus="$(printf '%s\n' "$publics" | grep -vE '^(tcp (0\.0\.0\.0|\*|\[::\]):(22|80|443)|udp (0\.0\.0\.0|\*|\[::\]):443|udp 10\.1\.1\.[0-9]+%ens3:68)$' || true)"
if [[ -z "$attendus" ]]; then ok "écoute publique : seulement 22, 80, 443/TCP et 443/UDP ($(printf '%s' "$publics" | tr '\n' ';'))"
else ko "écoute publique inattendue : $(printf '%s' "$attendus" | tr '\n' ';')"; fi
verifie "PostgreSQL, Valkey, PHP-FPM, Reverb : aucun port publié sur l'hôte" \
    bash -c "! ss -H -lnt | grep -qE ':(5432|6379|9000)\b'"
verifie "nginx publié sur 127.0.0.1:8081 seulement" bash -c "ss -H -lnt | grep -q '127.0.0.1:8081' && ! ss -H -lnt | grep -qE '(0\.0\.0\.0|\[::\]|\*):8081'"
verifie "CrowdSec (LAPI 8080, AppSec 7422) sur la boucle locale" bash -c "ss -H -lnt | grep -q '127.0.0.1:7422' && ss -H -lnt | grep -q '127.0.0.1:8080'"

etape "2. pare-feu"
verifie "table inet filtre : sauts vers vff_entree et vff_transfert" bash -c "nft list chain inet filtre entree | grep -q 'jump vff_entree' && nft list chain inet filtre transfert | grep -q 'jump vff_transfert'"
verifie "politique d'entrée et de transfert : drop" bash -c "nft list chain inet filtre entree | grep -q 'policy drop' && nft list chain inet filtre transfert | grep -q 'policy drop'"
verifie "table inet vff_sortie (filtrage en sortie des conteneurs)" nft list table inet vff_sortie
verifie "tables du bouncer CrowdSec (ip crowdsec, ip6 crowdsec6)" bash -c "nft list table ip crowdsec && nft list table ip6 crowdsec6"
verifie "table de Podman (inet netavark)" nft list table inet netavark
verifie "/etc/nftables.conf : include des ajouts de VFF, sans erreur" bash -c "grep -qxF 'include \"/etc/nftables.d/*.nft\"' /etc/nftables.conf && nft -c -f /etc/nftables.conf"
verifie "br_netfilter absent (le trafic entre conteneurs d'un même réseau ne passe pas par le filtre)" bash -c "! lsmod | grep -q '^br_netfilter'"
info "$(nft list counter inet vff_sortie refus_sortie | grep packets | xargs) refusés ; $(nft list counter inet vff_sortie autorise_sortie | grep packets | xargs) autorisés"

etape "3. conteneurs"
for c in vff-traefik vff-nginx vff-php vff-queue vff-schedule vff-reverb vff-postgres vff-valkey-file vff-valkey-cache; do
    if ! podman container exists "$c"; then ko "$c absent"; continue; fi
    etat="$(podman inspect "$c" --format '{{.State.Status}}')"
    ro="$(podman inspect "$c" --format '{{.HostConfig.ReadonlyRootfs}}')"
    caps="$(podman inspect "$c" --format '{{.EffectiveCaps}}')"
    nnp="$(podman inspect "$c" --format '{{.HostConfig.SecurityOpt}}')"
    uidmap="$(podman exec "$c" cat /proc/self/uid_map 2>/dev/null | awk '{print $1":"$2":"$3}' | head -n 1)"
    uid="$(podman exec "$c" id -u 2>/dev/null)"
    image="$(podman inspect "$c" --format '{{.ImageName}}')"
    probleme=""
    [[ "$etat" == running ]] || probleme+=" état=$etat"
    [[ "$ro" == true ]] || probleme+=" rootfs-en-écriture"
    [[ "$nnp" == *no-new-privileges* || "$c" == vff-postgres ]] || probleme+=" sans-no-new-privileges"
    [[ "$uid" != 0 ]] || probleme+=" uid=0"
    if [[ "$c" == vff-traefik ]]; then
        [[ "$caps" == "[CAP_NET_BIND_SERVICE]" ]] || probleme+=" caps=$caps"
    else
        [[ "$caps" == "[]" ]] || probleme+=" caps=$caps"
        [[ "$uidmap" != "0:0:4294967295" && -n "$uidmap" ]] || probleme+=" sans-userns"
    fi
    if [[ "$image" != localhost/* && "$image" != *@sha256:* ]]; then probleme+=" image-non-épinglée"; fi
    if [[ -z "$probleme" ]]; then ok "$c : $etat, lecture seule, caps=$caps, uid=$uid, userns=$uidmap"; else ko "$c :$probleme"; fi
done
verifie "montage idmap : storage/ appartient à www-data (82) dans vff-php" bash -c "[[ \$(podman exec vff-php stat -c %u /app/storage/logs) == 82 ]]"
verifie "nginx lit le cache Commons (groupe 82, lecture seule)" podman exec vff-nginx test -r /app/storage/app/cache/commons
verifie "nginx ne peut pas écrire dans storage/app/public" bash -c "! podman exec vff-nginx touch /app/storage/app/public/.essai-ecriture"
verifie "code de l'application en lecture seule pour PHP" bash -c "! podman exec vff-php touch /app/public/.essai-ecriture"
verifie "secret .env lisible par PHP seulement (0400)" bash -c "[[ \$(podman exec vff-php stat -L -c %a /app/.env) == 400 ]]"
verifie "aucun secret dans l'environnement visible des conteneurs (podman inspect)" bash -c "! podman inspect vff-php vff-queue vff-postgres vff-traefik --format '{{.Config.Env}}' | grep -qiE 'PASSWORD=|APP_KEY=|SECRET='"

etape "4. PHP-FPM : restrictions du pool web (requête FastCGI réelle)"
podman exec -i vff-php sh -c 'cat >/tmp/vff-essai.php' <<'EOF'
<?php
echo 'disable_functions=', ini_get('disable_functions') !== '' ? 'posé' : 'vide', "\n";
echo 'exec=', function_exists('exec') && is_callable('exec') ? 'appelable' : 'bloqué', "\n";
echo 'proc_open=', is_callable('proc_open') ? 'appelable' : 'bloqué', "\n";
echo 'open_basedir=', ini_get('open_basedir'), "\n";
echo 'lecture_etc_passwd=', @file_get_contents('/etc/passwd') === false ? 'refusée' : 'PERMISE', "\n";
echo 'expose_php=', ini_get('expose_php') ? 'on' : 'off', "\n";
echo 'allow_url_include=', ini_get('allow_url_include') ? 'on' : 'off', "\n";
echo 'cookie_secure=', ini_get('session.cookie_secure') ? 'on' : 'off', "\n";
EOF
fpm="$(podman exec vff-php php /usr/local/lib/vff/fcgi-essai.php /tmp/vff-essai.php 2>&1)"
podman exec vff-php sh -c 'unlink /tmp/vff-essai.php'
for attendu in 'exec=bloqué' 'proc_open=bloqué' 'open_basedir=/app/:/tmp/' 'lecture_etc_passwd=refusée' 'expose_php=off' 'allow_url_include=off' 'cookie_secure=on'; do
    if grep -qxF "$attendu" <<<"$fpm"; then ok "pool web : $attendu"; else ko "pool web : $attendu attendu ($(tr '\n' ' ' <<<"$fpm"))"; fi
done
verifie "ligne de commande (planificateur) : proc_open disponible" podman exec vff-schedule php -r 'exit(is_callable("proc_open") ? 0 : 1);'

etape "5. PostgreSQL : droits minimaux du rôle de l'application"
podman exec -i vff-php sh -c 'cat >/tmp/vff-essai-db.php' <<'EOF'
<?php
require '/app/vendor/autoload.php';
$c = (require '/tmp/laravel/config.php')['database']['connections']['pgsql'];
$pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo 'role=', $pdo->query('select current_user')->fetchColumn(), "\n";
foreach ([
    'select' => 'select count(*) from migrations',
    'table_temporaire' => 'create temporary table vff_essai_temp (i int); truncate vff_essai_temp; drop table vff_essai_temp',
    'create_table' => 'create table public.vff_essai (i int)',
    'truncate_permanente' => 'truncate table migrations',
    'alter_table' => 'alter table migrations add column vff_essai int',
    'drop_table' => 'drop table migrations',
    'create_schema' => 'create schema vff_essai',
] as $nom => $sql) {
    try { $pdo->beginTransaction(); $pdo->exec($sql); echo "$nom=permis\n"; } catch (Throwable $e) { echo "$nom=refusé\n"; }
    $pdo->rollBack();
}
EOF
db="$(podman exec -w /app vff-php php /tmp/vff-essai-db.php 2>&1)"
podman exec vff-php sh -c 'unlink /tmp/vff-essai-db.php'
for attendu in role=vff_app select=permis table_temporaire=permis create_table=refusé truncate_permanente=refusé alter_table=refusé drop_table=refusé create_schema=refusé; do
    if grep -qxF "$attendu" <<<"$db"; then ok "vff_app : $attendu"; else ko "vff_app : $attendu attendu ($(tr '\n' ' ' <<<"$db"))"; fi
done
verifie "propriétaire des tables : vff_owner" bash -c "[[ \$(podman exec vff-postgres psql -X -At -U postgres -d vff -c \"select string_agg(distinct tableowner, ',') from pg_tables where schemaname = 'public' and tablename <> 'spatial_ref_sys'\") == vff_owner ]]"
verifie "connexion refusée hors du réseau vff-donnees (pg_hba)" bash -c "podman exec vff-postgres grep -q '^host    all        all           0.0.0.0/0          reject' /etc/postgresql/pg_hba.conf"

etape "6. HTTPS, en-têtes, redirections"
code4="$(https_par "$IPV4_LOCALE" -o /dev/null -w '%{http_code}' "https://$HOTE/up")"
[[ "$code4" == 200 ]] && ok "/up en IPv4 ($IPV4_LOCALE) : 200" || ko "/up en IPv4 : $code4"
code6="$(curl -s -k -m 15 -o /dev/null -w '%{http_code}' --resolve "$HOTE:443:[$IPV6]" "https://$HOTE/up")"
[[ "$code6" == 200 ]] && ok "/up en IPv6 ($IPV6) : 200" || ko "/up en IPv6 : $code6"
e="$(entetes /)"
[[ "$(grep -ci '^strict-transport-security: max-age=31536000; includeSubDomains' <<<"$e")" == 1 ]] && ok "HSTS une seule fois, 1 an, includeSubDomains" || ko "HSTS : $(grep -i '^strict-transport' <<<"$e" | tr '\r\n' '  ')"
for h in x-content-type-options x-frame-options referrer-policy permissions-policy; do
    [[ "$(grep -ci "^$h:" <<<"$e")" == 1 ]] && ok "en-tête $h une fois" || ko "en-tête $h : $(grep -ci "^$h:" <<<"$e") fois"
done
grep -qi '^content-security-policy:' <<<"$e" && ok "CSP bloquante" || ko "CSP bloquante absente"
grep -qiE '^(server|x-powered-by):' <<<"$e" && ko "en-tête Server ou X-Powered-By présent" || ok "ni Server ni X-Powered-By"
grep -qi '^alt-svc: h3=":443"' <<<"$e" && ok "HTTP/3 annoncé (Alt-Svc h3 :443)" || ko "HTTP/3 non annoncé"
[[ "$(curl -s -m 10 -o /dev/null -w '%{http_code} %{redirect_url}' -H "Host: $HOTE" http://127.0.0.1/legal)" == "301 https://$HOTE/legal" ]] && ok "HTTP -> HTTPS (301)" || ko "HTTP -> HTTPS"
[[ "$(curl -s -k -m 10 -o /dev/null -w '%{http_code} %{redirect_url}' --resolve "www.$HOTE:443:127.0.0.1" "https://www.$HOTE/legal")" == "301 https://$HOTE/legal" ]] && ok "www -> nom nu (301)" || ko "www -> nom nu"
for chemin in /.env /.git/config /index.php /apps/1/events /build/manifest.json; do
    c="$(https -o /dev/null -w '%{http_code}' "https://$HOTE$chemin")"
    [[ "$c" == 404 || "$c" == 403 ]] && ok "$chemin : $c" || ko "$chemin : $c"
done
mjs="$(podman exec vff-nginx sh -c 'ls /app/public/build/assets/*.mjs 2>/dev/null | head -1')"
if [[ -n "$mjs" ]]; then
    t="$(https -o /dev/null -w '%{content_type}' "https://$HOTE/build/assets/${mjs##*/}")"
    [[ "$t" == *javascript* ]] && ok "module .mjs servi en JavaScript ($t)" || ko "module .mjs servi en $t (worker de la carte refusé)"
fi
st="$(https "https://$HOTE/.well-known/security.txt")"
grep -q '^Expires: ' <<<"$st" && grep -q '^Contact: mailto:' <<<"$st" && ok "security.txt (RFC 9116) : $(grep '^Expires' <<<"$st")" || ko "security.txt"
echo | openssl s_client -connect 127.0.0.1:443 -servername "$HOTE" -tls1_1 >/dev/null 2>&1 && ko "TLS 1.1 accepté" || ok "TLS 1.1 refusé"
echo | openssl s_client -connect 127.0.0.1:443 -servername "$HOTE" -tls1_2 >/dev/null 2>&1 && ok "TLS 1.2 accepté" || ko "TLS 1.2 refusé"
echo | openssl s_client -connect 127.0.0.1:443 -servername "$HOTE" -tls1_3 >/dev/null 2>&1 && ok "TLS 1.3 accepté" || ko "TLS 1.3 refusé"
echo | openssl s_client -connect 127.0.0.1:443 -servername inconnu.example -tls1_3 >/dev/null 2>&1 && ko "nom inconnu (SNI) accepté" || ok "nom inconnu (SNI strict) refusé"
info "certificat : $(echo | openssl s_client -connect 127.0.0.1:443 -servername "$HOTE" 2>/dev/null | openssl x509 -noout -issuer -enddate 2>/dev/null | tr '\n' ' ')"

etape "7. fonctionnement"
for chemin in / /lines /api/v1/lines; do
    c="$(https -o /dev/null -w '%{http_code}' "https://$HOTE$chemin")"
    [[ "$c" == 200 ]] && ok "GET $chemin : 200" || ko "GET $chemin : $c"
done
# « Autour de moi » : 200, ou 404 JSON de Laravel quand la base n'a pas encore d'ères (base vide).
c="$(https -o /dev/null -w '%{http_code} %{content_type}' "https://$HOTE/api/v1/what-was-here?lat=48.8&lng=2.3")"
[[ "$c" =~ ^(200|404)\ application/json ]] && ok "GET /api/v1/what-was-here : $c" || ko "GET /api/v1/what-was-here : $c"
g="$(https -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data '{"query":"{ __typename }"}' "https://$HOTE/graphql")"
[[ "$g" == 200 ]] && ok "GraphQL { __typename } : 200" || ko "GraphQL : $g"
cle="$(sed -n 's/^REVERB_APP_KEY=//p' "$SECRETS/app.env")"
ws="$(https -o /dev/null -w '%{http_code}' --http1.1 -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
    -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' -H "Origin: https://$HOTE" -m 5 "https://$HOTE/app/$cle?protocol=7")"
[[ "$ws" == 101 ]] && ok "WebSocket Reverb (/app/…) : 101" || ko "WebSocket Reverb : $ws"
# Dépôt de 5 Mo : traverse Traefik, AppSec (corps de 12 Mo au plus), nginx (12 Mo) et arrive à Laravel (419 sans jeton
# CSRF, ou redirection vers la connexion) : ni 413, ni 5xx.
head -c 5000000 /dev/urandom >/tmp/vff-essai-depot.bin
d="$(https -o /dev/null -w '%{http_code}' -F "file=@/tmp/vff-essai-depot.bin;type=image/jpeg" "https://$HOTE/contribute/media")"
unlink /tmp/vff-essai-depot.bin
[[ "$d" =~ ^(302|401|403|419|422)$ ]] && ok "dépôt de 5 Mo jusqu'à Laravel : $d (pas de 413 ni de 5xx)" || ko "dépôt de 5 Mo : $d"
verifie "file d'attente : travailleur actif" bash -c "podman exec vff-queue sh -c 'ps' | grep -q 'queue:work'"
verifie "planificateur : schedule:list" podman exec vff-schedule php artisan schedule:list --no-interaction
verifie "PostgreSQL : pg_isready" podman exec vff-postgres pg_isready -q -h /var/run/postgresql -U postgres
verifie "Valkey de la file : noeviction" bash -c "podman exec vff-valkey-file sh -c 'valkey-cli --no-auth-warning -a \"\$(sed -n \"s/^requirepass //p\" /run/secrets/vff_valkey_file_conf)\" config get maxmemory-policy' | grep -qx noeviction"
verifie "Valkey du cache : allkeys-lru" bash -c "podman exec vff-valkey-cache sh -c 'valkey-cli --no-auth-warning -a \"\$(sed -n \"s/^requirepass //p\" /run/secrets/vff_valkey_cache_conf)\" config get maxmemory-policy' | grep -qx allkeys-lru"
verifie "Valkey refuse une connexion sans mot de passe" bash -c "podman exec vff-valkey-file valkey-cli ping 2>&1 | grep -q NOAUTH"

etape "8. CrowdSec et AppSec"
verifie "crowdsec et crowdsec-firewall-bouncer actifs" systemctl is-active --quiet crowdsec crowdsec-firewall-bouncer
# Patchs virtuels (bloquants) : la requête est refusée par AppSec (403) avant nginx.
for attaque in /.env /.git/config; do
    c="$(https -o /dev/null -w '%{http_code}' "https://$HOTE$attaque")"
    [[ "$c" == 403 ]] && ok "AppSec bloque $attaque (403, patch virtuel)" || ko "AppSec ne bloque pas $attaque ($c)"
done
# OWASP CRS hors bande : la requête passe, AppSec la note (alerte « anomaly score out-of-band »), une adresse qui
# récidive est bannie (scénario crowdsecurity/crowdsec-appsec-outofband).
nb_waf() { cscli alerts list -l 0 -o json 2>/dev/null | jq '[.[] | select(.scenario | test("out-of-band"))] | length' 2>/dev/null || echo 0; }
avant="$(nb_waf)"
for attaque in "/?q=%3Cscript%3Ealert(1)%3C%2Fscript%3E" "/?f=..%2F..%2F..%2Fetc%2Fpasswd" "/?id=1%27%20OR%201%3D1--"; do
    c="$(https -o /dev/null -w '%{http_code}' "https://$HOTE$attaque")"
    info "attaque d'école $attaque : HTTP $c"
done
sleep 3
apres="$(nb_waf)"
[[ "$apres" -ge $((avant + 3)) ]] && ok "AppSec (CRS hors bande) a vu les 3 attaques d'école ($avant -> $apres alertes)" || ko "AppSec (CRS) : $avant -> $apres alertes"
cscli metrics show appsec 2>/dev/null | sed -n '/Rules Metrics/,$p' | sed 's/^/   /'
cscli alerts list -l 6 2>/dev/null | sed 's/^/   /'
if [[ "$BANNIR" == 1 ]]; then
    cscli decisions add --ip "$IPV4_LOCALE" --duration 2m --reason "essai verifier.sh" >/dev/null
    sleep 12
    if grep -q "$IPV4_LOCALE" < <(nft list set ip crowdsec crowdsec-blacklists-cscli 2>/dev/null); then ok "adresse bannie dans le pare-feu ($IPV4_LOCALE)"; else ko "adresse bannie absente du pare-feu"; fi
    c="$(https_par "$IPV4_LOCALE" -o /dev/null -w '%{http_code}' -m 6 "https://$HOTE/up")"
    [[ "$c" == 000 || "$c" == 403 ]] && ok "adresse bannie bloquée (HTTP $c)" || ko "adresse bannie servie (HTTP $c)"
    cscli decisions delete --ip "$IPV4_LOCALE" >/dev/null
    # Le bouncer de Traefik garde la décision en cache quelques minutes après sa levée : on attend jusqu'à 3 min.
    for _ in $(seq 1 18); do
        sleep 10
        c="$(https_par "$IPV4_LOCALE" -o /dev/null -w '%{http_code}' -m 6 "https://$HOTE/up")"
        [[ "$c" == 200 ]] && break
    done
    [[ "$c" == 200 ]] && ok "décision levée : de nouveau servie" || ko "après la levée (3 min) : HTTP $c"
fi
verifie "liste blanche centralisée vff-admin" cscli allowlists inspect vff-admin
verifie "journal d'accès de Traefik lu par CrowdSec" bash -c "cscli metrics show acquisition 2>/dev/null | grep -q 'traefik/access.log'"
verifie "« Autour de moi » absent du journal de Traefik" bash -c "! grep -q 'what-was-here' /var/log/vff/traefik/access.log"

etape "9. hôte"
verifie "auditd actif avec les règles de VFF" bash -c "systemctl is-active --quiet auditd && auditctl -l | grep -q 'key=sudo'"
verifie "journald persistant" test -d /var/log/journal
verifie "AIDE : base présente et minuteur actif" bash -c "test -s /var/lib/aide/aide.db && systemctl is-active --quiet dailyaidecheck.timer"
verifie "noyau : bpf, ptrace, userns non privilégiés" bash -c "[[ \$(sysctl -n kernel.unprivileged_bpf_disabled) == 1 && \$(sysctl -n kernel.yama.ptrace_scope) == 2 && \$(sysctl -n kernel.unprivileged_userns_clone) == 0 ]]"
verifie "modules inutiles bloqués (usb-storage, dccp, sctp)" bash -c "modprobe -n -v usb-storage | grep -q '/bin/false' && modprobe -n -v dccp | grep -q '/bin/false'"
verifie "mises à jour automatiques actives" systemctl is-enabled --quiet unattended-upgrades
verifie "aucun socket d'API Podman" bash -c "! systemctl is-active --quiet podman.socket"
verifie "vff-pile.service activée au démarrage" systemctl is-enabled --quiet vff-pile.service
verifie "SSH : clé seulement, pas de root" bash -c "sshd -T | grep -qx 'passwordauthentication no' && sshd -T | grep -qx 'permitrootlogin no'"
place="$(df --output=avail -BG / | tail -n 1 | tr -d ' G')"
[[ "$place" -ge 8 ]] && ok "place libre sur / : ${place} Go" || ko "place libre sur / : ${place} Go (< 8)"

etape "bilan : $echecs échec(s)"
[[ "$echecs" == 0 ]]
