#!/usr/bin/env bash
# After a deploy, download every changed file back from the server, compare it
# byte for byte with the copy that was uploaded (scripts already compacted), and upload again anything that differs.
# Usage: deploy/check_upload.sh <commit before this push>
# Env:   FTP_HOST FTP_USER FTP_PASS REMOTE_DIR
set -euo pipefail

before="${1:-}"
: "${FTP_HOST:?}" "${FTP_USER:?}" "${FTP_PASS:?}" "${REMOTE_DIR:?}"

if [ -z "$before" ] || ! git cat-file -e "$before^{commit}" 2>/dev/null; then
  changed=$(git ls-files htdocs)
else
  changed=$(git diff --name-only --diff-filter=ACMR "$before" HEAD -- htdocs)
fi
[ -z "$changed" ] && { echo "No changed site files to verify."; exit 0; }

# Encrypted FTP (explicit TLS) for the login and every transfer, like the deploy step.
ftp() { lftp -u "$FTP_USER,$FTP_PASS" -e "set ftp:ssl-force yes; set ftp:ssl-protect-data yes; set ftp:ssl-protect-list yes; set net:max-retries 3; $1 bye" "$FTP_HOST"; }

check() {
  rm -rf /tmp/live && mkdir -p /tmp/live
  local cmds="" rel
  while IFS= read -r f; do
    rel="${f#htdocs/}"
    mkdir -p "/tmp/live/$(dirname "$rel")"
    cmds="$cmds get \"$REMOTE_DIR/$rel\" -o \"/tmp/live/$rel\";"
  done <<< "$changed"
  ftp "set cmd:fail-exit no; $cmds" > /dev/null 2>&1 || true
  bad=""
  while IFS= read -r f; do
    rel="${f#htdocs/}"
    cmp -s "$f" "/tmp/live/$rel" || bad="$bad$f"$'\n'
  done <<< "$changed"
  bad="${bad%$'\n'}"
}

check
if [ -z "$bad" ]; then echo "All changed files verified on the server."; exit 0; fi

echo "Re-uploading files that did not match:"; echo "$bad"
cmds=""
while IFS= read -r f; do
  cmds="$cmds put \"$f\" -o \"$REMOTE_DIR/${f#htdocs/}\";"
done <<< "$bad"
ftp "set xfer:use-temp-file yes; $cmds"

changed="$bad"
check
if [ -n "$bad" ]; then echo "Still different after retry:"; echo "$bad"; exit 1; fi
echo "Fixed and verified."
