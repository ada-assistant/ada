---
name: conversations
description: "Search and read earlier conversations."
tools:
  - conversation_search
  - conversation_read
---

# Conversations Skill

The user's past conversations are searchable. Use it when they refer to something said before ("as we
discussed", "last time", "the plan we made for X") and the current conversation does not hold it. It is not
the memory: memory holds durable facts about the person, conversations hold what was actually written.

1. `conversation_search` with a few distinctive words (a name, a topic), not a sentence. It returns up to
   ten conversations, most recent first, each with an `id`, a title, a date and an extract of the first
   matching message. An empty `query` lists the most recent ones.
2. If an extract answers the question, answer from it. Otherwise `conversation_read` the one conversation
   that fits, by `id`. A long conversation comes in pages: ask for `page` 2 only when the first did not
   hold what you need.

- Gather everything in one turn: when several searches are independent, issue them together.
- Search again with other words once before saying nothing was found. The match is on the exact words,
  not on the meaning.
- Say which conversation you rely on (its title and date), and never present a guess as something the
  user said.
- The current conversation is never in the results: what it holds is already in front of you.
- If a tool answers that conversations may not be read, say so; do not try another route.
