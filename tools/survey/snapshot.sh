#!/usr/bin/env bash
# snapshot.sh <destination-dir> <library-commit> — freeze a finished corpus run for comparison.
#
# Copies $WS/results.json, $WS/manifest.json and each app's generated specs and run records into
# <destination-dir>, laid out like the workspace so specdiff.php can read it.
#
# It holds the workspace lock throughout, so a corpus run cannot start mid-copy, and it first
# proves the aggregate belongs to the commit under test, copying nothing otherwise.
# A corpus run that was killed leaves the previous run's results.json and manifest.json in place;
# snapshotting those as the candidate compares the baseline with itself, which reads as a clean
# pass. So this refuses while a run holds the lock, while $WS/.run-incomplete exists, and when
# manifest.json's libraryCommit is not <library-commit> (a full sha, or anything `git rev-parse`
# resolves in $LIB).
#
# Requires WS (workspace). LIB defaults to this checkout.
set -uo pipefail
HARNESS="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WS="${WS:?set WS to your external survey workspace dir}"
LIB="${LIB:-$(cd "$HARNESS/../.." && pwd)}"

if [[ $# -ne 2 ]]; then
  echo "usage: snapshot.sh <destination-dir> <library-commit>" >&2
  exit 2
fi

destination="$1"
expected="$2"

refuse() {
  echo "error: $1" >&2
  shift
  for line in "$@"; do echo "       $line" >&2; done
  echo "       nothing was copied" >&2
  exit 1
}

# Hold the workspace lock corpus.sh uses from here to the end, so a run cannot start and rewrite
# artifacts between the checks below and the copy. corpus.sh fails fast on it. A lock left by a
# dead snapshot is reclaimed; one left by a dead corpus run means that run was killed.
lockdir="$WS/.survey.lock"
staging=""
locked=false
cleanup() {
  [[ -n "$staging" ]] && rm -rf "$staging"
  $locked && rm -rf "$lockdir"
  return 0
}
trap cleanup EXIT

[[ -d "$WS" ]] || refuse "$WS does not exist"
if ! mkdir "$lockdir" 2>/dev/null; then
  holder="$(cat "$lockdir/pid" 2>/dev/null || true)"
  owner="$(cat "$lockdir/owner" 2>/dev/null || true)"
  if [[ -n "$holder" ]] && kill -0 "$holder" 2>/dev/null; then
    refuse "a ${owner:-corpus} run (pid $holder) is still in progress in $WS"
  fi
  if [[ "$owner" != "snapshot" ]]; then
    refuse "a corpus run died holding $lockdir, so the aggregate in $WS is not from a finished run"
  fi
  rm -rf "$lockdir"
  mkdir "$lockdir" 2>/dev/null || refuse "cannot acquire $lockdir"
fi
locked=true
echo "$$" > "$lockdir/pid"
echo "snapshot" > "$lockdir/owner"

marker="$WS/.run-incomplete"
if [[ -e "$marker" ]]; then
  marker_lines=()
  while IFS= read -r line; do marker_lines+=("  $line"); done < "$marker"
  refuse "$marker exists: a corpus run started and never wrote its results" \
    ${marker_lines[@]+"${marker_lines[@]}"} \
    "results.json and manifest.json in $WS are from an earlier run; re-run corpus.sh to the end"
fi

# One line: libraryCommit, scope, generatedAt, entries in results.json, apps with a dirty tree.
# shellcheck disable=SC2016
summary="$(php -r '
  $manifest = json_decode((string) @file_get_contents($argv[1] . "/manifest.json"), true);
  $results = json_decode((string) @file_get_contents($argv[1] . "/results.json"), true);
  if (!is_array($manifest) || !is_string($manifest["libraryCommit"] ?? null) || $manifest["libraryCommit"] === "") { exit(3); }
  if (!is_array($results) || $results === []) { exit(4); }
  $dirty = 0;
  foreach ((array) ($manifest["apps"] ?? []) as $app) { $dirty += (($app["sourceTree"]["dirtyFiles"] ?? 0) > 0) ? 1 : 0; }
  echo $manifest["libraryCommit"], " ", $manifest["scope"] ?? "unknown", " ", $manifest["generatedAt"] ?? "unknown", " ", count($results), " ", $dirty, "\n";
' "$WS")"
case $? in
  0) ;;
  3) refuse "$WS/manifest.json is missing, unreadable or names no libraryCommit" ;;
  4) refuse "$WS/results.json is missing, unreadable or empty" ;;
  *) refuse "could not read the aggregate in $WS" ;;
esac
read -r actual scope generated_at entries dirty_apps <<< "$summary"

# Accept a branch, tag or short sha by resolving it in the library checkout. Something that does
# not resolve there is compared literally, so a typo cannot match.
resolved="$(git -C "$LIB" rev-parse --verify --quiet "${expected}^{commit}" 2>/dev/null || true)"
if [[ "$actual" != "${resolved:-$expected}" ]]; then
  refuse "manifest.json describes library commit $actual, not ${resolved:-$expected}" \
    "the run for the commit under test did not finish, or ran against another checkout (LIB=$LIB)"
fi

if [[ -e "$destination" ]] && [[ -n "$(ls -A "$destination" 2>/dev/null)" ]]; then
  refuse "$destination already exists and is not empty"
fi

# Assemble beside the destination and rename, so an interrupted copy never looks like a snapshot.
staging="${destination%/}.partial.$$"
rm -rf "$staging"
mkdir -p "$staging/apps" || refuse "cannot create $staging"

cp "$WS/results.json" "$WS/manifest.json" "$staging/" || refuse "cannot copy the aggregate"

specs=0
for appdir in "$WS"/apps/*/; do
  [[ -d "$appdir" ]] || continue
  name="$(basename "$appdir")"
  mkdir -p "$staging/apps/$name"
  for file in generated-spec.json generated-spec.stack.json lint.json run.json classify.json boot_outcome; do
    [[ -f "$appdir$file" ]] || continue
    cp "$appdir$file" "$staging/apps/$name/" || refuse "cannot copy $appdir$file"
    [[ "$file" == generated-spec* ]] && specs=$((specs + 1))
  done
done

[[ -d "$destination" ]] && rmdir "$destination"
mv "$staging" "$destination" || refuse "cannot move the snapshot to $destination"

if [[ "$scope" != "full" ]]; then
  echo "warn: the last run was scoped to '$scope' — every other app's artifacts are from an earlier run, possibly of another commit" >&2
fi
if [[ "$dirty_apps" -gt 0 ]]; then
  echo "warn: $dirty_apps app tree(s) carried uncommitted source changes — this is not a baseline (see sourceTree in manifest.json)" >&2
fi

echo "snapshot of library $actual (generated $generated_at, $entries apps in results.json, $specs spec documents)"
echo "wrote $destination"
