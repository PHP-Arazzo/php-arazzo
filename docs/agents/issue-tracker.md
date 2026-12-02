# Issue Tracker Workflow

Issues and pull requests live on GitHub at `PHP-Arazzo/php-arazzo`.

## Reading Issues

Fetch an issue and its comments via the GitHub CLI:

```bash
gh issue view <number> --repo PHP-Arazzo/php-arazzo --comments
```

List open epics, stories, or tasks by label:

```bash
gh issue list --repo PHP-Arazzo/php-arazzo --label "level:epic" --state open --json number,title,labels
```

If `gh` is unavailable or times out on `api.github.com`, fall back to web search (`search_web` scoped to `github.com`) or ask the user to paste the issue body.

## Filing & Editing Issues

Use the `file-issue` skill (`.agents/skills/file-issue/SKILL.md`) so every issue satisfies `config/issues/schema.yaml` before reaching GitHub.

## PR Linkage

Every pull request must include a closing issue reference (`Closes #<number>`) in its body to pass `.github/scripts/pr-linkage-gate.sh`.
