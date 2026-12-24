---
name: security-checklist
description: ScoutMagic's own security checklist — sixteen questions drawn from the five audits of November and December 2026, each with the issue that shows it going wrong, plus the list of sensitive zones that make a change worth checking against it. Read it BEFORE writing code that touches a route, a controller, core/Security, core/Http, core/File, core/Mail, core/Notification, core/Maintenance, core/Scheduler, an inbound-mail consumer, the AI connector, an external program, a `|raw` template, an `innerHTML` script, the entry points, a workflow or SECURITY.md. The `Claude security review` job in .github/workflows/claude-review.yml reviews every pull request touching those zones against exactly this file.
---

# Security checklist

`AGENTS.md` § Security checklist lists what every pull request must do —
prepared statements, `role_min`, encryption, CSRF. This file is the other
half: **the mistakes this repository has actually made, again and again**,
after those rules were already followed. Five audit passes (November and
December 2026) found the same families of error coming back, and found
fixes introducing new ones: #1900 arrived with the fix for #1529, and part
B of #1914 with the fix for #1525 — both through pull requests that were
reviewed and merged.

It is written for two readers, and the first one matters more:

- **the agent or person writing the change**, who reads it before the diff
  exists — preventing beats reviewing;
- **the `Claude security review` job** (`.github/workflows/claude-review.yml`),
  which reads it against every pull request that touches a sensitive zone.

`SECURITY.md` stays the policy. This file does not restate it; it says
where it has been broken.

## Sensitive zones

A change in any of these deserves the sixteen questions below. The review
job's own trigger is the two expressions `SECURITY_SENSITIVE_PATHS` and
`SECURITY_SENSITIVE_CONTENT` at the top of the workflow, and
`Tests\Architecture\SecurityReviewIsWiredTest` holds them to this list.

| Zone | How the job spots it |
|---|---|
| Routes and `module.json` | a `module.json`, `core/Http/Router.php`, a `*RouteRegistrar.php` — and `public/index.php` below, where the core routes are added |
| Controllers | a path segment `Controller/` |
| `core/Security`, `core/Http`, `core/File`, `core/Mail`, `core/Notification`, `core/Maintenance`, `core/Scheduler` | the directory |
| Inbound-mail consumers | a path segment `Mail/` under `modules/` |
| The entry points | `public/index.php`, `public/cron.php`, `public/scheduler-bootstrap.php` |
| The workflows, and the policy | `.github/workflows/`, `SECURITY.md` |
| A call to the AI connector | a changed line naming `LlmConnectorInterface` or `LlmRequest` |
| An external program, or a library that starts one | a changed line naming `proc_open`, a bare `exec(` (not PDO's `->exec(`), `shell_exec`, `passthru`, `popen`, `ShellExecutor`, `Imagick`, `Ghostscript` or `ffmpeg` |
| Raw output | a changed line with `\|raw` in a template or `innerHTML` in a script |

## The sixteen questions

Each is a question to ask **of the diff**, followed by the issues that show
the answer going wrong.

1. **Is the rule applied on every neighbouring path?** When the diff adds or
   changes a check on one page, look for the export, the PDF, the JSON
   endpoint, the edit or delete route and the scheduled task that touch the
   same data. *(#1112, #1539, #1536 B; the public calendar through
   `?section=`.)*
2. **`role_min` is only a floor.** Is every identifier taken from the
   request — member, section, year, file, booking, account, group, event —
   tied to the caller's own scope, in the **authorisation year**, not the
   year on screen or the row's own? *(#1101, #1124, #1266, #1519.)*
3. **Does a message from an unverified sender get an effect?** A link, a
   creation, a filled-in field, protection from a purge: is
   `senderUnverified()` consulted first? *(#1519, #1523, #1526, #1912.)*
4. **Is sanitised text transformed after sanitising?** Splitting,
   substituting variables or removing blocks on HTML that `HtmlSanitizer`
   already cleaned; a value put into an `href` without its scheme checked.
   *(#1540; conditional blocks in mail merge; #2041: embedded images removed
   from a mail, split keywords repaired in a rental contract.)*
5. **Does a new e-mail or notification have a ceiling?** Above all towards
   an address somebody typed, or from a button that can be pressed again.
   *(#1536, #1914.)*
6. **Does a new outbound request go through `SsrfUrlValidator` and a
   bounded client (`BoundedHttpClient`)?** Is the address contacted the
   address validated, and does the timeout cover name resolution and the
   whole transfer? *(#1524, #1529, #1900.)*
7. **Is an external program — or a library that starts one: Imagick,
   Ghostscript, ffmpeg — bounded in time and memory, and really killed at
   the deadline?** Can a file from outside stop the scheduler's pass? And is
   Imagick's decoder forced? What `finfo` calls a file says nothing of what
   ImageMagick will read it as. *(#1528, #1584, #1901, #1913, #2017.)*
8. **Can a stored secret leave towards a changed destination?** A password
   or key field left blank while the host changed: is
   `StoredCredentialDestination` applied? *(#1542; the AI provider's key.)*
9. **Does a new durable access** — address, key, token, device, link —
   **require a recent sign-in (`RecentAuthentication`), warn its holder,
   and fall with « Déconnecter partout » (`AccountAccessRevoker`)?** And
   does it end when the account can no longer sign in, or when its address
   passes to somebody else? *(#1115, #1531, #1915, #2043.)*
10. **Does text from outside enter an AI prompt?** Is it delimited as data,
    does the call have a budget, and does the model's output decide
    anything on its own? *(#1837, #1835, #1526.)*
11. **Money, capacity, uniqueness:** negative or fractional quantities, an
    amount recomputed on the server, a « is anything still owed » check, a
    count then an insert without a lock. *(#1525, #1399; a rental manager
    attaching bank transfers.)*
12. **Purge and retention:** do they rest on a value the actor can change —
    a stay date, a declared sending date? *(#1533, #1534.)*
13. **The journal:** no secret, token, address or token-bearing path in it;
    a sensitive change leaves a trace somebody can use. *(#1580, #1544,
    #1921.)*
14. **Are the web wiring and the scheduled wiring the same?**
    `public/index.php` on one side, `public/cron.php` and
    `public/scheduler-bootstrap.php` on the other. *(#1448, #1490.)*
15. **Does splitting or parsing a file guess instead of refusing?**
    *(#1521; splitting attestations.)*
16. **Do `SECURITY.md`, the privacy notice and the comments still tell the
    truth after the diff?** A guarantee written down that the code no longer
    keeps is a finding. *(#1132, #1585, #1586.)*

## How the review job reports

- **One inline comment per finding**, on the line it concerns, giving the
  abuse scenario in one sentence and the number of the question above.
- **Only what is in the diff, or made false by it.** An old defect that the
  diff does not touch goes into an issue, not into the review — and a
  vulnerability never into a public one (`AGENTS.md` § One exception).
- **It says so when there is nothing**: its last message names the
  questions it actually checked, so « no security finding » is a reading,
  not a silence.

The repository requires every review thread to be resolved before a merge,
so each finding holds the pull request until it is answered. A finding on
security is closed by the maintainer, never by the agent that wrote the
fix.

## What this does not replace

- **It sees the diff, and only the diff.** #1901 was a neighbouring path
  nobody had modified: no pull request review would have found it. A full
  audit is still needed before each major release.
- **The author and the reviewer are the same model**, with the same blind
  spots.
- **It lengthens the review**, which is why it runs only on the zones above
  and why its duration is reported.
- **The pull request that changes `claude-review.yml` is not reviewed by
  it** — the action refuses to run a workflow that differs from `main`
  (`docs/quality-pipeline.md`).

## Keeping this file true

A new audit finding that does not fit one of the sixteen questions is a
seventeenth question, with its issue next to it. A question that has gone
a year without a finding stays: the point of the list is that these come
back.
