# AGENTS.md — developing drush_dtk

Guidance for working **on** this module. For what it does to Drush output, see
`README.md`.

## What this module is

A set of Drush hooks that shrink the output of common read-only commands to save
tokens. There is **no business logic and no everyday commands** — only hooks that
adjust the input options (and, in one case, the result) of *existing* core/contrib
Drush commands. Keep it that way: prefer altering an existing command's output
over adding new commands.

Everything lives in one class:
`src/Drush/Commands/DrushDtkCommands.php`.

## Architecture

Three hook types, all via PHP attributes (`#[CLI\Hook(...)]`):

- **`OPTION_HOOK` on `*`** (`optionsetNoAiCompress`) — registers the global
  `--no-ai-compress` flag on every command so users can opt out.
- **`INITIALIZE` on `<command>`** — runs before the command; sets default
  `--fields` / `--format` (and, for `core:requirements`, `--severity`). One per
  compressed command.
- **`ALTER_RESULT` on `<command>`** — runs after the command, before formatting;
  rewrites the returned `RowsOfFields`. Currently only `config:status` (state →
  token).

Two shared helpers do the heavy lifting:

- `skip(InputInterface $input): bool` — the single source of truth for "leave
  output alone": true when `--no-ai-compress` is set, or the user passed
  `--field` / `--fields`. **Every hook must consult this** (directly or via
  `compress()`), so opt-out behaves consistently.
- `compress(InputInterface $input, ?string $fields, string $nativeFormat = 'table')`
  — the common path: bail if `skip()`, else set `--fields` (when non-null) and
  force `--format=csv` (only while the format still equals `$nativeFormat`).

## Adding a command

1. Confirm it's worth it: run it, measure the default output size, and check it
   returns field-based data (`drush <cmd> --format=csv` works → it's a
   `RowsOfFields`/`PropertyList` command).
2. Find valid field names from the `--fields` line of `drush <cmd> --help`. They
   are **per-command** (e.g. `views:list` uses `machine-name`, `role:list` uses
   `rid`). A wrong field name silently yields empty output.
3. Check the command's native default `--format` (in `--help`, `[default: ...]`).
   Most are `table`; `role:list` is `yaml`. Pass it as `$nativeFormat` so CSV is
   only forced when the user hasn't chosen a format.
4. Add an `INITIALIZE` hook that calls `compress($input, '<fields>', '<native>')`.
   For value rewriting, add an `ALTER_RESULT` hook and guard it with
   `skip($commandData->input())`.

Minimal example:

```php
#[CLI\Hook(type: HookManager::INITIALIZE, target: 'views:list')]
public function initViewsList(InputInterface $input, AnnotationData $annotationData): void {
  $this->compress($input, 'machine-name,status');
}
```

## Hard constraints (learned the hard way)

- **Full-bootstrap commands only.** This module's hooks load after Drupal's
  modules, so commands that run at a lower bootstrap level — confirmed
  `core:status` and `cache:rebuild` (`cr`) — never receive them, and the global
  `--no-ai-compress` flag is rejected there ("option does not exist"). Do not add
  hooks for such commands; they silently do nothing. This is recorded in the
  project memory `drush-dtk-bootstrap-limit`.
- **Directly-rendered output can't be reformatted.** `config:import` /
  `config:export` print their change preview as a hardcoded Symfony `Table`
  (`ConfigCommands::configChangesTable(...)->render()`) straight to stdout,
  mid-command, before the confirm prompt. There is no `--format` and no result to
  alter, so we deliberately don't touch them — `config:status` already exposes
  the same information as CSV. Only commands that **return** structured data are
  reformattable.
- **`--state` / other filters use the original values.** `config:status`
  tokenisation happens in `ALTER_RESULT`, after the command's own `--state`
  filtering, so the filter still matches `Only in DB` etc. — keep value-rewrites
  in the alter hook, never in the command's filtering path.
- **CSV needs `RowsOfFields`.** Don't return a plain nested array unless you also
  force a hierarchical format (yaml/json); the csv/table formatters require
  `RowsOfFields` and will throw otherwise.

## Verifying changes

After any edit, rebuild Drush's command cache and check the three paths:

```bash
ddev drush cr
ddev drush <cmd>                    # compressed (default)
ddev drush <cmd> --no-ai-compress   # native output restored
ddev drush <cmd> --fields=<x>       # explicit selection respected (untouched)
```

A new `INITIALIZE`/`OPTION` hook won't be picked up until `drush cr`.

## Code style

Standard Drupal coding standards (`phpcs --standard=Drupal`). Keep methods tiny
and declarative — one hook per command, logic in `compress()` / `skip()`. Match
the existing docblock style: a one-line summary naming the command and what it
does.
