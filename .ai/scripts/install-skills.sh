#!/bin/sh
set -eu

# Tiered, per-skill installer for Claude Code and Codex.
#
# Reads .ai/skills/tiers.json and creates one relative symlink per selected
# skill under .claude/skills/ and .codex/skills/. Source of truth: .ai/skills/.

usage() {
  cat <<'EOF'
Usage: sh .ai/scripts/install-skills.sh [options]

Options:
  (no options)        Install the default tier set from .ai/skills/tiers.json.
  --with <csv>        Install default tiers plus the given tiers (additive).
  --tiers <csv>       Install exactly the given tiers (replaces default).
  --all               Install every tier.
  --list              Print tiers and what is currently installed, then exit.
  --validate          Check tiers.json against skill folders on disk, then exit.
  --clean             Remove all skill symlinks, then exit.
  --help, -h          Show this message.

--with, --tiers, and --all are mutually exclusive.
EOF
}

die() {
  echo "install-skills: $*" >&2
  exit 1
}

command -v jq >/dev/null 2>&1 || die "jq is required (brew install jq / apt-get install jq)."

script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
repo_root=$(CDPATH= cd -- "${script_dir}/../.." && pwd)
skills_dir="${repo_root}/.ai/skills"
manifest="${skills_dir}/tiers.json"
link_prefix="../../.ai/skills/"
harness_dirs="${repo_root}/.claude/skills ${repo_root}/.codex/skills"

[ -f "${manifest}" ] || die "missing manifest ${manifest}"
jq -e . "${manifest}" >/dev/null 2>&1 || die "${manifest} is not valid JSON."

# --- helpers -----------------------------------------------------------------

in_list() {
  needle="$1"
  shift
  for item in "$@"; do
    [ "${item}" = "${needle}" ] && return 0
  done
  return 1
}

split_csv() {
  printf '%s' "$1" | tr ',' '\n' | sed 's/^ *//; s/ *$//' | grep -v '^$' || true
}

tier_skills() {
  jq -r --arg t "$1" '.tiers[$t].skills[]' "${manifest}"
}

skills_on_disk() {
  for file in "${skills_dir}"/*/SKILL.md; do
    [ -f "${file}" ] || continue
    basename "$(dirname "${file}")"
  done
}

# True when the entry is a symlink created by this script.
is_managed_link() {
  [ -L "$1" ] || return 1
  case "$(readlink "$1")" in
    "${link_prefix}"*) return 0 ;;
  esac
  return 1
}

all_tiers=$(jq -r '.tiers | keys[]' "${manifest}")
default_tiers=$(jq -r '.default[]?' "${manifest}")

# --- validate ----------------------------------------------------------------

validate() {
  problems=0
  [ -n "${default_tiers}" ] || { echo "validate: 'default' must list at least one tier." >&2; problems=1; }

  for tier in ${default_tiers}; do
    # shellcheck disable=SC2086
    in_list "${tier}" ${all_tiers} || { echo "validate: 'default' references undefined tier '${tier}'." >&2; problems=1; }
  done

  assigned=$(jq -r '.tiers[].skills[]' "${manifest}" | sort)
  duplicated=$(printf '%s\n' "${assigned}" | uniq -d)
  on_disk=$(skills_on_disk | sort)

  for skill in ${duplicated}; do
    echo "validate: skill '${skill}' is assigned to more than one tier." >&2
    problems=1
  done
  for skill in ${on_disk}; do
    # shellcheck disable=SC2086
    in_list "${skill}" ${assigned} || { echo "validate: skill folder '${skill}' is not assigned to any tier." >&2; problems=1; }
  done
  for skill in ${assigned}; do
    # shellcheck disable=SC2086
    in_list "${skill}" ${on_disk} || { echo "validate: tiers.json lists '${skill}' but .ai/skills/${skill}/SKILL.md does not exist." >&2; problems=1; }
  done
  for skill in ${on_disk}; do
    declared=$(sed -n 's/^name:[[:space:]]*//p' "${skills_dir}/${skill}/SKILL.md" | head -n 1)
    [ "${declared}" = "${skill}" ] || { echo "validate: ${skill}/SKILL.md frontmatter name is '${declared}', expected '${skill}'." >&2; problems=1; }
  done

  return "${problems}"
}

# --- list / clean ------------------------------------------------------------

print_list() {
  for tier in ${all_tiers}; do
    # shellcheck disable=SC2086
    if in_list "${tier}" ${default_tiers}; then label="default"; else label="opt-in"; fi
    count=$(jq -r --arg t "${tier}" '.tiers[$t].skills | length' "${manifest}")
    printf '%s (%s skills, %s) — %s\n' "${tier}" "${count}" "${label}" \
      "$(jq -r --arg t "${tier}" '.tiers[$t].description' "${manifest}")"
    printf '  %s\n' "$(tier_skills "${tier}" | tr '\n' ' ')"
  done
  printf '\nInstalled in .claude/skills:'
  found=0
  for entry in "${repo_root}/.claude/skills"/*; do
    is_managed_link "${entry}" || continue
    printf ' %s' "$(basename "${entry}")"
    found=1
  done
  [ "${found}" -eq 1 ] || printf ' none'
  printf '\n'
}

clean_harness() {
  dir="$1"
  [ -d "${dir}" ] || return 0
  for entry in "${dir}"/*; do
    if is_managed_link "${entry}"; then rm -f "${entry}"; fi
  done
  rmdir "${dir}" 2>/dev/null || true
}

# --- argument parsing --------------------------------------------------------

mode=""
csv=""
action="install"

set_mode() {
  if [ -n "${mode}" ] && [ "${mode}" != "$1" ]; then
    usage >&2
    die "--with, --tiers, and --all are mutually exclusive."
  fi
  mode="$1"
}

while [ $# -gt 0 ]; do
  case "$1" in
    --help|-h) usage; exit 0 ;;
    --list) action="list"; shift ;;
    --validate) action="validate"; shift ;;
    --clean) action="clean"; shift ;;
    --all) set_mode all; shift ;;
    --with|--tiers)
      set_mode "${1#--}"
      [ $# -ge 2 ] || die "$1 requires a comma-separated list of tier names."
      csv="$2"
      shift 2
      ;;
    --with=*) set_mode with; csv="${1#--with=}"; shift ;;
    --tiers=*) set_mode tiers; csv="${1#--tiers=}"; shift ;;
    *) usage >&2; die "unknown option '$1'" ;;
  esac
done

case "${action}" in
  list)
    print_list
    exit 0
    ;;
  clean)
    for dir in ${harness_dirs}; do clean_harness "${dir}"; done
    echo "Removed all skill symlinks under .claude/skills/ and .codex/skills/."
    exit 0
    ;;
esac

validate || die "tier manifest validation failed."

if [ "${action}" = "validate" ]; then
  echo "tiers.json is valid."
  exit 0
fi

# --- resolve selection -------------------------------------------------------

case "${mode}" in
  "") selected_tiers="${default_tiers}" ;;
  all) selected_tiers="${all_tiers}" ;;
  with|tiers)
    requested=$(split_csv "${csv}")
    [ -n "${requested}" ] || die "--${mode} requires at least one tier name."
    for tier in ${requested}; do
      # shellcheck disable=SC2086
      in_list "${tier}" ${all_tiers} || die "unknown tier '${tier}'. Valid tiers: $(echo ${all_tiers})"
    done
    if [ "${mode}" = "with" ]; then
      selected_tiers="${default_tiers}
${requested}"
    else
      selected_tiers="${requested}"
    fi
    ;;
esac

selected_tiers=$(printf '%s\n' "${selected_tiers}" | awk 'NF && !seen[$0]++')
selected_skills=$(for tier in ${selected_tiers}; do tier_skills "${tier}"; done | awk 'NF && !seen[$0]++')
[ -n "${selected_skills}" ] || die "no skills selected."

# --- install -----------------------------------------------------------------

for dir in ${harness_dirs}; do
  # Replace a legacy directory-level symlink with a real directory.
  if [ -L "${dir}" ]; then rm -f "${dir}"; fi
  mkdir -p "${dir}"

  for skill in ${selected_skills}; do
    target="${dir}/${skill}"
    if [ -e "${target}" ] && ! is_managed_link "${target}"; then
      die "${target} exists and is not managed by this script; move it into .ai/skills/ first."
    fi
    ln -sfn "${link_prefix}${skill}" "${target}"
  done

  # Sweep links for skills that are no longer selected.
  for entry in "${dir}"/*; do
    is_managed_link "${entry}" || continue
    # shellcheck disable=SC2086
    in_list "$(basename "${entry}")" ${selected_skills} || rm -f "${entry}"
  done
done

printf 'Installed %s skills (tiers: %s) into .claude/skills/ and .codex/skills/.\n' \
  "$(printf '%s\n' "${selected_skills}" | grep -c .)" \
  "$(printf '%s\n' "${selected_tiers}" | tr '\n' ' ' | sed 's/ $//')"
