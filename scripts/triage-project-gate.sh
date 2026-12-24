#!/usr/bin/env bash
set -euo pipefail

# Usage:
#
#   GH_TOKEN=<repository token> GITHUB_REPOSITORY=<owner/name> \
#     bash scripts/triage-project-gate.sh <issue number>
#
# Says whether the triage may run again on an issue (issue #2045, finding
# L30 of the audit of 23 December 2026). Prints `run` when it may, `skip`
# when it must not, and exits 1 without printing either when the issue's
# timeline cannot be read whole — a gate that cannot see is not an open one.
#
# WHY. The maintainer reads an issue in GitHub's rendered view, verdict
# included, then moves it on Project #1 (to Ready, for « fixe le backlog »,
# which prints in full what github-actions[bot] wrote: scripts/read-issue-
# thread.sh). A triage that ran again after that — the reporter comments,
# closes and reopens — would post a new verdict in the bot's words,
# rephrasing a comment the maintainer never accepted, and the agent writing
# the code would read it as trusted. So once the maintainer has moved the
# ticket, nothing re-triages it: what is added afterwards is theirs to read.
#
# HOW IT KNOWS, with the repository token alone. The Project is a user's,
# outside every repository permission, and the one workflow step that holds
# its token is the step that writes Effort. But the issue's timeline records
# every change of the item's Status, with who made it, readable with
# `issues: read`. The Project's own automation (github-project-automation
# [bot]) files a new issue in `Todo` and moves a closed one to `Done`; any
# other change was made by a person with access to the Project — the
# maintainer — or with their token. One such change means the ticket was
# moved past the triage, whichever column it went to: the safe reading of a
# column this gate does not name is the one that triages nothing.
#
# ONLY A SECOND VERDICT IS HELD BACK. The first verdict of a ticket reads
# the text the maintainer is about to accept, and the maintainer often moves
# a ticket minutes after opening it, while that verdict is still being
# written (#2063, #2065 and #2045 itself — 24 of the 60 latest tickets).
# So `skip` needs a move AND a verdict already applied (`triage:done`
# added by github-actions[bot], kept in the timeline after the label is
# reset). That also lets the nightly scan finish a first triage that failed.
#
# AND IT SAYS WHEN IT IS BLIND. Every issue is added to Project #1 by its
# automation when it is opened, so a timeline with no Project event at all
# means this token may not see the Project's events. Then a ticket that
# already has a verdict is not triaged again (`skip`, with a warning on the
# run): a reporter's answer waits for the maintainer rather than reaching
# the backlog agent unchecked. A ticket with no verdict yet still runs.
# Any Status change counts, whichever project made it: the events name no
# project, and this repository has one.
# Tested by scripts/triage-project-gate.test.sh.

number="${1:-}"
[[ "${number}" =~ ^[0-9]+$ ]] || { echo "usage: $0 <issue number>" >&2; exit 2; }
: "${GITHUB_REPOSITORY:?}"

moved=0
seen=0
judged=0
page=1
while :; do
  events="$(gh api "repos/${GITHUB_REPOSITORY}/issues/${number}/timeline?per_page=100&page=${page}")" \
    || { echo "ERROR: cannot read the timeline of issue #${number}." >&2; exit 1; }
  jq -e 'type == "array"' >/dev/null 2>&1 <<<"${events}" \
    || { echo "ERROR: the timeline of issue #${number} is not a list." >&2; exit 1; }
  jq -e 'any(.[]; (.event // "") | startswith("added_to_project"))' >/dev/null <<<"${events}" && seen=1
  jq -e 'any(.[]; .event == "labeled" and (.label.name // "") == "triage:done"
      and (.actor.login // "") == "github-actions[bot]")' >/dev/null <<<"${events}" && judged=1
  if jq -e 'any(.[]; .event == "project_v2_item_status_changed"
      and ((.actor.login // "") != "github-project-automation[bot]"))' >/dev/null <<<"${events}"; then
    moved=1
  fi
  [[ "$(jq 'length' <<<"${events}")" -lt 100 ]] && break
  page=$((page + 1))
  # A timeline of 3 000 events is no issue this repository has; reading on
  # would be a loop, and stopping short would be a guess.
  [[ "${page}" -le 30 ]] || { echo "ERROR: the timeline of issue #${number} is longer than this gate reads." >&2; exit 1; }
done

if [[ "${judged}" -eq 0 ]]; then
  echo run
elif [[ "${moved}" -eq 1 ]]; then
  echo skip
elif [[ "${seen}" -eq 0 ]]; then
  echo "::warning title=Project not visible::The timeline of issue #${number} shows no Project #1 event;" \
    "this gate cannot tell whether the maintainer moved it, so it is not triaged again." >&2
  echo skip
else
  echo run
fi
