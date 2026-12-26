---
name: files
description: "Create a downloadable file: a PDF, a Word or Excel document, a CSV table, a text file."
tools:
  - file_create
  - csv_create
  - pdf_create
  - docx_create
  - xlsx_create
---

# Files Skill

A file is attached under your answer as a download card. Use it when the user asks for a **file** or when
the result is meant to be saved or opened elsewhere (an export, a document). A script, a program or a config
is a `code` artifact (the `artifacts` skill), which the user can read before saving it. A short snippet the
user only needs to read stays in the answer.

| Need | Tool |
|---|---|
| A table, export, list of records | `csv_create` — pass `rows` as a list of lists, **header row first**; never write CSV text yourself |
| Data or text to only save (Markdown, JSON, log…) | `file_create` — the whole content, name with its extension |
| A document to read, print or send (report, letter, summary) | `pdf_create` — the whole document as `markdown` |
| A document the user will edit in Word | `docx_create` — the whole document as `markdown` |
| A workbook: several sheets, or numbers to compute with in Excel | `xlsx_create` — `sheets` is a list of sheets, each a list of rows (**header row first**), and `names` their names in the same order |

- Pick the format the user named; without one, a table is a CSV and a document a PDF.
- `markdown` takes headings, lists, tables, links and code blocks. Images and HTML are not rendered: leave
  them out. Start with a `# Title`.
- Spreadsheet numbers go in as numbers, not as text with units or thousands separators. For a French
  Excel, pass `delimiter: ";"`.
- One call produces one file, bounded by your output budget: split a very large table or program into
  several files rather than truncating it. If the file would not fit, say so instead of sending a partial one.
- Do not paste the file's content in the answer after creating it, and do not write a link: the card is
  already there. Say in a sentence what it contains and how to use it.
- Formulas are not written: a cell is a value. Only the formats above exist (no PowerPoint, no image inside
  a document): for anything else, offer the closest one or say so.
- If a tool refuses (name, extension, size), fix the argument it names once; do not repeat the same call.
