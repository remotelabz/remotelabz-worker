#!/bin/bash
cd /opt/remotelabz-worker

export COMPOSER_ALLOW_SUPERUSER=1
export COMPOSER_NO_INTERACTION=1

SOURCE_DIR="/opt/remotelabz-worker"
WORK_DIR="$(pwd)"

# ---------------------------------------------------------------------------
# Statut de la mise a jour, consulte par la page Update du front (SSH).
# Fichier : /opt/remotelabz-worker/var/update-status.json
# ---------------------------------------------------------------------------
UPDATE_STATUS_FILE="/opt/remotelabz-worker/var/update-status.json"
UPDATE_LOG_FILE="/opt/remotelabz-worker/var/log/update.log"

write_update_status() {
    local state="$1"
    local exit_code="${2:-}"
    [ -d "$(dirname "$UPDATE_STATUS_FILE")" ] || mkdir -p "$(dirname "$UPDATE_STATUS_FILE")"
    php -r '
        $file = $argv[1]; $state = $argv[2]; $exitCode = $argv[3] === "" ? null : (int) $argv[3];
        $data = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $entry = [
            "state" => $state,
            "started_at" => $data["worker"]["started_at"] ?? date("c"),
            "updated_at" => date("c"),
        ];
        if ($state === "done" || $state === "error") {
            $entry["finished_at"] = date("c");
        }
        if ($exitCode !== null) {
            $entry["exit_code"] = $exitCode;
        }
        $data["worker"] = array_merge($data["worker"] ?? [], $entry);
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    ' "$UPDATE_STATUS_FILE" "$state" "$exit_code" 2>/dev/null || true
}

on_exit() {
    local code=$?
    if [ "$code" -eq 0 ]; then
        write_update_status "done" 0
    else
        write_update_status "error" "$code"
        echo "MISE A JOUR ECHOUEE (code $code), voir $UPDATE_LOG_FILE" >&2
    fi
}
trap on_exit EXIT
write_update_status "running"
# ---------------------------------------------------------------------------

# Les dépôts sont publics : on essaie sans credentials (un token/header obsolète
# en config globale provoque un "Username for 'https://github.com':" même sur un
# dépôt public), puis avec la config normale si besoin (dépôt privé).
export GIT_TERMINAL_PROMPT=0

AUTH_ARGS=(-c credential.helper= -c http.extraHeader=)

safe_dir() {
    git config --global --get-all safe.directory 2>/dev/null | grep -qxF "$1" ||
        git config --global --add safe.directory "$1"
}

hote() {
    printf '%s\n' "$1" | sed -E -e 's#^[a-zA-Z][a-zA-Z0-9+.-]*://##' -e 's#^[^/@]+@##' -e 's#[/:].*$##'
}

git_pub() {
    git "${AUTH_ARGS[@]}" "$@" || git "$@"
}

git_erreur() {
    echo "ERREUR : $1" >&2
    echo "  Dépôt distant    : $(git remote get-url origin 2>/dev/null || echo inconnu)" >&2
    echo "  Paramètres git   : (valeurs masquées)" >&2
    git config --show-origin --name-only --get-regexp '^(credential|http|url)\.' >&2 || true
    echo "  Causes possibles : credential/token obsolète, proxy (http.proxy)," >&2
    echo "                    ou dépôt distant privé nécessitant un jeton." >&2
    exit 1
}

bundle() {
    local nom="$1"
    local version="$2"
    local dir="$WORK_DIR/lib/$nom"

    if [ -e "$dir/.git" ]; then
        echo "$nom existe déjà, mise à jour."
        safe_dir "$dir"
        git_pub -C "$dir" fetch --tags ||
            echo "AVERTISSEMENT : fetch impossible pour $nom, version locale conservée."
        git_pub -C "$dir" checkout "$version" ||
            git_erreur "impossible de passer $nom en $version."
        return
    fi

    mkdir -p "$WORK_DIR/lib"
    if [ -d "$dir" ]; then
        local copie="$dir.copie-$(date +%Y%m%d%H%M%S)"
        echo "$nom existe sans dépôt git : déplacement vers $copie puis re-clonage."
        mv "$dir" "$copie" || git_erreur "impossible de déplacer $dir."
    fi

    echo "Clonage de $nom (version $version)"
    git_pub clone "https://github.com/remotelabz/$nom" "$dir" ||
        git_erreur "échec du clonage de https://github.com/remotelabz/$nom"
    git_pub -C "$dir" fetch --tags || true
    git_pub -C "$dir" checkout "$version" ||
        git_erreur "impossible de passer $nom en $version."
    safe_dir "$dir"
}

safe_dir "$SOURCE_DIR"
HOSTES="github.com"
for url in $(git remote get-url origin 2>/dev/null || true); do
    host=$(hote "$url")
    if printf '%s\n' "$host" | grep -Eq '^[A-Za-z0-9.-]+$'; then
        case " $HOSTES " in
            *" $host "*) ;;
            *) HOSTES="$HOSTES $host" ;;
        esac
    fi
done
for host in $HOSTES; do
    AUTH_ARGS+=(-c "credential.https://$host.helper=" -c "http.https://$host.extraHeader=")
done

git_pub fetch || git_erreur "git fetch a échoué, mise à jour interrompue."

bundle network-bundle 1.0.4
bundle remotelabz-message-bundle 1.0.10

mv $SOURCE_DIR/config/packages/messenger.yaml ~/
git restore $SOURCE_DIR/config/packages/messenger.yaml
mv $SOURCE_DIR/config/packages/dev/web_profiler.yaml ~/
git restore $SOURCE_DIR/config/packages/dev/web_profiler.yaml
git_pub pull || git_erreur "git pull a échoué, mise à jour interrompue."
mv ~/messenger.yaml $SOURCE_DIR/config/packages/messenger.yaml
mv ~/web_profiler.yaml $SOURCE_DIR/config/packages/dev/web_profiler.yaml

# Le messenger.yaml local est conservé pendant la mise à jour : on s'assure que
# le routage de la réponse de collecte d'IP (DeviceInfoMessage -> front) y
# figure bien, sinon le worker résout l'IP mais ne la renvoie jamais au front.
MESSAGER_CFG=$SOURCE_DIR/config/packages/messenger.yaml
if ! grep -qE 'DeviceInfoMessage.{0,2}: +front' "$MESSAGER_CFG"; then
    sed -i '/^[[:space:]]*routing:$/a\            '"'"'Remotelabz\\Message\\Message\\DeviceInfoMessage'"'"': front' "$MESSAGER_CFG"
fi
if ! grep -qE 'DeviceInfoMessage.{0,2}: +front' "$MESSAGER_CFG"; then
    echo "ATTENTION: routage DeviceInfoMessage absent de $MESSAGER_CFG, a ajouter manuellement sous \"routing:\""
fi

# Synchronise les fichiers sudoers installés par install.sh.
# Chaque fichier est validé (visudo -cf) avant d'être remplacé, avec backup
# de l'ancien : on ne doit jamais casser les règles sudo existantes.
#  - remotelabz-front   : liste explicite d'unités, compatible sudo-rs et GNU sudo
#  - remotelabz-runtime : wildcards dans les arguments, GNU sudo uniquement
SUDOERS_DIR="/etc/sudoers.d"
for sudoers_name in remotelabz-front remotelabz-runtime; do
    SUDOERS_SRC="$SOURCE_DIR/config/sudo/$sudoers_name"
    SUDOERS_DST="$SUDOERS_DIR/$sudoers_name"
    [ -f "$SUDOERS_SRC" ] || continue
    if [ ! -f "$SUDOERS_DST" ] || ! cmp -s "$SUDOERS_SRC" "$SUDOERS_DST"; then
        [ -d "$SUDOERS_DIR" ] || install -d -m 750 "$SUDOERS_DIR"
        if [ -f "$SUDOERS_DST" ]; then
            cp -a "$SUDOERS_DST" "$SUDOERS_DST.bak.$(date +%s)"
        fi
        sudoers_tmp=$(mktemp "$SUDOERS_DIR/.$sudoers_name.XXXXXX")
        cp "$SUDOERS_SRC" "$sudoers_tmp"
        chown root:root "$sudoers_tmp"
        chmod 440 "$sudoers_tmp"
        if visudo -cf "$sudoers_tmp" >/dev/null 2>&1; then
            mv -f "$sudoers_tmp" "$SUDOERS_DST"
            chmod 440 "$SUDOERS_DST"
            echo "Mise à jour de $SUDOERS_DST"
        else
            rm -f "$sudoers_tmp"
            echo "ERREUR : $SUDOERS_SRC contient une erreur de syntaxe, $SUDOERS_DST non modifié" >&2
        fi
    fi
done

# L'ancien fichier monolithique (regex, non lu par sudo-rs) est remplacé par
# les deux fichiers ci-dessus : retrait avec backup des règles redondantes.
if [ -f "$SUDOERS_DIR/remotelabz-worker" ]; then
    cp -a "$SUDOERS_DIR/remotelabz-worker" "$SUDOERS_DIR/remotelabz-worker.bak.$(date +%s)"
    rm -f "$SUDOERS_DIR/remotelabz-worker"
    echo "Suppression de $SUDOERS_DIR/remotelabz-worker (remplacé par remotelabz-front + remotelabz-runtime)"
fi

# Les règles runtime utilisent des wildcards : GNU sudo est requis. On installe
# le paquet si besoin et on (re)bascule l'alternative — les workers installés ou
# upgradés (24.04 -> 26.04) avant cette correction n'avaient jamais été rattrapés.
if [ ! -x /usr/bin/sudo.ws ]; then
    apt-get install -y sudo || echo "AVERTISSEMENT : impossible d'installer le paquet sudo (GNU), l'alternative ne sera pas basculée" >&2
fi
if [ -x /usr/bin/sudo.ws ] && command -v update-alternatives >/dev/null 2>&1; then
    update-alternatives --set sudo /usr/bin/sudo.ws || true
fi

# Les règles sudoers ciblent le groupe %remotelabz-worker : on s'assure que les
# utilisateurs en sont membres (les anciennes installations ne le garantissaient pas).
usermod -aG remotelabz-worker remotelabz-worker || true
usermod -aG remotelabz-worker www-data || true

# Configuration Apache : on conserve le port et le chemin d'installation locaux.
APACHE_SRC="$SOURCE_DIR/config/apache/100-remotelabz-worker.conf"
APACHE_DST="/etc/apache2/sites-available/100-remotelabz-worker.conf"
if [ -f "$APACHE_SRC" ]; then
    apache_tmp=$(mktemp)
    cp "$APACHE_SRC" "$apache_tmp"
    if [ -f "$APACHE_DST" ]; then
        apache_port=$(sed -nE 's/^[[:space:]]*<VirtualHost[[:space:]]+\*:([0-9]+)>.*/\1/p' "$APACHE_DST" | head -n 1)
        if [ -n "$apache_port" ]; then
            sed -i -E "s/(<VirtualHost[[:space:]]+\*:)[0-9]+>/\1${apache_port}>/" "$apache_tmp"
        fi
    fi
    source_dir_sed=$(printf '%s' "$SOURCE_DIR" | sed 's/[&|\\]/\\&/g')
    sed -i "s|/opt/remotelabz-worker|${source_dir_sed}|g" "$apache_tmp"
    if [ ! -f "$APACHE_DST" ] || ! cmp -s "$apache_tmp" "$APACHE_DST"; then
        apache_backup=$(mktemp)
        if [ -f "$APACHE_DST" ]; then
            cp "$APACHE_DST" "$apache_backup"
        fi
        install -m 644 -o root -g root "$apache_tmp" "$APACHE_DST"
        ln -fs "$APACHE_DST" /etc/apache2/sites-enabled/100-remotelabz-worker.conf
        if apache2ctl configtest >/dev/null 2>&1; then
            echo "Mise à jour de $APACHE_DST"
            if systemctl is-active --quiet apache2; then
                systemctl reload apache2
            fi
        else
            echo "ERREUR : configuration Apache invalide, restauration de $APACHE_DST" >&2
            if [ -s "$apache_backup" ]; then
                install -m 644 -o root -g root "$apache_backup" "$APACHE_DST"
            else
                rm -f "$APACHE_DST" /etc/apache2/sites-enabled/100-remotelabz-worker.conf
            fi
        fi
        rm -f "$apache_backup"
    fi
    rm -f "$apache_tmp"
fi

# Drop-in systemd Apache : le durcissement d'Ubuntu 26 (ProtectHome,
# ProcSubset=pid, InaccessiblePaths=/etc/sudoers) casse l'API du worker (500
# sur var/log et var/cache, lxc-ls vide, sudo NOPASSWD introuvable).
APACHE_OVERRIDE_SRC="$SOURCE_DIR/config/apache/apache2-remotelabz-worker.override.conf"
APACHE_OVERRIDE_DIR="/etc/systemd/system/apache2.service.d"
APACHE_OVERRIDE_DST="$APACHE_OVERRIDE_DIR/remotelabz-worker.conf"
if [ -f "$APACHE_OVERRIDE_SRC" ]; then
    worker_var_dir="$(readlink -f "$SOURCE_DIR")/var"
    mkdir -p "$worker_var_dir"
    apache_override_tmp=$(mktemp)
    sed "s|@WORKER_VAR_DIR@|${worker_var_dir}|g" "$APACHE_OVERRIDE_SRC" > "$apache_override_tmp"
    if [ ! -f "$APACHE_OVERRIDE_DST" ] || ! cmp -s "$apache_override_tmp" "$APACHE_OVERRIDE_DST"; then
        install -d -m 755 "$APACHE_OVERRIDE_DIR"
        install -m 644 -o root -g root "$apache_override_tmp" "$APACHE_OVERRIDE_DST"
        echo "Mise à jour de $APACHE_OVERRIDE_DST"
        systemctl daemon-reload
        if systemctl is-active --quiet apache2; then
            systemctl restart apache2
        fi
    fi
    rm -f "$apache_override_tmp"
fi

# Logrotate et tmpfiles (socket qemu-guest-agent dans /run/remotelabz)
for pair in \
    "config/logrotate/remotelabz-worker:/etc/logrotate.d/remotelabz-worker" \
    "config/tmpfiles/remotelabz-worker.conf:/usr/lib/tmpfiles.d/remotelabz-worker.conf"; do
    src="$SOURCE_DIR/${pair%%:*}"
    dst="${pair#*:}"
    if [ -f "$src" ] && { [ ! -f "$dst" ] || ! cmp -s "$src" "$dst"; }; then
        [ -d "$(dirname "$dst")" ] || install -d -m 0755 "$(dirname "$dst")"
        install -m 644 -o root -g root "$src" "$dst"
        echo "Mise à jour de $dst"
    fi
done
if [ -f "$SOURCE_DIR/config/tmpfiles/remotelabz-worker.conf" ]; then
    systemd-tmpfiles --create "$SOURCE_DIR/config/tmpfiles/remotelabz-worker.conf" || true
fi

# Unités systemd : liens symboliques vers bin/systemd du dépôt.
# On note les unités nouvellement ajoutées pour ne démarrer qu'elles.
declare -a NEW_SYSTEMD_UNITS=()
for service_file in "$SOURCE_DIR"/bin/systemd/*; do
    [ -e "$service_file" ] || continue
    filename=$(basename "$service_file")
    target="/etc/systemd/system/$filename"

    if [ ! -e "$target" ] && [ ! -L "$target" ]; then
        NEW_SYSTEMD_UNITS+=("$filename")
        echo "Ajout de l'unité systemd $filename"
    fi

    if [ -L "$target" ] && [ "$(readlink -f "$target")" = "$(readlink -f "$service_file")" ]; then
        continue
    fi

    # Créer le lien symbolique
    ln -sfn "$service_file" "$target"
done

# Rafraîchit /usr/local/bin/composer avec le composer.phar du dépôt : les
# versions antérieures à 2.10 affichent "curl_close() is deprecated" en PHP 8.5.
if [ "$(id -u)" -eq 0 ] && [ -f "$SOURCE_DIR/composer.phar" ]; then
    if ! cmp -s "$SOURCE_DIR/composer.phar" /usr/local/bin/composer; then
        echo "Mise à jour de /usr/local/bin/composer depuis composer.phar"
        cp "$SOURCE_DIR/composer.phar" /usr/local/bin/composer
        chmod 755 /usr/local/bin/composer
    fi
fi

composer update --no-interaction
php bin/console cache:clear
chown remotelabz-worker:www-data * -R
chmod g+w /opt/remotelabz-worker/var -R
chown :remotelabz-worker /var/lib/lxc
chmod g+w /var/lib/lxc
systemctl daemon-reload

# Active les services/timers non encore activés (sans les démarrer ni les relancer).
for service_file in "$SOURCE_DIR"/bin/systemd/*; do
    [ -e "$service_file" ] || continue
    filename=$(basename "$service_file")
    unit_type="${filename##*.}"

    case "$unit_type" in
        service|timer)
            ;;
        *)
            # Les slices sont des unités statiques : rien à activer ni à démarrer
            continue
            ;;
    esac

    enabled_state=$(systemctl is-enabled "$filename" 2>/dev/null)
    if [ "$enabled_state" != "enabled" ] && [ "$enabled_state" != "linked" ] && [ "$enabled_state" != "static" ]; then
        echo "Activation de $filename (état actuel : $enabled_state)"
        systemctl enable "$filename"
    fi
done

# Redémarre uniquement le service worker. Les VM, conteneurs et websockify
# tournent dans des scopes/unités séparés : aucun autre service n'est relancé.
echo "Redémarrage de remotelabz-worker.service"
systemctl restart remotelabz-worker.service

# Les unités qui viennent d'être ajoutées ne concernent pas d'instances en
# cours : on peut les démarrer pour qu'elles prennent effet immédiatement.
for filename in "${NEW_SYSTEMD_UNITS[@]}"; do
    [ "$filename" = "remotelabz-worker.service" ] && continue
    unit_type="${filename##*.}"
    case "$unit_type" in
        service|timer)
            echo "Démarrage de la nouvelle unité $filename"
            systemctl start "$filename" || \
                echo "AVERTISSEMENT : impossible de démarrer $filename" >&2
            ;;
    esac
done

# Vérifie l'état de toutes les unités de bin/systemd sans rien redémarrer.
echo "Vérification de l'état des unités systemd (aucun redémarrage)"
verification_errors=0
for service_file in "$SOURCE_DIR"/bin/systemd/*; do
    [ -e "$service_file" ] || continue
    filename=$(basename "$service_file")
    unit_type="${filename##*.}"

    load_state=$(systemctl show -p LoadState --value "$filename" 2>/dev/null)
    active_state=$(systemctl show -p ActiveState --value "$filename" 2>/dev/null)
    sub_state=$(systemctl show -p SubState --value "$filename" 2>/dev/null)
    unit_file_state=$(systemctl show -p UnitFileState --value "$filename" 2>/dev/null)
    service_type=$(systemctl show -p Type --value "$filename" 2>/dev/null)
    result=$(systemctl show -p Result --value "$filename" 2>/dev/null)

    if [ "$load_state" != "loaded" ]; then
        echo "ERREUR $filename : non chargé (LoadState=$load_state)" >&2
        verification_errors=$((verification_errors + 1))
        continue
    fi

    case "$unit_type" in
        service)
            if [ "$service_type" = "oneshot" ]; then
                if [ "$active_state" = "active" ] || [ "$active_state" = "activating" ] || [ "$result" = "success" ]; then
                    echo "OK     $filename : $active_state/$sub_state (oneshot, résultat=$result)"
                else
                    echo "ERREUR $filename : $active_state/$sub_state (résultat=$result)" >&2
                    verification_errors=$((verification_errors + 1))
                fi
            elif [ "$active_state" = "active" ]; then
                echo "OK     $filename : $active_state/$sub_state"
            else
                echo "ERREUR $filename : $active_state/$sub_state" >&2
                verification_errors=$((verification_errors + 1))
            fi
            ;;
        timer)
            if [ "$active_state" = "active" ]; then
                echo "OK     $filename : $active_state/$sub_state"
            else
                echo "ERREUR $filename : $active_state/$sub_state" >&2
                verification_errors=$((verification_errors + 1))
            fi
            ;;
        slice)
            echo "INFO   $filename : $active_state/$sub_state ($unit_file_state)"
            ;;
        *)
            echo "INFO   $filename : $active_state/$sub_state ($unit_file_state)"
            ;;
    esac
done

# Une unité appartient à RemoteLabz si son nom commence par remotelabz- ou si
# elle est placée dans l'un de nos slices (scopes qemu, services lxc/ttyd...).
unite_remotelabz() {
    local unit="$1" unit_slice
    case "$unit" in
        remotelabz-*) return 0 ;;
    esac
    unit_slice=$(systemctl show -p Slice --value "$unit" 2>/dev/null)
    case "$unit_slice" in
        remotelabz-worker-*) return 0 ;;
    esac
    return 1
}

# Signale les unités en échec (y compris les instances qemu/lxc/websockify/ttyd)
# sans jamais les redémarrer.
failed_units=$(systemctl --failed --no-legend --plain 2>/dev/null | awk '{print $1}')
if [ -n "$failed_units" ]; then
    echo "ATTENTION : unités systemd en échec :" >&2
    for unit in $failed_units; do
        echo "  - $unit" >&2
        if unite_remotelabz "$unit"; then
            verification_errors=$((verification_errors + 1))
        fi
    done
fi

instance_units=""
for unit in $(systemctl list-units --all --no-legend --plain 'qemu-*' 'lxc-*' 'websockify-*' 'ttyd-*' 2>/dev/null | awk '{print $1}'); do
    unit_slice=$(systemctl show -p Slice --value "$unit" 2>/dev/null)
    case "$unit_slice" in
        remotelabz-worker-*)
            instance_units="${instance_units}${unit} (${unit_slice})"$'\n'
            ;;
    esac
done
if [ -n "$instance_units" ]; then
    echo "Unités d'instances en cours (non redémarrées) :"
    printf '%s' "$instance_units"
fi

if [ "$verification_errors" -gt 0 ]; then
    echo "ATTENTION : $verification_errors anomalie(s) systemd détectée(s), vérifier avec systemctl status <unité>" >&2
    exit 1
fi
echo "Toutes les unités systemd de bin/systemd sont fonctionnelles."
