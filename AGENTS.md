# DiscordPHP-Voice agent guide

This file is for AI coding agents (Codex, Claude Code, OpenCode, GitHub Copilot, and anything else that reads `AGENTS.md`). Task playbooks live in `.agents/skills/<name>/SKILL.md` and load automatically when relevant.

## What this repo is

`discord-php-helpers/voice` is the voice library for [DiscordPHP](https://github.com/discord-php/DiscordPHP): joining voice channels, sending and receiving Opus over RTP, and DAVE end-to-end encryption through libdave. Namespace `Discord\` (PSR-4, `src/Discord`), PHP `^8.3`. `team-reflex/discord-php` requires it, and `$discord->voice` is its `Manager`.

Before changing library code, read `CLAUDE.md` (commands, architecture and the conventions that bite) and `.github/copilot-instructions.md` (the detailed architecture reference). The docs in `docs/` cover the audio pipeline, DAVE and the protocol.

## Skills

| Skill | Use it when |
| --- | --- |
| [`voice-install-dependencies`](.agents/skills/voice-install-dependencies/SKILL.md) | Setting up PHP extensions, ffmpeg, libopus and the mandatory libdave on Linux, macOS or Windows; fixing `LibDaveNotFoundException` and the other missing-library errors; upgrading libdave. |
| [`voice-library-usage`](.agents/skills/voice-library-usage/SKILL.md) | Writing bot code: joining channels, playing files and streams, queues and controls, recording to PCM/WAV/OGG, events and error handling. |
| [`discord-voice-spec`](.agents/skills/discord-voice-spec/SKILL.md) | Checking an opcode, payload, DAVE/MLS step, encryption mode or `seq_ack` rule against Discord's official docs. |

`php scripts/check-dependencies.php` reports which runtime dependencies are present and how to fix the rest; both the install and usage skills rely on it.

### Using the skills in your own bot

The skills ship with the package. To give an agent working on your bot the same help, copy them into your project:

```bash
mkdir -p .agents/skills .claude/skills
cp -r vendor/discord-php-helpers/voice/.agents/skills/voice-* .agents/skills/   # Codex, OpenCode, Copilot
cp -r vendor/discord-php-helpers/voice/.agents/skills/voice-* .claude/skills/   # Claude Code
```

## Skills: one source, every agent

| Agent | Instructions file | Skills directory |
| --- | --- | --- |
| Codex | `AGENTS.md` | `.agents/skills/` |
| OpenCode | `AGENTS.md` | `.agents/skills/` (also reads `.claude/skills/`; the `.agents` copy wins on a matching name) |
| Claude Code | `CLAUDE.md` | `.claude/skills/` |
| GitHub Copilot | `AGENTS.md`, `.github/copilot-instructions.md` | `.agents/skills/` and `.claude/skills/` |

`.agents/skills/` is the source of truth. `.claude/skills/` holds byte-identical copies (real files rather than symlinks, so Windows checkouts without `core.symlinks` still work). After editing or adding a skill:

```bash
php scripts/sync-agent-skills.php          # copy .agents/skills -> .claude/skills
php scripts/sync-agent-skills.php --check  # what CI runs; fails on drift
```

A skill is `<name>/SKILL.md` with YAML frontmatter containing only `name` (lowercase kebab-case, equal to the directory name) and `description` (when to use it). Keep extra fields out so every agent parses it the same way. When the code and a skill disagree, the code is authoritative: fix the skill in the same PR.
