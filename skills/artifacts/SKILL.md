---
name: artifacts
description: "Make or change an artifact beside the chat; search the library and the documents the user imported."
tools:
  - artifact_create
  - artifact_update
  - artifact_rewrite
  - artifact_read
  - artifact_list
  - artifact_search
---

# Artifacts Skill

An artifact opens in a panel beside the conversation. The user reads it there, edits it by hand, comes back
to it later and finds it in their library; every change is a version they can restore. Use one for work
that stands on its own and is worth keeping or reworking: a report, a plan, a letter, a deck, a page, a
visual. A short answer, a snippet, a list of a few lines stay in the conversation. A file the user wants to
**download** (PDF, Word, Excel, CSV) is the `files` skill instead. A script, a program or a configuration
file is a `code` artifact: the user reads it there and downloads it from the panel.

| `type` | `content` is | Use it for |
|---|---|---|
| `document` | Markdown | text to read: report, note, article, letter, plan |
| `slides` | Markdown, one slide per `---` line | a presentation |
| `html` | one complete HTML page | anything interactive or laid out: a small app, a dashboard, a mock-up, a calculator |
| `svg` | one `<svg>` element | an illustration, a logo, a simple drawing |
| `diagram` | Mermaid source | a flowchart, sequence, class, state, Gantt or entity diagram |
| `code` | the source of one file | a script, a program, a configuration file; the `title` is its file name (`backup.sh`) |

## Changing an artifact

- A change to part of it is `artifact_update`: `old_text` is copied **exactly** from the current source and
  must occur once, so quote enough around the passage. Several separate changes are several calls.
- `artifact_rewrite` replaces everything: only when most of the source changes.
- Never create a second artifact to correct the first: update the one that exists.
- When the user's message says they edited the artifact themselves, or when you no longer have its exact
  source, call `artifact_read` before changing it. Their edits are theirs: keep them.
- `artifact_list` finds an artifact made in another conversation; `artifact_read` then gives its source.

## The user's library and the documents they imported

The library also holds the documents the user imported (type `upload`: a PDF, a Word or text file whose
source is the text read from it). When the answer may be in one of them, or in an artifact made earlier,
look before answering from memory:

- `artifact_search` looks for words in the text of the whole library and returns the passages that hold
  them, those of the conversation's project first. Give a few distinctive words in the language of the
  documents, not a sentence; a word is matched from its start, never by its meaning, so when nothing comes
  back try other words before saying it is not there.
- A result is an excerpt. To read around it, call `artifact_read` with its `id` and `offset`; to find a
  document by its name, `artifact_list`.
- Cite what you take from a passage with its `ref`.
- An `upload` is the user's file: it is read and searched, never created or changed. To rework its
  content, make a new artifact.

## Writing each type

- **document**: start with a `# Title`. Headings, lists, tables, links, code blocks. No HTML, no images.
- **slides**: slides are separated by a line holding only `---`. The first is the title slide (`# Title`,
  then a subtitle line). Every other slide starts with `## Heading` and holds little: a few bullets, one
  table or one code block. Text after a line holding only `Note:` is the speaker's notes. An optional first
  block `theme: light`, `theme: dark` or `theme: brand` between two `---` lines picks the look.
- **html**: one self-contained page with its CSS in `<style>` and its JavaScript in `<script>`. The page
  runs **offline, in isolation**: no network request ever succeeds (no CDN, no font, no remote image, no
  API), and `localStorage`, cookies and form submission do not exist. Draw with CSS, inline SVG or canvas;
  embed a small image as a `data:` URL. Make it responsive, and readable on a light or a dark background.
  The only scripts that load are the ones Ada serves, by these exact paths:
  - `<script src="/artifact-lib/chart.js"></script>`: Chart.js 4, global `Chart`
- **svg**: a `viewBox`, no fixed pixel size, no script, no external reference.
- **diagram**: Mermaid source only, no code fence around it.
- **code**: the file exactly as it must be saved, no code fence around it. The extension of the `title` picks
  the highlighting. It is shown, never run.

## After the call

The artifact is already in front of the user. Do not paste its content or link it in the answer: say in a
sentence what you made or changed. One call holds one whole artifact, bounded by your output budget: if it
would not fit, make it shorter rather than truncating it. If a tool refuses, fix the argument it names
once; do not repeat the same call.
