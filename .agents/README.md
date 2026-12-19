# .agents — shared agent skills

This folder holds the project's **agent skills**: short, step-by-step playbooks
that coding agents load when a task matches them. `AGENTS.md` (repo root) stays
the source of truth for rules; a skill tells an agent *how to apply* those
rules to one kind of task and points back to the relevant `AGENTS.md` section
instead of copying it.

    .agents/skills/<name>/SKILL.md   ← canonical copy of every skill

Who reads it:

- **Codex** scans `.agents/skills` from the working directory up to the repo
  root (https://developers.openai.com/codex/skills).
- **Claude Code** reads `.claude/skills/`, which is a symlink to
  `../.agents/skills`, so both tools see the same files
  (https://code.claude.com/docs/en/skills — "a `<skill-name>` entry … can be a
  symlink to a directory elsewhere on disk").

Edit skills here only. Never create files inside `.claude/skills/` directly.

## Adding a skill

1. Create `.agents/skills/<name>/SKILL.md`. `<name>` is lowercase letters,
   digits and hyphens, at most 64 characters, and matches the folder name
   (https://agentskills.io/specification).
2. Start the file with frontmatter — the opening `---` must be the first line:

   ```markdown
   ---
   name: <name>
   description: Use when … (say WHEN to use it, key use case first; max 1024 characters)
   ---
   ```

3. Keep the body short and numbered. Link to `AGENTS.md` sections rather than
   repeating them. Put long reference material in a sibling file
   (`references/…`) and link it.
4. Check it is picked up: in Claude Code run `/skills` (or `/reload-skills` in
   an open session); in Codex start a new session.
5. Commit it. Never put credentials, tokens or real customer data in a skill.

## Current skills

| Skill | Use it when |
| --- | --- |
| `safe-migration` | adding or changing database schema |
| `safe-testing` | before running any test |
| `feature-checklist` | building or changing a portal feature |
| `deploy-file-upload` | preparing or checking a production release |
| `upwork-integration` | touching anything Upwork |
| `final-report` | finishing a task |

Claude Code subagents live in `.claude/agents/` (Claude-only; Codex does not
read them).
