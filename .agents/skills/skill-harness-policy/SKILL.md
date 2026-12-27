---
name: skill-harness-policy
description: Enforce where agent skills are created and edited. Use when the user asks to create, add, install or update a skill, or when a SKILL.md is about to be written or edited in the current project.
---

# Skill harness policy

Skills live in one place: **[`m4t1t0/agent-harness`](https://github.com/m4t1t0/agent-harness)**, local at `~/repos/agent-harness`. Never create or edit a skill copy inside a project.

## Creating or changing a skill

1. Work in `~/repos/agent-harness`, under `.agents/skills/<skill-name>/`:
   - `SKILL.md` with YAML frontmatter; `name` matches the folder name.
   - Keep it under 500 lines; move reference material into `references/` or `scripts/` beside it.
   - No personal identifiers (account IDs, project IDs) — those stay in local-only files.
   - Update the skills table in the harness `README.md`.
2. Commit and push the harness repo.
3. Bring it into the current project: `npx skills add m4t1t0/agent-harness -p -s <skill-name>`, then commit the installed copy and `skills-lock.json`.
4. To propagate an edit to projects that already have the skill: run `npx skills update` there.

## Editing rules

- **Never edit an installed copy inside a project.** Installed files are distributions; edit the harness source, then run `npx skills update` in the project.
- Exception: **truly private skills** (with personal identifiers, like a personal `shopping` command) stay local and are never published.

## Slash commands

If the skill needs a fixed invocation, add a thin wrapper command in the harness under `.opencode/commands/` with `skill: <skill-id>` in the frontmatter, and install it into the project with the harness's `install-commands.sh`.
