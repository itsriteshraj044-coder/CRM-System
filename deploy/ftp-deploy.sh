#!/usr/bin/env bash
# Incremental FTP(S) deploy of a built release folder, used by .github/workflows/deploy.yml.
#
#   ftp-deploy.sh <release-dir>
#
# Env: FTP_HOST, FTP_USER, LFTP_PASSWORD (lftp reads it via --env-password),
#      FTP_PROTO (ftps|ftp, default ftps), FTP_DIR (folder from the FTP login to public_html, '' or 'a/b/').
#
# A manifest (.deploy-manifest: sha256 + path of every deployed file) is kept on the server. Each run uploads
# only new/changed files, deletes only files that a PREVIOUS deploy uploaded and that are gone from the
# release, and never touches anything else (.env, storage/ uploads, backups, logs, public/uploads, ...).
# release.json is uploaded LAST (it marks a complete release); the workflow then calls the cron URL, and every
# cron run (cron/cron.php) applies pending database migrations.
set -euo pipefail

REL=$(cd "$1" && pwd)
: "${FTP_HOST:?FTP_HOST missing}" "${FTP_USER:?FTP_USER missing}" "${LFTP_PASSWORD:?FTP password missing}"
PROTO=${FTP_PROTO:-ftps}
DIR=${FTP_DIR:-}
MANIFEST=.deploy-manifest
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

q() { local v="${1//\\/\\\\}"; printf '"%s"' "${v//\"/\\\"}"; }   # lftp quoting

# Runs the lftp commands from stdin, connected and inside the target folder.
lftp_run() {
    {
        echo "set cmd:fail-exit yes"
        echo "set net:timeout 30; set net:max-retries 4; set net:reconnect-interval-base 5; set net:persist-retries 2"
        echo "set ftp:passive-mode true"
        # Upload to a temp name and rename: PHP / migration files are never seen half-written by visitors or cron.
        echo "set xfer:use-temp-file yes"
        if [ "$PROTO" = "ftps" ]; then
            echo "set ftp:ssl-force true; set ftp:ssl-protect-data true; set ftp:ssl-protect-list true"
            # Hostinger presents a valid Let's Encrypt certificate for *.hstgr.io, which does not match the FTP host/IP
            # we connect to: verify the certificate chain (blocks self-signed MITM certificates) but not the host name.
            # Set the repository variable FTP_TLS_VERIFY=off only as an emergency fallback.
            if [ "${FTP_TLS_VERIFY:-on}" = "off" ]; then
                echo "set ssl:verify-certificate no"
            else
                echo "set ssl:verify-certificate yes; set ssl:check-hostname no"
            fi
        else
            echo "set ftp:ssl-allow false"
        fi
        echo "open --env-password -u $(q "$FTP_USER") $(q "ftp://$FTP_HOST")"
        [ -n "$DIR" ] && echo "cd $(q "$DIR")"
        cat
    } > "$WORK/cmd.lftp"
    lftp -f "$WORK/cmd.lftp"
}

if [ "$PROTO" = "ftps" ] && command -v openssl >/dev/null; then
    # Diagnostics only: which certificate the FTP server presents (to decide on strict verification later).
    cert=$(echo | timeout 15 openssl s_client -starttls ftp -connect "$FTP_HOST:21" -servername "$FTP_HOST" 2>/dev/null | openssl x509 -noout -subject -issuer -ext subjectAltName 2>/dev/null || true)
    if [ -n "$cert" ]; then echo "== FTP TLS certificate =="; echo "$cert" | sed 's/^/  /'; fi
    if echo | timeout 15 openssl s_client -starttls ftp -connect "$FTP_HOST:21" -verify_return_error 2>/dev/null | grep -q "Verify return code: 0"; then
        echo "  certificate chain: trusted"
    else
        echo "  certificate chain: NOT trusted by the system CA store"
    fi
fi
echo "== Target folder (<FTP login>/${DIR:-.}) =="
if ! echo "cls -1a" | lftp_run > "$WORK/listing"; then
    echo "::error::FTP connection failed or the folder does not exist. Check FTP_SERVER / FTP_USERNAME / FTP_PASSWORD, FTP_SERVER_DIR (path from the FTP login to public_html, e.g. domains/<domain>/public_html/), or set FTP_PROTOCOL=ftp on a TLS error."
    exit 1
fi
sed 's#/$##' "$WORK/listing" | grep -v '^\.\{1,2\}$' | sort | head -50 || true
if sed 's#/$##' "$WORK/listing" | grep -qx 'domains\|public_html'; then
    echo "::error::This folder is the hosting account home (it contains domains/ or public_html/), not the site's public_html. Set FTP_SERVER_DIR to domains/<domain>/public_html/"
    exit 1
fi

# Previous manifest (missing on the first deploy).
if echo "get $MANIFEST -o $(q "$WORK/old")" | lftp_run > /dev/null 2>&1; then
    echo "Previous deploy manifest found: $(wc -l < "$WORK/old") files"
else
    : > "$WORK/old"
    echo "No previous manifest - first deploy, uploading everything"
fi

(cd "$REL" && find . -type f ! -path ./release.json -printf '%P\0' | sort -z | xargs -0 sha256sum) > "$WORK/new"

sort "$WORK/old" > "$WORK/old.s"; sort "$WORK/new" > "$WORK/new.s"
comm -13 "$WORK/old.s" "$WORK/new.s" | cut -c67- > "$WORK/changed"
comm -23 <(cut -c67- "$WORK/old.s" | sort) <(cut -c67- "$WORK/new.s" | sort) > "$WORK/removed"
echo "Changed/new files: $(wc -l < "$WORK/changed") - removed files: $(wc -l < "$WORK/removed")"

if [ -s "$WORK/changed" ]; then
    mkdir "$WORK/stage"
    (cd "$REL" && tr '\n' '\0' < "$WORK/changed" | xargs -0 cp --parents -t "$WORK/stage")
    echo "mirror -R --parallel=8 --no-perms --no-symlinks --verbose=1 $(q "$WORK/stage") ." | lftp_run
fi

if [ -s "$WORK/removed" ]; then
    while IFS= read -r f; do echo "rm -f $(q "$f")"; done < "$WORK/removed" | { echo "set cmd:fail-exit no"; cat; } | lftp_run || true
fi

printf 'put %s -o %s\nput %s -o release.json\n' "$(q "$WORK/new")" "$MANIFEST" "$(q "$REL/release.json")" | lftp_run
echo "Deployed. release.json uploaded - pending database migrations run on the next cron run."
