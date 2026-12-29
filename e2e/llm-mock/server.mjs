// An OpenAI-compatible server with scripted answers: the provider of every tier of the e2e fixtures.
// The last user message picks the scenario with an `e2e:<name>` marker; anything else gets a plain answer.
import { createServer } from 'node:http'

const PORT = 8080
const CHUNK_DELAY = 15
const SLOW_CHUNK_DELAY = 250

const MARKDOWN = `## Scripted answer

Here is a list:

- first item
- second item with **bold** and \`inline code\`

\`\`\`php
echo 'Hello from the mock';
\`\`\`

| Column | Value |
| --- | --- |
| alpha | 1 |
| beta | 2 |
`

const TASK_DRAFT = {
  title: 'Morning weather',
  description: 'The weather of the day, every morning.',
  prompt: 'Give the weather forecast of the day for Lyon, in three lines.',
  trigger: 'schedule',
  frequency: 'daily',
  time: '07:30',
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

function textOf(message) {
  if (typeof message?.content === 'string') return message.content
  if (Array.isArray(message?.content)) return message.content.map((part) => part.text ?? '').join('')
  return ''
}

function toolCall(name, args) {
  return { toolCalls: [{ id: `call_${name}`, type: 'function', function: { name, arguments: JSON.stringify(args) } }] }
}

// what the model "says" for a request: { text, reasoning, toolCalls, delay, status }
function script(body) {
  const messages = body.messages ?? []
  const last = messages.at(-1)
  const system = messages.filter((m) => m.role === 'system').map(textOf).join('\n')
  const lastUser = textOf(messages.findLast((m) => m.role === 'user'))
  const marker = lastUser.match(/e2e:([a-z-]+)/)?.[1]

  if (lastUser.startsWith('Generate a very short title')) return { text: 'Scripted title' }
  if (system.includes('draft of a scheduled task')) return { text: JSON.stringify(TASK_DRAFT) }

  // the second round of a turn: the tool answered, the model concludes
  // a turn that goes on after an approval ends on the decision: the call is made again, as a model would
  if (last?.role === 'tool' && !textOf(last).startsWith('The user approved this action')) {
    const result = textOf(last)
    // the tool did not run yet: the turn stops here until the user has answered
    if (result.startsWith('Awaiting user confirmation')) return { text: 'I need your approval before I schedule this.' }
    if (marker?.startsWith('approval')) {
      return { text: /denied|declined|refused|rejected|not approved/i.test(result) ? 'All right, nothing was scheduled.' : 'The task is scheduled.' }
    }
    if (marker === 'artifact') return { text: 'I wrote the trip plan as a document.' }
    if (marker === 'script') return { text: 'I wrote the backup script.' }
    if (marker === 'library') return { text: 'The dough proofs for four hours at 26 degrees [1].' }
    return { text: 'The tool answered, and this is the conclusion.' }
  }

  switch (marker) {
    case 'markdown':
      return { text: MARKDOWN }
    case 'slow':
      return { text: Array.from({ length: 60 }, (_, i) => `word${i + 1}`).join(' '), delay: SLOW_CHUNK_DELAY }
    case 'think':
      return { reasoning: 'Let me think about this step by step.', text: 'After thinking, the answer is 42.' }
    case 'artifact':
      return toolCall('artifact_create', { type: 'document', title: 'Trip plan', content: '# Trip plan\n\n1. Book the train\n2. Pack light\n' })
    case 'script':
      return toolCall('artifact_create', { type: 'code', title: 'backup.sh', content: '#!/bin/sh\necho "backing up"\n' })
    case 'library':
      return toolCall('artifact_search', { query: 'dough proofs hours' })
    case 'approval':
      return toolCall('schedule_create', { title: 'Scripted task', prompt: 'Say hello.', cron: '0 9 * * *' })
    case 'approval-denied':
      return toolCall('schedule_create', { title: 'Refused task', prompt: 'Say hello.', cron: '0 9 * * *' })
    case 'datetime':
      return toolCall('system_datetime', { format: 'date' })
    case 'error':
      return { status: 500 }
    case 'empty':
      return { text: '' }
    default:
      return { text: `Scripted answer to: ${lastUser.slice(0, 200)}` }
  }
}

function chunk(model, delta, finishReason = null) {
  return { id: 'chatcmpl-e2e', object: 'chat.completion.chunk', created: 0, model, choices: [{ index: 0, delta, finish_reason: finishReason }] }
}

async function stream(res, body, answer) {
  res.writeHead(200, { 'Content-Type': 'text/event-stream', 'Cache-Control': 'no-cache', Connection: 'keep-alive' })
  let open = true
  res.on('close', () => (open = false))
  const send = (data) => open && res.write(`data: ${JSON.stringify(data)}\n\n`)
  const delay = answer.delay ?? CHUNK_DELAY

  send(chunk(body.model, { role: 'assistant', content: '' }))
  if (answer.reasoning) {
    for (const word of answer.reasoning.split(/(?<= )/)) {
      send(chunk(body.model, { reasoning_content: word }))
      await sleep(delay)
    }
  }
  if (answer.toolCalls) {
    send(chunk(body.model, { tool_calls: answer.toolCalls.map((call, index) => ({ index, ...call })) }))
  } else {
    for (const word of (answer.text ?? '').split(/(?<=\s)/)) {
      if (!open) return
      send(chunk(body.model, { content: word }))
      await sleep(delay)
    }
  }
  send(chunk(body.model, {}, answer.toolCalls ? 'tool_calls' : 'stop'))
  if (body.stream_options?.include_usage) {
    send({ id: 'chatcmpl-e2e', object: 'chat.completion.chunk', created: 0, model: body.model, choices: [], usage: usage(answer) })
  }
  if (open) res.end('data: [DONE]\n\n')
}

function usage(answer) {
  const completion = Math.ceil(((answer.text ?? '').length + (answer.reasoning ?? '').length) / 4) + 1
  return { prompt_tokens: 120, completion_tokens: completion, total_tokens: 120 + completion }
}

function json(res, status, data) {
  res.writeHead(status, { 'Content-Type': 'application/json' })
  res.end(JSON.stringify(data))
}

createServer(async (req, res) => {
  if (req.method === 'GET' && req.url?.startsWith('/v1/models')) {
    return json(res, 200, { object: 'list', data: ['mock-small', 'mock-large', 'mock-private'].map((id) => ({ id, object: 'model' })) })
  }
  if (req.method !== 'POST' || !req.url?.startsWith('/v1/chat/completions')) return json(res, 404, { error: { message: 'Not found' } })

  let raw = ''
  for await (const part of req) raw += part
  const body = JSON.parse(raw)
  const answer = script(body)
  const last = body.messages?.at(-1)
  const after = last?.role === 'tool' ? ` after tool result "${textOf(last).slice(0, 100)}"` : ''
  console.log(`${body.model} stream=${Boolean(body.stream)} tools=${(body.tools ?? []).length}${after} -> ${answer.status ?? (answer.toolCalls ? `tool ${answer.toolCalls[0].function.name}` : 'text')}`)

  if (answer.status) return json(res, answer.status, { error: { message: 'The scripted provider failed.' } })
  if (body.stream) return stream(res, body, answer)

  const message = { role: 'assistant', content: answer.text ?? null, ...(answer.toolCalls ? { tool_calls: answer.toolCalls } : {}) }
  json(res, 200, {
    id: 'chatcmpl-e2e',
    object: 'chat.completion',
    created: 0,
    model: body.model,
    choices: [{ index: 0, message, finish_reason: answer.toolCalls ? 'tool_calls' : 'stop' }],
    usage: usage(answer),
  })
}).listen(PORT, () => console.log(`llm-mock listening on ${PORT}`))
