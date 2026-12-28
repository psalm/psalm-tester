# Using with AI agents

The package ships an [agent skill](https://agentskills.io), [psalm-tester-write-fixtures](../skills/psalm-tester-write-fixtures/SKILL.md). Agents do not look into `vendor/`, so add it to your project, in one of these ways:

- Link it into `.agents/skills/` (Codex, Cursor, Amp and others) and `.claude/skills/` (Claude Code):

    ```shell
    vendor/bin/psalm-tester init --skills
    ```

    By hand:

    ```shell
    mkdir -p .agents/skills .claude/skills
    ln -s ../../vendor/psalm/tester/skills/psalm-tester-write-fixtures .agents/skills/psalm-tester-write-fixtures
    ln -s ../../vendor/psalm/tester/skills/psalm-tester-write-fixtures .claude/skills/psalm-tester-write-fixtures
    ```

- Let [`llm/skills`](https://github.com/roxblnfk/skills) copy it, and update the copy when Composer updates the package:

    ```shell
    composer require --dev llm/skills
    composer skills:init --quick --target=.agents/skills --alias=.claude/skills
    ```

[llms.txt](../llms.txt) is an index of the documentation.
