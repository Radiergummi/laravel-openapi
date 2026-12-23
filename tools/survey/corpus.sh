#!/usr/bin/env bash
# corpus.sh [--only <name>] — run the pinned corpus and aggregate metrics.
#
# For each app in corpus.json: clone (setup.sh) -> reset stale composer state -> bootstrap
# -> run.sh -> metrics.php. Merges per-app metrics into $WS/results.json (by app name, so
# --only backfills a single app without clobbering the rest) and emits $WS/manifest.json.
#
# Refuses app trees with uncommitted source changes unless SURVEY_ALLOW_DIRTY=1, and keeps
# $WS/.run-incomplete in place until both files are written. Freeze a finished run with
# snapshot.sh and compare two of them with specdiff.php.
#
# Holds an exclusive lock on $WS for the duration: a second run against the same workspace
# fails fast rather than corrupting the shared aggregate.
#
# Requires WS (workspace) and LIB (library checkout). Use a PHP 8.4 binary.
set -uo pipefail
HARNESS="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WS="${WS:?set WS to your external survey workspace dir}"
LIB="${LIB:-$(cd "$HARNESS/../.." && pwd)}"
export WS LIB

only=""
[[ "${1:-}" == "--only" ]] && only="${2:-}"

corpus="$HARNESS/corpus.json"

# --- Run lock (#231) ---------------------------------------------------------------------
# Two corpus runs sharing one $WS race on results.json/manifest.json and flip each app's
# vendor link mid-generation. mkdir is atomic, so it doubles as the lock; a stale lock whose
# owner has died is reclaimed, a live one aborts the run.
mkdir -p "$WS"
lockdir="$WS/.survey.lock"
if ! mkdir "$lockdir" 2>/dev/null; then
  holder="$(cat "$lockdir/pid" 2>/dev/null || true)"
  if [[ -n "$holder" ]] && kill -0 "$holder" 2>/dev/null; then
    echo "error: another corpus run or snapshot (pid $holder) holds $lockdir — aborting to avoid corrupting \$WS" >&2
    exit 1
  fi
  echo "warn: reclaiming stale lock (owner pid ${holder:-unknown} is gone)" >&2
  rm -rf "$lockdir"
  mkdir "$lockdir" || { echo "error: cannot acquire $lockdir" >&2; exit 1; }
fi
echo "$$" > "$lockdir/pid"
echo "corpus" > "$lockdir/owner"
fresh_entries="$WS/.run-entries.json"
trap 'rm -rf "$lockdir"; rm -f "$fresh_entries" "$WS/results.json.tmp" "$WS/manifest.json.tmp" "$WS/.run-incomplete.tmp"' EXIT
# -----------------------------------------------------------------------------------------

# --- Source-tree guard (#641) ------------------------------------------------------------
# Layer A measures unmodified source, but annotation scratch from a lift stays in an app tree
# until someone resets it, and nothing in the results would show it. Refuse rather than reset:
# the scratch is hours of unreproducible work, so discarding it is the operator's call
# (`survey-reset <app>`), as is measuring the annotated tree on purpose (SURVEY_ALLOW_DIRTY=1).
# Either way manifest.json records each app's tree state.
allow_dirty=false
[[ "${SURVEY_ALLOW_DIRTY:-}" == "1" ]] && allow_dirty=true
php "$HARNESS/tree-state.php" "$corpus" "$WS" "$only"
tree_exit=$?
if [[ "$tree_exit" -eq 3 ]]; then
  if $allow_dirty; then
    echo "warn: SURVEY_ALLOW_DIRTY=1 — measuring the modified app trees listed above; these are NOT baseline numbers" >&2
  else
    echo "error: the app trees listed above carry uncommitted source changes (annotation scratch?) — aborting, nothing was measured" >&2
    echo "       discard them with \`survey-reset <app>\` (tracked files; delete untracked ones by hand)," >&2
    echo "       or set SURVEY_ALLOW_DIRTY=1 to measure the modified trees deliberately" >&2
    exit 1
  fi
elif [[ "$tree_exit" -ne 0 ]]; then
  echo "error: could not inspect the app source trees (tree-state.php exit $tree_exit) — aborting" >&2
  exit 1
fi
# -----------------------------------------------------------------------------------------

# --- Run-in-progress marker (#639) -------------------------------------------------------
# results.json and manifest.json are only written after the app loop, so a run killed
# mid-flight leaves the PREVIOUS run's aggregate in place, looking current. The marker holds
# one line per scope that started and has not finished (`full`, or an `--only` app), each
# naming the commit that run intended to measure. While it exists, the aggregate does not
# describe a finished run. snapshot.sh refuses on it.
#
# A run adds its own scope on start and removes only that scope on success, so an unfinished
# `--only A` survives a successful `--only B`. `full` covers everything: a whole-corpus run
# replaces every line, and an `--only` run cannot clear an unfinished whole-corpus run.
marker="$WS/.run-incomplete"
scope="${only:-full}"
library_commit="$(git -C "$LIB" rev-parse HEAD 2>/dev/null || true)"

# The marker's lines for every scope except the given one. (A line is `scope=<name> …`; the
# first version wrote `scope=<name>` on a line of its own, which reads the same way.)
marker_without() {
  [[ -f "$marker" ]] || return 0
  grep '^scope=' "$marker" | grep -v -e "^scope=$1 " -e "^scope=$1\$" || true
}

if [[ -f "$marker" ]]; then
  echo "warn: an earlier corpus run never finished; results.json and manifest.json predate it:" >&2
  grep '^scope=' "$marker" | sed 's/^/        /' >&2
fi
if [[ "$scope" != "full" ]] && grep -q -e '^scope=full ' -e '^scope=full$' "$marker" 2>/dev/null; then
  echo "warn: an unfinished whole-corpus run is outstanding; this --only run cannot clear it" >&2
else
  {
    [[ "$scope" == "full" ]] || marker_without "$scope"
    printf 'scope=%s libraryCommit=%s startedAt=%s pid=%s\n' \
      "$scope" "$library_commit" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$$"
  } > "$marker.tmp"
  if ! mv "$marker.tmp" "$marker"; then
    echo "error: cannot write $marker" >&2
    exit 1
  fi
fi
# -----------------------------------------------------------------------------------------

# Read names into an array and iterate with `for`: a `while … <<< "$names"` loop leaks the
# corpus list onto the loop body's stdin, where a bootstrap subprocess (artisan upgrades,
# etc.) can drain it and silently end the loop early (#221). The array is immune. (Filled with
# a `while read` rather than `mapfile`, which the macOS system bash 3.2 lacks.)
names=()
while IFS= read -r line; do
  names+=("$line")
done < <(php -r '$c=json_decode(file_get_contents($argv[1]),true); foreach($c["apps"] as $a){echo $a["name"],"\n";}' "$corpus")

run_entries="["
first=true
ran=0

for name in ${names[@]+"${names[@]}"}; do
  [[ -z "$name" ]] && continue
  [[ -n "$only" && "$name" != "$only" ]] && continue

  # Read this app's pin + bootstrap from the corpus.
  # php field is for manifest/provenance; the runner uses the PATH php (caller puts php@8.4 on PATH).
  # shellcheck disable=SC2034
  read -r repo ref sha prefix php boot published < <(php -r '
    $c=json_decode(file_get_contents($argv[1]),true);
    foreach($c["apps"] as $a){ if($a["name"]===$argv[2]){
      echo $a["repo"]," ",$a["ref"]," ",$a["sha"]," ",$a["apiPrefix"]," ",$a["php"]," ",$a["bootstrap"]," ",($a["publishedSpec"]??"-"),"\n"; }}
  ' "$corpus" "$name")

  appdir="$WS/apps/$name"
  repodir="$appdir/repo"

  echo "=== $name @ $ref ($sha) ==="

  if [[ ! -d "$repodir/.git" ]]; then
    WS="$WS" "$HARNESS/setup.sh" "$name" "$repo" "$ref"
  fi
  # Pin exactly (setup.sh shallow-clones a branch; enforce the SHA when present).
  git -C "$repodir" rev-parse HEAD | grep -q "^$sha" || echo "  warn: HEAD != pinned SHA ($sha)"

  # Reset composer state a previous run may have left dirty (#233): a lock still pinning an
  # old library sha (which makes the relink a silent no-op), a corrupted composer.json, or
  # stale compiled caches referencing the package. This runs BEFORE the bootstrap makes its
  # own per-app composer.json edits (platform.php, constraint bumps), so those are preserved.
  # (Every command here is no-op-safe if the clone above failed, so no .git guard is needed.)
  git -C "$repodir" checkout -- composer.json composer.lock 2>/dev/null || true
  rm -rf "$repodir/vendor/radiergummi" \
         "$repodir/bootstrap/cache/packages.php" \
         "$repodir/bootstrap/cache/services.php"

  echo "booted" > "$appdir/boot_outcome"
  # A non-zero bootstrap exit that never reached survey_blocked still means the app
  # didn't come up — record it as blocked-compat so the outcome isn't left "booted".
  # stdin is fed from /dev/null so a bootstrap subprocess can't consume the caller's stdin.
  ( cd "$repodir" && WS="$WS" LIB="$LIB" BOOT_OUTCOME_FILE="$appdir/boot_outcome" bash "$HARNESS/$boot" ) < /dev/null \
    || { echo "  bootstrap exited non-zero — recording blocked-compat"; echo "blocked-compat" > "$appdir/boot_outcome"; }

  WS="$WS" "$HARNESS/run.sh" "$name" < /dev/null || true

  # Action source-shape classification (#413): enables the three-way responseCoverage metric. Best-effort
  # — on failure no classify.json is written and metrics.php omits the three-way block.
  ( cd "$repodir" && php "$HARNESS/classify.php" "$repodir" --prefix="$prefix" > "$appdir/classify.json" 2> "$appdir/classify.log" ) < /dev/null || true

  # Stack-enabled spec (#443): regenerate with the app's stack-implied plugins (e.g. Fractal when
  # league/fractal is installed) additionally enabled, so metrics.php can report achievable coverage
  # next to the out-of-the-box number. Best-effort — on failure no stack spec is written and the
  # stack-enabled coverage is simply omitted.
  ( cd "$repodir" && php "$HARNESS/generate-stack.php" "$repodir" > "$appdir/generated-spec.stack.json" 2> "$appdir/generate-stack.log" ) < /dev/null || true

  pubArgs=()
  [[ "$published" != "-" ]] && pubArgs=("--published=$repodir/$published")
  metrics=$(php "$HARNESS/metrics.php" "$appdir" --prefix="$prefix" ${pubArgs[@]+"${pubArgs[@]}"})

  entry=$(php -r '
    $m=json_decode((string)$argv[2],true);
    echo json_encode(["name"=>$argv[1],"metrics"=>$m]);
  ' "$name" "$metrics")

  if [[ -n "$entry" ]]; then
    $first || run_entries+=","
    run_entries+="$entry"
    first=false
    ran=$((ran + 1))
  fi
done
run_entries+="]"

# Merge this run's entries into the existing aggregate by app name (#229) and validate the
# result parses before it replaces the live file (#231). aggregate.php always emits valid
# JSON; the read-back guards against a truncated write (disk full, killed mid-write).
printf '%s' "$run_entries" > "$fresh_entries"
php "$HARNESS/aggregate.php" "$corpus" "$WS/results.json" "$fresh_entries" > "$WS/results.json.tmp"
if ! php -r 'exit(is_array(json_decode((string)file_get_contents($argv[1]),true)) ? 0 : 1);' "$WS/results.json.tmp" 2>/dev/null; then
  echo "error: merged results.json failed to parse — leaving the previous results.json intact" >&2
  exit 1
fi
mv "$WS/results.json.tmp" "$WS/results.json"

# Coverage guard (#221): on a full run, warn loudly if fewer apps were measured than the
# corpus pins — the symptom of a silently dropped app. The names array (one entry per pinned
# app) is the corpus count, so no extra corpus read is needed.
if [[ -z "$only" && "$ran" -ne "${#names[@]}" ]]; then
  echo "warn: measured $ran of ${#names[@]} corpus apps this run — some were skipped or dropped" >&2
fi

# Manifest covers the FULL corpus pin registry (not just --only): records each app's pinned
# SHA, its actual on-disk SHA (null if not cloned), and the library commit actually installed
# into each app's vendor (read from the symlink target's git HEAD), so every results file is
# self-verifying against the intended libraryCommit (#233). `sourceTree` is each app's
# generation-relevant dirty-file count and content fingerprint as of this write (null if not
# cloned), so an annotated run is recognisable even when it was allowed on purpose (#641).
# `scope` is `full` or the `--only` app: after an `--only` run every other app's artifacts are
# older than libraryCommit says.
php -r '
  require $argv[4];
  $c=json_decode(file_get_contents($argv[1]),true);
  $ws=$argv[2]; $lib=$argv[3];
  $libCommit=trim(shell_exec("git -C ".escapeshellarg($lib)." rev-parse HEAD")?:"");
  $apps=[];
  foreach($c["apps"] as $a){
    $repo=$ws."/apps/".$a["name"]."/repo";
    $head=@trim(shell_exec("git -C ".escapeshellarg($repo)." rev-parse HEAD 2>/dev/null")?:"");
    $vendorLib=$repo."/vendor/radiergummi/laravel-openapi";
    $installed=@trim(shell_exec("git -C ".escapeshellarg($vendorLib)." rev-parse HEAD 2>/dev/null")?:"") ?: null;
    if($installed!==null && $installed!==$libCommit){
      fwrite(STDERR, "warn: ".$a["name"]." has library ".$installed." installed, expected ".$libCommit." (stale link?)\n");
    }
    $policy=surveyTreePolicy($a);
    $tree=surveyTreeState($repo,$policy["sourcePaths"],$policy["harnessWrites"]);
    if($tree!==null){ unset($tree["paths"]); }
    $apps[]=["name"=>$a["name"],"pinnedSha"=>$a["sha"],"actualSha"=>$head?:null,"installedLibrarySha"=>$installed,"php"=>$a["php"],"sourceTree"=>$tree];
  }
  echo json_encode(["generatedAt"=>date("c"),"libraryCommit"=>$libCommit,"scope"=>$argv[6],"allowDirty"=>$argv[5]==="true","apps"=>$apps], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
' "$corpus" "$WS" "$LIB" "$HARNESS/tree-state.php" "$allow_dirty" "$scope" > "$WS/manifest.json.tmp" \
  || { echo "error: could not write manifest.json — the run stays marked incomplete" >&2; exit 1; }
mv "$WS/manifest.json.tmp" "$WS/manifest.json"

# This run's scope is finished. Whatever else is still outstanding keeps the marker in place.
outstanding=""
[[ "$scope" == "full" ]] || outstanding="$(marker_without "$scope")"
if [[ -z "$outstanding" ]]; then
  rm -f "$marker"
else
  printf '%s\n' "$outstanding" > "$marker.tmp"
  if ! mv "$marker.tmp" "$marker"; then
    echo "error: cannot update $marker" >&2
    exit 1
  fi
  echo "warn: $marker stays — these runs never finished, so their artifacts are not from a finished run:" >&2
  printf '%s\n' "$outstanding" | sed 's/^/        /' >&2
  echo "      re-run each of them (or the whole corpus) to the end to clear it" >&2
fi

# The terminal line: a run that did not print it did not finish, whatever its exit looked like.
echo "wrote $WS/results.json and $WS/manifest.json"
