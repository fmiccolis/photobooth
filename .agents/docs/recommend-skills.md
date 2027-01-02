# Recommended skills

Public skills used for Photobooth coding and review:

| Skill | Use | Source |
| --- | --- | --- |
| `ponytail:ponytail-review` | Review diffs, prioritize findings | [Source](https://github.com/DietrichGebert/ponytail/tree/main/skills/ponytail-review) · [Install](https://github.com/DietrichGebert/ponytail/blob/main/INSTALL.md) |
| `superpowers:receiving-code-review` | Assess/address review feedback | [Source](https://github.com/obra/superpowers/tree/main/skills/receiving-code-review) · [Install](https://github.com/obra/superpowers#installation) |
| `lean-build` | Features/integrations | [Source](https://github.com/JuliusBrussee/caveman/tree/main/skills/lean-build) |
| `surgical-patch` | Defects/narrow changes | [Source](https://github.com/JuliusBrussee/caveman/tree/main/skills/surgical-patch) |
| `safe-refactor` | Behavior-preserving refactors | [Source](https://github.com/JuliusBrussee/caveman/tree/main/skills/safe-refactor) |
| `verify-and-stop` | Acceptance/fix verification | [Source](https://github.com/JuliusBrussee/caveman/tree/main/skills/verify-and-stop) |
| `antislop` | Optional filter for UI, copy, and code comments | Optional local plugin (skip if missing) |
| `human-writing` | Optional natural DE/EN prose & docs filter | Optional user skill (skip if missing) |

Optional external skills referenced as fallbacks in the Photobooth skills (`diagnosing-bugs`, `test-audit`, `subagent-workflow`, `lat-md`) are not bundled here; if missing, continue without them and report the gap.

Install: follow upstream guides for Ponytail/Superpowers. Standalone skills: copy full folder (`SKILL.md`, refs, licenses) into `.agents/skills/<name>/` or user skills dir; verify in skill list.
