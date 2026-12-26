#!/bin/bash
#if  [ -f package-lock.json ]; then
#    rm package-lock.json
#fi;
cd /opt/remotelabz

# Le script est lance en root via sudo (interface Update ou CLI) : sans ces
# variables, composer affiche un avertissement root et attend une confirmation
# interactive ("Continue as root/super user [yes]?") puis desactive les plugins.
export COMPOSER_ALLOW_SUPERUSER=1
export COMPOSER_NO_INTERACTION=1
# Le service systemd ne definit pas HOME par defaut : git --global (safe
# directory) et composer en ont besoin.
if [ -z "${HOME:-}" ]; then
    export HOME=/root
fi

# ---------------------------------------------------------------------------
# Statut de la mise a jour, consulte par la page Update du front
# (GET /admin/update/status). Fichier : /opt/remotelabz/var/update-status.json
# ---------------------------------------------------------------------------
UPDATE_STATUS_FILE="/opt/remotelabz/var/update-status.json"
UPDATE_LOG_FILE="/opt/remotelabz/var/log/update-front.log"

# Toute la sortie du script (interface Update via le service systemd ou CLI) est
# prefixee par un horodatage et ajoutee au fichier de log. On re-execute le
# script dans un pipeline (variable sentinelle pour eviter la recursion) afin
# que le processus parent attende le logger et propage le code de retour.
if [ "${REMOTELABZ_UPDATE_LOGGING:-}" != "1" ]; then
    export REMOTELABZ_UPDATE_LOGGING=1
    mkdir -p "$(dirname "$UPDATE_LOG_FILE")"
    /bin/bash "$0" "$@" 2>&1 | while IFS= read -r line; do
        printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$line"
    done | tee -a "$UPDATE_LOG_FILE"
    exit "${PIPESTATUS[0]}"
fi

set -e

add_safe_directory() {
    local dir existing
    dir=$(realpath "$1" 2>/dev/null || printf '%s' "$1")
    existing=$(git config --global --get-all safe.directory 2>/dev/null || true)
    if ! printf '%s\n' "$existing" | grep -qxF "$dir"; then
        git config --global --add safe.directory "$dir"
    fi
}

write_update_status() {
    local state="$1"
    local exit_code="${2:-}"
    [ -d "$(dirname "$UPDATE_STATUS_FILE")" ] || mkdir -p "$(dirname "$UPDATE_STATUS_FILE")"
    php -r '
        $file = $argv[1]; $state = $argv[2]; $exitCode = $argv[3] === "" ? null : (int) $argv[3];
        $data = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $entry = [
            "state" => $state,
            "started_at" => $data["front"]["started_at"] ?? date("c"),
            "updated_at" => date("c"),
        ];
        if ($state === "done" || $state === "error") {
            $entry["finished_at"] = date("c");
        }
        if ($exitCode !== null) {
            $entry["exit_code"] = $exitCode;
        }
        $data["front"] = array_merge($data["front"] ?? [], $entry);
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    ' "$UPDATE_STATUS_FILE" "$state" "$exit_code" 2>/dev/null || true
}

restore_local_files() {
    if [ -f "$HOME/messenger.yaml" ]; then
        mv "$HOME/messenger.yaml" /opt/remotelabz/config/packages/messenger.yaml || true
    fi
    if [ -f "$HOME/web_profiler.yaml" ]; then
        mv "$HOME/web_profiler.yaml" /opt/remotelabz/config/packages/dev/web_profiler.yaml || true
    fi
    if [ -f "$HOME/yarn.lock" ]; then
        mv "$HOME/yarn.lock" /opt/remotelabz/yarn.lock || true
    fi
}

on_exit() {
    local code=$?
    restore_local_files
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
mv /opt/remotelabz/config/packages/messenger.yaml ~/
git restore /opt/remotelabz/config/packages/messenger.yaml
mv /opt/remotelabz/config/packages/dev/web_profiler.yaml ~/
git restore /opt/remotelabz/config/packages/dev/web_profiler.yaml
mv /opt/remotelabz/yarn.lock ~/
git restore /opt/remotelabz/yarn.lock
WORK_DIR=$(pwd)
add_safe_directory "$WORK_DIR"
git fetch
if [ ! -d "lib/network-bundle" ]; then
    echo "Clonage de network-bundle"
    git clone https://github.com/remotelabz/network-bundle "$WORK_DIR/lib/network-bundle"
    add_safe_directory "$WORK_DIR/lib/network-bundle"
    git -C "$WORK_DIR/lib/network-bundle" fetch --tags
    git -C "$WORK_DIR/lib/network-bundle" checkout 1.0.4
else
    echo "lib/network-bundle existe déjà, mise à jour."
    add_safe_directory "$WORK_DIR/lib/network-bundle"
    git -C "$WORK_DIR/lib/network-bundle" fetch --tags
    git -C "$WORK_DIR/lib/network-bundle" checkout 1.0.4
fi

# Clone remotelabz-message-bundle si le répertoire n'existe pas
if [ ! -d "lib/remotelabz-message-bundle" ]; then
    echo "Clonage de remotelabz-message-bundle"
    git clone https://github.com/remotelabz/remotelabz-message-bundle "$WORK_DIR/lib/remotelabz-message-bundle"
    add_safe_directory "$WORK_DIR/lib/remotelabz-message-bundle"
    git -C "$WORK_DIR/lib/remotelabz-message-bundle" fetch --tags
    git -C "$WORK_DIR/lib/remotelabz-message-bundle" checkout 1.0.10
else
    echo "lib/remotelabz-message-bundle existe déjà, mise à jour."
    add_safe_directory "$WORK_DIR/lib/remotelabz-message-bundle"
    git -C "$WORK_DIR/lib/remotelabz-message-bundle" fetch --tags
    git -C "$WORK_DIR/lib/remotelabz-message-bundle" checkout 1.0.10
fi

git pull
mv ~/messenger.yaml /opt/remotelabz/config/packages/messenger.yaml
mv ~/web_profiler.yaml /opt/remotelabz/config/packages/dev/web_profiler.yaml
mv ~/yarn.lock /opt/remotelabz/yarn.lock
# Le messenger.yaml local est conserve pendant la mise a jour : on s'assure que
# le routage de SecurityMessage (topologie des labs partages) y figure bien,
# sinon le front ne peut plus diffuser vers les workers.
MESSAGER_CFG=/opt/remotelabz/config/packages/messenger.yaml
if ! grep -q 'SecurityMessage: worker' "$MESSAGER_CFG"; then
    sed -i '/^[[:space:]]*routing:$/a\            Remotelabz\\Message\\Message\\SecurityMessage: worker' "$MESSAGER_CFG"
fi
if ! grep -q 'SecurityMessage: worker' "$MESSAGER_CFG"; then
    echo "ATTENTION: routage SecurityMessage absent de $MESSAGER_CFG, a ajouter manuellement sous \"routing:\""
fi
# Idem pour la collecte d'IP d'instance (requete front -> worker, reponse worker -> front).
if ! grep -qE 'DeviceInfoRequestMessage.{0,2}: +worker' "$MESSAGER_CFG"; then
    sed -i '/^[[:space:]]*routing:$/a\            Remotelabz\\Message\\Message\\DeviceInfoRequestMessage: worker' "$MESSAGER_CFG"
fi
if ! grep -qE 'DeviceInfoMessage.{0,2}: +front' "$MESSAGER_CFG"; then
    sed -i '/^[[:space:]]*routing:$/a\            Remotelabz\\Message\\Message\\DeviceInfoMessage: front' "$MESSAGER_CFG"
fi
if ! grep -qE 'DeviceInfoRequestMessage.{0,2}: +worker' "$MESSAGER_CFG"; then
    echo "ATTENTION: routage DeviceInfoRequestMessage absent de $MESSAGER_CFG, a ajouter manuellement sous \"routing:\""
fi
composer update --no-interaction
yarn exec update-browserslist-db
yarn encore prod
php bin/console doctrine:migrations:migrate -n
#npx browserslist@latest --update-db
php bin/console cache:clear
chown remotelabz:www-data * -R
chmod ug+rw /opt/remotelabz/config/templates/*
chmod g+w /opt/remotelabz/public/uploads -R
chmod g+r config/jwt/private.pem
chmod g+w /opt/remotelabz/config/packages/messenger.yaml
# Install the current application sudo rules only after validating both the
# source file and the complete sudoers configuration. Keep a rollback copy in
# case adding the file makes the system-wide configuration invalid.
SUDOERS_SOURCE=/opt/remotelabz/config/sudo/remotelabz
SUDOERS_TARGET=/etc/sudoers.d/remotelabz
if [ ! -f "$SUDOERS_SOURCE" ]; then
    echo "ERROR: sudoers source file not found: $SUDOERS_SOURCE"
    exit 1
fi
if ! visudo -c -f "$SUDOERS_SOURCE"; then
    echo "ERROR: refusing to install invalid sudoers source: $SUDOERS_SOURCE"
    exit 1
fi
SUDOERS_TEMP=$(mktemp /etc/sudoers.d/.remotelabz.XXXXXX) || {
    echo "ERROR: unable to create temporary sudoers file"
    exit 1
}
if ! install -o root -g root -m 0440 "$SUDOERS_SOURCE" "$SUDOERS_TEMP"; then
    rm -f "$SUDOERS_TEMP"
    echo "ERROR: unable to prepare sudoers file"
    exit 1
fi
if ! visudo -c -f "$SUDOERS_TEMP"; then
    rm -f "$SUDOERS_TEMP"
    echo "ERROR: refusing to install invalid staged sudoers file"
    exit 1
fi
SUDOERS_BACKUP=
if [ -e "$SUDOERS_TARGET" ] || [ -L "$SUDOERS_TARGET" ]; then
    SUDOERS_BACKUP=$(mktemp /etc/sudoers.d/.remotelabz.backup.XXXXXX) || {
        rm -f "$SUDOERS_TEMP"
        echo "ERROR: unable to create sudoers rollback file"
        exit 1
    }
    if ! cp -a "$SUDOERS_TARGET" "$SUDOERS_BACKUP"; then
        rm -f "$SUDOERS_TEMP" "$SUDOERS_BACKUP"
        echo "ERROR: unable to back up existing sudoers file"
        exit 1
    fi
fi
if ! mv -f "$SUDOERS_TEMP" "$SUDOERS_TARGET"; then
    rm -f "$SUDOERS_TEMP"
    if [ -n "$SUDOERS_BACKUP" ]; then
        rm -f "$SUDOERS_BACKUP"
    fi
    echo "ERROR: unable to install sudoers file"
    exit 1
fi
if ! visudo -c; then
    echo "ERROR: system sudoers validation failed; restoring previous configuration"
    if [ -n "$SUDOERS_BACKUP" ]; then
        mv -f "$SUDOERS_BACKUP" "$SUDOERS_TARGET"
    else
        rm -f "$SUDOERS_TARGET"
    fi
    exit 1
fi
if [ -n "$SUDOERS_BACKUP" ]; then
    rm -f "$SUDOERS_BACKUP"
fi
# Keep systemd unit files linked to the deployed checkout so new and changed
# application units are discovered by systemd after the daemon reload below.
SYSTEMD_UNIT_DIR=/etc/systemd/system
for unit_file in /opt/remotelabz/bin/systemd/*.service \
    /opt/remotelabz/bin/systemd/*.timer \
    /opt/remotelabz/bin/systemd/*.socket \
    /opt/remotelabz/bin/systemd/*.target \
    /opt/remotelabz/bin/systemd/*.slice; do
    [ -f "$unit_file" ] || continue
    unit_name=$(basename "$unit_file")
    if ! ln -sfn "$unit_file" "$SYSTEMD_UNIT_DIR/$unit_name"; then
        echo "ERROR: unable to link systemd unit $unit_file"
        exit 1
    fi
done
sed -i '/push "route/d' /etc/openvpn/server/server.conf
NETWORK=`awk -F "=" '/BASE_NETWORK=/{print $2}' .env.local`
NETWORK_MASK=`awk -F "=" '/BASE_NETWORK_NETMASK=/{print $2}' .env.local`
echo "push \"route $NETWORK $NETWORK_MASK\"" | tee -a /etc/openvpn/server/server.conf
systemctl daemon-reload
systemctl restart remotelabz-proxy
systemctl restart remotelabz
chown remotelabz:www-data /opt/remotelabz/var -R
chmod g+w /opt/remotelabz/var -R