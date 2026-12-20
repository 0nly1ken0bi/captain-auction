#!/usr/bin/env bash
# Refuses to let secrets reach the repository.
#   deploy/check_no_secrets.sh            scan every tracked file (CI)
#   deploy/check_no_secrets.sh --staged   scan files staged for commit (pre-commit hook)
#   deploy/check_no_secrets.sh --message F   check one commit message (commit-msg hook)
#   deploy/check_no_secrets.sh --messages    check every commit message in the history (CI)
#
# Checks:
#   1. file names: real config files, env files, keys, private folders, real-data CSVs
#   2. file contents: hardcoded passwords, private keys, hosting account ids
#   3. optional local word list in .git/info/forbidden-terms (one term per line,
#      case-insensitive). It lives inside .git, so it is never pushed itself.
set -u

if [ "${1:-}" = "--staged" ]; then
  files=$(git diff --cached --name-only --diff-filter=ACMR)
  show() { git show ":$1" 2>/dev/null; }
else
  files=$(git ls-files)
  show() { cat -- "$1" 2>/dev/null; }
fi

TEMPLATE="htdocs/app/config.example.php"
fail=0
report() { echo "BLOCKED: $1"; fail=1; }
# Line numbers only: never echo the matched text, it may be a real secret.
lines_of() { printf '%s\n' "$2" | grep -Ein -- "$1" | cut -d: -f1 | head -5 | paste -sd, -; }

name_re='(^|/)(config(\.local)?\.php|[^/]*\.config\.php|\.env(\..*)?|[^/]*\.env|[^/]*\.(pem|key|p12|pfx|secret|secrets|sql\.gz|bak)|id_rsa[^/]*|id_ed25519[^/]*|credentials[^/]*\.json|secrets[^/]*\.json|[^/]*\.real\.csv|php-errors\.log)$|(^|/)private/'

# Hardcoded credential values (an empty string is fine, e.g. the local template).
#  - password/secret/api key: any "key = value", "key => value" or "key: value" form
#  - bare "pass": only "=>" or "=" (config arrays, env style), so labels like  pass: 'Passed'  are fine
value="[[:space:]]*['\"][^'\"\$[:space:]]{4,}['\"]"
content_re="(password|passwd|pwd|secret|api_?key)['\"]?([[:space:]]*(=>|=)|:)${value}|pass['\"]?[[:space:]]*(=>|=)${value}|BEGIN [A-Z ]*PRIVATE KEY|(^|[^a-z0-9])(if0|epiz)_[0-9]{4,}|ftpupload\.net|sql[0-9]+\.(infinityfree|epizy)"

terms_file="$(git rev-parse --git-dir 2>/dev/null)/info/forbidden-terms"
terms=""
if [ -f "$terms_file" ]; then
  terms=$(sed -e 's/#.*//' -e 's/[[:space:]]*$//' "$terms_file" | awk 'length > 0' | paste -sd'|' -)
  # A broken pattern would make every match fail silently, so refuse instead of passing.
  printf 'x' | grep -Eiq -- "$terms"
  if [ $? -eq 2 ]; then
    echo "BLOCKED: $terms_file has an invalid pattern (escape characters such as ( [ + with a backslash)."; exit 1
  fi
fi

# Commit messages: no AI attribution lines, and nothing from the local forbidden list.
#   --message FILE   one message (commit-msg hook)
#   --messages       every commit message in the history (CI)
attrib_re='co-authored-by|generated with|claude|anthropic'
check_message() {  # $1 = label, stdin = message
  local msg; msg=$(cat)
  if printf '%s' "$msg" | grep -Eiq -- "$attrib_re"; then
    report "$1 (AI attribution in the commit message)"
  fi
  if [ -n "$terms" ] && printf '%s' "$msg" | grep -Eiq -- "$terms"; then
    report "$1 (term from the local forbidden list in the commit message)"
  fi
}
if [ "${1:-}" = "--message" ]; then
  check_message "commit message" < "$2"
  [ "$fail" -ne 0 ] && { echo "Commit refused: reword the message."; exit 1; }
  echo "Commit message check passed."; exit 0
fi
if [ "${1:-}" = "--messages" ]; then
  for c in $(git rev-list HEAD); do
    git log -1 --format='%an <%ae>%n%cn <%ce>%n%B' "$c" | check_message "commit ${c:0:7}"
  done
  [ "$fail" -ne 0 ] && { echo "History check failed: the commits above need rewording."; exit 1; }
  echo "Commit message check passed."; exit 0
fi

while IFS= read -r f; do
  [ -z "$f" ] && continue
  if [ "$f" != "$TEMPLATE" ] && printf '%s\n' "$f" | grep -Eiq "$name_re"; then
    report "$f (file name)"
    continue
  fi
  [ "$f" = "deploy/check_no_secrets.sh" ] && continue  # holds the patterns themselves
  body=$(show "$f") || continue
  if printf '%s' "$body" | grep -Eiq -- "$content_re"; then
    report "$f line(s) $(lines_of "$content_re" "$body") (looks like a password, key or hosting account detail)"
  fi
  if [ -n "$terms" ]; then
    if printf '%s\n' "$f" | grep -Eiq -- "$terms"; then
      report "$f (file name matches the local forbidden list)"
    elif printf '%s' "$body" | grep -Eiq -- "$terms"; then
      report "$f line(s) $(lines_of "$terms" "$body") (term from the local forbidden list)"
    fi
  fi
done <<EOF
$files
EOF

if [ "$fail" -ne 0 ]; then
  echo "Commit refused: remove the files/lines above (secrets belong in GitHub secrets or on the server only)."
  exit 1
fi
echo "Secrets check passed."
