# Proofhound architecture

Six diagrams, from the whole system down to how one number is traced. On GitHub each diagram has buttons to
zoom in, zoom out and move around (pan); on a phone, open it full screen first.

1. [The whole system](#1-the-whole-system)
2. [How one report is made](#2-how-one-report-is-made)
3. [The chat: one question, several agents](#3-the-chat-one-question-several-agents)
4. [Buying with a check first](#4-buying-with-a-check-first)
5. [What runs on its own](#5-what-runs-on-its-own)
6. [How storage stays small](#6-how-storage-stays-small)

## 1. The whole system

One container on Railway runs everything: the website, the JSON API, the MCP server, the Telegram webhook, the
agent loop and the real-time worker. Data comes from CoinGecko, Solana and Jupiter; a language model is optional.

```mermaid
flowchart TB
  subgraph Users["1. People and other agents"]
    direction LR
    WEB["Website<br/>phone or laptop"]
    TG["Telegram bot<br/>@proofhoundbot"]
    AGENTS["Other AI agents<br/>MCP, 39 tools"]
    BLINK["Blink clients<br/>Solana Actions"]
  end

  subgraph App["2. Railway: one container"]
    direction LR
    APACHE["Apache + PHP 8.3<br/>pages, API, MCP, webhook"]
    LOOP["Agent loop<br/>every minute"]
    STREAM["Real-time worker<br/>Node 22"]
    HOUSE["Hourly cleanup<br/>compress and vacuum"]
  end

  subgraph Disk["3. Volume /app/data"]
    direction LR
    DB[("SQLite<br/>reports, raw responses,<br/>alerts, accounts, chats")]
    KEY["Agent signing key"]
  end

  subgraph Sources["4. Data sources"]
    direction LR
    CG["CoinGecko Pro API<br/>53 endpoints"]
    CGWS["CoinGecko WebSocket"]
    CGMCP["CoinGecko MCP server"]
    JUP["Jupiter<br/>quotes, swaps, orders"]
    RPC["Solana RPC<br/>mint accounts, test runs"]
    LLM["Language model<br/>optional"]
  end

  subgraph Chain["5. Solana"]
    direction LR
    MAIN["Mainnet<br/>trades you sign"]
    DEV["Receipts and saved verdicts<br/>signed by the agent key"]
  end

  WALLET["Your wallet<br/>Phantom, Solflare, Backpack"]

  Users -->|"pages, webhook, /mcp, /api/actions"| App
  App -->|"reads and writes"| Disk
  App -->|"prices, pools, holders, quotes, live prices"| Sources
  App -->|"receipts signed with the agent key"| DEV
  App -->|"a transaction that passed its test run"| WALLET
  WALLET -->|"signed by you"| MAIN
```

## 2. How one report is made

Every figure is recorded in an evidence ledger with the API call it came from (endpoint, JSON path, time) or the
formula over other figures. Nothing is written that the verifier cannot trace.

```mermaid
flowchart TD
  Q["A question<br/>BONK, a token address, a wallet, or plain words"] --> RES["Resolver<br/>ticker or name to one Solana address;<br/>an ambiguous ticker asks you to pick"]
  RES --> PICK["Agent picks the skill<br/>Token check, Why it moved, Rug pull watch<br/>and 30 more"]
  PICK --> COLLECT["Collect in parallel"]
  COLLECT --> C1["CoinGecko<br/>token, pools, holders, trades, candles"]
  COLLECT --> C2["Solana RPC<br/>mint and freeze authority,<br/>Token-2022 extensions"]
  COLLECT --> C3["Jupiter<br/>buy quote and sell-back"]
  C1 --> LEDGER[("Evidence ledger<br/>E1, E2, E3 ... each with its source")]
  C2 --> LEDGER
  C3 --> LEDGER
  LEDGER --> RULES["Fixed rules<br/>23 for a Token check,<br/>Low, Moderate, High, Critical"]
  RULES --> MEMO["Memo written from the ledger<br/>every number carries its tag"]
  MEMO --> NOTE{"Language model<br/>configured?"}
  NOTE -->|yes| DRAFT["Analyst note drafted<br/>from tagged facts only"]
  NOTE -->|no| VERIFY
  DRAFT --> VERIFY["Verifier<br/>every figure must match the ledger"]
  VERIFY -->|a figure does not trace| REJECT["Note rejected,<br/>memo kept"]
  VERIFY -->|all traced| SAVE[("Saved report")]
  REJECT --> SAVE
  SAVE --> RECEIPT["Receipt<br/>SHA-256 of the report in a Memo transaction,<br/>signed by the agent on Solana mainnet"]
  SAVE --> ATTEST["Saved verdict<br/>Solana Attestation Service record"]
  SAVE --> SHOW["Shown on the website, in the bot,<br/>in the chat and over MCP"]
```

## 3. The chat: one question, several agents

A planner chooses the agents without the language model, so the chat still answers when the model is out of
quota. Anything that reads your wallet or trades waits for you to tap Approve.

```mermaid
sequenceDiagram
  autonumber
  actor You
  participant Chat as Chat (/chat)
  participant Plan as Planner (Ask::plan)
  participant Agents as Agents
  participant LLM as Language model (optional)
  participant V as Verifier
  You->>Chat: Show the chart of PAXG
  Chat->>Plan: question and the last token talked about
  Plan-->>Chat: Chart check, Price swings, Token check
  Chat->>Agents: run all three
  Agents-->>Chat: tagged facts, charts, checks, tables
  Chat->>LLM: write an answer from the tagged facts only
  LLM-->>Chat: draft answer
  Chat->>V: check every figure in the draft
  alt every figure traces
    V-->>Chat: accepted
  else a figure does not trace, or no model
    V-->>Chat: rejected, the agents' own summaries are used
  end
  Chat-->>You: answer, one card per agent, buttons for the next question
  opt you ask to trade
    Chat-->>You: a card to Approve or Not now
    You->>Chat: Approve
    Chat-->>You: checked transaction for your wallet to sign
  end
```

## 4. Buying with a check first

The check runs before any transaction exists. A transaction for your wallet is tested on Solana before your wallet
sees it, so a trade that would fail is explained instead of reaching the wallet as an error.

```mermaid
sequenceDiagram
  autonumber
  actor You
  participant Site as Check a buy
  participant Guard as Guard agent
  participant Jup as Jupiter
  participant Sol as Solana mainnet
  participant W as Your wallet
  You->>Site: buy 1 SOL of a token
  Site->>Guard: run the check
  Guard->>Jup: quote the buy and the sell-back
  Guard->>Sol: read the mint, simulate a sale from a real holder
  Guard-->>Site: Looks OK to buy, Be careful, or Do not buy
  alt Do not buy
    Site-->>You: the reasons, no transaction is built
  else Practice account
    Site-->>You: settled with pretend money at the real quote
  else Your own wallet
    Site->>Jup: build the swap for your address
    Site->>Sol: simulateTransaction before signing
    alt the test run fails
      Site-->>You: the reason in plain words, nothing sent
    else it passes
      Site->>W: the transaction to approve
      W->>Sol: signed and sent by your wallet
    end
  end
```

## 5. What runs on its own

The agent loop runs once a minute and starts whatever is due. Every decision is priced again later, so the
agent is judged, and calibrates its rules, on what happened next.

```mermaid
flowchart TD
  TICK["Agent loop<br/>every minute"] --> DUE{"What is due?"}
  DUE --> SCOUT["New tokens, checked<br/>every 20 min"]
  DUE --> WATCH["Token alerts<br/>every 10 min"]
  DUE --> RULE["Rule robot<br/>every 15 min, practice money"]
  DUE --> AI["AI robot<br/>every 60 min, practice money"]
  DUE --> SMART["Smart money<br/>every hour"]
  DUE --> THEMES["Hot themes every 3 h<br/>Stablecoin check every 2 h"]
  DUE --> BRIEF["Today's summary<br/>every 6 h"]
  DUE --> WALLETS["Wallet alerts<br/>every hour"]
  DUE --> SKILLS["Scheduled agents<br/>Market mood, About to graduate,<br/>Just graduated, Busiest DEXes, New coins"]
  WS["Real-time worker<br/>CoinGecko WebSocket"] -->|a price or liquidity move| ALERT["Alert with a report<br/>on why it moved"]
  WATCH --> ALERT
  SCOUT --> REPORTS[("Reports with receipts")]
  RULE --> REPORTS
  AI --> REPORTS
  SMART --> REPORTS
  THEMES --> REPORTS
  BRIEF --> REPORTS
  WALLETS --> REPORTS
  SKILLS --> REPORTS
  REPORTS --> OUT["Outcomes<br/>each call priced again<br/>after 1 h, 24 h and 7 days"]
  OUT --> TRACK["Track record page<br/>and rule calibration"]
```

## 6. How storage stays small

The live volume is 0.5 GB. Reports are never deleted; old ones are stored compressed, and the space that cleanup
frees goes back to the disk.

```mermaid
flowchart TD
  NEW["New report<br/>stored as JSON"] --> AGE{"Older than<br/>two days?"}
  AGE -->|yes| ZIP["Stored compressed<br/>same content, same receipt hash"]
  RAW["Raw API responses"] --> AUTO{"From an automatic<br/>report?"}
  AUTO -->|yes| KEEP["Kept 5 days,<br/>1 day when the volume passes 400 MB"]
  AUTO -->|no, a person asked| ALL["Kept"]
  ZIP --> VAC["Hourly: incremental vacuum<br/>freed pages go back to the disk"]
  KEEP --> VAC
  START["Container start with the volume<br/>past 400 MB"] --> COPY["Compact copy made on the<br/>container's own disk"]
  COPY --> CHECK{"quick_check passes and<br/>every report is there?"}
  CHECK -->|yes| SWAP["Copy replaces the database"]
  CHECK -->|no| LEAVE["Database left as it was"]
```

The code behind each box: `src/Web.php` (routes), `src/Agent.php` (runs and the loop), `src/Ledger.php` and
`src/Verifier.php` (evidence), `src/Risk.php` (rules), `src/Skills/` (the agents), `src/Skills/Ask.php` (the chat
planner), `src/Chat.php`, `src/Anchor.php` (receipts), `src/Attest.php` (saved verdicts), `src/Jupiter.php` and
`src/Solana.php` (trades and the test run), `src/Store.php` and `src/Db.php` (storage), `bin/stream.mjs` (the
real-time worker) and `deploy/railway/start.sh` (the container).
