# Chat API (the AI chat at /chat)

Every request sends `X-Client-Id: <PH.clientId()>` and, for bodies, `Content-Type: application/json`. Chats belong to that client id: each browser has its own list. Errors answer `{ "ok": false, "error": "plain sentence" }` with a 4xx status (429 when rate limited).

## Endpoints

| Method and path | Body | Answer |
|---|---|---|
| `GET /api/chat` | | `{ ok, chats: [Chat] }`, newest first (at most 50) |
| `POST /api/chat` | `{}` | `{ ok, chat: Chat }`, a new empty chat (a new brain: no earlier context) |
| `GET /api/chat/{id}` | | `{ ok, chat: Chat, messages: [Message] }` |
| `DELETE /api/chat/{id}` | | `{ ok }` |
| `POST /api/chat/{id}/message` | `{ text, wallet }` | `{ ok, token, user: Message }`, then poll `GET /api/run/{token}?since=N` |
| `POST /api/chat/{id}/wallet` | `{ wallet }` (an address to share, or `null` to stop sharing) | `{ ok, chat: Chat, message: Message }` (an event message) |
| `POST /api/chat/{id}/action` | `{ message_id, index, decision, wallet?, signature? }` | see Actions |

`wallet` in a message body is the address of the wallet connected on this site (`localStorage.ph_wallet`, field `address`), or `null`. Sending it does not share it: the chat may read or use a wallet only after the user approves (`Chat.wallet` is the shared address).

## Polling a reply

`GET /api/run/{token}?since=N` answers `{ ok, events: [{ seq, type, data }] }`. Keep `since` at the last `seq` seen and poll about every 700 ms.

- `step`: `{ label, status, detail }`, status `running`, `ok`, `warn` or `error`. Show the latest running label as the thinking line (for example "Checking BONK").
- `chat`: `{ message: Message }`, the assistant reply. The turn is over.
- `error`: `{ message }`, a plain sentence. The turn is over.
- Ignore any other type (`start`, `saved`, `done`, `memo`).

## Shapes

```
Chat    { id, title, updated_at (unix seconds), wallet (shared address or null) }
Message { id, role: "user" | "assistant" | "event", text, html, run, grounding, actions, created_at }
Action  { index, type, status, title, detail, address?, sell?, buy?, amount? }
```

- `text` is the plain text (markdown for the assistant). `html` is set for assistant messages: safe server-rendered HTML inside a `data-ledger-scope` wrapper, with evidence tag buttons (`button.cite[data-e]`) and a `script.ledger-data` block, so the site's evidence slip opens on click. Insert it as HTML; never insert `text` as HTML.
- `run` is the report id behind an assistant answer (link `/r/{run}`), or null. `grounding` is `{ grounded, total }` or null.
- `actions` lists what the assistant prepared and that waits for the user. `status`: `waiting`, `done`, `denied`, `failed`.
- Event messages are short system lines ("You shared wallet 6pkY...gXPV with this chat.").

## Actions

| type | What it is | Approve |
|---|---|---|
| `wallet_access` | The assistant needs to read the connected wallet | `POST /api/chat/{id}/action { message_id, index, decision: "approve", wallet }` shares the wallet and answers `{ ok, chat, message, resend }`: send `resend` (the original question) again as a new message so the assistant can answer with the wallet |
| `demo_swap` | A practice trade (pretend money) | `{ decision: "approve" }` makes the trade and answers `{ ok, message }` (an assistant message with the result) |
| `wallet_swap` | A swap from the shared wallet | `{ decision: "approve" }` builds a fresh, checked transaction and answers `{ ok, transaction, report, message }`; the page has the wallet sign and send it (`PH.wallet.signAndSend(transaction)`), then reports `{ decision: "signed", signature }` (or `{ decision: "deny" }` if the user cancels) and gets `{ ok, message }` |

`{ decision: "deny" }` on any action answers `{ ok, message }` (an event message). An action that is not `waiting` answers 409.

## Cards in an answer (1.5)

In a chat, a planner (`Ask::plan`) picks the agents that fit the question and runs them before the language model writes; the model is optional. Each agent that ran adds a panel to the report (`data.panels`: tool, subject, risk, charts, checks, one table). The assistant message's `html` renders them after the prose as `section.cpanel` cards inside `div.cpanels`, followed by `div.cnext` with buttons that carry the next question in `data-chat-ask`; the page sends that text as a new message. Charts in cards use the same `div.chart[data-chart]` markup as reports (`PH.initCharts(node)` binds the hover).
