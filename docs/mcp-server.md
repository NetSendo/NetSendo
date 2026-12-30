# NetSendo MCP Server

NetSendo, the self-hosted AI sales bots for email and SMS, includes a Model Context Protocol (MCP) server that lets your own AI agents and assistants work with your NetSendo instance.

## What is MCP?

[Model Context Protocol](https://modelcontextprotocol.io/) is an open standard introduced by Anthropic that allows AI systems (like Claude, Cursor, VS Code Copilot) to integrate with external tools and data sources.

With the NetSendo MCP server, you can:

- **Ask questions**: "How many subscribers do I have?" "Show me my contact lists"
- **Manage subscribers**: Create, update, delete, and search subscribers using natural language
- **Send messages**: "Send a welcome email to john@example.com"
- **Get insights**: "Analyze my subscriber list quality"

## Quick Setup

### Easy Configuration (Recommended)

Run this command to generate your MCP configuration:

```bash
# For local Docker installation:
docker compose exec app php artisan mcp:config --type=local

# For remote/hosted NetSendo:
docker compose exec app php artisan mcp:config --type=remote

# Auto-detect installation type:
docker compose exec app php artisan mcp:config
```

This will output ready-to-use configuration for Claude Desktop, Cursor, or VS Code.

---

## Setup Options

### Option A: Local Installation (Docker)

Best for self-hosted NetSendo running on your machine.

#### 1. Generate an API Key

Go to **Settings → API Keys** in NetSendo and create a new API key.

#### 2. Add API Key to Environment

Add to your `.env` file:

```bash
MCP_API_KEY=your-api-key-here
```

#### 3. Build MCP Container

```bash
docker compose build mcp
```

#### 4. Configure Your AI Tool

Run `php artisan mcp:config --type=local` to get the configuration, or use:

```json
{
  "mcpServers": {
    "netsendo": {
      "command": "docker",
      "args": [
        "compose",
        "-f",
        "/path/to/your/NetSendo/docker-compose.yml",
        "run",
        "--rm",
        "-i",
        "mcp"
      ]
    }
  }
}
```

Replace `/path/to/your/NetSendo` with your actual installation path.

---

### Option B: Remote Installation (Hosted)

Best for NetSendo hosted on a server or cloud (e.g., `https://app.mycompany.com`).

#### 1. Generate an API Key

Go to **Settings → API Keys** in your NetSendo instance.

#### 2. Configure Your AI Tool

```json
{
  "mcpServers": {
    "netsendo": {
      "command": "npx",
      "args": [
        "-y",
        "@netsendo/mcp-client",
        "--url",
        "https://your-netsendo-domain.com",
        "--api-key",
        "your-api-key-here"
      ]
    }
  }
}
```

Replace:

- `https://your-netsendo-domain.com` with your NetSendo URL
- `your-api-key-here` with your API key

> **Note**: Uses `npx` to automatically download and run the MCP client. No Docker required on your local machine.

---

## Configuration File Locations

| Tool                         | Location                                                          |
| ---------------------------- | ----------------------------------------------------------------- |
| **Claude Desktop (macOS)**   | `~/Library/Application Support/Claude/claude_desktop_config.json` |
| **Claude Desktop (Windows)** | `%APPDATA%\Claude\claude_desktop_config.json`                     |
| **Cursor IDE**               | Settings → MCP → Add Server                                       |
| **VS Code**                  | `.vscode/mcp.json` in your project                                |

---

## Multiple Installations

You can connect to multiple NetSendo instances by using different server names:

```json
{
  "mcpServers": {
    "netsendo-production": {
      "command": "npx",
      "args": [
        "-y",
        "@netsendo/mcp-client",
        "--url",
        "https://app.example.com",
        "--api-key",
        "prod-key"
      ]
    },
    "netsendo-staging": {
      "command": "npx",
      "args": [
        "-y",
        "@netsendo/mcp-client",
        "--url",
        "https://staging.example.com",
        "--api-key",
        "staging-key"
      ]
    },
    "netsendo-local": {
      "command": "docker",
      "args": [
        "compose",
        "-f",
        "/path/to/docker-compose.yml",
        "run",
        "--rm",
        "-i",
        "mcp"
      ]
    }
  }
}
```

---

## Available Tools

| Category         | Tools                                                                                  |
| ---------------- | -------------------------------------------------------------------------------------- |
| **Subscribers**  | List, get, create, update, delete, sync tags                                           |
| **Lists & Tags** | List contact lists, get list subscribers, list tags                                    |
| **Messaging**    | Send email, send SMS, check delivery status                                            |
| **Campaigns**    | List, create, update, delete campaigns; set lists/exclusions; schedule/send; get stats |
| **A/B Tests**    | Create tests, add variants, start/end tests, get results                               |
| **Funnels**      | Create automation funnels, add steps, activate/pause, get stats                        |
| **Brain**        | Conversations with NetSendo Brain: list, read, start, chat, rename, delete; plan decisions; projects |
| **Account**      | Test connection, get account info                                                      |

### Campaign Tools (NEW)

| Tool                      | Description                       |
| ------------------------- | --------------------------------- |
| `list_campaigns`          | List all campaigns with filtering |
| `get_campaign`            | Get campaign details              |
| `create_campaign`         | Create new email/SMS campaign     |
| `update_campaign`         | Update campaign content/settings  |
| `set_campaign_lists`      | Set recipient lists               |
| `set_campaign_exclusions` | Set exclusion lists               |
| `schedule_campaign`       | Schedule for future sending       |
| `send_campaign`           | Send immediately or activate      |
| `get_campaign_stats`      | Get sending statistics            |
| `delete_campaign`         | Delete a campaign                 |

### A/B Test Tools (NEW)

| Tool                  | Description                |
| --------------------- | -------------------------- |
| `list_ab_tests`       | List all A/B tests         |
| `create_ab_test`      | Create test for a campaign |
| `add_ab_variant`      | Add test variant           |
| `start_ab_test`       | Start running test         |
| `end_ab_test`         | End test and pick winner   |
| `get_ab_test_results` | Get test results           |
| `delete_ab_test`      | Delete a test              |

### Funnel Tools (NEW)

| Tool                          | Description                                                             |
| ----------------------------- | ----------------------------------------------------------------------- |
| `list_funnels`                | List automation funnels                                                 |
| `get_funnel`                  | Get funnel details, steps with their settings and connections           |
| `create_funnel`               | Create new funnel                                                       |
| `update_funnel`               | Rename a funnel or change its trigger                                   |
| `add_funnel_step`             | Add any step after a step, a condition's path or an A/B variant's path  |
| `update_funnel_step`          | Change a step's settings and connections                                |
| `delete_funnel_step`          | Delete a step and reconnect the funnel around it                        |
| `enroll_subscriber_in_funnel` | Put a subscriber into an active funnel (starts `manual` funnels)        |
| `activate_funnel`             | Activate funnel                                                         |
| `pause_funnel`                | Pause funnel                                                            |
| `get_funnel_stats`            | Get funnel statistics                                                   |
| `delete_funnel`               | Delete a funnel                                                         |

### Brain Tools (NEW in 1.7.0, need `brain:read` / `brain:write`)

| Tool                        | Description                                                                                     |
| --------------------------- | ----------------------------------------------------------------------------------------------- |
| `list_brain_conversations`  | Conversations, most recently active first; filter by `channel` (`web`, `api`, `telegram`), title or `project` |
| `get_brain_conversation`    | One conversation with its messages and plans awaiting a decision                                |
| `create_brain_conversation` | Start a conversation, optionally with a title, a project and a first message                    |
| `send_brain_message`        | Send a message to Brain (in a conversation or a new one) and get its reply                      |
| `update_brain_conversation` | Rename a conversation, choose its project, or both                                              |
| `delete_brain_conversation` | Delete a conversation and its messages                                                          |
| `decide_brain_plan`         | Approve or reject a plan Brain proposed, only with the user's decision                          |

#### Brain Project Tools (need `brain:read` to read, `brain:write` to change)

Projects are the owner's separate businesses, each with its own description, rules and knowledge; a project steers Brain and forbids nothing. `create_brain_conversation`, `send_brain_message` and `update_brain_conversation` take a `project`: `"auto"` (recognised from the message), `"none"` or a project id. Prefer archiving a project to deleting it unless the user asked to delete.

| Tool                          | Description                                                                                   |
| ----------------------------- | --------------------------------------------------------------------------------------------- |
| `list_brain_projects`         | The account's projects, or only the `active` ones                                             |
| `get_brain_project`           | One project                                                                                   |
| `create_brain_project`        | Create a project: `name`, and optionally aliases, description, rules, mailbox, brand          |
| `update_brain_project`        | Change the fields you pass; `archived` archives (keeps project and knowledge) or restores     |
| `get_brain_project_resources` | Lists, mailboxes, products and tool connections of a project; with `brain:write` also what can be assigned |
| `set_brain_project_resources` | Replace them by type; a list, mailbox or product moves from the project that held it          |
| `delete_brain_project`        | Delete for good, only with the user's explicit decision; its `knowledge` is shared or deleted |

## Testing Connection

Use the `/api/mcp/test` endpoint to verify your API key and connection before configuring AI clients.

### Endpoint

```
GET /api/mcp/test
```

### Authentication

Include your API key as a Bearer token:

```bash
curl -X GET "https://your-netsendo-domain.com/api/mcp/test" \
  -H "Authorization: Bearer ns_live_YOUR_API_KEY"
```

### Success Response

```json
{
  "success": true,
  "message": "Connection successful",
  "data": {
    "account_name": "Your Name",
    "account_email": "your@email.com",
    "api_url": "https://your-netsendo-domain.com",
    "version": "1.0.0",
    "mcp_enabled": true,
    "api_key_name": "MCP Key",
    "timestamp": "2026-01-17T12:00:00+00:00"
  }
}
```

### Error Response (401)

```json
{
  "error": "Unauthorized",
  "message": "Invalid API key"
}
```

---

## Security

- Uses your existing NetSendo API key with same permissions
- Rate limited (60 requests/minute)
- Sensitive data (passwords, payment info) never exposed
- All operations logged in NetSendo activity log

## Troubleshooting

### "Connection failed"

1. Ensure NetSendo is running and accessible
2. Verify your API key is valid
3. Check the URL is correct (include `https://`)

### "Tools not appearing"

Restart your AI tool after configuration changes.

### "npx command not found"

Install Node.js from [nodejs.org](https://nodejs.org/) (includes npm/npx).

---

For detailed documentation, see [mcp/README.md](../mcp/README.md).
