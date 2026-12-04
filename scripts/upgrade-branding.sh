#!/usr/bin/env bash
# Install a reviewed branding release over a supported existing installation.
set -Eeuo pipefail
umask 077
target=${1:?Pass the full release commit}
mode=${2:---check}
[[ $mode = --check || $mode = --apply ]] || { echo 'Use --check or --apply.' >&2; exit 2; }
src=${SRC:-/source}
app=${APP:-/var/lib/rebecca/external-apps/apps/dcf6a4bf6086}
app_user=${APP_USER:-rbphp_dcf6a4bf6086}
php=${PHP_BIN:-/usr/bin/php8.3}
service=${FPM_SERVICE:-php8.3-fpm}
oldest=ce8f7737b01357bd3c67efffeb9170a16c83aeea
bases=(
    b2d9ba4982a2c03db80003cf941a995c1f52fdfc
    4b3bcf14dc012466471cb58baa680a792c0cc8da
    6a6cb77ef6383525945341577dbd0caec71ea8f9
    ce4b548675fe19026c509f0b0e2ee9f032d82206
    f02f13aebed326c2a05f73beada9b740b1d1bc44
    7ce8018d173f6b30853463efdadf2da01589c3e8
    380ddb6561f3cd106e3d3de255cfb027cf6d96d0
    1638dc011b0bb8f27a8a699945fa51c4bdb16ce7
    8cf3c20909fbc903797f295af858206e3775a9a3
    927d0df73c7479b82934e597ba55275cd2c87a77
    f7b7303553ae3ed04cdd5dc14ac85d5b951c0618
    331fedc46246b4088be47482967a9aa66e639ecd
    a0bc635796e802e61e2c5bad9e61adf5f26cb8c1
    de4a10f2320c61dabbb13184890f4d0d446cf25a
    ac049aa6a5bccab6e6bbe199ec8da8cf62922859
    11a9b6bfae91832656d1fa3704d132b52655b47d
    "$oldest"
)
[[ $target =~ ^[0-9a-f]{40}$ ]]
git -C "$src" merge-base --is-ancestor "${bases[0]}" "$target"
test -f "$app/index.php"
test -f "$app/config.php"
test -x "$php"
id "$app_user" >/dev/null
[[ $(id -u) = 0 ]] || { echo "Run as root." >&2; exit 1; }
exec 9>"${LOCK_DIR:-/run/lock}/faoxima-$(basename "$app")-upgrade.lock"
flock -n 9 || { echo 'Another upgrade holds the application lock.' >&2; exit 1; }
as_app() (umask 022; runuser -u "$app_user" -- "$@")
systemctl is-active --quiet "$service"
backup=$(mktemp -d "${BACKUP_PARENT:-/root}/salesbot-branding.XXXXXX")
patch=$backup/update.patch
: > "$patch"
cd "$app"
# Existing installations can have a local table.php. Apply schema changes below.
# Include all supported historical states, including files deleted by this release.
# Never touch live config.php, table.php, database files, secrets or uploads.
{
    for base in "${bases[@]}"; do
        git -C "$src" merge-base --is-ancestor "$base" "$target" || continue
        git -C "$src" diff --name-only -z --no-renames "$base" "$target" -- panel src app installer README.md install.sh images.jpeg logogit.png docs/custom-fork.md
    done
} | sort -zu > "$backup/paths"
test -s "$backup/paths"
: > "$backup/originals"
: > "$backup/added"
: > "$backup/expected"

while IFS= read -r -d '' path; do
    # Optional distribution-only files need not be introduced on a stripped deployment.
    case "$path" in
        installer/*) [[ -d installer ]] || continue ;;
        README.md|install.sh|docs/*) [[ -e "$path" || -L "$path" ]] || continue ;;
    esac
    dest=$(git -C "$src" rev-parse --verify "$target:$path" 2>/dev/null) || dest=missing
    parent=$(realpath -m -- "$(dirname "$path")")
    [[ "$parent" = "$PWD" || "$parent" = "$PWD/"* ]] && [[ ! -L "$path" ]] || { echo "Unsafe path: $path" >&2; exit 1; }
    current=missing
    if [[ -e "$path" ]]; then
        [[ -f "$path" ]]
        current=$(git hash-object --no-filters "$path")
    fi
    printf '%s\t%s\n' "$dest" "$path" >> "$backup/expected"
    [[ $current != "$dest" ]] || continue
    matched=''
    for base in "${bases[@]}"; do
        original=$(git -C "$src" rev-parse --verify "$base:$path" 2>/dev/null) || original=missing
        if [[ $current = "$original" ]]; then matched=$base; break; fi
    done
    [[ -n $matched ]] || { echo "Local file needs review: $path" >&2; exit 1; }
    git -C "$src" diff --binary --full-index --no-ext-diff --no-renames "$matched" "$target" -- "$path" >> "$patch"
    if [[ $current = missing ]]; then
        printf '%s\0' "$path" >> "$backup/added"
    else
        printf '%s\0' "$path" >> "$backup/originals"
    fi
    if [[ $dest != missing ]]; then
        case "$path" in
            *.php) git -C "$src" show "$target:$path" | as_app "$php" -l >/dev/null ;;
            *.sh) git -C "$src" show "$target:$path" | bash -n ;;
            *.js) if command -v node >/dev/null; then git -C "$src" show "$target:$path" | node --input-type=module --check; fi ;;
        esac
    fi
done < "$backup/paths"

# Fail before modifying files if a deleted image is still directly referenced.
if git -C "$src" grep -n -I -E '(logo/faoxima[.]jpg|assets/img/faoxima[.]jpg|images[.]jpeg|logogit[.]png)' "$target" -- app panel src installer '*.php' ':!vendor/**'; then
    echo 'Deleted legacy image is still referenced; review before deploying.' >&2
    exit 1
fi
if [[ -s $patch ]]; then
    as_app git apply --check < "$patch"
fi
printf 'CHECK OK %s\nPlan: %s\n' "$target" "$backup"
if [[ $mode = --check ]]; then exit 0; fi

if [[ -s $patch ]]; then
    tar --acls --xattrs -cpf "$backup/originals.tar" --null -T "$backup/originals"
    tar -tf "$backup/originals.tar" >/dev/null
    printf 'Backup: %s\n' "$backup"
    rollback() {
        local rc=$?
        trap - EXIT INT TERM
        if ((rc != 0)); then
            xargs -0r rm -f -- < "$backup/added"
            tar --acls --xattrs -xpf "$backup/originals.tar"
            systemctl reload "$service"
            printf 'Restored application files from %s\n' "$backup" >&2
        fi
        exit "$rc"
    }
    trap rollback EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    as_app git apply < "$patch"
fi

while IFS=$'\t' read -r expected path; do
    if [[ $expected = missing ]]; then
        [[ ! -e "$path" && ! -L "$path" ]] || { echo "Removal verification failed: $path" >&2; exit 1; }
    else
        [[ $(git hash-object --no-filters "$path") = "$expected" ]] || { echo "Verification failed: $path" >&2; exit 1; }
    fi
done < "$backup/expected"
as_app "$php" -d display_errors=0 > "$backup/schema.log" <<'PHP'
<?php
define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require 'src/bootstrap.php';
require 'config.php';
if (!$pdo instanceof PDO) throw new RuntimeException('Database unavailable');
Faoxima\Admin\Agents\AgentRequests::ensureSchema($pdo);
Faoxima\Services\Fulfillment\SubscriptionRefunds::ensureSchema($pdo);
echo "\nADMIN_SCHEMA_READY\n";
PHP
grep -qx ADMIN_SCHEMA_READY "$backup/schema.log"
systemctl reload "$service"
systemctl is-active --quiet "$service"
trap - EXIT INT TERM
printf 'UPDATE OK %s\n' "$target"
