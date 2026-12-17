# Synthera Coder

> A local-first, agentic AI coding assistant built with Laravel, Livewire, and local LLMs (LM Studio or Ollama) — designed to sit alongside your projects and help you think, plan, and build.

Synthera Coder is a self-hosted web application that runs as a **sibling directory** to your other projects. Point it at any project on your machine and start a conversation: it will break down your request into a concise task list, run the relevant tools to gather context (reading files, checking package versions, etc.), work through each task using a local LLM, then synthesise a final response — all streamed back to a clean chat UI without sending a single line of your code to a third-party API.

> **Primary runtime: LM Studio.** The app ships configured for LM Studio's OpenAI-compatible server (`config/ai.php` → `lmstudio` provider). The model is set via the `LM_STUDIO_MODEL` environment variable and must match the identifier LM Studio reports for the model you have loaded. Ollama remains fully supported as an alternative provider.

---

## Table of Contents

- [Features](#features)
- [Roadmap](#roadmap)
- [Prerequisites](#prerequisites)
- [Installation](#installation)
- [Configuration](#configuration)
  - [Agent Setup: Soul, Guidelines & Instructions](#agent-setup-soul-guidelines--instructions)
  - [Web Docs: approved docs sites, read from snapshots](#web-docs-approved-docs-sites-read-from-snapshots)
  - [Security Searcher: an opencode agent that reviews this project](#security-searcher-an-opencode-agent-that-reviews-this-project)
- [Usage](#usage)
- [Architecture](#architecture)
- [Contributing](#contributing)
- [Bug Reports & Issues](#bug-reports--issues)
- [License](#license)

---

## Features

Everything listed below is **currently implemented** and working.

### Agentic Chat

- **Three chat modes** selectable per message:
  - **Ask** — a straightforward question-and-answer mode.
  - **Plan** — the agent derives a structured task list from your prompt before responding.
  - **Agent** — the full agentic loop: task decomposition → tool execution → per-task work → final synthesis.
- **Automatic task decomposition** — the agent distils any prompt into a minimal, non-overlapping list of ≤ 5 actionable tasks using a two-pass refinement process (initial generation → conciseness pass).
- **Per-task tool execution** — before working on each task the agent selects the appropriate tools from the available tool registry and runs them to gather the context it needs.
- **Per-task work** — each task is worked on individually, with the results from earlier tasks and tool runs fed as context into subsequent ones.
- **Final synthesis** — once all tasks are complete the agent produces a single coherent response that addresses the original prompt.
- **Auto-generated session titles** — after the first message the agent generates a ≤ 5-word descriptive title for the session.
- **Graceful unclear-prompt handling** — if a prompt is ambiguous the agent returns "Reframe your question" rather than hallucinating a task list.

### Chat Sessions

- **Persistent sessions** — every conversation is stored in the database with its full message history; you can leave and return without losing context.
- **URL-addressable sessions** — each session has a unique `?sessionId=` query parameter so you can bookmark or share a specific chat.
- **Session browser** — a slide-out panel lists your 10 most recent sessions with title, message count, and relative timestamp; click any entry to navigate straight to it.
- **Editable session titles** — rename any session via the pencil-icon prompt dialog.
- **Paginated message history** — messages load in batches of 50; a "Load older messages" button fetches earlier batches on demand so the initial page load stays fast.
- **Automatic stale-session cleanup** — on ~1-in-10 page loads, sessions older than one week with zero messages are silently pruned.

### Context Window Management

- **Per-session JSON context store** — a flat JSON file is maintained on disk for each session (`app/Ai/Sessions/{id}/context.json`), persisting the original prompt, task list, tool results, and task results across the multi-step agentic loop.
- **Live context size indicator** — the sidebar displays current context size vs. the 10 KB cap in bytes and as a percentage.
- **Condense context** — a one-click action to compact the context (hook ready for custom summarisation logic).
- **Clear context** — a one-click action to wipe the context and start fresh within the same session.

### Working Directory

- **Sibling-project selector** — Synthera Coder scans the parent directory on startup and presents every sibling folder as a selectable working directory, sorted alphabetically.
- **Persistent working directory** — the selected project path is saved per session and restored when you return.
- **Confirm the folder before anything changes** — the switch-project dialog shows the folder's name, full path, file count and size (leaving out `vendor`, `node_modules` and hidden folders) before you switch. Nothing the agent proposes is applied in a folder you have not confirmed: a project opened from a link shows **Not confirmed** in the sidebar, and the changes panel asks you to confirm it first.
- **Working directory indicator** — the active path is always visible in the sidebar with a folder-open icon.
- **Worktrees too** — a project's git worktrees (`<project>.worktrees/<branch>`, as tools like Life OS make them for an issue) are listed as `project › branch`.
- **Open on a project from a link** — `?project=wifone` (or `?project=wifone.worktrees/issue-12-dark-mode`) opens that project, carrying on with its most recent chat (or starting one). An unknown name is ignored.
- **Compact layout** — `?embed=1` leaves out the footer, for showing the page inside another app (such as a Life OS desk). Both are optional: the app works the same without them.

### One-Click Project Commands

Run common maintenance commands against the selected project directly from the UI — no terminal required:

- **Composer** — `composer audit`, `composer outdated --direct`, `composer update`.
- **npm** — `npm audit`, `npm audit fix`, `npm outdated`, `npm update`.
- **Tests** — `php artisan test`, Pint.
- **Git** — status, log, diff against main (`git diff main...HEAD`, to review a feature branch), pull (fast-forward only) and push.

- **Only these can run** — the page sends a command's key, never a command line; the list lives in `config/synthera-coder.php` (`commands`).
- **In the background, shown live** — each runs in its own process (no queue worker needed, on Windows/Herd or macOS/Linux), so a long `composer update` is not cut off by the web server; its output appears as it comes, one command at a time.
- **An audit trail** — when it ends, the output is added to the session as an info message.

### AI Tools

The agent has access to an auto-discovered tool registry — any class in `app/Ai/Tools/` that implements the `Tool` contract is automatically registered.

Currently implemented tools:

| Tool | Description |
|---|---|
| `ReadFile` | Reads a file in the working directory, returned as JSON with its size in bytes and its line count. |
| `FindComposerVersion` | Reads `composer.lock` in the active project and returns the installed version of any named package. |
| `SearchDocs` | Searches the snapshots of the approved docs sites and the stubs; each hit names the doc to read and the URL to cite. See [Web Docs](#web-docs-approved-docs-sites-read-from-snapshots). |
| `ReadDoc` | Reads one docs page or stub (or one section of it), headed by its source URL. |
| `ProjectOverview` | The project's name, description, Laravel/Livewire versions, README intro, Composer and npm dependencies, and its markdown docs. |
| `GitDiff` | What a branch changes since it left the base branch (`git diff main...feature-branch`), for review. |
| `LocateError` | Reads a pasted error or stack trace: its message and each project `file:line` it points at, with the code around it. |
| `SecurityReview` | Lists risky code by file and line: mass assignment from the request, raw SQL built from variables, unescaped Blade, `env()` outside config, `eval`/`exec`. |
| `CreateFile` / `EditFile` | Propose a new file, or replacing one passage of a file (it must match exactly once). |
| `CreateRoute` / `CreateApiRoute` | Propose a route in `routes/web.php` (GET: a closure, a Livewire page or `Controller@method`) or `routes/api.php`. With middleware or a prefix, it joins the group that has exactly those, or starts one. |
| `CreateLivewireComponent` | Proposes a Livewire 4 single-file component (`pages::users.index` or `post.create`), from the stub when no contents are given. |
| `CreateArtisanCommand` | Proposes a command class in `app/Console/Commands` from a signature (`do:something {userId}`) and the body of `handle()`. |
| `CreateTestFile` | Proposes a Pest test for the class in a file, with a todo for each public method. |
| `RunProjectCheck` | Proposes running a configured check (`tests`, `pint`, `rector`, `phpstan`, `routes`); its output comes back so the agent can fix what fails. |
| `WriteFile` / `RunCommand` | Propose rewriting a whole file, or running any other command. |

The `Create…`, `Edit…`, `Write…` and `Run…` tools only **propose**: you approve each change (with its diff) or command before it is applied. All of them sit on one service, `App\Services\CodingTools`, which takes the input, checks it (a path outside the project, a route path that is not a path, a passage that matches twice are refused with a message the model can act on) and returns the result, so every task is tested by calling it directly (`tests/Feature/CodingToolsTest.php`, and `CodingScenariosTest.php` for the coding checklist: describing the project, its dependencies and routes, a `/testing` route, a Livewire CRUD page, docs, tests, an artisan command, quality checks and their failures, a pasted error, a git diff and a security review).

#### Laravel Boost over MCP

When the selected project has [Laravel Boost](https://github.com/laravel/boost) installed, Plan and Agent mode start its MCP server (`php artisan boost:mcp`) over stdio, through `laravel/mcp`'s client, and give the model Boost's read-only tools as `mcp_tools_<name>`: `search-docs` (docs for the exact package versions the project uses), `database-schema`, `database-connections`, `last-error`, `read-log-entries`, `browser-logs` and `get-absolute-url`. Tinker and rule-writing are left out. The server runs with the project's own `.env`, not Synthera Coder's. If it will not start, the turn goes on without it. The list lives in `config/synthera-coder.php` (`mcp.boost.tools`); `SYNTHERA_BOOST_MCP=false` turns it off.

### Agent Setup

How the agent behaves and sounds lives in plain markdown files in `app/Ai/Setup/` — a **Soul** (persona), **Guidelines** (standing rules) and **Instructions** (the task) — chosen per mode in config. Each chat picks its own soul and guidelines from the composer or the sidebar's **Agent** card (with a preview of the exact system prompt), and the **setup page** (`/setup`) edits the files and the defaults for new chats. Change the agent's behaviour by editing a markdown file, not PHP. See [Agent Setup: Soul, Guidelines & Instructions](#agent-setup-soul-guidelines--instructions).

The selected project's own **`AGENTS.md`** is added to the end of the system prompt on every turn (and shows in **Preview**), so the agent follows that project's conventions. A long one is cut to `SYNTHERA_AGENTS_MD_MAX_CHARACTERS` (default 12000), with a note to `ReadFile AGENTS.md` for the rest.

### Model Selection

- **Per-message model switching** — choose the model for each interaction from the composer toolbar without reloading.
- **Ollama-backed local models** — both configured models (`qwen3:8b-8k` and `qwen3:14b-16k`) run entirely locally via Ollama, keeping your code and prompts off third-party servers.
- **Cold-start status panel** — the sidebar lists all configured models, ready for live warm/cold status indicators.

### UI / UX

- **Animated thinking indicator** — while the agent is working, a pulsing assistant bubble cycles through time-aware status messages (e.g., "Warming up the gears…" → "Going full detective mode…" → "Still cooking, but we're close…") that update every second.
- **Dark mode support** — full light/dark theme via Flux UI.
- **Auto-scroll to latest message** — the message pane scrolls to the bottom after every agent action.
- **Keyboard shortcut** (`Ctrl+`` `) — opens the command palette from anywhere in the composer.
- **Message type differentiation** — user messages, assistant responses, and system info messages are styled and aligned distinctly.
- **New session button** — creates a fresh session and redirects in a single click.

---

## Roadmap

The following capabilities are planned or partially scaffolded but **not yet fully implemented**.

### Near-Term

- **Real-time / streaming responses** — stream tokens back to the UI as the model generates them rather than waiting for the full response.
- **Queue-backed agentic tasks** — push long-running agentic work onto Laravel queues so the HTTP request returns immediately and results are pushed via broadcasting.
- **Agent warm/cold status** — surface live warm/cold start information for each model in the sidebar panel (the UI shell is already in place).
- **Session deletion** — the trash-can button in the session header is wired to a toast placeholder; full deletion with confirmation is pending.
- **Context condensation logic** — the `condenseContext()` hook is in place but currently a no-op; a summarisation pass using the LLM is planned.
- **Command palette actions** — the `flux:command` modal UI is present but the items (Assign to…, Create new file, etc.) are not yet wired to real actions.

### Medium-Term

- **Expanded tool library** — additional tools covering file writing, directory listing, running shell commands, reading `package.json`, grep/search within project files, and more.
- **Multi-request / batch workflows** — the ability to queue multiple independent prompts and process them in parallel or in sequence, with a unified results view.
- **Conversation memory** — feed previous session messages back into the agent as conversational context so follow-up questions have full history.
- **Authentication & multi-user support** — the Fortify authentication scaffolding is already included; enabling guarded routes would allow multiple developers to share a single instance.
- **Richer markdown rendering** — syntax-highlighted code blocks, diff views, and copy-to-clipboard for assistant responses.

### Longer-Term

- **Write-back tools** — tools that can create or modify files in the target project (with confirmation dialogs) to move from advisory to hands-on agentic coding.
- **Multi-model provider support** — while the `config/ai.php` already defines OpenAI, Gemini, Anthropic, Groq, and others, the UI model picker and agent classes are currently Ollama-only; exposing cloud providers as an opt-in is planned.
- **Comprehensive agentic coding flows** — full agentic loops capable of reading, writing, running tests, interpreting output, and iterating — the core vision of the project.
- **Plugin / tool marketplace** — a convention for community-contributed tools that can be dropped into `app/Ai/Tools/` and auto-discovered.

---

## Prerequisites

| Requirement | Version | Notes |
|---|---|---|
| PHP | ≥ 8.3 | 8.4 recommended |
| Composer | ≥ 2 | |
| Node.js | ≥ 20 | |
| npm | ≥ 10 | |
| Ollama | Latest | [ollama.com](https://ollama.com) — must be running locally |
| A supported database | SQLite / MySQL / PostgreSQL | SQLite works out of the box for local use |
| Laravel Herd (optional) | Latest | Recommended for zero-config local serving on macOS/Windows |

### Ollama Models

Pull at least one of the configured models before starting:

```bash
ollama pull qwen3:8b
ollama pull qwen3:14b
```

> The model tags used in `config/synthera-coder.php` (`qwen3:8b-8k`, `qwen3:14b-16k`) must match exactly what Ollama reports — adjust them if your local tag differs.

---

## Installation

### 1. Clone the repository as a sibling of your projects

Synthera Coder is designed to live **next to** the projects it assists. For example:

```
~/projects/
  my-laravel-app/
  my-node-api/
  synthera-coder/   ← clone here
```

```bash
git clone https://github.com/your-org/synthera-coder.git
cd synthera-coder
```

### 2. Install PHP dependencies

```bash
composer install
```

### 3. Set up the environment file

```bash
cp .env.example .env
php artisan key:generate
```

### 4. Configure your database

Edit `.env` and set your preferred database connection. For a quick local start with SQLite:

```dotenv
DB_CONNECTION=sqlite
# DB_DATABASE is not required for SQLite — Laravel will create storage/database.sqlite automatically
```

### 5. Run migrations

```bash
php artisan migrate
```

### 6. Install and build front-end assets

```bash
npm install
npm run build
```

### 7. Start the application

**With Laravel Herd** — the site is served automatically at `https://synthera-coder.test`. No further steps needed: agent turns run inline (`SYNTHERA_RUN_TURNS_INLINE=true`, the default) and sidebar commands start their own background process, so **no queue worker is needed**.

**Without Herd** — use the built-in dev runner which starts the HTTP server, queue worker, and Vite in one command:

```bash
composer run dev
```

Then visit [http://localhost:8000](http://localhost:8000).

---

## Configuration

All application-specific settings live in `config/synthera-coder.php`:

```php
return [
    // Models available in the UI model picker
    'chat_models' => [
        'qwen3:8b-8k',
        'qwen3:14b-16k',
    ],

    // The model selected by default when starting a new session
    'default_chat_model' => 'qwen3:8b-8k',

    // Chat modes shown in the mode picker (key => Heroicon name)
    'chat_types' => [
        'ask'   => 'question-mark-circle',
        'plan'  => 'list-bullet',
        'agent' => 'rocket-launch',
    ],

    // The mode selected by default
    'default_chat_type' => 'agent',
];
```

### Agent Setup: Soul, Guidelines & Instructions

Every system prompt the agent receives is composed from markdown files in `app/Ai/Setup/`. Each folder can hold as many files as you like; each file is one option an agent can load.

```
app/Ai/Setup/
├── Soul/           # Who the agent is: tone, temperament, honesty. One per prompt.
│   ├── synthera.md   # Default — calm, direct pair programmer
│   ├── mentor.md     # Explains the "why", names conventions, teaches
│   └── terse.md      # Answer only, bullet points and code
├── Guidelines/     # Standing rules that hold whatever the task. Any number.
│   ├── laravel.md      # Do things the Laravel way, tests for every change
│   ├── tool-use.md     # Look before you change, never repeat a tool call
│   ├── conventions.md  # Minimal changes, follow the project, no new dependencies
│   ├── docs-first.md   # Look it up in the docs (and stubs) first, cite the source
│   └── small-models.md # One step at a time, short replies, stop when done
└── Instructions/   # The job at hand: a chat mode or a one-off task. Any number.
    ├── ask.md  plan.md  agent.md   # The three chat modes
    ├── condense.md  title.md       # Summarising a conversation, titling a chat
    └── workspace.md                # The project's working directory and contents
```

A prompt is built in the order **soul → guidelines → instructions**, so identity comes first, then the rules, then the task and its context — the order that works best for small local models, which pay most attention to the start and end of a prompt.

#### Choosing what each agent loads

Profiles in `config/synthera-coder.php` name the files (without `.md`) each agent loads. The chat modes use the profile of the same name; `condense` and `title` are used for summarising and titling:

```php
'default_soul' => env('SYNTHERA_SOUL', 'synthera'),

'agent_profiles' => [
    'agent' => [
        'guidelines' => ['laravel', 'tool-use', 'docs-first', 'conventions', 'small-models'],
        'instructions' => ['agent', 'workspace'],
    ],
    'title' => [
        'soul' => null,            // no persona for a one-line utility task
        'instructions' => ['title'],
    ],
    // ask, plan, condense ...
],
```

A profile without a `soul` key uses `default_soul`; `'soul' => 'mentor'` overrides it for that profile; `'soul' => null` loads none.

#### Choosing in the app

- **Per chat:** the soul picker in the composer, or **Agent → Configure** in the sidebar, sets this chat's soul (or the default, or none) and ticks its guidelines. Until you change them, a chat's guidelines follow its mode's profile; once changed they stay with the chat (**Use the mode's** goes back). Changes apply from the next message. **Preview** shows the system prompt the next turn will send.
- **Defaults:** the setup page (`/setup`, or **Agent → Setup files**) sets the soul, mode and model new chats start with. These are stored in the database and override `default_soul`, `default_chat_type` and `default_chat_model`; choose "From config" for the soul to go back to `.env`.
- **Files:** the setup page lists each folder's files with a one-line description, and creates, edits and deletes them. A file a profile or the default soul needs can't be deleted; a chat that picked a deleted soul or guideline falls back to its defaults.
- **Profiles:** the setup page's Profiles table edits what each profile loads (soul, guidelines, instructions, and the order they are joined in), with a preview of the resulting prompt. An edited profile is stored in the database over its `agent_profiles` entry and marked "edited"; **Reset to config** drops the edit. Only the profiles config defines can be edited.

#### Placeholders

Files may contain `{{ placeholders }}`, filled in when the prompt is built. The chat modes pass `{{ working_directory }}` and `{{ top_level }}` (the project's top-level files and folders), used by `Instructions/workspace.md`. Unknown placeholders are left as they are.

#### Using it from code

```php
use App\Services\AgentSetup;

$setup = app(AgentSetup::class);

// A configured profile
$setup->forProfile('plan', ['working_directory' => $dir, 'top_level' => 'app/, routes/']);

// Or an explicit selection
$setup->compose([
    'soul' => 'mentor',
    'guidelines' => ['laravel'],
    'instructions' => ['plan'],
]);

$setup->options(AgentSetup::SOUL); // ['mentor', 'synthera', 'terse']
```

A name that does not match a file (or a profile that is not configured) throws, so a typo in config fails loudly rather than silently dropping part of the prompt.

#### Writing good setup files

- **One concern per file.** A guideline about tests and one about tool use are two files, so agents can take one without the other.
- **Short, imperative bullets.** Local 4–9B models follow "Read a file before you rewrite it" far better than paragraphs of explanation.
- **Say what to do, and the one thing never to do.** Positive instructions with a clear boundary ("Do NOT modify files in this mode") beat long lists of prohibitions.
- **Put identity in the soul, rules in guidelines, the task in instructions.** Keep a persona out of instructions so you can swap it without touching how a mode works.
- **Start each file with a `#` heading** so the composed prompt reads as clear, separate sections.

#### Examples and expected outcomes

| Change | Expected outcome |
|---|---|
| Pick **Mentor** in the composer's soul picker | From the next message, this chat's agent explains its steps; other chats are unchanged. |
| Untick `small-models` in a chat's Agent setup | That chat's prompt drops the "one step at a time" rules (check with **Preview**); the badge shows "Custom for this chat". |
| Set `SYNTHERA_SOUL=mentor` in `.env` | In every mode the agent explains why it is making each change, names the Laravel convention involved, and suggests a small next step for you to try. |
| Set `SYNTHERA_SOUL=terse` | Replies shrink to bullet points and code with no preamble or recap — useful once you trust the agent and want speed. |
| Add `'soul' => 'mentor'` to the `plan` profile only | Plans come with explanations for learning; Agent mode stays brief and practical. |
| Remove `small-models` from the `agent` profile's guidelines | Larger models give longer, more exploratory answers; small models are more likely to ramble or repeat tool calls. |
| Add `Guidelines/livewire.md` ("Use Flux UI components, keep state server-side…") and list `'livewire'` in the `agent` profile | Agent-mode proposals for UI work use Flux components and Livewire properties instead of hand-written JavaScript. |
| Edit `Instructions/title.md` to ask for an emoji first | New chats get titles like "🧪 Fix failing tests" in the sidebar. |

### Web Docs: approved docs sites, read from snapshots

Small local models often remember an older version of a framework (Livewire 3 rather than 4, say). So before the agent writes or plans Laravel, Livewire or Flux code, the `docs-first` guideline has it look the answer up in the docs for the versions this project uses, copy a stub where one fits, and cite the page it used.

**How it stays safe:** the agent never touches the web.

- **Approved sites only.** `doc_sources` in `config/synthera-coder.php` lists each site (Laravel 13, Livewire 4 and Flux UI 2 to start with) as an `https://` base URL and the page paths to take from it. A site must be a public domain name (no IP addresses, `localhost`, `.test` or ports), and a page a plain path under the base URL (no `..`, query or other host).
- **Only a refresh fetches.** `php artisan synthera:refresh-docs [source]` (scheduled weekly, Sundays at 03:00, or **Refresh** on the setup page) fetches each listed page, follows redirects only within the same site, caps the size, keeps the article's text as markdown and writes it to `app/Ai/WebDocs/{source}/{page}.md`, headed by the URL it came from. A page that fails keeps its last snapshot; a snapshot is only rewritten when the page changed, so the git diff shows what changed upstream.
- **The agent reads snapshots.** `SearchDocs` and `ReadDoc` (in Plan and Agent mode) search and read those files and the stubs, always with the URL to cite. Every page `ReadDoc` returns is noted, and a reply that does not mention it gets a **Sources** list added, so an answer built on the docs always says where it came from.

```
app/Ai/WebDocs/                 # Snapshots, committed so a fresh clone works offline
├── laravel/routing.md            # Front matter with the page's url and fetched_at, then its markdown
└── livewire/components.md
resources/views/Ai/stubs/       # Starting files the agent copies, each citing its docs page
├── livewire-sfc.stub             # A Livewire 4 single-file component
├── livewire-page.stub            # A single-file component used as a page
└── livewire-test.stub            # A Pest test for a component
```

On the setup page (`/setup`), the **Docs** card lists each source with how many of its pages have been fetched and when it was last refreshed ("due" after `SYNTHERA_DOCS_STALE_AFTER_DAYS`, default 14). **Add a site** approves another (e.g. Pest's docs) and **Edit** changes a source's pages or turns it off; like profiles, these are stored in the database over config, with **Reset to config** (or **Remove** for an added site). A stub starts with a `Source: <url>` line for each docs page it follows; the tests check every stub cites a page of an approved source.

If your antivirus or a proxy re-signs HTTPS (the refresh then fails with `cURL error 60`), point `SYNTHERA_DOCS_CA_BUNDLE` at a CA bundle that includes its root certificate.

| Example | Expected outcome |
|---|---|
| "Make a Livewire component to create a post" in Agent mode | The agent calls SearchDocs ("create component"), reads `stubs/livewire-sfc`, proposes a `⚡create.blade.php` single-file component based on it, and the reply ends with `Source: https://livewire.laravel.com/docs/4.x/components`. |
| Add `forms` to the `livewire` source's pages and **Refresh** it | `app/Ai/WebDocs/livewire/forms.md` appears and SearchDocs finds its sections. |
| Add a site with base URL `http://…` or `https://192.168.1.5/` | Not saved: only public `https://` sites can be approved. |

### Security Searcher: an opencode agent that reviews this project

A periodic, deliberate security review of **this repository's own code**, run through [opencode](https://opencode.ai) with a hosted model. It is separate from the chat and, unlike it, **sends the reviewed files to the model's provider**, so run it only on code the team owns.

- **The prompt** is `.opencode/agents/security-searcher.md`: a CTF-style brief (every exploitable weakness is a flag) that starts from one file, works through a batch, follows leads with read-only tools and writes a Markdown report: each finding with severity, `file:line`, input, exploit and fix.
- **The agent is read-only.** It may only `read`, `glob`, `grep` and `list`; everything else (edits, the shell, the web, subagents, MCP tools such as Boost's tinker) is denied, and `.env`, `auth.json`, `*.pem` and `*.key` are never read. `opencode debug agent security-searcher` shows the resolved rules.
- **The model and provider** are set in `opencode.json` (`agent.security-searcher.model`, default `openrouter/z-ai/glm-5.3`), or for one run with `--model`. Set up the provider's key once with `opencode auth login` (e.g. OpenRouter), and check model names with `opencode models openrouter`.

| Option | Model (`--model`) | Price per 1M tokens (in / out) | Estimated cost per run |
|---|---|---|---|
| Best (default) | `openrouter/z-ai/glm-5.3` | about $0.07 / $1.40 on OpenRouter; $1.40 / $4.40 (cached in $0.26) on Z.ai directly | about $0.05–0.10 on OpenRouter; $0.20–0.65 on Z.ai directly |
| Cheaper | `openrouter/z-ai/glm-5.3-flash` | about $0.04 / $0.18 | about $0.02 |

The estimates assume a batch of 12 files (about 40k tokens, `--dry-run` prints the figure for yours), an agent that reads it and a few more files over several steps (some 300–400k input tokens in all, mostly cached) and a 10–20k token report. Listed prices differ between sources and change; after a run, `opencode stats` gives the real cost. Both options stay under $0.50 a run through OpenRouter; Z.ai's own API can go over it on a large batch.

```bash
# See which files would be reviewed, and their size, without calling the model
php artisan synthera:security-search app/Services/CodingTools.php --dry-run

# Review them: findings stream to the console and are saved to storage/app/security-reports/
php artisan synthera:security-search app/Services/CodingTools.php

# Hand-pick the batch, or use the cheaper model
php artisan synthera:security-search routes/web.php --file=app/Services/AgentActionExecutor.php --file=app/Services/FileService.php
php artisan synthera:security-search app/Services/CodingTools.php --model=openrouter/z-ai/glm-5.3-flash
```

Without `--file`, the batch is picked: the `App\…` classes the starting file imports, then the files the built-in `SecurityReview` patterns flag most, then the starting file's neighbours, up to `--limit` (default 12, `SYNTHERA_SECURITY_BATCH_LIMIT`). Reports are git-ignored: the person who ran the review reads them and turns real findings into issues.

### Loading the model only when it's used

Models load in LM Studio when first asked (its JIT loading) and unload after `SYNTHERA_MODEL_TTL` idle seconds (default `300`), sent as `ttl` with each request, so the GPU is free again soon after you stop. The sidebar shows **Loaded** / **Not loaded**, and **Unload now** frees it at once (through LM Studio's API, else its `lms` command).

In LM Studio, keep the server running (Developer → Start Server, or `lms server start`), leave **Just-in-time model loading** on, and, as a backstop, turn on **Auto unload unused JIT loaded models** with a short **Max idle TTL** (e.g. 5 minutes).

### Adding a new Ollama model

1. Pull the model: `ollama pull <model-name>`
2. Add the model tag to the `chat_models` array in `config/synthera-coder.php`.
3. Create a corresponding agent class in `app/Ai/Agents/` — use the existing `Qwen3_8b_8k` agent as a template, updating the `#[Model]` attribute.

### Adding a new Tool

1. Create a new class in `app/Ai/Tools/` implementing `Laravel\Ai\Contracts\Tool`.
2. The tool is auto-discovered by `ToolService` — no registration required.

```bash
# Use the built-in stub via Artisan (if a make command is configured), or copy the stub manually:
cp stubs/tool.stub app/Ai/Tools/MyNewTool.php
```

---

## Usage

1. Open the application in your browser.
2. A new chat session is created automatically and the URL updates with `?sessionId=<id>`.
3. Use the **folder icon** in the sidebar to select the project you want to work with.
4. Type your question or request in the composer at the bottom of the screen.
5. Select a **chat mode** (Ask / Plan / Agent) and a **model** from the dropdowns in the composer toolbar.
6. Press **Enter** or click the send button.

In **Agent** mode the UI will cycle through the full agentic loop automatically:

```
Send message → Generate tasks → Auto-title session
  → For each task:
      Start task → Run tools → Work on task
  → Synthesise final response
```

Progress is visible through the animated thinking indicator and the **Tasks** panel in the sidebar.

---

## Architecture

```
synthera-coder/
├── app/
│   ├── Ai/
│   │   ├── Agents/          # One class per LLM/model combination
│   │   ├── Sessions/        # Per-session context JSON files (gitignored in production)
│   │   ├── Setup/           # Soul, Guidelines & Instructions markdown that make up system prompts
│   │   ├── WebDocs/         # Markdown snapshots of the approved docs sites' pages
│   │   └── Tools/           # Auto-discovered tool classes
│   ├── Models/
│   │   ├── ChatSession.php  # Persists session metadata & working directory
│   │   └── ChatMessage.php  # Persists every message in the chat
│   └── Services/
│       ├── AgentSetup.php     # Composes system prompts from app/Ai/Setup
│       ├── DocSources.php     # The approved docs sites (config + setup page edits)
│       ├── WebDocs.php        # Refreshes, searches and reads the docs snapshots and stubs
│       ├── ChatService.php    # Orchestrates the agentic loop
│       ├── CodingTools.php    # The coding tasks the agent's tools sit on (files, routes, checks, diffs…)
│       ├── BoostMcp.php       # The target project's Laravel Boost MCP tools
│       ├── ContextService.php # Reads/writes per-session context files
│       ├── FileService.php    # Resolves absolute/relative file paths
│       └── ToolService.php    # Auto-discovers & dispatches tools
└── resources/views/pages/
    └── ⚡chat.blade.php       # Full-stack Livewire SFC (PHP class + Blade in one file)
```

The entire chat interface is a single **Livewire Single File Component** (`⚡chat.blade.php`). The PHP class at the top of the file handles all server-side state and actions; Alpine.js in the Blade template drives the client-side agentic loop, calling Livewire methods in sequence and managing the thinking indicator.

---

## Contributing

Contributions are welcome. Please open an issue to discuss significant changes before submitting a pull request.

1. Fork the repository and create a feature branch.
2. Write or update tests for any behaviour you change (`php artisan make:test --pest YourTest`).
3. Run the test suite: `php artisan test --compact`
4. Run the code formatter: `vendor/bin/pint --dirty`
5. Submit a pull request with a clear description of the change and why it is needed.

---

## Bug Reports & Issues

Please use [GitHub Issues](https://github.com/your-org/synthera-coder/issues) to report bugs or request features.

When filing a bug report, include:

- **PHP version** (`php -v`)
- **Ollama version** (`ollama --version`) and the model(s) you have pulled
- **Steps to reproduce** — the exact prompt and chat mode that triggered the issue
- **Expected behaviour** vs. **actual behaviour**
- **Relevant log output** from `storage/logs/laravel.log` or `php artisan pail`

---

## License

Synthera Coder is open-source software licensed under the [MIT licence](https://opensource.org/licenses/MIT).
