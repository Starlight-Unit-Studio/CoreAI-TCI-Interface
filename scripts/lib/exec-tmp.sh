# CoreAI 0.8.37: a temporary folder in which a self-test may run its stand-in programs.
# A hardened host mounts /tmp with noexec; a test that wrote a stand-in docker, git or sd-cli there
# then failed with "Permission denied" although CoreAI itself works (it runs its scripts through bash
# and its jobs in containers). The first candidate where a small probe program really runs is used:
# TMPDIR, /tmp, /var/tmp, /dev/shm, then the project's own var/cache. Prints the new folder; returns 1
# when none allows running a program.
#   source scripts/lib/exec-tmp.sh; WORK="$(coreai_exec_mktemp coreai-test "$ROOT")"
coreai_exec_mktemp() {
  local prefix="$1" root="${2:-}" base dir probe
  local -a bases=("${TMPDIR:-}" /tmp /var/tmp /dev/shm)
  [[ -n "$root" ]] && bases+=("$root/var/cache")
  for base in "${bases[@]}"; do
    [[ -n "$base" && -d "$base" && -w "$base" ]] || continue
    dir="$(mktemp -d "$base/$prefix.XXXXXX" 2>/dev/null)" || continue
    probe="$dir/.exec-probe"
    if printf '#!/bin/sh\nexit 0\n' > "$probe" 2>/dev/null && chmod 0700 "$probe" && "$probe" 2>/dev/null; then
      rm -f -- "$probe"
      printf '%s\n' "$dir"
      return 0
    fi
    rm -rf -- "$dir"
  done
  return 1
}
